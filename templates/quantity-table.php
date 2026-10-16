<?php
/**
 * Quantity discount table, shown on the product page when a quantity-tier
 * rule targets the product.
 *
 * Override this template by copying it to:
 *   {your-theme}/discountwise/quantity-table.php
 *
 * @package DiscountWise\Templates
 * @version 1.0.1
 *
 * @var array[]    $rows          Each: range (string), price_html (string), save_html (string).
 * @var WC_Product $product       The product being viewed.
 * @var array      $rule          The compiled quantity-tier rule (id, title, tiers, ...).
 * @var string     $price_heading Optional second column heading (a calculated-price product shows what comes off each item).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
$discountwise_has_save = (bool) array_filter( wp_list_pluck( $rows, 'save_html' ) );
?>
<div class="dw-quantity-table-wrap">
	<h3 class="dw-quantity-table-title"><?php esc_html_e( 'Buy more, pay less', 'discountwise' ); ?></h3>
	<table class="dw-quantity-table">
		<thead>
			<tr>
				<th><?php esc_html_e( 'Quantity', 'discountwise' ); ?></th>
				<th><?php echo esc_html( isset( $price_heading ) ? $price_heading : __( 'Price per item', 'discountwise' ) ); ?></th>
				<?php if ( $discountwise_has_save ) : ?>
					<th></th>
				<?php endif; ?>
			</tr>
		</thead>
		<tbody>
			<?php foreach ( $rows as $discountwise_row ) : ?>
				<tr>
					<td><?php echo esc_html( $discountwise_row['range'] ); ?></td>
					<td><?php echo wp_kses_post( $discountwise_row['price_html'] ); ?></td>
					<?php if ( $discountwise_has_save ) : ?>
						<td class="dw-quantity-save"><?php echo wp_kses_post( $discountwise_row['save_html'] ); ?></td>
					<?php endif; ?>
				</tr>
			<?php endforeach; ?>
		</tbody>
	</table>
</div>
