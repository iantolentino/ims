<?php
// Daily database backup. Runs on the first signed-in page of the day, or by hand:
//   php backend/backup.php
//   php backend/backup.php --restore backups/daily-2026-01-31.sql   (into an empty database)
require_once __DIR__ . '/../database/connection.php';
const BACKUPS_KEPT = 14; // daily copies, and days for a copy made before an update

// $name is for a copy that must not be replaced later the same day.
function backupDatabase(bool $force = false, string $name = ''): ?string {
    $dir = __DIR__ . '/../backups';
    $file = $dir . '/' . ($name ?: 'daily-' . gmdate('Y-m-d')) . '.sql';
    if (is_file($file) && !$force) return null;
    if (!is_dir($dir)) mkdir($dir);
    $temp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
    try {
        writeBackup(db(), $temp);
        if (!rename($temp, $file)) throw new RuntimeException('Could not save the backup.');
    } finally {
        if (is_file($temp)) unlink($temp);
    }
    $daily = glob($dir . '/daily-*.sql'); // only these are cleaned up; other copies are left alone
    sort($daily);
    foreach (array_slice($daily, 0, -BACKUPS_KEPT) as $old) unlink($old);
    // Copies made before an update hold names too, so they are not kept for good.
    foreach (glob($dir . '/before-update-*.sql') as $old) if (substr(basename($old), 14, 10) < gmdate('Y-m-d', time() - BACKUPS_KEPT * 86400)) unlink($old);
    db()->exec('DELETE FROM audit_log WHERE created_at < UTC_TIMESTAMP() - INTERVAL 1 YEAR'); // newer entries are protected
    return $file;
}

// Calculated columns are not saved. MySQL 8 also says DEFAULT_GENERATED for ordinary dates, which must be.
function isCalculated(string $extra): bool { return (bool)preg_match('/\b(VIRTUAL|STORED|PERSISTENT) GENERATED\b/i', $extra); }

function writeBackup(PDO $db, string $path): void {
    $out = fopen($path, 'w');
    $write = function (string $text) use ($out) { if (fwrite($out, $text) !== strlen($text)) throw new RuntimeException('Could not write the backup. Is the disk full?'); };
    $write("SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;\nSET FOREIGN_KEY_CHECKS=0;\nSET time_zone='+00:00';\n");
    $db->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT'); // one moment in time, even while the app is in use
    try {
        foreach ($db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table) {
            $write($db->query("SHOW CREATE TABLE `$table`")->fetch(PDO::FETCH_NUM)[1] . ";\n");
            $columns = array_column(array_filter($db->query("SHOW COLUMNS FROM `$table`")->fetchAll(PDO::FETCH_ASSOC), fn($c) => !isCalculated($c['Extra'])), 'Field');
            $list = '`' . implode('`,`', $columns) . '`';
            foreach ($db->query("SELECT $list FROM `$table`", PDO::FETCH_NUM) as $row) {
                $write("INSERT INTO `$table` ($list) VALUES (" . implode(',', array_map(fn($v) => $v === null ? 'NULL' : $db->quote((string)$v), $row)) . ");\n");
            }
        }
    } finally {
        $db->exec('COMMIT');
    }
    $write("DELIMITER //\n");
    foreach ($db->query('SHOW TRIGGERS')->fetchAll(PDO::FETCH_ASSOC) as $t) $write("CREATE TRIGGER `{$t['Trigger']}` {$t['Timing']} {$t['Event']} ON `{$t['Table']}` FOR EACH ROW {$t['Statement']}//\n");
    $write("DELIMITER ;\nSET FOREIGN_KEY_CHECKS=1;\n");
    if (!fclose($out)) throw new RuntimeException('Could not finish the backup.');
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    if (($argv[1] ?? '') === '--restore') {
        if (!is_file($argv[2] ?? '')) { echo 'Backup file not found.' . PHP_EOL; exit(1); }
        define('CHANGES_TABLES', true); // see db()
        if (db()->query('SHOW TABLES')->fetchColumn()) { echo 'This database already has tables. Restore into an empty one, so nothing is overwritten.' . PHP_EOL; exit(1); }
        runSqlFile(db(), $argv[2]);
        echo 'Restored ' . basename($argv[2]) . PHP_EOL;
    } else echo 'Saved ' . basename(backupDatabase(true)) . PHP_EOL;
}
