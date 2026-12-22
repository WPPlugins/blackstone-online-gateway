<?php
/**
 * Google Pay and Apple Pay setup test
 *
 * Checks that a wallet can work on this store: the Blackstone connection,
 * HTTPS and, for Apple Pay, the domain verification file and a merchant
 * session from Blackstone for this domain. A wallet is only offered at
 * checkout while its last test passed with the current settings: changing
 * the store domain, the environment, the merchant account or the wallet's
 * own settings hides it until the test runs again.
 *
 * @package Blackstone_Online_Gateway
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Bmspay_Wallet_Verifier class.
 */
class Bmspay_Wallet_Verifier {

	/**
	 * Option holding the last test result of each wallet.
	 */
	const OPTION = 'bmspay_wallet_tests';

	/**
	 * Wallet status, from its last test and the current settings.
	 */
	const STATUS_PASSED   = 'passed';
	const STATUS_FAILED   = 'failed';
	const STATUS_CHANGED  = 'changed';
	const STATUS_UNTESTED = 'untested';

	/**
	 * Result of a single check. An "info" check reports something the test
	 * cannot verify; it does not make the test fail.
	 */
	const CHECK_PASS = 'pass';
	const CHECK_FAIL = 'fail';
	const CHECK_INFO = 'info';

	/**
	 * Gateway instance.
	 *
	 * @var BMSPay_Blackstone_Payment
	 */
	private BMSPay_Blackstone_Payment $gateway;

	/**
	 * API client.
	 *
	 * @var Bmspay_Api_Client
	 */
	private Bmspay_Api_Client $api_client;

	/**
	 * Response parser.
	 *
	 * @var Bmspay_Response_Parser
	 */
	private Bmspay_Response_Parser $response_parser;

	/**
	 * Constructor.
	 *
	 * @param BMSPay_Blackstone_Payment $gateway         Gateway instance.
	 * @param Bmspay_Api_Client         $api_client      API client.
	 * @param Bmspay_Response_Parser    $response_parser Response parser.
	 */
	public function __construct( BMSPay_Blackstone_Payment $gateway, Bmspay_Api_Client $api_client, Bmspay_Response_Parser $response_parser ) {
		$this->gateway         = $gateway;
		$this->api_client      = $api_client;
		$this->response_parser = $response_parser;
	}

	/**
	 * Whether the wallet's last test passed with the current settings.
	 *
	 * @param string $wallet Wallet identifier.
	 * @return bool
	 */
	public function is_verified( string $wallet ): bool {
		return self::STATUS_PASSED === $this->get_status( $wallet );
	}

	/**
	 * The wallet's status: passed, failed, changed (passed, but the settings
	 * changed since) or untested.
	 *
	 * @param string $wallet Wallet identifier.
	 * @return string One of the STATUS_* constants.
	 */
	public function get_status( string $wallet ): string {
		$result = $this->get_result( $wallet );

		if ( null === $result ) {
			return self::STATUS_UNTESTED;
		}

		if ( empty( $result['passed'] ) ) {
			return self::STATUS_FAILED;
		}

		$fingerprint = isset( $result['fingerprint'] ) ? (string) $result['fingerprint'] : '';

		return hash_equals( $fingerprint, $this->get_fingerprint( $wallet ) ) ? self::STATUS_PASSED : self::STATUS_CHANGED;
	}

	/**
	 * The wallet's last test result.
	 *
	 * @param string $wallet Wallet identifier.
	 * @return array|null { passed, fingerprint, tested_at, domain, environment, checks }
	 */
	public function get_result( string $wallet ): ?array {
		$results = get_option( self::OPTION, array() );

		return is_array( $results ) && isset( $results[ $wallet ] ) && is_array( $results[ $wallet ] )
			? $results[ $wallet ]
			: null;
	}

