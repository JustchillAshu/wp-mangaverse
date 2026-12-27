<?php
/**
 * Madara / WP-Manga live-site importer (spec §11.5).
 *
 * Reads Madara's `wp-manga` series CPT, its `wp_manga_chapters` table and the
 * on-disk `uploads/wp-manga/data/…` page tree, then writes native Mangaverse
 * series/chapters/pages through the active storage driver.
 *
 * The importer is idempotent:
 *   - series are matched by `_mangaverse_madara_series_id` post meta;
 *   - chapters are matched by (series_id, chapter_number) and source chapter id;
 *   - existing rows are skipped, never overwritten.
 *
 * @package WP_Mangaverse
 */

namespace WP_Mangaverse\Integrations;

use WP_Mangaverse\Core\PostTypes;
use WP_Mangaverse\Core\Taxonomies;
use WP_Mangaverse\Database\Tables;
use WP_Mangaverse\Media\CodecDetector;
use WP_Mangaverse\Storage\Contracts\StorageDriverInterface;
use WP_Mangaverse\Storage\StorageManager;

defined( 'ABSPATH' ) || exit;

final class MadaraImporter {

	public const META_SERIES_ID = '_mangaverse_madara_series_id';

	public const DEFAULT_POST_TYPE = 'wp-manga';

	private const SOURCE_TAXONOMIES = array(
		Taxonomies::GENRE  => array( 'wp-manga-genre', 'manga-genre', 'wp_manga_genre' ),
		Taxonomies::TAG    => array( 'wp-manga-tag', 'manga-tag', 'wp_manga_tag' ),
		Taxonomies::AUTHOR => array( 'wp-manga-author', 'manga-author', 'wp_manga_author' ),
		Taxonomies::ARTIST => array( 'wp-manga-artist', 'manga-artist', 'wp_manga_artist' ),
		Taxonomies::STATUS => array( 'wp-manga-status', 'manga-status', 'wp_manga_status' ),
		Taxonomies::TYPE   => array( 'wp-manga-type', 'manga-type', 'wp_manga_type' ),
	);

	private const META_TERM_FALLBACK = array(
		Taxonomies::GENRE  => array( '_wp_manga_genre', '_wp_manga_genres' ),
		Taxonomies::TAG    => array( '_wp_manga_tags', '_wp_manga_tag' ),
		Taxonomies::AUTHOR => array( '_wp_manga_author' ),
		Taxonomies::ARTIST => array( '_wp_manga_artist' ),
		Taxonomies::STATUS => array( '_wp_manga_status' ),
		Taxonomies::TYPE   => array( '_wp_manga_type' ),
	);

	/** @var array<string, mixed> */
	private array $options;

	/** @var callable|null */
	private $logger = null;

	/**
	 * @param array<string, mixed> $options Importer options (see run()).
	 */
	public function __construct( array $options = array() ) {
		$this->options = $options;
	}

