<?php

require_once __DIR__ . '/rental-payments.php';

function getOutstandingRentalPaymentPeriods(PDO $pdo): array
{
    $agreementsStmt = $pdo->query(
        "SELECT rental_requests.id AS request_id, rental_requests.user_id AS renter_id,
                rental_requests.check_in_date, rental_requests.check_out_date,
                listings.id AS listing_id, listings.title, listings.price,
                users.full_name AS renter_name, users.email AS renter_email
         FROM rental_requests
         INNER JOIN listings ON listings.id = rental_requests.listing_id
         INNER JOIN users ON users.id = rental_requests.user_id
         WHERE rental_requests.status = 'Approved'
           AND listings.status = 'Rented'
           AND rental_requests.id = (
               SELECT MAX(current_request.id)
               FROM rental_requests AS current_request
               WHERE current_request.listing_id = listings.id
                 AND current_request.status = 'Approved'
           )
         ORDER BY listings.title, users.full_name"
    );
    $agreements = $agreementsStmt->fetchAll();
    if (!$agreements) {
        return [];
    }

    $legacyPaymentsStmt = $pdo->query(
        'SELECT rental_request_id, due_date, SUM(amount) AS paid_amount
         FROM rental_payments
         GROUP BY rental_request_id, due_date'
    );
    $legacyPayments = [];
    foreach ($legacyPaymentsStmt->fetchAll() as $payment) {
        $legacyPayments[(int) $payment['rental_request_id']][$payment['due_date']]
            = (float) $payment['paid_amount'];
    }

    $reportsStmt = $pdo->query(
        "SELECT rental_request_id, due_date,
                COALESCE(SUM(CASE WHEN status = 'Verified' THEN amount ELSE 0 END), 0) AS verified_amount,
                COALESCE(SUM(CASE WHEN status = 'Pending' THEN amount ELSE 0 END), 0) AS pending_amount
         FROM rental_payment_reports
         WHERE payment_type = 'MonthlyRent'
         GROUP BY rental_request_id, due_date"
    );
    $reports = [];
    foreach ($reportsStmt->fetchAll() as $report) {
        if ($report['due_date'] !== null) {
            $reports[(int) $report['rental_request_id']][$report['due_date']] = [
                'verified_amount' => (float) $report['verified_amount'],
                'pending_amount' => (float) $report['pending_amount'],
            ];
        }
    }

    $remindersStmt = $pdo->query(
        'SELECT rental_request_id, due_date, MAX(created_at) AS last_reminder_at
         FROM rental_payment_reminders
         GROUP BY rental_request_id, due_date'
    );
    $reminders = [];
    foreach ($remindersStmt->fetchAll() as $reminder) {
        $reminders[(int) $reminder['rental_request_id']][$reminder['due_date']]
            = $reminder['last_reminder_at'];
    }

    $outstandingPeriods = [];
    foreach ($agreements as $agreement) {
        foreach (getMonthlyRentalDueDates(
            (string) $agreement['check_in_date'],
            (string) $agreement['check_out_date']
        ) as $dueDate) {
            $periodReports = $reports[(int) $agreement['request_id']][$dueDate] ?? [
                'verified_amount' => 0.0,
                'pending_amount' => 0.0,
            ];
            $paidAmount = ($legacyPayments[(int) $agreement['request_id']][$dueDate] ?? 0.0)
                + $periodReports['verified_amount'];
            $outstanding = max(0, (float) $agreement['price'] - $paidAmount);
            $pendingAmount = min($periodReports['pending_amount'], $outstanding);
            $balance = max(0, $outstanding - $pendingAmount);
            $deadline = getMonthlyPaymentDeadline($dueDate);
            if ($balance <= 0 || !$deadline) {
                continue;
            }

            $outstandingPeriods[] = [
                'request_id' => (int) $agreement['request_id'],
                'renter_id' => (int) $agreement['renter_id'],
                'listing_id' => (int) $agreement['listing_id'],
                'title' => $agreement['title'],
                'renter_name' => $agreement['renter_name'],
                'renter_email' => $agreement['renter_email'],
                'due_date' => $dueDate,
                'amount' => (float) $agreement['price'],
                'verified_amount' => min((float) $agreement['price'], $paidAmount),
                'pending_amount' => $pendingAmount,
                'balance' => $balance,
                'deadline' => $deadline,
                'last_reminder_at' => $reminders[(int) $agreement['request_id']][$dueDate] ?? null,
            ];
        }
    }

    return $outstandingPeriods;
}

function getOverdueRentalPaymentPeriods(PDO $pdo): array
{
    $todayDate = (new DateTimeImmutable('today', new DateTimeZone('Asia/Manila')))->format('Y-m-d');

    return array_values(array_filter(
        getOutstandingRentalPaymentPeriods($pdo),
        static fn (array $period): bool => $period['deadline'] < $todayDate
    ));
}

