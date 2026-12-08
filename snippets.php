<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/functions.php';

$user = current_user();
$pageTitle = 'Code Snippets';
$language = trim((string)($_GET['language'] ?? ''));
$tagSlug = trim((string)($_GET['tag'] ?? ''));
$q = trim((string)($_GET['q'] ?? ''));
$page = max(1, (int)($_GET['page'] ?? 1));
$limit = 12;
$offset = ($page - 1) * $limit;

$where = ['p.post_type = ?'];
$params = ['snippet'];

if ($language !== '') { $where[] = 'p.programming_language = ?'; $params[] = $language; }
if ($tagSlug !== '') { $where[] = 'EXISTS (SELECT 1 FROM post_tags pt JOIN tags t ON t.id = pt.tag_id WHERE pt.post_id = p.id AND t.slug = ?)'; $params[] = $tagSlug; }
if ($q !== '') { $where[] = '(p.title LIKE ? OR p.content LIKE ? OR p.code_content LIKE ? OR u.name LIKE ?)'; $like = '%' . $q . '%'; array_push($params, $like, $like, $like, $like); }
[$visibilitySql, $visibilityParams] = post_visibility_sql($user);
$where[] = $visibilitySql;
array_push($params, ...$visibilityParams);

$whereSql = 'WHERE ' . implode(' AND ', $where);

$countStmt = $pdo->prepare("SELECT COUNT(*) FROM posts p JOIN users u ON u.id = p.user_id $whereSql");
$countStmt->execute($params);
$total = (int)$countStmt->fetchColumn();
$totalPages = max(1, (int)ceil($total / $limit));

$sql = "
SELECT p.id, p.user_id, p.post_type, p.poll_ends_at, p.title, p.content, p.programming_language, p.code_content, p.image, p.visibility, p.is_pinned, p.created_at,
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
$snippets = attach_images($pdo, attach_tags($pdo, $stmt->fetchAll()));

// Like/bookmark status for current user
if ($user) {
    $ids = array_column($snippets, 'id');
    if ($ids) {
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $lb = $pdo->prepare("SELECT post_id FROM likes WHERE user_id = ? AND post_id IN ($marks)");
        $lb->execute(array_merge([$user['id']], $ids));
        $likedIds = array_column($lb->fetchAll(), 'post_id');
        $bb = $pdo->prepare("SELECT post_id FROM post_bookmarks WHERE user_id = ? AND post_id IN ($marks)");
        $bb->execute(array_merge([$user['id']], $ids));
        $bookmarkedIds = array_column($bb->fetchAll(), 'post_id');
        foreach ($snippets as &$s) {
            $s['liked_by_me'] = in_array($s['id'], $likedIds);
            $s['bookmarked_by_me'] = in_array($s['id'], $bookmarkedIds);
        }
        unset($s);
    }
}

$languages = $pdo->query("SELECT DISTINCT programming_language FROM posts WHERE post_type='snippet' AND programming_language IS NOT NULL AND programming_language <> '' ORDER BY programming_language")->fetchAll(PDO::FETCH_COLUMN);
$popularTags = $pdo->query('SELECT t.name, t.slug, COUNT(pt.post_id) AS cnt FROM tags t JOIN post_tags pt ON pt.tag_id = t.id JOIN posts p ON p.id = pt.post_id WHERE p.post_type = "snippet" GROUP BY t.id ORDER BY cnt DESC LIMIT 15')->fetchAll();

require __DIR__ . '/includes/header.php';
?>
<div class="layout">
    <aside class="left-sidebar card" aria-label="Sidebar navigation">
        <div class="sidebar-title">Discover</div>
        <a class="side-link" href="<?= e(url('index.php')) ?>"><?= icon('home') ?> <span>Feed</span></a>
        <div class="sidebar-title space-top">Code Snippets</div>
        <a class="side-link <?= $language === '' && $tagSlug === '' && $q === '' ? 'active' : '' ?>" href="<?= e(url('snippets.php')) ?>"><?= icon('code') ?> <span>All snippets</span></a>
        <?php if ($user): ?><a class="side-link" href="<?= e(url('create_snippet.php')) ?>" style="margin-top:8px;"><?= icon('code') ?> <span>Create snippet</span></a><?php endif; ?>

        <div class="sidebar-title space-top">Languages</div>
        <a class="side-link <?= $language === '' ? 'selected' : '' ?>" href="<?= e(url('snippets.php?' . http_build_query(array_merge($_GET, ['language' => null, 'page' => 1])))) ?>"><span>All languages</span></a>
        <?php foreach ($languages as $lang): ?>
            <a class="side-link <?= $language === $lang ? 'selected' : '' ?>" href="<?= e(url('snippets.php?' . http_build_query(array_merge($_GET, ['language' => $lang, 'page' => 1])))) ?>"><span title="<?= e($lang) ?>"><?= e($lang) ?></span></a>
        <?php endforeach; ?>
    </aside>

    <section class="feed">
        <?php if ($user): ?>
        <div class="card" style="padding:16px;display:flex;gap:12px;align-items:center;">
            <a class="button" href="<?= e(url('create_snippet.php')) ?>" style="white-space:nowrap;"><?= icon('code') ?> Create Snippet</a>
        </div>
        <?php else: ?>
        <div class="card welcome"><h2>Code Snippets</h2><p>Browse and share reusable code snippets.</p><a class="button" href="<?= e(url('register.php')) ?>">Join to create</a></div>
        <?php endif; ?>

        <div class="feed-heading" id="posts"><h2>Snippets</h2><span><?= $total ?> snippets</span></div>

        <?php if (!$snippets): ?>
            <div class="card empty-state">No snippets match your filters.</div>
        <?php endif; ?>

        <?php foreach ($snippets as $snippet): ?>
            <?php render_post_card($snippet, $user, ['return_to' => 'snippets.php?' . http_build_query($_GET)]); ?>
        <?php endforeach; ?>

        <?php render_pagination('snippets.php', $page, $totalPages, ['language' => $language, 'tag' => $tagSlug, 'q' => $q]); ?>
    </section>

    <aside class="right-sidebar">
        <div class="card side-card">
            <h3>Trending Tags</h3>
            <div class="tag-cloud">
                <?php foreach ($popularTags as $tag): ?><a class="tag-chip" href="<?= e(url('snippets.php?tag=' . urlencode($tag['slug']))) ?>#posts">#<?= e($tag['name']) ?></a><?php endforeach; ?>
            </div>
        </div>
        <div class="card side-card"><h3>Popular Languages</h3><p>PHP, JavaScript, Python, TypeScript, SQL, Go, Rust, C++, Java, C#, HTML, CSS, Bash, Ruby, Swift, Kotlin</p></div>
    </aside>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>