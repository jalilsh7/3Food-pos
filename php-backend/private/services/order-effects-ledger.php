<?php
/**
 * Transactional order-effect ledger helpers.
 * Callers own the surrounding transaction; this service never commits.
 */
function lock_active_order_effects(PDO $pdo, int $orderId): array {
    $stmt = $pdo->prepare('SELECT id, effect_type, resource_id, quantity, points_spent, points_earned, money_delta, visits_delta FROM pos_order_effects WHERE order_id = ? AND reversed_at IS NULL ORDER BY effect_type, resource_id FOR UPDATE');
    $stmt->execute([$orderId]);
    return $stmt->fetchAll();
}

function aggregate_order_effect_quantities(array $effects, string $effectType): array {
    if (!in_array($effectType, ['ingredient', 'product'], true)) {
        throw new InvalidArgumentException('Unsupported order effect type');
    }
    $quantities = [];
    foreach ($effects as $effect) {
        if (!is_array($effect) || ($effect['effect_type'] ?? '') !== $effectType) continue;
        $resourceId = (string)($effect['resource_id'] ?? '');
        if (!preg_match('/^[A-Za-z0-9_-]{1,100}$/D', $resourceId)) {
            throw new RuntimeException('Invalid resource identifier in order effects');
        }
        $quantity = (float)($effect['quantity'] ?? 0);
        if (!is_finite($quantity) || $quantity < 0 || $quantity > 1000000000 ||
            ($effectType === 'product' && floor($quantity) !== $quantity)) {
            throw new RuntimeException('Invalid quantity in order effects');
        }
        $quantities[$resourceId] = ($quantities[$resourceId] ?? 0) + $quantity;
    }
    ksort($quantities, SORT_STRING);
    return $quantities;
}

function save_order_inventory_effects(
    PDO $pdo,
    int $orderId,
    array $ingredientNeeds,
    array $productNeeds,
    bool $deductInventory,
    bool $upsert = false
): void {
    if (!$pdo->inTransaction()) {
        throw new LogicException('Order effects require an active transaction');
    }
    if (!$deductInventory) return;
    $sql = 'INSERT INTO pos_order_effects (order_id, effect_type, resource_id, quantity, points_spent, points_earned, money_delta, visits_delta) VALUES (?, ?, ?, ?, 0, 0, 0, 0)';
    if ($upsert) {
        $sql .= ' ON DUPLICATE KEY UPDATE quantity = VALUES(quantity), points_spent = 0, points_earned = 0, money_delta = 0, visits_delta = 0, reversed_at = NULL, reversed_by = NULL';
    }
    $stmt = $pdo->prepare($sql);
    ksort($ingredientNeeds, SORT_STRING);
    foreach ($ingredientNeeds as $ingredientId => $quantity) {
        $quantity = (float)$quantity;
        if ($quantity > 0) $stmt->execute([$orderId, 'ingredient', (string)$ingredientId, round($quantity, 3)]);
    }
    ksort($productNeeds, SORT_STRING);
    foreach ($productNeeds as $productId => $quantity) {
        $quantity = (int)$quantity;
        if ($quantity > 0) $stmt->execute([$orderId, 'product', (string)$productId, $quantity]);
    }
}

function mark_order_effects_reversed(PDO $pdo, array $effects, int $actorId): void {
    if (!$pdo->inTransaction()) {
        throw new LogicException('Reversing order effects requires an active transaction');
    }
    if (!$effects) return;
    $effectIds = [];
    foreach ($effects as $effect) {
        $effectId = filter_var($effect['id'] ?? null, FILTER_VALIDATE_INT);
        if ($effectId === false || $effectId < 1) throw new RuntimeException('Invalid order effect identifier');
        $effectIds[] = (int)$effectId;
    }
    $effectIds = array_values(array_unique($effectIds));
    $marks = implode(',', array_fill(0, count($effectIds), '?'));
    $stmt = $pdo->prepare("UPDATE pos_order_effects SET reversed_at = NOW(), reversed_by = ? WHERE id IN ($marks) AND reversed_at IS NULL");
    $stmt->execute(array_merge([$actorId], $effectIds));
}
