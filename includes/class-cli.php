<?php
/**
 * WP-CLI commands for Cloudflare R2 status, migration, verification, and pruning.
 *
 * @package Penalis_Media
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Manage Penalis Media Cloudflare R2 offload state and local disk cleanup.
 */
final class Penalis_Media_CLI {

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
	 * Offloader service.
	 *
	 * @var Penalis_Media_Offloader
	 */
	private Penalis_Media_Offloader $offloader;

	/**
	 * Constructor.
	 *
	 * @param Penalis_Media_Config         $config    Configuration instance.
	 * @param Penalis_Media_Storage_Client $client    Storage client.
	 * @param Penalis_Media_Offloader      $offloader Offloader service.
	 */
	public function __construct(
		Penalis_Media_Config $config,
		Penalis_Media_Storage_Client $client,
		Penalis_Media_Offloader $offloader
	) {
		$this->config    = $config;
		$this->client    = $client;
		$this->offloader = $offloader;
	}

	/**
	 * Show current R2 configuration status, write guard state, and attachment counts.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - yaml
	 * ---
	 *
	 * @param string[]             $args       Positional arguments.
	 * @param array<string, mixed> $assoc_args Named CLI flags.
	 * @return void
	 */
	public function status( array $args, array $assoc_args ): void {
		unset( $args );

		$summary = $this->config->redacted_summary();
		$stats   = $this->offloader->get_stats();
		$format  = isset( $assoc_args['format'] ) ? (string) $assoc_args['format'] : 'table';

		$rows = array(
			array(
				'setting' => 'enabled',
				'value'   => ! empty( $summary['enabled'] ) ? 'true' : 'false',
			),
			array(
				'setting' => 'environment',
				'value'   => (string) $summary['environment'],
			),
			array(
				'setting' => 'write_mode',
				'value'   => (string) $summary['write_mode'],
			),
			array(
				'setting' => 'can_write',
				'value'   => ! empty( $summary['can_write'] ) ? 'true' : 'false',
			),
			array(
				'setting' => 'write_guard_reason',
				'value'   => (string) $summary['write_guard_reason'],
			),
			array(
				'setting' => 'can_rewrite_urls',
				'value'   => ! empty( $summary['can_rewrite_urls'] ) ? 'true' : 'false',
			),
			array(
				'setting' => 'rewrite_content',
				'value'   => ! empty( $summary['rewrite_content'] ) ? 'true' : 'false',
			),
			array(
				'setting' => 'bucket',
				'value'   => '' !== (string) $summary['bucket'] ? (string) $summary['bucket'] : '(not set)',
			),
			array(
				'setting' => 'public_url',
				'value'   => '' !== (string) $summary['public_url'] ? (string) $summary['public_url'] : '(not set)',
			),
			array(
				'setting' => 'prefix',
				'value'   => '' !== (string) $summary['prefix'] ? (string) $summary['prefix'] : '(bucket root)',
			),
			array(
				'setting' => 'should_remove_local',
				'value'   => ! empty( $summary['should_remove_local'] ) ? 'true' : 'false',
			),
			array(
				'setting' => 'keep_local_ids',
				'value'   => ! empty( $summary['keep_local_ids'] ) ? implode( ',', $summary['keep_local_ids'] ) : '(none)',
			),
			array(
				'setting' => 'attachments_total',
				'value'   => (string) $stats['total'],
			),
			array(
				'setting' => 'attachments_synced',
				'value'   => (string) $stats['synced'],
			),
			array(
				'setting' => 'attachments_failed',
				'value'   => (string) $stats['failed'],
			),
			array(
				'setting' => 'attachments_local_only',
				'value'   => (string) $stats['local_only'],
			),
		);

		\WP_CLI\Utils\format_items( $format, $rows, array( 'setting', 'value' ) );
	}

	/**
	 * Test read connectivity to the configured R2 bucket via signed HEAD request.
	 *
	 * @subcommand test-connection
	 * @param string[]             $args       Positional arguments.
	 * @param array<string, mixed> $assoc_args Named CLI flags.
	 * @return void
	 */
	public function test_connection( array $args, array $assoc_args ): void {
		unset( $args, $assoc_args );

		$result = $this->client->test_connection();
		if ( ! empty( $result['ok'] ) ) {
			\WP_CLI::success(
				sprintf(
					'Connected to R2 bucket "%s" (HTTP %d).',
					$this->config->bucket(),
					(int) $result['status']
				)
			);
			return;
		}

		\WP_CLI::error(
			sprintf(
				'R2 connection failed (HTTP %d): %s',
				(int) ( $result['status'] ?? 0 ),
				(string) ( $result['error'] ?? 'Unknown error.' )
			)
		);
	}

