<?php
/**
 * Rules storage and the compiled active ruleset.
 *
 * Storage is ONE custom table ({prefix}dw_rules); loading the active rules
 * is ONE indexed query. The compiled ruleset is cached in the object cache
 * AND a transient, and is invalidated by:
 *   - any rule write (insert/update/delete/duplicate/status/priority)
 *   - a settings change (stacking mode)
 *   - crossing the next schedule boundary (on-read timestamp check)
 *
 * Dates are stored as UTC DATETIMEs; the admin form converts from the
 * site timezone with get_gmt_from_date().
 *
 * @package DiscountWise
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DiscountWise_Rules_Repository {

	const CACHE_GROUP   = 'discountwise';
	const CACHE_KEY     = 'dw_compiled_ruleset';
	const TRANSIENT_KEY = 'discountwise_compiled_rules';

	/** @var string[] Supported rule types. The first four affect product
	 *  prices (engine); cart_discount and bogo are applied by DiscountWise_Cart. */
	const TYPES = array( 'percentage', 'fixed', 'quantity_tiers', 'fixed_price', 'cart_discount', 'bogo' );

	/** @var string[] Types the price engine evaluates. */
	const PRICE_TYPES = array( 'percentage', 'fixed', 'quantity_tiers', 'fixed_price' );

	/** @var string[] */
	const SCOPES = array( 'storewide', 'products', 'categories' );

	/** @var string[] */
	const STATUSES = array( 'enabled', 'disabled' );

	/** @var array|null Request-level compiled ruleset. */
	private $compiled = null;

	/** @return string */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'discountwise_rules';
	}

	/* ---------------------------------------------------------------------
	 * CRUD (all writes bump the ruleset version)
	 * ------------------------------------------------------------------ */

	/**
	 * @param array $data title, type, status, priority, config (array),
	 *                    date_from/date_to (UTC 'Y-m-d H:i:s' or null).
	 * @return int New rule id, 0 on failure.
	 */
	public function insert( array $data ) {
		global $wpdb;

		$now = current_time( 'mysql', true );

		$inserted = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			self::table(),
			array(
				'title'          => isset( $data['title'] ) ? $data['title'] : '',
				'type'           => $this->whitelist( isset( $data['type'] ) ? $data['type'] : '', self::TYPES, 'percentage' ),
				'status'         => $this->whitelist( isset( $data['status'] ) ? $data['status'] : '', self::STATUSES, 'enabled' ),
				'priority'       => isset( $data['priority'] ) ? (int) $data['priority'] : 10,
				'config'         => wp_json_encode( isset( $data['config'] ) ? (array) $data['config'] : array() ),
				'date_from'      => isset( $data['date_from'] ) ? $data['date_from'] : null,
				'date_to'        => isset( $data['date_to'] ) ? $data['date_to'] : null,
				'schema_version' => 1,
				'created_at'     => $now,
				'updated_at'     => $now,
			)
		);

		if ( false === $inserted ) {
			return 0;
		}

		// Capture the new row id BEFORE bump_version(): its update_option() can
		// create a fresh wp_options row, and that write would overwrite
		// $wpdb->insert_id (LAST_INSERT_ID is per-connection, not per-table).
		$new_id = (int) $wpdb->insert_id;
		$this->bump_version();
		return $new_id;
	}

	/**
	 * Partial update; only known keys are written.
	 *
	 * @param int   $id   Rule id.
	 * @param array $data Same keys as insert().
	 * @return bool
	 */
	public function update( $id, array $data ) {
		global $wpdb;

		$fields = array( 'updated_at' => current_time( 'mysql', true ) );

		if ( array_key_exists( 'title', $data ) ) {
			$fields['title'] = $data['title'];
		}
		if ( array_key_exists( 'type', $data ) ) {
			$fields['type'] = $this->whitelist( $data['type'], self::TYPES, 'percentage' );
		}
		if ( array_key_exists( 'status', $data ) ) {
			$fields['status'] = $this->whitelist( $data['status'], self::STATUSES, 'enabled' );
		}
		if ( array_key_exists( 'priority', $data ) ) {
			$fields['priority'] = (int) $data['priority'];
		}
		if ( array_key_exists( 'config', $data ) ) {
			$fields['config'] = wp_json_encode( (array) $data['config'] );
		}
		if ( array_key_exists( 'date_from', $data ) ) {
			$fields['date_from'] = $data['date_from'];
		}
		if ( array_key_exists( 'date_to', $data ) ) {
			$fields['date_to'] = $data['date_to'];
		}

		$result = $wpdb->update( self::table(), $fields, array( 'id' => (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		if ( false === $result ) {
			return false;
		}

		$this->bump_version();
		return true;
	}

	/**
	 * @param int $id Rule id.
	 * @return bool
	 */
	public function delete( $id ) {
		global $wpdb;

		$result = $wpdb->delete( self::table(), array( 'id' => (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		if ( $result ) {
			$this->bump_version();
		}
		return (bool) $result;
	}

	/**
	 * @param int $id Rule id.
	 * @return array|null Row with decoded config.
	 */
	public function get( $id ) {
		global $wpdb;

		$table = self::table();
		$row   = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table from $wpdb->prefix + literal; id is prepared.
			$wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", (int) $id ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table from prefix + literal.
			ARRAY_A
		);

		return $row ? $this->decode_row( $row ) : null;
	}

	/**
	 * Every rule, for the admin list. Rules are few (dozens) by design.
	 *
	 * @return array[]
	 */
	public function all() {
		global $wpdb;

		$table = self::table();
		$rows  = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table from $wpdb->prefix + literal.
			"SELECT * FROM {$table} ORDER BY priority ASC, id ASC", // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- no user input; table from prefix + literal.
			ARRAY_A
		);

		return array_map( array( $this, 'decode_row' ), (array) $rows );
	}

	/**
	 * Duplicate a rule. The copy starts DISABLED so a live discount is
	 * never silently doubled.
	 *
	 * @param int $id Source rule id.
	 * @return int New rule id, 0 on failure.
	 */
	public function duplicate( $id ) {
		$rule = $this->get( $id );
		if ( ! $rule ) {
			return 0;
		}

		return $this->insert(
			array(
				/* translators: %s: original rule title */
				'title'     => sprintf( __( '%s (copy)', 'discountwise' ), $rule['title'] ),
				'type'      => $rule['type'],
				'status'    => 'disabled',
				'priority'  => (int) $rule['priority'] + 1,
				'config'    => $rule['config'],
				'date_from' => $rule['date_from'],
				'date_to'   => $rule['date_to'],
			)
		);
	}

	/**
	 * @param int    $id     Rule id.
	 * @param string $status 'enabled' | 'disabled'.
	 * @return bool
	 */
	public function set_status( $id, $status ) {
		return $this->update( $id, array( 'status' => $status ) );
	}

	/**
	 * Persist a drag-and-drop order: position * 10 becomes the priority.
	 *
	 * @param int[] $ordered_ids Rule ids in their new order.
	 */
	public function set_priorities( array $ordered_ids ) {
		global $wpdb;

		foreach ( array_values( $ordered_ids ) as $index => $rule_id ) {
			$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				self::table(),
				array(
					'priority'   => ( $index + 1 ) * 10,
					'updated_at' => current_time( 'mysql', true ),
				),
				array( 'id' => (int) $rule_id )
			);
		}

		$this->bump_version();
	}

	/* ---------------------------------------------------------------------
	 * Compiled ruleset + caching
	 * ------------------------------------------------------------------ */

	/**
	 * The compiled active ruleset for the pricing engine. Loaded at most
	 * once per request; backed by object cache + transient across requests.
	 *
	 * @return array {rules_version, built_at, next_boundary, mode, rules[]}
	 */
	public function compiled_ruleset() {
		if ( null !== $this->compiled ) {
			return $this->compiled;
		}

		$blob = wp_cache_get( self::CACHE_KEY, self::CACHE_GROUP );

		if ( ! $this->blob_valid( $blob ) ) {
			$blob = get_transient( self::TRANSIENT_KEY );
		}

		if ( ! $this->blob_valid( $blob ) ) {
			$blob = $this->build_compiled_ruleset();
			$this->store_blob( $blob );
		}

		$this->compiled = $blob;
		return $blob;
	}

	/** @return int */
	public function rules_version() {
		return (int) get_option( 'discountwise_rules_version', 1 );
	}

	/**
	 * Invalidate every cache layer after a rules/settings write.
	 */
	public function bump_version() {
		update_option( 'discountwise_rules_version', $this->rules_version() + 1, true );
		self::flush_compiled_cache();
		$this->compiled = null;

		/**
		 * Fires after the active ruleset changed (pricing layer drops its
		 * per-request memo on this).
		 */
		do_action( 'discountwise_rules_changed' );
	}

	/**
	 * Drop the cross-request caches.
	 */
	public static function flush_compiled_cache() {
		wp_cache_delete( self::CACHE_KEY, self::CACHE_GROUP );
		delete_transient( self::TRANSIENT_KEY );
	}

	/**
	 * @param mixed $blob Candidate cached blob.
	 * @return bool Still trustworthy: same rules version, has every
	 *              partition this code version expects, schedule boundary
	 *              not yet crossed (the "on-read timestamp check").
	 */
	private function blob_valid( $blob ) {
		if ( ! is_array( $blob ) || ! isset( $blob['rules_version'], $blob['rules'], $blob['cart_rules'], $blob['bogo_rules'] ) ) {
			return false;
		}
		if ( (int) $blob['rules_version'] !== $this->rules_version() ) {
			return false;
		}
		if ( ! empty( $blob['next_boundary'] ) && time() >= (int) $blob['next_boundary'] ) {
			return false;
		}
		return true;
	}

	/**
	 * ONE indexed query, then pure-PHP normalization for the engine.
	 *
	 * @return array
	 */
	private function build_compiled_ruleset() {
		global $wpdb;

		$table = self::table();
		$rows  = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table from $wpdb->prefix + literal; status is prepared.
			$wpdb->prepare(
				"SELECT id, title, type, priority, config, date_from, date_to FROM {$table} WHERE status = %s ORDER BY priority ASC, id ASC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table from prefix + literal.
				'enabled'
			),
			ARRAY_A
		);

		$now        = time();
		$rules      = array();
		$cart_rules = array();
		$bogo_rules = array();
		$boundary   = null;

		foreach ( (array) $rows as $row ) {
			$rule = $this->compile_rule( $row );
			if ( null === $rule ) {
				continue;
			}

			foreach ( array( $rule['from'], $rule['to'] ) as $edge ) {
				if ( $edge && $edge > $now && ( null === $boundary || $edge < $boundary ) ) {
					$boundary = $edge;
				}
			}

			if ( 'cart_discount' === $rule['type'] ) {
				$cart_rules[] = $rule;
			} elseif ( 'bogo' === $rule['type'] ) {
				$bogo_rules[] = $rule;
			} else {
				$rules[] = $rule;
			}
		}

		$settings = get_option( 'discountwise_settings', array() );
		$mode     = isset( $settings['stacking_mode'] ) ? $settings['stacking_mode'] : 'apply_all';
		$mode     = in_array( $mode, array( 'apply_all', 'apply_first', 'apply_biggest' ), true ) ? $mode : 'apply_all';

		return array(
			'rules_version' => $this->rules_version(),
			'built_at'      => $now,
			'next_boundary' => $boundary,
			'mode'          => $mode,
			'rules'         => $rules,
			'cart_rules'    => $cart_rules,
			'bogo_rules'    => $bogo_rules,
		);
	}

	/**
	 * Persist a freshly built blob to both cache layers. The transient
	 * expires at the next schedule boundary so a stale window can never
	 * outlive an opcode/object-cache flush.
	 *
	 * @param array $blob Compiled ruleset.
	 */
	private function store_blob( array $blob ) {
		$ttl = 12 * HOUR_IN_SECONDS;
		if ( ! empty( $blob['next_boundary'] ) ) {
			$ttl = max( MINUTE_IN_SECONDS, min( $ttl, (int) $blob['next_boundary'] - time() ) );
		}

		wp_cache_set( self::CACHE_KEY, $blob, self::CACHE_GROUP, $ttl );
		set_transient( self::TRANSIENT_KEY, $blob, $ttl );
	}

	/**
	 * Normalize one DB row into the engine's plain-array shape. Every
	 * compiled rule carries the FULL key set (empty defaults) so consumers
	 * never hit undefined indexes.
	 *
	 * @param array $row Raw row.
	 * @return array|null Null when the rule cannot apply (bad config).
	 */
	private function compile_rule( array $row ) {
		$config = json_decode( isset( $row['config'] ) ? (string) $row['config'] : '', true );
		$config = is_array( $config ) ? $config : array();

		$type = $this->whitelist( $row['type'], self::TYPES, '' );
		if ( '' === $type ) {
			return null;
		}

		// cart_discount has no product scope; everything else must have a valid one.
		$scope = isset( $config['scope'] ) ? $config['scope'] : 'storewide';
		if ( 'cart_discount' === $type ) {
			$scope = 'storewide';
		} elseif ( ! in_array( $scope, self::SCOPES, true ) ) {
			return null;
		}

		$product_ids  = isset( $config['product_ids'] ) ? array_map( 'intval', (array) $config['product_ids'] ) : array();
		$category_ids = isset( $config['category_ids'] ) ? array_map( 'intval', (array) $config['category_ids'] ) : array();

		if ( 'products' === $scope && empty( $product_ids ) ) {
			return null;
		}
		if ( 'categories' === $scope && empty( $category_ids ) ) {
			return null;
		}

		$roles = isset( $config['roles'] ) ? array_values( array_filter( array_map( 'sanitize_key', (array) $config['roles'] ) ) ) : array();

		$rule = array(
			'id'            => (int) $row['id'],
			'title'         => (string) $row['title'],
			'type'          => $type,
			'priority'      => (int) $row['priority'],
			'scope'         => $scope,
			'product_ids'   => array_fill_keys( $product_ids, true ), // id => true for O(1) lookups.
			'category_ids'  => $category_ids,
			'roles'         => $roles,
			'amount'        => 0.0,
			'tiers'         => array(),
			'tier_type'     => 'percentage',
			'threshold'     => 0.0,
			'discount_type' => 'fixed',
			'label'         => '',
			'buy_qty'       => 0,
			'get_qty'       => 0,
			'from'          => ! empty( $row['date_from'] ) ? strtotime( $row['date_from'] . ' UTC' ) : null,
			'to'            => ! empty( $row['date_to'] ) ? strtotime( $row['date_to'] . ' UTC' ) : null,
		);

		$amount = isset( $config['amount'] ) ? max( 0.0, (float) $config['amount'] ) : 0.0;

		switch ( $type ) {
			case 'percentage':
				if ( $amount <= 0 ) {
					return null;
				}
				$rule['amount'] = min( 100.0, $amount );
				break;

			case 'fixed':
			case 'fixed_price':
				if ( $amount <= 0 ) {
					return null;
				}
				$rule['amount'] = $amount;
				break;

			case 'quantity_tiers':
				$tier_type = $this->whitelist( isset( $config['tier_type'] ) ? $config['tier_type'] : '', array( 'percentage', 'fixed', 'price' ), 'percentage' );
				// A set price ("$9 each") has a key of its own: a DiscountWise from
				// before set prices reads only "amount", and must not take 9% off.
				$number = 'price' === $tier_type ? 'price' : 'amount';
				$tiers  = array();
				foreach ( (array) ( isset( $config['tiers'] ) ? $config['tiers'] : array() ) as $tier ) {
					$min = isset( $tier['min'] ) ? max( 1, (int) $tier['min'] ) : 0;
					$max = isset( $tier['max'] ) && '' !== $tier['max'] && null !== $tier['max'] ? max( $min, (int) $tier['max'] ) : null;
					$amt = isset( $tier[ $number ] ) ? max( 0.0, (float) $tier[ $number ] ) : 0.0;
					if ( 'percentage' === $tier_type ) {
						$amt = min( 100.0, $amt );
					}
					if ( $min < 1 || $amt <= 0 ) {
						continue;
					}
					$tiers[] = array(
						'min'    => $min,
						'max'    => $max,
						'amount' => 'amount' === $number ? $amt : 0.0,
						'price'  => 'price' === $number ? $amt : null,
					);
				}
				if ( empty( $tiers ) ) {
					return null;
				}
				usort(
					$tiers,
					function ( $a, $b ) {
						return $a['min'] <=> $b['min'];
					}
				);
				$rule['tiers']     = $tiers;
				$rule['tier_type'] = $tier_type;
				break;

			case 'cart_discount':
				if ( $amount <= 0 ) {
					return null;
				}
				$discount_type = isset( $config['discount_type'] ) && 'percentage' === $config['discount_type'] ? 'percentage' : 'fixed';
				if ( 'percentage' === $discount_type ) {
					$amount = min( 100.0, $amount );
				}
				$rule['amount']        = $amount;
				$rule['discount_type'] = $discount_type;
				$rule['threshold']     = isset( $config['threshold'] ) ? max( 0.0, (float) $config['threshold'] ) : 0.0;
				$rule['label']         = isset( $config['label'] ) ? (string) $config['label'] : '';
				break;

			case 'bogo':
				$rule['buy_qty'] = isset( $config['buy_qty'] ) ? max( 1, (int) $config['buy_qty'] ) : 0;
				$rule['get_qty'] = isset( $config['get_qty'] ) ? max( 1, (int) $config['get_qty'] ) : 0;
				if ( $rule['buy_qty'] < 1 || $rule['get_qty'] < 1 ) {
					return null;
				}
				break;
		}

		return $rule;
	}

	/**
	 * @param array $row Raw row.
	 * @return array Row with decoded config + int casts.
	 */
	private function decode_row( array $row ) {
		$config        = json_decode( isset( $row['config'] ) ? (string) $row['config'] : '', true );
		$row['config'] = is_array( $config ) ? $config : array();
		$row['id']     = (int) $row['id'];
		$row['priority'] = (int) $row['priority'];
		return $row;
	}

	/**
	 * @param string   $value   Candidate.
	 * @param string[] $allowed Whitelist.
	 * @param string   $default Fallback.
	 * @return string
	 */
	private function whitelist( $value, array $allowed, $default ) {
		return in_array( $value, $allowed, true ) ? $value : $default;
	}
}
