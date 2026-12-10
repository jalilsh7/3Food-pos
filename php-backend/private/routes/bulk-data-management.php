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
    $allowed=['orders','categories','products','ingredients','customers','discounts','expenses','expense_categories','suppliers','supplier_purchases','templates','sms_logs'];
    if(!in_array($resource,$allowed,true) || ($body['phrase']??'')!=='پاک‌سازی' || ($body['backup_confirmed']??false)!==true) {
        json_response(['ok'=>false,'error'=>'bulk_clear_confirmation_invalid','message'=>'انتخاب گروه یا تأیید نسخه پشتیبان معتبر نیست'],422);
    }
    try {
        $pdo->beginTransaction();
        if($resource==='orders') {
            $lock=$pdo->query('SELECT id FROM pos_counters WHERE counter_key=\'order_number\' FOR UPDATE'); $lock->fetchColumn();
            $blocked=(int)$pdo->query('SELECT COUNT(*) FROM pos_orders o WHERE EXISTS (SELECT 1 FROM pos_order_effects e WHERE e.order_id=o.id) OR EXISTS (SELECT 1 FROM pos_discount_redemptions d WHERE d.order_id=o.id) OR EXISTS (SELECT 1 FROM pos_terminal_payments t WHERE t.order_id=o.id)')->fetchColumn();
            $deleted=(int)$pdo->query('SELECT COUNT(*) FROM pos_orders o WHERE NOT EXISTS (SELECT 1 FROM pos_order_effects e WHERE e.order_id=o.id) AND NOT EXISTS (SELECT 1 FROM pos_discount_redemptions d WHERE d.order_id=o.id) AND NOT EXISTS (SELECT 1 FROM pos_terminal_payments t WHERE t.order_id=o.id)')->fetchColumn();
            $pdo->exec('DELETE o FROM pos_orders o WHERE NOT EXISTS (SELECT 1 FROM pos_order_effects e WHERE e.order_id=o.id) AND NOT EXISTS (SELECT 1 FROM pos_discount_redemptions d WHERE d.order_id=o.id) AND NOT EXISTS (SELECT 1 FROM pos_terminal_payments t WHERE t.order_id=o.id)');
            $remaining=(int)$pdo->query('SELECT COUNT(*) FROM pos_orders')->fetchColumn();
            if($remaining===0) $pdo->exec("UPDATE pos_counters SET counter_value=0 WHERE counter_key='order_number'");
            $archivedDeleted=0;
        } else {
            $stmt=$pdo->prepare('SELECT COUNT(*) FROM pos_records WHERE resource=?'); $stmt->execute([$resource]); $deleted=(int)$stmt->fetchColumn();
            $stmt=$pdo->prepare('DELETE FROM pos_records WHERE resource=?'); $stmt->execute([$resource]);
            $stmt=$pdo->prepare('SELECT COUNT(*) FROM pos_data_archive WHERE resource=?'); $stmt->execute([$resource]); $archivedDeleted=(int)$stmt->fetchColumn();
            $stmt=$pdo->prepare('DELETE FROM pos_data_archive WHERE resource=?'); $stmt->execute([$resource]);
        }
        audit($pdo,(int)$actor['id'],'bulk_data_cleared',$resource,$resource,['deleted'=>$deleted,'archived_deleted'=>$archivedDeleted,'backup_confirmed'=>true]);
        $pdo->commit();
        json_response(['ok'=>true,'deleted'=>$deleted,'archived_deleted'=>$archivedDeleted,'skipped'=>$resource==='orders'?$blocked:0]);
    } catch(Throwable $e) {
        if($pdo->inTransaction())$pdo->rollBack();
        error_log('[3Food POS] Bulk data clear failed: '.$e->getMessage());
        json_response(['ok'=>false,'error'=>'bulk_data_clear_failed','message'=>'پاک‌سازی انجام نشد؛ هیچ تغییری تأیید نشده است'],500);
    }
}
