<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/functions.php';
$user = require_login();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') redirect('index.php');
verify_csrf();

$id = (int)($_POST['comment_id'] ?? 0);
$context = comment_context((string)($_POST['context'] ?? 'post'));
$page = max(1, (int)($_POST['page'] ?? 1));
$commentSort = normalise_comment_sort($_POST['comment_sort'] ?? '', 'newest');
$sortQuery = $commentSort !== 'newest' ? '&comments=' . urlencode($commentSort) : '';
$base = $context . '.php';

$stmt = $pdo->prepare('SELECT id, post_id, user_id FROM comments WHERE id = ?');
$stmt->execute([$id]);
$comment = $stmt->fetch();
if (!$comment) {
    flash('That comment no longer exists.', 'error');
    redirect($base);
}

$postId = (int)$comment['post_id'];
$isOwner = (int)$comment['user_id'] === (int)$user['id'];
$isAdmin = ($user['role'] ?? 'user') === 'admin';
if (!$isOwner && !$isAdmin) {
    flash('You can only delete your own comments.', 'error');
    redirect($base . '?id=' . $postId . '&page=' . $page . $sortQuery . '#comments');
}

// Any replies to this comment are removed by the ON DELETE CASCADE foreign key.
$pdo->prepare('DELETE FROM comments WHERE id = ?')->execute([$id]);
flash('Comment deleted.');
redirect($base . '?id=' . $postId . '&page=' . $page . $sortQuery . '#comments');
