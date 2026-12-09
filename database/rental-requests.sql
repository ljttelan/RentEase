CREATE TABLE IF NOT EXISTS rental_requests (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    listing_id INT UNSIGNED NOT NULL,
    user_id INT NOT NULL,
    check_in_date DATE DEFAULT NULL,
    check_out_date DATE DEFAULT NULL,
    message TEXT DEFAULT NULL,
    status ENUM(
        'Pending',
        'Awaiting Booking Fee',
        'Booking Fee Under Review',
        'Approved',
        'Rejected',
        'Completed',
        'Cancelled'
    ) NOT NULL DEFAULT 'Pending',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    completed_at TIMESTAMP NULL DEFAULT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY rental_request_listing_user (listing_id, user_id),
    KEY rental_requests_status_created (status, created_at),
    CONSTRAINT rental_request_listing_fk FOREIGN KEY (listing_id)
        REFERENCES listings (id) ON DELETE CASCADE,
    CONSTRAINT rental_request_user_fk FOREIGN KEY (user_id)
        REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE listings
    MODIFY COLUMN status ENUM('Available', 'Reserved', 'Pending', 'Rejected', 'Rented') NOT NULL DEFAULT 'Available';