	/**
	 * Mark attachments already copied via rclone as synced in WordPress metadata.
	 *
	 * ## OPTIONS
	 *
	 * [--dry-run]
	 * : Simulate and print counts without modifying postmeta.
	 *
	 * [--verify-head]
	 * : Verify every object exists in R2 via HEAD before marking synced.
	 *
	 * [--limit=<n>]
	 * : Maximum attachments to mark (0 = all).
	 * ---
	 * default: 0
	 * ---
	 *
	 * @subcommand mark-synced
	 * @param string[]             $args       Positional arguments.
	 * @param array<string, mixed> $assoc_args Named CLI flags.
	 * @return void
	 */
	public function mark_synced( array $args, array $assoc_args ): void {
		unset( $args );

		$dry_run     = isset( $assoc_args['dry-run'] );
		$verify_head = isset( $assoc_args['verify-head'] );
		$limit       = isset( $assoc_args['limit'] ) ? max( 0, (int) $assoc_args['limit'] ) : 0;

		if ( '' === $this->config->bucket() ) {
			\WP_CLI::error( 'PENALIS_MEDIA_R2_BUCKET must be configured.' );
		}

		if ( $verify_head && ! $this->config->has_credentials() ) {
			\WP_CLI::error( 'R2 credentials are required when using --verify-head.' );
		}

		$marked  = 0;
		$skipped = 0;
		$missing = 0;
		$errors  = 0;
		$last_id = 0;

		while ( true ) {
			$ids = $this->fetch_attachment_id_chunk( $last_id, 100 );
			if ( empty( $ids ) ) {
				break;
			}

			foreach ( $ids as $att_id ) {
				$last_id = $att_id;
				if ( $limit > 0 && $marked >= $limit ) {
					break 2;
				}

				$res = $this->offloader->mark_attachment_synced( $att_id, $verify_head, $dry_run );
				if ( ! empty( $res['skipped'] ) ) {
					++$skipped;
					continue;
				}

				if ( ! empty( $res['ok'] ) ) {
					++$marked;
				} elseif ( 'missing_in_r2' === $res['status'] ) {
					++$missing;
					\WP_CLI::warning( sprintf( 'Attachment #%d: %s', $att_id, $res['error'] ) );
				} else {
					++$errors;
					\WP_CLI::warning( sprintf( 'Attachment #%d: %s', $att_id, $res['error'] ) );
				}
			}

			$this->free_wp_runtime_memory();
		}

		$verb = $dry_run ? 'Would mark synced' : 'Marked synced';
		\WP_CLI::success(
			sprintf(
				'%s: %d, already synced/skipped: %d, missing in R2: %d, errors: %d.',
				$verb,
				$marked,
				$skipped,
				$missing,
				$errors
			)
		);
	}

	/**
	 * Upload untracked or failed attachments to R2 via PHP.
	 *
	 * ## OPTIONS
	 *
	 * [--status=<status>]
	 * : Target attachments ('untracked', 'failed', or 'all').
	 * ---
	 * default: untracked
	 * options:
	 *   - untracked
	 *   - failed
	 *   - all
	 * ---
	 *
	 * [--limit=<n>]
	 * : Maximum eligible attachments to process (0 = all).
	 * ---
	 * default: 100
	 * ---
	 *
	 * [--force]
	 * : Re-upload even if already marked synced.
	 *
	 * [--dry-run]
	 * : Count eligible attachments without uploading.
	 *
	 * @param string[]             $args       Positional arguments.
	 * @param array<string, mixed> $assoc_args Named CLI flags.
	 * @return void
	 */
	public function offload( array $args, array $assoc_args ): void {
		unset( $args );

		$target_status = isset( $assoc_args['status'] ) ? (string) $assoc_args['status'] : 'untracked';
		$limit         = isset( $assoc_args['limit'] ) ? max( 0, (int) $assoc_args['limit'] ) : 100;
		$force         = isset( $assoc_args['force'] );
		$dry_run       = isset( $assoc_args['dry-run'] );

		if ( ! in_array( $target_status, array( 'untracked', 'failed', 'all' ), true ) ) {
			\WP_CLI::error( 'Invalid --status value. Use untracked, failed, or all.' );
		}

		if ( ! $dry_run && ! $this->config->can_write() ) {
			\WP_CLI::error( $this->config->write_guard_reason() );
		}

		$processed = 0;
		$synced    = 0;
		$failed    = 0;
		$skipped   = 0;
		$last_id   = 0;

		while ( true ) {
			$ids = $this->fetch_attachment_id_chunk( $last_id, 100 );
			if ( empty( $ids ) ) {
				break;
			}

			foreach ( $ids as $att_id ) {
				$last_id    = $att_id;
				$cur_status = (string) get_post_meta( $att_id, Penalis_Media_Offloader::META_STATUS, true );

				if ( 'untracked' === $target_status && '' !== $cur_status ) {
					continue;
				}
				if ( 'failed' === $target_status && 'failed' !== $cur_status ) {
					continue;
				}
				if ( 'all' === $target_status && ! $force && 'synced' === $cur_status ) {
					continue;
				}

				if ( $limit > 0 && $processed >= $limit ) {
					break 2;
				}

				++$processed;

				if ( $dry_run ) {
					continue;
				}

				$res = $this->offloader->offload_attachment( $att_id, null, $force );
				if ( ! empty( $res['ok'] ) ) {
					if ( ! empty( $res['skipped'] ) ) {
						++$skipped;
					} else {
						++$synced;
					}
				} else {
					++$failed;
					\WP_CLI::warning( sprintf( 'Attachment #%d failed: %s', $att_id, $res['error'] ) );
				}
			}

			$this->free_wp_runtime_memory();
		}

		if ( $dry_run ) {
			\WP_CLI::success( sprintf( 'Dry run (%s): %d attachments matched.', $target_status, $processed ) );
			return;
		}

		\WP_CLI::success(
			sprintf(
				'Processed %d attachments — synced: %d, skipped: %d, failed: %d.',
				$processed,
				$synced,
				$skipped,
				$failed
			)
		);
	}

