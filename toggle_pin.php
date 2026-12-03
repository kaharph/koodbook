<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/functions.php';

$user = require_login();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') redirect('index.php');
verify_csrf();

$type = ($_POST['type'] ?? '') === 'comment' ? 'comment' : 'post';
$id = (int)($_POST['id'] ?? 0);
$isAdmin = ($user['role'] ?? 'user') === 'admin';
$returnTo = safe_return_path($_POST['return_to'] ?? '', 'index.php');

if ($id <= 0) {
    flash('Nothing to pin.', 'error');
    redirect($returnTo);
}

if ($type === 'comment') {
    $stmt = $pdo->prepare('
        SELECT cm.id, cm.post_id, cm.is_pinned, p.user_id, p.visibility, p.post_type
        FROM comments cm
        JOIN posts p ON p.id = cm.post_id
        WHERE cm.id = ?
    ');
    $stmt->execute([$id]);
    $comment = $stmt->fetch();

    if (!$comment || (!$isAdmin && !can_view_post($pdo, $comment, $user))) {
        flash('Comment not found.', 'error');
        redirect($returnTo);
    }
    if (!can_pin_post($user, $comment)) {
        flash('You do not have permission to pin this comment.', 'error');
        redirect($returnTo);
    }

    $pinned = empty($comment['is_pinned']);
    $pdo->prepare('UPDATE comments SET is_pinned = ? WHERE id = ?')->execute([$pinned ? 1 : 0, $id]);
    flash($pinned ? 'Comment pinned.' : 'Comment unpinned.');
    redirect($returnTo . '#comment-' . $id);
}

$stmt = $pdo->prepare('SELECT id, user_id, visibility, post_type, is_pinned FROM posts WHERE id = ?');
$stmt->execute([$id]);
$post = $stmt->fetch();

if (!$post || (!$isAdmin && !can_view_post($pdo, $post, $user))) {
    flash('Post not found.', 'error');
    redirect($returnTo);
}
if (!can_pin_post($user, $post)) {
    flash('You do not have permission to pin this post.', 'error');
    redirect($returnTo);
}

if ($isAdmin) {
    // Administrators pin for the whole site.
    $pinned = empty($post['is_pinned']);
    $pdo->prepare('UPDATE posts SET is_pinned = ? WHERE id = ?')->execute([$pinned ? 1 : 0, $id]);
    flash($pinned ? 'Post pinned to the top of every feed.' : 'Post unpinned.');
    redirect($returnTo . '#post-' . $id);
}

// An author's pin is personal: one post per account, only in their own feed.
$currentStmt = $pdo->prepare('SELECT post_id FROM user_pinned_posts WHERE user_id = ?');
$currentStmt->execute([(int)$user['id']]);
$currentPin = (int)($currentStmt->fetchColumn() ?: 0);
if ($currentPin === $id) {
    $pdo->prepare('DELETE FROM user_pinned_posts WHERE user_id = ?')->execute([(int)$user['id']]);
    flash('Post unpinned from your feed.');
} else {
    $pdo->prepare('INSERT INTO user_pinned_posts (user_id, post_id) VALUES (?, ?) ON DUPLICATE KEY UPDATE post_id = VALUES(post_id), created_at = CURRENT_TIMESTAMP')
        ->execute([(int)$user['id'], $id]);
    flash($currentPin > 0 ? 'Post pinned to the top of your feed. Your previous pin was replaced.' : 'Post pinned to the top of your feed. Only you see it there.');
}
redirect($returnTo . '#post-' . $id);
