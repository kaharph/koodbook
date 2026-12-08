<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/functions.php';

$user = current_user();
$pageTitle = 'Search';
$q = mb_substr(trim((string)($_GET['q'] ?? '')), 0, 100);
$type = trim((string)($_GET['type'] ?? 'all'));
$allowedTypes = ['all', 'posts', 'discussions', 'questions', 'snippets', 'projects', 'users'];
if (!in_array($type, $allowedTypes, true)) $type = 'all';
$sort = ($_GET['sort'] ?? '') === 'newest' ? 'newest' : 'relevance';
$page = max(1, min(500, (int)($_GET['page'] ?? 1)));
$limit = 15;
$offset = ($page - 1) * $limit;

$results = [];
$developers = [];
$groups = [];
$total = 0;
$totalPages = 1;

/** Search verified, active developers by name, headline or bio. */
function search_user_results(PDO $pdo, string $q, string $sort, int $limit, int $offset): array
{
    $like = '%' . $q . '%';
    // The developer directory is matched with LIKE, never MATCH. It is a small
    // table, and a FULLTEXT index only gains a row when the inserting
    // transaction commits (and can stay incomplete after a crash until it is
    // rebuilt), so a brand-new account could be invisible to a MATCH search
    // while the row itself was already there.
    // Unverified accounts are not discoverable yet: the address may be a typo
    // or someone else's, and the account cannot take part in the site anyway.
    $where = ['u.status = "active"', 'u.email_verified_at IS NOT NULL', '(u.name LIKE ? OR u.headline LIKE ? OR u.bio LIKE ?)'];
    $whereParams = [$like, $like, $like];
    $whereSql = 'WHERE ' . implode(' AND ', $where);

    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM users u $whereSql");
    $countStmt->execute($whereParams);
    $total = (int)$countStmt->fetchColumn();
    $totalPages = max(1, (int)ceil($total / $limit));

    $rankByRelevance = $sort !== 'newest';
    if ($rankByRelevance) {
        // A name hit outranks a headline or bio hit; ties fall back to name.
        $relevanceSql = 'CASE WHEN u.name LIKE ? THEN 2 WHEN u.headline LIKE ? THEN 1 ELSE 0 END AS relevance';
        $orderSql = 'relevance DESC, u.name ASC';
        $selectParams = [$q . '%', $like];
    } else {
        $relevanceSql = '0 AS relevance';
        $orderSql = 'u.created_at DESC, u.id DESC';
        $selectParams = [];
    }
    $sql = "SELECT u.*,
               (SELECT COUNT(*) FROM posts p WHERE p.user_id = u.id) AS posts_count,
               (SELECT COUNT(*) FROM follows f WHERE f.followed_id = u.id) AS followers_count,
               $relevanceSql
            FROM users u
            $whereSql
            ORDER BY $orderSql
            LIMIT $limit OFFSET $offset";
    $stmt = $pdo->prepare($sql);
    // The relevance expression sits in the SELECT list, ahead of the WHERE
    // filters, so its values are bound first.
    $stmt->execute(array_merge($selectParams, $whereParams));
    return ['developers' => $stmt->fetchAll(), 'total' => $total, 'totalPages' => $totalPages];
}

/**
 * Search posts. $type is an exact post type key, or posts for every type.
 * Returns the page of cards, its total match count and page count.
 */
