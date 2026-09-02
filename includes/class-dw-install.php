<?php
/**
 * Activation, deactivation and schema upgrades.
 *
 * One custom table holds all rules ({prefix}dw_rules) so loading the
 * active ruleset is a single indexed query with zero meta joins
 * (build plan: "Rule storage").
 *
 * @package DiscountWise
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DiscountWise_Install {

	/** Bump when the table definition changes; dbDelta reconciles. */
	const DB_VERSION = '1';

	/**
	 * Activation: create/upgrade the table, seed default options.
	 */
	public static function activate() {
		self::create_table();

		add_option(
			'discountwise_settings',
			array(
				'stacking_mode'            => 'apply_all',
				'remove_data_on_uninstall' => 'no',
			)
		);

		update_option( 'discountwise_db_version', self::DB_VERSION );

		// Make sure any stale compiled ruleset from a previous install is gone.
		DiscountWise_Rules_Repository::flush_compiled_cache();
	}

	/**
	 * Deactivation: drop runtime caches; data stays.
	 */
	public static function deactivate() {
		DiscountWise_Rules_Repository::flush_compiled_cache();
		delete_transient( 'discountwise_core_notices' );
	}

	/**
	 * Schema version check on admin_init; re-runs dbDelta when the stored
	 * version differs (build plan: "upgrade routine on version change").
	 */
	public static function maybe_upgrade() {
		if ( get_option( 'discountwise_db_version' ) === self::DB_VERSION ) {
			return;
		}
		self::create_table();
		update_option( 'discountwise_db_version', self::DB_VERSION );
		DiscountWise_Rules_Repository::flush_compiled_cache();
	}

	/**
	 * Whether the user opted in to deleting all data on uninstall.
	 *
	 * @return bool
	 */
	public static function should_remove_data() {
		$settings = get_option( 'discountwise_settings', array() );
		return is_array( $settings )
			&& isset( $settings['remove_data_on_uninstall'] )
			&& 'yes' === $settings['remove_data_on_uninstall'];
	}

	/**
	 * Permanently delete the rules table and every plugin option/transient.
	 * Call ONLY when should_remove_data() is true — uninstall.php enforces it.
	 */
	public static function purge_data() {
		global $wpdb;

		$table = $wpdb->prefix . 'discountwise_rules';
		$wpdb->query( "DROP TABLE IF EXISTS {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name from $wpdb->prefix + literal; uninstall-time DDL.

		delete_option( 'discountwise_settings' );
		delete_option( 'discountwise_db_version' );
		delete_option( 'discountwise_rules_version' );
		delete_transient( 'discountwise_compiled_rules' );
		delete_transient( 'discountwise_core_notices' );
	}

	/**
	 * Create or reconcile the rules table.
	 */
	private static function create_table() {
		global $wpdb;

		$table           = $wpdb->prefix . 'discountwise_rules';
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			title varchar(200) NOT NULL DEFAULT '',
			type varchar(40) NOT NULL DEFAULT 'percentage',
			status varchar(20) NOT NULL DEFAULT 'enabled',
			priority int(11) NOT NULL DEFAULT 10,
			config longtext NULL,
			date_from datetime NULL DEFAULT NULL,
			date_to datetime NULL DEFAULT NULL,
			schema_version smallint(5) unsigned NOT NULL DEFAULT 1,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY status_priority (status,priority),
			KEY date_from (date_from),
			KEY date_to (date_to)
		) {$charset_collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}
}
