ALTER TABLE listings
    ADD COLUMN image_url VARCHAR(2048) DEFAULT NULL AFTER bathrooms,
    ADD COLUMN submitted_by INT DEFAULT NULL AFTER image_url,
    MODIFY COLUMN status ENUM('Available', 'Reserved', 'Pending', 'Rejected', 'Rented') NOT NULL DEFAULT 'Available',
    ADD KEY listings_submitted_by (submitted_by),
    ADD CONSTRAINT listings_submitter_fk FOREIGN KEY (submitted_by)
        REFERENCES users (id) ON DELETE SET NULL;
