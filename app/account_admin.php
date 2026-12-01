<?php
declare(strict_types=1);

function normalize_username(string $username): string
{
    $username = strtolower(trim($username));
    return preg_match('/\A[a-z0-9][a-z0-9._-]{2,63}\z/', $username) === 1 ? $username : '';
}

function normalize_email(string $email): string
{
    $email = strtolower(trim($email));
    return strlen($email) <= 254 && filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : '';
}

function app_url_is_https_origin(string $url): bool
{
    $parts = parse_url(rtrim($url, '/'));
    return $parts !== false
        && ($parts['scheme'] ?? '') === 'https'
        && isset($parts['host'])
        && !isset($parts['user']) && !isset($parts['pass'])
        && !isset($parts['query']) && !isset($parts['fragment'])
        && in_array($parts['path'] ?? '', ['', '/'], true);
}

function manage_account(PDO $pdo, string $action, string $username, string $password, ?string $email = null): void
{
    if (!in_array($action, ['create', 'reset'], true) || normalize_username($username) !== $username) {
        throw new InvalidArgumentException('Invalid account operation.');
    }
    if (strlen($password) < 12) {
        throw new InvalidArgumentException('Password must have at least 12 characters.');
    }

    $hash = password_hash($password, PASSWORD_DEFAULT);
    if ($action === 'create') {
        $email = normalize_email($email ?? ($username . '@example.test'));
        if ($email === '') throw new InvalidArgumentException('A valid email address is required.');
        $statement = $pdo->prepare('INSERT INTO accounts (username, email, email_verified_at, password_hash) VALUES (?, ?, CURRENT_TIMESTAMP, ?)');
        $statement->execute([$username, $email, $hash]);
        return;
    }

    $statement = $pdo->prepare('UPDATE accounts SET password_hash = ?, auth_version = auth_version + 1 WHERE username = ?');
    $statement->execute([$hash, $username]);
    if ($statement->rowCount() !== 1) {
        throw new RuntimeException('Account does not exist.');
    }
}
