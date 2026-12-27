<?php
/** Assets and public context for the isolated vertical reader. */
namespace WP_Mangaverse\Frontend;
use WP_Mangaverse\API\Endpoints\Chapters;
defined( 'ABSPATH' ) || exit;
final class Reader {
	public static function session(): void {
		nocache_headers();
		header('Cache-Control: private, no-store, max-age=0');
		header('Vary: Cookie');
		wp_send_json_success(array('user_id'=>get_current_user_id(),'can_sync'=>is_user_logged_in() && current_user_can('read'),'nonce'=>is_user_logged_in()?wp_create_nonce('wp_rest'):''));
	}
	/** The admin bar would cover the reader's own top bar. */
	public static function admin_bar( mixed $show ): mixed {
		return get_query_var( 'mangaverse_chapter' ) ? false : $show;
	}
	public static function context(): array|\WP_Error {
		if ( get_queried_object_id() < 1 ) {
			return new \WP_Error( 'mangaverse_not_found', __( 'Chapter unavailable.', 'wp-mangaverse' ), array( 'status' => 404 ) );
		}
		$request = new \WP_REST_Request( 'GET' );
		$request->set_param( 'series_id', get_queried_object_id() );
		$request->set_param( 'slug', (string) get_query_var( 'mangaverse_chapter' ) );
		$result = ( new Chapters() )->by_slug( $request );
		return $result instanceof \WP_Error ? $result : $result->get_data();
	}
	public static function enqueue_assets(): void {
		if ( ! get_query_var( 'mangaverse_chapter' ) ) { return; }
		$version = (string) max( filemtime( WP_MANGAVERSE_DIR . 'assets/build/reader.js' ), filemtime( WP_MANGAVERSE_DIR . 'assets/build/reader-state.js' ), filemtime( WP_MANGAVERSE_DIR . 'assets/build/reader-window.js' ), filemtime( WP_MANGAVERSE_DIR . 'assets/build/reader.css' ) );
		wp_enqueue_style( 'mangaverse-reader', WP_MANGAVERSE_URL . 'assets/build/reader.css', array(), $version );
		wp_enqueue_script( 'mangaverse-reader-window', WP_MANGAVERSE_URL . 'assets/build/reader-window.js', array(), $version, true );
		wp_enqueue_script( 'mangaverse-reader-state', WP_MANGAVERSE_URL . 'assets/build/reader-state.js', array(), $version, true );
		wp_enqueue_script( 'mangaverse-reader', WP_MANGAVERSE_URL . 'assets/build/reader.js', array( 'mangaverse-reader-window', 'mangaverse-reader-state' ), $version, true );
		wp_localize_script( 'mangaverse-reader', 'mangaverseReaderText', array(
			'loading' => __( 'Loading chapter…', 'wp-mangaverse' ),
			'failed' => __( 'The chapter could not be loaded. Please try again.', 'wp-mangaverse' ),
			'locked' => __( 'This chapter is locked.', 'wp-mangaverse' ),
			'missing' => __( 'This chapter is unavailable.', 'wp-mangaverse' ),
			'empty' => __( 'This chapter has no pages yet.', 'wp-mangaverse' ),
			'retry' => __( 'Try again', 'wp-mangaverse' ),
			'imageFailed' => __( 'Image could not be loaded.', 'wp-mangaverse' ),
			'page' => __( 'Page %s', 'wp-mangaverse' ),
			'pageCount' => __( 'Page %1$s of %2$s', 'wp-mangaverse' ),
			'pageRange' => __( 'Pages %1$s–%2$s of %3$s', 'wp-mangaverse' ),
			'startScroll' => __( 'Start auto-scroll', 'wp-mangaverse' ),
			'stopScroll' => __( 'Stop auto-scroll', 'wp-mangaverse' ),
			'fullscreen' => __( 'Fullscreen', 'wp-mangaverse' ),
			'exitFullscreen' => __( 'Exit fullscreen', 'wp-mangaverse' ),
			'fullscreenFailed' => __( 'Fullscreen is unavailable in this browser.', 'wp-mangaverse' ),
			'chapter' => __( 'Chapter %s', 'wp-mangaverse' ),
			'previousChapter' => __( 'Previous chapter', 'wp-mangaverse' ),
			'nextChapter' => __( 'Next chapter', 'wp-mangaverse' ),
			'navigationFailed' => __( 'Chapter navigation is temporarily unavailable.', 'wp-mangaverse' ),
			'deviceSaved'=>__('Saved on this device.','wp-mangaverse'),
			'synced'=>__('Reading state synced.','wp-mangaverse'),
			'syncPending'=>__('Saved on this device. Sync will retry when connected.','wp-mangaverse'),
			'storageUnavailable'=>__('Device storage is unavailable. Offline changes may be lost when this page closes.','wp-mangaverse'),
			'conflict'=>__('A newer saved position exists. Choose which position to keep.','wp-mangaverse'),
			'bookmark'=>__('Bookmark page','wp-mangaverse'),
			'removeBookmark'=>__('Remove bookmark','wp-mangaverse'),
			'resume'=>__('Resume saved reading','wp-mangaverse'),
			'emptyBookmarks'=>__('No bookmarks yet.','wp-mangaverse'),
			'bookmarkLimit'=>__('The device bookmark limit is 100. Remove one to add another.','wp-mangaverse'),
		) );
	}
}
