<?php
/**
 * Uninstall handler for Penalis Media.
 *
 * Non-destructive by default: clears scheduled retry hooks and temporary
 * connection-test transients, while keeping attachment R2 metadata intact
 * unless PENALIS_MEDIA_DELETE_META_ON_UNINSTALL is explicitly true.
 * Never deletes remote objects from Cloudflare R2.
 *
 * @package Penalis_Media
 */

declare(strict_types=1);

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

if ( function_exists( 'wp_clear_scheduled_hook' ) ) {
	wp_clear_scheduled_hook( 'penalis_media_retry_failed_offloads' );
}

global $wpdb;

if ( isset( $wpdb ) && is_object( $wpdb ) && ! empty( $wpdb->options ) ) {
	$penalis_media_transient_like = $wpdb->esc_like( '_transient_penalis_media_conn_test_' ) . '%';
	$penalis_media_timeout_like   = $wpdb->esc_like( '_transient_timeout_penalis_media_conn_test_' ) . '%';

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Removing leftover ephemeral connection-test transients during uninstall.
	$wpdb->query(
		$wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
			$penalis_media_transient_like,
			$penalis_media_timeout_like
		)
	);
}

if ( defined( 'PENALIS_MEDIA_DELETE_META_ON_UNINSTALL' ) && PENALIS_MEDIA_DELETE_META_ON_UNINSTALL ) {
	delete_metadata( 'post', 0, '_penalis_media_r2_status', '', true );
	delete_metadata( 'post', 0, '_penalis_media_r2', '', true );
}
