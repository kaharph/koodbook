<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/functions.php';

$user = require_login();
$userId = (int)$user['id'];

$groupId = (int)($_GET['group'] ?? $_POST['group_id'] ?? 0);
$group = $groupId > 0 ? group_conversation($pdo, $groupId, $userId) : null;
if ($groupId > 0 && !$group) {
    flash('That group could not be found.', 'error');
    redirect('messages.php');
}

// Progressive enhancement: this POST path is what runs without JavaScript.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $replyTo = (int)($_POST['reply_to'] ?? 0);
    $to = (int)($_POST['to'] ?? 0);
    $clientId = (string)($_POST['client_id'] ?? '');
    // A GIF chosen in the chat picker rides on the message's last line, where the
    // bubble renders it as media. Only giphy.com is accepted.
    $gifUrl = giphy_url((string)($_POST['gif_url'] ?? ''));
    if (trim((string)($_POST['gif_url'] ?? '')) !== '' && $gifUrl === null) {
        $gifMessage = 'That GIF could not be sent. Pick one from the GIF picker.';
        if (wants_json()) json_response(['ok' => false, 'error' => $gifMessage, 'client_id' => $clientId], 422);
        flash($gifMessage, 'error');
        redirect($group ? 'messages.php?group=' . (int)$group['id'] : 'messages.php' . ((int)($_POST['to'] ?? 0) > 0 ? '?with=' . (int)$_POST['to'] : ''));
    }
    $bodyText = (string)($_POST['body'] ?? '');
    if ($gifUrl !== null) $bodyText = trim($bodyText) === '' ? $gifUrl : rtrim($bodyText) . "\n" . $gifUrl;
    // Fetch posts get the stored message back, so the chat can confirm a send
    // that never reached the socket instead of losing it.
    $asJson = wants_json();
    $sent = null;
    // Flood guard shared with the socket path: one budget per signed-in user.
    if (!rate_limit_attempt($pdo, 'chat_send', 120, 60, 'user:' . $userId)) {
        $limitMessage = 'You are sending messages too quickly. Please slow down.';
        if ($asJson) json_response(['ok' => false, 'error' => $limitMessage, 'client_id' => $clientId], 429);
        flash($limitMessage, 'error');
        redirect($group ? 'messages.php?group=' . (int)$group['id'] : 'messages.php' . ($to > 0 ? '?with=' . $to : ''));
    }
    try {
        $attachments = store_chat_attachments($_FILES['attachments'] ?? $_FILES['attachment'] ?? null, $_POST['attachment_kind'] ?? null);
        $sent = $group
            ? send_group_message($pdo, (int)$group['id'], $userId, $bodyText, $attachments, $replyTo, $clientId)
            : send_direct_message($pdo, $userId, $to, $bodyText, $attachments, $replyTo, $clientId);
    } catch (InvalidArgumentException $e) {
        if ($asJson) json_response(['ok' => false, 'error' => $e->getMessage(), 'client_id' => $clientId], 422);
        flash($e->getMessage(), 'error');
        redirect($group ? 'messages.php?group=' . (int)$group['id'] : 'messages.php' . ($to > 0 ? '?with=' . $to : ''));
    }
    $replyDropped = $replyTo > 0 && empty($sent['reply']);
    if ($asJson) {
        json_response([
            'ok' => true,
            'message' => $sent,
            'client_id' => $clientId,
            'reply_dropped' => $replyDropped,
        ]);
    }
    if ($group) {
        if ($replyDropped) flash('The message you replied to was deleted, so it was sent without the quote.', 'error');
        redirect('messages.php?group=' . (int)$group['id']);
    }
    if ($replyDropped) {
        flash('The message you replied to was deleted, so it was sent without the quote.', 'error');
    } else {
        flash('Message sent.');
    }
    redirect('messages.php' . ($to > 0 ? '?with=' . $to : ''));
}