	/**
	 * Run the wallet's test with the saved settings, store and log the result.
	 *
	 * @param string $wallet Wallet identifier.
	 * @return array The stored result.
	 */
	public function run( string $wallet ): array {
		$credentials = $this->check_credentials();
		$checks      = array( $credentials, $this->check_https( $wallet ) );

		if ( Bmspay_Constants::WALLET_APPLE_PAY === $wallet ) {
			$checks[] = $this->check_apple_pay_domain_file();
			$checks[] = $this->check_apple_pay_session( self::CHECK_PASS === $credentials['status'] );
		} else {
			$checks[] = $this->check_google_pay_merchant_id();
			$checks[] = $this->google_pay_note();
		}

		$result = array(
			'passed'      => ! in_array( self::CHECK_FAIL, wp_list_pluck( $checks, 'status' ), true ),
			'fingerprint' => $this->get_fingerprint( $wallet ),
			'tested_at'   => time(),
			'domain'      => Bmspay_Wallets::get_store_domain(),
			'environment' => $this->get_environment(),
			'checks'      => $checks,
		);

		$results = get_option( self::OPTION, array() );
		$results = is_array( $results ) ? $results : array();

		$results[ $wallet ] = $result;
		update_option( self::OPTION, $results, true );

		$this->log_result( $wallet, $result );

		return $result;
	}

	/**
	 * What the test result depends on. When any of it changes, the wallet is
	 * hidden until the test runs again.
	 *
	 * The API password and app key are left out on purpose: the result stores
	 * this hash, and a bad password breaks card payments too.
	 *
	 * @param string $wallet Wallet identifier.
	 * @return string
	 */
	public function get_fingerprint( string $wallet ): string {
		$values = array(
			'wallet'      => $wallet,
			'domain'      => Bmspay_Wallets::get_store_domain(),
			'environment' => $this->get_environment(),
			'username'    => (string) $this->gateway->get_api_username(),
			'mid'         => (string) $this->gateway->get_api_mid(),
			'cid'         => (string) $this->gateway->get_api_cid(),
			'app_type'    => (string) $this->gateway->get_app_type(),
		);

		if ( Bmspay_Constants::WALLET_APPLE_PAY === $wallet ) {
			$values['domain_file'] = md5( self::normalize_file( $this->gateway->get_apple_pay_domain_association() ) );
		} else {
			$values['merchant_id'] = $this->gateway->get_google_pay_merchant_id();
		}

		return hash( 'sha256', (string) wp_json_encode( $values ) );
	}

	/**
	 * The Blackstone API answers with the saved credentials.
	 *
	 * @return array Check.
	 */
	private function check_credentials(): array {
		$label       = __( 'Blackstone connection', 'blackstone-online-gateway' );
		$environment = $this->get_environment_name();
		$response    = $this->api_client->get_merchant_settings();

		if ( is_wp_error( $response ) ) {
			return $this->check(
				'credentials',
				self::CHECK_FAIL,
				$label,
				sprintf(
					/* translators: 1: Sandbox or Production, 2: error message */
					__( 'Could not connect to Blackstone %1$s: %2$s', 'blackstone-online-gateway' ),
					$environment,
					$this->describe_error( $response )
				)
			);
		}

		if ( ! $this->response_parser->is_success( $response ) ) {
			$reason = isset( $response['Msg'] ) ? implode( ' ', array_filter( (array) $response['Msg'], 'is_string' ) ) : '';

			return $this->check(
				'credentials',
				self::CHECK_FAIL,
				$label,
				sprintf(
					/* translators: 1: Sandbox or Production, 2: reason given by Blackstone */
					__( 'Blackstone %1$s rejected the API credentials: %2$s', 'blackstone-online-gateway' ),
					$environment,
					'' !== $reason ? $reason : __( 'no reason given.', 'blackstone-online-gateway' )
				)
			);
		}

		return $this->check(
			'credentials',
			self::CHECK_PASS,
			$label,
			sprintf(
				/* translators: %s: Sandbox or Production */
				__( 'Connected to Blackstone %s with the saved API credentials.', 'blackstone-online-gateway' ),
				$environment
			)
		);
	}

