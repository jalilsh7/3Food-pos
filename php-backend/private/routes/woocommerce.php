<?php
require_once dirname(__DIR__) . '/services/woocommerce-client.php';
require_once dirname(__DIR__) . '/services/woocommerce-sync.php';

// WooCommerce API route handlers.
if ($path === '/woocommerce/settings' && $method === 'GET') {
    require_role($pdo,['manager']);
    $cfg=threefood_wc_read($pdo,(string)$config['app_key']);
    $configured=!empty($cfg['url'])&&!empty($cfg['key'])&&!empty($cfg['secret']);
    $status=threefood_wc_connection_status_read($pdo);
    json_response(['ok'=>true,'connected'=>$configured&&(($status['state']??'')==='connected'),'configured'=>$configured,'url'=>(string)($cfg['url']??''),'hasCredentials'=>$configured,'connectionState'=>$configured?($status['state']??'unchecked'):'not_configured','lastCheckedAt'=>$status['checkedAt']??null,'connectionMessage'=>$status['message']??null]);
}
if ($path === '/woocommerce/check-connection' && $method === 'POST') {
    $actor=require_role($pdo,['manager']); require_csrf();
    $cfg=threefood_wc_read($pdo,(string)$config['app_key']);
    if(empty($cfg['url'])||empty($cfg['key'])||empty($cfg['secret'])) json_response(['ok'=>false,'error'=>'woocommerce_not_configured','message'=>'ابتدا آدرس و کلیدهای اتصال را ذخیره کنید'],409);
    $checkedAt=gmdate('c');
    try {
        threefood_wc_request($cfg,'GET','products?per_page=1');
        $status=['state'=>'connected','checkedAt'=>$checkedAt,'message'=>'ارتباط و دسترسی REST API تأیید شد.'];
        threefood_wc_connection_status_save($pdo,$status,(int)$actor['id']);
        audit($pdo,(int)$actor['id'],'woocommerce_connection_verified','integration','woocommerce',[]);
        json_response(['ok'=>true,'connected'=>true,'connectionState'=>'connected','lastCheckedAt'=>$checkedAt,'message'=>$status['message']]);
    } catch(Throwable $e) {
        $raw=$e->getMessage();
        $auth=(strpos($raw,'HTTP 401')!==false||strpos($raw,'HTTP 403')!==false);
        $state=$auth?'auth_failed':'temporarily_unavailable';
        $message=$auth?'کلیدها یا مجوز دسترسی ووکامرس معتبر نیستند.':'فعلاً سایت یا REST API پاسخ‌گو نیست؛ بعداً دوباره تلاش کنید.';
        threefood_wc_connection_status_save($pdo,['state'=>$state,'checkedAt'=>$checkedAt,'message'=>$message],(int)$actor['id']);
        json_response(['ok'=>true,'connected'=>false,'connectionState'=>$state,'lastCheckedAt'=>$checkedAt,'message'=>$message]);
    }
}
if ($path === '/woocommerce/settings' && $method === 'POST') {
    $actor = require_role($pdo,['manager']); require_csrf(); $body=request_json();
    $url=rtrim(trim((string)($body['url']??'')),'/');
    $key=trim((string)($body['consumerKey']??'')); $secret=trim((string)($body['consumerSecret']??''));
    if (!filter_var($url,FILTER_VALIDATE_URL) || strtolower((string)parse_url($url,PHP_URL_SCHEME))!=='https' || parse_url($url,PHP_URL_USER)!==null || parse_url($url,PHP_URL_QUERY)!==null || parse_url($url,PHP_URL_FRAGMENT)!==null || strlen($url)>300 || !preg_match('/^ck_[A-Za-z0-9]{20,}$/D',$key) || !preg_match('/^cs_[A-Za-z0-9]{20,}$/D',$secret)) json_response(['ok'=>false,'error'=>'invalid_woocommerce_credentials','message'=>'آدرس HTTPS و کلیدهای معتبر WooCommerce را وارد کنید'],422);
    try { threefood_wc_save($pdo,['url'=>$url,'key'=>$key,'secret'=>$secret],(string)$config['app_key'],(int)$actor['id']); threefood_wc_connection_status_save($pdo,['state'=>'unchecked','checkedAt'=>null,'message'=>'اطلاعات اتصال تغییر کرده؛ بررسی مجدد لازم است.'],(int)$actor['id']); audit($pdo,(int)$actor['id'],'woocommerce_credentials_saved','integration','woocommerce',[]); json_response(['ok'=>true,'saved'=>true]); }
    catch(Throwable $e){ error_log('[3Food POS] WooCommerce credential save failed: '.$e->getMessage()); json_response(['ok'=>false,'error'=>'woocommerce_save_failed','message'=>'ذخیره اتصال ووکامرس انجام نشد'],500); }
}


