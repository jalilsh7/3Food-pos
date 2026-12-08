<?php
// Report API module loaded in the shared dispatcher scope.
if ($method === 'GET' && $path === '/reports/summary') {
    $actor = require_user($pdo);
    $reportPermissions = get_role_permissions($pdo, (string)$actor['role']);
    if (!in_array('reports', $reportPermissions, true) && !in_array('dashboard', $reportPermissions, true)) {
        json_response(['ok'=>false,'error'=>'forbidden_permission','message'=>'دسترسی به گزارش‌ها برای این نقش فعال نیست'],403);
    }
    $tehranNow = new DateTimeImmutable('now', new DateTimeZone('Asia/Tehran'));
    $from = (string)($_GET['from'] ?? $tehranNow->modify('first day of this month')->format('Y-m-d'));
    $to = (string)($_GET['to'] ?? $tehranNow->format('Y-m-d'));
    if (!preg_match('/^\\d{4}-\\d{2}-\\d{2}$/D', $from) || !preg_match('/^\\d{4}-\\d{2}-\\d{2}$/D', $to)) {
        json_response(['ok'=>false,'error'=>'invalid_report_range','message'=>'بازه تاریخ گزارش معتبر نیست'],422);
    }
    $fromDate = DateTimeImmutable::createFromFormat('!Y-m-d', $from);
    $toDate = DateTimeImmutable::createFromFormat('!Y-m-d', $to);
    if (!$fromDate || !$toDate || $toDate < $fromDate || $toDate->diff($fromDate)->days > 366) {
        json_response(['ok'=>false,'error'=>'invalid_report_range','message'=>'بازه گزارش حداکثر ۳۶۶ روز و باید معتبر باشد'],422);
    }
    $ordersStmt = $pdo->prepare("SELECT id, order_number, status, payment_method, items, totals, created_at FROM pos_orders WHERE created_at >= ? AND created_at < DATE_ADD(?, INTERVAL 1 DAY) ORDER BY created_at ASC");
    $tehran = new DateTimeZone('Asia/Tehran'); $utc = new DateTimeZone('UTC');
    $fromUtc = (new DateTimeImmutable($from . ' 00:00:00', $tehran))->setTimezone($utc)->format('Y-m-d H:i:s');
    $toUtc = (new DateTimeImmutable($to . ' 00:00:00', $tehran))->modify('+1 day')->setTimezone($utc)->format('Y-m-d H:i:s');
    $ordersStmt = $pdo->prepare('SELECT id, order_number, status, payment_method, items, totals, created_at FROM pos_orders WHERE created_at >= ? AND created_at < ? ORDER BY created_at ASC');
    $ordersStmt->execute([$fromUtc, $toUtc]);
    $orders = $ordersStmt->fetchAll();
    $products = []; $categoryNames=[]; $byCategory=[];
    foreach ($pdo->query("SELECT id,payload FROM pos_records WHERE resource='categories'")->fetchAll() as $row) { $category=json_decode((string)$row['payload'],true); if(is_array($category))$categoryNames[(string)$row['id']]=(string)($category['name']??'بدون دسته'); }
    foreach ($pdo->query("SELECT id,payload FROM pos_records WHERE resource='products'")->fetchAll() as $row) {
        $p = json_decode((string)$row['payload'], true);
        if (is_array($p)) $products[(string)$row['id']] = $p;
    }
    $sales=0; $count=0; $cancelled=0; $cost=0; $taxCollected=0; $discountsTotal=0; $daily=[]; $byPayment=['cash'=>0,'card'=>0,'online'=>0]; $byProduct=[];
    foreach ($orders as $order) {
        if ($order['status'] === 'cancelled') { $cancelled++; continue; }
        $totals=json_decode((string)$order['totals'],true) ?: [];
        $total=(int)($totals['total']??0); $tax=(int)($totals['tax']??0); $discount=(int)($totals['tierDiscount']??0)+(int)($totals['codeDiscount']??0)+(int)($totals['pointsDiscount']??0); $revenue=max(0,(int)($totals['subtotal']??$total)-$discount); $sales+=$revenue; $taxCollected+=$tax; $discountsTotal+=$discount; $count++;
        $payment=(string)($order['payment_method']??'cash'); if(isset($byPayment[$payment])) $byPayment[$payment]+=$total;
        $day=(new DateTimeImmutable((string)$order['created_at'],new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Asia/Tehran'))->format('Y-m-d'); $daily[$day]=($daily[$day]??0)+$revenue;
        $items=json_decode((string)$order['items'],true) ?: [];
        foreach($items as $line){
            if(!is_array($line)) continue;
            $productId=(string)($line['productId']??''); $qty=max(0,(int)($line['qty']??0));
            $name=(string)($line['name']??'محصول'); $unit=(int)($line['unitPrice']??0);
            $byProduct[$name]??=['quantity'=>0,'revenue'=>0]; $byProduct[$name]['quantity']+=$qty; $byProduct[$name]['revenue']+=$unit*$qty;
            $categoryId=(string)($products[$productId]['categoryId']??'');$categoryName=$categoryNames[$categoryId]??'بدون دسته';$byCategory[$categoryName]??=['quantity'=>0,'revenue'=>0];$byCategory[$categoryName]['quantity']+=$qty;$byCategory[$categoryName]['revenue']+=$unit*$qty;
            $cost += max(0,(int)($line['unitCost']??($products[$productId]['cost']??0)))*$qty;
        }
    }
    $expenseStmt=$pdo->query("SELECT payload FROM pos_records WHERE resource='expenses' UNION ALL SELECT payload FROM pos_data_archive WHERE resource='expenses'");
    $expenseStmt->execute(); $expenses=[]; $expenseTotal=0; $expenseGroups=[];
    foreach($expenseStmt->fetchAll(PDO::FETCH_COLUMN) as $raw){
        $e=json_decode((string)$raw,true); if(!is_array($e)) continue;
        $date=(string)($e['date']??''); if($date<$from||$date>$to) continue;
        $amount=max(0,(int)($e['amount']??0));
        $category=(string)($e['category']??'سایر هزینه‌ها');
        // Raw-material purchases increase inventory; consumed ingredient cost is counted in COGS above.
        if ($category !== 'مواد اولیه') $expenseTotal += $amount;
        $expenseGroups[$category]=($expenseGroups[$category]??0)+$amount;
        $expenses[]=['id'=>(string)($e['id']??''),'title'=>(string)($e['title']??''),'amount'=>$amount,'category'=>$category,'date'=>$date];
    }
    ksort($daily); ksort($expenseGroups); uasort($byProduct,static fn($a,$b)=>$b['quantity']<=>$a['quantity']); uasort($byCategory,static fn($a,$b)=>$b['revenue']<=>$a['revenue']);
    $monthly=[];
    foreach($daily as $day=>$value){$month=substr((string)$day,0,7);$monthly[$month]=($monthly[$month]??0)+$value;}
    ksort($monthly);
    $inventoryPurchases=0;
    foreach($pdo->query("SELECT payload FROM pos_records WHERE resource='supplier_purchases'")->fetchAll(PDO::FETCH_COLUMN) as $rawPurchase){$purchase=json_decode((string)$rawPurchase,true);$purchaseDate=(string)($purchase['date']??'');if(is_array($purchase)&&$purchaseDate>=$from&&$purchaseDate<=$to&&($purchase['kind']??'')==='purchase'&&!empty($purchase['ingredientId']))$inventoryPurchases+=(int)($purchase['amount']??0);}
    $inventoryPurchases+=array_sum(array_map(static fn($e)=>($e['category']??'')==='مواد اولیه'?(int)($e['amount']??0):0,$expenses));
    $consumptionStmt=$pdo->prepare("SELECT consumed.resource_id, consumed.quantity, r.payload
        FROM (
            SELECT e.resource_id, SUM(e.quantity) AS quantity
            FROM pos_order_effects e
            INNER JOIN pos_orders o ON o.id=e.order_id
            WHERE e.effect_type='ingredient' AND e.reversed_at IS NULL AND o.status<>'cancelled'
              AND o.created_at>=? AND o.created_at<?
            GROUP BY e.resource_id
        ) consumed
        LEFT JOIN pos_records r ON r.resource='ingredients' AND r.id=consumed.resource_id
        ORDER BY consumed.quantity DESC");
    $consumptionStmt->execute([$fromUtc,$toUtc]);
    $inventoryConsumption=[];
    foreach($consumptionStmt->fetchAll() as $consumed){
        $ingredient=is_string($consumed['payload']??null)?json_decode((string)$consumed['payload'],true):null;
        $inventoryConsumption[]=[
            'ingredient_id'=>(string)$consumed['resource_id'],
            'name'=>is_array($ingredient)?(string)($ingredient['name']??'ماده اولیه حذف‌شده'):'ماده اولیه حذف‌شده',
            'quantity'=>round((float)$consumed['quantity'],3),
            'unit'=>is_array($ingredient)?(string)($ingredient['unit']??''):'',
        ];
    }
    $lowStock=[]; $allInventory=[]; $inventoryValue=0;
    foreach($pdo->query("SELECT payload FROM pos_records WHERE resource='ingredients'")->fetchAll(PDO::FETCH_COLUMN) as $raw){
        $ingredient=json_decode((string)$raw,true);if(!is_array($ingredient))continue;
        $stock=(float)($ingredient['stock']??0);$min=(float)($ingredient['minStock']??0);$unitCost=(float)($ingredient['costPerUnit']??0);
        $value=max(0,$stock)*max(0,$unitCost);$inventoryValue+=$value;
        $inventoryRow=['name'=>(string)($ingredient['name']??''),'stock'=>$stock,'minStock'=>$min,'unit'=>(string)($ingredient['unit']??''),'costPerUnit'=>$unitCost,'value'=>round($value)];
        $allInventory[]=$inventoryRow;
        if($stock<=$min)$lowStock[]=$inventoryRow;
    }
    $customerRows=[];
    foreach($pdo->query("SELECT payload FROM pos_records WHERE resource='customers'")->fetchAll(PDO::FETCH_COLUMN) as $raw){
        $customer=json_decode((string)$raw,true);if(!is_array($customer))continue;
        $customerRows[]=['name'=>(string)($customer['name']??''),'phone'=>(string)($customer['phone']??''),'totalSpent'=>(int)($customer['totalSpent']??0),'visits'=>(int)($customer['visits']??0),'points'=>(int)($customer['points']??0)];
    }
    usort($customerRows,static fn($a,$b)=>$b['totalSpent']<=>$a['totalSpent']);
    json_response(['ok'=>true,'range'=>['from'=>$from,'to'=>$to],'sales'=>$sales,'orders'=>$count,'cancelled'=>$cancelled,'average_order'=>$count?intdiv($sales,$count):0,'tax_collected'=>$taxCollected,'discounts'=>$discountsTotal,'cost_of_goods'=>$cost,'expenses'=>$expenseTotal,'inventory_purchases'=>$inventoryPurchases,'gross_profit'=>$sales-$cost,'net_profit'=>$sales-$cost-$expenseTotal,'daily'=>array_map(static fn($d,$v)=>['date'=>$d,'sales'=>$v],array_keys($daily),array_values($daily)),'monthly'=>array_map(static fn($m,$v)=>['month'=>$m,'sales'=>$v],array_keys($monthly),array_values($monthly)),'payments'=>$byPayment,'products'=>array_slice(array_map(static fn($name,$v)=>['name'=>$name]+$v,array_keys($byProduct),array_values($byProduct)),0,100),'all_products'=>array_map(static fn($name,$v)=>['name'=>$name]+$v,array_keys($byProduct),array_values($byProduct)),'product_categories'=>array_map(static fn($name,$v)=>['name'=>$name]+$v,array_keys($byCategory),array_values($byCategory)),'expense_categories'=>$expenseGroups,'expense_items'=>$expenses,'inventory'=>['value'=>round($inventoryValue),'low_stock_count'=>count($lowStock)],'inventory_items'=>$allInventory,'inventory_consumption'=>$inventoryConsumption,'low_stock'=>$lowStock,'top_customers'=>array_slice($customerRows,0,20),'all_customers'=>$customerRows]);
}
