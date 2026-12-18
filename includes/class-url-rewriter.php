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
	 * Check whether an attachment has completed R2 offload.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return bool
	 */
	public function is_synced( int $attachment_id ): bool {
		if ( $attachment_id <= 0 ) {
			return false;
		}

		return 'synced' === (string) get_post_meta( $attachment_id, Penalis_Media_Offloader::META_STATUS, true );
	}

	/**
	 * Rewrite a local WordPress uploads URL to the R2 public URL when eligible.
	 *
	 * Preserves query strings/fragments, excludes `penalis-avatars/` and `rank-math/`,
	 * handles both http and https variants, and avoids double-encoding `%20`.
	 *
	 * @param string $url                   Candidate media URL.
	 * @param bool   $require_year_month    Whether to restrict rewriting to YYYY/MM/... paths.
	 * @return string Rewritten URL, or original URL if not eligible.
	 */
	public function rewrite_url_if_local( string $url, bool $require_year_month = false ): string {
		if ( '' === trim( $url ) || ! $this->config->can_rewrite_urls() ) {
			return $url;
		}

		$uploads_baseurl = $this->resolve_uploads_baseurl();
		if ( '' === $uploads_baseurl ) {
			return $url;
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
			return $url;
		}

		$raw_relative     = substr( $scheme_less_url, strlen( $scheme_less_base ) );
		$decoded_relative = rawurldecode( $raw_relative );

		if ( '' === $decoded_relative || Penalis_Media_Offloader::is_excluded_relative_path( $decoded_relative ) ) {
			return $url;
		}

		if ( $require_year_month && 1 !== preg_match( '#^\d{4}/\d{2}/#', ltrim( str_replace( '\\', '/', $decoded_relative ), '/' ) ) ) {
			return $url;
		}

		$cdn_url = $this->config->public_object_url( $decoded_relative );
		if ( '' === $cdn_url ) {
			return $url;
		}

		return $cdn_url . $suffix;
	}

	/**
	 * Filter `wp_get_attachment_url` for synced attachments.
	 *
	 * @param mixed      $url           Original attachment URL.
	 * @param int|string $attachment_id Attachment ID.
	 * @return mixed
	 */
	public function filter_attachment_url( $url, $attachment_id ) {
		if ( ! is_string( $url ) || ! $this->is_synced( (int) $attachment_id ) ) {
			return $url;
		}

		return $this->rewrite_url_if_local( $url );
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

		if ( ! is_array( $image ) || empty( $image[0] ) || ! is_string( $image[0] ) || ! $this->is_synced( (int) $attachment_id ) ) {
			return $image;
		}

		$image[0] = $this->rewrite_url_if_local( $image[0] );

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

		if ( ! is_array( $sources ) || ! $this->is_synced( (int) $attachment_id ) ) {
			return $sources;
		}

		foreach ( $sources as $width => $source ) {
			if ( is_array( $source ) && ! empty( $source['url'] ) && is_string( $source['url'] ) ) {
				$sources[ $width ]['url'] = $this->rewrite_url_if_local( $source['url'] );
			}
		}

		return $sources;
	}

	/**
	 * Optionally rewrite legacy YYYY/MM/... inline upload URLs inside rendered post_content.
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
				return $this->rewrite_url_if_local( $matches[0], true );
			},
			$content
		);

		return is_string( $rewritten ) ? $rewritten : $content;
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
