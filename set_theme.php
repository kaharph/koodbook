<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/functions.php';

$user = require_login();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit('Method not allowed.');
}

verify_csrf();

$theme = ($_POST['theme'] ?? '') === 'dark' ? 'dark' : 'light';
$stmt = $pdo->prepare('UPDATE users SET theme = ? WHERE id = ?');
$stmt->execute([$theme, $user['id']]);

json_response(['ok' => true, 'theme' => $theme]);
