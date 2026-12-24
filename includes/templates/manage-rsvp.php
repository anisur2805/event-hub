<?php
/**
 * Manage-booking template (Event Hub, ROADMAP §2.1; redesigned UX).
 *
 * Consumes variables prepared by Manage_Page::maybe_render():
 * - $event_hub_row       : repository row or null
 * - $event_hub_event     : WP_Post eh_event or null
 * - $event_hub_state     : eh_state query arg, sanitized whitelist value or ''
 * - $event_hub_position  : FIFO waitlist position (0 when row is going/missing)
 *
 * The token is the bearer credential; the template never echoes it back
 * except into this page's own form fields (needed to authenticate the
 * admin_post handlers, THREAT-MODEL T16).
 *
 * Styles ride the plugin's shared front-end sheet (.event-hub-* tokens +
 * card vocabulary; Manage_Page::enqueue()).
 *
 * @package event-hub
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Template variables (from Manage_Page::maybe_render()).
 *
 * @var array<string,mixed>|null $event_hub_row       Repository row or null.
 * @var \WP_Post|null            $event_hub_event     Event post or null.
 * @var string                   $event_hub_state     Status arg or ''.
 * @var int                      $event_hub_position      Waitlist FIFO position (0 = n/a).
 * @var string                   $event_hub_checkin_code  Check-in code for QR pass (going rows only, UF-06).
 */

$event_hub_states = array(
	'cancelled' => __( 'Your RSVP has been cancelled.', 'event-hub' ),
	'saved'     => __( 'Your changes have been saved.', 'event-hub' ),
	'invalid'   => __( 'This management link is not valid.', 'event-hub' ),
	'expired'   => __( 'Your session expired. Please reload the page and try again.', 'event-hub' ),
	'error'     => __( 'Something went wrong. Please try again.', 'event-hub' ),
);

