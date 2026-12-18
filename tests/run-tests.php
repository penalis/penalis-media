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

$GLOBALS['pm_test_env'] = 'local';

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

require_once __DIR__ . '/../includes/class-config.php';
require_once __DIR__ . '/../includes/class-r2-client.php';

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
	$base_creds + array(
		'write_mode'  => 'auto',
		'environment' => 'local',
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

echo "OK: {$pm_assertions} assertions passed\n";
