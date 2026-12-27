<?php
/**
 * WP-salts based URL signing for drivers without native signed URLs (spec §7.4).
 *
 * S3/R2 use native presigned URLs; local/bunny fall back to an HMAC over the
 * request path + expiry using WordPress auth salts.
 *
 * @package WP_Mangaverse
 */

namespace WP_Mangaverse\Storage;

defined( 'ABSPATH' ) || exit;

final class UrlSigner {

	public const ARG_EXPIRES = '_mv_exp';
	public const ARG_SIG     = '_mv_sig';

	/**
	 * Appends expiry + signature query args to a URL.
	 */
	public static function sign( string $url, int $expires = 900 ): string {
		$expires_at = time() + max( 60, $expires );
		$parts      = wp_parse_url( $url );

		if ( false === $parts || empty( $parts['path'] ) ) {
			return $url;
		}

		$path   = $parts['path'];
		$query  = isset( $parts['query'] ) ? (string) $parts['query'] : '';
		$sig    = self::signature( $path, $query, $expires_at );

		$separator = str_contains( $url, '?' ) ? '&' : '?';

		return $url . $separator . self::ARG_EXPIRES . '=' . $expires_at . '&' . self::ARG_SIG . '=' . $sig;
	}

	/**
	 * Verifies the CURRENT request URI against scheme + expiry.
	 * Never returns true for expired signatures.
	 */
	public static function verify_request(): bool {
		$request_uri = isset( $_SERVER['REQUEST_URI'] ) ? (string) $_SERVER['REQUEST_URI'] : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$parts       = wp_parse_url( $request_uri );

		if ( false === $parts || empty( $parts['query'] ) ) {
			return false;
		}

		parse_str( (string) $parts['query'], $args );

		$expires = isset( $args[ self::ARG_EXPIRES ] ) ? (int) $args[ self::ARG_EXPIRES ] : 0;
		$given   = isset( $args[ self::ARG_SIG ] ) ? (string) $args[ self::ARG_SIG ] : '';

		if ( $expires <= time() || '' === $given ) {
			return false;
		}

		// Strip our own args from the signed query.
		unset( $args[ self::ARG_EXPIRES ], $args[ self::ARG_SIG ] );
		$query = http_build_query( $args );

		return hash_equals( self::signature( (string) $parts['path'], $query, $expires ), $given );
	}

	private static function signature( string $path, string $query, int $expires_at ): string {
		$payload = $path . '|' . $query . '|' . $expires_at;
		return hash_hmac( 'sha256', $payload, wp_salt( 'auth' ) );
	}
}
