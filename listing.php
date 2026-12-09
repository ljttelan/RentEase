<?php
session_start();
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/rental-ratings.php';
require_once __DIR__ . '/includes/rental-payments.php';

$listingId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
if (!$listingId || $listingId < 1) {
    http_response_code(404);
    exit('Home not found.');
}

$pdo = getDBConnection();
enforceActiveAccount($pdo);
$listingStmt = $pdo->prepare(
    "SELECT listings.id, listings.title, listings.description, listings.address, listings.city,
            listings.property_type, listings.price, listings.bedrooms, listings.bathrooms,
            listings.floors,
            listings.image_url, listings.submitted_by, listings.status AS listing_status,
            users.full_name AS owner_name, users.status AS owner_status
     FROM listings
     LEFT JOIN users ON users.id = listings.submitted_by
     WHERE listings.id = :id
     LIMIT 1"
);
$listingStmt->execute(['id' => $listingId]);
$listing = $listingStmt->fetch();

if (!$listing) {
    http_response_code(404);
    exit('This home is not currently available.');
}
$listingRatingSummaryStmt = $pdo->prepare(
    "SELECT AVG(rating) AS average_rating, COUNT(*) AS rating_count
     FROM rental_ratings
     WHERE listing_id = :listing_id AND review_type = 'Home'"
);
$listingRatingSummaryStmt->execute(['listing_id' => $listingId]);
$listingRatingSummary = $listingRatingSummaryStmt->fetch();
$listingRatingsStmt = $pdo->prepare(
    "SELECT rental_ratings.reviewer_id, rental_ratings.rating, rental_ratings.comment, rental_ratings.created_at,
            users.full_name AS reviewer_name
     FROM rental_ratings
     INNER JOIN users ON users.id = rental_ratings.reviewer_id
     WHERE rental_ratings.listing_id = :listing_id
       AND rental_ratings.review_type = 'Home'
     ORDER BY rental_ratings.created_at DESC, rental_ratings.id DESC
     LIMIT 5"
);
$listingRatingsStmt->execute(['listing_id' => $listingId]);
$listingRatings = $listingRatingsStmt->fetchAll();
$listingStatusLabels = [
    'Available' => 'Available to rent',
    'Pending' => 'Awaiting review',
    'Rejected' => 'Rejected',
    'Reserved' => 'Reserved',
    'Rented' => 'Rented',
];
$listingStatusLabel = $listingStatusLabels[$listing['listing_status']] ?? 'Unavailable';

$isSignedIn = isset($_SESSION['user_id']);
$isAdmin = $isSignedIn && isAdminRole((string) ($_SESSION['user_role'] ?? ''));
$isRenter = $isSignedIn && isRenterRole((string) ($_SESSION['user_role'] ?? ''));
$isOwner = $isSignedIn
    && $listing['submitted_by'] !== null
    && (int) $listing['submitted_by'] === (int) $_SESSION['user_id'];
$canBookmarkListing = $isSignedIn
    && ($isRenter || isPropertyOwnerRole((string) ($_SESSION['user_role'] ?? '')))
    && !$isOwner;
$listingIsBookmarked = false;
if ($canBookmarkListing) {
    if (empty($_SESSION['listing_bookmark_csrf'])) {
        $_SESSION['listing_bookmark_csrf'] = bin2hex(random_bytes(32));
    }
    $bookmarkStmt = $pdo->prepare(
        'SELECT 1 FROM listing_bookmarks WHERE user_id = :user_id AND listing_id = :listing_id'
    );
    $bookmarkStmt->execute([
        'user_id' => (int) $_SESSION['user_id'],
        'listing_id' => (int) $listing['id'],
    ]);
    $listingIsBookmarked = (bool) $bookmarkStmt->fetchColumn();
}
$listingOwnerActive = $listing['submitted_by'] === null
    || $listing['owner_status'] === 'active';
