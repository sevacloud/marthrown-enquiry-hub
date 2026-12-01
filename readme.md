# Marthrown Enquiry Hub

A WordPress plugin that gives the Marthrown management team one place to manage
event **enquiries** (weddings, parties, festivals) from first contact to a
confirmed booking, and to see every **WP Booking System** (WPBS) booking.

The plugin owns its enquiry data. **FluentCRM Pro holds the contact only** — the
person, their list membership, tags and email — never the enquiry's workflow.
Accommodation (yurts, cottages, camping and so on) is booked by guests through
WPBS's own forms; the hub only displays those bookings.

The full behaviour is specified in `.kiro/specs/enquiry-data-layer/`
(`requirements.md`, `design.md`, `tasks.md`). This readme is the overview.

## What it does

- **Enquiry Store** — enquiries live in the plugin's own `{prefix}meh_` tables:
  the enquiry, its one to three candidate date ranges, its event types and site
  exclusivity choices, notes, a history trail and rejected intake attempts. One
  person (one FluentCRM contact) can have many enquiries.
- **Intake** — the website enquiry form posts a webhook to a REST endpoint,
  authenticated by a shared secret, with duplicate detection and rate limiting.
  Staff can also add an enquiry by hand (a phone call or direct email) and
  correct it afterwards.
- **Lifecycle** — `new` → `contacted` → `quoted` → `converted` or `lost` →
  `closed`. It only moves forward. A daily job closes `converted` and `lost`
  enquiries after 7 days; closed enquiries are read-only and can be re-raised as
  a copy. Notes, history and CSV export throughout.
- **New enquiries first** — in the All view, `new` enquiries sit at the top
  (newest first) until someone actions them, and the nav shows how many there
  are.
- **Date clash warnings** — an enquiry warns when its dates overlap an accepted
  or pending booking on the calendars chosen in Settings (default: Full Site and
  Top Site) or another enquiry still in progress. It only warns; nothing is
  blocked.
- **Enquiry to booking** — `BookingCreator` creates an accepted WPBS booking on
  a chosen calendar and date range, blocks the days, links it to the enquiry and
  moves the enquiry to `converted`. It sends no email and takes no payment. The
  hub then shows the booking with an **Open booking in WPBS** button, where
  staff add the price and payment by hand. The hub stores no payment data.
