<?php
declare(strict_types=1);

function handle_request(PDO $pdo, array $config, string $method, string $path, array $post = [], array $server = [], array $query = []): array
{
    if ($path === '/guest') {
        if ($method !== 'GET') return ['status' => 405, 'headers' => ['Allow' => 'GET'], 'body' => 'Method not allowed.'];
        return ['status' => 200, 'headers' => ['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer'], 'body' => guest_settlement_page()];
    }
    if ($path === '/guest/settlement') {
        if ($method !== 'POST') return ['status' => 405, 'headers' => ['Allow' => 'POST'], 'body' => 'Not found.'];
        $summary = guest_settlement_for_token($pdo, $post['token'] ?? null);
        return $summary === null
            ? ['status' => 404, 'headers' => ['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer'], 'body' => 'This guest link is invalid, expired, or revoked.']
            : ['status' => 200, 'headers' => ['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer'], 'body' => guest_settlement_fragment($summary)];
    }
    if ($path === '/signup') {
        if ($method === 'GET') return ['status' => 200, 'headers' => [], 'body' => signup_page()];
        if ($method !== 'POST') return ['status' => 405, 'headers' => ['Allow' => 'GET, POST'], 'body' => 'Method not allowed.'];
        if (!csrf_token_is_valid($post['csrf_token'] ?? null)) return ['status' => 403, 'headers' => [], 'body' => 'The form expired. Reload the page and try again.'];
        if (strlen((string) $config['key']) < 32 || !app_url_is_https_origin((string) ($config['base_url'] ?? ''))) return ['status' => 503, 'headers' => [], 'body' => 'Account registration is temporarily unavailable.'];
        if (!registration_allowed($pdo, $config, (string) ($server['REMOTE_ADDR'] ?? ''))) return ['status' => 429, 'headers' => [], 'body' => signup_page('Too many registration attempts. Try again later.')];
        $created = create_public_account($pdo, (string) ($post['username'] ?? ''), (string) ($post['email'] ?? ''), (string) ($post['password'] ?? ''));
        if (!$created['ok']) return ['status' => 200, 'headers' => [], 'body' => signup_page($created['message'])];
        if (is_string($created['token']) && !send_verification_email($config, $created['email'], $created['token'])) {
            if (is_int($created['id'])) discard_unmailed_account($pdo, $created['id']);
            return ['status' => 200, 'headers' => [], 'body' => signup_page('If the address can be registered, a verification email will arrive shortly.')];
        }
        return ['status' => 200, 'headers' => [], 'body' => signup_page('If the address can be registered, a verification email will arrive shortly.')];
    }
    if ($path === '/verify-email') {
        if ($method === 'GET') return ['status' => 200, 'headers' => ['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer'], 'body' => email_verification_page()];
        if ($method !== 'POST') return ['status' => 405, 'headers' => ['Allow' => 'POST'], 'body' => 'Method not allowed.'];
        $verified = verify_public_email($pdo, $post['token'] ?? null);
        return ['status' => $verified ? 200 : 400, 'headers' => ['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer'], 'body' => $verified ? 'Email verified.' : 'This verification link is invalid or expired.'];
    }
    if ($path === '/group-invitation') {
        if ($method !== 'GET') return ['status' => 405, 'headers' => ['Allow' => 'GET'], 'body' => 'Method not allowed.'];
        return ['status' => 200, 'headers' => ['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer'], 'body' => group_invitation_page()];
    }
    if ($path === '/login') {
        if (current_account($pdo)) {
            return ['status' => 303, 'headers' => ['Location' => '/'], 'body' => ''];
        }
        if ($method === 'POST') {
            if (!csrf_token_is_valid($post['csrf_token'] ?? null)) {
                return ['status' => 403, 'headers' => [], 'body' => 'The form expired. Reload the page and try again.'];
            }
            if (strlen($config['key']) < 32) {
                return ['status' => 503, 'headers' => [], 'body' => 'Application setup is incomplete.'];
            }
            $authenticated = authenticate(
                $pdo,
                $config,
                is_string($post['username'] ?? null) ? $post['username'] : '',
                is_string($post['password'] ?? null) ? $post['password'] : '',
                (string) ($server['REMOTE_ADDR'] ?? ''),
            );
            if ($authenticated) {
                return ['status' => 303, 'headers' => ['Location' => '/'], 'body' => ''];
            }
            return ['status' => 200, 'headers' => [], 'body' => login_page(true)];
        }
        if ($method !== 'GET') {
            return ['status' => 405, 'headers' => ['Allow' => 'GET, POST'], 'body' => 'Method not allowed.'];
        }
        return ['status' => 200, 'headers' => [], 'body' => login_page(false)];
    }

    if ($path === '/logout') {
        if ($method !== 'POST') {
            return ['status' => 405, 'headers' => ['Allow' => 'POST'], 'body' => 'Method not allowed.'];
        }
        if (!current_account($pdo)) {
            return ['status' => 303, 'headers' => ['Location' => '/login'], 'body' => ''];
        }
        if (!csrf_token_is_valid($post['csrf_token'] ?? null)) {
            return ['status' => 403, 'headers' => [], 'body' => 'The form expired. Reload the page and try again.'];
        }
        end_app_session();
        return ['status' => 303, 'headers' => ['Location' => '/login'], 'body' => ''];
    }

    $account = current_account($pdo);
    if ($path === '/group-invitation/accept') {
        if ($method !== 'POST') return ['status' => 405, 'headers' => ['Allow' => 'POST'], 'body' => 'Method not allowed.'];
        if (!$account) return ['status' => 401, 'headers' => ['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer'], 'body' => 'Sign in with the invited email address.'];
        $accepted = accept_group_invitation($pdo, $account, $post['token'] ?? null);
        return ['status' => $accepted ? 200 : 400, 'headers' => ['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer'], 'body' => $accepted ? 'Invitation accepted.' : 'This invitation is invalid, expired, revoked, or addressed to another account.'];
    }
    if (preg_match('#\A/expenses\.csv\z#', $path) === 1) {
        if (!$account) return ['status' => 303, 'headers' => ['Location' => '/login'], 'body' => ''];
        if ($method !== 'GET') return ['status' => 405, 'headers' => ['Allow' => 'GET'], 'body' => 'Method not allowed.'];
        try { $filters = normalize_expense_filters($query); } catch (InvalidArgumentException $error) { return ['status' => 422, 'headers' => [], 'body' => escape_html($error->getMessage())]; }
        return export_expense_response(personal_expenses($pdo, (int) $account['id'], null, $filters), false, 'personal');
    }
    if (preg_match('#\A/groups/([1-9][0-9]*)/expenses\.csv\z#', $path, $matches) === 1) {
        if (!$account) return ['status' => 303, 'headers' => ['Location' => '/login'], 'body' => ''];
        if ($method !== 'GET') return ['status' => 405, 'headers' => ['Allow' => 'GET'], 'body' => 'Method not allowed.'];
        $groupId = (int) $matches[1];
        if (!current_group($pdo, (int) $account['id'], $groupId)) return ['status' => 404, 'headers' => [], 'body' => 'Not found.'];
        try { $filters = normalize_expense_filters($query); } catch (InvalidArgumentException $error) { return ['status' => 422, 'headers' => [], 'body' => escape_html($error->getMessage())]; }
        return export_expense_response(group_expenses($pdo, (int) $account['id'], $groupId, null, $filters), true, 'group');
    }
    if (preg_match('#\A/trips/([1-9][0-9]*)/expenses\.csv\z#', $path, $matches) === 1) {
        if (!$account) return ['status' => 303, 'headers' => ['Location' => '/login'], 'body' => ''];
        if ($method !== 'GET') return ['status' => 405, 'headers' => ['Allow' => 'GET'], 'body' => 'Method not allowed.'];
        $trip = accessible_trip($pdo, (int) $account['id'], (int) $matches[1]);
        if (!$trip) return ['status' => 404, 'headers' => [], 'body' => 'Not found.'];
        try { $filters = normalize_expense_filters($query); } catch (InvalidArgumentException $error) { return ['status' => 422, 'headers' => [], 'body' => escape_html($error->getMessage())]; }
        $rows = trip_expenses_for_account($pdo, $account, $trip, $filters);
        return export_expense_response($rows, $trip['group_id'] !== null, 'trip');
    }
    if (preg_match('#\A/groups/([1-9][0-9]*)/guest-link\z#', $path, $matches) === 1) {
        if (!$account) return ['status' => 303, 'headers' => ['Location' => '/login'], 'body' => ''];
        return handle_guest_link_request($pdo, $config, $account, (int) $matches[1], $method, $post);
    }
    if (preg_match('#\A/trips/([1-9][0-9]*)/itinerary\z#', $path, $matches) === 1) {
        if (!$account) return ['status' => 303, 'headers' => ['Location' => '/login'], 'body' => ''];
        return handle_itinerary_create_request($pdo, $account, (int) $matches[1], $method, $post);
    }
    if (preg_match('#\A/itinerary-items/([1-9][0-9]*)/check\z#', $path, $matches) === 1) {
        if (!$account) return ['status' => 303, 'headers' => ['Location' => '/login'], 'body' => ''];
        return handle_itinerary_check_request($pdo, $account, (int) $matches[1], $method, $post);
    }
    if (preg_match('#\A/itinerary-items/([1-9][0-9]*)\z#', $path, $matches) === 1) {
        if (!$account) return ['status' => 303, 'headers' => ['Location' => '/login'], 'body' => ''];
        return handle_itinerary_item_request($pdo, $account, (int) $matches[1], $method, $post);
    }
    if ($path === '/activity/personal') {
        if (!$account) return ['status' => 303, 'headers' => ['Location' => '/login'], 'body' => ''];
        if ($method !== 'GET') return ['status' => 405, 'headers' => ['Allow' => 'GET'], 'body' => 'Method not allowed.'];
        return ['status' => 200, 'headers' => [], 'body' => activity_page($account, 'Personal activity', personal_expense_activity($pdo, (int) $account['id']))];
    }
    if (preg_match('#\A/groups/([1-9][0-9]*)/activity\z#', $path, $matches) === 1) {
        if (!$account) return ['status' => 303, 'headers' => ['Location' => '/login'], 'body' => ''];
        if ($method !== 'GET') return ['status' => 405, 'headers' => ['Allow' => 'GET'], 'body' => 'Method not allowed.'];
        $groupId = (int) $matches[1];
        if (!current_group($pdo, (int) $account['id'], $groupId)) return ['status' => 404, 'headers' => [], 'body' => 'Not found.'];
        $group = current_group($pdo, (int) $account['id'], $groupId);
        return ['status' => 200, 'headers' => [], 'body' => activity_page($account, $group['name'] . ' activity', group_activity($pdo, (int) $account['id'], $groupId), '/groups/' . $groupId . '/expenses')];
    }
    if (preg_match('#\A/expenses/([1-9][0-9]*)/repeat\z#', $path, $matches) === 1) {
        if (!$account) return ['status' => 303, 'headers' => ['Location' => '/login'], 'body' => ''];
        return handle_personal_expense_repeat_request($pdo, $account, (int) $matches[1], $method);
    }
    if (preg_match('#\A/group-expenses/([1-9][0-9]*)/repeat\z#', $path, $matches) === 1) {
        if (!$account) return ['status' => 303, 'headers' => ['Location' => '/login'], 'body' => ''];
        return handle_group_expense_repeat_request($pdo, $account, (int) $matches[1], $method);
    }
    if (preg_match('#\A/groups/([1-9][0-9]*)/payments\z#', $path, $matches) === 1) {
        if (!$account) return ['status' => 303, 'headers' => ['Location' => '/login'], 'body' => ''];
        return handle_group_payments_request($pdo, $account, (int) $matches[1], $method, $post);
    }
    if (preg_match('#\A/payments/([1-9][0-9]*)\z#', $path, $matches) === 1) {
        if (!$account) return ['status' => 303, 'headers' => ['Location' => '/login'], 'body' => ''];
        return handle_group_payment_request($pdo, $account, (int) $matches[1], $method, $post);
    }
    if (preg_match('#\A/groups/([1-9][0-9]*)/expenses\z#', $path, $matches) === 1) {
        if (!$account) return ['status' => 303, 'headers' => ['Location' => '/login'], 'body' => ''];
        return handle_group_expenses_request($pdo, $config, $account, (int) $matches[1], $method, $post, $query);
    }
    if (preg_match('#\A/group-expenses/([1-9][0-9]*)\z#', $path, $matches) === 1) {
        if (!$account) return ['status' => 303, 'headers' => ['Location' => '/login'], 'body' => ''];
        return handle_group_expense_request($pdo, $account, (int) $matches[1], $method, $post);
    }
    if (preg_match('#\A/groups/([1-9][0-9]*)/members\z#', $path, $matches) === 1) {
        if (!$account) {
            return ['status' => 303, 'headers' => ['Location' => '/login'], 'body' => ''];
        }
        return handle_group_members_request($pdo, $config, $account, (int) $matches[1], $method, $post);
    }

    if (preg_match('#\A/trips/([1-9][0-9]*)\z#', $path, $matches) === 1) {
        if (!$account) {
            return ['status' => 303, 'headers' => ['Location' => '/login'], 'body' => ''];
        }
        return handle_trip_request($pdo, $config, $account, (int) $matches[1], $method, $post, $query);
    }

    if (preg_match('#\A/expenses/([1-9][0-9]*)\z#', $path, $matches) === 1) {
        if (!$account) {
            return ['status' => 303, 'headers' => ['Location' => '/login'], 'body' => ''];
        }
        return handle_personal_expense_request($pdo, $account, (int) $matches[1], $method, $post);
    }

    if ($path === '/groups' || $path === '/trips' || $path === '/expenses') {
        if (!$account) {
            return ['status' => 303, 'headers' => ['Location' => '/login'], 'body' => ''];
        }
        return match ($path) {
            '/groups' => handle_groups_request($pdo, $account, $method, $post),
            '/trips' => handle_trips_request($pdo, $account, $method, $post),
            default => handle_personal_expenses_request($pdo, $config, $account, $method, $post, $query),
        };
    }

    if ($path !== '/') {
        return ['status' => 404, 'headers' => [], 'body' => 'Not found.'];
    }
    if ($method !== 'GET') {
        return ['status' => 405, 'headers' => ['Allow' => 'GET'], 'body' => 'Method not allowed.'];
    }
    $account = current_account($pdo);
    if (!$account) {
        return ['status' => 303, 'headers' => ['Location' => '/login'], 'body' => ''];
    }

    return ['status' => 200, 'headers' => [], 'body' => dashboard_page($account)];
}

