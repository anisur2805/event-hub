<?php
/**
 * Shared server-render helpers for the three Event Hub blocks.
 *
 * @package event-hub
 */

declare( strict_types=1 );

namespace EventHub;

use WP_Post;
use WP_User;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Public API used by the render.php templates under includes/blocks/
 * (docs/ARCHITECTURE.md): summary(), render_card(), render_rsvp_button().
 * All output is escaped.
 */
final class Render_Blocks {

	/**
	 * Builds the normalized event summary. Accepts a post ID or WP_Post.
	 *
	 * @param int|WP_Post $event Event post ID or object.
	 * @return array{id:int,title:string,permalink:string,excerpt:string,start:string,end:string,venue:string,venueUrl:string,organizer:string,organizerUrl:string,externalUrl:string,capacity:int|null,counts:array{going:int,waitlist:int},rsvpOpen:bool,status:string,cutoffClosed:bool,cutoffNotOpen:bool,categories:string[],category_names:string[],tags:string[],tag_names:string[]}
	 */
	public static function summary( int|WP_Post $event ): array {
		$post = get_post( $event );

		if ( ! $post instanceof WP_Post ) {
			return array(
				'id'             => 0,
				'title'          => '',
				'permalink'      => '',
				'excerpt'        => '',
				'start'          => '',
				'end'            => '',
				'venue'          => '',
				'venueUrl'       => '',
				'organizer'      => '',
				'organizerUrl'   => '',
				'externalUrl'    => '',
				'capacity'       => null,
				'counts'         => array(
					'going'    => 0,
					'waitlist' => 0,
				),
				'rsvpOpen'       => false,
				'status'         => '',
				'cutoffClosed'   => false,
				'cutoffNotOpen'  => false,
				'categories'     => array(),
				'category_names' => array(),
				'tags'           => array(),
				'tag_names'      => array(),
			);
		}

		$title     = get_the_title( $post );
		$permalink = (string) get_permalink( $post );
		$excerpt   = wp_strip_all_tags( (string) get_the_excerpt( $post ) );
		$excerpt   = (string) wp_specialchars_decode( $excerpt, ENT_QUOTES );
		$venue     = self::venue_label( $post->ID );

		$repository = Plugin::instance()->repository();
		$counts     = $repository->counts( $post->ID );
		$capacity   = self::capacity( $post->ID );

		// Cutoff verdicts (2.4): either boundary outside the window kills
		// rsvpOpen; the flags drive the button/pill message choice.
		$cutoffs   = $repository->rsvp_cutoffs( $post->ID );
		$rsvp_open = true;

		// Status (5.3): a cancelled/postponed event has no bookable surface.
		$status = Event_Status::get( $post->ID );

		if ( '' !== $status ) {
			$rsvp_open = false;
		}

		if ( null !== $capacity && $counts['going'] >= $capacity ) {
			$rsvp_open = false;
		}

		if ( $cutoffs['closed'] || $cutoffs['not_open'] ) {
			$rsvp_open = false;
		}

		$categories     = array();
		$category_names = array();
		$terms          = get_the_terms( $post, 'eh_event_category' );

		if ( is_array( $terms ) ) {
			foreach ( $terms as $term ) {
				$categories[]     = (string) $term->slug;
				$category_names[] = (string) $term->name;
			}
		}

		$tags      = array();
		$tag_names = array();
		$tag_terms = get_the_terms( $post, 'eh_event_tag' );

		if ( is_array( $tag_terms ) ) {
			foreach ( $tag_terms as $term ) {
				$tags[]      = (string) $term->slug;
				$tag_names[] = (string) $term->name;
			}
		}

		$venue_entity     = self::linked_entity( (int) $post->ID, 'eh_venue_id', 'eh_venue' );
		$venue_url        = 0 !== $venue_entity['id'] ? (string) get_permalink( $venue_entity['id'] ) : '';
		$organizer_entity = self::linked_entity( (int) $post->ID, 'eh_organizer_id', 'eh_organizer' );
		$organizer_url    = 0 !== $organizer_entity['id'] ? (string) get_permalink( $organizer_entity['id'] ) : '';

		return array(
			'id'             => (int) $post->ID,
			'title'          => $title,
			'permalink'      => $permalink,
			'excerpt'        => $excerpt,
			'start'          => self::meta_iso( $post->ID, 'eh_start' ),
			'end'            => self::meta_iso( $post->ID, 'eh_end' ),
			'venue'          => $venue,
			'venueUrl'       => $venue_url,
			'organizer'      => $organizer_entity['title'],
			'organizerUrl'   => $organizer_url,
			'externalUrl'    => self::external_url( $post->ID ),
			'capacity'       => $capacity,
			'counts'         => $counts,
			'rsvpOpen'       => $rsvp_open,
			'status'         => $status,
			'cutoffClosed'   => $cutoffs['closed'],
			'cutoffNotOpen'  => $cutoffs['not_open'],
			'categories'     => $categories,
			'category_names' => $category_names,
			'tags'           => $tags,
			'tag_names'      => $tag_names,
		);
	}

	/**
	 * The venue string every display surface shows (ROADMAP 5.1): the linked
	 * eh_venue post's title when `eh_venue_id` points at a published venue,
	 * else the legacy free-text `eh_venue` meta. One read path so cards,
	 * admin columns, REST and CLI can never drift.
	 *
	 * @param int $event_id Event post ID.
	 * @return string Venue label ('' when unset).
	 */
	public static function venue_label( int $event_id ): string {
		$linked = self::linked_entity( $event_id, 'eh_venue_id', 'eh_venue' );

		return '' !== $linked['title'] ? $linked['title'] : (string) get_post_meta( $event_id, 'eh_venue', true );
	}

	/**
	 * Reads structured address parts for a venue post (UF-02).
	 *
	 * @param int $venue_id Venue post ID.
	 * @return array{street:string,city:string,state:string,postal_code:string,country:string}
	 */
	public static function venue_address_parts( int $venue_id ): array {
		return array(
			'street'      => trim( (string) get_post_meta( $venue_id, 'eh_venue_address', true ) ),
			'city'        => trim( (string) get_post_meta( $venue_id, 'eh_venue_city', true ) ),
			'state'       => trim( (string) get_post_meta( $venue_id, 'eh_venue_state', true ) ),
			'postal_code' => trim( (string) get_post_meta( $venue_id, 'eh_venue_postal_code', true ) ),
			'country'     => trim( (string) get_post_meta( $venue_id, 'eh_venue_country', true ) ),
		);
	}

	/**
	 * Formats a venue's structured address into a readable single line.
	 *
	 * @param int $venue_id Venue post ID.
	 * @return string
	 */
	public static function venue_formatted_address( int $venue_id ): string {
		$parts = self::venue_address_parts( $venue_id );
		$city  = trim( implode( ', ', array_filter( array( $parts['city'], $parts['state'] ), static fn ( string $v ): bool => '' !== $v ) ) );
		$tail  = trim( implode( ' ', array_filter( array( $city, $parts['postal_code'] ), static fn ( string $v ): bool => '' !== $v ) ) );

		return implode(
			', ',
			array_filter(
				array( $parts['street'], $tail, $parts['country'] ),
				static fn ( string $v ): bool => '' !== $v
			)
		);
	}

	/**
	 * Validates an organizer-provided absolute http(s) URL with a host.
	 *
	 * @param string $raw Raw URL string.
	 * @return string Validated URL, or '' when empty/invalid.
	 */
	public static function gate_http_url( string $raw ): string {
		$raw = trim( $raw );

		if ( '' === $raw ) {
			return '';
		}

		$url = esc_url_raw( $raw, array( 'http', 'https' ) );

		if ( '' === $url ) {
			return '';
		}

		$parts  = wp_parse_url( $url );
		$scheme = is_array( $parts ) ? strtolower( (string) ( $parts['scheme'] ?? '' ) ) : '';
		$host   = is_array( $parts ) ? (string) ( $parts['host'] ?? '' ) : '';

		return ( in_array( $scheme, array( 'http', 'https' ), true ) && '' !== $host ) ? $url : '';
	}

	/**
	 * Validates decimal latitude (-90..90). Shared by Venue_Meta_Box and
	 * Structured_Data so write and read paths never disagree.
	 *
	 * @param string $value Raw latitude string.
	 * @return bool
	 */
	public static function is_valid_lat( string $value ): bool {
		return 1 === preg_match( '/^-?([0-8]?[0-9](\.[0-9]+)?|90(\.0+)?)\z/', trim( $value ) );
	}

	/**
	 * Validates decimal longitude (-180..180). Shared by Venue_Meta_Box and
	 * Structured_Data so write and read paths never disagree.
	 *
	 * @param string $value Raw longitude string.
	 * @return bool
	 */
	public static function is_valid_lng( string $value ): bool {
		return 1 === preg_match( '/^-?((1[0-7][0-9]|[0-9]?[0-9])(\.[0-9]+)?|180(\.0+)?)\z/', trim( $value ) );
	}

	/**
	 * Validated public website URL for a venue post (http/https + host).
	 *
	 * @param int $venue_id Venue post ID.
	 * @return string
	 */
	public static function venue_website_url( int $venue_id ): string {
		return self::gate_http_url( (string) get_post_meta( $venue_id, 'eh_venue_website', true ) );
	}

