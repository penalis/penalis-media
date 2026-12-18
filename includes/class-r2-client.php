<?php
/**
 * Pure-PHP AWS S3 Signature Version 4 client for Cloudflare R2.
 *
 * Uses PHP cURL with curl_multi for bounded parallel HTTP/2 object transfers
 * without bundling the full AWS SDK for PHP.
 *
 * @package Penalis_Media
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles signed S3 API requests against Cloudflare R2.
 */
final class Penalis_Media_R2_Client implements Penalis_Media_Storage_Client {

	/**
	 * Cloudflare R2 SigV4 region identifier.
	 */
	public const REGION = 'auto';

	/**
	 * S3 SigV4 service identifier.
	 */
	public const SERVICE = 's3';

	/**
	 * SHA-256 hex digest of an empty request body.
	 */
	public const EMPTY_PAYLOAD_SHA256 = 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855';

	/**
	 * Plugin configuration instance.
	 *
	 * @var Penalis_Media_Config
	 */
	private Penalis_Media_Config $config;

	/**
	 * Constructor.
	 *
	 * @param Penalis_Media_Config $config Configuration instance.
	 */
	public function __construct( Penalis_Media_Config $config ) {
		$this->config = $config;
	}

	/**
	 * RFC 3986 encode each path segment of an object key while preserving slashes.
	 *
	 * @param string $path Raw object key or relative path.
	 * @return string
	 */
	public static function encode_uri_path( string $path ): string {
		$trimmed = trim( str_replace( '\\', '/', $path ), '/' );
		if ( '' === $trimmed ) {
			return '';
		}

		$segments = explode( '/', $trimmed );
		$encoded  = array_map( 'rawurlencode', $segments );

		return implode( '/', $encoded );
	}

	/**
	 * Detect MIME content type from file extension with mime_content_type fallback.
	 *
	 * @param string $path Local filesystem path.
	 * @return string
	 */
	public static function detect_content_type( string $path ): string {
		$extension = strtolower( (string) pathinfo( $path, PATHINFO_EXTENSION ) );

		$map = array(
			'jpg'  => 'image/jpeg',
			'jpeg' => 'image/jpeg',
			'png'  => 'image/png',
			'webp' => 'image/webp',
			'gif'  => 'image/gif',
			'avif' => 'image/avif',
			'svg'  => 'image/svg+xml',
			'pdf'  => 'application/pdf',
			'ico'  => 'image/x-icon',
			'mp4'  => 'video/mp4',
			'mp3'  => 'audio/mpeg',
		);

		if ( isset( $map[ $extension ] ) ) {
			return $map[ $extension ];
		}

		if ( function_exists( 'mime_content_type' ) && is_file( $path ) ) {
			$detected = mime_content_type( $path );
			if ( is_string( $detected ) && '' !== $detected ) {
				return $detected;
			}
		}

		return 'application/octet-stream';
	}

