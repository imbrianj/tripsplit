<?php
declare(strict_types=1);

function normalize_username(string $username): string
{
    $username = strtolower(trim($username));
    return preg_match('/\A[a-z0-9][a-z0-9._-]{2,63}\z/', $username) === 1 ? $username : '';
}

function manage_account(PDO $pdo, string $action, string $username, string $password): void
{
    if (!in_array($action, ['create', 'reset'], true) || normalize_username($username) !== $username) {
        throw new InvalidArgumentException('Invalid account operation.');
    }
    if (strlen($password) < 12) {
        throw new InvalidArgumentException('Password must have at least 12 characters.');
    }

    $hash = password_hash($password, PASSWORD_DEFAULT);
    if ($action === 'create') {
        $statement = $pdo->prepare('INSERT INTO accounts (username, password_hash) VALUES (?, ?)');
        $statement->execute([$username, $hash]);
        return;
    }

    $statement = $pdo->prepare('UPDATE accounts SET password_hash = ?, auth_version = auth_version + 1 WHERE username = ?');
    $statement->execute([$hash, $username]);
    if ($statement->rowCount() !== 1) {
        throw new RuntimeException('Account does not exist.');
    }
}
