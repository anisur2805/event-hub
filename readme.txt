=== Event Hub ===
Contributors: (this is a personal plugin)
Tags: events, rsvp, waitlist, calendar, interactivity api
Requires at least: 6.7
Tested up to: 7.1
Requires PHP: 8.1
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Events + RSVP with capacity-aware registration, waitlist auto-promotion, ICS/CSV export, and Interactivity API blocks.

== Description ==

Event Hub adds an events custom post type with capacity-aware RSVP
registration. When an event fills up, signups flip to a FIFO waitlist and
delete/cancel actions auto-promote the next row inside one advisory-lock
window.

Features:

* Events CPT (`eh_event`) with start/end datetimes, venue and organizer
  entities (venues carry a street address and an optional directions link
  shown on the event page), capacity, cutoff windows, and an
  `eh_event_category` taxonomy.
* Capacity-aware RSVP — atomic `INSERT … SELECT … WHERE going < capacity`
  with optional attendee phone and a note for the organizer (both private
  to the organizer, privacy-tool integrated).
* Waitlist auto-promotion on every removal path.
* Blocks — Event List (grid of cards or compact list), Event Card, Event
  Categories, Calendar (month grid or compact list), RSVP Button — built on
  the WordPress Interactivity API (server-rendered, progressive enhancement;
  counts and forms work without JavaScript).
* Recurring events (daily/weekly/monthly) as real child posts.
* Per-event timezone override on top of the site timezone.
* Event status (cancelled / postponed) with attendee notices and JSON-LD.
* One-click duplicate: copies an event as a draft, carrying its dates,
  venue, organizer and settings.
* Pre-event reminder emails (opt-in) and status-notice emails (opt-in).
* Settings screen with email copy overrides — rewrite the subject and
  opening paragraph of all five attendee emails; empty fields keep the
  built-in copy.
* Admin RSVP manager with check-in tracking (table buttons, check-in-by-phone
  desk, and QR code scanner with manual code fallback), email-the-attendees
  compose (one private email per attendee — never a shared recipient
  header), CSV export, and WP-CLI export.
* Public venue and organizer archive pages (`/venues/`, `/organizers/`),
  `eh_event_tag` taxonomy, and structured venue address/`GeoCoordinates`
  JSON-LD markup.
* Calendar block supporting Month grid, Week, Day, and compact List views
  with multi-day event spanning and a filterable event cap.
* Shortcode wrappers (`[event_hub_list]`, `[event_hub_calendar]`,
  `[event_hub_card]`, `[event_hub_rsvp]`, `[event_hub_categories]`) for
  classic-editor and page-builder sites.
* Self-service manage page with inline SVG QR check-in pass for confirmed
  attendees (separate from the cancellation token).
* ICS calendar feed; per-event CSV export.
* Privacy: WP personal-data exporter and eraser (anonymize in place).
* Abuse hardening — honeypot + HMAC time-trap token, per-IP rate limiting.

== Installation ==

1. Upload the `event-hub` folder to `/wp-content/plugins/`.
2. Activate through the Plugins screen.
3. Add events under Events → Add New, then place the Event List block or the
   patterns anywhere.

== Frequently Asked Questions ==

= Does registration work without JavaScript? =

Yes. Every surface is server-rendered; the Interactivity API layer only
enhances it.

= Are attendee emails public? =

No. Public responses carry aggregates only; emails appear solely on admin
surfaces and in the opt-in emails the plugin sends.

== Upgrade Notice ==

= 1.0.0 =
Database schema version 1.8.0 adds a nullable `checkin_code` column and unique
index to `{prefix}eh_rsvps` automatically via `dbDelta` on `init` (existing
rows backfill lazily). Rewrite rules flush once for `/venues/`, `/organizers/`,
and `/event-tag/`.

== Changelog ==

= 1.0.0 =
* Strict seat-capacity guard (`SUM(guests) + N <= capacity`) returning `409 eh_insufficient_seats` when partial seats remain.
* Public venue & organizer profile/archive pages, `eh_event_tag` taxonomy, and structured address/`GeoCoordinates` JSON-LD.
* Multi-day calendar event spanning plus Week and Day views (`event_hub_calendar_max_events` filter, default 500).
* Shortcode compatibility layer (`[event_hub_list]`, `[event_hub_calendar]`, `[event_hub_card]`, `[event_hub_rsvp]`, `[event_hub_categories]`).
* QR code check-in pass (pure-PHP ISO/IEC 18004 SVG, DB 1.8.0 `checkin_code`) and mobile-friendly camera/manual scanner in admin RSVPs.
* Progressive `Load more events` pagination on Event List, capacity-aware RSVP count line, dark-mode contrast support, and expanded single-event RSVP form by default.
