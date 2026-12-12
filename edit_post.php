<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/functions.php';

$user = require_login();
$id = (int)($_GET['id'] ?? $_POST['post_id'] ?? 0);
$post = require_post_owner($pdo, $id, (int)$user['id']);

$categories = $pdo->query('SELECT id, category_name FROM categories ORDER BY category_name')->fetchAll();
$existingTags = post_tags_string($pdo, $id);
$existingPollOptions = [];
$existingPollEndsAt = $post['poll_ends_at'] ?? '';
if ($post['post_type'] === 'poll') {
    $poStmt = $pdo->prepare('SELECT option_text, image_path FROM poll_options WHERE post_id = ? ORDER BY position ASC, id ASC');
    $poStmt->execute([$id]);
    $existingPollOptions = $poStmt->fetchAll();
}
// Pad to at least 2 rows for editing
while (count($existingPollOptions) < 2) $existingPollOptions[] = ['option_text' => '', 'image_path' => null];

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
    $rawPollOptions = (array)($_POST['poll_option'] ?? []);
    $pollOptions = array_values(array_filter(array_map(
        static fn($option): string => trim((string)$option),
        $rawPollOptions
    ), static fn(string $option): bool => $option !== ''));
    $pollEndsRaw = trim((string)($_POST['poll_ends_at'] ?? ''));

    $allowedTypes = ['discussion', 'question', 'snippet', 'project', 'poll'];
    if (!in_array($postType, $allowedTypes, true)) $postType = 'discussion';

    // Styled Unicode letters are refused here too, so an edit cannot add them.
    if (styled_text_field([
        'title' => $title,
        'content' => $content,
        'tags' => $tags,
        'programming_language' => $programmingLanguage,
        'poll_option' => $rawPollOptions,
    ]) !== null) {
        flash(STYLED_TEXT_MESSAGE, 'error');
        redirect('edit_post.php?id=' . $id);
    }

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
        case 'poll':
            if ($title === '' || mb_strlen($title) > 160) $err = 'A poll needs a question (max 160).';
            elseif (mb_strlen($content) > 10000) $err = 'Poll details too long (max 10,000).';
            elseif (count($pollOptions) < 2 || count($pollOptions) > 6) $err = 'A poll needs between 2 and 6 options.';
            else {
                foreach ($pollOptions as $pollOption) {
                    if (mb_strlen($pollOption) > 120) { $err = 'Poll options can be at most 120 characters.'; break; }
                }
                if ($err === '' && count(array_unique($pollOptions)) !== count($pollOptions)) $err = 'Poll options have to be different from each other.';
                if ($err === '' && $pollEndsRaw !== '') {
                    $pollEndsTime = strtotime($pollEndsRaw . ' 23:59:59');
                    if ($pollEndsTime === false) $err = 'That poll end date is not valid.';
                    elseif ($pollEndsTime <= time()) $err = 'A poll has to end in the future.';
                }
            }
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
        if ($postType === 'poll') {
            $pollEndsAt = $pollEndsRaw !== '' ? date('Y-m-d H:i:s', strtotime($pollEndsRaw . ' 23:59:59')) : null;
            $fields[] = 'poll_ends_at = ?';
            $vals[] = $pollEndsAt;
        } else {
            $fields[] = 'poll_ends_at = ?';
            $vals[] = null;
        }

        $vals[] = $id;
        $vals[] = $user['id'];

        $update = $pdo->prepare('UPDATE posts SET ' . implode(', ', $fields) . ' WHERE id = ? AND user_id = ?');
        $update->execute($vals);

        // Sync tags
        sync_post_tags($pdo, $id, $tags);

        // Replace poll options when editing a poll, but only while no votes
        // exist, so existing votes are not orphaned.
        $pollOptionsLocked = false;
        if ($postType === 'poll' && count($pollOptions) >= 2) {
            $storedStmt = $pdo->prepare('SELECT option_text, image_path FROM poll_options WHERE post_id = ? ORDER BY position ASC, id ASC');
            $storedStmt->execute([$id]);
            $storedOptions = $storedStmt->fetchAll();
            $storedImages = array_column($storedOptions, 'image_path');
            // A new picture is checked before any file is stored; a kept one
            // has to be a path this poll already owns.
            $pollOptionFiles = uploaded_files_keyed('poll_option_image');
            $pollOptionExtensions = validate_poll_option_images($rawPollOptions, $pollOptionFiles);
            $submittedImages = (array)($_POST['poll_option_image_existing'] ?? []);
            $wantedTexts = [];
            $wantedImages = [];
            $wantedImagesByIndex = [];
            foreach ($rawPollOptions as $index => $rawPollOption) {
                $rawPollOption = trim((string)$rawPollOption);
                if ($rawPollOption === '') continue;
                $kept = (string)($submittedImages[$index] ?? '');
                $wantedTexts[] = $rawPollOption;
                $wantedImagesByIndex[$index] = isset($pollOptionFiles[$index])
                    ? null
                    : (in_array($kept, $storedImages, true) ? $kept : null);
                $wantedImages[] = $wantedImagesByIndex[$index];
            }
            $vcStmt = $pdo->prepare('SELECT COUNT(*) FROM poll_votes WHERE post_id = ?');
            $vcStmt->execute([$id]);
            $hasVotes = (int)$vcStmt->fetchColumn() > 0;
            if ($hasVotes) {
                // Detect whether the user actually tried to change the options.
                $storedTexts = array_map('strval', array_column($storedOptions, 'option_text'));
                if ($storedTexts !== $wantedTexts || $storedImages !== $wantedImages) {
                    $pollOptionsLocked = true;
                }
            } else {
                $uploadedImages = store_poll_option_images($pollOptionFiles, $pollOptionExtensions);
                $pdo->prepare('DELETE FROM poll_options WHERE post_id = ?')->execute([$id]);
                $optionStmt = $pdo->prepare('INSERT INTO poll_options (post_id, option_text, position, image_path) VALUES (?, ?, ?, ?)');
                $position = 0;
                foreach ($rawPollOptions as $index => $rawPollOption) {
                    $rawPollOption = trim((string)$rawPollOption);
                    if ($rawPollOption === '') continue;
                    $optionStmt->execute([$id, $rawPollOption, $position++, $uploadedImages[$index] ?? $wantedImagesByIndex[$index] ?? null]);
                }
            }
        }

        if ($pollOptionsLocked) {
            flash('Post updated, but poll options cannot be changed after voting, so the original options were kept.', 'error');
        } else {
            flash('Post updated.');
        }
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
    <label>Content<textarea name="content" maxlength="10000" data-mention-input <?= $post['post_type'] === 'poll' || $post['post_type'] === 'snippet' ? '' : 'required' ?>><?= e($post['content']) ?></textarea></label>

    <label>Post type
        <select name="post_type">
            <option value="discussion" <?= $post['post_type'] === 'discussion' ? 'selected' : '' ?>>Discussion</option>
            <option value="question" <?= $post['post_type'] === 'question' ? 'selected' : '' ?>>Question</option>
            <option value="snippet" <?= $post['post_type'] === 'snippet' ? 'selected' : '' ?>>Code Snippet</option>
            <option value="project" <?= $post['post_type'] === 'project' ? 'selected' : '' ?>>Project Showcase</option>
            <option value="poll" <?= $post['post_type'] === 'poll' ? 'selected' : '' ?>>Poll</option>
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

    <!-- Poll-specific fields -->
    <div class="field-group" data-for-type="poll" <?= $post['post_type'] === 'poll' ? '' : 'hidden' ?>>
        <div class="poll-editor" data-poll-editor>
            <span class="composer-field-label">Poll options</span>
            <div class="poll-option-list" data-poll-options>
                <?php foreach ($existingPollOptions as $pollIndex => $pollOption): ?>
                    <?php $optionImage = (string)($pollOption['image_path'] ?? ''); ?>
                    <div class="poll-option-input">
                        <input type="text" name="poll_option[]" maxlength="120" value="<?= e($pollOption['option_text']) ?>" placeholder="Option <?= $pollIndex + 1 ?>" aria-label="Poll option <?= $pollIndex + 1 ?>">
                        <input type="hidden" name="poll_option_image_existing[]" value="<?= e($optionImage) ?>">
                        <label class="poll-option-photo" title="Add or replace the image of this option">
                            <?= icon('image') ?>
                            <span class="sr-only">Image for poll option <?= $pollIndex + 1 ?></span>
                            <input type="file" name="poll_option_image[]" accept="image/jpeg,image/png,image/webp,image/gif" data-poll-image data-editor-preview="1">
                            <img class="poll-option-photo-preview" data-poll-image-preview src="<?= $optionImage !== '' ? e(url($optionImage)) : '' ?>" alt="" <?= $optionImage !== '' ? '' : 'hidden' ?>>
                        </label>
                        <button class="poll-option-remove poll-option-clear" type="button" data-poll-image-clear aria-label="Remove option image" title="Remove option image" <?= $optionImage !== '' ? '' : 'hidden' ?>><?= icon('close') ?></button>
                        <button class="poll-option-remove" type="button" data-poll-remove aria-label="Remove option" title="Remove option" hidden><?= icon('close') ?></button>
                    </div>
                <?php endforeach; ?>
            </div>
            <button class="more-link poll-add" type="button" data-poll-add><?= icon('plus') ?> Add option</button>
            <small class="muted poll-hint">2 to 6 options · one choice each · results appear after voting</small>
        </div>
        <label>Poll ends (optional)
            <input type="date" name="poll_ends_at" id="composer-poll-ends" value="<?= e($existingPollEndsAt ? date('Y-m-d', strtotime($existingPollEndsAt)) : '') ?>">
        </label>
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