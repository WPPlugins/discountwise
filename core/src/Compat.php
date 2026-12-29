<?php
/**
 * DevTonic Core – WooCommerce / environment compatibility helper.
 *
 * Declares HPOS + cart/checkout-blocks compatibility and answers
 * "are the minimum PHP / WP / WooCommerce versions met?".
 *
 * @package DiscountWise\Core
 * @version 1.0.0
 */

namespace DiscountWise\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( Compat::class ) ) :

	class Compat {

		/** @var Core */
		private $core;

		public function __construct( Core $core ) {
			$this->core = $core;
		}

		/**
		 * Hook the WooCommerce feature-compatibility declaration.
		 * Safe to call on sites without WooCommerce (the hook never fires).
		 */
		public function register() {
			add_action( 'before_woocommerce_init', array( $this, 'declare_wc_compatibility' ) );
		}

		/**
		 * Declare HPOS (custom order tables) and block cart/checkout support.
		 * Runs on before_woocommerce_init.
		 */
		public function declare_wc_compatibility() {
			if ( ! class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
				return;
			}

			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
				'custom_order_tables',
				$this->core->plugin_file(),
				true
			);

			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
				'cart_checkout_blocks',
				$this->core->plugin_file(),
				true
			);
		}

		/** @return bool */
		public function is_woocommerce_active() {
			return class_exists( 'WooCommerce' );
		}

		/**
		 * @param string $version Minimum WooCommerce version.
		 * @return bool False when WooCommerce is missing or older than $version.
		 */
		public function wc_version_at_least( $version ) {
			return defined( 'WC_VERSION' ) && version_compare( WC_VERSION, $version, '>=' );
		}

		/**
		 * Which minimums from the core config ('requires' key) are not met. It
		 * makes no words, so it may run on plugins_loaded, before WordPress is
		 * ready to translate them.
		 *
		 * @return string[] Any of 'php', 'wp', 'wc_missing', 'wc'; empty array means all good.
		 */
		private function unmet_requirements() {
			$requires = (array) $this->core->config( 'requires', array() );
			$unmet    = array();

			if ( ! empty( $requires['php'] ) && version_compare( PHP_VERSION, $requires['php'], '<' ) ) {
				$unmet[] = 'php';
			}

			if ( ! empty( $requires['wp'] ) ) {
				global $wp_version;
				if ( version_compare( $wp_version, $requires['wp'], '<' ) ) {
					$unmet[] = 'wp';
				}
			}

			if ( ! empty( $requires['wc'] ) ) {
				if ( ! $this->is_woocommerce_active() ) {
					$unmet[] = 'wc_missing';
				} elseif ( ! $this->wc_version_at_least( $requires['wc'] ) ) {
					$unmet[] = 'wc';
				}
			}

			return $unmet;
		}

		/**
		 * The unmet minimums as sentences. Only call this on init or later.
		 *
		 * @return string[] Translated error messages; empty array means all good.
		 */
		public function requirement_errors() {
			$requires = (array) $this->core->config( 'requires', array() );
			$name     = $this->core->name();
			$errors   = array();

			foreach ( $this->unmet_requirements() as $what ) {
				switch ( $what ) {
					case 'php':
						$errors[] = sprintf(
							/* translators: 1: plugin name, 2: required PHP version, 3: current PHP version */
							__( '%1$s requires PHP %2$s or higher. This site runs PHP %3$s.', 'discountwise' ),
							$name,
							$requires['php'],
							PHP_VERSION
						);
						break;

					case 'wp':
						$errors[] = sprintf(
							/* translators: 1: plugin name, 2: required WordPress version, 3: current WordPress version */
							__( '%1$s requires WordPress %2$s or higher. This site runs WordPress %3$s.', 'discountwise' ),
							$name,
							$requires['wp'],
							$GLOBALS['wp_version']
						);
						break;

					case 'wc_missing':
						$errors[] = sprintf(
							/* translators: %s: plugin name */
							__( '%s requires WooCommerce to be installed and active.', 'discountwise' ),
							$name
						);
						break;

					case 'wc':
						$errors[] = sprintf(
							/* translators: 1: plugin name, 2: required WooCommerce version, 3: current WooCommerce version */
							__( '%1$s requires WooCommerce %2$s or higher. This site runs WooCommerce %3$s.', 'discountwise' ),
							$name,
							$requires['wc'],
							defined( 'WC_VERSION' ) ? WC_VERSION : '?'
						);
						break;
				}
			}

			return $errors;
		}

		/**
		 * Convenience: true when every minimum is met. Typical host usage:
		 *
		 *   if ( ! $core->compat()->requirements_met() ) {
		 *       $core->compat()->show_requirement_notices();
		 *       return; // skip booting the rest of the plugin
		 *   }
		 *
		 * @return bool
		 */
		public function requirements_met() {
			$unmet = $this->unmet_requirements();
			return empty( $unmet );
		}

		/**
		 * Print the requirement errors as an admin error notice. Their words are
		 * made when the notice is printed.
		 */
		public function show_requirement_notices() {
			if ( ! is_admin() || $this->requirements_met() ) {
				return;
			}

			add_action(
				'admin_notices',
				function () {
					echo '<div class="notice notice-error"><p><strong>'
						. esc_html( $this->core->name() ) . '</strong></p>';
					foreach ( $this->requirement_errors() as $error ) {
						echo '<p>' . esc_html( $error ) . '</p>';
					}
					echo '</div>';
				}
			);
		}
	}

endif;
