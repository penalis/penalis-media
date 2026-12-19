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
	 * Tracks attachments mid-way through wp_create_image_subsizes() so intermediate
	 * wp_update_attachment_metadata() calls defer until wp_generate_attachment_metadata.
	 *
	 * @var array<int, bool>
	 */
	private array $pending_generation = array();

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
			add_action( 'add_attachment', array( $this, 'on_add_attachment' ), 10, 1 );
			add_filter( 'intermediate_image_sizes_advanced', array( $this, 'on_intermediate_sizes_advanced' ), 1, 3 );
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
			$same_target     = $this->config->matches_storage_target( $existing_data );
			$existing_files  = isset( $existing_data['files'] ) && is_array( $existing_data['files'] )
				? array_values( array_filter( $existing_data['files'], 'is_string' ) )
				: array();
			$existing_synced = $same_target
				? self::extract_synced_files( $existing_status, $existing_data )
				: array();
			$existing_failed = array();
			if ( $same_target && ! empty( $existing_data['failed_files'] ) && is_array( $existing_data['failed_files'] ) ) {
				foreach ( $existing_data['failed_files'] as $raw_failed ) {
					if ( is_string( $raw_failed ) ) {
						$clean_failed = ltrim( str_replace( '\\', '/', trim( $raw_failed ) ), '/' );
						if ( '' !== $clean_failed ) {
							$existing_failed[] = $clean_failed;
						}
					}
				}
				$existing_failed = array_values( array_unique( $existing_failed ) );
			}

			$files_to_upload = $files;
			if ( ! $force && $same_target && ! empty( $existing_synced ) ) {
				$files_to_upload = array_values(
					array_unique(
						array_merge(
							array_diff( $files, $existing_synced ),
							array_intersect( $files, $existing_failed )
						)
					)
				);
				if ( empty( $files_to_upload ) && 'synced' === $existing_status && empty( $existing_failed ) ) {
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
				$recorded_files   = $same_target
					? array_values( array_unique( array_merge( $existing_files, $files ) ) )
					: $files;
				$remaining_failed = array_values( array_unique( array_merge( $existing_failed, $files_to_upload ) ) );
				return $this->record_failure_state(
					$attachment_id,
					$meta,
					$recorded_files,
					$existing_status,
					$existing_data,
					$existing_synced,
					$remaining_failed,
					'WordPress uploads base directory is unavailable.',
					array()
				);
			}

			$meta = $this->populate_missing_filesizes( $meta, $basedir, $files );

			$items         = array();
			$key_to_rel    = array();
			$local_paths   = array();
			$missing_local = array();
			$pruned_synced = array();

			foreach ( $files_to_upload as $rel ) {
				$local_path = $basedir . '/' . $rel;
				$object_key = $this->config->object_key( $rel );

				if ( '' !== $object_key
					&& $same_target
					&& in_array( $rel, $existing_synced, true )
					&& ! in_array( $rel, $existing_failed, true )
					&& ( ! is_file( $local_path ) || ! is_readable( $local_path ) ) ) {
					$pruned_synced[] = $rel;
					continue;
				}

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

			if ( empty( $items )
				&& empty( $missing_local )
				&& ! empty( $pruned_synced )
				&& 'synced' === $existing_status
				&& empty( $existing_failed ) ) {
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

			$merged_files     = $same_target
				? array_values( array_unique( array_merge( $existing_files, $files ) ) )
				: $files;
			$merged_synced    = $same_target
				? array_values( array_unique( array_merge( $existing_synced, $uploaded ) ) )
				: $uploaded;
			$remaining_failed = array_values(
				array_unique(
					array_merge(
						array_diff( array_intersect( $existing_failed, $files ), $uploaded ),
						$failed
					)
				)
			);

			if ( ! empty( $remaining_failed ) || ( empty( $uploaded ) && ! empty( $items ) ) || empty( $merged_synced ) ) {
				if ( '' === $first_error ) {
					$first_error = 'R2 upload failed.';
				}
				return $this->record_failure_state(
					$attachment_id,
					$meta,
					$merged_files,
					$existing_status,
					$existing_data,
					$merged_synced,
					$remaining_failed,
					$first_error,
					$uploaded
				);
			}

			if ( $this->config->should_remove_local() && ! $this->config->should_keep_local_attachment( $attachment_id ) ) {
				foreach ( $merged_synced as $rel ) {
					if ( self::is_excluded_relative_path( $rel ) || '' === $this->config->object_key( $rel ) ) {
						continue;
					}
					$path = $basedir . '/' . $rel;
					if ( is_file( $path ) ) {
						self::delete_local_file( $path );
					}
				}
			}

			$local_kept = false;
			foreach ( $merged_files as $rel ) {
				if ( file_exists( $basedir . '/' . $rel ) ) {
					$local_kept = true;
					break;
				}
			}

			$prev_attempts = $same_target ? (int) ( $existing_data['attempts'] ?? 0 ) : 0;

			update_post_meta( $attachment_id, self::META_STATUS, 'synced' );
			update_post_meta(
				$attachment_id,
				self::META_DATA,
				array(
					'bucket'       => $this->config->bucket(),
					'prefix'       => $this->config->prefix(),
					'files'        => $merged_files,
					'synced_files' => $merged_synced,
					'failed_files' => array(),
					'local_kept'   => $local_kept,
					'synced_at'    => gmdate( 'c' ),
					'last_error'   => '',
					'attempts'     => $prev_attempts + 1,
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
	 * Mark newly created attachments so intermediate sub-size metadata saves do not trigger per-size uploads.
	 *
	 * @param int|string $attachment_id Attachment ID.
	 * @return void
	 */
	public function on_add_attachment( $attachment_id ): void {
		$att_id = (int) $attachment_id;
		if ( $att_id > 0 ) {
			$this->pending_generation[ $att_id ] = true;
		}
	}

	/**
	 * Mark attachments entering wp_create_image_subsizes() / wp_generate_attachment_metadata().
	 *
	 * @param mixed      $new_sizes     Sizes to generate.
	 * @param mixed      $image_meta    Current attachment metadata.
	 * @param int|string $attachment_id Attachment ID.
	 * @return mixed
	 */
	public function on_intermediate_sizes_advanced( $new_sizes, $image_meta = array(), $attachment_id = 0 ) {
		unset( $image_meta );

		$att_id = (int) $attachment_id;
		if ( $att_id > 0 ) {
			$this->pending_generation[ $att_id ] = true;
		}

		return $new_sizes;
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

		$att_id = (int) $attachment_id;
		unset( $this->pending_generation[ $att_id ] );

		if ( ! is_array( $metadata ) ) {
			return $metadata;
		}

		try {
			$result = $this->offload_attachment( $att_id, $metadata, false );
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

		$att_id = (int) $attachment_id;
		if ( ! empty( $this->pending_generation[ $att_id ] ) ) {
			return $metadata;
		}

		try {
			$result = $this->offload_attachment( $att_id, $metadata, false );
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

		$status = (string) get_post_meta( $att_id, self::META_STATUS, true );
		$data   = get_post_meta( $att_id, self::META_DATA, true );
		if ( ! is_array( $data ) || ! $this->config->matches_bucket_for_read( $data ) ) {
			return $filepath;
		}

		$relative_path = $this->derive_relative_path_from_local( $filepath, $att_id );
		if ( '' === $relative_path || self::is_excluded_relative_path( $relative_path ) ) {
			return $filepath;
		}

		$synced_files = self::extract_synced_files( $status, $data );
		if ( ! in_array( $relative_path, $synced_files, true ) ) {
			return $filepath;
		}

		$prefix_override = array_key_exists( 'prefix', $data ) ? (string) $data['prefix'] : null;
		$object_key      = $this->config->object_key( $relative_path, $prefix_override );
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

		if ( ! $this->config->can_write() ) {
			return $summary;
		}

		$batch_limit    = max( 1, $limit );
		$chunk_size     = min( 100, max( 30, $batch_limit * 3 ) );
		$now            = time();
		$has_more_retry = false;
		$last_id        = 0;
		$offset         = 0;
		$seen_ids       = array();

		while ( $summary['processed'] < $batch_limit ) {
			$chunk_ids = $this->fetch_failed_attachment_ids_chunk( $last_id, $offset, $chunk_size );
			if ( empty( $chunk_ids ) ) {
				break;
			}

			$new_in_chunk       = 0;
			$succeeded_in_chunk = 0;

			foreach ( $chunk_ids as $raw_id ) {
				$att_id = (int) $raw_id;
				if ( $att_id <= 0 ) {
					continue;
				}
				if ( $att_id > $last_id ) {
					$last_id = $att_id;
				}
				if ( isset( $seen_ids[ $att_id ] ) ) {
					continue;
				}
				$seen_ids[ $att_id ] = true;
				++$new_in_chunk;

				$data = get_post_meta( $att_id, self::META_DATA, true );
				$data = is_array( $data ) ? $data : array();

				$attempts      = (int) ( $data['attempts'] ?? 0 );
				$next_retry_at = (int) ( $data['next_retry_at'] ?? 0 );

				if ( $attempts >= self::MAX_RETRY_ATTEMPTS ) {
					continue;
				}

				if ( $summary['processed'] >= $batch_limit ) {
					$has_more_retry = true;
					break 2;
				}

				if ( $next_retry_at > $now ) {
					$has_more_retry = true;
					continue;
				}

				$res = $this->offload_attachment( $att_id, null, false );
				++$summary['processed'];

				if ( ! empty( $res['ok'] ) ) {
					++$summary['synced'];
					++$succeeded_in_chunk;
				} else {
					++$summary['failed'];
					$has_more_retry = true;
				}
			}

			if ( 0 === $new_in_chunk || count( $chunk_ids ) < $chunk_size ) {
				break;
			}

			$offset += max( 0, count( $chunk_ids ) - $succeeded_in_chunk );

			if ( $summary['processed'] >= $batch_limit ) {
				$has_more_retry = true;
				break;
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
	 * Fetch a paginated chunk of failed attachment IDs ordered by ID ascending.
	 *
	 * Prefers keyset pagination (`ID > $after_id`) via `$wpdb` so attachments whose status flips
	 * to `synced` mid-scan never shift subsequent offsets, with an offset fallback when `$wpdb`
	 * is unavailable (e.g. standalone unit tests).
	 *
	 * @param int $after_id   Minimum exclusive attachment ID for keyset scan.
	 * @param int $offset     Fallback offset when `$wpdb` is unavailable.
	 * @param int $chunk_size Maximum rows to fetch in this chunk.
	 * @return int[]
	 */
	private function fetch_failed_attachment_ids_chunk( int $after_id, int $offset, int $chunk_size ): array {
		global $wpdb;

		if ( isset( $wpdb )
			&& is_object( $wpdb )
			&& method_exists( $wpdb, 'prepare' )
			&& method_exists( $wpdb, 'get_col' )
			&& ! empty( $wpdb->posts )
			&& ! empty( $wpdb->postmeta ) ) {
			$sql = $wpdb->prepare(
				"SELECT DISTINCT p.ID
				FROM {$wpdb->posts} AS p
				INNER JOIN {$wpdb->postmeta} AS pm
					ON pm.post_id = p.ID
					AND pm.meta_key = %s
					AND pm.meta_value = 'failed'
				WHERE p.post_type = 'attachment'
					AND p.post_status = 'inherit'
					AND p.ID > %d
				ORDER BY p.ID ASC
				LIMIT %d",
				self::META_STATUS,
				$after_id,
				$chunk_size
			);

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Prepared above; keyset-paginated retry scan over failed R2 attachments.
			$rows = $wpdb->get_col( $sql );

			return is_array( $rows ) ? array_map( 'intval', $rows ) : array();
		}

		if ( ! function_exists( 'get_posts' ) ) {
			return array();
		}

		$attachment_ids = get_posts(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'fields'         => 'ids',
				'posts_per_page' => $chunk_size,
				'offset'         => max( 0, $offset ),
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

		return is_array( $attachment_ids ) ? array_map( 'intval', $attachment_ids ) : array();
	}

	/**
	 * Compute attachment offload counts for admin diagnostics and WP-CLI status.
	 *
	 * @return array{total: int, synced: int, failed: int, local_only: int}
	 */
	public function get_stats(): array {
		global $wpdb;

		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || empty( $wpdb->posts ) || empty( $wpdb->postmeta ) ) {
			return array(
				'total'      => 0,
				'synced'     => 0,
				'failed'     => 0,
				'local_only' => 0,
			);
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Lightweight admin/CLI aggregate count.
		$total = (int) $wpdb->get_var(
			"SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_status NOT IN ('trash', 'auto-draft')"
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Lightweight admin/CLI aggregate count.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT pm.meta_value AS status, COUNT(DISTINCT p.ID) AS cnt
				FROM {$wpdb->posts} p
				INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = %s
				WHERE p.post_type = 'attachment' AND p.post_status NOT IN ('trash', 'auto-draft')
				GROUP BY pm.meta_value",
				self::META_STATUS
			),
			ARRAY_A
		);

		$synced = 0;
		$failed = 0;
		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				$status = isset( $row['status'] ) ? (string) $row['status'] : '';
				$count  = isset( $row['cnt'] ) ? (int) $row['cnt'] : 0;
				if ( 'synced' === $status ) {
					$synced = $count;
				} elseif ( 'failed' === $status ) {
					$failed = $count;
				}
			}
		}

		return array(
			'total'      => $total,
			'synced'     => $synced,
			'failed'     => $failed,
			'local_only' => max( 0, $total - $synced - $failed ),
		);
	}

	/**
	 * Mark an attachment as synced to R2 (used after bulk rclone migration).
	 *
	 * @param int  $attachment_id Attachment post ID.
	 * @param bool $verify_head   Verify every object exists in R2 via HEAD before marking synced.
	 * @param bool $dry_run       Simulate without modifying postmeta.
	 * @return array{ok: bool, status: string, files: string[], local_kept: bool, error: string, skipped?: bool}
	 */
	public function mark_attachment_synced( int $attachment_id, bool $verify_head = false, bool $dry_run = false ): array {
		if ( $attachment_id <= 0 ) {
			return array(
				'ok'         => false,
				'status'     => 'skipped',
				'files'      => array(),
				'local_kept' => true,
				'error'      => 'Invalid attachment ID.',
				'skipped'    => true,
			);
		}

		if ( '' === $this->config->bucket() ) {
			return array(
				'ok'         => false,
				'status'     => 'error',
				'files'      => array(),
				'local_kept' => true,
				'error'      => 'PENALIS_MEDIA_R2_BUCKET must be configured before marking attachments synced.',
			);
		}

		$files = $this->collect_attachment_files( $attachment_id );
		if ( empty( $files ) ) {
			return array(
				'ok'         => false,
				'status'     => 'skipped',
				'files'      => array(),
				'local_kept' => true,
				'error'      => 'No eligible attachment files found.',
				'skipped'    => true,
			);
		}

		$existing_status = (string) get_post_meta( $attachment_id, self::META_STATUS, true );
		$existing_raw    = get_post_meta( $attachment_id, self::META_DATA, true );
		$existing_data   = is_array( $existing_raw ) ? $existing_raw : array();
		$existing_synced = self::extract_synced_files( $existing_status, $existing_data );
		$existing_failed = array();
		if ( ! empty( $existing_data['failed_files'] ) && is_array( $existing_data['failed_files'] ) ) {
			foreach ( $existing_data['failed_files'] as $raw_failed ) {
				if ( is_string( $raw_failed ) ) {
					$clean_failed = ltrim( str_replace( '\\', '/', trim( $raw_failed ) ), '/' );
					if ( '' !== $clean_failed ) {
						$existing_failed[] = $clean_failed;
					}
				}
			}
			$existing_failed = array_values( array_unique( $existing_failed ) );
		}

		if ( 'synced' === $existing_status
			&& $this->config->matches_storage_target( $existing_data )
			&& empty( array_diff( $files, $existing_synced ) ) ) {
			return array(
				'ok'         => true,
				'status'     => 'already_synced',
				'files'      => $files,
				'local_kept' => isset( $existing_data['local_kept'] ) ? (bool) $existing_data['local_kept'] : true,
				'error'      => '',
				'skipped'    => true,
			);
		}

		if ( 'failed' === $existing_status
			&& $this->config->matches_storage_target( $existing_data )
			&& ! empty( $existing_failed ) ) {
			return array(
				'ok'         => false,
				'status'     => 'pending_failed',
				'files'      => $files,
				'local_kept' => isset( $existing_data['local_kept'] ) ? (bool) $existing_data['local_kept'] : true,
				'error'      => 'Attachment has pending failed uploads on this target; run `wp penalis-media offload --status=failed` instead of `mark-synced`.',
			);
		}

		if ( $verify_head ) {
			if ( ! $this->config->has_credentials() ) {
				return array(
					'ok'         => false,
					'status'     => 'error',
					'files'      => $files,
					'local_kept' => true,
					'error'      => 'R2 credentials are required for --verify-head.',
				);
			}

			foreach ( $files as $rel ) {
				$key  = $this->config->object_key( $rel );
				$head = $this->client->head_object( $key );
				if ( empty( $head['ok'] ) ) {
					return array(
						'ok'         => false,
						'status'     => 'error',
						'files'      => $files,
						'local_kept' => true,
						'error'      => (string) ( $head['error'] ?? 'R2 HEAD check failed.' ),
					);
				}
				if ( empty( $head['exists'] ) ) {
					return array(
						'ok'         => false,
						'status'     => 'missing_in_r2',
						'files'      => $files,
						'local_kept' => true,
						'error'      => sprintf( 'Object missing in R2: %s', $key ),
					);
				}
			}
		}

		$basedir    = $this->resolve_uploads_basedir();
		$local_kept = true;
		if ( '' !== $basedir ) {
			$local_kept = false;
			foreach ( $files as $rel ) {
				if ( file_exists( $basedir . '/' . $rel ) ) {
					$local_kept = true;
					break;
				}
			}
		}

		if ( ! $dry_run ) {
			update_post_meta( $attachment_id, self::META_STATUS, 'synced' );
			update_post_meta(
				$attachment_id,
				self::META_DATA,
				array(
					'bucket'       => $this->config->bucket(),
					'prefix'       => $this->config->prefix(),
					'files'        => $files,
					'synced_files' => $files,
					'failed_files' => array(),
					'local_kept'   => $local_kept,
					'synced_at'    => gmdate( 'c' ),
					'last_error'   => '',
					'attempts'     => 1,
				)
			);
		}

		return array(
			'ok'         => true,
			'status'     => 'synced',
			'files'      => $files,
			'local_kept' => $local_kept,
			'error'      => '',
		);
	}

	/**
	 * Delete local copies of an already-synced attachment to reclaim VPS disk space.
	 *
	 * Never touches excluded local-only folders (`penalis-avatars/`, `rank-math/`),
	 * attachments listed in `PENALIS_MEDIA_R2_KEEP_LOCAL_IDS`,
	 * or attachments synced to a different bucket.
	 *
	 * @param int  $attachment_id Attachment post ID.
	 * @param bool $verify_head   Verify every object exists in R2 via HEAD before deleting local files.
	 * @param bool $dry_run       Count removable files and bytes without deleting.
	 * @return array{ok: bool, status: string, files_removed: int, bytes_freed: int, error: string, skipped?: bool}
	 */
	public function prune_attachment_local( int $attachment_id, bool $verify_head = false, bool $dry_run = false ): array {
		if ( $attachment_id <= 0 ) {
			return array(
				'ok'            => false,
				'status'        => 'skipped',
				'files_removed' => 0,
				'bytes_freed'   => 0,
				'error'         => 'Invalid attachment ID.',
				'skipped'       => true,
			);
		}

		if ( $this->config->should_keep_local_attachment( $attachment_id ) ) {
			return array(
				'ok'            => false,
				'status'        => 'skipped',
				'files_removed' => 0,
				'bytes_freed'   => 0,
				'error'         => 'Attachment is protected by PENALIS_MEDIA_R2_KEEP_LOCAL_IDS.',
				'skipped'       => true,
			);
		}

		$status = (string) get_post_meta( $attachment_id, self::META_STATUS, true );
		$data   = get_post_meta( $attachment_id, self::META_DATA, true );

		if ( 'synced' !== $status || ! is_array( $data ) || empty( $data['files'] ) || ! is_array( $data['files'] ) ) {
			return array(
				'ok'            => false,
				'status'        => 'skipped',
				'files_removed' => 0,
				'bytes_freed'   => 0,
				'error'         => 'Attachment is not synced to R2.',
				'skipped'       => true,
			);
		}

		if ( ! $this->config->matches_storage_target( $data ) ) {
			return array(
				'ok'            => false,
				'status'        => 'skipped',
				'files_removed' => 0,
				'bytes_freed'   => 0,
				'error'         => 'Attachment storage target does not match configured bucket and prefix.',
				'skipped'       => true,
			);
		}

		$basedir = $this->resolve_uploads_basedir();
		if ( '' === $basedir ) {
			return array(
				'ok'            => false,
				'status'        => 'error',
				'files_removed' => 0,
				'bytes_freed'   => 0,
				'error'         => 'WordPress uploads base directory is unavailable.',
			);
		}

		$valid_files = array();
		foreach ( self::extract_synced_files( $status, $data ) as $raw_rel ) {
			if ( ! is_string( $raw_rel ) ) {
				continue;
			}
			$rel = ltrim( str_replace( '\\', '/', trim( $raw_rel ) ), '/' );
			if ( '' === $rel || self::is_excluded_relative_path( $rel ) || '' === $this->config->object_key( $rel ) ) {
				continue;
			}
			$valid_files[] = $rel;
		}

		if ( empty( $valid_files ) ) {
			return array(
				'ok'            => false,
				'status'        => 'skipped',
				'files_removed' => 0,
				'bytes_freed'   => 0,
				'error'         => 'No prunable attachment files recorded.',
				'skipped'       => true,
			);
		}

		if ( $verify_head ) {
			if ( ! $this->config->has_credentials() ) {
				return array(
					'ok'            => false,
					'status'        => 'error',
					'files_removed' => 0,
					'bytes_freed'   => 0,
					'error'         => 'R2 credentials are required for --verify-head.',
				);
			}

			foreach ( $valid_files as $rel ) {
				$key  = $this->config->object_key( $rel );
				$head = $this->client->head_object( $key );
				if ( empty( $head['ok'] ) || empty( $head['exists'] ) ) {
					return array(
						'ok'            => false,
						'status'        => 'missing_in_r2',
						'files_removed' => 0,
						'bytes_freed'   => 0,
						'error'         => ! empty( $head['error'] )
							? (string) $head['error']
							: sprintf( 'Object missing in R2: %s', $key ),
					);
				}
			}
		}

		$files_removed = 0;
		$bytes_freed   = 0;
		$all_removed   = true;

		foreach ( $valid_files as $rel ) {
			$local_path = $basedir . '/' . $rel;
			if ( ! is_file( $local_path ) ) {
				continue;
			}

			$size  = filesize( $local_path );
			$bytes = false !== $size ? (int) $size : 0;

			if ( $dry_run ) {
				++$files_removed;
				$bytes_freed += $bytes;
				continue;
			}

			if ( self::delete_local_file( $local_path ) ) {
				++$files_removed;
				$bytes_freed += $bytes;
			} else {
				$all_removed = false;
			}
		}

		if ( ! $dry_run && $all_removed ) {
			$data['local_kept'] = false;
			update_post_meta( $attachment_id, self::META_DATA, $data );
		}

		return array(
			'ok'            => true,
			'status'        => $files_removed > 0 ? 'pruned' : 'already_pruned',
			'files_removed' => $files_removed,
			'bytes_freed'   => $bytes_freed,
			'error'         => '',
		);
	}

	/**
	 * Extract normalized relative paths confirmed present in R2 from attachment metadata.
	 *
	 * Preserves backward compatibility with v1.0.0 metadata that recorded `files` without
	 * an explicit `synced_files` key while `status === 'synced'`.
	 *
	 * @param string $status    Current `_penalis_media_r2_status` value.
	 * @param mixed  $meta_data Current `_penalis_media_r2` value.
	 * @return string[]
	 */
	public static function extract_synced_files( string $status, $meta_data ): array {
		if ( ! is_array( $meta_data ) ) {
			return array();
		}

		$raw_list = null;
		if ( isset( $meta_data['synced_files'] ) && is_array( $meta_data['synced_files'] ) ) {
			$raw_list = $meta_data['synced_files'];
		} elseif ( 'synced' === $status && isset( $meta_data['files'] ) && is_array( $meta_data['files'] ) ) {
			$raw_list = $meta_data['files'];
		}

		if ( null === $raw_list ) {
			return array();
		}

		$normalized = array();
		foreach ( $raw_list as $rel ) {
			if ( ! is_string( $rel ) ) {
				continue;
			}
			$clean = ltrim( str_replace( '\\', '/', trim( $rel ) ), '/' );
			if ( '' !== $clean ) {
				$normalized[] = $clean;
			}
		}

		return array_values( array_unique( $normalized ) );
	}

	/**
	 * Persist failed offload state while keeping all local files intact.
	 *
	 * Preserves active previously synced target metadata (bucket/prefix/synced_files) when a
	 * cross-target or prefix migration fails so existing R2 URLs keep resolving until confirmed
	 * at the new target. Also preserves `failed_files` independently of `synced_files` so failed
	 * `--force` re-uploads are retried cleanly before any local deletion occurs.
	 *
	 * @param int                  $attachment_id   Attachment ID.
	 * @param array<string, mixed> $meta            Attachment metadata.
	 * @param string[]             $files           Attachment relative paths.
	 * @param string               $existing_status Previous offload status.
	 * @param array<string, mixed> $existing_data   Previous offload metadata.
	 * @param string[]             $synced_files    Relative paths confirmed present in active R2 target.
	 * @param string[]             $failed          Relative paths whose latest upload failed.
	 * @param string               $error           Error summary.
	 * @param string[]             $uploaded_now    Relative paths successfully uploaded in this attempt.
	 * @return array{ok: bool, status: string, uploaded: string[], failed: string[], error: string, metadata: array<string, mixed>}
	 */
	private function record_failure_state(
		int $attachment_id,
		array $meta,
		array $files,
		string $existing_status,
		array $existing_data,
		array $synced_files,
		array $failed,
		string $error,
		array $uploaded_now = array()
	): array {
		$same_target            = $this->config->matches_storage_target( $existing_data );
		$prev_bucket            = (string) ( $existing_data['bucket'] ?? '' );
		$prev_synced            = self::extract_synced_files( $existing_status, $existing_data );
		$has_active_prev_target = ! $same_target && '' !== $prev_bucket && ! empty( $prev_synced );

		$synced_clean = array_values( array_unique( array_filter( $synced_files, 'is_string' ) ) );
		$failed_clean = array_values( array_unique( array_filter( $failed, 'is_string' ) ) );

		if ( $has_active_prev_target ) {
			$prev_pending = isset( $existing_data['pending_target'] ) && is_array( $existing_data['pending_target'] )
				? $existing_data['pending_target']
				: array();
			$same_pending = 'failed' === $existing_status
				&& ! empty( $prev_pending )
				&& $this->config->matches_storage_target( $prev_pending );
			$attempts     = $same_pending
				? (int) ( $existing_data['attempts'] ?? 0 ) + 1
				: 1;

			$next_retry_at = time() + self::retry_delay_seconds( $attempts );

			$prev_files  = isset( $existing_data['files'] ) && is_array( $existing_data['files'] )
				? array_values( array_unique( array_filter( $existing_data['files'], 'is_string' ) ) )
				: $prev_synced;
			$prev_failed = isset( $existing_data['failed_files'] ) && is_array( $existing_data['failed_files'] )
				? array_values( array_unique( array_filter( $existing_data['failed_files'], 'is_string' ) ) )
				: array();
			$prev_prefix = array_key_exists( 'prefix', $existing_data )
				? (string) $existing_data['prefix']
				: '';

			$saved_data = array(
				'bucket'         => $prev_bucket,
				'prefix'         => $prev_prefix,
				'files'          => $prev_files,
				'synced_files'   => $prev_synced,
				'failed_files'   => $prev_failed,
				'local_kept'     => isset( $existing_data['local_kept'] ) ? (bool) $existing_data['local_kept'] : false,
				'synced_at'      => (string) ( $existing_data['synced_at'] ?? '' ),
				'pending_target' => array(
					'bucket'       => $this->config->bucket(),
					'prefix'       => $this->config->prefix(),
					'failed_files' => $failed_clean,
				),
				'last_error'     => $error,
				'attempts'       => $attempts,
				'next_retry_at'  => $next_retry_at,
			);
		} else {
			$attempts      = ( 'failed' === $existing_status && $same_target )
				? (int) ( $existing_data['attempts'] ?? 0 ) + 1
				: 1;
			$next_retry_at = time() + self::retry_delay_seconds( $attempts );

			$saved_data = array(
				'bucket'        => $this->config->bucket(),
				'prefix'        => $this->config->prefix(),
				'files'         => $files,
				'synced_files'  => $synced_clean,
				'failed_files'  => $failed_clean,
				'local_kept'    => true,
				'synced_at'     => $same_target ? (string) ( $existing_data['synced_at'] ?? '' ) : '',
				'last_error'    => $error,
				'attempts'      => $attempts,
				'next_retry_at' => $next_retry_at,
			);
		}

		update_post_meta( $attachment_id, self::META_STATUS, 'failed' );
		update_post_meta( $attachment_id, self::META_DATA, $saved_data );

		if ( $attempts < self::MAX_RETRY_ATTEMPTS && function_exists( 'wp_next_scheduled' ) && function_exists( 'wp_schedule_single_event' ) ) {
			if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
				wp_schedule_single_event( $next_retry_at, self::CRON_HOOK );
			}
		}

		return array(
			'ok'       => false,
			'status'   => 'failed',
			'uploaded' => array_values( array_unique( array_filter( $uploaded_now, 'is_string' ) ) ),
			'failed'   => $failed_clean,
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
