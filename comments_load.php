<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/functions.php';

$user = current_user();
$postId = (int)($_GET['post_id'] ?? 0);
$page = max(1, (int)($_GET['page'] ?? 1));
$context = comment_context((string)($_GET['context'] ?? 'post'));
$commentSort = normalise_comment_sort($_GET['comments'] ?? '', 'newest');

$postStmt = $pdo->prepare('SELECT id, user_id, visibility FROM posts WHERE id = ?');
$postStmt->execute([$postId]);
$post = $postStmt->fetch();
if (!$post || !can_view_post($pdo, $post, $user)) {
    json_response(['ok' => false, 'error' => 'Post not found.'], 404);
}

if (isset($_GET['comment_id'])) {
    $located = comment_locate($pdo, $postId, (int)$_GET['comment_id'], 30, $commentSort);
    if (!$located) {
        json_response(['ok' => false, 'error' => 'Comment not found.'], 404);
    }
    json_response(['ok' => true, 'page' => $located['page'], 'root_id' => $located['root_id']]);
}

$expandedRootId = max(0, (int)($_GET['all_replies'] ?? 0));
$thread = comment_thread_page($pdo, $postId, $page, 30, $expandedRootId ?: null, $user ? (int)$user['id'] : 0, $commentSort);
ob_start();
render_comment_threads($thread, $post, $user, $context);
$html = ob_get_clean();

json_response([
    'ok' => true,
    'html' => $html,
    'page' => $thread['page'],
    'has_more' => $thread['page'] < $thread['totalPages'],
]);
