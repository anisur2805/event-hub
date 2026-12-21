# Event Hub — Upcoming Features & AI Implementation Plan

Benchmark gap-closure backlog derived from comparing **Event Hub** (`v1.0.0`, DB `1.7.0`) against the top 2 WordPress event management plugins:
1. **The Events Calendar** (+ **Event Tickets / Plus**, StellarWP)
2. **Events Manager** (+ **Pro**, Marcus Sykes)

*(Secondary visual/conference reference: Modern Events Calendar / MEC.)*

This document is written so **any AI agent or developer can pick up a single feature ID (e.g., `UF-02`) and start implementing immediately** without re-auditing the codebase.

---

## 0. Pre-Flight Context (Read First Before Implementing Any Slice)

### Required Reading
- [ARCHITECTURE.md](ARCHITECTURE.md) — system flow, DB DDL, atomic RSVP write, Interactivity API seams
- [API.md](API.md) — REST route contract, error codes, auth/nonce/form-guard rules
- [THREAT-MODEL.md](THREAT-MODEL.md) — threats T1–T16 (never regress PII or advisory-lock rules)
- [DECISIONS.md](DECISIONS.md) — numbered decisions (check before reversing an intentional tradeoff)
- [ROADMAP.md](ROADMAP.md) — history of already-shipped features (Phases 0–5B, UX P2)