$withId = (int)($_GET['with'] ?? 0);
$peer = null;
$conversationId = null;
$thread = [];
$peerLastReadId = 0;
$reactions = [];
$extraAttachments = [];

if ($group) {
    $conversationId = (int)$group['id'];
    mark_conversation_read($pdo, $conversationId, $userId);
    $threadStmt = $pdo->prepare('SELECT ' . message_select_sql() . ' ' . message_from_sql()
        . ' WHERE m.conversation_id = ? ORDER BY m.id DESC LIMIT 100');
    $threadStmt->execute([$conversationId]);
    $thread = array_reverse($threadStmt->fetchAll());
    $reactions = message_reactions_for($pdo, array_column($thread, 'id'), $userId);
    $extraAttachments = message_extra_attachments_for($pdo, array_column($thread, 'id'));
} elseif ($withId > 0) {
    if ($withId === $userId) redirect('messages.php');
    $peerStmt = $pdo->prepare("SELECT id, name, role, profile_picture, headline FROM users WHERE id = ? AND status = 'active'");
    $peerStmt->execute([$withId]);
    $peer = $peerStmt->fetch();
    if (!$peer) {
        flash('That developer could not be found.', 'error');
        redirect('messages.php');
    }
    $conversationId = find_direct_conversation($pdo, $userId, $withId);
    if ($conversationId !== null) {
        mark_conversation_read($pdo, $conversationId, $userId);
        $threadStmt = $pdo->prepare('SELECT ' . message_select_sql() . ' ' . message_from_sql()
            . ' WHERE m.conversation_id = ? ORDER BY m.id DESC LIMIT 100');
        $threadStmt->execute([$conversationId]);
        $thread = array_reverse($threadStmt->fetchAll());
        $reactions = message_reactions_for($pdo, array_column($thread, 'id'), $userId);
        $extraAttachments = message_extra_attachments_for($pdo, array_column($thread, 'id'));
        $readStmt = $pdo->prepare('SELECT last_read_message_id FROM conversation_participants WHERE conversation_id = ? AND user_id = ?');
        $readStmt->execute([$conversationId, $withId]);
        $peerLastReadId = (int)$readStmt->fetchColumn();
    }
}

$groupMembers = $group ? room_members($pdo, (int)$group['id']) : [];

// "Seen" goes after the newest message the other person has read.
$peerLastReadId = $peerLastReadId ?? 0;
$lastSeenId = 0;
foreach ($thread as $message) {
    if ((int)$message['sender_id'] === $userId && (int)$message['id'] <= $peerLastReadId) {
        $lastSeenId = (int)$message['id'];
    }
}

$replyDraft = (($peer || $group) && $conversationId !== null && (int)($_GET['reply'] ?? 0) > 0)
    ? reply_draft_for($pdo, (int)$conversationId, (int)$_GET['reply'])
    : null;

$conversations = direct_conversations($pdo, $userId);
foreach ($conversations as &$conversation) $conversation['kind'] = 'direct';
unset($conversation);
$groups = group_conversations($pdo, $userId);
foreach ($groups as &$groupConversation) $groupConversation['kind'] = 'group';
unset($groupConversation);
$groupAvatarMembers = $groups ? group_avatar_members($pdo, array_map('intval', array_column($groups, 'id')), 2) : [];
$conversations = array_merge($conversations, $groups);
usort($conversations, static function (array $a, array $b): int {
    return strcmp((string)($b['last_at'] ?? $b['updated_at'] ?? ''), (string)($a['last_at'] ?? $a['updated_at'] ?? ''));
});

$messagingConfig = [
    'userId' => $userId,
    'peerId' => $peer ? (int)$peer['id'] : 0,
    'peerName' => $peer ? (string)$peer['name'] : '',
    'wsUrl' => ws_url(),
    'token' => $peer ? ws_token_for_user($pdo, $userId) : '',
    'tokenUrl' => url('ws_token.php'),
    'pollUrl' => url('messages_poll.php'),
    'callIceServers' => call_ice_servers(),
    'lastMessageId' => $thread ? (int)end($thread)['id'] : 0,
];

