<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/functions.php';
$user = require_login();

// Filter tabs: each entry lists the notification types it covers.
$filters = [
    'all' => ['label' => 'All', 'types' => [], 'empty' => 'You have no notifications yet.'],
    'unread' => ['label' => 'Unread', 'types' => [], 'unread_only' => true, 'empty' => 'You are all caught up — nothing unread.'],
    'likes' => ['label' => 'Likes', 'types' => ['like'], 'empty' => 'No likes yet.'],
    'comments' => ['label' => 'Comments', 'types' => ['comment', 'reply'], 'empty' => 'No comments or replies yet.'],
    'mentions' => ['label' => 'Mentions', 'types' => ['mention'], 'empty' => 'No mentions yet.'],
    'follows' => ['label' => 'Follows', 'types' => ['follow'], 'empty' => 'No new followers yet.'],
    'answers' => ['label' => 'Answers', 'types' => ['answer', 'answer_accepted'], 'empty' => 'No answers yet.'],
];
$filter = (string)($_POST['filter'] ?? $_GET['filter'] ?? 'all');
if (!isset($filters[$filter])) $filter = 'all';
$filterQuery = $filter === 'all' ? [] : ['filter' => $filter];
$filterUrl = 'notifications.php' . ($filterQuery ? '?' . http_build_query($filterQuery) : '');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    if (($_POST['action'] ?? '') === 'delete') {
        $deleteId = (int)($_POST['notification_id'] ?? 0);
        $delete = $pdo->prepare('DELETE FROM notifications WHERE id = ? AND recipient_id = ?');
        $delete->execute([$deleteId, $user['id']]);
        if ($delete->rowCount()) {
            flash('Notification deleted.');
        } else {
            flash('That notification no longer exists.', 'error');
        }
    } elseif (($_POST['action'] ?? '') === 'delete_all') {
        $deleteAll = $pdo->prepare('DELETE FROM notifications WHERE recipient_id = ?');
        $deleteAll->execute([$user['id']]);
        $removed = $deleteAll->rowCount();
        flash($removed ? 'All notifications deleted.' : 'You have no notifications to delete.');
    } else {
        $mark = $pdo->prepare('UPDATE notifications SET is_read = 1 WHERE recipient_id = ? AND is_read = 0');
        $mark->execute([$user['id']]);
    }
    redirect($filterUrl);
}
// Opening a grouped digest marks every matching unread item as read.
if (isset($_GET['read_group'])) {
    $groupType = (string)$_GET['read_group'];
    $groupPostId = isset($_GET['post_id']) && (int)$_GET['post_id'] > 0 ? (int)$_GET['post_id'] : null;
    if (in_array($groupType, ['like', 'comment', 'reply', 'answer', 'follow'], true)) {
        $groupWhere = 'recipient_id = ? AND type = ?';
        $groupParams = [(int)$user['id'], $groupType];
        if ($groupPostId !== null) {
            $groupWhere .= ' AND post_id = ?';
            $groupParams[] = $groupPostId;
        } else {
            $groupWhere .= ' AND post_id IS NULL';
        }
        $pdo->prepare("UPDATE notifications SET is_read = 1 WHERE $groupWhere AND is_read = 0")->execute($groupParams);
        $latest = $pdo->prepare("SELECT id, type, actor_id, post_id, comment_id, answer_id FROM notifications WHERE $groupWhere ORDER BY id DESC LIMIT 1");
        $latest->execute($groupParams);
        $opened = $latest->fetch();
        if ($opened) redirect(notification_link($opened));
    }
    redirect($filterUrl);
}
// Opening a notification marks that single item as read, then forwards to its target.
if (isset($_GET['read'])) {
    $readId = (int)$_GET['read'];
    if ($readId > 0) {
        $pdo->prepare('UPDATE notifications SET is_read = 1 WHERE id = ? AND recipient_id = ?')
            ->execute([$readId, $user['id']]);
        $find = $pdo->prepare('SELECT id, type, actor_id, post_id, comment_id, answer_id FROM notifications WHERE id = ? AND recipient_id = ?');
        $find->execute([$readId, $user['id']]);
        $opened = $find->fetch();
        if ($opened) redirect(notification_link($opened));
    }
    redirect($filterUrl);
}

