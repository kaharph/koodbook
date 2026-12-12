<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/functions.php';

$user = require_login();
$id = (int)($_GET['id'] ?? $_POST['comment_id'] ?? 0);
$context = (string)($_GET['context'] ?? $_POST['context'] ?? 'post');
if (!in_array($context, ['post', 'project', 'snippet'], true)) $context = 'post';
$page = max(1, (int)($_GET['page'] ?? $_POST['page'] ?? 1));

$stmt = $pdo->prepare('
    SELECT cm.*, p.id AS post_id, p.title AS post_title, p.post_type, p.user_id AS post_owner_id
    FROM comments cm
    JOIN posts p ON p.id = cm.post_id
    WHERE cm.id = ?
');
$stmt->execute([$id]);
$comment = $stmt->fetch();

if (!$comment || (int)$comment['user_id'] !== (int)$user['id']) {
    http_response_code(404);
    exit('Comment not found or you are not allowed to edit it.');
}

$postId = (int)$comment['post_id'];
$isReply = !empty($comment['parent_comment_id']);
$commentSort = normalise_comment_sort($_GET['comments'] ?? $_POST['comment_sort'] ?? '', 'newest');
$sortQuery = $commentSort !== 'newest' ? '&comments=' . urlencode($commentSort) : '';
$backPath = $context . '.php?id=' . $postId . '&page=' . $page . $sortQuery;
$editPath = 'edit_comment.php?id=' . $id . '&context=' . urlencode($context) . '&page=' . $page . $sortQuery;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $body = trim((string)($_POST['comment'] ?? ''));
    if (has_styled_text($body)) {
        flash(STYLED_TEXT_MESSAGE, 'error');
        redirect($editPath);
    }
    if ($body === '' || mb_strlen($body) > 2000) {
        flash('Comment must be between 1 and 2,000 characters.', 'error');
        redirect($editPath);
    }
    $update = $pdo->prepare('UPDATE comments SET comment = ? WHERE id = ? AND user_id = ?');
    $update->execute([$body, $id, $user['id']]);
    flash($isReply ? 'Reply updated.' : 'Comment updated.');
    redirect($backPath . '#comment-' . $id);
}

$pageTitle = $isReply ? 'Edit Reply' : 'Edit Comment';
require __DIR__ . '/includes/header.php';
?>
<div class="narrow">
<form class="card auth-card" method="post" action="<?= e(url($editPath)) ?>" data-draft-key="comment-edit-<?= (int)$id ?>">
    <h1><?= $isReply ? 'Edit reply' : 'Edit comment' ?></h1>
    <p class="muted" style="margin-top:-8px;">
        On <a class="more-link" href="<?= e(url($backPath . '#comment-' . $id)) ?>"><?= e($comment['post_title'] ?: ucfirst($comment['post_type'])) ?></a>
    </p>
    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
    <input type="hidden" name="comment_id" value="<?= $id ?>">
    <input type="hidden" name="context" value="<?= e($context) ?>">
    <input type="hidden" name="page" value="<?= $page ?>">
    <input type="hidden" name="comment_sort" value="<?= e($commentSort) ?>">
    <label><?= $isReply ? 'Reply' : 'Comment' ?><textarea name="comment" maxlength="2000" required data-emoji-input data-mention-input><?= e($comment['comment']) ?></textarea></label>
    <div class="form-actions">
        <?= emoji_picker() ?>
        <a class="button button-secondary" href="<?= e(url($backPath . '#comment-' . $id)) ?>">Cancel</a>
        <button class="button" type="submit">Save changes</button>
    </div>
</form>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>
