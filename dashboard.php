<?php
session_start();
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/owner-application.php';
require_once __DIR__ . '/includes/rental-payment-reports.php';
require_once __DIR__ . '/includes/demo-booking-fee-submissions.php';
require_once __DIR__ . '/includes/rental-payment-reminders.php';

if (!isset($_SESSION['user_id'])) {
    session_unset();
    session_destroy();
    header('Location: admin-login.php');
    exit();
}

$pdo = getDBConnection();
enforceActiveAccount($pdo);

if (isPropertyOwnerRole((string) ($_SESSION['user_role'] ?? ''))) {
    require __DIR__ . '/list-house.php';
    exit();
}

if (isRenterRole((string) ($_SESSION['user_role'] ?? ''))) {
    require __DIR__ . '/includes/renter-dashboard.php';
    exit();
}

if (!isAdminRole((string) ($_SESSION['user_role'] ?? ''))) {
    header('Location: index.php');
    exit();
}

$propertyTypes = ['House', 'Apartment', 'Condo', 'Townhouse'];
$listingStatuses = ['Available', 'Reserved', 'Pending', 'Rejected', 'Rented'];

if (empty($_SESSION['listing_csrf_token'])) {
    $_SESSION['listing_csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['listing_csrf_token'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submittedToken = (string) ($_POST['csrf_token'] ?? '');
    if (!hash_equals($csrfToken, $submittedToken)) {
        http_response_code(400);
        exit('Invalid request token. Refresh the page and try again.');
    }

    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'assign_listing_owner') {
        $listingIdInput = trim((string) ($_POST['listing_id'] ?? ''));
        $listingId = $listingIdInput === '' ? false : filter_var($listingIdInput, FILTER_VALIDATE_INT);
        $ownerEmail = trim((string) ($_POST['owner_email'] ?? ''));
        if (!$listingId || $listingId < 1) {
            $_SESSION['listing_error'] = 'Choose a valid listing.';
        } else {
            $ownerIsValid = true;
            $ownerId = null;
            if ($ownerEmail !== '') {
                if (filter_var($ownerEmail, FILTER_VALIDATE_EMAIL) === false) {
                    $_SESSION['listing_error'] = 'Enter a valid email for an active property-owner account.';
                    $ownerIsValid = false;
                } else {
                    $ownerCheck = $pdo->prepare(
                        "SELECT id FROM users
                         WHERE LOWER(email) = LOWER(:owner_email)
                           AND LOWER(role) = 'property owner' AND status = 'active'
                         LIMIT 1"
                    );
                    $ownerCheck->execute(['owner_email' => $ownerEmail]);
                    $resolvedOwnerId = $ownerCheck->fetchColumn();
                    if ($resolvedOwnerId === false) {
                        $_SESSION['listing_error'] = 'No active property-owner account was found for that email.';
                        $ownerIsValid = false;
                    } else {
                        $ownerId = (int) $resolvedOwnerId;
                    }
                }
            }

            if ($ownerIsValid) {
                $pdo->beginTransaction();
                try {
                    $listingCheck = $pdo->prepare(
                        'SELECT status, submitted_by FROM listings WHERE id = :listing_id FOR UPDATE'
                    );
                    $listingCheck->execute(['listing_id' => $listingId]);
                    $currentListing = $listingCheck->fetch();
                    if (!$currentListing) {
                        $_SESSION['listing_error'] = 'That listing could not be found.';
                    } elseif (
                        ($currentListing['status'] === 'Reserved' || $currentListing['status'] === 'Rented')
                        && (int) ($currentListing['submitted_by'] ?? 0) !== (int) ($ownerId ?? 0)
                    ) {
                        $_SESSION['listing_error'] = 'The owner cannot be changed while a home is reserved or rented.';
                    } else {
                        $activeRentalStmt = $pdo->prepare(
                            "SELECT COUNT(*) FROM rental_requests
                             WHERE listing_id = :listing_id
                               AND status NOT IN ('Completed', 'Rejected', 'Cancelled')"
                        );
                        $activeRentalStmt->execute(['listing_id' => $listingId]);
                        $hasActiveRental = (int) $activeRentalStmt->fetchColumn() > 0;
                        if (
                            $hasActiveRental
                            && (int) ($currentListing['submitted_by'] ?? 0) !== (int) ($ownerId ?? 0)
                        ) {
                            $_SESSION['listing_error'] = 'Resolve the active rental request before changing this listing’s owner.';
                        } else {
                            $assignOwnerStmt = $pdo->prepare(
                                'UPDATE listings SET submitted_by = :owner_id WHERE id = :listing_id'
                            );
                            $assignOwnerStmt->execute([
                                'owner_id' => $ownerId,
                                'listing_id' => $listingId,
                            ]);
                            $_SESSION['listing_success'] = $ownerId === null
                                ? 'The listing is now admin-managed.'
                                : 'The listing owner was updated.';
                        }
                    }
                    $pdo->commit();
                } catch (Throwable $exception) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    throw $exception;
                }
            }
        }

        header('Location: dashboard.php?view=commands&command=assign_owner');
        exit();
    }

    if ($action === 'review_user_report') {
        $reportIdInput = trim((string) ($_POST['report_id'] ?? ''));
        $reportId = $reportIdInput === '' ? false : filter_var($reportIdInput, FILTER_VALIDATE_INT);
        $decision = (string) ($_POST['decision'] ?? '');
        $reviewNote = trim((string) ($_POST['review_note'] ?? ''));
        if (
            !$reportId || $reportId < 1
            || !in_array($decision, ['uphold', 'dismiss', 'suspend'], true)
            || mb_strlen($reviewNote) > 500
        ) {
            $_SESSION['listing_error'] = 'Choose a valid report decision and keep the note within 500 characters.';
        } else {
            $pdo->beginTransaction();
            try {
                $reportStmt = $pdo->prepare(
                    "SELECT user_reports.reported_user_id, users.role
                     FROM user_reports
                     INNER JOIN users ON users.id = user_reports.reported_user_id
                     WHERE user_reports.id = :report_id AND user_reports.status = 'Pending'
                     FOR UPDATE"
                );
                $reportStmt->execute(['report_id' => $reportId]);
                $report = $reportStmt->fetch();
                if (!$report) {
                    $_SESSION['listing_error'] = 'That report has already been reviewed or no longer exists.';
                } elseif ($decision === 'suspend' && isAdminRole((string) $report['role'])) {
                    $_SESSION['listing_error'] = 'Admin accounts cannot be suspended through user reports.';
                } else {
                    $reportStatus = $decision === 'dismiss' ? 'Dismissed' : 'Upheld';
                    $reviewStmt = $pdo->prepare(
                        'UPDATE user_reports
                         SET status = :status, review_note = :review_note,
                             reviewed_by = :admin_id, reviewed_at = CURRENT_TIMESTAMP
                         WHERE id = :report_id'
                    );
                    $reviewStmt->execute([
                        'status' => $reportStatus,
                        'review_note' => $reviewNote !== '' ? $reviewNote : null,
                        'admin_id' => (int) $_SESSION['user_id'],
                        'report_id' => $reportId,
                    ]);
                    if ($decision === 'suspend') {
                        $suspendStmt = $pdo->prepare(
                            "UPDATE users SET status = 'suspended'
                             WHERE id = :user_id AND LOWER(role) NOT IN (
                                 'admin', 'curator admin', 'senior curator admin'
                             )"
                        );
                        $suspendStmt->execute(['user_id' => (int) $report['reported_user_id']]);
                    }
                    $_SESSION['listing_success'] = $decision === 'dismiss'
                        ? 'The report was dismissed.'
                        : ($decision === 'suspend'
                            ? 'The violation was confirmed and the account was suspended.'
                            : 'The violation was confirmed. No account suspension was made.');
                }
                $pdo->commit();
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $exception;
            }
        }

        header('Location: dashboard.php?view=commands&command=user_reports');
        exit();
    }

    if ($action === 'reactivate_user_account') {
        $userIdInput = trim((string) ($_POST['user_id'] ?? ''));
        $userId = $userIdInput === '' ? false : filter_var($userIdInput, FILTER_VALIDATE_INT);
        if (!$userId || $userId < 1) {
            $_SESSION['listing_error'] = 'Choose a valid account to reactivate.';
        } else {
            $reactivateStmt = $pdo->prepare(
                "UPDATE users SET status = 'active'
                 WHERE id = :user_id AND status = 'suspended'
                   AND LOWER(role) NOT IN ('admin', 'curator admin', 'senior curator admin')"
            );
            $reactivateStmt->execute(['user_id' => $userId]);
            $_SESSION[$reactivateStmt->rowCount() ? 'listing_success' : 'listing_error']
                = $reactivateStmt->rowCount()
                    ? 'The account was reactivated.'
                    : 'That suspended non-admin account could not be found.';
        }

        header('Location: dashboard.php?view=commands&command=user_reports');
        exit();
    }

    if ($action === 'send_demo_overdue_rent_reminder') {
        $requestIdInput = trim((string) ($_POST['rental_request_id'] ?? ''));
        $requestId = $requestIdInput === '' ? false : filter_var($requestIdInput, FILTER_VALIDATE_INT);
        $dueDate = trim((string) ($_POST['due_date'] ?? ''));
        if (!$requestId || $requestId < 1 || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dueDate)) {
            $_SESSION['listing_error'] = 'Choose a valid overdue rent period to remind.';
        } else {
            $reminderResult = sendDemoOverdueRentReminder(
                $pdo,
                (int) $requestId,
                $dueDate,
                (int) $_SESSION['user_id']
            );
            $_SESSION[$reminderResult['success'] ? 'listing_success' : 'listing_error']
                = $reminderResult['message'];
        }

        header('Location: dashboard.php?view=requests');
        exit();
    }

    if ($action === 'send_admin_rent_warning') {
        $requestIdInput = trim((string) ($_POST['rental_request_id'] ?? ''));
        $requestId = $requestIdInput === '' ? false : filter_var($requestIdInput, FILTER_VALIDATE_INT);
        $dueDate = trim((string) ($_POST['due_date'] ?? ''));
        if (!$requestId || $requestId < 1 || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dueDate)) {
            $_SESSION['listing_error'] = 'Choose a valid unpaid rent period to warn.';
        } else {
            $warningResult = sendAdminRentWarning(
                $pdo,
                (int) $requestId,
                $dueDate,
                (int) $_SESSION['user_id']
            );
            $_SESSION[$warningResult['success'] ? 'listing_success' : 'listing_error']
                = $warningResult['message'];
        }

        header('Location: dashboard.php?view=commands&command=listing_overview');
        exit();
    }

    if ($action === 'end_rental_admin') {
        $requestIdInput = trim((string) ($_POST['rental_request_id'] ?? ''));
        $requestId = $requestIdInput === '' ? false : filter_var($requestIdInput, FILTER_VALIDATE_INT);
        if (!$requestId || $requestId < 1) {
            $_SESSION['listing_error'] = 'Choose a valid active rental to end.';
        } else {
            $endRentalResult = endRentalAsAdmin($pdo, (int) $requestId);
            $_SESSION[$endRentalResult['success'] ? 'listing_success' : 'listing_error']
                = $endRentalResult['message'];
        }

        header('Location: dashboard.php?view=commands&command=listing_overview');
        exit();
    }

    if ($action === 'review_demo_booking_fee_report') {
        $submissionIdInput = trim((string) ($_POST['submission_id'] ?? ''));
        $submissionId = $submissionIdInput === '' ? false : filter_var($submissionIdInput, FILTER_VALIDATE_INT);
        $decision = (string) ($_POST['decision'] ?? '');
        if (!$submissionId || $submissionId < 1) {
            $_SESSION['listing_error'] = 'Choose a valid demo booking-fee report to review.';
        } else {
            $reviewResult = reviewDemoBookingFeeReportByAdmin(
                $pdo,
                (int) $submissionId,
                (int) $_SESSION['user_id'],
                $decision
            );
            $_SESSION[$reviewResult['success'] ? 'listing_success' : 'listing_error']
                = $reviewResult['message'];
        }

        header('Location: dashboard.php?view=requests');
        exit();
    }

    if ($action === 'review_rental_payment_report') {
        $reportIdInput = trim((string) ($_POST['report_id'] ?? ''));
        $reportId = $reportIdInput === '' ? false : filter_var($reportIdInput, FILTER_VALIDATE_INT);
        $decision = (string) ($_POST['decision'] ?? '');
        if (!$reportId || $reportId < 1) {
            $_SESSION['listing_error'] = 'Choose a valid payment report to review.';
        } else {
            $reviewResult = reviewRentalPaymentReport(
                $pdo,
                (int) $reportId,
                (int) $_SESSION['user_id'],
                $decision
            );
            $_SESSION[$reviewResult['success'] ? 'listing_success' : 'listing_error']
                = $reviewResult['message'];
        }

        header('Location: dashboard.php?view=requests');
        exit();
    }

    if ($action === 'record_rental_payout') {
        $reportIdInput = trim((string) ($_POST['report_id'] ?? ''));
        $reportId = $reportIdInput === '' ? false : filter_var($reportIdInput, FILTER_VALIDATE_INT);
        $payoutReference = trim((string) ($_POST['payout_reference'] ?? ''));
        if (!$reportId || $reportId < 1 || $payoutReference === '' || mb_strlen($payoutReference) > 120) {
            $_SESSION['listing_error'] = 'Choose a valid payout and enter its Maya transfer reference (up to 120 characters).';
        } else {
            $payoutStmt = $pdo->prepare(
                "UPDATE rental_payment_reports
                 INNER JOIN rental_requests ON rental_requests.id = rental_payment_reports.rental_request_id
                 INNER JOIN listings ON listings.id = rental_requests.listing_id
                 SET rental_payment_reports.payout_status = 'PaidOut',
                     rental_payment_reports.payout_reference = :payout_reference,
                     rental_payment_reports.payout_recorded_at = CURRENT_TIMESTAMP,
                     rental_payment_reports.payout_recorded_by = :admin_id
                 WHERE rental_payment_reports.id = :report_id
                   AND rental_payment_reports.status = 'Verified'
                   AND rental_payment_reports.payout_status = 'Pending'
                   AND listings.submitted_by IS NOT NULL"
            );
            $payoutStmt->execute([
                'payout_reference' => $payoutReference,
                'admin_id' => (int) $_SESSION['user_id'],
                'report_id' => $reportId,
            ]);
            $_SESSION[$payoutStmt->rowCount() === 1 ? 'listing_success' : 'listing_error']
                = $payoutStmt->rowCount() === 1
                    ? 'Owner payout recorded. The payment is marked as released.'
                    : 'That payment is not awaiting an owner payout.';
        }

        header('Location: dashboard.php?view=requests');
        exit();
    }

    if ($action === 'record_rental_refund') {
        $reportIdInput = trim((string) ($_POST['report_id'] ?? ''));
        $reportId = $reportIdInput === '' ? false : filter_var($reportIdInput, FILTER_VALIDATE_INT);
        $refundReference = trim((string) ($_POST['refund_reference'] ?? ''));
        $refundNote = trim((string) ($_POST['refund_note'] ?? ''));
        $adminOverride = ($_POST['admin_override'] ?? '') === '1';
        if (!$reportId || $reportId < 1) {
            $_SESSION['listing_error'] = 'Choose a valid verified payment to refund.';
        } else {
            $refundResult = recordRentalPaymentRefund(
                $pdo,
                (int) $reportId,
                (int) $_SESSION['user_id'],
                $refundReference,
                $refundNote,
                $adminOverride
            );
            $_SESSION[$refundResult['success'] ? 'listing_success' : 'listing_error']
                = $refundResult['message'];
        }

        header('Location: dashboard.php?view=commands&command=refunds');
        exit();
    }

    if ($action === 'review_rental_refund_request') {
        $reportIdInput = trim((string) ($_POST['report_id'] ?? ''));
        $reportId = $reportIdInput === '' ? false : filter_var($reportIdInput, FILTER_VALIDATE_INT);
        $decision = (string) ($_POST['decision'] ?? '');
        $adminNote = trim((string) ($_POST['admin_note'] ?? ''));
        if (!$reportId || $reportId < 1) {
            $_SESSION['listing_error'] = 'Choose a valid renter refund request.';
        } else {
            $refundReview = reviewRentalPaymentRefundRequest(
                $pdo,
                (int) $reportId,
                (int) $_SESSION['user_id'],
                $decision,
                $adminNote
            );
            $_SESSION[$refundReview['success'] ? 'listing_success' : 'listing_error']
                = $refundReview['message'];
        }

        header('Location: dashboard.php?view=commands&command=refunds');
        exit();
    }

    if (in_array($action, ['approve_owner_application', 'reject_owner_application'], true)) {
        $userIdInput = trim((string) ($_POST['user_id'] ?? ''));
        $userId = $userIdInput === '' ? null : filter_var($userIdInput, FILTER_VALIDATE_INT);
        $reviewNote = trim((string) ($_POST['admin_note'] ?? ''));
        if (!$userId || $userId < 1 || mb_strlen($reviewNote) > 1000) {
            $_SESSION['listing_error'] = 'Choose a valid host application and provide a review note of 1,000 characters or fewer.';
        } elseif ($action === 'reject_owner_application' && $reviewNote === '') {
            $_SESSION['listing_error'] = 'Add a short reason when rejecting a host application.';
        } else {
            $pdo->beginTransaction();
            try {
                $applicationStmt = $pdo->prepare(
                    'SELECT status, government_id_file, ownership_proof_file
                     FROM owner_applications WHERE user_id = :user_id FOR UPDATE'
                );
                $applicationStmt->execute(['user_id' => $userId]);
                $ownerApplication = $applicationStmt->fetch();
                if (!$ownerApplication || $ownerApplication['status'] !== 'Pending') {
                    $pdo->rollBack();
                    $_SESSION['listing_error'] = 'That host application is no longer awaiting review.';
                } elseif (
                    !$ownerApplication['government_id_file']
                    || !$ownerApplication['ownership_proof_file']
                ) {
                    $pdo->rollBack();
                    $_SESSION['listing_error'] = 'The application is missing verification documents and cannot be reviewed.';
                } elseif ($action === 'approve_owner_application') {
                    $accountStmt = $pdo->prepare(
                        "UPDATE users SET role = 'Property owner'
                         WHERE id = :user_id AND role = 'Renter' AND status = 'active'"
                    );
                    $accountStmt->execute(['user_id' => $userId]);
                    if ($accountStmt->rowCount() !== 1) {
                        $pdo->rollBack();
                        $_SESSION['listing_error'] = 'This account is no longer eligible for host approval.';
                    } else {
                        $reviewStmt = $pdo->prepare(
                            "UPDATE owner_applications
                             SET status = 'Approved', admin_note = NULL,
                                 reviewed_at = CURRENT_TIMESTAMP, reviewed_by = :reviewed_by,
                                 government_id_file = NULL, ownership_proof_file = NULL
                             WHERE user_id = :user_id AND status = 'Pending'"
                        );
                        $reviewStmt->execute([
                            'reviewed_by' => (int) $_SESSION['user_id'],
                            'user_id' => $userId,
                        ]);
                        if ($reviewStmt->rowCount() !== 1) {
                            throw new RuntimeException('The host approval could not be completed safely.');
                        }
                        $pdo->commit();
                        deleteOwnerApplicationDocuments([
                            $ownerApplication['government_id_file'],
                            $ownerApplication['ownership_proof_file'],
                        ]);
                        $_SESSION['listing_success'] = 'Host application approved. The account now has property-owner access.';
                    }
                } else {
                    $reviewStmt = $pdo->prepare(
                        "UPDATE owner_applications
                         SET status = 'Rejected', admin_note = :admin_note,
                             reviewed_at = CURRENT_TIMESTAMP, reviewed_by = :reviewed_by,
                             government_id_file = NULL, ownership_proof_file = NULL
                         WHERE user_id = :user_id AND status = 'Pending'"
                    );
                    $reviewStmt->execute([
                        'admin_note' => $reviewNote,
                        'reviewed_by' => (int) $_SESSION['user_id'],
                        'user_id' => $userId,
                    ]);
                    if ($reviewStmt->rowCount() !== 1) {
                        throw new RuntimeException('The host rejection could not be completed safely.');
                    }
                    $pdo->commit();
                    deleteOwnerApplicationDocuments([
                        $ownerApplication['government_id_file'],
                        $ownerApplication['ownership_proof_file'],
                    ]);
                    $_SESSION['listing_success'] = 'Host application rejected. The applicant can submit updated documents.';
                }
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $exception;
            }
        }

        header('Location: dashboard.php?view=requests');
        exit();
    }

    if (in_array($action, ['approve_rental_request', 'reject_rental_request'], true)) {
        $requestIdInput = trim((string) ($_POST['request_id'] ?? ''));
        $requestId = $requestIdInput === '' ? null : filter_var($requestIdInput, FILTER_VALIDATE_INT);
        if (!$requestId || $requestId < 1) {
            $_SESSION['listing_error'] = 'Choose a valid rental request to review.';
        } elseif ($action === 'reject_rental_request') {
            $requestCheck = $pdo->prepare(
                'SELECT rental_requests.status, listings.submitted_by
                 FROM rental_requests
                 INNER JOIN listings ON listings.id = rental_requests.listing_id
                 WHERE rental_requests.id = :id'
            );
            $requestCheck->execute(['id' => $requestId]);
            $requestToReject = $requestCheck->fetch();
            if ($requestToReject && $requestToReject['status'] === 'Pending' && $requestToReject['submitted_by'] !== null) {
                $_SESSION['listing_error'] = 'The homeowner handles rental requests for this listing.';
            } else {
                $reject = $pdo->prepare(
                    "UPDATE rental_requests SET status = 'Rejected'
                     WHERE id = :id AND status = 'Pending'
                       AND EXISTS (
                           SELECT 1 FROM listings
                           WHERE listings.id = rental_requests.listing_id
                             AND listings.submitted_by IS NULL
                       )"
                );
                $reject->execute(['id' => $requestId]);
                $_SESSION['listing_success'] = $reject->rowCount()
                    ? 'Rental request rejected.'
                    : 'That rental request is no longer awaiting review.';
            }
        } else {
            $pdo->beginTransaction();
            try {
                $requestStmt = $pdo->prepare(
                    'SELECT rental_requests.id, rental_requests.listing_id, rental_requests.status,
                            listings.submitted_by
                     FROM rental_requests
                     INNER JOIN listings ON listings.id = rental_requests.listing_id
                     WHERE rental_requests.id = :id
                     FOR UPDATE'
                );
                $requestStmt->execute(['id' => $requestId]);
                $rentalRequest = $requestStmt->fetch();

                if (!$rentalRequest || $rentalRequest['status'] !== 'Pending') {
                    $pdo->rollBack();
                    $_SESSION['listing_error'] = 'That rental request is no longer awaiting review.';
                } elseif ($rentalRequest['submitted_by'] !== null) {
                    $pdo->rollBack();
                    $_SESSION['listing_error'] = 'The homeowner handles rental requests for this listing.';
                } else {
                    $listingStmt = $pdo->prepare(
                        'SELECT status FROM listings WHERE id = :id FOR UPDATE'
                    );
                    $listingStmt->execute(['id' => $rentalRequest['listing_id']]);
                    $rentalListing = $listingStmt->fetch();

                    if (!$rentalListing || $rentalListing['status'] !== 'Available') {
                        $pdo->rollBack();
                        $_SESSION['listing_error'] = 'This home is no longer available to rent.';
                    } else {
                        $approveRequest = $pdo->prepare(
                            "UPDATE rental_requests SET status = 'Awaiting Booking Fee'
                             WHERE id = :id AND status = 'Pending'"
                        );
                        $approveRequest->execute(['id' => $requestId]);
                        if ($approveRequest->rowCount() !== 1) {
                            throw new RuntimeException('The rental request could not be accepted safely.');
                        }
                        $pdo->commit();
                        $_SESSION['listing_success'] = 'Rental request accepted. The home will be reserved only after the renter submits the demo booking-fee payment.';
                    }
                }
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $exception;
            }
        }

        header('Location: dashboard.php?view=requests');
        exit();
    }

    if (in_array($action, ['approve_submission', 'reject_submission'], true)) {
        $listingIdInput = trim((string) ($_POST['listing_id'] ?? ''));
        $listingId = $listingIdInput === '' ? null : filter_var($listingIdInput, FILTER_VALIDATE_INT);
        if (!$listingId || $listingId < 1) {
            $_SESSION['listing_error'] = 'Choose a valid submission to review.';
        } else {
            $reviewStatus = $action === 'approve_submission' ? 'Available' : 'Rejected';
            $review = $pdo->prepare(
                'UPDATE listings
                 SET status = :status
                 WHERE id = :id AND status = :pending AND submitted_by IS NOT NULL'
            );
            $review->execute([
                'status' => $reviewStatus,
                'id' => $listingId,
                'pending' => 'Pending',
            ]);
            $_SESSION['listing_success'] = $review->rowCount()
                ? ($action === 'approve_submission'
                    ? 'Submission approved and published on the homepage.'
                    : 'Submission rejected.')
                : 'That submission is no longer awaiting review.';
        }

        header('Location: dashboard.php?view=requests');
        exit();
    }

    if ($action === 'review_edit_request') {
        $editRequestInput = trim((string) ($_POST['edit_request_id'] ?? ''));
        $editRequestId = $editRequestInput === '' ? null : filter_var($editRequestInput, FILTER_VALIDATE_INT);
        if (!$editRequestId || $editRequestId < 1) {
            $_SESSION['listing_error'] = 'Choose a valid edit request to review.';
        } else {
            $reviewEditRequest = $pdo->prepare(
                "UPDATE listing_edit_requests
                 SET status = 'Reviewed'
                 WHERE id = :id AND status = 'Pending'"
            );
            $reviewEditRequest->execute(['id' => $editRequestId]);
            $_SESSION['listing_success'] = $reviewEditRequest->rowCount()
                ? 'Edit request marked as reviewed.'
                : 'That edit request is no longer awaiting review.';
        }

        header('Location: dashboard.php?view=requests');
        exit();
    }

    if ($action === 'review_listing_edit') {
        $editIdInput = trim((string) ($_POST['edit_submission_id'] ?? ''));
        $editId = $editIdInput === '' ? false : filter_var($editIdInput, FILTER_VALIDATE_INT);
        $decision = (string) ($_POST['decision'] ?? '');
        if (!$editId || $editId < 1 || !in_array($decision, ['approve', 'reject'], true)) {
            $_SESSION['listing_error'] = 'Choose a valid listing edit decision.';
        } elseif ($decision === 'reject') {
            $rejectEdit = $pdo->prepare(
                "UPDATE listing_edit_submissions
                 SET status = 'Rejected'
                 WHERE id = :id AND status = 'Pending'"
            );
            $rejectEdit->execute(['id' => $editId]);
            $_SESSION['listing_success'] = $rejectEdit->rowCount()
                ? 'Listing changes rejected. The current home listing was left unchanged.'
                : 'That listing edit is no longer awaiting review.';
        } else {
            $pdo->beginTransaction();
            try {
                $editStmt = $pdo->prepare(
                    "SELECT id, listing_id, user_id, title, description, address, city,
                            property_type, price, bedrooms, bathrooms, floors, image_url, status
                     FROM listing_edit_submissions
                     WHERE id = :id
                     FOR UPDATE"
                );
                $editStmt->execute(['id' => $editId]);
                $editSubmission = $editStmt->fetch();
                if (!$editSubmission || $editSubmission['status'] !== 'Pending') {
                    $pdo->rollBack();
                    $_SESSION['listing_error'] = 'That listing edit is no longer awaiting review.';
                } else {
                    $currentStmt = $pdo->prepare(
                        'SELECT id, submitted_by, status FROM listings WHERE id = :id FOR UPDATE'
                    );
                    $currentStmt->execute(['id' => $editSubmission['listing_id']]);
                    $currentListing = $currentStmt->fetch();
                    if (
                        !$currentListing
                        || (int) $currentListing['submitted_by'] !== (int) $editSubmission['user_id']
                        || !in_array($currentListing['status'], ['Available', 'Rejected'], true)
                    ) {
                        $pdo->rollBack();
                        $_SESSION['listing_error'] = 'The listing changed or is no longer eligible. The proposed edits were not applied.';
                    } else {
                        $applyEdit = $pdo->prepare(
                            'UPDATE listings
                             SET title = :title, description = :description, address = :address,
                                 city = :city, property_type = :property_type, price = :price,
                                 bedrooms = :bedrooms, bathrooms = :bathrooms, floors = :floors, image_url = :image_url,
                                 status = CASE WHEN status = :rejected_status THEN :available_status ELSE status END
                             WHERE id = :listing_id AND submitted_by = :user_id'
                        );
                        $applyEdit->execute([
                            'title' => $editSubmission['title'],
                            'description' => $editSubmission['description'],
                            'address' => $editSubmission['address'],
                            'city' => $editSubmission['city'],
                            'property_type' => $editSubmission['property_type'],
                            'price' => $editSubmission['price'],
                            'bedrooms' => $editSubmission['bedrooms'],
                            'bathrooms' => $editSubmission['bathrooms'],
                            'floors' => $editSubmission['floors'],
                            'image_url' => $editSubmission['image_url'],
                            'rejected_status' => 'Rejected',
                            'available_status' => 'Available',
                            'listing_id' => $editSubmission['listing_id'],
                            'user_id' => $editSubmission['user_id'],
                        ]);
                        $approveEdit = $pdo->prepare(
                            "UPDATE listing_edit_submissions SET status = 'Approved'
                             WHERE id = :id AND status = 'Pending'"
                        );
                        $approveEdit->execute(['id' => $editId]);
                        if ($approveEdit->rowCount() !== 1) {
                            throw new RuntimeException('The listing edit approval could not be completed safely.');
                        }
                        $pdo->commit();
                        $_SESSION['listing_success'] = 'Listing changes approved and published.';
                    }
                }
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $exception;
            }
        }

        header('Location: dashboard.php?view=requests');
        exit();
    }

    if ($action === 'delete') {
        $listingIdInput = trim((string) ($_POST['listing_id'] ?? ''));
        $listingId = $listingIdInput === '' ? null : filter_var($listingIdInput, FILTER_VALIDATE_INT);
        if (!$listingId || $listingId < 1) {
            $_SESSION['listing_error'] = 'Choose a valid listing to remove.';
        } else {
            $delete = $pdo->prepare('DELETE FROM listings WHERE id = :id');
            $delete->execute(['id' => $listingId]);
            $_SESSION['listing_success'] = $delete->rowCount()
                ? 'Listing removed.'
                : 'That listing could not be found.';
        }

        header('Location: dashboard.php');
        exit();
    }

    if ($action === 'save') {
        $listingIdInput = trim((string) ($_POST['listing_id'] ?? ''));
        $listingId = $listingIdInput === '' ? null : filter_var($listingIdInput, FILTER_VALIDATE_INT);
        $title = trim((string) ($_POST['title'] ?? ''));
        $description = trim((string) ($_POST['description'] ?? ''));
        $address = trim((string) ($_POST['address'] ?? ''));
        $city = trim((string) ($_POST['city'] ?? ''));
        $propertyType = (string) ($_POST['property_type'] ?? '');
        $status = (string) ($_POST['status'] ?? '');
        $priceInput = trim((string) ($_POST['price'] ?? ''));
        $bedroomsInput = trim((string) ($_POST['bedrooms'] ?? ''));
        $bathroomsInput = trim((string) ($_POST['bathrooms'] ?? ''));
        $floorsInput = trim((string) ($_POST['floors'] ?? ''));
        $ownerIdInput = trim((string) ($_POST['owner_id'] ?? ''));
        $imageUrl = trim((string) ($_POST['image_url'] ?? ''));

        $price = filter_var($priceInput, FILTER_VALIDATE_FLOAT);
        $bedrooms = filter_var($bedroomsInput, FILTER_VALIDATE_INT);
        $bathrooms = filter_var($bathroomsInput, FILTER_VALIDATE_INT);
        $floors = filter_var($floorsInput, FILTER_VALIDATE_INT);
        $ownerId = $ownerIdInput === '' ? null : filter_var($ownerIdInput, FILTER_VALIDATE_INT);
        $errors = [];

        if ($listingId === false || ($listingId !== null && $listingId < 1)) {
            $errors[] = 'The listing ID is invalid.';
        }
        if ($title === '' || mb_strlen($title) > 120) {
            $errors[] = 'Enter a listing title (up to 120 characters).';
        }
        if ($description === '') {
            $errors[] = 'Enter a description for the property.';
        }
        if ($address === '' || mb_strlen($address) > 255) {
            $errors[] = 'Enter a valid street address (up to 255 characters).';
        }
        if ($city === '' || mb_strlen($city) > 120) {
            $errors[] = 'Enter a valid city (up to 120 characters).';
        }
        if ($price === false || $price < 0) {
            $errors[] = 'Enter a valid non-negative price.';
        }
        if ($bedrooms === false || $bedrooms < 0 || $bedrooms > 255) {
            $errors[] = 'Enter a valid number of bedrooms.';
        }
        if ($bathrooms === false || $bathrooms < 0 || $bathrooms > 255) {
            $errors[] = 'Enter a valid number of bathrooms.';
        }
        if ($floors === false || $floors < 1 || $floors > 255) {
            $errors[] = 'Enter a valid number of floors.';
        }
        if ($ownerId === false || ($ownerId !== null && $ownerId < 1)) {
            $errors[] = 'Choose a valid property-owner account.';
        }
        if ($price !== false && $price > 9999999999.99) {
            $errors[] = 'The price is too large.';
        }
        if (!in_array($propertyType, $propertyTypes, true)) {
            $errors[] = 'Choose a valid property type.';
        }
        if (!in_array($status, $listingStatuses, true)) {
            $errors[] = 'Choose a valid listing status.';
        }
        $currentListing = null;
        if ($listingId) {
            $currentStmt = $pdo->prepare('SELECT status, submitted_by FROM listings WHERE id = :id');
            $currentStmt->execute(['id' => $listingId]);
            $currentListing = $currentStmt->fetch();
            if (!$currentListing) {
                $errors[] = 'The listing you are editing no longer exists.';
            }
            if (
                $currentListing
                && (
                    ($currentListing['status'] === 'Reserved' && $status !== 'Reserved')
                    || ($currentListing['status'] !== 'Reserved' && $status === 'Reserved')
                )
            ) {
                $errors[] = 'Reserved status is managed by the rental payment verification workflow.';
            }
            if (
                $currentListing
                && $currentListing['submitted_by'] !== null
                && $currentListing['status'] === 'Pending'
                && $status !== 'Pending'
            ) {
                $errors[] = 'Use the review buttons to approve or reject a submitted home.';
            }
            if (
                $currentListing
                && (int) ($currentListing['submitted_by'] ?? 0) !== (int) ($ownerId ?? 0)
                && in_array($currentListing['status'], ['Reserved', 'Rented'], true)
            ) {
                $errors[] = 'The owner cannot be changed while a home is reserved or rented.';
            }
            if (
                $currentListing
                && (int) ($currentListing['submitted_by'] ?? 0) !== (int) ($ownerId ?? 0)
            ) {
                $activeRentalStmt = $pdo->prepare(
                    "SELECT COUNT(*) FROM rental_requests
                     WHERE listing_id = :listing_id
                       AND status NOT IN ('Completed', 'Rejected', 'Cancelled')"
                );
                $activeRentalStmt->execute(['listing_id' => $listingId]);
                if ((int) $activeRentalStmt->fetchColumn() > 0) {
                    $errors[] = 'Resolve the active rental request before changing this listing’s owner.';
                }
            }
        } elseif ($status === 'Reserved') {
            $errors[] = 'New listings cannot be created with reserved status.';
        }

        if ($ownerId !== null) {
            $ownerCheck = $pdo->prepare(
                "SELECT id, status FROM users
                 WHERE id = :owner_id AND LOWER(role) = 'property owner'
                 LIMIT 1"
            );
            $ownerCheck->execute(['owner_id' => $ownerId]);
            $selectedOwner = $ownerCheck->fetch();
            $sameExistingOwner = $currentListing
                && (int) ($currentListing['submitted_by'] ?? 0) === $ownerId;
            if (
                !$selectedOwner
                || ($selectedOwner['status'] !== 'active' && !$sameExistingOwner)
            ) {
                $errors[] = 'Choose an active property-owner account.';
            }
        }

        if ($errors) {
            $_SESSION['listing_error'] = implode(' ', $errors);
            $_SESSION['listing_form'] = $_POST;
            header('Location: dashboard.php?view=commands&command=add_listing' . ($listingId ? '&edit=' . $listingId : '') . '#listing-form');
            exit();
        }

        $values = [
            'title' => $title,
            'description' => $description,
            'address' => $address,
            'city' => $city,
            'property_type' => $propertyType,
            'price' => $price,
            'bedrooms' => $bedrooms,
            'bathrooms' => $bathrooms,
            'floors' => $floors,
            'status' => $status,
            'submitted_by' => $ownerId,
        ];

        if ($listingId) {
            $values['id'] = $listingId;
            $save = $pdo->prepare(
                'UPDATE listings
                 SET title = :title, description = :description, address = :address,
                     city = :city, property_type = :property_type, price = :price,
                     bedrooms = :bedrooms, bathrooms = :bathrooms, floors = :floors,
                     submitted_by = :submitted_by,
                     status = :status
                 WHERE id = :id'
            );
            $save->execute($values);
            $_SESSION['listing_success'] = 'Listing updated.';
        } else {
            $save = $pdo->prepare(
                'INSERT INTO listings
                    (title, description, address, city, property_type, price, bedrooms, bathrooms, floors, status, submitted_by)
                 VALUES
                    (:title, :description, :address, :city, :property_type, :price, :bedrooms, :bathrooms, :floors, :status, :submitted_by)'
            );
            $save->execute($values);
            $_SESSION['listing_success'] = 'Listing added.';
        }

        unset($_SESSION['listing_form']);
        header('Location: dashboard.php');
        exit();
    }

    $_SESSION['listing_error'] = 'Choose a valid listing action.';
    header('Location: dashboard.php');
    exit();
}

