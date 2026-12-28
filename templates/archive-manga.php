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
use WP_Mangaverse\Core\RewriteRules;
use WP_Mangaverse\Core\Taxonomies;
use WP_Mangaverse\Frontend\Catalog;
use WP_Mangaverse\Frontend\Library;

get_header();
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
			<?php while ( have_posts() ) : ?>
				<?php
				the_post();
				$chapter = Catalog::latest_chapter( get_post() );
				$type    = get_the_terms( get_the_ID(), Taxonomies::TYPE );
				$status  = get_the_terms( get_the_ID(), Taxonomies::STATUS );
				?>
				<article <?php post_class( 'mangaverse-card' ); ?>>
					<a class="mangaverse-card__link" href="<?php the_permalink(); ?>">
						<span class="mangaverse-cover">
							<?php if ( has_post_thumbnail() ) : ?>
								<?php the_post_thumbnail( 'medium_large', array( 'sizes' => Catalog::image_sizes(), 'alt' => '' ) ); ?>
							<?php else : ?>
								<span aria-hidden="true"><?php echo esc_html( mb_substr( get_the_title(), 0, 1 ) ); ?></span>
							<?php endif; ?>
							<?php if ( is_array( $type ) ) : ?><em class="mangaverse-card__type"><?php echo esc_html( $type[0]->name ); ?></em><?php endif; ?>
						</span>
						<h2><?php the_title(); ?></h2>
					</a>
					<?php if ( $chapter ) : ?>
						<a class="mangaverse-card__chapter" href="<?php echo esc_url( RewriteRules::chapter_url( get_the_ID(), $chapter->slug ) ); ?>">
							<span><?php echo esc_html( sprintf( /* translators: %s: chapter number. */ __( 'Chapter %s', 'wp-mangaverse' ), rtrim( rtrim( $chapter->chapter_number, '0' ), '.' ) ) ); ?></span>
							<?php if ( $chapter->release_date ) : ?><time datetime="<?php echo esc_attr( mysql2date( 'c', $chapter->release_date, false ) ); ?>"><?php echo esc_html( sprintf( /* translators: %s: time difference. */ __( '%s ago', 'wp-mangaverse' ), human_time_diff( (int) strtotime( $chapter->release_date . ' UTC' ) ) ) ); ?></time><?php endif; ?>
						</a>
					<?php endif; ?>
					<?php if ( is_array( $status ) || $chapter ) : ?>
						<p><?php echo esc_html( implode( ' · ', array_filter( array( is_array( $status ) ? $status[0]->name : '', $chapter ? sprintf( /* translators: %s: number of chapters. */ _n( '%s chapter', '%s chapters', (int) $chapter->total, 'wp-mangaverse' ), number_format_i18n( (int) $chapter->total ) ) : '' ) ) ) ); ?></p>
					<?php endif; ?>
				</article>
			<?php endwhile; ?>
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
get_footer();
