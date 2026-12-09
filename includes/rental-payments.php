<?php

function getMonthlyRentalDueDates(string $checkInDate, string $checkOutDate): array
{
    $timezone = new DateTimeZone('UTC');
    $checkIn = DateTimeImmutable::createFromFormat('!Y-m-d', $checkInDate, $timezone);
    $checkOut = DateTimeImmutable::createFromFormat('!Y-m-d', $checkOutDate, $timezone);

    if (
        !$checkIn
        || !$checkOut
        || $checkIn->format('Y-m-d') !== $checkInDate
        || $checkOut->format('Y-m-d') !== $checkOutDate
        || $checkOut <= $checkIn
    ) {
        return [];
    }

    $dueDates = [];
    $monthOffset = 0;
    do {
        $monthStart = $checkIn
            ->modify('first day of this month')
            ->modify('+' . $monthOffset . ' months');
        $dueDay = min((int) $checkIn->format('j'), (int) $monthStart->format('t'));
        $dueDate = $monthStart->setDate(
            (int) $monthStart->format('Y'),
            (int) $monthStart->format('n'),
            $dueDay
        );

        if ($dueDate >= $checkOut) {
            break;
        }

        $dueDates[] = $dueDate->format('Y-m-d');
        $monthOffset++;
    } while (true);

    return $dueDates;
}

function getRentalDownPaymentAmount(float $monthlyRent): float
{
    if (!is_finite($monthlyRent) || $monthlyRent <= 0) {
        return 0.0;
    }

    return min(8000.0, max(3000.0, round($monthlyRent * 0.2, 2)));
}

function getEarliestRentalCheckInDate(): DateTimeImmutable
{
    return (new DateTimeImmutable('today', new DateTimeZone('Asia/Manila')))->modify('+4 days');
}

