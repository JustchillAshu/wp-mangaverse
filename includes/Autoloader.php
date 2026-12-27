<?php
/**
 * PSR-4 autoloader for the WP_Mangaverse namespace (includes/ root).
 *
 * @package WP_Mangaverse
 */

namespace WP_Mangaverse;

defined( 'ABSPATH' ) || exit;

final class Autoloader {

	private const PREFIX = 'WP_Mangaverse\\';

	public static function register(): void {
		spl_autoload_register( array( self::class, 'load' ) );
	}

	public static function load( string $class ): void {
		if ( 0 !== strpos( $class, self::PREFIX ) ) {
			return;
		}

		$relative = substr( $class, strlen( self::PREFIX ) );
		$file     = WP_MANGAVERSE_DIR . 'includes/' . str_replace( '\\', '/', $relative ) . '.php';

		if ( is_file( $file ) ) {
			require_once $file;
		}
	}
}
