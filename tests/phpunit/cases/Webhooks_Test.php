<?php
/**
 * Outbound RSVP webhook tests (DECISIONS #70).
 *
 * Covers URL validation/saving, payload shape (no manage token), HMAC
 * signing, success/failure handling, retry scheduling, and the async
 * scheduling on event_hub_rsvp_created.
 *
 * @package event-hub
 */

use EventHub\Webhooks;

/**
 * Webhooks test case.
 */
class Webhooks_Test extends WP_UnitTestCase {

	/**
	 * Captured HTTP requests from the pre_http_request stub.
	 *
	 * @var array<int,array{url:string,args:array<string,mixed>}>
	 */
	private array $requests = array();

	/**
	 * Reset options, cron and capture state.
	 */
	public function set_up(): void {
		parent::set_up();

		delete_option( Webhooks::OPTION_URL );
		delete_option( Webhooks::OPTION_SECRET );
		wp_clear_scheduled_hook( Webhooks::CRON_HOOK );
		$this->requests = array();
	}

	/**
	 * Clean up cron entries created by a test.
	 */
	public function tear_down(): void {
		wp_clear_scheduled_hook( Webhooks::CRON_HOOK );
		delete_option( Webhooks::OPTION_URL );
		delete_option( Webhooks::OPTION_SECRET );
		parent::tear_down();
	}

