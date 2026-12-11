<?php
/**
 * Shared WooCommerce catalog sync runner for authenticated manual runs and CLI scheduler.
 * This function is deliberately independent of HTTP/session state.
 */
require_once __DIR__ . '/woocommerce-client.php';

function threefood_wc_sync_run(PDO $pdo, array $config, int $actorId, ?string $manualDirection = null): array {
    $manualDirection = $manualDirection !== null && in_array($manualDirection, ['pos_to_woo','woo_to_pos'], true) ? $manualDirection : null;
    $cfg=threefood_wc_read($pdo,(string)($config['app_key']??''));
    if(empty($cfg['url'])||empty($cfg['key'])||empty($cfg['secret'])) throw new RuntimeException('woocommerce_not_configured');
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
        $syncDirection=$manualDirection ?? (in_array(($syncSettings['direction']??'both'),['woo_to_pos','pos_to_woo','both'],true)?$syncSettings['direction']:'both');
        $priceSource=in_array(($syncSettings['priceSource']??'pos'),['pos','woocommerce'],true)?$syncSettings['priceSource']:'pos';
        $allowPush=$syncDirection!=='woo_to_pos'; $allowPull=$syncDirection!=='pos_to_woo';
        $forceManualDirection=$manualDirection!==null;
        $syncFields=array_values(array_intersect((array)($syncSettings['syncFields']??['name','price']),['name','price']));
        if(!$syncFields)$syncFields=['name','price'];
        $links=threefood_wc_links_read($pdo); $updated=0; $pulled=0; $conflictCount=0; $syncLog=[];
        $write=$pdo->prepare("UPDATE pos_records SET payload=?,updated_by=? WHERE resource='products' AND id=?");
        foreach($links as $key=>&$link){
            $id=(string)($link['posProductId']??''); $wcId=(int)($link['woocommerceProductId']??0); $variationId=(int)($link['woocommerceVariationId']??0);
            if($id===''||$wcId<1||!isset($local[$id])) continue;
            $p=$local[$id]; $endpoint=$variationId>0?'products/'.$wcId.'/variations/'.$variationId:'products/'.$wcId;
            $remote=threefood_wc_request($cfg,'GET',$endpoint);
            $logEntry=['at'=>gmdate('c'),'direction'=>$syncDirection,'posProductId'=>$id,'posProductName'=>(string)($p['name']??''),'woocommerceProductId'=>$wcId,'woocommerceVariationId'=>$variationId,'posPrice'=>(int)($p['price']??0),'wooPrice'=>(string)($remote['price']??''),'wooRegularPrice'=>(string)($remote['regular_price']??''),'wooSalePrice'=>(string)($remote['sale_price']??''),'result'=>'unchanged','detail'=>''];
            $base=is_array($link['baseline']??null)?$link['baseline']:[];
            $remoteName=(string)($remote['name']??'');
            $remotePrice=(string)($remote['regular_price']??$remote['price']??'');
            $posName=(string)($p['name']??''); $posPrice=(string)max(0,(int)($p['price']??0));
            // First sync after a legacy mapping establishes a baseline without overwriting either side.
            if(!$forceManualDirection && (!array_key_exists('price',$base)||!array_key_exists('name',$base))){
                $link['baseline']=['name'=>$posName,'price'=>$posPrice,'wooName'=>$remoteName,'wooPrice'=>$remotePrice];
                $link['conflicts']=[]; continue;
            }
            $conflicts=is_array($link['conflicts']??null)?$link['conflicts']:[];
            $fields=$variationId>0?array_values(array_intersect(['price'],$syncFields)):(($remote['type']??'')==='simple'?$syncFields:array_values(array_intersect(['name'],$syncFields)));
            $remotePatch=[]; $localChanged=false; $catalogPull=[];
            foreach($fields as $field){
                if($field==='price'){
                    if($priceSource==='pos'){
                        if(abs((float)$posPrice-(float)$remotePrice)>0.00001) $remotePatch['regular_price']=$posPrice;
                        $base['price']=$posPrice; $base['wooPrice']=$posPrice; unset($conflicts['price']);
                    } else {
                        if(is_numeric($remotePrice) && abs((float)$posPrice-(float)$remotePrice)>0.00001){
                            $numeric=(int)round((float)$remotePrice); $p['price']=max(0,$numeric); $posPrice=(string)$p['price'];
                            $catalogPull['price']=$p['price']; $base['price']=$posPrice; $base['wooPrice']=$remotePrice; $localChanged=true;
                        }
                        unset($conflicts['price']);
                    }
                    continue;
                }
                if($forceManualDirection){
                    if($manualDirection==='pos_to_woo'){
                        if($field==='name' && $variationId===0 && ($remote['type']??'')==='simple') $remotePatch['name']=$posName;
                        elseif($field==='price' && ($variationId>0 || ($remote['type']??'')==='simple') && is_numeric($posPrice)) $remotePatch['regular_price']=$posPrice;
                        $base[$field]=$field==='name'?$posName:$posPrice;
                        $base['woo'.ucfirst($field)]=$field==='name'?$posName:$posPrice;
                    } else {
                        if($field==='name' && $variationId===0 && ($remote['type']??'')==='simple'){$p['name']=$remoteName;$catalogPull['name']=$remoteName;$base['name']=$remoteName;$base['wooName']=$remoteName;$localChanged=true;}
                        elseif($field==='price' && is_numeric($remotePrice)){$numeric=(int)round((float)$remotePrice);$p['price']=max(0,$numeric);$catalogPull['price']=$p['price'];$base['price']=(string)$p['price'];$base['wooPrice']=$remotePrice;$localChanged=true;}
                    }
                    continue;
                }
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
            if(($allowPush||$priceSource==='pos')&&$remotePatch){
                if($variationId===0){
                    if(($remote['type']??'')!=='simple') unset($remotePatch['regular_price']);
                }
                if($remotePatch){
                    try {
                        if(array_key_exists('regular_price',$remotePatch) && !empty($remote['sale_price'])) $remotePatch['sale_price']='';
                        threefood_wc_request($cfg,'PUT',$endpoint,$remotePatch);
                        $verified=threefood_wc_request($cfg,'GET',$endpoint);
                        foreach($remotePatch as $field=>$value){
                            if($field==='regular_price'){
                                $actual=(string)($verified['regular_price']??'');
                                if(abs((float)$actual-(float)$value)>0.00001) throw new RuntimeException('WooCommerce price verification failed: expected '.$value.', received '.$actual);
                                if((string)($verified['sale_price']??'')!=='') throw new RuntimeException('WooCommerce sale price is still active; displayed price may differ');
                            } elseif($field==='name' && (string)($verified['name']??'')!==(string)$value) throw new RuntimeException('WooCommerce name verification failed');
                        }
                        foreach($remotePatch as $field=>$value){$f=$field==='regular_price'?'price':'name';$base[$f]=(string)$value;$base['woo'.ucfirst($f)]=(string)$value;}
                        $updated++; $logEntry['result']='success'; $logEntry['detail']='مقدار پس از ذخیره مجدداً از ووکامرس خوانده و تأیید شد.';
                        $logEntry['wooPrice']=(string)($verified['price']??''); $logEntry['wooRegularPrice']=(string)($verified['regular_price']??''); $logEntry['wooSalePrice']=(string)($verified['sale_price']??'');
                    } catch(Throwable $pushError) { $logEntry['result']='failed'; $logEntry['detail']=$pushError->getMessage(); }
                }
            }
            if(($allowPull||$priceSource==='woocommerce')&&$localChanged){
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
                    $write->execute([json_encode($currentProduct,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),$actorId,$id]);
                    $pdo->commit();
                    $p=$currentProduct;
                    $local[$id]=$currentProduct;
                    $pulled++;
                } catch(Throwable $syncWriteError) {
                    if($pdo->inTransaction())$pdo->rollBack();
                    throw $syncWriteError;
                }
            }
            if($logEntry['result']==='unchanged') $logEntry['detail']=$conflicts?'تعارض یا فیلد غیرفعال؛ تغییری ارسال نشد.':'مقدار تغییری نداشت یا جهت انتخابی اجازه ارسال نمی‌دهد.';
            $syncLog[]=$logEntry;
            $link['baseline']=$base; $link['conflicts']=$conflicts; $link['lastSyncedAt']=gmdate('c');
            // In sales-only mode inventory is intentionally unmanaged; do not overwrite WooCommerce stock.
            if($syncStockToWooCommerce && !$forceManualDirection){
                $stock=max(0,(int)($p['stock']??0));
                if($variationId>0)threefood_wc_request($cfg,'PUT',$endpoint,['manage_stock'=>true,'stock_quantity'=>$stock]);
                elseif(($remote['type']??'')==='simple')threefood_wc_request($cfg,'PUT',$endpoint,['manage_stock'=>true,'stock_quantity'=>$stock]);
            }
        }
        unset($link);
        threefood_wc_links_save($pdo,$links,$actorId);
        $logRaw=$pdo->query("SELECT payload FROM pos_records WHERE resource='system_meta' AND id='woocommerce_sync_log' LIMIT 1")->fetchColumn();
        $previousLog=is_string($logRaw)?json_decode($logRaw,true):[]; if(!is_array($previousLog))$previousLog=[];
        $combined=array_merge($syncLog,array_slice($previousLog,0,50)); $combined=array_slice($combined,0,50);
        $logPayload=json_encode($combined,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
        $logStmt=$pdo->prepare("INSERT INTO pos_records (id,resource,payload,updated_by) VALUES ('woocommerce_sync_log','system_meta',?,?) ON DUPLICATE KEY UPDATE payload=VALUES(payload),updated_by=VALUES(updated_by)"); $logStmt->execute([$logPayload,$actorId]);
        audit($pdo,$actorId,'woocommerce_products_synced','integration','woocommerce',['pushed'=>$updated,'pulled'=>$pulled,'conflicts'=>$conflictCount]);
        return ['ok'=>true,'created'=>0,'updated'=>$updated,'imported'=>$pulled,'pulled'=>$pulled,'conflicts'=>$conflictCount,'verified'=>count(array_filter($syncLog,static fn($item)=>($item['result']??'')==='success')),'failed'=>count(array_filter($syncLog,static fn($item)=>($item['result']??'')==='failed')),'items'=>$syncLog,'stockSource'=>$syncStockToWooCommerce?'pos':'sales_only','manualDirection'=>$manualDirection];

    } catch(Throwable $e) {
        threefood_wc_connection_status_auth_failure($pdo,$e,$actorId);
        throw $e;
    }
}

