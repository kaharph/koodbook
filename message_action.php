<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/functions.php';

$user = require_login();
$userId = (int)$user['id'];

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('messages.php');
}
verify_csrf();

$action = (string)($_POST['action'] ?? '');
$messageId = (int)($_POST['message_id'] ?? 0);
$withId = (int)($_POST['with'] ?? 0);
$projectId = (int)($_POST['project'] ?? 0);
$groupId = (int)($_POST['group'] ?? 0);
$return = $groupId > 0
    ? 'messages.php?group=' . $groupId
    : ($projectId > 0
    ? 'room.php?id=' . $projectId
    : ($withId > 0 ? 'messages.php?with=' . $withId : 'messages.php'));

if ($action === 'delete') {
    if ($messageId > 0 && delete_message($pdo, $messageId, $userId)) {
        flash('Message deleted.');
    } else {
        flash('You can only delete your own messages.', 'error');
    }
    redirect($return);
}

if ($action === 'forward') {
    $target = (int)($_POST['target'] ?? 0);
    try {
        forward_message($pdo, $messageId, $userId, $target);
        flash('Message forwarded.');
        redirect('messages.php?with=' . $target);
    } catch (InvalidArgumentException $e) {
        flash($e->getMessage(), 'error');
    }
    redirect($return);
}

flash('That message action was not recognised.', 'error');
redirect($return);
