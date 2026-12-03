<?php
/**
 * Generate responsive WebP variants for uploads added before variants existed.
 * Run: php backfill_image_variants.php
 *
 * Safe to re-run: variants that already exist are left untouched.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/functions.php';

if (!function_exists('imagewebp')) {
    fwrite(STDERR, "GD with WebP support is required to generate variants.\n");
    exit(1);
}

echo "Koodbook image variant backfill\n";
echo "==============================\n\n";

$summary = backfill_image_variants('uploads');

echo "Inspected {$summary['scanned']} upload(s).\n";
echo "{$summary['with_variants']} now have responsive variants.\n";
echo "\nDone!\n";
exit(0);
