<?php
session_start();
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/auth.php';

header('Content-Type: application/json; charset=utf-8');

if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Sign in to update notifications.']);
    exit();
}

$role = (string) ($_SESSION['user_role'] ?? '');
if (!isRenterRole($role) && !isPropertyOwnerRole($role)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'This account cannot update rental rating notifications.']);
    exit();
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    echo json_encode(['success' => false, 'message' => 'Use POST to update notifications.']);
    exit();
}

$payload = json_decode((string) file_get_contents('php://input'), true);
$submittedToken = is_array($payload) ? (string) ($payload['csrf_token'] ?? '') : '';
$sessionToken = (string) ($_SESSION['rental_rating_notification_csrf'] ?? '');
if ($sessionToken === '' || !hash_equals($sessionToken, $submittedToken)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'The notification request expired. Refresh the page and try again.']);
    exit();
}

$userId = (int) $_SESSION['user_id'];
$pdo = getDBConnection();
if (isPropertyOwnerRole($role)) {
    $seenStmt = $pdo->prepare(
        "INSERT IGNORE INTO rental_rating_notification_views (rental_request_id, user_id)
         SELECT rental_requests.id, :user_id
         FROM rental_requests
         INNER JOIN listings ON listings.id = rental_requests.listing_id
         LEFT JOIN rental_ratings
           ON rental_ratings.rental_request_id = rental_requests.id
          AND rental_ratings.reviewer_id = :rating_user_id
         WHERE listings.submitted_by = :owner_id
           AND rental_ratings.id IS NULL
           AND (
               rental_requests.status = 'Completed'
               OR (
                   rental_requests.status = 'Approved'
                   AND rental_requests.check_out_date IS NOT NULL
                   AND rental_requests.check_out_date <= CURRENT_DATE
               )
           )"
    );
    $seenStmt->execute([
        'user_id' => $userId,
        'rating_user_id' => $userId,
        'owner_id' => $userId,
    ]);
} else {
    $seenStmt = $pdo->prepare(
        "INSERT IGNORE INTO rental_rating_notification_views (rental_request_id, user_id)
         SELECT rental_requests.id, :user_id
         FROM rental_requests
         LEFT JOIN rental_ratings
           ON rental_ratings.rental_request_id = rental_requests.id
          AND rental_ratings.reviewer_id = :rating_user_id
         WHERE rental_requests.user_id = :renter_id
           AND rental_ratings.id IS NULL
           AND (
               rental_requests.status = 'Completed'
               OR (
                   rental_requests.status = 'Approved'
                   AND rental_requests.check_out_date IS NOT NULL
                   AND rental_requests.check_out_date <= CURRENT_DATE
               )
           )"
    );
    $seenStmt->execute([
        'user_id' => $userId,
        'rating_user_id' => $userId,
        'renter_id' => $userId,
    ]);
}

echo json_encode(['success' => true]);
