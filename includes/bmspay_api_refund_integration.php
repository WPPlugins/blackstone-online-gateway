<?php
if (!defined('ABSPATH')) {
    exit;
}

class BMSPAY_API_Refund_Integration
{
    const AJAX_ACTION      = 'bmspay_process_api_refund';
    const FULL_REFUND_ACTION = 'bmspay_process_full_refund';
    const NONCE_ACTION = 'api-refund-nonce';

    const LEGACY_SERVICE_REFERENCE_META = '_bmspay_service_reference_number';
    const LEGACY_USER_TRANSACTION_META = '_bmspay_transaction_number';

    const SALE_SERVICE_REFERENCE_META = '_bmspay_sale_service_reference_number';
    const SALE_USER_TRANSACTION_META = '_bmspay_sale_user_transaction_number';
    const SALE_ORIGINAL_AMOUNT_META = '_bmspay_original_amount';

    const REFUND_SERVICE_REFERENCE_META = '_bmspay_refund_service_reference_number';
    const REFUND_USER_TRANSACTION_META = '_bmspay_refund_user_transaction_number';

    /**
     * Refund approved by Blackstone and not recorded in WooCommerce yet. Set right
     * after the approval and removed once recorded; while it is there, the plugin
     * sends no other refund for the order.
     */
    const UNRECORDED_REFUND_META = '_bmspay_unrecorded_refund';
    const ALLOW_REFUND_ACTION    = 'bmspay_allow_refund_again';

    /**
     * Per-order refund lock (Bmspay_Lock). It outlives the refund call, which is
     * sent once and can take up to the API timeout.
     */
    const REFUND_LOCK_PREFIX = '_bmspay_refund_lock_';
    const REFUND_LOCK_TTL    = Bmspay_Constants::API_TIMEOUT + 60;

    private ?Bmspay_Api_Client $api_client = null;
    private ?Bmspay_Request_Builder $request_builder = null;
    private ?Bmspay_Response_Parser $response_parser = null;

    public function __construct()
    {
        add_action('admin_print_footer_scripts', [$this, 'add_api_refund_button']);
        add_action('wp_ajax_' . self::AJAX_ACTION, [$this, 'bmspay_process_api_refund']);
        add_action('wp_ajax_' . self::FULL_REFUND_ACTION, [$this, 'bmspay_process_full_refund']);
        add_action('woocommerce_order_refunded', [$this, 'clear_cache_on_refund'], 10, 2);
        add_filter('woocommerce_order_actions', [$this, 'add_allow_refund_action']);
        add_action('woocommerce_order_action_' . self::ALLOW_REFUND_ACTION, [$this, 'allow_refund_again']);

        $this->init_api_clients();
    }

    private function init_api_clients()
    {
        $gateway = $this->get_gateway();

        if ($gateway) {
            $this->request_builder = new Bmspay_Request_Builder($gateway);
            $this->response_parser = new Bmspay_Response_Parser();
            $this->api_client = new Bmspay_Api_Client($gateway);
        } else {
            if ( function_exists( 'wc_get_logger' ) ) {
                $logger = wc_get_logger();
                $logger->error( 'BMSPAY: Failed to initialize API clients - gateway not available', array( 'source' => 'bmspay-refund' ) );
            }
        }
    }

    private function get_gateway()
    {
        if (!class_exists('WC_Payment_Gateways')) {
            return null;
        }

        $payment_gateways = WC_Payment_Gateways::instance()->payment_gateways();

        return isset($payment_gateways['bmspay_blackstone_payment'])
            ? $payment_gateways['bmspay_blackstone_payment']
            : null;
    }

    public function clear_cache_on_refund($order_id, $refund_id)
    {
        $this->clear_order_cache($order_id);

        if (!empty($refund_id)) {
            $this->clear_order_cache($refund_id);
        }
    }