if (
    !$isAdmin
    && !$isOwner
    && !$listingOwnerActive
    && $_SERVER['REQUEST_METHOD'] === 'POST'
) {
    http_response_code(403);
    exit('Rental requests are unavailable while this owner account is suspended.');
}
$ownerEditPending = false;
$ownerEditRequest = null;
$ownerEditRequestError = null;
$ownerEditRequestSuccess = null;
if ($isOwner) {
    if (empty($_SESSION['house_submission_csrf'])) {
        $_SESSION['house_submission_csrf'] = bin2hex(random_bytes(32));
    }

    $ownerEditRequestStmt = $pdo->prepare(
        'SELECT status, message FROM listing_edit_requests
         WHERE listing_id = :listing_id AND user_id = :user_id
         ORDER BY id DESC LIMIT 1'
    );
    $ownerEditRequestStmt->execute([
        'listing_id' => $listing['id'],
        'user_id' => (int) $_SESSION['user_id'],
    ]);
    $ownerEditRequest = $ownerEditRequestStmt->fetch() ?: null;
    $ownerEditRequestError = $_SESSION['listing_edit_request_error'] ?? null;
    $ownerEditRequestSuccess = $_SESSION['listing_edit_request_success'] ?? null;
    unset($_SESSION['listing_edit_request_error'], $_SESSION['listing_edit_request_success']);
}
if (
    $isOwner
    && in_array($listing['listing_status'], ['Available', 'Rejected'], true)
) {
    $ownerEditPendingStmt = $pdo->prepare(
        "SELECT id FROM listing_edit_submissions
         WHERE listing_id = :listing_id AND user_id = :user_id AND status = 'Pending'
         LIMIT 1"
    );
    $ownerEditPendingStmt->execute([
        'listing_id' => $listing['id'],
        'user_id' => (int) $_SESSION['user_id'],
    ]);
    $ownerEditPending = (bool) $ownerEditPendingStmt->fetch();
}

$rentalRequest = null;
if ($isRenter && !$isOwner) {
    $requestStmt = $pdo->prepare(
        'SELECT id, status, message, check_in_date, check_out_date
         FROM rental_requests WHERE listing_id = :listing_id AND user_id = :user_id'
    );
    $requestStmt->execute([
        'listing_id' => $listing['id'],
        'user_id' => (int) $_SESSION['user_id'],
    ]);
    $rentalRequest = $requestStmt->fetch() ?: null;
}

if (
    $listing['listing_status'] !== 'Available'
    && !$isAdmin
    && !$isOwner
    && !$listingIsBookmarked
    && (!$rentalRequest || !in_array($rentalRequest['status'], [
        'Awaiting Booking Fee',
        'Booking Fee Under Review',
        'Approved',
    ], true))
) {
    http_response_code(404);
    exit('This home is not currently available.');
}

$monthlyAnniversary = static function (DateTimeImmutable $date, int $months): DateTimeImmutable {
    $targetMonth = $date->modify('first day of this month')->modify('+' . $months . ' months');
    $day = min((int) $date->format('j'), (int) $targetMonth->format('t'));

    return $targetMonth->setDate(
        (int) $targetMonth->format('Y'),
        (int) $targetMonth->format('n'),
        $day
    );
};

