<?php
session_start();
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/auth.php';

if (
    isset($_SESSION['user_id'])
    && isAdminRole((string) ($_SESSION['user_role'] ?? ''))
) {
    header('Location: dashboard.php');
    exit();
}

$pdo = getDBConnection();
$isPropertyOwner = isset($_SESSION['user_id'])
    && isPropertyOwnerRole((string) ($_SESSION['user_role'] ?? ''));
$canBookmarkHomes = isset($_SESSION['user_id'])
    && (isRenterRole((string) ($_SESSION['user_role'] ?? '')) || $isPropertyOwner);
$bookmarkedListingIds = [];
if ($canBookmarkHomes) {
    if (empty($_SESSION['listing_bookmark_csrf'])) {
        $_SESSION['listing_bookmark_csrf'] = bin2hex(random_bytes(32));
    }
    $bookmarksStmt = $pdo->prepare(
        'SELECT listing_id FROM listing_bookmarks WHERE user_id = :user_id'
    );
    $bookmarksStmt->execute(['user_id' => (int) $_SESSION['user_id']]);
    $bookmarkedListingIds = array_fill_keys(
        array_map('intval', $bookmarksStmt->fetchAll(PDO::FETCH_COLUMN)),
        true
    );
}
$search = trim((string) ($_GET['q'] ?? ''));
$category = trim((string) ($_GET['category'] ?? ''));
$normalizeMinimumFilter = static function ($input): ?int {
    if (!is_scalar($input) || (string) $input === '') {
        return null;
    }
    $value = filter_var((string) $input, FILTER_VALIDATE_INT);
    return $value === false || $value < 1 || $value > 255 ? null : $value;
};
$minimumBedrooms = $normalizeMinimumFilter($_GET['min_bedrooms'] ?? '');
$minimumBathrooms = $normalizeMinimumFilter($_GET['min_bathrooms'] ?? '');
$minimumFloors = $normalizeMinimumFilter($_GET['min_floors'] ?? '');
$propertyTypes = ['House', 'Apartment', 'Condo', 'Townhouse'];
$hasSearchFilters = $search !== '' || $category !== ''
    || $minimumBedrooms !== null || $minimumBathrooms !== null || $minimumFloors !== null;
$listingSql = "SELECT listings.id, listings.title, listings.description, listings.address,
                      listings.city, listings.property_type, listings.price,
                      listings.bedrooms, listings.bathrooms, listings.floors,
                      listings.image_url, listings.status,
                      listings.submitted_by,
                      CASE WHEN listings.status = 'Rented' THEN (
                          SELECT rental_requests.check_out_date
                          FROM rental_requests
                          WHERE rental_requests.listing_id = listings.id
                            AND rental_requests.status = 'Approved'
                          ORDER BY rental_requests.id DESC
                          LIMIT 1
                      ) ELSE NULL END AS expected_available_date
               FROM listings
               LEFT JOIN users ON users.id = listings.submitted_by
               WHERE listings.status IN ('Available', 'Rented')
                 AND (listings.submitted_by IS NULL OR users.status = 'active')";
