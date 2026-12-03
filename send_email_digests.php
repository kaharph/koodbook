<?php
declare(strict_types=1);

/**
 * Builds and sends the daily activity digest for accounts that chose it.
 *
 * Run it from cron or Task Scheduler, for example once an hour so every account
 * gets its digest at whatever time it became due:
 *
 *   php /path/to/koodbook/send_email_digests.php
 *
 * Accounts with no new activity since their last digest are skipped, so running
 * it often sends nothing extra. Exit code 1 means at least one delivery failed.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/functions.php';

$result = run_email_digests($pdo);
echo 'Digests sent: ' . $result['sent']
    . ', skipped (no new activity): ' . $result['skipped']
    . ', failed: ' . $result['failed'] . "\n";

exit($result['failed'] > 0 ? 1 : 0);
