<?php
/**
 * Image optimization pipeline (spec §9 Phase 2).
 *
 * Imagick first (better scaling + AVIF + auto-orient), GD fallback. Produces a
 * normalized file at the destination path and reports the final codec so the
 * ingestion queue can persist the correct extension in wp_manga_pages.
 *
 * @package WP_Mangaverse
 */

namespace WP_Mangaverse\Media;

use WP_Mangaverse\Settings;

defined( 'ABSPATH' ) || exit;

final class ImageOptimizer {

	private Settings $settings;

	private CodecDetector $detector;

	/** @var array<string, bool>|null */
	private static ?array $imagick_formats = null;

	public function __construct( ?Settings $settings = null ) {
		$this->settings = $settings ?: Settings::instance();
		$this->detector = new CodecDetector();
	}

	/**
	 * Optimizes $source into one or more pages.
	 *
	 * Long webtoon strips are cut into full-width slices: shrinking them to the
	 * size limit would make them unreadable, and WebP stops at 16383 px. The
	 * vertical reader shows slices without gaps.
	 *
	 * @param array<string, mixed> $overrides See optimize().
	 * @return array<int, array<string, mixed>>|\WP_Error Results in reading order; all or nothing.
	 */
	public function optimize_pages( string $source, string $destination, array $overrides = array() ): array|\WP_Error {
		$pages = array();

		foreach ( $this->slices( $source, $overrides ) as $index => $crop ) {
			$result = $this->optimize( $source, $destination . '-' . $index, null === $crop ? $overrides : array( 'crop' => $crop ) + $overrides );

			if ( is_wp_error( $result ) ) {
				foreach ( $pages as $page ) {
					@unlink( $page['path'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
				}
				return $result;
			}

			$pages[] = $result;
		}

		return $pages;
	}

	/**
	 * Vertical cuts as [top, height] in source pixels, or a single null for no cut.
	 *
	 * @return array<int, array{0:int,1:int}|null>
	 */
	private function slices( string $source, array $overrides ): array {
		$size = is_file( $source ) ? @getimagesize( $source ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( false === $size ) {
			return array( null );
		}

		$width  = (int) $size[0];
		$height = (int) $size[1];
		$limit  = (int) ( $overrides['max_dimension'] ?? $this->settings->get( 'image_max_dimension', 2560 ) );
		// At least as tall as wide, so a slice is only ever shrunk to fit its width.
		$slice  = max( $limit > 0 ? $limit : 4096, $width );

		if ( $height <= 2 * $width || $height <= $slice || $this->is_rotated( $source ) ) {
			return array( null );
		}

		$count = (int) ceil( $height / $slice );
		$cuts  = array();
		for ( $i = 0; $i < $count; $i++ ) {
			$top    = intdiv( $i * $height, $count );
			$cuts[] = array( $top, intdiv( ( $i + 1 ) * $height, $count ) - $top );
		}

		return $cuts;
	}

	/** Photos stored sideways are only "tall" until auto-orientation turns them. */
	private function is_rotated( string $source ): bool {
		if ( 'jpeg' !== $this->detector->detect( $source ) || ! function_exists( 'exif_read_data' ) ) {
			return false;
		}
		$exif = @exif_read_data( $source ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		return (int) ( is_array( $exif ) ? ( $exif['Orientation'] ?? 1 ) : 1 ) >= 5;
	}

	/**
	 * Optimizes $source into $destination.
	 *
	 * @param string               $source      Absolute source path.
	 * @param string               $destination Absolute destination path (extension should match the target codec).
	 * @param array{
	 *     format?: string,
	 *     quality?: int,
	 *     max_dimension?: int,
	 *     crop?: array{0:int,1:int}
	 * } $overrides Optional per-job overrides of settings.
	 *
	 * @return array{path:string,format:string,mime:string,width:int,height:int,optimized:bool,engine:string}|\WP_Error
	 */
	public function optimize( string $source, string $destination, array $overrides = array() ): array|\WP_Error {
		if ( ! is_file( $source ) || ! is_readable( $source ) ) {
			return new \WP_Error( 'mangaverse_image_missing', __( 'Source image is missing or unreadable.', 'wp-mangaverse' ) );
		}

		$source_codec = $this->detector->detect( $source );

		if ( null === $source_codec ) {
			return new \WP_Error( 'mangaverse_image_unsupported', __( 'Unsupported or corrupt image file.', 'wp-mangaverse' ) );
		}

		$requested = (string) ( $overrides['format'] ?? $this->settings->get( 'image_format', 'webp' ) );
		$quality   = max( 1, min( 100, (int) ( $overrides['quality'] ?? $this->settings->get( 'image_quality', 82 ) ) ) );
		$max_dim   = max( 0, (int) ( $overrides['max_dimension'] ?? $this->settings->get( 'image_max_dimension', 2560 ) ) );

		list( $target, $engine ) = $this->resolve_target( $requested, $source_codec );

		$forced = (string) ( $overrides['engine'] ?? '' );
		if ( '' !== $forced && $this->engine_supports( $forced, $target ) ) {
			$engine = $forced;
		}

		$size = @getimagesize( $source ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( false === $size ) {
			return new \WP_Error( 'mangaverse_image_corrupt', __( 'Image header could not be parsed.', 'wp-mangaverse' ) );
		}

		$width  = (int) $size[0];
		$height = (int) $size[1];
		$crop   = $overrides['crop'] ?? null;

		// Auto-orientation can swap dimensions; Imagick path recomputes after orient.
		$needs_resize = $max_dim > 0 && ( $width > $max_dim || $height > $max_dim );

		// Fast path: same codec, no resize — preserve bytes, strip nothing.
		if ( null === $crop && $target === $source_codec && ! $needs_resize ) {
			if ( ! $this->prepare_destination( $destination ) ) {
				return new \WP_Error( 'mangaverse_image_write', __( 'Destination directory is not writable.', 'wp-mangaverse' ) );
			}

			if ( ! @copy( $source, $destination ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_copy
				return new \WP_Error( 'mangaverse_image_write', __( 'Could not write optimized image.', 'wp-mangaverse' ) );
			}

			do_action( 'wp_mangaverse_image_optimized', $destination, $source );

			return array(
				'path'      => $destination,
				'format'    => $target,
				'mime'      => (string) $this->detector->mime( $target ),
				'width'     => $width,
				'height'    => $height,
				'optimized' => false,
				'engine'    => 'copy',
			);
		}

		if ( ! $this->prepare_destination( $destination ) ) {
			return new \WP_Error( 'mangaverse_image_write', __( 'Destination directory is not writable.', 'wp-mangaverse' ) );
		}

		try {
			$result = 'imagick' === $engine
				? $this->with_imagick( $source, $destination, $target, $quality, $max_dim, $crop )
				: $this->with_gd( $source, $destination, $source_codec, $target, $quality, $max_dim, $crop );
		} catch ( \Throwable $e ) {
			return new \WP_Error( 'mangaverse_image_failed', $e->getMessage() );
		}

		if ( ! $result ) {
			return new \WP_Error( 'mangaverse_image_failed', __( 'Image engine failed to process the file.', 'wp-mangaverse' ) );
		}

		do_action( 'wp_mangaverse_image_optimized', $destination, $source );

		return array(
			'path'      => $destination,
			'format'    => $target,
			'mime'      => (string) $this->detector->mime( $target ),
			'width'     => $result['width'],
			'height'    => $result['height'],
			'optimized' => true,
			'engine'    => $engine,
		);
	}

	/**
	 * Resolves the final target codec + engine for a requested format.
	 *
	 * Fallback order: requested -> webp -> source codec.
	 *
	 * @return array{0:string,1:string} [target_codec, engine]
	 */
	private function resolve_target( string $requested, string $source_codec ): array {
		$requested = in_array( $requested, array( 'webp', 'avif', 'original' ), true ) ? $requested : 'webp';

		$target = 'original' === $requested ? $source_codec : $requested;

		$engine = $this->engine_for( $target );

		if ( null === $engine && 'webp' !== $target ) {
			$target = 'webp';
			$engine = $this->engine_for( $target );
		}

		if ( null === $engine ) {
			$target = $source_codec;
			$engine = $this->engine_for( $target );
		}

		return array( $target, $engine ?: 'copy' );
	}

	/** Whether this server can write the codec. */
	public function supports( string $codec ): bool {
		return null !== $this->engine_for( $codec );
	}

	private function engine_supports( string $engine, string $codec ): bool {
		if ( 'imagick' === $engine ) {
			return $this->imagick_supports( $codec );
		}

		if ( 'gd' === $engine ) {
			return $this->gd_supports( $codec );
		}

		return false;
	}

	private function engine_for( string $codec ): ?string {
		if ( $this->imagick_supports( $codec ) ) {
			return 'imagick';
		}

		if ( $this->gd_supports( $codec ) ) {
			return 'gd';
		}

		return null;
	}

	private function imagick_supports( string $codec ): bool {
		if ( ! class_exists( \Imagick::class ) ) {
			return false;
		}

		if ( null === self::$imagick_formats ) {
			self::$imagick_formats = array();

			if ( method_exists( \Imagick::class, 'queryFormats' ) ) {
				try {
					foreach ( \Imagick::queryFormats() as $format ) {
						self::$imagick_formats[ strtolower( (string) $format ) ] = true;
					}
				} catch ( \Throwable $e ) {
					// Treat as no formats.
				}
			}
		}

		$needle = 'jpeg' === $codec ? 'jpeg' : $codec;

		return ! empty( self::$imagick_formats[ $needle ] );
	}

	private function gd_supports( string $codec ): bool {
		switch ( $codec ) {
			case 'jpeg':
				return function_exists( 'imagecreatefromjpeg' ) && function_exists( 'imagejpeg' );
			case 'png':
				return function_exists( 'imagecreatefrompng' ) && function_exists( 'imagepng' );
			case 'gif':
				return function_exists( 'imagecreatefromgif' ) && function_exists( 'imagegif' );
			case 'webp':
				return function_exists( 'imagecreatefromwebp' ) && function_exists( 'imagewebp' );
			case 'avif':
				return function_exists( 'imagecreatefromavif' ) && function_exists( 'imageavif' );
		}

		return false;
	}

	/**
	 * @return array{width:int,height:int}|null
	 */
	private function with_imagick( string $source, string $destination, string $target, int $quality, int $max_dim, ?array $crop ): ?array {
		$im = new \Imagick();

		try {
			$im->readImage( $source );
		} catch ( \Throwable $e ) {
			$im->clear();
			return null;
		}

		try {
			// Animated images: re-encoding via GD flattens; Imagick can animate but
			// manga pages are static — process the first frame only.
			$frame_count = $im->getNumberImages();
			if ( $frame_count > 1 ) {
				$im->setIteratorIndex( 0 );
				$im->setImagePage( 0, 0 );
			}

			if ( null !== $crop ) {
				$im->cropImage( $im->getImageWidth(), $crop[1], 0, $crop[0] );
				$im->setImagePage( 0, 0, 0, 0 );
			}

			if ( method_exists( $im, 'autoOrient' ) ) {
				$im->autoOrient();
			}

			$width  = $im->getImageWidth();
			$height = $im->getImageHeight();

			if ( $max_dim > 0 && ( $width > $max_dim || $height > $max_dim ) ) {
				$scale   = min( $max_dim / $width, $max_dim / $height );
				$new_w   = max( 1, (int) round( $width * $scale ) );
				$new_h   = max( 1, (int) round( $height * $scale ) );
				$im->resizeImage( $new_w, $new_h, \Imagick::FILTER_LANCZOS, 1, true );
				$width  = $im->getImageWidth();
				$height = $im->getImageHeight();
			}

			$im->stripImage();

			if ( 'jpeg' === $target ) {
				try {
					$im->setImageBackgroundColor( new \ImagickPixel( 'white' ) );
					$im->setImageAlphaChannel( \Imagick::ALPHA_REMOVE );
				} catch ( \Throwable $e ) {
					// Alpha removal is best-effort; JPEG writer flattens anyway.
				}
			}

			$im->setImageFormat( 'jpeg' === $target ? 'jpeg' : $target );
			$im->setImageCompressionQuality( $quality );
			$im->writeImage( $destination );
			$im->clear();

			return array(
				'width'  => $width,
				'height' => $height,
			);
		} catch ( \Throwable $e ) {
			$im->clear();
			return null;
		}
	}

	/**
	 * @return array{width:int,height:int}|null
	 */
	private function with_gd( string $source, string $destination, string $source_codec, string $target, int $quality, int $max_dim, ?array $crop ): ?array {
		$loader = array(
			'jpeg' => 'imagecreatefromjpeg',
			'png'  => 'imagecreatefrompng',
			'gif'  => 'imagecreatefromgif',
			'webp' => 'imagecreatefromwebp',
			'avif' => 'imagecreatefromavif',
		);

		if ( empty( $loader[ $source_codec ] ) || ! function_exists( $loader[ $source_codec ] ) ) {
			return null;
		}

		$image = @$loader[ $source_codec ]( $source ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

		if ( false === $image ) {
			return null;
		}

		if ( null !== $crop ) {
			$part = imagecrop( $image, array( 'x' => 0, 'y' => $crop[0], 'width' => imagesx( $image ), 'height' => $crop[1] ) );
			imagedestroy( $image );
			if ( false === $part ) {
				return null;
			}
			$image = $part;
		}

		$width  = imagesx( $image );
		$height = imagesy( $image );

		if ( $max_dim > 0 && ( $width > $max_dim || $height > $max_dim ) ) {
			$scale = min( $max_dim / $width, $max_dim / $height );
			$new_w = max( 1, (int) round( $width * $scale ) );
			$new_h = max( 1, (int) round( $height * $scale ) );

			$resized = imagescale( $image, $new_w, $new_h, IMG_BICUBIC_FIXED );

			if ( false !== $resized ) {
				imagedestroy( $image );
				$image  = $resized;
				$width  = $new_w;
				$height = $new_h;
			}
		}

		$ok = true;

		switch ( $target ) {
			case 'jpeg':
				// JPEG has no alpha channel.
				$flat = imagecreatetruecolor( $width, $height );
				if ( false !== $flat ) {
					imagefill( $flat, 0, 0, imagecolorallocate( $flat, 255, 255, 255 ) );
					imagecopy( $flat, $image, 0, 0, 0, 0, $width, $height );
					imagedestroy( $image );
					$image = $flat;
				}
				$ok = imagejpeg( $image, $destination, $quality );
				break;
			case 'png':
				imagealphablending( $image, false );
				imagesavealpha( $image, true );
				$level = (int) round( ( 100 - $quality ) * 9 / 100 );
				$ok    = imagepng( $image, $destination, max( 0, min( 9, $level ) ) );
				break;
			case 'gif':
				$ok = imagegif( $image, $destination );
				break;
			case 'webp':
				$ok = imagewebp( $image, $destination, $quality );
				break;
			case 'avif':
				$ok = imageavif( $image, $destination, $quality );
				break;
		}

		imagedestroy( $image );

		if ( ! $ok || ! is_file( $destination ) ) {
			return null;
		}

		return array(
			'width'  => $width,
			'height' => $height,
		);
	}

	private function prepare_destination( string $destination ): bool {
		$dir = dirname( $destination );

		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			return false;
		}

		return wp_is_writable( $dir );
	}
}
