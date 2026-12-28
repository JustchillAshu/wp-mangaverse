<?php
/**
 * Isolated reader canvas — the "reader island" (spec §6, §10.1).
 *
 * Deliberately renders NO theme chrome: a minimal document so the reader
 * bundle (Phase 3) mounts against a clean DOM regardless of active theme.
 *
 * @package WP_Mangaverse
 */

defined( 'ABSPATH' ) || exit;

$context = \WP_Mangaverse\Frontend\Reader::context();
$error = $context instanceof WP_Error;
$paid   = ! $error && $context['is_locked'] && \WP_Mangaverse\Core\Access::can_read( (object) $context, get_current_user_id() );
$locked = ! $error && $context['is_locked'] && ! $paid;
if ( $error || $locked ) {
	status_header( $error ? ( $context->get_error_data()['status'] ?? 404 ) : 403 );
}
if ( $error || $locked || $paid ) {
	// Differs per reader: must never be cached.
	nocache_headers();
}
$heading = \WP_Mangaverse\Frontend\ChapterSeo::heading( $context );
$navigation = null;
if ( ! $error ) {
	$navigation_request = new WP_REST_Request( 'GET' );
	$navigation_request->set_param( 'id', $context['id'] );
	$navigation_response = ( new \WP_Mangaverse\API\Endpoints\Chapters() )->navigation( $navigation_request );
	if ( ! is_wp_error( $navigation_response ) ) { $navigation = $navigation_response->get_data(); }
}
$links = array( 'previous' => __( 'Previous chapter', 'wp-mangaverse' ), 'next' => __( 'Next chapter', 'wp-mangaverse' ) );
?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>">
	<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
	<?php \WP_Mangaverse\Frontend\Layout::head(); ?>
	<?php // Last, to override themes that animate page changes: jumping to a saved page during that animation crashes WebKit. ?>
	<style>@view-transition { navigation: none; }</style>
