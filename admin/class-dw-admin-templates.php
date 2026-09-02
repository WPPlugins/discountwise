<?php
/**
 * Simple-mode templates (the "Vidish lesson" from the spec, D6).
 *
 * Four preset starting points. Each card links to the normal Add New form
 * with a ?template= seed, so a complete rule is two clicks away: pick the
 * template, then Save. The full builder stays underneath for power users.
 *
 * The seed values themselves live in DiscountWise_Admin_Rule_Form::seed_from_template()
 * so the prefill and the form's field rendering stay in one place.
 *
 * @package DiscountWise
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DiscountWise_Admin_Templates {

	/** @var DiscountWise_Plugin */
	private $plugin;

	public function __construct( DiscountWise_Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	/**
	 * Render the template gallery.
	 */
	public function render() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		$cards = array(
			'storewide_sale' => array(
				'icon'  => 'megaphone',
				'title' => __( 'Storewide Sale', 'discountwise' ),
				'desc'  => __( 'A percentage off every product in your store. Perfect for a seasonal or flash sale.', 'discountwise' ),
			),
			'bulk_discount'  => array(
				'icon'  => 'screenoptions',
				'title' => __( 'Bulk Discount', 'discountwise' ),
				'desc'  => __( 'Buy more, pay less. Tiered pricing that rewards larger quantities (e.g. 3+ save 10%, 8+ save 20%).', 'discountwise' ),
			),
			'wholesale_role' => array(
				'icon'  => 'groups',
				'title' => __( 'Wholesale Role Price', 'discountwise' ),
				'desc'  => __( 'A standing discount for a customer role such as wholesale or trade. Your free B2B pricing.', 'discountwise' ),
			),
			'category_sale'  => array(
				'icon'  => 'category',
				'title' => __( 'Category Sale', 'discountwise' ),
				'desc'  => __( 'A percentage off everything inside one or more product categories.', 'discountwise' ),
			),
		);
		?>
		<div class="wrap dw-templates-wrap">
			<h1><?php esc_html_e( 'Discount Templates', 'discountwise' ); ?></h1>
			<p class="dw-templates-intro">
				<?php esc_html_e( 'Pick a starting point and we prefill the rule for you. Adjust it and save. Want full control? Use Add New for the complete builder.', 'discountwise' ); ?>
			</p>

			<div class="dw-template-grid">
				<?php foreach ( $cards as $key => $card ) : ?>
					<div class="dw-template-card">
						<span class="dashicons dashicons-<?php echo esc_attr( $card['icon'] ); ?>"></span>
						<h2><?php echo esc_html( $card['title'] ); ?></h2>
						<p><?php echo esc_html( $card['desc'] ); ?></p>
						<a class="button button-primary" href="<?php echo esc_url( admin_url( 'admin.php?page=discountwise-add-rule&template=' . $key ) ); ?>">
							<?php esc_html_e( 'Use this template', 'discountwise' ); ?>
						</a>
					</div>
				<?php endforeach; ?>
			</div>
		</div>
		<?php
	}
}
