<?php
require_once __DIR__ . '/rental-payments.php';
require_once __DIR__ . '/rental-payment-reports.php';
require_once __DIR__ . '/maya-checkout.php';
require_once __DIR__ . '/rental-ratings.php';

$pdo = getDBConnection();
$renterId = (int) $_SESSION['user_id'];
$profileUserStatement = $pdo->prepare(
    'SELECT full_name, email, created_at FROM users WHERE id = :user_id LIMIT 1'
);
$profileUserStatement->execute(['user_id' => $renterId]);
$profileUser = $profileUserStatement->fetch();
if (!$profileUser) {
    throw new RuntimeException('The renter profile could not be loaded.');
}
$rentalPaymentCsrf = $_SESSION['rental_payment_csrf'] ?? null;
if (!$rentalPaymentCsrf) {
    $_SESSION['rental_payment_csrf'] = bin2hex(random_bytes(32));
    $rentalPaymentCsrf = $_SESSION['rental_payment_csrf'];
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'cancel_rental_request') {
    if (!hash_equals((string) $rentalPaymentCsrf, (string) ($_POST['csrf_token'] ?? ''))) {
        http_response_code(400);
        exit('Your cancellation form expired. Refresh the page and try again.');
    }

    $requestIdInput = trim((string) ($_POST['request_id'] ?? ''));
    $requestId = $requestIdInput === '' ? false : filter_var($requestIdInput, FILTER_VALIDATE_INT);
    if (!$requestId || $requestId < 1) {
        $_SESSION['renter_dashboard_error'] = 'Choose a valid rental request to cancel.';
    } else {
        $cancelResult = cancelPendingRentalRequest($pdo, $renterId, (int) $requestId);
        $_SESSION[$cancelResult['success'] ? 'renter_dashboard_success' : 'renter_dashboard_error']
            = $cancelResult['message'];
    }

    header('Location: dashboard.php#renter-requests');
    exit();
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'request_rental_payment_refund') {
    if (!hash_equals((string) $rentalPaymentCsrf, (string) ($_POST['csrf_token'] ?? ''))) {
        http_response_code(400);
        exit('Your refund request form expired. Refresh the page and try again.');
    }

    $reportIdInput = trim((string) ($_POST['report_id'] ?? ''));
    $reportId = $reportIdInput === '' ? false : filter_var($reportIdInput, FILTER_VALIDATE_INT);
    if (!$reportId || $reportId < 1) {
        $_SESSION['renter_dashboard_error'] = 'Choose a valid accepted payment to request a refund.';
    } else {
        $refundRequestResult = requestRentalPaymentRefund(
            $pdo,
            (int) $reportId,
            $renterId,
            trim((string) ($_POST['refund_request_note'] ?? ''))
        );
        $_SESSION[$refundRequestResult['success'] ? 'renter_dashboard_success' : 'renter_dashboard_error']
            = $refundRequestResult['message'];
    }

    header('Location: dashboard.php#renter-requests');
    exit();
}
$rentalRatingCsrf = rentalRatingCsrfToken();
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'submit_rental_rating') {
    if (!hash_equals($rentalRatingCsrf, (string) ($_POST['csrf_token'] ?? ''))) {
        http_response_code(400);
        exit('Your rating form expired. Refresh the page and try again.');
    }

    $requestIdInput = trim((string) ($_POST['request_id'] ?? ''));
    $requestId = $requestIdInput === '' ? false : filter_var($requestIdInput, FILTER_VALIDATE_INT);
    $ratingInput = trim((string) ($_POST['rating'] ?? ''));
    $rating = $ratingInput === '' ? false : filter_var($ratingInput, FILTER_VALIDATE_INT);
    if (!$requestId || $requestId < 1 || $rating === false) {
        $_SESSION['renter_dashboard_error'] = 'Choose a rental and a rating from 1 to 5 stars.';
    } else {
        $ratingResult = submitRentalRating(
            $pdo,
            (int) $requestId,
            $renterId,
            (int) $rating,
            trim((string) ($_POST['comment'] ?? ''))
        );
        $_SESSION[$ratingResult['success'] ? 'renter_dashboard_success' : 'renter_dashboard_error']
            = $ratingResult['message'];
    }

    header('Location: dashboard.php#renter-places');
    exit();
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'start_rental_checkout') {
    if (!hash_equals((string) $rentalPaymentCsrf, (string) ($_POST['csrf_token'] ?? ''))) {
        http_response_code(400);
        exit('Your payment form expired. Refresh the page and try again.');
    }

    $requestIdInput = trim((string) ($_POST['request_id'] ?? ''));
    $requestId = $requestIdInput === '' ? false : filter_var($requestIdInput, FILTER_VALIDATE_INT);
    if (!$requestId || $requestId < 1) {
        $_SESSION['renter_dashboard_error'] = 'Choose a valid rental request.';
    } elseif (($_POST['payment_type'] ?? '') === 'BookingFee') {
        $_SESSION['renter_dashboard_error'] = 'Booking-fee payments are disabled in this demo.';
    } else {
        $result = createMayaRentalCheckout(
            $pdo,
            $renterId,
            (int) $requestId,
            (string) ($_POST['payment_type'] ?? ''),
            trim((string) ($_POST['due_date'] ?? '')),
            trim((string) ($_POST['amount'] ?? ''))
        );
        if ($result['success']) {
            header('Location: ' . $result['checkout_url'], true, 303);
            exit();
        }
        $_SESSION['renter_dashboard_error'] = $result['message'];
    }

    header('Location: dashboard.php#renter-requests');
    exit();
}

