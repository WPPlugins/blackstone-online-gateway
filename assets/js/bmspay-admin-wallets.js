/**
 * Google Pay and Apple Pay settings: the test buttons.
 *
 * A test runs with the saved settings (Bmspay_Wallet_Settings::ajax_test_wallet()),
 * so the buttons are disabled while the form has unsaved changes. When a test
 * passes, the wallet's switch unlocks (and shows on if it was saved on); when
 * it fails, the switch locks and shows off.
 */
jQuery( function ( $ ) {
    'use strict';

    var params = window.bmspay_wallet_settings;
    var $form = $( '#mainform' );

    if ( ! params || ! $form.length ) {
        return;
    }

    var unsaved = false;

    $form.on( 'change input', ':input', function () {
        if ( unsaved || $( this ).is( '.bmspay-switch-input' ) ) {
            return;
        }
        unsaved = true;
        $( '.bmspay-wallet-test' ).prop( 'disabled', true );
        $( '.bmspay-wallet-test-unsaved' ).prop( 'hidden', false );
    } );

    function showError( $result, message ) {
        $result.empty().append( $( '<p class="bmspay-wallet-error" />' ).text( message || params.i18n.failed ) );
    }

    $( '.bmspay-wallet-test' ).on( 'click', function () {
        var $button = $( this );
        var wallet = String( $button.attr( 'data-bmspay-wallet' ) );
        var $cell = $button.closest( 'td' );
        var $spinner = $cell.find( '.bmspay-wallet-spinner' );
        var $result = $cell.find( '.bmspay-wallet-result' );

        $button.prop( 'disabled', true );
        $spinner.addClass( 'is-active' );
        $result.attr( 'aria-busy', 'true' );

        $.post( params.ajaxUrl, {
            action: 'bmspay_test_wallet',
            nonce: params.nonce,
            wallet: wallet
        } ).done( function ( response ) {
            if ( ! response || ! response.success || ! response.data ) {
                showError( $result, response && response.data && response.data.message );
                return;
            }

            var $switch = $( '.bmspay-switch-input' ).filter( function () {
                return this.getAttribute( 'data-bmspay-wallet' ) === wallet;
            } );

            $result.html( response.data.result );
            $switch.prop( 'disabled', ! response.data.unlocked );
            if ( ! response.data.unlocked ) {
                $switch.prop( 'checked', false );
            } else if ( response.data.checked ) {
                $switch.prop( 'checked', true );
            }
            $( '.bmspay-wallet-state' ).filter( function () {
                return this.getAttribute( 'data-bmspay-wallet-state' ) === wallet;
            } ).text( response.data.state );
        } ).fail( function ( xhr ) {
            var json = xhr && xhr.responseJSON;
            showError( $result, json && json.data && json.data.message );
        } ).always( function () {
            $button.prop( 'disabled', unsaved );
            $spinner.removeClass( 'is-active' );
            $result.removeAttr( 'aria-busy' );
        } );
    } );
} );
