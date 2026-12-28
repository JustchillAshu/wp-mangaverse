<?php
/**
 * S3-compatible driver with AWS Signature V4 (pure PHP, no SDK dependency).
 *
 * Covers AWS S3, Cloudflare R2, Wasabi, Backblaze B2 (S3 API), DigitalOcean
 * Spaces — anything speaking the S3 REST API (spec §5).
 *
 * @package WP_Mangaverse
 */

namespace WP_Mangaverse\Storage\Drivers;

use WP_Mangaverse\Storage\Contracts\StorageDriverInterface;
use WP_Mangaverse\Storage\StorageManager;
use WP_Mangaverse\Storage\UrlSigner;

defined( 'ABSPATH' ) || exit;

final class S3Driver implements StorageDriverInterface {

	private const EMPTY_SHA256 = 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855';

	private string $id;

	private string $label;

	/** @var array{endpoint:string,region:string,bucket:string,key:string,secret:string,force_path_style:bool,public_url:string} */
	private array $config;

	/**
	 * @param array{endpoint?:string,region?:string,bucket:string,key:string,secret:string,force_path_style?:bool,public_url?:string} $config
	 */
	public function __construct( string $id, string $label, array $config ) {
		$this->id     = $id;
		$this->label  = $label;
		$this->config = array_merge(
			array(
				'endpoint'         => '',
				'region'           => 'auto',
				'force_path_style' => true,
				'public_url'       => '',
			),
			$config
		);
	}

	public function id(): string {
		return $this->id;
	}

	public function label(): string {
		return $this->label;
	}

	public function is_configured(): bool {
		return ''
			!== $this->config['endpoint']
			&& '' !== $this->config['bucket']
			&& '' !== $this->config['key']
			&& '' !== $this->config['secret'];
	}

