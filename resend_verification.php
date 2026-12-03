<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/functions.php';

$user = require_login();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') redirect('index.php');
verify_csrf();

if (email_is_verified($user)) {
    flash('Your email address is already confirmed.');
    redirect('settings.php');
}
if (!rate_limit_attempt($pdo, 'verification_resend', 3, 3600, 'user:' . $user['id'])) {
    flash(rate_limit_message('verification email'), 'error');
    redirect('index.php');
}
issue_email_verification($pdo, (int)$user['id']);
flash('A new verification email is on its way. Check your inbox and spam folder.');
redirect('index.php');
