<?php
require_once __DIR__.'/../database/connection.php';
ini_set('display_errors','0');ini_set('log_errors','1');
if(!is_dir(__DIR__.'/../logs'))@mkdir(__DIR__.'/../logs');
ini_set('error_log',__DIR__.'/../logs/app.log');
set_exception_handler(function(Throwable $e){error_log((string)$e);http_response_code(500);echo 'Something went wrong. Please try again.';});
// Messages thrown as a plain Exception are written for users. Anything else is logged, not shown.
function userMessage(Throwable $e):string{if(get_class($e)===Exception::class)return $e->getMessage();if($e instanceof PDOException && $e->getCode()==='23000' && str_contains($e->getMessage(),'accounts.username'))return 'That username is unavailable.';error_log((string)$e);return 'Something went wrong. Please try again.';}
if(PHP_SAPI!=='cli'){
 header_remove('X-Powered-By');
 header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'");
 header('X-Frame-Options: DENY');header('X-Content-Type-Options: nosniff');header('Referrer-Policy: same-origin');header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
 if(!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS']!=='off')header('Strict-Transport-Security: max-age=31536000');
}
const IDLE_SECONDS=1800;
ini_set('session.gc_maxlifetime','7200'); // longer than the idle limit, so the limit below decides
if(session_status()!==PHP_SESSION_ACTIVE){session_set_cookie_params(['httponly'=>true,'samesite'=>'Lax','secure'=>!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS']!=='off']);session_start();}
function authDb(): PDO { $db=prototypeDb();$db->exec("CREATE TABLE IF NOT EXISTS accounts (id INTEGER PRIMARY KEY, username TEXT NOT NULL UNIQUE COLLATE NOCASE, display_name TEXT NOT NULL, password_hash TEXT NOT NULL, role TEXT NOT NULL DEFAULT 'support', active INTEGER NOT NULL DEFAULT 0, reset_requested INTEGER NOT NULL DEFAULT 0, created_at TEXT DEFAULT CURRENT_TIMESTAMP)");
 $db->exec('CREATE TABLE IF NOT EXISTS login_failures (username TEXT NOT NULL COLLATE NOCASE, ip TEXT NOT NULL, failed_at INTEGER NOT NULL)');
 $columns=array_column($db->query('PRAGMA table_info(accounts)')->fetchAll(PDO::FETCH_ASSOC),'name');
 if(!in_array('session_version',$columns,true))$db->exec('ALTER TABLE accounts ADD COLUMN session_version INTEGER NOT NULL DEFAULT 0');
 if(!in_array('disabled_at',$columns,true))$db->exec('ALTER TABLE accounts ADD COLUMN disabled_at TEXT');
 $db->exec("CREATE TABLE IF NOT EXISTS audit_log (id INTEGER PRIMARY KEY, actor TEXT NOT NULL, action TEXT NOT NULL, detail TEXT NOT NULL DEFAULT '', ip TEXT NOT NULL DEFAULT '', created_at TEXT DEFAULT CURRENT_TIMESTAMP)");
 appendOnly($db,'audit_log');
 if($db->query("SELECT 1 FROM accounts WHERE role='staff' LIMIT 1")->fetchColumn())$db->exec("UPDATE accounts SET role='support' WHERE role='staff'"); // the role's old name
 return $db; }
// Entries can be added but not changed or removed through the app's database connection.
function appendOnly(PDO $db,string $table):void{foreach(['UPDATE','DELETE'] as $verb)$db->exec("CREATE TRIGGER IF NOT EXISTS {$table}_no_".strtolower($verb)." BEFORE $verb ON $table BEGIN SELECT RAISE(ABORT,'$table is append-only'); END");}
function migrateEvents(PDO $db):void{if(!in_array('actor',array_column($db->query('PRAGMA table_info(events)')->fetchAll(PDO::FETCH_ASSOC),'name'),true))$db->exec('ALTER TABLE events ADD COLUMN actor TEXT');appendOnly($db,'events');}
function actorName(?array $who=null):string{$who=$who??($GLOBALS['user']??null);return $who?$who['display_name'].' ('.$who['username'].')':'Signed out';}
function audit(string $action,string $detail='',?string $actor=null):void{authDb()->prepare('INSERT INTO audit_log(actor,action,detail,ip) VALUES(?,?,?,?)')->execute([$actor??actorName(),$action,$detail,$_SERVER['REMOTE_ADDR']??'']);}
// A change and its log entry are saved together, or not at all.
function saveTogether(PDO $db,callable $work):mixed{$db->exec('BEGIN IMMEDIATE');try{$result=$work();$db->exec('COMMIT');return $result;}catch(Throwable $e){try{$db->exec('ROLLBACK');}catch(PDOException){}throw $e;}}
const ROLES=['superadmin'=>'Super administrator','admin'=>'Admin','support'=>'Support'];
// The one place that says what each role may do. Everyone signed in can view, add, edit and export records.
const PERMISSIONS=['delete_records'=>['superadmin','admin'],'manage_accounts'=>['superadmin'],'view_logs'=>['superadmin']];
function can(array $user,string $permission):bool{return in_array($user['role'],PERMISSIONS[$permission]??[],true);}
const MIN_PASSWORD=15;
function checkPassword(string $password,string $username):void{
 if(mb_strlen($password)<MIN_PASSWORD)throw new Exception('Password must have at least '.MIN_PASSWORD.' characters. A few unrelated words work well.');
 if(strlen($password)>72)throw new Exception('Password is too long. Use 72 characters or fewer.'); // bcrypt ignores anything after 72 bytes
 if(count(array_unique(str_split($password)))<5 || ($username!=='' && stripos($password,$username)!==false))throw new Exception('Password is too easy to guess. Do not repeat characters or include the username.');
}
function checkNames(string $name,string $username):void{
 if($name==='' || mb_strlen($username)<3)throw new Exception('Enter a name and a username of at least 3 characters.');
 if(mb_strlen($name)>100 || mb_strlen($username)>50)throw new Exception('Use up to 100 characters for the name and 50 for the username.');
}
// Account and password-reset requests need no sign-in, so each address may send 10 an hour.
function checkRequestLimit(PDO $db,string $ip):void{
 $q=$db->prepare("SELECT COUNT(*) FROM audit_log WHERE ip=? AND created_at>datetime('now','-1 hour') AND action IN ('Account requested','Account requested for a taken username','Password reset requested')");$q->execute([$ip]);
 if($q->fetchColumn()>=10)throw new Exception('Too many requests. Try again in an hour.');
}
const LOGIN_WINDOW=900; // seconds
// Blocks after 5 failures for one username, or 20 for any username, from the same address.
function loginBlocked(PDO $db,string $username,string $ip):bool{$db->prepare('DELETE FROM login_failures WHERE failed_at<?')->execute([time()-LOGIN_WINDOW]);$q=$db->prepare('SELECT COALESCE(SUM(username=?),0),COUNT(*) FROM login_failures WHERE ip=?');$q->execute([$username,$ip]);[$forUser,$forIp]=$q->fetch(PDO::FETCH_NUM);return $forUser>=5||$forIp>=20;}
function isLocalRequest():bool{return in_array($_SERVER['REMOTE_ADDR']??'',['127.0.0.1','::1'],true)&&empty($_SERVER['HTTP_X_FORWARDED_FOR'])&&empty($_SERVER['HTTP_FORWARDED']);}
function validDate($value):bool{if(!is_string($value))return false;$d=DateTimeImmutable::createFromFormat('!Y-m-d',$value);return $d && $d->format('Y-m-d')===$value;}
function esc($v){return htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');}
function csrf(){if(empty($_SESSION['auth_csrf']))$_SESSION['auth_csrf']=bin2hex(random_bytes(32));return $_SESSION['auth_csrf'];}
function checkCsrf(){if(!hash_equals(csrf(),$_POST['csrf']??''))throw new Exception('Session expired. Refresh and try again.');}
function currentUser(){if(empty($_SESSION['user_id']))return null;$q=authDb()->prepare('SELECT id,username,display_name,role,active,session_version FROM accounts WHERE id=?');$q->execute([$_SESSION['user_id']]);$user=$q->fetch(PDO::FETCH_ASSOC);if(!$user || !$user['active'] || (int)($_SESSION['session_version']??0)!==(int)$user['session_version'])return null;
 if(time()-($_SESSION['last_seen']??time())>IDLE_SECONDS){audit('Signed out (idle)','',actorName($user));$_SESSION=['timed_out'=>true];session_regenerate_id(true);return null;}
 $_SESSION['last_seen']=time();return $user;}
