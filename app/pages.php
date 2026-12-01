<?php
declare(strict_types=1);

function conversion_summary_row(?array $conversion): string
{
    if ($conversion === null) return '';
    if (($conversion['status'] ?? '') === 'unavailable') return '<li>Converted total unavailable; native-currency totals are shown.</li>';
    if (($conversion['status'] ?? '') !== 'ok') return '';
    $currency = (string) $conversion['currency'];
    $amount = money_format_minor((int) $conversion['amount_minor'], $currency);
    $dates = $conversion['dates'] ?? [];
    if ($dates === []) return '<li>Converted total ' . escape_html($currency) . ' ' . escape_html($amount) . ' · all expenses are already in this currency.</li>';
    $source = ($conversion['cached'] ?? false) ? 'Cached ' : '';
    $rateNote = $source . escape_html((string) $conversion['provider']) . ' reference rates · effective ' . escape_html(implode(', ', $dates));
    return '<li>Converted total ' . escape_html($currency) . ' ' . escape_html($amount) . ' · ' . $rateNote . '</li>';
}

function app_page(string $title, array $account, string $content): string
{
    $safeTitle = escape_html($title);
    $safeUsername = escape_html($account['username']);
    $token = escape_html(csrf_token());
    return <<<HTML
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{$safeTitle} · TripSplit</title>
    <link rel="stylesheet" href="/styles.css">
    <script src="/app.js" defer></script>
</head>
<body>
    <header class="site-header">
        <a class="site-brand" href="/">TripSplit</a>
        <nav aria-label="Main navigation" class="site-navigation">
            <a href="/expenses">Expenses</a>
            <a href="/groups">Groups</a>
            <a href="/trips">Trips</a>
        </nav>
        <div class="account-controls">
            <span>Signed in as {$safeUsername}</span>
            <form method="post" action="/logout">
                <input type="hidden" name="csrf_token" value="{$token}">
                <button type="submit">Sign out</button>
            </form>
        </div>
    </header>
    <main class="page-content">
        {$content}
    </main>
    <p id="network-status" class="network-status" role="status" aria-live="polite" hidden></p>
</body>
</html>
HTML;
}

function groups_page(array $account, array $groups, ?string $error = null): string
{
    $notice = $error === null ? '' : '<p class="form-error" role="alert">' . escape_html($error) . '</p>';
    $items = '';
    foreach ($groups as $group) {
        $name = escape_html($group['name']);
        $owner = escape_html($group['owner_name']);
        $id = (int) $group['id'];
        $items .= '<li><a href="/groups/' . $id . '/members">' . $name . '</a> · <a href="/groups/' . $id . '/expenses">Shared expenses</a> <span class="quiet-text">Owner: ' . $owner . '</span></li>';
    }
    if ($items === '') {
        $items = '<li>You are not in a group yet.</li>';
    }
    $token = escape_html(csrf_token());
    $content = <<<HTML
<h1>Your groups</h1>
{$notice}
<section class="content-section" aria-labelledby="group-list-heading">
    <h2 id="group-list-heading">Groups you can access</h2>
    <ul class="record-list">{$items}</ul>
</section>
<section class="content-section" aria-labelledby="create-group-heading">
    <h2 id="create-group-heading">Create a group</h2>
    <form method="post" action="/groups" class="stacked-form">
        <input type="hidden" name="csrf_token" value="{$token}">
        <label for="group-name">Group name</label>
        <input id="group-name" name="name" maxlength="120" required>
        <button type="submit">Create group</button>
    </form>
</section>
HTML;
    return app_page('Groups', $account, $content);
}