### Standing Architectural Invariants
1. **PHP 8.1+ / WP 6.7+ / `declare(strict_types=1);`** — PSR-4 namespace `EventHub\` mapped to `includes/` (one class per file, `FileName.php` = class name).
2. **No jQuery.** Front-end blocks use the WordPress Interactivity API (`viewScriptModule`, namespace `event-hub`). Display views must remain **server-rendered** (progressive enhancement).
3. **Privacy-first public surface.** Attendee emails, phones, and notes **never** appear in public REST responses, HTML attributes, JSON-LD, ICS, or logs. Public endpoints return aggregates only.
4. **Atomic RSVP capacity math.** Capacity-affecting writes run inside the per-event `GET_LOCK('eh_rsvp_<event_id>', 2)` advisory lock with a single atomic `INSERT … SELECT … WHERE` / guarded `UPDATE`.
5. **DB migration discipline.** Any change to `{prefix}eh_rsvps` or a new custom table MUST bump `EVENT_HUB_DB_VERSION` in [event-hub.php](../event-hub.php), update `Migrations::migrate()` in [Migrations.php](../includes/Migrations.php) using `dbDelta` rules (two spaces after `PRIMARY KEY`), and stay compatible with `Migrations::uninstall()`.
6. **Uninstall symmetry.** Every new option, CPT, taxonomy, meta key, cron hook, transient prefix, or custom table MUST be added to [uninstall.php](../uninstall.php) and verified in [Uninstall_Test.php](../tests/phpunit/cases/Uninstall_Test.php).
7. **Admin CSV / REST seams.** Every REST route requires an explicit `permission_callback`. Admin routes use `edit_others_posts` (unless a slice explicitly introduces granular caps in `UF-14`). Cookie-less write routes must enforce abuse guards (`Form_Guard` / rate limit / token).
8. **i18n & RTL.** Wrap all user-facing strings with text domain `'event-hub'`, use logical CSS properties in SCSS, and refresh `languages/event-hub.pot` after UI string changes.
9. **Build system.** [webpack.config.js](../webpack.config.js) builds classic editor/admin/CSS scripts in config `[0]` and Interactivity API script modules in config `[1]`. Do not mix module-only imports into config `[0]` or classic imports into config `[1]`.

### Standard Verification Commands
```bash
npm run build                    # Build blocks, admin React app, and CSS
npm run test                     # TypeScript typecheck + ESLint
npm run lint:css                 # Stylelint across SCSS
vendor/bin/phpcs                 # WordPress coding standards
vendor/bin/phpstan --memory-limit=1G  # Level 6 static analysis
bin/run-tests.sh                 # PHPUnit integration suite (WP test env)
```

---

## 1. Current Baseline Snapshot

| Layer | Current State |
| :--- | :--- |
| **Plugin / DB Version** | `EVENT_HUB_VERSION = 1.0.0`, `EVENT_HUB_DB_VERSION = 1.7.0` |
| **Custom Table** | `{prefix}eh_rsvps` (`id, event_id, name, email, status, guests, created_at, checked_in_at, manage_token, reminded_at, status_notified_gen, phone, attendee_note`) |
| **CPTs & Taxonomies** | `eh_event` (public, archive `/events/`), `eh_venue` (`publicly_queryable: false`), `eh_organizer` (`publicly_queryable: false`), taxonomy `eh_event_category` |
| **Blocks (`src/blocks/`)** | `event-list` (grid/list + filters), `event-card`, `event-categories`, `event-calendar` (month/list), `rsvp-button` |
| **Patterns (`patterns/`)** | `events-grid.php`, `featured-event-hero.php` |
| **Admin Screens** | `Admin_Page` (`admin.php?page=event-hub-rsvps`: RSVPs React app / Summary / Settings tabs), `Dashboard_Widget`, `Editor_Panel`, `Venue_Meta_Box`, `Admin_Columns`, `Event_Duplicator` |
| **Email / Async** | `Notifier` (plain-text), `Reminders` (`event_hub_reminders_tick` hourly), `Email_Settings`, `Series_Engine` (`event_hub_series_tick` twicedaily), `Webhooks` (`event_hub_deliver_webhook` HMAC-SHA256) |
| **Exports / SEO / Privacy** | `Ics_Exporter` (RFC 5545), `Csv_Exporter`, `Structured_Data` (JSON-LD), `Privacy` (WP exporter + anonymize-in-place eraser), `Manage_Page` (`?eh_manage=<token>`) |
| **CLI** | `wp event-hub-migrate`, `wp event-hub list`, `wp event-hub rsvp export <id>` |
| **Tests** | 33 PHPUnit test classes in `tests/phpunit/cases/`; `tests/jest/` and `tests/e2e/` have configs only (no specs) |

---

## 2. Prioritized Feature Index

| ID | Phase | Feature | Primary Gap Closed | DB Bump | Size | Depends On | Status |
| :--- | :--- | :--- | :--- | :--- | :--- | :--- | :--- |
| `UF-01` | A | Strict seat-capacity guard (`SUM(guests) + N <= capacity`) | API party-size overbooking | None | S | — | Done |
| `UF-02` | A | Public Venue & Organizer pages + `eh_event_tag` + structured venue address | TEC / EM entity archives & tags | None | M | — | Done |
| `UF-03` | A | Multi-day calendar spanning + Day/Week views + configurable cap | TEC / EM calendar views | None | M | — | Done |
| `UF-04` | A | Shortcode compatibility layer (`[event_hub_*]`) | Classic / Elementor / Divi support | None | S | — | Done |
| `UF-05` | B | Richer recurrence (yearly, Nth weekday, exclusions, bulk edit/delete) | TEC Pro / EM recurrence parity | None | L | — | Todo |
| `UF-06` | B | QR code pass + mobile web check-in scanner | TEC Plus / EM Pro QR door scan | `1.8.0` (or reuse hash) | M | — | Todo |
| `UF-07` | B | HTML email templates + post-event follow-up automation | TEC Promoter / EM HTML mail | `1.8.0` / `1.9.0` | M | — | Todo |
| `UF-08` | B | Event import (ICS / CSV) & scheduled feed sync | TEC Event Aggregator | None (option/log) | L | `UF-02` (recommended) | Todo |
| `UF-09` | C | Front-end event submission & moderation queue | TEC Community / EM submission | None | L | `UF-02` | Todo |
| `UF-10` | C | Embedded venue maps & geolocation / radius search | TEC Map View / EM Maps | None | M | `UF-02` | Todo |
| `UF-11` | C | Custom registration & per-attendee form builder | TEC Plus / EM Pro booking forms | New table / bump | L | — | Todo |
| `UF-12` | C | Virtual meeting integrations (Zoom / Google Meet / Teams hooks) | TEC Virtual Events | None | M | — | Todo |
| `UF-13` | C | Speakers, sessions & multi-track agenda builder | MEC / conference sites | None (CPT/meta) | L | — | Todo |
| `UF-14` | C | Granular organizer capabilities & multi-event analytics | Multi-organizer teams & reporting | None | M | — | Todo |
| `UF-15` | C | Automated Jest unit tests & Playwright E2E suite | QA / regression safety | None | M | — | Todo |
| `UF-16` | D | Multiple ticket types & per-tier capacity | TEC / EM multi-ticket events | New table | L | `UF-01` | Todo |
| `UF-17` | D | Paid checkout (Stripe / WooCommerce HPOS), coupons & refunds | Monetization parity | New table / meta | XL | `UF-16` | Todo |
| `UF-18` | D | PDF tickets & Apple / Google Wallet passes | TEC Plus / EM Pro passes | None | L | `UF-06`, `UF-16` | Todo |

---

## 3. Detailed Feature Specs & Implementation Plans

---

### Phase A — Quick Hardening & High-Value Free Parity

#### UF-01: Strict Seat-Capacity Guard (`SUM(guests) + N <= capacity`)
- **Goal:** Prevent direct REST API calls with `guests > 1` from overbooking an event when `0 < remaining < guests`.
- **Gap vs Benchmarks:** Both Event Tickets and Events Manager refuse ticket orders that exceed exact remaining inventory.
- **Current Behavior:** In [Rsvp_Repository.php](../includes/Rsvp_Repository.php#L204-L216), `create()` checks `SUM(guests) < capacity` and intentionally omits the new row's `$guests` (documented in `DECISIONS #41` — front end steers oversized parties to waitlist).
- **Files to Modify:**
  - `includes/Rsvp_Repository.php` (`create()`, optional helper `remaining_seats(int $event_id): ?int`)
  - `includes/Rest_Controller.php` (pass through `remaining` in 409 error data)
  - `src/interactivity/store.ts` & `src/interactivity/i18n.ts` (show friendly message when `eh_insufficient_seats` returns)
  - `docs/DECISIONS.md` (add entry superseding the `#41` admission tradeoff)
  - `docs/API.md` (document `eh_insufficient_seats` 409 or extended `eh_capacity_full` payload)
  - `tests/phpunit/cases/Seats_Test.php`
- **Data Model / DB:** No schema change.
- **Implementation Plan:**
  1. Read `DECISIONS.md` `#41` and confirm whether to keep error code `eh_capacity_full` (with `data.remaining` and `data.requested`) or introduce `eh_insufficient_seats` (recommended: keep `eh_capacity_full` when `remaining === 0`, return `eh_insufficient_seats` when `0 < remaining < guests` so clients can offer "Join waitlist" or "Book fewer seats").
  2. Inside `Rsvp_Repository::create()` atomic `INSERT … SELECT … WHERE`:
     - Replace `SUM(guests) < capacity` with `SUM(guests) + %d <= capacity` (adding `$guests` to `$wpdb->prepare` args).
  3. On `0 === $inserted` (non-duplicate): compute current `counts` + `capacity`; if `capacity !== null && remaining > 0 && $guests > remaining`, return `409 eh_insufficient_seats` with `['status' => 409, 'remaining' => $remaining, 'counts' => $counts]`. Otherwise return `409 eh_capacity_full` with `counts`.
  4. Verify `delete_and_promote()` remains safe: auto-promote only flips a waitlist row whose `guests` fits (`SUM(going) + waiter.guests <= capacity`), and decides whether to skip an oversized waiter or stop FIFO (document choice explicitly).
  5. Update `store.ts` to display remaining seats and offer switching to waitlist or reducing `guests`.
