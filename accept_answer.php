<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/functions.php';
$user = require_login();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') redirect('questions.php');
verify_csrf();
$answerId = (int)($_POST['answer_id'] ?? 0);
$questionId = (int)($_POST['question_id'] ?? 0);
$remove = (bool)($_POST['remove'] ?? false);

$stmt = $pdo->prepare('SELECT a.*, p.user_id AS question_owner_id FROM answers a JOIN posts p ON p.id = a.question_post_id WHERE a.id = ? AND p.id = ?');
$stmt->execute([$answerId, $questionId]);
$answer = $stmt->fetch();
if (!$answer || (int)$answer['question_owner_id'] !== (int)$user['id']) {
    flash('Not authorized to accept this answer.', 'error');
    redirect('question.php?id=' . $questionId);
}

if ($remove) {
    $upd = $pdo->prepare('UPDATE posts SET accepted_answer_id = NULL WHERE id = ? AND user_id = ?');
    $upd->execute([$questionId, $user['id']]);
    flash('Accepted answer removed.');
} else {
    // Verify the answer belongs to this question
    if ((int)$answer['question_post_id'] !== $questionId) {
        flash('Answer does not belong to this question.', 'error');
        redirect('question.php?id=' . $questionId);
    }
    $upd = $pdo->prepare('UPDATE posts SET accepted_answer_id = ? WHERE id = ? AND user_id = ?');
    $upd->execute([$answerId, $questionId, $user['id']]);
    // Notify answer author
    if ((int)$answer['user_id'] !== (int)$user['id']) {
        create_notification($pdo, (int)$answer['user_id'], (int)$user['id'], 'answer_accepted', $questionId, null, $answerId);
    }
    flash('Answer accepted.');
}
redirect('question.php?id=' . $questionId);