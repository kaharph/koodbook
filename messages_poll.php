<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/functions.php';

// Polling fallback for browsers whose WebSocket connection is unavailable.
$user = require_login();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');

$userId = (int)$user['id'];
$withId = (int)($_GET['with'] ?? 0);
$conversationId = (int)($_GET['conversation'] ?? 0);
$after = (int)($_GET['after'] ?? 0);
$response = ['messages' => [], 'last_id' => $after, 'deleted_ids' => [], 'reactions' => []];

if ($conversationId > 0) {
    if (!is_conversation_member($pdo, $conversationId, $userId)) $conversationId = 0;
} elseif ($withId > 0 && $withId !== $userId) {
    $conversationId = (int)(find_direct_conversation($pdo, $userId, $withId) ?? 0);
}

if ($conversationId > 0) {
        mark_conversation_read($pdo, $conversationId, $userId);
        $stmt = $pdo->prepare('SELECT ' . message_select_sql() . ' ' . message_from_sql()
            . ' WHERE m.conversation_id = ? AND m.id > ? ORDER BY m.id ASC LIMIT 100');
        $stmt->execute([$conversationId, $after]);
        $rows = $stmt->fetchAll();
        $extraAttachments = message_extra_attachments_for($pdo, array_column($rows, 'id'));
        foreach ($rows as $message) {
            $message = message_payload($message, [], $extraAttachments[(int)$message['id']] ?? []);
            $response['messages'][] = $message;
            $response['last_id'] = max($response['last_id'], $message['id']);
        }

        // Deletions happen over HTTP, so tell the other side which rows to blank.
        $deleted = $pdo->prepare('SELECT id FROM messages WHERE conversation_id = ? AND deleted_at IS NOT NULL ORDER BY id DESC LIMIT 100');
        $deleted->execute([$conversationId]);
        $response['deleted_ids'] = array_map('intval', $deleted->fetchAll(PDO::FETCH_COLUMN));

        // Reactions change over HTTP too, so every poll carries their current state.
        $ids = $pdo->prepare('SELECT id FROM messages WHERE conversation_id = ? ORDER BY id DESC LIMIT 100');
        $ids->execute([$conversationId]);
        $response['reactions'] = message_reactions_for($pdo, $ids->fetchAll(PDO::FETCH_COLUMN), $userId);

}

echo json_encode($response, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
