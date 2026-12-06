<?php
/**
 * Customer balance reversal for one committed order effect.
 * The caller owns the transaction and order-effect lock.
 */
function reverse_customer_order_effect(PDO $pdo, array $effect, int $actorId): array {
    if (!$pdo->inTransaction()) {
        throw new LogicException('Customer ledger reversal requires an active transaction');
    }
    $customerId = (string)($effect['resource_id'] ?? '');
    if (!preg_match('/^[A-Za-z0-9_-]{1,100}$/D', $customerId)) {
        throw new RuntimeException('Invalid customer identifier in order effect');
    }
    $stmt = $pdo->prepare("SELECT payload FROM pos_records WHERE resource = 'customers' AND id = ? FOR UPDATE");
    $stmt->execute([$customerId]);
    $raw = $stmt->fetchColumn();
    $customer = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($customer)) {
        return ['ok' => false, 'error' => 'customer_not_found'];
    }
    $pointsSpent = (int)($effect['points_spent'] ?? 0);
    $pointsEarned = (int)($effect['points_earned'] ?? 0);
    $restoredPoints = (int)($customer['points'] ?? 0) + $pointsSpent;
    if ($restoredPoints < $pointsEarned) {
        return ['ok' => false, 'error' => 'loyalty_points_already_spent'];
    }
    $customer['points'] = $restoredPoints - $pointsEarned;
    $customer['totalSpent'] = max(0, (int)($customer['totalSpent'] ?? 0) - (int)($effect['money_delta'] ?? 0));
    $customer['visits'] = max(0, (int)($customer['visits'] ?? 0) - (int)($effect['visits_delta'] ?? 0));
    $update = $pdo->prepare("UPDATE pos_records SET payload = ?, updated_by = ? WHERE resource = 'customers' AND id = ?");
    $update->execute([
        json_encode($customer, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        $actorId,
        $customerId,
    ]);
    return ['ok' => true, 'customer' => $customer];
}
