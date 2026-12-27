<?php
/** Run from public root: tools\wp.cmd eval-file wp-content/plugins/wp-mangaverse/tests/chapter-seo-integration.php */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) { exit( 1 ); }

use WP_Mangaverse\Core\RewriteRules;
use WP_Mangaverse\Core\Sitemaps;

global $wpdb;
$table = WP_Mangaverse\Database\Tables::name( 'chapters' );
$series = array();
$cover = 0;
$terms = array();
$checks = 0;
$failure = null;
$assert = static function ( bool $condition, string $label ) use ( &$checks ): void {
	if ( ! $condition ) { throw new RuntimeException( 'FAIL: ' . $label ); }
	$checks++;
	WP_CLI::log( 'PASS: ' . $label );
};
$fetch = static function ( string $url ): array {
	$response = wp_remote_get( $url, array( 'timeout' => 15, 'redirection' => 0 ) );
	if ( is_wp_error( $response ) ) { throw new RuntimeException( $response->get_error_message() ); }
	$body = wp_remote_retrieve_body( $response );
	$head = explode( '</head>', $body )[0];
	preg_match_all( '~<meta name=.robots. content=.([^"\']*)~', $head, $robots );
	preg_match_all( '~<link rel="canonical" href="([^"]*)~', $head, $canonical );
	preg_match_all( '~<meta (?:name|property)="((?:og:|twitter:|description)[^"]*)" content="([^"]*)"~', $head, $tags );
	preg_match_all( '~<script type="application/ld\+json">(.*?)</script>~s', $head, $json );
	preg_match_all( '~<title>(.*?)</title>~s', $head, $titles );
	return array( 'status' => wp_remote_retrieve_response_code( $response ), 'body' => $body, 'robots' => $robots[1], 'canonical' => $canonical[1], 'titles' => $titles[1], 'tags' => array_map( 'html_entity_decode', array_combine( $tags[1], $tags[2] ) ), 'tag_count' => count( $tags[1] ), 'json' => array_map( static fn( string $data ) => json_decode( $data, true ), $json[1] ) );
};
try {
	foreach ( array( 'public' => array(), 'draft' => array( 'post_status' => 'draft' ), 'password' => array( 'post_password' => 'secret' ) ) as $key => $extra ) {
		$id = wp_insert_post( array_merge( array( 'post_type' => 'manga_series', 'post_status' => 'publish', 'post_title' => 'Mangaverse SEO fixture ' . wp_generate_uuid4() ), $extra ), true );
		if ( is_wp_error( $id ) ) { throw new RuntimeException( $id->get_error_message() ); }
		$series[ $key ] = (int) $id;
	}
	wp_update_post( array( 'ID' => $series['public'], 'post_excerpt' => 'A "quoted" <em>story</em> & more.' ) );
	$cover = wp_insert_attachment( array( 'post_title' => 'SEO fixture cover', 'post_mime_type' => 'image/png', 'post_status' => 'inherit' ), 'mv-seo-fixture-' . $series['public'] . '.png', $series['public'] );
	wp_update_attachment_metadata( $cover, array( 'width' => 800, 'height' => 1200, 'file' => 'mv-seo-fixture-' . $series['public'] . '.png' ) );
	set_post_thumbnail( $series['public'], $cover );
	foreach ( array( 'manga_author' => 'SEO fixture author', 'manga_genre' => 'SEO fixture genre' ) as $taxonomy => $term ) {
		$created = wp_insert_term( $term . ' ' . $series['public'], $taxonomy );
		if ( is_wp_error( $created ) ) { throw new RuntimeException( $created->get_error_message() ); }
		$terms[ $taxonomy ] = (int) $created['term_id'];
		wp_set_object_terms( $series['public'], array( $terms[ $taxonomy ] ), $taxonomy );
	}
	$encoded = sanitize_title( '제1화' );
	$rows = array(
		array( 'public', 1, 'open', 'published', 0, 2 ), array( 'public', 2, $encoded, 'published', 0, 2 ),
		array( 'public', 3, 'locked', 'published', 1, 2 ), array( 'public', 4, 'empty', 'published', 0, 0 ),
		array( 'public', 5, 'draft', 'draft', 0, 2 ), array( 'public', 6, 'scheduled', 'scheduled', 0, 2 ),
		array( 'draft', 1, 'hidden-parent', 'published', 0, 2 ), array( 'password', 1, 'password-parent', 'published', 0, 2 ),
	);
	foreach ( $rows as [ $key, $number, $slug, $status, $locked, $pages ] ) {
		if ( ! $wpdb->insert( $table, array( 'series_id' => $series[ $key ], 'chapter_number' => $number, 'slug' => $slug, 'title' => 'Tom & <b>Jo</b>', 'status' => $status, 'is_locked' => $locked, 'page_count' => $pages ) ) ) { throw new RuntimeException( 'Fixture insert failed.' ); }
	}
	$url = static fn( string $slug, string $key = 'public' ): string => RewriteRules::chapter_url( $series[ $key ], $slug );
	$name = get_the_title( $series['public'] );

	$open = $fetch( $url( 'open' ) );
	$assert( 200 === $open['status'], 'open chapter loads at its canonical URL' );
	$assert( ! str_contains( implode( ' ', $open['robots'] ), 'noindex' ), 'open chapter is indexable' );
	$assert( array( $url( 'open' ) ) === $open['canonical'], 'one canonical, pointing at the chapter' );
	$assert( 1 === count( $open['titles'] ) && str_contains( $open['titles'][0], $name . ' Chapter 1' ), 'one title naming series and chapter' );
	$assert( ! str_contains( $open['titles'][0], '<b>' ), 'title is escaped' );
	$assert( $url( 'open' ) === $open['tags']['og:url'] && $name . ' Chapter 1 — Tom & Jo' === $open['tags']['og:title'], 'chapter sharing title and URL' );
	$assert( str_contains( $open['tags']['og:image'], 'mv-seo-fixture-' ) && 'summary_large_image' === $open['tags']['twitter:card'], 'chapter shares the series cover' );
	$assert( count( $open['tags'] ) === $open['tag_count'], 'no duplicate sharing tags' );
	[ $issue, $crumbs ] = $open['json'][0]['@graph'];
	$assert( 1 === count( $open['json'] ) && 'ComicIssue' === $issue['@type'] && '1' === $issue['issueNumber'] && $name === $issue['isPartOf']['name'], 'chapter structured data' );
	$assert( array( 1, 2, 3 ) === array_column( $crumbs['itemListElement'], 'position' ) && $url( 'open' ) === $crumbs['itemListElement'][2]['item'], 'chapter breadcrumbs' );
	$query = $fetch( add_query_arg( 'mangaverse_chapter', 'open', get_permalink( $series['public'] ) ) );
	$assert( array( $url( 'open' ) ) === $query['canonical'], 'query-string URL canonicalizes to the pretty URL' );
	$page = $fetch( $url( $encoded ) );
	$assert( 200 === $page['status'] && array( $url( $encoded ) ) === $page['canonical'], 'non-Latin slug resolves and self-canonicalizes' );
	$listed = array_column( rest_do_request( new WP_REST_Request( 'GET', '/wp-mangaverse/v1/series/' . $series['public'] . '/chapters' ) )->get_data(), 'url', 'slug' );
	$page = $fetch( $listed[ $encoded ] );
	$assert( 200 === $page['status'] && array( $url( $encoded ) ) === $page['canonical'], 'chapter-list link works for a non-Latin slug' );
	foreach ( array( 'encoded' => $encoded, 'double-encoded' => rawurlencode( $encoded ) ) as $form => $path ) {
		$page = $fetch( rest_url( 'wp-mangaverse/v1/series/' . $series['public'] . '/chapters/' . $path ) );
		$data = json_decode( $page['body'], true );
		$assert( 200 === $page['status'] && $encoded === $data['slug'], $form . ' non-Latin slug resolves through REST' );
	}
	foreach ( array( 'locked' => 403, 'empty' => 200, 'draft' => 404, 'missing' => 404 ) as $slug => $status ) {
		$page = $fetch( $url( $slug ) );
		$assert( $status === $page['status'], $slug . ' chapter status' );
		$assert( array( 'noindex, follow' ) === $page['robots'] && array() === $page['canonical'], $slug . ' chapter is noindex without canonical' );
		$assert( array() === $page['tags'] && array() === $page['json'], $slug . ' chapter has no sharing or structured data' );
	}
	$parent = $fetch( get_permalink( $series['public'] ) );
	$assert( array( get_permalink( $series['public'] ) ) === $parent['canonical'] && ! str_contains( implode( ' ', $parent['robots'] ), 'noindex' ), 'series page metadata unchanged' );

	$node = $parent['json'][0]['@graph'][0];
	$assert( 'A "quoted" story & more.' === $parent['tags']['og:description'] && $node['description'] === $parent['tags']['description'], 'series description is plain and escaped' );
	$assert( 'ComicSeries' === $node['@type'] && str_starts_with( $node['author'][0]['name'], 'SEO fixture author' ) && str_starts_with( $node['genre'][0], 'SEO fixture genre' ), 'series structured data' );
	$page = $fetch( get_permalink( $series['password'] ) );
	$assert( array() === $page['tags'] && array() === $page['json'], 'password-protected series exposes no metadata' );

	$index = $fetch( home_url( '/wp-sitemap.xml' ) );
	$assert( str_contains( $index['body'], '/wp-sitemap-' . Sitemaps::NAME . '-1.xml' ), 'sitemap index lists chapters' );
	// New rows have the highest IDs, so they are on the last page.
	$last = (int) ceil( Sitemaps::count() / 2000 );
	$map = $fetch( home_url( '/wp-sitemap-' . Sitemaps::NAME . '-' . $last . '.xml' ) );
	$xml = simplexml_load_string( $map['body'] );
	$assert( 200 === $map['status'] && false !== $xml, 'chapter sitemap is valid XML' );
	$found = array();
	foreach ( $xml->url as $entry ) { $found[ (string) $entry->loc ] = (string) $entry->lastmod; }
	$assert( isset( $found[ $url( 'open' ) ], $found[ $url( $encoded ) ] ), 'indexable chapters are listed' );
	$assert( abs( time() - strtotime( $found[ $url( 'open' ) ] ) ) < 300, 'lastmod is in the correct timezone' );
	foreach ( array( 'locked', 'empty', 'draft', 'scheduled' ) as $slug ) { $assert( ! isset( $found[ $url( $slug ) ] ), $slug . ' chapter is not listed' ); }
	$assert( ! str_contains( $map['body'], 'hidden-parent' ) && ! str_contains( $map['body'], 'password-parent' ), 'chapters of hidden series are not listed' );
	$paged = array_merge( Sitemaps::entries( 1, 1 ), Sitemaps::entries( 2, 1 ) );
	$assert( $paged === Sitemaps::entries( 1, 2 ), 'pagination neither skips nor repeats' );
} catch ( Throwable $error ) {
	$failure = $error;
} finally {
	if ( $cover ) { wp_delete_attachment( $cover, true ); }
	foreach ( $terms as $taxonomy => $term_id ) { wp_delete_term( $term_id, $taxonomy ); }
	foreach ( $series as $id ) {
		$wpdb->delete( $table, array( 'series_id' => $id ) );
		wp_delete_post( $id, true );
	}
}
if ( $failure ) { WP_CLI::error( $failure->getMessage() ); }
WP_CLI::success( $checks . ' chapter SEO checks passed; temporary fixtures removed.' );
