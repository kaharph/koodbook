<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
$user = require_admin();

// A POST names its case in the body; a GET in the URL.
$caseId = (int)($_POST['case_id'] ?? $_GET['id'] ?? 0);
$caseStmt = $pdo->prepare('SELECT c.*, a.name AS assignee_name FROM moderation_cases c LEFT JOIN users a ON a.id = c.assignee_id WHERE c.id = ?');
$caseStmt->execute([$caseId]);
$case = $caseStmt->fetch();
if (!$case) {
    http_response_code(404);
    exit('Case not found.');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string)($_POST['action'] ?? '');
    $ok = false;

    if ($action === 'status') {
        $ok = moderation_case_set_status($pdo, $caseId, (string)($_POST['status'] ?? ''), (int)$user['id']);
        flash($ok ? 'Case status updated.' : 'That status could not be applied.', $ok ? 'success' : 'error');
    } elseif ($action === 'assign') {
        $assigneeId = (int)($_POST['assignee_id'] ?? 0);
        $ok = moderation_case_set_assignee($pdo, $caseId, $assigneeId > 0 ? $assigneeId : null, (int)$user['id']);
        flash($ok ? 'Case assignee updated.' : 'That admin could not be assigned.', $ok ? 'success' : 'error');
    } elseif ($action === 'note') {
        $ok = moderation_case_add_note($pdo, $caseId, (int)$user['id'], (string)($_POST['body'] ?? ''));
        flash($ok ? 'Note added.' : 'Write a note under 2000 characters.', $ok ? 'success' : 'error');
    } elseif ($action === 'remove') {
        $ok = moderation_case_remove_content($pdo, $caseId, (string)$case['target_type'], (int)$case['target_id'], (int)$user['id']);
        flash($ok ? 'Reported content removed and case resolved.' : 'That content no longer exists.', $ok ? 'success' : 'error');
    }

    redirect('admin/case.php?id=' . $caseId);
}

$reportStmt = $pdo->prepare('SELECT r.*, u.name AS reporter_name FROM reports r JOIN users u ON u.id = r.reporter_id WHERE r.case_id = ? ORDER BY r.created_at ASC, r.id ASC');
$reportStmt->execute([$caseId]);
$reports = $reportStmt->fetchAll();

$noteStmt = $pdo->prepare('SELECT n.*, u.name AS author_name FROM moderation_case_notes n LEFT JOIN users u ON u.id = n.author_id WHERE n.case_id = ? ORDER BY n.created_at ASC, n.id ASC');
$noteStmt->execute([$caseId]);
$notes = $noteStmt->fetchAll();

$eventStmt = $pdo->prepare('SELECT e.*, u.name AS actor_name FROM moderation_case_events e LEFT JOIN users u ON u.id = e.actor_id WHERE e.case_id = ? ORDER BY e.created_at ASC, e.id ASC');
$eventStmt->execute([$caseId]);
$events = $eventStmt->fetchAll();

$admins = $pdo->query("SELECT id, name FROM users WHERE role = 'admin' AND status = 'active' ORDER BY name")->fetchAll();

