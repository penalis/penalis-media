<?php
/**
 * Standalone plain-PHP unit tests for Penalis Media (Config & R2 Client).
 *
 * Run via: `php tests/run-tests.php`
 *
 * @package Penalis_Media
 */

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/../' );
if ( ! defined( 'MINUTE_IN_SECONDS' ) ) {
	define( 'MINUTE_IN_SECONDS', 60 );
}

$GLOBALS['pm_test_env']       = 'local';
$GLOBALS['pm_test_uploads']   = array(
	'basedir' => sys_get_temp_dir(),
	'baseurl' => 'https://penalis.com/wp-content/uploads',
	'error'   => false,
);
$GLOBALS['pm_test_post_meta'] = array();
$GLOBALS['pm_test_cron']      = array();

if ( ! function_exists( 'wp_get_environment_type' ) ) {
	function wp_get_environment_type(): string {
		return (string) $GLOBALS['pm_test_env'];
	}
}

if ( ! function_exists( 'wp_parse_url' ) ) {
	function wp_parse_url( string $url, int $component = -1 ) {
		return parse_url( $url, $component );
	}
}

if ( ! function_exists( '__' ) ) {
	function __( string $text, string $domain = 'default' ): string {
		unset( $domain );
		return $text;
	}
}

if ( ! function_exists( 'wp_upload_dir' ) ) {
	function wp_upload_dir(): array {
		return $GLOBALS['pm_test_uploads'];
	}
}

if ( ! function_exists( 'get_post_meta' ) ) {
	function get_post_meta( int $post_id, string $key = '', bool $single = false ) {
		unset( $single );
		return $GLOBALS['pm_test_post_meta'][ $post_id ][ $key ] ?? '';
	}
}

if ( ! function_exists( 'update_post_meta' ) ) {
	function update_post_meta( int $post_id, string $meta_key, $meta_value ): bool {
		if ( ! isset( $GLOBALS['pm_test_post_meta'][ $post_id ] ) ) {
			$GLOBALS['pm_test_post_meta'][ $post_id ] = array();
		}
		$GLOBALS['pm_test_post_meta'][ $post_id ][ $meta_key ] = $meta_value;
		return true;
	}
}

if ( ! function_exists( 'delete_post_meta' ) ) {
	function delete_post_meta( int $post_id, string $meta_key ): bool {
		unset( $GLOBALS['pm_test_post_meta'][ $post_id ][ $meta_key ] );
		return true;
	}
}

if ( ! function_exists( 'wp_delete_file' ) ) {
	function wp_delete_file( string $file ): void {
		if ( file_exists( $file ) ) {
			@unlink( $file );
		}
	}
}

if ( ! function_exists( 'wp_mkdir_p' ) ) {
	function wp_mkdir_p( string $target ): bool {
		if ( is_dir( $target ) ) {
			return true;
		}
		return mkdir( $target, 0775, true );
	}
}

if ( ! function_exists( 'get_posts' ) ) {
	function get_posts( array $args = array() ): array {
		$target_status = '';
		if ( ! empty( $args['meta_query'][0]['key'] ) && Penalis_Media_Offloader::META_STATUS === $args['meta_query'][0]['key'] ) {
			$target_status = (string) ( $args['meta_query'][0]['value'] ?? '' );
		}
		$ids = array();
		foreach ( $GLOBALS['pm_test_post_meta'] as $post_id => $meta_map ) {
			if ( '' === $target_status || ( (string) ( $meta_map[ Penalis_Media_Offloader::META_STATUS ] ?? '' ) === $target_status ) ) {
				$ids[] = (int) $post_id;
			}
		}
		sort( $ids );
		$limit  = isset( $args['posts_per_page'] ) ? (int) $args['posts_per_page'] : 10;
		$offset = isset( $args['offset'] ) ? max( 0, (int) $args['offset'] ) : 0;
		if ( $offset <= 0 && ! empty( $args['paged'] ) && (int) $args['paged'] > 1 ) {
			$offset = ( (int) $args['paged'] - 1 ) * max( 1, $limit );
		}
		return array_slice( $ids, $offset, max( 1, $limit ) );
	}
}

if ( ! function_exists( 'wp_next_scheduled' ) ) {
	function wp_next_scheduled( string $hook ) {
		return $GLOBALS['pm_test_cron'][ $hook ] ?? false;
	}
}

if ( ! function_exists( 'wp_schedule_single_event' ) ) {
	function wp_schedule_single_event( int $timestamp, string $hook ): bool {
		$GLOBALS['pm_test_cron'][ $hook ] = $timestamp;
		return true;
	}
}

if ( ! function_exists( 'esc_html' ) ) {
	function esc_html( string $text ): string {
		return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' );
	}
}

if ( ! function_exists( 'esc_attr' ) ) {
	function esc_attr( string $text ): string {
		return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' );
	}
}

if ( ! function_exists( 'esc_url' ) ) {
	function esc_url( string $url ): string {
		return $url;
	}
}

require_once __DIR__ . '/../includes/class-config.php';
require_once __DIR__ . '/../includes/class-storage-client.php';
require_once __DIR__ . '/../includes/class-r2-client.php';
require_once __DIR__ . '/../includes/class-offloader.php';
require_once __DIR__ . '/../includes/class-url-rewriter.php';
require_once __DIR__ . '/../includes/class-admin.php';

$pm_assertions = 0;

function pm_assert_true( bool $condition, string $message ): void {
	global $pm_assertions;
	++$pm_assertions;
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL: {$message}\n" );
		exit( 1 );
	}
}

function pm_assert_same( $expected, $actual, string $message ): void {
	global $pm_assertions;
	++$pm_assertions;
	if ( $expected !== $actual ) {
		fwrite(
			STDERR,
			sprintf(
				"FAIL: %s\n  Expected: %s\n  Actual:   %s\n",
				$message,
				var_export( $expected, true ),
				var_export( $actual, true )
			)
		);
		exit( 1 );
	}
}

// -----------------------------------------------------------------------------
// 1. Penalis_Media_Config: Defaults & sanitization
// -----------------------------------------------------------------------------
$default_cfg = new Penalis_Media_Config();
pm_assert_same( false, $default_cfg->is_enabled(), 'Default enabled is false' );
pm_assert_same( 'wp-content/uploads', $default_cfg->prefix(), 'Default prefix is wp-content/uploads' );
pm_assert_same( 'auto', $default_cfg->write_mode(), 'Default write mode is auto' );
pm_assert_same( 15, $default_cfg->timeout(), 'Default timeout is 15' );
pm_assert_same( 'public, max-age=31536000, immutable', $default_cfg->cache_control(), 'Default cache-control' );
pm_assert_same( false, $default_cfg->remove_local_requested(), 'Default remove_local is false' );
pm_assert_same( false, $default_cfg->has_credentials(), 'Default has_credentials is false' );
pm_assert_same( false, $default_cfg->can_rewrite_urls(), 'Default can_rewrite_urls is false' );
pm_assert_same( false, $default_cfg->can_write(), 'Default can_write is false' );
pm_assert_same( 'local', $default_cfg->environment(), 'Falls back to wp_get_environment_type()' );

$sanitized_cfg = new Penalis_Media_Config(
	array(
		'enabled'       => true,
		'account_id'    => '  acc_123!@#  ',
		'bucket'        => 'Penalis-Media/Extra',
		'public_url'    => 'https://media.penalis.com///',
		'prefix'        => '/wp-content\\uploads//',
		'write_mode'    => 'INVALID_MODE',
		'cache_control' => "  max-age=3600\r\n",
		'timeout'       => 999,
		'environment'   => 'Production',
	)
);
pm_assert_same( 'acc_123', $sanitized_cfg->account_id(), 'Account ID strips unsafe characters' );
pm_assert_same( 'penalis-mediaextra', $sanitized_cfg->bucket(), 'Bucket lowercases and strips invalid characters' );
pm_assert_same( 'https://media.penalis.com', $sanitized_cfg->public_url(), 'Public URL trims trailing slashes' );
pm_assert_same( 'wp-content/uploads', $sanitized_cfg->prefix(), 'Prefix normalizes slashes' );
pm_assert_same( 'auto', $sanitized_cfg->write_mode(), 'Invalid write mode falls back to auto' );
pm_assert_same( 'max-age=3600', $sanitized_cfg->cache_control(), 'Cache-Control strips CR/LF' );
pm_assert_same( 120, $sanitized_cfg->timeout(), 'Timeout clamps upper bound to 120' );
pm_assert_same( 'production', $sanitized_cfg->environment(), 'Environment lowercases' );

$bad_url_cfg = new Penalis_Media_Config(
	array(
		'enabled'    => true,
		'public_url' => 'ftp://media.penalis.com',
		'timeout'    => 1,
		'prefix'     => '',
	)
);
pm_assert_same( '', $bad_url_cfg->public_url(), 'Non-HTTP/HTTPS public_url is rejected' );
pm_assert_same( false, $bad_url_cfg->can_rewrite_urls(), 'Invalid public_url disables URL rewriting' );
pm_assert_same( 3, $bad_url_cfg->timeout(), 'Timeout clamps lower bound to 3' );
pm_assert_same( '', $bad_url_cfg->prefix(), 'Explicit empty prefix is preserved' );

// -----------------------------------------------------------------------------
// 2. Penalis_Media_Config: Object keys, traversal rejection & URL encoding
// -----------------------------------------------------------------------------
$readonly_cfg = new Penalis_Media_Config(
	array(
		'enabled'    => true,
		'public_url' => 'https://media.penalis.com/',
		'write_mode' => 'read-only',
	)
);
pm_assert_same( true, $readonly_cfg->can_rewrite_urls(), 'Read-only URL rewriting works without API credentials' );
pm_assert_same( false, $readonly_cfg->can_write(), 'Read-only config cannot write' );
pm_assert_same( 'wp-content/uploads/2026/12/senja.jpg', $readonly_cfg->object_key( '/2026\\12/senja.jpg' ), 'Object key normalizes and prepends prefix' );
pm_assert_same( '', $readonly_cfg->object_key( '../secret.jpg' ), 'Rejects parent traversal' );
pm_assert_same( '', $readonly_cfg->object_key( '2026/../secret.jpg' ), 'Rejects nested parent traversal' );
pm_assert_same( '', $readonly_cfg->object_key( './2026/foto.jpg' ), 'Rejects dot segments' );
pm_assert_same( '', $readonly_cfg->object_key( '/' ), 'Rejects empty path' );
pm_assert_same(
	'https://media.penalis.com/wp-content/uploads/2026/12/foto%20senja%20%281%29.jpg',
	$readonly_cfg->public_object_url( '2026/12/foto senja (1).jpg' ),
	'Public URL RFC 3986 encodes segments'
);
pm_assert_same( '', $readonly_cfg->public_object_url( '../secret.jpg' ), 'Invalid relative path returns empty public URL' );

// -----------------------------------------------------------------------------
// 3. Penalis_Media_Config: Write mode x Environment matrix & Redacted summary
// -----------------------------------------------------------------------------
$base_creds = array(
	'enabled'           => true,
	'account_id'        => 'e66f4952ff32d30e2ea01fefd777e6e8',
	'bucket'            => 'penalis-media',
	'access_key_id'     => 'AKIA1234567890ABCD',
	'secret_access_key' => 'super-secret-value-xyz',
	'public_url'        => 'https://media.penalis.com',
	'remove_local'      => true,
);

$matrix = array(
	array( 'auto', 'local', false ),
	array( 'auto', 'staging', false ),
	array( 'auto', 'production', true ),
	array( 'read-only', 'production', false ),
	array( 'force-write', 'local', true ),
	array( 'force-write', 'staging', true ),
);