$error = $_SESSION['renter_dashboard_error'] ?? null;
$success = $_SESSION['renter_dashboard_success'] ?? null;
unset($_SESSION['renter_dashboard_error'], $_SESSION['renter_dashboard_success']);

$rentalRequestsStmt = $pdo->prepare(
    'SELECT rental_requests.id AS request_id, rental_requests.status,
            rental_requests.check_in_date, rental_requests.check_out_date,
            rental_requests.created_at, rental_requests.updated_at,
            listings.id AS listing_id, listings.title, listings.address, listings.city,
            listings.price, listings.status AS listing_status
     FROM rental_requests
     INNER JOIN listings ON listings.id = rental_requests.listing_id
     WHERE rental_requests.user_id = :renter_id
     ORDER BY rental_requests.updated_at DESC, rental_requests.id DESC'
);
$rentalRequestsStmt->execute(['renter_id' => $renterId]);
$rentalRequests = $rentalRequestsStmt->fetchAll();
$unhandledRentalRequestCount = count(array_filter(
    $rentalRequests,
    static fn (array $request): bool => in_array(
        $request['status'],
        ['Pending', 'Awaiting Booking Fee', 'Booking Fee Under Review'],
        true
    )
));

$paymentReportsStmt = $pdo->prepare(
    'SELECT rental_payment_reports.rental_request_id, rental_payment_reports.payment_type,
            rental_payment_reports.id AS report_id,
            rental_payment_reports.due_date, rental_payment_reports.amount,
            rental_payment_reports.payment_method, rental_payment_reports.reference,
            rental_payment_reports.provider_checkout_id, rental_payment_reports.gateway_status,
            rental_payment_reports.status, rental_payment_reports.review_note,
            rental_payment_reports.submitted_at, rental_payment_reports.reviewed_at,
            rental_payment_reports.refund_reference, rental_payment_reports.refunded_at,
            rental_payment_reports.refund_request_status,
            rental_payment_reports.refund_request_note,
            rental_payment_reports.refund_requested_at,
            rental_payment_reports.refund_request_admin_note,
            CASE
                WHEN rental_payment_reports.reviewed_at <= DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 1 DAY)
                 AND rental_payment_reports.reviewed_at >= DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 7 DAY)
                THEN 1 ELSE 0
            END AS refund_window_open,
            CASE
                WHEN rental_payment_reports.reviewed_at > DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 1 DAY)
                THEN 1 ELSE 0
            END AS refund_window_too_early
     FROM rental_payment_reports
     INNER JOIN rental_requests ON rental_requests.id = rental_payment_reports.rental_request_id
     WHERE rental_requests.user_id = :renter_id
     ORDER BY rental_payment_reports.submitted_at DESC, rental_payment_reports.id DESC'
);
$paymentReportsStmt->execute(['renter_id' => $renterId]);
$paymentReportsByRequest = [];
foreach ($paymentReportsStmt->fetchAll() as $paymentReport) {
    $paymentReportsByRequest[(int) $paymentReport['rental_request_id']][] = $paymentReport;
}

$demoBookingFeeReportsStmt = $pdo->prepare(
    'SELECT rental_booking_fee_submissions.rental_request_id,
            rental_booking_fee_submissions.amount,
            rental_booking_fee_submissions.payment_method,
            rental_booking_fee_submissions.status,
            rental_booking_fee_submissions.submitted_at,
            rental_booking_fee_submissions.reviewed_at,
            listings.price
     FROM rental_booking_fee_submissions
     INNER JOIN rental_requests ON rental_requests.id = rental_booking_fee_submissions.rental_request_id
     INNER JOIN listings ON listings.id = rental_requests.listing_id
     WHERE rental_requests.user_id = :renter_id'
);
$demoBookingFeeReportsStmt->execute(['renter_id' => $renterId]);
$demoBookingFeeReportsByRequest = [];
foreach ($demoBookingFeeReportsStmt->fetchAll() as $demoBookingFeeReport) {
    $demoBookingFeeReportsByRequest[(int) $demoBookingFeeReport['rental_request_id']] = $demoBookingFeeReport;
}

$rentedPlacesStmt = $pdo->prepare(
    "SELECT rental_requests.id AS request_id, rental_requests.status,
            rental_requests.check_in_date, rental_requests.check_out_date,
            rental_requests.completed_at, rental_requests.updated_at,
            listings.id AS listing_id, listings.title, listings.address, listings.city,
            listings.price, listings.image_url, listings.submitted_by,
            rental_payments.due_date AS paid_due_date,
            rental_payments.amount AS paid_amount,
            rental_payments.paid_at
     FROM rental_requests
     INNER JOIN listings ON listings.id = rental_requests.listing_id
     LEFT JOIN rental_payments ON rental_payments.rental_request_id = rental_requests.id
     WHERE rental_requests.user_id = :renter_id
       AND rental_requests.status IN ('Approved', 'Completed')
     ORDER BY rental_requests.updated_at DESC, rental_payments.due_date ASC"
);
$rentedPlacesStmt->execute(['renter_id' => $renterId]);
$rentedPlaceRows = [];
foreach ($rentedPlacesStmt->fetchAll() as $rentedPlaceRow) {
    $requestId = (int) $rentedPlaceRow['request_id'];
    if (!isset($rentedPlaceRows[$requestId])) {
        $rentedPlaceRows[$requestId] = [
            'request_id' => $requestId,
            'listing_id' => (int) $rentedPlaceRow['listing_id'],
            'title' => $rentedPlaceRow['title'],
            'address' => $rentedPlaceRow['address'],
            'city' => $rentedPlaceRow['city'],
            'price' => $rentedPlaceRow['price'],
            'image_url' => $rentedPlaceRow['image_url'],
            'submitted_by' => $rentedPlaceRow['submitted_by'],
            'status' => $rentedPlaceRow['status'],
            'check_in_date' => $rentedPlaceRow['check_in_date'],
            'check_out_date' => $rentedPlaceRow['check_out_date'],
            'completed_at' => $rentedPlaceRow['completed_at'],
            'paid_periods' => [],
        ];
    }
    if ($rentedPlaceRow['paid_due_date'] !== null) {
        $rentedPlaceRows[$requestId]['paid_periods'][$rentedPlaceRow['paid_due_date']] = [
            'amount' => $rentedPlaceRow['paid_amount'],
            'paid_at' => $rentedPlaceRow['paid_at'],
        ];
    }
}

