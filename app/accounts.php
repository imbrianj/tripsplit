<?php
declare(strict_types=1);

function create_public_account(PDO $pdo, string $usernameInput, string $emailInput, string $password): array
{
    $username = normalize_username($usernameInput);
    $email = normalize_email($emailInput);
    if ($username === '' || $email === '' || strlen($password) < 12 || strlen($password) > 1024) {
        return ['ok' => false, 'message' => 'Enter a valid username, email, and password of at least 12 characters.'];
    }

    $token = bin2hex(random_bytes(32));
    $pdo->beginTransaction();
    try {
        $statement = $pdo->prepare('INSERT INTO accounts (username, email, password_hash) VALUES (?, ?, ?)');
        $statement->execute([$username, $email, password_hash($password, PASSWORD_DEFAULT)]);
        $accountId = (int) $pdo->lastInsertId();
        $statement = $pdo->prepare('INSERT INTO email_verification_tokens (account_id, token_digest, expires_at) VALUES (?, ?, ?)');
        $statement->execute([$accountId, hash('sha256', $token), date('Y-m-d H:i:s', time() + 86400)]);
        $pdo->commit();
        return ['ok' => true, 'id' => $accountId, 'email' => $email, 'token' => $token];
    } catch (PDOException $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if (is_unique_constraint_error($error)) {
            $statement = $pdo->prepare('SELECT id, password_hash, email_verified_at FROM accounts WHERE username = ? AND email = ?');
            $statement->execute([$username, $email]);
            $existing = $statement->fetch();
            if ($existing && $existing['email_verified_at'] === null && password_verify($password, $existing['password_hash'])) {
                $pdo->beginTransaction();
                try {
                    $statement = $pdo->prepare('DELETE FROM email_verification_tokens WHERE account_id = ?');
                    $statement->execute([$existing['id']]);
                    $statement = $pdo->prepare('INSERT INTO email_verification_tokens (account_id, token_digest, expires_at) VALUES (?, ?, ?)');
                    $statement->execute([$existing['id'], hash('sha256', $token), date('Y-m-d H:i:s', time() + 86400)]);
                    $pdo->commit();
                    return ['ok' => true, 'id' => (int) $existing['id'], 'email' => $email, 'token' => $token];
                } catch (Throwable $retryError) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    throw $retryError;
                }
            }
            return ['ok' => true, 'id' => null, 'email' => $email, 'token' => null];
        }
        throw $error;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
}

function registration_allowed(PDO $pdo, array $config, string $ipAddress): bool
{
    $key = hash_hmac('sha256', "signup\0" . $ipAddress, (string) $config['key']);
    $now = time();
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    $ignore = $driver === 'mysql' ? 'INSERT IGNORE' : 'INSERT OR IGNORE';
    $lock = $driver === 'mysql' ? ' FOR UPDATE' : '';
    $pdo->beginTransaction();
    try {
        $statement = $pdo->prepare($ignore . ' INTO login_attempts (throttle_key, failure_count, window_started_at, locked_until) VALUES (?, 0, ?, NULL)');
        $statement->execute([$key, $now]);
        $statement = $pdo->prepare('SELECT failure_count, window_started_at FROM login_attempts WHERE throttle_key = ?' . $lock);
        $statement->execute([$key]);
        $row = $statement->fetch();
        $count = $row && $now - (int) $row['window_started_at'] < 3600 ? (int) $row['failure_count'] : 0;
        if ($count >= 5) {
            $pdo->commit();
            return false;
        }
        $statement = $pdo->prepare('UPDATE login_attempts SET failure_count = ?, window_started_at = ?, locked_until = NULL WHERE throttle_key = ?');
        $statement->execute([$count + 1, $count === 0 ? $now : (int) $row['window_started_at'], $key]);
        $pdo->commit();
        return true;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
}

function discard_unmailed_account(PDO $pdo, int $accountId): void
{
    $statement = $pdo->prepare('DELETE FROM accounts WHERE id = ? AND email_verified_at IS NULL');
    $statement->execute([$accountId]);
}

function send_verification_email(array $config, string $email, string $token): bool
{
    $url = rtrim((string) $config['base_url'], '/') . '/verify-email#' . rawurlencode($token);
    $subject = 'Verify your TripSplit email';
    $body = "Open this link to verify your email address. It expires in 24 hours.\n\n" . $url . "\n";
    if (isset($config['mail_sender']) && is_callable($config['mail_sender'])) {
        return (bool) ($config['mail_sender'])($email, $subject, $body);
    }
    $from = (string) ($config['mail_from'] ?? '');
    if ($from === '' || preg_match('/[\r\n]/', $from) || !filter_var($email, FILTER_VALIDATE_EMAIL)) return false;
    return mail($email, $subject, $body, 'From: ' . $from . "\r\n" . 'Content-Type: text/plain; charset=UTF-8');
}

function verify_public_email(PDO $pdo, mixed $token): bool
{
    if (!is_string($token) || preg_match('/\A[a-f0-9]{64}\z/', $token) !== 1) return false;
    $pdo->beginTransaction();
    try {
        $suffix = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
        $statement = $pdo->prepare('SELECT id, account_id, expires_at FROM email_verification_tokens WHERE token_digest = ?' . $suffix);
        $statement->execute([hash('sha256', $token)]);
        $row = $statement->fetch();
        if (!$row || strtotime((string) $row['expires_at']) <= time()) {
            if ($row) {
                $delete = $pdo->prepare('DELETE FROM email_verification_tokens WHERE id = ?');
                $delete->execute([$row['id']]);
            }
            $pdo->commit();
            return false;
        }
        $statement = $pdo->prepare('UPDATE accounts SET email_verified_at = CURRENT_TIMESTAMP WHERE id = ? AND email_verified_at IS NULL');
        $statement->execute([$row['account_id']]);
        $statement = $pdo->prepare('DELETE FROM email_verification_tokens WHERE id = ?');
        $statement->execute([$row['id']]);
        $pdo->commit();
        return true;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
}

function signup_page(string $message = ''): string
{
    $token = escape_html(csrf_token());
    $safeMessage = $message === '' ? '' : '<p role="status">' . escape_html($message) . '</p>';
    return '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Create account · TripSplit</title></head><body><main><h1>Create a TripSplit account</h1>' . $safeMessage . '<form method="post" action="/signup"><input type="hidden" name="csrf_token" value="' . $token . '"><p><label for="username">Username</label><br><input id="username" name="username" autocomplete="username" maxlength="64" required></p><p><label for="email">Email</label><br><input id="email" name="email" type="email" autocomplete="email" maxlength="254" required></p><p><label for="password">Password</label><br><input id="password" name="password" type="password" autocomplete="new-password" minlength="12" maxlength="1024" required></p><button type="submit">Create account</button></form><p><a href="/login">Sign in</a></p></main></body></html>';
}

function email_verification_page(): string
{
    return '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="referrer" content="no-referrer"><title>Verify email · TripSplit</title></head><body><main><h1>Email verification</h1><p id="result" role="status">Verifying your link…</p><script>const token=location.hash.slice(1);history.replaceState(null,"",location.pathname);fetch("/verify-email",{method:"POST",headers:{"Content-Type":"application/x-www-form-urlencoded"},body:new URLSearchParams({token}),credentials:"same-origin"}).then(r=>{document.getElementById("result").textContent=r.ok?"Email verified. You can now sign in.":"This verification link is invalid or expired."}).catch(()=>{document.getElementById("result").textContent="Could not verify while offline. Reconnect and reopen the link."});</script></main></body></html>';
}
