<?php
$savedHomesStmt = $pdo->prepare(
    "SELECT listings.id, listings.title, listings.address, listings.city,
            listings.property_type, listings.price, listings.image_url,
            listings.status, listings.submitted_by
     FROM listing_bookmarks
     INNER JOIN listings ON listings.id = listing_bookmarks.listing_id
     LEFT JOIN users AS owners ON owners.id = listings.submitted_by
     WHERE listing_bookmarks.user_id = :user_id
       AND listings.status IN ('Available', 'Reserved', 'Rented')
       AND (listings.submitted_by IS NULL OR owners.status = 'active')
     ORDER BY listing_bookmarks.created_at DESC, listings.id DESC"
);
$savedHomesStmt->execute(['user_id' => (int) $_SESSION['user_id']]);
$savedHomes = $savedHomesStmt->fetchAll();
if (empty($_SESSION['listing_bookmark_csrf'])) {
    $_SESSION['listing_bookmark_csrf'] = bin2hex(random_bytes(32));
}
?>
<section class="my-submissions-panel owner-dashboard-panel saved-homes-panel" id="<?php echo $escape($savedHomesPanelId); ?>" role="tabpanel" tabindex="0" aria-labelledby="<?php echo $escape($savedHomesPanelTabId); ?>" data-owner-panel="<?php echo $escape($savedHomesPanelId); ?>">
    <div class="panel-heading">
        <div>
            <h2>Saved homes</h2>
            <p>Your bookmarked places to revisit.</p>
        </div>
        <a class="listing-submit-back" href="index.php#homes">
            <i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i> Explore homes
        </a>
    </div>
    <?php if (!$savedHomes): ?>
        <div class="empty-listings">
            <span><i class="fa-regular fa-bookmark" aria-hidden="true"></i></span>
            <h3>No saved homes yet</h3>
            <p>Browse homes and select the bookmark icon to save one here.</p>
            <a class="dashboard-primary-button" href="index.php#homes">Explore homes</a>
        </div>
    <?php else: ?>
        <div class="home-property-grid saved-homes-grid">
            <?php foreach ($savedHomes as $savedHome): ?>
                <article class="home-property-card saved-home-card">
                    <a
                        class="saved-home-card-link"
                        href="listing.php?id=<?php echo (int) $savedHome['id']; ?>"
                        aria-label="View listing: <?php echo $escape($savedHome['title']); ?>"
                    >
                        <span class="visually-hidden">View listing: <?php echo $escape($savedHome['title']); ?></span>
                    </a>
                    <?php if (!empty($savedHome['image_url'])): ?>
                        <img
                            class="home-property-image"
                            src="<?php echo $escape($savedHome['image_url']); ?>"
                            alt="<?php echo $escape($savedHome['title']); ?>"
                            loading="lazy"
                            decoding="async"
                            referrerpolicy="no-referrer"
                        >
                    <?php else: ?>
                        <div class="home-property-image home-property-placeholder" aria-hidden="true">
                            <i class="fa-solid fa-house"></i>
                        </div>
                    <?php endif; ?>
                    <div class="home-property-details">
                        <div class="home-property-heading">
                            <span class="home-property-type"><?php echo $escape($savedHome['property_type']); ?></span>
                            <span class="home-available-badge<?php echo $savedHome['status'] === 'Available' ? '' : ' home-available-badge--rented'; ?>">
                                <?php echo $escape($savedHome['status']); ?>
                            </span>
                        </div>
                        <h3><?php echo $escape($savedHome['title']); ?></h3>
                        <p class="home-property-location">
                            <i class="fa-solid fa-location-dot" aria-hidden="true"></i>
                            <?php echo $escape($savedHome['address'] . ', ' . $savedHome['city']); ?>
                        </p>
                        <div class="home-property-bottom">
                            <span><small>Monthly rent</small><strong><?php echo number_format((float) $savedHome['price'], 2); ?></strong></span>
                            <?php if ($savedHome['status'] === 'Rented'): ?>
                                <span class="home-rent-link home-rent-link--rented">Currently rented</span>
                            <?php endif; ?>
                        </div>
                        <button
                            class="listing-bookmark-button listing-bookmark-button--saved-home"
                            type="button"
                            data-listing-bookmark
                            data-listing-id="<?php echo (int) $savedHome['id']; ?>"
                            data-listing-title="<?php echo $escape($savedHome['title']); ?>"
                            data-bookmarked="true"
                            data-csrf-token="<?php echo $escape($_SESSION['listing_bookmark_csrf']); ?>"
                            aria-pressed="true"
                            aria-label="Remove bookmark for <?php echo $escape($savedHome['title']); ?>"
                        >
                            <i class="fa-solid fa-bookmark" aria-hidden="true"></i>
                            <span data-bookmark-label>Remove bookmark</span>
                        </button>
                        <span class="listing-bookmark-feedback" data-bookmark-feedback role="status" hidden></span>
                    </div>
                </article>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</section>