	/**
	 * Build an AWS Signature Version 4 signed request descriptor for Cloudflare R2.
	 *
	 * @param string               $method        HTTP method (HEAD, PUT, DELETE, GET).
	 * @param string               $object_key    Bucket object key (empty string targets the bucket root).
	 * @param string               $payload_hash  Lowercase hex SHA-256 of the request body.
	 * @param array<string,string> $extra_headers Optional additional headers to sign.
	 * @param array<string,string> $query_params  Optional query parameters.
	 * @param int|null             $timestamp     Optional UNIX timestamp for deterministic signing/testing.
	 * @return array{
	 *     url: string,
	 *     method: string,
	 *     headers: array<string, string>,
	 *     canonical_request: string,
	 *     string_to_sign: string,
	 *     authorization: string,
	 *     amz_date: string
	 * }
	 */
	public function build_signed_request(
		string $method,
		string $object_key,
		string $payload_hash,
		array $extra_headers = array(),
		array $query_params = array(),
		?int $timestamp = null
	): array {
		$method     = strtoupper( trim( $method ) );
		$ts         = null !== $timestamp ? $timestamp : time();
		$amz_date   = gmdate( 'Ymd\THis\Z', $ts );
		$date_stamp = gmdate( 'Ymd', $ts );

		$bucket        = $this->config->bucket();
		$encoded_key   = self::encode_uri_path( $object_key );
		$canonical_uri = '/' . rawurlencode( $bucket );
		if ( '' !== $encoded_key ) {
			$canonical_uri .= '/' . $encoded_key;
		}

		$canonical_query = self::build_canonical_query_string( $query_params );

		$normalized_headers = array();
		foreach ( $extra_headers as $header_name => $header_value ) {
			$lower_name = strtolower( trim( (string) $header_name ) );
			if ( '' === $lower_name ) {
				continue;
			}
			$normalized_headers[ $lower_name ] = self::normalize_header_value( (string) $header_value );
		}

		$normalized_headers['host']                 = $this->config->endpoint_host();
		$normalized_headers['x-amz-content-sha256'] = strtolower( trim( $payload_hash ) );
		$normalized_headers['x-amz-date']           = $amz_date;

		ksort( $normalized_headers, SORT_STRING );

		$canonical_headers = '';
		$signed_keys       = array();
		foreach ( $normalized_headers as $header_name => $header_value ) {
			$canonical_headers .= $header_name . ':' . $header_value . "\n";
			$signed_keys[]      = $header_name;
		}

		$signed_headers = implode( ';', $signed_keys );

		$canonical_request = implode(
			"\n",
			array(
				$method,
				$canonical_uri,
				$canonical_query,
				$canonical_headers,
				$signed_headers,
				$normalized_headers['x-amz-content-sha256'],
			)
		);

		$credential_scope = $date_stamp . '/' . self::REGION . '/' . self::SERVICE . '/aws4_request';
		$string_to_sign   = implode(
			"\n",
			array(
				'AWS4-HMAC-SHA256',
				$amz_date,
				$credential_scope,
				hash( 'sha256', $canonical_request ),
			)
		);

		$signing_key   = self::derive_signing_key( $this->config->secret_access_key(), $date_stamp );
		$signature     = hash_hmac( 'sha256', $string_to_sign, $signing_key );
		$authorization = sprintf(
			'AWS4-HMAC-SHA256 Credential=%s/%s, SignedHeaders=%s, Signature=%s',
			$this->config->access_key_id(),
			$credential_scope,
			$signed_headers,
			$signature
		);

		$headers                  = $normalized_headers;
		$headers['authorization'] = $authorization;

		$url = $this->config->endpoint_base_url() . $canonical_uri;
		if ( '' !== $canonical_query ) {
			$url .= '?' . $canonical_query;
		}

		return array(
			'url'               => $url,
			'method'            => $method,
			'headers'           => $headers,
			'canonical_request' => $canonical_request,
			'string_to_sign'    => $string_to_sign,
			'authorization'     => $authorization,
			'amz_date'          => $amz_date,
		);
	}

	/**
	 * Test read connectivity to the configured R2 bucket via signed HEAD request.
	 *
	 * Allowed whenever API credentials are configured, even in read-only mode.
	 *
	 * @return array{ok: bool, status: int, error: string}
	 */
	public function test_connection(): array {
		if ( ! $this->config->has_credentials() ) {
			return array(
				'ok'     => false,
				'status' => 0,
				'error'  => 'R2 credentials are incomplete.',
			);
		}

		$signed = $this->build_signed_request( 'HEAD', '', self::EMPTY_PAYLOAD_SHA256 );
		$result = $this->execute_single_request( $signed, true );

		if ( 200 === $result['status'] ) {
			return array(
				'ok'     => true,
				'status' => 200,
				'error'  => '',
			);
		}

		return array(
			'ok'     => false,
			'status' => $result['status'],
			'error'  => '' !== $result['error'] ? $result['error'] : sprintf( 'Unexpected HTTP %d response from R2.', $result['status'] ),
		);
	}

