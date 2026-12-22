<?php
/**
 * Blackstone Online Gateway
 *
 * @package Blackstone_Online_Gateway
 * @Plugin Name: Blackstone Online Gateway
 * @Plugin URI: http://www.blackstonemerchant.com/
 * @Description: Blackstone Merchant custom payment gateway integration with Woocommerce.
 * @Author: Blackstone
 * @Author URI: https://blackstoneonline.com/
 * @Version: 5.0.0
 * @Requires PHP: 8.0
 * @License: GPLv2 or later
 * @License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * @Text Domain: blackstone-online-gateway
 * @Domain Path: /languages
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'BMSPAY_PLUGIN_PATH', plugin_dir_path( __FILE__ ) );

require_once BMSPAY_PLUGIN_PATH . 'classes/class-bmspay-logger.php';
require_once BMSPAY_PLUGIN_PATH . 'classes/class-bmspay-constants.php';
require_once BMSPAY_PLUGIN_PATH . 'classes/class-bmspay-lock.php';
require_once BMSPAY_PLUGIN_PATH . 'classes/class-bmspay-credential-manager.php';
require_once BMSPAY_PLUGIN_PATH . 'classes/class-bmspay-response-parser.php';
require_once BMSPAY_PLUGIN_PATH . 'classes/class-bmspay-request-builder.php';
require_once BMSPAY_PLUGIN_PATH . 'classes/class-bmspay-api-client.php';
require_once BMSPAY_PLUGIN_PATH . 'classes/class-bmspay-card-validator.php';
require_once BMSPAY_PLUGIN_PATH . 'classes/class-bmspay-payment-form-renderer.php';
require_once BMSPAY_PLUGIN_PATH . 'classes/class-bmspay-wallet-verifier.php';
require_once BMSPAY_PLUGIN_PATH . 'classes/class-bmspay-wallets.php';
require_once BMSPAY_PLUGIN_PATH . 'classes/class-bmspay-wallet-settings.php';

include_once BMSPAY_PLUGIN_PATH . 'includes/bmspay_api_refund_integration.php';

Bmspay_Wallets::register_hooks();
Bmspay_Wallet_Settings::register_hooks();

/**
 * Add integrity and crossorigin to the plugin's CDN scripts and styles.
 *
 * WordPress stores data added with wp_script_add_data() but does not print an
 * integrity attribute, so the tag is changed here. Only tags loading exactly one
 * of the URLs in Bmspay_Constants::SRI_HASHES are touched: another plugin's copy
 * under the same handle keeps its own tag.
 *
 * @param string $tag  HTML tag.
 * @param string $handle Script or style handle.
 * @param string $src  Source URL.
 * @return string
 */
function bmspay_add_subresource_integrity( $tag, $handle, $src ) {
	$url = strtok( (string) $src, '?' );

	if ( ! isset( Bmspay_Constants::SRI_HASHES[ $url ] ) || false !== strpos( $tag, ' integrity=' ) ) {
		return $tag;
	}

	$attributes = sprintf( ' integrity="%s" crossorigin="anonymous"', esc_attr( Bmspay_Constants::SRI_HASHES[ $url ] ) );

	// The tag may carry inline scripts before or after it: change only the one loading the URL.
	return preg_replace( '/<(script|link)\b(?=[^>]*\b(?:src|href)=["\']' . preg_quote( $url, '/' ) . ')/', '<$1' . $attributes, $tag, 1 );
}
add_filter( 'script_loader_tag', 'bmspay_add_subresource_integrity', 10, 3 );
add_filter( 'style_loader_tag', 'bmspay_add_subresource_integrity', 10, 3 );

add_action( 'plugins_loaded', 'bmspay_blackstone_init', 0 );

/**
 * Initialize the Blackstone payment gateway.
 *
 * 
 * @return void
 */
function bmspay_blackstone_init() {
	if ( ! class_exists( 'WC_Payment_Gateway' ) ) {
		return;
	}

	include_once __DIR__ . '/bmspay-blackstone-payment.php';

	add_filter( 'woocommerce_payment_gateways', 'bmspay_add_blackstone_gateway' );
}

/**
 * Add Blackstone gateway to WooCommerce payment gateways.
 *
 * 
 * @param array $methods Payment gateways.
 * @return array
 */
