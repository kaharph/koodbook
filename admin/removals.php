<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
$user = require_admin();
$pageTitle = 'Removals';

$status = trim((string)($_GET['status'] ?? 'active'));
if (!in_array($status, ['active', 'restored', 'all'], true)) $status = 'active';
$page = max(1, (int)($_GET['page'] ?? 1));
$limit = 20;
$offset = ($page - 1) * $limit;
$query = array_filter(['status' => $status !== 'active' ? $status : null, 'page' => $page > 1 ? $page : null]);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $removalId = (int)($_POST['removal_id'] ?? 0);
    if (($_POST['action'] ?? '') === 'restore' && $removalId > 0) {
        try {
            $restored = admin_restore_removal($pdo, $removalId, (int)$user['id']);
            flash($restored
                ? 'Removal #' . $removalId . ' was restored.'
                : 'That removal could not be restored. The original content may already exist, or it was already restored.', $restored ? 'success' : 'error');
        } catch (Throwable $e) {
            error_log('Restoring removal #' . $removalId . ' failed: ' . $e->getMessage());
            flash('That removal could not be restored. Check the server log for details.', 'error');
        }
    }
    redirect('admin/removals.php' . ($query ? '?' . http_build_query($query) : ''));
}

$where = $status === 'active' ? 'WHERE r.restored_at IS NULL' : ($status === 'restored' ? 'WHERE r.restored_at IS NOT NULL' : '');
$countStmt = $pdo->query("SELECT COUNT(*) FROM moderation_removals r $where");
$total = (int)$countStmt->fetchColumn();
$totalPages = max(1, (int)ceil($total / $limit));
if ($page > $totalPages) {
    $page = $totalPages;
    $offset = ($page - 1) * $limit;
}

