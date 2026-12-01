<?php
declare(strict_types=1);

function valid_name(string $name): string
{
    $name = trim($name);
    $characterCount = preg_match_all('/./us', $name, $matches);
    if ($name === '' || $characterCount === false || $characterCount > 120) {
        throw new InvalidArgumentException('Enter a name up to 120 characters.');
    }
    return $name;
}

function create_group(PDO $pdo, int $ownerId, string $name): int
{
    $name = valid_name($name);
    $pdo->beginTransaction();
    try {
        $statement = $pdo->prepare('INSERT INTO `groups` (name, owner_id) VALUES (?, ?)');
        $statement->execute([$name, $ownerId]);
        $groupId = (int) $pdo->lastInsertId();
        $statement = $pdo->prepare('INSERT INTO group_memberships (group_id, account_id) VALUES (?, ?)');
        $statement->execute([$groupId, $ownerId]);
        $pdo->commit();
        return $groupId;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }
}

function current_groups(PDO $pdo, int $accountId): array
{
    $statement = $pdo->prepare(
        'SELECT g.id, g.name, g.owner_id, g.created_at, a.username AS owner_name
         FROM `groups` g
         JOIN group_memberships gm ON gm.group_id = g.id
         JOIN accounts a ON a.id = g.owner_id
         WHERE gm.account_id = ? AND gm.removed_at IS NULL
         ORDER BY g.name, g.id'
    );
    $statement->execute([$accountId]);
    return $statement->fetchAll();
}

function current_group(PDO $pdo, int $accountId, int $groupId): ?array
{
    $statement = $pdo->prepare(
        'SELECT g.id, g.name, g.owner_id
         FROM `groups` g
         JOIN group_memberships gm ON gm.group_id = g.id AND gm.account_id = ? AND gm.removed_at IS NULL
         WHERE g.id = ?'
    );
    $statement->execute([$accountId, $groupId]);
    return $statement->fetch() ?: null;
}

function group_members(PDO $pdo, int $accountId, int $groupId): ?array
{
    if (!current_group($pdo, $accountId, $groupId)) {
        return null;
    }
    $statement = $pdo->prepare(
        'SELECT a.username, gm.account_id, gm.added_at, g.owner_id
         FROM group_memberships gm
         JOIN accounts a ON a.id = gm.account_id
         JOIN `groups` g ON g.id = gm.group_id
         WHERE gm.group_id = ? AND gm.removed_at IS NULL
         ORDER BY (gm.account_id = g.owner_id) DESC, a.username'
    );
    $statement->execute([$groupId]);
    return $statement->fetchAll();
}

function add_group_member(PDO $pdo, int $actorId, int $groupId, string $username): void
{
    $group = current_group($pdo, $actorId, $groupId);
    if (!$group || (int) $group['owner_id'] !== $actorId) {
        throw new DomainException('Only the group owner can manage membership.');
    }
    $username = normalize_username($username);
    if ($username === '') {
        throw new InvalidArgumentException('Enter an existing account username.');
    }
    $statement = $pdo->prepare('SELECT id, email_verified_at FROM accounts WHERE username = ?');
    $statement->execute([$username]);
    $memberAccount = $statement->fetch();
    if (!$memberAccount) {
        throw new InvalidArgumentException('That account does not exist.');
    }
    if ($memberAccount['email_verified_at'] === null) throw new InvalidArgumentException('That account must verify its email before joining a group.');
    $memberId = (int) $memberAccount['id'];
    try {
        $statement = $pdo->prepare('SELECT removed_at FROM group_memberships WHERE group_id = ? AND account_id = ?');
        $statement->execute([$groupId, (int) $memberId]);
        $removedAt = $statement->fetchColumn();
        if ($removedAt === false) {
            $pdo->prepare('INSERT INTO group_memberships (group_id, account_id) VALUES (?, ?)')->execute([$groupId, (int) $memberId]);
        } elseif ($removedAt === null) {
            throw new InvalidArgumentException('That account is already a group member.');
        } else {
            $pdo->prepare('UPDATE group_memberships SET removed_at = NULL, added_at = CURRENT_TIMESTAMP WHERE group_id = ? AND account_id = ?')->execute([$groupId, (int) $memberId]);
        }
    } catch (PDOException $error) {
        if (is_unique_constraint_error($error)) {
            throw new InvalidArgumentException('That account is already a group member.');
        }
        throw $error;
    }
}

function remove_group_member(PDO $pdo, int $actorId, int $groupId, string $username): void
{
    $group = current_group($pdo, $actorId, $groupId);
    if (!$group || (int) $group['owner_id'] !== $actorId) {
        throw new DomainException('Only the group owner can manage membership.');
    }
    $username = normalize_username($username);
    if ($username === '') {
        throw new InvalidArgumentException('Select an existing group member.');
    }
    $statement = $pdo->prepare('SELECT id FROM accounts WHERE username = ?');
    $statement->execute([$username]);
    $memberId = $statement->fetchColumn();
    if ($memberId === false || (int) $memberId === (int) $group['owner_id']) {
        throw new InvalidArgumentException('The owner must remain a group member.');
    }
    $statement = $pdo->prepare('UPDATE group_memberships SET removed_at = CURRENT_TIMESTAMP WHERE group_id = ? AND account_id = ? AND removed_at IS NULL');
    $statement->execute([$groupId, (int) $memberId]);
    if ($statement->rowCount() !== 1) {
        throw new InvalidArgumentException('That account is not a current group member.');
    }
}

