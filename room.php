<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/functions.php';

$user = require_login();
$userId = (int)$user['id'];
$projectId = (int)($_GET['id'] ?? 0);

$stmt = $pdo->prepare("SELECT p.id, p.user_id, p.title, p.visibility, u.name AS author_name, u.role AS author_role
    FROM posts p JOIN users u ON u.id = p.user_id
    WHERE p.id = ? AND p.post_type = 'project'");
$stmt->execute([$projectId]);
$project = $stmt->fetch();
if (!$project || !can_view_post($pdo, $project, $user)) {
    http_response_code(404);
    exit('Project not found.');
}
$isOwner = $userId === (int)$project['user_id'];

// Send a message when JavaScript is unavailable. Fetch posts get the stored
// message back, so a send that never reached the socket is not lost.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $clientId = (string)($_POST['client_id'] ?? '');
    $asJson = wants_json();
    $replyTo = (int)($_POST['reply_to'] ?? 0);
    $sent = null;
    $error = null;
    // Flood guard shared with the socket path: one budget per signed-in user.
    if (!rate_limit_attempt($pdo, 'chat_send', 120, 60, 'user:' . $userId)) {
        $limitMessage = 'You are sending messages too quickly. Please slow down.';
        if ($asJson) json_response(['ok' => false, 'error' => $limitMessage, 'client_id' => $clientId], 429);
        flash($limitMessage, 'error');
        redirect('room.php?id=' . $projectId);
    }
    $room = project_room($pdo, $projectId);
    if (!$room) {
        $error = 'Start the room before posting.';
    } elseif (!is_project_room_member($pdo, (int)$room['id'], $userId)) {
        $error = 'Join the room before posting.';
    } else {
        try {
            $attachments = store_chat_attachments($_FILES['attachments'] ?? $_FILES['attachment'] ?? null, $_POST['attachment_kind'] ?? null);
            $sent = send_room_message($pdo, (int)$room['id'], $userId, (string)($_POST['body'] ?? ''), $attachments, $replyTo, $clientId);
        } catch (InvalidArgumentException $e) {
            $error = $e->getMessage();
        }
    }
    $replyDropped = !$error && $replyTo > 0 && empty($sent['reply']);
    if ($asJson) {
        if ($error !== null) json_response(['ok' => false, 'error' => $error, 'client_id' => $clientId], 422);
        json_response([
            'ok' => true,
            'message' => $sent,
            'client_id' => $clientId,
            'reply_dropped' => $replyDropped,
        ]);
    }
    if ($error !== null) {
        flash($error, 'error');
    } elseif ($replyDropped) {
        flash('The message you replied to was deleted, so it was sent without the quote.', 'error');
    }
    redirect('room.php?id=' . $projectId);
}

$room = project_room($pdo, $projectId);
$isMember = $room ? is_project_room_member($pdo, (int)$room['id'], $userId) : false;
$members = $room ? room_members($pdo, (int)$room['id']) : [];
$memberCount = count($members);
$thread = [];
$reactions = [];
$extraAttachments = [];
$invite = $room && !$isMember ? room_invite_for($pdo, (int)$room['id'], $userId) : null;
$inviteQ = $isOwner && $isMember ? trim((string)($_GET['invite_q'] ?? '')) : '';
$inviteCandidates = $inviteQ !== '' ? room_invite_candidates($pdo, (int)$room['id'], $inviteQ) : [];
$pendingInvites = $isOwner && $isMember ? room_invites($pdo, (int)$room['id']) : [];

if ($room && $isMember) {
    mark_conversation_read($pdo, (int)$room['id'], $userId);
    $threadStmt = $pdo->prepare('SELECT ' . message_select_sql() . ' ' . message_from_sql()
        . ' WHERE m.conversation_id = ? ORDER BY m.id DESC LIMIT 100');
    $threadStmt->execute([(int)$room['id']]);
    $thread = array_reverse($threadStmt->fetchAll());
    $reactions = message_reactions_for($pdo, array_column($thread, 'id'), $userId);
    $extraAttachments = message_extra_attachments_for($pdo, array_column($thread, 'id'));
}

$replyDraft = ($room && $isMember && (int)($_GET['reply'] ?? 0) > 0)
    ? reply_draft_for($pdo, (int)$room['id'], (int)$_GET['reply'])
    : null;

