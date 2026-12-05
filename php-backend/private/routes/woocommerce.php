<?php
// WooCommerce connector. Credentials are encrypted at rest and never returned.
function threefood_wc_read(PDO $pdo, string $appKey): array {
    $raw = $pdo->query("SELECT payload FROM pos_records WHERE resource='system_meta' AND id='woocommerce_config' LIMIT 1")->fetchColumn();
    $stored = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($stored) || ($stored['version'] ?? 0) !== 1 || !function_exists('openssl_decrypt')) return [];
    $plain = openssl_decrypt(base64_decode((string)($stored['ciphertext'] ?? ''), true) ?: '', 'aes-256-gcm', hash('sha256', $appKey, true), OPENSSL_RAW_DATA, base64_decode((string)($stored['iv'] ?? ''), true) ?: '', base64_decode((string)($stored['tag'] ?? ''), true) ?: '', '3food-woocommerce-v1');
    $data = is_string($plain) ? json_decode($plain, true) : null;
    return is_array($data) ? $data : [];
}
function threefood_wc_save(PDO $pdo, array $data, string $appKey, int $actorId): void {
    if (!function_exists('openssl_encrypt')) throw new RuntimeException('woocommerce_encryption_unavailable');
    $iv = random_bytes(12); $tag = '';
    $cipher = openssl_encrypt(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), 'aes-256-gcm', hash('sha256', $appKey, true), OPENSSL_RAW_DATA, $iv, $tag, '3food-woocommerce-v1');
    if (!is_string($cipher)) throw new RuntimeException('woocommerce_encryption_failed');
    $payload = json_encode(['version'=>1,'iv'=>base64_encode($iv),'tag'=>base64_encode($tag),'ciphertext'=>base64_encode($cipher)], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $stmt = $pdo->prepare("INSERT INTO pos_records (id,resource,payload,updated_by) VALUES ('woocommerce_config','system_meta',?,?) ON DUPLICATE KEY UPDATE payload=VALUES(payload),updated_by=VALUES(updated_by)");
    $stmt->execute([$payload,$actorId]);
}
function threefood_wc_request(array $cfg, string $method, string $endpoint, ?array $body = null): array {
    if (!function_exists('curl_init')) throw new RuntimeException('cURL روی هاست فعال نیست');
    $url = rtrim((string)$cfg['url'],'/') . '/wp-json/wc/v3/' . ltrim($endpoint,'/');
    $ch = curl_init($url);
    $headers = ['Accept: application/json'];
    $payload = $body === null ? null : json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    if ($payload !== null) $headers[] = 'Content-Type: application/json';
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER=>true,CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_HTTPHEADER=>$headers,CURLOPT_USERPWD=>(string)$cfg['key'].':'.(string)$cfg['secret'],CURLOPT_HTTPAUTH=>CURLAUTH_BASIC,CURLOPT_CONNECTTIMEOUT=>10,CURLOPT_TIMEOUT=>35,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2]);
    if ($payload !== null) curl_setopt($ch,CURLOPT_POSTFIELDS,$payload);
    $raw = curl_exec($ch); $status = (int)curl_getinfo($ch,CURLINFO_HTTP_CODE); $error = curl_error($ch); curl_close($ch);
    if (!is_string($raw) || $status < 200 || $status >= 300) throw new RuntimeException('WooCommerce پاسخ معتبر نداد (HTTP '.$status.'). '.substr((string)$error,0,180));
    $decoded = json_decode($raw,true);
    if (!is_array($decoded)) throw new RuntimeException('پاسخ WooCommerce قابل خواندن نیست');
    return $decoded;
}
if ($path === '/woocommerce/settings' && $method === 'GET') {
    require_role($pdo,['manager']);
    $cfg = threefood_wc_read($pdo,(string)$config['app_key']);
    json_response(['ok'=>true,'connected'=>!empty($cfg['url']) && !empty($cfg['key']) && !empty($cfg['secret']),'url'=>(string)($cfg['url']??''),'hasCredentials'=>!empty($cfg['key'])&&!empty($cfg['secret'])]);
}
if ($path === '/woocommerce/settings' && $method === 'POST') {
    $actor = require_role($pdo,['manager']); require_csrf(); $body=request_json();
    $url=rtrim(trim((string)($body['url']??'')),'/');
    $key=trim((string)($body['consumerKey']??'')); $secret=trim((string)($body['consumerSecret']??''));
    if (!filter_var($url,FILTER_VALIDATE_URL) || strtolower((string)parse_url($url,PHP_URL_SCHEME))!=='https' || parse_url($url,PHP_URL_USER)!==null || parse_url($url,PHP_URL_QUERY)!==null || parse_url($url,PHP_URL_FRAGMENT)!==null || strlen($url)>300 || !preg_match('/^ck_[A-Za-z0-9]{20,}$/D',$key) || !preg_match('/^cs_[A-Za-z0-9]{20,}$/D',$secret)) json_response(['ok'=>false,'error'=>'invalid_woocommerce_credentials','message'=>'آدرس HTTPS و کلیدهای معتبر WooCommerce را وارد کنید'],422);
    try { threefood_wc_save($pdo,['url'=>$url,'key'=>$key,'secret'=>$secret],(string)$config['app_key'],(int)$actor['id']); audit($pdo,(int)$actor['id'],'woocommerce_credentials_saved','integration','woocommerce',[]); json_response(['ok'=>true,'saved'=>true]); }
    catch(Throwable $e){ error_log('[3Food POS] WooCommerce credential save failed: '.$e->getMessage()); json_response(['ok'=>false,'error'=>'woocommerce_save_failed','message'=>'ذخیره اتصال ووکامرس انجام نشد'],500); }
}
if ($path === '/woocommerce/sync' && $method === 'POST') {
    $actor=require_role($pdo,['manager']); require_csrf();
    $cfg=threefood_wc_read($pdo,(string)$config['app_key']);
    if (empty($cfg['url'])||empty($cfg['key'])||empty($cfg['secret'])) json_response(['ok'=>false,'error'=>'woocommerce_not_configured','message'=>'ابتدا اتصال ووکامرس را ذخیره کنید'],409);
    try {
        $productsStmt=$pdo->query("SELECT id,payload FROM pos_records WHERE resource='products' ORDER BY created_at ASC");
        $local=[]; foreach($productsStmt->fetchAll() as $row){$p=json_decode((string)$row['payload'],true);if(is_array($p))$local[(string)$row['id']]=$p;}
        $created=0;$updated=0;$imported=0;$errors=0;
        // POS is authoritative for stock and for already-linked products. New WooCommerce products are imported once.
        foreach($local as $id=>$p){
            $stock=max(0,(int)($p['stock']??0));
            $payload=['name'=>(string)($p['name']??''),'type'=>'simple','regular_price'=>(string)max(0,(int)($p['price']??0)),'manage_stock'=>true,'stock_quantity'=>$stock,'status'=>!empty($p['active'])?'publish':'draft','meta_data'=>[['key'=>'_3food_pos_product_id','value'=>$id]]];
            $wcId=(int)($p['woocommerceId']??0);
            if($wcId>0){$result=threefood_wc_request($cfg,'PUT','products/'.$wcId,$payload);$updated++;}
            else {$result=threefood_wc_request($cfg,'POST','products',$payload);$wcId=(int)($result['id']??0);if($wcId<1)throw new RuntimeException('شناسه محصول ساخته‌شده از ووکامرس دریافت نشد');$created++;}
            $p['woocommerceId']=$wcId;
            $save=$pdo->prepare("UPDATE pos_records SET payload=?,updated_by=? WHERE resource='products' AND id=?");
            $save->execute([json_encode($p,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),(int)$actor['id'],$id]);
        }
        // Pull products created on the website. WooCommerce stock is intentionally ignored.
        for($page=1;$page<=10;$page++){
            $remote=threefood_wc_request($cfg,'GET','products?per_page=100&page='.$page);
            if(!$remote)break;
            foreach($remote as $w){
                if(!is_array($w)||empty($w['id']))continue;
                $linked='';foreach(($w['meta_data']??[]) as $meta){if(is_array($meta)&&($meta['key']??'')==='_3food_pos_product_id'){$linked=(string)($meta['value']??'');break;}}
                if($linked!=='' && isset($local[$linked]))continue;
                $wcId=(int)$w['id'];$id='wc_'.$wcId;
                if(isset($local[$id]))continue;
                $priceRaw=$w['regular_price']??$w['price']??'0';$price=is_numeric($priceRaw)?(int)round((float)$priceRaw):0;
                $new=['id'=>$id,'name'=>substr(trim((string)($w['name']??'محصول سایت')),0,160),'categoryId'=>'','price'=>max(0,$price),'cost'=>0,'stock'=>0,'options'=>[],'recipe'=>[],'active'=>($w['status']??'publish')==='publish','woocommerceId'=>$wcId];
                $insert=$pdo->prepare("INSERT IGNORE INTO pos_records (id,resource,payload,updated_by) VALUES (?,'products',?,?)");
                $insert->execute([$id,json_encode($new,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),(int)$actor['id']]);
                if($insert->rowCount()>0){$imported++;$local[$id]=$new;}
            }
            if(count($remote)<100)break;
        }
        audit($pdo,(int)$actor['id'],'woocommerce_products_synced','integration','woocommerce',['created'=>$created,'updated'=>$updated,'imported'=>$imported]);
        json_response(['ok'=>true,'created'=>$created,'updated'=>$updated,'imported'=>$imported,'stockSource'=>'pos']);
    } catch(Throwable $e){error_log('[3Food POS] WooCommerce sync failed: '.$e->getMessage());json_response(['ok'=>false,'error'=>'woocommerce_sync_failed','message'=>$e->getMessage()],502);}
}
