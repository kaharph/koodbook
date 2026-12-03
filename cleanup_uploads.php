<?php
/**
 * Find uploads no database row points at and, optionally, delete them.
 *
 * Dry run (default):                php cleanup_uploads.php
 * Delete orphans older than 24h:    php cleanup_uploads.php --apply
 * Delete orphans older than an hour: php cleanup_uploads.php --apply --min-age=3600
 *
 * Files modified more recently than --min-age seconds are skipped so an upload
 * attached to a form that is still being submitted is never removed. References
 * whose file is missing are reported but never repaired.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/functions.php';

$apply = false;
$minAge = 86400;
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--apply') {
        $apply = true;
    } elseif (str_starts_with($arg, '--min-age=')) {
        $minAge = max(0, (int)substr($arg, strlen('--min-age=')));
    } elseif ($arg === '--help' || $arg === '-h') {
        echo "Usage: php cleanup_uploads.php [--apply] [--min-age=SECONDS]\n";
        exit(0);
    } else {
        fwrite(STDERR, "Unknown option: {$arg}\nUsage: php cleanup_uploads.php [--apply] [--min-age=SECONDS]\n");
        exit(2);
    }
}

echo "Koodbook upload cleanup\n";
echo "=======================\n\n";

$audit = audit_uploads($pdo, 'uploads');
$summary = prune_orphaned_uploads($pdo, 'uploads', $apply, $minAge);

echo 'On disk: ' . $audit['files'] . ' file(s), ' . format_bytes($audit['bytes']) . " total\n";
echo 'Referenced: ' . $audit['referenced_files'] . ' file(s), ' . format_bytes($audit['referenced_bytes']) . "\n";
echo 'Orphaned: ' . count($audit['orphaned']) . ' file(s), ' . format_bytes($audit['orphaned_bytes']) . "\n\n";

foreach ($audit['orphaned'] as $path => $file) {
    $status = isset($summary['deleted'][$path]) ? 'delete' : (in_array($path, $summary['kept_recent'], true) ? 'recent' : 'skip');
    echo '  [' . $status . '] ' . $path . ' (' . format_bytes((int)$file['size']) . ")\n";
}
if (!$audit['orphaned']) echo "  No orphaned uploads.\n";

if ($summary['kept_recent']) {
    echo "\n" . count($summary['kept_recent']) . ' orphan(s) newer than ' . $minAge . "s skipped.\n";
}
if ($summary['failed']) {
    echo "\nCould not delete:\n";
    foreach ($summary['failed'] as $path) echo '  ' . $path . "\n";
}
if ($audit['missing']) {
    echo "\nMissing files still referenced by the database (" . count($audit['missing']) . "):\n";
    foreach ($audit['missing'] as $path) echo '  ' . $path . "\n";
}

echo "\n" . ($apply
    ? 'Deleted ' . count($summary['deleted']) . ' file(s), ' . format_bytes($summary['deleted_bytes']) . ".\n"
    : 'Dry run: ' . count($summary['deleted']) . ' file(s) would be deleted, ' . format_bytes($summary['deleted_bytes']) . ". Re-run with --apply to remove them.\n");
exit(0);
