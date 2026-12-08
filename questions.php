<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/functions.php';

$user = current_user();
$pageTitle = 'Questions & Answers';
$filter = trim((string)($_GET['filter'] ?? 'all')); // all, unanswered, answered, accepted
$language = trim((string)($_GET['language'] ?? ''));
$tagSlug = trim((string)($_GET['tag'] ?? ''));
$q = trim((string)($_GET['q'] ?? ''));
$page = max(1, (int)($_GET['page'] ?? 1));
$limit = 15;
$offset = ($page - 1) * $limit;

$where = ['p.post_type = ?'];
$params = ['question'];

if ($filter === 'unanswered') $where[] = 'NOT EXISTS (SELECT 1 FROM answers a WHERE a.question_post_id = p.id)';
elseif ($filter === 'answered') $where[] = 'EXISTS (SELECT 1 FROM answers a WHERE a.question_post_id = p.id)';
elseif ($filter === 'accepted') $where[] = 'p.accepted_answer_id IS NOT NULL';

if ($language !== '') { $where[] = 'p.programming_language = ?'; $params[] = $language; }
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

$orderSql = 'ORDER BY p.created_at DESC';
if ($filter === 'unanswered') $orderSql = 'ORDER BY p.created_at ASC'; // oldest unanswered first

$sql = "
SELECT p.id, p.user_id, p.post_type, p.poll_ends_at, p.title, p.content, p.programming_language, p.accepted_answer_id, p.visibility, p.is_pinned, p.created_at,
       u.name AS author_name, u.profile_picture AS author_picture, u.headline AS author_headline, u.role AS author_role,
       (SELECT COUNT(*) FROM answers a WHERE a.question_post_id = p.id) AS answer_count,
       (SELECT COUNT(*) FROM likes l WHERE l.post_id = p.id) AS like_count
FROM posts p
JOIN users u ON u.id = p.user_id
$whereSql
$orderSql
LIMIT $limit OFFSET $offset";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$questions = $stmt->fetchAll();
$questions = attach_images($pdo, attach_tags($pdo, $questions));
$returnTo = 'questions.php' . ($_GET ? '?' . http_build_query($_GET) : '');

$languages = $pdo->query("SELECT DISTINCT programming_language FROM posts WHERE post_type='question' AND programming_language IS NOT NULL AND programming_language <> '' ORDER BY programming_language")->fetchAll(PDO::FETCH_COLUMN);
$popularTags = $pdo->query('SELECT t.name, t.slug, COUNT(pt.post_id) AS cnt FROM tags t JOIN post_tags pt ON pt.tag_id = t.id JOIN posts p ON p.id = pt.post_id WHERE p.post_type = "question" GROUP BY t.id ORDER BY cnt DESC LIMIT 15')->fetchAll();

