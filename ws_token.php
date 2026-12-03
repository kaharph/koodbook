<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/functions.php';

$user = require_login();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');

echo json_encode([
    'token' => ws_token_for_user($pdo, (int)$user['id']),
    'url' => ws_url(),
]);