$listingParams = [];
if ($search !== '') {
    $listingSql .= ' AND (listings.title LIKE :title_search OR listings.city LIKE :city_search OR listings.address LIKE :address_search OR listings.property_type LIKE :type_search)';
    $searchTerm = '%' . $search . '%';
    $listingParams = [
        'title_search' => $searchTerm,
        'city_search' => $searchTerm,
        'address_search' => $searchTerm,
        'type_search' => $searchTerm,
    ];
}
if ($category !== '') {
    $listingSql .= ' AND listings.property_type = :property_type';
    $listingParams['property_type'] = $category;
}
if ($minimumBedrooms !== null) {
    $listingSql .= ' AND listings.bedrooms >= :minimum_bedrooms';
    $listingParams['minimum_bedrooms'] = $minimumBedrooms;
}
if ($minimumBathrooms !== null) {
    $listingSql .= ' AND listings.bathrooms >= :minimum_bathrooms';
    $listingParams['minimum_bathrooms'] = $minimumBathrooms;
}
if ($minimumFloors !== null) {
    $listingSql .= ' AND listings.floors >= :minimum_floors';
    $listingParams['minimum_floors'] = $minimumFloors;
}
$listingSql .= ' ORDER BY listings.created_at DESC, listings.id DESC';
$listingStmt = $pdo->prepare($listingSql);
$listingStmt->execute($listingParams);
$listings = $listingStmt->fetchAll();
$searchSuggestionsStmt = $pdo->query(
    "SELECT listings.title, listings.address, listings.city, listings.property_type
     FROM listings
     LEFT JOIN users ON users.id = listings.submitted_by
     WHERE listings.status IN ('Available', 'Rented')
       AND (listings.submitted_by IS NULL OR users.status = 'active')
     ORDER BY listings.created_at DESC, listings.id DESC"
);
$searchSuggestions = $searchSuggestionsStmt->fetchAll();

$pageTitle = 'RentEase - Find a place to call home';
$bodyClass = 'home-body';
include __DIR__ . '/includes/header.php';

$escape = static function ($value): string {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
};
?>

