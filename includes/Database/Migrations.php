<?php
/**
 * dbDelta schema installer (spec §4.2) — 6 core tables + internal jobs queue.
 *
 * Tables are namespaced `wp_mangaverse_*` (see Tables.php) so a live
 * Madara/WP-Manga installation can coexist with this plugin during migration.
 * Pre-1.2.0 `wp_manga_*` tables owned by this plugin are renamed in place;
 * Madara's identically named tables are detected and left untouched.
 *
 * Formatting follows dbDelta rules: one column per line, two spaces after
 * PRIMARY KEY, explicit KEY clauses. Statements are idempotent; dbDelta only
 * applies differences against the live schema.
 *
 * @package WP_Mangaverse
 */

namespace WP_Mangaverse\Database;

defined( 'ABSPATH' ) || exit;

final class Migrations {

	public const DB_VERSION = '1.5.0';

	public const OPTION_DB_VERSION = 'wp_mangaverse_db_version';

	/**
	 * Runs the schema on activation (or when DB_VERSION bumps on plugin update).
	 */
	public static function install(): void {
		if ( self::DB_VERSION === get_option( self::OPTION_DB_VERSION ) ) {
			return;
		}

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		self::migrate_legacy_tables();

		foreach ( self::schema() as $sql ) {
			dbDelta( $sql );
		}

		$previous = (string) get_option( self::OPTION_DB_VERSION );
		update_option( self::OPTION_DB_VERSION, self::DB_VERSION );

		if ( '' !== $previous && version_compare( $previous, '1.5.0', '<' ) ) {
			\WP_Mangaverse\Core\Access::hide_locked_chapters();
		}
	}

	/**
	 * Cheap version check on init — catches schema changes after plugin updates.
	 */
	public static function maybe_upgrade(): void {
		if ( self::DB_VERSION !== get_option( self::OPTION_DB_VERSION ) ) {
			self::install();
		}
	}

	/**
	 * Renames pre-1.2.0 plugin tables (`wp_manga_*`) to `wp_mangaverse_*`.
	 *
	 * Ownership is proven by required columns: Madara also owns a
	 * `wp_manga_chapters` table, but it has `chapter_id`/`manga_id`, not
	 * `id`/`series_id`/`chapter_number`, so it is never renamed or altered.
	 */
	public static function migrate_legacy_tables(): void {
		global $wpdb;

		$ownership = Tables::ownership_columns();

		foreach ( Tables::keys() as $key ) {
			$legacy = Tables::legacy_name( $key );
			$target = Tables::name( $key );

			if ( ! self::table_exists( $legacy ) || self::table_exists( $target ) ) {
				continue;
			}

			$columns = $wpdb->get_col( 'DESCRIBE `' . self::identifier( $legacy ) . '`' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

			if ( ! is_array( $columns ) || ! self::has_columns( $columns, $ownership[ $key ] ) ) {
				continue;
			}

			$renamed = $wpdb->query( // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				'RENAME TABLE `' . self::identifier( $legacy ) . '` TO `' . self::identifier( $target ) . '`'
			);

			if ( false !== $renamed ) {
				do_action( 'wp_mangaverse_legacy_table_renamed', $legacy, $target );
			}
		}
	}

	/**
	 * @param string[] $columns
	 * @param string[] $required
	 */
	private static function has_columns( array $columns, array $required ): bool {
		$columns = array_map( 'strtolower', $columns );

		foreach ( $required as $column ) {
			if ( ! in_array( strtolower( $column ), $columns, true ) ) {
				return false;
			}
		}

		return true;
	}

	private static function table_exists( string $table ): bool {
		global $wpdb;

		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
	}

	/**
	 * Table names are built from $wpdb->prefix (trusted), but validate before
	 * interpolating into an identifier position anyway.
	 */
	private static function identifier( string $table ): string {
		if ( ! preg_match( '/^[A-Za-z0-9_]+$/', $table ) ) {
			return '';
		}

		return $table;
	}

	/**
	 * @return string[] CREATE TABLE statements.
	 */
	public static function schema(): array {
		global $wpdb;

		$suffix  = $wpdb->get_charset_collate();
		$chapters = Tables::name( Tables::CHAPTERS );
		$pages    = Tables::name( Tables::PAGES );
		$history  = Tables::name( Tables::HISTORY );
		$bookmarks = Tables::name( Tables::BOOKMARKS );
		$unlocks  = Tables::name( Tables::UNLOCKS );
		$ledger   = Tables::name( Tables::COIN_LEDGER );
		$jobs     = Tables::name( Tables::JOBS );
		$views    = Tables::name( Tables::VIEWS );

		return array(
			// chapters (spec §4.2).
			"CREATE TABLE {$chapters} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				series_id BIGINT UNSIGNED NOT NULL,
				volume_number DECIMAL(6,2) DEFAULT 1.00,
				chapter_number DECIMAL(6,2) NOT NULL,
				title VARCHAR(255) NULL,
				slug VARCHAR(100) NOT NULL,
				status VARCHAR(20) NOT NULL DEFAULT 'draft',
				storage_driver VARCHAR(50) NOT NULL DEFAULT 'local',
				page_count INT UNSIGNED NOT NULL DEFAULT 0,
				is_locked TINYINT(1) NOT NULL DEFAULT 0,
				coin_price INT UNSIGNED NOT NULL DEFAULT 0,
				view_count BIGINT UNSIGNED NOT NULL DEFAULT 0,
				release_date DATETIME NULL,
				created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
				updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
				PRIMARY KEY  (id),
				UNIQUE KEY uq_series_chapter (series_id, chapter_number),
				UNIQUE KEY uq_series_slug (series_id, slug),
				KEY idx_status_release (status, release_date),
				KEY idx_series (series_id)
			) {$suffix}",

			// pages — driver-relative object keys, single source of truth (spec §4.2).
			"CREATE TABLE {$pages} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				chapter_id BIGINT UNSIGNED NOT NULL,
				page_index INT UNSIGNED NOT NULL,
				object_key VARCHAR(500) NOT NULL,
				mime_type VARCHAR(30) NOT NULL DEFAULT 'image/webp',
				width INT UNSIGNED NOT NULL,
				height INT UNSIGNED NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY uq_chapter_page (chapter_id, page_index)
			) {$suffix}",

			// history — "Continue Reading", one row per user per series (spec §4.2).
			"CREATE TABLE {$history} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				user_id BIGINT UNSIGNED NOT NULL,
				series_id BIGINT UNSIGNED NOT NULL,
				chapter_id BIGINT UNSIGNED NOT NULL,
				last_page INT UNSIGNED DEFAULT 1,
				revision BIGINT UNSIGNED NOT NULL DEFAULT 1,
				scroll_percentage FLOAT DEFAULT 0,
				updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
				PRIMARY KEY  (id),
				UNIQUE KEY uq_user_series (user_id, series_id)
			) {$suffix}",

