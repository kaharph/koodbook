<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/functions.php';
$user = require_login();
$pageTitle = 'Showcase Project';
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    if (!rate_limit_attempt($pdo, 'post', 12, 3600, 'user:' . $user['id'])) {
        $error = rate_limit_message('posting');
    } else {
    $title = trim((string)($_POST['title'] ?? ''));
    $content = trim((string)($_POST['content'] ?? ''));
    $repositoryUrl = validate_url($_POST['repository_url'] ?? '');
    $demoUrl = validate_url($_POST['demo_url'] ?? '');
    $tags = trim((string)($_POST['tags'] ?? ''));
    $visibility = normalise_visibility($_POST['visibility'] ?? 'public');
    if (has_styled_text($title) || has_styled_text($content) || has_styled_text($tags)) { $error = STYLED_TEXT_MESSAGE; }
    elseif ($title === '' || mb_strlen($title) > 160) { $error = 'Project title required (max 160 chars).'; }
    elseif ($content === '' || mb_strlen($content) > 10000) { $error = 'Description required (max 10,000 chars).'; }
    else {
        try {
            $imagePaths = upload_images('images');
            $stmt = $pdo->prepare('INSERT INTO posts (user_id, post_type, title, content, repository_url, demo_url, image, visibility) VALUES (?, "project", ?, ?, ?, ?, ?, ?)');
            $stmt->execute([$user['id'], $title, $content, $repositoryUrl, $demoUrl, $imagePaths[0] ?? null, $visibility]);
            $postId = (int)$pdo->lastInsertId();
            save_post_images($pdo, $postId, $imagePaths);
            if ($tags !== '') sync_post_tags($pdo, $postId, $tags);
            flash('Your project has been showcased.');
            redirect('project.php?id=' . $postId);
        } catch (Throwable $e) { $error = $e instanceof RuntimeException ? $e->getMessage() : 'Could not create project.'; }
    }
    }
}
require __DIR__ . '/includes/header.php';
?>
<div class="narrow">
<?php feed_back_link(); ?>
<form class="card auth-card" method="post" enctype="multipart/form-data" data-draft-key="project-new">
    <h1>Showcase Your Project</h1>
    <?php if ($error): ?><div class="alert error"><?= e($error) ?></div><?php endif; ?>
    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
    <label>Project title<input name="title" maxlength="160" required value="<?= e($_POST['title'] ?? '') ?>" placeholder="e.g., Laravel REST API Starter Kit"></label>
    <label>Description<textarea name="content" maxlength="10000" required placeholder="Describe your project, its purpose, tech stack, and features..." data-mention-input><?= e($_POST['content'] ?? '') ?></textarea></label>
    <label>Repository URL<input name="repository_url" maxlength="255" value="<?= e($_POST['repository_url'] ?? '') ?>" placeholder="https://github.com/username/repo"></label>
    <label>Live demo URL<input name="demo_url" maxlength="255" value="<?= e($_POST['demo_url'] ?? '') ?>" placeholder="https://your-demo.com"></label>
    <label>Tags (comma-separated)<input name="tags" maxlength="500" value="<?= e($_POST['tags'] ?? '') ?>" placeholder="laravel, php, api, rest, mysql"></label>
    <label>Visibility<select name="visibility"><?php visibility_options(normalise_visibility($_POST['visibility'] ?? 'public')); ?></select></label>
    <?php image_upload_field('Screenshots (optional)'); ?>
    <button class="button full" type="submit">Showcase Project</button>
</form>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>