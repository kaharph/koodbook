<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
$user = require_admin();
$pageTitle = 'User Detail';

$targetId = (int)($_GET['id'] ?? 0);

function load_admin_target(PDO $pdo, int $id): ?array {
    $stmt = $pdo->prepare('SELECT * FROM users WHERE id = ?');
    $stmt->execute([$id]);
    return $stmt->fetch() ?: null;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $targetId = (int)($_POST['user_id'] ?? $targetId);
    $action = $_POST['action'] ?? '';
    $target = load_admin_target($pdo, $targetId);

    if (!$target) {
        flash('User not found.', 'error');
        redirect('admin/users.php');
    }

    $isSelf = (int)$target['id'] === (int)$user['id'];

    switch ($action) {
        case 'suspend':
            if ($isSelf) { flash('You cannot suspend your own account.', 'error'); break; }
            $pdo->prepare("UPDATE users SET status = 'suspended' WHERE id = ?")->execute([$targetId]);
            flash($target['name'] . ' suspended.');
            break;
        case 'activate':
            $pdo->prepare("UPDATE users SET status = 'active' WHERE id = ?")->execute([$targetId]);
            flash($target['name'] . ' activated.');
            break;
        case 'promote':
            $pdo->prepare("UPDATE users SET role = 'admin' WHERE id = ?")->execute([$targetId]);
            flash($target['name'] . ' promoted to admin.');
            break;
        case 'demote':
            if ($isSelf) { flash('You cannot demote yourself.', 'error'); break; }
            $pdo->prepare("UPDATE users SET role = 'user' WHERE id = ?")->execute([$targetId]);
            flash($target['name'] . ' demoted to user.');
            break;
        case 'reset_password':
            $newPassword = (string)($_POST['new_password'] ?? '');
            if ($newPassword === '') $newPassword = bin2hex(random_bytes(5));
            if (strlen($newPassword) < 8) {
                flash('The new password must be at least 8 characters.', 'error');
                break;
            }
            // The reset must also end every session for that account, or a
            // stolen cookie would keep working with the old password.
            $pdo->prepare('UPDATE users SET password = ?, session_version = session_version + 1 WHERE id = ?')
                ->execute([hash_password($newPassword), $targetId]);
            if ($isSelf) {
                // Keep this admin signed in after resetting their own password.
                $versionStmt = $pdo->prepare('SELECT session_version FROM users WHERE id = ?');
                $versionStmt->execute([$targetId]);
                $_SESSION['session_version'] = (int)$versionStmt->fetchColumn();
            }
            flash('Password for ' . $target['name'] . ' reset. New password: ' . $newPassword
                . ' — share it securely, it is shown only once. Their other sessions were signed out.');
            break;
        case 'delete':
            if ($isSelf) { flash('You cannot delete your own account.', 'error'); break; }
            if ($target['role'] === 'admin') {
                $admins = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin' AND status = 'active'")->fetchColumn();
                if ($admins <= 1) { flash('The last active admin cannot be deleted.', 'error'); break; }
            }
            $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$targetId]);
            flash($target['name'] . ' and all of their content were deleted.');
            redirect('admin/users.php');
    }
    redirect('admin/user.php?id=' . $targetId);
}

$target = load_admin_target($pdo, $targetId);
if (!$target) {
    http_response_code(404);
    require __DIR__ . '/../includes/header.php';
    echo '<div class="narrow"><div class="card empty-state">User not found. <a class="more-link" href="' . e(url('admin/users.php')) . '">Back to users</a></div></div>';
    require __DIR__ . '/../includes/footer.php';
    exit;
}

