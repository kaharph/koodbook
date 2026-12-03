<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
$user = require_admin();
$pageTitle = 'Moderation Cases';

$status = trim((string)($_GET['status'] ?? 'active'));
if (!in_array($status, ['active', 'open', 'reviewing', 'resolved', 'dismissed', 'all'], true)) $status = 'active';
$assignee = trim((string)($_GET['assignee'] ?? ''));
if (!in_array($assignee, ['', 'mine', 'unassigned'], true)) $assignee = '';
$page = max(1, (int)($_GET['page'] ?? 1));
$limit = 20;
$offset = ($page - 1) * $limit;

$where = [];
$params = [];
if ($status === 'active') {
    $where[] = "c.status IN ('open', 'reviewing')";
} elseif ($status !== 'all') {
    $where[] = 'c.status = ?';
    $params[] = $status;
}
if ($assignee === 'mine') {
    $where[] = 'c.assignee_id = ?';
    $params[] = (int)$user['id'];
} elseif ($assignee === 'unassigned') {
    $where[] = 'c.assignee_id IS NULL';
}
$whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

$countStmt = $pdo->prepare("SELECT COUNT(*) FROM moderation_cases c $whereSql");
$countStmt->execute($params);
$total = (int)$countStmt->fetchColumn();
$totalPages = max(1, (int)ceil($total / $limit));

