<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/functions.php';
$user = require_login();
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    try {
        // Shared with the setup wizard and the settings tab: validates lengths,
        // stores photo/header changes, then rewrites the skill list.
        save_profile_fields($pdo, $user, $_POST);
        flash('Profile updated.');
        redirect('profile.php?id=' . (int)$user['id']);
    } catch (Throwable $e) {
        $error = $e instanceof RuntimeException ? $e->getMessage() : 'Could not update profile.';
    }
}

$skillStmt = $pdo->prepare('SELECT skill_name FROM user_skills WHERE user_id=? ORDER BY skill_name');
$skillStmt->execute([$user['id']]);
$currentSkills = implode(', ', $skillStmt->fetchAll(PDO::FETCH_COLUMN));

$banner = (string)($user['banner_picture'] ?? '');
$hasPhoto = !empty($user['profile_picture']);
$field = static fn(string $key, $fallback) => $_POST[$key] ?? $fallback;

$pageTitle = 'Edit profile';
require __DIR__ . '/includes/header.php';
?>
<div class="narrow">
<?php feed_back_link(); ?>
<form class="profile-editor" method="post" enctype="multipart/form-data">
    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">

    <div class="profile-editor-head">
        <a class="profile-editor-cancel" href="<?= e(url('profile.php?id=' . (int)$user['id'])) ?>">Cancel</a>
        <h1>Edit profile</h1>
        <button class="button button-small" type="submit">Save</button>
    </div>

    <?php if ($error): ?><div class="alert error"><?= e($error) ?></div><?php endif; ?>

    <div class="profile-editor-card">
        <div class="profile-editor-banner<?= $banner !== '' ? ' has-image' : '' ?>" data-banner-preview<?= $banner !== '' ? ' style="background-image:url(' . e(url($banner)) . ')"' : '' ?>>
            <label class="media-pick">
                <?= icon('camera') ?><span><?= $banner !== '' ? 'Change header' : 'Add header' ?></span>
                <input class="upload-input" type="file" name="banner_picture" accept="image/jpeg,image/png,image/webp" data-banner-input data-crop="rect">
            </label>
            <button class="media-edit" type="button" data-banner-edit hidden>Edit crop</button>
            <?php if ($banner !== ''): ?>
                <label class="media-remove"><input type="checkbox" name="remove_banner" value="1" <?= !empty($_POST['remove_banner']) ? 'checked' : '' ?>> Remove</label>
            <?php endif; ?>
            <p class="media-hint">Recommended 1500 × 500 pixels (3:1)</p>
        </div>

        <div class="profile-editor-photo">
            <div class="profile-editor-avatar" data-avatar-preview>
                <?php if ($hasPhoto): ?>
                    <img class="avatar avatar-xl" src="<?= e(url($user['profile_picture'])) ?>" alt="<?= e($user['name']) ?>" data-avatar-img>
                <?php else: ?>
                    <span class="avatar avatar-xl avatar-fallback" data-avatar-img><?= e(initials($user['name'])) ?></span>
                <?php endif; ?>
                <label class="media-pick media-pick-round" title="Change profile photo">
                    <?= icon('camera') ?><span class="sr-only">Change profile photo</span>
                    <input class="upload-input" type="file" name="profile_picture" accept="image/jpeg,image/png,image/webp" data-avatar-input data-crop="circle">
                </label>
                <button class="media-edit media-edit-round" type="button" data-avatar-edit hidden title="Edit crop" aria-label="Edit crop"><?= icon('edit') ?></button>
                <?php if ($hasPhoto): ?>
                    <label class="media-remove media-remove-round" title="Remove photo" aria-label="Remove photo">
                        <input type="checkbox" name="remove_photo" value="1" <?= !empty($_POST['remove_photo']) ? 'checked' : '' ?>>
                        <?= icon('close') ?>
                        <span class="sr-only">Remove photo</span>
                    </label>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <div class="profile-editor-fields">
        <label class="profile-field">
            <span class="profile-field-label">Name</span>
            <span class="profile-field-count" data-count-for="name"></span>
            <input name="name" maxlength="80" data-maxlength="80" required value="<?= e($field('name', $user['name'])) ?>">
        </label>
        <label class="profile-field">
            <span class="profile-field-label">Developer headline</span>
            <span class="profile-field-count" data-count-for="headline"></span>
            <input name="headline" maxlength="160" data-maxlength="160" value="<?= e($field('headline', $user['headline'])) ?>" placeholder="Full-stack PHP developer, Laravel enthusiast">
            <span class="profile-field-hint">One line under your name on posts and your profile.</span>
        </label>
        <label class="profile-field">
            <span class="profile-field-label">Bio</span>
            <span class="profile-field-count" data-count-for="bio"></span>
            <textarea name="bio" maxlength="250" data-maxlength="250" rows="3" placeholder="What you build, what you are learning, what you want help with."><?= e($field('bio', $user['bio'])) ?></textarea>
        </label>
        <label class="profile-field">
            <span class="profile-field-label">Location</span>
            <span class="profile-field-count" data-count-for="location"></span>
            <input name="location" maxlength="120" data-maxlength="120" value="<?= e($field('location', $user['location'])) ?>" placeholder="City, country">
        </label>
        <label class="profile-field">
            <span class="profile-field-label">Website</span>
            <input name="website_url" maxlength="255" value="<?= e($field('website_url', $user['website_url'])) ?>" placeholder="https://yourdomain.com">
        </label>
        <label class="profile-field">
            <span class="profile-field-label">GitHub</span>
            <input name="github_url" maxlength="255" value="<?= e($field('github_url', $user['github_url'])) ?>" placeholder="https://github.com/yourname">
        </label>
        <label class="profile-field">
            <span class="profile-field-label">Skills</span>
            <input name="skills" maxlength="500" value="<?= e($field('skills', $currentSkills)) ?>" placeholder="PHP, Laravel, MySQL, JavaScript, React">
            <span class="profile-field-hint">Comma-separated. Shown as chips on your profile and used for suggestions.</span>
        </label>
    </div>

    <div class="form-actions profile-editor-actions">
        <a class="button button-secondary" href="<?= e(url('profile.php?id=' . (int)$user['id'])) ?>">Cancel</a>
        <button class="button" type="submit">Save changes</button>
    </div>
</form>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>
