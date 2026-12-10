<?php
// Route module loaded in the API dispatcher scope to preserve shared request context.
if (preg_match('#^/products/([A-Za-z0-9_-]+)/stock$#D', $path, $stockMatch) && $method === 'POST') {
    $actor = require_role($pdo, ['manager']);
    require_csrf();
    $body = request_json();
    $deltaRaw = $body['delta'] ?? null;
    if (!is_int($deltaRaw) && !is_float($deltaRaw) && !(is_string($deltaRaw) && is_numeric($deltaRaw))) {
        json_response(['ok' => false, 'error' => 'invalid_stock_delta', 'message' => 'مقدار تغییر موجودی معتبر نیست'], 422);
    }
    $delta = (float)$deltaRaw;
    if (!is_finite($delta) || $delta == 0.0 || floor($delta) !== $delta || abs($delta) > 1000000) {
        json_response(['ok' => false, 'error' => 'invalid_stock_delta', 'message' => 'تغییر موجودی محصول باید عدد صحیح، غیرصفر و حداکثر یک میلیون باشد'], 422);
    }
    $productId = $stockMatch[1];
    try {
        $pdo->beginTransaction();
        $select = $pdo->prepare("SELECT payload FROM pos_records WHERE resource = 'products' AND id = ? FOR UPDATE");
        $select->execute([$productId]);
        $row = $select->fetch();
        if (!$row) {
            $pdo->rollBack();
            json_response(['ok' => false, 'error' => 'product_not_found', 'message' => 'محصول پیدا نشد'], 404);
        }
        $item = json_decode((string)$row['payload'], true);
        if (!is_array($item) || !is_numeric($item['stock'] ?? null) || floor((float)$item['stock']) !== (float)$item['stock']) {
            $pdo->rollBack();
            json_response(['ok' => false, 'error' => 'product_stock_invalid', 'message' => 'اطلاعات موجودی محصول معتبر نیست'], 409);
        }
        $before = (int)$item['stock'];
        $after = $before + (int)$delta;
        if (((int)$delta < 0 && $after < 0) || $after > 1000000000 || $after < -1000000000) {
            $pdo->rollBack();
            json_response(['ok' => false, 'error' => 'insufficient_stock', 'message' => 'موجودی محصول برای این تغییر کافی نیست یا از سقف مجاز بیشتر می‌شود'], 409);
        }
        $item['stock'] = $after;
        $payload = json_encode($item, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $update = $pdo->prepare("UPDATE pos_records SET payload = ?, updated_by = ? WHERE resource = 'products' AND id = ?");
        $update->execute([$payload, (int)$actor['id'], $productId]);
        audit($pdo, (int)$actor['id'], 'product_stock_adjusted', 'product', $productId, ['delta' => (int)$delta, 'before' => $before, 'after' => $after]);
        $pdo->commit();
        json_response(['ok' => true, 'item' => $item]);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('[PersiaCoder POS] Product stock adjustment failed: ' . $e->getMessage());
        json_response(['ok' => false, 'error' => 'stock_adjustment_failed', 'message' => 'تغییر موجودی محصول ذخیره نشد'], 500);
    }
}

if (preg_match('#^/ingredients/([A-Za-z0-9_-]+)/stock$#D', $path, $stockMatch) && $method === 'POST') {
    $actor = require_role($pdo, ['manager']);
    require_csrf();
    $body = request_json();
    $deltaRaw = $body['delta'] ?? null;
    if (!is_int($deltaRaw) && !is_float($deltaRaw) && !(is_string($deltaRaw) && is_numeric($deltaRaw))) {
        json_response(['ok' => false, 'error' => 'invalid_stock_delta', 'message' => 'مقدار تغییر موجودی معتبر نیست'], 422);
    }
    $delta = (float)$deltaRaw;
    if (!is_finite($delta) || $delta == 0.0 || abs($delta) > 1000000 || round($delta, 3) !== $delta) {
        json_response(['ok' => false, 'error' => 'invalid_stock_delta', 'message' => 'تغییر موجودی باید غیرصفر و حداکثر سه رقم اعشار باشد'], 422);
    }
    $ingredientId = $stockMatch[1];
    try {
        $pdo->beginTransaction();
        $select = $pdo->prepare("SELECT payload FROM pos_records WHERE resource = 'ingredients' AND id = ? FOR UPDATE");
        $select->execute([$ingredientId]);
        $row = $select->fetch();
        if (!$row) {
            $pdo->rollBack();
            json_response(['ok' => false, 'error' => 'ingredient_not_found', 'message' => 'ماده اولیه پیدا نشد'], 404);
        }
        $item = json_decode((string)$row['payload'], true);
        if (!is_array($item) || !isset($item['stock']) || !is_numeric($item['stock'])) {
            $pdo->rollBack();
            json_response(['ok' => false, 'error' => 'ingredient_stock_invalid', 'message' => 'اطلاعات موجودی ماده اولیه معتبر نیست'], 409);
        }
        $before = (float)$item['stock'];
        $after = round($before + $delta, 3);
        if (!is_finite($before) || $before < 0 || $after < 0 || $after > 1000000000) {
            $pdo->rollBack();
            json_response(['ok' => false, 'error' => 'insufficient_stock', 'message' => 'موجودی برای این تغییر کافی نیست'], 409);
        }
        $item['stock'] = $after;
        $payload = json_encode($item, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $update = $pdo->prepare("UPDATE pos_records SET payload = ?, updated_by = ? WHERE resource = 'ingredients' AND id = ?");
        $update->execute([$payload, (int)$actor['id'], $ingredientId]);
        audit($pdo, (int)$actor['id'], 'ingredient_stock_adjusted', 'ingredient', $ingredientId, ['delta' => $delta, 'before' => $before, 'after' => $after]);
        $pdo->commit();
        json_response(['ok' => true, 'item' => $item]);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('[PersiaCoder POS] Ingredient stock adjustment failed: ' . $e->getMessage());
        json_response(['ok' => false, 'error' => 'stock_adjustment_failed', 'message' => 'تغییر موجودی ذخیره نشد'], 500);
    }
}
