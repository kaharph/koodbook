<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/functions.php';
$viewer = current_user();
$id = (int)($_GET['id'] ?? ($viewer['id'] ?? 0));
$stmt = $pdo->prepare('SELECT id,name,email,bio,headline,github_url,website_url,location,role,status,profile_picture,banner_picture,created_at FROM users WHERE id=?');
$stmt->execute([$id]);
$profile = $stmt->fetch();
if (!$profile) { http_response_code(404); exit('User not found.'); }
$isFollowing = false;
if ($viewer && (int)$viewer['id'] !== $id) {
    $f = $pdo->prepare('SELECT 1 FROM follows WHERE follower_id=? AND followed_id=?');
    $f->execute([$viewer['id'], $id]);
    $isFollowing = (bool)$f->fetchColumn();
}
// Only posts this viewer is allowed to see are counted and listed.
[$visibilitySql, $visibilityParams] = post_visibility_sql($viewer);
$counts = $pdo->prepare('SELECT (SELECT COUNT(*) FROM posts p WHERE p.user_id=? AND ' . $visibilitySql . ') posts_count, (SELECT COUNT(*) FROM follows WHERE followed_id=?) followers_count, (SELECT COUNT(*) FROM follows WHERE follower_id=?) following_count');
$counts->execute(array_merge([$id], $visibilityParams, [$id, $id]));
$stats = $counts->fetch();
$reputation = user_reputation($pdo, $id);
// Contributions and topics follow the same rule as the post list: only what
// this viewer may see is counted.
$contribStmt = $pdo->prepare('SELECT
    (SELECT COUNT(*) FROM answers a JOIN posts p ON p.id = a.question_post_id WHERE a.user_id = ? AND ' . $visibilitySql . ') AS answers_count,
    (SELECT COUNT(*) FROM answers a JOIN posts p ON p.id = a.question_post_id WHERE a.user_id = ? AND p.accepted_answer_id = a.id AND ' . $visibilitySql . ') AS accepted_count,
    (SELECT COUNT(*) FROM comments cm JOIN posts p ON p.id = cm.post_id WHERE cm.user_id = ? AND ' . $visibilitySql . ') AS comments_count');
$contribStmt->execute(array_merge(
    [$id], $visibilityParams,
    [$id], $visibilityParams,
    [$id], $visibilityParams
));
$contrib = $contribStmt->fetch() ?: ['answers_count' => 0, 'accepted_count' => 0, 'comments_count' => 0];
$topTagsStmt = $pdo->prepare('SELECT t.name, t.slug, COUNT(*) AS uses FROM post_tags pt JOIN tags t ON t.id = pt.tag_id JOIN posts p ON p.id = pt.post_id WHERE p.user_id = ? AND ' . $visibilitySql . ' GROUP BY t.id, t.name, t.slug ORDER BY uses DESC, t.name ASC LIMIT 3');
$topTagsStmt->execute(array_merge([$id], $visibilityParams));
$topTags = $topTagsStmt->fetchAll();
$tabs = ['all' => 'All', 'discussion' => 'Discussions', 'question' => 'Questions', 'snippet' => 'Snippets', 'project' => 'Projects', 'poll' => 'Polls', 'media' => 'Media'];
// A repeated query param (?tab[]=…) arrives as an array; treat it as the default.
$tab = is_string($_GET['tab'] ?? null) ? $_GET['tab'] : 'all';
if (!isset($tabs[$tab])) $tab = 'all';

// One WHERE clause shared by the count and the page query.
$where = 'p.user_id=? AND ' . $visibilitySql;
$params = array_merge([$id], $visibilityParams);
if ($tab === 'media') {
    $where .= " AND p.image IS NOT NULL AND p.image <> ''";
} elseif ($tab !== 'all') {
    // Tab keys match posts.post_type for the type tabs.
    $where .= ' AND p.post_type=?';
    $params[] = $tab;
}

$limit = 20;
$countStmt = $pdo->prepare('SELECT COUNT(*) FROM posts p WHERE ' . $where);
$countStmt->execute($params);
$totalPages = max(1, (int)ceil((int)$countStmt->fetchColumn() / $limit));
// Clamp after counting so every filter gets its own last page.
$page = min(max(1, (int)($_GET['page'] ?? 1)), $totalPages);
$offset = ($page - 1) * $limit;

$postsSql = 'SELECT p.*, c.category_name, (SELECT COUNT(*) FROM likes l WHERE l.post_id=p.id) like_count, (SELECT COUNT(*) FROM comments cm WHERE cm.post_id=p.id) comment_count FROM posts p LEFT JOIN categories c ON c.id=p.category_id WHERE ' . $where . ' ORDER BY p.created_at DESC LIMIT ' . $limit . ' OFFSET ' . $offset;
$ps = $pdo->prepare($postsSql);
$ps->execute($params);
$posts = $ps->fetchAll();
$posts = attach_images($pdo, attach_tags($pdo, $posts));

// Skills
$skillStmt = $pdo->prepare('SELECT skill_name FROM user_skills WHERE user_id=? ORDER BY skill_name');
$skillStmt->execute([$id]);
$skills = $skillStmt->fetchAll(PDO::FETCH_COLUMN);

$pageTitle = $profile['name'];
require __DIR__ . '/includes/header.php';
?>
<div class="narrow">
    <?php feed_back_link(); ?>
    <?php if ($viewer && (int)$viewer['id'] === $id && (empty($profile['banner_picture']) || empty($profile['bio']) || empty($profile['headline']))): ?>
        <div class="card profile-setup-prompt">
            <div>
                <strong>Finish setting up your profile</strong>
                <p>Add a header, a photo and a short bio so people know who they are following.</p>
            </div>
            <a class="button button-small" href="<?= e(url('profile_setup.php')) ?>">Set up profile</a>
        </div>
    <?php endif; ?>
    <section class="card profile-card<?= !empty($profile['banner_picture']) && upload_is_present($profile['banner_picture']) ? ' has-banner' : '' ?>">
        <?php // A deleted upload must not leave an empty banner strip behind. ?>
        <?php if (!empty($profile['banner_picture']) && upload_is_present($profile['banner_picture'])): ?>
            <div class="profile-banner"><?= responsive_image_tag($profile['banner_picture'], '', '(max-width: 900px) 100vw, 900px', true) ?></div>
        <?php endif; ?>
        <div class="profile-avatar"><?= avatar_html($profile['profile_picture'], $profile['name'], 'avatar avatar-xl') ?></div>
        <h1><?= user_name($profile['name'], $profile['role'] ?? null) ?></h1>
        <?php if (!empty($profile['headline'])): ?><div class="profile-headline"><?= e($profile['headline']) ?></div><?php endif; ?>
        <p><?= e($profile['bio'] ?: 'No bio yet.') ?></p>
        <?php if (!empty($skills)): ?>
            <div class="skill-pills">
                <?php foreach ($skills as $skill): ?><span class="skill-pill"><?= e($skill) ?></span><?php endforeach; ?>
            </div>
        <?php endif; ?>
        <?php if (!empty($profile['github_url']) || !empty($profile['website_url']) || !empty($profile['location'])): ?>
            <div class="profile-meta">
                <?php if (!empty($profile['github_url'])): ?><a href="<?= e($profile['github_url']) ?>" target="_blank" rel="noopener noreferrer">GitHub ↗</a><?php endif; ?>
                <?php if (!empty($profile['website_url'])): ?><a href="<?= e($profile['website_url']) ?>" target="_blank" rel="noopener noreferrer">Website ↗</a><?php endif; ?>
                <?php if (!empty($profile['location'])): ?><span>📍 <?= e($profile['location']) ?></span><?php endif; ?>
            </div>
        <?php endif; ?>
        <div class="profile-stats">
            <span class="profile-stat"><strong><?= (int)$stats['posts_count'] ?></strong> posts</span>
            <a class="profile-stat" href="<?= e(url('followers.php?id=' . $id)) ?>"><strong><?= (int)$stats['followers_count'] ?></strong> followers</a>
            <a class="profile-stat" href="<?= e(url('followers.php?id=' . $id . '&view=following')) ?>"><strong><?= (int)$stats['following_count'] ?></strong> following</a>
            <span class="profile-stat" title="<?= (int)$reputation['post_likes'] ?> post likes · <?= (int)$reputation['answer_votes'] ?> answer votes"><strong><?= (int)$reputation['score'] ?></strong> reputation</span>
        </div>
        <?php
        // Only counts above zero: a new account shows nothing extra.
        $contribItems = [];
        foreach (['answers_count' => 'answers', 'accepted_count' => 'accepted', 'comments_count' => 'comments'] as $key => $label) {
            if ((int)$contrib[$key] > 0) $contribItems[] = '<span><strong>' . (int)$contrib[$key] . '</strong> ' . $label . '</span>';
        }
        ?>
        <?php if ($contribItems): ?>
            <div class="profile-contrib"><?= implode('', $contribItems) ?></div>
        <?php endif; ?>
        <div class="profile-joined">Joined <?= date('M Y', strtotime($profile['created_at'])) ?> · <?= e(reputation_tier((int)$reputation['score'])) ?></div>
        <?php if ($topTags): ?>
            <div class="profile-topics">
                <span class="profile-topics-label">Writes about</span>
                <?php foreach ($topTags as $tag): ?><a class="tag-chip" href="<?= e(url('index.php?tag=' . urlencode($tag['slug']))) ?>">#<?= e($tag['name']) ?></a><?php endforeach; ?>
            </div>
        <?php endif; ?>
        <?php if ($viewer && (int)$viewer['id'] !== $id): ?>
        <div class="profile-actions">
            <form action="<?= e(url('follow.php')) ?>" method="post"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="user_id" value="<?= $id ?>"><button class="button" type="submit"><?= $isFollowing ? 'Unfollow' : 'Follow' ?></button></form>
            <a class="button button-secondary" href="<?= e(url('messages.php?with=' . $id)) ?>"><?= icon('send') ?> Message</a>
        </div>
        <?php elseif ($viewer && (int)$viewer['id'] === $id): ?><a class="button" href="<?= e(url('edit_profile.php')) ?>">Edit profile</a><?php endif; ?>
    </section>
    <h2 class="feed-heading" id="posts">Posts by <?= e($profile['name']) ?></h2>
    <nav class="type-tabs" aria-label="Filter posts by type">
        <?php foreach ($tabs as $key => $label): ?>
            <a class="type-tab <?= $tab === $key ? 'active' : '' ?>" href="<?= e(url('profile.php?id=' . $id . ($key === 'all' ? '' : '&tab=' . $key)) . '#posts') ?>"<?= $tab === $key ? ' aria-current="page"' : '' ?>><?= e($label) ?></a>
        <?php endforeach; ?>
    </nav>
    <?php foreach ($posts as $post): ?>
    <article class="card post">
        <div class="post-head"><span class="type-pill type-<?= e($post['post_type'] ?? 'discussion') ?>"><?= e(ucfirst($post['post_type'] ?? 'discussion')) ?></span><?php visibility_pill($post); ?><?php if (!empty($post['is_pinned'])): ?><?php pinned_badge('', 'Pinned', 'Pinned for everyone by an admin'); ?><?php elseif ($viewer && viewer_pinned_post_id($viewer) === (int)$post['id']): ?><?php pinned_badge('pin-badge-personal', 'Pinned by you', 'You pinned this to the top of your feed'); ?><?php endif; ?><div class="post-head-right"><small><?= e(time_ago($post['created_at'])) ?></small><?php if ($viewer): ?><?php post_options_menu($post, $viewer, 'profile.php?id=' . $id); ?><?php endif; ?></div></div>
        <?php if ($post['title']): ?><h3><a class="title-link" href="<?= e(url('post.php?id=' . $post['id'])) ?>"><?= e($post['title']) ?></a></h3><?php endif; ?>
        <div class="post-content"><?= render_markdown_excerpt($post['content'], 500) ?></div>
        <?php render_post_gallery($post); ?>
        <?php if (!empty($post['tags'])): ?><div class="tag-row"><?php foreach ($post['tags'] as $tag): ?><a class="tag-chip" href="<?= e(url('index.php?tag=' . urlencode($tag['slug']))) ?>">#<?= e($tag['name']) ?></a><?php endforeach; ?></div><?php endif; ?>
        <div class="post-stats"><?= (int)$post['like_count'] ?> likes · <?= (int)$post['comment_count'] ?> comments</div>
        <a class="more-link" href="<?= e(url('post.php?id=' . $post['id'])) ?>">Open post and comments</a>
    </article>
    <?php endforeach; ?>
    <?php if (!$posts): ?>
        <div class="card empty-state"><?= $tab === 'media' ? 'No media posts yet.' : ($tab === 'all' ? 'No posts yet.' : 'Nothing here yet.') ?></div>
    <?php endif; ?>
    <?php render_pagination('profile.php', $page, $totalPages, ['id' => $id, 'tab' => $tab === 'all' ? null : $tab], 'posts'); ?>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>