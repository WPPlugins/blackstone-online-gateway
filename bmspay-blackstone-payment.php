<?php
/**
 * Blackstone Payment Gateway for WooCommerce
 *
 * @package Blackstone_Online_Gateway
 * @extends WC_Payment_Gateway_CC
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * BMSPay_Blackstone_Payment class.
 *
 * 
 * @extends WC_Payment_Gateway_CC
 */
class BMSPay_Blackstone_Payment extends WC_Payment_Gateway_CC {

	/**
	 * Option name prefix of the per-order payment lock.
	 */
	const PAYMENT_LOCK_PREFIX = '_bmspay_payment_lock_';

	/**
	 * Seconds after which a payment lock is considered abandoned: longer than the API timeout.
	 */
	const PAYMENT_LOCK_TTL = Bmspay_Constants::API_TIMEOUT + 60;

	/**
	 * Order meta set when a charge got no usable answer and may have gone through.
	 * While it is set, the order is not charged again; the store clears it with
	 * the "Allow Blackstone payment again" order action after checking the portal.
	 */
	const UNCONFIRMED_CHARGE_META = '_bmspay_unconfirmed_charge';

	/**
	 * Order meta: the 3DS transaction that authenticated the order's card payment.
	 */
	const THREE_DS_TRANSACTION_META = '_bmspay_3ds_transaction_id';

	/**
	 * API Client for communicating with Blackstone.
	 *
	 * @var Bmspay_Api_Client
	 */
	protected Bmspay_Api_Client $api_client;

	/**
	 * Request builder for constructing API payloads.
	 *
	 * @var Bmspay_Request_Builder
	 */
	protected Bmspay_Request_Builder $request_builder;

	/**
	 * Response parser for handling API responses.
	 *
	 * @var Bmspay_Response_Parser
	 */
	protected Bmspay_Response_Parser $response_parser;

	/**
	 * Card validator for payment field validation.
	 *
	 * @var Bmspay_Card_Validator
	 */
	protected Bmspay_Card_Validator $card_validator;

	/**
	 * Payment form renderer.
	 *
	 * @var Bmspay_Payment_Form_Renderer
	 */
	protected Bmspay_Payment_Form_Renderer $form_renderer;

	/**
	 * Google Pay and Apple Pay service.
	 *
	 * @var Bmspay_Wallets
	 */
	protected Bmspay_Wallets $wallets;

	/**
	 * Google Pay and Apple Pay setup test.
	 *
	 * @var Bmspay_Wallet_Verifier
	 */
	protected Bmspay_Wallet_Verifier $wallet_verifier;

	/**
	 * Google Pay and Apple Pay settings screen.
	 *
	 * @var Bmspay_Wallet_Settings
	 */
	protected Bmspay_Wallet_Settings $wallet_settings;

	/**
	 * API Username.
	 *
	 * @var string
	 */
	protected string $api_username = '';

	/**
	 * API Password.
	 *
	 * @var string
	 */
	protected string $api_password = '';

	/**
	 * Merchant ID (MID).
	 *
	 * @var string
	 */
	protected string $api_mid = '';

	/**
	 * Client ID (CID).
	 *
	 * @var string
	 */
	protected string $api_cid = '';

	/**
	 * App Type.
	 *
	 * @var string
	 */
	protected string $app_type = '';

	/**
	 * App Key.
	 *
	 * @var string
	 */
	protected string $app_key = '';

	/**
	 * Environment (sandbox/production).
	 *
	 * @var string
	 */
	protected string $environment = 'no';

	/**
	 * 3DS Environment.
	 *
	 * @var string
	 */
	protected string $environment_3ds = 'no';

	/**
	 * Force 3DS in sandbox (bypass gateway API flag).
	 *
	 * @var string
	 */
	protected string $force_3ds_sandbox = 'no';

	/**
	 * Surcharge label.
	 *
	 * @var string
	 */
	protected string $label_surcharge = '';

	/**
	 * Card difference label.
	 *
	 * @var string
	 */
	protected string $label_card_difference = '';

	/**
	 * Debug mode.
	 *
	 * @var string
	 */
	protected string $debug = 'no';

	/**
	 * Google Pay enabled (yes/no).
	 *
	 * @var string
	 */
	protected string $google_pay_enabled = 'no';

	/**
	 * Google Pay merchant ID.
	 *
	 * @var string
	 */
	protected string $google_pay_merchant_id = '';

	/**
	 * Apple Pay enabled (yes/no).
	 *
	 * @var string
	 */
	protected string $apple_pay_enabled = 'no';

	/**
	 * Apple Pay domain verification file content.
	 *
	 * @var string
	 */
	protected string $apple_pay_domain_association = '';

	/**
	 * Constructor.
	 *
	 * 
	 */
	public function __construct() {
		$this->id                 = 'bmspay_blackstone_payment';
		$this->method_title       = __( 'Blackstone', 'blackstone-online-gateway' );
		$this->method_description = __( 'Blackstone Online Gateway Plug-in for WooCommerce', 'blackstone-online-gateway' );
		$this->title             = __( 'Blackstone', 'blackstone-online-gateway' );
		$this->icon              = null;
		$this->has_fields        = true;
		$this->supports          = array( 'default_credit_card_form' );

		$this->init_form_fields();
		$this->init_settings();
		$this->migrate_settings();
		$this->load_settings();

		$this->init_api_clients();

		add_action( 'admin_notices', array( $this, 'do_ssl_check' ) );
		remove_action( 'woocommerce_review_order_after_submit', 'woocommerce_order_submit_button', 10 );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_checkout_assets' ) );
		add_action( 'wp_footer', array( $this, 'output_payment_toggle_script' ) );

		if ( is_admin() ) {
			add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
			add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_scripts' ) );
		}
	}

	/**
	 * Enqueue admin scripts for settings page.
	 *
	 * 
	 * @return void
	 */
	public function enqueue_admin_scripts( $hook ) {
		if ( 'woocommerce_page_wc-settings' !== $hook ) {
			return;
		}

		if ( ! isset( $_GET['section'] ) || $_GET['section'] !== $this->id ) {
			return;
		}

		wp_enqueue_script(
			'bmspay-admin-settings',
			plugins_url( 'assets/js/bmspay-admin-settings.js', __FILE__ ),
			array( 'jquery' ),
			Bmspay_Constants::PLUGIN_VERSION,
			true
		);

		$this->wallet_settings->enqueue_assets();

		wp_localize_script(
			'bmspay-admin-settings',
			'bmspay_admin_params',
			array(
				'clear_logs_nonce'     => wp_create_nonce( 'bmspay_clear_logs_nonce' ),
				'clear_logs_text'     => __( 'Deleting logs...', 'blackstone-online-gateway' ),
				'clear_logs_btn_text' => __( 'Delete Logs', 'blackstone-online-gateway' ),
				'clear_logs_confirm'  => __( 'Are you sure you want to delete all Blackstone plugin logs?', 'blackstone-online-gateway' ),
				'clear_logs_error'    => __( 'Error deleting logs.', 'blackstone-online-gateway' ),
			)
		);
	}

	/**
	 * Move settings saved by earlier versions to their current values.
	 *
	 * @return void
	 */
	protected function migrate_settings() {
		// Blackstone's documentation listed a wrong Google merchant ID, which the
		// field used as its default. Saved settings that still hold it move to the
		// right one (the Google Pay test then has to run again).
		if ( isset( $this->settings['google_pay_merchant_id'] )
			&& Bmspay_Constants::GOOGLE_PAY_LEGACY_MERCHANT_ID === trim( (string) $this->settings['google_pay_merchant_id'] ) ) {
			$this->settings['google_pay_merchant_id'] = Bmspay_Constants::GOOGLE_PAY_DEFAULT_MERCHANT_ID;
			update_option( $this->get_option_key(), $this->settings, 'yes' );

			Bmspay_Wallets::log(
				'warning',
				sprintf(
					'Google merchant ID updated from %1$s to %2$s (Blackstone corrected it).%3$s',
					Bmspay_Constants::GOOGLE_PAY_LEGACY_MERCHANT_ID,
					Bmspay_Constants::GOOGLE_PAY_DEFAULT_MERCHANT_ID,
					isset( $this->settings['google_pay_enabled'] ) && 'yes' === $this->settings['google_pay_enabled']
						? ' Google Pay is hidden at checkout until "Test Google Pay" passes again in the settings.'
						: ''
				)
			);
		}
	}

	/**
	 * Copy the saved settings into the gateway properties.
	 *
	 * @return void
	 */
	protected function load_settings() {
		foreach ( $this->settings as $setting_key => $value ) {
			$this->{$setting_key} = $this->sanitize_setting( $setting_key, $value );
		}
	}

	/**
	 * Save the settings form.
	 *
	 * The properties are reloaded so the page rendered after the save, and the
	 * wallet check below, use the new values.
	 *
	 * @return bool
	 */
	public function process_admin_options() {
		$previous = $this->settings;
		$saved    = parent::process_admin_options();

		$this->load_settings();
		$this->wallet_settings->after_save( is_array( $previous ) ? $previous : array() );
		$this->load_settings();

		// Read the merchant settings (3D Secure, fees) from Blackstone again on the next page.
		delete_transient( $this->get_merchant_settings_cache_key() );

		return $saved;
	}

	/**
	 * Settings markup for "title" fields: wallet sections and wallet test rows
	 * have their own markup.
	 *
	 * @param string $key  Field key.
	 * @param array  $data Field definition.
	 * @return string
	 */
	public function generate_title_html( $key, $data ) {
		if ( ! empty( $data['bmspay_wallet_section'] ) ) {
			return $this->wallet_settings->render_section( $this->get_field_key( $key ), $data );
		}

		if ( ! empty( $data['bmspay_wallet_test'] ) ) {
			return $this->wallet_settings->render_test_row( $data );
		}

		if ( ! empty( $data['bmspay_3ds_status'] ) ) {
			return $this->render_3ds_status( $data );
		}

		return parent::generate_title_html( $key, $data );
	}

	/**
	 * Whether 3D Secure applies to card payments right now, and what to do if not.
	 *
	 * @return array{ active: bool, message: string }
	 */
	public function get_3ds_status(): array {
		if ( 'yes' !== $this->enabled ) {
			return array(
				'active'  => false,
				'message' => __( 'Turn on the gateway and save to check 3D Secure with Blackstone.', 'blackstone-online-gateway' ),
			);
		}

		$merchant = $this->get_cached_surcharge_data();

		if ( isset( $merchant['response_ApiAvailable'] ) && false === $merchant['response_ApiAvailable'] ) {
			return array(
				'active'  => false,
				'message' => __( 'Could not reach Blackstone to check 3D Secure. Reload the page to try again.', 'blackstone-online-gateway' ),
			);
		}

		$plugin_on     = 'yes' === $this->get_environment_3ds();
		$blackstone_on = ! empty( $merchant['response_ThreeDSecureEnabled'] );
		$forced        = 'yes' === $this->force_3ds_sandbox && $this->is_test_environment();

		if ( $plugin_on && $blackstone_on ) {
			$message = __( 'On. Every payment with a new card, guests included, must pass 3D Secure.', 'blackstone-online-gateway' );
		} elseif ( $plugin_on && $forced ) {
			$message = __( 'On, forced for Sandbox. For Production, ask Blackstone to activate 3D Secure for your account.', 'blackstone-online-gateway' );
		} elseif ( $plugin_on ) {
			$message = __( 'Off. 3D Secure is not activated for your account in Blackstone. Ask Blackstone to activate it.', 'blackstone-online-gateway' );
		} elseif ( $blackstone_on ) {
			$message = __( 'Off. Blackstone has 3D Secure activated for your account: turn on "Enable 3D Secure" above and save.', 'blackstone-online-gateway' );
		} else {
			$message = __( 'Off. Turn on "Enable 3D Secure" above and ask Blackstone to activate 3D Secure for your account.', 'blackstone-online-gateway' );
		}

		return array(
			'active'  => $plugin_on && ( $blackstone_on || $forced ),
			'message' => $message,
		);
	}

