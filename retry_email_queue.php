<?php
declare(strict_types=1);

/**
 * Retry transactional email that failed transiently (relay timeout, 4xx).
 *
 * Run from cron or Task Scheduler every few minutes:
 *
 *   php /path/to/koodbook/retry_email_queue.php
 *
 * Each message is attempted up to EMAIL_RETRY_MAX_ATTEMPTS times with
 * exponential backoff (5m, 10m, 20m, 40m). A hard bounce (5xx on the recipient
 * or the message) suppresses the address instead of retrying it. Exit code 1
 * means at least one queued message ran out of attempts.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/functions.php';

$result = process_email_outbox($pdo);
echo 'Retry queue: ' . $result['sent'] . ' delivered'
    . ', ' . $result['retried'] . ' rescheduled'
    . ', ' . $result['dropped'] . ' dropped (hard bounce)'
    . ', ' . $result['failed'] . " gave up\n";

exit($result['failed'] > 0 ? 1 : 0);
