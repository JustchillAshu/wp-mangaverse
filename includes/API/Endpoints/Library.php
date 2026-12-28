<?php
/** Public display details for chapters named by a reader's progress or bookmarks. */
namespace WP_Mangaverse\API\Endpoints;

use WP_Mangaverse\API\RestController;
use WP_Mangaverse\Core\PostTypes;
use WP_Mangaverse\Core\RewriteRules;
use WP_Mangaverse\Database\Tables;

defined( 'ABSPATH' ) || exit;

final class Library {
	public function register_routes(): void {
		register_rest_route( RestController::REST_NAMESPACE, '/library/chapters', array(
			'methods'             => 'GET',
			'permission_callback' => '__return_true',
			'callback'            => array( $this, 'chapters' ),
			'args'                => array( 'ids' => array( 'type' => 'array', 'required' => true, 'minItems' => 1, 'maxItems' => 100, 'items' => array( 'type' => 'integer', 'minimum' => 1 ) ) ),
		) );
	}

	/** Unavailable chapters are left out; the response never depends on the visitor. */
	public function chapters( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		global $wpdb;
		$ids   = array_values( array_unique( array_map( 'intval', $request['ids'] ) ) );
		$table = Tables::name( Tables::CHAPTERS );
		$in    = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:disable WordPress.DB.PreparedSQL -- internal table names; IDs are prepared.
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT c.id, c.series_id, c.chapter_number, c.title, c.slug, c.page_count, n.chapter_number AS next_number, n.slug AS next_slug
			FROM {$table} c
			INNER JOIN {$wpdb->posts} p ON p.ID = c.series_id
			LEFT JOIN {$table} n ON n.id = (SELECT x.id FROM {$table} x WHERE x.series_id = c.series_id AND x.chapter_number > c.chapter_number AND x.status = 'published' AND x.is_locked = 0 AND x.page_count > 0 ORDER BY x.chapter_number ASC LIMIT 1)
			WHERE c.id IN ({$in}) AND c.status = 'published' AND c.is_locked = 0 AND p.post_type = %s AND p.post_status = 'publish' AND p.post_password = ''",
			array_merge( $ids, array( PostTypes::POST_TYPE ) )
		) );
		// phpcs:enable
		if ( $wpdb->last_error ) {
			return new \WP_Error( 'mangaverse_database_unavailable', __( 'Chapter data is temporarily unavailable.', 'wp-mangaverse' ), array( 'status' => 503 ) );
		}
		_prime_post_caches( array_unique( array_map( 'intval', array_column( $rows, 'series_id' ) ) ), false, true );
		$plain  = static fn( string $text ): string => html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$number = static fn( string $value ): string => rtrim( rtrim( $value, '0' ), '.' );
		$result = array();
		foreach ( $rows as $row ) {
			$series   = (int) $row->series_id;
			$cover    = wp_get_attachment_image_src( (int) get_post_thumbnail_id( $series ), 'medium' );
			$result[] = array(
				'id'         => (int) $row->id,
				'number'     => $number( $row->chapter_number ),
				'title'      => (string) $row->title,
				'url'        => RewriteRules::chapter_url( $series, $row->slug ),
				'page_count' => (int) $row->page_count,
				'next'       => null === $row->next_slug ? null : array( 'number' => $number( $row->next_number ), 'url' => RewriteRules::chapter_url( $series, $row->next_slug ) ),
				'series'     => array( 'id' => $series, 'title' => $plain( get_the_title( $series ) ), 'url' => get_permalink( $series ), 'cover' => $cover ? $cover[0] : '' ),
			);
		}
		$response = new \WP_REST_Response( $result );
		$response->header( 'Cache-Control', 'public, max-age=0, must-revalidate' );
		return $response;
	}
}