function accessible_trips(PDO $pdo, int $accountId): array
{
    $statement = $pdo->prepare(
        'SELECT t.id, t.name, t.owner_id, t.group_id, t.starts_on, t.ends_on, t.timezone,
                g.name AS group_name, owner.username AS owner_name
         FROM trips t
         JOIN accounts owner ON owner.id = t.owner_id
         LEFT JOIN `groups` g ON g.id = t.group_id
         LEFT JOIN group_memberships gm ON gm.group_id = t.group_id AND gm.account_id = ? AND gm.removed_at IS NULL
         WHERE (t.group_id IS NULL AND t.owner_id = ?) OR gm.account_id IS NOT NULL
         ORDER BY (t.starts_on IS NULL), t.starts_on, t.id'
    );
    $statement->execute([$accountId, $accountId]);
    return $statement->fetchAll();
}

function accessible_trip(PDO $pdo, int $accountId, int $tripId): ?array
{
    $statement = $pdo->prepare(
        'SELECT t.id, t.name, t.owner_id, t.created_by, t.group_id, t.starts_on, t.ends_on, t.timezone,
                g.name AS group_name
         FROM trips t
         LEFT JOIN `groups` g ON g.id = t.group_id
         LEFT JOIN group_memberships gm ON gm.group_id = t.group_id AND gm.account_id = ? AND gm.removed_at IS NULL
         WHERE t.id = ? AND ((t.group_id IS NULL AND t.owner_id = ?) OR gm.account_id IS NOT NULL)'
    );
    $statement->execute([$accountId, $tripId, $accountId]);
    return $statement->fetch() ?: null;
}

function create_trip(PDO $pdo, int $accountId, array $input): int
{
    [$name, $startsOn, $endsOn, $timezone] = validate_trip_details($input);
    $groupId = null;
    if (($input['audience'] ?? 'personal') === 'group') {
        $candidate = filter_var($input['group_id'] ?? null, FILTER_VALIDATE_INT);
        $group = $candidate === false ? null : current_group($pdo, $accountId, (int) $candidate);
        if (!$group || (int) $group['owner_id'] !== $accountId) {
            throw new DomainException('Only a group owner can create a group trip.');
        }
        $groupId = (int) $group['id'];
    } elseif (($input['audience'] ?? 'personal') !== 'personal') {
        throw new InvalidArgumentException('Choose a personal trip or a group you own.');
    }

    $statement = $pdo->prepare(
        'INSERT INTO trips (name, owner_id, created_by, group_id, starts_on, ends_on, timezone)
         VALUES (?, ?, ?, ?, ?, ?, ?)'
    );
    $statement->execute([$name, $accountId, $accountId, $groupId, $startsOn, $endsOn, $timezone]);
    return (int) $pdo->lastInsertId();
}

function update_trip(PDO $pdo, int $accountId, int $tripId, array $input): void
{
    $trip = accessible_trip($pdo, $accountId, $tripId);
    if (!$trip || (int) $trip['owner_id'] !== $accountId) {
        throw new DomainException('You cannot edit this trip.');
    }
    if ($trip['group_id'] !== null) {
        $group = current_group($pdo, $accountId, (int) $trip['group_id']);
        if (!$group || (int) $group['owner_id'] !== $accountId) {
            throw new DomainException('Only the group owner can edit group trip details.');
        }
    }
    [$name, $startsOn, $endsOn, $timezone] = validate_trip_details($input);
    $statement = $pdo->prepare('UPDATE trips SET name = ?, starts_on = ?, ends_on = ?, timezone = ? WHERE id = ?');
    $statement->execute([$name, $startsOn, $endsOn, $timezone, $tripId]);
}

function validate_trip_details(array $input): array
{
    $name = valid_name(is_string($input['name'] ?? null) ? $input['name'] : '');
    $startsOn = valid_optional_date($input['starts_on'] ?? null);
    $endsOn = valid_optional_date($input['ends_on'] ?? null);
    if ($startsOn !== null && $endsOn !== null && $startsOn > $endsOn) {
        throw new InvalidArgumentException('The trip end date must be on or after its start date.');
    }
    $timezone = is_string($input['timezone'] ?? null) ? $input['timezone'] : '';
    if (!in_array($timezone, DateTimeZone::listIdentifiers(DateTimeZone::ALL), true)) {
        throw new InvalidArgumentException('Choose a valid IANA timezone.');
    }
    return [$name, $startsOn, $endsOn, $timezone];
}

function valid_optional_date(mixed $value): ?string
{
    if ($value === null || $value === '') {
        return null;
    }
    if (!is_string($value)) {
        throw new InvalidArgumentException('Enter a valid date.');
    }
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    if (!$date || $date->format('Y-m-d') !== $value) {
        throw new InvalidArgumentException('Enter a valid date.');
    }
    return $value;
}
