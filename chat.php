<?php
session_start();
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/auth.php';

if (!isset($_SESSION['user_id'])) {
    $listingId = filter_var($_GET['listing_id'] ?? null, FILTER_VALIDATE_INT);
    if (!$listingId || $listingId < 1) {
        http_response_code(401);
        exit('Sign in to view your messages.');
    }
    header('Location: user-login.php?next=chat&listing_id=' . $listingId);
    exit();
}

$currentUserId = (int) $_SESSION['user_id'];
if (isAdminRole((string) ($_SESSION['user_role'] ?? ''))) {
    header('Location: dashboard.php');
    exit();
}

$pdo = getDBConnection();
enforceActiveAccount($pdo);
$listingIdInput = trim((string) ($_GET['listing_id'] ?? $_POST['listing_id'] ?? ''));
$listingId = $listingIdInput === '' ? null : filter_var($listingIdInput, FILTER_VALIDATE_INT);
$peerIdInput = trim((string) ($_GET['user_id'] ?? $_POST['user_id'] ?? ''));
$peerId = $peerIdInput === '' ? null : filter_var($peerIdInput, FILTER_VALIDATE_INT);
$listing = null;
$peer = null;
$isReviewContact = false;
$messages = [];
$flashError = $_SESSION['chat_error'] ?? null;
$flashSuccess = $_SESSION['chat_success'] ?? null;
unset($_SESSION['chat_error'], $_SESSION['chat_success']);