$target = null;
if ($case['target_type'] === 'post') {
    $t = $pdo->prepare('SELECT p.id, p.title, p.content, p.created_at, u.name AS author_name FROM posts p LEFT JOIN users u ON u.id = p.user_id WHERE p.id = ?');
    $t->execute([(int)$case['target_id']]);
    if ($row = $t->fetch()) {
        $target = $row + ['type' => 'post', 'label' => 'Post', 'link' => url('post.php?id=' . (int)$row['id']), 'body' => $row['content']];
    }
} elseif ($case['target_type'] === 'comment') {
    $t = $pdo->prepare('SELECT cm.id, cm.comment AS body, cm.post_id, cm.created_at, u.name AS author_name FROM comments cm LEFT JOIN users u ON u.id = cm.user_id WHERE cm.id = ?');
    $t->execute([(int)$case['target_id']]);
    if ($row = $t->fetch()) {
        $target = $row + ['type' => 'comment', 'label' => 'Comment', 'link' => $row['post_id'] ? url('post.php?id=' . (int)$row['post_id'] . '#comment-' . (int)$row['id']) : null];
    }
} elseif ($case['target_type'] === 'answer') {
    $t = $pdo->prepare('SELECT a.id, a.body, a.question_post_id, a.created_at, u.name AS author_name FROM answers a LEFT JOIN users u ON u.id = a.user_id WHERE a.id = ?');
    $t->execute([(int)$case['target_id']]);
    if ($row = $t->fetch()) {
        $target = $row + ['type' => 'answer', 'label' => 'Answer', 'link' => $row['question_post_id'] ? url('question.php?id=' . (int)$row['question_post_id'] . '#answer-' . (int)$row['id']) : null];
    }
} elseif ($case['target_type'] === 'message') {
    $t = $pdo->prepare('SELECT m.id, m.body, m.sender_id, m.created_at, u.name AS author_name, mc.project_id, mp.title AS project_title
        FROM messages m LEFT JOIN users u ON u.id = m.sender_id
        LEFT JOIN conversations mc ON mc.id = m.conversation_id
        LEFT JOIN posts mp ON mp.id = mc.project_id
        WHERE m.id = ?');
    $t->execute([(int)$case['target_id']]);
    if ($row = $t->fetch()) {
        $target = $row + ['type' => 'message', 'label' => $row['project_id'] ? 'Message in project room' : 'Direct message', 'link' => url('admin/message.php?id=' . (int)$row['id'])];
    }
}

$eventLabels = [
    'created' => 'Case opened',
    'report_added' => 'Report added',
    'status_changed' => 'Status changed',
    'assigned' => 'Assigned',
    'unassigned' => 'Unassigned',
    'note_added' => 'Note added',
    'content_removed' => 'Content removed',
];

$pageTitle = 'Case #' . $caseId;
require __DIR__ . '/../includes/header.php';
?>
<div class="narrow">
    <?php admin_nav('admin/reports.php'); ?>

    <div class="feed-heading" style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;">
        <h1 style="margin:0;">Case #<?= $caseId ?></h1>
        <?php back_link(url('admin/reports.php'), 'Back to cases'); ?>
    </div>

    <div class="card" style="margin-bottom:16px;">
        <p style="margin:0 0 8px;">
            <span class="type-pill type-<?= e($case['status']) ?>"><?= e(ucfirst($case['status'])) ?></span>
            <span class="muted">· <?= count($reports) ?> report<?= count($reports) === 1 ? '' : 's' ?> · opened <?= e(time_ago($case['created_at'])) ?></span>
        </p>
        <p class="muted" style="margin:0 0 4px;">
            Assignee: <?= $case['assignee_name'] ? e($case['assignee_name']) : 'Unassigned' ?>
            · Last update <?= e(time_ago($case['updated_at'])) ?>
        </p>
        <?php if ($case['resolved_at']): ?><p class="muted" style="margin:0;">Closed <?= e(time_ago($case['resolved_at'])) ?></p><?php endif; ?>
    </div>

    <div class="card" style="margin-bottom:16px;">
        <h3 style="margin-top:0;">Reported content</h3>
        <?php if ($target): ?>
            <p style="margin:0 0 8px;">
                <strong><?= e($target['label']) ?>:</strong>
                <?php if ($target['link']): ?><a class="more-link" href="<?= e($target['link']) ?>">Open <?= e(strtolower($target['label'])) ?></a><?php endif; ?>
                <?php if (!empty($target['project_title'])): ?> · <?= e($target['project_title']) ?><?php endif; ?>
                <span class="muted">· by <?= e($target['author_name'] ?: 'deleted user') ?> · <?= e(date('M j, Y H:i', strtotime((string)$target['created_at']))) ?></span>
            </p>
            <div class="case-content"><?= e($target['body']) ?></div>
        <?php else: ?>
            <p class="muted" style="margin:0;">The reported <?= e($case['target_type']) ?> has been removed or no longer exists. The case history below is preserved.</p>
        <?php endif; ?>
    </div>

    <div class="card" style="margin-bottom:16px;">
        <h3 style="margin-top:0;">Case actions</h3>
        <div class="case-action-grid">
            <form method="post" class="case-action">
                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="case_id" value="<?= $caseId ?>">
                <input type="hidden" name="action" value="status">
                <label>Status
                    <select name="status">
                        <?php foreach (['open' => 'Open', 'reviewing' => 'Reviewing', 'resolved' => 'Resolved', 'dismissed' => 'Dismissed'] as $key => $label): ?>
                            <option value="<?= $key ?>"<?= $case['status'] === $key ? ' selected' : '' ?>><?= e($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <button class="button button-small" type="submit">Update status</button>
            </form>

            <form method="post" class="case-action">
                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="case_id" value="<?= $caseId ?>">
                <input type="hidden" name="action" value="assign">
                <label>Assignee
                    <select name="assignee_id">
                        <option value="0">Unassigned</option>
                        <?php foreach ($admins as $admin): ?>
                            <option value="<?= (int)$admin['id'] ?>"<?= (int)$case['assignee_id'] === (int)$admin['id'] ? ' selected' : '' ?>><?= e($admin['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <button class="button button-small" type="submit">Update assignee</button>
            </form>

            <?php if ($target): ?>
                <form method="post" class="case-action" data-confirm="Permanently remove the reported content and resolve this case?">
                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="case_id" value="<?= $caseId ?>">
                    <input type="hidden" name="action" value="remove">
                    <button class="button button-small" type="submit">Remove content &amp; resolve</button>
                </form>
            <?php endif; ?>
        </div>

        <form method="post" style="margin-top:16px;">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="case_id" value="<?= $caseId ?>">
            <input type="hidden" name="action" value="note">
            <label>Internal note
                <textarea name="body" rows="3" maxlength="2000" required placeholder="Context, decisions, or follow-up for other moderators…"></textarea>
            </label>
            <button class="button button-small" type="submit" style="margin-top:8px;">Add note</button>
        </form>
    </div>

    <div class="card" style="margin-bottom:16px;">
        <h3 style="margin-top:0;">Reports (<?= count($reports) ?>)</h3>
        <?php if (!$reports): ?><p class="muted">No reports are attached to this case.</p><?php endif; ?>
        <?php foreach ($reports as $report): ?>
            <div class="case-report">
                <p style="margin:0 0 4px;">
                    <strong>#<?= (int)$report['id'] ?></strong>
                    <span class="type-pill type-<?= e($report['status']) ?>"><?= e(ucfirst($report['status'])) ?></span>
                    <span class="muted">· <?= e($report['reporter_name']) ?> · <?= e(time_ago($report['created_at'])) ?></span>
                </p>
                <p style="margin:0;"><?= nl2br(e($report['reason'])) ?></p>
            </div>
        <?php endforeach; ?>
    </div>

    <div class="card" style="margin-bottom:16px;">
        <h3 style="margin-top:0;">Internal notes (<?= count($notes) ?>)</h3>
        <?php if (!$notes): ?><p class="muted">No internal notes yet.</p><?php endif; ?>
        <?php foreach ($notes as $note): ?>
            <div class="case-note" style="margin-bottom:10px;">
                <p class="muted" style="margin:0 0 4px;font-size:12px;">
                    <?= e($note['author_name'] ?: 'Deleted admin') ?> · <?= e(time_ago($note['created_at'])) ?>
                </p>
                <p style="margin:0;"><?= nl2br(e($note['body'])) ?></p>
            </div>
        <?php endforeach; ?>
    </div>

    <div class="card">
        <h3 style="margin-top:0;">Timeline</h3>
        <?php if (!$events): ?><p class="muted">No timeline entries yet.</p><?php endif; ?>
        <ul class="case-timeline">
            <?php foreach ($events as $event): ?>
                <li class="case-event">
                    <div class="case-event-type"><?= e($eventLabels[$event['event_type']] ?? ucfirst(str_replace('_', ' ', $event['event_type']))) ?></div>
                    <?php if ($event['detail']): ?><div><?= nl2br(e($event['detail'])) ?></div><?php endif; ?>
                    <div class="case-event-meta"><?= e($event['actor_name'] ?: 'System') ?> · <?= e(date('M j, Y H:i', strtotime((string)$event['created_at']))) ?></div>
                </li>
            <?php endforeach; ?>
        </ul>
    </div>
</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
