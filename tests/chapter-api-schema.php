<?php
/** Validate registered schemas with WordPress core, without a database. */
define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );
function __( $text, $domain = null ) { return $text; }
function did_action( $hook ) { return 1; }
function do_action( $hook, ...$args ) {}
function add_filter( ...$args ) {}
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function _doing_it_wrong( ...$args ) { throw new RuntimeException( implode( ' ', $args ) ); }
function wp_sprintf( $format, ...$args ) { return $format; } // Error-message formatting only.
require ABSPATH . 'wp-includes/class-wp-error.php';
require ABSPATH . 'wp-includes/rest-api.php';
$wp_rest_server = new class {
	public array $routes = array();
	public function register_route( $namespace, $route, $args, $override ) { $this->routes[ $route ] = $args[0]; }
};
require __DIR__ . '/../includes/API/RestController.php';
require __DIR__ . '/../includes/API/Endpoints/Chapters.php';
require __DIR__ . '/../includes/API/Endpoints/UserState.php';
require __DIR__ . '/../includes/API/Endpoints/Library.php';
require __DIR__ . '/../includes/API/Endpoints/Views.php';
WP_Mangaverse\API\RestController::register();
$list = $wp_rest_server->routes['/wp-mangaverse/v1/series/(?P<series_id>\d+)/chapters']['args'];
$cases = array(
	array( 'series_id', 0, false ), array( 'series_id', 1, true ),
	array( 'series_id', '999999999999999999999999', false ),
	array( 'page', -1, false ), array( 'page', 'abc', false ),
	array( 'page', 1.5, false ), array( 'page', '2', true ),
	array( 'page', '999999999999999999999999', false ),
	array( 'per_page', 0, false ), array( 'per_page', 101, false ),
	array( 'per_page', 100, true ), array( 'per_page', array( 10 ), false ),
	array( 'order', 'DROP TABLE', false ), array( 'order', 'desc', true ),
);
foreach ( $cases as [ $param, $value, $valid ] ) {
	$result = rest_validate_value_from_schema( $value, $list[ $param ], $param );
	if ( ( true === $result ) !== $valid ) { throw new RuntimeException( 'Schema failed: ' . $param ); }
}
echo count( $cases ) . ' WordPress schema checks passed.' . PHP_EOL;
