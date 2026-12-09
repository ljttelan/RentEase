CREATE TABLE IF NOT EXISTS rental_rating_notification_views (
    rental_request_id INT UNSIGNED NOT NULL,
    user_id INT NOT NULL,
    seen_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (rental_request_id, user_id),
    CONSTRAINT rental_rating_notification_request_fk
        FOREIGN KEY (rental_request_id) REFERENCES rental_requests (id) ON DELETE CASCADE,
    CONSTRAINT rental_rating_notification_user_fk
        FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
