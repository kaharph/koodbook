<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/functions.php';

$user = require_login();
$id = (int)($_GET['id'] ?? $_POST['post_id'] ?? 0);
$post = require_post_owner($pdo, $id, (int)$user['id']);

$categories = $pdo->query('SELECT id, category_name FROM categories ORDER BY category_name')->fetchAll();
$existingTags = post_tags_string($pdo, $id);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $title = trim((string)($_POST['title'] ?? ''));
    $content = trim((string)($_POST['content'] ?? ''));
    $postType = trim((string)($_POST['post_type'] ?? 'discussion'));
    $categoryId = (int)($_POST['category_id'] ?? 0) ?: null;
    $programmingLanguage = trim((string)($_POST['programming_language'] ?? ''));
    $codeContent = trim((string)($_POST['code_content'] ?? ''));
    $repositoryUrl = validate_url($_POST['repository_url'] ?? '');
    $demoUrl = validate_url($_POST['demo_url'] ?? '');
    $tags = trim((string)($_POST['tags'] ?? ''));

    $allowedTypes = ['discussion', 'question', 'snippet', 'project'];
    if (!in_array($postType, $allowedTypes, true)) $postType = 'discussion';

    // Validate
    $err = '';
    switch ($postType) {
        case 'question':
            if ($title === '' || mb_strlen($title) > 160) $err = 'Question title required (max 160).';
            elseif ($content === '' || mb_strlen($content) > 10000) $err = 'Details required (max 10,000).';
            break;
        case 'snippet':
            if ($title === '' || mb_strlen($title) > 160) $err = 'Snippet title required (max 160).';
            elseif ($codeContent === '' || mb_strlen($codeContent) > 20000) $err = 'Code content required (max 20,000).';
            elseif ($programmingLanguage === '' || mb_strlen($programmingLanguage) > 50) $err = 'Programming language required.';
            break;
        case 'project':
            if ($title === '' || mb_strlen($title) > 160) $err = 'Project title required (max 160).';
            elseif ($content === '' || mb_strlen($content) > 10000) $err = 'Description required (max 10,000).';
            break;
        default:
            if ($content === '' || mb_strlen($content) > 10000) $err = 'Content required (max 10,000).';
            elseif (mb_strlen($title) > 160) $err = 'Title too long (max 160).';
    }
    if ($err) { flash($err, 'error'); redirect('edit_post.php?id=' . $id); }

    if ($categoryId !== null) {
        $cat = $pdo->prepare('SELECT id FROM categories WHERE id = ?');
        $cat->execute([$categoryId]);
        if (!$cat->fetchColumn()) $categoryId = null;
    }

    try {
        $newImage = upload_image('image');
        $image = $newImage ?: $post['image'];
        $visibility = normalise_visibility($_POST['visibility'] ?? ($post['visibility'] ?? 'public'));

        // Build UPDATE
        $fields = ['title = ?', 'content = ?', 'category_id = ?', 'post_type = ?', 'image = ?', 'visibility = ?'];
        $vals = [$title !== '' ? $title : null, $content, $categoryId, $postType, $image, $visibility];

        // Handle type-specific fields
        if ($postType === 'snippet') {
            $fields[] = 'programming_language = ?';
            $fields[] = 'code_content = ?';
            $vals[] = $programmingLanguage;
            $vals[] = $codeContent;
        } else {
            $fields[] = 'programming_language = ?';
            $fields[] = 'code_content = ?';
            $vals[] = null;
            $vals[] = null;
        }
        if ($postType === 'project') {
            $fields[] = 'repository_url = ?';
            $fields[] = 'demo_url = ?';
            $vals[] = $repositoryUrl;
            $vals[] = $demoUrl;
        } else {
            $fields[] = 'repository_url = ?';
            $fields[] = 'demo_url = ?';
            $vals[] = null;
            $vals[] = null;
        }

        $vals[] = $id;
        $vals[] = $user['id'];

        $update = $pdo->prepare('UPDATE posts SET ' . implode(', ', $fields) . ' WHERE id = ? AND user_id = ?');
        $update->execute($vals);

        // Sync tags
        sync_post_tags($pdo, $id, $tags);

        flash('Post updated.');
        redirect('post.php?id=' . $id);
    } catch (RuntimeException $e) {
        flash($e->getMessage(), 'error');
        redirect('edit_post.php?id=' . $id);
    }
}

