<?php
declare(strict_types=1);

final class StaleItineraryException extends RuntimeException {}

function trip_itinerary(PDO $pdo, int $accountId, int $tripId): array
{
    $trip = accessible_trip($pdo, $accountId, $tripId);
    if (!$trip) return [];
    $statement = $pdo->prepare('SELECT i.*, t.timezone AS trip_timezone, c.manual_state FROM itinerary_items i JOIN trips t ON t.id = i.trip_id LEFT JOIN itinerary_checks c ON c.item_id = i.id AND c.account_id = ? WHERE i.trip_id = ? ORDER BY i.starts_on, i.start_time, i.id');
    $statement->execute([$accountId, $tripId]);
    $rows = $statement->fetchAll();
    foreach ($rows as &$row) {
        $row['effective_timezone'] = $row['timezone'] ?: $row['trip_timezone'];
        $row['auto_completed'] = itinerary_item_auto_completed($row, new DateTimeImmutable('now', new DateTimeZone($row['effective_timezone'])));
        $row['is_checked'] = $row['manual_state'] === null ? $row['auto_completed'] : (bool) $row['manual_state'];
    }
    unset($row);
    return $rows;
}

function itinerary_item_auto_completed(array $item, DateTimeImmutable $now): bool
{
    $timezone = new DateTimeZone((string) ($item['effective_timezone'] ?? $item['timezone'] ?? $item['trip_timezone'] ?? 'UTC'));
    $localNow = $now->setTimezone($timezone);
    if (($item['start_time'] ?? null) !== null || ($item['end_time'] ?? null) !== null) {
        $date = (string) (($item['end_time'] ?? null) !== null && ($item['ends_on'] ?? null) !== null ? $item['ends_on'] : $item['starts_on']);
        $time = (string) (($item['end_time'] ?? null) ?? ($item['start_time'] ?? '00:00:00'));
        if (strlen($time) === 5) $time .= ':00';
        $threshold = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $date . ' ' . $time, $timezone);
        return $threshold !== false && $localNow >= $threshold;
    }
    $lastDay = (string) (($item['ends_on'] ?? null) ?: $item['starts_on']);
    return $localNow->format('Y-m-d') > $lastDay;
}

function itinerary_item(PDO $pdo, int $accountId, int $itemId): ?array
{
    $statement = $pdo->prepare('SELECT i.*, t.timezone AS trip_timezone, t.group_id FROM itinerary_items i JOIN trips t ON t.id = i.trip_id WHERE i.id = ?');
    $statement->execute([$itemId]);
    $item = $statement->fetch();
    if (!$item || !accessible_trip($pdo, $accountId, (int) $item['trip_id'])) return null;
    $check = $pdo->prepare('SELECT manual_state FROM itinerary_checks WHERE item_id = ? AND account_id = ?');
    $check->execute([$itemId, $accountId]);
    $manualState = $check->fetchColumn();
    $item['manual_state'] = $manualState === false ? null : $manualState;
    $item['effective_timezone'] = $item['timezone'] ?: $item['trip_timezone'];
    $item['auto_completed'] = itinerary_item_auto_completed($item, new DateTimeImmutable('now', new DateTimeZone($item['effective_timezone'])));
    $item['is_checked'] = $item['manual_state'] === null ? $item['auto_completed'] : (bool) $item['manual_state'];
    return $item;
}