if (empty($_SESSION['chat_csrf_token'])) {
    $_SESSION['chat_csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['chat_csrf_token'];

if ($listingId !== null && $listingId !== false && $listingId > 0) {
    $listingStmt = $pdo->prepare(
        'SELECT listings.id, listings.title, listings.status, listings.submitted_by,
                users.full_name AS owner_name
         FROM listings
         LEFT JOIN users ON users.id = listings.submitted_by
         WHERE listings.id = :id
         LIMIT 1'
    );
    $listingStmt->execute(['id' => $listingId]);
    $listing = $listingStmt->fetch();

    if (!$listing || $listing['submitted_by'] === null) {
        http_response_code(404);
        exit('This home does not have a lister available to message.');
    }

    $ownerId = (int) $listing['submitted_by'];
    $isOwner = $ownerId === $currentUserId;

    if ($isOwner) {
        if (!$peerId || $peerId === false || $peerId < 1 || $peerId === $currentUserId) {
            header('Location: chat.php');
            exit();
        }
        $peerStmt = $pdo->prepare(
            "SELECT users.id, users.full_name, users.email, users.status
             FROM users
             WHERE users.id = :peer_id
               AND users.status = 'active'
               AND (
                   EXISTS (
                       SELECT 1 FROM listing_messages
                       WHERE listing_id = :listing_id
                         AND ((sender_id = :owner_id AND recipient_id = :peer_id_for_owner)
                           OR (sender_id = :peer_id_for_renter AND recipient_id = :recipient_id))
                   )
                   OR (
                       :allow_rental_contact = 1
                       AND EXISTS (
                           SELECT 1 FROM rental_requests
                           WHERE listing_id = :rental_listing_id
                             AND user_id = :rental_peer_id
                             AND status = 'Approved'
                       )
                   )
                   OR EXISTS (
                       SELECT 1 FROM rental_ratings
                       WHERE rental_ratings.listing_id = :review_listing_id
                         AND rental_ratings.reviewer_id = :review_peer_id
                         AND rental_ratings.review_type = 'Home'
                   )
               )
             LIMIT 1"
        );
        $peerStmt->execute([
            'peer_id' => $peerId,
            'listing_id' => $listingId,
            'owner_id' => $currentUserId,
            'peer_id_for_owner' => $peerId,
            'peer_id_for_renter' => $peerId,
            'recipient_id' => $currentUserId,
            'allow_rental_contact' => $listing['status'] === 'Rented' ? 1 : 0,
            'rental_listing_id' => $listingId,
            'rental_peer_id' => $peerId,
            'review_listing_id' => $listingId,
            'review_peer_id' => $peerId,
        ]);
        $peer = $peerStmt->fetch();
    } else {
        if ($peerId !== null && $peerId !== false && $peerId !== $ownerId) {
            if ($peerId < 1 || $peerId === $currentUserId) {
                http_response_code(403);
                exit('You cannot start a conversation with this account.');
            }
            $peerStmt = $pdo->prepare(
                "SELECT users.id, users.full_name, users.email, users.status
                 FROM users
                 WHERE users.id = :peer_id AND users.status = 'active'
                   AND EXISTS (
                       SELECT 1 FROM rental_ratings
                       WHERE rental_ratings.listing_id = :listing_id
                         AND rental_ratings.reviewer_id = :reviewer_id
                         AND rental_ratings.review_type = 'Home'
                   )
                 LIMIT 1"
            );
            $peerStmt->execute([
                'peer_id' => $peerId,
                'listing_id' => $listingId,
                'reviewer_id' => $peerId,
            ]);
            $peer = $peerStmt->fetch();
            $isReviewContact = (bool) $peer;
        } else {
            $peerStmt = $pdo->prepare(
                'SELECT id, full_name, email, status FROM users WHERE id = :owner_id LIMIT 1'
            );
            $peerStmt->execute(['owner_id' => $ownerId]);
            $peer = $peerStmt->fetch();
        }
    }

    if (!$peer) {
        http_response_code(404);
        exit('Conversation not found.');
    }

    $existingMessageStmt = $pdo->prepare(
        'SELECT COUNT(*) FROM listing_messages
         WHERE listing_id = :listing_id
           AND ((sender_id = :current_sender AND recipient_id = :peer_recipient)
             OR (sender_id = :peer_sender AND recipient_id = :current_recipient))'
    );
    $existingMessageStmt->execute([
        'listing_id' => $listingId,
        'current_sender' => $currentUserId,
        'peer_recipient' => $peer['id'],
        'peer_sender' => $peer['id'],
        'current_recipient' => $currentUserId,
    ]);
    $hasConversation = (int) $existingMessageStmt->fetchColumn() > 0;

    if (!$isOwner && !$isReviewContact && $listing['status'] !== 'Available' && !$hasConversation) {
        $approvedRentalStmt = $pdo->prepare(
            "SELECT id FROM rental_requests
             WHERE listing_id = :listing_id AND user_id = :renter_id
               AND status = 'Approved'
             LIMIT 1"
        );
        $approvedRentalStmt->execute([
            'listing_id' => $listingId,
            'renter_id' => $currentUserId,
        ]);
        if (!$approvedRentalStmt->fetchColumn()) {
            http_response_code(404);
            exit('This home is not currently available for new conversations.');
        }
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $submittedToken = (string) ($_POST['csrf_token'] ?? '');
        if (!hash_equals($csrfToken, $submittedToken)) {
            http_response_code(400);
            exit('Your message form expired. Refresh the page and try again.');
        }

        $messageText = trim((string) ($_POST['message'] ?? ''));
        if ($messageText === '' || mb_strlen($messageText) > 4000) {
            $_SESSION['chat_error'] = 'Enter a message of 1 to 4,000 characters.';
            header('Location: chat.php?listing_id=' . (int) $listingId . '&user_id=' . (int) $peer['id']);
            exit();
        }

        $activePeerStmt = $pdo->prepare(
            "SELECT id FROM users WHERE id = :peer_id AND status = 'active'"
        );
        $activePeerStmt->execute(['peer_id' => $peer['id']]);
        if (!$activePeerStmt->fetchColumn()) {
            $_SESSION['chat_error'] = 'This user is not currently able to receive messages.';
            header('Location: chat.php?listing_id=' . (int) $listingId . '&user_id=' . (int) $peer['id']);
            exit();
        }

        $insertMessage = $pdo->prepare(
            'INSERT INTO listing_messages (listing_id, sender_id, recipient_id, message)
             VALUES (:listing_id, :sender_id, :recipient_id, :message)'
        );
        $insertMessage->execute([
            'listing_id' => $listingId,
            'sender_id' => $currentUserId,
            'recipient_id' => (int) $peer['id'],
            'message' => $messageText,
        ]);

        header('Location: chat.php?listing_id=' . (int) $listingId . '&user_id=' . (int) $peer['id']);
        exit();
    }

    $readMessages = $pdo->prepare(
        'UPDATE listing_messages SET read_at = CURRENT_TIMESTAMP
         WHERE listing_id = :listing_id AND sender_id = :peer_id
           AND recipient_id = :current_user_id AND read_at IS NULL'
    );
    $readMessages->execute([
        'listing_id' => $listingId,
        'peer_id' => $peer['id'],
        'current_user_id' => $currentUserId,
    ]);

    $messagesStmt = $pdo->prepare(
        'SELECT listing_messages.id, listing_messages.sender_id, listing_messages.message,
                listing_messages.created_at, users.full_name AS sender_name
         FROM listing_messages
         INNER JOIN users ON users.id = listing_messages.sender_id
         WHERE listing_messages.listing_id = :listing_id
           AND ((listing_messages.sender_id = :current_sender AND listing_messages.recipient_id = :peer_recipient)
             OR (listing_messages.sender_id = :peer_sender AND listing_messages.recipient_id = :current_recipient))
         ORDER BY listing_messages.created_at ASC, listing_messages.id ASC'
    );
    $messagesStmt->execute([
        'listing_id' => $listingId,
        'current_sender' => $currentUserId,
        'peer_recipient' => $peer['id'],
        'peer_sender' => $peer['id'],
        'current_recipient' => $currentUserId,
    ]);
    $messages = $messagesStmt->fetchAll();
} elseif ($listingId !== null) {
    http_response_code(404);
    exit('Invalid home.');
}

$threads = [];
if ($listing === null) {
    $threadStmt = $pdo->prepare(
        'SELECT listing_messages.id, listing_messages.listing_id, listing_messages.sender_id,
                listing_messages.recipient_id, listing_messages.message, listing_messages.created_at,
                listing_messages.read_at, listings.title AS listing_title,
                sender.full_name AS sender_name, recipient.full_name AS recipient_name
         FROM listing_messages
         INNER JOIN listings ON listings.id = listing_messages.listing_id
         INNER JOIN users AS sender ON sender.id = listing_messages.sender_id
         INNER JOIN users AS recipient ON recipient.id = listing_messages.recipient_id
         WHERE listing_messages.sender_id = :sender_user_id
            OR listing_messages.recipient_id = :recipient_user_id
         ORDER BY listing_messages.created_at DESC, listing_messages.id DESC
         LIMIT 500'
    );
    $threadStmt->execute([
        'sender_user_id' => $currentUserId,
        'recipient_user_id' => $currentUserId,
    ]);
    foreach ($threadStmt->fetchAll() as $row) {
        $otherUserId = (int) $row['sender_id'] === $currentUserId
            ? (int) $row['recipient_id']
            : (int) $row['sender_id'];
        $threadKey = (int) $row['listing_id'] . ':' . $otherUserId;
        if (!isset($threads[$threadKey])) {
            $row['other_user_id'] = $otherUserId;
            $row['other_user_name'] = (int) $row['sender_id'] === $currentUserId
                ? $row['recipient_name']
                : $row['sender_name'];
            $row['unread'] = 0;
            $threads[$threadKey] = $row;
        }
        if (
            (int) $row['recipient_id'] === $currentUserId
            && $row['read_at'] === null
        ) {
            $threads[$threadKey]['unread']++;
        }
    }
}

$escape = static function ($value): string {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
};
$pageTitle = $listing
    ? 'Chat about ' . $listing['title'] . ' - RentEase'
    : 'Messages - RentEase';
$bodyClass = 'home-body';
include __DIR__ . '/includes/header.php';
?>

<main class="chat-page">
    <a class="listing-submit-back" href="<?php echo $listing ? 'listing.php?id=' . (int) $listing['id'] : 'index.php'; ?>">
        <i class="fa-solid fa-arrow-left" aria-hidden="true"></i>
        <?php echo $listing ? 'Back to home' : 'Back to homes'; ?>
    </a>

    <?php if ($flashError): ?>
        <div class="alert alert-danger" role="alert"><?php echo $escape($flashError); ?></div>
    <?php endif; ?>
    <?php if ($flashSuccess): ?>
        <div class="alert alert-success" role="status"><?php echo $escape($flashSuccess); ?></div>
    <?php endif; ?>

    <?php if ($listing && $peer): ?>
        <section class="chat-card">
            <header class="chat-heading">
                <a class="chat-listing-link" href="listing.php?id=<?php echo (int) $listing['id']; ?>">
                    <i class="fa-solid fa-house" aria-hidden="true"></i>
                    <span>
                        <small>ABOUT THIS HOME</small>
                        <strong><?php echo $escape($listing['title']); ?></strong>
                    </span>
                </a>
                <div class="chat-contact">
                    <span class="account-avatar"><?php echo $escape(mb_strtoupper(mb_substr((string) $peer['full_name'], 0, 1))); ?></span>
                    <span><small>Chatting with</small><strong><?php echo $escape($peer['full_name']); ?></strong></span>
                </div>
                <a class="user-report-link chat-report-link" href="report-user.php?user_id=<?php echo (int) $peer['id']; ?>&amp;listing_id=<?php echo (int) $listing['id']; ?>">
                    <i class="fa-regular fa-flag" aria-hidden="true"></i> Report
                </a>
            </header>

            <div class="chat-messages" aria-live="polite">
                <?php if (!$messages): ?>
                    <div class="chat-empty-state">
                        <i class="fa-regular fa-comments" aria-hidden="true"></i>
                        <p>Start the conversation about this home.</p>
                    </div>
                <?php else: ?>
                    <?php foreach ($messages as $message): ?>
                        <?php $isOwnMessage = (int) $message['sender_id'] === $currentUserId; ?>
                        <article class="chat-message <?php echo $isOwnMessage ? 'chat-message-own' : 'chat-message-other'; ?>">
                            <p><?php echo nl2br($escape($message['message'])); ?></p>
                            <time datetime="<?php echo $escape($message['created_at']); ?>">
                                <?php echo $escape($isOwnMessage ? 'You' : $message['sender_name']); ?>
                                · <?php echo $escape($message['created_at']); ?>
                            </time>
                        </article>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>

            <?php if ($peer['status'] === 'active'): ?>
                <form class="chat-compose" method="POST" action="chat.php?listing_id=<?php echo (int) $listing['id']; ?>&amp;user_id=<?php echo (int) $peer['id']; ?>">
                    <input type="hidden" name="csrf_token" value="<?php echo $escape($csrfToken); ?>">
                    <input type="hidden" name="listing_id" value="<?php echo (int) $listing['id']; ?>">
                    <input type="hidden" name="user_id" value="<?php echo (int) $peer['id']; ?>">
                    <label class="visually-hidden" for="chatMessage">Write a message</label>
                    <textarea id="chatMessage" name="message" maxlength="4000" rows="2" placeholder="Write a message about this home..." required></textarea>
                    <button type="submit" class="dashboard-primary-button" aria-label="Send message">
                        <i class="fa-solid fa-paper-plane" aria-hidden="true"></i> Send
                    </button>
                </form>
            <?php else: ?>
                <p class="suspended-chat-notice">Messaging is unavailable while this account is suspended.</p>
            <?php endif; ?>
        </section>
    <?php else: ?>
        <section class="chat-inbox-card">
            <header class="chat-inbox-heading">
                <span class="eyebrow">RentEase</span>
                <h1>Your messages</h1>
                <p>Talk with people interested in your homes or ask a lister about a property.</p>
            </header>
            <?php if (!$threads): ?>
                <div class="chat-inbox-empty">
                    <i class="fa-regular fa-comments" aria-hidden="true"></i>
                    <h2>No conversations yet</h2>
                    <p>Open a home and select “Message the lister” to start a conversation.</p>
                    <a class="dashboard-primary-button" href="index.php#homes">Explore homes</a>
                </div>
            <?php else: ?>
                <div class="chat-thread-list">
                    <?php foreach ($threads as $thread): ?>
                        <a class="chat-thread-row" href="chat.php?listing_id=<?php echo (int) $thread['listing_id']; ?>&amp;user_id=<?php echo (int) $thread['other_user_id']; ?>">
                            <span class="account-avatar"><?php echo $escape(mb_strtoupper(mb_substr((string) $thread['other_user_name'], 0, 1))); ?></span>
                            <span class="chat-thread-content">
                                <strong><?php echo $escape($thread['other_user_name']); ?></strong>
                                <small><?php echo $escape($thread['listing_title']); ?></small>
                                <span><?php echo $escape($thread['message']); ?></span>
                            </span>
                            <span class="chat-thread-meta">
                                <time><?php echo $escape($thread['created_at']); ?></time>
                                <?php if ($thread['unread'] > 0): ?>
                                    <b><?php echo (int) $thread['unread']; ?></b>
                                <?php endif; ?>
                            </span>
                        </a>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>
    <?php endif; ?>
</main>

<footer class="home-footer">
    <a class="home-brand" href="index.php"><span class="badge-icon">R</span><span>RentEase</span></a>
    <span>Find a place to call home.</span>
    <a href="admin-login.php">Admin portal</a>
</footer>

<?php include __DIR__ . '/includes/footer.php'; ?>
