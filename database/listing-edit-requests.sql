CREATE TABLE IF NOT EXISTS listing_edit_requests (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    listing_id INT UNSIGNED NOT NULL,
    user_id INT NOT NULL,
    message TEXT NOT NULL,
    status ENUM('Pending', 'Reviewed') NOT NULL DEFAULT 'Pending',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY listing_edit_requests_status_created (status, created_at),
    KEY listing_edit_requests_listing_user (listing_id, user_id, id),
    CONSTRAINT listing_edit_request_listing_fk FOREIGN KEY (listing_id)
        REFERENCES listings (id) ON DELETE CASCADE,
    CONSTRAINT listing_edit_request_user_fk FOREIGN KEY (user_id)
        REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
