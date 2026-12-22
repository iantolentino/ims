<?php
// Daily database backup. Runs on the first signed-in page of the day, or by hand:
//   php backend/backup.php
require_once __DIR__.'/../database/connection.php';
const BACKUPS_KEPT = 14;

function backupDatabase(bool $force = false): ?string {
    $dir = __DIR__.'/../backups';
    $file = $dir.'/daily-'.gmdate('Y-m-d').'.sqlite';
    if (is_file($file) && !$force) return null;
    if (!is_dir($dir)) mkdir($dir);
    $temp = $file.'.'.bin2hex(random_bytes(4)).'.tmp';
    try {
        $db = prototypeDb();
        $db->exec('VACUUM INTO '.$db->quote($temp)); // a consistent copy, even while the app is in use
        $check = new PDO('sqlite:'.$temp, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $result = $check->query('PRAGMA integrity_check')->fetchColumn();
        $check = null;
        if ($result !== 'ok') throw new RuntimeException('Backup failed its integrity check: '.$result);
        if (!rename($temp, $file)) throw new RuntimeException('Could not save the backup.');
    } finally {
        if (is_file($temp)) unlink($temp);
    }
    $daily = glob($dir.'/daily-*.sqlite'); // only these are cleaned up; other copies are left alone
    sort($daily);
    foreach (array_slice($daily, 0, -BACKUPS_KEPT) as $old) unlink($old);
    return $file;
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) echo 'Saved '.basename(backupDatabase(true)).PHP_EOL;
