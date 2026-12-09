<?php
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/listing-image-upload.php';
require_once __DIR__ . '/includes/rental-payments.php';
require_once __DIR__ . '/includes/rental-payment-reports.php';
require_once __DIR__ . '/includes/demo-booking-fee-submissions.php';
require_once __DIR__ . '/includes/rental-ratings.php';
require_once __DIR__ . '/includes/rental-eviction-notices.php';

if (!isset($_SESSION['user_id'])) {
    header('Location: user-login.php?next=list-house');
    exit();
}

if (isAdminRole((string) ($_SESSION['user_role'] ?? ''))) {
    header('Location: dashboard.php');
    exit();
}

if (!isPropertyOwnerRole((string) ($_SESSION['user_role'] ?? ''))) {
    header('Location: index.php');
    exit();
}

if (
    basename((string) ($_SERVER['SCRIPT_NAME'] ?? '')) === 'list-house.php'
    && $_SERVER['REQUEST_METHOD'] !== 'POST'
) {
    header('Location: dashboard.php');
    exit();
}

$pdo = getDBConnection();
enforceActiveAccount($pdo);
$profileUserStatement = $pdo->prepare(
    'SELECT full_name, email, created_at FROM users WHERE id = :user_id LIMIT 1'
);
$profileUserStatement->execute(['user_id' => (int) $_SESSION['user_id']]);
$profileUser = $profileUserStatement->fetch();
if (!$profileUser) {
    throw new RuntimeException('The homeowner profile could not be loaded.');
}
$propertyTypes = ['House', 'Apartment', 'Condo', 'Townhouse'];
$maxImageSize = 5 * 1024 * 1024;

