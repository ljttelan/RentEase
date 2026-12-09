<?php
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}
require_once __DIR__ . '/auth.php';

if (isset($_SESSION['user_id'])) {
    if (isAdminRole((string) ($_SESSION['user_role'] ?? ''))) {
        header('Location: dashboard.php');
    } elseif (isPropertyOwnerRole((string) ($_SESSION['user_role'] ?? ''))) {
        header('Location: dashboard.php');
    } else {
        header('Location: index.php');
    }
    exit();
}

if (empty($_SESSION['signup_csrf_token'])) {
    $_SESSION['signup_csrf_token'] = bin2hex(random_bytes(32));
}

$error = $_SESSION['signup_error'] ?? null;
$formValues = $_SESSION['signup_form'] ?? [];
unset($_SESSION['signup_error'], $_SESSION['signup_form']);

$requestedNext = (string) ($_GET['next'] ?? '');
$listingId = filter_var($_GET['listing_id'] ?? null, FILTER_VALIDATE_INT);
$peerId = filter_var($_GET['user_id'] ?? null, FILTER_VALIDATE_INT);
$returnToReviewChat = $requestedNext === 'chat' && $listingId && $listingId > 0 && $peerId && $peerId > 0;
$next = $signupRole === 'Renter'
    ? ($requestedNext === 'rent' && $listingId && $listingId > 0
        ? 'rent'
        : ($requestedNext === 'chat' && $listingId && $listingId > 0
            ? 'chat'
            : ($requestedNext === 'become-host' ? 'become-host' : '')))
    : ($requestedNext === 'list-house' ? 'list-house' : '');
$nextQuery = $next === 'list-house'
    ? '?next=list-house'
    : ($next === 'rent'
        ? '?next=rent&listing_id=' . $listingId
        : ($next === 'chat'
            ? '?next=chat&listing_id=' . $listingId . ($returnToReviewChat ? '&user_id=' . $peerId : '')
            : ($next === 'become-host' ? '?next=become-host' : '')));
$switchSignupPage = $signupRole === 'Renter' ? 'owner-signup.php' : 'signup.php';
$switchSignupLabel = $signupRole === 'Renter' ? 'Become a host' : 'Create a renter account';
$switchSignupQuestion = $signupRole === 'Renter' ? 'Want to list a home?' : 'Looking to rent?';

$escape = static function ($value): string {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
};

$pageTitle = 'RentEase - Create a ' . $signupRole . ' Account';
$bodyClass = 'auth-body';
include __DIR__ . '/header.php';
?>

