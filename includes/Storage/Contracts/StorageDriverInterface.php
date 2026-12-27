<?php
/**
 * Storage driver contract (spec §5).
 *
 * Drivers resolve driver-relative OBJECT KEYS to URLs — absolute URLs and
 * credentials are never persisted (spec §4.2 / §10.5).
 *
 * @package WP_Mangaverse
 */

namespace WP_Mangaverse\Storage\Contracts;

defined( 'ABSPATH' ) || exit;

interface StorageDriverInterface {

	/**
	 * Stable driver id: 'local' | 'r2' | 's3' | 'bunny'.
	 */
	public function id(): string;

	/**
	 * Human label for admin selects.
	 */
	public function label(): string;

	/**
	 * Whether required credentials/settings are present.
	 */
	public function is_configured(): bool;

	/**
	 * Uploads a local file under the given object key.
	 *
	 * @param string      $objectKey Driver-relative key, e.g. "12/34/007.webp".
	 * @param string      $localPath Absolute path to the source file.
	 * @param string|null $mime      MIME type hint.
	 */
	public function store( string $objectKey, string $localPath, ?string $mime = null ): bool;

	/**
	 * Publicly fetchable URL for the key (unsigned unless the driver requires it).
	 */
	public function url( string $objectKey ): string;

	/**
	 * Time-limited signed URL (MediaShield hotlink protection, spec §7.4).
	 * Drivers without native signing sign the URL path with WordPress salts.
	 */
	public function signed_url( string $objectKey, int $expires = 900 ): string;

	/**
	 * Whether the key exists in storage.
	 */
	public function exists( string $objectKey ): bool;

	/**
	 * Deletes the key. Returns true when absent or removed.
	 */
	public function delete( string $objectKey ): bool;
}
