<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/functions.php';
$user = require_login();
$pageTitle = 'Bookmarks';
$page = max(1, (int)($_GET['page'] ?? 1));
$limit = 15;
$offset = ($page - 1) * $limit;

// Filter tabs: one saved list per post type, or everything.
$typeLabels = ['discussion' => 'Discussions', 'question' => 'Questions', 'snippet' => 'Snippets', 'project' => 'Projects'];
$type = (string)($_GET['type'] ?? '');
if (!isset($typeLabels[$type])) $type = '';
$typeSql = $type !== '' ? ' AND p.post_type = ?' : '';
$typeParams = $type !== '' ? [$type] : [];

[$visibilitySql, $visibilityParams] = post_visibility_sql($user);
$countStmt = $pdo->prepare("SELECT COUNT(*) FROM post_bookmarks pb JOIN posts p ON p.id = pb.post_id WHERE pb.user_id = ? AND $visibilitySql$typeSql");
$countStmt->execute(array_merge([$user['id']], $visibilityParams, $typeParams));
$total = (int)$countStmt->fetchColumn();
$totalPages = max(1, (int)ceil($total / $limit));
$stmt = $pdo->prepare("
SELECT p.id, p.user_id, p.post_type, p.poll_ends_at, p.title, p.content, p.programming_language, p.code_content, p.repository_url, p.demo_url, p.accepted_answer_id, p.image, p.visibility, p.is_pinned, p.created_at,
       u.name AS author_name, u.profile_picture AS author_picture, u.headline AS author_headline, u.role AS author_role,
       c.category_name,
       (SELECT COUNT(*) FROM likes l WHERE l.post_id = p.id) AS like_count,
       (SELECT COUNT(*) FROM comments cm WHERE cm.post_id = p.id) AS comment_count,
       (SELECT COUNT(*) FROM answers a WHERE a.question_post_id = p.id) AS answer_count,
       EXISTS(SELECT 1 FROM likes ml WHERE ml.post_id = p.id AND ml.user_id = {$user['id']}) AS liked_by_me,
       EXISTS(SELECT 1 FROM post_bookmarks mb WHERE mb.post_id = p.id AND mb.user_id = {$user['id']}) AS bookmarked_by_me,
       pb.created_at AS bookmarked_at
FROM post_bookmarks pb
JOIN posts p ON p.id = pb.post_id
JOIN users u ON u.id = p.user_id
LEFT JOIN categories c ON c.id = p.category_id
WHERE pb.user_id = ? AND $visibilitySql$typeSql
ORDER BY pb.created_at DESC
LIMIT $limit OFFSET $offset");
$stmt->execute(array_merge([$user['id']], $visibilityParams, $typeParams));
$bookmarks = attach_images($pdo, attach_tags($pdo, $stmt->fetchAll()));

require __DIR__ . '/includes/header.php';
?>
<div class="narrow">
    <?php feed_back_link(); ?>
    <div class="feed-heading" id="posts"><h2>Your Bookmarks</h2><span><?= $total ?> saved</span></div>

    <nav class="type-tabs" aria-label="Filter bookmarks">
        <a class="type-tab <?= $type === '' ? 'active' : '' ?>" href="<?= e(url('bookmarks.php')) ?>#posts"<?= $type === '' ? ' aria-current="page"' : '' ?>>All</a>
        <?php foreach ($typeLabels as $key => $label): ?>
            <a class="type-tab <?= $type === $key ? 'active' : '' ?>" href="<?= e(url('bookmarks.php?type=' . urlencode($key))) ?>#posts"<?= $type === $key ? ' aria-current="page"' : '' ?>><?= e($label) ?></a>
        <?php endforeach; ?>
    </nav>

    <?php if (!$bookmarks): ?>
        <div class="card empty-state">
            <?php if ($type !== ''): ?>
                <p>No saved <?= e(strtolower($typeLabels[$type])) ?> yet.</p>
                <p style="margin-top:12px;"><a class="more-link" href="<?= e(url('bookmarks.php')) ?>#posts">Show all bookmarks</a></p>
            <?php else: ?>
                <p>No bookmarks yet.</p>
                <p style="margin-top:12px;">Save posts, questions, snippets, and projects to find them here.</p>
                <a class="button" href="<?= e(url('index.php')) ?>" style="margin-top:16px;">Browse Feed</a>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <?php foreach ($bookmarks as $post): ?>
        <?php render_post_card($post, $user, ['return_to' => 'bookmarks.php?' . http_build_query($_GET)]); ?>
    <?php endforeach; ?>

    <?php render_pagination('bookmarks.php', $page, $totalPages, $type !== '' ? ['type' => $type] : [], 'posts'); ?>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>