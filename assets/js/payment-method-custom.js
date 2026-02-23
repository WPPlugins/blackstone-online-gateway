jQuery(function ($) {

    function handlePaymentMethodChange() {
        var paymentMethod = $('input[name="payment_method"]:checked').val();
        var reviewSection = $('.woocommerce-checkout-review-order-table')
            .closest('.woocommerce-checkout-review-order');

        if ($.blockUI && reviewSection.block) {
            reviewSection.block({
                message: null,
                overlayCSS: {
                    background: '#fff',
                    opacity: 0.6
                }
            });
        }

        $.ajax({
            type: 'POST',
            url: wc_checkout_params.ajax_url,
            data: {
                action: 'bmspay_update_order_checkout_fees',
                payment_method: paymentMethod,
                security: wc_checkout_params.update_order_review_nonce
            },
            success: function (response) {
                if (response.success) {
                    if (response.fragments) {
                        $.each(response.fragments, function (key, value) {
                            $(key).replaceWith(value);
                        });
                    }

                    $(document.body).trigger('update_checkout');
                }
            },
            complete: function () {
                if (reviewSection.unblock) {
                    reviewSection.unblock();
                }
            },
            error: function () {
                reviewSection.prepend('<div class="woocommerce-error">Error al actualizar los cargos. Por favor recarga la página.</div>');
            }
        });
    }

    handlePaymentMethodChange();
    $(document.body).on('payment_method_selected', handlePaymentMethodChange);

});
