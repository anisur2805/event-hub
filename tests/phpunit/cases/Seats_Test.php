<?php
/**
 * Tests for ROADMAP §2.3 — guests/seats per RSVP (DB 1.4.0).
 *
 * The roadmap flags this as the riskiest slice: capacity invariants get
 * fresh coverage BEFORE the predicate change is trusted. Covers the
 * SUM(guests) predicate (insert + promotion), counts() seat semantics, the
 * guests param contract (default, clamp, reject), serializers, CSV column,
 * and legacy-row default behavior.
 *
 * @package event-hub
 */

declare( strict_types=1 );

namespace EventHub;

use WP_UnitTestCase;

/**
 * Seats feature test case.
 */
class Seats_Test extends WP_UnitTestCase {

	/**
	 * Per-test unique email tag (DDL-safe cleanup, same pattern as
	 * Checkin_Test).
	 *
	 * @var string
	 */
	private string $email_tag = '';

	/**
	 * Event post ID.
	 *
	 * @var int
	 */
	private int $event_id;

	/**
	 * Creates the event. A pending 1.x migration may still be queued by the
	 * DDL test's committed downgrade; production parity: running the boot
	 * migration first mirrors a request through the plugin.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		Migrations::maybe_migrate();

		$this->email_tag = wp_generate_password( 8, false, false );
		$this->event_id  = self::factory()->post->create(
			array(
				'post_type'   => 'eh_event',
				'post_status' => 'publish',
			)
		);

		update_post_meta( $this->event_id, 'eh_start', '2099-05-01 18:00:00' );
		update_post_meta( $this->event_id, 'eh_end', '2099-05-01 20:00:00' );
	}

	/**
	 * Creates an RSVP directly through the repository.
	 *
	 * @param string $email  Distinct email local part.
	 * @param string $status Row status.
	 * @param int    $guests Seat count.
	 * @return array|WP_Error Create result.
	 */
	private function make_rsvp( string $email, string $status = 'going', int $guests = 1 ) {
		return ( new Rsvp_Repository() )->create(
			'Guest ' . $email,
			$email . '-' . $this->email_tag . '@example.org',
			$status,
			$this->event_id,
			$guests
		);
	}

	/*
	 * Capacity invariant: seats, not rows.
	 */

	/**
	 * Capacity 4: first two rows of 3+1 seats fill it; the third party
	 * (any size) cannot book going.
	 */
	public function test_capacity_counts_seats_not_rows(): void {
		update_post_meta( $this->event_id, 'eh_capacity', '4' );

		$first = $this->make_rsvp( 'alice', 'going', 3 );
		self::assertNotWPError( $first );

		$second = $this->make_rsvp( 'bob', 'going', 1 );
		self::assertNotWPError( $second );

		// Seats booked: 4/4. A third party must NOT get going (even 1 seat).
		$third = $this->make_rsvp( 'carol', 'going', 1 );
		self::assertWPError( $third );
		self::assertSame( 'eh_capacity_full', $third->get_error_code() );

		$counts = ( new Rsvp_Repository() )->counts( $this->event_id );
		self::assertSame( 4, $counts['going'], 'going counts SEATS, not rows' );
	}

	/**
	 * Exact-fit succeeds while going-seats + party <= capacity; once full,
	 * the next party is rejected with eh_capacity_full (409, remaining 0).
	 */
	public function test_predicate_admits_row_when_seats_below_capacity(): void {
		update_post_meta( $this->event_id, 'eh_capacity', '5' );

		$first = $this->make_rsvp( 'dana', 'going', 1 );
		self::assertNotWPError( $first );

		$party = $this->make_rsvp( 'erik', 'going', 4 );
		self::assertNotWPError( $party );

		$next = $this->make_rsvp( 'faythe', 'going', 1 );
		self::assertWPError( $next );
		self::assertSame( 'eh_capacity_full', $next->get_error_code() );
		$data = $next->get_error_data( 'eh_capacity_full' );
		self::assertSame( 409, $data['status'] );
		self::assertSame( 0, $data['remaining'] );
	}

