<?php
/**
 * WooCommerce glue for the rule engine.
 *
 * Performance budget (hard rules from the build plan):
 *  - The compiled ruleset is loaded ONCE per request (object cache /
 *    transient backed) — never per product.
 *  - Every product is evaluated at most once per request per
 *    (product, quantity, user) and every price filter answers from that
 *    memo.
 *  - Zero additional DB queries inside shop/category loops: category terms
 *    come from the object cache, which WP_Query primes for the loop.
 *  - No evaluation on init or unrelated pages — work happens only when a
 *    price filter or cart calculation actually fires.
 *
 * Base price = the product's own regular/sale props with an explicit
 * sale-window check (see base_price()), NOT get_price('edit'). Our cart
 * set_price() mutates the 'price' prop, so reading it back would compound
 * discounts when a line is re-evaluated at a new quantity; reading the
 * regular/sale props keeps re-evaluation idempotent.
 *
 * Quantity context: price filters evaluate at quantity 1 (a quantity tier
 * starting at 1 shows everywhere); cart lines evaluate at their line
 * quantity — that is where tier thresholds kick in.
 *
 * PriceWise (made-to-measure prices): percentage, amount and quantity-tier
 * rules come off the finished calculated price, at the line quantity, and a
 * set-price rule sets the product price the calculator starts from. See
 * calculator_base_price() and calculated_result().
 *
 * @package DiscountWise
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DiscountWise_Pricing {

	/** @var DiscountWise_Rules_Repository */
	private $repository;

	/** @var DiscountWise_Rule_Engine|null Built lazily on the first price filter. */
	private $engine = null;

	/** @var DiscountWise_Rule_Engine[] Engines over part of the rules, for PriceWise prices: 'set' and 'line'. */
	private $part_engines = array();

	/** @var array<string, array|false> Memo: "{product}:{qty}:{user}" => engine result (false = not priceable). */
	private $memo = array();

	/**
	 * Cart line product objects whose price was set explicitly (quantity
	 * tiers, BOGO zeroing). get_price() applies our filter AFTER reading
	 * the prop, so without this lock the quantity-1 filter result would
	 * clobber the quantity-aware set_price() value.
	 *
	 * @var SplObjectStorage
	 */
	private $cart_locked;

	/** @var int One "now" for the whole request, so schedule checks are consistent. */
	private $now;

	public function __construct( DiscountWise_Rules_Repository $repository ) {
		$this->repository  = $repository;
		$this->now         = time();
		$this->cart_locked = new SplObjectStorage();
	}

	/**
	 * Hook the price pipeline. Called once from the plugin container.
	 */
	public function register() {
		add_filter( 'woocommerce_product_get_price', array( $this, 'filter_price' ), 99, 2 );
		add_filter( 'woocommerce_product_get_sale_price', array( $this, 'filter_sale_price' ), 99, 2 );
		add_filter( 'woocommerce_product_variation_get_price', array( $this, 'filter_price' ), 99, 2 );
		add_filter( 'woocommerce_product_variation_get_sale_price', array( $this, 'filter_sale_price' ), 99, 2 );

		// Variable products read children prices through this second filter
		// family (cached by WooCommerce in a transient keyed by the hash).
		add_filter( 'woocommerce_variation_prices_price', array( $this, 'filter_price' ), 99, 2 );
		add_filter( 'woocommerce_variation_prices_sale_price', array( $this, 'filter_sale_price' ), 99, 2 );
		add_filter( 'woocommerce_get_variation_prices_hash', array( $this, 'variation_prices_hash' ), 99 );

		// Cart math: quantity-aware evaluation per line (tiers live here).
		add_action( 'woocommerce_before_calculate_totals', array( $this, 'adjust_cart_prices' ), 50 );

		// PriceWise: discounts on calculated (made-to-measure) prices.
		add_filter( 'pwcp_base_price', array( $this, 'calculator_base_price' ), 10, 2 );
		add_filter( 'pwcp_price_after_discounts', array( $this, 'calculated_price_after_discounts' ), 10, 3 );

		// Any rules/settings write invalidates the per-request memo too.
		add_action( 'discountwise_rules_changed', array( $this, 'reset_runtime_cache' ) );
	}

	/**
	 * woocommerce_product_get_price / variation price filters.
	 *
	 * @param mixed      $price   Incoming price.
	 * @param WC_Product $product Product object.
	 * @return mixed
	 */
	public function filter_price( $price, $product ) {
		if ( $this->should_skip() || $this->is_locked( $product ) ) {
			return $price;
		}

		$result = $this->result_for( $product );
		if ( $result && ! empty( $result['applied'] ) ) {
			return $result['price'];
		}
		return $price;
	}

	/**
	 * Sale-price filters: when a rule LOWERED the price, the discounted
	 * price IS the sale price, which keeps is_on_sale(), price HTML and
	 * "you saved" math consistent with what the cart will charge.
	 * (A fixed_price rule may raise the price — that is not a "sale".)
	 *
	 * @param mixed      $price   Incoming sale price (may be '').
	 * @param WC_Product $product Product object.
	 * @return mixed
	 */
	public function filter_sale_price( $price, $product ) {
		if ( $this->should_skip() || $this->is_locked( $product ) ) {
			return $price;
		}

		$result = $this->result_for( $product );
		if ( $result && ! empty( $result['applied'] ) && $result['price'] < $result['base'] ) {
			return $result['price'];
		}
		return $price;
	}

	/**
	 * Invalidate WooCommerce's variation-prices transient whenever the
	 * ruleset changes (the hash keys that cache). The current user's roles
	 * are part of the hash too — role-priced variations differ per role.
	 *
	 * @param array $hash Hash parts.
	 * @return array
	 */
	public function variation_prices_hash( $hash ) {
		if ( is_array( $hash ) ) {
			// Include the compiled blob's next_boundary so the hash flips when
			// a SCHEDULED rule starts/expires. rules_version alone only changes
			// on explicit writes, so without this a variable product would keep
			// serving a stale price range across a schedule boundary until some
			// unrelated rule save happened. compiled_ruleset() is request-memoized.
			$blob = $this->repository->compiled_ruleset();
			$hash['discountwise'] = array(
				'v'        => isset( $blob['rules_version'] ) ? $blob['rules_version'] : $this->repository->rules_version(),
				'boundary' => isset( $blob['next_boundary'] ) ? $blob['next_boundary'] : 0,
				'roles'    => $this->current_roles(),
			);
		}
		return $hash;
	}

	/**
	 * Cart line prices, evaluated at the LINE QUANTITY — this is where
	 * quantity tiers change the unit price at thresholds. BOGO free lines
	 * are owned by DiscountWise_Cart and skipped here. Idempotent: results come from
	 * the memo keyed on the raw base price, never the (already discounted)
	 * line price.
	 *
	 * @param WC_Cart $cart Cart instance.
	 */
	public function adjust_cart_prices( $cart ) {
		if ( $this->should_skip() || ! $cart instanceof WC_Cart ) {
			return;
		}

		foreach ( $cart->get_cart() as $item ) {
			if ( empty( $item['data'] ) || ! $item['data'] instanceof WC_Product ) {
				continue;
			}
			if ( isset( $item[ DiscountWise_Cart::FLAG ] ) ) {
				continue; // Free line; DiscountWise_Cart zeroes it at priority 55.
			}

			$result = $this->result_for_line( $item );
			if ( $result && ! empty( $result['applied'] ) ) {
				$item['data']->set_price( $result['price'] );
				$this->lock_cart_product( $item['data'] );
			} elseif ( null !== self::calculated_line_price( $item ) ) {
				// PriceWise priced this line. Keep its price, and keep our price
				// filter from swapping in the product's own price.
				$item['data']->set_price( self::calculated_line_price( $item ) );
				$this->lock_cart_product( $item['data'] );
			}
		}
	}

	/**
	 * The engine result for one cart line. A PriceWise line is discounted on
	 * its calculated price. A line from a PriceWise that built its price on
	 * our already-discounted product price (before 2.5.3, free before 2.0.5)
	 * gets null, so it keeps that price and is never discounted twice.
	 *
	 * @param array $item Cart item.
	 * @return array|null Engine result, or null when the line keeps its price.
	 */
	public function result_for_line( $item ) {
		$calculated = self::calculated_line_price( $item );
		if ( null === $calculated ) {
			return $this->result_for( $item['data'], (int) $item['quantity'] );
		}
		if ( empty( $item['pwcp_calculator_data']['line_discounts'] ) ) {
			return null;
		}
		return $this->calculated_result( $item['data'], $calculated, (int) $item['quantity'] );
	}

	/**
	 * The price PriceWise worked out for a cart line, or null when PriceWise
	 * does not price it (or is not running).
	 *
	 * @param array $item Cart item.
	 * @return float|null
	 */
	public static function calculated_line_price( $item ) {
		if ( ! defined( 'PWCP_PLUGIN_VERSION' ) || empty( $item['pwcp_calculator_data']['calculated_price'] ) ) {
			return null;
		}
		$price = (float) $item['pwcp_calculator_data']['calculated_price'];
		return $price > 0 ? $price : null;
	}

	/**
	 * pwcp_base_price: the product price a PriceWise calculator starts from.
	 * Our percentage, amount and quantity discounts come off the finished
	 * calculated price instead (calculated_result()), so they are taken back
	 * out here or they would count twice. A set-price rule (e.g. a trade
	 * price for a role) does set this price.
	 *
	 * @param float      $price   The price PriceWise read.
	 * @param WC_Product $product Product or variation.
	 * @return float
	 */
	public function calculator_base_price( $price, $product ) {
		if ( $this->should_skip() || ! $product instanceof WC_Product ) {
			return $price;
		}
		$result = $this->result_for( $product );
		if ( ! $result || empty( $result['applied'] ) ) {
			return $price;
		}
		$set = $this->engine_for( 'set' )->evaluate( $this->context_for( $product ) );
		return ! empty( $set['applied'] ) ? $set['price'] : $result['base'];
	}

	/**
	 * pwcp_price_after_discounts: the calculated price with our discounts, as
	 * the product page shows it and the cart will charge it.
	 *
	 * @param float      $price    Calculated unit price.
	 * @param WC_Product $product  Product or variation.
	 * @param int        $quantity Quantity on the product page.
	 * @return float
	 */
	public function calculated_price_after_discounts( $price, $product, $quantity = 1 ) {
		if ( $this->should_skip() || ! $product instanceof WC_Product ) {
			return $price;
		}
		$result = $this->calculated_result( $product, $price, $quantity );
		return ( $result && ! empty( $result['applied'] ) ) ? $result['price'] : $price;
	}

	/**
	 * Percentage, amount and quantity-tier rules applied to a calculated
	 * unit price, at a quantity. Set-price rules are left out: they already
	 * set the price the calculator started from. Memoized like result_for().
	 *
	 * @param WC_Product $product  Product or variation.
	 * @param float      $price    Calculated unit price.
	 * @param int        $quantity Line quantity.
	 * @return array|null Engine result, or null when there is no price.
	 */
	public function calculated_result( $product, $price, $quantity = 1 ) {
		$price    = round( (float) $price, 4 );
		$quantity = max( 1, (int) $quantity );
		$memo_key = 'calc:' . $product->get_id() . ':' . $quantity . ':' . get_current_user_id() . ':' . $price;

		if ( isset( $this->memo[ $memo_key ] ) ) {
			return false === $this->memo[ $memo_key ] ? null : $this->memo[ $memo_key ];
		}

		$context = $price > 0 ? $this->context_for( $product, $quantity, $price ) : null;
		$result  = null === $context ? false : $this->engine_for( 'line' )->evaluate( $context );

		$this->memo[ $memo_key ] = $result;
		return false === $result ? null : $result;
	}

	/**
	 * Mark a cart line product as explicitly priced: the price filters pass
	 * it through so set_price() survives. DiscountWise_Cart locks its free lines too.
	 *
	 * @param WC_Product $product Cart line product object.
	 */
	public function lock_cart_product( $product ) {
		if ( is_object( $product ) ) {
			$this->cart_locked->attach( $product );
		}
	}

	/**
	 * @param mixed $product Candidate product object.
	 * @return bool
	 */
	private function is_locked( $product ) {
		return is_object( $product ) && $this->cart_locked->contains( $product );
	}

	/**
	 * Evaluate a product against the active ruleset, memoized per
	 * (product, quantity, user). Public: the cart layer, display layer
	 * (Phase 3) and tester (Phase 4) read the same memo — never a second
	 * evaluation.
	 *
	 * @param WC_Product $product  Product object.
	 * @param int        $quantity Line quantity; 1 outside the cart.
	 * @return array|null Engine result, or null when not priceable.
	 */
	public function result_for( $product, $quantity = 1 ) {
		$quantity = max( 1, (int) $quantity );
		$memo_key = $product->get_id() . ':' . $quantity . ':' . get_current_user_id();

		if ( isset( $this->memo[ $memo_key ] ) ) {
			return false === $this->memo[ $memo_key ] ? null : $this->memo[ $memo_key ];
		}

		$context = $this->context_for( $product, $quantity );
		if ( null === $context ) {
			$this->memo[ $memo_key ] = false;
			return null;
		}

		$result = $this->engine()->evaluate( $context );

		$this->memo[ $memo_key ] = $result;
		return $result;
	}

	/**
	 * Build the engine context for a product. Shared with DiscountWise_Cart so BOGO
	 * and price rules match against identical context data.
	 *
	 * @param WC_Product $product  Product object.
	 * @param int        $quantity Line quantity.
	 * @param float|null $base     Price to discount instead of the product's own (a calculated price).
	 * @return array|null Null when the product has no usable base price.
	 */
	public function context_for( $product, $quantity = 1, $base = null ) {
		$base = null === $base ? $this->base_price( $product ) : (float) $base;
		if ( $base <= 0 ) {
			return null;
		}

		$parent_id = (int) $product->get_parent_id();

		return array(
			'base_price'   => $base,
			'product_id'   => (int) $product->get_id(),
			'parent_id'    => $parent_id,
			'category_ids' => $this->category_ids( $parent_id ? $parent_id : $product->get_id() ),
			'quantity'     => max( 1, (int) $quantity ),
			'roles'        => $this->current_roles(),
			'timestamp'    => $this->now,
		);
	}

	/**
	 * The undiscounted effective price: sale price while its window is
	 * active, else the regular price. Read from the raw props ('edit'
	 * context) because the 'price' prop is NOT safe — our own cart
	 * set_price() writes it, and reading it back would compound discounts
	 * when a line is re-evaluated at a new quantity.
	 *
	 * @param WC_Product $product Product object.
	 * @return float 0.0 when the product has no usable price.
	 */
	private function base_price( $product ) {
		$regular = $product->get_regular_price( 'edit' );
		$sale    = $product->get_sale_price( 'edit' );

		if ( $this->native_sale_active( $product ) ) {
			return (float) $sale;
		}
		if ( '' !== $regular && null !== $regular ) {
			return (float) $regular;
		}

		// Product types whose price lives only in the 'price' prop (no
		// regular price meta). Safe unless WE already overwrote the prop.
		if ( ! $this->is_locked( $product ) ) {
			$price = $product->get_price( 'edit' );
			return ( '' !== $price && null !== $price ) ? (float) $price : 0.0;
		}

		return 0.0;
	}

	/**
	 * Whether the product's OWN (merchant-set) sale price is currently in
	 * effect, window included. Public: the display layer distinguishes
	 * native sales from rule discounts (badge handling).
	 *
	 * @param WC_Product $product Product object.
	 * @return bool
	 */
	public function native_sale_active( $product ) {
		$sale = $product->get_sale_price( 'edit' );
		if ( '' === $sale || null === $sale ) {
			return false;
		}

		$from = $product->get_date_on_sale_from( 'edit' );
		$to   = $product->get_date_on_sale_to( 'edit' );
		if ( $from && $from->getTimestamp() > $this->now ) {
			return false;
		}
		if ( $to && $to->getTimestamp() < $this->now ) {
			return false;
		}

		return true;
	}

	/**
	 * Roles for rule matching: the user's roles, or array('guest') for
	 * visitors (so rules can target guests explicitly).
	 *
	 * @return string[]
	 */
	public function current_roles() {
		if ( ! is_user_logged_in() ) {
			return array( 'guest' );
		}

		$user = wp_get_current_user();
		return ! empty( $user->roles ) ? array_values( (array) $user->roles ) : array();
	}

	/**
	 * Whether discounts apply in this request context. Public for DiscountWise_Cart.
	 *
	 * @return bool
	 */
	public function is_pricing_context() {
		return ! $this->should_skip();
	}

	/**
	 * Drop the per-request memo and engine (rules changed mid-request,
	 * e.g. right after an admin save).
	 */
	public function reset_runtime_cache() {
		$this->memo         = array();
		$this->engine       = null;
		$this->part_engines = array();
		$this->cart_locked  = new SplObjectStorage();
	}

	/**
	 * The engine, built once per request from the compiled ruleset.
	 *
	 * @return DiscountWise_Rule_Engine
	 */
	private function engine() {
		if ( null === $this->engine ) {
			$blob         = $this->repository->compiled_ruleset();
			$this->engine = new DiscountWise_Rule_Engine( $blob['rules'], $blob['mode'] );
		}
		return $this->engine;
	}

	/**
	 * An engine over part of the rules, for PriceWise prices: 'set' holds only
	 * the set-price rules, 'line' everything else. Built once per request.
	 *
	 * @param string $part 'set' or 'line'.
	 * @return DiscountWise_Rule_Engine
	 */
	private function engine_for( $part ) {
		if ( ! isset( $this->part_engines[ $part ] ) ) {
			$blob  = $this->repository->compiled_ruleset();
			$rules = array();
			foreach ( $blob['rules'] as $rule ) {
				if ( ( 'fixed_price' === $rule['type'] ) === ( 'set' === $part ) ) {
					$rules[] = $rule;
				}
			}
			$this->part_engines[ $part ] = new DiscountWise_Rule_Engine( $rules, $blob['mode'] );
		}
		return $this->part_engines[ $part ];
	}

	/**
	 * Category term ids from the object cache (primed by the main loop —
	 * no extra queries on shop/category pages). Variations look at their
	 * parent's terms.
	 *
	 * @param int $post_id Product (or parent) post id.
	 * @return int[]
	 */
	private function category_ids( $post_id ) {
		$terms = get_the_terms( $post_id, 'product_cat' );
		if ( ! is_array( $terms ) ) {
			return array();
		}
		return array_map( 'intval', wp_list_pluck( $terms, 'term_id' ) );
	}

	/**
	 * Where discounts do NOT apply: classic wp-admin screens (store owners
	 * must see real prices). AJAX and REST stay discounted so manual
	 * orders and the Store API price like the frontend.
	 *
	 * @return bool
	 */
	private function should_skip() {
		return is_admin() && ! wp_doing_ajax();
	}
}
