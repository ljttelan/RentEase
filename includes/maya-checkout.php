<?php

require_once __DIR__ . '/rental-payments.php';

function getMayaCheckoutSettings(): array
{
    $environment = strtolower(trim((string) getenv('MAYA_ENVIRONMENT')));
    if ($environment === '') {
        $environment = 'sandbox';
    }
    if (!in_array($environment, ['sandbox', 'production'], true)) {
        throw new RuntimeException('MAYA_ENVIRONMENT must be sandbox or production.');
    }

    $secretKey = trim((string) getenv('MAYA_SECRET_KEY'));
    $applicationUrl = rtrim(trim((string) getenv('RENTEASE_PUBLIC_URL')), '/');

    if ($secretKey === '' || $applicationUrl === '') {
        throw new RuntimeException('MAYA_SECRET_KEY and RENTEASE_PUBLIC_URL must be configured before accepting payments.');
    }
    if (filter_var($applicationUrl, FILTER_VALIDATE_URL) === false) {
        throw new RuntimeException('RENTEASE_PUBLIC_URL must be a valid absolute URL.');
    }
    if (
        $environment === 'production'
        && strtolower((string) parse_url($applicationUrl, PHP_URL_SCHEME)) !== 'https'
    ) {
        throw new RuntimeException('RENTEASE_PUBLIC_URL must use HTTPS in production.');
    }

    return [
        'secret_key' => $secretKey,
        'checkout_url' => $environment === 'production'
            ? 'https://pg.maya.ph/checkout/v1/checkouts'
            : 'https://pg-sandbox.paymaya.com/checkout/v1/checkouts',
        'application_url' => $applicationUrl,
    ];
}

function isMayaCheckoutUrl(string $url): bool
{
    $host = strtolower((string) parse_url($url, PHP_URL_HOST));
    if ($host === '') {
        return false;
    }

    return $host === 'maya.ph'
        || str_ends_with($host, '.maya.ph')
        || $host === 'paymaya.com'
        || str_ends_with($host, '.paymaya.com')
        || $host === 'mymaya.me'
        || str_ends_with($host, '.mymaya.me');
}

