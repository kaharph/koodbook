<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/functions.php';
$user = require_login();
$pageTitle = 'Getting started';

// Same contribution-weighted ranking the feed sidebar uses, just longer.
$suggested = suggested_developers($pdo, $user, 6);

$popularTags = $pdo->query('SELECT t.name, t.slug, COUNT(pt.post_id) AS cnt FROM tags t JOIN post_tags pt ON pt.tag_id = t.id GROUP BY t.id ORDER BY cnt DESC LIMIT 10')->fetchAll();

$unansweredStmt = $pdo->prepare("\n    SELECT p.id, p.title, p.created_at, u.name AS author_name\n    FROM posts p JOIN users u ON u.id = p.user_id\n    WHERE p.post_type = 'question' AND p.visibility = 'public'\n      AND NOT EXISTS (SELECT 1 FROM answers a WHERE a.question_post_id = p.id)\n    ORDER BY p.created_at DESC LIMIT 5");
$unansweredStmt->execute();
$unanswered = $unansweredStmt->fetchAll();

$myPosts = (int)$pdo->query('SELECT COUNT(*) FROM posts WHERE user_id = ' . (int)$user['id'])->fetchColumn();
$myFollowing = (int)$pdo->query('SELECT COUNT(*) FROM follows WHERE follower_id = ' . (int)$user['id'])->fetchColumn();
$myAnswers = (int)$pdo->query('SELECT COUNT(*) FROM answers WHERE user_id = ' . (int)$user['id'])->fetchColumn();
$profileReady = (trim((string)($user['headline'] ?? '')) !== '' || trim((string)($user['bio'] ?? '')) !== '') && !empty($user['profile_picture']);
$steps = [
    ['label' => 'Set up your profile', 'done' => $profileReady, 'url' => 'profile_setup.php'],
    ['label' => 'Follow a developer', 'done' => $myFollowing > 0, 'url' => 'developers.php'],
    ['label' => 'Publish your first post', 'done' => $myPosts > 0, 'url' => 'index.php'],
    ['label' => 'Answer a question', 'done' => $myAnswers > 0, 'url' => 'questions.php?filter=unanswered'],
];
require __DIR__ . '/includes/header.php';
?>
<div class="narrow">
    <div class="feed-heading"><h2>Welcome to Koodbook</h2><span><?= count(array_filter($steps, fn($s) => $s['done'])) ?>/<?= count($steps) ?> complete</span></div>

    <div class="card" style="padding:18px;margin-bottom:18px;">
        <h3 style="margin-top:0;">Your first steps</h3>
        <div class="onboarding-checklist">
            <?php foreach ($steps as $step): ?>
                <a class="onboarding-step <?= $step['done'] ? 'is-done' : '' ?>" href="<?= e(url($step['url'])) ?>">
                    <span class="onboarding-check" aria-hidden="true"><?= $step['done'] ? '✓' : '' ?></span>
                    <span><?= e($step['label']) ?></span>
                </a>
            <?php endforeach; ?>
        </div>
    </div>

    <div class="card" style="padding:18px;margin-bottom:18px;">
        <h3 style="margin-top:0;">Developers to follow</h3>
        <?php if (!$suggested): ?><p class="muted">You’re already following everyone here.</p><?php endif; ?>
        <?php foreach ($suggested as $dev): ?>
            <div class="onboarding-person">
                <a href="<?= e(url('profile.php?id=' . $dev['id'])) ?>"><?= avatar_html($dev['profile_picture'], $dev['name'], 'avatar avatar-small') ?></a>
                <div style="flex:1;min-width:0;">
                    <a class="title-link" href="<?= e(url('profile.php?id=' . $dev['id'])) ?>"><strong><?= user_name($dev['name'], $dev['role'] ?? null) ?></strong></a>
                    <?php if (!empty($dev['headline'])): ?><small class="muted" style="display:block;"><?= e($dev['headline']) ?></small><?php endif; ?>
                    <small class="muted"><?= (int)$dev['followers_count'] ?> followers · <?= (int)$dev['posts_count'] ?> posts</small>
                </div>
                <form action="<?= e(url('follow.php')) ?>" method="post">
                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="user_id" value="<?= (int)$dev['id'] ?>">
                    <input type="hidden" name="return_to" value="onboarding.php">
                    <button class="button button-small" type="submit">Follow</button>
                </form>
            </div>
        <?php endforeach; ?>
    </div>

    <div class="card" style="padding:18px;margin-bottom:18px;">
        <h3 style="margin-top:0;">Popular tags</h3>
        <div class="tag-cloud">
            <?php foreach ($popularTags as $tag): ?><a class="tag-chip" href="<?= e(url('index.php?tag=' . urlencode($tag['slug']))) ?>">#<?= e($tag['name']) ?></a><?php endforeach; ?>
        </div>
    </div>

    <div class="card" style="padding:18px;">
        <h3 style="margin-top:0;">Unanswered questions</h3>
        <?php if (!$unanswered): ?><p class="muted">No unanswered questions right now.</p><?php endif; ?>
        <?php foreach ($unanswered as $question): ?>
            <div style="padding:8px 0;border-bottom:1px solid var(--border-light);">
                <a class="title-link" href="<?= e(url('question.php?id=' . $question['id'])) ?>"><strong><?= e($question['title']) ?></strong></a>
                <div class="muted" style="font-size:12px;">Asked by <?= e($question['author_name']) ?> · <?= e(time_ago($question['created_at'])) ?></div>
            </div>
        <?php endforeach; ?>
        <p style="margin:12px 0 0;"><a class="more-link" href="<?= e(url('questions.php?filter=unanswered')) ?>">Browse all unanswered questions →</a></p>
    </div>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>