function search_post_results(PDO $pdo, ?array $viewer, string $q, string $type, string $sort, int $limit, int $offset): array
{
    [$visibilitySql, $visibilityParams] = post_visibility_sql($viewer);
    $like = '%' . $q . '%';
    // Post search keeps one boolean expression for filtering and ranking, so the
    // FULLTEXT index is used instead of a LIKE scan over every row.
    $booleanTerms = search_boolean_terms($q);
    $booleanQuery = implode(' ', $booleanTerms);
    $useFulltext = $booleanQuery !== '';

    $postTypeMap = [
        'discussions' => 'discussion',
        'questions' => 'question',
        'snippets' => 'snippet',
        'projects' => 'project',
    ];
    $where = [];
    $params = [];
    if (isset($postTypeMap[$type])) {
        $where[] = 'p.post_type = ?';
        $params[] = $postTypeMap[$type];
    }

    $postMatch = 'MATCH(p.title, p.content, p.code_content) AGAINST (? IN BOOLEAN MODE)';
    // Tags are matched separately: the tag table is tiny and slug equality
    // keeps the post side on the FULLTEXT index.
    $tagClause = 'EXISTS (
            SELECT 1 FROM post_tags pt JOIN tags t ON t.id = pt.tag_id
            WHERE pt.post_id = p.id AND (t.slug LIKE ? OR t.name LIKE ?)
        )';
    if ($useFulltext) {
        $where[] = '(' . $postMatch . ' OR ' . $tagClause . ')';
        array_push($params, $booleanQuery, $like, $like);
    } else {
        $where[] = '(p.title LIKE ? OR p.content LIKE ? OR p.code_content LIKE ? OR u.name LIKE ? OR ' . $tagClause . ')';
        array_push($params, $like, $like, $like, $like, $like, $like);
    }
    $where[] = $visibilitySql;
    $params = array_merge($params, $visibilityParams);
    $whereSql = 'WHERE ' . implode(' AND ', $where);

    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM posts p JOIN users u ON u.id = p.user_id $whereSql");
    $countStmt->execute($params);
    $total = (int)$countStmt->fetchColumn();
    $totalPages = max(1, (int)ceil($total / $limit));

    $rankByRelevance = $useFulltext && $sort !== 'newest';
    $relevanceSql = $rankByRelevance ? $postMatch : '0';
    $orderSql = $sort === 'newest'
        ? 'p.created_at DESC, p.id DESC'
        : 'relevance DESC, p.created_at DESC, p.id DESC';
    $sql = "
    SELECT p.id, p.user_id, p.post_type, p.poll_ends_at, p.title, p.content, p.programming_language, p.code_content,
           p.repository_url, p.demo_url, p.accepted_answer_id, p.image, p.visibility, p.is_pinned, p.created_at,
           u.name AS author_name, u.profile_picture AS author_picture, u.headline AS author_headline, u.role AS author_role,
           (SELECT COUNT(*) FROM likes l WHERE l.post_id = p.id) AS like_count,
           (SELECT COUNT(*) FROM comments cm WHERE cm.post_id = p.id) AS comment_count,
           (SELECT COUNT(*) FROM answers a WHERE a.question_post_id = p.id) AS answer_count,
           $relevanceSql AS relevance
    FROM posts p
    JOIN users u ON u.id = p.user_id
    $whereSql
    ORDER BY $orderSql
    LIMIT $limit OFFSET $offset";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($rankByRelevance ? array_merge([$booleanQuery], $params) : $params);
    $rows = attach_images($pdo, attach_tags($pdo, $stmt->fetchAll()));

    if ($viewer && $rows) {
        $ids = array_column($rows, 'id');
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $lb = $pdo->prepare("SELECT post_id FROM likes WHERE user_id = ? AND post_id IN ($marks)");
        $lb->execute(array_merge([$viewer['id']], $ids));
        $likedIds = array_column($lb->fetchAll(), 'post_id');
        $bb = $pdo->prepare("SELECT post_id FROM post_bookmarks WHERE user_id = ? AND post_id IN ($marks)");
        $bb->execute(array_merge([$viewer['id']], $ids));
        $bookmarkedIds = array_column($bb->fetchAll(), 'post_id');
        foreach ($rows as &$row) {
            $row['liked_by_me'] = in_array($row['id'], $likedIds);
            $row['bookmarked_by_me'] = in_array($row['id'], $bookmarkedIds);
        }
        unset($row);
    }

    return ['results' => $rows, 'total' => $total, 'totalPages' => $totalPages];
}

/** One developer result card, shared by the All view and the Developers filter. */
function render_search_developer(array $dev, string $q): void
{
    ?>
    <div class="card" style="padding:16px;display:flex;gap:16px;align-items:flex-start;">
        <a href="<?= e(url('profile.php?id=' . $dev['id'])) ?>" style="flex:none;"><?= avatar_html($dev['profile_picture'], $dev['name'], 'avatar') ?></a>
        <div style="flex:1;min-width:0;">
            <div class="name-row">
                <a class="card-link" href="<?= e(url('profile.php?id=' . $dev['id'])) ?>"><strong class="developer-name"><?= user_name_html(highlight_search_terms($dev['name'], $q), $dev['role'] ?? null) ?></strong></a>
            </div>
            <?php if (!empty($dev['headline'])): ?><div class="profile-headline"><?= highlight_search_terms($dev['headline'], $q) ?></div><?php endif; ?>
            <?php if (!empty($dev['bio'])): ?><p style="color:var(--muted);font-size:13px;"><?= highlight_search_terms(mb_substr($dev['bio'], 0, 150), $q) ?></p><?php endif; ?>
            <div style="color:var(--muted);font-size:12px;"><?= (int)$dev['posts_count'] ?> posts · <?= (int)$dev['followers_count'] ?> followers</div>
        </div>
    </div>
    <?php
}

if ($q !== '') {
    if ($type === 'all') {
        // All is the YouTube-style overview: a short section for every content
        // type plus developers, instead of one undifferentiated list.
        $groupTypes = [
            'discussions' => 'Discussions',
            'questions' => 'Questions',
            'snippets' => 'Code Snippets',
            'projects' => 'Projects',
        ];
        foreach ($groupTypes as $groupType => $label) {
            $found = search_post_results($pdo, $user, $q, $groupType, $sort, 4, 0);
            $total += $found['total'];
            if ($found['total'] > 0) {
                $groups[] = [
                    'key' => $groupType,
                    'type' => $groupType,
                    'label' => $label,
                    'results' => $found['results'],
                    'total' => $found['total'],
                ];
            }
        }

        $people = search_user_results($pdo, $q, $sort, 4, 0);
        $total += $people['total'];
        if ($people['total'] > 0) {
            $groups[] = [
                'key' => 'users',
                'type' => 'users',
                'label' => 'Developers',
                'developers' => $people['developers'],
                'total' => $people['total'],
            ];
        }
    } elseif ($type === 'users') {
        $found = search_user_results($pdo, $q, $sort, $limit, $offset);
        $developers = $found['developers'];
        $total = $found['total'];
        $totalPages = $found['totalPages'];
    } else {
        $found = search_post_results($pdo, $user, $q, $type, $sort, $limit, $offset);
        $results = $found['results'];
        $total = $found['total'];
        $totalPages = $found['totalPages'];
    }
}

