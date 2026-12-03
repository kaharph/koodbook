<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/functions.php';
$user = require_login();
$pageTitle = 'Settings';
$tab = trim((string)($_GET['tab'] ?? 'profile'));
$error = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';
    // Keep the matching tab open so validation errors appear with their form.
    if (in_array($action, ['password', 'email', 'notifications'], true)) $tab = $action;

    if ($action === 'profile') {
        $theme = ($_POST['theme'] ?? ($user['theme'] ?? 'light')) === 'dark' ? 'dark' : 'light';
        try {
            // Same save path as the profile editor and the setup wizard.
            save_profile_fields($pdo, $user, $_POST);
            $pdo->prepare('UPDATE users SET theme = ? WHERE id = ?')->execute([$theme, (int)$user['id']]);
            flash('Profile updated.');
            redirect('settings.php?tab=profile');
        } catch (Throwable $e) { $error = $e instanceof RuntimeException ? $e->getMessage() : 'Could not update profile.'; }
    } elseif ($action === 'password') {
        $current = (string)($_POST['current_password'] ?? '');
        $new = (string)($_POST['new_password'] ?? '');
        $confirm = (string)($_POST['confirm_password'] ?? '');
        $stmt = $pdo->prepare('SELECT password FROM users WHERE id = ?');
        $stmt->execute([$user['id']]);
        $hash = $stmt->fetchColumn();
        if (!password_verify($current, $hash)) { $error = 'Current password is incorrect.'; }
        elseif (strlen($new) < 8) { $error = 'New password must be at least 8 characters.'; }
        elseif ($new !== $confirm) { $error = 'Passwords do not match.'; }
        else {
            $stmt = $pdo->prepare('UPDATE users SET password = ? WHERE id = ?');
            $stmt->execute([hash_password($new), $user['id']]);
            // Outstanding reset links must not survive a password change.
            $pdo->prepare('DELETE FROM password_resets WHERE user_id = ?')->execute([$user['id']]);
            // A password change signs out every other browser.
            revoke_other_sessions($pdo, (int)$user['id']);
            flash('Password changed. Other devices have been signed out.');
            redirect('settings.php?tab=password');
        }
    } elseif ($action === 'email') {
        // Shared with the correction form on the unverified holding screen.
        $sentTo = null;
        $error = start_email_change($pdo, $user, $_POST['new_email'] ?? '', (string)($_POST['current_password'] ?? ''), $sentTo) ?? '';
        if ($error === '') {
            flash('Check ' . $sentTo . ' for a link to confirm your new address.');
            redirect('settings.php?tab=email');
        }
    } elseif ($action === 'notifications') {
        // Unchecked boxes are absent from the request, so read each explicitly.
        $columns = ['email_notifications', 'email_digest', 'email_notify_likes', 'email_notify_comments', 'email_notify_answers', 'email_notify_follows', 'email_notify_invites'];
        $values = array_map(static fn(string $column): int => !empty($_POST[$column]) ? 1 : 0, $columns);
        $values[] = (int)$user['id'];
        $pdo->prepare('UPDATE users SET ' . implode(' = ?, ', $columns) . ' = ? WHERE id = ?')->execute($values);
        flash('Email notification settings saved.');
        redirect('settings.php?tab=notifications');
    }
}

// Load current skills
$skillStmt = $pdo->prepare('SELECT skill_name FROM user_skills WHERE user_id=? ORDER BY skill_name');
$skillStmt->execute([$user['id']]);
$currentSkills = implode(', ', $skillStmt->fetchAll(PDO::FETCH_COLUMN));