    public function add_api_refund_button()
    {
        $order_id = $this->detect_order_id_from_request();

        if ( ! $order_id ) {
            return;
        }

        $order = wc_get_order( $order_id );

        if ( ! $order || ! is_a( $order, 'WC_Order' ) ) {
            return;
        }

        if ( ! current_user_can( 'edit_shop_order', $order->get_id() ) ) {
            return;
        }

        if ( ! $this->should_show_api_refund_button( $order ) ) {
            return;
        }

        $button_text = esc_html__( 'Blackstone Refund', 'blackstone-online-gateway' );

		wp_enqueue_style( 'sweetalert2', 'https://cdn.jsdelivr.net/npm/sweetalert2@11.26.24/dist/sweetalert2.min.css', array(), '11.26.24' );

		wp_enqueue_script( 'sweetalert2', 'https://cdn.jsdelivr.net/npm/sweetalert2@11.26.24/dist/sweetalert2.min.js', array( 'jquery' ), '11.26.24', true );

		wp_enqueue_script( 'bmspay-admin-refund', esc_url( plugins_url( '../assets/js/bmspay-admin-refund.js', __FILE__ ) ), array( 'jquery', 'sweetalert2' ), Bmspay_Constants::PLUGIN_VERSION, true );

        wp_localize_script('bmspay-admin-refund', 'bmspay_refund_params', [
            'ajaxurl'           => admin_url('admin-ajax.php'),
            'action'            => self::AJAX_ACTION,
            'fullRefundAction'  => self::FULL_REFUND_ACTION,
            'security'          => wp_create_nonce(self::NONCE_ACTION),
            'order_id'          => $order->get_id(),
            'remainingBalance'  => number_format((float) $this->get_remaining_balance($order), 2, '.', ''),
            'buttonText'        => $button_text,
            'fullRefundText'    => esc_html__( 'Blackstone Full Refund', 'blackstone-online-gateway' ),
            'i18n'              => [
                'error'          => __( 'Error', 'blackstone-online-gateway' ),
                'success'        => __( 'Success', 'blackstone-online-gateway' ),
                'notice'         => __( 'Notice', 'blackstone-online-gateway' ),
                'done'           => __( 'Done', 'blackstone-online-gateway' ),
                'loading'        => __( 'Loading', 'blackstone-online-gateway' ),
                'pleaseWait'     => __( 'Please wait…', 'blackstone-online-gateway' ),
                'cancel'         => __( 'Cancel', 'blackstone-online-gateway' ),
                'confirmTitle'   => __( 'Are you sure?', 'blackstone-online-gateway' ),
                /* translators: %s: refund amount */
                'confirmText'    => __( 'Refund %s through Blackstone?', 'blackstone-online-gateway' ),
                'confirmButton'  => __( 'Yes, refund', 'blackstone-online-gateway' ),
                'fullTitle'      => __( 'Refund the full balance?', 'blackstone-online-gateway' ),
                'fullText'       => __( 'The remaining balance will be refunded through Blackstone. This cannot be undone.', 'blackstone-online-gateway' ),
                'fullButton'     => __( 'Yes, refund all', 'blackstone-online-gateway' ),
                'failed'         => __( 'The refund could not be processed.', 'blackstone-online-gateway' ),
                'refunded'       => __( 'Refund processed.', 'blackstone-online-gateway' ),
                'nothingLeft'    => __( 'There is no balance left to refund.', 'blackstone-online-gateway' ),
                'amountRequired' => __( 'The refund amount must be greater than 0.', 'blackstone-online-gateway' ),
                'selectLine'     => __( 'Select at least one order line to refund.', 'blackstone-online-gateway' ),
            ],
        ]);
    }

    /**
     * Detect the order ID from the current admin request.
     *
     * Storage-agnostic: works under Legacy posts, HPOS+sync and HPOS-only.
     * Under HPOS without sync, the legacy ?post=X URL becomes a post of type
     * 'shop_order_placehold' (a stub), so the historical
     * `get_post_type() === 'shop_order'` check returned false and the refund
     * button was never enqueued. We accept the placeholder type and also fall
     * back to wc_get_order(), which is storage-agnostic.
     *
     * @return int Order ID, or 0 if the request is not an order edit screen.
     */
    private function detect_order_id_from_request(): int
    {
        // HPOS admin URL: ?page=wc-orders&id=X (with or without &action=edit)
        if ( isset( $_GET['page'], $_GET['id'] ) && sanitize_text_field( wp_unslash( $_GET['page'] ) ) === 'wc-orders' ) {
            $candidate = absint( wp_unslash( $_GET['id'] ) );
            if ( $candidate > 0 && wc_get_order( $candidate ) instanceof WC_Order ) {
                return $candidate;
            }
        }

        // Legacy URL: ?post=X (typically &action=edit). Still emitted by some
        // links and bookmarks even when HPOS is the active store.
        if ( isset( $_GET['post'] ) ) {
            $candidate = absint( wp_unslash( $_GET['post'] ) );
            if ( $candidate > 0 ) {
                $post_type = get_post_type( $candidate );
                if ( in_array( $post_type, array( 'shop_order', 'shop_order_placehold' ), true ) ) {
                    return $candidate;
                }
                // Last-resort safety net: trust wc_get_order regardless of
                // wp_posts state. Covers HPOS-only setups and edge cases where
                // the legacy post row is missing or out of sync.
                if ( wc_get_order( $candidate ) instanceof WC_Order ) {
                    return $candidate;
                }
            }
        }

        return 0;
    }

    private function should_show_api_refund_button($order)
    {
        if (!$order || !is_a($order, 'WC_Order')) {
            return false;
        }

        if ($order->get_payment_method() !== 'bmspay_blackstone_payment') {
            return false;
        }

        if ($this->get_remaining_balance($order) <= 0) {
            return false;
        }

        return true;
    }

