<?php
/**
 * WordPress Admin status screen and Media Library R2 status column.
 *
 * @package Penalis_Media
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Provides read-only R2 configuration diagnostics, connection testing, and Media Library indicators.
 */
final class Penalis_Media_Admin {

	/**
	 * Settings page slug under Settings -> Penalis Media.
	 */
	public const PAGE_SLUG = 'penalis-media-settings';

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
	 * Register WordPress admin hooks.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_post_penalis_media_test_connection', array( $this, 'handle_test_connection' ) );

		if ( defined( 'PENALIS_MEDIA_BASENAME' ) ) {
			add_filter( 'plugin_action_links_' . PENALIS_MEDIA_BASENAME, array( $this, 'filter_plugin_action_links' ) );
		}

		add_filter( 'manage_media_columns', array( $this, 'filter_media_columns' ) );
		add_action( 'manage_media_custom_column', array( $this, 'render_media_column' ), 10, 2 );
	}

	/**
	 * Register Settings -> Penalis Media submenu page.
	 *
	 * @return void
	 */
	public function register_menu(): void {
		add_options_page(
			__( 'Penalis Media', 'penalis-media' ),
			__( 'Penalis Media', 'penalis-media' ),
			'manage_options',
			self::PAGE_SLUG,
			array( $this, 'render_settings_page' )
		);
	}

	/**
	 * Prepend a Settings link to the Plugins list action links.
	 *
	 * @param string[] $links Existing action links.
	 * @return string[]
	 */
	public function filter_plugin_action_links( $links ): array {
		if ( ! is_array( $links ) ) {
			$links = array();
		}

		$url      = admin_url( 'options-general.php?page=' . self::PAGE_SLUG );
		$settings = sprintf(
			'<a href="%s">%s</a>',
			esc_url( $url ),
			esc_html__( 'Settings', 'penalis-media' )
		);

		array_unshift( $links, $settings );

		return $links;
	}

	/**
	 * Add the R2 Storage column to Media Library list view.
	 *
	 * @param array<string, string> $columns Existing Media Library columns.
	 * @return array<string, string>
	 */
	public function filter_media_columns( $columns ): array {
		if ( ! is_array( $columns ) ) {
			$columns = array();
		}

		$columns['penalis_media_r2'] = __( 'R2 Storage', 'penalis-media' );

		return $columns;
	}

	/**
	 * Render the R2 Storage status badge for a Media Library row.
	 *
	 * @param string     $column_name   Column identifier.
	 * @param int|string $attachment_id Attachment post ID.
	 * @return void
	 */
	public function render_media_column( $column_name, $attachment_id ): void {
		if ( 'penalis_media_r2' !== $column_name ) {
			return;
		}

		$att_id = (int) $attachment_id;
		$status = (string) get_post_meta( $att_id, Penalis_Media_Offloader::META_STATUS, true );
		$data   = get_post_meta( $att_id, Penalis_Media_Offloader::META_DATA, true );
		$badge  = self::format_status_badge( $status, $data );

		printf(
			'<span style="display:inline-block;font-weight:600;color:%1$s;" title="%2$s">%3$s</span>',
			esc_attr( $badge['color'] ),
			esc_attr( $badge['tooltip'] ),
			esc_html( $badge['label'] )
		);
	}

	/**
	 * Build a display descriptor for an attachment's R2 sync status.
	 *
	 * @param string $status Sync status meta value.
	 * @param mixed  $data   Structured R2 meta array.
	 * @return array{label: string, tooltip: string, color: string}
	 */
	public static function format_status_badge( string $status, $data ): array {
		$meta = is_array( $data ) ? $data : array();

		if ( 'synced' === $status ) {
			$bucket = (string) ( $meta['bucket'] ?? '' );
			$pruned = array_key_exists( 'local_kept', $meta ) && false === $meta['local_kept'];

			return array(
				'label'   => $pruned ? 'Synced (pruned)' : 'Synced',
				'tooltip' => '' !== $bucket ? sprintf( 'Synced to R2 bucket: %s', $bucket ) : 'Synced to R2',
				'color'   => '#00a32a',
			);
		}

		if ( 'failed' === $status ) {
			$last_error = (string) ( $meta['last_error'] ?? '' );

			return array(
				'label'   => 'Failed',
				'tooltip' => '' !== $last_error ? $last_error : 'R2 upload failed; queued for retry',
				'color'   => '#d63638',
			);
		}

		return array(
			'label'   => 'Local',
			'tooltip' => 'Stored on local WordPress disk',
			'color'   => '#646970',
		);
	}

	/**
	 * Handle admin_post Test R2 Connection form submission.
	 *
	 * @return void
	 */
	public function handle_test_connection(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'penalis-media' ), 403 );
		}

		check_admin_referer( 'penalis_media_test_connection' );

		$result = $this->client->test_connection();
		set_transient( 'penalis_media_conn_test_' . get_current_user_id(), $result, 60 );

		$redirect_url = add_query_arg(
			array(
				'page'   => self::PAGE_SLUG,
				'tested' => '1',
			),
			admin_url( 'options-general.php' )
		);

		wp_safe_redirect( $redirect_url );
		exit;
	}

	/**
	 * Render Settings -> Penalis Media diagnostics page.
	 *
	 * @return void
	 */
	public function render_settings_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$summary       = $this->config->redacted_summary();
		$stats         = $this->offloader->get_stats();
		$transient_key = 'penalis_media_conn_test_' . get_current_user_id();
		$test_result   = get_transient( $transient_key );
		if ( false !== $test_result ) {
			delete_transient( $transient_key );
		}

		$sample_config = implode(
			"\n",
			array(
				"define( 'PENALIS_MEDIA_R2_ENABLED', true );",
				"define( 'PENALIS_MEDIA_R2_ACCOUNT_ID', 'your_account_id' );",
				"define( 'PENALIS_MEDIA_R2_BUCKET', 'penalis-media' );",
				"define( 'PENALIS_MEDIA_R2_ACCESS_KEY_ID', 'your_access_key_id' );",
				"define( 'PENALIS_MEDIA_R2_SECRET_ACCESS_KEY', 'your_secret_access_key' );",
				"define( 'PENALIS_MEDIA_R2_PUBLIC_URL', 'https://media.penalis.com' );",
				"define( 'PENALIS_MEDIA_R2_PREFIX', 'wp-content/uploads' );",
				"define( 'PENALIS_MEDIA_R2_REMOVE_LOCAL', false );",
				"define( 'PENALIS_MEDIA_R2_WRITE_MODE', 'auto' );",
			)
		);
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Penalis Media — Cloudflare R2 Status', 'penalis-media' ); ?></h1>
			<p>
				<?php esc_html_e( 'Configuration is read exclusively from wp-config.php constants so API credentials never enter the WordPress database.', 'penalis-media' ); ?>
			</p>

			<?php if ( is_array( $test_result ) ) : ?>
				<?php $notice_class = ! empty( $test_result['ok'] ) ? 'notice-success' : 'notice-error'; ?>
				<div class="notice <?php echo esc_attr( $notice_class ); ?> is-dismissible">
					<p>
						<?php if ( ! empty( $test_result['ok'] ) ) : ?>
							<?php
							echo esc_html(
								sprintf(
									/* translators: %d: HTTP status code */
									__( 'R2 connection succeeded (HTTP %d).', 'penalis-media' ),
									(int) ( $test_result['status'] ?? 200 )
								)
							);
							?>
						<?php else : ?>
							<?php
							echo esc_html(
								sprintf(
									/* translators: 1: HTTP status code, 2: error message */
									__( 'R2 connection failed (HTTP %1$d): %2$s', 'penalis-media' ),
									(int) ( $test_result['status'] ?? 0 ),
									(string) ( $test_result['error'] ?? __( 'Unknown error.', 'penalis-media' ) )
								)
							);
							?>
						<?php endif; ?>
					</p>
				</div>
			<?php endif; ?>

			<h2><?php esc_html_e( 'Attachment Sync Overview', 'penalis-media' ); ?></h2>
			<table class="widefat striped" style="max-width: 780px; margin-bottom: 20px;">
				<tbody>
					<tr>
						<th scope="row" style="width: 240px;"><?php esc_html_e( 'Total Attachments', 'penalis-media' ); ?></th>
						<td><strong><?php echo esc_html( (string) $stats['total'] ); ?></strong></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Synced to R2', 'penalis-media' ); ?></th>
						<td><strong style="color: #00a32a;"><?php echo esc_html( (string) $stats['synced'] ); ?></strong></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Failed (Retry Queue)', 'penalis-media' ); ?></th>
						<td>
							<strong style="color: <?php echo esc_attr( $stats['failed'] > 0 ? '#d63638' : '#1d2327' ); ?>;">
								<?php echo esc_html( (string) $stats['failed'] ); ?>
							</strong>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Local Only', 'penalis-media' ); ?></th>
						<td><?php echo esc_html( (string) $stats['local_only'] ); ?></td>
					</tr>
				</tbody>
			</table>

			<h2><?php esc_html_e( 'Configuration & Environment Guard', 'penalis-media' ); ?></h2>
			<table class="widefat striped" style="max-width: 780px; margin-bottom: 16px;">
				<tbody>
					<tr>
						<th scope="row" style="width: 240px;"><?php esc_html_e( 'R2 Integration', 'penalis-media' ); ?></th>
						<td><?php echo esc_html( ! empty( $summary['enabled'] ) ? 'Enabled' : 'Disabled' ); ?></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'WordPress Environment', 'penalis-media' ); ?></th>
						<td><code><?php echo esc_html( (string) $summary['environment'] ); ?></code></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Write Mode Policy', 'penalis-media' ); ?></th>
						<td><code><?php echo esc_html( (string) $summary['write_mode'] ); ?></code></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Write Guard Status', 'penalis-media' ); ?></th>
						<td>
							<strong style="color: <?php echo esc_attr( ! empty( $summary['can_write'] ) ? '#00a32a' : '#996800' ); ?>;">
								<?php echo esc_html( ! empty( $summary['can_write'] ) ? 'Write Allowed' : 'Write Blocked' ); ?>
							</strong>
							— <?php echo esc_html( (string) $summary['write_guard_reason'] ); ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'URL Rewriting', 'penalis-media' ); ?></th>
						<td><?php echo esc_html( ! empty( $summary['can_rewrite_urls'] ) ? 'Active' : 'Inactive' ); ?></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Legacy Content Rewrite', 'penalis-media' ); ?></th>
						<td><?php echo esc_html( ! empty( $summary['rewrite_content'] ) ? 'Enabled' : 'Disabled' ); ?></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Bucket', 'penalis-media' ); ?></th>
						<td><code><?php echo esc_html( '' !== (string) $summary['bucket'] ? (string) $summary['bucket'] : '(not set)' ); ?></code></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Account ID', 'penalis-media' ); ?></th>
						<td><code><?php echo esc_html( '' !== (string) $summary['account_id'] ? (string) $summary['account_id'] : '(not set)' ); ?></code></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Access Key ID', 'penalis-media' ); ?></th>
						<td><code><?php echo esc_html( '' !== (string) $summary['access_key_id_masked'] ? (string) $summary['access_key_id_masked'] : '(not set)' ); ?></code></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Secret Access Key', 'penalis-media' ); ?></th>
						<td><?php echo esc_html( ! empty( $summary['has_secret_key'] ) ? 'Configured' : 'Not set' ); ?></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Public Base URL', 'penalis-media' ); ?></th>
						<td><code><?php echo esc_html( '' !== (string) $summary['public_url'] ? (string) $summary['public_url'] : '(not set)' ); ?></code></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Object Prefix', 'penalis-media' ); ?></th>
						<td><code><?php echo esc_html( '' !== (string) $summary['prefix'] ? (string) $summary['prefix'] : '(bucket root)' ); ?></code></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Remove Local Files', 'penalis-media' ); ?></th>
						<td>
							<?php
							if ( ! empty( $summary['should_remove_local'] ) ) {
								esc_html_e( 'Active (local copies pruned after verified upload)', 'penalis-media' );
							} elseif ( ! empty( $summary['remove_local_requested'] ) ) {
								esc_html_e( 'Requested in config, but currently held back by Write Guard', 'penalis-media' );
							} else {
								esc_html_e( 'Disabled (local files retained)', 'penalis-media' );
							}
							?>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Keep Local IDs', 'penalis-media' ); ?></th>
						<td>
							<?php if ( ! empty( $summary['keep_local_ids'] ) && is_array( $summary['keep_local_ids'] ) ) : ?>
								<code><?php echo esc_html( implode( ', ', $summary['keep_local_ids'] ) ); ?></code>
							<?php else : ?>
								<?php esc_html_e( 'None (all synced attachments eligible for pruning)', 'penalis-media' ); ?>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Cache-Control Header', 'penalis-media' ); ?></th>
						<td><code><?php echo esc_html( (string) $summary['cache_control'] ); ?></code></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'HTTP Timeout', 'penalis-media' ); ?></th>
						<td><?php echo esc_html( (string) $summary['timeout'] . 's' ); ?></td>
					</tr>
				</tbody>
			</table>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-bottom: 24px;">
				<input type="hidden" name="action" value="penalis_media_test_connection" />
				<?php wp_nonce_field( 'penalis_media_test_connection' ); ?>
				<button type="submit" class="button button-primary" <?php disabled( ! $this->config->has_credentials() ); ?>>
					<?php esc_html_e( 'Test R2 Connection', 'penalis-media' ); ?>
				</button>
				<?php if ( ! $this->config->has_credentials() ) : ?>
					<span class="description" style="margin-left: 8px;">
						<?php esc_html_e( 'Define R2 credentials in wp-config.php to enable connection testing.', 'penalis-media' ); ?>
					</span>
				<?php endif; ?>
			</form>

			<h2><?php esc_html_e( 'WP-CLI Operations Reference', 'penalis-media' ); ?></h2>
			<pre style="max-width: 780px; background: #fff; border: 1px solid #dcdcde; padding: 12px; overflow-x: auto;">wp penalis-media status
wp penalis-media test-connection
wp penalis-media mark-synced --verify-head --dry-run
wp penalis-media offload --status=untracked --limit=100
wp penalis-media verify --limit=500
wp penalis-media prune-local --verify-head --dry-run</pre>

			<h2><?php esc_html_e( 'Sample wp-config.php Constants', 'penalis-media' ); ?></h2>
			<pre style="max-width: 780px; background: #fff; border: 1px solid #dcdcde; padding: 12px; overflow-x: auto;"><?php echo esc_html( $sample_config ); ?></pre>
		</div>
		<?php
	}
}
