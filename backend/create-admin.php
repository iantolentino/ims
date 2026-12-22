<?php
// Creates the first super administrator, for a server where the setup form cannot be opened locally, such as cPanel.
//   php backend/create-admin.php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../authentication/common.php';
$db = db();
if ($db->query('SELECT 1 FROM accounts LIMIT 1')->fetchColumn()) { echo 'This system already has accounts. Add more under Settings, Accounts.' . PHP_EOL; exit(1); }
$ask = function (string $question): string { echo $question; return trim((string)fgets(STDIN)); };
$name = $ask('Full name: ');
$username = $ask('Username: ');
$hide = PHP_OS_FAMILY !== 'Windows' && stream_isatty(STDIN);
if ($hide) shell_exec('stty -echo');
$password = $ask('Password, at least ' . MIN_PASSWORD . ' characters' . ($hide ? ' (hidden while you type): ' : ': '));
if ($hide) { shell_exec('stty echo'); echo PHP_EOL; }
try {
    checkNames($name, $username);
    checkPassword($password, $username);
    $db->prepare("INSERT INTO accounts(username,display_name,password_hash,role,is_active) VALUES(?,?,?,'superadmin',1)")->execute([$username, $name, password_hash($password, PASSWORD_DEFAULT)]);
    audit('First administrator created', "Username: $username");
} catch (Throwable $e) {
    echo userMessage($e) . PHP_EOL;
    exit(1);
}
echo 'Super administrator created. You can sign in now.' . PHP_EOL;
