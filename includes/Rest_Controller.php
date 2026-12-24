<?php
/**
 * REST controller for the event-hub/v1 namespace.
 *
 * @package event-hub
 */

declare( strict_types=1 );

namespace EventHub;

use WP_Error;
use WP_HTTP_Response;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Thin REST layer over Rsvp_Repository. Validates + sanitizes every parameter
 * server-side; never trusts the client (docs/API.md, docs/THREAT-MODEL.md).
 */
final class Rest_Controller {

	/**
	 * REST namespace.
	 *
	 * @var string
	 */
	public const NAMESPACE_V1 = 'event-hub/v1';

	/**
	 * Max RSVP POSTs per IP per window.
	 *
	 * @var int
	 */
	private const RATE_LIMIT_MAX = 10;

	/**
	 * Rate-limit window in seconds.
	 *
	 * @var int
	 */
	private const RATE_LIMIT_WINDOW = 600;

	/**
	 * Repository dependency.
	 *
	 * @var Rsvp_Repository
	 */
	private Rsvp_Repository $repository;

	/**
	 * ICS exporter dependency.
	 *
	 * @var Ics_Exporter
	 */
	private Ics_Exporter $ics;

	/**
	 * Constructor.
	 *
	 * @param Rsvp_Repository|null $repository Optional repository (tests).
	 */
	public function __construct( ?Rsvp_Repository $repository = null ) {
		$this->repository = $repository ?? new Rsvp_Repository();
		$this->ics        = new Ics_Exporter();
	}

