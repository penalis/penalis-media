<?php
/**
 * Main plugin container wiring Penalis Media components.
 *
 * @package Penalis_Media
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Coordinates initialization of configuration, R2 client, offloader, and URL rewriter.
 */
final class Penalis_Media_Plugin {

	/**
	 * Singleton plugin instance.
	 *
	 * @var self|null
	 */
	private static ?self $instance = null;

	/**
	 * Configuration instance.
	 *
	 * @var Penalis_Media_Config
	 */
	private Penalis_Media_Config $config;

	/**
	 * R2 client instance.
	 *
	 * @var Penalis_Media_R2_Client
	 */
	private Penalis_Media_R2_Client $client;

	/**
	 * Offloader service.
	 *
	 * @var Penalis_Media_Offloader
	 */
	private Penalis_Media_Offloader $offloader;

	/**
	 * URL rewriter service.
	 *
	 * @var Penalis_Media_URL_Rewriter
	 */
	private Penalis_Media_URL_Rewriter $rewriter;

	/**
	 * Retrieve or instantiate the singleton plugin container.
	 *
	 * @return self
	 */
	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Bootstrap plugin components and hooks on plugins_loaded.
	 *
	 * @return void
	 */
	public static function init(): void {
		$plugin = self::instance();
		$plugin->offloader()->register_hooks();
		$plugin->rewriter()->register_hooks();
	}

	/**
	 * Construct components from wp-config.php constants.
	 */
	private function __construct() {
		$this->config    = Penalis_Media_Config::from_constants();
		$this->client    = new Penalis_Media_R2_Client( $this->config );
		$this->offloader = new Penalis_Media_Offloader( $this->config, $this->client );
		$this->rewriter  = new Penalis_Media_URL_Rewriter( $this->config );
	}

	/**
	 * Access plugin configuration.
	 *
	 * @return Penalis_Media_Config
	 */
	public function config(): Penalis_Media_Config {
		return $this->config;
	}

	/**
	 * Access R2 storage client.
	 *
	 * @return Penalis_Media_R2_Client
	 */
	public function client(): Penalis_Media_R2_Client {
		return $this->client;
	}

	/**
	 * Access offloader orchestrator.
	 *
	 * @return Penalis_Media_Offloader
	 */
	public function offloader(): Penalis_Media_Offloader {
		return $this->offloader;
	}

	/**
	 * Access URL rewriter.
	 *
	 * @return Penalis_Media_URL_Rewriter
	 */
	public function rewriter(): Penalis_Media_URL_Rewriter {
		return $this->rewriter;
	}
}