- **Acceptance Criteria & Tests:**
  - Event capacity `5`, going `4`, API POST `going` with `guests=2` → `409 eh_insufficient_seats` with `remaining: 1`; DB count stays `4`.
  - Same event, API POST `going` with `guests=1` → `201`; DB count becomes `5`.
  - Concurrent test (or sequential lock test) confirms capacity is never exceeded.
  - All existing `Seats_Test` and `Waitlist_Promotion_Test` cases pass.

---

#### UF-02: Public Venue & Organizer Pages + `eh_event_tag` + Structured Venue Address
- **Goal:** Give venues and organizers clickable front-end profile pages listing their upcoming events, add event tags, and store structured address fields (city, state, postal code, country, optional lat/lng).
- **Gap vs Benchmarks:** Both TEC and Events Manager expose public venue/location/organizer archives, tags, and structured addresses (critical for SEO, `UF-10` maps, and filtering).
- **Files to Modify / Create:**
  - `includes/Plugin.php` (update `eh_venue` & `eh_organizer` CPT args: `publicly_queryable => true`, `has_archive => true`, `rewrite => ['slug' => 'venues', 'with_front' => false]` / `'organizers'`; register `eh_event_tag` non-hierarchical taxonomy on `eh_event`; register new venue meta keys)
  - `includes/Venue_Meta_Box.php` (add fields for street, city, state/region, postal code, country, latitude, longitude, phone, website)
  - `includes/Structured_Data.php` (emit structured `PostalAddress` using granular fields, fallback to legacy `eh_venue_address`; emit `url` for venue/organizer now that permalinks exist)
  - `includes/Render_Blocks.php` (link venue/organizer names on single event & card to their permalinks when linked; add tag filtering support to `upcoming_query_args()`)
  - `includes/Single_Template.php` (serve fallback templates for `single-eh_venue.php`, `single-eh_organizer.php`, `archive-eh_venue.php`, `archive-eh_organizer.php`, respecting theme overrides first)
  - `includes/templates/single-eh_venue.php` & `includes/templates/single-eh_organizer.php` (new)
  - `includes/Rest_Controller.php` (accept optional `tags` query arg on `GET /events`; expose `venueUrl`, `organizerUrl`, `tags` in public event summary)
  - `includes/Event_Duplicator.php` & `includes/Series_Engine.php` (copy `eh_event_tag` terms on duplicate/spawn)
  - `uninstall.php` (delete `eh_event_tag` terms and all new venue meta keys)
  - `tests/phpunit/cases/Venue_Organizer_Test.php` (expand) + `tests/phpunit/cases/Uninstall_Test.php`
- **Data Model / Meta Keys (on `eh_venue`):**
  - `eh_venue_city`, `eh_venue_state`, `eh_venue_postal_code`, `eh_venue_country`, `eh_venue_lat`, `eh_venue_lng`, `eh_venue_phone`, `eh_venue_website`
  - Validation: `lat` matches `^$|^-?([0-8]?[0-9](\.[0-9]+)?|90(\.0+)?)$`, `lng` matches `^$|^-?((1[0-7][0-9]|[0-9]?[0-9])(\.[0-9]+)?|180(\.0+)?)$`.
- **Implementation Plan:**
  1. Add an activation / version-gated rewrite flush (`event_hub_rewrite_version` option or transient flag checked on `init` after `register_post_types()`) so upgrading sites register `/venues/` and `/organizers/` without manual permalink saves.
  2. Update `Plugin::register_post_types()` and `register_meta()`. Register `eh_event_tag` (`hierarchical => false`, `show_in_rest => true`, `rewrite => ['slug' => 'event-tag', 'with_front' => false]`).
  3. Expand `Venue_Meta_Box` with structured address + lat/lng + contact fields and matching save handler (nonce + `edit_post` cap + sanitize).
  4. Build fallback templates that display venue details, directions link (if set), and `Render_Blocks::upcoming_events()` filtered by `eh_venue_id` / `eh_organizer_id`.
  5. Update `Structured_Data` to output structured `PostalAddress` and `geo` (`GeoCoordinates`) when lat/lng are present.
  6. Update `uninstall.php` and `Uninstall_Test.php`.
- **Security / Privacy:** Venue/organizer fields are public info only. Validate `eh_venue_website` with the same `http/https + host` gate used by `Render_Blocks::external_url()`.
- **Acceptance Criteria & Tests:**
  - Visiting `/venues/{slug}/` and `/organizers/{slug}/` returns 200 and lists only upcoming published events linked to that entity.
  - JSON-LD `location.address` emits `PostalAddress` sub-fields when populated, and falls back to `eh_venue_address` when not.
  - `GET /event-hub/v1/events?tags=workshop` filters correctly.
  - Uninstall deletes `eh_event_tag` terms and new venue meta keys.

---

