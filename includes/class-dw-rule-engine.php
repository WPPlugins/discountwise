<?php
/**
 * The pricing engine. PURE: no WordPress calls inside the math, so it is
 * unit-testable and reusable (PriceWise integration later reuses it).
 *
 * Input is a compiled ruleset (plain arrays from DiscountWise_Rules_Repository) and
 * a context array; output is the discounted price plus which rules applied.
 * explain() additionally reports WHY each rule did or did not match — the
 * foundation for the Phase 4 "Why this price?" tester.
 *
 * Price-affecting types handled here: percentage, fixed, quantity_tiers,
 * fixed_price. Cart-level types (cart_discount, bogo) are matched with the
 * same static matcher but applied by DiscountWise_Cart.
 *
 * @package DiscountWise
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DiscountWise_Rule_Engine {

	const MODES = array( 'apply_all', 'apply_first', 'apply_biggest' );

	/** @var array[] Compiled rules sorted by priority, id. */
	private $rules;

	/** @var string One of MODES. */
	private $mode;

	/**
	 * @param array[] $rules Compiled rules (see DiscountWise_Rules_Repository::compile_rule()).
	 * @param string  $mode  Stacking mode.
	 */
	public function __construct( array $rules, $mode = 'apply_all' ) {
		usort(
			$rules,
			function ( $a, $b ) {
				if ( $a['priority'] === $b['priority'] ) {
					return $a['id'] <=> $b['id'];
				}
				return $a['priority'] <=> $b['priority'];
			}
		);

		$this->rules = $rules;
		$this->mode  = in_array( $mode, self::MODES, true ) ? $mode : 'apply_all';
	}

	/**
	 * Compute the price for one product context.
	 *
	 * @param array $context {
	 *     @type float    $base_price   Price before discounts. Required.
	 *     @type int      $product_id   Product (or variation) id.
	 *     @type int      $parent_id    Parent id for variations, else 0.
	 *     @type int[]    $category_ids Product category term ids.
	 *     @type int      $quantity     Line quantity (1 outside the cart).
	 *     @type string[] $roles        Current user roles; array('guest') for visitors.
	 *     @type int      $timestamp    Unix UTC "now".
	 * }
	 * @return array {base: float, price: float, applied: array[], matched: int}
	 */
	public function evaluate( array $context ) {
		$base = isset( $context['base_price'] ) ? (float) $context['base_price'] : 0.0;

		$result = array(
			'base'    => $base,
			'price'   => $base,
			'applied' => array(),
			'matched' => 0,
		);

		if ( $base <= 0 || empty( $this->rules ) ) {
			return $result;
		}

		$matching = array();
		foreach ( $this->rules as $rule ) {
			$reason = '';
			if ( self::context_matches( $rule, $context, $reason ) ) {
				$matching[] = $rule;
			}
		}

		$result['matched'] = count( $matching );
		if ( empty( $matching ) ) {
			return $result;
		}

		switch ( $this->mode ) {
			case 'apply_first':
				$rule  = $matching[0];
				$after = $this->apply_rule( $rule, $base, $context );
				if ( abs( $after - $base ) > 1e-9 ) {
					$result['price']     = $after;
					$result['applied'][] = $this->applied_entry( $rule, $base - $after );
				}
				break;

			case 'apply_biggest':
				// Pick the rule that yields the LOWEST resulting price (the best
				// deal for the customer). Seeding at $base means a lone
				// fixed_price rule that RAISES the price is honored exactly as
				// apply_first / apply_all would, instead of being silently
				// dropped — keeping the three modes consistent. When any
				// discount is present it always beats a raise (lower price wins).
				$best_price = $base;
				$best_rule  = null;
				foreach ( $matching as $rule ) {
					$after = $this->apply_rule( $rule, $base, $context );
					if ( abs( $after - $base ) > 1e-9 && ( null === $best_rule || $after < $best_price ) ) {
						$best_price = $after;
						$best_rule  = $rule;
					}
				}
				if ( $best_rule ) {
					$result['price']     = max( 0.0, $best_price );
					$result['applied'][] = $this->applied_entry( $best_rule, $base - $best_price );
				}
				break;

			case 'apply_all':
			default:
				// Stacked sequentially in priority order; percentages compound
				// on the running price (documented in the Decisions Log).
				$price = $base;
				foreach ( $matching as $rule ) {
					$after = $this->apply_rule( $rule, $price, $context );
					if ( abs( $after - $price ) > 1e-9 ) {
						$result['applied'][] = $this->applied_entry( $rule, $price - $after );
						$price               = $after;
					}
				}
				$result['price'] = $price;
				break;
		}

		return $result;
	}

	/**
	 * Like evaluate(), but reports every rule with a match/no-match reason
	 * code. Reason codes (translated later by the admin tester):
	 * matched | not_started | expired | product_not_targeted |
	 * category_not_targeted | role_not_matched | quantity_below_tiers
	 *
	 * @param array $context Same as evaluate().
	 * @return array {result: array, rules: array[]}
	 */
	public function explain( array $context ) {
		$report = array();

		foreach ( $this->rules as $rule ) {
			$reason   = '';
			$matched  = self::context_matches( $rule, $context, $reason );
			$report[] = array(
				'id'       => $rule['id'],
				'title'    => $rule['title'],
				'type'     => $rule['type'],
				'priority' => $rule['priority'],
				'matched'  => $matched,
				'reason'   => $matched ? 'matched' : $reason,
			);
		}

		return array(
			'result' => $this->evaluate( $context ),
			'rules'  => $report,
		);
	}

	/**
	 * Does a compiled rule apply to this context? Static and public so the
	 * cart layer (cart_discount, bogo) and the Phase 4 tester reuse the
	 * exact same matching logic. Sets $reason on failure.
	 *
	 * Checks: schedule window, roles condition, product/category scope, and
	 * (for quantity_tiers) whether any tier covers the quantity.
	 *
	 * @param array  $rule    Compiled rule.
	 * @param array  $context Evaluation context.
	 * @param string $reason  Out: failure reason code.
	 * @return bool
	 */
	public static function context_matches( array $rule, array $context, &$reason ) {
		$now = isset( $context['timestamp'] ) ? (int) $context['timestamp'] : 0;

		if ( ! empty( $rule['from'] ) && $now < $rule['from'] ) {
			$reason = 'not_started';
			return false;
		}
		if ( ! empty( $rule['to'] ) && $now > $rule['to'] ) {
			$reason = 'expired';
			return false;
		}

		// Generic roles condition: empty = everyone.
		if ( ! empty( $rule['roles'] ) ) {
			$roles = isset( $context['roles'] ) ? (array) $context['roles'] : array();
			if ( empty( array_intersect( $roles, $rule['roles'] ) ) ) {
				$reason = 'role_not_matched';
				return false;
			}
		}

		if ( 'products' === $rule['scope'] ) {
			$product_id = isset( $context['product_id'] ) ? (int) $context['product_id'] : 0;
			$parent_id  = isset( $context['parent_id'] ) ? (int) $context['parent_id'] : 0;

			if ( ! isset( $rule['product_ids'][ $product_id ] ) && ! isset( $rule['product_ids'][ $parent_id ] ) ) {
				$reason = 'product_not_targeted';
				return false;
			}
		}

		if ( 'categories' === $rule['scope'] ) {
			$category_ids = isset( $context['category_ids'] ) ? (array) $context['category_ids'] : array();
			if ( empty( array_intersect( $category_ids, $rule['category_ids'] ) ) ) {
				$reason = 'category_not_targeted';
				return false;
			}
		}

		if ( 'quantity_tiers' === $rule['type'] && null === self::tier_for_quantity( $rule, $context ) ) {
			$reason = 'quantity_below_tiers';
			return false;
		}

		return true;
	}

	/**
	 * The tier covering the context quantity, or null.
	 *
	 * @param array $rule    Compiled quantity_tiers rule.
	 * @param array $context Evaluation context.
	 * @return array|null {min, max, amount, price} (price: only when the rule sets one per quantity).
	 */
	public static function tier_for_quantity( array $rule, array $context ) {
		$quantity = isset( $context['quantity'] ) ? max( 1, (int) $context['quantity'] ) : 1;

		foreach ( $rule['tiers'] as $tier ) {
			$max_ok = ( null === $tier['max'] ) || ( $quantity <= $tier['max'] );
			if ( $quantity >= $tier['min'] && $max_ok ) {
				return $tier;
			}
		}

		return null;
	}

	/**
	 * Whether a compiled rule sets the price of a product (a set price, or a
	 * set price per quantity) rather than taking something off it.
	 *
	 * @param array $rule Compiled rule.
	 * @return bool
	 */
	public static function sets_price( array $rule ) {
		return 'fixed_price' === $rule['type'] || ( 'quantity_tiers' === $rule['type'] && 'price' === $rule['tier_type'] );
	}

	/**
	 * Price after applying one rule at a given running price.
	 *
	 * @param array $rule    Compiled rule.
	 * @param float $price   Running price the rule is applied to.
	 * @param array $context Evaluation context (quantity for tiers).
	 * @return float New price (>= 0).
	 */
	private function apply_rule( array $rule, $price, array $context ) {
		if ( $price <= 0 && 'fixed_price' !== $rule['type'] ) {
			return max( 0.0, $price );
		}

		switch ( $rule['type'] ) {
			case 'percentage':
				return max( 0.0, $price - ( $price * ( $rule['amount'] / 100 ) ) );

			case 'fixed':
				return max( 0.0, $price - min( (float) $rule['amount'], $price ) );

			case 'fixed_price':
				// Set the price to exactly this amount (B2B role prices may
				// legitimately sit above the public price).
				return max( 0.0, (float) $rule['amount'] );

			case 'quantity_tiers':
				$tier = self::tier_for_quantity( $rule, $context );
				if ( null === $tier ) {
					return $price;
				}
				if ( 'price' === $rule['tier_type'] ) {
					// Buying more never makes a piece dearer: a set price above
					// the running one (say, during a sale) does nothing.
					return min( $price, (float) $tier['price'] );
				}
				if ( 'percentage' === $rule['tier_type'] ) {
					return max( 0.0, $price - ( $price * ( $tier['amount'] / 100 ) ) );
				}
				return max( 0.0, $price - min( (float) $tier['amount'], $price ) );
		}

		return $price;
	}

	/**
	 * @param array $rule Compiled rule.
	 * @param float $off  Amount taken off (negative when a fixed_price rule
	 *                    raised the price).
	 * @return array
	 */
	private function applied_entry( array $rule, $off ) {
		return array(
			'id'         => $rule['id'],
			'title'      => $rule['title'],
			'type'       => $rule['type'],
			'amount'     => $rule['amount'],
			'off'        => $off,
			'sets_price' => self::sets_price( $rule ),
		);
	}
}
