<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/functions.php';

$user = require_login();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') redirect('index.php');
verify_csrf();

$tagId = (int)($_POST['tag_id'] ?? 0);
$stmt = $pdo->prepare('SELECT slug FROM tags WHERE id = ?');
$stmt->execute([$tagId]);
$slug = (string)($stmt->fetchColumn() ?: '');

$following = $slug !== '' ? toggle_tag_follow($pdo, (int)$user['id'], $tagId) : false;
if ($slug !== '') {
    flash($following ? 'Following #' . $slug . ' — it is in your sidebar.' : 'Stopped following #' . $slug . '.');
}

$returnTo = safe_return_path($_POST['return_to'] ?? '', '');
if ($returnTo !== '') redirect($returnTo);
redirect($slug !== '' ? 'index.php?tag=' . urlencode($slug) : 'index.php');