#### UF-03: Multi-Day Calendar Spanning + Day/Week Views + Configurable Cap
- **Goal:** Show multi-day/multi-month events across every day/month they span, add **Day** and **Week** views to `event-calendar`, and make the 200-event month cap filterable/higher.
- **Gap vs Benchmarks:** TEC offers Month/List/Day (free) and Week (Pro); Events Manager offers full multi-day calendar rendering.
- **Current Behavior:** [ARCHITECTURE.md](ARCHITECTURE.md) documents that `event-calendar` belongs only to the month an event *starts* in, with a hardcoded 200-event cap.
- **Files to Modify:**
  - `includes/Render_Blocks.php` (month/week/day window query: overlap predicate `eh_start <= window_end AND COALESCE(eh_end, eh_start) >= window_start`, plus PHP exact timezone re-filter; add `apply_filters('event_hub_calendar_max_events', 500)`)
  - `includes/blocks/event-calendar/render.php` (support `view`: `month` | `week` | `day` | `list`, GET query args `eh_view`, `eh_date=YYYY-MM-DD`, `eh_month=YYYY-MM`)
  - `src/blocks/event-calendar/block.json` (add `day` and `week` to `view` enum; keep default `month`)
  - `src/blocks/event-calendar/index.tsx` (add view selector options in inspector)
  - `src/blocks/event-calendar/calendar.ts` & `src/blocks/event-calendar/view.ts` (keep using `@wordpress/interactivity-router` `actions.navigate()` for view/date/month switching — zero REST grid rebuild)
  - `src/styles/blocks.scss` (week timeline grid, day agenda layout, multi-day spanning badges with RTL logical properties)
  - `tests/phpunit/cases/Calendar_Block_Test.php`
- **Implementation Plan:**
  1. Add a shared overlap helper in `Render_Blocks` that returns events overlapping `[start_ts, end_ts]` in each event's own `Event_Timezone::for_event($id)` (widen SQL query ±1 day, filter accurately in PHP).
  2. Emit each event into every date cell it overlaps inside the current month/week/day view, with CSS classes `eh-cal-span-start`, `eh-cal-span-mid`, `eh-cal-span-end`.
  3. Add view switcher links (`?eh_view=month|week|day|list`) inside `data-wp-router-region="event-hub-calendar"` so switching works both without JS and smoothly with Interactivity Router.
  4. Handle single-day events with missing `eh_end` gracefully (treat `end = start`).
- **Acceptance Criteria & Tests:**
  - An event from `2026-12-30` to `2027-01-03` appears on both December 2026 and January 2027 grids and on all 5 dates.
  - `?eh_view=week&eh_date=2026-12-21` and `?eh_view=day&eh_date=2026-12-21` render valid SSR HTML without JS and swap via router with JS.
  - Timezone boundary events land on the right event-local day.

---

#### UF-04: Shortcode Compatibility Layer
- **Goal:** Let classic-editor, Elementor, Divi, and WPBakery sites embed Event Hub components without Gutenberg blocks.
- **Gap vs Benchmarks:** Both TEC and Events Manager provide rich shortcodes usable in every page builder.
- **Files to Create / Modify:**
  - `includes/Shortcodes.php` (new)
  - `includes/Plugin.php` (instantiate and call `(new Shortcodes())->boot();`)
  - `tests/phpunit/cases/Shortcodes_Test.php` (new)
- **Shortcodes to Register:**
  - `[event_hub_list category="" tag="" venue="" layout="grid|list" limit="10" show_filters="true"]` → delegates to `includes/blocks/event-list/render.php` / `Render_Blocks`
  - `[event_hub_calendar view="month|week|day|list" month=""]` → delegates to `includes/blocks/event-calendar/render.php`
  - `[event_hub_card id="0"]` → delegates to `Render_Blocks::render_card()`
  - `[event_hub_rsvp id="0"]` → delegates to `Render_Blocks::render_rsvp_button()`
  - `[event_hub_categories]` → delegates to `event-categories` render logic
- **Implementation Plan:**
  1. Ensure `wp_enqueue_style('event-hub-blocks')` and any Interactivity API script modules are enqueued when a shortcode renders (reuse block registration handles so assets never double-load).
  2. Sanitize every shortcode attribute strictly via `shortcode_atts()`, resolve `category` slug to `categoryId`, and return empty string (never fatal) on invalid `id`.
  3. Share rendering directly with block callbacks — zero duplicated HTML markup.
- **Acceptance Criteria & Tests:**
  - All 5 shortcodes render valid HTML matching block output and enqueue `event-hub-blocks`.
  - Invalid/missing `id` fails safely with empty string.

---

### Phase B — Recurrence, Operations & Organizer Productivity

#### UF-05: Richer Recurrence Engine (Yearly, Nth Weekday, Exclusions, Edit/Delete Series)
- **Goal:** Close the recurrence parity gap with Events Calendar Pro and Events Manager.
- **Files to Modify:**
  - `includes/Plugin.php` (update `eh_series_freq` schema to allow `'yearly'`; register `eh_series_monthly_rule` e.g. `''|byday|nth_weekday`, `eh_series_nth` `-1|1..4`, `eh_series_exdates` CSV of `Y-m-d`)
  - `includes/Series_Engine.php` (extend `parse_rules()` and date generator for `yearly`, Nth weekday such as "3rd Thursday" or "Last Friday", and skip `exdates`; add `reschedule_future(int $seed_id)` and `delete_future_empty(int $seed_id)` methods that never delete occurrences with existing RSVPs unless explicitly forced)
  - `src/admin/event-details.tsx` (UI for `yearly`, Nth-weekday rule, exclusion date picker/list, and "Update future occurrences" / "Remove future empty occurrences" actions)
  - `includes/Rest_Controller.php` (editor-gated `POST /events/{id}/series/sync` and `DELETE /events/{id}/series/future`)
  - `uninstall.php` (add new `eh_series_*` meta keys)
  - `tests/phpunit/cases/Series_Test.php`
- **Implementation Plan:**
  1. Keep `Series_Engine` backwards-compatible: empty new meta keys behave identically to existing rules.
  2. For Nth-weekday calculation, compute in event timezone using `DateTimeImmutable` anchored at noon (avoiding DST jumps and Feb 29/31 overflow; skip months lacking day 31 when not Nth-weekday).
  3. Skip any generated date matching `eh_series_exdates`; mark an exception date cleanly so editing seed won't resurrect excluded dates.
  4. For "Delete future occurrences": query children with `eh_start > now`, check RSVP counts via `Rsvp_Repository::counts($child_id)`; skip occurrences with `going > 0` or `waitlist > 0` and return summary `{deleted, skippedWithRsvps}`.
  5. For "Sync metadata to future occurrences": copy title, content, excerpt, venue, organizer, timezone, capacity, cutoff hours, external URL to unmodified future children (track optional `eh_series_detached = '1'` meta when an organizer manually edits a single occurrence).
