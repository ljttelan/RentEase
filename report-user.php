<?php
session_start();
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/user-reports.php';

if (!isset($_SESSION['user_id']) || isAdminRole((string) ($_SESSION['user_role'] ?? ''))) {
    http_response_code(403);
    exit('Sign in with a renter or property-owner account to report a user.');
}

$pdo = getDBConnection();
enforceActiveAccount($pdo);
$reporterId = (int) $_SESSION['user_id'];
$reportedUserId = filter_var($_GET['user_id'] ?? null, FILTER_VALIDATE_INT);
$listingId = filter_var($_GET['listing_id'] ?? null, FILTER_VALIDATE_INT);
if (!$reportedUserId || $reportedUserId < 1 || !$listingId || $listingId < 1) {
    http_response_code(400);
    exit('Choose a valid user and listing to report.');
}

if (!isRenterRole((string) $_SESSION['user_role']) && !isPropertyOwnerRole((string) $_SESSION['user_role'])) {
    http_response_code(403);
    exit('Only renters and property owners can report a user.');
}

if (empty($_SESSION['user_report_csrf_token'])) {
    $_SESSION['user_report_csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['user_report_csrf_token'];
$flashError = $_SESSION['user_report_error'] ?? null;
$flashSuccess = $_SESSION['user_report_success'] ?? null;
unset($_SESSION['user_report_error'], $_SESSION['user_report_success']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submittedToken = (string) ($_POST['csrf_token'] ?? '');
    if (!hash_equals($csrfToken, $submittedToken)) {
        http_response_code(400);
        exit('Invalid request token. Refresh the page and try again.');
    }

    $result = submitUserReport(
        $pdo,
        $reporterId,
        (int) $reportedUserId,
        (int) $listingId,
        trim((string) ($_POST['reason'] ?? '')),
        trim((string) ($_POST['details'] ?? ''))
    );
    if ($result['success']) {
        $_SESSION['user_report_success'] = $result['message'];
    } else {
        $_SESSION['user_report_error'] = $result['message'];
    }
    header('Location: report-user.php?user_id=' . (int) $reportedUserId . '&listing_id=' . (int) $listingId);
    exit();
}

$reportContext = getReportableUserContext(
    $pdo,
    $reporterId,
    (int) $reportedUserId,
    (int) $listingId
);
if (!$reportContext) {
    http_response_code(403);
    exit('That account cannot be reported from this conversation or listing.');
}

$escape = static function ($value): string {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
};
$pageTitle = 'Report a user - RentEase';
$bodyClass = 'home-body';
include __DIR__ . '/includes/header.php';
?>

<main class="user-report-page">
    <a class="listing-submit-back" href="listing.php?id=<?php echo (int) $listingId; ?>">
        <i class="fa-solid fa-arrow-left" aria-hidden="true"></i> Back to listing
    </a>
    <section class="user-report-card">
        <div class="user-report-heading">
            <p class="eyebrow">SAFETY AND TRUST</p>
            <h1>Report an account</h1>
            <p>Report <?php echo $escape($reportContext['reported_name']); ?> about
                <strong><?php echo $escape($reportContext['listing_title']); ?></strong>.
                Reports are reviewed by the RentEase admin team.
            </p>
        </div>
        <?php if ($flashError): ?>
            <div class="alert alert-danger" role="alert"><?php echo $escape($flashError); ?></div>
        <?php endif; ?>
        <?php if ($flashSuccess): ?>
            <div class="alert alert-success" role="status"><?php echo $escape($flashSuccess); ?></div>
        <?php else: ?>
            <form method="POST" class="property-form user-report-form">
                <input type="hidden" name="csrf_token" value="<?php echo $escape($csrfToken); ?>">
                <input type="hidden" name="user_id" value="<?php echo (int) $reportedUserId; ?>">
                <input type="hidden" name="listing_id" value="<?php echo (int) $listingId; ?>">
                <label for="reportReason">Reason for report
                    <select id="reportReason" name="reason" required>
                        <option value="">Choose a reason</option>
                        <option>Fraud or scam</option>
                        <option>Harassment</option>
                        <option>Safety concern</option>
                        <option>False listing information</option>
                        <option>Other policy violation</option>
                    </select>
                </label>
                <label for="reportDetails">What happened?
                    <textarea id="reportDetails" name="details" minlength="10" maxlength="2000" rows="5" required></textarea>
                </label>
                <p class="user-report-note">Submitting a report does not automatically suspend the account. An admin reviews the details before taking action.</p>
                <button type="submit" class="dashboard-primary-button form-submit">Send report</button>
            </form>
        <?php endif; ?>
    </section>
</main>

<?php include __DIR__ . '/includes/footer.php'; ?>