function export_expense_response(array $rows, bool $groupScope, string $scope): array
{
    return [
        'status' => 200,
        'headers' => [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="tripsplit-' . $scope . '-expenses.csv"',
            'Cache-Control' => 'no-store',
        ],
        'body' => expense_csv($rows, $groupScope),
    ];
}

function handle_personal_expense_repeat_request(PDO $pdo, array $account, int $expenseId, string $method): array
{
    if ($method !== 'GET') return ['status' => 405, 'headers' => ['Allow' => 'GET'], 'body' => 'Method not allowed.'];
    $ownerId = (int) $account['id'];
    $expense = personal_expense($pdo, $ownerId, $expenseId);
    if (!$expense) return ['status' => 404, 'headers' => [], 'body' => 'Not found.'];
    $values = expense_form_values_from_record($expense);
    $values['purchase_date'] = date('Y-m-d');
    $values['card_charge_amount'] = '';
    $values['card_charge_currency'] = '';
    return ['status' => 200, 'headers' => [], 'body' => personal_expenses_page($account, personal_expenses($pdo, $ownerId), personal_trips($pdo, $ownerId), null, $values, true)];
}

function handle_itinerary_create_request(PDO $pdo, array $account, int $tripId, string $method, array $post): array
{
    $trip = accessible_trip($pdo, (int) $account['id'], $tripId);
    if (!$trip) return ['status' => 404, 'headers' => [], 'body' => 'Not found.'];
    if ($method !== 'POST') return ['status' => 405, 'headers' => ['Allow' => 'POST'], 'body' => 'Method not allowed.'];
    if (!csrf_token_is_valid($post['csrf_token'] ?? null)) return ['status' => 403, 'headers' => [], 'body' => 'The form expired. Reload the page and try again.'];
    try {
        create_itinerary_item($pdo, (int) $account['id'], $tripId, $post);
        return ['status' => 303, 'headers' => ['Location' => '/trips/' . $tripId], 'body' => ''];
    } catch (InvalidArgumentException $error) {
        return ['status' => 422, 'headers' => [], 'body' => trip_page($account, $trip, $error->getMessage(), trip_expenses_for_account($pdo, $account, $trip), [], trip_itinerary($pdo, (int) $account['id'], $tripId))];
    } catch (DomainException) {
        return ['status' => 403, 'headers' => [], 'body' => 'You are not allowed to add an item to this trip.'];
    }
}