$roomConfig = null;
if ($room && $isMember) {
    $roomConfig = [
        'userId' => $userId,
        'projectId' => $projectId,
        'conversationId' => (int)$room['id'],
        'memberIds' => array_map(static fn(array $member): int => (int)$member['id'], $members),
        'wsUrl' => ws_url(),
        'token' => ws_token_for_user($pdo, $userId),
        'tokenUrl' => url('ws_token.php'),
        'userName' => (string)$user['name'],
        'iceServers' => call_ice_servers(),
        // Must match WS_ROOM_CALL_MAX in ws-server.php.
        'callLimit' => 6,
        'pollUrl' => url('room_poll.php'),
        'lastMessageId' => $thread ? (int)end($thread)['id'] : 0,
    ];
}

$pageTitle = 'Project room · ' . ($project['title'] ?: 'Project');
require __DIR__ . '/includes/header.php';
?>
<div class="narrow">
    <div class="room-head card">
        <div class="room-head-main">
            <?php back_link(url('project.php?id=' . $projectId), $project['title'] ?: 'Project'); ?>
            <h1>Project room</h1>
            <p class="room-subtitle">Team chat for <strong><?= e($project['title'] ?: 'this project') ?></strong> by <?= user_name($project['author_name'], $project['author_role'] ?? null) ?>.
                <?php if ($room): ?><span class="room-online" data-room-online hidden></span><?php endif; ?>
            </p>
        </div>
        <div class="room-head-actions">
            <?php if ($members): ?>
                <div class="room-members" aria-label="<?= $memberCount ?> member<?= $memberCount === 1 ? '' : 's' ?>">
                    <?php foreach (array_slice($members, 0, 4) as $member): ?>
                        <a href="<?= e(url('profile.php?id=' . (int)$member['id'])) ?>" title="<?= e($member['name']) ?>">
                            <?= avatar_html($member['profile_picture'], $member['name'], 'avatar avatar-tiny') ?>
                        </a>
                    <?php endforeach; ?>
                    <?php if ($memberCount > 4): ?><span class="room-member-more">+<?= $memberCount - 4 ?></span><?php endif; ?>
                </div>
            <?php endif; ?>
            <?php if ($isMember): ?>
                <span class="room-count"><?= $memberCount ?> member<?= $memberCount === 1 ? '' : 's' ?></span>
                <button class="button button-small" type="button" data-room-call-start title="Start a group video call"><?= icon('video') ?> <span>Video call</span></button>
                <?php if (!$isOwner): ?>
                    <form action="<?= e(url('room_join.php')) ?>" method="post">
                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                        <input type="hidden" name="project_id" value="<?= $projectId ?>">
                        <input type="hidden" name="action" value="leave">
                        <button class="button button-small button-secondary" type="submit">Leave room</button>
                    </form>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($isMember): ?>
        <section class="card room-call" data-room-call hidden aria-label="Group video call">
            <div class="room-call-head">
                <h2>Group video call</h2>
                <span class="room-call-status" data-room-call-status role="status" aria-live="polite">Starting…</span>
            </div>
            <div class="room-call-grid" data-room-call-grid></div>
            <div class="room-call-bar">
                <button class="button button-small button-secondary" type="button" data-room-call-mute aria-pressed="false" title="Mute microphone" aria-label="Mute microphone"><span data-icon-mic><?= icon('mic') ?></span><span data-icon-mic-off hidden><?= icon('mic-off') ?></span></button>
                <button class="button button-small button-secondary" type="button" data-room-call-camera aria-pressed="false" title="Turn camera off" aria-label="Turn camera off"><span data-icon-video><?= icon('video') ?></span><span data-icon-video-off hidden><?= icon('video-off') ?></span></button>
                <button class="button button-small room-call-leave" type="button" data-room-call-leave title="Leave the call"><?= icon('hangup') ?> <span>Leave call</span></button>
            </div>
        </section>
    <?php endif; ?>

    <section class="card room-panel">
        <?php if (!$isMember): ?>
            <div class="room-intro">
                <?php if ($invite): ?>
                    <h2>You're invited</h2>
                    <p><strong><?= e($invite['inviter_name']) ?></strong> invited you to the team room for <strong><?= e($project['title'] ?: 'this project') ?></strong>. Join to read the thread and talk with the team.</p>
                    <form action="<?= e(url('room_join.php')) ?>" method="post">
                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                        <input type="hidden" name="project_id" value="<?= $projectId ?>">
                        <input type="hidden" name="action" value="accept">
                        <button class="button" type="submit"><?= icon('users') ?> Join the room</button>
                    </form>
                <?php elseif ($isOwner): ?>
                    <h2>Start the team room</h2>
                    <p>This is where everyone collaborating on <strong><?= e($project['title'] ?: 'this project') ?></strong> can talk in one thread — feedback, tasks, links, and decisions.</p>
                    <form action="<?= e(url('room_join.php')) ?>" method="post">
                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                        <input type="hidden" name="project_id" value="<?= $projectId ?>">
                        <input type="hidden" name="action" value="start">
                        <button class="button" type="submit"><?= icon('users') ?> Start the room</button>
                    </form>
                    <p class="room-note">After starting, invite the teammates you want in the room.</p>
                <?php else: ?>
                    <h2>Invite-only room</h2>
                    <p><?= user_name($project['author_name'], $project['author_role'] ?? null) ?> decides who joins this team room. Ask them for an invite.</p>
                    <?php if ($members): ?>
                        <p class="muted">Currently talking: <?= e(implode(', ', array_column($members, 'name'))) ?></p>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        <?php else: ?>
            <div class="message-thread room-thread" data-room-thread aria-live="polite" aria-label="Project room conversation">
                <?php if (!$thread): ?>
                    <p class="message-thread-empty">No messages yet. Kick off the conversation with your team.</p>
                <?php endif; ?>
                <?php foreach ($thread as $message): $message = message_payload($message, $reactions, $extraAttachments[(int)$message['id']] ?? []); ?>
                    <?php $mine = (int)$message['sender_id'] === $userId; ?>
                    <?php $actionsHtml = message_actions_html($message, $userId, ['project' => $projectId]); ?>
                    <?php $hasMediaStack = str_contains((string)$message['attachment_html'], 'message-media-stack'); ?>
                    <div class="message-row <?= $mine ? 'from-me' : 'from-peer' ?>" data-message-id="<?= (int)$message['id'] ?>">
                        <?php if (!$mine): ?>
                            <a class="message-sender" href="<?= e(url('profile.php?id=' . (int)$message['sender_id'])) ?>"><?= user_name($message['sender_name'], $message['sender_role'] ?? null) ?></a>
                        <?php endif; ?>
                        <div class="message-bubble"><?php if ($message['deleted']): ?><em class="message-deleted">This message was deleted</em><?php else: ?><?= message_reply_html($message, $mine) ?><?php if (trim((string)$message['body']) !== ''): ?><?= e($message['body']) ?><?php endif; ?><?= $message['attachment_html'] ?><?= $actionsHtml ?><?php endif; ?></div>
                        <?= message_reactions_html($message) ?>

                        <div class="message-meta"><?= e(date('H:i', strtotime((string)$message['created_at']))) ?></div>
                    </div>
                <?php endforeach; ?>
            </div>

            <p class="message-typing" data-typing hidden></p>

            <div class="message-reply-bar" data-reply-bar<?= $replyDraft ? '' : ' hidden' ?>>
                <div class="message-reply-body">
                    <span class="message-reply-label"><?= $replyDraft ? 'You reply to ' . e($replyDraft['sender_name']) : 'You reply to' ?></span>
                    <span class="message-reply-preview" data-reply-bar-preview><?= $replyDraft ? message_reply_preview_html($replyDraft) : '' ?></span>
                </div>
                <button class="message-reply-cancel" type="button" data-reply-cancel aria-label="Cancel reply">×</button>
            </div>

            <form class="message-form" method="post" action="<?= e(url('room.php?id=' . $projectId)) ?>" enctype="multipart/form-data" data-room-form>
                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="reply_to" value="<?= (int)($replyDraft['id'] ?? 0) ?>" data-reply-input>
                <input type="hidden" name="attachment_kind" value="" data-attachment-kind>
                <div class="composer-stage" data-composer-stage hidden>
                    <div class="composer-files" data-composer-files></div>
                    <label class="composer-add" for="chat-attachment" title="Add another photo or file" aria-label="Add another photo or file"><?= icon('plus') ?><span>Add more</span></label>
                </div>
                <div class="composer-input" data-composer-input>
                    <div class="message-composer-field">
                        <textarea name="body" maxlength="2000" placeholder="Message the team…" aria-label="Message the team"></textarea>
                    </div>
                    <div class="message-composer-actions">
                        <div class="emoji-picker-wrap">
                        <button class="message-icon-button message-emoji" type="button" data-emoji-toggle aria-expanded="false" title="Insert emoji" aria-label="Insert emoji"><?= icon('smile') ?></button>
                        <div class="emoji-picker" data-emoji-picker hidden></div>
                    </div>
                    <button class="message-icon-button message-voice" type="button" data-voice-record aria-pressed="false" hidden title="Record a voice note (max 2 minutes)" aria-label="Record a voice note">
                        <?= icon('mic') ?>
                    </button>
                    <label class="message-icon-button message-attach" title="Attach photos or files (up to 6, max 25 MB each)" aria-label="Attach photos or files">
                        <input id="chat-attachment" class="upload-input" type="file" name="attachments[]" multiple accept="image/*,video/*,audio/*,.pdf,.zip,.txt,.md,.csv,.json,.doc,.docx,.xls,.xlsx,.ppt,.pptx" aria-label="Attach photos or files">
                        <?= icon('paperclip') ?>
                    </label>
                    <button class="message-icon-button message-send" type="submit" title="Send" aria-label="Send"><?= icon('send') ?></button>
                    </div>
                </div>
                <div class="composer-recording" data-composer-recording hidden>
                    <button class="message-icon-button composer-stop" type="button" data-record-stop title="Stop recording" aria-label="Stop recording"><?= icon('stop') ?></button>
                    <div class="composer-recording-bar">
                        <span class="composer-recording-dot" aria-hidden="true"></span>
                        <span class="composer-recording-label">Recording</span>
                        <span class="composer-recording-time" data-record-time>0:00</span>
                    </div>
                    <button class="message-icon-button message-send" type="button" data-record-send title="Send voice note" aria-label="Send voice note"><?= icon('send') ?></button>
                    <button class="message-icon-button composer-cancel" type="button" data-record-cancel title="Cancel recording" aria-label="Cancel recording"><?= icon('close') ?></button>
                </div>
            </form>
            <p class="message-status" data-voice-status role="status" aria-live="polite" hidden></p>
            <p class="message-status" data-connection-status role="status" aria-live="polite">Connecting…</p>

            <?php if ($isOwner): ?>
                <?php $ownerId = (int)$project['user_id']; $invitePage = 'room.php'; $inviteReturn = 'room.php?id=' . $projectId; require __DIR__ . '/includes/room_invite_panel.php'; ?>
            <?php endif; ?>
        <?php endif; ?>
    </section>
