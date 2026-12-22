<?php
/**
 * Blackstone Constants
 *
 * Defines constants and static configuration for Blackstone API integration.
 *
 * @package Blackstone_Online_Gateway
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Bmspay_Constants class.
 *
 * 
 */
class Bmspay_Constants {

	/**
	 * Plugin version.
	 *
	 * @var string
	 */
	const PLUGIN_VERSION = '5.0.0';

	/**
	 * API source identifier.
	 *
	 * @var string
	 */
	const SOURCE = 'BPaydPlugin';

	/**
	 * API URL in Sandbox mode: the same as production. Blackstone tests on the
	 * production API with `IsTest` set, which moves no money; `testing/api` is
	 * not a sandbox. Kept for code that reads this constant.
	 *
	 * @var string
	 */
	const ENV_SANDBOX_URL = 'https://services.bmspay.com/api/';

	/**
	 * 3D Secure client SDK (3DS Integrator).
	 *
	 * @var string
	 */
	const THREEDS_SDK_URL = 'https://cdn.3dsintegrator.com/threeds.2.2.20231219.min.js';

	/**
	 * Subresource Integrity hashes of the files loaded from public CDNs, by URL.
	 * Printed by bmspay_add_subresource_integrity(). The 3DS SDK is not listed:
	 * its CDN sends no CORS header, and browsers refuse SRI without one.
	 *
	 * @var array
	 */
	const SRI_HASHES = array(
		'https://cdn.jsdelivr.net/npm/sweetalert2@11.26.24/dist/sweetalert2.min.js'  => 'sha384-Nkb7LRzblHpSjchPwLtsgr8Ehgu63kNqniAR4kZn9VgYMnlAIYqUPYpXiZgzAKeu',
		'https://cdn.jsdelivr.net/npm/sweetalert2@11.26.24/dist/sweetalert2.min.css' => 'sha384-OxWqvePLOm0AAoo759Ls7uD8ysM4N0fSXEE+QUY3pkVXBtkv6jkKNsPMC0KFMxWe',
	);

	/**
	 * Blackstone API URL, for both modes. Sandbox mode sends `IsTest: True`.
	 *
	 * @var string
	 */
	const ENV_PRODUCTION_URL = 'https://services.bmspay.com/api/';

	/**
	 * API endpoint mapping.
	 *
	 * @var array
	 */
	const API_ENDPOINTS = array(
		'BusinessSettings'         => 'BusinessSettings',
		'Auth/TokenThreeDS'        => 'Auth/TokenThreeDS',
		'Sale'                     => 'Transactions/Sale',
		'SaleToken'                => 'Transactions/SaleWithToken',
		'SaleGooglePay'            => 'Transactions/SaleWithGooglePay',
		'SaleApplePay'             => 'Transactions/SaleWithApplePay',
		'ValidateApplePayMerchant' => 'Transactions/ValidateApplePayMerchant',
		'DoRefund'                 => 'Transactions/DoRefund',
	);

	/**
	 * Endpoints sent once and never retried.
	 *
	 * Calls that move money: a retry after a timeout or a 5xx could charge or
	 * refund the customer twice. Apple Pay merchant validation: Apple closes
	 * the payment sheet if the session does not arrive within 30 seconds.
	 *
	 * @var array
	 */
	const NON_RETRYABLE_ENDPOINTS = array(
		'Transactions/Sale',
		'Transactions/SaleWithToken',
		'Transactions/SaleWithGooglePay',
		'Transactions/SaleWithApplePay',
		'Transactions/DoRefund',
		'Transactions/ValidateApplePayMerchant',
	);

	/**
	 * Digital wallet identifiers, as posted by the checkout.
	 *
	 * @var string
	 */
	const WALLET_GOOGLE_PAY = 'google_pay';
	const WALLET_APPLE_PAY  = 'apple_pay';
	const WALLETS           = array( self::WALLET_GOOGLE_PAY, self::WALLET_APPLE_PAY );

