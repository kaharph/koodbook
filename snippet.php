<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/functions.php';

$user = current_user();
$id = (int)($_GET['id'] ?? 0);

$stmt = $pdo->prepare("
  SELECT p.*, u.name AS author_name, u.profile_picture AS author_picture, u.headline AS author_headline, u.role AS author_role,
         c.category_name,
         (SELECT COUNT(*) FROM likes l WHERE l.post_id = p.id) AS like_count,
         (SELECT COUNT(*) FROM comments cm WHERE cm.post_id = p.id) AS comment_count
  FROM posts p
  JOIN users u ON u.id = p.user_id
  LEFT JOIN categories c ON c.id = p.category_id
  WHERE p.id = ? AND p.post_type = 'snippet'
");
$stmt->execute([$id]);
$snippet = $stmt->fetch();

if (!$snippet || !can_view_post($pdo, $snippet, $user)) { http_response_code(404); exit('Snippet not found.'); }

$snippet = hydrate_post_view($pdo, $snippet, $user);

['title' => $pageTitle, 'description' => $pageDescription, 'canonical' => $canonicalUrl, 'og_type' => $ogType, 'og_image' => $ogImage, 'robots' => $robots]
    = post_page_meta($snippet, 'snippet.php', 'Code Snippet', 'A code snippet on Koodbook.');
require __DIR__ . '/includes/header.php';
?>
<div class="narrow">
<?php post_breadcrumb($snippet, 'snippets.php', 'Snippets'); ?>
<article class="card post">
    <div class="post-head">
        <a class="author" href="<?= e(url('profile.php?id=' . $snippet['user_id'])) ?>">
            <?= avatar_html($snippet['author_picture'], $snippet['author_name']) ?>
            <span>
                <strong><?= user_name($snippet['author_name'], $snippet['author_role'] ?? null) ?></strong>
                <?php if (!empty($snippet['author_headline'])): ?><small class="author-headline"><?= e($snippet['author_headline']) ?></small><?php endif; ?>
                <small><?= e(time_ago($snippet['created_at'])) ?></small>
            </span>
        </a>
        <div class="post-head-right">
            <?php if (!empty($snippet['is_pinned'])) pinned_badge('', 'Pinned', 'Pinned for everyone by an admin'); ?>
            <span class="type-pill type-snippet">Code Snippet</span>
            <?php visibility_pill($snippet); ?>
            <?php if ($user): ?>
                <?php post_options_menu($snippet, $user, 'snippet.php?id=' . $id, 'Delete this snippet permanently?'); ?>
            <?php endif; ?>
        </div>
    </div>

    <h2><?= e($snippet['title']) ?></h2>

    <?php if (!empty($snippet['content'])): ?>
        <div class="post-content"><?= render_markdown($snippet['content']) ?></div>
    <?php endif; ?>

    <div class="code-block" data-code>
        <div class="code-block-head"><span><?= e($snippet['programming_language'] ?: 'Code') ?></span><button type="button" class="copy-btn" data-copy>Copy</button></div>
        <pre><code class="language-<?= e(code_language_class($snippet['programming_language'] ?? null)) ?>"><?= e($snippet['code_content']) ?></code></pre>
    </div>

    <?php render_post_gallery($snippet, 'Snippet image'); ?>

    <?php if (!empty($snippet['tags'])): ?>
        <div class="tag-row">
            <?php foreach ($snippet['tags'] as $tag): ?>
                <a class="tag-chip" href="<?= e(url('snippets.php?tag=' . urlencode($tag['slug']))) ?>">#<?= e($tag['name']) ?></a>
            <?php endforeach; ?>
            <span class="tag-chip tag-chip-language"><?= icon('code') ?> <?= e($snippet['programming_language']) ?></span>
        </div>
    <?php endif; ?>

    <div class="post-stats"><span><?= (int)$snippet['like_count'] ?> likes</span><span><?= (int)$snippet['comment_count'] ?> comments</span></div>

    <div class="post-actions">
        <?php if ($user): ?>
        <form action="<?= e(url('toggle_like.php')) ?>" method="post">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="post_id" value="<?= $id ?>">
            <input type="hidden" name="return_to" value="<?= e('snippet.php?id=' . $id) ?>">
            <button class="action-button <?= $snippet['liked_by_me'] ? 'is-liked' : '' ?>" type="submit"><?= icon('heart') ?> <?= $snippet['liked_by_me'] ? 'Liked' : 'Like' ?></button>
        </form>
        <form action="<?= e(url('toggle_bookmark.php')) ?>" method="post">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="post_id" value="<?= $id ?>">
            <input type="hidden" name="return_to" value="<?= e('snippet.php?id=' . $id) ?>">
            <button class="action-button <?= $snippet['bookmarked_by_me'] ? 'is-bookmarked' : '' ?>" type="submit"><?= icon('bookmark') ?> <?= $snippet['bookmarked_by_me'] ? 'Saved' : 'Save' ?></button>
        </form>
        <?php else: ?>
        <a class="action-button" href="<?= e(url('login.php')) ?>"><?= icon('heart') ?> Like</a>
        <a class="action-button" href="<?= e(url('login.php')) ?>"><?= icon('bookmark') ?> Save</a>
        <?php endif; ?>
        <a class="action-button" href="#comment-form"><?= icon('comment') ?> Comment</a>
        <button type="button" class="action-button" data-share="<?= e(url('snippet.php?id=' . $id)) ?>"><?= icon('share') ?> Share</button>
    </div>

    <!-- Comments -->
    <?php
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
    ?>
    <div class="comments-toolbar" id="comments">
        <h3 class="comments-heading">Comments</h3>
        <?php comment_sort_tabs('snippet.php', $id, $commentSort); ?>
    </div>
    <div class="comment-list">
        <?php if ($user): ?>
        <form class="comment-form comment-form-top" id="comment-form" action="<?= e(url('add_comment.php')) ?>" method="post">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="post_id" value="<?= $id ?>">
            <input type="hidden" name="context" value="snippet">
            <input type="hidden" name="return_page" value="<?= $page ?>">
            <input type="hidden" name="comment_sort" value="<?= e($commentSort) ?>">
            <input name="comment" maxlength="2000" placeholder="Write a comment..." required data-emoji-input data-mention-input>
            <?= emoji_picker() ?>
            <?= gif_picker() ?>
            <button class="button button-small" type="submit">Comment</button>
        </form>
        <?php endif; ?>
        <?php render_comment_section($comments, $snippet, $user, 'snippet'); ?>
    </div>
</article>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>