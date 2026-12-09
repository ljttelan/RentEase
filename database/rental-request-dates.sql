ALTER TABLE rental_requests
    ADD COLUMN check_in_date DATE DEFAULT NULL AFTER user_id,
    ADD COLUMN check_out_date DATE DEFAULT NULL AFTER check_in_date;
