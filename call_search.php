<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/functions.php';

// People who can be added to a running group call, behind the "Add people"
// button in the call card. With no query it lists the developers this member
// follows; a query searches all active developers by name. People already in
// the chat are left out, because they are already in it.
$user = require_login();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');

$userId = (int)$user['id'];
$conversationId = (int)($_GET['group'] ?? 0);
$query = trim((string)($_GET['q'] ?? ''));
$response = ['ok' => true, 'people' => []];

if ($conversationId <= 0 || !is_project_room_member($pdo, $conversationId, $userId)) {
    $response['ok'] = false;
    $response['error'] = 'You are not a member of this chat.';
    echo json_encode($response, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

if ($query !== '') {
    $stmt = $pdo->prepare("SELECT u.id, u.name FROM users u
        WHERE u.status = 'active' AND u.id <> ? AND u.name LIKE ?
          AND NOT EXISTS (SELECT 1 FROM conversation_participants p WHERE p.conversation_id = ? AND p.user_id = u.id)
        ORDER BY u.name
        LIMIT 20");
    $stmt->execute([$userId, '%' . $query . '%', $conversationId]);
} else {
    $stmt = $pdo->prepare("SELECT u.id, u.name FROM follows f
        JOIN users u ON u.id = f.followed_id AND u.status = 'active'
        WHERE f.follower_id = ? AND u.id <> ?
          AND NOT EXISTS (SELECT 1 FROM conversation_participants p WHERE p.conversation_id = ? AND p.user_id = u.id)
        ORDER BY u.name
        LIMIT 30");
    $stmt->execute([$userId, $userId, $conversationId]);
}

foreach ($stmt->fetchAll() as $row) {
    $response['people'][] = [
        'id' => (int)$row['id'],
        'name' => (string)$row['name'],
    ];
}

echo json_encode($response, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
