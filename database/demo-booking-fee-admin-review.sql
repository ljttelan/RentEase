ALTER TABLE rental_booking_fee_submissions
    MODIFY COLUMN status ENUM(
        'PendingAdminReview',
        'PendingOwnerReview',
        'ApprovedWaitingForRent',
        'RentBalanceRequested',
        'RejectedByAdmin'
    ) NOT NULL DEFAULT 'PendingAdminReview';

UPDATE rental_booking_fee_submissions
SET status = 'PendingAdminReview'
WHERE status = 'PendingOwnerReview'
  AND reviewed_at IS NULL;
