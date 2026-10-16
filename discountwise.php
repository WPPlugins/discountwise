<?php
/**
 * Plugin Name: DiscountWise - Bulk Discounts, Quantity & Role Based Pricing for WooCommerce
 * Plugin URI: https://devtonicstudios.com/discountwise
 * Description: The fast, B2B-ready discount plugin: percentage and fixed discounts for products, categories or the whole store, with scheduling and zero slowdown on big catalogs.
 * Version: 1.0.1
 * Author: DevTonic Studios
 * Author URI: https://devtonicstudios.com
 * Text Domain: discountwise
 * Domain Path: /languages
 * Requires at least: 5.8
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * WC requires at least: 5.0
 * WC tested up to: 11.1
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'DISCOUNTWISE_PLUGIN_FILE', __FILE__ );
define( 'DISCOUNTWISE_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'DISCOUNTWISE_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'DISCOUNTWISE_VERSION', '1.0.1' );

require_once DISCOUNTWISE_PLUGIN_DIR . 'core/loader.php';
require_once DISCOUNTWISE_PLUGIN_DIR . 'includes/class-dw-install.php';
require_once DISCOUNTWISE_PLUGIN_DIR . 'includes/class-dw-rules-repository.php';
require_once DISCOUNTWISE_PLUGIN_DIR . 'includes/class-dw-rule-engine.php';
require_once DISCOUNTWISE_PLUGIN_DIR . 'includes/class-dw-pricing.php';
require_once DISCOUNTWISE_PLUGIN_DIR . 'includes/class-dw-cart.php';
require_once DISCOUNTWISE_PLUGIN_DIR . 'public/class-dw-display.php';
require_once DISCOUNTWISE_PLUGIN_DIR . 'includes/class-dw-plugin.php';

// Activation/deactivation registered at top level of the main file only (build plan rule).
register_activation_hook( __FILE__, array( 'DiscountWise_Install', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'DiscountWise_Install', 'deactivate' ) );

/**
 * Plugin container accessor.
 *
 * @return DiscountWise_Plugin
 */
function discountwise() {
	return DiscountWise_Plugin::instance();
}

add_action( 'plugins_loaded', array( 'DiscountWise_Plugin', 'instance' ), 11 );

// Translations: WordPress.org auto-loads language packs for hosted plugins
// since WP 4.6, so no manual load_plugin_textdomain() call is needed.
