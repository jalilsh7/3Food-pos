<?php
// Manager-only reversible archive and guarded permanent deletion.
if (str_starts_with($path, '/data-management')) {
    $actor = require_role($pdo, ['manager']);
    $allowedResources = ['customers', 'expenses', 'sms_logs'];
    if ($method === 'GET' && $path === '/data-management/archive') {
        $resource = (string)($_GET['resource'] ?? '');
        if (!in_array($resource, array_merge($allowedResources, ['orders']), true)) {
            json_response(['ok'=>false,'error'=>'invalid_archive_resource'],422);
        }
        if ($resource === 'orders') {
            $stmt = $pdo->query("SELECT id, order_number, status, customer_name, customer_phone, totals, created_at, archived_at FROM pos_orders WHERE archived_at IS NOT NULL ORDER BY archived_at DESC LIMIT 500");
            $items = array_map(static function(array $row): array {
                return [
                    'id'=>(string)$row['id'], 'orderNumber'=>(int)$row['order_number'],
                    'status'=>(string)$row['status'], 'customerName'=>(string)($row['customer_name'] ?? ''),
                    'customerPhone'=>(string)($row['customer_phone'] ?? ''),
                    'totals'=>json_decode((string)$row['totals'], true) ?: [],
                    'createdAt'=>(string)$row['created_at'], 'archivedAt'=>(string)$row['archived_at'],
                ];
            }, $stmt->fetchAll());
            json_response(['ok'=>true,'items'=>$items]);
        }
        $stmt = $pdo->prepare('SELECT archive_id, record_id, payload, archived_at FROM pos_data_archive WHERE resource=? ORDER BY archived_at DESC LIMIT 500');
        $stmt->execute([$resource]);
        $items = [];
        foreach ($stmt->fetchAll() as $row) {
            $payload = json_decode((string)$row['payload'], true);
            if (!is_array($payload)) continue;
            $items[] = ['archiveId'=>(int)$row['archive_id'],'id'=>(string)$row['record_id'],'payload'=>$payload,'archivedAt'=>(string)$row['archived_at']];
        }
        json_response(['ok'=>true,'items'=>$items]);
    }
    if ($method === 'POST' && in_array($path, ['/data-management/archive','/data-management/restore','/data-management/delete'], true)) {
        require_csrf();
        $body = request_json();
        $resource = (string)($body['resource'] ?? '');
        $id = (string)($body['id'] ?? '');
        if ($path === '/data-management/delete' && ($body['backup_confirmed'] ?? false) !== true) {
            json_response(['ok'=>false,'error'=>'backup_confirmation_required','message'=>'پیش از حذف دائمی باید نسخه پشتیبان تهیه و تأیید شود'],422);
        }
        if (!in_array($resource, array_merge($allowedResources, ['orders']), true) || $id === '' || strlen($id)>100) {
            json_response(['ok'=>false,'error'=>'invalid_archive_request'],422);
        }
        try {
            $pdo->beginTransaction();
            if ($resource === 'orders') {
                $stmt=$pdo->prepare('SELECT id FROM pos_orders WHERE id=? FOR UPDATE');
                $stmt->execute([$id]);
                if ($stmt->fetchColumn() === false) {
                    $pdo->rollBack(); json_response(['ok'=>false,'error'=>'order_not_found','message'=>'فاکتور پیدا نشد'],404);
                }
                if ($path === '/data-management/archive') {
                    $update=$pdo->prepare('UPDATE pos_orders SET archived_at=UTC_TIMESTAMP(), archived_by=? WHERE id=? AND archived_at IS NULL');
                    $update->execute([(int)$actor['id'],$id]);
                    if ($update->rowCount()===0) { $pdo->rollBack(); json_response(['ok'=>false,'error'=>'already_archived','message'=>'این فاکتور قبلاً آرشیو شده است'],409); }
                    audit($pdo,(int)$actor['id'],'order_archived','order',$id,['financial_reports'=>'retained']);
                } elseif ($path === '/data-management/restore') {
                    $update=$pdo->prepare('UPDATE pos_orders SET archived_at=NULL, archived_by=NULL WHERE id=? AND archived_at IS NOT NULL');
                    $update->execute([$id]);
                    if ($update->rowCount()===0) { $pdo->rollBack(); json_response(['ok'=>false,'error'=>'not_archived','message'=>'این فاکتور در آرشیو نیست'],409); }
                    audit($pdo,(int)$actor['id'],'order_restored','order',$id);
                } else {
                    $checks = [
                        ['SELECT 1 FROM pos_order_effects WHERE order_id=? LIMIT 1', 'فاکتور دارای سوابق انبار یا امتیاز وفاداری است و برای حفظ صحت حسابداری حذف دائمی نمی‌شود.'],
                        ['SELECT 1 FROM pos_discount_redemptions WHERE order_id=? LIMIT 1', 'فاکتور دارای سابقه استفاده از تخفیف است و حذف دائمی آن مجاز نیست.'],
                        ['SELECT 1 FROM pos_terminal_payments WHERE order_id=? LIMIT 1', 'فاکتور دارای سابقه پرداخت پایانه است و حذف دائمی آن مجاز نیست.'],
                    ];
                    foreach ($checks as [$sql,$message]) {
                        $check=$pdo->prepare($sql); $check->execute([$id]);
                        if ($check->fetchColumn()!==false) { $pdo->rollBack(); json_response(['ok'=>false,'error'=>'order_has_ledger_history','message'=>$message],409); }
                    }
                    $archived=$pdo->prepare('SELECT archived_at FROM pos_orders WHERE id=?');
                    $archived->execute([$id]);
                     $archivedAt=$archived->fetchColumn();
                    if ($archivedAt===false || $archivedAt===null) { $pdo->rollBack(); json_response(['ok'=>false,'error'=>'order_not_archived','message'=>'ابتدا فاکتور را آرشیو کنید'],409); }
                    $delete=$pdo->prepare('DELETE FROM pos_orders WHERE id=? AND archived_at IS NOT NULL');
                    $delete->execute([$id]);
                    if ($delete->rowCount()!==1) { $pdo->rollBack(); json_response(['ok'=>false,'error'=>'order_delete_failed','message'=>'حذف فاکتور انجام نشد'],409); }
                    audit($pdo,(int)$actor['id'],'order_permanently_deleted','order',$id,['backup_required'=>true]);
                }
            } else {
                if ($path === '/data-management/archive') {
                    $select=$pdo->prepare('SELECT payload, updated_by, created_at, updated_at FROM pos_records WHERE resource=? AND id=? FOR UPDATE');
                    $select->execute([$resource,$id]); $row=$select->fetch();
                    if (!$row) { $pdo->rollBack(); json_response(['ok'=>false,'error'=>'record_not_found','message'=>'اطلاعات پیدا نشد'],404); }
                    $insert=$pdo->prepare('INSERT INTO pos_data_archive (resource,record_id,payload,original_updated_by,original_created_at,original_updated_at,archived_by) VALUES (?,?,?,?,?,?,?)');
                    $insert->execute([$resource,$id,$row['payload'],$row['updated_by'],$row['created_at'],$row['updated_at'],(int)$actor['id']]);
                    $delete=$pdo->prepare('DELETE FROM pos_records WHERE resource=? AND id=?');
                    $delete->execute([$resource,$id]);
                    audit($pdo,(int)$actor['id'],'record_archived',$resource,$id);
                } elseif ($path === '/data-management/restore') {
                    $select=$pdo->prepare('SELECT archive_id,payload,original_updated_by FROM pos_data_archive WHERE resource=? AND record_id=? FOR UPDATE');
                    $select->execute([$resource,$id]); $row=$select->fetch();
                    if (!$row) { $pdo->rollBack(); json_response(['ok'=>false,'error'=>'archive_not_found','message'=>'رکورد آرشیوشده پیدا نشد'],404); }
                    $insert=$pdo->prepare('INSERT INTO pos_records (id,resource,payload,updated_by) VALUES (?,?,?,?)');
                    $insert->execute([$id,$resource,$row['payload'],$row['original_updated_by']]);
                    $delete=$pdo->prepare('DELETE FROM pos_data_archive WHERE archive_id=?');
                    $delete->execute([(int)$row['archive_id']]);
                    audit($pdo,(int)$actor['id'],'record_restored',$resource,$id);
                } else {
                    $delete=$pdo->prepare('DELETE FROM pos_data_archive WHERE resource=? AND record_id=?');
                    $delete->execute([$resource,$id]);
                    if ($delete->rowCount()===0) { $pdo->rollBack(); json_response(['ok'=>false,'error'=>'archive_not_found','message'=>'ابتدا رکورد را آرشیو کنید'],404); }
                    audit($pdo,(int)$actor['id'],'record_permanently_deleted',$resource,$id,['backup_required'=>true]);
                }
            }
            $pdo->commit();
            json_response(['ok'=>true]);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('[PersiaCoder POS] Data archive operation failed: '.$e->getMessage());
            json_response(['ok'=>false,'error'=>'data_management_failed','message'=>'عملیات آرشیو یا حذف انجام نشد'],500);
        }
    }
}
