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
	const PLUGIN_VERSION = '4.9.0';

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
		'BusinessSettings'    => 'BusinessSettings',
		'Auth/TokenThreeDS'  => 'Auth/TokenThreeDS',
		'Sale'               => 'Transactions/Sale',
		'SaleToken'         => 'Transactions/SaleWithToken',
		'DoRefund'          => 'Transactions/DoRefund',
	);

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
	 * count as a secure e-commerce sale.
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
		'Transactions/DoRefund',
	);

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
	 * Sensitive fields that should be masked in logs.
	 *
	 * @var array
	 */
	const SENSITIVE_FIELDS = array(
		'CardNumber',
		'CVN',
		'Password',
		'AppKey',
		'Token',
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
