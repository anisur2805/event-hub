<?php
/**
 * Event Hub admin page — RSVP management screen.
 *
 * PHP registers the menu page and enqueues the React app (build/admin);
 * boot data travels via window.eventHubAdmin (inline script per
 * docs/ARCHITECTURE.md "Admin page seam").
 *
 * @package event-hub
 */

declare( strict_types=1 );

namespace EventHub;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Admin RSVP management screen (admin.php?page=event-hub-rsvps).
 */
final class Admin_Page {

	/**
	 * Menu slug; drives the enqueue hook check toplevel_page_{slug}.
	 *
	 * @var string
	 */
	private const SLUG = 'event-hub-rsvps';

	/**
	 * Registers the menu page. Called on admin_menu.
	 *
	 * @return void
	 */
	public function register(): void {
		add_menu_page(
			__( 'Event Hub RSVPs', 'event-hub' ),
			__( 'Event Hub', 'event-hub' ),
			'edit_others_posts',
			self::SLUG,
			array( $this, 'render' ),
			'dashicons-calendar',
			26
		);
	}

	/**
	 * Registers the confirmation-email toggle's admin-post handler. Called
	 * from Plugin::boot().
	 *
	 * @return void
	 */
	public function boot(): void {
		add_action( 'admin_post_eh_toggle_confirmations', array( $this, 'handle_toggle' ) );
	}

	/**
	 * Handles the settings toggle POST. Admin context => nonce AND
	 * capability checked (standard admin-post pair).
	 *
	 * @return void
	 */
	public function handle_toggle(): void {
		if ( ! current_user_can( 'edit_others_posts' ) ) {
			wp_die(
				esc_html__( 'You are not allowed to change this setting.', 'event-hub' ),
				esc_html__( 'Forbidden', 'event-hub' ),
				array( 'response' => 403 )
			);
		}

		check_admin_referer( 'eh_toggle_confirmations' );

		$enabled = isset( $_POST['event_hub_confirmations'] )
			? sanitize_key( wp_unslash( (string) $_POST['event_hub_confirmations'] ) )
			: '';

		update_option( Notifier::OPTION, 'on' === $enabled );

		$notify = isset( $_POST['event_hub_notifications'] )
			? sanitize_key( wp_unslash( (string) $_POST['event_hub_notifications'] ) )
			: '';

		// Organizer/cancel notices ride the same master switch as reminders:
		// one Notifications toggle governs all 5.2 email paths.
		update_option( Reminders::OPTION, 'on' === $notify );

		// §5B editable email copy: the settings tab posts the full map; the
		// reader sanitizes and drops empty pairs (empty field = built-in copy).
		$raw_copy = isset( $_POST['eh_email_copy'] ) && is_array( $_POST['eh_email_copy'] )
			? wp_unslash( $_POST['eh_email_copy'] ) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Email_Settings::save() sanitizes every value it keeps.
			: array();

		Email_Settings::save( $raw_copy );

		// Outbound webhook settings: an empty URL disables delivery; a
		// non-empty URL that fails http(s) validation leaves the stored pair
		// untouched and redirects with an error flag instead of a dead endpoint.
		$raw_webhook    = isset( $_POST['eh_webhook_url'] )
			? trim( (string) wp_unslash( $_POST['eh_webhook_url'] ) ) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Webhooks::save() validates and sanitizes the URL; raw input is needed to distinguish empty from invalid.
			: '';
		$webhook_secret = isset( $_POST['eh_webhook_secret'] )
			? sanitize_text_field( wp_unslash( (string) $_POST['eh_webhook_secret'] ) )
			: '';

		$webhook_saved = Webhooks::save( $raw_webhook, $webhook_secret );

		wp_safe_redirect(
			add_query_arg(
				array( 'eh_settings' => $webhook_saved ? 'saved' : 'invalid_webhook' ),
				admin_url( 'admin.php?page=' . self::SLUG )
			)
		);
		exit;
	}

