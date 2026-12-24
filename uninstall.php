<?php
/**
 * Uninstall cleanup: drops the RSVP table, removes options, events,
 * occurrence children, orphaned event meta, series cron schedule, the
 * ICS rewrite rule and rate-limit transients.
 *
 * WP includes this file WITHOUT loading the plugin (no bootstrap, no
 * autoload), so every helper is either a core function or an explicitly
 * required plugin file.
 *
 * @package event-hub
 */

declare( strict_types=1 );

// @phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery -- uninstall-time bulk cleanup is deliberate.
// @phpcs:disable WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time unbatched deletes during uninstall.
// @phpcs:disable WordPress.DB.DirectDatabaseQuery.SchemaChange -- dropping the plugin table is the point of uninstall.

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

global $wpdb;

/*
 * Table + schema-version option. Migrations::uninstall() is dependency-free
 * by contract (see that method) — this require is the single source of the
 * DROP, not a parallel inline copy.
 */
require_once __DIR__ . '/includes/Migrations.php';

\EventHub\Migrations::uninstall();

/*
 * Plugin options beyond the schema version: the §2.1 email-confirmation
 * toggle, the §5.2 notifications toggle, and the §5B editable email-copy
 * map. (Names must be hardcoded — the Notifier / Reminders /
 * Email_Settings classes are not loaded and must not be, per the
 * autoload note above.)
 */
delete_option( 'event_hub_confirmations' );
delete_option( 'event_hub_notifications' );
delete_option( 'event_hub_email_copy' );
delete_option( 'event_hub_webhook_url' );
delete_option( 'event_hub_webhook_secret' );
delete_option( 'event_hub_rewrite_version' );

// Delete all eh_event posts (forcing deletion skips the trash). Children
// (series occurrences) are eh_event posts too — deleted by the same sweep.
// Register taxonomies minimally so wp_delete_post() and wp_delete_term()
// can clean up term relationships and terms while the plugin is inactive.
foreach ( array( 'eh_event_category', 'eh_event_tag' ) as $event_hub_taxonomy ) {
	if ( ! taxonomy_exists( $event_hub_taxonomy ) ) {
		register_taxonomy( $event_hub_taxonomy, 'eh_event' );
	}
}

// Linked-entity posts (eh_venue / eh_organizer, ROADMAP 5.1) are deleted in
// the same forced pass; their meta lands in the orphan sweep below.
$event_hub_post_ids = get_posts(
	array(
		'post_type'      => array( 'eh_event', 'eh_venue', 'eh_organizer' ),
		'post_status'    => 'any',
		'posts_per_page' => - 1,
		'fields'         => 'ids',
		'no_found_rows'  => true,
	)
);

foreach ( (array) $event_hub_post_ids as $event_hub_post_id ) {
	wp_delete_post( (int) $event_hub_post_id, true );
}

/*
 * Remove any orphaned event meta left behind by forced deletions — every
 * registered eh_* key: §1 core fields, §2.3/2.4 RSVP fields, §3.2 series
 * keys, §5.1 linked-entity keys and venue address. Keys are hardcoded
 * literals (no user input exists on this path); must stay in sync with
 * Plugin::register_meta().
 */
$wpdb->query(
	"DELETE FROM {$wpdb->postmeta}
		WHERE meta_key IN ( 'eh_start', 'eh_end', 'eh_venue', 'eh_capacity',
		'eh_rsvp_open_hours', 'eh_rsvp_close_hours', 'eh_series_freq',
		'eh_series_interval', 'eh_series_byweekday', 'eh_series_until',
		'eh_venue_id', 'eh_organizer_id', 'eh_venue_address',
		'eh_venue_directions_url', 'eh_venue_city', 'eh_venue_state',
		'eh_venue_postal_code', 'eh_venue_country', 'eh_venue_lat',
		'eh_venue_lng', 'eh_venue_phone', 'eh_venue_website',
		'eh_timezone', 'eh_external_url', '_eh_online_url',
		'eh_reminder_hours', 'eh_status', 'eh_status_generation' )"
);

// Delete orphaned eh_event_category and eh_event_tag terms. wp_delete_post
// detaches terms from the deleted posts but leaves the term rows; a
// re-install would resurrect the old terms, so remove them explicitly.
foreach ( array( 'eh_event_category', 'eh_event_tag' ) as $event_hub_taxonomy ) {
	$event_hub_term_ids = $wpdb->get_col(
		$wpdb->prepare(
			"SELECT term_id FROM {$wpdb->term_taxonomy} WHERE taxonomy = %s",
			$event_hub_taxonomy
		)
	);

	foreach ( (array) $event_hub_term_ids as $event_hub_term_id ) {
		wp_delete_term( (int) $event_hub_term_id, $event_hub_taxonomy );
	}
}

// Un-schedule the series horizon cron (Series_Engine::CRON_HOOK), the
// reminder tick (Reminders::CRON_HOOK) and the migration tick
// (Migrations::CRON_HOOK). An orphaned schedule is harmless (core drops
// hooks for inactive plugins) but leaves cron clutter; explicit removal
// keeps the site clean.
wp_clear_scheduled_hook( 'event_hub_series_tick' );
wp_clear_scheduled_hook( 'event_hub_reminders_tick' );
wp_clear_scheduled_hook( 'event_hub_migrate_cron' );
// Webhook deliveries are scheduled with per-delivery args; wp_unschedule_hook
// removes ALL instances regardless of args (wp_clear_scheduled_hook would skip them).
wp_unschedule_hook( 'event_hub_deliver_webhook' );

// Flush the ICS rewrite endpoint (and CPT rewrites) out of the stored rules;
// core regenerates on the next request.
delete_option( 'rewrite_rules' );

// Delete rate-limit transients (they expire naturally but leave no trace).
$event_hub_transients = $wpdb->prepare(
	"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
	$wpdb->esc_like( '_transient_eh_rl_' ) . '%',
	$wpdb->esc_like( '_transient_timeout_eh_rl_' ) . '%'
);
$wpdb->query( $event_hub_transients ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared immediately above.