	/**
	 * Settings row with the 3D Secure status.
	 *
	 * @param array $data Field definition.
	 * @return string
	 */
	protected function render_3ds_status( array $data ): string {
		$status = $this->get_3ds_status();

		ob_start();
		?>
		<tr valign="top" class="bmspay-3ds-status-row">
			<th scope="row" class="titledesc"><?php echo esc_html( $data['title'] ); ?></th>
			<td class="forminp">
				<p class="bmspay-3ds-status <?php echo $status['active'] ? 'is-pass' : 'is-fail'; ?>">
					<span class="dashicons <?php echo $status['active'] ? 'dashicons-yes-alt' : 'dashicons-warning'; ?>" aria-hidden="true"></span>
					<strong><?php echo esc_html( $status['message'] ); ?></strong>
				</p>
				<?php if ( ! $status['active'] ) : ?>
					<p class="description"><?php esc_html_e( 'Without 3D Secure, nothing stops someone from testing stolen cards on your checkout.', 'blackstone-online-gateway' ); ?></p>
				<?php endif; ?>
				<p class="description"><?php esc_html_e( 'Google Pay and Apple Pay payments do not use 3D Secure. Blackstone is asked again each time you save these settings.', 'blackstone-online-gateway' ); ?></p>
			</td>
		</tr>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Settings markup for a wallet's on/off switch.
	 *
	 * @param string $key  Field key.
	 * @param array  $data Field definition.
	 * @return string
	 */
	public function generate_bmspay_wallet_toggle_html( $key, $data ) {
		return $this->wallet_settings->render_toggle( $key, $this->get_field_key( $key ), $data );
	}

	/**
	 * Save a wallet's on/off switch as yes/no.
	 *
	 * @param string $key   Field key.
	 * @param mixed  $value Posted value.
	 * @return string
	 */
	public function validate_bmspay_wallet_toggle_field( $key, $value ) {
		return $this->validate_checkbox_field( $key, $value );
	}

	/**
	 * Initialize API client instances.
	 *
	 * 
	 * @return void
	 */
	protected function init_api_clients() {
		$this->api_client       = new Bmspay_Api_Client( $this );
		$this->request_builder  = new Bmspay_Request_Builder( $this );
		$this->response_parser  = new Bmspay_Response_Parser();
		$this->card_validator   = new Bmspay_Card_Validator();
		$this->form_renderer    = new Bmspay_Payment_Form_Renderer( $this );
		$this->wallet_verifier  = new Bmspay_Wallet_Verifier( $this, $this->api_client, $this->response_parser );
		$this->wallets          = new Bmspay_Wallets( $this, $this->wallet_verifier );
		$this->wallet_settings  = new Bmspay_Wallet_Settings( $this, $this->wallet_verifier );
	}

	/**
	 * Available only in the store's base currency.
	 *
	 * Blackstone charges the amount in the merchant account's currency; the
	 * request carries no currency. With a currency switcher, an order in another
	 * currency would be charged the same number in the account's currency.
	 *
	 * @return bool
	 */
	public function is_available() {
		return parent::is_available() && self::is_store_currency( get_woocommerce_currency() );
	}

	/**
	 * Whether a currency is the store's base currency, the one Blackstone charges in.
	 *
	 * @param string $currency Currency code.
	 * @return bool
	 */
	public static function is_store_currency( string $currency ): bool {
		return strtoupper( $currency ) === strtoupper( (string) get_option( 'woocommerce_currency' ) );
	}

	/**
	 * Initialize form fields for gateway settings.
	 *
	 * 
	 * @return void
	 */
	public function init_form_fields() {
		$this->form_fields = include __DIR__ . '/includes/settings-bmspay.php';
	}

	/**
	 * Enqueue frontend assets for checkout page.
	 *
	 * 
	 * @return void
	 */
	public function enqueue_checkout_assets() {
		if ( $this->enabled !== 'yes' ) {
			return;
		}

		if ( ! is_checkout() && ! is_wc_endpoint_url( 'order-pay' ) ) {
			return;
		}

		// The Checkout Block brings its own form and 3DS handling (bmspay-blocks.js).
		if ( $this->is_block_checkout_page() ) {
			return;
		}

		wp_enqueue_style(
			'bmspay-payment-form',
			plugins_url( 'assets/css/bmspay-payment-form.css', __FILE__ ),
			array(),
			Bmspay_Constants::PLUGIN_VERSION
		);

		wp_enqueue_style(
			'sweetalert2',
			'https://cdn.jsdelivr.net/npm/sweetalert2@11.26.24/dist/sweetalert2.min.css',
			array(),
			'11.26.24'
		);

		wp_enqueue_script(
			'bmspay-payment-form',
			plugins_url( 'assets/js/bmspay-payment-form.js', __FILE__ ),
			array( 'jquery' ),
			Bmspay_Constants::PLUGIN_VERSION,
			true
		);

		wp_enqueue_script(
			'sweetalert2',
			'https://cdn.jsdelivr.net/npm/sweetalert2@11.26.24/dist/sweetalert2.min.js',
			array( 'jquery' ),
			'11.26.24',
			true
		);

		$this->enqueue_3ds_assets();
		$this->enqueue_wallet_assets();

		wp_enqueue_script(
			'payment-method-custom',
			plugins_url( 'assets/js/payment-method-custom.js', __FILE__ ),
			array( 'jquery' ),
			Bmspay_Constants::PLUGIN_VERSION,
			true
		);
	}

	/**
	 * Output inline script for payment method toggle.
	 *
	 * @return void
	 */
public function output_payment_toggle_script() {
		if ( ! is_checkout() || $this->is_block_checkout_page() ) {
			return;
		}
		?>
		<script type="text/javascript">
		(function() {
			if (typeof jQuery === 'undefined') return;
			var $ = jQuery;
			function doToggle() {
				// No choice at all for guests: they only pay with a new card.
				var selected = $('input[name="wc-saved-payment-token"]:checked').val();
				if (!selected || selected === 'new') {
					$('#new-payment-method').show();
					$('#save-card-wrapper').show();
					$('#save_card_field').show();
				} else {
					$('#new-payment-method').hide();
					$('#save-card-wrapper').hide();
					$('#save_card_field').hide();
				}
			}
			setTimeout(doToggle, 100);
			$('body').on('change', 'input[name="wc-saved-payment-token"]', doToggle);
		})();
		</script>
		<?php
	}

	/**
	 * Whether the current page renders the Checkout Block instead of the classic form.
	 *
	 * The pay-for-order page always uses the classic form.
	 *
	 * @return bool
	 */
	protected function is_block_checkout_page(): bool {
		return ! is_wc_endpoint_url( 'order-pay' ) && has_block( 'woocommerce/checkout' );
	}

	/**
	 * Enqueue 3D Secure assets when applicable.
	 *
	 * 
	 * @return void
	 */
	protected function enqueue_3ds_assets() {
		$client_config = $this->get_3ds_client_config();

		if ( null === $client_config ) {
			return;
		}

		wp_enqueue_script(
			'bmspay-3ds',
			Bmspay_Constants::THREEDS_SDK_URL,
			array(),
			null,
			true
		);
		$this->log_debug( '3DS: enqueued bmspay-3ds script' );

		wp_enqueue_script(
			'bmspay-checkout',
			plugins_url( 'assets/js/bmspay-checkout.js', __FILE__ ),
			array( 'jquery', 'sweetalert2', 'bmspay-3ds' ),
			Bmspay_Constants::PLUGIN_VERSION,
			true
		);
		$this->log_debug( '3DS: enqueued bmspay-checkout script' );

		wp_localize_script(
			'bmspay-checkout',
			'bmspay_checkout_params',
			array_merge(
				$client_config,
				array(
					'total' => $this->get_order_total_for_3ds(),
					'i18n'  => self::get_checkout_i18n(),
				)
			)
		);
	}

	/**
	 * Texts shown by the classic checkout script, in the store's language.
	 *
	 * @return array<string, string>
	 */
	protected static function get_checkout_i18n(): array {
		return array(
			'error'             => __( 'Error', 'blackstone-online-gateway' ),
			'success'           => __( 'Success', 'blackstone-online-gateway' ),
			'notice'            => __( 'Notice', 'blackstone-online-gateway' ),
			'ok'                => __( 'OK', 'blackstone-online-gateway' ),
			'loading'           => __( 'Loading', 'blackstone-online-gateway' ),
			'pleaseWait'        => __( 'Please wait…', 'blackstone-online-gateway' ),
			'threedsTitle'      => __( '3D Secure verification', 'blackstone-online-gateway' ),
			'threedsProcessing' => __( 'Processing security verification…', 'blackstone-online-gateway' ),
			'threedsKeepOpen'   => __( 'Please do not close this window.', 'blackstone-online-gateway' ),
			'threedsNoStart'    => __( '3D Secure verification could not start. Please reload the page and try again.', 'blackstone-online-gateway' ),
			'threedsFailed'     => __( '3D Secure verification failed. Please try again.', 'blackstone-online-gateway' ),
			'threedsDeclined'   => __( '3D Secure Verification Failed', 'blackstone-online-gateway' ),
			'threedsRefresh'    => __( 'Could not refresh the 3D Secure credentials.', 'blackstone-online-gateway' ),
			'connectionError'   => __( 'Unknown connection error.', 'blackstone-online-gateway' ),
			'invalidCard'       => __( 'Please enter a valid card number.', 'blackstone-online-gateway' ),
			'invalidExpiry'     => __( 'Please enter a valid expiry date (MM/YY) that has not passed.', 'blackstone-online-gateway' ),
			'invalidCvv'        => __( 'Please enter a valid security code (CVV): 3 or 4 digits.', 'blackstone-online-gateway' ),
		);
	}

	/**
	 * Enqueue the Google Pay and Apple Pay buttons for the classic checkout.
	 *
	 * Not on the pay-for-order page: it submits a regular form, so the Apple Pay
	 * sheet could not be told whether the charge succeeded.
	 *
	 * @return void
	 */
	protected function enqueue_wallet_assets() {
		if ( is_wc_endpoint_url( 'order-pay' ) ) {
			return;
		}

		$config = $this->wallets->get_client_config();

		if ( null === $config ) {
			return;
		}

		Bmspay_Wallets::register_assets();

		wp_enqueue_style( 'bmspay-wallets' );

		wp_enqueue_script(
			'bmspay-wallets-classic',
			plugins_url( 'assets/js/bmspay-wallets-classic.js', __FILE__ ),
			array( 'jquery', 'bmspay-wallets' ),
			Bmspay_Constants::PLUGIN_VERSION,
			true
		);

		wp_localize_script( 'bmspay-wallets-classic', 'bmspay_wallets_params', $config );
	}

	/**
	 * Whether the wallet buttons are shown in the classic payment form.
	 *
	 * @return bool
	 */
	public function show_wallets_in_classic_form(): bool {
		return ! is_wc_endpoint_url( 'order-pay' ) && $this->wallets->has_enabled_wallets();
	}

	/**
	 * Get the parameters the 3DS client SDK needs, fetching the credentials if required.
	 *
	 * Shared by the classic checkout and the Cart & Checkout Blocks integration.
	 *
	 * @return array|null Null when 3DS does not apply or the credentials are unavailable.
	 */
	public function get_3ds_client_config() {
		if ( ! $this->should_process_3ds() ) {
			$surcharge_data = $this->get_cached_surcharge_data();
			$this->log_debug( '3DS: not applied — API enabled=' . var_export( ! empty( $surcharge_data['response_ThreeDSecureEnabled'] ), true ) . ', Plugin enabled=' . var_export( $this->get_environment_3ds() === 'yes', true ) . ', Force sandbox=' . var_export( $this->force_3ds_sandbox === 'yes' && $this->is_test_environment(), true ) );
			return null;
		}

		$credentials = $this->get_3ds_credentials();

		if ( is_wp_error( $credentials ) ) {
			$this->log_debug( '3DS: credentials unavailable: ' . $credentials->get_error_message() );
			return null;
		}

		$api_key = $credentials['ApiKey'];
		$token   = $credentials['Token'];

		if ( WC()->session ) {
			WC()->session->set( 'threed_secure_apikey', $api_key );
			WC()->session->set( 'threed_secure_token', $token );
		}

		return array(
			'apiKey'            => $api_key,
			'token'             => $token,
			'endpoint'          => $this->api_client->get_3ds_endpoint(),
			'currency'          => $this->get_3ds_currency_code(),
			'logAjaxUrl'        => admin_url( 'admin-ajax.php' ),
			'logNonce'          => wp_create_nonce( 'bmspay_3ds_client_log' ),
			'refreshTokenNonce' => wp_create_nonce( 'bmspay_3ds_refresh_token' ),
		);
	}

	/**
	 * Force-refresh the cached 3DS credentials.
	 *
	 * Called by the AJAX handler when the JS SDK gets a 401 from the 3DS API,
	 * which means the cached JWT was rejected (expired or revoked).
	 *
	 * @return array|WP_Error { apiKey, token } on success, WP_Error otherwise.
	 */
	public function refresh_3ds_token() {
		$credentials = $this->get_3ds_credentials( true );

		if ( is_wp_error( $credentials ) ) {
			$this->log_debug( '3DS: refresh_3ds_token failed: ' . $credentials->get_error_message() );
			if ( WC()->session ) {
				WC()->session->set( 'threed_secure_apikey', '' );
				WC()->session->set( 'threed_secure_token', '' );
			}
			return $credentials;
		}

		if ( WC()->session ) {
			WC()->session->set( 'threed_secure_apikey', $credentials['ApiKey'] );
			WC()->session->set( 'threed_secure_token', $credentials['Token'] );
		}

		$this->log_debug( '3DS: credentials refreshed via AJAX.' );

		return array(
			'apiKey' => $credentials['ApiKey'],
			'token'  => $credentials['Token'],
		);
	}

	/**
	 * The 3DS API key and JWT that Blackstone issues for this merchant.
	 *
	 * Cached for five minutes, so checkout page updates do not each wait for
	 * Blackstone; the JWT itself is valid for an hour.
	 *
	 * @param bool $refresh Ignore the cache (the 3DS API rejected the cached JWT).
	 * @return array|WP_Error { ApiKey, Token }
	 */
	protected function get_3ds_credentials( bool $refresh = false ) {
		$cache_key = 'bmspay_3ds_token_' . substr( md5( $this->get_api_mid() . $this->get_api_cid() . $this->get_environment() ), 0, 12 );

		if ( $refresh ) {
			delete_transient( $cache_key );
		} else {
			$cached = get_transient( $cache_key );
			if ( is_array( $cached ) && ! empty( $cached['ApiKey'] ) && ! empty( $cached['Token'] ) ) {
				return $cached;
			}
		}

		$data = $this->api_client->get_threeds_token();

		if ( is_wp_error( $data ) ) {
			return $data;
		}

		$credentials = array(
			'ApiKey' => isset( $data['ApiKey'] ) ? (string) $data['ApiKey'] : '',
			'Token'  => isset( $data['Token'] ) ? (string) $data['Token'] : '',
		);

		if ( '' === $credentials['ApiKey'] || '' === $credentials['Token'] ) {
			return new WP_Error( 'bmspay_3ds_empty_token', __( 'Empty 3DS credentials returned from gateway', 'blackstone-online-gateway' ) );
		}

		set_transient( $cache_key, $credentials, 5 * MINUTE_IN_SECONDS );
		$this->log_debug( '3DS: credentials fetched from Blackstone.' );

		return $credentials;
	}

	/**
	 * Convert WooCommerce currency to ISO 4217 numeric code for 3DS API.
	 *
	 * @return string ISO 4217 numeric currency code (default: '840' for USD)
	 */
	protected function get_3ds_currency_code() {
		$currency_map = array(
			'USD' => '840',
			'EUR' => '978',
			'GBP' => '826',
			'JPY' => '392',
			'CAD' => '124',
			'AUD' => '036',
			'MXN' => '484',
		);

		$wc_currency = function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : 'USD';
		return isset( $currency_map[ $wc_currency ] ) ? $currency_map[ $wc_currency ] : '840';
	}

	/**
	 * Convert WooCommerce country code (alpha-2) to ISO 3166-1 numeric code for 3DS API.
	 *
	 * @param string $country_code Alpha-2 country code (e.g., "US", "ES", "GB").
	 * @return string Numeric country code (e.g., "840", "724", "826").
	 */
	protected function get_3ds_country_code( $country_code ) {
		$country_map = array(
			'US' => '840',
			'ES' => '724',
			'GB' => '826',
			'FR' => '250',
			'DE' => '276',
			'IT' => '380',
			'CA' => '124',
			'AU' => '036',
			'JP' => '392',
			'CN' => '156',
			'IN' => '356',
			'BR' => '076',
			'MX' => '484',
			'NL' => '528',
			'SE' => '752',
			'CH' => '756',
			'BE' => '056',
			'AT' => '040',
		);

		return isset( $country_map[ strtoupper( $country_code ) ] ) ? $country_map[ strtoupper( $country_code ) ] : '840';
	}

	/**
	 * Get current order total for 3DS processing.
	 *
	 *
	 * @return float
	 */
	protected function get_order_total_for_3ds() {
		// The pay-for-order page is also a checkout page, but it charges the order, not the cart.
		if ( is_wc_endpoint_url( 'order-pay' ) ) {
			$order = wc_get_order( absint( get_query_var( 'order-pay' ) ) );
			return $order && bmspay_is_order_pay_request_for( $order ) ? (float) $order->get_total() : 0.0;
		}

		if ( is_checkout() && WC()->cart && is_callable( array( WC()->cart, 'get_total' ) ) ) {
			return (float) WC()->cart->get_total( 'edit' );
		}

		return 0.0;
	}

	/**
	 * Output payment fields on checkout.
	 *
	 * 
	 * @return void
	 */
	public function payment_fields() {
		$this->form_renderer->render();
	}

	/**
	 * Get cached surcharge data from API or default.
	 *
	 * 
	 * @return array
	 */
	public function get_cached_surcharge_data() {
		if ( $this->enabled !== 'yes' ) {
			return $this->get_default_surcharge_data();
		}

		$cache_key      = $this->get_merchant_settings_cache_key();
		$surcharge_data = get_transient( $cache_key );

		if ( $surcharge_data === false ) {
			$surcharge_data = $this->fetch_merchant_settings();

			if ( $surcharge_data === false ) {
				$unavailable                          = $this->get_default_surcharge_data();
				$unavailable['response_ApiAvailable'] = false;

				// Remember the failure for a minute, so a down API does not slow every page.
				set_transient( $cache_key, $unavailable, MINUTE_IN_SECONDS );

				return $unavailable;
			}

			set_transient( $cache_key, $surcharge_data, HOUR_IN_SECONDS );
		}

		return $surcharge_data;
	}

	/**
	 * Cache key for the merchant settings read from Blackstone (per account and environment).
	 *
	 * @return string
	 */
	protected function get_merchant_settings_cache_key(): string {
		return 'bmspay_surcharge_' . substr( md5( $this->get_api_mid() . $this->get_api_cid() . $this->get_api_username() . $this->get_environment() ), 0, 12 );
	}

	/**
	 * Fetch merchant settings from Blackstone API.
	 *
	 * 
	 * @return array
	 */
	protected function fetch_merchant_settings() {
		$response = $this->api_client->get_merchant_settings();

		if ( is_wp_error( $response ) ) {
			return false;
		}

		return $this->response_parser->parse_merchant_settings( $response );
	}

	/**
	 * Get default surcharge data structure.
	 *
	 * 
	 * @return array
	 */
	protected function get_default_surcharge_data(): array {
		return array(
			'response_SurchargeEnabled'        => false,
			'response_SurchargePercent'        => 0,
			'response_CardDifferenceEnabled'   => false,
			'response_CardDifferencePercent'   => 0,
			'response_ThreeDSecureEnabled'     => false,
			'response_ApiAvailable'            => true,
		);
	}

	/**
	 * Process payment for given order.
	 *
	 * 
	 * @param int $order_id Order ID.
	 * @return array
	 */
	public function process_payment( $order_id ) {
		$customer_order = wc_get_order( $order_id );

		if ( ! $customer_order ) {
			return array( 'result' => 'failure' );
		}

		$surcharge_data = $this->get_cached_surcharge_data();

		if ( isset( $surcharge_data['response_ApiAvailable'] ) && $surcharge_data['response_ApiAvailable'] === false ) {
			wc_add_notice(
				__( 'Payment is temporarily unavailable. Please try again in a few minutes.', 'blackstone-online-gateway' ),
				'error'
			);
			return array( 'result' => 'failure' );
		}

		if ( ! $this->acquire_payment_lock( $order_id ) ) {
			wc_add_notice( __( 'A payment is already being processed for this order. Please wait.', 'blackstone-online-gateway' ), 'error' );
			return array( 'result' => 'failure' );
		}

		try {
			// Checked under the lock, on a fresh copy: another request may have just paid it.
			$customer_order = wc_get_order( $order_id );
			if ( ! $customer_order || $customer_order->is_paid() ) {
				wc_add_notice( __( 'This order has already been paid.', 'blackstone-online-gateway' ), 'error' );
				return array( 'result' => 'failure' );
			}

			if ( ! self::is_store_currency( $customer_order->get_currency() ) ) {
				Bmspay_Logger::warning( sprintf( 'Order #%1$d not charged: currency %2$s is not the store currency.', $order_id, $customer_order->get_currency() ) );
				wc_add_notice( __( 'This payment method is not available for this currency.', 'blackstone-online-gateway' ), 'error' );
				return array( 'result' => 'failure' );
			}

			// An earlier charge got no answer and may have gone through.
			if ( '' !== $customer_order->get_meta( self::UNCONFIRMED_CHARGE_META, true ) ) {
				Bmspay_Logger::warning( sprintf( 'Order #%d: charge refused, an earlier charge is unconfirmed.', $order_id ) );
				wc_add_notice( __( 'We could not confirm your previous payment attempt for this order. To avoid charging you twice, please contact us before trying again.', 'blackstone-online-gateway' ), 'error' );
				return array( 'result' => 'failure' );
			}

			$this->api_client->set_log_context( $order_id, 'sale' );

			// Safety net: ensure persisted total matches current items before charging.
			// The pay-page template_redirect handler normally already did this, so this
			// call only triggers when the order changed between page-load and submit.
			bmspay_ensure_order_total_consistency( $customer_order );
			bmspay_cap_order_fees( $customer_order );

			if ( bmspay_add_missing_order_fees( $customer_order ) ) {
				wc_add_notice( __( 'The order total was updated to include the card fee. Please review it and pay again.', 'blackstone-online-gateway' ), 'error' );
				$this->api_client->clear_log_context();
				return array( 'result' => 'failure' );
			}

			// Google Pay and Apple Pay authenticate the cardholder in the wallet itself,
			// so they skip the 3DS step of the card form.
			if ( Bmspay_Wallets::is_wallet_payment_posted() ) {
				$result = $this->process_wallet_payment( $customer_order );
				$this->api_client->clear_log_context();
				return $result;
			}

			$secure_data           = '';
			$secure_transaction_id = '';

			// The classic checkout always renders the field, so an empty one means the order was
			// posted before 3D Secure answered: treat it as missing.
			$threeds_field    = isset( $_POST['threeds_response'] ) ? trim( (string) wp_unslash( $_POST['threeds_response'] ) ) : null;
			$has_3ds_response = null !== $threeds_field && '' !== $threeds_field;

			if ( $this->should_process_3ds() && ! $has_3ds_response ) {
				if ( ! $this->validate_fields() ) {
					$this->api_client->clear_log_context();
					return array( 'result' => 'failure' );
				}
			}

			$token_id_value   = isset( $_POST['wc-saved-payment-token'] ) ? sanitize_text_field( wp_unslash( $_POST['wc-saved-payment-token'] ) ) : 'new';
			$is_token_payment = isset( $_POST['wc-saved-payment-token'] ) && $token_id_value !== 'new';

			if ( $this->should_process_3ds() && ! $is_token_payment ) {
				if ( ! $has_3ds_response ) {
					$this->log_warning( '3DS: process_payment reached without a 3DS result (threeds_response ' . ( null === $threeds_field ? 'missing' : 'empty' ) . ') — order #' . $order_id );
					wc_add_notice(
						__( '3D Secure verification is required but no verification response was received. Please try again.', 'blackstone-online-gateway' ),
						'error'
					);
					$this->api_client->clear_log_context();
					return array( 'result' => 'failure' );
				}

				$this->log_debug( '3DS: threeds_response received for order #' . $order_id . ', processing...' );
				$result = $this->process_3ds_response( (int) $order_id );
				if ( ! $result['success'] ) {
					wc_add_notice( wp_strip_all_tags( $result['message'] ), 'error' );
					$this->api_client->clear_log_context();
					return array( 'result' => 'failure' );
				}
				$secure_data           = $result['authentication_value'];
				$secure_transaction_id = $result['transaction_id'];

				$this->log_debug( '3DS: Auth accepted — transaction_id=' . $secure_transaction_id . ', auth_value_len=' . strlen( $secure_data ) );
			}

			$result = null;
			if ( $is_token_payment ) {
				$result = $this->process_token_payment( $customer_order, $secure_data, $secure_transaction_id );
			} else {
				$result = $this->process_card_payment( $customer_order, $secure_data, $secure_transaction_id );
			}

			$this->api_client->clear_log_context();

			return $result;
		} finally {
			$this->release_payment_lock( $order_id );
		}
	}

	/**
	 * Lock an order while it is being charged, so two requests cannot charge it twice.
	 *
	 * @param int $order_id Order ID.
	 * @return bool False when another request holds the lock.
	 */
	protected function acquire_payment_lock( $order_id ): bool {
		return Bmspay_Lock::acquire( self::PAYMENT_LOCK_PREFIX . absint( $order_id ), self::PAYMENT_LOCK_TTL );
	}

	/**
	 * Release the lock taken by acquire_payment_lock().
	 *
	 * @param int $order_id Order ID.
	 * @return void
	 */
	protected function release_payment_lock( $order_id ): void {
		Bmspay_Lock::release( self::PAYMENT_LOCK_PREFIX . absint( $order_id ) );
	}

	/**
	 * Whether a failed request may still have been processed by Blackstone.
	 *
	 * @param WP_Error $error Error from Bmspay_Api_Client.
	 * @return bool
	 */
	public static function is_unknown_outcome( WP_Error $error ): bool {
		// Refused by the plugin before sending: nothing reached Blackstone.
		if ( Bmspay_Api_Client::ERROR_NOT_SENT === $error->get_error_code() ) {
			return false;
		}

		$data      = $error->get_error_data();
		$http_code = is_array( $data ) && isset( $data['http_code'] ) ? (int) $data['http_code'] : 0;

		// Host not found, connection refused, or TLS handshake failed: the request never reached Blackstone.
		if ( 0 === $http_code && 'blackstone_network_error' === $error->get_error_code()
			&& preg_match( '/cURL error (6|7|35|51|60):/', $error->get_error_message() ) ) {
			return false;
		}

		// No HTTP answer, a 5xx, or a 2xx that could not be read. A 4xx is a definite rejection.
		return $http_code < 400 || $http_code >= 500;
	}

	/**
	 * Whether 3D Secure applies to card payments (for the AJAX endpoints).
	 *
	 * @return bool
	 */
	public function is_3ds_active(): bool {
		return 'yes' === $this->enabled && (bool) $this->should_process_3ds();
	}

	/**
	 * Check if 3DS should be processed.
	 *
	 * 
	 * @return bool
	 */
	protected function should_process_3ds() {
		$surcharge_data         = $this->get_cached_surcharge_data();
		$threeds_api_enabled    = ! empty( $surcharge_data['response_ThreeDSecureEnabled'] );
		$threeds_plugin_enabled = $this->get_environment_3ds() === 'yes';
		$force_sandbox          = $this->force_3ds_sandbox === 'yes' && $this->is_test_environment();

		return $threeds_plugin_enabled && ( $threeds_api_enabled || $force_sandbox );
	}

	/**
	 * Process 3D Secure response.
	 *
	 * 
	 * @return array
	 */
	protected function process_3ds_response( int $order_id ) {
		if ( ! isset( $_POST['threeds_response'] ) ) {
			return array(
				'success' => false,
				'message' => __( 'No 3DS response received.', 'blackstone-online-gateway' ),
			);
		}

		$raw_response = sanitize_textarea_field( wp_unslash( $_POST['threeds_response'] ) );

		// Decode to log the status before full parse.
		$decoded = json_decode( $raw_response, true );
		$status  = is_array( $decoded ) && isset( $decoded['status'] ) ? $decoded['status'] : 'unknown';
		$this->log_debug( '3DS: Response received — status=' . $status );

		$result = $this->response_parser->parse_3ds_response( $raw_response );

		if ( ! $result['success'] ) {
			$this->log_warning( '3DS: Rejected — status=' . $status . ' message=' . $result['message'] );
			return $result;
		}

		// The browser's result only says which authentication to look at: anyone can
		// post status Y. The result used for the charge is read from the 3DS provider.
		$verified = $this->verify_3ds_result( $result['transaction_id'], $order_id );

		if ( is_wp_error( $verified ) ) {
			$this->log_warning( sprintf( '3DS: order #%d not charged, result not confirmed (%s): %s', $order_id, $verified->get_error_code(), $verified->get_error_message() ) );

			return array(
				'success' => false,
				'message' => __( '3D Secure verification could not be confirmed. Please try again.', 'blackstone-online-gateway' ),
			);
		}

		$this->log_debug( '3DS: Confirmed with the 3DS provider — transaction_id=' . $verified['transaction_id'] );

		return $verified;
	}

	/**
	 * Read a 3DS authentication result from the 3DS provider (3dsintegrator).
	 *
	 * Uses the merchant's 3DS credentials from Blackstone. The result must be a
	 * successful authentication (Y or A), and is accepted for one order only.
	 * The provider does not return the amount or the card, so those cannot be
	 * compared with the order.
	 *
	 * @param string $transaction_id 3DS transaction ID posted with the order.
	 * @param int    $order_id       Order being paid.
	 * @return array|WP_Error Same shape as Bmspay_Response_Parser::parse_3ds_data(), with the provider's values.
	 */
	protected function verify_3ds_result( string $transaction_id, int $order_id ) {
		if ( ! preg_match( '/^[A-Za-z0-9-]{8,128}$/', $transaction_id ) ) {
			return new WP_Error( 'bmspay_3ds_invalid_id', 'Malformed 3DS transaction ID.' );
		}

		$credentials = $this->get_3ds_credentials();
		if ( is_wp_error( $credentials ) ) {
			return $credentials;
		}

		$data = $this->api_client->get_3ds_result( $transaction_id, $credentials['ApiKey'], $credentials['Token'] );

		// The cached JWT may have expired: fetch a new one once.
		if ( is_wp_error( $data ) && 401 === (int) ( $data->get_error_data()['http_code'] ?? 0 ) ) {
			$credentials = $this->get_3ds_credentials( true );
			if ( is_wp_error( $credentials ) ) {
				return $credentials;
			}
			$data = $this->api_client->get_3ds_result( $transaction_id, $credentials['ApiKey'], $credentials['Token'] );
		}

		if ( is_wp_error( $data ) ) {
			return $data;
		}

		// The provider's answer does not repeat the transaction ID.
		$data['threeDsTransactionId'] = $transaction_id;
		$result                       = $this->response_parser->parse_3ds_data( $data );

		if ( ! $result['success'] ) {
			return new WP_Error(
				'bmspay_3ds_not_authenticated',
				sprintf( 'Status %s at the 3DS provider: %s', isset( $data['status'] ) ? (string) $data['status'] : 'none', $result['message'] )
			);
		}

		$claimed = $this->claim_3ds_transaction( $transaction_id, $order_id );

		return is_wp_error( $claimed ) ? $claimed : $result;
	}

	/**
	 * Record a 3DS transaction on the order, unless another order already used it.
	 *
	 * The check and the write run under a lock, so two orders posted at the same
	 * time cannot both claim it. The same order may claim it again (a retry after
	 * a declined sale). The ID also lets support find the authentication in the
	 * Blackstone portal.
	 *
	 * @param string $transaction_id 3DS transaction ID.
	 * @param int    $order_id       Order being paid.
	 * @return true|WP_Error
	 */
	protected function claim_3ds_transaction( string $transaction_id, int $order_id ) {
		$lock = '_bmspay_3ds_claim_' . md5( $transaction_id );

		if ( ! Bmspay_Lock::acquire( $lock, 30 ) ) {
			return new WP_Error( 'bmspay_3ds_busy', '3DS transaction is being used by another request.' );
		}

		try {
			// The CPT order store discards wc_get_orders()'s meta_query. Query
			// WordPress posts directly there, and WooCommerce tables only with HPOS.
			$meta_query = array(
				array(
					'key'   => self::THREE_DS_TRANSACTION_META,
					'value' => $transaction_id,
				),
			);
			if ( class_exists( \Automattic\WooCommerce\Utilities\OrderUtil::class )
				&& \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ) {
				$used_by = wc_get_orders(
					array(
						'type'       => 'shop_order',
						'limit'      => 1,
						'return'     => 'ids',
						'exclude'    => array( $order_id ),
						'meta_query' => $meta_query,
					)
				);
			} else {
				$used_by = get_posts(
					array(
						'post_type'   => 'shop_order',
						'post_status' => array_keys( wc_get_order_statuses() ),
						'numberposts' => 1,
						'fields'      => 'ids',
						'exclude'     => array( $order_id ),
						'meta_query'  => $meta_query,
					)
				);
			}

			if ( ! empty( $used_by ) ) {
				return new WP_Error( 'bmspay_3ds_reused', sprintf( '3DS transaction already used for order #%d.', (int) $used_by[0] ) );
			}

			$order = wc_get_order( $order_id );
			if ( $order instanceof WC_Order ) {
				$order->update_meta_data( self::THREE_DS_TRANSACTION_META, $transaction_id );
				$order->save_meta_data();
			}

			return true;
		} finally {
			Bmspay_Lock::release( $lock );
		}
	}

	/**
	 * Log debug message (respects debug setting).
	 *
	 * 
	 * @param string $message Log message.
	 * @return void
	 */
	protected function log_debug( string $message ): void {
		Bmspay_Logger::debug( $message );
	}

	/**
	 * Log info message (respects debug setting).
	 *
	 *
	 * @param string $message Log message.
	 * @return void
	 */
	protected function log_info( string $message ): void {
		Bmspay_Logger::info( $message );
	}

	/**
	 * Log warning message.
	 *
	 *
	 * @param string $message Warning message.
	 * @return void
	 */
	protected function log_warning( $message ) {
		Bmspay_Logger::warning( (string) $message );
	}

	/**
	 * Process token payment.
	 *
	 * 
	 * @param WC_Order $order Order object.
	 * @param string   $secure_data 3DS secure data.
	 * @param string   $secure_transaction_id 3DS transaction ID.
	 * @return array
	 */
	protected function process_token_payment( $order, $secure_data, $secure_transaction_id ) {
		$token_id = isset( $_POST['wc-saved-payment-token'] ) ? absint( sanitize_text_field( wp_unslash( $_POST['wc-saved-payment-token'] ) ) ) : 0;
		$token    = WC_Payment_Tokens::get( $token_id );

		if ( ! $token ) {
			wc_add_notice( __( 'Invalid payment method selected.', 'blackstone-online-gateway' ), 'error' );
			return array( 'result' => 'failure' );
		}

		// Saved cards belong to a logged-in customer. A guest has user ID 0, so the
		// ownership check alone would let one guest charge a card another guest saved.
		$current_user_id = get_current_user_id();

		if ( $current_user_id <= 0 || $token->get_user_id() !== $current_user_id || $token->get_gateway_id() !== $this->id ) {
			wc_add_notice( __( 'Invalid payment method selected.', 'blackstone-online-gateway' ), 'error' );
			return array( 'result' => 'failure' );
		}

		$charge_breakdown = bmspay_get_order_charge_breakdown( $order );

		$payload = $this->request_builder->build_token_sale_payload(
			$order,
			$token->get_token(),
			$charge_breakdown,
			$secure_data,
			$secure_transaction_id
		);

		$response = $this->api_client->process_sale_with_token( $payload );

		if ( is_wp_error( $response ) ) {
			$this->handle_request_error( $response, $order, $payload['UserTransactionNumber'] );
			return array( 'result' => 'failure' );
		}

		if ( ! $this->response_parser->is_success( $response ) ) {
			$this->handle_payment_error( $response, $order, $payload['UserTransactionNumber'] );
			return array( 'result' => 'failure' );
		}

		$this->handle_payment_success( $order, $response, $payload );

		return array(
			'result'   => 'success',
			'redirect' => $this->get_return_url( $order ),
		);
	}

	/**
	 * Process card payment.
	 *
	 * 
	 * @param WC_Order $order Order object.
	 * @param string   $secure_data 3DS secure data.
	 * @param string   $secure_transaction_id 3DS transaction ID.
	 * @return array
	 */
	protected function process_card_payment( $order, $secure_data, $secure_transaction_id ) {
		$charge_breakdown = bmspay_get_order_charge_breakdown( $order );

		$payload = $this->request_builder->build_sale_payload(
			$order,
			$charge_breakdown,
			$secure_data,
			$secure_transaction_id
		);

		$response = $this->api_client->process_sale( $payload );

		if ( is_wp_error( $response ) ) {
			$this->handle_request_error( $response, $order, $payload['UserTransactionNumber'] );
			return array( 'result' => 'failure' );
		}

		if ( ! $this->response_parser->is_success( $response ) ) {
			$this->handle_payment_error( $response, $order, $payload['UserTransactionNumber'] );
			return array( 'result' => 'failure' );
		}

		$this->handle_payment_success( $order, $response, $payload );

		$save_card = isset( $_POST['save_card'] ) ? sanitize_text_field( wp_unslash( $_POST['save_card'] ) ) : '';
		$this->log_debug( 'Save card checkbox value: ' . ( empty( $save_card ) ? 'NOT CHECKED' : 'CHECKED - ' . $save_card ) );
		if ( $save_card === '1' && $this->can_save_card_for( $order ) ) {
			$this->save_payment_token( $order, $response, $payload );
		}

		return array(
			'result'   => 'success',
			'redirect' => $this->get_return_url( $order ),
		);
	}

	/**
	 * Charge the order with the Google Pay or Apple Pay token posted by the checkout.
	 *
	 * @param WC_Order $order Order object.
	 * @return array
	 */
	protected function process_wallet_payment( $order ) {
		$wallet_payment = $this->wallets->get_posted_wallet_payment();

		if ( is_wp_error( $wallet_payment ) ) {
			wc_add_notice( $wallet_payment->get_error_message(), 'error' );
			return array( 'result' => 'failure' );
		}

		$wallet_name      = Bmspay_Wallets::get_wallet_name( $wallet_payment['wallet'] );
		$charge_breakdown = bmspay_get_order_charge_breakdown( $order );

		// The customer approved this amount in the wallet sheet. If the order total
		// changed since then (cart or shipping updated), do not charge a different one.
		if ( abs( $charge_breakdown['total'] - $wallet_payment['total'] ) >= 0.005 ) {
			Bmspay_Wallets::log( 'warning', sprintf(
				'%s: order #%d total %s differs from the amount approved in the wallet %s; not charged.',
				$wallet_name,
				$order->get_id(),
				bmspay_format_decimal_amount( $charge_breakdown['total'] ),
				bmspay_format_decimal_amount( $wallet_payment['total'] )
			) );
			wc_add_notice( __( 'The order total changed. Please review it and pay again.', 'blackstone-online-gateway' ), 'error' );
			return array( 'result' => 'failure' );
		}

		$payload  = $this->request_builder->build_wallet_sale_payload( $order, $wallet_payment['token'], $charge_breakdown );
		$response = $this->api_client->process_wallet_sale( $wallet_payment['wallet'], $payload );

		if ( is_wp_error( $response ) ) {
			$error_data = $response->get_error_data();
			Bmspay_Wallets::log( 'error', sprintf(
				'%1$s: order #%2$d, request failed (%3$s, HTTP %4$s): %5$s%6$s Reference %7$s.',
				$wallet_name,
				$order->get_id(),
				$response->get_error_code(),
				is_array( $error_data ) && ! empty( $error_data['http_code'] ) ? (int) $error_data['http_code'] : 'none',
				$response->get_error_message(),
				is_array( $error_data ) && ! empty( $error_data['detail'] ) ? ' Blackstone says: ' . $error_data['detail'] : '',
				$payload['UserTransactionNumber']
			) );
			$this->handle_request_error( $response, $order, $payload['UserTransactionNumber'] );
			return array( 'result' => 'failure' );
		}

		if ( ! $this->response_parser->is_success( $response ) ) {
			Bmspay_Wallets::log( 'warning', sprintf(
				'%1$s: order #%2$d declined by Blackstone (code %3$s): %4$s Reference %5$s.',
				$wallet_name,
				$order->get_id(),
				isset( $response['ResponseCode'] ) ? (string) $response['ResponseCode'] : 'none',
				wp_strip_all_tags( $this->response_parser->get_user_message( $response ) ),
				$payload['UserTransactionNumber']
			) );
			$this->handle_payment_error( $response, $order, $payload['UserTransactionNumber'] );
			return array( 'result' => 'failure' );
		}

		Bmspay_Wallets::log( 'info', sprintf(
			'%1$s: order #%2$d paid, %3$s %4$s. Reference %5$s.',
			$wallet_name,
			$order->get_id(),
			bmspay_format_decimal_amount( $response['TotalAmount'] ),
			$order->get_currency(),
			$payload['UserTransactionNumber']
		) );

		$order->update_meta_data( '_bmspay_wallet', $wallet_payment['wallet'] );
		$order->set_payment_method_title( sprintf( '%s (%s)', $this->get_title(), $wallet_name ) );
		$order->add_order_note(
			sprintf(
				/* translators: %s: Google Pay or Apple Pay */
				__( 'Paid with %s.', 'blackstone-online-gateway' ),
				$wallet_name
			)
		);

		$this->handle_payment_success( $order, $response, $payload );

		return array(
			'result'   => 'success',
			'redirect' => $this->get_return_url( $order ),
		);
	}

	/**
	 * Handle a request that got no usable answer from Blackstone.
	 *
	 * The customer sees a generic message; the order note records what failed
	 * so support can tell a network problem from an HTTP error. After a timeout
	 * or a 5xx the charge may still have gone through on Blackstone's side.
	 *
	 * @param WP_Error $error                   Error from Bmspay_Api_Client.
	 * @param WC_Order $order                   Order object.
	 * @param string   $user_transaction_number Transaction reference sent to Blackstone.
	 * @return void
	 */
	protected function handle_request_error( WP_Error $error, $order, $user_transaction_number ) {
		$data      = $error->get_error_data();
		$http_code = is_array( $data ) && isset( $data['http_code'] ) ? (int) $data['http_code'] : 0;
		$endpoint  = is_array( $data ) && isset( $data['endpoint'] ) ? (string) $data['endpoint'] : '';

		$note = sprintf(
			/* translators: 1: API endpoint, 2: error code, 3: HTTP status code, 4: error message, 5: transaction reference */
			__( 'Blackstone request failed. Endpoint: %1$s. Error: %2$s (HTTP %3$s): %4$s. Reference: %5$s.', 'blackstone-online-gateway' ),
			$endpoint ? $endpoint : 'N/A',
			$error->get_error_code(),
			$http_code ? (string) $http_code : 'none',
			rtrim( $error->get_error_message(), '. ' ),
			$user_transaction_number
		);

		$unknown = self::is_unknown_outcome( $error );

		if ( $unknown ) {
			$note .= ' ' . __( 'The result of the charge is unknown: check this reference in the Blackstone portal before charging the customer again.', 'blackstone-online-gateway' );
		}

		$order->add_order_note( wp_strip_all_tags( $note ) );

		if ( $unknown ) {
			// A retry gets a new reference, so Blackstone would charge again: block it.
			$order->update_meta_data(
				self::UNCONFIRMED_CHARGE_META,
				array(
					'reference' => $user_transaction_number,
					'time'      => time(),
				)
			);
			$order->save();
			$order->add_order_note( __( 'New Blackstone charges for this order are blocked until you check the reference above in the Blackstone portal. If the card was charged, mark the order as paid. If it was not, choose "Allow Blackstone payment again" in Order actions.', 'blackstone-online-gateway' ) );
			Bmspay_Logger::error( sprintf( 'Order #%1$d: charge outcome unknown (reference %2$s); new charges blocked until the store checks it.', $order->get_id(), $user_transaction_number ) );
		}

		wc_add_notice(
			$unknown
				? __( 'We could not confirm your payment. To avoid charging you twice, please contact us before trying again.', 'blackstone-online-gateway' )
				: __( 'We could not reach the payment service. Please try again in a few minutes.', 'blackstone-online-gateway' ),
			'error'
		);
	}

	/**
	 * Order action: allow a new charge after the store checked an unconfirmed one.
	 *
	 * @param array $actions Order actions.
	 * @return array
	 */
	public static function add_allow_payment_retry_action( $actions ) {
		global $theorder;

		if ( $theorder instanceof WC_Order && '' !== $theorder->get_meta( self::UNCONFIRMED_CHARGE_META, true ) && ! $theorder->is_paid() ) {
			$actions['bmspay_allow_payment_retry'] = __( 'Allow Blackstone payment again', 'blackstone-online-gateway' );
		}

		return $actions;
	}

	/**
	 * Run the "Allow Blackstone payment again" order action.
	 *
	 * @param WC_Order $order Order.
	 * @return void
	 */
	public static function allow_payment_retry( $order ): void {
		if ( ! $order instanceof WC_Order || ! current_user_can( 'edit_shop_order', $order->get_id() ) ) {
			return;
		}

		$pending = $order->get_meta( self::UNCONFIRMED_CHARGE_META, true );
		$order->delete_meta_data( self::UNCONFIRMED_CHARGE_META );
		$order->save();

		$order->add_order_note(
			sprintf(
				/* translators: 1: transaction reference, 2: user ID */
				__( 'Blackstone payment allowed again after checking reference %1$s (user #%2$d).', 'blackstone-online-gateway' ),
				is_array( $pending ) && isset( $pending['reference'] ) ? $pending['reference'] : 'N/A',
				get_current_user_id()
			)
		);
	}

	/**
	 * Handle successful payment.
	 *
	 *
	 * @param WC_Order $order Order object.
	 * @param array    $response API response.
	 * @param array    $payload Request payload.
	 * @return void
	 */
	protected function handle_payment_success( $order, $response, $payload ) {
		$order->add_order_note( __( 'Blackstone complete payment.', 'blackstone-online-gateway' ) );

		$service_reference  = isset( $response['ServiceReferenceNumber'] ) ? $response['ServiceReferenceNumber'] : '';
		$user_transaction    = isset( $payload['UserTransactionNumber'] ) ? $payload['UserTransactionNumber'] : '';

		// Use the same confirmed fees for receipts, recalculations and refunds.
		Bmspay_Checkout_Display::write_fee_amounts( $order, $response['SurchargeAmount'], $response['CardDifferenceAmount'] );
		$order->set_total( $response['TotalAmount'] );
		$this->store_blackstone_references( $order, $service_reference, $user_transaction, $response['TotalAmount'] );

		// WooCommerce shows it as the order's transaction ID: the reference to search in the Blackstone portal.
		$order->payment_complete( (string) $service_reference );
		WC()->cart->empty_cart();
		$order->save();
	}

	/**
	 * Handle payment error.
	 *
	 * 
	 * @param array    $response API response.
	 * @param WC_Order $order Order object.
	 * @param string   $user_transaction_number Transaction reference.
	 * @return void
	 */
	protected function handle_payment_error( $response, $order, $user_transaction_number ) {
		$message     = $this->response_parser->get_user_message( $response );
		$full_details = $this->response_parser->get_full_error_details( $response, $user_transaction_number );

		wc_add_notice( wp_strip_all_tags( $message ), 'error' );
		$order->add_order_note( 'Error: ' . wp_strip_all_tags( $full_details ) );
	}

	/**
	 * Whether the card used for an order may be saved: only for the logged-in
	 * customer who owns the order. Guests cannot keep cards.
	 *
	 * @param WC_Order $order Order object.
	 * @return bool
	 */
	protected function can_save_card_for( $order ): bool {
		$user_id = (int) $order->get_user_id();

		return $user_id > 0 && is_user_logged_in() && get_current_user_id() === $user_id;
	}

	/**
	 * Save payment token for future use.
	 *
	 *
	 * @param WC_Order $order Order object.
	 * @param array    $response API response.
	 * @param array    $payload Request payload.
	 * @return void
	 */
	protected function save_payment_token( $order, $response, $payload ) {
		if ( ! isset( $response['Token'] ) ) {
			return;
		}

		$user_id        = $order->get_user_id();
		$last4          = isset( $response['LastFour'] ) ? sanitize_text_field( $response['LastFour'] ) : '';
		$card_type      = isset( $response['CardType'] ) ? sanitize_text_field( $response['CardType'] ) : '';
		$expiry_date    = isset( $payload['ExpDate'] ) ? sanitize_text_field( $payload['ExpDate'] ) : '';
		$expiry_month   = substr( $expiry_date, 0, 2 );
		$expiry_year    = '20' . substr( $expiry_date, 2, 2 );

		$existing_tokens = WC_Payment_Tokens::get_customer_tokens( $user_id );

		foreach ( $existing_tokens as $existing_token ) {
			if ( method_exists( $existing_token, 'get_gateway_id' ) && $existing_token->get_gateway_id() !== 'bmspay_blackstone_payment' ) {
				continue;
			}

			if ( $existing_token->get_token() === $response['Token'] ) {
				return;
			}

			if (
				$existing_token->get_last4() === $last4 &&
				$existing_token->get_expiry_month() === $expiry_month &&
				$existing_token->get_expiry_year() === $expiry_year &&
				$existing_token->get_card_type() === $card_type
			) {
				$existing_token->set_token( $response['Token'] );
				$existing_token->save();
				$order->add_order_note(
					sprintf(
						__( 'Payment token updated for card ending in %s.', 'blackstone-online-gateway' ),
						$last4
					)
				);
				return;
			}
		}

		// WooCommerce refuses a card token without these fields, and the order is
		// already paid at this point: skip saving instead of failing the checkout.
		if ( '' === $last4 || '' === $card_type || ! preg_match( '/^(0[1-9]|1[0-2])$/', $expiry_month ) || ! preg_match( '/^20\d{2}$/', $expiry_year ) ) {
			$this->log_warning( sprintf( 'Card not saved for order #%d: Blackstone returned incomplete card data.', $order->get_id() ) );
			return;
		}

		$token = new WC_Payment_Token_CC();
		$token->set_token( $response['Token'] );
		$token->set_gateway_id( $this->id );
		$token->set_user_id( $user_id );
		$token->set_last4( $last4 );
		$token->set_card_type( $card_type );
		$token->set_expiry_month( $expiry_month );
		$token->set_expiry_year( $expiry_year );

		try {
			$token->save();
		} catch ( Exception $e ) {
			$this->log_warning( sprintf( 'Card not saved for order #%d: %s', $order->get_id(), $e->getMessage() ) );
			return;
		}

		$order->add_order_note(
			sprintf(
				__( 'Payment card saved for future use. Card: %s ending in %s, expires %s/%s', 'blackstone-online-gateway' ),
				$card_type,
				$last4,
				$expiry_month,
				$expiry_year
			)
		);
	}

	/**
	 * Store Blackstone references on order.
	 *
	 * 
	 * @param WC_Order $order Order object.
	 * @param string   $service_reference Service reference number.
	 * @param string   $user_transaction User transaction number.
	 * @param float|null $amount Original amount.
	 * @return void
	 */
	protected function store_blackstone_references( $order, $service_reference, $user_transaction, $amount = null ) {
		if ( empty( $service_reference ) ) {
			return;
		}

		$order->update_meta_data( '_bmspay_service_reference_number', $service_reference );
		$order->update_meta_data( '_bmspay_sale_service_reference_number', $service_reference );
		$order->add_order_note(
			sprintf( __( 'Blackstone Sale Ref: %s', 'blackstone-online-gateway' ), $service_reference )
		);

		if ( ! empty( $user_transaction ) ) {
			$order->update_meta_data( '_bmspay_transaction_number', $user_transaction );
			$order->update_meta_data( '_bmspay_sale_user_transaction_number', $user_transaction );
			$order->add_order_note(
				sprintf( __( 'Blackstone Sale User Transaction Number: %s', 'blackstone-online-gateway' ), $user_transaction )
			);
		}

		if ( $amount !== null ) {
			$order->update_meta_data( '_bmspay_original_amount', $amount );
			$order->add_order_note(
				sprintf( __( 'Blackstone Original Amount: %s', 'blackstone-online-gateway' ), $amount )
			);
		}
	}

	/**
	 * Validate payment fields.
	 *
	 * 
	 * @return bool
	 */
	public function validate_fields() {
		$is_valid = true;

		// A wallet payment carries a wallet token instead of card fields.
		if ( Bmspay_Wallets::is_wallet_payment_posted() ) {
			$wallet_payment = $this->wallets->get_posted_wallet_payment();
			if ( is_wp_error( $wallet_payment ) ) {
				wc_add_notice( $wallet_payment->get_error_message(), 'error' );
				return false;
			}
			return true;
		}

		$token_id = isset( $_POST['wc-saved-payment-token'] ) ? sanitize_text_field( wp_unslash( $_POST['wc-saved-payment-token'] ) ) : '';
		$is_token_payment = ! empty( $token_id ) && $token_id !== 'new';

		if ( $is_token_payment ) {
			return $is_valid;
		}

		$card_number = isset( $_POST[ $this->id . '-card-number' ] )
			? wc_clean( wp_unslash( $_POST[ $this->id . '-card-number' ] ) )
			: '';
		$card_expiry = isset( $_POST[ $this->id . '-card-expiry' ] )
			? wc_clean( wp_unslash( $_POST[ $this->id . '-card-expiry' ] ) )
			: '';
		$card_cvc = isset( $_POST[ $this->id . '-card-cvc' ] )
			? wc_clean( wp_unslash( $_POST[ $this->id . '-card-cvc' ] ) )
			: '';

		if ( empty( $card_number ) ) {
			wc_add_notice(
				__( 'Card number is required.', 'blackstone-online-gateway' ),
				'error'
			);
			$is_valid = false;
		} elseif ( ! $this->card_validator->is_valid_number( $card_number ) ) {
			wc_add_notice(
				__( 'Please enter a valid card number.', 'blackstone-online-gateway' ),
				'error'
			);
			$is_valid = false;
		}

		if ( empty( $card_expiry ) ) {
			wc_add_notice(
				__( 'Card expiry date is required.', 'blackstone-online-gateway' ),
				'error'
			);
			$is_valid = false;
		} elseif ( ! $this->card_validator->is_valid_expiry( $card_expiry ) ) {
			wc_add_notice(
				__( 'Please enter a valid expiry date (MM/YY).', 'blackstone-online-gateway' ),
				'error'
			);
			$is_valid = false;
		}

		if ( empty( $card_cvc ) ) {
			wc_add_notice(
				__( 'Card security code (CVV) is required.', 'blackstone-online-gateway' ),
				'error'
			);
			$is_valid = false;
		} elseif ( ! $this->card_validator->is_valid_cvc( $card_cvc ) ) {
			wc_add_notice(
				__( 'Please enter a valid security code (3 or 4 digits).', 'blackstone-online-gateway' ),
				'error'
			);
			$is_valid = false;
		}

		return $is_valid;
	}

	/**
	 * Check SSL certificate status.
	 *
	 * 
	 * @return void
	 */
	public function do_ssl_check() {
		if ( $this->enabled !== 'yes' ) {
			return;
		}

		if ( get_option( 'woocommerce_force_ssl_checkout' ) === 'no' ) {
			printf(
				'<div class="error"><p>%s</p></div>',
				sprintf(
					__( '<strong>%s</strong> is enabled and WooCommerce is not forcing the SSL certificate on your checkout page. Please ensure that you have a valid SSL certificate and that you are <a href="%s">forcing the checkout pages to be secured.</a>', 'blackstone-online-gateway' ),
					esc_html( $this->method_title ),
					esc_url( admin_url( 'admin.php?page=wc-settings&tab=checkout' ) )
				)
			);
		}
	}

	/**
	 * Get environment setting.
	 *
	 * 
	 * @return string
	 */
	public function get_environment() {
		return $this->environment;
	}

	/**
	 * Get 3DS environment setting.
	 *
	 * 
	 * @return string
	 */
	public function get_environment_3ds() {
		return $this->environment_3ds;
	}

	public function get_force_3ds_sandbox() {
		return $this->force_3ds_sandbox;
	}

	/**
	 * Get surcharge label.
	 *
	 * 
	 * @return string
	 */
	public function get_label_surcharge() {
		return $this->label_surcharge;
	}

	/**
	 * Get card difference label.
	 *
	 * 
	 * @return string
	 */
	public function get_label_card_difference() {
		return $this->label_card_difference;
	}

	/**
	 * Get app key.
	 *
	 * 
	 * @return string
	 */
	public function get_app_key() {
		return $this->app_key;
	}

	/**
	 * Get API username.
	 *
	 * 
	 * @return string
	 */
	public function get_api_username() {
		return $this->api_username;
	}

	/**
	 * Get API password.
	 *
	 * 
	 * @return string
	 */
	public function get_api_password() {
		return $this->api_password;
	}

	/**
	 * Get API MID.
	 *
	 * 
	 * @return string
	 */
	public function get_api_mid() {
		return $this->api_mid;
	}

	/**
	 * Get API CID.
	 *
	 * 
	 * @return string
	 */
	public function get_api_cid() {
		return $this->api_cid;
	}

	/**
	 * Get app type.
	 *
	 * 
	 * @return string
	 */
	public function get_app_type() {
		return $this->app_type;
	}

	/**
	 * Check if running in test environment.
	 *
	 * 
	 * @return bool
	 */
	public function is_test_environment() {
		return $this->environment === 'yes';
	}

	/**
	 * Check if debug mode is enabled.
	 *
	 * 
	 * @return bool
	 */
	public function is_debug_enabled() {
		return $this->debug === 'yes';
	}

	/**
	 * Google Pay enabled setting (yes/no).
	 *
	 * @return string
	 */
	public function get_google_pay_enabled(): string {
		return $this->google_pay_enabled;
	}

	/**
	 * Google Pay merchant ID, falling back to the one Blackstone documents.
	 *
	 * @return string
	 */
	public function get_google_pay_merchant_id(): string {
		$merchant_id = trim( $this->google_pay_merchant_id );

		return '' !== $merchant_id && Bmspay_Constants::GOOGLE_PAY_LEGACY_MERCHANT_ID !== $merchant_id
			? $merchant_id
			: Bmspay_Constants::GOOGLE_PAY_DEFAULT_MERCHANT_ID;
	}

	/**
	 * Apple Pay enabled setting (yes/no).
	 *
	 * @return string
	 */
	public function get_apple_pay_enabled(): string {
		return $this->apple_pay_enabled;
	}

	/**
	 * Apple Pay domain verification file content.
	 *
	 * @return string
	 */
	public function get_apple_pay_domain_association(): string {
		return $this->apple_pay_domain_association;
	}

	/**
	 * Google Pay and Apple Pay service.
	 *
	 * @return Bmspay_Wallets
	 */
	public function get_wallets(): Bmspay_Wallets {
		return $this->wallets;
	}

	/**
	 * Google Pay and Apple Pay setup test.
	 *
	 * @return Bmspay_Wallet_Verifier
	 */
	public function get_wallet_verifier(): Bmspay_Wallet_Verifier {
		return $this->wallet_verifier;
	}

	/**
	 * Google Pay and Apple Pay settings screen.
	 *
	 * @return Bmspay_Wallet_Settings
	 */
	public function get_wallet_settings(): Bmspay_Wallet_Settings {
		return $this->wallet_settings;
	}

	/**
	 * Create an Apple Pay merchant session through Blackstone.
	 *
	 * @param string $validation_url Apple's validationURL.
	 * @param string $domain         Store domain.
	 * @return array|WP_Error
	 */
	public function create_apple_pay_session( string $validation_url, string $domain ) {
		return $this->api_client->validate_apple_pay_merchant( $validation_url, $domain );
	}

	/**
	 * Card brand icons next to the payment method title.
	 *
	 * Uses the card images bundled with WooCommerce.
	 *
	 * @return string
	 */
	public function get_icon() {
		$icons = '';

		foreach ( self::get_card_brand_icons() as $icon ) {
			$icons .= sprintf(
				'<img src="%1$s" alt="%2$s" class="bmspay-card-icon" width="40" height="25" loading="lazy" />',
				esc_url( $icon['src'] ),
				esc_attr( $icon['alt'] )
			);
		}

		return apply_filters( 'woocommerce_gateway_icon', $icons, $this->id );
	}

	/**
	 * Accepted card brands, with WooCommerce's bundled card images.
	 *
	 * @return array[] { id, src, alt }
	 */
	public static function get_card_brand_icons(): array {
		if ( ! function_exists( 'WC' ) ) {
			return array();
		}

		$base   = WC()->plugin_url() . '/assets/images/icons/credit-cards/';
		$brands = array(
			'visa'       => 'Visa',
			'mastercard' => 'Mastercard',
			'amex'       => 'American Express',
			'discover'   => 'Discover',
		);
		$icons  = array();

		foreach ( $brands as $id => $alt ) {
			$icons[] = array(
				'id'  => $id,
				'src' => $base . $id . '.svg',
				'alt' => $alt,
			);
		}

		return $icons;
	}

	/**
	 * Sanitize setting value based on key.
	 *
	 * 
	 * @param string $key Setting key.
	 * @param mixed  $value Setting value.
	 * @return mixed
	 */
	protected function sanitize_setting( $key, $value ) {
		$sensitive_fields = array( 'api_password', 'app_key' );
		if ( in_array( $key, $sensitive_fields, true ) ) {
			return sanitize_text_field( (string) $value );
		}

		$text_fields = array( 'title', 'description', 'label_surcharge', 'label_card_difference' );
		if ( in_array( $key, $text_fields, true ) ) {
			return sanitize_text_field( (string) $value );
		}

		$yes_no_fields = array( 'environment', 'environment_3ds', 'force_3ds_sandbox', 'enabled', 'debug', 'google_pay_enabled', 'apple_pay_enabled' );
		if ( in_array( $key, $yes_no_fields, true ) ) {
			return in_array( $value, array( 'yes', 'no' ), true ) ? $value : 'no';
		}

		if ( 'apple_pay_domain_association' === $key ) {
			return sanitize_textarea_field( (string) $value );
		}

		$credential_fields = array( 'api_username', 'api_mid', 'api_cid', 'app_type' );
		if ( in_array( $key, $credential_fields, true ) ) {
			return sanitize_text_field( (string) $value );
		}

		return sanitize_text_field( (string) $value );
	}
}

/**
 * Round amount to 2 decimal places.
 *
 * 
 * @param float $amount Amount to round.
 * @return float
 */
function bmspay_round_amount( $amount ) {
	return round( (float) $amount, 2 );
}

/**
 * Format decimal amount.
 *
 *
 * @param float $amount Amount to format.
 * @return string
 */
function bmspay_format_decimal_amount( $amount ) {
	return number_format( (float) $amount, 2, '.', '' );
}

/**
 * Ensure the persisted order total matches the current items sum.
 *
 * WooCommerce admin does not auto-recalculate the order total when items are
 * removed/edited unless the admin clicks "Recalculate". This means
 * $order->get_total() can return a stale value while $order->get_subtotal()
 * (which reads items live) returns the new one — leading to charging the
 * customer a different amount from what they see on the pay-for-order page.
 *
 * @param WC_Order $order Order to validate.
 * @return bool True if a recalc was applied (i.e., total had drifted).
 */
function bmspay_ensure_order_total_consistency( WC_Order $order ): bool {
	if ( $order->is_paid() ) {
		return false;
	}

	// If the order already carries surcharge/card-difference fee metadata, the
	// dedicated surcharge flow (Bmspay_Checkout_Display::adjust_order_totals)
	// owns the total. Re-running calculate_totals here re-triggers that hook
	// and the existing fee maths double-count the cached surcharge. Skip.
	$has_surcharge       = (float) $order->get_meta( '_bmspay_surcharge_amount', true ) > 0;
	$has_card_difference = (float) $order->get_meta( '_bmspay_card_difference_amount', true ) > 0;
	if ( $has_surcharge || $has_card_difference ) {
		return false;
	}

	$total_before = (float) $order->get_total();
	$order->calculate_totals( false );
	$total_after = (float) $order->get_total();

	if ( abs( $total_before - $total_after ) <= 0.01 ) {
		return false;
	}

	$order->save();

	$note = sprintf(
		/* translators: 1: previous total, 2: recalculated total */
		__( 'Blackstone: Order total recalculated from %1$s to %2$s before charge. Order items had been modified without recalculating.', 'blackstone-online-gateway' ),
		wc_price( $total_before, array( 'currency' => $order->get_currency() ) ),
		wc_price( $total_after, array( 'currency' => $order->get_currency() ) )
	);
	$order->add_order_note( wp_strip_all_tags( $note ) );

	if ( class_exists( 'Bmspay_Logger' ) ) {
		Bmspay_Logger::warning( sprintf(
			'Order #%d total recalculated before charge: %s -> %s',
			$order->get_id(),
			$total_before,
			$total_after
		) );
	}

	return true;
}

/**
 * The registered gateway instance.
 *
 * Creating a new BMSPay_Blackstone_Payment registers its hooks again, so the
 * helpers below reuse WooCommerce's instance.
 *
 * @return BMSPay_Blackstone_Payment
 */
function bmspay_get_gateway(): BMSPay_Blackstone_Payment {
	if ( function_exists( 'WC' ) && WC()->payment_gateways() ) {
		$gateways = WC()->payment_gateways()->payment_gateways();
		if ( isset( $gateways['bmspay_blackstone_payment'] ) && $gateways['bmspay_blackstone_payment'] instanceof BMSPay_Blackstone_Payment ) {
			return $gateways['bmspay_blackstone_payment'];
		}
	}

	return new BMSPay_Blackstone_Payment();
}

/**
 * Lower stored fees that Blackstone would reject.
 *
 * Orders placed with earlier versions stored fees computed on the cart subtotal, which
 * with a coupon can exceed what Blackstone accepts on the amount actually
 * charged; every attempt would then be declined. Unpaid orders get those fees
 * lowered to the maximum accepted, with an order note.
 *
 * @param WC_Order $order Order about to be charged.
 * @return void
 */
function bmspay_cap_order_fees( WC_Order $order ): void {
	if ( $order->is_paid() ) {
		return;
	}

	$surcharge       = (float) $order->get_meta( '_bmspay_surcharge_amount', true );
	$card_difference = (float) $order->get_meta( '_bmspay_card_difference_amount', true );

	if ( $surcharge <= 0 && $card_difference <= 0 ) {
		return;
	}

	$base = (float) $order->get_total() - $surcharge - $card_difference;
	$fees = array( 'surcharge' => $surcharge, 'card_difference' => $card_difference );
	foreach ( $fees as $key => $amount ) {
		$percent = (float) $order->get_meta( "_bmspay_{$key}_percent", true );
		// Older orders may have a fixed amount without a recorded percentage.
		if ( $percent > 0 ) {
			$fees[ $key ] = min( $amount, bmspay_calculate_fee( $base, $percent ) );
		}
	}

	$new_surcharge = $fees['surcharge'];
	$new_card_diff = $fees['card_difference'];
	if ( $new_surcharge === $surcharge && $new_card_diff === $card_difference ) {
		return;
	}

	Bmspay_Checkout_Display::write_fee_amounts( $order, $new_surcharge, $new_card_diff );
	$order->set_total( bmspay_round_amount( $base + $new_surcharge + $new_card_diff ) );
	$order->save();

	$order->add_order_note(
		sprintf(
			/* translators: 1: previous fees total, 2: new fees total */
			__( 'Blackstone: surcharge and card difference lowered from %1$s to %2$s, the most Blackstone accepts on this order amount.', 'blackstone-online-gateway' ),
			bmspay_format_decimal_amount( $surcharge + $card_difference ),
			bmspay_format_decimal_amount( $new_surcharge + $new_card_diff )
		)
	);
}

/**
 * Whether the current pay-for-order request comes from the customer who can pay this order.
 *
 * Same checks WooCommerce makes before showing the pay page: the order key in
 * the URL, an order that still needs payment, and the pay_for_order capability
 * (the order's customer, or anyone for a guest order).
 *
 * @param WC_Order $order Order in the URL.
 * @return bool
 */
function bmspay_is_order_pay_request_for( WC_Order $order ): bool {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The order key is the credential here, as in WooCommerce.
	$key = isset( $_GET['key'] ) ? wc_clean( wp_unslash( $_GET['key'] ) ) : '';

	return '' !== $key
		&& hash_equals( (string) $order->get_order_key(), (string) $key )
		&& $order->needs_payment()
		&& current_user_can( 'pay_for_order', $order->get_id() );
}

/**
 * Add the card fees to an unpaid order placed without them, before charging it.
 *
 * An order placed at checkout with another payment method (for example, left
 * unpaid at PayPal) has no Blackstone fees. Paid later with Blackstone from
 * My Account, it would be charged the cash price. Orders created in the admin
 * or by other integrations are charged their total as entered.
 *
 * @param WC_Order $order Order about to be charged.
 * @return bool True when fees were added: the customer must see the new total before paying.
 */
function bmspay_add_missing_order_fees( WC_Order $order ): bool {
	if ( $order->is_paid() || ! in_array( $order->get_created_via(), array( 'checkout', 'store-api' ), true ) ) {
		return false;
	}

	foreach ( array( '_bmspay_surcharge_amount', '_bmspay_card_difference_amount' ) as $meta_key ) {
		if ( '' !== (string) $order->get_meta( $meta_key, true ) ) {
			return false;
		}
	}

	$breakdown = bmspay_calculate_charge_breakdown( (float) $order->get_total(), bmspay_get_gateway()->get_cached_surcharge_data() );

	if ( $breakdown['surcharge_amount'] <= 0 && $breakdown['card_difference_amount'] <= 0 ) {
		return false;
	}

	Bmspay_Checkout_Display::write_charge_meta( $order, $breakdown );
	$order->set_total( $breakdown['total'] );
	$order->save();

	$order->add_order_note(
		sprintf(
			/* translators: %s: fees added */
			__( 'Blackstone: card fees of %s added before charging. The order had been placed without them.', 'blackstone-online-gateway' ),
			bmspay_format_decimal_amount( $breakdown['surcharge_amount'] + $breakdown['card_difference_amount'] )
		)
	);

	return true;
}

/**
 * Build charge breakdown array.
 *
 * @param float $base_amount             Amount before surcharge and card difference.
 * @param float $surcharge_amount        Surcharge amount.
 * @param float $card_difference_amount  Card difference amount.
 * @param float $surcharge_percent       Surcharge percent.
 * @param float $card_difference_percent Card difference percent.
 * @return array
 */
function bmspay_build_charge_breakdown( $base_amount, $surcharge_amount = 0, $card_difference_amount = 0, $surcharge_percent = 0.0, $card_difference_percent = 0.0 ) {
	return array(
		'base_amount'             => bmspay_round_amount( $base_amount ),
		'surcharge_amount'        => bmspay_round_amount( $surcharge_amount ),
		'card_difference_amount'  => bmspay_round_amount( $card_difference_amount ),
		'total'                   => bmspay_round_amount( $base_amount + $surcharge_amount + $card_difference_amount ),
		'surcharge_percent'       => (float) $surcharge_percent,
		'card_difference_percent' => (float) $card_difference_percent,
	);
}

/**
 * A percentage fee on an amount, rounded the way Blackstone checks it.
 *
 * Blackstone accepts a fee up to Math.Round(percent * amount / 100, 2) in .NET
 * decimal arithmetic, which rounds half to even. Rounding half up here would
 * exceed that cap by one cent on amounts such as 35.50 at 3% and the sale would
 * be declined, so the fee is computed in integer cents with the same rounding.
 *
 * @param float $amount  Amount the fee applies to.
 * @param float $percent Fee percent (e.g. 3.5 for 3.5%).
 * @return float
 */
function bmspay_calculate_fee( $amount, $percent ): float {
	$amount_cents  = (int) round( (float) $amount * 100 );
	$percent_units = (int) round( (float) $percent * 10000 );

	if ( $amount_cents <= 0 || $percent_units <= 0 ) {
		return 0.0;
	}

	$divisor   = 1000000; // 100 for the percent, 10000 for its four decimals.
	$numerator = $amount_cents * $percent_units;
	$fee_cents = intdiv( $numerator, $divisor );
	$remainder = $numerator % $divisor;

	if ( $remainder * 2 > $divisor || ( $remainder * 2 === $divisor && 1 === $fee_cents % 2 ) ) {
		++$fee_cents;
	}

	return $fee_cents / 100;
}

/**
 * Surcharge and card difference for an amount, from the merchant's percents.
 *
 * @param float $base_amount    Amount before the fees: everything the customer pays.
 * @param array $surcharge_data Merchant settings, or the percents stored on an order.
 * @return array Charge breakdown.
 */
function bmspay_calculate_charge_breakdown( $base_amount, array $surcharge_data ): array {
	$base_amount             = max( 0, bmspay_round_amount( $base_amount ) );
	$surcharge_percent       = (float) ( $surcharge_data['response_SurchargePercent'] ?? 0 );
	$card_difference_percent = (float) ( $surcharge_data['response_CardDifferencePercent'] ?? 0 );

	$surcharge_amount = ! empty( $surcharge_data['response_SurchargeEnabled'] )
		? bmspay_calculate_fee( $base_amount, $surcharge_percent )
		: 0.0;

	$card_difference_amount = ! empty( $surcharge_data['response_CardDifferenceEnabled'] )
		? bmspay_calculate_fee( $base_amount, $card_difference_percent )
		: 0.0;

	return bmspay_build_charge_breakdown( $base_amount, $surcharge_amount, $card_difference_amount, $surcharge_percent, $card_difference_percent );
}

/**
 * Cart amount the surcharge and card difference apply to.
 *
 * Everything the customer pays before those fees: items after discounts,
 * shipping, other fees and taxes. It is the amount sent to Blackstone as
 * Amount, so the fee shown at checkout is the fee charged. These cart totals
 * are already set when the woocommerce_calculated_total filter runs, and they
 * never include the plugin's own fees.
 *
 * @return float
 */
function bmspay_get_cart_base_amount() {
	if ( ! isset( WC()->cart ) ) {
		return 0;
	}

	$cart = WC()->cart;

	return max(
		0,
		bmspay_round_amount(
			(float) $cart->get_cart_contents_total()
			+ (float) $cart->get_fee_total()
			+ (float) $cart->get_shipping_total()
			+ (float) $cart->get_total_tax()
		)
	);
}

/**
 * Surcharge and card difference percents stored on an order.
 *
 * @param int $order_id Order ID.
 * @return array Same keys as the merchant settings; empty when the order has none.
 */
function bmspay_get_charge_overrides_from_order_meta( $order_id ) {
	if ( ! $order_id ) {
		return array();
	}

	$overrides = array();

	$order = wc_get_order( $order_id );

	if ( ! $order instanceof WC_Order ) {
		return $overrides;
	}

	$surcharge_percent       = $order->get_meta( '_bmspay_surcharge_percent', true );
	$card_difference_percent = $order->get_meta( '_bmspay_card_difference_percent', true );

	if ( $surcharge_percent !== '' ) {
		$overrides['response_SurchargePercent']  = (float) $surcharge_percent;
		$overrides['response_SurchargeEnabled'] = ( (float) $surcharge_percent ) > 0;
	}

	if ( $card_difference_percent !== '' ) {
		$overrides['response_CardDifferencePercent']  = (float) $card_difference_percent;
		$overrides['response_CardDifferenceEnabled'] = ( (float) $card_difference_percent ) > 0;
	}

	return $overrides;
}

/**
 * Get cart charge breakdown.
 *
 * @return array
 */
function bmspay_get_cart_charge_breakdown() {
	// Computed on the exact cart total by adjust_calculated_total() when the cart
	// was last calculated in this request.
	if ( null !== Bmspay_Checkout_Display::$cart_breakdown ) {
		return Bmspay_Checkout_Display::$cart_breakdown;
	}

	return bmspay_calculate_charge_breakdown(
		bmspay_get_cart_base_amount(),
		bmspay_get_gateway()->get_cached_surcharge_data()
	);
}

/**
 * What to charge for an order: exactly its total.
 *
 * The surcharge and card difference are the amounts stored on the order when it
 * was placed, which the customer saw and which are part of the order total;
 * Amount is the rest. Nothing is recomputed here, so the charge always equals
 * the order total. An order without stored fees (e.g. created in the admin) is
 * charged its total with no fees, as shown to the customer.
 *
 * @param WC_Order $order Order object.
 * @return array
 */
function bmspay_get_order_charge_breakdown( WC_Order $order ) {
	$surcharge_amount        = (float) $order->get_meta( '_bmspay_surcharge_amount', true );
	$card_difference_amount  = (float) $order->get_meta( '_bmspay_card_difference_amount', true );
	$surcharge_percent       = $surcharge_amount > 0 ? (float) $order->get_meta( '_bmspay_surcharge_percent', true ) : 0.0;
	$card_difference_percent = $card_difference_amount > 0 ? (float) $order->get_meta( '_bmspay_card_difference_percent', true ) : 0.0;

	return bmspay_build_charge_breakdown(
		(float) $order->get_total() - $surcharge_amount - $card_difference_amount,
		$surcharge_amount,
		$card_difference_amount,
		$surcharge_percent,
		$card_difference_percent
	);
}

/**
 * Checkout display handler for surcharge and card difference.
 *
 * Handles visual display and total calculation for additional fees.
 */
class Bmspay_Checkout_Display {

