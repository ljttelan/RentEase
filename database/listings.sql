CREATE TABLE IF NOT EXISTS listings (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    title VARCHAR(120) NOT NULL,
    description TEXT NOT NULL,
    address VARCHAR(255) NOT NULL,
    city VARCHAR(120) NOT NULL,
    property_type ENUM('House', 'Apartment', 'Condo', 'Townhouse') NOT NULL DEFAULT 'House',
    price DECIMAL(12, 2) NOT NULL,
    bedrooms TINYINT UNSIGNED NOT NULL DEFAULT 0,
    bathrooms TINYINT UNSIGNED NOT NULL DEFAULT 0,
    floors TINYINT UNSIGNED NOT NULL DEFAULT 1,
    image_url VARCHAR(2048) DEFAULT NULL,
    submitted_by INT DEFAULT NULL,
    status ENUM('Available', 'Reserved', 'Pending', 'Rejected', 'Rented') NOT NULL DEFAULT 'Available',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY listings_status_created (status, created_at),
    KEY listings_city (city),
    KEY listings_submitted_by (submitted_by),
    CONSTRAINT listings_submitter_fk FOREIGN KEY (submitted_by)
        REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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
        'Completed',
        'Rejected',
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

CREATE TABLE IF NOT EXISTS listing_messages (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    listing_id INT UNSIGNED NOT NULL,
    sender_id INT NOT NULL,
    recipient_id INT NOT NULL,
    message TEXT NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    read_at TIMESTAMP NULL DEFAULT NULL,
    PRIMARY KEY (id),
    KEY listing_messages_thread (listing_id, sender_id, recipient_id, created_at),
    KEY listing_messages_inbox (recipient_id, read_at, created_at),
    CONSTRAINT listing_message_listing_fk FOREIGN KEY (listing_id)
        REFERENCES listings (id) ON DELETE CASCADE,
    CONSTRAINT listing_message_sender_fk FOREIGN KEY (sender_id)
        REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT listing_message_recipient_fk FOREIGN KEY (recipient_id)
        REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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

CREATE TABLE IF NOT EXISTS listing_edit_submissions (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    listing_id INT UNSIGNED NOT NULL,
    user_id INT NOT NULL,
    title VARCHAR(120) NOT NULL,
    description TEXT NOT NULL,
    address VARCHAR(255) NOT NULL,
    city VARCHAR(120) NOT NULL,
    property_type ENUM('House', 'Apartment', 'Condo', 'Townhouse') NOT NULL,
    price DECIMAL(12, 2) NOT NULL,
    bedrooms TINYINT UNSIGNED NOT NULL DEFAULT 0,
    bathrooms TINYINT UNSIGNED NOT NULL DEFAULT 0,
    floors TINYINT UNSIGNED NOT NULL DEFAULT 1,
    image_url VARCHAR(2048) DEFAULT NULL,
    status ENUM('Pending', 'Approved', 'Rejected') NOT NULL DEFAULT 'Pending',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY listing_edit_submissions_status_created (status, created_at),
    KEY listing_edit_submissions_listing_user (listing_id, user_id, id),
    CONSTRAINT listing_edit_submission_listing_fk FOREIGN KEY (listing_id)
        REFERENCES listings (id) ON DELETE CASCADE,
    CONSTRAINT listing_edit_submission_user_fk FOREIGN KEY (user_id)
        REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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

CREATE TABLE IF NOT EXISTS rental_payment_reports (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    rental_request_id INT UNSIGNED NOT NULL,
    payment_type ENUM('BookingFee', 'MonthlyRent') NOT NULL,
    due_date DATE DEFAULT NULL,
    amount DECIMAL(12, 2) NOT NULL,
    payment_method VARCHAR(40) NOT NULL,
    reference VARCHAR(120) NOT NULL,
    status ENUM('Pending', 'Verified', 'Rejected') NOT NULL DEFAULT 'Pending',
    gateway_status VARCHAR(40) NOT NULL DEFAULT 'NotStarted',
    provider_checkout_id VARCHAR(120) DEFAULT NULL,
    checkout_url VARCHAR(2048) DEFAULT NULL,
    payout_status ENUM('NotReady', 'Pending', 'PaidOut', 'NotRequired') NOT NULL DEFAULT 'NotReady',
    payout_reference VARCHAR(120) DEFAULT NULL,
    payout_recorded_at TIMESTAMP NULL DEFAULT NULL,
    payout_recorded_by INT DEFAULT NULL,
    review_note VARCHAR(500) DEFAULT NULL,
    submitted_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    reviewed_at TIMESTAMP NULL DEFAULT NULL,
    reviewed_by INT DEFAULT NULL,
    PRIMARY KEY (id),
    KEY rental_payment_reports_request_due (rental_request_id, due_date, status),
    KEY rental_payment_reports_status_submitted (status, submitted_at),
    KEY rental_payment_reports_payout (payout_status, status),
    UNIQUE KEY rental_payment_reports_checkout (provider_checkout_id),
    CONSTRAINT rental_payment_report_request_fk FOREIGN KEY (rental_request_id)
        REFERENCES rental_requests (id) ON DELETE CASCADE,
    CONSTRAINT rental_payment_report_reviewer_fk FOREIGN KEY (reviewed_by)
        REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT rental_payment_report_payout_recorder_fk FOREIGN KEY (payout_recorded_by)
        REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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
