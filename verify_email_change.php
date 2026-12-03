<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/functions.php';

$token = trim((string)($_GET['token'] ?? ''));
$changed = $token !== '' && verify_email_change_with_token($pdo, $token);
$pageTitle = 'Confirm email change';
require __DIR__ . '/includes/header.php';
?>
<div class="narrow">
    <div class="card auth-card">
        <h1><?= $changed ? 'Email address updated' : 'Confirmation link expired' ?></h1>
        <?php if ($changed): ?>
            <p>Your new email address is confirmed. Any other devices signed in to your account have been signed out.</p>
            <a class="button full" href="<?= e(url(current_user() ? 'settings.php?tab=email' : 'login.php')) ?>"><?= current_user() ? 'Back to settings' : 'Log in' ?></a>
        <?php else: ?>
            <p>This link is invalid, expired, or has already been used. Your current email address is unchanged.</p>
            <?php if (current_user()): ?>
                <a class="button full" href="<?= e(url('settings.php?tab=email')) ?>">Back to settings</a>
            <?php else: ?>
                <a class="button full" href="<?= e(url('login.php')) ?>">Log in</a>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>
