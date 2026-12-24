<?php
/**
 * Tests for UF-06 — QR code pass & check-in scanner (DB 1.8.0).
 *
 * Covers the opaque checkin_code column & unique key, distinctness from
 * manage_token, lazy backfill for legacy rows, pure-PHP QR SVG generator
 * structure, REST QR check-in endpoint (happy path, double-scan warning,
 * event scoping, manage_token rejection, waitlist rejection, auth 403),
 * and manage-page QR visibility (going only).
 *
 * @package event-hub
 */

declare( strict_types=1 );

namespace EventHub;

use WP_REST_Request;
use WP_UnitTestCase;

/**
 * QR check-in test case.
 */
class Qr_Checkin_Test extends WP_UnitTestCase {

	/**
	 * Event ID.
	 *
	 * @var int
	 */
	private int $event_id;

	/**
	 * Unique email tag.
	 *
	 * @var string
	 */
	private string $tag = '';

	/**
	 * Provisions schema and test event.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		Migrations::maybe_migrate();
		$this->tag      = wp_generate_password( 8, false, false );
		$this->event_id = self::factory()->post->create(
			array(
				'post_type'   => 'eh_event',
				'post_status' => 'publish',
				'post_title'  => 'QR Check-In Event',
			)
		);
		update_post_meta( $this->event_id, 'eh_start', '2099-09-01 18:00:00' );
		update_post_meta( $this->event_id, 'eh_end', '2099-09-01 20:00:00' );
	}

	/**
	 * Creates an RSVP row through the repository.
	 *
	 * @param string $slug   Unique local part.
	 * @param string $status going|waitlist.
	 * @return array<string,mixed>
	 */
	private function seed_rsvp( string $slug, string $status = 'going' ): array {
		$result = ( new Rsvp_Repository() )->create(
			'Attendee ' . $slug,
			$slug . '-' . $this->tag . '@example.org',
			$status,
			$this->event_id
		);
		self::assertNotWPError( $result );

		return $result;
	}

	/**
	 * Dispatches POST /event-hub/v1/events/{id}/check-in/qr.
	 *
	 * @param int    $event_id Event ID.
	 * @param string $code     Raw code payload.
	 * @return \WP_REST_Response
	 */
	private static function post_qr( int $event_id, string $code ): \WP_REST_Response {
		$req = new WP_REST_Request( 'POST', "/event-hub/v1/events/{$event_id}/check-in/qr" );
		$req->set_header( 'Content-Type', 'application/json' );
		$req->set_body( (string) wp_json_encode( array( 'code' => $code ) ) );

		return rest_get_server()->dispatch( $req );
	}

