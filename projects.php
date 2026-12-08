<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/functions.php';

$user = current_user();
$pageTitle = 'Projects Showcase';
$tagSlug = trim((string)($_GET['tag'] ?? ''));
$q = trim((string)($_GET['q'] ?? ''));
$page = max(1, (int)($_GET['page'] ?? 1));
$limit = 12;
$offset = ($page - 1) * $limit;

$where = ['p.post_type = ?'];
$params = ['project'];

if ($tagSlug !== '') { $where[] = 'EXISTS (SELECT 1 FROM post_tags pt JOIN tags t ON t.id = pt.tag_id WHERE pt.post_id = p.id AND t.slug = ?)'; $params[] = $tagSlug; }
if ($q !== '') { $where[] = '(p.title LIKE ? OR p.content LIKE ? OR u.name LIKE ?)'; $like = '%' . $q . '%'; array_push($params, $like, $like, $like); }
[$visibilitySql, $visibilityParams] = post_visibility_sql($user);
$where[] = $visibilitySql;
array_push($params, ...$visibilityParams);

$whereSql = 'WHERE ' . implode(' AND ', $where);

$countStmt = $pdo->prepare("SELECT COUNT(*) FROM posts p JOIN users u ON u.id = p.user_id $whereSql");
$countStmt->execute($params);
$total = (int)$countStmt->fetchColumn();
$totalPages = max(1, (int)ceil($total / $limit));

$sql = "
SELECT p.id, p.user_id, p.post_type, p.poll_ends_at, p.title, p.content, p.repository_url, p.demo_url, p.image, p.visibility, p.is_pinned, p.created_at,
       u.name AS author_name, u.profile_picture AS author_picture, u.headline AS author_headline, u.role AS author_role,
       (SELECT COUNT(*) FROM likes l WHERE l.post_id = p.id) AS like_count,
       (SELECT COUNT(*) FROM comments cm WHERE cm.post_id = p.id) AS comment_count
FROM posts p
JOIN users u ON u.id = p.user_id
$whereSql
ORDER BY p.created_at DESC
LIMIT $limit OFFSET $offset";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$projects = attach_images($pdo, attach_tags($pdo, $stmt->fetchAll()));

if ($user) {
    $ids = array_column($projects, 'id');
    if ($ids) {
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $lb = $pdo->prepare("SELECT post_id FROM likes WHERE user_id = ? AND post_id IN ($marks)");
        $lb->execute(array_merge([$user['id']], $ids));
        $likedIds = array_column($lb->fetchAll(), 'post_id');
        $bb = $pdo->prepare("SELECT post_id FROM post_bookmarks WHERE user_id = ? AND post_id IN ($marks)");
        $bb->execute(array_merge([$user['id']], $ids));
        $bookmarkedIds = array_column($bb->fetchAll(), 'post_id');
        foreach ($projects as &$p) {
            $p['liked_by_me'] = in_array($p['id'], $likedIds);
            $p['bookmarked_by_me'] = in_array($p['id'], $bookmarkedIds);
        }
        unset($p);
    }
}

$popularTags = $pdo->query('SELECT t.name, t.slug, COUNT(pt.post_id) AS cnt FROM tags t JOIN post_tags pt ON pt.tag_id = t.id JOIN posts p ON p.id = pt.post_id WHERE p.post_type = "project" GROUP BY t.id ORDER BY cnt DESC LIMIT 15')->fetchAll();

require __DIR__ . '/includes/header.php';
?>
<div class="layout">
    <aside class="left-sidebar card" aria-label="Sidebar navigation">
        <div class="sidebar-title">Discover</div>
        <a class="side-link" href="<?= e(url('index.php')) ?>"><?= icon('home') ?> <span>Feed</span></a>
        <div class="sidebar-title space-top">Projects</div>
        <a class="side-link <?= $tagSlug === '' && $q === '' ? 'active' : '' ?>" href="<?= e(url('projects.php')) ?>"><?= icon('project') ?> <span>All projects</span></a>
        <?php if ($user): ?><a class="side-link" href="<?= e(url('create_project.php')) ?>" style="margin-top:8px;"><?= icon('project') ?> <span>Showcase project</span></a><?php endif; ?>
    </aside>

    <section class="feed">
        <?php if ($user): ?>
        <div class="card" style="padding:16px;display:flex;gap:12px;align-items:center;">
            <a class="button" href="<?= e(url('create_project.php')) ?>" style="white-space:nowrap;"><?= icon('project') ?> Showcase Project</a>
        </div>
        <?php else: ?>
        <div class="card welcome"><h2>Projects Showcase</h2><p>Share your open-source projects, portfolio pieces, and experiments.</p><a class="button" href="<?= e(url('register.php')) ?>">Join to showcase</a></div>
        <?php endif; ?>

        <div class="feed-heading" id="posts"><h2>Projects</h2><span><?= $total ?> projects</span></div>

        <?php if (!$projects): ?>
            <div class="card empty-state">No projects match your filters.</div>
        <?php endif; ?>

        <?php foreach ($projects as $project): ?>
            <?php render_post_card($project, $user, ['return_to' => 'projects.php?' . http_build_query($_GET)]); ?>
        <?php endforeach; ?>

        <?php render_pagination('projects.php', $page, $totalPages, ['tag' => $tagSlug, 'q' => $q]); ?>
    </section>

    <aside class="right-sidebar">
        <div class="card side-card">
            <h3>Popular Tech Stacks</h3>
            <div class="tag-cloud">
                <?php foreach ($popularTags as $tag): ?><a class="tag-chip" href="<?= e(url('projects.php?tag=' . urlencode($tag['slug']))) ?>#posts">#<?= e($tag['name']) ?></a><?php endforeach; ?>
            </div>
        </div>
        <div class="card side-card"><h3>Tips for a great project</h3><p>Include a clear description, tech stack, repo link, and live demo. Screenshots help too.</p></div>
    </aside>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>