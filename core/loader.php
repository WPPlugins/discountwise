<?php
/**
 * DevTonic Core – loader.
 *
 * require_once this file from the host plugin's main file, then build a
 * Core instance (see README.md). Every class file carries its own
 * class_exists guard, so loading is safe even if another plugin already
 * loaded a copy under the same namespace prefix.
 *
 * @package DiscountWise\Core
 * @version 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/src/Compat.php';
require_once __DIR__ . '/src/Admin_UI.php';
require_once __DIR__ . '/src/Settings_Page.php';
require_once __DIR__ . '/src/Core.php';
