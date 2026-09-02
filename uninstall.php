<?php
/**
 * DiscountWise – uninstall.
 *
 * Removes options and the rules table ONLY if the user opted in on the
 * settings screen (build plan rule). Default is to keep everything so a
 * reinstall finds the rules intact.
 *
 * The opt-in gate and the destructive removal live in DiscountWise_Install
 * (should_remove_data() / purge_data()) so the compliance-critical
 * "only delete when opted in" logic is unit-testable.
 *
 * @package DiscountWise
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once __DIR__ . '/includes/class-dw-install.php';

if ( DiscountWise_Install::should_remove_data() ) {
	DiscountWise_Install::purge_data();
}
