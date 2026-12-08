<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/functions.php';
$user = require_login();
$userId = (int)$user['id'];
$pageTitle = 'Team rooms';

// Rooms are project conversations; only the ones this account belongs to show.
$filter = (string)($_GET['filter'] ?? 'all');
if (!in_array($filter, ['all', 'unread', 'mine'], true)) $filter = 'all';

$where = ['cp.user_id = ?', 'c.project_id IS NOT NULL'];
$params = [$userId];
if ($filter === 'unread') {
    $where[] = 'EXISTS (SELECT 1 FROM messages um WHERE um.conversation_id = c.id AND um.sender_id <> cp.user_id AND um.id > COALESCE(cp.last_read_message_id, 0))';
}
if ($filter === 'mine') {
    $where[] = 'p.user_id = ?';
    $params[] = $userId;
}

$stmt = $pdo->prepare('SELECT c.id AS conversation_id, c.project_id,
        p.title AS project_title, p.user_id AS owner_id, o.name AS owner_name,
        (SELECT COUNT(*) FROM conversation_participants cp2 WHERE cp2.conversation_id = c.id) AS member_count,
        lm.body AS last_body, lm.attachment_path AS last_attachment, lm.created_at AS last_at,
        lu.name AS last_sender,
        (SELECT COUNT(*) FROM messages um WHERE um.conversation_id = c.id AND um.sender_id <> cp.user_id
            AND um.id > COALESCE(cp.last_read_message_id, 0)) AS unread
    FROM conversation_participants cp
    JOIN conversations c ON c.id = cp.conversation_id
    JOIN posts p ON p.id = c.project_id
    JOIN users o ON o.id = p.user_id
    LEFT JOIN messages lm ON lm.id = (SELECT MAX(id) FROM messages WHERE conversation_id = c.id)
    LEFT JOIN users lu ON lu.id = lm.sender_id
    WHERE ' . implode(' AND ', $where) . '
    ORDER BY COALESCE(lm.created_at, c.updated_at) DESC');
$stmt->execute($params);
$rooms = $stmt->fetchAll();

require __DIR__ . '/includes/header.php';
?>
<div class="narrow">
    <?php feed_back_link(); ?>
    <div class="feed-heading" id="rooms"><h2>Team rooms</h2><span><?= count($rooms) ?> room<?= count($rooms) === 1 ? '' : 's' ?></span></div>

    <nav class="type-tabs" aria-label="Filter team rooms">
        <a class="type-tab <?= $filter === 'all' ? 'active' : '' ?>" href="<?= e(url('rooms.php')) ?>#rooms"<?= $filter === 'all' ? ' aria-current="page"' : '' ?>>All rooms</a>
        <a class="type-tab <?= $filter === 'unread' ? 'active' : '' ?>" href="<?= e(url('rooms.php?filter=unread')) ?>#rooms"<?= $filter === 'unread' ? ' aria-current="page"' : '' ?>>Unread</a>
        <a class="type-tab <?= $filter === 'mine' ? 'active' : '' ?>" href="<?= e(url('rooms.php?filter=mine')) ?>#rooms"<?= $filter === 'mine' ? ' aria-current="page"' : '' ?>>Created by me</a>
    </nav>

    <?php if (!$rooms): ?>
        <div class="card empty-state">
            <?php if ($filter !== 'all'): ?>
                <p>No rooms match this filter.</p>
                <p style="margin-top:12px;"><a class="more-link" href="<?= e(url('rooms.php')) ?>#rooms">Show all rooms</a></p>
            <?php else: ?>
                <p>No team rooms yet.</p>
                <p style="margin-top:12px;">Every project has a room for its team. Start one from a project you own, or accept an invite.</p>
                <a class="button" href="<?= e(url('projects.php')) ?>" style="margin-top:16px;">Browse projects</a>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <?php foreach ($rooms as $room): ?>
        <?php
        $preview = message_preview_text((string)$room['last_body'], !empty($room['last_attachment']));
        if ($preview === '') {
            $preview = 'No messages yet';
        } elseif ($preview === 'Attachment') {
            $preview = 'Sent a photo or file';
        }
        $preview = mb_strimwidth($preview, 0, 90, '…');
        ?>
        <a class="card room-list-item" href="<?= e(url('room.php?id=' . (int)$room['project_id'])) ?>">
            <span class="room-list-icon" aria-hidden="true"><?= icon('users') ?></span>
            <span class="room-list-body">
                <span class="room-list-title">
                    <strong><?= e($room['project_title'] !== '' ? $room['project_title'] : 'Team room') ?></strong>
                    <?php if ((int)$room['unread'] > 0): ?><span class="room-list-unread"><?= (int)$room['unread'] > 9 ? '9+' : (int)$room['unread'] ?> new</span><?php endif; ?>
                </span>
                <span class="room-list-meta"><?= (int)$room['member_count'] ?> member<?= (int)$room['member_count'] === 1 ? '' : 's' ?> · owned by <?= e($room['owner_name']) ?><?php if ($room['last_at']): ?> · <?= e(time_ago($room['last_at'])) ?><?php endif; ?></span>
                <span class="room-list-preview"><?php if (!empty($room['last_sender']) && $preview !== 'No messages yet'): ?><strong><?= e($room['last_sender']) ?>:</strong> <?php endif; ?><?= e($preview) ?></span>
            </span>
        </a>
    <?php endforeach; ?>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>