	/**
	 * Verify that synced attachment objects exist in R2 via HEAD requests.
	 *
	 * ## OPTIONS
	 *
	 * [--limit=<n>]
	 * : Maximum synced attachments to verify (0 = all).
	 * ---
	 * default: 500
	 * ---
	 *
	 * [--offset=<n>]
	 * : Number of synced attachments to skip before starting verification.
	 * ---
	 * default: 0
	 * ---
	 *
	 * @param string[]             $args       Positional arguments.
	 * @param array<string, mixed> $assoc_args Named CLI flags.
	 * @return void
	 */
	public function verify( array $args, array $assoc_args ): void {
		unset( $args );

		if ( ! $this->config->has_credentials() ) {
			\WP_CLI::error( 'R2 credentials are required to verify objects.' );
		}

		$limit  = isset( $assoc_args['limit'] ) ? max( 0, (int) $assoc_args['limit'] ) : 500;
		$offset = isset( $assoc_args['offset'] ) ? max( 0, (int) $assoc_args['offset'] ) : 0;

		$checked      = 0;
		$seen_synced  = 0;
		$ok_count     = 0;
		$missing_objs = 0;
		$errors       = 0;
		$last_id      = 0;

		while ( true ) {
			$ids = $this->fetch_attachment_id_chunk( $last_id, 100 );
			if ( empty( $ids ) ) {
				break;
			}

			foreach ( $ids as $att_id ) {
				$last_id = $att_id;
				if ( 'synced' !== (string) get_post_meta( $att_id, Penalis_Media_Offloader::META_STATUS, true ) ) {
					continue;
				}

				++$seen_synced;
				if ( $seen_synced <= $offset ) {
					continue;
				}

				if ( $limit > 0 && $checked >= $limit ) {
					break 2;
				}

				++$checked;
				$data  = get_post_meta( $att_id, Penalis_Media_Offloader::META_DATA, true );
				$files = is_array( $data ) && ! empty( $data['files'] ) && is_array( $data['files'] )
					? $data['files']
					: $this->offloader->collect_attachment_files( $att_id );

				$all_present = true;
				foreach ( $files as $rel ) {
					if ( ! is_string( $rel ) ) {
						continue;
					}
					$key = $this->config->object_key( $rel );
					if ( '' === $key ) {
						continue;
					}
					$head = $this->client->head_object( $key );
					if ( empty( $head['ok'] ) ) {
						++$errors;
						$all_present = false;
						\WP_CLI::warning( sprintf( 'Attachment #%d HEAD error on %s: %s', $att_id, $key, $head['error'] ) );
						break;
					}
					if ( empty( $head['exists'] ) ) {
						++$missing_objs;
						$all_present = false;
						\WP_CLI::warning( sprintf( 'Attachment #%d missing in R2: %s', $att_id, $key ) );
					}
				}

				if ( $all_present ) {
					++$ok_count;
				}
			}

			$this->free_wp_runtime_memory();
		}

		$summary = sprintf(
			'Verified %d synced attachments — ok: %d, missing objects: %d, request errors: %d.',
			$checked,
			$ok_count,
			$missing_objs,
			$errors
		);

		if ( $missing_objs > 0 || $errors > 0 ) {
			\WP_CLI::error( $summary );
		}

		\WP_CLI::success( $summary );
	}

