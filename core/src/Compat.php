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
		 * Check the minimums from the core config ('requires' key).
		 *
		 * @return string[] Translated error messages; empty array means all good.
		 */
		public function requirement_errors() {
			$requires = (array) $this->core->config( 'requires', array() );
			$name     = $this->core->name();
			$errors   = array();

			if ( ! empty( $requires['php'] ) && version_compare( PHP_VERSION, $requires['php'], '<' ) ) {
				$errors[] = sprintf(
					/* translators: 1: plugin name, 2: required PHP version, 3: current PHP version */
					__( '%1$s requires PHP %2$s or higher. This site runs PHP %3$s.', 'discountwise' ),
					$name,
					$requires['php'],
					PHP_VERSION
				);
			}

			if ( ! empty( $requires['wp'] ) ) {
				global $wp_version;
				if ( version_compare( $wp_version, $requires['wp'], '<' ) ) {
					$errors[] = sprintf(
						/* translators: 1: plugin name, 2: required WordPress version, 3: current WordPress version */
						__( '%1$s requires WordPress %2$s or higher. This site runs WordPress %3$s.', 'discountwise' ),
						$name,
						$requires['wp'],
						$wp_version
					);
				}
			}

			if ( ! empty( $requires['wc'] ) ) {
				if ( ! $this->is_woocommerce_active() ) {
					$errors[] = sprintf(
						/* translators: %s: plugin name */
						__( '%s requires WooCommerce to be installed and active.', 'discountwise' ),
						$name
					);
				} elseif ( ! $this->wc_version_at_least( $requires['wc'] ) ) {
					$errors[] = sprintf(
						/* translators: 1: plugin name, 2: required WooCommerce version, 3: current WooCommerce version */
						__( '%1$s requires WooCommerce %2$s or higher. This site runs WooCommerce %3$s.', 'discountwise' ),
						$name,
						$requires['wc'],
						defined( 'WC_VERSION' ) ? WC_VERSION : '?'
					);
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
			$errors = $this->requirement_errors();
			return empty( $errors );
		}

		/**
		 * Print the requirement errors as an admin error notice.
		 */
		public function show_requirement_notices() {
			$errors = $this->requirement_errors();

			if ( empty( $errors ) || ! is_admin() ) {
				return;
			}

			add_action(
				'admin_notices',
				function () use ( $errors ) {
					echo '<div class="notice notice-error"><p><strong>'
						. esc_html( $this->core->name() ) . '</strong></p>';
					foreach ( $errors as $error ) {
						echo '<p>' . esc_html( $error ) . '</p>';
					}
					echo '</div>';
				}
			);
		}
	}

endif;
