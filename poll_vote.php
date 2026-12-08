<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/functions.php';

$user = require_login();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') redirect('index.php');
verify_csrf();

$postId = (int)($_POST['post_id'] ?? 0);
$optionId = (int)($_POST['option_id'] ?? 0);
$returnTo = safe_return_path($_POST['return_to'] ?? '', 'index.php');

$stmt = $pdo->prepare('SELECT id, user_id, post_type, visibility, poll_ends_at FROM posts WHERE id = ?');
$stmt->execute([$postId]);
$post = $stmt->fetch();
if (!$post || $post['post_type'] !== 'poll' || !can_view_post($pdo, $post, $user)) {
    flash('That poll no longer exists.', 'error');
    redirect($returnTo);
}
if (poll_closed($post['poll_ends_at'] ?? null)) {
    flash('This poll has closed, so it cannot take new votes.', 'error');
    redirect($returnTo . '#poll-' . $postId);
}
$optionStmt = $pdo->prepare('SELECT id FROM poll_options WHERE id = ? AND post_id = ?');
$optionStmt->execute([$optionId, $postId]);
if (!$optionStmt->fetch()) {
    flash('Pick one of the poll options.', 'error');
    redirect($returnTo . '#poll-' . $postId);
}

// Single choice: one row per member and poll. Voting again before the poll
// closes replaces the choice instead of adding a second vote.
$save = $pdo->prepare('INSERT INTO poll_votes (post_id, option_id, user_id) VALUES (?, ?, ?)
    ON DUPLICATE KEY UPDATE option_id = VALUES(option_id), created_at = CURRENT_TIMESTAMP');
$save->execute([$postId, $optionId, (int)$user['id']]);

redirect($returnTo . '#poll-' . $postId);
