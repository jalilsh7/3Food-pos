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
    try {
        $cfg=threefood_wc_read($pdo,(string)$config['app_key']);
        if(empty($cfg['url'])||empty($cfg['key'])||empty($cfg['secret'])) json_response(['ok'=>false,'error'=>'woocommerce_not_configured','message'=>'ابتدا اتصال ووکامرس را ذخیره کنید'],409);
        $endpoint=$wcVariationId>0?'products/'.$wcProductId.'/variations/'.$wcVariationId:'products/'.$wcProductId;
        $remote=threefood_wc_request($cfg,'GET',$endpoint);
        $product=json_decode($payload,true); if(!is_array($product)) $product=[];
        $remotePrice=$remote['regular_price']??$remote['price']??'';
        $links[$key]=[
            'woocommerceProductId'=>$wcProductId,'woocommerceVariationId'=>$wcVariationId,
            'posProductId'=>$posProductId,'updatedAt'=>gmdate('c'),
            'baseline'=>['name'=>(string)($product['name']??''),'price'=>(string)($product['price']??0),'wooName'=>(string)($remote['name']??''),'wooPrice'=>(string)$remotePrice],
            'conflicts'=>[]
        ];
    } catch(Throwable $e) {
        error_log('[3Food POS] WooCommerce link baseline failed: '.$e->getMessage());
        json_response(['ok'=>false,'error'=>'woocommerce_link_baseline_failed','message'=>'دریافت اطلاعات اولیه محصول سایت انجام نشد'],502);
    }
    threefood_wc_links_save($pdo,$links,(int)$actor['id']);
    $product=json_decode($payload,true); if(!is_array($product)) $product=[];
    if($wcVariationId===0) $product['woocommerceId']=$wcProductId;
    $save=$pdo->prepare("UPDATE pos_records SET payload=?,updated_by=? WHERE resource='products' AND id=?");
    $save->execute([json_encode($product,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),(int)$actor['id'],$posProductId]);
    audit($pdo,(int)$actor['id'],'woocommerce_product_linked','integration','woocommerce',['woocommerce_product_id'=>$wcProductId,'woocommerce_variation_id'=>$wcVariationId,'pos_product_id'=>$posProductId]);
    json_response(['ok'=>true,'link'=>$links[$key]]);
}

