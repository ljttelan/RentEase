ALTER TABLE rental_payment_reports
    ADD COLUMN gateway_status VARCHAR(40) NOT NULL DEFAULT 'NotStarted' AFTER status,
    ADD COLUMN provider_checkout_id VARCHAR(120) DEFAULT NULL AFTER gateway_status,
    ADD COLUMN checkout_url VARCHAR(2048) DEFAULT NULL AFTER provider_checkout_id,
    ADD COLUMN payout_status ENUM('NotReady', 'Pending', 'PaidOut', 'NotRequired')
        NOT NULL DEFAULT 'NotReady' AFTER checkout_url,
    ADD COLUMN payout_reference VARCHAR(120) DEFAULT NULL AFTER payout_status,
    ADD COLUMN payout_recorded_at TIMESTAMP NULL DEFAULT NULL AFTER payout_reference,
    ADD COLUMN payout_recorded_by INT DEFAULT NULL AFTER payout_recorded_at,
    ADD KEY rental_payment_reports_payout (payout_status, status),
    ADD UNIQUE KEY rental_payment_reports_checkout (provider_checkout_id),
    ADD CONSTRAINT rental_payment_report_payout_recorder_fk FOREIGN KEY (payout_recorded_by)
        REFERENCES users (id) ON DELETE SET NULL;
