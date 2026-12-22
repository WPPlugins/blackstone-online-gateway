<?php
/**
 * Google Pay and Apple Pay
 *
 * Whether each wallet is offered, the configuration the checkout scripts need,
 * validation of the wallet data posted with the order, Apple Pay merchant
 * validation, the Apple Pay domain verification file and the wallet log. The
 * sale itself is sent by BMSPay_Blackstone_Payment::process_wallet_payment();
 * the settings screen and its test live in Bmspay_Wallet_Settings and
 * Bmspay_Wallet_Verifier.
 *
 * @package Blackstone_Online_Gateway
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Bmspay_Wallets class.
 */
class Bmspay_Wallets {

	/**
	 * Fields the checkout posts with a wallet payment.
	 */
	const FIELD_TYPE  = 'bmspay_wallet_type';
	const FIELD_TOKEN = 'bmspay_wallet_token';
	const FIELD_TOTAL = 'bmspay_wallet_total';

	/**
	 * Nonce action for Apple Pay merchant validation.
	 */
	const APPLE_PAY_NONCE_ACTION = 'bmspay_apple_pay_validate';

	/**
	 * Merchant validation requests allowed per visitor per minute.
	 */
	const APPLE_PAY_VALIDATION_LIMIT = 10;

	/**
	 * Nonce action for browser events sent to the wallet log.
	 */
	const EVENT_NONCE_ACTION = 'bmspay_wallet_event';

	/**
	 * Browser events accepted per visitor per minute.
	 */
	const EVENT_LIMIT = 20;

	/**
	 * Gateway instance.
	 *
	 * @var BMSPay_Blackstone_Payment
	 */
	private BMSPay_Blackstone_Payment $gateway;

	/**
	 * Wallet test.
	 *
	 * @var Bmspay_Wallet_Verifier
	 */
	private Bmspay_Wallet_Verifier $verifier;

	/**
	 * Constructor.
	 *
	 * @param BMSPay_Blackstone_Payment $gateway  Gateway instance.
	 * @param Bmspay_Wallet_Verifier    $verifier Wallet test.
	 */
	public function __construct( BMSPay_Blackstone_Payment $gateway, Bmspay_Wallet_Verifier $verifier ) {
		$this->gateway  = $gateway;
		$this->verifier = $verifier;
	}

	/**
	 * Register the request handlers. Called once when the plugin loads.
	 *
	 * @return void
	 */
	public static function register_hooks(): void {
		add_action( 'init', array( __CLASS__, 'maybe_serve_apple_pay_domain_association' ), 0 );
		add_action( 'wp_ajax_bmspay_apple_pay_validate_merchant', array( __CLASS__, 'ajax_validate_apple_pay_merchant' ) );
		add_action( 'wp_ajax_nopriv_bmspay_apple_pay_validate_merchant', array( __CLASS__, 'ajax_validate_apple_pay_merchant' ) );
		add_action( 'wp_ajax_bmspay_wallet_event', array( __CLASS__, 'ajax_log_client_event' ) );
		add_action( 'wp_ajax_nopriv_bmspay_wallet_event', array( __CLASS__, 'ajax_log_client_event' ) );
	}

	/**
	 * Write to the wallet log (WooCommerce > Status > Logs, source bmspay-wallets).
	 *
	 * Wallet events are few and matter for support, so info and above are
	 * always written; debug lines only with debug logging on.
	 *
	 * @param string $level   debug, info, warning or error.
	 * @param string $message Message, without card data or wallet tokens.
	 * @return void
	 */
	public static function log( string $level, string $message ): void {
		if ( 'debug' === $level ) {
			Bmspay_Logger::debug( $message, Bmspay_Constants::WALLET_LOG_SOURCE );
			return;
		}

		Bmspay_Logger::log( $level, $message, Bmspay_Constants::WALLET_LOG_SOURCE );
	}

