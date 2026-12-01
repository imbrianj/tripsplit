<?php
declare(strict_types=1);

if (PHP_SAPI === 'cli-server') {
    $requestPath = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
    $staticPath = is_string($requestPath) ? realpath(__DIR__ . $requestPath) : false;
    if (
        $requestPath !== '/'
        && $staticPath !== false
        && str_starts_with($staticPath, __DIR__ . DIRECTORY_SEPARATOR)
        && is_file($staticPath)
        && preg_match('/\.(?:css|js|html|png|svg|ico|webmanifest)\z/i', $staticPath) === 1
    ) {
        return false;
    }
}

$config = require dirname(__DIR__) . '/app/bootstrap.php';
require_once dirname(__DIR__) . '/app/auth.php';
require_once dirname(__DIR__) . '/app/account_admin.php';
require_once dirname(__DIR__) . '/app/accounts.php';
require_once dirname(__DIR__) . '/app/invitations.php';
require_once dirname(__DIR__) . '/app/fx.php';
require_once dirname(__DIR__) . '/app/view.php';
require_once dirname(__DIR__) . '/app/routes.php';
require_once dirname(__DIR__) . '/app/groups_trips.php';
require_once dirname(__DIR__) . '/app/pages.php';
require_once dirname(__DIR__) . '/app/expenses.php';
require_once dirname(__DIR__) . '/app/money.php';
require_once dirname(__DIR__) . '/app/payments.php';
require_once dirname(__DIR__) . '/app/activity.php';
require_once dirname(__DIR__) . '/app/itinerary.php';
require_once dirname(__DIR__) . '/app/guest_links.php';
require_once dirname(__DIR__) . '/app/exports.php';

start_app_session($config);
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');

try {
    $pdo = database_connection($config);
    $path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/';
    $response = handle_request(
        $pdo,
        $config,
        strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')),
        $path,
        $_POST,
        $_SERVER,
        $_GET,
    );
} catch (Throwable $error) {
    $response = ['status' => 503, 'headers' => [], 'body' => 'TripSplit is temporarily unavailable.'];
}

http_response_code($response['status']);
$hasContentType = false;
foreach ($response['headers'] as $name => $value) {
    header($name . ': ' . $value);
    if (strtolower((string) $name) === 'content-type') $hasContentType = true;
}
if (!$hasContentType) header('Content-Type: text/html; charset=utf-8');
echo $response['body'];
