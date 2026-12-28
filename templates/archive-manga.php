<?php
/**
 * Series catalog / directory template (spec §8).
 *
 * Loaded for the /manga/ archive and the series taxonomies via
 * RewriteRules::template_include.
 *
 * @package WP_Mangaverse
 */

defined( 'ABSPATH' ) || exit;

use WP_Mangaverse\Core\PostTypes;
use WP_Mangaverse\Frontend\Catalog;
use WP_Mangaverse\Frontend\Library;

\WP_Mangaverse\Frontend\Layout::header();
?>

<main class="mangaverse-archive">
	<header class="mangaverse-archive__header">
		<?php if ( is_tax() ) : ?><a class="mangaverse-archive__back" href="<?php echo esc_url( (string) get_post_type_archive_link( PostTypes::POST_TYPE ) ); ?>">&larr; <?php esc_html_e( 'All series', 'wp-mangaverse' ); ?></a><?php endif; ?>
		<h1><?php echo esc_html( is_tax() ? single_term_title( '', false ) : post_type_archive_title( '', false ) ); ?></h1>
		<?php if ( have_posts() ) : ?><p><?php echo esc_html( Catalog::summary() ); ?></p><?php endif; ?>
		<?php if ( is_tax() && term_description() ) : ?><div class="mangaverse-archive__description"><?php echo wp_kses_post( term_description() ); ?></div><?php endif; ?>
		<?php if ( $library = Library::url() ) : ?><a class="mangaverse-archive__library" href="<?php echo esc_url( $library ); ?>"><?php echo esc_html( get_the_title( (int) url_to_postid( $library ) ) ?: __( 'My library', 'wp-mangaverse' ) ); ?></a><?php endif; ?>
	</header>

	<?php Catalog::render_filters(); ?>

	<?php if ( have_posts() ) : ?>
		<div class="mangaverse-archive__grid" style="<?php echo esc_attr( Catalog::grid_style() ); ?>">
			<?php
			$latest = Catalog::latest_chapters( wp_list_pluck( $GLOBALS['wp_query']->posts, 'ID' ) );
			while ( have_posts() ) {
				the_post();
				Catalog::render_card( get_post(), $latest[ get_the_ID() ] ?? null, 'h2', Catalog::image_sizes() );
			}
			?>
		</div>

		<?php
		the_posts_pagination(
			array(
				'mid_size'           => 1,
				'prev_text'          => __( 'Previous', 'wp-mangaverse' ),
				'next_text'          => __( 'Next', 'wp-mangaverse' ),
				'screen_reader_text' => __( 'Catalog pages', 'wp-mangaverse' ),
				'class'              => 'mangaverse-pagination',
			)
		);
		?>
	<?php else : ?>
		<div class="mangaverse-empty">
			<p><?php echo esc_html( Catalog::is_filtered() ? __( 'No series match your search.', 'wp-mangaverse' ) : __( 'No series found.', 'wp-mangaverse' ) ); ?></p>
			<?php if ( Catalog::is_filtered() ) : ?><p><a href="<?php echo esc_url( (string) get_post_type_archive_link( PostTypes::POST_TYPE ) ); ?>"><?php esc_html_e( 'Show all series', 'wp-mangaverse' ); ?></a></p><?php endif; ?>
		</div>
	<?php endif; ?>
</main>

<?php
\WP_Mangaverse\Frontend\Layout::footer();
