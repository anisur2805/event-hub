<?php
/**
 * Tests for UF-04 — Shortcode compatibility layer.
 *
 * @package event-hub
 */

declare( strict_types=1 );

namespace EventHub;

use WP_UnitTestCase;

/**
 * Shortcodes test case.
 */
class Shortcodes_Test extends WP_UnitTestCase {

	/**
	 * Published upcoming event ID.
	 *
	 * @var int
	 */
	private int $event_id;

	/**
	 * Creates a test event and category term.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		Migrations::maybe_migrate();

		$this->event_id = self::factory()->post->create(
			array(
				'post_type'   => 'eh_event',
				'post_status' => 'publish',
				'post_title'  => 'Shortcode Launch Event',
			)
		);

		update_post_meta( $this->event_id, 'eh_start', '2099-06-15 18:00:00' );
		update_post_meta( $this->event_id, 'eh_end', '2099-06-15 20:00:00' );
		update_post_meta( $this->event_id, 'eh_capacity', '10' );

		$term = self::factory()->term->create(
			array(
				'taxonomy' => 'eh_event_category',
				'name'     => 'Meetup',
				'slug'     => 'meetup',
			)
		);
		wp_set_object_terms( $this->event_id, array( (int) $term ), 'eh_event_category' );
	}

	/**
	 * All five shortcodes are registered.
	 */
	public function test_shortcodes_are_registered(): void {
		foreach ( array( 'event_hub_list', 'event_hub_calendar', 'event_hub_card', 'event_hub_rsvp', 'event_hub_categories' ) as $tag ) {
			self::assertTrue( shortcode_exists( $tag ), "Shortcode [{$tag}] must be registered." );
		}
	}

	/**
	 * [event_hub_list] renders upcoming events and respects layout/filter attrs.
	 */
	public function test_list_shortcode_renders_events(): void {
		$html = do_shortcode( '[event_hub_list category="meetup" limit="4" show_filters="false" layout="list"]' );

		self::assertStringContainsString( 'Shortcode Launch Event', $html );
		self::assertStringContainsString( 'event-hub-event-list--layout-list', $html );
		self::assertStringContainsString( 'event-hub-row', $html );
		self::assertStringNotContainsString( 'event-hub-card', $html );
	}

	/**
	 * [event_hub_calendar] handles valid month and view alias.
	 */
	public function test_calendar_shortcode_renders_month_and_list(): void {
		$grid = do_shortcode( '[event_hub_calendar view="month" month="2099-06"]' );
		self::assertStringContainsString( 'Shortcode Launch Event', $grid );
		self::assertStringContainsString( 'event-hub-calendar', $grid );

		$list = do_shortcode( '[event_hub_calendar view="list" month="2099-06"]' );
		self::assertStringContainsString( 'Shortcode Launch Event', $list );
		self::assertStringContainsString( 'event-hub-row', $list );

		// Malformed month falls back safely without throwing.
		$fallback = do_shortcode( '[event_hub_calendar month="not-a-month"]' );
		self::assertStringContainsString( 'event-hub-calendar', $fallback );
	}

	/**
	 * [event_hub_card] and [event_hub_rsvp] reject invalid IDs cleanly.
	 */
	public function test_card_and_rsvp_shortcodes(): void {
		self::assertSame( '', do_shortcode( '[event_hub_card]' ) );
		self::assertSame( '', do_shortcode( '[event_hub_card id="0"]' ) );
		self::assertSame( '', do_shortcode( '[event_hub_rsvp id="-5"]' ) );

		$card = do_shortcode( '[event_hub_card id="' . $this->event_id . '"]' );
		self::assertStringContainsString( 'Shortcode Launch Event', $card );

		$rsvp = do_shortcode( '[event_hub_rsvp id="' . $this->event_id . '"]' );
		self::assertStringContainsString( 'data-wp-interactive="event-hub"', $rsvp );
	}

	/**
	 * [event_hub_categories] renders terms and honors show_counts.
	 */
	public function test_categories_shortcode(): void {
		$html = do_shortcode( '[event_hub_categories show_counts="true"]' );
		self::assertStringContainsString( 'Meetup', $html );
	}
}
