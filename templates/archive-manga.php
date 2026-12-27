<?php
/**
 * Series catalog / directory template (spec §8).
 *
 * Loaded for the /manga/ archive via RewriteRules::template_include.
 *
 * @package WP_Mangaverse
 */

defined( 'ABSPATH' ) || exit;

get_header();
?>

<main class="mangaverse-archive">
	<header class="mangaverse-archive__header">
		<h1><?php echo esc_html( post_type_archive_title( '', false ) ); ?></h1>
	</header>

	<?php if ( have_posts() ) : ?>
		<div class="mangaverse-archive__grid">
			<?php while ( have_posts() ) : ?>
				<?php the_post(); ?>
				<article <?php post_class( 'mangaverse-card' ); ?>>
					<a href="<?php the_permalink(); ?>">
						<span class="mangaverse-cover">
							<?php if ( has_post_thumbnail() ) : ?>
								<?php the_post_thumbnail( 'medium_large' ); ?>
							<?php else : ?>
								<span aria-hidden="true"><?php echo esc_html( mb_substr( get_the_title(), 0, 1 ) ); ?></span>
							<?php endif; ?>
						</span>
						<h2><?php the_title(); ?></h2>
						<?php
						$facts = array();
						foreach ( array( \WP_Mangaverse\Core\Taxonomies::TYPE, \WP_Mangaverse\Core\Taxonomies::STATUS ) as $taxonomy ) {
							$terms = get_the_terms( get_the_ID(), $taxonomy );
							if ( is_array( $terms ) ) {
								$facts[] = $terms[0]->name;
							}
						}
						?>
						<?php if ( $facts ) : ?><p><?php echo esc_html( implode( ' · ', $facts ) ); ?></p><?php endif; ?>
					</a>
				</article>
			<?php endwhile; ?>
		</div>

		<?php the_posts_pagination(); ?>
	<?php else : ?>
		<p><?php echo esc_html__( 'No series found.', 'wp-mangaverse' ); ?></p>
	<?php endif; ?>
</main>

<?php
get_footer();
