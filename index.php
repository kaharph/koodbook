<?php
    require_once __DIR__ . '/config.php';
    require_once __DIR__ . '/includes/functions.php';

    $user       = current_user();
    $pageTitle  = 'News Feed';
    $pageDescription = 'The Koodbook community feed: developer discussions, questions, code snippets, and project showcases.';
    $q          = trim((string) ($_GET['q'] ?? ''));
    $postType   = trim((string) ($_GET['type'] ?? ''));
    $tagSlug    = trim((string) ($_GET['tag'] ?? ''));
    $categoryId = max(0, (int) ($_GET['category'] ?? 0));
    $page       = max(1, (int) ($_GET['page'] ?? 1));
    $limit      = 10;
    $offset     = ($page - 1) * $limit;

    $categories  = $pdo->query('SELECT id, category_name FROM categories ORDER BY category_name')->fetchAll();
    $popularTags = $pdo->query('SELECT t.name, t.slug, COUNT(pt.post_id) AS cnt FROM tags t JOIN post_tags pt ON pt.tag_id = t.id GROUP BY t.id ORDER BY cnt DESC LIMIT 12')->fetchAll();
    $followedTags = $user ? followed_tags($pdo, (int)$user['id'], 12) : [];
    // Data for the follow button when a single tag is being viewed.
    $activeTag = null;
    $followingActiveTag = false;
    if ($tagSlug !== '') {
        $activeTagStmt = $pdo->prepare('SELECT id, name, slug FROM tags WHERE slug = ?');
        $activeTagStmt->execute([$tagSlug]);
        $activeTag = $activeTagStmt->fetch() ?: null;
        $followingActiveTag = $activeTag && $user ? is_following_tag($pdo, (int)$user['id'], (int)$activeTag['id']) : false;
    }
    // Sidebar suggestions: active developers the viewer does not follow yet,
    // ranked by contribution rather than follower count alone.
    $suggestedDevelopers = $user ? suggested_developers($pdo, $user, 4) : [];
    $showOnboarding = false;
    if ($user) {
        $mineCount = $pdo->prepare('SELECT COUNT(*) FROM posts WHERE user_id = ?');
        $mineCount->execute([(int)$user['id']]);
        $followingCount = $pdo->prepare('SELECT COUNT(*) FROM follows WHERE follower_id = ?');
        $followingCount->execute([(int)$user['id']]);
        $showOnboarding = (int)$mineCount->fetchColumn() === 0 && (int)$followingCount->fetchColumn() === 0;
    }

    $where  = [];
    $params = [];

    if ($q !== '') {
    $where[] = '(p.title LIKE ? OR p.content LIKE ? OR u.name LIKE ?)';
    $like    = '%' . $q . '%';
    array_push($params, $like, $like, $like);
    }
    if ($postType !== '' && in_array($postType, ['discussion', 'question', 'snippet', 'project', 'poll'], true)) {
    $where[]  = 'p.post_type = ?';
    $params[] = $postType;
    }
    if ($categoryId > 0) {
    $where[]  = 'p.category_id = ?';
    $params[] = $categoryId;
    }
    if ($tagSlug !== '') {
    $where[]  = 'EXISTS (SELECT 1 FROM post_tags pt_filter JOIN tags t_filter ON t_filter.id = pt_filter.tag_id WHERE pt_filter.post_id = p.id AND t_filter.slug = ?)';
    $params[] = $tagSlug;
    }
    // Signed-in feeds show your own posts, posts from people you follow, and
    // posts carrying a tag you follow.
    if ($user) {
    [$scopeSql, $scopeParams] = feed_scope_sql($user);
    $where[] = $scopeSql;
    array_push($params, ...$scopeParams);
    }
    // Each post's visibility (public, followers-only, or private) always applies.
    [$visibilitySql, $visibilityParams] = post_visibility_sql($user);
    $where[] = $visibilitySql;
    array_push($params, ...$visibilityParams);

    $whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM posts p JOIN users u ON u.id = p.user_id $whereSql");
    $countStmt->execute($params);
    $total      = (int) $countStmt->fetchColumn();
    $totalPages = max(1, (int) ceil($total / $limit));

    // A personal pin lifts the viewer's own post to the top of their feed; an
    // administrator's pin comes first because it is pinned for everyone.
    $pinJoin = '';
    $pinParams = [];
    $pinOrder = 'p.is_pinned DESC, p.created_at DESC';
    if ($user && $q === '' && $postType === '' && $tagSlug === '' && $categoryId === 0) {
    $pinJoin = 'LEFT JOIN user_pinned_posts viewer_pin ON viewer_pin.post_id = p.id AND viewer_pin.user_id = ?';
    $pinParams[] = (int) $user['id'];
    $pinOrder = 'p.is_pinned DESC, (viewer_pin.post_id IS NOT NULL) DESC, p.created_at DESC';
    }

    $sql = "