function createMayaRentalCheckout(
    PDO $pdo,
    int $renterId,
    int $requestId,
    string $paymentType,
    string $dueDate,
    string $amountInput
): array {
    if (!in_array($paymentType, ['BookingFee', 'MonthlyRent'], true)) {
        return ['success' => false, 'message' => 'Choose a valid payment type.'];
    }
    $amount = filter_var($amountInput, FILTER_VALIDATE_FLOAT);
    if ($amount === false || !is_finite((float) $amount) || $amount <= 0 || round($amount, 2) !== (float) $amount) {
        return ['success' => false, 'message' => 'Enter a valid payment amount with no more than two decimal places.'];
    }

    try {
        $settings = getMayaCheckoutSettings();
    } catch (RuntimeException $exception) {
        error_log('Maya Checkout configuration error: ' . $exception->getMessage());
        return [
            'success' => false,
            'message' => 'Online payment is not available yet. Please contact RentEase support.',
        ];
    }
    $pdo->beginTransaction();
    try {
        $requestStmt = $pdo->prepare(
            'SELECT rental_requests.id, rental_requests.status, rental_requests.check_in_date,
                    rental_requests.check_out_date, listings.id AS listing_id,
                    listings.title, listings.status AS listing_status, listings.price,
                    users.full_name, users.email
             FROM rental_requests
             INNER JOIN listings ON listings.id = rental_requests.listing_id
             INNER JOIN users ON users.id = rental_requests.user_id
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
                return ['success' => false, 'message' => 'A booking-fee payment is not currently due for this request.'];
            }
            $expectedAmount = getRentalDownPaymentAmount((float) $request['price']);
            if (round((float) $amount, 2) !== round($expectedAmount, 2)) {
                $pdo->rollBack();
                return ['success' => false, 'message' => 'The booking fee is ' . number_format($expectedAmount, 2) . '.'];
            }
            $storedDueDate = null;
        } else {
            if ($request['status'] !== 'Approved' || $request['listing_status'] !== 'Rented') {
                $pdo->rollBack();
                return ['success' => false, 'message' => 'Monthly rent can be paid after final rental approval.'];
            }
            if (!in_array(
                $dueDate,
                getMonthlyRentalDueDates(
                    (string) $request['check_in_date'],
                    (string) $request['check_out_date']
                ),
                true
            )) {
                $pdo->rollBack();
                return ['success' => false, 'message' => 'Choose a due date from your rental term.'];
            }
            $totalsStmt = $pdo->prepare(
                "SELECT
                    COALESCE(SUM(CASE WHEN status = 'Verified' THEN amount ELSE 0 END), 0) AS verified_amount,
                    COALESCE(SUM(CASE WHEN status = 'Pending' THEN amount ELSE 0 END), 0) AS pending_amount
                 FROM rental_payment_reports
                 WHERE rental_request_id = :request_id AND payment_type = 'MonthlyRent'
                   AND due_date = :due_date"
            );
            $totalsStmt->execute(['request_id' => $requestId, 'due_date' => $dueDate]);
            $totals = $totalsStmt->fetch();
            $legacyStmt = $pdo->prepare(
                'SELECT amount FROM rental_payments
                 WHERE rental_request_id = :request_id AND due_date = :due_date'
            );
            $legacyStmt->execute(['request_id' => $requestId, 'due_date' => $dueDate]);
            $legacyAmount = (float) ($legacyStmt->fetchColumn() ?: 0);
            $balance = max(
                0,
                (float) $request['price'] - $legacyAmount
                    - (float) $totals['verified_amount']
                    - (float) $totals['pending_amount']
            );
            $downPaymentAmount = min($balance, getRentalDownPaymentAmount((float) $request['price']));
            if (
                (float) $totals['pending_amount'] > 0
                || (
                    round((float) $amount, 2) !== round($balance, 2)
                    && round((float) $amount, 2) !== round($downPaymentAmount, 2)
                )
            ) {
                $pdo->rollBack();
                return [
                    'success' => false,
                    'message' => 'Pay the full balance (' . number_format($balance, 2)
                        . ') or capped down payment (' . number_format($downPaymentAmount, 2)
                        . '). An existing payment is awaiting admin review.',
                ];
            }
            $storedDueDate = $dueDate;
        }

        $pendingStmt = $pdo->prepare(
            "SELECT checkout_url FROM rental_payment_reports
             WHERE rental_request_id = :request_id AND payment_type = :payment_type
               AND (due_date <=> :due_date) AND status = 'Pending'
               AND gateway_status = 'CheckoutCreated'
             ORDER BY id DESC LIMIT 1 FOR UPDATE"
        );
        $pendingStmt->execute([
            'request_id' => $requestId,
            'payment_type' => $paymentType,
            'due_date' => $storedDueDate,
        ]);
        $existingCheckoutUrl = $pendingStmt->fetchColumn();
        if ($existingCheckoutUrl) {
            $pdo->commit();
            return ['success' => true, 'checkout_url' => $existingCheckoutUrl];
        }

        $reference = 'RE-' . bin2hex(random_bytes(12));
        $insertStmt = $pdo->prepare(
            "INSERT INTO rental_payment_reports
                (rental_request_id, payment_type, due_date, amount, payment_method,
                 reference, gateway_status, payout_status)
             VALUES
                (:request_id, :payment_type, :due_date, :amount, 'Maya Checkout',
                 :reference, 'CreatingCheckout', 'NotReady')"
        );
        $insertStmt->execute([
            'request_id' => $requestId,
            'payment_type' => $paymentType,
            'due_date' => $storedDueDate,
            'amount' => number_format((float) $amount, 2, '.', ''),
            'reference' => $reference,
        ]);
        $reportId = (int) $pdo->lastInsertId();

        $nameParts = preg_split('/\s+/', trim((string) $request['full_name']), 2) ?: [];
        $firstName = $nameParts[0] ?? 'Renter';
        $lastName = $nameParts[1] ?? '';
        $itemName = $paymentType === 'BookingFee' ? 'Rental booking fee' : 'Monthly rent';
        $applicationUrl = $settings['application_url'];
        $payload = [
            'totalAmount' => [
                'value' => number_format((float) $amount, 2, '.', ''),
                'currency' => 'PHP',
            ],
            'buyer' => [
                'firstName' => $firstName,
                'lastName' => $lastName,
                'contact' => ['email' => $request['email']],
            ],
            'items' => [[
                'name' => $itemName,
                'quantity' => 1,
                'code' => 'RENTAL-' . $requestId,
                'description' => $request['title'],
                'amount' => ['value' => number_format((float) $amount, 2, '.', '')],
                'totalAmount' => ['value' => number_format((float) $amount, 2, '.', '')],
            ]],
            'redirectUrl' => [
                'success' => $applicationUrl . '/dashboard.php#renter-requests',
                'failure' => $applicationUrl . '/dashboard.php#renter-requests',
                'cancel' => $applicationUrl . '/dashboard.php#renter-requests',
            ],
            'requestReferenceNumber' => $reference,
            'metadata' => [
                'rentalRequestId' => (string) $requestId,
                'paymentType' => $paymentType,
            ],
        ];

        $curl = curl_init($settings['checkout_url']);
        if ($curl === false) {
            throw new RuntimeException('Maya Checkout could not be initialized.');
        }
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTPHEADER => [
                'Authorization: Basic ' . base64_encode($settings['secret_key'] . ':'),
                'Content-Type: application/json',
                'Accept: application/json',
            ],
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_THROW_ON_ERROR),
        ]);
        $responseBody = curl_exec($curl);
        $responseCode = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $curlError = curl_error($curl);
        curl_close($curl);
        if ($responseBody === false || $responseCode < 200 || $responseCode >= 300) {
            error_log('Maya Checkout request failed: HTTP ' . $responseCode . ' ' . $curlError);
            $pdo->rollBack();
            return ['success' => false, 'message' => 'Maya could not start checkout. Please try again or contact support.'];
        }

        $checkout = json_decode($responseBody, true, 512, JSON_THROW_ON_ERROR);
        $checkoutId = trim((string) ($checkout['checkoutId'] ?? $checkout['id'] ?? ''));
        $checkoutUrl = trim((string) ($checkout['redirectUrl'] ?? ''));
        if (
            $checkoutId === ''
            || filter_var($checkoutUrl, FILTER_VALIDATE_URL) === false
            || strtolower((string) parse_url($checkoutUrl, PHP_URL_SCHEME)) !== 'https'
            || !isMayaCheckoutUrl($checkoutUrl)
        ) {
            error_log('Maya Checkout returned an incomplete checkout response.');
            $pdo->rollBack();
            return ['success' => false, 'message' => 'Maya returned an invalid checkout response. Please try again later.'];
        }

        $updateStmt = $pdo->prepare(
            "UPDATE rental_payment_reports
             SET provider_checkout_id = :checkout_id, checkout_url = :checkout_url,
                 gateway_status = 'CheckoutCreated'
             WHERE id = :report_id AND gateway_status = 'CreatingCheckout'"
        );
        $updateStmt->execute([
            'checkout_id' => $checkoutId,
            'checkout_url' => $checkoutUrl,
            'report_id' => $reportId,
        ]);
        if ($updateStmt->rowCount() !== 1) {
            throw new RuntimeException('The Maya checkout could not be saved safely.');
        }
        $pdo->commit();
        return ['success' => true, 'checkout_url' => $checkoutUrl];
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}
