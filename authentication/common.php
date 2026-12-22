<?php
require_once __DIR__.'/../database/connection.php';
ini_set('display_errors','0');ini_set('log_errors','1');
if(!is_dir(__DIR__.'/../logs'))@mkdir(__DIR__.'/../logs');
ini_set('error_log',__DIR__.'/../logs/app.log');
set_exception_handler(function(Throwable $e){error_log((string)$e);http_response_code(500);echo 'Something went wrong. Please try again.';});
// Messages thrown as a plain Exception are written for users. Anything else is logged, not shown.
function userMessage(Throwable $e):string{if(get_class($e)===Exception::class)return $e->getMessage();if($e instanceof PDOException && $e->getCode()==='23000' && str_contains($e->getMessage(),'uq_accounts_username'))return 'That username is unavailable.';error_log((string)$e);return 'Something went wrong. Please try again.';}
if(PHP_SAPI!=='cli'){
 header_remove('X-Powered-By');
 header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'");
 header('X-Frame-Options: DENY');header('X-Content-Type-Options: nosniff');header('Referrer-Policy: same-origin');header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
 if(!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS']!=='off')header('Strict-Transport-Security: max-age=31536000');
}
const IDLE_SECONDS=1800;
ini_set('session.gc_maxlifetime','7200'); // longer than the idle limit, so the limit below decides
if(session_status()!==PHP_SESSION_ACTIVE){session_set_cookie_params(['httponly'=>true,'samesite'=>'Lax','secure'=>!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS']!=='off']);session_start();}
function actorName(?array $who=null):string{$who=$who??($GLOBALS['user']??null);return $who?$who['display_name'].' ('.$who['username'].')':'Signed out';}
function audit(string $action,string $detail='',?array $who=null):void{$who=$who??($GLOBALS['user']??null);db()->prepare('INSERT INTO audit_log(account_id,actor_name,action,detail,ip_address) VALUES(?,?,?,?,?)')->execute([$who['id']??null,actorName($who),$action,$detail,$_SERVER['REMOTE_ADDR']??'']);}
const ROLES=['superadmin'=>'Super administrator','admin'=>'Admin','support'=>'Support'];
// The one place that says what each role may do. Everyone signed in can view, add, edit and export records.
const PERMISSIONS=['delete_records'=>['superadmin','admin'],'manage_lists'=>['superadmin','admin'],'manage_accounts'=>['superadmin'],'view_logs'=>['superadmin'],'change_logo'=>['superadmin']];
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
 $q=$db->prepare("SELECT COUNT(*) FROM audit_log WHERE ip_address=? AND created_at>UTC_TIMESTAMP()-INTERVAL 1 HOUR AND action IN ('Account requested','Account requested for a taken username','Password reset requested')");$q->execute([$ip]);
 if($q->fetchColumn()>=10)throw new Exception('Too many requests. Try again in an hour.');
}
const LOGIN_WINDOW=900; // seconds
// Blocks after 5 failures for one username, or 20 for any username, from the same address.
function loginBlocked(PDO $db,string $username,string $ip):bool{$db->exec('DELETE FROM login_failures WHERE failed_at<UTC_TIMESTAMP()-INTERVAL '.LOGIN_WINDOW.' SECOND');$q=$db->prepare('SELECT COALESCE(SUM(username=?),0),COUNT(*) FROM login_failures WHERE ip_address=?');$q->execute([$username,$ip]);[$forUser,$forIp]=$q->fetch(PDO::FETCH_NUM);return $forUser>=5||$forIp>=20;}
function isLocalRequest():bool{return in_array($_SERVER['REMOTE_ADDR']??'',['127.0.0.1','::1'],true)&&empty($_SERVER['HTTP_X_FORWARDED_FOR'])&&empty($_SERVER['HTTP_FORWARDED']);}
function validDate($value):bool{if(!is_string($value))return false;$d=DateTimeImmutable::createFromFormat('!Y-m-d',$value);return $d && $d->format('Y-m-d')===$value;}
function esc($v){return htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');}
// Keeps a spreadsheet from running a value as a formula.
function csvSafe($value):string{$value=(string)$value;return preg_match('/^[\s\x00-\x1f]*[=+\-@]/u',$value)?"'".$value:$value;}
function philippineTime(string $utc,string $format='M j, Y g:i A'):string{return (new DateTimeImmutable($utc,new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Asia/Manila'))->format($format);}
function csrf(){if(empty($_SESSION['auth_csrf']))$_SESSION['auth_csrf']=bin2hex(random_bytes(32));return $_SESSION['auth_csrf'];}
function checkCsrf(){if(!hash_equals(csrf(),$_POST['csrf']??''))throw new Exception('Session expired. Refresh and try again.');}
function currentUser(){if(empty($_SESSION['user_id']))return null;$q=db()->prepare('SELECT id,username,display_name,role,is_active AS active,session_version FROM accounts WHERE id=?');$q->execute([$_SESSION['user_id']]);$user=$q->fetch(PDO::FETCH_ASSOC);if(!$user || !$user['active'] || (int)($_SESSION['session_version']??0)!==(int)$user['session_version'])return null;
 if(time()-($_SESSION['last_seen']??time())>IDLE_SECONDS){audit('Signed out (idle)','',$user);$_SESSION=['timed_out'=>true];session_regenerate_id(true);return null;}
 $_SESSION['last_seen']=time();return $user;}
