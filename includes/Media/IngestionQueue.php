<?php
/**
 * Durable ingestion queue + chained job runner (spec §9 Phase 2, §11.2).
 *
 * Job state lives in wp_manga_jobs; Action Scheduler (when available) or
 * WP-Cron act only as triggers. This keeps the admin job-status UI identical
 * on either backend and makes the queue work on installs with no AS at all.
 *
 * Pipeline (ingest_archive):
 *   extract → natural sort → CodecDetector re-check → ImageOptimizer
 *   (WebP/AVIF/original fallback) → measure → StorageDriver::store()
 *   → wp_manga_pages rows → chapter finalize.
 *
 * @package WP_Mangaverse
 */

namespace WP_Mangaverse\Media;

use WP_Mangaverse\Core\Access;
use WP_Mangaverse\Database\Tables;
use WP_Mangaverse\Settings;
use WP_Mangaverse\Storage\Contracts\StorageDriverInterface;
use WP_Mangaverse\Storage\StorageManager;

defined( 'ABSPATH' ) || exit;

final class IngestionQueue {

	public const CRON_HOOK  = 'wp_mangaverse_run_queue';
	public const SWEEP_HOOK = 'wp_mangaverse_release_sweep';
	public const SWEEP_NEXT_HOOK = 'wp_mangaverse_release_sweep_next';

	public const JOB_INGEST_ARCHIVE = 'ingest_archive';
	public const JOB_DELETE_FILES   = 'delete_files';

	private const STATUS_QUEUED    = 'queued';
	private const STATUS_RUNNING   = 'running';
	private const STATUS_DONE      = 'done';
	private const STATUS_FAILED    = 'failed';
	private const STATUS_CANCELLED = 'cancelled';

	private static ?IngestionQueue $instance = null;

	/** @var array<string, callable> */
	private array $handlers = array();

	private bool $registered = false;

