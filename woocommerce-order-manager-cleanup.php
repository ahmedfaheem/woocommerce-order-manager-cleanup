<?php
/**
 * Plugin Name:       WooCommerce Order Manager & Cleanup
 * Description:       Standalone admin tool (Tools → Order Manager & Cleanup) to export old WooCommerce orders to CSV and permanently delete them in safe batches. HPOS compatible, Administrator only.
 * Version:           1.0.0
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * Author:            Order Manager Team
 * License:           GPL-2.0-or-later
 * Text Domain:       wc-order-manager-cleanup
 * WC requires at least: 7.1
 */

defined( 'ABSPATH' ) || exit;

define( 'WOMC_VERSION', '1.0.0' );
define( 'WOMC_FILE', __FILE__ );
define( 'WOMC_DIR', plugin_dir_path( __FILE__ ) );
define( 'WOMC_URL', plugin_dir_url( __FILE__ ) );

// Declare HPOS (custom order tables) and block-checkout compatibility.
add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', WOMC_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', WOMC_FILE, true );
		}
	}
);

add_action(
	'plugins_loaded',
	static function () {
		if ( ! class_exists( 'WooCommerce' ) ) {
			// Only administrators ever see this notice.
			add_action(
				'admin_notices',
				static function () {
					if ( current_user_can( 'manage_options' ) ) {
						echo '<div class="notice notice-error"><p>WooCommerce Order Manager &amp; Cleanup requires WooCommerce to be active.</p></div>';
					}
				}
			);
			return;
		}
		require_once WOMC_DIR . 'includes/class-womc-security.php';
		require_once WOMC_DIR . 'includes/class-womc-logger.php';
		require_once WOMC_DIR . 'includes/class-womc-query.php';
		require_once WOMC_DIR . 'includes/class-womc-exporter.php';
		require_once WOMC_DIR . 'includes/class-womc-deleter.php';
		require_once WOMC_DIR . 'includes/class-womc-admin.php';

		WOMC_Exporter::init();
		WOMC_Deleter::init();
		WOMC_Admin::init();
	},
	20
);