// Persist WooCommerce synchronization preferences in existing system_meta storage.
if ($path === '/woocommerce/sync-settings' && $method === 'GET') {
    require_role($pdo,['manager']);
    $raw=$pdo->query("SELECT payload FROM pos_records WHERE resource='system_meta' AND id='woocommerce_sync_settings' LIMIT 1")->fetchColumn();
    $settings=is_string($raw)?json_decode($raw,true):[];
    if(!is_array($settings))$settings=[];
    json_response(['ok'=>true,'settings'=>[
        'direction'=>in_array(($settings['direction']??'both'),['woo_to_pos','pos_to_woo','both'],true)?$settings['direction']:'both',
        'autoEnabled'=>(bool)($settings['autoEnabled']??false),
        'intervalMinutes'=>max(15,min(1440,(int)($settings['intervalMinutes']??60))),
        'syncFields'=>array_values(array_intersect((array)($settings['syncFields']??['name','price']),['name','price','sku','description','image','categories']))
    ]]);
}
if ($path === '/woocommerce/sync-settings' && $method === 'POST') {
    $actor=require_role($pdo,['manager']); require_csrf(); $body=request_json();
    $direction=(string)($body['direction']??'both');
    $interval=max(15,min(1440,(int)($body['intervalMinutes']??60)));
    $allowed=['name','price','sku','description','image','categories'];
    $fields=array_values(array_unique(array_intersect((array)($body['syncFields']??[]),$allowed)));
    if(!in_array($direction,['woo_to_pos','pos_to_woo','both'],true)||!$fields)
        json_response(['ok'=>false,'error'=>'invalid_sync_settings','message'=>'تنظیمات همگام‌سازی معتبر نیست'],422);
    $settings=['direction'=>$direction,'autoEnabled'=>!empty($body['autoEnabled']),'intervalMinutes'=>$interval,'syncFields'=>$fields,'updatedAt'=>gmdate('c')];
    $payload=json_encode($settings,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
    $stmt=$pdo->prepare("INSERT INTO pos_records (id,resource,payload,updated_by) VALUES ('woocommerce_sync_settings','system_meta',?,?) ON DUPLICATE KEY UPDATE payload=VALUES(payload),updated_by=VALUES(updated_by)");
    $stmt->execute([$payload,(int)$actor['id']]);
    audit($pdo,(int)$actor['id'],'woocommerce_sync_settings_saved','integration','woocommerce',['direction'=>$direction,'autoEnabled'=>$settings['autoEnabled'],'intervalMinutes'=>$interval]);
    json_response(['ok'=>true,'settings'=>$settings,'note'=>'برای اجرای خودکار، Cron هاست باید به اسکریپت زمان‌بندی ووکامرس متصل شود.']);
}

if ($path === '/woocommerce/sync-status' && $method === 'GET') {
    require_role($pdo,['manager']);
    $raw=$pdo->query("SELECT payload FROM pos_records WHERE resource='system_meta' AND id='woocommerce_sync_status' LIMIT 1")->fetchColumn();
    $status=is_string($raw)?json_decode($raw,true):null;
    json_response(['ok'=>true,'status'=>is_array($status)?$status:null]);
}

// Product catalog and explicit POS-to-WooCommerce links.
if ($path === '/woocommerce/catalog' && $method === 'GET') {
    require_role($pdo,['manager']);
    $cfg=threefood_wc_read($pdo,(string)$config['app_key']);
    if(empty($cfg['url'])||empty($cfg['key'])||empty($cfg['secret'])) json_response(['ok'=>false,'error'=>'woocommerce_not_configured','message'=>'ابتدا اتصال ووکامرس را ذخیره کنید'],409);
    try {
        $items=[];
        for($page=1;$page<=10;$page++){
            $batch=threefood_wc_request($cfg,'GET','products?per_page=100&page='.$page);
            if(!$batch) break;
            foreach($batch as $product){
                if(!is_array($product)||empty($product['id'])) continue;
                $entry=['id'=>(int)$product['id'],'name'=>(string)($product['name']??''),'sku'=>(string)($product['sku']??''),'type'=>(string)($product['type']??'simple'),'price'=>(string)($product['regular_price']??$product['price']??''),'variations'=>[]];
                if($entry['type']==='variable'){
                    for($variationPage=1;$variationPage<=10;$variationPage++){
                        $vars=threefood_wc_request($cfg,'GET','products/'.(int)$product['id'].'/variations?per_page=100&page='.$variationPage);
                        foreach($vars as $variation){
                            if(!is_array($variation)||empty($variation['id'])) continue;
                            $attributes=[];
                            foreach(($variation['attributes']??[]) as $attribute){
                                if(is_array($attribute)&&trim((string)($attribute['option']??''))!=='') $attributes[]=trim((string)$attribute['option']);
                            }
                            $entry['variations'][]=['id'=>(int)$variation['id'],'name'=>$attributes?implode(' / ',$attributes):'متغیر','sku'=>(string)($variation['sku']??''),'price'=>(string)($variation['regular_price']??$variation['price']??'')];
                        }
                        if(count($vars)<100) break;
                    }
                }
                $items[]=$entry;
            }
            if(count($batch)<100) break;
        }
        $local=[];
        $stmt=$pdo->query("SELECT id,payload FROM pos_records WHERE resource='products' ORDER BY created_at ASC");
        foreach($stmt->fetchAll() as $row){$p=json_decode((string)$row['payload'],true);if(is_array($p))$local[]=['id'=>(string)$row['id'],'name'=>(string)($p['name']??''),'sku'=>(string)($p['sku']??''),'price'=>(int)($p['price']??0)];}
        json_response(['ok'=>true,'woocommerce'=>$items,'pos'=>$local,'links'=>threefood_wc_links_read($pdo)]);
    } catch(Throwable $e){threefood_wc_connection_status_auth_failure($pdo,$e,0);error_log('[3Food POS] WooCommerce catalog failed: '.$e->getMessage());json_response(['ok'=>false,'error'=>'woocommerce_catalog_failed','message'=>'دریافت فهرست محصولات سایت انجام نشد'],502);}
}
if ($path === '/woocommerce/links' && $method === 'GET') {
    require_role($pdo,['manager']);
    json_response(['ok'=>true,'links'=>threefood_wc_links_read($pdo)]);
}
if ($path === '/woocommerce/links' && $method === 'POST') {
    $actor=require_role($pdo,['manager']); require_csrf(); $body=request_json();
    $wcProductId=(int)($body['woocommerceProductId']??0);
    $wcVariationId=(int)($body['woocommerceVariationId']??0);
    $posProductId=trim((string)($body['posProductId']??''));
    if($wcProductId<1||$posProductId===''||strlen($posProductId)>100) json_response(['ok'=>false,'error'=>'invalid_product_link','message'=>'محصول سایت و صندوق را انتخاب کنید'],422);
    try {
        $cfg=threefood_wc_read($pdo,(string)$config['app_key']);
        if(empty($cfg['url'])||empty($cfg['key'])||empty($cfg['secret'])) json_response(['ok'=>false,'error'=>'woocommerce_not_configured','message'=>'ابتدا اتصال ووکامرس را ذخیره کنید'],409);
        $endpoint=$wcVariationId>0?'products/'.$wcProductId.'/variations/'.$wcVariationId:'products/'.$wcProductId;
        // Keep remote I/O outside the database transaction.
        $remote=threefood_wc_request($cfg,'GET',$endpoint);
        $remotePrice=$remote['regular_price']??$remote['price']??'';
        $pdo->beginTransaction();
        try {
            $meta=$pdo->prepare("SELECT payload FROM pos_records WHERE resource='system_meta' AND id='woocommerce_product_links' FOR UPDATE");
            $meta->execute(); $rawLinks=$meta->fetchColumn();
            $links=is_string($rawLinks)?json_decode($rawLinks,true):[];
            if(!is_array($links))$links=[];
            $productStmt=$pdo->prepare("SELECT payload FROM pos_records WHERE resource='products' AND id=? FOR UPDATE");
            $productStmt->execute([$posProductId]); $payload=$productStmt->fetchColumn();
            $product=is_string($payload)?json_decode($payload,true):null;
            if(!is_array($product)) throw new DomainException('pos_product_not_found');
            $key=$wcProductId.':'.$wcVariationId;
            foreach($links as $existingKey=>$existingLink){
                if(($existingLink['posProductId']??'')===$posProductId && $existingKey!==$key)
                    throw new DomainException('pos_product_already_linked');
            }
            $previous=$links[$key]??null;
            if(is_array($previous)&&($previous['posProductId']??'')!==$posProductId){
                $oldId=(string)$previous['posProductId'];
                $stillLinked=false;
                foreach($links as $otherKey=>$otherLink){
                    if($otherKey!==$key&&($otherLink['posProductId']??'')===$oldId&&(int)($otherLink['woocommerceVariationId']??0)===0){$stillLinked=true;break;}
                }
                if(!$stillLinked){
                    $oldStmt=$pdo->prepare("SELECT payload FROM pos_records WHERE resource='products' AND id=? FOR UPDATE");
                    $oldStmt->execute([$oldId]); $oldRaw=$oldStmt->fetchColumn();
                    $oldProduct=is_string($oldRaw)?json_decode($oldRaw,true):null;
                    if(is_array($oldProduct)&&((int)($oldProduct['woocommerceId']??0)===$wcProductId)){
                        unset($oldProduct['woocommerceId']);
                        $oldSave=$pdo->prepare("UPDATE pos_records SET payload=?,updated_by=? WHERE resource='products' AND id=?");
                        $oldSave->execute([json_encode($oldProduct,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),(int)$actor['id'],$oldId]);
                    }
                }
            }
            $links[$key]=[
                'woocommerceProductId'=>$wcProductId,'woocommerceVariationId'=>$wcVariationId,
                'posProductId'=>$posProductId,'updatedAt'=>gmdate('c'),
                'baseline'=>['name'=>(string)($product['name']??''),'price'=>(string)($product['price']??0),'wooName'=>(string)($remote['name']??''),'wooPrice'=>(string)$remotePrice],
                'conflicts'=>[]
            ];
            if($wcVariationId===0)$product['woocommerceId']=$wcProductId;
            $save=$pdo->prepare("UPDATE pos_records SET payload=?,updated_by=? WHERE resource='products' AND id=?");
            $save->execute([json_encode($product,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),(int)$actor['id'],$posProductId]);
            threefood_wc_links_save($pdo,$links,(int)$actor['id']);
            $pdo->commit();
        } catch(Throwable $writeError) {
            if($pdo->inTransaction())$pdo->rollBack();
            if($writeError instanceof DomainException && $writeError->getMessage()==='pos_product_not_found')
                json_response(['ok'=>false,'error'=>'pos_product_not_found','message'=>'محصول انتخاب‌شده در صندوق پیدا نشد'],404);
            if($writeError instanceof DomainException && $writeError->getMessage()==='pos_product_already_linked')
                json_response(['ok'=>false,'error'=>'pos_product_already_linked','message'=>'این محصول صندوق قبلاً به محصول دیگری متصل شده است'],409);
            throw $writeError;
        }
        audit($pdo,(int)$actor['id'],'woocommerce_product_linked','integration','woocommerce',['woocommerce_product_id'=>$wcProductId,'woocommerce_variation_id'=>$wcVariationId,'pos_product_id'=>$posProductId]);
        json_response(['ok'=>true,'link'=>$links[$key]]);
    } catch(Throwable $e) {
        threefood_wc_connection_status_auth_failure($pdo,$e,0);
        error_log('[3Food POS] WooCommerce product link failed: '.$e->getMessage());
        json_response(['ok'=>false,'error'=>'woocommerce_link_baseline_failed','message'=>'اتصال محصول انجام نشد؛ اطلاعات سایت و صندوق را بررسی کنید'],502);
    }
}

if ($path === '/woocommerce/conflicts' && $method === 'POST') {
    $actor=require_role($pdo,['manager']); require_csrf(); $body=request_json();
    $key=trim((string)($body['linkKey']??'')); $field=(string)($body['field']??''); $choice=(string)($body['choice']??'');
    if($key===''||!in_array($field,['name','price'],true)||!in_array($choice,['pos','woocommerce'],true)) json_response(['ok'=>false,'error'=>'invalid_conflict_resolution','message'=>'انتخاب تعارض معتبر نیست'],422);
    try {
        // Read a fresh conflict snapshot. Network requests remain outside DB transactions.
        $links=threefood_wc_links_read($pdo); $link=$links[$key]??null;
        $conflict=is_array($link)?($link['conflicts'][$field]??null):null;
        if(!is_array($link)||!is_array($conflict)) json_response(['ok'=>false,'error'=>'conflict_not_found','message'=>'تعارض موردنظر پیدا نشد'],404);
        $id=(string)($link['posProductId']??''); $wcId=(int)($link['woocommerceProductId']??0); $variationId=(int)($link['woocommerceVariationId']??0);
        if($id===''||$wcId<1) json_response(['ok'=>false,'error'=>'linked_product_not_found','message'=>'محصول متصل پیدا نشد'],404);
        if($field==='name'&&$variationId>0) json_response(['ok'=>false,'error'=>'variation_name_not_editable','message'=>'نام متغیر از ویژگی‌های ووکامرس ساخته می‌شود؛ فقط قیمت قابل حل است'],422);
        $value=(string)($conflict[$choice]??'');
        if($field==='price'&&!is_numeric($value)) json_response(['ok'=>false,'error'=>'invalid_conflict_value','message'=>'قیمت تعارض معتبر نیست'],422);
        if($field==='price')$value=(string)max(0,(int)round((float)$value));
        $cfg=threefood_wc_read($pdo,(string)$config['app_key']);
        if(empty($cfg['url'])||empty($cfg['key'])||empty($cfg['secret'])) json_response(['ok'=>false,'error'=>'woocommerce_not_configured','message'=>'ابتدا اتصال ووکامرس را ذخیره کنید'],409);
        $remoteEndpoint=$variationId>0?'products/'.$wcId.'/variations/'.$variationId:'products/'.$wcId;
        threefood_wc_request($cfg,'GET',$remoteEndpoint);
        if($choice==='pos'){
            $patch=$field==='name'?['name'=>$value]:['regular_price'=>$value];
            threefood_wc_request($cfg,'PUT',$remoteEndpoint,$patch);
        }
        $pdo->beginTransaction();
        try {
            $meta=$pdo->prepare("SELECT payload FROM pos_records WHERE resource='system_meta' AND id='woocommerce_product_links' FOR UPDATE");
            $meta->execute(); $rawLinks=$meta->fetchColumn();
            $currentLinks=is_string($rawLinks)?json_decode($rawLinks,true):[];
            if(!is_array($currentLinks))$currentLinks=[];
            $currentLink=$currentLinks[$key]??null;
            $currentConflict=is_array($currentLink)?($currentLink['conflicts'][$field]??null):null;
            if(!is_array($currentLink)||!is_array($currentConflict)
                ||(string)($currentConflict['pos']??'')!==(string)($conflict['pos']??'')
                ||(string)($currentConflict['woocommerce']??'')!==(string)($conflict['woocommerce']??'')){
                throw new DomainException('conflict_changed');
            }
            $productStmt=$pdo->prepare("SELECT payload FROM pos_records WHERE resource='products' AND id=? FOR UPDATE");
            $productStmt->execute([$id]); $rawProduct=$productStmt->fetchColumn();
            $product=is_string($rawProduct)?json_decode($rawProduct,true):null;
            if(!is_array($product))throw new DomainException('linked_product_not_found');
            if($choice==='woocommerce'){
                if($field==='name')$product['name']=$value;
                else $product['price']=(int)$value;
                $save=$pdo->prepare("UPDATE pos_records SET payload=?,updated_by=? WHERE resource='products' AND id=?");
                $save->execute([json_encode($product,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),(int)$actor['id'],$id]);
            }
            if($field==='name'){
                $currentLink['baseline']['name']=$value; $currentLink['baseline']['wooName']=$value;
            } else {
                $currentLink['baseline']['price']=$value; $currentLink['baseline']['wooPrice']=$value;
            }
            unset($currentLink['conflicts'][$field]);
            $currentLink['resolvedAt']=gmdate('c');
            $currentLinks[$key]=$currentLink;
            threefood_wc_links_save($pdo,$currentLinks,(int)$actor['id']);
            $pdo->commit();
        } catch(Throwable $writeError) {
            if($pdo->inTransaction())$pdo->rollBack();
            if($writeError instanceof DomainException&&$writeError->getMessage()==='conflict_changed')
                json_response(['ok'=>false,'error'=>'conflict_changed','message'=>'این تعارض هم‌زمان تغییر کرده است؛ فهرست را تازه‌سازی کنید'],409);
            if($writeError instanceof DomainException&&$writeError->getMessage()==='linked_product_not_found')
                json_response(['ok'=>false,'error'=>'linked_product_not_found','message'=>'محصول متصل پیدا نشد'],404);
            throw $writeError;
        }
        audit($pdo,(int)$actor['id'],'woocommerce_conflict_resolved','integration','woocommerce',['link'=>$key,'field'=>$field,'choice'=>$choice]);
        json_response(['ok'=>true,'link'=>$currentLinks[$key]]);
    } catch(Throwable $e) {
        threefood_wc_connection_status_auth_failure($pdo,$e,0);
        error_log('[3Food POS] WooCommerce conflict resolution failed: '.$e->getMessage());
        json_response(['ok'=>false,'error'=>'woocommerce_conflict_resolution_failed','message'=>'حل تعارض ووکامرس انجام نشد؛ اتصال و وضعیت محصول را بررسی کنید'],502);
    }
}


// WooCommerce site analytics: fetch and persist a compact report snapshot in POS.
if ($path === '/woocommerce/reports/sync' && $method === 'POST') {
    $actor=require_role($pdo,['manager']); require_csrf();
    $cfg=threefood_wc_read($pdo,(string)$config['app_key']);
    if(empty($cfg['url'])||empty($cfg['key'])||empty($cfg['secret'])) json_response(['ok'=>false,'error'=>'woocommerce_not_configured','message'=>'اتصال ووکامرس برقرار نیست'],409);
    $from=(string)($_GET['from']??(new DateTimeImmutable('first day of this month',new DateTimeZone('Asia/Tehran')))->format('Y-m-d'));
    $to=(string)($_GET['to']??(new DateTimeImmutable('now',new DateTimeZone('Asia/Tehran')))->format('Y-m-d'));
    if(!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$from)||!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$to)||$to<$from||((strtotime($to)-strtotime($from))/86400)>366) json_response(['ok'=>false,'error'=>'invalid_report_range','message'=>'بازه گزارش حداکثر ۳۶۶ روز است'],422);
    try {
        $orders=[]; $after=$from.'T00:00:00'; $before=$to.'T23:59:59';
        for($page=1;$page<=30;$page++){
            $batch=threefood_wc_request($cfg,'GET','orders?per_page=100&page='.$page.'&after='.rawurlencode($after).'&before='.rawurlencode($before).'&orderby=date&order=asc');
            if(!$batch)break;
            foreach($batch as $o)if(is_array($o)&&!empty($o['id']))$orders[]=$o;
            if(count($batch)<100)break;
        }
        $statusCounts=[];$gross=0;$discounts=0;$shipping=0;$tax=0;$refunds=0;$net=0;$productStats=[];$payments=[];$couponStats=[];$customers=[];$daily=[];$orderCount=0;$cancelled=0;
        foreach($orders as $o){
            $status=(string)($o['status']??'unknown');$statusCounts[$status]=($statusCounts[$status]??0)+1;
            if($status==='cancelled')$cancelled++;
            if(in_array($status,['cancelled','failed','refunded'],true))continue;
            $total=(float)($o['total']??0);$discount=(float)($o['discount_total']??0);$ship=(float)($o['shipping_total']??0);$taxValue=(float)($o['total_tax']??0);
            $refund=(float)($o['total_refunded']??0);
            $gross+=$total+$discount;$discounts+=$discount;$shipping+=$ship;$tax+=$taxValue;$refunds+=$refund;
            $net+=$total-$refund;$orderCount++;
            $method=(string)($o['payment_method_title']??$o['payment_method']??'نامشخص');$payments[$method]=($payments[$method]??0)+$total;
            $date=substr((string)($o['date_created']??''),0,10);if($date!=='')$daily[$date]=($daily[$date]??0)+$total;
            $customerId=(int)($o['customer_id']??0);if($customerId>0)$customers[$customerId]=true;
            foreach(($o['line_items']??[]) as $line){if(!is_array($line))continue;$name=(string)($line['name']??'محصول');$qty=(float)($line['quantity']??0);$rev=(float)($line['total']??0);$productStats[$name]??=['quantity'=>0,'revenue'=>0];$productStats[$name]['quantity']+=$qty;$productStats[$name]['revenue']+=$rev;}
            foreach(($o['coupon_lines']??[]) as $coupon){if(!is_array($coupon))continue;$code=(string)($coupon['code']??'');if($code!=='')$couponStats[$code]=($couponStats[$code]??0)+(float)($coupon['discount']??0);}
        }
        uasort($productStats,static fn($x,$y)=>$y['revenue']<=>$x['revenue']);arsort($payments);arsort($couponStats);ksort($daily);
        $snapshot=['from'=>$from,'to'=>$to,'syncedAt'=>gmdate('c'),'ordersTotal'=>count($orders),'orders'=>$orderCount,'cancelled'=>$cancelled,'gross'=>$gross,'net'=>$net,'discounts'=>$discounts,'shipping'=>$shipping,'tax'=>$tax,'refunds'=>$refunds,'averageOrder'=>$orderCount?(int)round($net/$orderCount):0,'statuses'=>$statusCounts,'payments'=>$payments,'products'=>array_slice(array_map(static fn($n,$v)=>['name'=>$n]+$v,array_keys($productStats),array_values($productStats)),0,100),'coupons'=>$couponStats,'uniqueCustomers'=>count($customers),'daily'=>array_map(static fn($d,$v)=>['date'=>$d,'sales'=>$v],array_keys($daily),array_values($daily))];
        $payload=json_encode($snapshot,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
        $save=$pdo->prepare("INSERT INTO pos_records (id,resource,payload,updated_by) VALUES ('woocommerce_report_snapshot','system_meta',?,?) ON DUPLICATE KEY UPDATE payload=VALUES(payload),updated_by=VALUES(updated_by)");
        $save->execute([$payload,(int)$actor['id']]);
        audit($pdo,(int)$actor['id'],'woocommerce_site_report_synced','integration','woocommerce',['from'=>$from,'to'=>$to,'orders'=>count($orders)]);
        json_response(['ok'=>true,'report'=>$snapshot]);
    } catch(Throwable $e){threefood_wc_connection_status_auth_failure($pdo,$e,0);error_log('[3Food POS] WooCommerce report sync failed: '.$e->getMessage());json_response(['ok'=>false,'error'=>'woocommerce_report_sync_failed','message'=>'دریافت گزارش سایت انجام نشد؛ اتصال و دسترسی REST API را بررسی کنید'],502);}
}
if ($path === '/woocommerce/reports' && $method === 'GET') {
    require_role($pdo,['manager']);
    $cfg=threefood_wc_read($pdo,(string)$config['app_key']);
    if(empty($cfg['url'])||empty($cfg['key'])||empty($cfg['secret']))json_response(['ok'=>false,'error'=>'woocommerce_not_configured','message'=>'اتصال ووکامرس برقرار نیست'],409);
    $raw=$pdo->query("SELECT payload FROM pos_records WHERE resource='system_meta' AND id='woocommerce_report_snapshot' LIMIT 1")->fetchColumn();
    $report=is_string($raw)?json_decode($raw,true):null;
    json_response(['ok'=>true,'report'=>is_array($report)?$report:null]);
}

