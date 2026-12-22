<?php
require __DIR__.'/../authentication/guard.php';
date_default_timezone_set('Asia/Manila');
require_once __DIR__.'/../backend/records.php';
$db = db();
$fields = FIELDS;
$requiredFields = ['assets'=>['asset_id','name'],'supplies'=>['sku','name','location'],'licenses'=>['name','provider']];
$longFields = ['notes','specifications','assignments'];
$dateFields = ['warranty','renewal','expiry'];
$wholeFields = ['quantity','reorder','seats','assigned'];
$moneyFields = MONEY_FIELDS;
$statuses = ['In storage','In use','Under repair','Retired','Lost'];
$kind = $_GET['page'] ?? 'dashboard'; if (!in_array($kind, ['dashboard','assets','supplies','licenses'], true)) $kind='dashboard';
function data($r){return $r['data'];}
function money($n){return number_format((float)$n,2);}
function onceField(): string {return '<input type="hidden" name="once" value="'.bin2hex(random_bytes(16)).'">';}
function posted(string $key): string {$v=$_POST[$key]??'';return is_string($v)?trim($v):'';}
// What each asset or license activity changes on the record. Fields listed under 'ask' are typed in the activity form.
const ACTIVITY = [
 'assets'=>['Assignment'=>['ask'=>['employee'],'set'=>['status'=>'In use']],'Return'=>['ask'=>[],'set'=>['employee'=>'','status'=>'In storage']],'Transfer'=>['ask'=>['site','room'],'set'=>[]],'Repair'=>['ask'=>[],'set'=>['status'=>'Under repair']],'Audit'=>['ask'=>[],'set'=>[]]],
 'supplies'=>['Receive'=>[],'Issue'=>[],'Adjustment'=>[]],
 'licenses'=>['Assignment'=>['ask'=>['assigned'],'set'=>[]],'Renewal'=>['ask'=>['renewal','expiry'],'set'=>[]],'Note'=>['ask'=>[],'set'=>[]]],
];
const MAY_BE_BLANK = ['room','expiry']; // of the fields asked for
function checkUniqueId(PDO $db,string $kind,array $d,int $id,string $message): void {
 if(idIsTaken($db,$kind,$d,$id)) throw new Exception($message.($kind==='supplies'?' at this location.':'.'));
}
function checkSeats(array $d): void {
 if ($d['seats']!=='' && (int)$d['assigned']>(int)$d['seats']) throw new Exception('Assigned seats cannot exceed total seats.');
}
function checkHolder(array $d): void {
 if ($d['status']==='In storage' && $d['employee']!=='') throw new Exception('An asset in storage cannot have an employee. Clear the employee, or change the status.');
 if ($d['status']==='In use' && $d['employee'].$d['department'].$d['room']==='') throw new Exception('An asset in use needs an employee, or a department or room if it is shared.');
}
// Checks one typed value and returns it the way the database shows it, for example 1250.5 as 1250.50.
function checkField(string $kind,string $key,string $v): string {
 global $longFields,$dateFields,$wholeFields,$moneyFields,$statuses;
 $label=FIELDS[$kind][$key];
 if ($v==='') return (string)(WHEN_BLANK[$key]??'');
 $limit=in_array($key,$longFields,true)?2000:200;
 if (mb_strlen($v)>$limit) throw new Exception("$label must be $limit characters or fewer.");
 if (in_array($key,$dateFields,true) && !validDate($v)) throw new Exception($label.' must be a real date.');
 if ($key==='status' && !in_array($v,$statuses,true)) throw new Exception('Choose a status from the list.');
 if (in_array($key,$wholeFields,true)) { if (!preg_match('/^\d{1,9}$/D',$v)) throw new Exception($label.' must be a whole number, 0 or more.'); return (string)(int)$v; }
 if (in_array($key,$moneyFields,true)) { if (!preg_match('/^\d{1,9}(\.\d{1,2})?$/D',$v)) throw new Exception($label.' must be an amount such as 1250.50.'); return number_format((float)$v,2,'.',''); }
 return $v;
}
if (empty($_SESSION['csrf'])) $_SESSION['csrf']=bin2hex(random_bytes(32));
$error='';
if ($_SERVER['REQUEST_METHOD']==='POST') {
 try {
  if (!hash_equals($_SESSION['csrf'], posted('csrf'))) throw new Exception('Your session expired. Refresh and try again.');
  $k=posted('kind'); if (!isset($fields[$k])) throw new Exception('Invalid register.');
  $id=(int)posted('id'); $action=isset($_POST['action'])?posted('action'):'save';
  if (!in_array($action,['save','event','delete','restore'],true)) throw new Exception('Invalid action.');
  if (in_array($action,['delete','restore'],true) && !can($user,'delete_records')) throw new Exception('You do not have permission to delete or restore records.');
  // Each form carries its own number. A second click repeats the first answer instead of saving again.
  $once=posted('once');
  if (in_array($action,['save','event'],true)) {
   if (isset($_SESSION['sent'][$once])) { header('Location: '.$_SESSION['sent'][$once]); exit; }
   if (!preg_match('/^[0-9a-f]{32}$/D',$once)) throw new Exception('This form is out of date. Refresh and try again.');
  }
  [$flash,$next]=saveTogether($db,function() use($db,$k,$id,$action,$fields,$requiredFields): array {
  $record=null;
  if ($id) $record=findRecord($db,$k,$id,$action==='restore');
  if (!$record && ($id || $action!=='save')) throw new Exception('Record not found.');
  $old=$record?data($record):[];
  $next='?page='.$k.'&view='.$id;
  if ($action==='delete') {
   $db->prepare('UPDATE '.TABLES[$k].' SET deleted_at=UTC_TIMESTAMP() WHERE id=?')->execute([$id]);
   addEvent($db,$k,$id,'Deleted','Moved this record to deleted records.');
   $flash='Record deleted and retained in deleted records.'; $next='?page='.$k;
  } elseif ($action==='restore') {
   checkUniqueId($db,$k,$old,$id,'Cannot restore: an active record already uses this ID');
   $db->prepare('UPDATE '.TABLES[$k].' SET deleted_at=NULL WHERE id=?')->execute([$id]);
   addEvent($db,$k,$id,'Restored','Restored this record.');
   $flash='Record restored successfully.';
  } elseif ($action==='event') {
   $type=posted('event_type');$detail=posted('detail');
   if (!isset(ACTIVITY[$k][$type]) || $detail==='') throw new Exception('Choose an event and enter details.');
   if (mb_strlen($detail)>2000) throw new Exception('Details must be 2000 characters or fewer.');
   $quantities=[];
   if ($k==='supplies') {
    $amount=posted('amount');
    if (!preg_match('/^\d{1,9}$/D',$amount) || ((int)$amount===0 && $type!=='Adjustment')) throw new Exception($type==='Adjustment'?'Enter the new quantity as a whole number, 0 or more.':'Enter a whole quantity of 1 or more.');
    $before=(int)$old['quantity'];$after=$type==='Receive'?$before+(int)$amount:($type==='Issue'?$before-(int)$amount:(int)$amount);
    if ($after<0) throw new Exception('Not enough stock for this issue.');
    if ($after>999999999) throw new Exception('That is more stock than one record can hold.');
    updateRow($db,'supply_stocks',$id,['quantity'=>$after]); $quantities=[$before,$after]; // edit forms opened earlier still work: they do not touch stock
    $detail.=" (quantity: $before → $after)";
   } else {
    ['ask'=>$ask,'set'=>$new]=ACTIVITY[$k][$type];
    foreach ($ask as $key) {
     if (posted($key)==='' && !in_array($key,MAY_BE_BLANK,true)) throw new Exception($fields[$k][$key].' is required for this activity.');
     $new[$key]=checkField($k,$key,posted($key));
    }
    if ($k==='licenses') { if ($type==='Renewal' && $new['expiry']==='') unset($new['expiry']); checkSeats($new+$old); }
    if ($k==='assets' && changedFields($old,$new)) checkHolder($new+$old);
    if (changedFields($old,$new)) changeRecord($db,$k,$id,changedFields($old,$new));
    $changes=changedFields($old,findRecord($db,$k,$id)['data']);
    if ($changes) $detail.=' ('.describeChanges($k,$old,$changes).')';
   }
   addEvent($db,$k,$id,$type,$detail,$quantities);
   $flash='Activity saved successfully.';
  } else {
   if ($record && posted('stamp')!==(string)$record['version']) throw new Exception('This record was changed after you opened it, so nothing was saved. Copy anything you need, then open the record again to edit the latest version.');
   $d=[];
   foreach ($fields[$k] as $key=>$label) {
    if (isset($_POST[$key]) && !is_string($_POST[$key])) throw new Exception($label.' is not valid.');
    $v=$record && $key==='quantity'?$old['quantity']:posted($key); // stock only changes through activity
    if ($v==='' && in_array($key,$requiredFields[$k],true)) throw new Exception($label.' is required.');
    $d[$key]=checkField($k,$key,$v);
   }
   if ($k==='licenses') checkSeats($d);
   if ($k==='assets') checkHolder($d);
   checkUniqueId($db,$k,$d,$id,'That ID already exists');
   if ($record) {
    if (changedFields($old,$d)) changeRecord($db,$k,$id,changedFields($old,$d));
    $changes=changedFields($old,findRecord($db,$k,$id)['data']);
    $detail=$changes?'Changed '.describeChanges($k,$old,$changes):'Saved the record without field changes.';
   } else {
    $id=createRecord($db,$k,$d);
    $detail='Created the record.';
   }
   addEvent($db,$k,$id,'Record',$detail);
   $flash='Record saved successfully.'; $next='?page='.$k.'&view='.$id;
  }
  return [$flash,$next];
  });
  if ($once!=='') $_SESSION['sent']=array_slice(($_SESSION['sent']??[])+[$once=>$next],-50,null,true);
  $_SESSION['flash']=$flash;header('Location: '.$next);exit;
 } catch(Throwable $e){$error=userMessage($e);$kind=isset($fields[posted('kind')])?posted('kind'):'dashboard';if(posted('action')==='restore'){$_SESSION['flash_error']=$error;header('Location: settings.php?tab=deleted');exit;}}
}
if((isset($_GET['activity'])||isset($_GET['report'])) && !can($user,'view_logs')){http_response_code(403);exit('Super administrator access required.');}
// Load only what this page shows.
$find=fn(string $name): ?array => isset($fields[$kind]) && !empty($_GET[$name]) ? findRecord($db,$kind,(int)$_GET[$name]) : null;
$view=$find('view');$edit=$find('edit');
$isOverview=$kind==='dashboard' && !isset($_GET['activity']) && !isset($_GET['report']);
$isList=$kind!=='dashboard' && !$view && !$edit && !isset($_GET['new']) && !$error;
$records=array_fill_keys(array_keys($fields),[]);
foreach($isOverview?array_keys($fields):($isList?[$kind]:[]) as $k) $records[$k]=activeRecords($db,$k);
if(isset($_GET['deleted'])){header('Location: settings.php?tab=deleted');exit;}
$recent=$isOverview && can($user,'view_logs')?loadEvents($db,'ORDER BY e.id DESC LIMIT 5'):[];
$events=[];if($view)$events=loadEvents($db,'WHERE e.'.EVENT_LINKS[$kind].'=? ORDER BY e.id DESC',[$view['id']]);
$alerts=[];$sites=[];$statusCounts=['In use'=>0,'In storage'=>0,'Under repair'=>0,'Retired'=>0,'Lost'=>0];$seatsTotal=0;$seatsAssigned=0;$renewals=0;$lowCount=0;
if($isOverview) {
foreach($records['assets'] as $r){$d=data($r);$site=trim($d['site']??'');$siteKey=$site!==''?$site:'Unspecified';$status=$d['status']??'';if(isset($statusCounts[$status]))$statusCounts[$status]++;if(!isset($sites[$siteKey]))$sites[$siteKey]=['count'=>0,'statuses'=>[],'audit'=>0,'filter'=>$site];$sites[$siteKey]['count']++;$sites[$siteKey]['statuses'][$status?:'Unspecified']=($sites[$siteKey]['statuses'][$status?:'Unspecified']??0)+1;if(in_array($status,['Retired','Lost'],true))continue; // no audit or warranty reminders
$last=$r['last_audit']?philippineTime($r['last_audit'],'Y-m-d'):'';if(!$last || $last<=date('Y-m-d',strtotime('-6 months'))){$sites[$siteKey]['audit']++;$alerts[]=['type'=>'Audit','kind'=>'assets','id'=>$r['id'],'name'=>$d['name'],'ref'=>$d['asset_id']??'','site'=>$siteKey,'info'=>'Last audit: '.($last?:'Never'),'badge'=>'Audit due'];}if(!empty($d['warranty']) && $d['warranty']<=date('Y-m-d',strtotime('+90 days')))$alerts[]=['type'=>'Warranty','kind'=>'assets','id'=>$r['id'],'name'=>$d['name'],'ref'=>$d['asset_id']??'','site'=>$siteKey,'info'=>'Warranty: '.$d['warranty'],'badge'=>$d['warranty']<date('Y-m-d')?'Overdue':'Due soon'];}
foreach($records['licenses'] as $r){$d=data($r);$seatsTotal+=(int)($d['seats']??0);$seatsAssigned+=(int)($d['assigned']??0);if(!empty($d['renewal']) && $d['renewal']<=date('Y-m-d',strtotime('+90 days'))){$renewals++;$alerts[]=['type'=>'Renewal','kind'=>'licenses','id'=>$r['id'],'name'=>$d['name'],'ref'=>$d['provider']??'','site'=>$d['location']?:'No location','info'=>'Renewal: '.$d['renewal'],'badge'=>$d['renewal']<date('Y-m-d')?'Overdue':'Due soon'];}}
foreach($records['supplies'] as $r){$d=data($r);if(($d['reorder']??'')!=='' && (float)($d['quantity']??0)<=(float)$d['reorder']){$lowCount++;$alerts[]=['type'=>'Low stock','kind'=>'supplies','id'=>$r['id'],'name'=>$d['name'],'ref'=>$d['sku']??'','site'=>$d['location']?:'No location','info'=>($d['quantity']?:'0').' on hand · reorder at '.$d['reorder'],'badge'=>'Low stock'];}}
}
if($kind==='dashboard' && isset($_GET['activity'])) {
 $activityTotal=(int)$db->query('SELECT COUNT(*) FROM events')->fetchColumn();$activityPages=max(1,(int)ceil($activityTotal/20));$activityPage=min(max(1,(int)($_GET['activity_page']??1)),$activityPages);
 $recent=loadEvents($db,'ORDER BY e.id DESC LIMIT 20 OFFSET '.(($activityPage-1)*20));
}

