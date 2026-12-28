<?php
/** Anonymous chapter view counting. Stores daily totals only, nothing about the reader. */
namespace WP_Mangaverse\API\Endpoints;

use WP_Mangaverse\API\RestController;
use WP_Mangaverse\Core\PostTypes;
use WP_Mangaverse\Database\Tables;

defined( 'ABSPATH' ) || exit;

final class Views {

	/** Daily totals are only needed for the "popular" periods. */
	private const KEEP_DAYS = 60;

	public function register_routes(): void {
		register_rest_route( RestController::REST_NAMESPACE, '/chapters/(?P<id>\d+)/view', array(
			'methods'             => 'POST',
			'permission_callback' => '__return_true',
			'callback'            => array( $this, 'add' ),
			'args'                => array( 'id' => array( 'type' => 'integer', 'minimum' => 1, 'required' => true ) ),
		) );
	}

	/** The reader sends this at most once per chapter in 12 hours. */
	public function add( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		global $wpdb;
		// Same visibility rules as reading the chapter.
		$chapter = ( new Chapters() )->item( $request );
		if ( $chapter instanceof \WP_Error ) {
			return $chapter;
		}
		$chapter = $chapter->get_data();
		if ( $chapter['is_locked'] ) {
			return new \WP_Error( 'mangaverse_chapter_locked', __( 'This chapter is locked.', 'wp-mangaverse' ), array( 'status' => 403 ) );
		}
		$chapters = Tables::name( Tables::CHAPTERS );
		$views    = Tables::name( Tables::VIEWS );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// Keep updated_at: a view is not an edit, and sitemaps report that date.
		$saved = $wpdb->query( $wpdb->prepare( "UPDATE {$chapters} SET view_count = view_count + 1, updated_at = updated_at WHERE id = %d", $chapter['id'] ) )
			&& $wpdb->query( $wpdb->prepare( "INSERT INTO {$views} (series_id, view_day, views) VALUES (%d, %s, 1) ON DUPLICATE KEY UPDATE views = views + 1", $chapter['series_id'], gmdate( 'Y-m-d' ) ) );
		// phpcs:enable
		$response = $saved ? new \WP_REST_Response( null, 204 ) : new \WP_Error( 'mangaverse_database_unavailable', __( 'The view could not be saved.', 'wp-mangaverse' ), array( 'status' => 503 ) );
		if ( $saved ) {
			$response->header( 'Cache-Control', 'no-store' );
		}
		return $response;
	}

	/** Runs on deleted_post. */
	public static function forget( int $post_id, \WP_Post $post ): void {
		global $wpdb;
		if ( PostTypes::POST_TYPE === $post->post_type ) {
			$wpdb->delete( Tables::name( Tables::VIEWS ), array( 'series_id' => $post_id ), array( '%d' ) );
		}
	}

	/** Runs with the hourly release sweep. */
	public static function prune(): void {
		global $wpdb;
		$views = Tables::name( Tables::VIEWS );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$views} WHERE view_day < %s LIMIT 5000", gmdate( 'Y-m-d', time() - self::KEEP_DAYS * DAY_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}
}