	/**
	 * Detects whether a Madara install is present and readable.
	 *
	 * @return array{
	 *   available:bool,post_type:string,table:string,table_exists:bool,
	 *   columns:string[],series_count:int,chapter_count:int,data_dir:string
	 * }
	 */
	public function detect(): array {
		global $wpdb;

		$post_type = (string) apply_filters( 'wp_mangaverse_madara_post_type', self::DEFAULT_POST_TYPE );
		$table     = $this->source_table();
		$exists    = $this->table_exists( $table );
		$columns   = $exists ? array_map( 'strval', (array) $wpdb->get_col( 'DESCRIBE `' . $table . '`' ) ) : array();

		$series_count = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = %s AND post_status NOT IN ('trash','auto-draft','inherit')", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$post_type
			)
		);

		$chapter_count = 0;

		if ( $exists ) {
			$chapter_count = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM `' . $table . '`' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		}

		return array(
			'available'     => $exists || $series_count > 0,
			'post_type'     => $post_type,
			'table'         => $table,
			'table_exists'  => $exists,
			'columns'       => $columns,
			'series_count'  => $series_count,
			'chapter_count' => $chapter_count,
			'data_dir'      => $this->data_dir(),
		);
	}

	/**
	 * Runs the import.
	 *
	 * Supported options:
	 *   dry_run (bool), limit (int), offset (int), series_ids (int[]),
	 *   include_drafts (bool), status (string), skip_pages (bool),
	 *   storage_driver (string), source_table (string).
	 *
	 * @param callable|null $logger function(string $message, string $level = 'info'): void
	 *
	 * @return array<string, mixed>
	 */
	public function run( ?callable $logger = null ): array {
		global $wpdb;

		$this->logger = $logger;

		$report = array(
			'series_seen'      => 0,
			'series_imported'  => 0,
			'series_skipped'   => 0,
			'chapters_seen'    => 0,
			'chapters_imported' => 0,
			'chapters_skipped' => 0,
			'pages_imported'   => 0,
			'pages_skipped'    => 0,
			'errors'           => array(),
		);

		$detect = $this->detect();

		if ( ! $detect['available'] ) {
			$report['errors'][] = __( 'No Madara series or chapter table was detected.', 'wp-mangaverse' );
			return $report;
		}

		$this->log(
			sprintf(
				/* translators: 1: series count, 2: chapter count, 3: table name. */
				__( 'Detected %1$d Madara series and %2$d chapter rows in %3$s.', 'wp-mangaverse' ),
				$detect['series_count'],
				$detect['chapter_count'],
				$detect['table']
			)
		);

		$series_rows = $this->source_series();

		foreach ( $series_rows as $source ) {
			$report['series_seen']++;

			$source_id = (int) $source->ID;

			try {
				$series_result = $this->import_series( $source );

				if ( $series_result['created'] ) {
					$report['series_imported']++;
				} else {
					$report['series_skipped']++;
				}

				$chapter_report = $this->import_chapters( $source, $series_result['id'] );

				foreach ( array( 'chapters_seen', 'chapters_imported', 'chapters_skipped', 'pages_imported', 'pages_skipped' ) as $key ) {
					$report[ $key ] += (int) $chapter_report[ $key ];
				}

				$report['errors'] = array_merge( $report['errors'], $chapter_report['errors'] );
			} catch ( \Throwable $e ) {
				$report['errors'][] = sprintf(
					/* translators: 1: source series id, 2: error message. */
					__( 'Series %1$d failed: %2$s', 'wp-mangaverse' ),
					$source_id,
					$e->getMessage()
				);
			}
		}

		return $report;
	}

	/**
	 * @return object[]
	 */
	private function source_series(): array {
		global $wpdb;

		$post_type = (string) apply_filters( 'wp_mangaverse_madara_post_type', self::DEFAULT_POST_TYPE );
		$statuses  = $this->option( 'include_drafts', false )
			? array( 'publish', 'draft', 'pending', 'private', 'future' )
			: array( 'publish' );

		$where  = array( 'post_type = %s' );
		$params = array( $post_type );

		$placeholders = implode( ',', array_fill( 0, count( $statuses ), '%s' ) );
		$where[]      = "post_status IN ({$placeholders})";
		$params       = array_merge( $params, $statuses );

		$series_ids = array_values( array_filter( array_map( 'absint', (array) $this->option( 'series_ids', array() ) ) ) );

		if ( $series_ids ) {
			$where[]  = 'ID IN (' . implode( ',', array_fill( 0, count( $series_ids ), '%d' ) ) . ')';
			$params   = array_merge( $params, $series_ids );
		}

		$limit  = max( 0, (int) $this->option( 'limit', 0 ) );
		$offset = max( 0, (int) $this->option( 'offset', 0 ) );

		$sql = "SELECT ID, post_title, post_name, post_content, post_excerpt, post_date, post_status
			FROM {$wpdb->posts}
			WHERE " . implode( ' AND ', $where ) . '
			ORDER BY ID ASC';

		if ( $limit > 0 ) {
			$sql     .= ' LIMIT %d OFFSET %d';
			$params[] = $limit;
			$params[] = $offset;
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return (array) $wpdb->get_results( $wpdb->prepare( $sql, $params ) );
	}

	/**
	 * @return array{id:int,created:bool}
	 */
	private function import_series( object $source ): array {
		$source_id = (int) $source->ID;
		$existing  = $this->find_target_series( $source_id );
		$dry_run   = (bool) $this->option( 'dry_run', false );

		if ( $existing ) {
			$this->log(
				sprintf(
					/* translators: 1: source id, 2: target id. */
					__( 'Series %1$d already imported as %2$d; importing missing chapters.', 'wp-mangaverse' ),
					$source_id,
					$existing
				)
			);

			if ( ! $dry_run ) {
				$this->apply_series_meta( $existing, $source );
			}

			return array(
				'id'      => $existing,
				'created' => false,
			);
		}

		$this->log(
			sprintf(
				/* translators: 1: source id, 2: series title. */
				__( 'Importing series %1$d: %2$s', 'wp-mangaverse' ),
				$source_id,
				(string) $source->post_title
			)
		);

		if ( $dry_run ) {
			return array(
				'id'      => 0,
				'created' => true,
			);
		}

		$status = 'publish' === $source->post_status ? 'publish' : 'draft';

		$target_id = wp_insert_post(
			array(
				'post_type'    => PostTypes::POST_TYPE,
				'post_status'  => $status,
				'post_title'   => (string) $source->post_title,
				'post_name'    => (string) $source->post_name,
				'post_content' => (string) $source->post_content,
				'post_excerpt' => (string) $source->post_excerpt,
				'post_date'    => (string) $source->post_date,
			),
			true
		);

		if ( is_wp_error( $target_id ) ) {
			throw new \RuntimeException( $target_id->get_error_message() );
		}

		$target_id = (int) $target_id;

		update_post_meta( $target_id, self::META_SERIES_ID, $source_id );
		update_post_meta( $target_id, '_mangaverse_madara_imported_at', gmdate( 'Y-m-d H:i:s' ) );

		$this->apply_series_meta( $target_id, $source );

		do_action( 'wp_mangaverse_madara_series_imported', $target_id, $source_id, $source );

		return array(
			'id'      => $target_id,
			'created' => true,
		);
	}

	private function apply_series_meta( int $target_id, object $source ): void {
		$source_id = (int) $source->ID;

		$thumbnail = (int) get_post_meta( $source_id, '_thumbnail_id', true );

		if ( $thumbnail > 0 && get_post( $thumbnail ) && ! has_post_thumbnail( $target_id ) ) {
			set_post_thumbnail( $target_id, $thumbnail );
		}

		foreach ( array( '_wp_manga_views', '_wp_manga_rating', '_wp_manga_release', '_wp_manga_author', '_wp_manga_artist', '_wp_manga_status', '_wp_manga_type' ) as $meta_key ) {
			$value = get_post_meta( $source_id, $meta_key, true );

			if ( '' !== $value && null !== $value ) {
				update_post_meta( $target_id, '_mangaverse_madara_' . substr( $meta_key, 10 ), $value );
			}
		}

		$this->apply_terms( $target_id, $source_id );
	}

	private function apply_terms( int $target_id, int $source_id ): void {
		foreach ( self::SOURCE_TAXONOMIES as $target_tax => $source_taxes ) {
			$names = array();

			foreach ( $source_taxes as $source_tax ) {
				$names = array_merge( $names, $this->source_term_names( $source_id, $source_tax ) );
			}

			if ( ! $names ) {
				foreach ( self::META_TERM_FALLBACK[ $target_tax ] as $meta_key ) {
					$value = get_post_meta( $source_id, $meta_key, true );

					if ( is_array( $value ) ) {
						$value = implode( ',', $value );
					}

					if ( is_string( $value ) && '' !== trim( $value ) ) {
						$names = array_merge( $names, array_map( 'trim', explode( ',', $value ) ) );
					}
				}
			}

			$names = array_values( array_unique( array_filter( array_map( array( $this, 'normalize_term' ), $names, array_fill( 0, count( $names ), $target_tax ) ) ) ) );

			if ( $names ) {
				$result = wp_set_object_terms( $target_id, $names, $target_tax, false );

				if ( is_wp_error( $result ) ) {
					$this->log(
						sprintf(
							/* translators: 1: taxonomy, 2: error message. */
							__( 'Could not assign %1$s terms: %2$s', 'wp-mangaverse' ),
							$target_tax,
							$result->get_error_message()
						),
						'warning'
					);
				}
			}
		}
	}

	/**
	 * Reads source terms directly from the term tables. Madara may be
	 * deactivated during migration, so its taxonomies are not registered and
	 * get_the_terms() would return invalid_taxonomy.
	 *
	 * @return string[]
	 */
	private function source_term_names( int $object_id, string $taxonomy ): array {
		global $wpdb;

		$names = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT t.name FROM {$wpdb->terms} t
				INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id
				INNER JOIN {$wpdb->term_relationships} tr ON tr.term_taxonomy_id = tt.term_taxonomy_id
				WHERE tr.object_id = %d AND tt.taxonomy = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$object_id,
				$taxonomy
			)
		);

		return array_map( 'strval', (array) $names );
	}

	private function normalize_term( string $name, string $target_tax ): string {
		$name = trim( wp_strip_all_tags( $name ) );

		if ( '' === $name ) {
			return '';
		}

		$key = strtolower( preg_replace( '/[^a-z0-9]+/i', ' ', $name ) ?? $name );

		if ( Taxonomies::STATUS === $target_tax ) {
			$map = array(
				'on going' => 'Ongoing',
				'ongoing'  => 'Ongoing',
				'completed' => 'Completed',
				'complete' => 'Completed',
				'hiatus'   => 'Hiatus',
				'dropped'  => 'Dropped',
				'cancelled' => 'Dropped',
				'canceled' => 'Dropped',
			);

			return $map[ $key ] ?? $name;
		}

		if ( Taxonomies::TYPE === $target_tax ) {
			$map = array(
				'manga'    => 'Manga',
				'manhwa'   => 'Manhwa',
				'manhua'   => 'Manhua',
				'webcomic' => 'Webcomic',
				'webtoon'  => 'Webcomic',
			);

			return $map[ $key ] ?? $name;
		}

		return $name;
	}

	/**
	 * @return array<string, mixed>
	 */
	private function import_chapters( object $source, int $target_series_id ): array {
		global $wpdb;

		$report = array(
			'chapters_seen'     => 0,
			'chapters_imported' => 0,
			'chapters_skipped'  => 0,
			'pages_imported'    => 0,
			'pages_skipped'     => 0,
			'errors'            => array(),
		);

		$detect = $this->detect();

		if ( ! $detect['table_exists'] ) {
			return $report;
		}

		$columns = array_map( 'strtolower', $detect['columns'] );

		if ( ! in_array( 'manga_id', $columns, true ) || ( ! in_array( 'chapter_id', $columns, true ) && ! in_array( 'chapter_slug', $columns, true ) ) ) {
			$report['errors'][] = __( 'The detected wp_manga_chapters table does not have a Madara schema.', 'wp-mangaverse' );
			return $report;
		}

		if ( in_array( 'chapter_index', $columns, true ) ) {
			$order = 'chapter_index ASC';

			if ( in_array( 'chapter_id', $columns, true ) ) {
				$order .= ', chapter_id ASC';
			}
		} elseif ( in_array( 'chapter_id', $columns, true ) ) {
			$order = 'chapter_id ASC';
		} else {
			$order = 'chapter_slug ASC';
		}

		$table = $this->source_table();
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM `{$table}` WHERE manga_id = %d ORDER BY {$order}", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				(int) $source->ID
			)
		);

		$dry_run = (bool) $this->option( 'dry_run', false );

		foreach ( (array) $rows as $row ) {
			$report['chapters_seen']++;

			$chapter_number = $this->chapter_number( $row );

			if ( null === $chapter_number ) {
				$report['chapters_skipped']++;
				$report['errors'][] = sprintf(
					/* translators: 1: source series id, 2: chapter name. */
					__( 'Series %1$d: could not determine a chapter number for "%2$s".', 'wp-mangaverse' ),
					(int) $source->ID,
					(string) ( $row->chapter_name ?? '' )
				);
				continue;
			}

			$source_chapter_id = (int) ( $row->chapter_id ?? 0 );

			if ( $this->chapter_exists( $target_series_id, $chapter_number ) ) {
				$report['chapters_skipped']++;
				continue;
			}

			if ( $dry_run ) {
				$report['chapters_imported']++;
				continue;
			}

			try {
				$result = $this->import_chapter( $source, $target_series_id, $row, $chapter_number );

				if ( is_wp_error( $result ) ) {
					$report['chapters_skipped']++;
					$report['errors'][] = sprintf(
						/* translators: 1: source series id, 2: chapter number, 3: error. */
						__( 'Series %1$d chapter %2$s failed: %3$s', 'wp-mangaverse' ),
						(int) $source->ID,
						$chapter_number,
						$result->get_error_message()
					);
					continue;
				}

				$report['chapters_imported']++;
				$report['pages_imported']  += (int) $result['pages'];
				$report['pages_skipped']   += (int) $result['skipped'];
			} catch ( \Throwable $e ) {
				$report['chapters_skipped']++;
				$report['errors'][] = sprintf(
					/* translators: 1: source series id, 2: chapter number, 3: error. */
					__( 'Series %1$d chapter %2$s failed: %3$s', 'wp-mangaverse' ),
					(int) $source->ID,
					$chapter_number,
					$e->getMessage()
				);
			}
		}

		return $report;
	}

	/**
	 * @return array{pages:int,skipped:int}|\WP_Error
	 */
	private function import_chapter( object $source, int $target_series_id, object $row, string $chapter_number ) {
		global $wpdb;

		$source_chapter_id = (int) ( $row->chapter_id ?? 0 );
		$chapter_slug      = $this->chapter_slug( $row, $chapter_number );
		$title             = $this->chapter_title( $row, $chapter_number );
		$release_utc       = $this->to_utc( (string) ( $row->date ?? '' ) );
		$status            = $this->chapter_status( $release_utc );
		$volume            = $this->volume_number( $row );

		$manager = StorageManager::instance();
		$driver  = $this->option( 'storage_driver', '' )
			? $manager->for_chapter_driver( (string) $this->option( 'storage_driver' ) )
			: $manager->current();

		$table_chapters = Tables::name( Tables::CHAPTERS );
		$table_pages    = Tables::name( Tables::PAGES );

		$inserted = $wpdb->insert(
			$table_chapters,
			array(
				'series_id'      => $target_series_id,
				'volume_number'  => $volume,
				'chapter_number' => $chapter_number,
				'title'          => $title,
				'slug'           => $this->unique_slug( $target_series_id, $chapter_slug ),
				'status'         => 'draft',
				'storage_driver' => $driver->id(),
				'page_count'     => 0,
				'is_locked'      => 0,
				'coin_price'     => 0,
				'view_count'     => max( 0, (int) ( $row->chapter_views ?? 0 ) ),
				'release_date'   => null,
			),
			array( '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%d', '%d', '%s' )
		);

		if ( false === $inserted ) {
			return new \WP_Error( 'mangaverse_import_chapter_insert', __( 'Could not create the chapter row.', 'wp-mangaverse' ) );
		}

		$chapter_id = (int) $wpdb->insert_id;

		$page_result = array( 'pages' => 0, 'skipped' => 0 );

		if ( ! $this->option( 'skip_pages', false ) ) {
			$page_result = $this->import_pages( $source, $row, $chapter_id, $target_series_id, $driver );

			if ( is_wp_error( $page_result ) ) {
				$this->delete_chapter( $chapter_id, array() );
				return $page_result;
			}
		}

		$wpdb->update(
			$table_chapters,
			array(
				'page_count'   => (int) $page_result['pages'],
				'status'       => $status,
				'release_date' => $release_utc,
			),
			array( 'id' => $chapter_id ),
			array( '%d', '%s', '%s' ),
			array( '%d' )
		);

		if ( 'scheduled' === $status ) {
			\WP_Mangaverse\Media\IngestionQueue::instance()->schedule_next_release();
		}

		if ( 'published' === $status ) {
			do_action( 'mangaverse_chapter_published', $chapter_id );
		}

		do_action( 'wp_mangaverse_madara_chapter_imported', $chapter_id, $source_chapter_id, $target_series_id );

		return $page_result;
	}

	/**
	 * @return array{pages:int,skipped:int}|\WP_Error
	 */
	private function import_pages( object $source, object $row, int $chapter_id, int $target_series_id, StorageDriverInterface $driver ) {
		global $wpdb;

		$files   = $this->chapter_files( $source, $row );
		$skipped = 0;

		if ( ! $files ) {
			return new \WP_Error(
				'mangaverse_import_pages_missing',
				sprintf(
					/* translators: %s: chapter slug. */
					__( 'No images found for chapter "%s".', 'wp-mangaverse' ),
					(string) ( $row->chapter_slug ?? '' )
				)
			);
		}

		$detector    = new CodecDetector();
		$object_keys = array();
		$page_index  = 0;

		foreach ( $files as $file ) {
			$codec = $detector->detect( $file );

			if ( null === $codec ) {
				$skipped++;
				continue;
			}

			$size = @getimagesize( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

			if ( ! is_array( $size ) ) {
				$skipped++;
				continue;
			}

			$page_index++;
			$extension  = (string) $detector->extension( $codec );
			$object_key = sprintf( '%d/%d/%03d.%s', $target_series_id, $chapter_id, $page_index, $extension );

			if ( ! $driver->store( $object_key, $file, $detector->mime( $codec ) ) ) {
				$this->delete_chapter( $chapter_id, $object_keys, $driver );

				return new \WP_Error( 'mangaverse_import_store_failed', __( 'Storage driver rejected a page upload.', 'wp-mangaverse' ) );
			}

			$object_keys[] = $object_key;

			$inserted = $wpdb->insert(
				Tables::name( Tables::PAGES ),
				array(
					'chapter_id' => $chapter_id,
					'page_index' => $page_index,
					'object_key' => $object_key,
					'mime_type'  => (string) $detector->mime( $codec ),
					'width'      => (int) $size[0],
					'height'     => (int) $size[1],
				),
				array( '%d', '%d', '%s', '%s', '%d', '%d' )
			);

			if ( false === $inserted ) {
				$this->delete_chapter( $chapter_id, $object_keys, $driver );

				return new \WP_Error( 'mangaverse_import_page_insert', __( 'Could not record a page row.', 'wp-mangaverse' ) );
			}
		}

		if ( 0 === $page_index ) {
			$this->delete_chapter( $chapter_id, $object_keys, $driver );

			return new \WP_Error( 'mangaverse_import_pages_empty', __( 'No supported image could be imported.', 'wp-mangaverse' ) );
		}

		return array(
			'pages'   => $page_index,
			'skipped' => $skipped,
		);
	}

	private function delete_chapter( int $chapter_id, array $object_keys, ?StorageDriverInterface $driver = null ): void {
		global $wpdb;

		$wpdb->delete( Tables::name( Tables::PAGES ), array( 'chapter_id' => $chapter_id ), array( '%d' ) );
		$wpdb->delete( Tables::name( Tables::CHAPTERS ), array( 'id' => $chapter_id ), array( '%d' ) );

		if ( $driver ) {
			foreach ( $object_keys as $key ) {
				try {
					$driver->delete( $key );
				} catch ( \Throwable $e ) {
					// Best-effort cleanup.
				}
			}
		}
	}

	/**
	 * @return string[]
	 */
	private function chapter_files( object $source, object $row ): array {
		$chapter_slug = (string) ( $row->chapter_slug ?? '' );
		$chapter_id   = (int) ( $row->chapter_id ?? 0 );
		$series_slug  = (string) ( $source->post_name ?? '' );
		$series_id    = (int) $source->ID;

		$slugs = array_values(
			array_unique(
				array_filter(
					array(
						$chapter_slug,
						sanitize_title( $chapter_slug ),
						urldecode( $chapter_slug ),
						$chapter_id > 0 ? (string) $chapter_id : '',
					)
				)
			)
		);

		$bases = array(
			$this->data_dir() . '/manga_' . $series_id,
			$this->data_dir() . '/' . $series_slug,
			$this->data_dir() . '/' . $series_id,
		);

		foreach ( $bases as $base ) {
			foreach ( $slugs as $slug ) {
				$dir = trailingslashit( $base ) . $slug;

				if ( is_dir( $dir ) ) {
					$files = $this->scan_images( $dir );

					if ( $files ) {
						return $files;
					}
				}
			}
		}

		return $this->attachment_files( $series_id, $chapter_id, $chapter_slug );
	}

	/**
	 * @return string[]
	 */
	private function attachment_files( int $series_id, int $chapter_id, string $chapter_slug ): array {
		$queries = array();

		if ( $chapter_id > 0 ) {
			$queries[] = array( '_wp_manga_chapter_id', (string) $chapter_id );
		}

		if ( '' !== $chapter_slug ) {
			$queries[] = array( '_wp_manga_chapter_slug', $chapter_slug );
		}

		foreach ( $queries as $query ) {
			$ids = get_posts(
				array(
					'post_type'      => 'attachment',
					'post_status'    => 'inherit',
					'posts_per_page' => -1,
					'fields'         => 'ids',
					'orderby'        => 'menu_order ID',
					'order'          => 'ASC',
					'meta_key'       => $query[0],
					'meta_value'     => $query[1],
				)
			);

			$files = array();

			foreach ( $ids as $id ) {
				$file = get_attached_file( (int) $id );

				if ( is_string( $file ) && is_file( $file ) ) {
					$files[] = $file;
				}
			}

			if ( $files ) {
				return $files;
			}
		}

		if ( $chapter_id > 0 ) {
			$ids = get_posts(
				array(
					'post_type'      => 'attachment',
					'post_status'    => 'inherit',
					'post_parent'    => $chapter_id,
					'posts_per_page' => -1,
					'fields'         => 'ids',
					'orderby'        => 'menu_order ID',
					'order'          => 'ASC',
				)
			);

			$files = array();

			foreach ( $ids as $id ) {
				$file = get_attached_file( (int) $id );

				if ( is_string( $file ) && is_file( $file ) ) {
					$files[] = $file;
				}
			}

			if ( $files ) {
				return $files;
			}
		}

		return array();
	}

	/**
	 * @return string[]
	 */
	private function scan_images( string $dir, int $depth = 0 ): array {
		$files = array();
		$items = @scandir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

		if ( ! is_array( $items ) ) {
			return $files;
		}

		foreach ( $items as $item ) {
			if ( '.' === $item || '..' === $item ) {
				continue;
			}

			$path = trailingslashit( $dir ) . $item;

			if ( is_dir( $path ) ) {
				if ( $depth < 2 ) {
					$files = array_merge( $files, $this->scan_images( $path, $depth + 1 ) );
				}
				continue;
			}

			if ( preg_match( '/\.(jpe?g|png|gif|webp|avif)$/i', $item ) ) {
				$files[] = $path;
			}
		}

		usort( $files, 'strnatcasecmp' );

		return $files;
	}

	private function chapter_number( object $row ): ?string {
		$candidates = array();

		if ( isset( $row->chapter_index ) && is_numeric( $row->chapter_index ) ) {
			$candidates[] = (float) $row->chapter_index;
		}

		foreach ( array( (string) ( $row->chapter_name ?? '' ), (string) ( $row->chapter_slug ?? '' ) ) as $value ) {
			if ( preg_match( '/(\d+(?:\.\d+)?)/', wp_strip_all_tags( $value ), $match ) ) {
				$candidates[] = (float) $match[1];
			}
		}

		foreach ( $candidates as $value ) {
			if ( $value > 0 && $value <= 9999.99 ) {
				return number_format( $value, 2, '.', '' );
			}
		}

		if ( in_array( 0.0, $candidates, true ) ) {
			return '0.01';
		}

		return null;
	}

	private function chapter_slug( object $row, string $chapter_number ): string {
		$slug = sanitize_title( (string) ( $row->chapter_slug ?? '' ) );

		if ( '' === $slug ) {
			$slug = 'chapter-' . str_replace( '.', '-', $chapter_number );
		}

		return $slug;
	}

	private function chapter_title( object $row, string $chapter_number ): string {
		$title = trim( wp_strip_all_tags( (string) ( $row->chapter_name ?? '' ) ) );

		if ( '' === $title ) {
			/* translators: %s: chapter number. */
			$title = sprintf( __( 'Chapter %s', 'wp-mangaverse' ), $chapter_number );
		}

		return $title;
	}

	private function chapter_status( ?string $release_utc ): string {
		$override = (string) $this->option( 'status', '' );

		if ( in_array( $override, array( 'draft', 'scheduled', 'published', 'private' ), true ) ) {
			return $override;
		}

		if ( null !== $release_utc && strtotime( $release_utc . ' UTC' ) > time() ) {
			return 'scheduled';
		}

		return 'published';
	}

	private function volume_number( object $row ): string {
		$volume = 1.0;

		if ( ! empty( $row->volume_id ) ) {
			$term = get_term( (int) $row->volume_id );

			if ( $term && ! is_wp_error( $term ) && preg_match( '/(\d+(?:\.\d+)?)/', $term->name, $match ) ) {
				$volume = (float) $match[1];
			} elseif ( preg_match( '/(\d+(?:\.\d+)?)/', (string) $row->volume_id, $match ) ) {
				$volume = (float) $match[1];
			}
		}

		return number_format( max( 0.0, $volume ), 2, '.', '' );
	}

	private function unique_slug( int $series_id, string $slug ): string {
		global $wpdb;

		$table  = Tables::name( Tables::CHAPTERS );
		$slug   = sanitize_title( $slug );
		$base   = '' !== $slug ? $slug : 'chapter';
		$suffix = 1;
		$try    = $base;

		while ( (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE series_id = %d AND slug = %s", $series_id, $try ) ) > 0 ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$suffix++;
			$try = $base . '-' . $suffix;
		}

		return $try;
	}

	private function chapter_exists( int $target_series_id, string $chapter_number ): bool {
		global $wpdb;

		if ( $target_series_id <= 0 ) {
			return false;
		}

		$table = Tables::name( Tables::CHAPTERS );

		return (bool) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM {$table} WHERE series_id = %d AND chapter_number = %s LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$target_series_id,
				$chapter_number
			)
		);
	}

	private function find_target_series( int $source_id ): int {
		global $wpdb;

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT p.ID FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID
				WHERE p.post_type = %s AND pm.meta_key = %s AND pm.meta_value = %s LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				PostTypes::POST_TYPE,
				self::META_SERIES_ID,
				(string) $source_id
			)
		);
	}

	private function to_utc( string $date ): ?string {
		$date = trim( $date );

		if ( '' === $date || str_starts_with( $date, '0000-00-00' ) ) {
			return null;
		}

		$timestamp = strtotime( $date );

		if ( false === $timestamp ) {
			return null;
		}

		return gmdate( 'Y-m-d H:i:s', $timestamp );
	}

	private function source_table(): string {
		global $wpdb;

		$table = (string) $this->option( 'source_table', '' );

		if ( '' === $table ) {
			$table = $wpdb->prefix . 'manga_chapters';
		}

		$table = (string) apply_filters( 'wp_mangaverse_madara_chapters_table', $table );

		return preg_match( '/^[A-Za-z0-9_]+$/', $table ) ? $table : $wpdb->prefix . 'manga_chapters';
	}

	private function data_dir(): string {
		$uploads = wp_upload_dir();
		$dir     = trailingslashit( $uploads['basedir'] ) . 'wp-manga/data';

		return (string) apply_filters( 'wp_mangaverse_madara_data_dir', $dir );
	}

	private function table_exists( string $table ): bool {
		global $wpdb;

		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
	}

	private function option( string $key, mixed $default = null ): mixed {
		return $this->options[ $key ] ?? $default;
	}

	private function log( string $message, string $level = 'info' ): void {
		if ( is_callable( $this->logger ) ) {
			call_user_func( $this->logger, $message, $level );
		}
	}
}
