CREATE TABLE accounts (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    username VARCHAR(64) NOT NULL,
    email VARCHAR(254) NOT NULL,
    email_verified_at TIMESTAMP NULL,
    password_hash VARCHAR(255) NOT NULL,
    auth_version INT UNSIGNED NOT NULL DEFAULT 1,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY accounts_username_unique (username),
    UNIQUE KEY accounts_email_unique (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE email_verification_tokens (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    account_id BIGINT UNSIGNED NOT NULL,
    token_digest CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    expires_at DATETIME NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY email_verification_digest_unique (token_digest),
    KEY email_verification_account_idx (account_id),
    CONSTRAINT email_verification_account_fk FOREIGN KEY (account_id) REFERENCES accounts (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE login_attempts (
    throttle_key CHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
    failure_count TINYINT UNSIGNED NOT NULL,
    window_started_at BIGINT UNSIGNED NOT NULL,
    locked_until BIGINT UNSIGNED NULL,
    PRIMARY KEY (throttle_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `groups` (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    name VARCHAR(120) NOT NULL,
    owner_id BIGINT UNSIGNED NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY groups_owner_idx (owner_id),
    CONSTRAINT groups_owner_fk FOREIGN KEY (owner_id) REFERENCES accounts (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE group_memberships (
    group_id BIGINT UNSIGNED NOT NULL,
    account_id BIGINT UNSIGNED NOT NULL,
    added_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    removed_at TIMESTAMP NULL,
    PRIMARY KEY (group_id, account_id),
    KEY group_memberships_account_idx (account_id),
    CONSTRAINT group_memberships_group_fk FOREIGN KEY (group_id) REFERENCES `groups` (id) ON DELETE CASCADE,
    CONSTRAINT group_memberships_account_fk FOREIGN KEY (account_id) REFERENCES accounts (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE group_invitations (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    group_id BIGINT UNSIGNED NOT NULL,
    created_by BIGINT UNSIGNED NOT NULL,
    email VARCHAR(254) NOT NULL,
    token_digest CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    expires_at DATETIME NOT NULL,
    revoked_at TIMESTAMP NULL,
    accepted_at TIMESTAMP NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY group_invitation_digest_unique (token_digest),
    KEY group_invitation_group_email_idx (group_id, email),
    CONSTRAINT group_invitation_group_fk FOREIGN KEY (group_id) REFERENCES `groups` (id) ON DELETE CASCADE,
    CONSTRAINT group_invitation_creator_fk FOREIGN KEY (created_by) REFERENCES accounts (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE fx_rate_cache (
    base_currency CHAR(3) NOT NULL,
    quote_currency CHAR(3) NOT NULL,
    effective_date DATE NOT NULL,
    rate_decimal VARCHAR(40) NOT NULL,
    fetched_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (base_currency, quote_currency),
    CONSTRAINT fx_rate_pair_check CHECK (base_currency <> quote_currency)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE trips (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    name VARCHAR(120) NOT NULL,
    owner_id BIGINT UNSIGNED NOT NULL,
    created_by BIGINT UNSIGNED NOT NULL,
    group_id BIGINT UNSIGNED NULL,
    starts_on DATE NULL,
    ends_on DATE NULL,
    timezone VARCHAR(64) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY trips_owner_idx (owner_id),
    KEY trips_group_idx (group_id),
    CONSTRAINT trips_owner_fk FOREIGN KEY (owner_id) REFERENCES accounts (id) ON DELETE RESTRICT,
    CONSTRAINT trips_creator_fk FOREIGN KEY (created_by) REFERENCES accounts (id) ON DELETE RESTRICT,
    CONSTRAINT trips_group_fk FOREIGN KEY (group_id) REFERENCES `groups` (id) ON DELETE RESTRICT,
    CONSTRAINT trips_dates_check CHECK (starts_on IS NULL OR ends_on IS NULL OR starts_on <= ends_on)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE expenses (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    owner_id BIGINT UNSIGNED NULL,
    group_id BIGINT UNSIGNED NULL,
    created_by BIGINT UNSIGNED NOT NULL,
    payer_id BIGINT UNSIGNED NULL,
    trip_id BIGINT UNSIGNED NULL,
    description VARCHAR(255) NOT NULL,
    purchase_date DATE NOT NULL,
    purchase_time TIME NULL,
    purchase_timezone VARCHAR(64) NULL,
    amount_minor BIGINT UNSIGNED NOT NULL,
    currency CHAR(3) NOT NULL,
    split_type ENUM('equal', 'custom') NOT NULL DEFAULT 'equal',
    notes TEXT NULL,
    card_charge_minor BIGINT UNSIGNED NULL,
    card_charge_currency CHAR(3) NULL,
    revision INT UNSIGNED NOT NULL DEFAULT 1,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY expenses_personal_date_idx (owner_id, purchase_date, id),
    KEY expenses_group_date_idx (group_id, purchase_date, id),
    KEY expenses_trip_idx (trip_id),
    CONSTRAINT expenses_owner_fk FOREIGN KEY (owner_id) REFERENCES accounts (id) ON DELETE RESTRICT,
    CONSTRAINT expenses_group_fk FOREIGN KEY (group_id) REFERENCES `groups` (id) ON DELETE RESTRICT,
    CONSTRAINT expenses_creator_fk FOREIGN KEY (created_by) REFERENCES accounts (id) ON DELETE RESTRICT,
    CONSTRAINT expenses_payer_fk FOREIGN KEY (payer_id) REFERENCES accounts (id) ON DELETE RESTRICT,
    CONSTRAINT expenses_trip_fk FOREIGN KEY (trip_id) REFERENCES trips (id) ON DELETE RESTRICT,
    CONSTRAINT expenses_scope_check CHECK ((owner_id IS NULL) <> (group_id IS NULL)),
    CONSTRAINT expenses_purchase_time_check CHECK ((purchase_time IS NULL) = (purchase_timezone IS NULL)),
    CONSTRAINT expenses_card_charge_check CHECK ((card_charge_minor IS NULL) = (card_charge_currency IS NULL)),
    CONSTRAINT expenses_amount_check CHECK (amount_minor > 0),
    CONSTRAINT expenses_card_amount_check CHECK (card_charge_minor IS NULL OR card_charge_minor > 0),
    CONSTRAINT expenses_revision_check CHECK (revision > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE expense_activity (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    expense_id BIGINT UNSIGNED NOT NULL,
    actor_id BIGINT UNSIGNED NOT NULL,
    owner_id BIGINT UNSIGNED NULL,
    group_id BIGINT UNSIGNED NULL,
    action VARCHAR(16) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY expense_activity_personal_idx (owner_id, id),
    KEY expense_activity_group_idx (group_id, id),
    CONSTRAINT expense_activity_actor_fk FOREIGN KEY (actor_id) REFERENCES accounts (id) ON DELETE RESTRICT,
    CONSTRAINT expense_activity_owner_fk FOREIGN KEY (owner_id) REFERENCES accounts (id) ON DELETE RESTRICT,
    CONSTRAINT expense_activity_group_fk FOREIGN KEY (group_id) REFERENCES `groups` (id) ON DELETE RESTRICT,
    CONSTRAINT expense_activity_scope_check CHECK ((owner_id IS NULL) <> (group_id IS NULL)),
    CONSTRAINT expense_activity_action_check CHECK (action IN ('created', 'updated', 'deleted'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE expense_participants (
    expense_id BIGINT UNSIGNED NOT NULL,
    account_id BIGINT UNSIGNED NOT NULL,
    share_minor BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (expense_id, account_id),
    KEY expense_participants_account_idx (account_id, expense_id),
    CONSTRAINT expense_participants_expense_fk FOREIGN KEY (expense_id) REFERENCES expenses (id) ON DELETE CASCADE,
    CONSTRAINT expense_participants_account_fk FOREIGN KEY (account_id) REFERENCES accounts (id) ON DELETE RESTRICT,
    CONSTRAINT expense_participants_share_check CHECK (share_minor > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE group_payments (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    group_id BIGINT UNSIGNED NOT NULL,
    created_by BIGINT UNSIGNED NOT NULL,
    from_id BIGINT UNSIGNED NOT NULL,
    to_id BIGINT UNSIGNED NOT NULL,
    amount_minor BIGINT UNSIGNED NOT NULL,
    currency CHAR(3) NOT NULL,
    notes TEXT NULL,
    revision INT UNSIGNED NOT NULL DEFAULT 1,
    acknowledged_at TIMESTAMP NULL,
    acknowledged_by BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY group_payments_group_idx (group_id, created_at, id),
    CONSTRAINT group_payments_group_fk FOREIGN KEY (group_id) REFERENCES `groups` (id) ON DELETE RESTRICT,
    CONSTRAINT group_payments_creator_fk FOREIGN KEY (created_by) REFERENCES accounts (id) ON DELETE RESTRICT,
    CONSTRAINT group_payments_from_fk FOREIGN KEY (from_id) REFERENCES accounts (id) ON DELETE RESTRICT,
    CONSTRAINT group_payments_to_fk FOREIGN KEY (to_id) REFERENCES accounts (id) ON DELETE RESTRICT,
    CONSTRAINT group_payments_ack_fk FOREIGN KEY (acknowledged_by) REFERENCES accounts (id) ON DELETE RESTRICT,
    CONSTRAINT group_payments_amount_check CHECK (amount_minor > 0),
    CONSTRAINT group_payments_revision_check CHECK (revision > 0),
    CONSTRAINT group_payments_people_check CHECK (from_id <> to_id),
    CONSTRAINT group_payments_ack_check CHECK ((acknowledged_at IS NULL) = (acknowledged_by IS NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE payment_activity (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    payment_id BIGINT UNSIGNED NOT NULL,
    actor_id BIGINT UNSIGNED NOT NULL,
    group_id BIGINT UNSIGNED NOT NULL,
    action VARCHAR(16) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY payment_activity_group_idx (group_id, id),
    CONSTRAINT payment_activity_actor_fk FOREIGN KEY (actor_id) REFERENCES accounts (id) ON DELETE RESTRICT,
    CONSTRAINT payment_activity_group_fk FOREIGN KEY (group_id) REFERENCES `groups` (id) ON DELETE RESTRICT,
    CONSTRAINT payment_activity_action_check CHECK (action IN ('created', 'updated', 'deleted', 'acknowledged'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE itinerary_items (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    trip_id BIGINT UNSIGNED NOT NULL,
    created_by BIGINT UNSIGNED NOT NULL,
    title VARCHAR(255) NOT NULL,
    starts_on DATE NOT NULL,
    ends_on DATE NULL,
    start_time TIME NULL,
    end_time TIME NULL,
    timezone VARCHAR(64) NULL,
    location VARCHAR(255) NULL,
    notes TEXT NULL,
    confirmation_number VARCHAR(120) NULL,
    revision INT UNSIGNED NOT NULL DEFAULT 1,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY itinerary_trip_order_idx (trip_id, starts_on, start_time, id),
    CONSTRAINT itinerary_trip_fk FOREIGN KEY (trip_id) REFERENCES trips (id) ON DELETE RESTRICT,
    CONSTRAINT itinerary_creator_fk FOREIGN KEY (created_by) REFERENCES accounts (id) ON DELETE RESTRICT,
    CONSTRAINT itinerary_dates_check CHECK (ends_on IS NULL OR starts_on <= ends_on),
    CONSTRAINT itinerary_time_check CHECK ((start_time IS NULL) = (end_time IS NULL) OR start_time IS NULL),
    CONSTRAINT itinerary_revision_check CHECK (revision > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE itinerary_checks (
    item_id BIGINT UNSIGNED NOT NULL,
    account_id BIGINT UNSIGNED NOT NULL,
    manual_state TINYINT NOT NULL,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (item_id, account_id),
    CONSTRAINT itinerary_checks_item_fk FOREIGN KEY (item_id) REFERENCES itinerary_items (id) ON DELETE CASCADE,
    CONSTRAINT itinerary_checks_account_fk FOREIGN KEY (account_id) REFERENCES accounts (id) ON DELETE RESTRICT,
    CONSTRAINT itinerary_checks_state_check CHECK (manual_state IN (0, 1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE guest_settlement_links (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    group_id BIGINT UNSIGNED NOT NULL,
    created_by BIGINT UNSIGNED NOT NULL,
    token_digest CHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
    active_slot TINYINT UNSIGNED NULL DEFAULT 1,
    expires_at TIMESTAMP NOT NULL,
    revoked_at TIMESTAMP NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY guest_links_token_unique (token_digest),
    UNIQUE KEY guest_links_one_active_unique (group_id, active_slot),
    CONSTRAINT guest_links_group_fk FOREIGN KEY (group_id) REFERENCES `groups` (id) ON DELETE RESTRICT,
    CONSTRAINT guest_links_creator_fk FOREIGN KEY (created_by) REFERENCES accounts (id) ON DELETE RESTRICT,
    CONSTRAINT guest_links_slot_check CHECK (active_slot IS NULL OR active_slot = 1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
