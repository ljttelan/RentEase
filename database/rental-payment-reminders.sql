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
