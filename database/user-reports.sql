CREATE TABLE IF NOT EXISTS user_reports (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    reporter_id INT DEFAULT NULL,
    reported_user_id INT NOT NULL,
    listing_id INT UNSIGNED DEFAULT NULL,
    reason VARCHAR(80) NOT NULL,
    details TEXT NOT NULL,
    status ENUM('Pending', 'Upheld', 'Dismissed') NOT NULL DEFAULT 'Pending',
    review_note VARCHAR(500) DEFAULT NULL,
    reviewed_by INT DEFAULT NULL,
    reviewed_at TIMESTAMP NULL DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY user_reports_status_created (status, created_at),
    KEY user_reports_reported_status (reported_user_id, status, created_at),
    KEY user_reports_reporter_target_listing (reporter_id, reported_user_id, listing_id),
    CONSTRAINT user_reports_reporter_fk FOREIGN KEY (reporter_id)
        REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT user_reports_reported_user_fk FOREIGN KEY (reported_user_id)
        REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT user_reports_listing_fk FOREIGN KEY (listing_id)
        REFERENCES listings (id) ON DELETE SET NULL,
    CONSTRAINT user_reports_reviewer_fk FOREIGN KEY (reviewed_by)
        REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
