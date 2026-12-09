<?php
session_start();
header('Content-Type: application/json; charset=utf-8');

$respond = static function (int $status, array $payload): void {
    http_response_code($status);
    echo json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE);
    exit();
};

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    $respond(405, ['success' => false, 'message' => 'Use POST to update a saved home.']);
}

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/auth.php';

$role = (string) ($_SESSION['user_role'] ?? '');
if (!isset($_SESSION['user_id'])) {
    $respond(401, ['success' => false, 'message' => 'Sign in as a renter or homeowner to save homes.']);
}

$submittedToken = (string) ($_POST['csrf_token'] ?? '');
if (
    empty($_SESSION['listing_bookmark_csrf'])
    || !hash_equals((string) $_SESSION['listing_bookmark_csrf'], $submittedToken)
) {
    $respond(403, ['success' => false, 'message' => 'Your session expired. Reload the page and try again.']);
}

$listingId = filter_var($_POST['listing_id'] ?? null, FILTER_VALIDATE_INT);
$action = (string) ($_POST['bookmark_action'] ?? '');
if (!$listingId || $listingId < 1 || !in_array($action, ['save', 'remove'], true)) {
    $respond(400, ['success' => false, 'message' => 'Choose a valid home to save or remove.']);
}

$pdo = getDBConnection();
$accountStmt = $pdo->prepare('SELECT role, status FROM users WHERE id = :user_id LIMIT 1');
$accountStmt->execute(['user_id' => (int) $_SESSION['user_id']]);
$account = $accountStmt->fetch();
if (!$account || $account['status'] !== 'active') {
    $respond(403, ['success' => false, 'message' => 'Your account is not active and cannot save homes.']);
}
$role = (string) $account['role'];
$isRenter = isRenterRole($role);
$isPropertyOwner = isPropertyOwnerRole($role);
if (!$isRenter && !$isPropertyOwner) {
    $respond(403, ['success' => false, 'message' => 'Only renters and homeowners can save homes.']);
}

$listingStmt = $pdo->prepare(
    'SELECT submitted_by, status FROM listings WHERE id = :listing_id LIMIT 1'
);
$listingStmt->execute(['listing_id' => $listingId]);
$listing = $listingStmt->fetch();
if (!$listing) {
    $respond(404, ['success' => false, 'message' => 'That home could not be found.']);
}

$userId = (int) $_SESSION['user_id'];
if ($action === 'save') {
    if (!in_array($listing['status'], ['Available', 'Rented'], true)) {
        $respond(409, ['success' => false, 'message' => 'Only listed homes can be saved.']);
    }
    if ($isPropertyOwner && $listing['submitted_by'] !== null && (int) $listing['submitted_by'] === $userId) {
        $respond(403, ['success' => false, 'message' => 'You cannot bookmark your own listing.']);
    }

    $bookmarkStmt = $pdo->prepare(
        'INSERT IGNORE INTO listing_bookmarks (user_id, listing_id)
         VALUES (:user_id, :listing_id)'
    );
    $bookmarkStmt->execute(['user_id' => $userId, 'listing_id' => $listingId]);
    $respond(200, ['success' => true, 'bookmarked' => true, 'message' => 'Home saved.']);
}

$removeStmt = $pdo->prepare(
    'DELETE FROM listing_bookmarks WHERE user_id = :user_id AND listing_id = :listing_id'
);
$removeStmt->execute(['user_id' => $userId, 'listing_id' => $listingId]);
$respond(200, ['success' => true, 'bookmarked' => false, 'message' => 'Home removed from saved homes.']);
