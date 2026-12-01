<?php
declare(strict_types=1);

$environment = getenv('APP_ENV') ?: 'production';

return [
    'environment' => $environment,
    'debug' => filter_var(getenv('APP_DEBUG') ?: '0', FILTER_VALIDATE_BOOLEAN),
    'key' => getenv('APP_KEY') ?: '',
    'base_url' => rtrim(getenv('APP_URL') ?: '', '/'),
    'mail_from' => getenv('MAIL_FROM') ?: '',
    'cookie_secure' => filter_var(
        getenv('APP_COOKIE_SECURE') ?: ($environment === 'production' ? '1' : '0'),
        FILTER_VALIDATE_BOOLEAN,
    ),
    'database' => [
        'host' => getenv('DB_HOST') ?: '127.0.0.1',
        'port' => (int) (getenv('DB_PORT') ?: 3306),
        'name' => getenv('DB_NAME') ?: 'tripsplit',
        'user' => getenv('DB_USER') ?: 'tripsplit',
        'password' => getenv('DB_PASSWORD') ?: '',
    ],
];
