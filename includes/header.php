<?php
$headerPage = basename((string) ($_SERVER['SCRIPT_NAME'] ?? ''));
$headerIsHomePage = $headerPage === 'index.php';
$headerIsSignedIn = isset($_SESSION['user_id']);
$headerRole = strtolower(trim((string) ($_SESSION['user_role'] ?? '')));
$headerIsAdmin = in_array($headerRole, ['admin', 'curator admin', 'senior curator admin'], true);
$headerIsAdminPage = $headerPage === 'admin-login.php'
    || ($headerPage === 'dashboard.php' && $headerIsAdmin);
$headerIsOwner = $headerRole === 'property owner';
$headerIsRenter = $headerRole === 'renter';
$headerSignupHref = $headerPage === 'listing.php' && isset($listing['id'])
    ? 'signup.php?next=rent&listing_id=' . (int) $listing['id']
    : 'signup.php';
$headerEscape = static function ($value): string {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
};
$headerRentalAlerts = [];
$headerPendingRentalCount = 0;
$headerHasPendingOwnerRating = false;
$headerRenterAlerts = [];
$headerRenterAlertCount = 0;
$headerHasPendingRenterRating = false;
if (($headerIsOwner || $headerIsRenter) && empty($_SESSION['rental_rating_notification_csrf'])) {
    $_SESSION['rental_rating_notification_csrf'] = bin2hex(random_bytes(32));
}
$headerRatingNotificationCsrf = (string) ($_SESSION['rental_rating_notification_csrf'] ?? '');
if ($headerIsOwner) {
    require_once __DIR__ . '/../config/database.php';
    $headerPdo = isset($pdo) && $pdo instanceof PDO ? $pdo : getDBConnection();
    $pendingRentalCountStatement = $headerPdo->prepare(
        "SELECT COUNT(*)
         FROM rental_requests
         INNER JOIN listings ON listings.id = rental_requests.listing_id
         WHERE listings.submitted_by = :owner_id
           AND rental_requests.status = 'Pending'"
    );
    $pendingRentalCountStatement->execute(['owner_id' => (int) $_SESSION['user_id']]);
    $headerPendingRentalCount = (int) $pendingRentalCountStatement->fetchColumn();
    $pendingBookingFeeCountStatement = $headerPdo->prepare(
        "SELECT COUNT(*)
         FROM rental_booking_fee_submissions
         INNER JOIN rental_requests ON rental_requests.id = rental_booking_fee_submissions.rental_request_id
         INNER JOIN listings ON listings.id = rental_requests.listing_id
         WHERE listings.submitted_by = :owner_id
           AND rental_booking_fee_submissions.status = 'PendingOwnerReview'"
    );
    $pendingBookingFeeCountStatement->execute(['owner_id' => (int) $_SESSION['user_id']]);
    $headerPendingRentalCount += (int) $pendingBookingFeeCountStatement->fetchColumn();
    $rentalAlertsStatement = $headerPdo->prepare(
        "SELECT rental_requests.created_at, listings.id AS listing_id, listings.title,
                users.full_name AS renter_name
         FROM rental_requests
         INNER JOIN listings ON listings.id = rental_requests.listing_id
         INNER JOIN users ON users.id = rental_requests.user_id
         WHERE listings.submitted_by = :owner_id
           AND rental_requests.status = 'Pending'
         ORDER BY rental_requests.created_at DESC, rental_requests.id DESC
         LIMIT 5"
    );
    $rentalAlertsStatement->execute(['owner_id' => (int) $_SESSION['user_id']]);
    $headerRentalAlerts = $rentalAlertsStatement->fetchAll();
    foreach ($headerRentalAlerts as &$rentalAlert) {
        $rentalAlert['alert_title'] = 'Rental request for ' . $rentalAlert['title'];
        $rentalAlert['alert_detail'] = $rentalAlert['renter_name'] . ' · ' . date('M j', strtotime($rentalAlert['created_at']));
        $rentalAlert['alert_icon'] = 'fa-house-circle-check';
        $rentalAlert['alert_timestamp'] = strtotime($rentalAlert['created_at']);
        $rentalAlert['alert_priority'] = 1;
    }
    unset($rentalAlert);
    $bookingFeeAlertsStatement = $headerPdo->prepare(
        "SELECT rental_booking_fee_submissions.submitted_at, listings.id AS listing_id,
                listings.title, users.full_name AS renter_name
         FROM rental_booking_fee_submissions
         INNER JOIN rental_requests ON rental_requests.id = rental_booking_fee_submissions.rental_request_id
         INNER JOIN listings ON listings.id = rental_requests.listing_id
         INNER JOIN users ON users.id = rental_requests.user_id
         WHERE listings.submitted_by = :owner_id
           AND rental_booking_fee_submissions.status = 'PendingOwnerReview'
         ORDER BY rental_booking_fee_submissions.submitted_at DESC,
                  rental_booking_fee_submissions.id DESC
         LIMIT 5"
    );
    $bookingFeeAlertsStatement->execute(['owner_id' => (int) $_SESSION['user_id']]);
    foreach ($bookingFeeAlertsStatement->fetchAll() as $bookingFeeAlert) {
        $headerRentalAlerts[] = [
            'alert_title' => 'Demo booking-fee report for ' . $bookingFeeAlert['title'],
            'alert_detail' => $bookingFeeAlert['renter_name'] . ' · ' . date('M j', strtotime($bookingFeeAlert['submitted_at'])),
            'alert_icon' => 'fa-receipt',
            'alert_timestamp' => strtotime($bookingFeeAlert['submitted_at']),
            'alert_priority' => 1,
        ];
    }
    $ownerRatingAlertsStmt = $headerPdo->prepare(
        "SELECT rental_requests.completed_at, rental_requests.check_out_date,
                listings.title, users.full_name AS renter_name
         FROM rental_requests
         INNER JOIN listings ON listings.id = rental_requests.listing_id
         INNER JOIN users ON users.id = rental_requests.user_id
         LEFT JOIN rental_ratings AS owner_rating
           ON owner_rating.rental_request_id = rental_requests.id
          AND owner_rating.reviewer_id = :rating_owner_id
         WHERE listings.submitted_by = :listing_owner_id
           AND (
               rental_requests.status = 'Completed'
               OR (
                   rental_requests.status = 'Approved'
                   AND rental_requests.check_out_date IS NOT NULL
                   AND rental_requests.check_out_date <= CURRENT_DATE
               )
           )
           AND owner_rating.id IS NULL
         ORDER BY COALESCE(rental_requests.completed_at, rental_requests.check_out_date) DESC,
                  rental_requests.id DESC
         LIMIT 5"
    );
    $ownerRatingAlertsStmt->execute([
        'rating_owner_id' => (int) $_SESSION['user_id'],
        'listing_owner_id' => (int) $_SESSION['user_id'],
    ]);
    $ownerRatingAlerts = $ownerRatingAlertsStmt->fetchAll();
    $ownerUnseenRatingCountStmt = $headerPdo->prepare(
        "SELECT COUNT(*)
         FROM rental_requests
         INNER JOIN listings ON listings.id = rental_requests.listing_id
         LEFT JOIN rental_ratings
           ON rental_ratings.rental_request_id = rental_requests.id
          AND rental_ratings.reviewer_id = :rating_owner_id
         LEFT JOIN rental_rating_notification_views
           ON rental_rating_notification_views.rental_request_id = rental_requests.id
          AND rental_rating_notification_views.user_id = :view_owner_id
         WHERE listings.submitted_by = :listing_owner_id
           AND rental_ratings.id IS NULL
           AND rental_rating_notification_views.rental_request_id IS NULL
           AND (
               rental_requests.status = 'Completed'
               OR (
                   rental_requests.status = 'Approved'
                   AND rental_requests.check_out_date IS NOT NULL
                   AND rental_requests.check_out_date <= CURRENT_DATE
               )
           )"
    );
    $ownerUnseenRatingCountStmt->execute([
        'rating_owner_id' => (int) $_SESSION['user_id'],
        'view_owner_id' => (int) $_SESSION['user_id'],
        'listing_owner_id' => (int) $_SESSION['user_id'],
    ]);
    $headerHasPendingOwnerRating = (int) $ownerUnseenRatingCountStmt->fetchColumn() > 0;
    foreach ($ownerRatingAlerts as $ownerRatingAlert) {
        $endedAt = $ownerRatingAlert['completed_at'] ?: $ownerRatingAlert['check_out_date'];
        $headerRentalAlerts[] = [
            'alert_title' => 'Rental ended — rate your renter',
            'alert_detail' => $ownerRatingAlert['title'] . ' · ' . $ownerRatingAlert['renter_name'],
            'alert_icon' => 'fa-star',
            'alert_timestamp' => strtotime((string) $endedAt),
            'alert_href' => 'dashboard.php#owner-listings',
            'alert_priority' => 3,
        ];
    }
    usort($headerRentalAlerts, static function (array $first, array $second): int {
        return ($second['alert_priority'] <=> $first['alert_priority'])
            ?: ($second['alert_timestamp'] <=> $first['alert_timestamp']);
    });
    $headerRentalAlerts = array_slice($headerRentalAlerts, 0, 5);
} elseif ($headerIsRenter) {
    require_once __DIR__ . '/../config/database.php';
    require_once __DIR__ . '/rental-payments.php';
    $headerPdo = isset($pdo) && $pdo instanceof PDO ? $pdo : getDBConnection();
    $renterRatingAlertsStmt = $headerPdo->prepare(
        "SELECT rental_requests.completed_at, rental_requests.check_out_date,
                listings.title
         FROM rental_requests
         INNER JOIN listings ON listings.id = rental_requests.listing_id
         LEFT JOIN rental_ratings AS renter_rating
           ON renter_rating.rental_request_id = rental_requests.id
          AND renter_rating.reviewer_id = :rating_renter_id
         WHERE rental_requests.user_id = :renter_id
           AND (
               rental_requests.status = 'Completed'
               OR (
                   rental_requests.status = 'Approved'
                   AND rental_requests.check_out_date IS NOT NULL
                   AND rental_requests.check_out_date <= CURRENT_DATE
               )
           )
           AND renter_rating.id IS NULL
         ORDER BY COALESCE(rental_requests.completed_at, rental_requests.check_out_date) DESC,
                  rental_requests.id DESC
         LIMIT 5"
    );
    $renterRatingAlertsStmt->execute([
        'rating_renter_id' => (int) $_SESSION['user_id'],
        'renter_id' => (int) $_SESSION['user_id'],
    ]);
    $renterRatingAlerts = $renterRatingAlertsStmt->fetchAll();
    $renterUnseenRatingCountStmt = $headerPdo->prepare(
        "SELECT COUNT(*)
         FROM rental_requests
         LEFT JOIN rental_ratings
           ON rental_ratings.rental_request_id = rental_requests.id
          AND rental_ratings.reviewer_id = :rating_renter_id
         LEFT JOIN rental_rating_notification_views
           ON rental_rating_notification_views.rental_request_id = rental_requests.id
          AND rental_rating_notification_views.user_id = :view_renter_id
         WHERE rental_requests.user_id = :renter_id
           AND rental_ratings.id IS NULL
           AND rental_rating_notification_views.rental_request_id IS NULL
           AND (
               rental_requests.status = 'Completed'
               OR (
                   rental_requests.status = 'Approved'
                   AND rental_requests.check_out_date IS NOT NULL
                   AND rental_requests.check_out_date <= CURRENT_DATE
               )
           )"
    );
    $renterUnseenRatingCountStmt->execute([
        'rating_renter_id' => (int) $_SESSION['user_id'],
        'view_renter_id' => (int) $_SESSION['user_id'],
        'renter_id' => (int) $_SESSION['user_id'],
    ]);
    $headerHasPendingRenterRating = (int) $renterUnseenRatingCountStmt->fetchColumn() > 0;
    foreach ($renterRatingAlerts as $renterRatingAlert) {
        $endedAt = $renterRatingAlert['completed_at'] ?: $renterRatingAlert['check_out_date'];
        $headerRenterAlerts[] = [
            'title' => 'Rental ended — rate your home',
            'detail' => $renterRatingAlert['title'],
            'timestamp' => strtotime((string) $endedAt),
            'priority' => 3,
            'href' => 'dashboard.php#renter-places',
            'icon' => 'fa-star',
        ];
    }
    $renterDecisionsStmt = $headerPdo->prepare(
        "SELECT rental_requests.status, rental_requests.updated_at,
                listings.id AS listing_id, listings.title
         FROM rental_requests
         INNER JOIN listings ON listings.id = rental_requests.listing_id
         WHERE rental_requests.user_id = :renter_id
           AND rental_requests.status IN (
               'Awaiting Booking Fee', 'Booking Fee Under Review', 'Approved', 'Rejected'
           )
           AND rental_requests.updated_at >= DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 30 DAY)
         ORDER BY rental_requests.updated_at DESC, rental_requests.id DESC"
    );
    $renterDecisionsStmt->execute(['renter_id' => (int) $_SESSION['user_id']]);
    foreach ($renterDecisionsStmt->fetchAll() as $decision) {
        $decisionTitle = [
            'Awaiting Booking Fee' => 'Booking fee requested',
            'Booking Fee Under Review' => 'Booking fee under review',
            'Approved' => 'Rental request approved',
            'Rejected' => 'Rental request rejected',
        ][$decision['status']];
        $headerRenterAlerts[] = [
            'title' => $decisionTitle,
            'detail' => $decision['title'] . ' · ' . date('M j', strtotime($decision['updated_at'])),
            'timestamp' => strtotime($decision['updated_at']),
            'priority' => 2,
            'href' => 'dashboard.php#renter-requests',
            'icon' => $decision['status'] === 'Approved' ? 'fa-circle-check' : 'fa-circle-xmark',
        ];
    }

    $demoBookingFeeStatusAlertsStmt = $headerPdo->prepare(
        "SELECT rental_booking_fee_submissions.status,
                rental_booking_fee_submissions.submitted_at,
                rental_booking_fee_submissions.reviewed_at, listings.title
         FROM rental_booking_fee_submissions
         INNER JOIN rental_requests ON rental_requests.id = rental_booking_fee_submissions.rental_request_id
         INNER JOIN listings ON listings.id = rental_requests.listing_id
         WHERE rental_requests.user_id = :renter_id
           AND rental_booking_fee_submissions.status IN (
               'PendingAdminReview', 'PendingOwnerReview', 'RejectedByAdmin'
           )
           AND COALESCE(
               rental_booking_fee_submissions.reviewed_at,
               rental_booking_fee_submissions.submitted_at
           ) >= DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 30 DAY)
         ORDER BY COALESCE(
             rental_booking_fee_submissions.reviewed_at,
             rental_booking_fee_submissions.submitted_at
         ) DESC"
    );
    $demoBookingFeeStatusAlertsStmt->execute(['renter_id' => (int) $_SESSION['user_id']]);
    foreach ($demoBookingFeeStatusAlertsStmt->fetchAll() as $demoBookingFeeStatusAlert) {
        $status = $demoBookingFeeStatusAlert['status'];
        $headerRenterAlerts[] = [
            'title' => [
                'PendingAdminReview' => 'Demo booking-fee report sent to admin',
                'PendingOwnerReview' => 'Admin approved demo report',
                'RejectedByAdmin' => 'Admin rejected demo report',
            ][$status],
            'detail' => $demoBookingFeeStatusAlert['title'],
            'timestamp' => strtotime(
                $demoBookingFeeStatusAlert['reviewed_at']
                    ?: $demoBookingFeeStatusAlert['submitted_at']
            ),
            'priority' => $status === 'RejectedByAdmin' ? 3 : 1,
            'href' => 'dashboard.php#renter-requests',
            'icon' => $status === 'RejectedByAdmin' ? 'fa-circle-xmark' : 'fa-receipt',
        ];
    }

    $demoBookingFeeAlertsStmt = $headerPdo->prepare(
        "SELECT rental_booking_fee_submissions.status,
                rental_booking_fee_submissions.reviewed_at, listings.title, listings.price
         FROM rental_booking_fee_submissions
         INNER JOIN rental_requests ON rental_requests.id = rental_booking_fee_submissions.rental_request_id
         INNER JOIN listings ON listings.id = rental_requests.listing_id
         WHERE rental_requests.user_id = :renter_id
           AND rental_booking_fee_submissions.status IN (
               'ApprovedWaitingForRent', 'RentBalanceRequested'
           )
           AND rental_booking_fee_submissions.reviewed_at >= DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 30 DAY)
         ORDER BY rental_booking_fee_submissions.reviewed_at DESC"
    );
    $demoBookingFeeAlertsStmt->execute(['renter_id' => (int) $_SESSION['user_id']]);
    foreach ($demoBookingFeeAlertsStmt->fetchAll() as $bookingFeeDecision) {
        $balanceRequested = $bookingFeeDecision['status'] === 'RentBalanceRequested';
        $headerRenterAlerts[] = [
            'title' => $balanceRequested ? 'Homeowner requested monthly rent' : 'Rental approved; waiting for rent',
            'detail' => $bookingFeeDecision['title'] . ' · '
                . ($balanceRequested
                    ? number_format((float) $bookingFeeDecision['price'], 2) . ' / month'
                    : 'waiting for monthly rent'),
            'timestamp' => strtotime($bookingFeeDecision['reviewed_at']),
            'priority' => $balanceRequested ? 3 : 1,
            'href' => 'dashboard.php#renter-places',
            'icon' => $balanceRequested ? 'fa-money-bill-wave' : 'fa-circle-check',
        ];
    }

    $renterReportAlertsStmt = $headerPdo->prepare(
        "SELECT rental_payment_reports.payment_type, rental_payment_reports.amount,
                rental_payment_reports.due_date, rental_payment_reports.status,
                rental_payment_reports.submitted_at, rental_payment_reports.reviewed_at,
                listings.title
         FROM rental_payment_reports
         INNER JOIN rental_requests ON rental_requests.id = rental_payment_reports.rental_request_id
         INNER JOIN listings ON listings.id = rental_requests.listing_id
         WHERE rental_requests.user_id = :renter_id
           AND (
               (rental_payment_reports.status = 'Pending'
                AND rental_payment_reports.submitted_at >= DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 14 DAY))
               OR (rental_payment_reports.status <> 'Pending'
                   AND rental_payment_reports.reviewed_at >= DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 14 DAY))
           )
         ORDER BY COALESCE(rental_payment_reports.reviewed_at, rental_payment_reports.submitted_at) DESC"
    );
    $renterReportAlertsStmt->execute(['renter_id' => (int) $_SESSION['user_id']]);
    foreach ($renterReportAlertsStmt->fetchAll() as $paymentReportAlert) {
        $paymentDescription = $paymentReportAlert['payment_type'] === 'BookingFee' ? 'Booking fee' : 'Monthly rent';
        $headerRenterAlerts[] = [
            'title' => $paymentDescription . ' report ' . strtolower($paymentReportAlert['status']),
            'detail' => $paymentReportAlert['title'] . ' · ' . number_format((float) $paymentReportAlert['amount'], 2),
            'timestamp' => strtotime($paymentReportAlert['reviewed_at'] ?: $paymentReportAlert['submitted_at']),
            'priority' => $paymentReportAlert['status'] === 'Rejected' ? 3 : 1,
            'href' => 'dashboard.php#renter-requests',
            'icon' => $paymentReportAlert['status'] === 'Verified' ? 'fa-circle-check' : 'fa-receipt',
        ];
    }

    $renterPaymentRowsStmt = $headerPdo->prepare(
        "SELECT rental_requests.id AS request_id, rental_requests.check_in_date,
                rental_requests.check_out_date, listings.id AS listing_id, listings.title,
                listings.price, rental_payments.due_date AS paid_due_date,
                rental_payments.amount AS paid_amount, rental_payments.paid_at
         FROM rental_requests
         INNER JOIN listings ON listings.id = rental_requests.listing_id
         LEFT JOIN rental_payments ON rental_payments.rental_request_id = rental_requests.id
         WHERE rental_requests.user_id = :renter_id
           AND rental_requests.status = 'Approved'
           AND listings.status = 'Rented'
         ORDER BY rental_requests.id DESC, rental_payments.due_date ASC"
    );
    $renterPaymentRowsStmt->execute(['renter_id' => (int) $_SESSION['user_id']]);
    $renterPaymentAgreements = [];
    foreach ($renterPaymentRowsStmt->fetchAll() as $paymentRow) {
        $requestId = (int) $paymentRow['request_id'];
        if (!isset($renterPaymentAgreements[$requestId])) {
            $renterPaymentAgreements[$requestId] = [
                'request_id' => $requestId,
                'listing_id' => (int) $paymentRow['listing_id'],
                'title' => $paymentRow['title'],
                'price' => (float) $paymentRow['price'],
                'check_in_date' => $paymentRow['check_in_date'],
                'check_out_date' => $paymentRow['check_out_date'],
                'paid_periods' => [],
            ];
        }
        if ($paymentRow['paid_due_date'] !== null) {
            $renterPaymentAgreements[$requestId]['paid_periods'][$paymentRow['paid_due_date']] = [
                'amount' => (float) $paymentRow['paid_amount'],
                'paid_at' => $paymentRow['paid_at'],
            ];
        }
    }

    $renterReportTotalsStmt = $headerPdo->prepare(
        "SELECT rental_request_id, due_date,
                COALESCE(SUM(CASE WHEN status = 'Verified' THEN amount ELSE 0 END), 0) AS verified_amount,
                COALESCE(SUM(CASE WHEN status = 'Pending' THEN amount ELSE 0 END), 0) AS pending_amount,
               MAX(CASE WHEN status = 'Verified' THEN reviewed_at END) AS latest_verified_at
         FROM rental_payment_reports
         WHERE payment_type = 'MonthlyRent'
         GROUP BY rental_request_id, due_date"
    );
    $renterReportTotalsStmt->execute();
    $renterReportTotals = [];
    foreach ($renterReportTotalsStmt->fetchAll() as $reportTotal) {
        $renterReportTotals[(int) $reportTotal['rental_request_id']][$reportTotal['due_date']] = [
            'verified' => (float) $reportTotal['verified_amount'],
            'pending' => (float) $reportTotal['pending_amount'],
            'verified_at' => $reportTotal['latest_verified_at'],
        ];
    }

    $today = new DateTimeImmutable('today');
    $todayDate = $today->format('Y-m-d');
    $upcomingDate = $today->modify('+7 days')->format('Y-m-d');
    $paidSince = (new DateTimeImmutable('-14 days'))->format('Y-m-d H:i:s');
    foreach ($renterPaymentAgreements as $agreement) {
        foreach (getMonthlyRentalDueDates(
            (string) $agreement['check_in_date'],
            (string) $agreement['check_out_date']
        ) as $dueDate) {
            $legacyPayment = $agreement['paid_periods'][$dueDate] ?? null;
            $reportTotal = $renterReportTotals[$agreement['request_id']][$dueDate] ?? [
                'verified' => 0.0,
                'pending' => 0.0,
                'verified_at' => null,
            ];
            $paidAt = $legacyPayment['paid_at'] ?? null;
            $paidAmount = (float) ($legacyPayment['amount'] ?? 0) + $reportTotal['verified'];
            if (
                $paidAmount >= (float) $agreement['price']
                && (
                ($paidAt && $paidAt >= $paidSince)
                || ($reportTotal['verified_at'] && $reportTotal['verified_at'] >= $paidSince)
                )
            ) {
                $headerRenterAlerts[] = [
                    'title' => 'Rent marked paid',
                    'detail' => $agreement['title'] . ' · payment verified',
                    'timestamp' => strtotime($reportTotal['verified_at'] ?: $paidAt),
                    'priority' => 1,
                    'href' => 'dashboard.php#renter-places',
                    'icon' => 'fa-circle-check',
                ];
            } elseif (
                $reportTotal['verified'] > 0
                && $reportTotal['verified_at']
                && $reportTotal['verified_at'] >= $paidSince
            ) {
                $headerRenterAlerts[] = [
                    'title' => 'Rent payment verified',
                    'detail' => $agreement['title'] . ' · ' . number_format($reportTotal['verified'], 2),
                    'timestamp' => strtotime($reportTotal['verified_at']),
                    'priority' => 1,
                    'href' => 'dashboard.php#renter-places',
                    'icon' => 'fa-circle-check',
                ];
            } elseif (
                $paidAmount < (float) $agreement['price']
                && $reportTotal['pending'] <= 0
                && getMonthlyPaymentDeadline($dueDate) < $todayDate
            ) {
                $headerRenterAlerts[] = [
                    'title' => 'Rent overdue',
                    'detail' => $agreement['title'] . ' · due ' . date('M j', strtotime($dueDate)),
                    'timestamp' => strtotime($dueDate),
                    'priority' => 3,
                    'href' => 'dashboard.php#renter-places',
                    'icon' => 'fa-clock',
                ];
            } elseif (
                $paidAmount < (float) $agreement['price']
                && $reportTotal['pending'] <= 0
                && $dueDate <= $upcomingDate
            ) {
                $headerRenterAlerts[] = [
                    'title' => 'Rent due soon',
                    'detail' => $agreement['title'] . ' · due ' . date('M j', strtotime($dueDate)),
                    'timestamp' => strtotime($dueDate),
                    'priority' => 2,
                    'href' => 'dashboard.php#renter-places',
                    'icon' => 'fa-calendar-days',
                ];
            }
        }
    }

    $rentRemindersStmt = $headerPdo->prepare(
        "SELECT rental_payment_reminders.due_date, rental_payment_reminders.created_at,
                listings.title
         FROM rental_payment_reminders
         INNER JOIN rental_requests ON rental_requests.id = rental_payment_reminders.rental_request_id
         INNER JOIN listings ON listings.id = rental_requests.listing_id
         WHERE rental_requests.user_id = :renter_id
           AND rental_requests.status = 'Approved'
           AND listings.status = 'Rented'
           AND rental_payment_reminders.created_at >= DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 30 DAY)
         ORDER BY rental_payment_reminders.created_at DESC
         LIMIT 10"
    );
    $rentRemindersStmt->execute(['renter_id' => (int) $_SESSION['user_id']]);
    foreach ($rentRemindersStmt->fetchAll() as $rentReminder) {
        $isUpcomingReminder = $rentReminder['due_date'] >= substr((string) $rentReminder['created_at'], 0, 10);
        $headerRenterAlerts[] = [
            'title' => $isUpcomingReminder ? 'Upcoming rent reminder' : 'Overdue rent reminder',
            'detail' => $rentReminder['title'] . ' · rent due '
                . date('M j', strtotime($rentReminder['due_date'])),
            'timestamp' => strtotime($rentReminder['created_at']),
            'priority' => $isUpcomingReminder ? 2 : 3,
            'href' => 'dashboard.php#renter-places',
            'icon' => $isUpcomingReminder ? 'fa-calendar-days' : 'fa-bell',
        ];
    }

    $evictionNoticesStmt = $headerPdo->prepare(
        "SELECT rental_eviction_notices.effective_date, rental_eviction_notices.created_at,
                listings.title
         FROM rental_eviction_notices
         INNER JOIN rental_requests ON rental_requests.id = rental_eviction_notices.rental_request_id
         INNER JOIN listings ON listings.id = rental_requests.listing_id
         WHERE rental_requests.user_id = :renter_id
           AND rental_requests.status = 'Approved'
         ORDER BY rental_eviction_notices.created_at DESC
         LIMIT 10"
    );
    $evictionNoticesStmt->execute(['renter_id' => (int) $_SESSION['user_id']]);
    foreach ($evictionNoticesStmt->fetchAll() as $evictionNotice) {
        $headerRenterAlerts[] = [
            'title' => 'Eviction notice received',
            'detail' => $evictionNotice['title'] . ' · move out by '
                . date('M j, Y', strtotime($evictionNotice['effective_date'])),
            'timestamp' => strtotime($evictionNotice['created_at']),
            'priority' => 3,
            'href' => 'dashboard.php#renter-places',
            'icon' => 'fa-triangle-exclamation',
        ];
    }

    usort($headerRenterAlerts, static function (array $first, array $second): int {
        return ($second['priority'] <=> $first['priority'])
            ?: ($second['timestamp'] <=> $first['timestamp']);
    });
    $headerRenterAlertCount = count($headerRenterAlerts);
    $headerRenterAlerts = array_slice($headerRenterAlerts, 0, 5);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo isset($pageTitle) ? htmlspecialchars($pageTitle) : 'Admin Command Center'; ?></title>
    <link rel="stylesheet" href="css/styles.css?v=<?php echo hash_file('sha256', __DIR__ . '/../css/styles.css'); ?>">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
