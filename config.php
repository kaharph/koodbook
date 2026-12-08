<?php
declare(strict_types=1);

// Database settings can be overridden from the environment, which is how the
// regression suite can be pointed at a scratch database instead of the
// development one.
define('DB_HOST', getenv('KOODBOOK_DB_HOST') ?: 'localhost');
define('DB_PORT', (int)(getenv('KOODBOOK_DB_PORT') ?: 3306));
define('DB_NAME', getenv('KOODBOOK_DB_NAME') ?: 'socialhub');
define('DB_USER', getenv('KOODBOOK_DB_USER') ?: 'root');
define('DB_PASS', getenv('KOODBOOK_DB_PASS') === false ? '' : (string)getenv('KOODBOOK_DB_PASS'));
define('APP_NAME', 'Koodbook');
// Port of the local WebSocket server (ws-server.php) used for live chat.
define('WS_PORT', (int)(getenv('WS_PORT') ?: 8081));
// Automatically detect the folder this app is installed in.
// Example: /koodbook when running from XAMPP htdocs.
// It is derived from this file's location (not the requested script), so links
// stay correct on pages in subfolders such as /admin.
// For unusual reverse-proxy setups, replace this with a fixed path.
$normalisePath = static fn(string $path): string => rtrim(str_replace('\\', '/', $path), '/');
$documentRoot = $normalisePath((string)($_SERVER['DOCUMENT_ROOT'] ?? ''));
$appRoot = $normalisePath((string)realpath(__DIR__));
if ($documentRoot !== '' && $appRoot !== '' && str_starts_with(strtolower($appRoot), strtolower($documentRoot))) {
    $detectedBaseUrl = $normalisePath(substr($appRoot, strlen($documentRoot)));
} else {
    // CLI or unusual setups: fall back to the requested script's folder.
    $scriptDirectory = $normalisePath(dirname($_SERVER['SCRIPT_NAME'] ?? '/'));
    $detectedBaseUrl = in_array($scriptDirectory, ['', '/', '.'], true) ? '' : $scriptDirectory;
}
define('BASE_URL', $detectedBaseUrl);

date_default_timezone_set('Asia/Manila');

// Errors are logged, never printed: a stack trace in a response leaks paths,
// SQL and credentials. Set KOODBOOK_DEBUG=1 to see them while developing.
if (PHP_SAPI !== 'cli') {
    ini_set('log_errors', '1');
    ini_set('display_errors', getenv('KOODBOOK_DEBUG') === '1' ? '1' : '0');
}

// How long a signed-in session may sit idle before it is dropped.
define('SESSION_IDLE_SECONDS', max(300, (int)(getenv('KOODBOOK_SESSION_IDLE') ?: 7200)));

// Session cookies are HttpOnly + SameSite=Lax by default. Set HTTPS in
// production and the Secure flag follows automatically.
if (PHP_SAPI !== 'cli' && session_status() !== PHP_SESSION_ACTIVE) {
    // Reject session ids that the server never issued (session fixation).
    ini_set('session.use_strict_mode', '1');
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

// Optional project .env file (KEY=VALUE per line) for credentials that should
// not live in the web server config. Values already exported to the real
// environment win, so Apache SetEnv and system variables still override it.
$envFile = __DIR__ . '/.env';
if (is_readable($envFile)) {
    foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) continue;
        [$key, $value] = array_map('trim', explode('=', $line, 2));
        if (str_starts_with($key, 'export ')) $key = trim(substr($key, 7));
        if ($value !== '' && ($value[0] === '"' || $value[0] === "'") && str_ends_with($value, $value[0])) {
            $value = substr($value, 1, -1);
        }
        if ($key !== '' && getenv($key) === false && !isset($_SERVER[$key])) {
            putenv($key . '=' . $value);
        }
    }
}

// Outgoing email. Set KOODBOOK_MAIL to "smtp" outside local development and
// fill in the relay below, or to "brevo" to use Brevo's HTTPS API where
// outbound SMTP is blocked; "log" (the default) writes messages to a temp file
// and "mail" hands them to PHP mail(). See docs/email.md for every variable.
$env = static fn(string $key, string $default = ''): string => (string)(getenv($key) ?: ($_SERVER[$key] ?? $default));
define('MAIL_TRANSPORT', strtolower($env('KOODBOOK_MAIL', 'log')));
// SMTP relay. "tls" is STARTTLS (port 587), "ssl" is implicit TLS (port 465),
// "none" is plain text (for a local MailHog/Mailpit listener).
define('MAIL_HOST', trim($env('KOODBOOK_SMTP_HOST')));
define('MAIL_PORT', (int)$env('KOODBOOK_SMTP_PORT', '587'));
define('MAIL_USER', $env('KOODBOOK_SMTP_USER'));
define('MAIL_PASS', $env('KOODBOOK_SMTP_PASS'));
define('MAIL_SECURE', strtolower($env('KOODBOOK_SMTP_SECURE', 'tls')));
define('MAIL_FROM', trim($env('KOODBOOK_MAIL_FROM', 'no-reply@localhost')));
define('MAIL_FROM_NAME', $env('KOODBOOK_MAIL_FROM_NAME', APP_NAME));
// Brevo's transactional HTTP API, used when KOODBOOK_MAIL=brevo. Hosts that
// block outbound SMTP ports (Railway Free/Trial/Hobby) can still reach 443.
define('MAIL_API_KEY', trim($env('KOODBOOK_BREVO_API_KEY')));
// GIPHY API key for the GIF picker. The key stays on the server: the browser
// only ever talks to gif_search.php. Create one at
// https://developers.giphy.com/dashboard/ and set KOODBOOK_GIPHY_KEY.
define('GIPHY_API_KEY', trim($env('KOODBOOK_GIPHY_KEY')));
// Canonical public origin, e.g. https://koodbook.example.com (set it wherever
// mail is sent from a cron job, where the request host is unavailable).
// absolute_url() prefers it over the current request.
define('APP_URL', rtrim(trim($env('KOODBOOK_APP_URL')), '/'));

try {
    $pdo = new PDO(
        'mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . DB_NAME . ';charset=utf8mb4',
        DB_USER,
        DB_PASS,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]
    );
    // Keep MySQL in the same timezone as PHP so relative timestamps match.
    $pdo->exec("SET time_zone = '" . date('P') . "'");
} catch (PDOException $e) {
    http_response_code(500);
    exit('Database connection failed. Check config.php and import database.sql.');
}

// Unverified accounts may only reach the verification screens. Enforced here,
// before a page handles its input, so no write happens while unconfirmed.
if (PHP_SAPI !== 'cli') {
    require_once __DIR__ . '/includes/functions.php';
    require_once __DIR__ . '/includes/verify_gate.php';
    enforce_email_verification();
}