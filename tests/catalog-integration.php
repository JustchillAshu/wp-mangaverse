<?php
/** Run from public root: tools\wp.cmd eval-file wp-content/plugins/wp-mangaverse/tests/catalog-integration.php */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) { exit( 1 ); }

global $wpdb;
$chapters = WP_Mangaverse\Database\Tables::name( 'chapters' );
$token = 'mvcat' . strtolower( wp_generate_password( 8, false ) );
$size = (int) WP_Mangaverse\Settings::instance()->get( 'catalog_per_page' );
$ids = array();
$term = 0;
$checks = 0;
$failure = null;
$assert = static function ( bool $condition, string $label ) use ( &$checks ): void {
	if ( ! $condition ) { throw new RuntimeException( 'FAIL: ' . $label ); }
	$checks++;
	WP_CLI::log( 'PASS: ' . $label );
};
$fetch = static function ( string $url ) use ( $token ): array {
	$response = wp_remote_get( $url, array( 'timeout' => 20 ) );
	if ( is_wp_error( $response ) ) { throw new RuntimeException( $response->get_error_message() ); }
	$html = wp_remote_retrieve_body( $response );
	preg_match_all( '~<h2>' . $token . ' (\w+)</h2>~', $html, $titles );
	return array( 'html' => $html, 'titles' => $titles[1], 'code' => wp_remote_retrieve_response_code( $response ) );
};
$archive = get_post_type_archive_link( 'manga_series' );
$add = static function ( string $name, array $extra = array() ) use ( &$ids, $token ): int {
	$id = wp_insert_post( array_merge( array( 'post_type' => 'manga_series', 'post_status' => 'publish', 'post_title' => $token . ' ' . $name, 'post_date' => '2020-01-01 00:00:00' ), $extra ), true );
	if ( is_wp_error( $id ) ) { throw new RuntimeException( $id->get_error_message() ); }
	return $ids[ $name ] = $id;
};
try {
	foreach ( array( 'Alpha' => '2021-01-01', 'Beta' => '2023-01-01', 'Gamma' => '2022-01-01' ) as $name => $date ) {
		$add( $name );
		$wpdb->insert( $chapters, array( 'series_id' => $ids[ $name ], 'chapter_number' => 1, 'slug' => 'first', 'status' => 'published', 'release_date' => $date . ' 00:00:00' ) );
	}
	$wpdb->insert( $chapters, array( 'series_id' => $ids['Alpha'], 'chapter_number' => 2.5, 'slug' => 'second', 'status' => 'published', 'release_date' => '2021-02-01 00:00:00' ) );
	$wpdb->insert( $chapters, array( 'series_id' => $ids['Alpha'], 'chapter_number' => 9, 'slug' => 'hidden-draft', 'status' => 'draft', 'release_date' => '2025-01-01 00:00:00' ) );
	$add( 'Draft', array( 'post_status' => 'draft' ) );
	$created = wp_insert_term( $token, 'manga_genre' );
	$term = (int) $created['term_id'];
	wp_set_object_terms( $ids['Alpha'], array( $term ), 'manga_genre' );
	$search = add_query_arg( 'mv_q', $token, $archive );

	$page = $fetch( $search );
	$assert( array( 'Beta', 'Gamma', 'Alpha' ) === $page['titles'], 'sorted by latest published chapter; drafts ignored' );
	$assert( str_contains( $page['html'], 'Chapter 2.5' ) && str_contains( $page['html'], '2 chapters' ) && ! str_contains( $page['html'], 'hidden-draft' ), 'card shows the latest public chapter and count' );
	$assert( str_contains( $page['html'], 'noindex' ) && ! str_contains( $fetch( $archive )['html'], 'noindex' ), 'only filtered pages are kept out of search engines' );
	$assert( array( 'Alpha', 'Beta', 'Gamma' ) === $fetch( add_query_arg( 'mv_sort', 'title', $search ) )['titles'], 'sorted by title' );
	$assert( array( 'Alpha' ) === $fetch( add_query_arg( 'mv_genre', $token, $archive ) )['titles'], 'filtered by genre' );
	$page = $fetch( get_term_link( $term, 'manga_genre' ) );
	$assert( array( 'Alpha' ) === $page['titles'] && str_contains( $page['html'], 'mangaverse-archive__grid' ), 'genre page uses the catalog layout' );
	$assert( array() === $fetch( add_query_arg( 'mv_q', $token, get_term_link( $term, 'manga_genre' ) ) . '&mv_status=none' )['titles'], 'filters combine' );
	$page = $fetch( add_query_arg( array( 'mv_q' => rawurlencode( $token . '"><script>x</script>' ) ), $archive ) );
	$assert( 200 === $page['code'] && ! str_contains( $page['html'], '<script>x' ) && str_contains( $page['html'], 'No series match' ), 'no-result page is safe and helpful' );

	for ( $i = count( $ids ); $i <= $size + 1; $i++ ) { $add( 'Extra' . $i ); }
	$first = $fetch( add_query_arg( 'mv_sort', 'title', $search ) );
	$second = $fetch( add_query_arg( array( 'mv_q' => $token, 'mv_sort' => 'title' ), user_trailingslashit( trailingslashit( $archive ) . 'page/2' ) ) );
	$assert( $size === count( $first['titles'] ) && 1 === count( $second['titles'] ) && ! array_intersect( $first['titles'], $second['titles'] ), 'page size follows the setting' );
	$assert( 1 === preg_match( '~page/2/\?[^"]*mv_q=' . $token . '~', $first['html'] ), 'page links keep the search' );
} catch ( Throwable $error ) {
	$failure = $error;
} finally {
	foreach ( $ids as $id ) { $wpdb->delete( $chapters, array( 'series_id' => $id ) ); wp_delete_post( $id, true ); }
	if ( $term ) { wp_delete_term( $term, 'manga_genre' ); }
}
if ( $failure ) { WP_CLI::error( $failure->getMessage() ); }
WP_CLI::success( $checks . ' catalog checks passed; temporary fixtures removed.' );
