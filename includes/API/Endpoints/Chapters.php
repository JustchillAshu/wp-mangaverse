<?php
/** Read-only chapter metadata and page manifests. */
namespace WP_Mangaverse\API\Endpoints;

use WP_Mangaverse\API\RestController;
use WP_Mangaverse\Database\Tables;
use WP_Mangaverse\Storage\StorageManager;

defined( 'ABSPATH' ) || exit;

final class Chapters {
	public function register_routes(): void {
		$id = array( 'type' => 'integer', 'minimum' => 1, 'maximum' => PHP_INT_MAX, 'required' => true );
		$public = array( 'methods' => 'GET', 'permission_callback' => '__return_true' );
		register_rest_route( RestController::REST_NAMESPACE, '/series/(?P<series_id>\d+)/chapters', array_merge( $public, array(
			'callback' => array( $this, 'collection' ),
			'args' => array(
				'series_id' => $id,
				'page' => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 2147483647, 'default' => 1 ),
				'per_page' => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 50 ),
				'order' => array( 'type' => 'string', 'enum' => array( 'asc', 'desc' ), 'default' => 'asc' ),
			),
		) ) );
		register_rest_route( RestController::REST_NAMESPACE, '/chapters/(?P<id>\d+)', array_merge( $public, array(
			'callback' => array( $this, 'item' ), 'args' => array( 'id' => $id ),
		) ) );
		register_rest_route( RestController::REST_NAMESPACE, '/chapters/(?P<id>\d+)/pages', array_merge( $public, array(
			'callback' => array( $this, 'pages' ), 'args' => array( 'id' => $id ),
		) ) );
		register_rest_route( RestController::REST_NAMESPACE, '/chapters/(?P<id>\d+)/navigation', array_merge( $public, array(
			'callback' => array( $this, 'navigation' ), 'args' => array( 'id' => $id ),
		) ) );
		register_rest_route( RestController::REST_NAMESPACE, '/series/(?P<series_id>\d+)/chapters/(?P<slug>[^/]+)', array_merge( $public, array(
			'callback' => array( $this, 'by_slug' ),
			'args' => array( 'series_id' => $id, 'slug' => array( 'type' => 'string', 'required' => true, 'maxLength' => 300 ) ),
		) ) );
	}

	/** Password-protected or unpublished series never expose chapter data. */
	private function public_series( int $id ): bool|\WP_Error {
		global $wpdb;
		// get_post() may hit cache and leave an unrelated earlier SQL error intact.
		$wpdb->last_error = '';
		$post = get_post( $id );
		if ( $error = $this->database_error() ) { return $error; }
		return $post && 'manga_series' === $post->post_type && 'publish' === $post->post_status && '' === $post->post_password;
	}

	private function missing(): \WP_Error {
		return new \WP_Error( 'mangaverse_not_found', __( 'Chapter or series not found.', 'wp-mangaverse' ), array( 'status' => 404 ) );
	}

	private function database_error(): ?\WP_Error {
		global $wpdb;
		return $wpdb->last_error ? new \WP_Error( 'mangaverse_database_unavailable', __( 'Chapter data is temporarily unavailable.', 'wp-mangaverse' ), array( 'status' => 503 ) ) : null;
	}

	private function chapter( int $id ): ?object {
		global $wpdb;
		$table = Tables::name( Tables::CHAPTERS );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d AND status = 'published'", $id ) );
		if ( $error = $this->database_error() ) { return $error; }
		if ( ! $row ) { return null; }
		$visible = $this->public_series( (int) $row->series_id );
		return $visible instanceof \WP_Error ? $visible : ( $visible ? $row : null );
	}

	private function metadata( object $row ): array {
		return array(
			'id' => (int) $row->id, 'series_id' => (int) $row->series_id,
			'chapter_number' => (string) $row->chapter_number, 'volume_number' => (string) $row->volume_number,
			'title' => (string) $row->title, 'slug' => (string) $row->slug,
			'page_count' => (int) $row->page_count, 'is_locked' => (bool) $row->is_locked,
			'coin_price' => (int) $row->coin_price, 'release_date' => $row->release_date,
			'url' => add_query_arg( 'mangaverse_chapter', $row->slug, get_permalink( (int) $row->series_id ) ),
		);
	}

	private function response( mixed $data ): \WP_REST_Response {
		$response = new \WP_REST_Response( $data );
		// User-independent payloads; revalidate so takedowns/locks are not stale.
		$response->header( 'Cache-Control', 'public, max-age=0, must-revalidate' );
		return $response;
	}

	public function collection( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		global $wpdb;
		$series = (int) $request['series_id'];
		$visible = $this->public_series( $series );
		if ( $visible instanceof \WP_Error ) { return $visible; }
		if ( ! $visible ) { return $this->missing(); }
		$table = Tables::name( Tables::CHAPTERS );
		$page = max( 1, (int) $request['page'] );
		$limit = max( 1, min( 100, (int) $request['per_page'] ) );
		$order = 'desc' === $request['order'] ? 'DESC' : 'ASC';
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE series_id = %d AND status = 'published'", $series ) );
		if ( $error = $this->database_error() ) { return $error; }
		if ( $page > 1 && ( $page - 1 ) * $limit >= $total ) {
			return new \WP_Error( 'mangaverse_invalid_page', __( 'Page exceeds available chapters.', 'wp-mangaverse' ), array( 'status' => 400 ) );
		}
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE series_id = %d AND status = 'published' ORDER BY chapter_number {$order}, id {$order} LIMIT %d OFFSET %d", $series, $limit, ( $page - 1 ) * $limit ) );
		if ( $error = $this->database_error() ) { return $error; }
		$response = $this->response( array_map( array( $this, 'metadata' ), $rows ) );
		$response->header( 'X-WP-Total', (string) $total );
		$response->header( 'X-WP-TotalPages', (string) ceil( $total / $limit ) );
		return $response;
	}

	public function item( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$row = $this->chapter( (int) $request['id'] );
		if ( $row instanceof \WP_Error ) { return $row; }
		return $row ? $this->response( $this->metadata( $row ) ) : $this->missing();
	}

	public function navigation( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		global $wpdb;
		$row = $this->chapter( (int) $request['id'] );
		if ( $row instanceof \WP_Error ) { return $row; }
		if ( ! $row ) { return $this->missing(); }
		$table = Tables::name( Tables::CHAPTERS );
		$result = array( 'previous' => null, 'next' => null );
		foreach ( array( 'previous' => array( '<', 'DESC' ), 'next' => array( '>', 'ASC' ) ) as $key => [ $operator, $order ] ) {
			$neighbor = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE series_id = %d AND status = 'published' AND chapter_number {$operator} %s ORDER BY chapter_number {$order} LIMIT 1", (int) $row->series_id, (string) $row->chapter_number ) );
			if ( $error = $this->database_error() ) { return $error; }
			if ( $neighbor ) { $result[ $key ] = $this->metadata( $neighbor ); }
		}
		return $this->response( $result );
	}

	public function by_slug( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		global $wpdb;
		$visible = $this->public_series( (int) $request['series_id'] );
		if ( $visible instanceof \WP_Error ) { return $visible; }
		if ( ! $visible ) { return $this->missing(); }
		$table = Tables::name( Tables::CHAPTERS );
		// Non-Latin slugs are stored percent-encoded, but arrive decoded (query strings),
		// as stored (pretty URLs) or double-encoded (REST paths). An exact match wins.
		$slug = (string) $request['slug'];
		$normalized = sanitize_title( rawurldecode( rawurldecode( $slug ) ) );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE series_id = %d AND slug IN (%s, %s) AND status = 'published' ORDER BY slug = %s DESC LIMIT 1", (int) $request['series_id'], $slug, $normalized, $slug ) );
		if ( $error = $this->database_error() ) { return $error; }
		return $row ? $this->response( $this->metadata( $row ) ) : $this->missing();
	}

	public function pages( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		global $wpdb;
		$row = $this->chapter( (int) $request['id'] );
		if ( $row instanceof \WP_Error ) { return $row; }
		if ( ! $row ) { return $this->missing(); }
		// Public manifests never vary by user; see PaidChapters for unlocked ones.
		if ( $row->is_locked ) {
			return new \WP_Error( 'mangaverse_chapter_locked', __( 'This chapter is locked.', 'wp-mangaverse' ), array( 'status' => 403 ) );
		}
		return $this->manifest( $row );
	}

	/** A public chapter row, whether locked or not. */
	public function find( int $id ): object {
		return $this->chapter( $id ) ?? $this->missing();
	}

	/** Image list of a chapter. Callers must have checked access. */
	public function manifest( object $row ): \WP_REST_Response|\WP_Error {
		global $wpdb;
		try {
			$driver = StorageManager::instance()->driver( (string) $row->storage_driver );
			if ( ! $driver->is_configured() ) { throw new \RuntimeException( 'Unconfigured driver' ); }
		} catch ( \InvalidArgumentException|\RuntimeException $error ) {
			return new \WP_Error( 'mangaverse_storage_unavailable', __( 'Chapter storage is unavailable.', 'wp-mangaverse' ), array( 'status' => 503 ) );
		}
		$table = Tables::name( Tables::PAGES );
		$pages = $wpdb->get_results( $wpdb->prepare( "SELECT page_index, object_key, mime_type, width, height FROM {$table} WHERE chapter_id = %d ORDER BY page_index ASC", (int) $row->id ) );
		if ( $error = $this->database_error() ) { return $error; }
		$manifest = array();
		try {
			foreach ( $pages as $page ) {
				$url = $driver->url( $page->object_key );
				if ( '' === $url ) { throw new \RuntimeException( 'Empty page URL' ); }
				$manifest[] = array( 'index' => (int) $page->page_index, 'url' => $url, 'mime_type' => $page->mime_type, 'width' => (int) $page->width, 'height' => (int) $page->height );
			}
		} catch ( \RuntimeException|\InvalidArgumentException $error ) {
			return new \WP_Error( 'mangaverse_storage_unavailable', __( 'Chapter storage is unavailable.', 'wp-mangaverse' ), array( 'status' => 503 ) );
		}
		return $this->response( array( 'chapter_id' => (int) $row->id, 'pages' => $manifest ) );
	}
}
