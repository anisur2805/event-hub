<?php
/**
 * Outbound webhooks for new RSVPs (n8n / Zapier / Make / custom endpoints).
 *
 * @package event-hub
 */

declare( strict_types=1 );

namespace EventHub;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Delivers each new RSVP to a configured webhook URL as JSON.
 *
 * Delivery is asynchronous by design: `event_hub_rsvp_created` only schedules
 * a single WP-Cron event, so a slow or unreachable automation endpoint can
 * never delay or fail the RSVP write (same rule as DECISIONS #39 for mail).
 * Failed deliveries (transport error or non-2xx response) are retried up to
 * MAX_ATTEMPTS times with backoff. The request is signed with HMAC-SHA256
 * when a signing secret is configured, so the receiver can verify the body
 * came from this site.
 */
final class Webhooks {

	/**
	 * Option holding the destination URL ('' = disabled).
	 *
	 * @var string
	 */
	public const OPTION_URL = 'event_hub_webhook_url';

	/**
	 * Option holding the optional HMAC signing secret.
	 *
	 * @var string
	 */
	public const OPTION_SECRET = 'event_hub_webhook_secret';

	/**
	 * Cron hook that performs a single delivery attempt.
	 *
	 * @var string
	 */
	public const CRON_HOOK = 'event_hub_deliver_webhook';

	/**
	 * Maximum delivery attempts (initial try + 3 retries).
	 *
	 * @var int
	 */
	public const MAX_ATTEMPTS = 4;

	/**
	 * Per-attempt HTTP timeout in seconds. Kept short because the request
	 * runs in WP-Cron, not in the attendee's request.
	 *
	 * @var int
	 */
	private const TIMEOUT = 5;

	/**
	 * Backoff (seconds) after attempts 1, 2 and 3 fail.
	 *
	 * @var array<int,int>
	 */
	private const RETRY_DELAYS = array( 60, 300, 900 );

	/**
	 * Registers the RSVP listener and the cron delivery handler. Called from
	 * Plugin::boot().
	 *
	 * @return void
	 */
	public static function boot(): void {
		add_action( 'event_hub_rsvp_created', array( self::class, 'on_rsvp_created' ), 20, 2 );
		add_action( self::CRON_HOOK, array( self::class, 'handle_cron' ), 10, 3 );
	}

	/**
	 * Cron callback wrapper: delivers and discards the boolean result so the
	 * hook callback honors WP's void action contract.
	 *
	 * @param array<string,mixed> $payload     Queued payload.
	 * @param int                 $attempt     Attempt number.
	 * @param string              $delivery_id Stable delivery ID.
	 * @return void
	 */
	public static function handle_cron( array $payload, int $attempt = 1, string $delivery_id = '' ): void {
		self::deliver( $payload, $attempt, $delivery_id );
	}

	/**
	 * Un-schedules pending deliveries on plugin deactivation (called from
	 * event_hub_deactivate()).
	 *
	 * @return void
	 */
	public static function deactivate(): void {
		wp_clear_scheduled_hook( self::CRON_HOOK );
	}

	/**
	 * Configured destination URL ('' when webhooks are off).
	 *
	 * @return string
	 */
	public static function url(): string {
		return (string) get_option( self::OPTION_URL, '' );
	}

	/**
	 * Configured signing secret ('' when unsigned).
	 *
	 * @return string
	 */
	public static function secret(): string {
		return (string) get_option( self::OPTION_SECRET, '' );
	}

	/**
	 * Whether a destination URL is configured.
	 *
	 * @return bool
	 */
	public static function enabled(): bool {
		return '' !== self::url();
	}

	/**
	 * Validates and normalizes a webhook URL. Returns '' for an empty or
	 * unusable value (callers distinguish the two by checking the raw input).
	 *
	 * @param string $url Raw URL.
	 * @return string Sanitized http(s) URL or ''.
	 */
	public static function sanitize_url( string $url ): string {
		$url = trim( $url );

		if ( '' === $url ) {
			return '';
		}

		$url   = esc_url_raw( $url, array( 'http', 'https' ) );
		$parts = '' !== $url ? wp_parse_url( $url ) : false;

		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return '';
		}

		if ( ! in_array( strtolower( (string) $parts['scheme'] ), array( 'http', 'https' ), true ) ) {
			return '';
		}

		return $url;
	}

	/**
	 * Saves the settings. A non-empty URL that fails validation is rejected
	 * without touching either option, so a typo never silently disables a
	 * working webhook or stores a bad destination.
	 *
	 * @param string $url    Raw destination URL ('' disables).
	 * @param string $secret Raw signing secret ('' leaves requests unsigned).
	 * @return bool True when saved; false when the URL was rejected.
	 */
	public static function save( string $url, string $secret ): bool {
		$clean_url = self::sanitize_url( $url );

		if ( '' !== trim( $url ) && '' === $clean_url ) {
			return false;
		}

		// Not autoloaded: read only on RSVP creation / cron delivery, and the
		// secret has no business in every page load's option cache.
		update_option( self::OPTION_URL, $clean_url, false );
		update_option( self::OPTION_SECRET, sanitize_text_field( $secret ), false );

		return true;
	}

	/**
	 * Schedules delivery for a newly created RSVP. Never performs network I/O
	 * on the request path.
	 *
	 * @param array<string,mixed> $rsvp     Created RSVP row.
	 * @param int                 $event_id Event post ID.
	 * @return void
	 */
	public static function on_rsvp_created( array $rsvp, int $event_id ): void {
		if ( ! self::enabled() ) {
			return;
		}

		$payload     = self::build_payload( $rsvp, $event_id );
		$delivery_id = wp_generate_uuid4();

		wp_schedule_single_event( time(), self::CRON_HOOK, array( $payload, 1, $delivery_id ) );
	}

	/**
	 * Builds the JSON payload sent to the webhook. Deliberately excludes the
	 * manage token and its hash — the automation endpoint has no business
	 * being able to cancel an attendee's booking.
	 *
	 * @param array<string,mixed> $rsvp     RSVP row.
	 * @param int                 $event_id Event post ID.
	 * @return array<string,mixed>
	 */
	public static function build_payload( array $rsvp, int $event_id ): array {
		$created = (string) ( $rsvp['created_at'] ?? '' );

		$payload = array(
			'event'       => 'rsvp.created',
			'event_id'    => $event_id,
			'event_name'  => (string) get_the_title( $event_id ),
			'rsvp_id'     => (int) ( $rsvp['id'] ?? 0 ),
			'name'        => (string) ( $rsvp['name'] ?? '' ),
			'email'       => (string) ( $rsvp['email'] ?? '' ),
			'rsvp_status' => (string) ( $rsvp['status'] ?? '' ),
			'guests'      => max( 1, (int) ( $rsvp['guests'] ?? 1 ) ),
			'created_at'  => '' !== $created ? (string) mysql2date( 'c', $created, false ) : gmdate( 'c' ),
			'site_url'    => home_url( '/' ),
		);

		$phone = (string) ( $rsvp['phone'] ?? '' );

		if ( '' !== $phone ) {
			$payload['phone'] = $phone;
		}

		$note = (string) ( $rsvp['attendee_note'] ?? '' );

		if ( '' !== $note ) {
			$payload['note'] = $note;
		}

		/**
		 * Filters the outbound RSVP webhook payload before it is queued.
		 *
		 * @param array<string,mixed> $payload  Default payload.
		 * @param array<string,mixed> $rsvp     RSVP row.
		 * @param int                 $event_id Event post ID.
		 */
		return (array) apply_filters( 'event_hub_webhook_payload', $payload, $rsvp, $event_id );
	}

	/**
	 * Performs one delivery attempt. On failure, schedules a retry with
	 * backoff until MAX_ATTEMPTS is reached.
	 *
	 * @param array<string,mixed> $payload     Payload built at RSVP time.
	 * @param int                 $attempt     1-based attempt number.
	 * @param string              $delivery_id Stable ID across retries.
	 * @return bool True when the endpoint answered 2xx.
	 */
	public static function deliver( array $payload, int $attempt = 1, string $delivery_id = '' ): bool {
		$url = self::url();

		if ( '' === $url ) {
			return false;
		}

		$body = wp_json_encode( $payload );

		if ( ! is_string( $body ) ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- delivery failures must be observable; never log the payload (PII).
			error_log( sprintf( '[event-hub] Webhook payload could not be JSON-encoded (delivery %s).', $delivery_id ) );
			return false;
		}

		$headers = array(
			'Content-Type'         => 'application/json',
			'User-Agent'           => 'EventHub/' . EVENT_HUB_VERSION,
			'X-Event-Hub-Event'    => (string) ( $payload['event'] ?? 'rsvp.created' ),
			'X-Event-Hub-Delivery' => $delivery_id,
		);

		$secret = self::secret();

		if ( '' !== $secret ) {
			$headers['X-Event-Hub-Signature'] = 'sha256=' . hash_hmac( 'sha256', $body, $secret );
		}

		$response = wp_remote_post(
			$url,
			array(
				'timeout'     => self::TIMEOUT,
				'redirection' => 0,
				'headers'     => $headers,
				'body'        => $body,
				'data_format' => 'body',
			)
		);

		$code = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );

		if ( ! is_wp_error( $response ) && $code >= 200 && $code < 300 ) {
			return true;
		}

		$reason = is_wp_error( $response )
			? $response->get_error_message()
			: 'HTTP ' . $code;

		// Never log the payload: it contains attendee PII.
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- delivery failures must be observable without leaking PII.
		error_log(
			sprintf(
				'[event-hub] Webhook delivery %s failed (attempt %d/%d): %s',
				$delivery_id,
				$attempt,
				self::MAX_ATTEMPTS,
				$reason
			)
		);

		if ( $attempt < self::MAX_ATTEMPTS ) {
			$delay = self::RETRY_DELAYS[ $attempt - 1 ] ?? 900;

			wp_schedule_single_event(
				time() + $delay,
				self::CRON_HOOK,
				array( $payload, $attempt + 1, $delivery_id )
			);
		}

		return false;
	}
}
