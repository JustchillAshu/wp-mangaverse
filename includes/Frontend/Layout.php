<?php
/**
 * Page shell for the catalog and series templates.
 *
 * Classic themes use get_header()/get_footer(). Block themes have neither, and
 * WordPress would substitute a bare legacy header without their menu, so their
 * header and footer template parts are rendered instead.
 *
 * @package WP_Mangaverse
 */

namespace WP_Mangaverse\Frontend;

defined( 'ABSPATH' ) || exit;

final class Layout {

	private static string $footer = '';

	public static function header(): void {
		if ( ! wp_is_block_theme() ) {
			get_header();
			return;
		}
		// Rendered before wp_head(), so the styles and scripts of these blocks are printed.
		$header       = self::part( 'header' );
		self::$footer = self::part( 'footer' );
		?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<?php self::head(); ?>
</head>
<body <?php body_class(); ?>>
	<?php wp_body_open(); ?>
	<div class="wp-site-blocks">
		<?php echo $header; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- rendered blocks. ?>
		<?php
	}

	public static function footer(): void {
		if ( ! wp_is_block_theme() ) {
			get_footer();
			return;
		}
		echo self::$footer; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- rendered blocks.
		?>
	</div>
	<?php wp_footer(); ?>
</body>
</html>
		<?php
	}

	/** wp_head() with exactly one title: themes, block themes and SEO plugins each print it differently. */
	public static function head(): void {
		ob_start();
		wp_head();
		$head = (string) ob_get_clean();
		if ( ! preg_match( '/<title[\s>]/i', $head ) ) {
			echo '<title>' . esc_html( wp_get_document_title() ) . "</title>\n";
		}
		echo $head; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_head() output.
	}

	private static function part( string $area ): string {
		$part = get_block_template( get_stylesheet() . '//' . $area, 'wp_template_part' );
		// Themes may name the part differently.
		$part = $part ?: ( get_block_templates( array( 'area' => $area ), 'wp_template_part' )[0] ?? null );
		if ( ! $part || '' === trim( (string) $part->content ) ) {
			return '';
		}
		return do_blocks( '<!-- wp:template-part ' . wp_json_encode( array( 'slug' => $part->slug, 'theme' => $part->theme, 'tagName' => $area ) ) . ' /-->' );
	}
}
