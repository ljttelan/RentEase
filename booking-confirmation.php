<?php
session_start();
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/rental-payments.php';
require_once __DIR__ . '/includes/demo-booking-fee-submissions.php';

if (!isset($_SESSION['user_id'])) {
    header('Location: user-login.php');
    exit();
}
if (!isRenterRole((string) ($_SESSION['user_role'] ?? ''))) {
    header('Location: index.php');
    exit();
}

$requestId = filter_var($_GET['request_id'] ?? null, FILTER_VALIDATE_INT);
if (!$requestId || $requestId < 1) {
    http_response_code(404);
    exit('Reservation not found.');
}

if (empty($_SESSION['booking_confirmation_csrf'])) {
    $_SESSION['booking_confirmation_csrf'] = bin2hex(random_bytes(32));
}
$bookingConfirmationCsrf = $_SESSION['booking_confirmation_csrf'];
$submissionError = $_SESSION['booking_confirmation_error'] ?? null;
unset($_SESSION['booking_confirmation_error']);

$pdo = getDBConnection();
enforceActiveAccount($pdo);
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($bookingConfirmationCsrf, (string) ($_POST['csrf_token'] ?? ''))) {
        http_response_code(400);
        exit('Your confirmation form expired. Refresh the page and try again.');
    }

    $postedRequestId = filter_var($_POST['request_id'] ?? null, FILTER_VALIDATE_INT);
    if (!$postedRequestId || (int) $postedRequestId !== (int) $requestId) {
        $_SESSION['booking_confirmation_error'] = 'This reservation could not be confirmed.';
    } else {
        $submissionResult = submitDemoBookingFeeReport(
            $pdo,
            (int) $_SESSION['user_id'],
            (int) $requestId,
            (string) ($_POST['booking_payment_method'] ?? '')
        );
        if ($submissionResult['success']) {
            header('Location: booking-confirmation.php?request_id=' . (int) $requestId);
            exit();
        }
        $_SESSION['booking_confirmation_error'] = $submissionResult['message'];
    }

    header('Location: booking-confirmation.php?request_id=' . (int) $requestId);
    exit();
}

$reservationStmt = $pdo->prepare(
    "SELECT rental_requests.id, rental_requests.status,
            rental_requests.check_in_date, rental_requests.check_out_date,
            listings.id AS listing_id, listings.title, listings.address, listings.city,
            listings.image_url, listings.price, listings.status AS listing_status,
            rental_booking_fee_submissions.status AS demo_report_status
     FROM rental_requests
     INNER JOIN listings ON listings.id = rental_requests.listing_id
     LEFT JOIN rental_booking_fee_submissions
       ON rental_booking_fee_submissions.rental_request_id = rental_requests.id
     WHERE rental_requests.id = :request_id
       AND rental_requests.user_id = :renter_id
       AND (
           (
               rental_requests.status = 'Awaiting Booking Fee'
               AND listings.status = 'Available'
           )
           OR (
               rental_requests.status = 'Booking Fee Under Review'
               AND rental_booking_fee_submissions.status IN ('PendingAdminReview', 'PendingOwnerReview')
               AND listings.status = 'Reserved'
           )
       )
     LIMIT 1"
);
$reservationStmt->execute([
    'request_id' => $requestId,
    'renter_id' => (int) $_SESSION['user_id'],
]);
$reservation = $reservationStmt->fetch();
if (!$reservation) {
    http_response_code(404);
    exit('Reservation not found.');
}
$demoReportSubmitted = in_array(
    $reservation['demo_report_status'],
    ['PendingAdminReview', 'PendingOwnerReview'],
    true
);

$escape = static function ($value): string {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
};
$bookingFee = getRentalDownPaymentAmount((float) $reservation['price']);
$pageTitle = 'Confirm and pay - RentEase';
$bodyClass = 'home-body booking-confirm-body';
include __DIR__ . '/includes/header.php';
?>

