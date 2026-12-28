<?php
/**
 * Adds and removes the bundled demo series.
 *
 * Artwork and stories are original to this project; regenerate them with
 * scripts/build-demo.mjs. Everything created is marked, so removal never
 * touches the site's own content.
 *
 * @package WP_Mangaverse
 */

namespace WP_Mangaverse\Integrations;

use WP_Mangaverse\Core\ChapterEditor;
use WP_Mangaverse\Core\PostTypes;
use WP_Mangaverse\Core\Taxonomies;
use WP_Mangaverse\Database\Tables;
use WP_Mangaverse\Storage\StorageManager;

defined( 'ABSPATH' ) || exit;

final class DemoImporter {

	/** Set on demo series, covers and terms this importer created. */
	private const MARK = '_mangaverse_demo';

	/** @return int[] */
	public static function series_ids(): array {
		return array_map( 'intval', get_posts( array( 'post_type' => PostTypes::POST_TYPE, 'post_status' => array( 'any', 'trash' ), 'posts_per_page' => -1, 'fields' => 'ids', 'meta_key' => self::MARK ) ) ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
	}

	/**
	 * Adds every demo series that is not there yet.
	 *
	 * @return array{series: int, chapters: int}|\WP_Error
	 */
	public static function import(): array|\WP_Error {
		$list = json_decode( (string) @file_get_contents( self::path( 'demo.json' ) ), true ); // phpcs:ignore
		if ( ! is_array( $list ) || ! $list ) {
			return new \WP_Error( 'mangaverse_demo_missing', __( 'The demo files are missing. Please reinstall the plugin.', 'wp-mangaverse' ) );
		}
		wp_raise_memory_limit( 'image' );
		$existing = array_map( static fn( int $id ): string => (string) get_post_meta( $id, self::MARK, true ), self::series_ids() );
		$result   = array( 'series' => 0, 'chapters' => 0 );
		foreach ( $list as $index => $item ) {
			if ( in_array( $item['slug'], $existing, true ) ) {
				continue;
			}
			$added = self::add_series( $item, $index );
			if ( is_wp_error( $added ) ) {
				return $added;
			}
			$result['series']++;
			$result['chapters'] += $added;
		}
		return $result;
	}

	private static function path( string $file ): string {
		return WP_MANGAVERSE_DIR . 'assets/demo/' . $file;
	}

	/** @return int|\WP_Error Number of chapters added. A failed series is removed again. */
	private static function add_series( array $item, int $index ): int|\WP_Error {
		$count = count( $item['chapters'] );
		// Weekly releases, the latest a few days ago and staggered between series.
		$latest = time() - ( 1 + $index ) * DAY_IN_SECONDS;
		$first  = $latest - ( $count - 1 ) * WEEK_IN_SECONDS;
		$id     = wp_insert_post(
			wp_slash(
				array(
					'post_type'     => PostTypes::POST_TYPE,
					'post_status'   => 'publish',
					'post_title'    => $item['title'],
					'post_name'     => $item['slug'],
					'post_excerpt'  => $item['excerpt'],
					'post_content'  => implode( "\n\n", array_map( static fn( string $text ): string => "<!-- wp:paragraph -->\n<p>" . esc_html( $text ) . "</p>\n<!-- /wp:paragraph -->", $item['synopsis'] ) ),
					'post_date_gmt' => gmdate( 'Y-m-d H:i:s', $first ),
					'post_date'     => get_date_from_gmt( gmdate( 'Y-m-d H:i:s', $first ) ),
					'meta_input'    => array( self::MARK => $item['slug'] ),
				)
			),
			true
		);
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		try {
			foreach ( array( Taxonomies::GENRE => $item['genres'], Taxonomies::TAG => $item['tags'], Taxonomies::AUTHOR => array( $item['author'] ), Taxonomies::ARTIST => array( $item['artist'] ), Taxonomies::STATUS => array( $item['status'] ), Taxonomies::TYPE => array( $item['type'] ) ) as $taxonomy => $names ) {
				self::add_terms( $id, $taxonomy, $names );
			}
			self::add_cover( $id, $item );
			foreach ( $item['chapters'] as $offset => $title ) {
				self::add_chapter( $id, $item['slug'], $offset + 1, $title, $first + $offset * WEEK_IN_SECONDS );
			}
		} catch ( \RuntimeException $error ) {
			self::remove_series( $id );
			return new \WP_Error( 'mangaverse_demo_failed', $error->getMessage() );
		}
		return $count;
	}

	private static function add_terms( int $post_id, string $taxonomy, array $names ): void {
		$ids = array();
		foreach ( $names as $name ) {
			$term = term_exists( $name, $taxonomy );
			if ( ! $term ) {
				$term = wp_insert_term( $name, $taxonomy );
				if ( is_wp_error( $term ) ) {
					throw new \RuntimeException( $term->get_error_message() );
				}
				add_term_meta( (int) $term['term_id'], self::MARK, 1 );
			}
			$ids[] = (int) $term['term_id'];
		}
		wp_set_object_terms( $post_id, $ids, $taxonomy );
	}

	private static function add_cover( int $post_id, array $item ): void {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
		// Sideloading moves the file, so hand it a copy.
		$copy = wp_tempnam( 'cover.webp' );
		if ( ! $copy || ! copy( self::path( $item['slug'] . '/cover.webp' ), $copy ) ) {
			throw new \RuntimeException( __( 'A demo cover could not be copied.', 'wp-mangaverse' ) );
		}
		$cover = media_handle_sideload( array( 'name' => $item['slug'] . '-cover.webp', 'tmp_name' => $copy ), $post_id, $item['title'] );
		if ( is_wp_error( $cover ) ) {
			wp_delete_file( $copy );
			throw new \RuntimeException( $cover->get_error_message() );
		}
		update_post_meta( $cover, self::MARK, $item['slug'] );
		/* translators: %s: series title. */
		update_post_meta( $cover, '_wp_attachment_image_alt', wp_slash( sprintf( __( 'Cover of %s', 'wp-mangaverse' ), $item['title'] ) ) );
		set_post_thumbnail( $post_id, $cover );
	}

	private static function add_chapter( int $series_id, string $slug, int $number, string $title, int $released ): void {
		global $wpdb;
		$failed = static fn(): \RuntimeException => new \RuntimeException( __( 'A demo chapter could not be saved.', 'wp-mangaverse' ) );
		$files  = glob( self::path( $slug . '/' . $number . '-*.webp' ) ) ?: array();
		natsort( $files );
		$files = array_values( $files );
		// Draft until its pages exist. Always stored on this server, whatever storage is configured.
		$saved = $files && $wpdb->insert( Tables::name( Tables::CHAPTERS ), array( 'series_id' => $series_id, 'chapter_number' => $number, 'title' => $title, 'slug' => 'chapter-' . $number, 'status' => 'draft', 'storage_driver' => 'local', 'page_count' => count( $files ), 'release_date' => gmdate( 'Y-m-d H:i:s', $released ) ) );
		if ( ! $saved ) {
			throw $failed();
		}
		$chapter_id = (int) $wpdb->insert_id;
		$driver     = StorageManager::instance()->driver( 'local' );
		foreach ( $files as $index => $file ) {
			$size = getimagesize( $file );
			$key  = sprintf( '%d/%d/%03d.webp', $series_id, $chapter_id, $index + 1 );
			$row  = array( 'chapter_id' => $chapter_id, 'page_index' => $index + 1, 'object_key' => $key, 'mime_type' => 'image/webp', 'width' => (int) ( $size[0] ?? 0 ), 'height' => (int) ( $size[1] ?? 0 ) );
			// Row first, so removing a failed series also finds this file.
			if ( ! $size || ! $wpdb->insert( Tables::name( Tables::PAGES ), $row ) || ! $driver->store( $key, $file, 'image/webp' ) ) {
				throw $failed();
			}
		}
		$wpdb->update( Tables::name( Tables::CHAPTERS ), array( 'status' => 'published' ), array( 'id' => $chapter_id ) );
	}

	/** Deletes all demo series with their chapters, images, covers and unused demo terms. */
	public static function remove(): int {
		$ids = self::series_ids();
		foreach ( $ids as $id ) {
			self::remove_series( $id );
		}
		$terms = get_terms( array( 'taxonomy' => Taxonomies::all(), 'hide_empty' => false, 'meta_key' => self::MARK ) ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			// Keep terms the site has started using for its own series.
			if ( ! get_objects_in_term( $term->term_id, $term->taxonomy ) ) {
				wp_delete_term( $term->term_id, $term->taxonomy );
			}
		}
		return count( $ids );
	}

	private static function remove_series( int $id ): void {
		global $wpdb;
		$table = Tables::name( Tables::CHAPTERS );
		foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$table} WHERE series_id = %d", $id ) ) as $chapter ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ChapterEditor::delete( (int) $chapter );
		}
		$cover = (int) get_post_thumbnail_id( $id );
		if ( $cover && get_post_meta( $cover, self::MARK, true ) ) {
			wp_delete_attachment( $cover, true );
		}
		wp_delete_post( $id, true );
	}
}