function handle_itinerary_item_request(PDO $pdo, array $account, int $itemId, string $method, array $post): array
{
    $item = itinerary_item($pdo, (int) $account['id'], $itemId);
    if (!$item) return ['status' => 404, 'headers' => [], 'body' => 'Not found.'];
    if ($method === 'GET') return ['status' => 200, 'headers' => [], 'body' => itinerary_item_page($account, $item)];
    if ($method !== 'POST') return ['status' => 405, 'headers' => ['Allow' => 'GET, POST'], 'body' => 'Method not allowed.'];
    if (!csrf_token_is_valid($post['csrf_token'] ?? null)) return ['status' => 403, 'headers' => [], 'body' => 'The form expired. Reload the page and try again.'];
    $revision = filter_var($post['revision'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($revision === false) return ['status' => 422, 'headers' => [], 'body' => itinerary_item_page($account, $item, 'Reload this itinerary item before saving.')];
    try {
        if (($post['action'] ?? '') === 'delete') delete_itinerary_item($pdo, (int) $account['id'], $itemId, (int) $revision);
        else update_itinerary_item($pdo, (int) $account['id'], $itemId, (int) $revision, $post);
        return ['status' => 303, 'headers' => ['Location' => '/trips/' . (int) $item['trip_id']], 'body' => ''];
    } catch (StaleItineraryException $error) {
        return ['status' => 409, 'headers' => [], 'body' => itinerary_item_page($account, itinerary_item($pdo, (int) $account['id'], $itemId) ?? $item, $error->getMessage())];
    } catch (InvalidArgumentException $error) {
        return ['status' => 422, 'headers' => [], 'body' => itinerary_item_page($account, $item, $error->getMessage())];
    } catch (DomainException) {
        return ['status' => 404, 'headers' => [], 'body' => 'Not found.'];
    }
}

function handle_itinerary_check_request(PDO $pdo, array $account, int $itemId, string $method, array $post): array
{
    if ($method !== 'POST') return ['status' => 405, 'headers' => ['Allow' => 'POST'], 'body' => 'Method not allowed.'];
    if (!csrf_token_is_valid($post['csrf_token'] ?? null)) return ['status' => 403, 'headers' => [], 'body' => 'The form expired. Reload the page and try again.'];
    try {
        $item = itinerary_item($pdo, (int) $account['id'], $itemId);
        if (!$item) return ['status' => 404, 'headers' => [], 'body' => 'Not found.'];
        set_itinerary_check($pdo, (int) $account['id'], $itemId, ($post['checked'] ?? '0') === '1');
        return ['status' => 303, 'headers' => ['Location' => '/trips/' . (int) $item['trip_id']], 'body' => ''];
    } catch (DomainException) {
        return ['status' => 404, 'headers' => [], 'body' => 'Not found.'];
    }
}

function handle_group_expense_repeat_request(PDO $pdo, array $account, int $expenseId, string $method): array
{
    if ($method !== 'GET') return ['status' => 405, 'headers' => ['Allow' => 'GET'], 'body' => 'Method not allowed.'];
    $expense = group_expense($pdo, (int) $account['id'], $expenseId);
    if (!$expense) return ['status' => 404, 'headers' => [], 'body' => 'Not found.'];
    $groupId = (int) $expense['group_id'];
    $members = group_members($pdo, (int) $account['id'], $groupId) ?? [];
    $currentIds = array_map(static fn (array $member): int => (int) $member['account_id'], $members);
    $participantIds = array_map(static fn (array $participant): int => (int) $participant['account_id'], $expense['participants']);
    $selected = array_values(array_intersect($participantIds, $currentIds));
    $values = expense_form_values_from_record($expense);
    $values['purchase_date'] = date('Y-m-d');
    $values['card_charge_amount'] = '';
    $values['card_charge_currency'] = '';
    $values['payer_id'] = in_array((int) $expense['payer_id'], $currentIds, true) ? (string) $expense['payer_id'] : '';
    $values['participants'] = array_map('strval', $selected);
    if (count($selected) !== count($participantIds) || $values['payer_id'] === '') {
        $values['draft_warning'] = 'Former participants were not copied. Select a current payer and participants before saving.';
    } else {
        $values['draft_warning'] = 'Unsaved draft. Review it and save when ready; the purchase date is current and card-charge details were cleared.';
    }
    $trips = array_values(array_filter(accessible_trips($pdo, (int) $account['id']), static fn (array $trip): bool => (int) ($trip['group_id'] ?? 0) === $groupId));
    return ['status' => 200, 'headers' => [], 'body' => group_expenses_page(
        $account, current_group($pdo, (int) $account['id'], $groupId), group_expenses($pdo, (int) $account['id'], $groupId),
        $members, $trips, null, group_settlement($pdo, (int) $account['id'], $groupId), group_payments($pdo, (int) $account['id'], $groupId),
        group_payment_members($pdo, (int) $account['id'], $groupId), $values,
    )];
}

function handle_group_expenses_request(PDO $pdo, array $config, array $account, int $groupId, string $method, array $post, array $query = []): array
{
    $group = current_group($pdo, (int) $account['id'], $groupId);
    if (!$group) return ['status' => 404, 'headers' => [], 'body' => 'Not found.'];
    $members = group_members($pdo, (int) $account['id'], $groupId) ?? [];
    $trips = array_values(array_filter(accessible_trips($pdo, (int) $account['id']), static fn (array $trip): bool => (int) ($trip['group_id'] ?? 0) === $groupId));
    if ($method === 'GET') {
        $filterError = null;
        try { $filters = normalize_expense_filters($query); }
        catch (InvalidArgumentException $error) { $filters = []; $filterError = $error->getMessage(); }
        $rows = group_expenses($pdo, (int) $account['id'], $groupId, null, $filters);
        $conversion = ($filters['convert_to'] ?? '') === '' ? null : fx_summary($pdo, $config, $rows, $filters['convert_to']);
        return ['status' => $filterError === null ? 200 : 422, 'headers' => [], 'body' => group_expenses_page($account, $group, $rows, $members, $trips, $filterError, group_settlement($pdo, (int) $account['id'], $groupId), group_payments($pdo, (int) $account['id'], $groupId), group_payment_members($pdo, (int) $account['id'], $groupId), null, $filters, $conversion)];
    }
    if ($method !== 'POST') return ['status' => 405, 'headers' => ['Allow' => 'GET, POST'], 'body' => 'Method not allowed.'];
    if (!csrf_token_is_valid($post['csrf_token'] ?? null)) return ['status' => 403, 'headers' => [], 'body' => 'The form expired. Reload the page and try again.'];
    try {
        create_group_expense($pdo, (int) $account['id'], $groupId, $post);
        return ['status' => 303, 'headers' => ['Location' => '/groups/' . $groupId . '/expenses'], 'body' => ''];
    } catch (InvalidArgumentException $error) {
        return ['status' => 422, 'headers' => [], 'body' => group_expenses_page($account, $group, group_expenses($pdo, (int) $account['id'], $groupId), $members, $trips, $error->getMessage(), group_settlement($pdo, (int) $account['id'], $groupId), group_payments($pdo, (int) $account['id'], $groupId), group_payment_members($pdo, (int) $account['id'], $groupId), $post)];
    } catch (DomainException) {
        return ['status' => 403, 'headers' => [], 'body' => 'You are not allowed to add an expense to this group.'];
    }
}

function handle_guest_link_request(PDO $pdo, array $config, array $account, int $groupId, string $method, array $post): array
{
    $group = current_group($pdo, (int) $account['id'], $groupId);
    if (!$group) return ['status' => 404, 'headers' => [], 'body' => 'Not found.'];
    if ((int) $group['owner_id'] !== (int) $account['id']) return ['status' => 403, 'headers' => [], 'body' => 'Only the group owner can manage a guest link.'];
    if ($method === 'GET') return ['status' => 200, 'headers' => ['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer'], 'body' => guest_link_management_page($account, $group, active_guest_settlement_link($pdo, (int) $account['id'], $groupId))];
    if ($method !== 'POST') return ['status' => 405, 'headers' => ['Allow' => 'GET, POST'], 'body' => 'Method not allowed.'];
    if (!csrf_token_is_valid($post['csrf_token'] ?? null)) return ['status' => 403, 'headers' => [], 'body' => 'The form expired. Reload the page and try again.'];
    try {
        if (($post['action'] ?? '') === 'revoke') {
            revoke_guest_settlement_link($pdo, (int) $account['id'], $groupId);
            return ['status' => 303, 'headers' => ['Location' => '/groups/' . $groupId . '/guest-link'], 'body' => ''];
        }
        if (($post['action'] ?? '') !== 'create' || ($post['disclosure'] ?? '') !== 'yes') throw new InvalidArgumentException('Review and accept the guest-link disclosure before creating a link.');
        $baseUrl = is_string($config['base_url'] ?? null) ? rtrim($config['base_url'], '/') : '';
        $urlParts = parse_url($baseUrl);
        if ($urlParts === false || ($urlParts['scheme'] ?? '') !== 'https' || !isset($urlParts['host']) || isset($urlParts['user']) || isset($urlParts['pass']) || isset($urlParts['query']) || isset($urlParts['fragment']) || !in_array($urlParts['path'] ?? '', ['', '/'], true)) {
            throw new InvalidArgumentException('Set APP_URL to the site’s HTTPS address before creating a guest link.');
        }
        $days = filter_var($post['days'] ?? null, FILTER_VALIDATE_INT);
        if ($days === false) throw new InvalidArgumentException('Choose a supported expiry.');
        $linkToken = create_guest_settlement_link($pdo, (int) $account['id'], $groupId, $days);
        $shareUrl = $baseUrl . '/guest#' . $linkToken;
        return ['status' => 200, 'headers' => ['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer'], 'body' => guest_link_management_page($account, $group, active_guest_settlement_link($pdo, (int) $account['id'], $groupId), $shareUrl)];
    } catch (InvalidArgumentException $error) {
        return ['status' => 422, 'headers' => [], 'body' => guest_link_management_page($account, $group, active_guest_settlement_link($pdo, (int) $account['id'], $groupId), null, $error->getMessage())];
    } catch (DomainException $error) {
        return ['status' => 403, 'headers' => [], 'body' => guest_link_management_page($account, $group, active_guest_settlement_link($pdo, (int) $account['id'], $groupId), null, $error->getMessage())];
    }
}

function handle_group_payments_request(PDO $pdo, array $account, int $groupId, string $method, array $post): array
{
    $group = current_group($pdo, (int) $account['id'], $groupId);
    if (!$group) return ['status' => 404, 'headers' => [], 'body' => 'Not found.'];
    if ($method !== 'POST') return ['status' => 405, 'headers' => ['Allow' => 'POST'], 'body' => 'Method not allowed.'];
    if (!csrf_token_is_valid($post['csrf_token'] ?? null)) return ['status' => 403, 'headers' => [], 'body' => 'The form expired. Reload the page and try again.'];
    try {
        create_group_payment($pdo, (int) $account['id'], $groupId, $post);
        return ['status' => 303, 'headers' => ['Location' => '/groups/' . $groupId . '/expenses'], 'body' => ''];
    } catch (InvalidArgumentException $error) {
        $members = group_members($pdo, (int) $account['id'], $groupId) ?? [];
        $trips = array_values(array_filter(accessible_trips($pdo, (int) $account['id']), static fn (array $trip): bool => (int) ($trip['group_id'] ?? 0) === $groupId));
        return ['status' => 422, 'headers' => [], 'body' => group_expenses_page($account, $group, group_expenses($pdo, (int) $account['id'], $groupId), $members, $trips, $error->getMessage(), group_settlement($pdo, (int) $account['id'], $groupId), group_payments($pdo, (int) $account['id'], $groupId), group_payment_members($pdo, (int) $account['id'], $groupId))];
    } catch (DomainException) {
        return ['status' => 403, 'headers' => [], 'body' => 'You are not allowed to record a payment for this group.'];
    }
}

function handle_group_payment_request(PDO $pdo, array $account, int $paymentId, string $method, array $post): array
{
    $payment = accessible_group_payment($pdo, (int) $account['id'], $paymentId);
    if (!$payment) return ['status' => 404, 'headers' => [], 'body' => 'Not found.'];
    $group = current_group($pdo, (int) $account['id'], (int) $payment['group_id']);
    $canEdit = (int) $payment['created_by'] === (int) $account['id'] || (int) $group['owner_id'] === (int) $account['id'];
    $members = group_payment_members($pdo, (int) $account['id'], (int) $payment['group_id']);
    if ($method === 'GET') {
        $rows = group_payments($pdo, (int) $account['id'], (int) $payment['group_id']);
        foreach ($rows as $row) if ((int) $row['id'] === $paymentId) $payment = $row;
        return ['status' => 200, 'headers' => [], 'body' => group_payment_edit_page($account, $payment, $members, $canEdit)];
    }
    if ($method !== 'POST') return ['status' => 405, 'headers' => ['Allow' => 'GET, POST'], 'body' => 'Method not allowed.'];
    if (!csrf_token_is_valid($post['csrf_token'] ?? null)) return ['status' => 403, 'headers' => [], 'body' => 'The form expired. Reload the page and try again.'];
    $revision = filter_var($post['revision'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($revision === false) return ['status' => 422, 'headers' => [], 'body' => 'Reload this payment before saving.'];
    try {
        if (($post['action'] ?? '') === 'acknowledge') acknowledge_group_payment($pdo, (int) $account['id'], $paymentId, (int) $revision);
        elseif (($post['action'] ?? '') === 'delete') delete_group_payment($pdo, (int) $account['id'], $paymentId, (int) $revision);
        else update_group_payment($pdo, (int) $account['id'], $paymentId, (int) $revision, $post);
        return ['status' => 303, 'headers' => ['Location' => '/groups/' . (int) $payment['group_id'] . '/expenses'], 'body' => ''];
    } catch (StalePaymentException $error) {
        $latest = $payment;
        foreach (group_payments($pdo, (int) $account['id'], (int) $payment['group_id']) as $row) if ((int) $row['id'] === $paymentId) $latest = $row;
        $latestGroup = current_group($pdo, (int) $account['id'], (int) $payment['group_id']);
        $mayEdit = (int) $latest['created_by'] === (int) $account['id'] || (int) $latestGroup['owner_id'] === (int) $account['id'];
        return ['status' => 409, 'headers' => [], 'body' => group_payment_edit_page($account, $latest, $members, $mayEdit, $error->getMessage() . ' Review your submitted values before saving again.', $post)];
    } catch (InvalidArgumentException $error) {
        return ['status' => 422, 'headers' => [], 'body' => group_payment_edit_page($account, $payment, $members, $canEdit, $error->getMessage(), $post)];
    } catch (DomainException $error) {
        return ['status' => 403, 'headers' => [], 'body' => escape_html($error->getMessage())];
    }
}

function handle_group_expense_request(PDO $pdo, array $account, int $expenseId, string $method, array $post): array
{
    $expense = group_expense($pdo, (int) $account['id'], $expenseId);
    if (!$expense) return ['status' => 404, 'headers' => [], 'body' => 'Not found.'];
    if ($method === 'GET') {
        $members = group_members($pdo, (int) $account['id'], (int) $expense['group_id']) ?? [];
        $trips = array_values(array_filter(accessible_trips($pdo, (int) $account['id']), static fn (array $trip): bool => (int) ($trip['group_id'] ?? 0) === (int) $expense['group_id']));
        return ['status' => 200, 'headers' => [], 'body' => group_expense_edit_page($account, $expense, $members, $trips)];
    }
    if ($method !== 'POST') return ['status' => 405, 'headers' => ['Allow' => 'GET, POST'], 'body' => 'Method not allowed.'];
    if (!csrf_token_is_valid($post['csrf_token'] ?? null)) return ['status' => 403, 'headers' => [], 'body' => 'The form expired. Reload the page and try again.'];
    $revision = filter_var($post['revision'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($revision === false) return ['status' => 422, 'headers' => [], 'body' => 'Reload this expense before saving.'];
    try {
        if (($post['action'] ?? '') === 'delete') delete_group_expense($pdo, (int) $account['id'], $expenseId, (int) $revision);
        else update_group_expense($pdo, (int) $account['id'], $expenseId, (int) $revision, $post);
        return ['status' => 303, 'headers' => ['Location' => '/groups/' . (int) $expense['group_id'] . '/expenses'], 'body' => ''];
    } catch (StaleExpenseException $error) {
        $latest = group_expense($pdo, (int) $account['id'], $expenseId) ?? $expense;
        $members = group_members($pdo, (int) $account['id'], (int) $expense['group_id']) ?? [];
        $trips = array_values(array_filter(accessible_trips($pdo, (int) $account['id']), static fn (array $trip): bool => (int) ($trip['group_id'] ?? 0) === (int) $expense['group_id']));
        return ['status' => 409, 'headers' => [], 'body' => group_expense_edit_page($account, $latest, $members, $trips, $error->getMessage() . ' Review your submitted values before saving again.', $post)];
    } catch (InvalidArgumentException $error) {
        $members = group_members($pdo, (int) $account['id'], (int) $expense['group_id']) ?? [];
        $trips = array_values(array_filter(accessible_trips($pdo, (int) $account['id']), static fn (array $trip): bool => (int) ($trip['group_id'] ?? 0) === (int) $expense['group_id']));
        return ['status' => 422, 'headers' => [], 'body' => group_expense_edit_page($account, $expense, $members, $trips, $error->getMessage(), $post)];
    } catch (DomainException) {
        return ['status' => 403, 'headers' => [], 'body' => 'You are not allowed to edit this expense.'];
    }
}

function handle_groups_request(PDO $pdo, array $account, string $method, array $post): array
{
    if ($method === 'GET') {
        return ['status' => 200, 'headers' => [], 'body' => groups_page($account, current_groups($pdo, (int) $account['id']))];
    }
    if ($method !== 'POST') {
        return ['status' => 405, 'headers' => ['Allow' => 'GET, POST'], 'body' => 'Method not allowed.'];
    }
    if (!csrf_token_is_valid($post['csrf_token'] ?? null)) {
        return ['status' => 403, 'headers' => [], 'body' => 'The form expired. Reload the page and try again.'];
    }
    try {
        create_group($pdo, (int) $account['id'], is_string($post['name'] ?? null) ? $post['name'] : '');
        return ['status' => 303, 'headers' => ['Location' => '/groups'], 'body' => ''];
    } catch (InvalidArgumentException|DomainException $error) {
        return ['status' => 422, 'headers' => [], 'body' => groups_page($account, current_groups($pdo, (int) $account['id']), $error->getMessage())];
    }
}

function handle_group_members_request(PDO $pdo, array $config, array $account, int $groupId, string $method, array $post): array
{
    $members = group_members($pdo, (int) $account['id'], $groupId);
    if ($members === null) {
        return ['status' => 404, 'headers' => [], 'body' => 'Not found.'];
    }
    $group = current_group($pdo, (int) $account['id'], $groupId);
    if ($method === 'GET') {
        return ['status' => 200, 'headers' => [], 'body' => group_members_page($account, $group, $members, null, pending_group_invitations($pdo, (int) $account['id'], $groupId))];
    }
    if ($method !== 'POST') {
        return ['status' => 405, 'headers' => ['Allow' => 'GET, POST'], 'body' => 'Method not allowed.'];
    }
    if (!csrf_token_is_valid($post['csrf_token'] ?? null)) {
        return ['status' => 403, 'headers' => [], 'body' => 'The form expired. Reload the page and try again.'];
    }
    try {
        $username = is_string($post['username'] ?? null) ? $post['username'] : '';
        if (($post['action'] ?? '') === 'add') {
            add_group_member($pdo, (int) $account['id'], $groupId, $username);
        } elseif (($post['action'] ?? '') === 'remove') {
            remove_group_member($pdo, (int) $account['id'], $groupId, $username);
        } elseif (($post['action'] ?? '') === 'invite') {
            create_group_invitation($pdo, $config, (int) $account['id'], $groupId, (string) ($post['email'] ?? ''));
        } elseif (($post['action'] ?? '') === 'revoke-invitation') {
            revoke_group_invitation($pdo, (int) $account['id'], $groupId, (int) ($post['invitation_id'] ?? 0));
        } else {
            throw new InvalidArgumentException('Choose an add or remove action.');
        }
        return ['status' => 303, 'headers' => ['Location' => '/groups/' . $groupId . '/members'], 'body' => ''];
    } catch (InvalidArgumentException $error) {
        $members = group_members($pdo, (int) $account['id'], $groupId) ?? [];
        return ['status' => 422, 'headers' => [], 'body' => group_members_page($account, $group, $members, $error->getMessage(), pending_group_invitations($pdo, (int) $account['id'], $groupId))];
    } catch (RuntimeException $error) {
        $members = group_members($pdo, (int) $account['id'], $groupId) ?? [];
        return ['status' => 503, 'headers' => [], 'body' => group_members_page($account, $group, $members, 'The invitation email could not be sent. Check mail delivery and try again.', pending_group_invitations($pdo, (int) $account['id'], $groupId))];
    } catch (DomainException $error) {
        return ['status' => 403, 'headers' => [], 'body' => 'You are not allowed to change this group.'];
    }
}

function handle_trips_request(PDO $pdo, array $account, string $method, array $post): array
{
    if ($method === 'GET') {
        return ['status' => 200, 'headers' => [], 'body' => trips_page($account, accessible_trips($pdo, (int) $account['id']), current_groups($pdo, (int) $account['id']))];
    }
    if ($method !== 'POST') {
        return ['status' => 405, 'headers' => ['Allow' => 'GET, POST'], 'body' => 'Method not allowed.'];
    }
    if (!csrf_token_is_valid($post['csrf_token'] ?? null)) {
        return ['status' => 403, 'headers' => [], 'body' => 'The form expired. Reload the page and try again.'];
    }
    try {
        $tripId = create_trip($pdo, (int) $account['id'], $post);
        return ['status' => 303, 'headers' => ['Location' => '/trips/' . $tripId], 'body' => ''];
    } catch (InvalidArgumentException $error) {
        return ['status' => 422, 'headers' => [], 'body' => trips_page($account, accessible_trips($pdo, (int) $account['id']), current_groups($pdo, (int) $account['id']), $error->getMessage())];
    } catch (DomainException $error) {
        return ['status' => 403, 'headers' => [], 'body' => 'You are not allowed to create this trip.'];
    }
}

function handle_trip_request(PDO $pdo, array $config, array $account, int $tripId, string $method, array $post, array $query = []): array
{
    $trip = accessible_trip($pdo, (int) $account['id'], $tripId);
    if (!$trip) {
        return ['status' => 404, 'headers' => [], 'body' => 'Not found.'];
    }
    if ($method === 'GET') {
        $filterError = null;
        try { $filters = normalize_expense_filters($query); }
        catch (InvalidArgumentException $error) { $filters = []; $filterError = $error->getMessage(); }
        $rows = trip_expenses_for_account($pdo, $account, $trip, $filters);
        $conversion = ($filters['convert_to'] ?? '') === '' ? null : fx_summary($pdo, $config, $rows, $filters['convert_to']);
        return ['status' => $filterError === null ? 200 : 422, 'headers' => [], 'body' => trip_page($account, $trip, $filterError, $rows, $filters, trip_itinerary($pdo, (int) $account['id'], $tripId), $conversion)];
    }
    if ($method !== 'POST') {
        return ['status' => 405, 'headers' => ['Allow' => 'GET, POST'], 'body' => 'Method not allowed.'];
    }
    if (!csrf_token_is_valid($post['csrf_token'] ?? null)) {
        return ['status' => 403, 'headers' => [], 'body' => 'The form expired. Reload the page and try again.'];
    }
    try {
        update_trip($pdo, (int) $account['id'], $tripId, $post);
        return ['status' => 303, 'headers' => ['Location' => '/trips/' . $tripId], 'body' => ''];
    } catch (InvalidArgumentException $error) {
        return ['status' => 422, 'headers' => [], 'body' => trip_page($account, $trip, $error->getMessage(), trip_expenses_for_account($pdo, $account, $trip), [], trip_itinerary($pdo, (int) $account['id'], $tripId))];
    } catch (DomainException $error) {
        return ['status' => 403, 'headers' => [], 'body' => 'You are not allowed to edit this trip.'];
    }
}

function trip_expenses_for_account(PDO $pdo, array $account, array $trip, array $filters = []): array
{
    $tripId = (int) $trip['id'];
    if ($trip['group_id'] === null) return personal_expenses($pdo, (int) $account['id'], $tripId, $filters);
    return group_expenses($pdo, (int) $account['id'], (int) $trip['group_id'], $tripId, $filters);
}

function handle_personal_expenses_request(PDO $pdo, array $config, array $account, string $method, array $post, array $query = []): array
{
    if ($method === 'GET') {
        $filterError = null;
        try { $filters = normalize_expense_filters($query); }
        catch (InvalidArgumentException $error) { $filters = []; $filterError = $error->getMessage(); }
        $rows = personal_expenses($pdo, (int) $account['id'], null, $filters);
        $conversion = ($filters['convert_to'] ?? '') === '' ? null : fx_summary($pdo, $config, $rows, $filters['convert_to']);
        return ['status' => $filterError === null ? 200 : 422, 'headers' => [], 'body' => personal_expenses_page($account, $rows, personal_trips($pdo, (int) $account['id']), $filterError, null, false, $filters, $conversion)];
    }
    if ($method !== 'POST') {
        return ['status' => 405, 'headers' => ['Allow' => 'GET, POST'], 'body' => 'Method not allowed.'];
    }
    if (!csrf_token_is_valid($post['csrf_token'] ?? null)) {
        return ['status' => 403, 'headers' => [], 'body' => 'The form expired. Reload the page and try again.'];
    }
    try {
        create_personal_expense($pdo, (int) $account['id'], $post);
        return ['status' => 303, 'headers' => ['Location' => '/expenses'], 'body' => ''];
    } catch (InvalidArgumentException $error) {
        return [
            'status' => 422,
            'headers' => [],
            'body' => personal_expenses_page(
                $account,
                personal_expenses($pdo, (int) $account['id']),
                personal_trips($pdo, (int) $account['id']),
                $error->getMessage(),
                expense_form_values($post),
            ),
        ];
    }
}

function handle_personal_expense_request(PDO $pdo, array $account, int $expenseId, string $method, array $post): array
{
    $ownerId = (int) $account['id'];
    $expense = personal_expense($pdo, $ownerId, $expenseId);
    if (!$expense) {
        return ['status' => 404, 'headers' => [], 'body' => 'Not found.'];
    }
    if ($method === 'GET') {
        return ['status' => 200, 'headers' => [], 'body' => personal_expense_edit_page($account, $expense, personal_trips($pdo, $ownerId))];
    }
    if ($method !== 'POST') {
        return ['status' => 405, 'headers' => ['Allow' => 'GET, POST'], 'body' => 'Method not allowed.'];
    }
    if (!csrf_token_is_valid($post['csrf_token'] ?? null)) {
        return ['status' => 403, 'headers' => [], 'body' => 'The form expired. Reload the page and try again.'];
    }
    $revision = filter_var($post['revision'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($revision === false) {
        return ['status' => 422, 'headers' => [], 'body' => personal_expense_edit_page($account, $expense, personal_trips($pdo, $ownerId), 'Reload this expense before saving.', expense_form_values($post))];
    }

    try {
        if (($post['action'] ?? '') === 'delete') {
            delete_personal_expense($pdo, $ownerId, $expenseId, (int) $revision);
            return ['status' => 303, 'headers' => ['Location' => '/expenses'], 'body' => ''];
        }
        update_personal_expense($pdo, $ownerId, $expenseId, (int) $revision, $post);
        return ['status' => 303, 'headers' => ['Location' => '/expenses'], 'body' => ''];
    } catch (InvalidArgumentException $error) {
        return ['status' => 422, 'headers' => [], 'body' => personal_expense_edit_page($account, $expense, personal_trips($pdo, $ownerId), $error->getMessage(), expense_form_values($post), (int) $revision)];
    } catch (StaleExpenseException $error) {
        $latest = personal_expense($pdo, $ownerId, $expenseId);
        return ['status' => 409, 'headers' => [], 'body' => personal_expense_edit_page($account, $latest ?? $expense, personal_trips($pdo, $ownerId), $error->getMessage(), expense_form_values($post), (int) ($latest['revision'] ?? $revision))];
    } catch (DomainException) {
        return ['status' => 404, 'headers' => [], 'body' => 'Not found.'];
    }
}

function login_page(bool $failed): string
{
    $message = $failed ? '<p class="form-error" role="alert">Sign-in failed. Check your details or try again later.</p>' : '';
    $token = escape_html(csrf_token());
    return <<<HTML
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Sign in · TripSplit</title>
</head>
<body>
    <main>
        <h1>Sign in to TripSplit</h1>
        {$message}
        <form method="post" action="/login">
            <input type="hidden" name="csrf_token" value="{$token}">
            <p><label for="username">Username</label><br><input id="username" name="username" autocomplete="username" maxlength="64" required></p>
            <p><label for="password">Password</label><br><input id="password" name="password" type="password" autocomplete="current-password" maxlength="1024" required></p>
            <button type="submit">Sign in</button>
        </form>
        <p><a href="/signup">Create an account</a></p>
    </main>
</body>
</html>
HTML;
}

function dashboard_page(array $account): string
{
    $username = escape_html($account['username']);
    $token = escape_html(csrf_token());
    return <<<HTML
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>TripSplit</title>
</head>
<body>
    <main>
        <h1>TripSplit</h1>
        <p>Signed in as {$username}. Add groups and plan trips here.</p>
        <nav aria-label="TripSplit sections">
            <ul><li><a href="/expenses">Personal expenses</a></li><li><a href="/groups">Manage groups</a></li><li><a href="/trips">Plan trips</a></li></ul>
        </nav>
        <form method="post" action="/logout">
            <input type="hidden" name="csrf_token" value="{$token}">
            <button type="submit">Sign out</button>
        </form>
    </main>
</body>
</html>
HTML;
}
