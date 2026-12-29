<?php
/**
 * "Why this price?" rule tester.
 *
 * Pick a product, a role and a quantity; the tester runs the SAME engine
 * the storefront uses (via DiscountWise_Rule_Engine::explain()) against a context it
 * builds for the chosen role — without needing to log in as that role — and
 * reports every rule, matched or not, with a plain-language reason and the
 * final price math step by step.
 *
 * The engine returns raw reason CODES; this admin-side view translates them
 * (so the engine itself stays free of WordPress i18n calls). It also
 * cross-references the applied set against the matched set, so a rule that
 * matched but was skipped by the stacking mode is explained as such — which
 * is exactly the "deliberately conflicting pair" case from the build plan.
 *
 * @package DiscountWise
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DiscountWise_Admin_Tester {

	/** @var DiscountWise_Plugin */
	private $plugin;

	public function __construct( DiscountWise_Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	/**
	 * Render the tester screen (form + results when a product is chosen).
	 */
	public function render() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only diagnostic, capability-gated, changes nothing.
		$product_id = isset( $_GET['dw_test_product'] ) ? absint( $_GET['dw_test_product'] ) : 0;
		$role       = isset( $_GET['dw_test_role'] ) ? sanitize_key( wp_unslash( $_GET['dw_test_role'] ) ) : 'guest';
		$quantity   = isset( $_GET['dw_test_qty'] ) ? max( 1, absint( $_GET['dw_test_qty'] ) ) : 1;
		// phpcs:enable

		$roles = array( 'guest' => __( 'Guest (not logged in)', 'discountwise' ) );
		foreach ( wp_roles()->get_names() as $role_key => $role_name ) {
			$roles[ $role_key ] = translate_user_role( $role_name );
		}
		if ( ! isset( $roles[ $role ] ) ) {
			$role = 'guest';
		}

		$product = $product_id ? wc_get_product( $product_id ) : null;
		?>
		<div class="wrap dw-tester-wrap">
			<h1><?php esc_html_e( 'Why this price?', 'discountwise' ); ?></h1>
			<p class="dw-tester-intro">
				<?php esc_html_e( 'Check exactly which discount rules apply to a product, for any customer role and quantity, and see the final price worked out step by step.', 'discountwise' ); ?>
			</p>

			<form method="get" class="dw-tester-form">
				<input type="hidden" name="page" value="discountwise-why">

				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="dw_test_product"><?php esc_html_e( 'Product', 'discountwise' ); ?></label></th>
						<td>
							<select id="dw_test_product" name="dw_test_product" class="wc-product-search" style="min-width:320px"
								data-placeholder="<?php esc_attr_e( 'Search for a product…', 'discountwise' ); ?>"
								data-action="woocommerce_json_search_products">
								<?php if ( $product ) : ?>
									<option value="<?php echo esc_attr( $product_id ); ?>" selected="selected">
										<?php echo esc_html( $product->get_formatted_name() ); ?>
									</option>
								<?php endif; ?>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="dw_test_role"><?php esc_html_e( 'Customer role', 'discountwise' ); ?></label></th>
						<td>
							<select id="dw_test_role" name="dw_test_role">
								<?php foreach ( $roles as $role_key => $role_label ) : ?>
									<option value="<?php echo esc_attr( $role_key ); ?>" <?php selected( $role_key, $role ); ?>>
										<?php echo esc_html( $role_label ); ?>
									</option>
								<?php endforeach; ?>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="dw_test_qty"><?php esc_html_e( 'Quantity', 'discountwise' ); ?></label></th>
						<td>
							<input type="number" id="dw_test_qty" name="dw_test_qty" min="1" step="1" class="small-text" value="<?php echo esc_attr( $quantity ); ?>">
							<p class="description"><?php esc_html_e( 'Quantity matters for bulk tiers and BOGO.', 'discountwise' ); ?></p>
						</td>
					</tr>
				</table>

				<?php submit_button( __( 'Explain the price', 'discountwise' ), 'primary', '', false ); ?>
			</form>

			<?php
			if ( $product ) {
				$this->render_results( $product, $role, $quantity, $roles[ $role ] );
			}
			?>
		</div>
		<?php
	}

	/**
	 * Evaluate a product for a specific role + quantity and report it all.
	 * Public so the test harness can assert on the structured result.
	 *
	 * @param WC_Product $product  Product object.
	 * @param string     $role     Role key (or 'guest').
	 * @param int        $quantity Quantity to evaluate at.
	 * @return array|null {
	 *     @type array  $context Engine context used.
	 *     @type array  $report  DiscountWise_Rule_Engine::explain() output.
	 *     @type string $mode    Stacking mode.
	 *     @type array  $cart    Per cart_discount rule: {rule, matched, reason}.
	 *     @type array  $bogo    Per bogo rule: {rule, matched, reason}.
	 * }  Null when the product has no usable price.
	 */
	public function analyze( $product, $role, $quantity ) {
		$context = $this->plugin->pricing->context_for( $product, $quantity );
		if ( null === $context ) {
			return null;
		}

		// Evaluate as the CHOSEN role, not the logged-in admin.
		$context['roles'] = array( $role );

		$blob   = $this->plugin->repository->compiled_ruleset();
		$engine = new DiscountWise_Rule_Engine( $blob['rules'], $blob['mode'] );
		$report = $engine->explain( $context );

		$cart = array();
		foreach ( $blob['cart_rules'] as $rule ) {
			$reason = '';
			$match  = DiscountWise_Rule_Engine::context_matches( $rule, $context, $reason );
			$cart[] = array(
				'rule'    => $rule,
				'matched' => $match,
				'reason'  => $match ? 'matched' : $reason,
			);
		}

		$bogo = array();
		foreach ( $blob['bogo_rules'] as $rule ) {
			$reason = '';
			$match  = DiscountWise_Rule_Engine::context_matches( $rule, $context, $reason );
			$bogo[] = array(
				'rule'    => $rule,
				'matched' => $match,
				'reason'  => $match ? 'matched' : $reason,
			);
		}

		return array(
			'context' => $context,
			'report'  => $report,
			'mode'    => $blob['mode'],
			'cart'    => $cart,
			'bogo'    => $bogo,
		);
	}

	/**
	 * Render the analysis for a product.
	 *
	 * @param WC_Product $product    Product object.
	 * @param string     $role       Role key.
	 * @param int        $quantity   Quantity.
	 * @param string     $role_label Human role name.
	 */
	private function render_results( $product, $role, $quantity, $role_label ) {
		$analysis = $this->analyze( $product, $role, $quantity );

		if ( null === $analysis ) {
			echo '<div class="notice notice-warning inline dw-tester-result"><p>'
				. esc_html__( 'This product has no price for the rules to act on.', 'discountwise' )
				. '</p></div>';
			return;
		}

		$result      = $analysis['report']['result'];
		$applied_ids = wp_list_pluck( $result['applied'], 'id' );

		$mode_labels = array(
			'apply_all'     => __( 'all matching rules are stacked, in priority order', 'discountwise' ),
			'apply_first'   => __( 'only the first matching rule applies', 'discountwise' ),
			'apply_biggest' => __( 'only the single biggest discount applies', 'discountwise' ),
		);
		$mode_label = isset( $mode_labels[ $analysis['mode'] ] ) ? $mode_labels[ $analysis['mode'] ] : $analysis['mode'];

		$has_discount = ! empty( $result['applied'] ) && $result['price'] < $result['base'];
		$is_raise     = ! empty( $result['applied'] ) && $result['price'] > $result['base'];
		?>
		<div class="dw-tester-result">
			<div class="dw-tester-summary <?php echo $has_discount ? 'has-discount' : ''; ?>">
				<div class="dw-tester-final">
					<span class="dw-tester-final-label"><?php esc_html_e( 'Final price', 'discountwise' ); ?></span>
					<span class="dw-tester-final-value">
						<?php if ( $has_discount || $is_raise ) : ?>
							<del><?php echo wp_kses_post( wc_price( $result['base'] ) ); ?></del>
						<?php endif; ?>
						<strong><?php echo wp_kses_post( wc_price( $result['price'] ) ); ?></strong>
					</span>
				</div>
				<p class="dw-tester-context">
					<?php
					echo esc_html(
						sprintf(
							/* translators: 1: product name, 2: role name, 3: quantity */
							__( 'For %1$s, as %2$s, buying %3$d.', 'discountwise' ),
							$product->get_name(),
							$role_label,
							$quantity
						)
					);
					?>
					<br>
					<?php
					echo esc_html(
						sprintf(
							/* translators: %s: stacking mode description */
							__( 'Stacking mode: %s.', 'discountwise' ),
							$mode_label
						)
					);
					?>
				</p>
			</div>

			<?php $this->render_math( $result ); ?>

			<h2><?php esc_html_e( 'Price rules', 'discountwise' ); ?></h2>
			<?php if ( empty( $analysis['report']['rules'] ) ) : ?>
				<p><?php esc_html_e( 'No price rules exist yet.', 'discountwise' ); ?></p>
			<?php else : ?>
				<table class="widefat striped dw-tester-table">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Priority', 'discountwise' ); ?></th>
							<th><?php esc_html_e( 'Rule', 'discountwise' ); ?></th>
							<th><?php esc_html_e( 'Type', 'discountwise' ); ?></th>
							<th><?php esc_html_e( 'Result', 'discountwise' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php
						foreach ( $analysis['report']['rules'] as $row ) {
							if ( ! $row['matched'] ) {
								$state = 'not_matched';
							} elseif ( in_array( $row['id'], $applied_ids, true ) ) {
								$state = 'applied';
							} else {
								$state = 'skipped';
							}
							$this->render_rule_row( $row, $state, $mode_label );
						}
						?>
					</tbody>
				</table>
			<?php endif; ?>

			<?php if ( ! empty( $analysis['cart'] ) || ! empty( $analysis['bogo'] ) ) : ?>
				<h2><?php esc_html_e( 'Cart-level rules', 'discountwise' ); ?></h2>
				<p class="description"><?php esc_html_e( 'These act on the whole cart at checkout, not on this product’s shelf price.', 'discountwise' ); ?></p>
				<table class="widefat striped dw-tester-table">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Rule', 'discountwise' ); ?></th>
							<th><?php esc_html_e( 'Type', 'discountwise' ); ?></th>
							<th><?php esc_html_e( 'Effect', 'discountwise' ); ?></th>
							<th><?php esc_html_e( 'Result', 'discountwise' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php
						foreach ( $analysis['cart'] as $entry ) {
							$this->render_cart_row( $entry );
						}
						foreach ( $analysis['bogo'] as $entry ) {
							$this->render_bogo_row( $entry );
						}
						?>
					</tbody>
				</table>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * The step-by-step math: base, each applied delta, final.
	 *
	 * @param array $result Engine evaluate() result.
	 */
	private function render_math( $result ) {
		?>
		<h2><?php esc_html_e( 'How we got there', 'discountwise' ); ?></h2>
		<ol class="dw-tester-math">
			<li>
				<span class="dw-math-label"><?php esc_html_e( 'Base price', 'discountwise' ); ?></span>
				<span class="dw-math-value"><?php echo wp_kses_post( wc_price( $result['base'] ) ); ?></span>
			</li>
			<?php
			$running = $result['base'];
			foreach ( $result['applied'] as $applied ) {
				$running -= $applied['off'];
				$is_cut   = $applied['off'] >= 0;
				?>
				<li>
					<span class="dw-math-label">
						<?php echo esc_html( $applied['title'] ); ?>
						<em>(<?php echo esc_html( $this->type_label( $applied['type'] ) ); ?>)</em>
					</span>
					<span class="dw-math-value">
						<?php echo $is_cut ? '&minus;' : '&plus;'; ?><?php echo wp_kses_post( wc_price( abs( $applied['off'] ) ) ); ?>
						<span class="dw-math-running">&rarr; <?php echo wp_kses_post( wc_price( $running ) ); ?></span>
					</span>
				</li>
				<?php
			}

			if ( empty( $result['applied'] ) ) {
				echo '<li class="dw-math-none"><span class="dw-math-label">' . esc_html__( 'No rules changed the price.', 'discountwise' ) . '</span></li>';
			}
			?>
			<li class="dw-math-final">
				<span class="dw-math-label"><?php esc_html_e( 'Final price', 'discountwise' ); ?></span>
				<span class="dw-math-value"><strong><?php echo wp_kses_post( wc_price( $result['price'] ) ); ?></strong></span>
			</li>
		</ol>
		<?php
	}

	/**
	 * One price-rule row.
	 *
	 * @param array  $row        Report row {id, title, type, priority, matched, reason}.
	 * @param string $state      'applied' | 'skipped' | 'not_matched'.
	 * @param string $mode_label Stacking-mode description (for skipped rules).
	 */
	private function render_rule_row( $row, $state, $mode_label ) {
		if ( 'applied' === $state ) {
			$pill   = 'applied';
			$label  = __( 'Applied', 'discountwise' );
			$detail = '';
		} elseif ( 'skipped' === $state ) {
			$pill   = 'skipped';
			$label  = __( 'Matched, not applied', 'discountwise' );
			/* translators: %s: stacking mode description */
			$detail = sprintf( __( 'Skipped because %s.', 'discountwise' ), $mode_label );
		} else {
			$pill   = 'no';
			$label  = __( 'Did not match', 'discountwise' );
			$detail = $this->reason_label( $row['reason'] );
		}
		?>
		<tr>
			<td><?php echo esc_html( $row['priority'] ); ?></td>
			<td><strong><?php echo esc_html( $row['title'] ); ?></strong></td>
			<td><?php echo esc_html( $this->type_label( $row['type'] ) ); ?></td>
			<td>
				<span class="dw-pill dw-pill-<?php echo esc_attr( $pill ); ?>"><?php echo esc_html( $label ); ?></span>
				<?php if ( '' !== $detail ) : ?>
					<span class="dw-pill-detail"><?php echo esc_html( $detail ); ?></span>
				<?php endif; ?>
			</td>
		</tr>
		<?php
	}

	/**
	 * One cart_discount row.
	 *
	 * @param array $entry {rule, matched, reason}.
	 */
	private function render_cart_row( $entry ) {
		$rule   = $entry['rule'];
		$amount = 'percentage' === $rule['discount_type']
			? $rule['amount'] . '%'
			: wp_strip_all_tags( wc_price( $rule['amount'] ) );
		$effect = sprintf(
			/* translators: 1: cart subtotal threshold, 2: discount value */
			__( 'When subtotal ≥ %1$s: %2$s off', 'discountwise' ),
			wp_strip_all_tags( wc_price( $rule['threshold'] ) ),
			$amount
		);
		$this->render_simple_row( $rule['title'], __( 'Cart discount', 'discountwise' ), $effect, $entry );
	}

	/**
	 * One bogo row.
	 *
	 * @param array $entry {rule, matched, reason}.
	 */
	private function render_bogo_row( $entry ) {
		$rule   = $entry['rule'];
		$effect = sprintf(
			/* translators: 1: buy quantity, 2: free quantity */
			__( 'Buy %1$d, get %2$d free', 'discountwise' ),
			$rule['buy_qty'],
			$rule['get_qty']
		);
		$this->render_simple_row( $rule['title'], __( 'BOGO', 'discountwise' ), $effect, $entry );
	}

	/**
	 * Shared cart/bogo row markup.
	 *
	 * @param string $title  Rule title.
	 * @param string $type   Type label.
	 * @param string $effect Effect description.
	 * @param array  $entry  {matched, reason}.
	 */
	private function render_simple_row( $title, $type, $effect, $entry ) {
		if ( $entry['matched'] ) {
			$pill   = 'applied';
			$label  = __( 'Conditions met', 'discountwise' );
			$detail = '';
		} else {
			$pill   = 'no';
			$label  = __( 'Did not match', 'discountwise' );
			$detail = $this->reason_label( $entry['reason'] );
		}
		?>
		<tr>
			<td><strong><?php echo esc_html( $title ); ?></strong></td>
			<td><?php echo esc_html( $type ); ?></td>
			<td><?php echo esc_html( $effect ); ?></td>
			<td>
				<span class="dw-pill dw-pill-<?php echo esc_attr( $pill ); ?>"><?php echo esc_html( $label ); ?></span>
				<?php if ( '' !== $detail ) : ?>
					<span class="dw-pill-detail"><?php echo esc_html( $detail ); ?></span>
				<?php endif; ?>
			</td>
		</tr>
		<?php
	}

	/**
	 * Translate an engine reason code for humans.
	 *
	 * @param string $reason Reason code from the engine.
	 * @return string
	 */
	private function reason_label( $reason ) {
		$map = array(
			'matched'               => __( 'Matched', 'discountwise' ),
			'not_started'           => __( 'Its schedule has not started yet', 'discountwise' ),
			'expired'               => __( 'Its schedule has ended', 'discountwise' ),
			'product_not_targeted'  => __( 'This product is not in the rule’s product list', 'discountwise' ),
			'category_not_targeted' => __( 'This product is not in the rule’s categories', 'discountwise' ),
			'role_not_matched'      => __( 'The chosen role is not in the rule’s roles', 'discountwise' ),
			'quantity_below_tiers'  => __( 'The quantity is below the lowest tier', 'discountwise' ),
		);
		return isset( $map[ $reason ] ) ? $map[ $reason ] : $reason;
	}

	/**
	 * Human label for a rule type. Also used by the Reports screen.
	 *
	 * @param string $type Rule type.
	 * @return string
	 */
	public static function type_label( $type ) {
		$map = array(
			'percentage'     => __( 'Percentage off', 'discountwise' ),
			'fixed'          => __( 'Fixed amount off', 'discountwise' ),
			'fixed_price'    => __( 'Set exact price', 'discountwise' ),
			'quantity_tiers' => __( 'Quantity tiers', 'discountwise' ),
			'cart_discount'  => __( 'Cart discount', 'discountwise' ),
			'bogo'           => __( 'BOGO', 'discountwise' ),
		);
		return isset( $map[ $type ] ) ? $map[ $type ] : $type;
	}
}
