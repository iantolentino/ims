<?php
// Local prototype connection. Production MySQL/MariaDB configuration is not implemented yet.
function prototypeDb(): PDO {
    static $db = null; // one connection per request, so it never waits on its own lock
    if ($db) return $db;
    $db = new PDO('sqlite:' . __DIR__ . '/prototype.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $db->exec('PRAGMA foreign_keys=ON');
    return $db;
}
