<?php

function rentalRatingCsrfToken(): string
{
    if (empty($_SESSION['rental_rating_csrf'])) {
        $_SESSION['rental_rating_csrf'] = bin2hex(random_bytes(32));
    }

    return (string) $_SESSION['rental_rating_csrf'];
}

function rentalRatingStars(float $rating): string
{
    $boundedRating = max(0, min(5, $rating));
    $filledStars = (int) round($boundedRating);
    $label = number_format($boundedRating, 1, '.', '');
    $stars = '<span class="rental-rating-stars" role="img" aria-label="Rated '
        . $label . ' out of 5">';
    for ($star = 1; $star <= 5; $star++) {
        $stars .= '<i class="fa-' . ($star <= $filledStars ? 'solid' : 'regular')
            . ' fa-star" aria-hidden="true"></i>';
    }

    return $stars . '</span>';
}

function submitRentalRating(
    PDO $pdo,
    int $requestId,
    int $reviewerId,
    int $rating,
    string $comment
): array {
    if ($requestId < 1 || $rating < 1 || $rating > 5 || mb_strlen($comment) > 1000) {
        return ['success' => false, 'message' => 'Choose a rating from 1 to 5 stars and keep comments under 1,000 characters.'];
    }

    $pdo->beginTransaction();
    try {
        $rentalStmt = $pdo->prepare(
            'SELECT rental_requests.id, rental_requests.listing_id, rental_requests.user_id AS renter_id,
                    rental_requests.status, rental_requests.check_out_date, listings.submitted_by AS owner_id
             FROM rental_requests
             INNER JOIN listings ON listings.id = rental_requests.listing_id
             WHERE rental_requests.id = :request_id
             LIMIT 1 FOR UPDATE'
        );
        $rentalStmt->execute(['request_id' => $requestId]);
        $rental = $rentalStmt->fetch();
        if (
            !$rental
            || (
                $rental['status'] !== 'Completed'
                && (
                    $rental['status'] !== 'Approved'
                    || !$rental['check_out_date']
                    || $rental['check_out_date'] > (new DateTimeImmutable('today'))->format('Y-m-d')
                )
            )
        ) {
            $pdo->rollBack();
            return ['success' => false, 'message' => 'Ratings are available after a rental has ended.'];
        }

        if ($reviewerId === (int) $rental['renter_id']) {
            $reviewType = 'Home';
            $revieweeId = $rental['owner_id'] === null ? null : (int) $rental['owner_id'];
        } elseif ($rental['owner_id'] !== null && $reviewerId === (int) $rental['owner_id']) {
            $reviewType = 'Renter';
            $revieweeId = (int) $rental['renter_id'];
        } else {
            $pdo->rollBack();
            return ['success' => false, 'message' => 'You are not a participant in this rental.'];
        }

        $existingRating = $pdo->prepare(
            'SELECT id FROM rental_ratings
             WHERE rental_request_id = :request_id AND reviewer_id = :reviewer_id
             LIMIT 1'
        );
        $existingRating->execute([
            'request_id' => $requestId,
            'reviewer_id' => $reviewerId,
        ]);
        if ($existingRating->fetch()) {
            $pdo->rollBack();
            return ['success' => false, 'message' => 'You have already rated this rental.'];
        }

        $createRating = $pdo->prepare(
            'INSERT INTO rental_ratings
                (rental_request_id, listing_id, reviewer_id, reviewee_id, review_type, rating, comment)
             VALUES
                (:request_id, :listing_id, :reviewer_id, :reviewee_id, :review_type, :rating, :comment)'
        );
        $createRating->execute([
            'request_id' => $requestId,
            'listing_id' => (int) $rental['listing_id'],
            'reviewer_id' => $reviewerId,
            'reviewee_id' => $revieweeId,
            'review_type' => $reviewType,
            'rating' => $rating,
            'comment' => $comment !== '' ? $comment : null,
        ]);
        $pdo->commit();

        return ['success' => true, 'message' => 'Your rating has been submitted.'];
    } catch (PDOException $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if (
            $exception->getCode() === '23000'
            && isset($exception->errorInfo[1])
            && (int) $exception->errorInfo[1] === 1062
        ) {
            return ['success' => false, 'message' => 'You have already rated this rental.'];
        }

        throw $exception;
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}
