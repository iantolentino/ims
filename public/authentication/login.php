<?php
require __DIR__.'/../../authentication/common.php';
require __DIR__.'/../../backend/logo.php';
$db=db();
$setup=(int)$db->query('SELECT COUNT(*) FROM accounts')->fetchColumn()===0;
$mode=$_GET['mode']??'login';
$error='';
$message='';
if(!empty($_SESSION['timed_out'])){
 $message='You were signed out after 30 minutes without activity.';
 unset($_SESSION['timed_out']);
}
if($setup && !isLocalRequest()){
 http_response_code(403);
 exit('First-time setup is only available from the server computer.');
}
if($_SERVER['REQUEST_METHOD']==='POST')try{
 checkCsrf();
 $action=$_POST['action']??'';
 $username=trim($_POST['username']??'');
 $password=$_POST['password']??'';
 if(mb_strlen($username)>50)throw new Exception('Usernames have up to 50 characters.');
 if($action==='register' || $action==='forgot')checkRequestLimit($db,$_SERVER['REMOTE_ADDR']??'');

 if($action==='login'){
  $ip=$_SERVER['REMOTE_ADDR']??'';
  if(loginBlocked($db,$username,$ip)){
   $q=$db->prepare("SELECT 1 FROM audit_log WHERE ip_address=? AND action='Sign-in blocked' AND created_at>UTC_TIMESTAMP()-INTERVAL ".LOGIN_WINDOW." SECOND LIMIT 1");
   $q->execute([$ip]);
   if(!$q->fetchColumn())audit('Sign-in blocked','Username: '.$username); // once per block, so the log cannot be flooded
   throw new Exception('Too many failed attempts. Try again in 15 minutes.');
  }
  $q=$db->prepare('SELECT * FROM accounts WHERE username=?');
  $q->execute([$username]);
  $u=$q->fetch(PDO::FETCH_ASSOC);
  // An unknown username takes as long as a real check, so usernames are not revealed.
  $valid=$u?password_verify($password,$u['password_hash']):!password_hash('unknown',PASSWORD_DEFAULT);
  if(!$u || !$u['is_active'] || !$valid){
   $db->prepare('INSERT INTO login_failures(username,ip_address) VALUES(?,?)')->execute([$username,$ip]);
   audit('Sign-in failed','Username: '.$username);
   throw new Exception('Incorrect credentials or account not yet active.');
  }
  $db->prepare('DELETE FROM login_failures WHERE username=? AND ip_address=?')->execute([$username,$ip]);
  if(password_needs_rehash($u['password_hash'],PASSWORD_DEFAULT))$db->prepare('UPDATE accounts SET password_hash=? WHERE id=?')->execute([password_hash($password,PASSWORD_DEFAULT),$u['id']]);
  session_regenerate_id(true);
  $_SESSION['user_id']=$u['id'];
  $_SESSION['session_version']=(int)$u['session_version'];
  audit('Signed in','',$u);
  header('Location: ../index.php');
  exit;
 }

 if($action==='register' || $action==='setup'){
  if($action==='setup' && !$setup)throw new Exception('Setup is already complete.');
  $name=trim($_POST['display_name']??'');
  checkNames($name,$username);
  checkPassword($password,$username);
  $q=$db->prepare('INSERT INTO accounts(username,display_name,password_hash,role,is_active) VALUES(?,?,?,?,?)');
  $taken=false;
  try{
   $q->execute([$username,$name,password_hash($password,PASSWORD_DEFAULT),$action==='setup'?'superadmin':'support',$action==='setup'?1:0]);
  }catch(PDOException $e){
   if($e->getCode()!=='23000')throw $e;
   $taken=true; // same reply either way, so usernames are not revealed
  }
  $message=$action==='setup'?'Super administrator created. Sign in.':'Request received. If the username is available, a super administrator will review it. If you cannot sign in later, contact them.';
  audit($action==='setup'?'First administrator created':($taken?'Account requested for a taken username':'Account requested'),'Username: '.$username);
  $setup=false;
  $mode='login';
 }

 if($action==='forgot'){
  if($username!==''){
   $q=$db->prepare('UPDATE accounts SET reset_requested_at=UTC_TIMESTAMP() WHERE username=?');
   $q->execute([$username]);
   audit('Password reset requested','Username: '.$username);
  }
  $message='If the account exists, a reset request has been sent to the local administrator. Contact them to reset your password.';
  $mode='login';
 }
}catch(Throwable $e){
 $error=userMessage($e);
 $mode=is_string($_POST['action']??null)?$_POST['action']:$mode;
}
$typed=fn(string $key):string=>$error!=='' && is_string($_POST[$key]??null)?$_POST[$key]:''; // a refused form keeps what was typed, except the password
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Sign in | Inventory Management System</title>
<link rel="icon" type="image/png" href="../frontend/favicon.png">
<link rel="stylesheet" href="../frontend/auth.css">
</head>
<body>
<?php require __DIR__.'/../../frontend/warehouse.php'; ?>
<main>
  <section class="intro">
    <?= logoImage('logo', '../') ?>
    <h1>Inventory Management System</h1>
    <p>Manage assets, supplies, and subscriptions in one workspace.</p>
    <ul class="tags"><li>Assets</li><li>Supplies</li><li>Licenses</li></ul>
  </section>
  <section class="card">
    <h2><?= $setup?'Set up super administrator':($mode==='register'?'Request an account':($mode==='forgot'?'Forgot password':'Sign in')) ?></h2>
    <?php if($error):?><div class="notice error" role="alert"><?=esc($error)?></div><?php endif;?>
    <?php if($message):?><div class="notice" role="status"><?=esc($message)?></div><?php endif;?>
    <form method="post">
      <input type="hidden" name="csrf" value="<?=esc(csrf())?>">
      <input type="hidden" name="action" value="<?= $setup?'setup':esc($mode) ?>">
      <?php if($setup||$mode==='register'):?>
        <label for="display_name">Full name</label>
        <div class="field"><input id="display_name" name="display_name" maxlength="100" value="<?=esc($typed('display_name'))?>" required autocomplete="name"></div>
      <?php endif;?>
      <label for="username">Username</label>
      <div class="field"><input id="username" name="username" maxlength="50" value="<?=esc($typed('username'))?>" required autocomplete="username"></div>
      <?php if($mode!=='forgot'||$setup):?>
        <label for="password">Password</label>
        <div class="field">
          <input id="password" name="password" type="password" required autocomplete="<?= $setup||$mode==='register'?'new-password':'current-password' ?>" <?= $setup||$mode==='register'?'minlength="15"':'' ?>>
          <button type="button" class="toggle" id="toggle" aria-controls="password" aria-pressed="false">Show</button>
        </div>
      <?php endif;?>
      <button class="submit"><?= $setup?'Create super administrator':($mode==='register'?'Request account':($mode==='forgot'?'Request reset':'Sign in')) ?></button>
    </form>
    <?php if(!$setup):?>
      <div class="links"><?php if($mode==='login'):?><a href="?mode=forgot">Forgot password?</a><a href="?mode=register">Register</a><?php else:?><a href="login.php">Back to sign in</a><?php endif;?></div>
    <?php endif;?>
    <p class="privacy"><a href="../privacy.php">Privacy notice</a></p>
  </section>
</main>
<script src="../frontend/auth.js"></script>
</body>
</html>
