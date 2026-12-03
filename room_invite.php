<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/functions.php';

$user = require_login();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') redirect('projects.php');
verify_csrf();

$projectId = (int)($_POST['project_id'] ?? 0);
$stmt = $pdo->prepare("SELECT id, user_id, visibility FROM posts WHERE id = ? AND post_type = 'project'");
$stmt->execute([$projectId]);
$project = $stmt->fetch();
if (!$project || !can_view_post($pdo, $project, $user)) {
    http_response_code(404);
    exit('Project not found.');
}

if ((int)$user['id'] !== (int)$project['user_id']) {
    flash('Only the project owner can manage room invites.', 'error');
    redirect('room.php?id=' . $projectId);
}

// Stay on the page the owner invited from (project page or room page).
$returnTo = safe_return_path($_POST['return_to'] ?? '', 'room.php?id=' . $projectId);

$room = project_room($pdo, $projectId);
$targetId = (int)($_POST['user_id'] ?? 0);
$action = (string)($_POST['action'] ?? 'invite');

if ($action === 'remove_member') {
    if (!$room) {
        flash('That person is not a member of this room.', 'error');
    } elseif ($targetId === (int)$project['user_id']) {
        flash('The project owner cannot be removed from the room.', 'error');
    } elseif (leave_project_room($pdo, (int)$room['id'], $targetId)) {
        flash('Member removed from the room.');
    } else {
        flash('That person is not a member of this room.', 'error');
    }
    redirect($returnTo);
}

if ($action === 'revoke') {
    if ($room && revoke_project_room_invite($pdo, (int)$room['id'], $targetId)) {
        $pdo->prepare("DELETE FROM notifications WHERE recipient_id = ? AND type = 'room_invite' AND post_id = ?")
            ->execute([$targetId, $projectId]);
        flash('Invite cancelled.');
    } else {
        flash('There is no pending invite for that person.', 'error');
    }
    redirect($returnTo);
}

// The first invite starts the room; no need to open it first.
$conversationId = $room ? (int)$room['id'] : get_or_create_project_room($pdo, $projectId, (int)$project['user_id']);
$active = $pdo->prepare('SELECT 1 FROM users WHERE id = ? AND status = "active"');
$active->execute([$targetId]);
if (!$active->fetchColumn()) {
    flash('That person is not available to invite.', 'error');
} elseif (invite_to_project_room($pdo, $conversationId, $targetId, (int)$user['id'])) {
    create_notification($pdo, $targetId, (int)$user['id'], 'room_invite', $projectId);
    flash('Invite sent.');
} else {
    flash('That person is already a member or has a pending invite.', 'error');
}

redirect($returnTo);