	/**
	 * UF-01 strict guard: when 0 < remaining < requested, create() rejects
	 * with eh_insufficient_seats (409) without writing a row; a party that
	 * fits the remaining seats succeeds.
	 */
	public function test_rejects_oversized_party_when_partial_seats_remain(): void {
		update_post_meta( $this->event_id, 'eh_capacity', '5' );

		$first = $this->make_rsvp( 'alex', 'going', 3 );
		self::assertNotWPError( $first );

		// Remaining: 2. Requesting 3 must NOT overbook.
		$oversized = $this->make_rsvp( 'bree', 'going', 3 );
		self::assertWPError( $oversized );
		self::assertSame( 'eh_insufficient_seats', $oversized->get_error_code() );

		$data = $oversized->get_error_data( 'eh_insufficient_seats' );
		self::assertIsArray( $data );
		self::assertSame( 409, $data['status'] );
		self::assertSame( 2, $data['remaining'] );
		self::assertSame( 3, $data['requested'] );
		self::assertSame( 3, $data['counts']['going'] );
		self::assertArrayNotHasKey( 'checkedIn', $data['counts'], 'public 409 counts exclude checkedIn' );

		// Retrying the SAME email with exact fit (2 seats) succeeds — proves
		// the rejected oversized insert left no row behind.
		$exact = $this->make_rsvp( 'bree', 'going', 2 );
		self::assertNotWPError( $exact );

		$counts = ( new Rsvp_Repository() )->counts( $this->event_id );
		self::assertSame( 5, $counts['going'] );
	}

	/**
	 * Singular wording when exactly 1 seat remains and party requests > 1.
	 */
	public function test_insufficient_seats_singular_message_when_one_remains(): void {
		update_post_meta( $this->event_id, 'eh_capacity', '2' );
		self::assertNotWPError( $this->make_rsvp( 'solo', 'going', 1 ) );

		$blocked = $this->make_rsvp( 'pair', 'going', 2 );
		self::assertWPError( $blocked );
		self::assertSame( 'eh_insufficient_seats', $blocked->get_error_code() );
		self::assertStringContainsString( 'Only 1 seat remains', $blocked->get_error_message() );
	}

	/**
	 * Capacity '0' blocks every going party with eh_capacity_full while
	 * waitlist remains open.
	 */
	public function test_zero_capacity_blocks_any_going_party(): void {
		update_post_meta( $this->event_id, 'eh_capacity', '0' );

		$blocked = $this->make_rsvp( 'zero_going', 'going', 1 );
		self::assertWPError( $blocked );
		self::assertSame( 'eh_capacity_full', $blocked->get_error_code() );
		$data = $blocked->get_error_data( 'eh_capacity_full' );
		self::assertSame( 409, $data['status'] );
		self::assertSame( 0, $data['remaining'] );

		$wait = $this->make_rsvp( 'zero_wait', 'waitlist', 2 );
		self::assertNotWPError( $wait );
	}

	/**
	 * Waitlist rows bypass capacity at any party size.
	 */
	public function test_waitlist_bypasses_seat_capacity(): void {
		update_post_meta( $this->event_id, 'eh_capacity', '2' );

		$fill = $this->make_rsvp( 'gail', 'going', 2 );
		self::assertNotWPError( $fill );

		$wait = $this->make_rsvp( 'heath', 'waitlist', 5 );
		self::assertNotWPError( $wait );

		$counts = ( new Rsvp_Repository() )->counts( $this->event_id );
		self::assertSame( 2, $counts['going'] );
		self::assertSame( 5, $counts['waitlist'], 'waitlist counts SEATS too' );
	}

	/**
	 * Legacy rows carry guests = 1 by default and behave exactly as
	 * before: 3 rows on capacity 3 fill it, the 4th is blocked.
	 */
	public function test_legacy_row_default_guests_one(): void {
		update_post_meta( $this->event_id, 'eh_capacity', '3' );

		for ( $i = 0; $i < 3; $i++ ) {
			$created = $this->make_rsvp( 'legacy' . $i );
			self::assertNotWPError( $created );
		}

		$fourth = $this->make_rsvp( 'over' );
		self::assertWPError( $fourth );
		self::assertSame( 'eh_capacity_full', $fourth->get_error_code() );

		$row = ( new Rsvp_Repository() )->get( (int) $this->make_rsvp( 'probe', 'waitlist' )['rsvp']['id'] ?? 0 );
		self::assertNotNull( $row );
		self::assertSame( 1, $row['guests'] );
	}

	/*
	 * Promotion under seats.
	 */