	/**
	 * Check whether an object exists in the R2 bucket via signed HEAD request.
	 *
	 * @param string $object_key Full bucket object key.
	 * @return array{ok: bool, exists: bool, status: int, error: string}
	 */
	public function head_object( string $object_key ): array {
		if ( ! $this->config->has_credentials() ) {
			return array(
				'ok'     => false,
				'exists' => false,
				'status' => 0,
				'error'  => 'R2 credentials are incomplete.',
			);
		}

		$clean_key = trim( str_replace( '\\', '/', $object_key ), '/' );
		if ( '' === $clean_key ) {
			return array(
				'ok'     => false,
				'exists' => false,
				'status' => 0,
				'error'  => 'Object key must not be empty.',
			);
		}

		$signed = $this->build_signed_request( 'HEAD', $clean_key, self::EMPTY_PAYLOAD_SHA256 );
		$result = $this->execute_single_request( $signed, true );

		if ( 200 === $result['status'] ) {
			return array(
				'ok'     => true,
				'exists' => true,
				'status' => 200,
				'error'  => '',
			);
		}

		if ( 404 === $result['status'] ) {
			return array(
				'ok'     => true,
				'exists' => false,
				'status' => 404,
				'error'  => '',
			);
		}

		return array(
			'ok'     => false,
			'exists' => false,
			'status' => $result['status'],
			'error'  => '' !== $result['error'] ? $result['error'] : sprintf( 'Unexpected HTTP %d response from R2.', $result['status'] ),
		);
	}

	/**
	 * Upload a single local file to R2.
	 *
	 * @param string $object_key   Full bucket object key.
	 * @param string $local_path   Absolute path to local file.
	 * @param string $content_type Optional MIME type override.
	 * @return array{ok: bool, status: int, error: string}
	 */
	public function put_object( string $object_key, string $local_path, string $content_type = '' ): array {
		$results = $this->put_batch(
			array(
				array(
					'key'          => $object_key,
					'path'         => $local_path,
					'content_type' => $content_type,
				),
			),
			1
		);

		return $results[ $object_key ] ?? array(
			'ok'     => false,
			'status' => 0,
			'error'  => 'Upload produced no result.',
		);
	}

	/**
	 * Upload multiple local files to R2 in bounded parallel HTTP/2 batches.
	 *
	 * @param array<int, array{key:string, path:string, content_type?:string}> $items       Upload items.
	 * @param int                                                              $concurrency Max concurrent transfers.
	 * @return array<string, array{ok: bool, status: int, error: string}> Results keyed by object key.
	 */
	public function put_batch( array $items, int $concurrency = 6 ): array {
		$results = array();
		if ( empty( $items ) ) {
			return $results;
		}

		if ( ! $this->config->can_write() ) {
			$reason = $this->config->write_guard_reason();
			foreach ( $items as $item ) {
				$key             = (string) ( $item['key'] ?? '' );
				$results[ $key ] = array(
					'ok'     => false,
					'status' => 0,
					'error'  => $reason,
				);
			}
			return $results;
		}

		$prepared = array();
		foreach ( $items as $item ) {
			$object_key   = trim( str_replace( '\\', '/', (string) ( $item['key'] ?? '' ) ), '/' );
			$local_path   = (string) ( $item['path'] ?? '' );
			$content_type = trim( (string) ( $item['content_type'] ?? '' ) );

			if ( '' === $object_key ) {
				$results[''] = array(
					'ok'     => false,
					'status' => 0,
					'error'  => 'Object key must not be empty.',
				);
				continue;
			}

			if ( '' === $local_path || ! is_file( $local_path ) || ! is_readable( $local_path ) ) {
				$results[ $object_key ] = array(
					'ok'     => false,
					'status' => 0,
					'error'  => 'Local file does not exist or is not readable.',
				);
				continue;
			}

			$file_size = filesize( $local_path );
			$file_hash = hash_file( 'sha256', $local_path );
			if ( false === $file_size || false === $file_hash ) {
				$results[ $object_key ] = array(
					'ok'     => false,
					'status' => 0,
					'error'  => 'Failed to read local file size or SHA-256 hash.',
				);
				continue;
			}

			if ( '' === $content_type ) {
				$content_type = self::detect_content_type( $local_path );
			}

			$extra_headers = array(
				'content-type'  => $content_type,
				'cache-control' => $this->config->cache_control(),
			);

			$signed = $this->build_signed_request( 'PUT', $object_key, $file_hash, $extra_headers );

			$prepared[] = array(
				'key'    => $object_key,
				'path'   => $local_path,
				'size'   => (int) $file_size,
				'signed' => $signed,
			);
		}

		if ( empty( $prepared ) ) {
			return $results;
		}

		if ( ! function_exists( 'curl_multi_init' ) || ! function_exists( 'curl_init' ) ) {
			foreach ( $prepared as $entry ) {
				$results[ $entry['key'] ] = array(
					'ok'     => false,
					'status' => 0,
					'error'  => 'PHP cURL extension is required for R2 transfers.',
				);
			}
			return $results;
		}

		$batch_size = max( 1, min( 16, $concurrency ) );
		foreach ( array_chunk( $prepared, $batch_size ) as $chunk ) {
			$chunk_results = $this->execute_put_chunk( $chunk );
			foreach ( $chunk_results as $key => $res ) {
				$results[ $key ] = $res;
			}
		}

		return $results;
	}