SELECT p.id, p.user_id, p.category_id, p.post_type, p.poll_ends_at, p.title, p.content, p.programming_language, p.code_content, p.repository_url, p.demo_url, p.accepted_answer_id, p.image, p.visibility, p.is_pinned, p.created_at,
       u.name AS author_name, u.profile_picture AS author_picture, u.headline AS author_headline, u.role AS author_role,
       c.category_name,
       (SELECT COUNT(*) FROM likes l WHERE l.post_id = p.id) AS like_count,
       (SELECT COUNT(*) FROM comments cm WHERE cm.post_id = p.id) AS comment_count,
       (SELECT COUNT(*) FROM answers a WHERE a.question_post_id = p.id) AS answer_count,
       " . ($user ? "EXISTS(SELECT 1 FROM likes ml WHERE ml.post_id = p.id AND ml.user_id = " . (int) $user['id'] . ") AS liked_by_me, " : "0 AS liked_by_me, ") .
    ($user ? "EXISTS(SELECT 1 FROM post_bookmarks mb WHERE mb.post_id = p.id AND mb.user_id = " . (int) $user['id'] . ") AS bookmarked_by_me" : "0 AS bookmarked_by_me") . "
FROM posts p
JOIN users u ON u.id = p.user_id
LEFT JOIN categories c ON c.id = p.category_id
$pinJoin
$whereSql
ORDER BY $pinOrder
LIMIT $limit OFFSET $offset";

    $stmt = $pdo->prepare($sql);
    $stmt->execute(array_merge($pinParams, $params));
    $posts = attach_images($pdo, attach_tags($pdo, $stmt->fetchAll()));

    // A feed of only your own and followed posts is blank for newcomers; fill it
    // with ranked community posts, and top up a thin feed with the same ranking.
    $suggested = [];
    $feedFallback = false;
    if ($user && $page === 1 && $q === '' && $postType === '' && $tagSlug === '' && $categoryId === 0 && count($posts) < $limit) {
    $suggested = suggested_feed_posts($pdo, $user, $limit - count($posts), array_column($posts, 'id'));
    $feedFallback = !$posts && (bool)$suggested;
    }

    require __DIR__ . '/includes/header.php';
