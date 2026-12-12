<?php
/**
 * Shared new-post composer. The feed renders it inline; every other signed-in
 * page renders the same form inside the "New post" dialog.
 *
 * The toolbar is icons only: images, post type, category, emoji and who can see
 * the post, with the post button on the right. Title and topics are the only
 * fields that need words, so they stay as placeholder-only inputs above it.
 *
 * Expects: $user, $categories, $popularTags. Optional: $composerDraftKey.
 */
$composerDraftKey = $composerDraftKey ?? 'composer-new';
$composerTypes = [
    'discussion' => ['label' => 'Discussion', 'icon' => 'comment'],
    'question' => ['label' => 'Question', 'icon' => 'question'],
    'snippet' => ['label' => 'Code snippet', 'icon' => 'code'],
    'project' => ['label' => 'Project showcase', 'icon' => 'project'],
];
$composerVisibilities = [
    'public' => ['label' => 'Public', 'icon' => 'globe'],
    'followers' => ['label' => 'Followers', 'icon' => 'users'],
    'private' => ['label' => 'Only me', 'icon' => 'lock'],
];
?>
<div class="card composer">
    <form action="<?= e(url('create_post.php')) ?>" method="post" enctype="multipart/form-data" data-draft-key="<?= e($composerDraftKey) ?>">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <div class="composer-head">
            <?= avatar_html($user['profile_picture'], $user['name'], 'avatar composer-avatar') ?>
            <div class="composer-main">
                <textarea name="content" required maxlength="10000" aria-label="Post content" placeholder="What's happening?" data-emoji-input data-mention-input></textarea>
                <span class="composer-limit" data-limit-for="content" data-limit-label="Content" hidden></span>
                <span class="composer-error" data-error-for="content" hidden></span>
            </div>
        </div>
        <div class="composer-extra">
            <div class="composer-field" data-title-field>
                <input type="text" name="title" maxlength="160" aria-label="Post title (optional)" placeholder="Post title (optional)" data-emoji-input>
                <span class="composer-limit" data-limit-for="title" data-limit-label="Title" hidden></span>
                <span class="composer-error" data-error-for="title" hidden></span>
            </div>
            <div class="composer-field">
                <input type="text" name="tags" maxlength="500" list="composer-tags" placeholder="Topics, e.g. php, laravel, mysql" aria-label="Topics (comma-separated)">
                <span class="composer-limit" data-limit-for="tags" data-limit-label="Topics" hidden></span>
                <span class="composer-error" data-error-for="tags" hidden></span>
            </div>
        </div>
        <div class="composer-toolbar">
            <div class="composer-tools">
                <?php image_upload_field('Images'); ?>
                <div class="composer-menu composer-type" data-composer-menu data-active="discussion">
                    <input type="hidden" name="post_type" id="composer-post-type" value="discussion">
                    <button class="composer-icon" type="button" data-menu-toggle aria-haspopup="true" aria-expanded="false" aria-label="Post type: Discussion" title="Post type: Discussion">
                        <?php foreach ($composerTypes as $value => $meta): ?>
                            <span class="composer-icon-variant" data-icon-variant="<?= e($value) ?>"><?= icon($meta['icon']) ?></span>
                        <?php endforeach; ?>
                    </button>
                    <div class="composer-menu-panel" data-menu-panel role="menu" hidden>
                        <?php foreach ($composerTypes as $value => $meta): ?>
                            <button class="composer-menu-item" type="button" role="menuitem" data-menu-value="<?= e($value) ?>" data-menu-label="<?= e($meta['label']) ?>"><?= icon($meta['icon']) ?><span><?= e($meta['label']) ?></span></button>
                        <?php endforeach; ?>
                    </div>
                </div>
                <div class="composer-menu composer-category" data-composer-menu>
                    <input type="hidden" name="category_id" value="">
                    <button class="composer-icon" type="button" data-menu-toggle aria-haspopup="true" aria-expanded="false" aria-label="Category: no category" title="Category: no category"><?= icon('tag') ?></button>
                    <div class="composer-menu-panel" data-menu-panel role="menu" hidden>
                        <button class="composer-menu-item" type="button" role="menuitem" data-menu-value="" data-menu-label="no category"><?= icon('tag') ?><span>No category</span></button>
                        <?php foreach ($categories as $cat): ?>
                            <button class="composer-menu-item" type="button" role="menuitem" data-menu-value="<?= (int) $cat['id'] ?>" data-menu-label="<?= e(strtolower($cat['category_name'])) ?>"><?= icon('tag') ?><span><?= e($cat['category_name']) ?></span></button>
                        <?php endforeach; ?>
                    </div>
                </div>
                <?= emoji_picker() ?>
                <?= gif_picker() ?>
                <button class="composer-icon" type="button" data-poll-toggle aria-pressed="false" title="Add a poll" aria-label="Add a poll"><?= icon('poll') ?></button>
                <span class="composer-toolbar-separator" aria-hidden="true"></span>
                <div class="composer-visibility" data-composer-visibility data-active="public">
                    <input type="hidden" name="visibility" value="public">
                    <button class="composer-icon" type="button" data-visibility-toggle aria-label="Who can see this: Public" title="Who can see this: Public">
                        <?php foreach ($composerVisibilities as $value => $meta): ?>
                            <span class="composer-icon-variant" data-icon-variant="<?= e($value) ?>"><?= icon($meta['icon']) ?></span>
                        <?php endforeach; ?>
                    </button>
                </div>
            </div>
            <div class="composer-actions">
                <button class="button button-secondary" type="button" data-composer-cancel hidden>Cancel</button>
                <button class="button composer-post" type="submit">Post</button>
            </div>
        </div>
        <datalist id="composer-tags">
            <?php foreach ($popularTags as $tag): ?><option value="<?= e($tag['name']) ?>"></option><?php endforeach; ?>
        </datalist>
        <div class="composer-fields" data-for-type="snippet" hidden>
            <label>Programming language
                <input type="text" name="programming_language" maxlength="50" placeholder="e.g. PHP, JavaScript, Python" data-required="true">
                <span class="composer-limit" data-limit-for="programming_language" data-limit-label="Language" hidden></span>
            </label>
            <label>Code
                <textarea name="code_content" maxlength="20000" placeholder="Paste your code…" data-required="true"></textarea>
                <span class="composer-limit" data-limit-for="code_content" data-limit-label="Code" hidden></span>
            </label>
        </div>
        <div class="composer-fields" data-for-type="project" hidden>
            <label>Repository URL
                <input type="text" name="repository_url" maxlength="255" placeholder="https://github.com/you/project (optional)">
                <span class="composer-limit" data-limit-for="repository_url" data-limit-label="Repository URL" hidden></span>
            </label>
            <label>Live demo URL
                <input type="text" name="demo_url" maxlength="255" placeholder="https://your-project.dev (optional)">
                <span class="composer-limit" data-limit-for="demo_url" data-limit-label="Demo URL" hidden></span>
            </label>
        </div>
        <div class="composer-fields poll-panel" data-poll-panel hidden>
            <div class="composer-field poll-editor" data-poll-editor>
                <div class="poll-panel-head">
                    <span class="composer-field-label">Poll options</span>
                    <button class="more-link poll-close" type="button" data-poll-close>Remove poll</button>
                </div>
                <div class="poll-option-list" data-poll-options>
                    <?php for ($pollIndex = 0; $pollIndex < 2; $pollIndex++): ?>
                        <div class="poll-option-input">
                            <input type="text" name="poll_option[]" maxlength="120" placeholder="Option <?= $pollIndex + 1 ?>" aria-label="Poll option <?= $pollIndex + 1 ?>">
                            <label class="poll-option-photo" title="Add an image to this option">
                                <?= icon('image') ?>
                                <span class="sr-only">Image for poll option <?= $pollIndex + 1 ?></span>
                                <input type="file" name="poll_option_image[]" accept="image/jpeg,image/png,image/webp,image/gif" data-poll-image data-editor-preview="1">
                                <img class="poll-option-photo-preview" data-poll-image-preview alt="" hidden>
                            </label>
                            <button class="poll-option-remove poll-option-clear" type="button" data-poll-image-clear aria-label="Remove option image" title="Remove option image" hidden><?= icon('close') ?></button>
                            <button class="poll-option-remove" type="button" data-poll-remove aria-label="Remove option" title="Remove option" hidden><?= icon('close') ?></button>
                        </div>
                    <?php endfor; ?>
                </div>
                <button class="more-link poll-add" type="button" data-poll-add><?= icon('plus') ?> Add option</button>
                <small class="muted poll-hint">2 to 6 options · one choice each · an optional image per option · results appear after voting</small>
            </div>
            <div class="composer-field">
                <label for="composer-poll-ends">Poll ends (optional)
                    <input type="date" name="poll_ends_at" id="composer-poll-ends">
                </label>
            </div>
        </div>
    </form>
</div>
