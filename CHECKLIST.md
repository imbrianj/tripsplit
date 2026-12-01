# TripSplit first-release checklist

**Current state:** planning only; no application features are implemented. The proposed release below is deliberately small and may be adjusted by the user before or during implementation.

## Goal and scope

A person can keep private expenses, create a personal or shared trip, track the trip's expenses and repayments with friends, and maintain a simple itinerary. The release is complete when these workflows work together on a phone-sized screen, survive a reload, and pass the checks below.

### First-release decisions

- **Access:** a private, self-hosted installation with accounts provisioned by its operator. No public signup, invitation emails, mail provider, or self-service recovery in v1; the operator can reset access. An authenticated trip owner adds existing accounts to or removes them from a trip. Removal immediately revokes access but does not erase past expenses, payments, or the people referenced by them. The owner remains a member; account deletion and ownership transfer are deferred.
- **Privacy and permissions:** personal expenses are visible and editable only by their owner. All current trip members can view the trip's expenses, payments, and itinerary and add entries. The author of an expense or payment, or the trip owner, may edit/delete it. Current trip members may edit/delete itinerary entries. The server enforces all permissions. A personal expense cannot silently become shared; moving entries between personal and trip ledgers is deferred.
- **Expenses:** a personal expense has a description/merchant, date, positive amount, and currency. A trip expense has the same fields, one payer, and one or more selected participants. New expenses select current trip members; edits may retain a former member already on that expense but cannot add a former member. Split equally among the selected participants; the payer need not be among them. There are no custom, weighted, percentage, itemized, or multi-payer splits in v1.
- **Money and settlement:** support USD (default), MXN, EUR, GBP, CAD and AUD (two decimal places), JPY (zero), and KWD (three). Store integer minor units. Split remainder units deterministically by stable participant ID, so shares always add up to the amount. Calculate balances separately for each currency; never convert or net unlike currencies. Show suggested person-to-person repayments; suggestions do not change records. A current member can record an actual external payment between two distinct current or former trip participants, in one currency; it changes balances once and does not move money. Payments must be positive, can be partial, and can exceed an outstanding balance, producing a reverse balance. Grouping people into households is deferred.
- **Trip planning:** a trip has a name and optional dates. Each manually entered itinerary item has a title and date, plus optional local time, location, and notes; show items by date. Times are explicitly labeled local to the event, without timezone conversion. Itinerary entries in a shared trip are visible to all its members; use a personal trip for a private itinerary.
- **CSV:** allow an authorized user to download one row per expense from their personal ledger or a selected trip, including date, description, amount, currency, and payer where applicable. CSV is an expense list for reconciliation, not a full allocation or payment export. Escape CSV and protect spreadsheet users from formula injection.
- **Online only:** a connection to the application is required. Show save errors and avoid claiming data was saved when it was not. No offline editing or sync is promised. The first-release interface is in English.
- **Fresh start:** there are no installations to migrate. Do not import FreeSplit's database, compatibility requirements, or backlog into this release.

### Explicitly deferred

Offline storage/sync; email and invitations; public signup and self-service account recovery; household settlement; rich/custom splits and multiple payers; recurring expenses, templates, categories, GPS location, receipts or OCR; cross-currency conversion and exchange rates; translations; exports beyond the simple expense CSV; closeout snapshots, reminders and payment integrations; timezone conversion, calendar imports, attachments and advanced itinerary privacy. These are ideas, not promised milestones or prerequisites for v1.

## Work in dependency order

Checkboxes describe TripSplit only. Mark an item done after its acceptance is verified; keep notes concise. A later scope change should update the decisions above as well as this list.

- [x] **TS-000 — Plan the rebuild.** Document the small first release, working rules, and ordered checklist. Evidence: README.md, AGENTS.md, and this checklist; no application behavior claimed.
- [ ] **TS-010 — Establish the app foundation.** Create the smallest PHP/MySQL application structure, configuration example, local development instructions, and a repeatable test command. Do not commit credentials or real data.
- [ ] **TS-020 — Add accounts and sessions.** Provision and reset accounts through a documented operator-only path; implement sign-in/sign-out with password hashing, secure session handling and CSRF protection. Check that protected pages reject unauthenticated requests.
- [ ] **TS-030 — Add trips and membership.** Create/list trips; let an owner add and remove existing accounts. Enforce current membership server-side, including after removal, while retaining references in historical records. Keep a one-member trip usable.
- [ ] **TS-040 — Implement and test money rules.** Validate supported currencies and amounts, split equally with deterministic remainders, and calculate zero-sum per-currency balances and suggested transfers. Cover USD, JPY, KWD, excluded participants, and invalid amounts with small fixtures.
- [ ] **TS-050 — Build the private personal ledger.** Create, list, edit, and delete personal expenses; verify they persist and are inaccessible to other accounts.
- [ ] **TS-060 — Build the shared trip ledger.** Trip members create/list expenses, choose payer and participants, and edit/delete according to the permissions above. Verify persistence, exact shares, authorization, and that personal expenses stay private.
- [ ] **TS-070 — Add balances and recorded payments.** Show per-person balances and suggested transfers per currency. Record, edit, and delete external payments; verify partial payment, removal/correction, and no double-counting or cross-currency netting.
- [ ] **TS-080 — Add the trip itinerary.** Create/list/edit/delete manual entries, ordered by date, with optional fields and explicit local-time labeling. Verify a personal trip and a shared trip, including membership restrictions.
- [ ] **TS-090 — Export expenses as CSV.** Download the current authorized ledger's complete expense list with the fields defined above; verify CSV quoting, formula protection, and cross-account/trip denial.
- [ ] **TS-100 — Verify the complete journey.** With two synthetic accounts, create a trip, split USD 10.01, verify exact shares and balances, record repayment and verify the updated balances after reload. Also check a separate JPY expense, a private personal expense, a shared itinerary item, CSV download, revoked access, keyboard use, and a phone-sized viewport. Run the relevant automated tests and record the results.
- [ ] **TS-110 — Prepare a small private release.** Document configuration, account setup/reset, basic backup and restore, and how to run checks. Verify a clean install and a backup/restore using synthetic data. Before real use, confirm HTTPS, secure session settings, and the chosen host's PHP/MySQL behavior. Deployment itself requires user direction.

The intended stack is described in [README.md](README.md). If a required decision or real obstacle changes the plan, document the smallest resolution here rather than creating a new subsystem by default.
