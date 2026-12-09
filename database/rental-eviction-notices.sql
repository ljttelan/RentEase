CREATE TABLE IF NOT EXISTS rental_eviction_notices (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    rental_request_id INT UNSIGNED NOT NULL,
    owner_id INT DEFAULT NULL,
    effective_date DATE NOT NULL,
    reason VARCHAR(1000) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY rental_eviction_notice_request (rental_request_id),
    KEY rental_eviction_notice_owner (owner_id),
    CONSTRAINT rental_eviction_notice_request_fk FOREIGN KEY (rental_request_id)
        REFERENCES rental_requests (id) ON DELETE CASCADE,
    CONSTRAINT rental_eviction_notice_owner_fk FOREIGN KEY (owner_id)
        REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