</head>
<body class="mangaverse-reader">
	<?php wp_body_open(); ?>
	<header class="mv-reader-toolbar">
		<?php if ( ! $error ) : ?>
			<a class="mv-icon mv-icon--back" href="<?php echo esc_url( get_permalink( $context['series_id'] ) ); ?>"><?php esc_html_e( 'Back to series', 'wp-mangaverse' ); ?></a>
		<?php endif; ?>
		<div class="mv-reader-heading">
			<?php if ( ! $error ) : ?><span class="mv-reader-series"><?php echo esc_html( get_the_title( $context['series_id'] ) ); ?></span><?php endif; ?>
			<h1><?php echo esc_html( $heading ); ?></h1>
		</div>
		<?php if ( ! $error && ! $locked ) : ?>
			<button id="mv-reader-fullscreen" class="mv-icon mv-icon--fullscreen" type="button" aria-pressed="false" hidden><?php esc_html_e( 'Fullscreen', 'wp-mangaverse' ); ?></button>
			<button id="mv-reader-bookmark" class="mv-icon mv-icon--bookmark" type="button" aria-pressed="false"><?php esc_html_e( 'Bookmark page', 'wp-mangaverse' ); ?></button>
			<button id="mv-reader-settings" class="mv-icon mv-icon--settings" type="button" aria-expanded="false" aria-controls="mv-reader-panel" hidden><?php esc_html_e( 'Reader settings', 'wp-mangaverse' ); ?></button>
		<?php endif; ?>
		<span class="mv-reader-progress-line" aria-hidden="true"></span>
	</header>

	<div class="mv-reader-toasts">
		<p id="mv-reader-announcement" role="status" aria-live="polite"></p>
		<?php if ( ! $error && ! $locked ) : ?>
			<button id="mv-reader-resume" type="button" hidden><?php esc_html_e( 'Resume saved reading', 'wp-mangaverse' ); ?></button>
			<div id="mv-reader-conflict" role="alert" hidden>
				<p><?php esc_html_e( 'You read further on another device.', 'wp-mangaverse' ); ?></p>
				<button id="mv-reader-use-cloud" type="button"><?php esc_html_e( 'Use synced position', 'wp-mangaverse' ); ?></button>
				<button id="mv-reader-use-device" type="button"><?php esc_html_e( 'Keep this device position', 'wp-mangaverse' ); ?></button>
			</div>
		<?php endif; ?>
	</div>

	<?php if ( ! $error && ! $locked ) : ?>
	<aside id="mv-reader-panel" class="mv-reader-panel" tabindex="-1" aria-label="<?php esc_attr_e( 'Reader settings', 'wp-mangaverse' ); ?>" hidden>
		<div class="mv-panel-head">
			<h2><?php esc_html_e( 'Reader settings', 'wp-mangaverse' ); ?></h2>
			<button id="mv-reader-panel-close" class="mv-icon mv-icon--close" type="button"><?php esc_html_e( 'Close settings', 'wp-mangaverse' ); ?></button>
		</div>
		<div id="mv-reader-modes" class="mv-panel-group" hidden>
			<div class="mv-field">
				<label for="mv-reader-mode"><?php esc_html_e( 'Reading mode', 'wp-mangaverse' ); ?></label>
				<select id="mv-reader-mode" data-segmented>
					<option value="vertical"><?php esc_html_e( 'Vertical', 'wp-mangaverse' ); ?></option>
					<option value="single"><?php esc_html_e( 'Single page', 'wp-mangaverse' ); ?></option>
					<option value="spread"><?php esc_html_e( 'Double page', 'wp-mangaverse' ); ?></option>
				</select>
			</div>
			<div class="mv-field mv-field--direction">
				<label for="mv-reader-direction"><?php esc_html_e( 'Direction', 'wp-mangaverse' ); ?></label>
				<select id="mv-reader-direction" data-segmented disabled>
					<option value="ltr"><?php esc_html_e( 'Left to right', 'wp-mangaverse' ); ?></option>
					<option value="rtl"><?php esc_html_e( 'Right to left', 'wp-mangaverse' ); ?></option>
				</select>
			</div>
			<label id="mv-reader-cover-label" class="mv-switch" hidden><span><?php esc_html_e( 'First page alone', 'wp-mangaverse' ); ?></span><input id="mv-reader-cover" type="checkbox" checked></label>
		</div>
		<div id="mv-reader-controls" class="mv-panel-group" hidden>
			<div class="mv-field">
				<label for="mv-reader-appearance"><?php esc_html_e( 'Appearance', 'wp-mangaverse' ); ?></label>
				<select id="mv-reader-appearance" data-segmented><option value="dark"><?php esc_html_e( 'Dark', 'wp-mangaverse' ); ?></option><option value="light"><?php esc_html_e( 'Light', 'wp-mangaverse' ); ?></option><option value="sepia"><?php esc_html_e( 'Sepia', 'wp-mangaverse' ); ?></option></select>
			</div>
			<div class="mv-field">
				<label for="mv-reader-fit"><?php esc_html_e( 'Image fit', 'wp-mangaverse' ); ?></label>
				<select id="mv-reader-fit" data-segmented><option value="width"><?php esc_html_e( 'Fit width', 'wp-mangaverse' ); ?></option><option value="page"><?php esc_html_e( 'Fit page', 'wp-mangaverse' ); ?></option></select>
			</div>
			<div class="mv-field">
				<label for="mv-reader-brightness"><?php esc_html_e( 'Brightness', 'wp-mangaverse' ); ?></label>
				<input id="mv-reader-brightness" type="range" min="20" max="100" value="100">
			</div>
			<div class="mv-field mv-field--scroll">
				<label for="mv-reader-speed"><?php esc_html_e( 'Scroll speed', 'wp-mangaverse' ); ?></label>
				<input id="mv-reader-speed" type="range" min="10" max="200" value="40">
				<button id="mv-reader-autoscroll" type="button" aria-pressed="false"><?php esc_html_e( 'Start auto-scroll', 'wp-mangaverse' ); ?></button>
			</div>
			<label class="mv-switch mv-field--scroll"><span><?php esc_html_e( 'Continue to next chapter', 'wp-mangaverse' ); ?></span><input id="mv-reader-continue" type="checkbox"></label>
		</div>
		<div id="mv-reader-state" class="mv-panel-group" hidden>
			<h3><?php esc_html_e( 'Bookmarks', 'wp-mangaverse' ); ?></h3>
			<div class="mv-field">
				<label for="mv-reader-bookmark-label"><?php esc_html_e( 'Note for the next bookmark (optional)', 'wp-mangaverse' ); ?></label>
				<input id="mv-reader-bookmark-label" type="text" maxlength="100">
			</div>
			<ul id="mv-reader-bookmarks"></ul>
			<button id="mv-reader-bookmarks-more" type="button" hidden><?php esc_html_e( 'Load more bookmarks', 'wp-mangaverse' ); ?></button>
			<p class="mv-reader-sync"><span id="mv-reader-sync-status" role="status" aria-live="polite"></span> <button id="mv-reader-sync-retry" type="button" hidden><?php esc_html_e( 'Retry sync', 'wp-mangaverse' ); ?></button></p>
		</div>
		<details class="mv-panel-group"><summary><?php esc_html_e( 'Keyboard shortcuts', 'wp-mangaverse' ); ?></summary>
			<dl class="mv-shortcuts">
				<?php
				foreach ( array(
					'F'         => __( 'Fullscreen', 'wp-mangaverse' ),
					'Space'     => __( 'Auto-scroll', 'wp-mangaverse' ),
					'PgUp PgDn' => __( 'Previous / next page', 'wp-mangaverse' ),
					'← →'       => __( 'Turn page in paged modes', 'wp-mangaverse' ),
					'[ ]'       => __( 'Previous / next chapter', 'wp-mangaverse' ),
					'Home End'  => __( 'First / last page', 'wp-mangaverse' ),
				) as $keys => $action ) :
					?>
					<div><dt><kbd><?php echo esc_html( $keys ); ?></kbd></dt><dd><?php echo esc_html( $action ); ?></dd></div>
				<?php endforeach; ?>
			</dl>
		</details>
	</aside>
	<?php endif; ?>

	<main id="mangaverse-reader-root"
		data-series-id="<?php echo esc_attr( $error ? 0 : $context['series_id'] ); ?>"
		data-chapter="<?php echo esc_attr( $error ? '' : $context['slug'] ); ?>"
		data-rest="<?php echo esc_url( rest_url( 'wp-mangaverse/v1' ) ); ?>"
		data-session="<?php echo esc_url( admin_url( 'admin-ajax.php?action=mangaverse_reader_session' ) ); ?>"
		<?php if ( $paid ) : ?>data-private="<?php echo esc_attr( $context['slug'] ); ?>" data-nonce="<?php echo esc_attr( wp_create_nonce( 'wp_rest' ) ); ?>"<?php endif; ?>
		data-disabled="<?php echo ( $error || $locked ) ? '1' : '0'; ?>">
		<p id="mv-reader-status" role="status" aria-live="polite"><?php
			echo esc_html( $error ? __( 'This chapter is unavailable.', 'wp-mangaverse' ) : ( $locked ? __( 'This chapter is locked.', 'wp-mangaverse' ) : __( 'Loading chapter…', 'wp-mangaverse' ) ) );
		?></p>
		<?php if ( $locked ) { \WP_Mangaverse\Frontend\CoinShop::render_unlock( $context ); } ?>
		<div id="mv-reader-pages" aria-label="<?php esc_attr_e( 'Chapter pages', 'wp-mangaverse' ); ?>"></div>
		<nav id="mv-reader-chapters" aria-label="<?php esc_attr_e( 'Chapter navigation', 'wp-mangaverse' ); ?>">
			<?php if ( $navigation ) : ?>
				<?php foreach ( $links as $key => $label ) : ?>
					<?php if ( $navigation[ $key ] ) : ?>
						<a id="mv-reader-chapter-<?php echo esc_attr( $key ); ?>" rel="<?php echo 'previous' === $key ? 'prev' : 'next'; ?>" href="<?php echo esc_url( $navigation[ $key ]['url'] ); ?>" data-locked="<?php echo $navigation[ $key ]['is_locked'] ? '1' : '0'; ?>"><?php echo esc_html( $label ); ?></a>
					<?php endif; ?>
				<?php endforeach; ?>
			<?php elseif ( ! $error ) : ?><p><?php esc_html_e( 'Chapter navigation is temporarily unavailable.', 'wp-mangaverse' ); ?></p><?php endif; ?>
		</nav>
		<noscript>
			<p><?php echo esc_html__( 'The reader requires JavaScript.', 'wp-mangaverse' ); ?></p>
		</noscript>
	</main>

	<?php if ( ! $error ) : ?>
	<div id="mv-reader-paging" hidden>
		<button id="mv-reader-previous" type="button"><?php esc_html_e( 'Previous page', 'wp-mangaverse' ); ?></button>
		<button id="mv-reader-next" type="button"><?php esc_html_e( 'Next page', 'wp-mangaverse' ); ?></button>
	</div>
	<div class="mv-reader-dock">
		<nav class="mv-reader-chapter-quick" aria-label="<?php esc_attr_e( 'Chapter shortcuts', 'wp-mangaverse' ); ?>">
			<?php foreach ( $navigation ? $links : array() as $key => $label ) : ?>
				<?php if ( $navigation[ $key ] ) : ?><a id="mv-reader-toolbar-chapter-<?php echo esc_attr( $key ); ?>" data-locked="<?php echo $navigation[ $key ]['is_locked'] ? '1' : '0'; ?>" href="<?php echo esc_url( $navigation[ $key ]['url'] ); ?>"><?php echo esc_html( $label ); ?></a><?php endif; ?>
			<?php endforeach; ?>
		</nav>
		<div class="mv-reader-jump">
			<span id="mv-reader-progress"></span>
			<label for="mv-reader-jump" id="mv-reader-jump-label" hidden><?php esc_html_e( 'Jump to page', 'wp-mangaverse' ); ?></label>
			<select id="mv-reader-jump" hidden></select>
		</div>
	</div>
	<?php endif; ?>

	<?php wp_footer(); ?>
</body>
</html>
