<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/functions.php';
if (current_user()) redirect('index.php');

$token = trim((string)($_GET['token'] ?? $_POST['token'] ?? ''));
$valid = password_reset_token_valid($pdo, $token);
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $password = (string)($_POST['password'] ?? '');
    $confirm = (string)($_POST['confirm_password'] ?? '');
    if (!rate_limit_attempt($pdo, 'password_reset', 6, 900, client_ip())) {
        $error = rate_limit_message('password reset');
    } elseif (!$valid) {
        $error = 'This reset link is invalid or has expired.';
    } elseif (strlen($password) < 8) {
        $error = 'Choose a password of at least 8 characters.';
    } elseif ($password !== $confirm) {
        $error = 'The passwords do not match.';
    } elseif (reset_password_with_token($pdo, $token, $password)) {
        flash('Your password has been reset. Log in with your new password.');
        redirect('login.php');
    } else {
        $error = 'This reset link is invalid or has expired.';
    }
}
$pageTitle = 'Reset password';
require __DIR__ . '/includes/header.php';
?>
<div class="auth-wrap">
    <form class="card auth-card" method="post">
        <h1>Choose a new password</h1>
        <?php if ($error): ?><div class="alert error"><?= e($error) ?></div><?php endif; ?>
        <?php if (!$valid): ?>
            <p>This reset link is invalid or has expired.</p>
            <a class="button full" href="<?= e(url('forgot_password.php')) ?>">Request a new link</a>
        <?php else: ?>
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="token" value="<?= e($token) ?>">
            <label>New password<input type="password" name="password" minlength="8" required autocomplete="new-password"></label>
            <label>Confirm new password<input type="password" name="confirm_password" minlength="8" required autocomplete="new-password"></label>
            <button class="button full" type="submit">Reset password</button>
        <?php endif; ?>
    </form>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>
