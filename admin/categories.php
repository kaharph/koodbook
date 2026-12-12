<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
$user = require_admin();
$pageTitle = 'Categories';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';
    $categoryId = (int)($_POST['category_id'] ?? 0);
    $name = trim((string)($_POST['name'] ?? ''));

    if ($action === 'create') {
        if (has_styled_text($name)) {
            flash(STYLED_TEXT_MESSAGE, 'error');
        } elseif ($name === '' || mb_strlen($name) > 80) {
            flash('Category name is required and must be 80 characters or fewer.', 'error');
        } else {
            $exists = $pdo->prepare('SELECT id FROM categories WHERE category_name = ?');
            $exists->execute([$name]);
            if ($exists->fetchColumn()) {
                flash('That category already exists.', 'error');
            } else {
                $pdo->prepare('INSERT INTO categories (category_name) VALUES (?)')->execute([$name]);
                flash('Category "' . $name . '" created.');
            }
        }
    } elseif ($action === 'rename' && $categoryId > 0) {
        if (has_styled_text($name)) {
            flash(STYLED_TEXT_MESSAGE, 'error');
        } elseif ($name === '' || mb_strlen($name) > 80) {
            flash('Category name is required and must be 80 characters or fewer.', 'error');
        } else {
            $conflict = $pdo->prepare('SELECT id FROM categories WHERE category_name = ? AND id <> ?');
            $conflict->execute([$name, $categoryId]);
            if ($conflict->fetchColumn()) {
                flash('Another category already uses that name.', 'error');
            } else {
                $pdo->prepare('UPDATE categories SET category_name = ? WHERE id = ?')->execute([$name, $categoryId]);
                flash('Category renamed.');
            }
        }
    } elseif ($action === 'delete' && $categoryId > 0) {
        // posts.category_id is ON DELETE SET NULL, so posts keep their content
        // and simply become uncategorised.
        $pdo->prepare('DELETE FROM categories WHERE id = ?')->execute([$categoryId]);
        flash('Category deleted. Its posts are now uncategorised.');
    }

    redirect('admin/categories.php');
}

$categories = $pdo->query('
SELECT c.id, c.category_name,
       (SELECT COUNT(*) FROM posts p WHERE p.category_id = c.id) AS post_count
FROM categories c
ORDER BY c.category_name')->fetchAll();

$uncategorised = (int)$pdo->query('SELECT COUNT(*) FROM posts WHERE category_id IS NULL')->fetchColumn();

require __DIR__ . '/../includes/header.php';
?>
<div class="narrow">
    <?php admin_nav('admin/categories.php'); ?>
    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:16px;flex-wrap:wrap;gap:12px;">
        <h1 style="margin:0;">Categories</h1>
        <span style="color:var(--muted);font-size:13px;"><?= count($categories) ?> categories · <?= number_format($uncategorised) ?> uncategorised posts</span>
    </div>

    <form class="card" method="post" style="padding:16px;display:flex;gap:8px;align-items:flex-end;margin-bottom:20px;">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="create">
        <label style="flex:1;">New category
            <input name="name" maxlength="80" required placeholder="e.g. DevOps" style="width:100%;padding:10px 14px;border:1px solid var(--border);background:var(--ivory);border-radius:8px;font:inherit;">
        </label>
        <button class="button" type="submit">Add category</button>
    </form>

    <?php if (!$categories): ?>
        <div class="card empty-state">No categories yet. Add one above so posts can be grouped.</div>
    <?php else: ?>
        <?php foreach ($categories as $cat): ?>
            <div class="card" style="padding:14px 16px;margin-bottom:10px;display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;">
                <div style="display:flex;align-items:center;gap:12px;flex:1;min-width:200px;">
                    <strong><?= e($cat['category_name']) ?></strong>
                    <small style="color:var(--muted);"><?= (int)$cat['post_count'] ?> post<?= (int)$cat['post_count'] === 1 ? '' : 's' ?></small>
                </div>
                <div style="display:flex;gap:6px;align-items:center;flex-wrap:wrap;">
                    <form method="post" style="display:flex;gap:6px;align-items:center;">
                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                        <input type="hidden" name="action" value="rename">
                        <input type="hidden" name="category_id" value="<?= (int)$cat['id'] ?>">
                        <input name="name" value="<?= e($cat['category_name']) ?>" maxlength="80" required aria-label="Rename category <?= e($cat['category_name']) ?>" style="padding:8px 12px;border:1px solid var(--border);background:var(--ivory);border-radius:8px;font:inherit;font-size:13px;width:170px;">
                        <button class="button button-small button-secondary" type="submit">Rename</button>
                    </form>
                    <form method="post" data-confirm="Delete the <?= e($cat['category_name']) ?> category? Its <?= (int)$cat['post_count'] ?> post(s) will become uncategorised.">
                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                        <input type="hidden" name="action" value="delete">
                        <input type="hidden" name="category_id" value="<?= (int)$cat['id'] ?>">
                        <button class="button button-small button-danger" type="submit">Delete</button>
                    </form>
                </div>
            </div>
        <?php endforeach; ?>
    <?php endif; ?>
</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