function bmspay_add_blackstone_gateway( $methods ) {
	$methods[] = 'BMSPay_Blackstone_Payment';
	return $methods;
}

add_action( 'before_woocommerce_init', 'bmspay_declare_blocks_compatibility' );

/**
 * Declare compatibility with the Cart & Checkout Blocks.
 *
 * @return void
 */
function bmspay_declare_blocks_compatibility() {
	if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
	}
}

if ( did_action( 'woocommerce_blocks_loaded' ) ) {
	bmspay_register_blocks_support();
} else {
	add_action( 'woocommerce_blocks_loaded', 'bmspay_register_blocks_support' );
}

/**
 * Register the gateway with the Checkout Block and the Store API.
 *
 * @return void
 */
function bmspay_register_blocks_support() {
	if ( ! class_exists( \Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType::class ) ) {
		return;
	}

	require_once BMSPAY_PLUGIN_PATH . 'classes/class-bmspay-blocks-payment-method.php';

	add_action(
		'woocommerce_blocks_payment_method_type_registration',
		function ( $payment_method_registry ) {
			$payment_method_registry->register( new Bmspay_Blocks_Payment_Method() );
		}
	);

	add_action( 'woocommerce_rest_checkout_process_payment_with_context', 'bmspay_store_api_map_payment_data', 10, 1 );

	if ( ! function_exists( 'woocommerce_store_api_register_update_callback' ) ) {
		return;
	}

	// The Checkout Block does not tell the server which payment method is selected
	// until the order is placed, but the surcharge and card difference depend on it.
	// The block script reports every change so the cart totals include the fees.
	woocommerce_store_api_register_update_callback(
		array(
			'namespace' => 'bmspay-blackstone',
			'callback'  => 'bmspay_store_api_select_payment_method',
		)
	);

	woocommerce_store_api_register_endpoint_data(
		array(
			'endpoint'        => \Automattic\WooCommerce\StoreApi\Schemas\V1\CartSchema::IDENTIFIER,
			'namespace'       => 'bmspay-blackstone',
			'data_callback'   => 'bmspay_store_api_cart_data',
			'schema_callback' => 'bmspay_store_api_cart_schema',
			'schema_type'     => ARRAY_A,
		)
	);
}

/**
 * Translate the Checkout Block's saved-card fields to the ones the gateway reads.
 *
 * The block sends `wc-{gateway}-payment-token` for a saved card and
 * `wc-{gateway}-new-payment-method` for "save payment information"; the gateway
 * reads `wc-saved-payment-token` and `save_card`, as posted by the classic form.
 * Runs before the Store API hands the data to process_payment() (priority 999).
 *
 * @param \Automattic\WooCommerce\StoreApi\Payments\PaymentContext $context Payment context.
 * @return void
 */
function bmspay_store_api_map_payment_data( $context ) {
	if ( 'bmspay_blackstone_payment' !== $context->payment_method ) {
		return;
	}

	$data      = $context->payment_data;
	$token_key = 'wc-bmspay_blackstone_payment-payment-token';
	$save_key  = 'wc-bmspay_blackstone_payment-new-payment-method';

	$data['wc-saved-payment-token'] = ! empty( $data[ $token_key ] ) ? $data[ $token_key ] : 'new';

	if ( is_user_logged_in() && isset( $data[ $save_key ] ) && in_array( (string) $data[ $save_key ], array( '1', 'true' ), true ) ) {
		$data['save_card'] = '1';
	}

	// The block sends the 3DS response base64-encoded. The gateway reads it with
	// wp_unslash(), as the classic form posts it slashed, so slash it here.
	unset( $data['threeds_response'] );
	if ( ! empty( $data['threeds_response_b64'] ) ) {
		$json = base64_decode( (string) $data['threeds_response_b64'], true );
		if ( false !== $json ) {
			$data['threeds_response'] = wp_slash( $json );
		}
	}
	unset( $data['threeds_response_b64'] );

	$context->set_payment_data( $data );
}

/**
 * Store API update callback: remember the payment method selected in the Checkout Block.
 *
 * @param array $data Request data: { payment_method }.
 * @return void
 */