	/**
	 * Enqueues the React app + boot data. Called on admin_enqueue_scripts.
	 *
	 * @param string $hook_suffix Current admin page hook.
	 * @return void
	 */
	public function enqueue_assets( string $hook_suffix ): void {
		if ( 'toplevel_page_' . self::SLUG !== $hook_suffix ) {
			return;
		}

		// The summary tab is server-rendered and carries no React app; the
		// bundle would only boot a mount point that is not printed there.
		if ( 'summary' === $this->current_tab() ) {
			return;
		}

		$script = EVENT_HUB_DIR . 'build/admin/index.js';

		// The admin build is produced by wp-scripts; without it the page
		// renders its container with a note instead of a fatal.
		if ( ! is_readable( $script ) ) {
			return;
		}

		// The .asset.php manifest is emitted next to the entry by wp-scripts.
		$asset       = Asset_Manifest::read( EVENT_HUB_DIR . 'build/admin/index.asset.php' );
		$script_deps = $asset['dependencies'];

		// Style gets no JS dependency list: manifest deps are script handles
		// (react-jsx-runtime, wp-element, wp-i18n) and WP_Styles checks its
		// own registry, which produced the "_wp_style_add warning on 6.9+".
		// read() guarantees a string; only a malformed manifest yields ''.
		$version = '' !== $asset['version'] ? $asset['version'] : EVENT_HUB_VERSION;

		wp_enqueue_style(
			'event-hub-admin',
			EVENT_HUB_URL . 'build/admin/index.css',
			array(),
			$version
		);

		// RTL locales get the mirrored (currently byte-identical) build
		// output when it exists, so future physical properties flip
		// automatically.
		if ( is_readable( EVENT_HUB_DIR . 'build/admin/index-rtl.css' ) ) {
			wp_style_add_data( 'event-hub-admin', 'rtl', 'replace' );
		}

		wp_enqueue_script(
			'event-hub-admin',
			EVENT_HUB_URL . 'build/admin/index.js',
			$script_deps,
			$version,
			true
		);

		// Only published events appear in the picker, sorted by start meta.
		// The meta_key sort is intentional (event chronology).
		$events    = get_posts(
			array(
				'post_type'      => 'eh_event',
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'orderby'        => 'meta_value',
				'meta_key'       => 'eh_start', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- indexed per-post meta lookup on a bounded CPT.
				'order'          => 'ASC',
				'no_found_rows'  => true,
			)
		);
		$events    = is_array( $events ) ? $events : array();
		$event_ids = array_map(
			static fn ( \WP_Post $post ): int => (int) $post->ID,
			$events
		);

		// Deep link from the Events list-table "RSVPs" action: ?event=ID
		// selects that event when it exists. Read-only GET, no state change.
		$requested = isset( $_GET['event'] ) ? absint( wp_unslash( (string) $_GET['event'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only GET filter, no state change.
		$initial   = in_array( $requested, $event_ids, true ) ? $requested : ( array() !== $event_ids ? $event_ids[0] : 0 );

		// Complete export URLs are built server-side (BUG-1 fix): JS only
		// picks the one matching the selected event; no URL concatenation.
		$exports = array();
		foreach ( $events as $post ) {
			// wp_nonce_url() HTML-encodes separators (&amp;) for template
			// output; this data travels as JSON into a DOM-set href where no
			// entity decoding happens, so hand the client a literal ampersand.
			$url                        = html_entity_decode( Csv_Exporter::export_url( (int) $post->ID ), ENT_QUOTES, 'UTF-8' );
			$exports[ (int) $post->ID ] = esc_url_raw( $url );
		}

		wp_add_inline_script(
			'event-hub-admin',
			'window.eventHubAdmin = ' . wp_json_encode(
				array(
					'restUrl'        => esc_url_raw( rest_url() ),
					'nonce'          => wp_create_nonce( 'wp_rest' ),
					'events'         => array_map(
						static fn ( \WP_Post $post ): array => array(
							'id'    => (int) $post->ID,
							'title' => html_entity_decode( get_the_title( $post ), ENT_QUOTES, 'UTF-8' ),
						),
						$events
					),
					'initialEventId' => $initial,
					'exportUrls'     => $exports,
				)
			) . ';',
			'before'
		);

		wp_set_script_translations( 'event-hub-admin', 'event-hub' );
	}

	/**
	 * Renders the settings form + React mount point. Called by
	 * add_menu_page callback.
	 *
	 * @return void
	 */
	public function render(): void {
		if ( ! current_user_can( 'edit_others_posts' ) ) {
			return;
		}

		if ( 'summary' === $this->current_tab() ) {
			$this->render_summary_tab();

			return;
		}

		if ( 'settings' === $this->current_tab() ) {
			$this->render_settings_tab();

			return;
		}

		?>
		<div class="wrap event-hub-admin-page">
			<h1><?php echo esc_html( get_admin_page_title() ); ?></h1>

			<nav class="nav-tab-wrapper" aria-label="<?php esc_attr_e( 'Event Hub sections', 'event-hub' ); ?>">
				<a
					href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::SLUG ) ); ?>"
					class="nav-tab<?php echo 'rsvps' === $this->current_tab() ? ' nav-tab-active' : ''; ?>"
				><?php esc_html_e( 'RSVPs', 'event-hub' ); ?></a>
				<a
					href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::SLUG . '&tab=summary' ) ); ?>"
					class="nav-tab<?php echo 'summary' === $this->current_tab() ? ' nav-tab-active' : ''; ?>"
				><?php esc_html_e( 'Summary', 'event-hub' ); ?></a>
				<a
					href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::SLUG . '&tab=settings' ) ); ?>"
					class="nav-tab<?php echo 'settings' === $this->current_tab() ? ' nav-tab-active' : ''; ?>"
				><?php esc_html_e( 'Settings', 'event-hub' ); ?></a>
			</nav>

			<?php if ( isset( $_GET['eh_settings'] ) && 'saved' === sanitize_key( wp_unslash( (string) $_GET['eh_settings'] ) ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display flag, no state change. ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Settings saved.', 'event-hub' ); ?></p></div>
			<?php endif; ?>

			<h2><?php esc_html_e( 'RSVPs', 'event-hub' ); ?></h2>
			<div id="event-hub-rsvps-root">
				<?php if ( ! is_readable( EVENT_HUB_DIR . 'build/admin/index.js' ) ) : ?>
					<p><?php esc_html_e( 'The admin app bundle is missing — run the plugin build.', 'event-hub' ); ?></p>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Resolves the active tab from a whitelisted GET value. Anything absent or
	 * unknown is the default RSVPs tab (read-only GET, no state change).
	 *
	 * @return string 'summary', 'settings' or 'rsvps'.
	 */
	private function current_tab(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view selector, no state change.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( (string) $_GET['tab'] ) ) : '';

		if ( 'summary' === $tab || 'settings' === $tab ) {
			return $tab;
		}

		return 'rsvps';
	}

	/**
	 * The five editable emails with their field labels and the placeholder
	 * each `%s` stands for. One source of truth for the form and the tests.
	 *
	 * @return array<string,array{label:string, placeholder:string, subject:string, intro:string}>
	 */
	private function email_fields(): array {
		$event = __( 'the event title', 'event-hub' );

		return array(
			'confirmation' => array(
				/* translators: %s: the event title. */
				'label'       => __( 'RSVP confirmation (to the attendee)', 'event-hub' ),
				'placeholder' => $event,
				/* translators: %s: the event title. */
				'subject'     => __( 'Your RSVP is confirmed: %s', 'event-hub' ),
				'intro'       => '',
			),
			'reminder'     => array(
				/* translators: %s: the event title. */
				'label'       => __( 'Pre-event reminder (to the attendee)', 'event-hub' ),
				'placeholder' => $event,
				/* translators: %s: the event title. */
				'subject'     => __( 'Reminder: %s is coming up', 'event-hub' ),
				'intro'       => '',
			),
			'cancel'       => array(
				/* translators: %s: the event title. */
				'label'       => __( 'Cancellation notice (to the attendee)', 'event-hub' ),
				'placeholder' => $event,
				/* translators: %s: the event title. */
				'subject'     => __( 'Your RSVP was cancelled: %s', 'event-hub' ),
				'intro'       => '',
			),
			'promotion'    => array(
				/* translators: %s: the event title. */
				'label'       => __( 'Waitlist promotion (to the attendee)', 'event-hub' ),
				'placeholder' => $event,
				/* translators: %s: the event title. */
				'subject'     => __( 'You are in: %s', 'event-hub' ),
				'intro'       => '',
			),
			'status'       => array(
				/* translators: %s: the event title. */
				'label'       => __( 'Event status change (to attendees)', 'event-hub' ),
				'placeholder' => $event,
				/* translators: %s: the event title. */
				'subject'     => __( 'Event update: %s', 'event-hub' ),
				'intro'       => '',
			),
		);
	}

	/**
	 * Server-rendered settings tab (ROADMAP §5B): the two email toggles
	 * (moved from the RSVPs tab) plus per-email subject/intro copy overrides;
	 * empty fields keep the built-in copy.
	 *
	 * @return void
	 */
	private function render_settings_tab(): void {
		$confirmations  = Notifier::enabled();
		$notifications  = Reminders::enabled();
		$fields         = $this->email_fields();
		$webhook_url    = Webhooks::url();
		$webhook_secret = Webhooks::secret();
		?>
		<div class="wrap event-hub-admin-page">
			<h1><?php echo esc_html( get_admin_page_title() ); ?></h1>

			<nav class="nav-tab-wrapper" aria-label="<?php esc_attr_e( 'Event Hub sections', 'event-hub' ); ?>">
				<a
					href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::SLUG ) ); ?>"
					class="nav-tab"
				><?php esc_html_e( 'RSVPs', 'event-hub' ); ?></a>
				<a
					href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::SLUG . '&tab=summary' ) ); ?>"
					class="nav-tab"
				><?php esc_html_e( 'Summary', 'event-hub' ); ?></a>
				<a
					href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::SLUG . '&tab=settings' ) ); ?>"
					class="nav-tab nav-tab-active"
				><?php esc_html_e( 'Settings', 'event-hub' ); ?></a>
			</nav>

			<?php if ( isset( $_GET['eh_settings'] ) && 'saved' === sanitize_key( wp_unslash( (string) $_GET['eh_settings'] ) ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display flag, no state change. ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Settings saved.', 'event-hub' ); ?></p></div>
			<?php endif; ?>
			<?php if ( isset( $_GET['eh_settings'] ) && 'invalid_webhook' === sanitize_key( wp_unslash( (string) $_GET['eh_settings'] ) ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display flag, no state change. ?>
				<div class="notice notice-error is-dismissible"><p><?php esc_html_e( 'The webhook URL was not saved: use a full http:// or https:// address.', 'event-hub' ); ?></p></div>
			<?php endif; ?>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="eh_toggle_confirmations" />
				<?php wp_nonce_field( 'eh_toggle_confirmations' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Confirmation emails', 'event-hub' ); ?></th>
						<td>
							<label for="event-hub-confirmations">
								<input
									type="checkbox"
									id="event-hub-confirmations"
									name="event_hub_confirmations"
									value="on"
									<?php checked( $confirmations ); ?>
								/>
								<?php esc_html_e( 'Send RSVP confirmation emails with a manage-booking link', 'event-hub' ); ?>
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Notifications', 'event-hub' ); ?></th>
						<td>
							<label for="event-hub-notifications">
								<input
									type="checkbox"
									id="event-hub-notifications"
									name="event_hub_notifications"
									value="on"
									<?php checked( $notifications ); ?>
								/>
								<?php esc_html_e( 'Email attendees reminders, cancellation and waitlist-promotion notices, and organizers each new RSVP', 'event-hub' ); ?>
							</label>
						</td>
					</tr>
				</table>

				<h2 class="title"><?php esc_html_e( 'Email copy', 'event-hub' ); ?></h2>
				<p class="description">
					<?php
					/* translators: %s: the literal placeholder token the organizer types (a percent-sign followed by s). */
					esc_html_e( 'Leave a field empty to keep the built-in copy. %s stands for the event title.', 'event-hub' );
					?>
				</p>
				<table class="form-table" role="presentation">
					<?php foreach ( $fields as $key => $field ) : ?>
						<?php
						$stored = Email_Settings::get( $key );
						?>
						<tr>
							<th scope="row"><?php echo esc_html( $field['label'] ); ?></th>
							<td>
								<p>
									<label for="eh-copy-<?php echo esc_attr( $key ); ?>-subject"><?php esc_html_e( 'Subject', 'event-hub' ); ?></label><br />
									<input
										type="text"
										class="large-text"
										id="eh-copy-<?php echo esc_attr( $key ); ?>-subject"
										name="eh_email_copy[<?php echo esc_attr( $key ); ?>][subject]"
										value="<?php echo esc_attr( $stored['subject'] ); ?>"
										placeholder="<?php echo esc_attr( $field['subject'] ); ?>"
									/>
								</p>
								<p>
									<label for="eh-copy-<?php echo esc_attr( $key ); ?>-intro"><?php esc_html_e( 'Intro paragraph', 'event-hub' ); ?></label><br />
									<textarea
										class="large-text"
										rows="3"
										id="eh-copy-<?php echo esc_attr( $key ); ?>-intro"
										name="eh_email_copy[<?php echo esc_attr( $key ); ?>][intro]"
										placeholder="<?php esc_attr_e( 'Prepended to the email body when set.', 'event-hub' ); ?>"
									><?php echo esc_textarea( $stored['intro'] ); ?></textarea>
								</p>
							</td>
						</tr>
					<?php endforeach; ?>
				</table>

				<h2 class="title"><?php esc_html_e( 'Webhooks', 'event-hub' ); ?></h2>
				<p class="description">
					<?php esc_html_e( 'POST each new RSVP to this URL as JSON (for example an n8n Webhook node). Delivery runs asynchronously through WP-Cron and retries failed attempts. Leave empty to disable.', 'event-hub' ); ?>
				</p>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row">
							<label for="eh-webhook-url"><?php esc_html_e( 'Webhook URL', 'event-hub' ); ?></label>
						</th>
						<td>
							<input
								type="url"
								class="large-text code"
								id="eh-webhook-url"
								name="eh_webhook_url"
								value="<?php echo esc_attr( $webhook_url ); ?>"
								placeholder="https://n8n.example.com/webhook/event-hub-rsvp"
							/>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="eh-webhook-secret"><?php esc_html_e( 'Signing secret', 'event-hub' ); ?></label>
						</th>
						<td>
							<input
								type="password"
								class="large-text code"
								id="eh-webhook-secret"
								name="eh_webhook_secret"
								value="<?php echo esc_attr( $webhook_secret ); ?>"
								autocomplete="new-password"
							/>
							<p class="description">
								<?php esc_html_e( 'Optional. When set, each request carries an X-Event-Hub-Signature header (sha256=HMAC of the raw body) so the receiver can verify it came from this site.', 'event-hub' ); ?>
							</p>
						</td>
					</tr>
				</table>
				<?php submit_button(); ?>
			</form>
		</div>
		<?php
	}

	/**
	 * Server-rendered organizer summary tab (ROADMAP §3.1): upcoming events
	 * with seat fill + waitlist depth, and the newest RSVPs across all events
	 * (emails visible — authenticated admin surface). Reuses the same helpers
	 * as the dashboard widget so both surfaces never drift.
	 *
	 * @return void
	 */
	private function render_summary_tab(): void {
		$events = Render_Blocks::upcoming_events( Dashboard_Widget::EVENT_LIMIT );
		$recent = Plugin::instance()->repository()->recent( Dashboard_Widget::RECENT_LIMIT );
		?>
		<div class="wrap event-hub-admin-page">
			<h1><?php echo esc_html( get_admin_page_title() ); ?></h1>

			<nav class="nav-tab-wrapper" aria-label="<?php esc_attr_e( 'Event Hub sections', 'event-hub' ); ?>">
				<a
					href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::SLUG ) ); ?>"
					class="nav-tab<?php echo 'summary' !== $this->current_tab() ? ' nav-tab-active' : ''; ?>"
				><?php esc_html_e( 'RSVPs', 'event-hub' ); ?></a>
				<a
					href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::SLUG . '&tab=summary' ) ); ?>"
					class="nav-tab<?php echo 'summary' === $this->current_tab() ? ' nav-tab-active' : ''; ?>"
				><?php esc_html_e( 'Summary', 'event-hub' ); ?></a>
			</nav>

			<h2><?php esc_html_e( 'Upcoming events', 'event-hub' ); ?></h2>

			<?php if ( array() === $events ) : ?>
				<p><?php esc_html_e( 'No upcoming events.', 'event-hub' ); ?></p>
			<?php else : ?>
				<table class="widefat striped">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Event', 'event-hub' ); ?></th>
							<th><?php esc_html_e( 'Starts', 'event-hub' ); ?></th>
							<th><?php esc_html_e( 'Fill', 'event-hub' ); ?></th>
							<th><?php esc_html_e( 'Waitlist', 'event-hub' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $events as $summary ) : ?>
							<?php $parts = Dashboard_Widget::fill_parts( $summary ); ?>
							<tr>
								<td>
									<a href="<?php echo esc_url( (string) $summary['permalink'] ); ?>">
										<?php echo esc_html( (string) $summary['title'] ); ?>
									</a>
								</td>
								<td><?php echo esc_html( Dashboard_Widget::date_label( (string) $summary['start'] ) ); ?></td>
								<td><?php echo esc_html( $parts['fill'] ); ?></td>
								<td><?php echo esc_html( $parts['waitlist'] ); ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>

			<h2><?php esc_html_e( 'Recent RSVPs', 'event-hub' ); ?></h2>

			<?php if ( array() === $recent ) : ?>
				<p><?php esc_html_e( 'No RSVPs yet.', 'event-hub' ); ?></p>
			<?php else : ?>
				<table class="widefat striped">
					<thead>
						<tr>
							<th><?php esc_html_e( 'When', 'event-hub' ); ?></th>
							<th><?php esc_html_e( 'Name', 'event-hub' ); ?></th>
							<th><?php esc_html_e( 'Email', 'event-hub' ); ?></th>
							<th><?php esc_html_e( 'Seats', 'event-hub' ); ?></th>
							<th><?php esc_html_e( 'Status', 'event-hub' ); ?></th>
							<th><?php esc_html_e( 'Event', 'event-hub' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $recent as $row ) : ?>
							<tr>
								<td><?php echo esc_html( Dashboard_Widget::time_ago_label( (string) $row['created_at'] ) ); ?></td>
								<td><?php echo esc_html( (string) $row['name'] ); ?></td>
								<td><?php echo esc_html( (string) $row['email'] ); ?></td>
								<td><?php echo esc_html( (string) number_format_i18n( max( 1, (int) $row['guests'] ) ) ); ?></td>
								<td><?php echo esc_html( Dashboard_Widget::status_label( (string) $row['status'], 1 ) ); ?></td>
								<td>
									<?php $event_title = get_the_title( (int) $row['event_id'] ); ?>
									<?php if ( '' !== (string) $event_title ) : ?>
										<a href="<?php echo esc_url( get_edit_post_link( (int) $row['event_id'] ) ?? '' ); ?>">
											<?php echo esc_html( (string) $event_title ); ?>
										</a>
									<?php else : ?>
										<?php echo esc_html( (string) $row['event_id'] ); ?>
									<?php endif; ?>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		</div>
		<?php
	}
}