<main>
    <section class="home-hero">
        <div class="hero-copy">
            <p class="hero-brand-word" aria-hidden="true">RentEase</p>
            <span class="hero-kicker"><i class="fa-solid fa-sparkles" aria-hidden="true"></i> Find a place to call home</span>
            <h1>Find your next home in the Philippines</h1>
            <p>Discover welcoming homes and the neighborhoods that make them feel like yours. Browse thoughtfully reviewed listings and start your next chapter.</p>
            <script type="application/json" id="home-search-data"><?php
                echo json_encode(
                    $searchSuggestions,
                    JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE
                );
            ?></script>
            <form class="home-search" id="homeSearchForm" action="index.php#homes" method="GET" role="search">
                <label for="homeSearch"><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i><span class="visually-hidden">Search by city, address, or keyword</span></label>
                <div class="home-search-input-wrap">
                    <input
                        id="homeSearch"
                        type="search"
                        name="q"
                        value="<?php echo $escape($search); ?>"
                        placeholder="City, neighborhood, or keyword"
                        role="combobox"
                        aria-autocomplete="list"
                        aria-haspopup="listbox"
                        aria-expanded="false"
                        aria-controls="homeSearchSuggestions"
                    >
                    <div class="home-search-suggestions" id="homeSearchSuggestions" role="listbox" aria-label="Homes and rental listings" hidden></div>
                </div>
                <select id="homeCategory" name="category" aria-label="Filter by home category">
                    <?php if ($category !== '' && !in_array($category, $propertyTypes, true)): ?>
                        <option value="<?php echo $escape($category); ?>" selected><?php echo $escape($category); ?> (unavailable)</option>
                    <?php endif; ?>
                    <option value="" <?php echo $category === '' ? 'selected' : ''; ?>>All categories</option>
                    <?php foreach ($propertyTypes as $propertyType): ?>
                        <option value="<?php echo $escape($propertyType); ?>" <?php echo $category === $propertyType ? 'selected' : ''; ?>>
                            <?php echo $escape($propertyType); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <button type="submit" aria-label="Search homes"><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i><span>Search</span></button>
                <?php if ($hasSearchFilters): ?>
                    <a class="home-search-clear" href="index.php#homes">Clear</a>
                <?php endif; ?>
            </form>
            <div class="hero-proof">
                <span><strong><?php echo count($listings); ?>+</strong><small>homes to explore</small></span>
                <span><strong>Made</strong><small>for real life</small></span>
            </div>
        </div>
    </section>

    <section class="home-listings" id="homes">
        <div class="home-section-heading">
            <div>
                <span class="eyebrow">A GOOD PLACE TO BEGIN</span>
                <h2>Find a home that feels right</h2>
                <p>Thoughtful spaces, ready for whatever comes next.</p>
            </div>
            <div class="home-listing-tools">
                <form class="home-search-mini" data-home-search-mini action="index.php#homes" method="GET" role="search">
                    <label class="visually-hidden" for="homeSearchMini">Search homes by location or keyword</label>
                    <input
                        id="homeSearchMini"
                        type="search"
                        name="q"
                        value="<?php echo $escape($search); ?>"
                        placeholder="Search homes"
                    >
                    <label class="visually-hidden" for="homeCategoryMini">Filter homes by category</label>
                    <select id="homeCategoryMini" name="category">
                        <?php if ($category !== '' && !in_array($category, $propertyTypes, true)): ?>
                            <option value="<?php echo $escape($category); ?>" selected><?php echo $escape($category); ?> (unavailable)</option>
                        <?php endif; ?>
                        <option value="" <?php echo $category === '' ? 'selected' : ''; ?>>All homes</option>
                        <?php foreach ($propertyTypes as $propertyType): ?>
                            <option value="<?php echo $escape($propertyType); ?>" <?php echo $category === $propertyType ? 'selected' : ''; ?>>
                                <?php echo $escape($propertyType); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <button type="submit" aria-label="Search homes">
                        <i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
                    </button>
                    <details class="home-search-extra-filters"<?php echo $minimumBedrooms !== null || $minimumBathrooms !== null || $minimumFloors !== null ? ' open' : ''; ?>>
                        <summary>More filters</summary>
                        <div class="home-search-filter-grid">
                            <label for="homeMinimumBedrooms">Bedrooms</label>
                            <select id="homeMinimumBedrooms" name="min_bedrooms">
                                <option value="">Any</option>
                                <?php for ($filterCount = 1; $filterCount <= 5; $filterCount++): ?>
                                    <option value="<?php echo $filterCount; ?>" <?php echo $minimumBedrooms === $filterCount ? 'selected' : ''; ?>>
                                        <?php echo $filterCount === 5 ? '5+' : $filterCount . '+'; ?>
                                    </option>
                                <?php endfor; ?>
                            </select>
                            <label for="homeMinimumBathrooms">Bathrooms</label>
                            <select id="homeMinimumBathrooms" name="min_bathrooms">
                                <option value="">Any</option>
                                <?php for ($filterCount = 1; $filterCount <= 5; $filterCount++): ?>
                                    <option value="<?php echo $filterCount; ?>" <?php echo $minimumBathrooms === $filterCount ? 'selected' : ''; ?>>
                                        <?php echo $filterCount === 5 ? '5+' : $filterCount . '+'; ?>
                                    </option>
                                <?php endfor; ?>
                            </select>
                            <label for="homeMinimumFloors">Floors</label>
                            <select id="homeMinimumFloors" name="min_floors">
                                <option value="">Any</option>
                                <?php for ($filterCount = 1; $filterCount <= 5; $filterCount++): ?>
                                    <option value="<?php echo $filterCount; ?>" <?php echo $minimumFloors === $filterCount ? 'selected' : ''; ?>>
                                        <?php echo $filterCount === 5 ? '5+' : $filterCount . '+'; ?>
                                    </option>
                                <?php endfor; ?>
                            </select>
                        </div>
                    </details>
                </form>
                <span class="listing-count"><?php echo count($listings); ?> <?php echo $hasSearchFilters ? 'matching' : 'listed'; ?> homes</span>
            </div>
        </div>

        <?php if (!$listings): ?>
            <div class="home-empty-state">
                <span><i class="fa-solid fa-house-chimney-window" aria-hidden="true"></i></span>
                <h3><?php echo $hasSearchFilters ? 'No homes match those filters' : 'New homes are on the way'; ?></h3>
                <p><?php echo $hasSearchFilters ? 'Try another search or choose a different category.' : 'There are no homes to show right now. Please check back soon.'; ?></p>
            </div>
        <?php else: ?>
            <div class="home-property-grid">
                <?php foreach ($listings as $listing): ?>
                    <?php $isAvailable = $listing['status'] === 'Available'; ?>
                    <?php $canBookmarkListing = $canBookmarkHomes && !(
                        $isPropertyOwner
                        && $listing['submitted_by'] !== null
                        && (int) $listing['submitted_by'] === (int) $_SESSION['user_id']
                    ); ?>
                    <div class="home-property-card-shell">
                    <?php if ($isAvailable): ?>
                    <a class="home-property-card" href="listing.php?id=<?php echo (int) $listing['id']; ?>">
                    <?php else: ?>
                    <article class="home-property-card home-property-card--rented">
                    <?php endif; ?>
                        <?php if (!empty($listing['image_url'])): ?>
                            <img
                                class="home-property-image"
                                src="<?php echo $escape($listing['image_url']); ?>"
                                alt="<?php echo $escape($listing['title']); ?>"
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
                                <span class="home-property-type"><?php echo $escape($listing['property_type']); ?></span>
                                <span class="home-available-badge<?php echo $isAvailable ? '' : ' home-available-badge--rented'; ?>">
                                    <?php echo $isAvailable ? 'Available' : 'Rented'; ?>
                                </span>
                            </div>
                            <h3><?php echo $escape($listing['title']); ?></h3>
                            <p class="home-property-location">
                                <i class="fa-solid fa-location-dot" aria-hidden="true"></i>
                                <?php echo $escape($listing['address'] . ', ' . $listing['city']); ?>
                            </p>
                            <div class="home-property-features">
                                <span><i class="fa-solid fa-bed" aria-hidden="true"></i> <?php echo (int) $listing['bedrooms']; ?> bedrooms</span>
                                <span><i class="fa-solid fa-bath" aria-hidden="true"></i> <?php echo $escape($listing['bathrooms']); ?> bathrooms</span>
                                <span><i class="fa-solid fa-stairs" aria-hidden="true"></i> <?php echo (int) $listing['floors']; ?> floors</span>
                            </div>
                            <div class="home-property-bottom">
                                <span><small>Monthly rent</small><strong><?php echo number_format((float) $listing['price'], 2); ?></strong></span>
                                <?php if (!$isAvailable): ?>
                                    <span class="home-rent-link home-rent-link--rented">Currently rented</span>
                                <?php endif; ?>
                            </div>
                            <?php if (!$isAvailable): ?>
                                <?php
                                $expectedAvailableDate = $listing['expected_available_date'] ?? null;
                                $expectedAvailableDateHasPassed = $expectedAvailableDate
                                    && $expectedAvailableDate < date('Y-m-d');
                                ?>
                                <p class="home-property-availability">
                                    <strong>
                                        <?php if ($expectedAvailableDateHasPassed): ?>
                                            Move-out date passed
                                        <?php elseif ($expectedAvailableDate): ?>
                                            Expected available: <?php echo $escape(date('M j, Y', strtotime($expectedAvailableDate))); ?>
                                        <?php else: ?>
                                            Availability date to be confirmed
                                        <?php endif; ?>
                                    </strong>
                                    <span>
                                        <?php echo $expectedAvailableDateHasPassed
                                            ? 'Waiting for checkout and availability confirmation.'
                                            : 'Availability is confirmed after the current renter moves out.'; ?>
                                    </span>
                                </p>
                            <?php endif; ?>
                            <?php if (!empty($listing['description'])): ?>
                                <p class="home-property-description"><?php echo $escape($listing['description']); ?></p>
                            <?php endif; ?>
                        </div>
                    <?php if ($isAvailable): ?>
                    </a>
                    <?php else: ?>
                    </article>
                    <?php endif; ?>
                    <?php if ($canBookmarkListing): ?>
                        <?php $isBookmarked = isset($bookmarkedListingIds[(int) $listing['id']]); ?>
                        <button
                            class="listing-bookmark-button<?php echo $isBookmarked ? ' is-bookmarked' : ''; ?>"
                            type="button"
                            data-listing-bookmark
                            data-listing-id="<?php echo (int) $listing['id']; ?>"
                            data-listing-title="<?php echo $escape($listing['title']); ?>"
                            data-bookmarked="<?php echo $isBookmarked ? 'true' : 'false'; ?>"
                            data-csrf-token="<?php echo $escape($_SESSION['listing_bookmark_csrf']); ?>"
                            aria-pressed="<?php echo $isBookmarked ? 'true' : 'false'; ?>"
                            aria-label="<?php echo $isBookmarked ? 'Remove bookmark for ' : 'Save '; ?><?php echo $escape($listing['title']); ?>"
                        >
                            <i class="<?php echo $isBookmarked ? 'fa-solid' : 'fa-regular'; ?> fa-bookmark" aria-hidden="true"></i>
                            <span class="visually-hidden" data-bookmark-label><?php echo $isBookmarked ? 'Remove bookmark' : 'Save home'; ?></span>
                        </button>
                        <span class="listing-bookmark-feedback" data-bookmark-feedback role="status" hidden></span>
                    <?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>

    <section class="home-stats" aria-label="RentEase in numbers">
        <div class="home-section-heading">
            <div>
                <span class="eyebrow">A RENTAL EXPERIENCE YOU CAN TRUST</span>
                <h2>RentEase in numbers</h2>
            </div>
        </div>
        <div class="home-stats-grid">
            <div><strong><?php echo count($listings); ?>+</strong><span>Homes to explore</span></div>
            <div><strong>4</strong><span>Property types</span></div>
            <div><strong>24/7</strong><span>Direct home inquiries</span></div>
        </div>
    </section>

    <section class="home-how-it-works" id="how" aria-label="How RentEase works">
        <div>
            <span class="home-step-icon"><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i></span>
            <span><strong>Explore at your pace</strong><small>Browse homes that fit your next chapter.</small></span>
        </div>
        <div>
            <span class="home-step-icon"><i class="fa-regular fa-comments" aria-hidden="true"></i></span>
            <span><strong>Ask the right questions</strong><small>Connect directly with the person listing.</small></span>
        </div>
        <div>
            <span class="home-step-icon"><i class="fa-solid fa-key" aria-hidden="true"></i></span>
            <span><strong>Make yourself at home</strong><small>Send a request and let us help you get started.</small></span>
        </div>
    </section>

    <section class="home-cta">
        <div>
            <span class="eyebrow">HAVE A HOME TO SHARE?</span>
            <h2>Someone’s next chapter could start at your place.</h2>
            <p>List your home and connect with people looking for a place to belong.</p>
        </div>
        <?php if ($isPropertyOwner || !isset($_SESSION['user_id'])): ?>
            <a class="hero-button" href="<?php echo $isPropertyOwner ? 'dashboard.php#submit-listing' : 'owner-signup.php'; ?>">
                <?php echo $isPropertyOwner ? 'List your home' : 'Become a host'; ?>
                <i class="fa-solid fa-arrow-right" aria-hidden="true"></i>
            </a>
        <?php else: ?>
            <a class="hero-button" href="#homes">
                Explore available homes
                <i class="fa-solid fa-arrow-right" aria-hidden="true"></i>
            </a>
        <?php endif; ?>
    </section>
</main>

<footer class="home-footer">
    <a class="home-brand" href="index.php"><span class="badge-icon">R</span><span>RentEase</span></a>
    <span>Find a place to call home.</span>
    <a href="admin-login.php">Admin portal</a>
</footer>

<?php include __DIR__ . '/includes/footer.php'; ?>