function group_expenses_page(array $account, array $group, array $rows, array $members, array $trips, ?string $error = null, array $settlement = [], array $payments = [], array $paymentMembers = [], ?array $values = null, array $filters = [], ?array $conversion = null): string
{
    $groupId = (int) $group['id'];
    $notice = $error === null ? '' : '<p class="form-error" role="alert">' . escape_html($error) . '</p>';
    $items = '';
    foreach ($rows as $row) {
        $participants = implode(', ', array_map(static fn ($p) => escape_html($p['username']), $row['participants']));
        $items .= '<li><a href="/group-expenses/' . (int) $row['id'] . '">' . escape_html($row['description']) . '</a> · <a href="/group-expenses/' . (int) $row['id'] . '/repeat">Repeat</a> · '
            . escape_html($row['purchase_date']) . ' · ' . escape_html(money_format_minor((int) $row['amount_minor'], $row['currency'])) . ' ' . escape_html($row['currency'])
            . ' · paid by ' . escape_html($row['payer_name']) . ' · split with ' . $participants
            . ($row['trip_name'] ? ' · <a href="/trips/' . (int) $row['trip_id'] . '">' . escape_html($row['trip_name']) . '</a>' : ' · No trip') . '</li>';
    }
    if ($items === '') $items = '<li>No shared expenses yet.</li>';
    $totals = [];
    $paid = [];
    $allocated = [];
    $accountNames = [];
    foreach ($rows as $row) {
        $currency = (string) $row['currency'];
        $accountNames[(int) $row['payer_id']] = $row['payer_name'];
        $paid[$currency][(int) $row['payer_id']] = money_add($paid[$currency][(int) $row['payer_id']] ?? 0, (int) $row['amount_minor']);
        $totals[$currency] = money_add($totals[$currency] ?? 0, (int) $row['amount_minor']);
        foreach ($row['participants'] as $participant) {
            $accountNames[(int) $participant['account_id']] = $participant['username'];
            $allocated[$currency][(int) $participant['account_id']] = money_add($allocated[$currency][(int) $participant['account_id']] ?? 0, (int) $participant['share_minor']);
        }
    }
    $summaryRows = '';
    foreach ($totals as $currency => $total) $summaryRows .= '<li>Group spending ' . escape_html($currency) . ' ' . escape_html(money_format_minor($total, $currency)) . '</li>';
    $summaryRows .= conversion_summary_row($conversion);
    foreach (array_unique(array_merge(array_keys($paid), array_keys($allocated))) as $currency) {
        foreach (array_unique(array_merge(array_keys($paid[$currency] ?? []), array_keys($allocated[$currency] ?? []))) as $memberId) {
            $name = escape_html($accountNames[$memberId] ?? 'Former member');
            $paidValue = money_format_minor((int) ($paid[$currency][$memberId] ?? 0), $currency);
            $allocatedValue = money_format_minor((int) ($allocated[$currency][$memberId] ?? 0), $currency);
            $summaryRows .= '<li>' . $name . ' · paid ' . escape_html($currency) . ' ' . escape_html($paidValue) . ' · allocated ' . escape_html($currency) . ' ' . escape_html($allocatedValue) . '</li>';
        }
    }
    if ($summaryRows === '') $summaryRows = '<li>No spending in this view.</li>';
    $fromFilter = escape_html((string) ($filters['from'] ?? ''));
    $toFilter = escape_html((string) ($filters['to'] ?? ''));
    $currencyFilter = currency_options((string) ($filters['currency'] ?? ''), false);
    $conversionCurrencies = currency_options((string) ($filters['convert_to'] ?? ''), false);
    $filterAction = '/groups/' . $groupId . '/expenses';
    $exportQuery = http_build_query(array_filter($filters, static fn (mixed $value): bool => $value !== ''));
    $exportUrl = '/groups/' . $groupId . '/expenses.csv' . ($exportQuery === '' ? '' : '?' . $exportQuery);
    $balanceRows = '';
    foreach (($settlement['balances'] ?? []) as $currency => $balances) {
        foreach ($balances as $memberId => $minor) {
            $name = escape_html((string) ($settlement['names'][$memberId] ?? 'Former member'));
            $balanceRows .= '<li>' . $name . ': ' . escape_html($currency) . ' ' . escape_html(money_format_minor((int) $minor, (string) $currency)) . '</li>';
        }
    }
    if ($balanceRows === '') $balanceRows = '<li>No balances yet.</li>';
    $suggestions = '';
    foreach (($settlement['suggestions'] ?? []) as $suggestion) {
        $from = escape_html((string) ($settlement['names'][$suggestion['from_id']] ?? 'Former member'));
        $to = escape_html((string) ($settlement['names'][$suggestion['to_id']] ?? 'Former member'));
        $suggestions .= '<li>' . $from . ' pays ' . $to . ' ' . escape_html($suggestion['currency']) . ' ' . escape_html(money_format_minor((int) $suggestion['amount_minor'], $suggestion['currency'])) . '</li>';
    }
    if ($suggestions === '') $suggestions = '<li>Nothing to settle.</li>';
    $paymentRows = '';
    foreach ($payments as $payment) {
        $status = $payment['acknowledged_at'] === null ? 'Awaiting recipient acknowledgement' : 'Acknowledged';
        $paymentRows .= '<li><a href="/payments/' . (int) $payment['id'] . '">' . escape_html($payment['from_name']) . ' paid ' . escape_html($payment['to_name']) . ' ' . escape_html($payment['currency']) . ' ' . escape_html(money_format_minor((int) $payment['amount_minor'], $payment['currency'])) . '</a> · ' . $status . '</li>';
    }
    if ($paymentRows === '') $paymentRows = '<li>No payments recorded.</li>';
    $token = escape_html(csrf_token());
    $draftWarning = is_string($values['draft_warning'] ?? null) ? '<p class="quiet-text">' . escape_html($values['draft_warning']) . '</p>' : '';
    $values = array_merge(expense_form_values($values), [
        'payer_id' => is_string($values['payer_id'] ?? null) ? $values['payer_id'] : '',
        'participants' => is_array($values['participants'] ?? null) ? $values['participants'] : [],
    ]);
    $payerOptions = '';
    $participantOptions = '';
    foreach ($members as $member) {
        $id = (int) $member['account_id'];
        $username = escape_html($member['username']);
        $payerOptions .= '<option value="' . $id . '"' . ((string) $id === $values['payer_id'] ? ' selected' : '') . '>' . $username . '</option>';
        $participantOptions .= '<label class="choice-label"><input type="checkbox" name="participants[]" value="' . $id . '"' . (in_array((string) $id, array_map('strval', $values['participants']), true) ? ' checked' : '') . '> ' . $username . '</label>';
        $shareValue = escape_html((string) ($values['shares'][$id] ?? ''));
        $participantOptions .= '<label for="group-share-' . $id . '">' . $username . ' share <span class="quiet-text">Custom split only</span></label><input id="group-share-' . $id . '" name="shares[' . $id . ']" inputmode="decimal" value="' . $shareValue . '">';
    }
    $paymentOptions = '';
    foreach ($paymentMembers === [] ? $members : $paymentMembers as $member) {
        $name = escape_html($member['username']) . (($member['removed_at'] ?? null) === null ? '' : ' (former member)');
        $paymentOptions .= '<option value="' . (int) $member['account_id'] . '">' . $name . '</option>';
    }
    $tripOptions = '<option value="">No trip</option>';
    foreach ($trips as $trip) $tripOptions .= '<option value="' . (int) $trip['id'] . '"' . ((string) $trip['id'] === $values['trip_id'] ? ' selected' : '') . '>' . escape_html($trip['name']) . '</option>';
    $guestLink = (int) $group['owner_id'] === (int) $account['id'] ? ' · <a href="/groups/' . $groupId . '/guest-link">Guest settlement link</a>' : '';
    $content = '<p><a href="/groups">All groups</a> · <a href="/groups/' . $groupId . '/activity">Activity history</a> · <a href="' . escape_html($exportUrl) . '">Export CSV</a>' . $guestLink . '</p><h1>' . escape_html($group['name']) . ' · Shared expenses</h1>' . $notice
        . '<form method="get" action="' . $filterAction . '" class="filter-form"><label for="group-filter-from">From</label><input id="group-filter-from" type="date" name="from" value="' . $fromFilter . '"><label for="group-filter-to">Through</label><input id="group-filter-to" type="date" name="to" value="' . $toFilter . '"><label for="group-filter-currency">Currency</label><select id="group-filter-currency" name="currency"><option value="">All currencies</option>' . $currencyFilter . '</select><label for="group-convert-to">Convert totals to</label><select id="group-convert-to" name="convert_to"><option value="">Native totals only</option>' . $conversionCurrencies . '</select><button type="submit">Filter</button><a href="' . $filterAction . '">Clear</a></form>'
        . '<section class="content-section"><h2>Ledger</h2><ul class="record-list">' . $items . '</ul></section>'
        . '<section class="content-section"><h2>Spending summary</h2><ul class="record-list">' . $summaryRows . '</ul></section>'
        . '<section class="content-section"><h2>Group balances</h2><ul class="record-list">' . $balanceRows . '</ul><h3>Suggested repayments</h3><ul class="record-list">' . $suggestions . '</ul></section>'
        . '<section class="content-section"><h2>Recorded payments</h2><ul class="record-list">' . $paymentRows . '</ul><form method="post" action="/groups/' . $groupId . '/payments" class="stacked-form"><input type="hidden" name="csrf_token" value="' . $token . '">'
        . '<label for="payment-from">Paid by</label><select id="payment-from" name="from_id">' . $paymentOptions . '</select><label for="payment-to">Paid to</label><select id="payment-to" name="to_id">' . $paymentOptions . '</select>'
        . '<label for="payment-amount">Amount</label><input id="payment-amount" name="amount" inputmode="decimal" required><label for="payment-currency">Currency</label><select id="payment-currency" name="currency">' . currency_options('USD') . '</select><label for="payment-notes">Notes <span class="quiet-text">Optional</span></label><textarea id="payment-notes" name="notes"></textarea><button type="submit">Record payment</button></form></section>'
        . '<section class="content-section"><h2>Add an expense</h2>' . $draftWarning . '<form method="post" action="/groups/' . $groupId . '/expenses" class="stacked-form">'
        . '<input type="hidden" name="csrf_token" value="' . $token . '"><label for="group-exp-description">Description</label><input id="group-exp-description" name="description" maxlength="255" value="' . escape_html($values['description']) . '" required>'
        . '<label for="group-exp-date">Purchase date</label><input id="group-exp-date" name="purchase_date" type="date" value="' . escape_html($values['purchase_date']) . '" required>'
        . '<label for="group-exp-time">Local purchase time <span class="quiet-text">Optional</span></label><input id="group-exp-time" name="purchase_time" type="time" value="' . escape_html($values['purchase_time']) . '">'
        . '<label for="group-exp-timezone">Purchase timezone <span class="quiet-text">Required with a time</span></label><select id="group-exp-timezone" name="purchase_timezone"><option value="">Choose a timezone</option>' . timezone_options($values['purchase_timezone']) . '</select>'
        . '<label for="group-exp-amount">Amount</label><input id="group-exp-amount" name="amount" inputmode="decimal" value="' . escape_html($values['amount']) . '" required>'
        . '<label for="group-exp-currency">Currency</label><select id="group-exp-currency" name="currency">' . currency_options($values['currency']) . '</select>'
        . '<label for="group-exp-payer">Paid by</label><select id="group-exp-payer" name="payer_id">' . $payerOptions . '</select>'
        . '<fieldset><legend>Expense participants</legend>' . $participantOptions . '</fieldset>'
        . '<fieldset><legend>Split method</legend><label class="choice-label"><input type="radio" name="split_type" value="equal"' . ($values['split_type'] === 'equal' ? ' checked' : '') . '> Split equally</label><label class="choice-label"><input type="radio" name="split_type" value="custom"' . ($values['split_type'] === 'custom' ? ' checked' : '') . '> Enter custom shares</label><p class="quiet-text">Custom shares use this expense currency and must add up exactly to the total.</p></fieldset>'
        . '<label for="group-exp-trip">Trip <span class="quiet-text">Optional</span></label><select id="group-exp-trip" name="trip_id">' . $tripOptions . '</select>'
        . '<label for="group-exp-notes">Notes <span class="quiet-text">Optional</span></label><textarea id="group-exp-notes" name="notes">' . escape_html($values['notes']) . '</textarea>'
        . '<label for="group-exp-card-amount">Card charge amount <span class="quiet-text">Optional</span></label><input id="group-exp-card-amount" name="card_charge_amount" inputmode="decimal" value="' . escape_html($values['card_charge_amount']) . '">'
        . '<label for="group-exp-card-currency">Card charge currency</label><select id="group-exp-card-currency" name="card_charge_currency"><option value="">—</option>' . currency_options($values['card_charge_currency']) . '</select>'
        . '<button type="submit">Save expense</button></form></section>';
    return app_page('Shared expenses', $account, $content);
}