$statStmt = $pdo->prepare('
SELECT
  (SELECT COUNT(*) FROM posts WHERE user_id = ?) AS posts,
  (SELECT COUNT(*) FROM comments WHERE user_id = ?) AS comments,
  (SELECT COUNT(*) FROM answers WHERE user_id = ?) AS answers,
  (SELECT COUNT(*) FROM likes WHERE user_id = ?) AS likes_given,
  (SELECT COUNT(*) FROM follows WHERE follower_id = ?) AS following,
  (SELECT COUNT(*) FROM follows WHERE followed_id = ?) AS followers
');
$statStmt->execute(array_fill(0, 6, $targetId));
$counts = $statStmt->fetch() ?: [];

$postsStmt = $pdo->prepare('
SELECT p.id, p.title, p.post_type, p.created_at,
       (SELECT COUNT(*) FROM likes l WHERE l.post_id = p.id) AS like_count,
       (SELECT COUNT(*) FROM comments cm WHERE cm.post_id = p.id) AS comment_count,
       (SELECT COUNT(*) FROM reports r WHERE r.post_id = p.id AND r.status = \'open\') AS open_reports
FROM posts p WHERE p.user_id = ? ORDER BY p.created_at DESC LIMIT 10');
$postsStmt->execute([$targetId]);
$recentPosts = $postsStmt->fetchAll();

$commentsStmt = $pdo->prepare('
SELECT cm.id, cm.comment, cm.created_at, cm.post_id, p.title AS post_title
FROM comments cm LEFT JOIN posts p ON p.id = cm.post_id
WHERE cm.user_id = ? ORDER BY cm.created_at DESC LIMIT 5');
$commentsStmt->execute([$targetId]);
$recentComments = $commentsStmt->fetchAll();
// The list is a summary, so each comment becomes one short line. Line breaks
// collapse to spaces, and the cut happens before e() so the ellipsis is safe.
foreach ($recentComments as &$recentComment) {
    $plain = trim((string)preg_replace('/\s+/u', ' ', (string)$recentComment['comment']));
    $recentComment['snippet'] = mb_strimwidth($plain, 0, 160, '…');
}
unset($recentComment);

$skillsStmt = $pdo->prepare('SELECT skill_name FROM user_skills WHERE user_id = ? ORDER BY skill_name');
$skillsStmt->execute([$targetId]);
$skills = $skillsStmt->fetchAll(PDO::FETCH_COLUMN);

$reportStmt = $pdo->prepare('
SELECT COUNT(*) FROM reports r
LEFT JOIN posts p ON p.id = r.post_id
LEFT JOIN comments cm ON cm.id = r.comment_id
LEFT JOIN answers a ON a.id = r.answer_id
WHERE r.status = \'open\' AND (p.user_id = ? OR cm.user_id = ? OR a.user_id = ?)');
$reportStmt->execute([$targetId, $targetId, $targetId]);
$openReportsAgainst = (int)$reportStmt->fetchColumn();

$typeLabels = ['discussion' => 'Discussion', 'question' => 'Question', 'snippet' => 'Snippet', 'project' => 'Project'];
$isSelf = (int)$target['id'] === (int)$user['id'];

require __DIR__ . '/../includes/header.php';
?>
<div class="narrow">
    <?php admin_nav('admin/users.php'); ?>
    <p class="back-link-row"><?php back_link(url('admin/users.php'), 'Back to users'); ?></p>

    <div class="card" style="padding:20px;margin-bottom:16px;">
        <div style="display:flex;gap:16px;align-items:flex-start;flex-wrap:wrap;">
            <?= avatar_html($target['profile_picture'], $target['name']) ?>
            <div style="flex:1;min-width:220px;">
                <h1 style="margin:0 0 4px;font-size:24px;"><?= e($target['name']) ?></h1>
                <div style="color:var(--muted);font-size:14px;margin-bottom:8px;"><?= e($target['email']) ?></div>
                <div style="display:flex;gap:6px;flex-wrap:wrap;margin-bottom:8px;">
                    <span class="type-pill type-<?= e($target['role']) ?>"><?= ucfirst($target['role']) ?></span>
                    <span class="type-pill type-<?= e($target['status']) ?>"><?= ucfirst($target['status']) ?></span>
                    <span class="type-pill type-discussion">Joined <?= date('M j, Y', strtotime($target['created_at'])) ?></span>
                    <?php if ($openReportsAgainst > 0): ?><span class="type-pill type-open"><?= $openReportsAgainst ?> open report<?= $openReportsAgainst === 1 ? '' : 's' ?></span><?php endif; ?>
                    <?php if ($isSelf): ?><span class="type-pill type-resolved">You</span><?php endif; ?>
                </div>
                <?php if (!empty($target['headline'])): ?><p style="margin:0 0 6px;font-weight:600;"><?= e($target['headline']) ?></p><?php endif; ?>
                <?php if (!empty($target['bio'])): ?><p style="margin:0 0 8px;color:var(--muted);"><?= e($target['bio']) ?></p><?php endif; ?>
                <?php if (!empty($target['location'])): ?><p style="margin:0 0 4px;color:var(--muted);font-size:13px;">📍 <?= e($target['location']) ?></p><?php endif; ?>
                <div style="display:flex;gap:12px;flex-wrap:wrap;font-size:13px;">
                    <?php if (!empty($target['website_url'])): ?><a class="more-link" href="<?= e($target['website_url']) ?>" target="_blank" rel="noopener noreferrer">Website ↗</a><?php endif; ?>
                    <?php if (!empty($target['github_url'])): ?><a class="more-link" href="<?= e($target['github_url']) ?>" target="_blank" rel="noopener noreferrer">GitHub ↗</a><?php endif; ?>
                    <a class="more-link" href="<?= e(url('profile.php?id=' . (int)$target['id'])) ?>">Public profile ↗</a>
                </div>
                <?php if ($skills): ?>
                    <div class="tag-row" style="margin-top:10px;"><?php foreach ($skills as $skill): ?><span class="tag-chip"><?= e($skill) ?></span><?php endforeach; ?></div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(120px,1fr));gap:10px;margin-bottom:16px;">
        <?php foreach (['posts' => 'Posts', 'comments' => 'Comments', 'answers' => 'Answers', 'followers' => 'Followers', 'following' => 'Following', 'likes_given' => 'Likes given'] as $key => $label): ?>
            <div class="card" style="padding:14px;text-align:center;">
                <div style="font-size:22px;font-weight:800;color:var(--green-forest);"><?= number_format((int)($counts[$key] ?? 0)) ?></div>
                <div style="color:var(--muted);font-size:12px;"><?= e($label) ?></div>
            </div>
        <?php endforeach; ?>
    </div>

    <div class="card" style="padding:20px;margin-bottom:16px;">
        <h2 style="margin-top:0;font-size:18px;">Account actions</h2>
        <form method="post" style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:16px;">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="user_id" value="<?= (int)$target['id'] ?>">
            <?php if ($target['status'] === 'active'): ?>
                <button class="button button-secondary" type="submit" name="action" value="suspend" <?= $isSelf ? 'disabled' : '' ?>>Suspend account</button>
            <?php else: ?>
                <button class="button" type="submit" name="action" value="activate">Activate account</button>
            <?php endif; ?>
            <?php if ($target['role'] === 'user'): ?>
                <button class="button button-secondary" type="submit" name="action" value="promote">Promote to admin</button>
            <?php else: ?>
                <button class="button button-secondary" type="submit" name="action" value="demote" <?= $isSelf ? 'disabled' : '' ?>>Demote to user</button>
            <?php endif; ?>
        </form>

        <form method="post" style="display:flex;gap:8px;flex-wrap:wrap;align-items:flex-end;padding-top:16px;border-top:1px solid var(--border-light);">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="user_id" value="<?= (int)$target['id'] ?>">
            <input type="hidden" name="action" value="reset_password">
            <label style="flex:1;min-width:200px;">Set a new password
                <input name="new_password" minlength="8" placeholder="Leave blank to generate a random password" style="width:100%;padding:10px 14px;border:1px solid var(--border);background:var(--ivory);border-radius:8px;font:inherit;">
            </label>
            <button class="button button-secondary" type="submit">Reset password</button>
        </form>

        <?php if (!$isSelf): ?>
        <form method="post" style="margin-top:16px;padding-top:16px;border-top:1px solid var(--border-light);" data-confirm="Permanently delete <?= e($target['name']) ?> and ALL of their posts, comments and answers? This cannot be undone.">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="user_id" value="<?= (int)$target['id'] ?>">
            <input type="hidden" name="action" value="delete">
            <button class="button button-danger" type="submit">Delete user and content</button>
        </form>
        <?php endif; ?>
    </div>

    <div class="card" style="padding:20px;margin-bottom:16px;">
        <h2 style="margin-top:0;font-size:18px;">Recent posts</h2>
        <?php if (!$recentPosts): ?>
            <p class="muted">No posts yet.</p>
        <?php else: ?>
            <?php foreach ($recentPosts as $p): ?>
                <div style="padding:10px 0;border-bottom:1px solid var(--border-light);">
                    <a class="title-link" href="<?= e(url('post.php?id=' . (int)$p['id'])) ?>"><strong><?= e($p['title'] ?: 'Untitled ' . $p['post_type']) ?></strong></a>
                    <span class="type-pill type-<?= e($p['post_type']) ?>"><?= e($typeLabels[$p['post_type']] ?? $p['post_type']) ?></span>
                    <?php if ((int)$p['open_reports'] > 0): ?><span class="type-pill type-open"><?= (int)$p['open_reports'] ?> open</span><?php endif; ?>
                    <div style="color:var(--muted);font-size:13px;margin-top:2px;"><?= e(time_ago($p['created_at'])) ?> · <?= (int)$p['like_count'] ?> likes · <?= (int)$p['comment_count'] ?> comments</div>
                </div>
            <?php endforeach; ?>
            <p style="margin-bottom:0;"><a class="more-link" href="<?= e(url('admin/posts.php?q=' . urlencode($target['name']))) ?>">All posts by this user</a></p>
        <?php endif; ?>
    </div>

    <div class="card" style="padding:20px;">
        <h2 style="margin-top:0;font-size:18px;">Recent comments</h2>
        <?php if (!$recentComments): ?>
            <p class="muted">No comments yet.</p>
        <?php else: ?>
            <?php foreach ($recentComments as $c): ?>
                <div style="padding:10px 0;border-bottom:1px solid var(--border-light);">
                    <p style="margin:0 0 4px;line-height:1.5;overflow-wrap:anywhere;"><?= e($c['snippet']) ?></p>
                    <div style="color:var(--muted);font-size:13px;">on <a class="more-link" href="<?= e(url('post.php?id=' . (int)$c['post_id'] . '#comment-' . (int)$c['id'])) ?>"><?= e($c['post_title'] ?: 'post #' . (int)$c['post_id']) ?></a> · <?= e(time_ago($c['created_at'])) ?></div>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>
</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