get_header();
?>
<main id="primary" class="site-main eh-manage">
	<div class="eh-manage__card">
		<h1 class="eh-manage__title"><?php esc_html_e( 'Manage your RSVP', 'event-hub' ); ?></h1>

		<?php if ( '' !== $event_hub_state && isset( $event_hub_states[ $event_hub_state ] ) ) : ?>
			<div class="eh-manage__notice eh-manage__notice--<?php echo esc_attr( $event_hub_state ); ?>" role="status">
				<p><?php echo esc_html( $event_hub_states[ $event_hub_state ] ); ?></p>
			</div>
		<?php endif; ?>

		<?php if ( null === $event_hub_row || null === $event_hub_event ) : ?>
			<p class="eh-manage__lead"><?php esc_html_e( 'This management link is not valid.', 'event-hub' ); ?></p>
		<?php else : ?>
			<?php
			$event_hub_token   = isset( $_GET['eh_manage'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['eh_manage'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only echo into this page's own forms (bearer credential, T16).
			$event_hub_can_act = '' !== $event_hub_token && 64 === strlen( $event_hub_token ) && ctype_xdigit( $event_hub_token );
			?>
			<section class="eh-manage__booking">
				<h2 class="eh-manage__event"><?php echo esc_html( html_entity_decode( get_the_title( $event_hub_event ), ENT_QUOTES, 'UTF-8' ) ); ?></h2>
				<dl class="eh-manage__details">
					<div class="eh-manage__detail">
						<dt><?php esc_html_e( 'Attendee', 'event-hub' ); ?></dt>
						<dd>
							<?php echo esc_html( (string) $event_hub_row['name'] ); ?>
							<span class="eh-manage__email">&lt;<?php echo esc_html( (string) $event_hub_row['email'] ); ?>&gt;</span>
						</dd>
					</div>
					<div class="eh-manage__detail">
						<dt><?php esc_html_e( 'Status', 'event-hub' ); ?></dt>
						<dd>
							<?php if ( 'waitlist' === $event_hub_row['status'] ) : ?>
								<?php if ( (int) $event_hub_position >= 1 ) : ?>
									<?php
									printf(
										/* translators: %d: FIFO waitlist position. */
										esc_html__( 'Waitlist #%d', 'event-hub' ),
										(int) $event_hub_position
									);
									?>
								<?php else : ?>
									<?php esc_html_e( 'Waitlist', 'event-hub' ); ?>
								<?php endif; ?>
							<?php else : ?>
								<?php esc_html_e( 'Going', 'event-hub' ); ?>
							<?php endif; ?>
						</dd>
					</div>
					<div class="eh-manage__detail">
						<dt><?php esc_html_e( 'Seats', 'event-hub' ); ?></dt>
						<dd><?php echo esc_html( (string) number_format_i18n( isset( $event_hub_row['guests'] ) ? max( 1, (int) $event_hub_row['guests'] ) : 1 ) ); ?></dd>
					</div>
				</dl>
				<?php if ( 'going' === $event_hub_row['status'] ) : ?>
					<?php
					// 5.6: the joining URL is secret — the token IS the entitlement
					// proof, and only a going row qualifies. Waitlist rows never
					// see it (their confirmation email omits it for the same
					// reason); promotion moves them into the entitled set.
					$event_hub_online = \EventHub\Render_Blocks::online_url( (int) $event_hub_event->ID );
					?>
					<?php if ( '' !== $event_hub_online ) : ?>
						<div class="eh-manage__online">
							<p class="eh-manage__online-label"><?php esc_html_e( 'Join online', 'event-hub' ); ?></p>
							<p><a class="eh-manage__online-link" href="<?php echo esc_url( $event_hub_online ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( $event_hub_online ); ?></a></p>
							<p class="eh-manage__online-hint"><?php esc_html_e( 'This link is for you — please do not share it.', 'event-hub' ); ?></p>
						</div>
					<?php endif; ?>
					<?php
					$event_hub_qr_code = isset( $event_hub_checkin_code ) ? (string) $event_hub_checkin_code : '';
					$event_hub_qr_svg  = '' !== $event_hub_qr_code ? \EventHub\Qr_Generator::svg( 'EH1:' . strtoupper( $event_hub_qr_code ), 180 ) : '';
					?>
					<?php if ( '' !== $event_hub_qr_svg ) : ?>
						<div class="eh-manage__qr">
							<p class="eh-manage__qr-label"><?php esc_html_e( 'Check-in pass', 'event-hub' ); ?></p>
							<div class="eh-manage__qr-frame">
								<?php
								// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Qr_Generator::svg() outputs escaped SVG primitives only.
								echo $event_hub_qr_svg;
								?>
							</div>
							<p class="eh-manage__qr-code"><code><?php echo esc_html( 'EH1:' . strtoupper( $event_hub_qr_code ) ); ?></code></p>
							<p class="eh-manage__qr-hint"><?php esc_html_e( 'Show this code at check-in.', 'event-hub' ); ?></p>
						</div>
					<?php endif; ?>
				<?php endif; ?>
			</section>

			<?php if ( $event_hub_can_act ) : ?>
				<section class="eh-manage__section">
					<h2 class="eh-manage__section-title"><?php esc_html_e( 'Update your name', 'event-hub' ); ?></h2>
					<form class="eh-manage__form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="<?php echo esc_attr( \EventHub\Manage_Page::ACTION_RENAME ); ?>" />
						<input type="hidden" name="eh_manage" value="<?php echo esc_attr( $event_hub_token ); ?>" />
						<?php wp_nonce_field( \EventHub\Manage_Page::ACTION_RENAME ); ?>
						<label class="eh-manage__label" for="eh-manage-name"><?php esc_html_e( 'Name', 'event-hub' ); ?></label>
						<input class="eh-manage__input" type="text" id="eh-manage-name" name="eh_name" maxlength="100"
							value="<?php echo esc_attr( (string) $event_hub_row['name'] ); ?>" required />
						<button class="eh-manage__button" type="submit"><?php esc_html_e( 'Save name', 'event-hub' ); ?></button>
					</form>
				</section>

				<section class="eh-manage__section eh-manage__section--cancel">
					<h2 class="eh-manage__section-title"><?php esc_html_e( 'Cancel your RSVP', 'event-hub' ); ?></h2>
					<p class="eh-manage__cancel-lead"><?php esc_html_e( 'Cancelling frees your seats. If the event is full, the next person on the waitlist takes them.', 'event-hub' ); ?></p>
					<form class="eh-manage__form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="<?php echo esc_attr( \EventHub\Manage_Page::ACTION_CANCEL ); ?>" />
						<input type="hidden" name="eh_manage" value="<?php echo esc_attr( $event_hub_token ); ?>" />
						<?php wp_nonce_field( \EventHub\Manage_Page::ACTION_CANCEL ); ?>
						<button class="eh-manage__button eh-manage__button--danger" type="submit"><?php esc_html_e( 'Cancel my RSVP', 'event-hub' ); ?></button>
					</form>
				</section>
			<?php endif; ?>
		<?php endif; ?>
	</div>
</main>
<?php

get_footer();
