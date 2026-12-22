<?php
require __DIR__.'/../../authentication/common.php';
if($_SERVER['REQUEST_METHOD']==='POST'){checkCsrf();$who=currentUser();if($who)audit('Signed out','',actorName($who));$_SESSION=[];session_destroy();}header('Location: login.php');exit;
