<?php
session_start();
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/owner-application.php';

if (!isset($_SESSION['user_id'])) {
    header('Location: signup.php?next=become-host');
    exit();
}

$pdo = getDBConnection();
$accountStatement = $pdo->prepare('SELECT role, status FROM users WHERE id = :user_id LIMIT 1');
$accountStatement->execute(['user_id' => (int) $_SESSION['user_id']]);
$account = $accountStatement->fetch();
if (!$account || $account['status'] !== 'active') {
    session_unset();
    session_destroy();
    header('Location: user-login.php?next=become-host');
    exit();
}

$_SESSION['user_role'] = $account['role'];
if (isAdminRole((string) $account['role'])) {
    header('Location: dashboard.php');
    exit();
}
if (isPropertyOwnerRole((string) $account['role'])) {
    header('Location: dashboard.php');
    exit();
}
if (!isRenterRole((string) $account['role'])) {
    header('Location: index.php');
    exit();
}

if (empty($_SESSION['owner_application_csrf_token'])) {
    $_SESSION['owner_application_csrf_token'] = bin2hex(random_bytes(32));
}

$applicationStatement = $pdo->prepare(
    'SELECT status, admin_note, submitted_at
     FROM owner_applications WHERE user_id = :user_id LIMIT 1'
);
$applicationStatement->execute(['user_id' => (int) $_SESSION['user_id']]);
$application = $applicationStatement->fetch() ?: null;
$error = null;
$success = $_SESSION['owner_application_success'] ?? null;
unset($_SESSION['owner_application_success']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submittedToken = (string) ($_POST['csrf_token'] ?? '');
    if (
        empty($_SESSION['owner_application_csrf_token'])
        || !hash_equals((string) $_SESSION['owner_application_csrf_token'], $submittedToken)
    ) {
        http_response_code(400);
        exit('Your verification form expired. Refresh the page and try again.');
    }

    if ($application && $application['status'] === 'Pending') {
        $error = 'Your host application is already awaiting admin review.';
    } else {
        try {
            $newDocuments = storeOwnerApplicationDocuments($_FILES);
        } catch (InvalidArgumentException | RuntimeException $exception) {
            $error = $exception->getMessage();
            $newDocuments = null;
        }

        if ($newDocuments !== null) {
            $oldDocuments = [];
            try {
                $pdo->beginTransaction();
                $lockedAccountStatement = $pdo->prepare(
                    'SELECT role, status FROM users WHERE id = :user_id FOR UPDATE'
                );
                $lockedAccountStatement->execute(['user_id' => (int) $_SESSION['user_id']]);
                $lockedAccount = $lockedAccountStatement->fetch();
                if (
                    !$lockedAccount
                    || $lockedAccount['status'] !== 'active'
                    || !isRenterRole((string) $lockedAccount['role'])
                ) {
                    throw new DomainException('Only active renter accounts can apply to become a host.');
                }

                $lockedApplicationStatement = $pdo->prepare(
                    'SELECT status, government_id_file, ownership_proof_file
                     FROM owner_applications WHERE user_id = :user_id FOR UPDATE'
                );
                $lockedApplicationStatement->execute(['user_id' => (int) $_SESSION['user_id']]);
                $existingApplication = $lockedApplicationStatement->fetch();
                if ($existingApplication && $existingApplication['status'] === 'Pending') {
                    throw new DomainException('Your host application is already awaiting admin review.');
                }
                if ($existingApplication && $existingApplication['status'] === 'Approved') {
                    throw new DomainException('This account has already been approved as a property owner.');
                }

                if ($existingApplication) {
                    $oldDocuments = [
                        $existingApplication['government_id_file'],
                        $existingApplication['ownership_proof_file'],
                    ];
                    $saveApplication = $pdo->prepare(
                        "UPDATE owner_applications
                         SET government_id_file = :government_id_file,
                             ownership_proof_file = :ownership_proof_file,
                             status = 'Pending', admin_note = NULL,
                             submitted_at = CURRENT_TIMESTAMP,
                             reviewed_at = NULL, reviewed_by = NULL
                         WHERE user_id = :user_id"
                    );
                } else {
                    $saveApplication = $pdo->prepare(
                        "INSERT INTO owner_applications
                            (user_id, government_id_file, ownership_proof_file, status)
                         VALUES (:user_id, :government_id_file, :ownership_proof_file, 'Pending')"
                    );
                }
                $saveApplication->execute([
                    'user_id' => (int) $_SESSION['user_id'],
                    'government_id_file' => $newDocuments['government_id_file'],
                    'ownership_proof_file' => $newDocuments['ownership_proof_file'],
                ]);
                $pdo->commit();
                deleteOwnerApplicationDocuments($oldDocuments);
                $_SESSION['owner_application_success'] = 'Your host application has been submitted. Your account will remain a renter account until an admin approves your documents.';
                header('Location: owner-signup.php');
                exit();
            } catch (DomainException $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                deleteOwnerApplicationDocuments($newDocuments);
                $error = $exception->getMessage();
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                deleteOwnerApplicationDocuments($newDocuments);
                throw $exception;
            }
        }
    }
}

