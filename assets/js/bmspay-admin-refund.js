(function($) {
    // Texts in the store's language (BMSPAY_API_Refund_Integration::add_api_refund_button()).
    var i18n = (window.bmspay_refund_params && window.bmspay_refund_params.i18n) || {};
    function t(key, fallback) {
        return i18n[key] || fallback;
    }

    // Alert helper - uses SweetAlert2 with native alert fallback
    var BmspayAlert = {
        show: function(message, type) {
            type = type || 'info';
            if (typeof Swal !== 'undefined') {
                Swal.fire({
                    title: type === 'error' ? t('error', 'Error') : (type === 'success' ? t('success', 'Success') : t('notice', 'Notice')),
                    text: message,
                    icon: type,
                    confirmButtonText: 'OK'
                });
            } else {
                alert((type === 'error' ? t('error', 'Error') + ': ' : '') + message);
            }
        },
        showError: function(message) {
            this.show(message, 'error');
        },
        showSuccess: function(message) {
            this.show(message, 'success');
        },
        close: function() {
            if (typeof Swal !== 'undefined' && Swal.getPopup()) {
                Swal.close();
            }
        },
        showLoading: function(title, html) {
            if (typeof Swal !== 'undefined') {
                Swal.fire({
                    title: title || t('loading', 'Loading'),
                    html: html || $('<div>').text(t('pleaseWait', 'Please wait…')).html(),
                    showConfirmButton: false,
                    allowOutsideClick: false,
                    didOpen: () => {
                        Swal.showLoading();
                    }
                });
            }
        }
    };

    // Amounts typed in WooCommerce's price fields use the store's decimal separator
    // ("26,75" in a store with a decimal comma); parseFloat would read that as 26.
    const decimalPoint = (window.woocommerce_admin && window.woocommerce_admin.mon_decimal_point) || '.';
    const parseMoney = (value) => {
        let text = String(value === undefined || value === null ? '' : value).trim();

        if (decimalPoint !== '.') {
            text = text.split('.').join('').replace(decimalPoint, '.');
        } else {
            text = text.replace(/,/g, '');
        }

        const amount = parseFloat(text.replace(/[^0-9.\-]/g, ''));
        return isFinite(amount) ? amount : 0;
    };

    const getTaxKey = ($input, index) => {
        const dataTaxId = $input.data('tax_id');

        if (typeof dataTaxId !== 'undefined' && dataTaxId !== '') {
            return String(dataTaxId);
        }

        const inputName = $input.attr('name') || '';
        const matches = inputName.match(/\[(\d+)\](?!.*\[\d+\])/);

        if (matches && matches[1]) {
            return matches[1];
        }

        return String(index);
    };

    const collectRefundLineItems = () => {
        const lineItems = {};

        $('.woocommerce_order_items')
            .find('tr[data-order_item_id]')
            .each(function() {
                const $row = $(this);
                const itemId = parseInt($row.data('order_item_id'), 10);

                if (!itemId) {
                    return;
                }

                const qtyInput = $row.find('input.refund_order_item_qty').first();
                const totalInput = $row.find('input.refund_line_total').first();
                const taxInputs = $row.find('input.refund_line_tax');

                const itemData = {
                    id: itemId
                };

                const qty = qtyInput.length ? parseFloat(qtyInput.val()) || 0 : 0;
                const total = totalInput.length ? parseMoney(totalInput.val()) : 0;
                const tax = {};
                let hasTaxAmount = false;

                taxInputs.each(function(index) {
                    const $taxInput = $(this);
                    const taxAmount = parseMoney($taxInput.val());

                    if (taxAmount <= 0) {
                        return;
                    }

                    tax[getTaxKey($taxInput, index)] = taxAmount;
                    hasTaxAmount = true;
                });

                if (qty > 0) {
                    itemData.qty = qty;
                }

                if (total > 0) {
                    itemData.total = total;
                }

                if (hasTaxAmount) {
                    itemData.tax = tax;
                }

                if (qty > 0 || total > 0 || hasTaxAmount) {
                    lineItems[itemId] = itemData;
                }
            });

        return lineItems;
    };

    const showConfirmDialog = (refundAmount, onDismiss) => {
        const confirmMessage = t('confirmText', 'Refund %s through Blackstone?').replace('%s', '$' + refundAmount.toFixed(2));

        if (typeof Swal !== 'undefined') {
            Swal.fire({
                title: t('confirmTitle', 'Are you sure?'),
                text: confirmMessage,
                icon: 'warning',
                showCancelButton: true,
                cancelButtonText: t('cancel', 'Cancel'),
                confirmButtonText: t('confirmButton', 'Yes, refund'),
                showLoaderOnConfirm: true,
                allowOutsideClick: false,
                allowEscapeKey: false,
                preConfirm: async () => {
                    const orderId = parseInt(bmspay_refund_params.order_id, 10);
                    const reason = $('#refund_reason').val() || '';
                    const lineItems = collectRefundLineItems();

                    try {
                        const response = await $.ajax({
                            url: bmspay_refund_params.ajaxurl,
                            method: 'POST',
                            dataType: 'json',
                            data: {
                                action: bmspay_refund_params.action,
                                security: bmspay_refund_params.security,
                                order_id: orderId,
                                refund_amount: refundAmount,
                                refund_reason: reason,
                                restock_items: $('#restock_refunded_items').is(':checked') ? 1 : 0,
                                line_items: JSON.stringify(lineItems)
                            }
                        });

                        if (response && response.success) {
                            return response.data.message;
                        }

                        const msg =
                            (response && response.data && response.data.message) ||
                            t('failed', 'The refund could not be processed.');

                        return Swal.fire(t('error', 'Error'), msg, 'error').then(() => false);
                    } catch (error) {
                        const responseJSON = error && error.responseJSON ? error.responseJSON : null;
                        const message =
                            (responseJSON && responseJSON.data && responseJSON.data.message) ||
                            (error && error.message) ||
                            t('failed', 'The refund could not be processed.');

                        return Swal.fire(t('error', 'Error'), message, 'error').then(() => false);
                    }
                },
            }).then((result) => {
                if (result.isConfirmed && result.value) {
                    Swal.fire(t('done', 'Done'), result.value, 'success').then(() => {
                        location.reload();
                    });
                } else if (onDismiss) {
                    onDismiss();
                }
            });
        } else {
            // Fallback to native confirm
            if (confirm(confirmMessage)) {
                const orderId = parseInt(bmspay_refund_params.order_id, 10);
                const reason = $('#refund_reason').val() || '';
                const lineItems = collectRefundLineItems();

                $.ajax({
                    url: bmspay_refund_params.ajaxurl,
                    method: 'POST',
                    dataType: 'json',
                    data: {
                        action: bmspay_refund_params.action,
                        security: bmspay_refund_params.security,
                        order_id: orderId,
                        refund_amount: refundAmount,
                        refund_reason: reason,
                        restock_items: $('#restock_refunded_items').is(':checked') ? 1 : 0,
                        line_items: JSON.stringify(lineItems)
                    },
                    success: function(response) {
                        if (response && response.success) {
                            alert(t('refunded', 'Refund processed.'));
                            location.reload();
                        } else {
                            var msg = response && response.data && response.data.message ? response.data.message : t('failed', 'The refund could not be processed.');
                            alert(t('error', 'Error') + ': ' + msg);
                        }
                    },
                    error: function() {
                        alert(t('failed', 'The refund could not be processed.'));
                    }
                });
            }
        }
    };

    let waitForRefundTicks = 0;
    const waitForRefundSection = setInterval(() => {
        if (++waitForRefundTicks > 100) {
            clearInterval(waitForRefundSection);
            return;
        }

        const $refundSection = $('.refund-actions');
        const $confirmBtn = $('.do-manual-refund');

        if ($refundSection.length && $confirmBtn.length && !$('.wc-api-confirm-btn').length) {
            clearInterval(waitForRefundSection);

            const buttonText = bmspay_refund_params.buttonText;
            const $apiBtn = $('<button type="button" class="button button-primary wc-api-confirm-btn">' + buttonText + '</button>');

            $apiBtn.css({
                marginLeft: '10px'
            });

            const fullRefundText = bmspay_refund_params.fullRefundText;
            const $fullRefundBtn = $('<button type="button" class="button wc-api-full-refund-btn">' + fullRefundText + '</button>');
            $fullRefundBtn.css({ marginLeft: '10px' });

            $confirmBtn.after($apiBtn);
            $apiBtn.after($fullRefundBtn);

            let isSubmitting = false;

            $fullRefundBtn.on('click', function() {
                if (isSubmitting) {
                    return;
                }

                const remainingBalance = parseFloat(bmspay_refund_params.remainingBalance) || 0;

                if (remainingBalance <= 0) {
                    BmspayAlert.showError(t('nothingLeft', 'There is no balance left to refund.'));
                    return;
                }

                isSubmitting = true;
                $apiBtn.prop('disabled', true);
                $fullRefundBtn.prop('disabled', true);

                Swal.fire({
                    title: t('fullTitle', 'Refund the full balance?'),
                    text: t('fullText', 'The remaining balance will be refunded through Blackstone. This cannot be undone.'),
                    icon: 'warning',
                    showCancelButton: true,
                    cancelButtonText: t('cancel', 'Cancel'),
                    confirmButtonText: t('fullButton', 'Yes, refund all'),
                    showLoaderOnConfirm: true,
                    allowOutsideClick: false,
                    allowEscapeKey: false,
                    preConfirm: async () => {
                        try {
                            const response = await $.ajax({
                                url: bmspay_refund_params.ajaxurl,
                                method: 'POST',
                                dataType: 'json',
                                data: {
                                    action: bmspay_refund_params.fullRefundAction,
                                    security: bmspay_refund_params.security,
                                    order_id: parseInt(bmspay_refund_params.order_id, 10),
                                }
                            });

                            if (response && response.success) {
                                return response.data.message;
                            }

                            const msg = (response && response.data && response.data.message) || t('failed', 'The refund could not be processed.');
                            return Swal.fire(t('error', 'Error'), msg, 'error').then(() => false);
                        } catch (error) {
                            const responseJSON = error && error.responseJSON ? error.responseJSON : null;
                            const message =
                                (responseJSON && responseJSON.data && responseJSON.data.message) ||
                                (error && error.message) ||
                                t('failed', 'The refund could not be processed.');
                            return Swal.fire(t('error', 'Error'), message, 'error').then(() => false);
                        }
                    },
                }).then((result) => {
                    if (result.isConfirmed && result.value) {
                        Swal.fire(t('done', 'Done'), result.value, 'success').then(() => {
                            location.reload();
                        });
                    } else {
                        isSubmitting = false;
                        $apiBtn.prop('disabled', false);
                        $fullRefundBtn.prop('disabled', false);
                    }
                });
            });

            $apiBtn.on('click', function() {
                if (isSubmitting) {
                    return;
                }

                const refundAmount = parseMoney($('#refund_amount').val());
                const lineItems = collectRefundLineItems();

                if (refundAmount <= 0) {
                    BmspayAlert.showError(t('amountRequired', 'The refund amount must be greater than 0.'));
                    return;
                }

                if (!Object.keys(lineItems).length) {
                    BmspayAlert.showError(t('selectLine', 'Select at least one order line to refund.'));
                    return;
                }

                isSubmitting = true;
                $apiBtn.prop('disabled', true);
                $fullRefundBtn.prop('disabled', true);

                showConfirmDialog(refundAmount, function() {
                    isSubmitting = false;
                    $apiBtn.prop('disabled', false);
                    $fullRefundBtn.prop('disabled', false);
                });
            });
        }
    }, 300);
})(jQuery);