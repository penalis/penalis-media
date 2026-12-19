<?php
/**
 * Immutable configuration and environment write guard for Penalis Media.
 *
 * @package Penalis_Media
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Resolves and validates wp-config.php constants for Cloudflare R2 integration.
 */
final class Penalis_Media_Config {

	/**
	 * Valid write modes.
	 */
	public const WRITE_MODES = array( 'auto', 'read-only', 'force-write' );

	/**
	 * Default object key prefix inside the bucket.
	 */
	public const DEFAULT_PREFIX = 'wp-content/uploads';

	/**
	 * Default Cache-Control header value for uploaded objects.
	 */
	public const DEFAULT_CACHE_CONTROL = 'public, max-age=31536000, immutable';

	/**
	 * Default HTTP timeout in seconds.
	 */
	public const DEFAULT_TIMEOUT = 15;

	/**
	 * Master enable switch.
	 *
	 * @var bool
	 */
	private bool $enabled;

	/**
	 * Cloudflare Account ID.
	 *
	 * @var string
	 */
	private string $account_id;

	/**
	 * R2 bucket name.
	 *
	 * @var string
	 */
	private string $bucket;

	/**
	 * R2 S3 Access Key ID.
	 *
	 * @var string
	 */
	private string $access_key_id;

	/**
	 * R2 S3 Secret Access Key.
	 *
	 * @var string
	 */
	private string $secret_access_key;

	/**
	 * Public base URL (e.g. https://media.penalis.com) without trailing slash.
	 *
	 * @var string
	 */
	private string $public_url;

	/**
	 * Bucket object key prefix without leading/trailing slashes.
	 *
	 * @var string
	 */
	private string $prefix;

	/**
	 * Whether local files should be deleted after successful R2 offload.
	 *
	 * @var bool
	 */
	private bool $remove_local;

	/**
	 * Effective write mode policy ('auto', 'read-only', or 'force-write').
	 *
	 * @var string
	 */
	private string $write_mode;

	/**
	 * Cache-Control header applied on uploaded R2 objects.
	 *
	 * @var string
	 */
	private string $cache_control;

	/**
	 * Request timeout in seconds.
	 *
	 * @var int
	 */
	private int $timeout;

	/**
	 * Whether inline uploads URLs inside post_content should be rewritten at render time.
	 *
	 * @var bool
	 */
	private bool $rewrite_content;

	/**
	 * Attachment IDs whose local files must always be preserved (never pruned).
	 *
	 * @var int[]
	 */
	private array $keep_local_ids;

	/**
	 * WordPress environment type (e.g. 'production', 'staging', 'local').
	 *
	 * @var string
	 */
	private string $environment;

	/**
	 * Build configuration directly from wp-config.php constants.
	 *
	 * @return self
	 */
	public static function from_constants(): self {
		$settings = array(
			'enabled'           => defined( 'PENALIS_MEDIA_R2_ENABLED' ) ? (bool) PENALIS_MEDIA_R2_ENABLED : false,
			'account_id'        => defined( 'PENALIS_MEDIA_R2_ACCOUNT_ID' ) ? (string) PENALIS_MEDIA_R2_ACCOUNT_ID : '',
			'bucket'            => defined( 'PENALIS_MEDIA_R2_BUCKET' ) ? (string) PENALIS_MEDIA_R2_BUCKET : '',
			'access_key_id'     => defined( 'PENALIS_MEDIA_R2_ACCESS_KEY_ID' ) ? (string) PENALIS_MEDIA_R2_ACCESS_KEY_ID : '',
			'secret_access_key' => defined( 'PENALIS_MEDIA_R2_SECRET_ACCESS_KEY' ) ? (string) PENALIS_MEDIA_R2_SECRET_ACCESS_KEY : '',
			'public_url'        => defined( 'PENALIS_MEDIA_R2_PUBLIC_URL' ) ? (string) PENALIS_MEDIA_R2_PUBLIC_URL : '',
			'prefix'            => defined( 'PENALIS_MEDIA_R2_PREFIX' ) ? (string) PENALIS_MEDIA_R2_PREFIX : self::DEFAULT_PREFIX,
			'remove_local'      => defined( 'PENALIS_MEDIA_R2_REMOVE_LOCAL' ) ? (bool) PENALIS_MEDIA_R2_REMOVE_LOCAL : false,
			'write_mode'        => defined( 'PENALIS_MEDIA_R2_WRITE_MODE' ) ? (string) PENALIS_MEDIA_R2_WRITE_MODE : 'auto',
			'cache_control'     => defined( 'PENALIS_MEDIA_R2_CACHE_CONTROL' ) ? (string) PENALIS_MEDIA_R2_CACHE_CONTROL : self::DEFAULT_CACHE_CONTROL,
			'timeout'           => defined( 'PENALIS_MEDIA_R2_TIMEOUT' ) ? (int) PENALIS_MEDIA_R2_TIMEOUT : self::DEFAULT_TIMEOUT,
			'rewrite_content'   => defined( 'PENALIS_MEDIA_R2_REWRITE_CONTENT' ) ? (bool) PENALIS_MEDIA_R2_REWRITE_CONTENT : false,
			'keep_local_ids'    => defined( 'PENALIS_MEDIA_R2_KEEP_LOCAL_IDS' ) ? PENALIS_MEDIA_R2_KEEP_LOCAL_IDS : array(),
		);

		return new self( $settings );
	}

