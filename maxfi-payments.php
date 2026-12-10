<?php
/**
 * Plugin Name:          MAXFI Payments for WooCommerce
 * Plugin URI:           https://dev.exezine.az/docs/connect-site
 * Description:          Accept card payments on the MAXFI payment page or in the MAXFI widget. Card details never touch your website.
 * Version:              1.0.0
 * Requires at least:    6.5
 * Requires PHP:         7.4
 * Requires Plugins:     woocommerce
 * Author:               MAXFI
 * Author URI:           https://dev.exezine.az
 * License:              GPLv2 or later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          maxfi-payments
 * WC requires at least: 8.0
 * WC tested up to:      11.3
 *
 * @package MaxfiPayments
 */

defined( 'ABSPATH' ) || exit;

define( 'MAXFI_PAYMENTS_VERSION', '1.0.0' );
define( 'MAXFI_PAYMENTS_FILE', __FILE__ );
define( 'MAXFI_PAYMENTS_DIR', plugin_dir_path( __FILE__ ) );
define( 'MAXFI_PAYMENTS_URL', plugin_dir_url( __FILE__ ) );

require_once MAXFI_PAYMENTS_DIR . 'includes/class-maxfi-plugin.php';

/*
 * HPOS and the block checkout: declared before WooCommerce initialises.
 */
add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', MAXFI_PAYMENTS_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', MAXFI_PAYMENTS_FILE, true );
		}
	}
);

add_action( 'plugins_loaded', array( 'Maxfi_Plugin', 'init' ), 11 );

// WooCommerce fires this inside its own plugins_loaded callback, before Maxfi_Plugin::init().
add_action( 'woocommerce_blocks_loaded', array( 'Maxfi_Plugin', 'register_blocks' ) );

register_activation_hook( __FILE__, array( 'Maxfi_Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Maxfi_Plugin', 'deactivate' ) );
