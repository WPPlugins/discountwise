<?php
/**
 * Cart-level rules: BOGO free lines and cart subtotal discounts.
 *
 * BOGO (buy X get X of the same product): for every matching paid line the
 * cart carries a companion FREE line (same product/variation, price 0),
 * flagged via cart item data. Reconciliation runs on every totals
 * calculation, so the free quantity follows the paid quantity — add more,
 * get more; drop below the threshold, the free line disappears.
 *
 * Cart subtotal discounts ("spend over X, get Y") are applied as negative
 * fees, so they show as their own line in both classic and block carts.
 *
 * @package DiscountWise
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DiscountWise_Cart {

	/** Cart item data key flagging a DiscountWise-managed free line. */
	const FLAG = '_dw_bogo';

	/** @var DiscountWise_Rules_Repository */
	private $repository;

	/** @var DiscountWise_Pricing */
	private $pricing;

	/** @var float Sum of our negative fees in the latest totals run (display layer reads it). */
	private $fee_total = 0.0;

	public function __construct( DiscountWise_Rules_Repository $repository, DiscountWise_Pricing $pricing ) {
		$this->repository = $repository;
		$this->pricing    = $pricing;
	}

	/**
	 * Hook the cart pipeline. Reconciliation runs BEFORE the price adjuster
	 * (10 < 50) so new free lines get zeroed at 55 in the same calculation.
	 */
	public function register() {
		add_action( 'woocommerce_before_calculate_totals', array( $this, 'reconcile_bogo' ), 10 );
		add_action( 'woocommerce_before_calculate_totals', array( $this, 'zero_free_lines' ), 55 );
		add_action( 'woocommerce_cart_calculate_fees', array( $this, 'apply_cart_discounts' ), 20 );
		add_filter( 'woocommerce_get_item_data', array( $this, 'free_line_item_data' ), 10, 2 );
		add_filter( 'woocommerce_cart_item_quantity', array( $this, 'lock_free_line_qty' ), 10, 3 );
	}

	/**
	 * Make every BOGO free line match what the paid lines currently earn:
	 * add missing lines, resize changed ones, remove stale ones.
	 *
	 * @param WC_Cart $cart Cart instance.
	 */
	public function reconcile_bogo( $cart ) {
		static $busy = false;

		if ( $busy || ! $this->pricing->is_pricing_context() || ! $cart instanceof WC_Cart ) {
			return;
		}

		// try/finally so a throw anywhere below (a third-party hook on
		// add_to_cart, a corrupt product) always clears the static guard.
		// Without it, one exception would wedge BOGO reconciliation for the
		// rest of the request, stranding stale free lines.
		$busy = true;
		try {
			$this->reconcile_bogo_lines( $cart );
		} finally {
			$busy = false;
		}
	}

	/**
	 * The actual BOGO reconciliation, wrapped by reconcile_bogo()'s guard.
	 *
	 * @param WC_Cart $cart Cart instance.
	 */
	private function reconcile_bogo_lines( $cart ) {
		$blob       = $this->repository->compiled_ruleset();
		$bogo_rules = $blob['bogo_rules'];

		$needed   = array(); // "{rule_id}:{product_id}:{variation_id}" => line spec.
		$existing = array(); // same key => cart item key.

		foreach ( $cart->get_cart() as $item_key => $item ) {
			if ( empty( $item['data'] ) || ! $item['data'] instanceof WC_Product ) {
				continue;
			}

			if ( isset( $item[ self::FLAG ] ) ) {
				$rule_id = isset( $item[ self::FLAG ]['rule_id'] ) ? (int) $item[ self::FLAG ]['rule_id'] : 0;
				$existing[ $rule_id . ':' . (int) $item['product_id'] . ':' . (int) $item['variation_id'] ] = $item_key;
				continue;
			}

			if ( empty( $bogo_rules ) ) {
				continue;
			}

			$quantity = (int) $item['quantity'];
			$context  = $this->pricing->context_for( $item['data'], $quantity );
			if ( null === $context ) {
				continue; // No usable base price (e.g. variable parent shell).
			}

			foreach ( $bogo_rules as $rule ) {
				$reason = '';
				if ( ! DiscountWise_Rule_Engine::context_matches( $rule, $context, $reason ) ) {
					continue;
				}

				$free_qty = (int) floor( $quantity / $rule['buy_qty'] ) * $rule['get_qty'];
				if ( $free_qty < 1 ) {
					continue;
				}

				$key = $rule['id'] . ':' . (int) $item['product_id'] . ':' . (int) $item['variation_id'];
				if ( ! isset( $needed[ $key ] ) ) {
					$needed[ $key ] = array(
						'qty'          => 0,
						'product_id'   => (int) $item['product_id'],
						'variation_id' => (int) $item['variation_id'],
						'variation'    => isset( $item['variation'] ) ? (array) $item['variation'] : array(),
						'rule_id'      => $rule['id'],
					);
				}
				$needed[ $key ]['qty'] += $free_qty;
			}
		}

		// Resize or add.
		foreach ( $needed as $key => $spec ) {
			if ( isset( $existing[ $key ] ) ) {
				$item_key = $existing[ $key ];
				if ( (int) $cart->cart_contents[ $item_key ]['quantity'] !== $spec['qty'] ) {
					$cart->set_quantity( $item_key, $spec['qty'], false );
				}
				unset( $existing[ $key ] );
				continue;
			}

			$this->add_free_line( $cart, $spec );
		}

		// Whatever is left no longer corresponds to an earned freebie.
		$added_up = remove_action( 'woocommerce_cart_item_removed', array( $cart, 'calculate_totals' ), 20 ); // See add_free_line().
		try {
			foreach ( $existing as $item_key ) {
				$cart->remove_cart_item( $item_key );
			}
		} finally {
			if ( $added_up ) {
				add_action( 'woocommerce_cart_item_removed', array( $cart, 'calculate_totals' ), 20, 0 );
			}
		}
	}

	/**
	 * Free lines cost nothing. Runs at 55, after the price adjuster (50)
	 * deliberately skipped them.
	 *
	 * @param WC_Cart $cart Cart instance.
	 */
	public function zero_free_lines( $cart ) {
		if ( ! $this->pricing->is_pricing_context() || ! $cart instanceof WC_Cart ) {
			return;
		}

		foreach ( $cart->get_cart() as $item ) {
			if ( isset( $item[ self::FLAG ] ) && $item['data'] instanceof WC_Product ) {
				$item['data']->set_price( 0 );
				$this->pricing->lock_cart_product( $item['data'] ); // Filters must not re-price it.
			}
		}
	}

	/**
	 * "Spend over X, get Y" rules as negative fees — their own visible line
	 * in classic and block carts.
	 *
	 * @param WC_Cart $cart Cart instance.
	 */
	public function apply_cart_discounts( $cart ) {
		$this->fee_total = 0.0; // Fees are re-collected on every totals run.

		if ( ! $this->pricing->is_pricing_context() || ! $cart instanceof WC_Cart ) {
			return;
		}

		$blob = $this->repository->compiled_ruleset();
		if ( empty( $blob['cart_rules'] ) ) {
			return;
		}

		// Items subtotal ex tax, AFTER per-product discounts (free lines count 0).
		$subtotal = (float) $cart->get_subtotal();
		if ( $subtotal <= 0 ) {
			return;
		}

		$context = array(
			'timestamp' => time(),
			'roles'     => $this->pricing->current_roles(),
		);

		$used_names = array();

		// All matching cart rules apply (the stacking mode governs product
		// price rules, not cart rules — see Decisions Log). But the SUM of the
		// fees must never exceed the subtotal, or the grand total would go
		// negative and "you saved" would over-report. Cap each fee against the
		// running remainder, not the full subtotal.
		$remaining = $subtotal;

		foreach ( $blob['cart_rules'] as $rule ) {
			if ( $remaining <= 0 ) {
				break;
			}

			$reason = '';
			if ( ! DiscountWise_Rule_Engine::context_matches( $rule, $context, $reason ) ) {
				continue;
			}
			if ( $subtotal < $rule['threshold'] ) {
				continue;
			}

			$amount = ( 'percentage' === $rule['discount_type'] )
				? $subtotal * ( $rule['amount'] / 100 )
				: (float) $rule['amount'];
			$amount = min( $amount, $remaining );
			if ( $amount <= 0 ) {
				continue;
			}

			$name = '' !== $rule['label'] ? $rule['label'] : $rule['title'];
			if ( '' === $name ) {
				$name = __( 'Discount', 'discountwise' );
			}
			if ( isset( $used_names[ $name ] ) ) {
				$name .= ' (' . $rule['id'] . ')'; // Fees are keyed by name; keep them distinct.
			}
			$used_names[ $name ] = true;

			$cart->add_fee( $name, -$amount, false );
			$this->fee_total += $amount;
			$remaining       -= $amount;
		}
	}

	/**
	 * @return float Total discounted via our fees in the latest totals run.
	 */
	public function discount_fee_total() {
		return $this->fee_total;
	}

	/**
	 * Label the free line so the customer sees why it costs 0.
	 *
	 * @param array $item_data Existing display rows.
	 * @param array $cart_item Cart item.
	 * @return array
	 */
	public function free_line_item_data( $item_data, $cart_item ) {
		if ( ! isset( $cart_item[ self::FLAG ] ) ) {
			return $item_data;
		}

		$title = $this->bogo_rule_title( isset( $cart_item[ self::FLAG ]['rule_id'] ) ? (int) $cart_item[ self::FLAG ]['rule_id'] : 0 );

		$item_data[] = array(
			'key'   => __( 'Promotion', 'discountwise' ),
			'value' => '' !== $title ? $title : __( 'Free item', 'discountwise' ),
		);

		return $item_data;
	}

	/**
	 * The customer cannot edit a free line's quantity — reconciliation owns
	 * it. (Classic cart; the quantity is shown as plain text.)
	 *
	 * @param string $product_quantity Quantity input HTML.
	 * @param string $cart_item_key    Cart item key.
	 * @param array  $cart_item        Cart item.
	 * @return string
	 */
	public function lock_free_line_qty( $product_quantity, $cart_item_key, $cart_item ) {
		if ( isset( $cart_item[ self::FLAG ] ) ) {
			return '<span class="dw-free-qty">' . (int) $cart_item['quantity'] . '</span>';
		}
		return $product_quantity;
	}

	/**
	 * Add one free line, without leaking WooCommerce error notices when the
	 * product cannot be added (out of stock etc.).
	 *
	 * WooCommerce adds the cart up after every change. We are inside such a run
	 * already, so that one is left out: a plugin that prices its lines only the
	 * first time ("if did_action() > 1, stop") would miss its turn.
	 *
	 * @param WC_Cart $cart Cart instance.
	 * @param array   $spec Line spec (product_id, variation_id, variation, qty, rule_id).
	 */
	private function add_free_line( $cart, array $spec ) {
		$product = wc_get_product( $spec['variation_id'] ? $spec['variation_id'] : $spec['product_id'] );
		if ( ! $product || ! $product->is_purchasable() || ! $product->is_in_stock() ) {
			return;
		}

		$notices_before = function_exists( 'wc_get_notices' ) && WC()->session ? wc_get_notices() : null;

		$added    = false;
		$added_up = remove_action( 'woocommerce_add_to_cart', array( $cart, 'calculate_totals' ), 20 );
		try {
			$added = $cart->add_to_cart(
				$spec['product_id'],
				$spec['qty'],
				$spec['variation_id'],
				$spec['variation'],
				array( self::FLAG => array( 'rule_id' => $spec['rule_id'] ) )
			);
		} finally {
			if ( $added_up ) {
				add_action( 'woocommerce_add_to_cart', array( $cart, 'calculate_totals' ), 20, 0 );
			}
		}

		// add_to_cart() queues an error notice on failure; an auto-added
		// freebie must never surface one to the customer.
		if ( ! $added && null !== $notices_before ) {
			wc_set_notices( $notices_before );
		}
	}

	/**
	 * @param int $rule_id BOGO rule id.
	 * @return string Rule title, '' when the rule is gone.
	 */
	private function bogo_rule_title( $rule_id ) {
		$blob = $this->repository->compiled_ruleset();
		foreach ( $blob['bogo_rules'] as $rule ) {
			if ( $rule['id'] === $rule_id ) {
				return $rule['title'];
			}
		}
		return '';
	}
}
