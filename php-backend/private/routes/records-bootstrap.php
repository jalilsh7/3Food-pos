<?php
require_once dirname(__DIR__) . '/services/woocommerce-sync.php';
// Route module loaded in the API dispatcher scope to preserve shared request context.
if ($method === 'GET' && $path === '/bootstrap') {
    $user = require_user($pdo);
    if ($user['role'] === 'manager') {
        $defaults = ['قبوض آب، برق و گاز','مواد اولیه','حقوق و دستمزد','اجاره','تعمیرات و نگهداری','بسته‌بندی','حمل‌ونقل','سایر هزینه‌ها'];
        // Seed defaults once. A marker prevents intentionally deleted categories from reappearing on every refresh.
        $seeded = $pdo->prepare("SELECT id FROM pos_records WHERE resource = 'system_meta' AND id = 'expense_categories_seeded' LIMIT 1");
        $seeded->execute();
        if ($seeded->fetchColumn() === false) {
            $seed = $pdo->prepare("INSERT IGNORE INTO pos_records (id, resource, payload, updated_by) VALUES (?, 'expense_categories', ?, ?)");
            foreach ($defaults as $index => $label) {
                $id = 'expense_cat_' . ($index + 1);
                $seed->execute([$id, json_encode(['id'=>$id,'name'=>$label,'active'=>true], JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES), (int)$user['id']]);
            }
            $marker = $pdo->prepare("INSERT IGNORE INTO pos_records (id, resource, payload, updated_by) VALUES ('expense_categories_seeded', 'system_meta', ?, ?)");
            $marker->execute(['{"seeded":true}', (int)$user['id']]);
        }
    }
    $permissions=get_role_permissions($pdo,(string)$user['role']); $resources=(in_array('settings',$permissions,true)||in_array('pos',$permissions,true)||in_array('orders',$permissions,true))?['settings']:[];
    if(in_array('menu',$permissions,true)||in_array('pos',$permissions,true))$resources=array_merge($resources,['categories','products']);
    if(in_array('stock',$permissions,true)||in_array('pos',$permissions,true))$resources[]='ingredients';
    if(in_array('customers',$permissions,true)||in_array('pos',$permissions,true))$resources=array_merge($resources,['customers','discounts']);
    if(in_array('expenses',$permissions,true))$resources=array_merge($resources,['expenses','expense_categories']);
    if(in_array('stock',$permissions,true))$resources=array_merge($resources,['suppliers','supplier_purchases']);
    if(in_array('sms',$permissions,true))$resources=array_merge($resources,['templates','sms_logs']);
    $resources=array_values(array_unique($resources));
    $result = [];
    foreach ($resources as $resource) {
        $q = $pdo->prepare('SELECT id, payload FROM pos_records WHERE resource = ? ORDER BY created_at ASC');
        $q->execute([$resource]);
        $result[$resource] = array_map(static function(array $row) use ($resource, $user, $permissions): array {
            $value = json_decode((string)$row['payload'], true);
            if (!is_array($value)) return [];
            // Provider credentials must never be returned by the POS data API.
            if ($resource === 'settings') {
                unset($value['smsUser'], $value['smsKey'], $value['smsFrom']);
                if (!in_array('settings', $permissions, true) && !in_array('pos', $permissions, true)) {
                    $value = array_intersect_key($value, array_flip(['id','shopName','paperWidth','orderDelayMinutes']));
                }
                // Preserve inventory mode; all legacy stock policies normalize to warning-only checkout.
                if (!in_array(($value['inventoryMode'] ?? 'deduct'), ['deduct', 'manual', 'sales_only'], true)) $value['inventoryMode'] = 'deduct';
                $value['stockPolicy'] = 'warn_and_allow';
            }
            // Cashiers need current stock for checkout warnings, but never ingredient cost data.
            if ($resource === 'ingredients' && $user['role'] === 'cashier') {
                unset($value['costPerUnit'], $value['cost'], $value['unitCost']);
            }
            return $value;
        }, $q->fetchAll());
    }
    $orders=in_array('orders',$permissions,true)
        ? $pdo->query('SELECT id, order_number, status, customer_id, customer_name, customer_phone, guest_name, guest_phone, payment_method, payment_status, points_used, points_earned, discount_code, items, totals, note, created_at, updated_at FROM pos_orders WHERE archived_at IS NULL ORDER BY id DESC')->fetchAll()
        : [];
    foreach ($orders as &$order) {
        $order['id'] = (string)$order['id'];
        $order['orderNumber'] = (int)$order['order_number'];
        $order['createdAt'] = (new DateTimeImmutable((string)$order['created_at'], new DateTimeZone('UTC')))->format('Y-m-d\\TH:i:s\\Z');
        $order['customerId'] = $order['customer_id'];
        $order['customerName'] = $order['customer_name'];
        $order['customerPhone'] = $order['customer_phone'] ?? $order['guest_phone'] ?? '';
        $order['customerName'] = $order['customer_name'] ?: ($order['guest_name'] ?? 'مشتری');
        $order['payment'] = $order['payment_method'] ?? 'cash';
        $order['paymentStatus'] = $order['payment_status'] ?? (($order['payment_method']??'cash')==='card'?'paid':'not_required');
        $order['pointsUsed'] = (int)($order['points_used'] ?? 0);
        $order['pointsEarned'] = (int)($order['points_earned'] ?? 0);
        $order['discountCode'] = $order['discount_code'] ?? '';
        $order['items'] = json_decode((string)$order['items'], true) ?: [];
        $order['totals'] = json_decode((string)$order['totals'], true) ?: [];
        unset($order['order_number'], $order['customer_id'], $order['customer_name'], $order['customer_phone'], $order['guest_name'], $order['guest_phone'], $order['payment_method'], $order['payment_status'], $order['points_used'], $order['points_earned'], $order['discount_code']);
        // Kitchen staff need preparation details, not customer contact data or
        // cashier/manager notes that may contain private instructions.
        if ($user['role'] === 'kitchen') {
            // Kitchen receives preparation data only; do not expose customer PII,
            // selling prices, cost/margin, discounts or payment details in JSON.
            unset(
                $order['customerId'], $order['customerName'], $order['customerPhone'],
                $order['note'], $order['totals'], $order['payment'], $order['paymentStatus'],
                $order['pointsUsed'], $order['pointsEarned'], $order['discountCode']
            );
            foreach ($order['items'] as &$kitchenLine) {
                if (is_array($kitchenLine)) unset($kitchenLine['unitPrice'], $kitchenLine['unitCost']);
            }
            unset($kitchenLine);
        }
    }
    unset($order);
    $result['orders'] = $orders;
    if ($user['role'] === 'kitchen') {
        // Only expose the few non-sensitive settings needed by the kitchen UI.
        $rawKitchenSettings = $result['settings'][0] ?? [];
        $result['settings'] = [[
            'id' => 'main',
            'shopName' => substr((string)($rawKitchenSettings['shopName'] ?? ''), 0, 120),
            'paperWidth' => (int)($rawKitchenSettings['paperWidth'] ?? 80) === 58 ? 58 : 80,
            'orderDelayMinutes' => min(240, max(1, (int)($rawKitchenSettings['orderDelayMinutes'] ?? 20))),
        ]];
        // Order snapshots already contain product and option labels needed for
        // preparation; the kitchen does not need the priced catalog or recipes.
        $result = ['settings' => $result['settings'], 'orders' => $result['orders']];
    }
    $counter = (int)$pdo->query("SELECT counter_value FROM pos_counters WHERE counter_key = 'order_number'")->fetchColumn();
    json_response(['ok' => true, 'data' => $result, 'next_order' => $counter + 1, 'user' => ['id' => (int)$user['id'], 'username' => $user['username'], 'display_name' => $user['display_name'], 'role' => $user['role'], 'permissions' => $permissions]]);
}


