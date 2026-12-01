<?php
declare(strict_types=1);

function create_guest_settlement_link(PDO $pdo, int $actorId, int $groupId, int $days): string
{
    $group = current_group($pdo, $actorId, $groupId);
    if (!$group || (int) $group['owner_id'] !== $actorId) throw new DomainException('Only the group owner can create a guest link.');
    if (!in_array($days, [1, 7, 14, 30], true)) throw new InvalidArgumentException('Choose an expiry of 1, 7, 14, or 30 days.');
    $token = bin2hex(random_bytes(32));
    $expires = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify('+' . $days . ' days')->format('Y-m-d H:i:s');
    $pdo->beginTransaction();
    try {
        $lockSql = 'SELECT owner_id FROM `groups` WHERE id = ?' . ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '');
        $lock = $pdo->prepare($lockSql);
        $lock->execute([$groupId]);
        if ((int) $lock->fetchColumn() !== $actorId) throw new DomainException('Only the group owner can create a guest link.');
        $pdo->prepare('UPDATE guest_settlement_links SET active_slot = NULL WHERE group_id = ? AND active_slot = 1 AND (revoked_at IS NOT NULL OR expires_at <= CURRENT_TIMESTAMP)')->execute([$groupId]);
        $active = $pdo->prepare('SELECT id FROM guest_settlement_links WHERE group_id = ? AND active_slot = 1');
        $active->execute([$groupId]);
        if ($active->fetchColumn() !== false) throw new DomainException('Revoke the active guest link before creating another.');
        $statement = $pdo->prepare('INSERT INTO guest_settlement_links (group_id, created_by, token_digest, expires_at, active_slot) VALUES (?, ?, ?, ?, 1)');
        $statement->execute([$groupId, $actorId, hash('sha256', $token), $expires]);
        $pdo->commit();
        return $token;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
}

function active_guest_settlement_link(PDO $pdo, int $actorId, int $groupId): ?array
{
    $group = current_group($pdo, $actorId, $groupId);
    if (!$group || (int) $group['owner_id'] !== $actorId) return null;
    $statement = $pdo->prepare('SELECT id, expires_at, created_at FROM guest_settlement_links WHERE group_id = ? AND active_slot = 1 AND revoked_at IS NULL AND expires_at > CURRENT_TIMESTAMP');
    $statement->execute([$groupId]);
    return $statement->fetch() ?: null;
}

function revoke_guest_settlement_link(PDO $pdo, int $actorId, int $groupId): void
{
    $group = current_group($pdo, $actorId, $groupId);
    if (!$group || (int) $group['owner_id'] !== $actorId) throw new DomainException('Only the group owner can revoke a guest link.');
    $statement = $pdo->prepare('UPDATE guest_settlement_links SET revoked_at = CURRENT_TIMESTAMP, active_slot = NULL WHERE group_id = ? AND active_slot = 1 AND revoked_at IS NULL AND expires_at > CURRENT_TIMESTAMP');
    $statement->execute([$groupId]);
    if ($statement->rowCount() !== 1) throw new DomainException('There is no active guest link to revoke.');
}

function guest_settlement_for_token(PDO $pdo, mixed $token): ?array
{
    if (!is_string($token) || preg_match('/\A[a-f0-9]{64}\z/', $token) !== 1) return null;
    $statement = $pdo->prepare('SELECT l.group_id, g.name AS group_name, g.owner_id FROM guest_settlement_links l JOIN `groups` g ON g.id = l.group_id WHERE l.token_digest = ? AND l.active_slot = 1 AND l.revoked_at IS NULL AND l.expires_at > CURRENT_TIMESTAMP');
    $statement->execute([hash('sha256', $token)]);
    $link = $statement->fetch();
    if (!$link) return null;
    $settlement = group_settlement($pdo, (int) $link['owner_id'], (int) $link['group_id']);
    return ['group_name' => $link['group_name'], 'balances' => $settlement['balances'], 'suggestions' => $settlement['suggestions'], 'names' => $settlement['names']];
}