	/**
	 * Log source for everything about Google Pay and Apple Pay.
	 *
	 * @var string
	 */
	const WALLET_LOG_SOURCE = 'bmspay-wallets';

	/**
	 * Google Pay client library.
	 *
	 * @var string
	 */
	const GOOGLE_PAY_SDK_URL = 'https://pay.google.com/gp/p/js/pay.js';

	/**
	 * Google Pay gateway name registered for Blackstone with Google.
	 *
	 * @var string
	 */
	const GOOGLE_PAY_GATEWAY = 'blackstone';

	/**
	 * Default Google merchant ID: Blackstone's Google Pay merchant, used by
	 * every store; the store itself is identified by its MID (gatewayMerchantId).
	 *
	 * @var string
	 */
	const GOOGLE_PAY_DEFAULT_MERCHANT_ID = 'BCR2DN4TX7GZ5KT7';

	/**
	 * Google merchant ID that Blackstone's documentation listed by mistake.
	 * Settings that still hold it are moved to the default.
	 *
	 * @var string
	 */
	const GOOGLE_PAY_LEGACY_MERCHANT_ID = '8138048649892127088';

	/**
	 * Card networks and authentication methods accepted through Google Pay.
	 *
	 * @var array
	 */
	const GOOGLE_PAY_CARD_NETWORKS = array( 'VISA', 'MASTERCARD' );
	const GOOGLE_PAY_AUTH_METHODS  = array( 'PAN_ONLY', 'CRYPTOGRAM_3DS' );

	/**
	 * Apple Pay JS SDK: renders the Apple Pay button and lets non-Safari
	 * browsers complete the payment on an iPhone.
	 *
	 * @var string
	 */
	const APPLE_PAY_SDK_URL = 'https://applepay.cdn-apple.com/jsapi/1.latest/apple-pay-sdk.js';

	/**
	 * Card networks and capabilities requested from Apple Pay.
	 *
	 * @var array
	 */
	const APPLE_PAY_NETWORKS     = array( 'visa', 'masterCard', 'amex', 'discover' );
	const APPLE_PAY_CAPABILITIES = array( 'supports3DS' );

	/**
	 * Apple Pay merchant validation URLs must point to one of these hosts.
	 *
	 * @var array
	 */
	const APPLE_PAY_GATEWAY_HOSTS = array(
		'apple-pay-gateway.apple.com',
		'cn-apple-pay-gateway.apple.com',
		'apple-pay-gateway-cert.apple.com',
		'cn-apple-pay-gateway-cert.apple.com',
	);

	/**
	 * Path where Apple fetches the domain verification file.
	 *
	 * @var string
	 */
	const APPLE_PAY_DOMAIN_ASSOCIATION_PATH = '/.well-known/apple-developer-merchantid-domain-association';

	/**
	 * Apple's merchant validation URLs, used by the settings test to ask
	 * Blackstone for a session the same way the checkout does.
	 *
	 * @var array
	 */
	const APPLE_PAY_VALIDATION_URLS = array(
		'production' => 'https://apple-pay-gateway.apple.com/paymentservices/startSession',
		'sandbox'    => 'https://apple-pay-gateway-cert.apple.com/paymentservices/startSession',
	);

	/**
	 * Timeout for Apple Pay merchant validation, in seconds. Apple waits
	 * 30 seconds for the session before it closes the payment sheet.
	 *
	 * @var int
	 */
	const APPLE_PAY_VALIDATION_TIMEOUT = 20;

	/**
	 * Largest wallet token accepted from the browser, in bytes (base64).
	 *
	 * @var int
	 */
	const WALLET_TOKEN_MAX_LENGTH = 32768;

	/**
	 * API content types.
	 *
	 * @var array
	 */
	const API_CONTENT_TYPES = array(
		'json' => 'application/json',
	);