if (empty($_SESSION['house_submission_csrf'])) {
    $_SESSION['house_submission_csrf'] = bin2hex(random_bytes(32));
}
$houseSubmissionCsrf = $_SESSION['house_submission_csrf'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submittedToken = (string) ($_POST['csrf_token'] ?? '');
    if (!hash_equals($houseSubmissionCsrf, $submittedToken)) {
        http_response_code(400);
        exit('Your submission form expired. Refresh the page and try again.');
    }

    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'issue_rental_eviction_notice') {
        $requestIdInput = trim((string) ($_POST['request_id'] ?? ''));
        $requestId = $requestIdInput === '' ? false : filter_var($requestIdInput, FILTER_VALIDATE_INT);
        $noticeResult = $requestId && $requestId > 0
            ? issueRentalEvictionNotice(
                $pdo,
                (int) $requestId,
                (int) $_SESSION['user_id'],
                trim((string) ($_POST['effective_date'] ?? '')),
                (string) ($_POST['reason'] ?? '')
            )
            : ['success' => false, 'message' => 'Choose a valid active rental for the notice.'];
        $_SESSION[$noticeResult['success'] ? 'house_submission_success' : 'house_submission_error']
            = $noticeResult['message'];

        header('Location: dashboard.php#owner-listings');
        exit();
    }

    if ($action === 'review_demo_booking_fee_report') {
        $submissionIdInput = trim((string) ($_POST['submission_id'] ?? ''));
        $submissionId = $submissionIdInput === '' ? false : filter_var($submissionIdInput, FILTER_VALIDATE_INT);
        $decision = (string) ($_POST['decision'] ?? '');
        if (!$submissionId || $submissionId < 1) {
            $_SESSION['house_submission_error'] = 'Choose a valid demo booking-fee report to review.';
        } else {
            $reviewResult = reviewDemoBookingFeeReport(
                $pdo,
                (int) $submissionId,
                (int) $_SESSION['user_id'],
                $decision
            );
            $_SESSION[$reviewResult['success'] ? 'house_submission_success' : 'house_submission_error']
                = $reviewResult['message'];
        }

        header('Location: dashboard.php#rental-requests');
        exit();
    }

    if ($action === 'submit_rental_rating') {
        $requestIdInput = trim((string) ($_POST['request_id'] ?? ''));
        $requestId = $requestIdInput === '' ? false : filter_var($requestIdInput, FILTER_VALIDATE_INT);
        $ratingInput = trim((string) ($_POST['rating'] ?? ''));
        $rating = $ratingInput === '' ? false : filter_var($ratingInput, FILTER_VALIDATE_INT);
        if (!$requestId || $requestId < 1 || $rating === false) {
            $_SESSION['house_submission_error'] = 'Choose a rental and a rating from 1 to 5 stars.';
        } else {
            $ratingResult = submitRentalRating(
                $pdo,
                (int) $requestId,
                (int) $_SESSION['user_id'],
                (int) $rating,
                trim((string) ($_POST['comment'] ?? ''))
            );
            $_SESSION[$ratingResult['success'] ? 'house_submission_success' : 'house_submission_error']
                = $ratingResult['message'];
        }

        header('Location: dashboard.php#owner-listings');
        exit();
    }
    if (in_array($action, ['approve_rental_request', 'reject_rental_request'], true)) {
        $requestIdInput = trim((string) ($_POST['request_id'] ?? ''));
        $requestId = $requestIdInput === '' ? null : filter_var($requestIdInput, FILTER_VALIDATE_INT);
        if (!$requestId || $requestId < 1) {
            $_SESSION['house_submission_error'] = 'Choose a valid rental request to review.';
        } else {
            $pdo->beginTransaction();
            try {
                $requestStmt = $pdo->prepare(
                    'SELECT rental_requests.id, rental_requests.listing_id, rental_requests.status,
                            listings.status AS listing_status
                     FROM rental_requests
                     INNER JOIN listings ON listings.id = rental_requests.listing_id
                     WHERE rental_requests.id = :request_id
                       AND listings.submitted_by = :owner_id
                     FOR UPDATE'
                );
                $requestStmt->execute([
                    'request_id' => $requestId,
                    'owner_id' => (int) $_SESSION['user_id'],
                ]);
                $rentalRequest = $requestStmt->fetch();

                if (!$rentalRequest || $rentalRequest['status'] !== 'Pending') {
                    $pdo->rollBack();
                    $_SESSION['house_submission_error'] = 'That rental request is no longer awaiting your review.';
                } elseif ($action === 'reject_rental_request') {
                    $rejectRequest = $pdo->prepare(
                        "UPDATE rental_requests SET status = 'Rejected'
                         WHERE id = :request_id AND status = 'Pending'"
                    );
                    $rejectRequest->execute(['request_id' => $requestId]);
                    if ($rejectRequest->rowCount() !== 1) {
                        throw new RuntimeException('The rental request rejection could not be completed safely.');
                    }
                    $pdo->commit();
                    $_SESSION['house_submission_success'] = 'Rental request rejected.';
                } elseif ($rentalRequest['listing_status'] !== 'Available') {
                    $pdo->rollBack();
                    $_SESSION['house_submission_error'] = 'This home is no longer available to rent.';
                } else {
                    $approveRequest = $pdo->prepare(
                        "UPDATE rental_requests SET status = 'Awaiting Booking Fee'
                         WHERE id = :request_id AND status = 'Pending'"
                    );
                    $approveRequest->execute(['request_id' => $requestId]);
                    if ($approveRequest->rowCount() !== 1) {
                        throw new RuntimeException('The rental request could not be accepted safely.');
                    }
                    $pdo->commit();
                    $_SESSION['house_submission_success'] = 'Rental request accepted. The home will be reserved only after the renter submits the demo booking-fee payment. No real payment will be collected.';
                }
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $exception;
            }
        }

        header('Location: dashboard.php#rental-requests');
        exit();
    }

    if (($_POST['action'] ?? '') === 'request_edit') {
        $listingIdInput = trim((string) ($_POST['listing_id'] ?? ''));
        $listingId = $listingIdInput === '' ? false : filter_var($listingIdInput, FILTER_VALIDATE_INT);
        $requestMessage = trim((string) ($_POST['request_message'] ?? ''));
        $returnToListingId = null;

        if (!$listingId || $listingId < 1) {
            $_SESSION['listing_edit_request_error'] = 'Choose a valid listing to request an edit.';
        } else {
            $ownedListing = $pdo->prepare(
                'SELECT id FROM listings WHERE id = :listing_id AND submitted_by = :user_id'
            );
            $ownedListing->execute([
                'listing_id' => $listingId,
                'user_id' => (int) $_SESSION['user_id'],
            ]);

            if (!$ownedListing->fetch()) {
                $_SESSION['listing_edit_request_error'] = 'That listing could not be found in your submissions.';
            } else {
                $returnToListingId = (int) $listingId;

                if (mb_strlen($requestMessage) < 10 || mb_strlen($requestMessage) > 2000) {
                    $_SESSION['listing_edit_request_error'] = 'Describe the requested changes in 10 to 2,000 characters.';
                } else {
                    $pendingRequest = $pdo->prepare(
                        "SELECT id FROM listing_edit_requests
                         WHERE listing_id = :listing_id AND user_id = :user_id AND status = 'Pending'
                         LIMIT 1"
                    );
                    $pendingRequest->execute([
                        'listing_id' => $listingId,
                        'user_id' => (int) $_SESSION['user_id'],
                    ]);

                    if ($pendingRequest->fetch()) {
                        $_SESSION['listing_edit_request_error'] = 'You already have an edit request awaiting admin review for this home.';
                    } else {
                        $createRequest = $pdo->prepare(
                            "INSERT INTO listing_edit_requests (listing_id, user_id, message)
                             VALUES (:listing_id, :user_id, :message)"
                        );
                        $createRequest->execute([
                            'listing_id' => $listingId,
                            'user_id' => (int) $_SESSION['user_id'],
                            'message' => $requestMessage,
                        ]);
                        $_SESSION['listing_edit_request_success'] = 'Your edit request has been sent to the admin.';
                    }
                }
            }
        }

        header('Location: ' . ($returnToListingId
            ? 'listing.php?id=' . $returnToListingId
            : 'dashboard.php#owner-listings'));
        exit();
    }

    $title = trim((string) ($_POST['title'] ?? ''));
    $description = trim((string) ($_POST['description'] ?? ''));
    $address = trim((string) ($_POST['address'] ?? ''));
    $city = trim((string) ($_POST['city'] ?? ''));
    $propertyType = (string) ($_POST['property_type'] ?? '');
    $priceInput = trim((string) ($_POST['price'] ?? ''));
    $bedroomsInput = trim((string) ($_POST['bedrooms'] ?? ''));
    $bathroomsInput = trim((string) ($_POST['bathrooms'] ?? ''));
    $floorsInput = trim((string) ($_POST['floors'] ?? ''));

    $price = filter_var($priceInput, FILTER_VALIDATE_FLOAT);
    $bedrooms = filter_var($bedroomsInput, FILTER_VALIDATE_INT);
    $bathrooms = filter_var($bathroomsInput, FILTER_VALIDATE_INT);
    $floors = filter_var($floorsInput, FILTER_VALIDATE_INT);
    $errors = [];
    try {
        $uploadedImage = inspectListingImageUpload($_FILES['listing_image'] ?? null, $maxImageSize);
    } catch (InvalidArgumentException $exception) {
        $errors[] = $exception->getMessage();
    }

    if ($title === '' || mb_strlen($title) > 120) {
        $errors[] = 'Enter a listing title (up to 120 characters).';
    }
    if ($description === '' || mb_strlen($description) > 10000) {
        $errors[] = 'Enter a description (up to 10,000 characters).';
    }
    if ($address === '' || mb_strlen($address) > 255) {
        $errors[] = 'Enter a valid street address (up to 255 characters).';
    }
    if ($city === '' || mb_strlen($city) > 120) {
        $errors[] = 'Enter a valid city (up to 120 characters).';
    }
    if ($price === false || $price < 0 || $price > 9999999999.99) {
        $errors[] = 'Enter a valid price.';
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
    if (!in_array($propertyType, $propertyTypes, true)) {
        $errors[] = 'Choose a valid property type.';
    }


    if ($errors) {
        $_SESSION['house_submission_error'] = implode(' ', $errors);
        $_SESSION['house_submission_form'] = [
            'title' => $title,
            'description' => $description,
            'address' => $address,
            'city' => $city,
            'property_type' => $propertyType,
            'price' => $priceInput,
            'bedrooms' => $bedroomsInput,
            'bathrooms' => $bathroomsInput,
            'floors' => $floorsInput,
        ];
        header('Location: dashboard.php#submit-listing');
        exit();
    }

    $savedImage = null;
    $imageUrl = null;
    if ($uploadedImage) {
        $savedImage = saveListingImageUpload($uploadedImage);
        $imageUrl = $savedImage['path'];
    }

    try {
        $insert = $pdo->prepare(
            "INSERT INTO listings
                (title, description, address, city, property_type, price, bedrooms, bathrooms, floors,
                 image_url, submitted_by, status)
             VALUES
                (:title, :description, :address, :city, :property_type, :price, :bedrooms, :bathrooms, :floors,
                 :image_url, :submitted_by, 'Pending')"
        );
        $insert->execute([
            'title' => $title,
            'description' => $description,
            'address' => $address,
            'city' => $city,
            'property_type' => $propertyType,
            'price' => $price,
            'bedrooms' => $bedrooms,
            'bathrooms' => $bathrooms,
            'floors' => $floors,
            'image_url' => $imageUrl,
            'submitted_by' => (int) $_SESSION['user_id'],
        ]);
    } catch (Throwable $exception) {
        if ($savedImage && is_file($savedImage['destination'])) {
            unlink($savedImage['destination']);
        }
        throw $exception;
    }

    $_SESSION['house_submission_success'] = 'Your home has been submitted for admin review.';
    header('Location: dashboard.php#submit-listing');
    exit();
}

