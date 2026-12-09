<?php
session_start();
require_once __DIR__ . '/includes/auth.php';

if (isset($_SESSION['user_id'])) {
    if (isAdminRole((string) ($_SESSION['user_role'] ?? ''))) {
        header('Location: dashboard.php');
    } elseif (($_GET['next'] ?? '') === 'become-host' && isRenterRole((string) ($_SESSION['user_role'] ?? ''))) {
        header('Location: owner-signup.php');
    } elseif (isPropertyOwnerRole((string) ($_SESSION['user_role'] ?? ''))) {
        header('Location: dashboard.php');
    } else {
        header('Location: index.php');
    }
    exit();
}

$error = $_SESSION['error'] ?? (!empty($_GET['account_suspended'])
    ? 'Your account is suspended. Contact RentEase support.'
    : null);
$success = $_SESSION['success'] ?? null;
unset($_SESSION['error'], $_SESSION['success']);
$next = (string) ($_GET['next'] ?? '');
$listingId = filter_var($_GET['listing_id'] ?? null, FILTER_VALIDATE_INT);
$peerId = filter_var($_GET['user_id'] ?? null, FILTER_VALIDATE_INT);
$returnToListing = $next === 'rent' && $listingId && $listingId > 0;
$returnToChat = $next === 'chat' && $listingId && $listingId > 0;
$returnToReviewChat = $returnToChat && $peerId && $peerId > 0;
$returnToBecomeHost = $next === 'become-host';
$next = $next === 'list-house'
    ? 'list-house'
    : ($returnToListing ? 'rent' : ($returnToChat ? 'chat' : ($returnToBecomeHost ? 'become-host' : '')));
$nextQuery = $next === 'list-house'
    ? '?next=list-house'
    : ($next === 'rent'
        ? '?next=rent&listing_id=' . $listingId
        : ($next === 'chat'
            ? '?next=chat&listing_id=' . $listingId . ($returnToReviewChat ? '&user_id=' . $peerId : '')
            : ($next === 'become-host' ? '?next=become-host' : '')));

$pageTitle = 'Rent Ease - User Sign In';
$bodyClass = 'auth-body';
include __DIR__ . '/includes/header.php';
?>

<main class="portal-card">
    <header class="brand-header">
        <a class="logo-tag" href="index.php">
            <span class="badge-icon">R</span> Rent Ease
        </a>
        <div class="sub-header">Find your place</div>
        <h1 class="main-title">User Sign In</h1>
        <p class="login-description">Sign in to RentEase with your registered account.</p>
    </header>

    <?php if ($error): ?>
        <div class="alert alert-danger" role="alert">
            <i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i>
            <?php echo htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?>
        </div>
    <?php endif; ?>
    <?php if ($success): ?>
        <div class="alert alert-success" role="status">
            <i class="fa-solid fa-circle-check" aria-hidden="true"></i>
            <?php echo htmlspecialchars($success, ENT_QUOTES, 'UTF-8'); ?>
        </div>
    <?php endif; ?>

    <form id="loginForm" action="auth.php?action=user_login" method="POST">
        <?php if ($next !== ''): ?>
            <input type="hidden" name="next" value="<?php echo htmlspecialchars($next, ENT_QUOTES, 'UTF-8'); ?>">
            <?php if (in_array($next, ['rent', 'chat'], true)): ?>
                <input type="hidden" name="listing_id" value="<?php echo (int) $listingId; ?>">
                <?php if ($next === 'chat' && $returnToReviewChat): ?>
                    <input type="hidden" name="user_id" value="<?php echo (int) $peerId; ?>">
                <?php endif; ?>
            <?php endif; ?>
        <?php endif; ?>
        <div class="form-group">
            <div class="label-row"><label for="emailAddress">Email Address</label></div>
            <div class="input-wrapper">
                <i class="fa-solid fa-at input-icon" aria-hidden="true"></i>
                <input type="email" id="emailAddress" name="email" class="form-control"
                       placeholder="Email Address" autocomplete="username" required autofocus>
            </div>
        </div>
        <div class="form-group">
            <div class="label-row"><label for="accessKey">Password</label></div>
            <div class="input-wrapper">
                <i class="fa-solid fa-lock input-icon" aria-hidden="true"></i>
                <input type="password" id="accessKey" name="password" class="form-control"
                       placeholder="Password" autocomplete="current-password" required>
                <button type="button" class="toggle-password" id="togglePassword"
                        aria-label="Toggle password visibility">
                    <i class="fa-regular fa-eye" aria-hidden="true"></i>
                </button>
            </div>
        </div>
        <button type="submit" class="btn-submit">
            Sign in to your account <i class="fa-solid fa-arrow-right" aria-hidden="true"></i>
        </button>
    </form>
    <p class="login-switch">Looking to rent? <a href="signup.php<?php echo htmlspecialchars($nextQuery, ENT_QUOTES, 'UTF-8'); ?>">Create a renter account</a></p>
    <p class="login-switch">Are you an administrator? <a href="admin-login.php">Admin sign in</a></p>
</main>

<?php include __DIR__ . '/includes/footer.php'; ?>
