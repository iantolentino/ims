<?php
require __DIR__ . "/../../authentication/guard.php";
require_once __DIR__ . "/../../backend/records.php";
if(!can($user,'view_logs')){http_response_code(403);exit('Super administrator access required.');}
date_default_timezone_set('Asia/Manila');
$start=$_GET['start']??''; $end=$_GET['end']??''; $kind=$_GET['kind']??'all';
if(!validDate($start) || !validDate($end) || $start>$end || !in_array($kind,['all','assets','supplies','licenses'],true)) { http_response_code(400); exit('Choose a valid start date and end date. The start date must not be after the end date.'); }
$db=db();
$sql='WHERE e.created_at >= ? AND e.created_at < ? AND COALESCE(a.deleted_at,s.deleted_at,l.deleted_at) IS NULL AND e.event_type <> ?';
$zone=new DateTimeZone('Asia/Manila');$utc=new DateTimeZone('UTC');$from=(new DateTimeImmutable($start.' 00:00:00',$zone))->setTimezone($utc);$until=(new DateTimeImmutable($end.' 00:00:00',$zone))->modify('+1 day')->setTimezone($utc);$params=[$from->format('Y-m-d H:i:s'),$until->format('Y-m-d H:i:s'),'Deleted'];
if($kind!=='all')$sql.=' AND e.'.EVENT_LINKS[$kind].' IS NOT NULL';$sql.=' ORDER BY e.created_at DESC,e.id DESC';
audit('Activity report exported',"$kind $start to $end");
// Rows are sent one at a time, because years of history do not fit in memory. Nothing else can be asked of the database meanwhile.
$db->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY,false);
$rows=findEvents($db,$sql,$params);
header('Content-Type: text/csv; charset=UTF-8');header('Content-Disposition: attachment; filename="activity-report-'.$start.'-to-'.$end.'.csv"');
$out=fopen('php://output','w');fwrite($out,"\xEF\xBB\xBF");
fputcsv($out,['Timestamp (Philippine time)','Register','Record','ID / SKU','Activity','Details','By'],escape:'');
foreach($rows as $row)fputcsv($out,array_map('csvSafe',[(new DateTimeImmutable($row['created_at'],$utc))->setTimezone($zone)->format('Y-m-d H:i:s'),$row['kind'],$row['name'],$row['kind']==='licenses'?'':$row['ref'],$row['type'],$row['detail'],$row['actor']]),escape:'');fclose($out);