function sendDemoOverdueRentReminder(PDO $pdo, int $requestId, string $dueDate, int $adminId): array
{
    $period = null;
    foreach (getOverdueRentalPaymentPeriods($pdo) as $overduePeriod) {
        if ($overduePeriod['request_id'] === $requestId && $overduePeriod['due_date'] === $dueDate) {
            $period = $overduePeriod;
            break;
        }
    }
    if (!$period) {
        return ['success' => false, 'message' => 'That rent period is no longer overdue or eligible for a reminder.'];
    }

    if (
        $period['last_reminder_at']
        && strtotime((string) $period['last_reminder_at']) > time() - 86400
    ) {
        return ['success' => false, 'message' => 'A demo reminder was already sent for this rent within the last 24 hours.'];
    }

    $reminderStmt = $pdo->prepare(
        'INSERT INTO rental_payment_reminders (rental_request_id, due_date, sent_by)
         VALUES (:request_id, :due_date, :admin_id)'
    );
    $reminderStmt->execute([
        'request_id' => $requestId,
        'due_date' => $dueDate,
        'admin_id' => $adminId,
    ]);

    return [
        'success' => true,
        'message' => "Demo overdue-rent reminder sent to the renter's in-app notifications. No email was sent.",
    ];
}

function sendAdminRentWarning(PDO $pdo, int $requestId, string $dueDate, int $adminId): array
{
    $pdo->beginTransaction();
    try {
        $requestStmt = $pdo->prepare(
            "SELECT rental_requests.id
             FROM rental_requests
             INNER JOIN listings ON listings.id = rental_requests.listing_id
             WHERE rental_requests.id = :request_id
               AND rental_requests.status = 'Approved'
               AND listings.status = 'Rented'
               AND rental_requests.id = (
                   SELECT MAX(current_request.id)
                   FROM rental_requests AS current_request
                   WHERE current_request.listing_id = listings.id
                     AND current_request.status = 'Approved'
               )
             FOR UPDATE"
        );
        $requestStmt->execute(['request_id' => $requestId]);
        if (!$requestStmt->fetch()) {
            $pdo->rollBack();
            return ['success' => false, 'message' => 'That rental is no longer active.'];
        }

        $period = null;
        foreach (getOutstandingRentalPaymentPeriods($pdo) as $outstandingPeriod) {
            if (
                $outstandingPeriod['request_id'] === $requestId
                && $outstandingPeriod['due_date'] === $dueDate
            ) {
                $period = $outstandingPeriod;
                break;
            }
        }
        if (!$period) {
            $pdo->rollBack();
            return ['success' => false, 'message' => 'That rent period is no longer unpaid or eligible for a warning.'];
        }
        if ($period['last_reminder_at']) {
            $pdo->rollBack();
            return ['success' => false, 'message' => 'A warning was already sent for this rent period.'];
        }

        $reminderStmt = $pdo->prepare(
            'INSERT INTO rental_payment_reminders (rental_request_id, due_date, sent_by)
             VALUES (:request_id, :due_date, :admin_id)'
        );
        $reminderStmt->execute([
            'request_id' => $requestId,
            'due_date' => $dueDate,
            'admin_id' => $adminId,
        ]);
        $pdo->commit();

        return [
            'success' => true,
            'message' => "Rent warning sent to the renter's in-app notifications. No email was sent.",
        ];
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

function endRentalAsAdmin(PDO $pdo, int $requestId): array
{
    $pdo->beginTransaction();
    try {
        $requestStmt = $pdo->prepare(
            "SELECT rental_requests.id, rental_requests.listing_id
             FROM rental_requests
             INNER JOIN listings ON listings.id = rental_requests.listing_id
             WHERE rental_requests.id = :request_id
               AND rental_requests.status = 'Approved'
               AND listings.status = 'Rented'
               AND rental_requests.id = (
                   SELECT MAX(current_request.id)
                   FROM rental_requests AS current_request
                   WHERE current_request.listing_id = listings.id
                     AND current_request.status = 'Approved'
               )
             FOR UPDATE"
        );
        $requestStmt->execute(['request_id' => $requestId]);
        $request = $requestStmt->fetch();
        if (!$request) {
            $pdo->rollBack();
            return ['success' => false, 'message' => 'That rental is no longer active.'];
        }

        $cancelRequestStmt = $pdo->prepare(
            "UPDATE rental_requests
             SET status = 'Completed',
                 completed_at = CURRENT_TIMESTAMP
             WHERE id = :request_id AND status = 'Approved'"
        );
        $cancelRequestStmt->execute(['request_id' => $requestId]);
        if ($cancelRequestStmt->rowCount() !== 1) {
            throw new RuntimeException('The rental could not be completed safely.');
        }

        $reopenListingStmt = $pdo->prepare(
            "UPDATE listings SET status = 'Available'
             WHERE id = :listing_id AND status = 'Rented'"
        );
        $reopenListingStmt->execute(['listing_id' => $request['listing_id']]);
        if ($reopenListingStmt->rowCount() !== 1) {
            throw new RuntimeException('The listing could not be reopened safely.');
        }

        $pdo->commit();
        return [
            'success' => true,
            'message' => 'The rental ended. The renter and homeowner can now rate each other, and the home is available again.',
        ];
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}
