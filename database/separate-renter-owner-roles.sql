ALTER TABLE users
    MODIFY COLUMN role VARCHAR(50) NULL;

UPDATE users AS account
LEFT JOIN listings
    ON listings.submitted_by = account.id
SET account.role = CASE
    WHEN LOWER(TRIM(account.role)) = 'property owner' THEN 'Property owner'
    WHEN listings.id IS NOT NULL THEN 'Property owner'
    ELSE 'Renter'
END
WHERE account.role IS NULL
   OR LOWER(TRIM(account.role)) NOT IN (
       'admin',
       'curator admin',
       'senior curator admin',
       'renter',
       'property owner'
   );

ALTER TABLE users
    MODIFY COLUMN role VARCHAR(50) NOT NULL DEFAULT 'Renter';