if ($path === '/woocommerce/conflicts' && $method === 'POST') {
    $actor=require_role($pdo,['manager']); require_csrf(); $body=request_json();
    $key=trim((string)($body['linkKey']??'')); $field=(string)($body['field']??''); $choice=(string)($body['choice']??'');
    if($key===''||!in_array($field,['name','price'],true)||!in_array($choice,['pos','woocommerce'],true)) json_response(['ok'=>false,'error'=>'invalid_conflict_resolution','message'=>'انتخاب تعارض معتبر نیست'],422);
    $links=threefood_wc_links_read($pdo); $link=$links[$key]??null;
    if(!is_array($link)||!is_array($link['conflicts'][$field]??null)) json_response(['ok'=>false,'error'=>'conflict_not_found','message'=>'تعارض موردنظر پیدا نشد'],404);
    $id=(string)($link['posProductId']??''); $wcId=(int)($link['woocommerceProductId']??0); $variationId=(int)($link['woocommerceVariationId']??0);
    $stmt=$pdo->prepare("SELECT payload FROM pos_records WHERE resource='products' AND id=? LIMIT 1"); $stmt->execute([$id]); $raw=$stmt->fetchColumn();
    $product=is_string($raw)?json_decode($raw,true):null;
    if(!is_array($product)||$wcId<1) json_response(['ok'=>false,'error'=>'linked_product_not_found','message'=>'محصول متصل پیدا نشد'],404);
    $remoteEndpoint=$variationId>0?'products/'.$wcId.'/variations/'.$variationId:'products/'.$wcId;
    $remote=threefood_wc_request(threefood_wc_read($pdo,(string)$config['app_key']),'GET',$remoteEndpoint);
    $conflict=$link['conflicts'][$field]; $value=(string)$conflict[$choice];
    if($field==='name'){
        if($variationId>0) json_response(['ok'=>false,'error'=>'variation_name_not_editable','message'=>'نام متغیر از ویژگی‌های ووکامرس ساخته می‌شود؛ فقط قیمت قابل حل است'],422);
        if($choice==='pos') threefood_wc_request(threefood_wc_read($pdo,(string)$config['app_key']),'PUT',$remoteEndpoint,['name'=>$value]);
        else $product['name']=$value;
        $link['baseline']['name']=$value; $link['baseline']['wooName']=$value;
    } else {
        if(!is_numeric($value)) json_response(['ok'=>false,'error'=>'invalid_conflict_value','message'=>'قیمت تعارض معتبر نیست'],422);
        $numeric=max(0,(int)round((float)$value));
        if($choice==='pos') threefood_wc_request(threefood_wc_read($pdo,(string)$config['app_key']),'PUT',$remoteEndpoint,['regular_price'=>(string)$numeric]);
        else $product['price']=$numeric;
        $link['baseline']['price']=(string)$numeric; $link['baseline']['wooPrice']=(string)$numeric;
    }
    $link['conflicts'][$field]=null;
    unset($link['conflicts'][$field]);
    $link['resolvedAt']=gmdate('c');
    $links[$key]=$link;
    $save=$pdo->prepare("UPDATE pos_records SET payload=?,updated_by=? WHERE resource='products' AND id=?");
    $save->execute([json_encode($product,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),(int)$actor['id'],$id]);
    threefood_wc_links_save($pdo,$links,(int)$actor['id']);
    audit($pdo,(int)$actor['id'],'woocommerce_conflict_resolved','integration','woocommerce',['link'=>$key,'field'=>$field,'choice'=>$choice]);
    json_response(['ok'=>true,'link'=>$link]);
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
        $syncStockToWooCommerce=$inventoryMode!=='sales_only';
        $stmt=$pdo->query("SELECT id,payload FROM pos_records WHERE resource='products' ORDER BY created_at ASC");
        $local=[]; foreach($stmt->fetchAll() as $row){$p=json_decode((string)$row['payload'],true);if(is_array($p))$local[(string)$row['id']]=$p;}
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
            $fields=$variationId>0?['price']:(($remote['type']??'')==='simple'?['name','price']:['name']);
            $remotePatch=[]; $localChanged=false;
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
                    if($field==='name')$remotePatch['name']=$posValue; else $remotePatch['regular_price']=$posValue;
                    $base[$field]=$posValue; $base['woo'.ucfirst($field)]=$posValue;
                } elseif($wooChanged&&!$posChanged){
                    if($field==='name'){$p['name']=$wooValue;$posName=$wooValue;$base['name']=$wooValue;}
                    else {$numeric=is_numeric($wooValue)?(int)round((float)$wooValue):null;if($numeric!==null){$p['price']=max(0,$numeric);$posPrice=(string)$p['price'];$base['price']=$posPrice;}}
                    $base['woo'.ucfirst($field)]=$wooValue; $localChanged=true;
                } elseif($same){
                    $base[$field]=$posValue; $base['woo'.ucfirst($field)]=$wooValue;
                }
            }
            if($remotePatch){
                if($variationId===0){
                    if(($remote['type']??'')!=='simple') unset($remotePatch['regular_price']);
                }
                if($remotePatch)threefood_wc_request($cfg,'PUT',$endpoint,$remotePatch);
                foreach($remotePatch as $field=>$value){$f=$field==='regular_price'?'price':'name';$base[$f]=(string)$value;$base['woo'.ucfirst($f)]=(string)$value;}
                $updated++;
            }
            if($localChanged){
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
                    if($posName!==$remoteName) $currentProduct['name']=$remoteName;
                    if(isset($p['price']) && $posPrice!==(string)$p['price']) $currentProduct['price']=$p['price'];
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
            // POS owns stock except in sales-only mode, where inventory is intentionally unmanaged.
            // In that mode never overwrite WooCommerce stock as a side effect of catalog sync.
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