$applicationStatement->execute(['user_id' => (int) $_SESSION['user_id']]);
$application = $applicationStatement->fetch() ?: null;
$escape = static function ($value): string {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
};
$pageTitle = 'Become a host - RentEase';
$bodyClass = 'auth-body';
include __DIR__ . '/includes/header.php';
?>

<main class="portal-card host-application-card">
    <header class="brand-header">
        <a class="logo-tag" href="index.php"><span class="badge-icon">R</span> RentEase</a>
        <div class="sub-header">Host verification</div>
        <h1 class="main-title">Become a host</h1>
        <p class="login-description">Submit proof that you own a home. Your account stays a renter account until an admin approves your documents.</p>
    </header>

    <?php if ($error): ?>
        <div class="alert alert-danger" role="alert"><?php echo $escape($error); ?></div>
    <?php endif; ?>
    <?php if ($success): ?>
        <div class="alert alert-success" role="status"><?php echo $escape($success); ?></div>
    <?php endif; ?>

    <?php if ($application && $application['status'] === 'Pending'): ?>
        <section class="host-application-status" aria-live="polite">
            <span class="status-badge status-pending">Pending review</span>
            <h2>Your documents are with our admin team</h2>
            <p>We’ll enable property-owner access after your identity and ownership documents are reviewed.</p>
            <p class="host-application-submitted">Submitted <?php echo $escape($application['submitted_at']); ?></p>
        </section>
    <?php else: ?>
        <?php if ($application && $application['status'] === 'Rejected'): ?>
            <section class="host-application-status host-application-status--rejected">
                <span class="status-badge status-rejected">Needs another review</span>
                <h2>Please submit updated documents</h2>
                <?php if (!empty($application['admin_note'])): ?>
                    <p><?php echo nl2br($escape($application['admin_note'])); ?></p>
                <?php else: ?>
                    <p>Your previous application wasn’t approved. Upload clear, current documents to apply again.</p>
                <?php endif; ?>
            </section>
        <?php endif; ?>

        <form action="owner-signup.php" method="POST" enctype="multipart/form-data" class="host-application-form">
            <input type="hidden" name="csrf_token" value="<?php echo $escape($_SESSION['owner_application_csrf_token']); ?>">
            <label class="host-document-field" for="governmentId">
                <span>Government-issued ID</span>
                <small>Use a clear image or PDF showing your name and photo.</small>
                <input id="governmentId" type="file" name="government_id" accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png" required>
            </label>
            <label class="host-document-field" for="ownershipProof">
                <span>Proof of home ownership</span>
                <small>For example, a title, tax declaration, or deed with your name and property details.</small>
                <input id="ownershipProof" type="file" name="ownership_proof" accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png" required>
            </label>
            <p class="host-document-privacy">PDF, JPEG, or PNG only; up to 5 MB each. Documents are private and available only to admins reviewing your application.</p>
            <button type="submit" class="btn-submit">Submit documents for review <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></button>
        </form>
    <?php endif; ?>
</main>

<?php include __DIR__ . '/includes/footer.php'; ?>