$flashError = $_SESSION['listing_error'] ?? null;
$flashSuccess = $_SESSION['listing_success'] ?? null;
$formValues = $_SESSION['listing_form'] ?? [];
unset($_SESSION['listing_error'], $_SESSION['listing_success'], $_SESSION['listing_form']);

$editIdInput = trim((string) ($_GET['edit'] ?? ''));
$editId = $editIdInput === '' ? null : filter_var($editIdInput, FILTER_VALIDATE_INT);
$editingListing = null;
if ($editId) {
    $editStmt = $pdo->prepare('SELECT * FROM listings WHERE id = :id');
    $editStmt->execute(['id' => $editId]);
    $editingListing = $editStmt->fetch();
    if (!$editingListing) {
        $flashError = 'The listing you selected no longer exists.';
        $editId = null;
    }
}
if ($formValues) {
    $editingListing = $formValues;
    $editId = !empty($formValues['listing_id']) ? (int) $formValues['listing_id'] : null;
}

$filterStatus = (string) ($_GET['status'] ?? '');
if (!in_array($filterStatus, array_merge([''], $listingStatuses), true)) {
    $filterStatus = '';
}
$dashboardView = (string) ($_GET['view'] ?? 'listings');
if (!in_array($dashboardView, ['listings', 'requests', 'commands', 'users', 'staff'], true)) {
    $dashboardView = 'listings';
}
$commandAction = (string) ($_GET['command'] ?? '');
if (!in_array($commandAction, ['', 'add_listing', 'assign_owner', 'listing_overview', 'user_reports', 'listing_decisions', 'refunds'], true)) {
    $commandAction = '';
}
$assignmentListingIdInput = $_GET['listing_id'] ?? '';
$assignmentListingId = is_scalar($assignmentListingIdInput)
    ? filter_var((string) $assignmentListingIdInput, FILTER_VALIDATE_INT)
    : false;
