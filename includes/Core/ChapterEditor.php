<?php
/**
 * Validated chapter changes, shared by every admin entry point.
 *
 * Permission checks live here so no caller can skip them.
 *
 * @package WP_Mangaverse
 */

namespace WP_Mangaverse\Core;

use WP_Mangaverse\Database\Tables;
use WP_Mangaverse\Media\IngestionQueue;
use WP_Mangaverse\Storage\StorageManager;

defined( 'ABSPATH' ) || exit;

final class ChapterEditor {

	public const STATUSES = array( 'published', 'scheduled', 'draft', 'private' );

	/** @return array<string, string> */
	public static function status_labels(): array {
		return array(
			'published' => __( 'Published', 'wp-mangaverse' ),
			'scheduled' => __( 'Scheduled', 'wp-mangaverse' ),
			'draft'     => __( 'Draft', 'wp-mangaverse' ),
			'private'   => __( 'Private', 'wp-mangaverse' ),
		);
	}

	public static function get( int $id ): ?object {
		global $wpdb;
		$table = Tables::name( Tables::CHAPTERS );
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	public static function can_edit( object $chapter ): bool {
		return PostTypes::POST_TYPE === get_post_type( (int) $chapter->series_id ) && current_user_can( 'edit_post', (int) $chapter->series_id );
	}

	/** Private is the takedown state, so only takedown managers may set, clear or delete it. */
	public static function can_change_status( object $chapter ): bool {
		return 'private' !== $chapter->status || current_user_can( Capabilities::TAKEDOWN );
	}

	/**
	 * @param array<string, mixed> $changes Any of: chapter_number, volume_number, title, slug, status,
	 *                                      release_date (site time), is_locked, coin_price. Others keep their value.
	 */
	public static function update( int $id, array $changes ): bool|\WP_Error {
		global $wpdb;
		$table   = Tables::name( Tables::CHAPTERS );
		$chapter = self::get( $id );
		if ( ! $chapter || ! self::can_edit( $chapter ) ) {
			return self::error( __( 'You are not allowed to edit this chapter.', 'wp-mangaverse' ) );
		}

		$data = array();
		foreach ( array( 'chapter_number' => __( 'chapter number', 'wp-mangaverse' ), 'volume_number' => __( 'volume number', 'wp-mangaverse' ) ) as $field => $label ) {
			if ( ! isset( $changes[ $field ] ) ) {
				continue;
			}
			$value = trim( (string) $changes[ $field ] );
			if ( ! preg_match( '/^[0-9]{1,4}(?:\.[0-9]{1,2})?$/', $value ) || ( 'chapter_number' === $field && (float) $value <= 0 ) ) {
				/* translators: %s: field name. */
				return self::error( sprintf( __( 'Enter a valid %s, such as 5 or 5.5.', 'wp-mangaverse' ), $label ) );
			}
			$data[ $field ] = number_format( (float) $value, 2, '.', '' );
		}
		if ( isset( $changes['title'] ) ) {
			$title         = sanitize_text_field( (string) $changes['title'] );
			$data['title'] = '' === $title ? null : mb_substr( $title, 0, 255 );
		}
		if ( isset( $changes['slug'] ) ) {
			$number       = rtrim( rtrim( $data['chapter_number'] ?? $chapter->chapter_number, '0' ), '.' );
			$data['slug'] = sanitize_title( (string) $changes['slug'] ) ?: 'chapter-' . str_replace( '.', '-', $number );
			if ( strlen( $data['slug'] ) > 100 ) {
				return self::error( __( 'This URL name is too long.', 'wp-mangaverse' ) );
			}
		}
		foreach ( array( 'chapter_number' => __( 'This series already has a chapter with that number.', 'wp-mangaverse' ), 'slug' => __( 'Another chapter in this series already uses that URL name.', 'wp-mangaverse' ) ) as $field => $message ) {
			if ( isset( $data[ $field ] ) && $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE series_id = %d AND {$field} = %s AND id <> %d", (int) $chapter->series_id, $data[ $field ], $id ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				return self::error( $message );
			}
		}

		$status = (string) ( $changes['status'] ?? $chapter->status );
		if ( ! in_array( $status, self::STATUSES, true ) ) {
			return self::error( __( 'Choose a valid status.', 'wp-mangaverse' ) );
		}
		if ( $status !== $chapter->status && ( ! self::can_change_status( $chapter ) || ( 'private' === $status && ! current_user_can( Capabilities::TAKEDOWN ) ) ) ) {
			return self::error( __( 'Only editors can make a chapter private or bring a private one back.', 'wp-mangaverse' ) );
		}
		$data['status'] = $status;
		$now            = gmdate( 'Y-m-d H:i:s' );
		if ( 'scheduled' === $status ) {
			$date = isset( $changes['release_date'] ) ? self::to_utc( (string) $changes['release_date'] ) : $chapter->release_date;
			if ( ! $date || $date <= $now ) {
				return self::error( __( 'Choose a release date in the future.', 'wp-mangaverse' ) );
			}
			$data['release_date'] = $date;
		} elseif ( 'published' === $status && ( ! $chapter->release_date || $chapter->release_date > $now ) ) {
			$data['release_date'] = $now;
		}

		if ( isset( $changes['is_locked'] ) || isset( $changes['coin_price'] ) ) {
			if ( ! current_user_can( Capabilities::MANAGE_CHAPTERS ) ) {
				return self::error( __( 'Only editors can lock chapters.', 'wp-mangaverse' ) );
			}
			$data['is_locked']  = empty( $changes['is_locked'] ?? $chapter->is_locked ) ? 0 : 1;
			$data['coin_price'] = max( 0, min( 1000000, (int) ( $changes['coin_price'] ?? $chapter->coin_price ) ) );
		}

		if ( false === $wpdb->update( $table, $data, array( 'id' => $id ) ) ) {
			return self::error( __( 'The chapter could not be saved. Please try again.', 'wp-mangaverse' ) );
		}
		if ( ! empty( $data['is_locked'] ) && ! $chapter->is_locked ) {
			Access::hide_files( $chapter );
		}
		if ( 'scheduled' === $status || 'scheduled' === $chapter->status ) {
			IngestionQueue::instance()->schedule_next_release();
		}
		if ( 'published' === $status && 'published' !== $chapter->status ) {
			do_action( 'mangaverse_chapter_published', $id );
		}
		return true;
	}

	/**
	 * Permanently deletes a chapter, its pages, bookmarks and stored images.
	 *
	 * Reading history is kept: its revision counter prevents stale devices from
	 * overwriting newer progress, and history of missing chapters is never shown.
	 *
	 * @return int|\WP_Error Number of image files that could not be removed.
	 */
	public static function delete( int $id ): int|\WP_Error {
		global $wpdb;
		$chapter = self::get( $id );
		if ( ! $chapter || ! self::can_edit( $chapter ) || ! self::can_change_status( $chapter ) ) {
			return self::error( __( 'You are not allowed to delete this chapter.', 'wp-mangaverse' ) );
		}
		$pages = Tables::name( Tables::PAGES );
		$keys  = $wpdb->get_col( $wpdb->prepare( "SELECT object_key FROM {$pages} WHERE chapter_id = %d", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		// Rows first: a leftover file is harmless, a chapter with missing images is not.
		if ( ! $wpdb->delete( Tables::name( Tables::CHAPTERS ), array( 'id' => $id ), array( '%d' ) ) ) {
			return self::error( __( 'The chapter could not be deleted. Please try again.', 'wp-mangaverse' ) );
		}
		$wpdb->delete( $pages, array( 'chapter_id' => $id ), array( '%d' ) );
		$wpdb->delete( Tables::name( Tables::BOOKMARKS ), array( 'chapter_id' => $id ), array( '%d' ) );

		$failed = 0;
		foreach ( $keys as $key ) {
			try {
				$removed = StorageManager::instance()->driver( (string) $chapter->storage_driver )->delete( (string) $key );
			} catch ( \Throwable $error ) {
				$removed = false;
			}
			$failed += $removed ? 0 : 1;
		}
		if ( 'scheduled' === $chapter->status ) {
			IngestionQueue::instance()->schedule_next_release();
		}
		return $failed;
	}

	private static function to_utc( string $value ): ?string {
		if ( '' === trim( $value ) ) {
			return null;
		}
		try {
			return ( new \DateTimeImmutable( $value, wp_timezone() ) )->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
		} catch ( \Throwable $error ) {
			return null;
		}
	}

	private static function error( string $message ): \WP_Error {
		return new \WP_Error( 'mangaverse_chapter_edit', $message );
	}
}