	/**
	 * Construct an immutable configuration instance.
	 *
	 * @param array<string, mixed> $settings Raw configuration values.
	 */
	public function __construct( array $settings = array() ) {
		$this->enabled           = ! empty( $settings['enabled'] );
		$this->account_id        = self::sanitize_account_id( (string) ( $settings['account_id'] ?? '' ) );
		$this->bucket            = self::sanitize_bucket( (string) ( $settings['bucket'] ?? '' ) );
		$this->access_key_id     = self::sanitize_secret( (string) ( $settings['access_key_id'] ?? '' ) );
		$this->secret_access_key = self::sanitize_secret( (string) ( $settings['secret_access_key'] ?? '' ) );
		$this->public_url        = self::sanitize_public_url( (string) ( $settings['public_url'] ?? '' ) );

		$raw_prefix   = array_key_exists( 'prefix', $settings ) ? (string) $settings['prefix'] : self::DEFAULT_PREFIX;
		$this->prefix = self::normalize_prefix( $raw_prefix );

		$this->remove_local = ! empty( $settings['remove_local'] );

		$raw_mode         = strtolower( trim( (string) ( $settings['write_mode'] ?? 'auto' ) ) );
		$this->write_mode = in_array( $raw_mode, self::WRITE_MODES, true ) ? $raw_mode : 'auto';

		$raw_cache_control   = str_replace( array( "\r", "\n" ), '', trim( (string) ( $settings['cache_control'] ?? self::DEFAULT_CACHE_CONTROL ) ) );
		$this->cache_control = '' !== $raw_cache_control ? $raw_cache_control : self::DEFAULT_CACHE_CONTROL;

		$raw_timeout   = isset( $settings['timeout'] ) ? (int) $settings['timeout'] : self::DEFAULT_TIMEOUT;
		$this->timeout = max( 3, min( 120, $raw_timeout ) );

		$this->rewrite_content = ! empty( $settings['rewrite_content'] );
		$this->keep_local_ids  = self::parse_attachment_id_list( $settings['keep_local_ids'] ?? array() );

		$raw_env = isset( $settings['environment'] ) ? trim( (string) $settings['environment'] ) : '';
		if ( '' === $raw_env ) {
			$raw_env = function_exists( 'wp_get_environment_type' ) ? (string) wp_get_environment_type() : 'production';
		}
		$this->environment = strtolower( trim( $raw_env ) );
	}

	/**
	 * Whether R2 integration is enabled.
	 *
	 * @return bool
	 */
	public function is_enabled(): bool {
		return $this->enabled;
	}

	/**
	 * Get the Cloudflare account ID.
	 *
	 * @return string
	 */
	public function account_id(): string {
		return $this->account_id;
	}

	/**
	 * Get the target R2 bucket name.
	 *
	 * @return string
	 */
	public function bucket(): string {
		return $this->bucket;
	}

	/**
	 * Get the R2 S3 Access Key ID.
	 *
	 * @return string
	 */
	public function access_key_id(): string {
		return $this->access_key_id;
	}

	/**
	 * Get the R2 S3 Secret Access Key.
	 *
	 * @return string
	 */
	public function secret_access_key(): string {
		return $this->secret_access_key;
	}

