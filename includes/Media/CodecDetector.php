<?php
/**
 * Magic-byte image codec detection (spec §9 Phase 2).
 *
 * Avoids trusting file extensions from archives/CDNs; everything ingested is
 * sniffed before it touches the image pipeline.
 *
 * @package WP_Mangaverse
 */

namespace WP_Mangaverse\Media;

defined( 'ABSPATH' ) || exit;

final class CodecDetector {

	private const MIME = array(
		'jpeg' => 'image/jpeg',
		'png'  => 'image/png',
		'gif'  => 'image/gif',
		'webp' => 'image/webp',
		'avif' => 'image/avif',
	);

	private const EXT = array(
		'jpeg' => 'jpg',
		'png'  => 'png',
		'gif'  => 'gif',
		'webp' => 'webp',
		'avif' => 'avif',
	);

	/**
	 * Sniffs the codec from the first 16 bytes of the file.
	 *
	 * @return string|null 'jpeg'|'png'|'gif'|'webp'|'avif' or null when unsupported.
	 */
	public function detect( string $file ): ?string {
		if ( ! is_file( $file ) || ! is_readable( $file ) ) {
			return null;
		}

		$handle = @fopen( $file, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen

		if ( false === $handle ) {
			return null;
		}

		$header = (string) fread( $handle, 16 );
		fclose( $handle );

		if ( strlen( $header ) < 12 ) {
			return null;
		}

		// JPEG: FF D8 FF.
		if ( "\xFF\xD8\xFF" === substr( $header, 0, 3 ) ) {
			return 'jpeg';
		}

		// PNG: 89 50 4E 47 0D 0A 1A 0A.
		if ( "\x89PNG\r\n\x1A\n" === substr( $header, 0, 8 ) ) {
			return 'png';
		}

		// GIF87a / GIF89a.
		if ( 'GIF87a' === substr( $header, 0, 6 ) || 'GIF89a' === substr( $header, 0, 6 ) ) {
			return 'gif';
		}

		// WebP: RIFF....WEBP.
		if ( 'RIFF' === substr( $header, 0, 4 ) && 'WEBP' === substr( $header, 8, 4 ) ) {
			return 'webp';
		}

		// AVIF: ISO-BMFF "ftyp" box with avif/avis brand.
		if ( 'ftyp' === substr( $header, 4, 4 ) ) {
			$brand = substr( $header, 8, 4 );

			if ( 'avif' === $brand || 'avis' === $brand ) {
				return 'avif';
			}
		}

		return null;
	}

	public function mime( string $codec ): ?string {
		return self::MIME[ $codec ] ?? null;
	}

	public function extension( string $codec ): ?string {
		return self::EXT[ $codec ] ?? null;
	}

	public function is_image( string $file ): bool {
		return null !== $this->detect( $file );
	}
}
