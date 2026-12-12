<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/functions.php';
$user = require_login();
$pageTitle = 'Ask a Question';
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    if (!rate_limit_attempt($pdo, 'post', 12, 3600, 'user:' . $user['id'])) {
        $error = rate_limit_message('posting');
    } else {
    $title = trim((string)($_POST['title'] ?? ''));
    $content = trim((string)($_POST['content'] ?? ''));
    $programmingLanguage = trim((string)($_POST['programming_language'] ?? ''));
    $codeContent = trim((string)($_POST['code_content'] ?? ''));
    $tags = trim((string)($_POST['tags'] ?? ''));
    $visibility = normalise_visibility($_POST['visibility'] ?? 'public');
    if (has_styled_text($title) || has_styled_text($content) || has_styled_text($tags) || has_styled_text($programmingLanguage)) { $error = STYLED_TEXT_MESSAGE; }
    elseif ($title === '' || mb_strlen($title) > 160) { $error = 'Title required (max 160 chars).'; }
    elseif ($content === '' || mb_strlen($content) > 10000) { $error = 'Details required (max 10,000 chars).'; }
    elseif ($programmingLanguage === '' || mb_strlen($programmingLanguage) > 50) { $error = 'Programming language required.'; }
    else {
        try {
            $imagePaths = upload_images('images');
            $stmt = $pdo->prepare('INSERT INTO posts (user_id, post_type, title, content, programming_language, code_content, image, visibility) VALUES (?, "question", ?, ?, ?, ?, ?, ?)');
            $stmt->execute([$user['id'], $title, $content, $programmingLanguage, $codeContent ?: null, $imagePaths[0] ?? null, $visibility]);
            $postId = (int)$pdo->lastInsertId();
            save_post_images($pdo, $postId, $imagePaths);
            if ($tags !== '') sync_post_tags($pdo, $postId, $tags);
            flash('Your question has been posted.');
            redirect('question.php?id=' . $postId);
        } catch (Throwable $e) { $error = $e instanceof RuntimeException ? $e->getMessage() : 'Could not post question.'; }
    }
    }
}
$categories = $pdo->query('SELECT id, category_name FROM categories ORDER BY category_name')->fetchAll();
require __DIR__ . '/includes/header.php';
?>
<div class="narrow">
<?php feed_back_link(); ?>
<form class="card auth-card" method="post" enctype="multipart/form-data" data-draft-key="question-new">
    <h1>Ask a Question</h1>
    <?php if ($error): ?><div class="alert error"><?= e($error) ?></div><?php endif; ?>
    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
    <label>Question title<input name="title" maxlength="160" required value="<?= e($_POST['title'] ?? '') ?>" placeholder="Be specific: what are you trying to achieve?"></label>
    <label>Detailed description<textarea name="content" maxlength="10000" required placeholder="Explain the problem, what you've tried, error messages, and environment details..." data-mention-input><?= e($_POST['content'] ?? '') ?></textarea></label>
    <label>Programming language<input name="programming_language" maxlength="50" required value="<?= e($_POST['programming_language'] ?? '') ?>" placeholder="e.g., PHP, JavaScript, Python, SQL"></label>
    <label>Relevant code (optional)<textarea name="code_content" maxlength="20000" placeholder="Paste code snippet if relevant..."><?= e($_POST['code_content'] ?? '') ?></textarea></label>
    <label>Tags (comma-separated)<input name="tags" maxlength="500" value="<?= e($_POST['tags'] ?? '') ?>" placeholder="php, laravel, mysql, database"></label>
    <label>Visibility<select name="visibility"><?php visibility_options(normalise_visibility($_POST['visibility'] ?? 'public')); ?></select></label>
    <?php image_upload_field('Images (optional)'); ?>
    <button class="button full" type="submit">Post Question</button>
</form>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>