<main class="booking-confirm-page">
    <a class="listing-submit-back" href="listing.php?id=<?php echo (int) $reservation['listing_id']; ?>">
        <i class="fa-solid fa-arrow-left" aria-hidden="true"></i> Back to reservation
    </a>
    <?php if ($submissionError): ?>
        <div class="alert alert-danger listing-submit-alert" role="alert"><?php echo $escape($submissionError); ?></div>
    <?php endif; ?>
    <form
        class="booking-confirm-layout"
        method="POST"
        action="booking-confirmation.php?request_id=<?php echo (int) $requestId; ?>"
        data-booking-checkout="<?php echo $demoReportSubmitted ? 'submitted' : 'active'; ?>"
    >
        <section class="booking-confirm-card" aria-labelledby="bookingConfirmTitle">
            <header class="booking-confirm-heading">
                <p class="eyebrow">RESERVATION</p>
                <h1 id="bookingConfirmTitle">Confirm and pay</h1>
                <p>Review the reservation details and payment options.</p>
            </header>

            <?php if (!$demoReportSubmitted): ?>
                <ol class="booking-checkout-progress" aria-label="Checkout progress">
                    <li class="is-complete"><span aria-hidden="true">1</span> Reservation</li>
                    <li class="is-current" aria-current="step" data-checkout-progress-step="payment"><span aria-hidden="true">2</span> Add a payment method</li>
                    <li data-checkout-progress-step="review"><span aria-hidden="true">3</span> Review reservation</li>
                </ol>
            <?php endif; ?>

            <article class="booking-confirm-rental">
                <?php if (!empty($reservation['image_url'])): ?>
                    <img src="<?php echo $escape($reservation['image_url']); ?>" alt="">
                <?php else: ?>
                    <div class="booking-confirm-image-placeholder" aria-hidden="true">
                        <i class="fa-solid fa-house"></i>
                    </div>
                <?php endif; ?>
                <div>
                    <h2><?php echo $escape($reservation['title']); ?></h2>
                    <p><?php echo $escape($reservation['address'] . ', ' . $reservation['city']); ?></p>
                    <p>
                        <?php echo $escape(date('M j, Y', strtotime($reservation['check_in_date']))); ?>
                        – <?php echo $escape(date('M j, Y', strtotime($reservation['check_out_date']))); ?>
                    </p>
                </div>
            </article>

            <section class="booking-confirm-method-section" aria-labelledby="bookingConfirmMethods" data-checkout-panel="payment">
                <h2 id="bookingConfirmMethods" tabindex="-1">Payment methods</h2>
                <div class="booking-payment-methods" role="radiogroup" aria-labelledby="bookingConfirmMethods">
                    <label class="booking-payment-method" for="bookingPaymentCard">
                        <i class="fa-regular fa-credit-card" aria-hidden="true"></i>
                        <span>Credit or debit card<small>VISA · Mastercard</small></span>
                        <input class="booking-payment-radio" type="radio" id="bookingPaymentCard" name="booking_payment_method" value="card" data-payment-label="Credit or debit card" checked required <?php echo $demoReportSubmitted ? 'disabled' : ''; ?>>
                    </label>
                    <label class="booking-payment-method" for="bookingPaymentGooglePay">
                        <span class="booking-payment-brand booking-payment-brand-google" aria-hidden="true">G Pay</span>
                        <span>Google Pay</span>
                        <input class="booking-payment-radio" type="radio" id="bookingPaymentGooglePay" name="booking_payment_method" value="google_pay" data-payment-label="Google Pay" required <?php echo $demoReportSubmitted ? 'disabled' : ''; ?>>
                    </label>
                    <label class="booking-payment-method" for="bookingPaymentGcash">
                        <span class="booking-payment-brand booking-payment-brand-gcash" aria-hidden="true">G</span>
                        <span>GCash</span>
                        <input class="booking-payment-radio" type="radio" id="bookingPaymentGcash" name="booking_payment_method" value="gcash" data-payment-label="GCash" required <?php echo $demoReportSubmitted ? 'disabled' : ''; ?>>
                    </label>
                </div>
                <?php if (!$demoReportSubmitted): ?>
                    <button type="button" class="dashboard-primary-button booking-checkout-next" data-checkout-next hidden>
                        Review reservation
                    </button>
                <?php endif; ?>
            </section>

            <?php if (!$demoReportSubmitted): ?>
                <section class="booking-confirm-review-step" aria-labelledby="bookingReviewTitle" data-checkout-panel="review" hidden>
                    <h2 id="bookingReviewTitle" tabindex="-1">Review your reservation</h2>
                    <p>Check your reservation and selected payment method before confirming.</p>
                    <dl class="booking-confirm-review-list">
                        <div>
                            <dt>Home</dt>
                            <dd><?php echo $escape($reservation['title']); ?></dd>
                        </div>
                        <div>
                            <dt>Dates</dt>
                            <dd>
                                <?php echo $escape(date('M j, Y', strtotime($reservation['check_in_date']))); ?>
                                – <?php echo $escape(date('M j, Y', strtotime($reservation['check_out_date']))); ?>
                            </dd>
                        </div>
                        <div>
                            <dt>Payment method</dt>
                            <dd data-checkout-payment-label>Credit or debit card</dd>
                        </div>
                        <div>
                            <dt>Booking fee</dt>
                            <dd><?php echo number_format($bookingFee, 2); ?> PHP</dd>
                        </div>
                    </dl>
                    <button type="button" class="filter-button booking-checkout-back" data-checkout-back hidden>
                        Back to payment methods
                    </button>
                </section>
            <?php endif; ?>
        </section>

        <aside class="booking-confirm-summary" aria-labelledby="bookingConfirmSummary">
            <h2 id="bookingConfirmSummary">Price details</h2>
            <div class="booking-confirm-price-row">
                <span>Booking fee</span>
                <strong><?php echo number_format($bookingFee, 2); ?> PHP</strong>
            </div>
            <div class="booking-confirm-price-row booking-confirm-total">
                <strong>Total</strong>
                <strong><?php echo number_format($bookingFee, 2); ?> PHP</strong>
            </div>
            <?php if ($demoReportSubmitted): ?>
                <p class="booking-confirm-demo-note" role="status">
                    Demo only: this is marked paid for display purposes. No payment was collected.
                    <?php echo $reservation['demo_report_status'] === 'PendingAdminReview'
                        ? 'Your report is awaiting admin review.'
                        : 'Admin approved the report; it is awaiting homeowner review.'; ?>
                </p>
                <a class="dashboard-primary-button" href="dashboard.php#renter-requests">Back to rental requests</a>
            <?php else: ?>
                <p class="booking-confirm-demo-note">
                    <?php echo $reservation['demo_report_status'] === 'RejectedByAdmin'
                        ? 'The admin did not approve the previous demo report. You can submit a new one; no payment was collected.'
                        : 'Demo placeholder only. No payment will be collected, and no card details should be entered.'; ?>
                </p>
                <input type="hidden" name="csrf_token" value="<?php echo $escape($bookingConfirmationCsrf); ?>">
                <input type="hidden" name="request_id" value="<?php echo (int) $requestId; ?>">
                <button type="submit" class="dashboard-primary-button" data-checkout-submit>Mark as paid (Demo)</button>
            <?php endif; ?>
        </aside>
    </form>
</main>

<footer class="home-footer">
    <a class="home-brand" href="index.php"><span class="badge-icon">R</span><span>RentEase</span></a>
    <span>Find a place to call home.</span>
    <a href="admin-login.php">Admin portal</a>
</footer>

<?php include __DIR__ . '/includes/footer.php'; ?>
