<?php
/**
 * DiscountWise Pro's Reports and Import / Export screens, shown where Pro has
 * them. They only show what Pro adds: every control is disabled and has no
 * name, there is no handler behind them, and nothing is read or saved.
 *
 * @package DiscountWise
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DiscountWise_Admin_Tools {

	/** @var DiscountWise_Plugin */
	private $plugin;

	public function __construct( DiscountWise_Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	/**
	 * Pro's Import / Export screen.
	 */
	public function render() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		?>
		<div class="wrap dw-tools-wrap dw-pro-page">
			<h1><?php esc_html_e( 'Import / Export', 'discountwise' ); ?> <?php echo wp_kses_post( DiscountWise_Plugin::pro_badge( 'tools' ) ); ?></h1>
			<p class="dw-pro-intro"><?php esc_html_e( 'In DiscountWise Pro, this page saves your discounts to a file, as a backup or to load them on another shop.', 'discountwise' ); ?></p>

			<div class="dw-pro-panel dw-pro-locked">
				<h2><?php esc_html_e( 'Export rules', 'discountwise' ); ?></h2>
				<p><?php esc_html_e( 'Download all your discount rules as a JSON file. Keep it as a backup, or import it on another site.', 'discountwise' ); ?></p>
				<button type="button" class="button" disabled><?php esc_html_e( 'Export rules (JSON)', 'discountwise' ); ?></button>
			</div>

			<div class="dw-pro-panel dw-pro-locked">
				<h2><?php esc_html_e( 'Import rules', 'discountwise' ); ?></h2>
				<p><?php esc_html_e( 'Upload a DiscountWise export file. Imported rules are added switched OFF, so nothing changes your prices until you enable them.', 'discountwise' ); ?></p>
				<button type="button" class="button" disabled><?php esc_html_e( 'Choose a file and import', 'discountwise' ); ?></button>
			</div>

			<p class="dw-pro-cta">
				<a class="button button-primary" href="<?php echo esc_url( DiscountWise_Plugin::pro_url( 'tools' ) ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'See DiscountWise Pro', 'discountwise' ); ?></a>
			</p>
		</div>
		<?php
	}

	/**
	 * Pro's Reports screen, with this shop's own discounts listed. The numbers are what Pro
	 * counts, so they are not shown here.
	 */
	public function render_reports() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		$rules = $this->plugin->repository->all();
		?>
		<div class="wrap dw-reports-wrap dw-pro-page">
			<h1><?php esc_html_e( 'Reports', 'discountwise' ); ?> <?php echo wp_kses_post( DiscountWise_Plugin::pro_badge( 'reports' ) ); ?></h1>
			<p class="dw-pro-intro"><?php esc_html_e( 'In DiscountWise Pro, this page counts every order that used one of your discounts: what customers saved, how many orders had a discount, and how often each discount ran. Pro starts counting on the day it is switched on.', 'discountwise' ); ?></p>

			<div class="dw-report-cards">
				<div class="dw-report-card dw-pro-locked">
					<span class="dw-report-label"><?php esc_html_e( 'Customer savings', 'discountwise' ); ?></span>
					<span class="dw-report-value dw-report-in-pro"><?php esc_html_e( 'Counted in Pro', 'discountwise' ); ?></span>
				</div>
				<div class="dw-report-card dw-pro-locked">
					<span class="dw-report-label"><?php esc_html_e( 'Orders with a discount', 'discountwise' ); ?></span>
					<span class="dw-report-value dw-report-in-pro"><?php esc_html_e( 'Counted in Pro', 'discountwise' ); ?></span>
				</div>
			</div>

			<h2><?php esc_html_e( 'Rule usage', 'discountwise' ); ?></h2>
			<table class="widefat striped dw-report-table">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Rule', 'discountwise' ); ?></th>
						<th><?php esc_html_e( 'Type', 'discountwise' ); ?></th>
						<th><?php esc_html_e( 'Times used', 'discountwise' ); ?></th>
						<th><?php esc_html_e( 'Total limit', 'discountwise' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php if ( empty( $rules ) ) : ?>
						<tr><td colspan="4"><?php esc_html_e( 'No rules yet.', 'discountwise' ); ?></td></tr>
					<?php else : ?>
						<?php foreach ( $rules as $rule ) : ?>
							<tr>
								<td><?php echo esc_html( $rule['title'] ); ?></td>
								<td><?php echo esc_html( DiscountWise_Admin_Tester::type_label( $rule['type'] ) ); ?></td>
								<td class="dw-report-in-pro"><?php esc_html_e( 'Counted in Pro', 'discountwise' ); ?></td>
								<td><?php esc_html_e( 'No limit', 'discountwise' ); ?></td>
							</tr>
						<?php endforeach; ?>
					<?php endif; ?>
				</tbody>
			</table>
			<p class="description"><?php esc_html_e( 'Usage is counted when an order is placed. Savings are what customers saved through DiscountWise rules.', 'discountwise' ); ?></p>

			<p class="dw-pro-cta">
				<a class="button button-primary" href="<?php echo esc_url( DiscountWise_Plugin::pro_url( 'reports' ) ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'See DiscountWise Pro', 'discountwise' ); ?></a>
			</p>
		</div>
		<?php
	}
}
