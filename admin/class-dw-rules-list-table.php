<?php
/**
 * The Rules list table: drag-to-reorder priority, status toggle, and the
 * usual row actions. No pagination — rules are few (dozens) by design.
 *
 * @package DiscountWise
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

class DiscountWise_Rules_List_Table extends WP_List_Table {

	/** @var DiscountWise_Rules_Repository */
	private $repository;

	public function __construct( DiscountWise_Rules_Repository $repository ) {
		parent::__construct(
			array(
				'singular' => 'dw_rule',
				'plural'   => 'discountwise_rules',
				'ajax'     => false,
			)
		);
		$this->repository = $repository;
	}

	/** @return array<string,string> */
	public function get_columns() {
		return array(
			'priority' => __( 'Priority', 'discountwise' ),
			'title'    => __( 'Rule', 'discountwise' ),
			'discount' => __( 'Discount', 'discountwise' ),
			'scope'    => __( 'Applies to', 'discountwise' ),
			'schedule' => __( 'Schedule', 'discountwise' ),
			'status'   => __( 'Status', 'discountwise' ),
		);
	}

	public function prepare_items() {
		$this->_column_headers = array( $this->get_columns(), array(), array() );
		$this->items           = $this->repository->all();
	}

	/** Empty state. */
	public function no_items() {
		printf(
			'%s <a href="%s">%s</a>',
			esc_html__( 'No discount rules yet.', 'discountwise' ),
			esc_url( admin_url( 'admin.php?page=discountwise-add-rule' ) ),
			esc_html__( 'Create your first rule', 'discountwise' )
		);
	}

	/**
	 * Row wrapper carries the rule id for the drag-to-reorder JS.
	 *
	 * @param array $item Rule row.
	 */
	public function single_row( $item ) {
		printf( '<tr data-rule-id="%d">', (int) $item['id'] );
		$this->single_row_columns( $item );
		echo '</tr>';
	}

	/**
	 * @param array $item Rule row.
	 */
	public function column_priority( $item ) {
		return '<span class="dw-drag dashicons dashicons-menu" title="' . esc_attr__( 'Drag to reorder', 'discountwise' ) . '"></span>'
			. '<span class="dw-priority-value">' . (int) $item['priority'] . '</span>';
	}

	/**
	 * Title + row actions.
	 *
	 * @param array $item Rule row.
	 */
	public function column_title( $item ) {
		$id       = (int) $item['id'];
		$edit_url = admin_url( 'admin.php?page=discountwise-add-rule&rule=' . $id );

		$action_url = function ( $task ) use ( $id ) {
			return wp_nonce_url(
				admin_url( 'admin-post.php?action=discountwise_rule_action&task=' . $task . '&rule=' . $id ),
				'discountwise_rule_action_' . $id
			);
		};

		$actions = array(
			'edit'      => '<a href="' . esc_url( $edit_url ) . '">' . esc_html__( 'Edit', 'discountwise' ) . '</a>',
			'toggle'    => '<a href="' . esc_url( $action_url( 'toggle' ) ) . '">'
				. ( 'enabled' === $item['status'] ? esc_html__( 'Disable', 'discountwise' ) : esc_html__( 'Enable', 'discountwise' ) ) . '</a>',
			'duplicate' => '<a href="' . esc_url( $action_url( 'duplicate' ) ) . '">' . esc_html__( 'Duplicate', 'discountwise' ) . '</a>',
			'delete'    => '<a href="' . esc_url( $action_url( 'delete' ) ) . '" class="dw-delete-rule submitdelete">' . esc_html__( 'Delete', 'discountwise' ) . '</a>',
		);

		return '<strong><a href="' . esc_url( $edit_url ) . '">' . esc_html( $item['title'] ) . '</a></strong>'
			. $this->row_actions( $actions );
	}

	/**
	 * @param array $item Rule row.
	 */
	public function column_discount( $item ) {
		$config = $item['config'];
		$amount = isset( $config['amount'] ) ? (float) $config['amount'] : 0;

		switch ( $item['type'] ) {
			case 'percentage':
				/* translators: %s: percentage value */
				return esc_html( sprintf( __( '%s%% off', 'discountwise' ), wc_format_localized_price( (string) $amount ) ) );

			case 'fixed':
				/* translators: %s: formatted price */
				return sprintf( esc_html__( '%s off', 'discountwise' ), wp_kses_post( wc_price( $amount ) ) );

			case 'fixed_price':
				/* translators: %s: formatted price */
				return sprintf( esc_html__( 'Set price: %s', 'discountwise' ), wp_kses_post( wc_price( $amount ) ) );

			case 'quantity_tiers':
				$tier_type = isset( $config['tier_type'] ) ? $config['tier_type'] : 'percentage';
				$parts     = array();
				foreach ( (array) ( isset( $config['tiers'] ) ? $config['tiers'] : array() ) as $tier ) {
					$range = isset( $tier['max'] ) && '' !== $tier['max'] && null !== $tier['max']
						? $tier['min'] . '-' . $tier['max']
						: $tier['min'] . '+';
					if ( 'price' === $tier_type ) {
						/* translators: %s: price of one piece */
						$value = sprintf( __( '%s each', 'discountwise' ), wp_strip_all_tags( wc_price( $tier['price'] ) ) );
					} else {
						$value = 'fixed' === $tier_type
							? wp_strip_all_tags( wc_price( $tier['amount'] ) )
							: $tier['amount'] . '%';
					}
					$parts[] = $range . ': ' . $value;
				}
				return esc_html( $parts ? implode( ', ', $parts ) : __( 'No tiers', 'discountwise' ) );

			case 'cart_discount':
				$threshold = isset( $config['threshold'] ) ? (float) $config['threshold'] : 0;
				$value     = isset( $config['discount_type'] ) && 'percentage' === $config['discount_type']
					? $amount . '%'
					: wp_strip_all_tags( wc_price( $amount ) );
				return esc_html(
					sprintf(
						/* translators: 1: cart subtotal threshold, 2: discount value */
						__( 'Spend %1$s → %2$s off', 'discountwise' ),
						wp_strip_all_tags( wc_price( $threshold ) ),
						$value
					)
				);

			case 'bogo':
				return esc_html(
					sprintf(
						/* translators: 1: paid quantity, 2: free quantity */
						__( 'Buy %1$d get %2$d free', 'discountwise' ),
						isset( $config['buy_qty'] ) ? (int) $config['buy_qty'] : 1,
						isset( $config['get_qty'] ) ? (int) $config['get_qty'] : 1
					)
				);
		}

		return '';
	}

	/**
	 * @param array $item Rule row.
	 */
	public function column_scope( $item ) {
		$out = $this->scope_text( $item );

		$roles = isset( $item['config']['roles'] ) ? (array) $item['config']['roles'] : array();
		if ( ! empty( $roles ) ) {
			$out .= '<br><span class="dw-muted">' . esc_html(
				/* translators: %s: comma-separated role list */
				sprintf( __( 'Roles: %s', 'discountwise' ), implode( ', ', array_map( 'sanitize_text_field', $roles ) ) )
			) . '</span>';
		}

		return $out;
	}

	/**
	 * @param array $item Rule row.
	 * @return string Escaped scope summary.
	 */
	private function scope_text( $item ) {
		if ( 'cart_discount' === $item['type'] ) {
			return esc_html__( 'Cart', 'discountwise' );
		}

		$scope = isset( $item['config']['scope'] ) ? $item['config']['scope'] : 'storewide';

		if ( 'products' === $scope ) {
			$count = count( isset( $item['config']['product_ids'] ) ? (array) $item['config']['product_ids'] : array() );
			/* translators: %d: number of products */
			return esc_html( sprintf( _n( '%d product', '%d products', $count, 'discountwise' ), $count ) );
		}

		if ( 'categories' === $scope ) {
			$ids   = isset( $item['config']['category_ids'] ) ? array_map( 'intval', (array) $item['config']['category_ids'] ) : array();
			$names = array();
			foreach ( $ids as $term_id ) {
				$term = get_term( $term_id, 'product_cat' );
				if ( $term && ! is_wp_error( $term ) ) {
					$names[] = $term->name;
				}
			}
			return esc_html( $names ? implode( ', ', $names ) : __( 'Categories', 'discountwise' ) );
		}

		return esc_html__( 'Whole store', 'discountwise' );
	}

	/**
	 * @param array $item Rule row.
	 */
	public function column_schedule( $item ) {
		$format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		$from   = $item['date_from'] ? date_i18n( $format, strtotime( get_date_from_gmt( $item['date_from'] ) ) ) : '';
		$to     = $item['date_to'] ? date_i18n( $format, strtotime( get_date_from_gmt( $item['date_to'] ) ) ) : '';

		if ( ! $from && ! $to ) {
			return '<span class="dw-muted">' . esc_html__( 'Always active', 'discountwise' ) . '</span>';
		}
		if ( $from && $to ) {
			/* translators: 1: start date, 2: end date */
			return esc_html( sprintf( __( '%1$s to %2$s', 'discountwise' ), $from, $to ) );
		}
		if ( $from ) {
			/* translators: %s: start date */
			return esc_html( sprintf( __( 'From %s', 'discountwise' ), $from ) );
		}
		/* translators: %s: end date */
		return esc_html( sprintf( __( 'Until %s', 'discountwise' ), $to ) );
	}

	/**
	 * @param array $item Rule row.
	 */
	public function column_status( $item ) {
		if ( 'enabled' === $item['status'] ) {
			return '<span class="dw-badge dw-badge-on">' . esc_html__( 'Enabled', 'discountwise' ) . '</span>';
		}
		return '<span class="dw-badge dw-badge-off">' . esc_html__( 'Disabled', 'discountwise' ) . '</span>';
	}

	/**
	 * @param array  $item        Rule row.
	 * @param string $column_name Column id.
	 */
	public function column_default( $item, $column_name ) {
		return '';
	}
}