	/**
	 * Charge breakdown of the cart as last calculated in this request, or null.
	 *
	 * @var array|null
	 */
	public static $cart_breakdown = null;

	/**
	 * Check if plugin is active and enabled.
	 *
	 * @return bool
	 */
	public static function is_plugin_active(): bool {
		if ( ! class_exists( 'WC_Payment_Gateways' ) ) {
			return false;
		}

		$gateways = WC_Payment_Gateways::instance()->payment_gateways();

		return isset( $gateways['bmspay_blackstone_payment'] )
			&& $gateways['bmspay_blackstone_payment']->enabled === 'yes';
	}

	/** The cart can retain a previously selected gateway after a currency switch. */
	public static function can_apply_cart_fees(): bool {
		return self::is_plugin_active() && BMSPay_Blackstone_Payment::is_store_currency( get_woocommerce_currency() );
	}

	/**
	 * Get the selected payment method at checkout.
	 *
	 * During AJAX order review updates, WC sends form data as a serialized string
	 * in $_POST['post_data'], so $_POST['payment_method'] is not directly available.
	 * WC updates the session before recalculating totals, so the session is reliable.
	 *
	 * @return string
	 */
	private static function get_checkout_payment_method(): string {
		if ( isset( $_POST['payment_method'] ) ) {
			return sanitize_text_field( wp_unslash( $_POST['payment_method'] ) );
		}

		if ( WC()->session ) {
			return (string) WC()->session->get( 'chosen_payment_method', '' );
		}

		return '';
	}