?>
<div class="layout">
    <aside class="left-sidebar card" aria-label="Sidebar navigation">
        <div class="sidebar-title">Discover</div>
        <a class="side-link <?php echo $postType === '' && $tagSlug === '' && $categoryId === 0 ? 'active' : '' ?>" href="<?php echo e(url('index.php')) ?>"><?php echo icon('home') ?> <span>All activity</span></a>
        <a class="side-link <?php echo $postType === 'question' ? 'active' : '' ?>" href="<?php echo e(url('questions.php')) ?>"><?php echo icon('question') ?> <span>Questions & Answers</span></a>
        <a class="side-link <?php echo $postType === 'snippet' ? 'active' : '' ?>" href="<?php echo e(url('snippets.php')) ?>"><?php echo icon('code') ?> <span>Code Snippets</span></a>
        <a class="side-link <?php echo $postType === 'project' ? 'active' : '' ?>" href="<?php echo e(url('projects.php')) ?>"><?php echo icon('project') ?> <span>Projects Showcase</span></a>
        <a class="side-link" href="<?php echo e(url('developers.php')) ?>"><?php echo icon('users') ?> <span>Developers</span></a>
        <?php if ($user): ?>
            <a class="side-link" href="<?php echo e(url('rooms.php')) ?>"><?php echo icon('users') ?> <span>Team rooms</span></a>
            <a class="side-link" href="<?php echo e(url('bookmarks.php')) ?>"><?php echo icon('bookmark') ?> <span>Bookmarks</span></a>
        <?php endif; ?>

        <div class="sidebar-title space-top">Categories</div>
        <a class="side-link <?php echo $categoryId === 0 ? 'selected' : '' ?>" href="<?php echo e(url('index.php?' . http_build_query(array_merge($_GET, ['category' => null, 'page' => 1])))) ?>"><span>All categories</span></a>
        <?php foreach ($categories as $cat): ?>
            <a class="side-link <?php echo $categoryId === (int) $cat['id'] ? 'selected' : '' ?>" href="<?php echo e(url('index.php?' . http_build_query(array_merge($_GET, ['category' => $cat['id'], 'page' => 1])))) ?>"><span title="<?php echo e($cat['category_name']) ?>"><?php echo e($cat['category_name']) ?></span></a>
        <?php endforeach; ?>

        <?php if ($user && $followedTags): ?>
            <div class="sidebar-title space-top">Tags you follow</div>
            <?php foreach ($followedTags as $ft): ?>
                <a class="side-link <?php echo $tagSlug === $ft['slug'] ? 'active' : '' ?>" href="<?php echo e(url('index.php?tag=' . urlencode($ft['slug']))) ?>" title="<?php echo (int) $ft['posts'] ?> posts"><?php echo icon('search') ?> <span>#<?php echo e($ft['name']) ?></span></a>
            <?php endforeach; ?>
        <?php endif; ?>
    </aside>

    <section class="feed" id="feed-content" data-feed data-page="<?php echo $page ?>" data-total-pages="<?php echo $totalPages ?>">
        <?php if ($user): ?>
        <?php require __DIR__ . '/includes/composer_form.php'; ?>
        <?php else: ?>
        <div class="card welcome">
            <h2>Build. Share. Debug. Repeat.</h2>
            <p>Welcome to Koodbook — a developer community where programmers share knowledge, solve bugs, and showcase projects.</p>
            <div style="display:flex;gap:12px;margin-top:16px;">
                <a class="button" href="<?php echo e(url('register.php')) ?>">Create your account</a>
                <a class="button button-secondary" href="<?php echo e(url('login.php')) ?>">Log in</a>
            </div>
        </div>
        <?php endif; ?>

        <div class="type-tabs" aria-label="Post type filter">
            <a class="type-tab <?php echo $postType === '' ? 'active' : '' ?>" href="<?php echo e(url('index.php')) ?>">All</a>
            <a class="type-tab <?php echo $postType === 'discussion' ? 'active' : '' ?>" href="<?php echo e(url('index.php?type=discussion')) ?>">Discussions</a>
            <a class="type-tab <?php echo $postType === 'question' ? 'active' : '' ?>" href="<?php echo e(url('index.php?type=question')) ?>">Questions</a>
            <a class="type-tab <?php echo $postType === 'snippet' ? 'active' : '' ?>" href="<?php echo e(url('index.php?type=snippet')) ?>">Snippets</a>
            <a class="type-tab <?php echo $postType === 'project' ? 'active' : '' ?>" href="<?php echo e(url('index.php?type=project')) ?>">Projects</a>
            <a class="type-tab <?php echo $postType === 'poll' ? 'active' : '' ?>" href="<?php echo e(url('index.php?type=poll')) ?>">Polls</a>
        </div>

        <div class="feed-heading" id="posts">
            <h2><?php echo $activeTag ? '#' . e($activeTag['name']) : ($q !== '' || $tagSlug !== '' || $postType !== '' ? 'Filtered activity' : ($feedFallback ? 'Discover Koodbook' : ($user ? 'Your Feed' : 'Community Feed'))) ?></h2>
            <?php if ($activeTag && $user): ?>
            <form action="<?php echo e(url('follow_tag.php')) ?>" method="post" style="display:flex;align-items:center;gap:10px;">
                <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()) ?>">
                <input type="hidden" name="tag_id" value="<?php echo (int) $activeTag['id'] ?>">
                <input type="hidden" name="return_to" value="index.php?tag=<?php echo e(urlencode($activeTag['slug'])) ?>">
                <span style="color:var(--muted);font-size:13px;"><?php echo (int) tag_follower_count($pdo, (int) $activeTag['id']) ?> following</span>
                <button class="button button-small <?php echo $followingActiveTag ? '' : 'button-secondary' ?>" type="submit"><?php echo $followingActiveTag ? 'Following' : 'Follow tag' ?></button>
            </form>
            <?php else: ?>
            <span><?php echo $feedFallback ? 'Popular with the community' : $total . ' posts' ?></span>
            <?php endif; ?>
        </div>

        <?php if ($feedFallback): ?>
        <p class="muted" style="margin:0 2px 12px;font-size:13px;">You are not following anyone or any tags yet, so here is what the community is reading. <a href="<?php echo e(url('developers.php')) ?>">Find developers to follow</a>, follow a tag from any tag feed, or <a href="<?php echo e(url('onboarding.php')) ?>">open your checklist</a>.</p>
        <?php endif; ?>

        <?php if (! $posts && ! $suggested): ?>
            <?php if ($user && $q === '' && $tagSlug === '' && $postType === '' && $categoryId === 0): ?>
                <div class="card empty-state">
                    <p>Your feed shows your own posts, posts from developers you follow, and posts in tags you follow.</p>
                    <p style="margin-top:12px;"><a class="more-link" href="<?php echo e(url('onboarding.php')) ?>">Start here: find developers and your first post</a></p>
                </div>
            <?php else: ?>
                <div class="card empty-state">No posts found matching your filters. Be the first to start a discussion or ask a question!</div>
            <?php endif; ?>
        <?php endif; ?>

        <div class="feed-posts" data-feed-posts>
            <?php foreach ($posts as $post): ?>
                <?php render_post_card($post, $user, ['return_to' => 'index.php?' . http_build_query($_GET)]); ?>
            <?php endforeach; ?>
        </div>

        <?php if ($suggested): ?>
        <div data-feed-suggested>
            <?php if (! $feedFallback): ?>
            <div class="feed-heading">
                <h2>More from the community</h2>
                <span>Ranked by activity</span>
            </div>
            <?php endif; ?>
            <div class="feed-posts">
                <?php foreach ($suggested as $post): ?>
                    <?php render_post_card($post, $user, ['return_to' => 'index.php?' . http_build_query($_GET)]); ?>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endif; ?>

        <p class="feed-status" data-feed-status role="status" aria-live="polite"></p>
        <div class="feed-sentinel" data-feed-sentinel aria-hidden="true"></div>
        <div data-feed-more>
            <?php render_pagination('index.php', $page, $totalPages, ['q' => $q, 'type' => $postType, 'tag' => $tagSlug, 'category' => $categoryId ?: null]); ?>
        </div>
    </section>

    <aside class="right-sidebar">
        <?php if ($showOnboarding): ?>
        <div class="card side-card">
            <h3>Getting started</h3>
            <p>Build a feed that is useful to you: follow a few developers, pick tags, and introduce yourself.</p>
            <a class="button button-small" href="<?= e(url('onboarding.php')) ?>">Open your checklist</a>
        </div>
        <?php endif; ?>
        <div class="card side-card">
            <h3>Trending Tags</h3>
            <p>Explore discussions by technology and tools.</p>
            <div class="tag-cloud">
                <?php foreach ($popularTags as $tag): ?>
                    <a class="tag-chip" href="<?php echo e(url('index.php?tag=' . urlencode($tag['slug']))) ?>#posts">#<?php echo e($tag['name']) ?></a>
                <?php endforeach; ?>
            </div>
        </div>
        <?php if ($suggestedDevelopers): ?>
        <div class="card side-card">
            <h3>Developers to follow</h3>
            <p>Follow developers to bring their posts into your feed.</p>
            <?php foreach ($suggestedDevelopers as $dev): ?>
            <div class="side-person">
                <a href="<?= e(url('profile.php?id=' . (int)$dev['id'])) ?>" aria-label="<?= e($dev['name']) ?>"><?= avatar_html($dev['profile_picture'], $dev['name'], 'avatar avatar-small') ?></a>
                <div class="side-person-info">
                    <a class="title-link" href="<?= e(url('profile.php?id=' . (int)$dev['id'])) ?>"><strong><?= user_name($dev['name'], $dev['role'] ?? null) ?></strong></a>
                    <small><?= e($dev['headline'] ?: ((int)$dev['followers_count'] . ' follower' . ((int)$dev['followers_count'] === 1 ? '' : 's'))) ?></small>
                </div>
                <form action="<?= e(url('follow.php')) ?>" method="post">
                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="user_id" value="<?= (int)$dev['id'] ?>">
                    <input type="hidden" name="return_to" value="index.php">
                    <button class="button button-small button-secondary" type="submit">Follow</button>
                </form>
            </div>
            <?php endforeach; ?>
            <a class="more-link" href="<?= e(url('developers.php')) ?>">See all developers</a>
        </div>
        <?php endif; ?>
        <div class="card side-card">
            <h3>Developer Community</h3>
            <p>Ask questions, share code snippets, showcase your GitHub projects, and connect with peers.</p>
        </div>
    </aside>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>
