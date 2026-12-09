<?php
session_start();
require_once __DIR__ . '/includes/auth.php';

if (!isset($_SESSION['user_id'])) {
    header('Location: user-login.php');
    exit();
}

$userRole = (string) ($_SESSION['user_role'] ?? '');
if (isRenterRole($userRole)) {
    header('Location: dashboard.php#renter-profile');
} elseif (isPropertyOwnerRole($userRole)) {
    header('Location: dashboard.php#owner-profile');
} else {
    header('Location: index.php');
}
exit();
