<?php
/**
 * BunnyCDN Storage Zone driver (spec §5).
 *
 * API: https://docs.bunny.net/reference/storagezone-put
 * URL:  pull-zone base URL when configured, else storage API URL.
 *
 * @package WP_Mangaverse
 */

namespace WP_Mangaverse\Storage\Drivers;

use WP_Mangaverse\Settings;
use WP_Mangaverse\Storage\Contracts\StorageDriverInterface;
use WP_Mangaverse\Storage\StorageManager;
use WP_Mangaverse\Storage\UrlSigner;

defined( 'ABSPATH' ) || exit;

final class BunnyDriver implements StorageDriverInterface {

	/** Storage regions; every one but Frankfurt has its own endpoint. */
	public const REGIONS = array( 'de', 'uk', 'se', 'ny', 'la', 'br', 'sg', 'syd', 'jh' );

	private string $zone;

	private string $api_key;

	private string $region;

	public function __construct( string $zone, string $api_key, string $region = 'de' ) {
		$this->zone    = trim( $zone );
		$this->api_key = trim( $api_key );
		$region        = strtolower( trim( $region ) );
		$this->region  = in_array( $region, self::REGIONS, true ) ? $region : 'de';
	}

	public function id(): string {
		return 'bunny';
	}

	public function label(): string {
		return __( 'BunnyCDN Storage', 'wp-mangaverse' );
	}

	public function is_configured(): bool {
		return '' !== $this->zone && '' !== $this->api_key;
	}

	public function store( string $objectKey, string $localPath, ?string $mime = null ): bool {
		$body = @file_get_contents( $localPath ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		if ( false === $body ) {
			return false;
		}

		$response = wp_remote_request(
			$this->api_url( $objectKey ),
			array(
				'method'  => 'PUT',
				'headers' => array(
					'AccessKey'    => $this->api_key,
					'Content-Type' => $mime ?: 'application/octet-stream',
				),
				'timeout' => 60,
				'body'    => $body,
			)
		);

		if ( is_wp_error( $response ) ) {
			return false;
		}

		// Bunny answers 201 Created.
		return in_array( wp_remote_retrieve_response_code( $response ), array( 200, 201 ), true );
	}

	public function url( string $objectKey ): string {
		$cdn = (string) Settings::instance()->get( 'bunny_cdn_url', '' );

		if ( '' !== $cdn ) {
			return rtrim( $cdn, '/' ) . '/' . ltrim( $objectKey, '/' );
		}

		return $this->api_url( $objectKey );
	}

	public function signed_url( string $objectKey, int $expires = 900 ): string {
		return UrlSigner::sign( $this->url( $objectKey ), $expires );
	}

	public function exists( string $objectKey ): bool {
		if ( ! $this->is_configured() ) {
			return false;
		}

		$response = wp_remote_request(
			$this->api_url( $objectKey ),
			array(
				'method'  => 'GET',
				'headers' => array(
					'AccessKey' => $this->api_key,
					'Range'     => 'bytes=0-0',
				),
				'timeout' => 30,
			)
		);

		if ( is_wp_error( $response ) ) {
			return false;
		}

		$code = wp_remote_retrieve_response_code( $response );
		return 200 === $code || 206 === $code;
	}

	public function delete( string $objectKey ): bool {
		if ( ! $this->is_configured() ) {
			return false;
		}

		$response = wp_remote_request(
			$this->api_url( $objectKey ),
			array(
				'method'  => 'DELETE',
				'headers' => array( 'AccessKey' => $this->api_key ),
				'timeout' => 30,
			)
		);

		if ( is_wp_error( $response ) ) {
			return false;
		}

		$code = wp_remote_retrieve_response_code( $response );
		return 200 === $code || 204 === $code || 404 === $code;
	}

	/**
	 * Storage API URL: https://{region.}storage.bunnycdn.com/{zone}/{key}
	 */
	private function api_url( string $objectKey ): string {
		return sprintf(
			'https://%sstorage.bunnycdn.com/%s/%s',
			'de' === $this->region ? '' : $this->region . '.',
			rawurlencode( $this->zone ),
			ltrim( StorageManager::normalize_key( $objectKey ), '/' )
		);
	}
}
