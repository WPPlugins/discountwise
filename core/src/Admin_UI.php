<?php
/**
 * DevTonic Core – shared admin UI: queued notices and the
 * "More from DevTonic" cross-promotion panel.
 *
 * @package DiscountWise\Core
 * @version 1.0.0
 */

namespace DiscountWise\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( Admin_UI::class ) ) :

	class Admin_UI {

		/** @var Core */
		private $core;

		public function __construct( Core $core ) {
			$this->core = $core;
		}

		/**
		 * Hook the queued-notice renderer + the promo stylesheet. Called from
		 * Core::boot().
		 */
		public function register() {
			add_action( 'admin_notices', array( $this, 'render_queued_notices' ) );
			add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_promo_assets' ) );
		}

		/**
		 * Queue an admin notice that survives a redirect (shown on the next
		 * admin page load, then discarded).
		 *
		 * @param string $type        One of 'success', 'error', 'warning', 'info'.
		 * @param string $message     Already-translated message text.
		 * @param bool   $dismissible Show the dismiss control. Default true.
		 */
		public function notice( $type, $message, $dismissible = true ) {
			$key     = $this->notices_key();
			$notices = get_transient( $key );
			$notices = is_array( $notices ) ? $notices : array();

			$notices[] = array(
				'type'        => in_array( $type, array( 'success', 'error', 'warning', 'info' ), true ) ? $type : 'info',
				'message'     => $message,
				'dismissible' => (bool) $dismissible,
			);

			set_transient( $key, $notices, 60 );
		}

		/**
		 * Print and clear all queued notices. Runs on admin_notices.
		 */
		public function render_queued_notices() {
			$key     = $this->notices_key();
			$notices = get_transient( $key );

			if ( empty( $notices ) || ! is_array( $notices ) ) {
				return;
			}

			delete_transient( $key );

			foreach ( $notices as $notice ) {
				printf(
					'<div class="notice notice-%1$s%2$s"><p>%3$s</p></div>',
					esc_attr( $notice['type'] ),
					$notice['dismissible'] ? ' is-dismissible' : '',
					esc_html( $notice['message'] )
				);
			}
		}

		/**
		 * The DevTonic plugin catalog shown in the cross-promo panel.
		 * The current plugin is filtered out. Hosts can adjust the list via
		 * the '{prefix}_devtonic_promo_plugins' filter.
		 *
		 * @return array[] Each: slug, name, description, url.
		 */
		public function promo_plugins() {
			$catalog = array(
				array(
					'slug'        => 'pricewise-calculator',
					'name'        => __( 'PriceWise: Measurement Price Calculator', 'discountwise' ),
					'description' => __( 'Customers type a size or quantity and your formula sets the price live, per m², per cm, or per unit.', 'discountwise' ),
					'url'         => 'https://devtonicstudios.com/',
				),
				array(
					'slug'        => 'discountwise',
					'name'        => __( 'DiscountWise: Bulk Discounts & Role Based Pricing', 'discountwise' ),
					'description' => __( 'Every discount type stores expect, plus role-based pricing free, with zero slowdown on big catalogs.', 'discountwise' ),
					'url'         => 'https://devtonicstudios.com/',
				),
			);

			$catalog = apply_filters( $this->core->hook( 'devtonic_promo_plugins' ), $catalog ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- hook name is prefixed at runtime by Core::hook().

			// Never promote the plugin the user is already inside.
			$current = $this->core->slug();
			return array_values(
				array_filter(
					$catalog,
					function ( $plugin ) use ( $current ) {
						return isset( $plugin['slug'] ) && $plugin['slug'] !== $current
							&& ! empty( $plugin['name'] ) && ! empty( $plugin['url'] );
					}
				)
			);
		}

		/**
		 * Render the "More from DevTonic" panel. Host plugins call this from
		 * their own admin pages (e.g. via the settings page after-form hook).
		 */
		public function render_cross_promo() {
			$plugins = $this->promo_plugins();

			if ( empty( $plugins ) ) {
				return;
			}

			?>
			<div class="dtc-promo">
				<h2 class="dtc-promo-title"><?php esc_html_e( 'More from DevTonic Studios', 'discountwise' ); ?></h2>
				<p class="dtc-promo-intro"><?php esc_html_e( 'Plugins that do one job well. No bloat, no popups on your checkout.', 'discountwise' ); ?></p>
				<div class="dtc-promo-grid">
					<?php foreach ( $plugins as $plugin ) : ?>
						<div class="dtc-promo-card">
							<h3><?php echo esc_html( $plugin['name'] ); ?></h3>
							<p><?php echo esc_html( isset( $plugin['description'] ) ? $plugin['description'] : '' ); ?></p>
							<a class="button" href="<?php echo esc_url( $plugin['url'] ); ?>" target="_blank" rel="noopener noreferrer">
								<?php esc_html_e( 'Learn more', 'discountwise' ); ?>
							</a>
						</div>
					<?php endforeach; ?>
				</div>
			</div>
			<?php
		}

		/**
		 * Enqueue the promo panel's styles through the stylesheet system (no
		 * inline <style>). Registered as a data-only handle so the CSS rides
		 * WordPress's own style output; only loaded when there is something to
		 * promote.
		 */
		public function enqueue_promo_assets() {
			if ( empty( $this->promo_plugins() ) ) {
				return;
			}

			$handle = $this->core->slug() . '-devtonic-promo';
			if ( ! wp_style_is( $handle, 'registered' ) ) {
				wp_register_style( $handle, false, array(), '1.0.0' );
			}
			wp_enqueue_style( $handle );
			wp_add_inline_style( $handle, $this->promo_css() );
		}

		/**
		 * @return string The promo panel CSS (no wrapping tags).
		 */
		private function promo_css() {
			return '.dtc-promo{max-width:960px;margin:24px 0;padding:20px 24px;background:#fff;border:1px solid #dcdcde;border-radius:6px;box-shadow:0 1px 2px rgba(0,0,0,.04)}'
				. '.dtc-promo-title{margin:0 0 4px;font-size:16px}'
				. '.dtc-promo-intro{margin:0 0 16px;color:#646970}'
				. '.dtc-promo-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(260px,1fr));gap:16px}'
				. '.dtc-promo-card{border:1px solid #dcdcde;border-radius:4px;padding:16px;background:#f6f7f7}'
				. '.dtc-promo-card h3{margin:0 0 8px;font-size:14px}'
				. '.dtc-promo-card p{margin:0 0 12px;color:#50575e}';
		}

		/** @return string Transient key for this plugin's notice queue. */
		private function notices_key() {
			return $this->core->option( 'core_notices' );
		}
	}

endif;