	/**
	 * Get the validated public base URL without trailing slash.
	 *
	 * @return string
	 */
	public function public_url(): string {
		return $this->public_url;
	}

	/**
	 * Get the normalized bucket prefix without leading/trailing slashes.
	 *
	 * @return string
	 */
	public function prefix(): string {
		return $this->prefix;
	}

	/**
	 * Whether local file removal is requested by configuration.
	 *
	 * @return bool
	 */
	public function remove_local_requested(): bool {
		return $this->remove_local;
	}

	/**
	 * Get the configured write mode policy.
	 *
	 * @return string
	 */
	public function write_mode(): string {
		return $this->write_mode;
	}

	/**
	 * Get the Cache-Control header applied on uploaded objects.
	 *
	 * @return string
	 */
	public function cache_control(): string {
		return $this->cache_control;
	}

	/**
	 * Get the clamped HTTP request timeout in seconds.
	 *
	 * @return int
	 */
	public function timeout(): int {
		return $this->timeout;
	}

	/**
	 * Get the detected WordPress environment type.
	 *
	 * @return string
	 */
	public function environment(): string {
		return $this->environment;
	}

	/**
	 * Get attachment IDs configured to always retain local copies.
	 *
	 * @return int[]
	 */
	public function keep_local_ids(): array {
		return $this->keep_local_ids;
	}

	/**
	 * Check whether an attachment ID is protected from local file removal.
	 *
	 * @param int $attachment_id Attachment post ID.
	 * @return bool
	 */
	public function should_keep_local_attachment( int $attachment_id ): bool {
		return $attachment_id > 0 && in_array( $attachment_id, $this->keep_local_ids, true );
	}

	/**
	 * Parse a comma/whitespace-separated string, array, or integer into unique sorted positive attachment IDs.
	 *
	 * @param mixed $raw Raw ID list from wp-config.php constant or WP-CLI option.
	 * @return int[]
	 */
	public static function parse_attachment_id_list( $raw ): array {
		$tokens = array();

		if ( is_array( $raw ) ) {
			$tokens = $raw;
		} elseif ( is_int( $raw ) ) {
			$tokens = array( $raw );
		} elseif ( is_string( $raw ) && '' !== trim( $raw ) ) {
			$split  = preg_split( '/[\s,]+/', trim( $raw ) );
			$tokens = is_array( $split ) ? $split : array();
		}

		$ids = array();
		foreach ( $tokens as $token ) {
			if ( is_int( $token ) ) {
				$value = $token;
			} elseif ( is_string( $token ) && 1 === preg_match( '/^\d+$/', trim( $token ) ) ) {
				$value = (int) trim( $token );
			} else {
				continue;
			}

			if ( $value > 0 ) {
				$ids[ $value ] = $value;
			}
		}

		$result = array_values( $ids );
		sort( $result, SORT_NUMERIC );

		return $result;
	}

	/**
	 * Whether all required S3 API credentials and bucket settings are present.
	 *
	 * @return bool
	 */
	public function has_credentials(): bool {
		return '' !== $this->account_id
			&& '' !== $this->bucket
			&& '' !== $this->access_key_id
			&& '' !== $this->secret_access_key;
	}

	/**
	 * Whether public media URL rewriting is permitted (safe in read-only mode without API keys).
	 *
	 * @return bool
	 */
	public function can_rewrite_urls(): bool {
		return $this->enabled && '' !== $this->public_url;
	}

	/**
	 * Whether inline upload URLs inside post_content should be rewritten on render.
	 *
	 * @return bool
	 */
	public function rewrite_content_urls(): bool {
		return $this->can_rewrite_urls() && $this->rewrite_content;
	}

	/**
	 * Whether R2 write operations (PUT/DELETE) are allowed under the environment guard.
	 *
	 * @return bool
	 */
	public function can_write(): bool {
		if ( ! $this->enabled || ! $this->has_credentials() ) {
			return false;
		}

		if ( 'read-only' === $this->write_mode ) {
			return false;
		}

		if ( 'force-write' === $this->write_mode ) {
			return true;
		}

		return 'production' === $this->environment;
	}

	/**
	 * Whether local files may safely be removed after successful R2 upload.
	 *
	 * @return bool
	 */
	public function should_remove_local(): bool {
		return $this->can_write() && $this->remove_local;
	}