$error = $_SESSION['house_submission_error'] ?? $_SESSION['listing_edit_error'] ?? null;
$success = $_SESSION['house_submission_success'] ?? $_SESSION['listing_edit_success'] ?? null;
$formValues = $_SESSION['house_submission_form'] ?? [];
unset(
    $_SESSION['house_submission_error'],
    $_SESSION['house_submission_success'],
    $_SESSION['house_submission_form'],
    $_SESSION['listing_edit_error'],
    $_SESSION['listing_edit_success']
);

$myListingsStmt = $pdo->prepare(
    "SELECT listings.id, listings.title, listings.address, listings.city, listings.price,
            listings.status, listings.created_at, listings.image_url,
            edit_request.status AS edit_request_status, edit_request.message AS edit_request_message,
            edit_submission.status AS edit_submission_status
     FROM listings
     LEFT JOIN listing_edit_requests AS edit_request
       ON edit_request.id = (
           SELECT MAX(latest_request.id)
           FROM listing_edit_requests AS latest_request
           WHERE latest_request.listing_id = listings.id
             AND latest_request.user_id = :request_user_id
       )
     LEFT JOIN listing_edit_submissions AS edit_submission
       ON edit_submission.id = (
           SELECT MAX(latest_submission.id)
           FROM listing_edit_submissions AS latest_submission
           WHERE latest_submission.listing_id = listings.id
             AND latest_submission.user_id = :edit_user_id
       )
     WHERE listings.submitted_by = :listing_user_id
     ORDER BY listings.created_at DESC, listings.id DESC"
);
$myListingsStmt->execute([
    'request_user_id' => (int) $_SESSION['user_id'],
    'edit_user_id' => (int) $_SESSION['user_id'],
    'listing_user_id' => (int) $_SESSION['user_id'],
]);
$myListings = $myListingsStmt->fetchAll();

$pendingRentalRequestsStmt = $pdo->prepare(
    "SELECT rental_requests.id AS request_id, rental_requests.message,
            rental_requests.check_in_date, rental_requests.check_out_date,
            rental_requests.created_at AS request_created_at,
            listings.id AS listing_id, listings.title, listings.address, listings.city,
            listings.price,
            users.full_name AS renter_name, users.email AS renter_email
     FROM rental_requests
     INNER JOIN listings ON listings.id = rental_requests.listing_id
     INNER JOIN users ON users.id = rental_requests.user_id
     WHERE listings.submitted_by = :owner_id
       AND rental_requests.status = 'Pending'
     ORDER BY rental_requests.created_at ASC, rental_requests.id ASC"
);
$pendingRentalRequestsStmt->execute(['owner_id' => (int) $_SESSION['user_id']]);
$pendingRentalRequests = $pendingRentalRequestsStmt->fetchAll();

$pendingDemoBookingFeesStmt = $pdo->prepare(
    "SELECT rental_booking_fee_submissions.id AS submission_id,
            rental_booking_fee_submissions.amount,
            rental_booking_fee_submissions.payment_method,
            rental_booking_fee_submissions.submitted_at,
            rental_requests.id AS request_id,
            rental_requests.check_in_date, rental_requests.check_out_date,
            listings.id AS listing_id, listings.title, listings.address, listings.city,
            listings.price,
            users.full_name AS renter_name, users.email AS renter_email
     FROM rental_booking_fee_submissions
     INNER JOIN rental_requests ON rental_requests.id = rental_booking_fee_submissions.rental_request_id
     INNER JOIN listings ON listings.id = rental_requests.listing_id
     INNER JOIN users ON users.id = rental_requests.user_id
     WHERE listings.submitted_by = :owner_id
       AND rental_booking_fee_submissions.status = 'PendingOwnerReview'
       AND rental_requests.status = 'Booking Fee Under Review'
       AND listings.status = 'Reserved'
     ORDER BY rental_booking_fee_submissions.submitted_at ASC,
              rental_booking_fee_submissions.id ASC"
);
$pendingDemoBookingFeesStmt->execute(['owner_id' => (int) $_SESSION['user_id']]);
$pendingDemoBookingFees = $pendingDemoBookingFeesStmt->fetchAll();

