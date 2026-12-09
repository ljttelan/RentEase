<?php

require_once __DIR__ . '/rental-payments.php';

function submitDemoBookingFeeReport(PDO $pdo, int $renterId, int $requestId, string $paymentMethod): array
{
    $paymentMethods = [
        'card' => 'Credit or debit card',
        'google_pay' => 'Google Pay',
        'gcash' => 'GCash',
    ];
    if (!isset($paymentMethods[$paymentMethod])) {
        return ['success' => false, 'message' => 'Choose a valid demo payment method.'];
    }

    $pdo->beginTransaction();
    try {
        $listingIdStmt = $pdo->prepare(
            'SELECT listing_id FROM rental_requests
             WHERE id = :request_id AND user_id = :renter_id'
        );
        $listingIdStmt->execute(['request_id' => $requestId, 'renter_id' => $renterId]);
        $listingId = $listingIdStmt->fetchColumn();
        if ($listingId === false) {
            $pdo->rollBack();
            return ['success' => false, 'message' => 'This rental request could not be found.'];
        }

        $listingStmt = $pdo->prepare(
            'SELECT id, status, price FROM listings WHERE id = :listing_id FOR UPDATE'
        );
        $listingStmt->execute(['listing_id' => $listingId]);
        $listing = $listingStmt->fetch();
        if (!$listing) {
            $pdo->rollBack();
            return ['success' => false, 'message' => 'This home could not be found.'];
        }

        $requestStmt = $pdo->prepare(
            'SELECT id, status FROM rental_requests
             WHERE id = :request_id AND user_id = :renter_id AND listing_id = :listing_id
             FOR UPDATE'
        );
        $requestStmt->execute([
            'request_id' => $requestId,
            'renter_id' => $renterId,
            'listing_id' => $listingId,
        ]);
        $request = $requestStmt->fetch();
        if (
            !$request
            || $request['status'] !== 'Awaiting Booking Fee'
            || $listing['status'] !== 'Available'
        ) {
            $pdo->rollBack();
            return ['success' => false, 'message' => 'This home is no longer available for the demo booking-fee payment.'];
        }

        $amount = getRentalDownPaymentAmount((float) $listing['price']);
        if ($amount <= 0) {
            $pdo->rollBack();
            return ['success' => false, 'message' => 'The booking fee for this listing is invalid.'];
        }

        $existingStmt = $pdo->prepare(
            'SELECT id, status FROM rental_booking_fee_submissions
             WHERE rental_request_id = :request_id FOR UPDATE'
        );
        $existingStmt->execute(['request_id' => $requestId]);
        $existingSubmission = $existingStmt->fetch();
        if ($existingSubmission) {
            if ($existingSubmission['status'] !== 'RejectedByAdmin') {
                $pdo->rollBack();
                return ['success' => false, 'message' => 'A demo booking-fee report already exists for this reservation.'];
            }
            $updateSubmissionStmt = $pdo->prepare(
                "UPDATE rental_booking_fee_submissions
                 SET amount = :amount, payment_method = :payment_method,
                     status = 'PendingAdminReview', submitted_at = CURRENT_TIMESTAMP,
                     reviewed_at = NULL, reviewed_by = NULL
                 WHERE id = :submission_id AND status = 'RejectedByAdmin'"
            );
            $updateSubmissionStmt->execute([
                'amount' => number_format($amount, 2, '.', ''),
                'payment_method' => $paymentMethods[$paymentMethod],
                'submission_id' => $existingSubmission['id'],
            ]);
            if ($updateSubmissionStmt->rowCount() !== 1) {
                throw new RuntimeException('The demo booking-fee report could not be resubmitted safely.');
            }
        } else {
            $insertStmt = $pdo->prepare(
                "INSERT INTO rental_booking_fee_submissions
                    (rental_request_id, amount, payment_method, status)
                 VALUES
                    (:request_id, :amount, :payment_method, 'PendingAdminReview')"
            );
            $insertStmt->execute([
                'request_id' => $requestId,
                'amount' => number_format($amount, 2, '.', ''),
                'payment_method' => $paymentMethods[$paymentMethod],
            ]);
        }

        $updateRequestStmt = $pdo->prepare(
            "UPDATE rental_requests SET status = 'Booking Fee Under Review'
             WHERE id = :request_id AND status = 'Awaiting Booking Fee'"
        );
        $updateRequestStmt->execute(['request_id' => $requestId]);
        if ($updateRequestStmt->rowCount() !== 1) {
            throw new RuntimeException('The demo booking-fee report could not be attached to its reservation safely.');
        }

        $reserveListingStmt = $pdo->prepare(
            "UPDATE listings SET status = 'Reserved'
             WHERE id = :listing_id AND status = 'Available'"
        );
        $reserveListingStmt->execute(['listing_id' => $listingId]);
        if ($reserveListingStmt->rowCount() !== 1) {
            throw new RuntimeException('The listing could not be reserved after the demo payment safely.');
        }

        $closeOtherRequestsStmt = $pdo->prepare(
            "UPDATE rental_requests SET status = 'Rejected'
             WHERE listing_id = :listing_id AND id <> :request_id
               AND status IN ('Pending', 'Awaiting Booking Fee')"
        );
        $closeOtherRequestsStmt->execute([
            'listing_id' => $listingId,
            'request_id' => $requestId,
        ]);

        $pdo->commit();
        return [
            'success' => true,
            'message' => 'Your demo booking-fee payment was recorded for testing and the home is reserved while the report is reviewed. No real payment was collected.',
        ];
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

function reviewDemoBookingFeeReportByAdmin(
    PDO $pdo,
    int $submissionId,
    int $adminId,
    string $decision
): array {
    if (!in_array($decision, ['approve', 'reject'], true)) {
        return ['success' => false, 'message' => 'Choose a valid admin decision.'];
    }

    $pdo->beginTransaction();
    try {
        $submissionStmt = $pdo->prepare(
            'SELECT rental_booking_fee_submissions.id, rental_booking_fee_submissions.rental_request_id,
                    rental_booking_fee_submissions.amount, rental_booking_fee_submissions.status AS submission_status,
                    rental_requests.status AS request_status, rental_requests.listing_id,
                    listings.price, listings.status AS listing_status,
                    listings.submitted_by AS listing_owner_id
             FROM rental_booking_fee_submissions
             INNER JOIN rental_requests ON rental_requests.id = rental_booking_fee_submissions.rental_request_id
             INNER JOIN listings ON listings.id = rental_requests.listing_id
             WHERE rental_booking_fee_submissions.id = :submission_id
             FOR UPDATE'
        );
        $submissionStmt->execute(['submission_id' => $submissionId]);
        $submission = $submissionStmt->fetch();
        if (
            !$submission
            || $submission['submission_status'] !== 'PendingAdminReview'
            || $submission['request_status'] !== 'Booking Fee Under Review'
            || $submission['listing_status'] !== 'Reserved'
            || round((float) $submission['amount'], 2)
                !== round(getRentalDownPaymentAmount((float) $submission['price']), 2)
        ) {
            $pdo->rollBack();
            return ['success' => false, 'message' => 'That demo booking-fee report is no longer awaiting admin review.'];
        }

        $updateSubmissionStmt = $pdo->prepare(
            'UPDATE rental_booking_fee_submissions
             SET status = :status, reviewed_at = CURRENT_TIMESTAMP, reviewed_by = :admin_id
             WHERE id = :submission_id AND status = \'PendingAdminReview\''
        );
        $updateSubmissionStmt->execute([
            'status' => $decision === 'approve'
                ? ($submission['listing_owner_id'] === null ? 'ApprovedWaitingForRent' : 'PendingOwnerReview')
                : 'RejectedByAdmin',
            'admin_id' => $adminId,
            'submission_id' => $submissionId,
        ]);
        if ($updateSubmissionStmt->rowCount() !== 1) {
            throw new RuntimeException('The demo booking-fee report review could not be completed safely.');
        }

        if ($decision === 'reject') {
            $returnToPaymentStmt = $pdo->prepare(
                "UPDATE rental_requests SET status = 'Awaiting Booking Fee'
                 WHERE id = :request_id AND status = 'Booking Fee Under Review'"
            );
            $returnToPaymentStmt->execute(['request_id' => $submission['rental_request_id']]);
            if ($returnToPaymentStmt->rowCount() !== 1) {
                throw new RuntimeException('The renter could not be returned to the booking-fee step safely.');
            }
            $releaseListingStmt = $pdo->prepare(
                "UPDATE listings SET status = 'Available'
                 WHERE id = :listing_id AND status = 'Reserved'"
            );
            $releaseListingStmt->execute(['listing_id' => $submission['listing_id']]);
            if ($releaseListingStmt->rowCount() !== 1) {
                throw new RuntimeException('The listing could not be released after the demo report was rejected.');
            }
        } elseif ($submission['listing_owner_id'] === null) {
            $approveRequestStmt = $pdo->prepare(
                "UPDATE rental_requests SET status = 'Approved'
                 WHERE id = :request_id AND status = 'Booking Fee Under Review'"
            );
            $approveRequestStmt->execute(['request_id' => $submission['rental_request_id']]);
            $rentListingStmt = $pdo->prepare(
                "UPDATE listings SET status = 'Rented'
                 WHERE id = :listing_id AND submitted_by IS NULL AND status = 'Reserved'"
            );
            $rentListingStmt->execute(['listing_id' => $submission['listing_id']]);
            if ($approveRequestStmt->rowCount() !== 1 || $rentListingStmt->rowCount() !== 1) {
                throw new RuntimeException('The admin-managed rental could not be approved safely.');
            }
        }

        $pdo->commit();
        return [
            'success' => true,
            'message' => $decision === 'reject'
                ? 'Demo report rejected. The renter can submit another demo report; no payment was collected.'
                : ($submission['listing_owner_id'] === null
                    ? 'Demo report approved. The RentEase-managed rental is approved and awaiting monthly rent; no payment was collected.'
                    : 'Demo report approved and sent to the homeowner for review. No payment was collected.'),
        ];
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

function reviewDemoBookingFeeReport(
    PDO $pdo,
    int $submissionId,
    int $ownerId,
    string $decision
): array {
    if (!in_array($decision, ['approve_wait', 'request_balance'], true)) {
        return ['success' => false, 'message' => 'Choose a valid homeowner decision.'];
    }

    $submissionStatuses = [
        'approve_wait' => 'ApprovedWaitingForRent',
        'request_balance' => 'RentBalanceRequested',
    ];

    $pdo->beginTransaction();
    try {
        $submissionStmt = $pdo->prepare(
            'SELECT rental_booking_fee_submissions.id, rental_booking_fee_submissions.rental_request_id,
                    rental_booking_fee_submissions.amount, rental_booking_fee_submissions.status AS submission_status,
                    rental_requests.status AS request_status, rental_requests.listing_id,
                    listings.price, listings.status AS listing_status
             FROM rental_booking_fee_submissions
             INNER JOIN rental_requests ON rental_requests.id = rental_booking_fee_submissions.rental_request_id
             INNER JOIN listings ON listings.id = rental_requests.listing_id
             WHERE rental_booking_fee_submissions.id = :submission_id
               AND listings.submitted_by = :owner_id
             FOR UPDATE'
        );
        $submissionStmt->execute(['submission_id' => $submissionId, 'owner_id' => $ownerId]);
        $submission = $submissionStmt->fetch();
        if (
            !$submission
            || $submission['submission_status'] !== 'PendingOwnerReview'
            || $submission['request_status'] !== 'Booking Fee Under Review'
            || $submission['listing_status'] !== 'Reserved'
            || round((float) $submission['amount'], 2)
                !== round(getRentalDownPaymentAmount((float) $submission['price']), 2)
        ) {
            $pdo->rollBack();
            return ['success' => false, 'message' => 'That demo booking-fee report is no longer awaiting your review.'];
        }

        $updateSubmissionStmt = $pdo->prepare(
            'UPDATE rental_booking_fee_submissions
             SET status = :status, reviewed_at = CURRENT_TIMESTAMP, reviewed_by = :owner_id
             WHERE id = :submission_id AND status = \'PendingOwnerReview\''
        );
        $updateSubmissionStmt->execute([
            'status' => $submissionStatuses[$decision],
            'owner_id' => $ownerId,
            'submission_id' => $submissionId,
        ]);
        if ($updateSubmissionStmt->rowCount() !== 1) {
            throw new RuntimeException('The demo booking-fee report review could not be completed safely.');
        }

        $approveRequestStmt = $pdo->prepare(
            "UPDATE rental_requests SET status = 'Approved'
             WHERE id = :request_id AND status = 'Booking Fee Under Review'"
        );
        $approveRequestStmt->execute(['request_id' => $submission['rental_request_id']]);
        $rentListingStmt = $pdo->prepare(
            "UPDATE listings SET status = 'Rented'
             WHERE id = :listing_id AND submitted_by = :owner_id AND status = 'Reserved'"
        );
        $rentListingStmt->execute([
            'listing_id' => $submission['listing_id'],
            'owner_id' => $ownerId,
        ]);
        if ($approveRequestStmt->rowCount() !== 1 || $rentListingStmt->rowCount() !== 1) {
            throw new RuntimeException('The rental approval could not be completed safely.');
        }

        $closeOtherRequestsStmt = $pdo->prepare(
            "UPDATE rental_requests SET status = 'Rejected'
             WHERE listing_id = :listing_id AND id <> :request_id
               AND status IN ('Pending', 'Awaiting Booking Fee')"
        );
        $closeOtherRequestsStmt->execute([
            'listing_id' => $submission['listing_id'],
            'request_id' => $submission['rental_request_id'],
        ]);

        $pdo->commit();
        return [
            'success' => true,
            'message' => $decision === 'approve_wait'
                ? 'Rental approved. The homeowner is waiting for the monthly rent; the demo booking fee was not collected.'
                : 'Rental approved. The renter was asked to pay the full first month of rent; the demo booking fee was not collected.',
        ];
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}
