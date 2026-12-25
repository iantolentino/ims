<?php
// One connection per request to the MySQL or MariaDB database named in config.php.
function db(): PDO {
    static $db = null;
    if ($db) return $db;
    $file = __DIR__ . '/../config.php';
    if (!is_file($file)) throw new RuntimeException('config.php is missing. Copy config.example.php and fill it in.');
    $config = require $file;
    // Setup and restores may use a second user, so the everyday one cannot change or delete tables.
    $own = defined('CHANGES_TABLES') && ($config['update_username'] ?? '') !== '' ? 'update_' : '';
    $connection = new PDO("mysql:host={$config['host']};port={$config['port']};dbname={$config['database']};charset=utf8mb4", $config[$own . 'username'], $config[$own . 'password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    // Times are stored in UTC, and bad values are refused instead of quietly changed.
    $connection->exec("SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci, time_zone='+00:00', sql_mode='STRICT_TRANS_TABLES,NO_ZERO_DATE,NO_ZERO_IN_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'");
    return $db = $connection;
}

// Runs the work as one change: everything is saved, or nothing is. One change runs at a time,
// so what was checked before saving is still true when it is saved.
function saveTogether(PDO $db, callable $work): mixed {
    if ((int)$db->query("SELECT GET_LOCK(CONCAT(DATABASE(),'.write'),10)")->fetchColumn() !== 1) throw new Exception('The system is busy. Try again in a moment.');
    try {
        $db->beginTransaction();
        $result = $work();
        $db->commit();
        return $result;
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    } finally {
        $db->query("SELECT RELEASE_LOCK(CONCAT(DATABASE(),'.write'))")->fetchColumn();
    }
}

// Runs a .sql file. Statements end at the end of a line, and DELIMITER lines are understood, as in phpMyAdmin.
function runSqlFile(PDO $db, string $file): void {
    $delimiter = ';';
    $statement = '';
    foreach (file($file, FILE_IGNORE_NEW_LINES) as $line) {
        if ($statement === '' && (trim($line) === '' || str_starts_with($line, '--'))) continue;
        if (preg_match('/^DELIMITER (\S+)/', $line, $m)) { $delimiter = $m[1]; continue; }
        $statement .= $line . "\n";
        if (!str_ends_with(rtrim($line), $delimiter)) continue;
        $db->exec(substr(rtrim($statement), 0, -strlen($delimiter)));
        $statement = '';
    }
    if ($statement !== '') throw new RuntimeException(basename($file) . ' is not complete.');
}