	/**
	 * DB 1.8.0 creates a nullable CHAR(24) checkin_code column with a unique
	 * index, minted on create() and distinct from manage_token.
	 */
	public function test_schema_and_code_minted_on_create(): void {
		global $wpdb;

		$table   = $wpdb->prefix . 'eh_rsvps';
		$col     = $wpdb->get_row( "SHOW COLUMNS FROM {$table} LIKE 'checkin_code'", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
		$indexes = $wpdb->get_results( "SHOW INDEX FROM {$table} WHERE Key_name = 'checkin_code'", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery

		self::assertIsArray( $col );
		self::assertStringContainsString( 'char(24)', strtolower( (string) $col['Type'] ) );
		self::assertNotEmpty( $indexes );

		$created = $this->seed_rsvp( 'mint' );
		$code    = (string) ( $created['rsvp']['checkin_code'] ?? '' );

		self::assertSame( 24, strlen( $code ) );
		self::assertTrue( ctype_xdigit( $code ) );
		self::assertNotSame( $created['manage_token'], $code );
	}

	/**
	 * Legacy rows with NULL checkin_code get a persisted code lazily via
	 * ensure_checkin_code().
	 */
	public function test_ensure_checkin_code_backfills_legacy_row(): void {
		global $wpdb;

		$created = $this->seed_rsvp( 'legacy' );
		$id      = (int) $created['rsvp']['id'];
		$table   = $wpdb->prefix . 'eh_rsvps';

		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET checkin_code = NULL WHERE id = %d", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery

		$repo  = new Rsvp_Repository();
		$first = $repo->ensure_checkin_code( $id );
		self::assertSame( 24, strlen( $first ) );
		self::assertTrue( ctype_xdigit( $first ) );

		// Idempotent: second call returns the same stored code.
		self::assertSame( $first, $repo->ensure_checkin_code( $id ) );
	}

	/**
	 * Qr_Generator produces valid 25×25 Version 2-M matrices and safe SVG XML,
	 * rejecting empty, over-long, and non-alphanumeric inputs.
	 */
	public function test_qr_generator_matrix_and_svg(): void {
		$matrix = Qr_Generator::encode_matrix( 'EH1:0123456789ABCDEF01234567' );
		self::assertIsArray( $matrix );
		self::assertCount( 25, $matrix );
		self::assertCount( 25, $matrix[0] );

		// Finder pattern corners and fixed dark module (8, 17).
		self::assertSame( 1, $matrix[0][0] );
		self::assertSame( 1, $matrix[3][3] );
		self::assertSame( 1, $matrix[0][24] );
		self::assertSame( 1, $matrix[24][0] );
		// Fixed dark module [17][8] stays 1 (not overwritten by format strip).
		self::assertSame( 1, $matrix[17][8] );

		// Primary & secondary ISO/IEC 18004 format strips must match each other
		// and decode to a valid Level-M (bits 14..13 == 00 after unmask 0x5412) value.
		$primary = 0;
		for ( $i = 0; $i <= 5; $i++ ) {
			$primary |= ( $matrix[ $i ][8] << $i );
		}
		$primary |= ( $matrix[7][8] << 6 ) | ( $matrix[8][8] << 7 ) | ( $matrix[8][7] << 8 );
		for ( $i = 9; $i < 15; $i++ ) {
			$primary |= ( $matrix[8][ 14 - $i ] << $i );
		}

		$secondary = 0;
		for ( $i = 0; $i < 8; $i++ ) {
			$secondary |= ( $matrix[8][ 24 - $i ] << $i );
		}
		for ( $i = 8; $i < 15; $i++ ) {
			$secondary |= ( $matrix[ 10 + $i ][8] << $i );
		}

		self::assertSame( $primary, $secondary, 'Primary and secondary format strips must agree' );
		$unmasked = $primary ^ 0x5412;
		self::assertSame( 0, ( $unmasked >> 13 ) & 0b11, 'Format EC level must be M (0b00)' );

		$svg = Qr_Generator::svg( 'EH1:0123456789ABCDEF01234567', 180 );
		self::assertStringStartsWith( '<svg ', $svg );
		self::assertStringContainsString( 'viewBox="0 0 33 33"', $svg );
		self::assertStringContainsString( 'width="180"', $svg );
		self::assertStringEndsWith( '</svg>', $svg );

		// Invalid payloads return empty string / null safely (Version 2-M max = 38).
		self::assertNotNull( Qr_Generator::encode_matrix( str_repeat( 'A', 1 ) ) );
		self::assertNotNull( Qr_Generator::encode_matrix( str_repeat( 'A', 37 ) ) );
		self::assertNotNull( Qr_Generator::encode_matrix( str_repeat( 'A', 38 ) ) );
		self::assertSame(
			Qr_Generator::encode_matrix( 'EH1:ABCDEF' ),
			Qr_Generator::encode_matrix( 'eh1:abcdef' )
		);
		self::assertSame( '', Qr_Generator::svg( '' ) );
		self::assertSame( '', Qr_Generator::svg( 'BAD~CHAR' ) );
		self::assertSame( '', Qr_Generator::svg( str_repeat( 'A', 39 ) ) );
		self::assertNull( Qr_Generator::encode_matrix( 'BAD~CHAR' ) );
	}

	/**
	 * GDPR erasure clears checkin_code so an erased attendee's saved QR
	 * screenshot can no longer check in.
	 */
	public function test_anonymize_row_clears_checkin_code(): void {
		$created = $this->seed_rsvp( 'gdpr' );
		$id      = (int) $created['rsvp']['id'];
		$code    = (string) $created['rsvp']['checkin_code'];
		$repo    = new Rsvp_Repository();

		self::assertNotNull( $repo->find_by_checkin_code( $code, $this->event_id ) );
		self::assertTrue( $repo->anonymize_row( $id ) );
		self::assertNull( $repo->find_by_checkin_code( $code, $this->event_id ) );
	}

	/**
	 * REST happy path + repeat scan warning + case-insensitive EH1 prefix.
	 */
	public function test_rest_qr_checkin_and_double_scan(): void {
		$created = $this->seed_rsvp( 'scan' );
		$code    = (string) $created['rsvp']['checkin_code'];

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$first = self::post_qr( $this->event_id, 'EH1:' . strtoupper( $code ) );
		self::assertSame( 200, $first->get_status() );
		self::assertTrue( $first->get_data()['checkedIn'] );
		self::assertFalse( $first->get_data()['alreadyCheckedIn'] );
		$stamp = $first->get_data()['rsvp']['checkedInAt'];
		self::assertNotEmpty( $stamp );

		// Second scan (raw lowercase code) reports alreadyCheckedIn and preserves timestamp.
		$second = self::post_qr( $this->event_id, $code );
		self::assertSame( 200, $second->get_status() );
		self::assertTrue( $second->get_data()['checkedIn'] );
		self::assertTrue( $second->get_data()['alreadyCheckedIn'] );
		self::assertSame( $stamp, $second->get_data()['rsvp']['checkedInAt'] );
	}

	/**
	 * Security & edge matrix: manage_token rejected 404, wrong event 404,
	 * waitlist rejected 409 eh_not_going, subscriber/anon rejected 403.
	 */
	public function test_rest_qr_error_matrix(): void {
		$going    = $this->seed_rsvp( 'ok' );
		$waitlist = $this->seed_rsvp( 'wait', 'waitlist' );
		$other    = self::factory()->post->create(
			array(
				'post_type'   => 'eh_event',
				'post_status' => 'publish',
			)
		);

		$going_code = (string) $going['rsvp']['checkin_code'];
		$wait_code  = (string) $waitlist['rsvp']['checkin_code'];
		$raw_token  = (string) $going['manage_token'];

		// Unauthenticated / subscriber -> 403.
		wp_set_current_user( 0 );
		self::assertSame( 403, self::post_qr( $this->event_id, $going_code )->get_status() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		self::assertSame( 403, self::post_qr( $this->event_id, $going_code )->get_status() );

		// Editor checks.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		// manage_token must NEVER work as a check-in code.
		self::assertSame( 404, self::post_qr( $this->event_id, $raw_token )->get_status() );

		// Wrong event scope -> 404.
		self::assertSame( 404, self::post_qr( $other, $going_code )->get_status() );

		// Blank code -> 400.
		self::assertSame( 400, self::post_qr( $this->event_id, '   ' )->get_status() );

		// Waitlisted guest -> 409 eh_not_going (never stamped).
		$wait_res = self::post_qr( $this->event_id, $wait_code );
		self::assertSame( 409, $wait_res->get_status() );
		self::assertSame( 'eh_not_going', $wait_res->get_data()['code'] );

		$wait_row = ( new Rsvp_Repository() )->get( (int) $waitlist['rsvp']['id'] );
		self::assertIsArray( $wait_row );
		self::assertNull( $wait_row['checked_in_at'] );

		// Unknown event -> 404 eh_event_not_found.
		$missing_event = self::post_qr( 99999999, $going_code );
		self::assertSame( 404, $missing_event->get_status() );
		self::assertSame( 'eh_event_not_found', $missing_event->get_data()['code'] );
	}

	/**
	 * Direct repository check_in_once() handles unknown IDs and repeat calls.
	 */
	public function test_repository_check_in_once_edge_cases(): void {
		$repo    = new Rsvp_Repository();
		$missing = $repo->check_in_once( 99999999 );
		self::assertIsArray( $missing );
		self::assertNull( $missing['row'] );
		self::assertFalse( $missing['already_checked_in'] );

		$created = $this->seed_rsvp( 'once' );
		$id      = (int) $created['rsvp']['id'];
		$first   = $repo->check_in_once( $id );
		self::assertIsArray( $first );
		self::assertIsArray( $first['row'] );
		self::assertFalse( $first['already_checked_in'] );

		$second = $repo->check_in_once( $id );
		self::assertIsArray( $second );
		self::assertIsArray( $second['row'] );
		self::assertTrue( $second['already_checked_in'] );
	}

	/**
	 * Manage-RSVP template renders the QR pass SVG only for going attendees,
	 * never for waitlisted attendees.
	 */
	public function test_manage_page_qr_pass_visibility(): void {
		$going    = $this->seed_rsvp( 'pass-ok', 'going' );
		$waitlist = $this->seed_rsvp( 'pass-wait', 'waitlist' );

		$event_hub_event        = get_post( $this->event_id );
		$event_hub_state        = 'valid';
		$event_hub_row          = $going['rsvp'];
		$event_hub_position     = 0;
		$event_hub_checkin_code = (string) $going['rsvp']['checkin_code'];
		$_GET['eh_manage']      = (string) $going['manage_token'];

		ob_start();
		include dirname( __DIR__, 3 ) . '/includes/templates/manage-rsvp.php';
		$going_html = (string) ob_get_clean();

		self::assertStringContainsString( 'eh-manage__qr', $going_html );
		self::assertStringContainsString( '<svg ', $going_html );
		self::assertStringContainsString( 'EH1:' . strtoupper( $event_hub_checkin_code ), $going_html );

		$event_hub_row          = $waitlist['rsvp'];
		$event_hub_position     = 1;
		$event_hub_checkin_code = '';
		$_GET['eh_manage']      = (string) $waitlist['manage_token'];

		ob_start();
		include dirname( __DIR__, 3 ) . '/includes/templates/manage-rsvp.php';
		$wait_html = (string) ob_get_clean();
		unset( $_GET['eh_manage'] );

		self::assertStringNotContainsString( 'eh-manage__qr', $wait_html );
		self::assertStringNotContainsString( 'EH1:', $wait_html );
	}
}
