<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
$user = require_admin();
$pageTitle = 'Platform Statistics';

$stats = [
    'users' => (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn(),
    'active_users' => (int)$pdo->query("SELECT COUNT(*) FROM users WHERE status = 'active'")->fetchColumn(),
    'suspended_users' => (int)$pdo->query("SELECT COUNT(*) FROM users WHERE status = 'suspended'")->fetchColumn(),
    'admins' => (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin'")->fetchColumn(),
    'verified_users' => (int)$pdo->query('SELECT COUNT(*) FROM users WHERE email_verified_at IS NOT NULL')->fetchColumn(),
    'posts' => (int)$pdo->query('SELECT COUNT(*) FROM posts')->fetchColumn(),
    'discussions' => (int)$pdo->query("SELECT COUNT(*) FROM posts WHERE post_type = 'discussion'")->fetchColumn(),
    'questions' => (int)$pdo->query("SELECT COUNT(*) FROM posts WHERE post_type = 'question'")->fetchColumn(),
    'snippets' => (int)$pdo->query("SELECT COUNT(*) FROM posts WHERE post_type = 'snippet'")->fetchColumn(),
    'projects' => (int)$pdo->query("SELECT COUNT(*) FROM posts WHERE post_type = 'project'")->fetchColumn(),
    'unanswered' => (int)$pdo->query("SELECT COUNT(*) FROM posts p WHERE p.post_type = 'question' AND NOT EXISTS (SELECT 1 FROM answers a WHERE a.question_post_id = p.id)")->fetchColumn(),
    'comments' => (int)$pdo->query('SELECT COUNT(*) FROM comments')->fetchColumn(),
    'likes' => (int)$pdo->query('SELECT COUNT(*) FROM likes')->fetchColumn(),
    'follows' => (int)$pdo->query('SELECT COUNT(*) FROM follows')->fetchColumn(),
    'answers' => (int)$pdo->query('SELECT COUNT(*) FROM answers')->fetchColumn(),
    'accepted' => (int)$pdo->query('SELECT COUNT(*) FROM posts WHERE accepted_answer_id IS NOT NULL')->fetchColumn(),
    'bookmarks' => (int)$pdo->query('SELECT COUNT(*) FROM post_bookmarks')->fetchColumn(),
    'notifications' => (int)$pdo->query('SELECT COUNT(*) FROM notifications')->fetchColumn(),
    'reports_open' => open_report_count($pdo),
    'tags' => (int)$pdo->query('SELECT COUNT(*) FROM tags')->fetchColumn(),
    'categories' => (int)$pdo->query('SELECT COUNT(*) FROM categories')->fetchColumn(),
];

$week = [
    'users' => (int)$pdo->query('SELECT COUNT(*) FROM users WHERE created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)')->fetchColumn(),
    'posts' => (int)$pdo->query('SELECT COUNT(*) FROM posts WHERE created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)')->fetchColumn(),
    'comments' => (int)$pdo->query('SELECT COUNT(*) FROM comments WHERE created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)')->fetchColumn(),
    'answers' => (int)$pdo->query('SELECT COUNT(*) FROM answers WHERE created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)')->fetchColumn(),
];

// People who wrote something this week, counted once even with several posts.
$week['writers'] = (int)$pdo->query("
SELECT COUNT(*) FROM (
    SELECT user_id FROM posts WHERE created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)
    UNION SELECT user_id FROM comments WHERE created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)
    UNION SELECT user_id FROM answers WHERE created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)
) w")->fetchColumn();