if ($assignmentListingId === false || $assignmentListingId < 1) {
    $assignmentListingId = null;
}
if ($dashboardView === 'commands' && $commandAction === 'listing_decisions') {
    $dashboardView = 'requests';
}
$userSearchInput = $_GET['user_q'] ?? '';
$userSearch = is_scalar($userSearchInput) ? trim((string) $userSearchInput) : '';
$userRoleInput = $_GET['user_role'] ?? '';
$userRoleFilter = is_scalar($userRoleInput) ? (string) $userRoleInput : '';
if (!in_array($userRoleFilter, ['', 'Renter', 'Property owner'], true)) {
    $userRoleFilter = '';
}
$userStatusInput = $_GET['user_status'] ?? '';
$userStatusFilter = is_scalar($userStatusInput) ? (string) $userStatusInput : '';
if (!in_array($userStatusFilter, ['', 'active', 'suspended'], true)) {
    $userStatusFilter = '';
}
$userAccounts = [];
$userAccountTotal = 0;
if ($dashboardView === 'users') {
    $accountBaseCondition = "LOWER(TRIM(role)) IN ('renter', 'property owner')";
    $accountCountStmt = $pdo->query("SELECT COUNT(*) FROM users WHERE $accountBaseCondition");
    $userAccountTotal = (int) $accountCountStmt->fetchColumn();

    $accountConditions = [$accountBaseCondition];
    $accountParams = [];
    if ($userRoleFilter !== '') {
        $accountConditions[] = 'LOWER(TRIM(role)) = LOWER(:role)';
        $accountParams['role'] = $userRoleFilter;
    }
    if ($userStatusFilter !== '') {
        $accountConditions[] = 'status = :status';
        $accountParams['status'] = $userStatusFilter;
    }
    if ($userSearch !== '') {
        $accountConditions[] = '(full_name LIKE :name_search OR email LIKE :email_search)';
        $accountParams['name_search'] = '%' . $userSearch . '%';
        $accountParams['email_search'] = '%' . $userSearch . '%';
    }

    $userAccountsStmt = $pdo->prepare(
        'SELECT id, full_name, email, role, status
         FROM users
         WHERE ' . implode(' AND ', $accountConditions) . '
         ORDER BY role, full_name, id'
    );
    $userAccountsStmt->execute($accountParams);
    $userAccounts = $userAccountsStmt->fetchAll();
}
$staffSearchInput = $_GET['staff_q'] ?? '';
$staffSearch = is_scalar($staffSearchInput) ? trim((string) $staffSearchInput) : '';
$staffStatusInput = $_GET['staff_status'] ?? '';
$staffStatusFilter = is_scalar($staffStatusInput) ? (string) $staffStatusInput : '';
if (!in_array($staffStatusFilter, ['', 'active', 'suspended'], true)) {
    $staffStatusFilter = '';
}
$staffAccounts = [];
$staffAccountTotal = 0;
if ($dashboardView === 'staff') {
    $staffBaseCondition = "LOWER(TRIM(role)) IN ('admin', 'curator admin', 'senior curator admin')";
    $staffCountStmt = $pdo->query("SELECT COUNT(*) FROM users WHERE $staffBaseCondition");
    $staffAccountTotal = (int) $staffCountStmt->fetchColumn();

    $staffConditions = [$staffBaseCondition];
    $staffParams = [];
    if ($staffStatusFilter !== '') {
        $staffConditions[] = 'status = :status';
        $staffParams['status'] = $staffStatusFilter;
    }
    if ($staffSearch !== '') {
        $staffConditions[] = '(full_name LIKE :name_search OR email LIKE :email_search)';
        $staffParams['name_search'] = '%' . $staffSearch . '%';
        $staffParams['email_search'] = '%' . $staffSearch . '%';
    }

    $staffAccountsStmt = $pdo->prepare(
        'SELECT id, full_name, email, role, status
         FROM users
         WHERE ' . implode(' AND ', $staffConditions) . '
         ORDER BY role, full_name, id'
    );
    $staffAccountsStmt->execute($staffParams);
    $staffAccounts = $staffAccountsStmt->fetchAll();
}
if ($editId || $formValues) {
    $dashboardView = 'commands';
    $commandAction = 'add_listing';
}
$search = trim((string) ($_GET['q'] ?? ''));

$stats = $pdo->query(
    "SELECT COUNT(*) AS total,
            COALESCE(SUM(status = 'Available'), 0) AS available,
            COALESCE(SUM(status = 'Pending'), 0) AS pending,
            COALESCE(SUM(status = 'Rejected'), 0) AS rejected,
            COALESCE(SUM(status = 'Rented'), 0) AS rented
     FROM listings"
)->fetch();

$pendingSubmissions = $pdo->query(
    "SELECT listings.id, listings.title, listings.description, listings.address, listings.city,
            listings.property_type, listings.price, listings.bedrooms, listings.bathrooms, listings.floors,
            listings.created_at, users.full_name AS submitter_name,
            users.email AS submitter_email
     FROM listings
     INNER JOIN users ON users.id = listings.submitted_by
     WHERE listings.status = 'Pending' AND listings.submitted_by IS NOT NULL
     ORDER BY listings.created_at ASC, listings.id ASC"
)->fetchAll();

$pendingOwnerApplications = $pdo->query(
    "SELECT owner_applications.user_id, owner_applications.submitted_at,
            users.full_name AS applicant_name, users.email AS applicant_email
     FROM owner_applications
     INNER JOIN users ON users.id = owner_applications.user_id
     WHERE owner_applications.status = 'Pending'
     ORDER BY owner_applications.submitted_at ASC, owner_applications.user_id ASC"
)->fetchAll();

$pendingRentalRequests = $pdo->query(
    "SELECT rental_requests.id AS request_id, rental_requests.message,
            rental_requests.check_in_date, rental_requests.check_out_date,
            rental_requests.created_at AS request_created_at,
            listings.id AS listing_id, listings.title, listings.address, listings.city,
            listings.property_type, listings.price, listings.status AS listing_status,
            users.full_name AS renter_name, users.email AS renter_email
     FROM rental_requests
     INNER JOIN listings ON listings.id = rental_requests.listing_id
     INNER JOIN users ON users.id = rental_requests.user_id
     WHERE rental_requests.status = 'Pending'
       AND listings.submitted_by IS NULL
     ORDER BY rental_requests.created_at ASC, rental_requests.id ASC"
)->fetchAll();

$pendingPaymentReports = $pdo->query(
    "SELECT rental_payment_reports.id AS report_id, rental_payment_reports.payment_type,
            rental_payment_reports.due_date, rental_payment_reports.amount,
            rental_payment_reports.payment_method, rental_payment_reports.reference,
            rental_payment_reports.provider_checkout_id, rental_payment_reports.gateway_status,
            rental_payment_reports.submitted_at, rental_requests.id AS request_id,
            listings.title, users.full_name AS renter_name
     FROM rental_payment_reports
     INNER JOIN rental_requests ON rental_requests.id = rental_payment_reports.rental_request_id
     INNER JOIN listings ON listings.id = rental_requests.listing_id
     INNER JOIN users ON users.id = rental_requests.user_id
     WHERE rental_payment_reports.status = 'Pending'
     ORDER BY rental_payment_reports.submitted_at ASC, rental_payment_reports.id ASC"
)->fetchAll();

$pendingDemoBookingFeeReports = $pdo->query(
    "SELECT rental_booking_fee_submissions.id AS submission_id,
            rental_booking_fee_submissions.amount,
            rental_booking_fee_submissions.payment_method,
            rental_booking_fee_submissions.submitted_at,
            rental_requests.id AS request_id,
            rental_requests.check_in_date, rental_requests.check_out_date,
            listings.id AS listing_id, listings.title, listings.price,
            users.full_name AS renter_name, users.email AS renter_email,
            owners.full_name AS owner_name
     FROM rental_booking_fee_submissions
     INNER JOIN rental_requests ON rental_requests.id = rental_booking_fee_submissions.rental_request_id
     INNER JOIN listings ON listings.id = rental_requests.listing_id
     INNER JOIN users ON users.id = rental_requests.user_id
     LEFT JOIN users AS owners ON owners.id = listings.submitted_by
     WHERE rental_booking_fee_submissions.status = 'PendingAdminReview'
       AND rental_requests.status = 'Booking Fee Under Review'
       AND listings.status = 'Reserved'
     ORDER BY rental_booking_fee_submissions.submitted_at ASC,
              rental_booking_fee_submissions.id ASC"
)->fetchAll();

$pendingPayouts = $pdo->query(
    "SELECT rental_payment_reports.id AS report_id, rental_payment_reports.payment_type,
            rental_payment_reports.due_date, rental_payment_reports.amount,
            rental_payment_reports.reference AS payment_reference,
            rental_payment_reports.payment_method,
            rental_payment_reports.reviewed_at, listings.title,
            users.full_name AS renter_name, owners.full_name AS owner_name,
            owners.email AS owner_email
     FROM rental_payment_reports
     INNER JOIN rental_requests ON rental_requests.id = rental_payment_reports.rental_request_id
     INNER JOIN listings ON listings.id = rental_requests.listing_id
     INNER JOIN users ON users.id = rental_requests.user_id
     INNER JOIN users AS owners ON owners.id = listings.submitted_by
     WHERE rental_payment_reports.status = 'Verified'
       AND rental_payment_reports.payout_status = 'Pending'
     ORDER BY rental_payment_reports.reviewed_at ASC, rental_payment_reports.id ASC"
)->fetchAll();

$refundablePayments = $pdo->query(
    "SELECT rental_payment_reports.id AS report_id, rental_payment_reports.payment_type,
            rental_payment_reports.due_date, rental_payment_reports.amount,
            rental_payment_reports.payment_method, rental_payment_reports.reference AS payment_reference,
            rental_payment_reports.payout_status, rental_payment_reports.payout_reference,
            rental_payment_reports.refund_request_status,
            rental_payment_reports.refund_request_note,
            rental_requests.id AS request_id, listings.title,
            users.full_name AS renter_name, users.email AS renter_email,
            owners.full_name AS owner_name
     FROM rental_payment_reports
     INNER JOIN rental_requests ON rental_requests.id = rental_payment_reports.rental_request_id
     INNER JOIN listings ON listings.id = rental_requests.listing_id
     INNER JOIN users ON users.id = rental_requests.user_id
     LEFT JOIN users AS owners ON owners.id = listings.submitted_by
     WHERE rental_payment_reports.status = 'Verified'
     ORDER BY rental_payment_reports.reviewed_at DESC, rental_payment_reports.id DESC
     LIMIT 100"
)->fetchAll();

$pendingRefundRequests = $pdo->query(
    "SELECT rental_payment_reports.id AS report_id, rental_payment_reports.payment_type,
            rental_payment_reports.due_date, rental_payment_reports.amount,
            rental_payment_reports.payment_method, rental_payment_reports.reference AS payment_reference,
            rental_payment_reports.refund_request_note, rental_payment_reports.refund_requested_at,
            rental_requests.id AS request_id, listings.title,
            renters.full_name AS renter_name, renters.email AS renter_email,
            owners.full_name AS owner_name
     FROM rental_payment_reports
     INNER JOIN rental_requests ON rental_requests.id = rental_payment_reports.rental_request_id
     INNER JOIN listings ON listings.id = rental_requests.listing_id
     INNER JOIN users AS renters ON renters.id = rental_requests.user_id
     LEFT JOIN users AS owners ON owners.id = listings.submitted_by
     WHERE rental_payment_reports.status = 'Verified'
       AND rental_payment_reports.refund_request_status = 'Pending'
       AND rental_payment_reports.refund_reference IS NULL
     ORDER BY rental_payment_reports.refund_requested_at ASC, rental_payment_reports.id ASC"
)->fetchAll();

$refundedPayments = $pdo->query(
    "SELECT rental_payment_reports.id AS report_id, rental_payment_reports.payment_type,
            rental_payment_reports.due_date, rental_payment_reports.amount,
            rental_payment_reports.payment_method, rental_payment_reports.reference AS payment_reference,
            rental_payment_reports.refund_reference, rental_payment_reports.refund_note,
            rental_payment_reports.refunded_at, rental_payment_reports.refund_admin_override, listings.title,
            renters.full_name AS renter_name, admins.full_name AS admin_name
     FROM rental_payment_reports
     INNER JOIN rental_requests ON rental_requests.id = rental_payment_reports.rental_request_id
     INNER JOIN listings ON listings.id = rental_requests.listing_id
     INNER JOIN users AS renters ON renters.id = rental_requests.user_id
     LEFT JOIN users AS admins ON admins.id = rental_payment_reports.refunded_by
     WHERE rental_payment_reports.status = 'Refunded'
     ORDER BY rental_payment_reports.refunded_at DESC, rental_payment_reports.id DESC
     LIMIT 100"
)->fetchAll();