	/**
	 * Delete a single object from R2.
	 *
	 * @param string $object_key Full bucket object key.
	 * @return array{ok: bool, status: int, error: string}
	 */
	public function delete_object( string $object_key ): array {
		$results = $this->delete_batch( array( $object_key ), 1 );

		return $results[ $object_key ] ?? array(
			'ok'     => false,
			'status' => 0,
			'error'  => 'Delete produced no result.',
		);
	}

	/**
	 * Delete multiple objects from R2 in bounded parallel HTTP/2 batches.
	 *
	 * HTTP 200, 204, and 404 are treated as success (idempotent delete).
	 *
	 * @param string[] $object_keys Full bucket object keys.
	 * @param int      $concurrency Max concurrent transfers.
	 * @return array<string, array{ok: bool, status: int, error: string}> Results keyed by object key.
	 */
	public function delete_batch( array $object_keys, int $concurrency = 6 ): array {
		$results = array();
		if ( empty( $object_keys ) ) {
			return $results;
		}

		if ( ! $this->config->can_write() ) {
			$reason = $this->config->write_guard_reason();
			foreach ( $object_keys as $raw_key ) {
				$key             = (string) $raw_key;
				$results[ $key ] = array(
					'ok'     => false,
					'status' => 0,
					'error'  => $reason,
				);
			}
			return $results;
		}

		$prepared = array();
		foreach ( $object_keys as $raw_key ) {
			$clean_key = trim( str_replace( '\\', '/', (string) $raw_key ), '/' );
			if ( '' === $clean_key ) {
				$results[ (string) $raw_key ] = array(
					'ok'     => false,
					'status' => 0,
					'error'  => 'Object key must not be empty.',
				);
				continue;
			}

			$prepared[] = array(
				'key'    => $clean_key,
				'signed' => $this->build_signed_request( 'DELETE', $clean_key, self::EMPTY_PAYLOAD_SHA256 ),
			);
		}

		if ( empty( $prepared ) ) {
			return $results;
		}

		if ( ! function_exists( 'curl_multi_init' ) || ! function_exists( 'curl_init' ) ) {
			foreach ( $prepared as $entry ) {
				$results[ $entry['key'] ] = array(
					'ok'     => false,
					'status' => 0,
					'error'  => 'PHP cURL extension is required for R2 transfers.',
				);
			}
			return $results;
		}

		$batch_size = max( 1, min( 16, $concurrency ) );
		foreach ( array_chunk( $prepared, $batch_size ) as $chunk ) {
			$chunk_results = $this->execute_delete_chunk( $chunk );
			foreach ( $chunk_results as $key => $res ) {
				$results[ $key ] = $res;
			}
		}

		return $results;
	}