/** Synchronize mapped product prices from the configured authoritative source and verify writes. */
function threefood_wc_push_authoritative_prices(PDO $pdo, array $config, int $actorId, ?string $posProductId = null): array {
    $settingsRaw=$pdo->query("SELECT payload FROM pos_records WHERE resource='system_meta' AND id='woocommerce_sync_settings' LIMIT 1")->fetchColumn();
    $settings=is_string($settingsRaw)?json_decode($settingsRaw,true):[];
    if(!is_array($settings))$settings=[];
    $priceSourceCandidate=(string)($settings['priceSource']??'pos');
    $priceSource=in_array($priceSourceCandidate,['pos','woocommerce'],true)?$priceSourceCandidate:'pos';
    $cfg=threefood_wc_read($pdo,(string)($config['app_key']??''));
    if(empty($cfg['url'])||empty($cfg['key'])||empty($cfg['secret'])) return ['source'=>$priceSource,'updated'=>0,'failed'=>0,'skipped'=>true,'items'=>[]];
    $links=threefood_wc_links_read($pdo); $updated=0; $failed=0; $items=[];
    foreach($links as $key=>&$link){
        $id=(string)($link['posProductId']??'');
        if($id===''||($posProductId!==null&&$id!==$posProductId)) continue;
        $stmt=$pdo->prepare("SELECT payload FROM pos_records WHERE resource='products' AND id=? LIMIT 1");
        $stmt->execute([$id]); $raw=$stmt->fetchColumn();
        $product=is_string($raw)?json_decode($raw,true):null;
        if(!is_array($product)) continue;
        $wcId=(int)($link['woocommerceProductId']??0); $variationId=(int)($link['woocommerceVariationId']??0);
        if($wcId<1) continue;
        $endpoint=$variationId>0?'products/'.$wcId.'/variations/'.$variationId:'products/'.$wcId;
        try {
            $remote=threefood_wc_request($cfg,'GET',$endpoint);
            if($variationId===0 && ($remote['type']??'')!=='simple'){
                $items[]=['posProductId'=>$id,'result'=>'skipped','detail'=>'محصول متغیر باید از طریق اتصال هر متغیر همگام شود.'];
                continue;
            }
            if($priceSource==='pos'){
                $price=(string)max(0,(int)($product['price']??0));
                threefood_wc_request($cfg,'PUT',$endpoint,['regular_price'=>$price,'sale_price'=>'']);
                $verified=threefood_wc_request($cfg,'GET',$endpoint);
                $actual=(string)($verified['regular_price']??''); $sale=(string)($verified['sale_price']??'');
                if(abs((float)$actual-(float)$price)>0.00001||$sale!=='') throw new RuntimeException('WooCommerce price verification failed');
            } else {
                $remotePrice=(string)($remote['regular_price']??$remote['price']??'');
                if($remotePrice===''||!is_numeric($remotePrice)||!is_finite((float)$remotePrice)) throw new RuntimeException('WooCommerce authoritative price is invalid');
                $price=(int)round((float)$remotePrice);
                $pdo->beginTransaction();
                try {
                    $lock=$pdo->prepare("SELECT payload FROM pos_records WHERE resource='products' AND id=? FOR UPDATE");
                    $lock->execute([$id]); $currentRaw=$lock->fetchColumn();
                    $current=is_string($currentRaw)?json_decode($currentRaw,true):null;
                    if(!is_array($current)) throw new RuntimeException('Linked POS product disappeared');
                    $current['price']=max(0,$price);
                    $save=$pdo->prepare("UPDATE pos_records SET payload=?,updated_by=? WHERE resource='products' AND id=?");
                    $save->execute([json_encode($current,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),$actorId,$id]);
                    $pdo->commit();
                } catch(Throwable $writeError) {
                    if($pdo->inTransaction())$pdo->rollBack();
                    throw $writeError;
                }
            }
            $price=(string)$price;
            $link['baseline']['price']=$price; $link['baseline']['wooPrice']=$price;
            unset($link['conflicts']['price']); $link['lastPriceSyncAt']=gmdate('c');
            $updated++; $items[]=['posProductId'=>$id,'result'=>'success','price'=>$price];
        } catch(Throwable $e) {
            $failed++; $items[]=['posProductId'=>$id,'result'=>'failed','detail'=>$e->getMessage()];
            error_log('[PersiaCoder POS] WooCommerce authoritative price sync failed for '.$id.': '.$e->getMessage());
        }
    }
    unset($link);
    threefood_wc_links_save($pdo,$links,$actorId);
    return ['source'=>$priceSource,'updated'=>$updated,'failed'=>$failed,'skipped'=>false,'items'=>$items];
}