			// bookmarks — explicit bookmarks, multiple per series (spec §4.2).
			"CREATE TABLE {$bookmarks} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				user_id BIGINT UNSIGNED NOT NULL,
				series_id BIGINT UNSIGNED NOT NULL,
				chapter_id BIGINT UNSIGNED NOT NULL,
				page_index INT UNSIGNED DEFAULT 1,
				label VARCHAR(100) NULL,
				created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY  (id),
				UNIQUE KEY uq_user_chapter_page (user_id, chapter_id, page_index),
				KEY idx_user_series (user_id, series_id)
			) {$suffix}",

			// unlocks — per-user chapter access (spec §4.2).
			"CREATE TABLE {$unlocks} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				user_id BIGINT UNSIGNED NOT NULL,
				series_id BIGINT UNSIGNED NOT NULL,
				chapter_id BIGINT UNSIGNED NOT NULL,
				unlock_type VARCHAR(20) NOT NULL DEFAULT 'coin',
				coin_spent INT UNSIGNED NOT NULL DEFAULT 0,
				created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY  (id),
				UNIQUE KEY uq_user_chapter (user_id, chapter_id),
				KEY idx_user_series (user_id, series_id)
			) {$suffix}",

			// coin_ledger — append-only coin balance source of truth (spec §4.2).
			"CREATE TABLE {$ledger} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				user_id BIGINT UNSIGNED NOT NULL,
				delta INT NOT NULL,
				reason VARCHAR(50) NOT NULL,
				order_id BIGINT UNSIGNED NULL,
				chapter_id BIGINT UNSIGNED NULL,
				created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY  (id),
				KEY idx_user_created (user_id, created_at)
			) {$suffix}",

			// jobs — durable queue records for the ingestion runner.
			// Action Scheduler / WP-Cron only act as triggers; job state lives here
			// so the admin job-status UI behaves identically on either backend.
			"CREATE TABLE {$jobs} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				job_type VARCHAR(50) NOT NULL,
				status VARCHAR(20) NOT NULL DEFAULT 'queued',
				payload LONGTEXT NULL,
				result LONGTEXT NULL,
				progress TINYINT UNSIGNED NOT NULL DEFAULT 0,
				attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
				max_attempts TINYINT UNSIGNED NOT NULL DEFAULT 3,
				message TEXT NULL,
				user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				run_after DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
				started_at DATETIME NULL,
				finished_at DATETIME NULL,
				created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
				updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
				PRIMARY KEY  (id),
				KEY idx_status_run (status, run_after),
				KEY idx_type_status (job_type, status)
			) {$suffix}",

			// views — anonymous daily totals behind the "popular" lists.
			"CREATE TABLE {$views} (
				series_id BIGINT UNSIGNED NOT NULL,
				view_day DATE NOT NULL,
				views INT UNSIGNED NOT NULL DEFAULT 0,
				PRIMARY KEY  (series_id, view_day),
				KEY idx_day (view_day)
			) {$suffix}",
		);
	}
}
