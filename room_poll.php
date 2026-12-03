<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/functions.php';

$user = require_login();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');

$userId = (int)$user['id'];
$projectId = (int)($_GET['project'] ?? 0);
$after = (int)($_GET['after'] ?? 0);
$response = ['messages' => [], 'last_id' => $after, 'deleted_ids' => [], 'reactions' => []];

$stmt = $pdo->prepare("SELECT id, user_id, visibility FROM posts WHERE id = ? AND post_type = 'project'");
$stmt->execute([$projectId]);
$project = $stmt->fetch();
$room = $project && can_view_post($pdo, $project, $user) ? project_room($pdo, $projectId) : null;

if ($room && is_project_room_member($pdo, (int)$room['id'], $userId)) {
    mark_conversation_read($pdo, (int)$room['id'], $userId);
    $messages = $pdo->prepare('SELECT ' . message_select_sql() . ' ' . message_from_sql()
        . ' WHERE m.conversation_id = ? AND m.id > ? ORDER BY m.id ASC LIMIT 100');
    $messages->execute([(int)$room['id'], $after]);
    $rows = $messages->fetchAll();
    $extraAttachments = message_extra_attachments_for($pdo, array_column($rows, 'id'));
    foreach ($rows as $message) {
        $message = message_payload($message, [], $extraAttachments[(int)$message['id']] ?? []);
        $response['messages'][] = $message;
        $response['last_id'] = max($response['last_id'], $message['id']);
    }

    // Deletions arrive over HTTP; the poll carries the ids to blank out.
    $deleted = $pdo->prepare('SELECT id FROM messages WHERE conversation_id = ? AND deleted_at IS NOT NULL ORDER BY id DESC LIMIT 100');
    $deleted->execute([(int)$room['id']]);
    $response['deleted_ids'] = array_map('intval', $deleted->fetchAll(PDO::FETCH_COLUMN));

    // Reactions change over HTTP too, so every poll carries their current state.
    $ids = $pdo->prepare('SELECT id FROM messages WHERE conversation_id = ? ORDER BY id DESC LIMIT 100');
    $ids->execute([(int)$room['id']]);
    $response['reactions'] = message_reactions_for($pdo, $ids->fetchAll(PDO::FETCH_COLUMN), $userId);
}

echo json_encode($response, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