foreach ( $matrix as $case ) {
	list( $mode, $env, $expected_write ) = $case;
	$cfg = new Penalis_Media_Config(
		array_merge(
			$base_creds,
			array(
				'write_mode'  => $mode,
				'environment' => $env,
			)
		)
	);
	pm_assert_same( $expected_write, $cfg->can_write(), "can_write() for {$mode} in {$env}" );
	pm_assert_same( $expected_write, $cfg->should_remove_local(), "should_remove_local() for {$mode} in {$env}" );
}

$summary = ( new Penalis_Media_Config( $base_creds + array( 'environment' => 'local' ) ) )->redacted_summary();
pm_assert_same( 'AKIA...ABCD', $summary['access_key_id_masked'], 'Redacted summary masks access_key_id' );
pm_assert_same( true, $summary['has_secret_key'], 'Redacted summary exposes boolean has_secret_key' );
pm_assert_true( ! array_key_exists( 'secret_access_key', $summary ), 'Redacted summary omits raw secret_access_key' );

// -----------------------------------------------------------------------------
// 4. Penalis_Media_Config: from_constants()
// -----------------------------------------------------------------------------
define( 'PENALIS_MEDIA_R2_ENABLED', true );
define( 'PENALIS_MEDIA_R2_ACCOUNT_ID', 'acct_const' );
define( 'PENALIS_MEDIA_R2_BUCKET', 'penalis-media-dev' );
define( 'PENALIS_MEDIA_R2_ACCESS_KEY_ID', 'KEY123456789' );
define( 'PENALIS_MEDIA_R2_SECRET_ACCESS_KEY', 'SECRET123456789' );
define( 'PENALIS_MEDIA_R2_PUBLIC_URL', 'https://media-dev.penalis.com/' );
define( 'PENALIS_MEDIA_R2_PREFIX', 'uploads-prefix' );
define( 'PENALIS_MEDIA_R2_REMOVE_LOCAL', false );
define( 'PENALIS_MEDIA_R2_WRITE_MODE', 'force-write' );
define( 'PENALIS_MEDIA_R2_TIMEOUT', 20 );

$const_cfg = Penalis_Media_Config::from_constants();
pm_assert_same( true, $const_cfg->is_enabled(), 'from_constants reads ENABLED' );
pm_assert_same( 'penalis-media-dev', $const_cfg->bucket(), 'from_constants reads BUCKET' );
pm_assert_same( 'https://media-dev.penalis.com', $const_cfg->public_url(), 'from_constants reads PUBLIC_URL' );
pm_assert_same( 'uploads-prefix', $const_cfg->prefix(), 'from_constants reads PREFIX' );
pm_assert_same( 20, $const_cfg->timeout(), 'from_constants reads TIMEOUT' );
pm_assert_same( true, $const_cfg->can_write(), 'from_constants respects force-write' );

// -----------------------------------------------------------------------------
// 5. Penalis_Media_R2_Client: URI encoding & SigV4 deterministic signing
// -----------------------------------------------------------------------------
pm_assert_same(
	'wp-content/uploads/2026/12/foto%20%231%20%28final%29%2B.jpg',
	Penalis_Media_R2_Client::encode_uri_path( '/wp-content\\uploads/2026/12/foto #1 (final)+.jpg/' ),
	'encode_uri_path preserves slashes and RFC 3986 encodes segments'
);

$sig_cfg = new Penalis_Media_Config(
	array(
		'enabled'           => true,
		'account_id'        => '1234567890abcdef',
		'bucket'            => 'penalis-media',
		'access_key_id'     => 'TESTACCESSKEY',
		'secret_access_key' => 'TESTSECRETKEY',
		'environment'       => 'production',
	)
);
$client  = new Penalis_Media_R2_Client( $sig_cfg );

$fixed_ts = 1700000000; // 2023-11-14T22:13:20Z.
$signed   = $client->build_signed_request(
	'PUT',
	'wp-content/uploads/2026/12/foto senja.jpg',
	'abc123def456',
	array(
		'Content-Type'  => ' image/jpeg ',
		'Cache-Control' => "public,   max-age=3600",
	),
	array(
		'z' => 'last',
		'a' => 'first value',
	),
	$fixed_ts
);

pm_assert_same(
	'https://1234567890abcdef.r2.cloudflarestorage.com/penalis-media/wp-content/uploads/2026/12/foto%20senja.jpg?a=first%20value&z=last',
	$signed['url'],
	'Signed URL encodes key and sorts query params'
);
pm_assert_same( '20231114T221320Z', $signed['amz_date'], 'Signed amz_date matches UTC timestamp' );

$expected_canonical_request = implode(
	"\n",
	array(
		'PUT',
		'/penalis-media/wp-content/uploads/2026/12/foto%20senja.jpg',
		'a=first%20value&z=last',
		"cache-control:public, max-age=3600\ncontent-type:image/jpeg\nhost:1234567890abcdef.r2.cloudflarestorage.com\nx-amz-content-sha256:abc123def456\nx-amz-date:20231114T221320Z\n",
		'cache-control;content-type;host;x-amz-content-sha256;x-amz-date',
		'abc123def456',
	)
);
pm_assert_same( $expected_canonical_request, $signed['canonical_request'], 'Canonical request matches AWS SigV4 spec' );

$expected_sts = implode(
	"\n",
	array(
		'AWS4-HMAC-SHA256',
		'20231114T221320Z',
		'20231114/auto/s3/aws4_request',
		hash( 'sha256', $expected_canonical_request ),
	)
);
pm_assert_same( $expected_sts, $signed['string_to_sign'], 'String to sign matches AWS SigV4 spec' );

$k_date    = hash_hmac( 'sha256', '20231114', 'AWS4TESTSECRETKEY', true );
$k_region  = hash_hmac( 'sha256', 'auto', $k_date, true );
$k_service = hash_hmac( 'sha256', 's3', $k_region, true );
$k_signing = hash_hmac( 'sha256', 'aws4_request', $k_service, true );
$expected_sig = hash_hmac( 'sha256', $expected_sts, $k_signing );
$expected_auth = "AWS4-HMAC-SHA256 Credential=TESTACCESSKEY/20231114/auto/s3/aws4_request, SignedHeaders=cache-control;content-type;host;x-amz-content-sha256;x-amz-date, Signature={$expected_sig}";

pm_assert_same( $expected_auth, $signed['authorization'], 'Authorization header matches derived HMAC-SHA256 signature' );
pm_assert_same( $expected_auth, $signed['headers']['authorization'], 'Headers map includes authorization' );

$bucket_head = $client->build_signed_request( 'HEAD', '', Penalis_Media_R2_Client::EMPTY_PAYLOAD_SHA256, array(), array(), $fixed_ts );
pm_assert_same( 'https://1234567890abcdef.r2.cloudflarestorage.com/penalis-media', $bucket_head['url'], 'Bucket root HEAD targets bucket URI' );

// -----------------------------------------------------------------------------
// 6. Penalis_Media_R2_Client: Write guard blocks network mutations & MIME detect
// -----------------------------------------------------------------------------
$blocked_cfg = new Penalis_Media_Config(
	array_merge(
		$base_creds,
		array(
			'write_mode'  => 'auto',
			'environment' => 'local',
		)
	)
);
$blocked_client = new Penalis_Media_R2_Client( $blocked_cfg );

$tmp_file = tempnam( sys_get_temp_dir(), 'pm-test-' );
pm_assert_true( is_string( $tmp_file ) && '' !== $tmp_file, 'Created temp test file' );
file_put_contents( $tmp_file, 'dummy-image-bytes' );

$put_res = $blocked_client->put_object( 'wp-content/uploads/2026/12/test.jpg', $tmp_file );
pm_assert_same( false, $put_res['ok'], 'Blocked put_object returns ok=false without network' );
pm_assert_same( 0, $put_res['status'], 'Blocked put_object returns status=0' );
pm_assert_true( false !== strpos( $put_res['error'], 'non-production' ), 'Blocked put_object explains environment guard' );

$batch_put_res = $blocked_client->put_batch(
	array(
		array(
			'key'  => 'wp-content/uploads/2026/12/a.jpg',
			'path' => $tmp_file,
		),
	)
);
pm_assert_same( false, $batch_put_res['wp-content/uploads/2026/12/a.jpg']['ok'], 'Blocked put_batch returns ok=false' );

$del_res = $blocked_client->delete_object( 'wp-content/uploads/2026/12/test.jpg' );
pm_assert_same( false, $del_res['ok'], 'Blocked delete_object returns ok=false without network' );
pm_assert_same( 0, $del_res['status'], 'Blocked delete_object returns status=0' );

@unlink( $tmp_file );

pm_assert_same( 'image/jpeg', Penalis_Media_R2_Client::detect_content_type( '/tmp/photo.JPG' ), 'Detects JPEG' );
pm_assert_same( 'image/webp', Penalis_Media_R2_Client::detect_content_type( '/tmp/photo.webp' ), 'Detects WebP' );
pm_assert_same( 'image/svg+xml', Penalis_Media_R2_Client::detect_content_type( '/tmp/logo.svg' ), 'Detects SVG' );
pm_assert_same( 'application/octet-stream', Penalis_Media_R2_Client::detect_content_type( '/tmp/archive.unknownbin' ), 'Unknown falls back to octet-stream' );

// -----------------------------------------------------------------------------
// 7. Penalis_Media_Offloader: Collect files, offload, duplicate skip, prune, fail-open, retry, delete, edit restore
// -----------------------------------------------------------------------------
final class Penalis_Media_Fake_Storage_Client implements Penalis_Media_Storage_Client {
	/** @var array<string, string> */
	public array $objects = array();
	/** @var array<string, bool> */
	public array $fail_put_keys = array();
	/** @var int */
	public int $put_calls = 0;
	/** @var string[] */
	public array $deleted_keys = array();
	/** @var string[] */
	public array $get_calls = array();

	public function test_connection(): array {
		return array( 'ok' => true, 'status' => 200, 'error' => '' );
	}

	public function head_object( string $object_key ): array {
		$exists = isset( $this->objects[ $object_key ] );
		return array(
			'ok'     => true,
			'exists' => $exists,
			'status' => $exists ? 200 : 404,
			'error'  => '',
		);
	}

	public function put_object( string $object_key, string $local_path, string $content_type = '' ): array {
		$res = $this->put_batch( array( array( 'key' => $object_key, 'path' => $local_path, 'content_type' => $content_type ) ), 1 );
		return $res[ $object_key ];
	}

	public function put_batch( array $items, int $concurrency = 6 ): array {
		unset( $concurrency );
		++$this->put_calls;
		$results = array();
		foreach ( $items as $item ) {
			$key  = (string) $item['key'];
			$path = (string) $item['path'];
			if ( ! empty( $this->fail_put_keys[ $key ] ) ) {
				$results[ $key ] = array( 'ok' => false, 'status' => 503, 'error' => 'Simulated R2 503 timeout' );
				continue;
			}
			$this->objects[ $key ] = (string) file_get_contents( $path );
			$results[ $key ]       = array( 'ok' => true, 'status' => 200, 'error' => '' );
		}
		return $results;
	}

	public function delete_object( string $object_key ): array {
		$res = $this->delete_batch( array( $object_key ), 1 );
		return $res[ $object_key ];
	}

	public function delete_batch( array $object_keys, int $concurrency = 6 ): array {
		unset( $concurrency );
		$results = array();
		foreach ( $object_keys as $key ) {
			$this->deleted_keys[] = $key;
			unset( $this->objects[ $key ] );
			$results[ $key ] = array( 'ok' => true, 'status' => 204, 'error' => '' );
		}
		return $results;
	}

	public function get_object_to_file( string $object_key, string $local_path ): array {
		$this->get_calls[] = $object_key;
		if ( ! isset( $this->objects[ $object_key ] ) ) {
			return array( 'ok' => false, 'status' => 404, 'error' => 'Not found in fake R2' );
		}
		file_put_contents( $local_path, $this->objects[ $object_key ] );
		return array( 'ok' => true, 'status' => 200, 'error' => '' );
	}
}