require __DIR__ . '/includes/header.php';
?>
<div class="narrow">
    <?php feed_back_link(); ?>
    <form action="<?= e(url('search.php')) ?>" method="get" data-search-form style="margin-bottom:24px;display:flex;gap:12px;align-items:center;flex-wrap:wrap;">
        <input class="search-field" type="search" name="q" placeholder="Search posts, questions, snippets, projects, developers..." value="<?= e($q) ?>" style="flex:1;min-width:220px;font-size:15px;">
        <select name="type" data-search-filter aria-label="Filter results" style="padding:10px 14px;border:1px solid var(--border);background:var(--ivory);border-radius:8px;font:inherit;">
            <option value="all" <?= $type === 'all' ? 'selected' : '' ?>>All</option>
            <option value="posts" <?= $type === 'posts' ? 'selected' : '' ?>>Posts</option>
            <option value="discussions" <?= $type === 'discussions' ? 'selected' : '' ?>>Discussions</option>
            <option value="questions" <?= $type === 'questions' ? 'selected' : '' ?>>Questions</option>
            <option value="snippets" <?= $type === 'snippets' ? 'selected' : '' ?>>Code Snippets</option>
            <option value="projects" <?= $type === 'projects' ? 'selected' : '' ?>>Projects</option>
            <option value="users" <?= $type === 'users' ? 'selected' : '' ?>>Developers</option>
        </select>
        <select name="sort" aria-label="Sort results" style="padding:10px 14px;border:1px solid var(--border);background:var(--ivory);border-radius:8px;font:inherit;">
            <option value="relevance" <?= $sort === 'relevance' ? 'selected' : '' ?>>Best match</option>
            <option value="newest" <?= $sort === 'newest' ? 'selected' : '' ?>>Newest</option>
        </select>
        <button class="button" type="submit">Search</button>
    </form>

    <?php if ($q === ''): ?>
        <div class="card welcome">
            <h2>Search Koodbook</h2>
            <p>Find code snippets, programming questions, project showcases, and developers.</p>
            <p style="color:var(--muted);font-size:13px;">Try searching for: <code>laravel</code>, <code>python async</code>, <code>mysql index</code>, <code>react hooks</code></p>
        </div>
    <?php elseif ($total === 0): ?>
        <div class="card empty-state">
            <strong>No results for "<?= e($q) ?>"</strong>
            <p style="margin:8px 0 0;">Try fewer keywords, a different spelling, or another result type.</p>
        </div>
    <?php else: ?>
        <div class="feed-heading" id="posts"><h2><?= $type === 'all' ? 'All results' : 'Results' ?></h2><span><?= $total ?> result<?= $total === 1 ? '' : 's' ?></span></div>

        <?php if ($type === 'all'): ?>
            <div class="search-groups">
                <?php foreach ($groups as $group): ?>
                    <section class="search-group" aria-labelledby="search-group-<?= e($group['key']) ?>">
                        <div class="search-group-head">
                            <h2 id="search-group-<?= e($group['key']) ?>"><?= e($group['label']) ?></h2>
                            <span><?= (int)$group['total'] ?> result<?= (int)$group['total'] === 1 ? '' : 's' ?></span>
                            <?php
                            $shown = count($group['results'] ?? $group['developers'] ?? []);
                            $groupUrl = url('search.php?' . http_build_query(['q' => $q, 'type' => $group['type'], 'sort' => $sort]));
                            ?>
                            <?php if ((int)$group['total'] > $shown): ?><a class="button button-small button-secondary" href="<?= e($groupUrl) ?>">View all</a><?php endif; ?>
                        </div>
                        <?php if ($group['type'] === 'users'): ?>
                            <?php foreach ($group['developers'] as $dev): ?><?php render_search_developer($dev, $q); ?><?php endforeach; ?>
                        <?php else: ?>
                            <?php foreach ($group['results'] as $post): ?>
                                <?php render_post_card($post, $user, ['return_to' => 'search.php?' . http_build_query($_GET), 'highlight' => $q]); ?>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </section>
                <?php endforeach; ?>
            </div>
        <?php elseif ($type === 'users'): ?>
            <?php foreach ($developers as $dev): ?><?php render_search_developer($dev, $q); ?><?php endforeach; ?>
        <?php else: ?>
            <?php foreach ($results as $post): ?>
                <?php render_post_card($post, $user, ['return_to' => 'search.php?' . http_build_query($_GET), 'highlight' => $q]); ?>
            <?php endforeach; ?>
        <?php endif; ?>

        <?php render_pagination('search.php', $page, $totalPages, ['q' => $q, 'type' => $type, 'sort' => $sort], 'posts'); ?>
    <?php endif; ?>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>