	/**
	 * A waitlist row promotes only when going + waiter.guests <= capacity.
	 */
	public function test_promotion_guard_counts_seats(): void {
		update_post_meta( $this->event_id, 'eh_capacity', '4' );

		$fill_a = $this->make_rsvp( 'iris', 'going', 2 );
		self::assertNotWPError( $fill_a );
		$fill_b = $this->make_rsvp( 'june', 'going', 2 );
		self::assertNotWPError( $fill_b );

		$wait_small = $this->make_rsvp( 'karl', 'waitlist', 1 );
		self::assertNotWPError( $wait_small );

		// Delete one going party of 2: seats drop 4 -> 2, and 2 + 1 <= 4 so
		// the earliest waitlist row promotes.
		$repo = new Rsvp_Repository();
		$repo->delete_and_promote( (int) $fill_a['rsvp']['id'] );

		$promoted = $repo->get( (int) $wait_small['rsvp']['id'] );
		self::assertNotNull( $promoted );
		self::assertSame( 'going', $promoted['status'] );

		// Seats now: 2 (june) + 1 (karl) = 3 of 4.
		$counts = $repo->counts( $this->event_id );
		self::assertSame( 3, $counts['going'] );
	}

	/**
	 * UF-01 strict promotion guard + FIFO: when freed seats are fewer than
	 * the earliest waiter's party, neither the oversized waiter nor a later
	 * smaller waiter auto-promotes. Manual promote() reports
	 * eh_insufficient_seats for the oversized waiter and allows the smaller
	 * waiter if the organizer chooses.
	 */
	public function test_auto_promote_skips_overbooking_and_preserves_fifo(): void {
		update_post_meta( $this->event_id, 'eh_capacity', '4' );

		$fill_a = $this->make_rsvp( 'f_a', 'going', 2 );
		$fill_b = $this->make_rsvp( 'f_b', 'going', 2 );
		self::assertNotWPError( $fill_a );
		self::assertNotWPError( $fill_b );

		$wait_large = $this->make_rsvp( 'w_large', 'waitlist', 3 );
		$wait_small = $this->make_rsvp( 'w_small', 'waitlist', 1 );
		self::assertNotWPError( $wait_large );
		self::assertNotWPError( $wait_small );

		$repo   = new Rsvp_Repository();
		$result = $repo->delete_and_promote( (int) $fill_a['rsvp']['id'] );

		self::assertNotWPError( $result );
		self::assertNull( $result['promoted'], 'must not overbook or jump strict FIFO queue' );

		$counts = $repo->counts( $this->event_id );
		self::assertSame( 2, $counts['going'] );
		self::assertSame( 4, $counts['waitlist'] );

		// Manual promote on oversized waiter returns eh_insufficient_seats (409).
		$manual_large = $repo->promote( (int) $wait_large['rsvp']['id'] );
		self::assertWPError( $manual_large );
		self::assertSame( 'eh_insufficient_seats', $manual_large->get_error_code() );
		$data = $manual_large->get_error_data( 'eh_insufficient_seats' );
		self::assertSame( 409, $data['status'] );
		self::assertSame( 2, $data['remaining'] );
		self::assertSame( 3, $data['requested'] );

		// Organizer can still manually promote the smaller waiter that fits.
		$manual_small = $repo->promote( (int) $wait_small['rsvp']['id'] );
		self::assertNotWPError( $manual_small );
		self::assertSame( 'going', $manual_small['status'] );
		self::assertSame( 3, $repo->counts( $this->event_id )['going'] );
	}

