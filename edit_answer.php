<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/functions.php';
$user = require_login();
$id = (int)($_GET['id'] ?? $_POST['answer_id'] ?? 0);
$stmt = $pdo->prepare('SELECT a.*, p.user_id AS question_owner_id FROM answers a JOIN posts p ON p.id = a.question_post_id WHERE a.id = ?');
$stmt->execute([$id]);
$answer = $stmt->fetch();
if (!$answer || (int)$answer['user_id'] !== (int)$user['id']) {
    http_response_code(404);
    exit('Answer not found or you are not allowed to edit it.');
}
$questionId = (int)$answer['question_post_id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $body = trim((string)($_POST['body'] ?? ''));
    if (has_styled_text($body)) {
        flash(STYLED_TEXT_MESSAGE, 'error');
        redirect('edit_answer.php?id=' . $id);
    }
    if ($body === '' || mb_strlen($body) > 20000) {
        flash('Answer content required (max 20,000 chars).', 'error');
        redirect('edit_answer.php?id=' . $id);
    }
    $upd = $pdo->prepare('UPDATE answers SET body = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ? AND user_id = ?');
    $upd->execute([$body, $id, $user['id']]);
    flash('Answer updated.');
    redirect('question.php?id=' . $questionId . '#answer-' . $id);
}

$pageTitle = 'Edit Answer';
require __DIR__ . '/includes/header.php';
?>
<div class="narrow">
<form class="card auth-card" method="post" data-draft-key="answer-edit-<?= (int)$id ?>">
    <h1>Edit Answer</h1>
    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
    <input type="hidden" name="answer_id" value="<?= $id ?>">
    <label>Answer<textarea name="body" maxlength="20000" required data-mention-input><?= e($answer['body']) ?></textarea></label>
    <button class="button" type="submit">Save changes</button>
    <a class="more-link" href="<?= e(url('question.php?id=' . $questionId . '#answer-' . $id)) ?>">Cancel</a>
</form>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>