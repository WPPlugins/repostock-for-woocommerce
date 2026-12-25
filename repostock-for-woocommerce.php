<?php
/**
 * Plugin Name:          Repostock for WooCommerce
 * Description:          See every product and variation in one list, out of stock first, and update the stock right there.
 * Version:              1.1.3
 * Requires at least:    6.5
 * Requires PHP:         7.4
 * Requires Plugins:     woocommerce
 * Author:               Angel Vicedo
 * Author URI:           https://www.angelvicedo.com/
 * License:              GPLv2 or later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          repostock-for-woocommerce
 * Domain Path:          /languages
 * WC requires at least: 8.0
 * WC tested up to:      11.3
 *
 * @package Repostock
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'REPOSTOCK_VERSION', '1.1.3' );
define( 'REPOSTOCK_FILE', __FILE__ );
define( 'REPOSTOCK_DIR', plugin_dir_path( __FILE__ ) );

/**
 * Declares compatibility with High-Performance Order Storage. Orders are never touched.
 */
function repostock_declare_compatibility() {
	if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', REPOSTOCK_FILE, true );
	}
}
add_action( 'before_woocommerce_init', 'repostock_declare_compatibility' );

/**
 * Loads the plugin. Only in the admin: nothing runs on the storefront.
 */
function repostock_init() {
	if ( ! is_admin() || ! class_exists( 'WooCommerce' ) ) {
		return;
	}
	require_once REPOSTOCK_DIR . 'includes/class-repostock-data.php';
	require_once REPOSTOCK_DIR . 'includes/class-repostock-exception.php';
	require_once REPOSTOCK_DIR . 'includes/class-repostock-ajax.php';
	require_once REPOSTOCK_DIR . 'includes/class-repostock-admin.php';
	Repostock_Ajax::init();
	Repostock_Admin::init();
}
add_action( 'plugins_loaded', 'repostock_init' );
