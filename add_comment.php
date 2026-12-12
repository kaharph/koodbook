<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/functions.php';
$user = require_login();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') redirect('index.php');
verify_csrf();
$postId = (int)($_POST['post_id'] ?? 0);
$context = comment_context((string)($_POST['context'] ?? 'post'));
$returnBase = $context . '.php';
$parentId = (int)($_POST['parent_comment_id'] ?? 0) ?: null;
$comment = trim((string)($_POST['comment'] ?? ''));
$returnPage = max(1, (int)($_POST['return_page'] ?? 1));
$commentSort = normalise_comment_sort($_POST['comment_sort'] ?? '', 'newest');
$sortQuery = $commentSort !== 'newest' ? '&comments=' . $commentSort : '';
$returnToPost = $returnBase . '?id=' . $postId . '&page=' . $returnPage . $sortQuery;

/**
 * Fail the request: fetch gets JSON it can show in place, a plain form post
 * gets the flash message and redirect it has always used.
 */
function comment_post_error(string $message, string $returnTo, int $status = 400): never
{
    if (wants_json()) json_response(['ok' => false, 'error' => $message], $status);
    flash($message, 'error');
    redirect($returnTo);
}

if (!rate_limit_attempt($pdo, 'comment', 30, 600, 'user:' . $user['id'])) {
    comment_post_error(rate_limit_message('comment'), $returnToPost . '#comments', 429);
}
// A GIF from the GIPHY picker can be the whole comment.
$gifUrl = giphy_url((string)($_POST['gif_url'] ?? ''));
if (trim((string)($_POST['gif_url'] ?? '')) !== '' && $gifUrl === null) {
    comment_post_error('That GIF could not be attached. Pick one from the GIF picker.', $returnToPost);
}
if (has_styled_text($comment)) {
    comment_post_error(STYLED_TEXT_MESSAGE, $returnToPost);
}
if (($comment === '' && $gifUrl === null) || mb_strlen($comment) > 2000) {
    comment_post_error('Comment must be between 1 and 2,000 characters.', $returnToPost);
}
$postStmt = $pdo->prepare('SELECT id, user_id, visibility FROM posts WHERE id = ?');
$postStmt->execute([$postId]);
$post = $postStmt->fetch();
if (!$post || !can_view_post($pdo, $post, $user)) comment_post_error('Post not found.', 'index.php', 404);
// YouTube-style threads stay two levels deep: answering a reply joins the same
// reply list, addressed to that person with an @mention.
$parent = null;
$replyTarget = null;
if ($parentId !== null) {
    $parentStmt = $pdo->prepare('SELECT cm.id, cm.user_id, cm.parent_comment_id, u.name FROM comments cm JOIN users u ON u.id = cm.user_id WHERE cm.id = ? AND cm.post_id = ?');
    $parentStmt->execute([$parentId, $postId]);
    $parent = $parentStmt->fetch();
    if (!$parent) comment_post_error('That comment cannot be replied to.', $returnToPost);
    if ($parent['parent_comment_id'] !== null) {
        $replyTarget = $parent;
        $rootStmt = $pdo->prepare('SELECT id, user_id FROM comments WHERE id = ? AND post_id = ? AND parent_comment_id IS NULL');
        $rootStmt->execute([(int)$parent['parent_comment_id'], $postId]);
        $parent = $rootStmt->fetch() ?: null;
        if (!$parent) comment_post_error('That comment cannot be replied to.', $returnToPost);
        $mention = '@' . $replyTarget['name'];
        if (!str_starts_with($comment, $mention)) {
            $comment = $mention . ' ' . $comment;
            if (mb_strlen($comment) > 2000) {
                comment_post_error('Comment must be between 1 and 2,000 characters.', $returnToPost);
            }
        }
        $parentId = (int)$parent['id'];
    }
}
// The reply form under a thread also posts root as its parent; this tells the
// server which reply inside that thread is actually being answered.
$replyToComment = (int)($_POST['reply_to_comment'] ?? 0);
if ($replyToComment > 0 && $parent && !$replyTarget) {
    $targetStmt = $pdo->prepare('SELECT cm.id, cm.user_id, cm.parent_comment_id, u.name FROM comments cm JOIN users u ON u.id = cm.user_id WHERE cm.id = ? AND cm.post_id = ? AND cm.parent_comment_id = ?');
    $targetStmt->execute([$replyToComment, $postId, (int)$parent['id']]);
    $replyTarget = $targetStmt->fetch() ?: null;
}
// The GIF sits on its own last line, where comment_body_html() turns it into
// an image instead of showing the URL.
if ($gifUrl !== null) {
    $comment = trim($comment) === '' ? $gifUrl : $comment . "\n" . $gifUrl;
}
$insert = $pdo->prepare('INSERT INTO comments (post_id, user_id, parent_comment_id, comment) VALUES (?, ?, ?, ?)');
$insert->execute([$postId, $user['id'], $parentId, $comment]);
$commentId = (int)$pdo->lastInsertId();
if ($parent) {
    $replyUserId = $replyTarget ? (int)$replyTarget['user_id'] : (int)$parent['user_id'];
    create_notification($pdo, $replyUserId, (int)$user['id'], 'reply', $postId, $commentId);
    if ((int)$post['user_id'] !== $replyUserId) create_notification($pdo, (int)$post['user_id'], (int)$user['id'], 'comment', $postId, $commentId);
} else {
    create_notification($pdo, (int)$post['user_id'], (int)$user['id'], 'comment', $postId, $commentId);
}
// @mentions reach everyone else in the thread; the post owner and reply target
// already have their notification above, so they are skipped here.
$alreadyNotified = [(int)$post['user_id']];
if ($parent) $alreadyNotified[] = $replyTarget ? (int)$replyTarget['user_id'] : (int)$parent['user_id'];
notify_mentions($pdo, $comment, (int)$user['id'], $postId, $commentId, null, $alreadyNotified);

