<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/functions.php';

$user = current_user();
$id = (int)($_GET['id'] ?? 0);

$stmt = $pdo->prepare("
  SELECT p.*, u.name AS author_name, u.profile_picture AS author_picture, u.headline AS author_headline, u.role AS author_role,
         c.category_name,
         (SELECT COUNT(*) FROM likes l WHERE l.post_id = p.id) AS like_count,
         (SELECT COUNT(*) FROM comments cm WHERE cm.post_id = p.id) AS comment_count,
         (SELECT COUNT(*) FROM answers a WHERE a.question_post_id = p.id) AS answer_count
  FROM posts p
  JOIN users u ON u.id = p.user_id
  LEFT JOIN categories c ON c.id = p.category_id
  WHERE p.id = ?
");
$stmt->execute([$id]);
$post = $stmt->fetch();

if (!$post || !can_view_post($pdo, $post, $user)) { http_response_code(404); exit('Post not found.'); }

$post = hydrate_post_view($pdo, $post, $user);

// Comment threads (top-level pagination; replies are capped in the shared helper).
$page = max(1, (int)($_GET['page'] ?? 1));
$commentSort = normalise_comment_sort($_GET['comments'] ?? 'newest');
$expandedRootId = max(0, (int)($_GET['all_replies'] ?? 0));
if (isset($_GET['comment_id'])) {
    $located = comment_locate($pdo, $id, (int)$_GET['comment_id'], 30, $commentSort);
    if ($located) {
        $page = $located['page'];
        $expandedRootId = $located['root_id'];
    }
}
$comments = comment_thread_page($pdo, $id, $page, 30, $expandedRootId ?: null, $user ? (int)$user['id'] : 0, $commentSort);

// Answers for question posts
$answers = [];
$answerVotes = [];
if ($post['post_type'] === 'question') {
    $ansStmt = $pdo->prepare('
      SELECT a.*, u.name AS answerer_name, u.profile_picture AS answerer_picture, u.headline AS answerer_headline, u.role AS answerer_role,
             (SELECT COUNT(*) FROM answer_votes av WHERE av.answer_id = a.id) AS vote_count,
             ' . ($user ? 'EXISTS(SELECT 1 FROM answer_votes av WHERE av.answer_id = a.id AND av.user_id = ' . (int)$user['id'] . ')' : '0') . ' AS voted_by_me
      FROM answers a JOIN users u ON u.id = a.user_id
      WHERE a.question_post_id = ?
      ORDER BY a.created_at ASC
    ');
    $ansStmt->execute([$id]);
    $answers = $ansStmt->fetchAll();
}

$typeLabels = ['discussion' => 'Discussion', 'question' => 'Question', 'snippet' => 'Code Snippet', 'project' => 'Project', 'poll' => 'Poll'];
['title' => $pageTitle, 'description' => $pageDescription, 'canonical' => $canonicalUrl, 'og_type' => $ogType, 'og_image' => $ogImage, 'robots' => $robots]
    = post_page_meta($post, 'post.php', $typeLabels[$post['post_type']] ?? 'Post', 'A post on Koodbook.');

require __DIR__ . '/includes/header.php';
?>
<div class="narrow">
<?php post_breadcrumb($post); ?>
<?php auto_hidden_notice($post, $user); ?>

<article class="card post">
    <div class="post-head">
        <a class="author" href="<?= e(url('profile.php?id=' . $post['user_id'])) ?>">
            <?= avatar_html($post['author_picture'], $post['author_name']) ?>
            <span>
                <strong><?= user_name($post['author_name'], $post['author_role'] ?? null) ?></strong>
                <?php if (!empty($post['author_headline'])): ?><small class="author-headline"><?= e($post['author_headline']) ?></small><?php endif; ?>
                <small><?= e(time_ago($post['created_at'])) ?></small>
            </span>
        </a>
        <div class="post-head-right">
            <?php if (!empty($post['is_pinned'])) pinned_badge('', 'Pinned', 'Pinned for everyone by an admin'); ?>
            <span class="type-pill type-<?= e($post['post_type']) ?>"><?= e($typeLabels[$post['post_type']] ?? $post['post_type']) ?></span>
            <?php visibility_pill($post); ?>
            <?php if ($user): ?>
                <?php post_options_menu($post, $user, 'post.php?id=' . $id); ?>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($post['title']): ?>
        <h2><?= e($post['title']) ?></h2>
    <?php endif; ?>

    <?php if ($post['post_type'] === 'question'): ?>
        <div class="qa-status <?= (int)$post['answer_count'] > 0 ? 'has-answers' : '' ?><?= !empty($post['accepted_answer_id']) ? ' is-accepted' : '' ?>">
            <?= (int)$post['answer_count'] ?> answer<?= (int)$post['answer_count'] === 1 ? '' : 's' ?><?= !empty($post['accepted_answer_id']) ? ' · accepted' : '' ?>
        </div>
    <?php endif; ?>

    <div class="post-content"><?= render_markdown($post['content']) ?></div>

    <?php if ($post['post_type'] === 'poll'): ?><?php render_poll_html($post, $user, isset($_GET['change_poll'])); ?><?php endif; ?>

    <?php if ($post['post_type'] === 'snippet' && !empty($post['code_content'])): ?>
        <div class="code-block" data-code>
            <div class="code-block-head"><span><?= e($post['programming_language'] ?: 'Code') ?></span><button type="button" class="copy-btn" data-copy>Copy</button></div>
            <pre><code class="language-<?= e(code_language_class($post['programming_language'] ?? null)) ?>"><?= e($post['code_content']) ?></code></pre>
        </div>
    <?php endif; ?>

    <?php if ($post['post_type'] === 'project'): ?>
        <div class="project-links">
            <?php if (!empty($post['repository_url'])): ?><a class="chip-link" href="<?= e($post['repository_url']) ?>" target="_blank" rel="noopener noreferrer">Repository ↗</a><?php endif; ?>
            <?php if (!empty($post['demo_url'])): ?><a class="chip-link" href="<?= e($post['demo_url']) ?>" target="_blank" rel="noopener noreferrer">Live demo ↗</a><?php endif; ?>
        </div>
    <?php endif; ?>

    <?php render_post_gallery($post); ?>

    <?php if (!empty($post['tags'])): ?>
        <div class="tag-row">
            <?php foreach ($post['tags'] as $tag): ?>
                <a class="tag-chip" href="<?= e(url('index.php?tag=' . urlencode($tag['slug']))) ?>">#<?= e($tag['name']) ?></a>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <div class="post-stats"><span><?= (int)$post['like_count'] ?> likes</span><span><?= (int)$post['comment_count'] ?> comments</span></div>

    <div class="post-actions">
        <?php if ($user): ?>
        <form action="<?= e(url('toggle_like.php')) ?>" method="post">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="post_id" value="<?= $id ?>">
            <input type="hidden" name="return_to" value="<?= e('post.php?id=' . $id) ?>">
            <button class="action-button <?= $post['liked_by_me'] ? 'is-liked' : '' ?>" type="submit"><?= icon('heart') ?> <?= $post['liked_by_me'] ? 'Liked' : 'Like' ?></button>
        </form>
        <form action="<?= e(url('toggle_bookmark.php')) ?>" method="post">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="post_id" value="<?= $id ?>">
            <input type="hidden" name="return_to" value="<?= e('post.php?id=' . $id) ?>">
            <button class="action-button <?= $post['bookmarked_by_me'] ? 'is-bookmarked' : '' ?>" type="submit"><?= icon('bookmark') ?> <?= $post['bookmarked_by_me'] ? 'Saved' : 'Save' ?></button>
        </form>
        <?php else: ?>
        <a class="action-button" href="<?= e(url('login.php')) ?>"><?= icon('heart') ?> Like</a>
        <a class="action-button" href="<?= e(url('login.php')) ?>"><?= icon('bookmark') ?> Save</a>
        <?php endif; ?>
        <a class="action-button" href="#comment-form"><?= icon($post['post_type'] === 'question' ? 'reply' : 'comment') ?> <?= $post['post_type'] === 'question' ? 'Answer' : 'Comment' ?></a>
        <button type="button" class="action-button" data-share="<?= e(url('post.php?id=' . $id)) ?>"><?= icon('share') ?> Share</button>
    </div>

    <?php if ($post['post_type'] === 'question'): ?>
        <!-- Answers section -->
        <h3 class="comments-heading">Answers</h3>
        <?php if ($answers): ?>
            <?php foreach ($answers as $ans): ?>
                <div class="card" style="margin-top: 16px;" id="answer-<?= (int)$ans['id'] ?>">
                    <div style="display:flex;gap:12px;align-items:flex-start;">
                        <?= avatar_html($ans['answerer_picture'], $ans['answerer_name'], 'avatar avatar-small') ?>
                        <div style="flex:1;">
                            <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px;">
                                <div><strong><?= user_name($ans['answerer_name'], $ans['answerer_role'] ?? null) ?></strong><?php author_badge((int)$ans['user_id'], (int)$post['user_id']); ?><?php if (!empty($ans['answerer_headline'])): ?> <small style="color:var(--muted);font-weight:400;"><?= e($ans['answerer_headline']) ?></small><?php endif; ?></div>
                                <small><?= e(time_ago($ans['created_at'])) ?></small>
                            </div>
                            <div style="white-space:pre-wrap;overflow-wrap:anywhere;line-height:1.55;"><?= e($ans['body']) ?></div>
                            <div style="display:flex;gap:8px;margin-top:12px;padding-top:10px;border-top:1px solid var(--border-light);">
                                <?php if ($user): ?>
                                <form action="<?= e(url('vote_answer.php')) ?>" method="post">
                                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                    <input type="hidden" name="answer_id" value="<?= (int)$ans['id'] ?>">
                                    <input type="hidden" name="return_to" value="<?= e('post.php?id=' . $id) ?>">
                                    <button class="action-button <?= !empty($ans['voted_by_me']) ? 'is-liked' : '' ?>" type="submit"><?= icon('upvote') ?> Helpful <span><?= (int)$ans['vote_count'] ?></span></button>
                                </form>
                                <?php if ((int)$user['id'] === (int)$ans['user_id']): ?>
                                <a class="more-link" href="<?= e(url('edit_answer.php?id=' . $ans['id'])) ?>">Edit</a>
                                <form action="<?= e(url('delete_answer.php')) ?>" method="post" data-confirm="Delete this answer?">
                                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                    <input type="hidden" name="answer_id" value="<?= (int)$ans['id'] ?>">
                                    <button class="text-danger" type="submit">Delete</button>
                                </form>
                                <?php endif; ?>
                                <?php if ((int)$user['id'] === (int)$post['user_id'] && (int)$post['accepted_answer_id'] !== (int)$ans['id']): ?>
                                <form action="<?= e(url('accept_answer.php')) ?>" method="post">
                                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                    <input type="hidden" name="answer_id" value="<?= (int)$ans['id'] ?>">
                                    <input type="hidden" name="question_id" value="<?= $id ?>">
                                    <button class="button button-small" type="submit">Accept answer</button>
                                </form>
                                <?php elseif ((int)$user['id'] === (int)$post['user_id'] && (int)$post['accepted_answer_id'] === (int)$ans['id']): ?>
                                <form action="<?= e(url('accept_answer.php')) ?>" method="post">
                                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                    <input type="hidden" name="answer_id" value="<?= (int)$ans['id'] ?>">
                                    <input type="hidden" name="question_id" value="<?= $id ?>">
                                    <input type="hidden" name="remove" value="1">
                                    <button class="button button-small button-secondary" type="submit">Unaccept</button>
                                </form>
                                <?php endif; ?>
                                <?php else: ?>
                                <span class="action-button" style="color:var(--muted);"><?= icon('upvote') ?> Helpful <span><?= (int)$ans['vote_count'] ?></span></span>
                                <?php endif; ?>
                                <?php if ($user && (int)$user['id'] !== (int)$ans['user_id']): ?>
                                <a class="more-link" href="<?= e(report_url('answer', (int)$ans['id'], 'post.php?id=' . $id . '#answer-' . (int)$ans['id'])) ?>">Report</a>
                                <?php endif; ?>
                                <?php if ((int)$post['accepted_answer_id'] === (int)$ans['id']): ?>
                                    <span style="background:var(--green-forest);color:var(--green-accent);padding:2px 8px;border-radius:4px;font-size:11px;font-weight:700;">✓ Accepted</span>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        <?php else: ?>
            <p class="muted" style="padding:20px;text-align:center;">No answers yet. Be the first to help!</p>
        <?php endif; ?>

        <!-- Submit answer form -->
        <?php if ($user): ?>
        <p class="comment-typing" data-comment-typing role="status" aria-live="polite" hidden></p>
        <form class="card comment-form" id="comment-form" action="<?= e(url('submit_answer.php')) ?>" method="post" data-draft-key="answer-new-<?= (int)$id ?>" style="margin-top:20px;display:flex;flex-direction:column;gap:12px;">
            <h3 style="margin:0;">Your Answer</h3>
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="question_id" value="<?= $id ?>">
            <textarea name="body" required maxlength="20000" placeholder="Write your answer... Explain your solution, include code if relevant." style="min-height:120px;" data-emoji-input data-mention-input></textarea>
            <div class="comment-form-actions">
                <?= emoji_picker() ?>
                <button class="button" type="submit">Submit Answer</button>
            </div>
        </form>
        <?php endif; ?>
    <?php else: ?>
        <!-- Regular comments for non-question posts -->
        <div class="comments-toolbar" id="comments">
            <h3 class="comments-heading">Comments</h3>
            <?php comment_sort_tabs('post.php', $id, $commentSort); ?>
        </div>
        <p class="comment-typing" data-comment-typing role="status" aria-live="polite" hidden></p>
        <div class="comment-list">
            <?php if ($user): ?>
            <form class="comment-form comment-form-top" id="comment-form" action="<?= e(url('add_comment.php')) ?>" method="post">
                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="post_id" value="<?= $id ?>">
                <input type="hidden" name="return_page" value="<?= $page ?>">
                <input type="hidden" name="comment_sort" value="<?= e($commentSort) ?>">
                <input name="comment" maxlength="2000" placeholder="Write a comment..." required data-emoji-input data-mention-input>
                <?= emoji_picker() ?>
                <?= gif_picker() ?>
                <button class="button button-small" type="submit">Comment</button>
            </form>
            <?php endif; ?>
            <?php render_comment_section($comments, $post, $user, 'post'); ?>
        </div>
    <?php endif; ?>
</article>
</div>
<?php if ($user): ?>
<script type="application/json" id="comment-typing-config"><?= json_encode([
    'userId' => (int)$user['id'],
    'postId' => (int)$id,
    'wsUrl' => ws_url(),
    'token' => ws_token_for_user($pdo, (int)$user['id']),
    'tokenUrl' => url('ws_token.php'),
], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
<script src="<?= e(url('assets/comment-typing.js')) ?>?v=<?= e(is_file(__DIR__ . '/assets/comment-typing.js') ? (string)filemtime(__DIR__ . '/assets/comment-typing.js') : '1') ?>" defer></script>
<?php endif; ?>
<?php require __DIR__ . '/includes/footer.php'; ?>