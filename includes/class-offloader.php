<?php
/**
 * Core media offload orchestration, fail-open retry queue, and image-edit restore.
 *
 * @package Penalis_Media
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Coordinates attachment uploads, R2 deletion, retry scheduling, and local pruning.
 */
final class Penalis_Media_Offloader {

	/**
	 * Attachment meta key holding sync status ('synced' | 'failed').
	 */
	public const META_STATUS = '_penalis_media_r2_status';

	/**
	 * Attachment meta key holding structured offload metadata.
	 */
	public const META_DATA = '_penalis_media_r2';

	/**
	 * WP-Cron hook name for retrying failed offloads.
	 */
	public const CRON_HOOK = 'penalis_media_retry_failed_offloads';

	/**
	 * Custom WP-Cron schedule key (15 minutes).
	 */
	public const CRON_SCHEDULE = 'penalis_media_fifteen_minutes';

	/**
	 * Maximum automatic retry attempts before requiring manual CLI/admin intervention.
	 */
	public const MAX_RETRY_ATTEMPTS = 5;

	/**
	 * Top-level upload subdirectories that remain local and are never offloaded.
	 */
	public const EXCLUDED_PREFIXES = array(
		'penalis-avatars/',
		'rank-math/',
	);

	/**
	 * Configuration instance.
	 *
	 * @var Penalis_Media_Config
	 */
	private Penalis_Media_Config $config;

	/**
	 * Object storage client.
	 *
	 * @var Penalis_Media_Storage_Client
	 */
	private Penalis_Media_Storage_Client $client;

	/**
	 * Re-entry guard keyed by attachment ID.
	 *
	 * @var array<int, bool>
	 */
	private array $active_ids = array();

	/**
	 * Constructor.
	 *
	 * @param Penalis_Media_Config         $config Configuration instance.
	 * @param Penalis_Media_Storage_Client $client Storage client implementation.
	 */
	public function __construct( Penalis_Media_Config $config, Penalis_Media_Storage_Client $client ) {
		$this->config = $config;
		$this->client = $client;
	}

