<?php
/**
 * Shared new-post composer. The feed renders it inline; every other signed-in
 * page renders the same form inside the "New post" dialog.
 *
 * Expects: $user, $categories, $popularTags. Optional: $composerDraftKey.
 */
$composerDraftKey = $composerDraftKey ?? 'composer-new';
?>
<div class="card composer">
    <form action="<?= e(url('create_post.php')) ?>" method="post" enctype="multipart/form-data" data-draft-key="<?= e($composerDraftKey) ?>">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <div class="composer-head">
            <?= avatar_html($user['profile_picture'], $user['name']) ?>
            <div class="composer-main">
                <textarea name="content" required maxlength="10000" aria-label="Post content" placeholder="Ask a question, share a project, or start a discussion… Markdown supported." data-emoji-input data-mention-input></textarea>
                <span class="composer-limit" data-limit-for="content" data-limit-label="Content" hidden></span>
            </div>
        </div>
        <div class="composer-bottom">
            <div class="composer-field">
                <input type="text" name="title" maxlength="160" aria-label="Post title (optional)" placeholder="Post title (optional)" data-emoji-input>
                <span class="composer-limit" data-limit-for="title" data-limit-label="Title" hidden></span>
            </div>
            <div class="composer-field">
                <input type="text" name="tags" maxlength="500" list="composer-tags" placeholder="Topics, e.g. php, laravel, mysql" aria-label="Topics (comma-separated)">
                <span class="composer-limit" data-limit-for="tags" data-limit-label="Topics" hidden></span>
            </div>
            <select name="post_type" id="composer-post-type">
                <option value="discussion">Discussion</option>
                <option value="question">Question</option>
                <option value="snippet">Code Snippet</option>
                <option value="project">Project Showcase</option>
            </select>
            <select name="category_id">
                <option value="">Category</option>
                <?php foreach ($categories as $cat): ?>
                    <option value="<?= (int) $cat['id'] ?>"><?= e($cat['category_name']) ?></option>
                <?php endforeach; ?>
            </select>
            <select name="visibility" aria-label="Who can see this post">
                <?php visibility_options(); ?>
            </select>
            <div class="composer-actions">
                <?= emoji_picker() ?>
                <button class="button button-secondary" type="button" data-composer-cancel hidden>Cancel</button>
                <button class="button" type="submit">Publish</button>
            </div>
        </div>
        <datalist id="composer-tags">
            <?php foreach ($popularTags as $tag): ?><option value="<?= e($tag['name']) ?>"></option><?php endforeach; ?>
        </datalist>
        <?php image_upload_field('Images'); ?>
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
    </form>
</div>
