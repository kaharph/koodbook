<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/functions.php';
if (current_user()) redirect('index.php');
$error = '';
$emailValue = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $emailValue = trim((string)($_POST['email'] ?? ''));
    $email = strtolower($emailValue);
    $password = (string)($_POST['password'] ?? '');
    $loginScope = client_ip() . '|' . $email;
    if (rate_limit_exceeded($pdo, 'login', 10, 900, $loginScope)) {
        $error = rate_limit_message('login');
    } else {
        $stmt = $pdo->prepare('SELECT id, password, session_version FROM users WHERE email=?');
        $stmt->execute([$email]);
        $record = $stmt->fetch();
        if ($record && password_verify($password, $record['password'])) {
            rate_limit_clear($pdo, 'login', $loginScope);
            // Older hashes are upgraded in place after a good password check.
            rehash_password_if_needed($pdo, (int)$record['id'], (string)$record['password'], $password);
            session_regenerate_id(true);
            $_SESSION['user_id'] = (int)$record['id'];
            session_start_version($record);
            redirect('index.php');
        }
        // Only failed attempts count toward the login limit.
        rate_limit_record($pdo, 'login', $loginScope);
        $error = 'Incorrect email or password.';
    }
}
$pageTitle = 'Log in';
require __DIR__ . '/includes/header.php';
?>
<div class="auth-wrap"><form class="card auth-card" method="post"><h1>Welcome back</h1><p>Log in to continue to Koodbook.</p><?php if ($error): ?><div class="alert error"><?= e($error) ?></div><?php endif; ?><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><label>Email<input type="email" name="email" autocomplete="email" required value="<?= e($emailValue) ?>"></label><label>Password<input type="password" name="password" autocomplete="current-password" required></label><button class="button full">Log in</button><p class="auth-foot"><a href="<?= e(url('forgot_password.php')) ?>">Forgot password?</a> · New here? <a href="<?= e(url('register.php')) ?>">Create an account</a></p></form></div>
<?php require __DIR__ . '/includes/footer.php'; ?>
