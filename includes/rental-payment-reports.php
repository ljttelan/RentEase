<?php

require_once __DIR__ . '/rental-payments.php';

function submitRentalPaymentReport(
    PDO $pdo,
    int $renterId,
    int $requestId,
    string $paymentType,
    string $dueDate,
    string $amountInput,
    string $paymentMethod,
    string $reference
): array {
    if (!in_array($paymentType, ['BookingFee', 'MonthlyRent'], true)) {
        return ['success' => false, 'message' => 'Choose a valid payment type.'];
    }

    $amount = filter_var($amountInput, FILTER_VALIDATE_FLOAT);
    if ($amount === false || !is_finite((float) $amount) || $amount <= 0 || round($amount, 2) !== (float) $amount) {
        return ['success' => false, 'message' => 'Enter a valid payment amount with no more than two decimal places.'];
    }
    if ($paymentMethod === '' || mb_strlen($paymentMethod) > 40 || $reference === '' || mb_strlen($reference) > 120) {
        return ['success' => false, 'message' => 'Enter a payment method and reference (up to 40 and 120 characters).'];
    }

    $pdo->beginTransaction();
    try {
        $requestStmt = $pdo->prepare(
            'SELECT rental_requests.id, rental_requests.status, rental_requests.check_in_date,
                    rental_requests.check_out_date, listings.id AS listing_id,
                    listings.status AS listing_status, listings.price, listings.submitted_by
             FROM rental_requests
             INNER JOIN listings ON listings.id = rental_requests.listing_id
             WHERE rental_requests.id = :request_id AND rental_requests.user_id = :renter_id
             FOR UPDATE'
        );
        $requestStmt->execute(['request_id' => $requestId, 'renter_id' => $renterId]);
        $request = $requestStmt->fetch();
        if (!$request) {
            $pdo->rollBack();
            return ['success' => false, 'message' => 'That rental request could not be found.'];
        }

        if ($paymentType === 'BookingFee') {
            if ($request['status'] !== 'Awaiting Booking Fee' || $request['listing_status'] !== 'Reserved') {
                $pdo->rollBack();
                return ['success' => false, 'message' => 'A booking-fee report is not currently due for this request.'];
            }
            $expectedAmount = getRentalDownPaymentAmount((float) $request['price']);
            if (round((float) $amount, 2) !== round($expectedAmount, 2)) {
                $pdo->rollBack();
                return ['success' => false, 'message' => 'Enter the exact booking fee of ' . number_format($expectedAmount, 2) . '.'];
            }
            $pendingReportStmt = $pdo->prepare(
                "SELECT id FROM rental_payment_reports
                 WHERE rental_request_id = :request_id AND payment_type = 'BookingFee'
                   AND status = 'Pending' LIMIT 1"
            );
            $pendingReportStmt->execute(['request_id' => $requestId]);
            if ($pendingReportStmt->fetch()) {
                $pdo->rollBack();
                return ['success' => false, 'message' => 'Your booking-fee report is already awaiting review.'];
            }
            $storedDueDate = null;
        } else {
            if ($request['status'] !== 'Approved' || $request['listing_status'] !== 'Rented') {
                $pdo->rollBack();
                return ['success' => false, 'message' => 'Monthly rent reports are available after your rental is approved.'];
            }
            $validDueDates = getMonthlyRentalDueDates(
                (string) $request['check_in_date'],
                (string) $request['check_out_date']
            );
            if (!in_array($dueDate, $validDueDates, true)) {
                $pdo->rollBack();
                return ['success' => false, 'message' => 'Choose a monthly due date from your rental term.'];
            }

            $balanceStmt = $pdo->prepare(
                "SELECT
                    COALESCE(SUM(CASE WHEN status = 'Verified' THEN amount ELSE 0 END), 0) AS verified_amount,
                    COALESCE(SUM(CASE WHEN status = 'Pending' THEN amount ELSE 0 END), 0) AS pending_amount
                 FROM rental_payment_reports
                 WHERE rental_request_id = :request_id AND payment_type = 'MonthlyRent'
                   AND due_date = :due_date"
            );
            $balanceStmt->execute(['request_id' => $requestId, 'due_date' => $dueDate]);
            $reportedAmounts = $balanceStmt->fetch();
            $legacyPaymentStmt = $pdo->prepare(
                'SELECT amount FROM rental_payments
                 WHERE rental_request_id = :request_id AND due_date = :due_date'
            );
            $legacyPaymentStmt->execute(['request_id' => $requestId, 'due_date' => $dueDate]);
            $legacyAmount = (float) ($legacyPaymentStmt->fetchColumn() ?: 0);
            $outstanding = max(
                0,
                (float) $request['price'] - $legacyAmount
                    - (float) $reportedAmounts['verified_amount']
                    - (float) $reportedAmounts['pending_amount']
            );
            $downPaymentAmount = min($outstanding, getRentalDownPaymentAmount((float) $request['price']));
            if (
                $reportedAmounts['pending_amount'] > 0
                || (
                    round((float) $amount, 2) !== round($outstanding, 2)
                    && round((float) $amount, 2) !== round($downPaymentAmount, 2)
                )
            ) {
                $pdo->rollBack();
                return ['success' => false, 'message' => 'Submit either the full outstanding balance (' . number_format($outstanding, 2) . ') or the capped down payment (' . number_format($downPaymentAmount, 2) . '). Wait for any pending report to be reviewed first.'];
            }
            $storedDueDate = $dueDate;
        }

        $insertStmt = $pdo->prepare(
            "INSERT INTO rental_payment_reports
                (rental_request_id, payment_type, due_date, amount, payment_method, reference)
             VALUES
                (:request_id, :payment_type, :due_date, :amount, :payment_method, :reference)"
        );
        $insertStmt->execute([
            'request_id' => $requestId,
            'payment_type' => $paymentType,
            'due_date' => $storedDueDate,
            'amount' => number_format((float) $amount, 2, '.', ''),
            'payment_method' => $paymentMethod,
            'reference' => $reference,
        ]);
        if ($paymentType === 'BookingFee') {
            $updateStmt = $pdo->prepare(
                "UPDATE rental_requests SET status = 'Booking Fee Under Review'
                 WHERE id = :request_id AND status = 'Awaiting Booking Fee'"
            );
            $updateStmt->execute(['request_id' => $requestId]);
            if ($updateStmt->rowCount() !== 1) {
                throw new RuntimeException('The booking-fee report could not be attached to its request safely.');
            }
        }

        $pdo->commit();
        return ['success' => true, 'message' => $paymentType === 'BookingFee'
            ? 'Booking-fee payment reported. The homeowner or admin will verify it before final approval.'
            : 'Monthly payment reported. The homeowner or admin will verify it.'];
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

function reviewRentalPaymentReport(
    PDO $pdo,
    int $reportId,
    int $reviewerId,
    string $decision
): array {
    if (!in_array($decision, ['verify', 'reject'], true)) {
        return ['success' => false, 'message' => 'Choose a valid payment-report decision.'];
    }

    $pdo->beginTransaction();
    try {
        $reportStmt = $pdo->prepare(
            'SELECT rental_payment_reports.id AS report_id, rental_payment_reports.rental_request_id,
                    rental_payment_reports.payment_type, rental_payment_reports.due_date,
                    rental_payment_reports.amount, rental_payment_reports.status AS report_status,
                    rental_payment_reports.provider_checkout_id,
                    rental_requests.status AS request_status, rental_requests.listing_id,
                    rental_requests.check_in_date, rental_requests.check_out_date,
                    listings.price, listings.status AS listing_status, listings.submitted_by
             FROM rental_payment_reports
             INNER JOIN rental_requests ON rental_requests.id = rental_payment_reports.rental_request_id
             INNER JOIN listings ON listings.id = rental_requests.listing_id
             WHERE rental_payment_reports.id = :report_id
             FOR UPDATE'
        );
        $reportStmt->execute(['report_id' => $reportId]);
        $report = $reportStmt->fetch();
        if (!$report || $report['report_status'] !== 'Pending') {
            $pdo->rollBack();
            return ['success' => false, 'message' => 'That payment report is no longer awaiting review.'];
        }

        if ($report['payment_type'] === 'BookingFee') {
            if (
                $report['request_status'] !== 'Booking Fee Under Review'
                || $report['listing_status'] !== 'Reserved'
                || round((float) $report['amount'], 2) !== round(getRentalDownPaymentAmount((float) $report['price']), 2)
            ) {
                $pdo->rollBack();
                return ['success' => false, 'message' => 'The booking-fee report no longer matches an active rental request.'];
            }
        } elseif (
            $report['request_status'] !== 'Approved'
            || $report['listing_status'] !== 'Rented'
            || !in_array(
                $report['due_date'],
                getMonthlyRentalDueDates((string) $report['check_in_date'], (string) $report['check_out_date']),
                true
            )
        ) {
            $pdo->rollBack();
            return ['success' => false, 'message' => 'The monthly payment report no longer matches an active rental period.'];
        } else {
            $legacyPaymentStmt = $pdo->prepare(
                'SELECT amount FROM rental_payments
                 WHERE rental_request_id = :request_id AND due_date = :due_date'
            );
            $legacyPaymentStmt->execute([
                'request_id' => $report['rental_request_id'],
                'due_date' => $report['due_date'],
            ]);
            $legacyAmount = (float) ($legacyPaymentStmt->fetchColumn() ?: 0);
            $verifiedReportsStmt = $pdo->prepare(
                "SELECT COALESCE(SUM(amount), 0)
                 FROM rental_payment_reports
                 WHERE rental_request_id = :request_id AND due_date = :due_date
                   AND payment_type = 'MonthlyRent'
                   AND status = 'Verified'"
            );
            $verifiedReportsStmt->execute([
                'request_id' => $report['rental_request_id'],
                'due_date' => $report['due_date'],
            ]);
            $verifiedAmount = (float) $verifiedReportsStmt->fetchColumn();
            if ($legacyAmount + $verifiedAmount + (float) $report['amount'] > (float) $report['price']) {
                $pdo->rollBack();
                return ['success' => false, 'message' => 'This report would exceed the remaining rent balance. Reconcile the payment records before verifying it.'];
            }
        }

        $reviewStmt = $pdo->prepare(
            'UPDATE rental_payment_reports
             SET status = :status,
                 gateway_status = :gateway_status,
                 payout_status = :payout_status,
                 reviewed_at = CURRENT_TIMESTAMP, reviewed_by = :reviewer_id
             WHERE id = :report_id AND status = \'Pending\''
        );
        $reviewStmt->execute([
            'status' => $decision === 'verify' ? 'Verified' : 'Rejected',
            'gateway_status' => $decision === 'verify'
                ? ($report['provider_checkout_id'] ? 'AdminConfirmedPaid' : 'ManualVerified')
                : ($report['provider_checkout_id'] ? 'AdminRejected' : 'ManualRejected'),
            'payout_status' => $decision === 'verify'
                ? ($report['submitted_by'] !== null ? 'Pending' : 'NotRequired')
                : 'NotReady',
            'reviewer_id' => $reviewerId,
            'report_id' => $reportId,
        ]);
        if ($reviewStmt->rowCount() !== 1) {
            throw new RuntimeException('The payment report review could not be completed safely.');
        }

        if ($report['payment_type'] === 'BookingFee') {
            if ($decision === 'verify') {
                $approveStmt = $pdo->prepare(
                    "UPDATE rental_requests SET status = 'Approved'
                     WHERE id = :request_id AND status = 'Booking Fee Under Review'"
                );
                $approveStmt->execute(['request_id' => $report['rental_request_id']]);
                $rentedStmt = $pdo->prepare(
                    "UPDATE listings SET status = 'Rented'
                     WHERE id = :listing_id AND status = 'Reserved'"
                );
                $rentedStmt->execute(['listing_id' => $report['listing_id']]);
                if ($approveStmt->rowCount() !== 1 || $rentedStmt->rowCount() !== 1) {
                    throw new RuntimeException('Final rental approval could not be completed safely.');
                }
                $closeOthersStmt = $pdo->prepare(
                    "UPDATE rental_requests SET status = 'Rejected'
                     WHERE listing_id = :listing_id AND id <> :request_id
                       AND status IN ('Pending', 'Awaiting Booking Fee')"
                );
                $closeOthersStmt->execute([
                    'listing_id' => $report['listing_id'],
                    'request_id' => $report['rental_request_id'],
                ]);
            } else {
                $awaitAgainStmt = $pdo->prepare(
                    "UPDATE rental_requests SET status = 'Awaiting Booking Fee'
                     WHERE id = :request_id AND status = 'Booking Fee Under Review'"
                );
                $awaitAgainStmt->execute(['request_id' => $report['rental_request_id']]);
            }
        }

        $pdo->commit();
        if ($report['payment_type'] === 'BookingFee') {
            return ['success' => true, 'message' => $decision === 'verify'
                ? 'Booking fee verified. The rental is now approved and the home is marked rented.'
                : 'Booking-fee report rejected. The renter can submit a corrected report.'];
        }
        return ['success' => true, 'message' => $decision === 'verify' ? 'Monthly payment verified.' : 'Monthly payment report rejected.'];
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

function recordRentalPaymentRefund(
    PDO $pdo,
    int $reportId,
    int $adminId,
    string $refundReference,
    string $refundNote,
    bool $adminOverride = false
): array {
    $refundReference = trim($refundReference);
    $refundNote = trim($refundNote);
    if ($refundReference === '' || mb_strlen($refundReference) > 120) {
        return ['success' => false, 'message' => 'Enter the refund transfer reference (up to 120 characters).'];
    }
    if ($refundNote === '' || mb_strlen($refundNote) > 500) {
        return ['success' => false, 'message' => 'Enter a refund reason (up to 500 characters).'];
    }

    $pdo->beginTransaction();
    try {
        $reportStmt = $pdo->prepare(
            'SELECT id, amount, status, refund_reference, refund_request_status
             FROM rental_payment_reports
             WHERE id = :report_id
             FOR UPDATE'
        );
        $reportStmt->execute(['report_id' => $reportId]);
        $report = $reportStmt->fetch();
        if (!$report || $report['status'] !== 'Verified' || $report['refund_reference'] !== null) {
            $pdo->rollBack();
            return ['success' => false, 'message' => 'That payment is not available for a refund.'];
        }
        if (!$adminOverride && $report['refund_request_status'] !== 'Approved') {
            $pdo->rollBack();
            return ['success' => false, 'message' => 'Approve the renter refund request or use the admin exception override first.'];
        }
        if ((float) $report['amount'] <= 0) {
            $pdo->rollBack();
            return ['success' => false, 'message' => 'The payment amount is invalid and cannot be refunded.'];
        }

        $refundStmt = $pdo->prepare(
            "UPDATE rental_payment_reports
             SET status = 'Refunded',
                 gateway_status = 'AdminRefunded',
                 refund_request_status = 'Approved',
                 refund_request_reviewed_at = CURRENT_TIMESTAMP,
                 refund_request_reviewed_by = :reviewer_id,
                 refund_request_admin_note = :admin_note,
                 refund_admin_override = :admin_override,
                 refund_reference = :refund_reference,
                 refund_note = :refund_note,
                 refunded_at = CURRENT_TIMESTAMP,
                 refunded_by = :refunder_id
             WHERE id = :report_id
               AND status = 'Verified'
               AND refund_reference IS NULL"
        );
        $refundStmt->execute([
            'refund_reference' => $refundReference,
            'refund_note' => $refundNote,
            'admin_note' => $refundNote,
            'reviewer_id' => $adminId,
            'refunder_id' => $adminId,
            'admin_override' => $adminOverride ? 1 : 0,
            'report_id' => $reportId,
        ]);
        if ($refundStmt->rowCount() !== 1) {
            throw new RuntimeException('The payment refund could not be recorded safely.');
        }

        $pdo->commit();
        return [
            'success' => true,
            'message' => 'Full refund recorded. The refunded payment no longer counts toward rent paid.',
        ];
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

function requestRentalPaymentRefund(PDO $pdo, int $reportId, int $renterId, string $reason): array
{
    $reason = trim($reason);
    if ($reason === '' || mb_strlen($reason) > 500) {
        return ['success' => false, 'message' => 'Explain the problem in 1 to 500 characters.'];
    }

    $pdo->beginTransaction();
    try {
        $reportStmt = $pdo->prepare(
            'SELECT rental_payment_reports.id, rental_payment_reports.status,
                    rental_payment_reports.refund_request_status,
                    rental_payment_reports.refund_reference,
                    rental_payment_reports.reviewed_at,
                    CASE
                        WHEN rental_payment_reports.reviewed_at <= DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 1 DAY)
                         AND rental_payment_reports.reviewed_at >= DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 7 DAY)
                        THEN 1 ELSE 0
                    END AS refund_window_open,
                    CASE
                        WHEN rental_payment_reports.reviewed_at > DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 1 DAY)
                        THEN 1 ELSE 0
                    END AS refund_window_too_early
             FROM rental_payment_reports
             INNER JOIN rental_requests ON rental_requests.id = rental_payment_reports.rental_request_id
             WHERE rental_payment_reports.id = :report_id
               AND rental_requests.user_id = :renter_id
             FOR UPDATE'
        );
        $reportStmt->execute(['report_id' => $reportId, 'renter_id' => $renterId]);
        $report = $reportStmt->fetch();
        if (!$report || $report['status'] !== 'Verified' || $report['refund_reference'] !== null) {
            $pdo->rollBack();
            return ['success' => false, 'message' => 'Only accepted, non-refunded payments can be submitted for review.'];
        }
        if (!in_array($report['refund_request_status'], ['None', 'Rejected'], true)) {
            $pdo->rollBack();
            return ['success' => false, 'message' => 'A refund request for this payment is already being reviewed or approved.'];
        }
        if (!(int) $report['refund_window_open']) {
            $pdo->rollBack();
            return ['success' => false, 'message' => (int) $report['refund_window_too_early']
                ? 'Refund requests open 24 hours after the admin accepts the payment.'
                : 'The 7-day refund-request period has ended. Contact an admin if you need an exception.'];
        }

        $requestStmt = $pdo->prepare(
            "UPDATE rental_payment_reports
             SET refund_request_status = 'Pending',
                 refund_request_note = :reason,
                 refund_requested_at = CURRENT_TIMESTAMP,
                 refund_request_reviewed_at = NULL,
                 refund_request_reviewed_by = NULL,
                 refund_request_admin_note = NULL
             WHERE id = :report_id
               AND status = 'Verified'
               AND refund_request_status IN ('None', 'Rejected')
               AND refund_reference IS NULL"
        );
        $requestStmt->execute(['reason' => $reason, 'report_id' => $reportId]);
        if ($requestStmt->rowCount() !== 1) {
            throw new RuntimeException('The refund request could not be submitted safely.');
        }

        $pdo->commit();
        return ['success' => true, 'message' => 'Refund request submitted to the admin for review.'];
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

function reviewRentalPaymentRefundRequest(
    PDO $pdo,
    int $reportId,
    int $adminId,
    string $decision,
    string $adminNote
): array {
    if (!in_array($decision, ['approve', 'reject'], true)) {
        return ['success' => false, 'message' => 'Choose a valid refund-request decision.'];
    }
    $adminNote = trim($adminNote);
    if ($decision === 'reject' && $adminNote === '') {
        return ['success' => false, 'message' => 'Provide a reason when rejecting a refund request.'];
    }
    if (mb_strlen($adminNote) > 500) {
        return ['success' => false, 'message' => 'The admin note must be 500 characters or fewer.'];
    }

    $pdo->beginTransaction();
    try {
        $reportStmt = $pdo->prepare(
            'SELECT status, refund_request_status, refund_reference
             FROM rental_payment_reports
             WHERE id = :report_id
             FOR UPDATE'
        );
        $reportStmt->execute(['report_id' => $reportId]);
        $report = $reportStmt->fetch();
        if (
            !$report
            || $report['status'] !== 'Verified'
            || $report['refund_request_status'] !== 'Pending'
            || $report['refund_reference'] !== null
        ) {
            $pdo->rollBack();
            return ['success' => false, 'message' => 'That refund request is no longer awaiting review.'];
        }

        $updateStmt = $pdo->prepare(
            'UPDATE rental_payment_reports
             SET refund_request_status = :request_status,
                 refund_request_reviewed_at = CURRENT_TIMESTAMP,
                 refund_request_reviewed_by = :admin_id,
                 refund_request_admin_note = :admin_note
             WHERE id = :report_id
               AND status = \'Verified\'
               AND refund_request_status = \'Pending\''
        );
        $updateStmt->execute([
            'request_status' => $decision === 'approve' ? 'Approved' : 'Rejected',
            'admin_id' => $adminId,
            'admin_note' => $adminNote !== '' ? $adminNote : null,
            'report_id' => $reportId,
        ]);
        if ($updateStmt->rowCount() !== 1) {
            throw new RuntimeException('The refund request review could not be completed safely.');
        }

        $pdo->commit();
        return ['success' => true, 'message' => $decision === 'approve'
            ? 'Refund request approved. Send the refund externally, then record its transfer reference.'
            : 'Refund request rejected. The admin decision has been recorded.'];
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}
