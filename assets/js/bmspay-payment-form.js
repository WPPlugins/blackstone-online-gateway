jQuery(document).ready(function($) {
    // Guests get no saved-card choice: they only pay with a new card.
    function isNewCard() {
        var selectedToken = $('input[name="wc-saved-payment-token"]:checked').val();
        return !selectedToken || selectedToken === 'new';
    }

    function toggleSaveCard() {
        if (isNewCard()) {
            $('#save-card-wrapper').show();
        } else {
            $('#save-card-wrapper').hide();
        }
    }

    function toggleNewPaymentMethod() {
        if (isNewCard()) {
            $('#new-payment-method').slideDown();
        } else {
            $('#new-payment-method').slideUp();
        }
    }

    toggleSaveCard();
    toggleNewPaymentMethod();

    $('input[name="wc-saved-payment-token"]').change(function() {
        toggleSaveCard();
        toggleNewPaymentMethod();
    });

    // US ZIP codes: only 5 digits. The processor declines a ZIP+4 ("10007-1884").
    // Same countries as Bmspay_Constants::US_ZIP_COUNTRIES.
    var usZipCountries = ['US', 'PR', 'VI', 'GU', 'AS', 'MP', 'UM'];

    function limitBillingZip() {
        var $zip = $('#billing_postcode');
        if (!$zip.length || usZipCountries.indexOf($('#billing_country').val()) === -1) {
            return;
        }

        var value = $zip.val() || '';
        var zip = value.replace(/\D/g, '').slice(0, 5);
        if (zip !== value) {
            $zip.val(zip);
        }
    }

    limitBillingZip();
    $(document.body).on('input change', '#billing_postcode, #billing_country', limitBillingZip);
});
