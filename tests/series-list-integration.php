<?php
/** Run from public root: tools\wp.cmd eval-file wp-content/plugins/wp-mangaverse/tests/series-list-integration.php */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) { exit( 1 ); }

use WP_Mangaverse\API\Endpoints\Views;
use WP_Mangaverse\Database\Tables;

global $wpdb;
$chapters = Tables::name( 'chapters' );
$views = Tables::name( 'views' );
$token = 'mvlist' . strtolower( wp_generate_password( 8, false ) );
$ids = $chapter = array();
$term = $checks = 0;
$failure = null;
$assert = static function ( bool $condition, string $label ) use ( &$checks ): void {
	if ( ! $condition ) { throw new RuntimeException( 'FAIL: ' . $label ); }
	$checks++;
	WP_CLI::log( 'PASS: ' . $label );
};
$view = static fn( int $id ): int => rest_do_request( new WP_REST_Request( 'POST', '/wp-mangaverse/v1/chapters/' . $id . '/view' ) )->get_status();
$list = static function ( string $attributes ) use ( $token ): array {
	preg_match_all( '~<h3>' . $token . ' (\w+)</h3>~', do_shortcode( '[mangaverse_series genre="' . $token . '" ' . $attributes . ']' ), $found );
	return $found[1];
};
try {
	$term = (int) wp_insert_term( $token, 'manga_genre' )['term_id'];
	$rows = array( 'Alpha' => array( '2021-01-01', 'published', 0, 'publish', '' ), 'Beta' => array( '2023-01-01', 'published', 0, 'publish', '' ), 'Gamma' => array( '2022-01-01', 'published', 0, 'publish', '' ), 'Locked' => array( '2020-01-01', 'published', 1, 'publish', '' ), 'Draft' => array( '2024-01-01', 'draft', 0, 'publish', '' ), 'Secret' => array( '2024-01-01', 'published', 0, 'publish', 'pw' ), 'Hidden' => array( '2024-01-01', 'published', 0, 'draft', '' ) );
	$day = 1;
	foreach ( $rows as $name => [ $released, $status, $locked, $post_status, $password ] ) {
		$ids[ $name ] = wp_insert_post( array( 'post_type' => 'manga_series', 'post_status' => $post_status, 'post_password' => $password, 'post_title' => $token . ' ' . $name, 'post_date' => '2020-01-0' . $day++ . ' 00:00:00' ) );
		wp_set_object_terms( $ids[ $name ], array( $term ), 'manga_genre' );
		$wpdb->insert( $chapters, array( 'series_id' => $ids[ $name ], 'chapter_number' => 1, 'slug' => 'one', 'status' => $status, 'is_locked' => $locked, 'page_count' => 1, 'release_date' => $released, 'updated_at' => '2020-05-05 05:05:05' ) );
		$chapter[ $name ] = (int) $wpdb->insert_id;
	}
	$assert( array( 'Beta', 'Gamma', 'Alpha', 'Locked' ) === $list( 'source="updated"' ), 'latest updates by release date; hidden series left out' );
	$assert( array( 'Locked', 'Gamma', 'Beta', 'Alpha' ) === $list( 'source="newest"' ), 'new series by date added' );
	$assert( array( 'Beta', 'Gamma' ) === $list( 'count="2"' ), 'count is respected' );

	$assert( 204 === $view( $chapter['Alpha'] ) && 204 === $view( $chapter['Alpha'] ) && 204 === $view( $chapter['Gamma'] ), 'views are accepted' );
	$row = $wpdb->get_row( $wpdb->prepare( "SELECT view_count, updated_at FROM {$chapters} WHERE id = %d", $chapter['Alpha'] ) );
	$assert( '2' === $row->view_count && '2020-05-05 05:05:05' === $row->updated_at, 'view counted without changing the edit date' );
	$assert( 403 === $view( $chapter['Locked'] ) && 404 === $view( $chapter['Draft'] ) && 404 === $view( $chapter['Secret'] ) && 404 === $view( $chapter['Hidden'] ), 'unreadable chapters are not counted' );
	$assert( array( 'Alpha', 'Gamma', 'Beta', 'Locked' ) === $list( 'source="popular" period="week"' ), 'popular by views, then latest' );
	$wpdb->insert( $views, array( 'series_id' => $ids['Beta'], 'view_day' => gmdate( 'Y-m-d', time() - 20 * DAY_IN_SECONDS ), 'views' => 50 ) );
	$assert( 'Alpha' === $list( 'source="popular" period="week"' )[0] && 'Beta' === $list( 'source="popular" period="month"' )[0] && 'Alpha' === $list( 'source="popular" period="all"' )[0], 'periods look back the right number of days' );
	$html = do_shortcode( '[mangaverse_series genre="' . $token . '" source="popular" title="A &lt;b&gt; title" more="no" columns="99"]' );
	$assert( str_contains( $html, 'mangaverse-card__rank">1<' ) && ! str_contains( $html, 'See all' ) && str_contains( $html, '--mv-columns:8' ), 'rank, link and column options apply' );
	$assert( '' === do_shortcode( '[mangaverse_series genre="no-such-genre"]' ), 'visitors see nothing when a list is empty' );
	$assert( str_contains( do_blocks( '<!-- wp:mangaverse/series-list {"source":"popular","align":"wide"} /-->' ), 'alignwide' ), 'block renders with its alignment' );
	$wpdb->insert( $views, array( 'series_id' => $ids['Beta'], 'view_day' => '2001-01-01', 'views' => 9 ) );
	Views::prune();
	$assert( 0 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$views} WHERE view_day = '2001-01-01'" ) && 1 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$views} WHERE series_id = %d", $ids['Beta'] ) ), 'old daily totals are pruned' );
} catch ( Throwable $error ) {
	$failure = $error;
} finally {
	foreach ( $ids as $id ) { $wpdb->delete( $chapters, array( 'series_id' => $id ) ); wp_delete_post( $id, true ); }
	if ( $term ) { wp_delete_term( $term, 'manga_genre' ); }
}
if ( ! $failure && $ids && (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$views} WHERE series_id IN (" . implode( ',', $ids ) . ')' ) ) { $failure = new RuntimeException( 'FAIL: deleting a series removes its view totals' ); }
if ( $failure ) { WP_CLI::error( $failure->getMessage() ); }
WP_CLI::success( $checks . ' series list checks passed; temporary fixtures removed.' );
