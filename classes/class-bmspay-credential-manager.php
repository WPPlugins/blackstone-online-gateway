<?php
/**
 * Blackstone Credential Manager
 *
 * Handles credential retrieval and management for Blackstone API.
 *
 * @package Blackstone_Online_Gateway
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Bmspay_Credential_Manager class.
 *
 * 
 */
class Bmspay_Credential_Manager {

	/**
	 * Gateway instance.
	 *
	 * @var BMSPay_Blackstone_Payment
	 */
	private BMSPay_Blackstone_Payment $gateway;

	/**
	 * Test mode flag.
	 *
	 * @var bool
	 */
	private bool $is_test_mode = false;

	/**
	 * Constructor.
	 *
	 * 
	 * @param BMSPay_Blackstone_Payment $gateway Gateway instance.
	 */
	public function __construct( BMSPay_Blackstone_Payment $gateway ) {
		$this->gateway      = $gateway;
		$this->is_test_mode = $gateway->get_environment() === 'yes';
	}

	/**
	 * Get API credentials for sale transactions.
	 *
	 * 
	 * @return array
	 */
	public function get_credentials(): array {
		$remote_ip = $this->get_remote_ip();

		$creds = array(
			'mid'      => $this->gateway->get_api_mid(),
			'UserName' => $this->gateway->get_api_username(),
			'Password' => $this->gateway->get_api_password(),
			'AppType'  => $this->gateway->get_app_type(),
			'AppKey'   => $this->gateway->get_app_key(),
			'cid'      => $this->gateway->get_api_cid(),
		);

		$creds['IpAddress'] = $remote_ip;
		$creds['Source']    = Bmspay_Constants::SOURCE;
		$creds['UserTest']  = $this->is_test_mode ? 'True' : 'False';

		return $creds;
	}

	/**
	 * Get remote IP address, as sent to Blackstone.
	 *
	 * @return string
	 */
	public function get_remote_ip(): string {
		$ip = self::get_client_ip();

		return '' !== $ip ? $ip : '0.0.0.0';
	}

	/**
	 * The visitor's IP address: sent to Blackstone and used for rate limits.
	 *
	 * REMOTE_ADDR, which the visitor cannot forge. Behind a reverse proxy or a
	 * CDN it is the proxy's address, so every visitor shares one rate limit;
	 * such sites can return the client address with the `bmspay_client_ip`
	 * filter, read from a header their own proxy sets (never from a header
	 * the visitor can send).
	 *
	 * @return string A valid IP address, or an empty string.
	 */
	public static function get_client_ip(): string {
		$remote_addr = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';

		/**
		 * Filters the visitor IP address used by the Blackstone gateway.
		 *
		 * @param string $ip REMOTE_ADDR.
		 */
		$ip = (string) apply_filters( 'bmspay_client_ip', $remote_addr );

		return filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '';
	}

	/**
	 * Check if running in test mode.
	 *
	 * 
	 * @return bool
	 */
	public function is_test_mode(): bool {
		return $this->is_test_mode;
	}
}