	/**
	 * Display surcharge and card difference in checkout.
	 *
	 * Fee rows, like WooCommerce's own fees: the "order-total" class is left to the
	 * Total row, which other code reads.
	 *
	 * @return void
	 */
	public static function display_surcharge_in_checkout(): void {
		if ( ! self::can_apply_cart_fees() ) {
			return;
		}

		if ( self::get_checkout_payment_method() !== 'bmspay_blackstone_payment' ) {
			return;
		}

		$gateway = bmspay_get_gateway();
		$breakdown = bmspay_get_cart_charge_breakdown();

		if ( $breakdown['surcharge_amount'] > 0 ) {
			echo '<tr class="fee bmspay-surcharge">';
			echo '<th>' . esc_html( $gateway->get_label_surcharge() ) . ' (' . number_format( $breakdown['surcharge_percent'], 2 ) . '%)</th>';
			echo '<td>' . wc_price( $breakdown['surcharge_amount'] ) . '</td>';
			echo '</tr>';
		}

		if ( $breakdown['card_difference_amount'] > 0 ) {
			echo '<tr class="fee bmspay-card-difference">';
			echo '<th>' . esc_html( $gateway->get_label_card_difference() ) . ' (' . number_format( $breakdown['card_difference_percent'], 2 ) . '%)</th>';
			echo '<td>' . wc_price( $breakdown['card_difference_amount'] ) . '</td>';
			echo '</tr>';
		}
	}

