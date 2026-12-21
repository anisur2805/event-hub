<?php
/**
 * Shortcode compatibility layer (UF-04).
 *
 * Exposes the five Event Hub blocks as shortcodes so classic-editor,
 * Elementor, Divi, and WPBakery sites can embed every surface without
 * duplicating markup or asset registration logic.
 *
 * @package event-hub
 */

declare( strict_types=1 );

namespace EventHub;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers `[event_hub_*]` shortcodes that delegate directly to the
 * registered Gutenberg blocks (or Render_Blocks callbacks when build
 * metadata is absent) so styles, script modules, and Interactivity API
 * state stay single-source.
 */
final class Shortcodes {

	/**
	 * Registers all Event Hub shortcodes. Called from Plugin::boot().
	 *
	 * @return void
	 */
	public function boot(): void {
		add_shortcode( 'event_hub_list', array( $this, 'list_shortcode' ) );
		add_shortcode( 'event_hub_calendar', array( $this, 'calendar_shortcode' ) );
		add_shortcode( 'event_hub_card', array( $this, 'card_shortcode' ) );
		add_shortcode( 'event_hub_rsvp', array( $this, 'rsvp_shortcode' ) );
		add_shortcode( 'event_hub_categories', array( $this, 'categories_shortcode' ) );
	}

	/**
	 * Renders `[event_hub_list category="" limit="6" show_filters="true" layout="grid"]`.
	 *
	 * @param array<string,mixed>|string $atts Shortcode attributes.
	 * @return string
	 */
	public function list_shortcode( $atts ): string {
		$parsed = shortcode_atts(
			array(
				'category'     => '',
				'limit'        => '6',
				'show_filters' => 'true',
				'layout'       => 'grid',
			),
			is_array( $atts ) ? $atts : array(),
			'event_hub_list'
		);

		$layout    = 'list' === strtolower( trim( (string) $parsed['layout'] ) ) ? 'list' : 'grid';
		$raw_limit = self::positive_int( $parsed['limit'] );
		$limit     = $raw_limit > 0 ? min( 50, $raw_limit ) : 6;

		$attributes = array(
			'categoryId'   => sanitize_title( (string) $parsed['category'] ),
			'postsPerPage' => $limit,
			'showFilters'  => self::to_bool( $parsed['show_filters'], true ),
			'layout'       => $layout,
		);

		return self::delegate(
			'event-hub/event-list',
			$attributes,
			array( Render_Blocks::class, 'render_event_list_block' )
		);
	}

	/**
	 * Renders `[event_hub_calendar view="grid" month=""]`.
	 * Accepts `month` as an alias for `grid` so callers match either the
	 * block attribute or calendar naming.
	 *
	 * @param array<string,mixed>|string $atts Shortcode attributes.
	 * @return string
	 */
	public function calendar_shortcode( $atts ): string {
		$parsed = shortcode_atts(
			array(
				'view'  => 'grid',
				'month' => '',
			),
			is_array( $atts ) ? $atts : array(),
			'event_hub_calendar'
		);

		$raw_view = strtolower( trim( (string) $parsed['view'] ) );
		$view     = match ( $raw_view ) {
			'list' => 'list',
			'week' => 'week',
			'day'  => 'day',
			default => 'grid',
		};

		$raw_month = trim( (string) $parsed['month'] );
		$month     = 1 === preg_match( '/^[0-9]{4}-(0[1-9]|1[0-2])\z/', $raw_month ) ? $raw_month : '';

		$attributes = array(
			'view'         => $view,
			'initialMonth' => $month,
		);

		return self::delegate(
			'event-hub/event-calendar',
			$attributes,
			array( Render_Blocks::class, 'render_calendar_block' )
		);
	}

