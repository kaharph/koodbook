<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/functions.php';

$user = require_login();
$userId = (int)$user['id'];

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('messages.php');
}
verify_csrf();

$action = (string)($_POST['action'] ?? '');
$groupId = (int)($_POST['group'] ?? 0);
$withId = (int)($_POST['with'] ?? 0);

if ($groupId > 0) {
    $group = group_conversation($pdo, $groupId, $userId);
    if (!$group) {
        flash('That group is not available.', 'error');
        redirect('messages.php');
    }
    $optionsUrl = 'conversation_options.php?group=' . $groupId;

    if ($action === 'rename') {
        $title = trim((string)($_POST['title'] ?? ''));
        if (has_styled_text($title)) {
            flash(STYLED_TEXT_MESSAGE, 'error');
            redirect($optionsUrl . '#name');
        }
        if ($title === '') {
            flash('Give the group a name.', 'error');
            redirect($optionsUrl . '#name');
        }
        if (mb_strlen($title) > 120) {
            flash('Group names can be up to 120 characters.', 'error');
            redirect($optionsUrl . '#name');
        }
        $pdo->prepare('UPDATE conversations SET title = ?, updated_at = NOW() WHERE id = ?')->execute([$title, $groupId]);
        flash('Group name updated.');
        redirect($optionsUrl);
    }

    if ($action === 'add_members') {
        $memberIds = (array)($_POST['member_ids'] ?? []);
        try {
            $added = add_group_members($pdo, $groupId, $memberIds);
            if ($added > 0) {
                flash($added === 1 ? '1 person added to the group.' : $added . ' people added to the group.');
            } else {
                flash('Choose at least one person who is not already in the group.', 'error');
            }
        } catch (InvalidArgumentException $e) {
            flash($e->getMessage(), 'error');
        }
        redirect($optionsUrl . '#add-people');
    }

    // Chat admins manage the member list: promote people, or remove them.
    if ($action === 'promote_member' || $action === 'kick_member') {
        if (!group_chat_is_admin($pdo, $groupId, $userId)) {
            flash('Only chat admins can manage group members.', 'error');
            redirect($optionsUrl . '#members');
        }
        $memberId = (int)($_POST['member_id'] ?? 0);
        if ($action === 'promote_member') {
            if (promote_group_admin($pdo, $groupId, $userId, $memberId)) {
                flash('That member is now a chat admin.');
            } else {
                flash('That member could not be promoted.', 'error');
            }
        } else {
            $memberStmt = $pdo->prepare('SELECT u.name FROM conversation_participants cp JOIN users u ON u.id = cp.user_id WHERE cp.conversation_id = ? AND cp.user_id = ?');
            $memberStmt->execute([$groupId, $memberId]);
            $memberName = trim((string)$memberStmt->fetchColumn());
            if (remove_group_member($pdo, $groupId, $userId, $memberId)) {
                flash(($memberName !== '' ? $memberName : 'That member') . ' was removed from the group.');
            } else {
                flash('That member could not be removed. You cannot remove yourself, and a group keeps at least one chat admin.', 'error');
            }
        }
        redirect($optionsUrl . '#members');
    }

    if ($action === 'delete') {
        if (delete_conversation_for_user($pdo, $groupId, $userId)) {
            // Leaving must not strand a group without a chat admin.
            ensure_group_admin($pdo, $groupId);
            flash('You left the group.');
        } else {
            flash('That group could not be left.', 'error');
        }
        redirect('messages.php');
    }

    flash('That action is not available.', 'error');
    redirect($optionsUrl);
}

if ($withId > 0 && $action === 'delete') {
    $conversationId = find_direct_conversation($pdo, $userId, $withId);
    if ($conversationId && delete_conversation_for_user($pdo, $conversationId, $userId)) {
        flash('Conversation deleted for both people.');
    } else {
        flash('That conversation is not available.', 'error');
    }
    redirect('messages.php');
}

flash('That action is not available.', 'error');
redirect('messages.php');