// The page normally reloads to show the new comment; fetch instead gets the
// markup the same page would render, so the thread can update in place.
if (wants_json()) {
    $rowStmt = $pdo->prepare('SELECT cm.*, u.name AS commenter_name, u.profile_picture AS commenter_picture, u.role AS commenter_role
        FROM comments cm JOIN users u ON u.id = cm.user_id WHERE cm.id = ?');
    $rowStmt->execute([$commentId]);
    $added = $rowStmt->fetch();
    if (!$added) json_response(['ok' => false, 'error' => 'The comment was saved but could not be loaded.'], 500);

    $countStmt = $pdo->prepare('SELECT COUNT(*) FROM comments WHERE post_id = ?');
    $countStmt->execute([$postId]);
    $commentCount = (int)$countStmt->fetchColumn();
    $replyCount = null;
    if ($parentId !== null) {
        $replyStmt = $pdo->prepare('SELECT COUNT(*) FROM comments WHERE post_id = ? AND parent_comment_id = ?');
        $replyStmt->execute([$postId, (int)$parentId]);
        $replyCount = (int)$replyStmt->fetchColumn();
    }

    ob_start();
    if ($parentId !== null) {
        // A reply drops into its thread; a new root comment is a whole thread.
        render_comment_reply_row($added, $post, $user, $context, (int)$parentId, 1, $commentSort);
    } else {
        render_comment_threads([
            'roots' => [$added],
            'repliesByParent' => [],
            'replyCounts' => [(int)$commentId => 0],
            'reactions' => comment_reactions_for($pdo, [$commentId], (int)$user['id']),
            'page' => 1,
            'totalPages' => 1,
            'expandedRootId' => null,
            'sort' => $commentSort,
        ], $post, $user, $context);
    }
    $html = (string)ob_get_clean();

    json_response([
        'ok' => true,
        'comment_id' => $commentId,
        'is_reply' => $parentId !== null,
        'position' => $commentSort === 'newest' ? 'first' : 'last',
        'count' => $commentCount,
        'reply_count' => $replyCount,
        'html' => $html,
    ]);
}

flash($parent ? 'Reply added.' : 'Comment added.');
redirect($returnBase . '?id=' . $postId . '&page=' . ($parent ? $returnPage : 1) . $sortQuery . '#comment-' . $commentId);
