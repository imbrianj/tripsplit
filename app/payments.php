<?php
declare(strict_types=1);

function group_payments(PDO $pdo, int $accountId, int $groupId): array
{
    if (!current_group($pdo, $accountId, $groupId)) return [];
    $statement = $pdo->prepare('SELECT p.*, sender.username AS from_name, recipient.username AS to_name FROM group_payments p JOIN accounts sender ON sender.id = p.from_id JOIN accounts recipient ON recipient.id = p.to_id WHERE p.group_id = ? ORDER BY p.created_at DESC, p.id DESC');
    $statement->execute([$groupId]);
    return $statement->fetchAll();
}

function group_payment_members(PDO $pdo, int $accountId, int $groupId): array
{
    if (!current_group($pdo, $accountId, $groupId)) return [];
    $statement = $pdo->prepare('SELECT a.id AS account_id, a.username, gm.removed_at FROM group_memberships gm JOIN accounts a ON a.id = gm.account_id WHERE gm.group_id = ? ORDER BY gm.removed_at IS NOT NULL, a.username');
    $statement->execute([$groupId]);
    return $statement->fetchAll();
}

function group_settlement(PDO $pdo, int $accountId, int $groupId): array
{
    if (!current_group($pdo, $accountId, $groupId)) throw new DomainException('You are not a current member of this group.');
    $expenses = [];
    $statement = $pdo->prepare('SELECT id, payer_id, amount_minor, currency FROM expenses WHERE group_id = ? AND owner_id IS NULL');
    $statement->execute([$groupId]);
    foreach ($statement->fetchAll() as $row) {
        $participants = $pdo->prepare('SELECT account_id, share_minor FROM expense_participants WHERE expense_id = ? ORDER BY account_id');
        $participants->execute([(int) $row['id']]);
        $shares = [];
        foreach ($participants->fetchAll() as $participant) $shares[(int) $participant['account_id']] = (int) $participant['share_minor'];
        $expenses[] = ['payer_id' => (int) $row['payer_id'], 'amount_minor' => (int) $row['amount_minor'], 'currency' => $row['currency'], 'shares' => $shares];
    }
    $statement = $pdo->prepare('SELECT from_id, to_id, amount_minor, currency FROM group_payments WHERE group_id = ?');
    $statement->execute([$groupId]);
    $payments = array_map(static fn (array $row): array => ['from_id' => (int) $row['from_id'], 'to_id' => (int) $row['to_id'], 'amount_minor' => (int) $row['amount_minor'], 'currency' => $row['currency']], $statement->fetchAll());
    $balances = money_group_balances($expenses, $payments);
    $ids = [];
    foreach ($balances as $perCurrency) foreach (array_keys($perCurrency) as $id) $ids[(int) $id] = (int) $id;
    $names = [];
    if ($ids !== []) {
        $statement = $pdo->prepare('SELECT id, username FROM accounts WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
        $statement->execute(array_values($ids));
        foreach ($statement->fetchAll() as $row) $names[(int) $row['id']] = $row['username'];
    }
    return ['balances' => $balances, 'suggestions' => money_suggest_transfers($balances), 'names' => $names];
}

function create_group_payment(PDO $pdo, int $actorId, int $groupId, array $input): int
{
    $payment = validated_group_payment($pdo, $actorId, $groupId, $input);
    $pdo->beginTransaction();
    try {
        $statement = $pdo->prepare('INSERT INTO group_payments (group_id, created_by, from_id, to_id, amount_minor, currency, notes) VALUES (?, ?, ?, ?, ?, ?, ?)');
        $statement->execute([$groupId, $actorId, $payment['from_id'], $payment['to_id'], $payment['amount_minor'], $payment['currency'], $payment['notes']]);
        $id = (int) $pdo->lastInsertId();
        write_payment_activity($pdo, $id, $actorId, $groupId, 'created');
        $pdo->commit();
        return $id;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
}

function update_group_payment(PDO $pdo, int $actorId, int $paymentId, int $revision, array $input): void
{
    $current = accessible_group_payment($pdo, $actorId, $paymentId);
    if (!$current) throw new DomainException('Payment not found.');
    authorize_group_payment_edit($pdo, $current, $actorId);
    if ((int) $current['revision'] !== $revision) throw new StalePaymentException('This payment changed after you opened it.');
    $payment = validated_group_payment($pdo, $actorId, (int) $current['group_id'], $input);
    $pdo->beginTransaction();
    try {
        $statement = $pdo->prepare('UPDATE group_payments SET from_id = ?, to_id = ?, amount_minor = ?, currency = ?, notes = ?, revision = revision + 1, acknowledged_at = NULL, acknowledged_by = NULL, updated_at = CURRENT_TIMESTAMP WHERE id = ? AND revision = ?');
        $statement->execute([$payment['from_id'], $payment['to_id'], $payment['amount_minor'], $payment['currency'], $payment['notes'], $paymentId, $revision]);
        if ($statement->rowCount() !== 1) throw new StalePaymentException('This payment changed after you opened it.');
        write_payment_activity($pdo, $paymentId, $actorId, (int) $current['group_id'], 'updated');
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
}

function delete_group_payment(PDO $pdo, int $actorId, int $paymentId, int $revision): void
{
    $current = accessible_group_payment($pdo, $actorId, $paymentId);
    if (!$current) throw new DomainException('Payment not found.');
    authorize_group_payment_edit($pdo, $current, $actorId);
    $pdo->beginTransaction();
    try {
        $statement = $pdo->prepare('DELETE FROM group_payments WHERE id = ? AND revision = ?');
        $statement->execute([$paymentId, $revision]);
        if ($statement->rowCount() !== 1) throw new StalePaymentException('This payment changed after you opened it.');
        write_payment_activity($pdo, $paymentId, $actorId, (int) $current['group_id'], 'deleted');
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
}

function acknowledge_group_payment(PDO $pdo, int $actorId, int $paymentId, int $revision): void
{
    $current = accessible_group_payment($pdo, $actorId, $paymentId);
    if (!$current) throw new DomainException('Payment not found.');
    if ((int) $current['to_id'] !== $actorId) throw new DomainException('Only the payment recipient can acknowledge it.');
    if ($current['acknowledged_at'] !== null) throw new DomainException('This payment has already been acknowledged.');
    $pdo->beginTransaction();
    try {
        $statement = $pdo->prepare('UPDATE group_payments SET acknowledged_at = CURRENT_TIMESTAMP, acknowledged_by = ?, revision = revision + 1, updated_at = CURRENT_TIMESTAMP WHERE id = ? AND revision = ? AND acknowledged_at IS NULL');
        $statement->execute([$actorId, $paymentId, $revision]);
        if ($statement->rowCount() !== 1) throw new StalePaymentException('This payment changed after you opened it.');
        write_payment_activity($pdo, $paymentId, $actorId, (int) $current['group_id'], 'acknowledged');
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
}

final class StalePaymentException extends RuntimeException {}

function accessible_group_payment(PDO $pdo, int $accountId, int $paymentId): ?array
{
    $statement = $pdo->prepare('SELECT p.* FROM group_payments p JOIN group_memberships gm ON gm.group_id = p.group_id AND gm.account_id = ? AND gm.removed_at IS NULL WHERE p.id = ?');
    $statement->execute([$accountId, $paymentId]);
    return $statement->fetch() ?: null;
}

function authorize_group_payment_edit(PDO $pdo, array $payment, int $actorId): void
{
    if ((int) $payment['created_by'] === $actorId) return;
    $query = $pdo->prepare('SELECT owner_id FROM `groups` WHERE id = ?');
    $query->execute([(int) $payment['group_id']]);
    if ((int) $query->fetchColumn() === $actorId) return;
    throw new DomainException('Only the payment author or group owner can change it.');
}

function validated_group_payment(PDO $pdo, int $actorId, int $groupId, array $input): array
{
    if (!current_group($pdo, $actorId, $groupId)) throw new DomainException('You are not a current member of this group.');
    $from = filter_var($input['from_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $to = filter_var($input['to_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $statement = $pdo->prepare('SELECT COUNT(*) FROM group_memberships WHERE group_id = ? AND account_id IN (?, ?)');
    $statement->execute([$groupId, $from === false ? 0 : $from, $to === false ? 0 : $to]);
    if ($from === false || $to === false || (int) $from === (int) $to || (int) $statement->fetchColumn() !== 2) throw new InvalidArgumentException('Choose two different current or former group members.');
    $currency = is_string($input['currency'] ?? null) ? $input['currency'] : '';
    $amount = money_parse_amount(is_string($input['amount'] ?? null) ? $input['amount'] : '', $currency);
    $notes = is_string($input['notes'] ?? null) ? trim($input['notes']) : '';
    return ['from_id' => (int) $from, 'to_id' => (int) $to, 'amount_minor' => $amount, 'currency' => $currency, 'notes' => $notes === '' ? null : $notes];
}

function write_payment_activity(PDO $pdo, int $paymentId, int $actorId, int $groupId, string $action): void
{
    $statement = $pdo->prepare('INSERT INTO payment_activity (payment_id, actor_id, group_id, action) VALUES (?, ?, ?, ?)');
    $statement->execute([$paymentId, $actorId, $groupId, $action]);
}
