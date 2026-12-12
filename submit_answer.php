<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/functions.php';
$user = require_login();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') redirect('questions.php');
verify_csrf();
if (!rate_limit_attempt($pdo, 'answer', 20, 3600, 'user:' . $user['id'])) {
    flash(rate_limit_message('answer'), 'error');
    redirect('questions.php');
}
$questionId = (int)($_POST['question_id'] ?? 0);
$body = trim((string)($_POST['body'] ?? ''));
$returnTo = safe_return_path($_POST['return_to'] ?? '', 'questions.php');
if (has_styled_text($body)) {
    flash(STYLED_TEXT_MESSAGE, 'error');
    redirect($returnTo);
}
if ($body === '' || mb_strlen($body) > 20000) {
    flash('Answer must be between 1 and 20,000 characters.', 'error');
    redirect($returnTo);
}
$qStmt = $pdo->prepare('SELECT id, user_id FROM posts WHERE id = ? AND post_type = "question"');
$qStmt->execute([$questionId]);
$question = $qStmt->fetch();
if (!$question) { flash('Question not found.', 'error'); redirect('questions.php'); }
$ins = $pdo->prepare('INSERT INTO answers (question_post_id, user_id, body) VALUES (?, ?, ?)');
$ins->execute([$questionId, $user['id'], $body]);
$answerId = (int)$pdo->lastInsertId();
// Notify question author
if ((int)$question['user_id'] !== (int)$user['id']) {
    create_notification($pdo, (int)$question['user_id'], (int)$user['id'], 'answer', $questionId, null, $answerId);
}
// @mentions in the answer notify others; the question author already knows.
notify_mentions($pdo, $body, (int)$user['id'], $questionId, null, $answerId, [(int)$question['user_id']]);
flash('Answer submitted.');
redirect($returnTo . '#answer-' . $answerId);