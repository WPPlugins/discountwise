<?php
/**
 * Display layer: strikeout pricing, sale badge, "You saved" totals row,
 * classic-cart line prices, and the quantity discount table.
 *
 * Everything renders from DiscountWise_Pricing::result_for() — the SAME per-request
 * memo the price filters use. The display layer never triggers a second
 * rule evaluation (performance budget rule 3).
 *
 * Block cart/checkout: per-line strikeout + per-line "save" amounts render
 * natively in blocks because the Store API reads regular_price (unfiltered)
 * vs price (filtered); our cart_discount fees and the BOGO free line's
 * "Promotion" item data render natively too. The classic-cart hooks below
 * bring the classic UI up to the same information level.
 *
 * @package DiscountWise
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DiscountWise_Display {

	/** @var DiscountWise_Plugin */
	private $plugin;

	public function __construct( DiscountWise_Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	/**
	 * Hook the display points. Internal guards keep wp-admin untouched.
	 */
	public function register() {
		add_filter( 'woocommerce_get_price_html', array( $this, 'filter_price_html' ), 99, 2 );
		add_filter( 'woocommerce_sale_flash', array( $this, 'filter_sale_flash' ), 99, 3 );
		add_filter( 'woocommerce_cart_item_price', array( $this, 'filter_cart_item_price' ), 99, 2 );

		add_action( 'woocommerce_single_product_summary', array( $this, 'render_quantity_table' ), 25 );

		add_action( 'woocommerce_cart_totals_before_order_total', array( $this, 'render_you_saved_row' ) );
		add_action( 'woocommerce_review_order_before_order_total', array( $this, 'render_you_saved_row' ) );

		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_frontend_assets' ) );
	}

	/**
	 * Enqueue the product-page stylesheet (currently the quantity table).
	 * Loaded only on single product pages when the table can appear, so it
	 * never touches shop, cart, or checkout.
	 */
	public function enqueue_frontend_assets() {
		if ( $this->should_skip() || ! function_exists( 'is_product' ) || ! is_product() ) {
			return;
		}
		if ( 'yes' !== $this->setting( 'qty_table_enabled', 'yes' ) ) {
			return;
		}

		wp_enqueue_style(
			'discountwise-frontend',
			DISCOUNTWISE_PLUGIN_URL . 'public/assets/frontend.css',
			array(),
			DISCOUNTWISE_VERSION
		);
	}

	/**
	 * With strikeout DISABLED, rule-discounted products show only the final
	 * price (suppressing the native <del>/<ins> our sale-price filter would
	 * otherwise produce). With strikeout enabled (default), WooCommerce's
	 * native sale rendering is already correct — leave it alone.
	 *
	 * @param string     $price_html Price HTML from WooCommerce.
	 * @param WC_Product $product    Product object.
	 * @return string
	 */
	public function filter_price_html( $price_html, $product ) {
		if ( $this->should_skip() || 'yes' === $this->setting( 'strikeout_enabled', 'yes' ) ) {
			return $price_html;
		}

		if ( ! $product->is_type( 'simple' ) && ! $product->is_type( 'variation' ) ) {
			return $price_html; // Variable parents keep their native range.
		}

		$result = $this->plugin->pricing->result_for( $product );
		if ( ! $result || empty( $result['applied'] ) || $result['price'] >= $result['base'] ) {
			return $price_html;
		}

		return wc_price( wc_get_price_to_display( $product ) ) . $product->get_price_suffix();
	}

	/**
	 * Sale badge modes: 'default' (native badge), 'percent' (badge shows
	 * -X%), 'off' (no badge for rule discounts; native sales keep theirs).
	 *
	 * @param string     $html    Badge HTML.
	 * @param WP_Post    $post    Product post.
	 * @param WC_Product $product Product object.
	 * @return string
	 */
	public function filter_sale_flash( $html, $post, $product ) {
		$mode = $this->setting( 'sale_badge', 'default' );

		if ( $this->should_skip() || 'default' === $mode ) {
			return $html;
		}

		$result = $this->plugin->pricing->result_for( $product );
		$by_rule = $result && ! empty( $result['applied'] ) && $result['price'] < $result['base'];

		if ( ! $by_rule ) {
			return $html;
		}

		if ( 'off' === $mode ) {
			// Hide only when the badge exists purely because of our rules.
			return $this->plugin->pricing->native_sale_active( $product ) ? $html : '';
		}

		// 'percent' mode.
		$pct = (int) round( ( ( $result['base'] - $result['price'] ) / $result['base'] ) * 100 );
		if ( $pct < 1 ) {
			return $html;
		}

		/* translators: %d: percentage saved */
		return '<span class="onsale dw-onsale">' . esc_html( sprintf( __( '-%d%%', 'discountwise' ), $pct ) ) . '</span>';
	}

	/**
	 * Classic cart line price: strikeout the base price next to the
	 * discounted one (blocks already do this natively), and label BOGO
	 * free lines "Free".
	 *
	 * @param string $price_html Line price HTML.
	 * @param array  $cart_item  Cart item.
	 * @return string
	 */
	public function filter_cart_item_price( $price_html, $cart_item ) {
		if ( $this->should_skip() ) {
			return $price_html;
		}
		if ( empty( $cart_item['data'] ) || ! $cart_item['data'] instanceof WC_Product ) {
			return $price_html;
		}

		$product = $cart_item['data'];
		$result  = $this->plugin->pricing->result_for_line( $cart_item );
		if ( ! $result ) {
			return $price_html;
		}

		$strikeout = 'yes' === $this->setting( 'strikeout_enabled', 'yes' );

		// The "Free" label on a BOGO line is NOT a strikeout — it explains why
		// the line costs nothing, so it shows regardless of the strikeout
		// toggle (the crossed-out would-pay price is the strikeout part).
		if ( isset( $cart_item[ DiscountWise_Cart::FLAG ] ) ) {
			$free = '<span class="dw-free">' . esc_html__( 'Free', 'discountwise' ) . '</span>';
			if ( $strikeout ) {
				return '<del>' . wc_price( wc_get_price_to_display( $product, array( 'price' => $result['price'] ) ) ) . '</del> ' . $free;
			}
			return $free;
		}

		if ( ! $strikeout || empty( $result['applied'] ) || $result['price'] >= $result['base'] ) {
			return $price_html;
		}

		return '<del>' . wc_price( wc_get_price_to_display( $product, array( 'price' => $result['base'] ) ) ) . '</del> ' . $price_html;
	}

	/**
	 * "You saved" row on classic cart + checkout totals: line savings, the
	 * value of BOGO free items, and our cart-discount fees, summed.
	 */
	public function render_you_saved_row() {
		if ( $this->should_skip() || 'yes' !== $this->setting( 'you_saved_enabled', 'yes' ) ) {
			return;
		}

		$savings = $this->cart_savings();
		if ( $savings <= 0 ) {
			return;
		}

		printf(
			'<tr class="dw-you-saved"><th>%s</th><td data-title="%s">-%s</td></tr>',
			esc_html__( 'You saved', 'discountwise' ),
			esc_attr__( 'You saved', 'discountwise' ),
			wp_kses_post( wc_price( $savings ) )
		);
	}

	/**
	 * Total savings in the current cart, from the memoized results.
	 *
	 * @return float
	 */
	public function cart_savings() {
		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			return 0.0;
		}

		$savings = 0.0;

		foreach ( WC()->cart->get_cart() as $item ) {
			if ( empty( $item['data'] ) || ! $item['data'] instanceof WC_Product ) {
				continue;
			}

			$quantity = (int) $item['quantity'];
			$result   = $this->plugin->pricing->result_for_line( $item );
			if ( ! $result ) {
				continue;
			}

			if ( isset( $item[ DiscountWise_Cart::FLAG ] ) ) {
				// Free item: the customer saved what they would have paid.
				$savings += $result['price'] * $quantity;
				continue;
			}

			if ( ! empty( $result['applied'] ) && $result['price'] < $result['base'] ) {
				$savings += ( $result['base'] - $result['price'] ) * $quantity;
			}
		}

		$savings += $this->plugin->cart->discount_fee_total();

		return $savings;
	}

	/**
	 * The quantity discount table on the product page. Renders only when a
	 * quantity_tiers rule targets the product (Phase 3 DoD), only for
	 * simple products in v1. Template overridable at
	 * {theme}/discountwise/quantity-table.php.
	 */
	public function render_quantity_table() {
		global $product;

		if ( $this->should_skip() || 'yes' !== $this->setting( 'qty_table_enabled', 'yes' ) ) {
			return;
		}
		if ( ! $product instanceof WC_Product || ! $product->is_type( 'simple' ) ) {
			return;
		}

		/**
		 * Whether a calculator (PriceWise) works this product's price out, so
		 * the table shows what comes off each item rather than a unit price
		 * the customer never pays.
		 *
		 * @param bool       $calculated Default false.
		 * @param WC_Product $product    The product.
		 */
		$calculated = (bool) apply_filters( 'discountwise_price_is_calculated', false, $product );

		$rule = $this->matching_tier_rule( $product, $calculated );
		if ( null === $rule ) {
			return;
		}

		if ( $calculated ) {
			$rows = array();
			foreach ( $rule['tiers'] as $tier ) {
				$rows[] = array(
					'range'      => null === $tier['max']
						/* translators: %d: minimum quantity */
						? sprintf( __( '%d+', 'discountwise' ), $tier['min'] )
						/* translators: 1: minimum quantity, 2: maximum quantity */
						: sprintf( __( '%1$d-%2$d', 'discountwise' ), $tier['min'], $tier['max'] ),
					'price_html' => 'percentage' === $rule['tier_type']
						/* translators: %s: percentage taken off each item */
						? esc_html( sprintf( __( '%s%% off', 'discountwise' ), wc_format_localized_decimal( $tier['amount'] ) ) )
						/* translators: %s: amount taken off each item */
						: sprintf( esc_html__( '%s off', 'discountwise' ), wc_price( $tier['amount'] ) ),
					'save_html'  => '',
				);
			}
			wc_get_template(
				'quantity-table.php',
				array(
					'rows'          => $rows,
					'product'       => $product,
					'rule'          => $rule,
					'price_heading' => __( 'Off each item', 'discountwise' ),
				),
				'discountwise/',
				DISCOUNTWISE_PLUGIN_DIR . 'templates/'
			);
			return;
		}

		$single = $this->plugin->pricing->result_for( $product, 1 );
		if ( ! $single ) {
			return;
		}
		$single_price = $single['price'];

		$rows = array();
		foreach ( $rule['tiers'] as $tier ) {
			$result = $this->plugin->pricing->result_for( $product, $tier['min'] );
			if ( ! $result ) {
				continue;
			}

			$save_pct = $single_price > 0
				? (int) round( ( 1 - $result['price'] / $single_price ) * 100 )
				: 0;

			$rows[] = array(
				'range'      => null === $tier['max']
					/* translators: %d: minimum quantity */
					? sprintf( __( '%d+', 'discountwise' ), $tier['min'] )
					/* translators: 1: minimum quantity, 2: maximum quantity */
					: sprintf( __( '%1$d-%2$d', 'discountwise' ), $tier['min'], $tier['max'] ),
				'price_html' => wc_price( wc_get_price_to_display( $product, array( 'price' => $result['price'] ) ) ),
				'save_html'  => $save_pct > 0
					/* translators: %d: percentage saved */
					? esc_html( sprintf( __( 'Save %d%%', 'discountwise' ), $save_pct ) )
					: '',
			);
		}

		if ( empty( $rows ) ) {
			return;
		}

		wc_get_template(
			'quantity-table.php',
			array(
				'rows'    => $rows,
				'product' => $product,
				'rule'    => $rule,
			),
			'discountwise/',
			DISCOUNTWISE_PLUGIN_DIR . 'templates/'
		);
	}

	/**
	 * First quantity_tiers rule (by priority) that targets this product —
	 * matched with the SHARED matcher, using each rule's lowest tier as the
	 * quantity so the tier condition itself passes.
	 *
	 * @param WC_Product $product    Product object.
	 * @param bool       $calculated Whether a calculator works its price out: set prices per quantity do not count then.
	 * @return array|null Compiled rule.
	 */
	private function matching_tier_rule( $product, $calculated = false ) {
		$blob = $this->plugin->repository->compiled_ruleset();

		foreach ( $blob['rules'] as $rule ) {
			if ( 'quantity_tiers' !== $rule['type'] || empty( $rule['tiers'] ) ) {
				continue;
			}
			if ( $calculated && DiscountWise_Rule_Engine::sets_price( $rule ) ) {
				continue;
			}

			$context = $this->plugin->pricing->context_for( $product, $rule['tiers'][0]['min'] );
			if ( null === $context ) {
				return null;
			}

			$reason = '';
			if ( DiscountWise_Rule_Engine::context_matches( $rule, $context, $reason ) ) {
				return $rule;
			}
		}

		return null;
	}

	/**
	 * @param string $key     Display setting id.
	 * @param mixed  $default Fallback.
	 * @return mixed
	 */
	private function setting( $key, $default ) {
		return $this->plugin->get_setting( $key, $default );
	}

	/** @return bool Mirror of the pricing-context guard. */
	private function should_skip() {
		return is_admin() && ! wp_doing_ajax();
	}
}
