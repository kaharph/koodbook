<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/functions.php';

$user = require_login();
$userId = (int)$user['id'];
$wantsJson = str_contains(strtolower((string)($_SERVER['HTTP_ACCEPT'] ?? '')), 'application/json');

$projectId = (int)($_POST['project'] ?? 0);
$withId = (int)($_POST['with'] ?? 0);
$groupId = (int)($_POST['group'] ?? 0);
$return = $groupId > 0
    ? 'messages.php?group=' . $groupId
    : ($projectId > 0
    ? 'room.php?id=' . $projectId
    : ($withId > 0 ? 'messages.php?with=' . $withId : 'messages.php'));

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    if ($wantsJson) {
        http_response_code(405);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error' => 'Method not allowed.']);
        exit;
    }
    redirect($return);
}
verify_csrf();

try {
    $reactions = toggle_message_reaction(
        $pdo,
        (int)($_POST['message_id'] ?? 0),
        $userId,
        (string)($_POST['emoji'] ?? '')
    );
} catch (InvalidArgumentException $e) {
    if ($wantsJson) {
        http_response_code(400);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        exit;
    }
    flash($e->getMessage(), 'error');
    redirect($return);
}

if ($wantsJson) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, private');
    echo json_encode(['reactions' => $reactions], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

// No JavaScript: the reaction is saved and the thread simply reloads.
redirect($return);
