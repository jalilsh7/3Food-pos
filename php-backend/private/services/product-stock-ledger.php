<?php
/**
 * Transactional product-stock mutations shared by order create/edit/cancel.
 * The caller owns the surrounding transaction and must lock product rows
 * before ingredient rows to keep a consistent inventory lock order.
 */
function apply_product_stock_deltas(PDO $pdo, array $deltas, int $actorId): void {
    if (!$pdo->inTransaction()) {
        throw new LogicException('Product stock deltas require an active transaction');
    }
    $normalized = [];
    foreach ($deltas as $productId => $deltaRaw) {
        $productId = (string)$productId;
        $validDelta = is_int($deltaRaw)
            || (is_float($deltaRaw) && is_finite($deltaRaw) && floor($deltaRaw) === $deltaRaw)
            || (is_string($deltaRaw) && preg_match('/^-?\\d+$/D', $deltaRaw));
        if (!preg_match('/^[A-Za-z0-9_-]{1,100}$/D', $productId) || !$validDelta) {
            throw new InvalidArgumentException('Invalid product stock delta');
        }
        $delta = (int)$deltaRaw;
        if (abs($delta) > 1000000000) throw new InvalidArgumentException('Product stock delta out of range');
        $normalized[$productId] = ($normalized[$productId] ?? 0) + $delta;
    }
    ksort($normalized, SORT_STRING);
    $select = $pdo->prepare("SELECT payload FROM pos_records WHERE resource = 'products' AND id = ? FOR UPDATE");
    $update = $pdo->prepare("UPDATE pos_records SET payload = ?, updated_by = ? WHERE resource = 'products' AND id = ?");
    foreach ($normalized as $productId => $delta) {
        $select->execute([$productId]);
        $raw = $select->fetchColumn();
        $product = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($product)) throw new RuntimeException('Product missing while applying stock delta');
        $stockRaw = $product['stock'] ?? 0;
        if (!is_numeric($stockRaw) || floor((float)$stockRaw) !== (float)$stockRaw) {
            throw new RuntimeException('Invalid product stock value');
        }
        $before = (int)$stockRaw;
        $after = $before + $delta;
        if ($after < -1000000000 || $after > 1000000000) {
            throw new RuntimeException('Product stock is outside the supported range');
        }
        if ($delta === 0) continue;
        $product['stock'] = $after;
        $update->execute([
            json_encode($product, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            $actorId,
            $productId,
        ]);
    }
}
