<?php

function isAdminRole(string $role): bool
{
    return in_array(strtolower(trim($role)), [
        'admin',
        'curator admin',
        'senior curator admin',
    ], true);
}

function isRenterRole(string $role): bool
{
    return strtolower(trim($role)) === 'renter';
}

function isPropertyOwnerRole(string $role): bool
{
    return strtolower(trim($role)) === 'property owner';
}

function enforceActiveAccount(PDO $pdo): void
{
    if (!isset($_SESSION['user_id'])) {
        return;
    }

    $accountStmt = $pdo->prepare('SELECT status FROM users WHERE id = :user_id LIMIT 1');
    $accountStmt->execute(['user_id' => (int) $_SESSION['user_id']]);
    $account = $accountStmt->fetch();
    if ($account && $account['status'] === 'active') {
        return;
    }

    $loginPage = isAdminRole((string) ($_SESSION['user_role'] ?? ''))
        ? 'admin-login.php'
        : 'user-login.php';
    session_unset();
    session_destroy();
    header('Location: ' . $loginPage . '?account_suspended=1');
    exit();
}