$groupConfig = null;
if ($group) {
    $groupConfig = [
        'userId' => $userId,
        'groupId' => (int)$group['id'],
        'conversationId' => (int)$group['id'],
        'memberIds' => array_map(static fn(array $member): int => (int)$member['id'], $groupMembers),
        'projectId' => 0,
        'wsUrl' => ws_url(),
        'token' => ws_token_for_user($pdo, $userId),
        'tokenUrl' => url('ws_token.php'),
        'pollUrl' => url('messages_poll.php'),
        'userName' => (string)$user['name'],
        'iceServers' => call_ice_servers(),
        // Must match WS_ROOM_CALL_MAX in ws-server.php.
        'callLimit' => 6,
        'lastMessageId' => $thread ? (int)end($thread)['id'] : 0,
    ];
}

$pageTitle = $group ? $group['title'] : ($peer ? 'Chat with ' . $peer['name'] : 'Messages');
require __DIR__ . '/includes/header.php';
?>
<?php feed_back_link(); ?>
<div class="messages-layout">
    <aside class="card messages-inbox" aria-label="Conversations">
        <div class="messages-inbox-head">
            <h2>Messages</h2>
            <span class="muted"><?= count($conversations) ?></span>
        </div>
        <details class="new-chat" id="new-chat-picker" data-new-chat>
            <summary class="new-chat-toggle"><?= icon('plus') ?><span>New message</span></summary>
            <div class="new-chat-body">
                <p class="new-chat-hint">Search for a developer to start a conversation.</p>
                <form class="new-chat-form" action="<?= e(url('search.php')) ?>" method="get" role="search">
                    <input type="hidden" name="type" value="users">
                    <input class="new-chat-search" type="search" name="q" placeholder="Search developers…"
                           aria-label="Search developers to message" autocomplete="off" data-new-chat-input>
                </form>
                <div class="new-chat-results" data-new-chat-results hidden></div>
            </div>
        </details>
        <a class="new-chat-group-link" href="<?= e(url('group_create.php')) ?>"><?= icon('users') ?> New group</a>
        <?php if (!$conversations): ?>
            <p class="messages-inbox-empty">No conversations yet. Search above, or choose <strong>Message</strong> on a developer's profile.</p>
        <?php endif; ?>
        <?php foreach ($conversations as $conversation): ?>
            <?php $isGroupConversation = ($conversation['kind'] ?? 'direct') === 'group'; ?>
            <?php $preview = message_preview_text((string)$conversation['last_body'], !empty($conversation['last_attachment']));
            if ($preview === '' && $isGroupConversation) $preview = $conversation['last_at'] ? 'Message deleted' : 'Group created';
            $isActive = $isGroupConversation
                ? ($group && (int)$group['id'] === (int)$conversation['id'])
                : ($peer && (int)$peer['id'] === (int)$conversation['peer_id']);
            $conversationUrl = $isGroupConversation
                ? 'messages.php?group=' . (int)$conversation['id']
                : 'messages.php?with=' . (int)$conversation['peer_id'];
            ?>
            <div class="conversation-row <?= $isActive ? 'active' : '' ?>">
            <a class="conversation <?= $isActive ? 'active' : '' ?>" href="<?= e(url($conversationUrl)) ?>">
                <?php if ($isGroupConversation): ?>
                    <?= group_avatar_stack_html($groupAvatarMembers[(int)$conversation['id']] ?? [], 'conversation-group-avatar') ?>
                <?php else: ?>
                    <?= avatar_html($conversation['peer_picture'], $conversation['peer_name'], 'avatar avatar-small') ?>
                <?php endif; ?>
                <span class="conversation-body">
                    <span class="conversation-top">
                        <strong title="<?= e($isGroupConversation ? $conversation['title'] : $conversation['peer_name']) ?>"><?= $isGroupConversation ? e($conversation['title']) : user_name($conversation['peer_name'], $conversation['peer_role'] ?? null) ?></strong>
                        <?php if ($isGroupConversation): ?>
                            <span class="conversation-member-count"><?= (int)$conversation['member_count'] ?> members</span>
                        <?php endif; ?>
                        <small><?= e(($conversation['last_at'] ?? $conversation['updated_at'] ?? null) ? time_ago($conversation['last_at'] ?? $conversation['updated_at']) : '') ?></small>
                    </span>
                    <span class="conversation-preview">
                        <?php if ($isGroupConversation): ?>
                            <?php if (!empty($conversation['last_sender'])): ?><?= (int)$conversation['last_sender'] === $userId ? 'You: ' : e((string)($conversation['last_sender_name'] ?? 'Member') . ': ') ?><?php endif; ?>
                        <?php else: ?>
                            <?= (int)$conversation['last_sender'] === $userId ? 'You: ' : '' ?>
                        <?php endif; ?>
                        <?= e(mb_strimwidth($preview, 0, 60, '…')) ?>
                    </span>
                </span>
                <?php if ((int)$conversation['unread'] > 0): ?>
                    <span class="conversation-unread"><?= (int)$conversation['unread'] > 9 ? '9+' : (int)$conversation['unread'] ?></span>
                <?php endif; ?>
            </a>
            <details class="conversation-list-menu">
                <summary class="conversation-list-menu-trigger" title="Conversation options" aria-label="Conversation options" aria-haspopup="true"><?= icon('more') ?></summary>
                <div class="conversation-menu-panel conversation-list-panel">
                    <?php if ($isGroupConversation): ?>
                        <a class="conversation-menu-item" href="<?= e(url('conversation_options.php?group=' . (int)$conversation['id'] . '#name')) ?>"><?= icon('edit') ?> Change name</a>
                        <a class="conversation-menu-item" href="<?= e(url('conversation_options.php?group=' . (int)$conversation['id'] . '#add-people')) ?>"><?= icon('user-plus') ?> Add people</a>
                        <a class="conversation-menu-item" href="<?= e(url('conversation_media.php?group=' . (int)$conversation['id'])) ?>"><?= icon('image') ?> Photos, files &amp; links</a>
                        <div class="conversation-menu-divider"></div>
                        <form method="post" action="<?= e(url('conversation_action.php')) ?>" data-confirm="Leave <?= e($conversation['title']) ?>? You will stop receiving its messages.">
                            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                            <input type="hidden" name="action" value="delete">
                            <input type="hidden" name="group" value="<?= (int)$conversation['id'] ?>">
                            <button class="conversation-menu-item is-danger" type="submit"><?= icon('trash') ?> Leave group</button>
                        </form>
                    <?php else: ?>
                        <a class="conversation-menu-item" href="<?= e(url('conversation_media.php?with=' . (int)$conversation['peer_id'])) ?>"><?= icon('image') ?> Photos, files &amp; links</a>
                        <a class="conversation-menu-item" href="<?= e(url('group_create.php?with=' . (int)$conversation['peer_id'])) ?>"><?= icon('users') ?> Create a group with <?= e($conversation['peer_name']) ?></a>
                        <div class="conversation-menu-divider"></div>
                        <form method="post" action="<?= e(url('conversation_action.php')) ?>" data-confirm="Delete this conversation for both people? This removes the messages for you and <?= e($conversation['peer_name']) ?>.">
                            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                            <input type="hidden" name="action" value="delete">
                            <input type="hidden" name="with" value="<?= (int)$conversation['peer_id'] ?>">
                            <button class="conversation-menu-item is-danger" type="submit"><?= icon('trash') ?> Delete conversation</button>
                        </form>
                    <?php endif; ?>
                </div>
            </details>
            </div>
        <?php endforeach; ?>
    </aside>

    <section class="card message-panel<?= ($peer || $group) ? '' : ' is-empty' ?>">
        <?php if ($peer || $group): ?>
            <?php if ($group): ?>
            <header class="message-panel-head">
                <?= group_avatar_stack_html($groupAvatarMembers[(int)$group['id']] ?? [], 'group-chat-avatar') ?>
                <div class="message-panel-peer">
                    <strong title="<?= e($group['title']) ?>"><?= e($group['title']) ?></strong>
                    <small>Group chat · <?= count($groupMembers) ?> member<?= count($groupMembers) === 1 ? '' : 's' ?></small>
                </div>
                <span class="room-online" data-room-online hidden></span>
                <?php if ($groupMembers): ?>
                    <div class="room-members" aria-label="<?= count($groupMembers) ?> members">
                        <?php foreach (array_slice($groupMembers, 0, 4) as $member): ?>
                            <a href="<?= e(url('profile.php?id=' . (int)$member['id'])) ?>" title="<?= e($member['name']) ?>">
                                <?= avatar_html($member['profile_picture'], $member['name'], 'avatar avatar-tiny') ?>
                            </a>
                        <?php endforeach; ?>
                        <?php if (count($groupMembers) > 4): ?><span class="room-member-more">+<?= count($groupMembers) - 4 ?></span><?php endif; ?>
                    </div>
                <?php endif; ?>
                <button class="message-icon-button" type="button" data-room-call-start title="Start a group video call" aria-label="Start a group video call with <?= e($group['title']) ?>"><?= icon('video') ?></button>
                <details class="conversation-menu">
                    <summary class="message-icon-button" title="Conversation options" aria-label="Conversation options"><?= icon('more') ?></summary>
                    <div class="conversation-menu-panel">
                        <a class="conversation-menu-item" href="<?= e(url('conversation_options.php?group=' . (int)$group['id'] . '#name')) ?>"><?= icon('edit') ?> Change name</a>
                        <a class="conversation-menu-item" href="<?= e(url('conversation_options.php?group=' . (int)$group['id'] . '#add-people')) ?>"><?= icon('user-plus') ?> Add people</a>
                        <a class="conversation-menu-item" href="<?= e(url('conversation_media.php?group=' . (int)$group['id'])) ?>"><?= icon('image') ?> Photos, files &amp; links</a>
                        <div class="conversation-menu-divider"></div>
                        <form method="post" action="<?= e(url('conversation_action.php')) ?>" data-confirm="Leave <?= e($group['title']) ?>? You will stop receiving its messages.">
                            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                            <input type="hidden" name="action" value="delete">
                            <input type="hidden" name="group" value="<?= (int)$group['id'] ?>">
                            <button class="conversation-menu-item is-danger" type="submit"><?= icon('trash') ?> Leave group</button>
                        </form>
                    </div>
                </details>
            </header>
            <?php require __DIR__ . '/includes/room_call_panel.php'; ?>
            <?php else: ?>
            <header class="message-panel-head">
                <?= avatar_html($peer['profile_picture'], $peer['name'], 'avatar avatar-small') ?>
                <div class="message-panel-peer">
                    <a href="<?= e(url('profile.php?id=' . (int)$peer['id'])) ?>"><strong title="<?= e($peer['name']) ?>"><?= user_name($peer['name'], $peer['role'] ?? null) ?></strong></a>
                    <?php if (!empty($peer['headline'])): ?><small><?= e($peer['headline']) ?></small><?php endif; ?>
                </div>
                <span class="presence" data-peer-status><span class="presence-dot" data-peer-presence aria-hidden="true"></span><span data-peer-status-text>Offline</span></span>
                <button class="message-icon-button message-call" type="button" data-call-start title="Start a video call" aria-label="Start a video call with <?= e($peer['name']) ?>"><?= icon('video') ?></button>
                <details class="conversation-menu">
                    <summary class="message-icon-button" title="Conversation options" aria-label="Conversation options"><?= icon('more') ?></summary>
                    <div class="conversation-menu-panel">
                        <a class="conversation-menu-item" href="<?= e(url('conversation_media.php?with=' . (int)$peer['id'])) ?>"><?= icon('image') ?> Photos, files &amp; links</a>
                        <a class="conversation-menu-item" href="<?= e(url('group_create.php?with=' . (int)$peer['id'])) ?>"><?= icon('users') ?> Create a group with <?= e($peer['name']) ?></a>
                        <?php if ($conversationId !== null): ?>
                            <div class="conversation-menu-divider"></div>
                            <form method="post" action="<?= e(url('conversation_action.php')) ?>" data-confirm="Delete this conversation for both people? This removes the messages for you and <?= e($peer['name']) ?>.">
                                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                <input type="hidden" name="action" value="delete">
                                <input type="hidden" name="with" value="<?= (int)$peer['id'] ?>">
                                <button class="conversation-menu-item is-danger" type="submit"><?= icon('trash') ?> Delete conversation</button>
                            </form>
                        <?php endif; ?>
                    </div>
                </details>
            </header>
            <?php endif; ?>

            <div class="message-thread<?= $group ? ' room-thread' : '' ?>" <?= $group ? 'data-room-thread' : 'data-message-thread' ?> aria-live="polite" aria-label="<?= $group ? 'Group chat ' . e($group['title']) : 'Conversation with ' . e($peer['name']) ?>">
                <?php if (!$thread): ?>
                    <p class="message-thread-empty"><?= $group ? 'This is the start of ' . e($group['title']) . '. Say hello to the group.' : 'This is the start of your conversation with ' . e($peer['name']) . '. Say hello.' ?></p>
                <?php endif; ?>
                <?php foreach ($thread as $message): $message = message_payload($message, $reactions, $extraAttachments[(int)$message['id']] ?? []); ?>
                    <?php $mine = (int)$message['sender_id'] === $userId; ?>
                    <?php $callLog = call_log_data((string)$message['body']); ?>
                    <?php $actionsHtml = $callLog ? '' : message_actions_html($message, $userId, $group ? ['group' => (int)$group['id']] : ['with' => (int)$peer['id']]); ?>
                    <?php $hasMediaStack = str_contains((string)$message['attachment_html'], 'message-media-stack'); ?>
                    <div class="message-row <?= $mine ? 'from-me' : 'from-peer' ?>" data-message-id="<?= (int)$message['id'] ?>">
                        <?php if ($group && !$mine): ?>
                            <a class="message-sender" href="<?= e(url('profile.php?id=' . (int)$message['sender_id'])) ?>"><?= user_name($message['sender_name'], $message['sender_role'] ?? null) ?></a>
                        <?php endif; ?>
                        <div class="message-bubble"><?php if ($message['deleted']): ?><em class="message-deleted">This message was deleted</em><?php else: ?><?= message_reply_html($message, $mine) ?><?php if ($callLog): ?><?= call_log_html($callLog, $mine) ?><?php elseif (trim((string)$message['body']) !== ''): ?><?= message_body_html((string)$message['body']) ?><?php endif; ?><?= $message['attachment_html'] ?><?= $actionsHtml ?><?php endif; ?></div>
                        <?= message_reactions_html($message) ?>
                        <div class="message-meta">
                            <?= e(date('H:i', strtotime((string)$message['created_at']))) ?>
                            <?php if (!$group && $mine && (int)$message['id'] === $lastSeenId): ?><span class="message-seen" data-seen>Seen</span><?php endif; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>

            <p class="message-typing" data-typing hidden><?= $group ? '' : e($peer['name']) . ' is typing…' ?></p>

            <div class="message-reply-bar" data-reply-bar<?= $replyDraft ? '' : ' hidden' ?>>
                <div class="message-reply-body">
                    <span class="message-reply-label"><?= $replyDraft ? 'You reply to ' . e($replyDraft['sender_name']) : 'You reply to' ?></span>
                    <span class="message-reply-preview" data-reply-bar-preview><?= $replyDraft ? message_reply_preview_html($replyDraft) : '' ?></span>
                </div>
                <button class="message-reply-cancel" type="button" data-reply-cancel aria-label="Cancel reply">×</button>
            </div>

            <form class="message-form" method="post" action="<?= e(url($group ? 'messages.php?group=' . (int)$group['id'] : 'messages.php')) ?>" enctype="multipart/form-data" <?= $group ? 'data-room-form' : 'data-message-form' ?>>
                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                <?php if ($group): ?>
                    <input type="hidden" name="group_id" value="<?= (int)$group['id'] ?>">
                <?php else: ?>
                    <input type="hidden" name="to" value="<?= (int)$peer['id'] ?>">
                <?php endif; ?>
                <input type="hidden" name="reply_to" value="<?= (int)($replyDraft['id'] ?? 0) ?>" data-reply-input>
                <input type="hidden" name="attachment_kind" value="" data-attachment-kind>
                <div class="composer-stage" data-composer-stage hidden>
                    <div class="composer-files" data-composer-files></div>
                    <label class="composer-add" for="chat-attachment" title="Add another photo or file" aria-label="Add another photo or file"><?= icon('plus') ?><span>Add more</span></label>
                </div>
                <div class="composer-input" data-composer-input>
                    <div class="message-composer-field">
                        <textarea name="body" maxlength="2000" placeholder="Message <?= e($group ? $group['title'] : $peer['name']) ?>…" aria-label="Message"></textarea>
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
                        <?= gif_picker() ?>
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

            <?php if ($peer): ?>
            <div class="call-overlay" data-call-overlay hidden>
                <div class="call-card" role="dialog" aria-modal="true" aria-label="Video call with <?= e($peer['name']) ?>">
                    <div class="call-stage">
                        <video class="call-remote" data-call-remote autoplay playsinline></video>
                        <video class="call-local" data-call-local autoplay playsinline muted></video>
                        <p class="call-placeholder" data-call-placeholder hidden></p>
                    </div>
                    <div class="call-bar">
                        <span class="call-title" data-call-title>Call</span>
                        <div class="call-actions">
                            <button class="message-icon-button call-accept" type="button" data-call-accept hidden title="Accept call" aria-label="Accept call"><?= icon('video') ?></button>
                            <button class="message-icon-button call-decline" type="button" data-call-decline hidden title="Decline call" aria-label="Decline call"><?= icon('hangup') ?></button>
                            <button class="message-icon-button" type="button" data-call-mute hidden aria-pressed="false" title="Mute microphone" aria-label="Mute microphone"><span data-icon-mic><?= icon('mic') ?></span><span data-icon-mic-off hidden><?= icon('mic-off') ?></span></button>
                            <button class="message-icon-button" type="button" data-call-camera hidden aria-pressed="false" title="Turn camera off" aria-label="Turn camera off"><span data-icon-video><?= icon('video') ?></span><span data-icon-video-off hidden><?= icon('video-off') ?></span></button>
                            <button class="message-icon-button call-hangup" type="button" data-call-hangup hidden title="Hang up" aria-label="Hang up"><?= icon('hangup') ?></button>
                        </div>
                        <p class="call-note" data-call-note hidden></p>
                    </div>
                </div>
            </div>
            <?php endif; ?>
        <?php else: ?>
            <div class="message-empty-state">
                <h2><?= $conversations ? 'Select a conversation' : 'Start a conversation' ?></h2>
                <p><?= $conversations ? 'Pick a conversation from your inbox, or start a new chat or group.' : 'Search for a developer by name, or start a group with a few people.' ?></p>
                <button class="button message-empty-new" type="button" data-new-chat-open aria-controls="new-chat-picker" aria-expanded="false"><?= icon('plus') ?> New message</button>
                <a class="button button-secondary message-empty-new" href="<?= e(url('group_create.php')) ?>"><?= icon('users') ?> New group</a>
                <noscript><a class="button message-empty-new" href="<?= e(url('developers.php')) ?>"><?= icon('plus') ?> New message</a></noscript>
            </div>
        <?php endif; ?>
    </section>