function pm_remove_dir_recursive( string $dir ): void {
	if ( ! is_dir( $dir ) ) {
		return;
	}
	$items = scandir( $dir );
	if ( ! is_array( $items ) ) {
		return;
	}
	foreach ( $items as $item ) {
		if ( '.' === $item || '..' === $item ) {
			continue;
		}
		$path = $dir . '/' . $item;
		if ( is_dir( $path ) ) {
			pm_remove_dir_recursive( $path );
		} else {
			@unlink( $path );
		}
	}
	@rmdir( $dir );
}

$tmp_uploads_dir = sys_get_temp_dir() . '/pm-uploads-' . uniqid();
wp_mkdir_p( $tmp_uploads_dir . '/2026/12' );
$GLOBALS['pm_test_uploads'] = array(
	'basedir' => $tmp_uploads_dir,
	'baseurl' => 'https://penalis.com/wp-content/uploads',
	'error'   => false,
);

$fake_client = new Penalis_Media_Fake_Storage_Client();
$keep_cfg    = new Penalis_Media_Config(
	array_merge(
		$base_creds,
		array(
			'environment'  => 'production',
			'remove_local' => false,
		)
	)
);
$offloader   = new Penalis_Media_Offloader( $keep_cfg, $fake_client );

// Create attachment 101 files: -scaled + original + thumbnail + WebP source.
file_put_contents( $tmp_uploads_dir . '/2026/12/senja-scaled.jpg', 'scaled-bytes-1234' );
file_put_contents( $tmp_uploads_dir . '/2026/12/senja.jpg', 'orig-bytes-123456' );
file_put_contents( $tmp_uploads_dir . '/2026/12/senja-300x200.jpg', 'thumb-bytes' );
file_put_contents( $tmp_uploads_dir . '/2026/12/senja-300x200.webp', 'thumb-webp-bytes' );

$att_meta_101 = array(
	'file'           => '2026/12/senja-scaled.jpg',
	'original_image' => 'senja.jpg',
	'sizes'          => array(
		'thumbnail' => array(
			'file'    => 'senja-300x200.jpg',
			'sources' => array(
				'image/webp' => array( 'file' => 'senja-300x200.webp' ),
			),
		),
	),
);
update_post_meta( 101, '_wp_attached_file', '2026/12/senja-scaled.jpg' );
update_post_meta( 101, '_wp_attachment_metadata', $att_meta_101 );

$collected = $offloader->collect_attachment_files( 101, $att_meta_101 );
pm_assert_same(
	array(
		'2026/12/senja-scaled.jpg',
		'2026/12/senja.jpg',
		'2026/12/senja-300x200.jpg',
		'2026/12/senja-300x200.webp',
	),
	$collected,
	'collect_attachment_files includes primary, original_image, sizes, and WebP sources'
);

$updated_meta_101 = $offloader->on_generate_attachment_metadata( $att_meta_101, 101, 'create' );
pm_assert_same( 'synced', get_post_meta( 101, Penalis_Media_Offloader::META_STATUS, true ), 'Successful upload sets status synced' );
pm_assert_same( 4, count( $fake_client->objects ), 'All 4 objects uploaded to R2' );
pm_assert_same( 17, $updated_meta_101['filesize'], 'Primary filesize populated in metadata' );
pm_assert_same( 11, $updated_meta_101['sizes']['thumbnail']['filesize'], 'Sub-size filesize populated in metadata' );
pm_assert_true( file_exists( $tmp_uploads_dir . '/2026/12/senja-scaled.jpg' ), 'Local files kept when REMOVE_LOCAL is false' );

$calls_before_dup = $fake_client->put_calls;
$offloader->on_update_attachment_metadata( $updated_meta_101, 101 );
pm_assert_same( $calls_before_dup, $fake_client->put_calls, 'on_update_attachment_metadata skips duplicate upload when files unchanged' );

// Attachment 102 with REMOVE_LOCAL = true + on-demand image editor restore.
$prune_cfg       = new Penalis_Media_Config(
	array_merge(
		$base_creds,
		array(
			'environment'  => 'production',
			'remove_local' => true,
		)
	)
);
$prune_offloader = new Penalis_Media_Offloader( $prune_cfg, $fake_client );

file_put_contents( $tmp_uploads_dir . '/2026/12/puisi.png', 'puisi-png-data' );
file_put_contents( $tmp_uploads_dir . '/2026/12/puisi-150x150.png', 'puisi-thumb' );
$att_meta_102 = array(
	'file'  => '2026/12/puisi.png',
	'sizes' => array(
		'thumbnail' => array( 'file' => 'puisi-150x150.png' ),
	),
);
update_post_meta( 102, '_wp_attached_file', '2026/12/puisi.png' );
update_post_meta( 102, '_wp_attachment_metadata', $att_meta_102 );

$updated_meta_102 = $prune_offloader->on_generate_attachment_metadata( $att_meta_102, 102, 'create' );
pm_assert_same( 'synced', get_post_meta( 102, Penalis_Media_Offloader::META_STATUS, true ), 'Prune offload marks synced' );
pm_assert_same( 14, $updated_meta_102['filesize'], 'Filesize populated before local deletion' );
pm_assert_true( ! file_exists( $tmp_uploads_dir . '/2026/12/puisi.png' ), 'Primary local file pruned when REMOVE_LOCAL=true' );
pm_assert_true( ! file_exists( $tmp_uploads_dir . '/2026/12/puisi-150x150.png' ), 'Thumbnail local file pruned when REMOVE_LOCAL=true' );
$meta_102_r2 = get_post_meta( 102, Penalis_Media_Offloader::META_DATA, true );
pm_assert_same( false, $meta_102_r2['local_kept'], 'META_DATA records local_kept=false after pruning' );

// Image editor restores missing file on demand.
$restored_path = $prune_offloader->on_load_image_to_edit_path( $tmp_uploads_dir . '/2026/12/puisi.png', 102, 'full' );
pm_assert_same( $tmp_uploads_dir . '/2026/12/puisi.png', $restored_path, 'on_load_image_to_edit_path returns path' );
pm_assert_true( file_exists( $tmp_uploads_dir . '/2026/12/puisi.png' ), 'Missing file restored locally from R2' );
pm_assert_same( 'puisi-png-data', file_get_contents( $tmp_uploads_dir . '/2026/12/puisi.png' ), 'Restored file contents match R2 object' );
$get_calls_count = count( $fake_client->get_calls );
$prune_offloader->on_load_image_to_edit_path( $tmp_uploads_dir . '/2026/12/puisi.png', 102, 'full' );
pm_assert_same( $get_calls_count, count( $fake_client->get_calls ), 'Does not download when local file already exists' );

// Delete attachment removes exact R2 keys, skips on bucket mismatch.
$prune_offloader->on_delete_attachment( 102 );
pm_assert_true( ! isset( $fake_client->objects['wp-content/uploads/2026/12/puisi.png'] ), 'on_delete_attachment removes primary R2 object' );
pm_assert_true( ! isset( $fake_client->objects['wp-content/uploads/2026/12/puisi-150x150.png'] ), 'on_delete_attachment removes sub-size R2 object' );

$other_bucket_cfg       = new Penalis_Media_Config(
	array_merge( $base_creds, array( 'bucket' => 'another-bucket', 'environment' => 'production' ) )
);
$other_bucket_offloader = new Penalis_Media_Offloader( $other_bucket_cfg, $fake_client );
$del_count_before       = count( $fake_client->deleted_keys );
$other_bucket_offloader->on_delete_attachment( 101 );
pm_assert_same( $del_count_before, count( $fake_client->deleted_keys ), 'Skips R2 deletion when attachment bucket mismatches config bucket' );

// Attachment 103: Partial upload failure -> fail-open, local files kept, retry succeeds.
file_put_contents( $tmp_uploads_dir . '/2026/12/cerpen.jpg', 'cerpen-orig' );
file_put_contents( $tmp_uploads_dir . '/2026/12/cerpen-300x200.jpg', 'cerpen-thumb' );
update_post_meta( 103, '_wp_attached_file', '2026/12/cerpen.jpg' );
update_post_meta(
	103,
	'_wp_attachment_metadata',
	array(
		'file'  => '2026/12/cerpen.jpg',
		'sizes' => array( 'thumbnail' => array( 'file' => 'cerpen-300x200.jpg' ) ),
	)
);
$fake_client->fail_put_keys['wp-content/uploads/2026/12/cerpen-300x200.jpg'] = true;

$fail_res = $prune_offloader->offload_attachment( 103 );
pm_assert_same( false, $fail_res['ok'], 'Partial upload failure reports ok=false' );
pm_assert_same( 'failed', get_post_meta( 103, Penalis_Media_Offloader::META_STATUS, true ), 'Partial failure marks attachment failed' );
pm_assert_true( file_exists( $tmp_uploads_dir . '/2026/12/cerpen.jpg' ), 'Primary file preserved on partial failure despite REMOVE_LOCAL=true' );
pm_assert_true( file_exists( $tmp_uploads_dir . '/2026/12/cerpen-300x200.jpg' ), 'Sub-size file preserved on partial failure' );
pm_assert_true( false !== wp_next_scheduled( Penalis_Media_Offloader::CRON_HOOK ), 'Retry cron scheduled after failure' );

$meta_103_fail = get_post_meta( 103, Penalis_Media_Offloader::META_DATA, true );
pm_assert_same( 1, $meta_103_fail['attempts'], 'Failure attempts incremented to 1' );
pm_assert_true( $meta_103_fail['next_retry_at'] > time(), 'next_retry_at set in future' );

// Clear failure and make attachment 103 eligible for cron retry immediately.
$fake_client->fail_put_keys        = array();
$meta_103_fail['next_retry_at']    = time() - 10;
update_post_meta( 103, Penalis_Media_Offloader::META_DATA, $meta_103_fail );

$retry_summary = $prune_offloader->retry_failed_batch( 10 );
pm_assert_same( 1, $retry_summary['processed'], 'Retry batch processed 1 failed attachment' );
pm_assert_same( 1, $retry_summary['synced'], 'Retry batch synced attachment 103' );
pm_assert_same( 'synced', get_post_meta( 103, Penalis_Media_Offloader::META_STATUS, true ), 'Attachment 103 status transitioned to synced after retry' );

// -----------------------------------------------------------------------------
// 8. Penalis_Media_URL_Rewriter: Attachment URL, srcset, exclusions & legacy content
// -----------------------------------------------------------------------------
$rewriter = new Penalis_Media_URL_Rewriter( $readonly_cfg );

pm_assert_same(
	'https://media.penalis.com/wp-content/uploads/2026/12/senja-scaled.jpg?v=2#top',
	$rewriter->filter_attachment_url( 'https://penalis.com/wp-content/uploads/2026/12/senja-scaled.jpg?v=2#top', 101 ),
	'Rewrites synced attachment URL while preserving query string and fragment'
);
update_post_meta( 107, Penalis_Media_Offloader::META_STATUS, 'synced' );
update_post_meta(
	107,
	Penalis_Media_Offloader::META_DATA,
	array(
		'bucket'       => 'penalis-media',
		'prefix'       => 'wp-content/uploads',
		'files'        => array( '2026/12/foto senja.jpg' ),
		'synced_files' => array( '2026/12/foto senja.jpg' ),
		'failed_files' => array(),
		'local_kept'   => true,
	)
);
pm_assert_same(
	'https://media.penalis.com/wp-content/uploads/2026/12/foto%20senja.jpg',
	$rewriter->filter_attachment_url( 'http://penalis.com/wp-content/uploads/2026/12/foto%20senja.jpg', 107 ),
	'Handles http scheme and avoids double-encoding %20'
);