$where = 'n.recipient_id = ?';
$params = [(int)$user['id']];
if (!empty($filters[$filter]['unread_only'])) {
    $where .= ' AND n.is_read = 0';
} elseif ($filters[$filter]['types']) {
    $where .= ' AND n.type IN (' . implode(',', array_fill(0, count($filters[$filter]['types']), '?')) . ')';
    $params = array_merge($params, $filters[$filter]['types']);
}

$page = max(1, (int)($_GET['page'] ?? 1));
$limit = 30; $offset = ($page - 1) * $limit;
$count = $pdo->prepare("SELECT COUNT(*) FROM notifications n WHERE $where");
$count->execute($params);
$total = (int)$count->fetchColumn();
$totalPages = max(1, (int)ceil($total / $limit));
$stmt = $pdo->prepare("SELECT n.id, n.actor_id, n.type, n.post_id, n.comment_id, n.answer_id, n.is_read, n.created_at, n.message, a.name AS actor_name, a.profile_picture AS actor_picture, a.role AS actor_role
    FROM notifications n JOIN users a ON a.id = n.actor_id
    WHERE $where ORDER BY n.created_at DESC, n.id DESC LIMIT $limit OFFSET $offset");
$stmt->execute($params);
$items = $stmt->fetchAll();

$digests = [];
if ($filter === 'all') {
    $digestStmt = $pdo->prepare("SELECT n.type, n.post_id, COUNT(*) AS total, MAX(n.id) AS latest_id, MAX(n.created_at) AS latest_at,
            GROUP_CONCAT(DISTINCT a.name ORDER BY n.created_at DESC SEPARATOR ', ') AS actor_names
        FROM notifications n JOIN users a ON a.id = n.actor_id
        WHERE n.recipient_id = ? AND n.is_read = 0 AND n.type IN ('like','comment','reply','answer','follow')
        GROUP BY n.type, n.post_id HAVING COUNT(*) > 1
        ORDER BY latest_at DESC LIMIT 5");
    $digestStmt->execute([(int)$user['id']]);
    $digests = $digestStmt->fetchAll();
}
$pageTitle = 'Notifications';
require __DIR__ . '/includes/header.php';
/** [message, icon name, icon modifier] for a notification type. */
function notification_display(string $type): array {
    return match ($type) {
        'like' => ['liked your post', 'heart', 'like'],
        'comment' => ['commented on your post', 'comment', 'comment'],
        'reply' => ['replied to your comment', 'reply', 'reply'],
        'follow' => ['started following you', 'user-plus', 'follow'],
        'answer' => ['answered your question', 'question', 'answer'],
        'answer_accepted' => ['accepted your answer', 'check', 'answer_accepted'],
                'room_invite' => ['invited you to a project room', 'users', 'room_invite'],
        'mention' => ['mentioned you', 'reply', 'mention'],
        'welcome' => ['Welcome to the community', 'bell', 'welcome'],
        'admin_notice' => ['sent you a message', 'bell', 'admin_notice'],
        default => ['interacted with you', 'bell', 'default'],
    };
}
?>
<div class="narrow">
    <?php feed_back_link(); ?>
    <div class="feed-heading" id="posts"><h2>Notifications</h2><span><?= unread_notification_count($pdo, (int)$user['id']) ?> unread</span></div>
    <nav class="type-tabs notification-filters" aria-label="Filter notifications">
        <?php foreach ($filters as $key => $f): ?>
            <a class="type-tab <?= $key === $filter ? 'active' : '' ?>" href="<?= e(url('notifications.php' . ($key === 'all' ? '' : '?filter=' . urlencode($key)))) ?>#posts"<?= $key === $filter ? ' aria-current="page"' : '' ?>><?= e($f['label']) ?></a>
        <?php endforeach; ?>
    </nav>
    <?php if ($digests): ?>
        <?php $digestLabels = ['like' => 'liked your post', 'comment' => 'commented on your post', 'reply' => 'replied in your discussion', 'answer' => 'answered your question', 'follow' => 'started following you']; ?>
        <div class="notification-digests" aria-label="Grouped unread activity">
            <?php foreach ($digests as $digest): ?>
                <?php
                $names = array_filter(array_map('trim', explode(',', (string)$digest['actor_names'])));
                $others = max(0, count($names) - 1);
                $message = ($names[0] ?? 'Someone') . ($others > 0 ? ' and ' . $others . ' other' . ($others === 1 ? '' : 's') : '') . ' ' . ($digestLabels[$digest['type']] ?? 'interacted with you');
                $digestQuery = ['read_group' => $digest['type']] + ($digest['post_id'] !== null ? ['post_id' => (int)$digest['post_id']] : []);
                ?>
                <a class="card notification-digest" href="<?= e(url('notifications.php?' . http_build_query($digestQuery))) ?>">
                    <span class="notification-digest-icon"><?= icon('bell') ?></span>
                    <span><strong><?= e($message) ?></strong><small><?= e(time_ago($digest['latest_at'])) ?></small></span>
                </a>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
    <?php if ($items && $filter !== 'unread'): ?>
    <div class="mark-read-form">
        <form method="post"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="filter" value="<?= e($filter) ?>"><button class="button button-small" type="submit">Mark all as read</button></form>
        <form method="post" data-confirm="Delete all notifications? This cannot be undone."><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="delete_all"><input type="hidden" name="filter" value="<?= e($filter) ?>"><button class="button button-small button-secondary" type="submit">Delete all</button></form>
    </div>
    <?php endif; ?>
    <?php if (!$items): ?><div class="card empty-state"><?= e($filters[$filter]['empty']) ?></div><?php endif; ?>
    <?php foreach ($items as $n): ?>
        <?php [$message, $iconName, $iconType] = notification_display((string)$n['type']); ?>
        <?php $isWelcome = ($n['type'] ?? '') === 'welcome'; ?>
        <div class="card notification-item <?= $n['is_read'] ? '' : 'unread' ?>">
            <a class="notification-link" href="<?= e(url('notifications.php?' . http_build_query($filterQuery + ['read' => (int)$n['id']]))) ?>">
                <span class="notification-avatar">
                    <?php if ($isWelcome): ?><span class="brand-mark brand-mark-small">K</span><?php else: ?><?= avatar_html($n['actor_picture'], $n['actor_name'], 'avatar avatar-small') ?><?php endif; ?>
                    <span class="notification-type notification-type-<?= e($iconType) ?>" aria-hidden="true"><?= icon($iconName) ?></span>
                </span>
                <div>
                    <strong><?= $isWelcome ? 'Koodbook' : user_name($n['actor_name'], $n['actor_role'] ?? null) ?></strong> <?= e($message) ?>
                    <?php if (!empty($n['message'])): ?><p class="notification-note"><?= nl2br(e($n['message'])) ?></p><?php endif; ?>
                    <small><?= e(time_ago($n['created_at'])) ?></small>
                </div>
            </a>
            <div class="notification-actions">
                <?php if (!$n['is_read']): ?><span class="unread-dot" aria-label="Unread"></span><?php endif; ?>
                <form action="<?= e(url('notifications.php')) ?>" method="post" data-confirm="Delete this notification?">
                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="action" value="delete">
                    <input type="hidden" name="filter" value="<?= e($filter) ?>">
                    <input type="hidden" name="notification_id" value="<?= (int)$n['id'] ?>">
                    <button class="text-danger" type="submit" aria-label="Delete notification from <?= e($n['actor_name']) ?>">Delete</button>
                </form>
            </div>
        </div>
    <?php endforeach; ?>
    <?php if ($totalPages > 1): ?><div class="pagination"><?php for ($i=1;$i<=$totalPages;$i++): ?><a class="<?= $i===$page?'current':'' ?>" href="<?= e(url('notifications.php?' . http_build_query($filterQuery + ['page' => $i]))) ?>#posts"><?= $i ?></a><?php endfor; ?></div><?php endif; ?>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>
