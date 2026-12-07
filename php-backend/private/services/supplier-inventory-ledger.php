<?php
/**
 * Apply received supplier invoice lines to ingredient stock and weighted cost.
 * The caller must own the transaction and lock supplier before calling this
 * helper. Ingredient rows are locked in deterministic identifier order.
 */
function apply_supplier_ingredient_receipts(PDO $pdo, array $lines, int $actorId): array {
    if (!$pdo->inTransaction()) {
        throw new LogicException('Supplier inventory receipt requires an active transaction');
    }
    $normalized = [];
    $ids = [];
    foreach ($lines as $line) {
        if (!is_array($line)) throw new InvalidArgumentException('Invalid supplier receipt line');
        $id = (string)($line['ingredientId'] ?? '');
        $quantity = $line['quantity'] ?? null;
        $unitCost = $line['unitCost'] ?? null;
        if (!preg_match('/^[A-Za-z0-9_-]{1,100}$/D', $id) ||
            !is_numeric($quantity) || !is_numeric($unitCost)) {
            throw new InvalidArgumentException('Invalid supplier receipt line');
        }
        $quantity = (float)$quantity;
        $unitCost = (float)$unitCost;
        if (!is_finite($quantity) || $quantity <= 0 || $quantity > 1000000000 ||
            round($quantity, 3) !== $quantity ||
            !is_finite($unitCost) || $unitCost <= 0 || floor($unitCost) !== $unitCost ||
            $unitCost > 100000000000) {
            throw new InvalidArgumentException('Invalid supplier receipt quantity or cost');
        }
        $normalized[] = ['ingredientId' => $id, 'quantity' => $quantity, 'unitCost' => (int)$unitCost];
        $ids[] = $id;
    }
    $ids = array_values(array_unique($ids));
    sort($ids, SORT_STRING);
    $select = $pdo->prepare("SELECT payload FROM pos_records WHERE resource='ingredients' AND id=? FOR UPDATE");
    $ingredients = [];
    foreach ($ids as $id) {
        $select->execute([$id]);
        $raw = $select->fetchColumn();
        $ingredient = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($ingredient)) return ['ok' => false, 'error' => 'ingredient_not_found', 'ingredient_id' => $id];
        $stock = $ingredient['stock'] ?? 0;
        $cost = $ingredient['costPerUnit'] ?? 0;
        if (!is_numeric($stock) || !is_finite((float)$stock) || (float)$stock < -1000000000 || (float)$stock > 1000000000 ||
            !is_numeric($cost) || !is_finite((float)$cost)) {
            return ['ok' => false, 'error' => 'ingredient_stock_invalid', 'ingredient_id' => $id];
        }
        $ingredient['costPerUnit'] = max(0, (float)$cost);
        $ingredients[$id] = $ingredient;
    }
    foreach ($normalized as &$line) {
        $id = $line['ingredientId'];
        $ingredient = $ingredients[$id];
        $oldStock = (float)($ingredient['stock'] ?? 0);
        $oldCost = (float)($ingredient['costPerUnit'] ?? 0);
        $quantity = $line['quantity'];
        $unitCost = $line['unitCost'];
        $newStock = round($oldStock + $quantity, 3);
        if (!is_finite($newStock) || $newStock > 1000000000) {
            return ['ok' => false, 'error' => 'ingredient_stock_limit', 'ingredient_id' => $id];
        }
        $newCost = $oldStock > 0
            ? round((($oldStock * $oldCost) + ($quantity * $unitCost)) / ($oldStock + $quantity), 2)
            : $unitCost;
        if (!is_finite($newCost) || $newCost < 0 || $newCost > 100000000000) {
            return ['ok' => false, 'error' => 'ingredient_cost_invalid', 'ingredient_id' => $id];
        }
        $ingredient['stock'] = $newStock;
        $ingredient['costPerUnit'] = $newCost;
        $ingredients[$id] = $ingredient;
        $line['ingredientName'] = substr((string)($ingredient['name'] ?? ''), 0, 160);
        $line['unit'] = (string)($ingredient['unit'] ?? '');
        $line['stockAfter'] = $newStock;
        $line['weightedCostAfter'] = $newCost;
    }
    unset($line);
    $update = $pdo->prepare("UPDATE pos_records SET payload=?,updated_by=? WHERE resource='ingredients' AND id=?");
    foreach ($ingredients as $id => $ingredient) {
        $update->execute([
            json_encode($ingredient, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            $actorId,
            $id,
        ]);
    }
    return ['ok' => true, 'lines' => $normalized, 'ingredients' => $ingredients];
}