	/**
	 * The store address uses HTTPS. Google Pay's test mode also runs on a
	 * local site over HTTP, which browsers treat as secure.
	 *
	 * @param string $wallet Wallet identifier.
	 * @return array Check.
	 */
	private function check_https( string $wallet ): array {
		$label  = __( 'Secure connection (HTTPS)', 'blackstone-online-gateway' );
		$domain = Bmspay_Wallets::get_store_domain();

		if ( 'https' === strtolower( (string) wp_parse_url( home_url(), PHP_URL_SCHEME ) ) ) {
			return $this->check(
				'https',
				self::CHECK_PASS,
				$label,
				sprintf(
					/* translators: %s: store domain */
					__( '%s uses HTTPS.', 'blackstone-online-gateway' ),
					$domain
				)
			);
		}

		if ( Bmspay_Constants::WALLET_GOOGLE_PAY === $wallet && $this->gateway->is_test_environment() && self::is_local_host( $domain ) ) {
			return $this->check(
				'https',
				self::CHECK_PASS,
				$label,
				__( 'Local test site: Google Pay test mode also works over HTTP here.', 'blackstone-online-gateway' )
			);
		}

		return $this->check(
			'https',
			self::CHECK_FAIL,
			$label,
			sprintf(
				/* translators: %s: Google Pay or Apple Pay */
				__( 'The store address must start with https:// (Settings > General). %s only works on secure pages.', 'blackstone-online-gateway' ),
				Bmspay_Wallets::get_wallet_name( $wallet )
			)
		);
	}

	/**
	 * The Google merchant ID looks like one Google issues.
	 *
	 * @return array Check.
	 */
	private function check_google_pay_merchant_id(): array {
		$label       = __( 'Google merchant ID', 'blackstone-online-gateway' );
		$merchant_id = $this->gateway->get_google_pay_merchant_id();

		if ( ! preg_match( '/^[A-Za-z0-9]{8,40}$/', $merchant_id ) ) {
			return $this->check(
				'merchant_id',
				self::CHECK_FAIL,
				$label,
				__( 'The Google merchant ID is not valid. Use the one Blackstone gave you, or leave the field empty to use the default.', 'blackstone-online-gateway' )
			);
		}

		if ( Bmspay_Constants::GOOGLE_PAY_DEFAULT_MERCHANT_ID === $merchant_id ) {
			/* translators: %s: Google merchant ID */
			$message = sprintf( __( 'Using Blackstone\'s default Google merchant ID, %s.', 'blackstone-online-gateway' ), $merchant_id );
		} else {
			/* translators: %s: Google merchant ID */
			$message = sprintf( __( 'Using the Google merchant ID %s.', 'blackstone-online-gateway' ), $merchant_id );
		}

		return $this->check( 'merchant_id', self::CHECK_PASS, $label, $message );
	}

	/**
	 * What the Google Pay test cannot check: Blackstone has no API that says
	 * whether Google accepts this domain.
	 *
	 * @return array Check.
	 */
	private function google_pay_note(): array {
		if ( $this->gateway->is_test_environment() ) {
			$message = __( 'Sandbox: Google Pay runs in Google\'s test mode and nothing is charged. To finish, turn Google Pay on and place an order with it as a customer would.', 'blackstone-online-gateway' );
		} else {
			$message = __( 'Production: Blackstone has to register this domain with Google for the Google merchant ID. This test cannot check that; ask Blackstone to confirm it.', 'blackstone-online-gateway' );
		}

		return $this->check( 'note', self::CHECK_INFO, __( 'Next step', 'blackstone-online-gateway' ), $message );
	}