$pageTitle = 'Edit ' . ucfirst($post['post_type']);
require __DIR__ . '/includes/header.php';
?>
<div class="narrow">
<?php feed_back_link(); ?>
<form class="card auth-card" method="post" enctype="multipart/form-data" data-draft-key="post-edit-<?= (int)$id ?>">
    <h1>Edit post</h1>
    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
    <input type="hidden" name="post_id" value="<?= $id ?>">

    <label>Title<input name="title" maxlength="160" value="<?= e($post['title'] ?? '') ?>"></label>
    <label>Content<textarea name="content" maxlength="10000" required data-mention-input><?= e($post['content']) ?></textarea></label>

    <label>Post type
        <select name="post_type">
            <option value="discussion" <?= $post['post_type'] === 'discussion' ? 'selected' : '' ?>>Discussion</option>
            <option value="question" <?= $post['post_type'] === 'question' ? 'selected' : '' ?>>Question</option>
            <option value="snippet" <?= $post['post_type'] === 'snippet' ? 'selected' : '' ?>>Code Snippet</option>
            <option value="project" <?= $post['post_type'] === 'project' ? 'selected' : '' ?>>Project Showcase</option>
        </select>
    </label>

    <label>Category
        <select name="category_id"><option value="">General</option>
            <?php foreach ($categories as $cat): ?>
                <option value="<?= (int)$cat['id'] ?>" <?= (int)$post['category_id'] === (int)$cat['id'] ? 'selected' : '' ?>><?= e($cat['category_name']) ?></option>
            <?php endforeach; ?>
        </select>
    </label>

    <!-- Snippet-specific fields -->
    <div class="field-group" data-for-type="snippet" <?= $post['post_type'] === 'snippet' ? '' : 'hidden' ?>>
        <label>Programming language<input name="programming_language" maxlength="50" value="<?= e($post['programming_language'] ?? '') ?>" placeholder="e.g., PHP, JavaScript, Python"></label>
        <label>Code content<textarea name="code_content" maxlength="20000"><?= e($post['code_content'] ?? '') ?></textarea></label>
    </div>

    <!-- Project-specific fields -->
    <div class="field-group" data-for-type="project" <?= $post['post_type'] === 'project' ? '' : 'hidden' ?>>
        <label>Repository URL<input name="repository_url" maxlength="255" value="<?= e($post['repository_url'] ?? '') ?>" placeholder="https://github.com/..."></label>
        <label>Live demo URL<input name="demo_url" maxlength="255" value="<?= e($post['demo_url'] ?? '') ?>" placeholder="https://..."></label>
    </div>

    <label>Tags (comma-separated)<input name="tags" maxlength="500" value="<?= e($existingTags) ?>" placeholder="php, laravel, mysql"></label>

    <label>Visibility<select name="visibility"><?php visibility_options($post['visibility'] ?? 'public'); ?></select></label>

    <?php $currentImages = post_image_paths($pdo, $post); ?>
    <?php if ($currentImages): ?><p>Current images<?= count($currentImages) > 1 ? ' (replacing the cover image keeps the rest)' : '' ?></p>
        <?php render_post_gallery(['image' => null, 'images' => $currentImages], 'Current post image'); ?>
    <?php endif; ?>
    <label>Replace cover image (optional)<input type="file" name="image" accept="image/jpeg,image/png,image/webp,image/gif"></label>

    <div class="form-actions">
        <a class="button button-secondary" href="<?= e(url('post.php?id=' . $id)) ?>">Cancel</a>
        <button class="button" type="submit">Save changes</button>
    </div>
</form>
</div>
<?php $editPostScript = __DIR__ . '/assets/edit-post.js'; ?>
<script src="<?= e(url('assets/edit-post.js')) ?>?v=<?= e(is_file($editPostScript) ? (string)filemtime($editPostScript) : '1') ?>" defer></script>
<?php require __DIR__ . '/includes/footer.php'; ?>