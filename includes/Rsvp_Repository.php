<?php
/**
 * RSVP persistence: all {prefix}eh_rsvps SQL and the capacity-safe write path.
 *
 * @package event-hub
 */

declare( strict_types=1 );

namespace EventHub;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Repository for RSVP rows. No output escaping here (data layer only); every
 * query is prepared. Direct, cache-free SQL is the design: capacity correctness
 * requires a fresh read inside the write statement (docs/ARCHITECTURE.md
 * "Capacity-safe write"), so the uncached-direct-query warnings are accepted.
 *
 * @phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery
 * @phpcs:disable WordPress.DB.DirectDatabaseQuery.NoCaching
 */
final class Rsvp_Repository {

	/**
	 * Maximum seats one RSVP row may reserve (ROADMAP §2.3). Shared by the
	 * repository guard, the REST arg schema, and the front-end seat picker.
	 *
	 * @var int
	 */
	public const MAX_GUESTS = 10;

	/**
	 * Storage cap of the optional attendee phone value (DB 1.7.0 — the column
	 * is VARCHAR(32)). Shared by the repository guard and the REST schema.
	 *
	 * @var int
	 */
	public const MAX_PHONE = 32;

	/**
	 * Storage cap of the optional attendee note value (DB 1.7.0 — the column
	 * is VARCHAR(500)). Shared by the repository guard and the REST schema.
	 *
	 * @var int
	 */
	public const MAX_NOTE = 500;

	/**
	 * Shortest digit string a phone check-in search accepts (§5B): a 3-digit
	 * fragment would match half the attendee list; below this the lookup
	 * refuses and reports not-found.
	 *
	 * @var int
	 */
	public const MIN_PHONE_DIGITS = 7;

	/**
	 * Full table name, resolved lazily from $wpdb.
	 *
	 * @return string
	 */
	private function table(): string {
		global $wpdb;

		return $wpdb->prefix . 'eh_rsvps';
	}

	/**
	 * Creates an RSVP using the capacity-safe INSERT ... SELECT guarded by an
	 * advisory lock (docs/ARCHITECTURE.md "Capacity-safe write", #14).
	 *
	 * Also mints this row's manage token (DECISIONS #39): 32 random bytes
	 * hashed with SHA-256 for storage; the raw token is returned once so the
	 * caller can put it in the confirmation email — it is never persisted in
	 * plaintext and cannot be recovered from the DB.
	 *
	 * @param string $name     Sanitized attendee name.
	 * @param string $email    Sanitized, validated email address.
	 * @param string $status   Either 'going' or 'waitlist'.
	 * @param int    $event_id Event post ID.
	 * @param int    $guests   Seats this row reserves (1..MAX_GUESTS, ROADMAP §2.3).
	 * @param string $phone    Optional sanitized attendee phone (DB 1.7.0; ''
	 *                         = none; rejected past MAX_PHONE so MySQL never
	 *                         truncates while the API answers 201 — the BUG 4
	 *                         rule).
	 * @param string $note     Optional sanitized attendee note (DB 1.7.0; ''
	 *                         = none; rejected past MAX_NOTE, same rule).
	 * @return array{rsvp:array<string,mixed>,counts:array{going:int,waitlist:int},manage_token:string}|WP_Error
	 */
	public function create( string $name, string $email, string $status, int $event_id, int $guests = 1, string $phone = '', string $note = '' ) {
		global $wpdb;

		if ( 'waitlist' !== $status && 'going' !== $status ) {
			return new WP_Error( 'eh_invalid_status', __( 'Status must be either going or waitlist.', 'event-hub' ), array( 'status' => 400 ) );
		}

		if ( $guests < 1 || $guests > self::MAX_GUESTS ) {
			return new WP_Error( 'eh_invalid_guests', __( 'Guests must be between 1 and 10.', 'event-hub' ), array( 'status' => 400 ) );
		}

		// VARCHAR(191) storage cap: a longer address would be truncated
		// silently by MySQL while the API still answered 201 (stage-4 BUG 4 —
		// a 212-char address persisted as 191 bytes). Reject past 190 before
		// the INSERT so no data is corrupted.
		if ( strlen( $email ) > 190 ) {
			return new WP_Error( 'eh_invalid_email', __( 'Please provide a valid email address.', 'event-hub' ), array( 'status' => 400 ) );
		}

		// DB 1.7.0 storage caps, same BUG 4 rule as the email cap above:
		// reject before the INSERT rather than let MySQL truncate silently.
		if ( strlen( $phone ) > self::MAX_PHONE ) {
			return new WP_Error( 'eh_invalid_phone', __( 'Please provide a shorter phone number.', 'event-hub' ), array( 'status' => 400 ) );
		}

		if ( strlen( $note ) > self::MAX_NOTE ) {
			return new WP_Error( 'eh_invalid_note', __( 'Please provide a shorter note.', 'event-hub' ), array( 'status' => 400 ) );
		}

		$event = get_post( $event_id );

		if ( ! $event instanceof \WP_Post || 'eh_event' !== $event->post_type || 'publish' !== $event->post_status ) {
			return new WP_Error( 'eh_event_not_found', __( 'No such published event.', 'event-hub' ), array( 'status' => 404 ) );
		}

		// Cancelled events (5.3) take no more RSVPs. Postponed stays open —
		// people may still join for the new date; the pill and the inert
		// front-end branch are what keep the surface honest.
		if ( Event_Status::blocked( $event_id ) ) {
			return new WP_Error( 'eh_event_cancelled', __( 'This event has been cancelled.', 'event-hub' ), array( 'status' => 409 ) );
		}

		$end_gmt = $this->post_meta_gmt( $event_id, 'eh_end' );

		// Unknown end date is treated as not-passed (conservative: never block a
		// valid RSVP on missing data; phase 5 data audit owns content hygiene).
		if ( null !== $end_gmt && $end_gmt < time() ) {
			return new WP_Error( 'eh_event_passed', __( 'This event has already ended.', 'event-hub' ), array( 'status' => 409 ) );
		}

		// RSVP window cutoffs (ROADMAP 2.4): close-hours gates the whole
		// surface (going + waitlist — a registration window that stayed open
		// for the waitlist alone would surprise organizers), open-hours
		// gates everything until the window starts. Missing-data verdicts
		// report open, so a missing clock never blocks (same rule as above).
		$cutoffs = $this->rsvp_cutoffs( $event_id );

		if ( $cutoffs['closed'] ) {
			return new WP_Error( 'eh_rsvp_closed', __( 'RSVPs for this event are closed.', 'event-hub' ), array( 'status' => 409 ) );
		}

		if ( $cutoffs['not_open'] ) {
			return new WP_Error( 'eh_rsvp_not_open', __( 'RSVPs for this event have not opened yet.', 'event-hub' ), array( 'status' => 409 ) );
		}

		$lock = 'eh_rsvp_' . $event_id;

		$acquired = $wpdb->get_var(
			$wpdb->prepare( 'SELECT GET_LOCK( %s, 2 )', $lock )
		);

		if ( '1' !== (string) $acquired ) {
			return new WP_Error( 'eh_busy', __( 'The event is busy processing another RSVP. Please retry.', 'event-hub' ), array( 'status' => 409 ) );
		}

		/*
		 * Existing-registration check (inside the lock): maps the common case
		 * to the contract error `eh_duplicate` regardless of requested status
		 * or remaining capacity. The UNIQUE(event_id,email) key below remains
		 * the authoritative race guard — a concurrent duplicate that slips
		 * past this read still fails inside the INSERT and maps to the same
		 * error code.
		 */
		$existing = $this->find_existing( $event_id, $email );

		if ( null !== $existing ) {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $lock ) );

