<?php
/**
 * Admin wiring: menu, screens, action handlers, assets.
 *
 * Security baseline (build plan): every action checks a nonce AND the
 * manage_woocommerce capability; input is sanitized on arrival.
 *
 * @package DiscountWise
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DiscountWise_Admin {

	/** @var DiscountWise_Plugin */
	private $plugin;

	/** @var DiscountWise_Admin_Rule_Form */
	private $form;

	/** @var DiscountWise_Admin_Tester */
	private $tester;

	/** @var DiscountWise_Admin_Templates */
	private $templates;

	/** @var DiscountWise_Admin_Tools */
	private $tools;

	public function __construct( DiscountWise_Plugin $plugin ) {
		$this->plugin    = $plugin;
		$this->form      = new DiscountWise_Admin_Rule_Form( $plugin );
		$this->tester    = new DiscountWise_Admin_Tester( $plugin );
		$this->templates = new DiscountWise_Admin_Templates( $plugin );
		$this->tools     = new DiscountWise_Admin_Tools( $plugin );
	}

	/**
	 * Hook everything admin. Called from the container (admin requests only).
	 */
	public function register() {
		// Priority 9: the top-level menu must exist before the core
		// Settings_Page attaches its submenu at priority 10.
		add_action( 'admin_menu', array( $this, 'register_menu' ), 9 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );

		add_action( 'admin_post_discountwise_save_rule', array( $this->form, 'handle_save' ) );
		add_action( 'admin_post_discountwise_rule_action', array( $this, 'handle_rule_action' ) );
		add_action( 'wp_ajax_discountwise_save_priorities', array( $this, 'ajax_save_priorities' ) );
		add_action( 'wp_ajax_discountwise_toggle_rule', array( $this, 'ajax_toggle_rule' ) );

		add_filter( 'plugin_action_links_' . plugin_basename( DISCOUNTWISE_PLUGIN_FILE ), array( $this, 'plugin_action_links' ) );
	}

	/**
	 * Plugins screen: Settings first, Upgrade to Pro last.
	 *
	 * @param array $links Existing row links.
	 * @return array
	 */
	public function plugin_action_links( $links ) {
		array_unshift(
			$links,
			sprintf(
				'<a href="%s">%s</a>',
				esc_url( admin_url( 'admin.php?page=discountwise-settings' ) ),
				esc_html__( 'Settings', 'discountwise' )
			)
		);

		$links[] = sprintf(
			'<a href="%s" target="_blank" rel="noopener noreferrer" style="color:#0066FF;font-weight:600;">%s</a>',
			esc_url( DiscountWise_Plugin::pro_url( 'plugins-screen' ) ),
			esc_html__( 'Upgrade to Pro', 'discountwise' )
		);

		return $links;
	}

	/**
	 * Top-level DiscountWise menu + Rules / Add New submenus.
	 */
	public function register_menu() {
		add_menu_page(
			__( 'DiscountWise', 'discountwise' ),
			__( 'DiscountWise', 'discountwise' ),
			'manage_woocommerce',
			'discountwise',
			array( $this, 'render_rules_page' ),
			'dashicons-tag',
			56
		);

		add_submenu_page(
			'discountwise',
			__( 'Discount Rules', 'discountwise' ),
			__( 'Rules', 'discountwise' ),
			'manage_woocommerce',
			'discountwise',
			array( $this, 'render_rules_page' )
		);

		add_submenu_page(
			'discountwise',
			__( 'Add Discount Rule', 'discountwise' ),
			__( 'Add New', 'discountwise' ),
			'manage_woocommerce',
			'discountwise-add-rule',
			array( $this->form, 'render' )
		);

		add_submenu_page(
			'discountwise',
			__( 'Discount Templates', 'discountwise' ),
			__( 'Templates', 'discountwise' ),
			'manage_woocommerce',
			'discountwise-templates',
			array( $this->templates, 'render' )
		);

		add_submenu_page(
			'discountwise',
			__( 'Why this price?', 'discountwise' ),
			__( 'Why this price?', 'discountwise' ),
			'manage_woocommerce',
			'discountwise-why',
			array( $this->tester, 'render' )
		);

		// DiscountWise Pro's two pages, where Pro has them, marked Pro in the menu.
		$pro_tag = ' <span class="dw-menu-pro" style="display:inline-block;margin-left:2px;padding:0 6px;border-radius:9px;background:#2271b1;color:#fff;font-size:10px;font-weight:600;line-height:17px;vertical-align:1px;">'
			. esc_html__( 'Pro', 'discountwise' ) . '</span>';

		add_submenu_page(
			'discountwise',
			__( 'Reports', 'discountwise' ),
			__( 'Reports', 'discountwise' ) . $pro_tag,
			'manage_woocommerce',
			'discountwise-reports',
			array( $this->tools, 'render_reports' )
		);

		add_submenu_page(
			'discountwise',
			__( 'Import / Export', 'discountwise' ),
			__( 'Import / Export', 'discountwise' ) . $pro_tag,
			'manage_woocommerce',
			'discountwise-tools',
			array( $this->tools, 'render' )
		);
	}

	/**
	 * The Rules list screen.
	 */
	public function render_rules_page() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		$rules   = $this->plugin->repository->all();
		$add_url = admin_url( 'admin.php?page=discountwise-add-rule' );
		?>
		<div class="wrap dw-rules-wrap dw-cards-ui">
			<div class="dw-page-head">
				<h1 class="wp-heading-inline"><?php esc_html_e( 'Discounts', 'discountwise' ); ?></h1>
				<a href="<?php echo esc_url( $add_url ); ?>" class="button button-primary dw-add-btn">
					<span class="dashicons dashicons-plus-alt2" aria-hidden="true"></span> <?php esc_html_e( 'Add discount', 'discountwise' ); ?>
				</a>
			</div>

			<?php if ( empty( $rules ) ) : ?>
				<?php $this->render_empty_state(); ?>
			<?php else : ?>
				<p class="dw-mode-hint">
					<?php
					printf(
						wp_kses(
							/* translators: %s: settings page URL */
							__( 'Use the switch to turn a discount on or off. Drag to reorder. <a href="%s">Settings</a> control how several discounts combine.', 'discountwise' ),
							array( 'a' => array( 'href' => array() ) )
						),
						esc_url( admin_url( 'admin.php?page=discountwise-settings' ) )
					);
					?>
				</p>
				<div class="dw-card-list" id="dw-card-list">
					<?php
					foreach ( $rules as $rule ) {
						$this->render_rule_card( $rule );
					}
					?>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * One discount as a friendly card.
	 *
	 * @param array $rule Rule row.
	 */
	private function render_rule_card( $rule ) {
		$enabled  = 'enabled' === $rule['status'];
		$icon     = $this->rule_icon( $rule['type'] );
		$edit_url = admin_url( 'admin.php?page=discountwise-add-rule&rule=' . (int) $rule['id'] );
		$nonce    = wp_create_nonce( 'discountwise_rule_action_' . $rule['id'] );
		$dup_url  = wp_nonce_url( admin_url( 'admin-post.php?action=discountwise_rule_action&task=duplicate&rule=' . $rule['id'] ), 'discountwise_rule_action_' . $rule['id'] );
		$del_url  = wp_nonce_url( admin_url( 'admin-post.php?action=discountwise_rule_action&task=delete&rule=' . $rule['id'] ), 'discountwise_rule_action_' . $rule['id'] );
		?>
		<div class="dw-card<?php echo $enabled ? '' : ' is-off'; ?>" data-rule-id="<?php echo (int) $rule['id']; ?>">
			<span class="dw-drag dashicons dashicons-menu" title="<?php esc_attr_e( 'Drag to reorder', 'discountwise' ); ?>" aria-hidden="true"></span>
			<div class="dw-card-icon dw-icon-<?php echo esc_attr( $icon['color'] ); ?>">
				<span class="dashicons <?php echo esc_attr( $icon['dashicon'] ); ?>" aria-hidden="true"></span>
			</div>
			<div class="dw-card-body">
				<div class="dw-card-title"><?php echo esc_html( $rule['title'] ); ?></div>
				<div class="dw-card-desc"><?php echo esc_html( $this->rule_summary( $rule ) ); ?></div>
				<div class="dw-card-meta"><?php echo wp_kses_post( $this->rule_chips( $rule ) ); ?></div>
			</div>
			<div class="dw-card-actions">
				<button type="button" class="dw-toggle<?php echo $enabled ? ' is-on' : ''; ?>"
					data-rule-id="<?php echo (int) $rule['id']; ?>" data-nonce="<?php echo esc_attr( $nonce ); ?>"
					aria-pressed="<?php echo $enabled ? 'true' : 'false'; ?>"
					aria-label="<?php esc_attr_e( 'Turn discount on or off', 'discountwise' ); ?>">
					<span class="dw-toggle-knob"></span>
				</button>
				<a href="<?php echo esc_url( $edit_url ); ?>" class="button dw-edit-btn"><?php esc_html_e( 'Edit', 'discountwise' ); ?></a>
				<details class="dw-menu">
					<summary aria-label="<?php esc_attr_e( 'More options', 'discountwise' ); ?>"><span class="dashicons dashicons-ellipsis" aria-hidden="true"></span></summary>
					<div class="dw-menu-pop">
						<a href="<?php echo esc_url( $dup_url ); ?>"><span class="dashicons dashicons-admin-page" aria-hidden="true"></span> <?php esc_html_e( 'Duplicate', 'discountwise' ); ?></a>
						<a href="<?php echo esc_url( $del_url ); ?>" class="dw-del dw-delete-rule"><span class="dashicons dashicons-trash" aria-hidden="true"></span> <?php esc_html_e( 'Delete', 'discountwise' ); ?></a>
					</div>
				</details>
			</div>
		</div>
		<?php
	}

	/**
	 * Friendly empty state when there are no discounts yet.
	 */
	private function render_empty_state() {
		?>
		<div class="dw-empty">
			<span class="dashicons dashicons-tag" aria-hidden="true"></span>
			<h2><?php esc_html_e( 'No discounts yet', 'discountwise' ); ?></h2>
			<p><?php esc_html_e( 'Create your first discount, or start from a ready-made template.', 'discountwise' ); ?></p>
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=discountwise-add-rule' ) ); ?>" class="button button-primary"><?php esc_html_e( 'Add discount', 'discountwise' ); ?></a>
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=discountwise-templates' ) ); ?>" class="button"><?php esc_html_e( 'Browse templates', 'discountwise' ); ?></a>
		</div>
		<?php
	}

	/**
	 * Dashicon + colour for a rule type.
	 *
	 * @param string $type Rule type.
	 * @return array {dashicon, color}
	 */
	private function rule_icon( $type ) {
		$map = array(
			'percentage'     => array( 'dashicons-tag', 'blue' ),
			'fixed'          => array( 'dashicons-money-alt', 'blue' ),
			'fixed_price'    => array( 'dashicons-tag', 'blue' ),
			'quantity_tiers' => array( 'dashicons-screenoptions', 'green' ),
			'cart_discount'  => array( 'dashicons-cart', 'purple' ),
			'bogo'           => array( 'dashicons-products', 'amber' ),
		);
		$m = isset( $map[ $type ] ) ? $map[ $type ] : $map['percentage'];
		return array(
			'dashicon' => $m[0],
			'color'    => $m[1],
		);
	}

	/**
	 * Plain-English, one-sentence summary of what a rule does.
	 *
	 * @param array $rule Rule row.
	 * @return string
	 */
	private function rule_summary( $rule ) {
		$config = is_array( $rule['config'] ) ? $rule['config'] : array();
		$amount = isset( $config['amount'] ) ? (float) $config['amount'] : 0;

		switch ( $rule['type'] ) {
			case 'percentage':
				/* translators: %s: percentage */
				return sprintf( __( '%s%% off the price.', 'discountwise' ), $this->format_number( $amount ) );

			case 'fixed':
				/* translators: %s: money amount */
				return sprintf( __( '%s off each item.', 'discountwise' ), wp_strip_all_tags( wc_price( $amount ) ) );

			case 'fixed_price':
				/* translators: %s: money amount */
				return sprintf( __( 'Sets the price to %s.', 'discountwise' ), wp_strip_all_tags( wc_price( $amount ) ) );

			case 'quantity_tiers':
				return __( 'Buy more, pay less.', 'discountwise' ) . ' ' . $this->tiers_text( $config );

			case 'cart_discount':
				$threshold = isset( $config['threshold'] ) ? (float) $config['threshold'] : 0;
				$value     = ( isset( $config['discount_type'] ) && 'percentage' === $config['discount_type'] )
					? $this->format_number( $amount ) . '%'
					: wp_strip_all_tags( wc_price( $amount ) );
				/* translators: 1: cart subtotal threshold, 2: discount value */
				return sprintf( __( 'Spend %1$s, take %2$s off the cart.', 'discountwise' ), wp_strip_all_tags( wc_price( $threshold ) ), $value );

			case 'bogo':
				return sprintf(
					/* translators: 1: buy quantity, 2: free quantity */
					__( 'Buy %1$d, get %2$d of the same product free.', 'discountwise' ),
					isset( $config['buy_qty'] ) ? (int) $config['buy_qty'] : 1,
					isset( $config['get_qty'] ) ? (int) $config['get_qty'] : 1
				);
		}

		return '';
	}

	/**
	 * Compact quantity-tier phrase, e.g. "3 to 9 save 10%, 10+ save 20%" or
	 * "3 to 9 at $10.00 each, 10+ at $9.00 each".
	 *
	 * @param array $config Rule config.
	 * @return string
	 */
	private function tiers_text( $config ) {
		$tier_type = isset( $config['tier_type'] ) ? $config['tier_type'] : 'percentage';
		$parts     = array();

		foreach ( (array) ( isset( $config['tiers'] ) ? $config['tiers'] : array() ) as $tier ) {
			$has_max = isset( $tier['max'] ) && '' !== $tier['max'] && null !== $tier['max'];
			$range   = $has_max
				/* translators: 1: from quantity, 2: to quantity */
				? sprintf( __( '%1$d to %2$d', 'discountwise' ), (int) $tier['min'], (int) $tier['max'] )
				/* translators: %d: minimum quantity */
				: sprintf( __( '%d+', 'discountwise' ), (int) $tier['min'] );
			if ( 'price' === $tier_type ) {
				/* translators: 1: quantity range, 2: price of one piece */
				$parts[] = sprintf( __( '%1$s at %2$s each', 'discountwise' ), $range, wp_strip_all_tags( wc_price( $tier['price'] ) ) );
				continue;
			}
			$value   = 'fixed' === $tier_type
				? wp_strip_all_tags( wc_price( $tier['amount'] ) )
				: $this->format_number( $tier['amount'] ) . '%';
			/* translators: 1: quantity range, 2: discount value */
			$parts[] = sprintf( __( '%1$s save %2$s', 'discountwise' ), $range, $value );
		}

		return implode( ', ', $parts );
	}

	/**
	 * Scope / role / schedule chips for a card.
	 *
	 * @param array $rule Rule row.
	 * @return string Escaped chip HTML.
	 */
	private function rule_chips( $rule ) {
		$config = is_array( $rule['config'] ) ? $rule['config'] : array();
		$chips  = array();

		if ( 'cart_discount' === $rule['type'] ) {
			$chips[] = __( 'Cart', 'discountwise' );
		} else {
			$scope = isset( $config['scope'] ) ? $config['scope'] : 'storewide';
			if ( 'products' === $scope ) {
				$count   = count( isset( $config['product_ids'] ) ? (array) $config['product_ids'] : array() );
				/* translators: %d: number of products */
				$chips[] = sprintf( _n( '%d product', '%d products', $count, 'discountwise' ), $count );
			} elseif ( 'categories' === $scope ) {
				$chips[] = $this->category_names( $config );
			} else {
				$chips[] = __( 'Whole store', 'discountwise' );
			}
		}

		$roles = isset( $config['roles'] ) ? (array) $config['roles'] : array();
		if ( ! empty( $roles ) ) {
			$names     = array();
			$role_list = wp_roles()->get_names();
			foreach ( $roles as $role ) {
				if ( 'guest' === $role ) {
					$names[] = __( 'Guests', 'discountwise' );
				} else {
					$names[] = isset( $role_list[ $role ] ) ? translate_user_role( $role_list[ $role ] ) : $role;
				}
			}
			$chips[] = implode( ', ', $names );
		}

		if ( ! empty( $rule['date_from'] ) || ! empty( $rule['date_to'] ) ) {
			$chips[] = __( 'Scheduled', 'discountwise' );
		}

		$html = '';
		foreach ( $chips as $chip ) {
			$html .= '<span class="dw-chip">' . esc_html( $chip ) . '</span>';
		}
		return $html;
	}

	/**
	 * The categories a rule is for, by name, e.g. "Candles, Mugs". Of a long list the
	 * first three are named and the rest are counted, so the card stays short.
	 *
	 * @param array $config Rule config.
	 * @return string "Categories" when none of them exists anymore.
	 */
	private function category_names( $config ) {
		$ids   = isset( $config['category_ids'] ) ? array_map( 'intval', (array) $config['category_ids'] ) : array();
		$names = array();
		foreach ( $ids as $term_id ) {
			$term = get_term( $term_id, 'product_cat' );
			if ( $term && ! is_wp_error( $term ) ) {
				$names[] = $term->name;
			}
		}

		if ( empty( $names ) ) {
			return __( 'Categories', 'discountwise' );
		}

		$first = implode( ', ', array_slice( $names, 0, 3 ) );
		$rest  = count( $names ) - 3;
		if ( $rest < 1 ) {
			return $first;
		}

		/* translators: 1: the first three category names, 2: how many more categories */
		return sprintf( _n( '%1$s and %2$d more', '%1$s and %2$d more', $rest, 'discountwise' ), $first, $rest );
	}

	/**
	 * Format a number without trailing zeros (10.00 -> "10", 12.50 -> "12.5").
	 *
	 * @param float $number Number.
	 * @return string
	 */
	private function format_number( $number ) {
		return rtrim( rtrim( number_format( (float) $number, 2, '.', '' ), '0' ), '.' );
	}

	/**
	 * AJAX: flip a discount on/off without a page reload.
	 */
	public function ajax_toggle_rule() {
		$rule_id = isset( $_POST['rule'] ) ? absint( $_POST['rule'] ) : 0;

		check_ajax_referer( 'discountwise_rule_action_' . $rule_id, 'nonce' );

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'Not allowed.', 'discountwise' ) ) );
		}

		$rule = $this->plugin->repository->get( $rule_id );
		if ( ! $rule ) {
			wp_send_json_error( array( 'message' => __( 'That discount no longer exists.', 'discountwise' ) ) );
		}

		$new_status = ( 'enabled' === $rule['status'] ) ? 'disabled' : 'enabled';
		$this->plugin->repository->set_status( $rule_id, $new_status );

		wp_send_json_success( array( 'status' => $new_status ) );
	}

	/**
	 * Toggle / duplicate / delete row actions (GET via admin-post.php).
	 */
	public function handle_rule_action() {
		$rule_id = isset( $_GET['rule'] ) ? absint( $_GET['rule'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified next line.

		check_admin_referer( 'discountwise_rule_action_' . $rule_id );

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to manage discount rules.', 'discountwise' ) );
		}

		$task     = isset( $_GET['task'] ) ? sanitize_key( wp_unslash( $_GET['task'] ) ) : '';
		$repo     = $this->plugin->repository;
		$admin_ui = $this->plugin->core->admin_ui();
		$rule     = $repo->get( $rule_id );

		if ( ! $rule ) {
			$admin_ui->notice( 'error', __( 'That rule no longer exists.', 'discountwise' ) );
			$this->redirect_to_list();
		}

		switch ( $task ) {
			case 'toggle':
				$new_status = ( 'enabled' === $rule['status'] ) ? 'disabled' : 'enabled';
				$repo->set_status( $rule_id, $new_status );
				$admin_ui->notice(
					'success',
					'enabled' === $new_status
						/* translators: %s: rule title */
						? sprintf( __( '"%s" enabled.', 'discountwise' ), $rule['title'] )
						/* translators: %s: rule title */
						: sprintf( __( '"%s" disabled.', 'discountwise' ), $rule['title'] )
				);
				break;

			case 'duplicate':
				$new_id = $repo->duplicate( $rule_id );
				if ( $new_id ) {
					$admin_ui->notice( 'success', __( 'Rule duplicated. The copy starts disabled so nothing double-applies.', 'discountwise' ) );
				} else {
					$admin_ui->notice( 'error', __( 'Could not duplicate the rule.', 'discountwise' ) );
				}
				break;

			case 'delete':
				$repo->delete( $rule_id );
				/* translators: %s: rule title */
				$admin_ui->notice( 'success', sprintf( __( '"%s" deleted.', 'discountwise' ), $rule['title'] ) );
				break;

			default:
				$admin_ui->notice( 'error', __( 'Unknown action.', 'discountwise' ) );
		}

		$this->redirect_to_list();
	}

	/**
	 * Drag-and-drop priority order (AJAX).
	 */
	public function ajax_save_priorities() {
		check_ajax_referer( 'discountwise_save_priorities', 'nonce' );

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'Not allowed.', 'discountwise' ) ) );
		}

		$order = isset( $_POST['order'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['order'] ) ) : array();
		$order = array_values( array_filter( $order ) );

		if ( empty( $order ) ) {
			wp_send_json_error( array( 'message' => __( 'Nothing to save.', 'discountwise' ) ) );
		}

		$this->plugin->repository->set_priorities( $order );

		wp_send_json_success(
			array(
				'priorities' => array_combine( $order, array_map( function ( $i ) {
					return ( $i + 1 ) * 10;
				}, array_keys( $order ) ) ),
			)
		);
	}

	/**
	 * Assets, only on DiscountWise screens.
	 *
	 * @param string $hook Current admin page hook suffix.
	 */
	public function enqueue_assets( $hook ) {
		$our_screens = array(
			'toplevel_page_discountwise',
			'discountwise_page_discountwise-add-rule',
			'discountwise_page_discountwise-templates',
			'discountwise_page_discountwise-why',
			'discountwise_page_discountwise-reports',
			'discountwise_page_discountwise-tools',
			'discountwise_page_discountwise-settings',
		);

		if ( ! in_array( $hook, $our_screens, true ) ) {
			return;
		}

		wp_enqueue_style(
			'discountwise-admin-rules',
			DISCOUNTWISE_PLUGIN_URL . 'admin/assets/admin-rules.css',
			array(),
			DISCOUNTWISE_VERSION
		);

		wp_enqueue_script(
			'discountwise-admin-rules',
			DISCOUNTWISE_PLUGIN_URL . 'admin/assets/admin-rules.js',
			array( 'jquery', 'jquery-ui-sortable' ),
			DISCOUNTWISE_VERSION,
			true
		);

		wp_localize_script(
			'discountwise-admin-rules',
			'discountwiseAdmin',
			array(
				'ajaxUrl'            => admin_url( 'admin-ajax.php' ),
				'priorityNonce'      => wp_create_nonce( 'discountwise_save_priorities' ),
				'confirmDelete'      => __( 'Delete this discount? This cannot be undone.', 'discountwise' ),
				'priorityError'      => __( 'Could not save the new order. Please reload and try again.', 'discountwise' ),
				'toggleError'        => __( 'Could not update the discount. Please reload and try again.', 'discountwise' ),
				'currencySymbol'     => function_exists( 'get_woocommerce_currency_symbol' ) ? html_entity_decode( get_woocommerce_currency_symbol() ) : '$',
				'i18nAmount'         => __( 'Amount', 'discountwise' ),
				'i18nNewPrice'       => __( 'New price', 'discountwise' ),
				'i18nDiscountAmount' => __( 'Discount amount', 'discountwise' ),
			)
		);

		// WooCommerce's product search (select2) on the rule form + tester.
		if ( in_array( $hook, array( 'discountwise_page_discountwise-add-rule', 'discountwise_page_discountwise-why' ), true ) ) {
			wp_enqueue_script( 'wc-enhanced-select' );
			wp_enqueue_style( 'woocommerce_admin_styles' );
		}
	}

	/**
	 * Back to the Rules list.
	 */
	private function redirect_to_list() {
		wp_safe_redirect( admin_url( 'admin.php?page=discountwise' ) );
		exit;
	}
}
