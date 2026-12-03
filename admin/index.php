<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';
$user = require_admin();
$pageTitle = 'Admin Panel';

$stats = [
    'users' => (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn(),
    'suspended' => (int)$pdo->query("SELECT COUNT(*) FROM users WHERE status = 'suspended'")->fetchColumn(),
    'posts' => (int)$pdo->query('SELECT COUNT(*) FROM posts')->fetchColumn(),
    'posts_today' => (int)$pdo->query('SELECT COUNT(*) FROM posts WHERE created_at >= CURDATE()')->fetchColumn(),
    'questions' => (int)$pdo->query("SELECT COUNT(*) FROM posts WHERE post_type = 'question'")->fetchColumn(),
    'unanswered' => (int)$pdo->query("SELECT COUNT(*) FROM posts p WHERE p.post_type = 'question' AND NOT EXISTS (SELECT 1 FROM answers a WHERE a.question_post_id = p.id)")->fetchColumn(),
    'comments' => (int)$pdo->query('SELECT COUNT(*) FROM comments')->fetchColumn(),
    'answers' => (int)$pdo->query('SELECT COUNT(*) FROM answers')->fetchColumn(),
    'reports_open' => open_report_count($pdo),
    'new_users_week' => (int)$pdo->query('SELECT COUNT(*) FROM users WHERE created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)')->fetchColumn(),
];

$openReports = $pdo->query("
SELECT r.id, r.reason, r.created_at, r.post_id, r.comment_id, r.answer_id,
       reporter.name AS reporter_name,
       p.title AS post_title, c.comment AS comment_text, a.body AS answer_body
FROM reports r
JOIN users reporter ON reporter.id = r.reporter_id
LEFT JOIN posts p ON p.id = r.post_id
LEFT JOIN comments c ON c.id = r.comment_id
LEFT JOIN answers a ON a.id = r.answer_id
WHERE r.status = 'open'
ORDER BY r.created_at DESC
LIMIT 5")->fetchAll();

$recentUsers = $pdo->query('SELECT id, name, email, role, status, created_at FROM users ORDER BY created_at DESC LIMIT 5')->fetchAll();
$flaggedUsers = $pdo->query("SELECT id, name, status, created_at FROM users WHERE status = 'suspended' ORDER BY created_at DESC LIMIT 5")->fetchAll();

require __DIR__ . '/../includes/header.php';
?>
<div class="narrow">
    <?php admin_nav('admin/index.php'); ?>

    <div style="display:flex;justify-content:space-between;align-items:flex-end;gap:12px;flex-wrap:wrap;margin-bottom:20px;">
        <div>
            <h1 style="margin:0 0 4px;">Admin Panel</h1>
            <p style="margin:0;color:var(--muted);">Signed in as <?= e($user['name']) ?> · <?= date('M j, Y') ?></p>
        </div>
        <div style="display:flex;gap:8px;">
            <a class="button button-small button-secondary" href="<?= e(url('admin/posts.php')) ?>">Manage content</a>
            <a class="button button-small" href="<?= e(url('admin/reports.php')) ?>">Review reports<?= $stats['reports_open'] ? ' (' . (int)$stats['reports_open'] . ')' : '' ?></a>
        </div>
    </div>

    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:12px;margin-bottom:24px;">
        <a class="card card-link" href="<?= e(url('admin/users.php')) ?>" style="padding:18px;">
            <div style="font-size:26px;font-weight:800;color:var(--green-forest);"><?= number_format($stats['users']) ?></div>
            <div style="color:var(--muted);font-size:13px;">Users</div>
            <div style="font-size:12px;color:var(--muted);margin-top:4px;"><?= number_format($stats['new_users_week']) ?> new this week</div>
        </a>
        <a class="card card-link" href="<?= e(url('admin/posts.php')) ?>" style="padding:18px;">
            <div style="font-size:26px;font-weight:800;color:var(--green-forest);"><?= number_format($stats['posts']) ?></div>
            <div style="color:var(--muted);font-size:13px;">Posts</div>
            <div style="font-size:12px;color:var(--muted);margin-top:4px;"><?= number_format($stats['posts_today']) ?> today</div>
        </a>
        <a class="card card-link" href="<?= e(url('questions.php')) ?>" style="padding:18px;">
            <div style="font-size:26px;font-weight:800;color:#b7791f;"><?= number_format($stats['questions']) ?></div>
            <div style="color:var(--muted);font-size:13px;">Questions</div>
            <div style="font-size:12px;color:var(--muted);margin-top:4px;"><?= number_format($stats['unanswered']) ?> unanswered</div>
        </a>
        <a class="card card-link" href="<?= e(url('admin/reports.php')) ?>" style="padding:18px;">
            <div style="font-size:26px;font-weight:800;color:#9b2c2c;"><?= number_format($stats['reports_open']) ?></div>
            <div style="color:var(--muted);font-size:13px;">Open reports</div>
            <div style="font-size:12px;color:var(--muted);margin-top:4px;"><?= number_format($stats['suspended']) ?> suspended accounts</div>
        </a>
        <a class="card card-link" href="<?= e(url('admin/comments.php')) ?>" style="padding:18px;">
            <div style="font-size:26px;font-weight:800;color:var(--charcoal);"><?= number_format($stats['comments'] + $stats['answers']) ?></div>
            <div style="color:var(--muted);font-size:13px;">Comments &amp; answers</div>
            <div style="font-size:12px;color:var(--muted);margin-top:4px;"><?= number_format($stats['answers']) ?> answers</div>
        </a>
    </div>

    <h2 style="font-size:18px;margin:0 0 10px;">Quick actions</h2>
    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:12px;margin-bottom:24px;">
        <?php
        $actions = [
            ['admin/posts.php', 'flag', 'Moderate posts', 'Search every post, including private ones'],
            ['admin/comments.php', 'comment', 'Moderate comments', 'Review and remove comments and answers'],
            ['admin/users.php', 'users', 'Manage users', 'Suspend, promote, view activity'],
            ['admin/tags.php', 'code', 'Manage tags', 'Rename or delete tags across the platform'],
            ['admin/categories.php', 'list', 'Manage categories', 'Add, rename or remove categories'],
            ['admin/media.php', 'image', 'Media storage', 'Disk usage per user, orphaned uploads'],
            ['admin/stats.php', 'home', 'Platform statistics', 'Growth, engagement and top contributors'],
        ];
        foreach ($actions as [$file, $iconName, $title, $desc]): ?>
            <a class="card card-link" href="<?= e(url($file)) ?>" style="padding:18px;">
                <h3 style="margin:0 0 6px;font-size:15px;"><?= icon($iconName) ?> <?= e($title) ?></h3>
                <p style="margin:0;color:var(--muted);font-size:13px;"><?= e($desc) ?></p>
            </a>
        <?php endforeach; ?>
    </div>

    <div class="card" style="padding:20px;margin-bottom:16px;">
        <div style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;margin-bottom:8px;">
            <h2 style="margin:0;font-size:18px;">Latest open reports</h2>
            <a class="more-link" href="<?= e(url('admin/reports.php')) ?>">View all</a>
        </div>
        <?php if (!$openReports): ?>
            <p class="muted" style="margin:0;">The moderation queue is clear.</p>
        <?php else: ?>
            <?php foreach ($openReports as $r): ?>
                <div style="padding:10px 0;border-bottom:1px solid var(--border-light);">
                    <div style="display:flex;justify-content:space-between;gap:10px;flex-wrap:wrap;">
                        <div style="flex:1;min-width:200px;">
                            <strong>#<?= (int)$r['id'] ?></strong> · <?= e(mb_substr($r['reason'], 0, 120)) ?><?= mb_strlen($r['reason']) > 120 ? '…' : '' ?>
                            <div style="color:var(--muted);font-size:13px;">
                                by <?= e($r['reporter_name']) ?> · <?= e(time_ago($r['created_at'])) ?> ·
                                <?php if ($r['post_id']): ?>post "<?= e($r['post_title'] ?: '#' . (int)$r['post_id']) ?>"
                                <?php elseif ($r['comment_id']): ?>comment "<?= e(mb_substr((string)$r['comment_text'], 0, 60)) ?>"
                                <?php elseif ($r['answer_id']): ?>answer "<?= e(mb_substr((string)$r['answer_body'], 0, 60)) ?>"
                                <?php endif; ?>
                            </div>
                        </div>
                        <a class="button button-small" href="<?= e(url('admin/reports.php?status=open')) ?>">Review</a>
                    </div>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>

    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(280px,1fr));gap:16px;">
        <div class="card" style="padding:20px;">
            <h2 style="margin:0 0 8px;font-size:18px;">Newest users</h2>
            <?php if (!$recentUsers): ?><p class="muted" style="margin:0;">No users yet.</p><?php endif; ?>
            <?php foreach ($recentUsers as $u): ?>
                <div style="padding:8px 0;border-bottom:1px solid var(--border-light);display:flex;justify-content:space-between;gap:10px;">
                    <a class="title-link" href="<?= e(url('admin/user.php?id=' . (int)$u['id'])) ?>"><strong><?= e($u['name']) ?></strong></a>
                    <small style="color:var(--muted);"><?= date('M j', strtotime($u['created_at'])) ?></small>
                </div>
            <?php endforeach; ?>
        </div>
        <div class="card" style="padding:20px;">
            <h2 style="margin:0 0 8px;font-size:18px;">Suspended accounts</h2>
            <?php if (!$flaggedUsers): ?><p class="muted" style="margin:0;">No suspended accounts.</p><?php endif; ?>
            <?php foreach ($flaggedUsers as $u): ?>
                <div style="padding:8px 0;border-bottom:1px solid var(--border-light);display:flex;justify-content:space-between;gap:10px;">
                    <a class="title-link" href="<?= e(url('admin/user.php?id=' . (int)$u['id'])) ?>"><strong><?= e($u['name']) ?></strong></a>
                    <form method="post" action="<?= e(url('admin/users.php')) ?>">
                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                        <input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>">
                        <button class="button button-small button-secondary" type="submit" name="action" value="activate">Activate</button>
                    </form>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
