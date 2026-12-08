<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/functions.php';

$user = current_user();
$pageTitle = 'Developers';
$q = trim((string)($_GET['q'] ?? ''));
$skillFilter = trim((string)($_GET['skill'] ?? ''));
$page = max(1, (int)($_GET['page'] ?? 1));
$limit = 20;
$offset = ($page - 1) * $limit;

$where = ['1=1'];
$params = [];

if ($q !== '') {
    $where[] = '(u.name LIKE ? OR u.headline LIKE ? OR u.bio LIKE ?)';
    $like = '%' . $q . '%';
    array_push($params, $like, $like, $like);
}
if ($skillFilter !== '') {
    $where[] = 'EXISTS (SELECT 1 FROM user_skills us WHERE us.user_id = u.id AND us.skill_name = ?)';
    $params[] = $skillFilter;
}

// Exclude suspended users.
$where[] = 'u.status = "active"';
// Hide obvious test/placeholder accounts from the public listing.
$where[] = "u.name NOT LIKE '%test%' AND u.name NOT LIKE '%probe%' AND u.name NOT LIKE '%csp%'"

$whereSql = 'WHERE ' . implode(' AND ', $where);

$countStmt = $pdo->prepare("SELECT COUNT(*) FROM users u $whereSql");
$countStmt->execute($params);
$total = (int)$countStmt->fetchColumn();
$totalPages = max(1, (int)ceil($total / $limit));

$orderSql = 'ORDER BY u.created_at DESC';

$sql = "
SELECT u.id, u.name, u.role, u.headline, u.bio, u.profile_picture, u.github_url, u.website_url, u.location, u.created_at,
       (SELECT COUNT(*) FROM posts p WHERE p.user_id = u.id) AS posts_count,
       (SELECT COUNT(*) FROM follows f WHERE f.followed_id = u.id) AS followers_count,
       (SELECT COUNT(*) FROM follows f WHERE f.follower_id = u.id) AS following_count
FROM users u
$whereSql
$orderSql
LIMIT $limit OFFSET $offset";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$devs = $stmt->fetchAll();

// Skills for each user
$skillStmt = $pdo->query('SELECT DISTINCT skill_name FROM user_skills ORDER BY skill_name');
$allSkills = $skillStmt->fetchAll(PDO::FETCH_COLUMN);

// Following status for current user
if ($user) {
    $ids = array_column($devs, 'id');
    if ($ids) {
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $fStmt = $pdo->prepare("SELECT followed_id FROM follows WHERE follower_id = ? AND followed_id IN ($marks)");
        $fStmt->execute(array_merge([$user['id']], $ids));
        $followingIds = array_column($fStmt->fetchAll(), 'followed_id');
        foreach ($devs as &$d) $d['is_following'] = in_array($d['id'], $followingIds);
        unset($d);
    }
}

// User skills for display
foreach ($devs as &$d) {
    $sk = $pdo->prepare('SELECT skill_name FROM user_skills WHERE user_id = ? ORDER BY skill_name LIMIT 6');
    $sk->execute([$d['id']]);
    $d['skills'] = $sk->fetchAll(PDO::FETCH_COLUMN);
}
unset($d);

