<?php
declare(strict_types=1);

function pending_group_invitations(PDO $pdo, int $actorId, int $groupId): array
{
    $group = current_group($pdo, $actorId, $groupId);
    if (!$group || (int) $group['owner_id'] !== $actorId) return [];
    $statement = $pdo->prepare('SELECT id, email, expires_at FROM group_invitations WHERE group_id = ? AND revoked_at IS NULL AND accepted_at IS NULL AND expires_at > ? ORDER BY created_at DESC');
    $statement->execute([$groupId, gmdate('Y-m-d H:i:s')]);
    return $statement->fetchAll();
}

function create_group_invitation(PDO $pdo, array $config, int $actorId, int $groupId, string $emailInput): void
{
    $group = current_group($pdo, $actorId, $groupId);
    if (!$group || (int) $group['owner_id'] !== $actorId) throw new DomainException('Only the group owner can invite people.');
    if (!app_url_is_https_origin((string) ($config['base_url'] ?? ''))) throw new RuntimeException('Configure an HTTPS application address before sending invitations.');
    $email = normalize_email($emailInput);
    if ($email === '') throw new InvalidArgumentException('Enter a valid email address.');
    $statement = $pdo->prepare('SELECT a.id, gm.account_id AS member_id, gm.removed_at FROM accounts a LEFT JOIN group_memberships gm ON gm.account_id = a.id AND gm.group_id = ? WHERE a.email = ?');
    $statement->execute([$groupId, $email]);
    $existing = $statement->fetch();
    if ($existing && $existing['member_id'] !== null && $existing['removed_at'] === null) throw new InvalidArgumentException('That account is already a group member.');
    $statement = $pdo->prepare('SELECT COUNT(*) FROM group_invitations WHERE group_id = ? AND email = ? AND revoked_at IS NULL AND accepted_at IS NULL AND expires_at > ?');
    $statement->execute([$groupId, $email, gmdate('Y-m-d H:i:s')]);
    if ((int) $statement->fetchColumn() > 0) throw new InvalidArgumentException('An active invitation already exists for that address.');

    $token = bin2hex(random_bytes(32));
    $statement = $pdo->prepare('INSERT INTO group_invitations (group_id, created_by, email, token_digest, expires_at) VALUES (?, ?, ?, ?, ?)');
    $statement->execute([$groupId, $actorId, $email, hash('sha256', $token), gmdate('Y-m-d H:i:s', time() + 604800)]);
    $url = rtrim((string) $config['base_url'], '/') . '/group-invitation#' . rawurlencode($token);
    $subject = 'You are invited to a TripSplit group';
    $body = "You have been invited to join the group \"" . $group['name'] . "\". Sign in with this email address and open the link within 7 days to accept.\n\n" . $url . "\n";
    $sent = false;
    if (isset($config['mail_sender']) && is_callable($config['mail_sender'])) {
        $sent = (bool) ($config['mail_sender'])($email, $subject, $body);
    } else {
        $from = (string) ($config['mail_from'] ?? '');
        if ($from !== '' && !preg_match('/[\r\n]/', $from)) $sent = mail($email, $subject, $body, 'From: ' . $from . "\r\n" . 'Content-Type: text/plain; charset=UTF-8');
    }
    if (!$sent) {
        $statement = $pdo->prepare('UPDATE group_invitations SET revoked_at = CURRENT_TIMESTAMP WHERE token_digest = ?');
        $statement->execute([hash('sha256', $token)]);
        throw new RuntimeException('Invitation email could not be delivered.');
    }
}

function revoke_group_invitation(PDO $pdo, int $actorId, int $groupId, int $invitationId): void
{
    $group = current_group($pdo, $actorId, $groupId);
    if (!$group || (int) $group['owner_id'] !== $actorId) throw new DomainException('Only the group owner can manage invitations.');
    $statement = $pdo->prepare('UPDATE group_invitations SET revoked_at = CURRENT_TIMESTAMP WHERE id = ? AND group_id = ? AND revoked_at IS NULL AND accepted_at IS NULL');
    $statement->execute([$invitationId, $groupId]);
    if ($statement->rowCount() !== 1) throw new InvalidArgumentException('That invitation is no longer active.');
}

function accept_group_invitation(PDO $pdo, array $account, mixed $token): bool
{
    if (!is_string($token) || preg_match('/\A[a-f0-9]{64}\z/', $token) !== 1 || ($account['email_verified_at'] ?? null) === null) return false;
    $pdo->beginTransaction();
    try {
        $lock = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
        $statement = $pdo->prepare('SELECT id, group_id, created_by, email, expires_at, revoked_at, accepted_at FROM group_invitations WHERE token_digest = ?' . $lock);
        $statement->execute([hash('sha256', $token)]);
        $invite = $statement->fetch();
        $statement->closeCursor();
        if (!$invite || $invite['email'] !== strtolower((string) $account['email']) || $invite['revoked_at'] !== null || $invite['accepted_at'] !== null || strtotime($invite['expires_at'] . ' UTC') <= time()) {
            $pdo->commit();
            return false;
        }
        $statement = $pdo->prepare('SELECT g.owner_id, gm.removed_at FROM `groups` g LEFT JOIN group_memberships gm ON gm.group_id = g.id AND gm.account_id = g.owner_id WHERE g.id = ?');
        $statement->execute([$invite['group_id']]);
        $group = $statement->fetch();
        $statement->closeCursor();
        if (!$group || (int) $group['owner_id'] !== (int) $invite['created_by'] || $group['removed_at'] !== null) {
            $pdo->commit();
            return false;
        }
        $statement = $pdo->prepare('SELECT removed_at FROM group_memberships WHERE group_id = ? AND account_id = ?');
        $statement->execute([$invite['group_id'], $account['id']]);
        $removedAt = $statement->fetchColumn();
        $statement->closeCursor();
        if ($removedAt === false) {
            $statement = $pdo->prepare('INSERT INTO group_memberships (group_id, account_id) VALUES (?, ?)');
            $statement->execute([$invite['group_id'], $account['id']]);
        } elseif ($removedAt !== null) {
            $statement = $pdo->prepare('UPDATE group_memberships SET removed_at = NULL, added_at = CURRENT_TIMESTAMP WHERE group_id = ? AND account_id = ?');
            $statement->execute([$invite['group_id'], $account['id']]);
        }
        $statement = $pdo->prepare('UPDATE group_invitations SET accepted_at = CURRENT_TIMESTAMP WHERE id = ?');
        $statement->execute([$invite['id']]);
        $pdo->commit();
        return true;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
}

function group_invitation_page(): string
{
    return '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="referrer" content="no-referrer"><title>Group invitation · TripSplit</title></head><body><main><h1>Group invitation</h1><p id="result" role="status">Checking invitation…</p><script>const token=location.hash.slice(1);history.replaceState(null,"",location.pathname);fetch("/group-invitation/accept",{method:"POST",headers:{"Content-Type":"application/x-www-form-urlencoded"},body:new URLSearchParams({token}),credentials:"same-origin"}).then(async r=>{const t=await r.text();document.getElementById("result").innerHTML=r.ok?"Invitation accepted. <a href=\"/groups\">Open your groups</a>":r.status===401?"Please <a href=\"/login\">sign in</a> to the invited email address, then reopen the invitation link.":t}).catch(()=>{document.getElementById("result").textContent="Could not check this invitation while offline."});</script></main></body></html>';
}