    public function bmspay_process_api_refund()
    {
        check_ajax_referer(self::NONCE_ACTION, 'security');

        if (!current_user_can('edit_shop_orders')) {
            wp_send_json_error(['message' => $this->translate_message(
                'No tiene permisos para procesar reembolsos.',
                'You are not allowed to process refunds.'
            )]);
            return;
        }

        $order_id = isset($_POST['order_id']) ? absint(wp_unslash($_POST['order_id'])) : 0;
        $order = wc_get_order($order_id);

        if (!$order || !is_a($order, 'WC_Order')) {
            wp_send_json_error(['message' => $this->translate_message('Pedido no encontrado.', 'Order not found.')]);
            return;
        }

        if ($order->get_payment_method() !== 'bmspay_blackstone_payment') {
            wp_send_json_error(['message' => $this->translate_message(
                'Este pedido no fue procesado con Blackstone.',
                'This order was not processed with Blackstone.'
            )]);
            return;
        }

        $lock_key = self::REFUND_LOCK_PREFIX . $order_id;

        if (!Bmspay_Lock::acquire($lock_key, self::REFUND_LOCK_TTL)) {
            wp_send_json_error(['message' => $this->translate_message(
                'Ya se está procesando un reembolso para este pedido. Por favor espere.',
                'A refund is already being processed for this order. Please wait.'
            )]);
            return;
        }

        try {
            // Read under the lock: a refund that just finished changed the refundable balance.
            $order       = wc_get_order($order_id);
            $refund_data = $this->parse_refund_request($_POST, $order);

            if (is_wp_error($refund_data)) {
                $api_result = ['success' => false, 'message' => $refund_data->get_error_message()];
            } else {
                $sale_references = $this->get_sale_references($order);

                $api_result = is_wp_error($sale_references)
                    ? ['success' => false, 'message' => $sale_references->get_error_message()]
                    : $this->process_in_blackstone_api($order, $refund_data, $sale_references);
            }
        } finally {
            Bmspay_Lock::release($lock_key);
        }

        if ($api_result['success']) {
            wp_send_json_success(['message' => esc_html( $api_result['message'] )]);
        }

        wp_send_json_error(['message' => esc_html( $api_result['message'] )]);
    }

    private function process_in_blackstone_api($order, $refund_data, $sale_references)
    {
        try {
            return $this->process_refund_request($order, $refund_data, $sale_references);
        } catch (Exception $e) {
            return ['success' => false, 'message' => esc_html( $e->getMessage() )];
        }
    }

    private function parse_refund_request($post_data, $order)
    {
        $refund_amount = isset($post_data['refund_amount']) ? (float) wp_unslash($post_data['refund_amount']) : 0;
        $refund_amount = number_format( $refund_amount, 2, '.', '' );

        if ($refund_amount <= 0) {
            return new WP_Error(
                'invalid_refund_amount',
                $this->translate_message(
                    'El monto del reembolso debe ser mayor a 0.',
                    'The refund amount must be greater than 0.'
                )
            );
        }

        $remaining_balance = (float) wc_format_decimal($this->get_remaining_balance($order));

        if ($refund_amount - $remaining_balance > 0.005) {
            return new WP_Error(
                'refund_amount_exceeds_balance',
                $this->translate_message(
                    'El monto del reembolso excede el saldo reembolsable restante.',
                    'The refund amount exceeds the remaining refundable balance.'
                )
            );
        }

        $line_items_raw = [];

        if (!empty($post_data['line_items'])) {
            $line_items_raw = json_decode(wp_unslash($post_data['line_items']), true);
        }

        if (!is_array($line_items_raw) || empty($line_items_raw)) {
            return new WP_Error(
                'missing_refund_lines',
                $this->translate_message(
                    'Seleccione al menos una línea válida del pedido para reembolsar.',
                    'Select at least one valid order line to refund.'
                )
            );
        }

        $parsed_items = [];
        $calculated_total = 0.0;

        foreach ($line_items_raw as $raw_item) {
            $parsed_item = $this->parse_refund_line_item($order, $raw_item);

            if (is_wp_error($parsed_item)) {
                return $parsed_item;
            }

            if (empty($parsed_item)) {
                continue;
            }

            $parsed_items[$parsed_item['id']] = $parsed_item['payload'];
            $calculated_total += (float) $parsed_item['amount'];
        }

        if (empty($parsed_items)) {
            return new WP_Error(
                'missing_refund_lines',
                $this->translate_message(
                    'Seleccione al menos una línea válida del pedido para reembolsar.',
                    'Select at least one valid order line to refund.'
                )
            );
        }

        if (abs($calculated_total - $refund_amount) > 0.01) {
            return new WP_Error(
                'refund_amount_mismatch',
                $this->translate_message(
                    'El monto total de las líneas seleccionadas no coincide con el monto del reembolso.',
                    'The total of the selected lines does not match the refund amount.'
                )
            );
        }

        return [
            'amount' => wc_format_decimal($refund_amount),
            'reason' => isset($post_data['refund_reason']) ? sanitize_text_field(wp_unslash($post_data['refund_reason'])) : '',
            'restock_items' => !empty($post_data['restock_items']) && (int) $post_data['restock_items'] === 1,
            'items' => $parsed_items,
        ];
    }

