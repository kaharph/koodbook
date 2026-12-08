<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/functions.php';

$user = require_login();
$userId = (int)$user['id'];
$messageId = (int)($_GET['id'] ?? 0);
$message = $messageId > 0 ? message_for_viewer($pdo, $messageId, $userId) : null;
if (!$message) {
    http_response_code(404);
    exit('Message not found.');
}

$withId = (int)($_GET['with'] ?? 0);
$projectId = (int)($_GET['project'] ?? 0);
$groupId = (int)($_GET['group'] ?? 0);
$back = $groupId > 0
    ? url('messages.php?group=' . $groupId)
    : ($projectId > 0
    ? url('room.php?id=' . $projectId)
    : ($withId > 0 ? url('messages.php?with=' . $withId) : url('messages.php')));
$deleted = $message['deleted_at'] !== null;
$preview = message_snippet((string)$message['body'], (string)($message['attachment_path'] ?? ''), 300);
$conversations = direct_conversations($pdo, $userId);

$pageTitle = 'Forward message';
require __DIR__ . '/includes/header.php';
?>
<div class="forward-card card">
    <h1>Forward message</h1>
    <div class="forward-preview">
        <strong><?= e($message['sender_name']) ?></strong>
        <p><?= e($preview) ?></p>
    </div>

    <?php if ($deleted): ?>
        <p class="muted">This message was deleted, so it cannot be forwarded.</p>
        <a class="button button-secondary" href="<?= e($back) ?>">Back</a>
    <?php elseif (!$conversations): ?>
        <p class="muted">You need an existing conversation to forward to. Start a chat from a developer's profile first.</p>
        <a class="button button-secondary" href="<?= e($back) ?>">Back</a>
    <?php else: ?>
        <form method="post" action="<?= e(url('message_action.php')) ?>">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="forward">
            <input type="hidden" name="message_id" value="<?= (int)$message['id'] ?>">
            <input type="hidden" name="with" value="<?= $withId ?>">
            <input type="hidden" name="project" value="<?= $projectId ?>">
            <input type="hidden" name="group" value="<?= $groupId ?>">

            <fieldset class="forward-list">
                <legend>Send to</legend>
                <?php foreach ($conversations as $conversation): ?>
                    <label class="forward-option">
                        <input type="radio" name="target" value="<?= (int)$conversation['peer_id'] ?>" required>
                        <?= avatar_html($conversation['peer_picture'], $conversation['peer_name'], 'avatar avatar-small') ?>
                        <span class="forward-option-body">
                            <strong><?= e($conversation['peer_name']) ?></strong>
                            <small><?= e(mb_strimwidth(message_preview_text((string)$conversation['last_body']) ?: 'No messages yet', 0, 60, '…')) ?></small>
                        </span>
                    </label>
                <?php endforeach; ?>
            </fieldset>

            <div class="forward-actions">
                <button class="button" type="submit"><?= icon('share') ?> Forward</button>
                <a class="button button-secondary" href="<?= e($back) ?>">Cancel</a>
            </div>
        </form>
    <?php endif; ?>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>