$topContributors = $pdo->query('
SELECT u.id, u.name, u.profile_picture,
       (SELECT COUNT(*) FROM posts p WHERE p.user_id = u.id) AS post_count,
       (SELECT COUNT(*) FROM answers a WHERE a.user_id = u.id) AS answer_count,
       (SELECT COUNT(*) FROM comments c WHERE c.user_id = u.id) AS comment_count
FROM users u
ORDER BY (post_count + answer_count + comment_count) DESC, u.created_at ASC
LIMIT 5')->fetchAll();

$topTags = $pdo->query('
SELECT t.name, t.slug, COUNT(pt.post_id) AS uses
FROM tags t JOIN post_tags pt ON pt.tag_id = t.id
GROUP BY t.id ORDER BY uses DESC LIMIT 8')->fetchAll();

$recentUsers = $pdo->query('SELECT id, name, email, role, status, created_at FROM users ORDER BY created_at DESC LIMIT 5')->fetchAll();
$recentPosts = $pdo->query('SELECT p.id, p.title, p.post_type, p.created_at, u.name AS author FROM posts p JOIN users u ON u.id = p.user_id ORDER BY p.created_at DESC LIMIT 5')->fetchAll();

$statCards = [
    ['label' => 'Total Users', 'value' => $stats['users'], 'color' => 'var(--green-forest)', 'sub' => $week['users'] . ' new this week · ' . $stats['verified_users'] . ' verified', 'href' => 'admin/users.php'],
    ['label' => 'Active Writers', 'value' => $week['writers'], 'color' => 'var(--green-forest)', 'sub' => 'wrote in the last 7 days', 'href' => 'admin/users.php'],
    ['label' => 'Active Users', 'value' => $stats['active_users'], 'color' => 'var(--green-forest)', 'sub' => $stats['suspended_users'] . ' suspended', 'href' => 'admin/users.php'],
    ['label' => 'Total Posts', 'value' => $stats['posts'], 'color' => 'var(--green-forest)', 'sub' => $week['posts'] . ' this week', 'href' => 'admin/posts.php'],
    ['label' => 'Questions', 'value' => $stats['questions'], 'color' => '#b7791f', 'sub' => $stats['unanswered'] . ' unanswered', 'href' => 'admin/posts.php?type=question'],
    ['label' => 'Snippets', 'value' => $stats['snippets'], 'color' => '#276749', 'sub' => null, 'href' => 'admin/posts.php?type=snippet'],
    ['label' => 'Projects', 'value' => $stats['projects'], 'color' => '#6b46c1', 'sub' => null, 'href' => 'admin/posts.php?type=project'],
    ['label' => 'Comments', 'value' => $stats['comments'], 'color' => 'var(--charcoal)', 'sub' => $week['comments'] . ' this week', 'href' => 'admin/comments.php'],
    ['label' => 'Answers', 'value' => $stats['answers'], 'color' => '#1d70b8', 'sub' => $stats['accepted'] . ' accepted', 'href' => 'admin/comments.php?kind=answers'],
    ['label' => 'Likes', 'value' => $stats['likes'], 'color' => '#d69e2e', 'sub' => null, 'href' => null],
    ['label' => 'Follows', 'value' => $stats['follows'], 'color' => 'var(--green-forest)', 'sub' => null, 'href' => null],
    ['label' => 'Open Reports', 'value' => $stats['reports_open'], 'color' => '#d9534f', 'sub' => null, 'href' => 'admin/reports.php'],
    ['label' => 'Tags', 'value' => $stats['tags'], 'color' => 'var(--green-forest)', 'sub' => $stats['categories'] . ' categories', 'href' => 'admin/tags.php'],
];

require __DIR__ . '/../includes/header.php';
?>
<div class="narrow">
    <?php admin_nav('admin/stats.php'); ?>
    <h1>Platform Statistics</h1>
    <p style="color:var(--muted);margin-top:0;">Snapshot as of <?= date('M j, Y H:i') ?></p>

    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:12px;margin:20px 0;">
        <?php foreach ($statCards as $card): ?>
            <?php $tag = $card['href'] ? 'a' : 'div'; ?>
            <<?= $tag ?> class="card" <?= $card['href'] ? 'href="' . e(url($card['href'])) . '"' : '' ?> style="text-align:center;padding:18px;text-decoration:none;color:inherit;">
                <div style="font-size:30px;font-weight:800;color:<?= $card['color'] ?>;"><?= number_format((int)$card['value']) ?></div>
                <div style="color:var(--muted);font-size:13px;"><?= e($card['label']) ?></div>
                <?php if ($card['sub']): ?><div style="color:var(--muted);font-size:12px;margin-top:4px;"><?= e($card['sub']) ?></div><?php endif; ?>
            </<?= $tag ?>>
        <?php endforeach; ?>
    </div>

    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(280px,1fr));gap:16px;margin-bottom:16px;">
        <div class="card" style="padding:20px;">
            <h2 style="margin:0 0 10px;font-size:18px;">Top contributors</h2>
            <?php if (!$topContributors): ?><p class="muted" style="margin:0;">No activity yet.</p><?php endif; ?>
            <?php foreach ($topContributors as $i => $c): ?>
                <div style="display:flex;align-items:center;gap:10px;padding:8px 0;border-bottom:1px solid var(--border-light);">
                    <strong style="color:var(--muted);width:16px;"><?= $i + 1 ?></strong>
                    <?= avatar_html($c['profile_picture'], $c['name'], 'avatar avatar-small') ?>
                    <div style="flex:1;">
                        <a class="title-link" href="<?= e(url('admin/user.php?id=' . (int)$c['id'])) ?>"><strong><?= e($c['name']) ?></strong></a>
                        <div style="color:var(--muted);font-size:12px;"><?= (int)$c['post_count'] ?> posts · <?= (int)$c['answer_count'] ?> answers · <?= (int)$c['comment_count'] ?> comments</div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
        <div class="card" style="padding:20px;">
            <h2 style="margin:0 0 10px;font-size:18px;">Most used tags</h2>
            <?php if (!$topTags): ?><p class="muted" style="margin:0;">No tags in use yet.</p><?php endif; ?>
            <div class="tag-cloud">
                <?php foreach ($topTags as $t): ?>
                    <a class="tag-chip" href="<?= e(url('index.php?tag=' . urlencode($t['slug']))) ?>">#<?= e($t['name']) ?> <small><?= (int)$t['uses'] ?></small></a>
                <?php endforeach; ?>
            </div>
        </div>
    </div>

    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(280px,1fr));gap:16px;">
        <div class="card" style="padding:20px;">
            <h2 style="margin:0 0 8px;font-size:18px;">Recent users</h2>
            <?php foreach ($recentUsers as $u): ?>
                <div style="padding:8px 0;border-bottom:1px solid var(--border-light);display:flex;justify-content:space-between;gap:10px;">
                    <div><a class="title-link" href="<?= e(url('admin/user.php?id=' . (int)$u['id'])) ?>"><strong><?= e($u['name']) ?></strong></a> <small style="color:var(--muted);"><?= e($u['email']) ?></small></div>
                    <div style="text-align:right;"><span class="type-pill type-<?= e($u['role']) ?>"><?= ucfirst($u['role']) ?></span> <span class="type-pill type-<?= e($u['status']) ?>"><?= ucfirst($u['status']) ?></span><br><small style="color:var(--muted);"><?= date('M j, Y', strtotime($u['created_at'])) ?></small></div>
                </div>
            <?php endforeach; ?>
        </div>
        <div class="card" style="padding:20px;">
            <h2 style="margin:0 0 8px;font-size:18px;">Recent posts</h2>
            <?php foreach ($recentPosts as $p): ?>
                <div style="padding:8px 0;border-bottom:1px solid var(--border-light);">
                    <a class="title-link" href="<?= e(url('post.php?id=' . (int)$p['id'])) ?>"><strong><?= e($p['title'] ?: 'Untitled') ?></strong></a>
                    <span class="type-pill type-<?= e($p['post_type']) ?>"><?= ucfirst($p['post_type']) ?></span><br>
                    <small style="color:var(--muted);">by <?= e($p['author']) ?> · <?= e(time_ago($p['created_at'])) ?></small>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