	/**
	 * Add surcharge and card difference to calculated total.
	 *
	 * @param float $total Calculated total.
	 * @return float
	 */
	public static function adjust_calculated_total( float $total ): float {
		self::$cart_breakdown = null;

		if ( ! self::can_apply_cart_fees() || ! WC()->session ) {
			return $total;
		}

		if ( self::get_checkout_payment_method() !== 'bmspay_blackstone_payment' ) {
			return $total;
		}

		// $total is everything the customer pays before these fees: the fee base.
		$breakdown            = bmspay_calculate_charge_breakdown( $total, bmspay_get_gateway()->get_cached_surcharge_data() );
		self::$cart_breakdown = $breakdown;

		if ( $breakdown['surcharge_amount'] > 0 ) {
			WC()->session->set( 'bmspay_surcharge_amount', $breakdown['surcharge_amount'] );
			WC()->session->set( 'bmspay_surcharge_percent', $breakdown['surcharge_percent'] );
			$total += $breakdown['surcharge_amount'];
		} else {
			WC()->session->set( 'bmspay_surcharge_amount', null );
			WC()->session->set( 'bmspay_surcharge_percent', null );
		}

		if ( $breakdown['card_difference_amount'] > 0 ) {
			WC()->session->set( 'bmspay_card_difference_amount', $breakdown['card_difference_amount'] );
			WC()->session->set( 'bmspay_card_difference_percent', $breakdown['card_difference_percent'] );
			$total += $breakdown['card_difference_amount'];
		} else {
			WC()->session->set( 'bmspay_card_difference_amount', null );
			WC()->session->set( 'bmspay_card_difference_percent', null );
		}

		return $total;
	}

