<?php
declare(strict_types=1);

const LOGIN_FAILURE_LIMIT = 5;
const LOGIN_WINDOW_SECONDS = 900;
const LOGIN_LOCK_SECONDS = 900;

function start_app_session(array $config): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.use_trans_sid', '0');
    session_name('tripsplit_session');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => $config['cookie_secure'] || request_uses_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

function request_uses_https(): bool
{
    return isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== '' && strtolower((string) $_SERVER['HTTPS']) !== 'off';
}

function csrf_token(): string
{
    if (!isset($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function csrf_token_is_valid(mixed $submitted): bool
{
    return is_string($submitted)
        && isset($_SESSION['csrf_token'])
        && is_string($_SESSION['csrf_token'])
        && hash_equals($_SESSION['csrf_token'], $submitted);
}

function login_throttle_key(string $username, string $ipAddress, string $key): string
{
    return hash_hmac('sha256', strtolower(trim($username)) . "\0" . $ipAddress, $key);
}

/** Authenticate a provisioned account; failures and active locks share one generic response. */
function authenticate(PDO $pdo, array $config, string $username, string $password, string $ipAddress): bool
{
    $key = login_throttle_key($username, $ipAddress, $config['key']);
    $now = time();
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    $lockClause = $driver === 'mysql' ? ' FOR UPDATE' : '';

    $pdo->beginTransaction();
    try {
        $insertSql = $driver === 'mysql'
            ? 'INSERT IGNORE INTO login_attempts (throttle_key, failure_count, window_started_at, locked_until) VALUES (?, 0, ?, NULL)'
            : 'INSERT OR IGNORE INTO login_attempts (throttle_key, failure_count, window_started_at, locked_until) VALUES (?, 0, ?, NULL)';
        $statement = $pdo->prepare($insertSql);
        $statement->execute([$key, $now]);
        $statement = $pdo->prepare('SELECT locked_until FROM login_attempts WHERE throttle_key = ?' . $lockClause);
        $statement->execute([$key]);
        $attempt = $statement->fetch();
        $locked = $attempt && $attempt['locked_until'] !== null && (int) $attempt['locked_until'] > $now;
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }

    if ($locked) {
        return false;
    }

    $statement = $pdo->prepare('SELECT id, password_hash, auth_version, email_verified_at FROM accounts WHERE username = ?');
    $statement->execute([strtolower(trim($username))]);
    $account = $statement->fetch();
    $dummyHash = '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi';
    $passwordMatches = password_verify(substr($password, 0, 1024), $account['password_hash'] ?? $dummyHash);

    if ($account && $account['email_verified_at'] !== null && strlen($username) <= 64 && strlen($password) <= 1024 && $passwordMatches) {
        $statement = $pdo->prepare('DELETE FROM login_attempts WHERE throttle_key = ?');
        $statement->execute([$key]);
        session_regenerate_id(true);
        unset($_SESSION['csrf_token']);
        $_SESSION['account_id'] = (int) $account['id'];
        $_SESSION['auth_version'] = (int) $account['auth_version'];
        return true;
    }

    record_login_failure($pdo, $key, $now, $lockClause);
    return false;
}

function record_login_failure(PDO $pdo, string $key, int $now, string $lockClause): void
{
    for ($retry = 0; $retry < 3; ++$retry) {
        $pdo->beginTransaction();
        try {
            $statement = $pdo->prepare('SELECT failure_count, window_started_at FROM login_attempts WHERE throttle_key = ?' . $lockClause);
            $statement->execute([$key]);
            $attempt = $statement->fetch();

            if (!$attempt) {
                $statement = $pdo->prepare('INSERT INTO login_attempts (throttle_key, failure_count, window_started_at, locked_until) VALUES (?, 1, ?, NULL)');
                $statement->execute([$key, $now]);
            } else {
                $withinWindow = $now - (int) $attempt['window_started_at'] < LOGIN_WINDOW_SECONDS;
                $failures = $withinWindow ? (int) $attempt['failure_count'] + 1 : 1;
                $windowStarted = $withinWindow ? (int) $attempt['window_started_at'] : $now;
                $lockedUntil = $failures >= LOGIN_FAILURE_LIMIT ? $now + LOGIN_LOCK_SECONDS : null;
                $statement = $pdo->prepare('UPDATE login_attempts SET failure_count = ?, window_started_at = ?, locked_until = ? WHERE throttle_key = ?');
                $statement->execute([$failures, $windowStarted, $lockedUntil, $key]);
            }

            $pdo->commit();
            return;
        } catch (PDOException $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($retry < 2 && is_unique_constraint_error($error)) {
                continue;
            }
            throw $error;
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $error;
        }
    }
}

function is_unique_constraint_error(PDOException $error): bool
{
    $state = (string) $error->getCode();
    return $state === '23000' || $state === '19';
}

function current_account(PDO $pdo): ?array
{
    if (!isset($_SESSION['account_id'], $_SESSION['auth_version'])) {
        return null;
    }

    $statement = $pdo->prepare('SELECT id, username, auth_version FROM accounts WHERE id = ?');
    $statement->execute([(int) $_SESSION['account_id']]);
    $account = $statement->fetch();

    if (!$account || (int) $account['auth_version'] !== (int) $_SESSION['auth_version']) {
        unset($_SESSION['account_id'], $_SESSION['auth_version']);
        return null;
    }

    return $account;
}

function end_app_session(): void
{
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires' => time() - 42000,
            'path' => $params['path'],
            'domain' => $params['domain'],
            'secure' => $params['secure'],
            'httponly' => $params['httponly'],
            'samesite' => $params['samesite'] ?? 'Lax',
        ]);
    }
    session_destroy();
}
