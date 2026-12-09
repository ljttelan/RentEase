CREATE TABLE IF NOT EXISTS rental_payments (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    rental_request_id INT UNSIGNED NOT NULL,
    due_date DATE NOT NULL,
    amount DECIMAL(12, 2) NOT NULL,
    paid_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    recorded_by INT DEFAULT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY rental_payments_request_due (rental_request_id, due_date),
    KEY rental_payments_due_date (due_date),
    CONSTRAINT rental_payment_request_fk FOREIGN KEY (rental_request_id)
        REFERENCES rental_requests (id) ON DELETE CASCADE,
    CONSTRAINT rental_payment_recorder_fk FOREIGN KEY (recorded_by)
        REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE listings
    MODIFY COLUMN status ENUM('Available', 'Reserved', 'Pending', 'Rejected', 'Rented')
    NOT NULL DEFAULT 'Available';

ALTER TABLE rental_requests
    MODIFY COLUMN status ENUM(
        'Pending',
        'Awaiting Booking Fee',
        'Booking Fee Under Review',
        'Approved',
        'Rejected',
        'Cancelled'
    ) NOT NULL DEFAULT 'Pending';

CREATE TABLE IF NOT EXISTS rental_payment_reports (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    rental_request_id INT UNSIGNED NOT NULL,
    payment_type ENUM('BookingFee', 'MonthlyRent') NOT NULL,
    due_date DATE DEFAULT NULL,
    amount DECIMAL(12, 2) NOT NULL,
    payment_method VARCHAR(40) NOT NULL,
    reference VARCHAR(120) NOT NULL,
    status ENUM('Pending', 'Verified', 'Rejected', 'Refunded') NOT NULL DEFAULT 'Pending',
    gateway_status VARCHAR(40) NOT NULL DEFAULT 'NotStarted',
    provider_checkout_id VARCHAR(120) DEFAULT NULL,
    checkout_url VARCHAR(2048) DEFAULT NULL,
    payout_status ENUM('NotReady', 'Pending', 'PaidOut', 'NotRequired')
        NOT NULL DEFAULT 'NotReady',
    payout_reference VARCHAR(120) DEFAULT NULL,
    payout_recorded_at TIMESTAMP NULL DEFAULT NULL,
    payout_recorded_by INT DEFAULT NULL,
    refund_reference VARCHAR(120) DEFAULT NULL,
    refund_note VARCHAR(500) DEFAULT NULL,
    refunded_at TIMESTAMP NULL DEFAULT NULL,
    refunded_by INT DEFAULT NULL,
    refund_request_status ENUM('None', 'Pending', 'Approved', 'Rejected')
        NOT NULL DEFAULT 'None',
    refund_request_note VARCHAR(500) DEFAULT NULL,
    refund_requested_at TIMESTAMP NULL DEFAULT NULL,
    refund_request_reviewed_at TIMESTAMP NULL DEFAULT NULL,
    refund_request_reviewed_by INT DEFAULT NULL,
    refund_request_admin_note VARCHAR(500) DEFAULT NULL,
    refund_admin_override TINYINT(1) NOT NULL DEFAULT 0,
    review_note VARCHAR(500) DEFAULT NULL,
    submitted_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    reviewed_at TIMESTAMP NULL DEFAULT NULL,
    reviewed_by INT DEFAULT NULL,
    PRIMARY KEY (id),
    KEY rental_payment_reports_request_due (rental_request_id, due_date, status),
    KEY rental_payment_reports_status_submitted (status, submitted_at),
    KEY rental_payment_reports_payout (payout_status, status),
    KEY rental_payment_report_refund_recorder_fk (refunded_by),
    KEY rental_payment_report_refund_request_status (refund_request_status, refund_requested_at),
    KEY rental_payment_report_refund_request_reviewer_fk (refund_request_reviewed_by),
    UNIQUE KEY rental_payment_reports_checkout (provider_checkout_id),
    CONSTRAINT rental_payment_report_request_fk FOREIGN KEY (rental_request_id)
        REFERENCES rental_requests (id) ON DELETE CASCADE,
    CONSTRAINT rental_payment_report_reviewer_fk FOREIGN KEY (reviewed_by)
        REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT rental_payment_report_payout_recorder_fk FOREIGN KEY (payout_recorded_by)
        REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT rental_payment_report_refund_recorder_fk FOREIGN KEY (refunded_by)
        REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT rental_payment_report_refund_request_reviewer_fk
        FOREIGN KEY (refund_request_reviewed_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS rental_booking_fee_submissions (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    rental_request_id INT UNSIGNED NOT NULL,
    amount DECIMAL(12, 2) NOT NULL,
    payment_method VARCHAR(40) NOT NULL,
    status ENUM(
        'PendingAdminReview',
        'PendingOwnerReview',
        'ApprovedWaitingForRent',
        'RentBalanceRequested',
        'RejectedByAdmin'
    ) NOT NULL DEFAULT 'PendingAdminReview',
    submitted_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    reviewed_at TIMESTAMP NULL DEFAULT NULL,
    reviewed_by INT DEFAULT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY rental_booking_fee_submission_request (rental_request_id),
    KEY rental_booking_fee_submission_status (status, submitted_at),
    CONSTRAINT rental_booking_fee_submission_request_fk FOREIGN KEY (rental_request_id)
        REFERENCES rental_requests (id) ON DELETE CASCADE,
    CONSTRAINT rental_booking_fee_submission_reviewer_fk FOREIGN KEY (reviewed_by)
        REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS rental_payment_reminders (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    rental_request_id INT UNSIGNED NOT NULL,
    due_date DATE NOT NULL,
    sent_by INT DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY rental_payment_reminder_period (rental_request_id, due_date, created_at),
    KEY rental_payment_reminder_sender (sent_by),
    CONSTRAINT rental_payment_reminder_request_fk FOREIGN KEY (rental_request_id)
        REFERENCES rental_requests (id) ON DELETE CASCADE,
    CONSTRAINT rental_payment_reminder_sender_fk FOREIGN KEY (sent_by)
        REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