	/**
	 * Registers every route. Called from rest_api_init.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE_V1,
			'/rsvp',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'create_rsvp' ),
				'permission_callback' => array( $this, 'rsvp_permission' ),
				'args'                => array(
					'eventId' => array(
						'required'          => true,
						'type'              => 'integer',
						'sanitize_callback' => static fn ( $value ): int => absint( $value ),
						'validate_callback' => static fn ( $value ): bool => is_numeric( $value ) && (int) $value > 0,
					),
					'name'    => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => static fn ( $value ): string => self::normalize_name( (string) $value ),
						'validate_callback' => static fn ( $value ): bool => '' !== self::normalize_name( (string) $value ),
					),
					'email'   => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => static fn ( $value ): string => (string) sanitize_email( (string) $value ),
						'validate_callback' => static fn ( $value ): bool => '' !== sanitize_email( (string) $value ) && false !== is_email( sanitize_email( (string) $value ) ),
					),
					'status'  => array(
						'required'          => false,
						'default'           => 'going',
						'type'              => 'string',
						'enum'              => array( 'going', 'waitlist' ),
						'sanitize_callback' => static fn ( $value ): string => (string) sanitize_key( (string) $value ),
					),
					'guests'  => array(
						'required'          => false,
						'default'           => 1,
						'type'              => 'integer',

						/*
						 * Seats per row (ROADMAP 2.3), 1..MAX_GUESTS: the min
						 * is 1 so a party never silently books 0 seats (which
						 * would under-count against capacity).
						 */
						'sanitize_callback' => static fn ( $value ): int => min( Rsvp_Repository::MAX_GUESTS, max( 1, absint( $value ) ) ),
					),

					/*
					 * DB 1.7.0 optional attendee fields: plain contact/value
					 * strings — no phone-pattern gate (legitimate formats are
					 * too varied; the storage caps are the gate, repository
					 * side 400s past them).
					 */
					'phone'   => array(
						'required'          => false,
						'default'           => '',
						'type'              => 'string',
						'sanitize_callback' => static fn ( $value ): string => (string) sanitize_text_field( (string) $value ),
					),
					'note'    => array(
						'required'          => false,
						'default'           => '',
						'type'              => 'string',
						'sanitize_callback' => static fn ( $value ): string => (string) sanitize_textarea_field( (string) $value ),
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/events',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'list_events' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'categories' => array(
						'required'          => false,
						'type'              => 'string',
						'sanitize_callback' => static fn ( $value ): string => (string) sanitize_text_field( (string) $value ),
					),
					'tags'       => array(
						'required'          => false,
						'type'              => 'string',
						'sanitize_callback' => static fn ( $value ): string => (string) sanitize_text_field( (string) $value ),
					),
					'search'     => array(
						'required'          => false,
						'type'              => 'string',
						'sanitize_callback' => static fn ( $value ): string => (string) sanitize_text_field( (string) $value ),
					),
					'month'      => array(
						'required'          => false,
						'type'              => 'string',
						// Loose here; the builder's YYYY-MM regex is the gate
						// (invalid months degrade to "no month filter", same
						// tolerance as the GET form path).
						'sanitize_callback' => static fn ( $value ): string => (string) sanitize_text_field( (string) $value ),
					),
					'venue'      => array(
						'required'          => false,
						'type'              => 'string',
						// Digits = linked venue ID; free text = legacy name
						// filter. Trim happens in the builder.
						'sanitize_callback' => static fn ( $value ): string => (string) sanitize_text_field( (string) $value ),
					),
					'perPage'    => array(
						'required'          => false,
						'default'           => 10,
						'type'              => 'integer',
						'sanitize_callback' => static fn ( $value ): int => absint( $value ),
						'validate_callback' => static fn ( $value ): bool => is_numeric( $value ) && (int) $value >= 1 && (int) $value <= 50,
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/events/(?P<id>[0-9]+)/counts',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'event_counts' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'id' => array(
						'required'          => true,
						'type'              => 'integer',
						'sanitize_callback' => static fn ( $value ): int => absint( $value ),
					),
				),
			)
		);

		/*
		 * Online URL routes (5.6, VIRTUAL-EVENTS): the URL is a bearer-style
		 * secret (joining link for a virtual event). It lives in
		 * `_eh_online_url` — the underscore keeps it out of /wp/v2 reads via
		 * core's protected-meta rule — and moves ONLY over these routes:
		 * editors write it, the manage page (token bears the identity proof)
		 * may read it. Anonymous /wp/v2 readers see, at most, that the event
		 * IS virtual (`virtual: true` on serialize_public), never where.
		 */
		register_rest_route(
			self::NAMESPACE_V1,
			'/events/(?P<id>[0-9]+)/online-url',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_online_url' ),
					// The entitlement judge is the callback's token→row check
					// (going row bound to this event); no capability applies —
					// attendees are not WP users (T16 model).
					'permission_callback' => '__return_true',
					'args'                => array(
						'id'    => array(
							'required'          => true,
							'type'              => 'integer',
							'sanitize_callback' => static fn ( $value ): int => absint( $value ),
						),
						// The manage token proves the reader owns an RSVP row.
						'token' => array(
							'required'          => true,
							'type'              => 'string',
							'sanitize_callback' => static fn ( $value ): string => (string) sanitize_text_field( (string) $value ),
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_online_url' ),
					'permission_callback' => array( $this, 'editor_permission' ),
					'args'                => array(
						'id'  => array(
							'required'          => true,
							'type'              => 'integer',
							'sanitize_callback' => static fn ( $value ): int => absint( $value ),
						),
						'url' => array(
							'required'          => true,
							'type'              => 'string',
							'sanitize_callback' => static fn ( $value ): string => (string) sanitize_text_field( (string) $value ),
						),
					),
				),
			)
		);

		// Editor read (the panel seed): capability-gated, NO token — editors
		// may always see their own event's secret. Separate path from the
		// attendee GET so the token route's callback contract stays uniform.
		register_rest_route(
			self::NAMESPACE_V1,
			'/events/(?P<id>[0-9]+)/online-url-editor',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_online_url_editor' ),
				'permission_callback' => array( $this, 'editor_permission' ),
				'args'                => array(
					'id' => array(
						'required'          => true,
						'type'              => 'integer',
						'sanitize_callback' => static fn ( $value ): int => absint( $value ),
					),
				),
			)
		);

		// §5B admin compose: email the event's attendees. Organizer-gated
		// (same capability as the list route). One wp_mail per recipient —
		// no shared To/Bcc header, addresses never leak between attendees.
		register_rest_route(
			self::NAMESPACE_V1,
			'/events/(?P<id>[0-9]+)/email',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'send_event_email' ),
				'permission_callback' => array( $this, 'admin_permission' ),
				'args'                => array(
					'id'       => array(
						'required'          => true,
						'type'              => 'integer',
						'sanitize_callback' => static fn ( $value ): int => absint( $value ),
					),
					'subject'  => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => static fn ( $value ): string => (string) sanitize_text_field( (string) $value ),
					),
					'message'  => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => static fn ( $value ): string => (string) sanitize_textarea_field( (string) $value ),
					),
					'audience' => array(
						'required'          => false,
						'default'           => 'all',
						'type'              => 'string',
						'enum'              => array( 'going', 'waitlist', 'all' ),
						'sanitize_callback' => static fn ( $value ): string => (string) sanitize_key( (string) $value ),
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/events/(?P<id>[0-9]+)/check-in/qr',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'check_in_by_qr' ),
				'permission_callback' => array( $this, 'admin_permission' ),
				'args'                => array(
					'id'   => array(
						'required'          => true,
						'type'              => 'integer',
						'sanitize_callback' => static fn ( $value ): int => absint( $value ),
					),
					'code' => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => static fn ( $value ): string => (string) sanitize_text_field( (string) $value ),
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/events/(?P<id>[0-9]+)/check-in',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'check_in_by_phone' ),
				'permission_callback' => array( $this, 'admin_permission' ),
				'args'                => array(
					'id'    => array(
						'required'          => true,
						'type'              => 'integer',
						'sanitize_callback' => static fn ( $value ): int => absint( $value ),
					),
					'phone' => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => static fn ( $value ): string => (string) sanitize_text_field( (string) $value ),
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/rsvps',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'list_rsvps' ),
				'permission_callback' => array( $this, 'admin_permission' ),
				'args'                => array(
					'eventId' => array(
						'required'          => false,
						'type'              => 'integer',
						'sanitize_callback' => static fn ( $value ): int => absint( $value ),
					),
					'page'    => array(
						'required'          => false,
						'default'           => 1,
						'type'              => 'integer',
						'sanitize_callback' => static fn ( $value ): int => absint( $value ),
					),
					'perPage' => array(
						'required'          => false,
						'default'           => 20,
						'type'              => 'integer',
						'sanitize_callback' => static fn ( $value ): int => absint( $value ),
					),
					'status'  => array(
						'required'          => false,
						'type'              => 'string',
						'enum'              => array( 'going', 'waitlist', '' ),
						'sanitize_callback' => static fn ( $value ): string => (string) sanitize_key( (string) $value ),
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/rsvps/(?P<id>[0-9]+)',
			array(
				'methods'             => WP_REST_Server::DELETABLE,
				'callback'            => array( $this, 'delete_rsvp' ),
				'permission_callback' => array( $this, 'admin_permission' ),
				'args'                => array(
					'id' => array(
						'required'          => true,
						'type'              => 'integer',
						'sanitize_callback' => static fn ( $value ): int => absint( $value ),
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/rsvps/(?P<id>[0-9]+)/check-in',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'check_in_rsvp' ),
				'permission_callback' => array( $this, 'admin_permission' ),
				'args'                => array(
					'id'        => array(
						'required'          => true,
						'type'              => 'integer',
						'sanitize_callback' => static fn ( $value ): int => absint( $value ),
					),
					'checkedIn' => array(
						'required'          => false,
						'default'           => true,
						'type'              => 'boolean',
						'sanitize_callback' => static fn ( $value ): bool => (bool) rest_sanitize_boolean( is_scalar( $value ) ? $value : true ),
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/rsvps/(?P<id>[0-9]+)/promote',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'promote_rsvp' ),
				'permission_callback' => array( $this, 'admin_permission' ),
				'args'                => array(
					'id' => array(
						'required'          => true,
						'type'              => 'integer',
						'sanitize_callback' => static fn ( $value ): int => absint( $value ),
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/rsvp/cancel',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'cancel_rsvp' ),
				// Token-only authorization (THREAT-MODEL T16): the bearer token
				// IS the credential for this anonymous route — a cookie nonce
				// is meaningless without a session, so the permission callback
				// resolves the row from the token instead of checking caps.
				'permission_callback' => array( $this, 'cancel_permission' ),
				'args'                => array(
					'token' => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => static fn ( $value ): string => sanitize_text_field( is_string( $value ) ? $value : '' ),
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/event/(?P<id>[0-9]+)/calendar\.ics',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'single_ics' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'id' => array(
						'required'          => true,
						'type'              => 'integer',
						'sanitize_callback' => static fn ( $value ): int => absint( $value ),
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/events/calendar\.ics',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'all_ics' ),
				'permission_callback' => '__return_true',
			)
		);

		// WP_Error data is never promoted to response headers by core, so the
		// 429 Retry-After header is attached at serve time; ICS bodies are
		// echoed raw there too (text/calendar must not be JSON-encoded).
		add_filter(
			'rest_pre_serve_request',
			array( $this, 'maybe_send_retry_after' ),
			10,
			4
		);
		add_filter(
			'rest_pre_serve_request',
			array( $this, 'maybe_serve_raw' ),
			10,
			4
		);
	}

	/**
	 * Sends `Retry-After` when the served response is an eh_rate_limited 429.
	 *
	 * @param bool             $served  Whether the request was already served.
	 * @param WP_HTTP_Response $result  Result to send to the client.
	 * @param WP_REST_Request  $request Request used.
	 * @param WP_REST_Server   $server  Server instance.
	 * @return bool
	 */
	public function maybe_send_retry_after( bool $served, $result, $request, $server ): bool {
		unset( $request, $server );

		if ( $served || ! $result instanceof WP_REST_Response ) {
			return $served;
		}

		if ( 429 !== $result->get_status() ) {
			return $served;
		}

		$data = $result->get_data();

		if ( ! is_array( $data ) || 'eh_rate_limited' !== ( $data['code'] ?? '' ) ) {
			return $served;
		}

		$data_obj = $data['data'] ?? array();

		$retry_after = is_array( $data_obj ) ? absint( $data_obj['retryAfter'] ?? self::RATE_LIMIT_WINDOW ) : self::RATE_LIMIT_WINDOW;

		$this->ics->send_header( 'Retry-After', (string) max( 1, $retry_after ) );

		return $served;
	}

	/**
	 * Serves marked ICS responses raw: body bytes verbatim (CRLF intact)
	 * instead of JSON-encoded by the REST server.
	 *
	 * @param bool             $served  Whether the request was already served.
	 * @param WP_HTTP_Response $result  Result to send to the client.
	 * @param WP_REST_Request  $request Request used.
	 * @param WP_REST_Server   $server  Server instance.
	 * @return bool True when the ICS body was echoed here.
	 */
	public function maybe_serve_raw( bool $served, $result, $request, $server ): bool {
		unset( $request, $server );

		if ( $served || ! $result instanceof WP_REST_Response ) {
			return $served;
		}

		if ( 'ics' !== ( $result->get_headers()['X-Event-Hub-Raw'] ?? '' ) ) {
			return $served;
		}

		echo (string) $result->get_data(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- raw text/calendar payload, escaped at generation (Ics_Exporter).

		return true;
	}

	/**
	 * Permission callback for POST /rsvp.
	 *
	 * CSRF guard (docs/THREAT-MODEL.md T4): when cookies are present we require
	 * a valid `wp_rest` nonce; cookie-less (stateless) clients proceed and are
	 * covered by the IP rate limit instead.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return bool|WP_Error
	 */
	public function rsvp_permission( WP_REST_Request $request ) {
		if ( empty( $_COOKIE ) ) {
			return true;
		}

		$nonce = $request->get_header( 'X-WP-Nonce' );

		if ( ! is_string( $nonce ) || '' === $nonce ) {
			$param = $request->get_param( '_wpnonce' );
			$nonce = is_string( $param ) ? $param : '';
		}

		if ( '' === $nonce || false === wp_verify_nonce( $nonce, 'wp_rest' ) ) {
			return new WP_Error(
				'eh_rest_cookie_invalid',
				__( 'Cookie check failed: a valid REST nonce is required.', 'event-hub' ),
				array( 'status' => 403 )
			);
		}

		return true;
	}

	/**
	 * Permission callback for gated routes (docs/DECISIONS.md #2).
	 *
	 * @return bool|WP_Error
	 */
	public function admin_permission() {
		if ( ! current_user_can( 'edit_others_posts' ) ) {
			return new WP_Error(
				'rest_forbidden',
				__( 'You are not allowed to manage RSVPs.', 'event-hub' ),
				array( 'status' => 403 )
			);
		}

		return true;
	}

	/**
	 * Editor gate for the online-URL write (5.6): the same capability that
	 * guards the event post's other meta (map_meta_cap resolves per post in
	 * the callback's own event check).
	 *
	 * @return true|WP_Error
	 */
	public function editor_permission() {
		if ( ! current_user_can( 'edit_posts' ) ) {
			return new WP_Error(
				'rest_forbidden',
				__( 'You are not allowed to edit events.', 'event-hub' ),
				array( 'status' => 403 )
			);
		}

		return true;
	}

	/**
	 * POST /rsvp.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_rsvp( WP_REST_Request $request ) {
		$params = $this->request_params( $request );

		$event_id = absint( $params['eventId'] ?? 0 );

		if ( $event_id < 1 ) {
			return new WP_Error( 'eh_missing_param', __( 'A valid eventId is required.', 'event-hub' ), array( 'status' => 400 ) );
		}

		$named = $params['name'] ?? '';

		if ( ! is_string( $named ) || '' === self::normalize_name( $named ) ) {
			return new WP_Error( 'eh_invalid_name', __( 'Please provide a name of 1 to 100 characters.', 'event-hub' ), array( 'status' => 400 ) );
		}

		$raw_email = $params['email'] ?? '';

		if ( ! is_string( $raw_email ) || '' === sanitize_email( $raw_email ) || false === is_email( sanitize_email( $raw_email ) ) ) {
			return new WP_Error( 'eh_invalid_email', __( 'Please provide a valid email address.', 'event-hub' ), array( 'status' => 400 ) );
		}

		$status = $params['status'] ?? 'going';

		if ( ! is_string( $status ) || ! in_array( $status, array( 'going', 'waitlist' ), true ) ) {
			return new WP_Error( 'eh_invalid_status', __( 'Status must be either going or waitlist.', 'event-hub' ), array( 'status' => 400 ) );
		}

		// Form-guard checks run BEFORE the rate limit: a scripted flood should
		// burn the honeypot/token 400s, not the IP's 10-post budget (T15).
		if ( Form_Guard::is_bot_honeypot( $params[ Form_Guard::HONEYPOT_PARAM ] ?? null ) ) {
			return new WP_Error( 'eh_honeypot', __( 'RSVP could not be saved.', 'event-hub' ), array( 'status' => 400 ) );
		}

		$token    = $params[ Form_Guard::TOKEN_PARAM ] ?? null;
		$verified = Form_Guard::verify_token( is_string( $token ) ? $token : '', $event_id );

		if ( true !== $verified ) {
			return $verified;
		}

		$limited = $this->rate_limit_check();

		if ( $limited instanceof WP_Error ) {
			return $limited;
		}

		$result = $this->repository->create(
			self::normalize_name( $named ),
			(string) sanitize_email( $raw_email ),
			$status,
			$event_id,
			isset( $params['guests'] ) ? absint( $params['guests'] ) : 1,
			is_string( $params['phone'] ?? null ) ? (string) $params['phone'] : '',
			is_string( $params['note'] ?? null ) ? (string) $params['note'] : ''
		);

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		// Confirmation email is opt-in and never load-bearing: a send
		// failure (or a dead mail host — 10s phpmailer timeout) must not
		// turn a persisted RSVP into an error response (DECISIONS #39).
		if ( isset( $result['manage_token'] ) && is_string( $result['manage_token'] ) && '' !== $result['manage_token'] ) {
			Notifier::send_confirmation( $result['rsvp'], $event_id, $result['manage_token'] );
		}

		/**
		 * A new RSVP row was persisted (ROADMAP 5.2). Fired after the write
		 * commits and outside any lock; listeners may email/log freely.
		 *
		 * @param array<string,mixed> $rsvp     The created RSVP row.
		 * @param int                 $event_id Event post ID.
		 */
		do_action( 'event_hub_rsvp_created', $result['rsvp'], $event_id );

		/*
		 * ROADMAP 5A.1: return the raw manage token ONCE, to its creator.
		 * This is the manage-by-default fix — with confirmations OFF (the
		 * default), the confirmation mail never carries the token, so the
		 * 201 body is the only channel the attendee has. The response goes
		 * to the submitter alone (creator-only by construction); nothing
		 * logs response bodies, and the token is not email/personal data.
		 * Absent when the row was created without a token (confirmations
		 * have never been on), or on promoted/duplicate replays where
		 * create() returns no fresh token.
		 */
		$manage_token = isset( $result['manage_token'] ) && is_string( $result['manage_token'] ) && '' !== $result['manage_token']
			? $result['manage_token']
			: null;

		return new WP_REST_Response(
			array(
				// Public 201 body: counts only + non-PII rsvp echo (docs/API.md).
				'rsvp'        => $this->serialize_public_rsvp( $result['rsvp'] ),
				'counts'      => $result['counts'],
				// One-time manage credential for the creator (5A.1).
				'manageToken' => $manage_token,
			),
			201
		);
	}

	/**
	 * Public rsvp echo for the 201 body: never includes the email (PII rule).
	 *
	 * @param array<string,mixed> $row Repository row.
	 * @return array<string,mixed>
	 */
	private function serialize_public_rsvp( array $row ): array {
		return array(
			'id'        => (int) ( $row['id'] ?? 0 ),
			'eventId'   => (int) ( $row['event_id'] ?? 0 ),
			'name'      => (string) ( $row['name'] ?? '' ),
			'status'    => (string) ( $row['status'] ?? '' ),
			'guests'    => isset( $row['guests'] ) ? max( 1, (int) $row['guests'] ) : 1,
			'createdAt' => self::to_iso8601( (string) ( $row['created_at'] ?? '' ) ),
		);
	}

	/**
	 * Permission callback for POST /rsvp/cancel (THREAT-MODEL T16): the route
	 * takes no ID from the client — the token resolves the row. Invalid or
	 * unknown tokens are rejected before the callback runs.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return true|WP_Error
	 */
	public function cancel_permission( WP_REST_Request $request ) {
		$params = $this->request_params( $request );
		$token  = is_string( $params['token'] ?? null ) ? trim( (string) $params['token'] ) : '';

		if ( '' === $token ) {
			return new WP_Error( 'eh_manage_missing', __( 'This management link is not valid.', 'event-hub' ), array( 'status' => 400 ) );
		}

		if ( null === ( new Rsvp_Repository() )->find_by_token( $token ) ) {
			return new WP_Error( 'eh_manage_invalid', __( 'This management link is not valid.', 'event-hub' ), array( 'status' => 404 ) );
		}

		return true;
	}

	/**
	 * POST /rsvp/cancel { token } (ROADMAP §2.1). Cancels the token's RSVP
	 * via delete_and_promote(), so waitlist promotion and the
	 * event_hub_rsvp_promoted action behave exactly as for admin deletes.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function cancel_rsvp( WP_REST_Request $request ) {
		$params = $this->request_params( $request );
		$token  = is_string( $params['token'] ?? null ) ? trim( (string) $params['token'] ) : '';

		$repository = new Rsvp_Repository();
		$row        = $repository->find_by_token( $token );

		if ( null === $row ) {
			return new WP_Error( 'eh_manage_invalid', __( 'This management link is not valid.', 'event-hub' ), array( 'status' => 404 ) );
		}

		$result = $repository->delete_and_promote( (int) $row['id'] );

		if ( $result instanceof WP_Error || null === $result['deleted'] ) {
			// Pre-checked a moment ago; a vanished row or DB failure here is
			// genuinely exceptional — surface 404 / 500, not a silent 200.
			if ( $result instanceof WP_Error ) {
				return $result;
			}

			return new WP_Error( 'eh_manage_invalid', __( 'This management link is not valid.', 'event-hub' ), array( 'status' => 404 ) );
		}

		return new WP_REST_Response(
			array(
				'cancelled' => true,
				'promoted'  => $result['promoted']
					? $this->serialize_public_rsvp( $result['promoted'] )
					: null,
				'counts'    => $repository->counts( (int) $row['event_id'] ),
			),
			200
		);
	}

	/**
	 * GET /events.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response
	 */
	public function list_events( WP_REST_Request $request ): WP_REST_Response {
		$params   = $this->request_params( $request );
		$per_page = isset( $params['perPage'] ) ? absint( $params['perPage'] ) : 10;
		$per_page = min( 50, max( 1, $per_page ) );

		$categories = array();

		if ( isset( $params['categories'] ) && is_string( $params['categories'] ) && '' !== $params['categories'] ) {
			$categories = array_filter( array_map( 'sanitize_title', explode( ',', $params['categories'] ) ) );
		}

		$tags = array();

		if ( isset( $params['tags'] ) && is_string( $params['tags'] ) && '' !== $params['tags'] ) {
			$tags = array_filter( array_map( 'sanitize_title', explode( ',', $params['tags'] ) ) );
		}

		// Shared builder with Render_Blocks::upcoming_events() (5.5): the
		// block and the API must agree on what "upcoming" and every filter
		// mean — these paths drifted once before (stage-4 BUG 1). Sanitizing
		// happens inside the builder; raw request values go in.
		$filters = array(
			'search' => isset( $params['search'] ) ? (string) $params['search'] : '',
			'month'  => isset( $params['month'] ) ? (string) $params['month'] : '',
			'venue'  => isset( $params['venue'] ) ? (string) $params['venue'] : '',
			'tags'   => $tags,
		);

		$query_args = Render_Blocks::upcoming_query_args( $per_page, $categories, $filters );

		$query  = new \WP_Query( $query_args );
		$now    = time();
		$events = array();

		foreach ( $query->posts as $post ) {
			$summary = Render_Blocks::summary( $post );

			// Sorting is start ASC; drop events whose end has already passed.
			$end_ts = $this->iso_to_timestamp( (string) $summary['end'] );

			if ( null !== $end_ts && $end_ts < $now ) {
				continue;
			}

			// Per-event timezone: the SQL month clause is a widened
			// superset, so the exact month check re-runs here (same helper
			// as the block — the two paths cannot drift).
			if ( ! Render_Blocks::summary_in_month( $summary, (string) ( $params['month'] ?? '' ) ) ) {
				continue;
			}

			$events[] = $this->serialize_public( $summary );
		}

		$total = Render_Blocks::upcoming_count( $categories, $filters );

		$response = new WP_REST_Response( $events, 200 );
		// Same total the server-rendered "Showing X of Y" line uses, so the
		// client filter explains the per-page cap instead of misreporting it.
		$response->header( 'X-WP-Total', (string) $total );

		return $response;
	}

	/**
	 * GET /events/{id}/counts.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function event_counts( WP_REST_Request $request ) {
		$params   = $this->request_params( $request );
		$event_id = absint( $params['id'] ?? 0 );
		$event    = get_post( $event_id );

		if ( ! $event instanceof \WP_Post || 'eh_event' !== $event->post_type || 'publish' !== $event->post_status ) {
			return new WP_Error( 'eh_event_not_found', __( 'No such published event.', 'event-hub' ), array( 'status' => 404 ) );
		}

		return new WP_REST_Response(
			array(
				'eventId' => $event_id,
				'counts'  => $this->repository->counts( $event_id ),
			),
			200
		);
	}

	/**
	 * GET /events/{id}/online-url (5.6). The token must resolve to a GOING
	 * row on this event — waitlist holders and strangers get 403/404, never
	 * the URL. The exact error is deliberately uniform so probing cannot
	 * distinguish "no such event" from "not entitled".
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_online_url( WP_REST_Request $request ) {
		$params   = $this->request_params( $request );
		$event_id = absint( $params['id'] ?? 0 );
		$token    = (string) ( $params['token'] ?? '' );

		$attendee = new Rsvp_Repository();
		$row      = '' !== $token ? $attendee->find_by_token( $token ) : null;

		if (
			null === $row
			|| (int) ( $row['event_id'] ?? 0 ) !== $event_id
			|| 'going' !== ( $row['status'] ?? '' )
		) {
			return new WP_Error(
				'eh_online_forbidden',
				__( 'The online joining details are only available to confirmed attendees.', 'event-hub' ),
				array( 'status' => 403 )
			);
		}

		$event = get_post( $event_id );

		if ( ! $event instanceof \WP_Post || 'eh_event' !== $event->post_type ) {
			return new WP_Error( 'eh_event_not_found', __( 'No such published event.', 'event-hub' ), array( 'status' => 404 ) );
		}

		$url = Render_Blocks::online_url( $event_id );

		return new WP_REST_Response(
			array(
				'eventId'   => $event_id,
				'onlineUrl' => $url,
			),
			200
		);
	}

	/**
	 * POST /events/{id}/online-url { url } (5.6). Editor-gated write; the
	 * read-side gate (Render_Blocks::online_url) stays the validity judge —
	 * an implausible value may be SAVED but never renders (5A.4's twin
	 * discipline: too-varied URLs must not 400).
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_online_url( WP_REST_Request $request ) {
		$params   = $this->request_params( $request );
		$event_id = absint( $params['id'] ?? 0 );

		$event = get_post( $event_id );

		if ( ! $event instanceof \WP_Post || 'eh_event' !== $event->post_type ) {
			return new WP_Error( 'eh_event_not_found', __( 'No such published event.', 'event-hub' ), array( 'status' => 404 ) );
		}

		$url = trim( (string) ( $params['url'] ?? '' ) );

		update_post_meta( $event_id, '_eh_online_url', $url );

		return new WP_REST_Response(
			array(
				'eventId'   => $event_id,
				// The GATED value is echoed back so the editor sees what
				// attendees would get ('' when the saved string is junk).
				'onlineUrl' => Render_Blocks::online_url( $event_id ),
			),
			200
		);
	}

	/**
	 * GET /events/{id}/online-url-editor (5.6): the sidebar panel's seed
	 * read. Same gated value; capability handles the entitlement here (no
	 * token exists in an editor session).
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_online_url_editor( WP_REST_Request $request ) {
		$params   = $this->request_params( $request );
		$event_id = absint( $params['id'] ?? 0 );

		$event = get_post( $event_id );

		if ( ! $event instanceof \WP_Post || 'eh_event' !== $event->post_type ) {
			return new WP_Error( 'eh_event_not_found', __( 'No such published event.', 'event-hub' ), array( 'status' => 404 ) );
		}

		return new WP_REST_Response(
			array(
				'eventId'   => $event_id,
				'onlineUrl' => Render_Blocks::online_url( $event_id ),
			),
			200
		);
	}

	/**
	 * GET /rsvps.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function list_rsvps( WP_REST_Request $request ) {
		$params   = $this->request_params( $request );
		$event_id = isset( $params['eventId'] ) ? absint( $params['eventId'] ) : 0;

		if ( $event_id < 1 ) {
			return new WP_Error( 'eh_missing_event', __( 'The eventId parameter is required.', 'event-hub' ), array( 'status' => 400 ) );
		}

		$page     = max( 1, absint( $params['page'] ?? 1 ) );
		$per_page = min( 100, max( 1, absint( $params['perPage'] ?? 20 ) ) );
		$status   = isset( $params['status'] ) && is_string( $params['status'] ) ? $params['status'] : '';

		$result = $this->repository->list( $event_id, $per_page, ( $page - 1 ) * $per_page, $status );

		return new WP_REST_Response(
			array(
				'rsvps'      => array_map( array( $this, 'serialize_private' ), $result['rsvps'] ),
				'total'      => $result['total'],
				'totalPages' => (int) ceil( $result['total'] / $per_page ),
			),
			200
		);
	}

	/**
	 * POST /events/{id}/email — the §5B admin compose. Sends the organizer's
	 * message once per matching attendee row (one wp_mail each, never a
	 * shared header), batching through list() exactly like the CSV stream.
	 * Sends nothing without a non-empty subject AND body (the UI enforces
	 * this too; the API mirrors it so a stray empty call is a 400, not a
	 * silent no-op).
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function send_event_email( WP_REST_Request $request ) {
		$params   = $this->request_params( $request );
		$event_id = absint( $params['id'] ?? 0 );

		$event = 0 !== $event_id ? get_post( $event_id ) : null;

		if ( ! $event instanceof \WP_Post || 'eh_event' !== $event->post_type ) {
			return new WP_Error( 'eh_event_not_found', __( 'No such published event.', 'event-hub' ), array( 'status' => 404 ) );
		}

		$subject = is_string( $params['subject'] ?? null ) ? trim( (string) $params['subject'] ) : '';
		$body    = is_string( $params['message'] ?? null ) ? trim( (string) $params['message'] ) : '';

		if ( '' === $subject || '' === $body ) {
			return new WP_Error( 'eh_missing_message', __( 'Both a subject and a message are required.', 'event-hub' ), array( 'status' => 400 ) );
		}

		$audience = is_string( $params['audience'] ?? null ) ? (string) $params['audience'] : 'all';
		$status   = in_array( $audience, array( 'going', 'waitlist' ), true ) ? $audience : '';

		$per_page = 500;
		$offset   = 0;
		$sent     = 0;
		$skipped  = 0;
		$total    = 0;

		while ( true ) {
			$result = $this->repository->list( $event_id, $per_page, $offset, $status );

			if ( array() === $result['rsvps'] ) {
				break;
			}

			foreach ( $result['rsvps'] as $rsvp ) {
				++$total;

				if ( Notifier::send_broadcast( $rsvp, $event_id, $subject, $body ) ) {
					++$sent;
				} else {
					++$skipped;
				}
			}

			$offset += count( $result['rsvps'] );

			if ( count( $result['rsvps'] ) < $per_page ) {
				break;
			}
		}

		return new WP_REST_Response(
			array(
				'sent'    => $sent,
				'skipped' => $skipped,
				'total'   => $total,
			),
			200
		);
	}

	/**
	 * POST /events/{id}/check-in/qr (UF-06). Resolves an opaque `checkin_code`
	 * (`eh1:<24-hex>` or `<24-hex>`) scoped to the event — NEVER matches
	 * `manage_token`. Rejects waitlisted guests with 409 `eh_not_going`, and
	 * reports repeat scans with `alreadyCheckedIn: true` without overwriting
	 * the original timestamp.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function check_in_by_qr( WP_REST_Request $request ) {
		$params   = $this->request_params( $request );
		$event_id = absint( $params['id'] ?? 0 );
		$event    = 0 !== $event_id ? get_post( $event_id ) : null;

		if ( ! $event instanceof \WP_Post || 'eh_event' !== $event->post_type ) {
			return new WP_Error( 'eh_event_not_found', __( 'No such published event.', 'event-hub' ), array( 'status' => 404 ) );
		}

		$raw_code = is_string( $params['code'] ?? null ) ? (string) $params['code'] : '';

		if ( '' === trim( $raw_code ) ) {
			return new WP_Error( 'eh_missing_code', __( 'A check-in code is required.', 'event-hub' ), array( 'status' => 400 ) );
		}

		$row = $this->repository->find_by_checkin_code( $raw_code, $event_id );

		if ( null === $row ) {
			return new WP_Error( 'eh_code_not_found', __( 'No attendee matches that check-in code for this event.', 'event-hub' ), array( 'status' => 404 ) );
		}

		if ( 'going' !== ( $row['status'] ?? '' ) ) {
			return new WP_Error( 'eh_not_going', __( 'This attendee is on the waitlist, not confirmed.', 'event-hub' ), array( 'status' => 409 ) );
		}

		$outcome = $this->repository->check_in_once( (int) $row['id'] );

		if ( $outcome instanceof WP_Error ) {
			return $outcome;
		}

		if ( null === $outcome['row'] ) {
			return new WP_Error( 'eh_rsvp_not_found', __( 'No RSVP found with that ID.', 'event-hub' ), array( 'status' => 404 ) );
		}

		return new WP_REST_Response(
			array(
				'checkedIn'        => true,
				'alreadyCheckedIn' => $outcome['already_checked_in'],
				'rsvp'             => $this->serialize_private( $outcome['row'] ),
			),
			200
		);
	}

	/**
	 * POST /events/{id}/check-in — the §5B phone check-in desk. Resolves the
	 * phone to GOING rows digit-for-digit (find_by_phone); stamps the single
	 * match through the SAME set_checked_in() path the table button uses
	 * (same 2.2 contract: no lock, no capacity re-check — checked_in_at is
	 * dead weight in capacity math). Already-checked rows stamp idempotently
	 * (the UPDATE legal-no-op) and return the row, so re-typing a phone at
	 * the desk never errors.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function check_in_by_phone( WP_REST_Request $request ) {
		$params   = $this->request_params( $request );
		$event_id = absint( $params['id'] ?? 0 );

		$event = 0 !== $event_id ? get_post( $event_id ) : null;

		if ( ! $event instanceof \WP_Post || 'eh_event' !== $event->post_type ) {
			return new WP_Error( 'eh_event_not_found', __( 'No such published event.', 'event-hub' ), array( 'status' => 404 ) );
		}

		$phone = is_string( $params['phone'] ?? null ) ? (string) $params['phone'] : '';

		if ( '' === trim( $phone ) ) {
			return new WP_Error( 'eh_missing_phone', __( 'A phone number is required.', 'event-hub' ), array( 'status' => 400 ) );
		}

		$matches = $this->repository->find_by_phone( $event_id, $phone );
		$count   = count( $matches );

		if ( 0 === $count ) {
			return new WP_Error( 'eh_phone_not_found', __( 'No going attendee with that phone number.', 'event-hub' ), array( 'status' => 404 ) );
		}

		if ( $count > 1 ) {
			// Report, never guess: the desk picks in the table (the matches
			// are there, name + phone) and checks the right one manually.
			return new WP_Error(
				'eh_phone_ambiguous',
				__( 'More than one attendee shares this number — use the RSVP table to check them in.', 'event-hub' ),
				array(
					'status' => 409,
					'count'  => $count,
				)
			);
		}

		$updated = $this->repository->set_checked_in( (int) $matches[0]['id'], true );

		if ( $updated instanceof WP_Error ) {
			return $updated;
		}

		if ( ! is_array( $updated ) ) {
			return new WP_Error( 'eh_rsvp_not_found', __( 'No RSVP found with that ID.', 'event-hub' ), array( 'status' => 404 ) );
		}

		return new WP_REST_Response(
			array(
				'checkedIn' => true,
				'rsvp'      => $this->serialize_private( $updated ),
			),
			200
		);
	}

	/**
	 * DELETE /rsvps/{id}.
	 *
	 * Deletes the row and auto-promotes the earliest waitlist row when a
	 * going seat is free (docs/ROADMAP.md §1.3). Emails are admin-gated here;
	 * the promoted echo uses the private serializer.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete_rsvp( WP_REST_Request $request ) {
		$params = $this->request_params( $request );
		$id     = absint( $params['id'] ?? 0 );

		$result = $this->repository->delete_and_promote( $id );

		if ( $result instanceof WP_Error ) {
			return $result;
		}

		if ( null === $result['deleted'] ) {
			return new WP_Error( 'eh_rsvp_not_found', __( 'No RSVP found with that ID.', 'event-hub' ), array( 'status' => 404 ) );
		}

		return new WP_REST_Response(
			array(
				'deleted'  => true,
				'previous' => $this->serialize_private( $result['deleted'] ),
				'promoted' => isset( $result['promoted'] ) ? $this->serialize_private( $result['promoted'] ) : null,
			),
			200
		);
	}

	/**
	 * POST /rsvps/{id}/check-in (ROADMAP §2.2). Organizer-only attendance
	 * stamp; never touches `status` or any capacity state.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function check_in_rsvp( WP_REST_Request $request ) {
		$params   = $this->request_params( $request );
		$id       = absint( $params['id'] ?? 0 );
		$checked  = $params['checkedIn'] ?? true;
		$checked  = is_scalar( $checked ) ? (bool) rest_sanitize_boolean( $checked ) : true;
		$previous = $this->repository->get( $id );

		if ( null === $previous ) {
			return new WP_Error( 'eh_rsvp_not_found', __( 'No RSVP found with that ID.', 'event-hub' ), array( 'status' => 404 ) );
		}

		$result = $this->repository->set_checked_in( $id, $checked );

		if ( null === $result ) {
			// The stamp ran but the row vanished before read-back (concurrent
			// delete) — report it like the pre-check, not a silent 200.
			return new WP_Error( 'eh_rsvp_not_found', __( 'No RSVP found with that ID.', 'event-hub' ), array( 'status' => 404 ) );
		}

		if ( $result instanceof WP_Error ) {
			return $result;
		}

		return new WP_REST_Response(
			array(
				'updated' => true,
				'rsvp'    => $this->serialize_private( $result ),
			),
			200
		);
	}

	/**
	 * POST /rsvps/{id}/promote (ROADMAP 5.7). Manual waitlist promotion: the
	 * organizer's per-person "let them in" verb on top of the FIFO automatic
	 * path. The single guarded flip (and its eh_busy / eh_db_error handling)
	 * lives in the repository; the 5A.2 promotion notice rides the shared
	 * event_hub_rsvp_promoted action fired there, so the attendee mail
	 * behaves identically however the promotion happened.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function promote_rsvp( WP_REST_Request $request ) {
		$params = $this->request_params( $request );
		$id     = absint( $params['id'] ?? 0 );

		$result = $this->repository->promote( $id );

		if ( $result instanceof WP_Error ) {
			return $result;
		}

		return new WP_REST_Response(
			array(
				'promoted' => true,
				'rsvp'     => $this->serialize_private( $result ),
			),
			200
		);
	}

	/**
	 * GET /event/{id}/calendar.ics.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function single_ics( WP_REST_Request $request ) {
		$params   = $this->request_params( $request );
		$event_id = absint( $params['id'] ?? 0 );
		$event    = get_post( $event_id );

		if ( ! $event instanceof \WP_Post || 'eh_event' !== $event->post_type || 'publish' !== $event->post_status ) {
			return new WP_Error( 'eh_event_not_found', __( 'No such published event.', 'event-hub' ), array( 'status' => 404 ) );
		}

		$summary = Render_Blocks::summary( $event );

		// Past events leave the calendar (BUG 3) — same upcoming contract as
		// list_events() and the archive. Ended single events 404 with an
		// explicit code so calendar clients see why the feed shrank.
		if ( Ics_Exporter::has_ended( (string) $summary['end'] ) ) {
			return new WP_Error( 'eh_event_ended', __( 'This event has already ended.', 'event-hub' ), array( 'status' => 404 ) );
		}

		$response = new WP_REST_Response( $summary, 200 );

		return $this->ics->prepare_response( $response, array( $event_id ), 'event-' . $event_id . '.ics' );
	}

	/**
	 * GET /events/calendar.ics.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response
	 */
	public function all_ics( WP_REST_Request $request ): WP_REST_Response {
		unset( $request );

		// Upcoming-events contract (BUG 3): exclude ended events in SQL —
		// same meta_query as list_events(); a PHP-side filter would let past
		// events consume the calendar silently. No-end events stay included.
		$now_sql = current_time( 'mysql' );

		$ids = get_posts(
			array(
				'post_type'      => 'eh_event',
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'orderby'        => 'meta_value',
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- chronology sort on a bounded CPT.
				'meta_key'       => 'eh_start',
				'order'          => 'ASC',
				'no_found_rows'  => true,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- the upcoming filter IS the feature.
				'meta_query'     => array(
					'relation' => 'OR',
					array(
						'key'     => 'eh_end',
						'value'   => $now_sql,
						'compare' => '>=',
						'type'    => 'DATETIME',
					),
					array(
						'key'     => 'eh_end',
						'compare' => 'NOT EXISTS',
					),
				),
			)
		);

		$ids = array_map( 'absint', is_array( $ids ) ? $ids : array() );

		$response = new WP_REST_Response( null, 200 );

		return $this->ics->prepare_response( $response, $ids, 'events.ics' );
	}

	/**
	 * Merges the parameter sources in precedence order: JSON body (or
	 * form-encoded fallback) over query args, with URL regex captures first
	 * (they cannot be overridden by client bodies for path-identified routes).
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return array<string,mixed>
	 */
	private function request_params( WP_REST_Request $request ): array {
		$json = $request->get_json_params();

		$body = ( is_array( $json ) && array() !== $json )
			? $json
			: (array) $request->get_body_params();

		return array_merge(
			(array) $request->get_query_params(),
			$body,
			(array) $request->get_url_params()
		);
	}

	/**
	 * Normalizes a display name: trim, collapse internal whitespace, cap at 100
	 * characters, reject empty results.
	 *
	 * @param string $value Raw name.
	 * @return string
	 */
	public static function normalize_name( string $value ): string {
		$value = sanitize_text_field( $value );
		$value = (string) preg_replace( '/\s+/u', ' ', trim( $value ) );

		if ( strlen( $value ) > 100 ) {
			$value = (string) mb_substr( $value, 0, 100 );
		}

		return trim( $value );
	}

	/**
	 * Applies the per-IP rate limit on POST /rsvp (docs/API.md, THREAT-MODEL T8).
	 *
	 * @return true|WP_Error
	 */
	private function rate_limit_check() {
		// REMOTE_ADDR only (never X-Forwarded-For, THREAT-MODEL T8). Not
		// user-controlled text: hashed into the transient key as-is.
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['REMOTE_ADDR'] ) ) : '';

		if ( '' === $ip ) {
			return true;
		}

		$key   = 'eh_rl_' . md5( $ip );
		$count = (int) get_transient( $key );

		if ( $count >= self::RATE_LIMIT_MAX ) {
			$error = new WP_Error(
				'eh_rate_limited',
				__( 'Too many RSVP attempts. Please try again later.', 'event-hub' ),
				array(
					'status'     => 429,
					'retryAfter' => self::RATE_LIMIT_WINDOW,
				)
			);

			return $error;
		}

		set_transient( $key, $count + 1, self::RATE_LIMIT_WINDOW );

		return true;
	}

	/**
	 * Public serializer: counts + rsvpOpen only, never emails (T7).
	 *
	 * @param array<string,mixed> $summary Render_Blocks::summary() output.
	 * @return array<string,mixed>
	 */
	private function serialize_public( array $summary ): array {
		return array(
			'id'            => (int) $summary['id'],
			'title'         => (string) $summary['title'],
			// Client-rendered filter cards link with this (a missing value
			// produced "undefined" hrefs); it is public post data, not PII.
			'permalink'     => (string) $summary['permalink'],
			'excerpt'       => (string) $summary['excerpt'],
			'start'         => (string) $summary['start'],
			'end'           => (string) $summary['end'],
			'venue'         => (string) $summary['venue'],
			'venueUrl'      => (string) ( $summary['venueUrl'] ?? '' ),
			'organizer'     => (string) ( $summary['organizer'] ?? '' ),
			'organizerUrl'  => (string) ( $summary['organizerUrl'] ?? '' ),
			'capacity'      => $summary['capacity'],
			'counts'        => $summary['counts'],
			'categories'    => $summary['categories'],
			'categoryNames' => (array) $summary['category_names'],
			'tags'          => (array) ( $summary['tags'] ?? array() ),
			'tagNames'      => (array) ( $summary['tag_names'] ?? array() ),
			'rsvpOpen'      => (bool) $summary['rsvpOpen'],
			'status'        => (string) $summary['status'],
			// 5.6: the FACT that joining happens online is public (cards can
			// badge it); the URL itself never rides a public serializer.
			'virtual'       => (bool) Render_Blocks::is_virtual( (int) $summary['id'] ),
		);
	}

	/**
	 * Gated serializer: includes email (docs/API.md GET /rsvps).
	 *
	 * @param array<string,mixed> $row Repository row.
	 * @return array<string,mixed>
	 */
	private function serialize_private( array $row ): array {
		return array(
			'id'          => (int) ( $row['id'] ?? 0 ),
			'eventId'     => (int) ( $row['event_id'] ?? 0 ),
			'name'        => (string) ( $row['name'] ?? '' ),
			'email'       => (string) ( $row['email'] ?? '' ),
			'status'      => (string) ( $row['status'] ?? '' ),
			'guests'      => isset( $row['guests'] ) ? max( 1, (int) $row['guests'] ) : 1,
			// DB 1.7.0: null = not given ('' never stores).
			'phone'       => (string) ( $row['phone'] ?? '' ),
			'note'        => (string) ( $row['attendee_note'] ?? '' ),
			'createdAt'   => self::to_iso8601( (string) ( $row['created_at'] ?? '' ) ),
			'checkedInAt' => isset( $row['checked_in_at'] )
				? self::to_iso8601( (string) $row['checked_in_at'] )
				: null,
		);
	}

	/**
	 * Converts a stored site-time DATETIME to an ISO 8601 UTC string.
	 *
	 * @param string $value Stored datetime.
	 * @return string
	 */
	public static function to_iso8601( string $value ): string {
		if ( '' === $value ) {
			return '';
		}

		$datetime = date_create_immutable_from_format( 'Y-m-d H:i:s', $value, wp_timezone() );

		if ( false === $datetime ) {
			return $value;
		}

		return $datetime->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'c' );
	}

	/**
	 * Parses an ISO 8601 string to a Unix timestamp.
	 *
	 * @param string $value ISO 8601 value.
	 * @return int|null
	 */
	private function iso_to_timestamp( string $value ): ?int {
		if ( '' === $value ) {
			return null;
		}

		try {
			return ( new \DateTimeImmutable( $value ) )->getTimestamp();
		} catch ( \Exception $e ) {
			return null;
		}
	}
}