	/**
	 * Delete local copies of synced attachments to reclaim VPS disk space.
	 *
	 * ## OPTIONS
	 *
	 * [--dry-run]
	 * : Report removable file and byte counts without deleting anything.
	 *
	 * [--verify-head]
	 * : Verify every object exists in R2 via HEAD before removing local files.
	 *
	 * [--limit=<n>]
	 * : Maximum synced attachments to prune (0 = all).
	 * ---
	 * default: 0
	 * ---
	 *
	 * [--exclude-ids=<ids>]
	 * : Comma-separated attachment IDs to preserve locally in addition to PENALIS_MEDIA_R2_KEEP_LOCAL_IDS.
	 *
	 * @subcommand prune-local
	 * @param string[]             $args       Positional arguments.
	 * @param array<string, mixed> $assoc_args Named CLI flags.
	 * @return void
	 */
	public function prune_local( array $args, array $assoc_args ): void {
		unset( $args );

		$dry_run         = isset( $assoc_args['dry-run'] );
		$verify_head     = isset( $assoc_args['verify-head'] );
		$limit           = isset( $assoc_args['limit'] ) ? max( 0, (int) $assoc_args['limit'] ) : 0;
		$cli_exclude_ids = isset( $assoc_args['exclude-ids'] )
			? Penalis_Media_Config::parse_attachment_id_list( $assoc_args['exclude-ids'] )
			: array();
		$exclude_map     = array_fill_keys(
			array_merge( $this->config->keep_local_ids(), $cli_exclude_ids ),
			true
		);

		if ( ! $dry_run && ! $this->config->can_write() ) {
			\WP_CLI::error( $this->config->write_guard_reason() );
		}

		if ( $verify_head && ! $this->config->has_credentials() ) {
			\WP_CLI::error( 'R2 credentials are required when using --verify-head.' );
		}

		$pruned_attachments = 0;
		$pruned_files       = 0;
		$bytes_freed        = 0;
		$skipped            = 0;
		$errors             = 0;
		$last_id            = 0;

		while ( true ) {
			$ids = $this->fetch_attachment_id_chunk( $last_id, 100 );
			if ( empty( $ids ) ) {
				break;
			}

			foreach ( $ids as $att_id ) {
				$last_id = $att_id;
				if ( 'synced' !== (string) get_post_meta( $att_id, Penalis_Media_Offloader::META_STATUS, true ) ) {
					continue;
				}

				if ( isset( $exclude_map[ $att_id ] ) ) {
					++$skipped;
					continue;
				}

				if ( $limit > 0 && $pruned_attachments >= $limit ) {
					break 2;
				}

				$res = $this->offloader->prune_attachment_local( $att_id, $verify_head, $dry_run );
				if ( empty( $res['ok'] ) ) {
					if ( ! empty( $res['skipped'] ) ) {
						++$skipped;
					} else {
						++$errors;
						\WP_CLI::warning( sprintf( 'Attachment #%d prune failed: %s', $att_id, $res['error'] ) );
					}
					continue;
				}

				if ( $res['files_removed'] > 0 ) {
					++$pruned_attachments;
					$pruned_files += $res['files_removed'];
					$bytes_freed  += $res['bytes_freed'];
				} else {
					++$skipped;
				}
			}

			$this->free_wp_runtime_memory();
		}

		$mb_freed = number_format( $bytes_freed / 1048576, 2 );
		$verb     = $dry_run ? 'Would prune' : 'Pruned';

		\WP_CLI::success(
			sprintf(
				'%s %d files across %d attachments (%s MB freed), skipped: %d, errors: %d.',
				$verb,
				$pruned_files,
				$pruned_attachments,
				$mb_freed,
				$skipped,
				$errors
			)
		);
	}

	/**
	 * Fetch attachment IDs strictly greater than a cursor ID in ascending order.
	 *
	 * @param int $after_id Cursor ID.
	 * @param int $batch    Maximum IDs to fetch.
	 * @return int[]
	 */
	private function fetch_attachment_id_chunk( int $after_id, int $batch = 100 ): array {
		global $wpdb;

		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || empty( $wpdb->posts ) ) {
			return array();
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Keyset cursor query for memory-safe WP-CLI batch iteration.
		$results = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts}
				WHERE post_type = 'attachment'
				AND post_status NOT IN ('trash', 'auto-draft')
				AND ID > %d
				ORDER BY ID ASC
				LIMIT %d",
				$after_id,
				$batch
			)
		);

		return is_array( $results ) ? array_map( 'intval', $results ) : array();
	}

	/**
	 * Release WordPress object cache runtime memory between large CLI batches.
	 *
	 * @return void
	 */
	private function free_wp_runtime_memory(): void {
		if ( function_exists( 'wp_cache_flush_runtime' ) ) {
			wp_cache_flush_runtime();
		}
	}
}