	public function store( string $objectKey, string $localPath, ?string $mime = null ): bool {
		$body = @file_get_contents( $localPath ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		if ( false === $body ) {
			return false;
		}

		$headers = array( 'Content-Type' => $mime ?: ( 'application/octet-stream' ) );

		$response = $this->request( 'PUT', $objectKey, $headers, $body, hash( 'sha256', $body ) );

		return is_wp_error( $response ) ? false : ( 200 === wp_remote_retrieve_response_code( $response ) );
	}

	public function url( string $objectKey ): string {
		if ( '' !== $this->config['public_url'] ) {
			return rtrim( $this->config['public_url'], '/' ) . '/' . ltrim( $objectKey, '/' );
		}

		return $this->endpoint_url( '/' . ltrim( $objectKey, '/' ) );
	}

	public function signed_url( string $objectKey, int $expires = 900 ): string {
		if ( ! $this->is_configured() ) {
			return '';
		}

		$host    = $this->host();
		$path    = $this->canonical_path( $objectKey );
		$now     = gmdate( 'Ymd\THis\Z' );
		$date    = gmdate( 'Ymd' );
		$region  = $this->config['region'];
		$scope   = "{$date}/{$region}/s3/aws4_request";

		$canonical_query = $this->canonical_query(
			array(
				'X-Amz-Algorithm'     => 'AWS4-HMAC-SHA256',
				'X-Amz-Credential'    => $this->config['key'] . '/' . $scope,
				'X-Amz-Date'          => $now,
				'X-Amz-Expires'       => (string) max( 60, $expires ),
				'X-Amz-SignedHeaders' => 'host',
			)
		);

		$canonical_request = implode(
			"\n",
			array(
				'GET',
				$path,
				$canonical_query,
				'host:' . $host,
				'',
				'host',
				'UNSIGNED-PAYLOAD',
			)
		);

		$string_to_sign = implode(
			"\n",
			array(
				'AWS4-HMAC-SHA256',
				$now,
				$scope,
				hash( 'sha256', $canonical_request ),
			)
		);

		$signature = hash_hmac( 'sha256', $string_to_sign, $this->signing_key( $date, $region ) );

		$parts  = wp_parse_url( $this->endpoint_url( '/' . ltrim( $objectKey, '/' ) ) );
		$base   = ( isset( $parts['scheme'] ) ? $parts['scheme'] : 'https' ) . '://' . $host . $path;

		return $base . '?' . $canonical_query . '&X-Amz-Signature=' . $signature;
	}

	public function exists( string $objectKey ): bool {
		$response = $this->request( 'HEAD', $objectKey, array(), '' );

		if ( is_wp_error( $response ) ) {
			return false;
		}

		$code = wp_remote_retrieve_response_code( $response );
		return 200 === $code || 304 === $code;
	}

	public function delete( string $objectKey ): bool {
		$response = $this->request( 'DELETE', $objectKey, array(), '' );

		if ( is_wp_error( $response ) ) {
			return false;
		}

		$code = wp_remote_retrieve_response_code( $response );
		return 204 === $code || 200 === $code || 404 === $code;
	}

	/**
	 * Signed request (SigV4 header auth).
	 *
	 * @param string $method      HTTP method.
	 * @param string $objectKey   Object key.
	 * @param array  $headers     Extra headers (Content-Type etc.).
	 * @param string $body        Request body.
	 * @param string $payloadHash Precomputed sha256 hex of body.
	 * @return \WP_Error|\array_response
	 */
	private function request( string $method, string $objectKey, array $headers, string $body, string $payloadHash = '' ): mixed {
		if ( ! $this->is_configured() ) {
			return new \WP_Error( 'mangaverse_s3_unconfigured', 'S3 driver not configured.' );
		}

		$payloadHash = $payloadHash ?: ( '' === $body ? self::EMPTY_SHA256 : hash( 'sha256', $body ) );
		$path        = $this->canonical_path( $objectKey );
		$host        = $this->host();
		$now         = gmdate( 'Ymd\THis\Z' );
		$date        = gmdate( 'Ymd' );
		$region      = $this->config['region'];
		$scope       = "{$date}/{$region}/s3/aws4_request";

		$sign_headers = array(
			'host'               => $host,
			'x-amz-content-sha256' => $payloadHash,
			'x-amz-date'         => $now,
		);

		$extra = array();
		foreach ( $headers as $name => $value ) {
			$extra[ strtolower( (string) $name ) ] = (string) $value;
		}
		$sign_headers = array_merge( $sign_headers, $extra );
		ksort( $sign_headers );

		$canonical_headers = '';
		foreach ( $sign_headers as $name => $value ) {
			$canonical_headers .= $name . ':' . trim( $value ) . "\n";
		}
		$signed_list = implode( ';', array_keys( $sign_headers ) );

		$canonical_request = implode(
			"\n",
			array(
				$method,
				$path,
				'',
				$canonical_headers,
				$signed_list,
				$payloadHash,
			)
		);

		$string_to_sign = implode(
			"\n",
			array(
				'AWS4-HMAC-SHA256',
				$now,
				$scope,
				hash( 'sha256', $canonical_request ),
			)
		);

		$signature = hash_hmac( 'sha256', $string_to_sign, $this->signing_key( $date, $region ) );

		$sign_headers['authorization'] = sprintf(
			'AWS4-HMAC-SHA256 Credential=%s/%s, SignedHeaders=%s, Signature=%s',
			$this->config['key'],
			$scope,
			$signed_list,
			$signature
		);

		return wp_remote_request(
			$this->endpoint_url( '/' . ltrim( $objectKey, '/' ) ),
			array(
				'method'  => $method,
				'headers' => $sign_headers,
				'timeout' => 60,
				'body'    => '' !== $body ? $body : null,
				/**
				 * Filters S3-compatible driver request args.
				 *
				 * @param array  $request_args wp_remote_request args.
				 * @param string $driver_id    Storage driver id.
				 * @param string $object_key   Object key.
				 * @param string $method       HTTP method.
				 */
				'redirection' => 0,
			)
		);
	}

	private function endpoint_url( string $path_and_key ): string {
		$endpoint = rtrim( $this->config['endpoint'], '/' );

		if ( ! $this->config['force_path_style'] ) {
			$parts  = wp_parse_url( $endpoint );
			$host   = $parts['host'] ?? '';
			$scheme = $parts['scheme'] ?? 'https';
			$port   = isset( $parts['port'] ) ? ':' . $parts['port'] : '';
			return $scheme . '://' . $this->config['bucket'] . '.' . $host . $port . $path_and_key;
		}

		return $endpoint . '/' . $this->config['bucket'] . $path_and_key;
	}

	private function host(): string {
		$parts = wp_parse_url( $this->endpoint_url( '/' ) );
		return ( $parts['host'] ?? '' ) . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' );
	}

	/**
	 * RFC 3986 path: every segment rawurlencoded, joined with '/'.
	 */
	private function canonical_path( string $objectKey ): string {
		$segments = array();
		foreach ( explode( '/', StorageManager::normalize_key( $objectKey ) ) as $segment ) {
			$segments[] = rawurlencode( $segment );
		}
		$path = '/' . implode( '/', $segments );

		// The signed path must match the requested one: the bucket is in the host otherwise.
		return $this->config['force_path_style'] ? '/' . $this->config['bucket'] . $path : $path;
	}

	/**
	 * RFC 3986 query string, sorted by encoded name then value.
	 *
	 * @param array<string, string> $params Parameters.
	 */
	private function canonical_query( array $params ): string {
		$encoded = array();
		foreach ( $params as $name => $value ) {
			$encoded[ rawurlencode( $name ) ] = rawurlencode( (string) $value );
		}
		ksort( $encoded );

		$pairs = array();
		foreach ( $encoded as $name => $value ) {
			$pairs[] = $name . '=' . $value;
		}
		return implode( '&', $pairs );
	}

	private function signing_key( string $date, string $region ): string {
		$k_date    = hash_hmac( 'sha256', $date, 'AWS4' . $this->config['secret'], true );
		$k_region  = hash_hmac( 'sha256', $region, $k_date, true );
		$k_service = hash_hmac( 'sha256', 's3', $k_region, true );
		return hash_hmac( 'sha256', 'aws4_request', $k_service, true );
	}
}