if (preg_match('#^/suppliers/([A-Za-z0-9_-]+)/invoices$#D', $path, $invoiceMatch) && $method === 'POST') {
    $actor = require_role($pdo, ['manager']);
    require_csrf();
    $supplierId = $invoiceMatch[1];
    $body = request_json();
    $invoice = $body['invoice'] ?? null;
    $lines = is_array($invoice) ? ($invoice['items'] ?? null) : null;
    if (!is_array($invoice) || !is_array($lines) || count($lines) < 1 || count($lines) > 100 ||
        !preg_match('/^[A-Za-z0-9_-]{1,100}$/D', (string)($invoice['id'] ?? '')) ||
        !is_numeric($invoice['paid'] ?? null) || trim((string)($invoice['title'] ?? '')) === '') {
        json_response(['ok'=>false,'error'=>'invalid_supplier_invoice','message'=>'اطلاعات فاکتور خرید معتبر نیست'],422);
    }
    $paidRaw=(float)$invoice['paid'];
    if (!is_finite($paidRaw) || floor($paidRaw)!==$paidRaw || $paidRaw<0 || $paidRaw>100000000000) {
        json_response(['ok'=>false,'error'=>'invalid_supplier_invoice_paid','message'=>'مبلغ پرداختی فاکتور معتبر نیست'],422);
    }
    $total=0; $normalizedLines=[]; $ingredientIds=[];
    foreach ($lines as $line) {
        if (!is_array($line) || !preg_match('/^[A-Za-z0-9_-]{1,100}$/D',(string)($line['ingredientId']??'')) ||
            !is_numeric($line['quantity']??null) || !is_numeric($line['unitCost']??null)) {
            json_response(['ok'=>false,'error'=>'invalid_supplier_invoice_line','message'=>'هر ردیف فاکتور باید ماده اولیه، مقدار و قیمت معتبر داشته باشد'],422);
        }
        $qty=(float)$line['quantity']; $cost=(float)$line['unitCost'];
        if (!is_finite($qty)||$qty<=0||$qty>1000000000||round($qty,3)!==$qty||
            !is_finite($cost)||$cost<=0||floor($cost)!==$cost||$cost>100000000000) {
            json_response(['ok'=>false,'error'=>'invalid_supplier_invoice_line','message'=>'مقدار یا قیمت یکی از اقلام فاکتور معتبر نیست'],422);
        }
        $lineTotal=(int)round($qty*$cost);
        if ($lineTotal<=0 || $lineTotal>100000000000 || $total>100000000000-$lineTotal) {
            json_response(['ok'=>false,'error'=>'supplier_invoice_total_invalid','message'=>'جمع فاکتور از محدوده مجاز بیشتر است'],422);
        }
        $total+=$lineTotal;
        $ingredientIds[]=(string)$line['ingredientId'];
        $normalizedLines[]=['ingredientId'=>(string)$line['ingredientId'],'quantity'=>$qty,'unitCost'=>(int)$cost,'amount'=>$lineTotal];
    }
    if ((float)$paidRaw>$total) json_response(['ok'=>false,'error'=>'supplier_invoice_paid_exceeds_total','message'=>'مبلغ پرداختی نمی‌تواند از جمع فاکتور بیشتر باشد'],422);
    if (count($ingredientIds)!==count(array_unique($ingredientIds))) json_response(['ok'=>false,'error'=>'duplicate_supplier_invoice_ingredient','message'=>'هر ماده اولیه فقط یک‌بار در فاکتور ثبت شود'],422);
    sort($ingredientIds,SORT_STRING);
    try {
        $pdo->beginTransaction();
        $supplierStmt=$pdo->prepare("SELECT payload FROM pos_records WHERE resource='suppliers' AND id=? FOR UPDATE");
        $supplierStmt->execute([$supplierId]); $supplierRaw=$supplierStmt->fetchColumn();
        $supplier=is_string($supplierRaw)?json_decode($supplierRaw,true):null;
        if (!is_array($supplier)||empty($supplier['active'])) {
            $pdo->rollBack(); json_response(['ok'=>false,'error'=>'supplier_not_found','message'=>'برای ثبت فاکتور باید تأمین‌کننده فعال باشد'],404);
        }
        $receiptResult = apply_supplier_ingredient_receipts($pdo, $normalizedLines, (int)$actor['id']);
        if (!$receiptResult['ok']) {
            $pdo->rollBack();
            $error = (string)($receiptResult['error'] ?? '');
            $status = $error === 'ingredient_not_found' ? 404 : 409;
            json_response([
                'ok' => false,
                'error' => $error ?: 'supplier_inventory_receipt_failed',
                'message' => $error === 'ingredient_not_found'
                    ? 'یکی از اقلام فاکتور در انبار پیدا نشد'
                    : 'موجودی یا بهای یکی از مواد اولیه معتبر نیست',
            ], $status);
        }
        $normalizedLines = $receiptResult['lines'];
        $currentBalance=max(0,(int)($supplier['balance']??0));
        $paid=(int)$paidRaw; $balance=max(0,$currentBalance+$total-$paid);
        $supplier['balance']=$balance;
        $now=new DateTimeImmutable('now',new DateTimeZone('Asia/Tehran'));
        $record=[
            'id'=>(string)$invoice['id'],'supplierId'=>$supplierId,'kind'=>'purchase',
            'title'=>substr(trim((string)$invoice['title']),0,160),'amount'=>$total,'paid'=>$paid,
            'note'=>substr(trim((string)($invoice['note']??'')),0,1000),
            'invoiceNumber'=>substr(trim((string)($invoice['invoiceNumber']??'')),0,80),
            'items'=>$normalizedLines,'date'=>$now->format('Y-m-d'),'createdAt'=>$now->format('c'),
        ];
        $insert=$pdo->prepare("INSERT INTO pos_records (id,resource,payload,updated_by) VALUES (?,'supplier_purchases',?,?)");
        $insert->execute([$record['id'],json_encode($record,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),(int)$actor['id']]);
        $updateSupplier=$pdo->prepare("UPDATE pos_records SET payload=?,updated_by=? WHERE resource='suppliers' AND id=?");
        $updateSupplier->execute([json_encode($supplier,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),(int)$actor['id'],$supplierId]);
        audit($pdo,(int)$actor['id'],'supplier_invoice_recorded','supplier',$supplierId,['invoice_id'=>$record['id'],'amount'=>$total,'paid'=>$paid,'items'=>count($normalizedLines),'balance'=>$balance]);
        $pdo->commit();
        json_response(['ok'=>true,'item'=>$record,'supplier'=>$supplier]);
    } catch(Throwable $e) {
        if($pdo->inTransaction())$pdo->rollBack();
        error_log('[PersiaCoder POS] Supplier invoice failed: '.$e->getMessage());
        json_response(['ok'=>false,'error'=>'supplier_invoice_failed','message'=>'ثبت فاکتور و ورود اقلام انجام نشد'],500);
    }
}

