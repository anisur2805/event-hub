<?php
/**
 * Fallback archive template for Venues and Organizers (UF-02).
 *
 * @package event-hub
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

get_header();
?>
<main id="primary" class="site-main event-hub-page">
	<div class="event-hub-single event-hub-entity-archive">
	<header class="event-hub-single__header">
		<h1 class="event-hub-single__title"><?php echo esc_html( wp_strip_all_tags( (string) post_type_archive_title( '', false ) ) ); ?></h1>
	</header>
	<?php if ( have_posts() ) : ?>
		<ul class="event-hub-entity-archive__list">
			<?php
			while ( have_posts() ) :
				the_post();
				?>
				<li>
					<a href="<?php echo esc_url( (string) get_permalink() ); ?>"><?php the_title(); ?></a>
				</li>
				<?php
			endwhile;
			?>
		</ul>
		<?php the_posts_pagination(); ?>
	<?php else : ?>
		<p><?php esc_html_e( 'Nothing published yet.', 'event-hub' ); ?></p>
	<?php endif; ?>
	</div>
</main>
<?php
get_footer();
