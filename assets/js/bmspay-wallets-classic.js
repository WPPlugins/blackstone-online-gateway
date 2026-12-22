/**
 * Google Pay and Apple Pay in the classic checkout.
 *
 * Mounts the wallet buttons rendered by Bmspay_Payment_Form_Renderer::render_wallets()
 * and, once the customer approves the payment in the wallet sheet, submits the
 * checkout form with the wallet token. WooCommerce then calls
 * BMSPay_Blackstone_Payment::process_payment(), which charges the token.
 */
jQuery( function ( $ ) {
    'use strict';

    var config = window.bmspay_wallets_params;
    var $form = $( 'form.checkout' );

    if ( ! config || ! window.BmspayWallets || ! $form.length ) {
        return;
    }

    var FIELDS = [ 'bmspay_wallet_type', 'bmspay_wallet_token', 'bmspay_wallet_total' ];
    var pending = null;

    function setField( name, value ) {
        var $input = $form.find( 'input[name="' + name + '"]' );
        if ( ! $input.length ) {
            $input = $( '<input type="hidden" />' ).attr( 'name', name ).appendTo( $form );
        }
        $input.val( value );
    }

    function clearFields() {
        FIELDS.forEach( function ( name ) {
            $form.find( 'input[name="' + name + '"]' ).remove();
        } );
    }

    function showError( message ) {
        $form.find( '.bmspay-wallets-notice' ).remove();
        var $notice = $( '<div class="woocommerce-NoticeGroup woocommerce-NoticeGroup-checkout bmspay-wallets-notice"><ul class="woocommerce-error" role="alert"><li></li></ul></div>' );
        $notice.find( 'li' ).text( message );
        $form.prepend( $notice );
        $( 'html, body' ).animate( { scrollTop: $form.offset().top - 100 }, 500 );
    }

    /**
     * Place the order with the wallet token. Settles when WooCommerce answers.
     */
    function pay( wallet, token, total ) {
        return new Promise( function ( resolve, reject ) {
            $form.find( '.bmspay-wallets-notice' ).remove();
            setField( 'bmspay_wallet_type', wallet );
            setField( 'bmspay_wallet_token', token );
            setField( 'bmspay_wallet_total', total );
            $( '#payment_method_bmspay_blackstone_payment' ).prop( 'checked', true );

            pending = { resolve: resolve, reject: reject };
            $form.trigger( 'submit' );

            // WooCommerce marks the form as processing when it sends the order. If a
            // handler stopped the submission, drop the wallet fields so a later card
            // payment cannot carry this token.
            if ( ! $form.is( '.processing' ) ) {
                clearFields();
                pending = null;
                reject( config.i18n.failed );
            }
        } );
    }

    // WooCommerce triggers this before following the redirect to the order received page.
    $form.on( 'checkout_place_order_success', function () {
        if ( pending ) {
            pending.resolve();
            pending = null;
        }
    } );

    // WooCommerce already shows the error notices.
    $( document.body ).on( 'checkout_error', function () {
        clearFields();
        if ( pending ) {
            pending.reject( '' );
            pending = null;
        }
    } );

    function mount() {
        var container = document.querySelector( '.bmspay-wallets' );
        if ( ! container || container.getAttribute( 'data-mounted' ) ) {
            return;
        }
        container.setAttribute( 'data-mounted', '1' );

        window.BmspayWallets.mount( container.querySelector( '.bmspay-wallets-buttons' ), {
            config: config,
            context: 'classic',
            getTotal: function () {
                return container.getAttribute( 'data-total' );
            },
            canStart: function () {
                return ! $form.is( '.processing' );
            },
            pay: pay,
            onError: showError,
            onMounted: function ( count ) {
                container.hidden = count === 0;
            }
        } );
    }

    // The payment fields are replaced on every checkout update.
    $( document.body ).on( 'updated_checkout payment_method_selected', mount );
    mount();
} );
