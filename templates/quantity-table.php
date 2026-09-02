<?php
/**
 * Quantity discount table, shown on the product page when a quantity-tier
 * rule targets the product.
 *
 * Override this template by copying it to:
 *   {your-theme}/discountwise/quantity-table.php
 *
 * @package DiscountWise\Templates
 * @version 0.3.0
 *
 * @var array[]    $rows    Each: range (string), price_html (string), save_html (string).
 * @var WC_Product $product The product being viewed.
 * @var array      $rule    The compiled quantity-tier rule (id, title, tiers, ...).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<div class="dw-quantity-table-wrap">
	<h3 class="dw-quantity-table-title"><?php esc_html_e( 'Buy more, pay less', 'discountwise' ); ?></h3>
	<table class="dw-quantity-table">
		<thead>
			<tr>
				<th><?php esc_html_e( 'Quantity', 'discountwise' ); ?></th>
				<th><?php esc_html_e( 'Price per item', 'discountwise' ); ?></th>
				<th></th>
			</tr>
		</thead>
		<tbody>
			<?php foreach ( $rows as $discountwise_row ) : ?>
				<tr>
					<td><?php echo esc_html( $discountwise_row['range'] ); ?></td>
					<td><?php echo wp_kses_post( $discountwise_row['price_html'] ); ?></td>
					<td class="dw-quantity-save"><?php echo wp_kses_post( $discountwise_row['save_html'] ); ?></td>
				</tr>
			<?php endforeach; ?>
		</tbody>
	</table>
</div>
