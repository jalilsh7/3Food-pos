<?php
/**
 * Transactional ingredient stock effects shared by order create/edit/cancel.
 * Restores are applied before new consumption, preserving edit semantics.
 * The caller owns the transaction; this service never commits or rolls back.
 */
function apply_ingredient_stock_effects(
    PDO $pdo,
    array $restores,
    array $consumptions,
    int $actorId,
    string $shortagePolicy = 'warn_and_allow'
): array {
    if (!$pdo->inTransaction()) {
        throw new LogicException('Ingredient stock effects require an active transaction');
    }
    if (!in_array($shortagePolicy, ['block', 'warn_and_allow', 'allow_negative'], true)) {
        throw new InvalidArgumentException('Invalid ingredient shortage policy');
    }
    $normalizedRestores = [];
    foreach ($restores as $ingredientId => $quantity) {
        $ingredientId = (string)$ingredientId;
        $quantity = (float)$quantity;
        if (!preg_match('/^[A-Za-z0-9_-]{1,100}$/D', $ingredientId) || !is_finite($quantity) || $quantity < 0 || $quantity > 1000000000) {
            throw new InvalidArgumentException('Invalid ingredient restore quantity');
        }
        $normalizedRestores[$ingredientId] = ($normalizedRestores[$ingredientId] ?? 0.0) + $quantity;
    }
    $normalizedConsumptions = [];
    foreach ($consumptions as $ingredientId => $quantity) {
        $ingredientId = (string)$ingredientId;
        $quantity = (float)$quantity;
        if (!preg_match('/^[A-Za-z0-9_-]{1,100}$/D', $ingredientId) || !is_finite($quantity) || $quantity < 0 || $quantity > 1000000000) {
            throw new InvalidArgumentException('Invalid ingredient consumption quantity');
        }
        $normalizedConsumptions[$ingredientId] = ($normalizedConsumptions[$ingredientId] ?? 0.0) + $quantity;
    }
    $ingredientIds = array_values(array_unique(array_merge(array_keys($normalizedRestores), array_keys($normalizedConsumptions))));
    sort($ingredientIds, SORT_STRING);
    $select = $pdo->prepare("SELECT payload FROM pos_records WHERE resource = 'ingredients' AND id = ? FOR UPDATE");
    $update = $pdo->prepare("UPDATE pos_records SET payload = ?, updated_by = ? WHERE resource = 'ingredients' AND id = ?");
    foreach ($ingredientIds as $ingredientId) {
        $select->execute([$ingredientId]);
        $raw = $select->fetchColumn();
        $ingredient = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($ingredient)) {
            return ['ok' => false, 'error' => 'ingredient_not_found', 'ingredient_id' => $ingredientId];
        }
        $stockRaw = $ingredient['stock'] ?? 0;
        if (!is_numeric($stockRaw) || !is_finite((float)$stockRaw)) {
            throw new RuntimeException('Invalid ingredient stock value');
        }
        $available = round((float)$stockRaw + ($normalizedRestores[$ingredientId] ?? 0.0), 3);
        $needed = $normalizedConsumptions[$ingredientId] ?? 0.0;
        if ($shortagePolicy === 'block' && $available < $needed) {
            return ['ok' => false, 'error' => 'ingredient_stock_shortage', 'ingredient_id' => $ingredientId];
        }
        $after = round($available - $needed, 3);
        if ($after > 1000000000 || $after < -1000000000) {
            throw new RuntimeException('Ingredient stock is outside the supported range');
        }
        if ($after === (float)$stockRaw) continue;
        $ingredient['stock'] = $after;
        $update->execute([
            json_encode($ingredient, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            $actorId,
            $ingredientId,
        ]);
    }
    return ['ok' => true];
}
