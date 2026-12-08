<?php
/**
 * Plugin Name:          MPS Payments for WooCommerce
 * Plugin URI:           https://docs.mps-emi.com/woocommerce
 * Description:          Take payments in your WooCommerce shop on the MPS-hosted checkout page.
 * Version:              1.0.3
 * Requires at least:    6.4
 * Requires PHP:         7.4
 * Requires Plugins:     woocommerce
 * Author:               Mobile Payment Solutions
 * Author URI:           https://www.mps-emi.com
 * Developer:            Mobile Payment Solutions
 * Developer URI:        https://www.mps-emi.com
 * License:              GPL-2.0-or-later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          mps-payments-for-woocommerce
 * Domain Path:          /languages
 * WC requires at least: 8.3
 * WC tested up to:      11.3
 *
 * @package MpsPayments
 */

defined( 'ABSPATH' ) || exit;

define( 'MPS_PAYMENTS_VERSION', '1.0.3' );
define( 'MPS_PAYMENTS_FILE', __FILE__ );
define( 'MPS_PAYMENTS_DIR', plugin_dir_path( __FILE__ ) );
define( 'MPS_PAYMENTS_URL', plugin_dir_url( __FILE__ ) );

/*
 * Where this copy looks for new versions. Stamped by build.sh from PLUGIN_BASE_URL; empty in a
 * source checkout, which switches the update check off rather than pointing it somewhere made up.
 * The WooCommerce Marketplace copy ships with this empty and without the updater file: Woo.com
 * does the updating there, and a second update source would compete with it.
 */
if ( ! defined( 'MPS_PAYMENTS_UPDATE_URL' ) ) {
	define( 'MPS_PAYMENTS_UPDATE_URL', '' );
}

if ( '' !== MPS_PAYMENTS_UPDATE_URL && file_exists( MPS_PAYMENTS_DIR . 'includes/class-mps-payments-updater.php' ) ) {
	require_once MPS_PAYMENTS_DIR . 'includes/class-mps-payments-updater.php';

	( new Mps_Payments_Updater( MPS_PAYMENTS_UPDATE_URL, plugin_basename( __FILE__ ), MPS_PAYMENTS_VERSION ) )->register();
}

// The order tables and the block checkout are both WooCommerce's defaults now; say this plugin works with them.
add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', MPS_PAYMENTS_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', MPS_PAYMENTS_FILE, true );
		}
	}
);

// mps-translations-start: build.sh cuts from here.
// The zip from mps-emi/plugins carries its own translations. build.sh leaves this block out of the WordPress.org
// copy, whose translations translate.wordpress.org delivers and WordPress loads by itself.
add_action(
	'init',
	static function () {
		load_plugin_textdomain( 'mps-payments-for-woocommerce', false, dirname( plugin_basename( MPS_PAYMENTS_FILE ) ) . '/languages' );
	}
);
// mps-translations-end: to here.

add_action(
	'plugins_loaded',
	static function () {
		if ( ! class_exists( 'WC_Payment_Gateway' ) ) {
			return;
		}

		require_once MPS_PAYMENTS_DIR . 'includes/class-mps-payments-api.php';
		require_once MPS_PAYMENTS_DIR . 'includes/class-mps-payments-api-exception.php';
		require_once MPS_PAYMENTS_DIR . 'includes/class-mps-payments-gateway.php';

		// An update replaces the files without activating anything, so the upgrade runs here; once done it only reads the settings.
		Mps_Payments_Gateway::forget_client_credentials();

		// A shop that connected with a client ID and secret has no API key now: say so on every admin screen until one is pasted.
		add_action(
			'admin_notices',
			static function () {
				$message = Mps_Payments_Gateway::missing_api_key_message( get_option( Mps_Payments_Gateway::SETTINGS_OPTION ) );
				if ( '' === $message || ! current_user_can( 'manage_woocommerce' ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's own capability, the one its settings require.
					return;
				}
				$url = admin_url( 'admin.php?page=wc-settings&tab=checkout&section=' . Mps_Payments_Gateway::ID );
				echo '<div class="notice notice-error"><p>' . esc_html( $message ) . ' <a href="' . esc_url( $url ) . '">' . esc_html__( 'Settings', 'mps-payments-for-woocommerce' ) . '</a></p></div>';
			}
		);

		add_filter(
			'woocommerce_payment_gateways',
			static function ( $gateways ) {
				$gateways[] = Mps_Payments_Gateway::class;
				return $gateways;
			}
		);

		// WooCommerce hands process_refund the amount only; this keeps the refund it is creating.
		add_action( 'woocommerce_create_refund', array( Mps_Payments_Gateway::class, 'remember_refund' ) );

		// Scheduled re-reads run outside a request that loaded the gateways, so fetch the configured instance.
		add_action(
			Mps_Payments_Gateway::CHECK_HOOK,
			static function ( $order_id, $attempt ) {
				$gateways = WC()->payment_gateways()->payment_gateways();
				if ( isset( $gateways[ Mps_Payments_Gateway::ID ] ) ) {
					$gateways[ Mps_Payments_Gateway::ID ]->run_check( (int) $order_id, (int) $attempt );
				}
			},
			10,
			2
		);

		add_filter(
			'plugin_action_links_' . plugin_basename( MPS_PAYMENTS_FILE ),
			static function ( $links ) {
				$url = admin_url( 'admin.php?page=wc-settings&tab=checkout&section=' . Mps_Payments_Gateway::ID );
				array_unshift( $links, '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Settings', 'mps-payments-for-woocommerce' ) . '</a>' );
				return $links;
			}
		);
	}
);

add_action(
	'woocommerce_blocks_loaded',
	static function () {
		if ( ! class_exists( \Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType::class ) ) {
			return;
		}

		require_once MPS_PAYMENTS_DIR . 'includes/class-mps-payments-blocks.php';

		add_action(
			'woocommerce_blocks_payment_method_type_registration',
			static function ( $registry ) {
				$registry->register( new Mps_Payments_Blocks() );
			}
		);
	}
);
