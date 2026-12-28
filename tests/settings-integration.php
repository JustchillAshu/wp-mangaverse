<?php
/** Run from public root: tools\wp.cmd eval-file wp-content/plugins/wp-mangaverse/tests/settings-integration.php. Saves no settings. */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) { exit( 1 ); }

use WP_Mangaverse\Admin\SettingsPage;
use WP_Mangaverse\Settings;
use WP_Mangaverse\Storage\Drivers\BunnyDriver;
use WP_Mangaverse\Storage\Drivers\S3Driver;

$checks = 0;
$failure = null;
$before = get_option( Settings::OPTION );
$requests = array();
$assert = static function ( bool $condition, string $label ) use ( &$checks ): void {
	if ( ! $condition ) { throw new RuntimeException( 'FAIL: ' . $label ); }
	$checks++;
	WP_CLI::log( 'PASS: ' . $label );
};
// No request leaves the machine.
$mock = static function ( $value, array $args, string $url ) use ( &$requests ): array {
	$requests[] = array( $args['method'], $url, $args['headers'] );
	$code = 'PUT' === $args['method'] ? ( str_contains( $url, 'bunnycdn' ) ? 201 : 200 ) : 204;
	return array( 'headers' => array(), 'body' => '', 'response' => array( 'code' => $code, 'message' => '' ), 'cookies' => array(), 'filename' => null );
};
add_filter( 'pre_http_request', $mock, 10, 3 );
$file = wp_tempnam( 'mv-settings' );
file_put_contents( $file, 'x' );
try {
	$defaults = Settings::defaults();
	[ $values, $errors ] = SettingsPage::sanitize( array( 'image_format' => 'exe', 'image_quality' => '900', 'image_max_dimension' => '5', 'queue_batch_size' => '-3', 'storage_driver' => 'ftp' ), $defaults );
	$assert( ! $errors && 'webp' === $values['image_format'] && 100 === $values['image_quality'] && 800 === $values['image_max_dimension'] && 1 === $values['queue_batch_size'] && 'local' === $values['storage_driver'], 'invalid values fall back or are limited' );
	[ , $errors ] = SettingsPage::sanitize( array( 'storage_driver' => 'r2', 'r2_account_id' => 'abc' ), $defaults );
	$assert( 4 === count( $errors ), 'missing details of the chosen storage are reported' );
	$r2 = array( 'storage_driver' => 'r2', 'r2_account_id' => 'abc', 'r2_bucket' => 'b', 'r2_key' => 'k', 'r2_secret' => 'a%2Fb+c<d', 'r2_public_url' => 'https://img.example.com/' );
	[ $values, $errors ] = SettingsPage::sanitize( $r2, $defaults );
	$assert( ! $errors && 'a%2Fb+c<d' === $values['r2_secret'] && 'https://img.example.com' === $values['r2_public_url'], 'secrets are kept exactly' );
	[ $values, $errors ] = SettingsPage::sanitize( array( 'r2_secret' => '' ) + $r2, $values );
	$assert( ! $errors && 'a%2Fb+c<d' === $values['r2_secret'], 'an empty secret keeps the saved one' );
	[ , $errors ] = SettingsPage::sanitize( array( 'r2_public_url' => 'javascript:alert(1)' ) + $r2, $defaults );
	$assert( (bool) $errors, 'unsafe address is rejected' );

	$bunny = new BunnyDriver( 'zone', 'pw', 'ny' );
	$assert( $bunny->store( '1/2/001.webp', $file ) && 'https://ny.storage.bunnycdn.com/zone/1/2/001.webp' === $requests[0][1], 'Bunny accepts 201 and uses the region endpoint' );
	( new BunnyDriver( 'zone', 'pw', 'de' ) )->delete( 'a.webp' );
	$assert( 'https://storage.bunnycdn.com/zone/a.webp' === end( $requests )[1], 'Frankfurt uses the main Bunny endpoint' );
	$config = array( 'endpoint' => 'https://s3.example.com', 'region' => 'us-east-1', 'bucket' => 'comics', 'key' => 'k', 'secret' => 's' );
	$assert( 'https://cdn.example.com/1/a.webp' === ( new S3Driver( 's3', '', $config + array( 'public_url' => 'https://cdn.example.com/' ) ) )->url( '1/a.webp' ), 'readers get the public address' );
	$assert( 'https://s3.example.com/comics/1/a.webp' === ( new S3Driver( 's3', '', $config ) )->url( '1/a.webp' ), 'address without a public URL is unchanged' );
	$assert( $before === get_option( Settings::OPTION ), 'saved settings are untouched' );
} catch ( Throwable $error ) {
	$failure = $error;
} finally {
	remove_filter( 'pre_http_request', $mock, 10 );
	unlink( $file );
}
if ( $failure ) { WP_CLI::error( $failure->getMessage() ); }
WP_CLI::success( $checks . ' settings checks passed.' );
