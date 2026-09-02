<?php
/**
 * Plugin container: builds the DevTonic Core instance, wires the pricing
 * layer, and loads admin screens only in admin requests.
 *
 * @package DiscountWise
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class DiscountWise_Plugin {

	/** @var DiscountWise_Plugin|null */
	private static $instance = null;

	/** @var \DiscountWise\Core\Core */
	public $core;

	/** @var DiscountWise_Rules_Repository|null */
	public $repository = null;

	/** @var DiscountWise_Pricing|null */
	public $pricing = null;

	/** @var DiscountWise_Cart|null */
	public $cart = null;

	/** @var DiscountWise_Display|null */
	public $display = null;

	/** @var DiscountWise_Admin|null */
	public $admin = null;

	/** @var \DiscountWise\Core\Settings_Page|null */
	public $settings_page = null;

	/**
	 * @return DiscountWise_Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
			self::$instance->boot();
		}
		return self::$instance;
	}

	private function __construct() {}

	/**
	 * Wire everything. Runs once on plugins_loaded (11).
	 */
	private function boot() {
		$this->core = new \DiscountWise\Core\Core(
			array(
				'plugin_file' => DISCOUNTWISE_PLUGIN_FILE,
				'slug'        => 'discountwise',
				'name'        => 'DiscountWise',
				'version'     => DISCOUNTWISE_VERSION,
				'capability'  => 'manage_woocommerce',
				'requires'    => array(
					'php' => '7.4',
					'wp'  => '5.8',
					'wc'  => '5.0',
				),
			)
		);

		$this->core->boot();

		if ( ! $this->core->compat()->requirements_met() ) {
			$this->core->compat()->show_requirement_notices();
			return;
		}

		$this->repository = new DiscountWise_Rules_Repository();

		// Settings changes (stacking mode) alter compiled behavior -> rebuild.
		add_action( 'add_option_discountwise_settings', array( $this->repository, 'bump_version' ) );
		add_action( 'update_option_discountwise_settings', array( $this->repository, 'bump_version' ) );

		$this->pricing = new DiscountWise_Pricing( $this->repository );
		$this->pricing->register();

		$this->cart = new DiscountWise_Cart( $this->repository, $this->pricing );
		$this->cart->register();

		$this->display = new DiscountWise_Display( $this );
		$this->display->register();

		$this->register_settings_page();

		// Schema guard runs on EVERY request, not just admin: a plugin dropped
		// in via git/deploy (no activation hook) would otherwise have no rules
		// table on its first front-end hit. maybe_upgrade() is a single cached
		// option compare that early-returns in the steady state.
		DiscountWise_Install::maybe_upgrade();

		if ( is_admin() ) {
			require_once DISCOUNTWISE_PLUGIN_DIR . 'admin/class-dw-rules-list-table.php';
			require_once DISCOUNTWISE_PLUGIN_DIR . 'admin/class-dw-admin-rule-form.php';
			require_once DISCOUNTWISE_PLUGIN_DIR . 'admin/class-dw-admin-tester.php';
			require_once DISCOUNTWISE_PLUGIN_DIR . 'admin/class-dw-admin-templates.php';
			require_once DISCOUNTWISE_PLUGIN_DIR . 'admin/class-dw-admin.php';

			$this->admin = new DiscountWise_Admin( $this );
			$this->admin->register();
		}
	}

	/**
	 * Settings via the DevTonic Core tabbed settings wrapper, as a submenu
	 * of the DiscountWise menu (the menu itself is added by DiscountWise_Admin).
	 */
	private function register_settings_page() {
		$this->settings_page = $this->core->settings_page(
			array(
				'page_title'  => __( 'DiscountWise Settings', 'discountwise' ),
				'menu_title'  => __( 'Settings', 'discountwise' ),
				'menu_slug'   => 'discountwise-settings',
				'option_name' => 'discountwise_settings',
				'parent'      => 'discountwise',
			)
		);

		$this->settings_page->add_tab( 'general', __( 'General', 'discountwise' ) );

		$this->settings_page->add_field(
			'general',
			array(
				'id'          => 'stacking_mode',
				'type'        => 'select',
				'label'       => __( 'When several rules match the same product', 'discountwise' ),
				'default'     => 'apply_all',
				'options'     => array(
					'apply_all'     => __( 'Apply all rules (stacked, in priority order)', 'discountwise' ),
					'apply_first'   => __( 'Apply only the first matching rule (by priority)', 'discountwise' ),
					'apply_biggest' => __( 'Apply only the biggest single discount', 'discountwise' ),
				),
				'description' => __( 'Rule priority is set by dragging rows on the Rules screen.', 'discountwise' ),
			)
		);

		$this->settings_page->add_field(
			'general',
			array(
				'id'          => 'remove_data_on_uninstall',
				'type'        => 'checkbox',
				'label'       => __( 'Remove data on uninstall', 'discountwise' ),
				'default'     => 'no',
				'description' => __( 'Delete all rules and settings when the plugin is deleted. Leave off to keep your rules for a reinstall.', 'discountwise' ),
			)
		);

		$this->settings_page->add_tab( 'display', __( 'Display', 'discountwise' ) );

		$this->settings_page->add_field(
			'display',
			array(
				'id'          => 'strikeout_enabled',
				'type'        => 'checkbox',
				'label'       => __( 'Strikeout pricing', 'discountwise' ),
				'default'     => 'yes',
				'description' => __( 'Cross out the original price next to the discounted one (product pages and cart).', 'discountwise' ),
			)
		);

		$this->settings_page->add_field(
			'display',
			array(
				'id'          => 'sale_badge',
				'type'        => 'select',
				'label'       => __( 'Sale badge on discounted products', 'discountwise' ),
				'default'     => 'default',
				'options'     => array(
					'default' => __( 'Theme default badge (Sale!)', 'discountwise' ),
					'percent' => __( 'Show percentage saved (e.g. -15%)', 'discountwise' ),
					'off'     => __( 'No badge for rule discounts', 'discountwise' ),
				),
				'description' => __( 'Products with their own WooCommerce sale price always keep their badge.', 'discountwise' ),
			)
		);

		$this->settings_page->add_field(
			'display',
			array(
				'id'          => 'you_saved_enabled',
				'type'        => 'checkbox',
				'label'       => __( '"You saved" total', 'discountwise' ),
				'default'     => 'yes',
				'description' => __( 'Show the total savings as a row in the classic cart and checkout totals.', 'discountwise' ),
			)
		);

		$this->settings_page->add_field(
			'display',
			array(
				'id'          => 'qty_table_enabled',
				'type'        => 'checkbox',
				'label'       => __( 'Quantity discount table', 'discountwise' ),
				'default'     => 'yes',
				'description' => __( 'Show the bulk-pricing table on product pages that have a quantity-tier rule. Template overridable at {theme}/discountwise/quantity-table.php.', 'discountwise' ),
			)
		);

		// "More from DevTonic" panel under the settings form.
		add_action(
			$this->core->hook( 'settings_after_discountwise-settings' ),
			function () {
				$this->core->admin_ui()->render_cross_promo();
			}
		);
	}

	/**
	 * One settings value with default fallback.
	 *
	 * @param string $key     Field id.
	 * @param mixed  $default Fallback when unset.
	 * @return mixed
	 */
	public function get_setting( $key, $default = null ) {
		$settings = get_option( 'discountwise_settings', array() );
		if ( is_array( $settings ) && array_key_exists( $key, $settings ) ) {
			return $settings[ $key ];
		}
		return $default;
	}
}