- **Acceptance Criteria & Tests:**
  - Yearly rule spawns correctly across leap years (`2028-02-29` handled cleanly without crashing).
  - "3rd Thursday of every month" and "Last Friday of every month" produce exact expected dates.
  - Exclusion dates are never spawned.
  - Bulk delete refuses to delete future occurrences that have RSVPs unless explicitly confirmed.

---

#### UF-06: QR Code Pass & Mobile Web Check-In Scanner
- **Goal:** Let attendees present a QR code on their phone/email and let organizers scan it at the door using a phone camera (no native app required).
- **Gap vs Benchmarks:** TEC Plus (QR + mobile app) and Events Manager Pro (QR on PDF/wallet tickets + door scan).
- **Data Model / DB Bump (`1.8.0`):**
  - Add `checkin_code CHAR(24) NULL DEFAULT NULL` + `UNIQUE KEY checkin_code (checkin_code)` to `{prefix}eh_rsvps` in `Migrations.php` (bump `EVENT_HUB_DB_VERSION` to `1.8.0`).
  - Rationale: **Never** put `manage_token` in a QR code — `manage_token` can cancel a booking (`T16` threat model). `checkin_code` is a separate random capability-less opaque code (`bin2hex(random_bytes(12))`) valid ONLY for organizer check-in.
  - Backfill existing rows lazily on read or in a chunked migration helper.
- **Files to Modify / Create:**
  - `event-hub.php` (`EVENT_HUB_DB_VERSION` → `1.8.0`)
  - `includes/Migrations.php` (add `checkin_code` column + unique key)
  - `includes/Rsvp_Repository.php` (mint `checkin_code` on `create()`; add `find_by_checkin_code(string $code, ?int $event_id = null): ?array`)
  - `includes/Rest_Controller.php` (add organizer-gated `POST /events/{id}/check-in/qr` accepting `{code}`; returns `200` with check-in row + `alreadyCheckedIn: bool` so double-scans warn clearly at the door!)
  - `includes/Qr_Generator.php` (new — pure-PHP lightweight SVG QR generator with zero external API calls so PII/codes never leak to third-party QR APIs; or bundle a small permissive MIT QR library via Composer/JS)
  - `includes/templates/manage-rsvp.php` (render QR SVG pass for `going` rows only, with print-friendly CSS)
  - `src/admin/index.tsx` & new `src/admin/qr-scanner.tsx` (camera scanner tab/modal using browser `BarcodeDetector` API with `jsQR` fallback bundled locally, mobile-first layout, instant green/amber/red status feedback + sound/vibrate toggle, offline-friendly last-scan queue note)
  - `tests/phpunit/cases/Checkin_Test.php` (expand) + `tests/phpunit/cases/Qr_Checkin_Test.php` (new)
- **Security & Privacy:**
  - Zero third-party QR image URLs (never call `api.qrserver.com` or Google Charts).
  - QR payload contains only `eh1:<checkin_code>` (no email, phone, or `manage_token`).
  - Reject waitlisted / cancelled rows on QR scan with `409 eh_not_going` so door staff cannot accidentally admit waiters.
- **Acceptance Criteria & Tests:**
  - Scanning valid `going` code marks `checked_in_at` and returns `{checkedIn: true, alreadyCheckedIn: false}`.
  - Second scan returns `200 {checkedIn: true, alreadyCheckedIn: true, checkedInAt: ...}` without overwriting original timestamp.
  - Passing a `manage_token` to QR endpoint returns `404`.
  - Mobile scanner works on Chrome/Safari HTTPS with fallback manual code input.

---

#### UF-07: HTML Email Templates + Post-Event Follow-Up Automation
- **Goal:** Upgrade emails from plain text to clean branded HTML (+ plain-text alt body) and send optional post-event thank-you / feedback emails.
- **Gap vs Benchmarks:** TEC Promoter and Events Manager both ship HTML email templates and post-event follow-ups.
- **Data Model / DB Bump (if not already bumped in `UF-06`):**
  - Add `followed_up_at DATETIME NULL DEFAULT NULL` to `{prefix}eh_rsvps` so follow-up sweep is one-shot (mirrors `reminded_at` in `Reminders.php`).
  - New options: `event_hub_email_format` (`'plain'|'html'`, default `'plain'` for backwards compatibility), `event_hub_email_brand` (`{logoUrl, accentColor, footerText}`), `event_hub_followup_enabled` (bool, default false), `event_hub_followup_hours` (int, default `24`).
  - Add `'followup'` key to `Email_Settings::KEYS`.
- **Files to Modify / Create:**
  - `includes/Email_Template.php` (new — wraps subject/heading/body rows/CTA button/QR pass slot into an inline-styled responsive table-based HTML template + automatic `phpmailer_init` `AltBody` plain-text pair)
  - `includes/Email_Settings.php` (add `'followup'` to `KEYS`)
  - `includes/Notifier.php` (route sends through `Email_Template` when HTML mode enabled; add `send_followup(array $rsvp, int $event_id): bool`; optionally attach `.ics` file for confirmation emails!)
  - `includes/Reminders.php` (extend hourly tick with a follow-up sweep for ended `scheduled` events where `now >= eh_end + followup_hours`, `status = 'going'`, `followed_up_at IS NULL`, stamp only when `wp_mail` returns `true`)
  - `includes/Admin_Page.php` (Settings tab controls: format toggle, logo URL, accent color, footer text, follow-up toggle/hours, "Send test email" action)
  - `uninstall.php` (delete new options)
  - `tests/phpunit/cases/Email_Template_Test.php` (new) + `tests/phpunit/cases/Reminders_Test.php`
