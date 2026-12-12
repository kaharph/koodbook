<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/functions.php';

// People a running one-to-one call can add, behind the "Add people" button in
// the call card: the developers this person already chats with. Adding one
// makes a new group chat for the three people; the one-to-one chat is not
// changed.
$user = require_login();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');

$userId = (int)$user['id'];
$peerId = (int)($_GET['with'] ?? 0);
$response = ['ok' => true, 'people' => []];

if ($peerId > 0 && $peerId !== $userId) {
    $stmt = $pdo->prepare("SELECT u.id, u.name
        FROM conversation_participants mine
        JOIN conversation_participants other ON other.conversation_id = mine.conversation_id
        JOIN conversations c ON c.id = mine.conversation_id AND c.project_id IS NULL
        JOIN users u ON u.id = other.user_id AND u.status = 'active'
        WHERE mine.user_id = ? AND other.user_id <> ? AND other.user_id <> mine.user_id
        GROUP BY u.id, u.name
        ORDER BY u.name
        LIMIT 50");
    $stmt->execute([$userId, $peerId]);
    foreach ($stmt->fetchAll() as $row) {
        $response['people'][] = [
            'id' => (int)$row['id'],
            'name' => (string)$row['name'],
        ];
    }
}

echo json_encode($response, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