$stmt = $pdo->query("
SELECT r.*, m.name AS moderator_name, u.name AS restored_by_name
FROM moderation_removals r
LEFT JOIN users m ON m.id = r.moderator_id
LEFT JOIN users u ON u.id = r.restored_by
$where
ORDER BY r.created_at DESC, r.id DESC
LIMIT $limit OFFSET $offset");
$removals = $stmt->fetchAll();

$typeLabels = ['post' => 'Post', 'comment' => 'Comment', 'answer' => 'Answer', 'message' => 'Message'];
$typeClasses = ['post' => 'discussion', 'comment' => 'comment', 'answer' => 'answer', 'message' => 'follow'];

function removal_summary(array $removal): string {
    $snapshot = json_decode((string)$removal['snapshot'], true);
    if (!is_array($snapshot)) return 'Snapshot unavailable.';
    $data = $snapshot['data'] ?? [];
    $row = [];
    if ($removal['target_type'] === 'post') {
        $row = $data['post'] ?? [];
        $text = trim((string)($row['title'] ?? '')) ?: trim((string)($row['content'] ?? ''));
    } elseif ($removal['target_type'] === 'comment') {
        $row = $data['comments'][0] ?? [];
        $text = (string)($row['comment'] ?? '');
    } elseif ($removal['target_type'] === 'answer') {
        $row = $data['answers'][0] ?? [];
        $text = (string)($row['body'] ?? '');
    } else {
        $row = $data['messages'][0] ?? [];
        $text = (string)($row['body'] ?? '');
    }
    return $text !== '' ? mb_strimwidth($text, 0, 220, '…') : 'No text preview available.';
}

require __DIR__ . '/../includes/header.php';
?>
<div class="narrow">
    <?php admin_nav('admin/removals.php'); ?>
    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:16px;flex-wrap:wrap;gap:12px;">
        <h1 style="margin:0;">Removals</h1>
        <div style="display:flex;gap:8px;flex-wrap:wrap;">
            <?php foreach (['active' => 'Removed', 'restored' => 'Restored', 'all' => 'All'] as $key => $label): ?>
                <a class="button button-small <?= $status === $key ? '' : 'button-secondary' ?>" href="<?= e(url('admin/removals.php?status=' . $key)) ?>"><?= e($label) ?></a>
            <?php endforeach; ?>
        </div>
    </div>

    <p class="muted" style="margin:0 0 16px;font-size:13px;">Every moderated deletion keeps a full snapshot. Restoring puts the original content back with its comments, answers, votes, tags, images, likes and bookmarks.</p>

    <?php if (!$removals): ?>
        <div class="card empty-state">
            <?= $status === 'active' ? 'No removed content is waiting for review.' : 'No removals match this filter.' ?>
        </div>
    <?php else: ?>
        <?php foreach ($removals as $removal): ?>
            <?php
            $snapshot = json_decode((string)$removal['snapshot'], true);
            $data = is_array($snapshot) ? ($snapshot['data'] ?? []) : [];
            $summary = removal_summary($removal);
            $type = (string)$removal['target_type'];
            ?>
            <div class="card" style="padding:16px;margin-bottom:12px;">
                <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:16px;flex-wrap:wrap;">
                    <div style="flex:1;min-width:240px;">
                        <div style="display:flex;gap:6px;align-items:center;flex-wrap:wrap;margin-bottom:6px;">
                            <span class="type-pill type-<?= e($typeClasses[$type] ?? 'default') ?>"><?= e($typeLabels[$type] ?? $type) ?></span>
                            <span class="type-pill">#<?= (int)$removal['target_id'] ?></span>
                            <?php if ($removal['restored_at']): ?><span class="type-pill type-resolved">Restored</span><?php endif; ?>
                        </div>
                        <p style="margin:6px 0;color:var(--charcoal);"><?= e($summary) ?></p>
                        <div class="muted" style="font-size:12px;">
                            Removed <?= e(time_ago($removal['created_at'])) ?>
                            by <?= $removal['moderator_name'] ? e($removal['moderator_name']) : 'an unavailable moderator' ?>
                            <?php if (!empty($removal['case_id'])): ?>
                                · <a class="more-link" href="<?= e(url('admin/case.php?id=' . (int)$removal['case_id'])) ?>">Case #<?= (int)$removal['case_id'] ?></a>
                            <?php endif; ?>
                        </div>
                        <div class="muted" style="font-size:12px;margin-top:4px;">
                            Reason: <?= !empty($removal['reason']) ? e($removal['reason']) : 'No reason recorded.' ?>
                        </div>
                        <?php if ($removal['restored_at']): ?>
                            <div class="muted" style="font-size:12px;margin-top:4px;">
                                Restored <?= e(time_ago($removal['restored_at'])) ?>
                                by <?= $removal['restored_by_name'] ? e($removal['restored_by_name']) : 'an unavailable moderator' ?>.
                            </div>
                        <?php endif; ?>
                        <?php if ($type === 'post' && !empty($data['post']) && empty($removal['restored_at'])): ?>
                            <div class="muted" style="font-size:12px;margin-top:4px;">
                                Snapshot includes <?= count($data['comments'] ?? []) ?> comment<?= count($data['comments'] ?? []) === 1 ? '' : 's' ?>
                                and <?= count($data['answers'] ?? []) ?> answer<?= count($data['answers'] ?? []) === 1 ? '' : 's' ?>.
                            </div>
                        <?php endif; ?>
                    </div>
                    <?php if (!$removal['restored_at']): ?>
                        <form method="post" data-confirm="Restore this content and its dependent data?">
                            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                            <input type="hidden" name="action" value="restore">
                            <input type="hidden" name="removal_id" value="<?= (int)$removal['id'] ?>">
                            <button class="button button-small" type="submit">Restore</button>
                        </form>
                    <?php endif; ?>
                </div>
            </div>
        <?php endforeach; ?>
        <?php render_pagination('admin/removals.php', $page, $totalPages, ['status' => $status]); ?>
    <?php endif; ?>
</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
