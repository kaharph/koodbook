<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
$user = require_admin();

$id = (int)($_GET['id'] ?? 0);
$stmt = $pdo->prepare('SELECT m.id, m.conversation_id, m.sender_id, m.body, m.created_at, u.name AS sender_name,
        c.project_id, p.title AS project_title
    FROM messages m
    JOIN users u ON u.id = m.sender_id
    JOIN conversations c ON c.id = m.conversation_id
    LEFT JOIN posts p ON p.id = c.project_id
    WHERE m.id = ?');
$stmt->execute([$id]);
$message = $stmt->fetch();
if (!$message) {
    http_response_code(404);
    exit('Message not found.');
}

// A short window around the reported message, enough context for a decision.
$before = $pdo->prepare('SELECT m.id, m.sender_id, m.body, m.created_at, u.name AS sender_name
    FROM messages m JOIN users u ON u.id = m.sender_id
    WHERE m.conversation_id = ? AND m.id <= ? ORDER BY m.id DESC LIMIT 11');
$before->execute([(int)$message['conversation_id'], $id]);
$after = $pdo->prepare('SELECT m.id, m.sender_id, m.body, m.created_at, u.name AS sender_name
    FROM messages m JOIN users u ON u.id = m.sender_id
    WHERE m.conversation_id = ? AND m.id > ? ORDER BY m.id ASC LIMIT 10');
$after->execute([(int)$message['conversation_id'], $id]);
$context = array_merge(array_reverse($before->fetchAll()), $after->fetchAll());

$pageTitle = 'Reported message';
require __DIR__ . '/../includes/header.php';
?>
<div class="narrow">
    <?php admin_nav('admin/reports.php'); ?>

    <div class="feed-heading" style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;">
        <h2 style="margin:0;">Reported message</h2>
        <?php back_link(url('admin/reports.php'), 'Back to reports'); ?>
    </div>

    <div class="card">
        <p style="margin:0 0 4px;">
            <?php if ($message['project_id']): ?>
                Message in the project room for <a class="more-link" href="<?= e(url('project.php?id=' . (int)$message['project_id'])) ?>"><?= e($message['project_title'] ?: 'Project') ?></a>
            <?php else: ?>
                Direct message
            <?php endif; ?>
        </p>
        <p class="muted" style="margin:0;">
            From <?= e($message['sender_name']) ?> · <?= e(date('M j, Y H:i', strtotime((string)$message['created_at']))) ?>
            · read-only moderation view
        </p>
    </div>

    <div class="card" style="padding:0;margin-top:16px;">
        <div class="message-thread admin-thread">
            <?php foreach ($context as $item): ?>
                <?php $reported = (int)$item['id'] === $id; ?>
                <div class="message-row from-peer<?= $reported ? ' is-reported' : '' ?>">
                    <a class="message-sender" href="<?= e(url('profile.php?id=' . (int)$item['sender_id'])) ?>"><?= e($item['sender_name']) ?></a>
                    <div class="message-bubble"><?= e($item['body']) ?></div>
                    <div class="message-meta">
                        <?= e(date('M j, H:i', strtotime((string)$item['created_at']))) ?>
                        <?php if ($reported): ?><span class="reported-flag">Reported message</span><?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>

    <p class="muted">This view does not add you to the conversation or mark anything read.</p>
</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
