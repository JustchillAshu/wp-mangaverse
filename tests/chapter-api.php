<?php
/** Standalone endpoint regression checks: php tests/chapter-api.php. */
namespace WP_Mangaverse\Storage {
	final class StorageManager {
		public static function instance(): self { return new self(); }
		public function driver( string $id ): object {
			if ( 'missing' === $id ) { throw new \InvalidArgumentException(); }
			return new class( $id ) {
				public function __construct( public string $id ) {}
				public function is_configured(): bool { return 'unconfigured' !== $this->id; }
				public function url( string $key ): string {
					if ( 'throws' === $this->id ) { throw new \RuntimeException( 'Storage failure' ); }
					return 'empty' === $this->id ? '' : 'https://images.example/' . $key;
				}
			};
		}
	}
}
namespace {
	define( 'ABSPATH', __DIR__ );
	class WP_Error {
		public function __construct( public string $code, public string $message, public array $data ) {}
	}
	class WP_REST_Request extends ArrayObject {}
	class WP_REST_Response {
		public array $headers = array();
		public function __construct( public mixed $data ) {}
		public function header( $name, $value ): void { $this->headers[ $name ] = $value; }
	}
	function __( $text, $domain ) { return $text; }
	function get_post( $id ) {
		global $posts, $wpdb;
		if ( $wpdb->parent_error ) { $wpdb->last_error = 'Parent query failed'; return null; }
		return $posts[ $id ] ?? null;
	}
	function get_permalink( $id ) { return 'https://site.example/manga/series-' . $id . '/'; }
	function add_query_arg( $key, $value, $url ) { return $url . '?' . $key . '=' . rawurlencode( $value ); }
	function sanitize_title( $title ) { return strtolower( $title ); }
	function register_rest_route( $namespace, $route, $args ) { global $routes; $routes[ $route ] = $args; }
	$wpdb = new class {
		public string $prefix = 'test_';
		public string $last_error = '';
		public bool $query_error = false;
		public bool $parent_error = false;
		public array $chapters = array();
		public array $pages = array();
		public array $calls = array();
		public function prepare( $sql, ...$args ) { return array( $sql, $args ); }
		private function matching( $query ): array {
			$this->last_error = $this->query_error ? 'Chapter query failed' : '';
			[ $sql, $args ] = $query;
			$this->calls[] = $sql;
			return array_values( array_filter( $this->chapters, static function ( $row ) use ( $sql, $args ) {
				if ( 'published' !== $row->status ) { return false; }
				if ( str_contains( $sql, 'WHERE id = %d' ) ) { return $row->id === $args[0]; }
				return $row->series_id === $args[0] && ( ! str_contains( $sql, 'slug IN (%s, %s)' ) || in_array( $row->slug, array( $args[1], $args[2] ), true ) );
			} ) );
		}
		public function get_row( $query ) { return $this->matching( $query )[0] ?? null; }
		public function get_var( $query ) { return count( $this->matching( $query ) ); }
		public function get_results( $query ) {
			[ $sql, $args ] = $query;
			if ( str_contains( $sql, 'page_index' ) ) {
				$this->calls[] = $sql;
				return $this->pages;
			}
			$rows = $this->matching( $query );
			usort( $rows, static fn( $a, $b ) => (float) $a->chapter_number <=> (float) $b->chapter_number );
			if ( str_contains( $sql, 'DESC' ) ) { $rows = array_reverse( $rows ); }
			return array_slice( $rows, $args[2], $args[1] );
		}
	};
	require __DIR__ . '/../includes/Database/Tables.php';
	require __DIR__ . '/../includes/API/RestController.php';
	require __DIR__ . '/../includes/API/Endpoints/Chapters.php';
	$posts = array( 1 => (object) array( 'post_type' => 'manga_series', 'post_status' => 'publish', 'post_password' => '' ) );
	$base = array( 'id' => 1, 'series_id' => 1, 'status' => 'published', 'chapter_number' => '2.00', 'volume_number' => '1.00', 'title' => 'Two', 'slug' => 'chapter-2', 'page_count' => 1, 'is_locked' => 0, 'coin_price' => 0, 'release_date' => null, 'storage_driver' => 'local' );
	$wpdb->chapters = array( (object) $base, (object) array_replace( $base, array( 'id' => 2, 'chapter_number' => '10.50', 'slug' => 'chapter-10-5' ) ), (object) array_replace( $base, array( 'id' => 3, 'status' => 'draft' ) ) );
	$wpdb->pages = array( (object) array( 'page_index' => 1, 'object_key' => '1/1/page.webp', 'mime_type' => 'image/webp', 'width' => 800, 'height' => 1200 ) );
	$api = new WP_Mangaverse\API\Endpoints\Chapters();
	$count = 0;
	function check( bool $ok, string $name ): void { global $count; if ( ! $ok ) { throw new RuntimeException( 'FAIL: ' . $name ); } $count++; echo 'PASS: ' . $name . PHP_EOL; }
	$api->register_routes();
	check( count( $routes ) === 5, 'five GET routes registered' );
	foreach ( $routes as $route ) { check( 'GET' === $route['methods'] && '__return_true' === $route['permission_callback'], 'public read-only route' ); }
	$request = new WP_REST_Request( array( 'series_id' => 1, 'page' => 1, 'per_page' => 1, 'order' => 'desc' ) );
	$result = $api->collection( $request );
	check( 2 === $result->data[0]['id'] && '10.50' === $result->data[0]['chapter_number'], 'numeric order and decimal preservation' );
	check( '2' === $result->headers['X-WP-Total'] && '2' === $result->headers['X-WP-TotalPages'], 'pagination totals exclude drafts' );
	check( ! isset( $result->data[0]['storage_driver'] ), 'internal storage data omitted' );
	$request['page'] = 3;
	check( 400 === $api->collection( $request )->data['status'], 'out-of-range page rejected' );
	$id = new WP_REST_Request( array( 'id' => 1 ) );
	check( 1 === $api->item( $id )->data['id'], 'chapter metadata' );
	check( 1 === $api->by_slug( new WP_REST_Request( array( 'series_id' => 1, 'slug' => 'chapter-2' ) ) )->data['id'], 'series-scoped slug lookup' );
	check( 404 === $api->by_slug( new WP_REST_Request( array( 'series_id' => 1, 'slug' => 'missing' ) ) )->data['status'], 'unknown slug hidden' );
	check( 404 === $api->item( new WP_REST_Request( array( 'id' => 3 ) ) )->data['status'], 'draft chapter hidden' );
	$wpdb->chapters[2]->status = 'private';
	check( 404 === $api->item( new WP_REST_Request( array( 'id' => 3 ) ) )->data['status'], 'private chapter hidden' );
	$wpdb->chapters[2]->status = 'scheduled';
	check( 404 === $api->item( new WP_REST_Request( array( 'id' => 3 ) ) )->data['status'], 'scheduled chapter hidden' );
	$manifest = $api->pages( $id );
	check( 'https://images.example/1/1/page.webp' === $manifest->data['pages'][0]['url'] && 800 === $manifest->data['pages'][0]['width'], 'manifest URL and dimensions' );
	check( ! isset( $manifest->data['pages'][0]['object_key'] ), 'object keys not returned' );
	check( str_contains( $manifest->headers['Cache-Control'], 'must-revalidate' ), 'public revalidation policy' );
	$wpdb->chapters[0]->is_locked = 1;
	$before = count( $wpdb->calls );
	check( 403 === $api->pages( $id )->data['status'] && count( $wpdb->calls ) === $before + 1, 'locked manifest denied before page query' );
	check( true === $api->item( $id )->data['is_locked'], 'locked metadata remains discoverable' );
	$wpdb->chapters[0]->is_locked = 0;
	foreach ( array( 'missing', 'unconfigured', 'throws', 'empty' ) as $driver ) {
		$wpdb->chapters[0]->storage_driver = $driver;
		check( 503 === $api->pages( $id )->data['status'], 'storage failure: ' . $driver );
	}
	foreach ( array( 'draft', 'private' ) as $status ) {
		$posts[1]->post_status = $status;
		check( 404 === $api->item( $id )->data['status'], 'unpublished series hidden: ' . $status );
	}
	$posts[1]->post_status = 'publish';
	$posts[1]->post_password = 'secret';
	check( 404 === $api->item( $id )->data['status'], 'password-protected series hidden' );
	$posts[1]->post_password = '';
	$wpdb->query_error = true;
	check( 503 === $api->item( $id )->data['status'], 'database failure is not a 404' );
	$request['page'] = 1;
	check( 503 === $api->collection( $request )->data['status'], 'database failure is not an empty collection' );
	$wpdb->query_error = false;
	$wpdb->parent_error = true;
	check( 503 === $api->item( $id )->data['status'], 'parent query failure on metadata' );
	check( 503 === $api->collection( $request )->data['status'], 'parent query failure on list' );
	check( 503 === $api->by_slug( new WP_REST_Request( array( 'series_id' => 1, 'slug' => 'chapter-2' ) ) )->data['status'], 'parent query failure on slug lookup' );
	$wpdb->parent_error = false;
	$wpdb->last_error = 'Unrelated earlier query error';
	check( $api->collection( $request ) instanceof WP_REST_Response, 'unrelated earlier error does not break cached parent lookup' );
	echo $count . ' checks passed.' . PHP_EOL;
}
