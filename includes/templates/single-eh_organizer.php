<?php
/**
 * Fallback single-organizer profile template (UF-02).
 *
 * Theme templates (`single-eh_organizer.php` / `singular.php`) always take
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
		$event_hub_organizer_id = (int) get_the_ID();
		$event_hub_events       = Render_Blocks::upcoming_events( 20, array(), array( 'organizer_id' => $event_hub_organizer_id ) );
		?>
		<article id="post-<?php echo esc_attr( (string) $event_hub_organizer_id ); ?>" <?php post_class( 'event-hub-entity__article' ); ?>>
			<header class="event-hub-single__header">
				<?php the_title( '<h1 class="event-hub-single__title">', '</h1>' ); ?>
			</header>
			<?php if ( '' !== trim( (string) get_the_content() ) ) : ?>
				<div class="event-hub-single__content">
					<?php the_content(); ?>
				</div>
			<?php endif; ?>
			<section class="event-hub-entity__events">
				<h2><?php esc_html_e( 'Upcoming events by this organizer', 'event-hub' ); ?></h2>
				<?php if ( array() === $event_hub_events ) : ?>
					<p><?php esc_html_e( 'No upcoming events scheduled by this organizer.', 'event-hub' ); ?></p>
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