- **Acceptance Criteria & Tests:**
  - HTML mode sends `text/html` with properly escaped user data (`esc_html`) and non-empty plain-text `AltBody`.
  - Follow-up email never fires for `cancelled` events, `waitlist` rows, or already-stamped rows.
  - Confirmation email optionally attaches valid RFC 5545 `.ics` file when enabled.

---

#### UF-08: Event Import (ICS / CSV) & Scheduled Feed Sync
- **Goal:** Import events from `.ics` files, remote ICS feed URLs (Google Calendar, Meetup, Apple Calendar), and `.csv` uploads with deduplication and optional scheduled sync.
- **Gap vs Benchmarks:** TEC's Event Aggregator add-on is a flagship selling point.
- **Files to Create / Modify:**
  - `includes/Ics_Parser.php` (new — RFC 5545 parser handling line unfolding, `VEVENT`, `SUMMARY`, `DESCRIPTION`, `DTSTART`/`DTEND` with `TZID`/`Z`, `LOCATION`, `UID`, `STATUS`)
  - `includes/Event_Importer.php` (new — maps parsed events to `eh_event` posts + dedupes via `_eh_import_uid` & `_eh_import_source` meta; creates/matches `eh_venue` by name if opted in; supports dry-run preview)
  - `includes/Import_Feeds.php` (new — stores saved remote feed configs in option `event_hub_import_feeds`, runs on cron `event_hub_import_tick`, respects SSRF protection!)
  - `includes/Admin_Page.php` (add "Import" tab: file upload for ICS/CSV, column mapping preview for CSV, remote URL feed manager, "Sync now" button, last-run log summary)
  - `includes/Plugin.php` (boot `Import_Feeds`, deactivate cron in `event-hub.php`)
  - `uninstall.php` (delete `event_hub_import_feeds`, clear `event_hub_import_tick`, delete `_eh_import_uid` & `_eh_import_source` meta)
  - `tests/phpunit/cases/Event_Importer_Test.php` (new)
- **Security Rules (Critical):**
  - Remote feed fetching MUST use `wp_safe_remote_get()` (blocks private/loopback IPs against SSRF), `redirection => 2`, `timeout => 10`, response byte cap (e.g., 2 MB), and `http/https` scheme check.
  - Require `edit_others_posts` + nonce for all upload/sync/delete actions.
  - Sanitize imported HTML descriptions with `wp_kses_post()`, titles with `sanitize_text_field()`.
  - Never execute PHP or formulas from CSV cells.
- **Acceptance Criteria & Tests:**
  - Importing the same `.ics` twice creates 0 duplicates (updates changed fields if `updateExisting` checked).
  - `DTSTART;TZID=America/New_York:...` sets `eh_timezone` and wall-clock `eh_start` accurately.
  - Private IP URL (`http://127.0.0.1/...`) is rejected before fetch.

---

### Phase C — Community, Extensibility & Analytics

#### UF-09: Front-End Event Submission & Moderation Queue
- **Goal:** Allow community members or logged-in organizers to submit events from the front end into `pending` (or `draft`) status for admin moderation.
- **Gap vs Benchmarks:** TEC Community Events add-on; Events Manager built-in free submission form.
- **Files to Create / Modify:**
  - `includes/Submission_Handler.php` (new — validates fields, `Form_Guard` honeypot + time-trap, per-IP rate limit, optional login requirement setting, featured image MIME/size check via `wp_handle_upload` + `media_handle_upload`, creates `eh_event` with `post_status => 'pending'`, sends admin moderation email)
  - `src/blocks/submit-event/` + `includes/blocks/submit-event/render.php` (new block; also exposed via `[event_hub_submit]` in `Shortcodes.php`)
  - `includes/Rest_Controller.php` (`POST /events/submit`)
  - `includes/Admin_Page.php` (Settings: enable/disable submissions, require login, default post status, allowed categories, reCAPTCHA/Turnstile optional hook filter `event_hub_submission_guard`)
  - `tests/phpunit/cases/Event_Submission_Test.php` (new)
- **Security Rules:** Enforce `Form_Guard`, IP throttle (e.g., 5 submissions / hour / IP), strict MIME allowlist (`image/jpeg,image/png,image/webp`) + size cap (2 MB), `wp_kses_post` description, never auto-publish anonymous submissions by default.
- **Acceptance Criteria:** Anonymous submission lands in `pending`, triggers admin notice, cannot set `eh_status` or arbitrary post meta, and rejects oversized/executable uploads.

---

#### UF-10: Embedded Venue Maps & Geolocation / Radius Filter
- **Goal:** Render interactive maps on single event & venue pages and offer optional city/distance filtering in Event List / Map view.
- **Gap vs Benchmarks:** TEC Map View (Pro); Events Manager Google Maps & proximity search (free).
- **Depends On:** `UF-02` (`eh_venue_lat`, `eh_venue_lng`, structured address).
- **Files to Create / Modify:**
  - `includes/Map_Provider.php` (new — provider-agnostic renderer supporting **OpenStreetMap / Leaflet** out of the box with zero API key required, plus optional Google Maps API key setting)
  - `includes/Render_Blocks.php` (embed map container on single event/venue when coords exist; add Haversine distance filter in `upcoming_query_args()` when `lat`, `lng`, `radiusKm` provided)
  - `src/blocks/event-map/` (new block showing upcoming events as map pins inside `event-hub` styling)
  - `includes/Admin_Page.php` (Settings: enable maps, provider selector `none|osm|google`, Google Maps API key)
  - `uninstall.php` (delete map options)