if (!$isAdmin && !$isOwner) {
    if (empty($_SESSION['rental_request_csrf'])) {
        $_SESSION['rental_request_csrf'] = bin2hex(random_bytes(32));
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!$isSignedIn) {
            header('Location: user-login.php?next=rent&listing_id=' . (int) $listing['id']);
            exit();
        }
        if (!$isRenter) {
            http_response_code(403);
            exit('Only renter accounts can request to rent a home.');
        }

        $submittedToken = (string) ($_POST['csrf_token'] ?? '');
        if (!hash_equals((string) $_SESSION['rental_request_csrf'], $submittedToken)) {
            http_response_code(400);
            exit('Your rental request form expired. Refresh the page and try again.');
        }

        $action = (string) ($_POST['action'] ?? 'reserve_listing');
        if ($action !== 'reserve_listing') {
            http_response_code(400);
            exit('Choose a valid rental action.');
        }

        $checkInValue = trim((string) ($_POST['check_in_date'] ?? ''));
        $checkOutValue = trim((string) ($_POST['check_out_date'] ?? ''));
        $checkInDate = DateTimeImmutable::createFromFormat('!Y-m-d', $checkInValue);
        $checkInErrors = DateTimeImmutable::getLastErrors();
        $checkOutDate = DateTimeImmutable::createFromFormat('!Y-m-d', $checkOutValue);
        $checkOutErrors = DateTimeImmutable::getLastErrors();
        $minimumCheckInDate = getEarliestRentalCheckInDate();
        $monthlyCheckoutIsValid = false;
        if ($checkInDate !== false && $checkOutDate !== false) {
            $monthOffset = (
                ((int) $checkOutDate->format('Y') - (int) $checkInDate->format('Y')) * 12
            ) + ((int) $checkOutDate->format('n') - (int) $checkInDate->format('n'));
            if ($monthOffset > 0) {
                $monthlyCheckoutIsValid = $monthlyAnniversary($checkInDate, $monthOffset)->format('Y-m-d')
                    === $checkOutValue;
            }
        }
        $datesAreValid = $checkInDate !== false
            && $checkOutDate !== false
            && ($checkInErrors === false || ($checkInErrors['warning_count'] === 0 && $checkInErrors['error_count'] === 0))
            && ($checkOutErrors === false || ($checkOutErrors['warning_count'] === 0 && $checkOutErrors['error_count'] === 0))
            && $checkInDate->format('Y-m-d') === $checkInValue
            && $checkOutDate->format('Y-m-d') === $checkOutValue
            && $checkInDate->format('Y-m-d') >= $minimumCheckInDate->format('Y-m-d')
            && $checkOutDate > $checkInDate
            && $monthlyCheckoutIsValid;
        if (!$datesAreValid) {
            $_SESSION['rental_request_error'] = 'Choose a move-in date at least 4 days from today and a move-out at least one month later on the same monthly anniversary (or the last day of a shorter month).';
            $_SESSION['rental_request_check_in'] = $checkInValue;
            $_SESSION['rental_request_check_out'] = $checkOutValue;
            $_SESSION['rental_request_message'] = trim((string) ($_POST['message'] ?? ''));
            header('Location: listing.php?id=' . (int) $listing['id']);
            exit();
        }

        $message = trim((string) ($_POST['message'] ?? ''));
        if (mb_strlen($message) > 2000) {
            $_SESSION['rental_request_error'] = 'Your message must be 2,000 characters or fewer.';
            $_SESSION['rental_request_check_in'] = $checkInValue;
            $_SESSION['rental_request_check_out'] = $checkOutValue;
            $_SESSION['rental_request_message'] = $message;
            header('Location: listing.php?id=' . (int) $listing['id']);
            exit();
        }

        $password = (string) ($_POST['password'] ?? '');
        $accountStmt = $pdo->prepare(
            "SELECT password_hash FROM users
             WHERE id = :user_id AND status = 'active'
             LIMIT 1"
        );
        $accountStmt->execute(['user_id' => (int) $_SESSION['user_id']]);
        $account = $accountStmt->fetch();
        if (!$account || $password === '' || !password_verify($password, $account['password_hash'])) {
            $_SESSION['rental_request_error'] = 'Enter your account password to reserve this home.';
            $_SESSION['rental_request_check_in'] = $checkInValue;
            $_SESSION['rental_request_check_out'] = $checkOutValue;
            $_SESSION['rental_request_message'] = $message;
            header('Location: listing.php?id=' . (int) $listing['id']);
            exit();
        }

        $reservation = createRentalRequestAwaitingDemoPayment(
            $pdo,
            (int) $listing['id'],
            (int) $_SESSION['user_id'],
            $checkInValue,
            $checkOutValue,
            $message !== '' ? $message : null
        );
        if (!$reservation['success']) {
            $_SESSION['rental_request_error'] = $reservation['message'];
            header('Location: listing.php?id=' . (int) $listing['id']);
            exit();
        }

        header('Location: booking-confirmation.php?request_id=' . (int) $reservation['request_id']);
        exit();
    }
}