<main class="portal-card">
    <header class="brand-header">
        <a class="logo-tag" href="index.php">
            <span class="badge-icon">R</span> RentEase
        </a>
        <div class="sub-header"><?php echo $next === 'become-host' ? 'Create your account first' : ($signupRole === 'Renter' ? 'Find your place' : 'Share your property'); ?></div>
        <h1 class="main-title"><?php echo 'Create a ' . $escape($signupRole) . ' account'; ?></h1>
        <p class="login-description"><?php echo $next === 'become-host'
            ? 'Create a renter account first. After you sign in, you can submit your identity and ownership documents to apply to become a host.'
            : ($signupRole === 'Renter'
                ? 'Explore homes, contact listers, and send rental requests.'
                : 'List your home and manage requests from interested renters.'); ?></p>
    </header>

    <?php if ($error): ?>
        <div class="alert alert-danger" role="alert">
            <i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i>
            <?php echo $escape($error); ?>
        </div>
    <?php endif; ?>

    <form action="auth.php?action=<?php echo $escape($signupAction); ?>" method="POST" data-signup-form>
        <input type="hidden" name="csrf_token" value="<?php echo $escape($_SESSION['signup_csrf_token']); ?>">
        <?php if ($next !== ''): ?>
            <input type="hidden" name="next" value="<?php echo $escape($next); ?>">
            <?php if (in_array($next, ['rent', 'chat'], true)): ?>
                <input type="hidden" name="listing_id" value="<?php echo (int) $listingId; ?>">
                <?php if ($next === 'chat' && $returnToReviewChat): ?>
                    <input type="hidden" name="user_id" value="<?php echo (int) $peerId; ?>">
                <?php endif; ?>
            <?php endif; ?>
        <?php endif; ?>

        <div class="form-group">
            <div class="label-row"><label for="fullName">Full Name</label></div>
            <div class="input-wrapper">
                <i class="fa-regular fa-user input-icon" aria-hidden="true"></i>
                <input type="text" id="fullName" name="full_name" class="form-control"
                       placeholder="Your name" maxlength="100" autocomplete="name"
                       value="<?php echo $escape($formValues['full_name'] ?? ''); ?>" required autofocus>
            </div>
        </div>

        <div class="form-group">
            <div class="label-row"><label for="emailAddress">Email Address</label></div>
            <div class="input-wrapper">
                <i class="fa-solid fa-at input-icon" aria-hidden="true"></i>
                <input type="email" id="emailAddress" name="email" class="form-control"
                       placeholder="Email Address" maxlength="255" autocomplete="email"
                       value="<?php echo $escape($formValues['email'] ?? ''); ?>" required>
            </div>
        </div>

        <div class="form-group">
            <div class="label-row"><label for="accessKey">Password</label></div>
            <div class="input-wrapper">
                <i class="fa-solid fa-lock input-icon" aria-hidden="true"></i>
                <input type="password" id="accessKey" name="password" class="form-control"
                       placeholder="At least 12 characters" minlength="12" maxlength="72"
                       autocomplete="new-password" required>
                <button type="button" class="toggle-password" id="togglePassword"
                        aria-label="Toggle password visibility">
                    <i class="fa-regular fa-eye" aria-hidden="true"></i>
                </button>
            </div>
        </div>

        <div class="form-group">
            <div class="label-row"><label for="passwordConfirmation">Confirm Password</label></div>
            <div class="input-wrapper">
                <i class="fa-solid fa-lock input-icon" aria-hidden="true"></i>
                <input type="password" id="passwordConfirmation" name="password_confirmation"
                       class="form-control" placeholder="Re-enter your password"
                       minlength="12" maxlength="72" autocomplete="new-password" required>
            </div>
        </div>

        <p class="signup-password-hint">Use 12–72 characters (maximum 72 bytes). Your password is stored securely.</p>
        <button type="submit" class="btn-submit" data-signup-submit>
            Create account
            <i class="fa-solid fa-arrow-right" aria-hidden="true"></i>
        </button>

        <dialog class="signup-terms-dialog" data-signup-terms-dialog aria-labelledby="signupTermsTitle">
            <header class="signup-terms-header">
                <p class="signup-terms-eyebrow">Before you join</p>
                <h2 id="signupTermsTitle" tabindex="-1">RentEase Terms &amp; Conditions</h2>
                <p>Review the key terms for your account, <strong data-signup-terms-name></strong>.</p>
            </header>
            <div class="signup-terms-copy">
                <section>
                    <h3>Your account</h3>
                    <p>Provide accurate information, keep your sign-in details secure, and use RentEase lawfully and respectfully. You are responsible for activity under your account.</p>
                </section>
                <section>
                    <h3>Listings and rental arrangements</h3>
                    <p>Listings and rental arrangements are provided by users. Check the home details, dates, fees, and rental terms before making a commitment. RentEase does not own or operate listed homes.</p>
                </section>
                <section>
                    <h3>Payments and refunds</h3>
                    <p>Real payments are reviewed by RentEase admins; RentEase does not hold funds in escrow or issue refunds through a payment gateway. Refund requests cannot be made during the first 24 hours after payment acceptance. From 24 hours through 7 days, you may request a refund for a problem, subject to admin review. After 7 days, payments are non-refundable under the standard policy. Admins may make an exception at any time. Approved refunds are sent outside RentEase and recorded by an admin. Demo booking-fee submissions do not collect money and cannot be refunded.</p>
                </section>
            </div>
            <label class="signup-terms-consent" for="signupTermsAccepted">
                <input type="checkbox" id="signupTermsAccepted" name="terms_accepted" value="1" required disabled>
                <span>I have read and agree to the RentEase Terms &amp; Conditions.</span>
            </label>
            <div class="signup-terms-actions">
                <button type="button" class="signup-terms-cancel" data-signup-terms-cancel>Not now</button>
                <button type="submit" class="btn-submit" data-signup-terms-confirm>Agree and create account</button>
            </div>
        </dialog>
    </form>

    <?php if ($next !== 'become-host'): ?>
        <p class="login-switch"><?php echo $escape($switchSignupQuestion); ?> <a href="<?php echo $escape($switchSignupPage . $nextQuery); ?>"><?php echo $escape($switchSignupLabel); ?></a></p>
    <?php endif; ?>
    <p class="login-switch">Already have an account? <a href="user-login.php<?php echo $escape($nextQuery); ?>">User sign in</a></p>
</main>

<?php include __DIR__ . '/footer.php'; ?>
