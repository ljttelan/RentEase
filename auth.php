<?php
// auth.php
session_start();
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/auth.php';

$action = $_GET['action'] ?? '';

if ($action === 'signup_owner') {
    header('Location: signup.php?next=become-host');
    exit();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($action, ['signup', 'signup_renter'], true)) {
    $signupRole = 'Renter';
    $signupPage = 'signup.php';
    $fullName = trim((string) ($_POST['full_name'] ?? ''));
    $email = trim((string) ($_POST['email'] ?? ''));
    $password = (string) ($_POST['password'] ?? '');
    $passwordConfirmation = (string) ($_POST['password_confirmation'] ?? '');
    $termsAccepted = (string) ($_POST['terms_accepted'] ?? '') === '1';
    $submittedToken = (string) ($_POST['csrf_token'] ?? '');
    $next = (string) ($_POST['next'] ?? '');
    $listingId = filter_var($_POST['listing_id'] ?? null, FILTER_VALIDATE_INT);
    $peerId = filter_var($_POST['user_id'] ?? null, FILTER_VALIDATE_INT);
    $returnToListing = $next === 'rent' && $listingId && $listingId > 0;
    $returnToChat = $next === 'chat' && $listingId && $listingId > 0;
    $returnToReviewChat = $returnToChat && $peerId && $peerId > 0;
    $returnToBecomeHost = $next === 'become-host';
    $nextQuery = $returnToListing
        ? '?next=rent&listing_id=' . $listingId
        : ($returnToChat
            ? '?next=chat&listing_id=' . $listingId . ($returnToReviewChat ? '&user_id=' . $peerId : '')
            : ($returnToBecomeHost ? '?next=become-host' : ''));

    if (
        empty($_SESSION['signup_csrf_token'])
        || !hash_equals((string) $_SESSION['signup_csrf_token'], $submittedToken)
    ) {
        $_SESSION['signup_error'] = 'Your sign-up session expired. Please try again.';
        $_SESSION['signup_form'] = ['full_name' => $fullName, 'email' => $email];
        header('Location: ' . $signupPage . $nextQuery);
        exit();
    }

    $errors = [];
    if ($fullName === '' || mb_strlen($fullName) > 100) {
        $errors[] = 'Enter your name (up to 100 characters).';
    }
    if (!$termsAccepted) {
        $errors[] = 'Accept the Terms & Conditions to create your account.';
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 255) {
        $errors[] = 'Enter a valid email address.';
    }
    if (mb_strlen($password) < 12 || mb_strlen($password) > 72 || strlen($password) > 72) {
        $errors[] = 'Your password must be 12 to 72 characters and no more than 72 bytes.';
    }
    if (!hash_equals($password, $passwordConfirmation)) {
        $errors[] = 'The passwords do not match.';
    }

    if ($errors) {
        $_SESSION['signup_error'] = implode(' ', $errors);
        $_SESSION['signup_form'] = ['full_name' => $fullName, 'email' => $email];
        header('Location: ' . $signupPage . $nextQuery);
        exit();
    }

    $pdo = getDBConnection();
    $stmt = $pdo->prepare(
        'INSERT INTO users (email, password_hash, full_name, role, status)
         VALUES (:email, :password_hash, :full_name, :role, :status)'
    );

    try {
        $pdo->beginTransaction();
        $stmt->execute([
            'email' => $email,
            'password_hash' => password_hash($password, PASSWORD_DEFAULT),
            'full_name' => $fullName,
            'role' => $signupRole,
            'status' => 'active',
        ]);
        $newUserId = (int) $pdo->lastInsertId();
        $ipAddress = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
        $updateStmt = $pdo->prepare('UPDATE users SET last_login = NOW() WHERE id = :id');
        $updateStmt->execute(['id' => $newUserId]);
        $logStmt = $pdo->prepare(
            'INSERT INTO audit_logs (user_id, email, action, ip_address, status)
             VALUES (:user_id, :email, "LOGIN", :ip, "SUCCESS")'
        );
        $logStmt->execute([
            'user_id' => $newUserId,
            'email' => $email,
            'ip' => $ipAddress,
        ]);
        $pdo->commit();
    } catch (PDOException $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if (
            $exception->getCode() === '23000'
            && isset($exception->errorInfo[1])
            && (int) $exception->errorInfo[1] === 1062
        ) {
            $_SESSION['signup_error'] = 'An account with that email address already exists.';
            $_SESSION['signup_form'] = ['full_name' => $fullName, 'email' => $email];
            header('Location: ' . $signupPage . $nextQuery);
            exit();
        }

        throw $exception;
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }

    session_regenerate_id(true);
    unset($_SESSION['signup_csrf_token'], $_SESSION['signup_form']);
    $_SESSION['user_id'] = $newUserId;
    $_SESSION['user_email'] = $email;
    $_SESSION['user_name'] = $fullName;
    $_SESSION['user_role'] = $signupRole;

    if ($returnToListing) {
        $destination = 'listing.php?id=' . $listingId;
    } elseif ($returnToChat) {
        $destination = 'chat.php?listing_id=' . $listingId
            . ($returnToReviewChat ? '&user_id=' . $peerId : '');
    } elseif ($returnToBecomeHost) {
        $destination = 'owner-signup.php';
    } else {
        $destination = 'index.php';
    }
    header('Location: ' . $destination);
    exit();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($action, ['login', 'user_login'], true)) {
    $isUserLogin = $action === 'user_login';
    $next = (string) ($_POST['next'] ?? '');
    $nextListingId = filter_var($_POST['listing_id'] ?? null, FILTER_VALIDATE_INT);
    $nextPeerId = filter_var($_POST['user_id'] ?? null, FILTER_VALIDATE_INT);
    $returnToListing = $next === 'rent' && $nextListingId && $nextListingId > 0;
    $returnToChat = $next === 'chat' && $nextListingId && $nextListingId > 0;
    $returnToReviewChat = $returnToChat && $nextPeerId && $nextPeerId > 0;
    $returnToBecomeHost = $next === 'become-host';
    $loginPage = $isUserLogin
        ? 'user-login.php' . (
            $next === 'list-house'
                ? '?next=list-house'
                : ($returnToListing
                    ? '?next=rent&listing_id=' . $nextListingId
                    : ($returnToChat
                        ? '?next=chat&listing_id=' . $nextListingId . ($returnToReviewChat ? '&user_id=' . $nextPeerId : '')
                        : ($returnToBecomeHost ? '?next=become-host' : '')))
        )
        : 'admin-login.php';
    $email = trim($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';

    if (empty($email) || empty($password)) {
        $_SESSION['error'] = 'Please enter both email address and access key.';
        header('Location: ' . $loginPage);
        exit();
    }

    $pdo = getDBConnection();

    // Query user by email
    $stmt = $pdo->prepare('SELECT * FROM users WHERE email = :email LIMIT 1');
    $stmt->execute(['email' => $email]);
    $user = $stmt->fetch();

    $ipAddress = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';

    $roleMatchesLogin = $user && (
        $isUserLogin
            ? (
                isRenterRole((string) ($user['role'] ?? ''))
                || isPropertyOwnerRole((string) ($user['role'] ?? ''))
            )
            : isAdminRole((string) ($user['role'] ?? ''))
    );

    if ($user && password_verify($password, $user['password_hash']) && $roleMatchesLogin) {
        if ($user['status'] !== 'active') {
            $_SESSION['error'] = 'Your account has been suspended. Contact support.';
            header('Location: ' . $loginPage);
            exit();
        }

        if ($next === 'list-house' && !isPropertyOwnerRole((string) ($user['role'] ?? ''))) {
            $_SESSION['error'] = 'Only property owner accounts can list a home.';
            header('Location: user-login.php');
            exit();
        }

        // Regenerate Session ID to prevent session fixation
        session_regenerate_id(true);

        $_SESSION['user_id'] = $user['id'];
        $_SESSION['user_email'] = $user['email'];
        $_SESSION['user_name'] = $user['full_name'];
        $_SESSION['user_role'] = $user['role'];

        // Update Last Login Timestamp
        $updateStmt = $pdo->prepare('UPDATE users SET last_login = NOW() WHERE id = :id');
        $updateStmt->execute(['id' => $user['id']]);

        // Audit Log
        $logStmt = $pdo->prepare('INSERT INTO audit_logs (user_id, email, action, ip_address, status) VALUES (:user_id, :email, "LOGIN", :ip, "SUCCESS")');
        $logStmt->execute([
            'user_id' => $user['id'],
            'email' => $user['email'],
            'ip' => $ipAddress
        ]);

        if (!$isUserLogin) {
            $destination = 'dashboard.php';
        } elseif ($next === 'list-house') {
            $destination = 'dashboard.php';
        } elseif ($returnToListing) {
            $destination = 'listing.php?id=' . $nextListingId;
        } elseif ($returnToChat) {
            $destination = 'chat.php?listing_id=' . $nextListingId
                . ($returnToReviewChat ? '&user_id=' . $nextPeerId : '');
        } elseif ($returnToBecomeHost) {
            $destination = isPropertyOwnerRole((string) ($user['role'] ?? ''))
                ? 'dashboard.php'
                : 'owner-signup.php';
        } else {
            $destination = isPropertyOwnerRole((string) ($user['role'] ?? ''))
                ? 'dashboard.php'
                : 'index.php';
        }
        header('Location: ' . $destination);
        exit();
    } else {
        // Audit Log Failure
        $logStmt = $pdo->prepare('INSERT INTO audit_logs (user_id, email, action, ip_address, status) VALUES (NULL, :email, "FAILED_LOGIN", :ip, "FAILED")');
        $logStmt->execute([
            'email' => $email,
            'ip' => $ipAddress
        ]);

        $_SESSION['error'] = 'Invalid email address or access key.';
        header('Location: ' . $loginPage);
        exit();
    }
}

if ($action === 'logout') {
    session_unset();
    session_destroy();
    header('Location: index.php?logged_out=1');
    exit();
}
