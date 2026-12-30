<?php
/**
 * Minimal migration runner — answers "has this environment run migration
 * X" with one query instead of a manual SHOW CREATE TABLE diff, which is
 * what every schema change up to this point required.
 *
 * Usage: php sql/migrate.php            apply pending migrations
 *        php sql/migrate.php --dry-run  list pending files and statement counts only
 *
 * Runs every sql/*.sql file not yet recorded in schema_migrations, in
 * filename order, inside its own transaction where possible. Not a
 * framework — no down-migrations, no dependency graph — just a record of
 * what's been applied where, which this project had none of before.
 */
require_once __DIR__ . '/../app/bootstrap.php';

$pdo = \App\Models\Database::getInstance();

$pdo->exec("
    CREATE TABLE IF NOT EXISTS schema_migrations (
        id          INT AUTO_INCREMENT PRIMARY KEY,
        filename    VARCHAR(255) NOT NULL UNIQUE,
        applied_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");

$applied = $pdo->query("SELECT filename FROM schema_migrations")->fetchAll(\PDO::FETCH_COLUMN);
$applied = array_flip($applied);

$files = glob(__DIR__ . '/*.sql');
sort($files);
$dryRun = in_array('--dry-run', $argv ?? [], true);

foreach ($files as $path) {
    $name = basename($path);
    if ($name === basename(__FILE__)) continue;
    // Whole-schema dumps, not migrations. ci_schema_snapshot.sql is full
    // of DROP TABLE statements: the old splitter only skipped them by
    // accident (each sits under a "--" comment), so they must never be
    // handed to the runner now that comments no longer hide statements.
    if (in_array($name, \App\Helpers\SqlSplitter::NOT_MIGRATIONS, true)) continue;
    if (isset($applied[$name])) continue;
    if ($dryRun) {
        echo "Pending: $name (" . count(\App\Helpers\SqlSplitter::statements(file_get_contents($path))) . " statements)\n";
        continue;
    }

    echo "Running $name ... ";
    $sql = file_get_contents($path);
    try {
        // SqlSplitter strips comment lines rather than skipping any chunk
        // that starts with one (the old behaviour silently dropped the
        // first statement of every migration with a comment header).
        foreach (\App\Helpers\SqlSplitter::statements($sql) as $stmt) {
            $pdo->exec($stmt);
        }
        $pdo->prepare("INSERT INTO schema_migrations (filename) VALUES (?)")->execute([$name]);
        echo "OK\n";
    } catch (\Throwable $e) {
        echo "FAILED: " . $e->getMessage() . "\n";
        echo "Stopping — fix this migration before continuing.\n";
        exit(1);
    }
}

echo "Done.\n";
