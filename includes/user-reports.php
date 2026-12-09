<?php

function getReportableUserContext(PDO $pdo, int $reporterId, int $reportedUserId, int $listingId): ?array
{
    $contextStmt = $pdo->prepare(
        "SELECT listings.id AS listing_id, listings.title AS listing_title,
                reported.id AS reported_user_id, reported.full_name AS reported_name,
                reported.email AS reported_email
         FROM listings
         INNER JOIN users AS reported ON reported.id = :reported_user_id
         WHERE listings.id = :listing_id
           AND reported.id <> :reporter_not_target
           AND LOWER(reported.role) NOT IN ('admin', 'curator admin', 'senior curator admin')
           AND (
               listings.submitted_by = reported.id
               OR EXISTS (
                   SELECT 1 FROM rental_requests AS reported_rental
                   WHERE reported_rental.listing_id = listings.id
                     AND reported_rental.user_id = reported.id
                     AND reported_rental.status <> 'Cancelled'
               )
           )
           AND (
               listings.submitted_by = reported.id
               OR
               listings.submitted_by = :reporter_as_owner
               OR EXISTS (
                   SELECT 1 FROM rental_requests AS reporter_rental
                   WHERE reporter_rental.listing_id = listings.id
                     AND reporter_rental.user_id = :reporter_as_renter
                     AND reporter_rental.status <> 'Cancelled'
               )
               OR EXISTS (
                   SELECT 1 FROM listing_messages
                   WHERE listing_messages.listing_id = listings.id
                     AND (
                         (listing_messages.sender_id = :reporter_as_sender
                          AND listing_messages.recipient_id = reported.id)
                         OR (listing_messages.sender_id = reported.id
                             AND listing_messages.recipient_id = :reporter_as_recipient)
                     )
               )
           )
         LIMIT 1"
    );
    $contextStmt->execute([
        'reported_user_id' => $reportedUserId,
        'listing_id' => $listingId,
        'reporter_not_target' => $reporterId,
        'reporter_as_owner' => $reporterId,
        'reporter_as_renter' => $reporterId,
        'reporter_as_sender' => $reporterId,
        'reporter_as_recipient' => $reporterId,
    ]);

    return $contextStmt->fetch() ?: null;
}

function submitUserReport(
    PDO $pdo,
    int $reporterId,
    int $reportedUserId,
    int $listingId,
    string $reason,
    string $details
): array {
    $allowedReasons = [
        'Fraud or scam',
        'Harassment',
        'Safety concern',
        'False listing information',
        'Other policy violation',
    ];
    if (!in_array($reason, $allowedReasons, true)) {
        return ['success' => false, 'message' => 'Choose a valid report reason.'];
    }
    if (mb_strlen($details) < 10 || mb_strlen($details) > 2000) {
        return ['success' => false, 'message' => 'Describe the issue in 10 to 2,000 characters.'];
    }

    $context = getReportableUserContext($pdo, $reporterId, $reportedUserId, $listingId);
    if (!$context) {
        return ['success' => false, 'message' => 'That account cannot be reported from this conversation or listing.'];
    }

    $duplicateStmt = $pdo->prepare(
        "SELECT id FROM user_reports
         WHERE reporter_id = :reporter_id
           AND reported_user_id = :reported_user_id
           AND listing_id = :listing_id
           AND status = 'Pending'
         LIMIT 1"
    );
    $duplicateStmt->execute([
        'reporter_id' => $reporterId,
        'reported_user_id' => $reportedUserId,
        'listing_id' => $listingId,
    ]);
    if ($duplicateStmt->fetch()) {
        return ['success' => false, 'message' => 'You already have a pending report for this account and listing.'];
    }

    $insertStmt = $pdo->prepare(
        "INSERT INTO user_reports
            (reporter_id, reported_user_id, listing_id, reason, details)
         VALUES
            (:reporter_id, :reported_user_id, :listing_id, :reason, :details)"
    );
    $insertStmt->execute([
        'reporter_id' => $reporterId,
        'reported_user_id' => $reportedUserId,
        'listing_id' => $listingId,
        'reason' => $reason,
        'details' => $details,
    ]);

    return ['success' => true, 'message' => 'Your report was sent to the RentEase admin team for review.'];
}
