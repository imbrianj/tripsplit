# Working on TripSplit

## Start here

Read [README.md](README.md) and [CHECKLIST.md](CHECKLIST.md) before implementation. The checklist defines the first-release scope, decisions, and current status. This repository is planning-only until implementation is requested; scaffolding is not a working app.

When asked to implement, take the earliest ready, in-scope item. Keep its checkbox current, and mark it complete only after the behavior is implemented and relevant checks pass. Record a short verification note or blocker beside the item. Split a task only when it is too large to finish or verify as written; keep useful ordering and IDs. Add work required for the chosen scope, but defer optional ideas instead of growing the release. Do not accumulate session journals or duplicate specifications in the checklist.

## Keep the project small

- Build only the requested milestone. Do not add features, services, abstractions, background jobs, compatibility layers, or dependencies for hypothetical future needs.
- Use the proposed single server-rendered PHP/MySQL application unless the user changes that decision or a concrete hosting constraint requires revisiting it. Prefer straightforward code and ordinary HTML forms; introduce JavaScript only when it improves a real workflow.
- Keep personal expenses private and group data available only to current group members, except for the checklist's narrow read-only guest settlement link. Enforce access and edit permissions on the server for every read and write; never trust an ID or role supplied by a client.
- Use established password hashing and secure session practices, CSRF protection for state changes, parameterized database queries, and output escaping. Do not commit secrets or real personal/trip data.
- Use integer minor units with explicit currency precision for all money; never use binary floating-point for ledger calculations. Keep currencies separate, and test rounding, balances, and recorded payments.
- Make forms and navigation mobile-first, keyboard accessible, and clearly labeled. Use semantic HTML and OOCSS-style descriptive classes rather than a utility-class-only interface.
- Keep the README, scope, and checklist consistent with the actual application. Be explicit about decisions and limitations; do not claim production or offline readiness without verifying it.

## Fast, useful tests

- The complete required automated test run must finish in **under 60 seconds total**, with a target of **30 seconds or less**, on a normal local development machine and in CI, once dependencies and services are ready. This is wall-clock time for the whole run, not a limit per test or per stage. Measure and report it. If the suite approaches the limit, simplify, consolidate, or replace slow tests; do not hide required tests in another job or silently skip them.
- Add tests where they protect meaningful behavior or a real regression. Keep focused coverage for money calculations, authorization and privacy, and a small number of representative core workflows. Prefer small fixtures and fast unit tests, with only the integration or browser checks needed to exercise real boundaries.
- Use TDD for important business behavior when a focused test adds value: demonstrate the failure, implement the smallest change, and rerun it. Do not require tests for every helper, cosmetic edit, documentation change, or bit of scaffolding. Avoid tests that merely mirror implementation details, duplicate coverage, or exhaustively enumerate speculative cases.
- Do not introduce huge datasets, long-running stress tests, unnecessary process/browser startup, external network dependencies, or broad runtime matrices into the required suite. Run relevant tests while working and the complete suite once when appropriate, rather than rerunning everything after every edit. Preserve meaningful security and financial checks when making tests faster.

No FreeSplit data migration or backward compatibility is required. FreeSplit is reference material only; do not copy large subsystems or alter its working tree as part of this rebuild. Deploying, sending real messages, or expanding the release scope requires the user's direction.
