<?php
/**
 * DevTonic Core – tabbed settings page wrapper.
 *
 * All field values for one page are stored in a single wp_option (array).
 * Saving requires BOTH a valid nonce and the configured capability.
 * Saves are tab-scoped: only the visible tab's fields are written, other
 * tabs keep their stored values.
 *
 * @package DiscountWise\Core
 * @version 1.0.0
 */

namespace DiscountWise\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( Settings_Page::class ) ) :

	class Settings_Page {

		/** @var Core */
		private $core;

		/** @var array Page configuration. */
		private $args;

		/** @var array<string,string> Tab id => tab title. */
		private $tabs = array();

		/** @var array<string,array[]> Tab id => list of field definitions. */
		private $fields = array();

		/**
		 * @param Core  $core The plugin's core instance.
		 * @param array $args {
		 *     @type string $page_title  H1 of the page. Required.
		 *     @type string $menu_title  Menu label. Required.
		 *     @type string $menu_slug   Unique admin page slug. Required.
		 *     @type string $option_name wp_option holding all values. Required.
		 *     @type string $parent      Parent menu slug for a submenu, or '' for
		 *                               a top-level menu. Default ''.
		 *     @type string $icon        Dashicon for top-level menus. Default 'dashicons-admin-generic'.
		 *     @type int    $position    Menu position (top-level only). Default null.
		 *     @type string $capability  Override the core capability. Default: Core capability.
		 * }
		 */
		public function __construct( Core $core, array $args ) {
			$this->core = $core;
			$this->args = array_merge(
				array(
					'page_title'  => '',
					'menu_title'  => '',
					'menu_slug'   => '',
					'option_name' => '',
					'parent'      => '',
					'icon'        => 'dashicons-admin-generic',
					'position'    => null,
					'capability'  => $core->capability(),
				),
				$args
			);
		}

		/**
		 * Hook menu registration and the save handler. Called by
		 * Core::settings_page(); must run before admin_menu/admin_init fire.
		 */
		public function register() {
			add_action( 'admin_menu', array( $this, 'register_menu' ) );
			add_action( 'admin_init', array( $this, 'maybe_save' ) );
		}

		/** @return string */
		public function menu_slug() {
			return $this->args['menu_slug'];
		}

		/**
		 * @param string $id    Tab id (sanitize_key'd).
		 * @param string $title Translated tab title.
		 * @return $this
		 */
		public function add_tab( $id, $title ) {
			$this->tabs[ sanitize_key( $id ) ] = $title;
			return $this;
		}

		/**
		 * @param string $tab   Tab id the field belongs to.
		 * @param array  $field {
		 *     @type string   $id          Field id (key inside the option array). Required.
		 *     @type string   $label       Translated label. Required.
		 *     @type string   $type        text|number|checkbox|select|textarea|locked. Default 'text'.
		 *                                 A locked field shows a setting the plugin does not have
		 *                                 (one from its Pro version): drawn disabled and without a
		 *                                 name, never read and never saved.
		 *     @type mixed    $default     Default value. Checkboxes use 'yes'/'no'.
		 *     @type string   $description Help text under the field.
		 *     @type array    $options     value => label pairs (select only).
		 *     @type string   $placeholder Placeholder (text/number).
		 *     @type callable $sanitize    Override sanitizer: fn( $raw ) => clean.
		 *     @type string   $control     Locked fields: the control it is drawn as, text|select|checkbox.
		 *     @type string   $badge       Locked fields: HTML shown under the label (e.g. a "Pro" badge).
		 * }
		 * @return $this
		 */
		public function add_field( $tab, array $field ) {
			$tab = sanitize_key( $tab );

			$field = array_merge(
				array(
					'id'          => '',
					'label'       => '',
					'type'        => 'text',
					'default'     => '',
					'description' => '',
					'options'     => array(),
					'placeholder' => '',
					'sanitize'    => null,
					'control'     => 'text',
					'badge'       => '',
				),
				$field
			);

			if ( '' === $field['id'] ) {
				_doing_it_wrong( __METHOD__, 'DevTonic Core: settings field needs an "id".', '1.0.0' );
				return $this;
			}

			if ( ! isset( $this->fields[ $tab ] ) ) {
				$this->fields[ $tab ] = array();
			}
			$this->fields[ $tab ][] = $field;

			return $this;
		}

		/**
		 * Stored value for a field, falling back to the field default.
		 *
		 * @param string $field_id Field id.
		 * @return mixed
		 */
		public function get_value( $field_id ) {
			$stored = get_option( $this->args['option_name'], array() );
			if ( is_array( $stored ) && array_key_exists( $field_id, $stored ) ) {
				return $stored[ $field_id ];
			}

			foreach ( $this->fields as $tab_fields ) {
				foreach ( $tab_fields as $field ) {
					if ( $field['id'] === $field_id ) {
						return $field['default'];
					}
				}
			}

			return null;
		}

		/**
		 * Register the menu entry. Runs on admin_menu.
		 */
		public function register_menu() {
			if ( '' !== $this->args['parent'] ) {
				add_submenu_page(
					$this->args['parent'],
					$this->args['page_title'],
					$this->args['menu_title'],
					$this->args['capability'],
					$this->args['menu_slug'],
					array( $this, 'render' )
				);
				return;
			}

			add_menu_page(
				$this->args['page_title'],
				$this->args['menu_title'],
				$this->args['capability'],
				$this->args['menu_slug'],
				array( $this, 'render' ),
				$this->args['icon'],
				$this->args['position']
			);
		}

		/**
		 * Save handler. Runs on admin_init (before any output) and only acts
		 * on this page's own POST, identified by the option name marker.
		 */
		public function maybe_save() {
			if ( ! isset( $_POST['dtc_settings_save'] ) ) {
				return;
			}

			$marker = sanitize_key( wp_unslash( $_POST['dtc_settings_save'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- marker only routes to the right page; nonce verified next.
			if ( $marker !== sanitize_key( $this->args['option_name'] ) ) {
				return;
			}

			// Security: nonce AND capability, both mandatory.
			check_admin_referer( $this->nonce_action(), '_dtc_nonce' );

			if ( ! current_user_can( $this->args['capability'] ) ) {
				wp_die( esc_html__( 'You are not allowed to change these settings.', 'discountwise' ) );
			}

			$active_tab = $this->requested_tab( $_POST );

			$raw = array();
			if ( isset( $_POST[ $this->args['option_name'] ] ) && is_array( $_POST[ $this->args['option_name'] ] ) ) {
				// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each field is sanitized in the loop below.
				$raw = wp_unslash( $_POST[ $this->args['option_name'] ] );
			}

			$stored = get_option( $this->args['option_name'], array() );
			$stored = is_array( $stored ) ? $stored : array();

			foreach ( $this->savable_fields( $active_tab ) as $field ) {
				$id            = $field['id'];
				$value         = isset( $raw[ $id ] ) ? $raw[ $id ] : null;
				$stored[ $id ] = $this->sanitize_field( $field, $value );
			}

			update_option( $this->args['option_name'], $stored );

			wp_safe_redirect(
				add_query_arg(
					array(
						'page'    => $this->args['menu_slug'],
						'tab'     => $active_tab,
						'updated' => '1',
					),
					admin_url( $this->parent_base() )
				)
			);
			exit;
		}

		/**
		 * Sanitize one submitted value according to its field definition.
		 *
		 * @param array $field Field definition.
		 * @param mixed $value Unslashed raw value (null when absent).
		 * @return mixed Clean value.
		 */
		private function sanitize_field( array $field, $value ) {
			if ( is_callable( $field['sanitize'] ) ) {
				return call_user_func( $field['sanitize'], $value );
			}

			switch ( $field['type'] ) {
				case 'checkbox':
					return null === $value ? 'no' : 'yes';

				case 'number':
					if ( null === $value || '' === $value || ! is_numeric( $value ) ) {
						return $field['default'];
					}
					return ( false === strpos( (string) $value, '.' ) ) ? (int) $value : (float) $value;

				case 'select':
					$value = is_string( $value ) ? sanitize_text_field( $value ) : '';
					return array_key_exists( $value, $field['options'] ) ? $value : $field['default'];

				case 'textarea':
					return is_scalar( $value ) ? sanitize_textarea_field( (string) $value ) : '';

				case 'text':
				default:
					return is_scalar( $value ) ? sanitize_text_field( (string) $value ) : '';
			}
		}

		/**
		 * Render the page: tab nav, the active tab's fields, save button,
		 * then the '{prefix}_settings_after_{menu_slug}' action so hosts can
		 * append extra panels (e.g. the DevTonic cross-promo).
		 */
		public function render() {
			if ( ! current_user_can( $this->args['capability'] ) ) {
				return;
			}

			$active_tab = $this->requested_tab( $_GET ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only tab selection.
			$updated    = isset( $_GET['updated'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			?>
			<div class="wrap">
				<h1><?php echo esc_html( $this->args['page_title'] ); ?></h1>

				<?php if ( $updated ) : ?>
					<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Settings saved.', 'discountwise' ); ?></p></div>
				<?php endif; ?>

				<?php if ( count( $this->tabs ) > 1 ) : ?>
					<nav class="nav-tab-wrapper">
						<?php foreach ( $this->tabs as $tab_id => $tab_title ) : ?>
							<a class="nav-tab <?php echo $tab_id === $active_tab ? 'nav-tab-active' : ''; ?>"
								href="<?php echo esc_url( add_query_arg( array( 'page' => $this->args['menu_slug'], 'tab' => $tab_id ), admin_url( $this->parent_base() ) ) ); ?>">
								<?php echo esc_html( $tab_title ); ?>
							</a>
						<?php endforeach; ?>
					</nav>
				<?php endif; ?>

				<form method="post" action="">
					<?php wp_nonce_field( $this->nonce_action(), '_dtc_nonce' ); ?>
					<input type="hidden" name="dtc_settings_save" value="<?php echo esc_attr( $this->args['option_name'] ); ?>">
					<input type="hidden" name="dtc_active_tab" value="<?php echo esc_attr( $active_tab ); ?>">

					<table class="form-table" role="presentation">
						<?php
						$tab_fields = isset( $this->fields[ $active_tab ] ) ? $this->fields[ $active_tab ] : array();
						foreach ( $tab_fields as $field ) {
							$this->render_field_row( $field );
						}
						?>
					</table>

					<?php if ( ! empty( $this->savable_fields( $active_tab ) ) ) : ?>
						<?php submit_button(); ?>
					<?php endif; ?>
				</form>

				<?php do_action( $this->core->hook( 'settings_after_' . $this->args['menu_slug'] ), $active_tab, $this ); /* phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- hook name is prefixed at runtime by Core::hook(). */ ?>
			</div>
			<?php
		}

		/**
		 * One form-table row for a field.
		 *
		 * @param array $field Field definition.
		 */
		private function render_field_row( array $field ) {
			if ( 'locked' === $field['type'] ) {
				$this->render_locked_row( $field );
				return;
			}

			$id    = $field['id'];
			$name  = $this->args['option_name'] . '[' . $id . ']';
			$value = $this->get_value( $id );
			?>
			<tr>
				<th scope="row">
					<label for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $field['label'] ); ?></label>
				</th>
				<td>
					<?php
					switch ( $field['type'] ) {
						case 'checkbox':
							?>
							<label>
								<input type="checkbox" id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( $name ); ?>" value="yes" <?php checked( 'yes', $value ); ?>>
								<?php echo esc_html( $field['description'] ); ?>
							</label>
							<?php
							break;

						case 'number':
							?>
							<input type="number" step="any" class="regular-text" id="<?php echo esc_attr( $id ); ?>"
								name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( $value ); ?>"
								placeholder="<?php echo esc_attr( $field['placeholder'] ); ?>">
							<?php
							break;

						case 'select':
							?>
							<select id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( $name ); ?>">
								<?php foreach ( $field['options'] as $opt_value => $opt_label ) : ?>
									<option value="<?php echo esc_attr( $opt_value ); ?>" <?php selected( $opt_value, $value ); ?>>
										<?php echo esc_html( $opt_label ); ?>
									</option>
								<?php endforeach; ?>
							</select>
							<?php
							break;

						case 'textarea':
							?>
							<textarea class="large-text" rows="5" id="<?php echo esc_attr( $id ); ?>"
								name="<?php echo esc_attr( $name ); ?>"><?php echo esc_textarea( $value ); ?></textarea>
							<?php
							break;

						case 'text':
						default:
							?>
							<input type="text" class="regular-text" id="<?php echo esc_attr( $id ); ?>"
								name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( $value ); ?>"
								placeholder="<?php echo esc_attr( $field['placeholder'] ); ?>">
							<?php
							break;
					}

					if ( 'checkbox' !== $field['type'] && '' !== $field['description'] ) {
						echo '<p class="description">' . esc_html( $field['description'] ) . '</p>';
					}
					?>
				</td>
			</tr>
			<?php
		}

		/**
		 * One locked field: its label with the badge, its control disabled and without a name
		 * (so a browser sends nothing for it), showing the field's default, and what it does.
		 *
		 * @param array $field Field definition.
		 */
		private function render_locked_row( array $field ) {
			$id = 'dtc-locked-' . $field['id'];
			?>
			<tr class="dtc-locked-row">
				<th scope="row">
					<label for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $field['label'] ); ?></label>
					<?php echo wp_kses_post( $field['badge'] ); ?>
				</th>
				<td>
					<?php
					switch ( $field['control'] ) {
						case 'checkbox':
							?>
							<label>
								<input type="checkbox" id="<?php echo esc_attr( $id ); ?>" disabled <?php checked( 'yes', $field['default'] ); ?>>
								<?php echo esc_html( $field['description'] ); ?>
							</label>
							<?php
							break;

						case 'select':
							?>
							<select id="<?php echo esc_attr( $id ); ?>" disabled>
								<?php foreach ( $field['options'] as $opt_value => $opt_label ) : ?>
									<option value="<?php echo esc_attr( $opt_value ); ?>" <?php selected( $opt_value, $field['default'] ); ?>>
										<?php echo esc_html( $opt_label ); ?>
									</option>
								<?php endforeach; ?>
							</select>
							<?php
							break;

						case 'text':
						default:
							?>
							<input type="text" class="regular-text" id="<?php echo esc_attr( $id ); ?>" value="" disabled
								placeholder="<?php echo esc_attr( $field['placeholder'] ); ?>">
							<?php
							break;
					}

					if ( 'checkbox' !== $field['control'] && '' !== $field['description'] ) {
						echo '<p class="description">' . esc_html( $field['description'] ) . '</p>';
					}
					?>
				</td>
			</tr>
			<?php
		}

		/**
		 * The fields of a tab that are saved: every one but the locked ones.
		 *
		 * @param string $tab Tab id.
		 * @return array[]
		 */
		private function savable_fields( $tab ) {
			$tab_fields = isset( $this->fields[ $tab ] ) ? $this->fields[ $tab ] : array();

			return array_values(
				array_filter(
					$tab_fields,
					function ( $field ) {
						return 'locked' !== $field['type'];
					}
				)
			);
		}

		/**
		 * Resolve the requested tab from a request array, defaulting to the
		 * first registered tab.
		 *
		 * @param array $request $_GET or $_POST.
		 * @return string Tab id.
		 */
		private function requested_tab( $request ) {
			$tab_ids = array_keys( $this->tabs );
			$default = isset( $tab_ids[0] ) ? $tab_ids[0] : 'general';

			$requested = '';
			if ( isset( $request['dtc_active_tab'] ) ) {
				$requested = sanitize_key( wp_unslash( $request['dtc_active_tab'] ) );
			} elseif ( isset( $request['tab'] ) ) {
				$requested = sanitize_key( wp_unslash( $request['tab'] ) );
			}

			return in_array( $requested, $tab_ids, true ) ? $requested : $default;
		}

		/** @return string Admin base file the page lives under. */
		private function parent_base() {
			$parent = $this->args['parent'];
			if ( '' !== $parent && false !== strpos( $parent, '.php' ) ) {
				return $parent;
			}
			return 'admin.php';
		}

		/** @return string */
		private function nonce_action() {
			return 'dtc_save_' . $this->args['option_name'];
		}
	}

endif;
