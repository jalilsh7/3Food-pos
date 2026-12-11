<?php
declare(strict_types=1);
// Manager-only bulk reset. Business ledgers, audit logs, users and settings are never targets.
if ($path === '/data-management/bulk-summary' && $method === 'GET') {
    require_role($pdo, ['manager']);
    $labels = [
        'orders'=>'فاکتورها و سفارش‌ها', 'categories'=>'دسته‌بندی‌ها', 'products'=>'کالاها و محصولات',
        'ingredients'=>'مواد اولیه و موجودی', 'customers'=>'مشتریان', 'discounts'=>'تخفیف‌ها و کدها',
        'expenses'=>'هزینه‌ها', 'expense_categories'=>'دسته‌بندی هزینه‌ها', 'suppliers'=>'تأمین‌کنندگان',
        'supplier_purchases'=>'سوابق خرید تأمین‌کننده', 'templates'=>'قالب‌های پیامک', 'sms_logs'=>'گزارش پیامک‌ها'
    ];
    $items=[];
    foreach($labels as $resource=>$label) {
        if($resource==='orders') {
            $count=(int)$pdo->query('SELECT COUNT(*) FROM pos_orders')->fetchColumn();
            $blocked=(int)$pdo->query('SELECT COUNT(*) FROM pos_orders o WHERE EXISTS (SELECT 1 FROM pos_order_effects e WHERE e.order_id=o.id) OR EXISTS (SELECT 1 FROM pos_discount_redemptions d WHERE d.order_id=o.id) OR EXISTS (SELECT 1 FROM pos_terminal_payments t WHERE t.order_id=o.id)')->fetchColumn();
            $items[]=['resource'=>$resource,'label'=>$label,'count'=>$count,'archived'=>0,'blocked'=>$blocked];
        } else {
            $active=$pdo->prepare('SELECT COUNT(*) FROM pos_records WHERE resource=?'); $active->execute([$resource]);
            $arch=$pdo->prepare('SELECT COUNT(*) FROM pos_data_archive WHERE resource=?'); $arch->execute([$resource]);
            $items[]=['resource'=>$resource,'label'=>$label,'count'=>(int)$active->fetchColumn(),'archived'=>(int)$arch->fetchColumn(),'blocked'=>0];
        }
    }
    json_response(['ok'=>true,'items'=>$items]);
}
if ($path === '/data-management/bulk-clear' && $method === 'POST') {
    $actor=require_role($pdo,['manager']); require_csrf(); $body=request_json();
    $resource=(string)($body['resource']??'');
    $mode=(string)($body['mode']??'safe');
    $orderModes=['safe','full_preserve_payments','full_delete_payments'];
    $allowed=['orders','categories','products','ingredients','customers','discounts','expenses','expense_categories','suppliers','supplier_purchases','templates','sms_logs'];
    if(!in_array($resource,$allowed,true) || ($resource==='orders' && !in_array($mode,$orderModes,true)) || ($resource!=='orders' && $mode!=='safe') || ($body['backup_confirmed']??false)!==true) {
        json_response(['ok'=>false,'error'=>'bulk_clear_confirmation_invalid','message'=>'انتخاب گروه یا تأیید نسخه پشتیبان معتبر نیست'],422);
    }
    try {
        $pdo->beginTransaction();
        if($resource==='orders') {
            $lock=$pdo->query("SELECT counter_value FROM pos_counters WHERE counter_key='order_number' FOR UPDATE");
            if($lock->fetchColumn()===false) throw new RuntimeException('Order counter missing');
            $blocked=(int)$pdo->query('SELECT COUNT(*) FROM pos_orders o WHERE EXISTS (SELECT 1 FROM pos_order_effects e WHERE e.order_id=o.id) OR EXISTS (SELECT 1 FROM pos_discount_redemptions d WHERE d.order_id=o.id) OR EXISTS (SELECT 1 FROM pos_terminal_payments t WHERE t.order_id=o.id)')->fetchColumn();
            $orderIds=array_map('intval',$pdo->query('SELECT id FROM pos_orders ORDER BY id FOR UPDATE')->fetchAll(PDO::FETCH_COLUMN));
            $deleted=0; $terminalPaymentsAffected=0; $reversedEffects=0; $archivedDeleted=0;
            if($mode==='safe') {
                $deleted=(int)$pdo->query('SELECT COUNT(*) FROM pos_orders o WHERE NOT EXISTS (SELECT 1 FROM pos_order_effects e WHERE e.order_id=o.id) AND NOT EXISTS (SELECT 1 FROM pos_discount_redemptions d WHERE d.order_id=o.id) AND NOT EXISTS (SELECT 1 FROM pos_terminal_payments t WHERE t.order_id=o.id)')->fetchColumn();
                $pdo->exec('DELETE o FROM pos_orders o WHERE NOT EXISTS (SELECT 1 FROM pos_order_effects e WHERE e.order_id=o.id) AND NOT EXISTS (SELECT 1 FROM pos_discount_redemptions d WHERE d.order_id=o.id) AND NOT EXISTS (SELECT 1 FROM pos_terminal_payments t WHERE t.order_id=o.id)');
            } elseif($orderIds) {
                $marks=implode(',',array_fill(0,count($orderIds),'?'));
                $effectStmt=$pdo->prepare("SELECT id,order_id,effect_type,resource_id,quantity,points_spent,points_earned,money_delta,visits_delta FROM pos_order_effects WHERE order_id IN ($marks) AND reversed_at IS NULL ORDER BY effect_type,resource_id,order_id FOR UPDATE");
                $effectStmt->execute($orderIds); $effects=$effectStmt->fetchAll();
                $ingredientRestores=[]; $productRestores=[];
                foreach($effects as $effect) {
                    $type=(string)$effect['effect_type']; $rid=(string)$effect['resource_id'];
                    if($type==='ingredient') $ingredientRestores[$rid]=($ingredientRestores[$rid]??0)+(float)$effect['quantity'];
                    elseif($type==='product') $productRestores[$rid]=($productRestores[$rid]??0)+(int)$effect['quantity'];
                    elseif($type==='customer') {
                        $customerStmt=$pdo->prepare("SELECT payload FROM pos_records WHERE resource='customers' AND id=? FOR UPDATE");
                        $customerStmt->execute([$rid]); $raw=$customerStmt->fetchColumn();
                        $customer=is_string($raw)?json_decode($raw,true):null;
                        if(!is_array($customer)) throw new RuntimeException('Customer ledger target is missing');
                        $restored=max(0,(int)($customer['points']??0))+(int)$effect['points_spent'];
                        $earned=(int)$effect['points_earned'];
                        if($restored<$earned) throw new RuntimeException('Loyalty points from a selected order have already been spent');
                        $customer['points']=$restored-$earned;
                        $customer['totalSpent']=max(0,(int)($customer['totalSpent']??0)-(int)$effect['money_delta']);
                        $customer['visits']=max(0,(int)($customer['visits']??0)-(int)$effect['visits_delta']);
                        $customerUpdate=$pdo->prepare("UPDATE pos_records SET payload=?,updated_by=? WHERE resource='customers' AND id=?");
                        $customerUpdate->execute([json_encode($customer,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),(int)$actor['id'],$rid]);
                    }
                    $reversedEffects++;
                }
                foreach($productRestores as $rid=>$quantity) {
                    $stockStmt=$pdo->prepare("SELECT payload FROM pos_records WHERE resource='products' AND id=? FOR UPDATE"); $stockStmt->execute([$rid]);
                    $raw=$stockStmt->fetchColumn(); $record=is_string($raw)?json_decode($raw,true):null;
                    if(!is_array($record) || !is_numeric($record['stock']??null)) throw new RuntimeException('Product stock target is missing or invalid');
                    $record['stock']=(int)$record['stock']+(int)$quantity;
                    $stockUpdate=$pdo->prepare("UPDATE pos_records SET payload=?,updated_by=? WHERE resource='products' AND id=?");
                    $stockUpdate->execute([json_encode($record,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),(int)$actor['id'],$rid]);
                }
                foreach($ingredientRestores as $rid=>$quantity) {
                    $stockStmt=$pdo->prepare("SELECT payload FROM pos_records WHERE resource='ingredients' AND id=? FOR UPDATE"); $stockStmt->execute([$rid]);
                    $raw=$stockStmt->fetchColumn(); $record=is_string($raw)?json_decode($raw,true):null;
                    if(!is_array($record) || !is_numeric($record['stock']??null)) throw new RuntimeException('Ingredient stock target is missing or invalid');
                    $record['stock']=round((float)$record['stock']+(float)$quantity,3);
                    $stockUpdate=$pdo->prepare("UPDATE pos_records SET payload=?,updated_by=? WHERE resource='ingredients' AND id=?");
                    $stockUpdate->execute([json_encode($record,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),(int)$actor['id'],$rid]);
                }
                $redemptionStmt=$pdo->prepare("SELECT discount_id,COUNT(*) AS uses_count FROM pos_discount_redemptions WHERE order_id IN ($marks) AND reversed_at IS NULL GROUP BY discount_id FOR UPDATE");
                $redemptionStmt->execute($orderIds);
                foreach($redemptionStmt->fetchAll() as $redemption) {
                    $discountId=(string)$redemption['discount_id'];
                    $discountStmt=$pdo->prepare("SELECT payload FROM pos_records WHERE resource='discounts' AND id=? FOR UPDATE"); $discountStmt->execute([$discountId]);
                    $raw=$discountStmt->fetchColumn(); $discount=is_string($raw)?json_decode($raw,true):null;
                    if(is_array($discount)) {
                        $discount['usedCount']=max(0,(int)($discount['usedCount']??0)-(int)$redemption['uses_count']);
                        $discountUpdate=$pdo->prepare("UPDATE pos_records SET payload=?,updated_by=? WHERE resource='discounts' AND id=?");
                        $discountUpdate->execute([json_encode($discount,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),(int)$actor['id'],$discountId]);
                    }
                }
                $paymentCount=$pdo->prepare("SELECT COUNT(*) FROM pos_terminal_payments WHERE order_id IN ($marks)"); $paymentCount->execute($orderIds); $terminalPaymentsAffected=(int)$paymentCount->fetchColumn();
                if($mode==='full_delete_payments') {
                    $deletePayments=$pdo->prepare("DELETE FROM pos_terminal_payments WHERE order_id IN ($marks)"); $deletePayments->execute($orderIds);
                } else {
                    $detachPayments=$pdo->prepare("UPDATE pos_terminal_payments SET order_id=NULL WHERE order_id IN ($marks)"); $detachPayments->execute($orderIds);
                }
                $deleteEffects=$pdo->prepare("DELETE FROM pos_order_effects WHERE order_id IN ($marks)"); $deleteEffects->execute($orderIds);
                $deleteRedemptions=$pdo->prepare("DELETE FROM pos_discount_redemptions WHERE order_id IN ($marks)"); $deleteRedemptions->execute($orderIds);
                $deleteOrders=$pdo->prepare("DELETE FROM pos_orders WHERE id IN ($marks)"); $deleteOrders->execute($orderIds); $deleted=$deleteOrders->rowCount();
            }
            $remaining=(int)$pdo->query('SELECT COUNT(*) FROM pos_orders')->fetchColumn();
            if($remaining===0) $pdo->exec("UPDATE pos_counters SET counter_value=0 WHERE counter_key='order_number'");
        } else {
            $stmt=$pdo->prepare('SELECT COUNT(*) FROM pos_records WHERE resource=?'); $stmt->execute([$resource]); $deleted=(int)$stmt->fetchColumn();
            $stmt=$pdo->prepare('DELETE FROM pos_records WHERE resource=?'); $stmt->execute([$resource]);
            $stmt=$pdo->prepare('SELECT COUNT(*) FROM pos_data_archive WHERE resource=?'); $stmt->execute([$resource]); $archivedDeleted=(int)$stmt->fetchColumn();
            $stmt=$pdo->prepare('DELETE FROM pos_data_archive WHERE resource=?'); $stmt->execute([$resource]);
        }
        audit($pdo,(int)$actor['id'],'bulk_data_cleared',$resource,$resource,['deleted'=>$deleted,'archived_deleted'=>$archivedDeleted,'backup_confirmed'=>true,'mode'=>$mode,'terminal_payments_affected'=>$terminalPaymentsAffected??0,'effects_reversed'=>$reversedEffects??0]);
        $pdo->commit();
        json_response(['ok'=>true,'deleted'=>$deleted,'archived_deleted'=>$archivedDeleted,'skipped'=>$resource==='orders'&&$mode==='safe'?$blocked:0,'terminal_payments_affected'=>$resource==='orders'?($terminalPaymentsAffected??0):0,'effects_reversed'=>$resource==='orders'?($reversedEffects??0):0]);
    } catch(Throwable $e) {
        if($pdo->inTransaction())$pdo->rollBack();
        error_log('[PersiaCoder POS] Bulk data clear failed: '.$e->getMessage());
        json_response(['ok'=>false,'error'=>'bulk_data_clear_failed','message'=>'پاک‌سازی انجام نشد؛ هیچ تغییری تأیید نشده است'],500);
    }
}
