CREATE TABLE IF NOT EXISTS owner_applications (
    user_id INT NOT NULL,
    government_id_file VARCHAR(64) DEFAULT NULL,
    ownership_proof_file VARCHAR(64) DEFAULT NULL,
    status ENUM('Pending', 'Approved', 'Rejected') NOT NULL DEFAULT 'Pending',
    admin_note VARCHAR(1000) DEFAULT NULL,
    submitted_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    reviewed_at TIMESTAMP NULL DEFAULT NULL,
    reviewed_by INT DEFAULT NULL,
    PRIMARY KEY (user_id),
    KEY owner_applications_status_submitted (status, submitted_at),
    CONSTRAINT owner_applications_user_fk FOREIGN KEY (user_id)
        REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT owner_applications_reviewer_fk FOREIGN KEY (reviewed_by)
        REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