$todayDate = (new DateTimeImmutable('today'))->format('Y-m-d');
$rentedPlaces = [];
foreach ($rentedPlaceRows as $rentedPlace) {
    $rentedPlace['payment_periods'] = [];
    if ($rentedPlace['check_in_date'] && $rentedPlace['check_out_date']) {
        $requestReports = $paymentReportsByRequest[$rentedPlace['request_id']] ?? [];
        foreach (getMonthlyRentalDueDates(
            (string) $rentedPlace['check_in_date'],
            (string) $rentedPlace['check_out_date']
        ) as $dueDate) {
            $payment = $rentedPlace['paid_periods'][$dueDate] ?? null;
            $periodReports = array_values(array_filter(
                $requestReports,
                static function (array $report) use ($dueDate): bool {
                    return $report['payment_type'] === 'MonthlyRent' && $report['due_date'] === $dueDate;
                }
            ));
            $verifiedAmount = 0.0;
            $pendingAmount = 0.0;
            foreach ($periodReports as $periodReport) {
                if ($periodReport['status'] === 'Verified') {
                    $verifiedAmount += (float) $periodReport['amount'];
                } elseif ($periodReport['status'] === 'Pending') {
                    $pendingAmount += (float) $periodReport['amount'];
                }
            }
            $outstanding = max(
                0,
                (float) $rentedPlace['price'] - (float) ($payment['amount'] ?? 0) - $verifiedAmount
            );
            $balance = max(0, $outstanding - $pendingAmount);
            $deadline = getMonthlyPaymentDeadline($dueDate);
            if ($outstanding <= 0) {
                $periodStatus = 'Paid';
            } elseif ($balance <= 0) {
                $periodStatus = 'Under review';
            } elseif ($deadline && $todayDate > $deadline) {
                $periodStatus = 'Overdue';
            } elseif ($dueDate <= $todayDate) {
                $periodStatus = 'Due';
            } else {
                $periodStatus = 'Upcoming';
            }
            $rentedPlace['payment_periods'][] = [
                'due_date' => $dueDate,
                'amount' => $rentedPlace['price'],
                'paid_at' => $payment['paid_at'] ?? null,
                'verified_amount' => min(
                    (float) $rentedPlace['price'],
                    (float) ($payment['amount'] ?? 0) + $verifiedAmount
                ),
                'pending_amount' => min($pendingAmount, $outstanding),
                'balance' => $balance,
                'deadline' => $deadline,
                'status' => $periodStatus,
                'reports' => $periodReports,
            ];
        }
    }
    $rentedPlaces[] = $rentedPlace;
}

$renterEvictionNoticesStmt = $pdo->prepare(
    'SELECT rental_eviction_notices.rental_request_id, rental_eviction_notices.effective_date,
            rental_eviction_notices.reason, rental_eviction_notices.created_at
     FROM rental_eviction_notices
     INNER JOIN rental_requests
       ON rental_requests.id = rental_eviction_notices.rental_request_id
     WHERE rental_requests.user_id = :renter_id'
);
$renterEvictionNoticesStmt->execute(['renter_id' => $renterId]);
$renterEvictionNoticesByRequest = [];
foreach ($renterEvictionNoticesStmt->fetchAll() as $renterEvictionNotice) {
    $renterEvictionNoticesByRequest[(int) $renterEvictionNotice['rental_request_id']] = $renterEvictionNotice;
}
$unreadOwnerMessagesStmt = $pdo->prepare(
    "SELECT listing_messages.listing_id, COUNT(*) AS unread_count
     FROM listing_messages
     INNER JOIN listings ON listings.id = listing_messages.listing_id
     INNER JOIN rental_requests
       ON rental_requests.listing_id = listings.id
      AND rental_requests.user_id = :renter_id
      AND rental_requests.status = 'Approved'
     WHERE listings.submitted_by IS NOT NULL
       AND listing_messages.sender_id = listings.submitted_by
       AND listing_messages.recipient_id = :recipient_id
       AND listing_messages.read_at IS NULL
     GROUP BY listing_messages.listing_id"
);
$unreadOwnerMessagesStmt->execute([
    'renter_id' => $renterId,
    'recipient_id' => $renterId,
]);
$unreadOwnerMessagesByListing = [];
foreach ($unreadOwnerMessagesStmt->fetchAll() as $unreadOwnerMessage) {
    $unreadOwnerMessagesByListing[(int) $unreadOwnerMessage['listing_id']]
        = (int) $unreadOwnerMessage['unread_count'];
}

