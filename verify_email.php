<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/functions.php';

$token = trim((string)($_GET['token'] ?? ''));
$verified = $token !== '' && verify_email_with_token($pdo, $token);

// A fresh profile goes straight into the setup wizard instead of the feed.
// Confirmed accounts with a filled-in profile keep seeing the confirmation page.
if ($verified && ($verifiedUser = current_user()) && profile_setup_needed($verifiedUser)) {
    flash('Email confirmed. Add a photo and a short intro to finish your profile.');
    redirect('profile_setup.php');
}

$pageTitle = 'Verify email';
require __DIR__ . '/includes/header.php';
?>
<div class="narrow">
    <div class="card auth-card">
        <h1><?= $verified ? 'Email confirmed' : 'Verification link expired' ?></h1>
        <?php if ($verified): ?>
            <p>Your email address is confirmed. You can now use every part of Koodbook.</p>
            <a class="button full" href="<?= e(url('index.php')) ?>">Go to your feed</a>
        <?php else: ?>
            <p>This link is invalid, expired, or has already been used.</p>
            <?php if (current_user()): ?>
                <form method="post" action="<?= e(url('resend_verification.php')) ?>">
                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                    <button class="button full" type="submit">Send a new verification email</button>
                </form>
            <?php else: ?>
                <a class="button full" href="<?= e(url('login.php')) ?>">Log in to request another link</a>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>
