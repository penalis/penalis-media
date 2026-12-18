<?php
/**
 * Public URL, image src, srcset, and optional legacy content URL rewriter.
 *
 * Only attachments explicitly marked `'synced'` are rewritten to R2 CDN URLs.
 *
 * @package Penalis_Media
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Rewrites WordPress media URLs to the configured Cloudflare R2 custom domain.
 */
final class Penalis_Media_URL_Rewriter {

	/**
	 * Configuration instance.
	 *
	 * @var Penalis_Media_Config
	 */
	private Penalis_Media_Config $config;

	/**
	 * Per-request lookup cache for legacy inline content URL resolution.
	 *
	 * Maps normalized relative path to array{ok: bool, prefix: ?string}.
	 *
	 * @var array<string, array{ok: bool, prefix: ?string}>
	 */
	private array $content_path_cache = array();

	/**
	 * Constructor.
	 *
	 * @param Penalis_Media_Config $config Configuration instance.
	 */
	public function __construct( Penalis_Media_Config $config ) {
		$this->config = $config;
	}

	/**
	 * Register WordPress URL rewriting filters when public URL rewriting is enabled.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		if ( ! $this->config->can_rewrite_urls() ) {
			return;
		}

		add_filter( 'wp_get_attachment_url', array( $this, 'filter_attachment_url' ), 20, 2 );
		add_filter( 'wp_get_attachment_image_src', array( $this, 'filter_attachment_image_src' ), 20, 4 );
		add_filter( 'wp_calculate_image_srcset', array( $this, 'filter_image_srcset' ), 20, 5 );

		if ( $this->config->rewrite_content_urls() ) {
			add_filter( 'the_content', array( $this, 'filter_content' ), 20, 1 );
		}
	}

	/**
	 * Check whether an attachment has at least one variant confirmed in R2 for active bucket.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return bool
	 */
	public function is_synced( int $attachment_id ): bool {
		return null !== $this->resolve_attachment_rewrite_context( $attachment_id );
	}

	/**
	 * Resolve per-attachment R2 rewrite context (`prefix`, `synced_files`, `failed_files`).
	 *
	 * Returns null when the attachment has no confirmed synced variants for the active bucket.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array{prefix: ?string, synced_files: string[], failed_files: string[]}|null
	 */
	public function resolve_attachment_rewrite_context( int $attachment_id ): ?array {
		if ( $attachment_id <= 0 ) {
			return null;
		}

		$status = (string) get_post_meta( $attachment_id, Penalis_Media_Offloader::META_STATUS, true );
		$data   = get_post_meta( $attachment_id, Penalis_Media_Offloader::META_DATA, true );

		if ( ! is_array( $data ) || ! $this->config->matches_bucket_for_read( $data ) ) {
			return null;
		}

		$synced_files = Penalis_Media_Offloader::extract_synced_files( $status, $data );
		if ( empty( $synced_files ) ) {
			return null;
		}

		$failed_files = array();
		if ( ! empty( $data['failed_files'] ) && is_array( $data['failed_files'] ) ) {
			foreach ( $data['failed_files'] as $raw_rel ) {
				if ( is_string( $raw_rel ) ) {
					$clean_rel = ltrim( str_replace( '\\', '/', trim( $raw_rel ) ), '/' );
					if ( '' !== $clean_rel ) {
						$failed_files[] = $clean_rel;
					}
				}
			}
		}

		$prefix = array_key_exists( 'prefix', $data ) ? (string) $data['prefix'] : null;

		return array(
			'prefix'       => $prefix,
			'synced_files' => $synced_files,
			'failed_files' => array_values( array_unique( $failed_files ) ),
		);
	}

	/**
	 * Check whether a specific relative path is confirmed in R2 and not marked failed.
	 *
	 * @param string               $relative_path Relative uploads path.
	 * @param array<string, mixed> $context       Attachment rewrite context.
	 * @return bool
	 */
	private function is_relative_path_synced_in_context( string $relative_path, array $context ): bool {
		$clean = ltrim( str_replace( '\\', '/', trim( $relative_path ) ), '/' );
		if ( '' === $clean ) {
			return false;
		}

		if ( in_array( $clean, $context['failed_files'], true ) ) {
			return false;
		}

		return in_array( $clean, $context['synced_files'], true );
	}

