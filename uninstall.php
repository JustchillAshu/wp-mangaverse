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

if ( ! defined( 'WP_MANGAVERSE_DIR' ) ) {
	define( 'WP_MANGAVERSE_DIR', __DIR__ . '/' );
}
require_once __DIR__ . '/includes/Autoloader.php';
\WP_Mangaverse\Autoloader::register();

// Page images on this server. Files on S3, R2 or Bunny stay: removing them could take hours.
$chapters = \WP_Mangaverse\Database\Tables::name( 'chapters' );
$pages    = \WP_Mangaverse\Database\Tables::name( 'pages' );
if ( $pages === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $pages ) ) ) {
	$driver = new \WP_Mangaverse\Storage\Drivers\LocalDriver();
	$last   = 0;
	do {
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$files = $wpdb->get_results( $wpdb->prepare( "SELECT g.id, g.object_key FROM {$pages} g INNER JOIN {$chapters} c ON c.id = g.chapter_id WHERE g.id > %d AND c.storage_driver = 'local' ORDER BY g.id LIMIT 1000", $last ) );
		foreach ( $files as $file ) {
			$driver->delete( $file->object_key );
			$last = (int) $file->id;
		}
	} while ( $files );

	// Only removes these folders when nothing else is in them.
	$uploads = wp_upload_dir();
	foreach ( array( \WP_Mangaverse\Settings::instance()->get( 'local_subdir', 'manga' ), 'manga-imports', 'manga-tmp' ) as $folder ) {
		$folder = trim( (string) $folder, '/ ' );
		if ( '' !== $folder && is_dir( $uploads['basedir'] . '/' . $folder ) ) {
			@rmdir( $uploads['basedir'] . '/' . $folder ); // phpcs:ignore
		}
	}
}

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
	// The plugin is already deactivated here, so WordPress no longer knows its taxonomies.
	if ( ! taxonomy_exists( $taxonomy ) ) {
		register_taxonomy( $taxonomy, 'manga_series' );
	}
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

delete_metadata( 'user', 0, 'mangaverse_member_until', '', true );

// Role and permissions.
remove_role( \WP_Mangaverse\Core\Capabilities::SCANLATOR_ROLE );
foreach ( array_keys( wp_roles()->roles ) as $role_name ) {
	$role = get_role( $role_name );
	foreach ( \WP_Mangaverse\Core\Capabilities::all_caps() as $capability ) {
		if ( $role && isset( $role->capabilities[ $capability ] ) ) {
			$role->remove_cap( $capability );
		}
	}
}

$options = array(
	'wp_mangaverse_settings',
	'wp_mangaverse_delete_data_on_uninstall',
	'wp_mangaverse_default_terms_seeded',
	'wp_mangaverse_db_version',
	'wp_mangaverse_roles_version',
);

foreach ( $options as $option ) {
	delete_option( $option );
}
