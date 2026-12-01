# TripSplit

A small, self-hosted tool for personal expenses, splitting costs with friends, and keeping a simple trip itinerary. It is intended for personal use, with no subscriptions or expense quotas.

**Status:** The original feature set and the requested additions—verified signup, email invitations, custom shares, display-only currency conversion, and a basic offline shell—are implemented. The 255-check suite passes on SQLite and MySQL 8.0, and local Chromium checks pass for offline recovery, phone-width layout, and keyboard focus. Real email delivery and the selected hosting account's HTTPS/runtime configuration remain unverified; see [CHECKLIST.md](CHECKLIST.md).

## First-release target behavior

- Each person has a private personal expense ledger. A group has its own shared ledger and can be used without a trip.
- Trips can be personal or linked to a group. Personal trips belong to their creator; only group owners create and edit group-trip details. A trip's audience is fixed when created. One group can have multiple trips; trip expense views filter the same group ledger.
- A shared expense has one payer and can be split equally or by exact per-person amounts. Group balances and suggested repayments are per person and per currency; trip views show spending and do not create a second settlement. External payments can be recorded and optionally acknowledged.
- Itineraries are entered manually, with local times, confirmation details, and personal checkmarks. A narrow, expiring guest link can show the live group settlement summary without granting access to its expenses or itinerary.
- Basic filters, spending totals, activity history, expense repeat, and a simple expense CSV support everyday use and reconciliation.
- People can register with a verified email; group owners can invite verified accounts by email. Spending summaries may show latest published reference-rate conversions with their source and date, while the ledger and settlements remain in original currencies. A small offline shell explains connection loss; writes require a live connection.

See the checklist for exact behavior, permissions, a concrete acceptance journey, and deferred features. The status above describes the current implementation; remaining first-release work is tracked there.

## Proposed technical approach

Start fresh with a small server-rendered PHP application and MySQL, HTML and semantic CSS, adding vanilla JavaScript only where it helps. This fits the inexpensive PHP/MySQL hosting available to the original project and avoids a separate frontend build, API, and synchronization layer. Use a single application and database; keep deployment and dependencies simple. Revisit this choice before implementation if the intended host cannot support it.

Tests should protect valuable behavior and finish in seconds. The complete required automated suite must run in under 60 seconds, targeting 30 seconds or less, locally and in CI after dependencies and services are ready. See [AGENTS.md](AGENTS.md) for the testing rules.

## Local development

Install PHP 8.2 or newer with the PDO MySQL extension, plus MySQL 8.0 or a compatible MySQL server. No Composer packages or frontend build are needed. Copy `.env.example` to `.env`, set local database values and the site's HTTPS origin in `APP_URL`, configure `MAIL_FROM` for public signup, and replace `APP_KEY` with a random secret (for example, `php -r 'echo bin2hex(random_bytes(32)), PHP_EOL;'`). `APP_URL` is used to create shareable guest settlement and email verification links. Load the environment before running database commands:

```sh
set -a
. ./.env
set +a
```

Create the application and test databases, then load the schema into the application database:

```sh
mysql --host="$DB_HOST" --port="$DB_PORT" --user="$DB_USER" --password "$DB_NAME" < database/schema.sql
```

Keep the test database separate. `php tests/run.php` drops and recreates its application tables in `TEST_DB_NAME`, which must end in `_test`; it does not touch the configured application database. Run checks, then start the server from the repository root:

```sh
php tests/run.php
php -S 127.0.0.1:8000 -t public public/index.php
```

Open `http://127.0.0.1:8000`. The command uses `index.php` as the PHP development server's router; on Apache, `public/.htaccess` provides the same routing. The check includes fixture setup and cleanup in its reported runtime. CI uses MySQL. For local checks without a MySQL server, set `TEST_DB_DRIVER=sqlite`; the same account/session checks run against a temporary SQLite fixture.

## Before hosting

For a hosted installation, set the site's document root to `public/`, use a supported PHP release with `pdo_mysql`, create the database and user through the host, and load `database/schema.sql`. Set `APP_ENV=production`, `APP_DEBUG=0`, `APP_COOKIE_SECURE=1`, a unique random `APP_KEY`, and an HTTPS `APP_URL`; never expose `.env` or place database dumps under `public/`. Verify the domain's HTTPS certificate and redirect behavior, then confirm the deployed PHP version and `pdo_mysql` extension from the hosting account before creating real data. DreamHost documents PHP 8.2 and newer as available versions and MySQL 8 for shared services, but the account's selected versions, DB host, and site HTTPS must be checked in that account ([PHP versions](https://help.dreamhost.com/hc/en-us/articles/215082337-What-versions-of-PHP-are-available-at-DreamHost), [MySQL overview](https://help.dreamhost.com/hc/en-us/articles/215099117-MySQL-overview), [SSL overview](https://help.dreamhost.com/hc/en-us/articles/215089118-Adding-an-SSL-certificate-overview)).

## Operator account setup

Public signup requires an email verification link. For installation or recovery, an operator can create an already verified account or reset its password from SSH; the password is read without echoing and is not put in shell history. Set `MAIL_FROM` to an address on the hosted domain and configure the host's mail delivery before enabling signup.

```sh
read -r -s -p 'New password: ' TRIPSPLIT_PASSWORD; printf '\n'
export TRIPSPLIT_PASSWORD
php bin/account.php create operator operator@example.com
unset TRIPSPLIT_PASSWORD
```

Use `reset` instead of `create` to change an existing account's password. Passwords must be at least 12 characters. A reset invalidates that account's active sessions. DreamHost's PHP mail function is available, although its documentation recommends authenticated SMTP for better delivery; verify actual delivery with the selected domain and hosting account before inviting real users ([mail overview](https://help.dreamhost.com/hc/en-us/articles/216687518-PHP-mail)). DreamHost requires a shell-enabled user to run CLI commands over SSH; see [SSH overview](https://help.dreamhost.com/hc/en-us/articles/216041267-SSH-overview) and [PHP CLI overview](https://help.dreamhost.com/hc/en-us/articles/214202238-Command-line-PHP-overview).

The existing [FreeSplit repository](https://github.com/imbrianj/freesplit) is a reference for product intent and lessons learned, not a dependency or migration target. Its code and uncommitted changes remain there.

## Backup and restore

Back up the application database regularly and store the dump somewhere private and separate from the web root. A dump contains personal and group expense data. The commands below use the MySQL client and the database settings loaded from `.env`:

```sh
umask 077
mysqldump --host="$DB_HOST" --port="$DB_PORT" --user="$DB_USER" --password \
  --single-transaction --routines --triggers "$DB_NAME" > tripsplit-backup.sql
```

Restore into the intended database after confirming its name and that overwriting its contents is acceptable:

```sh
mysql --host="$DB_HOST" --port="$DB_PORT" --user="$DB_USER" --password \
  "$DB_NAME" < tripsplit-backup.sql
```

Keep the dump protected with restrictive file permissions and your normal encrypted backup storage; remove temporary local copies when they are no longer needed. This is a logical database backup only. Keep a separate copy of the application code and configuration, and preserve `APP_KEY` when restoring an installation. Test restores with synthetic data before relying on backups.
