<?php
declare(strict_types=1);

/**
 * Access control for accounts whose email address is not confirmed yet.
 *
 * The gate runs once per web request from config.php, before a page handles
 * its input, so unverified accounts cannot read content or post anything.
 * Only the account and verification screens stay reachable.
 */

/** Pages an unverified account may still load. */
function email_verification_exempt(string $script): bool
{
    return in_array($script, [
        'verify_required.php',   // the holding screen
        'verify_email.php',      // the confirmation link itself
        'resend_verification.php',
        'verify_email_change.php',
        'unsubscribe.php',      // one-click opt-out from an email, no session needed
        'logout.php',
        'login.php',
        'register.php',
        'forgot_password.php',
        'reset_password.php',
    ], true);
}

/** Redirect (or answer 403 for JSON clients) until the address is confirmed. */
function enforce_email_verification(): void
{
    static $checked = false;
    if ($checked) return;
    $checked = true;

    if (PHP_SAPI === 'cli') return;

    $script = basename((string)($_SERVER['SCRIPT_NAME'] ?? 'index.php'));
    if (email_verification_exempt($script)) return;

    $user = current_user();
    if (!$user || !empty($user['email_verified_at'])) return;

    if (wants_json()) {
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode(['ok' => false, 'error' => 'Confirm your email address to continue.']);
        exit;
    }

    header('Location: ' . url('verify_required.php'), true, 302);
    exit;
}
