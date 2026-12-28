<?php
/**
 * Local filesystem driver (spec §5): wp-content/uploads/manga/{series}/{chapter}/…
 *
 * @package WP_Mangaverse
 */

namespace WP_Mangaverse\Storage\Drivers;

use WP_Mangaverse\Settings;
use WP_Mangaverse\Storage\Contracts\StorageDriverInterface;

defined( 'ABSPATH' ) || exit;

final class LocalDriver implements StorageDriverInterface {

	public function id(): string {
		return 'local';
	}

	public function label(): string {
		return __( 'Local uploads directory', 'wp-mangaverse' );
	}

	public function is_configured(): bool {
		$upload = wp_upload_dir();
		return empty( $upload['error'] );
	}

	public function store( string $objectKey, string $localPath, ?string $mime = null ): bool {
		$target = $this->absolute_path( $objectKey );

		if ( false === $target ) {
			return false;
		}

		$dir = dirname( $target );

		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			return false;
		}

		// Same-filesystem copies (typical: upload tmp -> uploads tree).
		if ( wp_is_stream( $target ) ) {
			// Streams unsupported for the local driver target; fall through to copy.
		}

		if ( ! @copy( $localPath, $target ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_copy
			return false;
		}

		// Servers that list folders must not reveal the secret chapter folders.
		$index = dirname( $dir ) . '/index.html';
		if ( str_contains( $objectKey, '/' ) && ! is_file( $index ) ) {
			@touch( $index ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch
		}

		return is_file( $target );
	}

	/** Renames a stored file. */
	public function move( string $from, string $to ): bool {
		$source = $this->absolute_path( $from );
		if ( false === $source || ! is_file( $source ) || ! $this->store( $to, $source ) ) {
			return false;
		}
		return $this->delete( $from );
	}

	public function url( string $objectKey ): string {
		$upload = wp_upload_dir();
		return trailingslashit( $upload['baseurl'] ) . $this->subdir() . '/' . ltrim( $objectKey, '/' );
	}

	public function signed_url( string $objectKey, int $expires = 900 ): string {
		// Local files are served directly by the web server; signature is applied
		// to the URL path and verified at serve time only when MediaShield's
		// signature gate is active (spec §7.4). For now: same as url().
		return $this->url( $objectKey );
	}

	public function exists( string $objectKey ): bool {
		$path = $this->absolute_path( $objectKey );
		return false !== $path && is_file( $path );
	}

	public function delete( string $objectKey ): bool {
		$path = $this->absolute_path( $objectKey );

		if ( false === $path || ! is_file( $path ) ) {
			return true;
		}

		if ( ! @unlink( $path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			return false;
		}

		// Tidy up {series}/{chapter} folders; rmdir() refuses folders that still hold files.
		$folder = dirname( \WP_Mangaverse\Storage\StorageManager::normalize_key( $objectKey ) );
		while ( '.' !== $folder && '' !== $folder && '/' !== $folder ) {
			$directory = $this->absolute_path( $folder );
			if ( false !== $directory && is_dir( $directory ) && array( '.', '..', 'index.html' ) === scandir( $directory ) ) {
				@unlink( $directory . '/index.html' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			}
			if ( false === $directory || ! @rmdir( $directory ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
				break;
			}
			$folder = dirname( $folder );
		}
		return true;
	}

	private function subdir(): string {
		$subdir = (string) Settings::instance()->get( 'local_subdir', 'manga' );
		return trim( trim( $subdir, "/ \t\n\r\0\x0B" ) );
	}

	/**
	 * @return string|false Absolute filesystem path, or false on traversal/IO failure.
	 */
	private function absolute_path( string $objectKey ) {
		$upload = wp_upload_dir();

		if ( ! empty( $upload['error'] ) ) {
			return false;
		}

		$relative = $this->subdir() . '/' . \WP_Mangaverse\Storage\StorageManager::normalize_key( $objectKey );
		$base     = trailingslashit( $upload['basedir'] );
		$path     = $base . $relative;

		// Reject traversal escaping the uploads root.
		$real_base = realpath( $base );
		$real_dir  = realpath( dirname( $path ) );

		if ( false !== $real_base && false !== $real_dir && ! str_starts_with( $real_dir, $real_base ) ) {
			return false;
		}

		return wp_normalize_path( $path );
	}
}
