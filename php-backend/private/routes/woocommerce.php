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

// Product catalog and explicit POS-to-WooCommerce links.
function threefood_wc_links_read(PDO $pdo): array {
    $raw=$pdo->query("SELECT payload FROM pos_records WHERE resource='system_meta' AND id='woocommerce_product_links' LIMIT 1")->fetchColumn();
    $data=is_string($raw)?json_decode($raw,true):null;
    return is_array($data)?$data:[];
}
function threefood_wc_links_save(PDO $pdo,array $links,int $actorId): void {
    $payload=json_encode($links,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
    $stmt=$pdo->prepare("INSERT INTO pos_records (id,resource,payload,updated_by) VALUES ('woocommerce_product_links','system_meta',?,?) ON DUPLICATE KEY UPDATE payload=VALUES(payload),updated_by=VALUES(updated_by)");
    $stmt->execute([$payload,$actorId]);
}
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
                    $vars=threefood_wc_request($cfg,'GET','products/'.(int)$product['id'].'/variations?per_page=100');
                    foreach($vars as $variation){
                        if(!is_array($variation)||empty($variation['id'])) continue;
                        $entry['variations'][]=['id'=>(int)$variation['id'],'name'=>(string)($variation['attributes'][0]['option']??'متغیر'),'sku'=>(string)($variation['sku']??''),'price'=>(string)($variation['regular_price']??$variation['price']??'')];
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
    } catch(Throwable $e){error_log('[3Food POS] WooCommerce catalog failed: '.$e->getMessage());json_response(['ok'=>false,'error'=>'woocommerce_catalog_failed','message'=>'دریافت فهرست محصولات سایت انجام نشد'],502);}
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
    $stmt=$pdo->prepare("SELECT payload FROM pos_records WHERE resource='products' AND id=? LIMIT 1");
    $stmt->execute([$posProductId]); $payload=$stmt->fetchColumn();
    if(!is_string($payload)) json_response(['ok'=>false,'error'=>'pos_product_not_found','message'=>'محصول انتخاب‌شده در صندوق پیدا نشد'],404);
    $links=threefood_wc_links_read($pdo);
    $key=$wcProductId.':'.$wcVariationId;
    foreach($links as $existingKey=>$link){if(($link['posProductId']??'')===$posProductId && $existingKey!==$key) json_response(['ok'=>false,'error'=>'pos_product_already_linked','message'=>'این محصول صندوق قبلاً به محصول دیگری متصل شده است'],409);}
    $links[$key]=['woocommerceProductId'=>$wcProductId,'woocommerceVariationId'=>$wcVariationId,'posProductId'=>$posProductId,'updatedAt'=>gmdate('c')];
    threefood_wc_links_save($pdo,$links,(int)$actor['id']);
    $product=json_decode($payload,true); if(!is_array($product)) $product=[];
    if($wcVariationId===0) $product['woocommerceId']=$wcProductId;
    $save=$pdo->prepare("UPDATE pos_records SET payload=?,updated_by=? WHERE resource='products' AND id=?");
    $save->execute([json_encode($product,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),(int)$actor['id'],$posProductId]);
    audit($pdo,(int)$actor['id'],'woocommerce_product_linked','integration','woocommerce',['woocommerce_product_id'=>$wcProductId,'woocommerce_variation_id'=>$wcVariationId,'pos_product_id'=>$posProductId]);
    json_response(['ok'=>true,'link'=>$links[$key]]);
}

if ($path === '/woocommerce/sync' && $method === 'POST') {
    $actor=require_role($pdo,['manager']); require_csrf();
    $cfg=threefood_wc_read($pdo,(string)$config['app_key']);
    if (empty($cfg['url'])||empty($cfg['key'])||empty($cfg['secret'])) json_response(['ok'=>false,'error'=>'woocommerce_not_configured','message'=>'ابتدا اتصال ووکامرس را ذخیره کنید'],409);
    try {
        $productsStmt=$pdo->query("SELECT id,payload FROM pos_records WHERE resource='products' ORDER BY created_at ASC");
        $local=[]; foreach($productsStmt->fetchAll() as $row){$p=json_decode((string)$row['payload'],true);if(is_array($p))$local[(string)$row['id']]=$p;}
        $created=0;$updated=0;$imported=0;$errors=0;
        // Only explicitly linked products are synchronized. Never create duplicate website products.
        $links=threefood_wc_links_read($pdo);
        foreach($local as $id=>$p){
            $link=null;
            foreach($links as $entry){if(($entry['posProductId']??'')===(string)$id){$link=$entry;break;}}
            if(!$link) continue;
            $wcProductId=(int)($link['woocommerceProductId']??0);
            $wcVariationId=(int)($link['woocommerceVariationId']??0);
            if($wcProductId<1) continue;
            $stock=max(0,(int)($p['stock']??0));
            $price=(string)max(0,(int)($p['price']??0));
            if($wcVariationId>0){
                $payload=['regular_price'=>$price,'manage_stock'=>true,'stock_quantity'=>$stock];
                threefood_wc_request($cfg,'PUT','products/'.$wcProductId.'/variations/'.$wcVariationId,$payload);
            } else {
                $payload=['name'=>(string)($p['name']??''),'regular_price'=>$price];
                // Variable parent products do not own variation prices or stock.
                $remote=threefood_wc_request($cfg,'GET','products/'.$wcProductId);
                if(($remote['type']??'')==='simple'){
                    $payload['manage_stock']=true;
                    $payload['stock_quantity']=$stock;
                } else {
                    unset($payload['regular_price']);
                }
                threefood_wc_request($cfg,'PUT','products/'.$wcProductId,$payload);
            }
            $updated++;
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