    private function parse_refund_line_item($order, $raw_item)
    {
        if (!is_array($raw_item)) {
            return new WP_Error(
                'invalid_refund_line',
                $this->translate_message(
                    'Se recibió una línea de reembolso inválida.',
                    'An invalid refund line was received.'
                )
            );
        }

        $item_id = isset($raw_item['id']) ? absint($raw_item['id']) : 0;
        $order_item = $item_id ? $order->get_item($item_id, false) : false;

        if (!$item_id || !$order_item) {
            return new WP_Error(
                'invalid_refund_line',
                $this->translate_message(
                    'Se recibió una línea de reembolso inválida.',
                    'An invalid refund line was received.'
                )
            );
        }

        $qty = isset($raw_item['qty']) ? wc_stock_amount(wp_unslash($raw_item['qty'])) : 0;
        $refund_total = isset($raw_item['total']) ? (float) wc_format_decimal(wp_unslash($raw_item['total'])) : 0.0;
        $tax_data = isset($raw_item['tax']) && is_array($raw_item['tax']) ? $raw_item['tax'] : [];
        $refund_tax = [];
        $tax_total = 0.0;
        $item_total = (float) $order_item->get_total();
        $item_id = $order_item->get_id();
        $already_refunded = (float) $order->get_total_refunded_for_item($item_id);
        $remaining_total = max(0.0, $item_total - $already_refunded);

        foreach ($tax_data as $tax_id => $tax_amount) {
            $formatted_tax = (float) wc_format_decimal(wp_unslash($tax_amount));

            if ($formatted_tax <= 0) {
                continue;
            }

            $normalized_tax_key = is_numeric($tax_id) ? absint($tax_id) : sanitize_key((string) $tax_id);
            $refund_tax[$normalized_tax_key] = wc_format_decimal($formatted_tax);
            $tax_total += $formatted_tax;
        }

        if ($qty < 0 || $refund_total < 0 || $tax_total < 0) {
            return new WP_Error(
                'invalid_refund_line',
                $this->translate_message(
                    'Los valores del reembolso no pueden ser negativos.',
                    'Refund values cannot be negative.'
                )
            );
        }

        if ($refund_total - $remaining_total > 0.01) {
            return new WP_Error(
                'invalid_refund_total',
                $this->translate_message(
                    'El total seleccionado excede el total reembolsable restante de una de las líneas.',
                    'The selected total exceeds the remaining refundable total for one of the lines.'
                )
            );
        }

        $order_item_type = $order_item->get_type();
        $payload = [];

        if ($order_item_type === 'line_item' && $qty > 0) {
            $qty_purchased        = (int) $order_item->get_quantity();
            $qty_already_refunded = absint( $order->get_qty_refunded_for_item( $item_id ) );
            $qty_remaining        = max( 0, $qty_purchased - $qty_already_refunded );

            if ($qty > $qty_remaining) {
                return new WP_Error(
                    'invalid_refund_quantity',
                    $this->translate_message(
                        'La cantidad seleccionada excede la cantidad reembolsable de uno de los artículos.',
                        'The selected quantity exceeds the refundable quantity for one of the items.'
                    )
                );
            }

            $payload['qty'] = $qty;
        }

        if ($refund_total > 0) {
            $payload['refund_total'] = wc_format_decimal($refund_total);
        }

        if (!empty($refund_tax)) {
            $payload['refund_tax'] = $refund_tax;
        }

        if (empty($payload) || (!isset($payload['qty']) && !isset($payload['refund_total']) && !isset($payload['refund_tax']))) {
            return [];
        }

        return [
            'id' => $item_id,
            'payload' => $payload,
            'amount' => $refund_total + $tax_total,
        ];
    }

    private function get_sale_references($order)
    {
        $sale_service_reference = (string) $order->get_meta(self::SALE_SERVICE_REFERENCE_META, true);
        $sale_user_transaction = (string) $order->get_meta(self::SALE_USER_TRANSACTION_META, true);
        $sale_original_amount = (float) $order->get_meta(self::SALE_ORIGINAL_AMOUNT_META, true);

        if ($sale_service_reference !== '') {
            return [
                'service_reference' => $sale_service_reference,
                'user_transaction' => $sale_user_transaction,
                'original_amount' => $sale_original_amount,
                'bootstrapped' => false,
            ];
        }

        $legacy_service_reference = (string) $order->get_meta(self::LEGACY_SERVICE_REFERENCE_META, true);
        $legacy_user_transaction = (string) $order->get_meta(self::LEGACY_USER_TRANSACTION_META, true);

        if ($legacy_service_reference !== '' && !$this->order_has_refunds($order)) {
            $order->update_meta_data(self::SALE_SERVICE_REFERENCE_META, $legacy_service_reference);

            if ($legacy_user_transaction !== '') {
                $order->update_meta_data(self::SALE_USER_TRANSACTION_META, $legacy_user_transaction);
            }

            $order->save();

            return [
                'service_reference' => $legacy_service_reference,
                'user_transaction' => $legacy_user_transaction,
                'original_amount' => $sale_original_amount,
                'bootstrapped' => true,
            ];
        }

        return new WP_Error(
            'missing_sale_reference',
            $this->translate_message(
                'No se pudo procesar el reembolso porque falta la referencia original de venta de Blackstone o ya no es confiable. Revise el pedido manualmente.',
                'The refund could not be processed because the original Blackstone sale reference is missing or no longer reliable. Review the order manually.'
            )
        );
    }

    public function get_remaining_balance($order)
    {
        if (is_numeric($order)) {
            $order = wc_get_order($order);
        }

        if (!$order || !is_a($order, 'WC_Order')) {
            return 0;
        }

        $refunded  = (float) $order->get_total_refunded();
        $remaining = (float) $order->get_total() - $refunded;

        // Everything is already refunded in WooCommerce, including refunds added by hand.
        if ($remaining <= 0) {
            return 0;
        }

        $charged = (float) $order->get_meta(self::SALE_ORIGINAL_AMOUNT_META, true);

        if ($charged <= 0) {
            return $remaining;
        }

        // WooCommerce refuses a refund above the order total, so only offer more than
        // that when the total can be corrected first (reconcile_charged_total()).
        return null !== $this->get_charged_breakdown($order)
            ? max(0, $charged - $refunded)
            : max(0, min($remaining, $charged - $refunded));
    }

