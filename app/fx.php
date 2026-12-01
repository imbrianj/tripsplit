<?php
declare(strict_types=1);

const FX_PROVIDER_NAME = 'Frankfurter';
const FX_API_ROOT = 'https://api.frankfurter.dev/v2/rates';

function fx_rate_decimal(mixed $rate): string
{
    if (!is_string($rate) && !is_int($rate) && !is_float($rate)) throw new InvalidArgumentException('Invalid reference rate.');
    $rate = trim((string) $rate);
    if (preg_match('/\A([0-9]{1,12})(?:\.([0-9]{1,12}))?\z/', $rate, $matches) !== 1) throw new InvalidArgumentException('Invalid reference rate.');
    $digits = ltrim($matches[1] . ($matches[2] ?? ''), '0');
    if ($digits === '') throw new InvalidArgumentException('Reference rate must be greater than zero.');
    return $matches[1] . (isset($matches[2]) ? '.' . rtrim($matches[2], '0') : '');
}

function fx_expand_json_decimal(string $number): string
{
    if (preg_match('/\A([0-9]+)(?:\.([0-9]+))?(?:[eE]([+-]?[0-9]+))?\z/', $number, $matches) !== 1) throw new InvalidArgumentException('Invalid reference rate.');
    $whole = $matches[1];
    $fraction = $matches[2] ?? '';
    $digits = $whole . $fraction;
    $point = strlen($whole) + (int) ($matches[3] ?? 0);
    if ($point <= 0) return '0.' . str_repeat('0', -$point) . $digits;
    if ($point >= strlen($digits)) return $digits . str_repeat('0', $point - strlen($digits));
    return substr($digits, 0, $point) . '.' . substr($digits, $point);
}

function fx_rate_from_payload(string $payload, string $base, string $quote, string $date): string
{
    if (preg_match_all('/\{[^{}]*\}/s', $payload, $objects) !== false) {
        foreach ($objects[0] as $object) {
            $row = json_decode($object, true);
            if (!is_array($row) || ($row['base'] ?? null) !== $base || ($row['quote'] ?? null) !== $quote || ($row['date'] ?? null) !== $date) continue;
            if (preg_match('/"rate"\s*:\s*([0-9]+(?:\.[0-9]+)?(?:[eE][+-]?[0-9]+)?)/', $object, $rateMatch) !== 1) break;
            return fx_rate_decimal(fx_expand_json_decimal($rateMatch[1]));
        }
    }
    throw new RuntimeException('Reference-rate response did not contain a decimal quote.');
}

function fx_multiply_digits(string $left, string $right): string
{
    $left = ltrim($left, '0') ?: '0';
    $right = ltrim($right, '0') ?: '0';
    if ($left === '0' || $right === '0') return '0';
    $digits = array_fill(0, strlen($left) + strlen($right), 0);
    for ($i = strlen($left) - 1; $i >= 0; --$i) {
        for ($j = strlen($right) - 1; $j >= 0; --$j) {
            $position = $i + $j + 1;
            $value = $digits[$position] + ((int) $left[$i]) * ((int) $right[$j]);
            $digits[$position] = $value % 10;
            $digits[$position - 1] += intdiv($value, 10);
        }
    }
    for ($i = count($digits) - 1; $i > 0; --$i) {
        if ($digits[$i] >= 10) {
            $digits[$i - 1] += intdiv($digits[$i], 10);
            $digits[$i] %= 10;
        }
    }
    return ltrim(implode('', $digits), '0') ?: '0';
}

function fx_increment_digits(string $digits): string
{
    for ($i = strlen($digits) - 1; $i >= 0; --$i) {
        if ($digits[$i] !== '9') {
            $digits[$i] = (string) ((int) $digits[$i] + 1);
            return $digits;
        }
        $digits[$i] = '0';
    }
    return '1' . $digits;
}

function fx_convert_minor(int $sourceMinor, string $sourceCurrency, string $targetCurrency, string $rateDecimal): int
{
    if ($sourceMinor < 0) throw new InvalidArgumentException('Converted totals must be nonnegative.');
    $sourcePrecision = money_precision($sourceCurrency);
    $targetPrecision = money_precision($targetCurrency);
    $rate = fx_rate_decimal($rateDecimal);
    [$whole, $fraction] = array_pad(explode('.', $rate, 2), 2, '');
    $numerator = ltrim($whole . $fraction, '0') ?: '0';
    $product = fx_multiply_digits((string) $sourceMinor, $numerator) . str_repeat('0', $targetPrecision);
    $scale = strlen($fraction) + $sourcePrecision;
    if ($scale === 0) {
        $rounded = $product;
    } else {
        $padded = str_pad($product, $scale + 1, '0', STR_PAD_LEFT);
        $cut = strlen($padded) - $scale;
        $rounded = substr($padded, 0, $cut);
        $discarded = substr($padded, $cut);
        if ($discarded !== '' && $discarded[0] >= '5') $rounded = fx_increment_digits($rounded);
    }
    $rounded = ltrim($rounded, '0') ?: '0';
    $maximum = (string) PHP_INT_MAX;
    if (strlen($rounded) > strlen($maximum) || (strlen($rounded) === strlen($maximum) && strcmp($rounded, $maximum) > 0)) {
        throw new InvalidArgumentException('Converted total exceeds the supported integer range.');
    }
    return (int) $rounded;
}