- **Privacy Note:** Respect GDPR — offer a "Click to load map" privacy placeholder option before fetching external map tiles.

---

#### UF-11: Custom Registration & Per-Attendee Form Builder
- **Goal:** Let organizers define custom registration fields (text, textarea, select, checkbox, radio, required flag) globally or per event, optionally collected **per guest** when `guests > 1`.
- **Gap vs Benchmarks:** Event Tickets Plus and Events Manager Pro.
- **Data Model / DB Bump:**
  - Create `{prefix}eh_rsvp_meta` (`id`, `rsvp_id`, `attendee_index` TINYINT UNSIGNED DEFAULT 0, `field_key` VARCHAR(64), `field_value` TEXT, `KEY rsvp_id (rsvp_id)`, `KEY field_key (field_key)`).
  - Store field definitions in post meta `eh_custom_fields` (JSON array schema-validated) or option `event_hub_default_fields`.
- **Files to Create / Modify:**
  - `includes/Migrations.php` (create `{prefix}eh_rsvp_meta`, drop in `uninstall()`)
  - `includes/Custom_Fields.php` (new — definition parser, sanitizer, validator, renderer)
  - `includes/Rsvp_Repository.php` (`create()` persists field rows inside same flow; `list()` hydrates; `delete_and_promote()` and event cascade delete clean `{prefix}eh_rsvp_meta`)
  - `includes/Privacy.php` (include custom field values in GDPR exporter and erase/null in eraser!)
  - `includes/Csv_Exporter.php` (append dynamic columns for configured event fields with formula-injection neutralization)
  - `src/admin/event-details.tsx` or dedicated meta box (drag-order field builder)
  - `src/blocks/rsvp-button/view.ts` & `Render_Blocks.php` (render & submit custom fields, including per-guest repeater when `perGuest: true`)
- **Security:** Field values sanitized per type, length-capped, escaped on output, never exposed on public endpoints.

---

#### UF-12: Virtual Meeting Integrations (Zoom / Google Meet / Teams)
- **Goal:** Move beyond a static `_eh_online_url` string to provider adapters supporting Zoom/Meet OAuth connection, optional auto-create meeting, and embedded join/countdown state for confirmed attendees.
- **Files to Create / Modify:**
  - `includes/Virtual_Provider.php` (new interface: `create_meeting()`, `update_meeting()`, `delete_meeting()`, `get_join_info()`)
  - `includes/Providers/Zoom_Provider.php` (Server-to-Server OAuth token cache, encrypted or constant-backed credentials warning)
  - `includes/Rest_Controller.php` (extend token-gated `GET /events/{id}/online-url` to return provider join payload for `going` attendees only)
  - `src/admin/event-details.tsx` (provider dropdown + "Create Zoom meeting" button)
  - `includes/Admin_Page.php` (Settings: Zoom Account ID / Client ID / Secret — prefer `wp-config.php` constants where defined)
- **Security:** Never expose provider tokens to JS or public REST. Keep `_eh_online_url` protected-meta discipline (`5.6`).

---

#### UF-13: Speakers, Sessions & Multi-Track Agenda Builder
- **Goal:** Support conferences and workshops with speaker profiles and multi-session schedules.
- **Gap vs Benchmarks:** Major differentiator of MEC and dedicated conference plugins.
- **Data Model (No Custom Table):**
  - CPT `eh_speaker` (name, bio, role/company, photo, social links, `publicly_queryable => true` optional).
  - Post meta `eh_agenda` on `eh_event` (validated JSON list of `{id, title, startTime, endTime, track, room, speakerIds[], description}`).
- **Files to Create / Modify:**
  - `includes/Plugin.php` (register `eh_speaker` + `eh_agenda` meta)
  - `includes/Agenda_Meta_Box.php` (new — React or PHP session repeater)
  - `src/blocks/event-agenda/` + `render.php` (new block with track filter tabs)
  - `includes/Structured_Data.php` (emit `performer` array of `Person` from linked speakers)
  - `uninstall.php` (remove `eh_speaker` posts + `eh_agenda` meta)

---

#### UF-14: Granular Organizer Capabilities & Multi-Event Analytics
- **Goal:** Allow multi-organizer teams to manage only their own events/RSVPs, and expand the Summary dashboard with date-range charts and exportable reports.
- **Files to Create / Modify:**
  - `includes/Capabilities.php` (new — define custom caps `eh_manage_own_events`, `eh_manage_all_events`, `eh_view_rsvps`, `eh_export_rsvps`, `eh_manage_settings`; register `eh_event_organizer` role on upgrade)
  - `includes/Rest_Controller.php`, `includes/Admin_Page.php`, `includes/Csv_Exporter.php` (check author ownership + custom cap instead of hardcoded `edit_others_posts`, preserving Administrator/Editor backwards compatibility)
  - `includes/Analytics.php` (new — SQL aggregate queries: RSVPs over time, fill rate by category, check-in/show-up rate %, waitlist conversion rate)
  - `src/admin/analytics.tsx` (new chart view using lightweight inline SVG / CSS bars — no heavy chart bundle)
  - `includes/Admin_Page.php` (add "Analytics" tab + CSV summary export)

---

#### UF-15: Automated Jest Unit Tests & Playwright E2E Suite
- **Goal:** Populate the existing empty `tests/jest/` and `tests/e2e/` scaffolds and wire them into `.github/workflows/ci.yml`.
- **Current State:** `tests/jest/` has config + style mock only; `tests/e2e/` has `playwright.config.ts` only; manual checks live in `scripts/verify-*.mjs`.
- **Files to Create / Modify:**
  - `tests/jest/cases/` — unit tests for `calendar.ts`, `filter.ts`, `to-event-id.ts`, `store.ts` state transitions (201, 409 duplicate, 409 capacity full, 409 insufficient seats, busy lock)
  - `tests/e2e/specs/` — core flows: event creation in block editor → front-end RSVP → waitlist auto-promotion → manage-page rename/cancel → admin check-in & phone check-in → CSV download → calendar navigation
  - `package.json` (add `test:unit`, `test:e2e` scripts)
  - `.github/workflows/ci.yml` (add `jest` and `e2e` jobs against `wp-env`)

