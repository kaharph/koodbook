<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
$user = require_admin();
$pageTitle = 'Content — Posts';

$q = trim((string)($_GET['q'] ?? ''));
$typeFilter = trim((string)($_GET['type'] ?? ''));
$visibilityFilter = trim((string)($_GET['visibility'] ?? ''));
$page = max(1, (int)($_GET['page'] ?? 1));
$limit = 20;
$offset = ($page - 1) * $limit;

$postTypes = ['discussion', 'question', 'snippet', 'project'];

$where = ['1=1'];
$params = [];
if ($q !== '') {
    $where[] = '(p.title LIKE ? OR p.content LIKE ? OR u.name LIKE ?)';
    $like = '%' . $q . '%';
    array_push($params, $like, $like, $like);
}
if (in_array($typeFilter, $postTypes, true)) { $where[] = 'p.post_type = ?'; $params[] = $typeFilter; }
if (isset(POST_VISIBILITIES[$visibilityFilter])) { $where[] = 'p.visibility = ?'; $params[] = $visibilityFilter; }
$whereSql = 'WHERE ' . implode(' AND ', $where);

$countStmt = $pdo->prepare("SELECT COUNT(*) FROM posts p JOIN users u ON u.id = p.user_id $whereSql");
$countStmt->execute($params);
$total = (int)$countStmt->fetchColumn();
$totalPages = max(1, (int)ceil($total / $limit));

// A stale or hand-edited page number should land on the last real page.
if ($page > $totalPages) {
    $page = $totalPages;
    $offset = ($page - 1) * $limit;
}

$stmt = $pdo->prepare("
SELECT p.id, p.user_id, p.post_type, p.poll_ends_at, p.title, p.content, p.visibility, p.is_pinned, p.created_at,
       u.name AS author_name, c.category_name,
       (SELECT COUNT(*) FROM likes l WHERE l.post_id = p.id) AS like_count,
       (SELECT COUNT(*) FROM comments cm WHERE cm.post_id = p.id) AS comment_count,
       (SELECT COUNT(*) FROM answers a WHERE a.question_post_id = p.id) AS answer_count,
       (SELECT COUNT(*) FROM reports r WHERE r.post_id = p.id AND r.status = 'open') AS open_reports
FROM posts p
JOIN users u ON u.id = p.user_id
LEFT JOIN categories c ON c.id = p.category_id
$whereSql
ORDER BY p.is_pinned DESC, p.created_at DESC, p.id DESC
LIMIT $limit OFFSET $offset");
$stmt->execute($params);
$posts = $stmt->fetchAll();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $postId = (int)($_POST['post_id'] ?? 0);
    $action = $_POST['action'] ?? '';
    if ($action === 'bulk_delete') {
        // One request may remove at most a page worth of posts.
        $ids = array_slice(array_values(array_unique(array_filter(
            array_map('intval', (array)($_POST['post_ids'] ?? []))
        ))), 0, 100);
        if (!$ids) {
            flash('Choose at least one post to delete.', 'error');
        } else {
            $marks = implode(',', array_fill(0, count($ids), '?'));
            $exists = $pdo->prepare("SELECT id FROM posts WHERE id IN ($marks)");
            $exists->execute($ids);
            $removed = 0;
            foreach (array_map('intval', $exists->fetchAll(PDO::FETCH_COLUMN)) as $id) {
                admin_remove_post($pdo, $id, (int)$user['id'], trim((string)($_POST['reason'] ?? '')));
                $removed++;
            }
            if ($removed > 0) {
                flash($removed . ' post' . ($removed === 1 ? '' : 's') . ' and their comments, answers and images were removed.');
            } else {
                flash('None of the selected posts still exist.', 'error');
            }
        }
    } elseif (in_array($action, ['delete', 'pin', 'unpin'], true) && $postId > 0) {
        // A stale page can send an id whose post is gone; report it, do not
        // pretend the action worked.
        $exists = $pdo->prepare('SELECT id FROM posts WHERE id = ?');
        $exists->execute([$postId]);
        if (!$exists->fetchColumn()) {
            flash('That post no longer exists.', 'error');
        } elseif ($action === 'delete') {
            admin_remove_post($pdo, $postId, (int)$user['id'], trim((string)($_POST['reason'] ?? '')));
            flash('Post #' . $postId . ' and its comments, answers and images were removed.');
        } else {
            $pdo->prepare('UPDATE posts SET is_pinned = ? WHERE id = ?')->execute([$action === 'pin' ? 1 : 0, $postId]);
            flash($action === 'pin' ? 'Post #' . $postId . ' pinned.' : 'Post #' . $postId . ' unpinned.');
        }
    }
    $query = array_filter(['q' => $q, 'type' => $typeFilter, 'visibility' => $visibilityFilter, 'page' => $page > 1 ? $page : null], static fn($v) => $v !== null && $v !== '');
    redirect('admin/posts.php' . ($query ? '?' . http_build_query($query) : ''));
}

$typeLabels = ['discussion' => 'Discussion', 'question' => 'Question', 'snippet' => 'Snippet', 'project' => 'Project'];