	/**
	 * Deleting a going row frees seats and promotes the earliest waitlist
	 * row when its party fits; a second waitlist row stays put (promotion
	 * is one row per delete, unchanged §1.3 contract).
	 */
	public function test_waitlist_delete_promotes_within_seats(): void {
		update_post_meta( $this->event_id, 'eh_capacity', '4' );

		$fill = $this->make_rsvp( 'olga', 'going', 3 );
		self::assertNotWPError( $fill );

		$wait_a = $this->make_rsvp( 'paul', 'waitlist', 2 );
		self::assertNotWPError( $wait_a );
		$wait_b = $this->make_rsvp( 'quinn', 'waitlist', 1 );
		self::assertNotWPError( $wait_b );

		$repo = new Rsvp_Repository();

		// Free 3 seats: booked drops to 0; paul (2 seats, earliest) fits
		// (0 + 2 <= 4) and promotes.
		$repo->delete_and_promote( (int) $fill['rsvp']['id'] );

		$promoted = $repo->get( (int) $wait_a['rsvp']['id'] );
		self::assertNotNull( $promoted );
		self::assertSame( 'going', $promoted['status'] );

		$still = $repo->get( (int) $wait_b['rsvp']['id'] );
		self::assertNotNull( $still );
		// Seats now 0 + 2 = 2 <= 4: quinn's 1-seat party also fits...
		// but promotion promotes ONE row per delete (unchanged contract).
		self::assertSame( 'waitlist', $still['status'] );

		$counts = $repo->counts( $this->event_id );
		self::assertSame( 2, $counts['going'] );
		self::assertSame( 1, $counts['waitlist'] );
	}

	/*
	 * Param contract.
	 */

	/**
	 * Guests < 1 or > MAX_GUESTS rejects with eh_invalid_guests (400).
	 */
	public function test_rejects_guests_out_of_range(): void {
		$repo = new Rsvp_Repository();

		$zero = $repo->create( 'Zero', 'zero-' . $this->email_tag . '@example.org', 'going', $this->event_id, 0 );
		self::assertWPError( $zero );
		self::assertSame( 'eh_invalid_guests', $zero->get_error_code() );

		$huge = $repo->create( 'Huge', 'huge-' . $this->email_tag . '@example.org', 'going', $this->event_id, Rsvp_Repository::MAX_GUESTS + 1 );
		self::assertWPError( $huge );
		self::assertSame( 'eh_invalid_guests', $huge->get_error_code() );
	}

