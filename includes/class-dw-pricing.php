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
 * Every other plugin that gives a cart line its own price (product options,
 * extras, configurators): the same. While they work a line's price out they
 * read the product's price without our discount; then the discount comes off
 * the whole price they left on the line, once. See open_line(), price_line().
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

	/** @var DiscountWise_Rule_Engine[] Engines over part of the rules, see engine_for(). */
	private $part_engines = array();

	/** @var array<string, array|false> Memo: "{product}:{qty}:{user}:{base price}" => engine result (false = not priceable). */
	private $memo = array();

	/**
	 * Cart line product objects whose price is set explicitly (the price of
	 * the line, BOGO zeroing). get_price() applies our filter AFTER reading
	 * the prop, so without this lock the quantity-1 filter result would
	 * clobber the price of the line. Kept with each one: what open_line()
	 * knows about the line, null for a free or a PriceWise line.
	 *
	 * @var SplObjectStorage
	 */
	private $cart_locked;

	/** @var int Totals runs that have started and not priced the lines yet (runs can nest). */
	private $open_runs = 0;

	/** @var array<int, int> Product id => quantity of its cart line, while other plugins price the lines. */
	private $open_quantities = array();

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

		// Cart math: quantity-aware evaluation per line (tiers live here). Other
		// plugins price a line when it is made or read back, or as the totals
		// start: first the line is opened for them, then our discount comes off.
		// Those that hook in after us have the last word.
		add_filter( 'woocommerce_add_cart_item', array( $this, 'open_new_line' ), PHP_INT_MIN );
		add_filter( 'woocommerce_get_cart_item_from_session', array( $this, 'open_new_line' ), PHP_INT_MIN );
		add_action( 'woocommerce_cart_loaded_from_session', array( $this, 'price_loaded_lines' ), PHP_INT_MAX );
		add_action( 'woocommerce_before_calculate_totals', array( $this, 'open_lines' ), PHP_INT_MIN );
		add_action( 'woocommerce_before_calculate_totals', array( $this, 'adjust_cart_prices' ), 50 );
		add_action( 'woocommerce_before_calculate_totals', array( $this, 'keep_late_prices' ), PHP_INT_MAX );
		add_action( 'woocommerce_after_calculate_totals', array( $this, 'reopen_lines' ), PHP_INT_MAX );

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
		if ( $this->others_are_pricing() ) {
			$set = $this->set_price_for( $product, $this->open_quantity( $product ) );
			return null === $set ? $price : $set;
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
		if ( $this->should_skip() ) {
			return $price;
		}
		if ( $this->others_are_pricing() ) {
			$set = $this->set_price_for( $product, $this->open_quantity( $product ) );
			return null !== $set && $set < $this->base_price( $product ) ? $set : $price;
		}
		if ( $this->is_locked( $product ) ) {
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
			if ( $this->others_are_pricing() ) {
				// A plugin reads the range while it prices a cart line. It finds
				// no discount of ours in it; the shop must never get that one.
				$hash['discountwise']['open'] = true;
			}
		}
		return $hash;
	}

	/**
	 * Cart line prices, evaluated at the LINE QUANTITY — this is where
	 * quantity tiers change the unit price at thresholds. BOGO free lines
	 * are owned by DiscountWise_Cart and skipped here. Idempotent: a line's price
	 * without our discount is kept, so a discount never comes off twice.
	 *
	 * @param WC_Cart $cart Cart instance.
	 */
	public function adjust_cart_prices( $cart ) {
		if ( $this->should_skip() || ! $cart instanceof WC_Cart ) {
			return;
		}

		$this->open_runs = max( 0, $this->open_runs - 1 );

		foreach ( $cart->get_cart() as $item ) {
			if ( empty( $item['data'] ) || ! $item['data'] instanceof WC_Product ) {
				continue;
			}
			if ( isset( $item[ DiscountWise_Cart::FLAG ] ) ) {
				continue; // Free line; DiscountWise_Cart zeroes it at priority 55.
			}

			$calculated = self::calculated_line_price( $item );
			if ( null === $calculated ) {
				$result = $this->price_line( $item );
			} else {
				// PriceWise priced this line. Our discount comes off its price, or
				// it keeps it; our price filter must not swap in the product's own.
				$result = $this->result_for_line( $item );
				$item['data']->set_price( $result && ! empty( $result['applied'] ) ? $result['price'] : $calculated );
				$this->lock_cart_product( $item['data'] );
			}
		}
	}

	/**
	 * A cart line is made (add to cart) or read back from the session. Runs
	 * before every other plugin, see open_line().
	 *
	 * @param array $item Cart item.
	 * @return array The same cart item.
	 */
	public function open_new_line( $item ) {
		if ( ! $this->should_skip() && $this->is_our_line( $item ) ) {
			$this->open_quantities = array();
			$this->open_line( $item );
		}
		return $item;
	}

	/**
	 * The cart was read back from the session: price its lines, so a mini cart
	 * shows what the totals charged also on a page that adds nothing up.
	 *
	 * @param WC_Cart $cart Cart instance.
	 */
	public function price_loaded_lines( $cart ) {
		if ( $this->should_skip() || ! $cart instanceof WC_Cart ) {
			return;
		}
		foreach ( $cart->get_cart() as $item ) {
			if ( $this->is_our_line( $item ) ) {
				$this->price_line( $item );
			}
		}
	}

	/**
	 * The totals start: until adjust_cart_prices() other plugins may price the
	 * lines. Runs before all of them.
	 *
	 * @param WC_Cart $cart Cart instance.
	 */
	public function open_lines( $cart ) {
		if ( $this->should_skip() || ! $cart instanceof WC_Cart ) {
			return;
		}

		++$this->open_runs;
		$this->open_quantities = array();
		foreach ( $cart->get_cart() as $item ) {
			if ( $this->is_our_line( $item ) ) {
				$this->open_line( $item );
			}
		}
	}

	/**
	 * After every other plugin. One that prices a line after us may do so only
	 * the first time the cart is added up on a page ("if did_action() > 1, stop").
	 * We have just priced the line anew, so what it did then is put back: an
	 * extra always, a lower price as long as the quantity is the same.
	 *
	 * @param WC_Cart $cart Cart instance.
	 */
	public function keep_late_prices( $cart ) {
		if ( $this->should_skip() || ! $cart instanceof WC_Cart ) {
			return;
		}
		foreach ( $cart->get_cart() as $item ) {
			$line = $this->is_our_line( $item ) ? $this->line_of( $item['data'] ) : null;
			if ( ! $line || ! $line['cleared'] || null === $line['set'] || self::is_other_price( $item['data']->get_price( 'edit' ), $line['set'] ) ) {
				continue;
			}
			if ( $line['late'] > 0 ) {
				$item['data']->set_price( (float) $line['set'] + $line['late'] );
			} elseif ( $line['late'] < 0 && $line['again'] && (float) $line['left'] < (float) $line['set'] ) {
				$item['data']->set_price( $line['left'] );
			}
		}
	}

	/**
	 * A totals run inside another one is over (a free item went into the cart as
	 * the totals started): the lines are open again for the outer one.
	 *
	 * @param WC_Cart $cart Cart instance.
	 */
	public function reopen_lines( $cart ) {
		if ( $this->open_runs > 0 && doing_action( 'woocommerce_before_calculate_totals' ) ) {
			--$this->open_runs;
			$this->open_lines( $cart );
		}
	}

	/**
	 * Get a cart line ready for other plugins: they find the product's price
	 * without our discount. With it, an extra they add would go lost or what
	 * they build on it would be discounted twice. A set price (a trade price, a
	 * price per quantity) is the product's price, so that is what they find.
	 *
	 * A line without a discount of ours is only looked at, never changed: it
	 * costs what it costs in a shop without DiscountWise.
	 *
	 * Kept for each line, by its product object:
	 *   raw       the product's own price, as it was read
	 *   own       what the product costs before a discount: raw, or a set price
	 *   other     the price another plugin gave the line, null when none did
	 *   found     what we left on the line for the other plugins
	 *   set       what we charge for it, null while the line is open
	 *   late      what a plugin that runs after us added to that (or took off)
	 *   left      the price that plugin left on the line
	 *   again     whether that was for the same quantity
	 *   quantity  the quantity all this is for
	 *   ours      whether our discount is in the price on the line
	 *   cleared   whether we put back the price without it, in this run
	 *
	 * @param array $item Cart item.
	 */
	private function open_line( $item ) {
		$product  = $item['data'];
		$quantity = isset( $item['quantity'] ) ? max( 1, (int) $item['quantity'] ) : 1;
		$price    = $product->get_price( 'edit' );
		$line     = $this->line_of( $product );
		$line     = null === $line ? $this->first_look( $product ) : $line;

		if ( null !== $line['set'] ) {
			// Changed after us?
			$line['late']    = self::is_other_price( $price, $line['set'] ) ? (float) $price - (float) $line['set'] : 0.0;
			$line['left']    = $price;
			$line['again']   = $quantity === $line['quantity'];
			$line['cleared'] = false;
		} elseif ( self::is_other_price( $price, $line['found'] ) ) {
			// Priced by another plugin since we opened it, in the place of what was there.
			$line['other'] = (float) $price;
			$line['late']  = $line['cleared'] ? max( 0.0, $line['late'] ) : 0.0;
		}

		$set = $this->set_price_for( $product, $quantity );
		$own = null === $set ? $line['raw'] : $set;
		if ( null !== $line['other'] && $line['other'] >= $line['own'] ) {
			// Extras on top of the product's price. When a set price comes or
			// goes with the quantity, the extras stay what they were.
			$line['other'] += (float) $own - $line['own'];
		}
		$line['own'] = (float) $own;

		$result = null === $line['other'] ? $this->result_for( $product, $quantity ) : $this->other_result( $product, $line['other'], $quantity );
		if ( $line['ours'] || ( $result && ! empty( $result['applied'] ) ) ) {
			$open = null === $line['other'] ? $own : $line['other'];
			if ( self::is_other_price( $price, $open ) ) {
				$product->set_price( $open );
			}
			$line['cleared'] = true;
		}

		$line['found']    = $product->get_price( 'edit' );
		$line['set']      = null;
		$line['quantity'] = $quantity;

		$this->cart_locked->offsetSet( $product, $line );

		// The same product in two lines: the lower quantity, so nobody finds a price that was not earned.
		$id = $product->get_id();
		$this->open_quantities[ $id ] = isset( $this->open_quantities[ $id ] ) ? min( $this->open_quantities[ $id ], $quantity ) : $quantity;
	}

	/**
	 * Take our discount off a cart line, at its quantity, after the other
	 * plugins: off the price they gave it, or off the product's own.
	 *
	 * @param array $item Cart item.
	 * @return array|null Engine result, or null when the line keeps its price.
	 */
	private function price_line( $item ) {
		$this->open_line( $item ); // Takes in the price the others gave it.

		$product      = $item['data'];
		$line         = $this->line_of( $product );
		$result       = $this->result_for_line( $item );
		$line['ours'] = $result && ! empty( $result['applied'] );
		if ( $line['ours'] ) {
			$product->set_price( $result['price'] );
			$line['set'] = $product->get_price( 'edit' );
		} else {
			$line['set'] = null === $line['other'] ? $line['own'] : $line['other'];
			if ( $line['cleared'] && $line['late'] < 0 ) {
				// Our discount is gone. A lower price that a plugin after us had put
				// on the line stands, as without us; that plugin may know it by it.
				$product->set_price( $line['left'] );
				$line['late'] = 0.0;
			}
		}
		$this->cart_locked->offsetSet( $product, $line );

		return $result;
	}

	/**
	 * What we know of a line we meet for the first time.
	 *
	 * @param WC_Product $product Cart line product object.
	 * @return array See open_line().
	 */
	private function first_look( $product ) {
		$price = $product->get_price( 'edit' );
		$raw   = $price;
		$other = null;

		if ( array_key_exists( 'price', $product->get_changes() ) ) {
			// Its price was changed before we saw it. By us, when it is a copy of
			// a line we know; else by another plugin.
			foreach ( $this->cart_locked as $known ) {
				$line = $this->line_of( $known );
				if ( $line && $known->get_id() === $product->get_id() && ! self::is_other_price( $price, $known->get_price( 'edit' ) ) ) {
					return $line;
				}
			}
			$data  = $product->get_data();
			$raw   = $data['price'];
			$other = self::is_other_price( $price, $raw ) ? (float) $price : null;
		}

		return array(
			'raw'      => $raw,
			'own'      => (float) $raw,
			'other'    => $other,
			'found'    => $price,
			'set'      => null,
			'late'     => 0.0,
			'left'     => $price,
			'again'    => false,
			'quantity' => 0,
			'ours'     => false,
			'cleared'  => false,
		);
	}

	/**
	 * @param WC_Product $product Cart line product object.
	 * @return array|null See open_line(); null for an unknown, free or PriceWise line.
	 */
	private function line_of( $product ) {
		return $this->is_locked( $product ) ? $this->cart_locked->offsetGet( $product ) : null;
	}

	/**
	 * Whether a cart line is priced by open_line() and price_line(): not a free
	 * line (DiscountWise_Cart) and not one PriceWise priced (adjust_cart_prices()).
	 *
	 * @param mixed $item Cart item.
	 * @return bool
	 */
	private function is_our_line( $item ) {
		return is_array( $item ) && ! empty( $item['data'] ) && $item['data'] instanceof WC_Product
			&& ! isset( $item[ DiscountWise_Cart::FLAG ] ) && null === self::calculated_line_price( $item );
	}

	/**
	 * @param mixed $a Price.
	 * @param mixed $b Price.
	 * @return bool Whether they differ, however they are written ("19.80", 19.8).
	 */
	private static function is_other_price( $a, $b ) {
		return abs( (float) $a - (float) $b ) > 0.000001;
	}

	/**
	 * Whether other plugins are working out the price of a cart line right now.
	 * The prices they read then have no discount of ours in them: it comes off
	 * the whole price they make, and would count twice.
	 *
	 * @return bool
	 */
	private function others_are_pricing() {
		if ( $this->open_runs > 0 ) {
			if ( doing_action( 'woocommerce_before_calculate_totals' ) ) {
				return true;
			}
			$this->open_runs = 0; // An error broke that run off.
		}

		if ( doing_filter( 'woocommerce_add_cart_item' ) || doing_filter( 'woocommerce_get_cart_item_from_session' ) || doing_action( 'woocommerce_cart_loaded_from_session' ) ) {
			return true;
		}

		// Some work the price out here and keep it with the line. An older
		// PriceWise (before 2.5.3, free before 2.0.5) must find our discount in
		// it, see result_for_line(); the newer ones hook the filter below.
		return doing_filter( 'woocommerce_add_cart_item_data' )
			&& ( ! defined( 'PWCP_PLUGIN_VERSION' ) || has_filter( 'discountwise_price_is_calculated' ) );
	}

	/**
	 * @param WC_Product $product Product another plugin reads while it prices a cart line.
	 * @return int The quantity of that line; 1 when it is not known.
	 */
	private function open_quantity( $product ) {
		$id = $product->get_id();
		return isset( $this->open_quantities[ $id ] ) ? $this->open_quantities[ $id ] : 1;
	}

	/**
	 * The price a rule sets for a product (a trade price, a price per
	 * quantity), or null when no rule that counts for it sets one.
	 *
	 * @param WC_Product $product  Product or variation.
	 * @param int        $quantity Line quantity.
	 * @return float|null
	 */
	private function set_price_for( $product, $quantity = 1 ) {
		$result = $this->result_for( $product, $quantity );
		if ( ! $result || ! array_filter( wp_list_pluck( $result['applied'], 'sets_price' ) ) ) {
			return null;
		}
		$own = $this->engine_for( 'own' )->evaluate( $this->context_for( $product, $quantity ) );
		return $own['price'];
	}

	/**
	 * The engine result for one cart line. A line another plugin priced is
	 * discounted on that price, or keeps it when that plugin runs after us. A
	 * PriceWise line is discounted on its calculated price. A line from a PriceWise that built its price on
	 * our already-discounted product price (before 2.5.3, free before 2.0.5)
	 * gets null, so it keeps that price and is never discounted twice.
	 *
	 * @param array $item Cart item.
	 * @return array|null Engine result, or null when the line keeps its price.
	 */
	public function result_for_line( $item ) {
		$calculated = self::calculated_line_price( $item );
		if ( null === $calculated ) {
			$line = $this->line_of( $item['data'] );
			if ( $line && null !== $line['set'] && self::is_other_price( $item['data']->get_price( 'edit' ), $line['set'] ) ) {
				return null; // A plugin that runs after us gave it this price.
			}
			if ( $line && null !== $line['other'] ) {
				return $this->other_result( $item['data'], $line['other'], (int) $item['quantity'] );
			}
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
	 * Our discount on the price another plugin gave a cart line: percentage,
	 * amount and quantity discounts come off all of it, extras included. A set
	 * price is in that price already (see open_line()); when only one rule may
	 * count and it is the set price, nothing more comes off. The rule that set
	 * it is named with the ones that took something off.
	 *
	 * @param WC_Product $product  Product or variation.
	 * @param float      $price    The line's unit price.
	 * @param int        $quantity Line quantity.
	 * @return array|null Engine result, or null when the line keeps its price.
	 */
	private function other_result( $product, $price, $quantity ) {
		$own  = $this->result_for( $product, $quantity );
		$sets = $own ? array_values( wp_list_filter( $own['applied'], array( 'sets_price' => true ) ) ) : array();
		if ( ! $sets ) {
			return $this->calculated_result( $product, $price, $quantity );
		}

		$blob   = $this->repository->compiled_ruleset();
		$result = 'apply_all' === $blob['mode'] ? $this->calculated_result( $product, $price, $quantity ) : null;
		if ( ! $result || empty( $result['applied'] ) ) {
			$result = array(
				'base'    => $price,
				'price'   => $price,
				'applied' => array(),
				'matched' => 0,
			);
		}
		$result['applied'] = array_merge( $sets, $result['applied'] );
		return $result;
	}

	/**
	 * Mark a cart line product as explicitly priced: the price filters pass
	 * it through so set_price() survives. DiscountWise_Cart locks its free lines too.
	 *
	 * @param WC_Product $product Cart line product object.
	 */
	public function lock_cart_product( $product ) {
		if ( is_object( $product ) ) {
			$this->cart_locked->offsetSet( $product );
		}
	}

	/**
	 * @param mixed $product Candidate product object.
	 * @return bool
	 */
	private function is_locked( $product ) {
		return is_object( $product ) && $this->cart_locked->offsetExists( $product );
	}

	/**
	 * Evaluate a product against the active ruleset, memoized per
	 * (product, quantity, user, base price). Public: the cart layer, display layer
	 * (Phase 3) and tester (Phase 4) read the same memo — never a second
	 * evaluation.
	 *
	 * @param WC_Product $product  Product object.
	 * @param int        $quantity Line quantity; 1 outside the cart.
	 * @return array|null Engine result, or null when not priceable.
	 */
	public function result_for( $product, $quantity = 1 ) {
		$quantity = max( 1, (int) $quantity );
		// The base price belongs in the key: another plugin may have moved the
		// regular price of a cart line's product, and no other's.
		$base     = $this->base_price( $product );
		$memo_key = $product->get_id() . ':' . $quantity . ':' . get_current_user_id() . ':' . $base;

		if ( isset( $this->memo[ $memo_key ] ) ) {
			return false === $this->memo[ $memo_key ] ? null : $this->memo[ $memo_key ];
		}

		$context = $this->context_for( $product, $quantity, $base );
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
		// regular price meta). On a cart line the prop is overwritten: there
		// the price it was read with counts.
		if ( $this->is_locked( $product ) ) {
			$line = $this->line_of( $product );
			return $line ? (float) $line['raw'] : 0.0;
		}
		$price = $product->get_price( 'edit' );
		return ( '' !== $price && null !== $price ) ? (float) $price : 0.0;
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
	 * e.g. right after an admin save). What we know of the cart lines stays:
	 * without it our own price on a line would look like another plugin's.
	 */
	public function reset_runtime_cache() {
		$this->memo         = array();
		$this->engine       = null;
		$this->part_engines = array();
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
	 * An engine over part of the rules, built once per request:
	 *   'line'  what comes off a price another plugin worked out
	 *   'set'   set-price rules, for the price a PriceWise calculator starts from
	 *   'own'   every rule that sets a price, also one per quantity
	 *
	 * @param string $part 'line', 'set' or 'own'.
	 * @return DiscountWise_Rule_Engine
	 */
	private function engine_for( $part ) {
		if ( ! isset( $this->part_engines[ $part ] ) ) {
			$blob  = $this->repository->compiled_ruleset();
			$rules = array();
			foreach ( $blob['rules'] as $rule ) {
				$sets = DiscountWise_Rule_Engine::sets_price( $rule );
				if ( 'line' === $part ? ! $sets : ( $sets && ( 'own' === $part || 'fixed_price' === $rule['type'] ) ) ) {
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
