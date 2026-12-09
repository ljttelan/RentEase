ALTER TABLE rental_payment_reports
    MODIFY COLUMN status ENUM('Pending', 'Verified', 'Rejected', 'Refunded')
        NOT NULL DEFAULT 'Pending',
    ADD COLUMN refund_reference VARCHAR(120) DEFAULT NULL AFTER payout_recorded_by,
    ADD COLUMN refund_note VARCHAR(500) DEFAULT NULL AFTER refund_reference,
    ADD COLUMN refunded_at TIMESTAMP NULL DEFAULT NULL AFTER refund_note,
    ADD COLUMN refunded_by INT DEFAULT NULL AFTER refunded_at,
    ADD KEY rental_payment_report_refund_recorder_fk (refunded_by),
    ADD CONSTRAINT rental_payment_report_refund_recorder_fk
        FOREIGN KEY (refunded_by) REFERENCES users (id) ON DELETE SET NULL;
