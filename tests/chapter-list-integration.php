<?php
/** Run from public root: tools\wp.cmd eval-file wp-content/plugins/wp-mangaverse/tests/chapter-list-integration.php */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) { exit( 1 ); }

global $wpdb;
$chapters_table = WP_Mangaverse\Database\Tables::name( 'chapters' );
$series_id = 0;
$original_get = $_GET;
$checks = 0;
$failure = null;
$assert = static function ( bool $condition, string $label ) use ( &$checks ): void {
	if ( ! $condition ) { throw new RuntimeException( 'FAIL: ' . $label ); }
	$checks++;
	WP_CLI::log( 'PASS: ' . $label );
};
$render = static function ( int $id, mixed $page = null ): string {
	unset( $_GET['chapter_page'] );
	if ( null !== $page ) { $_GET['chapter_page'] = $page; }
	ob_start();
	try { WP_Mangaverse\Frontend\ChapterList::render( $id ); return ob_get_contents(); }
	finally { ob_end_clean(); }
};
try {
	$series_id = wp_insert_post( array( 'post_type' => 'manga_series', 'post_status' => 'publish', 'post_title' => 'Mangaverse list fixture ' . wp_generate_uuid4() ), true );
	if ( is_wp_error( $series_id ) ) { throw new RuntimeException( $series_id->get_error_message() ); }
	$assert( str_contains( $render( $series_id ), 'No chapters have been published yet.' ), 'empty list message' );
	for ( $number = 1; $number <= 51; $number++ ) {
		if ( ! $wpdb->insert( $chapters_table, array( 'series_id' => $series_id, 'chapter_number' => $number, 'slug' => 'chapter-' . $number, 'status' => 'published', 'title' => 51 === $number ? '<script>alert(1)</script>' : '', 'is_locked' => 51 === $number ? 1 : 0, 'coin_price' => 51 === $number ? 10 : 0 ) ) ) { throw new RuntimeException( 'Fixture insert failed.' ); }
	}
	foreach ( array( 'draft', 'private', 'scheduled' ) as $offset => $status ) {
		$wpdb->insert( $chapters_table, array( 'series_id' => $series_id, 'chapter_number' => 100 + $offset, 'slug' => 'hidden-' . $status, 'title' => 'HIDDEN-' . $status, 'status' => $status ) );
	}
	$html = $render( $series_id );
	$assert( 50 === substr_count( $html, '<li>' ), 'first page bounded to 50 chapters' );
	$assert( strpos( $html, 'Chapter 51' ) < strpos( $html, 'Chapter 50' ), 'newest-first numeric order' );
	$assert( ! str_contains( $html, 'HIDDEN-' ), 'nonpublished chapters hidden' );
	$assert( str_contains( $html, '&lt;script&gt;alert(1)&lt;/script&gt;' ) && ! str_contains( $html, '<script>' ), 'chapter titles escaped' );
	$assert( str_contains( $html, 'Locked' ) && str_contains( $html, '10 coins' ), 'lock and coin labels' );
	$assert( str_contains( $html, 'mangaverse_chapter=chapter-51' ), 'reader link' );
	$assert( str_contains( $html, 'chapter_page=2#mangaverse-chapters' ) && str_contains( $html, 'rel="next"' ), 'next-page link and anchor' );
	$assert( ! str_contains( $html, 'rel="prev"' ) && str_contains( $html, 'Page 1 of 2' ), 'first-page navigation' );
	$html = $render( $series_id, '2' );
	$assert( 1 === substr_count( $html, '<li>' ) && str_contains( $html, 'Chapter 1' ), 'second page contains remaining chapter' );
	$assert( str_contains( $html, 'rel="prev"' ) && ! str_contains( $html, 'rel="next"' ), 'last-page navigation' );
	$http = wp_remote_get( get_permalink( $series_id ), array( 'timeout' => 15 ) );
	if ( is_wp_error( $http ) ) { throw new RuntimeException( 'Frontend HTTP check failed: ' . $http->get_error_message() ); }
	$body = wp_remote_retrieve_body( $http );
	$assert( 200 === wp_remote_retrieve_response_code( $http ) && str_contains( $body, 'Chapter 51' ), 'live series template renders chapter list' );
	$assert( str_contains( $body, 'series.css' ) && ! str_contains( $body, 'Chapters coming soon.' ), 'live template enqueues list styles and removes placeholder' );
	$assert( ! str_contains( $body, '<script>alert(1)</script>' ) && str_contains( $body, '&lt;script&gt;alert(1)&lt;/script&gt;' ), 'live template escapes chapter titles' );
	foreach ( array( '0', '-1', 'abc', '999999999999999999999', array( '2' ), '3' ) as $invalid ) {
		$html = $render( $series_id, $invalid );
		$assert( str_contains( $html, 'Back to the first page' ) && ! str_contains( $html, '<li>' ), 'invalid/out-of-range page is recoverable' );
	}
	foreach ( array( array( 'post_password' => 'secret' ), array( 'post_password' => '', 'post_status' => 'draft' ) ) as $update ) {
		wp_update_post( array_merge( array( 'ID' => $series_id ), $update ) );
		$html = $render( $series_id );
		$assert( ! str_contains( $html, '<li>' ) && str_contains( $html, 'No chapters are available.' ), 'hidden parent does not leak chapter list' );
	}
} catch ( Throwable $error ) { $failure = $error; }
finally {
	if ( is_int( $series_id ) && $series_id > 0 ) {
		$wpdb->delete( $chapters_table, array( 'series_id' => $series_id ) );
		wp_delete_post( $series_id, true );
	}
	$_GET = $original_get;
}
if ( $failure ) { WP_CLI::error( $failure->getMessage() ); }
WP_CLI::success( $checks . ' chapter-list checks passed; temporary fixtures removed.' );