	/**
	 * Response code descriptions, as published in the Blackstone API reference:
	 * https://documentation.bmspay.com/core-apis/api-reference/#response-codes
	 *
	 * Used as a fallback when the API response carries no Msg of its own.
	 *
	 * @var array
	 */
	const RESPONSE_CODES = array(
		'1'   => 'Invalid Credentials',
		'2'   => 'Invalid Host Credentials',
		'3'   => 'Transaction Error',
		'4'   => 'Impossible to do Settlement',
		'5'   => 'Trying to send an unauthorized reference number',
		'6'   => 'Impossible to do Refund',
		'7'   => 'Impossible to do Void',
		'8'   => 'Impossible to create user',
		'9'   => 'Impossible to do transaction: Credit Limit exceeded',
		'10'  => 'Impossible to do transaction: Credit Limits for merchant not found',
		'11'  => 'This Merchant Number is not authorized to do this operation',
		'12'  => 'Impossible to add value for this merchant on the automatic settlement',
		'13'  => 'Empty Request',
		'14'  => 'Impossible to process check, look at the response messages for more details',
		'15'  => 'Impossible to process check, Incorrect data passed',
		'16'  => 'To void a transaction call the method VoidCheckTransaction',
		'17'  => 'To process a transaction call the method ProcessCheck',
		'18'  => 'Impossible to do transaction, look at the error message for more details',
		'19'  => 'Incorrect data type: field CheckAmount',
		'20'  => 'Impossible to do void, transaction not funded on the system',
		'21'  => 'Impossible to process check, check processed before',
		'22'  => 'Impossible to do void, void processed before',
		'23'  => 'Impossible to do void, transaction not found',
		'24'  => 'Impossible to do settlement, this merchant is not authorized to execute this operation',
		'25'  => 'Impossible to generate token',
		'26'  => 'Impossible to do pre authorization',
		'28'  => 'This application type is not authorized to execute this task',
		'29'  => 'UserTransactionNumber not found',
		'30'  => 'UserTransactionNumber null or empty',
		'31'  => 'ServiceTransactionNumber not found',
		'50'  => 'Preauthorization record not found',
		'51'  => 'Preauthorization was not set as closable',
		'52'  => 'Referenced Preauthorization record was declined',
		'53'  => 'Referenced Preauthorization record was completed before',
		'54'  => 'Signature Data is null or empty',
		'57'  => 'Cannot update time: Merchant is not enrolled in Automatic Batch Close',
		'200' => 'Operation completed successfully',
		'300' => 'System Error',
		'501' => 'Incorrect transaction type',
		'502' => 'Bad request',
		'506' => 'Invalid parameter',
	);

	/**
	 * Response codes that indicate success.
	 *
	 * @var array
	 */
	const RESPONSE_CODES_SUCCESS = array(
		'200',
		'SUCCESS',
	);

	/**
	 * Transaction type mapping.
	 *
	 * @var array
	 */
	const TRANSACTION_TYPES = array(
		'sale'            => 1,
		'sale_with_token' => 2,
	);

	/**
	 * Point of sale code for card sales without 3D Secure (unchanged from
	 * earlier versions).
	 *
	 * @var string
	 */
	const POS_CODE = 'Moto';

	/**
	 * Point of sale code for card sales with a 3D Secure result. Without it
	 * Blackstone processes the sale as MOTO and the authentication does not
	 * count as a secure e-commerce sale. Wallet sales need no code.
	 *
	 * @var string
	 */
	const POS_CODE_ECOMMERCE = 'ECommerce';

	/**
	 * Calls that move money. In both modes they go to the same API, so each one
	 * must say which mode it is in (`IsTest`), or it is not sent.
	 *
	 * @var array
	 */
	const MONEY_ENDPOINTS = array(
		'Transactions/Sale',
		'Transactions/SaleWithToken',
		'Transactions/SaleWithGooglePay',
		'Transactions/SaleWithApplePay',
		'Transactions/DoRefund',
	);