$pendingEditRequests = $pdo->query(
    "SELECT listing_edit_requests.id AS edit_request_id, listing_edit_requests.message,
            listing_edit_requests.created_at AS request_created_at,
            listings.id AS listing_id, listings.title, listings.address, listings.city,
            users.full_name AS submitter_name, users.email AS submitter_email
     FROM listing_edit_requests
     INNER JOIN listings ON listings.id = listing_edit_requests.listing_id
     INNER JOIN users ON users.id = listing_edit_requests.user_id
     WHERE listing_edit_requests.status = 'Pending'
     ORDER BY listing_edit_requests.created_at ASC, listing_edit_requests.id ASC"
)->fetchAll();

$pendingListingEdits = $pdo->query(
    "SELECT listing_edit_submissions.id AS edit_submission_id,
            listing_edit_submissions.title AS proposed_title,
            listing_edit_submissions.description AS proposed_description,
            listing_edit_submissions.address AS proposed_address,
            listing_edit_submissions.city AS proposed_city,
            listing_edit_submissions.property_type AS proposed_property_type,
            listing_edit_submissions.price AS proposed_price,
            listing_edit_submissions.bedrooms AS proposed_bedrooms,
            listing_edit_submissions.bathrooms AS proposed_bathrooms,
            listing_edit_submissions.floors AS proposed_floors,
            listing_edit_submissions.image_url AS proposed_image_url,
            listing_edit_submissions.created_at AS request_created_at,
            listings.id AS listing_id, listings.title AS current_title,
            users.full_name AS owner_name, users.email AS owner_email
     FROM listing_edit_submissions
     INNER JOIN listings ON listings.id = listing_edit_submissions.listing_id
     INNER JOIN users ON users.id = listing_edit_submissions.user_id
     WHERE listing_edit_submissions.status = 'Pending'
     ORDER BY listing_edit_submissions.created_at ASC, listing_edit_submissions.id ASC"
)->fetchAll();

$currentOwnerId = (int) ($editingListing['submitted_by'] ?? $editingListing['owner_id'] ?? 0);
$ownerAccountsStmt = $pdo->prepare(
    "SELECT id, full_name, email, status
     FROM users
     WHERE LOWER(role) = 'property owner'
       AND (status = 'active' OR id = :current_owner_id)
     ORDER BY status, full_name"
);
$ownerAccountsStmt->execute(['current_owner_id' => $currentOwnerId]);
$ownerAccounts = $ownerAccountsStmt->fetchAll();

$pendingUserReportCount = (int) $pdo->query(
    "SELECT COUNT(*) FROM user_reports WHERE status = 'Pending'"
)->fetchColumn();
$reportListingIdInput = $_GET['report_listing_id'] ?? '';
$reportListingId = is_scalar($reportListingIdInput)
    ? filter_var((string) $reportListingIdInput, FILTER_VALIDATE_INT)
    : false;
if ($reportListingId === false || $reportListingId < 1) {
    $reportListingId = null;
}
$reportListingTitle = null;
$filteredPendingUserReportCount = $pendingUserReportCount;
if ($reportListingId !== null) {
    $reportListingStmt = $pdo->prepare('SELECT title FROM listings WHERE id = :listing_id');
    $reportListingStmt->execute(['listing_id' => $reportListingId]);
    $reportListingTitle = $reportListingStmt->fetchColumn() ?: null;

    $filteredPendingReportStmt = $pdo->prepare(
        "SELECT COUNT(*) FROM user_reports
         WHERE status = 'Pending' AND listing_id = :listing_id"
    );
    $filteredPendingReportStmt->execute(['listing_id' => $reportListingId]);
    $filteredPendingUserReportCount = (int) $filteredPendingReportStmt->fetchColumn();
}
$userReportsSql = "SELECT user_reports.id AS report_id, user_reports.reason, user_reports.details,
                          user_reports.status, user_reports.review_note, user_reports.created_at,
                          user_reports.reviewed_at, reported.id AS reported_user_id,
                          reported.full_name AS reported_name, reported.email AS reported_email,
                          reported.status AS reported_account_status,
                          reporters.full_name AS reporter_name, reporters.email AS reporter_email,
                          listings.id AS listing_id, listings.title AS listing_title,
                          reviewers.full_name AS reviewer_name
                   FROM user_reports
                   INNER JOIN users AS reported ON reported.id = user_reports.reported_user_id
                   LEFT JOIN users AS reporters ON reporters.id = user_reports.reporter_id
                   LEFT JOIN users AS reviewers ON reviewers.id = user_reports.reviewed_by
                   LEFT JOIN listings ON listings.id = user_reports.listing_id";
if ($reportListingId !== null) {
    $userReportsSql .= ' WHERE user_reports.listing_id = :listing_id';
}
$userReportsSql .= ' ORDER BY (user_reports.status = \'Pending\') DESC, user_reports.created_at DESC LIMIT 100';
$userReportsStmt = $pdo->prepare($userReportsSql);
if ($reportListingId !== null) {
    $userReportsStmt->bindValue(':listing_id', $reportListingId, PDO::PARAM_INT);
}
$userReportsStmt->execute();
$userReports = $userReportsStmt->fetchAll();
$suspendedUsers = $pdo->query(
    "SELECT id, full_name, email
     FROM users
     WHERE status = 'suspended'
       AND LOWER(role) NOT IN ('admin', 'curator admin', 'senior curator admin')
     ORDER BY full_name"
)->fetchAll();

$overdueRentPeriods = getOverdueRentalPaymentPeriods($pdo);

$where = [];
$params = [];
if ($filterStatus !== '') {
    $where[] = 'listings.status = :status';
    $params['status'] = $filterStatus;
}
if ($search !== '') {
    $where[] = '(listings.title LIKE :title_search OR listings.city LIKE :city_search OR listings.address LIKE :address_search)';
    $term = '%' . $search . '%';
    $params['title_search'] = $term;
    $params['city_search'] = $term;
    $params['address_search'] = $term;
}
$listingSql = 'SELECT listings.id, listings.title, listings.address, listings.city,
                      listings.property_type, listings.price, listings.bedrooms,
                      listings.bathrooms, listings.floors, listings.status,
                      listings.created_at, listings.submitted_by, users.full_name AS submitter_name
               FROM listings
               LEFT JOIN users ON users.id = listings.submitted_by'
    . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
    . ' ORDER BY listings.created_at DESC, listings.id DESC';
$listingStmt = $pdo->prepare($listingSql);
$listingStmt->execute($params);
$listings = $listingStmt->fetchAll();

$listingOverview = [];
if ($dashboardView === 'commands' && $commandAction === 'listing_overview') {
    $listingOverview = $pdo->query(
        "SELECT listings.id, listings.title, listings.address, listings.city,
                listings.status, listings.submitted_by,
                owners.full_name AS owner_name, owners.email AS owner_email,
                current_request.id AS rental_request_id,
                (SELECT COUNT(*) FROM user_reports WHERE user_reports.listing_id = listings.id) AS report_count,
                renters.full_name AS renter_name, renters.email AS renter_email
         FROM listings
         LEFT JOIN users AS owners ON owners.id = listings.submitted_by
         LEFT JOIN rental_requests AS current_request
           ON current_request.id = (
               SELECT MAX(requests.id)
               FROM rental_requests AS requests
               WHERE requests.listing_id = listings.id
                 AND requests.status = 'Approved'
                 AND listings.status = 'Rented'
           )
         LEFT JOIN users AS renters ON renters.id = current_request.user_id
         ORDER BY listings.title ASC, listings.id ASC"
    )->fetchAll();
}

$outstandingRentPeriodsByRequest = [];
if ($dashboardView === 'commands' && $commandAction === 'listing_overview') {
    foreach (getOutstandingRentalPaymentPeriods($pdo) as $outstandingPeriod) {
        $outstandingRentPeriodsByRequest[(int) $outstandingPeriod['request_id']][] = $outstandingPeriod;
    }
}
$rentWarningTodayDate = (new DateTimeImmutable('today', new DateTimeZone('Asia/Manila')))->format('Y-m-d');
$rentWarningCutoffDate = (new DateTimeImmutable($rentWarningTodayDate, new DateTimeZone('Asia/Manila')))
    ->modify('+7 days')
    ->format('Y-m-d');

$value = static function (string $key, $default = '') use ($editingListing) {
    return $editingListing[$key] ?? $default;
};
$escape = static function ($value): string {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
};

$pageTitle = 'Admin Dashboard - RentEase';
$bodyClass = 'dashboard-body';
include __DIR__ . '/includes/header.php';
?>

