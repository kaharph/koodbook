<?php
declare(strict_types=1);

require_once __DIR__ . '/vendor/Parsedown.php';
require_once __DIR__ . '/mail.php';

/* ============================================================
 * Koodbook shared functions
 * ============================================================ */

function e(?string $value): string {
    return htmlspecialchars($value ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Reject display names that use characters from Unicode blocks commonly abused
 * for spoofing (Cyrillic/Greek lookalikes, Mathematical Alphanumeric Symbols,
 * Fullwidth, Enclosed, etc.). Only Latin-script letters, numbers, spaces,
 * hyphens, apostrophes and periods are allowed.
 */
function is_safe_display_name(string $name): bool {
    // Only Latin-script letters (including common accented variants), digits,
    // space, hyphen, apostrophe and period are allowed. This excludes Cyrillic,
    // Greek and other scripts whose glyphs can spoof Latin letters.
    return (bool) preg_match('/^[\p{Latin}\p{N} .\'-]+$/u', $name)
        && ! preg_match('/[\x{1D400}-\x{1D7FF}\x{FF00}-\x{FFEF}\x{2460}-\x{24FF}\x{1F100}-\x{1F1FF}]/u', $name);
}

/**
 * Characters from the Unicode blocks people paste to fake a font: mathematical
 * bold/italic/script letters, circled letters and blackboard-bold letters.
 * They break search, names and @mentions, so forms refuse them.
 */
function styled_text_char_pattern(): string
{
    return '/[\x{1D400}-\x{1D7FF}\x{24B6}-\x{24E9}\x{2102}\x{210A}-\x{2113}\x{2115}\x{2119}-\x{211D}\x{2124}\x{2128}\x{212C}-\x{2134}]/u';
}

/** True when text uses one of those styled alphabets. */
function has_styled_text(string $text): bool
{
    return $text !== '' && preg_match(styled_text_char_pattern(), $text) === 1;
}

/** The message every form shows when a field uses a styled font. */
const STYLED_TEXT_MESSAGE = 'Use normal letters and numbers. Text in a styled font is not allowed.';

/**
 * The first named field that uses a styled font, or null when all are plain.
 * Each value may be one string or a list of strings.
 */
function styled_text_field(array $fields): ?string
{
    foreach ($fields as $name => $value) {
        foreach (is_array($value) ? $value : [$value] as $item) {
            if (is_string($item) && has_styled_text($item)) return (string)$name;
        }
    }
    return null;
}

/** Escape text and wrap search terms in <mark> without exposing raw HTML. */
/**
 * Build a MySQL BOOLEAN MODE expression from a user search string.
 *
 * Each usable word becomes a required prefix term (+word*), so every word has
 * to appear and "mysql inde" still finds "mysql index". Words shorter than the
 * InnoDB minimum token size (3 by default) can never match a FULLTEXT index, so
 * they are dropped; an empty result means the caller should fall back to LIKE.
 */
function search_boolean_terms(string $query, int $minLength = 3, int $maxTerms = 8): array {
    $words = [];
    foreach (preg_split('/\s+/u', trim($query)) ?: [] as $term) {
        // Punctuation is a word break for the full-text parser, but an
        // underscore is not: the indexed token keeps it, so a query term must
        // keep it too or the term can never match.
        $clean = (string)preg_replace('/[+\-><()~*"@.,;:!#%\/\\\\]+/u', ' ', $term);
        foreach (preg_split('/\s+/u', $clean) ?: [] as $word) {
            $word = (string)preg_replace('/^[^\p{L}\p{N}_]+|[^\p{L}\p{N}_]+$/u', '', $word);
            if ($word === '' || mb_strlen($word) < $minLength) continue;
            $words[] = '+' . $word . '*';
            if (count($words) >= $maxTerms) return array_values(array_unique($words));
        }
    }
    return array_values(array_unique($words));
}

function highlight_search_terms(?string $text, string $query): string {
    $safe = e($text);
    $terms = array_values(array_unique(array_filter(
        preg_split('/\s+/u', trim($query)) ?: [],
        static fn(string $term): bool => mb_strlen($term) >= 2
    )));
    if (!$terms) return $safe;
    usort($terms, static fn(string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));
    $terms = array_slice($terms, 0, 8);
    $pattern = '/(' . implode('|', array_map(static fn(string $term): string => preg_quote(e($term), '/'), $terms)) . ')/iu';
    return preg_replace($pattern, '<mark>$1</mark>', $safe) ?? $safe;
}

function url(string $path = ''): string {
    return rtrim(BASE_URL, '/') . '/' . ltrim($path, '/');
}

/** Validated request host, so Host headers cannot inject links. */
function request_host(): string
{
    $host = (string)($_SERVER['HTTP_HOST'] ?? 'localhost');
    return preg_match('/^[a-z0-9.-]+(:\d+)?$/i', $host) ? $host : 'localhost';
}

/**
 * A page path from a form's return_to field, safe to send back to. Only local
 * relative paths are allowed: no scheme, no protocol-relative //host, no
 * backslashes (browsers read them as slashes) and no control characters.
 */
function safe_return_path(?string $path, string $fallback = 'index.php'): string
{
    $path = str_replace(["\r", "\n", "\0"], '', trim((string)$path));
    if ($path === '' || strlen($path) > 2000) return $fallback;
    if (str_contains($path, '\\')) return $fallback;
    if (preg_match('~^(?:[a-z][a-z0-9+.\-]*:|//)~i', $path)) return $fallback;
    return $path;
}

/** True when the request reached us over HTTPS (directly or via a proxy). */
function request_is_https(): bool {
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
}

/** Absolute public URL for links in email, canonical tags and sitemaps. */
function absolute_url(string $path = ''): string
{
    if (preg_match('#^https?://#i', $path)) return $path;
    // Cron jobs and the CLI have no request host, so a configured origin wins.
    if (defined('APP_URL') && APP_URL !== '') return APP_URL . url($path);
    return (request_is_https() ? 'https' : 'http') . '://' . request_host() . url($path);
}

/** Absolute URL for the current request path and query. */
function current_absolute_url(): string {
    return (request_is_https() ? 'https' : 'http') . '://' . request_host() . (string)($_SERVER['REQUEST_URI'] ?? url('/'));
}

/** Best-effort client address (REMOTE_ADDR only; forwarded headers are spoofable). */
function client_ip(): string {
    return (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown');
}

/** True when the scope has spent its allowance inside the window; records nothing. */
function rate_limit_exceeded(PDO $pdo, string $action, int $max, int $seconds, ?string $scope = null): bool {
    $cutoff = date('Y-m-d H:i:s', time() - max(1, $seconds));
    $count = $pdo->prepare('SELECT COUNT(*) FROM rate_limits WHERE bucket = ? AND action = ? AND occurred_at >= ?');
    $count->execute([hash('sha256', $scope ?? client_ip()), $action, $cutoff]);
    return (int)$count->fetchColumn() >= $max;
}

/** Record one attempt, for limits that only count failures such as logins. */
function rate_limit_record(PDO $pdo, string $action, ?string $scope = null): void {
    $bucket = hash('sha256', $scope ?? client_ip());
    $pdo->prepare('INSERT INTO rate_limits (bucket, action) VALUES (?, ?)')->execute([$bucket, $action]);
    if (random_int(1, 200) === 1) {
        $pdo->exec('DELETE FROM rate_limits WHERE occurred_at < DATE_SUB(NOW(), INTERVAL 2 DAY)');
    }
}

/** Forget recorded attempts, e.g. after a successful login. */
function rate_limit_clear(PDO $pdo, string $action, ?string $scope = null): void {
    $pdo->prepare('DELETE FROM rate_limits WHERE bucket = ? AND action = ?')
        ->execute([hash('sha256', $scope ?? client_ip()), $action]);
}

/**
 * Count one attempt in a rolling window. Returns false when the caller has
 * already used its allowance; the caller decides what message to show.
 */
function rate_limit_attempt(PDO $pdo, string $action, int $max, int $seconds, ?string $scope = null): bool {
    if (rate_limit_exceeded($pdo, $action, $max, $seconds, $scope)) return false;
    rate_limit_record($pdo, $action, $scope);
    return true;
}

/** Human-readable cooldown used by the public forms. */
function rate_limit_message(string $what): string {
    return 'Too many ' . $what . ' attempts. Please wait a little while and try again.';
}

/* ---------- one-time account tokens ---------- */

/** Tables that hold one-time tokens; guards the table name interpolated below. */
const ONE_TIME_TOKEN_TABLES = ['email_verification_tokens', 'password_resets'];

/** Store a fresh token, invalidating any earlier one for the same account. */
function issue_one_time_token(PDO $pdo, string $table, int $userId, string $lifetimeSql): string {
    if (!in_array($table, ONE_TIME_TOKEN_TABLES, true)) throw new InvalidArgumentException('Unknown token table.');
    $token = bin2hex(random_bytes(32));
    $pdo->prepare("DELETE FROM {$table} WHERE user_id = ?")->execute([$userId]);
    $pdo->prepare("INSERT INTO {$table} (user_id, token_hash, expires_at) VALUES (?, ?, {$lifetimeSql})")
        ->execute([$userId, hash('sha256', $token)]);
    return $token;
}

/** The row for a live (unused, unexpired) token, or null. */
function one_time_token_row(PDO $pdo, string $table, string $token): ?array {
    if (!in_array($table, ONE_TIME_TOKEN_TABLES, true)) return null;
    if (!preg_match('/^[a-f0-9]{64}$/i', $token)) return null;
    $stmt = $pdo->prepare("SELECT id, user_id FROM {$table} WHERE token_hash = ? AND used_at IS NULL AND expires_at > NOW() LIMIT 1");
    $stmt->execute([hash('sha256', $token)]);
    return $stmt->fetch() ?: null;
}

/** Create and email a fresh verification token. */
function issue_email_verification(PDO $pdo, int $userId): bool {
    $userStmt = $pdo->prepare('SELECT name, email FROM users WHERE id = ?');
    $userStmt->execute([$userId]);
    $account = $userStmt->fetch();
    if (!$account) return false;

    $token = issue_one_time_token($pdo, 'email_verification_tokens', $userId, 'DATE_ADD(NOW(), INTERVAL 1 DAY)');

    $body = "Hi " . $account['name'] . ",\n\nConfirm your email address to finish setting up your Koodbook account:\n\n"
        . absolute_url('verify_email.php?token=' . urlencode($token)) . "\n\nThis link expires in 24 hours. If you did not create this account, ignore this message.\n";
    return send_app_mail((string)$account['email'], 'Confirm your Koodbook email', $body);
}

/** Mark an email verified from a one-time token. */
function verify_email_with_token(PDO $pdo, string $token): bool {
    $row = one_time_token_row($pdo, 'email_verification_tokens', $token);
    if (!$row) return false;
    $pdo->beginTransaction();
    try {
        $pdo->prepare('UPDATE email_verification_tokens SET used_at = NOW() WHERE id = ?')->execute([(int)$row['id']]);
        $pdo->prepare('UPDATE users SET email_verified_at = NOW() WHERE id = ?')->execute([(int)$row['user_id']]);
        $pdo->commit();
        return true;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function email_is_verified(array $user): bool {
    return !empty($user['email_verified_at']);
}

/** Create and email a password-reset token. Always behaves generically. */
function issue_password_reset(PDO $pdo, string $email): bool {
    $stmt = $pdo->prepare("SELECT id, name, email FROM users WHERE email = ? AND status = 'active'");
    $stmt->execute([strtolower(trim($email))]);
    $account = $stmt->fetch();
    if (!$account) return false;

    $token = issue_one_time_token($pdo, 'password_resets', (int)$account['id'], 'DATE_ADD(NOW(), INTERVAL 1 HOUR)');

    $body = "Hi " . $account['name'] . ",\n\nReset your Koodbook password using this link:\n\n"
        . absolute_url('reset_password.php?token=' . urlencode($token)) . "\n\nThis link expires in one hour. If you did not request a reset, you can ignore this message.\n";
    return send_app_mail((string)$account['email'], 'Reset your Koodbook password', $body);
}

function password_reset_token_valid(PDO $pdo, string $token): bool {
    return one_time_token_row($pdo, 'password_resets', $token) !== null;
}

/** Consume a reset token and set the new password. */
function reset_password_with_token(PDO $pdo, string $token, string $password): bool {
    if (strlen($password) < 8) return false;
    $row = one_time_token_row($pdo, 'password_resets', $token);
    if (!$row) return false;
    $pdo->beginTransaction();
    try {
        $pdo->prepare('UPDATE password_resets SET used_at = NOW() WHERE id = ?')->execute([(int)$row['id']]);
        // A reset is a recovery flow, so every existing session becomes invalid.
        $pdo->prepare('UPDATE users SET password = ?, session_version = session_version + 1 WHERE id = ?')
            ->execute([hash_password($password), (int)$row['user_id']]);
        $pdo->commit();
        return true;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function redirect(string $path): never {
    header('Location: ' . url($path));
    exit;
}

/* ---------- passwords ---------- */

/** Work factor for new hashes; verify() still accepts older, cheaper hashes. */
const PASSWORD_HASH_COST = 12;

/** Hash a new or changed password with the app's current cost. */
function hash_password(string $password): string
{
    return password_hash($password, PASSWORD_BCRYPT, ['cost' => PASSWORD_HASH_COST]);
}

/** Upgrade a stored hash right after a successful login if its cost is stale. */
function rehash_password_if_needed(PDO $pdo, int $userId, string $storedHash, string $password): void
{
    if (!password_needs_rehash($storedHash, PASSWORD_BCRYPT, ['cost' => PASSWORD_HASH_COST])) return;
    $pdo->prepare('UPDATE users SET password = ? WHERE id = ?')->execute([hash_password($password), $userId]);
}

/* ---------- email change ---------- */

/** Lower-cased valid address of at most 190 characters, or null. */
function normalise_email($raw): ?string {
    $email = strtolower(trim((string)$raw));
    if ($email === '' || mb_strlen($email) > 190 || !filter_var($email, FILTER_VALIDATE_EMAIL)) return null;
    return $email;
}

/** True when another account already uses the address. */
function email_in_use(PDO $pdo, string $email, int $exceptUserId = 0): bool {
    $stmt = $pdo->prepare('SELECT 1 FROM users WHERE email = ? AND id <> ? LIMIT 1');
    $stmt->execute([$email, $exceptUserId]);
    return (bool)$stmt->fetchColumn();
}

/** Create and email a confirmation link for a new address. */
function issue_email_change(PDO $pdo, int $userId, string $newEmail): bool {
    if (email_in_use($pdo, $newEmail, $userId)) return false;
    $stmt = $pdo->prepare('SELECT name FROM users WHERE id = ?');
    $stmt->execute([$userId]);
    $account = $stmt->fetch();
    if (!$account) return false;

    $token = bin2hex(random_bytes(32));
    $pdo->prepare('DELETE FROM email_change_tokens WHERE user_id = ?')->execute([$userId]);
    // A link for the previous address must not unlock the account any more.
    $pdo->prepare('DELETE FROM email_verification_tokens WHERE user_id = ?')->execute([$userId]);
    $pdo->prepare('INSERT INTO email_change_tokens (user_id, new_email, token_hash, expires_at) VALUES (?, ?, ?, DATE_ADD(NOW(), INTERVAL 1 DAY))')
        ->execute([$userId, $newEmail, hash('sha256', $token)]);

    $body = "Hi " . $account['name'] . ",\n\nConfirm your new email address for Koodbook:\n\n"
        . absolute_url('verify_email_change.php?token=' . urlencode($token)) . "\n\n"
        . "This link expires in 24 hours. Until you confirm it your current address stays active. If you did not ask for this change, ignore this message.\n";
    return send_app_mail($newEmail, 'Confirm your new Koodbook email', $body);
}

/**
 * Validate a password-confirmed request to change the address and email the
 * new one. Returns an error message for the form, or null once the link is
 * sent; $sentTo receives the normalised address that was mailed.
 */
function start_email_change(PDO $pdo, array $user, $newEmail, string $currentPassword, ?string &$sentTo = null): ?string
{
    $userId = (int)$user['id'];
    $address = normalise_email($newEmail);
    $stmt = $pdo->prepare('SELECT password FROM users WHERE id = ?');
    $stmt->execute([$userId]);
    $hash = (string)$stmt->fetchColumn();

    if (!rate_limit_attempt($pdo, 'email_change', 5, 3600, 'user:' . $userId)) {
        return rate_limit_message('email change');
    }
    if (!password_verify($currentPassword, $hash)) return 'Current password is incorrect.';
    if ($address === null) return 'Enter a valid email address.';
    if ($address === strtolower((string)$user['email'])) return 'That is already your email address.';
    if (email_in_use($pdo, $address, $userId)) return 'That email address is already registered.';
    if (!issue_email_change($pdo, $userId, $address)) return 'Could not send the confirmation email. Try again later.';

    $sentTo = $address;
    return null;
}

/**
 * Apply a confirmed address change and revoke every other session, so a
 * stolen cookie cannot keep using the old address.
 */
function verify_email_change_with_token(PDO $pdo, string $token): bool {
    if (!preg_match('/^[a-f0-9]{64}$/i', $token)) return false;
    $stmt = $pdo->prepare('SELECT id, user_id, new_email FROM email_change_tokens WHERE token_hash = ? AND used_at IS NULL AND expires_at > NOW() LIMIT 1');
    $stmt->execute([hash('sha256', $token)]);
    $row = $stmt->fetch();
    if (!$row) return false;
    $userId = (int)$row['user_id'];
    // Someone else may have registered the address since the link was sent.
    if (email_in_use($pdo, (string)$row['new_email'], $userId)) return false;

    $pdo->beginTransaction();
    try {
        $pdo->prepare('UPDATE email_change_tokens SET used_at = NOW() WHERE id = ?')->execute([(int)$row['id']]);
        $pdo->prepare('UPDATE users SET email = ?, email_verified_at = NOW(), session_version = session_version + 1 WHERE id = ?')
            ->execute([$row['new_email'], $userId]);
        $pdo->prepare('DELETE FROM email_change_tokens WHERE user_id = ?')->execute([$userId]);
        $pdo->prepare('DELETE FROM email_verification_tokens WHERE user_id = ?')->execute([$userId]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        return false;
    }

    // The browser that clicked the link stays signed in.
    if ((int)($_SESSION['user_id'] ?? 0) === $userId) {
        $version = $pdo->prepare('SELECT session_version FROM users WHERE id = ?');
        $version->execute([$userId]);
        $_SESSION['session_version'] = (int)$version->fetchColumn();
    }
    return true;
}

/* ---------- session revocation ---------- */

/** Store the account's current session version after a successful login. */
function session_start_version(array $account): void {
    $_SESSION['session_version'] = (int)($account['session_version'] ?? 0);
}

/**
 * Compare the version in the session with the account's stored version.
 * Sessions created before this column existed adopt the current version.
 */
function session_version_matches(array $account): bool {
    $current = (int)($account['session_version'] ?? 0);
    if (!isset($_SESSION['session_version'])) {
        $_SESSION['session_version'] = $current;
        return true;
    }
    return (int)$_SESSION['session_version'] === $current;
}

/**
 * Revoke every other signed-in session for the account. The browser making
 * the change keeps working; all other cookies stop passing current_user().
 */
function revoke_other_sessions(PDO $pdo, int $userId): void {
    $pdo->prepare('UPDATE users SET session_version = session_version + 1 WHERE id = ?')->execute([$userId]);
    $stmt = $pdo->prepare('SELECT session_version FROM users WHERE id = ?');
    $stmt->execute([$userId]);
    $_SESSION['session_version'] = (int)$stmt->fetchColumn();
}

/** Destroy the PHP session and forget it for the rest of this request. */
function end_session(): void {
    $_SESSION = [];
    if (session_status() === PHP_SESSION_ACTIVE) session_destroy();
}

function current_user(): ?array
{
    global $pdo;
    if (empty($_SESSION['user_id'])) return null;

    // A stolen cookie or a forgotten tab stops working after this long idle.
    if (isset($_SESSION['last_seen']) && time() - (int)$_SESSION['last_seen'] > SESSION_IDLE_SECONDS) {
        end_session();
        return null;
    }

    static $cached = null;
    if ($cached !== null) return $cached;

    $stmt = $pdo->prepare('SELECT id, name, email, email_verified_at, bio, headline, github_url, website_url, location, role, status, profile_picture, banner_picture, theme, email_notifications, email_notify_likes, email_notify_comments, email_notify_answers, email_notify_follows, email_notify_invites, session_version, created_at FROM users WHERE id = ?');
    $stmt->execute([(int)$_SESSION['user_id']]);
    $cached = $stmt->fetch() ?: null;
    if (!$cached) {
        unset($_SESSION['user_id']);
    } elseif (($cached['status'] ?? 'active') !== 'active') {
        // Suspended accounts are logged out everywhere.
        end_session();
        $cached = null;
    } elseif (!session_version_matches($cached)) {
        // The password or email changed, or every session was revoked.
        end_session();
        $cached = null;
    }
    if ($cached) $_SESSION['last_seen'] = time();
    return $cached;
}

/** True when the caller expects JSON (the fetch-based enhancement layer). */
function wants_json(): bool {
    return stripos($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json') !== false;
}

/** Emit a JSON payload and stop. */
function json_response(array $payload, int $status = 200): never {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

function require_login(): array {
    $user = current_user();
    if (!$user) {
        if (wants_json()) json_response(['ok' => false, 'error' => 'Your session expired. Please log in again.'], 401);
        redirect('login.php');
    }
    return $user;
}

function require_admin(): array {
    $user = require_login();
    if (($user['role'] ?? 'user') !== 'admin') {
        http_response_code(403);
        exit('Forbidden. Administrator access required.');
    }
    return $user;
}

function csrf_token(): string {
    if (empty($_SESSION['csrf_token'])) $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    return $_SESSION['csrf_token'];
}

function verify_csrf(): void {
    $token = $_POST['csrf_token'] ?? '';
    if (!is_string($token) || !hash_equals(csrf_token(), $token)) {
        if (wants_json()) json_response(['ok' => false, 'error' => 'Your session expired. Refresh the page and try again.'], 403);
        http_response_code(403);
        exit('Your session token expired. Please go back, refresh, and try again.');
    }
}

function flash(string $message, string $type = 'success'): void {
    $_SESSION['flash'] = ['message' => $message, 'type' => $type];
}

function show_flash(): void {
    if (empty($_SESSION['flash'])) return;
    $f = $_SESSION['flash'];
    unset($_SESSION['flash']);
    $isError = ($f['type'] ?? '') === 'error';
    echo '<div class="alert alert-toast ' . e($f['type']) . '" role="' . ($isError ? 'alert' : 'status') . '" data-flash-toast>';
    echo '<span class="alert-toast-text">' . e($f['message']) . '</span>';
    echo '<button type="button" class="alert-toast-close" data-flash-close aria-label="Dismiss notification">&times;</button>';
    echo '</div>';
}

function initials(string $name): string {
    $parts = preg_split('/\s+/', trim($name)) ?: [];
    $out = '';
    foreach (array_slice($parts, 0, 2) as $part) $out .= strtoupper(substr($part, 0, 1));
    return $out ?: '?';
}

/**
 * Picture for an account without one. New accounts, and anyone who removes
 * their photo, fall back to this instead of an empty circle.
 */
function default_avatar_url(): string
{
    return url('assets/default-avatar.svg');
}

/** Avatar markup: the uploaded picture, or the default one when there is none. */
function avatar_html(?string $path, string $name, string $class = 'avatar', string $attributes = ''): string
{
    $extra = $attributes !== '' ? ' ' . $attributes : '';
    if ($path && upload_is_present($path)) {
        // Avatars are small: let the browser fetch a 160px variant instead of the
        // full upload, and defer off-screen ones. Profile headers use a larger slot.
        $sizes = str_contains($class, 'avatar-xl') ? '128px' : (str_contains($class, 'avatar-small') ? '40px' : '56px');
        $srcset = image_srcset($path);
        return '<img class="' . e($class) . '" src="' . e(url($path)) . '"'
            . ($srcset !== '' ? ' srcset="' . e($srcset) . '" sizes="' . $sizes . '"' : '')
            . ' alt="' . e($name) . '"' . $extra . ' loading="lazy" decoding="async">';
    }
    return '<img class="' . e($class) . ' avatar-default" src="' . e(default_avatar_url()) . '"'
        . ' alt="' . e($name) . '"' . $extra . ' loading="lazy" decoding="async">';
}

/**
 * Validate and store the editable profile fields, then rewrite the skill list.
 * Media uploads are applied through profile_media_changes() after validation so
 * a rejected form never leaves an orphaned upload behind.
 *
 * Pass $only to save one form step at a time (the setup wizard): listed text
 * fields are written, "skills" in the list rewrites the skill list, and
 * everything else keeps its stored value. Media changes are always applied.
 * Throws RuntimeException with a user-facing message.
 */
function save_profile_fields(PDO $pdo, array $user, array $input, ?array $only = null): void
{
    $editable = ['name', 'bio', 'headline', 'github_url', 'website_url', 'location'];
    $fields = $only === null ? $editable : array_values(array_intersect($editable, $only));
    $saveSkills = $only === null || in_array('skills', $only, true);

    $text = [
        'name' => trim((string)($input['name'] ?? '')),
        'bio' => trim((string)($input['bio'] ?? '')),
        'headline' => trim((string)($input['headline'] ?? '')),
        'location' => trim((string)($input['location'] ?? '')),
        'github_url' => validate_url($input['github_url'] ?? ''),
        'website_url' => validate_url($input['website_url'] ?? ''),
    ];

    // Normal letters only: a styled font in a name, headline or bio breaks
    // search and @mentions, so the form is refused before the update runs.
    $guard = [];
    foreach (array_intersect(['name', 'bio', 'headline', 'location'], $fields) as $field) $guard[$field] = $text[$field];
    if ($saveSkills) $guard['skills'] = (string)($input['skills'] ?? '');
    if (styled_text_field($guard) !== null) throw new RuntimeException(STYLED_TEXT_MESSAGE);

    $isSaving = static fn(string $field): bool => in_array($field, $fields, true);
    $tooLong = static fn(string $field, int $max): bool => $isSaving($field) && mb_strlen($text[$field]) > $max;
    if (($isSaving('name') && $text['name'] === '')
        || $tooLong('name', 80) || $tooLong('bio', 250)
        || $tooLong('headline', 160) || $tooLong('location', 120)) {
        throw new RuntimeException('Please check field lengths.');
    }

    $changes = profile_media_changes($input);

    $columns = $fields;
    $values = array_map(static fn(string $field) => $text[$field], $fields);
    foreach ($changes as $column => $value) {
        $columns[] = $column;
        $values[] = $value;
    }
    if ($columns) {
        $values[] = (int)$user['id'];
        $pdo->prepare('UPDATE users SET ' . implode(' = ?, ', $columns) . ' = ? WHERE id = ?')->execute($values);
    }

    if (!$saveSkills) return;

    $skills = trim((string)($input['skills'] ?? ''));
    $pdo->prepare('DELETE FROM user_skills WHERE user_id = ?')->execute([(int)$user['id']]);
    $insert = $pdo->prepare('INSERT IGNORE INTO user_skills (user_id, skill_name) VALUES (?, ?)');
    foreach (preg_split('/[,;]+/', $skills) ?: [] as $skill) {
        $skill = trim($skill);
        if ($skill !== '' && mb_strlen($skill) <= 40) $insert->execute([(int)$user['id'], $skill]);
    }
}

/**
 * True while a profile still has nothing to show: no photo and no headline or
 * bio. Used to route a freshly verified account into the setup wizard once.
 */
function profile_setup_needed(array $user): bool {
    return empty($user['profile_picture'])
        && trim((string)($user['headline'] ?? '')) === ''
        && trim((string)($user['bio'] ?? '')) === '';
}

/**
 * Uploaded or removed profile photo/header for a submitted form.
 * Returns only the columns that actually change, so a plain text edit leaves
 * the existing images untouched.
 */
function profile_media_changes(array $input): array
{
    $changes = [];

    $banner = upload_image('banner_picture');
    if ($banner) $changes['banner_picture'] = $banner;
    elseif (!empty($input['remove_banner'])) $changes['banner_picture'] = null;

    $picture = upload_image('profile_picture');
    if ($picture) $changes['profile_picture'] = $picture;
    elseif (!empty($input['remove_photo'])) $changes['profile_picture'] = null;

    return $changes;
}

/** Validate one uploaded image; returns its file extension. */
function image_upload_extension(array $file): string {
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) throw new RuntimeException('Image upload failed.');
    if (($file['size'] ?? 0) > 5 * 1024 * 1024) throw new RuntimeException('Each image must be 5MB or smaller.');

    $tmp = (string)($file['tmp_name'] ?? '');
    if ($tmp === '' || !is_uploaded_file($tmp)) throw new RuntimeException('Image upload failed.');

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->file($tmp);
    $allowed = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'];
    if (!isset($allowed[$mime])) throw new RuntimeException('Only JPG, PNG, WEBP, and GIF images are allowed.');
    $info = @getimagesize($tmp);
    if (!$info || empty($info[0]) || empty($info[1])) throw new RuntimeException('That image could not be read.');
    if ($info[0] > 8000 || $info[1] > 8000 || ($info[0] * $info[1]) > 40_000_000) {
        throw new RuntimeException('Images must be smaller than 8000×8000 pixels.');
    }
    return $allowed[$mime];
}

function store_uploaded_image(array $file, string $folder = 'uploads', ?string $extension = null): string {
    $ext = $extension ?? image_upload_extension($file);
    $dir = __DIR__ . '/../' . $folder;
    if (!is_dir($dir)) mkdir($dir, 0755, true);
    $name = bin2hex(random_bytes(16)) . '.' . $ext;
    $absolute = $dir . '/' . $name;
    if (!move_uploaded_file($file['tmp_name'], $absolute)) {
        throw new RuntimeException('Could not save uploaded image.');
    }
    normalise_image_orientation($absolute);
    limit_image_dimensions($absolute, 2000);
    generate_image_variants($folder . '/' . $name);
    return $folder . '/' . $name;
}

/** Absolute filesystem path for a project-relative upload. */
function upload_absolute_path(string $path): string {
    return __DIR__ . '/../' . ltrim(str_replace('\\', '/', $path), '/');
}

/**
 * Rewrite a JPEG whose camera EXIF Orientation says it is rotated, so phones
 * stop producing sideways photos in browsers that ignore the tag. The saved
 * file carries no EXIF, so a second pass does nothing.
 */
function normalise_image_orientation(string $absolutePath): bool
{
    if (!is_file($absolutePath) || !function_exists('exif_read_data') || !function_exists('imagerotate')) return false;
    $info = @getimagesize($absolutePath);
    if (!$info || ($info['mime'] ?? '') !== 'image/jpeg') return false;
    $exif = @exif_read_data($absolutePath);
    $orientation = (int)($exif['Orientation'] ?? 1);
    if ($orientation < 2 || $orientation > 8) return false;

    $data = @file_get_contents($absolutePath);
    $src = $data !== false ? @imagecreatefromstring($data) : false;
    if (!$src) return false;

    $flipped = false;
    switch ($orientation) {
        case 2: imageflip($src, IMG_FLIP_HORIZONTAL); $flipped = true; break;
        case 3: $src = imagerotate($src, 180, 0) ?: $src; break;
        case 4: imageflip($src, IMG_FLIP_VERTICAL); $flipped = true; break;
        case 5:
        case 7:
            $src = imagerotate($src, $orientation === 5 ? -90 : 90, 0) ?: $src;
            imageflip($src, IMG_FLIP_HORIZONTAL);
            $flipped = true;
            break;
        case 6: $src = imagerotate($src, -90, 0) ?: $src; break;
        case 8: $src = imagerotate($src, 90, 0) ?: $src; break;
    }

    $saved = imagejpeg($src, $absolutePath, 85);
    imagedestroy($src);
    return (bool)($saved || $flipped);
}

/** Human-readable byte size for the admin media page. */
function format_bytes(int $bytes): string
{
    if ($bytes < 1024) return $bytes . ' B';
    $units = ['KB', 'MB', 'GB', 'TB'];
    $value = $bytes / 1024;
    foreach ($units as $unit) {
        if ($value < 1024 || $unit === 'TB') return round($value, $value < 10 ? 1 : 0) . ' ' . $unit;
        $value /= 1024;
    }
    return $bytes . ' B';
}

/** Shrink oversized originals; GIFs are left untouched to preserve animation. */
function limit_image_dimensions(string $absolutePath, int $maxDimension = 2000): void {
    if (!is_file($absolutePath) || !function_exists('imagecreatefromstring')) return;
    $info = @getimagesize($absolutePath);
    if (!$info || empty($info[0]) || empty($info[1])) return;
    $mime = $info['mime'] ?? '';
    if ($mime === 'image/gif') return;
    if ($info[0] <= $maxDimension && $info[1] <= $maxDimension) return;

    $data = @file_get_contents($absolutePath);
    $src = $data !== false ? @imagecreatefromstring($data) : false;
    if (!$src) return;
    $scale = min($maxDimension / $info[0], $maxDimension / $info[1]);
    $width = max(1, (int)round($info[0] * $scale));
    $height = max(1, (int)round($info[1] * $scale));
    $dst = imagescale($src, $width, $height, IMG_BILINEAR_FIXED);
    if ($dst) {
        if (in_array($mime, ['image/png', 'image/webp'], true)) {
            imagealphablending($dst, false);
            imagesavealpha($dst, true);
        }
        match ($mime) {
            'image/jpeg' => imagejpeg($dst, $absolutePath, 85),
            'image/png' => imagepng($dst, $absolutePath, 6),
            'image/webp' => imagewebp($dst, $absolutePath, 85),
            default => null,
        };
        imagedestroy($dst);
    }
    imagedestroy($src);
}

const IMAGE_VARIANT_WIDTHS = [160, 480, 960, 1440];

/** Path of a generated WebP variant, whether or not it exists yet. */
function image_variant_relative_path(string $relativePath, int $width): string
{
    return preg_replace('/\.[^.]+$/', '', $relativePath) . '-' . $width . '.webp';
}

/** Generate small WebP variants beside an upload, once. */
function generate_image_variants(string $relativePath): array {
    $absolute = upload_absolute_path($relativePath);
    if (!is_file($absolute) || !function_exists('imagewebp')) return [];
    $info = @getimagesize($absolute);
    if (!$info || empty($info[0]) || empty($info[1])) return [];
    if (($info['mime'] ?? '') === 'image/gif') return [];
    $extension = strtolower(pathinfo($absolute, PATHINFO_EXTENSION));
    $base = preg_replace('/\.[^.]+$/', '', $absolute);
    $made = [];
    foreach (IMAGE_VARIANT_WIDTHS as $target) {
        if ($info[0] <= $target) continue;
        $variant = $base . '-' . $target . '.webp';
        if (!is_file($variant)) {
            $src = @imagecreatefromstring((string)@file_get_contents($absolute));
            if (!$src) continue;
            $resized = imagescale($src, $target, -1, IMG_BILINEAR_FIXED);
            if ($resized) {
                if (in_array($extension, ['png', 'webp'], true)) {
                    imagealphablending($resized, false);
                    imagesavealpha($resized, true);
                }
                @imagewebp($resized, $variant, 80);
                imagedestroy($resized);
            }
            imagedestroy($src);
        }
        if (is_file($variant)) $made[$target] = $variant;
    }
    return $made;
}

/**
 * Generate variants for uploads that predate them. Returns how many files
 * were inspected and how many now have variants. Run from the CLI.
 */
function backfill_image_variants(string $folder = 'uploads'): array {
    $relativeFolder = trim(str_replace('\\', '/', $folder), '/');
    $root = __DIR__ . '/../' . $relativeFolder;
    $summary = ['scanned' => 0, 'with_variants' => 0];
    if ($relativeFolder === '' || !is_dir($root)) return $summary;

    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        if (!$file->isFile()) continue;
        $extension = strtolower($file->getExtension());
        if (!in_array($extension, ['jpg', 'jpeg', 'png', 'webp'], true)) continue;
        // Skip the generated files themselves.
        if (preg_match('/-\d+\.webp$/i', $file->getFilename())) continue;
        $summary['scanned']++;
        $relativePath = $relativeFolder . '/' . str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
        if (generate_image_variants($relativePath)) $summary['with_variants']++;
    }
    return $summary;
}

/**
 * Upload paths the database still points at: post covers, extra post images,
 * profile photos and profile headers, as project-relative paths.
 */
function referenced_upload_paths(PDO $pdo): array
{
    $paths = [];
    $queries = [
        "SELECT image AS path FROM posts WHERE image IS NOT NULL AND image <> ''",
        'SELECT image_path AS path FROM post_images',
        "SELECT profile_picture AS path FROM users WHERE profile_picture IS NOT NULL AND profile_picture <> ''",
        "SELECT banner_picture AS path FROM users WHERE banner_picture IS NOT NULL AND banner_picture <> ''",
        "SELECT attachment_path AS path FROM messages WHERE attachment_path IS NOT NULL AND attachment_path <> ''",
        "SELECT path FROM message_attachments WHERE path <> ''",
    ];
    foreach ($queries as $sql) {
        foreach ($pdo->query($sql) as $row) {
            $path = ltrim(str_replace('\\', '/', (string)$row['path']), '/');
            if ($path !== '') $paths[$path] = true;
        }
    }
    return $paths;
}

/**
 * Walk an upload folder and decide which files belong to a database row.
 * A responsive variant (name-480.webp) is part of its original, so it is kept
 * whenever the original is used. Dotfiles such as .htaccess are ignored.
 *
 * Returns the files on disk, the paths that are referenced, the orphaned files
 * (name => size and mtime) and the referenced paths whose file is missing.
 * Read-only; prune_orphaned_uploads() is the deleting counterpart.
 */
function audit_uploads(PDO $pdo, string $folder = 'uploads'): array
{
    $relativeFolder = trim(str_replace('\\', '/', $folder), '/');
    $root = __DIR__ . '/../' . $relativeFolder;
    $referenced = referenced_upload_paths($pdo);
    $result = [
        'files' => 0,
        'bytes' => 0,
        'referenced_files' => 0,
        'referenced_bytes' => 0,
        'orphaned' => [],
        'orphaned_bytes' => 0,
        'missing' => [],
    ];
    if ($relativeFolder !== '' && is_dir($root)) {
        $stems = [];
        foreach ($referenced as $path => $_) {
            // A GIPHY GIF is embedded from its own CDN and has no file on disk.
            if (preg_match('~^https://~i', $path)) continue;
            $stems[preg_replace('/\.[^.]+$/', '', $path)] = true;
            if (!is_file(upload_absolute_path($path))) $result['missing'][] = $path;
        }

        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (!$file->isFile() || str_starts_with($file->getFilename(), '.')) continue;
            $path = $relativeFolder . '/' . str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
            $size = (int)$file->getSize();
            $isReferenced = isset($referenced[$path]);
            if (!$isReferenced && preg_match('/^(.*)-\d+\.webp$/i', $path, $m)) {
                $isReferenced = isset($stems[$m[1]]);
            }
            $result['files']++;
            $result['bytes'] += $size;
            if ($isReferenced) {
                $result['referenced_files']++;
                $result['referenced_bytes'] += $size;
            } else {
                $result['orphaned'][$path] = ['size' => $size, 'modified' => (int)$file->getMTime()];
                $result['orphaned_bytes'] += $size;
            }
        }
    }
    return $result;
}

/**
 * Delete uploads no database row points at. Dry run by default.
 * Files modified within $minAgeSeconds are skipped so an upload that is still
 * being attached to a draft is not removed. Missing database references are
 * reported, never repaired, because the rows are the source of truth.
 */
function prune_orphaned_uploads(PDO $pdo, string $folder = 'uploads', bool $apply = false, int $minAgeSeconds = 86400): array
{
    $audit = audit_uploads($pdo, $folder);
    $now = time();
    $summary = [
        'apply' => $apply,
        'deleted' => [],
        'deleted_bytes' => 0,
        'kept_recent' => [],
        'failed' => [],
        'orphaned_bytes' => $audit['orphaned_bytes'],
        'missing' => $audit['missing'],
    ];
    foreach ($audit['orphaned'] as $path => $file) {
        if ($now - (int)$file['modified'] < $minAgeSeconds) {
            $summary['kept_recent'][] = $path;
            continue;
        }
        if ($apply && !@unlink(upload_absolute_path($path))) {
            $summary['failed'][] = $path;
            continue;
        }
        $summary['deleted'][$path] = (int)$file['size'];
        $summary['deleted_bytes'] += (int)$file['size'];
    }
    return $summary;
}

/**
 * Disk use per account: post covers and extra images count for the author,
 * profile photos and headers for that account. Variants count with their
 * original. Returns totals plus one row per user with files > 0.
 */
function upload_disk_usage(PDO $pdo, string $folder = 'uploads'): array
{
    $relativeFolder = trim(str_replace('\\', '/', $folder), '/');
    $root = __DIR__ . '/../' . $relativeFolder;
    $usage = ['total_files' => 0, 'total_bytes' => 0, 'orphaned_files' => 0, 'orphaned_bytes' => 0, 'users' => []];
    if ($relativeFolder === '' || !is_dir($root)) return $usage;

    $owners = [];
    $own = static function ($rows, string $column) use (&$owners, $relativeFolder): void {
        foreach ($rows as $row) {
            $path = ltrim(str_replace('\\', '/', (string)$row[$column]), '/');
            if ($path === '' || !str_starts_with($path, $relativeFolder . '/')) continue;
            $owners[$path] = (int)$row['user_id'];
        }
    };
    $own($pdo->query("SELECT user_id, image AS path FROM posts WHERE image IS NOT NULL AND image <> ''")->fetchAll(), 'path');
    $own($pdo->query('SELECT p.user_id, pi.image_path AS path FROM post_images pi JOIN posts p ON p.id = pi.post_id')->fetchAll(), 'path');
    $own($pdo->query("SELECT id AS user_id, profile_picture AS path FROM users WHERE profile_picture IS NOT NULL AND profile_picture <> ''")->fetchAll(), 'path');
    $own($pdo->query("SELECT id AS user_id, banner_picture AS path FROM users WHERE banner_picture IS NOT NULL AND banner_picture <> ''")->fetchAll(), 'path');

    $stems = [];
    foreach ($owners as $path => $userId) $stems[preg_replace('/\.[^.]+$/', '', $path)] = $userId;

    $names = [];
    foreach ($pdo->query('SELECT id, name FROM users') as $row) $names[(int)$row['id']] = (string)$row['name'];

    $totals = [];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        if (!$file->isFile() || str_starts_with($file->getFilename(), '.')) continue;
        $path = $relativeFolder . '/' . str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
        $size = (int)$file->getSize();
        $owner = $owners[$path] ?? (preg_match('/^(.*)-\d+\.webp$/i', $path, $m) ? ($stems[$m[1]] ?? null) : null);
        $usage['total_files']++;
        $usage['total_bytes'] += $size;
        if ($owner === null) {
            $usage['orphaned_files']++;
            $usage['orphaned_bytes'] += $size;
            continue;
        }
        $totals[$owner] ??= ['id' => $owner, 'name' => $names[$owner] ?? '#' . $owner, 'files' => 0, 'bytes' => 0];
        $totals[$owner]['files']++;
        $totals[$owner]['bytes'] += $size;
    }

    usort($totals, static fn(array $a, array $b) => $b['bytes'] <=> $a['bytes']);
    $usage['users'] = $totals;
    return $usage;
}

/** srcset entries for an upload: existing variants plus the original. Read-only. */
function image_srcset(string $relativePath, ?array $info = null): string {
    if ($info === null) {
        $absolute = upload_absolute_path($relativePath);
        $info = is_file($absolute) ? @getimagesize($absolute) : false;
    }
    $entries = [];
    foreach (IMAGE_VARIANT_WIDTHS as $width) {
        $variant = image_variant_relative_path($relativePath, $width);
        if (is_file(upload_absolute_path($variant))) {
            $entries[] = url($variant) . ' ' . $width . 'w';
        }
    }
    if ($info && !empty($info[0])) $entries[] = url($relativePath) . ' ' . (int)$info[0] . 'w';
    return implode(', ', $entries);
}

/** Responsive <img> markup for a post upload. */
/**
 * True when an upload still exists: remote links count as present, local ones
 * are checked on disk. A row can outlive its file when the uploads folder is
 * not on persistent storage, and an empty tag beats a broken image.
 */
function upload_is_present(?string $path): bool {
    if ($path === null || $path === '') return false;
    if (preg_match('~^https?://~i', $path)) return true;
    return is_file(upload_absolute_path($path));
}

function responsive_image_tag(string $path, string $alt, string $sizes = '(max-width: 768px) 100vw, 640px', bool $eager = false): string {
    if (!upload_is_present($path)) return '';
    $absolute = upload_absolute_path($path);
    $info = is_file($absolute) ? @getimagesize($absolute) : false;
    $dimensions = $info ? ' width="' . (int)$info[0] . '" height="' . (int)$info[1] . '"' : '';
    $srcset = image_srcset($path, $info ?: null);
    return '<img src="' . e(url($path)) . '"'
        . ($srcset !== '' ? ' srcset="' . e($srcset) . '"' : '')
        . ' sizes="' . e($sizes) . '"'
        . $dimensions
        . ' alt="' . e($alt) . '" loading="' . ($eager ? 'eager' : 'lazy') . '" decoding="async"'
        . ($eager ? ' fetchpriority="high"' : '') . '>';
}

/** Selected files for a field, as a list (supports images[] and a single image). */
function uploaded_files_keyed(string $field): array {
    $raw = $_FILES[$field] ?? null;
    if (!$raw) return [];
    if (!is_array($raw['name'] ?? null)) {
        return ($raw['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE ? [] : [$raw];
    }
    $files = [];
    foreach ($raw['name'] as $i => $name) {
        if (is_array($name) || ($raw['error'][$i] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) continue;
        $files[$i] = [
            'name' => $name,
            'type' => $raw['type'][$i] ?? '',
            'tmp_name' => $raw['tmp_name'][$i] ?? '',
            'error' => $raw['error'][$i] ?? UPLOAD_ERR_NO_FILE,
            'size' => $raw['size'][$i] ?? 0,
        ];
    }
    return $files;
}

/** Selected files for a field, as a list, in the order they were picked. */
function uploaded_files(string $field): array {
    return array_values(uploaded_files_keyed($field));
}

/** Upload a single image field; returns its path or null. */
function upload_image(string $field, string $folder = 'uploads'): ?string {
    $files = uploaded_files($field);
    return $files ? store_uploaded_image($files[0], $folder) : null;
}

/**
 * Upload every image in a field (images[] or a single image).
 * All files are validated before any are moved, so one bad file stores nothing.
 */
function upload_images(string $field, string $folder = 'uploads', int $max = 6): array {
    $files = uploaded_files($field);
    if (count($files) > $max) throw new RuntimeException('You can attach up to ' . $max . ' images.');
    $extensions = [];
    foreach ($files as $i => $file) $extensions[$i] = image_upload_extension($file);
    $paths = [];
    foreach ($files as $i => $file) $paths[] = store_uploaded_image($file, $folder, $extensions[$i]);
    return $paths;
}

/** Cover image first, then the extra images, without duplicates. */
function merge_image_paths(?string $cover, array $extra): array {
    $paths = $cover ? [$cover] : [];
    foreach ($extra as $path) {
        if (!in_array($path, $paths, true)) $paths[] = $path;
    }
    return $paths;
}

/** Store a post's extra images; the first path is the cover and lives in posts.image. */
function save_post_images(PDO $pdo, int $postId, array $imagePaths): void {
    $paths = array_slice(array_values($imagePaths), 1);
    if (!$paths) return;
    $stmt = $pdo->prepare('INSERT INTO post_images (post_id, image_path, position) VALUES (?, ?, ?)');
    foreach ($paths as $i => $path) $stmt->execute([$postId, $path, $i]);
}

/** All image paths for one post, cover image first. */
function post_image_paths(PDO $pdo, array $post): array {
    $extra = [];
    if (!empty($post['id'])) {
        $stmt = $pdo->prepare('SELECT image_path FROM post_images WHERE post_id = ? ORDER BY position, id');
        $stmt->execute([(int)$post['id']]);
        $extra = $stmt->fetchAll(PDO::FETCH_COLUMN);
    }
    return merge_image_paths($post['image'] ?? null, $extra);
}

/* ---------- reputation ---------- */

/** Points per kind of contribution. */
const REPUTATION_WEIGHTS = ['post_likes' => 2, 'answer_votes' => 3, 'accepted_answers' => 5, 'answers' => 2];

/**
 * Reputation earned from other people: likes on your posts, votes on your
 * answers, accepted answers, and answers written. Private/self activity does
 * not count beyond the post existing.
 */
function user_reputation(PDO $pdo, int $userId): array
{
    $reputation = ['score' => 0, 'post_likes' => 0, 'answer_votes' => 0, 'accepted_answers' => 0, 'answers' => 0];
    if ($userId <= 0) return $reputation;
    $stmt = $pdo->prepare('SELECT
        (SELECT COUNT(*) FROM likes l JOIN posts p ON p.id = l.post_id WHERE p.user_id = ?) AS post_likes,
        (SELECT COUNT(*) FROM answer_votes av JOIN answers a ON a.id = av.answer_id WHERE a.user_id = ?) AS answer_votes,
        (SELECT COUNT(*) FROM posts p WHERE p.user_id = ? AND p.accepted_answer_id IS NOT NULL) AS accepted_answers,
        (SELECT COUNT(*) FROM answers a WHERE a.user_id = ?) AS answers');
    $stmt->execute([$userId, $userId, $userId, $userId]);
    $row = $stmt->fetch() ?: [];
    foreach (array_keys(REPUTATION_WEIGHTS) as $key) {
        $reputation[$key] = (int)($row[$key] ?? 0);
    }
    foreach (REPUTATION_WEIGHTS as $key => $weight) $reputation['score'] += $reputation[$key] * $weight;
    return $reputation;
}

/** Short label shown beside the score. */
function reputation_tier(int $score): string
{
    return match (true) {
        $score >= 200 => 'Veteran',
        $score >= 75 => 'Trusted',
        $score >= 25 => 'Regular',
        $score >= 5 => 'Contributor',
        default => 'Newcomer',
    };
}

/* ---------- tag following ---------- */

/** Followed tags for an account, newest topics first by name. */
function followed_tags(PDO $pdo, int $userId, int $limit = 15): array
{
    if ($userId <= 0) return [];
    $stmt = $pdo->prepare('SELECT t.id, t.name, t.slug,
            (SELECT COUNT(*) FROM post_tags pt WHERE pt.tag_id = t.id) AS posts
        FROM tag_follows tf JOIN tags t ON t.id = tf.tag_id
        WHERE tf.user_id = ? ORDER BY t.name LIMIT ' . max(1, $limit));
    $stmt->execute([$userId]);
    return $stmt->fetchAll();
}

function is_following_tag(PDO $pdo, int $userId, int $tagId): bool
{
    if ($userId <= 0 || $tagId <= 0) return false;
    $stmt = $pdo->prepare('SELECT 1 FROM tag_follows WHERE user_id = ? AND tag_id = ?');
    $stmt->execute([$userId, $tagId]);
    return (bool)$stmt->fetchColumn();
}

function tag_follower_count(PDO $pdo, int $tagId): int
{
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM tag_follows WHERE tag_id = ?');
    $stmt->execute([$tagId]);
    return (int)$stmt->fetchColumn();
}

/** Toggle following a tag; returns true when the account now follows it. */
function toggle_tag_follow(PDO $pdo, int $userId, int $tagId): bool
{
    if ($userId <= 0 || $tagId <= 0) return false;
    $remove = $pdo->prepare('DELETE FROM tag_follows WHERE user_id = ? AND tag_id = ?');
    $remove->execute([$userId, $tagId]);
    if ($remove->rowCount() > 0) return false;
    $pdo->prepare('INSERT IGNORE INTO tag_follows (user_id, tag_id) VALUES (?, ?)')->execute([$userId, $tagId]);
    return true;
}

/**
 * WHERE fragment for a signed-in feed: the viewer's own posts, posts from
 * people they follow, and posts carrying a tag they follow. Aliases p/follows/
 * post_tags/tag_follows, so pair it with the posts table aliased as p.
 * Returns [sql, params]; everyone's posts when there is no viewer.
 */
function feed_scope_sql(?array $viewer): array
{
    $userId = (int)($viewer['id'] ?? 0);
    if ($userId <= 0) return ['1=1', []];
    return [
        '(p.user_id = ? OR EXISTS (SELECT 1 FROM follows f WHERE f.follower_id = ? AND f.followed_id = p.user_id)'
        . ' OR EXISTS (SELECT 1 FROM post_tags ptf JOIN tag_follows tf ON tf.tag_id = ptf.tag_id WHERE ptf.post_id = p.id AND tf.user_id = ?))',
        [$userId, $userId, $userId],
    ];
}

/* ---------- post visibility ---------- */

const POST_VISIBILITIES = ['public' => 'Public', 'followers' => 'Followers', 'private' => 'Only me'];

/** Coerce a submitted value to a known visibility. */
function normalise_visibility($raw): string {
    $value = is_string($raw) ? trim($raw) : '';
    return isset(POST_VISIBILITIES[$value]) ? $value : 'public';
}

/** <option> list for a visibility <select>. */
function visibility_options(string $selected = 'public'): void {
    foreach (POST_VISIBILITIES as $value => $label) {
        echo '<option value="' . e($value) . '"' . ($value === $selected ? ' selected' : '') . '>' . e($label) . '</option>';
    }
}

/** SQL limiting posts (alias) to those the viewer may see, plus its params. */
function post_visibility_sql(?array $viewer, string $alias = 'p'): array {
    if (!$viewer) return [$alias . ".visibility = 'public'", []];
    $viewerId = (int)$viewer['id'];
    return [
        '(' . $alias . ".visibility = 'public' OR " . $alias . '.user_id = ? OR (' . $alias
            . ".visibility = 'followers' AND EXISTS (SELECT 1 FROM follows fv WHERE fv.follower_id = ? AND fv.followed_id = " . $alias . '.user_id)))',
        [$viewerId, $viewerId],
    ];
}

/** Whether one fetched post row is visible to the viewer. */
function can_view_post(PDO $pdo, array $post, ?array $viewer): bool {
    $visibility = $post['visibility'] ?? 'public';
    if ($visibility === 'public') return true;
    if (!$viewer) return false;
    if ((int)$viewer['id'] === (int)($post['user_id'] ?? 0)) return true;
    if ($visibility !== 'followers') return false;
    $stmt = $pdo->prepare('SELECT 1 FROM follows WHERE follower_id = ? AND followed_id = ?');
    $stmt->execute([(int)$viewer['id'], (int)$post['user_id']]);
    return (bool)$stmt->fetchColumn();
}

/** Pill marking a non-public post. */
function visibility_pill(array $post): void {
    $visibility = $post['visibility'] ?? 'public';
    if ($visibility === 'public') return;
    echo '<span class="type-pill visibility-pill">' . e(POST_VISIBILITIES[$visibility] ?? $visibility) . '</span>';
}

function time_ago(string $datetime): string {
    $seconds = max(0, time() - strtotime($datetime));
    if ($seconds < 60) return 'Just now';
    if ($seconds < 3600) return floor($seconds / 60) . 'm';
    if ($seconds < 86400) return floor($seconds / 3600) . 'h';
    if ($seconds < 604800) return floor($seconds / 86400) . 'd';
    return date('M j, Y', strtotime($datetime));
}

/* ---------- validation helpers ---------- */

/** Validate an http(s) URL; returns normalized URL or null. */
function validate_url(?string $raw): ?string {
    $raw = trim((string)$raw);
    if ($raw === '') return null;
    if (!preg_match('#^https?://#i', $raw)) $raw = 'https://' . $raw;
    if (mb_strlen($raw) > 255) return null;
    $parts = parse_url($raw);
    if (!$parts || empty($parts['host']) || !filter_var($raw, FILTER_VALIDATE_URL)) return null;
    if (!preg_match('/^[a-z0-9.-]+(:\d+)?$/i', $parts['host'])) return null;
    return $raw;
}

/**
 * Get or create tags from a comma-separated string; returns tag ids.
 *
 * Tag names are displayed as proper nouns, so the first letter the author typed
 * is upper-cased ("php" becomes "Php"). Slugs are lower-cased regardless, so
 * "PHP", "php" and "Php" all resolve to the same tag; when the stored row still
 * has a lower-case name it is upgraded in place, which also tidies legacy tags
 * the first time someone uses them again.
 */
function sync_post_tags(PDO $pdo, int $postId, string $tagString): void {
    $pdo->prepare('DELETE FROM post_tags WHERE post_id = ?')->execute([$postId]);
    $raw = preg_split('/[,;]+/', $tagString) ?: [];
    $seen = [];
    $insertTag = $pdo->prepare('INSERT IGNORE INTO tags (name, slug) VALUES (?, ?)');
    $lookup = $pdo->prepare('SELECT id, name FROM tags WHERE slug = ?');
    $rename = $pdo->prepare('UPDATE tags SET name = ? WHERE id = ?');
    $link = $pdo->prepare('INSERT IGNORE INTO post_tags (post_id, tag_id) VALUES (?, ?)');
    foreach ($raw as $item) {
        $name = trim($item);
        if ($name === '' || mb_strlen($name) > 60) continue;
        $name = mb_substr($name, 0, 60);
        $first = mb_substr($name, 0, 1);
        if ($first !== '' && mb_strtoupper($first) !== $first) {
            $name = mb_strtoupper($first) . mb_substr($name, 1);
        }
        $slug = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($name)), '-');
        if ($slug === '' || isset($seen[$slug])) continue;
        $seen[$slug] = true;
        $insertTag->execute([$name, $slug]);
        $lookup->execute([$slug]);
        $tag = $lookup->fetch();
        if (!$tag) continue;
        // Only lift rows that still start lower-case; "PHP" or "iOS" stay as
        // they are, so a reassignment never degrades an existing acronym.
        $storedFirst = mb_substr((string)$tag['name'], 0, 1);
        if ($storedFirst !== '' && mb_strtoupper($storedFirst) !== $storedFirst) {
            $rename->execute([$name, (int)$tag['id']]);
        }
        $link->execute([$postId, (int)$tag['id']]);
    }
}

/** Read tag string for a post. */
function post_tags_string(PDO $pdo, int $postId): string {
    $stmt = $pdo->prepare('SELECT t.name FROM tags t JOIN post_tags pt ON pt.tag_id = t.id WHERE pt.post_id = ? ORDER BY t.name');
    $stmt->execute([$postId]);
    return implode(', ', array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
}

/** Attach every image path to a list of posts (adds 'images' array to each). */
function attach_images(PDO $pdo, array $posts): array {
    if (!$posts) return $posts;
    $ids = array_map('intval', array_column($posts, 'id'));
    $marks = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $pdo->prepare("SELECT post_id, image_path FROM post_images WHERE post_id IN ($marks) ORDER BY position, id");
    $stmt->execute($ids);
    $byPost = [];
    foreach ($stmt->fetchAll() as $row) $byPost[(int)$row['post_id']][] = $row['image_path'];
    foreach ($posts as &$p) {
        $p['images'] = merge_image_paths($p['image'] ?? null, $byPost[(int)$p['id']] ?? []);
    }
    unset($p);
    return $posts;
}

/**
 * Tags, images and the viewer's like/bookmark state for a post detail page.
 * Detail pages share this so every type renders the same data.
 */
function hydrate_post_view(PDO $pdo, array $post, ?array $viewer): array {
    $postId = (int)($post['id'] ?? 0);
    $tagStmt = $pdo->prepare('SELECT t.name, t.slug FROM tags t JOIN post_tags pt ON pt.tag_id = t.id WHERE pt.post_id = ? ORDER BY t.name');
    $tagStmt->execute([$postId]);
    $post['tags'] = $tagStmt->fetchAll();
    $post['images'] = post_image_paths($pdo, $post);
    $post['liked_by_me'] = false;
    $post['bookmarked_by_me'] = false;
    if ($viewer) {
        $like = $pdo->prepare('SELECT 1 FROM likes WHERE post_id = ? AND user_id = ?');
        $like->execute([$postId, (int)$viewer['id']]);
        $bookmark = $pdo->prepare('SELECT 1 FROM post_bookmarks WHERE post_id = ? AND user_id = ?');
        $bookmark->execute([$postId, (int)$viewer['id']]);
        $post['liked_by_me'] = (bool)$like->fetchColumn();
        $post['bookmarked_by_me'] = (bool)$bookmark->fetchColumn();
    }
    return $post;
}

/**
 * Title, description, canonical URL, Open Graph fields and robots value for a
 * post detail page.
 */
function post_page_meta(array $post, string $pageFile, string $titleFallback, string $descriptionFallback): array {
    $description = trim(strip_tags(render_markdown((string)($post['content'] ?? ''))));
    // Share cards get the first picture that still exists, never a dead link.
    $ogImage = '';
    foreach (merge_image_paths($post['image'] ?? null, $post['images'] ?? []) as $candidate) {
        if (upload_is_present((string)$candidate)) { $ogImage = (string)$candidate; break; }
    }
    return [
        'title' => trim((string)($post['title'] ?? '')) !== '' ? $post['title'] : $titleFallback,
        'description' => mb_strimwidth($description !== '' ? $description : $descriptionFallback, 0, 200, '…'),
        'canonical' => absolute_url($pageFile . '?id=' . (int)($post['id'] ?? 0)),
        'og_type' => 'article',
        'og_image' => $ogImage,
        'robots' => ($post['visibility'] ?? 'public') === 'public' ? 'index, follow' : 'noindex, nofollow',
    ];
}

/** Attach tags data to a list of posts (adds 'tags' array to each). */
function attach_tags(PDO $pdo, array $posts): array {
    if (!$posts) return $posts;
    $ids = array_map('intval', array_column($posts, 'id'));
    $marks = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $pdo->prepare("SELECT pt.post_id, t.name, t.slug FROM post_tags pt JOIN tags t ON t.id = pt.tag_id WHERE pt.post_id IN ($marks) ORDER BY t.name");
    $stmt->execute($ids);
    $byPost = [];
    foreach ($stmt->fetchAll() as $row) $byPost[(int)$row['post_id']][] = ['name' => $row['name'], 'slug' => $row['slug']];
    foreach ($posts as &$p) $p['tags'] = $byPost[(int)$p['id']] ?? [];
    unset($p);
    return $posts;
}

/* ---------- notifications ---------- */

function create_notification(PDO $pdo, int $recipientId, int $actorId, string $type, ?int $postId = null, ?int $commentId = null, ?int $answerId = null): void {
    if ($recipientId <= 0 || $recipientId === $actorId) return;
    $stmt = $pdo->prepare('INSERT INTO notifications (recipient_id, actor_id, type, post_id, comment_id, answer_id) VALUES (?, ?, ?, ?, ?, ?)');
    $stmt->execute([$recipientId, $actorId, $type, $postId, $commentId, $answerId]);
    // Mirrored by email for recipients who opted in; sending never throws.
    send_notification_email($pdo, $recipientId, $actorId, $type, $postId, $commentId, $answerId);
}

/**
 * Greet a brand new account in their notification centre. The text lives on
 * the notification itself (there is no post to point at) and the row renders
 * as a message from Koodbook rather than from the account itself.
 */
function create_welcome_notification(PDO $pdo, int $userId): void
{
    if ($userId <= 0) return;
    $pdo->prepare("INSERT INTO notifications (recipient_id, actor_id, type, message) VALUES (?, ?, 'welcome', ?)")
        ->execute([$userId, $userId, 'Start by following a few developers, post an introduction, or ask your first question — the community is here to help.']);
}

/**
 * Send an admin notice to one user (or every active user when $recipientId is
 * null). Returns how many notifications were created.
 */
function send_admin_notice(PDO $pdo, int $actorId, string $message, ?int $recipientId = null): int
{
    $message = trim($message);
    if ($message === '' || mb_strlen($message) > 500 || has_styled_text($message)) return 0;
    if ($recipientId !== null && $recipientId > 0) {
        // A hand-made request can name any id; only an active account may get
        // the notice, so a bad id cannot fail on the foreign key.
        $check = $pdo->prepare("SELECT 1 FROM users WHERE id = ? AND status = 'active'");
        $check->execute([$recipientId]);
        if (!$check->fetchColumn()) return 0;
        $recipients = [$recipientId];
    } else {
        $recipients = array_map('intval', $pdo->query("SELECT id FROM users WHERE status = 'active'")->fetchAll(PDO::FETCH_COLUMN));
    }
    $insert = $pdo->prepare("INSERT INTO notifications (recipient_id, actor_id, type, message) VALUES (?, ?, 'admin_notice', ?)");
    $sent = 0;
    foreach ($recipients as $id) {
        if ($id <= 0 || $id === $actorId) continue;
        $insert->execute([$id, $actorId, $message]);
        $sent++;
    }
    return $sent;
}

/* ---------- notification email ---------- */

/* ---------- delivery: suppression and retries ---------- */

/**
 * True when an address hard-bounced or complained earlier, so nothing is sent
 * to it again. A missing table never blocks mail.
 */
function email_address_suppressed(PDO $pdo, string $address): bool
{
    $address = strtolower(trim($address));
    if ($address === '') return false;
    try {
        $stmt = $pdo->prepare('SELECT 1 FROM email_suppressions WHERE address = ? LIMIT 1');
        $stmt->execute([$address]);
        return (bool)$stmt->fetchColumn();
    } catch (Throwable $e) {
        return false;
    }
}

/** Stop sending to an address after a permanent failure. Safe to repeat. */
function suppress_email_address(PDO $pdo, string $address, string $reason = ''): void
{
    $address = strtolower(trim($address));
    if ($address === '' || !filter_var($address, FILTER_VALIDATE_EMAIL)) return;
    try {
        $pdo->prepare('INSERT INTO email_suppressions (address, reason) VALUES (?, ?)
            ON DUPLICATE KEY UPDATE reason = VALUES(reason)')
            ->execute([$address, mb_substr($reason, 0, 190)]);
    } catch (Throwable $e) {
        error_log('Koodbook mail: could not record a suppression: ' . $e->getMessage());
    }
}

/** Attempts before a queued message is dropped. */
const EMAIL_RETRY_MAX_ATTEMPTS = 5;

/** Queue a message that failed transiently for a later retry. */
function email_queue_add(PDO $pdo, string $to, string $subject, string $body, array $headers = [], string $error = ''): void
{
    try {
        $pdo->prepare('INSERT INTO email_outbox (address, subject, body, headers, last_error) VALUES (?, ?, ?, ?, ?)')
            ->execute([
                trim($to),
                mb_substr($subject, 0, 255),
                $body,
                $headers ? implode("\n", $headers) : null,
                mb_substr($error, 0, 255),
            ]);
    } catch (Throwable $e) {
        error_log('Koodbook mail: could not queue a retry: ' . $e->getMessage());
    }
}

/**
 * Retry queued messages that are due, with exponential backoff (5m, 10m, 20m,
 * 40m). Permanent failures and exhausted rows are dropped; sends made during a
 * drain are not queued again, so one failure cannot multiply rows.
 */
function process_email_outbox(PDO $pdo, int $limit = 25): array
{
    $result = ['sent' => 0, 'retried' => 0, 'dropped' => 0, 'failed' => 0];
    $stmt = $pdo->prepare('SELECT id, address, subject, body, headers, attempts FROM email_outbox
        WHERE next_attempt_at <= NOW() ORDER BY id LIMIT ' . max(1, $limit));
    $stmt->execute();
    $GLOBALS['email_outbox_draining'] = true;
    try {
        foreach ($stmt->fetchAll() as $item) {
            $attempts = (int)$item['attempts'] + 1;
            $headers = trim((string)($item['headers'] ?? '')) === '' ? [] : explode("\n", (string)$item['headers']);
            $sent = send_app_mail((string)$item['address'], (string)$item['subject'], (string)$item['body'], $headers);
            if ($sent) {
                $pdo->prepare('DELETE FROM email_outbox WHERE id = ?')->execute([(int)$item['id']]);
                $result['sent']++;
                continue;
            }
            $failure = mail_last_failure();
            if (($failure['permanent'] ?? false) || $attempts >= EMAIL_RETRY_MAX_ATTEMPTS) {
                $pdo->prepare('DELETE FROM email_outbox WHERE id = ?')->execute([(int)$item['id']]);
                $result[($failure['permanent'] ?? false) ? 'dropped' : 'failed']++;
                continue;
            }
            $delay = min(21600, 300 * (2 ** ($attempts - 1)));
            $pdo->prepare('UPDATE email_outbox SET attempts = ?, next_attempt_at = DATE_ADD(NOW(), INTERVAL ? SECOND), last_error = ? WHERE id = ?')
                ->execute([$attempts, $delay, mb_substr((string)($failure['error'] ?? 'Retry failed.'), 0, 255), (int)$item['id']]);
            $result['retried']++;
        }
    } finally {
        $GLOBALS['email_outbox_draining'] = false;
    }
    return $result;
}

/**
 * RFC 8058 one-click unsubscribe headers for an activity email. The same signed
 * URL that is printed in the body answers a POST of List-Unsubscribe=One-Click.
 */
function unsubscribe_mail_headers(PDO $pdo, int $userId, string $kind): array
{
    if ($userId <= 0 || notification_email_column($kind) === null) return [];
    return [
        'List-Unsubscribe: <' . unsubscribe_url($pdo, $userId, $kind) . '>',
        'List-Unsubscribe-Post: List-Unsubscribe=One-Click',
    ];
}

/**
 * `users` column carrying the opt-in for a notification type, or null when the
 * type is never emailed.
 */
function notification_email_preference(string $type): ?string {
    $kind = notification_email_kind($type);
    return $kind === null ? null : notification_email_column($kind);
}

/** `users` column behind an activity bucket, or null for an unknown bucket. */
function notification_email_column(string $kind): ?string {
    return match ($kind) {
        'likes' => 'email_notify_likes',
        'comments' => 'email_notify_comments',
        'answers' => 'email_notify_answers',
        'follows' => 'email_notify_follows',
        'invites' => 'email_notify_invites',
        'digest' => 'email_digest',
        default => null,
    };
}

/** Activity name used on the unsubscribe page and in email footers. */
function notification_email_kind_label(string $kind): string {
    return match ($kind) {
        'likes' => 'likes on your posts',
        'comments' => 'comments and replies',
        'answers' => 'answers on your questions',
        'follows' => 'new followers',
        'invites' => 'project room invites',
        'digest' => 'daily activity digests',
        default => 'notification emails',
    };
}

/** Seconds during which repeat activity on one post collapses into one email. */
const NOTIFICATION_EMAIL_WINDOW = 3600;

/**
 * Activity bucket used to collapse repeat emails (likes, comments, ...), or
 * null for types that are never emailed.
 */
function notification_email_kind(string $type): ?string {
    return match ($type) {
        'like' => 'likes',
        'comment', 'reply' => 'comments',
        'answer', 'answer_accepted' => 'answers',
        'follow' => 'follows',
        'room_invite' => 'invites',
        // Mentions arrive as part of the comments and replies bucket.
        'mention' => 'comments',
        default => null,
    };
}

/**
 * Per-account signing key for unsubscribe links. It stays on the server, so a
 * link proves it was issued for this account without a session. Created on
 * demand; pass $create = false when only checking an existing link.
 */
function unsubscribe_key(PDO $pdo, int $userId, bool $create = true): string {
    if ($userId <= 0) return '';
    $stmt = $pdo->prepare('SELECT unsubscribe_key FROM users WHERE id = ?');
    $stmt->execute([$userId]);
    $key = (string)($stmt->fetchColumn() ?: '');
    if ($key !== '' || !$create) return $key;

    $pdo->prepare('UPDATE users SET unsubscribe_key = ? WHERE id = ? AND (unsubscribe_key IS NULL OR unsubscribe_key = \'\')')
        ->execute([bin2hex(random_bytes(32)), $userId]);
    // Another request may have won the race; re-read so every link matches.
    $stmt->execute([$userId]);
    return (string)($stmt->fetchColumn() ?: '');
}

/** Signature binding an activity bucket to one account. */
function unsubscribe_signature(string $key, int $userId, string $kind): string {
    return hash_hmac('sha256', $userId . ':' . $kind, $key);
}

/** Absolute one-click unsubscribe URL for one activity bucket. */
function unsubscribe_url(PDO $pdo, int $userId, string $kind): string {
    $key = unsubscribe_key($pdo, $userId);
    if ($key === '') return absolute_url('settings.php?tab=notifications');
    return absolute_url('unsubscribe.php?' . http_build_query([
        'u' => $userId,
        'k' => $kind,
        's' => unsubscribe_signature($key, $userId, $kind),
    ]));
}

/** True when a link's signature really was issued for this account and bucket. */
function unsubscribe_signature_valid(PDO $pdo, int $userId, string $kind, string $signature): bool {
    if ($userId <= 0 || $signature === '' || notification_email_column($kind) === null) return false;
    $key = unsubscribe_key($pdo, $userId, false);
    if ($key === '') return false;
    return hash_equals($signature, unsubscribe_signature($key, $userId, $kind));
}

/**
 * Claim the email slot for one recipient, activity bucket and post. Returns
 * false when an email already went out inside the window, so a popular post
 * sends one message instead of one per like or comment.
 */
function notification_email_claim(PDO $pdo, int $recipientId, string $kind, int $postId, int $windowSeconds = NOTIFICATION_EMAIL_WINDOW): bool {
    $recent = $pdo->prepare('SELECT 1 FROM notification_emails WHERE recipient_id = ? AND kind = ? AND post_id = ? AND sent_at >= DATE_SUB(NOW(), INTERVAL ? SECOND) LIMIT 1');
    $recent->execute([$recipientId, $kind, $postId, max(1, $windowSeconds)]);
    if ($recent->fetchColumn()) return false;

    // Claim before sending so a slow or failing relay cannot cause a burst.
    $pdo->prepare('INSERT INTO notification_emails (recipient_id, kind, post_id, sent_at) VALUES (?, ?, ?, NOW()) ON DUPLICATE KEY UPDATE sent_at = NOW()')
        ->execute([$recipientId, $kind, $postId]);
    return true;
}

/** Human-readable activity phrase shared by the email subject and body. */
function notification_email_action(string $type): string {
    return match ($type) {
        'like' => 'liked your post',
        'comment' => 'commented on your post',
        'reply' => 'replied to your comment',
        'follow' => 'started following you',
        'answer' => 'answered your question',
        'answer_accepted' => 'accepted your answer',
        'room_invite' => 'invited you to a project room',
        'mention' => 'mentioned you',
        default => 'interacted with you',
    };
}

/** Collapse markup to one plain-text line, shortened for an email preview. */
function notification_excerpt_text(string $text, int $length): string {
    $plain = trim((string)preg_replace('/\s+/u', ' ', strip_tags($text)));
    return $plain === '' ? '' : mb_strimwidth($plain, 0, $length, '…');
}

/** Post title and body preview (or the comment/answer text) for an email. */
function notification_email_excerpt(PDO $pdo, ?int $postId, ?int $commentId, ?int $answerId): string {
    if ($commentId) {
        $stmt = $pdo->prepare('SELECT comment FROM comments WHERE id = ?');
        $stmt->execute([$commentId]);
        $text = notification_excerpt_text((string)$stmt->fetchColumn(), 220);
        if ($text !== '') return $text;
    }
    if ($answerId) {
        $stmt = $pdo->prepare('SELECT body FROM answers WHERE id = ?');
        $stmt->execute([$answerId]);
        $text = notification_excerpt_text((string)$stmt->fetchColumn(), 220);
        if ($text !== '') return $text;
    }
    if ($postId) {
        $stmt = $pdo->prepare('SELECT title, content FROM posts WHERE id = ?');
        $stmt->execute([$postId]);
        $post = $stmt->fetch();
        if ($post) {
            $lines = array_filter([
                notification_excerpt_text((string)($post['title'] ?? ''), 160),
                notification_excerpt_text((string)($post['content'] ?? ''), 160),
            ], static fn(string $line): bool => $line !== '');
            return implode("\n", $lines);
        }
    }
    return '';
}

/** Relative link that opens the thing an email notification is about. */
function notification_email_link(PDO $pdo, string $type, int $actorId, ?int $postId, ?int $commentId, ?int $answerId): string {
    if ($type === 'room_invite' && $postId) return 'room.php?id=' . $postId;
    if ($type === 'follow' || !$postId) return 'profile.php?id=' . $actorId;
    $link = post_page_path($pdo, $postId);
    if ($answerId) return $link . '#answer-' . $answerId;
    if ($commentId) return $link . '&comment_id=' . $commentId . '#comment-' . $commentId;
    return $link;
}

/** Page that shows a post, chosen by its type. */
function post_page_path(PDO $pdo, int $postId): string {
    $stmt = $pdo->prepare('SELECT post_type FROM posts WHERE id = ?');
    $stmt->execute([$postId]);
    $pages = ['discussion' => 'post.php', 'question' => 'question.php', 'snippet' => 'snippet.php', 'project' => 'project.php'];
    return ($pages[(string)$stmt->fetchColumn()] ?? 'post.php') . '?id=' . $postId;
}

/* ---------- daily digest ---------- */

/**
 * Notifications since the account's last digest (or the last day), grouped by
 * activity and post, limited to the activity buckets it opted into.
 */
function digest_notification_groups(PDO $pdo, array $user): array {
    $since = !empty($user['digest_sent_at']) ? (string)$user['digest_sent_at'] : date('Y-m-d H:i:s', time() - 86400);
    $stmt = $pdo->prepare("SELECT n.type, n.post_id, COUNT(*) AS total, MAX(n.created_at) AS latest_at,
            GROUP_CONCAT(DISTINCT a.name ORDER BY a.name SEPARATOR ', ') AS actor_names,
            p.title AS post_title
        FROM notifications n
        JOIN users a ON a.id = n.actor_id
        LEFT JOIN posts p ON p.id = n.post_id
        WHERE n.recipient_id = ? AND n.created_at > ?
        GROUP BY n.type, n.post_id
        ORDER BY latest_at DESC LIMIT 25");
    $stmt->execute([(int)$user['id'], $since]);

    $groups = [];
    foreach ($stmt->fetchAll() as $row) {
        $column = notification_email_preference((string)$row['type']);
        if ($column === null || empty($user[$column])) continue;
        $groups[] = $row;
    }
    return $groups;
}

/** Plain-text body for one grouped digest. */
function digest_email_body(PDO $pdo, array $user, array $groups): string {
    $lines = [];
    foreach ($groups as $group) {
        $names = array_filter(array_map('trim', explode(',', (string)$group['actor_names'])));
        $others = max(0, count($names) - 1);
        $who = ($names[0] ?? 'Someone') . ($others > 0 ? ' and ' . $others . ' other' . ($others === 1 ? '' : 's') : '');
        $line = $who . ' ' . notification_email_action((string)$group['type']);
        $title = trim((string)($group['post_title'] ?? ''));
        if ($title !== '') $line .= ': ' . mb_strimwidth($title, 0, 80, '…');
        $link = !empty($group['post_id']) ? absolute_url(post_page_path($pdo, (int)$group['post_id'])) : '';
        $lines[] = $line . ($link !== '' ? "\n  " . $link : '');
    }

    return 'Hi ' . $user['name'] . ",\n\n"
        . 'Here is what happened on ' . APP_NAME . " since your last digest:\n\n"
        . implode("\n\n", $lines) . "\n\n"
        . 'Open your notifications: ' . absolute_url('notifications.php') . "\n"
        . 'Change what the digest includes or turn it off: ' . absolute_url('settings.php?tab=notifications') . "\n";
}

/**
 * Send one account's digest. True when sent, null when it had no new activity
 * to report, false when delivery failed.
 */
function send_email_digest(PDO $pdo, array $user): ?bool {
    $groups = digest_notification_groups($pdo, $user);
    if (!$groups) return null;

    $sent = send_app_mail((string)$user['email'], APP_NAME . ' digest for ' . date('j M Y'),
        digest_email_body($pdo, $user, $groups), unsubscribe_mail_headers($pdo, (int)$user['id'], 'digest'));
    if ($sent) {
        $pdo->prepare('UPDATE users SET digest_sent_at = NOW() WHERE id = ?')->execute([(int)$user['id']]);
    }
    return $sent;
}

/** Send every due digest; used by send_email_digests.php. */
function run_email_digests(PDO $pdo): array {
    $stmt = $pdo->query("SELECT id, name, email, email_notifications, email_digest, digest_sent_at,
            email_notify_likes, email_notify_comments, email_notify_answers,
            email_notify_follows, email_notify_invites
        FROM users
        WHERE email_digest = 1 AND email_notifications = 1
          AND email_verified_at IS NOT NULL AND status = 'active'");

    $result = ['sent' => 0, 'skipped' => 0, 'failed' => 0];
    foreach ($stmt->fetchAll() as $user) {
        try {
            $sent = send_email_digest($pdo, $user);
        } catch (Throwable $e) {
            error_log('Koodbook digest: ' . $e->getMessage());
            $sent = false;
        }
        if ($sent === true) $result['sent']++;
        elseif ($sent === null) $result['skipped']++;
        else $result['failed']++;
    }
    return $result;
}

/**
 * Email one notification to a recipient who opted in and confirmed their
 * address. Returns false when nothing was sent; never throws.
 */
function send_notification_email(PDO $pdo, int $recipientId, int $actorId, string $type, ?int $postId = null, ?int $commentId = null, ?int $answerId = null): bool {
    $column = notification_email_preference($type);
    if ($column === null || $recipientId <= 0 || $recipientId === $actorId) return false;
    try {
        $stmt = $pdo->prepare("SELECT name, email, email_verified_at, email_notifications, email_digest, $column AS type_opt_in FROM users WHERE id = ? AND status = 'active'");
        $stmt->execute([$recipientId]);
        $recipient = $stmt->fetch();
        if (!$recipient || empty($recipient['email_verified_at']) || empty($recipient['email_notifications']) || empty($recipient['type_opt_in'])) {
            return false;
        }
        // Digest accounts collect these events for send_email_digests.php.
        if (!empty($recipient['email_digest'])) return false;

        // One email per recipient, activity bucket and post inside the window;
        // repeats are already visible in the notification centre.
        $kind = notification_email_kind($type);
        if ($kind === null || !notification_email_claim($pdo, $recipientId, $kind, $postId ?? 0)) return false;

        $actorStmt = $pdo->prepare('SELECT name FROM users WHERE id = ?');
        $actorStmt->execute([$actorId]);
        $actorName = trim((string)$actorStmt->fetchColumn());
        if ($actorName === '') $actorName = 'Someone';

        $action = notification_email_action($type);
        $excerpt = notification_email_excerpt($pdo, $postId, $commentId, $answerId);
        $link = notification_email_link($pdo, $type, $actorId, $postId, $commentId, $answerId);

        $body = 'Hi ' . $recipient['name'] . ",\n\n"
            . $actorName . ' ' . $action . " on " . APP_NAME . ".\n\n"
            . ($excerpt !== '' ? $excerpt . "\n\n" : '')
            . "Open it here:\n" . absolute_url($link) . "\n\n"
            . "You get this email because notifications are on for your account.\n"
            . 'Turn off ' . notification_email_kind_label($kind) . ': ' . unsubscribe_url($pdo, $recipientId, $kind) . "\n"
            . 'Manage all email settings: ' . absolute_url('settings.php?tab=notifications') . "\n";

        return send_app_mail((string)$recipient['email'], $actorName . ' ' . $action, $body,
            unsubscribe_mail_headers($pdo, $recipientId, $kind));
    } catch (Throwable $e) {
        error_log('Koodbook mail: notification email skipped: ' . $e->getMessage());
        return false;
    }
}

function unread_notification_count(PDO $pdo, int $userId): int {
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM notifications WHERE recipient_id = ? AND is_read = 0');
    $stmt->execute([$userId]);
    return (int)$stmt->fetchColumn();
}

/** URL of the report form for a post, comment, answer or message. */
function report_url(string $type, int $id, string $returnTo = ''): string {
    $params = ['type' => $type, 'id' => $id];
    if ($returnTo !== '') $params['return'] = $returnTo;
    return url('report.php?' . http_build_query($params));
}

/** Destination a notification points at (relative path). */
function notification_link(array $n): string {
    if (($n['type'] ?? '') === 'welcome') return 'onboarding.php';
    if (($n['type'] ?? '') === 'admin_notice') return 'notifications.php';
    if (($n['type'] ?? '') === 'room_invite' && !empty($n['post_id'])) return 'room.php?id=' . (int)$n['post_id'];
    if (!empty($n['answer_id'])) return 'post.php?id=' . (int)$n['post_id'] . '#answer-' . (int)$n['answer_id'];
    if (!empty($n['comment_id'])) return 'post.php?id=' . (int)$n['post_id'] . '&comment_id=' . (int)$n['comment_id'] . '#comment-' . (int)$n['comment_id'];
    if (!empty($n['post_id'])) return 'post.php?id=' . (int)$n['post_id'];
    return 'profile.php?id=' . (int)$n['actor_id'];
}

function require_post_owner(PDO $pdo, int $postId, int $userId): array {
    $stmt = $pdo->prepare('SELECT * FROM posts WHERE id = ? AND user_id = ?');
    $stmt->execute([$postId, $userId]);
    $post = $stmt->fetch();
    if (!$post) {
        http_response_code(404);
        exit('Post not found or you are not allowed to change it.');
    }
    return $post;
}

/* ---------- shared UI partials ---------- */

/**
 * "⋯" options menu for a post card: edit/delete for its author, pin for the
 * author or an admin, and a report link for everyone who is not the author.
 */
function post_options_menu(array $post, ?array $viewer, string $returnTo = 'index.php', string $confirm = 'Delete this post permanently?'): void
{
    if (!$viewer) return;
    $postId = (int)$post['id'];
    $mine = (int)$viewer['id'] === (int)($post['user_id'] ?? 0);
    $isAdmin = ($viewer['role'] ?? 'user') === 'admin';
    $canPin = can_pin_post($viewer, $post);
    $pinned = $isAdmin ? !empty($post['is_pinned']) : viewer_pinned_post_id($viewer) === $postId;
    ?>
    <div class="card-menu" data-card-menu>
        <button class="card-menu-trigger" type="button" data-card-menu-trigger aria-haspopup="true" aria-expanded="false" aria-label="Post options" title="Post options">⋯</button>
        <div class="card-menu-panel" hidden data-card-menu-panel>
            <?php if ($mine): ?>
            <a class="card-menu-item" href="<?= e(url('edit_post.php?id=' . $postId)) ?>"><?= icon('edit') ?> Edit</a>
            <?php endif; ?>
            <?php if ($canPin): ?>
            <form action="<?= e(url('toggle_pin.php')) ?>" method="post">
                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="type" value="post">
                <input type="hidden" name="id" value="<?= $postId ?>">
                <input type="hidden" name="return_to" value="<?= e($returnTo) ?>">
                <button class="card-menu-item<?= $pinned ? ' is-pinned' : '' ?>" type="submit"><?= icon('pin') ?> <?= $pinned ? 'Unpin' : ($isAdmin ? 'Pin for everyone' : 'Pin to my feed') ?></button>
            </form>
            <?php endif; ?>
            <?php if (!$mine): ?>
            <a class="card-menu-item" href="<?= e(report_url('post', $postId, $returnTo)) ?>"><?= icon('flag') ?> Report</a>
            <?php endif; ?>
            <?php if ($mine): ?>
            <div class="card-menu-divider"></div>
            <form action="<?= e(url('delete_post.php')) ?>" method="post" data-confirm="<?= e($confirm) ?>">
                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="post_id" value="<?= $postId ?>">
                <button class="card-menu-item card-menu-danger" type="submit"><?= icon('trash') ?> Delete</button>
            </form>
            <?php endif; ?>
        </div>
    </div>
    <?php
}

/** Post authors and admins can pin a post or a comment in that post's thread. */
function can_pin_post(?array $viewer, array $post): bool {
    return $viewer !== null && (($viewer['role'] ?? 'user') === 'admin'
        || (int)$viewer['id'] === (int)($post['user_id'] ?? 0));
}

/**
 * Small badge shown on pinned posts and comments. The label and title let the
 * caller say who pinned it, so a private pin reads differently from a pin an
 * administrator made for everyone.
 */
function pinned_badge(string $extraClass = '', string $label = 'Pinned', string $title = ''): void {
    $class = 'pin-badge' . ($extraClass !== '' ? ' ' . e($extraClass) : '');
    ?><span class="<?= $class ?>"<?= $title !== '' ? ' title="' . e($title) . '"' : '' ?>><?= icon('pin') ?> <?= e($label) ?></span><?php
}

/** Small role label shown beside an administrator's name. */
/**
 * Username markup. Administrators read "Admin <name>" in the accent treatment;
 * there is no separate role pill beside names.
 */
function user_name(string $name, ?string $role = null): string
{
    return user_name_html(e($name), $role);
}

/** Username markup when the name is already safe HTML (search highlighting). */
function user_name_html(string $nameHtml, ?string $role = null): string
{
    $isAdmin = $role === 'admin';
    return '<span class="user-name' . ($isAdmin ? ' is-admin' : '') . '">'
        . ($isAdmin ? 'Admin ' : '')
        . $nameHtml
        . '</span>';
}

/** Small label shown beside the original poster's comments and answers. */
function author_badge(int $userId, int $authorId, string $extraClass = ''): void {
    if ($userId !== $authorId) return;
    ?><span class="author-badge<?= $extraClass !== '' ? ' ' . e($extraClass) : '' ?>">Author</span><?php
}

/**
 * Post the viewer pinned to the top of their own feed, or 0.
 *
 * Personal pins are private: only the account that made one sees it. An
 * administrator's pin lives on posts.is_pinned and is shown to everyone.
 */
/**
 * Breadcrumb trail for a post detail page: home, the listing it belongs to,
 * then its category. Every detail page fetches category_name, so the category
 * becomes a link back into the filtered feed instead of unused data.
 */
function post_breadcrumb(array $post, ?string $listFile = null, string $listLabel = ''): void
{
    $categoryId = (int)($post['category_id'] ?? 0);
    $categoryName = trim((string)($post['category_name'] ?? ''));
    ?>
    <nav class="breadcrumb" aria-label="Breadcrumb">
        <a class="breadcrumb-home" href="<?= e(url('index.php')) ?>"><?= icon('home') ?>Feed</a>
        <?php if ($listFile !== null && $listFile !== '' && $listLabel !== ''): ?>
            <span class="breadcrumb-sep" aria-hidden="true">/</span>
            <a href="<?= e(url($listFile)) ?>"><?= e($listLabel) ?></a>
        <?php endif; ?>
        <?php if ($categoryId > 0 && $categoryName !== ''): ?>
            <span class="breadcrumb-sep" aria-hidden="true">/</span>
            <a href="<?= e(url('index.php?category=' . $categoryId)) ?>"><?= e($categoryName) ?></a>
        <?php endif; ?>
    </nav>
    <?php
}

/** Back navigation: one pill style (icon + destination) used everywhere. */
function back_link(string $href, string $label, string $iconName = 'arrow-left'): void
{
    ?><a class="back-link" href="<?= e($href) ?>"><?= icon($iconName) ?><span><?= e($label) ?></span></a><?php
}

/** A compact link back to the feed for subpages without a breadcrumb. */
function feed_back_link(): void
{
    ?><p class="back-link-row"><?php back_link(url('index.php'), 'Feed', 'home'); ?></p><?php
}

function viewer_pinned_post_id(?array $viewer): int
{
    static $cache = [];
    if (!$viewer) return 0;
    $userId = (int)$viewer['id'];
    if (array_key_exists($userId, $cache)) return $cache[$userId];
    global $pdo;
    $stmt = $pdo->prepare('SELECT post_id FROM user_pinned_posts WHERE user_id = ?');
    $stmt->execute([$userId]);
    return $cache[$userId] = (int)($stmt->fetchColumn() ?: 0);
}

/**
 * Options menu (⋯) for one comment or reply. Edit, Pin/Unpin and Report live
 * here so every comment row offers its actions in one place.
 */
function comment_actions_menu(array $comment, array $post, ?array $viewer, int $page, string $base = 'post.php', bool $showReports = false, string $sort = 'newest'): void {
    if (!$viewer) return;
    $isAuthor = (int)$viewer['id'] === (int)$comment['user_id'];
    $canPin = can_pin_post($viewer, $post);
    $canReport = $showReports && !$isAuthor;
    $canDelete = $isAuthor || ($viewer['role'] ?? 'user') === 'admin';
    if (!$isAuthor && !$canPin && !$canReport && !$canDelete) return;

    $commentId = (int)$comment['id'];
    $postId = (int)($post['id'] ?? 0);
    $pinned = !empty($comment['is_pinned']);
    $context = preg_replace('/\.php$/', '', $base);
    $sortQuery = '&comments=' . urlencode(normalise_comment_sort($sort));
    $returnTo = $base . '?id=' . $postId . '&page=' . $page . $sortQuery;
    ?>
    <div class="card-menu comment-menu" data-card-menu>
        <button class="card-menu-trigger comment-menu-trigger" type="button" data-card-menu-trigger aria-haspopup="true" aria-expanded="false" aria-label="Comment options" title="Comment options"><?= icon('more') ?></button>
        <div class="card-menu-panel" hidden data-card-menu-panel>
            <?php if ($isAuthor): ?>
                <a class="card-menu-item" href="<?= e(url('edit_comment.php?id=' . $commentId . '&context=' . urlencode($context) . '&page=' . $page . $sortQuery)) ?>"><?= icon('edit') ?> Edit</a>
            <?php endif; ?>
            <?php if ($canPin): ?>
                <form action="<?= e(url('toggle_pin.php')) ?>" method="post">
                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="type" value="comment">
                    <input type="hidden" name="id" value="<?= $commentId ?>">
                    <input type="hidden" name="return_to" value="<?= e($returnTo) ?>">
                    <button class="card-menu-item" type="submit"><?= icon('pin') ?> <?= $pinned ? 'Unpin' : 'Pin' ?></button>
                </form>
            <?php endif; ?>
            <?php if ($canDelete): ?>
                <form action="<?= e(url('delete_comment.php')) ?>" method="post" data-confirm="Delete this comment? Replies to it are removed too. This cannot be undone.">
                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="comment_id" value="<?= $commentId ?>">
                    <input type="hidden" name="context" value="<?= e($context) ?>">
                    <input type="hidden" name="page" value="<?= $page ?>">
                    <input type="hidden" name="comment_sort" value="<?= e(normalise_comment_sort($sort)) ?>">
                    <button class="card-menu-item card-menu-danger" type="submit"><?= icon('trash') ?> Delete</button>
                </form>
            <?php endif; ?>
            <?php if ($canReport): ?>
                <a class="card-menu-item card-menu-danger" href="<?= e(report_url('comment', $commentId, $base . '?id=' . $postId . '#comment-' . $commentId)) ?>"><?= icon('flag') ?> Report</a>
            <?php endif; ?>
        </div>
    </div>
    <?php
}

/** Emoji offered on comments and replies; the heart is the Like control. */
function comment_reaction_emoji(): array
{
    return ['👍', '😂', '😮', '😢', '🎉'];
}

/** One comment, only when its post is visible to this viewer. */
function comment_for_viewer(PDO $pdo, int $commentId, array $viewer): ?array
{
    $stmt = $pdo->prepare('SELECT cm.id, cm.post_id, cm.user_id FROM comments cm WHERE cm.id = ?');
    $stmt->execute([$commentId]);
    $comment = $stmt->fetch();
    if (!$comment) return null;
    $postStmt = $pdo->prepare('SELECT id, user_id, visibility FROM posts WHERE id = ?');
    $postStmt->execute([(int)$comment['post_id']]);
    $post = $postStmt->fetch();
    return $post && can_view_post($pdo, $post, $viewer) ? $comment : null;
}

/** Likes and emoji reactions for a set of comments, keyed by comment id. */
function comment_reactions_for(PDO $pdo, array $commentIds, int $viewerId): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $commentIds))));
    if (!$ids) return [];
    $in = implode(',', array_fill(0, count($ids), '?'));

    $likeCounts = [];
    $likeStmt = $pdo->prepare("SELECT comment_id, COUNT(*) AS total FROM comment_likes WHERE comment_id IN ($in) GROUP BY comment_id");
    $likeStmt->execute($ids);
    foreach ($likeStmt->fetchAll() as $row) {
        $likeCounts[(int)$row['comment_id']] = (int)$row['total'];
    }

    $likedByViewer = [];
    if ($viewerId > 0) {
        $likedStmt = $pdo->prepare("SELECT comment_id FROM comment_likes WHERE user_id = ? AND comment_id IN ($in)");
        $likedStmt->execute(array_merge([$viewerId], $ids));
        foreach ($likedStmt->fetchAll(PDO::FETCH_COLUMN) as $likedId) {
            $likedByViewer[(int)$likedId] = true;
        }
    }

    $counts = [];
    $reactionStmt = $pdo->prepare("SELECT comment_id, emoji, COUNT(*) AS total FROM comment_reactions WHERE comment_id IN ($in) GROUP BY comment_id, emoji");
    $reactionStmt->execute($ids);
    foreach ($reactionStmt->fetchAll() as $row) {
        $counts[(int)$row['comment_id']][(string)$row['emoji']] = (int)$row['total'];
    }

    $ownEmoji = [];
    if ($viewerId > 0) {
        $ownStmt = $pdo->prepare("SELECT comment_id, emoji FROM comment_reactions WHERE user_id = ? AND comment_id IN ($in)");
        $ownStmt->execute(array_merge([$viewerId], $ids));
        foreach ($ownStmt->fetchAll() as $row) {
            $ownEmoji[(int)$row['comment_id']] = (string)$row['emoji'];
        }
    }

    $map = [];
    foreach ($ids as $commentId) {
        $list = [];
        foreach (($counts[$commentId] ?? []) as $emoji => $total) {
            $list[] = ['emoji' => $emoji, 'count' => $total, 'mine' => ($ownEmoji[$commentId] ?? '') === $emoji];
        }
        usort($list, function (array $a, array $b): int {
            return $a['count'] === $b['count'] ? strcmp($a['emoji'], $b['emoji']) : $b['count'] <=> $a['count'];
        });
        $map[$commentId] = [
            'likes' => $likeCounts[$commentId] ?? 0,
            'liked' => !empty($likedByViewer[$commentId]),
            'reactions' => $list,
        ];
    }
    return $map;
}

/** Toggle this viewer's like on a comment; returns its current state. */
function toggle_comment_like(PDO $pdo, int $commentId, array $viewer): array
{
    $comment = comment_for_viewer($pdo, $commentId, $viewer);
    if (!$comment) throw new InvalidArgumentException('That comment is not available.');
    $userId = (int)$viewer['id'];
    $delete = $pdo->prepare('DELETE FROM comment_likes WHERE comment_id = ? AND user_id = ?');
    $delete->execute([$commentId, $userId]);
    if ($delete->rowCount() === 0) {
        $pdo->prepare('INSERT INTO comment_likes (comment_id, user_id) VALUES (?, ?)')->execute([$commentId, $userId]);
    }
    return comment_reactions_for($pdo, [$commentId], $userId)[$commentId] ?? [];
}

/** Add, change or remove this viewer's emoji reaction on a comment. */
function toggle_comment_reaction(PDO $pdo, int $commentId, array $viewer, string $emoji): array
{
    if (!in_array($emoji, comment_reaction_emoji(), true)) {
        throw new InvalidArgumentException('That reaction is not available.');
    }
    $comment = comment_for_viewer($pdo, $commentId, $viewer);
    if (!$comment) throw new InvalidArgumentException('That comment is not available.');
    $userId = (int)$viewer['id'];

    $find = $pdo->prepare('SELECT emoji FROM comment_reactions WHERE comment_id = ? AND user_id = ?');
    $find->execute([$commentId, $userId]);
    $current = $find->fetchColumn();
    if ($current !== false && (string)$current === $emoji) {
        $pdo->prepare('DELETE FROM comment_reactions WHERE comment_id = ? AND user_id = ?')->execute([$commentId, $userId]);
    } else {
        $pdo->prepare('INSERT INTO comment_reactions (comment_id, user_id, emoji) VALUES (?, ?, ?)
            ON DUPLICATE KEY UPDATE emoji = VALUES(emoji), created_at = NOW()')
            ->execute([$commentId, $userId, $emoji]);
    }
    return comment_reactions_for($pdo, [$commentId], $userId)[$commentId] ?? [];
}

/** Like control plus emoji palette for one comment or reply. */
function comment_like_html(array $comment, array $state, ?array $viewer): string
{
    $commentId = (int)$comment['id'];
    $likes = (int)($state['likes'] ?? 0);
    $liked = !empty($state['liked']);
    $label = icon('heart') . '<span data-comment-like-count>' . $likes . '</span>'
        . '<span class="sr-only"> like' . ($likes === 1 ? '' : 's') . '</span>';
    $html = '';
    if ($viewer) {
        $html .= '<button class="comment-like' . ($liked ? ' is-liked' : '') . '" type="button" data-comment-like="' . $commentId . '"'
            . ' aria-pressed="' . ($liked ? 'true' : 'false') . '" title="' . ($liked ? 'Remove like' : 'Like this comment') . '">' . $label . '</button>';
        $html .= '<span class="comment-react">';
        $html .= '<button class="comment-react-toggle" type="button" data-comment-react="' . $commentId . '" aria-haspopup="true" aria-expanded="false" aria-label="Add an emoji reaction" title="Add an emoji reaction">' . icon('smile') . '</button>';
        $html .= '<span class="comment-react-palette" data-comment-palette="' . $commentId . '" hidden>';
        foreach (comment_reaction_emoji() as $emoji) {
            $html .= '<button type="button" data-comment-emoji="' . e($emoji) . '" aria-label="React with ' . e($emoji) . '">' . e($emoji) . '</button>';
        }
        $html .= '</span></span>';
    } elseif ($likes > 0) {
        $html .= '<span class="comment-like comment-like-static">' . $label . '</span>';
    }
    if ($html === '') return '';
    return '<div class="comment-interactions">' . $html . '</div>';
}

/** Reaction chips under one comment, each chip toggling its emoji. */
function comment_chips_html(array $state): string
{
    $reactions = $state['reactions'] ?? [];
    if (!is_array($reactions) || !$reactions) return '';
    $html = '<div class="message-reactions comment-reactions">';
    foreach ($reactions as $reaction) {
        $emoji = (string)($reaction['emoji'] ?? '');
        if ($emoji === '') continue;
        $count = (int)($reaction['count'] ?? 0);
        $mine = !empty($reaction['mine']);
        $html .= '<button type="button" class="message-reaction' . ($mine ? ' is-mine' : '') . '"'
            . ' data-comment-emoji="' . e($emoji) . '" aria-pressed="' . ($mine ? 'true' : 'false') . '"'
            . ' aria-label="' . e($emoji . ' ' . $count . ' reaction' . ($count === 1 ? '' : 's')) . '">'
            . '<span class="message-reaction-emoji" aria-hidden="true">' . e($emoji) . '</span>'
            . '<span class="message-reaction-count">' . $count . '</span></button>';
    }
    return $html . '</div>';
}

/** Restrict comment-thread URLs to the pages that host them. */
function comment_context(string $context): string {
    return in_array($context, ['post', 'project', 'snippet'], true) ? $context : 'post';
}

/** Allowed comment sort keys, used by the post filter and thread helpers. */
const COMMENT_SORTS = ['relevant', 'newest', 'all'];

/** Coerce a submitted comment sort to a known key. */
function normalise_comment_sort($raw, string $default = 'newest'): string {
    $sort = is_string($raw) ? trim($raw) : '';
    return in_array($sort, COMMENT_SORTS, true) ? $sort : $default;
}

/** Engagement used by the Relevant comment order: likes, replies and reactions. */
function comment_engagement_sql(): string
{
    return '(SELECT COUNT(*) FROM comment_likes cl WHERE cl.comment_id = cm.id)'
        . ' + (SELECT COUNT(*) FROM comments cr WHERE cr.parent_comment_id = cm.id)'
        . ' + (SELECT COUNT(*) FROM comment_reactions crc WHERE crc.comment_id = cm.id)';
}

/** ORDER BY fragment for root comments; pinned comments stay first. */
function comment_sort_sql(string $sort): string
{
    return match (normalise_comment_sort($sort)) {
        'relevant' => 'cm.is_pinned DESC, (' . comment_engagement_sql() . ') DESC, cm.created_at DESC, cm.id DESC',
        'all' => 'cm.is_pinned DESC, cm.created_at ASC, cm.id ASC',
        default => 'cm.is_pinned DESC, cm.created_at DESC, cm.id DESC',
    };
}

/** Shared Relevant / Newest / All tabs for every page with comments. */
function comment_sort_tabs(string $base, int $postId, string $sort): void {
    $sort = normalise_comment_sort($sort);
    $base = in_array($base, ['post.php', 'project.php', 'snippet.php'], true) ? $base : 'post.php';
    $labels = ['relevant' => 'Relevant', 'newest' => 'Newest', 'all' => 'All'];
    ?>
    <div class="type-tabs comment-filters" role="group" aria-label="Sort comments">
        <?php foreach ($labels as $sortKey => $sortLabel): ?>
            <a class="type-tab <?= $sort === $sortKey ? 'active' : '' ?>" href="<?= e(url($base . '?id=' . $postId . '&comments=' . $sortKey . '#comments')) ?>"<?= $sort === $sortKey ? ' aria-current="page"' : '' ?> title="<?= $sortKey === 'relevant' ? 'Most liked and discussed comments first' : ($sortKey === 'newest' ? 'Newest comments first' : 'Full discussion in chronological order') ?>"><?= e($sortLabel) ?></a>
        <?php endforeach; ?>
    </div>
    <?php
}

/**
 * Load one page of root comments and up to 10 replies per root.
 * Shared by every thread page and the infinite-scroll endpoint.
 */
function comment_thread_page(PDO $pdo, int $postId, int $page, int $limit = 30, ?int $expandedRootId = null, int $viewerId = 0, string $sort = 'newest'): array {
    $page = max(1, $page);
    $limit = max(1, $limit);
    $sort = normalise_comment_sort($sort);
    $expandedRootId = $expandedRootId && $expandedRootId > 0 ? $expandedRootId : null;
    $count = $pdo->prepare('SELECT COUNT(*) FROM comments WHERE post_id = ? AND parent_comment_id IS NULL');
    $count->execute([$postId]);
    $totalRoots = (int)$count->fetchColumn();
    $totalPages = max(1, (int)ceil($totalRoots / $limit));

    $thread = ['roots' => [], 'repliesByParent' => [], 'replyCounts' => [], 'page' => $page, 'totalPages' => $totalPages, 'expandedRootId' => $expandedRootId, 'sort' => $sort];
    if (!$totalRoots || $page > $totalPages) return $thread;

    $offset = ($page - 1) * $limit;
    $rootsStmt = $pdo->prepare('
        SELECT cm.*, u.name AS commenter_name, u.profile_picture AS commenter_picture, u.role AS commenter_role
        FROM comments cm
        JOIN users u ON u.id = cm.user_id
        WHERE cm.post_id = ? AND cm.parent_comment_id IS NULL
        ORDER BY ' . comment_sort_sql($sort) . '
        LIMIT ' . $limit . ' OFFSET ' . $offset
    );
    $rootsStmt->execute([$postId]);
    $thread['roots'] = $rootsStmt->fetchAll();

    if ($thread['roots']) {
        $rootIds = array_map('intval', array_column($thread['roots'], 'id'));
        $marks = implode(',', array_fill(0, count($rootIds), '?'));
        $repliesStmt = $pdo->prepare("
            SELECT cm.id, cm.post_id, cm.user_id, cm.parent_comment_id, cm.comment, cm.is_pinned, cm.created_at,
                   u.name AS commenter_name, u.profile_picture AS commenter_picture, u.role AS commenter_role
            FROM comments cm
            JOIN users u ON u.id = cm.user_id
            WHERE cm.parent_comment_id IN ($marks)
            ORDER BY cm.is_pinned DESC, cm.created_at ASC, cm.id ASC
        ");
        $repliesStmt->execute($rootIds);
        foreach ($repliesStmt->fetchAll() as $reply) {
            $parent = (int)$reply['parent_comment_id'];
            $thread['replyCounts'][$parent] = ($thread['replyCounts'][$parent] ?? 0) + 1;
            if ($parent === $expandedRootId || count($thread['repliesByParent'][$parent] ?? []) < 10) {
                $thread['repliesByParent'][$parent][] = $reply;
            }
        }
    }

    $commentIds = array_map(static fn(array $row): int => (int)$row['id'], $thread['roots']);
    foreach ($thread['repliesByParent'] as $replies) {
        foreach ($replies as $reply) $commentIds[] = (int)$reply['id'];
    }
    $thread['reactions'] = comment_reactions_for($pdo, $commentIds, $viewerId);

    return $thread;
}

/**
 * Find the root-comment page that contains a comment, for permalinks that
 * point at replies outside the visible page or the 10-reply preview.
 */
function comment_locate(PDO $pdo, int $postId, int $commentId, int $limit = 30, string $sort = 'newest'): ?array {
    $limit = max(1, $limit);
    $sort = normalise_comment_sort($sort);
    $stmt = $pdo->prepare('SELECT id, parent_comment_id, is_pinned, created_at FROM comments WHERE id = ? AND post_id = ?');
    $stmt->execute([$commentId, $postId]);
    $comment = $stmt->fetch();
    if (!$comment) return null;

    $root = $comment;
    $parentId = (int)($comment['parent_comment_id'] ?? 0);
    if ($parentId > 0) {
        $rootStmt = $pdo->prepare('SELECT id, is_pinned, created_at FROM comments WHERE id = ? AND post_id = ? AND parent_comment_id IS NULL');
        $rootStmt->execute([$parentId, $postId]);
        $root = $rootStmt->fetch();
        if (!$root) return null;
    }

    $rootsStmt = $pdo->prepare('
        SELECT cm.id FROM comments cm
        WHERE cm.post_id = ? AND cm.parent_comment_id IS NULL
        ORDER BY ' . comment_sort_sql($sort));
    $rootsStmt->execute([$postId]);
    $position = array_search((int)$root['id'], array_map('intval', $rootsStmt->fetchAll(PDO::FETCH_COLUMN)), true);
    if ($position === false) return null;

    return [
        'page' => intdiv($position, $limit) + 1,
        'root_id' => (int)$root['id'],
    ];
}

/* ---------- GIFs (GIPHY) ---------- */

/**
 * A GIPHY media URL we are willing to store and embed, or null. Only GIF, WebP
 * and MP4 media on giphy.com hosts are accepted, so a composer cannot attach an
 * arbitrary remote image to a post or comment.
 */
function giphy_url(string $url): ?string
{
    $url = trim($url);
    if ($url === '' || strlen($url) > 255) return null;
    $parts = parse_url($url);
    if (!$parts || strtolower((string)($parts['scheme'] ?? '')) !== 'https') return null;
    if (!preg_match('/^(?:[a-z0-9-]+\.)*giphy\.com$/i', (string)($parts['host'] ?? ''))) return null;
    if (!preg_match('/\.(?:gif|webp|mp4)$/i', (string)($parts['path'] ?? ''))) return null;
    return $url;
}

/** The GIPHY picker: a GIF button, its search panel, and the field it fills. */
function gif_picker(): string
{
    return '<span class="gif-picker-wrap">'
        . '<button class="gif-toggle" type="button" data-gif-toggle aria-expanded="false" title="Add a GIF from GIPHY" aria-label="Add a GIF from GIPHY">GIF</button>'
        . '<div class="gif-picker" data-gif-picker hidden></div>'
        . '<input type="hidden" name="gif_url" value="" data-gif-input>'
        . '<span class="gif-preview" data-gif-preview hidden></span>'
        . '</span>';
}

/** The GIPHY URL a comment ends with, if it ends with one. */
function comment_gif_url(string $text): ?string
{
    if (!preg_match('~(https://(?:[a-z0-9-]+\.)*giphy\.com/\S+)\s*$~i', $text, $match)) return null;
    return giphy_url($match[1]);
}

/** The same comment without the trailing GIF URL, so only the image shows. */
function comment_text_without_gif(string $text): string
{
    if (comment_gif_url($text) === null) return rtrim($text);
    return rtrim((string)preg_replace('~(https://(?:[a-z0-9-]+\.)*giphy\.com/\S+)\s*$~i', '', $text));
}

/** The GIPHY GIF a chat message carries on its last line, if any. */
function message_gif_url(string $body): ?string
{
    return comment_gif_url($body);
}

/**
 * A short inbox/room preview for a chat message body: GIF-only messages read
 * as "GIF" instead of showing the raw GIPHY URL.
 */
function message_preview_text(string $body, bool $hasAttachment = false): string
{
    $body = trim($body);
    // A finished call reads as a call, never as its stored marker line.
    $call = call_log_data($body);
    if ($call !== null) return call_log_snippet($call);
    if ($body === '') {
        return $hasAttachment ? 'Attachment' : '';
    }
    $gif = message_gif_url($body);
    if ($gif !== null) {
        $text = trim(comment_text_without_gif($body));
        if ($text === '') return 'GIF';
        return $text;
    }
    return $body;
}

/** A chat bubble's text and GIF: the URL line renders as an image, not text. */
function message_body_html(string $body): string
{
    if (trim($body) === '') return '';
    $gif = message_gif_url($body);
    $text = $gif !== null ? comment_text_without_gif($body) : rtrim($body);
    $html = trim($text) !== '' ? e($text) : '';
    if ($gif !== null) {
        $html .= '<img class="message-media message-gif" src="' . e($gif) . '" alt="GIF" loading="lazy" decoding="async">';
    }
    return $html;
}

/** Comments longer than this are trimmed to six lines behind a Show more button. */
const COMMENT_TRIM_LENGTH = 480;

/**
 * Body of one comment or reply. Long text carries a marker and a button;
 * assets/app.js applies the six-line clamp, so a visit without JavaScript still
 * reads the whole comment instead of a cut-off one.
 */
function comment_body_html(string $text): string
{
    // A comment may carry a GIPHY GIF on its own last line; that line becomes an
    // image instead of visible URL text.
    $gif = comment_gif_url($text);
    $body = $gif !== null ? comment_text_without_gif($text) : $text;
    $long = mb_strlen(trim($body)) > COMMENT_TRIM_LENGTH;
    $html = '';
    if (trim($body) !== '') {
        $html .= '<p class="comment-text"' . ($long ? ' data-comment-long="1"' : '') . '>'
            . nl2br(mention_links($body)) . '</p>'
            . ($long ? '<button class="comment-more" type="button" data-comment-more aria-expanded="false" hidden>Show more</button>' : '');
    }
    if ($gif !== null) {
        $html .= '<img class="comment-gif" src="' . e($gif) . '" alt="GIF" loading="lazy" decoding="async">';
    }
    return $html;
}

/**
 * One reply inside a thread. Shared by the thread renderer and the instant
 * reply endpoint, so a posted reply looks exactly like a rendered page.
 */
function render_comment_reply_row(array $reply, array $post, ?array $viewer, string $context, int $rootId, int $page = 1, string $sort = 'newest', ?array $state = null): void
{
    $context = comment_context($context);
    $base = $context . '.php';
    $showReports = true;
    $state = $state ?? ['likes' => 0, 'liked' => false, 'reactions' => []];
    ?>
            <div class="comment-row reply-row" id="comment-<?= (int)$reply['id'] ?>">
                <a class="comment-author" href="<?= e(url('profile.php?id=' . (int)$reply['user_id'])) ?>"><?= avatar_html($reply['commenter_picture'], $reply['commenter_name'], 'avatar avatar-small') ?></a>
                <div class="comment-bubble"><?php if (!empty($reply['is_pinned'])) pinned_badge('pin-badge-comment'); ?><strong><a class="comment-author-name" href="<?= e(url('profile.php?id=' . (int)$reply['user_id'])) ?>"><?= user_name($reply['commenter_name'], $reply['commenter_role'] ?? null) ?></a></strong><?php author_badge((int)$reply['user_id'], (int)($post['user_id'] ?? 0)); ?><?= comment_body_html((string)$reply['comment']) ?><div class="comment-footer"><small><?= e(time_ago($reply['created_at'])) ?></small><?= comment_like_html($reply, $state, $viewer) ?><?= comment_chips_html($state) ?><?php if ($viewer): ?><button class="comment-reply-toggle" type="button" data-reply-target="reply-form-<?= $rootId ?>" data-reply-name="<?= e($reply['commenter_name']) ?>" data-reply-to="<?= (int)$reply['id'] ?>" aria-controls="reply-form-<?= $rootId ?>" hidden>Reply</button><?php endif; ?></div><?php comment_actions_menu($reply, $post, $viewer, $page, $base, $showReports, $sort); ?></div>
            </div>
    <?php
}

/**
 * Render a page of root comments with their replies. Shared by the thread
 * pages and the infinite-scroll endpoint so appended pages match exactly.
 */
function render_comment_threads(array $thread, array $post, ?array $viewer, string $context = 'post'): void {
    $context = comment_context($context);
    $base = $context . '.php';
    // Comments are reportable from every thread page, not just post.php.
    $showReports = true;
    $postId = (int)($post['id'] ?? 0);
    $page = (int)($thread['page'] ?? 1);
    $sort = (string)($thread['sort'] ?? 'newest');
    $sortQuery = '&comments=' . urlencode($sort);
    $repliesByParent = $thread['repliesByParent'];
    $reactions = $thread['reactions'] ?? [];
    foreach ($thread['roots'] as $comment): ?>
        <?php $commentState = $reactions[(int)$comment['id']] ?? ['likes' => 0, 'liked' => false, 'reactions' => []]; ?>
        <div class="thread-root" id="comment-<?= (int)$comment['id'] ?>">
            <div class="comment-row">
                <a class="comment-author" href="<?= e(url('profile.php?id=' . (int)$comment['user_id'])) ?>"><?= avatar_html($comment['commenter_picture'], $comment['commenter_name'], 'avatar avatar-small') ?></a>
                <div class="comment-bubble"><?php if (!empty($comment['is_pinned'])) pinned_badge('pin-badge-comment'); ?><strong><a class="comment-author-name" href="<?= e(url('profile.php?id=' . (int)$comment['user_id'])) ?>"><?= user_name($comment['commenter_name'], $comment['commenter_role'] ?? null) ?></a></strong><?php author_badge((int)$comment['user_id'], (int)($post['user_id'] ?? 0)); ?><?= comment_body_html((string)$comment['comment']) ?><div class="comment-footer"><small><?= e(time_ago($comment['created_at'])) ?></small><?= comment_like_html($comment, $commentState, $viewer) ?><?= comment_chips_html($commentState) ?><?php if ($viewer): ?><button class="comment-reply-toggle" type="button" data-reply-toggle="reply-form-<?= (int)$comment['id'] ?>" aria-expanded="false" aria-controls="reply-form-<?= (int)$comment['id'] ?>" hidden>Reply</button><?php endif; ?></div><?php comment_actions_menu($comment, $post, $viewer, $page, $base, $showReports, $sort); ?></div>
            </div>
            <?php foreach (($repliesByParent[$comment['id']] ?? []) as $reply): ?>
            <?php render_comment_reply_row($reply, $post, $viewer, $context, (int)$comment['id'], $page, $sort, $reactions[(int)$reply['id']] ?? []); ?>
            <?php endforeach; ?>
            <?php
            $totalReplies = (int)($thread['replyCounts'][$comment['id']] ?? 0);
            $shownReplies = count($repliesByParent[$comment['id']] ?? []);
            $expanded = (int)($thread['expandedRootId'] ?? 0) === (int)$comment['id'];
            ?>
            <?php if ($totalReplies > $shownReplies): ?>
            <a class="more-link comments-all-replies" href="<?= e(url($base . '?id=' . $postId . '&page=' . $page . $sortQuery . '&all_replies=' . (int)$comment['id'] . '#comment-' . (int)$comment['id'])) ?>">View all <?= $totalReplies ?> replies</a>
            <?php elseif ($expanded && $totalReplies > 10): ?>
            <a class="more-link comments-all-replies" href="<?= e(url($base . '?id=' . $postId . '&page=' . $page . $sortQuery . '#comment-' . (int)$comment['id'])) ?>">Show fewer replies</a>
            <?php endif; ?>
            <?php if ($viewer): ?>
            <form class="comment-form reply-form" id="reply-form-<?= (int)$comment['id'] ?>" action="<?= e(url('add_comment.php')) ?>" method="post">
                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="post_id" value="<?= $postId ?>">
                <input type="hidden" name="parent_comment_id" value="<?= (int)$comment['id'] ?>">
                <input type="hidden" name="reply_to_comment" value="" data-reply-to-input>
                <input type="hidden" name="return_page" value="<?= $page ?>">
                <input type="hidden" name="context" value="<?= e($context) ?>">
                <input type="hidden" name="comment_sort" value="<?= e($sort) ?>">
                <input name="comment" maxlength="2000" placeholder="Reply to <?= e($comment['commenter_name']) ?>..." required data-emoji-input data-mention-input>
                <?= emoji_picker() ?>
                <?= gif_picker() ?>
                <button class="button button-small" type="submit">Reply</button>
            </form>
            <?php endif; ?>
        </div>
    <?php endforeach;
}

/** Render the item list and infinite-scroll sentinel. */
function render_comment_section(array $thread, array $post, ?array $viewer, string $context = 'post'): void {
    $context = comment_context($context);
    $postId = (int)($post['id'] ?? 0);
    $page = (int)($thread['page'] ?? 1);
    $totalPages = (int)($thread['totalPages'] ?? 1);
    $sort = (string)($thread['sort'] ?? 'newest');
    $sortQuery = '&comments=' . urlencode($sort);
    ?>
    <div id="comments-items" data-comments-items data-post-id="<?= $postId ?>" data-context="<?= e($context) ?>" data-comments-sort="<?= e($sort) ?>">
        <?php if ($thread['roots']): ?>
            <?php render_comment_threads($thread, $post, $viewer, $context); ?>
        <?php else: ?>
            <p class="muted" style="padding:20px;text-align:center;">No comments yet.</p>
        <?php endif; ?>
    </div>
    <?php if ($totalPages > 1 && ($page > 1 || $page < $totalPages)): ?>
        <div class="comments-fallback" data-comments-fallback>
            <?php if ($page > 1): ?><a class="more-link" rel="prev" href="<?= e(url($context . '.php?id=' . $postId . '&page=' . ($page - 1) . $sortQuery . '#comments-items')) ?>><?= icon('arrow-left') ?> Newer comments</a><?php endif; ?>
            <?php if ($page < $totalPages): ?><a class="more-link" rel="next" href="<?= e(url($context . '.php?id=' . $postId . '&page=' . ($page + 1) . $sortQuery . '#comments-items')) ?>">More comments →</a><?php endif; ?>
        </div>
    <?php endif; ?>
    <?php if ($totalPages > $page): ?>
        <div class="comments-sentinel" data-comments-sentinel data-post-id="<?= $postId ?>" data-next-page="<?= $page + 1 ?>" data-context="<?= e($context) ?>" data-comments-sort="<?= e($sort) ?>" hidden>
            <span class="comments-sentinel-status sr-only" data-comments-status role="status" aria-live="polite"></span>
            <button class="button button-small button-secondary" type="button" data-comments-load-more aria-controls="comments-items">Load more comments</button>
        </div>
    <?php endif; ?>
    <?php
}

/**
 * Image picker for post forms. assets/app.js turns the previews div into
 * thumbnails with remove buttons and keeps input.files in sync.
 */
function image_upload_field(string $label = 'Images', int $max = 6): void {
    ?>
    <div class="upload-field" data-upload data-upload-max="<?= $max ?>">
        <div class="upload-bar">
            <span class="upload-title"><?= e($label) ?></span>
            <label class="file-label upload-add"><?= icon('image') ?> Add images
                <input class="upload-input" type="file" name="images[]" accept="image/jpeg,image/png,image/webp,image/gif" multiple data-upload-input data-crop-default="square">
            </label>
            <span class="upload-hint" data-upload-hint>Up to <?= $max ?> · 5MB each · JPG, PNG, WEBP or GIF</span>
        </div>
        <div class="upload-previews" data-upload-previews hidden></div>
    </div>
    <?php
}

/**
 * Render a post's images as a gallery. The layout follows the image count
 * (1, 2, 3 and 4+ tiles like Facebook); the fourth tile of a larger set shows
 * "+N" and every tile opens the shared image viewer in assets/app.js.
 */
function render_post_gallery(array $post, string $alt = 'Post image'): void {
    $images = merge_image_paths($post['image'] ?? null, $post['images'] ?? []);
    // Drop rows whose file is gone, so the post shows text instead of a break.
    $images = array_values(array_filter($images, 'upload_is_present'));
    if (!$images) return;

    $total = count($images);
    $count = $total > 4 ? 'more' : (string)$total;
    ?>
    <div class="post-gallery" data-gallery data-count="<?= $count ?>">
        <?php foreach ($images as $i => $path): ?>
            <?php $remote = preg_match('~^https://~i', (string)$path) === 1; ?>
            <?php $src = e($remote ? (string)$path : url((string)$path)); ?>
            <a class="gallery-item" href="<?= $src ?>" data-gallery-item data-full="<?= $src ?>" aria-label="Open image <?= $i + 1 ?> of <?= $total ?>">
                <?php if ($remote): ?>
                    <img src="<?= $src ?>" alt="GIF <?= $i + 1 ?> of <?= $total ?>" loading="<?= $i === 0 ? 'eager' : 'lazy' ?>" decoding="async">
                <?php else: ?>
                    <?= responsive_image_tag((string)$path, $alt . ' ' . ($i + 1) . ' of ' . $total, '(max-width: 768px) 100vw, 640px', $i === 0) ?>
                <?php endif; ?>
                <?php if ($count === 'more' && $i === 3): ?><span class="gallery-more" aria-hidden="true">+<?= $total - 4 ?></span><?php endif; ?>
            </a>
        <?php endforeach; ?>
    </div>
    <?php
}

/* ---------- @mentions ---------- */

/** The shared connection, when one is available (CLI helpers may not have it). */
function mention_db(): ?PDO
{
    $pdo = $GLOBALS['pdo'] ?? null;
    return $pdo instanceof PDO ? $pdo : null;
}

/**
 * Users named in a piece of text as @name, keyed by lower-case display name.
 *
 * Display names are free text and may contain spaces ("@Nezuko Kamadu"), so
 * every @ is read as up to four words and each shorter prefix is tried; the
 * longest name belonging to a real account wins. Lookups are cached for the
 * request and resolved in one query per unseen batch.
 *
 * @return array<string,int> lower-case display name => user id
 */
function mention_map(string $text): array
{
    static $known = [];
    if ($text === '' || !str_contains($text, '@')) return [];
    if (!preg_match_all('/@([\p{L}\p{N}][\p{L}\p{N}\'_-]*(?:[ \t]+[\p{L}\p{N}][\p{L}\p{N}\'_-]*){0,3})/u', $text, $matches)) {
        return [];
    }

    $candidates = [];
    foreach ($matches[1] as $raw) {
        $words = preg_split('/[ \t]+/u', trim((string)$raw)) ?: [];
        for ($take = count($words); $take >= 1; $take--) {
            $name = implode(' ', array_slice($words, 0, $take));
            $candidates[strtolower($name)] = $name;
            // "@Karl's post" reads "Karl's" as one word; also try "Karl".
            $trimmed = rtrim($name, "'_-");
            if ($trimmed !== '' && $trimmed !== $name) $candidates[strtolower($trimmed)] = $trimmed;
        }
    }
    if (!$candidates) return [];

    $unresolved = [];
    foreach ($candidates as $lower => $name) {
        if (!array_key_exists($lower, $known)) $unresolved[$lower] = $name;
    }
    if ($unresolved) {
        $pdo = mention_db();
        if ($pdo instanceof PDO) {
            $names = array_values($unresolved);
            $marks = implode(',', array_fill(0, count($names), '?'));
            $stmt = $pdo->prepare("SELECT id, name FROM users WHERE status = 'active' AND LOWER(name) IN ($marks)");
            $stmt->execute($names);
            foreach ($stmt->fetchAll() as $row) {
                $known[strtolower((string)$row['name'])] = (int)$row['id'];
            }
            // "@admin" (any case) is an alias for the site's primary admin. A
            // real account actually named Admin, matched above, always wins.
            if (array_key_exists('admin', $unresolved) && empty($known['admin'])) {
                $adminId = $pdo->query("SELECT id FROM users WHERE role = 'admin' AND status = 'active' ORDER BY id LIMIT 1")->fetchColumn();
                if ($adminId) $known['admin'] = (int)$adminId;
            }
        }
        foreach ($unresolved as $lower => $name) {
            if (!isset($known[$lower])) $known[$lower] = null;
        }
    }

    $found = [];
    foreach ($candidates as $lower => $name) {
        if (!empty($known[$lower])) $found[$lower] = (int)$known[$lower];
    }
    return $found;
}

/** Regex matching any resolved @name, longest name first. */
function mention_pattern(array $map): string
{
    $names = array_keys($map);
    usort($names, static fn(string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));
    $alternatives = array_map(
        static fn(string $name): string => str_replace(' ', '\\s+', preg_quote($name, '/')),
        $names
    );
    return '/(?<![\p{L}\p{N}_@\/])@(' . implode('|', $alternatives) . ')(?![\p{L}\p{N}_])/iu';
}

/**
 * Escape plain text (comments, answers) and turn @mentions into profile links.
 * Newlines are left in place so callers can still apply nl2br().
 */
function mention_links(string $text): string
{
    $map = mention_map($text);
    if (!$map) return e($text);
    $pattern = mention_pattern($map);
    $out = '';
    $offset = 0;
    if (preg_match_all($pattern, $text, $matches, PREG_OFFSET_CAPTURE)) {
        foreach ($matches[0] as $index => $whole) {
            [$matched, $position] = $whole;
            $name = (string)$matches[1][$index][0];
            $id = $map[strtolower($name)] ?? 0;
            $out .= e(substr($text, $offset, $position - $offset));
            $out .= '<a class="mention" href="' . e(url('profile.php?id=' . $id)) . '">@' . e($name) . '</a>';
            $offset = $position + strlen($matched);
        }
    }
    return $out . e(substr($text, $offset));
}

/**
 * Rewrite @mentions in Markdown as profile links before Parsedown runs, so the
 * link survives safe mode. Fenced and inline code are left untouched.
 */
function mention_markdown(string $text): string
{
    $map = mention_map($text);
    if (!$map) return $text;
    $pattern = mention_pattern($map);
    $replace = static function (array $matches) use ($map): string {
        $id = $map[strtolower($matches[1])] ?? 0;
        return $id > 0 ? '[@' . $matches[1] . '](' . url('profile.php?id=' . $id) . ')' : $matches[0];
    };
    $lines = preg_split('/\R/', $text) ?: [$text];
    $inFence = false;
    foreach ($lines as $index => $line) {
        if (preg_match('/^\s*(?:```|~~~)/', $line)) {
            $inFence = !$inFence;
            continue;
        }
        if ($inFence) continue;
        $parts = preg_split('/(`+[^`]*`+)/', $line, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$line];
        foreach ($parts as $partIndex => $part) {
            if ($partIndex % 2 === 1) continue; // inline code span
            $parts[$partIndex] = preg_replace_callback($pattern, $replace, $part) ?? $part;
        }
        $lines[$index] = implode('', $parts);
    }
    return implode("\n", $lines);
}

/**
 * Notify every active user mentioned in $text, skipping the author and anyone
 * who already has a notification for this item (post owner, reply target).
 */
function notify_mentions(PDO $pdo, string $text, int $actorId, ?int $postId = null, ?int $commentId = null, ?int $answerId = null, array $alreadyNotified = []): void
{
    $map = mention_map($text);
    if (!$map) return;
    $skip = [];
    foreach (array_merge([$actorId], $alreadyNotified) as $id) $skip[(int)$id] = true;
    foreach ($map as $id) {
        $id = (int)$id;
        if ($id <= 0 || isset($skip[$id])) continue;
        $skip[$id] = true;
        create_notification($pdo, $id, $actorId, 'mention', $postId, $commentId, $answerId);
    }
}

/* ---------- Markdown ---------- */

/** Render user-written Markdown. Safe mode escapes raw HTML. */
function render_markdown(string $text): string {
    static $parser = null;
    if ($parser === null) {
        $parser = new Parsedown();
        $parser->setSafeMode(true);
        $parser->setBreaksEnabled(true);
    }
    return $parser->text(mention_markdown($text));
}

/** Markdown teaser for feeds: truncates, closing any open code fence. */
function render_markdown_excerpt(string $text, int $limit = 700): string {
    $truncated = mb_strlen($text) > $limit;
    $excerpt = $truncated ? mb_substr($text, 0, $limit) : $text;
    if ($truncated && substr_count($excerpt, '```') % 2 === 1) $excerpt .= "\n```";
    return render_markdown($excerpt) . ($truncated ? '<p class="md-more">…</p>' : '');
}

/** highlight.js language class for a free-text language name. */
function code_language_class(?string $language): string {
    $slug = preg_replace('/[^a-z0-9+#]/', '', strtolower(trim((string)$language))) ?: '';
    $aliases = ['c#' => 'csharp', 'c++' => 'cpp', 'js' => 'javascript', 'ts' => 'typescript', 'py' => 'python', 'sh' => 'bash', 'md' => 'markdown', 'html' => 'xml'];
    return $aliases[$slug] ?? ($slug !== '' ? $slug : 'plaintext');
}

/* ---------- Polls ---------- */

/**
 * Check every image picked for a poll option before any file is stored, and
 * return each option's file extension by its posted index. An image needs the
 * option text beside it, and a poll carries at most six, so a refused upload
 * leaves nothing behind and no option can hide a picture on its own.
 *
 * @return array<int,string>
 */
function validate_poll_option_images(array $texts, array $files): array
{
    if (count($files) > 6) throw new RuntimeException('A poll can carry up to 6 option images.');
    $extensions = [];
    foreach ($files as $index => $file) {
        if (trim((string)($texts[$index] ?? '')) === '') {
            throw new RuntimeException('An option image needs option text beside it.');
        }
        $extensions[$index] = image_upload_extension($file);
    }
    return $extensions;
}

/** Store the poll option images that validate_poll_option_images() accepted. */
function store_poll_option_images(array $files, array $extensions, string $folder = 'uploads'): array
{
    $paths = [];
    foreach ($extensions as $index => $extension) {
        $paths[$index] = store_uploaded_image($files[$index], $folder, $extension);
    }
    return $paths;
}

/** Where a poll's vote form sends the reader back to. */
function poll_return_path(int $postId, bool $changing = false): string {
    return 'post.php?id=' . $postId . ($changing ? '&change_poll=1' : '');
}

/** True once a poll's optional end date has passed. */
function poll_closed(?string $endsAt): bool {
    if ($endsAt === null || $endsAt === '') return false;
    $time = strtotime($endsAt);
    return $time !== false && $time < time();
}

/** One poll's options with their counts, the total and the viewer's choice. */
function poll_state(PDO $pdo, int $postId, ?array $viewer): array {
    $stmt = $pdo->prepare('SELECT o.id, o.option_text, o.image_path, o.position,
            (SELECT COUNT(*) FROM poll_votes v WHERE v.option_id = o.id) AS vote_count
        FROM poll_options o WHERE o.post_id = ? ORDER BY o.position ASC, o.id ASC');
    $stmt->execute([$postId]);
    $options = $stmt->fetchAll();
    $total = 0;
    foreach ($options as $option) $total += (int)$option['vote_count'];
    $mine = 0;
    if ($viewer) {
        $mineStmt = $pdo->prepare('SELECT option_id FROM poll_votes WHERE post_id = ? AND user_id = ?');
        $mineStmt->execute([$postId, (int)$viewer['id']]);
        $mine = (int)($mineStmt->fetchColumn() ?: 0);
    }
    return ['options' => $options, 'total' => $total, 'mine' => $mine];
}

/**
 * The poll under a post. Before voting the options are submit buttons; after
 * voting, or once the poll has closed, the counts and bars replace them, with
 * a way back to the options while the poll is still open.
 */
function render_poll_html(array $post, ?array $viewer, bool $changing = false, ?string $returnTo = null): void {
    global $pdo;
    if (!($pdo instanceof PDO)) return;
    $postId = (int)$post['id'];
    $state = poll_state($pdo, $postId, $viewer);
    if (count($state['options']) < 2) return;
    $closed = poll_closed($post['poll_ends_at'] ?? null);
    $voted = $state['mine'] > 0;
    $showOptions = !$closed && $viewer && (!$voted || $changing);
    $endsAt = !empty($post['poll_ends_at']) ? strtotime((string)$post['poll_ends_at']) : false;
    // Stay where the reader voted instead of always jumping to the post page.
    $returnPath = $returnTo !== null ? $returnTo : poll_return_path($postId);
    ?>
    <div class="poll" id="poll-<?= $postId ?>">
        <div class="poll-head">
            <span class="poll-badge"><?= icon('poll') ?> Poll</span>
            <span class="poll-meta"><?= (int)$state['total'] ?> vote<?= $state['total'] === 1 ? '' : 's' ?><?php if ($closed): ?> · <strong>Closed</strong><?php elseif ($endsAt): ?> · closes <?= e(date('j M Y', $endsAt)) ?><?php endif; ?></span>
        </div>
        <?php if ($showOptions): ?>
            <form class="poll-options" action="<?= e(url('poll_vote.php')) ?>" method="post">
                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="post_id" value="<?= $postId ?>">
                <input type="hidden" name="return_to" value="<?= e($returnPath) ?>">
                <?php foreach ($state['options'] as $option): ?>
                    <button class="poll-option<?= (int)$option['id'] === $state['mine'] ? ' is-mine' : '' ?>" type="submit" name="option_id" value="<?= (int)$option['id'] ?>">
                        <?php if (!empty($option['image_path'])): ?><img class="poll-option-image" src="<?= e(url($option['image_path'])) ?>" alt="" loading="lazy" decoding="async"><?php endif; ?>
                        <span class="poll-option-text"><?= e($option['option_text']) ?></span>
                        <?php if ((int)$option['id'] === $state['mine']): ?><span class="poll-option-tag">Your vote</span><?php endif; ?>
                    </button>
                <?php endforeach; ?>
            </form>
            <?php if ($changing): ?><a class="more-link poll-cancel" href="<?= e(poll_return_path($postId)) ?>">Cancel change</a><?php endif; ?>
        <?php else: ?>
            <ul class="poll-results">
                <?php foreach ($state['options'] as $option):
                    $count = (int)$option['vote_count'];
                    $share = $state['total'] > 0 ? (int)round($count * 100 / $state['total']) : 0;
                    ?>
                    <li class="poll-result<?= (int)$option['id'] === $state['mine'] ? ' is-mine' : '' ?>">
                        <span class="poll-result-bar" style="width: <?= $share ?>%"></span>
                        <span class="poll-result-line">
                            <?php if (!empty($option['image_path'])): ?><img class="poll-option-image" src="<?= e(url($option['image_path'])) ?>" alt="" loading="lazy" decoding="async"><?php endif; ?>
                            <span class="poll-result-text"><?= e($option['option_text']) ?><?php if ((int)$option['id'] === $state['mine']): ?> <span class="poll-result-tag">✓ Your vote</span><?php endif; ?></span>
                            <span class="poll-result-count"><?= $count ?> · <?= $share ?>%</span>
                        </span>
                    </li>
                <?php endforeach; ?>
            </ul>
            <div class="poll-foot">
                <?php if ($closed): ?>
                    <span>Poll closed<?= $voted ? '' : ' before you voted' ?>.</span>
                <?php elseif (!$viewer): ?>
                    <a class="more-link" href="<?= e(url('login.php')) ?>">Log in to vote</a>
                <?php elseif ($voted): ?>
                    <a class="more-link" href="<?= e(poll_return_path($postId, true)) ?>">Change vote</a>
                <?php else: ?>
                    <span>Pick an option to vote.</span>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </div>
    <?php
}

/** Render a post card for feeds/listings. Expects full row incl. tags. */
function render_post_card(array $post, ?array $viewer, array $opts = []): void {
    $type = $post['post_type'] ?? 'discussion';
    $typeLabels = ['discussion' => 'Discussion', 'question' => 'Question', 'snippet' => 'Code Snippet', 'project' => 'Project', 'poll' => 'Poll'];
    $typeClass = ['discussion' => 'type-discussion', 'question' => 'type-question', 'snippet' => 'type-snippet', 'project' => 'type-project', 'poll' => 'type-poll'];
    $typeIcons = ['discussion' => 'comment', 'question' => 'question', 'snippet' => 'code', 'project' => 'project', 'poll' => 'poll'];
    $typeLabel = $typeLabels[$type] ?? $type;
    $mine = $viewer && (int)$viewer['id'] === (int)$post['user_id'];
    $highlight = trim((string)($opts['highlight'] ?? ''));
    $excerptLimit = 700;
    $excerptTruncated = mb_strlen((string)$post['content']) > $excerptLimit;
    ?>
    <article class="card post" id="post-<?= (int)$post['id'] ?>">
        <a class="post-card-link" href="<?= e(url('post.php?id=' . (int)$post['id'])) ?>" tabindex="-1" aria-hidden="true"></a>
        <?php auto_hidden_notice($post, $viewer); ?>
        <div class="post-head">
            <a class="author" href="<?= e(url('profile.php?id=' . $post['user_id'])) ?>">
                <?= avatar_html($post['author_picture'] ?? null, $post['author_name'] ?? '?') ?>
                <span><span class="name-row"><strong><?= user_name_html($highlight !== '' ? highlight_search_terms($post['author_name'] ?? '', $highlight) : e($post['author_name'] ?? ''), $post['author_role'] ?? null) ?></strong></span>
                    <?php if (!empty($post['author_headline'])): ?><small class="author-headline"><?= $highlight !== '' ? highlight_search_terms($post['author_headline'], $highlight) : e($post['author_headline']) ?></small><?php endif; ?>
                    <small><?= e(time_ago($post['created_at'])) ?></small></span>
            </a>
            <div class="post-head-right">
                <?php if (!empty($post['is_pinned'])): ?>
                    <?php pinned_badge('', 'Pinned', 'Pinned for everyone by an admin'); ?>
                <?php elseif ($viewer && viewer_pinned_post_id($viewer) === (int)$post['id']): ?>
                    <?php pinned_badge('pin-badge-personal', 'Pinned by you', 'You pinned this to the top of your feed'); ?>
                <?php endif; ?>
                <span class="type-pill type-pill-icon <?= $typeClass[$type] ?>" title="<?= e($typeLabel) ?>" aria-label="<?= e($typeLabel) ?>"><?= icon($typeIcons[$type] ?? 'comment', 'type-icon') ?><span class="type-pill-text"><?= e($typeLabel) ?></span></span>
                <?php visibility_pill($post); ?>
                <?php if ($viewer): ?>
                    <?php post_options_menu($post, $viewer, $opts['return_to'] ?? 'index.php'); ?>
                <?php endif; ?>
            </div>
        </div>
        <?php if (!empty($post['title'])): ?><h3 class="post-title"><a class="title-link" href="<?= e(url('post.php?id=' . $post['id'])) ?>"><?= $highlight !== '' ? highlight_search_terms($post['title'], $highlight) : e($post['title']) ?></a></h3><?php endif; ?>
        <?php if ($type === 'question' && isset($post['answer_count'])): ?>
            <div class="qa-status <?= (int)$post['answer_count'] > 0 ? 'has-answers' : '' ?><?= !empty($post['accepted_answer_id']) ? ' is-accepted' : '' ?>">
                <?= (int)$post['answer_count'] ?> answer<?= (int)$post['answer_count'] === 1 ? '' : 's' ?><?= !empty($post['accepted_answer_id']) ? ' · solved' : '' ?>
            </div>
        <?php endif; ?>
        <div class="post-content"><?= render_markdown_excerpt($post['content'], $excerptLimit) ?></div>
        <?php if ($excerptTruncated): ?><a class="more-link" href="<?= e(url('post.php?id=' . (int)$post['id'])) ?>">Read more</a><?php endif; ?>
        <?php if ($type === 'poll'): ?><?php render_poll_html($post, $viewer, false, $opts['return_to'] ?? null); ?><?php endif; ?>
        <?php if ($type === 'snippet' && !empty($post['code_content'])): ?>
            <div class="code-block" data-code>
                <div class="code-block-head"><span><?= e($post['programming_language'] ?: 'Code') ?></span><button type="button" class="copy-btn" data-copy>Copy</button></div>
                <pre><code class="language-<?= e(code_language_class($post['programming_language'] ?? null)) ?>"><?= e(mb_substr($post['code_content'], 0, 600)) ?><?= mb_strlen($post['code_content']) > 600 ? "\n…" : '' ?></code></pre>
            </div>
        <?php endif; ?>
        <?php if ($type === 'project'): ?>
            <div class="project-links">
                <?php if (!empty($post['repository_url'])): ?><a class="chip-link" href="<?= e($post['repository_url']) ?>" target="_blank" rel="noopener noreferrer">Repository ↗</a><?php endif; ?>
                <?php if (!empty($post['demo_url'])): ?><a class="chip-link" href="<?= e($post['demo_url']) ?>" target="_blank" rel="noopener noreferrer">Live demo ↗</a><?php endif; ?>
            </div>
        <?php endif; ?>
        <?php render_post_gallery($post); ?>
        <?php if (!empty($post['tags'])): ?>
            <div class="tag-row">
                <?php foreach ($post['tags'] as $tag): ?>
                    <a class="tag-chip" href="<?= e(url('index.php?tag=' . urlencode($tag['slug']))) ?>">#<?= e($tag['name']) ?></a>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
        <div class="post-stats"><span><?= (int)$post['like_count'] ?> likes</span><span><?= (int)($post['comment_count'] ?? 0) ?> comments</span></div>
        <div class="post-actions">
            <?php if ($viewer): ?>
            <form action="<?= e(url('toggle_like.php')) ?>" method="post">
                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="post_id" value="<?= (int)$post['id'] ?>">
                <input type="hidden" name="return_to" value="<?= e($opts['return_to'] ?? '') ?>">
                <button class="action-button <?= !empty($post['liked_by_me']) ? 'is-liked' : '' ?>" type="submit"><?= icon('heart') ?> <?= !empty($post['liked_by_me']) ? 'Liked' : 'Like' ?></button>
            </form>
            <form action="<?= e(url('toggle_bookmark.php')) ?>" method="post">
                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="post_id" value="<?= (int)$post['id'] ?>">
                <input type="hidden" name="return_to" value="<?= e($opts['return_to'] ?? '') ?>">
                <button class="action-button <?= !empty($post['bookmarked_by_me']) ? 'is-bookmarked' : '' ?>" type="submit"><?= icon('bookmark') ?> <?= !empty($post['bookmarked_by_me']) ? 'Saved' : 'Save' ?></button>
            </form>
            <?php else: ?>
            <a class="action-button" href="<?= e(url('login.php')) ?>"><?= icon('heart') ?> Like</a>
            <a class="action-button" href="<?= e(url('login.php')) ?>"><?= icon('bookmark') ?> Save</a>
            <?php endif; ?>
            <a class="action-button" href="<?= e(url('post.php?id=' . $post['id'])) ?>"><?= icon($type === 'question' ? 'reply' : 'comment') ?> <?= $type === 'question' ? 'Answer' : 'Comment' ?></a>
            <?php if ($type === 'project'): ?>
            <a class="action-button" href="<?= e(url('room.php?id=' . $post['id'])) ?>" title="Project room"><?= icon('users') ?> Room</a>
            <?php if ($viewer && !$mine): ?>
            <a class="action-button" href="<?= e(url('messages.php?with=' . (int)$post['user_id'])) ?>" title="Message the author"><?= icon('send') ?> Message</a>
            <?php endif; ?>
            <?php endif; ?>
            <button type="button" class="action-button" data-share="<?= e(url('post.php?id=' . $post['id'])) ?>"><?= icon('share') ?> Share</button>
        </div>
    </article>
    <?php
}

/**
 * Ranked community posts for a feed with little or nothing to show yet.
 *
 * Engagement (likes, comments, answers, a pinned or accepted post) is divided
 * by the post's age, so a lively recent post outranks an old popular one. The
 * candidates are then interleaved by post type, so a newcomer sees discussions,
 * questions, snippets and projects instead of only one kind.
 *
 * @param int[] $excludeIds Posts already shown in the feed.
 */
function suggested_feed_posts(PDO $pdo, ?array $viewer, int $limit = 8, array $excludeIds = []): array
{
    $limit = max(1, min(20, $limit));
    [$visibilitySql, $params] = post_visibility_sql($viewer);
    $where = [$visibilitySql];
    if ($viewer) {
        // Discovery shows other people's work; your own posts are already in your feed.
        $where[] = 'p.user_id <> ?';
        $params[] = (int)$viewer['id'];
    }
    $excludeIds = array_slice(array_values(array_filter(array_map('intval', $excludeIds), static fn (int $id): bool => $id > 0)), 0, 100);
    if ($excludeIds) {
        $where[] = 'p.id NOT IN (' . implode(',', array_fill(0, count($excludeIds), '?')) . ')';
        array_push($params, ...$excludeIds);
    }
    $viewerId = $viewer ? (int)$viewer['id'] : 0;

    $sql = "SELECT p.id, p.user_id, p.category_id, p.post_type, p.poll_ends_at, p.title, p.content, p.programming_language, p.code_content, p.repository_url, p.demo_url, p.accepted_answer_id, p.image, p.visibility, p.is_pinned, p.created_at,
           u.name AS author_name, u.profile_picture AS author_picture, u.headline AS author_headline, u.role AS author_role,
           c.category_name,
           (SELECT COUNT(*) FROM likes l WHERE l.post_id = p.id) AS like_count,
           (SELECT COUNT(*) FROM comments cm WHERE cm.post_id = p.id) AS comment_count,
           (SELECT COUNT(*) FROM answers a WHERE a.question_post_id = p.id) AS answer_count,
           " . ($viewerId ? "EXISTS(SELECT 1 FROM likes ml WHERE ml.post_id = p.id AND ml.user_id = {$viewerId}) AS liked_by_me, " : '0 AS liked_by_me, ') .
        ($viewerId ? "EXISTS(SELECT 1 FROM post_bookmarks mb WHERE mb.post_id = p.id AND mb.user_id = {$viewerId}) AS bookmarked_by_me" : '0 AS bookmarked_by_me') . "
        FROM posts p
        JOIN users u ON u.id = p.user_id
        LEFT JOIN categories c ON c.id = p.category_id
        WHERE " . implode(' AND ', $where) . "
        ORDER BY ((like_count * 4 + comment_count * 3 + answer_count * 2
                   + IF(p.is_pinned = 1, 4, 0)
                   + IF(p.accepted_answer_id IS NULL, 0, 3))
                  / POW(1 + TIMESTAMPDIFF(HOUR, p.created_at, NOW()) / 24, 0.7)) DESC,
                 p.created_at DESC
        LIMIT " . ($limit * 4);
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();

    // Round-robin the post types so one type cannot fill the whole suggestion list.
    $byType = [];
    foreach ($rows as $row) $byType[$row['post_type'] ?? 'discussion'][] = $row;
    $picked = [];
    while (count($picked) < $limit) {
        $added = false;
        foreach (['discussion', 'question', 'snippet', 'project'] as $type) {
            if (empty($byType[$type]) || count($picked) >= $limit) continue;
            $picked[] = array_shift($byType[$type]);
            $added = true;
        }
        if (!$added) break;
    }

    return $picked ? attach_images($pdo, attach_tags($pdo, $picked)) : [];
}

/**
 * Pick developers worth suggesting to a viewer.
 *
 * Audience size is only one weak signal. The ranking rewards what someone
 * actually contributes: accepted answers, votes their answers earned, and the
 * likes/comments/bookmarks their public posts collected, plus how many answers,
 * projects and snippets they publish. For a signed-in viewer it also adds shared
 * tag interests and "people you follow follow them", so the list is personal
 * rather than a global popularity chart.
 *
 * Counts are log-damped, so an account with a thousand followers cannot bury a
 * consistently helpful contributor; the whole score fades with inactivity; and
 * a small deterministic jitter rotates near-ties weekly so the same people are
 * not suggested forever.
 *
 * Cost is bounded: one candidate query (at most 120 rows), one aggregate pass
 * over exactly those candidates, and at most two small viewer lookups.
 *
 * @return array<int, array<string, mixed>> rows with id, name, headline,
 *         profile_picture, role, followers_count, posts_count and score,
 *         ordered best first.
 */
function suggested_developers(PDO $pdo, ?array $viewer = null, int $limit = 4): array
{
    $limit = max(1, min(24, $limit));
    $viewerId = $viewer ? (int)$viewer['id'] : 0;
    $poolSize = 120;

    // 1) Candidate pool. Only active people with something public to show, and
    //    never the viewer or someone the viewer already follows. Ordering by
    //    last activity keeps the pool useful for people who answer but never
    //    post; the real ranking happens below.
    $pool = $pdo->query("
        SELECT u.id,
               COALESCE((SELECT MAX(p.created_at) FROM posts p WHERE p.user_id = u.id AND p.visibility = 'public'),
                        (SELECT MAX(a.created_at) FROM answers a WHERE a.user_id = u.id),
                        u.created_at) AS last_activity
        FROM users u
        WHERE u.status = 'active'
          AND u.id <> {$viewerId}
          AND (EXISTS (SELECT 1 FROM posts p WHERE p.user_id = u.id AND p.visibility = 'public')
               OR EXISTS (SELECT 1 FROM answers a WHERE a.user_id = u.id))"
        . ($viewerId
            ? " AND NOT EXISTS (SELECT 1 FROM follows f WHERE f.follower_id = {$viewerId} AND f.followed_id = u.id)"
            : '')
        . "
        ORDER BY last_activity DESC, u.id DESC
        LIMIT {$poolSize}")->fetchAll();

    if (!$pool) return [];

    $candidateIds = [];
    $lastActivity = [];
    foreach ($pool as $row) {
        $candidateIds[] = (int)$row['id'];
        $lastActivity[(int)$row['id']] = (string)$row['last_activity'];
    }
    $inSql = implode(',', $candidateIds);

    // 2) Viewer-side signals: tags they interact with, and who they follow.
    $interestTagIds = [];
    $followingIds = [];
    if ($viewerId) {
        $tagStmt = $pdo->prepare("
            SELECT pt.tag_id, COUNT(*) AS uses
            FROM post_tags pt
            WHERE pt.post_id IN (
                SELECT post_id FROM likes WHERE user_id = ?
                UNION SELECT post_id FROM post_bookmarks WHERE user_id = ?
                UNION SELECT id FROM posts WHERE user_id = ?
            )
            GROUP BY pt.tag_id
            ORDER BY uses DESC
            LIMIT 24");
        $tagStmt->execute([$viewerId, $viewerId, $viewerId]);
        $interestTagIds = array_map(static fn($r) => (int)$r['tag_id'], $tagStmt->fetchAll());

        $followStmt = $pdo->prepare('SELECT followed_id FROM follows WHERE follower_id = ? LIMIT 200');
        $followStmt->execute([$viewerId]);
        $followingIds = array_map(static fn($r) => (int)$r['followed_id'], $followStmt->fetchAll());
    }
    $interestTagSql = $interestTagIds ? implode(',', $interestTagIds) : '0';

    // 3) Contribution signals for the candidate pool only, public content only.
    $rows = $pdo->query("
        SELECT u.id, u.name, u.headline, u.profile_picture, u.role,
               (SELECT COUNT(*) FROM posts p WHERE p.user_id = u.id AND p.visibility = 'public') AS posts_count,
               (SELECT COUNT(*) FROM posts p WHERE p.user_id = u.id AND p.visibility = 'public' AND p.post_type = 'project') AS projects_count,
               (SELECT COUNT(*) FROM posts p WHERE p.user_id = u.id AND p.visibility = 'public' AND p.post_type = 'snippet') AS snippets_count,
               (SELECT COUNT(*) FROM likes l JOIN posts p ON p.id = l.post_id WHERE p.user_id = u.id AND p.visibility = 'public') AS likes_received,
               (SELECT COUNT(*) FROM comments c JOIN posts p ON p.id = c.post_id WHERE p.user_id = u.id AND p.visibility = 'public') AS comments_received,
               (SELECT COUNT(*) FROM post_bookmarks b JOIN posts p ON p.id = b.post_id WHERE p.user_id = u.id AND p.visibility = 'public') AS bookmarks_received,
               (SELECT COUNT(*) FROM answers a WHERE a.user_id = u.id) AS answers_given,
               (SELECT COUNT(*) FROM answer_votes v JOIN answers a ON a.id = v.answer_id WHERE a.user_id = u.id) AS answer_votes_received,
               (SELECT COUNT(*) FROM posts q JOIN answers a ON a.id = q.accepted_answer_id WHERE a.user_id = u.id) AS accepted_answers,
               (SELECT COUNT(*) FROM follows f WHERE f.followed_id = u.id) AS followers_count,
               (SELECT COUNT(DISTINCT pt.tag_id) FROM post_tags pt JOIN posts p ON p.id = pt.post_id
                 WHERE p.user_id = u.id AND p.visibility = 'public' AND pt.tag_id IN ({$interestTagSql})) AS tag_matches
        FROM users u
        WHERE u.id IN ({$inSql})")->fetchAll();

    // 4) Second-degree follows: how many people the viewer follows already
    //    follow this candidate. One grouped query, both sides bounded.
    $secondDegree = [];
    if ($viewerId && $followingIds) {
        $secondStmt = $pdo->query("
            SELECT f.followed_id AS id, COUNT(DISTINCT f.follower_id) AS mutuals
            FROM follows f
            WHERE f.follower_id IN (" . implode(',', $followingIds) . ")
              AND f.followed_id IN ({$inSql})
            GROUP BY f.followed_id");
        foreach ($secondStmt->fetchAll() as $r) {
            $secondDegree[(int)$r['id']] = (int)$r['mutuals'];
        }
    }

    // 5) Score. Weights express "proof of helpfulness" first and popularity
    //    last; log damping keeps a single viral post from deciding the ranking.
    $weights = [
        'accepted_answers'      => 9.0,
        'answer_votes_received' => 6.0,
        'likes_received'        => 3.2,
        'projects_count'        => 2.4,
        'bookmarks_received'    => 2.4,
        'comments_received'     => 2.0,
        'tag_matches'           => 1.6,
        'followers_count'       => 1.4,
        'answers_given'         => 1.2,
        'snippets_count'        => 1.2,
        'posts_count'           => 0.8,
    ];
    $secondDegreeWeight = 4.5;
    $now = time();
    $rotationSeed = ($viewerId ?: 'guest') . ':' . date('o-W');

    $scored = [];
    foreach ($rows as $row) {
        $score = 0.0;
        foreach ($weights as $field => $weight) {
            $count = max(0, (int)($row[$field] ?? 0));
            if ($count > 0) $score += $weight * log(1 + $count, 2);
        }
        $score += $secondDegreeWeight * log(1 + ($secondDegree[(int)$row['id']] ?? 0), 2);

        $last = $lastActivity[(int)$row['id']] ?? '';
        $daysIdle = $last !== '' ? max(0.0, ($now - (int)strtotime($last)) / 86400) : 365.0;
        $score /= 1 + $daysIdle / 180;

        // Up to 5% deterministic movement, stable within a week per viewer.
        $jitter = (hexdec(substr(md5($row['id'] . '|' . $rotationSeed), 0, 4)) % 1000) / 1000;
        $score *= 1 + 0.05 * $jitter;

        $row['score'] = round($score, 4);
        $scored[] = $row;
    }

    usort($scored, static function (array $a, array $b): int {
        return $b['score'] <=> $a['score']
            ?: (int)$b['followers_count'] <=> (int)$a['followers_count']
            ?: (int)$a['id'] <=> (int)$b['id'];
    });

    return array_slice($scored, 0, $limit);
}

/* ---------- direct messages ---------- */

/** Conversation id for a 1:1 chat between two users, or null. */
function find_direct_conversation(PDO $pdo, int $userA, int $userB): ?int {
    if ($userA <= 0 || $userB <= 0 || $userA === $userB) return null;
    $stmt = $pdo->prepare('SELECT c.id FROM conversations c
        JOIN conversation_participants a ON a.conversation_id = c.id AND a.user_id = ?
        JOIN conversation_participants b ON b.conversation_id = c.id AND b.user_id = ?
        WHERE c.project_id IS NULL AND c.title IS NULL
          AND (SELECT COUNT(*) FROM conversation_participants x WHERE x.conversation_id = c.id) = 2
        LIMIT 1');
    $stmt->execute([$userA, $userB]);
    $id = $stmt->fetchColumn();
    return $id ? (int)$id : null;
}

function get_or_create_direct_conversation(PDO $pdo, int $userA, int $userB): int {
    $existing = find_direct_conversation($pdo, $userA, $userB);
    if ($existing !== null) return $existing;
    $pdo->beginTransaction();
    try {
        $pdo->prepare('INSERT INTO conversations () VALUES ()')->execute();
        $conversationId = (int)$pdo->lastInsertId();
        $insert = $pdo->prepare('INSERT INTO conversation_participants (conversation_id, user_id, last_read_at) VALUES (?, ?, NOW())');
        $insert->execute([$conversationId, $userA]);
        $insert->execute([$conversationId, $userB]);
        $pdo->commit();
        return $conversationId;
    } catch (Throwable $e) {
        $pdo->rollBack();
        // Two visitors can start the same chat at once; reuse the winner.
        $existing = find_direct_conversation($pdo, $userA, $userB);
        if ($existing !== null) return $existing;
        throw $e;
    }
}

/* ---------- chat attachments ---------- */

/** Chat uploads live here and are served through chat_attachment.php. */
const CHAT_ATTACHMENT_FOLDER = 'uploads/chat';
const CHAT_ATTACHMENT_MAX_BYTES = 25 * 1024 * 1024;
/** Files one message may carry; the first lives in the messages row. */
const CHAT_ATTACHMENT_MAX_FILES = 6;

/** Allowed chat attachment types: detected mime => stored extension. */
const CHAT_ATTACHMENT_TYPES = [
    'image/jpeg' => 'jpg',
    'image/png' => 'png',
    'image/webp' => 'webp',
    'image/gif' => 'gif',
    'video/mp4' => 'mp4',
    'video/webm' => 'webm',
    'video/quicktime' => 'mov',
    'video/ogg' => 'ogv',
    'audio/webm' => 'webm',
    'audio/ogg' => 'ogg',
    'audio/mp4' => 'm4a',
    'audio/mpeg' => 'mp3',
    'audio/wav' => 'wav',
    'audio/x-wav' => 'wav',
    'application/pdf' => 'pdf',
    'application/zip' => 'zip',
    'application/x-zip-compressed' => 'zip',
    'text/plain' => 'txt',
    'text/csv' => 'csv',
    'text/markdown' => 'md',
    'application/json' => 'json',
    'application/msword' => 'doc',
    'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
    'application/vnd.ms-excel' => 'xls',
    'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
    'application/vnd.ms-powerpoint' => 'ppt',
    'application/vnd.openxmlformats-officedocument.presentationml.presentation' => 'pptx',
];

/** image, video or file, from a stored mime type. */
function chat_attachment_kind(?string $mime): string
{
    $mime = (string)$mime;
    if ($mime === '') return '';
    if (str_starts_with($mime, 'image/')) return 'image';
    if (str_starts_with($mime, 'video/')) return 'video';
    if (str_starts_with($mime, 'audio/')) return 'audio';
    return 'file';
}

/**
 * Validate and store one chat upload. Returns the message columns to save, or
 * null when the form carried no file.
 */
function store_chat_attachment(?array $file, ?string $kindHint = null): ?array
{
    if (!$file || (int)($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) return null;

    $error = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
        throw new InvalidArgumentException('That file is too large. Attachments are limited to 25 MB.');
    }
    if ($error !== UPLOAD_ERR_OK) {
        throw new InvalidArgumentException('The upload failed. Please try again.');
    }
    $size = (int)($file['size'] ?? 0);
    if ($size <= 0 || $size > CHAT_ATTACHMENT_MAX_BYTES) {
        throw new InvalidArgumentException('That file is too large. Attachments are limited to 25 MB.');
    }

    $tmp = (string)($file['tmp_name'] ?? '');
    if ($tmp === '' || !is_uploaded_file($tmp)) {
        throw new InvalidArgumentException('The upload failed. Please try again.');
    }

    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($tmp) ?: '';
    if (!isset(CHAT_ATTACHMENT_TYPES[$mime])) {
        throw new InvalidArgumentException('Photos, videos, voice notes, PDFs, archives, office documents and plain text files are supported.');
    }
    // A recorder can hand us a WebM/MP4 container libmagic labels as video; the
    // hidden voice hint keeps a voice note an audio attachment.
    if ($kindHint === 'voice') {
        $voiceMime = match (CHAT_ATTACHMENT_TYPES[$mime] ?? '') {
            'webm' => 'audio/webm',
            'ogg', 'ogv' => 'audio/ogg',
            'mp4', 'mov', 'm4a' => 'audio/mp4',
            default => $mime,
        };
        if (isset(CHAT_ATTACHMENT_TYPES[$voiceMime])) $mime = $voiceMime;
    }

    $name = basename(str_replace('\\', '/', (string)($file['name'] ?? '')));
    $name = trim(preg_replace('/[\x00-\x1F\x7F]+/', '', $name) ?? '');
    if ($name === '' || $name === '.' || $name === '..') $name = 'attachment';
    if (mb_strlen($name) > 120) {
        $extension = pathinfo($name, PATHINFO_EXTENSION);
        $name = mb_substr($name, 0, 110) . ($extension !== '' ? '.' . $extension : '');
    }

    $folder = CHAT_ATTACHMENT_FOLDER;
    $dir = __DIR__ . '/../' . $folder;
    if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
        throw new RuntimeException('Could not save the attachment.');
    }
    $relativePath = $folder . '/' . bin2hex(random_bytes(16)) . '.' . CHAT_ATTACHMENT_TYPES[$mime];
    $absolute = upload_absolute_path($relativePath);
    if (!move_uploaded_file($tmp, $absolute)) {
        throw new RuntimeException('Could not save the attachment.');
    }
    if (str_starts_with($mime, 'image/')) {
        normalise_image_orientation($absolute);
        limit_image_dimensions($absolute, 2000);
        // Chat photos render as small tiles; make 160/480/960/1440 WebP copies
        // so phones never download the full camera image.
        generate_image_variants($relativePath);
    }

    return [
        'path' => $relativePath,
        'name' => $name,
        'mime' => $mime,
        'size' => $size,
    ];
}

/**
 * Validate and store every file a composer staged. Accepts the multi-file
 * `attachments` field and the older single `attachment` one, so a plain form
 * post without JavaScript still works. Returns null-free attachment rows.
 */
function store_chat_attachments(?array $files, ?string $kindHint = null): array
{
    $list = chat_upload_files($files);
    if (!$list) return [];
    if (count($list) > CHAT_ATTACHMENT_MAX_FILES) {
        throw new InvalidArgumentException('You can attach up to ' . CHAT_ATTACHMENT_MAX_FILES . ' files to one message.');
    }
    // A voice note is one recording on its own, never a mixed batch.
    if ($kindHint === 'voice' && count($list) > 1) {
        throw new InvalidArgumentException('Send a voice note on its own.');
    }

    $stored = [];
    try {
        foreach ($list as $file) {
            $attachment = store_chat_attachment($file, $kindHint);
            if ($attachment !== null) $stored[] = $attachment;
        }
    } catch (Throwable $e) {
        // Do not leave half of a rejected batch on disk.
        foreach ($stored as $attachment) {
            $absolute = upload_absolute_path((string)$attachment['path']);
            if (is_file($absolute)) @unlink($absolute);
        }
        throw $e;
    }
    return $stored;
}

/** $_FILES input as a list of single-file arrays (name="attachments[]"). */
function chat_upload_files(?array $files): array
{
    if (!$files || !isset($files['name'])) return [];
    if (!is_array($files['name'])) return [$files];

    $list = [];
    foreach (array_keys($files['name']) as $index) {
        $list[] = [
            'name' => $files['name'][$index],
            'type' => $files['type'][$index] ?? '',
            'tmp_name' => $files['tmp_name'][$index] ?? '',
            'error' => $files['error'][$index] ?? UPLOAD_ERR_NO_FILE,
            'size' => $files['size'][$index] ?? 0,
        ];
    }
    return $list;
}

/** One attachment row or a list of them, always as a list. */
function normalise_chat_attachments(?array $attachments): array
{
    if (!$attachments) return [];
    if (isset($attachments['path'])) return [$attachments];
    return array_values(array_filter($attachments, 'is_array'));
}

/** Store the files after the first one; that first file stays in the message row. */
function save_message_attachments(PDO $pdo, int $messageId, array $attachments): void
{
    $extra = array_slice($attachments, 1);
    if (!$extra) return;
    $insert = $pdo->prepare('INSERT INTO message_attachments (message_id, path, name, mime, size) VALUES (?, ?, ?, ?, ?)');
    foreach ($extra as $attachment) {
        $insert->execute([
            $messageId,
            (string)($attachment['path'] ?? ''),
            (string)($attachment['name'] ?? 'attachment'),
            (string)($attachment['mime'] ?? ''),
            (int)($attachment['size'] ?? 0),
        ]);
    }
}

/** Extra files for a set of messages: [message_id => [{slot, path, name, mime, size}], ...]. */
function message_extra_attachments_for(PDO $pdo, array $messageIds): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $messageIds))));
    if (!$ids) return [];
    $in = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $pdo->prepare("SELECT a.id, a.message_id, a.path, a.name, a.mime, a.size
        FROM message_attachments a
        JOIN messages m ON m.id = a.message_id AND m.deleted_at IS NULL
        WHERE a.message_id IN ($in) ORDER BY a.id ASC");
    $stmt->execute($ids);
    $map = [];
    foreach ($stmt->fetchAll() as $row) {
        $map[(int)$row['message_id']][] = [
            'slot' => (int)$row['id'],
            'path' => (string)$row['path'],
            'name' => (string)$row['name'],
            'mime' => (string)$row['mime'],
            'size' => (int)$row['size'],
        ];
    }
    return $map;
}

/** Every attachment on a message, in order, each with its private URL. */
function message_attachment_list(array $message, array $extraAttachments = []): array
{
    // A deleted message keeps only its place in the thread.
    if (!empty($message['deleted_at']) || !empty($message['deleted'])) return [];
    $id = (int)($message['id'] ?? 0);
    if ($id <= 0) return [];

    $list = [];
    if ((string)($message['attachment_path'] ?? '') !== '') {
        $list[] = [
            'slot' => 0,
            'path' => (string)$message['attachment_path'],
            'name' => (string)($message['attachment_name'] ?? 'attachment'),
            'mime' => (string)($message['attachment_mime'] ?? ''),
            'size' => (int)($message['attachment_size'] ?? 0),
            'url' => url('chat_attachment.php?id=' . $id),
        ];
    }
    foreach ($extraAttachments as $row) {
        $slot = (int)($row['slot'] ?? 0);
        if ($slot <= 0) continue;
        $list[] = [
            'slot' => $slot,
            'path' => (string)($row['path'] ?? ''),
            'name' => (string)($row['name'] ?? 'attachment'),
            'mime' => (string)($row['mime'] ?? ''),
            'size' => (int)($row['size'] ?? 0),
            'url' => url('chat_attachment.php?id=' . $id . '&slot=' . $slot),
        ];
    }
    return $list;
}

/**
 * <img> for a private chat photo. Variant sizes go through chat_attachment.php
 * so the conversation-membership check still applies to every size.
 */
function chat_image_tag(array $attachment, string $alt, string $sizes = '(max-width: 600px) 240px, 320px'): string
{
    $url = (string)($attachment['url'] ?? '');
    $path = (string)($attachment['path'] ?? '');
    $entries = [];
    foreach (IMAGE_VARIANT_WIDTHS as $width) {
        if ($path !== '' && is_file(upload_absolute_path(image_variant_relative_path($path, $width)))) {
            $entries[] = $url . (str_contains($url, '?') ? '&' : '?') . 'size=' . $width . ' ' . $width . 'w';
        }
    }
    $src = $url;
    if ($entries) $src .= (str_contains($url, '?') ? '&' : '?') . 'size=480';

    $dimensions = '';
    $absolute = $path !== '' ? upload_absolute_path($path) : '';
    $info = $absolute !== '' && is_file($absolute) ? @getimagesize($absolute) : false;
    if ($info) $dimensions = ' width="' . (int)$info[0] . '" height="' . (int)$info[1] . '"';

    return '<img src="' . e($src) . '"'
        . ($entries ? ' srcset="' . e(implode(', ', $entries)) . '" sizes="' . e($sizes) . '"' : '')
        . $dimensions . ' alt="' . e($alt) . '" loading="lazy" decoding="async">';
}

/** Markup for a message's attachments; empty when the message has none. */
function message_attachment_html(array $message, array $extraAttachments = []): string
{
    $attachments = message_attachment_list($message, $extraAttachments);
    if (!$attachments) return '';

    // Each visual attachment keeps its kind so the pile can hide only the extra
    // photos; a video beyond the fourth tile stays visible and playable.
    $media = [];
    $rest = '';
    foreach ($attachments as $attachment) {
        $kind = chat_attachment_kind($attachment['mime']);
        $href = $attachment['url'];
        $name = $attachment['name'];

        if ($kind === 'image') {
            $media[] = ['kind' => 'image', 'html' => '<a class="message-media" href="' . e($href) . '" target="_blank" rel="noopener"'
                . ' data-gallery-item data-full="' . e($href) . '" aria-label="Open image: ' . e($name) . '">'
                . chat_image_tag($attachment, $name) . '</a>'];
            continue;
        }
        if ($kind === 'video') {
            $media[] = ['kind' => 'video', 'html' => '<video class="message-media" controls preload="metadata" src="' . e($href) . '"></video>'];
            continue;
        }
        if ($kind === 'audio') {
            $rest .= '<audio class="message-media message-audio" controls preload="metadata" src="' . e($href) . '"></audio>';
            continue;
        }

        $size = (int)$attachment['size'];
        $rest .= '<a class="message-file" href="' . e($href . '&download=1') . '">'
            . '<span class="message-file-name">' . e($name) . '</span>'
            . ($size > 0 ? '<span class="message-file-size">' . e(format_bytes($size)) . '</span>' : '')
            . '</a>';
    }

    // Several photos stack as a compact pile; a single one keeps its own size.
    // The pile shows at most four tiles so a large album cannot dominate the
    // thread, but every extra photo stays in the gallery (hidden) so the image
    // viewer can page through the whole album.
    $html = '';
    if (count($media) === 1) {
        $html = $media[0]['html'];
    } elseif ($media) {
        $visible = array_slice($media, 0, 4);
        $hiddenImages = '';
        $extraVideos = '';
        $hiddenCount = 0;
        foreach (array_slice($media, 4) as $item) {
            if ($item['kind'] === 'image') {
                $hiddenImages .= $item['html'];
                $hiddenCount++;
            } else {
                $extraVideos .= $item['html'];
            }
        }
        $html = '<div class="message-media-stack" data-gallery>' . implode('', array_column($visible, 'html'));
        if ($hiddenImages !== '') {
            $html .= '<span class="message-media-extra" hidden>' . $hiddenImages . '</span>'
                . '<span class="message-media-more" aria-hidden="true">+' . $hiddenCount . '</span>';
        }
        $html .= '</div>' . $extraVideos;
        if ($hiddenCount > 0) {
            $html .= '<span class="sr-only">' . $hiddenCount . ' more image' . ($hiddenCount === 1 ? '' : 's') . ' in this message. Open the first photo to see them all.</span>';
        }
    }
    return $html . $rest;
}

/** SELECT list for a chat row, including the message a reply quotes. */
function message_select_sql(): string
{
    return 'm.id, m.conversation_id, m.sender_id, m.body, m.attachment_path, m.attachment_name,
        m.attachment_mime, m.attachment_size, m.created_at, m.reply_to_id, m.deleted_at,
        u.name AS sender_name, u.role AS sender_role,
        rm.id AS reply_id, rm.body AS reply_body, rm.deleted_at AS reply_deleted_at,
        rm.attachment_path AS reply_attachment_path, rm.attachment_name AS reply_attachment_name,
        rm.attachment_mime AS reply_attachment_mime, ru.name AS reply_sender_name';
}

/** FROM clause matching message_select_sql(): sender plus the quoted parent. */
function message_from_sql(): string
{
    return 'FROM messages m
        JOIN users u ON u.id = m.sender_id
        LEFT JOIN messages rm ON rm.id = m.reply_to_id
        LEFT JOIN users ru ON ru.id = rm.sender_id';
}

/** Message row in API shape, with its reply preview, reactions and attachment markup. */
function message_payload(array $message, array $reactions = [], array $extraAttachments = []): array
{
    foreach (['id', 'conversation_id', 'sender_id'] as $key) {
        if (isset($message[$key])) $message[$key] = (int)$message[$key];
    }
    $replyId = (int)($message['reply_id'] ?? 0);
    $message['deleted'] = !empty($message['deleted_at']);
    $message['reply'] = null;
    if ($replyId > 0) {
        $replyDeleted = !empty($message['reply_deleted_at']);
        $replyPath = (string)($message['reply_attachment_path'] ?? '');
        $message['reply'] = [
            'id' => $replyId,
            'sender_name' => (string)($message['reply_sender_name'] ?? ''),
            'deleted' => $replyDeleted,
            'snippet' => $replyDeleted
                ? 'Deleted message'
                : message_snippet((string)($message['reply_body'] ?? ''), $replyPath, 90),
            'text' => $replyDeleted ? '' : message_snippet((string)($message['reply_body'] ?? ''), '', 90),
            'attachment_kind' => ($replyDeleted || $replyPath === '') ? '' : chat_attachment_kind((string)($message['reply_attachment_mime'] ?? '')),
            'attachment_name' => $replyDeleted ? '' : (string)($message['reply_attachment_name'] ?? ''),
            'attachment_url' => ($replyDeleted || $replyPath === '') ? '' : url('chat_attachment.php?id=' . $replyId),
        ];
    }
    $message['attachments'] = message_attachment_list($message, $extraAttachments);
    $message['attachment_kind'] = $message['attachments'] ? chat_attachment_kind($message['attachments'][0]['mime']) : '';
    $message['attachment_html'] = message_attachment_html($message, $extraAttachments);
    $message['reactions'] = $message['deleted'] ? [] : ($reactions[(int)$message['id']] ?? []);
    return $message;
}

/** A composer's client id, trimmed to the column's length; empty means none. */
function normalise_message_client_id(?string $clientId): ?string
{
    $clientId = trim((string)$clientId);
    return $clientId === '' ? null : mb_substr($clientId, 0, 64);
}

/** The message a retried send already stored under this client id, or null. */
function find_message_by_client_id(PDO $pdo, int $conversationId, int $senderId, string $clientId): ?array
{
    $stmt = $pdo->prepare('SELECT ' . message_select_sql() . ' ' . message_from_sql()
        . ' WHERE m.conversation_id = ? AND m.sender_id = ? AND m.client_id = ? LIMIT 1');
    $stmt->execute([$conversationId, $senderId, $clientId]);
    $row = $stmt->fetch();
    if (!$row) return null;
    $extra = message_extra_attachments_for($pdo, [(int)$row['id']])[(int)$row['id']] ?? [];
    return message_payload($row, [], $extra);
}

/** The message a reply points at, but only inside the same conversation. */
function reply_target_id(PDO $pdo, int $conversationId, int $replyToId): ?int
{
    if ($replyToId <= 0 || $conversationId <= 0) return null;
    $stmt = $pdo->prepare('SELECT id FROM messages WHERE id = ? AND conversation_id = ? AND deleted_at IS NULL');
    $stmt->execute([$replyToId, $conversationId]);
    return $stmt->fetchColumn() ? $replyToId : null;
}

/**
 * Store one chat message and return it in API shape. A retried send carries
 * the client id it was first sent with, so the row that attempt already stored
 * is returned instead of a second copy.
 */
function store_chat_message(PDO $pdo, int $conversationId, int $senderId, ?string $clientId, ?int $replyToId, string $body, array $attachments): array
{
    if ($clientId !== null) {
        $existing = find_message_by_client_id($pdo, $conversationId, $senderId, $clientId);
        if ($existing) return $existing;
    }
    $replyToId = reply_target_id($pdo, $conversationId, (int)$replyToId);
    $attachment = $attachments[0] ?? null;
    $insert = $pdo->prepare('INSERT INTO messages (conversation_id, sender_id, client_id, reply_to_id, body, attachment_path, attachment_name, attachment_mime, attachment_size)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
    try {
        $insert->execute([
            $conversationId,
            $senderId,
            $clientId,
            $replyToId,
            $body,
            $attachment['path'] ?? null,
            $attachment['name'] ?? null,
            $attachment['mime'] ?? null,
            isset($attachment['size']) ? (int)$attachment['size'] : null,
        ]);
    } catch (PDOException $e) {
        // Two retries raced each other; the unique key kept one row.
        $retry = $clientId === null ? null : find_message_by_client_id($pdo, $conversationId, $senderId, $clientId);
        if ($retry) return $retry;
        throw $e;
    }
    $messageId = (int)$pdo->lastInsertId();
    save_message_attachments($pdo, $messageId, $attachments);
    $pdo->prepare('UPDATE conversations SET updated_at = NOW() WHERE id = ?')->execute([$conversationId]);
    // Sending implies the sender has read the thread up to this point.
    $pdo->prepare('UPDATE conversation_participants SET last_read_at = NOW(), last_read_message_id = ? WHERE conversation_id = ? AND user_id = ?')
        ->execute([$messageId, $conversationId, $senderId]);

    $fetch = $pdo->prepare('SELECT ' . message_select_sql() . ' ' . message_from_sql() . ' WHERE m.id = ?');
    $fetch->execute([$messageId]);
    $extra = message_extra_attachments_for($pdo, [$messageId])[$messageId] ?? [];
    return message_payload($fetch->fetch(), [], $extra);
}

/** Message a signed-in user is allowed to see, with its attachment fields. */
function message_for_viewer(PDO $pdo, int $messageId, int $userId): ?array
{
    $stmt = $pdo->prepare('SELECT m.*, u.name AS sender_name
        FROM messages m
        JOIN users u ON u.id = m.sender_id
        JOIN conversation_participants p ON p.conversation_id = m.conversation_id AND p.user_id = ?
        WHERE m.id = ?');
    $stmt->execute([$userId, $messageId]);
    return $stmt->fetch() ?: null;
}

/** Delete one of your own messages, clearing its text and attachment. */
function delete_message(PDO $pdo, int $messageId, int $userId): bool
{
    $stmt = $pdo->prepare('SELECT sender_id, deleted_at FROM messages WHERE id = ?');
    $stmt->execute([$messageId]);
    $row = $stmt->fetch();
    if (!$row || (int)$row['sender_id'] !== $userId) return false;
    if ($row['deleted_at'] !== null) return true;
    $pdo->prepare("UPDATE messages SET deleted_at = NOW(), body = '', attachment_path = NULL,
            attachment_name = NULL, attachment_mime = NULL, attachment_size = NULL
        WHERE id = ? AND sender_id = ?")
        ->execute([$messageId, $userId]);
    // Extra files stop being referenced, so cleanup_uploads.php can remove them.
    $pdo->prepare('DELETE FROM message_attachments WHERE message_id = ?')->execute([$messageId]);
    return true;
}

/** One-line text for a quote or preview; an attachment stands in for an empty body. */
function message_snippet(string $body, string $attachmentPath = '', int $length = 80): string
{
    $call = call_log_data($body);
    if ($call !== null) return call_log_snippet($call);
    // A GIF is not text: previews say so instead of printing its CDN URL.
    $gif = message_gif_url($body);
    $snippet = trim($gif !== null ? comment_text_without_gif($body) : $body);
    if ($snippet === '' && $gif !== null) return 'GIF';
    if ($snippet === '' && $attachmentPath !== '') return 'Attachment';
    return mb_strimwidth($snippet, 0, $length, '…');
}

/* ---------- call entries in a chat thread ---------- */

/**
 * A finished call is stored as a message whose body is this prefix plus a
 * small JSON record. Nobody types the prefix: validate_message_body() rejects
 * it, so only record_call_log() can create one.
 */
const CALL_LOG_PREFIX = '[[koodbook-call]]';
const CALL_LOG_STATUSES = ['answered', 'declined', 'cancelled', 'missed', 'failed'];

/** Body for a call entry: media, how it ended, and how long it lasted. */
function call_log_body(array $call): string
{
    $status = (string)($call['status'] ?? 'missed');
    return CALL_LOG_PREFIX . json_encode([
        'media' => ($call['media'] ?? '') === 'audio' ? 'audio' : 'video',
        'status' => in_array($status, CALL_LOG_STATUSES, true) ? $status : 'missed',
        'seconds' => max(0, min(86400, (int)($call['seconds'] ?? 0))),
        // 0 for a call between two people; the peak head count in a group call.
        'people' => max(0, min(99, (int)($call['people'] ?? 0))),
    ], JSON_UNESCAPED_SLASHES);
}

/** The call record inside a message body, or null when it is ordinary text. */
function call_log_data(string $body): ?array
{
    $body = trim($body);
    if (!str_starts_with($body, CALL_LOG_PREFIX)) return null;
    $data = json_decode(substr($body, strlen(CALL_LOG_PREFIX)), true);
    if (!is_array($data)) return null;
    $status = (string)($data['status'] ?? '');
    if (!in_array($status, CALL_LOG_STATUSES, true)) return null;
    return [
        'media' => ($data['media'] ?? '') === 'audio' ? 'audio' : 'video',
        'status' => $status,
        'seconds' => max(0, min(86400, (int)($data['seconds'] ?? 0))),
        'people' => max(0, min(99, (int)($data['people'] ?? 0))),
    ];
}

/** 0:07, 3:12, 1:02:03 — the length of a connected call. */
function call_duration_text(int $seconds): string
{
    $seconds = max(0, $seconds);
    $hours = intdiv($seconds, 3600);
    $minutes = intdiv($seconds % 3600, 60);
    $rest = $seconds % 60;
    return $hours > 0
        ? sprintf('%d:%02d:%02d', $hours, $minutes, $rest)
        : sprintf('%d:%02d', $minutes, $rest);
}

/**
 * Heading and detail line for one call entry. The caller and the person who
 * was called read the same call differently: "No answer" for one is a missed
 * call for the other.
 */
function call_log_text(array $call, bool $mine): array
{
    // The app starts a call from the video button only, so a one-to-one call is
    // a video call even when the device had no camera to send.
    $noun = ($call['media'] ?? 'video') === 'audio' ? 'Voice call' : 'Video call';
    $lower = strtolower($noun);
    $people = (int)($call['people'] ?? 0);
    if ($people > 0) {
        // A group call reads the same for every member of the room.
        return ['Group ' . $lower, call_duration_text((int)($call['seconds'] ?? 0))
            . ' · ' . $people . ' ' . ($people === 1 ? 'person' : 'people')];
    }
    switch ((string)($call['status'] ?? 'missed')) {
        case 'answered':
            return [$noun, call_duration_text((int)($call['seconds'] ?? 0))];
        case 'declined':
            return $mine ? ['Call declined', ''] : ['Declined call', 'You declined this call'];
        case 'failed':
            return [$noun, 'Did not connect'];
        default:
            // No answer, or the caller hung up while it rang: a missed call.
            return ['Missed call', $mine ? 'No answer' : 'You did not answer'];
    }
}

/** One-line inbox preview; the viewer is unknown, so it stays neutral. */
function call_log_snippet(array $call): string
{
    $noun = ($call['media'] ?? 'video') === 'audio' ? 'Voice call' : 'Video call';
    $people = (int)($call['people'] ?? 0);
    if ($people > 0) {
        return 'Group ' . strtolower($noun) . ' · ' . call_duration_text((int)($call['seconds'] ?? 0))
            . ' · ' . $people . ' ' . ($people === 1 ? 'person' : 'people');
    }
    $status = (string)($call['status'] ?? '');
    if ($status === 'answered') return $noun . ' · ' . call_duration_text((int)($call['seconds'] ?? 0));
    if ($status === 'declined') return 'Declined call';
    return 'Missed call';
}

/** The call entry in the thread: what happened, how long, and a call-back button. */
function call_log_html(array $call, bool $mine): string
{
    [$title, $detail] = call_log_text($call, $mine);
    $icon = ($call['media'] ?? 'video') === 'audio' ? 'mic' : 'video';
    $people = (int)($call['people'] ?? 0);
    return '<span class="call-log" data-call-log="' . e((string)$call['status']) . '"'
        . ($people > 0 ? ' data-call-group="' . $people . '"' : '') . '>'
        . '<span class="call-log-icon">' . icon($icon) . '</span>'
        . '<span class="call-log-text"><strong>' . e($title) . '</strong>'
        . ($detail !== '' ? '<small>' . e($detail) . '</small>' : '')
        . '</span>'
        // A group call has no single person to call back.
        . ($people > 0 ? '' : '<button class="call-log-back" type="button" data-call-back data-call-media="' . e(($call['media'] ?? 'video') === 'audio' ? 'audio' : 'video') . '" aria-label="Call back">'
            . icon($icon) . '<span>Call back</span></button>')
        . '</span>';
}

/**
 * Store a finished call as a message in the conversation of the two people it
 * connected. Failures are swallowed: a call must never break because its chat
 * entry could not be written.
 */
function record_call_log(PDO $pdo, int $callerId, int $calleeId, array $call): ?array
{
    if ($callerId <= 0 || $calleeId <= 0 || $callerId === $calleeId) return null;
    if (find_direct_conversation($pdo, $callerId, $calleeId) === null) return null;
    try {
        $conversationId = get_or_create_direct_conversation($pdo, $callerId, $calleeId);
        if ($conversationId === null) return null;
        $message = store_chat_message($pdo, $conversationId, $callerId, null, null, call_log_body($call), []);
        $message['recipient_id'] = $calleeId;
        return $message;
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * Store a finished group call as one entry in the conversation it happened in,
 * so the rest of the room sees that a call took place. The entry is written for
 * the member who started the call. Failures are swallowed: a call must never
 * break because its chat entry could not be written.
 */
function record_group_call_log(PDO $pdo, int $conversationId, int $senderId, array $call): ?array
{
    if ($conversationId <= 0 || $senderId <= 0) return null;
    if ((int)($call['people'] ?? 0) < 1) return null;
    try {
        return store_chat_message($pdo, $conversationId, $senderId, null, null, call_log_body($call), []);
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * Preview inside a quote (or the composer's reply bar): the photo itself, a
 * voice-note or file label, then the text it carried. Shared by both so the
 * draft bar and the sent quote always read the same.
 */
function message_reply_preview_html(array $reply): string
{
    if (!empty($reply['deleted'])) {
        return '<span class="message-reply-text">Deleted message</span>';
    }
    $preview = '';
    $kind = (string)($reply['attachment_kind'] ?? '');
    $url = (string)($reply['attachment_url'] ?? '');
    if ($kind === 'image' && $url !== '') {
        $preview .= '<img class="message-reply-thumb" src="' . e($url . (str_contains($url, '?') ? '&' : '?') . 'size=160') . '" alt="'
            . e((string)($reply['attachment_name'] ?? 'Photo')) . '" loading="lazy" decoding="async">';
    } elseif ($kind === 'audio') {
        $preview .= '<span class="message-reply-kind">' . icon('mic') . 'Voice message</span>';
    } elseif ($kind === 'video') {
        $preview .= '<span class="message-reply-kind">' . icon('video') . 'Video</span>';
    } elseif ($kind === 'file') {
        $preview .= '<span class="message-reply-kind">' . icon('paperclip')
            . e((string)($reply['attachment_name'] ?? 'Attachment')) . '</span>';
    }
    $text = (string)($reply['text'] ?? '');
    if ($text !== '') {
        $preview .= '<span class="message-reply-text">' . e($text) . '</span>';
    } elseif ($preview === '') {
        $preview = '<span class="message-reply-text">' . e((string)($reply['snippet'] ?? '')) . '</span>';
    }
    return $preview;
}

/**
 * The quoted parent of a reply, as shown inside its bubble: a small label,
 * the name of the person being answered, then a muted preview of the text,
 * photo, voice note or file.
 */
function message_reply_html(array $message, bool $mine = false): string
{
    $reply = $message['reply'] ?? null;
    if (!is_array($reply)) return '';
    $senderName = trim((string)($reply['sender_name'] ?? ''));
    $senderName = $senderName !== '' ? $senderName : 'this message';
    $jumpLabel = 'Go to the original message from ' . $senderName;
    $label = ($mine ? 'You reply to ' : 'Reply to ') . $senderName;
    return '<button type="button" class="message-reply" data-reply-id="' . (int)($reply['id'] ?? 0) . '"'
        . ' title="Go to the original message" aria-label="' . e($jumpLabel) . '">'
        . '<span class="message-reply-label">' . e($label) . '</span>'
        . '<span class="message-reply-preview">' . message_reply_preview_html($reply) . '</span></button>';
}

/** Emoji offered as message reactions, in palette order. */
function message_reaction_emoji(): array
{
    return ['❤️', '👍', '😂', '😮', '😢'];
}

/** Reactions for a set of messages: [message_id => [{emoji, count, mine}], ...]. */
function message_reactions_for(PDO $pdo, array $messageIds, int $viewerId): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $messageIds))));
    if (!$ids) return [];
    $in = implode(',', array_fill(0, count($ids), '?'));

    // Deleted messages report no reactions: the rows survive a soft delete, and
    // a poll carrying them would put chips back under a blanked bubble.
    $counts = [];
    $stmt = $pdo->prepare("SELECT r.message_id, r.emoji, COUNT(*) AS total
        FROM message_reactions r
        JOIN messages m ON m.id = r.message_id AND m.deleted_at IS NULL
        WHERE r.message_id IN ($in) GROUP BY r.message_id, r.emoji");
    $stmt->execute($ids);
    foreach ($stmt->fetchAll() as $row) {
        $counts[(int)$row['message_id']][(string)$row['emoji']] = (int)$row['total'];
    }

    $mine = [];
    $own = $pdo->prepare("SELECT message_id, emoji FROM message_reactions WHERE user_id = ? AND message_id IN ($in)");
    $own->execute(array_merge([$viewerId], $ids));
    foreach ($own->fetchAll() as $row) {
        $mine[(int)$row['message_id']] = (string)$row['emoji'];
    }

    $map = [];
    foreach ($counts as $messageId => $perEmoji) {
        $list = [];
        foreach ($perEmoji as $emoji => $total) {
            $list[] = ['emoji' => $emoji, 'count' => $total, 'mine' => ($mine[$messageId] ?? '') === $emoji];
        }
        usort($list, function (array $a, array $b): int {
            return $a['count'] === $b['count'] ? strcmp($a['emoji'], $b['emoji']) : $b['count'] <=> $a['count'];
        });
        $map[$messageId] = $list;
    }
    return $map;
}

/** Add, change or remove this user's reaction; returns that message's reactions. */
function toggle_message_reaction(PDO $pdo, int $messageId, int $userId, string $emoji): array
{
    if (!in_array($emoji, message_reaction_emoji(), true)) {
        throw new InvalidArgumentException('That reaction is not available.');
    }
    $message = message_for_viewer($pdo, $messageId, $userId);
    if (!$message || $message['deleted_at'] !== null) {
        throw new InvalidArgumentException('That message is not available.');
    }

    $find = $pdo->prepare('SELECT emoji FROM message_reactions WHERE message_id = ? AND user_id = ?');
    $find->execute([$messageId, $userId]);
    $current = $find->fetchColumn();
    if ($current !== false && (string)$current === $emoji) {
        $pdo->prepare('DELETE FROM message_reactions WHERE message_id = ? AND user_id = ?')
            ->execute([$messageId, $userId]);
    } else {
        $pdo->prepare('INSERT INTO message_reactions (message_id, user_id, emoji) VALUES (?, ?, ?)
            ON DUPLICATE KEY UPDATE emoji = VALUES(emoji), created_at = NOW()')
            ->execute([$messageId, $userId, $emoji]);
    }

    return message_reactions_for($pdo, [$messageId], $userId)[$messageId] ?? [];
}

/** Reaction chips shown under a chat message. */
function message_reactions_html(array $message): string
{
    $reactions = $message['reactions'] ?? [];
    if (!is_array($reactions) || !$reactions) return '';
    $html = '<div class="message-reactions">';
    foreach ($reactions as $reaction) {
        $emoji = (string)($reaction['emoji'] ?? '');
        if ($emoji === '') continue;
        $count = (int)($reaction['count'] ?? 0);
        $mine = !empty($reaction['mine']);
        $html .= '<button type="button" class="message-reaction' . ($mine ? ' is-mine' : '') . '"'
            . ' data-reaction="' . e($emoji) . '" aria-pressed="' . ($mine ? 'true' : 'false') . '"'
            . ' aria-label="' . e($emoji . ' ' . $count . ' reaction' . ($count === 1 ? '' : 's')) . '">'
            . '<span class="message-reaction-emoji" aria-hidden="true">' . e($emoji) . '</span>'
            . '<span class="message-reaction-count">' . $count . '</span></button>';
    }
    return $html . '</div>';
}

/** Hover-only actions: a menu for reply/report/delete, plus react and forward icons. */
function message_actions_html(array $message, int $viewerId, array $context): string
{
    $id = (int)($message['id'] ?? 0);
    if ($id <= 0 || !empty($message['deleted'])) return '';
    $snippet = message_snippet((string)($message['body'] ?? ''), (string)($message['attachment_path'] ?? ''));
    $attachmentPath = (string)($message['attachment_path'] ?? '');
    $replyKind = $attachmentPath === '' ? '' : chat_attachment_kind((string)($message['attachment_mime'] ?? ''));
    $replyThumb = ($replyKind === 'image') ? url('chat_attachment.php?id=' . $id) : '';
    $html = '<span class="message-actions">'
        . '<button class="message-action-icon message-actions-toggle" type="button" data-actions-toggle'
        . ' aria-haspopup="menu" aria-expanded="false" title="Message options" aria-label="Message options">' . icon('more') . '</button>'
        . '<button class="message-action-icon" type="button" data-react="' . $id . '" aria-expanded="false"'
        . ' title="React" aria-label="React">' . icon('smile') . '</button>';
    $forwardQuery = 'forward.php?id=' . $id;
    if (isset($context['group'])) {
        $forwardQuery .= '&group=' . (int)$context['group'];
    } elseif (isset($context['project'])) {
        $forwardQuery .= '&project=' . (int)$context['project'];
    } else {
        $forwardQuery .= '&with=' . (int)($context['with'] ?? 0);
    }
    $html .= '<a class="message-action-icon" href="' . e(url($forwardQuery)) . '" title="Forward" aria-label="Forward">' . icon('share') . '</a>'
        . '<span class="message-actions-menu" role="menu" data-actions-menu hidden>'
        . '<button class="message-menu-item" type="button" role="menuitem" data-reply="' . $id . '"'
        . ' data-reply-name="' . e((string)($message['sender_name'] ?? '')) . '"'
        . ' data-reply-snippet="' . e($snippet) . '"'
        . ' data-reply-text="' . e(message_snippet((string)($message['body'] ?? ''), '', 90)) . '"'
        . ' data-reply-kind="' . e($replyKind) . '"'
        . ' data-reply-thumb="' . e($replyThumb) . '"'
        . ' data-reply-file="' . e((string)($message['attachment_name'] ?? '')) . '">Reply</button>';
    if ((int)($message['sender_id'] ?? 0) === $viewerId) {
        $html .= '<form class="message-action-form" method="post" action="' . e(url('message_action.php')) . '" data-delete-form'
            . ' data-confirm="Delete this message for everyone? It cannot be undone.">'
            . '<input type="hidden" name="csrf_token" value="' . e(csrf_token()) . '">'
            . '<input type="hidden" name="action" value="delete">'
            . '<input type="hidden" name="message_id" value="' . $id . '">';
        if (isset($context['group'])) {
            $html .= '<input type="hidden" name="group" value="' . (int)$context['group'] . '">';
        } elseif (isset($context['project'])) {
            $html .= '<input type="hidden" name="project" value="' . (int)$context['project'] . '">';
        } else {
            $html .= '<input type="hidden" name="with" value="' . (int)($context['with'] ?? 0) . '">';
        }
        $html .= '<button class="message-menu-item message-menu-danger" type="submit" role="menuitem">Delete</button></form>';
    } else {
        $returnTo = isset($context['group'])
            ? 'messages.php?group=' . (int)$context['group']
            : (isset($context['project'])
            ? 'room.php?id=' . (int)$context['project']
            : 'messages.php?with=' . (int)($context['with'] ?? 0));
        $html .= '<a class="message-menu-item" role="menuitem" href="' . e(report_url('message', $id, $returnTo)) . '">Report</a>';
    }
    $html .= '</span>';
    $html .= '<span class="message-react-picker" data-react-picker hidden>';
    foreach (message_reaction_emoji() as $emoji) {
        $html .= '<button class="message-react-choice" type="button" data-reaction="' . e($emoji) . '"'
            . ' aria-label="React with ' . e($emoji) . '">' . e($emoji) . '</button>';
    }
    $html .= '</span>';
    return $html . '</span>';
}

/** The draft reply requested through ?reply=ID, as name and snippet. */
function reply_draft_for(PDO $pdo, int $conversationId, int $replyToId): ?array
{
    $replyId = reply_target_id($pdo, $conversationId, $replyToId);
    if ($replyId === null) return null;
    $stmt = $pdo->prepare('SELECT m.body, m.attachment_path, m.attachment_name, m.attachment_mime, u.name AS sender_name
        FROM messages m JOIN users u ON u.id = m.sender_id WHERE m.id = ?');
    $stmt->execute([$replyId]);
    $row = $stmt->fetch();
    if (!$row) return null;
    $path = (string)($row['attachment_path'] ?? '');
    return [
        'id' => $replyId,
        'sender_name' => (string)$row['sender_name'],
        'snippet' => message_snippet((string)$row['body'], $path),
        'text' => message_snippet((string)$row['body'], '', 90),
        'attachment_kind' => $path === '' ? '' : chat_attachment_kind((string)($row['attachment_mime'] ?? '')),
        'attachment_name' => (string)($row['attachment_name'] ?? ''),
        'attachment_url' => $path === '' ? '' : url('chat_attachment.php?id=' . $replyId),
    ];
}

/** Copy a visible message into one of your direct conversations. */
function forward_message(PDO $pdo, int $messageId, int $viewerId, int $targetUserId): array
{
    $stmt = $pdo->prepare('SELECT id, conversation_id, sender_id, body, attachment_path, attachment_name,
            attachment_mime, attachment_size, deleted_at
        FROM messages WHERE id = ?');
    $stmt->execute([$messageId]);
    $message = $stmt->fetch();
    if (!$message || $message['deleted_at'] !== null) {
        throw new InvalidArgumentException('That message can no longer be forwarded.');
    }
    $member = $pdo->prepare('SELECT 1 FROM conversation_participants WHERE conversation_id = ? AND user_id = ?');
    $member->execute([(int)$message['conversation_id'], $viewerId]);
    if (!$member->fetchColumn()) {
        throw new InvalidArgumentException('That message is not available to you.');
    }
    if ($targetUserId <= 0 || $targetUserId === $viewerId) {
        throw new InvalidArgumentException('Choose someone else to forward this to.');
    }

    $body = trim((string)$message['body']);
    $attachments = [];
    if ((string)($message['attachment_path'] ?? '') !== '') {
        $attachments[] = [
            'path' => (string)$message['attachment_path'],
            'name' => (string)($message['attachment_name'] ?? 'attachment'),
            'mime' => (string)($message['attachment_mime'] ?? ''),
            'size' => (int)($message['attachment_size'] ?? 0),
        ];
    }
    foreach (message_extra_attachments_for($pdo, [$messageId])[$messageId] ?? [] as $row) {
        $attachments[] = $row;
    }
    $body = 'Forwarded message' . ($body !== '' ? ":\n" . mb_substr($body, 0, 1800) : '');
    return send_direct_message($pdo, $viewerId, $targetUserId, $body, $attachments);
}

/** Trim and validate a message body shared by DMs and room messages. */
function validate_message_body(string $body, bool $hasAttachment = false): string {
    $body = trim($body);
    if (mb_strlen($body) > 2000 || ($body === '' && !$hasAttachment)) {
        throw new InvalidArgumentException('Messages must be between 1 and 2000 characters.');
    }
    // Styled Unicode letters are refused here too: this one gate covers direct
    // messages, group and room chat, and the WebSocket server.
    if (has_styled_text($body)) {
        throw new InvalidArgumentException(STYLED_TEXT_MESSAGE);
    }
    // Call entries are written by record_call_log(); typing the prefix would
    // let anyone fake a call history.
    if (str_starts_with($body, CALL_LOG_PREFIX)) {
        throw new InvalidArgumentException('That message could not be sent.');
    }
    return $body;
}

/** Store a message and return it in API shape (used by the page and the socket server). */
function send_direct_message(PDO $pdo, int $senderId, int $recipientId, string $body, ?array $attachments = null, ?int $replyToId = null, ?string $clientId = null): array
{
    $attachments = normalise_chat_attachments($attachments);
    $body = validate_message_body($body, (bool)$attachments);
    if ($senderId === $recipientId) {
        throw new InvalidArgumentException('You cannot message yourself.');
    }
    $recipient = $pdo->prepare("SELECT id FROM users WHERE id = ? AND status = 'active'");
    $recipient->execute([$recipientId]);
    if (!$recipient->fetchColumn()) {
        throw new InvalidArgumentException('That account cannot receive messages.');
    }

    $conversationId = get_or_create_direct_conversation($pdo, $senderId, $recipientId);
    $message = store_chat_message($pdo, $conversationId, $senderId, normalise_message_client_id($clientId), $replyToId, $body, $attachments);
    $message['recipient_id'] = $recipientId;
    return $message;
}

/** Mark a DM or room read up to its newest message for one participant. */
function mark_conversation_read(PDO $pdo, int $conversationId, int $userId): void {
    $pdo->prepare('UPDATE conversation_participants
        SET last_read_at = NOW(),
            last_read_message_id = (SELECT COALESCE(MAX(id), 0) FROM messages WHERE conversation_id = ?)
        WHERE conversation_id = ? AND user_id = ?')
        ->execute([$conversationId, $conversationId, $userId]);
}

/** Unread messages across direct chats and project rooms. */
function unread_message_count(PDO $pdo, int $userId): int {
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM messages m
        JOIN conversation_participants p ON p.conversation_id = m.conversation_id AND p.user_id = ?
        WHERE m.sender_id <> ? AND m.id > COALESCE(p.last_read_message_id, 0)');
    $stmt->execute([$userId, $userId]);
    return (int)$stmt->fetchColumn();
}

/** Inbox: one row per 1:1 conversation with peer, last message and unread count. */
function direct_conversations(PDO $pdo, int $userId): array {
    $stmt = $pdo->prepare('SELECT c.id, c.updated_at,
            u.id AS peer_id, u.name AS peer_name, u.role AS peer_role, u.profile_picture AS peer_picture,
            lm.body AS last_body, lm.attachment_path AS last_attachment, lm.created_at AS last_at, lm.sender_id AS last_sender,
            (SELECT COUNT(*) FROM messages um WHERE um.conversation_id = c.id AND um.sender_id <> ?
                AND um.id > COALESCE(p.last_read_message_id, 0)) AS unread
        FROM conversation_participants p
        JOIN conversations c ON c.id = p.conversation_id
        JOIN conversation_participants op ON op.conversation_id = c.id AND op.user_id <> p.user_id
        JOIN users u ON u.id = op.user_id
        LEFT JOIN messages lm ON lm.id = (SELECT MAX(id) FROM messages WHERE conversation_id = c.id)
        WHERE p.user_id = ? AND c.project_id IS NULL AND c.title IS NULL
        ORDER BY COALESCE(lm.created_at, c.updated_at) DESC');
    $stmt->execute([$userId, $userId]);
    return $stmt->fetchAll();
}

/* ---------- group chats ---------- */

const GROUP_CHAT_MAX_MEMBERS = 50;

/** A general group chat the viewer belongs to, or null. */
function group_conversation(PDO $pdo, int $conversationId, int $userId): ?array {
    $stmt = $pdo->prepare('SELECT c.id, c.title, c.updated_at
        FROM conversations c
        JOIN conversation_participants p ON p.conversation_id = c.id
        WHERE c.id = ? AND p.user_id = ? AND c.project_id IS NULL AND c.title IS NOT NULL');
    $stmt->execute([$conversationId, $userId]);
    $group = $stmt->fetch();
    return $group ?: null;
}

/** Group chats for the Messages inbox, newest activity first. */
function group_conversations(PDO $pdo, int $userId): array {
    $stmt = $pdo->prepare('SELECT c.id, c.title, c.updated_at,
            (SELECT COUNT(*) FROM conversation_participants cp WHERE cp.conversation_id = c.id) AS member_count,
            lm.body AS last_body, lm.attachment_path AS last_attachment, lm.created_at AS last_at,
            lm.sender_id AS last_sender, lu.name AS last_sender_name,
            (SELECT COUNT(*) FROM messages um WHERE um.conversation_id = c.id AND um.sender_id <> ?
                AND um.id > COALESCE(p.last_read_message_id, 0)) AS unread
        FROM conversation_participants p
        JOIN conversations c ON c.id = p.conversation_id
        LEFT JOIN messages lm ON lm.id = (SELECT MAX(id) FROM messages WHERE conversation_id = c.id)
        LEFT JOIN users lu ON lu.id = lm.sender_id
        WHERE p.user_id = ? AND c.project_id IS NULL AND c.title IS NOT NULL
        ORDER BY COALESCE(lm.created_at, c.updated_at) DESC');
    $stmt->execute([$userId, $userId]);
    return $stmt->fetchAll();
}

/** Create a named chat with the creator and selected active developers. */
function create_group_conversation(PDO $pdo, int $creatorId, string $title, array $memberIds): int {
    $title = trim($title);
    if ($title === '' || mb_strlen($title) > 120) {
        throw new InvalidArgumentException('Give the group a name of up to 120 characters.');
    }

    $memberIds = array_values(array_unique(array_filter(array_map('intval', $memberIds), static function (int $id) use ($creatorId): bool {
        return $id > 0 && $id !== $creatorId;
    })));
    if (!$memberIds) {
        throw new InvalidArgumentException('Choose at least one other developer for the group.');
    }
    if (count($memberIds) + 1 > GROUP_CHAT_MAX_MEMBERS) {
        throw new InvalidArgumentException('Groups can have up to ' . GROUP_CHAT_MAX_MEMBERS . ' members.');
    }

    $placeholders = implode(',', array_fill(0, count($memberIds), '?'));
    $check = $pdo->prepare("SELECT COUNT(*) FROM users WHERE status = 'active' AND id IN ($placeholders)");
    $check->execute($memberIds);
    if ((int)$check->fetchColumn() !== count($memberIds)) {
        throw new InvalidArgumentException('Some of those developers could not be found.');
    }

    $pdo->beginTransaction();
    try {
        $pdo->prepare('INSERT INTO conversations (title) VALUES (?)')->execute([$title]);
        $conversationId = (int)$pdo->lastInsertId();
        $insert = $pdo->prepare('INSERT INTO conversation_participants (conversation_id, user_id, role, last_read_at) VALUES (?, ?, ?, NOW())');
        // The person who created the group is its first chat admin.
        $insert->execute([$conversationId, $creatorId, 'admin']);
        foreach ($memberIds as $memberId) {
            $insert->execute([$conversationId, $memberId, 'member']);
        }
        $pdo->commit();
        return $conversationId;
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

/** Store a group message; caller must have checked membership. */
function send_group_message(PDO $pdo, int $conversationId, int $senderId, string $body, ?array $attachments = null, ?int $replyToId = null, ?string $clientId = null): array {
    return send_room_message($pdo, $conversationId, $senderId, $body, $attachments, $replyToId, $clientId);
}

/** Chat role of a group participant: admin, member, or null when not in it. */
function group_chat_role(PDO $pdo, int $conversationId, int $userId): ?string
{
    $stmt = $pdo->prepare('SELECT role FROM conversation_participants WHERE conversation_id = ? AND user_id = ?');
    $stmt->execute([$conversationId, $userId]);
    $role = $stmt->fetchColumn();
    return $role === false ? null : (string)$role;
}

/** True when the viewer is a chat admin of this group. */
function group_chat_is_admin(PDO $pdo, int $conversationId, int $userId): bool
{
    return group_chat_role($pdo, $conversationId, $userId) === 'admin';
}

/** Promote a group member to chat admin. Only an existing chat admin may. */
function promote_group_admin(PDO $pdo, int $conversationId, int $actorId, int $memberId): bool
{
    if ($memberId <= 0 || $actorId === $memberId) return false;
    if (!group_chat_is_admin($pdo, $conversationId, $actorId)) return false;
    if (group_chat_role($pdo, $conversationId, $memberId) === null) return false;
    $stmt = $pdo->prepare("UPDATE conversation_participants SET role = 'admin' WHERE conversation_id = ? AND user_id = ? AND role <> 'admin'");
    $stmt->execute([$conversationId, $memberId]);
    return $stmt->rowCount() > 0;
}

/**
 * Remove a member from a group. Only a chat admin may, they cannot remove
 * themselves (leaving is a separate action), and the group always keeps at
 * least one chat admin.
 */
function remove_group_member(PDO $pdo, int $conversationId, int $actorId, int $memberId): bool
{
    if ($memberId <= 0 || $memberId === $actorId) return false;
    if (!group_chat_is_admin($pdo, $conversationId, $actorId)) return false;
    $targetRole = group_chat_role($pdo, $conversationId, $memberId);
    if ($targetRole === null) return false;
    if ($targetRole === 'admin') {
        $admins = $pdo->prepare("SELECT COUNT(*) FROM conversation_participants WHERE conversation_id = ? AND role = 'admin'");
        $admins->execute([$conversationId]);
        if ((int)$admins->fetchColumn() <= 1) return false;
    }
    $delete = $pdo->prepare('DELETE FROM conversation_participants WHERE conversation_id = ? AND user_id = ?');
    $delete->execute([$conversationId, $memberId]);
    return $delete->rowCount() > 0;
}

/** A group always keeps a chat admin, even after its last one leaves. */
function ensure_group_admin(PDO $pdo, int $conversationId): void
{
    $has = $pdo->prepare("SELECT COUNT(*) FROM conversation_participants WHERE conversation_id = ? AND role = 'admin'");
    $has->execute([$conversationId]);
    if ((int)$has->fetchColumn() > 0) return;
    $pdo->prepare("UPDATE conversation_participants SET role = 'admin' WHERE conversation_id = ? ORDER BY joined_at ASC, user_id ASC LIMIT 1")
        ->execute([$conversationId]);
}

/** Active developers who are not already in this group. */
function group_member_candidates(PDO $pdo, int $conversationId, string $query = ''): array {
    $sql = "SELECT u.id, u.name, u.role, u.profile_picture, u.headline
        FROM users u
        WHERE u.status = 'active'
          AND u.id NOT IN (SELECT cp.user_id FROM conversation_participants cp WHERE cp.conversation_id = ?)";
    $params = [$conversationId];
    $query = trim($query);
    if ($query !== '') {
        $like = '%' . $query . '%';
        $sql .= ' AND (u.name LIKE ? OR u.headline LIKE ?)';
        $params[] = $like;
        $params[] = $like;
    }
    $sql .= ' ORDER BY u.name ASC LIMIT 50';
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll();
}

/** Up to two random members per group, for the stacked group avatar. */
function group_avatar_members(PDO $pdo, array $conversationIds, int $limit = 2): array {
    $ids = array_values(array_unique(array_filter(array_map('intval', $conversationIds), static fn(int $id): bool => $id > 0)));
    if (!$ids) return [];
    $limit = max(1, min(4, $limit));
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $pdo->prepare("SELECT cp.conversation_id, u.id, u.name, u.profile_picture
        FROM conversation_participants cp
        JOIN users u ON u.id = cp.user_id
        WHERE cp.conversation_id IN ($placeholders)
        ORDER BY cp.conversation_id ASC, cp.joined_at ASC, u.name ASC");
    $stmt->execute($ids);
    $members = [];
    foreach ($stmt->fetchAll() as $row) {
        $members[(int)$row['conversation_id']][] = [
            'id' => (int)$row['id'],
            'name' => (string)$row['name'],
            'profile_picture' => $row['profile_picture'] ?? null,
        ];
    }
    foreach ($members as &$groupMembers) {
        shuffle($groupMembers);
        $groupMembers = array_slice($groupMembers, 0, $limit);
    }
    unset($groupMembers);
    return $members;
}

/** Stacked member photos for a group avatar; falls back to the people icon. */
function group_avatar_stack_html(array $members, string $containerClass = 'group-chat-avatar'): string {
    $members = array_slice(array_values($members), 0, 2);
    if (!$members) {
        return '<span class="' . e($containerClass) . '" aria-hidden="true">' . icon('users') . '</span>';
    }
    $html = '<span class="' . e($containerClass) . ' group-avatar-stack" data-count="' . count($members) . '" aria-hidden="true">';
    foreach ($members as $member) {
        $html .= avatar_html($member['profile_picture'] ?? null, (string)($member['name'] ?? ''), 'avatar group-avatar-member');
    }
    return $html . '</span>';
}

/** Add active developers to a group; returns how many were added. */
function add_group_members(PDO $pdo, int $conversationId, array $memberIds): int {
    $group = $pdo->prepare('SELECT id FROM conversations WHERE id = ? AND project_id IS NULL AND title IS NOT NULL');
    $group->execute([$conversationId]);
    if (!$group->fetchColumn()) return 0;

    $memberIds = array_values(array_unique(array_filter(array_map('intval', $memberIds), static fn(int $id): bool => $id > 0)));
    if (!$memberIds) return 0;

    $current = $pdo->prepare('SELECT COUNT(*) FROM conversation_participants WHERE conversation_id = ?');
    $current->execute([$conversationId]);
    $roomLeft = GROUP_CHAT_MAX_MEMBERS - (int)$current->fetchColumn();
    if ($roomLeft <= 0) {
        throw new InvalidArgumentException('This group is full.');
    }
    $memberIds = array_slice($memberIds, 0, $roomLeft);

    $placeholders = implode(',', array_fill(0, count($memberIds), '?'));
    $valid = $pdo->prepare("SELECT id FROM users WHERE status = 'active' AND id IN ($placeholders)");
    $valid->execute($memberIds);
    $validIds = array_map('intval', $valid->fetchAll(PDO::FETCH_COLUMN));
    if (count($validIds) !== count($memberIds)) {
        throw new InvalidArgumentException('Some of those developers could not be found.');
    }

    $existing = $pdo->prepare('SELECT user_id FROM conversation_participants WHERE conversation_id = ?');
    $existing->execute([$conversationId]);
    $memberIds = array_values(array_diff($validIds, array_map('intval', $existing->fetchAll(PDO::FETCH_COLUMN))));
    if (!$memberIds) return 0;

    $latest = $pdo->prepare('SELECT COALESCE(MAX(id), 0) FROM messages WHERE conversation_id = ?');
    $latest->execute([$conversationId]);
    $latestId = (int)$latest->fetchColumn();
    $insert = $pdo->prepare('INSERT IGNORE INTO conversation_participants
        (conversation_id, user_id, last_read_at, last_read_message_id) VALUES (?, ?, NOW(), ?)');
    $pdo->beginTransaction();
    try {
        foreach ($memberIds as $memberId) {
            $insert->execute([$conversationId, $memberId, $latestId]);
        }
        $pdo->prepare('UPDATE conversations SET updated_at = NOW() WHERE id = ?')->execute([$conversationId]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    return count($memberIds);
}

/**
 * Remove the viewer from a conversation. Direct chats are deleted for both
 * participants; a group is left intact for everyone else.
 */
function delete_conversation_for_user(PDO $pdo, int $conversationId, int $userId): bool {
    $stmt = $pdo->prepare('SELECT c.id, c.project_id, c.title
        FROM conversations c
        JOIN conversation_participants p ON p.conversation_id = c.id AND p.user_id = ?
        WHERE c.id = ?');
    $stmt->execute([$userId, $conversationId]);
    $conversation = $stmt->fetch();
    if (!$conversation || $conversation['project_id'] !== null) return false;

    if ($conversation['title'] !== null) {
        $pdo->prepare('DELETE FROM conversation_participants WHERE conversation_id = ? AND user_id = ?')
            ->execute([$conversationId, $userId]);
        $count = $pdo->prepare('SELECT COUNT(*) FROM conversation_participants WHERE conversation_id = ?');
        $count->execute([$conversationId]);
        if ((int)$count->fetchColumn() === 0) {
            $pdo->prepare('DELETE FROM conversations WHERE id = ?')->execute([$conversationId]);
        }
        return true;
    }

    $pdo->prepare('DELETE FROM conversations WHERE id = ?')->execute([$conversationId]);
    return true;
}

/** Photos and files shared in a conversation, newest first. */
function conversation_attachment_items(PDO $pdo, int $conversationId): array {
    if ($conversationId <= 0) return [];
    $stmt = $pdo->prepare("SELECT m.id AS message_id, m.sender_id, u.name AS sender_name, m.created_at,
            m.attachment_path AS path, m.attachment_name AS name, m.attachment_mime AS mime, m.attachment_size AS size
        FROM messages m
        JOIN users u ON u.id = m.sender_id
        WHERE m.conversation_id = ? AND m.deleted_at IS NULL
          AND ((m.attachment_path IS NOT NULL AND m.attachment_path <> '')
            OR EXISTS (SELECT 1 FROM message_attachments a WHERE a.message_id = m.id))
        ORDER BY m.id DESC LIMIT 2000");
    $stmt->execute([$conversationId]);
    $rows = $stmt->fetchAll();
    if (!$rows) return [];

    $ids = array_map('intval', array_column($rows, 'message_id'));
    $extras = message_extra_attachments_for($pdo, $ids);
    $items = [];
    foreach ($rows as $row) {
        $messageId = (int)$row['message_id'];
        $base = [
            'message_id' => $messageId,
            'sender_id' => (int)$row['sender_id'],
            'sender_name' => (string)$row['sender_name'],
            'created_at' => (string)$row['created_at'],
        ];
        if ((string)($row['path'] ?? '') !== '') {
            $items[] = $base + [
                'slot' => 0,
                'path' => (string)$row['path'],
                'name' => (string)($row['name'] ?? 'attachment'),
                'mime' => (string)($row['mime'] ?? ''),
                'size' => (int)($row['size'] ?? 0),
                'url' => url('chat_attachment.php?id=' . $messageId),
            ];
        }
        foreach ($extras[$messageId] ?? [] as $extra) {
            $items[] = $base + [
                'slot' => (int)$extra['slot'],
                'path' => (string)$extra['path'],
                'name' => (string)$extra['name'],
                'mime' => (string)$extra['mime'],
                'size' => (int)$extra['size'],
                'url' => url('chat_attachment.php?id=' . $messageId . '&slot=' . (int)$extra['slot']),
            ];
        }
    }
    foreach ($items as &$item) {
        $item['kind'] = chat_attachment_kind((string)$item['mime']);
    }
    unset($item);
    usort($items, static function (array $a, array $b): int {
        if ((int)$a['message_id'] !== (int)$b['message_id']) return (int)$b['message_id'] <=> (int)$a['message_id'];
        return (int)$a['slot'] <=> (int)$b['slot'];
    });
    return $items;
}

/** Links shared in message text, newest first, de-duplicated by URL. */
function conversation_link_items(PDO $pdo, int $conversationId): array {
    if ($conversationId <= 0) return [];
    $stmt = $pdo->prepare("SELECT m.id AS message_id, m.sender_id, u.name AS sender_name, m.body, m.created_at
        FROM messages m JOIN users u ON u.id = m.sender_id
        WHERE m.conversation_id = ? AND m.deleted_at IS NULL AND m.body LIKE '%http%'
        ORDER BY m.id DESC LIMIT 2000");
    $stmt->execute([$conversationId]);
    $items = [];
    $seen = [];
    foreach ($stmt->fetchAll() as $row) {
        if (!preg_match_all('~https?://[^\s<>\"\']+~iu', (string)$row['body'], $matches)) continue;
        foreach ($matches[0] as $url) {
            $url = rtrim($url, '.,;:!?)]}\"\'');
            if ($url === '' || mb_strlen($url) > 2000) continue;
            $key = strtolower($url);
            if (isset($seen[$key])) continue;
            $seen[$key] = true;
            $host = (string)(parse_url($url, PHP_URL_HOST) ?: '');
            $items[] = [
                'url' => $url,
                'host' => $host,
                'message_id' => (int)$row['message_id'],
                'sender_id' => (int)$row['sender_id'],
                'sender_name' => (string)$row['sender_name'],
                'created_at' => (string)$row['created_at'],
            ];
            if (count($items) >= 200) return $items;
        }
    }
    return $items;
}

/* ---------- project rooms ---------- */

/** The single team room for a project showcase, or null if none exists yet. */
function project_room(PDO $pdo, int $projectId): ?array {
    $stmt = $pdo->prepare('SELECT c.id,
            (SELECT COUNT(*) FROM conversation_participants cp WHERE cp.conversation_id = c.id) AS member_count
        FROM conversations c WHERE c.project_id = ? LIMIT 1');
    $stmt->execute([$projectId]);
    $room = $stmt->fetch();
    return $room ?: null;
}

function get_or_create_project_room(PDO $pdo, int $projectId, int $ownerId): int {
    $existing = project_room($pdo, $projectId);
    if ($existing !== null) return (int)$existing['id'];
    $pdo->beginTransaction();
    try {
        $pdo->prepare('INSERT INTO conversations (project_id) VALUES (?)')->execute([$projectId]);
        $conversationId = (int)$pdo->lastInsertId();
        $pdo->prepare('INSERT INTO conversation_participants (conversation_id, user_id, last_read_at) VALUES (?, ?, NOW())')
            ->execute([$conversationId, $ownerId]);
        $pdo->commit();
        return $conversationId;
    } catch (Throwable $e) {
        $pdo->rollBack();
        // Two visitors opening the room at once: reuse the winner's room.
        $existing = project_room($pdo, $projectId);
        if ($existing !== null) return (int)$existing['id'];
        throw $e;
    }
}

function is_project_room_member(PDO $pdo, int $conversationId, int $userId): bool {
    return is_conversation_member($pdo, $conversationId, $userId);
}

/** Every conversation type shares the same participant table. */
function is_conversation_member(PDO $pdo, int $conversationId, int $userId): bool {
    $stmt = $pdo->prepare('SELECT 1 FROM conversation_participants WHERE conversation_id = ? AND user_id = ?');
    $stmt->execute([$conversationId, $userId]);
    return (bool)$stmt->fetchColumn();
}

function join_project_room(PDO $pdo, int $conversationId, int $userId): void {
    // Joining treats the existing history as read; new messages still count.
    $pdo->prepare('INSERT IGNORE INTO conversation_participants (conversation_id, user_id, last_read_at, last_read_message_id)
        VALUES (?, ?, NOW(), (SELECT COALESCE(MAX(id), 0) FROM messages WHERE conversation_id = ?))')
        ->execute([$conversationId, $userId, $conversationId]);
}

function leave_project_room(PDO $pdo, int $conversationId, int $userId): bool {
    // The project owner always stays in the team room.
    $owner = $pdo->prepare('SELECT p.user_id FROM conversations c JOIN posts p ON p.id = c.project_id WHERE c.id = ?');
    $owner->execute([$conversationId]);
    if ((int)$owner->fetchColumn() === $userId) return false;
    $delete = $pdo->prepare('DELETE FROM conversation_participants WHERE conversation_id = ? AND user_id = ?');
    $delete->execute([$conversationId, $userId]);
    return $delete->rowCount() > 0;
}

/** Pending invite for a user in a room, with who sent it. */
function room_invite_for(PDO $pdo, int $conversationId, int $userId): ?array {
    $stmt = $pdo->prepare('SELECT ri.invited_by, ri.created_at, u.name AS inviter_name
        FROM room_invites ri JOIN users u ON u.id = ri.invited_by
        WHERE ri.conversation_id = ? AND ri.user_id = ?');
    $stmt->execute([$conversationId, $userId]);
    $invite = $stmt->fetch();
    return $invite ?: null;
}

/** Invite someone to a room; existing members and duplicate invites are ignored. */
function invite_to_project_room(PDO $pdo, int $conversationId, int $userId, int $invitedBy): bool {
    if ($userId === $invitedBy || is_project_room_member($pdo, $conversationId, $userId)) return false;
    $stmt = $pdo->prepare('INSERT IGNORE INTO room_invites (conversation_id, user_id, invited_by) VALUES (?, ?, ?)');
    $stmt->execute([$conversationId, $userId, $invitedBy]);
    return $stmt->rowCount() > 0;
}

function revoke_project_room_invite(PDO $pdo, int $conversationId, int $userId): bool {
    $stmt = $pdo->prepare('DELETE FROM room_invites WHERE conversation_id = ? AND user_id = ?');
    $stmt->execute([$conversationId, $userId]);
    return $stmt->rowCount() > 0;
}

/** Pending invites in a room, for the owner's list. */
function room_invites(PDO $pdo, int $conversationId): array {
    $stmt = $pdo->prepare('SELECT ri.user_id, ri.created_at, u.name, u.role, u.profile_picture
        FROM room_invites ri JOIN users u ON u.id = ri.user_id
        WHERE ri.conversation_id = ? ORDER BY ri.created_at ASC');
    $stmt->execute([$conversationId]);
    return $stmt->fetchAll();
}

/** People the owner can still invite, by name match or exact email. */
function room_invite_candidates(PDO $pdo, int $conversationId, string $q, int $limit = 8, int $excludeUserId = 0): array {
    $q = trim($q);
    if ($q === '') return [];
    $excludeSql = $excludeUserId > 0 ? ' AND u.id <> ?' : '';
    $stmt = $pdo->prepare('SELECT u.id, u.name, u.role, u.headline, u.profile_picture
        FROM users u
        WHERE u.status = "active" AND (u.name LIKE ? OR u.email = ?)' . $excludeSql . '
          AND NOT EXISTS (SELECT 1 FROM conversation_participants cp WHERE cp.conversation_id = ? AND cp.user_id = u.id)
          AND NOT EXISTS (SELECT 1 FROM room_invites ri WHERE ri.conversation_id = ? AND ri.user_id = u.id)
        ORDER BY u.name ASC LIMIT ' . max(1, $limit));
    $params = ['%' . $q . '%', $q];
    if ($excludeUserId > 0) $params[] = $excludeUserId;
    $params[] = $conversationId;
    $params[] = $conversationId;
    $stmt->execute($params);
    return $stmt->fetchAll();
}

/** Accept a pending invite: membership starts with the existing history read. */
function accept_room_invite(PDO $pdo, int $conversationId, int $userId): bool {
    $pdo->beginTransaction();
    try {
        $delete = $pdo->prepare('DELETE FROM room_invites WHERE conversation_id = ? AND user_id = ?');
        $delete->execute([$conversationId, $userId]);
        if ($delete->rowCount() === 0) {
            $pdo->rollBack();
            return false;
        }
        join_project_room($pdo, $conversationId, $userId);
        $pdo->commit();
        return true;
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

function room_members(PDO $pdo, int $conversationId): array {
    $stmt = $pdo->prepare('SELECT u.id, u.name, u.role, u.profile_picture, cp.role AS chat_role
        FROM conversation_participants cp JOIN users u ON u.id = cp.user_id
        WHERE cp.conversation_id = ? ORDER BY cp.joined_at ASC, u.name ASC');
    $stmt->execute([$conversationId]);
    return $stmt->fetchAll();
}

/** Store a room message; caller must have checked membership. */
function send_room_message(PDO $pdo, int $conversationId, int $senderId, string $body, ?array $attachments = null, ?int $replyToId = null, ?string $clientId = null): array {
    $attachments = normalise_chat_attachments($attachments);
    $body = validate_message_body($body, (bool)$attachments);
    return store_chat_message($pdo, $conversationId, $senderId, normalise_message_client_id($clientId), $replyToId, $body, $attachments);
}

/** WebSocket URL for this host (the socket server listens on WS_PORT).
 *
 * Honours a full override (KOODBOOK_WS_URL) and the pieces needed for a proxied
 * / TLS deployment: KOODBOOK_WS_HOST, KOODBOOK_WS_PATH, KOODBOOK_WS_ALLOWED_ORIGINS.
 * Upgrades to wss:// automatically when the page itself is served over HTTPS.
 */
function ws_url(): string {
    $override = trim((string)(getenv('KOODBOOK_WS_URL') ?: ($_SERVER['KOODBOOK_WS_URL'] ?? '')));
    if ($override !== '') return $override;

    $scheme = request_is_https() ? 'wss' : 'ws';
    $host = trim((string)(getenv('KOODBOOK_WS_HOST') ?: ''));
    if ($host === '') {
        $host = (string)($_SERVER['HTTP_HOST'] ?? 'localhost');
        $host = preg_replace('/:\d+$/', '', $host) ?: 'localhost';
    }
    $port = (int)(getenv('WS_PORT') ?: WS_PORT);
    $path = trim((string)(getenv('KOODBOOK_WS_PATH') ?: ''));

    $url = $scheme . '://' . $host;
    $defaultPort = $scheme === 'wss' ? 443 : 80;
    if ($port > 0 && $port !== $defaultPort) $url .= ':' . $port;
    if ($path !== '') $url .= '/' . ltrim($path, '/');
    return $url;
}

/** ICE servers for browser WebRTC calls: a public STUN server plus an
 *  optional TURN relay from KOODBOOK_TURN_URL/TURN_USERNAME/TURN_CREDENTIAL. */
function call_ice_servers(): array {
    $servers = [['urls' => ['stun:stun.l.google.com:19302']]];
    $urls = array_values(array_filter(array_map('trim', explode(',', (string)(getenv('KOODBOOK_TURN_URL') ?: '')))));
    if ($urls) {
        $turn = ['urls' => $urls];
        $username = (string)(getenv('KOODBOOK_TURN_USERNAME') ?: '');
        $credential = (string)(getenv('KOODBOOK_TURN_CREDENTIAL') ?: '');
        if ($username !== '' && $credential !== '') {
            $turn['username'] = $username;
            $turn['credential'] = $credential;
        }
        $servers[] = $turn;
    }
    return $servers;
}

/** Short-lived token the browser presents to the WebSocket server. */
function ws_token_for_user(PDO $pdo, int $userId): string {
    $pdo->prepare('DELETE FROM ws_tokens WHERE expires_at < NOW()')->execute();
    $find = $pdo->prepare('SELECT token FROM ws_tokens WHERE user_id = ? AND expires_at > DATE_ADD(NOW(), INTERVAL 2 MINUTE) ORDER BY expires_at DESC LIMIT 1');
    $find->execute([$userId]);
    $token = $find->fetchColumn();
    if ($token) return (string)$token;
    $token = bin2hex(random_bytes(32));
    $pdo->prepare('INSERT INTO ws_tokens (token, user_id, expires_at) VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 10 MINUTE))')
        ->execute([$token, $userId]);
    return $token;
}

/* ---------- admin moderation helpers ---------- */

/** Fetch all rows for a snapshot query. */
function admin_snapshot_rows(PDO $pdo, string $sql, array $params = []): array {
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll();
}

/** Insert a snapshot row back with its original primary key. */
function admin_restore_row(PDO $pdo, string $table, array $row): void {
    if (!$row) return;
    $columns = array_keys($row);
    foreach ($columns as $column) {
        if (!preg_match('/^[a-z0-9_]+$/i', (string)$column)) {
            throw new RuntimeException('Invalid snapshot column.');
        }
    }
    $columnSql = '`' . implode('`,`', $columns) . '`';
    $marks = implode(',', array_fill(0, count($columns), '?'));
    $pdo->prepare('INSERT INTO `' . $table . '` (' . $columnSql . ') VALUES (' . $marks . ')')
        ->execute(array_values($row));
}

/** Capture everything needed to restore a moderated item before deleting it. */
function admin_archive_removal(PDO $pdo, string $targetType, int $targetId, ?int $moderatorId, string $reason, ?int $caseId): void {
    $snapshot = ['type' => $targetType, 'target_id' => $targetId, 'data' => [], 'meta' => []];

    if ($targetType === 'post') {
        $post = admin_snapshot_rows($pdo, 'SELECT * FROM posts WHERE id = ?', [$targetId]);
        if (!$post) return;
        $snapshot['data']['post'] = $post[0];
        $snapshot['data']['comments'] = admin_snapshot_rows($pdo,
            'SELECT * FROM comments WHERE post_id = ? ORDER BY (parent_comment_id IS NULL) DESC, id ASC', [$targetId]);
        $snapshot['data']['answers'] = admin_snapshot_rows($pdo,
            'SELECT * FROM answers WHERE question_post_id = ? ORDER BY id ASC', [$targetId]);
        $snapshot['data']['answer_votes'] = admin_snapshot_rows($pdo,
            'SELECT av.* FROM answer_votes av JOIN answers a ON a.id = av.answer_id WHERE a.question_post_id = ? ORDER BY av.id ASC', [$targetId]);
        $snapshot['data']['post_images'] = admin_snapshot_rows($pdo, 'SELECT * FROM post_images WHERE post_id = ? ORDER BY id ASC', [$targetId]);
        $snapshot['data']['post_tags'] = admin_snapshot_rows($pdo, 'SELECT * FROM post_tags WHERE post_id = ?', [$targetId]);
        $snapshot['data']['likes'] = admin_snapshot_rows($pdo, 'SELECT * FROM likes WHERE post_id = ? ORDER BY id ASC', [$targetId]);
        $snapshot['data']['post_bookmarks'] = admin_snapshot_rows($pdo, 'SELECT * FROM post_bookmarks WHERE post_id = ? ORDER BY id ASC', [$targetId]);
        $snapshot['meta']['accepted_answer_id'] = (int)($post[0]['accepted_answer_id'] ?? 0);
    } elseif ($targetType === 'comment') {
        $comments = admin_snapshot_rows($pdo,
            'SELECT * FROM comments WHERE id = ? OR parent_comment_id = ? ORDER BY (parent_comment_id IS NULL) DESC, id ASC',
            [$targetId, $targetId]);
        if (!$comments) return;
        $snapshot['data']['comments'] = $comments;
    } elseif ($targetType === 'answer') {
        $answers = admin_snapshot_rows($pdo, 'SELECT * FROM answers WHERE id = ?', [$targetId]);
        if (!$answers) return;
        $snapshot['data']['answers'] = $answers;
        $snapshot['data']['answer_votes'] = admin_snapshot_rows($pdo,
            'SELECT * FROM answer_votes WHERE answer_id = ? ORDER BY id ASC', [$targetId]);
        $accepted = $pdo->prepare('SELECT id FROM posts WHERE accepted_answer_id = ?');
        $accepted->execute([$targetId]);
        $snapshot['meta']['accepted_post_id'] = (int)($accepted->fetchColumn() ?: 0);
    } elseif ($targetType === 'message') {
        $messages = admin_snapshot_rows($pdo, 'SELECT * FROM messages WHERE id = ?', [$targetId]);
        if (!$messages) return;
        $snapshot['data']['messages'] = $messages;
    } else {
        return;
    }

    $payload = json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $pdo->prepare('INSERT INTO moderation_removals (target_type, target_id, moderator_id, reason, snapshot, case_id)
        VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([$targetType, $targetId, $moderatorId ?: null, $reason !== '' ? mb_substr($reason, 0, 500) : null, $payload, $caseId ?: null]);
}

/** Restore an archived removal, preserving ids and dependent content. */
function admin_restore_removal(PDO $pdo, int $removalId, int $actorId): bool {
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('SELECT * FROM moderation_removals WHERE id = ? AND restored_at IS NULL FOR UPDATE');
        $stmt->execute([$removalId]);
        $removal = $stmt->fetch();
        if (!$removal) {
            $pdo->rollBack();
            return false;
        }
        $snapshot = json_decode((string)$removal['snapshot'], true);
        if (!is_array($snapshot) || !isset($snapshot['data'])) {
            $pdo->rollBack();
            return false;
        }
        $type = (string)$removal['target_type'];
        $data = $snapshot['data'];

        $tables = ['post' => 'posts', 'comment' => 'comments', 'answer' => 'answers', 'message' => 'messages'];
        if (!isset($tables[$type])) {
            $pdo->rollBack();
            return false;
        }
        $exists = $pdo->prepare('SELECT 1 FROM ' . $tables[$type] . ' WHERE id = ?');
        $exists->execute([(int)$removal['target_id']]);
        if ($exists->fetchColumn()) {
            $pdo->rollBack();
            return false;
        }

        if ($type === 'post') {
            $post = $data['post'] ?? null;
            if (!$post) {
                $pdo->rollBack();
                return false;
            }
            $acceptedAnswerId = (int)($post['accepted_answer_id'] ?? 0);
            $post['accepted_answer_id'] = null;
            admin_restore_row($pdo, 'posts', $post);
            foreach (($data['comments'] ?? []) as $comment) admin_restore_row($pdo, 'comments', $comment);
            foreach (($data['answers'] ?? []) as $answer) admin_restore_row($pdo, 'answers', $answer);
            if ($acceptedAnswerId > 0) {
                $pdo->prepare('UPDATE posts SET accepted_answer_id = ? WHERE id = ?')
                    ->execute([$acceptedAnswerId, (int)$removal['target_id']]);
            }
            foreach (($data['answer_votes'] ?? []) as $vote) admin_restore_row($pdo, 'answer_votes', $vote);
            foreach (($data['post_images'] ?? []) as $image) admin_restore_row($pdo, 'post_images', $image);
            foreach (($data['post_tags'] ?? []) as $tag) admin_restore_row($pdo, 'post_tags', $tag);
            foreach (($data['likes'] ?? []) as $like) admin_restore_row($pdo, 'likes', $like);
            foreach (($data['post_bookmarks'] ?? []) as $bookmark) admin_restore_row($pdo, 'post_bookmarks', $bookmark);
        } elseif ($type === 'comment') {
            foreach (($data['comments'] ?? []) as $comment) admin_restore_row($pdo, 'comments', $comment);
        } elseif ($type === 'answer') {
            foreach (($data['answers'] ?? []) as $answer) admin_restore_row($pdo, 'answers', $answer);
            foreach (($data['answer_votes'] ?? []) as $vote) admin_restore_row($pdo, 'answer_votes', $vote);
            $acceptedPostId = (int)($snapshot['meta']['accepted_post_id'] ?? 0);
            if ($acceptedPostId > 0) {
                $pdo->prepare('UPDATE posts SET accepted_answer_id = ? WHERE id = ?')
                    ->execute([(int)$removal['target_id'], $acceptedPostId]);
            }
        } else {
            foreach (($data['messages'] ?? []) as $message) admin_restore_row($pdo, 'messages', $message);
        }

        $pdo->prepare('UPDATE moderation_removals SET restored_at = NOW(), restored_by = ? WHERE id = ?')
            ->execute([$actorId, $removalId]);
        if (!empty($removal['case_id'])) {
            moderation_case_log($pdo, (int)$removal['case_id'], $actorId, 'content_restored',
                'Restored ' . $type . ' #' . (int)$removal['target_id'] . '.');
        }
        $pdo->commit();
        return true;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

/**
 * Remove a post and keep its report history. Reports cascade with the post,
 * so they are closed and detached first; the same applies to comments/answers.
 */
/** Distinct people with an open report on one piece of content. */
function distinct_open_reporters(PDO $pdo, string $targetType, int $targetId): int
{
    $column = ['post' => 'post_id', 'comment' => 'comment_id', 'answer' => 'answer_id', 'message' => 'message_id'][$targetType] ?? null;
    if ($column === null || $targetId <= 0) return 0;
    $stmt = $pdo->prepare("SELECT COUNT(DISTINCT reporter_id) FROM reports WHERE $column = ? AND status = 'open'");
    $stmt->execute([$targetId]);
    return (int)$stmt->fetchColumn();
}

/** Open reports from distinct people before a post is hidden automatically. */
const POST_AUTO_HIDE_REPORTS = 3;

/**
 * Hide a post from feeds while reports against it are reviewed. The post is
 * stored as private, which every feed and permission check already honours,
 * and the previous visibility is kept for a dismissal.
 */
function auto_hide_post(PDO $pdo, int $postId, string $reason = ''): bool
{
    $stmt = $pdo->prepare('SELECT visibility, auto_hidden_at FROM posts WHERE id = ?');
    $stmt->execute([$postId]);
    $post = $stmt->fetch();
    if (!$post || !empty($post['auto_hidden_at'])) return false;

    $pdo->prepare("UPDATE posts SET auto_hidden_from = visibility, visibility = 'private', auto_hidden_at = NOW() WHERE id = ?")
        ->execute([$postId]);

    // Leave a trail in the case that is already tracking this post.
    try {
        $caseStmt = $pdo->prepare("SELECT id FROM moderation_cases
            WHERE target_type = 'post' AND target_id = ? AND status IN ('open', 'reviewing')
            ORDER BY id DESC LIMIT 1");
        $caseStmt->execute([$postId]);
        $caseId = (int)$caseStmt->fetchColumn();
        if ($caseId && function_exists('moderation_case_log')) {
            moderation_case_log($pdo, $caseId, null, 'auto_hidden', $reason !== '' ? $reason : 'Hidden automatically after repeated reports.');
        }
    } catch (Throwable $e) {
        // The hide itself succeeded; logging is best effort.
    }
    return true;
}

/** Put an automatically hidden post back to the visibility it had before. */
function restore_auto_hidden_post(PDO $pdo, int $postId): bool
{
    $stmt = $pdo->prepare('SELECT auto_hidden_from FROM posts WHERE id = ?');
    $stmt->execute([$postId]);
    $from = $stmt->fetchColumn();
    if ($from === false || $from === null) return false;
    $pdo->prepare('UPDATE posts SET visibility = ?, auto_hidden_at = NULL, auto_hidden_from = NULL WHERE id = ?')
        ->execute([(string)$from, $postId]);
    return true;
}

/** Hide a post once enough distinct people have reported it. */
function maybe_auto_hide_post(PDO $pdo, int $postId, int $threshold = POST_AUTO_HIDE_REPORTS): bool
{
    if ($threshold > 0 && distinct_open_reporters($pdo, 'post', $postId) < $threshold) return false;
    return auto_hide_post($pdo, $postId, 'Hidden automatically after ' . max(1, $threshold) . ' open reports.');
}

/**
 * Banner shown to the author and administrators while a post is hidden pending
 * review. Everybody else cannot reach the post at all.
 */
function auto_hidden_notice(array $post, ?array $viewer = null): void
{
    if (empty($post['auto_hidden_at'])) return;
    $viewer = $viewer ?? current_user();
    if (!$viewer) return;
    $isAdmin = ($viewer['role'] ?? '') === 'admin';
    $isOwner = (int)$viewer['id'] === (int)($post['user_id'] ?? 0);
    if (!$isAdmin && !$isOwner) return;
    echo '<div class="alert error" role="status"><strong>Hidden from other people.</strong> '
        . 'Several people reported this post, so it is waiting for a moderator to review it. '
        . ($isAdmin
            ? '<a href="' . e(url('admin/reports.php')) . '">Review the reports</a>.'
            : 'It is not visible in feeds until then; you can still edit it.')
        . '</div>';
}

function admin_remove_post(PDO $pdo, int $postId, ?int $moderatorId = null, string $reason = '', ?int $caseId = null): void {
    $pdo->beginTransaction();
    try {
        admin_archive_removal($pdo, 'post', $postId, $moderatorId, $reason, $caseId);
        $pdo->prepare("UPDATE reports SET status = 'resolved', post_id = NULL WHERE post_id = ?")->execute([$postId]);
        $pdo->prepare('DELETE FROM posts WHERE id = ?')->execute([$postId]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function admin_remove_comment(PDO $pdo, int $commentId, ?int $moderatorId = null, string $reason = '', ?int $caseId = null): void {
    $pdo->beginTransaction();
    try {
        admin_archive_removal($pdo, 'comment', $commentId, $moderatorId, $reason, $caseId);
        $pdo->prepare("UPDATE reports SET status = 'resolved', comment_id = NULL WHERE comment_id = ?")->execute([$commentId]);
        $pdo->prepare('DELETE FROM comments WHERE id = ?')->execute([$commentId]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function admin_remove_answer(PDO $pdo, int $answerId, ?int $moderatorId = null, string $reason = '', ?int $caseId = null): void {
    $pdo->beginTransaction();
    try {
        admin_archive_removal($pdo, 'answer', $answerId, $moderatorId, $reason, $caseId);
        $pdo->prepare("UPDATE reports SET status = 'resolved', answer_id = NULL WHERE answer_id = ?")->execute([$answerId]);
        $pdo->prepare('DELETE FROM answers WHERE id = ?')->execute([$answerId]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function admin_remove_message(PDO $pdo, int $messageId, ?int $moderatorId = null, string $reason = '', ?int $caseId = null): void {
    $pdo->beginTransaction();
    try {
        admin_archive_removal($pdo, 'message', $messageId, $moderatorId, $reason, $caseId);
        $pdo->prepare("UPDATE reports SET status = 'resolved', message_id = NULL WHERE message_id = ?")->execute([$messageId]);
        $pdo->prepare('DELETE FROM messages WHERE id = ?')->execute([$messageId]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

/* ---------- moderation cases ---------- */

/** Append an entry to a case's audit timeline. */
function moderation_case_log(PDO $pdo, int $caseId, ?int $actorId, string $eventType, string $detail = ''): void {
    $pdo->prepare('INSERT INTO moderation_case_events (case_id, actor_id, event_type, detail) VALUES (?, ?, ?, ?)')
        ->execute([$caseId, $actorId ?: null, $eventType, $detail !== '' ? $detail : null]);
    $pdo->prepare('UPDATE moderation_cases SET updated_at = NOW() WHERE id = ?')->execute([$caseId]);
}

/**
 * Attach a report to the open/reviewing case for its target, opening a new
 * case when there is none. Returns the case id.
 */
function moderation_case_for_report(PDO $pdo, string $targetType, int $targetId, int $reportId, int $reporterId, string $reason): int {
    $ownTransaction = !$pdo->inTransaction();
    if ($ownTransaction) $pdo->beginTransaction();
    try {
        $find = $pdo->prepare("SELECT id FROM moderation_cases
            WHERE target_type = ? AND target_id = ? AND status IN ('open', 'reviewing')
            ORDER BY id DESC LIMIT 1");
        $find->execute([$targetType, $targetId]);
        $caseId = (int)$find->fetchColumn();

        if (!$caseId) {
            $pdo->prepare('INSERT INTO moderation_cases (target_type, target_id) VALUES (?, ?)')
                ->execute([$targetType, $targetId]);
            $caseId = (int)$pdo->lastInsertId();
            moderation_case_log($pdo, $caseId, null, 'created', 'Case opened for ' . $targetType . ' #' . $targetId . '.');
        }

        $pdo->prepare('UPDATE reports SET case_id = ? WHERE id = ?')->execute([$caseId, $reportId]);
        moderation_case_log($pdo, $caseId, $reporterId, 'report_added',
            'Report #' . $reportId . ' filed: ' . mb_strimwidth($reason, 0, 300, '…'));

        if ($ownTransaction) $pdo->commit();
        return $caseId;
    } catch (Throwable $e) {
        if ($ownTransaction && $pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

/** Change a case status and keep its reports in sync. */
function moderation_case_set_status(PDO $pdo, int $caseId, string $status, int $actorId): bool {
    $labels = ['open' => 'Open', 'reviewing' => 'Reviewing', 'resolved' => 'Resolved', 'dismissed' => 'Dismissed'];
    if (!isset($labels[$status])) return false;

    $stmt = $pdo->prepare('SELECT status FROM moderation_cases WHERE id = ?');
    $stmt->execute([$caseId]);
    $current = $stmt->fetchColumn();
    if ($current === false) return false;
    if ($current === $status) return true;

    $resolvedAt = in_array($status, ['resolved', 'dismissed'], true) ? 'NOW()' : 'NULL';
    $pdo->prepare('UPDATE moderation_cases SET status = ?, resolved_at = ' . $resolvedAt . ' WHERE id = ?')
        ->execute([$status, $caseId]);

    $reportStatus = $status === 'resolved' ? 'resolved' : ($status === 'dismissed' ? 'dismissed' : 'open');
    $pdo->prepare('UPDATE reports SET status = ? WHERE case_id = ?')->execute([$reportStatus, $caseId]);

    // Closing a case releases a post that only report volume had hidden; a
    // removed post is already gone, so that restore is a no-op.
    if (in_array($status, ['resolved', 'dismissed'], true)) {
        $targetStmt = $pdo->prepare('SELECT target_type, target_id FROM moderation_cases WHERE id = ?');
        $targetStmt->execute([$caseId]);
        $target = $targetStmt->fetch();
        if ($target && $target['target_type'] === 'post' && restore_auto_hidden_post($pdo, (int)$target['target_id'])) {
            moderation_case_log($pdo, $caseId, $actorId, 'auto_unhidden', 'The post is visible again with its previous visibility.');
        }
    }

    moderation_case_log($pdo, $caseId, $actorId, 'status_changed',
        'Status changed from ' . $labels[$current] . ' to ' . $labels[$status] . '.');
    return true;
}

/** Assign a case to an active admin, or unassign it with null. */
function moderation_case_set_assignee(PDO $pdo, int $caseId, ?int $assigneeId, int $actorId): bool {
    $assigneeName = null;
    if ($assigneeId) {
        $stmt = $pdo->prepare("SELECT name FROM users WHERE id = ? AND role = 'admin' AND status = 'active'");
        $stmt->execute([$assigneeId]);
        $assigneeName = $stmt->fetchColumn();
        if ($assigneeName === false) return false;
    }

    $exists = $pdo->prepare('SELECT 1 FROM moderation_cases WHERE id = ?');
    $exists->execute([$caseId]);
    if (!$exists->fetchColumn()) return false;

    $pdo->prepare('UPDATE moderation_cases SET assignee_id = ? WHERE id = ?')->execute([$assigneeId ?: null, $caseId]);
    moderation_case_log($pdo, $caseId, $actorId, $assigneeId ? 'assigned' : 'unassigned',
        $assigneeId ? 'Assigned to ' . $assigneeName . '.' : 'Unassigned.');
    return true;
}

/** Add an internal note to a case. */
function moderation_case_add_note(PDO $pdo, int $caseId, int $authorId, string $body): bool {
    $body = trim($body);
    if ($body === '' || mb_strlen($body) > 2000 || has_styled_text($body)) return false;

    $exists = $pdo->prepare('SELECT 1 FROM moderation_cases WHERE id = ?');
    $exists->execute([$caseId]);
    if (!$exists->fetchColumn()) return false;

    $pdo->prepare('INSERT INTO moderation_case_notes (case_id, author_id, body) VALUES (?, ?, ?)')
        ->execute([$caseId, $authorId, $body]);
    moderation_case_log($pdo, $caseId, $authorId, 'note_added', 'Internal note added: ' . mb_strimwidth($body, 0, 200, '…'));
    return true;
}

/** Remove the reported content and resolve the case. */
function moderation_case_remove_content(PDO $pdo, int $caseId, string $targetType, int $targetId, int $actorId): bool {
    $tables = ['post' => 'posts', 'comment' => 'comments', 'answer' => 'answers', 'message' => 'messages'];
    if (!isset($tables[$targetType])) return false;

    $exists = $pdo->prepare('SELECT 1 FROM ' . $tables[$targetType] . ' WHERE id = ?');
    $exists->execute([$targetId]);
    if (!$exists->fetchColumn()) return false;

    $reasonStmt = $pdo->prepare("SELECT GROUP_CONCAT(DISTINCT LEFT(reason, 120) ORDER BY created_at SEPARATOR ' · ') FROM reports WHERE case_id = ?");
    $reasonStmt->execute([$caseId]);
    $reason = (string)($reasonStmt->fetchColumn() ?: 'Removed while resolving a moderation case.');

    match ($targetType) {
        'post' => admin_remove_post($pdo, $targetId, $actorId, $reason, $caseId),
        'comment' => admin_remove_comment($pdo, $targetId, $actorId, $reason, $caseId),
        'answer' => admin_remove_answer($pdo, $targetId, $actorId, $reason, $caseId),
        'message' => admin_remove_message($pdo, $targetId, $actorId, $reason, $caseId),
    };

    moderation_case_log($pdo, $caseId, $actorId, 'content_removed', 'Removed reported ' . $targetType . ' #' . $targetId . '.');
    moderation_case_set_status($pdo, $caseId, 'resolved', $actorId);
    return true;
}

/** Open moderation case count (falls back to reports if cases are unavailable). */
function open_report_count(PDO $pdo): int {
    try {
        return (int)$pdo->query("SELECT COUNT(*) FROM moderation_cases WHERE status IN ('open', 'reviewing')")->fetchColumn();
    } catch (Throwable $e) {
        try {
            return (int)$pdo->query("SELECT COUNT(*) FROM reports WHERE status = 'open'")->fetchColumn();
        } catch (Throwable $e2) {
            return 0;
        }
    }
}

/** Section tabs shared by the admin pages. */
function admin_nav(string $current): void {
    global $pdo;
    $openReports = isset($pdo) ? open_report_count($pdo) : 0;
    $sections = [
        'admin/index.php' => ['Overview', 0],
        'admin/reports.php' => ['Reports', $openReports],
        'admin/removals.php' => ['Removals', 0],
        'admin/posts.php' => ['Posts', 0],
        'admin/comments.php' => ['Comments & Answers', 0],
        'admin/users.php' => ['Users', 0],
        'admin/notify.php' => ['Notify users', 0],
        'admin/tags.php' => ['Tags', 0],
        'admin/categories.php' => ['Categories', 0],
        'admin/media.php' => ['Media', 0],
        'admin/stats.php' => ['Statistics', 0],
    ];
    echo '<nav class="type-tabs admin-nav" aria-label="Admin sections">';
    foreach ($sections as $file => [$label, $badge]) {
        echo '<a class="type-tab' . ($current === $file ? ' active' : '') . '" href="' . e(url($file)) . '">' . e($label);
        if ($badge > 0) echo '<span class="tab-badge">' . ($badge > 99 ? '99+' : (int)$badge) . '</span>';
        echo '</a>';
    }
    echo '</nav>';
}

/** Pagination links that preserve current query params. */

function render_pagination(string $baseFile, int $page, int $totalPages, array $extraParams = [], string $anchor = ''): void {
    if ($totalPages <= 1) return;
    echo '<nav class="pagination" aria-label="Pagination">';
    for ($i = 1; $i <= min($totalPages, 30); $i++) {
        $params = array_merge($extraParams, ['page' => $i]);
        $active = $i === $page ? ' current' : '';
        $href = url($baseFile . '?' . http_build_query($params)) . ($anchor !== '' ? '#' . $anchor : '');
        echo '<a class="' . trim($active) . '" href="' . e($href) . '">' . $i . '</a>';
    }
    echo '</nav>';
}

/** Reusable emoji picker button and panel; assets/emoji.js fills and wires it. */
function emoji_picker(): string
{
    return '<span class="emoji-picker-wrap">'
        . '<button class="emoji-toggle" type="button" data-emoji-toggle aria-expanded="false" title="Insert emoji" aria-label="Insert emoji">' . icon('smile') . '</button>'
        . '<div class="emoji-picker" data-emoji-picker hidden></div></span>';
}

/** Icon set (inline SVG, consistent stroke style). */
function icon(string $name, string $class = ''): string {
    $icons = [
        'home' => '<path d="M3 10.5 12 3l9 7.5"/><path d="M5 9.5V21h14V9.5"/>',
        'question' => '<circle cx="12" cy="12" r="9"/><path d="M9.3 9a2.8 2.8 0 1 1 4.6 2.2c-.9.8-1.9 1.2-1.9 2.6"/><circle cx="12" cy="17.2" r=".4"/>',
        'code' => '<path d="m8 7-5 5 5 5"/><path d="m16 7 5 5-5 5"/>',
        'project' => '<rect x="3" y="4" width="18" height="14" rx="2"/><path d="M3 9h18"/>',
        'poll' => '<path d="M5 20v-7"/><path d="M12 20V4"/><path d="M19 20v-4"/>',
        'users' => '<circle cx="9" cy="8" r="3.5"/><path d="M2.5 20c.8-3.2 3.4-5 6.5-5s5.7 1.8 6.5 5"/><circle cx="17.5" cy="9" r="2.5"/><path d="M15.5 15.4c2.9.3 5.3 1.9 6 4.6"/>',
        'bookmark' => '<path d="M6 3h12v18l-6-4.5L6 21z"/>',
        'bell' => '<path d="M6 9a6 6 0 1 1 12 0c0 5 2 6 2 6H4s2-1 2-6"/><path d="M10 19a2 2 0 0 0 4 0"/>',
        'user' => '<circle cx="12" cy="8" r="4"/><path d="M4 21c1-4 4-6 8-6s7 2 8 6"/>',
        'settings' => '<path d="M4 6h9M19 6h1M4 12h3M14 12h6M4 18h9M19 18h1"/><circle cx="16" cy="6" r="2.2"/><circle cx="10.5" cy="12" r="2.2"/><circle cx="16" cy="18" r="2.2"/>',
        'logout' => '<path d="M9 21H4V3h5"/><path d="M15 12H8m0 0 3-3m-3 3 3 3"/><path d="M12 3h8v18h-8"/>',
        'search' => '<circle cx="11" cy="11" r="7"/><path d="m20 20-4-4"/>',
        'menu' => '<path d="M4 7h16M4 12h16M4 17h16"/>',
        'heart' => '<path d="M12 21C7 16.5 3 13.2 3 9.1 3 6.3 5.2 4 8 4c1.6 0 3.1.8 4 2 .9-1.2 2.4-2 4-2 2.8 0 5 2.3 5 5.1 0 4.1-4 7.4-9 11.9z"/>',
        'check' => '<path d="m4 12 5 5L20 6"/>',
        'upvote' => '<path d="M12 4 5 12h4v8h6v-8h4z"/>',
        'list' => '<path d="M8.5 6h12M8.5 12h12M8.5 18h12"/><circle cx="4" cy="6" r="1.1"/><circle cx="4" cy="12" r="1.1"/><circle cx="4" cy="18" r="1.1"/>',
        'inbox' => '<path d="M4 13h3.5l2 3h5l2-3H20"/><path d="M6.4 4.5h11.2L20 13v5a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2v-5z"/>',
        'comment' => '<path d="M21 11.5a8.5 8.5 0 0 1-12.4 7.6L3 21l1.9-5.6A8.5 8.5 0 1 1 21 11.5z"/><path d="M8.5 10h7M8.5 13.5h4"/>',
        'reply' => '<path d="M10 14 4 9l6-5"/><path d="M4 9h9.5A6.5 6.5 0 0 1 20 15.5V19"/>',
        'user-plus' => '<circle cx="10" cy="8" r="3.5"/><path d="M3 20c.8-3.2 3.2-5 6.5-5 1.4 0 2.6.3 3.6 1"/><path d="M18 8v6m-3-3h6"/>',
        'plus' => '<path d="M12 5v14M5 12h14"/>',
        'flag' => '<path d="M5 21V4"/><path d="M5 4.5h13l-2.5 4 2.5 4H5"/>',
        'camera' => '<path d="M4 8h3l1.6-2h6.8L17 8h3a1 1 0 0 1 1 1v9a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1V9a1 1 0 0 1 1-1z"/><circle cx="12" cy="13" r="3.5"/>',
        'paperclip' => '<path d="M21.4 11.1l-9.2 9.2a6 6 0 0 1-8.5-8.5l8.6-8.6a4 4 0 0 1 5.7 5.7l-8.6 8.6a2 2 0 0 1-2.8-2.8l8.5-8.5"/>',
        'phone' => '<path d="M22 16.9v3a2 2 0 0 1-2.2 2 19.8 19.8 0 0 1-8.6-3.1 19.5 19.5 0 0 1-6-6 19.8 19.8 0 0 1-3.1-8.7A2 2 0 0 1 4.1 2h3a2 2 0 0 1 2 1.7c.1.9.3 1.8.6 2.6a2 2 0 0 1-.5 2.1L7.9 9.7a16 16 0 0 0 6.4 6.4l1.3-1.3a2 2 0 0 1 2.1-.5c.8.3 1.7.5 2.6.6a2 2 0 0 1 1.7 2z"/>',
        'mic' => '<rect x="9" y="2.5" width="6" height="11" rx="3"/><path d="M5 11a7 7 0 0 0 14 0"/><path d="M12 18v3.5"/><path d="M8.5 21.5h7"/>',
        'smile' => '<circle cx="12" cy="12" r="9"/><path d="M8.3 14.1a4.3 4.3 0 0 0 7.4 0"/><circle cx="9.2" cy="9.8" r=".5"/><circle cx="14.8" cy="9.8" r=".5"/>',
        'mic-off' => '<path d="M9 5.5V5a3 3 0 0 1 6 0v5M9 9.6V11a3 3 0 0 0 4.4 2.7"/><path d="M5 11a7 7 0 0 0 10.4 6.1M12 18v3.5M8.5 21.5h7"/><path d="m3 3 18 18"/>',
        'video' => '<rect x="2.5" y="6" width="13" height="12" rx="2"/><path d="m15.5 10.5 6-3.5v10l-6-3.5z"/>',
        'video-off' => '<path d="M15.5 10.5 21.5 7v10l-3.7-2.2"/><path d="M10.7 6h2.8a2 2 0 0 1 2 2v2.5M2.5 8.2V16a2 2 0 0 0 2 2h8.2"/><path d="m3 3 18 18"/>',
        'hangup' => '<path d="M3.5 14.6c4.6-4.7 12.4-4.7 17 0"/><path d="m7.6 13.2-.6 3.2M16.4 13.2l.6 3.2"/><path d="M12 10.6V15"/>',
        'image' => '<rect x="3" y="4" width="18" height="16" rx="2"/><circle cx="8.5" cy="9.5" r="1.8"/><path d="m21 16-5-5-9 9"/>',
        'sun' => '<circle cx="12" cy="12" r="4"/><path d="M12 2v2m0 16v2M2 12h2m16 0h2M4.9 4.9l1.4 1.4m11.4 11.4 1.4 1.4M19.1 4.9l-1.4 1.4M6.3 17.7l-1.4 1.4"/>',
        'globe' => '<circle cx="12" cy="12" r="10"/><line x1="2" y1="12" x2="22" y2="12"/><path d="M12 2a15.3 15.3 0 0 1 4 10 15.3 15.3 0 0 1-4 10 15.3 15.3 0 0 1-4-10 15.3 15.3 0 0 1 4-10z"/>',
        'lock' => '<rect x="4.5" y="10" width="15" height="10.5" rx="2.2"/><path d="M8 10V7.5a4 4 0 0 1 8 0V10"/>',
        'tag' => '<path d="M3.5 12.6V4.5a1 1 0 0 1 1-1h8.1l7.9 7.9a1 1 0 0 1 0 1.4l-6.7 6.7a1 1 0 0 1-1.4 0z"/><circle cx="7.8" cy="7.8" r="1.3"/>',
        'moon' => '<path d="M20.5 14.5A8.5 8.5 0 0 1 9.5 3.5a8.5 8.5 0 1 0 11 11z"/>',
        'send' => '<path d="M21 3 10.5 13.5"/><path d="M21 3 14 21l-3.5-7.5L3 10z"/>',
        'stop' => '<rect x="6" y="6" width="12" height="12" rx="2"/>',
        'close' => '<path d="M6 6l12 12M18 6 6 18"/>',
        'share' => '<circle cx="18" cy="5" r="3"/><circle cx="6" cy="12" r="3"/><circle cx="18" cy="19" r="3"/><path d="m8.6 13.5 6.8 4M15.4 6.5l-6.8 4"/>',
        'more' => '<circle cx="5" cy="12" r="1.6" fill="currentColor" stroke="none"/><circle cx="12" cy="12" r="1.6" fill="currentColor" stroke="none"/><circle cx="19" cy="12" r="1.6" fill="currentColor" stroke="none"/>',
        'arrow-up' => '<path d="M12 19V5"/><path d="m5 12 7-7 7 7"/>',
        'arrow-left' => '<path d="M19 12H5"/><path d="m12 19-7-7 7-7"/>',
        'pin' => '<path d="M9 3h6l-1 7 4 3H6l4-3z"/><path d="M12 13v8"/>',
        'edit' => '<path d="M12 20h9"/><path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4z"/>',
        'trash' => '<path d="M4 7h16"/><path d="M9 7V4h6v3"/><path d="M6 7l1 14h10l1-14"/><path d="M10 11v6M14 11v6"/>',
    ];
    $d = $icons[$name] ?? '';
    $classAttr = $class !== '' ? 'icon ' . $class : 'icon';
    return '<svg class="' . $classAttr . '" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $d . '</svg>';
}
