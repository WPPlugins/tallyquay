<?php
/**
 * Plugin Name: Tallyquay – Inventory Management & Stock History for WooCommerce
 * Description: Inventory management for WooCommerce store managers. Review stock history, export the inventory log to CSV, and plan reorders.
 * Version: 0.9.3
 * Requires at least: 6.4
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * WC requires at least: 9.1
 * WC tested up to: 11.3
 * Author: Zydeno
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: tallyquay
 * Domain Path: /languages
 *
 * @package Tallyquay
 */

namespace Tallyquay;

use Automattic\WooCommerce\Utilities\FeaturesUtil;

defined( 'ABSPATH' ) || exit;

const VERSION = '0.9.3';

require_once __DIR__ . '/src/autoload.php';

register_activation_hook( __FILE__, array( Lifecycle::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( Lifecycle::class, 'deactivate' ) );

add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( FeaturesUtil::class ) ) {
			FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
			FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
		}
	}
);

add_action(
	'plugins_loaded',
	static function () {
		Plugin::register( __FILE__ );
	},
	20
);
