<?php
session_start();
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/listing-image-upload.php';

if (!isset($_SESSION['user_id'])) {
    $listingId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
    header('Location: user-login.php?next=list-house' . ($listingId && $listingId > 0 ? '&listing_id=' . $listingId : ''));
    exit();
}

if (isAdminRole((string) ($_SESSION['user_role'] ?? ''))) {
    header('Location: dashboard.php');
    exit();
}
if (!isPropertyOwnerRole((string) ($_SESSION['user_role'] ?? ''))) {
    header('Location: index.php');
    exit();
}

$pdo = getDBConnection();
enforceActiveAccount($pdo);
$propertyTypes = ['House', 'Apartment', 'Condo', 'Townhouse'];
$listingIdInput = trim((string) ($_GET['id'] ?? $_POST['listing_id'] ?? ''));
$listingId = $listingIdInput === '' ? false : filter_var($listingIdInput, FILTER_VALIDATE_INT);
if (!$listingId || $listingId < 1) {
    http_response_code(404);
    exit('Home not found.');
}

if (empty($_SESSION['house_submission_csrf'])) {
    $_SESSION['house_submission_csrf'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['house_submission_csrf'];
$ownerId = (int) $_SESSION['user_id'];
$listingStmt = $pdo->prepare(
    'SELECT id, title, description, address, city, property_type, price,
            bedrooms, bathrooms, floors, image_url, status
     FROM listings
     WHERE id = :listing_id AND submitted_by = :owner_id
     LIMIT 1'
);
$listingStmt->execute(['listing_id' => $listingId, 'owner_id' => $ownerId]);
$listing = $listingStmt->fetch();
if (!$listing) {
    http_response_code(404);
    exit('This home is not one of your listings.');
}
if (!in_array($listing['status'], ['Available', 'Rejected'], true)) {
    $_SESSION['listing_edit_error'] = 'This home cannot be edited while it is awaiting approval or rented.';
    header('Location: dashboard.php#owner-listings');
    exit();
}

$pendingStmt = $pdo->prepare(
    "SELECT id FROM listing_edit_submissions
     WHERE listing_id = :listing_id AND user_id = :owner_id AND status = 'Pending'
     LIMIT 1"
);
$pendingStmt->execute(['listing_id' => $listingId, 'owner_id' => $ownerId]);
if ($pendingStmt->fetch()) {
    $_SESSION['listing_edit_error'] = 'This home already has an edit awaiting admin approval.';
    header('Location: dashboard.php#owner-listings');
    exit();
}

$formValues = $_SESSION['listing_edit_form'] ?? $listing;
$error = $_SESSION['listing_edit_error'] ?? null;
unset($_SESSION['listing_edit_form'], $_SESSION['listing_edit_error']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submittedToken = (string) ($_POST['csrf_token'] ?? '');
    if (!hash_equals($csrfToken, $submittedToken)) {
        http_response_code(400);
        exit('Your edit form expired. Refresh the page and try again.');
    }

    $formValues = [
        'title' => trim((string) ($_POST['title'] ?? '')),
        'description' => trim((string) ($_POST['description'] ?? '')),
        'address' => trim((string) ($_POST['address'] ?? '')),
        'city' => trim((string) ($_POST['city'] ?? '')),
        'property_type' => (string) ($_POST['property_type'] ?? ''),
        'price' => trim((string) ($_POST['price'] ?? '')),
        'bedrooms' => trim((string) ($_POST['bedrooms'] ?? '')),
        'bathrooms' => trim((string) ($_POST['bathrooms'] ?? '')),
        'floors' => trim((string) ($_POST['floors'] ?? '')),
    ];
    $price = filter_var($formValues['price'], FILTER_VALIDATE_FLOAT);
    $bedrooms = filter_var($formValues['bedrooms'], FILTER_VALIDATE_INT);
    $bathrooms = filter_var($formValues['bathrooms'], FILTER_VALIDATE_INT);
    $floors = filter_var($formValues['floors'], FILTER_VALIDATE_INT);
    $errors = [];
    $imageUpload = null;
    try {
        $imageUpload = inspectListingImageUpload($_FILES['listing_image'] ?? null);
    } catch (InvalidArgumentException $exception) {
        $errors[] = $exception->getMessage();
    }

    if ($formValues['title'] === '' || mb_strlen($formValues['title']) > 120) {
        $errors[] = 'Enter a listing title (up to 120 characters).';
    }
    if ($formValues['description'] === '' || mb_strlen($formValues['description']) > 10000) {
        $errors[] = 'Enter a description (up to 10,000 characters).';
    }
    if ($formValues['address'] === '' || mb_strlen($formValues['address']) > 255) {
        $errors[] = 'Enter a valid street address (up to 255 characters).';
    }
    if ($formValues['city'] === '' || mb_strlen($formValues['city']) > 120) {
        $errors[] = 'Enter a valid city (up to 120 characters).';
    }
    if ($price === false || $price < 0 || $price > 9999999999.99) {
        $errors[] = 'Enter a valid non-negative monthly rent.';
    }
    if ($bedrooms === false || $bedrooms < 0 || $bedrooms > 255) {
        $errors[] = 'Enter a valid number of bedrooms.';
    }
    if ($bathrooms === false || $bathrooms < 0 || $bathrooms > 255) {
        $errors[] = 'Enter a valid number of bathrooms.';
    }
    if ($floors === false || $floors < 1 || $floors > 255) {
        $errors[] = 'Enter a valid number of floors.';
    }
    if (!in_array($formValues['property_type'], $propertyTypes, true)) {
        $errors[] = 'Choose a valid property type.';
    }

    if ($errors) {
        $_SESSION['listing_edit_error'] = implode(' ', $errors);
        $_SESSION['listing_edit_form'] = $formValues;
        header('Location: edit-house.php?id=' . $listingId);
        exit();
    }

    $savedImage = null;
    try {
        $pdo->beginTransaction();
        $lockListing = $pdo->prepare(
            'SELECT id, image_url, status FROM listings
             WHERE id = :listing_id AND submitted_by = :owner_id
             FOR UPDATE'
        );
        $lockListing->execute(['listing_id' => $listingId, 'owner_id' => $ownerId]);
        $currentListing = $lockListing->fetch();
        if (!$currentListing || !in_array($currentListing['status'], ['Available', 'Rejected'], true)) {
            throw new DomainException('This home is no longer available for editing.');
        }

        $checkPending = $pdo->prepare(
            "SELECT id FROM listing_edit_submissions
             WHERE listing_id = :listing_id AND user_id = :owner_id AND status = 'Pending'
             LIMIT 1 FOR UPDATE"
        );
        $checkPending->execute(['listing_id' => $listingId, 'owner_id' => $ownerId]);
        if ($checkPending->fetch()) {
            throw new DomainException('This home already has an edit awaiting admin approval.');
        }

        if ($imageUpload) {
            $savedImage = saveListingImageUpload($imageUpload);
            $imageUrl = $savedImage['path'];
        } elseif (!empty($_POST['remove_image'])) {
            $imageUrl = null;
        } else {
            $imageUrl = $currentListing['image_url'];
        }

        $createEdit = $pdo->prepare(
            "INSERT INTO listing_edit_submissions
                (listing_id, user_id, title, description, address, city, property_type,
                 price, bedrooms, bathrooms, floors, image_url)
             VALUES
                (:listing_id, :user_id, :title, :description, :address, :city, :property_type,
                 :price, :bedrooms, :bathrooms, :floors, :image_url)"
        );
        $createEdit->execute([
            'listing_id' => $listingId,
            'user_id' => $ownerId,
            'title' => $formValues['title'],
            'description' => $formValues['description'],
            'address' => $formValues['address'],
            'city' => $formValues['city'],
            'property_type' => $formValues['property_type'],
            'price' => $price,
            'bedrooms' => $bedrooms,
            'bathrooms' => $bathrooms,
            'floors' => $floors,
            'image_url' => $imageUrl,
        ]);
        $pdo->commit();
    } catch (DomainException $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($savedImage && is_file($savedImage['destination'])) {
            unlink($savedImage['destination']);
        }
        $_SESSION['listing_edit_error'] = $exception->getMessage();
        header('Location: dashboard.php#owner-listings');
        exit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($savedImage && is_file($savedImage['destination'])) {
            unlink($savedImage['destination']);
        }
        throw $exception;
    }

    $_SESSION['listing_edit_success'] = 'Your listing changes have been sent to an admin for approval.';
    header('Location: dashboard.php#owner-listings');
    exit();
}

$escape = static function ($value): string {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
};
$pageTitle = 'Edit Home - RentEase';
$bodyClass = 'site-page-body';
include __DIR__ . '/includes/header.php';
?>

<main class="listing-submit-page">
    <a class="listing-submit-back" href="dashboard.php#owner-listings">
        <i class="fa-solid fa-arrow-left" aria-hidden="true"></i> Back to your homes
    </a>

    <section class="listing-submit-card">
        <header class="listing-submit-heading">
            <span class="listing-submit-icon"><i class="fa-regular fa-pen-to-square" aria-hidden="true"></i></span>
            <span class="eyebrow">UPDATE YOUR HOME</span>
            <h1>Edit listing details</h1>
            <p>Your current listing stays live while an admin reviews these changes.</p>
        </header>

        <?php if ($error): ?>
            <div class="alert alert-danger" role="alert"><?php echo $escape($error); ?></div>
        <?php endif; ?>

        <form method="POST" action="edit-house.php?id=<?php echo (int) $listingId; ?>"
              enctype="multipart/form-data" class="property-form public-property-form">
            <input type="hidden" name="csrf_token" value="<?php echo $escape($csrfToken); ?>">
            <input type="hidden" name="listing_id" value="<?php echo (int) $listingId; ?>">
            <label>Listing title
                <input type="text" name="title" maxlength="120" value="<?php echo $escape($formValues['title'] ?? ''); ?>" required>
            </label>
            <label>Description
                <textarea name="description" rows="4" maxlength="10000" required><?php echo $escape($formValues['description'] ?? ''); ?></textarea>
            </label>
            <label>Street address
                <input type="text" name="address" maxlength="255" value="<?php echo $escape($formValues['address'] ?? ''); ?>" required>
            </label>
            <div class="form-row">
                <label>City
                    <input type="text" name="city" maxlength="120" value="<?php echo $escape($formValues['city'] ?? ''); ?>" required>
                </label>
                <label>Property type
                    <select name="property_type" required>
                        <?php foreach ($propertyTypes as $type): ?>
                            <option value="<?php echo $escape($type); ?>" <?php echo ($formValues['property_type'] ?? '') === $type ? 'selected' : ''; ?>>
                                <?php echo $escape($type); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </label>
            </div>
            <label>Monthly rent
                <input type="number" name="price" min="0" max="9999999999.99" step="0.01" value="<?php echo $escape($formValues['price'] ?? ''); ?>" required>
            </label>
            <div class="form-row">
                <label>Bedrooms
                    <input type="number" name="bedrooms" min="0" max="255" step="1" value="<?php echo $escape($formValues['bedrooms'] ?? '0'); ?>" required>
                </label>
                <label>Bathrooms
                    <input type="number" name="bathrooms" min="0" max="255" step="1" value="<?php echo $escape($formValues['bathrooms'] ?? '0'); ?>" required>
                </label>
                <label>Floors
                    <input type="number" name="floors" min="1" max="255" step="1" value="<?php echo $escape($formValues['floors'] ?? '1'); ?>" required>
                </label>
            </div>
            <label class="listing-image-upload">Property photo <span class="optional-label">Optional · JPEG, PNG or WebP · up to 5 MB</span>
                <input type="file" name="listing_image" accept="image/jpeg,image/png,image/webp">
                <small>Choose a new photo to replace the current one.</small>
            </label>
            <?php if (!empty($listing['image_url'])): ?>
                <label class="remove-listing-image">
                    <input type="checkbox" name="remove_image" value="1">
                    Remove the current photo
                </label>
            <?php endif; ?>
            <button type="submit" class="dashboard-primary-button form-submit">
                <i class="fa-solid fa-paper-plane" aria-hidden="true"></i> Send changes for approval
            </button>
        </form>
    </section>
</main>

<?php include __DIR__ . '/includes/footer.php'; ?>