---

### Phase D — Monetization & Ticketing (Major Milestone / Optional)

> [!IMPORTANT]
> Only start Phase D if Event Hub is moving beyond free RSVP events (see `ROADMAP.md` §3.4). Implementing ticketing changes the core domain model significantly and should be approved as its own milestone with a design doc in `docs/DECISIONS.md`.

#### UF-16: Multiple Ticket Types & Per-Tier Capacity
- **Goal:** Allow multiple ticket tiers per event (e.g., General Admission, VIP, Student, Early Bird) with individual price, capacity, sale start/end window, min/max per order, and shared event cap option.
- **Depends On:** `UF-01`.
- **Data Model (New Table `{prefix}eh_ticket_types`):**
  - `id, event_id, name, description, price_cents, currency, capacity (NULL = unlimited), sold_count, sale_start, sale_end, min_qty, max_qty, sort_order, is_active`
  - Add `ticket_type_id BIGINT UNSIGNED NULL DEFAULT NULL` to `{prefix}eh_rsvps` (or separate `{prefix}eh_order_items` linked to `UF-17`).
- **Concurrency:** Atomic `INSERT … SELECT` / `UPDATE … WHERE sold_count + %d <= capacity` under `GET_LOCK('eh_event_<id>')`.

#### UF-17: Paid Checkout (Stripe / WooCommerce HPOS), Coupons & Refunds
- **Goal:** Accept online payments for paid ticket tiers with 0% plugin commission, promo codes, tax support, and safe inventory release on refund/expiration.
- **Recommended Architecture:** Decide between two explicit tracks (do NOT mix both blindly in v1):
  - **Track A — Native Stripe Checkout (lighter, no Woo dependency):** New `{prefix}eh_orders` + `{prefix}eh_coupons` tables, Stripe Checkout Session creation, HMAC-verified Stripe webhook receiver (`POST /event-hub/v1/webhooks/stripe`), temporary seat holds (`hold_expires_at` + cron reaper releasing abandoned holds).
  - **Track B — WooCommerce Integration (best for full e-commerce stores):** Map ticket tiers to virtual WC products; declare HPOS (`custom_order_tables`) and Checkout Blocks compatibility; reserve seats atomically on checkout validation, finalize on `woocommerce_order_status_completed/processing`, release + trigger waitlist promotion on `cancelled/refunded/failed`.
- **Critical Edge Cases:** Idempotent webhook handling (`stripe_event_id` unique key), partial refunds, coupon race limits, zero-total orders (100% discount coupon).

#### UF-18: PDF Tickets & Apple / Google Wallet Passes
- **Goal:** Generate downloadable/emailed PDF tickets containing the event details, tier, attendee name, and `UF-06` QR code, plus `.pkpass` (Apple Wallet) and Google Wallet pass links.
- **Depends On:** `UF-06`, `UF-16`.
- **Files:** `includes/Pdf_Ticket.php` (requires Composer PDF library decision, e.g., `dompdf/dompdf` or `tecnickcom/tcpdf` with PHP 8.1+ compatibility check and bundle-size review), `includes/Wallet_Pass.php` (optional signed `.pkpass` / Google Wallet JWT adapter), download route gated by `manage_token` or order hash (never enumerable by numeric ID).

---

## 4. Recommended Implementation Order for an AI Agent

If executing incrementally to maximize value per effort:

1. **`UF-01`** — Small, self-contained correctness hardening before any ticketing or high-volume event use.
2. **`UF-02`** — Unlocks SEO, public venue/organizer discovery, event tags, and `UF-10` maps.
3. **`UF-03`** — Immediate calendar UX win matching free TEC/Events Manager.
4. **`UF-04`** — Quick adoption win for non-block-theme WordPress sites.
5. **`UF-06`** — High-impact organizer feature (QR door scan) without needing payments.
6. **`UF-05`** — Closes the recurrence gap cleanly.
7. **`UF-07`** — Branded HTML emails + post-event follow-ups.
8. **`UF-08`** — External calendar import/sync.
9. Then pick **Phase C** (`UF-09`–`UF-15`) by product need, or kick off **Phase D** (`UF-16`–`UF-18`) if monetizing.

---

## 5. AI Agent Definition of Done (Checklist for Every Feature)

Before marking any `UF-*` item complete:
- [ ] All PHP files have `declare(strict_types=1);`, ABSPATH guard, proper escaping/preparation, and explicit REST `permission_callback`.
- [ ] Any DB schema change bumped `EVENT_HUB_DB_VERSION` and updated `Migrations::migrate()`.
- [ ] Every new option, CPT, taxonomy, meta key, cron hook, transient prefix, and table is cleaned up in `uninstall.php` and asserted in `Uninstall_Test.php`.
- [ ] Public endpoints and front-end markup expose **zero PII** (emails/phones/notes/tokens).
- [ ] `npm run build && npm run test` passes with zero errors.
- [ ] `vendor/bin/phpcs` and `vendor/bin/phpstan --memory-limit=1G` pass with zero errors.
- [ ] `bin/run-tests.sh` passes, including new PHPUnit tests covering happy path, edge cases, permissions, and concurrency where applicable.
- [ ] Updated `docs/API.md`, `docs/ARCHITECTURE.md`, `docs/DECISIONS.md` (for tradeoffs), and `languages/event-hub.pot` (if strings changed).
- [ ] Status column in Section 2 of this file updated to `Done`.
