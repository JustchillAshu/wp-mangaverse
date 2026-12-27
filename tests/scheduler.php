<?php
/** Standalone queue dispatch regression checks: php tests/scheduler.php. */
define( 'ABSPATH', __DIR__ );
$state = array();
function get_option( $name, $default = false ) { global $state; return $state['settings'] ?? $default; }
function wp_parse_args( $args, $defaults ) { return array_merge( $defaults, $args ); }
function apply_filters( $hook, $value ) { return $value; }
function did_action( $hook ) { global $state; return $state['ready'] ?? 0; }
function do_action( $hook, ...$args ) { global $state; $state['errors'][] = $hook; }
function as_has_scheduled_action( $hook, $args, $group ) {
	global $state;
	if ( 'wp-mangaverse' !== $group ) { throw new RuntimeException( 'Wrong group' ); }
	return $state['pending'] ?? false;
}
function as_schedule_single_action( $time, $hook, $args, $group ) {
	global $state;
	$state['as_calls']++;
	if ( $state['throws'] ?? false ) { throw new RuntimeException( 'Storage unavailable' ); }
	return $state['action_id'] ?? 1;
}
function wp_next_scheduled( $hook ) { global $state; return $state['cron_pending'] ?? false; }
function wp_schedule_single_event( $time, $hook ) { global $state; $state['cron_calls']++; }
require __DIR__ . '/../includes/Settings.php';
require __DIR__ . '/../includes/Media/IngestionQueue.php';
$dispatch = new ReflectionMethod( WP_Mangaverse\Media\IngestionQueue::class, 'schedule_soon' );
$cases = array(
	'not initialized' => array( array(), 0, 1 ),
	'AS success' => array( array( 'ready' => 1 ), 1, 0 ),
	'AS duplicate' => array( array( 'ready' => 1, 'pending' => true ), 0, 0 ),
	'AS rejected' => array( array( 'ready' => 1, 'action_id' => 0 ), 1, 1 ),
	'AS exception' => array( array( 'ready' => 1, 'throws' => true ), 1, 1 ),
	'cron duplicate' => array( array( 'cron_pending' => true ), 0, 0 ),
	'forced cron' => array( array( 'ready' => 1, 'settings' => array( 'queue_backend' => 'cron' ) ), 0, 1 ),
);
foreach ( $cases as $name => [ $overrides, $expected_as, $expected_cron ] ) {
	$state = array_merge( array( 'as_calls' => 0, 'cron_calls' => 0 ), $overrides );
	$singleton = new ReflectionProperty( WP_Mangaverse\Settings::class, 'instance' );
	$singleton->setValue( null, null );
	$dispatch->invoke( WP_Mangaverse\Media\IngestionQueue::instance(), time() + 10 );
	if ( $state['as_calls'] !== $expected_as || $state['cron_calls'] !== $expected_cron ) {
		throw new RuntimeException( 'FAILED: ' . $name );
	}
	echo 'PASS: ' . $name . PHP_EOL;
}