	/**
	 * Extract the relative uploads path and query/fragment suffix from a local upload URL.
	 *
	 * @param string $url                Candidate media URL.
	 * @param bool   $require_year_month Whether to restrict extraction to YYYY/MM/... paths.
	 * @return array{relative_path: string, suffix: string}|null
	 */
	private function parse_local_url( string $url, bool $require_year_month = false ): ?array {
		if ( '' === trim( $url ) ) {
			return null;
		}

		$uploads_baseurl = $this->resolve_uploads_baseurl();
		if ( '' === $uploads_baseurl ) {
			return null;
		}

		$suffix    = '';
		$clean_url = $url;
		$q_pos     = strpos( $clean_url, '?' );
		$h_pos     = strpos( $clean_url, '#' );

		$split_pos = false;
		if ( false !== $q_pos && false !== $h_pos ) {
			$split_pos = min( $q_pos, $h_pos );
		} elseif ( false !== $q_pos ) {
			$split_pos = $q_pos;
		} elseif ( false !== $h_pos ) {
			$split_pos = $h_pos;
		}

		if ( false !== $split_pos ) {
			$suffix    = substr( $clean_url, $split_pos );
			$clean_url = substr( $clean_url, 0, $split_pos );
		}

		$scheme_less_base = self::strip_scheme( $uploads_baseurl ) . '/';
		$scheme_less_url  = self::strip_scheme( $clean_url );

		if ( 0 !== strpos( $scheme_less_url, $scheme_less_base ) ) {
			return null;
		}

		$raw_relative     = substr( $scheme_less_url, strlen( $scheme_less_base ) );
		$decoded_relative = ltrim( str_replace( '\\', '/', rawurldecode( $raw_relative ) ), '/' );

		if ( '' === $decoded_relative || Penalis_Media_Offloader::is_excluded_relative_path( $decoded_relative ) ) {
			return null;
		}

		if ( $require_year_month && 1 !== preg_match( '#^\d{4}/\d{2}/#', $decoded_relative ) ) {
			return null;
		}

		return array(
			'relative_path' => $decoded_relative,
			'suffix'        => $suffix,
		);
	}

	/**
	 * Rewrite a local WordPress uploads URL to the R2 public URL when eligible.
	 *
	 * Preserves query strings/fragments, excludes `penalis-avatars/` and `rank-math/`,
	 * handles both http and https variants, and avoids double-encoding `%20`.
	 *
	 * @param string      $url                Candidate media URL.
	 * @param bool        $require_year_month Whether to restrict rewriting to YYYY/MM/... paths.
	 * @param string|null $prefix_override    Optional explicit bucket prefix from attachment metadata.
	 * @return string Rewritten URL, or original URL if not eligible.
	 */
	public function rewrite_url_if_local( string $url, bool $require_year_month = false, ?string $prefix_override = null ): string {
		if ( ! $this->config->can_rewrite_urls() ) {
			return $url;
		}

		$parsed = $this->parse_local_url( $url, $require_year_month );
		if ( null === $parsed ) {
			return $url;
		}

		$cdn_url = $this->config->public_object_url( $parsed['relative_path'], $prefix_override );
		if ( '' === $cdn_url ) {
			return $url;
		}

		return $cdn_url . $parsed['suffix'];
	}

	/**
	 * Filter `wp_get_attachment_url` for synced attachments.
	 *
	 * @param mixed      $url           Original attachment URL.
	 * @param int|string $attachment_id Attachment ID.
	 * @return mixed
	 */
	public function filter_attachment_url( $url, $attachment_id ) {
		if ( ! is_string( $url ) ) {
			return $url;
		}

		$context = $this->resolve_attachment_rewrite_context( (int) $attachment_id );
		if ( null === $context ) {
			return $url;
		}

		$parsed = $this->parse_local_url( $url );
		if ( null === $parsed || ! $this->is_relative_path_synced_in_context( $parsed['relative_path'], $context ) ) {
			return $url;
		}

		return $this->rewrite_url_if_local( $url, false, $context['prefix'] );
	}

	/**
	 * Filter `wp_get_attachment_image_src` for synced attachments.
	 *
	 * @param mixed        $image         Image data array `[url, width, height, is_intermediate]` or false.
	 * @param int|string   $attachment_id Attachment ID.
	 * @param string|int[] $size          Requested image size.
	 * @param bool|int     $icon          Whether image is an icon.
	 * @return mixed
	 */
	public function filter_attachment_image_src( $image, $attachment_id, $size = 'thumbnail', $icon = false ) {
		unset( $size, $icon );

		if ( ! is_array( $image ) || empty( $image[0] ) || ! is_string( $image[0] ) ) {
			return $image;
		}

		$context = $this->resolve_attachment_rewrite_context( (int) $attachment_id );
		if ( null === $context ) {
			return $image;
		}

		$parsed = $this->parse_local_url( $image[0] );
		if ( null === $parsed || ! $this->is_relative_path_synced_in_context( $parsed['relative_path'], $context ) ) {
			return $image;
		}

		$image[0] = $this->rewrite_url_if_local( $image[0], false, $context['prefix'] );

		return $image;
	}