	/**
	 * Human-readable English explanation of the current write guard state.
	 *
	 * @return string
	 */
	public function write_guard_reason(): string {
		if ( ! $this->enabled ) {
			return 'R2 integration is disabled via PENALIS_MEDIA_R2_ENABLED.';
		}

		if ( ! $this->has_credentials() ) {
			return 'Missing required R2 account ID, bucket, or API credentials.';
		}

		if ( 'read-only' === $this->write_mode ) {
			return 'Write operations are blocked because PENALIS_MEDIA_R2_WRITE_MODE is set to read-only.';
		}

		if ( 'force-write' === $this->write_mode ) {
			return 'Write operations are enabled via force-write mode.';
		}

		if ( 'production' !== $this->environment ) {
			return sprintf(
				'Write operations are blocked in non-production environment (%s) under auto guard.',
				$this->environment
			);
		}

		return 'Write operations are enabled in production environment.';
	}

	/**
	 * Get the R2 S3 API endpoint hostname.
	 *
	 * @return string
	 */
	public function endpoint_host(): string {
		if ( '' === $this->account_id ) {
			return '';
		}

		return $this->account_id . '.r2.cloudflarestorage.com';
	}

	/**
	 * Get the R2 S3 API endpoint base URL.
	 *
	 * @return string
	 */
	public function endpoint_base_url(): string {
		$host = $this->endpoint_host();

		return '' !== $host ? 'https://' . $host : '';
	}

	/**
	 * Build a safe bucket object key from a relative uploads path.
	 *
	 * Rejects empty paths, current-directory dots, and parent-directory traversal (`..`).
	 *
	 * @param string      $relative_path   Path relative to uploads directory (e.g. '2026/12/senja.jpg').
	 * @param string|null $prefix_override Optional explicit bucket prefix instead of configured prefix.
	 * @return string Full object key inside the bucket, or empty string if invalid.
	 */
	public function object_key( string $relative_path, ?string $prefix_override = null ): string {
		$normalized = str_replace( '\\', '/', trim( $relative_path ) );
		$normalized = trim( $normalized, '/' );

		if ( '' === $normalized ) {
			return '';
		}

		$segments = explode( '/', $normalized );
		$clean    = array();

		foreach ( $segments as $segment ) {
			if ( '' === $segment || '.' === $segment || '..' === $segment ) {
				return '';
			}
			$clean[] = $segment;
		}

		$clean_relative = implode( '/', $clean );
		$target_prefix  = null !== $prefix_override
			? self::normalize_prefix( $prefix_override )
			: $this->prefix;

		if ( '' === $target_prefix ) {
			return $clean_relative;
		}

		return $target_prefix . '/' . $clean_relative;
	}

	/**
	 * Build the public CDN URL for a relative uploads path.
	 *
	 * @param string      $relative_path   Path relative to uploads directory.
	 * @param string|null $prefix_override Optional explicit bucket prefix instead of configured prefix.
	 * @return string Public URL or empty string when URL rewriting is disabled or path is invalid.
	 */
	public function public_object_url( string $relative_path, ?string $prefix_override = null ): string {
		if ( ! $this->can_rewrite_urls() ) {
			return '';
		}

		$key = $this->object_key( $relative_path, $prefix_override );
		if ( '' === $key ) {
			return '';
		}

		$encoded_segments = array_map( 'rawurlencode', explode( '/', $key ) );

		return $this->public_url . '/' . implode( '/', $encoded_segments );
	}

	/**
	 * Check whether saved R2 attachment metadata matches the configured bucket and prefix.
	 *
	 * @param array<string, mixed> $meta_data Recorded `_penalis_media_r2` metadata array.
	 * @return bool
	 */
	public function matches_storage_target( array $meta_data ): bool {
		if ( ! $this->matches_bucket_for_read( $meta_data ) ) {
			return false;
		}

		if ( ! array_key_exists( 'prefix', $meta_data ) ) {
			return false;
		}

		return self::normalize_prefix( (string) $meta_data['prefix'] ) === $this->prefix;
	}

