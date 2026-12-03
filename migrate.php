<?php
/**
 * Koodbook migration runner.
 * Run: php migrate.php
 */
// Never reachable over HTTP: this writes to the database.
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Run migrations from the command line: php migrate.php');
}

require_once __DIR__ . '/config.php';

echo "Koodbook Migration Runner\n";
echo "=========================\n\n";

// First, ensure schema_migrations table exists
try {
    $pdo->exec("CREATE TABLE IF NOT EXISTS schema_migrations (
        migration_name VARCHAR(190) NOT NULL PRIMARY KEY,
        applied_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB");
} catch (PDOException $e) {
    echo "ERROR creating schema_migrations table: " . $e->getMessage() . "\n";
    exit(1);
}

// Check if migration already applied
$applied = $pdo->query("SELECT migration_name FROM schema_migrations WHERE migration_name = 'koodbook_mvp_1'")->fetchColumn();
if ($applied) {
    echo "Migration 'koodbook_mvp_1' already applied. Skipping.\n";
    exit(0);
}

echo "Reading migration file...\n";
$migrationFile = __DIR__ . '/migrations/migration_koodbook_mvp.sql';
if (!is_file($migrationFile)) {
    echo "ERROR: Migration file not found at $migrationFile\n";
    exit(1);
}

$sql = file_get_contents($migrationFile);
if ($sql === false) {
    echo "ERROR: Could not read migration file.\n";
    exit(1);
}

// Strip comments and split on semicolons.
// We remove line comments (-- ...) and block comments (/* ... */) first,
// then split on semicolons.
$clean = preg_replace('/\/\*.*?\*\//s', '', $sql); // block comments
$clean = preg_replace('/--.*$/m', '', $clean);     // line comments
$statements = array_filter(array_map('trim', explode(';', $clean)));

$count = 0;
$skipped = 0;

echo "Applying migration...\n\n";
foreach ($statements as $stmt) {
    if ($stmt === '') continue;

    try {
        $pdo->exec($stmt);
        $count++;
        echo "  OK\n";
    } catch (PDOException $e) {
        $msg = $e->getMessage();
        // Idempotent: skip if column/table already exists
        if (preg_match('/Duplicate column name|already exists|Duplicate entry|Table.*already exists/i', $msg)) {
            $skipped++;
            echo "  SKIP (already exists)\n";
        } else {
            echo "  ERROR: " . $msg . "\n";
        }
    }
}

echo "\nApplied $count statements ($skipped skipped as already present).\n";

// Record migration
try {
    $pdo->prepare("INSERT IGNORE INTO schema_migrations (migration_name) VALUES ('koodbook_mvp_1')")->execute();
    echo "Migration recorded.\n";
} catch (PDOException $e) {
    echo "Warning: Could not record migration: " . $e->getMessage() . "\n";
}

echo "\nDone!\n";