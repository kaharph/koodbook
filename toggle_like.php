<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/functions.php';
$user = require_login();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') redirect('index.php');
verify_csrf();
$postId = (int)($_POST['post_id'] ?? 0);
$returnTo = safe_return_path($_POST['return_to'] ?? '', 'index.php');
$check = $pdo->prepare('SELECT id, user_id, visibility FROM posts WHERE id=?');
$check->execute([$postId]);
$post = $check->fetch();
if (!$post || !can_view_post($pdo, $post, $user)) {
    if (wants_json()) json_response(['ok' => false, 'error' => 'That post no longer exists.'], 404);
    flash('Post not found.', 'error');
    redirect('index.php');
}
$del = $pdo->prepare('DELETE FROM likes WHERE user_id=? AND post_id=?');
$del->execute([$user['id'], $postId]);
$liked = $del->rowCount() === 0;
if ($liked) {
    $ins = $pdo->prepare('INSERT IGNORE INTO likes (user_id, post_id) VALUES (?, ?)');
    $ins->execute([$user['id'], $postId]);
    if ($ins->rowCount() > 0) create_notification($pdo, (int)$post['user_id'], (int)$user['id'], 'like', $postId);
}
if (wants_json()) {
    $count = $pdo->prepare('SELECT COUNT(*) FROM likes WHERE post_id = ?');
    $count->execute([$postId]);
    json_response(['ok' => true, 'active' => $liked, 'count' => (int)$count->fetchColumn()]);
}
redirect($returnTo . '#post-' . $postId);