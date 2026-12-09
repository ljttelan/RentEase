<?php
session_start();
require_once __DIR__ . '/includes/auth.php';

if (isset($_SESSION['user_id'])) {
    if (isAdminRole((string) ($_SESSION['user_role'] ?? ''))) {
        header('Location: dashboard.php');
    } else {
        header('Location: index.php');
    }
    exit();
}

$error = $_SESSION['error'] ?? null;
unset($_SESSION['error']);

$pageTitle = 'RentEase - Admin Sign In';
include __DIR__ . '/includes/header.php';
?>

<main class="portal-card">
    <header class="brand-header">
        <a class="logo-tag" href="index.php">
            <span class="badge-icon">R</span> RentEase
        </a>
        <div class="sub-header">Property Management</div>
        <h1 class="main-title">Admin Sign In</h1>
    </header>

    <?php if ($error): ?>
        <div class="alert alert-danger" role="alert">
            <i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i>
            <?php echo htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?>
        </div>
    <?php endif; ?>

    <form id="loginForm" action="auth.php?action=login" method="POST">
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
            Sign in to dashboard <i class="fa-solid fa-arrow-right" aria-hidden="true"></i>
        </button>
    </form>
    <p class="login-switch">Looking for a home? <a href="index.php">Browse listings</a></p>
</main>

<?php include __DIR__ . '/includes/footer.php'; ?>
