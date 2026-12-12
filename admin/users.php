<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
$user = require_admin();
$pageTitle = 'User Management';

$q = trim((string)($_GET['q'] ?? ''));
$roleFilter = trim((string)($_GET['role'] ?? ''));
$statusFilter = trim((string)($_GET['status'] ?? ''));
$page = max(1, (int)($_GET['page'] ?? 1));
$limit = 20;
$offset = ($page - 1) * $limit;

$where = ['1=1'];
$params = [];
if ($q !== '') { $where[] = '(name LIKE ? OR email LIKE ?)'; $like = '%' . $q . '%'; array_push($params, $like, $like); }
if ($roleFilter !== '') { $where[] = 'role = ?'; $params[] = $roleFilter; }
if ($statusFilter !== '') { $where[] = 'status = ?'; $params[] = $statusFilter; }
$whereSql = 'WHERE ' . implode(' AND ', $where);

$countStmt = $pdo->prepare("SELECT COUNT(*) FROM users $whereSql");
$countStmt->execute($params);
$total = (int)$countStmt->fetchColumn();
$totalPages = max(1, (int)ceil($total / $limit));

$stmt = $pdo->prepare("SELECT u.id, u.name, u.email, u.role, u.status, u.profile_picture, u.created_at,
    (SELECT COUNT(*) FROM posts p WHERE p.user_id = u.id) posts_count
    FROM users u $whereSql ORDER BY u.created_at DESC LIMIT $limit OFFSET $offset");
$stmt->execute($params);
$users = $stmt->fetchAll();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $targetId = (int)($_POST['user_id'] ?? 0);
    $action = $_POST['action'] ?? '';
    if ($targetId === (int)$user['id']) {
        flash('Use your own settings to change your account.', 'error');
    } else {
        $t = $pdo->prepare('SELECT id, name, role, status FROM users WHERE id = ?');
        $t->execute([$targetId]);
        $target = $t->fetch();
        if (!$target) {
            flash('That user no longer exists.', 'error');
        } else {
            if ($action === 'suspend') {
                $pdo->prepare('UPDATE users SET status = "suspended" WHERE id = ?')->execute([$targetId]);
                flash('User suspended.');
            } elseif ($action === 'activate') {
                $pdo->prepare('UPDATE users SET status = "active" WHERE id = ?')->execute([$targetId]);
                flash('User activated.');
            } elseif ($action === 'promote') {
                $pdo->prepare('UPDATE users SET role = "admin" WHERE id = ?')->execute([$targetId]);
                flash('User promoted to admin.');
            } elseif ($action === 'demote') {
                $pdo->prepare('UPDATE users SET role = "user" WHERE id = ?')->execute([$targetId]);
                flash('Admin demoted to user.');
            }
        }
    }
    // Return to the same filtered page, but with the known filters only.
    $returnQuery = array_filter([
        'q' => $q,
        'role' => $roleFilter,
        'status' => $statusFilter,
        'page' => $page > 1 ? $page : null,
    ], static fn($value) => $value !== null && $value !== '');
    redirect('admin/users.php' . ($returnQuery ? '?' . http_build_query($returnQuery) : ''));
}

require __DIR__ . '/../includes/header.php';
?>
<div class="narrow">
    <?php admin_nav('admin/users.php'); ?>
    <h1>User Management</h1>
    <form method="get" style="display:flex;gap:8px;margin:16px 0;flex-wrap:wrap;">
        <input class="search-field" type="search" name="q" placeholder="Search name or email" value="<?= e($q) ?>" style="flex:1;min-width:200px;">
        <select name="role" style="padding:10px 14px;border:1px solid var(--border);background:var(--ivory);border-radius:8px;font:inherit;"><option value="">All roles</option><option value="user" <?= $roleFilter==='user'?'selected':''?>>User</option><option value="admin" <?= $roleFilter==='admin'?'selected':''?>>Admin</option></select>
        <select name="status" style="padding:10px 14px;border:1px solid var(--border);background:var(--ivory);border-radius:8px;font:inherit;"><option value="">All status</option><option value="active" <?= $statusFilter==='active'?'selected':''?>>Active</option><option value="suspended" <?= $statusFilter==='suspended'?'selected':''?>>Suspended</option></select>
        <button class="button" type="submit">Filter</button>
    </form>

    <?php if (!$users): ?>
        <div class="card empty-state">No users match your filters.</div>
    <?php else: ?>
        <?php foreach ($users as $u): ?>
            <div class="card" style="padding:16px;display:flex;justify-content:space-between;align-items:center;gap:16px;flex-wrap:wrap;margin-bottom:12px;">
                <div style="display:flex;align-items:center;gap:12px;flex:1;min-width:200px;">
                    <a href="<?= e(url('profile.php?id=' . (int)$u['id'])) ?>" aria-label="View <?= e($u['name']) ?>'s profile"><?= avatar_html($u['profile_picture'], $u['name'], 'avatar avatar-small') ?></a>
                    <div>
                        <a class="title-link" href="<?= e(url('admin/user.php?id=' . (int)$u['id'])) ?>"><strong><?= e($u['name']) ?></strong></a>
                        <small style="color:var(--muted);margin-left:8px;"><?= e($u['email']) ?></small>
                        <br>
                        <span class="type-pill type-<?= e($u['role']) ?>"><?= ucfirst($u['role']) ?></span>
                        <span class="type-pill type-<?= e($u['status']) ?>"><?= ucfirst($u['status']) ?></span>
                        <small style="color:var(--muted);margin-left:8px;"><?= (int)$u['posts_count'] ?> posts · Joined <?= date('M Y', strtotime($u['created_at'])) ?></small>
                    </div>
                </div>
                <div style="display:flex;gap:6px;align-items:center;flex-wrap:wrap;">
                <a class="button button-small button-secondary" href="<?= e(url('admin/user.php?id=' . (int)$u['id'])) ?>">Manage</a>
                <?php if ((int)$u['id'] === (int)$user['id']): ?>
                    <span class="muted" style="font-size:12px;">This is you</span>
                <?php else: ?>
                <form method="post" style="display:flex;gap:6px;">
                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>">
                    <?php if ($u['status'] === 'active'): ?>
                        <button class="button button-small button-secondary" type="submit" name="action" value="suspend">Suspend</button>
                    <?php else: ?>
                        <button class="button button-small" type="submit" name="action" value="activate">Activate</button>
                    <?php endif; ?>
                    <?php if ($u['role'] === 'user'): ?>
                        <button class="button button-small button-secondary" type="submit" name="action" value="promote">Promote</button>
                    <?php else: ?>
                        <button class="button button-small button-secondary" type="submit" name="action" value="demote">Demote</button>
                    <?php endif; ?>
                </form>
                <?php endif; ?>
                </div>
            </div>
        <?php endforeach; ?>
        <?php render_pagination('admin/users.php', $page, $totalPages, ['q' => $q, 'role' => $roleFilter, 'status' => $statusFilter]); ?>
    <?php endif; ?>
</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>