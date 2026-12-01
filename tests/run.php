<?php
declare(strict_types=1);

$startedAt = hrtime(true);
$fixtureDirectory = sys_get_temp_dir() . '/tripsplit-test-' . bin2hex(random_bytes(8));
$failures = [];
$checks = 0;

$assert = static function (bool $condition, string $message) use (&$checks, &$failures): void {
    ++$checks;
    if (!$condition) {
        $failures[] = $message;
    }
};
$assertThrows = static function (callable $operation, string $exceptionClass, string $message) use ($assert): void {
    try {
        $operation();
    } catch (Throwable $error) {
        $assert($error instanceof $exceptionClass, $message);
        return;
    }
    $assert(false, $message);
};

try {
    if (!mkdir($fixtureDirectory, 0700) || !mkdir($fixtureDirectory . '/sessions', 0700)) {
        throw new RuntimeException('Could not create test fixture directories.');
    }

    putenv('APP_ENV=test');
    putenv('APP_DEBUG=1');
    putenv('APP_KEY=tests-only-random-secret-0123456789abcdef');
    putenv('APP_URL=https://tripsplit.test');
    putenv('APP_COOKIE_SECURE=0');
    putenv('DB_HOST=localhost');
    putenv('DB_PORT=3307');
    putenv('DB_NAME=tripsplit_test');
    putenv('DB_USER=test_user');
    putenv('DB_PASSWORD=test_password');

    $root = dirname(__DIR__);
    $config = require $root . '/config/config.php';
    require_once $root . '/app/auth.php';
    require_once $root . '/app/view.php';
    require_once $root . '/app/routes.php';
    require_once $root . '/app/account_admin.php';
    require_once $root . '/app/accounts.php';
    require_once $root . '/app/invitations.php';
    require_once $root . '/app/fx.php';
    require_once $root . '/app/database.php';
    require_once $root . '/app/groups_trips.php';
    require_once $root . '/app/pages.php';
    require_once $root . '/app/money.php';
    require_once $root . '/app/expenses.php';
    require_once $root . '/app/payments.php';
    require_once $root . '/app/activity.php';
    require_once $root . '/app/itinerary.php';
    require_once $root . '/app/guest_links.php';
    require_once $root . '/app/exports.php';

    $assert($config['environment'] === 'test', 'Configuration reads the application environment.');
    $assert($config['debug'] === true, 'Configuration parses the debug setting.');
    $assert($config['database']['port'] === 3307, 'Configuration parses the database port.');

    $assert(money_parse_amount('10.01', 'USD') === 1001, 'USD amounts convert to integer cents.');
    $assert(money_parse_amount('250', 'JPY') === 250, 'JPY amounts use zero decimal places.');
    $assert(money_parse_amount('1.235', 'KWD') === 1235, 'KWD amounts use three decimal places.');
    $assert(money_format_minor(1001, 'USD') === '10.01', 'Minor units format without floating-point arithmetic.');
    $assert(money_format_minor(250, 'JPY') === '250', 'Zero-precision currency formats without a decimal point.');
    $assert(money_format_minor(1235, 'KWD') === '1.235', 'Three-precision currency formats exactly.');
    $assert(fx_convert_minor(1001, 'USD', 'MXN', '17.1234') === 17141, 'FX conversion rounds converted USD cents to integer MXN minor units.');
    $assert(fx_convert_minor(1, 'USD', 'JPY', '150') === 2, 'FX conversion rounds half a JPY unit upward.');
    $assert(fx_convert_minor(1235, 'KWD', 'AUD', '1.5') === 185, 'FX conversion respects three-decimal source currencies.');
    $assert(fx_rate_from_payload('[{"date":"2026-12-01","base":"USD","quote":"JPY","rate":1.25e2}]', 'USD', 'JPY', '2026-12-01') === '125', 'FX provider decimals are read from their exact JSON representation.');
    $assertThrows(static fn () => fx_convert_minor(100, 'USD', 'EUR', '0.0000000000001'), InvalidArgumentException::class, 'FX rates reject unsupported decimal precision.');
    $assertThrows(static fn () => money_parse_amount('1.001', 'USD'), InvalidArgumentException::class, 'Amounts reject precision beyond the currency scale.');
    $assertThrows(static fn () => money_parse_amount('1.0', 'JPY'), InvalidArgumentException::class, 'Zero-precision currencies reject decimal input.');
    $assertThrows(static fn () => money_parse_amount('0.00', 'USD'), InvalidArgumentException::class, 'Zero amounts are rejected.');
    $assertThrows(static fn () => money_parse_amount('1e2', 'USD'), InvalidArgumentException::class, 'Scientific notation is rejected.');
    $assertThrows(static fn () => money_parse_amount('1.00', 'CHF'), InvalidArgumentException::class, 'Unsupported currencies are rejected.');
    $assertThrows(static fn () => money_parse_amount((string) PHP_INT_MAX, 'USD'), InvalidArgumentException::class, 'Amounts outside the integer range are rejected.');

    $shares = money_equal_shares(1001, [3, 1, 2]);
    $assert($shares === [1 => 334, 2 => 334, 3 => 333], 'Split remainder units go to the lowest stable participant IDs.');
    $assert(array_sum($shares) === 1001, 'Equal shares sum exactly to the expense amount.');
    $assertThrows(static fn () => money_equal_shares(10, []), InvalidArgumentException::class, 'An expense needs at least one participant.');
    $assertThrows(static fn () => money_equal_shares(10, [2, 2]), InvalidArgumentException::class, 'A participant cannot be counted twice.');

    $moneyBalances = money_group_balances([
        ['amount_minor' => 1001, 'currency' => 'USD', 'payer_id' => 1, 'participant_ids' => [2, 3]],
        ['amount_minor' => 501, 'currency' => 'JPY', 'payer_id' => 2, 'participant_ids' => [1]],
    ], [
        ['amount_minor' => 100, 'currency' => 'USD', 'from_id' => 2, 'to_id' => 1],
    ]);
    $assert($moneyBalances['USD'] === [1 => 901, 2 => -401, 3 => -500], 'Balances include exact shares and a recorded partial payment.');
    $assert(!isset($moneyBalances['USD'][4]), 'Accounts outside the selected participant set receive no share.');
    $assert($moneyBalances['JPY'] === [1 => -501, 2 => 501], 'Balances remain separate by currency.');
    $suggestions = money_suggest_transfers($moneyBalances);
    $assert($suggestions === [
        ['currency' => 'USD', 'from_id' => 2, 'to_id' => 1, 'amount_minor' => 401],
        ['currency' => 'USD', 'from_id' => 3, 'to_id' => 1, 'amount_minor' => 500],
        ['currency' => 'JPY', 'from_id' => 1, 'to_id' => 2, 'amount_minor' => 501],
    ], 'Suggested transfers settle each currency independently and deterministically.');
    $overpaidBalances = money_group_balances([
        ['amount_minor' => 1001, 'currency' => 'USD', 'payer_id' => 1, 'participant_ids' => [2, 3]],
    ], [
        ['amount_minor' => 800, 'currency' => 'USD', 'from_id' => 3, 'to_id' => 1],
    ]);
    $assert(money_suggest_transfers($overpaidBalances) === [
        ['currency' => 'USD', 'from_id' => 2, 'to_id' => 1, 'amount_minor' => 201],
        ['currency' => 'USD', 'from_id' => 2, 'to_id' => 3, 'amount_minor' => 300],
    ], 'An overpayment reverses the remaining debt without losing balance.');
    $assertThrows(static fn () => money_group_balances([
        ['amount_minor' => PHP_INT_MAX, 'currency' => 'USD', 'payer_id' => 1, 'participant_ids' => [2]],
        ['amount_minor' => 1, 'currency' => 'USD', 'payer_id' => 1, 'participant_ids' => [2]],
    ]), InvalidArgumentException::class, 'Balance accumulation rejects integer overflow.');
    $assertThrows(static fn () => money_suggest_transfers(['USD' => [1 => 10, 2 => -9]]), InvalidArgumentException::class, 'Transfer suggestions reject non-zero-sum input.');

    $timedItem = ['starts_on' => '2027-04-10', 'ends_on' => null, 'start_time' => '09:00:00', 'end_time' => '12:00:00', 'timezone' => 'UTC'];
    $assert(itinerary_item_auto_completed($timedItem, new DateTimeImmutable('2027-04-10 12:00:00', new DateTimeZone('UTC'))), 'Timed itinerary entries complete at their local end time.');
    $assert(!itinerary_item_auto_completed($timedItem, new DateTimeImmutable('2027-04-10 11:59:59', new DateTimeZone('UTC'))), 'Timed itinerary entries remain open before their end time.');
    $dateOnlyItem = ['starts_on' => '2027-04-10', 'ends_on' => null, 'start_time' => null, 'end_time' => null, 'timezone' => 'America/Los_Angeles'];
    $assert(!itinerary_item_auto_completed($dateOnlyItem, new DateTimeImmutable('2027-04-11 06:30:00', new DateTimeZone('UTC'))), 'Date-only itinerary completion respects its local timezone boundary.');
    $assert(itinerary_item_auto_completed($dateOnlyItem, new DateTimeImmutable('2027-04-11 07:00:00', new DateTimeZone('UTC'))), 'Date-only itinerary entries complete after their local date ends.');
    $rescheduledItem = array_merge($timedItem, ['starts_on' => '2027-04-12', 'end_time' => '12:00:00']);
    $assert(!itinerary_item_auto_completed($rescheduledItem, new DateTimeImmutable('2027-04-10 18:00:00', new DateTimeZone('UTC'))), 'Moving a completed item into the future reverses automatic completion.');

    session_save_path($fixtureDirectory . '/sessions');
    start_app_session($config);
    $cookieParams = session_get_cookie_params();
    $assert(ini_get('session.use_strict_mode') === '1' && ini_get('session.use_only_cookies') === '1' && ini_get('session.use_trans_sid') === '0', 'Sessions reject uninitialized IDs and use cookies only.');
    $assert($cookieParams['httponly'] && $cookieParams['samesite'] === 'Lax' && !$cookieParams['secure'], 'Local sessions use HttpOnly and SameSite cookies while allowing local HTTP.');
    putenv('APP_ENV=production');
    putenv('APP_COOKIE_SECURE');
    $productionConfig = require $root . '/config/config.php';
    $assert($productionConfig['cookie_secure'] === true, 'Production sessions default to secure cookies.');
    putenv('APP_ENV=test');
    putenv('APP_COOKIE_SECURE=0');
    $testDriver = getenv('TEST_DB_DRIVER') ?: 'mysql';
    if ($testDriver === 'mysql') {
        $testDatabaseName = getenv('TEST_DB_NAME') ?: 'tripsplit_test';
        if (!str_ends_with($testDatabaseName, '_test')) {
            throw new RuntimeException('TEST_DB_NAME must end in _test; tests remove and recreate their tables.');
        }
        $testConfig = $config;
        $testConfig['database'] = [
            'host' => getenv('TEST_DB_HOST') ?: '127.0.0.1',
            'port' => (int) (getenv('TEST_DB_PORT') ?: 3306),
            'name' => $testDatabaseName,
            'user' => getenv('TEST_DB_USER') ?: 'root',
            'password' => getenv('TEST_DB_PASSWORD') ?: '',
        ];
        $pdo = database_connection($testConfig);
        foreach (['guest_settlement_links', 'itinerary_checks', 'itinerary_items', 'payment_activity', 'group_payments', 'expense_activity', 'expense_participants', 'expenses', 'trips', 'fx_rate_cache', 'group_invitations', 'group_memberships', '`groups`', 'email_verification_tokens', 'login_attempts', 'accounts'] as $table) {
            $pdo->exec('DROP TABLE IF EXISTS ' . $table);
        }
        foreach (explode(';', file_get_contents($root . '/database/schema.sql')) as $statement) {
            if (trim($statement) !== '') {
                $pdo->exec($statement);
            }
        }
    } elseif ($testDriver === 'sqlite') {
        $pdo = new PDO('sqlite:' . $fixtureDirectory . '/test.sqlite');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('PRAGMA foreign_keys = ON');
        $pdo->exec('CREATE TABLE accounts (id INTEGER PRIMARY KEY AUTOINCREMENT, username TEXT NOT NULL UNIQUE, email TEXT NOT NULL UNIQUE, email_verified_at TEXT, password_hash TEXT NOT NULL, auth_version INTEGER NOT NULL DEFAULT 1)');
        $pdo->exec('CREATE TABLE email_verification_tokens (id INTEGER PRIMARY KEY AUTOINCREMENT, account_id INTEGER NOT NULL REFERENCES accounts(id) ON DELETE CASCADE, token_digest TEXT NOT NULL UNIQUE, expires_at TEXT NOT NULL)');
        $pdo->exec('CREATE TABLE login_attempts (throttle_key TEXT PRIMARY KEY, failure_count INTEGER NOT NULL, window_started_at INTEGER NOT NULL, locked_until INTEGER NULL)');
        $pdo->exec('CREATE TABLE `groups` (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, owner_id INTEGER NOT NULL REFERENCES accounts(id), created_at TEXT DEFAULT CURRENT_TIMESTAMP)');
        $pdo->exec('CREATE TABLE group_memberships (group_id INTEGER NOT NULL REFERENCES `groups`(id) ON DELETE CASCADE, account_id INTEGER NOT NULL REFERENCES accounts(id), added_at TEXT DEFAULT CURRENT_TIMESTAMP, removed_at TEXT NULL, PRIMARY KEY(group_id, account_id))');
        $pdo->exec('CREATE TABLE group_invitations (id INTEGER PRIMARY KEY AUTOINCREMENT, group_id INTEGER NOT NULL REFERENCES `groups`(id) ON DELETE CASCADE, created_by INTEGER NOT NULL REFERENCES accounts(id), email TEXT NOT NULL, token_digest TEXT NOT NULL UNIQUE, expires_at TEXT NOT NULL, revoked_at TEXT, accepted_at TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP)');
        $pdo->exec('CREATE TABLE fx_rate_cache (base_currency TEXT NOT NULL, quote_currency TEXT NOT NULL, effective_date TEXT NOT NULL, rate_decimal TEXT NOT NULL, fetched_at TEXT DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY(base_currency, quote_currency), CHECK(base_currency <> quote_currency))');
        $pdo->exec('CREATE TABLE trips (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, owner_id INTEGER NOT NULL REFERENCES accounts(id), created_by INTEGER NOT NULL REFERENCES accounts(id), group_id INTEGER NULL REFERENCES `groups`(id), starts_on TEXT, ends_on TEXT, timezone TEXT NOT NULL, created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT DEFAULT CURRENT_TIMESTAMP, CHECK(starts_on IS NULL OR ends_on IS NULL OR starts_on <= ends_on))');
        $pdo->exec('CREATE TABLE expenses (id INTEGER PRIMARY KEY AUTOINCREMENT, owner_id INTEGER NULL REFERENCES accounts(id), group_id INTEGER NULL REFERENCES `groups`(id), created_by INTEGER NOT NULL REFERENCES accounts(id), payer_id INTEGER NULL REFERENCES accounts(id), trip_id INTEGER NULL REFERENCES trips(id), description TEXT NOT NULL, purchase_date TEXT NOT NULL, purchase_time TEXT NULL, purchase_timezone TEXT NULL, amount_minor INTEGER NOT NULL, currency TEXT NOT NULL, split_type TEXT NOT NULL DEFAULT "equal", notes TEXT NULL, card_charge_minor INTEGER NULL, card_charge_currency TEXT NULL, revision INTEGER NOT NULL DEFAULT 1, created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT DEFAULT CURRENT_TIMESTAMP, CHECK((owner_id IS NULL) <> (group_id IS NULL)), CHECK((purchase_time IS NULL) = (purchase_timezone IS NULL)), CHECK((card_charge_minor IS NULL) = (card_charge_currency IS NULL)), CHECK(amount_minor > 0), CHECK(card_charge_minor IS NULL OR card_charge_minor > 0), CHECK(revision > 0))');
        $pdo->exec('CREATE TABLE expense_participants (expense_id INTEGER NOT NULL REFERENCES expenses(id) ON DELETE CASCADE, account_id INTEGER NOT NULL REFERENCES accounts(id), share_minor INTEGER NOT NULL CHECK(share_minor > 0), PRIMARY KEY(expense_id, account_id))');
        $pdo->exec('CREATE TABLE expense_activity (id INTEGER PRIMARY KEY AUTOINCREMENT, expense_id INTEGER NOT NULL, actor_id INTEGER NOT NULL REFERENCES accounts(id), owner_id INTEGER NULL REFERENCES accounts(id), group_id INTEGER NULL REFERENCES `groups`(id), action TEXT NOT NULL, created_at TEXT DEFAULT CURRENT_TIMESTAMP, CHECK((owner_id IS NULL) <> (group_id IS NULL)), CHECK(action IN ("created", "updated", "deleted")))');
        $pdo->exec('CREATE TABLE group_payments (id INTEGER PRIMARY KEY AUTOINCREMENT, group_id INTEGER NOT NULL REFERENCES `groups`(id), created_by INTEGER NOT NULL REFERENCES accounts(id), from_id INTEGER NOT NULL REFERENCES accounts(id), to_id INTEGER NOT NULL REFERENCES accounts(id), amount_minor INTEGER NOT NULL CHECK(amount_minor > 0), currency TEXT NOT NULL, notes TEXT, revision INTEGER NOT NULL DEFAULT 1, acknowledged_at TEXT, acknowledged_by INTEGER REFERENCES accounts(id), created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT DEFAULT CURRENT_TIMESTAMP, CHECK(from_id <> to_id), CHECK((acknowledged_at IS NULL) = (acknowledged_by IS NULL)))');
        $pdo->exec('CREATE TABLE payment_activity (id INTEGER PRIMARY KEY AUTOINCREMENT, payment_id INTEGER NOT NULL, actor_id INTEGER NOT NULL REFERENCES accounts(id), group_id INTEGER NOT NULL REFERENCES `groups`(id), action TEXT NOT NULL, created_at TEXT DEFAULT CURRENT_TIMESTAMP, CHECK(action IN ("created", "updated", "deleted", "acknowledged")))');
        $pdo->exec('CREATE TABLE itinerary_items (id INTEGER PRIMARY KEY AUTOINCREMENT, trip_id INTEGER NOT NULL REFERENCES trips(id), created_by INTEGER NOT NULL REFERENCES accounts(id), title TEXT NOT NULL, starts_on TEXT NOT NULL, ends_on TEXT, start_time TEXT, end_time TEXT, timezone TEXT, location TEXT, notes TEXT, confirmation_number TEXT, revision INTEGER NOT NULL DEFAULT 1, created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT DEFAULT CURRENT_TIMESTAMP, CHECK(ends_on IS NULL OR starts_on <= ends_on), CHECK((start_time IS NULL) = (end_time IS NULL) OR start_time IS NULL), CHECK(revision > 0))');
        $pdo->exec('CREATE TABLE itinerary_checks (item_id INTEGER NOT NULL REFERENCES itinerary_items(id) ON DELETE CASCADE, account_id INTEGER NOT NULL REFERENCES accounts(id), manual_state INTEGER NOT NULL CHECK(manual_state IN (0, 1)), updated_at TEXT DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY(item_id, account_id))');
        $pdo->exec('CREATE TABLE guest_settlement_links (id INTEGER PRIMARY KEY AUTOINCREMENT, group_id INTEGER NOT NULL REFERENCES `groups`(id), created_by INTEGER NOT NULL REFERENCES accounts(id), token_digest TEXT NOT NULL UNIQUE, active_slot INTEGER DEFAULT 1, expires_at TEXT NOT NULL, revoked_at TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP, UNIQUE(group_id, active_slot))');
    } else {
        throw new RuntimeException('TEST_DB_DRIVER must be mysql or sqlite.');
    }

    $anonymous = handle_request($pdo, $config, 'GET', '/');
    $assert($anonymous['status'] === 303 && $anonymous['headers']['Location'] === '/login', 'Protected home redirects unauthenticated requests.');
    $anonymousExpenses = handle_request($pdo, $config, 'GET', '/expenses');
    $assert($anonymousExpenses['status'] === 303 && $anonymousExpenses['headers']['Location'] === '/login', 'Personal expenses require sign-in.');

    $pdo->prepare('INSERT INTO fx_rate_cache (base_currency, quote_currency, effective_date, rate_decimal) VALUES (?, ?, ?, ?)')->execute(['MXN', 'USD', '2026-11-30', '0.05']);
    $offlineFxConfig = $config;
    $offlineFxConfig['fx_fetcher'] = static fn (): bool => false;
    $cachedConversion = fx_summary($pdo, $offlineFxConfig, [
        ['currency' => 'USD', 'amount_minor' => 1001], ['currency' => 'MXN', 'amount_minor' => 10000],
    ], 'USD');
    $assert($cachedConversion === ['status' => 'ok', 'currency' => 'USD', 'amount_minor' => 1501, 'provider' => 'Frankfurter', 'dates' => ['2026-11-30'], 'cached' => true], 'A dated cached rate supports exact offline display conversion.');
    $cachedSummaryMarkup = conversion_summary_row($cachedConversion);
    $assert(str_contains($cachedSummaryMarkup, 'Cached Frankfurter reference rates') && str_contains($cachedSummaryMarkup, 'effective 2026-11-30'), 'Converted summaries show the provider and effective rate date.');
    $freshFxConfig = $config;
    $freshFxTimeout = null;
    $freshFxConfig['fx_fetcher'] = static function (string $url, float $timeout) use (&$freshFxTimeout): string {
        $freshFxTimeout = $timeout;
        return '[{"date":"2026-12-01","base":"MXN","quote":"USD","rate":0.06}]';
    };
    $freshConversion = fx_summary($pdo, $freshFxConfig, [['currency' => 'MXN', 'amount_minor' => 10000]], 'USD');
    $assert($freshConversion['amount_minor'] === 600 && $freshConversion['dates'] === ['2026-12-01'] && !$freshConversion['cached'], 'Fresh published rates refresh the date-aware cache.');
    $assert(is_float($freshFxTimeout) && $freshFxTimeout > 0 && $freshFxTimeout <= 3, 'A summary caps each provider request by its shared time budget.');
    $missingConversion = fx_summary($pdo, $offlineFxConfig, [['currency' => 'KWD', 'amount_minor' => 1000]], 'USD');
    $assert($missingConversion['status'] === 'unavailable', 'Without fresh or cached rates the summary avoids a misleading conversion.');

    $login = handle_request($pdo, $config, 'GET', '/login');
    $assert($login['status'] === 200 && str_contains($login['body'], 'name="csrf_token"'), 'Sign-in form provides a CSRF token.');
    $assert(str_contains($login['body'], 'href="/styles.css"') && str_contains($login['body'], 'class="stacked-form"'), 'Sign-in uses the shared responsive public-page shell.');
    $assert(str_contains($login['body'], 'name="viewport"') && str_contains($login['body'], 'for="username"'), 'Sign-in form has mobile and accessible labels.');
    $csrf = csrf_token();
    $csrfRejected = handle_request($pdo, $config, 'POST', '/login', ['username' => 'operator', 'password' => 'correct-horse-password']);
    $assert($csrfRejected['status'] === 403, 'Sign-in rejects a missing CSRF token.');

    $assert(normalize_username('  Ops.User_1 ') === 'ops.user_1', 'Operator username normalization is predictable.');
    $assert(normalize_username('bad username') === '', 'Operator username validation rejects invalid names.');
    $assert(app_url_is_https_origin('https://tripsplit.test'), 'Email links require the configured HTTPS origin.');
    $assert(!app_url_is_https_origin('http://tripsplit.test') && !app_url_is_https_origin('https://tripsplit.test/path'), 'Email links reject insecure or non-origin application URLs.');
    $mailMessages = [];
    $signupConfig = $config;
    $signupConfig['mail_sender'] = static function (string $to, string $subject, string $body) use (&$mailMessages): bool {
        $mailMessages[] = [$to, $subject, $body];
        return true;
    };
    $signupPage = handle_request($pdo, $signupConfig, 'GET', '/signup');
    $assert($signupPage['status'] === 200 && str_contains($signupPage['body'], 'type="email"'), 'Public signup provides an accessible email form.');
    $assert(str_contains($signupPage['body'], 'href="/styles.css"') && str_contains($signupPage['body'], 'class="stacked-form"'), 'Signup uses the shared responsive public-page shell.');
    $signupResponse = handle_request($pdo, $signupConfig, 'POST', '/signup', [
        'csrf_token' => csrf_token(), 'username' => 'new.person', 'email' => ' New.Person@example.org ', 'password' => 'new-person-secure-password',
    ]);
    $assert($signupResponse['status'] === 200 && str_contains($signupResponse['body'], 'If the address can be registered'), 'Signup gives a generic delivery response.');
    $assert(count($mailMessages) === 1 && $mailMessages[0][0] === 'new.person@example.org', 'Signup sends a verification message through the injected sender.');
    preg_match('/verify-email#([a-f0-9]{64})/', $mailMessages[0][2], $verificationMatch);
    $verificationToken = $verificationMatch[1] ?? '';
    $statement = $pdo->prepare('SELECT id, email_verified_at FROM accounts WHERE username = ?');
    $statement->execute(['new.person']);
    $newAccount = $statement->fetch();
    $assert($newAccount && $newAccount['email_verified_at'] === null, 'A newly registered account is unverified.');
    $assert(!authenticate($pdo, $config, 'new.person', 'new-person-secure-password', '192.0.2.99'), 'Sign-in is blocked before email verification.');
    $assert(verify_public_email($pdo, $verificationToken), 'A valid email verification token verifies the account.');
    $assert(!verify_public_email($pdo, $verificationToken), 'Verification tokens cannot be replayed.');
    $assert(authenticate($pdo, $config, 'new.person', 'new-person-secure-password', '192.0.2.99'), 'Sign-in succeeds after email verification.');
    unset($_SESSION['account_id'], $_SESSION['auth_version']);
    $csrf = csrf_token();
    $duplicateSignup = create_public_account($pdo, 'another.name', 'new.person@example.org', 'another-secure-password');
    $assert($duplicateSignup['ok'] && $duplicateSignup['token'] === null, 'Duplicate email registration receives the non-enumerating result.');
    $expiredSignup = create_public_account($pdo, 'expired.person', 'expired.person@example.org', 'expired-secure-password');
    $statement = $pdo->prepare('UPDATE email_verification_tokens SET expires_at = ? WHERE token_digest = ?');
    $statement->execute([date('Y-m-d H:i:s', time() - 60), hash('sha256', $expiredSignup['token'])]);
    $assert(!verify_public_email($pdo, $expiredSignup['token']), 'Expired verification tokens are rejected.');
    $retriedSignup = create_public_account($pdo, 'expired.person', 'expired.person@example.org', 'expired-secure-password');
    $assert($retriedSignup['ok'] && is_string($retriedSignup['token']) && $retriedSignup['token'] !== $expiredSignup['token'], 'Unverified accounts can request a replacement verification link.');
    $failedMailConfig = $signupConfig;
    $failedMailConfig['mail_sender'] = static fn (): bool => false;
    $mailFailure = handle_request($pdo, $failedMailConfig, 'POST', '/signup', [
        'csrf_token' => csrf_token(), 'username' => 'mail.failure', 'email' => 'mail.failure@example.org', 'password' => 'mail-failure-secure-password',
    ]);
    $assert($mailFailure['status'] === 200 && str_contains($mailFailure['body'], 'If the address can be registered'), 'Mail delivery failure does not reveal registration status.');
    $statement = $pdo->prepare('SELECT COUNT(*) FROM accounts WHERE username = ?');
    $statement->execute(['mail.failure']);
    $assert((int) $statement->fetchColumn() === 0, 'A signup with failed email delivery can be retried cleanly.');
    $allowedAttempts = 0;
    for ($attempt = 0; $attempt < 6; ++$attempt) $allowedAttempts += registration_allowed($pdo, $config, '198.51.100.55') ? 1 : 0;
    $assert($allowedAttempts === 5, 'Public signup is throttled after five attempts per hour and IP.');
    manage_account($pdo, 'create', 'operator', 'correct-horse-password');
    $statement = $pdo->query("SELECT password_hash FROM accounts WHERE username = 'operator'");
    $assert(password_verify('correct-horse-password', $statement->fetchColumn()), 'Provisioning stores a verified password hash.');
    manage_account($pdo, 'create', 'member.two', 'member-secure-password');
    manage_account($pdo, 'create', 'outsider', 'outsider-secure-password');
    $statement = $pdo->prepare('SELECT id FROM accounts WHERE username = ?');
    $statement->execute(['operator']);
    $ownerId = (int) $statement->fetchColumn();
    $statement->execute(['member.two']);
    $memberId = (int) $statement->fetchColumn();
    $statement->execute(['outsider']);
    $outsiderId = (int) $statement->fetchColumn();

    $groupId = create_group($pdo, $ownerId, 'Lake Weekend');
    $emptyGroupId = create_group($pdo, $ownerId, 'No trips yet');
    $assert(current_group($pdo, $ownerId, $groupId) !== null, 'A new group includes its owner as a member.');
    $assert(group_members($pdo, $ownerId, $groupId)[0]['username'] === 'operator', 'Group members can view their current member list.');
    $assert(current_groups($pdo, $memberId) === [], 'Other accounts cannot see a group before being added.');
    add_group_member($pdo, $ownerId, $groupId, 'member.two');
    $assert(current_group($pdo, $memberId, $groupId) !== null, 'Adding an existing account grants current group access.');
    $invitationMail = [];
    $invitationConfig = $config;
    $invitationConfig['mail_sender'] = static function (string $to, string $subject, string $body) use (&$invitationMail): bool {
        $invitationMail[] = [$to, $subject, $body];
        return true;
    };
    create_group_invitation($pdo, $invitationConfig, $ownerId, $groupId, 'NEW.PERSON@example.org');
    $assert(count($invitationMail) === 1 && $invitationMail[0][0] === 'new.person@example.org', 'Group owners can send invitations to normalized email addresses.');
    preg_match('/group-invitation#([a-f0-9]{64})/', $invitationMail[0][2], $invitationMatch);
    $groupInviteToken = $invitationMatch[1] ?? '';
    $statement = $pdo->prepare('SELECT token_digest FROM group_invitations WHERE email = ? AND group_id = ?');
    $statement->execute(['new.person@example.org', $groupId]);
    $assert($statement->fetchColumn() === hash('sha256', $groupInviteToken), 'Group invitation tokens are stored only as one-way digests.');
    $statement->closeCursor();
    $assertThrows(static fn () => create_group_invitation($pdo, $invitationConfig, $ownerId, $groupId, 'new.person@example.org'), InvalidArgumentException::class, 'Duplicate active invitations are rejected.');
    $newAccountStatement = $pdo->prepare('SELECT id, username, email, email_verified_at, auth_version FROM accounts WHERE username = ?');
    $newAccountStatement->execute(['new.person']);
    $newAccount = $newAccountStatement->fetch();
    $newAccountStatement->closeCursor();
    $statement->execute(['new.person@example.org', $groupId]);
    $statement->closeCursor();
    $assert(!accept_group_invitation($pdo, $newAccount, 'wrong-token'), 'Invitation acceptance rejects invalid tokens.');
    $assert(accept_group_invitation($pdo, $newAccount, $groupInviteToken), 'A verified account with the invited email can accept.');
    $assert(current_group($pdo, (int) $newAccount['id'], $groupId) !== null, 'Accepting an invitation grants current group access.');
    $assert(!accept_group_invitation($pdo, $newAccount, $groupInviteToken), 'Accepted invitations cannot be replayed.');
    create_group_invitation($pdo, $invitationConfig, $ownerId, $groupId, 'revoke.me@example.org');
    preg_match('/group-invitation#([a-f0-9]{64})/', $invitationMail[1][2], $revokedInviteMatch);
    $statement = $pdo->prepare('SELECT id FROM group_invitations WHERE email = ? AND group_id = ?');
    $statement->execute(['revoke.me@example.org', $groupId]);
    $revokedInvitationId = (int) $statement->fetchColumn();
    $statement->closeCursor();
    revoke_group_invitation($pdo, $ownerId, $groupId, $revokedInvitationId);
    $assert(!accept_group_invitation($pdo, $newAccount, $revokedInviteMatch[1] ?? ''), 'Revoked invitations cannot be accepted.');
    create_group_invitation($pdo, $invitationConfig, $ownerId, $groupId, 'outsider@example.test');
    preg_match('/group-invitation#([a-f0-9]{64})/', $invitationMail[2][2], $expiredInviteMatch);
    $statement = $pdo->prepare('UPDATE group_invitations SET expires_at = ? WHERE token_digest = ?');
    $statement->execute([gmdate('Y-m-d H:i:s', time() - 60), hash('sha256', $expiredInviteMatch[1])]);
    $outsiderAccountStatement = $pdo->prepare('SELECT id, username, email, email_verified_at, auth_version FROM accounts WHERE username = ?');
    $outsiderAccountStatement->execute(['outsider']);
    $outsiderAccount = $outsiderAccountStatement->fetch();
    $outsiderAccountStatement->closeCursor();
    $assert(!accept_group_invitation($pdo, $outsiderAccount, $expiredInviteMatch[1]), 'Expired invitations cannot be accepted.');
    create_group_invitation($pdo, $invitationConfig, $ownerId, $groupId, 'outsider@example.test');
    preg_match('/group-invitation#([a-f0-9]{64})/', $invitationMail[3][2], $formerOwnerInviteMatch);
    $pdo->prepare('UPDATE group_memberships SET removed_at = CURRENT_TIMESTAMP WHERE group_id = ? AND account_id = ?')->execute([$groupId, $ownerId]);
    $formerOwnerAcceptance = accept_group_invitation($pdo, $outsiderAccount, $formerOwnerInviteMatch[1] ?? '');
    $pdo->prepare('UPDATE group_memberships SET removed_at = NULL WHERE group_id = ? AND account_id = ?')->execute([$groupId, $ownerId]);
    $assert(!$formerOwnerAcceptance, 'An invitation cannot be accepted after its inviter stops being an active group owner.');
    $assertThrows(static fn () => create_group_invitation($pdo, $invitationConfig, $memberId, $groupId, 'unauthorized@example.org'), DomainException::class, 'Only a group owner may create invitations.');

    $personalTripId = create_trip($pdo, $ownerId, [
        'name' => 'Private <visit>', 'audience' => 'personal', 'timezone' => 'America/Los_Angeles',
        'starts_on' => '2027-04-10', 'ends_on' => '2027-04-12',
    ]);
    $groupTripId = create_trip($pdo, $ownerId, [
        'name' => 'Shared weekend', 'audience' => 'group', 'group_id' => (string) $groupId,
        'timezone' => 'America/Mexico_City', 'starts_on' => '', 'ends_on' => '',
    ]);
    $secondGroupTripId = create_trip($pdo, $ownerId, [
        'name' => 'Second group trip', 'audience' => 'group', 'group_id' => (string) $groupId,
        'timezone' => 'UTC', 'starts_on' => '2027-06-01', 'ends_on' => '2027-06-03',
    ]);
    $assert(count(array_filter(accessible_trips($pdo, $ownerId), static fn (array $trip): bool => (int) ($trip['group_id'] ?? 0) === $groupId)) === 2, 'One group can have multiple trips on its shared ledger.');
    $assert((int) accessible_trips($pdo, $memberId)[0]['group_id'] === $groupId, 'Current group members can see shared trips.');
    $assert(accessible_trip($pdo, $memberId, $personalTripId) === null, 'Personal trips are private to their owner.');
    $assert(accessible_trip($pdo, $memberId, $groupTripId) !== null, 'A group trip uses the current group membership.');
    $itineraryInput = [
        'title' => 'Museum visit', 'starts_on' => '2027-04-10', 'ends_on' => '', 'start_time' => '09:00',
        'end_time' => '12:00', 'timezone' => 'UTC', 'location' => 'Old Town', 'notes' => 'Meet by the entrance',
        'confirmation_number' => 'ABC-123',
    ];
    $groupItemId = create_itinerary_item($pdo, $ownerId, $groupTripId, $itineraryInput);
    $personalItemId = create_itinerary_item($pdo, $ownerId, $personalTripId, ['title' => 'Private museum', 'starts_on' => '2027-04-10']);
    $assert(count(trip_itinerary($pdo, $ownerId, $groupTripId)) === 1 && itinerary_item($pdo, $memberId, $personalItemId) === null, 'Trip itinerary lists shared items and protects personal plans.');
    update_itinerary_item($pdo, $memberId, $groupItemId, 1, array_merge($itineraryInput, ['title' => 'Museum tour']));
    $assert((int) itinerary_item($pdo, $ownerId, $groupItemId)['revision'] === 2, 'Current group members can edit shared itinerary items.');
    $assertThrows(static fn () => update_itinerary_item($pdo, $memberId, $groupItemId, 1, $itineraryInput), StaleItineraryException::class, 'Stale itinerary edits are rejected.');
    set_itinerary_check($pdo, $ownerId, $groupItemId, false);
    $assert(!trip_itinerary($pdo, $ownerId, $groupTripId)[0]['is_checked'] && !trip_itinerary($pdo, $memberId, $groupTripId)[0]['is_checked'], 'Itinerary checkmarks begin as each user’s personal state.');
    $statement = $pdo->prepare('SELECT COUNT(*) FROM trips WHERE group_id = ?');
    $statement->execute([$emptyGroupId]);
    $assert((int) $statement->fetchColumn() === 0, 'A group may exist without trips.');

    $denied = false;
    try {
        create_trip($pdo, $memberId, ['name' => 'Unauthorized', 'audience' => 'group', 'group_id' => (string) $groupId, 'timezone' => 'UTC']);
    } catch (DomainException) {
        $denied = true;
    }
    $assert($denied, 'A non-owner cannot create a group trip.');
    $denied = false;
    try {
        update_trip($pdo, $memberId, $groupTripId, ['name' => 'Changed', 'timezone' => 'UTC']);
    } catch (DomainException) {
        $denied = true;
    }
    $assert($denied, 'A current member cannot edit group trip details.');
    update_trip($pdo, $ownerId, $groupTripId, ['name' => 'Renamed shared weekend', 'timezone' => 'America/Mexico_City', 'group_id' => null, 'audience' => 'personal']);
    $assert((int) accessible_trip($pdo, $memberId, $groupTripId)['group_id'] === $groupId, 'Trip audience cannot be changed during detail edits.');

    $denied = false;
    try {
        remove_group_member($pdo, $ownerId, $groupId, 'operator');
    } catch (InvalidArgumentException) {
        $denied = true;
    }
    $assert($denied, 'The group owner cannot remove themself.');

    $memberTripId = create_trip($pdo, $memberId, [
        'name' => 'Member private trip', 'audience' => 'personal', 'timezone' => 'America/Chicago',
    ]);
    $expenseInput = [
        'description' => 'Dinner <and> coffee', 'purchase_date' => '2027-04-10', 'amount' => '12.34',
        'currency' => 'USD', 'notes' => 'Shared receipt not attached', 'trip_id' => (string) $personalTripId,
        'purchase_time' => '09:30', 'purchase_timezone' => 'America/Los_Angeles',
        'card_charge_amount' => '230.50', 'card_charge_currency' => 'MXN',
    ];
    $groupExpenseInput = [
        'description' => 'Shared lunch', 'purchase_date' => '2027-04-10', 'amount' => '10.01', 'currency' => 'USD',
        'payer_id' => (string) $ownerId, 'participants' => [(string) $ownerId, (string) $memberId],
        'trip_id' => (string) $groupTripId, 'card_charge_amount' => '230.50', 'card_charge_currency' => 'MXN',
    ];
    $groupExpenseId = create_group_expense($pdo, $memberId, $groupId, $groupExpenseInput);
    create_group_expense($pdo, $ownerId, $groupId, [
        'description' => 'Yen taxi', 'purchase_date' => '2027-06-02', 'amount' => '250', 'currency' => 'JPY',
        'payer_id' => (string) $memberId, 'participants' => [(string) $memberId], 'trip_id' => (string) $secondGroupTripId,
    ]);
    $groupExpenseRow = group_expense($pdo, $ownerId, $groupExpenseId);
    $assert((int) $groupExpenseRow['amount_minor'] === 1001 && (int) $groupExpenseRow['payer_id'] === $ownerId, 'Group expenses store exact amounts and the selected payer.');
    $storedShares = [];
    foreach ($groupExpenseRow['participants'] as $participant) $storedShares[(int) $participant['account_id']] = (int) $participant['share_minor'];
    ksort($storedShares, SORT_NUMERIC);
    $assert($storedShares === [$ownerId => 501, $memberId => 500], 'Group expense shares split exact minor units deterministically.');
    $assert((int) $groupExpenseRow['card_charge_minor'] === 23050 && $groupExpenseRow['card_charge_currency'] === 'MXN', 'Group card-charge reference is stored separately.');
    $assert(count(group_expenses($pdo, $ownerId, $groupId)) === 2 && count(group_expenses($pdo, $ownerId, $groupId, $groupTripId)) === 1, 'Group list and trip-filtered list show shared expenses.');
    $assert(group_expenses($pdo, $ownerId, $groupId, $memberTripId) === [], 'Trip filtering excludes expenses tagged to a different trip.');
    $assert(group_expense($pdo, $outsiderId, $groupExpenseId) === null, 'Nonmembers cannot read group expenses.');
    update_group_expense($pdo, $memberId, $groupExpenseId, 1, array_merge($groupExpenseInput, ['description' => 'Updated shared lunch', 'amount' => '12.00']));
    $assert((int) group_expense($pdo, $ownerId, $groupExpenseId)['revision'] === 2, 'Group expense edits increment the revision.');
    $assertThrows(static fn () => update_group_expense($pdo, $memberId, $groupExpenseId, 1, $groupExpenseInput), StaleExpenseException::class, 'Stale group expense edits are rejected.');
    $assertThrows(static fn () => create_group_expense($pdo, $outsiderId, $groupId, $groupExpenseInput), DomainException::class, 'Nonmembers cannot create group expenses.');
    $assertThrows(static fn () => create_group_expense($pdo, $memberId, $groupId, array_merge($groupExpenseInput, ['trip_id' => (string) $personalTripId])), InvalidArgumentException::class, 'Group expenses cannot reference personal trips.');
    $initialSettlement = group_settlement($pdo, $ownerId, $groupId);
    $assert($initialSettlement['suggestions'][0]['from_id'] === $memberId && $initialSettlement['suggestions'][0]['amount_minor'] === 600, 'Group balances suggest a single whole-group settlement.');
    $paymentInput = ['from_id' => (string) $memberId, 'to_id' => (string) $ownerId, 'amount' => '3.00', 'currency' => 'USD', 'notes' => 'Bank transfer'];
    $paymentId = create_group_payment($pdo, $memberId, $groupId, $paymentInput);
    $assert(group_settlement($pdo, $ownerId, $groupId)['suggestions'][0]['amount_minor'] === 300, 'A recorded partial payment reduces the same group debt.');
    update_group_payment($pdo, $memberId, $paymentId, 1, array_merge($paymentInput, ['amount' => '3.50']));
    $assert((int) accessible_group_payment($pdo, $ownerId, $paymentId)['revision'] === 2, 'Payment correction increments its revision.');
    $assertThrows(static fn () => update_group_payment($pdo, $memberId, $paymentId, 1, $paymentInput), StalePaymentException::class, 'Stale payment edits are rejected.');
    acknowledge_group_payment($pdo, $ownerId, $paymentId, 2);
    $acknowledged = accessible_group_payment($pdo, $ownerId, $paymentId);
    $assert($acknowledged['acknowledged_at'] !== null && (int) $acknowledged['acknowledged_by'] === $ownerId, 'Only the recipient can acknowledge a payment.');
    $assert(group_settlement($pdo, $ownerId, $groupId)['suggestions'][0]['amount_minor'] === 250, 'Acknowledgement does not count a payment a second time.');
    $assertThrows(static fn () => acknowledge_group_payment($pdo, $memberId, $paymentId, 3), DomainException::class, 'A sender cannot acknowledge their own payment.');
    $personalExpenseId = create_personal_expense($pdo, $ownerId, $expenseInput);
    $storedExpense = personal_expense($pdo, $ownerId, $personalExpenseId);
    $assert((int) $storedExpense['amount_minor'] === 1234 && $storedExpense['currency'] === 'USD', 'Personal expense amount is stored in integer minor units.');
    $assert((int) $storedExpense['card_charge_minor'] === 23050 && $storedExpense['card_charge_currency'] === 'MXN', 'Card-charge reference amount is stored independently from the expense.');
    $assert($storedExpense['purchase_time'] === '09:30:00' && $storedExpense['purchase_timezone'] === 'America/Los_Angeles', 'Local purchase time retains its timezone.');
    $assert((int) $storedExpense['trip_id'] === $personalTripId, 'Personal expenses can be tagged to an owned personal trip.');
    $assert($storedExpense['created_at'] !== null && $storedExpense['updated_at'] !== null, 'Creation and modification timestamps are stored separately.');
    $assert(str_contains(personal_expenses_page(['id' => $ownerId, 'username' => 'operator'], personal_expenses($pdo, $ownerId), personal_trips($pdo, $ownerId)), 'Dinner &lt;and&gt; coffee'), 'Personal expense descriptions are HTML escaped.');
    $assert(personal_expense($pdo, $memberId, $personalExpenseId) === null, 'Other accounts cannot read personal expenses.');
    create_personal_expense($pdo, $memberId, [
        'description' => 'Member coffee', 'purchase_date' => '2027-04-11', 'amount' => '4.00', 'currency' => 'USD',
        'trip_id' => (string) $memberTripId,
    ]);
    $assert(count(personal_expenses($pdo, $ownerId)) === 1 && count(personal_expenses($pdo, $memberId)) === 1, 'Personal expense lists remain private across accounts.');
    $assertThrows(static fn () => create_personal_expense($pdo, $ownerId, array_merge($expenseInput, ['trip_id' => (string) $groupTripId])), InvalidArgumentException::class, 'Personal expenses cannot reference a group trip.');
    $assertThrows(static fn () => create_personal_expense($pdo, $ownerId, array_merge($expenseInput, ['trip_id' => (string) $memberTripId])), InvalidArgumentException::class, 'Personal expenses cannot reference another account’s trip.');
    $assertThrows(static fn () => create_personal_expense($pdo, $ownerId, array_merge($expenseInput, ['amount' => '12.999'])), InvalidArgumentException::class, 'Personal expenses reject an invalid currency precision.');
    $assertThrows(static fn () => create_personal_expense($pdo, $ownerId, array_merge($expenseInput, ['card_charge_amount' => '10.00', 'card_charge_currency' => ''])), InvalidArgumentException::class, 'Card-charge reference values must be supplied together.');

    $initialRevision = (int) $storedExpense['revision'];
    update_personal_expense($pdo, $ownerId, $personalExpenseId, $initialRevision, array_merge($expenseInput, [
        'description' => 'Updated dinner', 'amount' => '15.00',
    ]));
    $updatedExpense = personal_expense($pdo, $ownerId, $personalExpenseId);
    $assert((int) $updatedExpense['revision'] === $initialRevision + 1 && (int) $updatedExpense['amount_minor'] === 1500, 'Personal expense edits increment the revision and persist.');
    $_SESSION['account_id'] = $ownerId;
    $_SESSION['auth_version'] = 1;
    $staleForm = handle_request($pdo, $config, 'POST', '/expenses/' . $personalExpenseId, [
        'csrf_token' => csrf_token(), 'revision' => (string) $initialRevision,
        'description' => 'Submitted <stale> value', 'purchase_date' => '2027-04-10', 'amount' => '18.25',
        'currency' => 'USD', 'notes' => '', 'trip_id' => (string) $personalTripId,
        'purchase_time' => '09:30', 'purchase_timezone' => 'America/Los_Angeles',
        'card_charge_amount' => '230.50', 'card_charge_currency' => 'MXN',
    ]);
    $assert($staleForm['status'] === 409, 'Stale personal expense edits are rejected for review.');
    $assert(str_contains($staleForm['body'], 'Submitted &lt;stale&gt; value') && str_contains($staleForm['body'], 'Currently saved'), 'A stale edit preserves submitted values and shows the current saved copy.');
    $assert(personal_expense($pdo, $ownerId, $personalExpenseId)['description'] === 'Updated dinner', 'A stale edit cannot overwrite the latest saved expense.');
    $reviewedSave = handle_request($pdo, $config, 'POST', '/expenses/' . $personalExpenseId, [
        'csrf_token' => csrf_token(), 'revision' => (string) $updatedExpense['revision'],
        'description' => 'Submitted <stale> value', 'purchase_date' => '2027-04-10', 'amount' => '18.25',
        'currency' => 'USD', 'notes' => '', 'trip_id' => (string) $personalTripId,
        'purchase_time' => '09:30', 'purchase_timezone' => 'America/Los_Angeles',
        'card_charge_amount' => '230.50', 'card_charge_currency' => 'MXN',
    ]);
    $assert($reviewedSave['status'] === 303 && personal_expense($pdo, $ownerId, $personalExpenseId)['description'] === 'Submitted <stale> value', 'Reviewed submitted values can be saved against the latest revision.');
    unset($_SESSION['account_id'], $_SESSION['auth_version']);

    for ($failure = 0; $failure < LOGIN_FAILURE_LIMIT; ++$failure) {
        $accepted = authenticate($pdo, $config, 'operator', 'wrong-password', '192.0.2.10');
        $assert(!$accepted, 'An incorrect password is rejected.');
    }
    $locked = authenticate($pdo, $config, 'operator', 'correct-horse-password', '192.0.2.10');
    $assert(!$locked, 'Repeated failures temporarily block further sign-in attempts.');
    $blockedKey = login_throttle_key('operator', '192.0.2.10', $config['key']);
    $statement = $pdo->prepare('SELECT failure_count, locked_until FROM login_attempts WHERE throttle_key = ?');
    $statement->execute([$blockedKey]);
    $throttle = $statement->fetch();
    $assert((int) $throttle['failure_count'] === LOGIN_FAILURE_LIMIT && (int) $throttle['locked_until'] > time(), 'Throttle persists the failure limit and lock expiry.');

    $beforeLoginSession = session_id();
    $signedIn = handle_request($pdo, $config, 'POST', '/login', [
        'csrf_token' => $csrf,
        'username' => 'operator',
        'password' => 'correct-horse-password',
    ], ['REMOTE_ADDR' => '192.0.2.11']);
    $assert($signedIn['status'] === 303 && $signedIn['headers']['Location'] === '/', 'Valid sign-in redirects to the protected home.');
    $homePage = handle_request($pdo, $config, 'GET', '/');
    $assert($homePage['status'] === 200 && str_contains($homePage['body'], 'id="network-status"') && str_contains($homePage['body'], 'src="/app.js"'), 'The signed-in home loads the same offline app shell as ledger pages.');
    $convertedPersonalPage = handle_request($pdo, $config, 'GET', '/expenses', [], [], ['convert_to' => 'USD']);
    $assert($convertedPersonalPage['status'] === 200 && str_contains($convertedPersonalPage['body'], 'Convert totals to') && str_contains($convertedPersonalPage['body'], 'Converted total USD'), 'Personal summaries accept a selected display currency.');
    $invalidConversionTarget = handle_request($pdo, $config, 'GET', '/expenses', [], [], ['convert_to' => 'CHF']);
    $assert($invalidConversionTarget['status'] === 422, 'Summary conversion rejects unsupported target currencies.');
    $assert(session_id() !== $beforeLoginSession, 'Sign-in rotates the session identifier.');
    $assert(!csrf_token_is_valid($csrf), 'Sign-in rotates the CSRF token.');
    $successfulKey = login_throttle_key('operator', '192.0.2.11', $config['key']);
    $statement = $pdo->prepare('SELECT COUNT(*) FROM login_attempts WHERE throttle_key = ?');
    $statement->execute([$successfulKey]);
    $assert((int) $statement->fetchColumn() === 0, 'Successful sign-in clears its throttle record.');

    $home = handle_request($pdo, $config, 'GET', '/');
    $assert($home['status'] === 200 && str_contains($home['body'], 'Signed in as operator'), 'Authenticated users can access the protected home.');
    $expenseListPage = handle_request($pdo, $config, 'GET', '/expenses');
    $assert($expenseListPage['status'] === 200 && str_contains($expenseListPage['body'], 'Submitted &lt;stale&gt; value'), 'The owner can list their personal expenses.');
    $expenseEditPage = handle_request($pdo, $config, 'GET', '/expenses/' . $personalExpenseId);
    $assert($expenseEditPage['status'] === 200 && str_contains($expenseEditPage['body'], '230.50'), 'The owner can open an expense with its separate card-charge reference.');
    $personalRepeatPage = handle_request($pdo, $config, 'GET', '/expenses/' . $personalExpenseId . '/repeat');
    $assert($personalRepeatPage['status'] === 200 && str_contains($personalRepeatPage['body'], 'Unsaved draft') && str_contains($personalRepeatPage['body'], 'Submitted &lt;stale&gt; value'), 'Repeating a personal expense opens an editable unsaved draft.');
    $assert(!str_contains($personalRepeatPage['body'], 'value="230.50"'), 'A personal repeat draft clears the card-charge reference.');
    $webExpenseCreate = handle_request($pdo, $config, 'POST', '/expenses', [
        'csrf_token' => csrf_token(), 'description' => 'Route created expense', 'purchase_date' => '2027-04-12',
        'amount' => '3.50', 'currency' => 'USD', 'notes' => '', 'trip_id' => '',
        'purchase_time' => '', 'purchase_timezone' => '', 'card_charge_amount' => '', 'card_charge_currency' => '',
    ]);
    $assert($webExpenseCreate['status'] === 303, 'Personal expenses can be created through the protected form.');
    $routeExpense = array_values(array_filter(personal_expenses($pdo, $ownerId), static fn (array $row): bool => $row['description'] === 'Route created expense'))[0] ?? null;
    $assert($routeExpense !== null, 'A submitted expense persists in the owner’s ledger.');
    $personalFiltered = handle_request($pdo, $config, 'GET', '/expenses', [], [], ['from' => '2027-04-11', 'to' => '2027-04-12', 'currency' => 'USD']);
    $assert($personalFiltered['status'] === 200 && str_contains($personalFiltered['body'], 'Route created expense') && !str_contains($personalFiltered['body'], 'Submitted &lt;stale&gt; value'), 'Personal date and currency filters limit both expenses and totals.');
    create_personal_expense($pdo, $ownerId, ['description' => '=1+1', 'purchase_date' => '2027-04-13', 'amount' => '1.00', 'currency' => 'USD']);
    create_personal_expense($pdo, $ownerId, ['description' => 'Harbor, "meal"', 'purchase_date' => '2027-04-13', 'amount' => '2.00', 'currency' => 'USD']);
    $personalCsv = handle_request($pdo, $config, 'GET', '/expenses.csv');
    $assert($personalCsv['status'] === 200 && $personalCsv['headers']['Content-Type'] === 'text/csv; charset=utf-8' && str_contains($personalCsv['body'], 'card_charge_amount'), 'Personal expense export has a CSV download response and card-charge columns.');
    $assert(str_contains($personalCsv['body'], '"\'=1+1"') && str_contains($personalCsv['body'], '"Harbor, ""meal"""'), 'CSV export quotes fields and neutralizes spreadsheet formulas.');
    $assert(str_contains($personalCsv['body'], '230.50') && str_contains($personalCsv['body'], 'MXN'), 'Personal exports include card-charge reference values.');
    $groupsPage = handle_request($pdo, $config, 'GET', '/groups');
    $assert($groupsPage['status'] === 200 && str_contains($groupsPage['body'], 'Lake Weekend'), 'Signed-in group pages list only groups the account can access.');
    $groupCreateResponse = handle_request($pdo, $config, 'POST', '/groups', [
        'csrf_token' => csrf_token(), 'name' => 'Created through form',
    ]);
    $assert($groupCreateResponse['status'] === 303, 'Signed-in users can create a group through the protected form.');
    $assert(count(current_groups($pdo, $ownerId)) === 3, 'Created groups are listed for their owner.');
    $tripsPage = handle_request($pdo, $config, 'GET', '/trips');
    $assert($tripsPage['status'] === 200 && str_contains($tripsPage['body'], 'Renamed shared weekend'), 'Signed-in trip pages list accessible trips.');
    $assert(str_contains($tripsPage['body'], 'Private &lt;visit&gt;'), 'Trip names are escaped in HTML output.');
    $personalTripResponse = handle_request($pdo, $config, 'POST', '/trips', [
        'csrf_token' => csrf_token(), 'name' => 'Created personal trip', 'audience' => 'personal', 'timezone' => 'UTC',
    ]);
    $assert($personalTripResponse['status'] === 303, 'Users can create personal trips through the protected form.');
    $createdPersonalId = (int) basename($personalTripResponse['headers']['Location']);
    $assert(accessible_trip($pdo, $ownerId, $createdPersonalId) !== null, 'Created personal trips persist.');
    $groupTripResponse = handle_request($pdo, $config, 'POST', '/trips', [
        'csrf_token' => csrf_token(), 'name' => 'Created group trip', 'audience' => 'group',
        'group_id' => (string) $groupId, 'timezone' => 'UTC',
    ]);
    $assert($groupTripResponse['status'] === 303, 'Group owners can create group trips through the protected form.');
    $memberAccess = handle_request($pdo, $config, 'GET', '/trips/' . $groupTripId);
    $assert($memberAccess['status'] === 200 && str_contains($memberAccess['body'], 'Updated shared lunch') && str_contains($memberAccess['body'], 'Museum tour'), 'A current group member can open trip-scoped spending and itinerary views.');
    $assert(!str_contains($memberAccess['body'], 'Suggested repayments') && !str_contains($memberAccess['body'], 'Group balances'), 'Trip spending views do not show a second settlement.');
    $tripFiltered = handle_request($pdo, $config, 'GET', '/trips/' . $secondGroupTripId, [], [], ['currency' => 'JPY']);
    $assert($tripFiltered['status'] === 200 && str_contains($tripFiltered['body'], 'Yen taxi') && !str_contains($tripFiltered['body'], 'USD 12.00'), 'Trip spending filters stay within that trip and currency.');
    $routeItemCreate = handle_request($pdo, $config, 'POST', '/trips/' . $groupTripId . '/itinerary', [
        'csrf_token' => csrf_token(), 'title' => 'Harbor ferry', 'starts_on' => '2027-04-11', 'ends_on' => '',
        'start_time' => '08:00', 'end_time' => '09:00', 'timezone' => '', 'location' => 'Pier 2',
        'notes' => '', 'confirmation_number' => 'FERRY-22',
    ]);
    $assert($routeItemCreate['status'] === 303 && str_contains(handle_request($pdo, $config, 'GET', '/trips/' . $groupTripId)['body'], 'FERRY-22'), 'Itinerary items can be added with local times and confirmation details.');
    $checkResponse = handle_request($pdo, $config, 'POST', '/itinerary-items/' . $groupItemId . '/check', [
        'csrf_token' => csrf_token(), 'checked' => '1',
    ]);
    $assert($checkResponse['status'] === 303 && trip_itinerary($pdo, $ownerId, $groupTripId)[0]['is_checked'], 'Trip members can save their own itinerary checkmarks.');
    set_itinerary_check($pdo, $ownerId, $groupItemId, false);
    $memberListPage = handle_request($pdo, $config, 'GET', '/groups/' . $groupId . '/members');
    $assert($memberListPage['status'] === 200 && str_contains($memberListPage['body'], 'member.two'), 'Group member pages show current members.');
    $assert(str_contains(file_get_contents($root . '/public/styles.css'), 'overflow-wrap: anywhere') && str_contains(file_get_contents($root . '/public/styles.css'), 'flex-wrap: wrap'), 'Member rows allow long names to wrap on narrow screens.');
    $groupLedgerPage = handle_request($pdo, $config, 'GET', '/groups/' . $groupId . '/expenses');
    $assert($groupLedgerPage['status'] === 200 && str_contains($groupLedgerPage['body'], 'Updated shared lunch') && str_contains($groupLedgerPage['body'], 'name="participants[]"'), 'Current group members can open the shared ledger and its labeled expense form.');
    $assert(!str_contains($groupLedgerPage['body'], 'Dinner &lt;and&gt; coffee'), 'The group ledger does not expose personal expense descriptions.');
    $assert(str_contains($groupLedgerPage['body'], 'USD 2.50') && str_contains($groupLedgerPage['body'], 'Recorded payments'), 'Whole-group views show a reduced balance after a recorded repayment.');
    $groupActivityPage = handle_request($pdo, $config, 'GET', '/groups/' . $groupId . '/activity');
    $assert($groupActivityPage['status'] === 200 && str_contains($groupActivityPage['body'], 'member.two') && str_contains($groupActivityPage['body'], 'Expense #'), 'Current group members can review group expense and payment history with actor context.');
    $guestAdmin = handle_request($pdo, $config, 'GET', '/groups/' . $groupId . '/guest-link');
    $assert($guestAdmin['status'] === 200 && str_contains($guestAdmin['body'], 'Anyone holding the link') && str_contains($guestAdmin['body'], 'I understand'), 'Group owners see the disclosure before creating a guest link.');
    $missingDisclosure = handle_request($pdo, $config, 'POST', '/groups/' . $groupId . '/guest-link', [
        'csrf_token' => csrf_token(), 'action' => 'create', 'days' => '7',
    ]);
    $assert($missingDisclosure['status'] === 422, 'Guest-link creation requires explicit disclosure acknowledgement.');
    $guestCreated = handle_request($pdo, $config, 'POST', '/groups/' . $groupId . '/guest-link', [
        'csrf_token' => csrf_token(), 'action' => 'create', 'days' => '7', 'disclosure' => 'yes',
    ]);
    $assert($guestCreated['status'] === 200 && str_contains($guestCreated['body'], 'https://tripsplit.test/guest#'), 'The owner receives a fragment-based shareable link after disclosure.');
    preg_match('~https://tripsplit\.test/guest#([a-f0-9]{64})~', $guestCreated['body'], $guestMatches);
    $guestToken = $guestMatches[1] ?? '';
    $statement = $pdo->prepare('SELECT token_digest FROM guest_settlement_links WHERE group_id = ? AND active_slot = 1');
    $statement->execute([$groupId]);
    $assert(strlen($guestToken) === 64 && $statement->fetchColumn() === hash('sha256', $guestToken), 'Guest tokens are stored only as one-way digests.');
    $guestPage = handle_request($pdo, $config, 'GET', '/guest');
    $assert($guestPage['status'] === 200 && $guestPage['headers']['Cache-Control'] === 'no-store' && $guestPage['headers']['Referrer-Policy'] === 'no-referrer', 'Guest settlement pages disable caches and referrers.');
    $guestSummary = handle_request($pdo, $config, 'POST', '/guest/settlement', ['token' => $guestToken]);
    $assert($guestSummary['status'] === 200 && str_contains($guestSummary['body'], 'member.two') && str_contains($guestSummary['body'], 'Suggested payments'), 'The guest link shows the live whole-group settlement.');
    $assert(!str_contains($guestSummary['body'], 'Updated shared lunch') && !str_contains($guestSummary['body'], 'Museum tour'), 'Guest summaries exclude expenses and itinerary details.');
    $secondGuestLink = handle_request($pdo, $config, 'POST', '/groups/' . $groupId . '/guest-link', [
        'csrf_token' => csrf_token(), 'action' => 'create', 'days' => '7', 'disclosure' => 'yes',
    ]);
    $assert($secondGuestLink['status'] === 403, 'A group has only one active guest settlement link.');
    $_SESSION['account_id'] = $memberId;
    $_SESSION['auth_version'] = 1;
    $memberGuestAdmin = handle_request($pdo, $config, 'GET', '/groups/' . $groupId . '/guest-link');
    $assert($memberGuestAdmin['status'] === 403, 'Only the group owner can manage a guest link.');
    $_SESSION['account_id'] = $ownerId;
    $_SESSION['auth_version'] = 1;
    $guestRevoke = handle_request($pdo, $config, 'POST', '/groups/' . $groupId . '/guest-link', [
        'csrf_token' => csrf_token(), 'action' => 'revoke',
    ]);
    $assert($guestRevoke['status'] === 303 && handle_request($pdo, $config, 'POST', '/guest/settlement', ['token' => $guestToken])['status'] === 404, 'Revoking a guest link immediately removes access.');
    $expiringGuest = handle_request($pdo, $config, 'POST', '/groups/' . $groupId . '/guest-link', [
        'csrf_token' => csrf_token(), 'action' => 'create', 'days' => '1', 'disclosure' => 'yes',
    ]);
    preg_match('~https://tripsplit\.test/guest#([a-f0-9]{64})~', $expiringGuest['body'], $expiryMatches);
    $expiredGuestToken = $expiryMatches[1] ?? '';
    $pdo->prepare('UPDATE guest_settlement_links SET expires_at = ? WHERE token_digest = ?')->execute(['2000-01-01 00:00:00', hash('sha256', $expiredGuestToken)]);
    $assert(handle_request($pdo, $config, 'POST', '/guest/settlement', ['token' => $expiredGuestToken])['status'] === 404, 'Expired guest links are rejected.');
    $paymentPage = handle_request($pdo, $config, 'GET', '/payments/' . $paymentId);
    $assert($paymentPage['status'] === 200 && str_contains($paymentPage['body'], 'Acknowledged'), 'Recipients and current group members can view recorded payment status.');
    $stalePaymentForm = handle_request($pdo, $config, 'POST', '/payments/' . $paymentId, [
        'csrf_token' => csrf_token(), 'revision' => '1', 'from_id' => (string) $memberId,
        'to_id' => (string) $ownerId, 'amount' => '7.77', 'currency' => 'USD', 'notes' => 'Submitted correction',
    ]);
    $assert($stalePaymentForm['status'] === 409 && str_contains($stalePaymentForm['body'], '7.77') && str_contains($stalePaymentForm['body'], 'Currently'), 'A stale payment edit preserves submitted values and shows its latest copy.');
    $ownerPaymentEdit = handle_request($pdo, $config, 'POST', '/payments/' . $paymentId, [
        'csrf_token' => csrf_token(), 'revision' => '3', 'from_id' => (string) $memberId,
        'to_id' => (string) $ownerId, 'amount' => '4.00', 'currency' => 'USD', 'notes' => 'Corrected transfer',
    ]);
    $assert($ownerPaymentEdit['status'] === 303 && accessible_group_payment($pdo, $ownerId, $paymentId)['acknowledged_at'] === null, 'The group owner can correct a payment and its old acknowledgement is cleared.');
    $paymentAfterEdit = accessible_group_payment($pdo, $ownerId, $paymentId);
    $ownerAck = handle_request($pdo, $config, 'POST', '/payments/' . $paymentId, [
        'csrf_token' => csrf_token(), 'revision' => (string) $paymentAfterEdit['revision'], 'action' => 'acknowledge',
    ]);
    $assert($ownerAck['status'] === 303 && accessible_group_payment($pdo, $ownerId, $paymentId)['acknowledged_at'] !== null, 'Recipients can acknowledge recorded payments through the protected form.');
    $webGroupExpense = handle_request($pdo, $config, 'POST', '/groups/' . $groupId . '/expenses', [
        'csrf_token' => csrf_token(), 'description' => 'Web shared expense', 'purchase_date' => '2027-04-14',
        'amount' => '8.00', 'currency' => 'USD', 'payer_id' => (string) $ownerId,
        'participants' => [(string) $ownerId, (string) $memberId], 'trip_id' => '', 'notes' => '',
        'card_charge_amount' => '', 'card_charge_currency' => '',
    ]);
    $assert($webGroupExpense['status'] === 303 && str_contains(handle_request($pdo, $config, 'GET', '/groups/' . $groupId . '/expenses')['body'], 'Web shared expense'), 'Group expenses can be created through the protected form.');
    $groupFiltered = handle_request($pdo, $config, 'GET', '/groups/' . $groupId . '/expenses', [], [], ['from' => '2027-04-13', 'to' => '2027-04-15', 'currency' => 'USD']);
    $assert($groupFiltered['status'] === 200 && str_contains($groupFiltered['body'], 'Web shared expense') && !str_contains($groupFiltered['body'], 'Updated shared lunch'), 'Group date and currency filters scope spending totals.');
    $assert(str_contains($groupFiltered['body'], 'operator · paid USD 8.00 · allocated USD 4.00'), 'Group summaries show paid and allocated amounts per member.');
    $invalidFilter = handle_request($pdo, $config, 'GET', '/groups/' . $groupId . '/expenses', [], [], ['currency' => 'ZZZ']);
    $assert($invalidFilter['status'] === 422, 'Unsupported currency filters are rejected clearly.');
    $groupCsv = handle_request($pdo, $config, 'GET', '/groups/' . $groupId . '/expenses.csv');
    $assert($groupCsv['status'] === 200 && str_contains($groupCsv['body'], '"payer"') && str_contains($groupCsv['body'], 'Web shared expense') && !str_contains($groupCsv['body'], 'Submitted &lt;stale&gt; value'), 'Group exports contain one shared expense row with payer and exclude personal entries.');
    $tripCsv = handle_request($pdo, $config, 'GET', '/trips/' . $secondGroupTripId . '/expenses.csv', [], [], ['currency' => 'JPY']);
    $assert($tripCsv['status'] === 200 && str_contains($tripCsv['body'], 'Yen taxi') && !str_contains($tripCsv['body'], 'Web shared expense'), 'Trip exports honor trip and currency scope.');
    $_SESSION['account_id'] = $outsiderId;
    $_SESSION['auth_version'] = 1;
    $outsiderCsv = handle_request($pdo, $config, 'GET', '/groups/' . $groupId . '/expenses.csv');
    $assert($outsiderCsv['status'] === 404, 'Nonmembers cannot download a group ledger.');
    $_SESSION['account_id'] = $ownerId;
    $_SESSION['auth_version'] = 1;
    $groupExpenseEditPage = handle_request($pdo, $config, 'GET', '/group-expenses/' . $groupExpenseId);
    $assert($groupExpenseEditPage['status'] === 200 && str_contains($groupExpenseEditPage['body'], 'name="revision"') && str_contains($groupExpenseEditPage['body'], 'Delete expense'), 'Group expense edit forms include revision and delete controls.');
    $groupRepeatPage = handle_request($pdo, $config, 'GET', '/group-expenses/' . $groupExpenseId . '/repeat');
    $assert($groupRepeatPage['status'] === 200 && str_contains($groupRepeatPage['body'], 'Unsaved draft') && !str_contains($groupRepeatPage['body'], 'value="230.50"'), 'Repeating a group expense opens a draft and clears its card reference.');
    $ownerTripEdit = handle_request($pdo, $config, 'POST', '/trips/' . $groupTripId, [
        'csrf_token' => csrf_token(), 'name' => 'Edited through form', 'timezone' => 'America/Mexico_City',
        'group_id' => '', 'audience' => 'personal',
    ]);
    $assert($ownerTripEdit['status'] === 303, 'The group owner can edit group trip details through the protected route.');
    $assert(accessible_trip($pdo, $memberId, $groupTripId)['name'] === 'Edited through form', 'Trip detail edits persist.');
    $_SESSION['account_id'] = $memberId;
    $_SESSION['auth_version'] = 1;
    $privateAccess = handle_request($pdo, $config, 'GET', '/trips/' . $personalTripId);
    $assert($privateAccess['status'] === 404, 'A different account cannot open a personal trip.');
    $memberTripPage = handle_request($pdo, $config, 'GET', '/trips/' . $groupTripId);
    $assert($memberTripPage['status'] === 200 && !trip_itinerary($pdo, $memberId, $groupTripId)[0]['is_checked'], 'Each group member initially sees their own unchecked state.');
    $assert(str_contains($memberTripPage['body'], 'aria-label="Done: Museum tour"'), 'Itinerary checkboxes are named for their event.');
    $memberItemCheck = handle_request($pdo, $config, 'POST', '/itinerary-items/' . $groupItemId . '/check', ['csrf_token' => csrf_token(), 'checked' => '1']);
    $assert($memberItemCheck['status'] === 303 && trip_itinerary($pdo, $memberId, $groupTripId)[0]['is_checked'] && !trip_itinerary($pdo, $ownerId, $groupTripId)[0]['is_checked'], 'One member’s checkmark does not change another member’s state.');
    $memberExpensesPage = handle_request($pdo, $config, 'GET', '/expenses');
    $assert($memberExpensesPage['status'] === 200 && str_contains($memberExpensesPage['body'], 'Member coffee'), 'An account can access its own personal ledger.');
    $assert(!str_contains($memberExpensesPage['body'], 'Dinner &lt;and&gt; coffee') && !str_contains($memberExpensesPage['body'], 'Route created expense'), 'Another account cannot see personal expense descriptions.');
    $memberUpdate = handle_request($pdo, $config, 'POST', '/trips/' . $groupTripId, [
        'csrf_token' => csrf_token(), 'name' => 'Unauthorized update', 'timezone' => 'UTC',
    ]);
    $assert($memberUpdate['status'] === 403, 'The server rejects member edits to group trip details.');
    $memberTripCreate = handle_request($pdo, $config, 'POST', '/trips', [
        'csrf_token' => csrf_token(), 'name' => 'Unauthorized trip', 'audience' => 'group',
        'group_id' => (string) $groupId, 'timezone' => 'UTC',
    ]);
    $assert($memberTripCreate['status'] === 403, 'The server rejects member creation of group trips.');
    $memberRemoval = handle_request($pdo, $config, 'POST', '/groups/' . $groupId . '/members', [
        'csrf_token' => csrf_token(), 'action' => 'remove', 'username' => 'member.two',
    ]);
    $assert($memberRemoval['status'] === 403, 'A member cannot manage group membership.');
    $_SESSION['account_id'] = $ownerId;
    $_SESSION['auth_version'] = 1;
    $ownerRemoval = handle_request($pdo, $config, 'POST', '/groups/' . $groupId . '/members', [
        'csrf_token' => csrf_token(), 'action' => 'remove', 'username' => 'member.two',
    ]);
    $assert($ownerRemoval['status'] === 303, 'The owner can remove a current member through the protected form.');
    $assert(current_group($pdo, $memberId, $groupId) === null, 'Removing a member revokes group access immediately.');
    $assert(accessible_trip($pdo, $memberId, $groupTripId) === null, 'Removing a member revokes trip access immediately.');
    $statement = $pdo->prepare('SELECT removed_at FROM group_memberships WHERE group_id = ? AND account_id = ?');
    $statement->execute([$groupId, $memberId]);
    $assert($statement->fetchColumn() !== null, 'Membership removal keeps a private historical membership reference.');
    $formerPaymentId = create_group_payment($pdo, $ownerId, $groupId, [
        'from_id' => (string) $memberId, 'to_id' => (string) $ownerId, 'amount' => '0.50', 'currency' => 'USD',
    ]);
    $assert($formerPaymentId > 0, 'Current group members can record payments involving former group members.');
    delete_group_payment($pdo, $ownerId, $formerPaymentId, 1);
    $statement = $pdo->prepare('SELECT COUNT(*) FROM accounts WHERE id = ?');
    $statement->execute([$memberId]);
    $assert((int) $statement->fetchColumn() === 1, 'Membership removal retains the referenced account record.');
    $assert(accessible_trip($pdo, $ownerId, $groupTripId) !== null, 'Membership removal retains the group trip record.');
    $statement = $pdo->prepare('SELECT COUNT(*) FROM expense_participants WHERE expense_id = ? AND account_id = ?');
    $statement->execute([$groupExpenseId, $memberId]);
    $assert((int) $statement->fetchColumn() === 1, 'Removing a member retains their historical group expense share.');
    $assert(group_expense($pdo, $memberId, $groupExpenseId) === null, 'A removed member loses group expense access immediately.');
    $formerRepeatPage = handle_request($pdo, $config, 'GET', '/group-expenses/' . $groupExpenseId . '/repeat');
    $assert($formerRepeatPage['status'] === 200 && str_contains($formerRepeatPage['body'], 'Former participants were not copied') && !str_contains($formerRepeatPage['body'], 'name="participants[]" value="' . $memberId . '" checked'), 'A repeated group expense requires reselection after a participant becomes former.');
    $ownerExpense = group_expense($pdo, $ownerId, $groupExpenseId);
    $groupExpenseDelete = handle_request($pdo, $config, 'POST', '/group-expenses/' . $groupExpenseId, [
        'csrf_token' => csrf_token(), 'revision' => (string) $ownerExpense['revision'], 'action' => 'delete',
    ]);
    $assert($groupExpenseDelete['status'] === 303 && group_expense($pdo, $ownerId, $groupExpenseId) === null, 'The group owner can delete another member’s group expense.');
    $statement = $pdo->prepare('SELECT action FROM expense_activity WHERE expense_id = ? ORDER BY id');
    $statement->execute([$groupExpenseId]);
    $assert($statement->fetchAll(PDO::FETCH_COLUMN) === ['created', 'updated', 'deleted'], 'Group expense activity is retained through edits and deletion.');
    $deletedGroupHistory = handle_request($pdo, $config, 'GET', '/groups/' . $groupId . '/activity');
    $assert(str_contains($deletedGroupHistory['body'], 'Deleted · Expense #' . $groupExpenseId), 'Group activity history includes expense deletion.');
    $paymentAfterAck = accessible_group_payment($pdo, $ownerId, $paymentId);
    $paymentDelete = handle_request($pdo, $config, 'POST', '/payments/' . $paymentId, [
        'csrf_token' => csrf_token(), 'revision' => (string) $paymentAfterAck['revision'], 'action' => 'delete',
    ]);
    $assert($paymentDelete['status'] === 303 && accessible_group_payment($pdo, $ownerId, $paymentId) === null, 'The group owner can delete a recorded payment.');
    $statement = $pdo->prepare('SELECT action FROM payment_activity WHERE payment_id = ? ORDER BY id');
    $statement->execute([$paymentId]);
    $assert($statement->fetchAll(PDO::FETCH_COLUMN) === ['created', 'updated', 'acknowledged', 'updated', 'acknowledged', 'deleted'], 'Payment history records edits, acknowledgement, and deletion.');
    $routeExpenseRevision = (int) $routeExpense['revision'];
    $routeExpenseDelete = handle_request($pdo, $config, 'POST', '/expenses/' . (int) $routeExpense['id'], [
        'csrf_token' => csrf_token(), 'revision' => (string) $routeExpenseRevision, 'action' => 'delete',
    ]);
    $assert($routeExpenseDelete['status'] === 303, 'The owner can delete a personal expense through the protected form.');
    $assert(personal_expense($pdo, $ownerId, (int) $routeExpense['id']) === null, 'Deleted personal expenses leave the active ledger.');
    $statement = $pdo->prepare('SELECT action, actor_id FROM expense_activity WHERE expense_id = ? ORDER BY id');
    $statement->execute([(int) $routeExpense['id']]);
    $routeExpenseEvents = $statement->fetchAll();
    $assert(array_column($routeExpenseEvents, 'action') === ['created', 'deleted'], 'Create and delete activity is retained after deletion.');
    $assert((int) $routeExpenseEvents[1]['actor_id'] === $ownerId, 'Expense history records the actor.');
    $mainExpense = personal_expense($pdo, $ownerId, $personalExpenseId);
    $mainDelete = handle_request($pdo, $config, 'POST', '/expenses/' . $personalExpenseId, [
        'csrf_token' => csrf_token(), 'revision' => (string) $mainExpense['revision'], 'action' => 'delete',
    ]);
    $assert($mainDelete['status'] === 303, 'The owner can delete an updated personal expense.');
    $statement = $pdo->prepare('SELECT action FROM expense_activity WHERE expense_id = ? ORDER BY id');
    $statement->execute([$personalExpenseId]);
    $assert(array_column($statement->fetchAll(), 'action') === ['created', 'updated', 'updated', 'deleted'], 'Each personal write is logged in order.');
    $personalHistory = handle_request($pdo, $config, 'GET', '/activity/personal');
    $assert(str_contains($personalHistory['body'], 'Deleted · Expense #' . $personalExpenseId) && str_contains($personalHistory['body'], 'operator'), 'Personal activity history includes the actor and deleted expenses.');

    $journeyGroupId = create_group($pdo, $ownerId, 'Acceptance weekend');
    add_group_member($pdo, $ownerId, $journeyGroupId, 'member.two');
    $journeyTripId = create_trip($pdo, $ownerId, ['name' => 'Harbor day', 'audience' => 'group', 'group_id' => (string) $journeyGroupId, 'timezone' => 'America/Los_Angeles']);
    $secondJourneyTripId = create_trip($pdo, $ownerId, ['name' => 'Mountain day', 'audience' => 'group', 'group_id' => (string) $journeyGroupId, 'timezone' => 'America/Denver']);
    $journeyExpenseId = create_group_expense($pdo, $memberId, $journeyGroupId, [
        'description' => 'Harbor dinner', 'purchase_date' => '2027-08-10', 'amount' => '10.01', 'currency' => 'USD',
        'payer_id' => (string) $ownerId, 'participants' => [(string) $ownerId, (string) $memberId], 'trip_id' => (string) $journeyTripId,
    ]);
    $journeyExpense = group_expense($pdo, $ownerId, $journeyExpenseId);
    $journeyShares = [];
    foreach ($journeyExpense['participants'] as $participant) $journeyShares[(int) $participant['account_id']] = (int) $participant['share_minor'];
    ksort($journeyShares, SORT_NUMERIC);
    $assert($journeyShares === [$ownerId => 501, $memberId => 500], 'Acceptance journey splits USD 10.01 into exact deterministic shares.');
    $journeySettlement = group_settlement($pdo, $ownerId, $journeyGroupId);
    $assert($journeySettlement['suggestions'] === [['currency' => 'USD', 'from_id' => $memberId, 'to_id' => $ownerId, 'amount_minor' => 500]], 'Acceptance journey shows the expected first repayment.');
    $journeyPaymentId = create_group_payment($pdo, $memberId, $journeyGroupId, ['from_id' => (string) $memberId, 'to_id' => (string) $ownerId, 'amount' => '5.00', 'currency' => 'USD']);
    acknowledge_group_payment($pdo, $ownerId, $journeyPaymentId, 1);
    $journeyAfterPayment = group_settlement($pdo, $ownerId, $journeyGroupId);
    $assert($journeyAfterPayment['suggestions'] === [], 'Acknowledged repayment leaves no second suggestion for the settled debt.');
    $assert(!str_contains(handle_request($pdo, $config, 'GET', '/groups/' . $journeyGroupId . '/expenses')['body'], 'pays'), 'Reloaded group view does not prompt for the same repayment again.');
    create_group_expense($pdo, $ownerId, $journeyGroupId, [
        'description' => 'Untaged snacks', 'purchase_date' => '2027-08-11', 'amount' => '4.00', 'currency' => 'USD',
        'payer_id' => (string) $memberId, 'participants' => [(string) $ownerId, (string) $memberId], 'trip_id' => '',
    ]);
    create_group_expense($pdo, $ownerId, $journeyGroupId, [
        'description' => 'Mountain shuttle', 'purchase_date' => '2027-08-12', 'amount' => '250', 'currency' => 'JPY',
        'payer_id' => (string) $ownerId, 'participants' => [(string) $memberId], 'trip_id' => (string) $secondJourneyTripId,
    ]);
    $assert(count(group_expenses($pdo, $ownerId, $journeyGroupId, $journeyTripId)) === 1 && count(group_expenses($pdo, $ownerId, $journeyGroupId)) === 3, 'Acceptance journey includes both trip-tagged and untagged expenses.');
    $journeyPersonalExpenseId = create_personal_expense($pdo, $ownerId, ['description' => 'Private coffee', 'purchase_date' => '2027-08-10', 'amount' => '3.25', 'currency' => 'USD']);
    $assert(personal_expense($pdo, $memberId, $journeyPersonalExpenseId) === null, 'Acceptance journey keeps personal expenses private.');
    $journeyItemId = create_itinerary_item($pdo, $ownerId, $journeyTripId, ['title' => 'Harbor ferry', 'starts_on' => '2099-08-10', 'start_time' => '10:00', 'end_time' => '11:00']);
    set_itinerary_check($pdo, $ownerId, $journeyItemId, true);
    set_itinerary_check($pdo, $memberId, $journeyItemId, false);
    $assert(trip_itinerary($pdo, $ownerId, $journeyTripId)[0]['is_checked'] && !trip_itinerary($pdo, $memberId, $journeyTripId)[0]['is_checked'], 'Acceptance journey retains personal itinerary checkmarks.');
    $customGroupId = create_group($pdo, $ownerId, 'Custom share check');
    add_group_member($pdo, $ownerId, $customGroupId, 'member.two');
    $customExpenseId = create_group_expense($pdo, $memberId, $customGroupId, [
        'description' => 'Custom USD allocation', 'purchase_date' => '2027-08-13', 'amount' => '10.01', 'currency' => 'USD',
        'payer_id' => (string) $ownerId, 'participants' => [(string) $ownerId, (string) $memberId], 'split_type' => 'custom',
        'shares' => [(string) $ownerId => '8.01', (string) $memberId => '2.00'],
    ]);
    $customExpense = group_expense($pdo, $ownerId, $customExpenseId);
    $customShares = [];
    foreach ($customExpense['participants'] as $participant) $customShares[(int) $participant['account_id']] = (int) $participant['share_minor'];
    ksort($customShares, SORT_NUMERIC);
    $assert($customExpense['split_type'] === 'custom' && $customShares === [$ownerId => 801, $memberId => 200], 'Custom shares persist exact minor units and their split mode.');
    $customSettlement = group_settlement($pdo, $ownerId, $customGroupId);
    $assert($customSettlement['suggestions'] === [['currency' => 'USD', 'from_id' => $memberId, 'to_id' => $ownerId, 'amount_minor' => 200]], 'Settlement uses saved custom shares instead of an equal split.');
    $assertThrows(static fn () => create_group_expense($pdo, $ownerId, $customGroupId, [
        'description' => 'Bad custom total', 'purchase_date' => '2027-08-13', 'amount' => '10.01', 'currency' => 'USD',
        'payer_id' => (string) $ownerId, 'participants' => [(string) $ownerId, (string) $memberId], 'split_type' => 'custom',
        'shares' => [(string) $ownerId => '8.00', (string) $memberId => '2.00'],
    ]), InvalidArgumentException::class, 'Custom share totals must match the expense amount exactly.');
    $customCurrencyInput = [
        'description' => 'KWD custom allocation', 'purchase_date' => '2027-08-13', 'amount' => '1.235', 'currency' => 'KWD',
        'payer_id' => (string) $ownerId, 'participants' => [(string) $ownerId, (string) $memberId], 'split_type' => 'custom',
        'shares' => [(string) $ownerId => '1.000', (string) $memberId => '0.235'],
    ];
    $customKwdId = create_group_expense($pdo, $ownerId, $customGroupId, $customCurrencyInput);
    $assert((int) group_expense($pdo, $ownerId, $customKwdId)['amount_minor'] === 1235, 'Custom allocations respect three-decimal currency precision.');
    $customExpense = group_expense($pdo, $ownerId, $customExpenseId);
    update_group_expense($pdo, $ownerId, $customExpenseId, 1, [
        'description' => 'Edited custom allocation', 'purchase_date' => '2027-08-13', 'amount' => '10.01', 'currency' => 'USD',
        'payer_id' => (string) $ownerId, 'participants' => [(string) $ownerId, (string) $memberId], 'split_type' => 'custom',
        'shares' => [(string) $ownerId => '7.01', (string) $memberId => '3.00'],
    ]);
    $assert((int) group_expense($pdo, $ownerId, $customExpenseId)['revision'] === 2, 'Custom shares can be edited with the expense revision.');
    $assertThrows(static fn () => update_group_expense($pdo, $ownerId, $customExpenseId, 1, $customCurrencyInput), StaleExpenseException::class, 'Stale custom-share edits are rejected.');
    $customPage = group_expense_edit_page(['id' => $ownerId, 'username' => 'operator'], group_expense($pdo, $ownerId, $customExpenseId), group_members($pdo, $ownerId, $customGroupId));
    $assert(str_contains($customPage, 'name="split_type" value="custom" checked') && str_contains($customPage, 'name="shares[' . $memberId . ']"'), 'Custom share edit forms show the saved method and exact amounts.');
    $customRepeat = handle_group_expense_repeat_request($pdo, ['id' => $ownerId, 'username' => 'operator'], $customExpenseId, 'GET');
    $assert(str_contains($customRepeat['body'], 'name="split_type" value="custom" checked') && str_contains($customRepeat['body'], 'name="shares[' . $memberId . ']" inputmode="decimal" value="3.00"'), 'Repeating a custom expense carries the split mode and editable shares into its draft.');
    $previousTestAccount = $_SESSION['account_id'] ?? null;
    $previousTestAuthVersion = $_SESSION['auth_version'] ?? null;
    $_SESSION['account_id'] = $ownerId;
    $_SESSION['auth_version'] = 1;
    $customRoute = handle_request($pdo, $config, 'POST', '/groups/' . $customGroupId . '/expenses', [
        'csrf_token' => csrf_token(), 'description' => 'Custom route expense', 'purchase_date' => '2027-08-14', 'amount' => '5.00', 'currency' => 'USD',
        'payer_id' => (string) $ownerId, 'participants' => [(string) $ownerId, (string) $memberId], 'split_type' => 'custom',
        'shares' => [(string) $ownerId => '4.00', (string) $memberId => '1.00'], 'trip_id' => '', 'notes' => '',
    ]);
    if ($previousTestAccount === null) unset($_SESSION['account_id']); else $_SESSION['account_id'] = $previousTestAccount;
    if ($previousTestAuthVersion === null) unset($_SESSION['auth_version']); else $_SESSION['auth_version'] = $previousTestAuthVersion;
    $assert($customRoute['status'] === 303 && count(group_expenses($pdo, $ownerId, $customGroupId)) === 3, 'The group expense form saves a custom split through the protected route.');
    $journeyCsv = handle_request($pdo, $config, 'GET', '/trips/' . $journeyTripId . '/expenses.csv');
    $assert($journeyCsv['status'] === 200 && str_contains($journeyCsv['body'], 'Harbor dinner') && !str_contains($journeyCsv['body'], 'Untaged snacks'), 'Acceptance journey exports only the selected trip ledger.');
    $journeyToken = create_guest_settlement_link($pdo, $ownerId, $journeyGroupId, 7);
    $journeyGuest = handle_request($pdo, $config, 'POST', '/guest/settlement', ['token' => $journeyToken]);
    $assert($journeyGuest['status'] === 200 && !str_contains($journeyGuest['body'], 'Harbor dinner') && !str_contains($journeyGuest['body'], 'Harbor ferry'), 'Acceptance journey guest links expose settlement only.');
    revoke_guest_settlement_link($pdo, $ownerId, $journeyGroupId);
    $assert(handle_request($pdo, $config, 'POST', '/guest/settlement', ['token' => $journeyToken])['status'] === 404, 'Acceptance journey guest revocation closes access.');
    remove_group_member($pdo, $ownerId, $journeyGroupId, 'member.two');
    $_SESSION['account_id'] = $memberId;
    $_SESSION['auth_version'] = 1;
    $assert(handle_request($pdo, $config, 'GET', '/groups/' . $journeyGroupId . '/expenses')['status'] === 404 && accessible_trip($pdo, $memberId, $journeyTripId) === null, 'Acceptance journey membership removal revokes group and trip access.');
    $_SESSION['account_id'] = $ownerId;
    $_SESSION['auth_version'] = 1;
    $statement = $pdo->prepare('SELECT COUNT(*) FROM expenses WHERE owner_id = ? AND group_id IS NULL');
    $statement->execute([$ownerId]);
    $expenseCountBeforeActivityFailure = (int) $statement->fetchColumn();
    $statement->closeCursor();
    $pdo->exec('DROP TABLE expense_activity');
    $assertThrows(static fn () => create_personal_expense($pdo, $ownerId, [
        'description' => 'Must roll back', 'purchase_date' => '2027-04-13', 'amount' => '1.00', 'currency' => 'USD',
    ]), PDOException::class, 'Expense creation fails when activity logging fails.');
    $statement = $pdo->prepare('SELECT COUNT(*) FROM expenses WHERE owner_id = ? AND group_id IS NULL');
    $statement->execute([$ownerId]);
    $assert((int) $statement->fetchColumn() === $expenseCountBeforeActivityFailure, 'Expense and activity writes roll back together.');
    $logoutToken = csrf_token();
    $logout = handle_request($pdo, $config, 'POST', '/logout', ['csrf_token' => $logoutToken]);
    $assert($logout['status'] === 303 && $logout['headers']['Location'] === '/login', 'Sign-out clears the session and redirects.');

    start_app_session($config);
    $assert(current_account($pdo) === null, 'Sign-out leaves no authenticated account.');
    $beforeResetSignIn = handle_request($pdo, $config, 'POST', '/login', [
        'csrf_token' => csrf_token(),
        'username' => 'operator',
        'password' => 'correct-horse-password',
    ], ['REMOTE_ADDR' => '192.0.2.12']);
    $assert($beforeResetSignIn['status'] === 303, 'Account can sign in before an operator reset.');
    manage_account($pdo, 'reset', 'operator', 'different-secure-password');
    $assert(current_account($pdo) === null, 'Password reset revokes existing authenticated sessions.');
    $assert(normalize_username('operator') === 'operator', 'Account administration retains the expected username.');
} catch (Throwable $error) {
    if (ob_get_level() > 0) {
        ob_end_clean();
    }
    $failures[] = $error::class . ': ' . $error->getMessage();
} finally {
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_destroy();
    }
    if (isset($pdo) && ($testDriver ?? '') === 'mysql') {
        try {
            foreach (['guest_settlement_links', 'itinerary_checks', 'itinerary_items', 'payment_activity', 'group_payments', 'expense_activity', 'expense_participants', 'expenses', 'trips', 'fx_rate_cache', 'group_invitations', 'group_memberships', '`groups`', 'email_verification_tokens', 'login_attempts', 'accounts'] as $table) {
                $pdo->exec('DROP TABLE IF EXISTS ' . $table);
            }
        } catch (Throwable $error) {
            $failures[] = 'Could not clean the MySQL test tables: ' . $error->getMessage();
        }
    }
    unset($statement, $pdo);
    if (is_dir($fixtureDirectory)) {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($fixtureDirectory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($fixtureDirectory);
    }
}

$elapsedSeconds = (hrtime(true) - $startedAt) / 1_000_000_000;
if ($failures !== []) {
    foreach ($failures as $failure) {
        fwrite(STDERR, "FAIL: {$failure}\n");
    }
    fwrite(STDERR, sprintf("%d checks, %d failures (%.3f seconds including setup and cleanup)\n", $checks, count($failures), $elapsedSeconds));
    exit(1);
}

printf("PASS: %d checks (%.3f seconds including setup and cleanup)\n", $checks, $elapsedSeconds);
