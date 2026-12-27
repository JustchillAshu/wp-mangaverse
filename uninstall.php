<?php
/**
 * Uninstall handler — data retention policy (spec §9 Phase 1).
 *
 * Default: KEEP all plugin data (series, chapters, pages, reading history are user
 * content; deleting them on uninstall would be destructive and unexpected).
 *
 * Data is only removed when the administrator explicitly opted in via the
 * "Delete all plugin data on uninstall" setting
 * (option: wp_mangaverse_delete_data_on_uninstall).
 *
 * @package WP_Mangaverse
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

$delete_all = get_option( 'wp_mangaverse_delete_data_on_uninstall', false );

if ( ! $delete_all ) {
	return;
}

require_once __DIR__ . '/includes/Database/Tables.php';

$tables = array();

foreach ( \WP_Mangaverse\Database\Tables::keys() as $key ) {
	$tables[] = \WP_Mangaverse\Database\Tables::name( $key );

	$legacy = \WP_Mangaverse\Database\Tables::legacy_name( $key );
	$exists = $legacy === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $legacy ) );

	if ( ! $exists ) {
		continue;
	}

	// Only drop a legacy table that is provably ours; never Madara's.
	$columns = $wpdb->get_col( 'DESCRIBE `' . $legacy . '`' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	$columns = is_array( $columns ) ? array_map( 'strtolower', $columns ) : array();
	$owned   = true;

	foreach ( \WP_Mangaverse\Database\Tables::ownership_columns()[ $key ] as $column ) {
		if ( ! in_array( strtolower( $column ), $columns, true ) ) {
			$owned = false;
			break;
		}
	}

	if ( $owned ) {
		$tables[] = $legacy;
	}
}

foreach ( array_unique( $tables ) as $table ) {
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names come from Tables/ownership checks above.
	$wpdb->query( "DROP TABLE IF EXISTS `{$table}`" );
}

// Series CPT content and taxonomies.
$series_ids = get_posts(
	array(
		'post_type'      => 'manga_series',
		'post_status'    => 'any',
		'fields'         => 'ids',
		'posts_per_page' => -1,
	)
);

foreach ( $series_ids as $series_id ) {
	wp_delete_post( $series_id, true );
}

foreach ( array( 'manga_genre', 'manga_tag', 'manga_author', 'manga_artist', 'manga_status', 'manga_type' ) as $taxonomy ) {
	$terms = get_terms(
		array(
			'taxonomy'   => $taxonomy,
			'hide_empty' => false,
			'fields'     => 'ids',
		)
	);

	if ( ! is_wp_error( $terms ) ) {
		foreach ( $terms as $term_id ) {
			wp_delete_term( $term_id, $taxonomy );
		}
	}
}

$options = array(
	'wp_mangaverse_settings',
	'wp_mangaverse_delete_data_on_uninstall',
	'wp_mangaverse_db_version',
	'wp_mangaverse_roles_version',
);

foreach ( $options as $option ) {
	delete_option( $option );
}
