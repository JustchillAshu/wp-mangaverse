<?php
/** Run from public root: tools\wp.cmd eval-file wp-content/plugins/wp-mangaverse/tests/series-cleanup-integration.php */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) { exit( 1 ); }

use WP_Mangaverse\Core\SeriesCleaner;
use WP_Mangaverse\Database\Tables;
use WP_Mangaverse\Media\IngestionQueue;
use WP_Mangaverse\Storage\StorageManager;

global $wpdb;
// The wp.cmd launcher uses a tools/.. path, in which WordPress refuses to create folders.
$clean_path = static function ( array $dirs ): array { $dirs['basedir'] = wp_normalize_path( realpath( $dirs['basedir'] ) ); return $dirs; };
add_filter( 'upload_dir', $clean_path );
$driver = StorageManager::instance()->driver( 'local' );
$jobs = Tables::name( 'jobs' );
$ids = $requests = array();
$last_job = (int) $wpdb->get_var( "SELECT MAX(id) FROM {$jobs}" );
$checks = 0;
$failure = null;
$assert = static function ( bool $condition, string $label ) use ( &$checks ): void {
	if ( ! $condition ) { throw new RuntimeException( 'FAIL: ' . $label ); }
	$checks++;
	WP_CLI::log( 'PASS: ' . $label );
};
$make = static function ( string $storage ) use ( &$ids, $wpdb, $driver ): array {
	$id = wp_insert_post( array( 'post_type' => 'manga_series', 'post_status' => 'publish', 'post_title' => 'Mangaverse cleanup fixture' ) );
	$ids[] = $id;
	$wpdb->insert( Tables::name( 'chapters' ), array( 'series_id' => $id, 'chapter_number' => 1, 'slug' => 'one', 'status' => 'published', 'page_count' => 2, 'storage_driver' => $storage ) );
	$chapter = (int) $wpdb->insert_id;
	$keys = array();
	foreach ( array( 1, 2 ) as $page ) {
		$keys[] = $key = "{$id}/{$chapter}/00{$page}.webp";
		$wpdb->insert( Tables::name( 'pages' ), array( 'chapter_id' => $chapter, 'page_index' => $page, 'object_key' => $key, 'width' => 1, 'height' => 1 ) );
		if ( 'local' === $storage ) { $file = wp_tempnam( 'mv' ); file_put_contents( $file, 'x' ); $driver->store( $key, $file ); unlink( $file ); }
	}
	$wpdb->insert( Tables::name( 'bookmarks' ), array( 'user_id' => 999999, 'series_id' => $id, 'chapter_id' => $chapter, 'page_index' => 1 ) );
	$wpdb->insert( Tables::name( 'history' ), array( 'user_id' => 999999, 'series_id' => $id, 'chapter_id' => $chapter ) );
	$wpdb->insert( Tables::name( 'views' ), array( 'series_id' => $id, 'view_day' => gmdate( 'Y-m-d' ), 'views' => 1 ) );
	return array( $id, $chapter, $keys );
};
$rows = static function ( int $id, int $chapter ) use ( $wpdb ): int {
	$total = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Tables::name( 'pages' ) . ' WHERE chapter_id = %d', $chapter ) );
	foreach ( array( 'chapters', 'bookmarks', 'history', 'views' ) as $table ) { $total += (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Tables::name( $table ) . ' WHERE series_id = %d', $id ) ); }
	return $total;
};
$mock = static function ( $value, array $args, string $url ) use ( &$requests ): array {
	$requests[] = $args['method'] . ' ' . $url;
	return array( 'headers' => array(), 'body' => '', 'response' => array( 'code' => 204, 'message' => '' ), 'cookies' => array(), 'filename' => null );
};
try {
	[ $id, $chapter, $keys ] = $make( 'local' );
	[ $other, $other_chapter, $other_keys ] = $make( 'local' );
	$assert( $driver->exists( $keys[0] ) && 6 === $rows( $id, $chapter ), 'fixture stored' );
	wp_trash_post( $id );
	$assert( 6 === $rows( $id, $chapter ) && $driver->exists( $keys[0] ), 'trash keeps everything' );
	wp_untrash_post( $id );
	wp_delete_post( $id, true );
	$assert( 0 === $rows( $id, $chapter ), 'permanent deletion removes chapters, pages and reader data' );
	$folder = wp_upload_dir()['basedir'] . '/' . WP_Mangaverse\Settings::instance()->get( 'local_subdir' );
	$assert( ! $driver->exists( $keys[0] ) && ! $driver->exists( $keys[1] ) && ! is_dir( $folder . '/' . $id ) && is_dir( $folder ), 'images and empty folders are removed' );
	$assert( 6 === $rows( $other, $other_chapter ) && $driver->exists( $other_keys[0] ), 'other series are untouched' );

	$wpdb->delete( $wpdb->posts, array( 'ID' => $other ) );
	clean_post_cache( $other );
	$assert( in_array( $other, SeriesCleaner::orphans(), true ), 'older leftovers are found' );
	SeriesCleaner::purge( $other );
	$assert( 0 === $rows( $other, $other_chapter ) && ! in_array( $other, SeriesCleaner::orphans(), true ), 'older leftovers can be removed' );

	add_filter( 'pre_http_request', $mock, 10, 3 );
	[ $remote, $remote_chapter, $remote_keys ] = $make( 's3' );
	wp_delete_post( $remote, true );
	$job = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$jobs} WHERE id > %d ORDER BY id DESC LIMIT 1", $last_job ) );
	$assert( 0 === $rows( $remote, $remote_chapter ) && ! $requests && IngestionQueue::JOB_DELETE_FILES === $job->job_type && $remote_keys === json_decode( $job->payload, true )['keys'], 'remote images are deleted in the background' );
	$assert( is_wp_error( SeriesCleaner::run_job( array( 'driver' => 'nowhere', 'keys' => array( 'a' ) ), static fn() => null ) ), 'a failed deletion is retried' );
} catch ( Throwable $error ) {
	$failure = $error;
} finally {
	remove_filter( 'pre_http_request', $mock, 10 );
	foreach ( $ids as $id ) { SeriesCleaner::purge( $id ); if ( get_post( $id ) ) { wp_delete_post( $id, true ); } }
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$jobs} WHERE id > %d AND job_type = %s AND payload LIKE %s", $last_job, IngestionQueue::JOB_DELETE_FILES, '%"s3"%' ) );
	remove_filter( 'upload_dir', $clean_path );
}
if ( $failure ) { WP_CLI::error( $failure->getMessage() ); }
WP_CLI::success( $checks . ' series cleanup checks passed; temporary fixtures removed.' );
