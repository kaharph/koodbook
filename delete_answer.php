<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/functions.php';
$user = require_login();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') redirect('questions.php');
verify_csrf();
$id = (int)($_POST['answer_id'] ?? 0);
$stmt = $pdo->prepare('SELECT a.*, p.user_id AS question_owner_id FROM answers a JOIN posts p ON p.id = a.question_post_id WHERE a.id = ?');
$stmt->execute([$id]);
$answer = $stmt->fetch();
if (!$answer || (int)$answer['user_id'] !== (int)$user['id']) {
    flash('Answer not found or you are not allowed to delete it.', 'error');
    redirect('questions.php');
}
$questionId = (int)$answer['question_post_id'];
$del = $pdo->prepare('DELETE FROM answers WHERE id = ? AND user_id = ?');
$del->execute([$id, $user['id']]);
flash('Answer deleted.');
redirect('question.php?id=' . $questionId);