function guest_settlement_fragment(array $summary): string
{
    $balances = '';
    foreach ($summary['balances'] as $currency => $accountBalances) {
        foreach ($accountBalances as $accountId => $minor) {
            $name = escape_html((string) ($summary['names'][$accountId] ?? 'Group member'));
            $balances .= '<li>' . $name . ': ' . escape_html($currency) . ' ' . escape_html(money_format_minor((int) $minor, $currency)) . '</li>';
        }
    }
    if ($balances === '') $balances = '<li>No balances to settle.</li>';
    $suggestions = '';
    foreach ($summary['suggestions'] as $suggestion) {
        $from = escape_html((string) ($summary['names'][$suggestion['from_id']] ?? 'Group member'));
        $to = escape_html((string) ($summary['names'][$suggestion['to_id']] ?? 'Group member'));
        $suggestions .= '<li>' . $from . ' pays ' . $to . ' ' . escape_html($suggestion['currency']) . ' ' . escape_html(money_format_minor((int) $suggestion['amount_minor'], $suggestion['currency'])) . '</li>';
    }
    if ($suggestions === '') $suggestions = '<li>Nothing to settle.</li>';
    return '<h1>' . escape_html($summary['group_name']) . ' · Settlement</h1><h2>Balances</h2><ul>' . $balances . '</ul><h2>Suggested payments</h2><ul>' . $suggestions . '</ul><p class="quiet-text">This is the live whole-group settlement summary.</p>';
}

function guest_settlement_page(): string
{
    return '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="referrer" content="no-referrer"><title>Group settlement · TripSplit</title><link rel="stylesheet" href="/styles.css"></head><body><main class="page-content"><p class="site-brand">TripSplit</p><div id="guest-settlement" role="status">Opening the shared settlement…</div></main><script src="/guest.js" defer></script></body></html>';
}

function guest_link_management_page(array $account, array $group, ?array $active, ?string $issuedUrl = null, ?string $error = null): string
{
    $groupId = (int) $group['id'];
    $token = escape_html(csrf_token());
    $notice = $error === null ? '' : '<p class="form-error" role="alert">' . escape_html($error) . '</p>';
    $issued = $issuedUrl === null ? '' : '<section class="content-section"><h2>New guest link</h2><p>Copy this link now. For security, the token cannot be shown again after you leave this page.</p><label for="guest-link-output">Shareable link</label><input id="guest-link-output" value="' . escape_html($issuedUrl) . '" readonly></section>';
    if ($active !== null) {
        $controls = '<p>Active until ' . escape_html($active['expires_at']) . '. The link itself is available only when first created.</p><form method="post" action="/groups/' . $groupId . '/guest-link"><input type="hidden" name="csrf_token" value="' . $token . '"><input type="hidden" name="action" value="revoke"><button type="submit">Revoke guest link</button></form>';
    } else {
        $controls = '<p>Anyone holding the link can see member names and amounts in the live whole-group settlement, including changes while the link is active. It does not grant access to expenses, trips, itinerary, history, or editing.</p><form method="post" action="/groups/' . $groupId . '/guest-link" class="stacked-form"><input type="hidden" name="csrf_token" value="' . $token . '"><input type="hidden" name="action" value="create"><label for="guest-days">Link expires after</label><select id="guest-days" name="days"><option value="1">1 day</option><option value="7" selected>7 days</option><option value="14">14 days</option><option value="30">30 days</option></select><label class="choice-label"><input type="checkbox" name="disclosure" value="yes" required> I understand what this link shares.</label><button type="submit">Create guest link</button></form>';
    }
    $content = '<p><a href="/groups/' . $groupId . '/expenses">Back to group ledger</a></p><h1>Guest settlement link · ' . escape_html($group['name']) . '</h1>' . $notice . $issued . '<section class="content-section"><h2>Manage link</h2>' . $controls . '</section>';
    return app_page('Guest settlement link', $account, $content);
}