	/**
	 * Filter `wp_calculate_image_srcset` for synced attachments.
	 *
	 * @param mixed      $sources       Array of srcset descriptors.
	 * @param mixed      $size_array    Requested dimensions.
	 * @param mixed      $image_src     Primary image src.
	 * @param mixed      $image_meta    Attachment metadata.
	 * @param int|string $attachment_id Attachment ID.
	 * @return mixed
	 */
	public function filter_image_srcset( $sources, $size_array, $image_src, $image_meta, $attachment_id ) {
		unset( $size_array, $image_src, $image_meta );

		if ( ! is_array( $sources ) ) {
			return $sources;
		}

		$context = $this->resolve_attachment_rewrite_context( (int) $attachment_id );
		if ( null === $context ) {
			return $sources;
		}

		foreach ( $sources as $width => $source ) {
			if ( is_array( $source ) && ! empty( $source['url'] ) && is_string( $source['url'] ) ) {
				$parsed = $this->parse_local_url( $source['url'] );
				if ( null !== $parsed && $this->is_relative_path_synced_in_context( $parsed['relative_path'], $context ) ) {
					$sources[ $width ]['url'] = $this->rewrite_url_if_local( $source['url'], false, $context['prefix'] );
				}
			}
		}

		return $sources;
	}

	/**
	 * Optionally rewrite verified synced YYYY/MM/... inline upload URLs inside rendered post_content.
	 *
	 * Resolves the owning attachment before rewriting so unsynced or failed local URLs remain untouched.
	 *
	 * @param mixed $content Post HTML content.
	 * @return mixed
	 */
	public function filter_content( $content ) {
		if ( ! is_string( $content ) || '' === $content || ! $this->config->rewrite_content_urls() ) {
			return $content;
		}

		$uploads_baseurl = $this->resolve_uploads_baseurl();
		if ( '' === $uploads_baseurl ) {
			return $content;
		}

		$scheme_less_base = self::strip_scheme( $uploads_baseurl );
		if ( false === stripos( $content, $scheme_less_base ) ) {
			return $content;
		}

		$pattern = '#(?:https?:)?' . preg_quote( $scheme_less_base, '#' ) . '/[^\s"\'<>(),]+#i';

		$rewritten = preg_replace_callback(
			$pattern,
			function ( array $matches ): string {
				return $this->rewrite_content_url_if_synced( $matches[0] );
			},
			$content
		);

		return is_string( $rewritten ) ? $rewritten : $content;
	}

	/**
	 * Rewrite an inline post_content upload URL only when its owning attachment confirms R2 sync.
	 *
	 * @param string $url Matched local upload URL inside content HTML.
	 * @return string
	 */
	private function rewrite_content_url_if_synced( string $url ): string {
		$parsed = $this->parse_local_url( $url, true );
		if ( null === $parsed ) {
			return $url;
		}

		$resolved = $this->resolve_synced_content_target( $parsed['relative_path'] );
		if ( empty( $resolved['ok'] ) ) {
			return $url;
		}

		return $this->rewrite_url_if_local( $url, true, $resolved['prefix'] );
	}

	/**
	 * Resolve whether a relative YYYY/MM/... path from post_content is confirmed synced in R2.
	 *
	 * Evaluates exact `_wp_attached_file` matches first, then falls back to prefix `LIKE`
	 * candidates if none of the exact candidates confirm the target path (e.g. WebP derivatives
	 * alongside an unrelated attachment with the same stem).
	 *
	 * @param string $relative_path Normalized relative uploads path.
	 * @return array{ok: bool, prefix: ?string}
	 */
	private function resolve_synced_content_target( string $relative_path ): array {
		if ( isset( $this->content_path_cache[ $relative_path ] ) ) {
			return $this->content_path_cache[ $relative_path ];
		}

		$lookup    = $this->build_content_lookup_candidates( $relative_path );
		$exact_ids = $this->find_exact_content_attachment_ids( $lookup['exact'] );

		foreach ( $exact_ids as $att_id ) {
			$context = $this->resolve_attachment_rewrite_context( $att_id );
			if ( null !== $context && $this->is_relative_path_synced_in_context( $relative_path, $context ) ) {
				$this->content_path_cache[ $relative_path ] = array(
					'ok'     => true,
					'prefix' => $context['prefix'],
				);
				return $this->content_path_cache[ $relative_path ];
			}
		}

		$fallback_ids = $this->find_fallback_content_attachment_ids( $lookup['like_prefix'], $relative_path, $exact_ids );
		foreach ( $fallback_ids as $att_id ) {
			$context = $this->resolve_attachment_rewrite_context( $att_id );
			if ( null !== $context && $this->is_relative_path_synced_in_context( $relative_path, $context ) ) {
				$this->content_path_cache[ $relative_path ] = array(
					'ok'     => true,
					'prefix' => $context['prefix'],
				);
				return $this->content_path_cache[ $relative_path ];
			}
		}

		$this->content_path_cache[ $relative_path ] = array(
			'ok'     => false,
			'prefix' => null,
		);
		return $this->content_path_cache[ $relative_path ];
	}

