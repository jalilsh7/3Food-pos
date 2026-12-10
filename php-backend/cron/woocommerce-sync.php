<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
date_default_timezone_set('UTC');
require_once dirname(__DIR__) . '/private/api-bootstrap.php';
$configPath=dirname(__DIR__) . '/private/config.php';
if(!is_file($configPath)){fwrite(STDERR,"PersiaCoder POS: private/config.php not found\n");exit(2);}
$config=require $configPath;
if(!is_array($config)||strlen((string)($config['app_key']??''))<32){fwrite(STDERR,"PersiaCoder POS: invalid application configuration\n");exit(2);}
$pdo=db($config);
require_once dirname(__DIR__) . '/private/services/woocommerce-sync.php';
$lockPath=sys_get_temp_dir().'/3food-woocommerce-sync-'.substr(hash('sha256',(string)$config['app_key']),0,16).'.lock';
$lock=fopen($lockPath,'c');
if(!$lock||!flock($lock,LOCK_EX|LOCK_NB)){fwrite(STDOUT,"PersiaCoder POS: another sync is running; skipped\n");exit(0);}
$readMeta=static function(PDO $pdo,string $id):array{$s=$pdo->prepare("SELECT payload FROM pos_records WHERE resource='system_meta' AND id=? LIMIT 1");$s->execute([$id]);$v=$s->fetchColumn();$d=is_string($v)?json_decode($v,true):null;return is_array($d)?$d:[];};
$saveMeta=static function(PDO $pdo,string $id,array $data):void{$p=json_encode($data,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);$s=$pdo->prepare("INSERT INTO pos_records (id,resource,payload,updated_by) VALUES (?,'system_meta',?,0) ON DUPLICATE KEY UPDATE payload=VALUES(payload),updated_by=0");$s->execute([$id,$p]);};
try {
 $settings=$readMeta($pdo,'woocommerce_sync_settings');
 if(empty($settings['autoEnabled'])){fwrite(STDOUT,"PersiaCoder POS: automatic sync is disabled\n");exit(0);}
 $interval=max(15,min(1440,(int)($settings['intervalMinutes']??60)));
 $status=$readMeta($pdo,'woocommerce_sync_status');$last=strtotime((string)($status['lastRunAt']??''))?:0;
 if($last>0&&(time()-$last)<$interval*60){fwrite(STDOUT,"PersiaCoder POS: next run is not due\n");exit(0);}
 $actorId=(int)$pdo->query("SELECT id FROM app_users WHERE role='manager' AND is_active=1 ORDER BY id ASC LIMIT 1")->fetchColumn();
 if($actorId<1){fwrite(STDERR,"PersiaCoder POS: no active manager account found\n");exit(2);}
 $started=gmdate('c');
 try{$result=threefood_wc_sync_run($pdo,$config,$actorId);$status=['state'=>'success','lastRunAt'=>gmdate('c'),'startedAt'=>$started,'message'=>'همگام‌سازی خودکار با موفقیت انجام شد.','result'=>$result];$saveMeta($pdo,'woocommerce_sync_status',$status);fwrite(STDOUT,"PersiaCoder POS: sync completed; pushed=".(int)($result['updated']??0).", pulled=".(int)($result['pulled']??0).", conflicts=".(int)($result['conflicts']??0)."\n");}
 catch(Throwable $e){$status=['state'=>'failed','lastRunAt'=>gmdate('c'),'startedAt'=>$started,'message'=>'همگام‌سازی انجام نشد؛ اتصال و دسترسی API را بررسی کنید.','error'=>substr($e->getMessage(),0,500)];$saveMeta($pdo,'woocommerce_sync_status',$status);error_log('[PersiaCoder POS] Scheduled WooCommerce sync failed: '.$e->getMessage());fwrite(STDERR,"PersiaCoder POS: sync failed\n");exit(1);}
} finally {flock($lock,LOCK_UN);fclose($lock);}
