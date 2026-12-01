<?php
declare(strict_types=1);

const CURRENCY_PRECISION = [
    'USD' => 2, 'MXN' => 2, 'EUR' => 2, 'GBP' => 2, 'CAD' => 2, 'AUD' => 2,
    'JPY' => 0, 'KWD' => 3,
];

function money_precision(string $currency): int
{
    if (!array_key_exists($currency, CURRENCY_PRECISION)) {
        throw new InvalidArgumentException('Choose a supported currency.');
    }
    return CURRENCY_PRECISION[$currency];
}

function money_parse_amount(string $input, string $currency): int
{
    $precision = money_precision($currency);
    $input = trim($input);
    $pattern = $precision === 0
        ? '/\A([0-9]+)\z/D'
        : '/\A([0-9]+)(?:\.([0-9]{1,' . $precision . '}))?\z/D';
    if (preg_match($pattern, $input, $matches) !== 1) {
        throw new InvalidArgumentException('Enter an amount using the currency’s supported precision.');
    }

    $fraction = $precision === 0 ? '' : str_pad($matches[2] ?? '', $precision, '0');
    $digits = ltrim($matches[1] . $fraction, '0');
    if ($digits === '') {
        throw new InvalidArgumentException('Amount must be greater than zero.');
    }

    $maximum = (string) PHP_INT_MAX;
    if (strlen($digits) > strlen($maximum) || (strlen($digits) === strlen($maximum) && strcmp($digits, $maximum) > 0)) {
        throw new InvalidArgumentException('Amount is too large.');
    }
    return (int) $digits;
}

function money_format_minor(int $minorUnits, string $currency): string
{
    $precision = money_precision($currency);
    if ($minorUnits === PHP_INT_MIN) {
        throw new InvalidArgumentException('Amount is too large to format.');
    }
    $negative = $minorUnits < 0;
    $digits = (string) abs($minorUnits);
    if ($precision === 0) {
        return ($negative ? '-' : '') . $digits;
    }
    $digits = str_pad($digits, $precision + 1, '0', STR_PAD_LEFT);
    return ($negative ? '-' : '')
        . substr($digits, 0, -$precision)
        . '.'
        . substr($digits, -$precision);
}

function money_equal_shares(int $totalMinorUnits, array $participantIds): array
{
    if ($totalMinorUnits <= 0 || $participantIds === []) {
        throw new InvalidArgumentException('A positive amount and at least one participant are required.');
    }
    $participants = [];
    foreach ($participantIds as $participantId) {
        $participants[] = money_account_id($participantId);
    }
    if (count(array_unique($participants)) !== count($participants)) {
        throw new InvalidArgumentException('Each participant can only be selected once.');
    }
    sort($participants, SORT_NUMERIC);

    $base = intdiv($totalMinorUnits, count($participants));
    $remainder = $totalMinorUnits % count($participants);
    $shares = [];
    foreach ($participants as $index => $participantId) {
        $shares[$participantId] = $base + ($index < $remainder ? 1 : 0);
    }
    return $shares;
}

