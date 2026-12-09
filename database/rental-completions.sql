ALTER TABLE rental_requests
    MODIFY COLUMN status ENUM(
        'Pending',
        'Awaiting Booking Fee',
        'Booking Fee Under Review',
        'Approved',
        'Completed',
        'Rejected',
        'Cancelled'
    ) NOT NULL DEFAULT 'Pending',
    ADD COLUMN completed_at TIMESTAMP NULL DEFAULT NULL;
