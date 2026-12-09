ALTER TABLE rental_requests
    MODIFY COLUMN status ENUM(
        'Pending',
        'Awaiting Booking Fee',
        'Booking Fee Under Review',
        'Approved',
        'Rejected',
        'Cancelled'
    ) NOT NULL DEFAULT 'Pending';

UPDATE listings
INNER JOIN rental_requests ON rental_requests.listing_id = listings.id
LEFT JOIN rental_booking_fee_submissions
    ON rental_booking_fee_submissions.rental_request_id = rental_requests.id
SET listings.status = 'Available'
WHERE listings.status = 'Reserved'
  AND rental_requests.status = 'Awaiting Booking Fee'
  AND (
      rental_booking_fee_submissions.id IS NULL
      OR rental_booking_fee_submissions.status = 'RejectedByAdmin'
  );
