<?php
/**
 * Reader library: "Continue reading" and bookmarks, as a block and shortcode.
 *
 * The markup is identical for everyone and filled in by the browser, so it is
 * safe to cache. Guests see what is saved on their device.
 *
 * @package WP_Mangaverse
 */

namespace WP_Mangaverse\Frontend;

use WP_Mangaverse\Core\PostTypes;
use WP_Mangaverse\Settings;

defined( 'ABSPATH' ) || exit;

final class Library {

	public const BLOCK = 'mangaverse/library';

	/** Runs on init. */
	public static function register(): void {
		$file = WP_MANGAVERSE_DIR . 'assets/build/library-block.js';
		wp_register_script( 'mangaverse-library-block', WP_MANGAVERSE_URL . 'assets/build/library-block.js', array( 'wp-blocks', 'wp-element', 'wp-block-editor', 'wp-i18n' ), (string) filemtime( $file ), true );
		register_block_type( self::BLOCK, array(
			'api_version'     => 3,
			'title'           => __( 'Manga library', 'wp-mangaverse' ),
			'category'        => 'widgets',
			'editor_script'   => 'mangaverse-library-block',
			'render_callback' => array( self::class, 'render' ),
			'supports'        => array( 'html' => false, 'multiple' => false ),
		) );
		add_shortcode( 'mangaverse_library', array( self::class, 'render' ) );
	}

	/** Address of the chosen library page, or an empty string. */
	public static function url(): string {
		$page = (int) Settings::instance()->get( 'library_page', 0 );
		return $page && 'publish' === get_post_status( $page ) ? (string) get_permalink( $page ) : '';
	}

	public static function create_page(): int {
		$id = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => __( 'My library', 'wp-mangaverse' ), 'post_content' => '<!-- wp:' . self::BLOCK . ' /-->', 'comment_status' => 'closed' ) );
		return is_wp_error( $id ) ? 0 : (int) $id;
	}

	public static function enqueue(): void {
		ChapterList::enqueue_style();
		wp_enqueue_script( 'mangaverse-library', WP_MANGAVERSE_URL . 'assets/build/library.js', array(), (string) filemtime( WP_MANGAVERSE_DIR . 'assets/build/library.js' ), true );
		if ( wp_scripts()->get_data( 'mangaverse-library', 'before' ) ) {
			return;
		}
		$config = array(
			'rest'    => rest_url( 'wp-mangaverse/v1' ),
			'session' => admin_url( 'admin-ajax.php?action=mangaverse_reader_session' ),
			'text'    => array(
				/* translators: %s: chapter number. */
				'chapter'  => __( 'Chapter %s', 'wp-mangaverse' ),
				/* translators: 1: page, 2: number of pages. */
				'page'     => __( 'Page %1$s of %2$s', 'wp-mangaverse' ),
				'continue' => __( 'Continue', 'wp-mangaverse' ),
				/* translators: %s: chapter number. */
				'next'     => __( 'Read chapter %s', 'wp-mangaverse' ),
				'caughtUp' => __( 'You’re up to date', 'wp-mangaverse' ),
				/* translators: 1: chapter number, 2: page. */
				'resume'   => __( 'Continue chapter %1$s, page %2$s', 'wp-mangaverse' ),
				'open'     => __( 'Open', 'wp-mangaverse' ),
				'remove'   => __( 'Remove', 'wp-mangaverse' ),
				/* translators: 1: series title, 2: page. */
				'removeOf' => __( 'Remove bookmark: %1$s, page %2$s', 'wp-mangaverse' ),
				'failed'   => __( 'Your library could not be loaded.', 'wp-mangaverse' ),
				'notSaved' => __( 'The bookmark could not be removed. Please try again.', 'wp-mangaverse' ),
			),
		);
		wp_add_inline_script( 'mangaverse-library', 'window.mangaverseLibrary = ' . wp_json_encode( $config, JSON_HEX_TAG ) . ';', 'before' );
	}

	public static function render(): string {
		self::enqueue();
		$login = wp_login_url( (string) get_permalink() );
		ob_start();
		?>
		<div class="mangaverse-library" data-mv-library>
			<p class="mangaverse-library__guest" data-guest hidden>
				<?php esc_html_e( 'This list is saved on this device only.', 'wp-mangaverse' ); ?>
				<a href="<?php echo esc_url( $login ); ?>"><?php esc_html_e( 'Log in', 'wp-mangaverse' ); ?></a> <?php esc_html_e( 'to keep your reading in sync everywhere.', 'wp-mangaverse' ); ?>
			</p>
			<p class="mangaverse-library__status" role="status" data-status><?php esc_html_e( 'Loading your library…', 'wp-mangaverse' ); ?></p>
			<button type="button" class="wp-element-button" data-retry hidden><?php esc_html_e( 'Try again', 'wp-mangaverse' ); ?></button>
			<noscript><p><?php esc_html_e( 'The library requires JavaScript.', 'wp-mangaverse' ); ?></p></noscript>
			<div data-content hidden>
				<section>
					<h2><?php esc_html_e( 'Continue reading', 'wp-mangaverse' ); ?></h2>
					<ul class="mangaverse-library__reading" data-reading></ul>
					<div class="mangaverse-empty" data-no-reading hidden>
						<p><?php esc_html_e( 'Series you start reading will show up here.', 'wp-mangaverse' ); ?></p>
						<p><a href="<?php echo esc_url( (string) get_post_type_archive_link( PostTypes::POST_TYPE ) ); ?>"><?php esc_html_e( 'Find something to read', 'wp-mangaverse' ); ?></a></p>
					</div>
					<p><button type="button" class="wp-element-button" data-more="reading" hidden><?php esc_html_e( 'Show more', 'wp-mangaverse' ); ?></button></p>
				</section>
				<section>
					<h2><?php esc_html_e( 'Bookmarks', 'wp-mangaverse' ); ?></h2>
					<p role="alert" data-error hidden></p>
					<ul class="mangaverse-library__bookmarks" data-bookmarks></ul>
					<div class="mangaverse-empty" data-no-bookmarks hidden><p><?php esc_html_e( 'Tap the bookmark icon while reading to save a page here.', 'wp-mangaverse' ); ?></p></div>
					<p><button type="button" class="wp-element-button" data-more="bookmarks" hidden><?php esc_html_e( 'Show more', 'wp-mangaverse' ); ?></button></p>
				</section>
			</div>
		</div>
		<?php
		return (string) ob_get_clean();
	}
}
