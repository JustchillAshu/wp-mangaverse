<?php
/** Run with: tools\wp.cmd eval-file wp-content/plugins/wp-mangaverse/tests/chapter-api-integration.php */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) { exit( 1 ); }

global $wpdb;
$chapters_table = WP_Mangaverse\Database\Tables::name( 'chapters' );
$pages_table = WP_Mangaverse\Database\Tables::name( 'pages' );
$series_ids = array();
$chapter_ids = array();
$original_user = get_current_user_id();
$checks = 0;
$assert = static function ( bool $condition, string $label ) use ( &$checks ): void {
	if ( ! $condition ) { throw new RuntimeException( 'FAIL: ' . $label ); }
	$checks++;
	WP_CLI::log( 'PASS: ' . $label );
};
$get = static function ( string $route, array $params = array(), string $method = 'GET' ): WP_REST_Response {
	$request = new WP_REST_Request( $method, '/wp-mangaverse/v1' . $route );
	$request->set_query_params( $params );
	return rest_do_request( $request );
};
$failure = null;
try {
	$assert( '1' === $wpdb->get_var( 'SELECT 1' ), 'database connection' );
	$assert( WP_Mangaverse\Database\Migrations::DB_VERSION === get_option( 'wp_mangaverse_db_version' ), 'schema version' );
	foreach ( array( 'publish', 'draft' ) as $status ) {
		$id = wp_insert_post( array( 'post_type' => 'manga_series', 'post_status' => $status, 'post_title' => 'Mangaverse API fixture ' . wp_generate_uuid4() ), true );
		if ( is_wp_error( $id ) ) { throw new RuntimeException( $id->get_error_message() ); }
		$series_ids[] = (int) $id;
	}
	foreach ( array( array( '2.00', 'published', 0 ), array( '10.50', 'published', 1 ), array( '3.00', 'draft', 0 ), array( '4.00', 'private', 0 ), array( '5.00', 'scheduled', 0 ) ) as [ $number, $status, $locked ] ) {
		$ok = $wpdb->insert( $chapters_table, array( 'series_id' => $series_ids[0], 'chapter_number' => $number, 'slug' => 'fixture-' . str_replace( '.', '-', $number ), 'status' => $status, 'is_locked' => $locked, 'page_count' => 2, 'storage_driver' => 'local' ) );
		if ( ! $ok ) { throw new RuntimeException( 'Fixture chapter insert failed.' ); }
		$chapter_ids[] = (int) $wpdb->insert_id;
	}
	foreach ( array( 2, 1 ) as $index ) {
		if ( ! $wpdb->insert( $pages_table, array( 'chapter_id' => $chapter_ids[0], 'page_index' => $index, 'object_key' => 'api-fixture/' . $index . '.webp', 'mime_type' => 'image/webp', 'width' => 800, 'height' => 1200 ) ) ) { throw new RuntimeException( 'Fixture page insert failed.' ); }
	}
	if ( ! $wpdb->insert( $chapters_table, array( 'series_id' => $series_ids[1], 'chapter_number' => '100.00', 'slug' => 'other-series', 'status' => 'published' ) ) ) { throw new RuntimeException( 'Other-series fixture insert failed.' ); }
	$chapter_ids[] = (int) $wpdb->insert_id;
	wp_set_current_user( 0 );
	$list_route = '/series/' . $series_ids[0] . '/chapters';
	$response = $get( $list_route );
	$data = $response->get_data();
	$assert( 200 === $response->get_status() && array_column( $data, 'chapter_number' ) === array( '2.00', '10.50' ), 'real SQL numeric order and published-only filtering' );
	$headers = $response->get_headers();
	$assert( '2' === $headers['X-WP-Total'], 'real pagination totals' );
	$navigation = $get( '/chapters/' . $chapter_ids[0] . '/navigation' );
	$assert( 200 === $navigation->get_status() && null === $navigation->get_data()['previous'] && $chapter_ids[1] === $navigation->get_data()['next']['id'], 'navigation first boundary and decimal order' );
	$assert( true === $navigation->get_data()['next']['is_locked'] && ! isset( $navigation->get_data()['next']['pages'] ), 'locked neighbor metadata only' );
	$navigation = $get( '/chapters/' . $chapter_ids[1] . '/navigation' )->get_data();
	$assert( $chapter_ids[0] === $navigation['previous']['id'] && null === $navigation['next'], 'navigation last boundary skips nonpublished chapters' );
	$response = $get( $list_route, array( 'per_page' => 1, 'page' => 2, 'order' => 'desc' ) );
	$assert( $chapter_ids[0] === $response->get_data()[0]['id'], 'real descending pagination' );
	foreach ( array( array( 'per_page' => 101 ), array( 'page' => 0 ), array( 'order' => 'invalid' ), array( 'page' => 9 ), array( 'page' => '999999999999999999999999' ) ) as $params ) {
		$assert( 400 === $get( $list_route, $params )->get_status(), 'REST rejects invalid pagination/order' );
	}
	$assert( 400 === $get( '/chapters/0' )->get_status(), 'REST rejects zero ID' );
	$assert( 400 === $get( '/chapters/999999999999999999999999' )->get_status(), 'REST rejects overflowing ID' );
	$assert( 200 === $get( $list_route . '/fixture-2-00' )->get_status(), 'real slug lookup' );
	$assert( 404 === $get( '/series/' . $series_ids[1] . '/chapters/fixture-2-00' )->get_status(), 'draft parent is hidden' );
	foreach ( array_slice( $chapter_ids, 2 ) as $id ) {
		$assert( 404 === $get( '/chapters/' . $id )->get_status(), 'nonpublic chapter hidden' );
		$assert( 404 === $get( '/chapters/' . $id . '/navigation' )->get_status(), 'nonpublic chapter navigation hidden' );
	}
	$response = $get( '/chapters/' . $chapter_ids[0] . '/pages' );
	$pages = $response->get_data()['pages'] ?? array();
	$assert( 200 === $response->get_status() && array_column( $pages, 'index' ) === array( 1, 2 ), 'real page ordering' );
	$assert( 800 === $pages[0]['width'] && str_ends_with( $pages[0]['url'], '/api-fixture/1.webp' ), 'real local driver manifest' );
	$assert( ! isset( $pages[0]['object_key'] ), 'no object key field' );
	$anonymous_data = $get( '/chapters/' . $chapter_ids[0] )->get_data();
	$admins = get_users( array( 'role' => 'administrator', 'fields' => 'ID', 'number' => 1 ) );
	if ( $admins ) { wp_set_current_user( (int) $admins[0] ); }
	$assert( $anonymous_data === $get( '/chapters/' . $chapter_ids[0] )->get_data(), 'metadata independent of logged-in user' );
	$assert( 403 === $get( '/chapters/' . $chapter_ids[1] . '/pages' )->get_status(), 'locked pages denied even for admin' );
	$assert( 404 === $get( '/chapters/' . $chapter_ids[3] )->get_status(), 'private chapter hidden even for admin' );
	wp_update_post( array( 'ID' => $series_ids[0], 'post_password' => 'fixture-password' ) );
	$assert( 404 === $get( '/chapters/' . $chapter_ids[0] )->get_status(), 'password-protected parent hidden' );
	$assert( 404 === $get( '/chapters/' . $chapter_ids[0] . '/navigation' )->get_status(), 'password-protected chapter navigation hidden' );
	$assert( 404 === $get( $list_route )->get_status(), 'password-protected parent list hidden' );
	wp_update_post( array( 'ID' => $series_ids[0], 'post_password' => '' ) );
	$assert( 404 === $get( '/chapters/' . $chapter_ids[0], array(), 'POST' )->get_status(), 'write method not registered' );
	$wpdb->update( $chapters_table, array( 'storage_driver' => 'not-a-driver' ), array( 'id' => $chapter_ids[0] ) );
	$assert( 503 === $get( '/chapters/' . $chapter_ids[0] . '/pages' )->get_status(), 'unknown driver fails closed' );
} catch ( Throwable $error ) {
	$failure = $error;
} finally {
	foreach ( $chapter_ids as $id ) {
		$wpdb->delete( $pages_table, array( 'chapter_id' => $id ) );
		$wpdb->delete( $chapters_table, array( 'id' => $id ) );
	}
	foreach ( $series_ids as $id ) { wp_delete_post( $id, true ); }
	wp_set_current_user( $original_user );
}
if ( $failure ) { WP_CLI::error( $failure->getMessage() ); }
WP_CLI::success( $checks . ' integration checks passed; temporary fixtures removed.' );