function group_expense_edit_page(array $account, array $expense, array $members, array $trips = [], ?string $error = null, ?array $submitted = null): string
{
    $token = escape_html(csrf_token());
    $id = (int) $expense['id'];
    $groupId = (int) $expense['group_id'];
    $values = $submitted === null ? expense_form_values_from_record($expense) : array_merge(expense_form_values_from_record($expense), expense_form_values($submitted));
    if ($submitted !== null) {
        $values = array_merge($values, [
            'description' => is_string($submitted['description'] ?? null) ? $submitted['description'] : '',
            'purchase_date' => is_string($submitted['purchase_date'] ?? null) ? $submitted['purchase_date'] : '',
            'amount' => is_string($submitted['amount'] ?? null) ? $submitted['amount'] : '',
            'currency' => is_string($submitted['currency'] ?? null) ? $submitted['currency'] : 'USD',
            'trip_id' => is_string($submitted['trip_id'] ?? null) ? $submitted['trip_id'] : '',
            'notes' => is_string($submitted['notes'] ?? null) ? $submitted['notes'] : '',
            'card_charge_amount' => is_string($submitted['card_charge_amount'] ?? null) ? $submitted['card_charge_amount'] : '',
            'card_charge_currency' => is_string($submitted['card_charge_currency'] ?? null) ? $submitted['card_charge_currency'] : '',
        ]);
    }
    $notice = $error === null ? '' : '<p class="form-error" role="alert">' . escape_html($error) . '</p>';
    $payerOptions = '';
    $checks = '';
    $selected = array_map(static fn ($p) => (int) $p['account_id'], $expense['participants']);
    $currentMemberIds = [];
    foreach ($members as $member) {
        $memberId = (int) $member['account_id'];
        $currentMemberIds[] = $memberId;
        $name = escape_html($member['username']);
        $selectedPayer = $submitted !== null ? (int) ($submitted['payer_id'] ?? 0) : (int) $expense['payer_id'];
        $payerOptions .= '<option value="' . $memberId . '"' . ($memberId === $selectedPayer ? ' selected' : '') . '>' . $name . '</option>';
        $postedParticipants = $submitted['participants'] ?? $selected;
        $checks .= '<label class="choice-label"><input type="checkbox" name="participants[]" value="' . $memberId . '"' . (in_array((string) $memberId, array_map('strval', (array) $postedParticipants), true) ? ' checked' : '') . '> ' . $name . '</label>';
        $shareValue = escape_html((string) ($values['shares'][$memberId] ?? ''));
        $checks .= '<label for="edit-share-' . $memberId . '">' . $name . ' share <span class="quiet-text">Custom split only</span></label><input id="edit-share-' . $memberId . '" name="shares[' . $memberId . ']" inputmode="decimal" value="' . $shareValue . '">';
    }
    foreach ($expense['participants'] as $participant) {
        $formerId = (int) $participant['account_id'];
        if (!in_array($formerId, $currentMemberIds, true)) {
            $formerShare = escape_html(money_format_minor((int) $participant['share_minor'], (string) $expense['currency']));
            $checks .= '<input type="hidden" name="participants[]" value="' . $formerId . '"><input type="hidden" name="shares[' . $formerId . ']" value="' . $formerShare . '"><span class="quiet-text">' . escape_html($participant['username']) . ' (former member, retained)</span>';
        }
    }
    $tripOptions = '<option value="">No trip</option>';
    foreach ($trips as $trip) $tripOptions .= '<option value="' . (int) $trip['id'] . '"' . ((string) $trip['id'] === $values['trip_id'] ? ' selected' : '') . '>' . escape_html($trip['name']) . '</option>';
    $content = '<p><a href="/groups/' . $groupId . '/expenses">Back to shared expenses</a> · <a href="/group-expenses/' . $id . '/repeat">Repeat</a></p><h1>Edit ' . escape_html($expense['description']) . '</h1>' . $notice
        . '<form method="post" action="/group-expenses/' . $id . '" class="stacked-form"><input type="hidden" name="csrf_token" value="' . $token . '"><input type="hidden" name="revision" value="' . (int) $expense['revision'] . '">'
        . '<label for="edit-description">Description</label><input id="edit-description" name="description" maxlength="255" value="' . escape_html($values['description']) . '" required>'
        . '<label for="edit-date">Purchase date</label><input id="edit-date" name="purchase_date" type="date" value="' . escape_html($values['purchase_date']) . '" required>'
        . '<label for="edit-time">Local purchase time</label><input id="edit-time" name="purchase_time" type="time" value="' . escape_html($values['purchase_time']) . '"><label for="edit-timezone">Purchase timezone</label><select id="edit-timezone" name="purchase_timezone"><option value="">Choose a timezone</option>' . timezone_options($values['purchase_timezone']) . '</select>'
        . '<label for="edit-amount">Amount</label><input id="edit-amount" name="amount" value="' . escape_html($values['amount']) . '" required><label for="edit-currency">Currency</label><select id="edit-currency" name="currency">' . currency_options($values['currency']) . '</select>'
        . '<label for="edit-payer">Paid by</label><select id="edit-payer" name="payer_id">' . $payerOptions . '</select><fieldset><legend>Expense participants</legend>' . $checks . '</fieldset><fieldset><legend>Split method</legend><label class="choice-label"><input type="radio" name="split_type" value="equal"' . ($values['split_type'] === 'equal' ? ' checked' : '') . '> Split equally</label><label class="choice-label"><input type="radio" name="split_type" value="custom"' . ($values['split_type'] === 'custom' ? ' checked' : '') . '> Enter custom shares</label><p class="quiet-text">Custom shares use this expense currency and must add up exactly to the total.</p></fieldset><label for="edit-trip">Trip</label><select id="edit-trip" name="trip_id">' . $tripOptions . '</select>'
        . '<label for="edit-notes">Notes</label><textarea id="edit-notes" name="notes">' . escape_html($values['notes']) . '</textarea><label for="edit-card-amount">Card charge amount</label><input id="edit-card-amount" name="card_charge_amount" value="' . escape_html($values['card_charge_amount']) . '"><label for="edit-card-currency">Card charge currency</label><select id="edit-card-currency" name="card_charge_currency"><option value="">—</option>' . currency_options($values['card_charge_currency']) . '</select><button type="submit">Save changes</button></form>'
        . '<form method="post" action="/group-expenses/' . $id . '"><input type="hidden" name="csrf_token" value="' . $token . '"><input type="hidden" name="revision" value="' . (int) $expense['revision'] . '"><input type="hidden" name="action" value="delete"><button type="submit">Delete expense</button></form>';
    return app_page('Edit shared expense', $account, $content);
}