// Untracked/failed attachments must NOT be rewritten.
update_post_meta( 104, Penalis_Media_Offloader::META_STATUS, 'failed' );
pm_assert_same(
	'https://penalis.com/wp-content/uploads/2026/12/failed.jpg',
	$rewriter->filter_attachment_url( 'https://penalis.com/wp-content/uploads/2026/12/failed.jpg', 104 ),
	'Does not rewrite failed attachment URL'
);
pm_assert_same(
	'https://penalis.com/wp-content/uploads/2026/12/untracked.jpg',
	$rewriter->filter_attachment_url( 'https://penalis.com/wp-content/uploads/2026/12/untracked.jpg', 999 ),
	'Does not rewrite untracked attachment URL'
);

// Excluded directories stay local even if somehow queried.
pm_assert_same(
	'https://penalis.com/wp-content/uploads/penalis-avatars/user-5.jpg',
	$rewriter->filter_attachment_url( 'https://penalis.com/wp-content/uploads/penalis-avatars/user-5.jpg', 101 ),
	'Excludes penalis-avatars from URL rewriting'
);
pm_assert_same(
	'https://penalis.com/wp-content/uploads/rank-math/sitemap.xml',
	$rewriter->filter_attachment_url( 'https://penalis.com/wp-content/uploads/rank-math/sitemap.xml', 101 ),
	'Excludes rank-math from URL rewriting'
);

$img_src = $rewriter->filter_attachment_image_src(
	array( 'https://penalis.com/wp-content/uploads/2026/12/senja-300x200.jpg', 300, 200, true ),
	101,
	'thumbnail',
	false
);
pm_assert_same(
	'https://media.penalis.com/wp-content/uploads/2026/12/senja-300x200.jpg',
	$img_src[0],
	'Rewrites wp_get_attachment_image_src URL for synced attachment'
);

$srcset = $rewriter->filter_image_srcset(
	array(
		300  => array( 'url' => 'https://penalis.com/wp-content/uploads/2026/12/senja-300x200.jpg', 'descriptor' => 'w', 'value' => 300 ),
		1024 => array( 'url' => 'https://penalis.com/wp-content/uploads/2026/12/senja-scaled.jpg', 'descriptor' => 'w', 'value' => 1024 ),
	),
	array( 300, 200 ),
	'',
	array(),
	101
);
pm_assert_same(
	'https://media.penalis.com/wp-content/uploads/2026/12/senja-300x200.jpg',
	$srcset[300]['url'],
	'Rewrites srcset 300w URL for synced attachment'
);
pm_assert_same(
	'https://media.penalis.com/wp-content/uploads/2026/12/senja-scaled.jpg',
	$srcset[1024]['url'],
	'Rewrites srcset 1024w URL for synced attachment'
);

// Seed attachment 108 using legacy v1.0.0 metadata format (no explicit synced_files key) to verify backward compatibility.
update_post_meta( 108, '_wp_attached_file', '2024/05/karya.jpg' );
update_post_meta( 108, Penalis_Media_Offloader::META_STATUS, 'synced' );
update_post_meta(
	108,
	Penalis_Media_Offloader::META_DATA,
	array(
		'bucket'     => 'penalis-media',
		'prefix'     => 'wp-content/uploads',
		'files'      => array( '2024/05/karya.jpg', '2024/05/karya-300x200.jpg' ),
		'local_kept' => true,
	)
);

// filter_content respects rewrite_content_urls flag and exclusions.
$sample_html = '<p><img src="https://penalis.com/wp-content/uploads/2024/05/karya.jpg" srcset="https://penalis.com/wp-content/uploads/2024/05/karya-300x200.jpg 300w, https://penalis.com/wp-content/uploads/2024/05/karya.jpg 800w"><img src="https://penalis.com/wp-content/uploads/penalis-avatars/a.jpg"></p>';
pm_assert_same( $sample_html, $rewriter->filter_content( $sample_html ), 'filter_content is noop when rewrite_content is false' );

$content_cfg      = new Penalis_Media_Config(
	array(
		'enabled'         => true,
		'public_url'      => 'https://media.penalis.com',
		'write_mode'      => 'read-only',
		'rewrite_content' => true,
	)
);
$content_rewriter = new Penalis_Media_URL_Rewriter( $content_cfg );
$rewritten_html   = $content_rewriter->filter_content( $sample_html );
pm_assert_true( false !== strpos( $rewritten_html, 'https://media.penalis.com/wp-content/uploads/2024/05/karya.jpg' ), 'filter_content rewrites YYYY/MM upload URL' );
pm_assert_true( false !== strpos( $rewritten_html, 'https://media.penalis.com/wp-content/uploads/2024/05/karya-300x200.jpg 300w' ), 'filter_content rewrites srcset URLs in post_content' );
pm_assert_true( false !== strpos( $rewritten_html, 'https://penalis.com/wp-content/uploads/penalis-avatars/a.jpg' ), 'filter_content leaves penalis-avatars untouched' );

// -----------------------------------------------------------------------------
// 9. Offloader migration helpers (mark_attachment_synced & prune_attachment_local)
// -----------------------------------------------------------------------------
file_put_contents( $tmp_uploads_dir . '/2026/12/legacy.jpg', 'legacy-bytes-12345678' );
file_put_contents( $tmp_uploads_dir . '/2026/12/legacy-300x200.jpg', 'legacy-thumb' );
update_post_meta( 105, '_wp_attached_file', '2026/12/legacy.jpg' );
update_post_meta(
	105,
	'_wp_attachment_metadata',
	array(
		'file'  => '2026/12/legacy.jpg',
		'sizes' => array( 'thumbnail' => array( 'file' => 'legacy-300x200.jpg' ) ),
	)
);

// HEAD verify fails before object exists in fake R2.
$mark_missing = $offloader->mark_attachment_synced( 105, true, false );
pm_assert_same( false, $mark_missing['ok'], 'mark_attachment_synced fails with verify_head when object missing in R2' );
pm_assert_same( 'missing_in_r2', $mark_missing['status'], 'Returns missing_in_r2 status when object absent' );
pm_assert_same( '', get_post_meta( 105, Penalis_Media_Offloader::META_STATUS, true ), 'Does not mark synced when verify_head fails' );

// Seed objects into fake R2 as rclone would.
$fake_client->objects['wp-content/uploads/2026/12/legacy.jpg']         = 'legacy-bytes-12345678';
$fake_client->objects['wp-content/uploads/2026/12/legacy-300x200.jpg'] = 'legacy-thumb';

$mark_dry = $offloader->mark_attachment_synced( 105, true, true );
pm_assert_same( true, $mark_dry['ok'], 'mark_attachment_synced dry-run passes with verify_head when objects exist' );
pm_assert_same( '', get_post_meta( 105, Penalis_Media_Offloader::META_STATUS, true ), 'mark_attachment_synced dry-run leaves postmeta untouched' );

$mark_real = $offloader->mark_attachment_synced( 105, true, false );
pm_assert_same( true, $mark_real['ok'], 'mark_attachment_synced marks attachment synced' );
pm_assert_same( true, $mark_real['local_kept'], 'mark_attachment_synced detects local_kept=true' );
pm_assert_same( 'synced', get_post_meta( 105, Penalis_Media_Offloader::META_STATUS, true ), 'META_STATUS updated to synced' );

$mark_again = $offloader->mark_attachment_synced( 105, false, false );
pm_assert_same( 'already_synced', $mark_again['status'], 'Skips already synced attachment' );
pm_assert_same( true, ! empty( $mark_again['skipped'] ), 'Marks duplicate mark_attachment_synced as skipped' );

// Prune local: dry-run counts files & bytes without deleting.
$prune_dry = $offloader->prune_attachment_local( 105, true, true );
pm_assert_same( true, $prune_dry['ok'], 'prune_attachment_local dry-run succeeds' );
pm_assert_same( 2, $prune_dry['files_removed'], 'Dry-run reports 2 prunable files' );
pm_assert_same( 33, $prune_dry['bytes_freed'], 'Dry-run reports exact bytes_freed (21 + 12)' );
pm_assert_true( file_exists( $tmp_uploads_dir . '/2026/12/legacy.jpg' ), 'Dry-run preserves local files' );

// Prune local fails when verify_head finds missing R2 object.
unset( $fake_client->objects['wp-content/uploads/2026/12/legacy-300x200.jpg'] );
$prune_missing = $offloader->prune_attachment_local( 105, true, false );
pm_assert_same( 'missing_in_r2', $prune_missing['status'], 'prune_attachment_local blocks pruning if R2 object missing on verify_head' );
pm_assert_true( file_exists( $tmp_uploads_dir . '/2026/12/legacy.jpg' ), 'Preserves local file when verify_head fails' );

// Restore fake object and execute actual prune.
$fake_client->objects['wp-content/uploads/2026/12/legacy-300x200.jpg'] = 'legacy-thumb';
$prune_real = $offloader->prune_attachment_local( 105, true, false );
pm_assert_same( true, $prune_real['ok'], 'prune_attachment_local succeeds' );
pm_assert_same( 2, $prune_real['files_removed'], 'Removes both local files' );
pm_assert_same( 33, $prune_real['bytes_freed'], 'Reports exact freed byte count' );
pm_assert_true( ! file_exists( $tmp_uploads_dir . '/2026/12/legacy.jpg' ), 'Removes primary local file' );
pm_assert_true( ! file_exists( $tmp_uploads_dir . '/2026/12/legacy-300x200.jpg' ), 'Removes thumbnail local file' );
$meta_105_after = get_post_meta( 105, Penalis_Media_Offloader::META_DATA, true );
pm_assert_same( false, $meta_105_after['local_kept'], 'Updates local_kept=false after prune' );

// Bucket mismatch blocks prune_attachment_local.
$prune_mismatch = $other_bucket_offloader->prune_attachment_local( 101, false, false );
pm_assert_same( true, ! empty( $prune_mismatch['skipped'] ), 'Skips prune when bucket mismatches' );

// -----------------------------------------------------------------------------
// 10. Penalis_Media_Admin: Media columns and status badges
// -----------------------------------------------------------------------------
$admin = new Penalis_Media_Admin( $keep_cfg, $fake_client, $offloader );
$cols  = $admin->filter_media_columns( array( 'title' => 'File' ) );
pm_assert_same( 'R2 Storage', $cols['penalis_media_r2'], 'Adds R2 Storage column to Media Library' );

$badge_synced = Penalis_Media_Admin::format_status_badge( 'synced', array( 'bucket' => 'penalis-media', 'local_kept' => true ) );
pm_assert_same( 'Synced', $badge_synced['label'], 'Badge label for synced+kept' );

$badge_pruned = Penalis_Media_Admin::format_status_badge( 'synced', array( 'bucket' => 'penalis-media', 'local_kept' => false ) );
pm_assert_same( 'Synced (pruned)', $badge_pruned['label'], 'Badge label for synced+pruned' );

$badge_failed = Penalis_Media_Admin::format_status_badge( 'failed', array( 'last_error' => 'HTTP 503' ) );
pm_assert_same( 'Failed', $badge_failed['label'], 'Badge label for failed' );
pm_assert_same( 'HTTP 503', $badge_failed['tooltip'], 'Tooltip carries failure error' );

$badge_local = Penalis_Media_Admin::format_status_badge( '', '' );
pm_assert_same( 'Local', $badge_local['label'], 'Badge label for local-only' );

ob_start();
$admin->render_media_column( 'penalis_media_r2', 105 );
$col_html = (string) ob_get_clean();
pm_assert_true( false !== strpos( $col_html, 'Synced (pruned)' ), 'render_media_column prints badge HTML' );

