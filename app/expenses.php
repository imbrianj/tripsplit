<?php
declare(strict_types=1);

final class StaleExpenseException extends RuntimeException
{
}

function group_expenses(PDO $pdo, int $accountId, int $groupId, ?int $tripId = null, array $filters = []): array
{
    if (!current_group($pdo, $accountId, $groupId)) {
        return [];
    }
    $sql = 'SELECT e.id, e.group_id, e.created_by, e.payer_id, e.trip_id, e.description, e.purchase_date,
                   e.purchase_time, e.purchase_timezone, e.amount_minor, e.currency, e.notes,
                   e.card_charge_minor, e.card_charge_currency, e.revision, a.username AS payer_name,
                   t.name AS trip_name
            FROM expenses e JOIN accounts a ON a.id = e.payer_id
            LEFT JOIN trips t ON t.id = e.trip_id AND t.group_id = e.group_id
            WHERE e.group_id = ? AND e.owner_id IS NULL';
    $params = [$groupId];
    if ($tripId !== null) {
        $sql .= ' AND e.trip_id = ?';
        $params[] = $tripId;
    }
    [$filterSql, $filterParams] = expense_filter_sql($filters);
    $sql .= $filterSql;
    $params = array_merge($params, $filterParams);
    $sql .= ' ORDER BY e.purchase_date DESC, e.id DESC';
    $statement = $pdo->prepare($sql);
    $statement->execute($params);
    $rows = $statement->fetchAll();
    foreach ($rows as &$row) {
        $row['participants'] = group_expense_participants($pdo, (int) $row['id']);
    }
    unset($row);
    return $rows;
}

function group_expense(PDO $pdo, int $accountId, int $expenseId): ?array
{
    $statement = $pdo->prepare(
        'SELECT e.*, a.username AS payer_name FROM expenses e JOIN accounts a ON a.id = e.payer_id
         JOIN group_memberships gm ON gm.group_id = e.group_id AND gm.account_id = ? AND gm.removed_at IS NULL
         WHERE e.id = ? AND e.group_id IS NOT NULL AND e.owner_id IS NULL'
    );
    $statement->execute([$accountId, $expenseId]);
    $row = $statement->fetch();
    if (!$row) return null;
    $row['participants'] = group_expense_participants($pdo, $expenseId);
    return $row;
}

function group_expense_participants(PDO $pdo, int $expenseId): array
{
    $statement = $pdo->prepare('SELECT ep.account_id, ep.share_minor, a.username FROM expense_participants ep JOIN accounts a ON a.id = ep.account_id WHERE ep.expense_id = ? ORDER BY a.username, ep.account_id');
    $statement->execute([$expenseId]);
    return $statement->fetchAll();
}