	/**
	 * Stubs wp_remote_post to capture the request and return $code.
	 *
	 * @param int|WP_Error $result HTTP status code, or WP_Error for transport failure.
	 * @return void
	 */
	private function stub_http( $result ): void {
		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) use ( $result ) {
				$this->requests[] = array(
					'url'  => (string) $url,
					'args' => (array) $args,
				);

				if ( $result instanceof WP_Error ) {
					return $result;
				}

				return array(
					'headers'  => array(),
					'body'     => '',
					'response' => array(
						'code'    => (int) $result,
						'message' => 'Stub',
					),
					'cookies'  => array(),
					'filename' => null,
				);
			},
			10,
			3
		);
	}

	/**
	 * No URL configured => webhooks are off and no cron event is scheduled.
	 *
	 * @return void
	 */
	public function test_disabled_without_url(): void {
		$this->assertFalse( Webhooks::enabled() );

		Webhooks::on_rsvp_created(
			array(
				'id'         => 1,
				'name'       => 'Ada',
				'email'      => 'ada@example.com',
				'status'     => 'going',
				'guests'     => 1,
				'created_at' => '2026-12-18 10:00:00',
			),
			123
		);

		$this->assertFalse( wp_next_scheduled( Webhooks::CRON_HOOK ) );
	}

	/**
	 * A non-empty invalid URL is rejected without touching stored options.
	 *
	 * @return void
	 */
	public function test_save_rejects_invalid_url_and_keeps_existing(): void {
		$this->assertTrue( Webhooks::save( 'https://n8n.example.com/webhook/event-hub-rsvp', 's3cret' ) );
		$this->assertSame( 'https://n8n.example.com/webhook/event-hub-rsvp', Webhooks::url() );
		$this->assertSame( 's3cret', Webhooks::secret() );

		$this->assertFalse( Webhooks::save( 'ftp://n8n.example.com/hook', 'other' ) );
		$this->assertSame( 'https://n8n.example.com/webhook/event-hub-rsvp', Webhooks::url() );
		$this->assertSame( 's3cret', Webhooks::secret() );

		// Empty URL disables without being treated as invalid.
		$this->assertTrue( Webhooks::save( '', '' ) );
		$this->assertFalse( Webhooks::enabled() );
	}

	/**
	 * Payload carries the expected fields and never the manage token.
	 *
	 * @return void
	 */
	public function test_payload_shape_excludes_manage_token(): void {
		$event_id = self::factory()->post->create(
			array(
				'post_type'   => 'eh_event',
				'post_status' => 'publish',
				'post_title'  => 'WordPress Meetup',
			)
		);

		$payload = Webhooks::build_payload(
			array(
				'id'            => 12,
				'event_id'      => $event_id,
				'name'          => 'Rahim',
				'email'         => 'rahim@example.com',
				'status'        => 'going',
				'guests'        => 2,
				'created_at'    => '2026-12-18 10:00:00',
				'manage_token'  => 'hash-should-not-leak',
				'phone'         => '+8801700000000',
				'attendee_note' => 'Vegetarian',
			),
			$event_id
		);

		$this->assertSame( 'rsvp.created', $payload['event'] );
		$this->assertSame( $event_id, $payload['event_id'] );
		$this->assertSame( 'WordPress Meetup', $payload['event_name'] );
		$this->assertSame( 12, $payload['rsvp_id'] );
		$this->assertSame( 'Rahim', $payload['name'] );
		$this->assertSame( 'rahim@example.com', $payload['email'] );
		$this->assertSame( 'going', $payload['rsvp_status'] );
		$this->assertSame( 2, $payload['guests'] );
		$this->assertSame( '+8801700000000', $payload['phone'] );
		$this->assertSame( 'Vegetarian', $payload['note'] );
		$this->assertArrayNotHasKey( 'manage_token', $payload );
		$this->assertStringNotContainsString( 'hash-should-not-leak', (string) wp_json_encode( $payload ) );
		$this->assertNotFalse( strtotime( $payload['created_at'] ) );
	}

	/**
	 * Successful delivery posts signed JSON and schedules no retry.
	 *
	 * @return void
	 */
	public function test_deliver_posts_signed_json_and_stops_on_2xx(): void {
		Webhooks::save( 'https://n8n.example.com/webhook/event-hub-rsvp', 'topsecret' );
		$this->stub_http( 200 );

		$payload = array(
			'event'       => 'rsvp.created',
			'event_id'    => 101,
			'event_name'  => 'WordPress Meetup',
			'rsvp_id'     => 12,
			'name'        => 'Rahim',
			'email'       => 'rahim@example.com',
			'rsvp_status' => 'going',
			'guests'      => 1,
			'created_at'  => '2026-12-18T10:00:00+06:00',
			'site_url'    => 'https://example.com/',
		);

		$this->assertTrue( Webhooks::deliver( $payload, 1, 'delivery-abc' ) );
		$this->assertCount( 1, $this->requests );

		$request = $this->requests[0];
		$headers = $request['args']['headers'];

		$this->assertSame( 'https://n8n.example.com/webhook/event-hub-rsvp', $request['url'] );
		$this->assertSame( 'application/json', $headers['Content-Type'] );
		$this->assertSame( 'rsvp.created', $headers['X-Event-Hub-Event'] );
		$this->assertSame( 'delivery-abc', $headers['X-Event-Hub-Delivery'] );
		$this->assertSame(
			'sha256=' . hash_hmac( 'sha256', (string) $request['args']['body'], 'topsecret' ),
			$headers['X-Event-Hub-Signature']
		);

		$decoded = json_decode( (string) $request['args']['body'], true );
		$this->assertSame( 'Rahim', $decoded['name'] );
		$this->assertFalse( wp_next_scheduled( Webhooks::CRON_HOOK ) );
	}

	/**
	 * Failed delivery schedules a retry with the next attempt number, and
	 * stops retrying at MAX_ATTEMPTS.
	 *
	 * @return void
	 */
	public function test_failed_delivery_retries_until_max_attempts(): void {
		Webhooks::save( 'https://n8n.example.com/webhook/event-hub-rsvp', '' );
		$this->stub_http( new WP_Error( 'http_request_failed', 'Connection refused' ) );

		$payload = array(
			'event'       => 'rsvp.created',
			'event_id'    => 101,
			'event_name'  => 'WordPress Meetup',
			'rsvp_id'     => 12,
			'name'        => 'Rahim',
			'email'       => 'rahim@example.com',
			'rsvp_status' => 'going',
			'guests'      => 1,
			'created_at'  => '2026-12-18T10:00:00+06:00',
			'site_url'    => 'https://example.com/',
		);

		$this->assertFalse( Webhooks::deliver( $payload, 1, 'delivery-retry' ) );

		$next = wp_next_scheduled( Webhooks::CRON_HOOK, array( $payload, 2, 'delivery-retry' ) );
		$this->assertNotFalse( $next );
		$this->assertGreaterThanOrEqual( time() + 55, (int) $next );

		// Last attempt must not enqueue another retry.
		$this->assertFalse( Webhooks::deliver( $payload, Webhooks::MAX_ATTEMPTS, 'delivery-retry' ) );
		$this->assertFalse(
			wp_next_scheduled( Webhooks::CRON_HOOK, array( $payload, Webhooks::MAX_ATTEMPTS + 1, 'delivery-retry' ) )
		);
	}

	/**
	 * Creating an RSVP schedules an async delivery instead of posting inline.
	 *
	 * @return void
	 */
	public function test_rsvp_created_schedules_async_delivery(): void {
		Webhooks::save( 'https://n8n.example.com/webhook/event-hub-rsvp', '' );
		$this->stub_http( 200 );

		$event_id = self::factory()->post->create(
			array(
				'post_type'   => 'eh_event',
				'post_status' => 'publish',
				'post_title'  => 'Async Event',
			)
		);

		$rsvp = array(
			'id'         => 7,
			'name'       => 'Grace',
			'email'      => 'grace@example.com',
			'status'     => 'going',
			'guests'     => 1,
			'created_at' => '2026-12-18 10:00:00',
		);

		Webhooks::on_rsvp_created( $rsvp, $event_id );

		// No inline HTTP call happened on the hook path.
		$this->assertCount( 0, $this->requests );

		$cron = _get_cron_array();
		$hook_found = false;

		foreach ( is_array( $cron ) ? $cron : array() as $timestamp => $hooks ) {
			if ( is_array( $hooks ) && isset( $hooks[ Webhooks::CRON_HOOK ] ) ) {
				$hook_found = true;
				break;
			}
		}

		$this->assertTrue( $hook_found, 'Expected a scheduled webhook delivery cron event.' );
	}
}
