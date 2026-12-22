<?php
require __DIR__.'/../../authentication/common.php';
if($_SERVER['REQUEST_METHOD']==='POST' && $who=currentUser()){ // nobody is signed in if another tab already logged out
 try{checkCsrf();}catch(Throwable){
  $_SESSION['flash_error']='That page was out of date, so you are still signed in. Log out again.';
  header('Location: ../settings.php');
  exit;
 }
 audit('Signed out','',$who);
 $_SESSION=[];
 session_destroy();
}
header('Location: login.php');
exit;