if ($path === '/woocommerce/sync' && $method === 'POST') {
    $actor=require_role($pdo,['manager']); require_csrf();
    $cfg=threefood_wc_read($pdo,(string)$config['app_key']);
    if(empty($cfg['url'])||empty($cfg['key'])||empty($cfg['secret'])) json_response(['ok'=>false,'error'=>'woocommerce_not_configured','message'=>'ابتدا اتصال ووکامرس را ذخیره کنید'],409);
    try {
        $inventorySettingsRaw=$pdo->query("SELECT payload FROM pos_records WHERE resource='settings' AND id='main' LIMIT 1")->fetchColumn();
        $inventorySettings=is_string($inventorySettingsRaw)?json_decode($inventorySettingsRaw,true):[];
        if(!is_array($inventorySettings))$inventorySettings=[];
        $inventoryMode=in_array(($inventorySettings['inventoryMode']??'deduct'),['deduct','manual','sales_only'],true)?$inventorySettings['inventoryMode']:'deduct';
        // POS is the authoritative inventory source unless inventory is configured as sales-only.
        $syncStockToWooCommerce=$inventoryMode!=='sales_only';
        $stmt=$pdo->query("SELECT id,payload FROM pos_records WHERE resource='products' ORDER BY created_at ASC");
        $local=[]; foreach($stmt->fetchAll() as $row){$p=json_decode((string)$row['payload'],true);if(is_array($p))$local[(string)$row['id']]=$p;}
        $syncSettingsRaw=$pdo->query("SELECT payload FROM pos_records WHERE resource='system_meta' AND id='woocommerce_sync_settings' LIMIT 1")->fetchColumn();
        $syncSettings=is_string($syncSettingsRaw)?json_decode($syncSettingsRaw,true):[];
        if(!is_array($syncSettings))$syncSettings=[];
        $syncDirection=in_array(($syncSettings['direction']??'both'),['woo_to_pos','pos_to_woo','both'],true)?$syncSettings['direction']:'both';
        $allowPush=$syncDirection!=='woo_to_pos'; $allowPull=$syncDirection!=='pos_to_woo';
        $syncFields=array_values(array_intersect((array)($syncSettings['syncFields']??['name','price']),['name','price']));
        if(!$syncFields)$syncFields=['name','price'];
        $links=threefood_wc_links_read($pdo); $updated=0; $pulled=0; $conflictCount=0;
        $write=$pdo->prepare("UPDATE pos_records SET payload=?,updated_by=? WHERE resource='products' AND id=?");
        foreach($links as $key=>&$link){
            $id=(string)($link['posProductId']??''); $wcId=(int)($link['woocommerceProductId']??0); $variationId=(int)($link['woocommerceVariationId']??0);
            if($id===''||$wcId<1||!isset($local[$id])) continue;
            $p=$local[$id]; $endpoint=$variationId>0?'products/'.$wcId.'/variations/'.$variationId:'products/'.$wcId;
            $remote=threefood_wc_request($cfg,'GET',$endpoint);
            $base=is_array($link['baseline']??null)?$link['baseline']:[];
            $remoteName=(string)($remote['name']??'');
            $remotePrice=(string)($remote['regular_price']??$remote['price']??'');
            $posName=(string)($p['name']??''); $posPrice=(string)max(0,(int)($p['price']??0));
            // First sync after a legacy mapping establishes a baseline without overwriting either side.
            if(!array_key_exists('price',$base)||!array_key_exists('name',$base)){
                $link['baseline']=['name'=>$posName,'price'=>$posPrice,'wooName'=>$remoteName,'wooPrice'=>$remotePrice];
                $link['conflicts']=[]; continue;
            }
            $conflicts=is_array($link['conflicts']??null)?$link['conflicts']:[];
            $fields=$variationId>0?array_values(array_intersect(['price'],$syncFields)):(($remote['type']??'')==='simple'?$syncFields:array_values(array_intersect(['name'],$syncFields)));
            $remotePatch=[]; $localChanged=false; $catalogPull=[];
            foreach($fields as $field){
                if(isset($conflicts[$field])){$conflictCount++;continue;}
                $posValue=$field==='name'?$posName:$posPrice;
                $wooValue=$field==='name'?$remoteName:$remotePrice;
                $basePos=(string)$base[$field];
                $baseWoo=(string)($base['woo'.ucfirst($field)]??$base[$field]);
                $posChanged=$posValue!==$basePos;
                $wooChanged=$wooValue!==$baseWoo;
                if($field==='price'){
                    $posChanged=abs((float)$posValue-(float)$basePos)>0.00001;
                    $wooChanged=abs((float)$wooValue-(float)$baseWoo)>0.00001;
                    $same=abs((float)$posValue-(float)$wooValue)<0.00001;
                } else $same=$posValue===$wooValue;
                if($posChanged&&$wooChanged&&!$same){
                    $conflicts[$field]=['pos'=>$posValue,'woocommerce'=>$wooValue,'detectedAt'=>gmdate('c')]; $conflictCount++; continue;
                }
                if($posChanged&&!$wooChanged){
                    if(!$allowPush) continue;
                    if($field==='name')$remotePatch['name']=$posValue; else $remotePatch['regular_price']=$posValue;
                    $base[$field]=$posValue; $base['woo'.ucfirst($field)]=$posValue;
                } elseif($wooChanged&&!$posChanged){
                    if(!$allowPull) continue;
                    if($field==='name'){$p['name']=$wooValue;$posName=$wooValue;$base['name']=$wooValue;$catalogPull['name']=$wooValue;}
                    else {$numeric=is_numeric($wooValue)?(int)round((float)$wooValue):null;if($numeric!==null){$p['price']=max(0,$numeric);$posPrice=(string)$p['price'];$base['price']=$posPrice;$catalogPull['price']=$p['price'];}}
                    $base['woo'.ucfirst($field)]=$wooValue; $localChanged=true;
                } elseif($same){
                    $base[$field]=$posValue; $base['woo'.ucfirst($field)]=$wooValue;
                }
            }
            if($allowPush&&$remotePatch){
                if($variationId===0){
                    if(($remote['type']??'')!=='simple') unset($remotePatch['regular_price']);
                }
                if($remotePatch)threefood_wc_request($cfg,'PUT',$endpoint,$remotePatch);
                foreach($remotePatch as $field=>$value){$f=$field==='regular_price'?'price':'name';$base[$f]=(string)$value;$base['woo'.ucfirst($f)]=(string)$value;}
                $updated++;
            }
            if($allowPull&&$localChanged){
                // WooCommerce may update only catalog fields. Re-read the current POS
                // payload under a row lock so a concurrent sale cannot have its stock
                // overwritten by the stale catalog snapshot loaded at sync start.
                $pdo->beginTransaction();
                try {
                    $currentStmt=$pdo->prepare("SELECT payload FROM pos_records WHERE resource='products' AND id=? FOR UPDATE");
                    $currentStmt->execute([$id]);
                    $currentRaw=$currentStmt->fetchColumn();
                    $currentProduct=is_string($currentRaw)?json_decode($currentRaw,true):null;
                    if(!is_array($currentProduct)) throw new RuntimeException('Linked POS product disappeared during sync');
                    foreach($catalogPull as $field=>$value) $currentProduct[$field]=$value;
                    $write->execute([json_encode($currentProduct,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),(int)$actor['id'],$id]);
                    $pdo->commit();
                    $p=$currentProduct;
                    $local[$id]=$currentProduct;
                    $pulled++;
                } catch(Throwable $syncWriteError) {
                    if($pdo->inTransaction())$pdo->rollBack();
                    throw $syncWriteError;
                }
            }
            $link['baseline']=$base; $link['conflicts']=$conflicts; $link['lastSyncedAt']=gmdate('c');
            // In sales-only mode inventory is intentionally unmanaged; do not overwrite WooCommerce stock.
            if($syncStockToWooCommerce){
                $stock=max(0,(int)($p['stock']??0));
                if($variationId>0)threefood_wc_request($cfg,'PUT',$endpoint,['manage_stock'=>true,'stock_quantity'=>$stock]);
                elseif(($remote['type']??'')==='simple')threefood_wc_request($cfg,'PUT',$endpoint,['manage_stock'=>true,'stock_quantity'=>$stock]);
            }
        }
        unset($link);
        threefood_wc_links_save($pdo,$links,(int)$actor['id']);
        audit($pdo,(int)$actor['id'],'woocommerce_products_synced','integration','woocommerce',['pushed'=>$updated,'pulled'=>$pulled,'conflicts'=>$conflictCount]);
        json_response(['ok'=>true,'created'=>0,'updated'=>$updated,'imported'=>$pulled,'pulled'=>$pulled,'conflicts'=>$conflictCount,'stockSource'=>$syncStockToWooCommerce?'pos':'sales_only']);
    } catch(Throwable $e){
        error_log('[3Food POS] WooCommerce sync failed: '.$e->getMessage());
        json_response(['ok'=>false,'error'=>'woocommerce_sync_failed','message'=>'همگام‌سازی ووکامرس انجام نشد؛ اتصال و دسترسی API را بررسی کنید'],502);
    }
}
