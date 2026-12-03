<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/functions.php';
$user = require_login();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') redirect('index.php');
verify_csrf();
$target = (int)($_POST['user_id'] ?? 0);
if ($target === (int)$user['id']) redirect('profile.php?id=' . $target);
$check = $pdo->prepare('SELECT id FROM users WHERE id=?');
$check->execute([$target]);
if ($check->fetch()) {
    $del = $pdo->prepare('DELETE FROM follows WHERE follower_id=? AND followed_id=?');
    $del->execute([$user['id'], $target]);
    if (!$del->rowCount()) {
        $ins = $pdo->prepare('INSERT IGNORE INTO follows (follower_id, followed_id) VALUES (?, ?)');
        $ins->execute([$user['id'], $target]);
        if ($ins->rowCount() > 0) create_notification($pdo, $target, (int)$user['id'], 'follow');
    }
}
$returnTo = safe_return_path($_POST['return_to'] ?? '', '');
if ($returnTo !== '') redirect($returnTo);
redirect('profile.php?id=' . $target);