// -----------------------------------------------------------------------------
// 11. Offloader: Single-shot batch during _wp_make_subsizes & delta-only edits
// -----------------------------------------------------------------------------
file_put_contents( $tmp_uploads_dir . '/2026/12/artikel.jpg', 'artikel-main' );
file_put_contents( $tmp_uploads_dir . '/2026/12/artikel-300x200.jpg', 'artikel-300' );
file_put_contents( $tmp_uploads_dir . '/2026/12/artikel-1024x683.jpg', 'artikel-1024' );
update_post_meta( 106, '_wp_attached_file', '2026/12/artikel.jpg' );

$calls_before_subsizes = $fake_client->put_calls;
$prune_offloader->on_add_attachment( 106 );
$prune_offloader->on_update_attachment_metadata( array( 'file' => '2026/12/artikel.jpg', 'sizes' => array() ), 106 );
$prune_offloader->on_intermediate_sizes_advanced( array( 'thumbnail' => array(), 'large' => array() ), array(), 106 );
$prune_offloader->on_update_attachment_metadata(
	array(
		'file'  => '2026/12/artikel.jpg',
		'sizes' => array( 'thumbnail' => array( 'file' => 'artikel-300x200.jpg' ) ),
	),
	106
);
pm_assert_same( $calls_before_subsizes, $fake_client->put_calls, 'Defers uploads while _wp_make_subsizes loop is active' );
pm_assert_same( '', get_post_meta( 106, Penalis_Media_Offloader::META_STATUS, true ), 'Status stays unset during intermediate subsize loop' );

$final_meta_106 = array(
	'file'  => '2026/12/artikel.jpg',
	'sizes' => array(
		'thumbnail' => array( 'file' => 'artikel-300x200.jpg' ),
		'large'     => array( 'file' => 'artikel-1024x683.jpg' ),
	),
);
$prune_offloader->on_generate_attachment_metadata( $final_meta_106, 106, 'create' );
pm_assert_same( $calls_before_subsizes + 1, $fake_client->put_calls, 'Uploads all files in a single parallel batch at wp_generate_attachment_metadata' );
pm_assert_same( 'synced', get_post_meta( 106, Penalis_Media_Offloader::META_STATUS, true ), 'Attachment 106 marked synced' );
$meta_106_r2 = get_post_meta( 106, Penalis_Media_Offloader::META_DATA, true );
pm_assert_same( 1, $meta_106_r2['attempts'], 'Single upload records attempts=1 instead of subsize loop count' );
pm_assert_same( false, $meta_106_r2['local_kept'], 'All 3 local files pruned after single batch upload' );

// Simulate later Image Editor edit creating only a new cropped file after earlier files were pruned locally.
file_put_contents( $tmp_uploads_dir . '/2026/12/artikel-e1797-300x200.jpg', 'edited-thumb' );
$edited_meta_106 = array(
	'file'  => '2026/12/artikel.jpg',
	'sizes' => array(
		'thumbnail' => array( 'file' => 'artikel-e1797-300x200.jpg' ),
		'large'     => array( 'file' => 'artikel-1024x683.jpg' ),
	),
);
$calls_before_delta = $fake_client->put_calls;
$prune_offloader->on_update_attachment_metadata( $edited_meta_106, 106 );
pm_assert_same( $calls_before_delta + 1, $fake_client->put_calls, 'Delta edit triggers 1 batch PUT for newly generated file only' );
pm_assert_same( 'synced', get_post_meta( 106, Penalis_Media_Offloader::META_STATUS, true ), 'Attachment 106 stays synced after delta edit even with old files pruned' );
pm_assert_same( 'edited-thumb', $fake_client->objects['wp-content/uploads/2026/12/artikel-e1797-300x200.jpg'], 'Newly edited file uploaded to fake R2' );
$meta_106_delta = get_post_meta( 106, Penalis_Media_Offloader::META_DATA, true );
pm_assert_true( in_array( '2026/12/artikel-300x200.jpg', $meta_106_delta['files'], true ), 'Preserves previous R2 keys alongside edited key' );
pm_assert_true( in_array( '2026/12/artikel-e1797-300x200.jpg', $meta_106_delta['files'], true ), 'Appends newly uploaded delta key to R2 metadata' );

// -----------------------------------------------------------------------------
// 12. Reproduction (Finding 1): Per-file status keeps pruned variants live on R2 & allows clean retry
// -----------------------------------------------------------------------------
file_put_contents( $tmp_uploads_dir . '/2026/12/edit-pruned.jpg', 'edit-pruned-main' );
file_put_contents( $tmp_uploads_dir . '/2026/12/edit-pruned-150x150.jpg', 'edit-pruned-thumb' );
update_post_meta( 110, '_wp_attached_file', '2026/12/edit-pruned.jpg' );
$prune_offloader->on_generate_attachment_metadata(
	array(
		'file'  => '2026/12/edit-pruned.jpg',
		'sizes' => array( 'thumbnail' => array( 'file' => 'edit-pruned-150x150.jpg' ) ),
	),
	110,
	'create'
);
pm_assert_true( ! file_exists( $tmp_uploads_dir . '/2026/12/edit-pruned.jpg' ), 'Finding 1 setup: main image pruned after initial offload' );

// Simulate later thumbnail edit failure while earlier variants exist only in R2.
file_put_contents( $tmp_uploads_dir . '/2026/12/edit-pruned-e1800-300x200.jpg', 'new-edited-thumb' );
$fake_client->fail_put_keys['wp-content/uploads/2026/12/edit-pruned-e1800-300x200.jpg'] = true;
$edited_meta_110 = array(
	'file'  => '2026/12/edit-pruned.jpg',
	'sizes' => array( 'thumbnail' => array( 'file' => 'edit-pruned-e1800-300x200.jpg' ) ),
);
$prune_offloader->on_update_attachment_metadata( $edited_meta_110, 110 );

pm_assert_same( 'failed', get_post_meta( 110, Penalis_Media_Offloader::META_STATUS, true ), 'Finding 1: status becomes failed when edited thumb fails' );
$meta_110_partial = get_post_meta( 110, Penalis_Media_Offloader::META_DATA, true );
pm_assert_true( in_array( '2026/12/edit-pruned.jpg', $meta_110_partial['synced_files'], true ), 'Finding 1: earlier main variant stays recorded in synced_files' );
pm_assert_true( in_array( '2026/12/edit-pruned-e1800-300x200.jpg', $meta_110_partial['failed_files'], true ), 'Finding 1: failed thumb recorded in failed_files' );
pm_assert_true( file_exists( $tmp_uploads_dir . '/2026/12/edit-pruned-e1800-300x200.jpg' ), 'Finding 1: new failed local file preserved' );

pm_assert_same(
	'https://media.penalis.com/wp-content/uploads/2026/12/edit-pruned.jpg',
	$rewriter->filter_attachment_url( 'https://penalis.com/wp-content/uploads/2026/12/edit-pruned.jpg', 110 ),
	'Finding 1: main image continues serving from R2 during partial sub-size failure'
);
$partial_thumb_src = $rewriter->filter_attachment_image_src(
	array( 'https://penalis.com/wp-content/uploads/2026/12/edit-pruned-e1800-300x200.jpg', 300, 200, true ),
	110,
	'thumbnail',
	false
);
pm_assert_same(
	'https://penalis.com/wp-content/uploads/2026/12/edit-pruned-e1800-300x200.jpg',
	$partial_thumb_src[0],
	'Finding 1: failed edited thumb remains local instead of pointing to missing R2 object'
);
$partial_srcset = $rewriter->filter_image_srcset(
	array(
		300  => array( 'url' => 'https://penalis.com/wp-content/uploads/2026/12/edit-pruned-e1800-300x200.jpg', 'descriptor' => 'w', 'value' => 300 ),
		1024 => array( 'url' => 'https://penalis.com/wp-content/uploads/2026/12/edit-pruned.jpg', 'descriptor' => 'w', 'value' => 1024 ),
	),
	array( 300, 200 ),
	'',
	array(),
	110
);
pm_assert_same( 'https://penalis.com/wp-content/uploads/2026/12/edit-pruned-e1800-300x200.jpg', $partial_srcset[300]['url'], 'Finding 1: failed srcset descriptor stays local' );
pm_assert_same( 'https://media.penalis.com/wp-content/uploads/2026/12/edit-pruned.jpg', $partial_srcset[1024]['url'], 'Finding 1: synced srcset descriptor stays on R2' );

// Recover R2 and run retry batch: must upload only missing thumb without re-reading pruned main file.
$fake_client->fail_put_keys         = array();
$meta_110_partial['next_retry_at']  = time() - 10;
update_post_meta( 110, Penalis_Media_Offloader::META_DATA, $meta_110_partial );
update_post_meta( 110, '_wp_attachment_metadata', $edited_meta_110 );

$retry_110 = $prune_offloader->retry_failed_batch( 10 );
pm_assert_same( 1, $retry_110['synced'], 'Finding 1: cron retry succeeds when only failed thumb remained local' );
pm_assert_same( 'synced', get_post_meta( 110, Penalis_Media_Offloader::META_STATUS, true ), 'Finding 1: attachment 110 restored to synced after retry' );
pm_assert_same( 'new-edited-thumb', $fake_client->objects['wp-content/uploads/2026/12/edit-pruned-e1800-300x200.jpg'], 'Finding 1: edited thumb uploaded on retry' );
pm_assert_true( ! file_exists( $tmp_uploads_dir . '/2026/12/edit-pruned-e1800-300x200.jpg' ), 'Finding 1: newly synced thumb pruned after recovery' );

// -----------------------------------------------------------------------------
// 13. Reproduction (Finding 2): filter_content verifies attachment sync per path before rewriting
// -----------------------------------------------------------------------------
update_post_meta( 111, '_wp_attached_file', '2026/12/inline-ok-scaled.jpg' );
update_post_meta( 111, Penalis_Media_Offloader::META_STATUS, 'synced' );
update_post_meta(
	111,
	Penalis_Media_Offloader::META_DATA,
	array(
		'bucket'       => 'penalis-media',
		'prefix'       => 'wp-content/uploads',
		'files'        => array( '2026/12/inline-ok-scaled.jpg', '2026/12/inline-ok.jpg', '2026/12/inline-ok-300x200.jpg' ),
		'synced_files' => array( '2026/12/inline-ok-scaled.jpg', '2026/12/inline-ok.jpg', '2026/12/inline-ok-300x200.jpg' ),
		'failed_files' => array(),
	)
);
update_post_meta( 112, '_wp_attached_file', '2026/12/partial.jpg' );
update_post_meta( 112, Penalis_Media_Offloader::META_STATUS, 'failed' );
update_post_meta(
	112,
	Penalis_Media_Offloader::META_DATA,
	array(
		'bucket'       => 'penalis-media',
		'prefix'       => 'wp-content/uploads',
		'files'        => array( '2026/12/partial.jpg', '2026/12/partial-300x200.jpg' ),
		'synced_files' => array( '2026/12/partial.jpg' ),
		'failed_files' => array( '2026/12/partial-300x200.jpg' ),
	)
);

$finding2_html = '<p>'
	. '<a href="https://penalis.com/wp-content/uploads/2026/12/inline-ok.jpg">Original</a> '
	. '<img src="https://penalis.com/wp-content/uploads/2026/12/inline-ok-300x200.jpg"> '
	. '<a href="https://penalis.com/wp-content/uploads/2026/12/partial.jpg">SyncedPart</a> '
	. '<img src="https://penalis.com/wp-content/uploads/2026/12/partial-300x200.jpg"> '
	. '<img src="https://penalis.com/wp-content/uploads/2026/12/untracked-inline.jpg">'
	. '</p>';
$finding2_out = $content_rewriter->filter_content( $finding2_html );

