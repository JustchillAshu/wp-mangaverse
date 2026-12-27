<?php
/**
 * .zip / .cbz / .rar archive extractor (spec §8, §9 Phase 2).
 *
 * Security model: entries are never extracted using their archive paths.
 * Each image entry is streamed into the destination directory under a
 * plugin-generated filename, so zip-slip, absolute paths, and symlink entries
 * are structurally impossible. Only image-extension entries are extracted and
 * CodecDetector re-verifies the bytes afterwards.
 *
 * @package WP_Mangaverse
 */

namespace WP_Mangaverse\Media;

defined( 'ABSPATH' ) || exit;

final class ArchiveExtractor {

	private const IMAGE_EXTENSIONS = array( 'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif' );

	/** Hard cap on entries examined, doubled as a zip-bomb guard. */
	private const MAX_ENTRIES = 5000;

	/** Hard cap on extracted bytes (per archive). */
	private const MAX_BYTES = 536870912; // 512 MiB.

	public function supports_zip(): bool {
		return class_exists( \ZipArchive::class );
	}

	public function supports_rar(): bool {
		return class_exists( \RarArchive::class );
	}

	/**
	 * Extracts image entries from an archive, naturally sorted by original name.
	 *
	 * @param string $archive Absolute path to .zip/.cbz/.rar.
	 * @param string $destDir Writable destination directory.
	 *
	 * @return array{format:string,files:array<int,array{path:string,name:string}>,skipped:int}|\WP_Error
	 */
	public function extract( string $archive, string $destDir ): array|\WP_Error {
		if ( ! is_file( $archive ) || ! is_readable( $archive ) ) {
			return new \WP_Error( 'mangaverse_archive_missing', __( 'Archive file is missing or unreadable.', 'wp-mangaverse' ) );
		}

		if ( ! wp_mkdir_p( $destDir ) || ! wp_is_writable( $destDir ) ) {
			return new \WP_Error( 'mangaverse_archive_dest', __( 'Extraction directory is not writable.', 'wp-mangaverse' ) );
		}

		$max_entries = (int) apply_filters( 'wp_mangaverse_archive_max_entries', self::MAX_ENTRIES );
		$max_bytes   = (int) apply_filters( 'wp_mangaverse_archive_max_bytes', self::MAX_BYTES );

		if ( $this->supports_zip() ) {
			$result = $this->extract_zip( $archive, $destDir, $max_entries, $max_bytes );

			if ( ! is_wp_error( $result ) ) {
				return $result;
			}

			if ( 'mangaverse_archive_not_zip' !== $result->get_error_code() ) {
				return $result;
			}
		}

		if ( $this->supports_rar() ) {
			$result = $this->extract_rar( $archive, $destDir, $max_entries, $max_bytes );

			if ( ! is_wp_error( $result ) || 'mangaverse_archive_not_rar' !== $result->get_error_code() ) {
				return $result;
			}
		}

		return new \WP_Error(
			'mangaverse_archive_unsupported',
			$this->supports_zip()
				? __( 'Archive could not be opened. Supported: .zip, .cbz (and .rar when the PHP rar extension is available).', 'wp-mangaverse' )
				: __( 'PHP zip extension is required for .zip/.cbz ingestion.', 'wp-mangaverse' )
		);
	}

