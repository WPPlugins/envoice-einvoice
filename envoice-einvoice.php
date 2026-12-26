<?php
/**
 * Plugin Name: envoice e-Invoice for WooCommerce
 * Plugin URI: https://envoice.my/help/connect-woocommerce
 * Description: File LHDN MyInvois e-invoices straight from your WooCommerce orders: auto-submit on payment, consolidated B2C filing, credit notes for refunds, buyer TIN at checkout, and the validation QR in customer emails.
 * Version: 1.2.4
 * Author: envoice
 * Author URI: https://envoice.my
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: envoice-einvoice
 * Requires at least: 6.2
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * WC requires at least: 7.0
 * WC tested up to: 11.4
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'ENVOICE_VERSION', '1.2.4' );
define( 'ENVOICE_PLUGIN_FILE', __FILE__ );
define( 'ENVOICE_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'ENVOICE_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

if ( ! defined( 'ENVOICE_API_BASE' ) ) {
	define( 'ENVOICE_API_BASE', 'https://envoice.my' );
}

require_once ENVOICE_PLUGIN_DIR . 'includes/class-envoice-api.php';
require_once ENVOICE_PLUGIN_DIR . 'includes/class-envoice-payload.php';
require_once ENVOICE_PLUGIN_DIR . 'includes/class-envoice-settings.php';
require_once ENVOICE_PLUGIN_DIR . 'includes/class-envoice-orders.php';
require_once ENVOICE_PLUGIN_DIR . 'includes/class-envoice-hooks.php';
require_once ENVOICE_PLUGIN_DIR . 'includes/class-envoice-checkout.php';
require_once ENVOICE_PLUGIN_DIR . 'includes/class-envoice-emails.php';

// HPOS (custom order tables) compatibility.
add_action( 'before_woocommerce_init', function () {
	if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
	}
} );

add_action( 'plugins_loaded', function () {
	if ( ! class_exists( 'WooCommerce' ) ) {
		add_action( 'admin_notices', function () {
			$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
			if ( ! $screen || 'plugins' !== $screen->id || ! current_user_can( 'activate_plugins' ) ) {
				return;
			}
			echo '<div class="notice notice-error"><p>' . esc_html__( 'envoice e-Invoice requires WooCommerce to be installed and active.', 'envoice-einvoice' ) . '</p></div>';
		} );
		return;
	}
	Envoice_Settings::init();
	Envoice_Orders::init();
	Envoice_Hooks::init();
	Envoice_Checkout::init();
	Envoice_Emails::init();
} );

register_deactivation_hook( __FILE__, function () {
	// Keep the pairing and options; deactivation is not disconnect. Uninstall handles cleanup.
} );
