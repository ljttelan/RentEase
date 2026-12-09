CREATE TABLE IF NOT EXISTS rental_ratings (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    rental_request_id INT UNSIGNED NOT NULL,
    listing_id INT UNSIGNED NOT NULL,
    reviewer_id INT NOT NULL,
    reviewee_id INT DEFAULT NULL,
    review_type ENUM('Home', 'Renter') NOT NULL,
    rating TINYINT UNSIGNED NOT NULL,
    comment VARCHAR(1000) DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY rental_ratings_request_reviewer (rental_request_id, reviewer_id),
    KEY rental_ratings_listing_type (listing_id, review_type, created_at),
    KEY rental_ratings_reviewee_type (reviewee_id, review_type, created_at),
    CONSTRAINT rental_rating_request_fk FOREIGN KEY (rental_request_id)
        REFERENCES rental_requests (id) ON DELETE CASCADE,
    CONSTRAINT rental_rating_listing_fk FOREIGN KEY (listing_id)
        REFERENCES listings (id) ON DELETE CASCADE,
    CONSTRAINT rental_rating_reviewer_fk FOREIGN KEY (reviewer_id)
        REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT rental_rating_reviewee_fk FOREIGN KEY (reviewee_id)
        REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT rental_rating_value_check CHECK (rating BETWEEN 1 AND 5)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