	/**
	 * Register the shared wallet script and stylesheet (classic and block checkout).
	 *
	 * The Google Pay and Apple Pay libraries are loaded by bmspay-wallets.js
	 * itself, and only when their wallet is enabled.
	 *
	 * @return void
	 */
	public static function register_assets(): void {
		$plugin_file = BMSPAY_PLUGIN_PATH . 'blackstone-online-gateway.php';

		wp_register_script(
			'bmspay-wallets',
			plugins_url( 'assets/js/bmspay-wallets.js', $plugin_file ),
			array(),
			Bmspay_Constants::PLUGIN_VERSION,
			true
		);

		wp_register_style(
			'bmspay-wallets',
			plugins_url( 'assets/css/bmspay-wallets.css', $plugin_file ),
			array(),
			Bmspay_Constants::PLUGIN_VERSION
		);
	}

	/**
	 * Whether customers are offered a wallet: the gateway and the wallet are on,
	 * and the wallet's last test passed with the current settings.
	 *
	 * @param string $wallet Bmspay_Constants::WALLET_GOOGLE_PAY or WALLET_APPLE_PAY.
	 * @return bool
	 */
	public function is_enabled( string $wallet ): bool {
		if ( 'yes' !== $this->gateway->enabled ) {
			return false;
		}

		if ( Bmspay_Constants::WALLET_GOOGLE_PAY === $wallet ) {
			$switched_on = 'yes' === $this->gateway->get_google_pay_enabled();
		} elseif ( Bmspay_Constants::WALLET_APPLE_PAY === $wallet ) {
			$switched_on = 'yes' === $this->gateway->get_apple_pay_enabled();
		} else {
			return false;
		}

		return $switched_on && $this->verifier->is_verified( $wallet );
	}

	/**
	 * Whether any wallet is enabled.
	 *
	 * @return bool
	 */
	public function has_enabled_wallets(): bool {
		return $this->is_enabled( Bmspay_Constants::WALLET_GOOGLE_PAY ) || $this->is_enabled( Bmspay_Constants::WALLET_APPLE_PAY );
	}

	/**
	 * Human-readable wallet name.
	 *
	 * @param string $wallet Wallet identifier.
	 * @return string
	 */
	public static function get_wallet_name( string $wallet ): string {
		return Bmspay_Constants::WALLET_APPLE_PAY === $wallet ? 'Apple Pay' : 'Google Pay';
	}

	/**
	 * Configuration for bmspay-wallets.js, or null when no wallet is enabled.
	 *
	 * Contains no secret: everything here is meant for the browser.
	 *
	 * @return array|null
	 */
	public function get_client_config(): ?array {
		if ( ! $this->has_enabled_wallets() ) {
			return null;
		}

		$config = array(
			'ajaxUrl'     => admin_url( 'admin-ajax.php' ),
			'currency'    => get_woocommerce_currency(),
			'countryCode' => WC()->countries ? WC()->countries->get_base_country() : 'US',
			'storeName'   => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
			'googlePay'   => null,
			'applePay'    => null,
			// Browser events (button not shown, sheet errors) go to the wallet log only with debug logging on.
			'log'         => Bmspay_Logger::is_debug_enabled() ? array( 'nonce' => wp_create_nonce( self::EVENT_NONCE_ACTION ) ) : null,
			'i18n'        => array(
				'or'            => __( 'Or pay with card', 'blackstone-online-gateway' ),
				'failed'        => __( 'The wallet payment could not be completed. Please try again or pay with your card.', 'blackstone-online-gateway' ),
				'appleSession'  => __( 'Apple Pay could not be started. Please try again or pay with your card.', 'blackstone-online-gateway' ),
				'invalidTotal'  => __( 'The order total is not available yet. Please wait a moment and try again.', 'blackstone-online-gateway' ),
				'checkFields'   => __( 'Please complete the required checkout fields before paying.', 'blackstone-online-gateway' ),
			),
		);

		if ( $this->is_enabled( Bmspay_Constants::WALLET_GOOGLE_PAY ) ) {
			$config['googlePay'] = array(
				'sdkUrl'              => Bmspay_Constants::GOOGLE_PAY_SDK_URL,
				'environment'         => $this->gateway->is_test_environment() ? 'TEST' : 'PRODUCTION',
				'merchantId'          => $this->gateway->get_google_pay_merchant_id(),
				'gateway'             => Bmspay_Constants::GOOGLE_PAY_GATEWAY,
				'gatewayMerchantId'   => (string) $this->gateway->get_api_mid(),
				'allowedCardNetworks' => Bmspay_Constants::GOOGLE_PAY_CARD_NETWORKS,
				'allowedAuthMethods'  => Bmspay_Constants::GOOGLE_PAY_AUTH_METHODS,
			);
		}

		if ( $this->is_enabled( Bmspay_Constants::WALLET_APPLE_PAY ) ) {
			$config['applePay'] = array(
				'sdkUrl'               => Bmspay_Constants::APPLE_PAY_SDK_URL,
				'supportedNetworks'    => Bmspay_Constants::APPLE_PAY_NETWORKS,
				'merchantCapabilities' => Bmspay_Constants::APPLE_PAY_CAPABILITIES,
				'validateNonce'        => wp_create_nonce( self::APPLE_PAY_NONCE_ACTION ),
			);
		}

		return $config;
	}