$rentalRatingsStmt = $pdo->prepare(
    'SELECT rental_request_id, reviewer_id, reviewee_id, review_type, rating, comment
     FROM rental_ratings
     WHERE reviewer_id = :reviewer_id OR reviewee_id = :reviewee_id
     ORDER BY created_at DESC, id DESC'
);
$rentalRatingsStmt->execute([
    'reviewer_id' => $renterId,
    'reviewee_id' => $renterId,
]);
$rentalRatingsByRequest = [];
foreach ($rentalRatingsStmt->fetchAll() as $rentalRating) {
    $requestId = (int) $rentalRating['rental_request_id'];
    if ((int) $rentalRating['reviewer_id'] === $renterId) {
        $rentalRatingsByRequest[$requestId]['given'] = $rentalRating;
    } elseif (
        (int) ($rentalRating['reviewee_id'] ?? 0) === $renterId
        && $rentalRating['review_type'] === 'Renter'
    ) {
        $rentalRatingsByRequest[$requestId]['received'] = $rentalRating;
    }
}

$escape = static function ($value): string {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
};
$pageTitle = 'Profile - RentEase';
$bodyClass = 'site-page-body';
include __DIR__ . '/header.php';
?>

<main class="listing-submit-page owner-dashboard-page profile-dashboard-page renter-dashboard-page" data-dashboard-tabs>
    <div class="profile-page-layout">
        <aside class="profile-page-sidebar">
            <p class="profile-sidebar-heading">Profile</p>
            <nav class="owner-dashboard-tabs" role="tablist" aria-label="Renter profile sections">
                <button id="renter-tab-about" type="button" role="tab" aria-selected="false" aria-controls="renter-about" tabindex="-1" data-owner-tab="renter-about">
                    <i class="fa-regular fa-user" aria-hidden="true"></i> About me
                </button>
                <button id="renter-tab-requests" type="button" role="tab" aria-selected="true" aria-controls="renter-requests" data-owner-tab="renter-requests">
                    <i class="fa-regular fa-file-lines" aria-hidden="true"></i> Rental requests
                    <?php if ($unhandledRentalRequestCount > 0): ?>
                        <span aria-label="<?php echo $unhandledRentalRequestCount; ?> unhandled rental requests"><?php echo $unhandledRentalRequestCount; ?></span>
                    <?php endif; ?>
                </button>
                <button id="renter-tab-places" type="button" role="tab" aria-selected="false" aria-controls="renter-places" tabindex="-1" data-owner-tab="renter-places">
                    <i class="fa-solid fa-key" aria-hidden="true"></i> Rented places
                    <span><?php echo count($rentedPlaces); ?></span>
                </button>
                <button id="renter-tab-profile" type="button" role="tab" aria-selected="false" aria-controls="renter-profile" tabindex="-1" data-owner-tab="renter-profile">
                    <i class="fa-regular fa-bookmark" aria-hidden="true"></i> Saved homes
                </button>
            </nav>
        </aside>
        <div class="profile-page-content">
    <header class="owner-dashboard-heading">
        <div>
            <p class="eyebrow">RENTER WORKSPACE</p>
            <h1>Profile</h1>
            <p>Your account overview, saved homes, and rental activity.</p>
        </div>
        <a class="listing-submit-back" href="index.php#homes">
            <i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i> Explore homes
        </a>
    </header>

    <div class="owner-dashboard-overview" aria-label="Rental overview">
        <article>
            <span class="owner-dashboard-overview-icon"><i class="fa-regular fa-file-lines" aria-hidden="true"></i></span>
            <span><strong><?php echo count($rentalRequests); ?></strong><small>Rental requests</small></span>
        </article>
        <article>
            <span class="owner-dashboard-overview-icon owner-dashboard-overview-icon--requests"><i class="fa-solid fa-key" aria-hidden="true"></i></span>
            <span><strong><?php echo count($rentedPlaces); ?></strong><small>Rented places</small></span>
        </article>
    </div>

    <?php if ($error): ?>
        <div class="alert alert-danger listing-submit-alert" role="alert"><?php echo $escape($error); ?></div>
    <?php endif; ?>
    <?php if ($success): ?>
        <div class="alert alert-success listing-submit-alert" role="status"><?php echo $escape($success); ?></div>
    <?php endif; ?>

    <?php
    $profilePanelId = 'renter-about';
    $profilePanelTabId = 'renter-tab-about';
    $profileRoleLabel = 'Renter';
    include __DIR__ . '/profile-about-panel.php';
    ?>

    <section class="my-submissions-panel owner-dashboard-panel" id="renter-requests" role="tabpanel" tabindex="0" aria-labelledby="renter-tab-requests" data-owner-panel="renter-requests">
        <div class="panel-heading">
            <div>
                <h2>Rental requests</h2>
                <p>Follow each request while it is reviewed by the homeowner or admin.</p>
            </div>
        </div>
        <?php if ($rentalRequests): ?>
            <div class="renter-request-list">
                <?php foreach ($rentalRequests as $request): ?>
                    <article class="renter-request-card">
                        <div class="renter-request-heading">
                            <div>
                                <h3><?php echo $escape($request['title']); ?></h3>
                                <p><?php echo $escape($request['address'] . ', ' . $request['city']); ?></p>
                            </div>
                            <span class="status-badge status-<?php echo $escape(str_replace(' ', '-', strtolower($request['status']))); ?>">
                                <?php echo $escape($request['status']); ?>
                            </span>
                        </div>
                        <p class="renter-request-details">
                            <?php if (!empty($request['check_in_date']) && !empty($request['check_out_date'])): ?>
                                Requested <?php echo $escape(date('M j, Y', strtotime($request['check_in_date']))); ?>
                                – <?php echo $escape(date('M j, Y', strtotime($request['check_out_date']))); ?>
                                ·
                            <?php endif; ?>
                            <?php echo number_format((float) $request['price'], 2); ?> / month
                        </p>
                        <div class="renter-request-footer">
                            <small>Updated <?php echo $escape(date('M j, Y', strtotime($request['updated_at']))); ?></small>
                            <a class="text-action" href="listing.php?id=<?php echo (int) $request['listing_id']; ?>">View home</a>
                        </div>
                        <?php if ($request['status'] === 'Awaiting Booking Fee'): ?>
                            <?php $bookingFee = getRentalDownPaymentAmount((float) $request['price']); ?>
                            <?php $demoBookingFeeReport = $demoBookingFeeReportsByRequest[(int) $request['request_id']] ?? null; ?>
                            <div class="owner-rental-payment">
                                <h4>Demo booking-fee placeholder</h4>
                                <p>
                                    <?php if ($demoBookingFeeReport && $demoBookingFeeReport['status'] === 'RejectedByAdmin'): ?>
                                        The admin rejected the previous demo report. You can submit another report; no payment was collected.
                                    <?php else: ?>
                                        The booking fee would be <strong><?php echo number_format($bookingFee, 2); ?></strong>. This is a demo only; no payment will be collected.
                                    <?php endif; ?>
                                </p>
                                <div class="owner-rental-payment-actions">
                                    <a class="dashboard-primary-button" href="booking-confirmation.php?request_id=<?php echo (int) $request['request_id']; ?>">Confirm and pay</a>
                                    <form method="POST" action="dashboard.php#renter-requests" onsubmit="return confirm('Cancel?');">
                                        <input type="hidden" name="csrf_token" value="<?php echo $escape($rentalPaymentCsrf); ?>">
                                        <input type="hidden" name="action" value="cancel_rental_request">
                                        <input type="hidden" name="request_id" value="<?php echo (int) $request['request_id']; ?>">
                                        <button class="owner-rental-cancel-button" type="submit">Cancel request</button>
                                    </form>
                                </div>
                            </div>
                        <?php elseif ($request['status'] === 'Booking Fee Under Review'): ?>
                            <?php $demoBookingFeeReport = $demoBookingFeeReportsByRequest[(int) $request['request_id']] ?? null; ?>
                            <div class="booking-confirm-demo-note">
                                <?php if ($demoBookingFeeReport && $demoBookingFeeReport['status'] === 'PendingOwnerReview'): ?>
                                    Admin approved your demo report and sent it to the homeowner for review.
                                <?php else: ?>
                                    Your demo booking-fee report is awaiting admin review.
                                <?php endif; ?>
                                No payment was collected.
                                <?php if ($demoBookingFeeReport): ?>
                                    Reported amount: <strong><?php echo number_format((float) $demoBookingFeeReport['amount'], 2); ?></strong>
                                    via <?php echo $escape($demoBookingFeeReport['payment_method']); ?>.
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>
                        <?php if (!empty($paymentReportsByRequest[$request['request_id']])): ?>
                            <div class="renter-payment-report-history">
                                <h4>Payment report history</h4>
                                <?php foreach ($paymentReportsByRequest[$request['request_id']] as $report): ?>
                                    <p>
                                        <?php echo $escape($report['payment_type'] === 'BookingFee' ? 'Booking fee' : 'Monthly rent'); ?>
                                        <?php if ($report['due_date']): ?>for <?php echo $escape(date('M j, Y', strtotime($report['due_date']))); ?><?php endif; ?>
                                        · <?php echo number_format((float) $report['amount'], 2); ?>
                                        · <strong><?php echo $escape($report['status']); ?></strong>
                                        <?php if ($report['status'] === 'Pending' && $report['provider_checkout_id']): ?> · Awaiting admin confirmation in Maya<?php elseif ($report['status'] === 'Pending'): ?> · Awaiting admin review<?php endif; ?>
                                        <?php if ($report['status'] === 'Refunded' && $report['refund_reference']): ?>
                                            · Refund sent <?php echo $escape(date('M j, Y', strtotime($report['refunded_at']))); ?>
                                            · Reference <?php echo $escape($report['refund_reference']); ?>
                                        <?php endif; ?>
                                    </p>
                                    <?php if ($report['status'] === 'Verified' && !$report['refund_reference']): ?>
                                        <?php if ($report['refund_request_status'] === 'Pending'): ?>
                                            <p class="renter-refund-request-status">
                                                Refund request submitted <?php echo $escape(date('M j, Y', strtotime($report['refund_requested_at']))); ?>; awaiting admin review.
                                                Your reason: <?php echo $escape($report['refund_request_note']); ?>
                                            </p>
                                        <?php elseif ($report['refund_request_status'] === 'Approved'): ?>
                                            <p class="renter-refund-request-status">
                                                Your refund request was approved. The admin will record the transfer after sending the refund.
                                            </p>
                                        <?php elseif ($report['refund_request_status'] === 'Rejected'): ?>
                                            <p class="renter-refund-request-status">
                                                Refund request declined: <?php echo $escape($report['refund_request_admin_note']); ?>
                                            </p>
                                        <?php endif; ?>

                                        <?php if (
                                            (int) $report['refund_window_open']
                                            && in_array($report['refund_request_status'], ['None', 'Rejected'], true)
                                        ): ?>
                                            <form method="POST" action="dashboard.php#renter-requests" class="renter-refund-request-form">
                                                <input type="hidden" name="csrf_token" value="<?php echo $escape($rentalPaymentCsrf); ?>">
                                                <input type="hidden" name="action" value="request_rental_payment_refund">
                                                <input type="hidden" name="report_id" value="<?php echo (int) $report['report_id']; ?>">
                                                <label for="refundReason<?php echo (int) $report['report_id']; ?>">
                                                    Explain the problem for the admin to review
                                                    <textarea id="refundReason<?php echo (int) $report['report_id']; ?>" name="refund_request_note" rows="2" maxlength="500" required></textarea>
                                                </label>
                                                <button type="submit" class="filter-button">Request refund</button>
                                            </form>
                                        <?php elseif ((int) $report['refund_window_too_early']): ?>
                                            <small class="renter-refund-policy-note">Refund requests open 24 hours after payment acceptance.</small>
                                        <?php elseif ($report['refund_request_status'] !== 'Approved' && $report['refund_request_status'] !== 'Pending'): ?>
                                            <small class="renter-refund-policy-note">Refund requests must be submitted within 7 days after payment acceptance. Contact an admin for an exceptional situation.</small>
                                        <?php endif; ?>
                                    <?php endif; ?>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </article>
                <?php endforeach; ?>
            </div>
        <?php else: ?>
            <p class="my-submissions-empty">You have not sent any rental requests yet.</p>
        <?php endif; ?>
    </section>

    <section class="my-submissions-panel owner-dashboard-panel" id="renter-places" role="tabpanel" tabindex="0" aria-labelledby="renter-tab-places" data-owner-panel="renter-places">
        <div class="panel-heading">
            <div>
                <h2>Rented places</h2>
                <p>Track rent and rate each home after its checkout date. Homeowners can rate renters too.</p>
            </div>
        </div>
        <?php if ($rentedPlaces): ?>
            <div class="owner-listings-list">
                <?php foreach ($rentedPlaces as $rentedPlace): ?>
                    <article
                        class="owner-listing-card"
                    >
                        <?php $rentalCheckoutPassed = $rentedPlace['status'] === 'Completed' || ($rentedPlace['check_out_date'] && $rentedPlace['check_out_date'] <= $todayDate); ?>
                        <?php $rentalCompletedEarly = $rentedPlace['status'] === 'Completed'
                            && !empty($rentedPlace['completed_at'])
                            && !empty($rentedPlace['check_out_date'])
                            && substr((string) $rentedPlace['completed_at'], 0, 10) < $rentedPlace['check_out_date']; ?>
                        <button
                            class="renter-place-toggle"
                            type="button"
                            aria-expanded="false"
                            aria-controls="renter-place-details-<?php echo (int) $rentedPlace['request_id']; ?>"
                            data-renter-place-toggle
                        >
                            <span class="renter-place-toggle-title">
                                <strong><?php echo $escape($rentedPlace['title']); ?></strong>
                                <small><?php echo $escape($rentedPlace['address'] . ', ' . $rentedPlace['city']); ?></small>
                            </span>
                            <span class="status-badge status-<?php echo $rentalCheckoutPassed ? 'reviewed' : 'rented'; ?>">
                                <?php echo $rentalCheckoutPassed
                                    ? ($rentalCompletedEarly ? 'Completed (early)' : 'Completed')
                                    : 'Rented'; ?>
                            </span>
                            <span class="renter-place-toggle-price"><?php echo number_format((float) $rentedPlace['price'], 2); ?> / month</span>
                            <i class="fa-solid fa-chevron-down renter-place-toggle-icon" aria-hidden="true"></i>
                        </button>
                        <div
                            class="renter-place-details"
                            id="renter-place-details-<?php echo (int) $rentedPlace['request_id']; ?>"
                            hidden
                        >
                        <div class="owner-listing-summary">
                            <span class="my-submission-identity">
                                <?php if (!empty($rentedPlace['image_url'])): ?>
                                    <img src="<?php echo $escape($rentedPlace['image_url']); ?>" alt="" loading="lazy">
                                <?php else: ?>
                                    <span class="my-submission-placeholder"><i class="fa-solid fa-house" aria-hidden="true"></i></span>
                                <?php endif; ?>
                                <span>
                                    <strong><?php echo $escape($rentedPlace['title']); ?></strong>
                                    <small><?php echo $escape($rentedPlace['address'] . ', ' . $rentedPlace['city']); ?></small>
                                </span>
                            </span>
                            <div class="owner-listing-status">
                                <span class="status-badge status-<?php echo $rentalCheckoutPassed ? 'reviewed' : 'rented'; ?>">
                                    <?php echo $rentalCheckoutPassed
                                        ? ($rentalCompletedEarly ? 'Completed (early)' : 'Completed')
                                        : 'Rented'; ?>
                                </span>
                                <strong><?php echo number_format((float) $rentedPlace['price'], 2); ?> / month</strong>
                            </div>
                        </div>
                        <?php if (!empty($rentedPlace['check_in_date']) && !empty($rentedPlace['check_out_date'])): ?>
                            <p class="renter-place-term">
                                Rental term:
                                <?php echo $escape(date('M j, Y', strtotime($rentedPlace['check_in_date']))); ?>
                                – <?php echo $escape(date('M j, Y', strtotime($rentedPlace['check_out_date']))); ?>
                            </p>
                        <?php endif; ?>
                        <?php $evictionNotice = $renterEvictionNoticesByRequest[(int) $rentedPlace['request_id']] ?? null; ?>
                        <?php if ($evictionNotice): ?>
                            <div class="rental-eviction-notice renter-eviction-notice">
                                <strong>Eviction notice from your homeowner</strong>
                                <p>Move-out date: <?php echo $escape(date('M j, Y', strtotime($evictionNotice['effective_date']))); ?></p>
                                <p>Reason: <?php echo nl2br($escape($evictionNotice['reason'])); ?></p>
                                <small>Received <?php echo $escape(date('M j, Y', strtotime($evictionNotice['created_at']))); ?>. This notice does not automatically end the rental.</small>
                            </div>
                        <?php endif; ?>
                        <?php if ($rentedPlace['status'] === 'Completed'): ?>
                            <p class="booking-confirm-demo-note">This rental has ended. Review your payment history and rate your experience below.</p>
                        <?php endif; ?>
                        <?php $demoBookingFeeReport = $demoBookingFeeReportsByRequest[(int) $rentedPlace['request_id']] ?? null; ?>
                        <?php if ($demoBookingFeeReport && $demoBookingFeeReport['status'] === 'ApprovedWaitingForRent'): ?>
                            <p class="booking-confirm-demo-note">
                                Your rental was approved and is waiting for monthly rent. The demo booking fee was not collected and does not reduce rent.
                            </p>
                        <?php elseif ($demoBookingFeeReport && $demoBookingFeeReport['status'] === 'RentBalanceRequested'): ?>
                            <p class="booking-confirm-demo-note">
                                The homeowner approved your rental and requests the full first month of rent:
                                <strong><?php echo number_format((float) $demoBookingFeeReport['price'], 2); ?></strong>.
                                The demo booking fee was not collected and does not reduce rent.
                            </p>
                        <?php endif; ?>
                        <?php if ($rentedPlace['payment_periods']): ?>
                            <div class="owner-rental-payment">
                                <p class="owner-rental-payment-title">Monthly payment status</p>
                                <div class="owner-payment-list" aria-label="Monthly rent payment schedule">
                                    <?php foreach ($rentedPlace['payment_periods'] as $period): ?>
                                        <div class="owner-payment-row">
                                            <span class="owner-payment-due">
                                                <strong><?php echo $escape(date('M j, Y', strtotime($period['due_date']))); ?></strong>
                                                <small>Monthly rent due</small>
                                            </span>
                                            <strong class="owner-payment-amount"><?php echo number_format((float) $period['amount'], 2); ?></strong>
                                            <span class="status-badge status-<?php echo $escape(str_replace(' ', '-', strtolower($period['status']))); ?>">
                                                <?php echo $escape($period['status']); ?>
                                            </span>
                                            <?php if ($period['status'] !== 'Paid'): ?>
                                                <small class="renter-payment-recorded">
                                                    Verified <?php echo number_format((float) $period['verified_amount'], 2); ?>
                                                    · Balance <?php echo number_format((float) $period['balance'], 2); ?>
                                                    <?php if ((float) $period['pending_amount'] > 0): ?>
                                                        · Under review <?php echo number_format((float) $period['pending_amount'], 2); ?>
                                                    <?php endif; ?>
                                                    <?php if ($period['deadline']): ?>
                                                        · Due by <?php echo $escape(date('M j, Y', strtotime($period['deadline']))); ?>
                                                    <?php endif; ?>
                                                </small>
                                            <?php elseif (!empty($period['paid_at'])): ?>
                                                <small class="renter-payment-recorded">Recorded <?php echo $escape(date('M j, Y', strtotime($period['paid_at']))); ?></small>
                                            <?php endif; ?>
                                            <?php if ($rentedPlace['submitted_by'] !== null): ?>
                                                <?php $unreadOwnerMessageCount = $unreadOwnerMessagesByListing[(int) $rentedPlace['listing_id']] ?? 0; ?>
                                                <a
                                                    class="owner-renter-chat-button renter-payment-chat-link<?php echo $unreadOwnerMessageCount > 0 ? ' has-unread-message' : ''; ?>"
                                                    href="chat.php?listing_id=<?php echo (int) $rentedPlace['listing_id']; ?>"
                                                    <?php echo $unreadOwnerMessageCount > 0 ? 'aria-label="Chat with owner, ' . $unreadOwnerMessageCount . ' unread messages"' : ''; ?>
                                                >
                                                    <i class="fa-regular fa-comments" aria-hidden="true"></i> Chat with owner
                                                </a>
                                            <?php endif; ?>
                                            <?php if (
                                                $rentedPlace['status'] !== 'Completed'
                                                &&
                                                $period['status'] !== 'Paid'
                                                && $period['status'] !== 'Under review'
                                                && (float) $period['balance'] > 0
                                                && (float) $period['pending_amount'] === 0.0
                                            ): ?>
                                                <?php
                                                $suggestedDownPayment = min(
                                                    (float) $period['balance'],
                                                    getRentalDownPaymentAmount((float) $rentedPlace['price'])
                                                );
                                                ?>
                                                <form method="POST" action="dashboard.php#renter-places" class="rental-payment-report-form">
                                                    <input type="hidden" name="csrf_token" value="<?php echo $escape($rentalPaymentCsrf); ?>">
                                                    <input type="hidden" name="action" value="start_rental_checkout">
                                                    <input type="hidden" name="request_id" value="<?php echo (int) $rentedPlace['request_id']; ?>">
                                                    <input type="hidden" name="payment_type" value="MonthlyRent">
                                                    <input type="hidden" name="due_date" value="<?php echo $escape($period['due_date']); ?>">
                                                    <label>Amount to report
                                                        <select name="amount" required>
                                                            <option value="<?php echo $escape(number_format((float) $period['balance'], 2, '.', '')); ?>">Full balance · <?php echo number_format((float) $period['balance'], 2); ?></option>
                                                            <?php if (round($suggestedDownPayment, 2) < round((float) $period['balance'], 2)): ?>
                                                                <option value="<?php echo $escape(number_format($suggestedDownPayment, 2, '.', '')); ?>">Capped down payment · <?php echo number_format($suggestedDownPayment, 2); ?></option>
                                                            <?php endif; ?>
                                                        </select>
                                                    </label>
                                                    <button type="submit" class="dashboard-primary-button">Pay rent</button>
                                                </form>
                                            <?php endif; ?>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                                <p class="renter-payment-disclaimer">Pay securely through Maya Checkout. RentEase admins confirm the payment and manually release the owner payout. Monthly rent is due within seven days of each due date.</p>
                            </div>
                        <?php else: ?>
                            <p class="owner-payment-empty">No monthly payment periods are available for this rental term.</p>
                        <?php endif; ?>
                        <?php $rentalRatings = $rentalRatingsByRequest[(int) $rentedPlace['request_id']] ?? []; ?>
                        <?php if ($rentalCheckoutPassed): ?>
                            <div class="rental-rating-card">
                                <h3>Rate this home</h3>
                                <?php if (!empty($rentalRatings['given'])): ?>
                                    <p class="rental-rating-result">Your rating: <?php echo rentalRatingStars((float) $rentalRatings['given']['rating']); ?> <strong><?php echo (int) $rentalRatings['given']['rating']; ?>/5</strong></p>
                                    <?php if ($rentalRatings['given']['comment'] !== null && $rentalRatings['given']['comment'] !== ''): ?>
                                        <p class="rental-rating-comment"><?php echo nl2br($escape($rentalRatings['given']['comment'])); ?></p>
                                    <?php endif; ?>
                                <?php else: ?>
                                    <form method="POST" action="dashboard.php#renter-places" class="rental-rating-form">
                                        <input type="hidden" name="csrf_token" value="<?php echo $escape($rentalRatingCsrf); ?>">
                                        <input type="hidden" name="action" value="submit_rental_rating">
                                        <input type="hidden" name="request_id" value="<?php echo (int) $rentedPlace['request_id']; ?>">
                                        <fieldset class="rental-rating-fieldset">
                                            <legend>Your rating</legend>
                                            <div class="rental-rating-choices">
                                                <input id="renter-rating-<?php echo (int) $rentedPlace['request_id']; ?>-5" type="radio" name="rating" value="5" required>
                                                <label for="renter-rating-<?php echo (int) $rentedPlace['request_id']; ?>-5" aria-label="5 stars - Excellent"><i class="fa-solid fa-star" aria-hidden="true"></i></label>
                                                <input id="renter-rating-<?php echo (int) $rentedPlace['request_id']; ?>-4" type="radio" name="rating" value="4">
                                                <label for="renter-rating-<?php echo (int) $rentedPlace['request_id']; ?>-4" aria-label="4 stars - Good"><i class="fa-solid fa-star" aria-hidden="true"></i></label>
                                                <input id="renter-rating-<?php echo (int) $rentedPlace['request_id']; ?>-3" type="radio" name="rating" value="3">
                                                <label for="renter-rating-<?php echo (int) $rentedPlace['request_id']; ?>-3" aria-label="3 stars - Okay"><i class="fa-solid fa-star" aria-hidden="true"></i></label>
                                                <input id="renter-rating-<?php echo (int) $rentedPlace['request_id']; ?>-2" type="radio" name="rating" value="2">
                                                <label for="renter-rating-<?php echo (int) $rentedPlace['request_id']; ?>-2" aria-label="2 stars - Poor"><i class="fa-solid fa-star" aria-hidden="true"></i></label>
                                                <input id="renter-rating-<?php echo (int) $rentedPlace['request_id']; ?>-1" type="radio" name="rating" value="1">
                                                <label for="renter-rating-<?php echo (int) $rentedPlace['request_id']; ?>-1" aria-label="1 star - Very poor"><i class="fa-solid fa-star" aria-hidden="true"></i></label>
                                            </div>
                                        </fieldset>
                                        <label>Comment (optional)
                                            <textarea name="comment" rows="2" maxlength="1000" placeholder="Share a brief note about this home"></textarea>
                                        </label>
                                        <button type="submit" class="dashboard-primary-button">Submit rating</button>
                                    </form>
                                <?php endif; ?>
                                <?php if (!empty($rentalRatings['received'])): ?>
                                    <p class="rental-rating-counterpart">
                                        Homeowner rated you: <?php echo rentalRatingStars((float) $rentalRatings['received']['rating']); ?> <strong><?php echo (int) $rentalRatings['received']['rating']; ?>/5</strong>
                                        <?php if ($rentalRatings['received']['comment'] !== null && $rentalRatings['received']['comment'] !== ''): ?>
                                            <span><?php echo nl2br($escape($rentalRatings['received']['comment'])); ?></span>
                                        <?php endif; ?>
                                    </p>
                                <?php endif; ?>
                            </div>
                        <?php elseif (!empty($rentedPlace['check_out_date'])): ?>
                            <p class="rental-rating-notice">You can rate this home after checkout on <?php echo $escape(date('M j, Y', strtotime($rentedPlace['check_out_date']))); ?>.</p>
                        <?php endif; ?>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>
        <?php else: ?>
            <div class="empty-listings">
                <span><i class="fa-solid fa-key" aria-hidden="true"></i></span>
                <h3>No rented places yet</h3>
                <p>When a homeowner approves one of your rental requests, it will appear here.</p>
                <a class="dashboard-primary-button" href="index.php#homes">Explore homes</a>
            </div>
        <?php endif; ?>
    </section>

    <?php
    $savedHomesPanelId = 'renter-profile';
    $savedHomesPanelTabId = 'renter-tab-profile';
    include __DIR__ . '/saved-homes-panel.php';
    ?>
        </div>
    </div>
</main>

<?php include __DIR__ . '/footer.php'; ?>
