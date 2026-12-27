<?php
/**
 * WP-CLI commands (spec §11.5).
 *
 * Registered only when WP_CLI is defined; the web request path never loads
 * this class.
 *
 * @package WP_Mangaverse
 */

namespace WP_Mangaverse\CLI;

use WP_Mangaverse\Integrations\MadaraImporter;
use WP_Mangaverse\Media\IngestionQueue;

defined( 'ABSPATH' ) || exit;

final class Commands {

	public static function register(): void {
		if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! class_exists( '\WP_CLI' ) ) {
			return;
		}

		\WP_CLI::add_command( 'mangaverse', new self() );
	}

	/**
	 * Imports a live Madara / WP-Manga installation.
	 *
	 * @subcommand import-madara
	 *
	 * Reads the `wp-manga` series CPT, the `wp_manga_chapters` table and the
	 * `uploads/wp-manga/data/…` page tree. Idempotent: existing series and
	 * chapters are skipped, so the command can be re-run after a partial import.
	 *
	 * ## OPTIONS
	 *
	 * [--dry-run]
	 * : Report what would be imported without writing anything.
	 *
	 * [--include-drafts]
	 * : Include draft/pending/private/future Madara series.
	 *
	 * [--limit=<number>]
	 * : Maximum number of source series to process. Default: all.
	 *
	 * [--offset=<number>]
	 * : Source series offset. Default: 0.
	 *
	 * [--series-id=<id>]
	 * : Comma-separated source series IDs to import.
	 *
	 * [--status=<status>]
	 * : Force chapter status: draft, scheduled, published or private.
	 *
	 * [--skip-pages]
	 * : Import series/chapter metadata without copying page images.
	 *
	 * [--storage-driver=<id>]
	 * : Store imported pages with a specific driver (local, s3, r2, bunny).
	 *
	 * [--source-table=<table>]
	 * : Override the Madara chapter table name.
	 *
	 * [--strict]
	 * : Exit with status 1 when any series/chapter reports an error.
	 *
	 * ## EXAMPLES
	 *
	 *     wp mangaverse import-madara --dry-run
	 *     wp mangaverse import-madara --limit=10 --include-drafts
	 *     wp mangaverse import-madara --series-id=12,34 --skip-pages
	 *
	 * @param string[]              $args       Positional args.
	 * @param array<string, mixed>  $assoc_args Associative args.
	 */
	public function import_madara( array $args, array $assoc_args ): void {
		unset( $args );

		$status = (string) self::flag( $assoc_args, 'status', '' );

		if ( '' !== $status && ! in_array( $status, array( 'draft', 'scheduled', 'published', 'private' ), true ) ) {
			\WP_CLI::error( __( 'Invalid --status. Use draft, scheduled, published or private.', 'wp-mangaverse' ) );
		}

		$series_ids = self::flag( $assoc_args, 'series-id', '' );
		$series_ids = is_array( $series_ids ) ? $series_ids : explode( ',', (string) $series_ids );
		$series_ids = array_values( array_filter( array_map( 'absint', $series_ids ) ) );

		$options = array(
			'dry_run'        => (bool) self::flag( $assoc_args, 'dry-run', false ),
			'include_drafts' => (bool) self::flag( $assoc_args, 'include-drafts', false ),
			'limit'          => max( 0, (int) self::flag( $assoc_args, 'limit', 0 ) ),
			'offset'         => max( 0, (int) self::flag( $assoc_args, 'offset', 0 ) ),
			'series_ids'     => $series_ids,
			'status'         => $status,
			'skip_pages'     => (bool) self::flag( $assoc_args, 'skip-pages', false ),
			'storage_driver' => (string) self::flag( $assoc_args, 'storage-driver', '' ),
			'source_table'   => (string) self::flag( $assoc_args, 'source-table', '' ),
		);

		$importer = new MadaraImporter( $options );
		$detect   = $importer->detect();

		if ( ! $detect['available'] ) {
			\WP_CLI::error( __( 'No Madara series or wp_manga_chapters table was found.', 'wp-mangaverse' ) );
		}

		if ( $options['dry_run'] ) {
			\WP_CLI::log( __( 'DRY RUN — no database rows, terms or files will be written.', 'wp-mangaverse' ) );
		}

		$report = $importer->run(
			static function ( string $message, string $level = 'info' ): void {
				if ( 'warning' === $level ) {
					\WP_CLI::warning( $message );
					return;
				}

				\WP_CLI::log( $message );
			}
		);

		\WP_CLI::log(
			sprintf(
				/* translators: 1: seen, 2: imported, 3: skipped. */
				__( 'Series: %1$d seen, %2$d imported, %3$d skipped.', 'wp-mangaverse' ),
				$report['series_seen'],
				$report['series_imported'],
				$report['series_skipped']
			)
		);

		\WP_CLI::log(
			sprintf(
				/* translators: 1: seen, 2: imported, 3: skipped. */
				__( 'Chapters: %1$d seen, %2$d imported, %3$d skipped.', 'wp-mangaverse' ),
				$report['chapters_seen'],
				$report['chapters_imported'],
				$report['chapters_skipped']
			)
		);

		\WP_CLI::log(
			sprintf(
				/* translators: 1: imported, 2: skipped. */
				__( 'Pages: %1$d imported, %2$d skipped.', 'wp-mangaverse' ),
				$report['pages_imported'],
				$report['pages_skipped']
			)
		);

		$errors = (array) $report['errors'];

		foreach ( array_slice( $errors, 0, 50 ) as $error ) {
			\WP_CLI::warning( (string) $error );
		}

		if ( count( $errors ) > 50 ) {
			\WP_CLI::warning(
				sprintf(
					/* translators: %d: remaining error count. */
					__( '%d more errors omitted.', 'wp-mangaverse' ),
					count( $errors ) - 50
				)
			);
		}

		if ( $errors && (bool) self::flag( $assoc_args, 'strict', false ) ) {
			\WP_CLI::halt( 1 );
		}

		if ( $options['dry_run'] ) {
			\WP_CLI::success( __( 'Dry run complete. Re-run without --dry-run to import.', 'wp-mangaverse' ) );
			return;
		}

		\WP_CLI::success( __( 'Madara import complete.', 'wp-mangaverse' ) );
	}

	/**
	 * Shows whether a Madara source is detectable.
	 *
	 * @subcommand madara-status
	 *
	 * ## EXAMPLES
	 *
	 *     wp mangaverse madara-status
	 *
	 * @param string[]             $args       Positional args.
	 * @param array<string, mixed> $assoc_args Associative args.
	 */
	public function madara_status( array $args, array $assoc_args ): void {
		unset( $args, $assoc_args );

		$detect = ( new MadaraImporter() )->detect();

		$rows = array(
			array( 'key' => 'available', 'value' => $detect['available'] ? 'yes' : 'no' ),
			array( 'key' => 'source_post_type', 'value' => $detect['post_type'] ),
			array( 'key' => 'chapter_table', 'value' => $detect['table'] ),
			array( 'key' => 'chapter_table_exists', 'value' => $detect['table_exists'] ? 'yes' : 'no' ),
			array( 'key' => 'series_count', 'value' => (string) $detect['series_count'] ),
			array( 'key' => 'chapter_count', 'value' => (string) $detect['chapter_count'] ),
			array( 'key' => 'data_dir', 'value' => $detect['data_dir'] ),
			array( 'key' => 'columns', 'value' => implode( ', ', $detect['columns'] ) ),
		);

		if ( function_exists( '\WP_CLI\Utils\format_items' ) ) {
			\WP_CLI\Utils\format_items( 'table', $rows, array( 'key', 'value' ) );
			return;
		}

		foreach ( $rows as $row ) {
			\WP_CLI::log( $row['key'] . ': ' . $row['value'] );
		}
	}

	/**
	 * Publishes due scheduled chapters.
	 *
	 * @subcommand release-sweep
	 *
	 * The hourly cron event is a safety net; a one-off event is also armed at
	 * the next release timestamp. This command is for manual runs after imports
	 * or when WP-Cron is disabled.
	 *
	 * ## OPTIONS
	 *
	 * [--dry-run]
	 * : List due chapter IDs without publishing.
	 *
	 * [--limit=<number>]
	 * : Rows per batch. Default: 200.
	 *
	 * ## EXAMPLES
	 *
	 *     wp mangaverse release-sweep --dry-run
	 *     wp mangaverse release-sweep --limit=500
	 *
	 * @param string[]             $args       Positional args.
	 * @param array<string, mixed> $assoc_args Associative args.
	 */
	public function release_sweep( array $args, array $assoc_args ): void {
		unset( $args );

		$limit = max( 1, (int) self::flag( $assoc_args, 'limit', 200 ) );
		$dry   = (bool) self::flag( $assoc_args, 'dry-run', false );
		$queue = IngestionQueue::instance();

		$report = $queue->sweep_release( $limit, $dry );

		if ( $report['ids'] ) {
			\WP_CLI::log( 'Chapter IDs: ' . implode( ', ', $report['ids'] ) );
		}

		if ( $dry ) {
			\WP_CLI::success(
				sprintf(
					/* translators: %d: chapter count. */
					__( 'Dry run: %d due chapter(s).', 'wp-mangaverse' ),
					$report['count']
				)
			);
			return;
		}

		\WP_CLI::success(
			sprintf(
				/* translators: %d: chapter count. */
				__( 'Published %d chapter(s).', 'wp-mangaverse' ),
				$report['count']
			)
		);
	}

	/**
	 * @param array<string, mixed> $assoc_args Args.
	 * @param string               $key        Flag name.
	 * @param mixed                $default    Default.
	 *
	 * @return mixed
	 */
	private static function flag( array $assoc_args, string $key, mixed $default = false ): mixed {
		if ( ! array_key_exists( $key, $assoc_args ) ) {
			return $default;
		}

		$value = $assoc_args[ $key ];

		if ( true === $value || false === $value ) {
			return $value;
		}

		if ( is_string( $value ) ) {
			$normalized = strtolower( $value );

			if ( in_array( $normalized, array( '0', 'false', 'no', 'off' ), true ) ) {
				return false;
			}

			if ( in_array( $normalized, array( '1', 'true', 'yes', 'on' ), true ) ) {
				return true;
			}
		}

		return $value;
	}
}
