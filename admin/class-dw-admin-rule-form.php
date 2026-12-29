<?php
/**
 * Add/Edit rule screen + its save handler.
 *
 * Dates: the form takes site-local datetimes (datetime-local inputs) and
 * stores UTC via get_gmt_from_date(); the list screen converts back.
 *
 * @package DiscountWise
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DiscountWise_Admin_Rule_Form {

	/** @var DiscountWise_Plugin */
	private $plugin;

	public function __construct( DiscountWise_Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	/**
	 * Render the form (add new, or edit when ?rule= is present).
	 */
	public function render() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		$rule_id = isset( $_GET['rule'] ) ? absint( $_GET['rule'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only routing.
		$rule    = $rule_id ? $this->plugin->repository->get( $rule_id ) : null;

		if ( $rule_id && ! $rule ) {
			echo '<div class="wrap"><h1>' . esc_html__( 'Edit Discount Rule', 'discountwise' ) . '</h1><p>'
				. esc_html__( 'That rule no longer exists.', 'discountwise' ) . '</p></div>';
			return;
		}

		// Simple-mode prefill: a ?template= seed for a brand-new rule.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only GET prefill, no state change.
		$dw_template = ( ! $rule && isset( $_GET['template'] ) ) ? sanitize_key( wp_unslash( $_GET['template'] ) ) : '';
		$seed        = '' !== $dw_template ? $this->seed_from_template( $dw_template ) : null;

		$config        = $rule ? $rule['config'] : ( $seed ? $seed['config'] : array() );
		$title         = $rule ? $rule['title'] : ( $seed ? $seed['title'] : '' );
		$type          = $rule ? $rule['type'] : ( $seed ? $seed['type'] : 'percentage' );
		$status        = $rule ? $rule['status'] : 'enabled';
		$priority      = $rule ? (int) $rule['priority'] : ( count( $this->plugin->repository->all() ) + 1 ) * 10;
		$scope         = isset( $config['scope'] ) ? $config['scope'] : 'storewide';
		$amount        = isset( $config['amount'] ) ? (float) $config['amount'] : '';
		$product_ids   = isset( $config['product_ids'] ) ? array_map( 'intval', (array) $config['product_ids'] ) : array();
		$category_ids  = isset( $config['category_ids'] ) ? array_map( 'intval', (array) $config['category_ids'] ) : array();
		$rule_roles    = isset( $config['roles'] ) ? array_map( 'sanitize_key', (array) $config['roles'] ) : array();
		$tiers         = isset( $config['tiers'] ) ? (array) $config['tiers'] : array();
		$tier_type     = $this->tier_type( isset( $config['tier_type'] ) ? $config['tier_type'] : '' );
		$tier_number   = 'price' === $tier_type ? 'price' : 'amount'; // Its key in a tier, see parse_tiers().
		$threshold     = isset( $config['threshold'] ) ? (float) $config['threshold'] : '';
		$discount_type = isset( $config['discount_type'] ) && 'percentage' === $config['discount_type'] ? 'percentage' : 'fixed';
		$cart_label    = isset( $config['label'] ) ? (string) $config['label'] : '';
		$buy_qty       = isset( $config['buy_qty'] ) ? (int) $config['buy_qty'] : 2;
		$get_qty       = isset( $config['get_qty'] ) ? (int) $config['get_qty'] : 1;
		$date_from     = $rule && $rule['date_from'] ? $this->utc_to_input( $rule['date_from'] ) : '';
		$date_to       = $rule && $rule['date_to'] ? $this->utc_to_input( $rule['date_to'] ) : '';

		$categories = get_terms(
			array(
				'taxonomy'   => 'product_cat',
				'hide_empty' => false,
			)
		);

		$roles = array( 'guest' => __( 'Guests (not logged in)', 'discountwise' ) );
		foreach ( wp_roles()->get_names() as $role_key => $role_name ) {
			$roles[ $role_key ] = translate_user_role( $role_name );
		}

		$currency = html_entity_decode( get_woocommerce_currency_symbol() );

		// Render each conditional row already shown/hidden for the current
		// type, so they don't flash visible on load before admin-rules.js runs.
		// Mirrors the type -> rows map in that script.
		$dw_type_rows    = array(
			'percentage'     => array( 'amount', 'scope' ),
			'fixed'          => array( 'amount', 'scope' ),
			'fixed_price'    => array( 'amount', 'scope' ),
			'quantity_tiers' => array( 'tiers', 'scope' ),
			'cart_discount'  => array( 'amount', 'cart' ),
			'bogo'           => array( 'bogo', 'scope' ),
		);
		$dw_visible_rows = isset( $dw_type_rows[ $type ] ) ? $dw_type_rows[ $type ] : $dw_type_rows['percentage'];
		$row_hidden      = function ( $row ) use ( $dw_visible_rows ) {
			return in_array( $row, $dw_visible_rows, true ) ? '' : ' style="display:none;"';
		};
		$scope_on          = in_array( 'scope', $dw_visible_rows, true );
		$products_hidden   = ( $scope_on && 'products' === $scope ) ? '' : ' style="display:none;"';
		$categories_hidden = ( $scope_on && 'categories' === $scope ) ? '' : ' style="display:none;"';
		$amount_label      = 'fixed_price' === $type
			? __( 'New price', 'discountwise' )
			: ( 'cart_discount' === $type ? __( 'Discount amount', 'discountwise' ) : __( 'Amount', 'discountwise' ) );
		?>
		<div class="wrap dw-rule-form-wrap">
			<h1><?php echo $rule ? esc_html__( 'Edit Discount Rule', 'discountwise' ) : esc_html__( 'Add Discount Rule', 'discountwise' ); ?></h1>

			<?php if ( $seed ) : ?>
				<div class="notice notice-info inline dw-template-note"><p><?php echo esc_html( $seed['note'] ); ?></p></div>
			<?php endif; ?>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'discountwise_save_rule' ); ?>
				<input type="hidden" name="action" value="discountwise_save_rule">
				<input type="hidden" name="dw_rule_id" value="<?php echo esc_attr( $rule_id ); ?>">

				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="dw_title"><?php esc_html_e( 'Rule name', 'discountwise' ); ?></label></th>
						<td>
							<input type="text" id="dw_title" name="dw_title" class="regular-text" required
								value="<?php echo esc_attr( $title ); ?>"
								placeholder="<?php esc_attr_e( 'e.g. Summer sale 10%', 'discountwise' ); ?>">
							<p class="description"><?php esc_html_e( 'Shown to customers only on BOGO free items and cart discount lines.', 'discountwise' ); ?></p>
						</td>
					</tr>

					<tr>
						<th scope="row"><?php esc_html_e( 'Enabled', 'discountwise' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="dw_enabled" value="yes" <?php checked( 'enabled', $status ); ?>>
								<?php esc_html_e( 'Rule is active (within its schedule, if set)', 'discountwise' ); ?>
							</label>
						</td>
					</tr>

					<tr>
						<th scope="row"><label for="dw_type"><?php esc_html_e( 'Discount type', 'discountwise' ); ?></label></th>
						<td>
							<select id="dw_type" name="dw_type">
								<option value="percentage" <?php selected( 'percentage', $type ); ?>><?php esc_html_e( 'Percentage off', 'discountwise' ); ?></option>
								<option value="fixed" <?php selected( 'fixed', $type ); ?>><?php esc_html_e( 'Fixed amount off (per unit)', 'discountwise' ); ?></option>
								<option value="fixed_price" <?php selected( 'fixed_price', $type ); ?>><?php esc_html_e( 'Set exact price (e.g. role price)', 'discountwise' ); ?></option>
								<option value="quantity_tiers" <?php selected( 'quantity_tiers', $type ); ?>><?php esc_html_e( 'Quantity tiers (bulk pricing)', 'discountwise' ); ?></option>
								<option value="cart_discount" <?php selected( 'cart_discount', $type ); ?>><?php esc_html_e( 'Cart discount (spend over X, get Y)', 'discountwise' ); ?></option>
								<option value="bogo" <?php selected( 'bogo', $type ); ?>><?php esc_html_e( 'BOGO: buy X get X free (same product)', 'discountwise' ); ?></option>
								<optgroup label="<?php esc_attr_e( 'In DiscountWise Pro', 'discountwise' ); ?>">
									<option value="" disabled><?php esc_html_e( 'Free gift (spend over X, get a product free)', 'discountwise' ); ?></option>
									<option value="" disabled><?php esc_html_e( 'Bundle (buy a set of products together, get a discount)', 'discountwise' ); ?></option>
								</optgroup>
							</select>
							<p class="description dw-pro-note">
								<?php esc_html_e( 'Free gift and Bundle deals are in DiscountWise Pro.', 'discountwise' ); ?>
								<?php echo wp_kses_post( DiscountWise_Plugin::pro_badge( 'rule-form-types' ) ); ?>
							</p>
						</td>
					</tr>

					<tr class="dw-row-amount"<?php echo $row_hidden( 'amount' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- literal style attribute. ?>>
						<th scope="row"><label for="dw_amount" id="dw-amount-label"><?php echo esc_html( $amount_label ); ?></label></th>
						<td>
							<input type="number" id="dw_amount" name="dw_amount" step="0.01" min="0" class="small-text"
								value="<?php echo esc_attr( $amount ); ?>">
							<span id="dw-amount-suffix" class="dw-amount-suffix"><?php echo 'percentage' === $type ? '%' : esc_html( $currency ); ?></span>
						</td>
					</tr>

					<tr class="dw-row-cart"<?php echo $row_hidden( 'cart' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
						<th scope="row"><label for="dw_threshold"><?php esc_html_e( 'Cart condition', 'discountwise' ); ?></label></th>
						<td>
							<label for="dw_threshold"><?php esc_html_e( 'Cart subtotal is at least', 'discountwise' ); ?></label>
							<input type="number" id="dw_threshold" name="dw_threshold" step="0.01" min="0" class="small-text"
								value="<?php echo esc_attr( $threshold ); ?>">
							<span class="dw-amount-suffix"><?php echo esc_html( $currency ); ?></span>
							&nbsp;&nbsp;
							<label for="dw_cart_discount_type"><?php esc_html_e( 'Discount as', 'discountwise' ); ?></label>
							<select id="dw_cart_discount_type" name="dw_cart_discount_type">
								<option value="fixed" <?php selected( 'fixed', $discount_type ); ?>><?php esc_html_e( 'Fixed amount', 'discountwise' ); ?></option>
								<option value="percentage" <?php selected( 'percentage', $discount_type ); ?>><?php esc_html_e( 'Percentage of subtotal', 'discountwise' ); ?></option>
							</select>
							<p>
								<label for="dw_cart_label"><?php esc_html_e( 'Line label in cart (optional)', 'discountwise' ); ?></label><br>
								<input type="text" id="dw_cart_label" name="dw_cart_label" class="regular-text"
									value="<?php echo esc_attr( $cart_label ); ?>"
									placeholder="<?php esc_attr_e( 'e.g. Loyalty discount', 'discountwise' ); ?>">
							</p>
							<p class="description dw-pro-note">
								<?php
								printf(
									/* translators: %s: an example amount of money, e.g. $12.50 */
									esc_html__( 'Pro shows shoppers in the cart: "Spend %s more to unlock Loyalty discount."', 'discountwise' ),
									esc_html( wp_strip_all_tags( wc_price( 12.5 ) ) )
								);
								?>
								<?php echo wp_kses_post( DiscountWise_Plugin::pro_badge( 'rule-form-cart' ) ); ?>
							</p>
						</td>
					</tr>

					<tr class="dw-row-tiers"<?php echo $row_hidden( 'tiers' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
						<th scope="row"><?php esc_html_e( 'Quantity tiers', 'discountwise' ); ?></th>
						<td>
							<p>
								<label for="dw_tier_type"><?php esc_html_e( 'Tier discounts are', 'discountwise' ); ?></label>
								<select id="dw_tier_type" name="dw_tier_type">
									<option value="percentage" <?php selected( 'percentage', $tier_type ); ?>><?php esc_html_e( 'Percentage off', 'discountwise' ); ?></option>
									<option value="fixed" <?php selected( 'fixed', $tier_type ); ?>><?php esc_html_e( 'Fixed amount off per unit', 'discountwise' ); ?></option>
									<option value="price" <?php selected( 'price', $tier_type ); ?>><?php esc_html_e( 'Fixed price per unit', 'discountwise' ); ?></option>
								</select>
							</p>
							<table class="dw-tiers-table" id="dw-tiers-table">
								<thead>
									<tr>
										<th><?php esc_html_e( 'From qty', 'discountwise' ); ?></th>
										<th><?php esc_html_e( 'To qty (empty = no limit)', 'discountwise' ); ?></th>
										<th>
											<span class="dw-tier-off"<?php echo 'price' === $tier_type ? ' style="display:none;"' : ''; ?>><?php esc_html_e( 'Discount', 'discountwise' ); ?></span>
											<span class="dw-tier-price"<?php echo 'price' === $tier_type ? '' : ' style="display:none;"'; ?>><?php esc_html_e( 'Price per unit', 'discountwise' ); ?></span>
										</th>
										<th></th>
									</tr>
								</thead>
								<tbody>
									<?php
									if ( empty( $tiers ) ) {
										$tiers = array( array( 'min' => 3, 'max' => '', 'amount' => '' ) );
									}
									foreach ( $tiers as $tier ) :
										?>
										<tr class="dw-tier-row">
											<td><input type="number" name="dw_tier_min[]" min="1" step="1" class="small-text" value="<?php echo esc_attr( isset( $tier['min'] ) ? $tier['min'] : '' ); ?>"></td>
											<td><input type="number" name="dw_tier_max[]" min="1" step="1" class="small-text" value="<?php echo esc_attr( isset( $tier['max'] ) ? $tier['max'] : '' ); ?>"></td>
											<td><input type="number" name="dw_tier_amount[]" min="0" step="0.01" class="small-text" value="<?php echo esc_attr( isset( $tier[ $tier_number ] ) ? $tier[ $tier_number ] : '' ); ?>"></td>
											<td><button type="button" class="button-link dw-remove-tier" aria-label="<?php esc_attr_e( 'Remove tier', 'discountwise' ); ?>">&times;</button></td>
										</tr>
									<?php endforeach; ?>
								</tbody>
							</table>
							<button type="button" class="button" id="dw-add-tier"><?php esc_html_e( 'Add tier', 'discountwise' ); ?></button>
							<p class="description dw-tier-off"<?php echo 'price' === $tier_type ? ' style="display:none;"' : ''; ?>><?php esc_html_e( 'Example: buy 3 to 7, get 10. Buy 8 or more, get 20. Applies to the cart line quantity.', 'discountwise' ); ?></p>
							<p class="description dw-tier-price"<?php echo 'price' === $tier_type ? '' : ' style="display:none;"'; ?>><?php esc_html_e( 'Example: buy 3 to 7, pay 10 each. Buy 8 or more, pay 9 each. Applies to the cart line quantity.', 'discountwise' ); ?></p>
						</td>
					</tr>

					<tr class="dw-row-bogo"<?php echo $row_hidden( 'bogo' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
						<th scope="row"><?php esc_html_e( 'BOGO quantities', 'discountwise' ); ?></th>
						<td>
							<label for="dw_buy_qty"><?php esc_html_e( 'Buy', 'discountwise' ); ?></label>
							<input type="number" id="dw_buy_qty" name="dw_buy_qty" min="1" step="1" class="small-text" value="<?php echo esc_attr( $buy_qty ); ?>">
							<label for="dw_get_qty"><?php esc_html_e( 'get', 'discountwise' ); ?></label>
							<input type="number" id="dw_get_qty" name="dw_get_qty" min="1" step="1" class="small-text" value="<?php echo esc_attr( $get_qty ); ?>">
							<span><?php esc_html_e( 'of the same product free', 'discountwise' ); ?></span>
							<p class="description"><?php esc_html_e( 'Repeats automatically: buy 2 get 1 means 4 paid items earn 2 free ones. The free item is added as its own cart line.', 'discountwise' ); ?></p>

							<p class="dw-bogo-reward dw-pro-locked">
								<label for="dw-pro-get-product"><strong><?php esc_html_e( 'Give a different product free (optional)', 'discountwise' ); ?></strong></label>
								<?php echo wp_kses_post( DiscountWise_Plugin::pro_badge( 'rule-form-bogo' ) ); ?><br>
								<input type="text" id="dw-pro-get-product" class="dw-pro-input" value="" disabled
									placeholder="<?php esc_attr_e( 'Same product the customer bought', 'discountwise' ); ?>">
								<span class="description"><?php esc_html_e( 'Leave empty to give the same product back. Pick a product for a cross-product deal: buy A, get B free.', 'discountwise' ); ?></span>
							</p>
						</td>
					</tr>

					<tr class="dw-row-scope"<?php echo $row_hidden( 'scope' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
						<th scope="row"><label for="dw_scope"><?php esc_html_e( 'Applies to', 'discountwise' ); ?></label></th>
						<td>
							<select id="dw_scope" name="dw_scope">
								<option value="storewide" <?php selected( 'storewide', $scope ); ?>><?php esc_html_e( 'Whole store', 'discountwise' ); ?></option>
								<option value="products" <?php selected( 'products', $scope ); ?>><?php esc_html_e( 'Specific products', 'discountwise' ); ?></option>
								<option value="categories" <?php selected( 'categories', $scope ); ?>><?php esc_html_e( 'Product categories', 'discountwise' ); ?></option>
							</select>
						</td>
					</tr>

					<tr class="dw-scope-products"<?php echo $products_hidden; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
						<th scope="row"><label for="dw_product_ids"><?php esc_html_e( 'Products', 'discountwise' ); ?></label></th>
						<td>
							<select id="dw_product_ids" name="dw_product_ids[]" class="wc-product-search dw-wide" multiple="multiple"
								data-action="woocommerce_json_search_products"
								data-placeholder="<?php esc_attr_e( 'Search for products…', 'discountwise' ); ?>">
								<?php foreach ( $product_ids as $product_id ) : ?>
									<?php
									$product = function_exists( 'wc_get_product' ) ? wc_get_product( $product_id ) : null;
									if ( ! $product ) {
										continue;
									}
									?>
									<option value="<?php echo esc_attr( $product_id ); ?>" selected="selected">
										<?php echo esc_html( $product->get_formatted_name() ); ?>
									</option>
								<?php endforeach; ?>
							</select>
						</td>
					</tr>

					<tr class="dw-scope-categories"<?php echo $categories_hidden; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
						<th scope="row"><label for="dw_category_ids"><?php esc_html_e( 'Categories', 'discountwise' ); ?></label></th>
						<td>
							<select id="dw_category_ids" name="dw_category_ids[]" class="dw-wide" multiple="multiple" size="6">
								<?php if ( is_array( $categories ) ) : ?>
									<?php foreach ( $categories as $term ) : ?>
										<option value="<?php echo esc_attr( $term->term_id ); ?>" <?php selected( in_array( (int) $term->term_id, $category_ids, true ) ); ?>>
											<?php echo esc_html( $term->name ); ?>
										</option>
									<?php endforeach; ?>
								<?php endif; ?>
							</select>
							<p class="description"><?php esc_html_e( 'Hold Ctrl (Cmd on Mac) to select several.', 'discountwise' ); ?></p>
						</td>
					</tr>

					<tr>
						<th scope="row"><label for="dw_roles"><?php esc_html_e( 'Limit to roles (optional)', 'discountwise' ); ?></label></th>
						<td>
							<select id="dw_roles" name="dw_roles[]" class="dw-wide" multiple="multiple" size="5">
								<?php foreach ( $roles as $role_key => $role_label ) : ?>
									<option value="<?php echo esc_attr( $role_key ); ?>" <?php selected( in_array( $role_key, $rule_roles, true ) ); ?>>
										<?php echo esc_html( $role_label ); ?>
									</option>
								<?php endforeach; ?>
							</select>
							<p class="description"><?php esc_html_e( 'Empty = everyone. Pick "Wholesale" for B2B pricing, or "Guests" for visitor-only offers.', 'discountwise' ); ?></p>
						</td>
					</tr>

					<?php
					$this->render_pro_row(
						'customers',
						__( 'Limit to customers (optional)', 'discountwise' ),
						array(
							'control'     => 'text',
							'placeholder' => __( 'Search customers by name or email…', 'discountwise' ),
						),
						__( 'Give named accounts their own price. Empty = not limited by customer.', 'discountwise' )
					);

					$this->render_pro_row(
						'email-domains',
						__( 'Limit to email domains (optional)', 'discountwise' ),
						array(
							'control'     => 'textarea',
							'placeholder' => 'acme.com, partner.co',
						),
						__( 'One or more domains, separated by commas. The logged-in customer must have an email at one of them. Great for company-wide B2B pricing.', 'discountwise' )
					);

					$this->render_pro_row(
						'activation-code',
						__( 'Activation code (optional)', 'discountwise' ),
						array(
							'control'     => 'text',
							'placeholder' => __( 'e.g. SUMMER', 'discountwise' ),
						),
						__( 'Leave empty for an always-on rule. If set, the rule turns on only after the shopper opens a link like yourstore.com/?dw_code=CODE, or applies a coupon with the same code. Perfect for flash sales and email campaigns.', 'discountwise' )
					);

					$this->render_pro_row(
						'usage-limits',
						__( 'Usage limits (optional)', 'discountwise' ),
						array(
							'control' => 'limits',
						),
						__( '0 means unlimited. "Total uses" is the classic "first 100 customers" cap. "Uses per customer" limits repeat use by the same account. Counted when an order is placed.', 'discountwise' )
					);
					?>

					<tr>
						<th scope="row"><label for="dw_date_from"><?php esc_html_e( 'Schedule (optional)', 'discountwise' ); ?></label></th>
						<td>
							<label for="dw_date_from"><?php esc_html_e( 'From', 'discountwise' ); ?></label>
							<input type="datetime-local" id="dw_date_from" name="dw_date_from" value="<?php echo esc_attr( $date_from ); ?>">
							&nbsp;
							<label for="dw_date_to"><?php esc_html_e( 'Until', 'discountwise' ); ?></label>
							<input type="datetime-local" id="dw_date_to" name="dw_date_to" value="<?php echo esc_attr( $date_to ); ?>">
							<p class="description"><?php esc_html_e( 'Times use your site timezone. Leave empty for always active.', 'discountwise' ); ?></p>
						</td>
					</tr>

					<tr>
						<th scope="row"><label for="dw_priority"><?php esc_html_e( 'Priority', 'discountwise' ); ?></label></th>
						<td>
							<input type="number" id="dw_priority" name="dw_priority" class="small-text" step="1"
								value="<?php echo esc_attr( $priority ); ?>">
							<p class="description"><?php esc_html_e( 'Lower runs first. Easier: drag rows on the Rules screen.', 'discountwise' ); ?></p>
						</td>
					</tr>
				</table>

				<?php submit_button( $rule ? __( 'Update Rule', 'discountwise' ) : __( 'Create Rule', 'discountwise' ) ); ?>
			</form>
		</div>
		<?php
	}

	/**
	 * One of DiscountWise Pro's rule options, drawn where Pro has it: its label with the Pro
	 * badge, its control disabled and without a name (so the browser sends nothing for it and
	 * nothing is saved), and what it does in Pro.
	 *
	 * @param string $key         Short id for the row.
	 * @param string $label       Pro's label for the option.
	 * @param array  $control     {control: text|textarea|limits, placeholder}.
	 * @param string $description Pro's help text for the option.
	 */
	private function render_pro_row( $key, $label, $control, $description ) {
		$id = 'dw-pro-' . $key;
		?>
		<tr class="dw-pro-row">
			<th scope="row">
				<label for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $label ); ?></label>
				<?php echo wp_kses_post( DiscountWise_Plugin::pro_badge( 'rule-form-' . $key ) ); ?>
			</th>
			<td class="dw-pro-locked">
				<?php if ( 'textarea' === $control['control'] ) : ?>
					<textarea id="<?php echo esc_attr( $id ); ?>" class="dw-wide" rows="2" disabled
						placeholder="<?php echo esc_attr( $control['placeholder'] ); ?>"></textarea>
				<?php elseif ( 'limits' === $control['control'] ) : ?>
					<label for="<?php echo esc_attr( $id ); ?>"><?php esc_html_e( 'Total uses', 'discountwise' ); ?></label>
					<input type="number" id="<?php echo esc_attr( $id ); ?>" class="small-text" value="" placeholder="0" disabled>
					&nbsp;&nbsp;
					<label for="<?php echo esc_attr( $id ); ?>-per-customer"><?php esc_html_e( 'Uses per customer', 'discountwise' ); ?></label>
					<input type="number" id="<?php echo esc_attr( $id ); ?>-per-customer" class="small-text" value="" placeholder="0" disabled>
				<?php else : ?>
					<input type="text" id="<?php echo esc_attr( $id ); ?>" class="dw-wide" value="" disabled
						placeholder="<?php echo esc_attr( $control['placeholder'] ); ?>">
				<?php endif; ?>
				<p class="description"><?php echo esc_html( $description ); ?></p>
			</td>
		</tr>
		<?php
	}

	/**
	 * admin_post_discountwise_save_rule: sanitize early, save, queue notice, redirect.
	 */
	public function handle_save() {
		check_admin_referer( 'discountwise_save_rule' );

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to manage discount rules.', 'discountwise' ) );
		}

		$admin_ui = $this->plugin->core->admin_ui();

		$rule_id = isset( $_POST['dw_rule_id'] ) ? absint( $_POST['dw_rule_id'] ) : 0;
		$title   = isset( $_POST['dw_title'] ) ? sanitize_text_field( wp_unslash( $_POST['dw_title'] ) ) : '';
		if ( '' === $title ) {
			$title = __( 'Untitled rule', 'discountwise' );
		}

		$type  = isset( $_POST['dw_type'] ) ? sanitize_key( wp_unslash( $_POST['dw_type'] ) ) : 'percentage';
		$type  = in_array( $type, DiscountWise_Rules_Repository::TYPES, true ) ? $type : 'percentage';
		$scope = isset( $_POST['dw_scope'] ) ? sanitize_key( wp_unslash( $_POST['dw_scope'] ) ) : 'storewide';
		$scope = in_array( $scope, DiscountWise_Rules_Repository::SCOPES, true ) ? $scope : 'storewide';

		$amount = isset( $_POST['dw_amount'] ) ? (float) sanitize_text_field( wp_unslash( $_POST['dw_amount'] ) ) : 0.0;
		$amount = max( 0.0, $amount );
		if ( 'percentage' === $type ) {
			$amount = min( 100.0, $amount );
		}

		$product_ids  = isset( $_POST['dw_product_ids'] ) ? array_values( array_filter( array_map( 'absint', (array) wp_unslash( $_POST['dw_product_ids'] ) ) ) ) : array();
		$category_ids = isset( $_POST['dw_category_ids'] ) ? array_values( array_filter( array_map( 'absint', (array) wp_unslash( $_POST['dw_category_ids'] ) ) ) ) : array();

		// Roles: whitelist against real roles + the 'guest' pseudo-role.
		$valid_roles = array_merge( array( 'guest' ), array_keys( wp_roles()->roles ) );
		$rule_roles  = isset( $_POST['dw_roles'] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_POST['dw_roles'] ) ) : array();
		$rule_roles  = array_values( array_intersect( $rule_roles, $valid_roles ) );

		$date_from = $this->input_to_utc( isset( $_POST['dw_date_from'] ) ? sanitize_text_field( wp_unslash( $_POST['dw_date_from'] ) ) : '' );
		$date_to   = $this->input_to_utc( isset( $_POST['dw_date_to'] ) ? sanitize_text_field( wp_unslash( $_POST['dw_date_to'] ) ) : '' );

		if ( $date_from && $date_to && strtotime( $date_to . ' UTC' ) <= strtotime( $date_from . ' UTC' ) ) {
			$date_to = null;
			$admin_ui->notice( 'warning', __( 'The end date was before the start date, so it was removed.', 'discountwise' ) );
		}

		$config = array(
			'scope'        => $scope,
			'amount'       => $amount,
			'product_ids'  => $product_ids,
			'category_ids' => $category_ids,
			'roles'        => $rule_roles,
		);

		if ( 'quantity_tiers' === $type ) {
			$config['tier_type'] = $this->tier_type( isset( $_POST['dw_tier_type'] ) ? sanitize_key( wp_unslash( $_POST['dw_tier_type'] ) ) : '' );
			$config['tiers']     = $this->parse_tiers( $config['tier_type'] );
			if ( empty( $config['tiers'] ) ) {
				$admin_ui->notice( 'warning', __( 'No valid quantity tiers were entered, so this rule will not apply yet.', 'discountwise' ) );
			}
		}

		if ( 'cart_discount' === $type ) {
			$config['threshold']     = isset( $_POST['dw_threshold'] ) ? max( 0.0, (float) sanitize_text_field( wp_unslash( $_POST['dw_threshold'] ) ) ) : 0.0;
			$config['discount_type'] = ( isset( $_POST['dw_cart_discount_type'] ) && 'percentage' === sanitize_key( wp_unslash( $_POST['dw_cart_discount_type'] ) ) ) ? 'percentage' : 'fixed';
			$config['label']         = isset( $_POST['dw_cart_label'] ) ? sanitize_text_field( wp_unslash( $_POST['dw_cart_label'] ) ) : '';
			if ( 'percentage' === $config['discount_type'] ) {
				$config['amount'] = min( 100.0, $config['amount'] );
			}
		}

		if ( 'bogo' === $type ) {
			$config['buy_qty'] = isset( $_POST['dw_buy_qty'] ) ? max( 1, absint( $_POST['dw_buy_qty'] ) ) : 1;
			$config['get_qty'] = isset( $_POST['dw_get_qty'] ) ? max( 1, absint( $_POST['dw_get_qty'] ) ) : 1;
		}

		$data = array(
			'title'     => $title,
			'type'      => $type,
			'status'    => isset( $_POST['dw_enabled'] ) ? 'enabled' : 'disabled',
			'priority'  => isset( $_POST['dw_priority'] ) ? max( 0, (int) sanitize_text_field( wp_unslash( $_POST['dw_priority'] ) ) ) : 10,
			'config'    => $config,
			'date_from' => $date_from,
			'date_to'   => $date_to,
		);

		if ( $rule_id ) {
			$saved = $this->plugin->repository->update( $rule_id, $data );
		} else {
			$rule_id = $this->plugin->repository->insert( $data );
			$saved   = $rule_id > 0;
		}

		if ( ! $saved ) {
			$admin_ui->notice( 'error', __( 'The rule could not be saved. Please try again.', 'discountwise' ) );
		} else {
			/* translators: %s: rule title */
			$admin_ui->notice( 'success', sprintf( __( '"%s" saved.', 'discountwise' ), $title ) );

			$needs_amount = in_array( $type, array( 'percentage', 'fixed', 'fixed_price', 'cart_discount' ), true );
			if ( $needs_amount && $amount <= 0 ) {
				$admin_ui->notice( 'warning', __( 'The amount is zero, so this rule will not change any price yet.', 'discountwise' ) );
			}
			if ( 'cart_discount' !== $type && 'products' === $scope && empty( $product_ids ) ) {
				$admin_ui->notice( 'warning', __( 'This rule targets specific products but none are selected, so it will not apply yet.', 'discountwise' ) );
			}
			if ( 'cart_discount' !== $type && 'categories' === $scope && empty( $category_ids ) ) {
				$admin_ui->notice( 'warning', __( 'This rule targets categories but none are selected, so it will not apply yet.', 'discountwise' ) );
			}
		}

		wp_safe_redirect( admin_url( 'admin.php?page=discountwise' ) );
		exit;
	}

	/**
	 * @param mixed $value Stored or posted value.
	 * @return string What the numbers in the tiers are: 'percentage', 'fixed' (an amount off) or 'price' (the price itself).
	 */
	private function tier_type( $value ) {
		return in_array( $value, array( 'fixed', 'price' ), true ) ? $value : 'percentage';
	}

	/**
	 * Zip the dw_tier_* POST arrays into tier rows (validated again at
	 * compile time). A price is kept under "price", a discount under "amount".
	 *
	 * @param string $tier_type See tier_type().
	 * @return array[]
	 */
	private function parse_tiers( $tier_type ) {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- caller verified the nonce.
		$mins    = isset( $_POST['dw_tier_min'] ) ? array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['dw_tier_min'] ) ) : array();
		$maxes   = isset( $_POST['dw_tier_max'] ) ? array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['dw_tier_max'] ) ) : array();
		$amounts = isset( $_POST['dw_tier_amount'] ) ? array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['dw_tier_amount'] ) ) : array();
		// phpcs:enable

		$tiers = array();
		foreach ( $mins as $index => $min ) {
			$min    = absint( $min );
			$max    = isset( $maxes[ $index ] ) && '' !== trim( (string) $maxes[ $index ] ) ? absint( $maxes[ $index ] ) : null;
			$amount = isset( $amounts[ $index ] ) ? max( 0.0, (float) $amounts[ $index ] ) : 0.0;

			if ( $min < 1 || $amount <= 0 ) {
				continue;
			}

			$tiers[] = array(
				'min' => $min,
				'max' => $max,
				( 'price' === $tier_type ? 'price' : 'amount' ) => $amount,
			);
		}

		return $tiers;
	}

	/**
	 * Prefill values for a Simple-mode template. Returns the same shape the
	 * form already reads from a stored rule (title/type/config) plus a note
	 * line, so the rest of render() needs no special-casing.
	 *
	 * @param string $key Template key.
	 * @return array|null {title, type, config, note} or null for unknown keys.
	 */
	private function seed_from_template( $key ) {
		$wholesale = get_role( 'wholesale' ) ? array( 'wholesale' ) : array();

		$templates = array(
			'storewide_sale' => array(
				'title'  => __( 'Storewide sale', 'discountwise' ),
				'type'   => 'percentage',
				'note'   => __( 'Prefilled from the Storewide Sale template. Set your percentage and save.', 'discountwise' ),
				'config' => array(
					'scope'  => 'storewide',
					'amount' => 10,
				),
			),
			'bulk_discount'  => array(
				'title'  => __( 'Bulk discount', 'discountwise' ),
				'type'   => 'quantity_tiers',
				'note'   => __( 'Prefilled from the Bulk Discount template. Adjust the tiers (and target, if needed) and save.', 'discountwise' ),
				'config' => array(
					'scope'     => 'storewide',
					'tier_type' => 'percentage',
					'tiers'     => array(
						array(
							'min'    => 3,
							'max'    => 7,
							'amount' => 10,
						),
						array(
							'min'    => 8,
							'max'    => '',
							'amount' => 20,
						),
					),
				),
			),
			'wholesale_role' => array(
				'title'  => __( 'Wholesale pricing', 'discountwise' ),
				'type'   => 'percentage',
				'note'   => $wholesale
					? __( 'Prefilled from the Wholesale Role Price template for your "wholesale" role. Set the discount and save.', 'discountwise' )
					: __( 'Prefilled from the Wholesale Role Price template. Tip: create a customer role (e.g. Wholesale), then pick it under "Limit to roles".', 'discountwise' ),
				'config' => array(
					'scope'  => 'storewide',
					'amount' => 15,
					'roles'  => $wholesale,
				),
			),
			'category_sale'  => array(
				'title'  => __( 'Category sale', 'discountwise' ),
				'type'   => 'percentage',
				'note'   => __( 'Prefilled from the Category Sale template. Choose your categories and save.', 'discountwise' ),
				'config' => array(
					'scope'  => 'categories',
					'amount' => 15,
				),
			),
		);

		return isset( $templates[ $key ] ) ? $templates[ $key ] : null;
	}

	/**
	 * 'Y-m-d H:i:s' UTC -> 'Y-m-d\TH:i' site-local for datetime-local inputs.
	 *
	 * @param string $utc Stored UTC datetime.
	 * @return string
	 */
	private function utc_to_input( $utc ) {
		$local = get_date_from_gmt( $utc, 'Y-m-d H:i' );
		return str_replace( ' ', 'T', $local );
	}

	/**
	 * datetime-local value (site-local) -> stored UTC 'Y-m-d H:i:s' or null.
	 *
	 * @param string $raw Raw input value.
	 * @return string|null
	 */
	private function input_to_utc( $raw ) {
		$raw = sanitize_text_field( $raw );
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', $raw ) ) {
			return null;
		}

		$gmt = get_gmt_from_date( str_replace( 'T', ' ', $raw ) . ':00' );
		return $gmt ? $gmt : null;
	}
}
