<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
$user = require_admin();
$pageTitle = 'Tags';

$q = trim((string)($_GET['q'] ?? ''));
$sort = ($_GET['sort'] ?? 'popular') === 'name' ? 'name' : 'popular';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';
    $tagId = (int)($_POST['tag_id'] ?? 0);
    $name = trim((string)($_POST['name'] ?? ''));

    if ($action === 'create') {
        if (has_styled_text($name)) {
            flash(STYLED_TEXT_MESSAGE, 'error');
        } elseif ($name === '' || mb_strlen($name) > 60) {
            flash('Tag name is required and must be 60 characters or fewer.', 'error');
        } else {
            $slug = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($name)), '-');
            if ($slug === '') {
                flash('That tag name has no usable characters.', 'error');
            } else {
                $exists = $pdo->prepare('SELECT id FROM tags WHERE slug = ? OR name = ?');
                $exists->execute([$slug, $name]);
                if ($exists->fetchColumn()) {
                    flash('That tag already exists.', 'error');
                } else {
                    $pdo->prepare('INSERT INTO tags (name, slug) VALUES (?, ?)')->execute([$name, $slug]);
                    flash('Tag #' . $name . ' created.');
                }
            }
        }
    } elseif ($action === 'rename' && $tagId > 0) {
        if (has_styled_text($name)) {
            flash(STYLED_TEXT_MESSAGE, 'error');
        } elseif ($name === '' || mb_strlen($name) > 60) {
            flash('Tag name is required and must be 60 characters or fewer.', 'error');
        } else {
            $slug = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($name)), '-');
            $conflict = $pdo->prepare('SELECT id FROM tags WHERE (slug = ? OR name = ?) AND id <> ?');
            $conflict->execute([$slug, $name, $tagId]);
            if ($slug === '' || $conflict->fetchColumn()) {
                flash('Another tag already uses that name.', 'error');
            } else {
                $pdo->prepare('UPDATE tags SET name = ?, slug = ? WHERE id = ?')->execute([$name, $slug, $tagId]);
                flash('Tag renamed to #' . $name . '.');
            }
        }
    } elseif ($action === 'delete' && $tagId > 0) {
        $pdo->prepare('DELETE FROM post_tags WHERE tag_id = ?')->execute([$tagId]);
        $pdo->prepare('DELETE FROM tags WHERE id = ?')->execute([$tagId]);
        flash('Tag deleted from every post.');
    }

    redirect('admin/tags.php' . ($q !== '' ? '?q=' . urlencode($q) . '&sort=' . $sort : '?sort=' . $sort));
}

$where = $q !== '' ? 'WHERE t.name LIKE ?' : '';
$params = $q !== '' ? ['%' . $q . '%'] : [];
$order = $sort === 'name' ? 't.name ASC' : 'post_count DESC, t.name ASC';

$stmt = $pdo->prepare("
SELECT t.id, t.name, t.slug,
       (SELECT COUNT(*) FROM post_tags pt WHERE pt.tag_id = t.id) AS post_count
FROM tags t
$where
ORDER BY $order
LIMIT 300");
$stmt->execute($params);
$tags = $stmt->fetchAll();

$totalTags = (int)$pdo->query('SELECT COUNT(*) FROM tags')->fetchColumn();
$unusedTags = (int)$pdo->query('SELECT COUNT(*) FROM tags t WHERE NOT EXISTS (SELECT 1 FROM post_tags pt WHERE pt.tag_id = t.id)')->fetchColumn();

require __DIR__ . '/../includes/header.php';
?>
<div class="narrow">
    <?php admin_nav('admin/tags.php'); ?>
    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:16px;flex-wrap:wrap;gap:12px;">
        <h1 style="margin:0;">Tags</h1>
        <span style="color:var(--muted);font-size:13px;"><?= number_format($totalTags) ?> tags · <?= number_format($unusedTags) ?> unused</span>
    </div>

    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:16px;margin-bottom:20px;">
        <form class="card" method="post" style="padding:16px;display:flex;gap:8px;align-items:flex-end;">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="create">
            <label style="flex:1;">New tag
                <input name="name" maxlength="60" required placeholder="e.g. Docker" style="width:100%;padding:10px 14px;border:1px solid var(--border);background:var(--ivory);border-radius:8px;font:inherit;">
            </label>
            <button class="button" type="submit">Add</button>
        </form>
        <form method="get" class="card" style="padding:16px;display:flex;gap:8px;align-items:flex-end;">
            <label style="flex:1;">Find tag
                <input class="search-field" type="search" name="q" value="<?= e($q) ?>" placeholder="Search tags" style="width:100%;">
            </label>
            <input type="hidden" name="sort" value="<?= e($sort) ?>">
            <button class="button button-secondary" type="submit">Search</button>
        </form>
    </div>

    <div style="display:flex;gap:8px;margin-bottom:16px;">
        <a class="button button-small <?= $sort === 'popular' ? '' : 'button-secondary' ?>" href="<?= e(url('admin/tags.php?' . http_build_query(['q' => $q ?: null, 'sort' => 'popular']))) ?>">Most used</a>
        <a class="button button-small <?= $sort === 'name' ? '' : 'button-secondary' ?>" href="<?= e(url('admin/tags.php?' . http_build_query(['q' => $q ?: null, 'sort' => 'name']))) ?>">A–Z</a>
    </div>

    <?php if (!$tags): ?>
        <div class="card empty-state">No tags found.</div>
    <?php else: ?>
        <?php foreach ($tags as $t): ?>
            <div class="card" style="padding:14px 16px;margin-bottom:10px;display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;">
                <div style="display:flex;align-items:center;gap:12px;flex:1;min-width:200px;">
                    <a class="tag-chip" href="<?= e(url('index.php?tag=' . urlencode($t['slug']))) ?>">#<?= e($t['name']) ?></a>
                    <small style="color:var(--muted);"><?= (int)$t['post_count'] ?> post<?= (int)$t['post_count'] === 1 ? '' : 's' ?> · slug: <?= e($t['slug']) ?></small>
                </div>
                <div style="display:flex;gap:6px;align-items:center;flex-wrap:wrap;">
                    <form method="post" style="display:flex;gap:6px;align-items:center;">
                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                        <input type="hidden" name="action" value="rename">
                        <input type="hidden" name="tag_id" value="<?= (int)$t['id'] ?>">
                        <input name="name" value="<?= e($t['name']) ?>" maxlength="60" required aria-label="Rename tag <?= e($t['name']) ?>" style="padding:8px 12px;border:1px solid var(--border);background:var(--ivory);border-radius:8px;font:inherit;font-size:13px;width:150px;">
                        <button class="button button-small button-secondary" type="submit">Rename</button>
                    </form>
                    <form method="post" data-confirm="Delete #<?= e($t['name']) ?> from <?= (int)$t['post_count'] ?> post(s)? The posts themselves are kept.">
                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                        <input type="hidden" name="action" value="delete">
                        <input type="hidden" name="tag_id" value="<?= (int)$t['id'] ?>">
                        <button class="button button-small button-danger" type="submit">Delete</button>
                    </form>
                </div>
            </div>
        <?php endforeach; ?>
        <?php if ($totalTags > 300 && $q === ''): ?><p class="muted" style="text-align:center;">Showing the first 300 tags. Use search to narrow the list.</p><?php endif; ?>
    <?php endif; ?>
</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