if (preg_match('#^/suppliers/([A-Za-z0-9_-]+)/purchases$#D', $path, $supplierMatch) && $method === 'POST') {
    $actor = require_role($pdo, ['manager']);
    require_csrf();
    $supplierId = $supplierMatch[1];
    $body = request_json();
    $item = $body['item'] ?? null;
    if (!is_array($item) || !preg_match('/^[A-Za-z0-9_-]{1,100}$/D', (string)($item['id'] ?? '')) ||
        !in_array($item['kind'] ?? '', ['purchase','payment'], true) ||
        trim((string)($item['title'] ?? '')) === '' ||
        !is_numeric($item['amount'] ?? null) || !is_numeric($item['paid'] ?? null)) {
        json_response(['ok'=>false,'error'=>'invalid_supplier_transaction','message'=>'اطلاعات خرید یا پرداخت معتبر نیست'],422);
    }
    $amountRaw=(float)$item['amount']; $paidRaw=(float)$item['paid'];
    if (!is_finite($amountRaw) || !is_finite($paidRaw) || floor($amountRaw)!==$amountRaw || floor($paidRaw)!==$paidRaw ||
        $amountRaw<0 || $paidRaw<0 || $amountRaw>100000000000 || $paidRaw>100000000000 ||
        ($item['kind']==='purchase' && ($amountRaw<=0 || $paidRaw>$amountRaw)) ||
        ($item['kind']==='payment' && ($amountRaw!==0.0 || $paidRaw===0.0))) {
        json_response(['ok'=>false,'error'=>'invalid_supplier_amount','message'=>'مبلغ خرید یا تسویه باید عدد صحیح و معتبر به تومان باشد'],422);
    }
    $amount=(int)$amountRaw; $paid=(int)$paidRaw;
    try {
        $pdo->beginTransaction();
        $supplierStmt=$pdo->prepare("SELECT payload FROM pos_records WHERE resource='suppliers' AND id=? FOR UPDATE");
        $supplierStmt->execute([$supplierId]); $raw=$supplierStmt->fetchColumn();
        $supplier=is_string($raw)?json_decode($raw,true):null;
        if(!is_array($supplier) || ($item['kind']==='purchase' && empty($supplier['active']))) {
            $pdo->rollBack(); json_response(['ok'=>false,'error'=>'supplier_not_found','message'=>'برای خرید جدید باید تأمین‌کننده فعال باشد'],404);
        }
        $currentBalance=max(0,(int)($supplier['balance']??0));
        if($item['kind']==='payment' && $paid>$currentBalance){$pdo->rollBack();json_response(['ok'=>false,'error'=>'supplier_payment_exceeds_balance','message'=>'مبلغ پرداخت از بدهی تأمین‌کننده بیشتر است'],409);}
        $ingredientId=trim((string)($item['ingredientId']??''));
        $ingredientQty=(float)($item['quantity']??0);
        $unitCostRaw=(float)($item['unitCost']??0);
        $ingredientUnitCost=(int)$unitCostRaw;
        if($ingredientId!=='' && (!is_finite($ingredientQty) || $ingredientQty<=0 || $ingredientQty>1000000000 || round($ingredientQty,3)!==$ingredientQty ||
            !is_finite($unitCostRaw) || $unitCostRaw<=0 || floor($unitCostRaw)!==$unitCostRaw || $unitCostRaw>100000000000 ||
            $item['kind']!=='purchase' || $ingredientUnitCost<=0 || abs($amount-(int)round($ingredientQty*$ingredientUnitCost))>max(1,(int)round($amount*0.01)))){
            $pdo->rollBack();json_response(['ok'=>false,'error'=>'invalid_inventory_purchase','message'=>'مقدار یا قیمت ماده اولیه با مبلغ خرید هم‌خوانی ندارد'],422);
        }
        if($ingredientId!==''){
            $receiptResult = apply_supplier_ingredient_receipts($pdo, [[
                'ingredientId' => $ingredientId,
                'quantity' => $ingredientQty,
                'unitCost' => $ingredientUnitCost,
            ]], (int)$actor['id']);
            if (!$receiptResult['ok']) {
                $pdo->rollBack();
                $missing = ($receiptResult['error'] ?? '') === 'ingredient_not_found';
                json_response([
                    'ok' => false,
                    'error' => $missing ? 'ingredient_not_found' : 'invalid_inventory_purchase',
                    'message' => $missing ? 'ماده اولیه انتخاب‌شده پیدا نشد' : 'موجودی یا بهای ماده اولیه معتبر نیست',
                ], $missing ? 404 : 409);
            }
            $receiptLine = $receiptResult['lines'][0];
            $item['ingredientId']=$ingredientId;$item['quantity']=$ingredientQty;$item['unitCost']=$ingredientUnitCost;
            $item['stockAfter']=$receiptLine['stockAfter'];$item['weightedCostAfter']=$receiptLine['weightedCostAfter'];
        }
        $item['supplierId']=$supplierId;
        $tehranNow = new DateTimeImmutable('now', new DateTimeZone('Asia/Tehran'));
        $item['date']=$tehranNow->format('Y-m-d');
        $item['createdAt']=$tehranNow->format('c');
        $balance=max(0,$currentBalance+($item['kind']==='purchase'?$amount-$paid:-$paid));
        $supplier['balance']=$balance;
        $payload=json_encode($item,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
        $insert=$pdo->prepare("INSERT INTO pos_records (id,resource,payload,updated_by) VALUES (?,'supplier_purchases',?,?)");
        $insert->execute([(string)$item['id'],$payload,(int)$actor['id']]);
        $update=$pdo->prepare("UPDATE pos_records SET payload=?,updated_by=? WHERE resource='suppliers' AND id=?");
        $update->execute([json_encode($supplier,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),(int)$actor['id'],$supplierId]);
        audit($pdo,(int)$actor['id'],$item['kind']==='purchase'?'supplier_purchase_recorded':'supplier_payment_recorded','supplier',$supplierId,['amount'=>$amount,'paid'=>$paid,'balance'=>$balance]);
        $pdo->commit();
        json_response(['ok'=>true,'item'=>$item,'supplier'=>$supplier]);
    } catch(Throwable $e) {
        if($pdo->inTransaction())$pdo->rollBack();
        error_log('[PersiaCoder POS] Supplier transaction failed: '.$e->getMessage());
        json_response(['ok'=>false,'error'=>'supplier_transaction_failed','message'=>'ثبت خرید یا تسویه انجام نشد'],500);
    }
}

if (preg_match('#^/records/([a-z_]+)$#', $path, $m)) {
    $resource = $m[1];
    if (!isset($resourceRoles[$resource])) json_response(['ok' => false, 'error' => 'resource_not_found'], 404);
    $actor = require_user($pdo);
    if ($method !== 'GET' && !in_array($actor['role'], $resourceRoles[$resource], true)) json_response(['ok' => false, 'error' => 'forbidden'], 403);
    if ($resource === 'supplier_purchases' && in_array($method, ['POST','DELETE'], true)) {
        json_response(['ok' => false, 'error' => 'supplier_ledger_read_only', 'message' => 'سوابق خرید و تسویه فقط از مسیر تراکنش امن تأمین‌کننده قابل ثبت هستند'], 405);
    }
    if ($method === 'GET') {
        $q = $pdo->prepare('SELECT payload FROM pos_records WHERE resource = ? ORDER BY created_at ASC');
        $q->execute([$resource]);
        $rows = [];
        foreach ($q->fetchAll() as $row) {
            $v = json_decode((string)$row['payload'], true);
            if (!is_array($v)) continue;
            // Keep SMS gateway credentials server-side, even for manager reads.
            if ($resource === 'settings') {
                unset($v['smsUser'], $v['smsKey'], $v['smsFrom']);
                // Legacy installations may store obsolete stock policies. The POS
                // always warns and permits checkout rather than blocking a sale.
                $v['stockPolicy'] = 'warn_and_allow';
                if (!in_array(($v['inventoryMode'] ?? 'deduct'), ['deduct','manual','sales_only'], true)) {
                    $v['inventoryMode'] = 'deduct';
                }
            }
            $rows[] = $v;
        }
        json_response(['ok' => true, 'items' => $rows]);
    }
    if ($method === 'POST') {
        require_csrf();
        if ($resource === 'discounts' && $actor['role'] !== 'manager') json_response(['ok' => false, 'error' => 'forbidden'], 403);
        if ($resource === 'templates' && $actor['role'] !== 'manager') json_response(['ok' => false, 'error' => 'forbidden'], 403);
        $body = request_json();
        $item = $body['item'] ?? null;
        if (!is_array($item) || !isset($item['id']) || !is_string($item['id']) && !is_int($item['id'])) {
            json_response(['ok' => false, 'error' => 'invalid_item'], 422);
        }
        // Never truncate identifiers: two distinct client IDs must not silently
        // collide into the same MySQL record key.
        $id = (string)$item['id'];
        if ($id === '' || strlen($id) > 100 || !preg_match('/^[A-Za-z0-9_-]+$/D', $id)) {
            json_response(['ok' => false, 'error' => 'invalid_id'], 422);
        }
        // SMS gateway credentials are server-only configuration. Ignore legacy
        // browser fields on writes as well as reads, so they cannot be persisted
        // or echoed back through the generic settings-record endpoint.
        if ($resource === 'settings') {
            unset($item['smsUser'], $item['smsKey'], $item['smsFrom']);
            $legacyStockPolicies = ['block', 'warn_and_allow', 'allow_negative'];
            if (array_key_exists('stockPolicy', $item) &&
                (!is_string($item['stockPolicy']) || !in_array($item['stockPolicy'], $legacyStockPolicies, true))) {
                json_response(['ok' => false, 'error' => 'invalid_stock_policy', 'message' => 'سیاست موجودی انتخاب‌شده معتبر نیست'], 422);
            }
            // Normalize all legacy stock policies to the supported safe behavior:
            // warn the operator, but never block checkout solely for low/zero stock.
            $item['stockPolicy'] = 'warn_and_allow';
            if (!in_array(($item['inventoryMode'] ?? 'deduct'), ['deduct', 'manual', 'sales_only'], true)) $item['inventoryMode'] = 'deduct';
            if (array_key_exists('taxPercent', $item)) {
                if (!is_numeric($item['taxPercent']) || !is_finite((float)$item['taxPercent']) ||
                    (float)$item['taxPercent'] < 0 || (float)$item['taxPercent'] > 100) {
                    json_response(['ok' => false, 'error' => 'invalid_tax_percent', 'message' => 'درصد مالیات باید بین صفر تا صد باشد'], 422);
                }
                $item['taxPercent'] = (float)$item['taxPercent'];
            }
            foreach (['pointsPerToman', 'tomanPerPoint'] as $pointsField) {
                if (array_key_exists($pointsField, $item)) {
                    $pointsValue = filter_var($item[$pointsField], FILTER_VALIDATE_INT);
                    if ($pointsValue === false || $pointsValue < 1 || $pointsValue > 1000000000) {
                        json_response(['ok' => false, 'error' => 'invalid_loyalty_conversion', 'message' => 'نرخ تبدیل امتیاز باید عدد صحیح و حداقل یک باشد'], 422);
                    }
                    $item[$pointsField] = $pointsValue;
                }
            }
        }
        // Supplier balances are ledger-owned. Generic profile edits may change
        // contact fields, but only the transactional purchase/payment endpoint
        // may change the balance.
        $supplierWrite = $resource === 'suppliers' && $actor['role'] === 'manager';
        if ($supplierWrite) {
            $pdo->beginTransaction();
            $supplierCurrentStmt = $pdo->prepare("SELECT payload FROM pos_records WHERE resource = 'suppliers' AND id = ? FOR UPDATE");
            $supplierCurrentStmt->execute([$id]);
            $supplierCurrentRaw = $supplierCurrentStmt->fetchColumn();
            $supplierCurrent = is_string($supplierCurrentRaw) ? json_decode($supplierCurrentRaw, true) : null;
            $item['balance'] = is_array($supplierCurrent) ? max(0, (int)($supplierCurrent['balance'] ?? 0)) : 0;
        }
        $productWrite = $resource === 'products' && $actor['role'] === 'manager';
        if ($productWrite) {
            $productName = trim((string)($item['name'] ?? ''));
            $productNameLength = preg_match_all('/./us', $productName, $productNameChars);
            $productPrice = filter_var($item['price'] ?? null, FILTER_VALIDATE_INT);
            $productCost = filter_var($item['cost'] ?? 0, FILTER_VALIDATE_INT);
            $productActive = $item['active'] ?? true;
            if ($productName === '' || $productNameLength === false || $productNameLength > 160 ||
                $productPrice === false || $productPrice < 0 || $productPrice > 100000000000 ||
                $productCost === false || $productCost < 0 || $productCost > 100000000000 ||
                !in_array($productActive, [true, false, 0, 1, '0', '1'], true)) {
                json_response(['ok' => false, 'error' => 'invalid_product', 'message' => 'نام، قیمت یا وضعیت محصول معتبر نیست'], 422);
            }
            $item['name'] = $productName;
            $item['price'] = (int)$productPrice;
            $item['cost'] = (int)$productCost;
            $item['active'] = in_array($productActive, [true, 1, '1'], true);
            // Product stock is owned by orders and the audited stock-adjustment
            // endpoint. Lock the product before recipe ingredients, matching the
            // order flow's product -> ingredient lock order and preventing stale
            // menu forms from restoring an old stock snapshot.
            $pdo->beginTransaction();
            $currentProductStmt = $pdo->prepare("SELECT payload FROM pos_records WHERE resource = 'products' AND id = ? FOR UPDATE");
            $currentProductStmt->execute([$id]);
            $currentProductRaw = $currentProductStmt->fetchColumn();
            if ($currentProductRaw !== false) {
                $currentProduct = is_string($currentProductRaw) ? json_decode($currentProductRaw, true) : null;
                if (!is_array($currentProduct) ||
                    (array_key_exists('stock', $currentProduct) && (!is_numeric($currentProduct['stock']) || floor((float)$currentProduct['stock']) !== (float)$currentProduct['stock']))) {
                    $pdo->rollBack();
                    json_response(['ok' => false, 'error' => 'product_record_invalid', 'message' => 'اطلاعات موجودی محصول معتبر نیست؛ ابتدا نسخه پشتیبان را بررسی کنید'], 409);
                }
                $item['stock'] = (int)($currentProduct['stock'] ?? 0);
            } else {
                // New products start at zero; opening stock is entered separately.
                $item['stock'] = 0;
            }

            $options = $item['options'] ?? [];
            if (!is_array($options) || count($options) > 30) {
                json_response(['ok' => false, 'error' => 'invalid_product_options', 'message' => 'فهرست گزینه‌های محصول معتبر نیست'], 422);
            }
            $canonicalOptions = [];
            $optionIds = [];
            $optionIngredientIds = [];
            foreach ($options as $option) {
                if (!is_array($option)) {
                    json_response(['ok' => false, 'error' => 'invalid_product_option', 'message' => 'هر گزینه محصول باید اطلاعات معتبر داشته باشد'], 422);
                }
                $optionId = (string)($option['id'] ?? '');
                $optionName = trim((string)($option['name'] ?? ''));
                $optionNameLength = preg_match_all('/./us', $optionName, $optionNameChars);
                $optionPrice = filter_var($option['price'] ?? null, FILTER_VALIDATE_INT);
                if (!preg_match('/^[A-Za-z0-9_-]{1,100}$/D', $optionId) ||
                    in_array($optionId, $optionIds, true) ||
                    $optionName === '' || $optionNameLength === false || $optionNameLength > 120 ||
                    $optionPrice === false || $optionPrice < 0 || $optionPrice > 100000000000) {
                    json_response(['ok' => false, 'error' => 'invalid_product_option', 'message' => 'نام، شناسه یا مبلغ یکی از گزینه‌های محصول معتبر نیست'], 422);
                }
                $optionIds[] = $optionId;
                $canonicalOption = ['id' => $optionId, 'name' => $optionName, 'price' => (int)$optionPrice];
                $optionIngredientId = trim((string)($option['ingredientId'] ?? ''));
                if ($optionIngredientId !== '') {
                    $optionIngredientQty = $option['ingredientQty'] ?? null;
                    if (!preg_match('/^[A-Za-z0-9_-]{1,100}$/D', $optionIngredientId) ||
                        !is_numeric($optionIngredientQty) || !is_finite((float)$optionIngredientQty) ||
                        (float)$optionIngredientQty <= 0 || (float)$optionIngredientQty > 1000000 ||
                        round((float)$optionIngredientQty, 3) !== (float)$optionIngredientQty) {
                        json_response(['ok' => false, 'error' => 'invalid_product_option_ingredient', 'message' => 'ماده اولیه یا مقدار مصرف گزینه محصول معتبر نیست'], 422);
                    }
                    $canonicalOption['ingredientId'] = $optionIngredientId;
                    $canonicalOption['ingredientQty'] = (float)$optionIngredientQty;
                    $optionIngredientIds[] = $optionIngredientId;
                } elseif (isset($option['ingredientQty']) && (float)$option['ingredientQty'] > 0) {
                    json_response(['ok' => false, 'error' => 'invalid_product_option_ingredient', 'message' => 'برای مقدار مصرف گزینه باید ماده اولیه انتخاب شود'], 422);
                }
                $canonicalOptions[] = $canonicalOption;
            }
            $item['options'] = $canonicalOptions;

            $recipe = $item['recipe'] ?? [];
            if (!is_array($recipe) || count($recipe) > 100) {
                json_response(['ok' => false, 'error' => 'invalid_product_recipe', 'message' => 'دستور ساخت محصول معتبر نیست'], 422);
            }
            $recipeIngredientIds = [];
            foreach ($recipe as $recipeLine) {
                if (!is_array($recipeLine) || !is_string($recipeLine['ingredientId'] ?? null) ||
                    !preg_match('/^[A-Za-z0-9_-]{1,100}$/D', $recipeLine['ingredientId']) ||
                    !is_numeric($recipeLine['qty'] ?? null)) {
                    json_response(['ok' => false, 'error' => 'invalid_product_recipe', 'message' => 'هر ردیف دستور ساخت باید ماده اولیه و مقدار معتبر داشته باشد'], 422);
                }
                $quantity = (float)$recipeLine['qty'];
                if (!is_finite($quantity) || $quantity <= 0 || $quantity > 1000000 || round($quantity, 3) !== $quantity) {
                    json_response(['ok' => false, 'error' => 'invalid_product_recipe_quantity', 'message' => 'مقدار هر ماده اولیه باید مثبت و حداکثر سه رقم اعشار باشد'], 422);
                }
                $recipeIngredientIds[] = $recipeLine['ingredientId'];
            }
            if (count($recipeIngredientIds) !== count(array_unique($recipeIngredientIds))) {
                json_response(['ok' => false, 'error' => 'duplicate_product_recipe_ingredient', 'message' => 'هر ماده اولیه فقط یک‌بار در دستور ساخت محصول درج شود'], 422);
            }
            $ingredientIds = array_values(array_unique(array_merge($recipeIngredientIds, $optionIngredientIds)));
            sort($ingredientIds, SORT_STRING);
            $ingredientExists = $pdo->prepare("SELECT id FROM pos_records WHERE resource = 'ingredients' AND id = ? FOR UPDATE");
            foreach ($ingredientIds as $ingredientId) {
                $ingredientExists->execute([$ingredientId]);
                if ($ingredientExists->fetchColumn() === false) {
                    $pdo->rollBack();
                    json_response(['ok' => false, 'error' => 'recipe_ingredient_not_found', 'message' => 'یکی از مواد اولیه دستور ساخت دیگر در انبار وجود ندارد'], 409);
                }
            }
        }
        $ingredientWrite = $resource === 'ingredients' && $actor['role'] === 'manager';
        if ($ingredientWrite) {
            $ingredientName = trim((string)($item['name'] ?? ''));
            $ingredientUnit = trim((string)($item['unit'] ?? ''));
            $ingredientNameLength = preg_match_all('/./us', $ingredientName, $ingredientNameChars);
            $ingredientUnitLength = preg_match_all('/./us', $ingredientUnit, $ingredientUnitChars);
            $requestedMinStock = $item['minStock'] ?? null;
            if ($ingredientName === '' || $ingredientNameLength === false || $ingredientNameLength > 120 ||
                $ingredientUnit === '' || $ingredientUnitLength === false || $ingredientUnitLength > 24 ||
                ($requestedMinStock !== null && (!is_numeric($requestedMinStock) || !is_finite((float)$requestedMinStock) ||
                    (float)$requestedMinStock < 0 || (float)$requestedMinStock > 1000000 ||
                    round((float)$requestedMinStock, 3) !== (float)$requestedMinStock))) {
                json_response(['ok' => false, 'error' => 'invalid_ingredient', 'message' => 'نام، واحد یا حد هشدار ماده اولیه معتبر نیست'], 422);
            }
            $item['name'] = $ingredientName;
            $item['unit'] = $ingredientUnit;
            if ($requestedMinStock !== null) $item['minStock'] = (float)$requestedMinStock;
            $pdo->beginTransaction();
            $currentIngredientStmt = $pdo->prepare("SELECT payload FROM pos_records WHERE resource = 'ingredients' AND id = ? FOR UPDATE");
            $currentIngredientStmt->execute([$id]);
            $currentIngredientRaw = $currentIngredientStmt->fetchColumn();
            if ($currentIngredientRaw !== false) {
                $currentIngredient = is_string($currentIngredientRaw) ? json_decode($currentIngredientRaw, true) : null;
                if (!is_array($currentIngredient)) {
                    $pdo->rollBack();
                    json_response(['ok' => false, 'error' => 'ingredient_record_invalid', 'message' => 'اطلاعات ماده اولیه معتبر نیست؛ ابتدا نسخه پشتیبان را بررسی کنید'], 409);
                }
                // Stock changes must go through the audited /ingredients/{id}/stock
                // endpoint; supplier receipts alone may update weighted unit cost.
                if (!array_key_exists('minStock', $item)) {
                    $item['minStock'] = max(0, (float)($currentIngredient['minStock'] ?? 5));
                }
                foreach (['stock', 'costPerUnit', 'cost', 'unitCost'] as $protectedField) {
                    if (array_key_exists($protectedField, $currentIngredient)) {
                        $item[$protectedField] = $currentIngredient[$protectedField];
                    } else {
                        unset($item[$protectedField]);
                    }
                }
            } else {
                // New ingredients always start with zero stock and zero valuation.
                // Initial stock must be entered through the audited adjustment flow.
                $item['stock'] = 0;
                if (!array_key_exists('minStock', $item)) $item['minStock'] = 5;
                $item['costPerUnit'] = 0;
                unset($item['cost'], $item['unitCost']);
            }
        }
        $discountWrite = $resource === 'discounts' && $actor['role'] === 'manager';
        if ($discountWrite) {
            $code = strtoupper(trim((string)($item['code'] ?? '')));
            $type = (string)($item['type'] ?? '');
            $value = $item['value'] ?? null;
            $audience = (string)($item['audience'] ?? 'all');
            $startsAt = trim((string)($item['startsAt'] ?? ''));
            $endsAt = trim((string)($item['endsAt'] ?? ''));
            $integerFields = [];
            foreach (['maxDiscount', 'minOrder', 'maxUses', 'perCustomer'] as $field) {
                $parsed = filter_var($item[$field] ?? 0, FILTER_VALIDATE_INT);
                if ($parsed === false || $parsed < 0 || $parsed > 100000000000) {
                    json_response(['ok' => false, 'error' => 'invalid_discount_config', 'message' => 'مقادیر محدودیت کد تخفیف معتبر نیست'], 422);
                }
                $integerFields[$field] = $parsed;
            }
            $validDate = static function(string $date): bool {
                if ($date === '') return true;
                if (!preg_match('/^\\d{4}-\\d{2}-\\d{2}$/D', $date)) return false;
                $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
                return $parsed instanceof DateTimeImmutable && $parsed->format('Y-m-d') === $date;
            };
            if (!preg_match('/^[A-Z0-9_-]{1,64}$/D', $code) ||
                !in_array($type, ['percent', 'fixed'], true) ||
                !is_numeric($value) || !is_finite((float)$value) || (float)$value <= 0 ||
                ($type === 'percent' && (float)$value > 100) ||
                !in_array($audience, ['all', 'club', 'bronze', 'silver', 'gold', 'platinum'], true) ||
                !$validDate($startsAt) || !$validDate($endsAt) ||
                ($startsAt !== '' && $endsAt !== '' && $endsAt < $startsAt)) {
                json_response(['ok' => false, 'error' => 'invalid_discount_config', 'message' => 'کد، نوع، مقدار، مخاطب یا بازه اعتبار تخفیف معتبر نیست'], 422);
            }
            $item['code'] = $code;
            $item['value'] = (float)$value;
            foreach ($integerFields as $field => $parsed) $item[$field] = $parsed;
            $item['audience'] = $audience;
            $item['startsAt'] = $startsAt;
            $item['endsAt'] = $endsAt;
            $pdo->beginTransaction();
            $discountRows = $pdo->query("SELECT id, payload FROM pos_records WHERE resource = 'discounts' FOR UPDATE")->fetchAll();
            $existingUsedCount = 0;
            foreach ($discountRows as $discountRow) {
                $existing = json_decode((string)$discountRow['payload'], true);
                if (!is_array($existing)) continue;
                if ((string)$discountRow['id'] === $id) {
                    $existingUsedCount = max(0, (int)($existing['usedCount'] ?? 0));
                    continue;
                }
                if (strtoupper(trim((string)($existing['code'] ?? ''))) === $code) {
                    $pdo->rollBack();
                    json_response(['ok' => false, 'error' => 'duplicate_discount_code', 'message' => 'این کد تخفیف قبلاً ثبت شده است'], 409);
                }
            }
            $item['usedCount'] = $existingUsedCount;
        }
        $expenseCategoryWrite = $resource === 'expense_categories' && $actor['role'] === 'manager';
        if ($expenseCategoryWrite) {
            $name = trim((string)($item['name'] ?? ''));
            $nameCharCount = preg_match_all('/./us', $name, $nameChars);
            if ($name === '' || $nameCharCount === false || $nameCharCount > 80) {
                json_response(['ok' => false, 'error' => 'invalid_expense_category', 'message' => 'نام دسته هزینه باید بین ۱ تا ۸۰ نویسه معتبر باشد'], 422);
            }
            $item['name'] = $name;
            $pdo->beginTransaction();
            $duplicate = $pdo->prepare("SELECT 1 FROM pos_records WHERE resource = 'expense_categories' AND id <> ? AND JSON_UNQUOTE(JSON_EXTRACT(payload, '$.name')) = ? LIMIT 1");
            $duplicate->execute([$id, $name]);
            if ($duplicate->fetchColumn() !== false) {
                $pdo->rollBack();
                json_response(['ok' => false, 'error' => 'duplicate_expense_category', 'message' => 'دسته‌ای با این نام وجود دارد'], 409);
            }
            $currentCategoryStmt = $pdo->prepare("SELECT payload FROM pos_records WHERE resource = 'expense_categories' AND id = ? FOR UPDATE");
            $currentCategoryStmt->execute([$id]);
            $currentCategoryRaw = $currentCategoryStmt->fetchColumn();
            $currentCategory = is_string($currentCategoryRaw) ? json_decode($currentCategoryRaw, true) : null;
            if (is_array($currentCategory)) {
                $oldName = trim((string)($currentCategory['name'] ?? ''));
                if ($oldName !== '' && $oldName !== $name) {
                    $renameExpenses = $pdo->prepare("UPDATE pos_records SET payload = JSON_SET(payload, '$.category', ?), updated_by = ? WHERE resource = 'expenses' AND JSON_UNQUOTE(JSON_EXTRACT(payload, '$.category')) = ?");
                    $renameExpenses->execute([$name, (int)$actor['id'], $oldName]);
                }
            }
        }
        // Cashiers may maintain customer contact details, but loyalty balances
        // are server-owned and must never be writable through generic CRUD.
        $cashierCustomerWrite = $resource === 'customers' && $actor['role'] === 'cashier';
        if ($cashierCustomerWrite) {
            $pdo->beginTransaction();
            $currentCustomer = $pdo->prepare("SELECT payload FROM pos_records WHERE resource = 'customers' AND id = ? FOR UPDATE");
            $currentCustomer->execute([$id]);
            $currentPayload = $currentCustomer->fetchColumn();
            $current = is_string($currentPayload) ? json_decode($currentPayload, true) : null;
            if (is_array($current)) {
                foreach (['points', 'totalSpent', 'visits', 'createdAt'] as $serverField) {
                    if (array_key_exists($serverField, $current)) $item[$serverField] = $current[$serverField];
                    else unset($item[$serverField]);
                }
            } else {
                $item['points'] = 0;
                $item['totalSpent'] = 0;
                $item['visits'] = 0;
                $item['createdAt'] = gmdate('c');
            }
        }
        $payload = json_encode($item, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if (strlen($payload) > 262144) {
            if (($cashierCustomerWrite || $supplierWrite || $discountWrite || $expenseCategoryWrite || $ingredientWrite || $productWrite) && $pdo->inTransaction()) $pdo->rollBack();
            json_response(['ok' => false, 'error' => 'record_too_large', 'message' => 'حجم اطلاعات ارسالی بیش از حد مجاز است'], 413);
        }
        $q = $pdo->prepare('INSERT INTO pos_records (id, resource, payload, updated_by) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE payload = VALUES(payload), updated_by = VALUES(updated_by)');
        $q->execute([$id, $resource, $payload, (int)$actor['id']]);
        audit($pdo, (int)$actor['id'], 'record_saved', $resource, $id);
        if ($cashierCustomerWrite || $supplierWrite || $discountWrite || $expenseCategoryWrite || $ingredientWrite || $productWrite) $pdo->commit();
        $priceSync=null;
        if($productWrite){
            try { $priceSync=threefood_wc_push_authoritative_prices($pdo,$config,(int)$actor['id'],$id); }
            catch(Throwable $syncError) {
                error_log('[PersiaCoder POS] Product saved but immediate WooCommerce price sync failed: '.$syncError->getMessage());
                $priceSync=['source'=>'pos','updated'=>0,'failed'=>1,'items'=>[['posProductId'=>$id,'result'=>'failed','detail'=>$syncError->getMessage()]]];
            }
        }
        json_response(['ok' => true, 'item' => $item, 'woocommercePriceSync'=>$priceSync], 201);
    }
    if ($method === 'DELETE') {
        // Cashiers may maintain customer details during checkout, but destructive
        // record removal remains a manager-only operation.
        if ($resource === 'customers' && $actor['role'] !== 'manager') {
            json_response(['ok' => false, 'error' => 'forbidden'], 403);
        }
        require_csrf();
        $id = (string)($_GET['id'] ?? '');
        if ($id === '' || strlen($id) > 100) json_response(['ok' => false, 'error' => 'invalid_id'], 422);
        if ($resource === 'suppliers') {
            $history = $pdo->prepare("SELECT 1 FROM pos_records WHERE resource = 'supplier_purchases' AND JSON_UNQUOTE(JSON_EXTRACT(payload, '$.supplierId')) = ? LIMIT 1");
            $history->execute([$id]);
            if ($history->fetchColumn() !== false) {
                json_response(['ok' => false, 'error' => 'supplier_has_ledger_history', 'message' => 'تأمین‌کننده دارای سابقه خرید یا تسویه است؛ به‌جای حذف، آن را غیرفعال کنید'], 409);
            }
        }
        $productDelete = $resource === 'products';
        if ($productDelete) {
            // Serialize deletion with checkout/edit/cancel operations that lock the
            // product row. A product referenced by any historical order or ledger
            // effect must remain available for safe edits and reversals.
            $pdo->beginTransaction();
            $productLock = $pdo->prepare("SELECT id FROM pos_records WHERE resource = 'products' AND id = ? FOR UPDATE");
            $productLock->execute([$id]);
            $productExists = $productLock->fetchColumn() !== false;
            if ($productExists) {
                $orderUsage = $pdo->prepare("SELECT 1 FROM pos_orders WHERE JSON_SEARCH(items, 'one', ?, NULL, '$[*].productId') IS NOT NULL LIMIT 1");
                $orderUsage->execute([$id]);
                $ledgerUsage = $pdo->prepare("SELECT 1 FROM pos_order_effects WHERE effect_type = 'product' AND resource_id = ? LIMIT 1");
                $ledgerUsage->execute([$id]);
                $recipeChildUsage = $pdo->prepare("SELECT 1 FROM pos_records WHERE resource = 'products' AND id <> ? AND JSON_UNQUOTE(JSON_EXTRACT(payload, '$.recipeParentProductId')) = ? LIMIT 1");
                $recipeChildUsage->execute([$id, $id]);
                $linksRaw = $pdo->query("SELECT payload FROM pos_records WHERE resource = 'system_meta' AND id = 'woocommerce_product_links' LIMIT 1")->fetchColumn();
                $links = is_string($linksRaw) ? json_decode($linksRaw, true) : [];
                $isWooCommerceLinked = false;
                if (is_array($links)) {
                    foreach ($links as $link) {
                        if (is_array($link) && (string)($link['posProductId'] ?? '') === $id) {
                            $isWooCommerceLinked = true;
                            break;
                        }
                    }
                }
                if ($orderUsage->fetchColumn() !== false || $ledgerUsage->fetchColumn() !== false || $recipeChildUsage->fetchColumn() !== false || $isWooCommerceLinked) {
                    $pdo->rollBack();
                    json_response(['ok' => false, 'error' => 'product_has_history', 'message' => 'این محصول در سفارش‌ها، سوابق موجودی یا اتصال ووکامرس استفاده شده است؛ به‌جای حذف، آن را غیرفعال کنید'], 409);
                }
            }
        }
        if ($resource === 'ingredients') {
            $recipeUsage = $pdo->prepare("SELECT 1 FROM pos_records WHERE resource = 'products' AND (JSON_SEARCH(payload, 'one', ?, NULL, '$.recipe[*].ingredientId') IS NOT NULL OR JSON_SEARCH(payload, 'one', ?, NULL, '$.options[*].ingredientId') IS NOT NULL) LIMIT 1");
            $recipeUsage->execute([$id, $id]);
            $ledgerUsage = $pdo->prepare("SELECT 1 FROM pos_records WHERE resource = 'supplier_purchases' AND (JSON_UNQUOTE(JSON_EXTRACT(payload, '$.ingredientId')) = ? OR JSON_SEARCH(payload, 'one', ?, NULL, '$.items[*].ingredientId') IS NOT NULL) LIMIT 1");
            $ledgerUsage->execute([$id, $id]);
            $orderUsage = $pdo->prepare("SELECT 1 FROM pos_order_effects WHERE effect_type = 'ingredient' AND resource_id = ? LIMIT 1");
            $orderUsage->execute([$id]);
            if ($recipeUsage->fetchColumn() !== false || $ledgerUsage->fetchColumn() !== false || $orderUsage->fetchColumn() !== false) {
                json_response(['ok' => false, 'error' => 'ingredient_has_history', 'message' => 'این ماده اولیه در دستور ساخت، افزودنی محصول یا سوابق انبار/سفارش استفاده شده است و قابل حذف نیست'], 409);
            }
        }
        if ($resource === 'expense_categories') {
            $categoryStmt = $pdo->prepare("SELECT payload FROM pos_records WHERE resource = 'expense_categories' AND id = ?");
            $categoryStmt->execute([$id]);
            $categoryRaw = $categoryStmt->fetchColumn();
            $category = is_string($categoryRaw) ? json_decode($categoryRaw, true) : null;
            $categoryName = is_array($category) ? trim((string)($category['name'] ?? '')) : '';
            if ($categoryName !== '') {
                $usage = $pdo->prepare("SELECT 1 FROM pos_records WHERE resource = 'expenses' AND JSON_UNQUOTE(JSON_EXTRACT(payload, '$.category')) = ? LIMIT 1");
                $usage->execute([$categoryName]);
                if ($usage->fetchColumn() !== false) {
                    json_response(['ok' => false, 'error' => 'expense_category_in_use', 'message' => 'این دسته در سوابق هزینه استفاده شده است؛ ابتدا هزینه‌های مرتبط را به دسته دیگری منتقل کنید'], 409);
                }
            }
        }
        $q = $pdo->prepare('DELETE FROM pos_records WHERE resource = ? AND id = ?');
        $q->execute([$resource, $id]);
        audit($pdo, (int)$actor['id'], 'record_deleted', $resource, $id);
        if ($productDelete) $pdo->commit();
        json_response(['ok' => true]);
    }
}

