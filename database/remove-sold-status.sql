USE hearthsocial_db;

UPDATE listings
SET status = 'Pending'
WHERE status = 'Sold';

ALTER TABLE listings
    MODIFY COLUMN status ENUM('Available', 'Reserved', 'Pending', 'Rejected', 'Rented') NOT NULL DEFAULT 'Available';
