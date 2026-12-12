<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
$user = require_admin();
$pageTitle = 'Content — Comments & Answers';

$kind = ($_GET['kind'] ?? 'comments') === 'answers' ? 'answers' : 'comments';
$q = trim((string)($_GET['q'] ?? ''));
$page = max(1, (int)($_GET['page'] ?? 1));
$limit = 25;
$offset = ($page - 1) * $limit;
$like = '%' . $q . '%';

$where = ['1=1'];
$params = [];
if ($q !== '') {
    $where[] = $kind === 'answers' ? 'a.body LIKE ?' : 'cm.comment LIKE ?';
    $params[] = $like;
}
$whereSql = 'WHERE ' . implode(' AND ', $where);

if ($kind === 'answers') {
    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM answers a JOIN users u ON u.id = a.user_id $whereSql");
    $countStmt->execute($params);
    $total = (int)$countStmt->fetchColumn();
    $totalPages = max(1, (int)ceil($total / $limit));

    $stmt = $pdo->prepare("
    SELECT a.id, a.body, a.created_at, a.user_id, a.question_post_id,
           u.name AS author_name,
           p.title AS question_title,
           (SELECT COUNT(*) FROM answer_votes av WHERE av.answer_id = a.id) AS vote_count,
           (SELECT COUNT(*) FROM reports r WHERE r.answer_id = a.id AND r.status = 'open') AS open_reports,
           (p.accepted_answer_id = a.id) AS is_accepted
    FROM answers a
    JOIN users u ON u.id = a.user_id
    LEFT JOIN posts p ON p.id = a.question_post_id
    $whereSql
    ORDER BY a.created_at DESC
    LIMIT $limit OFFSET $offset");
    $stmt->execute($params);
    $rows = $stmt->fetchAll();
} else {
    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM comments cm JOIN users u ON u.id = cm.user_id $whereSql");
    $countStmt->execute($params);
    $total = (int)$countStmt->fetchColumn();
    $totalPages = max(1, (int)ceil($total / $limit));

    $stmt = $pdo->prepare("
    SELECT cm.id, cm.comment, cm.is_pinned, cm.created_at, cm.user_id, cm.post_id, cm.parent_comment_id,
           u.name AS author_name,
           p.title AS post_title, p.post_type,
           (SELECT COUNT(*) FROM reports r WHERE r.comment_id = cm.id AND r.status = 'open') AS open_reports,
           (SELECT COUNT(*) FROM comments rc WHERE rc.parent_comment_id = cm.id) AS reply_count
    FROM comments cm
    JOIN users u ON u.id = cm.user_id
    LEFT JOIN posts p ON p.id = cm.post_id
    $whereSql
    ORDER BY cm.is_pinned DESC, cm.created_at DESC
    LIMIT $limit OFFSET $offset");
    $stmt->execute($params);
    $rows = $stmt->fetchAll();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $id = (int)($_POST['id'] ?? 0);
    $action = $_POST['action'] ?? '';
    $kindPost = ($_POST['kind'] ?? 'comments') === 'answers' ? 'answers' : 'comments';
    // The noun comes from the validated kind, so the table name is safe.
    $noun = $kindPost === 'answers' ? 'answer' : 'comment';
    if (in_array($action, ['delete', 'pin', 'unpin'], true) && $id > 0) {
        $exists = $pdo->prepare("SELECT 1 FROM {$noun}s WHERE id = ?");
        $exists->execute([$id]);
        if (!$exists->fetchColumn()) {
            flash('That ' . $noun . ' no longer exists.', 'error');
        } elseif ($action === 'delete') {
            if ($kindPost === 'answers') {
                admin_remove_answer($pdo, $id, (int)$user['id'], trim((string)($_POST['reason'] ?? '')));
                flash('Answer #' . $id . ' removed.');
            } else {
                admin_remove_comment($pdo, $id, (int)$user['id'], trim((string)($_POST['reason'] ?? '')));
                flash('Comment #' . $id . ' and its replies removed.');
            }
        } elseif ($kindPost === 'comments') {
            $pdo->prepare('UPDATE comments SET is_pinned = ? WHERE id = ?')->execute([$action === 'pin' ? 1 : 0, $id]);
            flash($action === 'pin' ? 'Comment #' . $id . ' pinned.' : 'Comment #' . $id . ' unpinned.');
        }
    }
    $query = array_filter(['kind' => $kindPost, 'q' => $q, 'page' => $page > 1 ? $page : null], static fn($v) => $v !== null && $v !== '');
    redirect('admin/comments.php' . ($query ? '?' . http_build_query($query) : ''));
}

require __DIR__ . '/../includes/header.php';
?>
<div class="narrow">
    <?php admin_nav('admin/comments.php'); ?>
    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:16px;flex-wrap:wrap;gap:12px;">
        <h1 style="margin:0;">Comments &amp; Answers</h1>
        <div style="display:flex;gap:8px;">
            <a class="button button-small <?= $kind === 'comments' ? '' : 'button-secondary' ?>" href="<?= e(url('admin/comments.php?kind=comments' . ($q !== '' ? '&q=' . urlencode($q) : ''))) ?>">Comments</a>
            <a class="button button-small <?= $kind === 'answers' ? '' : 'button-secondary' ?>" href="<?= e(url('admin/comments.php?kind=answers' . ($q !== '' ? '&q=' . urlencode($q) : ''))) ?>">Answers</a>
        </div>
    </div>

    <form method="get" style="display:flex;gap:8px;margin-bottom:16px;flex-wrap:wrap;">
        <input type="hidden" name="kind" value="<?= e($kind) ?>">
        <input class="search-field" type="search" name="q" placeholder="Search <?= $kind === 'answers' ? 'answer text' : 'comment text' ?>" value="<?= e($q) ?>" style="flex:1;min-width:200px;">
        <button class="button" type="submit">Search</button>
        <?php if ($q !== ''): ?><a class="button button-secondary" href="<?= e(url('admin/comments.php?kind=' . $kind)) ?>">Reset</a><?php endif; ?>
    </form>

    <?php if (!$rows): ?>
        <div class="card empty-state">No <?= $kind ?> found.</div>
    <?php else: ?>
        <?php foreach ($rows as $r): ?>
            <div class="card" style="padding:16px;margin-bottom:12px;">
                <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:16px;flex-wrap:wrap;">
                    <div style="flex:1;min-width:220px;">
                        <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;color:var(--muted);font-size:13px;">
                            <a class="title-link" href="<?= e(url('admin/user.php?id=' . (int)$r['user_id'])) ?>"><strong><?= e($r['author_name']) ?></strong></a>
                            <span>· <?= e(time_ago($r['created_at'])) ?></span>
                            <?php if ((int)$r['open_reports'] > 0): ?><span class="type-pill type-open"><?= (int)$r['open_reports'] ?> open report<?= (int)$r['open_reports'] === 1 ? '' : 's' ?></span><?php endif; ?>
                            <?php if ($kind === 'answers' && !empty($r['is_accepted'])): ?><span class="type-pill type-resolved">Accepted</span><?php endif; ?>
                            <?php if ($kind === 'comments' && !empty($r['is_pinned'])): ?><?php pinned_badge(); ?><?php endif; ?>
                        </div>
                        <p style="margin:8px 0;line-height:1.55;overflow-wrap:anywhere;"><?= e(mb_substr($r['body'] ?? $r['comment'] ?? '', 0, 400)) ?><?= mb_strlen((string)($r['body'] ?? $r['comment'] ?? '')) > 400 ? '…' : '' ?></p>
                        <div style="color:var(--muted);font-size:13px;">
                            <?php if ($kind === 'answers'): ?>
                                on <a class="more-link" href="<?= e(url('post.php?id=' . (int)$r['question_post_id'] . '#answer-' . (int)$r['id'])) ?>"><?= e($r['question_title'] ?: 'question #' . (int)$r['question_post_id']) ?></a>
                                · <?= (int)$r['vote_count'] ?> helpful votes
                            <?php else: ?>
                                on <a class="more-link" href="<?= e(url('post.php?id=' . (int)$r['post_id'] . '#comment-' . (int)$r['id'])) ?>"><?= e($r['post_title'] ?: 'post #' . (int)$r['post_id']) ?></a>
                                <?php if ((int)$r['reply_count'] > 0): ?> · <?= (int)$r['reply_count'] ?> repl<?= (int)$r['reply_count'] === 1 ? 'y' : 'ies' ?><?php endif; ?>
                                <?php if (!empty($r['parent_comment_id'])): ?> · reply to #<?= (int)$r['parent_comment_id'] ?><?php endif; ?>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div style="display:flex;gap:6px;align-items:center;flex-wrap:wrap;">
                        <a class="button button-small button-secondary" href="<?= e(url('post.php?id=' . (int)($kind === 'answers' ? $r['question_post_id'] : $r['post_id']))) ?>">View</a>
                        <?php if ($kind === 'comments'): ?>
                        <form method="post">
                            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                            <input type="hidden" name="kind" value="comments">
                            <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                            <button class="button button-small button-secondary" type="submit" name="action" value="<?= !empty($r['is_pinned']) ? 'unpin' : 'pin' ?>"><?= !empty($r['is_pinned']) ? 'Unpin' : 'Pin' ?></button>
                        </form>
                        <?php endif; ?>
                        <form method="post" data-confirm="Permanently delete this <?= $kind === 'answers' ? 'answer' : 'comment' ?><?= $kind === 'answers' ? '' : ' and all its replies' ?>?">
                            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                            <input type="hidden" name="kind" value="<?= e($kind) ?>">
                            <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                            <button class="button button-small button-danger" type="submit" name="action" value="delete">Delete</button>
                        </form>
                    </div>
                </div>
            </div>
        <?php endforeach; ?>
        <?php render_pagination('admin/comments.php', $page, $totalPages, ['kind' => $kind, 'q' => $q]); ?>
    <?php endif; ?>
</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