	/**
	 * Whether the current request carries a wallet payment.
	 *
	 * @return bool
	 */
	public static function is_wallet_payment_posted(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies the checkout nonce.
		return ! empty( $_POST[ self::FIELD_TYPE ] ) && ! empty( $_POST[ self::FIELD_TOKEN ] );
	}

	/**
	 * Read and validate the wallet payment posted with the order.
	 *
	 * @return array|WP_Error { wallet, token, total } or an error with a customer-facing message.
	 */
	public function get_posted_wallet_payment() {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- WooCommerce verifies the checkout nonce.
		$wallet = isset( $_POST[ self::FIELD_TYPE ] ) ? sanitize_key( wp_unslash( $_POST[ self::FIELD_TYPE ] ) ) : '';
		$token  = isset( $_POST[ self::FIELD_TOKEN ] ) ? trim( (string) wp_unslash( $_POST[ self::FIELD_TOKEN ] ) ) : '';
		$total  = isset( $_POST[ self::FIELD_TOTAL ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::FIELD_TOTAL ] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		if ( ! in_array( $wallet, array( Bmspay_Constants::WALLET_GOOGLE_PAY, Bmspay_Constants::WALLET_APPLE_PAY ), true ) || ! $this->is_enabled( $wallet ) ) {
			return new WP_Error( 'bmspay_wallet_unavailable', __( 'This payment method is not available. Please pay with your card.', 'blackstone-online-gateway' ) );
		}

		if ( ! self::is_valid_token( $token ) ) {
			return new WP_Error(
				'bmspay_wallet_invalid_token',
				sprintf(
					/* translators: %s: Google Pay or Apple Pay */
					__( 'The %s payment could not be read. Please try again.', 'blackstone-online-gateway' ),
					self::get_wallet_name( $wallet )
				)
			);
		}

		if ( '' === $total || ! is_numeric( $total ) || (float) $total < 0 ) {
			return new WP_Error( 'bmspay_wallet_invalid_total', __( 'The order total could not be confirmed. Please try again.', 'blackstone-online-gateway' ) );
		}

		return array(
			'wallet' => $wallet,
			'token'  => $token,
			'total'  => round( (float) $total, 2 ),
		);
	}

	/**
	 * A wallet token is the base64 of the wallet's token JSON.
	 *
	 * @param string $token Posted token.
	 * @return bool
	 */
	public static function is_valid_token( string $token ): bool {
		if ( '' === $token || strlen( $token ) > Bmspay_Constants::WALLET_TOKEN_MAX_LENGTH ) {
			return false;
		}

		if ( ! preg_match( '/^[A-Za-z0-9+\/]+={0,2}$/', $token ) ) {
			return false;
		}

		$decoded = base64_decode( $token, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Wallet tokens are base64 JSON by contract.

		return false !== $decoded && is_array( json_decode( $decoded, true ) );
	}

	/**
	 * The store domain, as registered with Apple through Blackstone.
	 *
	 * Taken from the site URL, never from the request, so a visitor cannot ask
	 * for a session for another domain.
	 *
	 * @return string
	 */
	public static function get_store_domain(): string {
		return strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
	}

	/**
	 * Whether a URL is an Apple Pay merchant validation URL.
	 *
	 * @param string $url URL from the onvalidatemerchant event.
	 * @return bool
	 */
	public static function is_apple_pay_validation_url( string $url ): bool {
		$parts = wp_parse_url( $url );

		return is_array( $parts )
			&& isset( $parts['scheme'], $parts['host'] )
			&& 'https' === strtolower( $parts['scheme'] )
			&& ! isset( $parts['user'] )
			&& ! isset( $parts['pass'] )
			&& ! isset( $parts['port'] )
			&& in_array( strtolower( $parts['host'] ), Bmspay_Constants::APPLE_PAY_GATEWAY_HOSTS, true );
	}

	/**
	 * Keep at most one minute of accepted attempts. Expiring the transient
	 * only cleans up idle visitors, each attempt expires independently.
	 */
	private static function allow_attempt( string $key, int $limit ): bool {
		$now      = time();
		$attempts = get_transient( $key );
		$attempts = is_array( $attempts ) ? array_filter(
			$attempts,
			static fn( $at ) => $at > $now - MINUTE_IN_SECONDS
		) : array();
		if ( count( $attempts ) >= $limit ) {
			return false;
		}

		$attempts[] = $now;
		set_transient( $key, array_values( $attempts ), MINUTE_IN_SECONDS );
		return true;
	}

	/**
	 * AJAX: create an Apple Pay merchant session through Blackstone.
	 *
	 * Open to guests, as any shopper can pay with Apple Pay; protected by a nonce
	 * and a per-visitor rate limit because each call reaches the Blackstone API.
	 *
	 * @return void
	 */
	public static function ajax_validate_apple_pay_merchant(): void {
		if ( ! check_ajax_referer( self::APPLE_PAY_NONCE_ACTION, 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Your session expired. Please reload the page and try again.', 'blackstone-online-gateway' ) ), 403 );
		}

		$rate_key = 'bmspay_applepay_' . md5( self::get_client_ip() );
		if ( ! self::allow_attempt( $rate_key, self::APPLE_PAY_VALIDATION_LIMIT ) ) {
			wp_send_json_error( array( 'message' => __( 'Too many attempts. Please wait a minute and try again.', 'blackstone-online-gateway' ) ), 429 );
		}

		$gateway = self::get_gateway();
		if ( ! $gateway || ! $gateway->get_wallets()->is_enabled( Bmspay_Constants::WALLET_APPLE_PAY ) ) {
			wp_send_json_error( array( 'message' => __( 'Apple Pay is not available.', 'blackstone-online-gateway' ) ), 400 );
		}

		$validation_url = isset( $_POST['validationURL'] ) ? esc_url_raw( wp_unslash( $_POST['validationURL'] ), array( 'https' ) ) : '';
		if ( ! self::is_apple_pay_validation_url( $validation_url ) ) {
			wp_send_json_error( array( 'message' => __( 'Apple Pay could not be started.', 'blackstone-online-gateway' ) ), 400 );
		}

		$session = $gateway->create_apple_pay_session( $validation_url, self::get_store_domain() );

		if ( is_wp_error( $session ) || empty( $session['merchantSessionIdentifier'] ) ) {
			$detail = '';
			if ( is_wp_error( $session ) ) {
				$data   = $session->get_error_data();
				$detail = $session->get_error_message()
					. ( is_array( $data ) && ! empty( $data['http_code'] ) ? ' (HTTP ' . (int) $data['http_code'] . ')' : '' )
					. ( is_array( $data ) && ! empty( $data['detail'] ) ? ' Blackstone says: ' . $data['detail'] : '' );
			}
			self::log(
				'error',
				'Apple Pay merchant validation failed for domain ' . self::get_store_domain() . ': '
				. ( '' !== $detail ? $detail : 'no merchant session returned' )
			);
			wp_send_json_error( array( 'message' => __( 'Apple Pay could not be started.', 'blackstone-online-gateway' ) ), 502 );
		}

		wp_send_json_success( $session );
	}

	/**
	 * AJAX: write a browser event to the wallet log, such as why a wallet button
	 * was not shown or the error a payment sheet returned.
	 *
	 * Open to guests, as any shopper's browser reports. Only active with debug
	 * logging on; accepts known events only, and is rate-limited per visitor.
	 *
	 * @return void
	 */
	public static function ajax_log_client_event(): void {
		if ( ! Bmspay_Logger::is_debug_enabled() ) {
			wp_send_json_success();
		}

		if ( ! check_ajax_referer( self::EVENT_NONCE_ACTION, 'nonce', false ) ) {
			wp_send_json_error( null, 403 );
		}

		$rate_key = 'bmspay_wallet_event_' . md5( self::get_client_ip() );
		if ( ! self::allow_attempt( $rate_key, self::EVENT_LIMIT ) ) {
			wp_send_json_error( null, 429 );
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified above.
		$wallet  = isset( $_POST['wallet'] ) ? sanitize_key( wp_unslash( $_POST['wallet'] ) ) : '';
		$event   = isset( $_POST['event'] ) ? sanitize_key( wp_unslash( $_POST['event'] ) ) : '';
		$context = isset( $_POST['context'] ) && 'blocks' === sanitize_key( wp_unslash( $_POST['context'] ) ) ? 'block checkout' : 'classic checkout';
		$detail  = isset( $_POST['detail'] ) ? sanitize_text_field( wp_unslash( $_POST['detail'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$events = array(
			'sdk_failed'    => 'its script could not be loaded, so the button is not shown.',
			'not_ready'     => 'Google Pay is not available in this browser, so the button is not shown.',
			'unsupported'   => 'this browser does not support Apple Pay, so the button is not shown.',
			'cannot_pay'    => 'Apple Pay cannot make payments on this device, so the button is not shown.',
			'sheet_error'   => 'the payment sheet returned an error.',
			'session_error' => 'the Apple Pay session could not be started.',
		);

		if ( ! in_array( $wallet, Bmspay_Constants::WALLETS, true ) || ! isset( $events[ $event ] ) ) {
			wp_send_json_error( null, 400 );
		}

		self::log(
			'debug',
			sprintf(
				'%1$s in a customer\'s browser (%2$s): %3$s%4$s',
				self::get_wallet_name( $wallet ),
				$context,
				$events[ $event ],
				'' !== $detail ? ' Detail: ' . substr( $detail, 0, 200 ) : ''
			)
		);

		wp_send_json_success();
	}

	/**
	 * Serve the Apple Pay domain verification file Blackstone provided.
	 *
	 * Apple fetches it at the root of the domain, so it only works when
	 * WordPress answers requests for the domain root. Served whenever the
	 * content is set, even with Apple Pay off: Apple checks it when the domain
	 * is registered, and the settings test needs it before Apple Pay can be
	 * turned on.
	 *
	 * @return void
	 */
	public static function maybe_serve_apple_pay_domain_association(): void {
		$request_uri = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : '';
		$path        = (string) wp_parse_url( $request_uri, PHP_URL_PATH );

		if ( Bmspay_Constants::APPLE_PAY_DOMAIN_ASSOCIATION_PATH !== $path ) {
			return;
		}

		$settings = get_option( 'woocommerce_bmspay_blackstone_payment_settings', array() );
		$content  = isset( $settings['apple_pay_domain_association'] )
			? Bmspay_Wallet_Verifier::normalize_file( (string) $settings['apple_pay_domain_association'] )
			: '';

		if ( '' === $content ) {
			return;
		}

		nocache_headers();
		status_header( 200 );
		header( 'Content-Type: text/plain; charset=utf-8' );
		header( 'X-Content-Type-Options: nosniff' );
		echo $content; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Served as text/plain with nosniff; the content is set by a store administrator.
		exit;
	}

	/**
	 * The registered gateway instance.
	 *
	 * @return BMSPay_Blackstone_Payment|null
	 */
	private static function get_gateway(): ?BMSPay_Blackstone_Payment {
		if ( ! function_exists( 'WC' ) || ! WC()->payment_gateways() ) {
			return null;
		}

		$gateways = WC()->payment_gateways()->payment_gateways();

		return isset( $gateways['bmspay_blackstone_payment'] ) && $gateways['bmspay_blackstone_payment'] instanceof BMSPay_Blackstone_Payment
			? $gateways['bmspay_blackstone_payment']
			: null;
	}

	/**
	 * Visitor IP, for rate limiting only.
	 *
	 * @return string
	 */
	private static function get_client_ip(): string {
		$ip = Bmspay_Credential_Manager::get_client_ip();

		return '' !== $ip ? $ip : 'unknown';
	}
}
