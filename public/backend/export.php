<?php
require __DIR__ . "/../../authentication/guard.php";
require_once __DIR__ . "/../../backend/records.php";
$kind=$_GET['kind']??'';
$fields=FIELDS;
if(!is_string($kind)||!isset($fields[$kind])){http_response_code(400);exit('Invalid register.');}
$db=db();
$start=$_GET['start']??'';$end=$_GET['end']??'';$params=[];$where='r.deleted_at IS NULL';
if($start!=='' || $end!==''){$zone=new DateTimeZone('Asia/Manila');$utc=new DateTimeZone('UTC');if(!validDate($start)||!validDate($end)||$start>$end){http_response_code(400);exit('Choose a valid date range.');}$from=(new DateTimeImmutable($start.' 00:00:00',$zone))->setTimezone($utc);$until=(new DateTimeImmutable($end.' 00:00:00',$zone))->modify('+1 day')->setTimezone($utc);$where.=' AND r.created_at >= ? AND r.created_at < ?';$params[]=$from->format('Y-m-d H:i:s');$params[]=$until->format('Y-m-d H:i:s');}
$rows=loadRecords($db,$kind,$where,$params);
audit('Register exported',$kind.($start!==''?" $start to $end":' (all)'));
header('Content-Type: text/csv; charset=UTF-8');header('Content-Disposition: attachment; filename="'.$kind.'-register.csv"');
$out=fopen('php://output','w');fwrite($out,"\xEF\xBB\xBF");fputcsv($out,array_merge(['Date added (Philippine time)'],array_values($fields[$kind])),escape:'');
function csvSafe($value){$value=(string)$value;return preg_match('/^[\s\x00-\x1f]*[=+\-@]/u',$value)?"'".$value:$value;}
foreach($rows as $row){$d=$row['data'];$values=[(new DateTimeImmutable($row['created_at'],new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Asia/Manila'))->format('Y-m-d H:i:s')];foreach($fields[$kind] as $key=>$label)$values[]=csvSafe($d[$key]??'');fputcsv($out,$values,escape:'');}fclose($out);
