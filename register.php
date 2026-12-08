<?php
    require_once __DIR__ . '/config.php';
    require_once __DIR__ . '/includes/functions.php';
    if (current_user()) {
    redirect('index.php');
    }

    $error      = '';
    $name       = '';
    $emailValue = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    if (! rate_limit_attempt($pdo, 'register', 5, 3600, client_ip())) {
        $error = rate_limit_message('registration');
    } else {
        $name       = mb_convert_case(trim((string) ($_POST['name'] ?? '')), MB_CASE_TITLE, 'UTF-8');
        $emailValue = trim((string) ($_POST['email'] ?? ''));
        $email      = strtolower($emailValue);
        $password   = (string) ($_POST['password'] ?? '');
        if ($name === '' || mb_strlen($name) > 80 || ! filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($password) < 8) {
            $error = 'Enter a name, valid email, and password of at least 8 characters.';
        } elseif (! is_safe_display_name($name)) {
            $error = 'Display name may only contain letters, numbers, spaces, and basic punctuation (hyphen, apostrophe, period).';
        } else {
            try {
                $stmt = $pdo->prepare('INSERT INTO users (name,email,password) VALUES (?,?,?)');
                $stmt->execute([$name, $email, hash_password($password)]);
                session_regenerate_id(true);
                $_SESSION['user_id']         = (int) $pdo->lastInsertId();
                $_SESSION['session_version'] = 0;
                issue_email_verification($pdo, (int) $_SESSION['user_id']);
                create_welcome_notification($pdo, (int) $_SESSION['user_id']);
                flash('Account created. We sent a verification link to ' . $email . '.');
                redirect('index.php');
            } catch (PDOException $e) {
                // 1062 = MySQL duplicate-key (email unique constraint).
                $mysqlCode = (int) ($e->errorInfo[1] ?? 0);
                if ($mysqlCode === 1062 || $e->getCode() === '23000') {
                    $error = 'That email address is already registered.';
                } else {
                    error_log('Registration failed: ' . $e->getMessage());
                    $error = 'Registration failed. Please try again later.';
                }
            }
        }
    }
    }
    $pageTitle = 'Join Koodbook';
    require __DIR__ . '/includes/header.php';
?>
<div class="auth-wrap"><form class="card auth-card" method="post"><h1>Create account</h1><p>Join your developer community on Koodbook.</p><?php if ($error): ?><div class="alert error"><?php echo e($error) ?></div><?php endif; ?><input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()) ?>"><label>Full name<input name="name" maxlength="80" required value="<?php echo e($name) ?>"></label><label>Email<input type="email" name="email" required value="<?php echo e($emailValue) ?>"></label><label>Password<input type="password" name="password" minlength="8" required></label><button class="button full">Create account</button><p class="auth-foot">Already registered? <a href="<?php echo e(url('login.php')) ?>">Log in</a></p></form></div>
<?php require __DIR__ . '/includes/footer.php'; ?>