require __DIR__ . '/includes/header.php';
?>
<div class="narrow">
    <?php feed_back_link(); ?>
    <nav style="display:flex;gap:8px;margin-bottom:24px;border-bottom:1px solid var(--border);padding-bottom:8px;">
        <a class="button button-small <?= $tab === 'profile' ? '' : 'button-secondary' ?>" href="<?= e(url('settings.php?tab=profile')) ?>">Profile</a>
        <a class="button button-small <?= $tab === 'password' ? '' : 'button-secondary' ?>" href="<?= e(url('settings.php?tab=password')) ?>">Password</a>
        <a class="button button-small <?= $tab === 'email' ? '' : 'button-secondary' ?>" href="<?= e(url('settings.php?tab=email')) ?>">Email</a>
        <a class="button button-small <?= $tab === 'notifications' ? '' : 'button-secondary' ?>" href="<?= e(url('settings.php?tab=notifications')) ?>">Notifications</a>
        <?php if (($user['role'] ?? 'user') === 'admin'): ?>
        <a class="button button-small" href="<?= e(url('admin/index.php')) ?>" style="margin-left:auto;">Admin Panel</a>
        <?php endif; ?>
    </nav>

    <?php if ($tab === 'profile'): ?>
    <form class="card auth-card" method="post" enctype="multipart/form-data">
        <h1>Profile Settings</h1>
        <?php if ($error): ?><div class="alert error"><?= e($error) ?></div><?php endif; ?>
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="profile">
        <label>Display name<input name="name" maxlength="80" required value="<?= e($_POST['name'] ?? $user['name']) ?>"></label>
        <label>Developer headline<input name="headline" maxlength="160" value="<?= e($_POST['headline'] ?? $user['headline']) ?>" placeholder="e.g., Full-stack PHP developer, Laravel enthusiast"></label>
        <label>Bio<textarea name="bio" maxlength="250"><?= e($_POST['bio'] ?? $user['bio']) ?></textarea></label>
        <label>GitHub URL<input name="github_url" maxlength="255" value="<?= e($_POST['github_url'] ?? $user['github_url']) ?>" placeholder="https://github.com/yourname"></label>
        <label>Personal website<input name="website_url" maxlength="255" value="<?= e($_POST['website_url'] ?? $user['website_url']) ?>" placeholder="https://yourdomain.com"></label>
        <label>Location<input name="location" maxlength="120" value="<?= e($_POST['location'] ?? $user['location']) ?>" placeholder="e.g., San Francisco, CA"></label>
        <label>Skills (comma-separated)<input name="skills" maxlength="500" value="<?= e($_POST['skills'] ?? $currentSkills) ?>" placeholder="PHP, Laravel, MySQL, JavaScript, React"></label>
        <label>Profile header (banner)<input type="file" name="banner_picture" accept="image/jpeg,image/png,image/webp" data-crop="rect"></label>
        <?php if (!empty($user['banner_picture'])): ?><label class="inline-check"><input type="checkbox" name="remove_banner" value="1"> Remove the header image</label><?php endif; ?>
        <label>Profile photo<input type="file" name="profile_picture" accept="image/jpeg,image/png,image/webp" data-crop="circle"></label>
        <?php if (!empty($user['profile_picture'])): ?><label class="inline-check"><input type="checkbox" name="remove_photo" value="1"> Remove the profile photo</label><?php endif; ?>
        <label>Theme<select name="theme">
            <option value="light" <?= (($_POST['theme'] ?? $user['theme'] ?? 'light') === 'dark') ? '' : 'selected' ?>>Light</option>
            <option value="dark" <?= (($_POST['theme'] ?? $user['theme'] ?? 'light') === 'dark') ? 'selected' : '' ?>>Dark</option>
        </select></label>
        <button class="button full" type="submit">Save profile</button>
    </form>
    <?php elseif ($tab === 'password'): ?>
    <form class="card auth-card" method="post">
        <h1>Change Password</h1>
        <?php if ($error): ?><div class="alert error"><?= e($error) ?></div><?php endif; ?>
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="password">
        <label>Current password<input type="password" name="current_password" required></label>
        <label>New password<input type="password" name="new_password" minlength="8" required></label>
        <label>Confirm new password<input type="password" name="confirm_password" minlength="8" required></label>
        <button class="button full" type="submit">Change password</button>
        <p class="auth-foot">Changing your password signs you out on every other device.</p>
    </form>
    <?php elseif ($tab === 'email'): ?>
    <form class="card auth-card" method="post">
        <h1>Email Address</h1>
        <?php if ($error): ?><div class="alert error"><?= e($error) ?></div><?php endif; ?>
        <p style="color:var(--muted);">Current address: <strong><?= e($user['email']) ?></strong> <?= email_is_verified($user) ? '(verified)' : '(unverified)' ?></p>
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="email">
        <label>New email<input type="email" name="new_email" maxlength="190" required></label>
        <label>Current password<input type="password" name="current_password" required></label>
        <button class="button full" type="submit">Send confirmation link</button>
        <p class="auth-foot">We email a confirmation link to the new address. Your current address keeps working until you confirm the change.</p>
    </form>
    <?php elseif ($tab === 'notifications'): ?>
    <form class="card auth-card" method="post">
        <h1>Email Notifications</h1>
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="notifications">
        <label class="inline-check">
            <input type="checkbox" name="email_notifications" value="1" <?= !empty($user['email_notifications']) ? 'checked' : '' ?>>
            Email me when someone interacts with my work
        </label>
        <p class="auth-foot">Off by default — turn it on to get activity by email.</p>
        <p class="auth-foot">Everything still appears on the <a href="<?= e(url('notifications.php')) ?>">Notifications page</a> whether or not email is on.</p>
        <label class="inline-check">
            <input type="checkbox" name="email_digest" value="1" <?= !empty($user['email_digest']) ? 'checked' : '' ?>>
            Send a daily digest instead of one email per event
        </label>
        <p class="auth-foot">With the digest on, no per-event email is sent — the switches below decide what the daily summary includes.</p>
        <fieldset class="prefs-group">
            <legend>Send me an email for</legend>
            <label class="inline-check"><input type="checkbox" name="email_notify_likes" value="1" <?= !empty($user['email_notify_likes']) ? 'checked' : '' ?>> Likes on my posts</label>
            <label class="inline-check"><input type="checkbox" name="email_notify_comments" value="1" <?= !empty($user['email_notify_comments']) ? 'checked' : '' ?>> Comments and replies</label>
            <label class="inline-check"><input type="checkbox" name="email_notify_answers" value="1" <?= !empty($user['email_notify_answers']) ? 'checked' : '' ?>> Answers on my questions</label>
            <label class="inline-check"><input type="checkbox" name="email_notify_follows" value="1" <?= !empty($user['email_notify_follows']) ? 'checked' : '' ?>> New followers</label>
            <label class="inline-check"><input type="checkbox" name="email_notify_invites" value="1" <?= !empty($user['email_notify_invites']) ? 'checked' : '' ?>> Project room invites</label>
        </fieldset>
        <button class="button full" type="submit">Save preferences</button>
    </form>
    <?php endif; ?>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>