			return new WP_Error( 'eh_duplicate', __( 'This email address is already registered for the event.', 'event-hub' ), array( 'status' => 409 ) );
		}

		$table = $this->table();

		/*
		 * Single atomic statement: capacity is re-checked inside the INSERT's
		 * WHERE clause, so there is no check-then-insert gap. Waitlist rows
		 * bypass capacity. Missing/empty capacity meta => unlimited. The
		 * subquery on postmeta re-checks capacity inside the statement and
		 * never returns NULL (SUM over zero rows is NULL → COALESCE to 0), so
		 * `going` rows insert only when booked SEATS + this row's guests stay
		 * within capacity (UF-01, superseding DECISIONS #41's overbook tradeoff).
		 */
		// The manage-token hash and check-in code are server-generated
		// (random_bytes), never derived from each other: checkin_code grants
		// organizer check-in lookup only, never booking cancellation (UF-06).
		$raw_token    = bin2hex( random_bytes( 32 ) );
		$token_hash   = hash( 'sha256', $raw_token );
		$checkin_code = bin2hex( random_bytes( 12 ) );

		// Assemble the statement first; phpcs:ignore below sits on the query
		// line that holds the $table variable (value from $wpdb->prefix, never
		// user input). All values remain placeholders.
		$insert_query = 'INSERT INTO ' . $table . " (event_id, name, email, status, guests, created_at, manage_token, checkin_code, phone, attendee_note)
			SELECT %d, %s, %s, %s, %d, %s, %s, %s, NULLIF( %s, '' ), NULLIF( %s, '' ) FROM DUAL
			WHERE %s = 'waitlist'
			   OR ( (SELECT COALESCE( SUM( guests ), 0 ) FROM " . $table . " WHERE event_id = %d AND status = 'going') + %d
			        <= COALESCE( (SELECT CAST(m.meta_value AS UNSIGNED) FROM {$wpdb->postmeta} m
			                     WHERE m.post_id = %d AND m.meta_key = 'eh_capacity'
			                       AND m.meta_value REGEXP '^[0-9]+$'), 999999999 ) )"; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $table derives from $wpdb->prefix.

		$insert_sql = $wpdb->prepare(
			$insert_query, // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- assembled above; values are placeholders.
			$event_id,
			$name,
			$email,
			$status,
			$guests,
			current_time( 'mysql' ),
			$token_hash,
			$checkin_code,
			$phone,
			$note,
			$status,
			$event_id,
			$guests,
			$event_id
		);

		$suppress       = $wpdb->suppress_errors( true );
		$capacity_error = null;
		$inserted       = false;
		$db_error       = '';

		try {
			$inserted = $wpdb->query( $insert_sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared above.
			$db_error = $wpdb->last_error;

			if ( false === $inserted || 0 === $inserted ) {
				// MySQL reports the UNIQUE violation as "Duplicate entry ... for
				// key ..." (SQLSTATE 23000 / error 1062); the message text is the
				// reliable discriminator since wpdb does not expose errno.
				$is_duplicate = false !== stripos( $db_error, 'duplicate entry' )
					|| false !== stripos( $db_error, 'uniq_event_email' );

				if ( $is_duplicate ) {
					$capacity_error = new WP_Error( 'eh_duplicate', __( 'This email address is already registered for the event.', 'event-hub' ), array( 'status' => 409 ) );
				} elseif ( false === $inserted && '' !== $db_error ) {
					$capacity_error = new WP_Error(
						'eh_db_error',
						__( 'The RSVP could not be saved due to a database error.', 'event-hub' ),
						array( 'status' => 500 )
					);
				} else {
					// Compute capacity_error INSIDE the lock so a concurrent
					// cancellation cannot produce a contradictory remaining count.
					$capacity_error = $this->capacity_error( $event_id, $guests );
				}
			}
		} finally {
			$wpdb->suppress_errors( $suppress );
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $lock ) );
		}

		if ( null !== $capacity_error ) {
			return $capacity_error;
		}

		$row = $this->get( (int) $wpdb->insert_id );

		if ( null === $row ) {
			return new WP_Error( 'eh_busy', __( 'The RSVP could not be read back after insert.', 'event-hub' ), array( 'status' => 409 ) );
		}

		return array(
			'rsvp'         => $row,
			'counts'       => $this->counts( $event_id ),
			'manage_token' => $raw_token,
		);
	}

	/**
	 * Counts booked SEATS per status for an event, plus how many of the going
	 * rows are checked in (ROADMAP §2.2). going/waitlist are SUM(guests)
	 * totals since DB 1.4.0 — capacity math is seat-based (§2.3); every
	 * legacy row carries guests = 1, and checkedIn stays a row count (a
	 * party checks in as it arrives, the stamp is per row).
	 *
	 * @param int $event_id Event post ID.
	 * @return array{going:int,waitlist:int,checkedIn:int}
	 */
	public function counts( int $event_id ): array {
		global $wpdb;

		$table = $this->table();

		$query = "SELECT status, COALESCE( SUM( guests ), 0 ) AS total, SUM( CASE WHEN checked_in_at IS NOT NULL THEN 1 ELSE 0 END ) AS checked
			FROM {$table} WHERE event_id = %d GROUP BY status";

		$rows = $wpdb->get_results(
			$wpdb->prepare( $query, $event_id ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $table from $wpdb->prefix.
			ARRAY_A
		);

		$counts = array(
			'going'     => 0,
			'waitlist'  => 0,
			'checkedIn' => 0,
		);

		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				$status = (string) ( $row['status'] ?? '' );

				// Checked rows are counted per status group and summed —
				// one query serves all three keys (archive cards call this
				// per card, so the saved round-trip compounds).
				$counts['checkedIn'] += (int) ( $row['checked'] ?? 0 );

				if ( isset( $counts[ $status ] ) ) {
					$counts[ $status ] = (int) $row['total'];
				}
			}
		}

		return $counts;
	}

	/**
	 * Paginated RSVP listing for one event.
	 *
	 * @param int    $event_id Event post ID.
	 * @param int    $per_page Rows per page.
	 * @param int    $offset   Row offset.
	 * @param string $status   Optional status filter ('going'|'waitlist').
	 * @return array{rsvps:array<int,array<string,mixed>>,total:int}
	 */
	public function list( int $event_id, int $per_page, int $offset, string $status = '' ): array {
		global $wpdb;

		$table = $this->table();

		$where  = 'event_id = %d';
		$params = array( $event_id );

		if ( 'going' === $status || 'waitlist' === $status ) {
			$where   .= ' AND status = %s';
			$params[] = $status;
		}

		$count_query = "SELECT COUNT(*) FROM {$table} WHERE {$where}";

		$total = (int) $wpdb->get_var(
			$wpdb->prepare( $count_query, ...$params ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $table from $wpdb->prefix; $where built from fixed fragments.
		);

		$list_params   = $params;
		$list_params[] = max( 1, $per_page ); // LIMIT placeholder comes first.
		$list_params[] = max( 0, $offset );   // OFFSET placeholder comes second.

		$list_query = "SELECT * FROM {$table} WHERE {$where} ORDER BY created_at ASC, id ASC LIMIT %d OFFSET %d";

		$rows = $wpdb->get_results(
			$wpdb->prepare( $list_query, ...$list_params ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $table from $wpdb->prefix; $where built from fixed fragments.
			ARRAY_A
		);

		return array(
			'rsvps' => is_array( $rows ) ? array_map( array( $this, 'normalize_row' ), $rows ) : array(),
			'total' => $total,
		);
	}

	/**
	 * Most recent RSVP rows across ALL events, newest first (ROADMAP §3.1
	 * dashboard surfaces). Rows keep the full internal shape — including the
	 * email — so callers must be admin-context (both dashboard consumers are
	 * capability-gated; the public serializers never call this).
	 *
	 * @param int $limit Maximum rows (minimum 1).
	 * @return array<int,array<string,mixed>>
	 */
	public function recent( int $limit = 10 ): array {
		global $wpdb;

		$table = $this->table();

		// id DESC is the tiebreak for rows created within the same second.
		$query = "SELECT * FROM {$table} ORDER BY created_at DESC, id DESC LIMIT %d";

		$rows = $wpdb->get_results(
			$wpdb->prepare( $query, max( 1, $limit ) ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $table from $wpdb->prefix.
			ARRAY_A
		);

		return is_array( $rows ) ? array_map( array( $this, 'normalize_row' ), $rows ) : array();
	}

	/**
	 * Deletes an RSVP row and, once a going seat is free, promotes the
	 * earliest waitlist row (docs/ROADMAP.md §1.3). Delete and promotion share
	 * the advisory lock that serializes all same-event writes (#14) and the
	 * promotion keeps the write single-statement: its WHERE clause re-counts
	 * `going` against the current eh_capacity meta, so a capacity lowered
	 * below the existing going count blocks the flip exactly like create()'s
	 * INSERT guard.
	 *
	 * Fires `event_hub_rsvp_promoted` (promoted row, event ID) after the lock
	 * releases, so listeners may email or log without holding the event lock.
	 * Failed writes surface as WP_Error `eh_db_error` (500) instead of
	 * silently reporting success.
	 *
	 * @param int $id RSVP row ID.
	 * @return array{deleted:array<string,mixed>|null,promoted:array<string,mixed>|null}|WP_Error
	 *               `deleted === null` means no row with that ID; nothing ran.
	 */
	public function delete_and_promote( int $id ) {
		global $wpdb;

		$previous = $this->get( $id );

		if ( null === $previous ) {
			return array(
				'deleted'  => null,
				'promoted' => null,
			);
		}

		$event_id = (int) $previous['event_id'];
		$lock     = 'eh_rsvp_' . $event_id;
		$table    = $this->table();

		$acquired = $wpdb->get_var(
			$wpdb->prepare( 'SELECT GET_LOCK( %s, 2 )', $lock )
		);

		if ( '1' !== (string) $acquired ) {
			return new WP_Error( 'eh_busy', __( 'The event is busy processing another RSVP. Please retry.', 'event-hub' ), array( 'status' => 409 ) );
		}

		$result = array(
			'deleted'  => null,
			'promoted' => null,
		);

		$suppress = $wpdb->suppress_errors( true );

		try {
			// Re-read inside the lock: a concurrent delete may have removed
			// the row between the pre-check and lock acquisition.
			$previous = $this->get( $id );

			if ( null === $previous ) {
				return $result;
			}

			$delete_query = "DELETE FROM {$table} WHERE id = %d";

			$deleted_rows = (int) $wpdb->query(
				$wpdb->prepare( $delete_query, $id ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $table from $wpdb->prefix.
			);

			// A failed DELETE (disk full, lock wait, corruption) must not masquerade
			// as success: the admin would see a deleted row that is still there.
			$delete_error = $wpdb->last_error;

			if ( $deleted_rows < 1 && '' !== $delete_error ) {
				return new WP_Error(
					'eh_db_error',
					__( 'The RSVP could not be deleted due to a database error.', 'event-hub' ),
					array( 'status' => 500 )
				);
			}

			$result['deleted'] = $previous;

			// Pick the earliest waitlist row (FIFO, id tiebreak) and flip it
			// in one guarded UPDATE (the shared guarded_promote helper):
			// the capacity subquery is evaluated while the delete above
			// already freed the seat.
			$pick_query = "SELECT id FROM {$table} WHERE event_id = %d AND status = 'waitlist' ORDER BY created_at ASC, id ASC LIMIT 1";

			$pick_id = absint(
				(string) $wpdb->get_var(
					$wpdb->prepare( $pick_query, $event_id ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $table from $wpdb->prefix.
				)
			);

			if ( $pick_id > 0 ) {
				$outcome = $this->guarded_promote( $pick_id, $event_id );

				// The shared flip saw a statement failure — same surfacing
				// as the DELETE branch above (never masquerade as success).
				if ( $outcome['db_error'] ) {
					return new WP_Error(
						'eh_db_error',
						__( 'The waitlist promotion failed due to a database error.', 'event-hub' ),
						array( 'status' => 500 )
					);
				}

				$result['promoted'] = $outcome['row'];
			}
		} finally {
			$wpdb->suppress_errors( $suppress );
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $lock ) );
		}

		if ( null !== $result['promoted'] ) {
			/**
			 * A waitlisted attendee was promoted to going after a deletion.
			 *
			 * @param array<string,mixed> $promoted Promoted RSVP row.
			 * @param int                 $event_id Event post ID.
			 */
			do_action( 'event_hub_rsvp_promoted', $result['promoted'], $event_id );
		}

		/*
		 * Post-try, a row was provably deleted: every path that removes
		 * nothing returns earlier (pre-lock no-row, in-lock concurrent
		 * delete, DB errors). The WP_Error paths also return before here,
		 * so a committed-but-errored delete (promotion failure) reports its
		 * error without claiming a clean cancellation (#34 asymmetry).
		 *
		 * An RSVP row was removed from an event (attendee cancel via the
		 * manage page, or an admin delete). Fired after RELEASE_LOCK —
		 * listeners may email/log freely.
		 *
		 * @param array<string,mixed> $deleted  The removed RSVP row.
		 * @param int                 $event_id Event post ID.
		 */
		do_action( 'event_hub_rsvp_cancelled', $result['deleted'], $event_id );

		return $result;
	}

	/**
	 * Manual waitlist promotion (ROADMAP 5.7): flips ONE designated waitlist
	 * row to going while seats remain, bypassing FIFO order — the organizer's
	 * "let this person in" verb (a party moved up, an off-list guest). The
	 * flip itself stays the SAME guarded single-statement UPDATE as the
	 * automatic path (seats-before-flip against live eh_capacity inside the
	 * statement's WHERE, under the same per-event advisory lock), so both
	 * paths share one capacity contract and cannot race each other.
	 *
	 * Fires `event_hub_rsvp_promoted` (promoted row, event ID) after the lock
	 * releases — the 5A.2 promotion notice flows to the attendee untouched,
	 * exactly as for automatic promotions.
	 *
	 * @param int $id RSVP row ID (must be a waitlist row).
	 * @return array<string,mixed>|WP_Error The re-read promoted row, or:
	 *               eh_not_found 404 (unknown / already-gone row),
	 *               eh_not_waitlist 409 (row is going — nothing to promote),
	 *               eh_event_cancelled 409 (cancelled events promote no one),
	 *               eh_capacity_full 409 (guard blocked: no free seat),
	 *               eh_insufficient_seats 409 (some seats free, fewer than party size),
	 *               eh_busy 409 (lock contention), eh_db_error 500.
	 */
	public function promote( int $id ) {
		global $wpdb;

		$previous = $this->get( $id );

		if ( null === $previous ) {
			return new WP_Error( 'eh_not_found', __( 'No RSVP found.', 'event-hub' ), array( 'status' => 404 ) );
		}

		if ( 'waitlist' !== ( $previous['status'] ?? '' ) ) {
			return new WP_Error( 'eh_not_waitlist', __( 'Only waitlisted RSVPs can be promoted.', 'event-hub' ), array( 'status' => 409 ) );
		}

		$event_id = (int) $previous['event_id'];

		// A cancelled event takes no new going rows (parity with create()):
		// the surface stays honest about what attending means. Postponed
		// stays allowed — parties carry over to the new date.
		if ( Event_Status::blocked( $event_id ) ) {
			return new WP_Error( 'eh_event_cancelled', __( 'This event has been cancelled.', 'event-hub' ), array( 'status' => 409 ) );
		}

		$lock = 'eh_rsvp_' . $event_id;

		$acquired = $wpdb->get_var(
			$wpdb->prepare( 'SELECT GET_LOCK( %s, 2 )', $lock )
		);

		if ( '1' !== (string) $acquired ) {
			return new WP_Error( 'eh_busy', __( 'The event is busy processing another RSVP. Please retry.', 'event-hub' ), array( 'status' => 409 ) );
		}

		$suppress = $wpdb->suppress_errors( true );

		try {
			// Re-read inside the lock: the row may have been deleted or
			// promoted outright between the pre-check and lock acquisition.
			$fresh = $this->get( $id );

			if ( null === $fresh ) {
				return new WP_Error( 'eh_not_found', __( 'No RSVP found.', 'event-hub' ), array( 'status' => 404 ) );
			}

			if ( 'waitlist' !== ( $fresh['status'] ?? '' ) ) {
				return new WP_Error( 'eh_not_waitlist', __( 'Only waitlisted RSVPs can be promoted.', 'event-hub' ), array( 'status' => 409 ) );
			}

			$outcome = $this->guarded_promote( $id, $event_id );

			if ( $outcome['db_error'] ) {
				return new WP_Error(
					'eh_db_error',
					__( 'The waitlist promotion failed due to a database error.', 'event-hub' ),
					array( 'status' => 500 )
				);
			}

			// A clean statement with 0 affected rows is the capacity guard
			// saying no — either completely full or fewer seats remain than
			// this waiter's party size (UF-01).
			if ( null === $outcome['row'] ) {
				return $this->capacity_error( $event_id, max( 1, (int) ( $fresh['guests'] ?? 1 ) ) );
			}

			$promoted = $outcome['row'];
		} finally {
			$wpdb->suppress_errors( $suppress );
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $lock ) );
		}

		/**
		 * The same promotion contract as the automatic path.
		 *
		 * @param array<string,mixed> $promoted Promoted RSVP row.
		 * @param int                 $event_id Event post ID.
		 */
		do_action( 'event_hub_rsvp_promoted', $promoted, $event_id );

		return $promoted;
	}

	/**
	 * Builds the 409 capacity error after a guarded write matches zero rows.
	 * Distinguishes completely full (`eh_capacity_full`) from partial room
	 * smaller than the requested party (`eh_insufficient_seats`) and keeps
	 * `status => 409` intact in the single WP_Error data payload (calling
	 * `add_data()` separately would overwrite the HTTP status).
	 *
	 * @param int $event_id  Event post ID.
	 * @param int $requested Requested seats (party size).
	 * @return WP_Error
	 */
	private function capacity_error( int $event_id, int $requested ): WP_Error {
		$all_counts = $this->counts( $event_id );
		$counts     = array(
			'going'    => $all_counts['going'],
			'waitlist' => $all_counts['waitlist'],
		);
		$capacity   = Render_Blocks::parse_capacity( (string) get_post_meta( $event_id, 'eh_capacity', true ) );

		$remaining = null === $capacity ? null : max( 0, $capacity - $counts['going'] );

		if ( null !== $remaining && $remaining > 0 && $requested > $remaining ) {
			return new WP_Error(
				'eh_insufficient_seats',
				sprintf(
					/* translators: %d: number of remaining seats. */
					_n(
						'Only %d seat remains — reduce your party size or join the waitlist.',
						'Only %d seats remain — reduce your party size or join the waitlist.',
						$remaining,
						'event-hub'
					),
					$remaining
				),
				array(
					'status'    => 409,
					'counts'    => $counts,
					'remaining' => $remaining,
					'requested' => $requested,
				)
			);
		}

		return new WP_Error(
			'eh_capacity_full',
			__( 'This event is fully booked.', 'event-hub' ),
			array(
				'status'    => 409,
				'counts'    => $counts,
				'remaining' => 0,
			)
		);
	}

	/**
	 * THE guarded flip, shared by the automatic (delete_and_promote) and
	 * manual (promote) paths. Single-statement UPDATE whose WHERE re-checks
	 * going SEATS + this row's `guests` (UF-01) against live eh_capacity —
	 * matching create()'s INSERT predicate — plus a status re-check so a
	 * concurrent steal is impossible (no other event write runs under the
	 * lock). MUST be called under the event's advisory lock.
	 *
	 * The going-seats subquery targets the same table as the UPDATE — MySQL
	 * rejects that directly (error 1093), so the SUM lives inside a derived
	 * table, which materializes against the pre-flip state before the
	 * update applies. Adding the row's own `guests` column guarantees a
	 * waitlist promotion never overbooks capacity. Strict FIFO queue order
	 * is preserved in delete_and_promote() (a later smaller party does not
	 * jump ahead of an earlier larger party without manual promote()).
	 *
	 * @param int $row_id   Row to flip.
	 * @param int $event_id Owning event.
	 * @return array{row:array<string,mixed>|null,db_error:bool} `row` is the
	 *                                  re-read promoted row; null means the
	 *                                  guard blocked (not enough free seats)
	 *                                  or the row vanished. `db_error` true
	 *                                  marks a statement failure — callers
	 *                                  surface eh_db_error and ignore `row`.
	 */
	private function guarded_promote( int $row_id, int $event_id ): array {
		global $wpdb;

		$table = $this->table();

		$promote_query = "UPDATE {$table} SET status = 'going'
			WHERE id = %d AND status = 'waitlist'
			  AND ( (SELECT gc.going FROM (SELECT COALESCE( SUM( guests ), 0 ) AS going FROM {$table} WHERE event_id = %d AND status = 'going') AS gc) + guests
			        <= COALESCE( (SELECT CAST(m.meta_value AS UNSIGNED) FROM {$wpdb->postmeta} m
			                     WHERE m.post_id = %d AND m.meta_key = 'eh_capacity'
			                       AND m.meta_value REGEXP '^[0-9]+$'), 999999999 ) )";

		$updated = (int) $wpdb->query(
			$wpdb->prepare( $promote_query, $row_id, $event_id, $event_id ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $table derives from $wpdb->prefix.
		);

		$promotion_error = (string) $wpdb->last_error;

		// rows_affected 0 has two meanings: the guard blocked the flip
		// (legitimate), or the statement failed outright. Only
		// $wpdb->last_error distinguishes them, so it was captured
		// under suppress_errors before reset.
		if ( 0 === $updated && '' !== $promotion_error ) {
			return array(
				'row'      => null,
				'db_error' => true,
			);
		}

		return array(
			'row'      => $updated > 0 ? $this->get( $row_id ) : null,
			'db_error' => false,
		);
	}

	/**
	 * Atomically checks in an RSVP only if not already checked in (UF-06).
	 * Eliminates the TOCTOU double-scan race between simultaneous door scanners.
	 *
	 * @param int $id RSVP row ID.
	 * @return array{row:array<string,mixed>|null,already_checked_in:bool}|WP_Error
	 */
	public function check_in_once( int $id ) {
		global $wpdb;

		$table = $this->table();
		$now   = current_time( 'mysql' );
		$query = "UPDATE {$table} SET checked_in_at = %s WHERE id = %d AND checked_in_at IS NULL";

		$suppress = $wpdb->suppress_errors( true );

		try {
			$updated = (int) $wpdb->query(
				$wpdb->prepare( $query, $now, $id ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $table from $wpdb->prefix.
			);
			$db_err  = (string) $wpdb->last_error;
		} finally {
			$wpdb->suppress_errors( $suppress );
		}

		if ( 0 === $updated && '' !== $db_err ) {
			return new WP_Error( 'eh_db_error', __( 'The check-in could not be saved due to a database error.', 'event-hub' ), array( 'status' => 500 ) );
		}

		$row = $this->get( $id );

		return array(
			'row'                => $row,
			'already_checked_in' => 0 === $updated && null !== $row,
		);
	}

	/**
	 * Sets or clears an RSVP's check-in timestamp (ROADMAP §2.2).
	 *
	 * Plain single-column UPDATE by primary key. No advisory lock and no
	 * capacity predicate: this writes/reads only `checked_in_at`, which no
	 * capacity computation consumes — the lock in create()/delete_and_promote()
	 * exists to serialize `going`-count transitions, and this is not one.
	 *
	 * @param int  $id         RSVP row ID.
	 * @param bool $checked_in True to stamp now, false to clear.
	 * @return array<string,mixed>|WP_Error|null Updated row; `null` when the
	 *                                           row vanished (unknown ID or
	 *                                           concurrent delete); `eh_db_error` 500
	 *                                           on statement failure.
	 */
	public function set_checked_in( int $id, bool $checked_in ) {
		global $wpdb;

		$table = $this->table();

		// Two statements because %s placeholders cannot bind SQL NULL; the
		// clear is its own literal-NULL query rather than a conditional string.
		$update_query = $checked_in
			? "UPDATE {$table} SET checked_in_at = %s WHERE id = %d"
			: "UPDATE {$table} SET checked_in_at = NULL WHERE id = %d";

		$suppress = $wpdb->suppress_errors( true );

		try {
			$raw = false === $checked_in
				? $wpdb->query(
					$wpdb->prepare( $update_query, $id ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $table from $wpdb->prefix.
				)
				: $wpdb->query(
					$wpdb->prepare( $update_query, current_time( 'mysql' ), $id ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $table from $wpdb->prefix.
				);

			$error = $wpdb->last_error;
		} finally {
			$wpdb->suppress_errors( $suppress );
		}

		// query() returns false only on failure; 0 affected rows is a legal
		// no-op (already stamped / already null) and must not read as an error.
		if ( false === $raw && '' !== $error ) {
			return new WP_Error(
				'eh_db_error',
				__( 'The check-in could not be saved due to a database error.', 'event-hub' ),
				array( 'status' => 500 )
			);
		}

		$row = $this->get( $id );

		if ( null === $row ) {
			return null;
		}

		return $row;
	}

	/**
	 * Rows due for the pre-event reminder (ROADMAP 5.2): going/waitlist rows
	 * of UPCOMING events whose start falls inside the reminder window
	 * (event-dependent, passed as an ID list), that have never been reminded.
	 * The caller supplies the event-ID set after resolving per-event windows;
	 * this method only bounds and fetches (per-event clock logic lives in
	 * Reminders).
	 *
	 * @param array<int,int> $event_ids Upcoming event IDs inside their window.
	 * @param int            $limit     Max rows to return.
	 * @return array<int,array<string,mixed>> RSVP rows keyed by id.
	 */
	public function list_for_reminder( array $event_ids, int $limit = 100 ): array {
		global $wpdb;

		$event_ids = array_values(
			array_unique(
				array_filter(
					array_map( 'absint', $event_ids ),
					static fn ( int $id ): bool => $id > 0
				)
			)
		);

		if ( array() === $event_ids || $limit < 1 ) {
			return array();
		}

		$table        = $this->table();
		$placeholders = implode( ', ', array_fill( 0, count( $event_ids ), '%d' ) );
		$limit        = min( 500, $limit );

		$query = "SELECT * FROM {$table}
			WHERE event_id IN ( {$placeholders} )
			  AND reminded_at IS NULL
			ORDER BY id ASC
			LIMIT %d";

		$rows = $wpdb->get_results(
			$wpdb->prepare( $query, array_merge( $event_ids, array( $limit ) ) ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $table from $wpdb->prefix; IN placeholders counted above.
			ARRAY_A
		);

		if ( ! is_array( $rows ) ) {
			return array();
		}

		$indexed = array();

		foreach ( $rows as $row ) {
			$indexed[ (int) $row['id'] ] = $row;
		}

		return $indexed;
	}

	/**
	 * Stamps an RSVP as reminded. Single-column UPDATE by PK (same pooled
	 * pattern as set_checked_in: no capacity math consumes reminded_at, so
	 * no advisory lock).
	 *
	 * @param int $id RSVP row ID.
	 * @return bool True when a row was stamped (false: gone / no update).
	 */
	public function mark_reminded( int $id ): bool {
		global $wpdb;

		$table = $this->table();

		$update_query = "UPDATE {$table} SET reminded_at = %s WHERE id = %d AND reminded_at IS NULL";

		$suppress = $wpdb->suppress_errors( true );

		try {
			$updated = (int) $wpdb->query(
				$wpdb->prepare( $update_query, current_time( 'mysql' ), $id ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $table from $wpdb->prefix.
			);

			$error = (string) $wpdb->last_error;
		} finally {
			$wpdb->suppress_errors( $suppress );
		}

		return $updated > 0 && '' === $error;
	}

	/**
	 * Rows owed a status notice (ROADMAP 5.3): their status_notified_gen
	 * sits behind the event's current generation. Cancelled/draft rows can
	 * appear behind only while their event is in a non-scheduled state —
	 * events back to scheduled never enter the sweep's event list, so their
	 * stale rows are never re-examined.
	 *
	 * @param array<int,int> $event_ids Event post IDs (pre-validated).
	 * @param int            $limit     Max rows (clamped 1..500).
	 * @return array<int,array<string,mixed>> Rows keyed by row id.
	 */
	public function list_behind_generation( array $event_ids, int $limit = 100 ): array {
		global $wpdb;

		$event_ids = array_values( array_unique( array_filter( array_map( 'absint', $event_ids ) ) ) );

		if ( array() === $event_ids || $limit < 1 ) {
			return array();
		}

		$table          = $this->table();
		$gen_conditions = array();

		foreach ( $event_ids as $event_id ) {
			$gen              = Event_Status::generation( $event_id );
			$gen_conditions[] = $wpdb->prepare(
				'( event_id = %d AND status_notified_gen < %d )',
				$event_id,
				$gen
			);
		}

		$limit = min( 500, $limit );

		$query = 'SELECT * FROM ' . $table . '
			WHERE ' . implode( ' OR ', $gen_conditions ) . '
			ORDER BY id ASC
			LIMIT %d';

		$rows = $wpdb->get_results(
			$wpdb->prepare( $query, $limit ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- per-event conditions prepared above; LIMIT bound here.
			ARRAY_A
		);

		if ( ! is_array( $rows ) ) {
			return array();
		}

		$indexed = array();

		foreach ( $rows as $row ) {
			$indexed[ (int) $row['id'] ] = $row;
		}

		return $indexed;
	}

	/**
	 * Stamps an RSVP with the generation it was notified about. Single-column
	 * UPDATE by PK (same pattern as mark_reminded).
	 *
	 * @param int $id            RSVP row ID.
	 * @param int $generation    The status-notice generation just emailed.
	 * @return bool True when a row was stamped.
	 */
	public function mark_status_notified( int $id, int $generation ): bool {
		global $wpdb;

		$table = $this->table();

		$update_query = "UPDATE {$table} SET status_notified_gen = %d WHERE id = %d AND status_notified_gen < %d";

		$suppress = $wpdb->suppress_errors( true );

		try {
			$updated = (int) $wpdb->query(
				$wpdb->prepare( $update_query, $generation, $id, $generation ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $table from $wpdb->prefix.
			);

			$error = (string) $wpdb->last_error;
		} finally {
			$wpdb->suppress_errors( $suppress );
		}

		return $updated > 0 && '' === $error;
	}

	/**
	 * All rows for one email address (privacy exporter/eraser surface,
	 * ROADMAP 5.4). Exact match on the stored (sanitized-lowercase) address;
	 * ordered oldest-first so the export reads chronologically.
	 *
	 * @param string $email Requested email (sanitized by the caller).
	 * @return array<int,array<string,mixed>>
	 */
	public function list_by_email( string $email ): array {
		global $wpdb;

		$email = trim( $email );

		if ( '' === $email ) {
			return array();
		}

		$table = $this->table();

		$rows = $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE email = %s ORDER BY id ASC", $email ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $table from $wpdb->prefix, $email bound.
			ARRAY_A
		);

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Anonymizes one RSVP row in place (privacy eraser, ROADMAP 5.4):
	 * name → a redacted placeholder, email → 'erased-{id}' (unique per row,
	 * UNIQUE-key safe; deliberately NO @ so is_email() rejects it — the
	 * mail sweeps' self-healing guard stamps such rows never to be
	 * re-examined), manage_token → NULL (kills the emailed manage link),
	 * phone + note → NULL (DB 1.7.0 privacy pairing — PII/free text must
	 * not outlive the erasure), reminder/status stamps maximized (the
	 * hourly sweeps never target a dead row). Capacity math is untouched —
	 * deleting would free seats and skew every count surface.
	 *
	 * @param int $id RSVP row ID.
	 * @return true|WP_Error True on success (including an already-anonymized
	 *                       no-op), eh_db_error 500 on statement failure.
	 */
	public function anonymize_row( int $id ) {
		global $wpdb;

		$table = $this->table();

		$update_query = "UPDATE {$table}
			SET name = %s,
				email = %s,
				manage_token = NULL,
				checkin_code = NULL,
				phone = NULL,
				attendee_note = NULL,
				reminded_at = COALESCE( reminded_at, %s ),
				status_notified_gen = GREATEST( status_notified_gen, %d )
			WHERE id = %d";

		$suppress = $wpdb->suppress_errors( true );

		try {
			$updated = (int) $wpdb->query(
				$wpdb->prepare(
					$update_query, // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $table interpolated at assignment; all values bound below.
					'Erased', // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText -- a fixed data placeholder, not user-facing prose.
					'erased-' . $id, // No @: is_email() rejects it (see docblock).
					current_time( 'mysql' ),
					PHP_INT_MAX,
					$id
				)
			);

			$error = (string) $wpdb->last_error;
		} finally {
			$wpdb->suppress_errors( $suppress );
		}

		if ( '' !== $error ) {
			return new WP_Error(
				'eh_db_error',
				__( 'The RSVP could not be anonymized due to a database error.', 'event-hub' ),
				array( 'status' => 500 )
			);
		}

		return true;
	}

	/**
	 * Deletes every RSVP row for one event. Runs on the event post's
	 * permanent deletion (before_delete_post) so the eh_rsvps table never
	 * accumulates orphaned rows pointing at dead post IDs.
	 *
	 * @param int $event_id Event post ID.
	 * @return int Rows removed.
	 */
	public function delete_all_for_event( int $event_id ): int {
		global $wpdb;

		$table = $this->table();

		// Graceful degradation: on a fresh install where wp-admin (and the
		// migration hook) never ran, the table may not exist — a hard delete
		// of an event must not fatal then. $table derives from $wpdb->prefix;
		// no user values.
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- identifier interpolation, see above.
		if ( 0 !== $wpdb->query( 'SHOW TABLES LIKE "' . $table . '"' ) ) {
			$delete_query = "DELETE FROM {$table} WHERE event_id = %d";

			return (int) $wpdb->query(
				$wpdb->prepare( $delete_query, $event_id ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $table from $wpdb->prefix.
			);
		}

		return 0;
	}

	/**
	 * Fetches one RSVP row.
	 *
	 * @param int $id RSVP row ID.
	 * @return array<string,mixed>|null
	 */
	public function get( int $id ): ?array {
		global $wpdb;

		$table = $this->table();

		$get_query = "SELECT * FROM {$table} WHERE id = %d";

		$row = $wpdb->get_row(
			$wpdb->prepare( $get_query, $id ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $table from $wpdb->prefix.
			ARRAY_A
		);

		return is_array( $row ) ? $this->normalize_row( $row ) : null;
	}

	/**
	 * Finds an existing RSVP by event + email (used for duplicate messaging).
	 *
	 * @param int    $event_id Event post ID.
	 * @param string $email    Email address.
	 * @return array<string,mixed>|null
	 */
	public function find_existing( int $event_id, string $email ): ?array {
		global $wpdb;

		$table = $this->table();

		$find_query = "SELECT * FROM {$table} WHERE event_id = %d AND email = %s";

		$row = $wpdb->get_row(
			$wpdb->prepare( $find_query, $event_id, $email ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $table from $wpdb->prefix.
			ARRAY_A
		);

		return is_array( $row ) ? $this->normalize_row( $row ) : null;
	}

	/**
	 * Phone check-in (§5B): every GOING row of the event whose stored phone
	 * matches the queried one DIGIT-FOR-DIGIT after normalization (a desk
	 * types "+1 (555) 010-0044"; the attendee typed "5550100044" — compare
	 * digits, and a shorter run that is the tail of the longer one counts as
	 * the same number (country code on either side). Ambiguity is REPORTED,
	 * not guessed: the caller receives the full match list and decides (409
	 * with count). Rows with no phone can never match. Batches through
	 * list() like the CSV/compose walkers.
	 *
	 * @param int    $event_id Event post ID.
	 * @param string $phone    Raw desk-typed phone (any formatting).
	 * @return array<int,array<string,mixed>> All matching rows (PHP-side
	 *                                        digits compare — an SQL LIKE
	 *                                        chain cannot normalize).
	 */
	public function find_by_phone( int $event_id, string $phone ): array {
		$needle = self::phone_digits( $phone );

		// Too short to identify anyone (a 3-digit fragment would match half
		// the list): the caller treats this as not-found.
		if ( strlen( $needle ) < self::MIN_PHONE_DIGITS ) {
			return array();
		}

		$matches  = array();
		$per_page = 500;
		$offset   = 0;

		while ( true ) {
			$result = $this->list( $event_id, $per_page, $offset, 'going' );

			if ( array() === $result['rsvps'] ) {
				break;
			}

			foreach ( $result['rsvps'] as $row ) {
				if ( self::phones_match( $needle, self::phone_digits( (string) ( $row['phone'] ?? '' ) ) ) ) {
					$matches[] = $row;
				}
			}

			$offset += count( $result['rsvps'] );

			if ( count( $result['rsvps'] ) < $per_page ) {
				break;
			}
		}

		return $matches;
	}

	/**
	 * The shared phone compare: true when both digit runs describe the same
	 * subscriber number. Equal runs always match; with different lengths the
	 * SHORTER run must be the tail (suffix) of the longer — that absorbs a
	 * country code typed on either side ("+1 555 0100" vs "555 0100") while
	 * still distinguishing distinct numbers. The MIN_PHONE_DIGITS floor
	 * applies to BOTH sides: a stored 3-digit fragment ("4") must never ride
	 * the tail of a full-length needle (every needle ending in 4 would
	 * match), and a desk-typed fragment must never sweep the book.
	 *
	 * @param string $needle    Desk-typed digit run (length-gated by caller).
	 * @param string $candidate Stored row's digit run.
	 * @return bool
	 */
	private static function phones_match( string $needle, string $candidate ): bool {
		if ( strlen( $candidate ) < self::MIN_PHONE_DIGITS ) {
			return false;
		}

		if ( $needle === $candidate ) {
			return true;
		}

		if ( strlen( $needle ) > strlen( $candidate ) ) {
			return 0 === substr_compare( $needle, $candidate, -strlen( $candidate ) );
		}

		if ( strlen( $candidate ) > strlen( $needle ) ) {
			return 0 === substr_compare( $candidate, $needle, -strlen( $needle ) );
		}

		// Equal length, not identical: different numbers.
		return false;
	}

	/**
	 * Digits-only phone normalization (the shared compare shape): strips
	 * EVERYTHING that is not 0-9, including the leading +. An empty/phoneless
	 * row yields '' and can never match (both sides are length-gated).
	 *
	 * @param string $phone Raw stored/typed value.
	 * @return string
	 */
	public static function phone_digits( string $phone ): string {
		return (string) preg_replace( '/[^0-9]/', '', $phone );
	}

	/**
	 * Normalizes a QR check-in code (accepts optional `eh1:` prefix, case-
	 * insensitive; returns lowercase 24-hex or '' when invalid).
	 *
	 * @param string $raw Raw input from QR scanner or manual entry.
	 * @return string
	 */
	public static function normalize_checkin_code( string $raw ): string {
		$candidate = strtolower( trim( $raw ) );

		if ( str_starts_with( $candidate, 'eh1:' ) ) {
			$candidate = substr( $candidate, 4 );
		}

		if ( 24 !== strlen( $candidate ) || ! ctype_xdigit( $candidate ) ) {
			return '';
		}

		return $candidate;
	}

	/**
	 * Looks up an RSVP by its QR check-in code (UF-06). Deliberately NEVER
	 * matches `manage_token` (64-hex bearer credential) — only the opaque
	 * 24-hex `checkin_code` column.
	 *
	 * @param string   $raw_code Raw code (`eh1:<24-hex>` or `<24-hex>`).
	 * @param int|null $event_id Optional event scope.
	 * @return array<string,mixed>|null Normalized row or null.
	 */
	public function find_by_checkin_code( string $raw_code, ?int $event_id = null ): ?array {
		global $wpdb;

		$code = self::normalize_checkin_code( $raw_code );

		if ( '' === $code ) {
			return null;
		}

		$table = $this->table();

		if ( null !== $event_id && $event_id > 0 ) {
			$query = "SELECT * FROM {$table} WHERE checkin_code = %s AND event_id = %d LIMIT 1";
			$row   = $wpdb->get_row(
				$wpdb->prepare( $query, $code, $event_id ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $table from $wpdb->prefix.
				ARRAY_A
			);
		} else {
			$query = "SELECT * FROM {$table} WHERE checkin_code = %s LIMIT 1";
			$row   = $wpdb->get_row(
				$wpdb->prepare( $query, $code ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $table from $wpdb->prefix.
				ARRAY_A
			);
		}

		return is_array( $row ) ? $this->normalize_row( $row ) : null;
	}

	/**
	 * Returns an RSVP's check-in code, lazily generating and persisting one
	 * for legacy rows created before DB 1.8.0 (UF-06).
	 *
	 * @param int $id RSVP row ID.
	 * @return string 24-hex code, or '' if the row does not exist.
	 */
	public function ensure_checkin_code( int $id ): string {
		global $wpdb;

		$row = $this->get( $id );

		if ( null === $row ) {
			return '';
		}

		$existing = self::normalize_checkin_code( (string) ( $row['checkin_code'] ?? '' ) );

		if ( '' !== $existing ) {
			return $existing;
		}

		$table = $this->table();
		$code  = bin2hex( random_bytes( 12 ) );

		$update_query = "UPDATE {$table} SET checkin_code = %s WHERE id = %d AND checkin_code IS NULL";

		$wpdb->query(
			$wpdb->prepare(
				$update_query, // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $table from $wpdb->prefix.
				$code,
				$id
			)
		);

		$fresh = $this->get( $id );

		return is_array( $fresh ) ? self::normalize_checkin_code( (string) ( $fresh['checkin_code'] ?? '' ) ) : '';
	}

	/**
	 * Resolves a raw manage token to its row (DECISIONS #39). The DB stores
	 * only SHA-256 hashes, so lookup hashes the presented token and compares
	 * against the indexed manage_token column. Legitimate tokens are 64 hex
	 * chars; anything else cannot match and exits before the query.
	 *
	 * @param string $raw_token Raw token from the manage link.
	 * @return array<string,mixed>|null Row (internal shape, token hash stripped) or null.
	 */
	public function find_by_token( string $raw_token ): ?array {
		global $wpdb;

		$candidate = trim( $raw_token );

		if ( 64 !== strlen( $candidate ) || ! ctype_xdigit( $candidate ) ) {
			return null;
		}

		$table = $this->table();

		$token_query = 'SELECT * FROM ' . $table . ' WHERE manage_token = %s';

		$row = $wpdb->get_row(
			$wpdb->prepare( $token_query, hash( 'sha256', $candidate ) ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $table from $wpdb->prefix.
			ARRAY_A
		);

		return is_array( $row ) ? $this->normalize_row( $row ) : null;
	}

	/**
	 * Updates an RSVP's display name (manage page "update name" action).
	 * Single-column UPDATE by primary key; status and timestamps untouched.
	 *
	 * @param int    $id   RSVP row ID.
	 * @param string $name New sanitized name.
	 * @return array<string,mixed>|WP_Error|null Updated row; null when the row
	 *                                           vanished; eh_db_error on failure.
	 */
	public function update_name( int $id, string $name ) {
		global $wpdb;

		$table = $this->table();

		$update_query = "UPDATE {$table} SET name = %s WHERE id = %d";

		$suppress = $wpdb->suppress_errors( true );

		try {
			$raw   = $wpdb->query(
				$wpdb->prepare( $update_query, $name, $id ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $table from $wpdb->prefix.
			);
			$error = $wpdb->last_error;
		} finally {
			$wpdb->suppress_errors( $suppress );
		}

		if ( false === $raw && '' !== $error ) {
			return new WP_Error(
				'eh_db_error',
				__( 'The name could not be saved due to a database error.', 'event-hub' ),
				array( 'status' => 500 )
			);
		}

		return $this->get( $id );
	}

	/**
	 * The 1-based FIFO position of a waitlist row within its event (ROADMAP
	 * 5A.2), counting queued rows in the same order delete_and_promote()
	 * picks from (created_at ASC, id ASC — DECISIONS #31). Going rows and
	 * missing rows return 0 (no position to display).
	 *
	 * One COUNT over the indexed event_id + status prefix; safe to call per
	 * page render.
	 *
	 * @param int $id RSVP row ID.
	 * @return int Position starting at 1, or 0 when not applicable.
	 */
	public function waitlist_position( int $id ): int {
		global $wpdb;

		$row = $this->get( $id );

		if ( null === $row || 'waitlist' !== $row['status'] ) {
			return 0;
		}

		$table = $this->table();

		$position_query = "SELECT COUNT(*) + 1 FROM {$table}
			WHERE event_id = %d AND status = 'waitlist'
			  AND ( created_at < %s OR ( created_at = %s AND id < %d ) )";

		$position = $wpdb->get_var(
			$wpdb->prepare(
				$position_query, // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $table interpolated at assignment; all values bound.
				(int) $row['event_id'],
				(string) $row['created_at'],
				(string) $row['created_at'],
				$id
			)
		);

		return max( 0, (int) $position );
	}

	/**
	 * Shapes a raw row into typed keys for every consumer (admin list, CSV,
	 * privacy, REST serializer). NULL phone/note collapse to '' — "not
	 * given" reads as the empty string on every surface.
	 *
	 * @param array<string,mixed> $row Raw row.
	 * @return array<string,mixed>
	 */
	private function normalize_row( array $row ): array {
		return array(
			'id'            => (int) ( $row['id'] ?? 0 ),
			'event_id'      => (int) ( $row['event_id'] ?? 0 ),
			'name'          => (string) ( $row['name'] ?? '' ),
			'email'         => (string) ( $row['email'] ?? '' ),
			'status'        => (string) ( $row['status'] ?? '' ),
			'guests'        => isset( $row['guests'] ) ? max( 1, (int) $row['guests'] ) : 1,
			'checkin_code'  => isset( $row['checkin_code'] ) ? (string) $row['checkin_code'] : '',
			// DB 1.7.0: NULL = not given; consumers read ''.
			'phone'         => (string) ( $row['phone'] ?? '' ),
			'attendee_note' => (string) ( $row['attendee_note'] ?? '' ),
			'created_at'    => (string) ( $row['created_at'] ?? '' ),
			'checked_in_at' => isset( $row['checked_in_at'] )
				? (string) $row['checked_in_at']
				: null,
		);
	}

	/**
	 * Resolves a site-timezone-aware meta datetime to a UTC timestamp.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $meta_key Meta key.
	 * @return int|null Unix timestamp, or null when unset/unparseable.
	 */
	private function post_meta_gmt( int $post_id, string $meta_key ): ?int {
		$raw = (string) get_post_meta( $post_id, $meta_key, true );

		if ( '' === trim( $raw ) ) {
			return null;
		}

		// Per-event timezone: the stored wall clock lives in the event's
		// zone (site zone when unset/junk) so cutoffs stay anchored to the
		// time the event's own audience sees.
		$datetime = date_create_immutable_from_format( 'Y-m-d H:i:s', $raw, Event_Timezone::for_event( $post_id ) );

		if ( false === $datetime ) {
			return null;
		}

		return $datetime->getTimestamp();
	}

	/**
	 * Parses an RSVP-cutoff hours meta string (ROADMAP §2.4) into a
	 * non-negative integer. Contract mirrors parse_capacity() (BUG 5): ''
	 * / missing = no cutoff (null); digit-only = that many hours (0 = right
	 * at start); anything else = no cutoff — the save-time meta schema
	 * rejects junk, so legacy junk keeps the forgiving default.
	 *
	 * @param string $raw Raw meta value.
	 * @return int|null Hours, or null when no cutoff is configured.
	 */
	public static function parse_hours( string $raw ): ?int {
		if ( '' === trim( $raw ) || 1 !== preg_match( '/^[0-9]+$/', $raw ) ) {
			return null;
		}

		return (int) $raw;
	}

	/**
	 * Cutoff verdicts for one event (ROADMAP §2.4), keyed by which boundary
	 * sits inside / outside the window now — shape used by the render layer
	 * and the write guard alike.
	 *
	 * @param int $post_id Event post ID.
	 * @return array{closed:bool,not_open:bool} closed: at/after start minus
	 *                                           close-hours (0 closes right at start). not_open: before
	 *                                           start minus open-hours. Missing/unparseable clocks or
	 *                                           cutoff meta always report open (conservative — the same
	 *                                           rule as the eh_event_passed guard: never block on missing data).
	 */
	public function rsvp_cutoffs( int $post_id ): array {
		$verdicts = array(
			'closed'   => false,
			'not_open' => false,
		);

		$start = $this->post_meta_gmt( $post_id, 'eh_start' );

		if ( null === $start ) {
			return $verdicts;
		}

		$close_hours = self::parse_hours( (string) get_post_meta( $post_id, 'eh_rsvp_close_hours', true ) );

		if ( null !== $close_hours && $start - $close_hours * HOUR_IN_SECONDS <= time() ) {
			$verdicts['closed'] = true;
		}

		$open_hours = self::parse_hours( (string) get_post_meta( $post_id, 'eh_rsvp_open_hours', true ) );

		if ( null !== $open_hours && $start - $open_hours * HOUR_IN_SECONDS > time() ) {
			$verdicts['not_open'] = true;
		}

		return $verdicts;
	}
}