function group_payment_edit_page(array $account, array $payment, array $members, bool $canEdit, ?string $error = null, ?array $submitted = null): string
{
    $token = escape_html(csrf_token());
    $id = (int) $payment['id'];
    $fromOptions = '';
    $toOptions = '';
    foreach ($members as $member) {
        $memberId = (int) $member['account_id'];
        $name = escape_html($member['username']);
        $selectedFrom = $submitted !== null ? (int) ($submitted['from_id'] ?? 0) : (int) $payment['from_id'];
        $selectedTo = $submitted !== null ? (int) ($submitted['to_id'] ?? 0) : (int) $payment['to_id'];
        $fromOptions .= '<option value="' . $memberId . '"' . ($memberId === $selectedFrom ? ' selected' : '') . '>' . $name . '</option>';
        $toOptions .= '<option value="' . $memberId . '"' . ($memberId === $selectedTo ? ' selected' : '') . '>' . $name . '</option>';
    }
    $notice = $error === null ? '' : '<p class="form-error" role="alert">' . escape_html($error) . '</p>';
    if ($error !== null) $notice .= '<p class="quiet-text">Currently saved: ' . escape_html($payment['currency']) . ' ' . escape_html(money_format_minor((int) $payment['amount_minor'], $payment['currency'])) . ' · ' . escape_html($payment['from_name']) . ' paid ' . escape_html($payment['to_name']) . '</p>';
    $revision = (int) $payment['revision'];
    $amountValue = $submitted !== null && is_string($submitted['amount'] ?? null) ? $submitted['amount'] : money_format_minor((int) $payment['amount_minor'], $payment['currency']);
    $currencyValue = $submitted !== null && is_string($submitted['currency'] ?? null) ? $submitted['currency'] : $payment['currency'];
    $notesValue = $submitted !== null && is_string($submitted['notes'] ?? null) ? $submitted['notes'] : (string) ($payment['notes'] ?? '');
    $content = '<p><a href="/groups/' . (int) $payment['group_id'] . '/expenses">Back to group ledger</a></p><h1>Recorded payment</h1>' . $notice
        . '<p>' . escape_html($payment['currency']) . ' ' . escape_html(money_format_minor((int) $payment['amount_minor'], $payment['currency'])) . ' · ' . escape_html($payment['from_name']) . ' paid ' . escape_html($payment['to_name']) . '</p>'
        . '<p>' . ($payment['acknowledged_at'] === null ? 'Awaiting recipient acknowledgement' : 'Acknowledged') . '</p>'
        . ($canEdit ? '<form method="post" action="/payments/' . $id . '" class="stacked-form"><input type="hidden" name="csrf_token" value="' . $token . '"><input type="hidden" name="revision" value="' . $revision . '">'
        . '<label for="payment-edit-from">Paid by</label><select id="payment-edit-from" name="from_id">' . $fromOptions . '</select><label for="payment-edit-to">Paid to</label><select id="payment-edit-to" name="to_id">' . $toOptions . '</select>'
        . '<label for="payment-edit-amount">Amount</label><input id="payment-edit-amount" name="amount" value="' . escape_html($amountValue) . '" required><label for="payment-edit-currency">Currency</label><select id="payment-edit-currency" name="currency">' . currency_options($currencyValue) . '</select>'
        . '<label for="payment-edit-notes">Notes</label><textarea id="payment-edit-notes" name="notes">' . escape_html($notesValue) . '</textarea><button type="submit">Save changes</button></form>'
        . '<form method="post" action="/payments/' . $id . '"><input type="hidden" name="csrf_token" value="' . $token . '"><input type="hidden" name="revision" value="' . $revision . '"><input type="hidden" name="action" value="delete"><button type="submit">Delete payment</button></form>' : '');
    if ((int) $account['id'] === (int) $payment['to_id'] && $payment['acknowledged_at'] === null) {
        $content .= '<form method="post" action="/payments/' . $id . '"><input type="hidden" name="csrf_token" value="' . $token . '"><input type="hidden" name="revision" value="' . $revision . '"><input type="hidden" name="action" value="acknowledge"><button type="submit">Acknowledge receipt</button></form>';
    }
    return app_page('Recorded payment', $account, $content);
}

