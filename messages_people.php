<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/functions.php';

// People search behind the "New message" picker in the messages sidebar.
$user = require_login();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');

$userId = (int)$user['id'];
$q = trim((string)($_GET['q'] ?? ''));
$response = ['ok' => true, 'people' => []];

if ($q !== '') {
    $like = '%' . $q . '%';
    $stmt = $pdo->prepare("SELECT id, name, headline, profile_picture FROM users
        WHERE status = 'active' AND id <> ? AND (name LIKE ? OR headline LIKE ?)
        ORDER BY (name LIKE ?) DESC, name ASC
        LIMIT 8");
    $stmt->execute([$userId, $like, $like, $q . '%']);
    foreach ($stmt->fetchAll() as $row) {
        $response['people'][] = [
            'id' => (int)$row['id'],
            'name' => (string)$row['name'],
            'headline' => (string)($row['headline'] ?? ''),
            'avatar' => avatar_html($row['profile_picture'], (string)$row['name'], 'avatar avatar-small'),
            'url' => url('messages.php?with=' . (int)$row['id']),
        ];
    }
}

echo json_encode($response, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