$activeRentalPaymentsStmt = $pdo->prepare(
    "SELECT rental_requests.id AS request_id, rental_requests.check_in_date,
            rental_requests.check_out_date, listings.id AS listing_id, listings.title,
            listings.price, users.full_name AS renter_name,
            rental_payments.due_date AS paid_due_date,
            rental_payments.amount AS paid_amount,
            rental_payments.paid_at, users.id AS renter_id
     FROM rental_requests
     INNER JOIN listings ON listings.id = rental_requests.listing_id
     INNER JOIN users ON users.id = rental_requests.user_id
     LEFT JOIN rental_payments ON rental_payments.rental_request_id = rental_requests.id
     WHERE listings.submitted_by = :owner_id
       AND listings.status = 'Rented'
       AND rental_requests.status = 'Approved'
     ORDER BY rental_requests.id DESC, rental_payments.due_date ASC"
);
$activeRentalPaymentsStmt->execute(['owner_id' => (int) $_SESSION['user_id']]);
$ownerPaymentReportTotalsStmt = $pdo->prepare(
    "SELECT rental_request_id, due_date,
            COALESCE(SUM(CASE WHEN status = 'Verified' THEN amount ELSE 0 END), 0) AS verified_amount,
            COALESCE(SUM(CASE WHEN status = 'Pending' THEN amount ELSE 0 END), 0) AS pending_amount,
            COALESCE(SUM(CASE WHEN status = 'Verified' AND payout_status = 'PaidOut' THEN amount ELSE 0 END), 0) AS payout_paid_amount,
            COALESCE(SUM(CASE WHEN status = 'Verified' AND payout_status = 'Pending' THEN amount ELSE 0 END), 0) AS payout_pending_amount
     FROM rental_payment_reports
     WHERE payment_type = 'MonthlyRent'
     GROUP BY rental_request_id, due_date"
);
$ownerPaymentReportTotalsStmt->execute();
$ownerPaymentReportTotals = [];
foreach ($ownerPaymentReportTotalsStmt->fetchAll() as $paymentReportTotal) {
    $ownerPaymentReportTotals[(int) $paymentReportTotal['rental_request_id']][$paymentReportTotal['due_date']] = [
        'verified' => (float) $paymentReportTotal['verified_amount'],
        'pending' => (float) $paymentReportTotal['pending_amount'],
        'payout_paid' => (float) $paymentReportTotal['payout_paid_amount'],
        'payout_pending' => (float) $paymentReportTotal['payout_pending_amount'],
    ];
}
$ownerRentalAgreements = [];
foreach ($activeRentalPaymentsStmt->fetchAll() as $rentalPaymentRow) {
    $requestId = (int) $rentalPaymentRow['request_id'];
    if (!isset($ownerRentalAgreements[$requestId])) {
        $ownerRentalAgreements[$requestId] = [
            'request_id' => $requestId,
            'listing_id' => (int) $rentalPaymentRow['listing_id'],
            'title' => $rentalPaymentRow['title'],
            'price' => $rentalPaymentRow['price'],
            'renter_id' => (int) $rentalPaymentRow['renter_id'],
            'renter_name' => $rentalPaymentRow['renter_name'],
            'check_in_date' => $rentalPaymentRow['check_in_date'],
            'check_out_date' => $rentalPaymentRow['check_out_date'],
            'paid_periods' => [],
        ];
    }
    if ($rentalPaymentRow['paid_due_date'] !== null) {
        $ownerRentalAgreements[$requestId]['paid_periods'][$rentalPaymentRow['paid_due_date']] = [
            'amount' => $rentalPaymentRow['paid_amount'],
            'paid_at' => $rentalPaymentRow['paid_at'],
        ];
    }
}

$ownerListingPaymentSchedules = [];
$todayDate = (new DateTimeImmutable('today'))->format('Y-m-d');
$ownerCompletedRentalReviewsStmt = $pdo->prepare(
    "SELECT rental_requests.id AS request_id, rental_requests.listing_id,
            rental_requests.user_id AS renter_id, rental_requests.check_out_date,
            rental_requests.completed_at,
            listings.title, users.full_name AS renter_name,
            owner_rating.rating AS owner_rating, owner_rating.comment AS owner_comment,
            renter_rating.rating AS renter_rating, renter_rating.comment AS renter_comment
     FROM rental_requests
     INNER JOIN listings ON listings.id = rental_requests.listing_id
     INNER JOIN users ON users.id = rental_requests.user_id
     LEFT JOIN rental_ratings AS owner_rating
       ON owner_rating.rental_request_id = rental_requests.id
      AND owner_rating.reviewer_id = :owner_reviewer_id
     LEFT JOIN rental_ratings AS renter_rating
       ON renter_rating.rental_request_id = rental_requests.id
      AND renter_rating.reviewer_id = rental_requests.user_id
      AND renter_rating.review_type = 'Home'
     WHERE listings.submitted_by = :listing_owner_id
       AND (
           rental_requests.status = 'Completed'
           OR (
               rental_requests.status = 'Approved'
               AND rental_requests.check_out_date IS NOT NULL
               AND rental_requests.check_out_date <= :today
           )
       )
     ORDER BY COALESCE(rental_requests.completed_at, rental_requests.check_out_date) DESC,
              rental_requests.id DESC"
);
$ownerCompletedRentalReviewsStmt->execute([
    'owner_reviewer_id' => (int) $_SESSION['user_id'],
    'listing_owner_id' => (int) $_SESSION['user_id'],
    'today' => $todayDate,
]);
$ownerCompletedRentalReviewsByListing = [];
foreach ($ownerCompletedRentalReviewsStmt->fetchAll() as $completedRentalReview) {
    $ownerCompletedRentalReviewsByListing[(int) $completedRentalReview['listing_id']][] = $completedRentalReview;
}

foreach ($ownerRentalAgreements as $rentalAgreement) {
    $periods = [];
    foreach (getMonthlyRentalDueDates(
        (string) $rentalAgreement['check_in_date'],
        (string) $rentalAgreement['check_out_date']
    ) as $dueDate) {
        $payment = $rentalAgreement['paid_periods'][$dueDate] ?? null;
        $verifiedTotal = (float) ($payment['amount'] ?? 0)
            + (float) ($ownerPaymentReportTotals[$rentalAgreement['request_id']][$dueDate]['verified'] ?? 0);
        $pendingTotal = (float) ($ownerPaymentReportTotals[$rentalAgreement['request_id']][$dueDate]['pending'] ?? 0);
        if ($verifiedTotal >= (float) $rentalAgreement['price']) {
            $periodStatus = 'Paid';
        } elseif ($verifiedTotal > 0) {
            $periodStatus = 'Partially paid';
        } elseif ($pendingTotal > 0) {
            $periodStatus = 'Under review';
        } elseif ($dueDate > $todayDate) {
            $periodStatus = 'Upcoming';
        } else {
            $deadline = getMonthlyPaymentDeadline($dueDate);
            $periodStatus = $deadline && $deadline < $todayDate ? 'Overdue' : 'Due';
        }
        $periods[] = [
            'due_date' => $dueDate,
            'amount' => $rentalAgreement['price'],
            'paid_amount' => min(
                (float) $rentalAgreement['price'],
                $verifiedTotal
            ),
            'pending_amount' => $pendingTotal,
            'payout_paid_amount' => (float) ($ownerPaymentReportTotals[$rentalAgreement['request_id']][$dueDate]['payout_paid'] ?? 0),
            'payout_pending_amount' => (float) ($ownerPaymentReportTotals[$rentalAgreement['request_id']][$dueDate]['payout_pending'] ?? 0),
            'paid_at' => $payment['paid_at'] ?? null,
            'status' => $periodStatus,
        ];
    }
    $rentalAgreement['periods'] = $periods;
    $ownerListingPaymentSchedules[$rentalAgreement['listing_id']] = $rentalAgreement;
}

