<?php
/** Run from public root: tools\wp.cmd eval-file wp-content/plugins/wp-mangaverse/tests/chapter-manager-integration.php */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) { exit( 1 ); }

use WP_Mangaverse\Core\ChapterEditor;
use WP_Mangaverse\Database\Tables;

global $wpdb;
$chapters = Tables::name( 'chapters' );
$pages = Tables::name( 'pages' );
$bookmarks = Tables::name( 'bookmarks' );
$driver = WP_Mangaverse\Storage\StorageManager::instance()->driver( 'local' );
$key = 'mv-manager-fixture-' . wp_generate_password( 8, false ) . '.png';
$users = $series = $ids = $published = array();
$checks = 0;
$failure = null;
$original_user = get_current_user_id();
$assert = static function ( bool $condition, string $label ) use ( &$checks ): void {
	if ( ! $condition ) { throw new RuntimeException( 'FAIL: ' . $label ); }
	$checks++;
	WP_CLI::log( 'PASS: ' . $label );
};
$listen = static function ( int $id ) use ( &$published ): void { $published[] = $id; };
add_action( 'mangaverse_chapter_published', $listen );
try {
	foreach ( array( 'one' => 'mangaverse_scanlator', 'two' => 'mangaverse_scanlator', 'editor' => 'editor' ) as $name => $role ) {
		$id = wp_insert_user( array( 'user_login' => 'mv-manager-' . $name . '-' . wp_generate_password( 8, false ), 'user_pass' => wp_generate_password( 24 ), 'role' => $role ) );
		if ( is_wp_error( $id ) ) { throw new RuntimeException( $id->get_error_message() ); }
		$users[ $name ] = $id;
	}
	foreach ( array( 'one', 'two' ) as $name ) { $series[ $name ] = wp_insert_post( array( 'post_type' => 'manga_series', 'post_status' => 'publish', 'post_author' => $users[ $name ], 'post_title' => 'Mangaverse manager fixture ' . $name ) ); }
	foreach ( array( array( 'one', 1, 'draft' ), array( 'one', 2, 'published' ), array( 'one', 3, 'private' ), array( 'two', 1, 'published' ) ) as [ $owner, $number, $status ] ) {
		$wpdb->insert( $chapters, array( 'series_id' => $series[ $owner ], 'chapter_number' => $number, 'slug' => 'c' . $number, 'status' => $status, 'page_count' => 1 ) );
		$ids[ $owner . $number ] = (int) $wpdb->insert_id;
	}
	$is_error = static fn( $result ): bool => is_wp_error( $result );

	wp_set_current_user( $users['one'] );
	$assert( true === ChapterEditor::update( $ids['one1'], array( 'status' => 'published' ) ), 'scanlator publishes their own draft' );
	$row = ChapterEditor::get( $ids['one1'] );
	$assert( 'published' === $row->status && null !== $row->release_date && array( $ids['one1'] ) === $published, 'publishing sets a release date and fires the hook once' );
	$assert( true === ChapterEditor::update( $ids['one1'], array( 'title' => "Fox's <b>Map</b>", 'chapter_number' => '1.5', 'slug' => '제1화 New' ) ), 'title, number and URL name are saved' );
	$row = ChapterEditor::get( $ids['one1'] );
	$assert( "Fox's Map" === $row->title && '1.50' === $row->chapter_number && sanitize_title( '제1화 New' ) === $row->slug, 'saved values are cleaned' );
	$assert( $is_error( ChapterEditor::update( $ids['one1'], array( 'chapter_number' => '2' ) ) ) && $is_error( ChapterEditor::update( $ids['one1'], array( 'slug' => 'c2' ) ) ), 'duplicate number and URL name are rejected' );
	$assert( $is_error( ChapterEditor::update( $ids['one1'], array( 'chapter_number' => '0' ) ) ) && $is_error( ChapterEditor::update( $ids['one1'], array( 'chapter_number' => 'abc' ) ) ), 'invalid numbers are rejected' );
	$assert( $is_error( ChapterEditor::update( $ids['one1'], array( 'status' => 'scheduled', 'release_date' => '2001-01-01T10:00' ) ) ), 'past release dates are rejected' );
	$future = new DateTimeImmutable( '+3 days', wp_timezone() );
	$assert( true === ChapterEditor::update( $ids['one1'], array( 'status' => 'scheduled', 'release_date' => $future->format( 'Y-m-d\TH:i' ) ) ) && $future->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:00' ) === ChapterEditor::get( $ids['one1'] )->release_date, 'schedule converts site time to UTC' );
	$assert( true === ChapterEditor::update( $ids['one1'], array( 'status' => 'published' ) ) && ChapterEditor::get( $ids['one1'] )->release_date <= gmdate( 'Y-m-d H:i:s' ), 'publishing early replaces the future date' );
	$assert( $is_error( ChapterEditor::update( $ids['two1'], array( 'title' => 'x' ) ) ) && $is_error( ChapterEditor::delete( $ids['two1'] ) ), 'scanlator cannot edit or delete another series' );
	$assert( $is_error( ChapterEditor::update( $ids['one2'], array( 'is_locked' => 1 ) ) ), 'scanlator cannot lock chapters' );
	$assert( $is_error( ChapterEditor::update( $ids['one2'], array( 'status' => 'private' ) ) ) && $is_error( ChapterEditor::update( $ids['one3'], array( 'status' => 'published' ) ) ) && $is_error( ChapterEditor::delete( $ids['one3'] ) ), 'scanlator cannot set or undo a takedown' );
	$assert( true === ChapterEditor::update( $ids['one3'], array( 'title' => 'Still down' ) ), 'scanlator can still fix details of a private chapter' );

	wp_set_current_user( $users['editor'] );
	$assert( true === ChapterEditor::update( $ids['one3'], array( 'status' => 'published' ) ), 'editor lifts a takedown' );
	$assert( true === ChapterEditor::update( $ids['two1'], array( 'is_locked' => 1, 'coin_price' => 15 ) ) && '1' === ChapterEditor::get( $ids['two1'] )->is_locked && '15' === ChapterEditor::get( $ids['two1'] )->coin_price, 'editor locks a chapter with a price' );

	$file = wp_tempnam( 'mv-manager' );
	file_put_contents( $file, 'fixture' );
	$driver->store( $key, $file, 'image/png' );
	unlink( $file );
	$wpdb->insert( $pages, array( 'chapter_id' => $ids['one2'], 'page_index' => 1, 'object_key' => $key, 'width' => 1, 'height' => 1 ) );
	$wpdb->insert( $bookmarks, array( 'user_id' => $users['two'], 'series_id' => $series['one'], 'chapter_id' => $ids['one2'], 'page_index' => 1 ) );
	$assert( $driver->exists( $key ), 'image fixture stored' );
	wp_set_current_user( $users['one'] );
	$assert( 0 === ChapterEditor::delete( $ids['one2'] ) && null === ChapterEditor::get( $ids['one2'] ), 'scanlator deletes their own chapter' );
	$left = (int) $wpdb->get_var( $wpdb->prepare( "SELECT (SELECT COUNT(*) FROM {$pages} WHERE chapter_id = %d) + (SELECT COUNT(*) FROM {$bookmarks} WHERE chapter_id = %d)", $ids['one2'], $ids['one2'] ) );
	$assert( 0 === $left && ! $driver->exists( $key ), 'pages, bookmarks and image files are removed' );
	$assert( null !== ChapterEditor::get( $ids['one1'] ), 'other chapters are untouched' );
} catch ( Throwable $error ) {
	$failure = $error;
} finally {
	remove_action( 'mangaverse_chapter_published', $listen );
	wp_set_current_user( $original_user );
	require_once ABSPATH . 'wp-admin/includes/user.php';
	if ( $driver->exists( $key ) ) { $driver->delete( $key ); }
	foreach ( $ids as $id ) { foreach ( array( $pages, $bookmarks ) as $table ) { $wpdb->delete( $table, array( 'chapter_id' => $id ) ); } $wpdb->delete( $chapters, array( 'id' => $id ) ); }
	WP_Mangaverse\Media\IngestionQueue::instance()->schedule_next_release();
	foreach ( $series as $id ) { wp_delete_post( $id, true ); }
	foreach ( $users as $id ) { wp_delete_user( $id ); }
}
if ( $failure ) { WP_CLI::error( $failure->getMessage() ); }
WP_CLI::success( $checks . ' chapter manager checks passed; temporary fixtures removed.' );
