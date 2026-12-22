<?php
/**
 * Fallback single-venue profile template (UF-02).
 *
 * Theme templates (`single-eh_venue.php` / `singular.php`) always take
 * precedence; Single_Template loads this only when WordPress fell back to
 * index.php.
 *
 * @package event-hub
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use EventHub\Render_Blocks;

get_header();
?>
<main id="primary" class="site-main event-hub-page">
	<div class="event-hub-single event-hub-entity">
	<?php
	while ( have_posts() ) :
		the_post();
		$event_hub_venue_id   = (int) get_the_ID();
		$event_hub_address    = Render_Blocks::venue_formatted_address( $event_hub_venue_id );
		$event_hub_phone      = trim( (string) get_post_meta( $event_hub_venue_id, 'eh_venue_phone', true ) );
		$event_hub_website    = Render_Blocks::venue_website_url( $event_hub_venue_id );
		$event_hub_directions = Render_Blocks::gate_http_url( (string) get_post_meta( $event_hub_venue_id, 'eh_venue_directions_url', true ) );
		$event_hub_events     = Render_Blocks::upcoming_events( 20, array(), array( 'venue' => (string) $event_hub_venue_id ) );
		?>
		<article id="post-<?php echo esc_attr( (string) $event_hub_venue_id ); ?>" <?php post_class( 'event-hub-entity__article' ); ?>>
			<header class="event-hub-single__header">
				<?php the_title( '<h1 class="event-hub-single__title">', '</h1>' ); ?>
				<?php if ( ! post_password_required() ) : ?>
					<?php if ( '' !== $event_hub_address ) : ?>
						<p class="event-hub-entity__meta"><?php echo esc_html( $event_hub_address ); ?></p>
					<?php endif; ?>
					<?php if ( '' !== $event_hub_phone ) : ?>
						<p class="event-hub-entity__meta"><?php echo esc_html( $event_hub_phone ); ?></p>
					<?php endif; ?>
					<?php if ( '' !== $event_hub_website || '' !== $event_hub_directions ) : ?>
						<p class="event-hub-entity__links">
							<?php if ( '' !== $event_hub_website ) : ?>
								<a href="<?php echo esc_url( $event_hub_website ); ?>"><?php esc_html_e( 'Website', 'event-hub' ); ?></a>
							<?php endif; ?>
							<?php if ( '' !== $event_hub_website && '' !== $event_hub_directions ) : ?>
								<span aria-hidden="true"> · </span>
							<?php endif; ?>
							<?php if ( '' !== $event_hub_directions ) : ?>
								<a href="<?php echo esc_url( $event_hub_directions ); ?>"><?php esc_html_e( 'Get directions', 'event-hub' ); ?></a>
							<?php endif; ?>
						</p>
					<?php endif; ?>
				<?php endif; ?>
			</header>
			<?php if ( '' !== trim( (string) get_the_content() ) ) : ?>
				<div class="event-hub-single__content">
					<?php the_content(); ?>
				</div>
			<?php endif; ?>
			<section class="event-hub-entity__events">
				<h2><?php esc_html_e( 'Upcoming events at this venue', 'event-hub' ); ?></h2>
				<?php if ( array() === $event_hub_events ) : ?>
					<p><?php esc_html_e( 'No upcoming events scheduled at this venue.', 'event-hub' ); ?></p>
				<?php else : ?>
					<div class="eh-list-grid">
						<?php
						foreach ( $event_hub_events as $event_hub_summary ) {
							// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- render_card() escapes internally.
							echo Render_Blocks::render_card( $event_hub_summary );
						}
						?>
					</div>
				<?php endif; ?>
			</section>
		</article>
		<?php
	endwhile;
	?>
	</div>
</main>
<?php
get_footer();