    /**
     * Fees actually charged on an order whose total does not match the charge.
     *
     * Versions up to 4.9.0 showed the fees on the item subtotal and charged them on
     * the whole order, so the order total kept the lower (or higher) amount. The
     * charge is explained when those percents on the order amount add up to it.
     *
     * @param WC_Order $order Order.
     * @return array|null Charge breakdown, or null when the total is right or the difference has another cause.
     */
    private function get_charged_breakdown(WC_Order $order): ?array
    {
        $charged = (float) $order->get_meta(self::SALE_ORIGINAL_AMOUNT_META, true);
        $total   = (float) $order->get_total();

        if ($charged <= 0 || abs($charged - $total) < 0.005) {
            return null;
        }

        $base = $total
            - (float) $order->get_meta('_bmspay_surcharge_amount', true)
            - (float) $order->get_meta('_bmspay_card_difference_amount', true);

        // Without percents on the order, those versions charged the merchant's current ones.
        $percents  = bmspay_get_charge_overrides_from_order_meta($order->get_id()) ?: bmspay_get_gateway()->get_cached_surcharge_data();
        $breakdown = bmspay_calculate_charge_breakdown($base, $percents);
        $rounding  = bmspay_round_amount($charged - $breakdown['total']);

        // Each fee may differ by one cent: those versions rounded half up.
        if (abs($rounding) > 0.02 || $breakdown['surcharge_amount'] + $breakdown['card_difference_amount'] <= 0) {
            return null;
        }

        $fee              = $breakdown['surcharge_amount'] > $breakdown['card_difference_amount'] ? 'surcharge_amount' : 'card_difference_amount';
        $breakdown[$fee]  = bmspay_round_amount($breakdown[$fee] + $rounding);
        $breakdown['total'] = $charged;

        return $breakdown;
    }

    /**
     * Set the total and fees of an order to what Blackstone charged, so the whole
     * charge can be refunded and recorded.
     *
     * @param WC_Order $order Order.
     * @return void
     */
    private function reconcile_charged_total(WC_Order $order): void
    {
        $breakdown = $this->get_charged_breakdown($order);

        if (null === $breakdown) {
            return;
        }

        $previous = (float) $order->get_total();

        Bmspay_Checkout_Display::write_charge_meta($order, $breakdown);
        $order->set_total($breakdown['total']);
        $order->save();

        $order->add_order_note(sprintf(
            /* translators: 1: previous order total, 2: amount charged by Blackstone */
            __('Blackstone: order total corrected from %1$s to %2$s, the amount charged to the card. An earlier plugin version calculated the card fee on a different amount than the one shown.', 'blackstone-online-gateway'),
            bmspay_format_decimal_amount($previous),
            bmspay_format_decimal_amount($breakdown['total'])
        ));
    }

    /**
     * Why no refund can be sent for an order with an approved refund still unrecorded.
     *
     * @param array $pending Value of UNRECORDED_REFUND_META.
     * @return string
     */
    private function get_unrecorded_refund_message(array $pending): string
    {
        return sprintf(
            /* translators: 1: refund amount, 2: Blackstone refund reference */
            __('Blackstone already refunded %1$s to the customer (Refund Ref: %2$s), but WooCommerce did not record it. Do not refund it again. If the order does not show this refund, add it with "Refund manually" for the same amount. Then choose "Allow Blackstone refunds again" in Order actions if you need another refund.', 'blackstone-online-gateway'),
            bmspay_format_decimal_amount($pending['amount'] ?? 0),
            !empty($pending['reference']) ? $pending['reference'] : 'N/A'
        );
    }

    /**
     * Order action: allow refunds after the store recorded an approved one by hand.
     *
     * @param array $actions Order actions.
     * @return array
     */
    public function add_allow_refund_action($actions)
    {
        global $theorder;

        if ($theorder instanceof WC_Order && '' !== $theorder->get_meta(self::UNRECORDED_REFUND_META, true)) {
            $actions[self::ALLOW_REFUND_ACTION] = __('Allow Blackstone refunds again', 'blackstone-online-gateway');
        }

        return $actions;
    }

    /**
     * Run the "Allow Blackstone refunds again" order action.
     *
     * @param WC_Order $order Order.
     * @return void
     */
    public function allow_refund_again($order): void
    {
        if (!$order instanceof WC_Order || !current_user_can('edit_shop_order', $order->get_id())) {
            return;
        }

        $pending = $order->get_meta(self::UNRECORDED_REFUND_META, true);
        $order->delete_meta_data(self::UNRECORDED_REFUND_META);
        $order->save();

        $order->add_order_note(sprintf(
            /* translators: 1: Blackstone refund reference, 2: user ID */
            __('Blackstone refunds allowed again after checking refund %1$s (user #%2$d).', 'blackstone-online-gateway'),
            is_array($pending) && !empty($pending['reference']) ? $pending['reference'] : 'N/A',
            get_current_user_id()
        ));
    }

