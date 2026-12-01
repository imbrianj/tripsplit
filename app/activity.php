<?php
declare(strict_types=1);

function personal_expense_activity(PDO $pdo, int $ownerId): array
{
    $statement = $pdo->prepare('SELECT ea.expense_id AS record_id, ea.action, ea.created_at, a.username AS actor_name, \'Expense\' AS record_type FROM expense_activity ea JOIN accounts a ON a.id = ea.actor_id WHERE ea.owner_id = ? ORDER BY ea.created_at DESC, ea.id DESC');
    $statement->execute([$ownerId]);
    return $statement->fetchAll();
}

function group_activity(PDO $pdo, int $accountId, int $groupId): array
{
    if (!current_group($pdo, $accountId, $groupId)) return [];
    $expenses = $pdo->prepare('SELECT ea.expense_id AS record_id, ea.action, ea.created_at, a.username AS actor_name, \'Expense\' AS record_type FROM expense_activity ea JOIN accounts a ON a.id = ea.actor_id WHERE ea.group_id = ?');
    $expenses->execute([$groupId]);
    $payments = $pdo->prepare('SELECT pa.payment_id AS record_id, pa.action, pa.created_at, a.username AS actor_name, \'Payment\' AS record_type FROM payment_activity pa JOIN accounts a ON a.id = pa.actor_id WHERE pa.group_id = ?');
    $payments->execute([$groupId]);
    $rows = array_merge($expenses->fetchAll(), $payments->fetchAll());
    usort($rows, static fn (array $left, array $right): int => strcmp((string) $right['created_at'], (string) $left['created_at']));
    return $rows;
}

function activity_page(array $account, string $title, array $rows, ?string $backLink = null): string
{
    $items = '';
    foreach ($rows as $row) {
        $items .= '<li>' . escape_html($row['created_at']) . ' · ' . escape_html($row['actor_name']) . ' · '
            . escape_html(ucfirst($row['action'])) . ' · ' . escape_html($row['record_type']) . ' #' . (int) $row['record_id'] . '</li>';
    }
    if ($items === '') $items = '<li>No activity yet.</li>';
    $back = $backLink === null ? '<p><a href="/expenses">Back to expenses</a></p>' : '<p><a href="' . escape_html($backLink) . '">Back to group ledger</a></p>';
    return app_page($title, $account, $back . '<h1>' . escape_html($title) . '</h1><ul class="record-list">' . $items . '</ul>');
}