	/**
	 * Check whether a relative uploads path belongs to a local-only excluded directory.
	 *
	 * @param string $relative_path Path relative to uploads basedir.
	 * @return bool
	 */
	public static function is_excluded_relative_path( string $relative_path ): bool {
		$normalized = ltrim( str_replace( '\\', '/', trim( $relative_path ) ), '/' );
		if ( '' === $normalized ) {
			return false;
		}

		foreach ( self::EXCLUDED_PREFIXES as $prefix ) {
			if ( 0 === stripos( $normalized, $prefix ) || rtrim( $prefix, '/' ) === strtolower( $normalized ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Calculate backoff delay in seconds for a retry attempt number (1-indexed).
	 *
	 * @param int $attempts Current failure attempt count.
	 * @return int Delay in seconds (15m, 30m, 1h, 2h, 4h).
	 */
	public static function retry_delay_seconds( int $attempts ): int {
		$step = max( 0, min( 4, $attempts - 1 ) );

		return 900 * ( 1 << $step );
	}

	/**
	 * Register WordPress hooks for attachment lifecycle, image editing, and retry cron.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		// phpcs:ignore WordPress.WP.CronInterval.ChangeDetected -- Interval is 900 seconds (15 minutes), well above WordPress minimum.
		add_filter( 'cron_schedules', array( $this, 'filter_cron_schedules' ) );
		add_action( self::CRON_HOOK, array( $this, 'retry_failed_batch' ) );

		if ( $this->config->can_write() ) {
			add_filter( 'wp_generate_attachment_metadata', array( $this, 'on_generate_attachment_metadata' ), 99, 3 );
			add_filter( 'wp_update_attachment_metadata', array( $this, 'on_update_attachment_metadata' ), 99, 2 );
			add_action( 'delete_attachment', array( $this, 'on_delete_attachment' ), 10, 1 );
		}

		if ( $this->config->is_enabled() && $this->config->has_credentials() ) {
			add_filter( 'load_image_to_edit_path', array( $this, 'on_load_image_to_edit_path' ), 10, 3 );
		}
	}

	/**
	 * Register the 15-minute cron schedule used for failed offload retries.
	 *
	 * @param mixed $schedules Existing cron schedules.
	 * @return array<string, array<string, mixed>>
	 */
	public function filter_cron_schedules( $schedules ): array {
		if ( ! is_array( $schedules ) ) {
			$schedules = array();
		}

		if ( ! isset( $schedules[ self::CRON_SCHEDULE ] ) ) {
			$interval                         = defined( 'MINUTE_IN_SECONDS' ) ? 15 * MINUTE_IN_SECONDS : 900;
			$schedules[ self::CRON_SCHEDULE ] = array(
				'interval' => $interval,
				'display'  => __( 'Every 15 Minutes (Penalis Media)', 'penalis-media' ),
			);
		}

		return $schedules;
	}

	/**
	 * Collect deduplicated, validated relative paths belonging to an attachment.
	 *
	 * Includes primary file, `-scaled` / `original_image`, generated sub-sizes,
	 * and WordPress multi-MIME `sources` (e.g. WebP/AVIF variants).
	 *
	 * @param int                       $attachment_id Attachment post ID.
	 * @param array<string, mixed>|null $metadata      Optional attachment metadata array.
	 * @return string[]
	 */
	public function collect_attachment_files( int $attachment_id, ?array $metadata = null ): array {
		if ( $attachment_id <= 0 ) {
			return array();
		}

		if ( null === $metadata ) {
			$stored_meta = get_post_meta( $attachment_id, '_wp_attachment_metadata', true );
			$metadata    = is_array( $stored_meta ) ? $stored_meta : array();
		}

		$attached_file = (string) get_post_meta( $attachment_id, '_wp_attached_file', true );
		$meta_file     = ! empty( $metadata['file'] ) && is_string( $metadata['file'] ) ? $metadata['file'] : '';
		$primary_ref   = '' !== $meta_file ? $meta_file : $attached_file;
		$base_dir      = self::extract_relative_dir( $primary_ref );

		$candidates = array();
		if ( '' !== $attached_file ) {
			$candidates[] = $attached_file;
		}
		if ( '' !== $meta_file ) {
			$candidates[] = $meta_file;
		}

		if ( ! empty( $metadata['original_image'] ) && is_string( $metadata['original_image'] ) ) {
			$candidates[] = self::join_relative_path( $base_dir, $metadata['original_image'] );
		}

		if ( ! empty( $metadata['sources'] ) && is_array( $metadata['sources'] ) ) {
			foreach ( $metadata['sources'] as $source ) {
				if ( is_array( $source ) && ! empty( $source['file'] ) && is_string( $source['file'] ) ) {
					$candidates[] = self::join_relative_path( $base_dir, $source['file'] );
				}
			}
		}

		if ( ! empty( $metadata['sizes'] ) && is_array( $metadata['sizes'] ) ) {
			foreach ( $metadata['sizes'] as $size_data ) {
				if ( ! is_array( $size_data ) ) {
					continue;
				}
				if ( ! empty( $size_data['file'] ) && is_string( $size_data['file'] ) ) {
					$candidates[] = self::join_relative_path( $base_dir, $size_data['file'] );
				}
				if ( ! empty( $size_data['sources'] ) && is_array( $size_data['sources'] ) ) {
					foreach ( $size_data['sources'] as $source ) {
						if ( is_array( $source ) && ! empty( $source['file'] ) && is_string( $source['file'] ) ) {
							$candidates[] = self::join_relative_path( $base_dir, $source['file'] );
						}
					}
				}
			}
		}

		$clean = array();
		$seen  = array();

		foreach ( $candidates as $candidate ) {
			$normalized = ltrim( str_replace( '\\', '/', trim( (string) $candidate ) ), '/' );
			if ( '' === $normalized || self::is_excluded_relative_path( $normalized ) ) {
				continue;
			}
			if ( '' === $this->config->object_key( $normalized ) ) {
				continue;
			}
			if ( ! isset( $seen[ $normalized ] ) ) {
				$seen[ $normalized ] = true;
				$clean[]             = $normalized;
			}
		}

		return $clean;
	}

	/**
	 * Upload an attachment and all its variants to R2 with atomic sync tracking.
	 *
	 * Fail-open guarantee: if any file upload fails, the attachment is marked
	 * `'failed'`, local files are never deleted, and a background retry is queued.
	 *
	 * @param int                       $attachment_id Attachment post ID.
	 * @param array<string, mixed>|null $metadata      Optional attachment metadata array.
	 * @param bool                      $force         Whether to force re-upload when already synced.
	 * @return array{
	 *     ok: bool,
	 *     status: string,
	 *     uploaded: string[],
	 *     failed: string[],
	 *     error: string,
	 *     metadata: array<string, mixed>,
	 *     skipped?: bool
	 * }
	 */
	public function offload_attachment( int $attachment_id, ?array $metadata = null, bool $force = false ): array {
		$stored_meta = get_post_meta( $attachment_id, '_wp_attachment_metadata', true );
		$meta        = is_array( $metadata ) ? $metadata : ( is_array( $stored_meta ) ? $stored_meta : array() );

		if ( $attachment_id <= 0 ) {
			return array(
				'ok'       => false,
				'status'   => 'skipped',
				'uploaded' => array(),
				'failed'   => array(),
				'error'    => 'Invalid attachment ID.',
				'metadata' => $meta,
			);
		}

		if ( ! empty( $this->active_ids[ $attachment_id ] ) ) {
			return array(
				'ok'       => true,
				'status'   => (string) get_post_meta( $attachment_id, self::META_STATUS, true ),
				'uploaded' => array(),
				'failed'   => array(),
				'error'    => '',
				'metadata' => $meta,
				'skipped'  => true,
			);
		}

		if ( ! $this->config->can_write() ) {
			return array(
				'ok'       => false,
				'status'   => 'skipped',
				'uploaded' => array(),
				'failed'   => array(),
				'error'    => $this->config->write_guard_reason(),
				'metadata' => $meta,
				'skipped'  => true,
			);
		}

		$this->active_ids[ $attachment_id ] = true;

		try {
			$files = $this->collect_attachment_files( $attachment_id, $meta );
			if ( empty( $files ) ) {
				return array(
					'ok'       => false,
					'status'   => 'skipped',
					'uploaded' => array(),
					'failed'   => array(),
					'error'    => 'No eligible local files found for attachment.',
					'metadata' => $meta,
					'skipped'  => true,
				);
			}

			$existing_status = (string) get_post_meta( $attachment_id, self::META_STATUS, true );
			$existing_raw    = get_post_meta( $attachment_id, self::META_DATA, true );
			$existing_data   = is_array( $existing_raw ) ? $existing_raw : array();
			$same_bucket     = (string) ( $existing_data['bucket'] ?? '' ) === $this->config->bucket();
			$existing_files  = isset( $existing_data['files'] ) && is_array( $existing_data['files'] )
				? array_values( array_filter( $existing_data['files'], 'is_string' ) )
				: array();

			if ( ! $force && 'synced' === $existing_status && $same_bucket ) {
				$new_files = array_diff( $files, $existing_files );
				if ( empty( $new_files ) ) {
					return array(
						'ok'       => true,
						'status'   => 'synced',
						'uploaded' => array(),
						'failed'   => array(),
						'error'    => '',
						'metadata' => $meta,
						'skipped'  => true,
					);
				}
			}

			$basedir = $this->resolve_uploads_basedir();
			if ( '' === $basedir ) {
				return $this->record_failure_state(
					$attachment_id,
					$meta,
					$files,
					$existing_status,
					$existing_data,
					array(),
					$files,
					'WordPress uploads base directory is unavailable.'
				);
			}

			$meta = $this->populate_missing_filesizes( $meta, $basedir, $files );

			$items         = array();
			$key_to_rel    = array();
			$local_paths   = array();
			$missing_local = array();

			foreach ( $files as $rel ) {
				$local_path = $basedir . '/' . $rel;
				$object_key = $this->config->object_key( $rel );

				if ( '' === $object_key || ! is_file( $local_path ) || ! is_readable( $local_path ) ) {
					$missing_local[] = $rel;
					continue;
				}

				$local_paths[ $rel ]       = $local_path;
				$key_to_rel[ $object_key ] = $rel;
				$items[]                   = array(
					'key'  => $object_key,
					'path' => $local_path,
				);
			}

			$uploaded    = array();
			$failed      = $missing_local;
			$first_error = ! empty( $missing_local ) ? 'One or more attachment files are missing on local disk.' : '';

			if ( ! empty( $items ) ) {
				$batch_results = $this->client->put_batch( $items );
				foreach ( $items as $item ) {
					$obj_key = (string) $item['key'];
					$rel     = $key_to_rel[ $obj_key ];
					$res     = $batch_results[ $obj_key ] ?? array(
						'ok'    => false,
						'error' => 'Missing transfer result.',
					);

					if ( ! empty( $res['ok'] ) ) {
						$uploaded[] = $rel;
					} else {
						$failed[] = $rel;
						if ( '' === $first_error && ! empty( $res['error'] ) ) {
							$first_error = (string) $res['error'];
						}
					}
				}
			}

			if ( ! empty( $failed ) || empty( $uploaded ) ) {
				if ( '' === $first_error ) {
					$first_error = 'R2 upload failed.';
				}
				return $this->record_failure_state(
					$attachment_id,
					$meta,
					$files,
					$existing_status,
					$existing_data,
					$uploaded,
					$failed,
					$first_error
				);
			}

			$merged_files = $same_bucket
				? array_values( array_unique( array_merge( $existing_files, $files ) ) )
				: $files;

			$local_kept = true;
			if ( $this->config->should_remove_local() ) {
				$all_removed = true;
				foreach ( $local_paths as $path ) {
					if ( ! self::delete_local_file( $path ) ) {
						$all_removed = false;
					}
				}
				$local_kept = ! $all_removed;
			}

			$prev_attempts = $same_bucket ? (int) ( $existing_data['attempts'] ?? 0 ) : 0;

			update_post_meta( $attachment_id, self::META_STATUS, 'synced' );
			update_post_meta(
				$attachment_id,
				self::META_DATA,
				array(
					'bucket'     => $this->config->bucket(),
					'prefix'     => $this->config->prefix(),
					'files'      => $merged_files,
					'local_kept' => $local_kept,
					'synced_at'  => gmdate( 'c' ),
					'last_error' => '',
					'attempts'   => $prev_attempts + 1,
				)
			);

			return array(
				'ok'       => true,
				'status'   => 'synced',
				'uploaded' => $uploaded,
				'failed'   => array(),
				'error'    => '',
				'metadata' => $meta,
			);
		} finally {
			unset( $this->active_ids[ $attachment_id ] );
		}
	}

	/**
	 * Handle initial attachment metadata generation right after upload.
	 *
	 * @param mixed  $metadata      Generated attachment metadata.
	 * @param int    $attachment_id Attachment ID.
	 * @param string $context       Metadata generation context.
	 * @return mixed
	 */
	public function on_generate_attachment_metadata( $metadata, $attachment_id, $context = 'create' ) {
		unset( $context );

		if ( ! is_array( $metadata ) ) {
			return $metadata;
		}

		try {
			$result = $this->offload_attachment( (int) $attachment_id, $metadata, false );
			return is_array( $result['metadata'] ) ? $result['metadata'] : $metadata;
		} catch ( \Throwable $e ) {
			return $metadata;
		}
	}

	/**
	 * Handle attachment metadata updates (e.g. image edits or regenerated sizes).
	 *
	 * @param mixed $metadata      Updated attachment metadata.
	 * @param int   $attachment_id Attachment ID.
	 * @return mixed
	 */
	public function on_update_attachment_metadata( $metadata, $attachment_id ) {
		if ( ! is_array( $metadata ) ) {
			return $metadata;
		}

		try {
			$result = $this->offload_attachment( (int) $attachment_id, $metadata, false );
			return is_array( $result['metadata'] ) ? $result['metadata'] : $metadata;
		} catch ( \Throwable $e ) {
			return $metadata;
		}
	}

	/**
	 * Remove all recorded R2 objects when an attachment is permanently deleted.
	 *
	 * @param int|string $attachment_id Attachment ID being deleted.
	 * @return void
	 */
	public function on_delete_attachment( $attachment_id ): void {
		$att_id = (int) $attachment_id;
		if ( $att_id <= 0 || ! $this->config->can_write() ) {
			return;
		}

		$data = get_post_meta( $att_id, self::META_DATA, true );
		if ( ! is_array( $data ) || empty( $data['files'] ) || ! is_array( $data['files'] ) ) {
			return;
		}

		$bucket = (string) ( $data['bucket'] ?? '' );
		if ( '' === $bucket || $bucket !== $this->config->bucket() ) {
			return;
		}

		$saved_prefix = isset( $data['prefix'] )
			? trim( str_replace( '\\', '/', (string) $data['prefix'] ), '/' )
			: $this->config->prefix();

		$keys = array();
		foreach ( $data['files'] as $rel ) {
			if ( ! is_string( $rel ) ) {
				continue;
			}
			$clean_rel = ltrim( str_replace( '\\', '/', trim( $rel ) ), '/' );
			if ( '' === $clean_rel || '' === $this->config->object_key( $clean_rel ) ) {
				continue;
			}
			$keys[] = '' !== $saved_prefix ? $saved_prefix . '/' . $clean_rel : $clean_rel;
		}

		if ( empty( $keys ) ) {
			return;
		}

		$this->client->delete_batch( array_values( array_unique( $keys ) ) );
	}

	/**
	 * Restore a missing local file on demand from R2 when wp-admin Image Editor loads it.
	 *
	 * @param string|false $filepath      Resolved local file path.
	 * @param int|string   $attachment_id Attachment ID.
	 * @param string|int[] $size          Requested image size.
	 * @return string|false
	 */
	public function on_load_image_to_edit_path( $filepath, $attachment_id, $size = 'full' ) {
		unset( $size );

		$att_id = (int) $attachment_id;
		if ( ! is_string( $filepath ) || '' === $filepath || file_exists( $filepath ) ) {
			return $filepath;
		}

		if ( $att_id <= 0 || ! $this->config->is_enabled() || ! $this->config->has_credentials() ) {
			return $filepath;
		}

		if ( 'synced' !== (string) get_post_meta( $att_id, self::META_STATUS, true ) ) {
			return $filepath;
		}

		$data = get_post_meta( $att_id, self::META_DATA, true );
		if ( ! is_array( $data ) || (string) ( $data['bucket'] ?? '' ) !== $this->config->bucket() ) {
			return $filepath;
		}

		$relative_path = $this->derive_relative_path_from_local( $filepath, $att_id );
		if ( '' === $relative_path || self::is_excluded_relative_path( $relative_path ) ) {
			return $filepath;
		}

		$object_key = $this->config->object_key( $relative_path );
		if ( '' === $object_key ) {
			return $filepath;
		}

		$parent_dir = dirname( $filepath );
		if ( ! is_dir( $parent_dir ) && function_exists( 'wp_mkdir_p' ) ) {
			wp_mkdir_p( $parent_dir );
		}

		$this->client->get_object_to_file( $object_key, $filepath );

		return $filepath;
	}

	/**
	 * Retry failed attachment offloads eligible under exponential backoff.
	 *
	 * @param int $limit Maximum eligible attachments to retry per run.
	 * @return array{processed: int, synced: int, failed: int}
	 */
	public function retry_failed_batch( int $limit = 10 ): array {
		$summary = array(
			'processed' => 0,
			'synced'    => 0,
			'failed'    => 0,
		);

		if ( ! $this->config->can_write() || ! function_exists( 'get_posts' ) ) {
			return $summary;
		}

		$batch_limit    = max( 1, $limit );
		$attachment_ids = get_posts(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'fields'         => 'ids',
				'posts_per_page' => $batch_limit * 3,
				'no_found_rows'  => true,
				'orderby'        => 'ID',
				'order'          => 'ASC',
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Small bounded cron/CLI batch looking up failed R2 attachments only.
				'meta_query'     => array(
					array(
						'key'   => self::META_STATUS,
						'value' => 'failed',
					),
				),
			)
		);

		if ( ! is_array( $attachment_ids ) || empty( $attachment_ids ) ) {
			return $summary;
		}

		$now            = time();
		$has_more_retry = false;

		foreach ( $attachment_ids as $raw_id ) {
			$att_id = (int) $raw_id;
			$data   = get_post_meta( $att_id, self::META_DATA, true );
			$data   = is_array( $data ) ? $data : array();

			$attempts      = (int) ( $data['attempts'] ?? 0 );
			$next_retry_at = (int) ( $data['next_retry_at'] ?? 0 );

			if ( $attempts >= self::MAX_RETRY_ATTEMPTS ) {
				continue;
			}

			if ( $summary['processed'] >= $batch_limit ) {
				$has_more_retry = true;
				break;
			}

			if ( $next_retry_at > $now ) {
				$has_more_retry = true;
				continue;
			}

			$res = $this->offload_attachment( $att_id, null, true );
			++$summary['processed'];

			if ( ! empty( $res['ok'] ) ) {
				++$summary['synced'];
			} else {
				++$summary['failed'];
				$has_more_retry = true;
			}
		}

		if ( $has_more_retry && function_exists( 'wp_next_scheduled' ) && function_exists( 'wp_schedule_single_event' ) ) {
			if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
				wp_schedule_single_event( $now + 900, self::CRON_HOOK );
			}
		}

		return $summary;
	}

	/**
	 * Persist failed offload state while keeping all local files intact.
	 *
	 * @param int                  $attachment_id   Attachment ID.
	 * @param array<string, mixed> $meta            Attachment metadata.
	 * @param string[]             $files           Attachment relative paths.
	 * @param string               $existing_status Previous offload status.
	 * @param array<string, mixed> $existing_data   Previous offload metadata.
	 * @param string[]             $uploaded        Relative paths that succeeded before abort.
	 * @param string[]             $failed          Relative paths that failed.
	 * @param string               $error           Error summary.
	 * @return array{ok: bool, status: string, uploaded: string[], failed: string[], error: string, metadata: array<string, mixed>}
	 */
	private function record_failure_state(
		int $attachment_id,
		array $meta,
		array $files,
		string $existing_status,
		array $existing_data,
		array $uploaded,
		array $failed,
		string $error
	): array {
		$same_bucket = (string) ( $existing_data['bucket'] ?? '' ) === $this->config->bucket();
		$attempts    = ( 'failed' === $existing_status && $same_bucket )
			? (int) ( $existing_data['attempts'] ?? 0 ) + 1
			: 1;

		$next_retry_at = time() + self::retry_delay_seconds( $attempts );

		update_post_meta( $attachment_id, self::META_STATUS, 'failed' );
		update_post_meta(
			$attachment_id,
			self::META_DATA,
			array(
				'bucket'        => $this->config->bucket(),
				'prefix'        => $this->config->prefix(),
				'files'         => $files,
				'local_kept'    => true,
				'synced_at'     => $same_bucket ? (string) ( $existing_data['synced_at'] ?? '' ) : '',
				'last_error'    => $error,
				'attempts'      => $attempts,
				'next_retry_at' => $next_retry_at,
			)
		);

		if ( $attempts < self::MAX_RETRY_ATTEMPTS && function_exists( 'wp_next_scheduled' ) && function_exists( 'wp_schedule_single_event' ) ) {
			if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
				wp_schedule_single_event( $next_retry_at, self::CRON_HOOK );
			}
		}

		return array(
			'ok'       => false,
			'status'   => 'failed',
			'uploaded' => $uploaded,
			'failed'   => $failed,
			'error'    => $error,
			'metadata' => $meta,
		);
	}

	/**
	 * Populate missing filesize metadata from local disk prior to any deletion.
	 *
	 * Ensures SEO/admin plugins (e.g. Rank Math) retain accurate sizes once local files are pruned.
	 *
	 * @param array<string, mixed> $meta    Attachment metadata.
	 * @param string               $basedir Uploads basedir without trailing slash.
	 * @param string[]             $files   Attachment relative paths.
	 * @return array<string, mixed>
	 */
	private function populate_missing_filesizes( array $meta, string $basedir, array $files ): array {
		$primary_rel = ! empty( $meta['file'] ) && is_string( $meta['file'] )
			? ltrim( str_replace( '\\', '/', $meta['file'] ), '/' )
			: $files[0];

		if ( ! isset( $meta['filesize'] ) || (int) $meta['filesize'] <= 0 ) {
			$primary_path = $basedir . '/' . $primary_rel;
			if ( is_file( $primary_path ) ) {
				$size = filesize( $primary_path );
				if ( false !== $size ) {
					$meta['filesize'] = (int) $size;
				}
			}
		}

		$base_dir = self::extract_relative_dir( $primary_rel );
		if ( ! empty( $meta['sizes'] ) && is_array( $meta['sizes'] ) ) {
			foreach ( $meta['sizes'] as $size_key => $size_data ) {
				if ( ! is_array( $size_data ) || empty( $size_data['file'] ) || ! is_string( $size_data['file'] ) ) {
					continue;
				}
				if ( isset( $size_data['filesize'] ) && (int) $size_data['filesize'] > 0 ) {
					continue;
				}
				$rel  = self::join_relative_path( $base_dir, $size_data['file'] );
				$path = $basedir . '/' . $rel;
				if ( is_file( $path ) ) {
					$size = filesize( $path );
					if ( false !== $size ) {
						$meta['sizes'][ $size_key ]['filesize'] = (int) $size;
					}
				}
			}
		}

		return $meta;
	}

	/**
	 * Resolve the local uploads base directory without trailing slash.
	 *
	 * @return string
	 */
	private function resolve_uploads_basedir(): string {
		if ( ! function_exists( 'wp_upload_dir' ) ) {
			return '';
		}

		$uploads = wp_upload_dir();
		if ( ! is_array( $uploads ) || ! empty( $uploads['error'] ) || empty( $uploads['basedir'] ) ) {
			return '';
		}

		return rtrim( str_replace( '\\', '/', (string) $uploads['basedir'] ), '/' );
	}

	/**
	 * Derive a relative uploads path from an absolute local filepath.
	 *
	 * @param string $filepath      Absolute local filepath.
	 * @param int    $attachment_id Attachment ID fallback.
	 * @return string
	 */
	private function derive_relative_path_from_local( string $filepath, int $attachment_id ): string {
		$normalized_path = str_replace( '\\', '/', $filepath );
		$basedir         = $this->resolve_uploads_basedir();

		if ( '' !== $basedir ) {
			$prefix = $basedir . '/';
			if ( 0 === strpos( $normalized_path, $prefix ) ) {
				return substr( $normalized_path, strlen( $prefix ) );
			}
		}

		$attached_file = (string) get_post_meta( $attachment_id, '_wp_attached_file', true );
		if ( '' !== $attached_file && basename( $attached_file ) === basename( $normalized_path ) ) {
			return ltrim( str_replace( '\\', '/', $attached_file ), '/' );
		}

		return '';
	}

	/**
	 * Delete a local file safely using wp_delete_file when present.
	 *
	 * @param string $local_path Absolute path to local file.
	 * @return bool True if the file no longer exists on disk.
	 */
	private static function delete_local_file( string $local_path ): bool {
		if ( ! file_exists( $local_path ) ) {
			return true;
		}

		if ( function_exists( 'wp_delete_file' ) ) {
			wp_delete_file( $local_path );
		} else {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Standalone test fallback when wp_delete_file is not defined.
			unlink( $local_path );
		}

		return ! file_exists( $local_path );
	}

	/**
	 * Extract the relative subdirectory for a file path (empty string at uploads root).
	 *
	 * @param string $relative_path Relative path (e.g. '2026/12/senja.jpg').
	 * @return string
	 */
	private static function extract_relative_dir( string $relative_path ): string {
		$normalized = ltrim( str_replace( '\\', '/', trim( $relative_path ) ), '/' );
		if ( '' === $normalized ) {
			return '';
		}

		$dir = dirname( $normalized );
		if ( '.' === $dir || '' === $dir || '/' === $dir ) {
			return '';
		}

		return trim( $dir, '/' );
	}

	/**
	 * Join a relative directory with a child filename or relative subpath.
	 *
	 * @param string $base_dir Relative directory.
	 * @param string $child    Filename or relative path.
	 * @return string
	 */
	private static function join_relative_path( string $base_dir, string $child ): string {
		$clean_child = ltrim( str_replace( '\\', '/', trim( $child ) ), '/' );
		if ( '' === $clean_child ) {
			return '';
		}

		if ( false !== strpos( $clean_child, '/' ) || '' === $base_dir ) {
			return $clean_child;
		}

		return $base_dir . '/' . $clean_child;
	}
}
