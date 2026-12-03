<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/functions.php';
if (current_user()) redirect('index.php');

$email = '';
$sent = false;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $email = strtolower(trim((string)($_POST['email'] ?? '')));
    // Per address one request an hour, plus a wider per-IP cap so one client
    // cannot spam reset mail to many inboxes.
    if (rate_limit_exceeded($pdo, 'password_forgot_ip', 20, 3600, client_ip())) {
        flash(rate_limit_message('password reset'), 'error');
        redirect('forgot_password.php');
    }
    if (!rate_limit_attempt($pdo, 'password_forgot', 5, 3600, client_ip() . '|' . $email)) {
        flash(rate_limit_message('password reset'), 'error');
        redirect('forgot_password.php');
    }
    rate_limit_record($pdo, 'password_forgot_ip', client_ip());
    if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
        issue_password_reset($pdo, $email);
    }
    // Do not reveal whether an account exists.
    $sent = true;
}
$pageTitle = 'Forgot password';
require __DIR__ . '/includes/header.php';
?>
<div class="auth-wrap">
    <form class="card auth-card" method="post">
        <h1>Forgot your password?</h1>
        <?php if ($sent): ?>
            <div class="alert success" role="status">If that email belongs to an account, a reset link is on its way. The link expires in one hour.</div>
        <?php else: ?>
            <p>Enter the email address on your account and we’ll send a reset link.</p>
        <?php endif; ?>
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <label>Email<input type="email" name="email" required value="<?= e($email) ?>"></label>
        <button class="button full" type="submit">Send reset link</button>
        <p class="auth-foot"><a href="<?= e(url('login.php')) ?>">Back to log in</a></p>
    </form>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>
