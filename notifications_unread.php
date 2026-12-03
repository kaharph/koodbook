<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/functions.php';

$user = current_user();
if (!$user) {
    json_response(['ok' => false, 'error' => 'Authentication required.'], 401);
}

json_response([
    'ok' => true,
    'count' => unread_notification_count($pdo, (int)$user['id']),
]);
