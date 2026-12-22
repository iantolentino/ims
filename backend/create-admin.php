<?php
// Creates the first super administrator, for a server where the setup form cannot be opened locally, such as cPanel.
//   php backend/create-admin.php
// Or gives a super administrator who cannot sign in a new password:
//   php backend/create-admin.php --reset username
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../authentication/common.php';
$db = db();
$reset = ($argv[1] ?? '') === '--reset';
if ($reset) {
    $q = $db->prepare("SELECT id,username,is_active FROM accounts WHERE username=? AND role='superadmin'");
    $q->execute([$argv[2] ?? '']);
    [$id, $username, $active] = $q->fetch(PDO::FETCH_NUM) ?: [0, '', 0];
    if (!$active) { echo 'No super administrator with that username can sign in. Other passwords are reset under Settings, Accounts.' . PHP_EOL; exit(1); }
} elseif ($db->query('SELECT 1 FROM accounts LIMIT 1')->fetchColumn()) { echo 'This system already has accounts. Add more under Settings, Accounts.' . PHP_EOL; exit(1); }
$ask = function (string $question): string { echo $question; return trim((string)fgets(STDIN)); };
if (!$reset) {
    $name = $ask('Full name: ');
    $username = $ask('Username: ');
}
$hide = PHP_OS_FAMILY !== 'Windows' && stream_isatty(STDIN);
if ($hide) shell_exec('stty -echo');
$password = $ask('Password, at least ' . MIN_PASSWORD . ' characters' . ($hide ? ' (hidden while you type): ' : ': '));
if ($hide) { shell_exec('stty echo'); echo PHP_EOL; }
try {
    if (!$reset) checkNames($name, $username);
    checkPassword($password, $username);
    if ($reset) {
        saveTogether($db, function () use ($db, $id, $username, $password) {
            $db->prepare('UPDATE accounts SET password_hash=?,reset_requested_at=NULL,session_version=session_version+1 WHERE id=?')->execute([password_hash($password, PASSWORD_DEFAULT), $id]);
            audit('Password reset', "Username: $username, from the server terminal");
        });
        echo 'Password reset. Any open sessions of this account were signed out.' . PHP_EOL;
        exit;
    }
    $db->prepare("INSERT INTO accounts(username,display_name,password_hash,role,is_active) VALUES(?,?,?,'superadmin',1)")->execute([$username, $name, password_hash($password, PASSWORD_DEFAULT)]);
    audit('First administrator created', "Username: $username");
} catch (Throwable $e) {
    echo userMessage($e) . PHP_EOL;
    exit(1);
}
echo 'Super administrator created. You can sign in now.' . PHP_EOL;
