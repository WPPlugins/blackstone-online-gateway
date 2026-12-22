<?php
/**
 * Cart & Checkout Blocks integration
 *
 * Registers the Blackstone gateway as a payment method of the Checkout Block.
 * The card is still charged by BMSPay_Blackstone_Payment::process_payment():
 * the Store API passes the block's payment data to it as $_POST.
 *
 * @package Blackstone_Online_Gateway
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

/**
 * Bmspay_Blocks_Payment_Method class.
 */
final class Bmspay_Blocks_Payment_Method extends AbstractPaymentMethodType {

	/**
	 * Payment method name, the gateway ID.
	 *
	 * @var string
	 */
	protected $name = 'bmspay_blackstone_payment';

	/**
	 * Gateway instance, resolved lazily.
	 *
	 * @var BMSPay_Blackstone_Payment|null
	 */
	private $gateway = null;

	/**
	 * Memoized 3DS client configuration; false until resolved.
	 *
	 * @var array|null|false
	 */
	private $threeds_config = false;

	/**
	 * Load the gateway settings.
	 *
	 * @return void
	 */
	public function initialize() {
		$this->settings = get_option( 'woocommerce_' . $this->name . '_settings', array() );
	}

	/**
	 * Whether the payment method is available in the Checkout Block.
	 *
	 * @return bool
	 */
	public function is_active() {
		return ! empty( $this->settings['enabled'] ) && 'yes' === $this->settings['enabled'];
	}

	/**
	 * Register the block frontend script.
	 *
	 * WooCommerce calls this on every front-end page (to verify dependencies), so
	 * it only registers assets. The 3DS SDK and the stylesheet are enqueued from
	 * get_payment_method_data(), and only on a page that renders the Checkout Block.
	 *
	 * @return array
	 */
	public function get_payment_method_script_handles() {
		$plugin_file = BMSPAY_PLUGIN_PATH . 'blackstone-online-gateway.php';

		wp_register_script( 'bmspay-3ds', Bmspay_Constants::THREEDS_SDK_URL, array(), null, true );

		Bmspay_Wallets::register_assets();

		wp_register_script(
			'bmspay-blocks',
			plugins_url( 'assets/js/bmspay-blocks.js', $plugin_file ),
			array( 'bmspay-wallets', 'wc-blocks-registry', 'wc-blocks-checkout', 'wc-blocks-data-store', 'wc-settings', 'wc-price-format', 'wp-data', 'wp-element', 'wp-html-entities', 'wp-i18n', 'wp-plugins' ),
			Bmspay_Constants::PLUGIN_VERSION,
			true
		);

		wp_register_style(
			'bmspay-blocks',
			plugins_url( 'assets/css/bmspay-blocks.css', $plugin_file ),
			array(),
			Bmspay_Constants::PLUGIN_VERSION
		);

		wp_set_script_translations( 'bmspay-blocks', 'blackstone-online-gateway', BMSPAY_PLUGIN_PATH . 'languages' );

		return array( 'bmspay-blocks' );
	}

	/**
	 * Data exposed to the block script through wcSettings.
	 *
	 * @return array
	 */
	public function get_payment_method_data() {
		$gateway = $this->get_gateway();

		// The Mini-Cart and Cart blocks also request this data (the theme header can
		// carry a Mini-Cart on every page); only the Checkout Block takes payments.
		$is_checkout_block = ! is_admin() && has_block( 'woocommerce/checkout' );
		$threeds           = $is_checkout_block ? $this->get_threeds_config() : null;
		$wallets           = $is_checkout_block && $gateway ? $gateway->get_wallets()->get_client_config() : null;

		if ( $is_checkout_block ) {
			wp_enqueue_style( 'bmspay-blocks' );

			if ( null !== $threeds ) {
				wp_enqueue_script( 'bmspay-3ds' );
			}

			if ( null !== $wallets ) {
				wp_enqueue_style( 'bmspay-wallets' );
			}
		}

		return array(
			'title'       => $gateway ? $gateway->get_title() : __( 'Blackstone', 'blackstone-online-gateway' ),
			'description' => $gateway ? $gateway->get_description() : '',
			// The Checkout Block only lists methods that support "products".
			'supports'    => array_values( array_unique( array_merge( array( 'products' ), $gateway ? $gateway->supports : array() ) ) ),
			'canSaveCard' => is_user_logged_in(),
			'threeds'     => $threeds,
			'wallets'     => $wallets,
			'icons'       => BMSPay_Blackstone_Payment::get_card_brand_icons(),
		);
	}

	/**
	 * 3DS client configuration, or null when 3DS does not apply.
	 *
	 * Only resolved for the Checkout Block on the frontend: the 3DS token call
	 * must not run in the editor or on pages that cannot take a payment.
	 *
	 * @return array|null
	 */
	private function get_threeds_config() {
		if ( false === $this->threeds_config ) {
			$gateway              = $this->get_gateway();
			$this->threeds_config = $gateway ? $gateway->get_3ds_client_config() : null;
		}

		return $this->threeds_config;
	}

	/**
	 * Resolve the registered gateway instance.
	 *
	 * @return BMSPay_Blackstone_Payment|null
	 */
	private function get_gateway() {
		if ( null === $this->gateway && function_exists( 'WC' ) && WC()->payment_gateways() ) {
			$gateways      = WC()->payment_gateways()->payment_gateways();
			$this->gateway = isset( $gateways[ $this->name ] ) ? $gateways[ $this->name ] : null;
		}

		return $this->gateway;
	}
}
