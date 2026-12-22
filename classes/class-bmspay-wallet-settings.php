<?php
/**
 * Google Pay and Apple Pay settings screen
 *
 * Renders each wallet's part of the gateway settings: a section with the
 * wallet's icon and setup steps, its on/off switch, and a test button with
 * the last result. Runs the test from the settings page, and keeps a wallet
 * off until its test passed with the saved settings.
 *
 * @package Blackstone_Online_Gateway
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Bmspay_Wallet_Settings class.
 */
class Bmspay_Wallet_Settings {

	/**
	 * Nonce action for the test button.
	 */
	const TEST_NONCE_ACTION = 'bmspay_test_wallet';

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
		add_action( 'wp_ajax_bmspay_test_wallet', array( __CLASS__, 'ajax_test_wallet' ) );
	}

	/**
	 * Wallet logo bundled with WooCommerce, or an empty string on versions without it.
	 *
	 * @param string $wallet Wallet identifier.
	 * @return string
	 */
	public static function get_icon_url( string $wallet ): string {
		if ( ! function_exists( 'WC' ) ) {
			return '';
		}

		$path = 'assets/images/payment-methods/' . ( Bmspay_Constants::WALLET_APPLE_PAY === $wallet ? 'applepay.svg' : 'googlepay.svg' );

		return file_exists( WC()->plugin_path() . '/' . $path ) ? WC()->plugin_url() . '/' . $path : '';
	}

	/**
	 * Enqueue the settings page script and styles.
	 *
	 * @return void
	 */
	public function enqueue_assets(): void {
		$plugin_file = BMSPAY_PLUGIN_PATH . 'blackstone-online-gateway.php';

		wp_enqueue_style(
			'bmspay-admin-settings',
			plugins_url( 'assets/css/bmspay-admin-settings.css', $plugin_file ),
			array(),
			Bmspay_Constants::PLUGIN_VERSION
		);

		wp_enqueue_script(
			'bmspay-admin-wallets',
			plugins_url( 'assets/js/bmspay-admin-wallets.js', $plugin_file ),
			array( 'jquery' ),
			Bmspay_Constants::PLUGIN_VERSION,
			true
		);

		wp_localize_script(
			'bmspay-admin-wallets',
			'bmspay_wallet_settings',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( self::TEST_NONCE_ACTION ),
				'i18n'    => array(
					'failed' => __( 'The test could not run. Reload the page and try again.', 'blackstone-online-gateway' ),
				),
			)
		);
	}

	/**
	 * Section heading: the wallet's icon and name, what it does and the setup steps.
	 *
	 * Replaces WooCommerce's "title" field markup, so it closes and reopens the form table.
	 *
	 * @param string $field_key Field key, used as the heading id.
	 * @param array  $data      Field definition: title, description, steps, bmspay_wallet_section.
	 * @return string
	 */
	public function render_section( string $field_key, array $data ): string {
		$icon  = self::get_icon_url( (string) $data['bmspay_wallet_section'] );
		$steps = isset( $data['steps'] ) ? (array) $data['steps'] : array();

		ob_start();
		?>
		</table>
		<h3 class="wc-settings-sub-title bmspay-wallet-heading" id="<?php echo esc_attr( $field_key ); ?>">
			<span><?php echo esc_html( $data['title'] ); ?></span>
			<?php if ( '' !== $icon ) : ?>
				<img src="<?php echo esc_url( $icon ); ?>" alt="" class="bmspay-wallet-heading-icon" width="52" height="35" />
			<?php endif; ?>
		</h3>
		<?php if ( ! empty( $data['description'] ) ) : ?>
			<p><?php echo wp_kses_post( $data['description'] ); ?></p>
		<?php endif; ?>
		<?php if ( $steps ) : ?>
			<ol class="bmspay-wallet-steps">
				<?php foreach ( $steps as $step ) : ?>
					<li><span><?php echo wp_kses_post( $step ); ?></span></li>
				<?php endforeach; ?>
			</ol>
		<?php endif; ?>
		<table class="form-table">
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * The wallet's on/off switch. Locked until the wallet's test passed with the
	 * saved settings; a locked switch is not posted, so the wallet saves as off.
	 *
	 * @param string $key       Setting key.
	 * @param string $field_key Form field name.
	 * @param array  $data      Field definition: title, label, bmspay_wallet.
	 * @return string
	 */
	public function render_toggle( string $key, string $field_key, array $data ): string {
		$wallet   = (string) $data['bmspay_wallet'];
		$verified = $this->verifier->is_verified( $wallet );
		$checked  = $verified && 'yes' === $this->gateway->get_option( $key );
		$state_id = $field_key . '-state';

		ob_start();
		?>
		<tr valign="top">
			<th scope="row" class="titledesc">
				<label for="<?php echo esc_attr( $field_key ); ?>"><?php echo esc_html( $data['title'] ); ?></label>
			</th>
			<td class="forminp">
				<fieldset>
					<legend class="screen-reader-text"><span><?php echo esc_html( $data['title'] ); ?></span></legend>
					<label class="bmspay-switch" for="<?php echo esc_attr( $field_key ); ?>">
						<input
							type="checkbox"
							role="switch"
							class="bmspay-switch-input"
							name="<?php echo esc_attr( $field_key ); ?>"
							id="<?php echo esc_attr( $field_key ); ?>"
							value="1"
							data-bmspay-wallet="<?php echo esc_attr( $wallet ); ?>"
							aria-describedby="<?php echo esc_attr( $state_id ); ?>"
							<?php checked( $checked ); ?>
							<?php disabled( ! $verified ); ?>
						/>
						<span class="bmspay-switch-track" aria-hidden="true"></span>
						<span class="bmspay-switch-label"><?php echo esc_html( $data['label'] ); ?></span>
					</label>
					<p class="description bmspay-wallet-state" id="<?php echo esc_attr( $state_id ); ?>" data-bmspay-wallet-state="<?php echo esc_attr( $wallet ); ?>">
						<?php echo esc_html( $this->get_state_text( $wallet ) ); ?>
					</p>
				</fieldset>
			</td>
		</tr>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * The test button, what it checks and the last result.
	 *
	 * Rendered in place of a WooCommerce "title" field, so nothing is saved for it.
	 *
	 * @param array $data Field definition: title, description, bmspay_wallet_test.
	 * @return string
	 */
	public function render_test_row( array $data ): string {
		$wallet   = (string) $data['bmspay_wallet_test'];
		$logs_url = admin_url( 'admin.php?page=wc-status&tab=logs&source=' . Bmspay_Constants::WALLET_LOG_SOURCE );

		ob_start();
		?>
		<tr valign="top" class="bmspay-wallet-test-row">
			<th scope="row" class="titledesc"><?php echo esc_html( $data['title'] ); ?></th>
			<td class="forminp">
				<?php if ( ! empty( $data['description'] ) ) : ?>
					<p class="description"><?php echo esc_html( $data['description'] ); ?></p>
				<?php endif; ?>
				<p class="bmspay-wallet-test-actions">
					<button type="button" class="button bmspay-wallet-test" data-bmspay-wallet="<?php echo esc_attr( $wallet ); ?>">
						<?php
						echo esc_html(
							sprintf(
								/* translators: %s: Google Pay or Apple Pay */
								__( 'Test %s', 'blackstone-online-gateway' ),
								Bmspay_Wallets::get_wallet_name( $wallet )
							)
						);
						?>
					</button>
					<span class="spinner bmspay-wallet-spinner"></span>
				</p>
				<p class="description bmspay-wallet-test-unsaved" hidden>
					<?php esc_html_e( 'Save your changes first: the test uses the saved settings.', 'blackstone-online-gateway' ); ?>
				</p>
				<div class="bmspay-wallet-result" data-bmspay-wallet-result="<?php echo esc_attr( $wallet ); ?>" aria-live="polite">
					<?php echo $this->render_result( $wallet ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in render_result(). ?>
				</div>
				<p class="description">
					<a href="<?php echo esc_url( $logs_url ); ?>"><?php esc_html_e( 'View the wallet log', 'blackstone-online-gateway' ); ?></a>
				</p>
			</td>
		</tr>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * The wallet's last test result.
	 *
	 * @param string $wallet Wallet identifier.
	 * @return string Escaped HTML.
	 */
	public function render_result( string $wallet ): string {
		$result = $this->verifier->get_result( $wallet );

		if ( null === $result ) {
			return '<p class="description">' . esc_html__( 'Not tested yet.', 'blackstone-online-gateway' ) . '</p>';
		}

		$passed      = ! empty( $result['passed'] );
		$tested_at   = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $result['tested_at'] );
		$environment = 'sandbox' === ( $result['environment'] ?? '' )
			? __( 'Sandbox', 'blackstone-online-gateway' )
			: __( 'Production', 'blackstone-online-gateway' );
		$icons       = array(
			Bmspay_Wallet_Verifier::CHECK_PASS => array( 'dashicons-yes-alt', __( 'Passed', 'blackstone-online-gateway' ) ),
			Bmspay_Wallet_Verifier::CHECK_FAIL => array( 'dashicons-dismiss', __( 'Failed', 'blackstone-online-gateway' ) ),
			Bmspay_Wallet_Verifier::CHECK_INFO => array( 'dashicons-info-outline', __( 'Note', 'blackstone-online-gateway' ) ),
		);

		ob_start();
		?>
		<p class="bmspay-wallet-summary <?php echo $passed ? 'is-pass' : 'is-fail'; ?>">
			<strong><?php echo $passed ? esc_html__( 'Test passed', 'blackstone-online-gateway' ) : esc_html__( 'Test failed', 'blackstone-online-gateway' ); ?></strong>
			&middot; <?php echo esc_html( (string) $tested_at ); ?>
			&middot; <?php echo esc_html( (string) ( $result['domain'] ?? '' ) ); ?>
			&middot; <?php echo esc_html( $environment ); ?>
		</p>
		<ul class="bmspay-wallet-checks">
			<?php foreach ( (array) ( $result['checks'] ?? array() ) as $check ) : ?>
				<?php $icon = $icons[ $check['status'] ] ?? $icons[ Bmspay_Wallet_Verifier::CHECK_INFO ]; ?>
				<li class="is-<?php echo esc_attr( $check['status'] ); ?>">
					<span class="dashicons <?php echo esc_attr( $icon[0] ); ?>" aria-hidden="true"></span>
					<span>
						<span class="screen-reader-text"><?php echo esc_html( $icon[1] ); ?>:</span>
						<strong><?php echo esc_html( $check['label'] ); ?>.</strong>
						<?php echo esc_html( $check['message'] ); ?>
					</span>
				</li>
			<?php endforeach; ?>
		</ul>
		<?php if ( Bmspay_Wallet_Verifier::STATUS_CHANGED === $this->verifier->get_status( $wallet ) ) : ?>
			<p class="bmspay-wallet-stale"><?php esc_html_e( 'The settings changed after this test. Run it again.', 'blackstone-online-gateway' ); ?></p>
		<?php endif; ?>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * One line under the switch saying whether customers see the wallet and why not.
	 *
	 * @param string $wallet Wallet identifier.
	 * @return string
	 */
	public function get_state_text( string $wallet ): string {
		$name = Bmspay_Wallets::get_wallet_name( $wallet );

		switch ( $this->verifier->get_status( $wallet ) ) {
			case Bmspay_Wallet_Verifier::STATUS_PASSED:
				if ( 'yes' !== $this->gateway->get_option( $wallet . '_enabled' ) ) {
					return __( 'Off. The test passed: you can turn it on.', 'blackstone-online-gateway' );
				}
				if ( 'yes' !== $this->gateway->get_option( 'enabled' ) ) {
					return __( 'On, but customers do not see it because the Blackstone payment method is disabled.', 'blackstone-online-gateway' );
				}
				/* translators: %s: Google Pay or Apple Pay */
				return sprintf( __( 'On: customers see the %s button at checkout.', 'blackstone-online-gateway' ), $name );

			case Bmspay_Wallet_Verifier::STATUS_CHANGED:
				return __( 'Off: the store address, environment, merchant account or these settings changed since the last test. Run the test again.', 'blackstone-online-gateway' );

			case Bmspay_Wallet_Verifier::STATUS_FAILED:
				return __( 'Off: the last test failed. Fix what it reports and run it again.', 'blackstone-online-gateway' );

			default:
				return __( 'Off: run the test below to unlock this switch.', 'blackstone-online-gateway' );
		}
	}

	/**
	 * After the settings are saved: keep off any wallet without a passing test
	 * for the saved settings, and log wallets turned on or off.
	 *
	 * @param array $previous Settings before the save.
	 * @return void
	 */
	public function after_save( array $previous ): void {
		foreach ( Bmspay_Constants::WALLETS as $wallet ) {
			$key  = $wallet . '_enabled';
			$name = Bmspay_Wallets::get_wallet_name( $wallet );
			$was  = isset( $previous[ $key ] ) && 'yes' === $previous[ $key ];
			$now  = 'yes' === $this->gateway->get_option( $key );

			if ( $now && ! $this->verifier->is_verified( $wallet ) ) {
				$this->gateway->update_option( $key, 'no' );

				if ( class_exists( 'WC_Admin_Settings' ) ) {
					WC_Admin_Settings::add_error(
						sprintf(
							/* translators: %s: Google Pay or Apple Pay */
							__( '%s is off: it has no passing test for these settings. Run its test, then turn it on.', 'blackstone-online-gateway' ),
							$name
						)
					);
				}
				Bmspay_Wallets::log(
					'warning',
					sprintf(
						'%1$s %2$s on save by user #%3$d: no passing test for the saved settings.',
						$name,
						$was ? 'turned off' : 'kept off',
						get_current_user_id()
					)
				);
				continue;
			}

			if ( $was !== $now ) {
				Bmspay_Wallets::log(
					'info',
					sprintf( '%1$s turned %2$s by user #%3$d.', $name, $now ? 'on' : 'off', get_current_user_id() )
				);
			}
		}
	}

	/**
	 * AJAX: run a wallet's test with the saved settings.
	 *
	 * @return void
	 */
	public static function ajax_test_wallet(): void {
		if ( ! check_ajax_referer( self::TEST_NONCE_ACTION, 'nonce', false ) || ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to run this test.', 'blackstone-online-gateway' ) ), 403 );
		}

		$wallet = isset( $_POST['wallet'] ) ? sanitize_key( wp_unslash( $_POST['wallet'] ) ) : '';
		if ( ! in_array( $wallet, Bmspay_Constants::WALLETS, true ) ) {
			wp_send_json_error( array( 'message' => __( 'Unknown wallet.', 'blackstone-online-gateway' ) ), 400 );
		}

		$gateway  = bmspay_get_gateway();
		$settings = $gateway->get_wallet_settings();
		$verifier = $gateway->get_wallet_verifier();
		$result   = $verifier->run( $wallet );

		if ( ! $result['passed'] && 'yes' === $gateway->get_option( $wallet . '_enabled' ) ) {
			Bmspay_Wallets::log(
				'warning',
				sprintf( '%s is turned on but customers no longer see it: its test failed.', Bmspay_Wallets::get_wallet_name( $wallet ) )
			);
		}

		$unlocked = $verifier->is_verified( $wallet );

		wp_send_json_success(
			array(
				'passed'   => (bool) $result['passed'],
				'unlocked' => $unlocked,
				// Same rule as render_toggle(): a switch saved as on shows on again once its test passes.
				'checked'  => $unlocked && 'yes' === $gateway->get_option( $wallet . '_enabled' ),
				'state'    => $settings->get_state_text( $wallet ),
				'result'   => $settings->render_result( $wallet ),
			)
		);
	}
}