<div class="dashboard-layout">
    <aside class="dashboard-sidebar">
        <a class="dashboard-brand" href="dashboard.php">
            <span class="badge-icon">R</span>
            <span>RentEase<small>Admin workspace</small></span>
        </a>
        <div class="sidebar-label">WORKSPACE</div>
        <nav class="dashboard-navigation" aria-label="Dashboard sections">
            <a class="sidebar-link <?php echo $dashboardView === 'listings' ? 'active' : ''; ?>" href="dashboard.php?view=listings">
                <i class="fa-solid fa-house"></i> Listings
            </a>
            <a class="sidebar-link <?php echo $dashboardView === 'requests' ? 'active' : ''; ?>" href="dashboard.php?view=requests">
                <i class="fa-solid fa-inbox"></i> Requests
                <?php $requestCount = count($pendingOwnerApplications) + count($pendingRentalRequests) + count($pendingSubmissions) + count($pendingEditRequests) + count($pendingListingEdits) + count($pendingDemoBookingFeeReports) + count($overdueRentPeriods); ?>
                <?php if ($requestCount > 0): ?>
                    <span class="sidebar-count"><?php echo $requestCount; ?></span>
                <?php endif; ?>
            </a>
            <a class="sidebar-link <?php echo $dashboardView === 'users' ? 'active' : ''; ?>" href="dashboard.php?view=users" <?php echo $dashboardView === 'users' ? 'aria-current="page"' : ''; ?>>
                <i class="fa-solid fa-users" aria-hidden="true"></i> Users
            </a>
            <a class="sidebar-link <?php echo $dashboardView === 'staff' ? 'active' : ''; ?>" href="dashboard.php?view=staff" <?php echo $dashboardView === 'staff' ? 'aria-current="page"' : ''; ?>>
                <i class="fa-solid fa-user-shield" aria-hidden="true"></i> Staff
            </a>
            <a class="sidebar-link <?php echo $dashboardView === 'commands' ? 'active' : ''; ?>" href="dashboard.php?view=commands">
                <i class="fa-solid fa-terminal" aria-hidden="true"></i> Commands
                <?php $commandAttentionCount = $pendingUserReportCount + count($refundablePayments); ?>
                <?php if ($commandAttentionCount > 0): ?>
                    <span class="sidebar-count"><?php echo $commandAttentionCount; ?></span>
                <?php endif; ?>
            </a>
        </nav>
        <div class="sidebar-account">
            <span class="account-avatar"><?php echo $escape(mb_strtoupper(mb_substr((string) ($_SESSION['user_name'] ?? 'A'), 0, 1))); ?></span>
            <span class="account-details">
                <strong><?php echo $escape($_SESSION['user_name'] ?? 'Administrator'); ?></strong>
                <small><?php echo $escape($_SESSION['user_role'] ?? 'Admin'); ?></small>
            </span>
            <a class="sign-out-link" href="auth.php?action=logout" aria-label="Sign out" title="Sign out" onclick="return confirm('Are you sure you want to sign out?');">
                <i class="fa-solid fa-arrow-right-from-bracket"></i>
            </a>
        </div>
    </aside>

    <main class="dashboard-main">
        <header class="dashboard-topbar">
            <div>
                <p class="eyebrow">ADMIN DASHBOARD</p>
                <h1><?php echo $dashboardView === 'requests'
                    ? 'Requests'
                    : ($dashboardView === 'commands'
                        ? 'Commands'
                        : ($dashboardView === 'users' ? 'Users' : ($dashboardView === 'staff' ? 'Staff' : 'Listings'))); ?></h1>
                <p class="dashboard-subtitle"><?php echo $dashboardView === 'requests'
                    ? 'Review host applications, home submissions, and requests for admin-managed homes. Hosts review requests for their own homes.'
                    : ($dashboardView === 'commands'
                        ? ($commandAction === 'refunds'
                            ? 'Review renter refund requests and record refunds sent outside RentEase.'
                            : ($commandAction === ''
                                ? 'Choose a command to get started.'
                                : 'Create or update property listings.'))
                        : ($dashboardView === 'users'
                            ? 'View renter and homeowner roles and account status.'
                            : ($dashboardView === 'staff'
                                ? 'View administrator and staff roles and account status.'
                                : 'Manage your homes and keep every detail up to date.'))); ?></p>
            </div>
            <?php if ($dashboardView === 'listings'): ?>
                <a class="dashboard-primary-button" href="dashboard.php?view=commands&amp;command=add_listing#listing-form">
                    <i class="fa-solid fa-plus"></i> Add a property
                </a>
            <?php endif; ?>
        </header>

        <?php if ($flashError): ?>
            <div class="alert alert-danger" role="alert"><?php echo $escape($flashError); ?></div>
        <?php endif; ?>
        <?php if ($flashSuccess): ?>
            <div class="alert alert-success" role="status"><?php echo $escape($flashSuccess); ?></div>
        <?php endif; ?>

        <?php if ($dashboardView === 'commands'): ?>
            <nav class="commands-row" aria-label="Admin commands">
                <details class="command-dropdown" name="admin-commands">
                    <summary><i class="fa-solid fa-plus" aria-hidden="true"></i> Add listing <i class="fa-solid fa-chevron-down command-dropdown-chevron" aria-hidden="true"></i></summary>
                    <div class="command-dropdown-menu">
                        <a href="dashboard.php?view=commands&amp;command=add_listing">Create a new listing</a>
                        <a href="dashboard.php?view=listings">View listing inventory</a>
                    </div>
                </details>
                <details class="command-dropdown" name="admin-commands">
                    <summary>
                        <i class="fa-solid fa-money-bill-transfer" aria-hidden="true"></i> Payment refunds
                        <?php if ($pendingRefundRequests): ?><span class="sidebar-count"><?php echo count($pendingRefundRequests); ?></span><?php endif; ?>
                        <i class="fa-solid fa-chevron-down command-dropdown-chevron" aria-hidden="true"></i>
                    </summary>
                    <div class="command-dropdown-menu">
                        <a href="dashboard.php?view=commands&amp;command=refunds#admin-refund-title">
                            Review verified payments and refund requests<?php echo $pendingRefundRequests ? ' (' . count($pendingRefundRequests) . ' pending)' : ''; ?>
                        </a>
                    </div>
                </details>
                <details class="command-dropdown" name="admin-commands">
                    <summary><i class="fa-solid fa-user-tag" aria-hidden="true"></i> Listing owner <i class="fa-solid fa-chevron-down command-dropdown-chevron" aria-hidden="true"></i></summary>
                    <div class="command-dropdown-menu">
                        <a href="dashboard.php?view=commands&amp;command=assign_owner">Assign or change an owner</a>
                        <a href="dashboard.php?view=commands&amp;command=add_listing">Add a listing with an owner</a>
                    </div>
                </details>
                <details class="command-dropdown" name="admin-commands">
                    <summary><i class="fa-solid fa-house-user" aria-hidden="true"></i> Listing overview <i class="fa-solid fa-chevron-down command-dropdown-chevron" aria-hidden="true"></i></summary>
                    <div class="command-dropdown-menu">
                        <a href="dashboard.php?view=commands&amp;command=listing_overview">View owners and renters</a>
                        <a href="dashboard.php?view=listings">Open property inventory</a>
                    </div>
                </details>
                <details class="command-dropdown" name="admin-commands">
                    <summary>
                        <i class="fa-solid fa-flag" aria-hidden="true"></i> User reports
                        <?php if ($pendingUserReportCount > 0): ?><span class="sidebar-count"><?php echo $pendingUserReportCount; ?></span><?php endif; ?>
                        <i class="fa-solid fa-chevron-down command-dropdown-chevron" aria-hidden="true"></i>
                    </summary>
                    <div class="command-dropdown-menu">
                        <a href="dashboard.php?view=commands&amp;command=user_reports#user-reports-panel">
                            Review reports<?php echo $pendingUserReportCount > 0 ? ' (' . $pendingUserReportCount . ' pending)' : ''; ?>
                        </a>
                        <a href="dashboard.php?view=commands&amp;command=user_reports#suspended-accounts-panel">Manage suspended accounts</a>
                    </div>
                </details>
                <details class="command-dropdown" name="admin-commands">
                    <summary><i class="fa-solid fa-list-check" aria-hidden="true"></i> Listing decisions <i class="fa-solid fa-chevron-down command-dropdown-chevron" aria-hidden="true"></i></summary>
                    <div class="command-dropdown-menu">
                        <a href="dashboard.php?view=requests">Open all requests</a>
                        <?php if ($pendingOwnerApplications): ?><a href="dashboard.php?view=requests#owner-application-title">Host applications (<?php echo count($pendingOwnerApplications); ?>)</a><?php endif; ?>
                        <?php if ($pendingRentalRequests): ?><a href="dashboard.php?view=requests#rental-review-title">Rental requests (<?php echo count($pendingRentalRequests); ?>)</a><?php endif; ?>
                        <?php if ($pendingSubmissions): ?><a href="dashboard.php?view=requests#review-queue-title">Home submissions (<?php echo count($pendingSubmissions); ?>)</a><?php endif; ?>
                        <?php if ($pendingDemoBookingFeeReports): ?><a href="dashboard.php?view=requests#admin-demo-booking-fee-title">Demo booking-fee reports (<?php echo count($pendingDemoBookingFeeReports); ?>)</a><?php endif; ?>
                        <?php if ($pendingPaymentReports): ?><a href="dashboard.php?view=requests#admin-payment-review-title">Payment reports (<?php echo count($pendingPaymentReports); ?>)</a><?php endif; ?>
                        <?php if ($overdueRentPeriods): ?><a href="dashboard.php?view=requests#admin-overdue-rent-title">Overdue rent (<?php echo count($overdueRentPeriods); ?>)</a><?php endif; ?>
                        <?php if ($pendingPayouts): ?><a href="dashboard.php?view=requests#admin-owner-payout-title">Owner payouts (<?php echo count($pendingPayouts); ?>)</a><?php endif; ?>
                        <?php if ($pendingEditRequests): ?><a href="dashboard.php?view=requests#edit-request-title">Listing edit requests (<?php echo count($pendingEditRequests); ?>)</a><?php endif; ?>
                        <?php if ($pendingListingEdits): ?><a href="dashboard.php?view=requests#listing-edits-title">Listing edits (<?php echo count($pendingListingEdits); ?>)</a><?php endif; ?>
                    </div>
                </details>
            </nav>
        <?php endif; ?>

        <?php if ($dashboardView === 'requests'): ?>
        <?php if ($pendingOwnerApplications): ?>
            <section class="review-queue owner-application-queue" aria-labelledby="owner-application-title">
                <div class="review-queue-heading">
                    <div>
                        <p class="eyebrow">HOST VERIFICATION</p>
                        <h2 id="owner-application-title">Host applications awaiting approval</h2>
                        <p>Review both documents before granting property-owner access.</p>
                    </div>
                    <span class="review-count"><?php echo count($pendingOwnerApplications); ?> to review</span>
                </div>
                <div class="owner-application-list">
                    <?php foreach ($pendingOwnerApplications as $ownerApplication): ?>
                        <article class="owner-application-item">
                            <div>
                                <h3><?php echo $escape($ownerApplication['applicant_name']); ?></h3>
                                <p class="review-submitter"><?php echo $escape($ownerApplication['applicant_email']); ?></p>
                                <p class="rental-review-date">Submitted <?php echo $escape($ownerApplication['submitted_at']); ?></p>
                                <div class="owner-application-documents">
                                    <a class="text-action" href="owner-documents.php?user_id=<?php echo (int) $ownerApplication['user_id']; ?>&amp;type=identity">
                                        <i class="fa-regular fa-id-card" aria-hidden="true"></i> Download government ID
                                    </a>
                                    <a class="text-action" href="owner-documents.php?user_id=<?php echo (int) $ownerApplication['user_id']; ?>&amp;type=ownership">
                                        <i class="fa-regular fa-file-lines" aria-hidden="true"></i> Download ownership proof
                                    </a>
                                </div>
                                <div class="owner-application-actions">
                                    <form method="POST" action="dashboard.php" onsubmit="return confirm('Approve this host application and grant property-owner access?');">
                                        <input type="hidden" name="csrf_token" value="<?php echo $escape($csrfToken); ?>">
                                        <input type="hidden" name="action" value="approve_owner_application">
                                        <input type="hidden" name="user_id" value="<?php echo (int) $ownerApplication['user_id']; ?>">
                                        <button type="submit" class="review-approve">
                                            <i class="fa-solid fa-check" aria-hidden="true"></i> Approve host
                                        </button>
                                    </form>
                                    <form method="POST" action="dashboard.php" onsubmit="return confirm('Reject this host application? The applicant can apply again with updated documents.');">
                                        <input type="hidden" name="csrf_token" value="<?php echo $escape($csrfToken); ?>">
                                        <input type="hidden" name="action" value="reject_owner_application">
                                        <input type="hidden" name="user_id" value="<?php echo (int) $ownerApplication['user_id']; ?>">
                                        <label class="owner-application-note-label">
                                            Reason for rejection
                                            <textarea name="admin_note" maxlength="1000" rows="2" required></textarea>
                                        </label>
                                        <button type="submit" class="review-reject">
                                            <i class="fa-solid fa-xmark" aria-hidden="true"></i> Reject application
                                        </button>
                                    </form>
                                </div>
                            </div>
                        </article>
                    <?php endforeach; ?>
                </div>
            </section>
        <?php endif; ?>

        <?php if ($pendingRentalRequests): ?>
            <section class="rental-review-queue" aria-labelledby="rental-review-title">
                <div class="review-queue-heading">
                    <div>
                        <p class="eyebrow">RENTAL REQUESTS</p>
                        <h2 id="rental-review-title">People interested in renting</h2>
                        <p>These are requests for RentEase-managed homes. Hosts respond to requests for their own listings.</p>
                    </div>
                    <span class="review-count"><?php echo count($pendingRentalRequests); ?> to review</span>
                </div>
                <div class="rental-review-list">
                    <?php foreach ($pendingRentalRequests as $request): ?>
                        <article class="rental-review-item">
                            <div class="rental-review-details">
                                <div class="rental-review-heading">
                                    <div>
                                        <h3><?php echo $escape($request['title']); ?></h3>
                                        <p><?php echo $escape($request['address'] . ', ' . $request['city']); ?></p>
                                    </div>
                                    <a class="text-action" href="listing.php?id=<?php echo (int) $request['listing_id']; ?>" target="_blank" rel="noopener">
                                        View home <i class="fa-solid fa-arrow-up-right-from-square" aria-hidden="true"></i>
                                    </a>
                                </div>
                                <p class="rental-review-renter">
                                    Request from <strong><?php echo $escape($request['renter_name']); ?></strong>
                                    · <?php echo $escape($request['renter_email']); ?>
                                </p>
                                <p class="rental-review-price"><?php echo number_format((float) $request['price'], 2); ?></p>
                                <?php if (!empty($request['check_in_date']) && !empty($request['check_out_date'])): ?>
                                    <p class="rental-review-dates">
                                        Requested dates:
                                        <strong><?php echo $escape(date('M j, Y', strtotime($request['check_in_date']))); ?></strong>
                                        to
                                        <strong><?php echo $escape(date('M j, Y', strtotime($request['check_out_date']))); ?></strong>
                                    </p>
                                <?php endif; ?>
                                <?php if (!empty($request['message'])): ?>
                                    <p class="rental-review-message"><?php echo nl2br($escape($request['message'])); ?></p>
                                <?php endif; ?>
                                <p class="rental-review-date">Requested <?php echo $escape($request['request_created_at']); ?></p>
                                <div class="review-actions">
                                    <form method="POST" action="dashboard.php" onsubmit="return confirm('Accept this request and reserve the home while the renter submits a demo booking-fee report for admin review?');">
                                        <input type="hidden" name="csrf_token" value="<?php echo $escape($csrfToken); ?>">
                                        <input type="hidden" name="action" value="approve_rental_request">
                                        <input type="hidden" name="request_id" value="<?php echo (int) $request['request_id']; ?>">
                                        <button type="submit" class="review-approve">
                                            <i class="fa-solid fa-check" aria-hidden="true"></i> Accept and request demo fee report
                                        </button>
                                    </form>
                                    <form method="POST" action="dashboard.php" onsubmit="return confirm('Reject this rental request?');">
                                        <input type="hidden" name="csrf_token" value="<?php echo $escape($csrfToken); ?>">
                                        <input type="hidden" name="action" value="reject_rental_request">
                                        <input type="hidden" name="request_id" value="<?php echo (int) $request['request_id']; ?>">
                                        <button type="submit" class="review-reject">
                                            <i class="fa-solid fa-xmark" aria-hidden="true"></i> Reject
                                        </button>
                                    </form>
                                </div>
                            </div>
                        </article>
                    <?php endforeach; ?>
                </div>
            </section>
        <?php endif; ?>

        <?php if ($pendingDemoBookingFeeReports): ?>
            <section class="rental-review-queue" aria-labelledby="admin-demo-booking-fee-title">
                <div class="review-queue-heading">
                    <div>
                        <p class="eyebrow">DEMO REPORT REVIEW</p>
                        <h2 id="admin-demo-booking-fee-title">Demo booking-fee reports</h2>
                        <p>These are demo submissions only. No money was collected. For homeowner listings, approval forwards the report to the homeowner; RentEase-managed rentals are approved by the admin.</p>
                    </div>
                    <span class="review-count"><?php echo count($pendingDemoBookingFeeReports); ?> to review</span>
                </div>
                <div class="rental-review-list">
                    <?php foreach ($pendingDemoBookingFeeReports as $submission): ?>
                        <article class="rental-review-item">
                            <div class="rental-review-details">
                                <h3><?php echo $escape($submission['title']); ?> · Demo booking fee</h3>
                                <p>From <strong><?php echo $escape($submission['renter_name']); ?></strong>
                                    · <?php echo $escape($submission['renter_email']); ?>
                                    · Amount <strong><?php echo number_format((float) $submission['amount'], 2); ?></strong>
                                </p>
                                <p>For <?php echo $submission['owner_name'] !== null
                                    ? 'homeowner <strong>' . $escape($submission['owner_name']) . '</strong>'
                                    : '<strong>RentEase-managed home</strong>'; ?>
                                    · Selected method: <?php echo $escape($submission['payment_method']); ?>
                                    · Submitted <?php echo $escape(date('M j, Y g:i A', strtotime($submission['submitted_at']))); ?>
                                </p>
                                <?php if (!empty($submission['check_in_date']) && !empty($submission['check_out_date'])): ?>
                                    <p>
                                        Rental dates:
                                        <?php echo $escape(date('M j, Y', strtotime($submission['check_in_date']))); ?>
                                        – <?php echo $escape(date('M j, Y', strtotime($submission['check_out_date']))); ?>
                                        · <?php echo number_format((float) $submission['price'], 2); ?> / month
                                    </p>
                                <?php endif; ?>
                                <div class="review-actions">
                                    <form method="POST" action="dashboard.php?view=requests" onsubmit="return confirm('<?php echo $submission['owner_name'] !== null
                                        ? 'Approve this demo report and forward it to the homeowner?'
                                        : 'Approve this report and the RentEase-managed rental?'; ?> No money was collected.');">
                                        <input type="hidden" name="csrf_token" value="<?php echo $escape($csrfToken); ?>">
                                        <input type="hidden" name="action" value="review_demo_booking_fee_report">
                                        <input type="hidden" name="submission_id" value="<?php echo (int) $submission['submission_id']; ?>">
                                        <input type="hidden" name="decision" value="approve">
                                        <button type="submit" class="review-approve">
                                            <i class="fa-solid fa-check" aria-hidden="true"></i>
                                            <?php echo $submission['owner_name'] !== null
                                                ? 'Approve and send to homeowner'
                                                : 'Approve rental and wait for rent'; ?>
                                        </button>
                                    </form>
                                    <form method="POST" action="dashboard.php?view=requests" onsubmit="return confirm('Reject this demo report? The renter can submit it again. No payment was collected.');">
                                        <input type="hidden" name="csrf_token" value="<?php echo $escape($csrfToken); ?>">
                                        <input type="hidden" name="action" value="review_demo_booking_fee_report">
                                        <input type="hidden" name="submission_id" value="<?php echo (int) $submission['submission_id']; ?>">
                                        <input type="hidden" name="decision" value="reject">
                                        <button type="submit" class="review-reject">
                                            <i class="fa-solid fa-xmark" aria-hidden="true"></i> Reject report
                                        </button>
                                    </form>
                                </div>
                            </div>
                        </article>
                    <?php endforeach; ?>
                </div>
            </section>
        <?php endif; ?>

        <?php if ($pendingPaymentReports): ?>
            <section class="rental-review-queue" aria-labelledby="admin-payment-review-title">
                <div class="review-queue-heading">
                    <div>
                        <p class="eyebrow">PAYMENT VERIFICATION</p>
                        <h2 id="admin-payment-review-title">Payment reports for RentEase-managed homes</h2>
                        <p>Verify Maya checkouts in Maya, and manually confirm other payments against the selected method and submitted reference.</p>
                    </div>
                    <span class="review-count"><?php echo count($pendingPaymentReports); ?> to verify</span>
                </div>
                <div class="rental-review-list">
                    <?php foreach ($pendingPaymentReports as $report): ?>
                        <article class="rental-review-item">
                            <div class="rental-review-details">
                                <h3><?php echo $escape($report['title']); ?> · <?php echo $escape($report['payment_type'] === 'BookingFee' ? 'Booking fee' : 'Monthly rent'); ?></h3>
                                <p>From <strong><?php echo $escape($report['renter_name']); ?></strong>
                                    · Amount <strong><?php echo number_format((float) $report['amount'], 2); ?></strong>
                                    <?php if ($report['due_date']): ?> · Due <?php echo $escape(date('M j, Y', strtotime($report['due_date']))); ?><?php endif; ?>
                                </p>
                                <p>Provider: <?php echo $report['provider_checkout_id'] ? 'Maya Checkout' : $escape($report['payment_method']); ?>
                                    · RentEase reference: <strong><?php echo $escape($report['reference']); ?></strong>
                                    <?php if ($report['provider_checkout_id']): ?> · Checkout ID: <?php echo $escape($report['provider_checkout_id']); ?><?php endif; ?>
                                </p>
                                <div class="review-actions">
                                    <form method="POST" action="dashboard.php?view=requests" onsubmit="return confirm('Confirm this payment was received and the submitted reference is valid?');">
                                        <input type="hidden" name="csrf_token" value="<?php echo $escape($csrfToken); ?>">
                                        <input type="hidden" name="action" value="review_rental_payment_report">
                                        <input type="hidden" name="report_id" value="<?php echo (int) $report['report_id']; ?>">
                                        <input type="hidden" name="decision" value="verify">
                                        <button type="submit" class="review-approve">Confirm payment received</button>
                                    </form>
                                    <form method="POST" action="dashboard.php?view=requests" onsubmit="return confirm('Confirm this payment was not received or the reference is invalid?');">
                                        <input type="hidden" name="csrf_token" value="<?php echo $escape($csrfToken); ?>">
                                        <input type="hidden" name="action" value="review_rental_payment_report">
                                        <input type="hidden" name="report_id" value="<?php echo (int) $report['report_id']; ?>">
                                        <input type="hidden" name="decision" value="reject">
                                        <button type="submit" class="review-reject">Mark not received</button>
                                    </form>
                                </div>
                            </div>
                        </article>
                    <?php endforeach; ?>
                </div>
            </section>
        <?php endif; ?>

        <?php if ($overdueRentPeriods): ?>
            <section class="rental-review-queue" aria-labelledby="admin-overdue-rent-title">
                <div class="review-queue-heading">
                    <div>
                        <p class="eyebrow">DEMO RENT REMINDERS</p>
                        <h2 id="admin-overdue-rent-title">Overdue rent</h2>
                        <p>Send an in-app demo reminder to renters with an outstanding balance past the seven-day grace period. No email or payment is sent.</p>
                    </div>
                    <span class="review-count"><?php echo count($overdueRentPeriods); ?> overdue</span>
                </div>
                <div class="rental-review-list">
                    <?php foreach ($overdueRentPeriods as $period): ?>
                        <?php
                        $reminderSentRecently = $period['last_reminder_at']
                            && strtotime((string) $period['last_reminder_at']) > time() - 86400;
                        ?>
                        <article class="rental-review-item">
                            <div class="rental-review-details">
                                <h3><?php echo $escape($period['title']); ?> · <?php echo number_format($period['balance'], 2); ?> PHP outstanding</h3>
                                <p>Renter <strong><?php echo $escape($period['renter_name']); ?></strong>
                                    · <?php echo $escape($period['renter_email']); ?>
                                </p>
                                <p>Rent due <?php echo $escape(date('M j, Y', strtotime($period['due_date']))); ?>
                                    · Past grace period since <?php echo $escape(date('M j, Y', strtotime($period['deadline']))); ?>
                                    <?php if ($period['pending_amount'] > 0): ?>
                                        · <?php echo number_format($period['pending_amount'], 2); ?> PHP payment report pending
                                    <?php endif; ?>
                                </p>
                                <?php if ($reminderSentRecently): ?>
                                    <p>Last demo reminder sent <?php echo $escape(date('M j, Y g:i A', strtotime((string) $period['last_reminder_at']))); ?>. You can resend after 24 hours.</p>
                                <?php endif; ?>
                                <form method="POST" action="dashboard.php?view=requests">
                                    <input type="hidden" name="csrf_token" value="<?php echo $escape($csrfToken); ?>">
                                    <input type="hidden" name="action" value="send_demo_overdue_rent_reminder">
                                    <input type="hidden" name="rental_request_id" value="<?php echo (int) $period['request_id']; ?>">
                                    <input type="hidden" name="due_date" value="<?php echo $escape($period['due_date']); ?>">
                                    <button type="submit" class="review-approve" <?php echo $reminderSentRecently ? 'disabled' : ''; ?>>
                                        <i class="fa-solid fa-bell" aria-hidden="true"></i>
                                        <?php echo $reminderSentRecently ? 'Reminder sent' : 'Send demo reminder'; ?>
                                    </button>
                                </form>
                            </div>
                        </article>
                    <?php endforeach; ?>
                </div>
            </section>
        <?php endif; ?>

        <?php if ($pendingPayouts): ?>
            <section class="rental-review-queue" aria-labelledby="admin-owner-payout-title">
                <div class="review-queue-heading">
                    <div>
                        <p class="eyebrow">OWNER PAYOUTS</p>
                        <h2 id="admin-owner-payout-title">Ready to release</h2>
                        <p>Send each verified payment to the homeowner through Maya Business Manager, then record its transfer reference here.</p>
                    </div>
                    <span class="review-count"><?php echo count($pendingPayouts); ?> to release</span>
                </div>
                <div class="rental-review-list">
                    <?php foreach ($pendingPayouts as $payout): ?>
                        <article class="rental-review-item">
                            <div class="rental-review-details">
                                <h3><?php echo $escape($payout['title']); ?> · <?php echo $escape($payout['payment_type'] === 'BookingFee' ? 'Booking fee' : 'Monthly rent'); ?></h3>
                                <p>From renter <strong><?php echo $escape($payout['renter_name']); ?></strong>
                                    · Pay homeowner <strong><?php echo $escape($payout['owner_name']); ?></strong>
                                    (<?php echo $escape($payout['owner_email']); ?>)
                                </p>
                                <p>Amount: <strong><?php echo number_format((float) $payout['amount'], 2); ?> PHP</strong>
                                    · Paid by: <?php echo $escape($payout['payment_method']); ?>
                                    · Payment reference: <?php echo $escape($payout['payment_reference']); ?>
                                    <?php if ($payout['due_date']): ?> · Due <?php echo $escape(date('M j, Y', strtotime($payout['due_date']))); ?><?php endif; ?>
                                </p>
                                <form method="POST" action="dashboard.php?view=requests" class="rental-payment-report-form" onsubmit="return confirm('Have you sent this payment to the homeowner and verified the transfer reference?');">
                                    <input type="hidden" name="csrf_token" value="<?php echo $escape($csrfToken); ?>">
                                    <input type="hidden" name="action" value="record_rental_payout">
                                    <input type="hidden" name="report_id" value="<?php echo (int) $payout['report_id']; ?>">
                                    <label>Owner-transfer reference
                                        <input name="payout_reference" maxlength="120" required>
                                    </label>
                                    <button type="submit" class="review-approve">Record payout sent</button>
                                </form>
                            </div>
                        </article>
                    <?php endforeach; ?>
                </div>
            </section>
        <?php endif; ?>

        <?php endif; ?>
        <?php if ($dashboardView === 'commands' && $commandAction === 'refunds'): ?>
        <section class="rental-review-queue" aria-labelledby="admin-refund-title">
            <div class="review-queue-heading">
                <div>
                    <p class="eyebrow">PAYMENT REFUNDS</p>
                    <h2 id="admin-refund-title">Verified payments and refunds</h2>
                    <p>Renter requests are allowed from 24 hours through 7 days after payment acceptance and require an eligible problem approved by an admin. For exceptions, admins can override the policy. Send the money outside RentEase first, then record its transfer reference. Demo submissions cannot be refunded because no money was collected.</p>
                </div>
                <span class="review-count"><?php echo count($refundablePayments); ?> eligible</span>
            </div>
            <div class="rental-review-list">
                        <?php foreach ($pendingRefundRequests as $refundRequest): ?>
                            <article class="rental-review-item">
                                <div class="rental-review-details">
                                    <h3><?php echo $escape($refundRequest['title']); ?> · <?php echo $escape($refundRequest['payment_type'] === 'BookingFee' ? 'Booking fee' : 'Monthly rent'); ?> refund request</h3>
                                    <p>From <strong><?php echo $escape($refundRequest['renter_name']); ?></strong>
                                        · Amount <strong><?php echo number_format((float) $refundRequest['amount'], 2); ?> PHP</strong>
                                        · Accepted method <?php echo $escape($refundRequest['payment_method']); ?>
                                    </p>
                                    <p>Problem reported: <?php echo $escape($refundRequest['refund_request_note']); ?>
                                        · Requested <?php echo $escape(date('M j, Y g:i A', strtotime($refundRequest['refund_requested_at']))); ?>
                                    </p>
                                    <div class="review-actions">
                                        <form method="POST" action="dashboard.php?view=commands&amp;command=refunds" onsubmit="return confirm('Approve this refund request? You must still send the money externally and record the transfer reference.');">
                                            <input type="hidden" name="csrf_token" value="<?php echo $escape($csrfToken); ?>">
                                            <input type="hidden" name="action" value="review_rental_refund_request">
                                            <input type="hidden" name="report_id" value="<?php echo (int) $refundRequest['report_id']; ?>">
                                            <input type="hidden" name="decision" value="approve">
                                            <button type="submit" class="review-approve">Approve refund request</button>
                                        </form>
                                        <form method="POST" action="dashboard.php?view=commands&amp;command=refunds" onsubmit="return confirm('Decline this refund request?');">
                                            <input type="hidden" name="csrf_token" value="<?php echo $escape($csrfToken); ?>">
                                            <input type="hidden" name="action" value="review_rental_refund_request">
                                            <input type="hidden" name="report_id" value="<?php echo (int) $refundRequest['report_id']; ?>">
                                            <input type="hidden" name="decision" value="reject">
                                            <label>Reason for declining
                                                <input name="admin_note" maxlength="500" required>
                                            </label>
                                            <button type="submit" class="review-reject">Decline request</button>
                                        </form>
                                    </div>
                                </div>
                            </article>
                        <?php endforeach; ?>
                <?php foreach ($refundablePayments as $payment): ?>
                    <article class="rental-review-item">
                        <div class="rental-review-details">
                            <h3><?php echo $escape($payment['title']); ?> · <?php echo $escape($payment['payment_type'] === 'BookingFee' ? 'Booking fee' : 'Monthly rent'); ?></h3>
                            <p>Renter <strong><?php echo $escape($payment['renter_name']); ?></strong>
                                · Amount paid <strong><?php echo number_format((float) $payment['amount'], 2); ?> PHP</strong>
                                · Method <?php echo $escape($payment['payment_method']); ?>
                            </p>
                            <p>Payment reference: <?php echo $escape($payment['payment_reference']); ?>
                                <?php if ($payment['due_date']): ?>
                                    · Rent due <?php echo $escape(date('M j, Y', strtotime($payment['due_date']))); ?>
                                <?php endif; ?>
                                <?php if ($payment['owner_name'] !== null): ?>
                                    · Homeowner <?php echo $escape($payment['owner_name']); ?>
                                <?php endif; ?>
                            </p>
                            <?php if ($payment['payout_status'] === 'PaidOut'): ?>
                                <p>This payment was already paid out to the homeowner (reference: <?php echo $escape($payment['payout_reference']); ?>). Reconcile the homeowner transfer before refunding the renter.</p>
                            <?php endif; ?>
                            <?php if ($payment['refund_request_status'] === 'Pending'): ?>
                                <p>A renter request is pending review above. Admin override is still available for an exceptional situation.</p>
                            <?php elseif ($payment['refund_request_status'] === 'Approved'): ?>
                                <p>The renter request is approved. Record the refund after sending it externally.</p>
                            <?php elseif ($payment['refund_request_status'] === 'Rejected'): ?>
                                <p>Previous refund request declined. An admin may still issue an exception refund.</p>
                            <?php endif; ?>
                            <form method="POST" action="dashboard.php?view=commands&amp;command=refunds" class="rental-payment-report-form" onsubmit="return confirm('Have you sent a full refund of <?php echo number_format((float) $payment['amount'], 2, '.', ','); ?> PHP to this renter? Recording it will mark the payment refunded and it will no longer count toward rent paid.');">
                                <input type="hidden" name="csrf_token" value="<?php echo $escape($csrfToken); ?>">
                                <input type="hidden" name="action" value="record_rental_refund">
                                <input type="hidden" name="report_id" value="<?php echo (int) $payment['report_id']; ?>">
                                <label>Refund action
                                    <select name="admin_override" required>
                                        <option value="" selected disabled>Choose action</option>
                                        <?php if ($payment['refund_request_status'] === 'Approved'): ?>
                                            <option value="0">Process approved renter request</option>
                                        <?php endif; ?>
                                        <option value="1">Admin exception override</option>
                                    </select>
                                </label>
                                <label>Refund transfer reference
                                    <input name="refund_reference" maxlength="120" required>
                                </label>
                                <label>Refund record note
                                    <input name="refund_note" maxlength="500" required>
                                </label>
                                <button type="submit" class="review-reject">Record refund sent</button>
                            </form>
                        </div>
                    </article>
                <?php endforeach; ?>
                <?php if (!$refundablePayments): ?>
                    <p class="owner-payment-empty">There are no verified payments eligible for a refund.</p>
                <?php endif; ?>
            </div>
        </section>

        <?php if ($refundedPayments): ?>
            <section class="rental-review-queue" aria-labelledby="admin-refunded-history-title">
                <div class="review-queue-heading">
                    <div>
                        <p class="eyebrow">REFUND HISTORY</p>
                        <h2 id="admin-refunded-history-title">Recorded refunds</h2>
                    </div>
                    <span class="review-count"><?php echo count($refundedPayments); ?> recorded</span>
                </div>
                <div class="rental-review-list">
                    <?php foreach ($refundedPayments as $refund): ?>
                        <article class="rental-review-item">
                            <div class="rental-review-details">
                                <h3><?php echo $escape($refund['title']); ?> · <?php echo $escape($refund['payment_type'] === 'BookingFee' ? 'Booking fee' : 'Monthly rent'); ?></h3>
                                <p>Refunded <strong><?php echo number_format((float) $refund['amount'], 2); ?> PHP</strong>
                                    to <?php echo $escape($refund['renter_name']); ?>
                                    · <?php echo $escape(date('M j, Y g:i A', strtotime($refund['refunded_at']))); ?>
                                </p>
                                <p>Refund transfer reference: <?php echo $escape($refund['refund_reference']); ?>
                                    · Recorded by <?php echo $escape($refund['admin_name'] ?? 'Admin account removed'); ?>
                                    · Reason: <?php echo $escape($refund['refund_note']); ?>
                                    <?php if ((int) $refund['refund_admin_override']): ?> · Admin exception override<?php endif; ?>
                                </p>
                            </div>
                        </article>
                    <?php endforeach; ?>
                </div>
            </section>
        <?php endif; ?>
        <?php endif; ?>

        <?php if ($dashboardView === 'requests'): ?>
        <?php if ($pendingSubmissions): ?>
            <section class="review-queue" aria-labelledby="review-queue-title">
                <div class="review-queue-heading">
                    <div>
                        <p class="eyebrow">ADMIN REVIEW</p>
                        <h2 id="review-queue-title">Home submissions awaiting approval</h2>
                        <p>Approve a submission to publish it on the homepage, or reject it.</p>
                    </div>
                    <span class="review-count"><?php echo count($pendingSubmissions); ?> to review</span>
                </div>
                <div class="review-queue-list">
                    <?php foreach ($pendingSubmissions as $submission): ?>
                        <article class="review-item">
                            <?php if (!empty($submission['image_url'])): ?>
                                <img class="review-image" src="<?php echo $escape($submission['image_url']); ?>" alt="" loading="lazy" referrerpolicy="no-referrer">
                            <?php else: ?>
                                <div class="review-image property-image-placeholder">
                                    <i class="fa-solid fa-house" aria-hidden="true"></i>
                                </div>
                            <?php endif; ?>
                            <div class="review-details">
                                <span class="property-type"><?php echo $escape($submission['property_type']); ?></span>
                                <h3><?php echo $escape($submission['title']); ?></h3>
                                <p><?php echo $escape($submission['address'] . ', ' . $submission['city']); ?></p>
                                <p class="review-submitter">
                                    Submitted by <?php echo $escape($submission['submitter_name']); ?>
                                    · <?php echo $escape($submission['submitter_email']); ?>
                                </p>
                                <div class="review-facts">
                                    <span><?php echo number_format((float) $submission['price'], 2); ?></span>
                                    <span><?php echo (int) $submission['bedrooms']; ?> beds</span>
                                    <span><?php echo $escape($submission['bathrooms']); ?> baths</span>
                                </div>
                                <p class="review-description"><?php echo $escape($submission['description']); ?></p>
                                <div class="review-actions">
                                    <form method="POST" action="dashboard.php" onsubmit="return confirm('Approve this home and publish it on the homepage?');">
                                        <input type="hidden" name="csrf_token" value="<?php echo $escape($csrfToken); ?>">
                                        <input type="hidden" name="action" value="approve_submission">
                                        <input type="hidden" name="listing_id" value="<?php echo (int) $submission['id']; ?>">
                                        <button type="submit" class="review-approve">
                                            <i class="fa-solid fa-check" aria-hidden="true"></i> Approve &amp; publish
                                        </button>
                                    </form>
                                    <form method="POST" action="dashboard.php" onsubmit="return confirm('Reject this home submission?');">
                                        <input type="hidden" name="csrf_token" value="<?php echo $escape($csrfToken); ?>">
                                        <input type="hidden" name="action" value="reject_submission">
                                        <input type="hidden" name="listing_id" value="<?php echo (int) $submission['id']; ?>">
                                        <button type="submit" class="review-reject">
                                            <i class="fa-solid fa-xmark" aria-hidden="true"></i> Reject
                                        </button>
                                    </form>
                                </div>
                            </div>
                        </article>
                    <?php endforeach; ?>
                </div>
            </section>
        <?php endif; ?>

        <?php if ($pendingEditRequests): ?>
            <section class="review-queue edit-request-queue" aria-labelledby="edit-request-title">
                <div class="review-queue-heading">
                    <div>
                        <p class="eyebrow">LISTING EDIT REQUESTS</p>
                        <h2 id="edit-request-title">Changes requested by users</h2>
                        <p>Contact the user or update the listing, then mark each request as reviewed.</p>
                    </div>
                    <span class="review-count"><?php echo count($pendingEditRequests); ?> to review</span>
                </div>
                <div class="edit-request-list">
                    <?php foreach ($pendingEditRequests as $editRequest): ?>
                        <article class="edit-request-item">
                            <div>
                                <div class="rental-review-heading">
                                    <div>
                                        <h3><?php echo $escape($editRequest['title']); ?></h3>
                                        <p><?php echo $escape($editRequest['address'] . ', ' . $editRequest['city']); ?></p>
                                    </div>
                                    <a class="text-action" href="dashboard.php?view=commands&edit=<?php echo (int) $editRequest['listing_id']; ?>#listing-form">
                                        Edit listing
                                    </a>
                                </div>
                                <p class="rental-review-renter">
                                    Requested by <strong><?php echo $escape($editRequest['submitter_name']); ?></strong>
                                    · <?php echo $escape($editRequest['submitter_email']); ?>
                                </p>
                                <p class="edit-request-message"><?php echo nl2br($escape($editRequest['message'])); ?></p>
                                <p class="rental-review-date">Requested <?php echo $escape($editRequest['request_created_at']); ?></p>
                                <form method="POST" action="dashboard.php">
                                    <input type="hidden" name="csrf_token" value="<?php echo $escape($csrfToken); ?>">
                                    <input type="hidden" name="action" value="review_edit_request">
                                    <input type="hidden" name="edit_request_id" value="<?php echo (int) $editRequest['edit_request_id']; ?>">
                                    <button type="submit" class="review-approve">
                                        <i class="fa-solid fa-check" aria-hidden="true"></i> Mark reviewed
                                    </button>
                                </form>
                            </div>
                        </article>
                    <?php endforeach; ?>
                </div>
            </section>
        <?php endif; ?>

        <?php if ($pendingListingEdits): ?>
            <section class="review-queue edit-request-queue" aria-labelledby="listing-edits-title">
                <div class="review-queue-heading">
                    <div>
                        <p class="eyebrow">LISTING CHANGES</p>
                        <h2 id="listing-edits-title">Home edits awaiting approval</h2>
                        <p>Review the proposed details. The current listing remains unchanged until approval.</p>
                    </div>
                    <span class="review-count"><?php echo count($pendingListingEdits); ?> to review</span>
                </div>
                <div class="edit-request-list">
                    <?php foreach ($pendingListingEdits as $edit): ?>
                        <article class="edit-request-item">
                            <div>
                                <div class="rental-review-heading">
                                    <div>
                                        <h3><?php echo $escape($edit['proposed_title']); ?></h3>
                                        <p>Editing: <?php echo $escape($edit['current_title']); ?></p>
                                    </div>
                                    <a class="text-action" href="listing.php?id=<?php echo (int) $edit['listing_id']; ?>" target="_blank" rel="noopener">
                                        View current home
                                    </a>
                                </div>
                                <p class="rental-review-renter">
                                    Updated by <strong><?php echo $escape($edit['owner_name']); ?></strong>
                                    · <?php echo $escape($edit['owner_email']); ?>
                                </p>
                                <?php if (!empty($edit['proposed_image_url'])): ?>
                                    <img class="review-image" src="<?php echo $escape($edit['proposed_image_url']); ?>" alt="" loading="lazy">
                                <?php endif; ?>
                                <p class="edit-request-message">
                                    <?php echo $escape($edit['proposed_address'] . ', ' . $edit['proposed_city']); ?><br>
                                    <?php echo $escape($edit['proposed_property_type']); ?> ·
                                    <?php echo (int) $edit['proposed_bedrooms']; ?> bedrooms ·
                                    <?php echo $escape($edit['proposed_bathrooms']); ?> bathrooms ·
                                    <?php echo (int) $edit['proposed_floors']; ?> floors ·
                                    <?php echo number_format((float) $edit['proposed_price'], 2); ?> / month
                                </p>
                                <p class="review-description"><?php echo nl2br($escape($edit['proposed_description'])); ?></p>
                                <p class="rental-review-date">Submitted <?php echo $escape($edit['request_created_at']); ?></p>
                                <div class="review-actions">
                                    <form method="POST" action="dashboard.php" onsubmit="return confirm('Approve and publish these listing changes?');">
                                        <input type="hidden" name="csrf_token" value="<?php echo $escape($csrfToken); ?>">
                                        <input type="hidden" name="action" value="review_listing_edit">
                                        <input type="hidden" name="edit_submission_id" value="<?php echo (int) $edit['edit_submission_id']; ?>">
                                        <input type="hidden" name="decision" value="approve">
                                        <button type="submit" class="review-approve">
                                            <i class="fa-solid fa-check" aria-hidden="true"></i> Approve changes
                                        </button>
                                    </form>
                                    <form method="POST" action="dashboard.php" onsubmit="return confirm('Reject these listing changes? The existing listing will remain as is.');">
                                        <input type="hidden" name="csrf_token" value="<?php echo $escape($csrfToken); ?>">
                                        <input type="hidden" name="action" value="review_listing_edit">
                                        <input type="hidden" name="edit_submission_id" value="<?php echo (int) $edit['edit_submission_id']; ?>">
                                        <input type="hidden" name="decision" value="reject">
                                        <button type="submit" class="review-reject">
                                            <i class="fa-solid fa-xmark" aria-hidden="true"></i> Reject
                                        </button>
                                    </form>
                                </div>
                            </div>
                        </article>
                    <?php endforeach; ?>
                </div>
            </section>
        <?php endif; ?>

        <?php if (!$pendingOwnerApplications && !$pendingRentalRequests && !$pendingSubmissions && !$pendingEditRequests && !$pendingListingEdits && !$pendingDemoBookingFeeReports && !$overdueRentPeriods): ?>
            <section class="requests-empty-state">
                <span><i class="fa-solid fa-inbox" aria-hidden="true"></i></span>
                <h2>You're all caught up</h2>
                <p>Host applications, home submissions, demo booking-fee reports, and requests for admin-managed homes will appear here. Hosts review requests for their own listings.</p>
            </section>
        <?php endif; ?>
        <?php endif; ?>

        <?php if ($dashboardView === 'users'): ?>
            <section class="listing-panel account-directory-panel" aria-labelledby="account-directory-title">
                <div class="panel-heading">
                    <div>
                        <h2 id="account-directory-title">Users &amp; homeowners</h2>
                        <p><?php echo count($userAccounts); ?> of <?php echo $userAccountTotal; ?> accounts</p>
                    </div>
                </div>
                <form class="listing-filters" method="GET" action="dashboard.php">
                    <input type="hidden" name="view" value="users">
                    <label class="search-field">
                        <i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
                        <input type="search" name="user_q" value="<?php echo $escape($userSearch); ?>" placeholder="Search by name or email" aria-label="Search users by name or email">
                    </label>
                    <select name="user_role" aria-label="Filter by role">
                        <option value="" <?php echo $userRoleFilter === '' ? 'selected' : ''; ?>>All roles</option>
                        <option value="Renter" <?php echo $userRoleFilter === 'Renter' ? 'selected' : ''; ?>>Renter</option>
                        <option value="Property owner" <?php echo $userRoleFilter === 'Property owner' ? 'selected' : ''; ?>>Property owner</option>
                    </select>
                    <select name="user_status" aria-label="Filter by account status">
                        <option value="" <?php echo $userStatusFilter === '' ? 'selected' : ''; ?>>All statuses</option>
                        <option value="active" <?php echo $userStatusFilter === 'active' ? 'selected' : ''; ?>>Active</option>
                        <option value="suspended" <?php echo $userStatusFilter === 'suspended' ? 'selected' : ''; ?>>Suspended</option>
                    </select>
                    <button type="submit" class="filter-button">Filter</button>
                    <?php if ($userSearch !== '' || $userRoleFilter !== '' || $userStatusFilter !== ''): ?>
                        <a class="clear-filter" href="dashboard.php?view=users">Clear</a>
                    <?php endif; ?>
                </form>

                <div class="account-directory-list">
                    <?php if (!$userAccounts): ?>
                        <p class="suspended-account-empty">
                            <?php echo $userSearch !== '' || $userRoleFilter !== '' || $userStatusFilter !== ''
                                ? 'No accounts match these filters.'
                                : 'No renter or property-owner accounts were found.'; ?>
                        </p>
                    <?php else: ?>
                        <?php foreach ($userAccounts as $userAccount): ?>
                            <?php
                            $accountStatus = (string) ($userAccount['status'] ?? '');
                            $accountStatusLabel = $accountStatus === 'active'
                                ? 'Active'
                                : ($accountStatus === 'suspended' ? 'Suspended' : 'Unknown');
                            ?>
                            <article class="account-directory-row">
                                <div class="account-directory-person">
                                    <strong><?php echo $escape($userAccount['full_name']); ?></strong>
                                    <a href="mailto:<?php echo $escape($userAccount['email']); ?>"><?php echo $escape($userAccount['email']); ?></a>
                                </div>
                                <div class="account-directory-badges">
                                    <span class="account-role-badge"><?php echo $escape($userAccount['role']); ?></span>
                                    <span class="status-badge account-status-<?php echo strtolower($accountStatusLabel); ?>">
                                        <?php echo $escape($accountStatusLabel); ?>
                                    </span>
                                </div>
                            </article>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </section>
        <?php endif; ?>

        <?php if ($dashboardView === 'staff'): ?>
            <section class="listing-panel account-directory-panel" aria-labelledby="staff-directory-title">
                <div class="panel-heading">
                    <div>
                        <h2 id="staff-directory-title">Admin &amp; staff accounts</h2>
                        <p><?php echo count($staffAccounts); ?> of <?php echo $staffAccountTotal; ?> accounts</p>
                    </div>
                </div>
                <form class="listing-filters" method="GET" action="dashboard.php">
                    <input type="hidden" name="view" value="staff">
                    <label class="search-field">
                        <i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
                        <input type="search" name="staff_q" value="<?php echo $escape($staffSearch); ?>" placeholder="Search by name or email" aria-label="Search staff by name or email">
                    </label>
                    <select name="staff_status" aria-label="Filter by account status">
                        <option value="" <?php echo $staffStatusFilter === '' ? 'selected' : ''; ?>>All statuses</option>
                        <option value="active" <?php echo $staffStatusFilter === 'active' ? 'selected' : ''; ?>>Active</option>
                        <option value="suspended" <?php echo $staffStatusFilter === 'suspended' ? 'selected' : ''; ?>>Suspended</option>
                    </select>
                    <button type="submit" class="filter-button">Filter</button>
                    <?php if ($staffSearch !== '' || $staffStatusFilter !== ''): ?>
                        <a class="clear-filter" href="dashboard.php?view=staff">Clear</a>
                    <?php endif; ?>
                </form>

                <div class="account-directory-list">
                    <?php if (!$staffAccounts): ?>
                        <p class="suspended-account-empty">
                            <?php echo $staffSearch !== '' || $staffStatusFilter !== ''
                                ? 'No staff accounts match these filters.'
                                : 'No administrator or staff accounts were found.'; ?>
                        </p>
                    <?php else: ?>
                        <?php foreach ($staffAccounts as $staffAccount): ?>
                            <?php
                            $staffAccountStatus = (string) ($staffAccount['status'] ?? '');
                            $staffStatusLabel = $staffAccountStatus === 'active'
                                ? 'Active'
                                : ($staffAccountStatus === 'suspended' ? 'Suspended' : 'Unknown');
                            ?>
                            <article class="account-directory-row">
                                <div class="account-directory-person">
                                    <strong><?php echo $escape($staffAccount['full_name']); ?></strong>
                                    <a href="mailto:<?php echo $escape($staffAccount['email']); ?>"><?php echo $escape($staffAccount['email']); ?></a>
                                </div>
                                <div class="account-directory-badges">
                                    <span class="account-role-badge"><?php echo $escape($staffAccount['role']); ?></span>
                                    <span class="status-badge account-status-<?php echo strtolower($staffStatusLabel); ?>">
                                        <?php echo $escape($staffStatusLabel); ?>
                                    </span>
                                </div>
                            </article>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </section>
        <?php endif; ?>

        <?php if ($dashboardView === 'listings'): ?>
        <section class="listing-stats" aria-label="Listing overview">
            <article class="stat-card">
                <span class="stat-icon stat-icon-total"><i class="fa-solid fa-building"></i></span>
                <div><p>All properties</p><strong><?php echo (int) $stats['total']; ?></strong></div>
            </article>
            <article class="stat-card">
                <span class="stat-icon stat-icon-available"><i class="fa-solid fa-key"></i></span>
                <div><p>Available</p><strong><?php echo (int) $stats['available']; ?></strong></div>
            </article>
            <article class="stat-card">
                <span class="stat-icon stat-icon-pending"><i class="fa-regular fa-clock"></i></span>
                <div><p>Pending</p><strong><?php echo (int) $stats['pending']; ?></strong></div>
            </article>
            <article class="stat-card">
                <span class="stat-icon stat-icon-rejected"><i class="fa-solid fa-ban"></i></span>
                <div><p>Rejected</p><strong><?php echo (int) $stats['rejected']; ?></strong></div>
            </article>
            <article class="stat-card">
                <span class="stat-icon stat-icon-rented"><i class="fa-solid fa-key"></i></span>
                <div><p>Rented</p><strong><?php echo (int) $stats['rented']; ?></strong></div>
            </article>
        </section>

        <div class="dashboard-columns dashboard-listings-layout">
            <section class="listing-panel">
                <div class="panel-heading">
                    <div>
                        <h2>Property inventory</h2>
                        <p><?php echo count($listings); ?> listing<?php echo count($listings) === 1 ? '' : 's'; ?></p>
                    </div>
                </div>
                <form class="listing-filters" method="GET" action="dashboard.php">
                    <label class="search-field">
                        <i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
                        <input type="search" name="q" value="<?php echo $escape($search); ?>" placeholder="Search properties">
                    </label>
                    <select name="status" aria-label="Filter by status">
                        <option value="">All statuses</option>
                        <?php foreach ($listingStatuses as $statusOption): ?>
                            <option value="<?php echo $escape($statusOption); ?>" <?php echo $filterStatus === $statusOption ? 'selected' : ''; ?>>
                                <?php echo $escape($statusOption); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <button type="submit" class="filter-button">Filter</button>
                    <?php if ($search !== '' || $filterStatus !== ''): ?>
                        <a class="clear-filter" href="dashboard.php">Clear</a>
                    <?php endif; ?>
                </form>

                <?php if (!$listings): ?>
                    <div class="empty-listings">
                        <span><i class="fa-solid fa-house-chimney-window"></i></span>
                        <h3><?php echo $search !== '' || $filterStatus !== '' ? 'No matching properties' : 'Your first listing starts here'; ?></h3>
                        <p><?php echo $search !== '' || $filterStatus !== '' ? 'Try changing your search or status filter.' : 'Add a property to start building your portfolio.'; ?></p>
                        <?php if ($search === '' && $filterStatus === ''): ?>
                            <a class="dashboard-primary-button" href="dashboard.php?view=commands&amp;command=add_listing#listing-form"><i class="fa-solid fa-plus"></i> Add a property</a>
                        <?php endif; ?>
                    </div>
                <?php else: ?>
                    <div class="property-list">
                        <?php foreach ($listings as $listing): ?>
                            <article class="property-card">
                                <?php if (!empty($listing['image_url'])): ?>
                                    <img class="property-image" src="<?php echo $escape($listing['image_url']); ?>" alt="" loading="lazy" referrerpolicy="no-referrer">
                                <?php else: ?>
                                    <div class="property-image property-image-placeholder">
                                        <i class="fa-solid fa-house" aria-hidden="true"></i>
                                    </div>
                                <?php endif; ?>
                                <div class="property-content">
                                    <div class="property-title-row">
                                        <div>
                                            <span class="property-type"><?php echo $escape($listing['property_type']); ?></span>
                                            <h3><?php echo $escape($listing['title']); ?></h3>
                                        </div>
                                        <span class="status-badge status-<?php echo strtolower($escape($listing['status'])); ?>">
                                            <?php echo $escape($listing['status']); ?>
                                        </span>
                                    </div>
                                    <p class="property-address">
                                        <i class="fa-solid fa-location-dot" aria-hidden="true"></i>
                                        <?php echo $escape($listing['address'] . ', ' . $listing['city']); ?>
                                    </p>
                                    <?php if (!empty($listing['submitted_by'])): ?>
                                        <p class="property-submitter">Submitted by <?php echo $escape($listing['submitter_name'] ?? 'Account removed'); ?></p>
                                    <?php endif; ?>
                                    <div class="property-meta">
                                        <span><i class="fa-solid fa-bed" aria-hidden="true"></i> <?php echo (int) $listing['bedrooms']; ?> beds</span>
                                        <span><i class="fa-solid fa-bath" aria-hidden="true"></i> <?php echo $escape($listing['bathrooms']); ?> baths</span>
                                        <span><i class="fa-solid fa-stairs" aria-hidden="true"></i> <?php echo (int) $listing['floors']; ?> floors</span>
                                        <strong><?php echo number_format((float) $listing['price'], 2); ?></strong>
                                    </div>
                                    <div class="property-actions">
                                        <a href="dashboard.php?view=commands&edit=<?php echo (int) $listing['id']; ?>#listing-form" class="text-action">
                                            <i class="fa-regular fa-pen-to-square" aria-hidden="true"></i> Edit
                                        </a>
                                        <form method="POST" action="dashboard.php" onsubmit="return confirm('Remove this property listing?');">
                                            <input type="hidden" name="csrf_token" value="<?php echo $escape($csrfToken); ?>">
                                            <input type="hidden" name="action" value="delete">
                                            <input type="hidden" name="listing_id" value="<?php echo (int) $listing['id']; ?>">
                                            <button type="submit" class="text-action text-action-danger">
                                                <i class="fa-regular fa-trash-can" aria-hidden="true"></i> Remove
                                            </button>
                                        </form>
                                    </div>
                                </div>
                            </article>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </section>
        </div>
        <?php endif; ?>

        <?php if ($dashboardView === 'commands' && $commandAction === 'add_listing'): ?>
        <div class="dashboard-columns dashboard-commands-layout">
            <section class="listing-form-panel" id="listing-form">
                <div class="panel-heading">
                    <div>
                        <h2><?php echo $editingListing ? 'Edit listing' : 'Add listing'; ?></h2>
                        <p><?php echo $editingListing ? 'Update the selected property listing.' : 'Enter the details for a new property listing.'; ?></p>
                    </div>
                    <?php if ($editingListing): ?>
                        <a href="dashboard.php?view=commands" class="form-cancel" aria-label="Cancel editing">&times;</a>
                    <?php endif; ?>
                </div>
                <form method="POST" action="dashboard.php" class="property-form">
                    <input type="hidden" name="csrf_token" value="<?php echo $escape($csrfToken); ?>">
                    <input type="hidden" name="action" value="save">
                    <input type="hidden" name="listing_id" value="<?php echo $escape($value('id', $value('listing_id'))); ?>">

                    <label>Listing title
                        <input type="text" name="title" maxlength="120" value="<?php echo $escape($value('title')); ?>" placeholder="e.g. Sunlit family home" required>
                    </label>
                    <label>Description
                        <textarea name="description" rows="4" placeholder="Describe the home and its best features" required><?php echo $escape($value('description')); ?></textarea>
                    </label>
                    <label>Street address
                        <input type="text" name="address" maxlength="255" value="<?php echo $escape($value('address')); ?>" placeholder="Street and number" required>
                    </label>
                    <div class="form-row">
                        <label>City
                            <input type="text" name="city" maxlength="120" value="<?php echo $escape($value('city')); ?>" placeholder="City" required>
                        </label>
                        <label>Property type
                            <select name="property_type" required>
                                <?php foreach ($propertyTypes as $type): ?>
                                    <option value="<?php echo $escape($type); ?>" <?php echo $value('property_type', 'House') === $type ? 'selected' : ''; ?>>
                                        <?php echo $escape($type); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                    </div>
                    <label>Listing owner
                        <select name="owner_id">
                            <option value="" <?php echo (string) $value('owner_id', $value('submitted_by', '')) === '' ? 'selected' : ''; ?>>Admin-managed (no owner account)</option>
                            <?php foreach ($ownerAccounts as $ownerAccount): ?>
                                <?php $ownerOptionId = (string) $ownerAccount['id']; ?>
                                <option value="<?php echo (int) $ownerAccount['id']; ?>" <?php echo (string) $value('owner_id', $value('submitted_by', '')) === $ownerOptionId ? 'selected' : ''; ?>>
                                    <?php echo $escape($ownerAccount['full_name'] . ' · ' . $ownerAccount['email'] . ($ownerAccount['status'] === 'active' ? '' : ' · Suspended')); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <label>Price
                        <input type="number" name="price" min="0" step="0.01" value="<?php echo $escape($value('price')); ?>" placeholder="0.00" required>
                    </label>
                    <div class="form-row">
                        <label>Bedrooms
                            <input type="number" name="bedrooms" min="0" step="1" value="<?php echo $escape($value('bedrooms', '0')); ?>" required>
                        </label>
                        <label>Bathrooms
                            <input type="number" name="bathrooms" min="0" step="1" value="<?php echo $escape($value('bathrooms', '0')); ?>" required>
                        </label>
                        <label>Floors
                            <input type="number" name="floors" min="1" max="255" step="1" value="<?php echo $escape($value('floors', '1')); ?>" required>
                        </label>
                    </div>
                    <?php if (
                        $editingListing
                        && !empty($editingListing['submitted_by'])
                        && $value('status') === 'Pending'
                    ): ?>
                        <label>Listing status
                            <input type="hidden" name="status" value="Pending">
                            <select aria-label="Listing status" disabled>
                                <option selected>Pending admin review</option>
                            </select>
                        </label>
                    <?php else: ?>
                    <label>Listing status
                        <select name="status" required>
                            <?php foreach ($listingStatuses as $statusOption): ?>
                                <option value="<?php echo $escape($statusOption); ?>" <?php echo $value('status', 'Available') === $statusOption ? 'selected' : ''; ?>>
                                    <?php echo $escape($statusOption); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <?php endif; ?>
                    <button type="submit" class="dashboard-primary-button form-submit">
                        <i class="fa-solid fa-check" aria-hidden="true"></i>
                        <?php echo $editingListing ? 'Save changes' : 'Create listing'; ?>
                    </button>
                </form>
            </section>
        </div>
        <?php endif; ?>

        <?php if ($dashboardView === 'commands' && $commandAction === 'assign_owner'): ?>
            <section class="listing-form-panel command-panel">
                <div class="panel-heading">
                    <div>
                        <h2>Assign listing owner</h2>
                        <p>Assign an active property-owner account to an existing listing or make it admin-managed.</p>
                    </div>
                </div>
                <form method="POST" action="dashboard.php?view=commands&amp;command=assign_owner" class="property-form">
                    <input type="hidden" name="csrf_token" value="<?php echo $escape($csrfToken); ?>">
                    <input type="hidden" name="action" value="assign_listing_owner">
                    <label>Listing
                        <div class="listing-picker" data-listing-picker>
                            <div class="listing-picker-controls" data-listing-picker-controls hidden>
                                <div class="listing-search-field">
                                    <i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
                                    <input type="search" data-listing-search placeholder="Search listings by name or location" aria-label="Search listings by name or location" autocomplete="off">
                                </div>
                                <select data-listing-status-filter aria-label="Filter listings by status">
                                    <option value="">All statuses</option>
                                    <?php foreach ($listingStatuses as $listingStatus): ?>
                                        <option value="<?php echo $escape($listingStatus); ?>"><?php echo $escape($listingStatus); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <p class="listing-search-empty" data-listing-search-empty role="status" hidden>No listings match these filters.</p>
                            <select name="listing_id" data-listing-select required>
                                <option value="">Choose a listing</option>
                                <?php foreach ($listings as $listing): ?>
                                    <option
                                        value="<?php echo (int) $listing['id']; ?>"
                                        <?php echo $assignmentListingId === (int) $listing['id'] ? 'selected' : ''; ?>
                                        data-status="<?php echo $escape($listing['status']); ?>"
                                        data-search="<?php echo $escape($listing['title'] . ' ' . $listing['address'] . ' ' . $listing['city'] . ' ' . $listing['status']); ?>"
                                    >
                                        <?php echo $escape($listing['title'] . ' · ' . $listing['status']); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </label>
                    <label>Property-owner account
                        <input
                            type="email"
                            name="owner_email"
                            list="active-owner-accounts"
                            maxlength="254"
                            placeholder="Enter an active owner's email"
                            autocomplete="off"
                        >
                        <datalist id="active-owner-accounts">
                            <?php foreach ($ownerAccounts as $ownerAccount): ?>
                                <?php if ($ownerAccount['status'] === 'active'): ?>
                                    <option value="<?php echo $escape($ownerAccount['email']); ?>" label="<?php echo $escape($ownerAccount['full_name']); ?>"></option>
                                <?php endif; ?>
                            <?php endforeach; ?>
                        </datalist>
                        <small class="owner-account-hint">Enter an existing active property-owner email. Leave blank to keep the listing admin-managed.</small>
                    </label>
                    <button type="submit" class="dashboard-primary-button form-submit">
                        <i class="fa-solid fa-user-check" aria-hidden="true"></i> Save owner assignment
                    </button>
                </form>
            </section>
        <?php endif; ?>

        <?php if ($dashboardView === 'commands' && $commandAction === 'listing_overview'): ?>
            <section class="listing-form-panel command-panel listing-overview-panel" data-listing-overview>
                <div class="panel-heading">
                    <div>
                        <h2>Listings, owners &amp; renters</h2>
                        <p>See who owns each home and the current renter for rented listings.</p>
                    </div>
                    <span class="review-count" data-listing-overview-count><?php echo count($listingOverview); ?> listings</span>
                </div>
                <?php if (!$listingOverview): ?>
                    <div class="requests-empty-state">
                        <span><i class="fa-solid fa-house" aria-hidden="true"></i></span>
                        <h2>No listings yet</h2>
                        <p>Listings you add will appear here with their owners and current renters.</p>
                    </div>
                <?php else: ?>
                    <div class="listing-overview-controls" data-listing-overview-controls hidden>
                        <label class="listing-overview-search">
                            <i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
                            <input type="search" data-listing-overview-search placeholder="Search homes, owners, renters, or locations" aria-label="Search listings, owners, and renters" autocomplete="off">
                        </label>
                        <select data-listing-overview-status aria-label="Filter listings by status">
                            <option value="">All statuses</option>
                            <?php foreach ($listingStatuses as $listingStatus): ?>
                                <option value="<?php echo $escape($listingStatus); ?>"><?php echo $escape($listingStatus); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <p class="listing-overview-empty" data-listing-overview-empty role="status" hidden>No listings match your search or status filter.</p>
                    <div class="listing-overview-list">
                        <?php foreach ($listingOverview as $overviewListing): ?>
                            <?php
                            $overviewRentalRequestId = (int) ($overviewListing['rental_request_id'] ?? 0);
                            $outstandingPeriodsForRequest = $outstandingRentPeriodsByRequest[$overviewRentalRequestId] ?? [];
                            $rentWarningPeriod = null;
                            foreach ($outstandingPeriodsForRequest as $outstandingPeriod) {
                                if (!$outstandingPeriod['last_reminder_at']) {
                                    $rentWarningPeriod = $outstandingPeriod;
                                    break;
                                }
                            }
                            $warningIsDueSoon = $rentWarningPeriod
                                && $rentWarningPeriod['due_date'] >= $rentWarningTodayDate
                                && $rentWarningPeriod['due_date'] <= $rentWarningCutoffDate;
                            ?>
                            <article
                                class="listing-overview-card"
                                data-status="<?php echo $escape($overviewListing['status']); ?>"
                                data-search="<?php echo $escape(
                                    $overviewListing['title'] . ' ' . $overviewListing['address'] . ' ' . $overviewListing['city'] . ' '
                                    . ($overviewListing['owner_name'] ?? '') . ' ' . ($overviewListing['owner_email'] ?? '') . ' '
                                    . ($overviewListing['renter_name'] ?? '') . ' ' . ($overviewListing['renter_email'] ?? '') . ' '
                                    . $overviewListing['status']
                                ); ?>"
                            >
                                <div class="listing-overview-heading">
                                    <div>
                                        <h3><?php echo $escape($overviewListing['title']); ?></h3>
                                        <p><?php echo $escape($overviewListing['address'] . ', ' . $overviewListing['city']); ?></p>
                                    </div>
                                    <span class="status-badge status-<?php echo strtolower($escape($overviewListing['status'])); ?>">
                                        <?php echo $escape($overviewListing['status']); ?>
                                    </span>
                                </div>
                                <div class="listing-overview-people">
                                    <div class="listing-overview-person">
                                        <span>Owner</span>
                                        <?php if ($overviewListing['owner_name']): ?>
                                            <strong><?php echo $escape($overviewListing['owner_name']); ?></strong>
                                            <a href="mailto:<?php echo $escape($overviewListing['owner_email']); ?>">
                                                <?php echo $escape($overviewListing['owner_email']); ?>
                                            </a>
                                        <?php else: ?>
                                            <strong>Admin-managed</strong>
                                            <small>No owner account assigned</small>
                                        <?php endif; ?>
                                    </div>
                                    <div class="listing-overview-person">
                                        <span>Current renter</span>
                                        <?php if ($overviewListing['renter_name']): ?>
                                            <strong><?php echo $escape($overviewListing['renter_name']); ?></strong>
                                            <a href="mailto:<?php echo $escape($overviewListing['renter_email']); ?>">
                                                <?php echo $escape($overviewListing['renter_email']); ?>
                                            </a>
                                        <?php else: ?>
                                            <strong>No current renter</strong>
                                            <small>Renter details appear when a rental is active</small>
                                        <?php endif; ?>
                                    </div>
                                </div>
                                <div class="listing-overview-actions">
                                    <a class="text-action" href="listing.php?id=<?php echo (int) $overviewListing['id']; ?>">
                                        <i class="fa-regular fa-eye" aria-hidden="true"></i> View home
                                    </a>
                                    <a class="text-action" href="dashboard.php?view=commands&amp;command=assign_owner&amp;listing_id=<?php echo (int) $overviewListing['id']; ?>">
                                        <i class="fa-solid fa-user-tag" aria-hidden="true"></i> Manage owner
                                    </a>
                                    <?php if ((int) $overviewListing['report_count'] > 0): ?>
                                        <a class="text-action listing-report-link" href="dashboard.php?view=commands&amp;command=user_reports&amp;report_listing_id=<?php echo (int) $overviewListing['id']; ?>#user-reports-panel">
                                            <i class="fa-solid fa-flag" aria-hidden="true"></i>
                                            Review reports (<?php echo (int) $overviewListing['report_count']; ?>)
                                        </a>
                                    <?php endif; ?>
                                    <?php if (empty($overviewListing['submitted_by'])): ?>
                                        <a class="text-action" href="dashboard.php?view=requests">
                                            <i class="fa-solid fa-inbox" aria-hidden="true"></i> Review requests
                                        </a>
                                    <?php endif; ?>
                                </div>
                                <?php if ($overviewListing['status'] === 'Rented'): ?>
                                    <div class="listing-overview-rent-actions">
                                        <?php if ($overviewRentalRequestId > 0): ?>
                                            <div class="listing-overview-rent-action">
                                                <?php if ($rentWarningPeriod): ?>
                                                    <form method="POST" action="dashboard.php?view=commands&amp;command=listing_overview">
                                                        <input type="hidden" name="csrf_token" value="<?php echo $escape($csrfToken); ?>">
                                                        <input type="hidden" name="action" value="send_admin_rent_warning">
                                                        <input type="hidden" name="rental_request_id" value="<?php echo $overviewRentalRequestId; ?>">
                                                        <input type="hidden" name="due_date" value="<?php echo $escape($rentWarningPeriod['due_date']); ?>">
                                                        <button type="submit" class="listing-rent-action-button listing-rent-action-button-warning">
                                                            <i class="fa-regular fa-bell" aria-hidden="true"></i>
                                                            <?php echo $warningIsDueSoon ? 'Send 7-day warning' : 'Send rent warning (admin override)'; ?>
                                                        </button>
                                                    </form>
                                                    <small>
                                                        Unpaid rent due <?php echo $escape(date('M j, Y', strtotime($rentWarningPeriod['due_date']))); ?>
                                                        · balance <?php echo number_format((float) $rentWarningPeriod['balance'], 2); ?>
                                                        <?php if (!$warningIsDueSoon): ?> · Admin can send a warning outside the 7-day window.<?php endif; ?>
                                                    </small>
                                                <?php elseif ($outstandingPeriodsForRequest): ?>
                                                    <button type="button" class="listing-rent-action-button" disabled>
                                                        <i class="fa-regular fa-bell" aria-hidden="true"></i> Warning already sent
                                                    </button>
                                                    <small>Warnings have already been sent for all current unpaid rent periods.</small>
                                                <?php else: ?>
                                                    <button type="button" class="listing-rent-action-button" disabled>
                                                        <i class="fa-regular fa-bell" aria-hidden="true"></i> Send rent warning
                                                    </button>
                                                    <small>No unpaid rent periods are available to warn for this rental.</small>
                                                <?php endif; ?>
                                            </div>
                                            <div class="listing-overview-rent-action">
                                                <form method="POST" action="dashboard.php?view=commands&amp;command=listing_overview" onsubmit="return confirm('End this rental today, mark it as a completed rental experience, make the home available, and let both parties review each other?');">
                                                    <input type="hidden" name="csrf_token" value="<?php echo $escape($csrfToken); ?>">
                                                    <input type="hidden" name="action" value="end_rental_admin">
                                                    <input type="hidden" name="rental_request_id" value="<?php echo $overviewRentalRequestId; ?>">
                                                    <button type="submit" class="listing-rent-action-button listing-rent-action-button-end">
                                                        <i class="fa-solid fa-door-open" aria-hidden="true"></i> End rental
                                                    </button>
                                                </form>
                                                <small>Ending this rental today makes the home available and lets the renter and homeowner review their experience.</small>
                                            </div>
                                        <?php else: ?>
                                            <p class="listing-overview-rent-unavailable">Demo rent actions are unavailable because no active renter record is linked to this home.</p>
                                        <?php endif; ?>
                                    </div>
                                <?php endif; ?>
                            </article>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </section>
        <?php endif; ?>

        <?php if ($dashboardView === 'commands' && $commandAction === 'user_reports'): ?>
            <section class="listing-form-panel command-panel" id="user-reports-panel">
                <div class="panel-heading">
                    <div>
                        <h2><?php echo $reportListingId !== null ? 'Reports for ' . $escape($reportListingTitle ?? 'selected listing') : 'User reports'; ?></h2>
                        <p>
                            <?php if ($reportListingId !== null): ?>
                                Showing reports associated with this listing.
                                <a class="text-action" href="dashboard.php?view=commands&amp;command=user_reports#user-reports-panel">View all reports</a>
                            <?php else: ?>
                                Review reports manually. Confirmed violations can be recorded or paired with an account suspension.
                            <?php endif; ?>
                        </p>
                    </div>
                    <span class="review-count"><?php echo $filteredPendingUserReportCount; ?> pending</span>
                </div>
                <?php if (!$userReports): ?>
                    <div class="requests-empty-state">
                        <span><i class="fa-solid fa-flag" aria-hidden="true"></i></span>
                        <h2><?php echo $reportListingId !== null ? 'No reports for this listing' : 'No user reports'; ?></h2>
                        <p><?php echo $reportListingId !== null ? 'Reports about this home will appear here.' : 'Reports from listing pages and conversations will appear here.'; ?></p>
                    </div>
                <?php else: ?>
                    <div class="user-report-list">
                        <?php foreach ($userReports as $userReport): ?>
                            <article class="user-report-item">
                                <div class="user-report-item-heading">
                                    <div>
                                        <span class="property-type"><?php echo $escape($userReport['reason']); ?></span>
                                        <h3><?php echo $escape($userReport['reported_name']); ?></h3>
                                        <p><?php echo $escape($userReport['reported_email']); ?>
                                            · Reported by <?php echo $escape($userReport['reporter_name'] ?? 'Deleted account'); ?>
                                            · <?php echo $escape(date('M j, Y g:i A', strtotime($userReport['created_at']))); ?>
                                        </p>
                                    </div>
                                    <span class="status-badge status-<?php echo strtolower($escape($userReport['status'])); ?>">
                                        <?php echo $escape($userReport['status']); ?>
                                    </span>
                                </div>
                                <?php if ($userReport['listing_title']): ?>
                                    <p class="user-report-context">Listing: <?php echo $escape($userReport['listing_title']); ?></p>
                                <?php endif; ?>
                                <p class="user-report-details"><?php echo nl2br($escape($userReport['details'])); ?></p>
                                <?php if ($userReport['reported_account_status'] === 'suspended'): ?>
                                    <p class="user-report-context">This account is currently suspended.</p>
                                <?php endif; ?>
                                <?php if ($userReport['status'] === 'Pending'): ?>
                                    <form method="POST" action="dashboard.php?view=commands&amp;command=user_reports" class="user-report-review-form">
                                        <input type="hidden" name="csrf_token" value="<?php echo $escape($csrfToken); ?>">
                                        <input type="hidden" name="action" value="review_user_report">
                                        <input type="hidden" name="report_id" value="<?php echo (int) $userReport['report_id']; ?>">
                                        <label>Admin review note
                                            <input name="review_note" maxlength="500" placeholder="Optional decision notes">
                                        </label>
                                        <div class="review-actions">
                                            <button type="submit" name="decision" value="dismiss" class="review-reject">Dismiss report</button>
                                            <button type="submit" name="decision" value="uphold" class="review-approve">Confirm violation</button>
                                            <?php if ($userReport['reported_account_status'] !== 'suspended'): ?>
                                                <button type="submit" name="decision" value="suspend" class="review-reject" onclick="return confirm('Confirm this violation and suspend the user account?');">
                                                    Confirm &amp; suspend
                                                </button>
                                            <?php endif; ?>
                                        </div>
                                    </form>
                                <?php elseif ($userReport['review_note']): ?>
                                    <p class="user-report-context">
                                        Reviewed by <?php echo $escape($userReport['reviewer_name'] ?? 'Admin'); ?>
                                        · <?php echo $escape($userReport['review_note']); ?>
                                    </p>
                                <?php endif; ?>
                            </article>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </section>

            <section class="listing-form-panel command-panel suspended-account-panel" id="suspended-accounts-panel">
                <div class="panel-heading">
                    <div>
                        <h2>Suspended accounts</h2>
                        <p>Reactivation restores the account’s ability to sign in.</p>
                    </div>
                    <span class="review-count"><?php echo count($suspendedUsers); ?> suspended</span>
                </div>
                <?php if ($suspendedUsers): ?>
                    <div class="suspended-account-list">
                        <?php foreach ($suspendedUsers as $suspendedUser): ?>
                            <article class="suspended-account-row">
                                <span><strong><?php echo $escape($suspendedUser['full_name']); ?></strong><small><?php echo $escape($suspendedUser['email']); ?></small></span>
                                <form method="POST" action="dashboard.php?view=commands&amp;command=user_reports">
                                    <input type="hidden" name="csrf_token" value="<?php echo $escape($csrfToken); ?>">
                                    <input type="hidden" name="action" value="reactivate_user_account">
                                    <input type="hidden" name="user_id" value="<?php echo (int) $suspendedUser['id']; ?>">
                                    <button type="submit" class="filter-button">Reactivate</button>
                                </form>
                            </article>
                        <?php endforeach; ?>
                    </div>
                <?php else: ?>
                    <p class="suspended-account-empty">No suspended user accounts.</p>
                <?php endif; ?>
            </section>
        <?php endif; ?>
        <footer class="dashboard-footer">RentEase Property Management</footer>
    </main>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