    public function process_refund_request($order, $refund_data, $sale_references)
    {
        if (is_numeric($order)) {
            $order = wc_get_order($order);
        }

        if (!$order || !is_a($order, 'WC_Order')) {
            return ['success' => false, 'message' => $this->translate_message('Pedido inválido.', 'Invalid order.')];
        }

        if (!isset($this->api_client) || !isset($this->request_builder) || !isset($this->response_parser)) {
            return ['success' => false, 'message' => $this->translate_message(
                'No se pudo procesar el reembolso. Por favor contacte al administrador.',
                'Unable to process the refund. Please contact the administrator.'
            )];
        }

        $pending = $order->get_meta(self::UNRECORDED_REFUND_META, true);

        if (is_array($pending)) {
            return ['success' => false, 'message' => $this->get_unrecorded_refund_message($pending)];
        }

        $this->reconcile_charged_total($order);

        // wc_create_refund() makes this same check, but only after the money went back.
        if ($refund_data['amount'] > $order->get_remaining_refund_amount()) {
            return ['success' => false, 'message' => sprintf(
                /* translators: 1: requested refund amount, 2: amount WooCommerce can still record */
                __('Nothing was refunded: WooCommerce cannot record a refund of %1$s because only %2$s is left on this order.', 'blackstone-online-gateway'),
                bmspay_format_decimal_amount($refund_data['amount']),
                bmspay_format_decimal_amount($order->get_remaining_refund_amount())
            )];
        }

        $payload = $this->request_builder->build_refund_payload(
            $refund_data['amount'],
            $sale_references['service_reference'],
            $order
        );

        $response = $this->api_client->process_refund($payload);

        if (is_wp_error($response)) {
            return $this->handle_refund_request_error($order, $response, $payload, $refund_data['amount']);
        }

        $refund_service_reference = isset($response['ServiceReferenceNumber']) ? sanitize_text_field($response['ServiceReferenceNumber']) : '';
        $refund_user_transaction = isset($payload['UserTransactionNumber']) ? sanitize_text_field($payload['UserTransactionNumber']) : '';

        if (!$this->response_parser->is_refund_success($response)) {
            $message = $this->get_message_error($response);
            $message .= $sale_references['service_reference'] !== ''
                ? ' ' . sprintf(
                    $this->translate_message('Sale Ref: %s.', 'Sale Ref: %s.'),
                    $sale_references['service_reference']
                )
                : '';

            return [
                'success' => false,
                'message' => $message,
            ];
        }

        // Saved before anything else can fail: the customer already has the money.
        $pending = [
            'reference'        => $refund_service_reference,
            'user_transaction' => $refund_user_transaction,
            'amount'           => $refund_data['amount'],
            'time'             => time(),
        ];
        $order->update_meta_data(self::UNRECORDED_REFUND_META, $pending);
        $order->save();

        $previous_refunds = wc_get_orders(['type' => 'shop_order_refund', 'parent' => $order->get_id(), 'limit' => -1, 'return' => 'ids']);

        try {
            $refund = wc_create_refund([
                'amount' => $refund_data['amount'],
                'reason' => $refund_data['reason'] !== ''
                    ? $refund_data['reason']
                    : $this->translate_message('Reembolso procesado vía API.', 'Refund processed via API.'),
                'order_id' => $order->get_id(),
                'refund_payment' => false,
                'restock_items' => $refund_data['restock_items'],
                'line_items' => $refund_data['items'],
            ]);
        } catch (Throwable $e) {
            // wc_create_refund() deletes its half-made refund after an exception, but not
            // after a PHP error raised by another plugin's hook: do the same here.
            clean_post_cache($order->get_id());
            foreach (wc_get_orders(['type' => 'shop_order_refund', 'parent' => $order->get_id(), 'limit' => -1, 'exclude' => $previous_refunds]) as $half_made) {
                $half_made->delete(true);
            }
            $refund = new WP_Error('error', $e->getMessage());
        }

        if (!$refund instanceof WC_Order_Refund) {
            $error   = is_wp_error($refund) ? $refund->get_error_message() : 'invalid refund object';
            $message = $this->get_unrecorded_refund_message($pending);

            $order->add_order_note($message . ' ' . sprintf(
                /* translators: 1: transaction reference sent to Blackstone, 2: WooCommerce error */
                __('Refund User Transaction Number: %1$s. WooCommerce error: %2$s', 'blackstone-online-gateway'),
                $refund_user_transaction,
                $error
            ));
            Bmspay_Logger::error(sprintf(
                'Order #%1$d: refund %2$s of %3$s approved by Blackstone but not recorded in WooCommerce: %4$s',
                $order->get_id(),
                $refund_service_reference,
                $refund_data['amount'],
                $error
            ));

            return ['success' => false, 'message' => $message];
        }

        if ($refund_service_reference !== '') {
            $refund->update_meta_data(self::REFUND_SERVICE_REFERENCE_META, $refund_service_reference);
        }

        $refund->update_meta_data(self::REFUND_USER_TRANSACTION_META, $refund_user_transaction);
        $refund->save();

        $sale_reference_note = sprintf(
            $this->translate_message('Sale Ref: %s', 'Sale Ref: %s'),
            $sale_references['service_reference']
        );
        $refund_reference_note = sprintf(
            $this->translate_message('Refund Ref: %s', 'Refund Ref: %s'),
            $refund_service_reference !== '' ? $refund_service_reference : __('N/A', 'blackstone-online-gateway')
        );
        $refund_transaction_note = sprintf(
            $this->translate_message('Refund User Transaction Number: %s', 'Refund User Transaction Number: %s'),
            $refund_user_transaction
        );

        $order->add_order_note(
            $this->translate_message('Reembolso de Blackstone procesado vía API.', 'Blackstone refund processed via API.')
            . ' ' . $sale_reference_note
            . '. ' . $refund_reference_note
            . '. ' . $refund_transaction_note . '.'
        );

        // Restocking adds its own notes in WooCommerce (one per item whose stock changed).

        $refreshed_order = wc_get_order($order->get_id());

        if ($refreshed_order && is_a($refreshed_order, 'WC_Order')) {
            $order = $refreshed_order;
        }

        $order->delete_meta_data(self::UNRECORDED_REFUND_META);
        $order->save();

        $remaining_balance = max(0.0, (float) $this->get_remaining_balance($order));

        if ($remaining_balance > 0.01) {
            $order->add_order_note(sprintf(
                __('Partial refund of %s via API', 'blackstone-online-gateway'),
                wc_price($refund_data['amount'])
            ));
        } else {
            $order->add_order_note(sprintf(
                __('Total refund of %s via API', 'blackstone-online-gateway'),
                wc_price($refund_data['amount'])
            ));
            $order->update_status('refunded');

            // The total was changed after the charge (e.g. items removed): say what is left out.
            $not_refunded = (float) $order->get_meta(self::SALE_ORIGINAL_AMOUNT_META, true) - (float) $order->get_total_refunded();

            if ($not_refunded > 0.005) {
                $order->add_order_note(sprintf(
                    /* translators: %s: amount charged and not refunded */
                    __('Blackstone charged %s more than the refunds recorded on this order. WooCommerce cannot record more than the order total: if the customer should get that amount back too, refund it in the Blackstone portal.', 'blackstone-online-gateway'),
                    bmspay_format_decimal_amount($not_refunded)
                ));
            }
        }

        $order->save();
        $this->clear_cache_on_refund($order->get_id(), $refund->get_id());

        $message = $this->translate_message('Reembolso completado correctamente.', 'Refund completed successfully.');

        if ($refund_service_reference !== '') {
            $message .= ' ' . sprintf(
                $this->translate_message('Refund Ref: %s', 'Refund Ref: %s'),
                $refund_service_reference
            );
        }

        return [
            'success' => true,
            'message' => $message,
        ];
    }

