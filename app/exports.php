<?php
declare(strict_types=1);

function expense_csv(array $rows, bool $groupScope): string
{
    $columns = ['date', 'description', 'amount', 'currency'];
    if ($groupScope) $columns[] = 'payer';
    $columns[] = 'card_charge_amount';
    $columns[] = 'card_charge_currency';
    $lines = [csv_line($columns)];
    foreach ($rows as $row) {
        $values = [
            (string) $row['purchase_date'],
            (string) $row['description'],
            money_format_minor((int) $row['amount_minor'], (string) $row['currency']),
            (string) $row['currency'],
        ];
        if ($groupScope) $values[] = (string) ($row['payer_name'] ?? '');
        $values[] = $row['card_charge_minor'] === null ? '' : money_format_minor((int) $row['card_charge_minor'], (string) $row['card_charge_currency']);
        $values[] = (string) ($row['card_charge_currency'] ?? '');
        $lines[] = csv_line($values);
    }
    return implode("\r\n", $lines) . "\r\n";
}

function csv_line(array $values): string
{
    return implode(',', array_map(static function (mixed $value): string {
        $text = (string) $value;
        if (preg_match('/\A[\s\x00-\x1F]*[=+\-@]/u', $text) === 1) $text = "'" . $text;
        return '"' . str_replace('"', '""', $text) . '"';
    }, $values));
}
