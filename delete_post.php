<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/functions.php';
$user = require_login();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') redirect('index.php');
verify_csrf();
$id = (int)($_POST['post_id'] ?? 0);
require_post_owner($pdo, $id, (int)$user['id']);
$stmt = $pdo->prepare('DELETE FROM posts WHERE id = ? AND user_id = ?');
$stmt->execute([$id, $user['id']]);
flash('Post deleted.');
redirect('index.php');