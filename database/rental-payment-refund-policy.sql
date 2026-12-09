ALTER TABLE rental_payment_reports
    ADD COLUMN refund_request_status ENUM('None', 'Pending', 'Approved', 'Rejected')
        NOT NULL DEFAULT 'None' AFTER refunded_by,
    ADD COLUMN refund_request_note VARCHAR(500) DEFAULT NULL AFTER refund_request_status,
    ADD COLUMN refund_requested_at TIMESTAMP NULL DEFAULT NULL AFTER refund_request_note,
    ADD COLUMN refund_request_reviewed_at TIMESTAMP NULL DEFAULT NULL AFTER refund_requested_at,
    ADD COLUMN refund_request_reviewed_by INT DEFAULT NULL AFTER refund_request_reviewed_at,
    ADD COLUMN refund_request_admin_note VARCHAR(500) DEFAULT NULL AFTER refund_request_reviewed_by,
    ADD COLUMN refund_admin_override TINYINT(1) NOT NULL DEFAULT 0 AFTER refund_request_admin_note,
    ADD KEY rental_payment_report_refund_request_status (refund_request_status, refund_requested_at),
    ADD KEY rental_payment_report_refund_request_reviewer_fk (refund_request_reviewed_by),
    ADD CONSTRAINT rental_payment_report_refund_request_reviewer_fk
        FOREIGN KEY (refund_request_reviewed_by) REFERENCES users (id) ON DELETE SET NULL;