	/**
	 * Download an object from R2 to a local file via atomic temp-file rename.
	 *
	 * Allowed whenever API credentials are present, including read-only mode.
	 *
	 * @param string $object_key Full bucket object key.
	 * @param string $local_path Destination absolute local path.
	 * @return array{ok: bool, status: int, error: string}
	 */
	public function get_object_to_file( string $object_key, string $local_path ): array {
		if ( ! $this->config->has_credentials() ) {
			return array(
				'ok'     => false,
				'status' => 0,
				'error'  => 'R2 credentials are incomplete.',
			);
		}

		$clean_key = trim( str_replace( '\\', '/', $object_key ), '/' );
		if ( '' === $clean_key || '' === trim( $local_path ) ) {
			return array(
				'ok'     => false,
				'status' => 0,
				'error'  => 'Object key and local path must not be empty.',
			);
		}

		if ( ! function_exists( 'curl_init' ) ) {
			return array(
				'ok'     => false,
				'status' => 0,
				'error'  => 'PHP cURL extension is required for R2 transfers.',
			);
		}

		$tmp_path = $local_path . '.pmtmp';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Streaming R2 GET directly to a temp file avoids buffering media in PHP memory.
		$fh = fopen( $tmp_path, 'wb' );
		if ( false === $fh ) {
			return array(
				'ok'     => false,
				'status' => 0,
				'error'  => 'Failed to open temporary file for R2 download.',
			);
		}

		$signed = $this->build_signed_request( 'GET', $clean_key, self::EMPTY_PAYLOAD_SHA256 );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_init -- Streaming signed R2 GET directly to disk.
		$ch = curl_init( (string) $signed['url'] );
		if ( false === $ch ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closing temp file handle on cURL init failure.
			fclose( $fh );
			self::delete_temp_file( $tmp_path );
			return array(
				'ok'     => false,
				'status' => 0,
				'error'  => 'Failed to initialize cURL handle.',
			);
		}

		$errno  = 0;
		$error  = '';
		$status = 0;

		try {
			$options = self::base_curl_options(
				'GET',
				self::format_header_lines( (array) $signed['headers'] ),
				$this->config->timeout(),
				false
			);

			$options[ CURLOPT_RETURNTRANSFER ] = false;
			$options[ CURLOPT_FILE ]           = $fh;

			// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt_array -- Applying streaming GET options.
			curl_setopt_array( $ch, $options );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_exec -- Executing signed R2 GET transfer.
			curl_exec( $ch );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_errno -- Inspecting cURL transfer error.
			$errno = curl_errno( $ch );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_error -- Reading cURL transfer error message.
			$error = curl_error( $ch );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_getinfo -- Reading HTTP status code from R2 response.
			$status = (int) curl_getinfo( $ch, CURLINFO_RESPONSE_CODE );
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_close -- Releasing handle cleanly.
			curl_close( $ch );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closing temp file before atomic rename or cleanup.
			fclose( $fh );
		}

		if ( 0 !== $errno || 200 !== $status ) {
			self::delete_temp_file( $tmp_path );
			return array(
				'ok'     => false,
				'status' => $status,
				'error'  => 0 !== $errno
					? ( '' !== $error ? $error : 'cURL error ' . $errno )
					: sprintf( 'R2 GET rejected with HTTP %d.', $status ),
			);
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Atomic move of verified temp file into final local attachment path.
		if ( ! rename( $tmp_path, $local_path ) ) {
			self::delete_temp_file( $tmp_path );
			return array(
				'ok'     => false,
				'status' => $status,
				'error'  => 'Failed to move downloaded file into destination path.',
			);
		}

		return array(
			'ok'     => true,
			'status' => 200,
			'error'  => '',
		);
	}

	/**
	 * Remove a temporary download file cleanly.
	 *
	 * @param string $tmp_path Temporary file path.
	 * @return void
	 */
	private static function delete_temp_file( string $tmp_path ): void {
		if ( ! file_exists( $tmp_path ) ) {
			return;
		}

		if ( function_exists( 'wp_delete_file' ) ) {
			wp_delete_file( $tmp_path );
			return;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Standalone test/early fallback cleanup for failed temp download.
		unlink( $tmp_path );
	}

	/**
	 * Execute a single non-body signed request (HEAD) using cURL.
	 *
	 * @param array<string, mixed> $signed  Signed request descriptor.
	 * @param bool                 $is_head Whether to send HEAD without body.
	 * @return array{status: int, error: string}
	 */
	private function execute_single_request( array $signed, bool $is_head ): array {
		if ( ! function_exists( 'curl_init' ) ) {
			return array(
				'status' => 0,
				'error'  => 'PHP cURL extension is required for R2 transfers.',
			);
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_init -- Signed S3 API call requires direct cURL options for HTTP/2 and streaming.
		$ch = curl_init( (string) $signed['url'] );
		if ( false === $ch ) {
			return array(
				'status' => 0,
				'error'  => 'Failed to initialize cURL handle.',
			);
		}

		$timeout = $this->config->timeout();

		try {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt_array -- Applying direct cURL options for S3 SigV4 request.
			curl_setopt_array(
				$ch,
				self::base_curl_options(
					(string) $signed['method'],
					self::format_header_lines( (array) $signed['headers'] ),
					$timeout,
					$is_head
				)
			);

			// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_exec -- Executing signed R2 S3 request.
			curl_exec( $ch );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_errno -- Inspecting cURL transport error status.
			$errno = curl_errno( $ch );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_error -- Reading human-readable cURL error message.
			$error = curl_error( $ch );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_getinfo -- Reading HTTP response status code.
			$status = (int) curl_getinfo( $ch, CURLINFO_RESPONSE_CODE );

			if ( 0 !== $errno ) {
				return array(
					'status' => $status,
					'error'  => '' !== $error ? $error : 'cURL error ' . $errno,
				);
			}

			return array(
				'status' => $status,
				'error'  => '',
			);
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_close -- Explicit handle cleanup for long-running CLI batches.
			curl_close( $ch );
		}
	}

	/**
	 * Execute a chunk of streaming PUT uploads via curl_multi.
	 *
	 * @param array<int, array<string, mixed>> $chunk Prepared PUT entries.
	 * @return array<string, array{ok: bool, status: int, error: string}>
	 */
	private function execute_put_chunk( array $chunk ): array {
		$results = array();
		// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_multi_init -- Parallel HTTP/2 S3 PUT batch via curl_multi.
		$multi       = curl_multi_init();
		$handles     = array();
		$file_stream = array();
		$timeout     = $this->config->timeout();

		try {
			foreach ( $chunk as $entry ) {
				$key    = (string) $entry['key'];
				$path   = (string) $entry['path'];
				$signed = (array) $entry['signed'];

				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Streaming file directly to cURL PUT prevents loading multi-MB images into PHP RAM.
				$fh = fopen( $path, 'rb' );
				if ( false === $fh ) {
					$results[ $key ] = array(
						'ok'     => false,
						'status' => 0,
						'error'  => 'Failed to open local file for streaming.',
					);
					continue;
				}

				// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_init -- Parallel HTTP/2 S3 PUT upload via curl_multi.
				$ch = curl_init( (string) $signed['url'] );
				if ( false === $ch ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closing opened file handle on cURL init failure.
					fclose( $fh );
					$results[ $key ] = array(
						'ok'     => false,
						'status' => 0,
						'error'  => 'Failed to initialize cURL handle.',
					);
					continue;
				}

				$headers   = self::format_header_lines( (array) $signed['headers'] );
				$headers[] = 'Expect:';

				$options = self::base_curl_options( 'PUT', $headers, $timeout, false ) + array(
					CURLOPT_UPLOAD     => true,
					CURLOPT_INFILE     => $fh,
					CURLOPT_INFILESIZE => (int) $entry['size'],
				);

				// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt_array -- Applying streaming PUT options.
				curl_setopt_array( $ch, $options );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_multi_add_handle -- Enqueueing streaming PUT handle into curl_multi batch.
				curl_multi_add_handle( $multi, $ch );

				$handles[ $key ]     = $ch;
				$file_stream[ $key ] = $fh;
			}

			if ( empty( $handles ) ) {
				return $results;
			}

			self::drain_multi_handle( $multi );

			foreach ( $handles as $key => $ch ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_errno -- Inspecting cURL transfer error.
				$errno = curl_errno( $ch );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_error -- Reading human-readable cURL transfer error.
				$error = curl_error( $ch );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_getinfo -- Reading HTTP status code from R2 response.
				$status = (int) curl_getinfo( $ch, CURLINFO_RESPONSE_CODE );

				if ( 0 !== $errno ) {
					$results[ $key ] = array(
						'ok'     => false,
						'status' => $status,
						'error'  => '' !== $error ? $error : 'cURL error ' . $errno,
					);
				} elseif ( in_array( $status, array( 200, 204 ), true ) ) {
					$results[ $key ] = array(
						'ok'     => true,
						'status' => $status,
						'error'  => '',
					);
				} else {
					$results[ $key ] = array(
						'ok'     => false,
						'status' => $status,
						'error'  => sprintf( 'R2 PUT rejected with HTTP %d.', $status ),
					);
				}
			}
		} finally {
			foreach ( $handles as $key => $ch ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_multi_remove_handle -- Removing completed handle from curl_multi batch.
				curl_multi_remove_handle( $multi, $ch );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_close -- Releasing handle cleanly.
				curl_close( $ch );
				if ( isset( $file_stream[ $key ] ) && is_resource( $file_stream[ $key ] ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closing streamed upload handle.
					fclose( $file_stream[ $key ] );
				}
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_multi_close -- Closing curl_multi batch handle.
			curl_multi_close( $multi );
		}

		return $results;
	}

	/**
	 * Execute a chunk of DELETE requests via curl_multi.
	 *
	 * @param array<int, array<string, mixed>> $chunk Prepared DELETE entries.
	 * @return array<string, array{ok: bool, status: int, error: string}>
	 */
	private function execute_delete_chunk( array $chunk ): array {
		$results = array();
		// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_multi_init -- Parallel HTTP/2 S3 DELETE batch via curl_multi.
		$multi   = curl_multi_init();
		$handles = array();
		$timeout = $this->config->timeout();

		try {
			foreach ( $chunk as $entry ) {
				$key    = (string) $entry['key'];
				$signed = (array) $entry['signed'];

				// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_init -- Parallel HTTP/2 S3 DELETE via curl_multi.
				$ch = curl_init( (string) $signed['url'] );
				if ( false === $ch ) {
					$results[ $key ] = array(
						'ok'     => false,
						'status' => 0,
						'error'  => 'Failed to initialize cURL handle.',
					);
					continue;
				}

				// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt_array -- Applying DELETE request options.
				curl_setopt_array(
					$ch,
					self::base_curl_options(
						'DELETE',
						self::format_header_lines( (array) $signed['headers'] ),
						$timeout,
						false
					)
				);

				// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_multi_add_handle -- Enqueueing DELETE handle into curl_multi batch.
				curl_multi_add_handle( $multi, $ch );
				$handles[ $key ] = $ch;
			}

			if ( empty( $handles ) ) {
				return $results;
			}

			self::drain_multi_handle( $multi );

			foreach ( $handles as $key => $ch ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_errno -- Inspecting cURL transfer error.
				$errno = curl_errno( $ch );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_error -- Reading human-readable cURL error.
				$error = curl_error( $ch );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_getinfo -- Reading HTTP status code from R2 response.
				$status = (int) curl_getinfo( $ch, CURLINFO_RESPONSE_CODE );

				if ( 0 !== $errno ) {
					$results[ $key ] = array(
						'ok'     => false,
						'status' => $status,
						'error'  => '' !== $error ? $error : 'cURL error ' . $errno,
					);
				} elseif ( in_array( $status, array( 200, 204, 404 ), true ) ) {
					$results[ $key ] = array(
						'ok'     => true,
						'status' => $status,
						'error'  => '',
					);
				} else {
					$results[ $key ] = array(
						'ok'     => false,
						'status' => $status,
						'error'  => sprintf( 'R2 DELETE rejected with HTTP %d.', $status ),
					);
				}
			}
		} finally {
			foreach ( $handles as $ch ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_multi_remove_handle -- Removing completed handle from curl_multi batch.
				curl_multi_remove_handle( $multi, $ch );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_close -- Releasing handle cleanly.
				curl_close( $ch );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_multi_close -- Closing curl_multi batch handle.
			curl_multi_close( $multi );
		}

		return $results;
	}

	/**
	 * Pump a curl_multi handle until all active transfers finish.
	 *
	 * @param CurlMultiHandle $multi Active curl_multi handle.
	 * @return void
	 */
	private static function drain_multi_handle( $multi ): void {
		$running = 0;

		do {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_multi_exec -- Pumping curl_multi HTTP/2 batch execution.
			$status = curl_multi_exec( $multi, $running );
			if ( $running > 0 ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_multi_select -- Waiting for socket activity in curl_multi batch.
				curl_multi_select( $multi, 0.2 );
			}
		} while ( $running > 0 && CURLM_OK === $status );
	}

	/**
	 * Build shared cURL options with strict TLS and HTTP/2 support.
	 *
	 * @param string   $method       HTTP method.
	 * @param string[] $header_lines Formatted HTTP header lines.
	 * @param int      $timeout      Timeout in seconds.
	 * @param bool     $nobody       Whether request expects no response body (HEAD).
	 * @return array<int, mixed>
	 */
	private static function base_curl_options( string $method, array $header_lines, int $timeout, bool $nobody ): array {
		$options = array(
			CURLOPT_CUSTOMREQUEST  => $method,
			CURLOPT_HTTPHEADER     => $header_lines,
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_HEADER         => false,
			CURLOPT_NOBODY         => $nobody,
			CURLOPT_TIMEOUT        => $timeout,
			CURLOPT_CONNECTTIMEOUT => min( 10, $timeout ),
			CURLOPT_SSL_VERIFYPEER => true,
			CURLOPT_SSL_VERIFYHOST => 2,
		);

		if ( defined( 'CURL_HTTP_VERSION_2TLS' ) ) {
			$options[ CURLOPT_HTTP_VERSION ] = CURL_HTTP_VERSION_2TLS;
		}

		return $options;
	}

	/**
	 * Convert associative header map into curl_setopt header strings.
	 *
	 * @param array<string, string> $headers Associative header map.
	 * @return string[]
	 */
	private static function format_header_lines( array $headers ): array {
		$lines = array();
		foreach ( $headers as $name => $value ) {
			$lines[] = $name . ': ' . $value;
		}

		return $lines;
	}

	/**
	 * Build an RFC 3986 sorted canonical query string for AWS SigV4.
	 *
	 * @param array<string, string> $query_params Raw query parameters.
	 * @return string
	 */
	private static function build_canonical_query_string( array $query_params ): string {
		if ( empty( $query_params ) ) {
			return '';
		}

		$encoded = array();
		foreach ( $query_params as $key => $value ) {
			$encoded[ rawurlencode( (string) $key ) ] = rawurlencode( (string) $value );
		}

		ksort( $encoded, SORT_STRING );

		$pairs = array();
		foreach ( $encoded as $key => $value ) {
			$pairs[] = $key . '=' . $value;
		}

		return implode( '&', $pairs );
	}

	/**
	 * Normalize whitespace in a header value according to SigV4 rules.
	 *
	 * @param string $value Raw header value.
	 * @return string
	 */
	private static function normalize_header_value( string $value ): string {
		$collapsed = (string) preg_replace( '/\s+/', ' ', trim( $value ) );

		return $collapsed;
	}

	/**
	 * Derive the binary AWS SigV4 signing key for Cloudflare R2.
	 *
	 * @param string $secret_access_key R2 Secret Access Key.
	 * @param string $date_stamp        UTC date in Ymd format.
	 * @return string Binary HMAC key.
	 */
	private static function derive_signing_key( string $secret_access_key, string $date_stamp ): string {
		$k_date    = hash_hmac( 'sha256', $date_stamp, 'AWS4' . $secret_access_key, true );
		$k_region  = hash_hmac( 'sha256', self::REGION, $k_date, true );
		$k_service = hash_hmac( 'sha256', self::SERVICE, $k_region, true );

		return hash_hmac( 'sha256', 'aws4_request', $k_service, true );
	}
}