</div>
<?php if ($roomConfig): ?>
<script type="application/json" id="room-config"><?= json_encode($roomConfig, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
<script src="<?= e(url('assets/composer.js')) ?>?v=<?= e(is_file(__DIR__ . '/assets/composer.js') ? (string)filemtime(__DIR__ . '/assets/composer.js') : '1') ?>" defer></script>
<script src="<?= e(url('assets/reactions.js')) ?>?v=<?= e(is_file(__DIR__ . '/assets/reactions.js') ? (string)filemtime(__DIR__ . '/assets/reactions.js') : '1') ?>" defer></script>
<script src="<?= e(url('assets/message-actions.js')) ?>?v=<?= e(is_file(__DIR__ . '/assets/message-actions.js') ? (string)filemtime(__DIR__ . '/assets/message-actions.js') : '1') ?>" defer></script>
<script src="<?= e(url('assets/chat-delivery.js')) ?>?v=<?= e(is_file(__DIR__ . '/assets/chat-delivery.js') ? (string)filemtime(__DIR__ . '/assets/chat-delivery.js') : '1') ?>" defer></script>
<script src="<?= e(url('assets/room.js')) ?>?v=<?= e(is_file(__DIR__ . '/assets/room.js') ? (string)filemtime(__DIR__ . '/assets/room.js') : '1') ?>" defer></script>
<script src="<?= e(url('assets/room-call.js')) ?>?v=<?= e(is_file(__DIR__ . '/assets/room-call.js') ? (string)filemtime(__DIR__ . '/assets/room-call.js') : '1') ?>" defer></script>
<?php endif; ?>
<?php require __DIR__ . '/includes/footer.php'; ?>
