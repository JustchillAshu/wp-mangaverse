<?php
/** Run from public root: tools\wp.cmd eval-file wp-content/plugins/wp-mangaverse/tests/upload-permissions-integration.php */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) { exit( 1 ); }

use WP_Mangaverse\Admin\BulkUploader;

global $wpdb;
$jobs = WP_Mangaverse\Database\Tables::name( 'jobs' );
$users = $series = $job_ids = array();
$checks = 0;
$failure = null;
$original_user = get_current_user_id();
$assert = static function ( bool $condition, string $label ) use ( &$checks ): void {
	if ( ! $condition ) { throw new RuntimeException( 'FAIL: ' . $label ); }
	$checks++;
	WP_CLI::log( 'PASS: ' . $label );
};
// Turn wp_die() into a catchable result instead of ending the script.
$die = static fn() => static function ( $message = '' ) { throw new DomainException( is_scalar( $message ) ? (string) $message : '' ); };
$ajax = static fn(): bool => true;
$capture = static function ( callable $callback ): string {
	ob_start();
	try { $callback(); $message = ''; } catch ( DomainException $stop ) { $message = $stop->getMessage(); } finally { $output = ob_get_clean(); }
	return $output . $message;
};
add_filter( 'wp_die_handler', $die );
add_filter( 'wp_die_ajax_handler', $die );
try {
	foreach ( array( 'one' => 'mangaverse_scanlator', 'two' => 'mangaverse_scanlator', 'editor' => 'editor' ) as $key => $role ) {
		$id = wp_insert_user( array( 'user_login' => 'mv-upload-' . $key . '-' . wp_generate_password( 8, false ), 'user_pass' => wp_generate_password( 24 ), 'role' => $role ) );
		if ( is_wp_error( $id ) ) { throw new RuntimeException( $id->get_error_message() ); }
		$users[ $key ] = $id;
	}
	foreach ( array( 'one', 'two' ) as $key ) {
		$series[ $key ] = wp_insert_post( array( 'post_type' => 'manga_series', 'post_status' => 'publish', 'post_author' => $users[ $key ], 'post_title' => 'Mangaverse upload fixture ' . $key ) );
		$wpdb->insert( $jobs, array( 'job_type' => 'ingest_archive', 'status' => 'failed', 'payload' => '{}', 'user_id' => $users[ $key ], 'run_after' => '2999-01-01 00:00:00' ) );
		$job_ids[ $key ] = (int) $wpdb->insert_id;
	}
	$upload = static function ( string $target ) use ( $capture, $series ): string {
		$_POST = array( 'series_id' => (string) $series[ $target ], 'chapter_number' => '1' );
		$_REQUEST = array( '_wpnonce' => wp_create_nonce( 'mangaverse_enqueue_bulk' ) );
		return $capture( array( BulkUploader::class, 'enqueue_bulk' ) );
	};
	$list = static function () use ( $capture, $ajax ): array {
		$_REQUEST = array( 'nonce' => wp_create_nonce( 'mangaverse_queue_action' ) );
		add_filter( 'wp_doing_ajax', $ajax );
		$data = json_decode( $capture( array( BulkUploader::class, 'ajax_jobs_list' ) ), true );
		remove_filter( 'wp_doing_ajax', $ajax );
		return $data['data'];
	};
	$cancel = static function ( int $job, string $action ) use ( $capture, $ajax ): array {
		$_POST = array( 'job_id' => (string) $job, 'job_action' => $action );
		$_REQUEST = array( 'nonce' => wp_create_nonce( 'mangaverse_queue_action' ) );
		add_filter( 'wp_doing_ajax', $ajax );
		$data = json_decode( $capture( array( BulkUploader::class, 'ajax_queue_action' ) ), true );
		remove_filter( 'wp_doing_ajax', $ajax );
		return $data;
	};

	wp_set_current_user( $users['one'] );
	$page = $capture( array( BulkUploader::class, 'render_page' ) );
	$assert( str_contains( $page, 'value="' . $series['one'] . '"' ) && ! str_contains( $page, 'value="' . $series['two'] . '"' ), 'scanlator is offered only their own series' );
	$assert( str_contains( $upload( 'two' ), 'series you are allowed to edit' ), 'scanlator cannot upload to another series' );
	$assert( str_contains( $upload( 'one' ), 'Please upload an archive file' ), 'scanlator passes the check for their own series' );
	$visible = $list();
	$assert( array( $job_ids['one'] ) === array_column( $visible['jobs'], 'id' ) && 1 === array_sum( $visible['counts'] ), 'scanlator sees and counts only their own jobs' );
	$assert( false === $cancel( $job_ids['two'], 'retry' )['success'] && 'failed' === $wpdb->get_var( $wpdb->prepare( "SELECT status FROM {$jobs} WHERE id = %d", $job_ids['two'] ) ), 'scanlator cannot retry another job' );
	wp_set_current_user( $users['editor'] );
	$assert( str_contains( $upload( 'two' ), 'Please upload an archive file' ), 'editor can upload to any series' );
	$assert( ! array_diff( $job_ids, array_column( $list()['jobs'], 'id' ) ), 'editor sees all jobs' );
} catch ( Throwable $error ) {
	$failure = $error;
} finally {
	remove_filter( 'wp_die_handler', $die );
	remove_filter( 'wp_die_ajax_handler', $die );
	wp_set_current_user( $original_user );
	require_once ABSPATH . 'wp-admin/includes/user.php';
	foreach ( $job_ids as $id ) { $wpdb->delete( $jobs, array( 'id' => $id ) ); }
	foreach ( $series as $id ) { wp_delete_post( $id, true ); }
	foreach ( $users as $id ) { wp_delete_user( $id ); }
}
if ( $failure ) { WP_CLI::error( $failure->getMessage() ); }
WP_CLI::success( $checks . ' upload permission checks passed; temporary fixtures removed.' );
