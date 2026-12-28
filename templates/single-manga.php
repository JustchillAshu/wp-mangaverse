<?php
/**
 * Series hub template (spec §8).
 *
 * Loaded for singular manga_series requests via RewriteRules::template_include.
 * Chapter listing shares the public API's publication and visibility rules.
 *
 * @package WP_Mangaverse
 */

defined( 'ABSPATH' ) || exit;

use WP_Mangaverse\Core\Taxonomies;
use WP_Mangaverse\Frontend\ChapterList;
use WP_Mangaverse\Frontend\Library;

\WP_Mangaverse\Frontend\Layout::header();
?>

<main class="mangaverse-series" data-series-id="<?php echo esc_attr( get_queried_object_id() ); ?>">
	<?php while ( have_posts() ) : ?>
		<?php
		the_post();
		$first  = ChapterList::edge( get_the_ID(), 'asc' );
		$latest = ChapterList::edge( get_the_ID(), 'desc' );
		?>

		<article <?php post_class(); ?>>
			<header class="mangaverse-series__header">
				<div class="mangaverse-cover">
					<?php if ( has_post_thumbnail() ) : ?>
						<?php the_post_thumbnail( 'medium_large' ); ?>
					<?php else : ?>
						<span aria-hidden="true"><?php echo esc_html( mb_substr( get_the_title(), 0, 1 ) ); ?></span>
					<?php endif; ?>
				</div>
				<div class="mangaverse-series__info">
					<h1><?php the_title(); ?></h1>
					<?php echo wp_kses_post( (string) get_the_term_list( get_the_ID(), Taxonomies::GENRE, '<ul class="mangaverse-chips"><li>', '</li><li>', '</li></ul>' ) ); ?>
					<?php if ( has_excerpt() ) : ?>
						<div class="mangaverse-series__excerpt"><?php the_excerpt(); ?></div>
					<?php endif; ?>
					<dl class="mangaverse-facts">
						<?php
						foreach ( array(
							Taxonomies::AUTHOR => __( 'Author', 'wp-mangaverse' ),
							Taxonomies::ARTIST => __( 'Artist', 'wp-mangaverse' ),
							Taxonomies::STATUS => __( 'Status', 'wp-mangaverse' ),
							Taxonomies::TYPE   => __( 'Type', 'wp-mangaverse' ),
							Taxonomies::TAG    => __( 'Tags', 'wp-mangaverse' ),
						) as $taxonomy => $label ) :
							$terms = get_the_term_list( get_the_ID(), $taxonomy, '', ', ' );
							if ( ! $terms || is_wp_error( $terms ) ) {
								continue;
							}
							?>
							<div><dt><?php echo esc_html( $label ); ?></dt><dd><?php echo wp_kses_post( $terms ); ?></dd></div>
						<?php endforeach; ?>
					</dl>
					<?php if ( $first ) : ?>
						<?php Library::enqueue(); ?>
						<p class="mangaverse-actions">
							<a class="wp-element-button mangaverse-button" data-mv-continue="<?php echo esc_attr( (string) get_the_ID() ); ?>" href="<?php echo esc_url( $first['url'] ); ?>" hidden><?php esc_html_e( 'Continue', 'wp-mangaverse' ); ?></a>
							<a class="wp-element-button mangaverse-button" data-mv-start href="<?php echo esc_url( $first['url'] ); ?>"><?php esc_html_e( 'Start reading', 'wp-mangaverse' ); ?></a>
							<?php if ( $latest && $latest['id'] !== $first['id'] ) : ?>
								<a class="wp-element-button mangaverse-button mangaverse-button--secondary" href="<?php echo esc_url( $latest['url'] ); ?>"><?php esc_html_e( 'Latest chapter', 'wp-mangaverse' ); ?></a>
							<?php endif; ?>
						</p>
					<?php endif; ?>
				</div>
			</header>

			<div class="mangaverse-series__content">
				<?php the_content(); ?>
			</div>

			<section id="mangaverse-chapters" class="mangaverse-series__chapters" data-mangaverse-chapters aria-labelledby="mangaverse-chapters-heading">
				<?php ChapterList::render( get_the_ID() ); ?>
			</section>
		</article>
	<?php endwhile; ?>
</main>

<?php
\WP_Mangaverse\Frontend\Layout::footer();
