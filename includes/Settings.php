<?php
/**
 * Plugin settings — single flat option array with defaults (spec §5, §9 Phase 2).
 *
 * @package WP_Mangaverse
 */

namespace WP_Mangaverse;

defined( 'ABSPATH' ) || exit;

final class Settings {

	public const OPTION = 'wp_mangaverse_settings';

	private static ?Settings $instance = null;

	private array $data = array();

	private function __construct() {
		$stored                = get_option( self::OPTION, array() );
		$this->data            = wp_parse_args( is_array( $stored ) ? $stored : array(), self::defaults() );
	}

	public static function instance(): Settings {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Defaults for every subsystem. Storage credentials default to empty —
	 * drivers report is_configured() = false until filled in the admin.
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		return array(
			// Series catalog.
			'catalog_per_page'     => 24,
			'catalog_columns'      => 6,
			'catalog_columns_phone' => 2,
			// Page holding the reader library.
			'library_page'         => 0,
			// Coins and membership. A price of 0 turns membership off.
			'coins_page'           => 0,
			'membership_price'     => 0,
			'membership_days'      => 30,
			// Storage (spec §5).
			'storage_driver'       => 'local',
			'local_subdir'         => 'manga',
			// S3-compatible (also used by R2 with derived endpoint).
			's3_endpoint'          => '',
			's3_region'            => 'auto',
			's3_bucket'            => '',
			's3_key'               => '',
			's3_secret'            => '',
			's3_force_path_style'  => true,
			's3_public_url'        => '',   // Where readers load images; empty uses the endpoint.
			// Cloudflare R2 (endpoint derived from account id). Empty bucket/keys fall back to s3_*.
			'r2_account_id'        => '',
			'r2_bucket'            => '',
			'r2_key'               => '',
			'r2_secret'            => '',
			'r2_public_url'        => '',   // Required for reading: the R2 endpoint itself is private.
			// BunnyCDN Storage.
			'bunny_storage_zone'   => '',
			'bunny_api_key'        => '',
			'bunny_region'         => 'de',
			'bunny_cdn_url'        => '',   // Pull-zone base URL, e.g. https://manga.b-cdn.net
			// Image pipeline (spec §9 Phase 2).
			'image_format'         => 'webp',   // webp | avif | original.
			'image_quality'        => 82,
			'image_max_dimension'  => 2560,
			// Ingestion queue.
			'queue_backend'        => 'auto',   // auto | cron.
			'queue_batch_size'     => 5,
			// Reader/preview defaults used by locking (spec §7).
			'preview_pages'        => 3,
		);
	}

	/**
	 * @param mixed $default Default when key is unknown.
	 * @return mixed
	 */
	public function get( string $key, $default = null ) {
		if ( array_key_exists( $key, $this->data ) ) {
			return $this->data[ $key ];
		}

		return $default;
	}

	public function set( string $key, $value ): void {
		$this->data[ $key ] = $value;
		$this->save();
	}

	/**
	 * @param array<string, mixed> $values Partial update.
	 */
	public function update( array $values ): void {
		$this->data = array_merge( $this->data, $values );
		$this->save();
	}

	/**
	 * @return array<string, mixed>
	 */
	public function all(): array {
		return $this->data;
	}

	public function save(): void {
		update_option( self::OPTION, $this->data );
	}
}