?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Inventory Management System</title><link rel="stylesheet" href="frontend/style.css"></head><body><?php $active=$kind; require __DIR__.'/../frontend/sidebar.php'; ?><main class="<?= $kind!=='dashboard' && !$view && !$edit && !isset($_GET['new']) ? 'register-page' : '' ?>"><?php if($kind==='dashboard'): $hour=(int)date('G');$greeting=$hour<12?'Good morning':($hour<18?'Good afternoon':'Good evening');?><header class="top dashboard-header"><h1 id="dashboard-greeting" data-user="<?=esc($_SESSION['display_name']??'Local user')?>"><?=esc($greeting)?>, <?=esc($_SESSION['display_name']??'Local user')?></h1><div class="dashboard-clock"><span id="dashboard-date"><?=esc(date('l, F j, Y'))?></span><strong id="dashboard-time"><?=esc(date('g:i:s A'))?> PHT</strong></div></header><?php endif;?>
<?php if($error):?><div class="notice error"><?=esc($error)?></div><?php elseif(!empty($_SESSION['flash'])):?><div class="notice" role="status"><?=esc($_SESSION['flash'])?></div><?php unset($_SESSION['flash']); ?><?php endif;?>
<?php if($kind==='dashboard' && isset($_GET['activity'])):?><section class="panel"><div class="panelhead"><h2>Activity history</h2><a class="button secondary" href="?page=dashboard">← Back to dashboard</a></div><?php if(!$recent):?><div class="empty">No activity yet.</div><?php endif;?><?php foreach($recent as $activity):?><div class="event"><strong><?=esc($activity['type'])?> · <?php if(!$activity['deleted_at']):?><a class="textlink" href="?page=<?=esc($activity['kind'])?>&amp;view=<?=$activity['record_id']?>"><?=esc($activity['name'])?></a><?php else:?><?=esc($activity['name'])?> (deleted)<?php endif;?> <small>· <?=esc(ucfirst($activity['kind']))?> · <?=esc($activity['ref'])?></small></strong><span><?=esc($activity['detail'])?></span><small><?=esc($activity['actor'])?> · <?=esc(philippineTime($activity['created_at']))?></small></div><?php endforeach;?><div class="pagination"><span>Page <?=$activityPage?> of <?=$activityPages?> · <?=$activityTotal?> events</span><div><?php if($activityPage>1):?><a class="button secondary" href="?page=dashboard&amp;activity=1&amp;activity_page=<?=$activityPage-1?>">Previous</a><?php endif;?><?php if($activityPage<$activityPages):?><a class="button secondary" href="?page=dashboard&amp;activity=1&amp;activity_page=<?=$activityPage+1?>">Next</a><?php endif;?></div></div></section><?php elseif($kind==='dashboard' && isset($_GET['report'])):?><section class="panel"><div class="panelhead"><h2>Activity report</h2><a class="button secondary" href="?page=dashboard">← Back to dashboard</a></div><p class="muted">Export recorded activity within an inclusive date range. Dates use Philippine time. Deleted records and deletion events are excluded.</p><form action="backend/report.php" method="get" class="reportform"><label>Start date<input type="date" name="start" required></label><label>End date<input type="date" name="end" required></label><label>Register<select name="kind"><option value="all">All registers</option><option value="assets">Assets</option><option value="supplies">Supplies</option><option value="licenses">Licenses &amp; subscriptions</option></select></label><button class="button primary">Download CSV report</button></form></section><?php elseif($kind==='dashboard'):?><div class="metrics"><a href="?page=assets" class="metric"><span class="metricicon">▣</span><span>Total assets</span><strong><?=count($records['assets'])?></strong><small>Equipment in the register →</small></a><a href="?page=supplies" class="metric"><span class="metricicon">▤</span><span>Supply items</span><strong><?=count($records['supplies'])?></strong><small>Item and location records →</small></a><a href="?page=licenses" class="metric"><span class="metricicon">◇</span><span>Subscriptions</span><strong><?=count($records['licenses'])?></strong><small>Licenses being tracked →</small></a><div class="metric alertmetric"><span class="metricicon">!</span><span>Need attention</span><strong><?=count($alerts)?></strong><small>Due dates, audits and low stock</small></div></div><div class="dashboardgrid"><section class="panel"><div class="panelhead"><div><div class="eyebrow">STAY AHEAD</div><h2>Attention needed</h2></div><span class="count"><?=count($alerts)?></span></div><p class="muted">Open an item to act on it. Dates include overdue items and those due within 90 days.</p><label class="alert-filter">Show <select id="alert-filter"><option value="">All alerts</option><?php foreach(['Audit','Warranty','Low stock','Renewal'] as $type):?><option><?=esc($type)?></option><?php endforeach;?></select></label><div id="alert-list"><?php foreach($alerts as $item):?><a class="attention" data-alert-type="<?=esc($item['type'])?>" href="?page=<?=esc($item['kind'])?>&amp;view=<?=$item['id']?>"><span class="attentionicon">!</span><div><strong><?=esc($item['name'])?></strong><small><?=esc($item['ref'])?> · <?=esc($item['site'])?> · <?=esc($item['info'])?></small></div><span class="badge amber"><?=esc($item['badge'])?></span></a><?php endforeach;?></div><p id="alert-empty" class="muted" hidden>No alerts in this category.</p><button type="button" id="more-alerts" class="button secondary" hidden>Show more</button></section><section class="panel"><div class="panelhead"><div><div class="eyebrow">ASSET DISTRIBUTION</div><h2>Assets by site</h2></div></div><p class="muted">Select a site to open its asset register.</p><?php if(!$sites):?><div class="empty">No sites yet.</div><?php endif;?><?php ksort($sites);foreach($sites as $site=>$summary):?><a class="site site-link" href="?page=assets&amp;location=<?=urlencode($summary['filter']!==''?$summary['filter']:'__unassigned__')?>"><div><strong><?=esc($site)?></strong><span><?=$summary['count']?> assets</span></div><small><?php foreach($summary['statuses'] as $label=>$count):?><?=esc($label)?>: <?=$count?> &nbsp; <?php endforeach;?>· Audits due: <?=$summary['audit']?></small><div class="bar"><i style="width:<?=count($records['assets'])?round($summary['count']/count($records['assets'])*100):0?>%"></i></div></a><?php endforeach;?></section></div><section class="panel"><div class="eyebrow">SUPPLIES &amp; LICENSES</div><h2>Operational summary</h2><div class="statusgrid"><div><span>Low stock records</span><strong><?=$lowCount?></strong></div><div><span>Renewals due / overdue</span><strong><?=$renewals?></strong></div><div><span>Seats assigned</span><strong><?=$seatsAssigned?></strong></div><div><span>Seats available</span><strong><?=max(0,$seatsTotal-$seatsAssigned)?></strong></div><div><span>Total seats recorded</span><strong><?=$seatsTotal?></strong></div></div></section><section class="panel statuspanel"><div class="eyebrow">ASSET STATUS</div><h2>Equipment at a glance</h2><div class="statusgrid"><?php foreach($statusCounts as $label=>$count):?><div><span><?=esc($label)?></span><strong><?=$count?></strong></div><?php endforeach;?></div></section><?php if(can($user,'view_logs')):?><section class="panel"><div class="panelhead"><div><div class="eyebrow">LATEST CHANGES</div><h2>Recent activity</h2></div><div><a class="button secondary" href="?page=dashboard&amp;activity=1">View all activity</a></div></div><?php if(!$recent):?><div class="empty">No activity yet.</div><?php endif;?><?php foreach($recent as $activity):?><div class="event"><strong><?=esc($activity['type'])?> · <?php if(!$activity['deleted_at']):?><a class="textlink" href="?page=<?=esc($activity['kind'])?>&amp;view=<?=$activity['record_id']?>"><?=esc($activity['name'])?></a><?php else:?><?=esc($activity['name'])?><?php endif;?> <small>(<?=esc(ucfirst($activity['kind']))?><?= $activity['deleted_at']?' · deleted':'' ?>)</small></strong><span><?=esc($activity['detail'])?></span><small><?=esc($activity['actor'])?> · <?=esc(philippineTime($activity['created_at']))?></small></div><?php endforeach;?></section><?php endif;?>
<?php else: ?>
<?php if(isset($_GET['new']) || $edit || ($error && ($_POST['action']??'')==='save')): $d=$error?array_filter($_POST,'is_string'):($edit?data($edit):[]);?><section class="panel formpanel"><div class="panelhead"><div><div class="eyebrow">REGISTER DETAILS</div><h2><?= $edit?'Edit record':'Add a record' ?></h2></div><a class="button secondary" href="?page=<?=$kind?>">← Back to register</a></div><form method="post"><input type="hidden" name="csrf" value="<?=esc($_SESSION['csrf'])?>"><input type="hidden" name="kind" value="<?=$kind?>"><input type="hidden" name="id" value="<?=esc($edit['id']??posted('id'))?>"><?=onceField()?><?php if($edit):?><input type="hidden" name="stamp" value="<?=esc($error?posted('stamp'):$edit['version'])?>"><?php endif;?><div class="formgrid"><?php foreach($fields[$kind] as $key=>$label): $required=in_array($key,$requiredFields[$kind],true);$long=in_array($key,$longFields,true);$fixed=$edit && $key==='quantity';$type=in_array($key,$dateFields,true)?'date':(in_array($key,[...$wholeFields,...$moneyFields],true)?'number':'text');?><label class="<?=$long?'wide':''?>"><?=esc($label)?><?=$required?' *':''?><?=$fixed?' (change it with Record activity)':''?><?php if($long):?><textarea name="<?=$key?>" rows="2" maxlength="2000"><?=esc($d[$key]??'')?></textarea><?php elseif($key==='status' && $kind==='assets'):?><select name="status"><?php foreach($statuses as $option):?><option <?=($d[$key]??'')===$option?'selected':''?>><?=esc($option)?></option><?php endforeach;?></select><?php else:?><input name="<?=$key?>" type="<?=$type?>"<?=isset(LISTS[$key])?' list="'.LISTS[$key].'"':''?> <?= $type==='number'?'min="0" step="'.(in_array($key,$moneyFields,true)?'0.01':'1').'"':($type==='text'?'maxlength="200"':'') ?><?=$fixed?' readonly':''?> <?=$required?'required':''?> value="<?=esc($d[$key]??'')?>"><?php endif;?></label><?php endforeach;?></div><div class="formactions"><button class="button primary">Save record</button><a class="button secondary" href="?page=<?=$kind?>">Cancel</a></div></form></section><?php endif;?>
<?php if($view):$d=data($view);?><section class="panel detail"><div class="panelhead"><div><div class="eyebrow">RECORD DETAILS</div><h2><?=esc($d['name']??'Record')?></h2></div><div class="detailactions"><button type="button" class="button secondary" id="download-details">Download image</button><a class="button secondary" href="?page=<?=$kind?>&edit=<?=$view['id']?>">Edit record</a> <?php if(can($user,'delete_records')):?><form method="post" data-confirm="Move this record to deleted records?"><input type="hidden" name="csrf" value="<?=esc($_SESSION['csrf'])?>"><input type="hidden" name="kind" value="<?=$kind?>"><input type="hidden" name="id" value="<?=$view['id']?>"><input type="hidden" name="action" value="delete"><button class="button danger" type="submit">Delete</button></form><?php endif;?> <a class="button secondary close-record" href="?page=<?=$kind?>" title="Close and return to the list"><span aria-hidden="true">✕</span> Close</a></div></div><div class="detailgrid"><?php foreach($fields[$kind] as $key=>$label):?><div><small><?=esc($label)?></small><strong><?=esc($d[$key]!==''?$d[$key]:'—')?></strong></div><?php endforeach;?></div><div class="history"><div><div class="eyebrow">ACTIVITY</div><h2>History</h2><p class="muted">Events are recorded with a timestamp.</p><?php foreach($events as $event):?><div class="event"><strong><?=esc($event['type'])?></strong><span><?=esc($event['detail'])?></span><small><?=esc($event['actor'])?> · <?=esc(philippineTime($event['created_at']))?></small></div><?php endforeach;?></div><?php $retry=$error && posted('action')==='event'; /* keep what was typed */ ?><details class="activity-entry"<?=$retry?' open':''?>><summary class="button secondary">＋ Record activity</summary><form method="post" class="eventform"><h3>Record activity</h3><input type="hidden" name="csrf" value="<?=esc($_SESSION['csrf'])?>"><input type="hidden" name="kind" value="<?=$kind?>"><input type="hidden" name="id" value="<?=$view['id']?>"><input type="hidden" name="action" value="event"><?=onceField()?><label>Activity<select name="event_type"><?php foreach(array_keys(ACTIVITY[$kind]) as $option):?><option<?=$retry && posted('event_type')===$option?' selected':''?>><?=esc($option)?></option><?php endforeach;?></select></label><?php if($kind==='supplies'):?><label>Quantity <small>(adjustment sets the new quantity)</small><input name="amount" type="number" min="0" step="1" required value="<?=esc($retry?posted('amount'):'')?>"></label><?php endif;?><?php foreach(ACTIVITY[$kind] as $option=>$rule)foreach($rule['ask']??[] as $key):$type=in_array($key,$dateFields,true)?'date':(in_array($key,$wholeFields,true)?'number':'text');?><label data-for="<?=$option?>"><?=esc($fields[$kind][$key])?><?=in_array($key,MAY_BE_BLANK,true)?'':' *'?><input name="<?=$key?>" type="<?=$type?>"<?=isset(LISTS[$key])?' list="'.LISTS[$key].'"':''?><?=$type==='number'?' min="0" step="1"':($type==='text'?' maxlength="200"':'')?><?=in_array($key,MAY_BE_BLANK,true)?'':' data-required'?> value="<?=esc($retry?posted($key):'')?>"></label><?php endforeach;?><label>Details<textarea name="detail" rows="3" maxlength="2000" required placeholder="Add context for this activity"><?=esc($retry?posted('detail'):'')?></textarea></label><button class="button primary">Add activity</button><p class="muted"><?=['assets'=>'Assignment sets the status to In use. Return clears the employee and sets In storage. Transfer sets the site and room. Repair sets Under repair.','supplies'=>'The quantity on hand is updated for you.','licenses'=>'Assignment sets the assigned seats. Renewal sets the new dates.'][$kind]?></p></form></details></div></section><?php endif;?>
<?php if($isList):?><section class="panel register"><div class="panelhead"><div><div class="eyebrow">ALL RECORDS</div><h2><?=$kind==='licenses'?'Licenses &amp; subscriptions':esc(ucfirst($kind))?> <span class="count"><?=count($records[$kind])?></span></h2></div><div class="toolbar"><input id="search" type="search" placeholder="Search all fields…" aria-label="Search records"><select id="filter" aria-label="Filter records"><option value="">All <?= $kind==='assets'?'statuses':($kind==='supplies'?'locations':'providers') ?></option><?php $filterkey=$kind==='assets'?'status':($kind==='supplies'?'location':'provider');$opts=[];foreach($records[$kind] as $r){$v=data($r)[$filterkey]??'';if($v!=='')$opts[$v]=true;}ksort($opts);foreach(array_keys($opts) as $opt):?><option><?=esc($opt)?></option><?php endforeach;?></select><?php if($kind!=='supplies'): $locationKey=$kind==='assets'?'site':'location';$locations=[];foreach($records[$kind] as $r){$loc=data($r)[$locationKey]??'';if($loc!=='')$locations[$loc]=true;}ksort($locations);?><select id="location-filter" aria-label="Filter by location"><option value="">All locations</option><?php foreach(array_keys($locations) as $loc):?><option><?=esc($loc)?></option><?php endforeach;?><option value="__unassigned__">No location specified</option></select><?php endif;?><button type="button" class="button secondary" id="open-report">Export Data</button><a class="button primary" href="?page=<?=$kind?>&amp;new=1">＋ &nbsp; Add <?= ['assets'=>'asset','supplies'=>'supply','licenses'=>'license'][$kind] ?></a></div></div><div class="tablewrap"><table><thead><tr><th class="sortable"><button type="button" class="sort-date" id="sort-created" aria-label="Sort by date created, newest first" aria-pressed="false"><span id="sort-arrow" aria-hidden="true">↓</span> Date Created</button></th><?php $columns=$kind==='assets'?['asset_id','category','employee','status','purchase_cost','warranty']:($kind==='supplies'?['sku','location','quantity','reorder','unit_cost','supplier']:['name','location','seats','cost','frequency','renewal']);$stacked=['assets'=>['asset_id'=>'name','employee'=>'site'],'supplies'=>['sku'=>'name'],'licenses'=>['name'=>'provider','seats'=>'assigned','renewal'=>'expiry']][$kind]; /* second field shown under the first */ foreach($columns as $col):?><th><?=esc($fields[$kind][$col])?><?php if(isset($stacked[$col])):?> / <?=esc($fields[$kind][$stacked[$col]])?><?php endif;?></th><?php endforeach;?><th>Actions</th></tr></thead><tbody><?php foreach($records[$kind] as $r):$d=data($r);?><tr data-search="<?=esc(mb_strtolower(implode(' ',array_values($d))))?>" data-filter="<?=esc($d[$filterkey]??'')?>" data-location="<?=esc($d[$kind==='assets'?'site':'location']??'')?>" data-created="<?=esc($r['created_at'])?>" data-id="<?=$r['id']?>"><td><?=esc((new DateTimeImmutable($r['created_at'],new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Asia/Manila'))->format('Y-m-d H:i'))?></td><?php foreach($columns as $col):?><?php if(isset($stacked[$col])):$below=$d[$stacked[$col]]??'';?><td class="stacked"><strong><?=esc(($d[$col]??'')!==''?$d[$col]:'—')?></strong><span><?=esc($below!==''?$below:'—')?></span></td><?php continue;endif;?><td><?=esc($d[$col]!==''?(in_array($col,['purchase_cost','unit_cost','cost'],true)?money($d[$col]):$d[$col]):'—')?></td><?php endforeach;?><td class="actions"><div class="row-actions"><a class="icon-button" href="?page=<?=$kind?>&amp;view=<?=$r['id']?>" data-tip="View all details" aria-label="View all details: <?=esc($d['name']??'')?>"><?=navIcon('view')?></a><a class="icon-button" href="?page=<?=$kind?>&amp;edit=<?=$r['id']?>" data-tip="Edit" aria-label="Edit: <?=esc($d['name']??'')?>"><?=navIcon('edit')?></a><?php if(can($user,'delete_records')):?><form method="post" data-confirm="Move &quot;<?=esc($d['name']??'this record')?>&quot; to deleted records?"><input type="hidden" name="csrf" value="<?=esc($_SESSION['csrf'])?>"><input type="hidden" name="kind" value="<?=$kind?>"><input type="hidden" name="id" value="<?=$r['id']?>"><input type="hidden" name="action" value="delete"><button class="icon-button delete" data-tip="Delete" aria-label="Delete: <?=esc($d['name']??'')?>"><?=navIcon('delete')?></button></form><?php endif;?></div></td></tr><?php endforeach;?></tbody></table><?php if(!$records[$kind]):?><div class="empty">No records yet.<small>Use the button above to add your first record.</small></div><?php endif;?><div id="no-results" class="empty" hidden>No matching records.<small>Try a different search or filter.</small></div></div><div class="pagination" id="pagination" hidden><span id="page-summary" aria-live="polite"></span><div><button type="button" class="button secondary" id="prev-page">Previous</button> <button type="button" class="button secondary" id="next-page">Next</button></div></div></section><dialog id="report-dialog" class="report-dialog" aria-labelledby="report-title"><div class="panelhead"><div><div class="eyebrow">REGISTER EXPORT</div><h2 id="report-title">Export data</h2></div><button type="button" class="button secondary" id="close-report" aria-label="Close date report">✕</button></div><p class="muted">Export records added during an inclusive date range, or export all active records. Dates use Philippine time.</p><form action="backend/export.php" method="get" class="dialog-form"><input type="hidden" name="kind" value="<?=esc($kind)?>"><p class="muted">The export contains current record details and can be opened in Excel.</p><label>Start date<input type="date" name="start" required value="<?=esc(date('Y-m-01'))?>"></label><label>End date<input type="date" name="end" required value="<?=esc(date('Y-m-d'))?>"></label><div class="dialog-actions"><button type="submit" class="button primary">Export date range</button><a class="button secondary" href="backend/export.php?kind=<?=esc($kind)?>">Export all CSV</a><button type="button" class="button secondary" id="cancel-report">Cancel</button></div></form></dialog><?php endif;?><?php endif;?><?php if(isset(TABLES[$kind]) && ($view || $edit || isset($_GET['new']) || $error))foreach(array_unique(array_intersect_key(LISTS,$fields[$kind])) as $list):?><datalist id="<?=$list?>"><?php foreach(listNames($db,$list) as $name):?><option value="<?=esc($name)?>"><?php endforeach;?></datalist><?php endforeach;?></main><script src="frontend/app.js"></script></body></html>
