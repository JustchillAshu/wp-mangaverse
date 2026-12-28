<?php
/**
 * Removes a series' chapters, images and reader data when it is deleted.
 *
 * Moving a series to the trash changes nothing; only permanent deletion does.
 *
 * @package WP_Mangaverse
 */

namespace WP_Mangaverse\Core;

use WP_Mangaverse\Database\Tables;
use WP_Mangaverse\Media\IngestionQueue;
use WP_Mangaverse\Storage\StorageManager;

defined( 'ABSPATH' ) || exit;

final class SeriesCleaner {

	/** Files removed per background job on remote storage. */
	private const BATCH = 100;

	public static function register(): void {
		add_action( 'before_delete_post', array( self::class, 'on_delete' ), 10, 2 );
		add_action( 'admin_notices', array( self::class, 'trash_notice' ) );
	}

	public static function on_delete( int $post_id, \WP_Post $post ): void {
		if ( PostTypes::POST_TYPE === $post->post_type ) {
			self::purge( $post_id );
		}
	}

	/** Deletes everything stored for a series. WordPress has already checked who may delete it. */
	public static function purge( int $series_id ): void {
		global $wpdb;
		$chapters = Tables::name( Tables::CHAPTERS );
		$pages    = Tables::name( Tables::PAGES );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$files = $wpdb->get_results( $wpdb->prepare( "SELECT c.storage_driver, g.object_key FROM {$pages} g INNER JOIN {$chapters} c ON c.id = g.chapter_id WHERE c.series_id = %d", $series_id ) );
		$wpdb->query( $wpdb->prepare( "DELETE g FROM {$pages} g INNER JOIN {$chapters} c ON c.id = g.chapter_id WHERE c.series_id = %d", $series_id ) );
		// phpcs:enable
		foreach ( array( Tables::CHAPTERS, Tables::BOOKMARKS, Tables::HISTORY, Tables::UNLOCKS, Tables::VIEWS ) as $table ) {
			$wpdb->delete( Tables::name( $table ), array( 'series_id' => $series_id ), array( '%d' ) );
		}

		$by_driver = array();
		foreach ( $files as $file ) {
			$by_driver[ $file->storage_driver ][] = $file->object_key;
		}
		foreach ( $by_driver as $driver => $keys ) {
			if ( 'local' === $driver ) {
				self::delete_files( $driver, $keys );
				continue;
			}
			// Remote storage needs one request per file: too slow to wait for.
			foreach ( array_chunk( $keys, self::BATCH ) as $batch ) {
				IngestionQueue::instance()->enqueue( IngestionQueue::JOB_DELETE_FILES, array( 'driver' => $driver, 'keys' => $batch ), array( 'max_attempts' => 6 ) );
			}
		}
		IngestionQueue::instance()->schedule_next_release();
	}

	/** @return int Number of files that could not be removed. */
	public static function delete_files( string $driver, array $keys ): int {
		$failed = 0;
		foreach ( $keys as $key ) {
			try {
				$failed += StorageManager::instance()->driver( $driver )->delete( (string) $key ) ? 0 : 1;
			} catch ( \Throwable $error ) {
				$failed++;
			}
		}
		return $failed;
	}

	/** Background job. Files that are already gone count as removed, so a retry is safe. */
	public static function run_job( array $payload, callable $progress ): array|\WP_Error {
		$keys   = array_map( 'strval', (array) ( $payload['keys'] ?? array() ) );
		$failed = self::delete_files( (string) ( $payload['driver'] ?? '' ), $keys );
		$progress( 100, '' );
		if ( $failed ) {
			/* translators: %d: number of files. */
			return new \WP_Error( 'mangaverse_delete_failed', sprintf( _n( '%d image could not be deleted from storage.', '%d images could not be deleted from storage.', $failed, 'wp-mangaverse' ), $failed ) );
		}
		return array( 'deleted' => count( $keys ) );
	}

	/** @return int[] Deleted series that still have chapters, from before this cleanup existed. */
	public static function orphans(): array {
		global $wpdb;
		$chapters = Tables::name( Tables::CHAPTERS );
		return array_map( 'intval', $wpdb->get_col( "SELECT DISTINCT c.series_id FROM {$chapters} c LEFT JOIN {$wpdb->posts} p ON p.ID = c.series_id WHERE p.ID IS NULL" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	public static function trash_notice(): void {
		$screen = get_current_screen();
		if ( $screen && 'edit-' . PostTypes::POST_TYPE === $screen->id && 'trash' === ( $_GET['post_status'] ?? '' ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'Deleting a series permanently also deletes its chapters, page images, and readers’ bookmarks and progress.', 'wp-mangaverse' ) . '</p></div>';
		}
	}
}
