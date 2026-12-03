<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/functions.php';
$user = require_login();

$step = (int)($_POST['step'] ?? $_GET['step'] ?? 1);
$step = min(3, max(1, $step));
$error = '';

$steps = [
    1 => ['label' => 'Photos', 'title' => 'Set up your profile', 'lead' => 'Add a profile photo and a header so people recognise you in the feed.'],
    2 => ['label' => 'About you', 'title' => 'Tell people what you do', 'lead' => 'A short bio and a headline help the right developers find you.'],
    3 => ['label' => 'Links', 'title' => 'Where can people find you?', 'lead' => 'Add your location, links and skills. Everything here is optional.'],
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    try {
        // Each step saves only the fields it shows through the same helper the
        // editor and settings use; the other columns keep their stored values.
        if ($step === 1) {
            save_profile_fields($pdo, $user, $_POST, []);
            redirect('profile_setup.php?step=2');
        }

        if ($step === 2) {
            save_profile_fields($pdo, $user, $_POST, ['name', 'headline', 'bio']);
            redirect('profile_setup.php?step=3');
        }

        save_profile_fields($pdo, $user, $_POST, ['location', 'website_url', 'github_url', 'skills']);
        flash('Your profile is set up.');
        redirect('profile.php?id=' . (int)$user['id']);
    } catch (Throwable $e) {
        $error = $e instanceof RuntimeException ? $e->getMessage() : 'Could not save your profile.';
    }
}

$skillStmt = $pdo->prepare('SELECT skill_name FROM user_skills WHERE user_id=? ORDER BY skill_name');
$skillStmt->execute([$user['id']]);
$currentSkills = implode(', ', $skillStmt->fetchAll(PDO::FETCH_COLUMN));
$field = static fn(string $key, $fallback) => $_POST[$key] ?? $fallback;

$pageTitle = 'Set up your profile';
require __DIR__ . '/includes/header.php';
?>
<div class="narrow">
<div class="profile-editor setup-flow">
    <div class="profile-editor-head">
        <a class="profile-editor-cancel" href="<?= e(url('settings.php?tab=profile')) ?>">Settings</a>
        <h1><?= e($steps[$step]['title']) ?></h1>
        <a class="profile-editor-cancel" href="<?= e(url('onboarding.php')) ?>">Skip for now</a>
    </div>

    <ol class="setup-progress" aria-label="Setup progress">
        <?php foreach ($steps as $number => $info): ?>
            <li class="<?= $step === $number ? 'is-current' : ($step > $number ? 'is-done' : '') ?>"<?= $step === $number ? ' aria-current="step"' : '' ?>>
                <span class="setup-progress-dot"><?= $step > $number ? '✓' : $number ?></span>
                <?= e($info['label']) ?>
            </li>
        <?php endforeach; ?>
    </ol>

    <p class="setup-lead"><?= e($steps[$step]['lead']) ?></p>
    <?php if ($error): ?><div class="alert error"><?= e($error) ?></div><?php endif; ?>

    <form method="post" enctype="multipart/form-data">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="step" value="<?= $step ?>">

        <?php if ($step === 1): ?>
            <?php $banner = (string)($user['banner_picture'] ?? ''); ?>
            <div class="setup-banner<?= $banner !== '' ? ' has-image' : '' ?>" data-banner-preview<?= $banner !== '' ? ' style="background-image:url(' . e(url($banner)) . ')"' : '' ?>>
                <label class="media-pick">
                    <?= icon('camera') ?><span><?= $banner !== '' ? 'Change header' : 'Add header photo' ?></span>
                    <input class="upload-input" type="file" name="banner_picture" accept="image/jpeg,image/png,image/webp" data-banner-input data-crop="rect">
                </label>
                <button class="media-edit" type="button" data-banner-edit hidden>Edit crop</button>
                <?php if ($banner !== ''): ?><label class="media-remove"><input type="checkbox" name="remove_banner" value="1"> Remove</label><?php endif; ?>
                <p class="media-hint">Recommended 1500 × 500 pixels (3:1)</p>
            </div>
            <div class="setup-photo-row" data-avatar-preview>
                <?php if (!empty($user['profile_picture'])): ?>
                    <img class="avatar avatar-xl" src="<?= e(url($user['profile_picture'])) ?>" alt="<?= e($user['name']) ?>" data-avatar-img>
                <?php else: ?>
                    <span class="avatar avatar-xl avatar-fallback" data-avatar-img><?= e(initials($user['name'])) ?></span>
                <?php endif; ?>
                <div>
                    <label class="media-pick media-pick-inline">
                        <?= icon('camera') ?><span>Add profile photo</span>
                        <input class="upload-input" type="file" name="profile_picture" accept="image/jpeg,image/png,image/webp" data-avatar-input data-crop="circle">
                    </label>
                    <button class="media-edit" type="button" data-avatar-edit hidden>Edit crop</button>
                    <?php if (!empty($user['profile_picture'])): ?>
                        <label class="media-remove"><input type="checkbox" name="remove_photo" value="1"> Remove photo</label>
                    <?php endif; ?>
                    <p class="profile-field-hint">Square images work best, at least 400 × 400 pixels.</p>
                </div>
            </div>
            <div class="profile-editor-actions">
                <a class="button button-secondary" href="<?= e(url('profile_setup.php?step=2')) ?>">Skip this step</a>
                <button class="button" type="submit">Next</button>
            </div>

        <?php elseif ($step === 2): ?>
            <div class="profile-editor-fields">
                <label class="profile-field">
                    <span class="profile-field-label">Name</span>
                    <span class="profile-field-count" data-count-for="name"></span>
                    <input name="name" maxlength="80" data-maxlength="80" required value="<?= e($field('name', $user['name'])) ?>">
                </label>
                <label class="profile-field">
                    <span class="profile-field-label">Developer headline</span>
                    <span class="profile-field-count" data-count-for="headline"></span>
                    <input name="headline" maxlength="160" data-maxlength="160" value="<?= e($field('headline', $user['headline'])) ?>" placeholder="Full-stack PHP developer">
                </label>
                <label class="profile-field">
                    <span class="profile-field-label">Bio</span>
                    <span class="profile-field-count" data-count-for="bio"></span>
                    <textarea name="bio" maxlength="250" data-maxlength="250" rows="4" placeholder="What you build and what you want to learn."><?= e($field('bio', $user['bio'])) ?></textarea>
                </label>
            </div>
            <div class="profile-editor-actions">
                <a class="button button-secondary" href="<?= e(url('profile_setup.php?step=1')) ?>">Back</a>
                <button class="button" type="submit">Next</button>
            </div>

        <?php else: ?>
            <div class="profile-editor-fields">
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
                    <input name="skills" maxlength="500" value="<?= e($field('skills', $currentSkills)) ?>" placeholder="PHP, Laravel, MySQL">
                </label>
            </div>
            <div class="profile-editor-actions">
                <a class="button button-secondary" href="<?= e(url('profile_setup.php?step=2')) ?>">Back</a>
                <button class="button" type="submit">Finish setup</button>
            </div>
        <?php endif; ?>
    </form>
</div>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>
