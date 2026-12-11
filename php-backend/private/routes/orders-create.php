<?php
// Order route module loaded in the shared API dispatcher scope.
if ($method === 'POST' && $path === '/orders') {
    $actor = require_role($pdo, ['manager','cashier']);
    require_csrf();
    $body = request_json();
    $items = $body['items'] ?? null;
    $totals = $body['totals'] ?? null;
    $idempotencyKey = isset($body['idempotencyKey']) && is_string($body['idempotencyKey'])
        ? strtolower(trim($body['idempotencyKey']))
        : '';
    if (!preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[1-8][a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/D', $idempotencyKey)) {
        json_response(['ok' => false, 'error' => 'invalid_idempotency_key', 'message' => 'شناسه یکتای ثبت سفارش معتبر نیست؛ دوباره تلاش کنید'], 422);
    }
    $requestHash = hash('sha256', json_encode([
        'items' => $items,
        'totals' => $totals,
        'customer' => $body['customer'] ?? null,
        'discountCode' => strtoupper(trim((string)($body['discountCode'] ?? ''))),
        'note' => $body['note'] ?? null,
        'guestName' => $body['guestName'] ?? null,
        'guestPhone' => $body['guestPhone'] ?? null,
        'payment' => $body['payment'] ?? 'cash',
        'terminalPaymentId' => $body['terminalPaymentId'] ?? null,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    if ($idempotencyKey !== null) {
        $existingStmt = $pdo->prepare('SELECT id, order_number, status, items, totals, request_hash, created_at FROM pos_orders WHERE idempotency_key = ? LIMIT 1');
        $existingStmt->execute([$idempotencyKey]);
        $existing = $existingStmt->fetch();
        if (is_array($existing)) {
            if (!hash_equals((string)$existing['request_hash'], $requestHash)) {
                json_response(['ok' => false, 'error' => 'idempotency_conflict', 'message' => 'این شناسه قبلاً برای سفارش دیگری استفاده شده است'], 409);
            }
            json_response(['ok' => true, 'replayed' => true, 'order' => [
                'id' => (string)$existing['id'],
                'orderNumber' => (int)$existing['order_number'],
                'status' => (string)$existing['status'],
                'createdAt' => (new DateTimeImmutable((string)$existing['created_at'], new DateTimeZone('UTC')))->format('Y-m-d\\TH:i:s\\Z'),
                'items' => json_decode((string)$existing['items'], true) ?: [],
                'totals' => json_decode((string)$existing['totals'], true) ?: [],
            ]]);
        }
    }
    if (!is_array($items) || count($items) < 1 || count($items) > 100 || !is_array($totals)) json_response(['ok' => false, 'error' => 'invalid_order', 'message' => 'اقلام یا مبلغ سفارش معتبر نیست'], 422);
    $serverSubtotal = 0;
    $ingredientNeeds = [];
    $productNeeds = [];
    $canonicalItems = [];
    $productSnapshots = [];
    $productsById = [];
    $productLookup = $pdo->prepare("SELECT payload FROM pos_records WHERE resource = 'products' AND id = ? LIMIT 1");
    foreach ($items as $line) {
        if (!is_array($line) || !isset($line['productId'], $line['qty']) || !is_numeric($line['qty']) || (float)$line['qty'] <= 0 || (float)$line['qty'] > 999 || floor((float)$line['qty']) !== (float)$line['qty']) {
            json_response(['ok' => false, 'error' => 'invalid_order_item'], 422);
        }
        $productLookup->execute([(string)$line['productId']]);
        $productRaw = $productLookup->fetchColumn();
        $product = is_string($productRaw) ? json_decode($productRaw, true) : null;
        if (!is_array($product) || empty($product['active'])) json_response(['ok' => false, 'error' => 'product_unavailable', 'message' => 'یکی از محصولات سفارش فعال نیست'], 409);
        $productId = (string)$line['productId'];
        $productsById[$productId] = $product;
        $productSnapshots[$productId] = hash('sha256', (string)$productRaw);
        $productNeeds[$productId] = ($productNeeds[$productId] ?? 0) + (int)$line['qty'];
        // Derive ingredient consumption from a validated server-side recipe,
        // Keep route orchestration thin; validation and one-level inheritance live in the recipe service.
        $resolvedRecipe = resolve_order_product_recipe($pdo, $product, $productId);
        if (empty($resolvedRecipe['ok'])) {
            json_response([
                'ok' => false,
                'error' => (string)($resolvedRecipe['error'] ?? 'invalid_product_recipe'),
                'message' => (string)($resolvedRecipe['message'] ?? 'دستور ساخت محصول معتبر نیست'),
            ], 409);
        }
        $recipe = $resolvedRecipe['recipe'];
        if ($resolvedRecipe['parent_id'] !== null) {
            $parentId = $resolvedRecipe['parent_id'];
            $parentRaw = $resolvedRecipe['parent_raw'];
            $parent = $resolvedRecipe['parent'];
            $productSnapshots[$parentId] = hash('sha256', (string)$parentRaw);
            $productsById[$parentId] = $parent;
        }
        $recipeNeedsResult = accumulate_order_recipe_ingredients($ingredientNeeds, $recipe, (int)$line['qty']);
        if (empty($recipeNeedsResult['ok'])) {
            json_response([
                'ok' => false,
                'error' => (string)($recipeNeedsResult['error'] ?? 'invalid_product_recipe'),
                'message' => (string)($recipeNeedsResult['message'] ?? 'دستور ساخت محصول معتبر نیست'),
            ], 409);
        }
        $basePrice = filter_var($product['price'] ?? null, FILTER_VALIDATE_INT);
        if ($basePrice === false || $basePrice < 0) json_response(['ok' => false, 'error' => 'invalid_product_price'], 409);
        $unitPrice = $basePrice;
        $optionResult = accumulate_order_option_ingredients(
            $ingredientNeeds,
            $product['options'] ?? [],
            $line['optionIds'] ?? [],
            (int)$line['qty']
        );
        if (empty($optionResult['ok'])) {
            $optionError = (string)($optionResult['error'] ?? 'invalid_product_option');
            $optionStatus = $optionError === 'invalid_product_option_ingredient' ? 409 : 422;
            json_response([
                'ok' => false,
                'error' => $optionError,
                'message' => (string)($optionResult['message'] ?? ''),
            ], $optionStatus);
        }
        $optionIds = $optionResult['option_ids'];
        $optionLabels = $optionResult['labels'];
        $unitPrice += $optionResult['price_delta'];
        if ($unitPrice < 0 || $unitPrice > 100000000000) json_response(['ok' => false, 'error' => 'invalid_order_item_price'], 422);
        if (isset($line['unitPrice']) && (!is_numeric($line['unitPrice']) || (float)$line['unitPrice'] !== (float)$unitPrice)) json_response(['ok' => false, 'error' => 'price_changed', 'message' => 'قیمت محصول تغییر کرده است؛ سبد را تازه‌سازی کنید'], 409);
        $serverSubtotal += $unitPrice * (int)$line['qty'];
        $clientKey = isset($line['key']) && preg_match('/^[A-Za-z0-9_-]{1,100}$/D', (string)$line['key']) ? (string)$line['key'] : 'line-' . count($canonicalItems);
        $canonicalItems[] = [
            'key' => $clientKey,
            'name' => substr((string)($product['name'] ?? 'محصول'), 0, 160),
            'productId' => $productId,
            'qty' => (int)$line['qty'],
            'unitPrice' => $unitPrice,
            'unitCost' => 0,
            'optionIds' => $optionIds,
            'optionLabels' => $optionLabels,
            'note' => isset($line['note']) ? substr(trim((string)$line['note']), 0, 500) : '',
        ];
    }
    $customer = is_array($body['customer'] ?? null) ? $body['customer'] : [];
    $customerId = isset($customer['id']) ? (string)$customer['id'] : '';
    $customerRecord = null;
    if ($customerId !== '') {
        if (strlen($customerId) > 100 || !preg_match('/^[A-Za-z0-9_-]+$/D', $customerId)) {
            json_response(['ok' => false, 'error' => 'invalid_customer'], 422);
        }
        $customerStmt = $pdo->prepare("SELECT payload FROM pos_records WHERE resource = 'customers' AND id = ? LIMIT 1");
        $customerStmt->execute([$customerId]);
        $customerRaw = $customerStmt->fetchColumn();
        $customerRecord = is_string($customerRaw) ? json_decode($customerRaw, true) : null;
        if (!is_array($customerRecord)) json_response(['ok' => false, 'error' => 'customer_not_found', 'message' => 'مشتری انتخاب‌شده پیدا نشد؛ فهرست مشتریان را تازه‌سازی کنید'], 409);
    }
    $customerName = is_array($customerRecord) ? substr((string)($customerRecord['name'] ?? ''), 0, 160) : null;
    $customerPhone = is_array($customerRecord) ? substr((string)($customerRecord['phone'] ?? ''), 0, 30) : null;
    $guestName = $customerId === '' ? trim((string)($body['guestName'] ?? 'مشتری')) : null;
    $guestPhone = $customerId === '' ? trim((string)($body['guestPhone'] ?? '')) : null;
    $payment = (string)($body['payment'] ?? 'cash');
    $terminalPaymentId = trim((string)($body['terminalPaymentId'] ?? ''));
    if ($payment === 'online') {
        json_response(['ok' => false, 'error' => 'online_payment_unavailable', 'message' => 'پرداخت آنلاین تا اتصال و تأیید واقعی درگاه فعال نیست؛ از پرداخت نقدی یا کارتخوان استفاده کنید'], 409);
    }
    if (!in_array($payment, ['cash','card'], true) || utf8_length($guestName ?? '') > 160 || strlen($guestPhone ?? '') > 30 ||
        ($payment === 'card' && $terminalPaymentId !== '' && !valid_uuid($terminalPaymentId)) || ($payment !== 'card' && $terminalPaymentId !== '')) {
        json_response(['ok' => false, 'error' => 'invalid_order_details', 'message' => 'اطلاعات مشتری یا روش پرداخت معتبر نیست'], 422);
    }
    $discountCode = strtoupper(trim((string)($body['discountCode'] ?? '')));
    if (strlen($discountCode) > 64 || ($discountCode !== '' && !preg_match('/^[A-Z0-9_-]+$/D', $discountCode))) {
        json_response(['ok' => false, 'error' => 'invalid_discount_code'], 422);
    }
    $discountRecordId = null;
    $discountRecord = null;
    if ($discountCode !== '') {
        $discountRows = $pdo->query("SELECT id, payload FROM pos_records WHERE resource = 'discounts'")->fetchAll();
        foreach ($discountRows as $discountRow) {
            $candidate = json_decode((string)$discountRow['payload'], true);
            if (is_array($candidate) && strtoupper(trim((string)($candidate['code'] ?? ''))) === $discountCode) {
                $discountRecordId = (string)$discountRow['id'];
                $discountRecord = $candidate;
                break;
            }
        }
        if (!is_array($discountRecord)) json_response(['ok' => false, 'error' => 'discount_not_found', 'message' => 'کد تخفیف معتبر نیست'], 422);
    }
    $totalFields = ['subtotal', 'tierDiscount', 'codeDiscount', 'pointsDiscount', 'tax', 'total'];
    foreach ($totalFields as $key) {
        if (!isset($totals[$key]) || !is_numeric($totals[$key]) || (float)$totals[$key] < 0 || (float)$totals[$key] > 100000000000 || floor((float)$totals[$key]) !== (float)$totals[$key]) {
            json_response(['ok' => false, 'error' => 'invalid_order_total', 'message' => 'مقادیر مالی سفارش معتبر نیست'], 422);
        }
    }
    if ((int)$totals['subtotal'] !== (int)$serverSubtotal) json_response(['ok' => false, 'error' => 'subtotal_mismatch', 'message' => 'جمع سفارش با قیمت محصولات مطابقت ندارد'], 409);
    $subtotal = (int)$totals['subtotal'];
    $tierDiscount = (int)$totals['tierDiscount'];
    $codeDiscount = (int)$totals['codeDiscount'];
    $pointsDiscount = (int)$totals['pointsDiscount'];
    $discountTotal = $tierDiscount + $codeDiscount + $pointsDiscount;
    $tierSettingsRaw=$pdo->query("SELECT payload FROM pos_records WHERE resource='settings' AND id='main' LIMIT 1")->fetchColumn();
    $tierSettings=is_string($tierSettingsRaw)?json_decode($tierSettingsRaw,true):[];if(!is_array($tierSettings))$tierSettings=[];
    $customerPoints = max(0, (int)($customerRecord['points'] ?? 0));
    $tierRate = loyalty_discount_rate($customerPoints,$tierSettings);
    $expectedTierDiscount = (int)round($subtotal * $tierRate / 100);
    $expectedCodeDiscount = 0;
    if ($discountCode !== '') {
        $discountType = (string)($discountRecord['type'] ?? '');
        $discountValue = (float)($discountRecord['value'] ?? 0);
        $maxDiscount = max(0, (int)($discountRecord['maxDiscount'] ?? 0));
        $minOrder = max(0, (int)($discountRecord['minOrder'] ?? 0));
        $maxUses = max(0, (int)($discountRecord['maxUses'] ?? 0));
        $usedCount = max(0, (int)($discountRecord['usedCount'] ?? 0));
        $perCustomer = max(0, (int)($discountRecord['perCustomer'] ?? 0));
        $today = (new DateTimeImmutable('now', new DateTimeZone('Asia/Tehran')))->format('Y-m-d');
        $startsAt = trim((string)($discountRecord['startsAt'] ?? ''));
        $endsAt = trim((string)($discountRecord['endsAt'] ?? ''));
        $audience = (string)($discountRecord['audience'] ?? 'all');
        $tier = loyalty_tier($customerPoints,$tierSettings);
        if (!in_array($discountType, ['percent','fixed'], true) || !is_finite($discountValue) || $discountValue <= 0 || ($discountType === 'percent' && $discountValue > 100)) {
            json_response(['ok' => false, 'error' => 'invalid_discount_config', 'message' => 'تعریف کد تخفیف معتبر نیست'], 409);
        }
        if (($startsAt !== '' && $today < $startsAt) || ($endsAt !== '' && $today > $endsAt)) json_response(['ok' => false, 'error' => 'discount_out_of_date', 'message' => 'کد تخفیف در این تاریخ فعال نیست'], 409);
        if ($maxUses > 0 && $usedCount >= $maxUses) json_response(['ok' => false, 'error' => 'discount_limit_reached', 'message' => 'سقف استفاده از این کد تمام شده است'], 409);
        if ($subtotal - $expectedTierDiscount < $minOrder) json_response(['ok' => false, 'error' => 'discount_minimum_not_met', 'message' => 'مبلغ سفارش به حداقل لازم برای این کد نرسیده است'], 409);
        if ($audience === 'club' && $customerId === '') json_response(['ok' => false, 'error' => 'discount_customer_required', 'message' => 'این کد فقط برای اعضای باشگاه است'], 409);
        if (in_array($audience, ['bronze','silver','gold','platinum'], true) && ($customerId === '' || $tier !== $audience)) json_response(['ok' => false, 'error' => 'discount_audience_mismatch', 'message' => 'این کد برای سطح عضویت مشتری قابل استفاده نیست'], 409);
        if (!in_array($audience, ['all','club','bronze','silver','gold','platinum'], true)) json_response(['ok' => false, 'error' => 'invalid_discount_audience'], 409);
        $afterTierForCode = max(0, $subtotal - $expectedTierDiscount);
        $expectedCodeDiscount = $discountType === 'percent'
            ? (int)round($afterTierForCode * $discountValue / 100)
            : min($afterTierForCode, (int)round($discountValue));
        if ($discountType === 'percent' && $maxDiscount > 0) $expectedCodeDiscount = min($expectedCodeDiscount, $maxDiscount);
    }
    $settingsForPointsStmt = $pdo->prepare("SELECT payload FROM pos_records WHERE resource = 'settings' AND id = 'main' LIMIT 1");
    $settingsForPointsStmt->execute();
    $rawPointsSettings = $settingsForPointsStmt->fetchColumn();
    $pointsSettings = is_string($rawPointsSettings) ? json_decode($rawPointsSettings, true) : [];
    $tomanPerPointCheck = max(1, (int)($pointsSettings['tomanPerPoint'] ?? 1));
    $expectedPointsDiscount = min(max(0, $subtotal - $expectedTierDiscount - $expectedCodeDiscount), $customerPoints * $tomanPerPointCheck);
    if ($pointsDiscount > $expectedPointsDiscount) json_response(['ok' => false, 'error' => 'invalid_points_discount', 'message' => 'مقدار تخفیف امتیازی معتبر نیست'], 409);
    $taxSettingsStmt = $pdo->prepare("SELECT payload FROM pos_records WHERE resource = 'settings' AND id = 'main' LIMIT 1");
    $taxSettingsStmt->execute();
    $rawTaxSettings = $taxSettingsStmt->fetchColumn();
    $taxSettings = is_string($rawTaxSettings) ? json_decode($rawTaxSettings, true) : [];
    if (!is_array($taxSettings)) $taxSettings = [];
    $taxEnabled = !array_key_exists('taxEnabled', $taxSettings) || $taxSettings['taxEnabled'] !== false;
    $taxPercent = (float)($taxSettings['taxPercent'] ?? 0);
    if (!is_finite($taxPercent) || $taxPercent < 0 || $taxPercent > 100) {
        json_response(['ok' => false, 'error' => 'invalid_tax_settings', 'message' => 'تنظیم درصد مالیات معتبر نیست'], 409);
    }
    $taxableAmount = max(0, $subtotal - $discountTotal);
    $expectedTax = $taxEnabled ? (int)round($taxableAmount * $taxPercent / 100) : 0;
    // Membership tiers in the POS model grant at most 8% (platinum).
    // Keep client-supplied discounts within their mathematically possible bases.
    $maxTierDiscount = $expectedTierDiscount;
    $afterTier = $subtotal - $tierDiscount;
    $afterCode = $afterTier - $codeDiscount;
    if (
        $tierDiscount !== $expectedTierDiscount ||
        $codeDiscount !== $expectedCodeDiscount ||
        $pointsDiscount > $afterCode ||
        $discountTotal > $subtotal ||
        (int)$totals['tax'] !== $expectedTax ||
        (int)$totals['total'] !== $subtotal - $discountTotal + (int)$totals['tax']
    ) {
        json_response(['ok' => false, 'error' => 'order_total_mismatch', 'message' => 'تخفیف‌ها یا محاسبه مبلغ نهایی سفارش معتبر نیست'], 422);
    }
    // Canonical customer details were loaded before validating tier and coupon discounts.
    if ($pointsDiscount > 0 && $customerId === '') {
        json_response(['ok' => false, 'error' => 'points_require_customer', 'message' => 'برای استفاده از امتیاز باید مشتری انتخاب شود'], 422);
    }
    try {
        $pdo->beginTransaction();
        $inventorySettingsStmt = $pdo->prepare("SELECT payload FROM pos_records WHERE resource = 'settings' AND id = 'main' LIMIT 1");
        $inventorySettingsStmt->execute();
        $inventorySettingsRaw = $inventorySettingsStmt->fetchColumn();
        $inventorySettings = is_string($inventorySettingsRaw) ? json_decode($inventorySettingsRaw, true) : [];
        if (!is_array($inventorySettings)) $inventorySettings = [];
        $inventoryModeCandidate = (string)($inventorySettings['inventoryMode'] ?? 'deduct');
        $inventoryMode = in_array($inventoryModeCandidate, ['deduct','manual','sales_only'], true)
            ? $inventoryModeCandidate
            : 'deduct';

        if($payment==='card' && $terminalPaymentId!==''){
            $terminalPaymentLock=$pdo->prepare("SELECT id FROM pos_terminal_payments WHERE id=? AND created_by=? AND amount=? AND status IN ('queued','processing','unknown','approved') AND order_id IS NULL FOR UPDATE");
            $terminalPaymentLock->execute([$terminalPaymentId,(int)$actor['id'],(int)$totals['total']]);
            if(!$terminalPaymentLock->fetchColumn()){
                $pdo->rollBack();
                json_response(['ok'=>false,'error'=>'terminal_payment_not_available','message'=>'تراکنش با مبلغ سفارش مطابقت ندارد یا قبلاً به سفارش دیگری متصل شده است'],409);
            }
        }
        // Lock product rows in a stable order and ensure price, recipe and options did not change after quoting.
        ksort($productSnapshots, SORT_STRING);
        $productLock = $pdo->prepare("SELECT payload FROM pos_records WHERE resource = 'products' AND id = ? FOR UPDATE");
        foreach ($productSnapshots as $productId => $snapshotHash) {
            $productLock->execute([$productId]);
            $lockedProductRaw = $productLock->fetchColumn();
            if (!is_string($lockedProductRaw) || !hash_equals($snapshotHash, hash('sha256', $lockedProductRaw))) {
                $pdo->rollBack();
                json_response(['ok' => false, 'error' => 'product_changed_requote', 'message' => 'اطلاعات یا قیمت یکی از محصولات تغییر کرده است؛ سبد را دوباره محاسبه کنید'], 409);
            }
        }
        if ($inventoryMode === 'deduct') {
            $productStockDeltas = [];
            foreach ($productNeeds as $productId => $quantity) $productStockDeltas[$productId] = -(int)$quantity;
            apply_product_stock_deltas($pdo, $productStockDeltas, (int)$actor['id']);
        }

        $pointsToSpend = 0;
        $pointsEarned = 0;

        if ($discountCode !== '' && $discountRecordId !== null) {
            $discountLock = $pdo->prepare("SELECT payload FROM pos_records WHERE resource = 'discounts' AND id = ? FOR UPDATE");
            $discountLock->execute([$discountRecordId]);
            $lockedDiscountRaw = $discountLock->fetchColumn();
            $lockedDiscount = is_string($lockedDiscountRaw) ? json_decode($lockedDiscountRaw, true) : null;
            if (!is_array($lockedDiscount) || strtoupper(trim((string)($lockedDiscount['code'] ?? ''))) !== $discountCode) {
                $pdo->rollBack();
                json_response(['ok' => false, 'error' => 'discount_changed', 'message' => 'کد تخفیف تغییر کرده است؛ دوباره بررسی کنید'], 409);
            }
            foreach (['type','value','maxDiscount','minOrder','maxUses','perCustomer','startsAt','endsAt','audience'] as $ruleField) {
                if (($lockedDiscount[$ruleField] ?? null) !== ($discountRecord[$ruleField] ?? null)) {
                    $pdo->rollBack();
                    json_response(['ok' => false, 'error' => 'discount_changed', 'message' => 'قوانین کد تخفیف هم‌زمان تغییر کرده است؛ سفارش را دوباره محاسبه کنید'], 409);
                }
            }
            $lockedMaxUses = max(0, (int)($lockedDiscount['maxUses'] ?? 0));
            $lockedUsedCount = max(0, (int)($lockedDiscount['usedCount'] ?? 0));
            $globalRedemptionsStmt = $pdo->prepare('SELECT COUNT(*) FROM pos_discount_redemptions WHERE discount_id = ? AND reversed_at IS NULL');
            $globalRedemptionsStmt->execute([$discountRecordId]);
            $globalRedemptions = (int)$globalRedemptionsStmt->fetchColumn();
            $authoritativeUsedCount = max($lockedUsedCount, $globalRedemptions);
            if ($lockedMaxUses > 0 && $authoritativeUsedCount >= $lockedMaxUses) {
                $pdo->rollBack();
                json_response(['ok' => false, 'error' => 'discount_limit_reached', 'message' => 'آخرین سهمیه این کد هم‌زمان مصرف شد'], 409);
            }
            $lockedPerCustomer = max(0, (int)($lockedDiscount['perCustomer'] ?? 0));
            if ($lockedPerCustomer > 0 && $customerId !== '') {
                $usageStmt = $pdo->prepare('SELECT COUNT(*) FROM pos_discount_redemptions WHERE discount_id = ? AND customer_id = ? AND reversed_at IS NULL');
                $usageStmt->execute([$discountRecordId, $customerId]);
                if ((int)$usageStmt->fetchColumn() >= $lockedPerCustomer) {
                    $pdo->rollBack();
                    json_response(['ok' => false, 'error' => 'discount_customer_limit', 'message' => 'سهمیه استفاده این مشتری از کد تمام شده است'], 409);
                }
            }
            $lockedDiscount['usedCount'] = $authoritativeUsedCount + 1;
            $discountUpdate = $pdo->prepare("UPDATE pos_records SET payload = ?, updated_by = ? WHERE resource = 'discounts' AND id = ?");
            $discountUpdate->execute([json_encode($lockedDiscount, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), (int)$actor['id'], $discountRecordId]);
        }

        $shortagePolicyCandidate = (string)($inventorySettings['stockPolicy'] ?? 'warn_and_allow');
        $shortagePolicy = in_array($shortagePolicyCandidate, ['block','warn_and_allow','allow_negative'], true)
            ? $shortagePolicyCandidate
            : 'warn_and_allow';

        $ingredientStockResult = apply_ingredient_stock_effects(
            $pdo,
            [],
            $inventoryMode === 'deduct' ? $ingredientNeeds : [],
            (int)$actor['id'],
            $shortagePolicy
        );
        if (!$ingredientStockResult['ok']) {
            $pdo->rollBack();
            $shortage = ($ingredientStockResult['error'] ?? '') === 'ingredient_stock_shortage';
            json_response([
                'ok' => false,
                'error' => $shortage ? 'ingredient_stock_shortage' : 'ingredient_not_found',
                'message' => $shortage
                    ? 'موجودی یکی از مواد اولیه برای ثبت سفارش کافی نیست'
                    : 'یکی از مواد اولیه دستور محصول در انبار پیدا نشد',
            ], 409);
        }

        // Capture recipe cost only after every affected ingredient row is locked.
        // This keeps the order's historical COGS consistent with the stock valuation
        // used by the same transaction, even when a supplier purchase races checkout.
        foreach ($canonicalItems as &$canonicalItem) {
            $canonicalProduct = $productsById[(string)$canonicalItem['productId']] ?? null;
            if (!is_array($canonicalProduct)) throw new RuntimeException('Order product snapshot missing during COGS calculation');
            $canonicalItem['unitCost'] = product_unit_cost($pdo, $canonicalProduct, $canonicalItem['optionIds']);
        }
        unset($canonicalItem);

        // Serialize loyalty balance changes so two cashiers cannot spend the same points.
        if ($customerId !== '') {
            $customerLock = $pdo->prepare("SELECT payload FROM pos_records WHERE resource = 'customers' AND id = ? FOR UPDATE");
            $customerLock->execute([$customerId]);
            $rawCustomer = $customerLock->fetchColumn();
            $lockedCustomer = is_string($rawCustomer) ? json_decode($rawCustomer, true) : null;
            if (!is_array($lockedCustomer)) {
                $pdo->rollBack();
                json_response(['ok' => false, 'error' => 'customer_not_found', 'message' => 'مشتری انتخاب‌شده پیدا نشد؛ فهرست مشتریان را تازه‌سازی کنید'], 409);
            }
            $settingsStmt = $pdo->prepare("SELECT payload FROM pos_records WHERE resource = 'settings' AND id = 'main' LIMIT 1");
            $settingsStmt->execute();
            $rawSettings = $settingsStmt->fetchColumn();
            $settings = is_string($rawSettings) ? json_decode($rawSettings, true) : [];
            $tomanPerPoint = max(1, (int)($settings['tomanPerPoint'] ?? 1));
            $pointsPerToman = max(1, (int)($settings['pointsPerToman'] ?? 100000));
            $pointsToSpend = $pointsDiscount > 0 ? (int)ceil($pointsDiscount / $tomanPerPoint) : 0;
            $customerName = substr((string)($lockedCustomer['name'] ?? $customerName ?? ''), 0, 160);
            $customerPhone = substr((string)($lockedCustomer['phone'] ?? $customerPhone ?? ''), 0, 30);
            $currentPoints = max(0, (int)($lockedCustomer['points'] ?? 0));
            if ($currentPoints !== $customerPoints) {
                $pdo->rollBack();
                json_response(['ok' => false, 'error' => 'customer_changed_requote', 'message' => 'امتیاز یا سطح عضویت مشتری تغییر کرده است؛ سفارش را دوباره محاسبه کنید'], 409);
            }
            if ($pointsToSpend > $currentPoints || ($pointsToSpend * $tomanPerPoint) < $pointsDiscount) {
                $pdo->rollBack();
                json_response(['ok' => false, 'error' => 'insufficient_points', 'message' => 'امتیاز مشتری برای این تخفیف کافی نیست؛ اطلاعات مشتری را تازه‌سازی کنید'], 409);
            }
            $pointsEarned = (int)floor(((int)$totals['total']) / $pointsPerToman);
            $loyaltyResult = apply_customer_order_effect(
                $pdo,
                $lockedCustomer,
                $customerId,
                $pointsToSpend,
                $pointsEarned,
                (int)$totals['total'],
                1,
                (int)$actor['id']
            );
            if (!$loyaltyResult['ok']) {
                $pdo->rollBack();
                json_response(['ok' => false, 'error' => 'insufficient_points', 'message' => 'امتیاز مشتری برای این تخفیف کافی نیست؛ اطلاعات مشتری را تازه‌سازی کنید'], 409);
            }
        }

        $counter = $pdo->query("SELECT counter_value FROM pos_counters WHERE counter_key = 'order_number' FOR UPDATE")->fetchColumn();
        if ($counter === false) throw new RuntimeException('Order counter missing');
        $orderNumber = (int)$counter + 1;
        $pdo->prepare("UPDATE pos_counters SET counter_value = ? WHERE counter_key = 'order_number'")->execute([$orderNumber]);
        $stmt = $pdo->prepare('INSERT INTO pos_orders (order_number, status, idempotency_key, request_hash, customer_id, customer_name, customer_phone, guest_name, guest_phone, payment_method, payment_status, points_used, points_earned, discount_code, items, totals, note, created_by) VALUES (?, \'new\', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $stmt->execute([
            $orderNumber,
            $idempotencyKey,
            $idempotencyKey !== null ? $requestHash : null,
            $customerId !== '' ? $customerId : null,
            $customerName,
            $customerPhone,
            $guestName,
            $guestPhone,
            $payment,
            $payment==='card'?'pending':'not_required',
            $pointsToSpend,
            $pointsEarned,
            $discountCode !== '' ? $discountCode : null,
            json_encode($canonicalItems, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            json_encode($totals, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            isset($body['note']) ? substr((string)$body['note'], 0, 2000) : null,
            (int)$actor['id'],
        ]);
        $id = (int)$pdo->lastInsertId();
        if($payment==='card' && $terminalPaymentId!==''){
            $linkPayment=$pdo->prepare('UPDATE pos_terminal_payments SET order_id=? WHERE id=? AND order_id IS NULL');
            $linkPayment->execute([$id,$terminalPaymentId]);
            if($linkPayment->rowCount()!==1) throw new RuntimeException('Terminal payment could not be linked to the order');
        }
        if ($discountCode !== '' && $discountRecordId !== null) {
            $redemptionInsert = $pdo->prepare('INSERT INTO pos_discount_redemptions (order_id, discount_id, code, customer_id) VALUES (?, ?, ?, ?)');
            $redemptionInsert->execute([$id, $discountRecordId, $discountCode, $customerId !== '' ? $customerId : null]);
        }

        // Persist inventory effects through the shared ledger service so cancellation
        // can reverse them exactly once in the same transaction.
        save_order_inventory_effects($pdo, (int)$id, $ingredientNeeds, $productNeeds, $inventoryMode === 'deduct');
        $effectInsert = $pdo->prepare('INSERT INTO pos_order_effects (order_id, effect_type, resource_id, quantity, points_spent, points_earned, money_delta, visits_delta) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
        if ($customerId !== '') {
            $effectInsert->execute([$id, 'customer', $customerId, 0, $pointsToSpend, $pointsEarned, (int)$totals['total'], 1]);
        }
        audit($pdo, (int)$actor['id'], 'order_created', 'order', (string)$id, ['order_number' => $orderNumber]);
        $pdo->commit();
        json_response(['ok' => true, 'order' => ['id' => (string)$id, 'orderNumber' => $orderNumber, 'status' => 'new', 'createdAt' => gmdate('Y-m-d\\TH:i:s\\Z'), 'items' => $canonicalItems, 'totals' => $totals]], 201);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        // A concurrent retry may win the unique idempotency key after our initial lookup.
        if ($idempotencyKey !== null && $e instanceof PDOException && (string)$e->getCode() === '23000') {
            $retryStmt = $pdo->prepare('SELECT id, order_number, status, items, totals, request_hash, created_at FROM pos_orders WHERE idempotency_key = ? LIMIT 1');
            $retryStmt->execute([$idempotencyKey]);
            $retry = $retryStmt->fetch();
            if (is_array($retry)) {
                if (!hash_equals((string)$retry['request_hash'], $requestHash)) {
                    json_response(['ok' => false, 'error' => 'idempotency_conflict', 'message' => 'این شناسه قبلاً برای سفارش دیگری استفاده شده است'], 409);
                }
                json_response(['ok' => true, 'replayed' => true, 'order' => [
                    'id' => (string)$retry['id'],
                    'orderNumber' => (int)$retry['order_number'],
                    'status' => (string)$retry['status'],
                    'createdAt' => (new DateTimeImmutable((string)$retry['created_at'], new DateTimeZone('UTC')))->format('Y-m-d\\TH:i:s\\Z'),
                    'items' => json_decode((string)$retry['items'], true) ?: [],
                    'totals' => json_decode((string)$retry['totals'], true) ?: [],
                ]]);
            }
        }
        error_log('[PersiaCoder POS] Order creation failed: ' . $e->getMessage());
        json_response(['ok' => false, 'error' => 'order_create_failed', 'message' => 'ثبت سفارش انجام نشد'], 500);
    }
}


if (preg_match('#^/orders/([0-9]+)/payment-reconcile$#D',$path,$m) && $method==='POST') {
    $actor=require_role($pdo,['manager']);require_csrf();$body=request_json();
    $decision=(string)($body['decision']??'');$note=trim((string)($body['note']??''));
    if(!in_array($decision,['complete','cancel'],true)||$note===''||utf8_length($note)>500)
        json_response(['ok'=>false,'error'=>'invalid_payment_reconciliation','message'=>'نوع تعیین‌تکلیف و توضیحات الزامی است'],422);
    try {
        $pdo->beginTransaction();
        $stmt=$pdo->prepare("SELECT id,payment_status,payment_method FROM pos_orders WHERE id=? FOR UPDATE");
        $stmt->execute([(int)$m[1]]);$order=$stmt->fetch();
        if(!is_array($order)||$order['payment_method']!=='card'||$order['payment_status']!=='pending'){
            $pdo->rollBack();json_response(['ok'=>false,'error'=>'order_payment_not_pending','message'=>'این سفارش پرداخت در انتظار ندارد'],409);
        }
        $linked=$pdo->prepare('SELECT id FROM pos_terminal_payments WHERE order_id=? LIMIT 1 FOR UPDATE');$linked->execute([(int)$m[1]]);
        if($linked->fetchColumn()){
            $pdo->rollBack();json_response(['ok'=>false,'error'=>'order_has_terminal_transaction','message'=>'این سفارش تراکنش کارتخوان دارد؛ از همان تراکنش تعیین‌تکلیف کنید'],409);
        }
        $next=$decision==='complete'?'paid':'cancelled';
        $pdo->prepare('UPDATE pos_orders SET payment_status=? WHERE id=?')->execute([$next,(int)$m[1]]);
        audit($pdo,(int)$actor['id'],'order_payment_manually_'.$decision,'order',(string)$m[1],['note'=>$note,'previous_status'=>'pending','new_status'=>$next]);
        $pdo->commit();
        json_response(['ok'=>true,'payment_status'=>$next]);
    } catch(Throwable $e) {
        if($pdo->inTransaction())$pdo->rollBack();
        error_log('[PersiaCoder POS] Manual order payment reconciliation failed: '.$e->getMessage());
        json_response(['ok'=>false,'error'=>'order_payment_reconciliation_failed','message'=>'تعیین‌تکلیف پرداخت سفارش انجام نشد'],500);
    }
}