function group_members_page(array $account, array $group, array $members, ?string $error = null, array $invitations = []): string
{
    $groupId = (int) $group['id'];
    $groupName = escape_html($group['name']);
    $isOwner = (int) $group['owner_id'] === (int) $account['id'];
    $notice = $error === null ? '' : '<p class="form-error" role="alert">' . escape_html($error) . '</p>';
    $items = '';
    foreach ($members as $member) {
        $username = escape_html($member['username']);
        $isGroupOwner = (int) $member['account_id'] === (int) $group['owner_id'];
        $role = $isGroupOwner ? ' <span class="quiet-text">Owner</span>' : '';
        $remove = '';
        if ($isOwner && !$isGroupOwner) {
            $token = escape_html(csrf_token());
            $remove = '<form method="post" action="/groups/' . $groupId . '/members" class="inline-form">'
                . '<input type="hidden" name="csrf_token" value="' . $token . '">'
                . '<input type="hidden" name="action" value="remove">'
                . '<input type="hidden" name="username" value="' . $username . '">'
                . '<button type="submit" aria-label="Remove ' . $username . '">Remove</button></form>';
        }
        $items .= '<li><span>' . $username . $role . '</span>' . $remove . '</li>';
    }

    $manageForm = '';
    if ($isOwner) {
        $token = escape_html(csrf_token());
        $manageForm = <<<HTML
<section class="content-section" aria-labelledby="add-member-heading">
    <h2 id="add-member-heading">Add an existing account</h2>
    <form method="post" action="/groups/{$groupId}/members" class="stacked-form">
        <input type="hidden" name="csrf_token" value="{$token}">
        <input type="hidden" name="action" value="add">
        <label for="member-username">Account username</label>
        <input id="member-username" name="username" autocomplete="off" maxlength="64" required>
        <button type="submit">Add member</button>
    </form>
</section>
HTML;
        $inviteRows = '';
        foreach ($invitations as $invitation) {
            $email = escape_html($invitation['email']);
            $inviteId = (int) $invitation['id'];
            $expires = escape_html($invitation['expires_at']);
            $inviteToken = escape_html(csrf_token());
            $inviteRows .= '<li><span>' . $email . ' · expires ' . $expires . '</span><form method="post" action="/groups/' . $groupId . '/members" class="inline-form"><input type="hidden" name="csrf_token" value="' . $inviteToken . '"><input type="hidden" name="action" value="revoke-invitation"><input type="hidden" name="invitation_id" value="' . $inviteId . '"><button type="submit">Revoke</button></form></li>';
        }
        $invitationSection = '<section class="content-section" aria-labelledby="invite-member-heading"><h2 id="invite-member-heading">Invite by email</h2><form method="post" action="/groups/' . $groupId . '/members" class="stacked-form"><input type="hidden" name="csrf_token" value="' . escape_html(csrf_token()) . '"><input type="hidden" name="action" value="invite"><label for="invite-email">Email address</label><input id="invite-email" name="email" type="email" maxlength="254" required><p class="quiet-text">The invitation expires in 7 days. The recipient must verify this email and sign in before accepting.</p><button type="submit">Send invitation</button></form><h3>Pending invitations</h3><ul class="record-list">' . ($inviteRows ?: '<li>No pending invitations.</li>') . '</ul></section>';
    } else {
        $invitationSection = '';
    }
    $content = <<<HTML
<p><a href="/groups">All groups</a></p>
<h1>{$groupName}</h1>
{$notice}
<section class="content-section" aria-labelledby="members-heading">
    <h2 id="members-heading">Current members</h2>
    <ul class="record-list member-list">{$items}</ul>
</section>
{$manageForm}
{$invitationSection}
HTML;
    return app_page($groupName, $account, $content);
}

function trips_page(array $account, array $trips, array $groups, ?string $error = null): string
{
    $notice = $error === null ? '' : '<p class="form-error" role="alert">' . escape_html($error) . '</p>';
    $items = '';
    foreach ($trips as $trip) {
        $name = escape_html($trip['name']);
        $audience = $trip['group_name'] === null ? 'Personal trip' : 'Group: ' . escape_html($trip['group_name']);
        $dates = escape_html(trip_date_summary($trip));
        $items .= '<li><div><a href="/trips/' . (int) $trip['id'] . '">' . $name . '</a>'
            . '<p class="quiet-text">' . escape_html($audience) . ' · ' . $dates . '</p></div></li>';
    }
    if ($items === '') {
        $items = '<li>You do not have any trips yet.</li>';
    }

    $ownedGroups = array_filter($groups, static fn (array $group): bool => (int) $group['owner_id'] === (int) $account['id']);
    $groupOptions = '';
    foreach ($ownedGroups as $group) {
        $groupOptions .= '<option value="' . (int) $group['id'] . '">' . escape_html($group['name']) . '</option>';
    }
    $audienceOptions = '<option value="personal">Personal to me</option>';
    $groupPicker = '';
    if ($groupOptions !== '') {
        $audienceOptions .= '<option value="group">Group trip</option>';
        $groupPicker = '<label for="trip-group">Group</label><select id="trip-group" name="group_id">'
            . '<option value="">Choose a group</option>' . $groupOptions . '</select>';
    }
    $token = escape_html(csrf_token());
    $timezoneOptions = timezone_options('UTC');
    $content = <<<HTML
<h1>Your trips</h1>
{$notice}
<section class="content-section" aria-labelledby="trip-list-heading">
    <h2 id="trip-list-heading">Trips you can access</h2>
    <ul class="record-list">{$items}</ul>
</section>
<section class="content-section" aria-labelledby="create-trip-heading">
    <h2 id="create-trip-heading">Create a trip</h2>
    <form method="post" action="/trips" class="stacked-form">
        <input type="hidden" name="csrf_token" value="{$token}">
        <label for="trip-name">Trip name</label>
        <input id="trip-name" name="name" maxlength="120" required>
        <label for="trip-audience">Trip audience</label>
        <select id="trip-audience" name="audience">{$audienceOptions}</select>
        {$groupPicker}
        <p class="quiet-text">Group trips can be created by the group owner. A trip's audience cannot be changed later.</p>
        <label for="trip-starts">Start date <span class="quiet-text">Optional</span></label>
        <input id="trip-starts" name="starts_on" type="date">
        <label for="trip-ends">End date <span class="quiet-text">Optional</span></label>
        <input id="trip-ends" name="ends_on" type="date">
        <label for="trip-timezone">Trip timezone</label>
        <select id="trip-timezone" name="timezone">{$timezoneOptions}</select>
        <button type="submit">Create trip</button>
    </form>
</section>
HTML;
    return app_page('Trips', $account, $content);
}