	/**
	 * REST: the guests param defaults to 1 when absent and is clamped
	 * into 1..MAX_GUESTS when present.
	 */
	public function test_rest_guests_default_and_clamp(): void {
		wp_set_current_user( 0 );

		$base = array(
			'eventId'   => $this->event_id,
			'status'    => 'going',
			'formToken' => Form_Guard::issue_token( $this->event_id, time() - 10 ),
		);

		$request = new \WP_REST_Request( 'POST', '/event-hub/v1/rsvp' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body(
			(string) wp_json_encode(
				array_merge(
					$base,
					array(
						'name'  => 'Default Daisy',
						'email' => 'daisy-' . $this->email_tag . '@example.org',
					)
				)
			)
		);
		$response = rest_get_server()->dispatch( $request );

		self::assertSame( 201, $response->get_status() );
		self::assertSame( 1, $response->get_data()['rsvp']['guests'] ?? 0 );

		// Clamped: 999 arrives, row stores MAX_GUESTS.
		$request2 = new \WP_REST_Request( 'POST', '/event-hub/v1/rsvp' );
		$request2->set_header( 'Content-Type', 'application/json' );
		$request2->set_body(
			(string) wp_json_encode(
				array_merge(
					$base,
					array(
						'name'   => 'Clamp Chloe',
						'email'  => 'chloe-' . $this->email_tag . '@example.org',
						'guests' => 999,
					)
				)
			)
		);
		$response2 = rest_get_server()->dispatch( $request2 );

		self::assertSame( 201, $response2->get_status() );
		self::assertSame( Rsvp_Repository::MAX_GUESTS, $response2->get_data()['rsvp']['guests'] ?? 0 );
	}

	/*
	 * counts() + capacity-full body.
	 */

	/**
	 * The eh_capacity_full error body carries seats-based counts and keeps
	 * HTTP status 409 intact.
	 */
	public function test_capacity_full_body_reports_seat_counts(): void {
		update_post_meta( $this->event_id, 'eh_capacity', '1' );

		$fill = $this->make_rsvp( 'ruth', 'going', 1 );
		self::assertNotWPError( $fill );

		$blocked = $this->make_rsvp( 'stan', 'going', 1 );
		self::assertWPError( $blocked );

		$data = $blocked->get_error_data( 'eh_capacity_full' );
		self::assertIsArray( $data );
		self::assertSame( 409, $data['status'] );
		self::assertSame( 1, $data['counts']['going'] );
		self::assertSame( 0, $data['remaining'] );
	}

	/**
	 * REST contract: both eh_insufficient_seats and eh_capacity_full return
	 * HTTP 409 with structured counts and remaining seat data (guards
	 * against the old WP_Error::add_data() status-clobber bug).
	 */
	public function test_rest_insufficient_seats_and_capacity_full_return_409(): void {
		update_post_meta( $this->event_id, 'eh_capacity', '5' );
		wp_set_current_user( 0 );

		$token = Form_Guard::issue_token( $this->event_id, time() - 10 );

		// Seed 3 going seats.
		$seed = $this->make_rsvp( 'rest_seed', 'going', 3 );
		self::assertNotWPError( $seed );

		// Request 3 more when only 2 remain -> 409 eh_insufficient_seats.
		$req1 = new \WP_REST_Request( 'POST', '/event-hub/v1/rsvp' );
		$req1->set_header( 'Content-Type', 'application/json' );
		$req1->set_body(
			(string) wp_json_encode(
				array(
					'eventId'   => $this->event_id,
					'name'      => 'Too Large',
					'email'     => 'large-' . $this->email_tag . '@example.org',
					'status'    => 'going',
					'guests'    => 3,
					'formToken' => $token,
				)
			)
		);
		$res1 = rest_get_server()->dispatch( $req1 );
		self::assertSame( 409, $res1->get_status() );
		self::assertSame( 'eh_insufficient_seats', $res1->get_data()['code'] );
		self::assertSame( 2, $res1->get_data()['data']['remaining'] );
		self::assertSame( 3, $res1->get_data()['data']['requested'] );
		self::assertSame( 3, $res1->get_data()['data']['counts']['going'] );

		// Fill remaining 2 seats.
		$fill = $this->make_rsvp( 'rest_fill', 'going', 2 );
		self::assertNotWPError( $fill );

		// Request 1 more when 0 remain -> 409 eh_capacity_full (not 500!).
		$req2 = new \WP_REST_Request( 'POST', '/event-hub/v1/rsvp' );
		$req2->set_header( 'Content-Type', 'application/json' );
		$req2->set_body(
			(string) wp_json_encode(
				array(
					'eventId'   => $this->event_id,
					'name'      => 'Full Latecomer',
					'email'     => 'full-' . $this->email_tag . '@example.org',
					'status'    => 'going',
					'guests'    => 1,
					'formToken' => $token,
				)
			)
		);
		$res2 = rest_get_server()->dispatch( $req2 );
		self::assertSame( 409, $res2->get_status() );
		self::assertSame( 'eh_capacity_full', $res2->get_data()['code'] );
		self::assertSame( 0, $res2->get_data()['data']['remaining'] );
		self::assertSame( 5, $res2->get_data()['data']['counts']['going'] );
	}

	/**
	 * Zero going rows: SUM over an empty set is NULL → COALESCE keeps 0;
	 * unlimited capacity admits any party.
	 */
	public function test_empty_event_unlimited_admits_party(): void {
		$party = $this->make_rsvp( 'vera', 'going', 6 );
		self::assertNotWPError( $party );

		$counts = ( new Rsvp_Repository() )->counts( $this->event_id );
		self::assertSame( 6, $counts['going'] );
	}

	/**
	 * REST endpoint clamps guests = 0 to 1 seat and normalizes negative
	 * integers via absint() before clamping to [1, 10].
	 */
	public function test_rest_guests_lower_bound_clamps_to_one(): void {
		wp_set_current_user( 0 );
		$token = Form_Guard::issue_token( $this->event_id, time() - 10 );

		foreach (
			array(
				array( 0, 1 ),
				array( -5, 5 ),
			) as $idx => list( $raw_guests, $expected_guests )
		) {
			$req = new \WP_REST_Request( 'POST', '/event-hub/v1/rsvp' );
			$req->set_header( 'Content-Type', 'application/json' );
			$req->set_body(
				(string) wp_json_encode(
					array(
						'eventId'   => $this->event_id,
						'name'      => 'Clamp Guest ' . $idx,
						'email'     => 'clamp-' . $idx . '-' . $this->email_tag . '@example.org',
						'status'    => 'going',
						'guests'    => $raw_guests,
						'formToken' => $token,
					)
				)
			);
			$res = rest_get_server()->dispatch( $req );
			self::assertSame( 201, $res->get_status() );
			self::assertSame( $expected_guests, $res->get_data()['rsvp']['guests'] );
		}
	}
}