    /**
     * A refund request that got no usable answer from Blackstone.
     *
     * After a timeout or a 5xx the refund may still have gone through, so the
     * order note records the reference and asks to check it in the Blackstone
     * portal before refunding again.
     *
     * @param WC_Order $order   Order.
     * @param WP_Error $error   Error from Bmspay_Api_Client.
     * @param array    $payload Refund request sent.
     * @param mixed    $amount  Refund amount.
     * @return array { success: false, message }
     */
    private function handle_refund_request_error(WC_Order $order, WP_Error $error, array $payload, $amount): array
    {
        $data      = $error->get_error_data();
        $http_code = is_array($data) && !empty($data['http_code']) ? (int) $data['http_code'] : 0;
        $reference = isset($payload['UserTransactionNumber']) ? (string) $payload['UserTransactionNumber'] : '';
        $unknown   = BMSPay_Blackstone_Payment::is_unknown_outcome($error);

        if ('blackstone_unconfirmed_refund' === $error->get_error_code()) {
            $note = sprintf(
                '%s %s %s. UserTransactionNumber: %s. ResponseCode: %s. ServiceReferenceNumber: %s.',
                $error->get_error_message(),
                bmspay_format_decimal_amount($amount),
                $order->get_currency(),
                $reference,
                $data['ResponseCode'] ?? '-',
                $data['ServiceReferenceNumber'] ?? '-'
            );
            $order->add_order_note($note);
            Bmspay_Logger::warning(sprintf('Refund for order #%d: %s', $order->get_id(), $note));
            return ['success' => false, 'message' => $note];
        }

        $note = sprintf(
            /* translators: 1: refund amount, 2: error code, 3: HTTP status code, 4: error message, 5: transaction reference */
            __('Blackstone refund request for %1$s failed. Error: %2$s (HTTP %3$s): %4$s. Reference: %5$s.', 'blackstone-online-gateway'),
            bmspay_format_decimal_amount($amount) . ' ' . $order->get_currency(),
            $error->get_error_code(),
            $http_code ? (string) $http_code : 'none',
            rtrim($error->get_error_message(), '. '),
            $reference
        );

        if ($unknown) {
            $note .= ' ' . __('The result of the refund is unknown: check this reference in the Blackstone portal before refunding again.', 'blackstone-online-gateway');
        }

        $order->add_order_note($note);

        Bmspay_Logger::error(sprintf(
            'Refund for order #%1$d failed (%2$s, HTTP %3$s): %4$s Reference %5$s.%6$s',
            $order->get_id(),
            $error->get_error_code(),
            $http_code ? (string) $http_code : 'none',
            $error->get_error_message(),
            $reference,
            $unknown ? ' Outcome unknown.' : ''
        ));

        $message = $this->translate_message(
            'No fue posible conectar con Blackstone para procesar el reembolso.',
            'Could not connect to Blackstone to process the refund.'
        ) . ' ' . $error->get_error_message();

        if ($unknown) {
            $message .= ' ' . sprintf(
                $this->translate_message(
                    'Puede que el reembolso se haya procesado: revise la referencia %s en el portal de Blackstone antes de intentarlo de nuevo.',
                    'The refund may have gone through: check reference %s in the Blackstone portal before trying again.'
                ),
                $reference
            );
        }

        return [
            'success' => false,
            'message' => $message,
        ];
    }