- **Quoted price** — staff can record the price they quoted on an enquiry (the
  New enquiry and edit forms). It is stored in whole pence, every change is in
  the history trail, and it shows in the list, the open enquiry, the CSV export
  and, once converted, on the booking and in the Open in WPBS panel ("Quoted
  price £1,250.00. Add this in WPBS."). The website form and the webhook can
  never set it, and nothing is written to WPBS.
- **Bookings** — read live from WPBS (`wpbs_get_bookings()`), never copied:
  period tabs (All, Current, Upcoming, Past), status tabs (Pending, Accepted,
  Trash), search, filters, CSV export and a month calendar overview.
- **Booking acknowledgement** — WPBS auto-accepts accommodation bookings, so
  its Pending status cannot say what is new. Bookings nobody has acknowledged
  sit at the top, highlighted, with an **Acknowledge** button. The fact is kept
  in the plugin's own `meh_booking_ack` table; nothing is written to WPBS.
- **Manager access to WPBS Discounts and Coupons** (see below).

## Requirements

- WordPress 6.0+
- PHP 7.4+ (keep code 7.4-compatible)
- **WP Booking System** for bookings and conversion.
- **FluentCRM Pro** for contact linkage. Optional at runtime: without it the
  hub still receives, stores and manages enquiries, shows an admin notice, and
  links contacts once FluentCRM Pro is active again.

## Architecture

PHP is a REST API layer; the UI is a React app built with `@wordpress/scripts`
(using WordPress core's bundled `wp-element`, `@wordpress/components` and
`@wordpress/api-fetch`). It runs at the front-end route `/bookings`, behind the
site's login, and polls every 60 seconds.

- **Enquiries** live in the Enquiry Store. The `Schema` class creates and
  upgrades the tables on load (deployment is an SFTP mirror, so activation never
  re-runs), with a stored schema version and migrations that never drop data.
- **Contacts** are upserted into FluentCRM by `ContactLinker`. If FluentCRM
  fails, the enquiry is kept and marked `pending` for a retry.
- **Bookings** are read through WPBS's own API. The plugin writes to WPBS only
  through that API, and only when staff convert an enquiry.
- **Hosting** is IONOS shared hosting, where loopback HTTP requests are blocked;
  the plugin uses direct PHP calls rather than `wp_remote_*` to its own site.

### REST API (`marthrown-enquiry-hub/v1`)

| Method + route | Purpose |
| --- | --- |
| `POST /intake` | Webhook from the website form. Authenticated by the Intake Secret, not a user |
| `GET /enquiries` | Paginated, filtered list with per-status counts and `new_total`; `new` first in the unsorted All view; `has_clash` per row |
| `POST /enquiries` | Create an enquiry by hand |
| `GET /enquiries/{id}` | One enquiry with dates, terms, notes, history, siblings, allowed transitions, `clashes`, `booking_url` |
| `PATCH /enquiries/{id}` | Correct stored values |
| `POST /enquiries/{id}/status` | Move it forward in the lifecycle |
| `POST /enquiries/{id}/notes` | Add a note |
| `POST /enquiries/{id}/duplicate` | Re-raise a closed enquiry as a new one |
| `POST /enquiries/{id}/convert` | Create the WPBS booking |
| `POST /enquiries/{id}/retry-crm` | Retry contact linkage |
| `GET /enquiries/rejections` | Rejected intake attempts |
| `POST /enquiries/migration` | One-off import of enquiries held as FluentCRM contacts (administrators) |
| `DELETE /enquiries/test-records` | Delete staging test enquiries (administrators) |
| `GET /bookings` | Booking list with status and period counts, `counts.unacknowledged`, and `acknowledged` per row |
| `POST /bookings/{id}/acknowledge` | Mark a booking as seen (idempotent) |
| `GET /bookings/calendar?month=YYYY-MM` | Site-wide month overview (cached) |
| `GET /calendars` | Calendar list for the pickers |

CSV exports are nonce-protected `admin-post.php` actions (`meh_export_bookings`,
`meh_export_enquiries`) that honour the current filters.

Every route except `/intake` uses `Auth::rest_permission` and the WordPress REST
nonce (`X-WP-Nonce`). Access is for the roles ticked in Settings → Access
(`administrator`, `manager` and `operations` by default; administrators always).

### Bookings Manager

The bookings view mirrors the WP Booking System "Booking Manager" list. Bookings
are read live via `wpbs_get_bookings()` and use WPBS's native statuses:

- One tab strip: **All / Current / Upcoming / Past** (by date) and **Pending /
  Accepted / Trash** (by WPBS status), with live counts.
- Filters: free-text search, start/end date range, and "hide past bookings".
  The CSV export honours all of them.
- Columns: ID (coloured by calendar), Calendar, Guest, Start date, End date,
  Stay length, Status, and actions: **Acknowledge** on a new booking and
  **View**, which opens it in WPBS.
- **Add booking** opens WPBS's native add-booking screen for a chosen calendar.

Conversion starts from the enquiry, not from this list.

### Settings

The settings screen lives at **wp-admin → Settings → Enquiry Hub**
(administrators only). The hub's side nav shows a **Settings** link for
administrators, plus a link across to **WP Booking System**.

**Access** section — tick which roles may open `/bookings` and use the REST API.
Roles are read from WordPress, so anything added by a user-role-editor plugin
appears automatically. Administrators are always allowed (and their checkbox is
disabled) so access can't be locked out; untick other roles to disable them for
testing.

### WPBS Discounts and Coupons access

WP Booking System requires `manage_options` on its **Discounts** and **Coupons**
screens. Its user-restrictions module (WPBS → Settings → General → *User Role
Permissions*) relaxes that for calendars, bookings, reporting, forms and the
dashboard, but it was never wired to those two screens, so they stay
administrator-only however WPBS is configured.

`class-wpbs-capabilities.php` closes the gap for the **manager** role, through
WPBS's own capability filters — no changes to the plugin. A manager sees the WP
Booking System menu with Discounts and Coupons in it and nothing else, since
WordPress tests every other submenu against its own capability. Administrators
are unaffected, and the grant lowers the requirement to `read` rather than
handing out `manage_options`.

The role list is deliberately its own, not the **Access** list above: discounts
and coupons are money, and being admitted to work enquiries and bookings is a
wider grant than should carry pricing rights with it. Widen or move it with the
`meh_wpbs_discounts_roles` filter (or edit `WpbsCapabilities::ROLES`);
`meh_wpbs_discounts_access` has the last word on an individual request.

WPBS's discount and coupon write handlers verify a nonce and no capability at
all, so page visibility is otherwise the only thing between a user and deleting
every discount. The same class guards each `wpbs_action_*` mutation ahead of
WPBS's handler, so the manager role governs the writes as well as the view.

### Bookings settings

On **Settings → Enquiry Hub → Bookings**:

- **Guest name field** / **Guest email field** — the booking-form field label
  (or field ID) to read the guest name/email from (falls back to heuristics).
- **Calendars checked for clashes** — the calendars an enquiry's dates are
  checked against. Until saved, the calendars named "Full Site" and "Top Site".

### Booking calendar

The side nav has a **Booking calendar** view: a site-wide month grid across all
calendars, showing pending/accepted bookings as bars. To keep it fast on large
datasets it:

- loads **lazily** — only when the Booking calendar is opened, so it never
  blocks the other pages;
- fetches **one month at a time** via `GET /bookings/calendar`;
- is **cached server-side** for a few minutes (filter `meh_calendar_cache_ttl`,
  invalidated when a conversion writes into a month);
- has **no background polling** (manual Refresh + month navigation instead).

**Placeholders** — manual day markers (WPBS *events* with `booking_id = 0` and a
non-default legend item, e.g. blocked days set by hand) are fetched per calendar,
grouped into consecutive-day spans, and drawn as dashed striped bars so they're
clearly distinct from real bookings.

### Enquiry calendar and timeline

Enquiries have calendars of their own, separate from bookings and not stored in
WP Booking System. The **Enquiries** page is laid out like WPBS's edit-calendar
screen: a month calendar on the left (weeks from Monday), with the search and
filter controls under it, and the enquiry list on the right. Each enquiry's
dates fill the day squares in its status colour, joined from day to day, with a
thick edge on the first and last day; alternative dates are striped. The
calendar stays in view while the list scrolls; choosing a day shows only the
enquiries with dates on that day. Click anywhere on a row in the list to open
that enquiry. The **Enquiry timeline** page draws every enquiry's candidate dates
for a month from the Enquiry Store (`GET /enquiries/calendar?month=YYYY-MM`),
one row per enquiry. The ideal dates are a solid bar, alternatives an outlined
bar labelled "Alt 1", "Alt 2" (they can be hidden), and each bar is coloured by
status, with the status also in words. Tick boxes show or hide each status
(Lost and Closed start hidden). Choosing a bar or a name opens the enquiry. A
new enquiry is on the calendar as soon as it is created, and a corrected date
moves straight away.

### Layout

Enquiries and bookings are managed separately. The side nav has four pages:

| Page | Address | What it shows |
| --- | --- | --- |
| **Enquiries** | `/bookings/` | Month calendar and search beside the enquiry list; the open enquiry (`?enquiry=<id>`) |
| **Enquiry timeline** | `/bookings/enquiry-calendar/` | One row per enquiry across the month, by status |
| **Bookings** | `/bookings/bookings/` | The WPBS bookings list and acknowledging |
| **Booking calendar** | `/bookings/calendar/` | WPBS bookings by month, by calendar |

The "new enquiries" count sits on Enquiries and the "new bookings" count on
Bookings, both kept up to date whichever page is open.

### File structure

```
marthrown-enquiry-hub/
├── marthrown-enquiry-hub.php        # bootstrap, includes, activation, schema upgrade on load
├── includes/
│   ├── class-schema.php             # owns every meh_ table; versioned, non-destructive upgrades
│   ├── class-enquiry-store.php      # enquiry persistence
│   ├── class-enquiry-query.php      # pure filter-to-SQL for the list (new-first ordering)
│   ├── class-intake-endpoint.php    # POST /intake, secret check
│   ├── class-intake-handler.php     # webhook guards (duplicates, rate limit)
│   ├── class-enquiry-creator.php    # the one creation path (webhook and manual)
│   ├── class-enquiry-editor.php     # corrections
│   ├── class-enquiry-validator.php  # field rules, two profiles
│   ├── class-lifecycle.php          # forward-only transitions
│   ├── class-auto-close-job.php     # daily close of settled enquiries
│   ├── class-contact-linker.php     # FluentCRM contact upsert (contacts only)
│   ├── class-booking-creator.php    # enquiry → WPBS booking
│   ├── class-booking-ack.php        # booking acknowledgement (meh_booking_ack)
│   ├── class-clash-detector.php     # date clash warnings
│   ├── class-source-wpbs.php        # WPBS list-view reader + shared helpers
│   ├── class-calendar-reader.php    # month overview + placeholders (cached)
│   ├── class-rest-enquiries.php     # REST: enquiries
│   ├── class-rest-bookings.php      # REST: bookings, acknowledge, calendars
│   ├── class-settings.php           # settings screen
│   ├── class-wpbs-capabilities.php  # opens WPBS Discounts/Coupons to managers
│   ├── class-frontend-bookings.php  # /bookings route hosting the React app
│   └── …                            # auth, clock, log, history, notes, exports, migration
├── src/                             # React source (built by wp-scripts)
├── build/                           # compiled bundle (CI only, git-ignored)
├── assets/                          # frontend.css, admin.css
├── tests/                           # PHPUnit (pure + wordpress suites), fakes, generators
└── .kiro/specs/enquiry-data-layer/  # requirements, design, tasks
```

## Build

```
npm install
npm run build      # outputs build/index.js + build/index.asset.php (+ css)
npm start          # watch mode for development
```

CI runs `npm install && npm run build` before the SFTP deploy, and only the
compiled `build/` ships (see `.lftp_ignore`). Commit a `package-lock.json` to
switch CI to `npm ci` with dependency caching.

## Testing

PHP tests use PHPUnit with [Eris](https://github.com/giorgiosironi/eris) for
property-based testing; JS tests use `wp-scripts test-unit-js` (Jest). Nothing
test-related deploys — `vendor/`, `tests/`, `phpunit.xml`, `composer.json` and
`.wp-env.json` are all in `.lftp_ignore`.

### Two suites

`phpunit.xml` declares two suites, and the split matters:

| Suite | Needs | Covers |
| --- | --- | --- |
| `pure` | PHP + Composer only | Anything touching no WordPress function and no database: `Validator`, `EnquiryQuery`, `FieldMapper`, `Clock` |
| `wordpress` | a WordPress checkout **and** a live MySQL/MariaDB | `Schema`, `EnquiryStore`, `HistoryRecorder`, `Lifecycle`, notes, intake, CRM linkage, REST routes |

Run them with `npm run test:php:pure`, `npm run test:php:wp`, or `npm run
test:php` for both.

### Prerequisites

**PHP 8.2** with `mbstring`, `openssl`, `curl`, `zip`, `mysqli` and `pdo_mysql`.
On Windows, `winget install --id PHP.PHP.8.2 --scope user` works without
administrator rights. One gotcha: the shipped `php.ini` leaves `extension_dir`
commented out, so PHP falls back to its compiled-in default of `C:\php\ext` and
**every** extension fails to load. Set it to an absolute path:

```ini
extension_dir = "C:/Users/<you>/AppData/Local/Microsoft/WinGet/Packages/PHP.PHP.8.2_Microsoft.Winget.Source_8wekyb3d8bbwe/ext"
```

`mbstring` is not optional — the validator's truncation and the history
recorder both rely on `mb_strlen`/`mb_substr`.

**Composer**, then install the dev dependencies:

```
composer install
npm install
```

### Local route (no Docker)

Preferred where Docker Desktop is unavailable, needs no administrator rights and
no WSL. Three pieces: a WordPress checkout, a database, and two environment
variables.

**1. WordPress test library** — a shallow clone is enough:

```
git clone --depth 1 --branch trunk https://github.com/WordPress/wordpress-develop.git C:\Users\<you>\dev\wordpress-develop
```

Create `wordpress-develop/wp-tests-config.php` (copy
`wp-tests-config-sample.php` and edit). It must define `ABSPATH` pointing at the
checkout's `src/` directory, plus the database constants below. Values there are
test-only — that database holds nothing real, so the salts can be any fixed
strings.

**2. MariaDB from the ZIP archive** — no installer, no service, no admin.
Download `mariadb-<version>-winx64.zip`, verify its published SHA-256, unzip it,
then initialise a data directory:

```
mysql_install_db.exe --datadir=C:\Users\<you>\dev\mariadb-data
```

Create the test database and a non-root user for it:

```sql
CREATE DATABASE meh_tests DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'meh_test'@'127.0.0.1' IDENTIFIED BY '<password>';
GRANT ALL PRIVILEGES ON meh_tests.* TO 'meh_test'@'127.0.0.1';
GRANT ALL PRIVILEGES ON `meh\_tests\_%`.* TO 'meh_test'@'127.0.0.1';
```

That second grant is what lets several PHPUnit processes run at once — see
[One database per PHPUnit process](#one-database-per-phpunit-process).

The server binds to `127.0.0.1` only and runs on port 3307, keeping it off the
default port and unreachable from the network. It is a disposable test database:
the WordPress test bootstrap drops and recreates its tables on every run, so
never point these settings at anything you care about.

**3. Environment variables** (user scope, no admin needed). All three have
defaults, so a shell that never set them still works if your layout matches the
one above:

| Variable | Value | Default when unset |
| --- | --- | --- |
| `WP_TESTS_DIR` | `…\wordpress-develop\tests\phpunit` | `%USERPROFILE%\dev\wordpress-develop\tests\phpunit` |
| `MEH_DB_DATA` | `…\mariadb-data` | `%USERPROFILE%\dev\mariadb-data` |
| `MEH_DB_PORT` | `3307` | `3307` |

Add the MariaDB `bin` directory to your PATH so `npm run db:start` resolves
`mysqld`. `tests/bootstrap.php` reads `WP_TESTS_DIR` (falling back to
`WP_PHPUNIT__DIR`, `/wordpress-phpunit`, `/tmp/wordpress-tests-lib` and the
default above), so no code change is needed to switch between routes.
`npm run db:start` and `npm run db:stop` go through `tests/db.js`, which fills in
`MEH_DB_DATA` and `MEH_DB_PORT` the same way.

Then, in two terminals:

```
npm run db:start      # leave running; Ctrl-C or `npm run db:stop` to halt
npm run test:php
```

The WordPress bootstrap shells out to a `php` binary of its own, so **PHP must
be on your PATH**, not just reachable by absolute path — an easy failure to
misread, because it surfaces as `'php' is not recognized`.

### Docker route

`.wp-env.json` is configured, so if you have Docker Desktop and WSL2:

```
npm run env:start
npm run test:php:wp-env
```

The per-run database applies here too, and the container's database user can
create one. If a container ever refuses, run PHPUnit with `MEH_TESTS_DB_NAME` set
to wp-env's own test database to fall back to sharing it.

This needs administrator rights to install WSL2 and Docker Desktop, and on a
corporate machine Docker Desktop may require a paid licence. The local route
above exists to avoid that chain entirely.

### One database per PHPUnit process

The WordPress test library reinstalls WordPress on every invocation, and
installing starts by dropping the core tables. Two PHPUnit processes pointed at
one database therefore sabotage each other: the second process's install removes
`wptests_options` from under the first, which surfaces as
`Table 'meh_tests.wptests_options' doesn't exist` part-way through a run, or as a
deadlock, in tests that pass perfectly well on their own.

So each process gets its own database, `meh_tests_<pid>`, created empty before
the install and dropped when the process exits. Nothing else changes: the table
prefix stays `wptests_`, so the tests that take `$wpdb->prefix` and add a segment
of their own are untouched, and so are the ones that swap in a fixed prefix like
`mehfacts_` — two runs can use the same table names because they are in different
databases.

Two knobs, both rarely needed:

| Variable | Effect |
| --- | --- |
| `MEH_TESTS_DB_NAME` | Use this database as-is. Neither created nor dropped. `MEH_TESTS_DB_NAME=meh_tests` restores the old single shared database, and with it the collisions above. |
| `MEH_TESTS_RUN_ID` | Use this instead of the process id in the database name, for a CI matrix that would rather name its own. |

The wiring is `tests/wp-tests-config.php`. `DB_NAME` is a constant, read both here
and in the separate PHP process the library shells out to for the install, so it
cannot be changed after the fact — that file defines it first, then defers to your
own `wp-tests-config.php` for the credentials, `ABSPATH`, salts and prefix. Your
config file needs no edit; `tests/bootstrap.php` passes its location along.

If a run is killed outright, its database survives. They are harmless and named
distinctly, but to sweep them up:

```sql
SHOW DATABASES LIKE 'meh\_tests\_%';
```

### Property-based testing

The design defines 58 correctness properties, each with its own test task in the
implementation plan. `tests/Generators.php` holds the shared Eris generators —
valid enquiries, Candidate Date Range lists of one to three ranges, term sets of 0 to 20, values at
exactly their stored capacity, `total_guests` boundaries of 1 and 10000, and an
adversarial string set (`'`, `"`, `\`, `--`, `;`, `%`, `_`, `%s`, `%d`) used to
prove every submitted value is bound rather than interpolated into SQL.

`tests/fakes/` holds in-memory stand-ins for FluentCRM (`FakeCrm`) and WP
Booking System (`FakeWpbs`), so the CRM and booking paths are testable with
neither plugin installed. Both register their global function shims only when the
real function is absent, so a test run inside a site that has them active still
exercises the real API.

**Eris API version.** Eris 0.14 exposes generators as static methods on
`Eris\Generators` — `\Eris\Generators::choose( 1, 10 )`. Other versions expose
namespaced *functions* instead, as `Eris\Generator\choose( 1, 10 )`. The two are
not interchangeable and picking the wrong one breaks every call site at once, so
`tests/pure/HarnessTest.php` pins it deliberately: if an Eris upgrade changes the
API, that one test fails rather than every property test failing obscurely.

Note also that `tests/Generators.php` declares a class called `Generators` of its
own, so it cannot `use Eris\Generators` — the names collide. It refers to Eris
by fully-qualified name for that reason.

**Verifying WordPress-independence.** `npm run test:php` runs both suites in one
PHPUnit process, and because the `wordpress` suite needs WordPress, WordPress
ends up loaded for the whole run. Only `npm run test:php:pure` genuinely proves
the pure code needs no WordPress — `tests/bootstrap.php` skips the WordPress boot
entirely when that suite is named. Run the pure suite on its own before trusting
that property.

## Enquiry intake

The website enquiry form (Kadence Forms) sends a **webhook** to
`/wp-json/marthrown-enquiry-hub/v1/intake` on submit. The endpoint checks the
Intake Secret, maps the payload's fields by label (or by the mappings in
**Settings → Enquiry Hub → Intake**), validates them, applies duplicate
detection (same email and dates within 15 minutes) and a per-email rate limit,
then creates the enquiry and links the contact in FluentCRM. Anything refused is
kept in the rejections log, so a real enquiry can always be found and recreated.
The form's own stored entries remain the backstop if a webhook never arrives.

The nine webhook fields are `first_name`, `last_name`, `email`, `phone`,
`total_guests`, `date_ranges` (one to three, the first being the ideal dates),
`event_type`, `site_exclusivity` and `message`. A hand-made enquiry needs only
the name, email and ideal dates.

The only cron event is the daily auto-close. There is no email polling; legacy
cron events from earlier versions are cleared on activation and deactivation.

### Intake secret transport

The intake endpoint accepts the Intake Secret two ways: the
`X-MEH-Intake-Secret` request header (preferred) or a `meh_secret` query
parameter on the destination URL (fallback). **The header transport is the one in
use.**

The Kadence Blocks Pro version installed on the live site cannot send a custom
request header — its webhook Submit Action offers a destination URL and
form-field-to-webhook mappings and nothing else — so the plugin attaches the
header itself. Because the form and the plugin are on the same site, the webhook
POST is a loopback request WordPress makes while handling the submission, and
`IntakeEndpoint::attach_secret_header()` adds the header to it through
`http_request_args`. The filter is registered in `IntakeEndpoint::init()` on
`plugins_loaded`, well before form processing, so it is in place by the time
Kadence calls `wp_remote_post()`.

`http_request_args` fires for **every** outbound request WordPress makes, so the
filter is scoped tightly: it attaches nothing unless the request is going to this
site's own host and port *and* resolves to the intake route itself (compared
against `IntakeEndpoint::url()`, handling both the pretty-permalink path and the
`rest_route` query parameter). It attaches nothing when no secret is stored, and
it never overwrites an `X-MEH-Intake-Secret` header the request already carries.

The `meh_secret` query parameter remains supported as the fallback for a sender
that is not on this site or that WordPress does not make the request for. It is
the **weaker** transport: a secret in the request URL is written into server
access logs, where a header is not — which is why the Settings screen states that
next to the Intake Secret control (Requirement 16.15).

**What an administrator configures on the form.** The Kadence webhook Submit
Action needs two things and no secret:

1. **Destination URL** — the intake endpoint, shown on **Settings → Enquiry Hub →
   Intake** (typically `https://<site>/wp-json/marthrown-enquiry-hub/v1/intake`).
   Leave the secret off the URL; the plugin supplies it in the header.
2. **Field mappings** — one entry per form field. Payload field names are matched
   to enquiry fields by label, ignoring case and separators, so a field labelled
   "First Name" supplies `first_name` with nothing configured. Where a name does
   not match, set the payload field explicitly in the Intake section's nine
   mapping controls. Add one field holding the form's own identifier and name it
   in **Form identifier field** so the enquiry's `source` records which form sent
   it; without it the enquiry is recorded as `webhook:unidentified`.

The Intake Secret itself is set once in Settings and never appears on the form.

> **Check on staging.** The header transport relies on the form's webhook being a
> loopback request from the site to itself, and IONOS shared hosting is known to
> block loopback HTTP requests. If submissions do not arrive (the sign-off
> checklist's first intake test will show it), that is the first thing to
> investigate.

### Enquiry lifecycle

`new` → `contacted` → `quoted` → `converted` / `lost` → `closed`

Status lives on the enquiry in the Enquiry Store, never in FluentCRM. The
lifecycle only moves forward, and the API offers each enquiry only the moves
allowed from where it is. `converted` and `lost` close themselves after 7 days
(filter `meh_auto_close_days`). A closed enquiry cannot be edited; re-raise it to
continue with a copy.

## Deployment

Deployment is handled by GitHub Actions (see `.github/workflows`) over **SFTP**
using `pressidium/lftp-mirror-action` (lftp mirror), the same approach proven on
the IONOS-hosted sibling projects. It works on managed hosts with SFTP-only
access and no shell.

- Pushes to the **`develop`** branch deploy to the **`marthrown-enquiry-hub-staging`**
  folder on the WordPress site.
- Merging to **`main`** (a manual action, behind the `production`
  environment's approval) deploys to the live **`marthrown-enquiry-hub`**
  folder.

Repo/dev files are skipped via `.lftp_ignore`. Checkout uses `fetch-depth: 0`
so `restoreMTime` can set file times from git history and avoid re-uploading
everything each run.

### Required repository secrets

| Secret            | Purpose                                                       |
| ----------------- | ------------------------------------------------------------- |
| `SFTP_HOST`       | SFTP host                                                     |
| `SFTP_PORT`       | SFTP port (e.g. 22)                                           |
| `SFTP_USER`       | SFTP username                                                 |
| `SFTP_PASS`       | SFTP password                                                 |
| `SFTP_REMOTE_DIR` | Path to the site's `wp-content/plugins` dir (no trailing `/`) |

The workflows append the plugin folder to `SFTP_REMOTE_DIR`
(`…/marthrown-enquiry-hub-staging` for develop, `…/marthrown-enquiry-hub` for
main), so a single path secret covers both targets.

The mirror is additive/update-only (no `--delete`), matching the sibling
projects, so removing a file from the repo won't delete it on the server. Add
`options: --delete` to a workflow if you want an exact mirror.

## Front-end bookings page (`/bookings`)

The hub is available on the front end at `https://<site>/bookings`, without
creating a WordPress page. A rewrite rule serves the React app in a lightweight
shell that calls `wp_head()`/`wp_footer()`, so it **inherits the active theme's
stylesheet** and shows the **site's custom logo** (falling back to the site name)
in the header.

It is kept out of search engines three ways: a `noindex,nofollow` meta tag, an
`X-Robots-Tag: noindex, nofollow` response header, and a `Disallow: /bookings/`
line added to `robots.txt`. It also requires login, so crawlers only ever see the
login redirect.

Access is restricted:

- Not logged in → redirected to the login page, and back to the exact hub page
  they asked for (view and open enquiry included) after login. The login URL
  is, in order: the address a login-hiding security plugin gives
  `wp_login_url()` (so its masked form is used exactly); the site's login slug
  from the `MEH_LOGIN_SLUG` constant (default `admin-console`); or plain
  `wp_login_url()`. Override the whole URL with the `meh_login_url` filter. A
  short-lived `meh_return_to` cookie (15 minutes, HTTP-only, hub paths only)
  brings the user back to the hub even if the login screen drops
  `redirect_to`.
- Logged in without permission → `403`.
- Allowed roles: `administrator`, `manager`, `operations` (administrators always
  pass). Adjust with the `meh_allowed_roles` filter:

```php
add_filter( 'meh_allowed_roles', function ( $roles ) {
    $roles[] = 'events_team';
    return $roles;
} );
```

The rewrite rule is registered on every request, but a registered rule only
answers a URL once a flush has written it into the `rewrite_rules` option. That
flush used to happen on activation alone — and deployment here is an SFTP file
mirror that never re-activates the plugin, so `/bookings` 404ed on any
environment the files were mirrored into, or where anything else flushed the
rules while this plugin was inactive. Re-saving permalinks was the manual repair.

It is no longer needed. `FrontendBookings::maybe_flush()` runs on `wp_loaded` and
flushes once per deployed version, recording the version in the
`meh_rewrite_version` option so a working route costs nothing on later requests.
`wp_loaded` rather than `init` because a flush stores the whole rule set and can
only store what has been registered when it runs: flushing part-way through
`init` would drop every rewrite, post type and taxonomy registered after this
plugin and 404 other people's URLs instead.
If the rule goes missing after that, it is flushed for once more and then left
alone, because a rule something else filters away for good must not cost a flush
on every request. Sites on plain permalinks are skipped entirely — they store no
rewrite rules at all, and the query var still works: `/?meh_bookings=1`.

## Staging test records

The staging copy deploys to `marthrown-enquiry-hub-staging/` on the same
WordPress site as production. To keep test data separable, while running in
staging:

- every enquiry is stored with `is_test` set and badged **Test** in the hub
  (a **Hide test records** toggle filters them out), and an administrator can
  delete them all through `DELETE /enquiries/test-records`;
- every FluentCRM contact created is given a `TEST_` name prefix (the
  `MEH_TEST_PREFIX` constant changes it) and tagged `test-record` for bulk
  removal in FluentCRM before go-live;
- bookings made by converting an enquiry get the same name prefix.

Never create test data on the live site.

Staging is detected in this order: an explicit `MEH_ENVIRONMENT` constant, then
`wp_get_environment_type()`, then the plugin running from a `-staging` folder.
Override the result with the `meh_is_staging` filter if needed:

```php
add_filter( 'meh_is_staging', '__return_true' );
```

The staging GitHub Actions workflow writes a `meh-environment.php` marker at
deploy time that defines `MEH_ENVIRONMENT` as `staging`. That file is
git-ignored and only the staging workflow creates it; the production workflow
never does, and it deploys to a different folder, so production is never flagged
as staging.
