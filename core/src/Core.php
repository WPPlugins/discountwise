<?php
/**
 * DevTonic Core – central configuration hub.
 *
 * One instance per plugin. Holds the plugin identity (slug, file, version),
 * derives option/hook prefixes from it, and lazily builds the shared
 * components (Compat, Admin_UI, Settings_Page).
 *
 * The namespace below is rewritten per plugin by tools/reprefix.ps1 at build
 * time (e.g. DevTonic\Core -> DiscountWise\Core). The class_exists guard is a
 * second safety layer: if two plugins ever ship the SAME prefix, the first copy
 * loaded wins and the second is skipped instead of fataling.
 *
 * @package DiscountWise\Core
 * @version 1.0.0
 */

namespace DiscountWise\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( Core::class ) ) :

	class Core {

		const VERSION = '1.0.0';

		/** @var array Validated plugin configuration. */
		private $config;

		/** @var Compat|null */
		private $compat = null;

		/** @var Admin_UI|null */
		private $admin_ui = null;

		/** @var Settings_Page[] Settings pages keyed by menu slug. */
		private $settings_pages = array();

		/**
		 * @param array $config {
		 *     @type string $plugin_file   Absolute path to the plugin main file. Required.
		 *     @type string $slug          Plugin slug, e.g. 'discountwise'. Required.
		 *     @type string $name          Human plugin name. Required.
		 *     @type string $version       Plugin version. Required.
		 *     @type string $capability    Capability for all core admin actions. Default 'manage_options'.
		 *     @type string $option_prefix Prefix for wp_options keys. Default: slug with '-' -> '_'.
		 *     @type bool   $declare_wc_compat Declare HPOS + blocks compatibility. Default true.
		 *     @type array  $requires      Minimums: array( 'php' => '7.4', 'wp' => '5.8', 'wc' => '5.0' ).
		 * }
		 */
		public function __construct( array $config ) {
			$defaults = array(
				'plugin_file'       => '',
				'slug'              => '',
				'name'              => '',
				'version'           => '0.0.0',
				'capability'        => 'manage_options',
				'option_prefix'     => '',
				'declare_wc_compat' => true,
				'requires'          => array(),
			);

			$config = array_merge( $defaults, $config );

			// Never fatal on bad config: warn the developer and fall back.
			foreach ( array( 'plugin_file', 'slug', 'name' ) as $required ) {
				if ( '' === $config[ $required ] ) {
					_doing_it_wrong(
						__METHOD__,
						sprintf( 'DevTonic Core: missing required config key "%s".', esc_html( $required ) ),
						'1.0.0'
					);
				}
			}

			if ( '' === $config['option_prefix'] ) {
				$config['option_prefix'] = str_replace( '-', '_', sanitize_key( $config['slug'] ) );
			}

			$this->config = $config;
		}

		/**
		 * Wire up everything the host plugin asked for. Call once, on or
		 * before plugins_loaded. Registers hooks only — no work at load time.
		 */
		public function boot() {
			if ( $this->config['declare_wc_compat'] ) {
				$this->compat()->register();
			}

			$this->admin_ui()->register();
		}

		/** @return mixed Single config value. */
		public function config( $key, $default = null ) {
			return isset( $this->config[ $key ] ) ? $this->config[ $key ] : $default;
		}

		/** @return string */
		public function slug() {
			return $this->config['slug'];
		}

		/** @return string */
		public function name() {
			return $this->config['name'];
		}

		/** @return string */
		public function version() {
			return $this->config['version'];
		}

		/** @return string */
		public function plugin_file() {
			return $this->config['plugin_file'];
		}

		/** @return string e.g. 'discountwise/discountwise.php' */
		public function plugin_basename() {
			return plugin_basename( $this->config['plugin_file'] );
		}

		/** @return string */
		public function capability() {
			return $this->config['capability'];
		}

		/**
		 * Plugin-prefixed hook name, so two DevTonic plugins never collide.
		 *
		 * @param string $name Bare hook name, e.g. 'promo_plugins'.
		 * @return string e.g. 'discountwise_promo_plugins'.
		 */
		public function hook( $name ) {
			return $this->config['option_prefix'] . '_' . $name;
		}

		/**
		 * Plugin-prefixed wp_options key.
		 *
		 * @param string $name Bare option name, e.g. 'settings'.
		 * @return string e.g. 'discountwise_settings'.
		 */
		public function option( $name ) {
			return $this->config['option_prefix'] . '_' . $name;
		}

		/** @return Compat */
		public function compat() {
			if ( null === $this->compat ) {
				$this->compat = new Compat( $this );
			}
			return $this->compat;
		}

		/** @return Admin_UI */
		public function admin_ui() {
			if ( null === $this->admin_ui ) {
				$this->admin_ui = new Admin_UI( $this );
			}
			return $this->admin_ui;
		}

		/**
		 * Build (and register) a tabbed settings page.
		 *
		 * @param array $args See Settings_Page::__construct().
		 * @return Settings_Page
		 */
		public function settings_page( array $args ) {
			$page = new Settings_Page( $this, $args );
			$this->settings_pages[ $page->menu_slug() ] = $page;
			$page->register();
			return $page;
		}

		/** @return Settings_Page|null */
		public function get_settings_page( $menu_slug ) {
			return isset( $this->settings_pages[ $menu_slug ] ) ? $this->settings_pages[ $menu_slug ] : null;
		}
	}

endif;
