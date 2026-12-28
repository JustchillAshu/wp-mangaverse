<?php
/**
 * Storage driver registry + resolution (spec §5, §10.5).
 *
 * Object keys are persisted in the DB; this class is the only place that
 * turns them into URLs, so switching drivers is a settings-only operation.
 *
 * @package WP_Mangaverse
 */

namespace WP_Mangaverse\Storage;

use WP_Mangaverse\Settings;
use WP_Mangaverse\Storage\Contracts\StorageDriverInterface;
use WP_Mangaverse\Storage\Drivers\BunnyDriver;
use WP_Mangaverse\Storage\Drivers\LocalDriver;
use WP_Mangaverse\Storage\Drivers\S3Driver;

defined( 'ABSPATH' ) || exit;

final class StorageManager {

	private static ?StorageManager $instance = null;

	/** @var array<string, StorageDriverInterface> */
	private array $drivers = array();

	private function __construct() {
		$settings = Settings::instance();

		$this->drivers['local'] = new LocalDriver();

		// Generic S3-compatible (AWS, Wasabi, Backblaze B2, DigitalOcean Spaces…).
		$this->drivers['s3'] = new S3Driver(
			's3',
			__( 'S3-compatible (AWS / Wasabi / B2 / Spaces)', 'wp-mangaverse' ),
			array(
				'endpoint'          => (string) $settings->get( 's3_endpoint' ),
				'region'            => (string) $settings->get( 's3_region', 'auto' ),
				'bucket'            => (string) $settings->get( 's3_bucket' ),
				'key'               => (string) $settings->get( 's3_key' ),
				'secret'            => (string) $settings->get( 's3_secret' ),
				'force_path_style'  => (bool) $settings->get( 's3_force_path_style', true ),
				'public_url'        => (string) $settings->get( 's3_public_url', '' ),
			)
		);

		// Cloudflare R2 = S3 API with derived endpoint + path-style addressing.
		$r2_account = (string) $settings->get( 'r2_account_id' );
		$this->drivers['r2'] = new S3Driver(
			'r2',
			__( 'Cloudflare R2 (zero egress)', 'wp-mangaverse' ),
			array(
				'endpoint'          => $r2_account ? sprintf( 'https://%s.r2.cloudflarestorage.com', $r2_account ) : '',
				'region'            => 'auto',
				'bucket'            => (string) ( $settings->get( 'r2_bucket' ) ?: $settings->get( 's3_bucket' ) ),
				'key'               => (string) ( $settings->get( 'r2_key' ) ?: $settings->get( 's3_key' ) ),
				'secret'            => (string) ( $settings->get( 'r2_secret' ) ?: $settings->get( 's3_secret' ) ),
				'force_path_style'  => true,
				'public_url'        => (string) $settings->get( 'r2_public_url', '' ),
			)
		);

		$this->drivers['bunny'] = new BunnyDriver(
			(string) $settings->get( 'bunny_storage_zone' ),
			(string) $settings->get( 'bunny_api_key' ),
			(string) $settings->get( 'bunny_region', 'de' )
		);
	}

	public static function instance(): StorageManager {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/** Rebuilds the drivers after settings change within a request. */
	public static function reset(): void {
		self::$instance = null;
	}

	/**
	 * Driver registry for admin selects: id => label.
	 *
	 * @return array<string, string>
	 */
	public function available(): array {
		$out = array();
		foreach ( $this->drivers as $id => $driver ) {
			$out[ $id ] = $driver->label() . ( $driver->is_configured() ? '' : ' — ' . __( 'not configured', 'wp-mangaverse' ) );
		}
		return $out;
	}

	/**
	 * @param string $id Driver id.
	 * @throws \InvalidArgumentException Unknown driver id.
	 */
	public function driver( string $id ): StorageDriverInterface {
		if ( ! isset( $this->drivers[ $id ] ) ) {
			throw new \InvalidArgumentException( sprintf( 'Unknown storage driver: %s', $id ) );
		}

		return $this->drivers[ $id ];
	}

	/**
	 * Driver selected in settings (falls back to local when misconfigured).
	 */
	public function current(): StorageDriverInterface {
		$id     = (string) Settings::instance()->get( 'storage_driver', 'local' );
		$driver = isset( $this->drivers[ $id ] ) ? $this->drivers[ $id ] : $this->drivers['local'];

		if ( ! $driver->is_configured() && 'local' !== $driver->id() ) {
			return $this->drivers['local'];
		}

		return $driver;
	}

	/**
	 * Driver a chapter's rows were written with (per-chapter storage_driver column).
	 */
	public function for_chapter_driver( string $driver_id ): StorageDriverInterface {
		try {
			$driver = $this->driver( $driver_id );
			return $driver->is_configured() ? $driver : $this->drivers['local'];
		} catch ( \InvalidArgumentException $e ) {
			return $this->drivers['local'];
		}
	}

	/**
	 * Normalizes an object key: forward slashes, no leading slash, no traversal.
	 */
	public static function normalize_key( string $key ): string {
		$key = str_replace( '\\', '/', $key );
		$key = preg_replace( '#/+#', '/', $key ) ?? $key;
		$key = ltrim( $key, '/' );

		$parts = array();
		foreach ( explode( '/', $key ) as $segment ) {
			if ( '' === $segment || '.' === $segment || '..' === $segment ) {
				continue;
			}
			$parts[] = $segment;
		}

		return implode( '/', $parts );
	}
}