    public function bmspay_process_full_refund()
    {
        check_ajax_referer(self::NONCE_ACTION, 'security');

        if (!current_user_can('edit_shop_orders')) {
            wp_send_json_error(['message' => $this->translate_message(
                'No tiene permisos para procesar reembolsos.',
                'You are not allowed to process refunds.'
            )]);
            return;
        }

        $order_id = isset($_POST['order_id']) ? absint(wp_unslash($_POST['order_id'])) : 0;
        $order    = wc_get_order($order_id);

        if (!$order || !is_a($order, 'WC_Order')) {
            wp_send_json_error(['message' => $this->translate_message('Pedido no encontrado.', 'Order not found.')]);
            return;
        }

        if ($order->get_payment_method() !== 'bmspay_blackstone_payment') {
            wp_send_json_error(['message' => $this->translate_message(
                'Este pedido no fue procesado con Blackstone.',
                'This order was not processed with Blackstone.'
            )]);
            return;
        }

        $lock_key = self::REFUND_LOCK_PREFIX . $order_id;

        if (!Bmspay_Lock::acquire($lock_key, self::REFUND_LOCK_TTL)) {
            wp_send_json_error(['message' => $this->translate_message(
                'Ya se está procesando un reembolso para este pedido. Por favor espere.',
                'A refund is already being processed for this order. Please wait.'
            )]);
            return;
        }

        try {
            // Read under the lock: a refund that just finished changed the refundable balance.
            $order             = wc_get_order($order_id);
            $remaining_balance = $this->get_remaining_balance($order);
            $sale_references   = $this->get_sale_references($order);

            if ($remaining_balance <= 0) {
                $api_result = ['success' => false, 'message' => $this->translate_message(
                    'No hay saldo pendiente para reembolsar.',
                    'There is no remaining balance to refund.'
                )];
            } elseif (is_wp_error($sale_references)) {
                $api_result = ['success' => false, 'message' => $sale_references->get_error_message()];
            } else {
                $refund_data = [
                    'amount'        => wc_format_decimal($remaining_balance),
                    'reason'        => $this->translate_message('Reembolso total vía API de Blackstone.', 'Full refund via Blackstone API.'),
                    'restock_items' => false,
                    'items'         => $this->build_full_refund_items($order),
                ];

                $api_result = $this->process_in_blackstone_api($order, $refund_data, $sale_references);
            }
        } finally {
            Bmspay_Lock::release($lock_key);
        }

        if ($api_result['success']) {
            wp_send_json_success(['message' => esc_html($api_result['message'])]);
        }

        wp_send_json_error(['message' => esc_html($api_result['message'])]);
    }

    private function build_full_refund_items(WC_Order $order): array
    {
        $items = [];

        foreach ($order->get_items(['line_item', 'shipping', 'fee']) as $item_id => $item) {
            $item_total       = (float) $item->get_total();
            $item_tax         = (float) $item->get_total_tax();
            $already_refunded = (float) $order->get_total_refunded_for_item($item_id);
            $remaining        = max(0.0, $item_total - $already_refunded);

            if ($remaining <= 0) {
                continue;
            }

            $entry = ['refund_total' => wc_format_decimal($remaining)];

            if ($item->get_type() === 'line_item') {
                $qty_purchased        = (int) $item->get_quantity();
                $qty_already_refunded = absint( $order->get_qty_refunded_for_item( $item_id ) );
                $qty_remaining        = max( 0, $qty_purchased - $qty_already_refunded );

                if ($qty_remaining > 0) {
                    $entry['qty'] = $qty_remaining;
                }
            }

            if ($item_tax > 0) {
                $taxes = $item->get_taxes();
                if (!empty($taxes['total'])) {
                    $refund_tax = [];
                    foreach ($taxes['total'] as $tax_id => $tax_amount) {
                        $original_tax      = (float) wc_format_decimal($tax_amount);
                        $already_refunded  = (float) $order->get_tax_refunded_for_item($item_id, absint($tax_id));
                        $remaining_tax     = max(0.0, $original_tax - abs($already_refunded));
                        if ($remaining_tax > 0) {
                            $refund_tax[absint($tax_id)] = wc_format_decimal($remaining_tax);
                        }
                    }
                    if (!empty($refund_tax)) {
                        $entry['refund_tax'] = $refund_tax;
                    }
                }
            }

            $items[$item_id] = $entry;
        }

        return $items;
    }

    public function get_message_error($response_data)
    {
        $msg = __('No message provided', 'blackstone-online-gateway');

        if (isset($response_data['Msg']) && is_array($response_data['Msg'])) {
            $msg = implode(', ', array_map('sanitize_text_field', $response_data['Msg']));
        }

        return $msg;
    }

    private function order_has_refunds($order)
    {
        $refunds = $order->get_refunds();

        return !empty($refunds);
    }

    private function clear_order_cache($order_id)
    {
        clean_post_cache($order_id);
        wp_cache_delete($order_id, 'posts');
        wp_cache_delete($order_id, 'post_meta');
        wc_delete_shop_order_transients($order_id);
        delete_transient('wc_order_data_' . $order_id);
    }

    /**
     * Pick the message in the language of the person using the admin (their profile language).
     */
    private function translate_message($spanish, $english)
    {
        return strpos(determine_locale(), 'es') === 0 ? $spanish : $english;
    }
}
