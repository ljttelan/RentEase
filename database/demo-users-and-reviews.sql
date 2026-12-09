-- Idempotent demo seed for existing installations with the demo listings and rating tables.
-- Added demo renter accounts use the password RentEaseDemo!2026.

START TRANSACTION;

INSERT INTO users (email, password_hash, full_name, role, status, created_at)
SELECT demo_users.email,
       '$2y$10$1e0.DpkTRDA0ONFbZI/uYOSLxO1z.Olq22XAVGZTY7hiIWB4k16cK',
       demo_users.full_name,
       'Renter',
       'active',
       '2026-12-04 00:00:00'
FROM (
    SELECT 'renter3@rentease.example.com' AS email, 'Luca Flores' AS full_name
    UNION ALL SELECT 'renter4@rentease.example.com', 'Priya Dela Cruz'
    UNION ALL SELECT 'renter5@rentease.example.com', 'Diego Ramos'
    UNION ALL SELECT 'renter6@rentease.example.com', 'Chloe Garcia'
) AS demo_users
WHERE NOT EXISTS (
    SELECT 1 FROM users WHERE users.email = demo_users.email
);

INSERT INTO rental_requests
    (listing_id, user_id, message, status, created_at, updated_at, check_in_date, check_out_date, completed_at)
SELECT listings.id,
       renters.id,
       'RentEase demo review seed',
       'Completed',
       '2026-05-01 12:00:00',
       '2026-06-02 12:00:00',
       '2026-04-01',
       '2026-06-01',
       '2026-06-02 12:00:00'
FROM (
    SELECT 'Mahogany Street Studio' AS listing_title, 'renter3@rentease.example.com' AS renter_email
    UNION ALL SELECT 'Mahogany Street Studio', 'renter4@rentease.example.com'
    UNION ALL SELECT 'Sunlit Garden Apartment', 'renter3@rentease.example.com'
    UNION ALL SELECT 'Sunlit Garden Apartment', 'renter5@rentease.example.com'
    UNION ALL SELECT 'Casa Verde Townhouse', 'renter4@rentease.example.com'
    UNION ALL SELECT 'Casa Verde Townhouse', 'renter6@rentease.example.com'
    UNION ALL SELECT 'Quiet Hillside Home', 'renter5@rentease.example.com'
    UNION ALL SELECT 'Quiet Hillside Home', 'renter6@rentease.example.com'
) AS demo_rentals
INNER JOIN listings ON listings.title = demo_rentals.listing_title
INNER JOIN users AS renters ON renters.email = demo_rentals.renter_email
WHERE NOT EXISTS (
    SELECT 1
    FROM rental_requests
    WHERE rental_requests.listing_id = listings.id
      AND rental_requests.user_id = renters.id
);

INSERT INTO rental_ratings
    (rental_request_id, listing_id, reviewer_id, reviewee_id, review_type, rating, comment, created_at)
SELECT rental_requests.id,
       listings.id,
       renters.id,
       listings.submitted_by,
       'Home',
       demo_reviews.rating,
       demo_reviews.comment,
       '2026-06-02 12:00:00'
FROM (
    SELECT 'Mahogany Street Studio' AS listing_title, 'renter3@rentease.example.com' AS renter_email, 5 AS rating,
           'Bright, comfortable studio and an easy commute. Check-in was smooth.' AS comment
    UNION ALL SELECT 'Mahogany Street Studio', 'renter4@rentease.example.com', 4,
           'A well-kept furnished space close to transit and shops.'
    UNION ALL SELECT 'Sunlit Garden Apartment', 'renter3@rentease.example.com', 5,
           'Leafy views and a quiet workspace made this a lovely stay.'
    UNION ALL SELECT 'Sunlit Garden Apartment', 'renter5@rentease.example.com', 5,
           'Spacious living area and a peaceful neighborhood.'
    UNION ALL SELECT 'Casa Verde Townhouse', 'renter4@rentease.example.com', 5,
           'Loved the open kitchen and private outdoor space.'
    UNION ALL SELECT 'Casa Verde Townhouse', 'renter6@rentease.example.com', 4,
           'Comfortable townhouse with plenty of room for our stay.'
    UNION ALL SELECT 'Quiet Hillside Home', 'renter5@rentease.example.com', 4,
           'Bright rooms and a restful garden setting.'
    UNION ALL SELECT 'Quiet Hillside Home', 'renter6@rentease.example.com', 5,
           'A peaceful home with generous space and thoughtful details.'
) AS demo_reviews
INNER JOIN listings ON listings.title = demo_reviews.listing_title
INNER JOIN users AS renters ON renters.email = demo_reviews.renter_email
INNER JOIN rental_requests
    ON rental_requests.listing_id = listings.id
   AND rental_requests.user_id = renters.id
   AND rental_requests.status = 'Completed'
   AND rental_requests.message = 'RentEase demo review seed'
WHERE NOT EXISTS (
    SELECT 1
    FROM rental_ratings
    WHERE rental_ratings.rental_request_id = rental_requests.id
      AND rental_ratings.reviewer_id = renters.id
);

INSERT INTO rental_ratings
    (rental_request_id, listing_id, reviewer_id, reviewee_id, review_type, rating, comment, created_at)
SELECT rental_requests.id,
       listings.id,
       owners.id,
       renters.id,
       'Renter',
       demo_reviews.rating,
       demo_reviews.comment,
       '2026-06-02 12:00:00'
FROM (
    SELECT 'Mahogany Street Studio' AS listing_title, 'renter3@rentease.example.com' AS renter_email, 5 AS rating,
           'Clear communication and a considerate guest who left the home tidy.' AS comment
    UNION ALL SELECT 'Mahogany Street Studio', 'renter4@rentease.example.com', 5,
           'A respectful renter and easy to coordinate with.'
    UNION ALL SELECT 'Sunlit Garden Apartment', 'renter3@rentease.example.com', 5,
           'Reliable, thoughtful, and welcome back any time.'
    UNION ALL SELECT 'Sunlit Garden Apartment', 'renter5@rentease.example.com', 5,
           'Friendly communication and took great care of the apartment.'
    UNION ALL SELECT 'Casa Verde Townhouse', 'renter4@rentease.example.com', 5,
           'A responsible guest who followed the house guidelines.'
    UNION ALL SELECT 'Casa Verde Townhouse', 'renter6@rentease.example.com', 5,
           'Easy to communicate with and left the home in good condition.'
    UNION ALL SELECT 'Quiet Hillside Home', 'renter5@rentease.example.com', 5,
           'A considerate renter who kept everything in excellent shape.'
    UNION ALL SELECT 'Quiet Hillside Home', 'renter6@rentease.example.com', 5,
           'Great communication throughout the stay.'
) AS demo_reviews
INNER JOIN listings ON listings.title = demo_reviews.listing_title
INNER JOIN users AS renters ON renters.email = demo_reviews.renter_email
INNER JOIN users AS owners ON owners.id = listings.submitted_by
INNER JOIN rental_requests
    ON rental_requests.listing_id = listings.id
   AND rental_requests.user_id = renters.id
   AND rental_requests.status = 'Completed'
   AND rental_requests.message = 'RentEase demo review seed'
WHERE NOT EXISTS (
    SELECT 1
    FROM rental_ratings
    WHERE rental_ratings.rental_request_id = rental_requests.id
      AND rental_ratings.reviewer_id = owners.id
);

COMMIT;
