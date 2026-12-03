<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/functions.php';

// Lightweight unread count used by the live badge on the Messages icon.
$user = require_login();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');

echo json_encode(['count' => unread_message_count($pdo, (int)$user['id'])]);