	/**
	 * @return array{format:string,files:array<int,array{path:string,name:string}>,skipped:int}|\WP_Error
	 */
	private function extract_zip( string $archive, string $destDir, int $maxEntries, int $maxBytes ): array|\WP_Error {
		$zip = new \ZipArchive();

		if ( true !== $zip->open( $archive, \ZipArchive::RDONLY ) ) {
			return new \WP_Error( 'mangaverse_archive_not_zip', __( 'Not a readable ZIP archive.', 'wp-mangaverse' ) );
		}

		$files   = array();
		$skipped = 0;
		$bytes   = 0;
		$total   = min( $zip->numFiles, $maxEntries );

		for ( $i = 0; $i < $total; $i++ ) {
			$stat = $zip->statIndex( $i );

			if ( ! is_array( $stat ) || empty( $stat['name'] ) ) {
				continue;
			}

			$name = (string) $stat['name'];

			if ( ! $this->is_candidate_entry( $name ) ) {
				$skipped++;
				continue;
			}

			$entryBytes = (int) ( $stat['size'] ?? 0 );

			if ( $bytes + $entryBytes > $maxBytes ) {
				$zip->close();
				$this->delete_dir( $destDir );
				return new \WP_Error( 'mangaverse_archive_too_large', __( 'Archive exceeds the extraction size limit.', 'wp-mangaverse' ) );
			}

			$target = $destDir . '/' . sprintf( '%05d_', $i ) . sanitize_file_name( wp_basename( $name ) );

			$stream = $zip->getStream( $name );

			if ( false === $stream ) {
				$skipped++;
				continue;
			}

			$out = @fopen( $target, 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen

			if ( false === $out ) {
				fclose( $stream );
				$skipped++;
				continue;
			}

			$written = (int) stream_copy_to_stream( $stream, $out );
			fclose( $out );
			fclose( $stream );

			if ( $written <= 0 ) {
				@unlink( $target ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
				$skipped++;
				continue;
			}

			$bytes += $written;

			$files[] = array(
				'path' => $target,
				'name' => $name,
			);
		}

		$zip->close();

		usort(
			$files,
			static function ( array $a, array $b ): int {
				return strnatcasecmp( $a['name'], $b['name'] );
			}
		);

		return array(
			'format'  => 'zip',
			'files'   => $files,
			'skipped' => $skipped,
		);
	}

	/**
	 * Best-effort RAR support (pecl rar). RAR entries are streamed identically.
	 *
	 * @return array{format:string,files:array<int,array{path:string,name:string}>,skipped:int}|\WP_Error
	 */
	private function extract_rar( string $archive, string $destDir, int $maxEntries, int $maxBytes ): array|\WP_Error {
		try {
			$rar = \RarArchive::open( $archive );
		} catch ( \Throwable $e ) {
			return new \WP_Error( 'mangaverse_archive_not_rar', __( 'Not a readable RAR archive.', 'wp-mangaverse' ) );
		}

		if ( false === $rar ) {
			return new \WP_Error( 'mangaverse_archive_not_rar', __( 'Not a readable RAR archive.', 'wp-mangaverse' ) );
		}

		$files   = array();
		$skipped = 0;
		$bytes   = 0;
		$index   = 0;

		foreach ( $rar->getEntries() as $entry ) {
			if ( $index >= $maxEntries ) {
				break;
			}

			$index++;

			try {
				$name = (string) $entry->getName();
			} catch ( \Throwable $e ) {
				$skipped++;
				continue;
			}

			if ( ! $this->is_candidate_entry( $name ) || $entry->isDirectory() ) {
				$skipped++;
				continue;
			}

			if ( $bytes > $maxBytes ) {
				$rar->close();
				$this->delete_dir( $destDir );
				return new \WP_Error( 'mangaverse_archive_too_large', __( 'Archive exceeds the extraction size limit.', 'wp-mangaverse' ) );
			}

			$target = $destDir . '/' . sprintf( '%05d_', $index ) . sanitize_file_name( wp_basename( $name ) );
			$stream = $entry->getStream();

			if ( false === $stream ) {
				$skipped++;
				continue;
			}

			$out = @fopen( $target, 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen

			if ( false === $out ) {
				fclose( $stream );
				$skipped++;
				continue;
			}

			$written = (int) stream_copy_to_stream( $stream, $out );
			fclose( $out );
			fclose( $stream );

			if ( $written <= 0 ) {
				@unlink( $target ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
				$skipped++;
				continue;
			}

			$bytes += $written;

			$files[] = array(
				'path' => $target,
				'name' => $name,
			);
		}

		$rar->close();

		usort(
			$files,
			static function ( array $a, array $b ): int {
				return strnatcasecmp( $a['name'], $b['name'] );
			}
		);

		return array(
			'format'  => 'rar',
			'files'   => $files,
			'skipped' => $skipped,
		);
	}

	/**
	 * Filters directory entries, OS junk, hidden files, traversal names, and
	 * non-image extensions.
	 */
	private function is_candidate_entry( string $name ): bool {
		$name = str_replace( '\\', '/', trim( $name ) );

		if ( '' === $name || str_ends_with( $name, '/' ) ) {
			return false;
		}

		// Refuse traversal/absolute paths outright (defense in depth — the
		// destination name is plugin-generated regardless).
		if ( preg_match( '#(^/|^[a-zA-Z]:|(^|/)\.\.(/|$))#', $name ) ) {
			return false;
		}

		foreach ( explode( '/', $name ) as $segment ) {
			if ( '' === $segment || 0 === strpos( $segment, '.' ) || '__MACOSX' === $segment ) {
				return false;
			}
		}

		$basename = strtolower( wp_basename( $name ) );

		if ( in_array( $basename, array( 'thumbs.db', 'desktop.ini' ), true ) ) {
			return false;
		}

		$extension = strtolower( (string) pathinfo( $basename, PATHINFO_EXTENSION ) );

		return in_array( $extension, self::IMAGE_EXTENSIONS, true );
	}

	public function delete_dir( string $dir ): void {
		if ( ! is_dir( $dir ) ) {
			return;
		}

		$items = glob( $dir . '/*' );

		if ( is_array( $items ) ) {
			foreach ( $items as $item ) {
				if ( is_dir( $item ) ) {
					$this->delete_dir( $item );
				} else {
					@unlink( $item ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
				}
			}
		}

		@rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
	}
}