$error = $_SESSION['rental_request_error'] ?? null;
$success = $_SESSION['rental_request_success'] ?? null;
$requestMessage = $_SESSION['rental_request_message'] ?? '';
$requestCheckIn = (string) ($_SESSION['rental_request_check_in'] ?? ($rentalRequest['check_in_date'] ?? ''));
$requestCheckOut = (string) ($_SESSION['rental_request_check_out'] ?? ($rentalRequest['check_out_date'] ?? ''));
$today = new DateTimeImmutable('today', new DateTimeZone('Asia/Manila'));
$todayValue = $today->format('Y-m-d');
$minimumCheckInDate = getEarliestRentalCheckInDate();
$minimumCheckInValue = $minimumCheckInDate->format('Y-m-d');
$requestCheckInDate = DateTimeImmutable::createFromFormat('!Y-m-d', $requestCheckIn);
$requestCheckInIsValid = $requestCheckInDate !== false
    && $requestCheckInDate->format('Y-m-d') === $requestCheckIn
    && $requestCheckInDate->format('Y-m-d') >= $minimumCheckInDate->format('Y-m-d');
$minimumCheckOutValue = $requestCheckInIsValid
    ? $monthlyAnniversary($requestCheckInDate, 1)->format('Y-m-d')
    : $monthlyAnniversary($minimumCheckInDate, 1)->format('Y-m-d');
unset(
    $_SESSION['rental_request_error'],
    $_SESSION['rental_request_success'],
    $_SESSION['rental_request_message'],
    $_SESSION['rental_request_check_in'],
    $_SESSION['rental_request_check_out']
);

$escape = static function ($value): string {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
};
$pageTitle = $listing['title'] . ' - RentEase';
$bodyClass = 'home-body';
include __DIR__ . '/includes/header.php';
?>