	/**
	 * Apple can read the domain verification file at the root of the domain.
	 *
	 * @return array Check.
	 */
	private function check_apple_pay_domain_file(): array {
		$label    = __( 'Apple Pay domain file', 'blackstone-online-gateway' );
		$url      = 'https://' . Bmspay_Wallets::get_store_domain() . Bmspay_Constants::APPLE_PAY_DOMAIN_ASSOCIATION_PATH;
		$expected = self::normalize_file( $this->gateway->get_apple_pay_domain_association() );
		$response = wp_remote_get(
			$url,
			array(
				'timeout'     => 15,
				'redirection' => 0,
			)
		);

		if ( is_wp_error( $response ) ) {
			return $this->check(
				'domain_file',
				self::CHECK_FAIL,
				$label,
				sprintf(
					/* translators: 1: URL, 2: error message */
					__( 'Could not open %1$s: %2$s', 'blackstone-online-gateway' ),
					$url,
					$response->get_error_message()
				)
			);
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = self::normalize_file( (string) wp_remote_retrieve_body( $response ) );

		if ( $code >= 300 && $code < 400 ) {
			return $this->check(
				'domain_file',
				self::CHECK_FAIL,
				$label,
				sprintf(
					/* translators: 1: URL, 2: redirect target */
					__( '%1$s redirects to %2$s. Apple needs the file at that exact address.', 'blackstone-online-gateway' ),
					$url,
					(string) wp_remote_retrieve_header( $response, 'location' )
				)
			);
		}

		if ( 200 !== $code || '' === $body ) {
			if ( '' === $expected ) {
				$message = sprintf(
					/* translators: %s: URL */
					__( 'No file at %s. Paste the file Blackstone sent you in the field above and save, or upload it to that address.', 'blackstone-online-gateway' ),
					$url
				);
			} elseif ( '' === (string) get_option( 'permalink_structure' ) ) {
				$message = sprintf(
					/* translators: %s: URL */
					__( 'No file at %s. With plain permalinks WordPress cannot serve it: choose another structure in Settings > Permalinks, or upload the file to that address.', 'blackstone-online-gateway' ),
					$url
				);
			} else {
				$message = sprintf(
					/* translators: 1: URL, 2: HTTP status code */
					__( '%1$s answered HTTP %2$d instead of the file.', 'blackstone-online-gateway' ),
					$url,
					$code
				);
			}

			return $this->check( 'domain_file', self::CHECK_FAIL, $label, $message );
		}

		if ( '' !== $expected && ! hash_equals( $expected, $body ) ) {
			return $this->check(
				'domain_file',
				self::CHECK_FAIL,
				$label,
				sprintf(
					/* translators: %s: URL */
					__( '%s serves a different file from the one pasted above. Remove the other file from the server or paste the right one.', 'blackstone-online-gateway' ),
					$url
				)
			);
		}

		return $this->check(
			'domain_file',
			self::CHECK_PASS,
			$label,
			sprintf(
				/* translators: %s: URL */
				__( 'Apple can read the file at %s.', 'blackstone-online-gateway' ),
				$url
			)
		);
	}

	/**
	 * Blackstone gets an Apple Pay merchant session for this domain, as it does
	 * when a customer opens the Apple Pay sheet.
	 *
	 * @param bool $credentials_ok Whether the Blackstone connection check passed.
	 * @return array Check.
	 */
	private function check_apple_pay_session( bool $credentials_ok ): array {
		$label  = __( 'Apple Pay session from Blackstone', 'blackstone-online-gateway' );
		$domain = Bmspay_Wallets::get_store_domain();

		if ( ! $credentials_ok ) {
			return $this->check(
				'apple_session',
				self::CHECK_FAIL,
				$label,
				__( 'Not checked: the Blackstone connection failed.', 'blackstone-online-gateway' )
			);
		}

		$validation_url = Bmspay_Constants::APPLE_PAY_VALIDATION_URLS[ $this->get_environment() ];
		$session        = $this->gateway->create_apple_pay_session( $validation_url, $domain );

		if ( is_array( $session ) && ! empty( $session['merchantSessionIdentifier'] ) ) {
			return $this->check(
				'apple_session',
				self::CHECK_PASS,
				$label,
				sprintf(
					/* translators: %s: store domain */
					__( 'Blackstone and Apple accepted %s.', 'blackstone-online-gateway' ),
					$domain
				)
			);
		}

		if ( ! is_wp_error( $session ) ) {
			return $this->check(
				'apple_session',
				self::CHECK_FAIL,
				$label,
				__( 'Blackstone did not return an Apple Pay session.', 'blackstone-online-gateway' )
			);
		}

		$data      = $session->get_error_data();
		$http_code = is_array( $data ) && isset( $data['http_code'] ) ? (int) $data['http_code'] : 0;

		if ( 403 === $http_code ) {
			$message = sprintf(
				/* translators: %s: store domain */
				__( '%s is not registered for Apple Pay on your Blackstone account. Ask Blackstone to add it.', 'blackstone-online-gateway' ),
				$domain
			);
		} elseif ( 500 === $http_code ) {
			$message = sprintf(
				/* translators: %s: store domain */
				__( 'Blackstone could not get an Apple Pay session for %s. Usually the domain is not registered with Blackstone or Apple yet.', 'blackstone-online-gateway' ),
				$domain
			);
		} else {
			$message = $session->get_error_message();
		}

		return $this->check( 'apple_session', self::CHECK_FAIL, $label, $message . $this->get_detail_suffix( $session ) );
	}

	/**
	 * Build a check.
	 *
	 * @param string $id      Check identifier.
	 * @param string $status  CHECK_PASS, CHECK_FAIL or CHECK_INFO.
	 * @param string $label   What was checked.
	 * @param string $message What was found.
	 * @return array
	 */
	private function check( string $id, string $status, string $label, string $message ): array {
		return array(
			'id'      => $id,
			'status'  => $status,
			'label'   => $label,
			'message' => $message,
		);
	}

	/**
	 * An API error with Blackstone's own explanation, when it sent one.
	 *
	 * @param WP_Error $error Error from Bmspay_Api_Client.
	 * @return string
	 */
	private function describe_error( WP_Error $error ): string {
		return $error->get_error_message() . $this->get_detail_suffix( $error );
	}

	/**
	 * " Blackstone says: …", or an empty string.
	 *
	 * @param WP_Error $error Error from Bmspay_Api_Client.
	 * @return string
	 */
	private function get_detail_suffix( WP_Error $error ): string {
		$data   = $error->get_error_data();
		$detail = is_array( $data ) && ! empty( $data['detail'] ) ? (string) $data['detail'] : '';

		if ( '' === $detail ) {
			return '';
		}

		return ' ' . sprintf(
			/* translators: %s: explanation from Blackstone */
			__( 'Blackstone says: %s', 'blackstone-online-gateway' ),
			$detail
		);
	}

	/**
	 * Write the result to the wallet log.
	 *
	 * @param string $wallet Wallet identifier.
	 * @param array  $result Test result.
	 * @return void
	 */
	private function log_result( string $wallet, array $result ): void {
		$lines = array();

		foreach ( $result['checks'] as $check ) {
			$lines[] = sprintf( '[%s] %s: %s', strtoupper( $check['status'] ), $check['label'], $check['message'] );
		}

		Bmspay_Wallets::log(
			$result['passed'] ? 'info' : 'warning',
			sprintf(
				'%1$s test %2$s for %3$s (%4$s), run by user #%5$d. %6$s',
				Bmspay_Wallets::get_wallet_name( $wallet ),
				$result['passed'] ? 'passed' : 'failed',
				$result['domain'],
				$result['environment'],
				get_current_user_id(),
				implode( ' ', $lines )
			)
		);
	}

	/**
	 * Gateway environment as a key: sandbox or production.
	 *
	 * @return string
	 */
	private function get_environment(): string {
		return $this->gateway->is_test_environment() ? 'sandbox' : 'production';
	}

	/**
	 * Gateway environment for messages.
	 *
	 * @return string
	 */
	private function get_environment_name(): string {
		return $this->gateway->is_test_environment()
			? __( 'Sandbox', 'blackstone-online-gateway' )
			: __( 'Production', 'blackstone-online-gateway' );
	}

	/**
	 * Domain file content without surrounding whitespace or Windows line endings.
	 *
	 * @param string $content File content.
	 * @return string
	 */
	public static function normalize_file( string $content ): string {
		return trim( str_replace( "\r\n", "\n", $content ) );
	}

	/**
	 * Whether a host is the local machine, where browsers allow payment APIs over HTTP.
	 *
	 * @param string $host Host name.
	 * @return bool
	 */
	private static function is_local_host( string $host ): bool {
		return in_array( $host, array( 'localhost', '127.0.0.1', '[::1]', '::1' ), true ) || str_ends_with( $host, '.localhost' );
	}
}