	/**
	 * Save surcharge and card difference metadata to order.
	 *
	 * @param int   $order_id Order ID.
	 * @param array $data     Checkout data.
	 * @return void
	 */
	public static function save_order_meta( int $order_id, array $data ): void {
		if ( ! self::can_apply_cart_fees() || ! WC()->session ) {
			return;
		}

		$payment_method = isset( $data['payment_method'] )
			? sanitize_text_field( wp_unslash( $data['payment_method'] ) )
			: '';

		if ( $payment_method !== 'bmspay_blackstone_payment' ) {
			return;
		}

		$breakdown = bmspay_get_cart_charge_breakdown();

		$order = wc_get_order( $order_id );

		if ( ! $order instanceof WC_Order ) {
			return;
		}

		self::write_charge_meta( $order, $breakdown );

		// The woocommerce_calculated_total filter already added the fee to the cart total,
		// so $order->get_total() already includes it. No set_total() needed here.
		$order->save();
	}

	/**
	 * Save surcharge and card difference on an order placed through the Checkout Block.
	 *
	 * The Store API computes the order total from its line items, so the
	 * woocommerce_calculated_total filter that adds the fees to the classic
	 * checkout never reaches the order: the fees are computed on that total and
	 * added to it here. Runs after the Store API has set the order's payment method.
	 *
	 * Only for the order being placed from the cart (see is_store_api_cart_order()):
	 * the same hook also fires when an existing order is paid through the Store API
	 * (checkout/{id}), whose total and fees were set when it was created.
	 *
	 * @param WC_Order $order Order being placed.
	 * @return void
	 */
	public static function save_store_api_order_meta( $order ): void {
		if ( ! self::is_plugin_active() || ! $order instanceof WC_Order || ! self::is_store_api_cart_order( $order ) ) {
			return;
		}

		// A draft order is reused across attempts: drop fees left by a previous one
		// before recalculating, or the fee would be charged twice.
		$had_charge_meta = false;
		foreach ( array( '_bmspay_surcharge_amount', '_bmspay_surcharge_percent', '_bmspay_card_difference_amount', '_bmspay_card_difference_percent' ) as $meta_key ) {
			if ( '' !== $order->get_meta( $meta_key, true ) ) {
				$order->delete_meta_data( $meta_key );
				$had_charge_meta = true;
			}
		}

		if ( $had_charge_meta ) {
			$order->save();
			// The Store API has already copied cart taxes, including external tax providers.
			$order->calculate_totals( false );
		}

		if ( $order->get_payment_method() !== 'bmspay_blackstone_payment'
			|| ! BMSPay_Blackstone_Payment::is_store_currency( $order->get_currency() )
			|| ! BMSPay_Blackstone_Payment::is_store_currency( get_woocommerce_currency() ) ) {
			return;
		}

		// The order total is built from the cart, without these fees: it is the fee base.
		$breakdown = bmspay_calculate_charge_breakdown( (float) $order->get_total(), bmspay_get_gateway()->get_cached_surcharge_data() );

		if ( $breakdown['surcharge_amount'] <= 0 && $breakdown['card_difference_amount'] <= 0 ) {
			return;
		}

		self::write_charge_meta( $order, $breakdown );

		$order->set_total( $breakdown['total'] );
		$order->save();
	}