require __DIR__ . '/includes/header.php';
?>
<div class="layout">
    <aside class="left-sidebar card" aria-label="Sidebar navigation">
        <div class="sidebar-title">Discover</div>
        <a class="side-link" href="<?= e(url('index.php')) ?>"><?= icon('home') ?> <span>Feed</span></a>
        <div class="sidebar-title space-top">Questions</div>
        <a class="side-link <?= $filter === 'all' ? 'active' : '' ?>" href="<?= e(url('questions.php')) ?>"><?= icon('list') ?> <span>All questions</span></a>
        <a class="side-link <?= $filter === 'unanswered' ? 'active' : '' ?>" href="<?= e(url('questions.php?filter=unanswered')) ?>"><?= icon('inbox') ?> <span>Unanswered</span></a>
        <a class="side-link <?= $filter === 'answered' ? 'active' : '' ?>" href="<?= e(url('questions.php?filter=answered')) ?>"><?= icon('comment') ?> <span>Answered</span></a>
        <a class="side-link <?= $filter === 'accepted' ? 'active' : '' ?>" href="<?= e(url('questions.php?filter=accepted')) ?>"><?= icon('check') ?> <span>Accepted answers</span></a>
        <?php if ($user): ?><a class="side-link" href="<?= e(url('ask.php')) ?>" style="margin-top:8px;"><?= icon('plus') ?> <span>Ask a question</span></a><?php endif; ?>

        <div class="sidebar-title space-top">Filter by Language</div>
        <a class="side-link <?= $language === '' ? 'selected' : '' ?>" href="<?= e(url('questions.php?' . http_build_query(array_merge($_GET, ['language' => null, 'page' => 1])))) ?>"><span>All languages</span></a>
        <?php foreach ($languages as $lang): ?>
            <a class="side-link <?= $language === $lang ? 'selected' : '' ?>" href="<?= e(url('questions.php?' . http_build_query(array_merge($_GET, ['language' => $lang, 'page' => 1])))) ?>"><span title="<?= e($lang) ?>"><?= e($lang) ?></span></a>
        <?php endforeach; ?>
    </aside>

    <section class="feed">
        <?php if ($user): ?>
        <div class="card" style="padding:16px;display:flex;gap:12px;align-items:center;">
            <a class="button" href="<?= e(url('ask.php')) ?>" style="white-space:nowrap;"><?= icon('plus') ?> Ask a Question</a>
        </div>
        <?php else: ?>
        <div class="card welcome"><h2>Questions & Answers</h2><p>Browse programming questions, find answers, and share your knowledge.</p><a class="button" href="<?= e(url('register.php')) ?>">Join to participate</a></div>
        <?php endif; ?>

        <div id="posts" style="display:flex;gap:8px;flex-wrap:wrap;margin:16px 4px;">
            <a class="type-tab <?= $filter === 'all' ? 'active' : '' ?>" href="<?= e(url('questions.php')) . '#posts' ?>">All</a>
            <a class="type-tab <?= $filter === 'unanswered' ? 'active' : '' ?>" href="<?= e(url('questions.php?filter=unanswered')) . '#posts' ?>">Unanswered</a>
            <a class="type-tab <?= $filter === 'answered' ? 'active' : '' ?>" href="<?= e(url('questions.php?filter=answered')) . '#posts' ?>">Answered</a>
            <a class="type-tab <?= $filter === 'accepted' ? 'active' : '' ?>" href="<?= e(url('questions.php?filter=accepted')) . '#posts' ?>">Solved</a>
        </div>

        <div class="feed-heading"><h2>Questions</h2><span><?= $total ?> questions</span></div>

        <?php if (!$questions): ?>
            <div class="card empty-state">No questions match your filters.</div>
        <?php endif; ?>

        <?php foreach ($questions as $qst): ?>
        <article class="card post" id="post-<?= (int)$qst['id'] ?>">
            <a class="post-card-link" href="<?= e(url('question.php?id=' . (int)$qst['id'])) ?>" tabindex="-1" aria-hidden="true"></a>
            <div class="post-head">
                <a class="author" href="<?= e(url('profile.php?id=' . $qst['user_id'])) ?>">
                    <?= avatar_html($qst['author_picture'], $qst['author_name']) ?>
                    <span><span class="name-row"><strong><?= user_name($qst['author_name'], $qst['author_role'] ?? null) ?></strong></span><?php if (!empty($qst['author_headline'])): ?><small class="author-headline"><?= e($qst['author_headline']) ?></small><?php endif; ?><small><?= e(time_ago($qst['created_at'])) ?></small></span>
                </a>
                <div class="post-head-right"><span class="type-pill type-question">Question</span><?php visibility_pill($qst); ?><?php if ($user): ?><?php post_options_menu($qst, $user, $returnTo, 'Delete this question permanently?'); ?><?php endif; ?></div>
            </div>
            <h3 class="post-title"><a class="title-link" href="<?= e(url('question.php?id=' . $qst['id'])) ?>"><?= e($qst['title']) ?></a></h3>
            <div class="post-content"><?= render_markdown_excerpt($qst['content'], 400) ?></div>
            <?php if (!empty($qst['tags'])): ?><div class="tag-row"><?php foreach ($qst['tags'] as $tag): ?><a class="tag-chip" href="<?= e(url('questions.php?tag=' . urlencode($tag['slug']))) ?>">#<?= e($tag['name']) ?></a><?php endforeach; ?></div><?php endif; ?>
            <div style="display:flex;gap:16px;align-items:center;padding:12px 0;border-top:1px solid var(--border-light);">
                <span style="display:flex;align-items:center;gap:6px;"><?= icon('comment') ?><strong><?= (int)$qst['answer_count'] ?></strong> answers</span>
                <?php if (!empty($qst['accepted_answer_id'])): ?><span class="qa-status is-accepted"><?= icon('check') ?> Accepted</span><?php endif; ?>
                <?php if (!empty($qst['programming_language'])): ?><span style="display:inline-flex;align-items:center;gap:6px;color:var(--muted);font-size:12px;"><?= icon('code') ?> <?= e($qst['programming_language']) ?></span><?php endif; ?>
            </div>
        </article>
        <?php endforeach; ?>

        <?php render_pagination('questions.php', $page, $totalPages, ['filter' => $filter, 'language' => $language, 'tag' => $tagSlug, 'q' => $q], 'posts'); ?>
    </section>

    <aside class="right-sidebar">
        <div class="card side-card">
            <h3>Trending Tags</h3>
            <p>Popular topics in questions.</p>
            <div class="tag-cloud">
                <?php foreach ($popularTags as $tag): ?><a class="tag-chip" href="<?= e(url('questions.php?tag=' . urlencode($tag['slug']))) ?>#posts">#<?= e($tag['name']) ?></a><?php endforeach; ?></div></div>
        <div class="card side-card"><h3>How it works</h3><p>Ask clear, specific questions. Include code, error messages, and what you've tried. Accept the answer that solved your problem.</p></div>
    </aside>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>