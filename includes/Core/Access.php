<?php
/**
 * Who may read a chapter, and where the images of locked chapters live.
 *
 * @package WP_Mangaverse
 */

namespace WP_Mangaverse\Core;

use WP_Mangaverse\Database\Tables;
use WP_Mangaverse\Storage\Drivers\LocalDriver;
use WP_Mangaverse\Storage\StorageManager;

defined( 'ABSPATH' ) || exit;

final class Access {

	/** Published under a public, unprotected series. Says nothing about locks. */
	public static function is_public( object $chapter ): bool {
		$series = get_post( (int) $chapter->series_id );
		return 'published' === $chapter->status && $series && PostTypes::POST_TYPE === $series->post_type && 'publish' === $series->post_status && '' === $series->post_password;
	}

	public static function can_read( object $chapter, int $user_id ): bool {
		global $wpdb;
		if ( ! $chapter->is_locked ) {
			return true;
		}
		if ( $user_id < 1 ) {
			return false;
		}
		if ( user_can( $user_id, 'edit_post', (int) $chapter->series_id ) || Wallet::member_until( $user_id ) ) {
			return true;
		}
		$table = Tables::name( Tables::UNLOCKS );
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE user_id = %d AND chapter_id = %d", $user_id, (int) $chapter->id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/** The same rule as SQL, for queries joining chapters as "c" and series as "s". */
	public static function sql( int $user_id ): string {
		if ( user_can( $user_id, Capabilities::EDIT_OTHERS_SERIES ) || Wallet::member_until( $user_id ) ) {
			return '1 = 1';
		}
		$table = Tables::name( Tables::UNLOCKS );
		$own   = user_can( $user_id, Capabilities::EDIT_SERIES ) ? " OR s.post_author = {$user_id}" : '';
		return "(c.is_locked = 0 OR EXISTS (SELECT 1 FROM {$table} k WHERE k.user_id = {$user_id} AND k.chapter_id = c.id){$own})";
	}

	/** Unguessable folder name for a chapter: its image addresses are the only key to them. */
	public static function folder( int $series_id, int $chapter_id ): string {
		return sprintf( '%d/%d-%s', $series_id, $chapter_id, strtolower( wp_generate_password( 24, false ) ) );
	}

	/**
	 * Moves a chapter's images to a new secret folder, so addresses seen or guessed
	 * before it was locked stop working. Only possible for files on this server.
	 *
	 * @return bool False when some images could not be moved.
	 */
	public static function hide_files( object $chapter ): bool {
		global $wpdb;
		$driver = StorageManager::instance()->driver( 'local' );
		if ( 'local' !== $chapter->storage_driver || ! $driver instanceof LocalDriver ) {
			return true;
		}
		$table  = Tables::name( Tables::PAGES );
		$folder = self::folder( (int) $chapter->series_id, (int) $chapter->id );
		$done   = true;
		foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT id, object_key FROM {$table} WHERE chapter_id = %d", (int) $chapter->id ) ) as $page ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$key = $folder . '/' . basename( $page->object_key );
			if ( ! $driver->move( $page->object_key, $key ) ) {
				$done = false;
				continue;
			}
			if ( false === $wpdb->update( $table, array( 'object_key' => $key ), array( 'id' => (int) $page->id ) ) ) {
				$driver->move( $key, $page->object_key );
				$done = false;
			}
		}
		return $done;
	}

	/** Upgrade step: chapters locked before secret folders existed. */
	public static function hide_locked_chapters(): void {
		global $wpdb;
		$chapters = Tables::name( Tables::CHAPTERS );
		array_map( array( self::class, 'hide_files' ), $wpdb->get_results( "SELECT * FROM {$chapters} WHERE is_locked = 1 AND storage_driver = 'local'" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}
}
