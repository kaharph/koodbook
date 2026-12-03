<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/functions.php';

$user = require_login();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_response(['error' => 'Method not allowed.'], 405);
}
verify_csrf();

$commentId = (int)($_POST['comment_id'] ?? 0);
$action = (string)($_POST['action'] ?? 'like');

try {
    $state = $action === 'emoji'
        ? toggle_comment_reaction($pdo, $commentId, $user, (string)($_POST['emoji'] ?? ''))
        : toggle_comment_like($pdo, $commentId, $user);
} catch (InvalidArgumentException $e) {
    json_response(['error' => $e->getMessage()], 400);
}

json_response($state);
