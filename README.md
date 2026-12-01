# TripSplit

A small, self-hosted tool for personal expenses, splitting costs with friends on a trip, and keeping a simple trip itinerary. It is intended for personal use, with no subscriptions or expense quotas.

**Status:** Planning only. There is no application to run yet. [CHECKLIST.md](CHECKLIST.md) is the scoped implementation plan and progress tracker; [AGENTS.md](AGENTS.md) sets the working rules.

## First-release shape

- Each person has a private personal expense ledger.
- A trip has an owner and optionally other members. Its members share an expense ledger and a basic day-by-day itinerary. A trip with just its owner is a personal trip.
- A shared expense has one payer and an equal split among selected trip participants. Balances and suggested repayments are per person and per currency. Payments made outside the app can be recorded.
- An itinerary entry is entered manually, with a title, date, and optional local time, location, and notes. Everyone in the trip can see its entries.
- Download a simple expense CSV for the selected personal or trip ledger.

See the checklist for exact behavior, permissions, a concrete acceptance journey, and deferred features. These are practical starting assumptions for a rebuild, not claims that the old application behaved this way or that anything has been implemented.

## Proposed technical approach

Start fresh with a small server-rendered PHP application and MySQL, HTML and semantic CSS, adding vanilla JavaScript only where it helps. This fits the inexpensive PHP/MySQL hosting available to the original project and avoids a separate frontend build, API, and synchronization layer. Use a single application and database; keep deployment and dependencies simple. Revisit this choice before implementation if the intended host cannot support it.

The existing [FreeSplit repository](https://github.com/imbrianj/freesplit) is a reference for product intent and lessons learned, not a dependency or migration target. Its code and uncommitted changes remain there.
