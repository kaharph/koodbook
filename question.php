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
  WHERE p.id = ? AND p.post_type = 'question'
");
$stmt->execute([$id]);
$question = $stmt->fetch();

if (!$question || !can_view_post($pdo, $question, $user)) { http_response_code(404); exit('Question not found.'); }

$question = hydrate_post_view($pdo, $question, $user);

// Answers
$ansStmt = $pdo->prepare('
  SELECT a.*, u.name AS answerer_name, u.profile_picture AS answerer_picture, u.headline AS answerer_headline, u.role AS answerer_role,
         (SELECT COUNT(*) FROM answer_votes av WHERE av.answer_id = a.id) AS vote_count,
         ' . ($user ? 'EXISTS(SELECT 1 FROM answer_votes av WHERE av.answer_id = a.id AND av.user_id = ' . (int)$user['id'] . ')' : '0') . ' AS voted_by_me
  FROM answers a
  JOIN users u ON u.id = a.user_id
  JOIN posts p ON p.id = a.question_post_id
  WHERE a.question_post_id = ?
  ORDER BY (a.id = p.accepted_answer_id) DESC, a.created_at ASC
');
$ansStmt->execute([$id]);
$answers = $ansStmt->fetchAll();

// Structured data
['title' => $pageTitle, 'description' => $pageDescription, 'canonical' => $canonicalUrl, 'og_type' => $ogType, 'og_image' => $ogImage, 'robots' => $robots]
    = post_page_meta($question, 'question.php', 'Question', 'A question on Koodbook.');
$answerEntities = [];
$acceptedAnswerEntity = null;
foreach ($answers as $answer) {
    $answerEntity = [
        '@type' => 'Answer',
        'text' => mb_strimwidth(trim(strip_tags(render_markdown($answer['body']))), 0, 5000, '…'),
        'dateCreated' => date('c', strtotime($answer['created_at'])),
        'author' => ['@type' => 'Person', 'name' => $answer['answerer_name']],
    ];
    $answerEntities[] = $answerEntity;
    if ((int)($question['accepted_answer_id'] ?? 0) === (int)$answer['id']) $acceptedAnswerEntity = $answerEntity;
}
$jsonLd = [
    '@context' => 'https://schema.org',
    '@type' => 'QAPage',
    'mainEntity' => [
        '@type' => 'Question',
        'name' => $question['title'],
        'text' => mb_strimwidth(trim(strip_tags(render_markdown($question['content']))), 0, 5000, '…'),
        'dateCreated' => date('c', strtotime($question['created_at'])),
        'author' => ['@type' => 'Person', 'name' => $question['author_name']],
        'answerCount' => count($answers),
        'suggestedAnswer' => $answerEntities,
    ],
];
if ($acceptedAnswerEntity) {
    $jsonLd['mainEntity']['acceptedAnswer'] = $acceptedAnswerEntity;
}

require __DIR__ . '/includes/header.php';
?>
<div class="narrow">
<?php post_breadcrumb($question, 'questions.php', 'Questions'); ?>
<article class="card post">
    <div class="post-head">
        <a class="author" href="<?= e(url('profile.php?id=' . $question['user_id'])) ?>">
            <?= avatar_html($question['author_picture'], $question['author_name']) ?>
            <span>
                <strong><?= user_name($question['author_name'], $question['author_role'] ?? null) ?></strong>
                <?php if (!empty($question['author_headline'])): ?><small class="author-headline"><?= e($question['author_headline']) ?></small><?php endif; ?>
                <small><?= e(time_ago($question['created_at'])) ?></small>
            </span>
        </a>
        <div class="post-head-right">
            <?php if (!empty($question['is_pinned'])) pinned_badge('', 'Pinned', 'Pinned for everyone by an admin'); ?>
            <span class="type-pill type-question">Question</span>
            <?php visibility_pill($question); ?>
            <?php if ($user): ?>
                <?php post_options_menu($question, $user, 'question.php?id=' . $id, 'Delete this question permanently?'); ?>
            <?php endif; ?>
        </div>
    </div>

    <h2><?= e($question['title']) ?></h2>

    <div class="qa-status <?= (int)$question['answer_count'] > 0 ? 'has-answers' : '' ?><?= !empty($question['accepted_answer_id']) ? ' is-accepted' : '' ?>">
        <?= (int)$question['answer_count'] ?> answer<?= (int)$question['answer_count'] === 1 ? '' : 's' ?><?= !empty($question['accepted_answer_id']) ? ' · solved' : '' ?>
    </div>

    <div class="post-content"><?= render_markdown($question['content']) ?></div>

    <?php if (!empty($question['code_content'])): ?>
        <div class="code-block" data-code>
            <div class="code-block-head"><span><?= e($question['programming_language'] ?: 'Code') ?></span><button type="button" class="copy-btn" data-copy>Copy</button></div>
            <pre><code class="language-<?= e(code_language_class($question['programming_language'] ?? null)) ?>"><?= e($question['code_content']) ?></code></pre>
        </div>
    <?php endif; ?>

    <?php render_post_gallery($question, 'Question image'); ?>

    <?php if (!empty($question['tags'])): ?>
        <div class="tag-row">
            <?php foreach ($question['tags'] as $tag): ?>
                <a class="tag-chip" href="<?= e(url('questions.php?tag=' . urlencode($tag['slug']))) ?>">#<?= e($tag['name']) ?></a>
            <?php endforeach; ?>
            <?php if (!empty($question['programming_language'])): ?>
                <span class="tag-chip tag-chip-language"><?= icon('code') ?> <?= e($question['programming_language']) ?></span>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <div class="post-stats"><span><?= (int)$question['like_count'] ?> likes</span><span><?= (int)$question['comment_count'] ?> comments</span></div>

    <div class="post-actions">
        <?php if ($user): ?>
        <form action="<?= e(url('toggle_like.php')) ?>" method="post">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="post_id" value="<?= $id ?>">
            <input type="hidden" name="return_to" value="<?= e('question.php?id=' . $id) ?>">
            <button class="action-button <?= $question['liked_by_me'] ? 'is-liked' : '' ?>" type="submit"><?= icon('heart') ?> <?= $question['liked_by_me'] ? 'Liked' : 'Like' ?></button>
        </form>
        <form action="<?= e(url('toggle_bookmark.php')) ?>" method="post">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="post_id" value="<?= $id ?>">
            <input type="hidden" name="return_to" value="<?= e('question.php?id=' . $id) ?>">
            <button class="action-button <?= $question['bookmarked_by_me'] ? 'is-bookmarked' : '' ?>" type="submit"><?= icon('bookmark') ?> <?= $question['bookmarked_by_me'] ? 'Saved' : 'Save' ?></button>
        </form>
        <?php else: ?>
        <a class="action-button" href="<?= e(url('login.php')) ?>"><?= icon('heart') ?> Like</a>
        <a class="action-button" href="<?= e(url('login.php')) ?>"><?= icon('bookmark') ?> Save</a>
        <?php endif; ?>
        <a class="action-button" href="#answer-form"><?= icon('reply') ?> Answer</a>
        <button type="button" class="action-button" data-share="<?= e(url('question.php?id=' . $id)) ?>"><?= icon('share') ?> Share</button>

    </div>
</article>

<!-- Answers section -->
<section style="margin-top: 24px;">
    <h2 style="margin:0 0 16px;">Answers (<?= (int)$question['answer_count'] ?>)</h2>

    <?php if ($answers): ?>
        <?php foreach ($answers as $ans): ?>
            <div class="card" style="margin-bottom: 16px;" id="answer-<?= (int)$ans['id'] ?>">
                <div style="display:flex;gap:12px;align-items:flex-start;">
                    <?= avatar_html($ans['answerer_picture'], $ans['answerer_name'], 'avatar avatar-small') ?>
                    <div style="flex:1;">
                        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px;flex-wrap:wrap;gap:8px;">
                            <div><strong><?= user_name($ans['answerer_name'], $ans['answerer_role'] ?? null) ?></strong><?php author_badge((int)$ans['user_id'], (int)$question['user_id']); ?><?php if (!empty($ans['answerer_headline'])): ?> <small style="color:var(--muted);font-weight:400;"><?= e($ans['answerer_headline']) ?></small><?php endif; ?></div>
                            <small><?= e(time_ago($ans['created_at'])) ?></small>
                        </div>
                        <div style="white-space:pre-wrap;overflow-wrap:anywhere;line-height:1.55;"><?= mention_links($ans['body']) ?></div>
                        <div style="display:flex;gap:8px;margin-top:12px;padding-top:10px;border-top:1px solid var(--border-light);flex-wrap:wrap;align-items:center;">
                            <?php if ($user): ?>
                            <form action="<?= e(url('vote_answer.php')) ?>" method="post">
                                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                <input type="hidden" name="answer_id" value="<?= (int)$ans['id'] ?>">
                                <input type="hidden" name="return_to" value="<?= e('question.php?id=' . $id) ?>">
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
                            <?php if ((int)$user['id'] === (int)$question['user_id'] && (int)$question['accepted_answer_id'] !== (int)$ans['id']): ?>
                            <form action="<?= e(url('accept_answer.php')) ?>" method="post">
                                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                <input type="hidden" name="answer_id" value="<?= (int)$ans['id'] ?>">
                                <input type="hidden" name="question_id" value="<?= $id ?>">
                                <button class="button button-small" type="submit"><?= icon('check') ?> Accept</button>
                            </form>
                            <?php elseif ((int)$user['id'] === (int)$question['user_id'] && (int)$question['accepted_answer_id'] === (int)$ans['id']): ?>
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
                            <a class="more-link" href="<?= e(report_url('answer', (int)$ans['id'], 'question.php?id=' . $id . '#answer-' . (int)$ans['id'])) ?>">Report</a>
                            <?php endif; ?>
                            <?php if ((int)$question['accepted_answer_id'] === (int)$ans['id']): ?>
                                <span class="qa-status is-accepted"><?= icon('check') ?> Accepted Answer</span>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>
        <?php endforeach; ?>
    <?php else: ?>
        <div class="card empty-state">No answers yet. Be the first to help!</div>
    <?php endif; ?>

    <!-- Submit answer form -->
    <?php if ($user): ?>
    <form class="card" id="answer-form" action="<?= e(url('submit_answer.php')) ?>" method="post" data-draft-key="answer-new-<?= (int)$id ?>" style="margin-top:20px;padding:20px;">
        <h3 style="margin:0 0 16px;">Your Answer</h3>
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="question_id" value="<?= $id ?>">
        <textarea name="body" required maxlength="20000" placeholder="Write your answer... Explain your solution, include code if relevant." style="width:100%;min-height:120px;padding:12px;border:1px solid var(--border);background:var(--ivory);border-radius:8px;font:inherit;resize:vertical;" data-mention-input></textarea>
        <button class="button" type="submit" style="margin-top:12px;">Submit Answer</button>
    </form>
    <?php endif; ?>
</section>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>