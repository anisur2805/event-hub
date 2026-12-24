# Event Hub — Architecture

Greenfield WordPress plugin: `event-hub`. Events + RSVP with capacity-aware registration, admin RSVP management, ICS export, four Interactivity API blocks (Event List, Event Card, RSVP Button, Event Calendar) plus a server-rendered Event Categories block.

Display works with JS disabled (all content is server-rendered). RSVP submission requires JS (DECISIONS #4, #13): without JS the cards still show the live count, the submit is a `type="button"` with no handler, and a `noscript` line explains that JavaScript is required.

## Stack

| Layer | Choice |
| --- | --- |
| PHP 8.1+ / WP 6.7+ | `declare(strict_types=1)`, PSR-4 `EventHub\` → `includes/` |
| DB | Custom table `{prefix}eh_rsvps`, versioned dbDelta migration, option `event_hub_db_version` |
| Frontend | @wordpress/scripts 37, TypeScript strict, Interactivity API (`viewScriptModule`, namespace `event-hub`), no jQuery |
| Tests | PHPUnit (33 test classes, WP test suite via wp-env) is the executed suite. `tests/jest/` currently holds only config + a style mock (no specs) and `tests/e2e/` only the Playwright config (no specs); manual Playwright verification lives in `scripts/verify-*.mjs`. |
| CI | GitHub Actions, three jobs: `php-static` (PHPCS + PHPStan), `js-static` (build + tsc + ESLint), `unit` (PHPUnit via wp-env). No Jest or Playwright job yet. |

## Directories

```text
event-hub.php          Plugin header + bootstrap (strict types, autoload, constants, instance)
includes/              PHP classes, PSR-4 EventHub\, one class per file, FileName = class name
  Plugin.php           Registers CPT/tax/meta, REST, blocks, patterns, assets, migrations, ICS/CSV routes
  Series_Engine.php    Recurring events (§3.2): materializes child occurrences from series seeds
  Rsvp_Repository.php  All {prefix}eh_rsvps SQL; capacity-safe writes
  Rest_Controller.php  event-hub/v1 routes (thin; delegates to repository)
  Ics_Exporter.php     RFC 5545 writer
  Csv_Exporter.php     Admin CSV export + formula-injection neutralizer
  Render_Blocks.php    Shared server-render helpers for all blocks (cards, list, categories, calendar, single)
  Admin_Page.php       Admin menu + container for the React RSVP screen
  Migrations.php       Versioned dbDelta runner
  Webhooks.php         Outbound RSVP webhooks (WP-Cron delivery, HMAC signing; docs/WEBHOOKS.md)
src/                   TypeScript: blocks/, admin/, compiled to build/ by wp-scripts
build/                 Build output (gitignored, DECISIONS #7): produced by `npm run build` locally/CI and required at runtime
patterns/              patterns/events-grid.php, patterns/featured-event-hero.php
tests/                 phpunit/, jest/, e2e/
bin/                   seed.php (WP-CLI), load tests
docs/                  This file, API.md (REST contract), THREAT-MODEL.md, DECISIONS.md
```

## Runtime flow

1. `event-hub.php`: `declare(strict_types=1)`; Composer autoload (`EventHub\` → `includes/`); constants `EVENT_HUB_VERSION`, `EVENT_HUB_DB_VERSION`; requires `vendor/autoload.php` if present (dev), otherwise a small SPL autoloader fallback (decision #8) so the plugin runs without a dev install.
2. On `plugins_loaded`: instantiate `EventHub\Plugin`, which registers CPT, taxonomy, meta, REST controller, blocks, patterns, i18n, and the migration hook. Not a singleton — bootstrap owns the single instance; nothing uses a global container.
3. Database: on `init` (and via WP-CLI `event-hub-migrate` command) compare `get_option('event_hub_db_version')` to `EVENT_HUB_DB_VERSION`; if lower, run migrations in order. When current, the check is one cached option read. Migration 1 (v1.0.0): `dbDelta()` CREATE TABLE `{prefix}eh_rsvps` + UNIQUE KEY `uniq_event_email` (event_id, email); its leftmost `event_id` is the only per-event index (no separate `KEY event_id`). Later migrations ride dbDelta diffing: 1.2.0 added `checked_in_at DATETIME NULL`, 1.3.0 added `manage_token CHAR(64) NULL` + `KEY manage_token` (SHA-256 hash of the per-row manage token, DECISIONS #39), 1.4.0 added `guests INT UNSIGNED NOT NULL DEFAULT 1` (seats, DECISIONS #41), 1.5.0 added `reminded_at DATETIME NULL` (reminder sweep, DECISIONS #48), 1.6.0 added `status_notified_gen BIGINT UNSIGNED NOT NULL DEFAULT 0` (status-notice dedupe, DECISIONS #49), 1.7.0 added `phone VARCHAR(32) NULL` + `attendee_note VARCHAR(500) NULL` (DECISIONS #65), 1.8.0 added `checkin_code CHAR(24) NULL` + `UNIQUE KEY checkin_code` (QR check-in pass, UF-06 / DECISIONS #75). Uninstall: `uninstall.php` drops the table, deletes options + all plugin posts + their meta.
4. RSVP write path (race safety): `Rsvp_Repository::create()` runs a per-event advisory lock plus ONE atomic insert on the custom table — `INSERT ... SELECT` where the WHERE clause re-checks capacity inside the INSERT, guarded by the UNIQUE(event_id,email) key for duplicates. No check-then-insert gap; failures map to `409` (`eh_duplicate` / `eh_capacity_full` / `eh_busy`) per API.md. Capacity NULL = unlimited; 0 = full. DECISIONS #5 and #14 detail the SQL and the lock.
5. Blocks (all dynamic `render.php`, apiVersion 3):
   - `event-hub/event-list` — attributes: `categoryId`, `postsPerPage`, `showFilters`, `layout` (`grid`|`list`). Server renders full markup + `data-wp-interactive="event-hub"`; the filter controls re-fetch via an Interactivity Router-free fetch to REST `GET /event-hub/v1/events` (public read endpoint, see API.md) and swap card markup client-side; RSVP buttons are iAPI-bound and update the live count.
   - `event-hub/event-card` — presentational inner block used by list; also standalone (renders one event by `eventId` attribute). Shares helpers with list via `Render_Blocks`.
   - `event-hub/rsvp-button` — standalone button; attributes `eventId`. Interactivity store keeps per-event count + status; POSTs to `POST /event-hub/v1/rsvp` with the nonce from `wp_interactivity_state()`.
   - `event-hub/event-calendar` — attribute `initialMonth` (YYYY-MM or '' = current). Server renders the FULL month grid inside a `data-wp-router-region="event-hub-calendar"`; prev/next are real GET links carrying `?eh_month=YYYY-MM` that work without JS. With JS, `actions.calendarNav` (registered onto the shared `event-hub` store from the calendar's own module, deep-merge pattern) preventDefaults and delegates to the CORE `@wordpress/interactivity-router` `actions.navigate()` — the region swaps server-rendered months; no client grid rebuild, no REST surface. Month window = site-timezone [first 00:00:00, last-day 23:59:59] on `eh_start` (an event belongs to the month it starts in), 200-event cap. `@wordpress/interactivity-router` is a CORE script-module external, never an npm dep; its TS surface is declared ambiently in `src/types.d.ts` (build seam — change only via Architect).
6. Admin: React screen at `admin.php?page=event-hub-rsvps`(React via `@wordpress/components`, built by wp-scripts), listing RSVPs per event with delete + CSV export link (server-side, nonce + capability; see API.md). Nav tabs: RSVPs (default, React) | Summary (`?tab=summary`, server-rendered organizer dashboard — upcoming events with seat-based fill + waitlist depth, recent RSVPs with emails; admin-gated; the admin bundle is not enqueued on the summary tab). A core dashboard widget (`Dashboard_Widget`, registration-gated on `edit_others_posts`) mirrors the same numbers via shared label helpers; `Rsvp_Repository::recent()` backs both (admin-context only — full row shape incl. email).
7. Series engine (`Series_Engine`, ROADMAP §3.2, DECISIONS #44): a series seed is any PUBLISHED `eh_event` with non-empty `eh_series_freq`; occurrences are real published child posts (`post_parent` = seed ID) — ordinary events on every read surface (no query changes anywhere; each occurrence owns its RSVP list). Four pattern-guarded meta keys on the seed: `eh_series_freq` (enum daily/weekly/monthly), `eh_series_interval` (1..366), `eh_series_byweekday` (0=Sun..6=Sat CSV), `eh_series_until` (Y-m-d inclusive). Engine is ADDITIVE-ONLY (never edits/deletes children; children can never seed — `post_parent > 0` refuses at the gate and in the tick query). Materialization is DEFERRED to shutdown on the meta-write path (the editor REST flow applies the four keys one-by-one); save hook materializes synchronously; a twice-daily cron tick re-rolls open-ended series (6-month horizon, 200-spawn run cap) and heals missed spawns; plugin deactivation unschedules. Editor panel: Repeats select + interval + weekday toggles + until; admin list: Series column (seed rule summary / `↳ parent` link on occurrences).
8. ICS: `GET /?eh_eventical=1&event={id}|all` (rewrite endpoint, see API.md) streams `text/calendar`.
9. theme.json integration: all block styles consume `var(--wp--preset--color-*)`, `--wp--preset--font-size-*` and `--wp--preset--spacing-*` tokens. Fallbacks are declared on the plugin's own scoped class selectors in `src/styles/blocks.scss` (not `:root`, so they cannot leak into the theme — DECISIONS #6); the sheet is built to `build/css/event-hub.css` and registered as `event-hub-blocks`.
10. Outbound webhooks (`includes/Webhooks.php`, docs/WEBHOOKS.md): `event_hub_rsvp_created` only SCHEDULES a single WP-Cron event (`event_hub_deliver_webhook`) — the request path never waits on an automation host. Delivery: 5s timeout, no redirects, up to 4 attempts (1/5/15 min backoff), optional `X-Event-Hub-Signature: sha256=<HMAC>`; a stable `X-Event-Hub-Delivery` ID and `X-Event-Hub-Event` header ride each request. The payload deliberately excludes the manage token and its hash (the endpoint can create/read nothing), and logs carry no PII. A ready-to-import n8n workflow ships at `docs/n8n-event-hub-rsvp.json` (Webhook → Set → Google Sheets + Gmail).

## Concurrency

Capacity enforcement is a single `INSERT … SELECT … WHERE` statement (plus UNIQUE-key dedupe) executed while holding a per-event `GET_LOCK` advisory lock (DECISIONS #14). The insert is atomic per statement and same-event writers are serialized by the lock; there is no multi-statement transaction and no explicit `START TRANSACTION`/`COMMIT` (DECISIONS #5). Load test (Phase 5) backs this claim.

## Internal contracts (cross-boundary seams — change only via Architect)

### DB DDL (`{prefix}eh_rsvps`)
```sql
id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
event_id BIGINT UNSIGNED NOT NULL,
name VARCHAR(191) NOT NULL,
email VARCHAR(191) NOT NULL,
status VARCHAR(20) NOT NULL DEFAULT 'going',
guests INT UNSIGNED NOT NULL DEFAULT 1,
created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
checked_in_at DATETIME NULL DEFAULT NULL,
manage_token CHAR(64) NULL DEFAULT NULL,
checkin_code CHAR(24) NULL DEFAULT NULL,
reminded_at DATETIME NULL DEFAULT NULL,
status_notified_gen BIGINT UNSIGNED NOT NULL DEFAULT 0,
phone VARCHAR(32) NULL DEFAULT NULL,
attendee_note VARCHAR(500) NULL DEFAULT NULL,
PRIMARY KEY  (id),
UNIQUE KEY uniq_event_email (event_id, email),
KEY manage_token (manage_token),
UNIQUE KEY checkin_code (checkin_code)
```
No standalone `event_id` key: `uniq_event_email`'s leftmost column covers per-event lookups. `checked_in_at` (DB 1.2.0, ROADMAP §2.2) is written only by `set_checked_in()` — no capacity predicate, no advisory lock (nothing consumes it in capacity math). `guests` (DB 1.4.0, ROADMAP §2.3) reserves N seats per row; capacity predicates count SEATS — `SUM(guests)` over going rows — in both `create()` and `delete_and_promote()`; `counts()['going']/['waitlist']` are seat totals (row count is `COUNT(*)`, `checkedIn` stays a row count). Max seats per row: `Rsvp_Repository::MAX_GUESTS` (10). `phone`/`attendee_note` (DB 1.7.0, ROADMAP §5B, DECISIONS #65): optional attendee contact/note, NULL = not given ('' never stores — `NULLIF` in the INSERT); capped at `MAX_PHONE` (32)/`MAX_NOTE` (500) with pre-INSERT 400 guards (the BUG 4 rule); `normalize_row()` NULL→'' is the single funnel every consumer reads through; the privacy eraser NULLs both (anonymize in place).

### Capacity-safe write (Rsvp_Repository::create)
One statement + advisory lock (decision #14):
1. `SELECT GET_LOCK( 'eh_rsvp_<event_id>', 2 )` — abort `409 eh_busy` if null.
2. Atomic insert (columns shortened for readability; the real statement also writes `guests`, `created_at`, `manage_token`, `phone`, `attendee_note`, with `NULLIF` for the two optional text fields):
```sql
INSERT INTO t (event_id, name, email, status, guests)
SELECT %d, %s, %s, %s, %d FROM DUAL
WHERE %s = 'waitlist'
   OR ( (SELECT COALESCE( SUM( guests ), 0 ) FROM t
         WHERE event_id = %d AND status = 'going')
        < COALESCE( (SELECT CAST(m.meta_value AS UNSIGNED) FROM postmeta m
                     WHERE m.post_id = %d AND m.meta_key = 'eh_capacity'
                       AND m.meta_value REGEXP '^[0-9]+$'), 999999999 ) )
```
Waitlist rows bypass capacity. Missing/empty capacity meta ⇒ unlimited. The predicate counts booked SEATS (`SUM(guests)`) plus the new row's own `guests` (`<= capacity`, UF-01 / DECISIONS #71). Duplicate email ⇒ unique-key error 1062 ⇒ `409 eh_duplicate`; partial room (`0 < remaining < requested`) ⇒ `409 eh_insufficient_seats`; full (`remaining === 0`) ⇒ `409 eh_capacity_full`.
3. `SELECT RELEASE_LOCK(...)` in `finally`.

### Render_Blocks (includes/Render_Blocks.php) public API — used by render.php files
- `summary( int|WP_Post $event ): array` → `{ id:int, title:string, permalink:string, excerpt:string, start:string(ISO8601), end:string, venue:string, externalUrl:string, capacity:int|null, counts:{going:int,waitlist:int}, rsvpOpen:bool, status:string, cutoffClosed:bool, cutoffNotOpen:bool, categories:string[], category_names:string[] }` — `rsvpOpen` folds the §2.4 cutoff verdicts from `Rsvp_Repository::rsvp_cutoffs()`; the flags pick the closed/not-open notice.
- `render_card( array $summary ): string` — complete escaped card HTML (compact header, title link, datetime, venue, excerpt, capacity bar, capacity-aware RSVP region)
- `render_rsvp_button( int $event_id ): string` — RSVP region markup (below)
- `upcoming_events( int $limit, array $categories, array $filters ): array`, `upcoming_query_args( … )`, `upcoming_count( … )`, `upcoming_category_counts()` — one shared definition of "upcoming" for the block, the REST list and the category pills.

### iAPI store `event-hub`
Server state via `wp_interactivity_state('event-hub', [...])` in render.php:
`{ restUrl: string, nonce: string, user: { name:string, email:string }|null }` — `restUrl` is the REST **root** with trailing slash (`rest_url()`, e.g. `…/wp-json/`); every JS consumer appends `event-hub/v1/…` itself. Seeding the namespaced URL double-prefixes the fetch URL (404s browser-side; DECISIONS.md #32).
Button context per event: `{ eventId, capacity, counts:{going,waitlist}, mine:null|"going"|"waitlist", busy:false, feedback:"" }`
Client store (`src/blocks/.../view.js`):
- `actions.rsvpGoing( event )` / `actions.rsvpWaitlist( event )` — generators; each fetch POSTs `{restUrl}event-hub/v1/rsvp` with the status baked in (no conditional arrow in state); on 201 set `mine/counts/feedback` → success panel + count text; on 409 capacity_full → "full — waitlist available"; on 409 duplicate → `mine=existing status` + "already registered"; other errors → generic feedback. `busy` guards double submit. The success panel is revealed by `context.manageUrl` (token URL lives only in the href, T16).
- `actions.filterCategory( event )` / `actions.filterSubmit( event )` — list filters. Any select change or the GET-form Apply submits run the same REST fetch (`GET event-hub/v1/events`) and rebuild cards from the `<template data-eh-card-tpl>`; category pills in the separate categories block are intercepted by a delegated listener in `filter.ts` and drive the same path without a page reload (plain `?eh_category=` links remain the no-JS fallback).
Markup contract: count line is directive-safe — `data-wp-text="context.countText"` (per-event context, resolvable in PHP so SSR text survives the server-side directive processor; a JS-only `state.*` getter resolves to null server-side and wipes the SSR text, DECISIONS.md #30). RSVP region context: `{ eventId, capacity, counts:{going,waitlist}, mine, busy, feedback, full, rsvpOpen, countText, name, email, guests, phone, note }`. Name/email/seats/phone/note bind via `data-wp-bind--value` + `data-wp-on--input|change` to the matching `context.*` field. List region wraps in `data-wp-router-region="event-hub-list"`, carries the ListContext (`categories/selected/postsPerPage/foundText/search/venue/month/busy/hasError`), a `role="status"` found-count line `data-wp-text="context.foundText"`, a GET `<form>` filter (no-JS reload via `?eh_category=slug`, JS submit swallowed by `actions.filterSubmit`), a grid with class `eh-list-grid`, and a `<template data-eh-card-tpl>` card skeleton (`data-eh-slot="day|month|pill|title|titlelink|datetime|venue|online|excerpt|categories|barfill|count|link"`) that filter.ts clones client-side. When the block caps results (`postsPerPage`) below the total match count, the line reads "Showing X of Y events" (server-rendered and after a client fetch, via the `X-WP-Total` response header).

### Admin page seam
PHP page `event-hub-rsvps` (backend `Admin_Page`) renders container `<div id="event-hub-rsvps-root">`, enqueues `build/admin/index.js` (+ `.asset.php` deps) and inline data `window.eventHubAdmin = { restUrl, nonce, events: [{id,title}], initialEventId, exportUrls: { [eventId]: string } }`. CSV export URLs are built **server-side**, one complete nonced URL per event (`Csv_Exporter::export_url()`, entities decoded for a JSON→href path) — the React app only picks `exportUrls[eventId]` and never concatenates a URL or nonce (BUG-1 fix). The endpoint is `admin-post.php?action=eh_export_rsvps&event_id=…&_wpnonce=…`, cap `edit_others_posts` + nonce action `eh_export_rsvps`.
Frontend must build entry `src/admin/index.tsx` → `build/admin/index.js` (webpack entry added in webpack.config.js alongside the standard block entries).

### RSVP form without JS (decision #13)
The fields are server-rendered, but the submit is `type="button"` with `data-wp-on--click="actions.rsvpGoing"` (or `rsvpWaitlist` when full) — without JS nothing posts. A `<noscript>` line explains "Enable JavaScript to RSVP." The card hides the five-field form behind a `<details>` disclosure (one CTA on the collapsed card); the single-event view renders the same region.

### Security-relevant seams
- Public routes: the event list/counts and ICS reads use `permission_callback => __return_true` because the data is public. `GET /events/{id}/online-url` is also `__return_true`, but its handler requires a manage `token` that resolves to a **going** row for that event; waitlist holders and strangers get a uniform 403 (no event-existence oracle). Editor-facing reads/writes use `editor_permission`; admin routes use `admin_permission` (`edit_others_posts`). For these cookie-authenticated admin/editor requests, WordPress core's REST cookie check enforces the `X-WP-Nonce` before the callback runs.
- Rate limit: `POST /rsvp` is keyed on `REMOTE_ADDR` only — `X-Forwarded-For` is deliberately ignored (THREAT-MODEL T8) because a client-controlled header would let an attacker rotate the key. Consequence: behind a proxy/CDN that rewrites the source address, all visitors share one bucket; deploy behind a trusted-proxy-aware limiter if that matters. Nonce enforcement applies only to cookie-bearing requests; cookieless clients are covered by the 10 requests / 10 minutes limit (DECISIONS #23).