function createRentalRequestAwaitingDemoPayment(
    PDO $pdo,
    int $listingId,
    int $renterId,
    string $checkInDate,
    string $checkOutDate,
    ?string $message
): array {
    $parsedCheckInDate = DateTimeImmutable::createFromFormat('!Y-m-d', $checkInDate);
    $checkInErrors = DateTimeImmutable::getLastErrors();
    if (
        !$parsedCheckInDate
        || ($checkInErrors !== false && ($checkInErrors['warning_count'] > 0 || $checkInErrors['error_count'] > 0))
        || $parsedCheckInDate->format('Y-m-d') !== $checkInDate
        || $parsedCheckInDate->format('Y-m-d') < getEarliestRentalCheckInDate()->format('Y-m-d')
    ) {
        return [
            'success' => false,
            'message' => 'Move-in dates must be at least 4 days from today so your request can be reviewed.',
        ];
    }

    $pdo->beginTransaction();
    try {
        $listingStmt = $pdo->prepare(
            'SELECT id, status, price FROM listings WHERE id = :listing_id FOR UPDATE'
        );
        $listingStmt->execute(['listing_id' => $listingId]);
        $listing = $listingStmt->fetch();
        if (!$listing) {
            $pdo->rollBack();
            return ['success' => false, 'message' => 'This home could not be found.'];
        }

        $requestStmt = $pdo->prepare(
            'SELECT id, status FROM rental_requests
             WHERE listing_id = :listing_id AND user_id = :renter_id FOR UPDATE'
        );
        $requestStmt->execute(['listing_id' => $listingId, 'renter_id' => $renterId]);
        $request = $requestStmt->fetch() ?: null;

        if ($request && in_array($request['status'], ['Pending', 'Rejected', 'Cancelled', 'Awaiting Booking Fee'], true)) {
            $verifiedPaymentStmt = $pdo->prepare(
                "SELECT id FROM rental_payment_reports
                 WHERE rental_request_id = :request_id
                   AND payment_type = 'BookingFee' AND status = 'Verified'
                 LIMIT 1 FOR UPDATE"
            );
            $verifiedPaymentStmt->execute(['request_id' => $request['id']]);
            if ($verifiedPaymentStmt->fetch()) {
                $pdo->rollBack();
                return [
                    'success' => false,
                    'message' => 'A booking-fee payment is already recorded for this request. Contact support before trying again.',
                ];
            }
        }

        if ($request && $request['status'] === 'Awaiting Booking Fee') {
            if ($listing['status'] !== 'Available') {
                $pdo->rollBack();
                return ['success' => false, 'message' => 'This home has already been reserved by another renter.'];
            }
            $pdo->commit();
            return [
                'success' => true,
                'request_id' => (int) $request['id'],
                'price' => (float) $listing['price'],
            ];
        }

        if ($request && !in_array($request['status'], ['Pending', 'Rejected', 'Cancelled'], true)) {
            $pdo->rollBack();
            return ['success' => false, 'message' => 'This rental request is already being processed.'];
        }
        if ($listing['status'] !== 'Available') {
            $pdo->rollBack();
            return ['success' => false, 'message' => 'This home is no longer available to reserve.'];
        }

        if ($request) {
            $updateRequestStmt = $pdo->prepare(
                "UPDATE rental_requests
                 SET check_in_date = :check_in_date, check_out_date = :check_out_date,
                     message = :message, status = 'Awaiting Booking Fee',
                     created_at = CURRENT_TIMESTAMP
                 WHERE id = :request_id AND status IN ('Pending', 'Rejected', 'Cancelled')"
            );
            $updateRequestStmt->execute([
                'check_in_date' => $checkInDate,
                'check_out_date' => $checkOutDate,
                'message' => $message,
                'request_id' => $request['id'],
            ]);
            if ($updateRequestStmt->rowCount() !== 1) {
                throw new RuntimeException('The rental request could not be updated safely.');
            }
            $requestId = (int) $request['id'];
        } else {
            $insertRequestStmt = $pdo->prepare(
                "INSERT INTO rental_requests
                    (listing_id, user_id, check_in_date, check_out_date, message, status)
                 VALUES
                    (:listing_id, :renter_id, :check_in_date, :check_out_date, :message, 'Awaiting Booking Fee')"
            );
            $insertRequestStmt->execute([
                'listing_id' => $listingId,
                'renter_id' => $renterId,
                'check_in_date' => $checkInDate,
                'check_out_date' => $checkOutDate,
                'message' => $message,
            ]);
            $requestId = (int) $pdo->lastInsertId();
        }

        $pdo->commit();
        return [
            'success' => true,
            'request_id' => $requestId,
            'price' => (float) $listing['price'],
        ];
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

function cancelPendingRentalRequest(PDO $pdo, int $renterId, int $requestId): array
{
    $pdo->beginTransaction();
    try {
        $listingIdStmt = $pdo->prepare(
            'SELECT listing_id FROM rental_requests
             WHERE id = :request_id AND user_id = :renter_id'
        );
        $listingIdStmt->execute(['request_id' => $requestId, 'renter_id' => $renterId]);
        $listingId = $listingIdStmt->fetchColumn();
        if ($listingId === false) {
            $pdo->rollBack();
            return ['success' => false, 'message' => 'This rental request could not be found.'];
        }

        $listingStmt = $pdo->prepare('SELECT id FROM listings WHERE id = :listing_id FOR UPDATE');
        $listingStmt->execute(['listing_id' => $listingId]);
        $listing = $listingStmt->fetch();
        if (!$listing) {
            $pdo->rollBack();
            return ['success' => false, 'message' => 'This home could not be found.'];
        }

        $requestStmt = $pdo->prepare(
            'SELECT id, status FROM rental_requests
             WHERE id = :request_id AND user_id = :renter_id AND listing_id = :listing_id
             FOR UPDATE'
        );
        $requestStmt->execute([
            'request_id' => $requestId,
            'renter_id' => $renterId,
            'listing_id' => $listingId,
        ]);
        $request = $requestStmt->fetch();
        if (!$request || $request['status'] !== 'Awaiting Booking Fee') {
            $pdo->rollBack();
            return [
                'success' => false,
                'message' => 'This request can no longer be cancelled from the booking-fee step.',
            ];
        }

        $verifiedPaymentStmt = $pdo->prepare(
            "SELECT id FROM rental_payment_reports
             WHERE rental_request_id = :request_id
               AND payment_type = 'BookingFee' AND status = 'Verified'
             LIMIT 1 FOR UPDATE"
        );
        $verifiedPaymentStmt->execute(['request_id' => $requestId]);
        if ($verifiedPaymentStmt->fetch()) {
            $pdo->rollBack();
            return [
                'success' => false,
                'message' => 'A booking-fee payment is already recorded for this request. Contact support before cancelling.',
            ];
        }

        $cancelRequestStmt = $pdo->prepare(
            "UPDATE rental_requests SET status = 'Cancelled'
             WHERE id = :request_id AND status = 'Awaiting Booking Fee'"
        );
        $cancelRequestStmt->execute(['request_id' => $requestId]);
        if ($cancelRequestStmt->rowCount() !== 1) {
            throw new RuntimeException('The rental request could not be cancelled safely.');
        }

        $pdo->commit();
        return [
            'success' => true,
            'message' => 'Your rental request was cancelled. The home remains available unless another renter has already submitted a demo payment.',
        ];
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

function getMonthlyPaymentDeadline(string $dueDate): ?string
{
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $dueDate, new DateTimeZone('UTC'));
    if (!$date || $date->format('Y-m-d') !== $dueDate) {
        return null;
    }

    return $date->modify('+7 days')->format('Y-m-d');
}