require __DIR__ . '/includes/header.php';
?>
<div class="layout">
    <aside class="left-sidebar card" aria-label="Sidebar navigation">
        <div class="sidebar-title">Discover</div>
        <a class="side-link" href="<?= e(url('index.php')) ?>"><?= icon('home') ?> <span>Feed</span></a>
        <a class="side-link" href="<?= e(url('questions.php')) ?>"><?= icon('question') ?> <span>Questions</span></a>
        <a class="side-link" href="<?= e(url('snippets.php')) ?>"><?= icon('code') ?> <span>Snippets</span></a>
        <a class="side-link" href="<?= e(url('projects.php')) ?>"><?= icon('project') ?> <span>Projects</span></a>
        <a class="side-link active" href="<?= e(url('developers.php')) ?>"><?= icon('users') ?> <span>Developers</span></a>

        <div class="sidebar-title space-top">Filter by Skill</div>
        <a class="side-link <?= $skillFilter === '' ? 'selected' : '' ?>" href="<?= e(url('developers.php')) ?>#posts"><span>All skills</span></a>
        <?php foreach (array_slice($allSkills, 0, 20) as $skill): ?>
            <a class="side-link <?= $skillFilter === $skill ? 'selected' : '' ?>" href="<?= e(url('developers.php?skill=' . urlencode($skill))) ?>#posts"><span title="<?= e($skill) ?>"><?= e($skill) ?></span></a>
        <?php endforeach; ?>
    </aside>

    <section class="feed">
        <div class="feed-heading" id="posts"><h2>Developers</h2><span><?= $total ?> developers</span></div>

        <form class="search-inline" action="<?= e(url('developers.php')) ?>" method="get">
            <input class="search-field" type="search" name="q" placeholder="Search by name or headline…" value="<?= e($q) ?>" aria-label="Search developers">
            <button class="button" type="submit">Search</button>
        </form>

        <?php if (!$devs): ?>
            <div class="card empty-state">No developers match your search.</div>
        <?php endif; ?>

        <?php foreach ($devs as $dev): ?>
        <div class="card" style="padding:16px;display:flex;gap:16px;align-items:flex-start;">
            <a class="card-link" href="<?= e(url('profile.php?id=' . $dev['id'])) ?>">
                <?= avatar_html($dev['profile_picture'], $dev['name'], 'avatar') ?>
                <div style="flex:1;min-width:0;">
                    <div class="name-row">
                        <strong class="developer-name"><?= user_name($dev['name'], $dev['role'] ?? null) ?></strong>
                        <?php if ($user && (int)$user['id'] !== (int)$dev['id']): ?>
                            <form action="<?= e(url('follow.php')) ?>" method="post" style="margin:0;">
                                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                <input type="hidden" name="user_id" value="<?= (int)$dev['id'] ?>">
                                <button class="button button-small button-secondary" type="submit" style="padding:4px 10px;font-size:12px;"><?= $dev['is_following'] ? 'Following' : 'Follow' ?></button>
                            </form>
                        <?php endif; ?>
                    </div>
                    <?php if (!empty($dev['headline'])): ?><div class="profile-headline"><?= e($dev['headline']) ?></div><?php endif; ?>
                    <?php if (!empty($dev['bio'])): ?><p style="color:var(--muted);font-size:13px;margin:4px 0;max-height:40px;overflow:hidden;"><?= e($dev['bio']) ?></p><?php endif; ?>
                    <?php if (!empty($dev['skills'])): ?>
                        <div class="skill-pills" style="justify-content:flex-start;">
                            <?php foreach ($dev['skills'] as $skill): ?><span class="skill-pill"><?= e($skill) ?></span><?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                    <div style="display:flex;gap:16px;margin-top:8px;color:var(--muted);font-size:12px;">
                        <span><?= (int)$dev['posts_count'] ?> posts</span>
                        <span><?= (int)$dev['followers_count'] ?> followers</span>
                    </div>
                </div>
            </a>
        </div>
        <?php endforeach; ?>

        <?php render_pagination('developers.php', $page, $totalPages, ['q' => $q, 'skill' => $skillFilter], 'posts'); ?>
    </section>

    <aside class="right-sidebar">
        <div class="card side-card"><h3>Find Developers</h3><p>Search by name, headline, or filter by skills. Follow developers to see their posts in your feed.</p></div>
        <div class="card side-card"><h3>Top Skills</h3><div class="tag-cloud"><?php foreach (array_slice($allSkills, 0, 15) as $skill): ?><a class="tag-chip" href="<?= e(url('developers.php?skill=' . urlencode($skill))) ?>#posts"><?= e($skill) ?></a><?php endforeach; ?></div></div>
    </aside>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>