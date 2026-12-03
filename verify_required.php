<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/functions.php';

$user = require_login();
if (email_is_verified($user)) redirect('index.php');

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    // Same validation and email-change flow as Settings → Email.
    $sentTo = null;
    $error = start_email_change($pdo, $user, $_POST['new_email'] ?? '', (string)($_POST['current_password'] ?? ''), $sentTo) ?? '';
    if ($error === '') {
        flash('We sent a confirmation link to ' . $sentTo . '. Open it to finish verifying your account.');
        redirect('verify_required.php');
    }
}

$pageTitle = 'Confirm your email';
$robots = 'noindex, nofollow';
require __DIR__ . '/includes/header.php';
?>
<div class="narrow">
    <div class="card auth-card">
        <h1>Confirm your email address</h1>
        <p>We sent a verification link to <strong><?= e($user['email']) ?></strong>. Open it to unlock the feed, profiles, posting and messages.</p>
        <p style="color:var(--muted);">The link expires in 24 hours. If it is not in your inbox, check the spam folder, then send a new one.</p>
        <form method="post" action="<?= e(url('resend_verification.php')) ?>">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <button class="button full" type="submit">Send a new verification email</button>
        </form>

        <h2 style="margin-top:28px;">Wrong address?</h2>
        <p style="color:var(--muted);">If you mistyped the address at signup, replace it here. We send the confirmation link to the new address and the previous address stops working.</p>
        <?php if ($error): ?><div class="alert error"><?= e($error) ?></div><?php endif; ?>
        <form method="post">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="email">
            <label>Correct email<input type="email" name="new_email" maxlength="190" required value="<?= e($_POST['new_email'] ?? '') ?>"></label>
            <label>Your password<input type="password" name="current_password" required></label>
            <button class="button full" type="submit">Send link to the new address</button>
        </form>

        <form method="post" action="<?= e(url('logout.php')) ?>" style="margin-top:10px;">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <button class="button full button-secondary" type="submit">Log out</button>
        </form>
    </div>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>
