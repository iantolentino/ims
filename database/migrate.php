<?php
// Creates or updates the database tables. Safe to run again: files that have already run are skipped.
//   php database/migrate.php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
const CHANGES_TABLES = true; // see db()
require_once __DIR__ . '/../backend/backup.php';
$db = db();
$done = $db->query("SHOW TABLES LIKE 'schema_migrations'")->fetchColumn() ? $db->query('SELECT version FROM schema_migrations')->fetchAll(PDO::FETCH_COLUMN) : [];
$files = array_filter(glob(__DIR__ . '/migrations/*.sql'), fn($file) => !in_array(basename($file, '.sql'), $done, true));
if (!$files) { echo 'The database is up to date.' . PHP_EOL; exit; }
if ($done) echo 'Saved a backup first: ' . basename(backupDatabase(true, 'before-update-' . (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d-His-v'))) . PHP_EOL; // MySQL cannot undo a half-finished change
$skipped = false;
foreach ($files as $file) {
    try {
        runSqlFile($db, $file);
    } catch (Throwable $e) {
        echo basename($file) . ' failed: ' . $e->getMessage() . PHP_EOL;
        if (!str_contains($file, 'protect_logs')) exit(1);
        echo 'Your host may not allow triggers. The app works without this file, but the database will not stop logs being edited.' . PHP_EOL;
        $skipped = true; // later files do not need it, and it is tried again next time
        continue;
    }
    echo 'Done: ' . basename($file) . PHP_EOL;
}
if ($skipped) exit(1);