pm_assert_true( false !== strpos( $finding2_out, 'href="https://media.penalis.com/wp-content/uploads/2026/12/inline-ok.jpg"' ), 'Finding 2: rewrites synced original link URL in content' );
pm_assert_true( false !== strpos( $finding2_out, 'src="https://media.penalis.com/wp-content/uploads/2026/12/inline-ok-300x200.jpg"' ), 'Finding 2: rewrites synced sub-size image URL in content' );
pm_assert_true( false !== strpos( $finding2_out, 'href="https://media.penalis.com/wp-content/uploads/2026/12/partial.jpg"' ), 'Finding 2: rewrites confirmed synced variant on partial failure' );
pm_assert_true( false !== strpos( $finding2_out, 'src="https://penalis.com/wp-content/uploads/2026/12/partial-300x200.jpg"' ), 'Finding 2: leaves failed variant URL local in content' );
pm_assert_true( false !== strpos( $finding2_out, 'src="https://penalis.com/wp-content/uploads/2026/12/untracked-inline.jpg"' ), 'Finding 2: leaves untracked YYYY/MM URL untouched in content' );

// -----------------------------------------------------------------------------
// 14. Reproduction (Finding 3): retry_failed_batch scans past 30 exhausted items
// -----------------------------------------------------------------------------
delete_post_meta( 104, Penalis_Media_Offloader::META_STATUS );
delete_post_meta( 112, Penalis_Media_Offloader::META_STATUS );

$keep_offloader = new Penalis_Media_Offloader( $keep_cfg, $fake_client );
for ( $idx = 201; $idx <= 235; $idx++ ) {
	update_post_meta( $idx, Penalis_Media_Offloader::META_STATUS, 'failed' );
	update_post_meta(
		$idx,
		Penalis_Media_Offloader::META_DATA,
		array(
			'bucket'        => 'penalis-media',
			'prefix'        => 'wp-content/uploads',
			'attempts'      => Penalis_Media_Offloader::MAX_RETRY_ATTEMPTS,
			'next_retry_at' => 0,
		)
	);
}
file_put_contents( $tmp_uploads_dir . '/2026/12/queued-36.jpg', 'queued-36-bytes' );
update_post_meta( 236, '_wp_attached_file', '2026/12/queued-36.jpg' );
update_post_meta( 236, '_wp_attachment_metadata', array( 'file' => '2026/12/queued-36.jpg' ) );
update_post_meta( 236, Penalis_Media_Offloader::META_STATUS, 'failed' );
update_post_meta(
	236,
	Penalis_Media_Offloader::META_DATA,
	array(
		'bucket'        => 'penalis-media',
		'prefix'        => 'wp-content/uploads',
		'files'         => array( '2026/12/queued-36.jpg' ),
		'synced_files'  => array(),
		'failed_files'  => array( '2026/12/queued-36.jpg' ),
		'attempts'      => 1,
		'next_retry_at' => time() - 30,
	)
);
update_post_meta( 237, Penalis_Media_Offloader::META_STATUS, 'failed' );
update_post_meta(
	237,
	Penalis_Media_Offloader::META_DATA,
	array(
		'bucket'        => 'penalis-media',
		'prefix'        => 'wp-content/uploads',
		'attempts'      => 1,
		'next_retry_at' => time() + 600,
	)
);

$paginated_retry = $keep_offloader->retry_failed_batch( 10 );
pm_assert_same( 1, $paginated_retry['processed'], 'Finding 3: processes failed attachment past 35 exhausted rows' );
pm_assert_same( 1, $paginated_retry['synced'], 'Finding 3: syncs failed attachment past 35 exhausted rows' );
pm_assert_same( 'synced', get_post_meta( 236, Penalis_Media_Offloader::META_STATUS, true ), 'Finding 3: attachment 236 marked synced' );
pm_assert_same( 'queued-36-bytes', $fake_client->objects['wp-content/uploads/2026/12/queued-36.jpg'], 'Finding 3: queued-36.jpg uploaded to R2' );
pm_assert_same( 'failed', get_post_meta( 237, Penalis_Media_Offloader::META_STATUS, true ), 'Finding 3: backoff attachment 237 deferred cleanly' );

// -----------------------------------------------------------------------------
// 15. Reproduction (Finding 4): Changing prefix on same bucket targets new prefix & avoids stale URLs
// -----------------------------------------------------------------------------
file_put_contents( $tmp_uploads_dir . '/2026/12/prefix-shift.jpg', 'prefix-shift-bytes' );
$fake_client->objects['legacy-uploads/2026/12/prefix-shift.jpg'] = 'prefix-shift-bytes';
update_post_meta( 113, '_wp_attached_file', '2026/12/prefix-shift.jpg' );
update_post_meta( 113, '_wp_attachment_metadata', array( 'file' => '2026/12/prefix-shift.jpg' ) );
update_post_meta( 113, Penalis_Media_Offloader::META_STATUS, 'synced' );
update_post_meta(
	113,
	Penalis_Media_Offloader::META_DATA,
	array(
		'bucket'       => 'penalis-media',
		'prefix'       => 'legacy-uploads',
		'files'        => array( '2026/12/prefix-shift.jpg' ),
		'synced_files' => array( '2026/12/prefix-shift.jpg' ),
		'failed_files' => array(),
		'local_kept'   => true,
	)
);

$new_prefix_cfg = new Penalis_Media_Config(
	array_merge(
		$base_creds,
		array(
			'prefix'       => 'media-v2',
			'write_mode'   => 'force-write',
			'environment'  => 'local',
			'remove_local' => false,
		)
	)
);
$new_prefix_rewriter  = new Penalis_Media_URL_Rewriter( $new_prefix_cfg );
$new_prefix_offloader = new Penalis_Media_Offloader( $new_prefix_cfg, $fake_client );

pm_assert_same(
	'https://media.penalis.com/legacy-uploads/2026/12/prefix-shift.jpg',
	$new_prefix_rewriter->filter_attachment_url( 'https://penalis.com/wp-content/uploads/2026/12/prefix-shift.jpg', 113 ),
	'Finding 4: URL rewriter honors stored prefix before object is migrated to new prefix'
);

$prune_mismatch = $new_prefix_offloader->prune_attachment_local( 113 );
pm_assert_same( 'skipped', $prune_mismatch['status'], 'Finding 4: prune skips when stored prefix differs from configured prefix' );
pm_assert_true( file_exists( $tmp_uploads_dir . '/2026/12/prefix-shift.jpg' ), 'Finding 4: local file preserved on prefix mismatch' );

$prefix_res = $new_prefix_offloader->offload_attachment( 113, null, false );
pm_assert_same( true, $prefix_res['ok'], 'Finding 4: non-forced offload re-uploads when prefix changed on same bucket' );
pm_assert_true( empty( $prefix_res['skipped'] ), 'Finding 4: delta skip bypassed when prefix changed' );
pm_assert_same( 'prefix-shift-bytes', $fake_client->objects['media-v2/2026/12/prefix-shift.jpg'], 'Finding 4: object uploaded under new prefix' );
pm_assert_same(
	'https://media.penalis.com/media-v2/2026/12/prefix-shift.jpg',
	$new_prefix_rewriter->filter_attachment_url( 'https://penalis.com/wp-content/uploads/2026/12/prefix-shift.jpg', 113 ),
	'Finding 4: URL rewriter uses new prefix after offload updates attachment metadata'
);

// -----------------------------------------------------------------------------
// 16. Regression: Failed --force re-upload preserves local latest version until retry succeeds
// -----------------------------------------------------------------------------
delete_post_meta( 237, Penalis_Media_Offloader::META_STATUS );
file_put_contents( $tmp_uploads_dir . '/2026/12/force-update.jpg', 'old-content' );
update_post_meta( 114, '_wp_attached_file', '2026/12/force-update.jpg' );
update_post_meta( 114, '_wp_attachment_metadata', array( 'file' => '2026/12/force-update.jpg' ) );
$force_init = $prune_offloader->offload_attachment( 114, null, false );
pm_assert_same( true, $force_init['ok'], 'Force-update setup: initial offload succeeds' );
pm_assert_same( 'old-content', $fake_client->objects['wp-content/uploads/2026/12/force-update.jpg'], 'Force-update setup: old content in R2' );
pm_assert_true( ! file_exists( $tmp_uploads_dir . '/2026/12/force-update.jpg' ), 'Force-update setup: old local copy pruned' );

// Write newer local content on the same key and fail forced re-upload.
file_put_contents( $tmp_uploads_dir . '/2026/12/force-update.jpg', 'new-content' );
$fake_client->fail_put_keys['wp-content/uploads/2026/12/force-update.jpg'] = true;
$force_fail = $prune_offloader->offload_attachment( 114, null, true );
pm_assert_same( false, $force_fail['ok'], 'Regression 1: forced re-upload fails cleanly on R2 PUT error' );
pm_assert_same( 'failed', get_post_meta( 114, Penalis_Media_Offloader::META_STATUS, true ), 'Regression 1: status becomes failed' );
$meta_114_fail = get_post_meta( 114, Penalis_Media_Offloader::META_DATA, true );
pm_assert_true( in_array( '2026/12/force-update.jpg', $meta_114_fail['synced_files'], true ), 'Regression 1: previous synced key stays recorded in synced_files' );
pm_assert_true( in_array( '2026/12/force-update.jpg', $meta_114_fail['failed_files'], true ), 'Regression 1: failed latest upload recorded in failed_files' );
pm_assert_same( 'new-content', file_get_contents( $tmp_uploads_dir . '/2026/12/force-update.jpg' ), 'Regression 1: newer local file kept intact on forced failure' );
pm_assert_same( 'old-content', $fake_client->objects['wp-content/uploads/2026/12/force-update.jpg'], 'Regression 1: R2 object remains old content before retry succeeds' );

// Retrying while R2 still fails must attempt PUT (not false skip) and still keep local file.
$puts_before_retry_fail = $fake_client->put_calls;
$retry_fail_res         = $prune_offloader->offload_attachment( 114, null, false );
pm_assert_same( false, $retry_fail_res['ok'], 'Regression 1: retry while R2 failing reports failed' );
pm_assert_same( $puts_before_retry_fail + 1, $fake_client->put_calls, 'Regression 1: non-forced retry actually attempts PUT instead of skipping' );
pm_assert_same( 'new-content', file_get_contents( $tmp_uploads_dir . '/2026/12/force-update.jpg' ), 'Regression 1: newer local file not deleted while PUT fails' );

// Clear failure and run retry batch: must upload new-content first, then prune local copy.
$fake_client->fail_put_keys        = array();
$meta_114_retry                    = get_post_meta( 114, Penalis_Media_Offloader::META_DATA, true );
$meta_114_retry['next_retry_at']   = time() - 10;
update_post_meta( 114, Penalis_Media_Offloader::META_DATA, $meta_114_retry );

$puts_before_retry_ok = $fake_client->put_calls;
$retry_114_summary    = $prune_offloader->retry_failed_batch( 10 );
pm_assert_same( 1, $retry_114_summary['synced'], 'Regression 1: cron retry syncs attachment 114 once R2 recovers' );
pm_assert_same( $puts_before_retry_ok + 1, $fake_client->put_calls, 'Regression 1: cron retry executes PUT to upload new content' );
pm_assert_same( 'synced', get_post_meta( 114, Penalis_Media_Offloader::META_STATUS, true ), 'Regression 1: attachment 114 returns to synced' );
$meta_114_done = get_post_meta( 114, Penalis_Media_Offloader::META_DATA, true );
pm_assert_same( array(), $meta_114_done['failed_files'], 'Regression 1: failed_files cleared after successful retry' );
pm_assert_same( 'new-content', $fake_client->objects['wp-content/uploads/2026/12/force-update.jpg'], 'Regression 1: R2 object updated to latest local content' );
pm_assert_true( ! file_exists( $tmp_uploads_dir . '/2026/12/force-update.jpg' ), 'Regression 1: local file removed only after latest content synced to R2' );

