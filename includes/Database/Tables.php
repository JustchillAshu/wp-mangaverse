<?php
/**
 * Canonical table-name resolver.
 *
 * Plugin tables are namespaced `wp_mangaverse_*` so they can coexist with
 * Madara/WP-Manga (`wp_manga_*`) on the same site — required for the live
 * migration importer. Legacy `wp_manga_*` tables from pre-1.2.0 builds are
 * renamed during the upgrade (see Migrations::maybe_upgrade()).
 *
 * @package WP_Mangaverse
 */

namespace WP_Mangaverse\Database;

defined( 'ABSPATH' ) || exit;

final class Tables {

	public const CHAPTERS    = 'chapters';
	public const PAGES       = 'pages';
	public const HISTORY     = 'history';
	public const BOOKMARKS   = 'bookmarks';
	public const UNLOCKS     = 'unlocks';
	public const COIN_LEDGER = 'coin_ledger';
	public const JOBS        = 'jobs';
	public const VIEWS       = 'views';

	public const PREFIX = 'mangaverse_';

	public const LEGACY_PREFIX = 'manga_';

	/**
	 * @return string[]
	 */
	public static function keys(): array {
		return array(
			self::CHAPTERS,
			self::PAGES,
			self::HISTORY,
			self::BOOKMARKS,
			self::UNLOCKS,
			self::COIN_LEDGER,
			self::JOBS,
			self::VIEWS,
		);
	}

	public static function name( string $key ): string {
		global $wpdb;

		return $wpdb->prefix . self::PREFIX . $key;
	}

	public static function legacy_name( string $key ): string {
		global $wpdb;

		return $wpdb->prefix . self::LEGACY_PREFIX . $key;
	}

	/**
	 * Columns that prove a legacy table belongs to this plugin (rather than
	 * Madara, which also owns a `wp_manga_chapters` table with a different
	 * schema).
	 *
	 * @return array<string, string[]>
	 */
	public static function ownership_columns(): array {
		return array(
			self::CHAPTERS    => array( 'id', 'series_id', 'chapter_number' ),
			self::PAGES       => array( 'id', 'chapter_id', 'object_key' ),
			self::HISTORY     => array( 'id', 'user_id', 'series_id', 'chapter_id' ),
			self::BOOKMARKS   => array( 'id', 'user_id', 'series_id', 'page_index' ),
			self::UNLOCKS     => array( 'id', 'user_id', 'chapter_id', 'unlock_type' ),
			self::COIN_LEDGER => array( 'id', 'user_id', 'delta', 'reason' ),
			self::JOBS        => array( 'id', 'job_type', 'status' ),
			self::VIEWS       => array( 'series_id', 'view_day', 'views' ),
		);
	}
}