	/**
	 * Check whether saved R2 attachment metadata belongs to the active bucket when reading/rewriting URLs.
	 *
	 * In local read-only mode `PENALIS_MEDIA_R2_BUCKET` may be unset while `PUBLIC_URL` is configured,
	 * so any non-empty recorded bucket is accepted unless an explicit bucket mismatch is configured.
	 *
	 * @param array<string, mixed> $meta_data Recorded `_penalis_media_r2` metadata array.
	 * @return bool
	 */
	public function matches_bucket_for_read( array $meta_data ): bool {
		$saved_bucket = self::sanitize_bucket( (string) ( $meta_data['bucket'] ?? '' ) );
		if ( '' === $saved_bucket ) {
			return false;
		}

		if ( '' === $this->bucket ) {
			return true;
		}

		return $saved_bucket === $this->bucket;
	}

	/**
	 * Return a safe diagnostics summary with secrets masked or omitted.
	 *
	 * @return array<string, mixed>
	 */
	public function redacted_summary(): array {
		return array(
			'enabled'                => $this->enabled,
			'environment'            => $this->environment,
			'write_mode'             => $this->write_mode,
			'has_credentials'        => $this->has_credentials(),
			'can_rewrite_urls'       => $this->can_rewrite_urls(),
			'can_write'              => $this->can_write(),
			'write_guard_reason'     => $this->write_guard_reason(),
			'remove_local_requested' => $this->remove_local,
			'should_remove_local'    => $this->should_remove_local(),
			'keep_local_ids'         => $this->keep_local_ids,
			'account_id'             => $this->account_id,
			'bucket'                 => $this->bucket,
			'access_key_id_masked'   => self::mask_secret( $this->access_key_id ),
			'has_secret_key'         => '' !== $this->secret_access_key,
			'public_url'             => $this->public_url,
			'rewrite_content'        => $this->rewrite_content_urls(),
			'prefix'                 => $this->prefix,
			'cache_control'          => $this->cache_control,
			'timeout'                => $this->timeout,
		);
	}

	/**
	 * Sanitize the Cloudflare Account ID.
	 *
	 * @param string $value Raw value.
	 * @return string
	 */
	private static function sanitize_account_id( string $value ): string {
		return (string) preg_replace( '/[^a-zA-Z0-9_-]/', '', trim( $value ) );
	}

	/**
	 * Sanitize the R2 bucket name to lowercase DNS-safe characters.
	 *
	 * @param string $value Raw value.
	 * @return string
	 */
	private static function sanitize_bucket( string $value ): string {
		return (string) preg_replace( '/[^a-z0-9.-]/', '', strtolower( trim( $value ) ) );
	}

	/**
	 * Trim whitespace and strip control newlines from secret tokens.
	 *
	 * @param string $value Raw value.
	 * @return string
	 */
	private static function sanitize_secret( string $value ): string {
		return str_replace( array( "\r", "\n" ), '', trim( $value ) );
	}

	/**
	 * Validate and normalize the public base URL.
	 *
	 * @param string $value Raw URL.
	 * @return string
	 */
	private static function sanitize_public_url( string $value ): string {
		$trimmed = rtrim( trim( $value ), '/' );
		if ( '' === $trimmed ) {
			return '';
		}

		if ( false === filter_var( $trimmed, FILTER_VALIDATE_URL ) ) {
			return '';
		}

		$parsed = function_exists( 'wp_parse_url' ) ? wp_parse_url( $trimmed ) : parse_url( $trimmed ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Fallback only when running standalone unit tests without WordPress loaded.
		if ( ! is_array( $parsed ) || empty( $parsed['scheme'] ) || empty( $parsed['host'] ) ) {
			return '';
		}

		$scheme = strtolower( (string) $parsed['scheme'] );
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
			return '';
		}

		return $trimmed;
	}

	/**
	 * Normalize a bucket prefix path.
	 *
	 * @param string $value Raw prefix.
	 * @return string
	 */
	private static function normalize_prefix( string $value ): string {
		$normalized = str_replace( '\\', '/', trim( $value ) );
		$normalized = (string) preg_replace( '#/+#', '/', $normalized );

		return trim( $normalized, '/' );
	}

	/**
	 * Mask a non-empty secret identifier for diagnostics output.
	 *
	 * @param string $value Secret identifier.
	 * @return string
	 */
	private static function mask_secret( string $value ): string {
		if ( '' === $value ) {
			return '';
		}

		$length = strlen( $value );
		if ( $length <= 8 ) {
			return '****';
		}

		return substr( $value, 0, 4 ) . '...' . substr( $value, -4 );
	}
}