function fx_fetch_payload(array $config, string $url, float $timeoutSeconds = 5.0): string
{
    $timeoutSeconds = max(0.05, min(5.0, $timeoutSeconds));
    if (isset($config['fx_fetcher']) && is_callable($config['fx_fetcher'])) {
        $body = ($config['fx_fetcher'])($url, $timeoutSeconds);
        if (!is_string($body)) throw new RuntimeException('Reference-rate service is unavailable.');
        return $body;
    }
    if (function_exists('curl_init')) {
        $curl = curl_init($url);
        curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT_MS => (int) ceil($timeoutSeconds * 1000), CURLOPT_CONNECTTIMEOUT_MS => (int) ceil(min(3.0, $timeoutSeconds) * 1000), CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS]);
        $body = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        curl_close($curl);
        if (!is_string($body) || $status !== 200) throw new RuntimeException('Reference-rate service is unavailable.');
        return $body;
    }
    $context = stream_context_create(['http' => ['timeout' => $timeoutSeconds, 'ignore_errors' => true, 'follow_location' => 0]]);
    $body = @file_get_contents($url, false, $context);
    if (!is_string($body) || !isset($http_response_header[0]) || !str_contains($http_response_header[0], ' 200 ')) throw new RuntimeException('Reference-rate service is unavailable.');
    return $body;
}

function fx_latest_rate(PDO $pdo, array $config, string $base, string $quote, ?float $deadline = null): ?array
{
    $cached = null;
    try {
        $remaining = $deadline === null ? 5.0 : $deadline - microtime(true);
        if ($remaining <= 0) throw new RuntimeException('Reference-rate summary time budget expired.');
        $url = FX_API_ROOT . '?' . http_build_query(['base' => $base, 'quotes' => $quote]);
        $body = fx_fetch_payload($config, $url, $remaining);
        $payload = json_decode($body, true, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        if (!is_array($payload)) throw new RuntimeException('Invalid reference-rate response.');
        foreach ($payload as $row) {
            if (!is_array($row) || ($row['base'] ?? null) !== $base || ($row['quote'] ?? null) !== $quote) continue;
            $date = is_string($row['date'] ?? null) ? $row['date'] : '';
            $dateObject = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
            if (!$dateObject || $dateObject->format('Y-m-d') !== $date) continue;
            $rate = fx_rate_from_payload($body, $base, $quote, $date);
            $statement = $pdo->prepare('SELECT effective_date FROM fx_rate_cache WHERE base_currency = ? AND quote_currency = ?');
            $statement->execute([$base, $quote]);
            $existingDate = $statement->fetchColumn();
            $statement->closeCursor();
            if ($existingDate === false || $date >= (string) $existingDate) {
                if ($existingDate === false) {
                    $statement = $pdo->prepare('INSERT INTO fx_rate_cache (base_currency, quote_currency, effective_date, rate_decimal) VALUES (?, ?, ?, ?)');
                    $statement->execute([$base, $quote, $date, $rate]);
                } else {
                    $statement = $pdo->prepare('UPDATE fx_rate_cache SET effective_date = ?, rate_decimal = ?, fetched_at = CURRENT_TIMESTAMP WHERE base_currency = ? AND quote_currency = ?');
                    $statement->execute([$date, $rate, $base, $quote]);
                }
            }
            return ['rate' => $rate, 'date' => $date, 'cached' => false];
        }
    } catch (Throwable) {
        // A saved daily quote is useful when the provider is unavailable.
    }
    $statement = $pdo->prepare('SELECT rate_decimal, effective_date FROM fx_rate_cache WHERE base_currency = ? AND quote_currency = ? ORDER BY effective_date DESC LIMIT 1');
    $statement->execute([$base, $quote]);
    $row = $statement->fetch();
    if ($row) $cached = ['rate' => (string) $row['rate_decimal'], 'date' => (string) $row['effective_date'], 'cached' => true];
    return $cached;
}

function fx_summary(PDO $pdo, array $config, array $expenses, string $targetCurrency): array
{
    try { money_precision($targetCurrency); }
    catch (InvalidArgumentException) { return ['status' => 'invalid']; }
    $totals = [];
    foreach ($expenses as $expense) {
        $currency = (string) $expense['currency'];
        $totals[$currency] = money_add($totals[$currency] ?? 0, (int) $expense['amount_minor']);
    }
    if ($totals === []) return ['status' => 'empty', 'currency' => $targetCurrency];
    $converted = 0;
    $dates = [];
    $usedCache = false;
    $deadline = microtime(true) + 3.0;
    try {
        foreach ($totals as $sourceCurrency => $minor) {
            if ($sourceCurrency === $targetCurrency) {
                $converted = money_add($converted, $minor);
                continue;
            }
            $rate = fx_latest_rate($pdo, $config, $sourceCurrency, $targetCurrency, $deadline);
            if ($rate === null) return ['status' => 'unavailable', 'currency' => $targetCurrency];
            $converted = money_add($converted, fx_convert_minor($minor, $sourceCurrency, $targetCurrency, $rate['rate']));
            $dates[] = $rate['date'];
            $usedCache = $usedCache || $rate['cached'];
        }
    } catch (Throwable) {
        return ['status' => 'unavailable', 'currency' => $targetCurrency];
    }
    $dates = array_values(array_unique($dates));
    return ['status' => 'ok', 'currency' => $targetCurrency, 'amount_minor' => $converted, 'provider' => FX_PROVIDER_NAME, 'dates' => $dates, 'cached' => $usedCache];
}
