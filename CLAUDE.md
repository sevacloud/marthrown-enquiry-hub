# CLAUDE.md — Marthrown Enquiry Hub

Read this first in every session. For the detailed behaviour, the spec in
`.kiro/specs/enquiry-data-layer/` (`requirements.md`, `design.md`, `tasks.md`)
is the source of truth.

## What the hub is for

When someone submits the event enquiry form on the Marthrown website
(weddings, parties, festivals), the hub creates an enquiry record
automatically. The team then manages that enquiry through to a confirmed
booking. The hub also shows every booking in one place.

Accommodation (yurts, cottages, camping and so on) is booked by guests through
the native WP Booking System (WPBS) forms and calendars. The hub only
**displays** those bookings.

## What is built (on `develop`)

- **Enquiry Store.** The plugin owns its enquiry tables (`meh_` prefix).
  FluentCRM Pro holds the contact only (list, tags, email).
- **Intake.** The website form posts a webhook to a public REST endpoint,
  authenticated by a shared secret, with duplicate detection and rate limiting.
  Staff can also create an enquiry by hand and edit it afterwards.
- **Lifecycle.** `new` → `contacted` → `quoted` → `converted` / `lost` →
  `closed`. Forward-only. A daily cron closes `converted` and `lost` enquiries
  after 7 days. Closed enquiries are read-only. Notes, history trail, CSV export.
- **Enquiry to booking.** `BookingCreator` creates an accepted WPBS booking on
  a chosen calendar and date range, blocks the days, links it to the enquiry and
  moves the enquiry to `converted`. It sends no email and takes no payment.
- **Bookings.** Read live from WPBS (`wpbs_get_bookings`), never copied.
  Period tabs, status tabs, search, filters, CSV export, month calendar view.
- **Manager access** to WPBS Discounts and Coupons
  (`includes/class-wpbs-capabilities.php`).
- **UI.** React app (`src/`) at the front-end `/bookings` route, behind the
  `/admin-console` login. Polls every 60 seconds.

## Current priorities

1. New enquiries sit at the top of the enquiry list until actioned (newest first).
2. New bookings sit at the top of the bookings list until a staff member
   acknowledges them (newest first). WPBS auto-accepts accommodation bookings,
   so its Pending status cannot tell staff what is new.
3. An event enquiry can be taken all the way to a confirmed booking. Staff
   finish price and payment by hand in WPBS. The customer gets WPBS's own
   confirmation email; the hub sends no email itself.
4. Release `develop` to `main`.

Decisions: the hub stores no payment data. Since 1 Dec it stores a **quoted
price** per enquiry (staff only, never from the website form), as a note that
follows onto the booking; payments, deposits and refunds stay in WPBS. Date clashes **warn
only** — nothing is blocked and nothing is written to WPBS.

Parked (do not build): group bookings, a priced product catalogue in the hub,
pulling Outlook or Airbnb emails into the hub.

## Rules for Claude Code

- Work on a new branch from the latest `develop` (e.g. `claude/<short-name>`).
  Open the pull request against `develop`.
- **Never merge to `main`. Never deploy.**
- Follow the spec. When behaviour changes, update its `requirements.md` and
  `tasks.md` (and `design.md` where the design changes).
- **Never write to WPBS tables.** Read through the WPBS API (`wpbs_get_*`
  and friends). The one existing exception is `BookingCreator`, which uses the
  WPBS API (`wpbs_insert_booking`, `wpbs_insert_event`) to create bookings.
- Extra state goes in the plugin's own tables, named with the `meh_` prefix,
  managed by the Schema manager (`includes/class-schema.php`) with a schema
  version bump and a migration. **Migrations never drop data.**
- FluentCRM is for contacts only. Never store enquiry workflow state there.
- Hosting is IONOS shared hosting. Loopback HTTP is blocked: use direct PHP
  calls, never `wp_remote_*` to the same site.
- Keep PHP **7.4 compatible** (no union types, no `match`, no named args,
  no nullsafe operator, no constructor promotion).
- UI copy is plain English. Colour pairings meet WCAG AA at least, AAA where
  possible.
- Staging records carry the `TEST_` prefix. Never create test data on the live
  site.

## Branches and deploys

- `main` deploys to the live plugin folder (`.github/workflows/deploy-production.yml`).
- `develop` deploys to the `marthrown-enquiry-hub-staging` plugin folder
  (`.github/workflows/deploy-staging.yml`).
- Both use SFTP via lftp. `.lftp_ignore` keeps dev files off the server
  (`src/`, `tests/`, `.kiro/`, `vendor/`, `node_modules/`, `readme.md`,
  `CLAUDE.md`, ...). Add any new dev-only file there.

## Tests

```bash
composer install && npm ci       # once
npm run test:php:pure            # PHPUnit, no WordPress needed
npm run test:php:wp              # PHPUnit against real WordPress + MySQL
npm run test:js                  # Jest for the React app
npm run build                    # production bundle
```

- `pure` suite (`tests/pure/`): no WordPress functions, no database.
- `wordpress` suite (`tests/wordpress/`): needs the WordPress PHPUnit test
  library (`WP_TESTS_DIR`) and a database (`npm run db:start`), or use
  `npm run env:start` + `npm run test:php:wp-env` with Docker.
- Tests are **property tests** in the Eris style: generators in
  `tests/Generators.php`, iteration counts in `tests/Iterations.php`. Each
  names the spec property it checks. Follow the same style for new tests.
- Fakes live in `tests/fakes/` — use `FakeWpbs` for WPBS, `FakeCrm` for
  FluentCRM.
- If a suite cannot run, say so in the PR and in the task's Claude Notes.

## Layout

- `marthrown-enquiry-hub.php` — plugin bootstrap and hooks.
- `includes/` — one class per file: store, schema, migrations, intake,
  lifecycle, REST controllers, booking creator, WPBS source, settings.
- `src/` — React app built with `@wordpress/scripts`.
- `assets/` — CSS for the admin and front-end screens.
- `.kiro/specs/enquiry-data-layer/` — requirements, design and task list.