$stmt = $pdo->prepare("
SELECT c.*, a.name AS assignee_name,
       (SELECT COUNT(*) FROM reports r WHERE r.case_id = c.id) AS report_count,
       (SELECT MAX(r.created_at) FROM reports r WHERE r.case_id = c.id) AS last_report_at,
       (SELECT GROUP_CONCAT(DISTINCT LEFT(r.reason, 100) ORDER BY r.created_at SEPARATOR ' · ')
          FROM reports r WHERE r.case_id = c.id) AS reasons,
       p.title AS post_title,
       cm.comment AS comment_text, cm.post_id AS comment_post_id,
       ans.body AS answer_body, ans.question_post_id AS answer_post_id,
       m.body AS message_body,
       mc.project_id AS message_project_id, mp.title AS message_project_title,
       mu.name AS message_sender_name
FROM moderation_cases c
LEFT JOIN users a ON a.id = c.assignee_id
LEFT JOIN posts p ON c.target_type = 'post' AND p.id = c.target_id
LEFT JOIN comments cm ON c.target_type = 'comment' AND cm.id = c.target_id
LEFT JOIN answers ans ON c.target_type = 'answer' AND ans.id = c.target_id
LEFT JOIN messages m ON c.target_type = 'message' AND m.id = c.target_id
LEFT JOIN conversations mc ON mc.id = m.conversation_id
LEFT JOIN posts mp ON mp.id = mc.project_id
LEFT JOIN users mu ON mu.id = m.sender_id
$whereSql
ORDER BY (c.status IN ('open', 'reviewing')) DESC, c.updated_at DESC
LIMIT $limit OFFSET $offset");
$stmt->execute($params);
$cases = $stmt->fetchAll();

require __DIR__ . '/../includes/header.php';
?>
<div class="narrow">
    <?php admin_nav('admin/reports.php'); ?>
    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:16px;flex-wrap:wrap;gap:12px;">
        <h1 style="margin:0;">Moderation Cases</h1>
        <div style="display:flex;gap:8px;flex-wrap:wrap;">
            <?php foreach (['active' => 'Active', 'open' => 'Open', 'reviewing' => 'Reviewing', 'resolved' => 'Resolved', 'dismissed' => 'Dismissed', 'all' => 'All'] as $key => $label): ?>
                <a class="button button-small <?= $status === $key ? '' : 'button-secondary' ?>" href="<?= e(url('admin/reports.php?status=' . $key . ($assignee ? '&assignee=' . $assignee : ''))) ?>"><?= e($label) ?></a>
            <?php endforeach; ?>
        </div>
    </div>

    <div style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:16px;">
        <?php foreach (['' => 'Everyone', 'mine' => 'Assigned to me', 'unassigned' => 'Unassigned'] as $key => $label): ?>
            <a class="button button-small <?= $assignee === $key ? '' : 'button-secondary' ?>" href="<?= e(url('admin/reports.php?status=' . $status . ($key ? '&assignee=' . $key : ''))) ?>"><?= e($label) ?></a>
        <?php endforeach; ?>
    </div>

    <?php if (!$cases): ?>
        <div class="card empty-state">No cases found.</div>
    <?php else: ?>
        <?php foreach ($cases as $case): ?>
        <div class="card case-card" style="margin-bottom:16px;">
            <div class="case-card-head">
                <div>
                    <strong><a class="more-link" href="<?= e(url('admin/case.php?id=' . (int)$case['id'])) ?>">Case #<?= (int)$case['id'] ?></a></strong>
                    · <span class="type-pill type-<?= e($case['status']) ?>"><?= e(ucfirst($case['status'])) ?></span>
                    <small class="muted">· <?= (int)$case['report_count'] ?> report<?= (int)$case['report_count'] === 1 ? '' : 's' ?> · updated <?= e(time_ago($case['updated_at'])) ?></small>
                </div>
                <a class="button button-small" href="<?= e(url('admin/case.php?id=' . (int)$case['id'])) ?>">Open case</a>
            </div>

            <p class="muted" style="margin:6px 0 10px;">
                Assignee:
                <?= $case['assignee_name'] ? e($case['assignee_name']) : 'Unassigned' ?>
            </p>

            <div style="background:var(--ivory);padding:12px;border-radius:8px;font-size:13px;">
                <?php if ($case['target_type'] === 'post'): ?>
                    <?php if ($case['post_title'] !== null): ?>
                        <strong>Post:</strong> <a href="<?= e(url('post.php?id=' . (int)$case['target_id'])) ?>"><?= e($case['post_title']) ?></a>
                    <?php else: ?><em>The reported post is no longer available.</em><?php endif; ?>
                <?php elseif ($case['target_type'] === 'comment'): ?>
                    <?php if ($case['comment_text'] !== null): ?>
                        <strong>Comment:</strong>
                        <?php if ($case['comment_post_id']): ?><a href="<?= e(url('post.php?id=' . (int)$case['comment_post_id'] . '#comment-' . (int)$case['target_id'])) ?>"><?= e(mb_substr((string)$case['comment_text'], 0, 200)) ?></a><?php else: ?><?= e(mb_substr((string)$case['comment_text'], 0, 200)) ?><?php endif; ?>
                    <?php else: ?><em>The reported comment is no longer available.</em><?php endif; ?>
                <?php elseif ($case['target_type'] === 'answer'): ?>
                    <?php if ($case['answer_body'] !== null): ?>
                        <strong>Answer:</strong>
                        <?php if ($case['answer_post_id']): ?><a href="<?= e(url('question.php?id=' . (int)$case['answer_post_id'] . '#answer-' . (int)$case['target_id'])) ?>"><?= e(mb_substr((string)$case['answer_body'], 0, 200)) ?></a><?php else: ?><?= e(mb_substr((string)$case['answer_body'], 0, 200)) ?><?php endif; ?>
                    <?php else: ?><em>The reported answer is no longer available.</em><?php endif; ?>
                <?php else: ?>
                    <?php if ($case['message_body'] !== null): ?>
                        <strong>Message<?= $case['message_project_id'] ? ' in the project room for' : ' (direct message)' ?>:</strong>
                        <?php if ($case['message_project_id']): ?><a href="<?= e(url('project.php?id=' . (int)$case['message_project_id'])) ?>"><?= e($case['message_project_title'] ?: 'Project') ?></a> · <?php endif; ?>
                        <strong><?= e($case['message_sender_name'] ?: 'Unknown sender') ?>:</strong>
                        <?= e(mb_substr((string)$case['message_body'], 0, 200)) ?>
                        · <a class="more-link" href="<?= e(url('admin/message.php?id=' . (int)$case['target_id'])) ?>">View in context</a>
                    <?php else: ?><em>The reported message is no longer available.</em><?php endif; ?>
                <?php endif; ?>
            </div>

            <?php if ($case['reasons']): ?>
                <p class="muted" style="margin:10px 0 0;font-size:12px;"><?= e(mb_strimwidth((string)$case['reasons'], 0, 200, '…')) ?></p>
            <?php endif; ?>
        </div>
        <?php endforeach; ?>
        <?php render_pagination('admin/reports.php', $page, $totalPages, ['status' => $status, 'assignee' => $assignee]); ?>
    <?php endif; ?>
</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