function create_group_expense(PDO $pdo, int $actorId, int $groupId, array $input): int
{
    $group = current_group($pdo, $actorId, $groupId);
    if (!$group) throw new DomainException('You are not a current member of this group.');
    $expense = validate_group_expense($pdo, $actorId, $groupId, $input);
    $pdo->beginTransaction();
    try {
        $statement = $pdo->prepare('INSERT INTO expenses (group_id, created_by, payer_id, trip_id, description, purchase_date, purchase_time, purchase_timezone, amount_minor, currency, split_type, notes, card_charge_minor, card_charge_currency) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $statement->execute([$groupId, $actorId, $expense['payer_id'], $expense['trip_id'], $expense['description'], $expense['purchase_date'], $expense['purchase_time'], $expense['purchase_timezone'], $expense['amount_minor'], $expense['currency'], $expense['split_type'], $expense['notes'], $expense['card_charge_minor'], $expense['card_charge_currency']]);
        $id = (int) $pdo->lastInsertId();
        save_group_expense_participants($pdo, $id, $expense['shares']);
        write_expense_activity($pdo, $id, $actorId, null, $groupId, 'created');
        $pdo->commit();
        return $id;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
}

function update_group_expense(PDO $pdo, int $actorId, int $expenseId, int $revision, array $input): void
{
    $current = group_expense($pdo, $actorId, $expenseId);
    if (!$current) throw new DomainException('Expense not found.');
    $group = current_group($pdo, $actorId, (int) $current['group_id']);
    if ((int) $current['created_by'] !== $actorId && (int) $group['owner_id'] !== $actorId) {
        throw new DomainException('Only the expense author or group owner can edit it.');
    }
    if ((int) $current['revision'] !== $revision) throw new StaleExpenseException('This expense changed after you opened it.');
    $expense = validate_group_expense($pdo, $actorId, (int) $current['group_id'], $input, $expenseId);
    $pdo->beginTransaction();
    try {
        $statement = $pdo->prepare('UPDATE expenses SET payer_id = ?, trip_id = ?, description = ?, purchase_date = ?, purchase_time = ?, purchase_timezone = ?, amount_minor = ?, currency = ?, split_type = ?, notes = ?, card_charge_minor = ?, card_charge_currency = ?, revision = revision + 1, updated_at = CURRENT_TIMESTAMP WHERE id = ? AND group_id = ? AND revision = ?');
        $statement->execute([$expense['payer_id'], $expense['trip_id'], $expense['description'], $expense['purchase_date'], $expense['purchase_time'], $expense['purchase_timezone'], $expense['amount_minor'], $expense['currency'], $expense['split_type'], $expense['notes'], $expense['card_charge_minor'], $expense['card_charge_currency'], $expenseId, $current['group_id'], $revision]);
        if ($statement->rowCount() !== 1) throw new StaleExpenseException('This expense changed after you opened it.');
        $pdo->prepare('DELETE FROM expense_participants WHERE expense_id = ?')->execute([$expenseId]);
        save_group_expense_participants($pdo, $expenseId, $expense['shares']);
        write_expense_activity($pdo, $expenseId, $actorId, null, (int) $current['group_id'], 'updated');
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
}

function delete_group_expense(PDO $pdo, int $actorId, int $expenseId, int $revision): void
{
    $current = group_expense($pdo, $actorId, $expenseId);
    if (!$current) throw new DomainException('Expense not found.');
    $group = current_group($pdo, $actorId, (int) $current['group_id']);
    if ((int) $current['created_by'] !== $actorId && (int) $group['owner_id'] !== $actorId) throw new DomainException('Only the expense author or group owner can delete it.');
    $pdo->beginTransaction();
    try {
        $statement = $pdo->prepare('DELETE FROM expenses WHERE id = ? AND group_id = ? AND revision = ?');
        $statement->execute([$expenseId, $current['group_id'], $revision]);
        if ($statement->rowCount() !== 1) throw new StaleExpenseException('This expense changed after you opened it.');
        write_expense_activity($pdo, $expenseId, $actorId, null, (int) $current['group_id'], 'deleted');
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
}

function validate_group_expense(PDO $pdo, int $actorId, int $groupId, array $input, ?int $expenseId = null): array
{
    if (!current_group($pdo, $actorId, $groupId)) throw new DomainException('You are not a current member of this group.');
    $data = validate_personal_expense($pdo, $actorId, array_merge($input, ['trip_id' => '']));
    $tripId = null;
    if (($input['trip_id'] ?? '') !== '') {
        $candidate = filter_var($input['trip_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $statement = $pdo->prepare('SELECT id FROM trips WHERE id = ? AND group_id = ?');
        $statement->execute([$candidate === false ? 0 : (int) $candidate, $groupId]);
        if ($statement->fetchColumn() === false) throw new InvalidArgumentException('Choose a trip in this group.');
        $tripId = (int) $candidate;
    }
    $payer = filter_var($input['payer_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $statement = $pdo->prepare('SELECT account_id FROM group_memberships WHERE group_id = ? AND removed_at IS NULL');
    $statement->execute([$groupId]);
    $memberIds = array_map('intval', $statement->fetchAll(PDO::FETCH_COLUMN));
    if ($payer === false || !in_array((int) $payer, $memberIds, true)) throw new InvalidArgumentException('Choose a current group member as payer.');
    $raw = $input['participants'] ?? [];
    if (!is_array($raw) || $raw === []) throw new InvalidArgumentException('Choose at least one participant.');
    $ids = array_map(static fn ($id) => money_account_id($id), $raw);
    if (count(array_unique($ids)) !== count($ids)) throw new InvalidArgumentException('Each participant can only be selected once.');
    $existing = [];
    if ($expenseId !== null) foreach (group_expense_participants($pdo, $expenseId) as $row) $existing[] = (int) $row['account_id'];
    foreach ($ids as $id) if (!in_array($id, $memberIds, true) && !in_array($id, $existing, true)) throw new InvalidArgumentException('New participants must be current group members.');
    $data['trip_id'] = $tripId;
    $data['payer_id'] = (int) $payer;
    $splitType = is_string($input['split_type'] ?? null) ? $input['split_type'] : 'equal';
    if (!in_array($splitType, ['equal', 'custom'], true)) throw new InvalidArgumentException('Choose an equal or custom split.');
    $data['split_type'] = $splitType;
    if ($splitType === 'equal') {
        $data['shares'] = money_equal_shares($data['amount_minor'], $ids);
    } else {
        $rawShares = $input['shares'] ?? null;
        if (!is_array($rawShares)) throw new InvalidArgumentException('Enter a custom share for every selected participant.');
        $shares = [];
        $totalShares = 0;
        foreach ($ids as $id) {
            $rawShare = $rawShares[(string) $id] ?? $rawShares[$id] ?? null;
            if (!is_string($rawShare)) throw new InvalidArgumentException('Enter a custom share for every selected participant.');
            $shareMinor = money_parse_amount($rawShare, $data['currency']);
            $totalShares = money_add($totalShares, $shareMinor);
            $shares[$id] = $shareMinor;
        }
        if ($totalShares !== $data['amount_minor']) throw new InvalidArgumentException('Custom shares must add up to the expense total.');
        $data['shares'] = $shares;
    }
    return $data;
}

function save_group_expense_participants(PDO $pdo, int $expenseId, array $shares): void
{
    $statement = $pdo->prepare('INSERT INTO expense_participants (expense_id, account_id, share_minor) VALUES (?, ?, ?)');
    foreach ($shares as $accountId => $share) $statement->execute([$expenseId, $accountId, $share]);
}

function personal_expenses(PDO $pdo, int $ownerId, ?int $tripId = null, array $filters = []): array
{
    $sql =
        'SELECT e.id, e.description, e.purchase_date, e.amount_minor, e.currency, e.trip_id,
                e.card_charge_minor, e.card_charge_currency,
                e.revision, e.created_at, e.updated_at, t.name AS trip_name
         FROM expenses e
         LEFT JOIN trips t ON t.id = e.trip_id AND t.owner_id = e.owner_id AND t.group_id IS NULL
         WHERE e.owner_id = ? AND e.group_id IS NULL';
    $params = [$ownerId];
    if ($tripId !== null) {
        $sql .= ' AND e.trip_id = ?';
        $params[] = $tripId;
    }
    [$filterSql, $filterParams] = expense_filter_sql($filters);
    $sql .= $filterSql;
    $statement = $pdo->prepare($sql . ' ORDER BY e.purchase_date DESC, e.id DESC');
    $statement->execute(array_merge($params, $filterParams));
    return $statement->fetchAll();
}

function normalize_expense_filters(array $input): array
{
    $from = valid_optional_date(is_string($input['from'] ?? null) ? $input['from'] : null);
    $to = valid_optional_date(is_string($input['to'] ?? null) ? $input['to'] : null);
    if ($from !== null && $to !== null && $from > $to) throw new InvalidArgumentException('The end date must be on or after the start date.');
    $currency = is_string($input['currency'] ?? null) ? $input['currency'] : '';
    if ($currency !== '') money_precision($currency);
    $convertTo = is_string($input['convert_to'] ?? null) ? $input['convert_to'] : '';
    if ($convertTo !== '') money_precision($convertTo);
    return ['from' => $from ?? '', 'to' => $to ?? '', 'currency' => $currency, 'convert_to' => $convertTo];
}

function expense_filter_sql(array $filters): array
{
    $sql = '';
    $params = [];
    if (($filters['from'] ?? '') !== '') { $sql .= ' AND e.purchase_date >= ?'; $params[] = $filters['from']; }
    if (($filters['to'] ?? '') !== '') { $sql .= ' AND e.purchase_date <= ?'; $params[] = $filters['to']; }
    if (($filters['currency'] ?? '') !== '') { $sql .= ' AND e.currency = ?'; $params[] = $filters['currency']; }
    return [$sql, $params];
}

function personal_expense(PDO $pdo, int $ownerId, int $expenseId): ?array
{
    $statement = $pdo->prepare(
        'SELECT e.id, e.owner_id, e.group_id, e.created_by, e.trip_id, e.description,
                e.purchase_date, e.purchase_time, e.purchase_timezone, e.amount_minor, e.currency,
                e.notes, e.card_charge_minor, e.card_charge_currency, e.revision,
                e.created_at, e.updated_at, t.name AS trip_name
         FROM expenses e
         LEFT JOIN trips t ON t.id = e.trip_id AND t.owner_id = e.owner_id AND t.group_id IS NULL
         WHERE e.id = ? AND e.owner_id = ? AND e.group_id IS NULL'
    );
    $statement->execute([$expenseId, $ownerId]);
    return $statement->fetch() ?: null;
}

function personal_trips(PDO $pdo, int $ownerId): array
{
    $statement = $pdo->prepare('SELECT id, name FROM trips WHERE owner_id = ? AND group_id IS NULL ORDER BY name, id');
    $statement->execute([$ownerId]);
    return $statement->fetchAll();
}

function create_personal_expense(PDO $pdo, int $ownerId, array $input): int
{
    $expense = validate_personal_expense($pdo, $ownerId, $input);
    $pdo->beginTransaction();
    try {
        $statement = $pdo->prepare(
            'INSERT INTO expenses
                (owner_id, created_by, trip_id, description, purchase_date, purchase_time, purchase_timezone,
                 amount_minor, currency, notes, card_charge_minor, card_charge_currency)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $statement->execute([
            $ownerId, $ownerId, $expense['trip_id'], $expense['description'], $expense['purchase_date'],
            $expense['purchase_time'], $expense['purchase_timezone'], $expense['amount_minor'], $expense['currency'],
            $expense['notes'], $expense['card_charge_minor'], $expense['card_charge_currency'],
        ]);
        $expenseId = (int) $pdo->lastInsertId();
        write_expense_activity($pdo, $expenseId, $ownerId, $ownerId, null, 'created');
        $pdo->commit();
        return $expenseId;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }
}

function update_personal_expense(PDO $pdo, int $ownerId, int $expenseId, int $revision, array $input): void
{
    $current = personal_expense($pdo, $ownerId, $expenseId);
    if (!$current) {
        throw new DomainException('Expense not found.');
    }
    if ((int) $current['revision'] !== $revision) {
        throw new StaleExpenseException('This expense changed after you opened it. Review your submitted values before saving again.');
    }
    $expense = validate_personal_expense($pdo, $ownerId, $input);

    $pdo->beginTransaction();
    try {
        $statement = $pdo->prepare(
            'UPDATE expenses
             SET trip_id = ?, description = ?, purchase_date = ?, purchase_time = ?, purchase_timezone = ?,
                 amount_minor = ?, currency = ?, notes = ?, card_charge_minor = ?, card_charge_currency = ?,
                 revision = revision + 1, updated_at = CURRENT_TIMESTAMP
             WHERE id = ? AND owner_id = ? AND group_id IS NULL AND revision = ?'
        );
        $statement->execute([
            $expense['trip_id'], $expense['description'], $expense['purchase_date'], $expense['purchase_time'],
            $expense['purchase_timezone'], $expense['amount_minor'], $expense['currency'], $expense['notes'],
            $expense['card_charge_minor'], $expense['card_charge_currency'], $expenseId, $ownerId, $revision,
        ]);
        if ($statement->rowCount() !== 1) {
            $current = personal_expense($pdo, $ownerId, $expenseId);
            if (!$current) {
                throw new DomainException('Expense not found.');
            }
            throw new StaleExpenseException('This expense changed after you opened it. Review your submitted values before saving again.');
        }
        write_expense_activity($pdo, $expenseId, $ownerId, $ownerId, null, 'updated');
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }
}

function delete_personal_expense(PDO $pdo, int $ownerId, int $expenseId, int $revision): void
{
    $pdo->beginTransaction();
    try {
        $statement = $pdo->prepare('DELETE FROM expenses WHERE id = ? AND owner_id = ? AND group_id IS NULL AND revision = ?');
        $statement->execute([$expenseId, $ownerId, $revision]);
        if ($statement->rowCount() !== 1) {
            $current = personal_expense($pdo, $ownerId, $expenseId);
            if (!$current) {
                throw new DomainException('Expense not found.');
            }
            throw new StaleExpenseException('This expense changed after you opened it. Review it before deleting.');
        }
        write_expense_activity($pdo, $expenseId, $ownerId, $ownerId, null, 'deleted');
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }
}

function validate_personal_expense(PDO $pdo, int $ownerId, array $input): array
{
    $description = is_string($input['description'] ?? null) ? trim($input['description']) : '';
    $descriptionLength = preg_match_all('/./us', $description, $matches);
    if ($description === '' || $descriptionLength === false || $descriptionLength > 255) {
        throw new InvalidArgumentException('Enter a description up to 255 characters.');
    }

    $purchaseDate = valid_optional_date($input['purchase_date'] ?? null);
    if ($purchaseDate === null) {
        throw new InvalidArgumentException('Enter a purchase date.');
    }
    $currency = is_string($input['currency'] ?? null) ? $input['currency'] : '';
    $amountInput = is_string($input['amount'] ?? null) ? $input['amount'] : '';
    $amountMinor = money_parse_amount($amountInput, $currency);

    $purchaseTime = is_string($input['purchase_time'] ?? null) ? trim($input['purchase_time']) : '';
    $timezone = is_string($input['purchase_timezone'] ?? null) ? trim($input['purchase_timezone']) : '';
    if (($purchaseTime === '') !== ($timezone === '')) {
        throw new InvalidArgumentException('Enter both a local purchase time and its timezone.');
    }
    if ($purchaseTime !== '') {
        if (preg_match('/\A([01][0-9]|2[0-3]):([0-5][0-9])(?::([0-5][0-9]))?\z/', $purchaseTime, $timeParts) !== 1) {
            throw new InvalidArgumentException('Enter a valid local purchase time.');
        }
        if (!in_array($timezone, DateTimeZone::listIdentifiers(DateTimeZone::ALL), true)) {
            throw new InvalidArgumentException('Choose a valid purchase timezone.');
        }
        $purchaseTime = sprintf('%s:%s:%s', $timeParts[1], $timeParts[2], $timeParts[3] ?? '00');
    } else {
        $purchaseTime = null;
        $timezone = null;
    }

    $notes = is_string($input['notes'] ?? null) ? trim($input['notes']) : '';
    $notes = $notes === '' ? null : $notes;
    $tripId = null;
    if (($input['trip_id'] ?? '') !== '') {
        $candidate = filter_var($input['trip_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($candidate === false) {
            throw new InvalidArgumentException('Choose one of your personal trips.');
        }
        $statement = $pdo->prepare('SELECT id FROM trips WHERE id = ? AND owner_id = ? AND group_id IS NULL');
        $statement->execute([(int) $candidate, $ownerId]);
        if ($statement->fetchColumn() === false) {
            throw new InvalidArgumentException('Choose one of your personal trips.');
        }
        $tripId = (int) $candidate;
    }

    $cardCurrency = is_string($input['card_charge_currency'] ?? null) ? $input['card_charge_currency'] : '';
    $cardAmount = is_string($input['card_charge_amount'] ?? null) ? $input['card_charge_amount'] : '';
    if (($cardCurrency === '') !== ($cardAmount === '')) {
        throw new InvalidArgumentException('Enter both the card-charge amount and currency, or leave both blank.');
    }
    $cardChargeMinor = null;
    $cardChargeCurrency = null;
    if ($cardCurrency !== '') {
        $cardChargeMinor = money_parse_amount($cardAmount, $cardCurrency);
        $cardChargeCurrency = $cardCurrency;
    }

    return [
        'description' => $description,
        'purchase_date' => $purchaseDate,
        'purchase_time' => $purchaseTime,
        'purchase_timezone' => $timezone,
        'amount_minor' => $amountMinor,
        'currency' => $currency,
        'notes' => $notes,
        'trip_id' => $tripId,
        'card_charge_minor' => $cardChargeMinor,
        'card_charge_currency' => $cardChargeCurrency,
    ];
}

function write_expense_activity(PDO $pdo, int $expenseId, int $actorId, ?int $ownerId, ?int $groupId, string $action): void
{
    $statement = $pdo->prepare(
        'INSERT INTO expense_activity (expense_id, actor_id, owner_id, group_id, action) VALUES (?, ?, ?, ?, ?)'
    );
    $statement->execute([$expenseId, $actorId, $ownerId, $groupId, $action]);
}