function trip_page(array $account, array $trip, ?string $error = null, array $tripExpenses = [], array $filters = [], array $itineraryItems = [], ?array $conversion = null): string
{
    $tripId = (int) $trip['id'];
    $name = escape_html($trip['name']);
    $groupName = $trip['group_name'] === null ? null : escape_html($trip['group_name']);
    $audience = $groupName === null ? 'Personal trip' : 'Group trip · ' . $groupName;
    $dateSummary = escape_html(trip_date_summary($trip));
    $timezone = escape_html($trip['timezone']);
    $canEdit = (int) $trip['owner_id'] === (int) $account['id'];
    if ($trip['group_id'] !== null) {
        $canEdit = $canEdit && (int) $trip['owner_id'] === (int) $account['id'];
    }
    $notice = $error === null ? '' : '<p class="form-error" role="alert">' . escape_html($error) . '</p>';
    $timezoneOptions = timezone_options('');
    $form = '';
    if ($canEdit) {
        $token = escape_html(csrf_token());
        $startsOn = escape_html((string) ($trip['starts_on'] ?? ''));
        $endsOn = escape_html((string) ($trip['ends_on'] ?? ''));
        $form = <<<HTML
<section class="content-section" aria-labelledby="trip-details-heading">
    <h2 id="trip-details-heading">Trip details</h2>
    <form method="post" action="/trips/{$tripId}" class="stacked-form">
        <input type="hidden" name="csrf_token" value="{$token}">
        <label for="trip-name">Trip name</label>
        <input id="trip-name" name="name" maxlength="120" value="{$name}" required>
        <label for="trip-starts">Start date <span class="quiet-text">Optional</span></label>
        <input id="trip-starts" name="starts_on" type="date" value="{$startsOn}">
        <label for="trip-ends">End date <span class="quiet-text">Optional</span></label>
        <input id="trip-ends" name="ends_on" type="date" value="{$endsOn}">
        <label for="trip-timezone">Trip timezone</label>
        <select id="trip-timezone" name="timezone">{$timezoneOptions}</select>
        <p class="quiet-text">Audience: {$audience}. Trip audience stays fixed after creation.</p>
        <button type="submit">Save trip details</button>
    </form>
</section>
HTML;
    }
    $spendingItems = '';
    $spendingTotals = [];
    foreach ($tripExpenses as $expense) {
        $spendingTotals[$expense['currency']] = money_add($spendingTotals[$expense['currency']] ?? 0, (int) $expense['amount_minor']);
        $payer = isset($expense['payer_name']) ? ' · paid by ' . escape_html($expense['payer_name']) : '';
        $spendingItems .= '<li>' . escape_html($expense['purchase_date']) . ' · ' . escape_html($expense['description']) . ' · '
            . escape_html($expense['currency']) . ' ' . escape_html(money_format_minor((int) $expense['amount_minor'], $expense['currency'])) . $payer . '</li>';
    }
    if ($spendingItems === '') $spendingItems = '<li>No expenses tagged to this trip.</li>';
    $totalItems = '';
    foreach ($spendingTotals as $currency => $minor) $totalItems .= '<li>' . escape_html($currency) . ' ' . escape_html(money_format_minor($minor, $currency)) . '</li>';
    $totalItems .= conversion_summary_row($conversion);
    if ($totalItems === '') $totalItems = '<li>No spending in this view.</li>';
    $itineraryRows = '';
    foreach ($itineraryItems as $item) {
        $times = $item['start_time'] === null ? '' : ' · ' . substr((string) $item['start_time'], 0, 5) . ($item['end_time'] === null ? '' : '–' . substr((string) $item['end_time'], 0, 5));
        $date = (string) $item['starts_on'] . ($item['ends_on'] === null ? '' : ' – ' . $item['ends_on']);
        $details = [];
        if ($item['location'] !== null) $details[] = escape_html($item['location']);
        if ($item['notes'] !== null) $details[] = escape_html($item['notes']);
        if ($item['confirmation_number'] !== null) $details[] = 'Confirmation: ' . escape_html($item['confirmation_number']);
        $checked = $item['is_checked'] ? ' checked' : '';
        $detailText = $details === [] ? '' : '<p class="quiet-text">' . implode(' · ', $details) . '</p>';
        $token = escape_html(csrf_token());
        $itineraryRows .= '<li><div><a href="/itinerary-items/' . (int) $item['id'] . '">' . escape_html($item['title']) . '</a>'
            . '<p class="quiet-text">' . escape_html($date . $times) . ' · ' . escape_html($item['effective_timezone']) . '</p>' . $detailText . '</div>'
            . '<form method="post" action="/itinerary-items/' . (int) $item['id'] . '/check" class="inline-form"><input type="hidden" name="csrf_token" value="' . $token . '"><input type="hidden" name="checked" value="0"><label class="choice-label"><input type="checkbox" name="checked" value="1"' . $checked . '> Done</label><button type="submit">Save checkmark</button></form></li>';
    }
    if ($itineraryRows === '') $itineraryRows = '<li>No itinerary items yet.</li>';
    $fromFilter = escape_html((string) ($filters['from'] ?? ''));
    $toFilter = escape_html((string) ($filters['to'] ?? ''));
    $currencyFilter = currency_options((string) ($filters['currency'] ?? ''), false);
    $conversionCurrencies = currency_options((string) ($filters['convert_to'] ?? ''), false);
    $exportQuery = http_build_query(array_filter($filters, static fn (mixed $value): bool => $value !== ''));
    $exportUrl = '/trips/' . $tripId . '/expenses.csv' . ($exportQuery === '' ? '' : '?' . $exportQuery);
    $content = <<<HTML
<p><a href="/trips">All trips</a></p>
<h1>{$name}</h1>
{$notice}
<p>{$audience} · {$dateSummary} · {$timezone}</p>
<p><a href="{$exportUrl}">Export trip expenses as CSV</a></p>
{$form}
<section class="content-section" aria-labelledby="trip-spending-heading">
    <h2 id="trip-spending-heading">Trip spending</h2>
    <form method="get" action="/trips/{$tripId}" class="filter-form"><label for="trip-filter-from">From</label><input id="trip-filter-from" type="date" name="from" value="{$fromFilter}"><label for="trip-filter-to">Through</label><input id="trip-filter-to" type="date" name="to" value="{$toFilter}"><label for="trip-filter-currency">Currency</label><select id="trip-filter-currency" name="currency"><option value="">All currencies</option>{$currencyFilter}</select><label for="trip-convert-to">Convert totals to</label><select id="trip-convert-to" name="convert_to"><option value="">Native totals only</option>{$conversionCurrencies}</select><button type="submit">Filter</button><a href="/trips/{$tripId}">Clear</a></form>
    <ul class="record-list">{$spendingItems}</ul>
    <h3>Trip totals</h3><ul class="record-list">{$totalItems}</ul>
</section>
<section class="content-section" aria-labelledby="itinerary-heading">
    <h2 id="itinerary-heading">Itinerary</h2>
    <ul class="record-list">{$itineraryRows}</ul>
    <h3>Add an item</h3>
    <form method="post" action="/trips/{$tripId}/itinerary" class="stacked-form">
        <input type="hidden" name="csrf_token" value="{$token}">
        <label for="item-title">Title</label><input id="item-title" name="title" maxlength="255" required>
        <label for="item-starts">Date</label><input id="item-starts" type="date" name="starts_on" required>
        <label for="item-ends">End date <span class="quiet-text">Optional</span></label><input id="item-ends" type="date" name="ends_on">
        <label for="item-start-time">Start time <span class="quiet-text">Optional</span></label><input id="item-start-time" type="time" name="start_time">
        <label for="item-end-time">End time <span class="quiet-text">Optional</span></label><input id="item-end-time" type="time" name="end_time">
        <label for="item-timezone">Item timezone <span class="quiet-text">Optional; defaults to {$timezone}</span></label><select id="item-timezone" name="timezone"><option value="">Use trip timezone</option>{$timezoneOptions}</select>
        <label for="item-location">Location <span class="quiet-text">Optional</span></label><input id="item-location" name="location" maxlength="255">
        <label for="item-notes">Notes <span class="quiet-text">Optional</span></label><textarea id="item-notes" name="notes"></textarea>
        <label for="item-confirmation">Confirmation number <span class="quiet-text">Optional</span></label><input id="item-confirmation" name="confirmation_number" maxlength="120">
        <button type="submit">Add itinerary item</button>
    </form>
</section>
HTML;
    return app_page($name, $account, $content);
}

