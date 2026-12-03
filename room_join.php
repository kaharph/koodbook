<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/functions.php';

$user = require_login();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') redirect('projects.php');
verify_csrf();

$projectId = (int)($_POST['project_id'] ?? 0);
$action = (string)($_POST['action'] ?? 'accept');

$stmt = $pdo->prepare("SELECT id, user_id, visibility FROM posts WHERE id = ? AND post_type = 'project'");
$stmt->execute([$projectId]);
$project = $stmt->fetch();
if (!$project || !can_view_post($pdo, $project, $user)) {
    http_response_code(404);
    exit('Project not found.');
}

$userId = (int)$user['id'];
$isOwner = $userId === (int)$project['user_id'];
$room = project_room($pdo, $projectId);

if ($action === 'leave') {
    if (!$room || !is_project_room_member($pdo, (int)$room['id'], $userId)) {
        flash('You are not a member of this room.', 'error');
    } elseif (!leave_project_room($pdo, (int)$room['id'], $userId)) {
        flash('The project owner cannot leave the room.', 'error');
    } else {
        flash('You left the project room.');
    }
} elseif ($action === 'start') {
    if (!$isOwner) {
        flash('Only the project owner can start the room.', 'error');
    } else {
        $conversationId = get_or_create_project_room($pdo, $projectId, (int)$project['user_id']);
        join_project_room($pdo, $conversationId, $userId);
        flash('Room started. Invite your team.');
    }
} elseif (!$room) {
    flash('This room has not been started yet.', 'error');
} elseif (accept_room_invite($pdo, (int)$room['id'], $userId)) {
    // The invite notification has served its purpose once the invite is accepted.
    $pdo->prepare("UPDATE notifications SET is_read = 1 WHERE recipient_id = ? AND type = 'room_invite' AND post_id = ?")
        ->execute([$userId, $projectId]);
    flash('You joined the project room.');
} else {
    flash('You need an invite from the project owner to join this room.', 'error');
}

redirect('room.php?id=' . $projectId);