	/**
	 * Renders `[event_hub_card id="0"]`. Returns '' for invalid/missing ID.
	 *
	 * @param array<string,mixed>|string $atts Shortcode attributes.
	 * @return string
	 */
	public function card_shortcode( $atts ): string {
		$parsed = shortcode_atts(
			array( 'id' => '0' ),
			is_array( $atts ) ? $atts : array(),
			'event_hub_card'
		);

		$event_id = self::positive_int( $parsed['id'] );

		if ( $event_id < 1 ) {
			return '';
		}

		return self::delegate(
			'event-hub/event-card',
			array( 'eventId' => $event_id ),
			array( Render_Blocks::class, 'render_event_card_block' )
		);
	}

	/**
	 * Renders `[event_hub_rsvp id="0"]`. Returns '' for invalid/missing ID.
	 *
	 * @param array<string,mixed>|string $atts Shortcode attributes.
	 * @return string
	 */
	public function rsvp_shortcode( $atts ): string {
		$parsed = shortcode_atts(
			array( 'id' => '0' ),
			is_array( $atts ) ? $atts : array(),
			'event_hub_rsvp'
		);

		$event_id = self::positive_int( $parsed['id'] );

		if ( $event_id < 1 ) {
			return '';
		}

		return self::delegate(
			'event-hub/rsvp-button',
			array( 'eventId' => $event_id ),
			array( Render_Blocks::class, 'render_rsvp_button_block' )
		);
	}

	/**
	 * Renders `[event_hub_categories show_counts="true"]`.
	 *
	 * @param array<string,mixed>|string $atts Shortcode attributes.
	 * @return string
	 */
	public function categories_shortcode( $atts ): string {
		$parsed = shortcode_atts(
			array( 'show_counts' => 'true' ),
			is_array( $atts ) ? $atts : array(),
			'event_hub_categories'
		);

		return self::delegate(
			'event-hub/event-categories',
			array( 'showCounts' => self::to_bool( $parsed['show_counts'], true ) ),
			array( Render_Blocks::class, 'render_event_categories_block' )
		);
	}

	/**
	 * Delegates rendering through WP core `render_block()` when the block
	 * is registered (auto-enqueues block stylesheet + viewScriptModule),
	 * falling back to the PHP render callback when build metadata is absent.
	 *
	 * @param string              $block_name Full block name.
	 * @param array<string,mixed> $attributes Sanitized block attributes.
	 * @param callable            $fallback   Direct render callback.
	 * @return string
	 */
	private static function delegate( string $block_name, array $attributes, callable $fallback ): string {
		if ( wp_style_is( 'event-hub-blocks', 'registered' ) ) {
			wp_enqueue_style( 'event-hub-blocks' );
		}

		$registry = \WP_Block_Type_Registry::get_instance();

		if ( $registry->is_registered( $block_name ) ) {
			return render_block(
				array(
					'blockName' => $block_name,
					'attrs'     => $attributes,
				)
			);
		}

		return $fallback( $attributes );
	}

	/**
	 * Parses a strictly positive integer ID (unlike absint(), negative
	 * inputs like "-5" return 0 instead of silently flipping to 5).
	 *
	 * @param mixed $value Raw attribute value.
	 * @return int Positive ID, or 0 when invalid/non-positive.
	 */
	private static function positive_int( mixed $value ): int {
		if ( ! is_scalar( $value ) ) {
			return 0;
		}

		$raw = trim( (string) $value );

		if ( 1 !== preg_match( '/^[0-9]+$/', $raw ) ) {
			return 0;
		}

		$id = (int) $raw;

		return $id > 0 ? $id : 0;
	}

	/**
	 * Parses shortcode boolean strings strictly ("false", "0", "no", "off"
	 * evaluate false; unrecognized values keep the default).
	 *
	 * @param mixed $value    Raw attribute value.
	 * @param bool  $fallback Default when value is not a recognized boolean token.
	 * @return bool
	 */
	private static function to_bool( mixed $value, bool $fallback ): bool {
		if ( is_bool( $value ) ) {
			return $value;
		}

		$parsed = filter_var( $value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE );

		return null === $parsed ? $fallback : $parsed;
	}
}