function itinerary_item_page(array $account, array $item, ?string $error = null): string
{
    $token = escape_html(csrf_token());
    $id = (int) $item['id'];
    $tripId = (int) $item['trip_id'];
    $notice = $error === null ? '' : '<p class="form-error" role="alert">' . escape_html($error) . '</p>';
    $timezoneOptions = '<option value="">Use trip timezone (' . escape_html($item['trip_timezone']) . ')</option>' . timezone_options((string) ($item['timezone'] ?? ''));
    $content = '<p><a href="/trips/' . $tripId . '">Back to trip</a></p><h1>Edit itinerary item</h1>' . $notice
        . '<form method="post" action="/itinerary-items/' . $id . '" class="stacked-form"><input type="hidden" name="csrf_token" value="' . $token . '"><input type="hidden" name="revision" value="' . (int) $item['revision'] . '">'
        . '<label for="item-title-edit">Title</label><input id="item-title-edit" name="title" maxlength="255" value="' . escape_html($item['title']) . '" required>'
        . '<label for="item-starts-edit">Date</label><input id="item-starts-edit" type="date" name="starts_on" value="' . escape_html($item['starts_on']) . '" required>'
        . '<label for="item-ends-edit">End date</label><input id="item-ends-edit" type="date" name="ends_on" value="' . escape_html((string) ($item['ends_on'] ?? '')) . '">'
        . '<label for="item-start-time-edit">Start time</label><input id="item-start-time-edit" type="time" name="start_time" value="' . escape_html($item['start_time'] === null ? '' : substr((string) $item['start_time'], 0, 5)) . '">'
        . '<label for="item-end-time-edit">End time</label><input id="item-end-time-edit" type="time" name="end_time" value="' . escape_html($item['end_time'] === null ? '' : substr((string) $item['end_time'], 0, 5)) . '">'
        . '<label for="item-timezone-edit">Item timezone</label><select id="item-timezone-edit" name="timezone">' . $timezoneOptions . '</select>'
        . '<label for="item-location-edit">Location</label><input id="item-location-edit" name="location" maxlength="255" value="' . escape_html((string) ($item['location'] ?? '')) . '">'
        . '<label for="item-notes-edit">Notes</label><textarea id="item-notes-edit" name="notes">' . escape_html((string) ($item['notes'] ?? '')) . '</textarea>'
        . '<label for="item-confirmation-edit">Confirmation number</label><input id="item-confirmation-edit" name="confirmation_number" maxlength="120" value="' . escape_html((string) ($item['confirmation_number'] ?? '')) . '"><button type="submit">Save item</button></form>'
        . '<form method="post" action="/itinerary-items/' . $id . '"><input type="hidden" name="csrf_token" value="' . $token . '"><input type="hidden" name="revision" value="' . (int) $item['revision'] . '"><input type="hidden" name="action" value="delete"><button type="submit">Delete item</button></form>';
    return app_page('Edit itinerary item', $account, $content);
}

function timezone_options(string $selected): string
{
    $options = '';
    foreach (DateTimeZone::listIdentifiers(DateTimeZone::ALL) as $timezone) {
        $safe = escape_html($timezone);
        $isSelected = $timezone === $selected ? ' selected' : '';
        $options .= '<option value="' . $safe . '"' . $isSelected . '>' . $safe . '</option>';
    }
    return $options;
}

function trip_date_summary(array $trip): string
{
    if ($trip['starts_on'] === null && $trip['ends_on'] === null) {
        return 'Dates not set';
    }
    if ($trip['starts_on'] === null) {
        return 'Through ' . $trip['ends_on'];
    }
    if ($trip['ends_on'] === null) {
        return 'From ' . $trip['starts_on'];
    }
    return $trip['starts_on'] . ' – ' . $trip['ends_on'];
}

function expense_form_values(?array $input = null): array
{
    $input ??= [];
    $splitType = is_string($input['split_type'] ?? null) && in_array($input['split_type'], ['equal', 'custom'], true) ? $input['split_type'] : 'equal';
    return [
        'description' => is_string($input['description'] ?? null) ? $input['description'] : '',
        'purchase_date' => is_string($input['purchase_date'] ?? null) ? $input['purchase_date'] : date('Y-m-d'),
        'purchase_time' => is_string($input['purchase_time'] ?? null) ? $input['purchase_time'] : '',
        'purchase_timezone' => is_string($input['purchase_timezone'] ?? null) ? $input['purchase_timezone'] : '',
        'amount' => is_string($input['amount'] ?? null) ? $input['amount'] : '',
        'currency' => is_string($input['currency'] ?? null) ? $input['currency'] : 'USD',
        'notes' => is_string($input['notes'] ?? null) ? $input['notes'] : '',
        'trip_id' => is_string($input['trip_id'] ?? null) ? $input['trip_id'] : '',
        'card_charge_amount' => is_string($input['card_charge_amount'] ?? null) ? $input['card_charge_amount'] : '',
        'card_charge_currency' => is_string($input['card_charge_currency'] ?? null) ? $input['card_charge_currency'] : '',
        'split_type' => $splitType,
        'shares' => is_array($input['shares'] ?? null) ? $input['shares'] : [],
    ];
}

function expense_form_values_from_record(array $expense): array
{
    return [
        'description' => (string) $expense['description'],
        'purchase_date' => (string) $expense['purchase_date'],
        'purchase_time' => $expense['purchase_time'] === null ? '' : substr((string) $expense['purchase_time'], 0, 5),
        'purchase_timezone' => (string) ($expense['purchase_timezone'] ?? ''),
        'amount' => money_format_minor((int) $expense['amount_minor'], (string) $expense['currency']),
        'currency' => (string) $expense['currency'],
        'notes' => (string) ($expense['notes'] ?? ''),
        'trip_id' => $expense['trip_id'] === null ? '' : (string) $expense['trip_id'],
        'card_charge_amount' => $expense['card_charge_minor'] === null
            ? ''
            : money_format_minor((int) $expense['card_charge_minor'], (string) $expense['card_charge_currency']),
        'card_charge_currency' => (string) ($expense['card_charge_currency'] ?? ''),
        'split_type' => (string) ($expense['split_type'] ?? 'equal'),
        'shares' => array_reduce($expense['participants'] ?? [], static function (array $shares, array $participant) use ($expense): array {
            $shares[(int) $participant['account_id']] = money_format_minor((int) $participant['share_minor'], (string) $expense['currency']);
            return $shares;
        }, []),
    ];
}