	/**
	 * Timeout for reading a 3DS result from the 3DS provider, in seconds.
	 *
	 * @var int
	 */
	const THREE_DS_RESULT_TIMEOUT = 20;

	/**
	 * Countries and territories with US ZIP codes, as WooCommerce lists them.
	 *
	 * @var array
	 */
	const US_ZIP_COUNTRIES = array( 'US', 'PR', 'VI', 'GU', 'AS', 'MP', 'UM' );

	/**
	 * 3DS API endpoints.
	 *
	 * @var array
	 */
	const THREE_DS_ENDPOINTS = array(
		'sandbox'    => 'https://api-sandbox.3dsintegrator.com/v2.2',
		'production' => 'https://api.3dsintegrator.com/v2.2',
	);

	/**
	 * 3DS status messages.
	 *
	 * @var array
	 */
	const THREE_DS_STATUS_MESSAGES = array(
		'Y' => 'Authentication successful',
		'A' => 'Authentication attempted but not frictionless',
		'N' => 'Authentication failed',
		'C' => 'Challenge required; additional authentication needed',
		'R' => 'Authentication / Account verification rejected',
		'U' => 'Technical or system error',
		'I' => 'Technical or system error',
	);

	/**
	 * 3DS statuses that indicate success.
	 *
	 * @var array
	 */
	const THREE_DS_STATUS_SUCCESS = array( 'Y', 'A' );

	/**
	 * 3DS statuses that indicate failure.
	 *
	 * @var array
	 */
	const THREE_DS_STATUS_FAILURE = array( 'N', 'C', 'R', 'U', 'I' );

	/**
	 * Default test mode setting.
	 *
	 * @var string
	 */
	const DEFAULT_TEST_MODE = 'no';

	/**
	 * Default 3DS test mode setting.
	 *
	 * @var string
	 */
	const DEFAULT_3DS_TEST_MODE = 'no';

	/**
	 * Default surcharge label.
	 *
	 * @var string
	 */
	const DEFAULT_SURCHARGE_LABEL = 'Surcharge';

	/**
	 * Default card difference label.
	 *
	 * @var string
	 */
	const DEFAULT_CARD_DIFFERENCE_LABEL = 'Dual pricing';

	/**
	 * API timeout in seconds.
	 *
	 * @var int
	 */
	const API_TIMEOUT = 90;

	/**
	 * Short API timeout in seconds.
	 *
	 * @var int
	 */
	const API_TIMEOUT_SHORT = 45;

	/**
	 * Timeout for read-only calls made while a page loads (BusinessSettings,
	 * Auth/TokenThreeDS), in seconds. A hung API must not hold every checkout
	 * page for the full API timeout.
	 *
	 * @var int
	 */
	const API_TIMEOUT_PAGE = 10;

	/**
	 * Sensitive fields that should be masked in logs.
	 *
	 * @var array
	 */
	const SENSITIVE_FIELDS = array(
		'CardNumber',
		'CVN',
		'ExpDate',
		'Password',
		'AppKey',
		'Token',
		'SecureData',
		'ApiKey',
	);

	/**
	 * Check if response code indicates success.
	 *
	 * 
	 * @param string $code Response code.
	 * @return bool
	 */
	public static function is_success_code( $code ) {
		return in_array( $code, self::RESPONSE_CODES_SUCCESS, true );
	}

	/**
	 * Check if 3DS status indicates success.
	 *
	 * 
	 * @param string $status 3DS status.
	 * @return bool
	 */
	public static function is_3ds_success( $status ) {
		return in_array( $status, self::THREE_DS_STATUS_SUCCESS, true );
	}

	/**
	 * Check if 3DS status indicates failure.
	 *
	 * 
	 * @param string $status 3DS status.
	 * @return bool
	 */
	public static function is_3ds_failure( $status ) {
		return in_array( $status, self::THREE_DS_STATUS_FAILURE, true );
	}
}