<main class="listing-detail-page">
    <?php if ($isOwner): ?>
        <a class="listing-submit-back" href="dashboard.php#owner-listings">
            <i class="fa-solid fa-arrow-left" aria-hidden="true"></i> Back to your listings
        </a>
    <?php else: ?>
        <a class="listing-submit-back" href="index.php#homes">
            <i class="fa-solid fa-arrow-left" aria-hidden="true"></i> Back to homes
        </a>
    <?php endif; ?>

    <section class="listing-detail-card">
        <?php if (!empty($listing['image_url'])): ?>
            <img class="listing-detail-image" src="<?php echo $escape($listing['image_url']); ?>"
                 alt="<?php echo $escape($listing['title']); ?>" referrerpolicy="no-referrer">
        <?php else: ?>
            <div class="listing-detail-image listing-detail-placeholder">
                <i class="fa-solid fa-house" aria-hidden="true"></i>
            </div>
        <?php endif; ?>

        <div class="listing-detail-content">
            <div class="listing-detail-main">
                <div class="home-property-heading">
                    <span class="home-property-type"><?php echo $escape($listing['property_type']); ?></span>
                    <span class="status-badge status-<?php echo strtolower($escape($listing['listing_status'])); ?>">
                        <?php echo $escape($listingStatusLabel); ?>
                    </span>
                    <?php if ($canBookmarkListing): ?>
                        <button
                            class="listing-bookmark-button listing-bookmark-button--detail<?php echo $listingIsBookmarked ? ' is-bookmarked' : ''; ?>"
                            type="button"
                            data-listing-bookmark
                            data-listing-id="<?php echo (int) $listing['id']; ?>"
                            data-listing-title="<?php echo $escape($listing['title']); ?>"
                            data-bookmarked="<?php echo $listingIsBookmarked ? 'true' : 'false'; ?>"
                            data-csrf-token="<?php echo $escape($_SESSION['listing_bookmark_csrf']); ?>"
                            aria-pressed="<?php echo $listingIsBookmarked ? 'true' : 'false'; ?>"
                            aria-label="<?php echo $listingIsBookmarked ? 'Remove bookmark for ' : 'Save '; ?><?php echo $escape($listing['title']); ?>"
                        >
                            <i class="<?php echo $listingIsBookmarked ? 'fa-solid' : 'fa-regular'; ?> fa-bookmark" aria-hidden="true"></i>
                            <span class="visually-hidden" data-bookmark-label><?php echo $listingIsBookmarked ? 'Remove bookmark' : 'Save home'; ?></span>
                        </button>
                        <span class="listing-bookmark-feedback" data-bookmark-feedback role="status" hidden></span>
                    <?php endif; ?>
                </div>
                <h1><?php echo $escape($listing['title']); ?></h1>
                <p class="listing-detail-location">
                    <i class="fa-solid fa-location-dot" aria-hidden="true"></i>
                    <?php echo $escape($listing['address'] . ', ' . $listing['city']); ?>
                </p>

                <div class="listing-detail-facts">
                    <span><i class="fa-solid fa-bed" aria-hidden="true"></i> <?php echo (int) $listing['bedrooms']; ?> bedrooms</span>
                    <span><i class="fa-solid fa-bath" aria-hidden="true"></i> <?php echo $escape($listing['bathrooms']); ?> bathrooms</span>
                    <span><i class="fa-solid fa-stairs" aria-hidden="true"></i> <?php echo (int) $listing['floors']; ?> floors</span>
                    <span><i class="fa-solid fa-house" aria-hidden="true"></i> <?php echo $escape($listing['property_type']); ?></span>
                </div>

                <div class="listing-detail-description">
                    <h2>About this home</h2>
                    <p><?php echo nl2br($escape($listing['description'])); ?></p>
                </div>
                <section class="listing-ratings" aria-labelledby="listing-ratings-title">
                    <div class="listing-ratings-heading">
                        <h2 id="listing-ratings-title">Renter ratings</h2>
                        <?php if ((int) $listingRatingSummary['rating_count'] > 0): ?>
                            <span>
                                <?php echo rentalRatingStars((float) $listingRatingSummary['average_rating']); ?>
                                <strong><?php echo number_format((float) $listingRatingSummary['average_rating'], 1); ?></strong>
                                <small><?php echo (int) $listingRatingSummary['rating_count']; ?> rating<?php echo (int) $listingRatingSummary['rating_count'] === 1 ? '' : 's'; ?></small>
                            </span>
                        <?php else: ?>
                            <p>No renter ratings yet.</p>
                        <?php endif; ?>
                    </div>
                    <?php foreach ($listingRatings as $listingRating): ?>
                        <article class="listing-rating-review">
                            <div>
                                <strong><?php echo $escape($listingRating['reviewer_name']); ?></strong>
                                <?php echo rentalRatingStars((float) $listingRating['rating']); ?>
                                <time datetime="<?php echo $escape($listingRating['created_at']); ?>">
                                    <?php echo $escape(date('M j, Y', strtotime($listingRating['created_at']))); ?>
                                </time>
                            </div>
                            <?php if (trim((string) $listingRating['comment']) !== ''): ?>
                                <p><?php echo nl2br($escape($listingRating['comment'])); ?></p>
                            <?php else: ?>
                                <p class="listing-rating-no-comment">No written review was provided.</p>
                            <?php endif; ?>
                            <?php if (
                                !$isAdmin
                                && (!$isSignedIn || (int) $listingRating['reviewer_id'] !== (int) $_SESSION['user_id'])
                            ): ?>
                                <?php
                                $reviewContactParameters = [
                                    'listing_id' => (int) $listing['id'],
                                    'user_id' => (int) $listingRating['reviewer_id'],
                                ];
                                $reviewContactHref = $isSignedIn
                                    ? 'chat.php?' . http_build_query($reviewContactParameters)
                                    : 'user-login.php?' . http_build_query(array_merge(
                                        ['next' => 'chat'],
                                        $reviewContactParameters
                                    ));
                                ?>
                                <a class="listing-review-contact-link" href="<?php echo $escape($reviewContactHref); ?>">
                                    <i class="fa-regular fa-comments" aria-hidden="true"></i>
                                    <?php echo $isSignedIn ? 'Message reviewer' : 'Sign in to message reviewer'; ?>
                                </a>
                            <?php endif; ?>
                        </article>
                    <?php endforeach; ?>
                </section>
                <?php if ($isOwner && $ownerEditPending): ?>
                    <p class="listing-edit-pending-note">Your listing changes are awaiting admin approval.</p>
                <?php endif; ?>
            </div>

            <aside class="rental-request-panel">
                <span class="eyebrow"><?php echo $isOwner ? 'YOUR LISTING' : 'RENT THIS HOME'; ?></span>
                <p class="rental-price"><?php echo number_format((float) $listing['price'], 2); ?><small>Monthly rent</small></p>
                <?php if ($isOwner): ?>
                    <p class="rental-note">This is your listing. Renters can request to rent it while its status is available.</p>
                <?php else: ?>
                    <p class="rental-note">
                        Rentals are monthly. Move-out must be on the same day in a later month (or the last day of a shorter month).
                        <?php echo $listing['submitted_by'] !== null ? 'Your request will be sent to the homeowner.' : 'Your request will be sent to the admin team.'; ?>
                    </p>
                <?php endif; ?>

                <?php if ($error): ?>
                    <div class="alert alert-danger" role="alert">                    <?php echo $escape($error); ?></div>
                <?php endif; ?>
                <?php if ($success): ?>
                    <div class="alert alert-success" role="status"><?php echo $escape($success); ?></div>
                <?php endif; ?>

                <?php if ($isAdmin): ?>
                    <p class="rental-existing-state">Admin accounts cannot request to rent homes.</p>
                <?php elseif ($isOwner): ?>
                    <p class="rental-existing-state">This is your own listing.</p>
                <?php elseif ($isSignedIn && !$isRenter): ?>
                    <p class="rental-existing-state">Property owner accounts cannot request to rent homes. Sign in with a renter account to continue.</p>
                <?php elseif (
                    $rentalRequest
                    && !in_array($rentalRequest['status'], ['Rejected', 'Cancelled'], true)
                ): ?>
                    <p class="rental-existing-state">
                        Your request status:
                        <span class="status-badge status-<?php echo strtolower($escape($rentalRequest['status'])); ?>">
                            <?php echo $escape($rentalRequest['status']); ?>
                        </span>
                    </p>
                    <?php if (!empty($rentalRequest['check_in_date']) && !empty($rentalRequest['check_out_date'])): ?>
                        <p class="rental-existing-dates">
                            Requested dates:
                            <strong><?php echo $escape(date('M j, Y', strtotime($rentalRequest['check_in_date']))); ?></strong>
                            to
                            <strong><?php echo $escape(date('M j, Y', strtotime($rentalRequest['check_out_date']))); ?></strong>
                        </p>
                    <?php endif; ?>
                    <?php if ($rentalRequest['status'] === 'Awaiting Booking Fee'): ?>
                        <?php $bookingFee = getRentalDownPaymentAmount((float) $listing['price']); ?>
                        <div class="owner-rental-payment">
                            <h4>Booking fee payment</h4>
                            <p>The booking fee is <strong><?php echo number_format($bookingFee, 2); ?> PHP</strong>. After admin acceptance, a full refund can be recorded by an admin.</p>
                            <a class="dashboard-primary-button" href="booking-confirmation.php?request_id=<?php echo (int) $rentalRequest['id']; ?>">Continue to payment</a>
                        </div>
                    <?php endif; ?>
                <?php elseif ($listing['submitted_by'] !== null && $listing['owner_status'] !== 'active'): ?>
                    <p class="rental-existing-state">This listing is temporarily unavailable while the owner account is under review.</p>
                <?php elseif ($listing['listing_status'] !== 'Available'): ?>
                    <p class="rental-existing-state">This home is <?php echo $escape(strtolower($listingStatusLabel)); ?> and is not accepting rental requests right now.</p>
                <?php elseif (!$isSignedIn): ?>
                    <p class="rental-signin-note">
                        You’ll need to <a href="user-login.php?next=rent&amp;listing_id=<?php echo (int) $listing['id']; ?>">sign in</a>
                        or <a href="signup.php?next=rent&amp;listing_id=<?php echo (int) $listing['id']; ?>">create an account</a>
                        before requesting this home.
                    </p>
                <?php else: ?>
                    <form method="POST" action="listing.php?id=<?php echo (int) $listing['id']; ?>" class="rental-request-form">
                        <input type="hidden" name="csrf_token" value="<?php echo $escape($_SESSION['rental_request_csrf']); ?>">
                        <input type="hidden" name="action" value="reserve_listing">
                        <div class="rental-date-fields" data-rental-date-fields>
                            <div class="rental-date-native-fields" data-calendar-fallback>
                                <label class="rental-native-date-field" for="rentalCheckIn">
                                    Move-in date (at least 4 days ahead)
                                    <input
                                        type="date"
                                        id="rentalCheckIn"
                                        name="check_in_date"
                                        min="<?php echo $escape($minimumCheckInValue); ?>"
                                        value="<?php echo $escape($requestCheckInIsValid ? $requestCheckIn : ''); ?>"
                                        required
                                    >
                                </label>
                                <label class="rental-native-date-field" for="rentalCheckOut">
                                    Move-out date (monthly anniversary)
                                    <input
                                        type="date"
                                        id="rentalCheckOut"
                                        name="check_out_date"
                                        min="<?php echo $escape($minimumCheckOutValue); ?>"
                                        value="<?php echo $escape($requestCheckOut); ?>"
                                        required
                                    >
                                </label>
                            </div>
                            <div class="rental-calendar" data-rental-calendar data-today="<?php echo $escape($todayValue); ?>" data-minimum-check-in="<?php echo $escape($minimumCheckInValue); ?>" hidden>
                                <div class="rental-calendar-dates">
                                    <button class="rental-calendar-date" type="button" data-select-date="check-in" aria-pressed="false">
                                        <span>Move-in</span>
                                        <strong data-date-display="check-in">Choose date</strong>
                                    </button>
                                    <button class="rental-calendar-date" type="button" data-select-date="check-out" aria-pressed="false">
                                        <span>Move-out (monthly)</span>
                                        <strong data-date-display="check-out">Choose date</strong>
                                    </button>
                                </div>
                                <div class="rental-calendar-panel">
                                    <div class="rental-calendar-heading">
                                        <button class="rental-calendar-nav" type="button" data-calendar-previous aria-label="Previous month">
                                            <i class="fa-solid fa-chevron-left" aria-hidden="true"></i>
                                        </button>
                                        <h3 id="rentalCalendarMonth" data-calendar-month aria-live="polite"></h3>
                                        <button class="rental-calendar-nav" type="button" data-calendar-next aria-label="Next month">
                                            <i class="fa-solid fa-chevron-right" aria-hidden="true"></i>
                                        </button>
                                    </div>
                                    <div class="rental-calendar-weekdays" aria-hidden="true">
                                        <span>Mo</span><span>Tu</span><span>We</span><span>Th</span><span>Fr</span><span>Sa</span><span>Su</span>
                                    </div>
                                    <div class="rental-calendar-grid" data-calendar-grid role="group" aria-labelledby="rentalCalendarMonth"></div>
                                    <p class="rental-calendar-status" data-calendar-status role="status" aria-live="polite">Choose a move-in date at least 4 days from today. Move-out dates follow monthly terms.</p>
                                    <div class="rental-calendar-legend" aria-hidden="true">
                                        <span><i class="rental-calendar-legend-selected"></i>Selected stay</span>
                                        <span><i class="rental-calendar-legend-past"></i>Move-in must be at least 4 days ahead</span>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <label for="rentalMessage">
                            Message to <?php echo $listing['submitted_by'] !== null ? 'the homeowner' : 'the admin'; ?>
                            <span class="optional-label">Optional</span>
                        </label>
                        <textarea id="rentalMessage" name="message" maxlength="2000" rows="3" placeholder="Introduce yourself or share any details about your request"><?php echo $escape($requestMessage); ?></textarea>
                        <label for="rentalPassword">Confirm your account password</label>
                        <input
                            type="password"
                            id="rentalPassword"
                            name="password"
                            autocomplete="current-password"
                            required
                        >
                        <p class="rental-password-hint">Re-enter your password to verify it’s you before reserving this home.</p>
                        <p class="rental-password-hint">This demo reserves the home and shows a payment-method placeholder. No payment will be collected.</p>
                        <button type="submit" class="dashboard-primary-button form-submit">
                            <i class="fa-solid fa-lock" aria-hidden="true"></i>
                            Reserve this home
                        </button>
                    </form>
                <?php endif; ?>
            </aside>

            <section class="lister-contact-panel">
                <span class="eyebrow">QUESTIONS ABOUT THIS HOME?</span>
                <?php if ($listing['submitted_by'] === null): ?>
                    <p>The lister is not available for direct messages on this property.</p>
                <?php elseif ($isOwner): ?>
                    <p>See conversations with people interested in your home.</p>
                    <a class="lister-contact-button" href="chat.php">
                        Open your messages <i class="fa-solid fa-arrow-right" aria-hidden="true"></i>
                    </a>
                <?php elseif ($isAdmin): ?>
                    <p>Admin accounts cannot send or receive lister messages.</p>
                <?php elseif ($listing['owner_status'] !== 'active'): ?>
                    <p>This lister is temporarily unavailable while the account is under review.</p>
                <?php elseif ($isSignedIn): ?>
                    <p>Ask <?php echo $escape($listing['owner_name'] ?? 'the lister'); ?> a question about the property.</p>
                    <a class="lister-contact-button" href="chat.php?listing_id=<?php echo (int) $listing['id']; ?>">
                        <i class="fa-regular fa-comments" aria-hidden="true"></i> Message the lister
                    </a>
                <?php else: ?>
                    <p>Sign in to ask <?php echo $escape($listing['owner_name'] ?? 'the lister'); ?> about this home.</p>
                    <a class="lister-contact-button" href="user-login.php?next=chat&amp;listing_id=<?php echo (int) $listing['id']; ?>">
                        <i class="fa-regular fa-comments" aria-hidden="true"></i> Sign in to message
                    </a>
                    <p class="rental-signin-note">
                        New to RentEase?
                        <a href="signup.php?next=chat&amp;listing_id=<?php echo (int) $listing['id']; ?>">Create an account</a>
                    </p>
                <?php endif; ?>
                <?php if ($isSignedIn && !$isAdmin && !$isOwner && $listing['submitted_by'] !== null): ?>
                    <a class="user-report-link" href="report-user.php?user_id=<?php echo (int) $listing['submitted_by']; ?>&amp;listing_id=<?php echo (int) $listing['id']; ?>">
                        <i class="fa-regular fa-flag" aria-hidden="true"></i> Report this account
                    </a>
                <?php endif; ?>
            </section>
            <?php if ($isOwner): ?>
                <div class="owner-edit-request-panel">
                    <?php if ($ownerEditRequestError): ?>
                        <div class="alert alert-danger" role="alert"><?php echo $escape($ownerEditRequestError); ?></div>
                    <?php endif; ?>
                    <?php if ($ownerEditRequestSuccess): ?>
                        <div class="alert alert-success" role="status"><?php echo $escape($ownerEditRequestSuccess); ?></div>
                    <?php endif; ?>
                    <?php if ($ownerEditRequest && $ownerEditRequest['status'] === 'Pending'): ?>
                        <p class="listing-edit-pending-note">Your edit request is awaiting admin review.</p>
                        <p class="my-edit-request-message"><?php echo nl2br($escape($ownerEditRequest['message'])); ?></p>
                    <?php else: ?>
                        <?php if ($ownerEditRequest && $ownerEditRequest['status'] === 'Reviewed'): ?>
                            <span class="status-badge status-reviewed">Previous edit request reviewed</span>
                        <?php endif; ?>
                        <?php if (!$ownerEditPending && in_array($listing['listing_status'], ['Available', 'Rejected'], true)): ?>
                            <a class="listing-owner-edit-button" href="edit-house.php?id=<?php echo (int) $listing['id']; ?>">
                                <i class="fa-regular fa-pen-to-square" aria-hidden="true"></i> Edit listing
                            </a>
                        <?php endif; ?>
                        <form method="POST" action="dashboard.php#owner-listings" class="edit-request-form">
                            <input type="hidden" name="csrf_token" value="<?php echo $escape($_SESSION['house_submission_csrf']); ?>">
                            <input type="hidden" name="action" value="request_edit">
                            <input type="hidden" name="listing_id" value="<?php echo (int) $listing['id']; ?>">
                            <label>
                                Request an edit
                                <textarea name="request_message" rows="2" minlength="10" maxlength="2000" placeholder="Describe the requested changes (10 to 2,000 characters)" required></textarea>
                            </label>
                            <button type="submit" class="filter-button">Send edit request</button>
                        </form>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </div>
    </section>
</main>

<footer class="home-footer">
    <a class="home-brand" href="index.php"><span class="badge-icon">R</span><span>RentEase</span></a>
    <span>Find a place to call home.</span>
    <a href="admin-login.php">Admin portal</a>
</footer>

<?php include __DIR__ . '/includes/footer.php'; ?>