	public static function instance(): IngestionQueue {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	private function __construct() {
		$this->handlers = apply_filters(
			'wp_mangaverse_job_handlers',
			array(
				self::JOB_INGEST_ARCHIVE => array( $this, 'handle_ingest_archive' ),
				self::JOB_DELETE_FILES   => array( \WP_Mangaverse\Core\SeriesCleaner::class, 'run_job' ),
			)
		);
	}

	/**
	 * Registers cron hooks and scheduling maintenance. Safe to call twice.
	 */
	public function register(): void {
		if ( $this->registered ) {
			return;
		}

		$this->registered = true;

		add_action( self::CRON_HOOK, array( $this, 'run' ) );
		add_action( self::SWEEP_HOOK, array( $this, 'run_release_sweep' ) );
		add_action( self::SWEEP_NEXT_HOOK, array( $this, 'run_release_sweep' ) );
		add_action( 'init', array( $this, 'ensure_schedules' ), 20 );
	}

	public static function deactivate(): void {
		wp_clear_scheduled_hook( self::CRON_HOOK );
		wp_clear_scheduled_hook( self::SWEEP_HOOK );
		wp_clear_scheduled_hook( self::SWEEP_NEXT_HOOK );

		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::CRON_HOOK, array(), 'wp-mangaverse' );
		}
	}

	public function ensure_schedules(): void {
		if ( ! wp_next_scheduled( self::SWEEP_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', self::SWEEP_HOOK );
		}

		$this->schedule_next_release();

		if ( ! wp_next_scheduled( self::CRON_HOOK ) && $this->runnable_count() > 0 ) {
			$this->schedule_soon( time() + 5 );
		}
	}

	// ---------------------------------------------------------------------
	// Public API (used by the admin bulk-upload screen and WP-CLI).
	// ---------------------------------------------------------------------

	/**
	 * @param string               $type    Registered job type.
	 * @param array<string, mixed> $payload Handler payload.
	 * @param array{delay?:int,max_attempts?:int} $opts Options.
	 *
	 * @return int|\WP_Error Job id.
	 */
	public function enqueue( string $type, array $payload, array $opts = array() ): int|\WP_Error {
		global $wpdb;

		$type = sanitize_key( $type );

		if ( ! isset( $this->handlers[ $type ] ) ) {
			return new \WP_Error( 'mangaverse_job_unknown', __( 'Unknown job type.', 'wp-mangaverse' ) );
		}

		$delay = max( 0, (int) ( $opts['delay'] ?? 0 ) );

		$inserted = $wpdb->insert(
			$this->table(),
			array(
				'job_type'     => $type,
				'status'       => self::STATUS_QUEUED,
				'payload'      => wp_json_encode( $payload ),
				'progress'     => 0,
				'attempts'     => 0,
				'max_attempts' => max( 1, min( 10, (int) ( $opts['max_attempts'] ?? 3 ) ) ),
				'user_id'      => get_current_user_id(),
				'run_after'    => gmdate( 'Y-m-d H:i:s', time() + $delay ),
			),
			array( '%s', '%s', '%s', '%d', '%d', '%d', '%d', '%s' )
		);

		if ( false === $inserted ) {
			return new \WP_Error( 'mangaverse_job_insert', __( 'Could not create the queue job.', 'wp-mangaverse' ) );
		}

		$this->schedule_soon( time() + $delay );

		return (int) $wpdb->insert_id;
	}

	/**
	 * @return object|null
	 */
	public function get_job( int $id ): ?object {
		global $wpdb;

		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$this->table()} WHERE id = %d", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return $row ?: null;
	}

	/**
	 * @param array{status?:string,type?:string,user_id?:int,limit?:int,offset?:int} $args
	 * @return object[]
	 */
	public function get_jobs( array $args = array() ): array {
		global $wpdb;

		$where  = array( '1=1' );
		$params = array();

		if ( ! empty( $args['status'] ) ) {
			$where[]  = 'status = %s';
			$params[] = (string) $args['status'];
		}

		if ( ! empty( $args['type'] ) ) {
			$where[]  = 'job_type = %s';
			$params[] = (string) $args['type'];
		}

		if ( ! empty( $args['user_id'] ) ) {
			$where[]  = 'user_id = %d';
			$params[] = (int) $args['user_id'];
		}

		$limit  = max( 1, min( 200, (int) ( $args['limit'] ?? 25 ) ) );
		$offset = max( 0, (int) ( $args['offset'] ?? 0 ) );

		$sql = "SELECT * FROM {$this->table()} WHERE " . implode( ' AND ', $where ) . ' ORDER BY id DESC LIMIT %d OFFSET %d';
		$args_sql = array_merge( $params, array( $limit, $offset ) );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return $wpdb->get_results( $wpdb->prepare( $sql, $args_sql ) );
	}

	/**
	 * @param int $user_id Count only this user's jobs; 0 counts all.
	 * @return array<string, int>
	 */
	public function count_by_status( int $user_id = 0 ): array {
		global $wpdb;

		$counts = array(
			self::STATUS_QUEUED    => 0,
			self::STATUS_RUNNING   => 0,
			self::STATUS_DONE      => 0,
			self::STATUS_FAILED    => 0,
			self::STATUS_CANCELLED => 0,
		);

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT status, COUNT(*) AS total FROM {$this->table()} WHERE (%d = 0 OR user_id = %d) GROUP BY status", $user_id, $user_id ) );

		foreach ( (array) $rows as $row ) {
			$counts[ (string) $row->status ] = (int) $row->total;
		}

		return $counts;
	}

	/**
	 * Re-queues a failed/cancelled job with a fresh attempt budget.
	 */
	public function retry( int $id ): bool {
		global $wpdb;

		$updated = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$this->table()} SET status = %s, attempts = 0, progress = 0, message = NULL, run_after = UTC_TIMESTAMP(), finished_at = NULL WHERE id = %d AND status IN (%s, %s)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				self::STATUS_QUEUED,
				$id,
				self::STATUS_FAILED,
				self::STATUS_CANCELLED
			)
		);

		if ( $updated ) {
			$this->schedule_soon( time() + 1 );
		}

		return (bool) $updated;
	}

	public function cancel( int $id ): bool {
		global $wpdb;

		$updated = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$this->table()} SET status = %s, finished_at = UTC_TIMESTAMP() WHERE id = %d AND status = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				self::STATUS_CANCELLED,
				$id,
				self::STATUS_QUEUED
			)
		);

		return (bool) $updated;
	}

	// ---------------------------------------------------------------------
	// Runner.
	// ---------------------------------------------------------------------

	/**
	 * Cron callback: claims and processes due jobs within a time budget.
	 */
	public function run(): void {
		global $wpdb;

		$batch     = max( 1, min( 20, (int) Settings::instance()->get( 'queue_batch_size', 5 ) ) );
		$budget    = (float) apply_filters( 'wp_mangaverse_queue_time_budget', 25.0 );
		$deadline  = microtime( true ) + $budget;
		$iterations = 0;

		do {
			$jobs = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT * FROM {$this->table()} WHERE status = %s AND run_after <= UTC_TIMESTAMP() ORDER BY id ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					self::STATUS_QUEUED,
					$batch
				)
			);

			if ( empty( $jobs ) ) {
				break;
			}

			foreach ( $jobs as $job ) {
				$this->process( $job );

				if ( microtime( true ) >= $deadline ) {
					break 2;
				}
			}

			$iterations++;
		} while ( count( $jobs ) === $batch && $iterations < 20 && microtime( true ) < $deadline );

		if ( $this->runnable_count() > 0 ) {
			$this->schedule_soon( time() + 10 );
		}
	}

	private function process( object $job ): void {
		global $wpdb;

		$id = (int) $job->id;

		// Atomic claim — concurrent runners cannot double-process a row.
		$claimed = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$this->table()} SET status = %s, attempts = attempts + 1, started_at = UTC_TIMESTAMP(), message = NULL WHERE id = %d AND status = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				self::STATUS_RUNNING,
				$id,
				self::STATUS_QUEUED
			)
		);

		if ( ! $claimed ) {
			return;
		}

		$row = $this->get_job( $id );

		if ( ! $row ) {
			return;
		}

		$payload = json_decode( (string) $row->payload, true );
		$payload = is_array( $payload ) ? $payload : array();
		$payload['_job_id'] = $id;

		$handler = $this->handlers[ (string) $row->job_type ] ?? null;

		try {
			if ( ! is_callable( $handler ) ) {
				throw new \RuntimeException( __( 'Job handler is not callable.', 'wp-mangaverse' ) );
			}

			$progress = $this->progress_reporter( $id );
			$result   = call_user_func( $handler, $payload, $progress );
		} catch ( \Throwable $e ) {
			$result = new \WP_Error( 'mangaverse_job_exception', $e->getMessage() );
		}

		if ( is_wp_error( $result ) ) {
			$this->record_failure( $row, $result );
			return;
		}

		$wpdb->update(
			$this->table(),
			array(
				'status'      => self::STATUS_DONE,
				'progress'    => 100,
				'result'      => wp_json_encode( $result ),
				'message'     => null,
				'finished_at' => gmdate( 'Y-m-d H:i:s' ),
			),
			array( 'id' => $id ),
			array( '%s', '%d', '%s', '%s', '%s' ),
			array( '%d' )
		);

		do_action( 'wp_mangaverse_job_completed', $id, (string) $row->job_type, $result );
	}

	/**
	 * @param \WP_Error $error Failure cause.
	 */
	private function record_failure( object $row, \WP_Error $error ): void {
		global $wpdb;

		$id       = (int) $row->id;
		$attempts = (int) $row->attempts;
		$max      = max( 1, (int) $row->max_attempts );
		$message  = $this->limit_text( $error->get_error_message() );

		if ( $attempts < $max ) {
			$delay    = min( HOUR_IN_SECONDS, 60 * ( 2 ** max( 0, $attempts - 1 ) ) );
			$run_at   = time() + $delay;

			$wpdb->update(
				$this->table(),
				array(
					'status'    => self::STATUS_QUEUED,
					'run_after' => gmdate( 'Y-m-d H:i:s', $run_at ),
					'message'   => $message,
				),
				array( 'id' => $id ),
				array( '%s', '%s', '%s' ),
				array( '%d' )
			);

			$this->schedule_soon( $run_at );

			do_action( 'wp_mangaverse_job_retry', $id, (string) $row->job_type, $message, $attempts );
			return;
		}

		$wpdb->update(
			$this->table(),
			array(
				'status'      => self::STATUS_FAILED,
				'message'     => $message,
				'finished_at' => gmdate( 'Y-m-d H:i:s' ),
			),
			array( 'id' => $id ),
			array( '%s', '%s', '%s' ),
			array( '%d' )
		);

		do_action( 'wp_mangaverse_job_failed', $id, (string) $row->job_type, $message );
	}

	/**
	 * @return callable(int, string=):void
	 */
	private function progress_reporter( int $id ): callable {
		global $wpdb;

		$lastPercent = -1;
		$lastWrite   = 0.0;

		return function ( int $percent, string $message = '' ) use ( $id, &$lastPercent, &$lastWrite, $wpdb ): void {
			$percent = max( 0, min( 100, $percent ) );
			$now     = microtime( true );

			if ( 100 !== $percent && $percent - $lastPercent < 2 && ( $now - $lastWrite ) < 1.0 ) {
				return;
			}

			$lastPercent = $percent;
			$lastWrite   = $now;

			$wpdb->update(
				$this->table(),
				array(
					'progress' => $percent,
					'message'  => '' !== $message ? $this->limit_text( $message ) : null,
				),
				array( 'id' => $id ),
				array( '%d', '%s' ),
				array( '%d' )
			);
		};
	}

	// ---------------------------------------------------------------------
	// Handler: ingest_archive.
	// ---------------------------------------------------------------------

	/**
	 * @param array<string, mixed> $payload Payload.
	 * @param callable             $progress Progress reporter.
	 *
	 * @return array<string, mixed>|\WP_Error
	 */
	public function handle_ingest_archive( array $payload, callable $progress ): array|\WP_Error {
		global $wpdb;

		$series_id      = (int) ( $payload['series_id'] ?? 0 );
		$chapter_number = (string) ( $payload['chapter_number'] ?? '' );
		$archive        = (string) ( $payload['archive_path'] ?? '' );
		$status         = (string) ( $payload['status'] ?? 'draft' );

		if ( ! in_array( $status, array( 'draft', 'scheduled', 'published', 'private' ), true ) ) {
			return new \WP_Error( 'mangaverse_chapter_status', __( 'Invalid chapter status.', 'wp-mangaverse' ) );
		}

		$series = get_post( $series_id );

		if ( ! $series || 'manga_series' !== $series->post_type || in_array( $series->post_status, array( 'trash', 'auto-draft' ), true ) ) {
			return new \WP_Error( 'mangaverse_series_missing', __( 'Target series does not exist.', 'wp-mangaverse' ) );
		}

		if ( ! is_numeric( $chapter_number ) ) {
			return new \WP_Error( 'mangaverse_chapter_number', __( 'Chapter number must be numeric.', 'wp-mangaverse' ) );
		}

		$chapter_value = (float) $chapter_number;

		if ( $chapter_value <= 0 || $chapter_value > 9999.99 ) {
			return new \WP_Error( 'mangaverse_chapter_number', __( 'Chapter number is out of range (0.01–9999.99).', 'wp-mangaverse' ) );
		}

		$chapter_number = number_format( $chapter_value, 2, '.', '' );

		if ( '' === $archive || ! is_file( $archive ) ) {
			return new \WP_Error( 'mangaverse_archive_missing', __( 'Archive file no longer exists.', 'wp-mangaverse' ) );
		}

		$release_utc = null;

		if ( ! empty( $payload['release_date'] ) ) {
			$release_utc = $this->to_utc( (string) $payload['release_date'] );

			if ( null === $release_utc ) {
				return new \WP_Error( 'mangaverse_release_date', __( 'Release date could not be parsed.', 'wp-mangaverse' ) );
			}
		}

		if ( 'scheduled' === $status && null === $release_utc ) {
			return new \WP_Error( 'mangaverse_release_date', __( 'Scheduled chapters require a release date.', 'wp-mangaverse' ) );
		}

		$table_chapters = Tables::name( Tables::CHAPTERS );
		$table_pages    = Tables::name( Tables::PAGES );

		$existing = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id FROM {$table_chapters} WHERE series_id = %d AND chapter_number = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$series_id,
				$chapter_number
			)
		);

		if ( $existing ) {
			return new \WP_Error(
				'mangaverse_chapter_exists',
				sprintf(
					/* translators: 1: chapter number, 2: chapter row id. */
					__( 'Chapter %1$s already exists for this series (chapter ID %2$d).', 'wp-mangaverse' ),
					$chapter_number,
					(int) $existing->id
				)
			);
		}

		$manager = StorageManager::instance();
		$driver  = ! empty( $payload['storage_driver'] )
			? $manager->for_chapter_driver( (string) $payload['storage_driver'] )
			: $manager->current();

		$tmp_dir = $this->tmp_dir( (int) ( $payload['_job_id'] ?? 0 ) );

		$extractor = new ArchiveExtractor();
		$progress( 3, __( 'Extracting archive…', 'wp-mangaverse' ) );

		$extracted = $extractor->extract( $archive, $tmp_dir );

		if ( is_wp_error( $extracted ) ) {
			$extractor->delete_dir( $tmp_dir );
			return $extracted;
		}

		$files = $extracted['files'];

		if ( empty( $files ) ) {
			$extractor->delete_dir( $tmp_dir );
			return new \WP_Error( 'mangaverse_archive_empty', __( 'Archive contains no supported images.', 'wp-mangaverse' ) );
		}

		$progress( 15, sprintf( /* translators: %d: image count. */ __( 'Extracted %d image(s); processing…', 'wp-mangaverse' ), count( $files ) ) );

		$slug = $this->unique_slug( $series_id, 'chapter-' . str_replace( '.', '-', $chapter_number ) );

		$inserted = $wpdb->insert(
			$table_chapters,
			array(
				'series_id'      => $series_id,
				'volume_number'  => number_format( (float) ( $payload['volume_number'] ?? 1 ), 2, '.', '' ),
				'chapter_number' => $chapter_number,
				'title'          => isset( $payload['title'] ) && '' !== (string) $payload['title'] ? sanitize_text_field( (string) $payload['title'] ) : null,
				'slug'           => $slug,
				'status'         => 'draft',
				'storage_driver' => $driver->id(),
				'page_count'     => 0,
				'is_locked'      => ! empty( $payload['is_locked'] ) ? 1 : 0,
				'coin_price'     => max( 0, (int) ( $payload['coin_price'] ?? 0 ) ),
				'view_count'     => 0,
				'release_date'   => null,
			),
			array( '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%d', '%d', '%s' )
		);

		if ( false === $inserted ) {
			$extractor->delete_dir( $tmp_dir );
			return new \WP_Error( 'mangaverse_chapter_insert', __( 'Could not create the chapter row.', 'wp-mangaverse' ) );
		}

		$chapter_id  = (int) $wpdb->insert_id;
		$object_keys = array();
		$folder      = Access::folder( $series_id, $chapter_id );
		$page_index  = 0;
		$skipped     = (int) $extracted['skipped'];
		$detector    = new CodecDetector();
		$optimizer   = new ImageOptimizer();
		$total       = count( $files );

		foreach ( $files as $position => $file ) {
			$source = $file['path'];

			if ( null === $detector->detect( $source ) ) {
				$skipped++;
				@unlink( $source ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
				continue;
			}

			$working = $tmp_dir . '/work-' . $position;

			$optimized_pages = $optimizer->optimize_pages( $source, $working );

			@unlink( $source ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink

			if ( is_wp_error( $optimized_pages ) ) {
				$skipped++;
				continue;
			}

			// A long strip yields several pages.
			foreach ( $optimized_pages as $optimized ) {
				$page_index++;

				$extension  = (string) ( $detector->extension( $optimized['format'] ) ?: 'bin' );
				$object_key = sprintf( '%s/%03d.%s', $folder, $page_index, $extension );

				if ( ! $driver->store( $object_key, $optimized['path'], $optimized['mime'] ) ) {
					@unlink( $optimized['path'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
					$this->rollback( $chapter_id, $object_keys, $driver, $extractor, $tmp_dir );
					return new \WP_Error( 'mangaverse_store_failed', __( 'Storage driver rejected a page upload.', 'wp-mangaverse' ) );
				}

				@unlink( $optimized['path'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink

				$page_inserted = $wpdb->insert(
					$table_pages,
					array(
						'chapter_id' => $chapter_id,
						'page_index' => $page_index,
						'object_key' => $object_key,
						'mime_type'  => (string) $optimized['mime'],
						'width'      => (int) $optimized['width'],
						'height'     => (int) $optimized['height'],
					),
					array( '%d', '%d', '%s', '%s', '%d', '%d' )
				);

				if ( false === $page_inserted ) {
					$this->rollback( $chapter_id, $object_keys, $driver, $extractor, $tmp_dir );
					return new \WP_Error( 'mangaverse_page_insert', __( 'Could not record a page row.', 'wp-mangaverse' ) );
				}

				$object_keys[] = $object_key;
			}

			$progress( 15 + (int) floor( 80 * ( $position + 1 ) / $total ), sprintf( /* translators: 1: processed images, 2: total images. */ __( 'Processed image %1$d of %2$d…', 'wp-mangaverse' ), $position + 1, $total ) );
		}

		$extractor->delete_dir( $tmp_dir );

		if ( 0 === $page_index ) {
			$this->rollback( $chapter_id, $object_keys, $driver, $extractor, $tmp_dir );
			return new \WP_Error( 'mangaverse_archive_empty', __( 'No image in the archive could be processed.', 'wp-mangaverse' ) );
		}

		$final_status = $status;

		if ( 'published' === $final_status && null === $release_utc ) {
			$release_utc = gmdate( 'Y-m-d H:i:s' );
		}

		$wpdb->update(
			$table_chapters,
			array(
				'page_count'   => $page_index,
				'status'       => $final_status,
				'release_date' => $release_utc,
			),
			array( 'id' => $chapter_id ),
			array( '%d', '%s', '%s' ),
			array( '%d' )
		);

		$progress( 100, __( 'Chapter ingested.', 'wp-mangaverse' ) );

		if ( 'scheduled' === $final_status ) {
			$this->schedule_next_release();
		}

		if ( 'published' === $final_status ) {
			do_action( 'mangaverse_chapter_published', $chapter_id );
		}

		if ( ! empty( $payload['delete_archive'] ) ) {
			@unlink( $archive ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
		}

		return array(
			'chapter_id'     => $chapter_id,
			'series_id'      => $series_id,
			'chapter_number' => $chapter_number,
			'pages'          => $page_index,
			'skipped'        => $skipped,
			'storage_driver' => $driver->id(),
		);
	}

	/**
	 * Best-effort compensation: DB rows, stored objects, temp files.
	 *
	 * @param string[] $object_keys Keys written by this job.
	 */
	private function rollback( int $chapter_id, array $object_keys, StorageDriverInterface $driver, ArchiveExtractor $extractor, string $tmp_dir ): void {
		global $wpdb;

		$wpdb->delete( Tables::name( Tables::PAGES ), array( 'chapter_id' => $chapter_id ), array( '%d' ) );
		$wpdb->delete( Tables::name( Tables::CHAPTERS ), array( 'id' => $chapter_id ), array( '%d' ) );

		foreach ( $object_keys as $key ) {
			try {
				$driver->delete( $key );
			} catch ( \Throwable $e ) {
				// Best-effort; orphaned objects can be swept later.
			}
		}

		$extractor->delete_dir( $tmp_dir );
	}

	// ---------------------------------------------------------------------
	// Release sweep (spec §4.2, §9 Phase 2).
	// ---------------------------------------------------------------------

	public function run_release_sweep(): void {
		$this->sweep_release();
	}

	/**
	 * Publishes every due scheduled chapter in time-budgeted batches.
	 *
	 * The hourly WP-Cron event is only a safety net; schedule_next_release()
	 * also arms a one-off event at the next release timestamp.
	 *
	 * @param int  $limit   Rows per batch.
	 * @param bool $dry_run Report only — no writes or hooks.
	 *
	 * @return array{ids:int[],count:int,dry_run:bool}
	 */
	public function sweep_release( int $limit = 200, bool $dry_run = false ): array {
		global $wpdb;

		$table  = Tables::name( Tables::CHAPTERS );
		$limit  = max( 1, min( 1000, (int) apply_filters( 'wp_mangaverse_release_sweep_limit', $limit ) ) );
		$budget = max( 1.0, (float) apply_filters( 'wp_mangaverse_release_sweep_time_budget', 20.0 ) );
		$until  = microtime( true ) + $budget;
		$ids    = array();
		$batch  = 0;

		do {
			$due = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT id FROM {$table} WHERE status = %s AND release_date IS NOT NULL AND release_date <= UTC_TIMESTAMP() ORDER BY release_date ASC, id ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					'scheduled',
					$limit
				)
			);

			if ( empty( $due ) ) {
				break;
			}

			foreach ( $due as $id ) {
				$id = (int) $id;

				if ( $dry_run ) {
					$ids[] = $id;
					continue;
				}

				$updated = $wpdb->query(
					$wpdb->prepare(
						"UPDATE {$table} SET status = %s WHERE id = %d AND status = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
						'published',
						$id,
						'scheduled'
					)
				);

				if ( $updated ) {
					$ids[] = $id;
					do_action( 'mangaverse_chapter_published', $id );
				}
			}

			$batch++;

			if ( $dry_run || microtime( true ) >= $until || count( $due ) < $limit ) {
				break;
			}
		} while ( $batch < 100 );

		if ( ! $dry_run ) {
			$this->schedule_next_release();
		}

		do_action( 'wp_mangaverse_release_sweep_completed', $ids, $dry_run );

		return array(
			'ids'     => $ids,
			'count'   => count( $ids ),
			'dry_run' => $dry_run,
		);
	}

	/**
	 * Arms a one-off sweep at the next scheduled release, replacing stale events.
	 */
	public function schedule_next_release(): void {
		$timestamp = $this->next_release_timestamp();
		$event     = function_exists( 'wp_get_scheduled_event' ) ? wp_get_scheduled_event( self::SWEEP_NEXT_HOOK ) : false;

		if ( null === $timestamp ) {
			if ( $event ) {
				wp_clear_scheduled_hook( self::SWEEP_NEXT_HOOK );
			}

			return;
		}

		$target  = max( time() + 1, $timestamp + 1 );
		$running = doing_action( self::SWEEP_NEXT_HOOK );

		if ( $event && ! $running ) {
			$existing = (int) $event->timestamp;

			// Keep a due/past event (cron will pick it up) or an event already
			// within a minute of the desired time.
			if ( $existing <= time() || abs( $existing - $target ) <= 60 ) {
				return;
			}

			wp_clear_scheduled_hook( self::SWEEP_NEXT_HOOK );
		}

		wp_schedule_single_event( $target, self::SWEEP_NEXT_HOOK );
	}

	private function next_release_timestamp(): ?int {
		global $wpdb;

		$table = Tables::name( Tables::CHAPTERS );
		$value = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT MIN(release_date) FROM {$table} WHERE status = %s AND release_date IS NOT NULL", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				'scheduled'
			)
		);

		if ( ! $value ) {
			return null;
		}

		try {
			return ( new \DateTimeImmutable( (string) $value, new \DateTimeZone( 'UTC' ) ) )->getTimestamp();
		} catch ( \Throwable $e ) {
			return null;
		}
	}

	// ---------------------------------------------------------------------
	// Helpers.
	// ---------------------------------------------------------------------

	private function table(): string {
		global $wpdb;

		return Tables::name( Tables::JOBS );
	}

	private function schedule_soon( int $timestamp ): void {
		$timestamp = max( time(), $timestamp );

		$backend = (string) Settings::instance()->get( 'queue_backend', 'auto' );

		if ( 'cron' !== $backend && function_exists( 'as_schedule_single_action' )
			&& did_action( 'action_scheduler_init' ) ) {
			try {
				if ( function_exists( 'as_has_scheduled_action' ) && as_has_scheduled_action( self::CRON_HOOK, array(), 'wp-mangaverse' ) ) {
					return;
				}
				$action_id = as_schedule_single_action( $timestamp, self::CRON_HOOK, array(), 'wp-mangaverse' );
				if ( $action_id > 0 ) {
					return;
				}
			} catch ( \Throwable $error ) {
				// The durable job remains queued; WP-Cron can still trigger it.
				do_action( 'wp_mangaverse_scheduler_error', $error );
			}
		}

		if ( wp_next_scheduled( self::CRON_HOOK ) ) {
			return;
		}

		wp_schedule_single_event( $timestamp, self::CRON_HOOK );
	}

	private function runnable_count(): int {
		global $wpdb;

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$this->table()} WHERE status = %s AND run_after <= UTC_TIMESTAMP()", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				self::STATUS_QUEUED
			)
		);
	}

	private function tmp_dir( int $job_id ): string {
		$upload = wp_upload_dir();
		$dir    = trailingslashit( $upload['basedir'] ) . 'manga-tmp/job-' . $job_id;

		return wp_normalize_path( $dir );
	}

	private function unique_slug( int $series_id, string $base ): string {
		global $wpdb;

		$table = Tables::name( Tables::CHAPTERS );
		$slug  = sanitize_title( $base ) ?: 'chapter';
		$try   = $slug;

		for ( $i = 2; $i <= 100; $i++ ) {
			$exists = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT id FROM {$table} WHERE series_id = %d AND slug = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$series_id,
					$try
				)
			);

			if ( ! $exists ) {
				return $try;
			}

			$try = $slug . '-' . $i;
		}

		return $slug . '-' . wp_generate_password( 6, false );
	}

	/**
	 * Converts a site-local datetime string to UTC (DATETIME), or null.
	 */
	private function to_utc( string $value ): ?string {
		$value = trim( $value );

		if ( '' === $value ) {
			return null;
		}

		try {
			$date = new \DateTimeImmutable( $value, wp_timezone() );
			return $date->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
		} catch ( \Throwable $e ) {
			return null;
		}
	}

	private function limit_text( string $text ): string {
		return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, 1000 ) : substr( $text, 0, 1000 );
	}
}
