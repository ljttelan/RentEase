<?php

function issueRentalEvictionNotice(
    PDO $pdo,
    int $requestId,
    int $ownerId,
    string $effectiveDate,
    string $reason
): array {
    $effectiveDateValue = DateTimeImmutable::createFromFormat(
        '!Y-m-d',
        $effectiveDate,
        new DateTimeZone('Asia/Manila')
    );
    $today = new DateTimeImmutable('today', new DateTimeZone('Asia/Manila'));
    if (
        $requestId < 1
        || !$effectiveDateValue
        || $effectiveDateValue->format('Y-m-d') !== $effectiveDate
        || $effectiveDateValue <= $today
    ) {
        return ['success' => false, 'message' => 'Choose a valid future move-out date.'];
    }

    $reason = trim($reason);
    if ($reason === '' || mb_strlen($reason) > 1000) {
        return ['success' => false, 'message' => 'Provide a reason of up to 1,000 characters for the notice.'];
    }

    $pdo->beginTransaction();
    try {
        $requestStmt = $pdo->prepare(
            "SELECT rental_requests.id
             FROM rental_requests
             INNER JOIN listings ON listings.id = rental_requests.listing_id
             WHERE rental_requests.id = :request_id
               AND rental_requests.status = 'Approved'
               AND listings.status = 'Rented'
               AND listings.submitted_by = :owner_id
             FOR UPDATE"
        );
        $requestStmt->execute([
            'request_id' => $requestId,
            'owner_id' => $ownerId,
        ]);
        if (!$requestStmt->fetch()) {
            $pdo->rollBack();
            return ['success' => false, 'message' => 'This rental is no longer active or does not belong to you.'];
        }

        $noticeExistsStmt = $pdo->prepare(
            'SELECT id FROM rental_eviction_notices
             WHERE rental_request_id = :request_id
             LIMIT 1'
        );
        $noticeExistsStmt->execute(['request_id' => $requestId]);
        if ($noticeExistsStmt->fetch()) {
            $pdo->rollBack();
            return ['success' => false, 'message' => 'An eviction notice has already been issued for this rental.'];
        }

        $insertNoticeStmt = $pdo->prepare(
            'INSERT INTO rental_eviction_notices
                (rental_request_id, owner_id, effective_date, reason)
             VALUES
                (:request_id, :owner_id, :effective_date, :reason)'
        );
        $insertNoticeStmt->execute([
            'request_id' => $requestId,
            'owner_id' => $ownerId,
            'effective_date' => $effectiveDate,
            'reason' => $reason,
        ]);
        $pdo->commit();

        return ['success' => true, 'message' => 'Eviction notice sent to the renter. The rental remains active.'];
    } catch (PDOException $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if (
            $exception->getCode() === '23000'
            && isset($exception->errorInfo[1])
            && (int) $exception->errorInfo[1] === 1062
        ) {
            return ['success' => false, 'message' => 'An eviction notice has already been issued for this rental.'];
        }

        throw $exception;
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}
