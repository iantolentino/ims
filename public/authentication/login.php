<?php
require __DIR__.'/../../authentication/common.php';
$db=authDb();$setup=(int)$db->query('SELECT COUNT(*) FROM accounts')->fetchColumn()===0;$mode=$_GET['mode']??'login';$error='';$message='';
if(!empty($_SESSION['timed_out'])){$message='You were signed out after 30 minutes without activity.';unset($_SESSION['timed_out']);}
if($setup && !isLocalRequest()){http_response_code(403);exit('First-time setup is only available from the server computer.');}
if($_SERVER['REQUEST_METHOD']==='POST')try{checkCsrf();$action=$_POST['action']??'';$username=trim($_POST['username']??'');$password=$_POST['password']??'';
if(mb_strlen($username)>50)throw new Exception('Usernames have up to 50 characters.');
if($action==='register' || $action==='forgot')checkRequestLimit($db,$_SERVER['REMOTE_ADDR']??'');
if($action==='login'){ $ip=$_SERVER['REMOTE_ADDR']??'';if(loginBlocked($db,$username,$ip)){audit('Sign-in blocked','Username: '.substr($username,0,64));throw new Exception('Too many failed attempts. Try again in 15 minutes.');}$q=$db->prepare('SELECT * FROM accounts WHERE username=?');$q->execute([$username]);$u=$q->fetch(PDO::FETCH_ASSOC);$valid=password_verify($password,$u['password_hash']??'$2y$10$abcdefghijklmnopqrstuuW3rJ1Yk0n3bq0J5Y1u0y7Qm8t9b2xZe');if(!$u || !$u['active'] || !$valid){$db->prepare('INSERT INTO login_failures(username,ip,failed_at) VALUES(?,?,?)')->execute([$username,$ip,time()]);audit('Sign-in failed','Username: '.substr($username,0,64));throw new Exception('Incorrect credentials or account not yet active.');}$db->prepare('DELETE FROM login_failures WHERE username=? AND ip=?')->execute([$username,$ip]);session_regenerate_id(true);$_SESSION['user_id']=$u['id'];$_SESSION['session_version']=(int)$u['session_version'];audit('Signed in','',actorName($u));header('Location: ../index.php');exit; }
if($action==='register' || $action==='setup'){if($action==='setup' && !$setup)throw new Exception('Setup is already complete.');$name=trim($_POST['display_name']??'');checkNames($name,$username);checkPassword($password,$username);$q=$db->prepare('INSERT INTO accounts(username,display_name,password_hash,role,active) VALUES(?,?,?,?,?)');$taken=false;try{$q->execute([$username,$name,password_hash($password,PASSWORD_DEFAULT),$action==='setup'?'superadmin':'support',$action==='setup'?1:0]);}catch(PDOException $e){if($e->getCode()!=='23000')throw $e;$taken=true;} // same reply either way, so usernames are not revealed
$message=$action==='setup'?'Super administrator created. Sign in.':'Request received. If the username is available, a super administrator will review it. If you cannot sign in later, contact them.';audit($action==='setup'?'First administrator created':($taken?'Account requested for a taken username':'Account requested'),'Username: '.$username);$setup=false;$mode='login';}
if($action==='forgot'){if($username!==''){$q=$db->prepare('UPDATE accounts SET reset_requested=1 WHERE username=?');$q->execute([$username]);audit('Password reset requested','Username: '.substr($username,0,64));}$message='If the account exists, a reset request has been sent to the local administrator. Contact them to reset your password.';$mode='login';}
}catch(Throwable $e){$error=userMessage($e);$mode=is_string($_POST['action']??null)?$_POST['action']:$mode;}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Sign in | Inventory Management System</title>
<link rel="stylesheet" href="../frontend/auth.css">
</head>
<body>
<?php require __DIR__.'/../../frontend/warehouse.php'; ?>
<main>
  <section class="intro">
    <img class="logo" src="../frontend/logo.png" alt="Strata Staff" width="957" height="186">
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
        <div class="field"><input id="display_name" name="display_name" maxlength="100" required autocomplete="name"></div>
      <?php endif;?>
      <label for="username">Username</label>
      <div class="field"><input id="username" name="username" maxlength="50" required autocomplete="username"></div>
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
  </section>
</main>
<script src="../frontend/auth.js"></script>
</body>
</html>