$ownerEvictionNoticesStmt = $pdo->prepare(
    'SELECT rental_eviction_notices.rental_request_id, rental_eviction_notices.effective_date,
            rental_eviction_notices.reason, rental_eviction_notices.created_at
     FROM rental_eviction_notices
     INNER JOIN rental_requests ON rental_requests.id = rental_eviction_notices.rental_request_id
     INNER JOIN listings ON listings.id = rental_requests.listing_id
     WHERE listings.submitted_by = :owner_id'
);
$ownerEvictionNoticesStmt->execute(['owner_id' => (int) $_SESSION['user_id']]);
$ownerEvictionNoticesByRequest = [];
foreach ($ownerEvictionNoticesStmt->fetchAll() as $ownerEvictionNotice) {
    $ownerEvictionNoticesByRequest[(int) $ownerEvictionNotice['rental_request_id']] = $ownerEvictionNotice;
}

$escape = static function ($value): string {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
};
$pageTitle = 'Profile - RentEase';
$bodyClass = 'site-page-body';
include __DIR__ . '/includes/header.php';
$rentalReviewCount = count($pendingRentalRequests) + count($pendingDemoBookingFees);
?>

<main class="listing-submit-page owner-dashboard-page profile-dashboard-page" data-dashboard-tabs>
    <div class="profile-page-layout">
        <aside class="profile-page-sidebar">
            <p class="profile-sidebar-heading">Profile</p>
            <nav class="owner-dashboard-tabs" role="tablist" aria-label="Homeowner profile sections">
                <button id="owner-tab-about" type="button" role="tab" aria-selected="false" aria-controls="owner-about" tabindex="-1" data-owner-tab="owner-about">
                    <i class="fa-regular fa-user" aria-hidden="true"></i> About me
                </button>
                <button id="owner-tab-rental-requests" type="button" role="tab" aria-selected="true" aria-controls="rental-requests" data-owner-tab="rental-requests">
                    <i class="fa-regular fa-envelope" aria-hidden="true"></i> Rental requests
                    <span><?php echo $rentalReviewCount; ?></span>
                </button>
                <button id="owner-tab-owner-listings" type="button" role="tab" aria-selected="false" aria-controls="owner-listings" tabindex="-1" data-owner-tab="owner-listings">
                    <i class="fa-solid fa-house" aria-hidden="true"></i> Listings
                    <span><?php echo count($myListings); ?></span>
                </button>
                <button id="owner-tab-submit-listing" type="button" role="tab" aria-selected="false" aria-controls="submit-listing" tabindex="-1" data-owner-tab="submit-listing">
                    <i class="fa-solid fa-plus" aria-hidden="true"></i> Submit a listing
                </button>
                <button id="owner-tab-profile" type="button" role="tab" aria-selected="false" aria-controls="owner-profile" tabindex="-1" data-owner-tab="owner-profile">
                    <i class="fa-regular fa-bookmark" aria-hidden="true"></i> Saved homes
                </button>
            </nav>
        </aside>
        <div class="profile-page-content">
    <header class="owner-dashboard-heading">
        <div>
            <p class="eyebrow">HOMEOWNER WORKSPACE</p>
            <h1>Profile</h1>
            <p>Your account details, listings, and rental activity.</p>
        </div>
        <a class="listing-submit-back" href="index.php">
            <i class="fa-solid fa-arrow-left" aria-hidden="true"></i> Explore homes
        </a>
    </header>

    <div class="owner-dashboard-overview" aria-label="Property overview">
        <article>
            <span class="owner-dashboard-overview-icon"><i class="fa-solid fa-house" aria-hidden="true"></i></span>
            <span><strong><?php echo count($myListings); ?></strong><small>Your listings</small></span>
        </article>
        <article>
            <span class="owner-dashboard-overview-icon owner-dashboard-overview-icon--requests"><i class="fa-regular fa-envelope" aria-hidden="true"></i></span>
            <span><strong><?php echo $rentalReviewCount; ?></strong><small>Rental items to review</small></span>
        </article>
    </div>

    <?php if ($error): ?>
        <div class="alert alert-danger listing-submit-alert" role="alert"><?php echo $escape($error); ?></div>
    <?php endif; ?>
    <?php if ($success): ?>
        <div class="alert alert-success listing-submit-alert" role="status"><?php echo $escape($success); ?></div>
    <?php endif; ?>

    <?php
    $profilePanelId = 'owner-about';
    $profilePanelTabId = 'owner-tab-about';
    $profileRoleLabel = 'Homeowner';
    include __DIR__ . '/includes/profile-about-panel.php';
    ?>

    <section class="review-queue rental-review-queue owner-dashboard-panel" id="rental-requests" role="tabpanel" tabindex="0" aria-labelledby="owner-tab-rental-requests" data-owner-panel="rental-requests">
        <div class="review-queue-heading">
            <div>
                <p class="eyebrow">YOUR HOMES</p>
                <h2 id="owner-rental-requests-title">Rental requests</h2>
                <p>Review rental requests and decide what happens after a demo booking-fee report.</p>
            </div>
            <span class="review-count"><?php echo $rentalReviewCount; ?> to review</span>
        </div>
        <?php if ($pendingDemoBookingFees): ?>
            <div class="rental-review-list">
                <?php foreach ($pendingDemoBookingFees as $submission): ?>
                    <article class="rental-review-item">
                        <div class="rental-review-details">
                            <div class="rental-review-heading">
                                <div>
                                    <h3><?php echo $escape($submission['title']); ?> · Demo booking-fee report</h3>
                                    <p><?php echo $escape($submission['address'] . ', ' . $submission['city']); ?></p>
                                </div>
                                <a class="text-action" href="listing.php?id=<?php echo (int) $submission['listing_id']; ?>" target="_blank" rel="noopener">
                                    View home <i class="fa-solid fa-arrow-up-right-from-square" aria-hidden="true"></i>
                                </a>
                            </div>
                            <p class="rental-review-renter">
                                From <strong><?php echo $escape($submission['renter_name']); ?></strong>
                                · <?php echo $escape($submission['renter_email']); ?>
                            </p>
                            <p class="rental-review-price">
                                <?php echo number_format((float) $submission['amount'], 2); ?> booking fee
                                · <?php echo $escape($submission['payment_method']); ?>
                            </p>
                            <p class="booking-confirm-demo-note">
                                Admin approved this demo report and sent it to you for the rental decision. No money was collected; the booking fee stays separate from monthly rent.
                            </p>
                            <?php if (!empty($submission['check_in_date']) && !empty($submission['check_out_date'])): ?>
                                <p class="rental-review-dates">
                                    Requested dates:
                                    <strong><?php echo $escape(date('M j, Y', strtotime($submission['check_in_date']))); ?></strong>
                                    to
                                    <strong><?php echo $escape(date('M j, Y', strtotime($submission['check_out_date']))); ?></strong>
                                </p>
                            <?php endif; ?>
                            <div class="review-actions">
                                <form method="POST" action="dashboard.php#rental-requests" onsubmit="return confirm('Approve this rental and wait for the monthly rent? The demo booking fee was not collected.');">
                                    <input type="hidden" name="csrf_token" value="<?php echo $escape($houseSubmissionCsrf); ?>">
                                    <input type="hidden" name="action" value="review_demo_booking_fee_report">
                                    <input type="hidden" name="submission_id" value="<?php echo (int) $submission['submission_id']; ?>">
                                    <input type="hidden" name="decision" value="approve_wait">
                                    <button type="submit" class="review-approve">
                                        <i class="fa-solid fa-check" aria-hidden="true"></i> Approve and wait for rent
                                    </button>
                                </form>
                                <form method="POST" action="dashboard.php#rental-requests" onsubmit="return confirm('Approve this rental and request the full first month of rent? The demo booking fee was not collected.');">
                                    <input type="hidden" name="csrf_token" value="<?php echo $escape($houseSubmissionCsrf); ?>">
                                    <input type="hidden" name="action" value="review_demo_booking_fee_report">
                                    <input type="hidden" name="submission_id" value="<?php echo (int) $submission['submission_id']; ?>">
                                    <input type="hidden" name="decision" value="request_balance">
                                    <button type="submit" class="review-approve">
                                        <i class="fa-solid fa-money-bill-wave" aria-hidden="true"></i> Request first month's rent
                                    </button>
                                </form>
                            </div>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
        <?php if ($pendingRentalRequests): ?>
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
                            <p class="rental-review-price"><?php echo number_format((float) $request['price'], 2); ?> / month</p>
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
                                <form method="POST" action="dashboard.php#rental-requests" onsubmit="return confirm('Accept this request and reserve the home while the renter submits a demo booking-fee report to the admin?');">
                                    <input type="hidden" name="csrf_token" value="<?php echo $escape($houseSubmissionCsrf); ?>">
                                    <input type="hidden" name="action" value="approve_rental_request">
                                    <input type="hidden" name="request_id" value="<?php echo (int) $request['request_id']; ?>">
                                    <button type="submit" class="review-approve">
                                        <i class="fa-solid fa-check" aria-hidden="true"></i> Accept; admin reviews fee report
                                    </button>
                                </form>
                                <form method="POST" action="dashboard.php#rental-requests" onsubmit="return confirm('Reject this rental request?');">
                                    <input type="hidden" name="csrf_token" value="<?php echo $escape($houseSubmissionCsrf); ?>">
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
        <?php elseif (!$pendingDemoBookingFees): ?>
            <p class="my-submissions-empty">No rental requests for your homes yet.</p>
        <?php endif; ?>
    </section>

    <section class="my-submissions-panel owner-dashboard-panel" id="owner-listings" role="tabpanel" tabindex="0" aria-labelledby="owner-tab-owner-listings" data-owner-panel="owner-listings">
        <div class="panel-heading owner-listings-heading">
            <div>
                <h2>Your listings</h2>
                <p>Track listing status, renter payments, and rate renters after checkout.</p>
            </div>
            <p class="owner-payment-note">Renters pay RentEase through Maya. Admins confirm receipts and release owner payouts.</p>
        </div>
        <?php if (!$myListings): ?>
            <p class="my-submissions-empty">You have not submitted any properties yet.</p>
        <?php else: ?>
            <div class="owner-listings-list">
                <?php foreach ($myListings as $ownerListing): ?>
                    <?php $paymentSchedule = $ownerListingPaymentSchedules[$ownerListing['id']] ?? null; ?>
                    <article class="owner-listing-card">
                        <div class="owner-listing-summary">
                            <span class="my-submission-identity">
                                <?php if (!empty($ownerListing['image_url'])): ?>
                                    <img src="<?php echo $escape($ownerListing['image_url']); ?>" alt="" loading="lazy">
                                <?php else: ?>
                                    <span class="my-submission-placeholder"><i class="fa-solid fa-house" aria-hidden="true"></i></span>
                                <?php endif; ?>
                                <span>
                                    <strong><?php echo $escape($ownerListing['title']); ?></strong>
                                    <small><?php echo $escape($ownerListing['address'] . ', ' . $ownerListing['city']); ?></small>
                                </span>
                            </span>
                            <div class="owner-listing-status">
                                <span class="status-badge status-<?php echo strtolower($escape($ownerListing['status'])); ?>">
                                    <?php echo $escape($ownerListing['status'] === 'Pending' ? 'Awaiting review' : $ownerListing['status']); ?>
                                </span>
                                <strong><?php echo number_format((float) $ownerListing['price'], 2); ?> / month</strong>
                            </div>
                        </div>
                        <a class="owner-edit-listing-link" href="listing.php?id=<?php echo (int) $ownerListing['id']; ?>">
                            <i class="fa-regular fa-eye" aria-hidden="true"></i> View listing details
                        </a>
                        <div class="my-submission-actions">
                            <?php if (!empty($ownerListing['edit_request_status'])): ?>
                                <span class="status-badge status-<?php echo strtolower($escape($ownerListing['edit_request_status'])); ?>">
                                    Edit request: <?php echo $escape($ownerListing['edit_request_status'] === 'Pending' ? 'Awaiting admin' : 'Reviewed'); ?>
                                </span>
                            <?php endif; ?>
                            <?php if (!empty($ownerListing['edit_submission_status'])): ?>
                                <span class="status-badge status-<?php echo strtolower($escape($ownerListing['edit_submission_status'])); ?>">
                                    Changes: <?php echo $escape($ownerListing['edit_submission_status']); ?>
                                </span>
                            <?php endif; ?>
                        </div>
                        <?php if ($ownerListing['status'] === 'Rented' && $paymentSchedule): ?>
                            <div class="owner-rental-payment">
                                <p class="owner-rental-payment-title">
                                    <i class="fa-solid fa-user-check" aria-hidden="true"></i>
                                    Rented to <strong><?php echo $escape($paymentSchedule['renter_name']); ?></strong>
                                    <?php if (!empty($paymentSchedule['check_in_date']) && !empty($paymentSchedule['check_out_date'])): ?>
                                        · <?php echo $escape(date('M j, Y', strtotime($paymentSchedule['check_in_date']))); ?>
                                        – <?php echo $escape(date('M j, Y', strtotime($paymentSchedule['check_out_date']))); ?>
                                    <?php endif; ?>
                                </p>
                                <a class="owner-renter-chat-button" href="chat.php?listing_id=<?php echo (int) $ownerListing['id']; ?>&amp;user_id=<?php echo (int) $paymentSchedule['renter_id']; ?>">
                                    <i class="fa-regular fa-comments" aria-hidden="true"></i> Message renter
                                </a>
                                <?php $evictionNotice = $ownerEvictionNoticesByRequest[$paymentSchedule['request_id']] ?? null; ?>
                                <?php if ($evictionNotice): ?>
                                    <div class="rental-eviction-notice">
                                        <strong>Notice sent</strong>
                                        <p>Move-out date: <?php echo $escape(date('M j, Y', strtotime($evictionNotice['effective_date']))); ?></p>
                                        <p><?php echo nl2br($escape($evictionNotice['reason'])); ?></p>
                                        <small>The renter can see this notice in their dashboard. It does not end the rental automatically.</small>
                                    </div>
                                <?php else: ?>
                                    <form method="POST" action="dashboard.php#owner-listings" class="rental-eviction-notice-form" onsubmit="return confirm('Send this eviction notice to the renter? This will not automatically end the rental.');">
                                        <input type="hidden" name="csrf_token" value="<?php echo $escape($houseSubmissionCsrf); ?>">
                                        <input type="hidden" name="action" value="issue_rental_eviction_notice">
                                        <input type="hidden" name="request_id" value="<?php echo (int) $paymentSchedule['request_id']; ?>">
                                        <strong>Give eviction notice</strong>
                                        <p>Choose a future move-out date and explain the reason. This notice is sent in-app and does not automatically end the rental. Check applicable local requirements before issuing.</p>
                                        <label>Move-out date
                                            <input type="date" name="effective_date" min="<?php echo $escape((new DateTimeImmutable('tomorrow', new DateTimeZone('Asia/Manila')))->format('Y-m-d')); ?>" required>
                                        </label>
                                        <label>Reason for notice
                                            <textarea name="reason" rows="3" maxlength="1000" required></textarea>
                                        </label>
                                        <button type="submit" class="owner-rental-cancel-button">Send eviction notice</button>
                                    </form>
                                <?php endif; ?>
                                <?php if ($paymentSchedule['periods']): ?>
                                    <div class="owner-payment-list" aria-label="Monthly rent payment schedule">
                                        <?php foreach ($paymentSchedule['periods'] as $period): ?>
                                            <?php
                                            $paymentBalance = max(0, (float) $period['amount'] - (float) $period['paid_amount']);
                                            $paymentDeadline = getMonthlyPaymentDeadline($period['due_date']);
                                            ?>
                                            <div class="owner-payment-row">
                                                <span class="owner-payment-due">
                                                    <strong><?php echo $escape(date('M j, Y', strtotime($period['due_date']))); ?></strong>
                                                    <small>Monthly rent due</small>
                                                </span>
                                                <strong class="owner-payment-amount"><?php echo number_format((float) $period['amount'], 2); ?></strong>
                                                <span class="status-badge status-<?php echo $escape(str_replace(' ', '-', strtolower($period['status']))); ?>">
                                                    <?php echo $escape($period['status']); ?>
                                                </span>
                                                <small class="renter-payment-recorded">
                                                    Verified <?php echo number_format((float) $period['paid_amount'], 2); ?>
                                                    · Balance <?php echo number_format($paymentBalance, 2); ?>
                                                    <?php if ((float) $period['pending_amount'] > 0): ?>
                                                        · Under review <?php echo number_format((float) $period['pending_amount'], 2); ?>
                                                    <?php endif; ?>
                                                    <?php if ((float) $period['payout_paid_amount'] > 0): ?>
                                                        · Paid out to you <?php echo number_format((float) $period['payout_paid_amount'], 2); ?>
                                                    <?php endif; ?>
                                                    <?php if ((float) $period['payout_pending_amount'] > 0): ?>
                                                        · Held by RentEase for payout <?php echo number_format((float) $period['payout_pending_amount'], 2); ?>
                                                    <?php endif; ?>
                                                    <?php if ($paymentDeadline): ?>
                                                        · Due by <?php echo $escape(date('M j, Y', strtotime($paymentDeadline))); ?>
                                                    <?php endif; ?>
                                                </small>
                                            </div>
                                        <?php endforeach; ?>
                                    </div>
                                <?php else: ?>
                                    <p class="owner-payment-empty">No monthly due dates were found for this rental term.</p>
                                <?php endif; ?>
                            </div>
                        <?php elseif ($ownerListing['status'] === 'Rented'): ?>
                            <p class="owner-payment-empty">This listing is marked rented, but has no approved rental period to track payments against.</p>
                        <?php else: ?>
                            <p class="owner-payment-empty">Monthly payment tracking will appear after a rental is approved.</p>
                        <?php endif; ?>
                        <?php foreach ($ownerCompletedRentalReviewsByListing[(int) $ownerListing['id']] ?? [] as $completedRentalReview): ?>
                            <div class="rental-rating-card">
                                <h3>Rental completed with <?php echo $escape($completedRentalReview['renter_name']); ?></h3>
                                <p>Rental ended: <?php echo $escape(date('M j, Y', strtotime($completedRentalReview['completed_at'] ?: $completedRentalReview['check_out_date']))); ?></p>
                                <?php if ($completedRentalReview['owner_rating'] !== null): ?>
                                    <p class="rental-rating-result">Your rating: <?php echo rentalRatingStars((float) $completedRentalReview['owner_rating']); ?> <strong><?php echo (int) $completedRentalReview['owner_rating']; ?>/5</strong></p>
                                    <?php if ($completedRentalReview['owner_comment'] !== null && $completedRentalReview['owner_comment'] !== ''): ?>
                                        <p class="rental-rating-comment"><?php echo nl2br($escape($completedRentalReview['owner_comment'])); ?></p>
                                    <?php endif; ?>
                                <?php else: ?>
                                    <form method="POST" action="dashboard.php#owner-listings" class="rental-rating-form">
                                        <input type="hidden" name="csrf_token" value="<?php echo $escape($houseSubmissionCsrf); ?>">
                                        <input type="hidden" name="action" value="submit_rental_rating">
                                        <input type="hidden" name="request_id" value="<?php echo (int) $completedRentalReview['request_id']; ?>">
                                        <fieldset class="rental-rating-fieldset">
                                            <legend>Your rating</legend>
                                            <div class="rental-rating-choices">
                                                <input id="owner-rating-<?php echo (int) $completedRentalReview['request_id']; ?>-5" type="radio" name="rating" value="5" required>
                                                <label for="owner-rating-<?php echo (int) $completedRentalReview['request_id']; ?>-5" aria-label="5 stars - Excellent"><i class="fa-solid fa-star" aria-hidden="true"></i></label>
                                                <input id="owner-rating-<?php echo (int) $completedRentalReview['request_id']; ?>-4" type="radio" name="rating" value="4">
                                                <label for="owner-rating-<?php echo (int) $completedRentalReview['request_id']; ?>-4" aria-label="4 stars - Good"><i class="fa-solid fa-star" aria-hidden="true"></i></label>
                                                <input id="owner-rating-<?php echo (int) $completedRentalReview['request_id']; ?>-3" type="radio" name="rating" value="3">
                                                <label for="owner-rating-<?php echo (int) $completedRentalReview['request_id']; ?>-3" aria-label="3 stars - Okay"><i class="fa-solid fa-star" aria-hidden="true"></i></label>
                                                <input id="owner-rating-<?php echo (int) $completedRentalReview['request_id']; ?>-2" type="radio" name="rating" value="2">
                                                <label for="owner-rating-<?php echo (int) $completedRentalReview['request_id']; ?>-2" aria-label="2 stars - Poor"><i class="fa-solid fa-star" aria-hidden="true"></i></label>
                                                <input id="owner-rating-<?php echo (int) $completedRentalReview['request_id']; ?>-1" type="radio" name="rating" value="1">
                                                <label for="owner-rating-<?php echo (int) $completedRentalReview['request_id']; ?>-1" aria-label="1 star - Very poor"><i class="fa-solid fa-star" aria-hidden="true"></i></label>
                                            </div>
                                        </fieldset>
                                        <label>Comment (optional)
                                            <textarea name="comment" rows="2" maxlength="1000" placeholder="Share a brief note about your renter"></textarea>
                                        </label>
                                        <button type="submit" class="dashboard-primary-button">Rate renter</button>
                                    </form>
                                <?php endif; ?>
                                <?php if ($completedRentalReview['renter_rating'] !== null): ?>
                                    <p class="rental-rating-counterpart">
                                        Renter rated this home: <?php echo rentalRatingStars((float) $completedRentalReview['renter_rating']); ?> <strong><?php echo (int) $completedRentalReview['renter_rating']; ?>/5</strong>
                                        <?php if ($completedRentalReview['renter_comment'] !== null && $completedRentalReview['renter_comment'] !== ''): ?>
                                            <span><?php echo nl2br($escape($completedRentalReview['renter_comment'])); ?></span>
                                        <?php endif; ?>
                                    </p>
                                <?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                    </article>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>

    <section class="listing-submit-card owner-dashboard-panel" id="submit-listing" role="tabpanel" tabindex="0" aria-labelledby="owner-tab-submit-listing" data-owner-panel="submit-listing">
        <header class="listing-submit-heading">
            <span class="listing-submit-icon"><i class="fa-solid fa-house-circle-check" aria-hidden="true"></i></span>
            <span class="eyebrow">SHARE YOUR PROPERTY</span>
            <h1>Submit a listing</h1>
            <p>Tell us about your property. An admin will review it before it appears on the homepage.</p>
        </header>
        <form method="POST" action="dashboard.php#submit-listing" enctype="multipart/form-data" class="property-form public-property-form">
            <input type="hidden" name="csrf_token" value="<?php echo $escape($houseSubmissionCsrf); ?>">
            <label>Listing title
                <input type="text" name="title" maxlength="120" value="<?php echo $escape($formValues['title'] ?? ''); ?>" placeholder="e.g. Sunlit family home" required>
            </label>
            <label>Description
                <textarea name="description" rows="4" maxlength="10000" placeholder="Describe the home and its best features" required><?php echo $escape($formValues['description'] ?? ''); ?></textarea>
            </label>
            <label>Street address
                <input type="text" name="address" maxlength="255" value="<?php echo $escape($formValues['address'] ?? ''); ?>" placeholder="Street and number" required>
            </label>
            <div class="form-row">
                <label>City
                    <input type="text" name="city" maxlength="120" value="<?php echo $escape($formValues['city'] ?? ''); ?>" placeholder="City" required>
                </label>
                <label>Property type
                    <select name="property_type" required>
                        <?php foreach ($propertyTypes as $type): ?>
                            <option value="<?php echo $escape($type); ?>" <?php echo ($formValues['property_type'] ?? 'House') === $type ? 'selected' : ''; ?>>
                                <?php echo $escape($type); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </label>
            </div>
            <label>Asking price
                <input type="number" name="price" min="0" max="9999999999.99" step="0.01" value="<?php echo $escape($formValues['price'] ?? ''); ?>" placeholder="0.00" required>
            </label>
            <label class="listing-image-upload">Property photo <span class="optional-label">Optional · JPEG, PNG or WebP · up to 5 MB</span>
                <input type="file" name="listing_image" accept="image/jpeg,image/png,image/webp">
                <small>A clear photo helps renters picture the space.</small>
            </label>
            <div class="form-row">
                <label>Bedrooms
                    <input type="number" name="bedrooms" min="0" max="255" step="1" value="<?php echo $escape($formValues['bedrooms'] ?? '0'); ?>" required>
                </label>
                <label>Bathrooms
                    <input type="number" name="bathrooms" min="0" max="255" step="1" value="<?php echo $escape($formValues['bathrooms'] ?? '0'); ?>" required>
                </label>
                <label>Floors
                    <input type="number" name="floors" min="1" max="255" step="1" value="<?php echo $escape($formValues['floors'] ?? '1'); ?>" required>
                </label>
            </div>
            <button type="submit" class="dashboard-primary-button form-submit">
                Submit for admin review <i class="fa-solid fa-arrow-right" aria-hidden="true"></i>
            </button>
        </form>
    </section>

    <?php
    $savedHomesPanelId = 'owner-profile';
    $savedHomesPanelTabId = 'owner-tab-profile';
    include __DIR__ . '/includes/saved-homes-panel.php';
    ?>
        </div>
    </div>
</main>

<?php include __DIR__ . '/includes/footer.php'; ?>