function personal_expenses_page(array $account, array $expenses, array $trips, ?string $error = null, ?array $values = null, bool $isDraft = false, array $filters = [], ?array $conversion = null): string
{
    $notice = $error === null ? '' : '<p class="form-error" role="alert">' . escape_html($error) . '</p>';
    $items = '';
    foreach ($expenses as $expense) {
        $name = escape_html($expense['description']);
        $date = escape_html($expense['purchase_date']);
        $money = escape_html($expense['currency'] . ' ' . money_format_minor((int) $expense['amount_minor'], $expense['currency']));
        $trip = $expense['trip_name'] === null ? '' : ' · ' . escape_html($expense['trip_name']);
        $items .= '<li><div><a href="/expenses/' . (int) $expense['id'] . '">' . $name . '</a> · <a href="/expenses/' . (int) $expense['id'] . '/repeat">Repeat</a>'
            . '<p class="quiet-text">' . $date . ' · ' . $money . $trip . '</p></div></li>';
    }
    if ($items === '') {
        $items = '<li>No personal expenses yet.</li>';
    }
    $totals = [];
    foreach ($expenses as $expense) $totals[$expense['currency']] = money_add($totals[$expense['currency']] ?? 0, (int) $expense['amount_minor']);
    $totalRows = '';
    foreach ($totals as $currency => $amount) $totalRows .= '<li>' . escape_html($currency) . ' ' . escape_html(money_format_minor($amount, $currency)) . '</li>';
    $totalRows .= conversion_summary_row($conversion);
    if ($totalRows === '') $totalRows = '<li>No spending in this view.</li>';
    $fromFilter = escape_html((string) ($filters['from'] ?? ''));
    $toFilter = escape_html((string) ($filters['to'] ?? ''));
    $currencyFilter = currency_options((string) ($filters['currency'] ?? ''), false);
    $conversionCurrencies = currency_options((string) ($filters['convert_to'] ?? ''), false);
    $exportQuery = http_build_query(array_filter($filters, static fn (mixed $value): bool => $value !== ''));
    $exportUrl = '/expenses.csv' . ($exportQuery === '' ? '' : '?' . $exportQuery);
    $form = personal_expense_form('/expenses', $values ?? expense_form_values(), $trips, null, false);
    $draftNotice = $isDraft ? '<p class="quiet-text">Unsaved draft based on this expense. Review it and save when ready. The purchase date is current and the card-charge reference was cleared.</p>' : '';
    $content = <<<HTML
<h1>Personal expenses</h1>
<p><a href="/activity/personal">Activity history</a> · <a href="{$exportUrl}">Export CSV</a></p>
<form method="get" action="/expenses" class="filter-form"><label for="personal-filter-from">From</label><input id="personal-filter-from" type="date" name="from" value="{$fromFilter}"><label for="personal-filter-to">Through</label><input id="personal-filter-to" type="date" name="to" value="{$toFilter}"><label for="personal-filter-currency">Currency</label><select id="personal-filter-currency" name="currency"><option value="">All currencies</option>{$currencyFilter}</select><label for="personal-convert-to">Convert totals to</label><select id="personal-convert-to" name="convert_to"><option value="">Native totals only</option>{$conversionCurrencies}</select><button type="submit">Filter</button><a href="/expenses">Clear</a></form>
{$notice}
<section class="content-section" aria-labelledby="expense-list-heading">
    <h2 id="expense-list-heading">Your private ledger</h2>
    <ul class="record-list">{$items}</ul>
</section>
<section class="content-section"><h2>Spending totals</h2><ul class="record-list">{$totalRows}</ul></section>
<section class="content-section" aria-labelledby="new-expense-heading">
    <h2 id="new-expense-heading">Add an expense</h2>
    {$draftNotice}
    {$form}
</section>
HTML;
    return app_page('Personal expenses', $account, $content);
}

function personal_expense_edit_page(
    array $account,
    array $expense,
    array $trips,
    ?string $error = null,
    ?array $submittedValues = null,
    ?int $revision = null,
): string {
    $values = $submittedValues ?? expense_form_values_from_record($expense);
    $notice = $error === null ? '' : '<p class="form-error" role="alert">' . escape_html($error) . '</p>';
    $savedCopy = '';
    if ($submittedValues !== null) {
        $current = escape_html($expense['description'] . ' · ' . $expense['purchase_date'] . ' · '
            . $expense['currency'] . ' ' . money_format_minor((int) $expense['amount_minor'], $expense['currency']));
        $savedCopy = '<aside class="saved-copy"><h2>Currently saved</h2><p>' . $current
            . '</p><p>Review this version against the values below before saving again.</p></aside>';
    }
    $timestamps = '<p class="quiet-text">Created ' . escape_html((string) $expense['created_at'])
        . ' · Updated ' . escape_html((string) $expense['updated_at']) . '</p>';
    $form = personal_expense_form(
        '/expenses/' . (int) $expense['id'],
        $values,
        $trips,
        $revision ?? (int) $expense['revision'],
        true,
    );
    $content = <<<HTML
<p><a href="/expenses">Personal expenses</a> · <a href="/expenses/{$expense['id']}/repeat">Repeat</a></p>
<h1>Edit personal expense</h1>
{$notice}
{$savedCopy}
{$timestamps}
{$form}
HTML;
    return app_page('Edit expense', $account, $content);
}

function personal_expense_form(string $action, array $values, array $trips, ?int $revision, bool $allowDelete): string
{
    $token = escape_html(csrf_token());
    $revisionField = $revision === null ? '' : '<input type="hidden" name="revision" value="' . $revision . '">';
    $deleteButton = $allowDelete ? '<button type="submit" name="action" value="delete" class="button-secondary">Delete expense</button>' : '';
    $tripOptions = '<option value="">No trip</option>';
    foreach ($trips as $trip) {
        $selected = (string) $trip['id'] === $values['trip_id'] ? ' selected' : '';
        $tripOptions .= '<option value="' . (int) $trip['id'] . '"' . $selected . '>' . escape_html($trip['name']) . '</option>';
    }
    $currencyOptions = currency_options($values['currency']);
    $cardCurrencyOptions = '<option value="">Choose a currency</option>' . currency_options($values['card_charge_currency'], false);
    $timezoneOptions = '<option value="">Choose a timezone</option>' . timezone_options($values['purchase_timezone']);
    $description = escape_html($values['description']);
    $date = escape_html($values['purchase_date']);
    $time = escape_html($values['purchase_time']);
    $amount = escape_html($values['amount']);
    $notes = escape_html($values['notes']);
    $cardAmount = escape_html($values['card_charge_amount']);
    return <<<HTML
<form method="post" action="{$action}" class="stacked-form expense-form">
    <input type="hidden" name="csrf_token" value="{$token}">
    {$revisionField}
    <label for="expense-description">Description</label>
    <input id="expense-description" name="description" maxlength="255" value="{$description}" required>
    <label for="expense-date">Purchase date</label>
    <input id="expense-date" name="purchase_date" type="date" value="{$date}" required>
    <label for="expense-amount">Amount</label>
    <div class="field-pair">
        <input id="expense-amount" name="amount" inputmode="decimal" value="{$amount}" required>
        <label class="visually-hidden" for="expense-currency">Currency</label>
        <select id="expense-currency" name="currency">{$currencyOptions}</select>
    </div>
    <label for="expense-trip">Personal trip <span class="quiet-text">Optional</span></label>
    <select id="expense-trip" name="trip_id">{$tripOptions}</select>
    <label for="expense-time">Local purchase time <span class="quiet-text">Optional</span></label>
    <input id="expense-time" name="purchase_time" type="time" value="{$time}">
    <label for="expense-timezone">Purchase timezone <span class="quiet-text">Required with a time</span></label>
    <select id="expense-timezone" name="purchase_timezone">{$timezoneOptions}</select>
    <label for="expense-notes">Notes <span class="quiet-text">Optional</span></label>
    <textarea id="expense-notes" name="notes" rows="4">{$notes}</textarea>
    <fieldset class="field-group">
        <legend>Card charge <span class="quiet-text">Optional reference only</span></legend>
        <label for="card-charge-amount">Card-charge amount</label>
        <div class="field-pair">
            <input id="card-charge-amount" name="card_charge_amount" inputmode="decimal" value="{$cardAmount}">
            <label class="visually-hidden" for="card-charge-currency">Card-charge currency</label>
            <select id="card-charge-currency" name="card_charge_currency">{$cardCurrencyOptions}</select>
        </div>
    </fieldset>
    <div class="form-actions">
        <button type="submit">Save expense</button>
        {$deleteButton}
    </div>
</form>
HTML;
}

function currency_options(string $selected, bool $includeDefault = true): string
{
    $options = '';
    foreach (CURRENCY_PRECISION as $currency => $precision) {
        $isSelected = $currency === $selected ? ' selected' : '';
        $label = $includeDefault && $currency === 'USD' ? ' selected' : '';
        $options .= '<option value="' . $currency . '"'
            . ($selected === '' && $label !== '' ? $label : $isSelected) . '>' . $currency . '</option>';
    }
    return $options;
}