</div>
<script src="<?= e(url('assets/new-chat.js')) ?>?v=<?= e(is_file(__DIR__ . '/assets/new-chat.js') ? (string)filemtime(__DIR__ . '/assets/new-chat.js') : '1') ?>" defer></script>
<?php if ($peer): ?>
<script type="application/json" id="messaging-config"><?= json_encode($messagingConfig, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
<script src="<?= e(url('assets/composer.js')) ?>?v=<?= e(is_file(__DIR__ . '/assets/composer.js') ? (string)filemtime(__DIR__ . '/assets/composer.js') : '1') ?>" defer></script>
<script src="<?= e(url('assets/reactions.js')) ?>?v=<?= e(is_file(__DIR__ . '/assets/reactions.js') ? (string)filemtime(__DIR__ . '/assets/reactions.js') : '1') ?>" defer></script>
<script src="<?= e(url('assets/message-actions.js')) ?>?v=<?= e(is_file(__DIR__ . '/assets/message-actions.js') ? (string)filemtime(__DIR__ . '/assets/message-actions.js') : '1') ?>" defer></script>
<script src="<?= e(url('assets/chat-delivery.js')) ?>?v=<?= e(is_file(__DIR__ . '/assets/chat-delivery.js') ? (string)filemtime(__DIR__ . '/assets/chat-delivery.js') : '1') ?>" defer></script>
<script src="<?= e(url('assets/messages.js')) ?>?v=<?= e(is_file(__DIR__ . '/assets/messages.js') ? (string)filemtime(__DIR__ . '/assets/messages.js') : '1') ?>" defer></script>
<script src="<?= e(url('assets/call.js')) ?>?v=<?= e(is_file(__DIR__ . '/assets/call.js') ? (string)filemtime(__DIR__ . '/assets/call.js') : '1') ?>" defer></script>
<?php elseif ($group): ?>
<script type="application/json" id="room-config"><?= json_encode($groupConfig, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
<script src="<?= e(url('assets/composer.js')) ?>?v=<?= e(is_file(__DIR__ . '/assets/composer.js') ? (string)filemtime(__DIR__ . '/assets/composer.js') : '1') ?>" defer></script>
<script src="<?= e(url('assets/reactions.js')) ?>?v=<?= e(is_file(__DIR__ . '/assets/reactions.js') ? (string)filemtime(__DIR__ . '/assets/reactions.js') : '1') ?>" defer></script>
<script src="<?= e(url('assets/message-actions.js')) ?>?v=<?= e(is_file(__DIR__ . '/assets/message-actions.js') ? (string)filemtime(__DIR__ . '/assets/message-actions.js') : '1') ?>" defer></script>
<script src="<?= e(url('assets/chat-delivery.js')) ?>?v=<?= e(is_file(__DIR__ . '/assets/chat-delivery.js') ? (string)filemtime(__DIR__ . '/assets/chat-delivery.js') : '1') ?>" defer></script>
<script src="<?= e(url('assets/room.js')) ?>?v=<?= e(is_file(__DIR__ . '/assets/room.js') ? (string)filemtime(__DIR__ . '/assets/room.js') : '1') ?>" defer></script>
<script src="<?= e(url('assets/room-call.js')) ?>?v=<?= e(is_file(__DIR__ . '/assets/room-call.js') ? (string)filemtime(__DIR__ . '/assets/room-call.js') : '1') ?>" defer></script>
<?php endif; ?>
<?php require __DIR__ . '/includes/footer.php'; ?>