	/**
	 * Build exact `_wp_attached_file` candidate paths and a base-stem `LIKE` prefix.
	 *
	 * @param string $relative_path Normalized relative uploads path (e.g. `2026/12/foto-300x200.webp`).
	 * @return array{exact: string[], like_prefix: string}
	 */
	private function build_content_lookup_candidates( string $relative_path ): array {
		$exact_candidates = array( $relative_path );
		$like_prefix      = '';

		if ( 1 === preg_match( '#^(.+?)([^/]+)(\.[^./]+)$#', $relative_path, $parts ) ) {
			$dir_prefix = $parts[1];
			$stem       = $parts[2];
			$ext        = $parts[3];

			$stem_no_dim  = (string) preg_replace( '#-\d+x\d+$#', '', $stem );
			$stem_no_edit = (string) preg_replace( '#-e\d+$#', '', $stem_no_dim );
			$base_stem    = (string) preg_replace( '#-(?:scaled|rotated)$#', '', $stem_no_edit );

			foreach ( array( $stem_no_dim, $stem_no_edit, $base_stem ) as $variant_stem ) {
				if ( '' !== $variant_stem ) {
					$exact_candidates[] = $dir_prefix . $variant_stem . $ext;
					$exact_candidates[] = $dir_prefix . $variant_stem . '-scaled' . $ext;
					$exact_candidates[] = $dir_prefix . $variant_stem . '-rotated' . $ext;
				}
			}

			if ( '' !== $base_stem ) {
				$like_prefix = $dir_prefix . $base_stem;
			}
		}

		return array(
			'exact'       => array_values( array_unique( $exact_candidates ) ),
			'like_prefix' => $like_prefix,
		);
	}