function create_itinerary_item(PDO $pdo, int $accountId, int $tripId, array $input): int
{
    $trip = accessible_trip($pdo, $accountId, $tripId);
    if (!$trip) throw new DomainException('You cannot add an item to this trip.');
    $data = validate_itinerary_item($input);
    $statement = $pdo->prepare('INSERT INTO itinerary_items (trip_id, created_by, title, starts_on, ends_on, start_time, end_time, timezone, location, notes, confirmation_number) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $statement->execute([$tripId, $accountId, $data['title'], $data['starts_on'], $data['ends_on'], $data['start_time'], $data['end_time'], $data['timezone'], $data['location'], $data['notes'], $data['confirmation_number']]);
    return (int) $pdo->lastInsertId();
}

function update_itinerary_item(PDO $pdo, int $accountId, int $itemId, int $revision, array $input): void
{
    $item = itinerary_item($pdo, $accountId, $itemId);
    if (!$item) throw new DomainException('Itinerary item not found.');
    if ($item['group_id'] === null && (int) accessible_trip($pdo, $accountId, (int) $item['trip_id'])['owner_id'] !== $accountId) throw new DomainException('You cannot edit this itinerary item.');
    if ((int) $item['revision'] !== $revision) throw new StaleItineraryException('This itinerary item changed after you opened it.');
    $data = validate_itinerary_item($input);
    $statement = $pdo->prepare('UPDATE itinerary_items SET title = ?, starts_on = ?, ends_on = ?, start_time = ?, end_time = ?, timezone = ?, location = ?, notes = ?, confirmation_number = ?, revision = revision + 1, updated_at = CURRENT_TIMESTAMP WHERE id = ? AND revision = ?');
    $statement->execute([$data['title'], $data['starts_on'], $data['ends_on'], $data['start_time'], $data['end_time'], $data['timezone'], $data['location'], $data['notes'], $data['confirmation_number'], $itemId, $revision]);
    if ($statement->rowCount() !== 1) throw new StaleItineraryException('This itinerary item changed after you opened it.');
}

function delete_itinerary_item(PDO $pdo, int $accountId, int $itemId, int $revision): void
{
    $item = itinerary_item($pdo, $accountId, $itemId);
    if (!$item) throw new DomainException('Itinerary item not found.');
    if ($item['group_id'] === null && (int) accessible_trip($pdo, $accountId, (int) $item['trip_id'])['owner_id'] !== $accountId) throw new DomainException('You cannot delete this itinerary item.');
    $statement = $pdo->prepare('DELETE FROM itinerary_items WHERE id = ? AND revision = ?');
    $statement->execute([$itemId, $revision]);
    if ($statement->rowCount() !== 1) throw new StaleItineraryException('This itinerary item changed after you opened it.');
}

function set_itinerary_check(PDO $pdo, int $accountId, int $itemId, bool $checked): void
{
    $item = itinerary_item($pdo, $accountId, $itemId);
    if (!$item) throw new DomainException('Itinerary item not found.');
    $statement = $pdo->prepare('SELECT item_id FROM itinerary_checks WHERE item_id = ? AND account_id = ?');
    $statement->execute([$itemId, $accountId]);
    if ($statement->fetchColumn() === false) {
        $pdo->prepare('INSERT INTO itinerary_checks (item_id, account_id, manual_state) VALUES (?, ?, ?)')->execute([$itemId, $accountId, $checked ? 1 : 0]);
    } else {
        $pdo->prepare('UPDATE itinerary_checks SET manual_state = ?, updated_at = CURRENT_TIMESTAMP WHERE item_id = ? AND account_id = ?')->execute([$checked ? 1 : 0, $itemId, $accountId]);
    }
}

function validate_itinerary_item(array $input): array
{
    $title = is_string($input['title'] ?? null) ? trim($input['title']) : '';
    $length = preg_match_all('/./us', $title, $matches);
    if ($title === '' || $length === false || $length > 255) throw new InvalidArgumentException('Enter a title up to 255 characters.');
    $startsOn = valid_optional_date($input['starts_on'] ?? null);
    if ($startsOn === null) throw new InvalidArgumentException('Choose a start date.');
    $endsOn = valid_optional_date($input['ends_on'] ?? null);
    if ($endsOn !== null && $endsOn < $startsOn) throw new InvalidArgumentException('The end date must be on or after the start date.');
    $startTime = normalize_local_time($input['start_time'] ?? null);
    $endTime = normalize_local_time($input['end_time'] ?? null);
    $timezone = is_string($input['timezone'] ?? null) ? trim($input['timezone']) : '';
    if ($timezone !== '' && !in_array($timezone, DateTimeZone::listIdentifiers(DateTimeZone::ALL), true)) throw new InvalidArgumentException('Choose a valid IANA timezone.');
    return [
        'title' => $title, 'starts_on' => $startsOn, 'ends_on' => $endsOn,
        'start_time' => $startTime, 'end_time' => $endTime, 'timezone' => $timezone === '' ? null : $timezone,
        'location' => bounded_optional_text($input['location'] ?? null, 255, 'location'),
        'notes' => bounded_optional_text($input['notes'] ?? null, 4000, 'notes'),
        'confirmation_number' => bounded_optional_text($input['confirmation_number'] ?? null, 120, 'confirmation number'),
    ];
}

function normalize_local_time(mixed $value): ?string
{
    if ($value === null || $value === '') return null;
    if (!is_string($value) || preg_match('/\A([01][0-9]|2[0-3]):([0-5][0-9])(?::([0-5][0-9]))?\z/', $value, $parts) !== 1) throw new InvalidArgumentException('Enter a valid local time.');
    return sprintf('%s:%s:%s', $parts[1], $parts[2], $parts[3] ?? '00');
}

function bounded_optional_text(mixed $value, int $maxLength, string $label): ?string
{
    $text = is_string($value) ? trim($value) : '';
    $length = preg_match_all('/./us', $text, $matches);
    if ($length === false || $length > $maxLength) throw new InvalidArgumentException('Keep the ' . $label . ' to ' . $maxLength . ' characters or fewer.');
    return $text === '' ? null : $text;
}
