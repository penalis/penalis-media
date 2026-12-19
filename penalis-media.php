<?php
/**
 * Plugin Name:       Penalis Media
 * Plugin URI:        https://github.com/penalis/penalis-media
 * Description:       Lightweight Cloudflare R2 media offload and URL rewriting plugin for Penalis.
 * Version:           1.0.2
 * Requires at least: 6.4
 * Requires PHP:      8.2
 * Author:            Penalis
 * Author URI:        https://penalis.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       penalis-media
 *
 * @package Penalis_Media
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( version_compare( PHP_VERSION, '8.2', '<' ) ) {
	add_action(
		'admin_notices',
		static function (): void {
			echo '<div class="notice notice-error"><p>'
				. esc_html__( 'Penalis Media requires PHP 8.2 or higher. Please upgrade your PHP version.', 'penalis-media' )
				. '</p></div>';
		}
	);
	return;
}

define( 'PENALIS_MEDIA_VERSION', '1.0.2' );
define( 'PENALIS_MEDIA_FILE', __FILE__ );
define( 'PENALIS_MEDIA_DIR', plugin_dir_path( __FILE__ ) );
define( 'PENALIS_MEDIA_URL', plugin_dir_url( __FILE__ ) );
define( 'PENALIS_MEDIA_BASENAME', plugin_basename( __FILE__ ) );

spl_autoload_register(
	static function ( string $class_name ): void {
		$prefix = 'Penalis_Media_';
		if ( 0 !== strpos( $class_name, $prefix ) ) {
			return;
		}

		$slug = strtolower( str_replace( '_', '-', substr( $class_name, strlen( $prefix ) ) ) );
		$file = PENALIS_MEDIA_DIR . 'includes/class-' . $slug . '.php';

		if ( file_exists( $file ) ) {
			require_once $file;
		}
	}
);

add_action( 'plugins_loaded', array( 'Penalis_Media_Plugin', 'init' ), 5 );