// -----------------------------------------------------------------------------
// 17. Regression: Failed prefix migration on pruned attachment keeps active old R2 target
// -----------------------------------------------------------------------------
$fake_client->objects['legacy-uploads/2026/12/pruned-migrate.jpg'] = 'pruned-legacy-bytes';
update_post_meta( 115, '_wp_attached_file', '2026/12/pruned-migrate.jpg' );
update_post_meta( 115, '_wp_attachment_metadata', array( 'file' => '2026/12/pruned-migrate.jpg' ) );
update_post_meta( 115, Penalis_Media_Offloader::META_STATUS, 'synced' );
update_post_meta(
	115,
	Penalis_Media_Offloader::META_DATA,
	array(
		'bucket'     => 'penalis-media',
		'prefix'     => 'legacy-uploads',
		'files'      => array( '2026/12/pruned-migrate.jpg' ),
		'local_kept' => false,
	)
);

pm_assert_same(
	'https://media.penalis.com/legacy-uploads/2026/12/pruned-migrate.jpg',
	$new_prefix_rewriter->filter_attachment_url( 'https://penalis.com/wp-content/uploads/2026/12/pruned-migrate.jpg', 115 ),
	'Regression 2 setup: URL resolves via legacy-uploads before migration attempt'
);

$migrate_fail_1 = $new_prefix_offloader->offload_attachment( 115, null, false );
pm_assert_same( false, $migrate_fail_1['ok'], 'Regression 2: prefix migration fails when local file is already pruned' );
pm_assert_same( 'failed', get_post_meta( 115, Penalis_Media_Offloader::META_STATUS, true ), 'Regression 2: status becomes failed' );
$meta_115_fail1 = get_post_meta( 115, Penalis_Media_Offloader::META_DATA, true );
pm_assert_same( 'legacy-uploads', $meta_115_fail1['prefix'], 'Regression 2: active serving prefix stays legacy-uploads on failed migration' );
pm_assert_same( array( '2026/12/pruned-migrate.jpg' ), $meta_115_fail1['synced_files'], 'Regression 2: legacy synced_files preserved for active target' );
pm_assert_same( array(), $meta_115_fail1['failed_files'], 'Regression 2: active target failed_files stays empty' );
pm_assert_same( false, $meta_115_fail1['local_kept'], 'Regression 2: local_kept=false preserved' );
pm_assert_same( 'media-v2', $meta_115_fail1['pending_target']['prefix'], 'Regression 2: attempted target recorded under pending_target' );
pm_assert_same( 1, $meta_115_fail1['attempts'], 'Regression 2: first migration failure records attempts=1' );
pm_assert_same(
	'https://media.penalis.com/legacy-uploads/2026/12/pruned-migrate.jpg',
	$new_prefix_rewriter->filter_attachment_url( 'https://penalis.com/wp-content/uploads/2026/12/pruned-migrate.jpg', 115 ),
	'Regression 2: attachment URL stays pointing to working legacy-uploads R2 object after failed migration'
);

// Repeated failure increments pending target attempts while keeping old target intact.
$migrate_fail_2 = $new_prefix_offloader->offload_attachment( 115, null, false );
$meta_115_fail2 = get_post_meta( 115, Penalis_Media_Offloader::META_DATA, true );
pm_assert_same( false, $migrate_fail_2['ok'], 'Regression 2: repeated migration attempt fails while local file missing' );
pm_assert_same( 2, $meta_115_fail2['attempts'], 'Regression 2: pending target failure increments attempts to 2' );
pm_assert_same( 'legacy-uploads', $meta_115_fail2['prefix'], 'Regression 2: legacy prefix remains preserved after repeated failures' );

// Restore missing local file on demand from preserved legacy-uploads prefix, then migrate to media-v2.
$restored_115 = $new_prefix_offloader->on_load_image_to_edit_path( $tmp_uploads_dir . '/2026/12/pruned-migrate.jpg', 115, 'full' );
pm_assert_same( 'pruned-legacy-bytes', file_get_contents( $restored_115 ), 'Regression 2: missing local file can still restore from preserved legacy-uploads object' );
$migrate_ok = $new_prefix_offloader->offload_attachment( 115, null, false );
pm_assert_same( true, $migrate_ok['ok'], 'Regression 2: migration to new prefix succeeds once local file is restored' );
pm_assert_same( 'pruned-legacy-bytes', $fake_client->objects['media-v2/2026/12/pruned-migrate.jpg'], 'Regression 2: object uploaded under media-v2 prefix' );
$meta_115_done = get_post_meta( 115, Penalis_Media_Offloader::META_DATA, true );
pm_assert_same( 'media-v2', $meta_115_done['prefix'], 'Regression 2: active prefix switches to media-v2 once confirmed' );
pm_assert_true( ! isset( $meta_115_done['pending_target'] ), 'Regression 2: pending_target removed after migration succeeds' );
pm_assert_same(
	'https://media.penalis.com/media-v2/2026/12/pruned-migrate.jpg',
	$new_prefix_rewriter->filter_attachment_url( 'https://penalis.com/wp-content/uploads/2026/12/pruned-migrate.jpg', 115 ),
	'Regression 2: attachment URL switches to media-v2 after successful migration'
);

// -----------------------------------------------------------------------------
// 18. Regression: $wpdb filter_content LIKE fallback resolves WebP derivative past unrelated exact hit
// -----------------------------------------------------------------------------
update_post_meta( 116, '_wp_attached_file', '2026/12/matched.jpg' );
update_post_meta( 116, Penalis_Media_Offloader::META_STATUS, 'synced' );
update_post_meta(
	116,
	Penalis_Media_Offloader::META_DATA,
	array(
		'bucket'       => 'penalis-media',
		'prefix'       => 'wp-content/uploads',
		'files'        => array( '2026/12/matched.jpg', '2026/12/matched-300x200.webp' ),
		'synced_files' => array( '2026/12/matched.jpg', '2026/12/matched-300x200.webp' ),
		'failed_files' => array(),
	)
);
update_post_meta( 117, '_wp_attached_file', '2026/12/matched.webp' );
update_post_meta( 117, Penalis_Media_Offloader::META_STATUS, 'synced' );
update_post_meta(
	117,
	Penalis_Media_Offloader::META_DATA,
	array(
		'bucket'       => 'penalis-media',
		'prefix'       => 'wp-content/uploads',
		'files'        => array( '2026/12/matched.webp' ),
		'synced_files' => array( '2026/12/matched.webp' ),
		'failed_files' => array(),
	)
);

$fake_wpdb = new class() {
	public string $posts    = 'wpec_posts';
	public string $postmeta = 'wpec_postmeta';
	/** @var string[] */
	public array $queries   = array();

	public function esc_like( string $text ): string {
		return addcslashes( $text, '_%\\' );
	}

	public function prepare( string $query, ...$args ): string {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) {
			$args = $args[0];
		}

		$index    = 0;
		$prepared = preg_replace_callback(
			'/%(?:s|d)/',
			static function ( array $matches ) use ( &$args, &$index ): string {
				$val = $args[ $index ] ?? '';
				++$index;
				if ( '%d' === $matches[0] ) {
					return (string) (int) $val;
				}
				return "'" . str_replace( "'", "''", (string) $val ) . "'";
			},
			$query
		);

		return is_string( $prepared ) ? $prepared : $query;
	}

	public function get_col( string $sql ): array {
		$this->queries[] = $sql;
		$matched         = array();

		if ( preg_match( '/pm\.meta_value IN \(([^)]+)\)/', $sql, $in_match ) ) {
			preg_match_all( "/'([^']*)'/", $in_match[1], $val_matches );
			$targets = $val_matches[1] ?? array();
			foreach ( $GLOBALS['pm_test_post_meta'] as $post_id => $meta_map ) {
				$attached = isset( $meta_map['_wp_attached_file'] ) && is_string( $meta_map['_wp_attached_file'] )
					? ltrim( str_replace( '\\', '/', $meta_map['_wp_attached_file'] ), '/' )
					: '';
				if ( '' !== $attached && in_array( $attached, $targets, true ) ) {
					$matched[] = (int) $post_id;
				}
			}
			rsort( $matched );
			return array_slice( $matched, 0, 20 );
		}

		if ( preg_match( "/pm\.meta_value LIKE '([^']*)'/", $sql, $like_match ) ) {
			$unescaped = strtr(
				$like_match[1],
				array(
					'\_' => '_',
					'\%' => '%',
					'\\\\' => '\\',
				)
			);
			$prefix    = rtrim( $unescaped, '%' );
			foreach ( $GLOBALS['pm_test_post_meta'] as $post_id => $meta_map ) {
				$attached = isset( $meta_map['_wp_attached_file'] ) && is_string( $meta_map['_wp_attached_file'] )
					? ltrim( str_replace( '\\', '/', $meta_map['_wp_attached_file'] ), '/' )
					: '';
				if ( '' !== $prefix && '' !== $attached && 0 === strpos( $attached, $prefix ) ) {
					$matched[] = (int) $post_id;
				}
			}
			rsort( $matched );
			return array_slice( $matched, 0, 50 );
		}

		return array();
	}
};

$wpdb_rewriter = new Penalis_Media_URL_Rewriter( $content_cfg );
$wpdb_html     = '<p>'
	. '<img src="https://penalis.com/wp-content/uploads/2026/12/matched-300x200.webp"> '
	. '<a href="https://penalis.com/wp-content/uploads/2026/12/matched.webp">webp</a> '
	. '<img src="https://penalis.com/wp-content/uploads/2026/12/matched-999x999.webp">'
	. '</p>';

$GLOBALS['wpdb'] = $fake_wpdb;
try {
	$wpdb_out = $wpdb_rewriter->filter_content( $wpdb_html );
} finally {
	unset( $GLOBALS['wpdb'] );
}

pm_assert_true( false !== strpos( $wpdb_out, 'src="https://media.penalis.com/wp-content/uploads/2026/12/matched-300x200.webp"' ), 'Regression 3: $wpdb fallback LIKE resolves WebP sub-size owned by matched.jpg past exact matched.webp hit' );
pm_assert_true( false !== strpos( $wpdb_out, 'href="https://media.penalis.com/wp-content/uploads/2026/12/matched.webp"' ), 'Regression 3: $wpdb exact query resolves matched.webp' );
pm_assert_true( false !== strpos( $wpdb_out, 'src="https://penalis.com/wp-content/uploads/2026/12/matched-999x999.webp"' ), 'Regression 3: untracked WebP variant stays local under $wpdb path' );
$saw_in_query   = false;
$saw_like_query = false;
foreach ( $fake_wpdb->queries as $logged_sql ) {
	if ( false !== strpos( $logged_sql, 'pm.meta_value IN (' ) ) {
		$saw_in_query = true;
	}
	if ( false !== strpos( $logged_sql, 'pm.meta_value LIKE ' ) ) {
		$saw_like_query = true;
	}
}
pm_assert_true( $saw_in_query && $saw_like_query, 'Regression 3: $wpdb path executed both exact IN and fallback LIKE queries' );

// -----------------------------------------------------------------------------
// 19. Regression: offload --force on pruned synced attachment preserves R2 availability
// -----------------------------------------------------------------------------
file_put_contents( $tmp_uploads_dir . '/2026/12/pruned-force.jpg', 'pruned-force-main' );
file_put_contents( $tmp_uploads_dir . '/2026/12/pruned-force-300x200.jpg', 'pruned-force-thumb' );
update_post_meta( 118, '_wp_attached_file', '2026/12/pruned-force.jpg' );
update_post_meta(
	118,
	'_wp_attachment_metadata',
	array(
		'file'  => '2026/12/pruned-force.jpg',
		'sizes' => array( 'thumbnail' => array( 'file' => 'pruned-force-300x200.jpg' ) ),
	)
);
$init_118 = $prune_offloader->offload_attachment( 118, null, false );
pm_assert_same( true, $init_118['ok'], 'Regression 4 setup: initial offload succeeds and prunes local files' );
pm_assert_true( ! file_exists( $tmp_uploads_dir . '/2026/12/pruned-force.jpg' ), 'Regression 4 setup: main file pruned locally' );
pm_assert_true( ! file_exists( $tmp_uploads_dir . '/2026/12/pruned-force-300x200.jpg' ), 'Regression 4 setup: thumb file pruned locally' );

