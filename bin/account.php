<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$config = require dirname(__DIR__) . '/app/bootstrap.php';
require dirname(__DIR__) . '/app/account_admin.php';

try {
    $pdo = database_connection($config);
    $action = $argv[1] ?? '';
    $username = normalize_username($argv[2] ?? '');
    $email = normalize_email($argv[3] ?? '');
    $password = getenv('TRIPSPLIT_PASSWORD') ?: '';

    if (!in_array($action, ['create', 'reset'], true) || $username === '' || strlen($password) < 12 || ($action === 'create' && $email === '')) {
        fwrite(STDERR, "Usage: TRIPSPLIT_PASSWORD=<12+ chars> php bin/account.php create <username> <email> | reset <username>\n");
        exit(2);
    }

    manage_account($pdo, $action, $username, $password, $email ?: null);
    fwrite(STDOUT, sprintf("Account %s: %s\n", $action === 'create' ? 'created' : 'password reset', $username));
} catch (Throwable $error) {
    fwrite(STDERR, "Account operation failed. Check the database and account name.\n");
    exit(1);
}