function money_group_balances(array $expenses, array $payments = []): array
{
    $balances = [];
    foreach ($expenses as $expense) {
        $currency = (string) ($expense['currency'] ?? '');
        money_precision($currency);
        $amount = money_positive_integer($expense['amount_minor'] ?? null);
        $payerId = money_account_id($expense['payer_id'] ?? null);
        if (is_array($expense['shares'] ?? null)) {
            $shares = [];
            $shareTotal = 0;
            foreach ($expense['shares'] as $participantId => $share) {
                $participantId = money_account_id($participantId);
                $share = money_positive_integer($share);
                $shareTotal = money_add($shareTotal, $share);
                $shares[$participantId] = $share;
            }
            if ($shareTotal !== $amount || $shares === []) throw new InvalidArgumentException('Expense shares must sum to the expense total.');
        } else {
            $shares = money_equal_shares($amount, is_array($expense['participant_ids'] ?? null) ? $expense['participant_ids'] : []);
        }
        $balances[$currency][$payerId] = money_add($balances[$currency][$payerId] ?? 0, $amount);
        foreach ($shares as $participantId => $share) {
            $balances[$currency][$participantId] = money_add($balances[$currency][$participantId] ?? 0, -$share);
        }
    }

    foreach ($payments as $payment) {
        $currency = (string) ($payment['currency'] ?? '');
        money_precision($currency);
        $amount = money_positive_integer($payment['amount_minor'] ?? null);
        $fromId = money_account_id($payment['from_id'] ?? null);
        $toId = money_account_id($payment['to_id'] ?? null);
        if ($fromId === $toId) {
            throw new InvalidArgumentException('A payment needs two different people.');
        }
        $balances[$currency][$fromId] = money_add($balances[$currency][$fromId] ?? 0, $amount);
        $balances[$currency][$toId] = money_add($balances[$currency][$toId] ?? 0, -$amount);
    }

    foreach ($balances as $currency => &$accountBalances) {
        money_precision((string) $currency);
        ksort($accountBalances, SORT_NUMERIC);
        $total = 0;
        foreach ($accountBalances as $balance) {
            $total = money_add($total, $balance);
        }
        if ($total !== 0) {
            throw new LogicException('Group balances must sum to zero for each currency.');
        }
    }
    unset($accountBalances);
    return $balances;
}

function money_suggest_transfers(array $balances): array
{
    $suggestions = [];
    foreach ($balances as $currency => $accountBalances) {
        money_precision((string) $currency);
        if (!is_array($accountBalances)) {
            throw new InvalidArgumentException('Balances must be grouped by currency and account.');
        }
        ksort($accountBalances, SORT_NUMERIC);
        $debtors = [];
        $creditors = [];
        $total = 0;
        foreach ($accountBalances as $accountId => $balance) {
            if (!is_int($balance)) {
                throw new InvalidArgumentException('Balances must use integer minor units.');
            }
            $accountId = money_account_id($accountId);
            $total = money_add($total, $balance);
            if ($balance < 0) {
                if ($balance === PHP_INT_MIN) {
                    throw new InvalidArgumentException('Balance is too large to settle.');
                }
                $debtors[] = ['id' => $accountId, 'amount' => -$balance];
            } elseif ($balance > 0) {
                $creditors[] = ['id' => $accountId, 'amount' => $balance];
            }
        }
        if ($total !== 0) {
            throw new InvalidArgumentException('Balances must sum to zero within each currency.');
        }

        $debtorIndex = 0;
        $creditorIndex = 0;
        while (isset($debtors[$debtorIndex], $creditors[$creditorIndex])) {
            $amount = min($debtors[$debtorIndex]['amount'], $creditors[$creditorIndex]['amount']);
            $suggestions[] = [
                'currency' => (string) $currency,
                'from_id' => $debtors[$debtorIndex]['id'],
                'to_id' => $creditors[$creditorIndex]['id'],
                'amount_minor' => $amount,
            ];
            $debtors[$debtorIndex]['amount'] -= $amount;
            $creditors[$creditorIndex]['amount'] -= $amount;
            if ($debtors[$debtorIndex]['amount'] === 0) {
                ++$debtorIndex;
            }
            if ($creditors[$creditorIndex]['amount'] === 0) {
                ++$creditorIndex;
            }
        }
    }
    return $suggestions;
}

function money_account_id(mixed $value): int
{
    $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($id === false) {
        throw new InvalidArgumentException('Account identifiers must be positive integers.');
    }
    return $id;
}

function money_positive_integer(mixed $value): int
{
    if (!is_int($value) || $value <= 0) {
        throw new InvalidArgumentException('Amounts must be positive integer minor units.');
    }
    return $value;
}

function money_add(int $left, int $right): int
{
    if (($right > 0 && $left > PHP_INT_MAX - $right)
        || ($right < 0 && $left < PHP_INT_MIN - $right)) {
        throw new InvalidArgumentException('Balance exceeds the supported integer range.');
    }
    return $left + $right;
}