</head>
<body class="<?php echo isset($bodyClass) ? htmlspecialchars($bodyClass, ENT_QUOTES, 'UTF-8') : ''; ?>">
<?php if (!$headerIsAdminPage): ?>
    <header class="site-header<?php echo $headerIsHomePage ? ' site-header--home' : ''; ?><?php echo $headerIsSignedIn ? ' site-header--signed-in' : ''; ?>">
        <div class="site-header-inner">
            <a class="site-header-brand" href="index.php" aria-label="RentEase home">
                <span class="badge-icon" aria-hidden="true">R</span>
                <span>RentEase</span>
            </a>
            <details class="site-header-menu" open>
                <summary aria-label="Toggle navigation"><i class="fa-solid fa-bars" aria-hidden="true"></i></summary>
                <div class="site-header-panel">
                    <nav class="site-header-nav" aria-label="Main navigation">
                        <?php if ($headerIsOwner): ?>
                            <a class="site-header-dashboard" href="dashboard.php"<?php echo $headerPage === 'dashboard.php' ? ' aria-current="page"' : ''; ?>>
                                <?php if ($headerPage !== 'dashboard.php'): ?>
                                    <i class="fa-solid fa-arrow-left" aria-hidden="true"></i>
                                <?php endif; ?>
                                Dashboard
                            </a>
                        <?php endif; ?>
                        <a href="index.php#homes"<?php echo in_array($headerPage, ['index.php', 'listing.php'], true) ? ' aria-current="page"' : ''; ?>>Explore homes</a>
                        <a href="index.php#how">How it works</a>
                        <?php if ($headerIsSignedIn && !$headerIsAdmin): ?>
                            <a href="chat.php"<?php echo $headerPage === 'chat.php' ? ' aria-current="page"' : ''; ?>>Messages</a>
                        <?php endif; ?>
                        <?php if ($headerIsRenter || $headerIsOwner): ?>
                            <?php $profileHref = $headerIsOwner ? 'dashboard.php#owner-about' : 'dashboard.php#renter-about'; ?>
                            <a href="<?php echo $profileHref; ?>"<?php echo $headerPage === 'dashboard.php' ? ' aria-current="page"' : ''; ?>>Profile</a>
                        <?php endif; ?>
                    </nav>
                    <div class="site-header-actions">
                        <?php if ($headerIsOwner): ?>
                            <details class="site-header-notifications" data-rating-notification data-account-id="<?php echo (int) $_SESSION['user_id']; ?>" data-csrf-token="<?php echo $headerEscape($headerRatingNotificationCsrf); ?>">
                                <summary aria-label="<?php echo $headerHasPendingOwnerRating
                                    ? 'Rental ended; ratings need your attention'
                                    : ($headerPendingRentalCount > 0
                                        ? $headerPendingRentalCount . ' pending rental request alerts'
                                        : 'Notifications'); ?>">
                                    <span class="site-header-notification-indicator">
                                        <i class="fa-regular fa-bell" aria-hidden="true"></i>
                                        <?php if ($headerHasPendingOwnerRating): ?>
                                            <span class="site-header-notification-dot" aria-hidden="true"></span>
                                        <?php endif; ?>
                                    </span>
                                    <span>Alerts</span>
                                    <?php if ($headerPendingRentalCount > 0): ?>
                                        <span class="site-header-notification-badge">
                                            <?php echo $headerPendingRentalCount > 99 ? '99+' : $headerPendingRentalCount; ?>
                                        </span>
                                    <?php endif; ?>
                                </summary>
                                <div class="site-header-notification-panel">
                                    <h2>Rental, booking-fee, and rating alerts</h2>
                                    <?php if ($headerRentalAlerts): ?>
                                        <div class="site-header-notification-list">
                                            <?php foreach ($headerRentalAlerts as $alert): ?>
                                                <a class="site-header-notification-item" href="<?php echo $headerEscape($alert['alert_href'] ?? 'dashboard.php#rental-requests'); ?>">
                                                    <span class="site-header-notification-icon" aria-hidden="true">
                                                        <i class="fa-solid <?php echo $headerEscape($alert['alert_icon']); ?>"></i>
                                                    </span>
                                                    <span class="site-header-notification-copy">
                                                        <strong><?php echo $headerEscape($alert['alert_title']); ?></strong>
                                                        <small><?php echo $headerEscape($alert['alert_detail']); ?></small>
                                                    </span>
                                                </a>
                                            <?php endforeach; ?>
                                        </div>
                                        <a class="site-header-notification-all" href="dashboard.php#rental-requests">
                                            Review <?php echo $headerPendingRentalCount; ?> item<?php echo $headerPendingRentalCount === 1 ? '' : 's'; ?>
                                        </a>
                                    <?php else: ?>
                                        <p class="site-header-notification-empty">You’re all caught up. New rental requests and demo booking-fee reports will appear here.</p>
                                    <?php endif; ?>
                                </div>
                            </details>
                        <?php elseif ($headerIsRenter): ?>
                            <details class="site-header-notifications" data-rating-notification data-account-id="<?php echo (int) $_SESSION['user_id']; ?>" data-csrf-token="<?php echo $headerEscape($headerRatingNotificationCsrf); ?>">
                                <summary aria-label="<?php echo $headerHasPendingRenterRating
                                    ? $headerRenterAlertCount . ' alerts, including a rental rating to submit'
                                    : ($headerRenterAlertCount > 0
                                        ? $headerRenterAlertCount . ' rental and payment alerts'
                                        : 'Notifications'); ?>">
                                    <span class="site-header-notification-indicator">
                                        <i class="fa-regular fa-bell" aria-hidden="true"></i>
                                        <?php if ($headerHasPendingRenterRating): ?>
                                            <span class="site-header-notification-dot" aria-hidden="true"></span>
                                        <?php endif; ?>
                                    </span>
                                    <span>Alerts</span>
                                    <?php if ($headerRenterAlertCount > 0): ?>
                                        <span class="site-header-notification-badge">
                                            <?php echo $headerRenterAlertCount > 99 ? '99+' : $headerRenterAlertCount; ?>
                                        </span>
                                    <?php endif; ?>
                                </summary>
                                <div class="site-header-notification-panel">
                                    <h2>Rental and payment updates</h2>
                                    <?php if ($headerRenterAlerts): ?>
                                        <div class="site-header-notification-list">
                                            <?php foreach ($headerRenterAlerts as $alert): ?>
                                                <a class="site-header-notification-item" href="<?php echo $headerEscape($alert['href']); ?>">
                                                    <span class="site-header-notification-icon" aria-hidden="true">
                                                        <i class="fa-solid <?php echo $headerEscape($alert['icon']); ?>"></i>
                                                    </span>
                                                    <span class="site-header-notification-copy">
                                                        <strong><?php echo $headerEscape($alert['title']); ?></strong>
                                                        <small><?php echo $headerEscape($alert['detail']); ?></small>
                                                    </span>
                                                </a>
                                            <?php endforeach; ?>
                                        </div>
                                        <a class="site-header-notification-all" href="dashboard.php#renter-requests">
                                            View rental requests and payments
                                        </a>
                                    <?php else: ?>
                                        <p class="site-header-notification-empty">You’re all caught up. Request decisions and rent updates will appear here.</p>
                                    <?php endif; ?>
                                </div>
                            </details>
                        <?php endif; ?>
                        <?php if ($headerIsOwner): ?>
                            <a class="site-header-host" href="dashboard.php#submit-listing">List your home</a>
                        <?php elseif (!$headerIsAdmin && (!$headerIsSignedIn || $headerIsRenter)): ?>
                            <a class="site-header-host" href="owner-signup.php">Become a host</a>
                        <?php endif; ?>
                        <?php if ($headerIsSignedIn): ?>
                            <span class="site-header-greeting">Hi, <?php echo $headerEscape($_SESSION['user_name'] ?? 'there'); ?></span>
                            <a class="site-header-button" href="auth.php?action=logout" onclick="return confirm('Are you sure you want to sign out?');">Sign out</a>
                        <?php else: ?>
                            <a class="site-header-signin" href="user-login.php">Sign in</a>
                            <a class="site-header-button" href="<?php echo $headerEscape($headerSignupHref); ?>">Sign up</a>
                        <?php endif; ?>
                    </div>
                </div>
            </details>
        </div>
    </header>
    <script>
        (function () {
            var menu = document.querySelector('.site-header-menu');
            if (!menu || !window.matchMedia) {
                return;
            }

            var mobile = window.matchMedia('(max-width: 900px)');
            var syncMenu = function () {
                if (mobile.matches) {
                    menu.removeAttribute('open');
                } else {
                    menu.setAttribute('open', '');
                }
            };

            syncMenu();
            if (mobile.addEventListener) {
                mobile.addEventListener('change', syncMenu);
            } else if (mobile.addListener) {
                mobile.addListener(syncMenu);
            }
        }());
    </script>
<?php endif; ?>
    