function bmspay_store_api_select_payment_method( $data ) {
	if ( ! WC()->session ) {
		return;
	}

	$payment_method = isset( $data['payment_method'] ) ? sanitize_text_field( $data['payment_method'] ) : '';
	$gateways       = WC()->payment_gateways()->payment_gateways();

	if ( '' !== $payment_method && ! isset( $gateways[ $payment_method ] ) ) {
		return;
	}

	WC()->session->set( 'chosen_payment_method', $payment_method );
}

/**
 * Store API cart data: the surcharge and card difference lines to show in the Checkout Block.
 *
 * @return array { lines: [ { label, percent, amount } ] }, amount in minor units.
 */
function bmspay_store_api_cart_data() {
	$lines = array();

	if (
		! WC()->session
		|| 'bmspay_blackstone_payment' !== WC()->session->get( 'chosen_payment_method' )
		|| ! Bmspay_Checkout_Display::can_apply_cart_fees()
	) {
		return array( 'lines' => $lines );
	}

	$gateway   = WC()->payment_gateways()->payment_gateways()['bmspay_blackstone_payment'];
	$breakdown = bmspay_get_cart_charge_breakdown();
	$fees      = array(
		array( $gateway->get_label_surcharge(), $breakdown['surcharge_percent'], $breakdown['surcharge_amount'] ),
		array( $gateway->get_label_card_difference(), $breakdown['card_difference_percent'], $breakdown['card_difference_amount'] ),
	);

	foreach ( $fees as list( $label, $percent, $amount ) ) {
		if ( $amount > 0 ) {
			$lines[] = array(
				'label'   => $label,
				'percent' => number_format( (float) $percent, 2 ),
				'amount'  => (string) round( $amount * pow( 10, wc_get_price_decimals() ) ),
			);
		}
	}

	return array( 'lines' => $lines );
}

/**
 * Store API cart schema for bmspay_store_api_cart_data().
 *
 * @return array
 */
function bmspay_store_api_cart_schema() {
	return array(
		'lines' => array(
			'description' => __( 'Surcharge and card difference applied to the cart.', 'blackstone-online-gateway' ),
			'type'        => 'array',
			'context'     => array( 'view', 'edit' ),
			'readonly'    => true,
		),
	);
}

/**
 * Initialize refund integration.
 *
 * 
 * @return void
 */
function bmspay_refund_plugin_init() {
	new BMSPAY_API_Refund_Integration();
}

add_action( 'plugins_loaded', 'bmspay_refund_plugin_init' );

/**
 * Add plugin action links.
 *
 * 
 * @param array $links Plugin links.
 * @return array
 */
function bmspay_blackstone_action_links( $links ) {
	$plugin_links = array(
		'<a href="' . esc_url( admin_url( 'admin.php?page=wc-settings&tab=checkout' ) ) . '">' . esc_html__( 'Settings', 'blackstone-online-gateway' ) . '</a>',
	);
	return array_merge( $plugin_links, $links );
}

add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), 'bmspay_blackstone_action_links' );

/**
 * AJAX handler for clearing plugin logs.
 *
 * 
 * @return void
 */
add_action( 'wp_ajax_bmspay_clear_logs', 'bmspay_ajax_clear_logs' );
function bmspay_ajax_clear_logs() {
	check_ajax_referer( 'bmspay_clear_logs_nonce', 'nonce' );

	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		wp_send_json_error( array( 'message' => 'Unauthorized' ), 403 );
	}

	$upload_dir = wp_upload_dir();
	$logs_dir   = $upload_dir['basedir'] . '/wc-logs';

	$deleted = 0;
	if ( is_dir( $logs_dir ) ) {
		// Delete all bmspay-*.log and place-order-debug-*.log files
		$patterns = array( 'bmspay-*.log', 'place-order-debug-*.log' );
		
		foreach ( $patterns as $pattern ) {
			$files = glob( $logs_dir . '/' . $pattern );
			if ( is_array( $files ) ) {
				foreach ( $files as $file ) {
					if ( is_file( $file ) && unlink( $file ) ) {
						$deleted++;
					}
				}
			}
		}
	}

	wp_send_json_success( array( 'message' => sprintf( __( '%d log files deleted.', 'blackstone-online-gateway' ), $deleted ) ) );
}