// Force-offload on pruned attachment must not overwrite synced state into failed.
$force_pruned = $prune_offloader->offload_attachment( 118, null, true );
pm_assert_same( true, $force_pruned['ok'], 'Regression 4: forced offload on pruned synced attachment stays ok=true' );
pm_assert_true( ! empty( $force_pruned['skipped'] ), 'Regression 4: forced offload skips already-synced pruned variants cleanly' );
pm_assert_same( 'synced', get_post_meta( 118, Penalis_Media_Offloader::META_STATUS, true ), 'Regression 4: attachment 118 stays synced' );
pm_assert_same(
	'https://media.penalis.com/wp-content/uploads/2026/12/pruned-force.jpg',
	$rewriter->filter_attachment_url( 'https://penalis.com/wp-content/uploads/2026/12/pruned-force.jpg', 118 ),
	'Regression 4: R2 URL remains intact after forced offload on pruned attachment'
);

// If only a local thumb is regenerated and fails PUT, the pruned main variant stays synced (not failed).
file_put_contents( $tmp_uploads_dir . '/2026/12/pruned-force-300x200.jpg', 'thumb-v2' );
$fake_client->fail_put_keys['wp-content/uploads/2026/12/pruned-force-300x200.jpg'] = true;
$partial_force = $prune_offloader->offload_attachment( 118, null, true );
pm_assert_same( false, $partial_force['ok'], 'Regression 4: fails when regenerated local thumb fails PUT' );
$meta_118_partial = get_post_meta( 118, Penalis_Media_Offloader::META_DATA, true );
pm_assert_true( in_array( '2026/12/pruned-force.jpg', $meta_118_partial['synced_files'], true ), 'Regression 4: pruned main stays in synced_files' );
pm_assert_same( array( '2026/12/pruned-force-300x200.jpg' ), $meta_118_partial['failed_files'], 'Regression 4: only regenerated local thumb recorded in failed_files' );
pm_assert_same(
	'https://media.penalis.com/wp-content/uploads/2026/12/pruned-force.jpg',
	$rewriter->filter_attachment_url( 'https://penalis.com/wp-content/uploads/2026/12/pruned-force.jpg', 118 ),
	'Regression 4: pruned main URL remains on R2 while local thumb replacement is failed'
);
$fake_client->fail_put_keys = array();

// -----------------------------------------------------------------------------
// 20. Regression: mark-synced --verify-head refuses to clear pending failed uploads
// -----------------------------------------------------------------------------
file_put_contents( $tmp_uploads_dir . '/2026/12/mark-guard.jpg', 'v1-old' );
update_post_meta( 119, '_wp_attached_file', '2026/12/mark-guard.jpg' );
update_post_meta( 119, '_wp_attachment_metadata', array( 'file' => '2026/12/mark-guard.jpg' ) );
$init_119 = $prune_offloader->offload_attachment( 119, null, false );
pm_assert_same( true, $init_119['ok'], 'Regression 5 setup: v1-old uploaded to R2 and pruned' );
pm_assert_same( 'v1-old', $fake_client->objects['wp-content/uploads/2026/12/mark-guard.jpg'], 'Regression 5 setup: R2 holds v1-old' );

file_put_contents( $tmp_uploads_dir . '/2026/12/mark-guard.jpg', 'v2-new' );
$fake_client->fail_put_keys['wp-content/uploads/2026/12/mark-guard.jpg'] = true;
$fail_119 = $prune_offloader->offload_attachment( 119, null, true );
pm_assert_same( false, $fail_119['ok'], 'Regression 5 setup: forced PUT of v2-new fails cleanly' );
pm_assert_same( 'failed', get_post_meta( 119, Penalis_Media_Offloader::META_STATUS, true ), 'Regression 5 setup: status is failed' );

// mark-synced --verify-head must reject clearing pending failed_files even though v1-old exists on HEAD.
$fake_client->fail_put_keys = array();
$mark_blocked = $prune_offloader->mark_attachment_synced( 119, true, false );
pm_assert_same( false, $mark_blocked['ok'], 'Regression 5: mark_attachment_synced rejects attachment with pending failed_files' );
pm_assert_same( 'pending_failed', $mark_blocked['status'], 'Regression 5: status reports pending_failed' );
pm_assert_same( 'failed', get_post_meta( 119, Penalis_Media_Offloader::META_STATUS, true ), 'Regression 5: META_STATUS stays failed after blocked mark-synced' );
$meta_119_after_mark = get_post_meta( 119, Penalis_Media_Offloader::META_DATA, true );
pm_assert_same( array( '2026/12/mark-guard.jpg' ), $meta_119_after_mark['failed_files'], 'Regression 5: failed_files preserved after blocked mark-synced' );

// Subsequent prune-local --verify-head must skip and leave v2-new intact locally.
$prune_blocked = $prune_offloader->prune_attachment_local( 119, true, false );
pm_assert_same( 'skipped', $prune_blocked['status'], 'Regression 5: prune_attachment_local refuses to prune failed attachment' );
pm_assert_same( 'v2-new', file_get_contents( $tmp_uploads_dir . '/2026/12/mark-guard.jpg' ), 'Regression 5: newer local file v2-new stays safe on disk' );
pm_assert_same( 'v1-old', $fake_client->objects['wp-content/uploads/2026/12/mark-guard.jpg'], 'Regression 5: R2 still has v1-old until retry runs' );

// Normal retry uploads v2-new and only then prunes local file.
$retry_119 = $prune_offloader->offload_attachment( 119, null, false );
pm_assert_same( true, $retry_119['ok'], 'Regression 5: retry uploads v2-new once R2 recovers' );
pm_assert_same( 'synced', get_post_meta( 119, Penalis_Media_Offloader::META_STATUS, true ), 'Regression 5: attachment 119 transitions to synced' );
pm_assert_same( 'v2-new', $fake_client->objects['wp-content/uploads/2026/12/mark-guard.jpg'], 'Regression 5: R2 updated to v2-new' );
pm_assert_true( ! file_exists( $tmp_uploads_dir . '/2026/12/mark-guard.jpg' ), 'Regression 5: v2-new pruned only after R2 upload succeeded' );

// -----------------------------------------------------------------------------
// 21. Keep-local attachment ID protection (PENALIS_MEDIA_R2_KEEP_LOCAL_IDS)
// -----------------------------------------------------------------------------
pm_assert_same(
	array( 8, 20, 5995 ),
	Penalis_Media_Config::parse_attachment_id_list( ' 5995, 8, invalid, -2, 20, 8 ' ),
	'parse_attachment_id_list parses comma/whitespace string, deduplicates, drops invalid, and sorts'
);
pm_assert_same(
	array( 8, 3775 ),
	Penalis_Media_Config::parse_attachment_id_list( array( 3775, '8', 0, -5, 'abc' ) ),
	'parse_attachment_id_list handles mixed arrays cleanly'
);
pm_assert_same( array( 8 ), Penalis_Media_Config::parse_attachment_id_list( 8 ), 'parse_attachment_id_list accepts integer' );
pm_assert_same( array(), Penalis_Media_Config::parse_attachment_id_list( '' ), 'parse_attachment_id_list returns empty array for blank string' );

$keep_ids_cfg = new Penalis_Media_Config(
	array_merge(
		$base_creds,
		array(
			'environment'    => 'production',
			'remove_local'   => true,
			'keep_local_ids' => '120, 8',
		)
	)
);
pm_assert_same( array( 8, 120 ), $keep_ids_cfg->keep_local_ids(), 'keep_local_ids returns normalized sorted IDs' );
pm_assert_same( true, $keep_ids_cfg->should_keep_local_attachment( 120 ), 'should_keep_local_attachment matches protected ID' );
pm_assert_same( false, $keep_ids_cfg->should_keep_local_attachment( 121 ), 'should_keep_local_attachment ignores unprotected ID' );
pm_assert_same( array( 8, 120 ), $keep_ids_cfg->redacted_summary()['keep_local_ids'], 'redacted_summary exposes keep_local_ids' );

$keep_ids_offloader = new Penalis_Media_Offloader( $keep_ids_cfg, $fake_client );

// Protected attachment 120 uploads to R2 (synced) yet keeps local file despite REMOVE_LOCAL=true.
file_put_contents( $tmp_uploads_dir . '/2026/12/site-logo.png', 'site-logo-bytes' );
update_post_meta( 120, '_wp_attached_file', '2026/12/site-logo.png' );
update_post_meta( 120, '_wp_attachment_metadata', array( 'file' => '2026/12/site-logo.png' ) );
$res_120 = $keep_ids_offloader->offload_attachment( 120, null, false );
pm_assert_same( true, $res_120['ok'], 'Protected attachment 120 still offloads to R2' );
pm_assert_same( 'synced', get_post_meta( 120, Penalis_Media_Offloader::META_STATUS, true ), 'Protected attachment 120 marked synced' );
pm_assert_same( 'site-logo-bytes', $fake_client->objects['wp-content/uploads/2026/12/site-logo.png'], 'Protected attachment 120 uploaded to fake R2' );
pm_assert_true( file_exists( $tmp_uploads_dir . '/2026/12/site-logo.png' ), 'Protected attachment 120 retains local copy despite REMOVE_LOCAL=true' );
$meta_120 = get_post_meta( 120, Penalis_Media_Offloader::META_DATA, true );
pm_assert_same( true, $meta_120['local_kept'], 'Protected attachment 120 records local_kept=true' );

// prune_attachment_local skips protected attachment 120 and keeps file intact.
$prune_120 = $keep_ids_offloader->prune_attachment_local( 120, true, false );
pm_assert_same( false, $prune_120['ok'], 'prune_attachment_local refuses protected attachment 120' );
pm_assert_same( 'skipped', $prune_120['status'], 'prune_attachment_local reports skipped for protected ID' );
pm_assert_true( ! empty( $prune_120['skipped'] ), 'prune_attachment_local sets skipped flag for protected ID' );
pm_assert_true( file_exists( $tmp_uploads_dir . '/2026/12/site-logo.png' ), 'Protected attachment 120 remains on disk after prune call' );

// Unprotected attachment 121 still gets pruned normally.
file_put_contents( $tmp_uploads_dir . '/2026/12/user-photo.jpg', 'user-photo-bytes' );
update_post_meta( 121, '_wp_attached_file', '2026/12/user-photo.jpg' );
update_post_meta( 121, '_wp_attachment_metadata', array( 'file' => '2026/12/user-photo.jpg' ) );
$res_121 = $keep_ids_offloader->offload_attachment( 121, null, false );
pm_assert_same( true, $res_121['ok'], 'Unprotected attachment 121 offloads normally' );
pm_assert_true( ! file_exists( $tmp_uploads_dir . '/2026/12/user-photo.jpg' ), 'Unprotected attachment 121 pruned locally when REMOVE_LOCAL=true' );
$meta_121 = get_post_meta( 121, Penalis_Media_Offloader::META_DATA, true );
pm_assert_same( false, $meta_121['local_kept'], 'Unprotected attachment 121 records local_kept=false' );

pm_remove_dir_recursive( $tmp_uploads_dir );

echo "OK: {$pm_assertions} assertions passed\n";