	/**
	 * Whether the Store API is placing this order from the cart.
	 *
	 * That is the draft order, or the unpaid order the Store API reuses for the
	 * same cart after a failed attempt (it moves the draft to pending before
	 * payment). Not an existing order paid through checkout/{id}.
	 *
	 * @param WC_Order $order Order object.
	 * @return bool
	 */
	private static function is_store_api_cart_order( WC_Order $order ): bool {
		if ( $order->has_status( 'checkout-draft' ) ) {
			return true;
		}

		return WC()->session
			&& (int) WC()->session->get( 'store_api_draft_order', 0 ) === $order->get_id()
			&& $order->has_status( array( 'pending', 'failed' ) )
			&& ! $order->is_paid();
	}

	/** Remove zero-value metadata so admin totals and receipts show only actual fees. */
	public static function write_fee_amounts( WC_Order $order, float $surcharge, float $card_difference ): void {
		foreach ( array( 'surcharge' => $surcharge, 'card_difference' => $card_difference ) as $key => $amount ) {
			if ( $amount > 0 ) {
				$order->update_meta_data( "_bmspay_{$key}_amount", bmspay_format_decimal_amount( $amount ) );
			} else {
				$order->delete_meta_data( "_bmspay_{$key}_amount" );
				$order->delete_meta_data( "_bmspay_{$key}_percent" );
			}
		}
	}

	/**
	 * Write the surcharge and card difference amounts and percents to order meta.
	 *
	 * @param WC_Order $order     Order object.
	 * @param array    $breakdown Charge breakdown from bmspay_get_cart_charge_breakdown().
	 * @return void
	 */
	public static function write_charge_meta( WC_Order $order, array $breakdown ): void {
		self::write_fee_amounts( $order, $breakdown['surcharge_amount'], $breakdown['card_difference_amount'] );
		foreach ( array( 'surcharge', 'card_difference' ) as $key ) {
			if ( $breakdown[ $key . '_amount' ] > 0 ) {
				$order->update_meta_data( "_bmspay_{$key}_percent", $breakdown[ $key . '_percent' ] );
			}
		}
	}

