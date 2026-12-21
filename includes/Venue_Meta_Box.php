<?php
/**
 * Event Hub — venue details metabox (ROADMAP §5B, expanded in UF-02).
 *
 * @package event-hub
 */

declare( strict_types=1 );

namespace EventHub;

use WP_Post;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Organizer-facing metabox on the `eh_venue` edit screen for directions URL,
 * structured address fields, optional coordinates, phone, and website.
 */
final class Venue_Meta_Box {

	/**
	 * Registers hooks.
	 *
	 * @return void
	 */
	public function boot(): void {
		add_action( 'add_meta_boxes', array( $this, 'add' ) );
		add_action( 'save_post_eh_venue', array( $this, 'save' ), 10, 2 );
	}

	/**
	 * Adds the box on the venue edit screen.
	 *
	 * @return void
	 */
	public function add(): void {
		add_meta_box(
			'event-hub-venue-directions',
			__( 'Venue details & directions', 'event-hub' ),
			array( $this, 'render' ),
			'eh_venue',
			'normal',
			'high'
		);
	}

	/**
	 * Renders the venue meta inputs.
	 *
	 * @param WP_Post $post Current venue post.
	 * @return void
	 */
	public function render( WP_Post $post ): void {
		wp_nonce_field( 'event_hub_venue_directions', 'event_hub_venue_directions_nonce' );

		$post_id = (int) $post->ID;
		$get     = static fn ( string $key ): string => (string) get_post_meta( $post_id, $key, true );
		?>
		<table class="form-table" role="presentation">
			<tbody>
				<tr>
					<th scope="row"><label for="eh-venue-address"><?php esc_html_e( 'Street address', 'event-hub' ); ?></label></th>
					<td><input type="text" id="eh-venue-address" name="eh_venue_address" class="regular-text" value="<?php echo esc_attr( $get( 'eh_venue_address' ) ); ?>" /></td>
				</tr>
				<tr>
					<th scope="row"><label for="eh-venue-city"><?php esc_html_e( 'City', 'event-hub' ); ?></label></th>
					<td><input type="text" id="eh-venue-city" name="eh_venue_city" class="regular-text" value="<?php echo esc_attr( $get( 'eh_venue_city' ) ); ?>" /></td>
				</tr>
				<tr>
					<th scope="row"><label for="eh-venue-state"><?php esc_html_e( 'State / Region', 'event-hub' ); ?></label></th>
					<td><input type="text" id="eh-venue-state" name="eh_venue_state" class="regular-text" value="<?php echo esc_attr( $get( 'eh_venue_state' ) ); ?>" /></td>
				</tr>
				<tr>
					<th scope="row"><label for="eh-venue-postal-code"><?php esc_html_e( 'Postal code', 'event-hub' ); ?></label></th>
					<td><input type="text" id="eh-venue-postal-code" name="eh_venue_postal_code" class="regular-text" value="<?php echo esc_attr( $get( 'eh_venue_postal_code' ) ); ?>" /></td>
				</tr>
				<tr>
					<th scope="row"><label for="eh-venue-country"><?php esc_html_e( 'Country', 'event-hub' ); ?></label></th>
					<td><input type="text" id="eh-venue-country" name="eh_venue_country" class="regular-text" value="<?php echo esc_attr( $get( 'eh_venue_country' ) ); ?>" /></td>
				</tr>
				<tr>
					<th scope="row"><label for="eh-venue-lat"><?php esc_html_e( 'Latitude / Longitude', 'event-hub' ); ?></label></th>
					<td>
						<input type="text" id="eh-venue-lat" name="eh_venue_lat" class="small-text" value="<?php echo esc_attr( $get( 'eh_venue_lat' ) ); ?>" placeholder="23.8103" aria-label="<?php esc_attr_e( 'Latitude', 'event-hub' ); ?>" />
						<input type="text" id="eh-venue-lng" name="eh_venue_lng" class="small-text" value="<?php echo esc_attr( $get( 'eh_venue_lng' ) ); ?>" placeholder="90.4125" aria-label="<?php esc_attr_e( 'Longitude', 'event-hub' ); ?>" />
						<p class="description"><?php esc_html_e( 'Optional decimal coordinates (used for JSON-LD GeoCoordinates and future map views).', 'event-hub' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="eh-venue-phone"><?php esc_html_e( 'Phone', 'event-hub' ); ?></label></th>
					<td><input type="tel" id="eh-venue-phone" name="eh_venue_phone" class="regular-text" value="<?php echo esc_attr( $get( 'eh_venue_phone' ) ); ?>" /></td>
				</tr>
				<tr>
					<th scope="row"><label for="eh-venue-website"><?php esc_html_e( 'Website URL', 'event-hub' ); ?></label></th>
					<td><input type="url" id="eh-venue-website" name="eh_venue_website" class="large-text code" value="<?php echo esc_attr( $get( 'eh_venue_website' ) ); ?>" placeholder="https://venue.example.com" /></td>
				</tr>
				<tr>
					<th scope="row"><label for="event-hub-venue-directions-url"><?php esc_html_e( 'Directions URL', 'event-hub' ); ?></label></th>
					<td>
						<input
							type="url"
							id="event-hub-venue-directions-url"
							name="event_hub_venue_directions_url"
							class="large-text code"
							value="<?php echo esc_attr( $get( 'eh_venue_directions_url' ) ); ?>"
							placeholder="https://maps.example.com/directions"
						/>
						<p class="description">
							<?php esc_html_e( 'Absolute http(s) URL visitors follow for directions to this venue (a maps deep link, transit page or PDF map). Shown as a link on the event and venue pages whenever this venue is linked.', 'event-hub' ); ?>
						</p>
					</td>
				</tr>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Saves sanitized venue meta (nonce + capability + sanitize + write/delete).
	 * Preserves the directions URL POST field name for backwards compatibility.
	 *
	 * @param int     $post_id Venue post ID.
	 * @param WP_Post $post    Venue post (WP core signature).
	 * @return void
	 */
	public function save( int $post_id, WP_Post $post ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WP core save_post signature; the write keys on the ID.
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}

		$nonce = isset( $_POST['event_hub_venue_directions_nonce'] ) && is_scalar( $_POST['event_hub_venue_directions_nonce'] )
			? sanitize_text_field( wp_unslash( (string) $_POST['event_hub_venue_directions_nonce'] ) )
			: '';

		if ( '' === $nonce || ! wp_verify_nonce( $nonce, 'event_hub_venue_directions' ) ) {
			return;
		}

		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		// Only update fields present in POST so partial saves never wipe
		// sibling meta (e.g., saving only directions URL or a subset of fields).
		if ( array_key_exists( 'event_hub_venue_directions_url', $_POST ) && is_scalar( $_POST['event_hub_venue_directions_url'] ) ) {
			$raw_directions = wp_unslash( (string) $_POST['event_hub_venue_directions_url'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- esc_url_raw directly below.
			self::write_or_delete( $post_id, 'eh_venue_directions_url', esc_url_raw( trim( $raw_directions ), array( 'http', 'https' ) ) );
		}

		$text_fields = array(
			'eh_venue_address',
			'eh_venue_city',
			'eh_venue_state',
			'eh_venue_postal_code',
			'eh_venue_country',
			'eh_venue_phone',
		);

		foreach ( $text_fields as $key ) {
			if ( ! array_key_exists( $key, $_POST ) || ! is_scalar( $_POST[ $key ] ) ) {
				continue;
			}

			$value = sanitize_text_field( wp_unslash( (string) $_POST[ $key ] ) );
			self::write_or_delete( $post_id, $key, trim( $value ) );
		}

		if ( array_key_exists( 'eh_venue_website', $_POST ) && is_scalar( $_POST['eh_venue_website'] ) ) {
			$raw_site = wp_unslash( (string) $_POST['eh_venue_website'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- esc_url_raw directly below.
			self::write_or_delete( $post_id, 'eh_venue_website', esc_url_raw( trim( $raw_site ), array( 'http', 'https' ) ) );
		}

		if ( array_key_exists( 'eh_venue_lat', $_POST ) && is_scalar( $_POST['eh_venue_lat'] ) ) {
			$lat = trim( sanitize_text_field( wp_unslash( (string) $_POST['eh_venue_lat'] ) ) );
			if ( '' === $lat || Render_Blocks::is_valid_lat( $lat ) ) {
				self::write_or_delete( $post_id, 'eh_venue_lat', $lat );
			}
		}

		if ( array_key_exists( 'eh_venue_lng', $_POST ) && is_scalar( $_POST['eh_venue_lng'] ) ) {
			$lng = trim( sanitize_text_field( wp_unslash( (string) $_POST['eh_venue_lng'] ) ) );
			if ( '' === $lng || Render_Blocks::is_valid_lng( $lng ) ) {
				self::write_or_delete( $post_id, 'eh_venue_lng', $lng );
			}
		}
	}

	/**
	 * Updates meta when non-empty, deletes when empty.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $key     Meta key.
	 * @param string $value   Sanitized value.
	 * @return void
	 */
	private static function write_or_delete( int $post_id, string $key, string $value ): void {
		if ( '' === $value ) {
			delete_post_meta( $post_id, $key );

			return;
		}

		update_post_meta( $post_id, $key, $value );
	}
}