	/**
	 * Query attachment IDs matching exact candidate `_wp_attached_file` values.
	 *
	 * @param string[] $exact_candidates Exact candidate `_wp_attached_file` paths.
	 * @return int[]
	 */
	private function find_exact_content_attachment_ids( array $exact_candidates ): array {
		if ( empty( $exact_candidates ) ) {
			return array();
		}

		global $wpdb;
		if ( isset( $wpdb )
			&& is_object( $wpdb )
			&& method_exists( $wpdb, 'prepare' )
			&& method_exists( $wpdb, 'get_col' )
			&& ! empty( $wpdb->posts )
			&& ! empty( $wpdb->postmeta ) ) {
			$placeholders = implode( ', ', array_fill( 0, count( $exact_candidates ), '%s' ) );
			$params       = array_merge( array( '_wp_attached_file' ), $exact_candidates );

			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Dynamic placeholder list built safely from array_fill().
			$sql = $wpdb->prepare(
				"SELECT DISTINCT pm.post_id
				FROM {$wpdb->postmeta} AS pm
				INNER JOIN {$wpdb->posts} AS p ON p.ID = pm.post_id
				WHERE p.post_type = 'attachment'
					AND pm.meta_key = %s
					AND pm.meta_value IN ({$placeholders})
				ORDER BY pm.post_id DESC
				LIMIT 20",
				$params
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Prepared above and cached per request in $content_path_cache.
			$rows = $wpdb->get_col( $sql );

			return is_array( $rows ) ? array_map( 'intval', $rows ) : array();
		}

		if ( ! empty( $GLOBALS['pm_test_post_meta'] ) && is_array( $GLOBALS['pm_test_post_meta'] ) ) {
			$matched = array();
			foreach ( $GLOBALS['pm_test_post_meta'] as $post_id => $meta_map ) {
				if ( ! is_array( $meta_map ) ) {
					continue;
				}
				$attached_file = isset( $meta_map['_wp_attached_file'] ) && is_string( $meta_map['_wp_attached_file'] )
					? ltrim( str_replace( '\\', '/', $meta_map['_wp_attached_file'] ), '/' )
					: '';
				if ( '' !== $attached_file && in_array( $attached_file, $exact_candidates, true ) ) {
					$matched[] = (int) $post_id;
				}
			}

			rsort( $matched );
			return $matched;
		}

		return array();
	}

	/**
	 * Query fallback attachment IDs by `_wp_attached_file` stem prefix when exact candidates miss.
	 *
	 * @param string $like_prefix   Normalized `dir/stem` prefix for `LIKE` lookup.
	 * @param string $relative_path Target relative path to check in standalone test metadata.
	 * @param int[]  $excluded_ids  Attachment IDs already verified during the exact lookup pass.
	 * @return int[]
	 */
	private function find_fallback_content_attachment_ids( string $like_prefix, string $relative_path, array $excluded_ids ): array {
		$excluded_map = array_fill_keys( $excluded_ids, true );

		global $wpdb;
		if ( isset( $wpdb )
			&& is_object( $wpdb )
			&& method_exists( $wpdb, 'prepare' )
			&& method_exists( $wpdb, 'get_col' )
			&& method_exists( $wpdb, 'esc_like' )
			&& ! empty( $wpdb->posts )
			&& ! empty( $wpdb->postmeta ) ) {
			if ( '' === $like_prefix ) {
				return array();
			}

			$like_sql = $wpdb->prepare(
				"SELECT DISTINCT pm.post_id
				FROM {$wpdb->postmeta} AS pm
				INNER JOIN {$wpdb->posts} AS p ON p.ID = pm.post_id
				WHERE p.post_type = 'attachment'
					AND pm.meta_key = %s
					AND pm.meta_value LIKE %s
				ORDER BY pm.post_id DESC
				LIMIT 50",
				'_wp_attached_file',
				$wpdb->esc_like( $like_prefix ) . '%'
			);

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Prepared fallback for cross-extension derivatives (e.g. WebP sub-sizes) and cached per request in $content_path_cache.
			$rows = $wpdb->get_col( $like_sql );
			$ids  = is_array( $rows ) ? array_map( 'intval', $rows ) : array();

			return array_values(
				array_filter(
					$ids,
					static function ( int $id ) use ( $excluded_map ): bool {
						return $id > 0 && ! isset( $excluded_map[ $id ] );
					}
				)
			);
		}

		// Standalone unit-test fallback when WordPress $wpdb is not loaded.
		if ( ! empty( $GLOBALS['pm_test_post_meta'] ) && is_array( $GLOBALS['pm_test_post_meta'] ) ) {
			$matched = array();
			foreach ( $GLOBALS['pm_test_post_meta'] as $post_id => $meta_map ) {
				$att_id = (int) $post_id;
				if ( isset( $excluded_map[ $att_id ] ) || ! is_array( $meta_map ) ) {
					continue;
				}
				$attached_file = isset( $meta_map['_wp_attached_file'] ) && is_string( $meta_map['_wp_attached_file'] )
					? ltrim( str_replace( '\\', '/', $meta_map['_wp_attached_file'] ), '/' )
					: '';
				$r2_data       = $meta_map[ Penalis_Media_Offloader::META_DATA ] ?? null;
				$r2_status     = (string) ( $meta_map[ Penalis_Media_Offloader::META_STATUS ] ?? '' );

				if ( '' !== $like_prefix && '' !== $attached_file && 0 === strpos( $attached_file, $like_prefix ) ) {
					$matched[] = $att_id;
					continue;
				}

				if ( is_array( $r2_data ) && in_array( $relative_path, Penalis_Media_Offloader::extract_synced_files( $r2_status, $r2_data ), true ) ) {
					$matched[] = $att_id;
				}
			}

			rsort( $matched );
			return $matched;
		}

		return array();
	}

	/**
	 * Resolve the local uploads base URL without trailing slash.
	 *
	 * @return string
	 */
	private function resolve_uploads_baseurl(): string {
		if ( ! function_exists( 'wp_upload_dir' ) ) {
			return '';
		}

		$uploads = wp_upload_dir();
		if ( ! is_array( $uploads ) || ! empty( $uploads['error'] ) || empty( $uploads['baseurl'] ) ) {
			return '';
		}

		return rtrim( (string) $uploads['baseurl'], '/' );
	}

	/**
	 * Convert `http://host/path` or `https://host/path` to scheme-relative `//host/path`.
	 *
	 * @param string $url URL string.
	 * @return string
	 */
	private static function strip_scheme( string $url ): string {
		$stripped = preg_replace( '#^https?://#i', '//', trim( $url ) );

		return is_string( $stripped ) ? $stripped : trim( $url );
	}
}
