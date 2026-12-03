<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/functions.php';
$user = require_login();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') redirect('questions.php');
verify_csrf();
$answerId = (int)($_POST['answer_id'] ?? 0);
$returnTo = safe_return_path($_POST['return_to'] ?? '', 'questions.php');
$stmt = $pdo->prepare('SELECT a.*, p.user_id AS question_owner_id FROM answers a JOIN posts p ON p.id = a.question_post_id WHERE a.id = ?');
$stmt->execute([$answerId]);
$answer = $stmt->fetch();
if (!$answer) {
    if (wants_json()) json_response(['ok' => false, 'error' => 'That answer no longer exists.'], 404);
    flash('Answer not found.', 'error');
    redirect($returnTo);
}
// Prevent voting on own answer
if ((int)$answer['user_id'] === (int)$user['id']) {
    if (wants_json()) json_response(['ok' => false, 'error' => 'You cannot vote on your own answer.'], 400);
    flash('You cannot vote on your own answer.', 'error');
    redirect($returnTo);
}
$del = $pdo->prepare('DELETE FROM answer_votes WHERE answer_id = ? AND user_id = ?');
$del->execute([$answerId, $user['id']]);
$voted = $del->rowCount() === 0;
if ($voted) {
    $ins = $pdo->prepare('INSERT IGNORE INTO answer_votes (answer_id, user_id) VALUES (?, ?)');
    $ins->execute([$answerId, $user['id']]);
}
if (wants_json()) {
    $count = $pdo->prepare('SELECT COUNT(*) FROM answer_votes WHERE answer_id = ?');
    $count->execute([$answerId]);
    json_response(['ok' => true, 'active' => $voted, 'count' => (int)$count->fetchColumn()]);
}
redirect($returnTo . '#answer-' . $answerId);