	/**
	 * Display surcharge and card difference in order totals (Order Received, emails).
	 *
	 * @param array    $totals      Order totals array.
	 * @param WC_Order $order       Order object.
	 * @param string   $tax_display Tax display mode.
	 * @return array
	 */
	public static function display_order_item_totals( array $totals, $order, string $tax_display ): array {
		if ( ! self::is_plugin_active() ) {
			return $totals;
		}

		if ( ! $order instanceof WC_Order ) {
			return $totals;
		}

		if ( $order->get_payment_method() !== 'bmspay_blackstone_payment' ) {
			return $totals;
		}

		$surcharge_amount        = (float) ( $order->get_meta( '_bmspay_surcharge_amount', true ) ?: 0 );
		$surcharge_percent       = (float) ( $order->get_meta( '_bmspay_surcharge_percent', true ) ?: 0 );

		$card_difference_amount  = (float) ( $order->get_meta( '_bmspay_card_difference_amount', true ) ?: 0 );
		$card_difference_percent = (float) ( $order->get_meta( '_bmspay_card_difference_percent', true ) ?: 0 );

		if ( $surcharge_amount <= 0 && $card_difference_amount <= 0 ) {
			return $totals;
		}

		$gateway = bmspay_get_gateway();
		$new_totals = array();

		foreach ( $totals as $key => $total ) {
			if ( $key === 'order_total' ) {
				if ( $surcharge_amount ) {
					$new_totals['bmspay_surcharge'] = array(
						'label' => $gateway->get_label_surcharge() . ' (' . number_format( (float) $surcharge_percent, 2 ) . '%)',
						'value' => wc_price( (float) $surcharge_amount, array( 'currency' => $order->get_currency() ) ),
					);
				}

				if ( $card_difference_amount ) {
					$new_totals['bmspay_card_difference'] = array(
						'label' => $gateway->get_label_card_difference() . ' (' . number_format( (float) $card_difference_percent, 2 ) . '%)',
						'value' => wc_price( (float) $card_difference_amount, array( 'currency' => $order->get_currency() ) ),
					);
				}
			}

			$new_totals[ $key ] = $total;
		}

		return $new_totals;
	}

	/**
	 * Display surcharge and card difference in admin order totals.
	 *
	 * @param int $order_id Order ID.
	 * @return void
	 */
	public static function display_admin_order_totals( int $order_id ): void {
		if ( ! self::is_plugin_active() ) {
			return;
		}

		$order = wc_get_order( $order_id );

		if ( ! $order instanceof WC_Order ) {
			return;
		}

		if ( $order->get_payment_method() !== 'bmspay_blackstone_payment' ) {
			return;
		}

		$surcharge_amount        = (float) $order->get_meta( '_bmspay_surcharge_amount', true );
		$surcharge_percent       = $order->get_meta( '_bmspay_surcharge_percent', true );

		$card_difference_amount  = (float) $order->get_meta( '_bmspay_card_difference_amount', true );
		$card_difference_percent = $order->get_meta( '_bmspay_card_difference_percent', true );

		if ( ! $surcharge_amount && ! $card_difference_amount ) {
			return;
		}

		$gateway = bmspay_get_gateway();
		?>

		<?php if ( $surcharge_amount ) : ?>
		<tr>
			<td class="label"><?php echo esc_html( $gateway->get_label_surcharge() ); ?>:</td>
			<td width="1%"></td>
			<td class="total">
				<span class="woocommerce-Price-amount amount">
					<?php echo wc_price( $surcharge_amount ); ?>
					<?php if ( $surcharge_percent ) : ?>
						<span class="bmspay-percent"> (<?php echo esc_html( number_format( (float) $surcharge_percent, 2 ) ); ?>%)</span>
					<?php endif; ?>
				</span>
			</td>
		</tr>
		<?php endif; ?>

		<?php if ( $card_difference_amount ) : ?>
		<tr>
			<td class="label"><?php echo esc_html( $gateway->get_label_card_difference() ); ?>:</td>
			<td width="1%"></td>
			<td class="total">
				<span class="woocommerce-Price-amount amount">
					<?php echo wc_price( $card_difference_amount ); ?>
					<?php if ( $card_difference_percent ) : ?>
						<span class="bmspay-percent"> (<?php echo esc_html( number_format( (float) $card_difference_percent, 2 ) ); ?>%)</span>
					<?php endif; ?>
				</span>
			</td>
		</tr>
		<?php endif; ?>

		<?php
	}

	/**
	 * Add the surcharge and card difference back after WooCommerce recalculates an order.
	 *
	 * calculate_totals() sums the line items, shipping and taxes, so at this point
	 * the order total is the amount before the plugin's fees: that is the base.
	 * An order that is already paid keeps the fees it was charged; an unpaid one
	 * (e.g. edited in the admin before the customer pays) gets them recomputed on
	 * the new base with the percents stored when it was placed.
	 *
	 * @param bool     $and_taxes Whether to recalculate taxes.
	 * @param WC_Order $order     Order object.
	 * @return void
	 */
	public static function adjust_order_totals( bool $and_taxes, $order ): void {
		if ( ! self::is_plugin_active() ) {
			return;
		}

		if ( ! $order instanceof WC_Order || $order instanceof WC_Order_Refund ) {
			return;
		}

		if ( $order->get_payment_method() !== 'bmspay_blackstone_payment' ) {
			return;
		}

		$overrides = bmspay_get_charge_overrides_from_order_meta( $order->get_id() );

		$base = (float) $order->get_total();
		$fees = array();
		foreach ( array( 'surcharge' => 'response_SurchargePercent', 'card_difference' => 'response_CardDifferencePercent' ) as $key => $field ) {
			$percent = (float) ( $overrides[ $field ] ?? 0 );
			$fees[ $key ] = ! $order->get_date_paid() && $percent > 0
				? bmspay_calculate_fee( $base, $percent )
				: (float) $order->get_meta( "_bmspay_{$key}_amount", true );
		}
		if ( empty( $overrides ) && ! array_sum( $fees ) ) {
			return;
		}

		$order->set_total( bmspay_round_amount( $base + array_sum( $fees ) ) );
		self::write_fee_amounts( $order, $fees['surcharge'], $fees['card_difference'] );
		$order->save();
	}

	/**
	 * Display save card checkbox on checkout and order pay pages.
	 *
	 * @return void
	 */
	public static function display_save_card_option(): void {
		if ( ! self::is_plugin_active() ) {
			return;
		}

		if ( ! is_user_logged_in() ) {
			return;
		}

		$payment_method = '';

		if ( function_exists( 'is_order_pay_page' ) && is_order_pay_page() ) {
			global $wp;
			if ( isset( $wp->query_vars['order-pay'] ) ) {
				$order_id = absint( $wp->query_vars['order-pay'] );
				$order    = wc_get_order( $order_id );
				if ( $order ) {
					$payment_method = $order->get_payment_method();
				}
			}
		} else {
			$payment_method = isset( $_POST['payment_method'] )
				? sanitize_text_field( wp_unslash( $_POST['payment_method'] ) )
				: '';
		}

		if ( $payment_method !== 'bmspay_blackstone_payment' ) {
			return;
		}

		echo '<p class="form-row woocommerce-SavedPaymentMethods-saveNew">';
		woocommerce_form_field(
			'save_card',
			array(
				'type'  => 'checkbox',
				'class' => array( 'form-row-wide' ),
				'label' => __( 'Save card for future purchases', 'blackstone-online-gateway' ),
			),
			false
		);
		echo '</p>';
	}

	/**
	 * Add hidden field for 3DS response.
	 *
	 * @param object $checkout Checkout object.
	 * @return void
	 */
	public static function add_threeds_hidden_field( $checkout ): void {
		if ( ! self::is_plugin_active() ) {
			return;
		}

		echo '<input type="hidden" name="threeds_response" id="threeds_response" value="">';
	}

	/**
	 * Reorder payment methods menu item in My Account.
	 *
	 * @param array $items Menu items.
	 * @return array
	 */
	public static function reorder_payment_methods_menu( array $items ): array {
		if ( ! self::is_plugin_active() ) {
			return $items;
		}

		if ( isset( $items['payment-methods'] ) ) {
			unset( $items['payment-methods'] );
		}

		$logout = isset( $items['customer-logout'] ) ? $items['customer-logout'] : '';
		if ( $logout ) {
			unset( $items['customer-logout'] );
		}

		$items['payment-methods'] = __( 'Payment methods', 'blackstone-online-gateway' );

		if ( $logout ) {
			$items['customer-logout'] = $logout;
		}

		return $items;
	}

	/**
	 * Force order total recalculation when the customer loads the pay-for-order page.
	 *
	 * Runs early on template_redirect — before wp_enqueue_scripts — so the 3DS
	 * authentication and the rendered totals all use the correct amount even when
	 * the admin modified items without clicking "Recalculate".
	 *
	 * @return void
	 */
	public static function ensure_pay_page_total_consistency_on_load(): void {
		if ( ! self::is_plugin_active() ) {
			return;
		}

		if ( ! function_exists( 'is_wc_endpoint_url' ) || ! is_wc_endpoint_url( 'order-pay' ) ) {
			return;
		}

		global $wp;
		$order_id = isset( $wp->query_vars['order-pay'] ) ? absint( $wp->query_vars['order-pay'] ) : 0;
		if ( ! $order_id ) {
			return;
		}

		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		if ( $order->get_payment_method() !== 'bmspay_blackstone_payment' ) {
			return;
		}

		// Anyone can request /order-pay/<id>/; WooCommerce checks the key later, when
		// it renders the page. Nothing is recalculated for someone else's order.
		if ( ! bmspay_is_order_pay_request_for( $order ) ) {
			return;
		}

		bmspay_ensure_order_total_consistency( $order );
	}
}

add_action( 'woocommerce_review_order_before_order_total', array( 'Bmspay_Checkout_Display', 'display_surcharge_in_checkout' ) );
add_filter( 'woocommerce_calculated_total', array( 'Bmspay_Checkout_Display', 'adjust_calculated_total' ), 20 );
add_action( 'woocommerce_checkout_update_order_meta', array( 'Bmspay_Checkout_Display', 'save_order_meta' ), 10, 2 );
add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( 'Bmspay_Checkout_Display', 'save_store_api_order_meta' ) );
add_filter( 'woocommerce_get_order_item_totals', array( 'Bmspay_Checkout_Display', 'display_order_item_totals' ), 10, 3 );
add_action( 'woocommerce_admin_order_totals_after_tax', array( 'Bmspay_Checkout_Display', 'display_admin_order_totals' ) );
add_action( 'woocommerce_order_after_calculate_totals', array( 'Bmspay_Checkout_Display', 'adjust_order_totals' ), 10, 2 );

add_action( 'woocommerce_after_order_notes', array( 'Bmspay_Checkout_Display', 'add_threeds_hidden_field' ) );
add_filter( 'woocommerce_account_menu_items', array( 'Bmspay_Checkout_Display', 'reorder_payment_methods_menu' ) );
add_action( 'template_redirect', array( 'Bmspay_Checkout_Display', 'ensure_pay_page_total_consistency_on_load' ), 5 );
add_filter( 'woocommerce_order_actions', array( 'BMSPay_Blackstone_Payment', 'add_allow_payment_retry_action' ) );
add_action( 'woocommerce_order_action_bmspay_allow_payment_retry', array( 'BMSPay_Blackstone_Payment', 'allow_payment_retry' ) );

/**
 * AJAX handler for client-side 3DS log events.
 * Receives sanitized level/message from the browser and writes to the gateway log.
 */
function bmspay_handle_3ds_client_log() {
	if ( ! check_ajax_referer( 'bmspay_3ds_client_log', 'nonce', false ) ) {
		wp_die( 0 );
	}

	$level   = isset( $_POST['level'] ) ? sanitize_key( $_POST['level'] ) : 'debug';
	$message = isset( $_POST['message'] ) ? substr( sanitize_text_field( wp_unslash( $_POST['message'] ) ), 0, 500 ) : '';

	if ( empty( $message ) ) {
		wp_die( 0 );
	}

	$allowed_levels = array( 'debug', 'info', 'warning', 'error' );
	if ( ! in_array( $level, $allowed_levels, true ) ) {
		$level = 'debug';
	}

	// Anyone with a checkout page can call this, so it only writes when the merchant
	// turned debug logging on, and at most a few lines per visitor per minute.
	$settings = get_option( 'woocommerce_bmspay_blackstone_payment_settings', array() );
	if ( empty( $settings['debug'] ) || 'yes' !== $settings['debug'] ) {
		wp_send_json_success();
	}

	$rate_key = 'bmspay_3ds_log_' . md5( Bmspay_Credential_Manager::get_client_ip() );
	$count    = (int) get_transient( $rate_key );
	if ( $count >= 30 ) {
		wp_send_json_error( null, 429 );
	}
	set_transient( $rate_key, $count + 1, MINUTE_IN_SECONDS );

	Bmspay_Logger::debug( '[JS] [' . strtoupper( $level ) . '] ' . $message, 'bmspay-gateway' );

	wp_send_json_success();
}
add_action( 'wp_ajax_bmspay_3ds_client_log', 'bmspay_handle_3ds_client_log' );
add_action( 'wp_ajax_nopriv_bmspay_3ds_client_log', 'bmspay_handle_3ds_client_log' );

/**
 * AJAX handler to force-refresh 3DS credentials when the JS SDK gets a 401.
 * Returns fresh apiKey + token so the client can retry the verify() call.
 */
function bmspay_handle_3ds_token_refresh() {
	if ( ! check_ajax_referer( 'bmspay_3ds_refresh_token', 'nonce', false ) ) {
		wp_send_json_error( array( 'message' => 'Invalid nonce' ), 403 );
	}

	$rate_key = 'bmspay_3ds_refresh_' . md5( Bmspay_Credential_Manager::get_client_ip() );
	if ( get_transient( $rate_key ) ) {
		wp_send_json_error( array( 'message' => 'Too many refresh requests. Please wait before retrying.' ), 429 );
	}
	set_transient( $rate_key, 1, 60 );

	$gateways = WC()->payment_gateways()->payment_gateways();
	if ( ! isset( $gateways['bmspay_blackstone_payment'] ) ) {
		wp_send_json_error( array( 'message' => 'Gateway not available' ), 500 );
	}

	$gateway = $gateways['bmspay_blackstone_payment'];

	if ( ! $gateway->is_3ds_active() ) {
		wp_send_json_error( array( 'message' => '3D Secure is not active.' ), 400 );
	}

	$result = $gateway->refresh_3ds_token();

	if ( is_wp_error( $result ) ) {
		// Anyone can call this endpoint: the details go to the log only.
		Bmspay_Logger::warning( '3DS: credential refresh failed: ' . $result->get_error_message() );
		wp_send_json_error( array( 'message' => 'Could not refresh the 3D Secure session. Please reload the page.' ), 502 );
	}

	wp_send_json_success( $result );
}
add_action( 'wp_ajax_bmspay_3ds_refresh_token', 'bmspay_handle_3ds_token_refresh' );
add_action( 'wp_ajax_nopriv_bmspay_3ds_refresh_token', 'bmspay_handle_3ds_token_refresh' );
