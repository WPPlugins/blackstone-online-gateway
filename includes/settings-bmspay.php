<?php
/**
 * Blackstone Payment Gateway Settings
 *
 * @package Blackstone_Online_Gateway
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

return apply_filters(
	'bmspay_form_fields',
	array(
		// ============================================
		// SECTION: BASIC SETTINGS
		// ============================================
		'enabled' => array(
			'title'   => __( 'Enable / Disable', 'blackstone-online-gateway' ),
			'type'    => 'checkbox',
			'label'   => __( 'Enable Blackstone payment gateway', 'blackstone-online-gateway' ),
			'default' => 'no',
		),
		'title' => array(
			'title'       => __( 'Title', 'blackstone-online-gateway' ),
			'type'        => 'text',
			'description' => __( 'Payment method title shown to customers at checkout.', 'blackstone-online-gateway' ),
			'default'     => __( 'Credit Card', 'blackstone-online-gateway' ),
			'desc_tip'    => true,
		),
		'description' => array(
			'title'       => __( 'Description', 'blackstone-online-gateway' ),
			'type'        => 'textarea',
			'description' => __( 'Instructions displayed to customers during checkout.', 'blackstone-online-gateway' ),
			'default'     => __( 'Pay securely with your credit or debit card.', 'blackstone-online-gateway' ),
			'desc_tip'    => true,
		),

		// ============================================
		// SECTION: API CREDENTIALS
		// ============================================
		'api_credentials' => array(
			'title'       => __( 'API Credentials', 'blackstone-online-gateway' ),
			'type'        => 'title',
			'description' => __( 'Enter the API credentials provided by Blackstone when you opened your merchant account.', 'blackstone-online-gateway' ),
		),
		'api_username' => array(
			'title'       => __( 'API Username', 'blackstone-online-gateway' ),
			'type'        => 'text',
			'description' => __( 'Your Blackstone API username. Find it in your merchant dashboard under Settings > API Access.', 'blackstone-online-gateway' ),
			'desc_tip'    => true,
			'placeholder' => __( 'e.g., your_username', 'blackstone-online-gateway' ),
		),
		'api_password' => array(
			'title'       => __( 'API Password', 'blackstone-online-gateway' ),
			'type'        => 'password',
			'description' => __( 'Your Blackstone API password. Keep this confidential.', 'blackstone-online-gateway' ),
			'desc_tip'    => true,
		),
		'api_mid' => array(
			'title'       => __( 'Merchant ID (MID)', 'blackstone-online-gateway' ),
			'type'        => 'text',
			'description' => __( 'Your unique Merchant ID assigned by Blackstone. Required for processing transactions.', 'blackstone-online-gateway' ),
			'desc_tip'    => true,
			'placeholder' => __( 'e.g., 76074', 'blackstone-online-gateway' ),
		),
		'api_cid' => array(
			'title'       => __( 'Client ID (CID)', 'blackstone-online-gateway' ),
			'type'        => 'text',
			'description' => __( 'Your Client ID for API authentication.', 'blackstone-online-gateway' ),
			'desc_tip'    => true,
			'placeholder' => __( 'e.g., 260', 'blackstone-online-gateway' ),
		),
		'app_type' => array(
			'title'       => __( 'App Type', 'blackstone-online-gateway' ),
			'type'        => 'text',
			'description' => __( 'Application type identifier provided by Blackstone.', 'blackstone-online-gateway' ),
			'desc_tip'    => true,
			'placeholder' => __( 'e.g., 1', 'blackstone-online-gateway' ),
		),
		'app_key' => array(
			'title'       => __( 'App Key', 'blackstone-online-gateway' ),
			'type'        => 'password',
			'description' => __( 'Your application key for secure API communication. Find it in your Blackstone merchant dashboard.', 'blackstone-online-gateway' ),
			'desc_tip'    => true,
		),

		// ============================================
		// SECTION: ENVIRONMENT
		// ============================================
		'environment_settings' => array(
			'title'       => __( 'Environment', 'blackstone-online-gateway' ),
			'type'        => 'title',
			'description' => __( 'Select whether to process real transactions or use the sandbox for testing.', 'blackstone-online-gateway' ),
		),
		'environment' => array(
			'title'       => __( 'Gateway Environment', 'blackstone-online-gateway' ),
			'type'        => 'select',
			'description' => __( 'Production processes real payments. Sandbox is for testing only - no real charges will be made.', 'blackstone-online-gateway' ),
			'default'     => 'no',
			'desc_tip'    => true,
			'options'     => array(
				'no'  => __( 'Production (Live Transactions)', 'blackstone-online-gateway' ),
				'yes' => __( 'Sandbox (Test Transactions)', 'blackstone-online-gateway' ),
			),
		),

		// ============================================
		// SECTION: 3D SECURE
		// ============================================
		'threed_secure_settings' => array(
			'title'       => __( '3D Secure', 'blackstone-online-gateway' ),
			'type'        => 'title',
			'description' => __( '3D Secure adds an extra verification step during payment for enhanced security and fraud prevention.', 'blackstone-online-gateway' ),
		),
		'environment_3ds' => array(
			'title'   => __( 'Enable 3D Secure', 'blackstone-online-gateway' ),
			'type'    => 'checkbox',
			'label'   => __( 'Require 3D Secure authentication', 'blackstone-online-gateway' ),
			'description' => __( '3D Secure uses the same environment as the gateway (Production or Sandbox). Enable this option to require 3D Secure authentication for all transactions.', 'blackstone-online-gateway' ) . '<br/><br/>' .
				__( '⚠️ Two requirements:', 'blackstone-online-gateway' ) . '<br/>' .
				'1. ' . __( 'This setting must be enabled (checkbox)', 'blackstone-online-gateway' ) . '<br/>' .
				'2. ' . __( '3D Secure must be activated in your Blackstone merchant dashboard', 'blackstone-online-gateway' ) . '<br/><br/>' .
				__( 'Note: The 3D Secure environment automatically matches your Gateway Environment setting (Production or Sandbox).', 'blackstone-online-gateway' ),
			'default' => 'no',
			'desc_tip' => true,
		),
		'force_3ds_sandbox' => array(
			'title'       => __( 'Force 3DS (Sandbox only)', 'blackstone-online-gateway' ),
			'type'        => 'checkbox',
			'label'       => __( 'Force 3D Secure even if the merchant account does not have it enabled in Blackstone', 'blackstone-online-gateway' ),
			'description' => __( 'Only active when Gateway Environment is set to Sandbox. Use this to test 3DS flows when your merchant account does not have 3DS enabled in the Blackstone dashboard.', 'blackstone-online-gateway' ),
			'default'     => 'no',
			'desc_tip'    => true,
		),
		// Not saved: shows whether 3D Secure applies right now (BMSPay_Blackstone_Payment::render_3ds_status()).
		'threed_secure_status' => array(
			'title'             => __( '3D Secure status', 'blackstone-online-gateway' ),
			'type'              => 'title',
			'bmspay_3ds_status' => true,
		),

		// ============================================
		// SECTION: GOOGLE PAY
		// Rendered by Bmspay_Wallet_Settings. The switch stays locked until the
		// wallet's test passes with the saved settings.
		// ============================================
		'google_pay_section' => array(
			'title'                 => __( 'Google Pay', 'blackstone-online-gateway' ),
			'type'                  => 'title',
			'bmspay_wallet_section' => Bmspay_Constants::WALLET_GOOGLE_PAY,
			'description'           => __( 'A Google Pay button above the card form, in the classic checkout and the Checkout block. Fees, order notes and refunds work as for a card.', 'blackstone-online-gateway' ),
			'steps'                 => array(
				sprintf(
					/* translators: %s: store domain */
					__( 'Ask Blackstone to enable Google Pay for your merchant account and to register this domain, %s, with Google. For production, Blackstone also needs screenshots of your checkout.', 'blackstone-online-gateway' ),
					'<code>' . esc_html( Bmspay_Wallets::get_store_domain() ) . '</code>'
				),
				__( 'Keep the Google merchant ID below unless Blackstone gives you another one, and save.', 'blackstone-online-gateway' ),
				__( 'Click "Test Google Pay". The switch unlocks when the test passes.', 'blackstone-online-gateway' ),
				__( 'Turn Google Pay on and save.', 'blackstone-online-gateway' ),
				__( 'In Sandbox, place an order with Google Pay as a customer would. Google shows test cards and nothing is charged.', 'blackstone-online-gateway' ),
			),
		),
		'google_pay_enabled' => array(
			'title'         => __( 'Google Pay', 'blackstone-online-gateway' ),
			'type'          => 'bmspay_wallet_toggle',
			'bmspay_wallet' => Bmspay_Constants::WALLET_GOOGLE_PAY,
			'label'         => __( 'Enable Google Pay', 'blackstone-online-gateway' ),
			'default'       => 'no',
		),
		'google_pay_merchant_id' => array(
			'title'       => __( 'Google Merchant ID', 'blackstone-online-gateway' ),
			'type'        => 'text',
			'description' => __( 'The Google Pay merchant ID provided by Blackstone. Leave the default unless Blackstone gives you a different one.', 'blackstone-online-gateway' ),
			'default'     => Bmspay_Constants::GOOGLE_PAY_DEFAULT_MERCHANT_ID,
			'desc_tip'    => true,
		),
		'google_pay_test' => array(
			'title'              => __( 'Test', 'blackstone-online-gateway' ),
			'type'               => 'title',
			'bmspay_wallet_test' => Bmspay_Constants::WALLET_GOOGLE_PAY,
			'description'        => __( 'Checks the Blackstone connection, HTTPS and the Google merchant ID, with the saved settings.', 'blackstone-online-gateway' ),
		),

		// ============================================
		// SECTION: APPLE PAY
		// ============================================
		'apple_pay_section' => array(
			'title'                 => __( 'Apple Pay', 'blackstone-online-gateway' ),
			'type'                  => 'title',
			'bmspay_wallet_section' => Bmspay_Constants::WALLET_APPLE_PAY,
			'description'           => __( 'An Apple Pay button above the card form, in Safari and on Apple devices, in the classic checkout and the Checkout block. Fees, order notes and refunds work as for a card.', 'blackstone-online-gateway' ),
			'steps'                 => array(
				sprintf(
					/* translators: %s: store domain */
					__( 'Ask Blackstone to enable Apple Pay for your merchant account and to register this domain, %s. Each domain and subdomain is registered separately (example.com and www.example.com are two).', 'blackstone-online-gateway' ),
					'<code>' . esc_html( Bmspay_Wallets::get_store_domain() ) . '</code>'
				),
				__( 'Paste the domain verification file Blackstone sends you below, and save.', 'blackstone-online-gateway' ),
				__( 'Click "Test Apple Pay". The switch unlocks when the test passes.', 'blackstone-online-gateway' ),
				__( 'Turn Apple Pay on and save.', 'blackstone-online-gateway' ),
				__( 'In Sandbox, place an order with Apple Pay from Safari on an iPhone or a Mac signed in with an Apple Sandbox Tester account that has test cards in Wallet. A regular Apple account does not work in Sandbox.', 'blackstone-online-gateway' ),
			),
		),
		'apple_pay_enabled' => array(
			'title'         => __( 'Apple Pay', 'blackstone-online-gateway' ),
			'type'          => 'bmspay_wallet_toggle',
			'bmspay_wallet' => Bmspay_Constants::WALLET_APPLE_PAY,
			'label'         => __( 'Enable Apple Pay', 'blackstone-online-gateway' ),
			'default'       => 'no',
		),
		'apple_pay_domain_association' => array(
			'title'       => __( 'Apple Pay Domain Verification File', 'blackstone-online-gateway' ),
			'type'        => 'textarea',
			'description' => sprintf(
				/* translators: %s: URL where the verification file is served */
				__( 'Paste the content of the verification file Blackstone sent you for this domain. The plugin serves it at %s. This needs pretty permalinks; with plain permalinks, upload the file to that address instead.', 'blackstone-online-gateway' ),
				'<code>' . esc_html( 'https://' . Bmspay_Wallets::get_store_domain() . Bmspay_Constants::APPLE_PAY_DOMAIN_ASSOCIATION_PATH ) . '</code>'
			),
			'default'     => '',
			'css'         => 'min-height:80px;font-family:monospace;',
		),
		'apple_pay_test' => array(
			'title'              => __( 'Test', 'blackstone-online-gateway' ),
			'type'               => 'title',
			'bmspay_wallet_test' => Bmspay_Constants::WALLET_APPLE_PAY,
			'description'        => __( 'Checks the Blackstone connection, HTTPS, the domain file, and that Blackstone gets an Apple Pay session for this domain, with the saved settings.', 'blackstone-online-gateway' ),
		),

		// ============================================
		// SECTION: PRICING LABELS
		// ============================================
		'pricing_labels' => array(
			'title'       => __( 'Fee Labels', 'blackstone-online-gateway' ),
			'type'        => 'title',
			'description' => __( 'Customize how additional payment fees appear to customers at checkout.', 'blackstone-online-gateway' ),
		),
		'label_surcharge' => array(
			'title'       => __( 'Surcharge Label', 'blackstone-online-gateway' ),
			'type'        => 'text',
			'description' => __( 'Label for the extra fee added when customers pay with credit card (e.g., "Card Processing Fee").', 'blackstone-online-gateway' ),
			'default'     => __( 'Card Processing Fee', 'blackstone-online-gateway' ),
			'desc_tip'    => true,
		),
		'label_card_difference' => array(
			'title'       => __( 'Cash Discount Label', 'blackstone-online-gateway' ),
			'type'        => 'text',
			'description' => __( 'Label for the price difference when paying by card (higher) vs cash (lower).', 'blackstone-online-gateway' ),
			'default'     => __( 'Card Price Difference', 'blackstone-online-gateway' ),
			'desc_tip'    => true,
		),

		// ============================================
		// SECTION: DEBUGGING
		// ============================================
		'debug_settings' => array(
			'title'       => __( 'Debugging', 'blackstone-online-gateway' ),
			'type'        => 'title',
			'description' => __( 'Debug logging records detailed information about API requests and responses. Enable this when troubleshooting payment issues.', 'blackstone-online-gateway' ),
		),
		'debug' => array(
			'title'   => __( 'Debug Log', 'blackstone-online-gateway' ),
			'type'    => 'checkbox',
			'label'   => __( 'Enable debug logging', 'blackstone-online-gateway' ),
			'description' => __( 'Log API requests/responses and gateway events. View in WooCommerce > Status > Logs:', 'blackstone-online-gateway' ) . '<br/>' .
				'• <code>bmspay-*.log</code> - ' . __( 'General API requests and responses', 'blackstone-online-gateway' ) . '<br/>' .
				'• <code>bmspay-gateway-*.log</code> - ' . __( 'Gateway operations (3DS, checkout flow)', 'blackstone-online-gateway' ) . '<br/>' .
				'• <code>bmspay-XX-sale-*.log</code> - ' . __( 'Per-order logs (XX = order ID)', 'blackstone-online-gateway' ),
			'default' => 'no',
		),
	)
);