require __DIR__ . '/../includes/header.php';
?>
<div class="narrow">
    <?php admin_nav('admin/posts.php'); ?>
    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:16px;flex-wrap:wrap;gap:12px;">
        <h1 style="margin:0;">Posts &amp; Content</h1>
        <span style="color:var(--muted);font-size:13px;">
            <?php if ($total > 0): ?>Showing <?= number_format($offset + 1) ?>–<?= number_format(min($offset + $limit, $total)) ?> of <?php endif; ?><?= number_format($total) ?> post<?= $total === 1 ? '' : 's' ?>
        </span>
    </div>

    <form method="get" style="display:flex;gap:8px;margin-bottom:16px;flex-wrap:wrap;">
        <input class="search-field" type="search" name="q" placeholder="Search title, body or author" value="<?= e($q) ?>" style="flex:1;min-width:200px;">
        <select name="type" style="padding:10px 14px;border:1px solid var(--border);background:var(--ivory);border-radius:8px;font:inherit;">
            <option value="">All types</option>
            <?php foreach ($postTypes as $t): ?><option value="<?= e($t) ?>" <?= $typeFilter === $t ? 'selected' : '' ?>><?= e($typeLabels[$t]) ?></option><?php endforeach; ?>
        </select>
        <select name="visibility" style="padding:10px 14px;border:1px solid var(--border);background:var(--ivory);border-radius:8px;font:inherit;">
            <option value="">Any visibility</option>
            <?php foreach (POST_VISIBILITIES as $value => $label): ?><option value="<?= e($value) ?>" <?= $visibilityFilter === $value ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?>
        </select>
        <button class="button" type="submit">Filter</button>
        <?php if ($q !== '' || $typeFilter !== '' || $visibilityFilter !== ''): ?>
            <a class="button button-secondary" href="<?= e(url('admin/posts.php')) ?>">Reset</a>
        <?php endif; ?>
    </form>

    <?php if (!$posts): ?>
        <div class="card empty-state">No posts match these filters.</div>
    <?php else: ?>
        <form id="bulk-posts" method="post" data-confirm="Permanently delete the selected posts with all their comments, answers and images?">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <div class="admin-bulk">
                <label><input type="checkbox" data-select-all-posts> Select all on this page</label>
                <span data-bulk-count>0 selected</span>
                <button class="button button-small button-danger" type="submit" name="action" value="bulk_delete" data-bulk-delete>Delete selected</button>
            </div>
        </form>
        <?php foreach ($posts as $p): ?>
            <div class="card" style="padding:16px;margin-bottom:12px;">
                <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:16px;flex-wrap:wrap;">
                    <input type="checkbox" form="bulk-posts" name="post_ids[]" value="<?= (int)$p['id'] ?>" data-post-select aria-label="Select post #<?= (int)$p['id'] ?>" style="flex:none;margin-top:4px;">
                    <div style="flex:1;min-width:220px;">
                        <div style="display:flex;gap:6px;align-items:center;flex-wrap:wrap;margin-bottom:6px;">
                            <span class="type-pill type-<?= e($p['post_type']) ?>"><?= e($typeLabels[$p['post_type']] ?? $p['post_type']) ?></span>
                            <?php visibility_pill($p); ?>
                            <?php if (!empty($p['is_pinned'])) pinned_badge(); ?>
                            <?php if ((int)$p['open_reports'] > 0): ?><span class="type-pill type-open"><?= (int)$p['open_reports'] ?> open report<?= (int)$p['open_reports'] === 1 ? '' : 's' ?></span><?php endif; ?>
                        </div>
                        <a class="title-link" href="<?= e(url('post.php?id=' . (int)$p['id'])) ?>"><strong><?= e($p['title'] ?: mb_substr($p['content'], 0, 80) . (mb_strlen($p['content']) > 80 ? '…' : '')) ?></strong></a>
                        <div style="color:var(--muted);font-size:13px;margin-top:4px;">
                            by <a class="more-link" href="<?= e(url('admin/user.php?id=' . (int)$p['user_id'])) ?>"><?= e($p['author_name']) ?></a>
                            · <?= e(time_ago($p['created_at'])) ?>
                            <?php if ($p['category_name']): ?> · <?= e($p['category_name']) ?><?php endif; ?>
                            · <?= (int)$p['like_count'] ?> likes · <?= (int)$p['comment_count'] ?> comments<?= $p['post_type'] === 'question' ? ' · ' . (int)$p['answer_count'] . ' answers' : '' ?>
                        </div>
                        <p style="margin:8px 0 0;color:var(--muted);font-size:13px;line-height:1.5;"><?= e(mb_substr($p['content'], 0, 220)) ?><?= mb_strlen($p['content']) > 220 ? '…' : '' ?></p>
                    </div>
                    <div style="display:flex;gap:6px;align-items:center;flex-wrap:wrap;">
                        <a class="button button-small button-secondary" href="<?= e(url('post.php?id=' . (int)$p['id'])) ?>">View</a>
                        <form method="post">
                            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                            <input type="hidden" name="post_id" value="<?= (int)$p['id'] ?>">
                            <button class="button button-small button-secondary" type="submit" name="action" value="<?= !empty($p['is_pinned']) ? 'unpin' : 'pin' ?>"><?= !empty($p['is_pinned']) ? 'Unpin' : 'Pin' ?></button>
                        </form>
                        <form method="post" data-confirm="Permanently delete this post with all its comments, answers and images?">
                            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                            <input type="hidden" name="post_id" value="<?= (int)$p['id'] ?>">
                            <button class="button button-small button-danger" type="submit" name="action" value="delete">Delete</button>
                        </form>
                    </div>
                </div>
            </div>
        <?php endforeach; ?>
        <?php render_pagination('admin/posts.php', $page, $totalPages, array_filter(['q' => $q, 'type' => $typeFilter, 'visibility' => $visibilityFilter], static fn($v) => $v !== '')); ?>
    <?php endif; ?>
</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