	/**
	 * The gated directions URL for an event's LINKED venue (ROADMAP §5B),
	 * or '' when the event has no link/it is junk. Same shape as the 5A.4
	 * external_url() twin: esc_url_raw + scheme/host requirement — junk,
	 * relative or non-http values degrade to ''. Only a linked eh_venue
	 * carries the meta, so a free-text venue (legacy `eh_venue` meta) has
	 * nowhere to store a URL and renders '' — the plugin never fabricates a
	 * directions link from the venue NAME.
	 *
	 * @param int $event_id Event post ID.
	 * @return string Absolute http(s) URL, or '' when unset/unlinked/invalid.
	 */
	public static function venue_directions_url( int $event_id ): string {
		$venue = self::linked_entity( $event_id, 'eh_venue_id', 'eh_venue' );

		if ( 0 === $venue['id'] ) {
			return '';
		}

		$raw = trim( (string) get_post_meta( $venue['id'], 'eh_venue_directions_url', true ) );

		if ( '' === $raw ) {
			return '';
		}

		$url = esc_url_raw( $raw );

		if ( '' === $url ) {
			return '';
		}

		$scheme = (string) wp_parse_url( $url, PHP_URL_SCHEME );
		$host   = (string) wp_parse_url( $url, PHP_URL_HOST );

		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) || '' === $host ) {
			return '';
		}

		return $url;
	}

	/**
	 * The validated external registration URL for an event (ROADMAP 5A.4),
	 * or '' when the event uses the internal RSVP form. One read path so the
	 * front-end fold, REST surfaces and admin columns can never drift. The
	 * meta schema holds no URL pattern (legitimate links are too varied for
	 * a save-time regex), so THIS is the gate: esc_url_raw + a scheme/host
	 * requirement — junk, relative or non-http values degrade to '' and the
	 * event simply keeps its internal form (same read-side-twin shape as
	 * linked_entity()).
	 *
	 * @param int $event_id Event post ID.
	 * @return string Absolute http(s) URL, or '' when unset/invalid.
	 */
	public static function external_url( int $event_id ): string {
		$raw = trim( (string) get_post_meta( $event_id, 'eh_external_url', true ) );

		if ( '' === $raw ) {
			return '';
		}

		$url = esc_url_raw( $raw );

		if ( '' === $url ) {
			return '';
		}

		$scheme = (string) wp_parse_url( $url, PHP_URL_SCHEME );
		$host   = (string) wp_parse_url( $url, PHP_URL_HOST );

		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) || '' === $host ) {
			return '';
		}

		return $url;
	}

	/**
	 * The gated online joining URL for a virtual event (ROADMAP 5.6), or ''
	 * when the event has none/it is junk. SECRET-bearing: the meta key is
	 * underscore-prefixed (`_eh_online_url`), which puts it behind core's
	 * protected-meta rule — it can never ride an anonymous /wp/v2 read the
	 * way eh_external_url does. Validity gate is read-side, exactly the
	 * 5A.4 twin (esc_url_raw + http/https + host); implausible saved values
	 * degrade to '' rather than 400ing a legitimate varied link.
	 *
	 * Callers are responsible for the ENTITLEMENT half (who may learn the
	 * URL): the REST read route checks the manage token resolves to a going
	 * row; the manage page renders it only for going rows; emails attach it
	 * only in going-recipient branches. This function itself does NO
	 * entitlement check — do not call it from a public serializer.
	 *
	 * @param int $event_id Event post ID.
	 * @return string Absolute http(s) URL, or '' when unset/invalid.
	 */
	public static function online_url( int $event_id ): string {
		$raw = trim( (string) get_post_meta( $event_id, '_eh_online_url', true ) );

		if ( '' === $raw ) {
			return '';
		}

		$url = esc_url_raw( $raw );

		if ( '' === $url ) {
			return '';
		}

		$scheme = (string) wp_parse_url( $url, PHP_URL_SCHEME );
		$host   = (string) wp_parse_url( $url, PHP_URL_HOST );

		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) || '' === $host ) {
			return '';
		}

		return $url;
	}

	/**
	 * Whether the event takes place online (5.6): an online URL is set and
	 * valid. The FACT is public (cards badge it, REST/JSON-LD expose it);
	 * only the URL value is gated.
	 *
	 * @param int $event_id Event post ID.
	 * @return bool
	 */
	public static function is_virtual( int $event_id ): bool {
		return '' !== self::online_url( $event_id );
	}

	/**
	 * Resolves a linked-entity meta ID to its published post, ignoring stale
	 * or non-existent IDs (fallback lives with the caller). The ID whitelist
	 * is the digits-only read-side twin of the meta schema pattern.
	 *
	 * @param int    $event_id Event post ID.
	 * @param string $meta_key Meta key holding the ID ('eh_venue_id' | 'eh_organizer_id').
	 * @param string $post_type Expected entity post type.
	 * @return array{title:string,id:int} Resolved entity ('' / 0 when unlinked or stale).
	 */
	public static function linked_entity( int $event_id, string $meta_key, string $post_type ): array {
		$empty = array(
			'title' => '',
			'id'    => 0,
		);

		$raw = trim( (string) get_post_meta( $event_id, $meta_key, true ) );

		if ( '' === $raw || ! ctype_digit( $raw ) || (int) $raw < 1 ) {
			return $empty;
		}

		$post = get_post( (int) $raw );

		if ( ! $post instanceof WP_Post || $post_type !== $post->post_type || 'publish' !== $post->post_status ) {
			return $empty;
		}

		return array(
			'title' => (string) get_the_title( $post ),
			'id'    => (int) $post->ID,
		);
	}

	/**
	 * Builds the complete escaped card HTML for one event summary.
	 *
	 * Anatomy (PROBLEM-3 editorial design): bold date block (day large, month
	 * small, aria-hidden — the datetime line repeats the date for screen
	 * readers), status pill, title, meta, capacity bar, RSVP form.
	 *
	 * @param array<string,mixed> $s Render_Blocks::summary() output.
	 * @return string
	 */
	public static function render_card( array $s ): string {
		if ( empty( $s['id'] ) ) {
			return '';
		}

		$day   = self::date_part( (string) $s['start'], 'j' );
		$month = self::date_part( (string) $s['start'], 'M' );
		$pill  = self::status_pill( $s );
		$past  = $pill['past'];
		$bar   = null !== $s['capacity'] ? self::capacity_bar( $s ) : '';
		$terms = (array) $s['category_names'];
		$thumb = get_the_post_thumbnail(
			(int) $s['id'],
			'medium',
			array(
				'loading' => 'lazy',
				'class'   => 'event-hub-card__img',
			)
		);

		ob_start();
		?>
		<article class="event-hub-card<?php echo $past ? ' event-hub-card--past' : ''; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- constant string. ?>">
			<div class="event-hub-card__layout">
				<?php if ( '' !== $thumb ) : ?>
					<figure class="event-hub-card__thumb"><?php echo $thumb; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- get_the_post_thumbnail() returns safe core HTML. ?></figure>
				<?php endif; ?>
				<div class="event-hub-card__date" aria-hidden="true">
					<span class="event-hub-card__day"><?php echo esc_html( $day ); ?></span>
					<span class="event-hub-card__month"><?php echo esc_html( $month ); ?></span>
				</div>
				<div class="event-hub-card__body">
					<p class="event-hub-card__pill event-hub-card__pill--<?php echo esc_attr( (string) $pill['key'] ); ?>"><?php echo esc_html( (string) $pill['label'] ); ?></p>
					<h3 class="event-hub-card__title">
						<a href="<?php echo esc_url( (string) $s['permalink'] ); ?>"><?php echo esc_html( (string) $s['title'] ); ?></a>
					</h3>
					<p class="event-hub-card__datetime">
						<time datetime="<?php echo esc_attr( (string) $s['start'] ); ?>"><?php echo esc_html( self::human_range( (string) $s['start'], (string) $s['end'] ) ); ?></time>
					</p>
					<?php if ( '' !== (string) $s['venue'] ) : ?>
						<p class="event-hub-card__venue"><?php echo esc_html( (string) $s['venue'] ); ?></p>
					<?php endif; ?>
					<?php if ( self::is_virtual( (int) $s['id'] ) ) : ?>
						<p class="event-hub-card__online"><?php esc_html_e( 'Online', 'event-hub' ); ?></p>
					<?php endif; ?>
					<?php if ( '' !== (string) $s['excerpt'] ) : ?>
						<p class="event-hub-card__excerpt"><?php echo esc_html( (string) $s['excerpt'] ); ?></p>
					<?php endif; ?>
					<?php if ( array() !== $terms ) : ?>
						<p class="event-hub-card__categories"><?php echo esc_html( implode( ', ', $terms ) ); ?></p>
					<?php endif; ?>
					<?php
					if ( '' !== $bar ) {
						// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- capacity_bar() escapes internally.
						echo $bar;
					}
					?>
				</div>
			</div>
			<?php
			// The RSVP region sits outside the date/body layout so it spans the
			// full card width instead of the narrow text column (the tall stacked
			// form was squeezing the card and leaving a dead column under the
			// date tile).
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- render_rsvp_button() escapes internally.
			echo self::render_rsvp_button( (int) $s['id'] );
			?>
		</article>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Compact one-row rendering for the list layout (§5B): date chip, status
	 * pill, title link, datetime/venue meta line, and the going count. Same
	 * escaping discipline as render_card() — every dynamic value through an
	 * esc_ helper, status pill reusing status_pill().
	 *
	 * @param array<string,mixed> $s Event summary (Render_Blocks::summary()).
	 * @return string
	 */
	public static function render_row( array $s ): string {
		if ( empty( $s['id'] ) ) {
			return '';
		}

		$day   = self::date_part( (string) $s['start'], 'j' );
		$month = self::date_part( (string) $s['start'], 'M' );
		$pill  = self::status_pill( $s );
		$past  = $pill['past'];

		ob_start();
		?>
		<article class="event-hub-row<?php echo $past ? ' event-hub-row--past' : ''; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- constant string. ?>">
			<div class="event-hub-row__date" aria-hidden="true">
				<span class="event-hub-row__day"><?php echo esc_html( $day ); ?></span>
				<span class="event-hub-row__month"><?php echo esc_html( $month ); ?></span>
			</div>
			<div class="event-hub-row__body">
				<h3 class="event-hub-row__title">
					<a href="<?php echo esc_url( (string) $s['permalink'] ); ?>"><?php echo esc_html( (string) $s['title'] ); ?></a>
					<span class="event-hub-row__pill event-hub-row__pill--<?php echo esc_attr( (string) $pill['key'] ); ?>"><?php echo esc_html( (string) $pill['label'] ); ?></span>
				</h3>
				<p class="event-hub-row__meta">
					<time datetime="<?php echo esc_attr( (string) $s['start'] ); ?>"><?php echo esc_html( self::human_range( (string) $s['start'], (string) $s['end'] ) ); ?></time>
					<?php if ( '' !== (string) $s['venue'] ) : ?>
						<span class="event-hub-row__venue"><?php echo esc_html( (string) $s['venue'] ); ?></span>
					<?php endif; ?>
					<?php if ( self::is_virtual( (int) $s['id'] ) ) : ?>
						<span class="event-hub-row__online"><?php esc_html_e( 'Online', 'event-hub' ); ?></span>
					<?php endif; ?>
				</p>
				<p class="event-hub-row__count"><?php echo esc_html( self::count_text( (int) $s['counts']['going'], (int) $s['counts']['waitlist'], $past, $s['capacity'] ) ); ?></p>
			</div>
		</article>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Formats one date part of an ISO 8601 value ('j' day, 'M' month).
	 * Empty on absent/unparsable input.
	 *
	 * @param string $iso    ISO 8601 datetime.
	 * @param string $format PHP date format character.
	 * @return string
	 */
	private static function date_part( string $iso, string $format ): string {
		if ( '' === $iso ) {
			return '';
		}

		try {
			return ( new \DateTimeImmutable( $iso ) )->format( $format );
		} catch ( \Exception $e ) {
			return '';
		}
	}

	/**
	 * Resolves the card status pill: Cancelled > Postponed > Past > Waitlist
	 * (full, list building) > Sold out (full) > Few spots left (>=80%
	 * capacity, not full) > Open.
	 *
	 * Cancelled/Postponed outrank Past on purpose: a cancelled event never
	 * "took place", so the Past pill would hide what attendees need to see
	 * (5.3); a postponed event is not over either.
	 *
	 * @param array<string,mixed> $s Render_Blocks::summary() output.
	 * @return array{key:string,label:string,past:bool}
	 */
	private static function status_pill( array $s ): array {
		$past = self::is_past( $s );

		// Status (5.3) outranks everything — the state attendees must see.
		// 'past' stays false even for a past cancelled event: the pill is
		// Cancelled, not the muted Past styling.
		$status = (string) ( $s['status'] ?? '' );

		if ( '' !== $status ) {
			return array(
				'key'   => $status,
				'label' => 'cancelled' === $status
					? __( 'Cancelled', 'event-hub' )
					: __( 'Postponed', 'event-hub' ),
				'past'  => false,
			);
		}

		if ( $past ) {
			return array(
				'key'   => 'past',
				'label' => __( 'Past', 'event-hub' ),
				'past'  => true,
			);
		}

		// Cutoff-closed beats capacity states: an event whose registration
		// window shut still has seats, but the button is gone (2.4).
		if ( ! empty( $s['cutoffClosed'] ) ) {
			return array(
				'key'   => 'closed',
				'label' => __( 'Closed', 'event-hub' ),
				'past'  => false,
			);
		}

		$capacity = null !== $s['capacity'] ? (int) $s['capacity'] : null;
		$going    = (int) $s['counts']['going'];
		$waitlist = (int) $s['counts']['waitlist'];

		if ( null !== $capacity && $going >= $capacity ) {
			// Full: show "Waitlist" once the list has takers, "Sold out" before.
			if ( $waitlist > 0 ) {
				return array(
					'key'   => 'waitlist',
					'label' => __( 'Waitlist', 'event-hub' ),
					'past'  => false,
				);
			}

			return array(
				'key'   => 'soldout',
				'label' => __( 'Sold out', 'event-hub' ),
				'past'  => false,
			);
		}

		if ( null !== $capacity && $capacity > 0 && $going / $capacity >= 0.8 ) {
			return array(
				'key'   => 'few',
				'label' => __( 'Few spots left', 'event-hub' ),
				'past'  => false,
			);
		}

		return array(
			'key'   => 'open',
			'label' => __( 'Open', 'event-hub' ),
			'past'  => false,
		);
	}

	/**
	 * True when the event's end (or start, when no end exists) has passed.
	 *
	 * @param array<string,mixed> $s Render_Blocks::summary() output.
	 * @return bool
	 */
	private static function is_past( array $s ): bool {
		$end_ref = self::iso_to_timestamp( (string) $s['end'] );

		if ( null === $end_ref ) {
			$end_ref = self::iso_to_timestamp( (string) $s['start'] );
		}

		return null !== $end_ref && $end_ref < time();
	}

	/**
	 * Capacity progress bar (going of capacity spots), ARIA-progressbar
	 * semantics; percentage capped at 100.
	 *
	 * @param array<string,mixed> $s Render_Blocks::summary() output.
	 * @return string
	 */
	private static function capacity_bar( array $s ): string {
		$capacity = max( 0, (int) $s['capacity'] );
		$going    = max( 0, (int) $s['counts']['going'] );
		$pct      = $capacity > 0 ? min( 100, (int) round( ( $going / $capacity ) * 100 ) ) : 100;
		$label    = self::capacity_label( $s );

		return sprintf(
			'<div class="event-hub-card__progress" role="progressbar" aria-valuemin="0" aria-valuemax="%1$s" aria-valuenow="%2$s" aria-valuetext="%3$s"><span class="event-hub-card__progress-fill" style="width:%4$s%%"></span></div>',
			esc_attr( (string) $capacity ),
			esc_attr( (string) min( $going, $capacity ) ),
			esc_attr( $label ),
			esc_attr( (string) $pct )
		);
	}

	/**
	 * Builds the RSVP button markup (iAPI context contract in
	 * docs/ARCHITECTURE.md "iAPI store event-hub").
	 *
	 * UX decision: one [RSVP] (going) button by default; when capacity is
	 * reached (rsvpOpen false, capacity set) the button switches to
	 * [Join waitlist]. Both states use the two actions rsvpGoing /
	 * rsvpWaitlist; exactly one is rendered per state so the frontend store
	 * has a single handler per variant (no data-attribute prop plumbing).
	 *
	 * @param int  $event_id Event post ID. 0 resolves to the current/queried
	 *                       post: the CPT template seeds the block with 0 so a
	 *                       newly created event needs no author action.
	 * @param bool $expanded Whether the progressive-disclosure form starts
	 *                       open (true on single-event pages; false on cards).
	 * @return string
	 */
	public static function render_rsvp_button( int $event_id, bool $expanded = false ): string {
		/*
		 * Resolve the template sentinel BEFORE get_post(): get_post( 0 )
		 * silently falls back to the global post, which rendered a correct-
		 * looking form whose context still carried eventId 0 — every submit
		 * then 400'd ("A valid eventId is required"). Use the loop post
		 * (single template / query) and fall back to the queried object.
		 */
		if ( $event_id < 1 ) {
			$current  = get_the_ID();
			$event_id = $current > 0 ? (int) $current : (int) get_queried_object_id();
		}

		$event = get_post( $event_id );

		if ( ! $event instanceof WP_Post || 'eh_event' !== $event->post_type || 'publish' !== $event->post_status ) {
			return '';
		}

		$summary  = self::summary( $event );
		$counts   = $summary['counts'];
		$capacity = $summary['capacity'];
		$full     = null !== $capacity && $counts['going'] >= $capacity;
		$past     = self::is_past( $summary );
		$closed   = ! empty( $summary['cutoffClosed'] );
		$not_open = ! empty( $summary['cutoffNotOpen'] );
		$status   = (string) $summary['status'];

		$user = wp_get_current_user();

		// Directive-safe state: every data-wp-text/bind target must resolve in
		// PHP too (the server processor replaces JS-only getters with null and
		// wipes server-rendered content — DECISIONS.md #30).
		$going_text = self::count_text( (int) $counts['going'], (int) $counts['waitlist'], $past, $capacity );

		$context = array(
			'eventId'      => $event_id,
			'capacity'     => $capacity,
			'counts'       => array(
				'going'    => (int) $counts['going'],
				'waitlist' => (int) $counts['waitlist'],
			),
			'mine'         => null,
			'busy'         => false,
			'feedback'     => '',
			'full'         => $full,
			'rsvpOpen'     => (bool) $summary['rsvpOpen'],
			'past'         => $past,
			'countText'    => $going_text,
			'name'         => 0 !== $user->ID ? $user->display_name : '',
			'email'        => 0 !== $user->ID ? $user->user_email : '',
			'guests'       => 1,
			// DB 1.7.0 optional fields: SSR defaults resolve the binds in PHP
			// (#30 rule); the store carries the typed values.
			'phone'        => '',
			'note'         => '',
			// 5A.1: PHP NEVER pre-renders a token; the store fills this from
			// the 201 body client-side. Server default '' keeps the SSR
			// region directive-safe (every bind target resolves in PHP, #30).
			'manageUrl'    => '',
			'linkCopied'   => false,
			// Copy-button label seeded server-side so the SSR text survives
			// (the old inline ternary is not a directive the iAPI runtime
			// evaluates — hydration wiped the label to an empty button).
			'copyLabel'    => __( 'Copy link', 'event-hub' ),
			// Filled by the store alongside manageUrl; SSR default stays ''
			// because the panel itself is hidden until the 201 arrives.
			'successTitle' => '',
		);

		self::seed_interactivity_state( $user );

		if ( $past ) {
			// Past events are inert: plain markup only — the count line (when
			// the event drew attendees) plus the closed notice. No iAPI region,
			// no form, no feedback slot: the interactive region's top border +
			// empty feedback painted a stray outlined box on past cards.
			ob_start();
			?>
			<?php if ( '' !== $going_text ) : ?>
				<p class="event-hub-rsvp__count"><?php echo esc_html( $going_text ); ?></p>
			<?php endif; ?>
			<p class="event-hub-rsvp__closed"><?php esc_html_e( 'This event has already taken place.', 'event-hub' ); ?></p>
			<?php
			return (string) ob_get_clean();
		}

		if ( '' !== $status ) {
			// Cancelled/postponed (5.3) are inert like past, but name the
			// state — the write guard would 409 (cancelled) anyway, and a
			// postponed event must not invite signups while its date is
			// unsettled. The count line stays when there are rows.
			ob_start();
			?>
			<?php if ( '' !== $going_text ) : ?>
				<p class="event-hub-rsvp__count"><?php echo esc_html( $going_text ); ?></p>
			<?php endif; ?>
			<p class="event-hub-rsvp__closed">
				<?php
				echo 'cancelled' === $status
					? esc_html__( 'This event has been cancelled.', 'event-hub' )
					: esc_html__( 'This event has been postponed — the new date will be announced.', 'event-hub' );
				?>
			</p>
			<?php
			return (string) ob_get_clean();
		}

		if ( $closed || $not_open ) {
			// Cutoff modes (2.4) are inert like past, but honest about why:
			// the form is gone (the write guard would 409 anyway) and the
			// notice names the state. Count line stays when there are rows.
			ob_start();
			?>
			<?php if ( '' !== $going_text ) : ?>
				<p class="event-hub-rsvp__count"><?php echo esc_html( $going_text ); ?></p>
			<?php endif; ?>
			<p class="event-hub-rsvp__closed">
				<?php echo $not_open ? esc_html__( 'RSVPs have not opened yet.', 'event-hub' ) : esc_html__( 'RSVPs are closed.', 'event-hub' ); ?>
			</p>
			<?php
			return (string) ob_get_clean();
		}

		/*
		 * 5A.4 external registration: a validated eh_external_url folds the
		 * whole interactive region to ONE outbound link — no iAPI context,
		 * no directives, no form, so a third-party page can never fight the
		 * store and #30 has no bind targets to satisfy. Count line still
		 * renders (social proof); capacity math stays server-side but no
		 * internal RSVP can be created (the REST route is unreachable from
		 * this markup and create() remains the only write path for rows).
		 */
		$external_url = (string) ( $summary['externalUrl'] ?? '' );

		if ( '' !== $external_url ) {
			ob_start();
			?>
			<div class="event-hub-rsvp event-hub-rsvp--external">
				<?php if ( '' !== $going_text ) : ?>
					<p class="event-hub-rsvp__count"><?php echo esc_html( $going_text ); ?></p>
				<?php endif; ?>
				<a
					class="event-hub-rsvp__button event-hub-rsvp__register"
					href="<?php echo esc_url( $external_url ); ?>"
					target="_blank"
					rel="nofollow noopener noreferrer"
				><?php esc_html_e( 'Register', 'event-hub' ); ?></a>
			</div>
			<?php
			return (string) ob_get_clean();
		}

		$toggle_label = $full
			? __( 'Join waitlist', 'event-hub' )
			: __( 'RSVP', 'event-hub' );

		ob_start();
		?>
		<div
			class="event-hub-rsvp"
			data-wp-interactive="event-hub"
			<?php echo wp_interactivity_data_wp_context( $context ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- helper-safe attribute output. ?>
		>
			<?php if ( '' !== $going_text ) : ?>
				<p class="event-hub-rsvp__count">
					<span data-wp-text="context.countText"><?php echo esc_html( $going_text ); ?></span>
				</p>
			<?php endif; ?>
			<?php
			/*
			 * Progressive disclosure: the card shows one CTA; the five-field
			 * form expands on demand. A permanently expanded form made every
			 * card ~800px tall and pushed the next row off-screen.
			 */
			?>
			<details class="event-hub-rsvp__disclosure"<?php echo $expanded ? ' open' : ''; ?>>
				<summary class="event-hub-rsvp__button event-hub-rsvp__button--toggle">
					<span class="event-hub-rsvp__toggle-closed"><?php echo esc_html( $toggle_label ); ?></span>
					<span class="event-hub-rsvp__toggle-open"><?php esc_html_e( 'Hide form', 'event-hub' ); ?></span>
				</summary>
				<div class="event-hub-rsvp__panel">
					<?php if ( $summary['rsvpOpen'] || $full ) : ?>
						<div
							class="event-hub-rsvp__form"
							data-wp-bind--hidden="context.manageUrl"
						>
					<div class="event-hub-rsvp__field">
						<label class="event-hub-rsvp__label" for="event-hub-name-<?php echo esc_attr( (string) $event_id ); ?>"><?php esc_html_e( 'Name', 'event-hub' ); ?></label>
						<input
							id="event-hub-name-<?php echo esc_attr( (string) $event_id ); ?>"
							class="event-hub-rsvp__input"
							type="text"
							name="event_hub_name"
							autocomplete="name"
							data-wp-bind--value="context.name"
							data-wp-on--input="actions.setName"
						/>
					</div>
					<div class="event-hub-rsvp__field">
						<label class="event-hub-rsvp__label" for="event-hub-email-<?php echo esc_attr( (string) $event_id ); ?>"><?php esc_html_e( 'Email', 'event-hub' ); ?></label>
						<input
							id="event-hub-email-<?php echo esc_attr( (string) $event_id ); ?>"
							class="event-hub-rsvp__input"
							type="email"
							name="event_hub_email"
							autocomplete="email"
							data-wp-bind--value="context.email"
							data-wp-on--input="actions.setEmail"
						/>
					</div>
						<?php
						// Seats per RSVP (2.3): 1..MAX_GUESTS. Plain <select>
						// wired to context via two directives; PHP renders every
						// option so the no-JS markup stays complete.
						?>
					<div class="event-hub-rsvp__field">
						<label class="event-hub-rsvp__label" for="event-hub-guests-<?php echo esc_attr( (string) $event_id ); ?>"><?php esc_html_e( 'Seats', 'event-hub' ); ?></label>
						<select
							id="event-hub-guests-<?php echo esc_attr( (string) $event_id ); ?>"
							class="event-hub-rsvp__input"
							data-wp-bind--value="context.guests"
							data-wp-on--input="actions.setGuests"
						>
							<?php for ( $seat = 1; $seat <= Rsvp_Repository::MAX_GUESTS; $seat++ ) : ?>
								<option value="<?php echo esc_attr( (string) $seat ); ?>"><?php echo esc_html( (string) number_format_i18n( $seat ) ); ?></option>
							<?php endfor; ?>
						</select>
					</div>
						<?php
						// DB 1.7.0 optional attendee fields: both bind the same
						// way as name/email; empty submits as '' (repository
						// stores NULL). No required-ness, no pattern gate.
						?>
					<div class="event-hub-rsvp__field">
						<label class="event-hub-rsvp__label" for="event-hub-phone-<?php echo esc_attr( (string) $event_id ); ?>"><?php esc_html_e( 'Phone (optional)', 'event-hub' ); ?></label>
						<input
							id="event-hub-phone-<?php echo esc_attr( (string) $event_id ); ?>"
							class="event-hub-rsvp__input"
							type="tel"
							name="event_hub_phone"
							autocomplete="tel"
							maxlength="32"
							data-wp-bind--value="context.phone"
							data-wp-on--input="actions.setPhone"
						/>
					</div>
					<div class="event-hub-rsvp__field event-hub-rsvp__field--full">
						<label class="event-hub-rsvp__label" for="event-hub-note-<?php echo esc_attr( (string) $event_id ); ?>"><?php esc_html_e( 'Note for the organizer (optional)', 'event-hub' ); ?></label>
						<textarea
							id="event-hub-note-<?php echo esc_attr( (string) $event_id ); ?>"
							class="event-hub-rsvp__input"
							name="event_hub_note"
							maxlength="500"
							rows="2"
							data-wp-bind--value="context.note"
							data-wp-on--input="actions.setNote"
						></textarea>
					</div>
						<?php
						// Honeypot + time-trap token (T15, Form_Guard). The trap
						// field is visually hidden (CSS clip); the token is opaque.
						?>
						<input
							type="text"
							name="<?php echo esc_attr( Form_Guard::HONEYPOT_FIELD ); ?>"
							value=""
							class="event-hub-rsvp__hp"
							tabindex="-1"
							autocomplete="off"
							aria-hidden="true"
						/>
						<input
							type="hidden"
							name="<?php echo esc_attr( Form_Guard::TOKEN_FIELD ); ?>"
							value="<?php echo esc_attr( Form_Guard::issue_token( $event_id ) ); ?>"
						/>
					</div>
					<?php endif; ?>
					<?php if ( $full ) : ?>
						<button
							type="button"
							class="event-hub-rsvp__button event-hub-rsvp__button--waitlist"
							data-wp-bind--disabled="context.busy"
							data-wp-on--click="actions.rsvpWaitlist"
						><?php esc_html_e( 'Join waitlist', 'event-hub' ); ?></button>
					<?php else : ?>
						<button
							type="button"
							class="event-hub-rsvp__button event-hub-rsvp__button--going"
							data-wp-bind--disabled="context.busy"
							data-wp-on--click="actions.rsvpGoing"
						><?php esc_html_e( 'RSVP', 'event-hub' ); ?></button>
					<?php endif; ?>
				</div>
			</details>
			<p class="event-hub-rsvp__feedback" data-wp-text="context.feedback"></p>
			<?php
			/*
			 * 5A.1 success panel (redesigned): the region flips to a single
			 * confirmation card — the form fields + button collapse (hidden
			 * binding on the form wrapper) and the panel takes the floor.
			 * Hidden server-side (empty manageUrl + hidden class); the store
			 * fills the URL from the 201 and both binds flip together. Without
			 * JS it never renders visible — the form above stays the RSVP
			 * surface (no-JS honesty, #30). The confirmation emails stay
			 * opt-in: this panel works either way, because the token came in
			 * the 201 body.
			 */
			?>
			<div
				class="event-hub-rsvp__success"
				role="status"
				data-wp-bind--hidden="!context.manageUrl"
				data-wp-class--event-hub-rsvp__success--active="context.manageUrl"
			>
				<p class="event-hub-rsvp__success-title" data-wp-text="context.successTitle"></p>
				<p class="event-hub-rsvp__success-help"><?php esc_html_e( 'Keep this link — it manages your booking.', 'event-hub' ); ?></p>
				<a
					class="event-hub-rsvp__success-link"
					data-wp-bind--href="context.manageUrl"
					href=""
				><?php esc_html_e( 'Manage your booking', 'event-hub' ); ?></a>
				<p class="event-hub-rsvp__success-hint"><?php esc_html_e( 'You can also cancel or rename from this link at any time.', 'event-hub' ); ?></p>
				<p>
					<button
						type="button"
						class="event-hub-rsvp__button event-hub-rsvp__button--copy"
						data-wp-on--click="actions.copyManageLink"
						data-wp-text="context.copyLabel"
					><?php esc_html_e( 'Copy link', 'event-hub' ); ?></button>
				</p>
			</div>
			<noscript>
				<p class="event-hub-rsvp__noscript"><?php esc_html_e( 'Enable JavaScript to RSVP.', 'event-hub' ); ?></p>
			</noscript>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Renders the event-list block (attributes: categoryId, postsPerPage,
	 * showFilters). Called as render_callback from Plugin::register_blocks().
	 *
	 * @param array<string,mixed> $attributes Block attributes.
	 * @return string
	 */
	public static function render_event_list_block( array $attributes ): string {
		$category_slug = isset( $attributes['categoryId'] ) ? sanitize_title( (string) $attributes['categoryId'] ) : '';
		$per_page      = isset( $attributes['postsPerPage'] ) ? max( 1, absint( $attributes['postsPerPage'] ) ) : 6;
		$show_filters  = ! isset( $attributes['showFilters'] ) || (bool) $attributes['showFilters'];
		// Layout (§5B): 'grid' (full cards) or 'list' (compact rows). Junk
		// attribute values render the grid — the pre-layout look.
		$layout = isset( $attributes['layout'] ) && 'list' === $attributes['layout'] ? 'list' : 'grid';

		// No-JS filter (DECISIONS.md #13): the controls sit in a GET <form>, so
		// a JavaScript-less submit reloads with ?eh_category=slug&eh_q=…&…. With
		// JS the store fetches REST and swaps cards client-side (filter.ts).
		// 5.5 adds keyword (eh_q), month (eh_list_month) and venue (eh_venue).
		// The list does NOT reuse the calendar's ?eh_month var: a calendar
		// block elsewhere on the page navigates months with it, and a shared
		// var would make calendar nav silently filter the list too.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only GET filters, no state change.
		$get_filter = isset( $_GET['eh_category'] ) ? sanitize_title( wp_unslash( (string) $_GET['eh_category'] ) ) : '';
		if ( '' !== $get_filter ) {
			$category_slug = $get_filter;
		}

		$filters = array(
			'search' => isset( $_GET['eh_q'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['eh_q'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only GET filter.
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only GET filter.
			'month'  => isset( $_GET['eh_list_month'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['eh_list_month'] ) ) : '',
			'venue'  => isset( $_GET['eh_venue'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['eh_venue'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only GET filter.
		);

		$get_limit = isset( $_GET['eh_limit'] ) ? absint( wp_unslash( (string) $_GET['eh_limit'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only pagination limit.
		$limit     = $get_limit > 0 ? min( 50, max( $per_page, $get_limit ) ) : $per_page;

		$events = self::upcoming_events( $limit, '' !== $category_slug ? array( $category_slug ) : array(), $filters );

		$terms = get_terms(
			array(
				'taxonomy'   => 'eh_event_category',
				'hide_empty' => true,
			)
		);

		$options = is_array( $terms ) ? $terms : array();

		// Venue select options (5.5): venues actually linked to an UPCOMING
		// event — a picker listing venues with no upcoming events reads as
		// broken and filters to a guaranteed-empty list. The CPT is bounded;
		// one bounded ids re-query + object-cached meta reads beat raw SQL.
		// Only runs when filters are shown (no reason to pay otherwise).
		$venue_options = array();

		if ( $show_filters ) {
			$id_args           = self::upcoming_query_args( 200, array(), array() );
			$id_args['fields'] = 'ids';
			$id_query          = new \WP_Query( $id_args );

			$used_venue_ids = array();

			foreach ( $id_query->posts as $event_id ) {
				$venue_id = (string) get_post_meta( (int) $event_id, 'eh_venue_id', true );

				if ( '' !== $venue_id && ctype_digit( $venue_id ) ) {
					$used_venue_ids[ (int) $venue_id ] = true;
				}
			}

			foreach ( array_keys( $used_venue_ids ) as $venue_id ) {
				$venue_post = get_post( $venue_id );

				if ( $venue_post instanceof \WP_Post && 'eh_venue' === $venue_post->post_type && 'publish' === $venue_post->post_status ) {
					$venue_options[] = array(
						'id'    => $venue_id,
						'title' => (string) $venue_post->post_title,
					);
				}
			}

			usort(
				$venue_options,
				static fn ( array $a, array $b ): int => strcasecmp( $a['title'], $b['title'] )
			);
		}

		$event_count = count( $events );
		$total_count = self::upcoming_count( '' !== $category_slug ? array( $category_slug ) : array(), $filters );

		if ( $total_count > $event_count ) {
			// The block renders at most `postsPerPage`; say so instead of
			// reporting the page size as the match count (and disagreeing
			// with the category pills).
			$found_text = (string) sprintf(
				/* translators: 1: events shown, 2: total matching events. */
				__( 'Showing %1$s of %2$s events', 'event-hub' ),
				(string) number_format_i18n( $event_count ),
				(string) number_format_i18n( $total_count )
			);
		} else {
			$found_text = (string) sprintf(
				/* translators: %s: number of events found. */
				_n( '%s event found', '%s events found', $total_count, 'event-hub' ),
				(string) number_format_i18n( $total_count )
			);
		}

		$has_more = $total_count > $event_count && $event_count < 50;

		$context = array(
			'categories'   => array_map(
				static fn( $term ): array => array(
					'id'   => (int) $term->term_id,
					'name' => (string) $term->name,
					'slug' => (string) $term->slug,
				),
				$options
			),
			'selected'     => $category_slug,
			'postsPerPage' => $per_page,
			'limit'        => $limit,
			'hasMore'      => $has_more,
			'foundText'    => $found_text,
			'search'       => $filters['search'],
			'venue'        => $filters['venue'],
			'month'        => $filters['month'],
			'busy'         => false,
			'hasError'     => false,
		);

		$form_action = esc_url(
			home_url(
				esc_url_raw( isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( (string) $_SERVER['REQUEST_URI'] ) : '/' )
			)
		);

		self::seed_interactivity_state( wp_get_current_user() );

		ob_start();
		?>
		<div
			<?php echo get_block_wrapper_attributes( array( 'class' => 'event-hub-event-list' . ( 'list' === $layout ? ' event-hub-event-list--layout-list' : '' ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- core helper output. ?>
			data-wp-interactive="event-hub"
			data-wp-router-region="event-hub-list"
			data-wp-class--is-busy="context.busy"
			data-wp-class--has-error="context.hasError"
			<?php echo wp_interactivity_data_wp_context( $context ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- helper-safe attribute output. ?>
		>
			<?php if ( $show_filters ) : ?>
				<?php // The form shows whenever filters are on — search needs no terms; selects appear only with options. ?>
				<form class="event-hub-event-list__filterform" method="get" action="<?php echo esc_url( $form_action ); ?>" data-wp-on--submit="actions.filterSubmit">
					<?php if ( array() !== $options ) : ?>
						<label class="event-hub-event-list__filterlabel" for="event-hub-filter"><?php esc_html_e( 'Category', 'event-hub' ); ?></label>
						<select
							id="event-hub-filter"
							class="event-hub-event-list__filter"
							name="eh_category"
							data-wp-on--change="actions.filterCategory"
						>
							<option value=""><?php esc_html_e( 'All categories', 'event-hub' ); ?></option>
							<?php foreach ( $options as $term ) : ?>
								<option value="<?php echo esc_attr( $term->slug ); ?>" <?php selected( $category_slug, $term->slug ); ?>><?php echo esc_html( $term->name ); ?></option>
							<?php endforeach; ?>
						</select>
					<?php endif; ?>
					<?php if ( array() !== $venue_options ) : ?>
						<label class="event-hub-event-list__filterlabel" for="event-hub-venue-filter"><?php esc_html_e( 'Venue', 'event-hub' ); ?></label>
						<select
							id="event-hub-venue-filter"
							class="event-hub-event-list__filter"
							name="eh_venue"
							data-wp-on--change="actions.filterCategory"
						>
							<option value=""><?php esc_html_e( 'All venues', 'event-hub' ); ?></option>
							<?php foreach ( $venue_options as $venue_option ) : ?>
								<option value="<?php echo esc_attr( (string) $venue_option['id'] ); ?>" <?php selected( (string) $filters['venue'], (string) $venue_option['id'] ); ?>><?php echo esc_html( $venue_option['title'] ); ?></option>
							<?php endforeach; ?>
						</select>
					<?php endif; ?>
					<label class="event-hub-event-list__filterlabel" for="event-hub-search"><?php esc_html_e( 'Search', 'event-hub' ); ?></label>
					<input
						type="search"
						id="event-hub-search"
						class="event-hub-event-list__filter event-hub-event-list__search"
						name="eh_q"
						value="<?php echo esc_attr( $filters['search'] ); ?>"
						placeholder="<?php esc_attr_e( 'Keyword…', 'event-hub' ); ?>"
					/>
					<label class="event-hub-event-list__filterlabel" for="event-hub-month"><?php esc_html_e( 'Month', 'event-hub' ); ?></label>
					<input
						type="month"
						id="event-hub-month"
						class="event-hub-event-list__filter event-hub-event-list__month"
						name="eh_list_month"
						value="<?php echo esc_attr( $filters['month'] ); ?>"
					/>
					<button type="submit" class="event-hub-event-list__apply"><?php esc_html_e( 'Apply', 'event-hub' ); ?></button>
				</form>
			<?php endif; ?>
			<p class="event-hub-event-list__found" data-wp-text="context.foundText" role="status" aria-live="polite"><?php echo esc_html( $found_text ); ?></p>
			<div class="event-hub-event-list__grid eh-list-grid">
				<?php
				if ( array() === $events ) {
					printf(
						'<p class="event-hub-event-list__empty">%s</p>',
						esc_html__( 'No upcoming events.', 'event-hub' )
					);
				}

				foreach ( $events as $summary ) {
					// List layout (§5B): one compact row per event — date
					// chip, title link, datetime/venue meta line, and the
					// count line; no excerpt, progress bar, or categories.
					// All values echo through render_card()'s escaped
					// summary fields (render_row keeps the same discipline).
					// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- render_row() escapes internally.
					echo 'list' === $layout ? self::render_row( $summary ) : self::render_card( $summary );
				}
				?>
			</div>
			<?php
			$next_limit = min( 50, $limit + $per_page );
			$more_url   = add_query_arg( 'eh_limit', $next_limit, $form_action );
			?>
			<div class="event-hub-event-list__more" data-wp-bind--hidden="!context.hasMore"<?php echo $has_more ? '' : ' hidden'; ?>>
				<a
					class="event-hub-event-list__more-button"
					href="<?php echo esc_url( $more_url ); ?>"
					data-wp-on--click="actions.loadMore"
				><?php esc_html_e( 'Load more events', 'event-hub' ); ?></a>
			</div>
			<?php if ( $show_filters && 'grid' === $layout ) : ?>
				<?php // Card skeleton for client-side filtering (filter.ts clones it); slot placeholders only, no live directives. ?>
				<template data-eh-card-tpl>
					<article class="event-hub-card event-hub-card--filtered">
						<div class="event-hub-card__layout">
							<div class="event-hub-card__date" aria-hidden="true">
								<span class="event-hub-card__day" data-eh-slot="day"></span>
								<span class="event-hub-card__month" data-eh-slot="month"></span>
							</div>
							<div class="event-hub-card__body">
								<p class="event-hub-card__pill" data-eh-slot="pill"></p>
								<h3 class="event-hub-card__title"><a data-eh-slot="titlelink" href="#"><span data-eh-slot="title"></span></a></h3>
								<p class="event-hub-card__datetime"><time data-eh-slot="datetime"></time></p>
								<p class="event-hub-card__venue" data-eh-slot="venue"></p>
								<p class="event-hub-card__online" data-eh-slot="online" hidden></p>
								<p class="event-hub-card__excerpt" data-eh-slot="excerpt"></p>
								<p class="event-hub-card__categories" data-eh-slot="categories"></p>
								<div class="event-hub-card__progress" role="progressbar" aria-valuemin="0"><span class="event-hub-card__progress-fill" data-eh-slot="barfill"></span></div>
								<p class="event-hub-rsvp__count"><span data-eh-slot="count"></span></p>
								<p class="event-hub-card__details"><a data-eh-slot="link" href="#"><?php esc_html_e( 'View details', 'event-hub' ); ?></a></p>
							</div>
						</div>
					</article>
				</template>
			<?php endif; ?>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Resolves the calendar's viewing month (ROADMAP §3.3): the
	 * `eh_month=YYYY-MM` GET value when valid, else the block's initialMonth
	 * attribute (YYYY-MM), else the current month. One resolver for both the
	 * no-JS GET navigation and the server-rendered initial state; the client
	 * store echoes the same format.
	 *
	 * @param string $initial_month Block attribute (YYYY-MM or '').
	 * @return array{year:int,month:int,iso:string} iso = YYYY-MM.
	 */
	public static function calendar_month( string $initial_month = '' ): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view selector, no state change.
		$get_month = isset( $_GET['eh_month'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['eh_month'] ) ) : '';

		$candidates = array( $get_month, $initial_month );

		foreach ( $candidates as $candidate ) {
			if ( 1 === preg_match( '/^\d{4}-(0[1-9]|1[0-2])$/', $candidate ) ) {
				return array(
					'year'  => (int) substr( $candidate, 0, 4 ),
					'month' => (int) substr( $candidate, 5, 2 ),
					'iso'   => $candidate,
				);
			}
		}

		// Site-clock "now" (time() + gmt_offset): the same frame the stored
		// meta and the grid run in. Not a UTC timestamp — deliberate.
		$now = time() + (int) ( get_option( 'gmt_offset' ) * HOUR_IN_SECONDS );

		return array(
			'year'  => (int) gmdate( 'Y', $now ),
			'month' => (int) gmdate( 'n', $now ),
			'iso'   => gmdate( 'Y-m', $now ),
		);
	}

	/**
	 * Loads events overlapping the inclusive date window [start_day, end_day]
	 * (YYYY-MM-DD, event-local calendar days). The SQL query uses a widened
	 * ±1-day superset for per-event timezones; exact day-overlap filtering
	 * runs in PHP. Multi-day events appear in every window they overlap.
	 *
	 * @param string $win_start_day Inclusive window start date (Y-m-d).
	 * @param string $win_end_day   Inclusive window end date (Y-m-d).
	 * @return array<int,array<string,mixed>> summary() shapes, start ASC.
	 */
	public static function calendar_window_events( string $win_start_day, string $win_end_day ): array {
		$start_ts   = gmmktime( 0, 0, 0, (int) substr( $win_start_day, 5, 2 ), (int) substr( $win_start_day, 8, 2 ), (int) substr( $win_start_day, 0, 4 ) );
		$end_ts     = gmmktime( 23, 59, 59, (int) substr( $win_end_day, 5, 2 ), (int) substr( $win_end_day, 8, 2 ), (int) substr( $win_end_day, 0, 4 ) );
		$after_sql  = gmdate( 'Y-m-d H:i:s', $start_ts - DAY_IN_SECONDS );
		$before_sql = gmdate( 'Y-m-d H:i:s', $end_ts + DAY_IN_SECONDS );

		/**
		 * Filters the maximum number of events loaded per calendar window (UF-03).
		 *
		 * @param int $max Default cap (500).
		 */
		$max_events = max( 1, (int) apply_filters( 'event_hub_calendar_max_events', 500 ) );

		$query = new \WP_Query(
			array(
				'post_type'      => 'eh_event',
				'post_status'    => 'publish',
				'posts_per_page' => $max_events, // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_posts_per_page -- full-window calendar is the feature.
				'orderby'        => 'meta_value',
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- chronology sort on a bounded CPT.
				'meta_key'       => 'eh_start',
				'order'          => 'ASC',
				'no_found_rows'  => true,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- overlap window filter IS the feature.
				'meta_query'     => array(
					'relation' => 'AND',
					array(
						'key'     => 'eh_start',
						'value'   => $before_sql,
						'compare' => '<=',
						'type'    => 'DATETIME',
					),
					array(
						'relation' => 'OR',
						array(
							'key'     => 'eh_end',
							'value'   => $after_sql,
							'compare' => '>=',
							'type'    => 'DATETIME',
						),
						array(
							'relation' => 'AND',
							array(
								'key'     => 'eh_end',
								'compare' => 'NOT EXISTS',
							),
							array(
								'key'     => 'eh_start',
								'value'   => $after_sql,
								'compare' => '>=',
								'type'    => 'DATETIME',
							),
						),
						array(
							'relation' => 'AND',
							array(
								'key'   => 'eh_end',
								'value' => '',
							),
							array(
								'key'     => 'eh_start',
								'value'   => $after_sql,
								'compare' => '>=',
								'type'    => 'DATETIME',
							),
						),
					),
				),
			)
		);

		$events = array();

		foreach ( is_array( $query->posts ) ? $query->posts : array() as $post ) {
			$summary = self::summary( $post );
			$range   = self::event_day_range( $summary );

			if ( null === $range ) {
				continue;
			}

			if ( $range['start'] <= $win_end_day && $range['end'] >= $win_start_day ) {
				$events[] = $summary;
			}
		}

		return $events;
	}

	/**
	 * Loads events overlapping the given month (UF-03: multi-day events
	 * spanning across month boundaries appear in every month they touch).
	 *
	 * @param array{year:int,month:int} $month Month to load.
	 * @return array<int,array<string,mixed>> summary() shapes, start ASC.
	 */
	public static function calendar_month_events( array $month ): array {
		$first = new \DateTimeImmutable( sprintf( '%04d-%02d-01 12:00:00', $month['year'], $month['month'] ), wp_timezone() );
		$last  = $first->format( 'Y-m-t' );

		return self::calendar_window_events( $first->format( 'Y-m-d' ), $last );
	}

	/**
	 * Returns an event's inclusive [start, end] calendar days (Y-m-d) in its
	 * own timezone (summary ISOs carry the event-zone offset).
	 *
	 * @param array<string,mixed> $summary Render_Blocks::summary() output.
	 * @return array{start:string,end:string}|null
	 */
	private static function event_day_range( array $summary ): ?array {
		$start_raw = (string) ( $summary['start'] ?? '' );

		if ( '' === $start_raw ) {
			return null;
		}

		try {
			$start_dt = new \DateTimeImmutable( $start_raw );
		} catch ( \Exception $e ) {
			return null;
		}

		$end_raw = (string) ( $summary['end'] ?? '' );
		$end_dt  = $start_dt;

		if ( '' !== $end_raw ) {
			try {
				$parsed_end = new \DateTimeImmutable( $end_raw );
				if ( $parsed_end >= $start_dt ) {
					$end_dt = $parsed_end;
				}
			} catch ( \Exception $e ) {
				$end_dt = $start_dt;
			}
		}

		return array(
			'start' => $start_dt->format( 'Y-m-d' ),
			'end'   => $end_dt->format( 'Y-m-d' ),
		);
	}

	/**
	 * Expands events into a map keyed by Y-m-d date inside [win_start, win_end],
	 * annotating each occurrence with span position (`single|start|mid|end`).
	 *
	 * @param array<int,array<string,mixed>> $events        Summary rows.
	 * @param string                         $win_start_day Inclusive Y-m-d.
	 * @param string                         $win_end_day   Inclusive Y-m-d.
	 * @return array<string,array<int,array{summary:array<string,mixed>,span:string}>>
	 */
	private static function expand_events_by_date( array $events, string $win_start_day, string $win_end_day ): array {
		$by_date = array();
		$utc     = new \DateTimeZone( 'UTC' );

		foreach ( $events as $summary ) {
			$range = self::event_day_range( $summary );

			if ( null === $range ) {
				continue;
			}

			$is_multi = $range['start'] < $range['end'];
			$from     = max( $range['start'], $win_start_day );
			$to       = min( $range['end'], $win_end_day );

			$cursor = new \DateTimeImmutable( $from . ' 12:00:00', $utc );
			$limit  = new \DateTimeImmutable( $to . ' 12:00:00', $utc );

			while ( $cursor <= $limit ) {
				$day_iso = $cursor->format( 'Y-m-d' );
				$span    = 'single';

				if ( $is_multi ) {
					if ( $day_iso === $range['start'] ) {
						$span = 'start';
					} elseif ( $day_iso === $range['end'] ) {
						$span = 'end';
					} else {
						$span = 'mid';
					}
				}

				$by_date[ $day_iso ][] = array(
					'summary' => $summary,
					'span'    => $span,
				);

				$cursor = $cursor->modify( '+1 day' );
			}
		}

		return $by_date;
	}

	/**
	 * Resolves the active calendar view (`grid|list|week|day`).
	 * GET `?eh_view=` wins over the block attribute; junk falls back safely.
	 *
	 * @param string $attr_view Block attribute value.
	 * @return string
	 */
	private static function calendar_view( string $attr_view ): string {
		$allowed = array( 'grid', 'list', 'week', 'day' );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view selector, no state change.
		$get_view = isset( $_GET['eh_view'] ) ? sanitize_key( wp_unslash( (string) $_GET['eh_view'] ) ) : '';

		if ( in_array( $get_view, $allowed, true ) ) {
			return $get_view;
		}

		return in_array( $attr_view, $allowed, true ) ? $attr_view : 'grid';
	}

	/**
	 * Resolves the anchor date (Y-m-d) for week/day views.
	 * Priority: valid `?eh_date=YYYY-MM-DD`, else 1st of `?eh_month`/initialMonth
	 * if explicitly set, else today in site time.
	 *
	 * @param array{year:int,month:int,iso:string} $month Resolved month array.
	 * @return string Y-m-d.
	 */
	private static function calendar_anchor_date( array $month ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only date selector, no state change.
		$get_date = isset( $_GET['eh_date'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['eh_date'] ) ) : '';

		if ( 1 === preg_match( '/^(\d{4})-(\d{2})-(\d{2})\z/', $get_date, $m ) ) {
			if ( checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
				return $get_date;
			}
		}

		$now_dt = new \DateTimeImmutable( 'now', wp_timezone() );

		if ( $month['iso'] === $now_dt->format( 'Y-m' ) ) {
			return $now_dt->format( 'Y-m-d' );
		}

		return $month['iso'] . '-01';
	}

	/**
	 * Renders the event-calendar block (attributes: initialMonth, view).
	 * Supports `grid` (month), `week`, `day`, and `list` views with multi-day
	 * event spanning (UF-03). All nav/view links work without JS and route
	 * smoothly through `@wordpress/interactivity-router` with JS.
	 *
	 * @param array<string,mixed> $attributes Block attributes.
	 * @return string
	 */
	public static function render_calendar_block( array $attributes ): string {
		$month_iso = isset( $attributes['initialMonth'] ) ? sanitize_text_field( (string) $attributes['initialMonth'] ) : '';
		$attr_view = isset( $attributes['view'] ) ? sanitize_key( (string) $attributes['view'] ) : 'grid';
		$view      = self::calendar_view( $attr_view );

		$month         = self::calendar_month( $month_iso );
		$anchor_iso    = self::calendar_anchor_date( $month );
		$start_of_week = (int) get_option( 'start_of_week' );

		$anchor = static function ( string $time ): \DateTimeImmutable {
			return new \DateTimeImmutable( $time, wp_timezone() );
		};

		$now_dt      = new \DateTimeImmutable( 'now', wp_timezone() );
		$today_iso   = $now_dt->format( 'Y-m-d' );
		$today_month = $now_dt->format( 'Y-m' );

		$base_url = home_url( esc_url_raw( isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( (string) $_SERVER['REQUEST_URI'] ) : '/' ) );
		$base_url = remove_query_arg( array( 'eh_month', 'eh_date', 'eh_view' ), $base_url );

		$week_start     = $anchor( $anchor_iso . ' 12:00:00' );
		$leading_blanks = 0;
		$days_in_month  = 0;

		// Compute window bounds, nav URLs, and heading per view.
		if ( 'week' === $view ) {
			$anchor_dt  = $anchor( $anchor_iso . ' 12:00:00' );
			$diff       = ( ( (int) $anchor_dt->format( 'w' ) ) - $start_of_week + 7 ) % 7;
			$week_start = $anchor_dt->modify( "-{$diff} day" );
			$week_end   = $week_start->modify( '+6 day' );
			$win_start  = $week_start->format( 'Y-m-d' );
			$win_end    = $week_end->format( 'Y-m-d' );
			$events     = self::calendar_window_events( $win_start, $win_end );
			$by_date    = self::expand_events_by_date( $events, $win_start, $win_end );

			$prev_dt    = $week_start->modify( '-7 day' );
			$next_dt    = $week_start->modify( '+7 day' );
			$prev_url   = add_query_arg(
				array(
					'eh_view'  => 'week',
					'eh_date'  => $prev_dt->format( 'Y-m-d' ),
					'eh_month' => $prev_dt->format( 'Y-m' ),
				),
				$base_url
			);
			$next_url   = add_query_arg(
				array(
					'eh_view'  => 'week',
					'eh_date'  => $next_dt->format( 'Y-m-d' ),
					'eh_month' => $next_dt->format( 'Y-m' ),
				),
				$base_url
			);
			$prev_label = __( 'Previous week', 'event-hub' );
			$next_label = __( 'Next week', 'event-hub' );
			$label      = sprintf(
				/* translators: 1: week start date, 2: week end date. */
				__( '%1$s – %2$s', 'event-hub' ),
				wp_date( 'M j', $week_start->getTimestamp() ),
				wp_date( 'M j, Y', $week_end->getTimestamp() )
			);
			$count_text = sprintf(
				/* translators: %s: number of events. */
				_n( '%s event this week', '%s events this week', count( $events ), 'event-hub' ),
				(string) number_format_i18n( count( $events ) )
			);
		} elseif ( 'day' === $view ) {
			$day_dt  = $anchor( $anchor_iso . ' 12:00:00' );
			$win_day = $day_dt->format( 'Y-m-d' );
			$events  = self::calendar_window_events( $win_day, $win_day );
			$by_date = array();

			$prev_dt    = $day_dt->modify( '-1 day' );
			$next_dt    = $day_dt->modify( '+1 day' );
			$prev_url   = add_query_arg(
				array(
					'eh_view'  => 'day',
					'eh_date'  => $prev_dt->format( 'Y-m-d' ),
					'eh_month' => $prev_dt->format( 'Y-m' ),
				),
				$base_url
			);
			$next_url   = add_query_arg(
				array(
					'eh_view'  => 'day',
					'eh_date'  => $next_dt->format( 'Y-m-d' ),
					'eh_month' => $next_dt->format( 'Y-m' ),
				),
				$base_url
			);
			$prev_label = wp_date( 'M j', $day_dt->modify( '-1 day' )->getTimestamp() );
			$next_label = wp_date( 'M j', $day_dt->modify( '+1 day' )->getTimestamp() );
			$label      = wp_date( 'l, F j, Y', $day_dt->getTimestamp() );
			$count_text = sprintf(
				/* translators: %s: number of events. */
				_n( '%s event on this day', '%s events on this day', count( $events ), 'event-hub' ),
				(string) number_format_i18n( count( $events ) )
			);
		} else {
			$first          = $anchor( sprintf( '%04d-%02d-01 12:00:00', $month['year'], $month['month'] ) );
			$leading_blanks = ( ( (int) $first->format( 'w' ) ) - $start_of_week + 7 ) % 7;
			$days_in_month  = (int) $first->format( 't' );
			$win_start      = $first->format( 'Y-m-d' );
			$win_end        = $first->format( 'Y-m-t' );
			$events         = self::calendar_month_events( $month );
			$by_date        = self::expand_events_by_date( $events, $win_start, $win_end );

			$prev_iso  = $first->modify( '-1 month' )->format( 'Y-m' );
			$next_iso  = $first->modify( '+1 month' )->format( 'Y-m' );
			$prev_args = array( 'eh_month' => $prev_iso );
			$next_args = array( 'eh_month' => $next_iso );
			if ( 'list' === $view ) {
				$prev_args['eh_view'] = 'list';
				$next_args['eh_view'] = 'list';
			}
			$prev_url   = add_query_arg( $prev_args, $base_url );
			$next_url   = add_query_arg( $next_args, $base_url );
			$prev_label = wp_date( 'F Y', $first->modify( '-1 month' )->getTimestamp() );
			$next_label = wp_date( 'F Y', $first->modify( '+1 month' )->getTimestamp() );
			$label      = wp_date( 'F Y', $first->getTimestamp() );
			$count_text = self::calendar_count_text( count( $events ) );
		}

		$view_tabs = array(
			'grid' => __( 'Month', 'event-hub' ),
			'week' => __( 'Week', 'event-hub' ),
			'day'  => __( 'Day', 'event-hub' ),
			'list' => __( 'List', 'event-hub' ),
		);

		$context = array(
			'busy' => false,
		);

		ob_start();
		?>
		<div
			<?php echo get_block_wrapper_attributes( array( 'class' => 'event-hub-event-calendar event-hub-event-calendar--view-' . $view ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- core helper output. ?>
			data-wp-interactive="event-hub"
			data-wp-router-region="event-hub-calendar"
			data-wp-class--is-busy="context.busy"
			<?php echo wp_interactivity_data_wp_context( $context ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- helper-safe attribute output. ?>
		>
			<div class="event-hub-calendar__head">
				<a
					class="event-hub-calendar__nav event-hub-calendar__nav--prev"
					href="<?php echo esc_url( $prev_url ); ?>"
					data-wp-on--click="actions.calendarNav"
				>&larr; <?php echo esc_html( (string) $prev_label ); ?></a>
				<nav class="event-hub-calendar__views" aria-label="<?php esc_attr_e( 'Calendar view', 'event-hub' ); ?>">
					<?php foreach ( $view_tabs as $tab_key => $tab_label ) : ?>
						<?php
						$tab_args = array( 'eh_view' => $tab_key );
						if ( 'week' === $tab_key || 'day' === $tab_key ) {
							$tab_args['eh_date'] = $anchor_iso;
						} else {
							$tab_args['eh_month'] = $month['iso'];
						}
						$is_active = $tab_key === $view;
						?>
						<a
							class="event-hub-calendar__view-link<?php echo $is_active ? ' is-active' : ''; ?>"
							href="<?php echo esc_url( add_query_arg( $tab_args, $base_url ) ); ?>"
							data-wp-on--click="actions.calendarNav"
							<?php echo $is_active ? 'aria-current="true"' : ''; ?>
						><?php echo esc_html( $tab_label ); ?></a>
					<?php endforeach; ?>
				</nav>
				<a
					class="event-hub-calendar__nav event-hub-calendar__nav--next"
					href="<?php echo esc_url( $next_url ); ?>"
					data-wp-on--click="actions.calendarNav"
				><?php echo esc_html( (string) $next_label ); ?> &rarr;</a>
			</div>

			<div class="event-hub-calendar__body">
				<p class="event-hub-calendar__label" aria-live="polite"><?php echo esc_html( (string) $label ); ?></p>

				<?php if ( 'list' === $view ) : ?>
					<?php
					foreach ( $events as $month_summary ) {
						echo self::render_row( $month_summary ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- render_row escapes internally.
					}

					if ( array() === $events ) {
						printf(
							'<p class="event-hub-calendar__empty">%s</p>',
							esc_html__( 'No events this month.', 'event-hub' )
						);
					}
					?>
				<?php elseif ( 'day' === $view ) : ?>
					<?php
					foreach ( $events as $day_summary ) {
						echo self::render_row( $day_summary ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- render_row escapes internally.
					}

					if ( array() === $events ) {
						printf(
							'<p class="event-hub-calendar__empty">%s</p>',
							esc_html__( 'No events scheduled for this day.', 'event-hub' )
						);
					}
					?>
				<?php elseif ( 'week' === $view ) : ?>
					<table class="event-hub-calendar__grid event-hub-calendar__week" role="grid">
						<thead>
							<tr>
								<?php
								for ( $i = 0; $i < 7; $i++ ) {
									$col_dt = $week_start->modify( "+{$i} day" );
									printf(
										'<th scope="col">%1$s<span class="event-hub-calendar__week-date">%2$s</span></th>',
										esc_html( wp_date( 'D', $col_dt->getTimestamp() ) ),
										esc_html( wp_date( 'j', $col_dt->getTimestamp() ) )
									);
								}
								?>
							</tr>
						</thead>
						<tbody>
							<tr>
								<?php
								for ( $i = 0; $i < 7; $i++ ) {
									$col_dt     = $week_start->modify( "+{$i} day" );
									$col_iso    = $col_dt->format( 'Y-m-d' );
									$day_items  = $by_date[ $col_iso ] ?? array();
									$cell_class = 'event-hub-calendar__cell' . ( $today_iso === $col_iso ? ' event-hub-calendar__cell--today' : '' );

									printf( '<td class="%s">', esc_attr( $cell_class ) );
									if ( array() !== $day_items ) {
										echo '<ul class="event-hub-calendar__events">';
										foreach ( $day_items as $item ) {
											$span_class = 'single' !== $item['span'] ? ' event-hub-calendar__event--span-' . $item['span'] : '';
											printf(
												'<li class="event-hub-calendar__event%1$s"><a href="%2$s">%3$s</a></li>',
												esc_attr( $span_class ),
												esc_url( (string) $item['summary']['permalink'] ),
												esc_html( (string) $item['summary']['title'] )
											);
										}
										echo '</ul>';
									}
									echo '</td>';
								}
								?>
							</tr>
						</tbody>
					</table>
				<?php else : ?>
				<table class="event-hub-calendar__grid" role="grid">
					<thead>
						<tr>
							<?php
							$sunday = $anchor( '2023-01-01 12:00:00' );

							for ( $i = 0; $i < 7; $i++ ) {
								$dow = ( $start_of_week + $i ) % 7;
								$ts  = $sunday->modify( "+{$dow} day" )->getTimestamp();

								printf(
									'<th scope="col" aria-label="%1$s">%2$s</th>',
									esc_attr( wp_date( 'l', $ts ) ),
									esc_html( wp_date( 'D', $ts ) )
								);
							}
							?>
						</tr>
					</thead>
					<tbody>
						<?php
						$day = 1 - $leading_blanks;

						while ( $day <= $days_in_month ) {
							echo '<tr>';

							for ( $col = 0; $col < 7; $col++, $day++ ) {
								if ( $day < 1 || $day > $days_in_month ) {
									echo '<td class="event-hub-calendar__cell event-hub-calendar__cell--pad"></td>';
									continue;
								}

								$day_iso   = sprintf( '%04d-%02d-%02d', $month['year'], $month['month'], $day );
								$day_items = $by_date[ $day_iso ] ?? array();
								$classes   = 'event-hub-calendar__cell';

								if ( $today_month === $month['iso'] && (int) $now_dt->format( 'j' ) === $day ) {
									$classes .= ' event-hub-calendar__cell--today';
								}

								printf( '<td class="%s">', esc_attr( $classes ) );
								printf(
									'<span class="event-hub-calendar__daynum">%s</span>',
									esc_html( (string) number_format_i18n( $day ) )
								);

								if ( array() !== $day_items ) {
									echo '<ul class="event-hub-calendar__events">';

									foreach ( $day_items as $item ) {
										$span_class = 'single' !== $item['span'] ? ' event-hub-calendar__event--span-' . $item['span'] : '';
										printf(
											'<li class="event-hub-calendar__event%1$s"><a href="%2$s">%3$s</a></li>',
											esc_attr( $span_class ),
											esc_url( (string) $item['summary']['permalink'] ),
											esc_html( (string) $item['summary']['title'] )
										);
									}

									echo '</ul>';
								}

								echo '</td>';
							}

							echo '</tr>';
						}
						?>
					</tbody>
				</table>
				<?php endif; ?>

				<p class="event-hub-calendar__count"><?php echo esc_html( $count_text ); ?></p>

				<noscript>
					<p class="event-hub-calendar__noscript"><?php esc_html_e( 'Use the links above to browse other dates and views.', 'event-hub' ); ?></p>
				</noscript>
			</div>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Shared "N events this month" line for the calendar footer.
	 *
	 * @param int $count Events in the rendered month.
	 * @return string
	 */
	public static function calendar_count_text( int $count ): string {
		return (string) sprintf(
			/* translators: %s: number of events. */
			_n( '%s event this month', '%s events this month', $count, 'event-hub' ),
			(string) number_format_i18n( $count )
		);
	}

	/**
	 * Renders the event-card block (attribute: eventId).
	 *
	 * @param array<string,mixed> $attributes Block attributes.
	 * @return string
	 */
	public static function render_event_card_block( array $attributes ): string {
		$event_id = isset( $attributes['eventId'] ) ? absint( $attributes['eventId'] ) : 0;
		$post     = get_post( $event_id );

		if ( ! $post instanceof WP_Post || 'eh_event' !== $post->post_type || 'publish' !== $post->post_status ) {
			return '';
		}

		$summary = self::summary( $post );

		$wrapper = get_block_wrapper_attributes( array( 'class' => 'event-hub-event-card' ) );

		$card = self::render_card( $summary );

		if ( '' === $card ) {
			return '';
		}

		return '<div ' . $wrapper . '>' . $card . '</div>';
	}

	/**
	 * "Add to calendar" links for the single-event page (ROADMAP 5A.3):
	 * Google Calendar's template URL and the Outlook web compose deep link,
	 * both plain GET URLs — no JS, no third-party script, the visitor just
	 * follows a link. Data comes from the same summary() fields the ICS
	 * feed uses, so the two surfaces never disagree. Datetimes are sent in
	 * each provider's documented UTC form (Google: compact ICS as in the
	 * ICS feed; Outlook: dashed ISO 8601) — an offset form would carry a
	 * raw '+' that decodes as a space provider-side. Every value is
	 * rawurlencode()d (add_query_arg does NOT encode values, so a title
	 * '&' would break the provider URL). Past events and events without a
	 * start render nothing (same honesty rule as the ICS feed).
	 *
	 * @param array<string,mixed> $s Event summary (Render_Blocks::summary()).
	 * @return string Markup or '' when nothing to offer.
	 */
	public static function calendar_links( array $s ): string {
		$start = (string) ( $s['start'] ?? '' );
		$end   = (string) ( $s['end'] ?? '' );

		if ( '' === $start ) {
			return '';
		}

		// Past events: the date block already says it is over (pill + past
		// modifier); an add-to-calendar link would be noise.
		if ( self::is_past( $s ) ) {
			return '';
		}

		try {
			$start_dt = new \DateTimeImmutable( $start );
			$end_dt   = '' !== $end ? new \DateTimeImmutable( $end ) : null;
		} catch ( \Exception $e ) {
			return ''; // Unparseable clock: never render a wrong-date link.
		}

		// summary() may hold wp-injected entities (&amp;); the ICS exporter
		// decodes before embedding — same rule here, or Google would file
		// the event under "Launch Night &amp; Signals".
		$title     = html_entity_decode( (string) ( $s['title'] ?? '' ), ENT_QUOTES, 'UTF-8' );
		$venue     = html_entity_decode( (string) ( $s['venue'] ?? '' ), ENT_QUOTES, 'UTF-8' );
		$permalink = (string) ( $s['permalink'] ?? '' );
		$excerpt   = wp_strip_all_tags( html_entity_decode( (string) ( $s['excerpt'] ?? '' ), ENT_QUOTES, 'UTF-8' ) );

		// The description carries the event page URL so the calendar entry
		// links back (mirrors the ICS DESCRIPTION approach).
		$description = '' !== $permalink
			? trim( $excerpt . "\n\n" . $permalink )
			: trim( $excerpt );

		$utc = new \DateTimeZone( 'UTC' );

		$calendar_args = array(
			'action'   => 'TEMPLATE',
			'text'     => $title,
			'dates'    => $start_dt->setTimezone( $utc )->format( 'Ymd\THis\Z' )
				. ( null !== $end_dt ? '/' . $end_dt->setTimezone( $utc )->format( 'Ymd\THis\Z' ) : '' ),
			'details'  => $description,
			'location' => $venue,
		);

		$outlook_args = array(
			'path'     => '/calendar/action/compose',
			'rru'      => 'addevent',
			'subject'  => $title,
			'startdt'  => $start_dt->setTimezone( $utc )->format( 'Y-m-d\TH:i:s\Z' ),
			'body'     => $description,
			'location' => $venue,
		);

		if ( null !== $end_dt ) {
			$outlook_args['enddt'] = $end_dt->setTimezone( $utc )->format( 'Y-m-d\TH:i:s\Z' );
		}

		$google  = 'https://calendar.google.com/calendar/render?' . self::cal_query( $calendar_args );
		$outlook = 'https://outlook.live.com/calendar/0/deeplink/compose?' . self::cal_query( $outlook_args );

		ob_start();
		?>
		<div class="event-hub-single__cal">
			<a class="event-hub-single__cal-link" href="<?php echo esc_url( $google ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Add to Google Calendar', 'event-hub' ); ?></a>
			<a class="event-hub-single__cal-link" href="<?php echo esc_url( $outlook ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Add to Outlook', 'event-hub' ); ?></a>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Builds one encoded query string for the calendar provider URLs:
	 * rawurlencode per value (a title '&' becomes %26 instead of a param
	 * break), empty values skipped entirely.
	 *
	 * @param array<string,string> $params Parameter map (key => raw value).
	 * @return string 'key=value&key=value' (values already encoded).
	 */
	private static function cal_query( array $params ): string {
		$pairs = array();

		foreach ( $params as $key => $value ) {
			if ( '' !== (string) $value ) {
				$pairs[] = rawurlencode( (string) $key ) . '=' . rawurlencode( (string) $value );
			}
		}

		return implode( '&', $pairs );
	}

	/**
	 * Renders the event-details view for the plugin's single-event fallback
	 * template (single eh_event posts on themes without their own template).
	 * Reuses the card vocabulary — status pill, capacity bar, category chips
	 * (links to the ?eh_category list filter), RSVP form — at single-page
	 * scale, plus the 5A.3 add-to-calendar links.
	 *
	 * @param WP_Post $post The single event post.
	 * @return string
	 */
	public static function render_single_event( WP_Post $post ): string {
		$s = self::summary( $post );

		if ( empty( $s['id'] ) ) {
			return '';
		}

		$day   = self::date_part( (string) $s['start'], 'j' );
		$month = self::date_part( (string) $s['start'], 'M' );
		$pill  = self::status_pill( $s );
		$bar   = null !== $s['capacity'] ? self::capacity_bar( $s ) : '';
		$terms = (array) $s['category_names'];
		$thumb = get_the_post_thumbnail(
			$post,
			'large',
			array(
				'loading' => 'lazy',
				'class'   => 'event-hub-single__img',
			)
		);

		ob_start();
		?>
		<article class="event-hub-single<?php echo $pill['past'] ? ' event-hub-single--past' : ''; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- constant string. ?>">
			<?php if ( '' !== $thumb ) : ?>
				<figure class="event-hub-single__image"><?php echo $thumb; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- get_the_post_thumbnail() returns safe core HTML. ?></figure>
			<?php endif; ?>
			<header class="event-hub-single__hero">
				<?php if ( '' !== $day ) : ?>
					<div class="event-hub-single__date" aria-hidden="true">
						<span class="event-hub-single__day"><?php echo esc_html( $day ); ?></span>
						<span class="event-hub-single__month"><?php echo esc_html( $month ); ?></span>
					</div>
				<?php endif; ?>
				<div class="event-hub-single__heading">
					<p class="event-hub-single__pill event-hub-card__pill event-hub-card__pill--<?php echo esc_attr( (string) $pill['key'] ); ?>"><?php echo esc_html( (string) $pill['label'] ); ?></p>
					<?php the_title( '<h1 class="event-hub-single__title">', '</h1>' ); ?>
					<p class="event-hub-single__datetime">
						<time datetime="<?php echo esc_attr( (string) $s['start'] ); ?>"><?php echo esc_html( self::human_range( (string) $s['start'], (string) $s['end'] ) ); ?></time>
					</p>
					<?php if ( '' !== (string) $s['venue'] ) : ?>
						<?php
						// UF-02 + §5B: link venue title to its public profile
						// when linked; keep organizer-provided directions URL
						// as a separate action link so neither hides the other.
						$directions = self::venue_directions_url( (int) $s['id'] );
						$venue_url  = (string) ( $s['venueUrl'] ?? '' );
						?>
						<p class="event-hub-single__venue">
							<?php if ( '' !== $venue_url ) : ?>
								<a href="<?php echo esc_url( $venue_url ); ?>"><?php echo esc_html( (string) $s['venue'] ); ?></a>
							<?php elseif ( '' !== $directions ) : ?>
								<a href="<?php echo esc_url( $directions ); ?>"><?php echo esc_html( (string) $s['venue'] ); ?></a>
							<?php else : ?>
								<?php echo esc_html( (string) $s['venue'] ); ?>
							<?php endif; ?>
							<?php if ( '' !== $venue_url && '' !== $directions ) : ?>
								<span aria-hidden="true"> · </span>
								<a class="event-hub-single__directions" href="<?php echo esc_url( $directions ); ?>"><?php esc_html_e( 'Get directions', 'event-hub' ); ?></a>
							<?php endif; ?>
						</p>
					<?php endif; ?>
					<?php if ( '' !== (string) ( $s['organizer'] ?? '' ) && '' !== (string) ( $s['organizerUrl'] ?? '' ) ) : ?>
						<p class="event-hub-single__organizer">
							<?php esc_html_e( 'Organizer:', 'event-hub' ); ?>
							<a href="<?php echo esc_url( (string) $s['organizerUrl'] ); ?>"><?php echo esc_html( (string) $s['organizer'] ); ?></a>
						</p>
					<?php endif; ?>
					<?php if ( self::is_virtual( (int) $s['id'] ) ) : ?>
						<?php // 5.6: public FACT only — joining details reach confirmed attendees via the manage page and emails (docblock DECISIONS #58). ?>
						<p class="event-hub-single__online"><?php esc_html_e( 'Takes place online — joining details are sent to confirmed attendees.', 'event-hub' ); ?></p>
					<?php endif; ?>
				</div>
			</header>
			<?php if ( array() !== $terms ) : ?>
				<ul class="event-hub-single__categories event-hub-event-categories">
					<?php foreach ( $s['categories'] as $i => $slug ) : ?>
						<li>
							<a href="<?php echo esc_url( add_query_arg( 'eh_category', rawurlencode( (string) $slug ), home_url( '/' ) ) ); ?>"><?php echo esc_html( (string) $terms[ $i ] ); ?></a>
						</li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
			<?php
			$tag_slugs = (array) ( $s['tags'] ?? array() );
			$tag_names = (array) ( $s['tag_names'] ?? array() );
			?>
			<?php if ( array() !== $tag_slugs ) : ?>
				<ul class="event-hub-single__tags event-hub-event-categories">
					<?php foreach ( $tag_slugs as $i => $slug ) : ?>
						<?php $tag_link = get_term_link( (string) $slug, 'eh_event_tag' ); ?>
						<?php if ( is_string( $tag_link ) ) : ?>
							<li><a href="<?php echo esc_url( $tag_link ); ?>">#<?php echo esc_html( (string) ( $tag_names[ $i ] ?? $slug ) ); ?></a></li>
						<?php endif; ?>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
			<?php if ( '' !== $bar ) : ?>
				<div class="event-hub-single__capacity">
					<?php
					// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- capacity_bar() escapes internally.
					echo $bar;
					?>
					<p class="event-hub-single__capacity-label"><?php echo esc_html( self::capacity_label( $s ) ); ?></p>
				</div>
			<?php endif; ?>
			<div class="event-hub-single__content">
				<?php the_content(); ?>
			</div>
			<?php
			// 5A.3 add-to-calendar links (past events render '').
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- calendar_links() escapes internally.
			echo self::calendar_links( $s );
			?>
			<?php
			// Yield to an author-placed rsvp-button block: the content already
			// carries a form for this event, so the template never appends a
			// second one (user-reported double form). Empty content still gets
			// the built-in form — new events need zero author action.
			if ( ! has_block( 'event-hub/rsvp-button', $post ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- render_rsvp_button() escapes internally.
				echo self::render_rsvp_button( (int) $s['id'], true );
			}
			?>
		</article>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Renders the rsvp-button block (attribute: eventId).
	 *
	 * @param array<string,mixed> $attributes Block attributes.
	 * @return string
	 */
	public static function render_rsvp_button_block( array $attributes ): string {
		$event_id = isset( $attributes['eventId'] ) ? absint( $attributes['eventId'] ) : 0;

		// On a dedicated single-event page, open the RSVP form by default;
		// keep cards/lists/archives collapsed behind the toggle CTA.
		$resolved_id = $event_id > 0 ? $event_id : (int) get_queried_object_id();
		$expanded    = is_singular( 'eh_event' ) && (int) get_queried_object_id() === $resolved_id;

		$markup = self::render_rsvp_button( $event_id, $expanded );

		if ( '' === $markup ) {
			return '';
		}

		return '<div ' . get_block_wrapper_attributes( array( 'class' => 'event-hub-rsvp-block' ) ) . '>' . $markup . '</div>';
	}

	/**
	 * Renders the event-categories block (attribute: showCounts). Term links
	 * reuse the event-list no-JS filter (?eh_category=slug) so filtering works
	 * with JS disabled; zero terms renders a sensible empty state.
	 *
	 * @param array<string,mixed> $attributes Block attributes.
	 * @return string
	 */
	public static function render_event_categories_block( array $attributes ): string {
		$show_counts = ! isset( $attributes['showCounts'] ) || (bool) $attributes['showCounts'];

		$terms = get_terms(
			array(
				'taxonomy'   => 'eh_event_category',
				'hide_empty' => true,
			)
		);

		$wrapper = get_block_wrapper_attributes( array( 'class' => 'event-hub-event-categories' ) );

		if ( ! is_array( $terms ) || array() === $terms ) {
			return '<div ' . $wrapper . '><p class="event-hub-event-categories__empty">' .
				esc_html__( 'No categories yet.', 'event-hub' ) . '</p></div>';
		}

		// The pill count must match what the list will actually show: the raw
		// term count includes past events (user-reported "New (4)" but zero
		// results). Count only upcoming events, the list's own definition.
		$upcoming_counts = self::upcoming_category_counts();

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only GET filter, no state change.
		$active_slug = isset( $_GET['eh_category'] ) ? sanitize_title( wp_unslash( (string) $_GET['eh_category'] ) ) : '';

		$out = '<div ' . $wrapper . '><ul class="event-hub-event-categories__list">';

		foreach ( $terms as $term ) {
			$url       = add_query_arg( 'eh_category', rawurlencode( $term->slug ), home_url( '/' ) );
			$is_active = '' !== $active_slug && $active_slug === $term->slug;

			$out .= '<li class="event-hub-event-categories__item">';
			$out .= '<a class="event-hub-event-categories__link' . ( $is_active ? ' is-active' : '' ) . '" href="' . esc_url( $url ) . '"' .
				( $is_active ? ' aria-current="true"' : '' ) . '>' . esc_html( $term->name );

			if ( $show_counts ) {
				$count = (int) ( $upcoming_counts[ $term->slug ] ?? 0 );
				/* translators: %s: number of upcoming events in the category. */
				$out .= ' <span class="event-hub-event-categories__count">' . esc_html( sprintf( _x( '(%s)', 'category count wrapper', 'event-hub' ), (string) number_format_i18n( $count ) ) ) . '</span>';
			}

			$out .= '</a></li>';
		}

		$out .= '</ul></div>';

		return $out;
	}

	/**
	 * Counts upcoming events per event-category slug, using the exact same
	 * "upcoming" verdict as the list (SQL superset + per-event end check) so
	 * the category pills can never advertise a number the list contradicts.
	 *
	 * @return array<string,int> Slug => upcoming event count.
	 */
	private static function upcoming_category_counts(): array {
		$args = self::upcoming_query_args( 1, array(), array() );

		// Bypass the builder's per-page clamp: counting needs every match.
		$args['posts_per_page']         = -1;
		$args['fields']                 = 'ids';
		$args['update_post_term_cache'] = false;

		$query = new \WP_Query( $args );
		$now   = time();
		$ids   = array();

		foreach ( $query->posts as $post_id ) {
			$end_ts = self::iso_to_timestamp( (string) get_post_meta( (int) $post_id, 'eh_end', true ) );

			// Same rule as upcoming_events(): only an explicit past end drops
			// the event; no end means it stays upcoming.
			if ( null !== $end_ts && $end_ts < $now ) {
				continue;
			}

			$ids[] = (int) $post_id;
		}

		$counts = array();

		if ( array() === $ids ) {
			return $counts;
		}

		$relations = wp_get_object_terms( $ids, 'eh_event_category', array( 'fields' => 'all_with_object_id' ) );

		if ( is_array( $relations ) ) {
			foreach ( $relations as $relation ) {
				$slug = $relation instanceof \WP_Term ? (string) $relation->slug : '';

				if ( '' !== $slug ) {
					$counts[ $slug ] = ( $counts[ $slug ] ?? 0 ) + 1;
				}
			}
		}

		return $counts;
	}

	/**
	 * Human-readable date/time range. Same-day events (the common case) show
	 * "date · start–end"; multi-day events show "start date, time – end date,
	 * time" so the FE always exposes the end date (front-end gap found in
	 * review: an overnight/multi-day event displayed only the start date).
	 *
	 * @param string $start_iso ISO 8601 start.
	 * @param string $end_iso   ISO 8601 end.
	 * @return string
	 */
	private static function human_range( string $start_iso, string $end_iso ): string {
		$format_date = get_option( 'date_format' );
		$format_time = get_option( 'time_format' );

		$format_date = is_string( $format_date ) ? $format_date : 'F j, Y';
		$format_time = is_string( $format_time ) ? $format_time : 'g:i a';

		if ( '' === $start_iso ) {
			return '';
		}

		try {
			$start = new \DateTimeImmutable( $start_iso );
			$end   = '' !== $end_iso ? new \DateTimeImmutable( $end_iso ) : null;
		} catch ( \Exception $e ) {
			return '';
		}

		$label = $start->format( $format_date );

		if ( $end instanceof \DateTimeImmutable && $end->format( 'Y-m-d' ) !== $start->format( 'Y-m-d' ) ) {
			// Different calendar days: both dates, each with its time.
			return $start->format( $format_date . ', ' . $format_time )
				. ' – ' . $end->format( $format_date . ', ' . $format_time );
		}

		if ( $end instanceof \DateTimeImmutable ) {
			$label .= ' · ' . $start->format( $format_time );
			$label .= '–' . $end->format( $format_time );
		}

		return $label;
	}

	/**
	 * Builds the live count line:
	 * - Capacity set: "10 / 12 going · 2 left" (plus "· N seats waitlisted" when > 0).
	 * - Capacity set & full: "12 / 12 going" (plus "· N seats waitlisted" when > 0).
	 * - Unlimited: "10 going" (plus "· N seats waitlisted" when > 0).
	 *
	 * @param int      $going    Going seat count.
	 * @param int      $waitlist Waitlist seat count.
	 * @param bool     $past     Past events with zero rows render no count line.
	 * @param int|null $capacity Event capacity, or null for unlimited.
	 * @return string
	 */
	private static function count_text( int $going, int $waitlist, bool $past = false, ?int $capacity = null ): string {
		if ( $past && $going < 1 && $waitlist < 1 ) {
			return '';
		}

		if ( $going < 1 && $waitlist < 1 ) {
			return __(
				'Be the first to RSVP.',
				'event-hub'
			);
		}

		$parts = array();

		if ( null !== $capacity ) {
			$parts[] = sprintf(
				/* translators: 1: booked seats, 2: total capacity. */
				__( '%1$s / %2$s going', 'event-hub' ),
				(string) number_format_i18n( $going ),
				(string) number_format_i18n( $capacity )
			);

			$remaining = max( 0, $capacity - $going );

			if ( $remaining > 0 && ! $past ) {
				$parts[] = sprintf(
					/* translators: %s: remaining seats. */
					__( '%s left', 'event-hub' ),
					(string) number_format_i18n( $remaining )
				);
			}
		} else {
			$parts[] = sprintf(
				/* translators: %s: booked seats. */
				__( '%s going', 'event-hub' ),
				(string) number_format_i18n( $going )
			);
		}

		if ( $waitlist > 0 ) {
			$parts[] = sprintf(
				/* translators: %s: number of waitlisted seats. */
				_n(
					'%s seat waitlisted',
					'%s seats waitlisted',
					$waitlist,
					'event-hub'
				),
				(string) number_format_i18n( $waitlist )
			);
		}

		return implode( ' · ', $parts );
	}

	/**
	 * Seeds the global Interactivity state once per request. Both the list
	 * block and the RSVP button call it: an all-past grid renders no RSVP
	 * buttons, and without this call the client filter would fetch an empty
	 * base URL (the /event-hub/v1 404 observed in testing). Merges are cheap —
	 * wp_interactivity_state() deep-merges repeated calls.
	 *
	 * @param WP_User $user Current user (from render_rsvp_button()'s fetch).
	 * @return void
	 */
	private static function seed_interactivity_state( WP_User $user ): void {
		wp_interactivity_state(
			'event-hub',
			array(
				'restUrl' => esc_url_raw( rest_url() ),
				'nonce'   => wp_create_nonce( 'wp_rest' ),
				'user'    => 0 !== $user->ID ? array(
					'name'  => $user->display_name,
					'email' => $user->user_email,
				) : null,
				'i18n'    => self::view_strings(),
			)
		);
	}

	/**
	 * Loads upcoming published events as summaries, start ASC, end >= now.
	 *
	 * The past filter runs in SQL (meta_query), not PHP: with many past
	 * events heading the start-ASC order, a PHP-only filter let them exhaust
	 * the limit and blank the list (stage-4 BUG 1 — "4 fetched, 0 future"
	 * with 180 upcoming events live). Events with no end meta stay included
	 * (conservative: never silently hide an event on missing data).
	 *
	 * 5.5 filters (all AND-combined with the upcoming window, all optional):
	 * - categories: slugs (existing param).
	 * - search: keyword over title/content/excerpt (WP_Query 's'); the query
	 *   matches ANY of them, which is what "search events" means.
	 * - month: YYYY-MM; events whose START falls in that month (same
	 *   window semantics as calendar_month_events()).
	 * - venue: digits = linked venue post ID (eh_venue_id); free text =
	 *   LIKE over the legacy eh_venue meta.
	 *
	 * The WP_Query argument construction itself lives in
	 * upcoming_query_args(); the REST list_events() reuses it so the block
	 * and the API can never disagree on what "upcoming" or a filter means
	 * (the stage-4 lesson: these paths DID drift once before).
	 *
	 * @param int                 $limit      Max events.
	 * @param array<int,string>   $categories Optional category slugs.
	 * @param array<string,mixed> $filters  Optional search/month/venue filters.
	 * @return array<int,array<string,mixed>>
	 */
	public static function upcoming_events( int $limit, array $categories = array(), array $filters = array() ): array {
		$query_args = self::upcoming_query_args( $limit, $categories, $filters );
		$query      = new \WP_Query( $query_args );
		$now        = time();
		$upcoming   = array();

		foreach ( $query->posts as $post ) {
			$summary = self::summary( $post );
			$end_ts  = self::iso_to_timestamp( (string) $summary['end'] );

			if ( null !== $end_ts && $end_ts < $now ) {
				continue;
			}

			if ( ! self::summary_in_month( $summary, isset( $filters['month'] ) ? (string) $filters['month'] : '' ) ) {
				continue;
			}

			$upcoming[] = $summary;
		}

		return $upcoming;
	}

	/**
	 * Total upcoming events matching the given filters, ignoring any display
	 * limit. Mirrors upcoming_events()' exact verdict (SQL superset plus the
	 * per-event end check) so "Showing X of Y" and the category pills agree
	 * with the list.
	 *
	 * @param array<int,string>   $categories Optional category slugs.
	 * @param array<string,mixed> $filters    Optional search/month/venue filters.
	 * @return int
	 */
	public static function upcoming_count( array $categories = array(), array $filters = array() ): int {
		$args = self::upcoming_query_args( 1, $categories, $filters );

		// Bypass the builder's per-page clamp: the total needs every match.
		$args['posts_per_page']         = -1;
		$args['fields']                 = 'ids';
		$args['update_post_term_cache'] = false;

		$query = new \WP_Query( $args );
		$now   = time();
		$month = isset( $filters['month'] ) ? (string) $filters['month'] : '';
		$count = 0;

		foreach ( $query->posts as $post_id ) {
			$end_ts = self::iso_to_timestamp( (string) get_post_meta( (int) $post_id, 'eh_end', true ) );

			// Same rule as upcoming_events(): only an explicit past end drops
			// the event; no end means it stays upcoming.
			if ( null !== $end_ts && $end_ts < $now ) {
				continue;
			}

			// The SQL month window is a widened superset; re-check exactly in
			// the event's own timezone (only when a month filter is active).
			if ( '' !== $month && ! self::summary_in_month( self::summary( (int) $post_id ), $month ) ) {
				continue;
			}

			++$count;
		}

		return $count;
	}

	/**
	 * Builds the WP_Query argument array shared by upcoming_events() and the
	 * REST list_events() (5.5): upcoming window (end >= now OR no end), an
	 * optional category tax_query, and the optional search / month / venue
	 * filters.
	 *
	 * The meta_query shape: the base window is a nested two-clause OR
	 * GROUP inside a top-level AND (WP_Query's default relation). The
	 * month/venue clauses append at TOP level so they AND against the
	 * window — appending under the OR relation would let a past event
	 * match a venue filter alone.
	 *
	 * Every value is sanitized here; callers pass raw request input.
	 *
	 * @param int                 $limit      Max events.
	 * @param array<int,string>   $categories Optional category slugs.
	 * @param array<string,mixed> $filters    Optional search/month/venue.
	 * @return array<string,mixed> WP_Query args.
	 */
	public static function upcoming_query_args( int $limit, array $categories = array(), array $filters = array() ): array {
		// SQL edge widened by one day on each side of "now" (per-event
		// timezone): stored wall clock is interpreted in each event's OWN
		// zone here, so a site-vs-event skew of up to ±14h could make the
		// tight SQL comparison wrongly EXCLUDE a still-running event (or
		// include a borderline one). The SQL pass is a superset; the exact
		// per-event verdict happens in PHP below (iso_to_timestamp against
		// the event-zone offset). One extra day bounds the skew with margin
		// for any legal UTC offset (max ±14h) plus DST.
		$superset_sql = gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS );

		$query_args = array(
			'post_type'      => 'eh_event',
			'post_status'    => 'publish',
			'posts_per_page' => max( 1, $limit ),
			'orderby'        => 'meta_value',
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- chronology sort on a bounded CPT.
			'meta_key'       => 'eh_start',
			'order'          => 'ASC',
			'no_found_rows'  => true,
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- the upcoming filter IS the feature.
			'meta_query'     => array(
				'relation' => 'AND',
				// Window group: end >= (now - 1 day) OR no end, in EVENT
				// zone (nested so later top-level clauses AND against the
				// whole group). The exact now-verdict re-filters in PHP.
				array(
					'relation' => 'OR',
					array(
						'key'     => 'eh_end',
						'value'   => $superset_sql,
						'compare' => '>=',
						'type'    => 'DATETIME',
					),
					array(
						'key'     => 'eh_end',
						'compare' => 'NOT EXISTS',
					),
				),
			),
		);

		$tax_query = array();

		if ( array() !== $categories ) {
			$tax_query[] = array(
				'taxonomy' => 'eh_event_category',
				'field'    => 'slug',
				'terms'    => $categories,
			);
		}

		$tags = isset( $filters['tags'] ) && is_array( $filters['tags'] )
			? array_values( array_filter( array_map( 'sanitize_title', $filters['tags'] ) ) )
			: array();

		if ( array() !== $tags ) {
			$tax_query[] = array(
				'taxonomy' => 'eh_event_tag',
				'field'    => 'slug',
				'terms'    => $tags,
			);
		}

		if ( array() !== $tax_query ) {
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- taxonomy filter is the feature.
			$query_args['tax_query'] = $tax_query;
		}

		$search = isset( $filters['search'] ) ? sanitize_text_field( (string) $filters['search'] ) : '';

		if ( '' !== $search ) {
			$query_args['s'] = $search;
		}

		$month = isset( $filters['month'] ) ? (string) $filters['month'] : '';

		if ( 1 === preg_match( '/^\d{4}-(0[1-9]|1[0-2])$/', $month ) ) {
			$window = self::month_window_sql( (int) substr( $month, 0, 4 ), (int) substr( $month, 5, 2 ) );

			$query_args['meta_query'][] = array(
				'key'     => 'eh_start',
				'value'   => $window,
				'compare' => 'BETWEEN',
				'type'    => 'DATETIME',
			);
		}

		$venue = isset( $filters['venue'] ) ? trim( (string) $filters['venue'] ) : '';

		if ( '' !== $venue ) {
			if ( ctype_digit( $venue ) ) {
				// Linked venue: eh_venue_id is the digits-only contract path.
				$query_args['meta_query'][] = array(
					'key'   => 'eh_venue_id',
					'value' => $venue,
				);
			} else {
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_compare -- free-text venue filter is the feature.
				$query_args['meta_query'][] = array(
					'key'     => 'eh_venue',
					'value'   => $venue,
					'compare' => 'LIKE',
				);
			}
		}

		$organizer_id = isset( $filters['organizer_id'] ) ? absint( $filters['organizer_id'] ) : 0;

		if ( $organizer_id > 0 ) {
			$query_args['meta_query'][] = array(
				'key'   => 'eh_organizer_id',
				'value' => (string) $organizer_id,
			);
		}

		return $query_args;
	}

	/**
	 * Exact per-event month membership for a summary (per-event timezone).
	 * The SQL month clause is a widened superset (month_window_sql), so the
	 * block and REST list re-check here: the summary's start ISO carries
	 * the event-zone offset, meaning format('Y-m') names the month the
	 * event's OWN zone would assign. An invalid/empty filter passes
	 * everything (the builder's regex gate rejects junk before SQL gets
	 * it, but this guard belongs to the exact pass). Public: the REST
	 * controller runs the same exact pass as the block (one definition).
	 *
	 * @param array<string,mixed> $summary Render_Blocks::summary() output.
	 * @param string              $month   'YYYY-MM' filter ('' = no filter).
	 * @return bool True when in month (or unfiltered).
	 */
	public static function summary_in_month( array $summary, string $month ): bool {
		if ( '' === $month || 1 !== preg_match( '/^\d{4}-(0[1-9]|1[0-2])$/', $month ) ) {
			return true;
		}

		try {
			$start_dt = new \DateTimeImmutable( (string) $summary['start'] );
		} catch ( \Exception $e ) {
			return false;
		}

		return $start_dt->format( 'Y-m' ) === $month;
	}

	/**
	 * Site-local [first 00:00:00, last 23:59:59] BETWEEN bounds for a month,
	 * WIDENED by a day on each side (per-event timezone superset pass),
	 * shared by calendar_month_events() (grid) and the 5.5 month filter —
	 * one definition of "which events start in month X" (now: one
	 * definition of the SQL SUPerset; exact membership lives in
	 * summary_in_month()).
	 *
	 * @param int $year  Year (4 digits).
	 * @param int $month Month 1-12.
	 * @return array{0:string,1:string} SQL datetime bounds.
	 */
	private static function month_window_sql( int $year, int $month ): array {
		$window_start = gmmktime( 0, 0, 0, $month, 1, $year );
		$window_end   = gmmktime( 0, 0, 0, 12 === $month ? 1 : $month + 1, 1, 12 === $month ? $year + 1 : $year );

		$format = 'Y-m-d H:i:s';
		$offset = (int) ( get_option( 'gmt_offset' ) * HOUR_IN_SECONDS );

		// Site-local wall clock of the month edges, WIDENED by one day on
		// each side (per-event timezone): stored wall clocks are interpreted
		// in each event's OWN zone, so a zone skew of up to ±14h could push
		// a genuinely-in-month event's stored string outside a tight
		// site-local BETWEEN. The SQL pass is a superset; exact month
		// membership is decided per event in PHP (the calendar buckets by
		// the event-zone day; the list month filter re-checks in PHP below).
		// The -1s still trims the widened next-month edge for BETWEEN.
		return array(
			gmdate( $format, $window_start + $offset - DAY_IN_SECONDS ),
			gmdate( $format, $window_end - 1 + $offset + DAY_IN_SECONDS ),
		);
	}

	/**
	 * Reads eh_start/eh_end meta as ISO 8601 (site timezone aware).
	 *
	 * @param int    $post_id  Post ID.
	 * @param string $meta_key Meta key (eh_start|eh_end).
	 * @return string
	 */
	private static function meta_iso( int $post_id, string $meta_key ): string {
		$raw = (string) get_post_meta( $post_id, $meta_key, true );

		if ( '' === trim( $raw ) ) {
			return '';
		}

		// Per-event timezone: interpret the wall clock in the EVENT's zone
		// (junk/absent zone = site zone), and emit offset-bearing ISO so
		// every downstream DateTimeImmutable consumer (cards, single view,
		// ICS, JSON-LD, dashboard, admin columns) becomes zone-correct for
		// free. Site-zone events carry the site offset — byte-identical to
		// the old behavior.
		return Event_Timezone::to_offset_iso( $raw, Event_Timezone::for_event( $post_id ) );
	}

	/**
	 * Reads the capacity meta with the REGEXP unsigned guard; missing/empty
	 * means unlimited (null).
	 *
	 * @param int $post_id Post ID.
	 * @return int|null
	 */
	private static function capacity( int $post_id ): ?int {
		$raw = (string) get_post_meta( $post_id, 'eh_capacity', true );

		return self::parse_capacity( $raw );
	}

	/**
	 * Parses an eh_capacity meta string into a capacity integer. The single
	 * source of truth for "what is a valid capacity", shared with
	 * Rsvp_Repository (SQL side uses the same [0-9]+ REGEXP contract).
	 *
	 * Contract (BUG 5): '' / missing = unlimited (null); a digit-only string
	 * = that number; anything else (junk, negative, "12abc") = unlimited
	 * with the admin list-table warning the operator instead (the meta is
	 * rejected at save-time by the registration schema; legacy junk keeps
	 * the historical unlimited meaning rather than silently re-meaning it).
	 *
	 * @param string $raw Raw meta value.
	 * @return int|null Capacity, or null for unlimited/invalid.
	 */
	public static function parse_capacity( string $raw ): ?int {
		if ( '' === trim( $raw ) || 1 !== preg_match( '/^[0-9]+$/', $raw ) ) {
			return null;
		}

		return (int) $raw;
	}

	/**
	 * Translated "X of Y spots filled" text shared by the bar's ARIA label
	 * and the single-event visible caption.
	 *
	 * @param array<string,mixed> $s Render_Blocks::summary() output.
	 * @return string
	 */
	private static function capacity_label( array $s ): string {
		$capacity = max( 0, (int) $s['capacity'] );
		$going    = max( 0, (int) $s['counts']['going'] );

		// Over-capacity legacy data (capacity reduced after publish): public
		// surfaces clamp to "N of N spots filled" so the wording can't claim
		// the impossible "45 of 40" (BUG 6/7). Admin surfaces (list table,
		// CSV export) keep the true counts.
		$going = min( $going, $capacity );

		/* translators: 1: number going, 2: total capacity. */
		return sprintf( __( '%1$s of %2$s spots filled', 'event-hub' ), (string) number_format_i18n( $going ), (string) number_format_i18n( $capacity ) );
	}

	/**
	 * Parses an ISO 8601 string to a Unix timestamp.
	 *
	 * @param string $value ISO value.
	 * @return int|null
	 */
	private static function iso_to_timestamp( string $value ): ?int {
		if ( '' === $value ) {
			return null;
		}

		try {
			return ( new \DateTimeImmutable( $value ) )->getTimestamp();
		} catch ( \Exception $e ) {
			return null;
		}
	}

	/**
	 * Every user-facing string the Interactivity view modules can display,
	 * pre-translated server-side (module builds cannot import the classic
	 * i18n package on WP 7.1.3). Keys are the msgids the JS helpers resolve.
	 *
	 * @return array<string,string>
	 */
	public static function view_strings(): array {
		return array(
			'Please enter your name.'                   => __( 'Please enter your name.', 'event-hub' ),
			'Please enter a valid email address.'       => __( 'Please enter a valid email address.', 'event-hub' ),
			"You're already registered."                => __( "You're already registered.", 'event-hub' ),
			'You are registered.'                       => __( 'You are registered.', 'event-hub' ),
			'You are on the waitlist.'                  => __( 'You are on the waitlist.', 'event-hub' ),
			'This event is full — join the waitlist.'   => __( 'This event is full — join the waitlist.', 'event-hub' ),
			/* translators: %d: number of remaining seats. */
			'Only %d seat remains — reduce your party size or join the waitlist.' => __( 'Only %d seat remains — reduce your party size or join the waitlist.', 'event-hub' ),
			/* translators: %d: number of remaining seats. */
			'Only %d seats remain — reduce your party size or join the waitlist.' => __( 'Only %d seats remain — reduce your party size or join the waitlist.', 'event-hub' ),
			'Not enough seats remain — reduce your party size or join the waitlist.' => __( 'Not enough seats remain — reduce your party size or join the waitlist.', 'event-hub' ),
			'This RSVP form has expired — please reload the page and try again.' => __( 'This RSVP form has expired — please reload the page and try again.', 'event-hub' ),
			'Too many attempts — try again in a few minutes.' => __( 'Too many attempts — try again in a few minutes.', 'event-hub' ),
			'This event has already taken place.'       => __( 'This event has already taken place.', 'event-hub' ),
			'Something went wrong — please try again.'  => __( 'Something went wrong — please try again.', 'event-hub' ),
			'Could not load events — please try again.' => __( 'Could not load events — please try again.', 'event-hub' ),
			/* translators: 1: booked seats, 2: total capacity. */
			'%1$s / %2$s going'                         => __( '%1$s / %2$s going', 'event-hub' ),
			/* translators: %s: remaining seats. */
			'%s left'                                   => __( '%s left', 'event-hub' ),
			/* translators: %s: booked seats. */
			'%s going'                                  => __( '%s going', 'event-hub' ),
			/* translators: %s: number of waitlisted seats. */
			'%s seat waitlisted'                        => __( '%s seat waitlisted', 'event-hub' ),
			/* translators: %s: number of waitlisted seats. */
			'%s seats waitlisted'                       => __( '%s seats waitlisted', 'event-hub' ),
			'Be the first to RSVP.'                     => __( 'Be the first to RSVP.', 'event-hub' ),
			/* translators: %s: number of attendees. */
			'%s person going'                           => __( '%s person going', 'event-hub' ),
			/* translators: %s: number of attendees. */
			'%s people going'                           => __( '%s people going', 'event-hub' ),
			/* translators: %s: number of events found. */
			'%s event found'                            => __( '%s event found', 'event-hub' ),
			/* translators: %s: number of events. */
			'%s events found'                           => __( '%s events found', 'event-hub' ),
			/* translators: 1: events shown, 2: total matching events. */
			'Showing %1$s of %2$s events'               => __( 'Showing %1$s of %2$s events', 'event-hub' ),
			'Open'                                      => __( 'Open', 'event-hub' ),
			'Closed'                                    => __( 'Closed', 'event-hub' ),
			'Cancelled'                                 => __( 'Cancelled', 'event-hub' ),
			'Postponed'                                 => __( 'Postponed', 'event-hub' ),
			'This event has been cancelled.'            => __( 'This event has been cancelled.', 'event-hub' ),
			'This event has been postponed — the new date will be announced.' => __( 'This event has been postponed — the new date will be announced.', 'event-hub' ),
			'Few spots left'                            => __( 'Few spots left', 'event-hub' ),
			'Waitlist'                                  => __( 'Waitlist', 'event-hub' ),
			'Sold out'                                  => __( 'Sold out', 'event-hub' ),
			'Past'                                      => __( 'Past', 'event-hub' ),
			'RSVPs are closed.'                         => __( 'RSVPs are closed.', 'event-hub' ),
			'RSVPs have not opened yet.'                => __( 'RSVPs have not opened yet.', 'event-hub' ),
			'Keep this link — it manages your booking.' => __( 'Keep this link — it manages your booking.', 'event-hub' ),
			'Copy link'                                 => __( 'Copy link', 'event-hub' ),
			'Copied!'                                   => __( 'Copied!', 'event-hub' ),
			'You can also cancel or rename from this link at any time.' => __( 'You can also cancel or rename from this link at any time.', 'event-hub' ),
			/* translators: 1: number going, 2: total capacity. */
			'%1$s of %2$s spots filled'                 => __( '%1$s of %2$s spots filled', 'event-hub' ),
		);
	}
}
