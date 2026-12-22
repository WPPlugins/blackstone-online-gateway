/**
 * Google Pay and Apple Pay buttons, shared by the classic and the block checkout.
 *
 * BmspayWallets.mount() renders the enabled wallet buttons into a container.
 * When the customer approves the payment in the wallet sheet, it hands the
 * wallet token (base64 of the wallet's token JSON) to options.pay(), which
 * places the order; Blackstone decrypts the token when the order is charged.
 *
 * The configuration comes from Bmspay_Wallets::get_client_config().
 */
( function () {
    'use strict';

    var STATUS_CANCELED = 'CANCELED';
    var scriptPromises = {};

    /**
     * Load an external script once.
     */
    function loadScript( url ) {
        if ( ! scriptPromises[ url ] ) {
            scriptPromises[ url ] = new Promise( function ( resolve, reject ) {
                var script = document.createElement( 'script' );
                script.src = url;
                script.async = true;
                script.onload = resolve;
                script.onerror = function () {
                    delete scriptPromises[ url ];
                    reject( new Error( 'Could not load ' + url ) );
                };
                document.head.appendChild( script );
            } );
        }
        return scriptPromises[ url ];
    }

    function toBase64( text ) {
        var bytes = new window.TextEncoder().encode( text );
        var binary = '';
        for ( var i = 0; i < bytes.length; i++ ) {
            binary += String.fromCharCode( bytes[ i ] );
        }
        return window.btoa( binary );
    }

    /**
     * The total as a string with two decimals, or null when it is not usable.
     */
    function normalizeTotal( value ) {
        var total = parseFloat( value );
        if ( ! isFinite( total ) || total <= 0 ) {
            return null;
        }
        return total.toFixed( 2 );
    }

    /**
     * Send a browser event to the wallet log. The server only sends
     * config.log when debug logging is on.
     */
    function report( context, wallet, event, detail ) {
        var log = context.config.log;
        if ( ! log || ! window.fetch ) {
            return;
        }
        try {
            window.fetch( context.config.ajaxUrl, {
                method: 'POST',
                credentials: 'same-origin',
                keepalive: true,
                body: new window.URLSearchParams( {
                    action: 'bmspay_wallet_event',
                    nonce: log.nonce,
                    wallet: wallet,
                    event: event,
                    context: context.options.context || 'classic',
                    detail: detail ? String( detail ).slice( 0, 200 ) : ''
                } )
            } ).catch( function () {} );
        } catch ( e ) {
            // Logging must never break the checkout.
        }
    }

    function errorDetail( error ) {
        if ( ! error ) {
            return '';
        }
        if ( error.statusCode ) {
            return error.statusCode + ( error.statusMessage ? ': ' + error.statusMessage : '' );
        }
        return error.message || String( error );
    }

    function postForm( url, data ) {
        return window.fetch( url, {
            method: 'POST',
            credentials: 'same-origin',
            body: new window.URLSearchParams( data )
        } ).then( function ( response ) {
            return response.json();
        } );
    }

    /* ------------------------------------------------------------------ */
    /* Google Pay                                                          */
    /* ------------------------------------------------------------------ */

    function googleCardMethod( googlePay, withTokenization ) {
        var method = {
            type: 'CARD',
            parameters: {
                allowedAuthMethods: googlePay.allowedAuthMethods,
                allowedCardNetworks: googlePay.allowedCardNetworks
            }
        };
        if ( withTokenization ) {
            method.tokenizationSpecification = {
                type: 'PAYMENT_GATEWAY',
                parameters: {
                    gateway: googlePay.gateway,
                    gatewayMerchantId: googlePay.gatewayMerchantId
                }
            };
        }
        return method;
    }

    function mountGooglePay( slot, context ) {
        var config = context.config;
        var googlePay = config.googlePay;

        return loadScript( googlePay.sdkUrl ).then( function () {
            var client = new window.google.payments.api.PaymentsClient( { environment: googlePay.environment } );

            return client.isReadyToPay( {
                apiVersion: 2,
                apiVersionMinor: 0,
                allowedPaymentMethods: [ googleCardMethod( googlePay, false ) ]
            } ).then( function ( response ) {
                if ( context.destroyed ) {
                    return false;
                }
                if ( ! response || ! response.result ) {
                    report( context, 'google_pay', 'not_ready', '' );
                    return false;
                }

                var button = client.createButton( {
                    buttonType: 'pay',
                    buttonColor: 'black',
                    buttonSizeMode: 'fill',
                    onClick: function () {
                        startGooglePay( client, context );
                    }
                } );
                slot.appendChild( button );
                return true;
            }, function ( error ) {
                report( context, 'google_pay', 'not_ready', errorDetail( error ) );
                return false;
            } );
        } );
    }

    function startGooglePay( client, context ) {
        var config = context.config;
        var googlePay = config.googlePay;

        if ( context.busy || ! context.options.canStart() ) {
            return;
        }

        var total = normalizeTotal( context.options.getTotal() );
        if ( ! total ) {
            context.options.onError( config.i18n.invalidTotal );
            return;
        }

        context.busy = true;

        // Must run inside the click handler: browsers only open the sheet on a user gesture.
        client.loadPaymentData( {
            apiVersion: 2,
            apiVersionMinor: 0,
            merchantInfo: {
                merchantId: googlePay.merchantId,
                merchantName: config.storeName
            },
            allowedPaymentMethods: [ googleCardMethod( googlePay, true ) ],
            transactionInfo: {
                totalPriceStatus: 'FINAL',
                totalPrice: total,
                currencyCode: config.currency,
                countryCode: config.countryCode
            }
        } ).then( function ( paymentData ) {
            var token = paymentData.paymentMethodData.tokenizationData.token;
            return context.options.pay( 'google_pay', toBase64( token ), total );
        } ).catch( function ( error ) {
            // Closed by the customer, or rejected by pay() with the message already shown.
            if ( ( error && error.statusCode === STATUS_CANCELED ) || error === '' ) {
                return;
            }
            // Errors from Google carry a status code; pay() failures are logged by the server.
            if ( error && error.statusCode ) {
                report( context, 'google_pay', 'sheet_error', errorDetail( error ) );
            }
            context.options.onError( typeof error === 'string' ? error : config.i18n.failed );
        } ).then( function () {
            context.busy = false;
        } );
    }

    /* ------------------------------------------------------------------ */
    /* Apple Pay                                                           */
    /* ------------------------------------------------------------------ */

    function appleVersion() {
        var versions = [ 3, 2, 1 ];
        for ( var i = 0; i < versions.length; i++ ) {
            try {
                if ( window.ApplePaySession.supportsVersion( versions[ i ] ) ) {
                    return versions[ i ];
                }
            } catch ( e ) {
                // Try the next version.
            }
        }
        return 0;
    }

    function mountApplePay( slot, context ) {
        var applePay = context.config.applePay;

        return loadScript( applePay.sdkUrl ).then( function () {
            if ( context.destroyed ) {
                return false;
            }
            if ( ! window.ApplePaySession || ! appleVersion() ) {
                report( context, 'apple_pay', 'unsupported', '' );
                return false;
            }

            var canPay = false;
            try {
                canPay = window.ApplePaySession.canMakePayments();
            } catch ( e ) {
                canPay = false;
            }
            if ( ! canPay ) {
                report( context, 'apple_pay', 'cannot_pay', '' );
                return false;
            }

            var button = document.createElement( 'apple-pay-button' );
            button.setAttribute( 'buttonstyle', 'black' );
            button.setAttribute( 'type', 'pay' );
            button.setAttribute( 'locale', document.documentElement.lang || 'en-US' );
            button.setAttribute( 'role', 'button' );
            button.setAttribute( 'tabindex', '0' );
            button.addEventListener( 'click', function () {
                startApplePay( context );
            } );
            slot.appendChild( button );
            return true;
        } );
    }

    function startApplePay( context ) {
        var config = context.config;
        var applePay = config.applePay;
        var Session = window.ApplePaySession;

        if ( context.busy || ! context.options.canStart() ) {
            return;
        }

        var total = normalizeTotal( context.options.getTotal() );
        if ( ! total ) {
            context.options.onError( config.i18n.invalidTotal );
            return;
        }

        var session;
        try {
            // Must be created inside the click handler.
            session = new Session( appleVersion(), {
                countryCode: config.countryCode,
                currencyCode: config.currency,
                supportedNetworks: applePay.supportedNetworks,
                merchantCapabilities: applePay.merchantCapabilities,
                total: { label: config.storeName, amount: total, type: 'final' }
            } );
        } catch ( e ) {
            report( context, 'apple_pay', 'session_error', errorDetail( e ) );
            context.options.onError( config.i18n.appleSession );
            return;
        }

        context.busy = true;

        var finished = false;
        var authorizing = false;

        function finish() {
            if ( ! finished ) {
                finished = true;
                context.busy = false;
            }
        }

        function complete( status, message ) {
            try {
                session.completePayment( status );
            } catch ( error ) {
                // A closed sheet cannot change the result returned by WooCommerce.
                report( context, 'apple_pay', 'sheet_error', errorDetail( error ) );
            } finally {
                finish();
            }
            if ( message ) {
                context.options.onError( String( message ) );
            }
        }

        session.onvalidatemerchant = function ( event ) {
            postForm( config.ajaxUrl, {
                action: 'bmspay_apple_pay_validate_merchant',
                nonce: applePay.validateNonce,
                validationURL: event.validationURL
            } ).then( function ( json ) {
                if ( ! json || ! json.success || ! json.data ) {
                    throw new Error( json && json.data && json.data.message ? json.data.message : '' );
                }
                session.completeMerchantValidation( json.data );
            } ).catch( function ( error ) {
                try {
                    session.abort();
                } catch ( e ) {
                    // The sheet may already be closed.
                }
                finish();
                context.options.onError( error && error.message ? error.message : config.i18n.appleSession );
            } );
        };

        session.onpaymentauthorized = function ( event ) {
            if ( finished || authorizing ) {
                return;
            }
            authorizing = true;
            Promise.resolve().then( function () {
                var token = toBase64( JSON.stringify( event.payment.token ) );
                return context.options.pay( 'apple_pay', token, total );
            } ).then( function () {
                complete( Session.STATUS_SUCCESS );
            }, function ( message ) {
                complete( Session.STATUS_FAILURE, message );
            } );
        };

        session.oncancel = function () {
            // Expiration while the order is in flight must not allow a second submit.
            if ( ! authorizing ) {
                finish();
            }
        };

        session.begin();
    }

    /* ------------------------------------------------------------------ */
    /* Public API                                                          */
    /* ------------------------------------------------------------------ */

    /**
     * Render the enabled wallet buttons into container.
     *
     * @param {HTMLElement} container
     * @param {Object}      options
     * @param {Object}      options.config    Bmspay_Wallets::get_client_config().
     * @param {Function}    options.getTotal  Current order total, in currency units.
     * @param {Function}    options.canStart  Return false to keep the sheet closed (e.g. invalid fields).
     * @param {Function}    options.pay       ( wallet, token, total ) => Promise: places the order;
     *                                        rejects with a message to show, or '' if already shown.
     * @param {Function}    options.onError   Shows a message to the customer.
     * @param {Function}    [options.onMounted] Called with the number of buttons rendered.
     * @param {string}      [options.context]   'classic' or 'blocks', for the wallet log.
     * @return {{destroy: Function}}
     */
    function mount( container, options ) {
        var context = {
            config: options.config,
            options: options,
            busy: false,
            destroyed: false
        };
        var mounts = [];

        if ( options.config.googlePay ) {
            var googleSlot = document.createElement( 'div' );
            googleSlot.className = 'bmspay-wallet bmspay-wallet-google-pay';
            container.appendChild( googleSlot );
            mounts.push( mountGooglePay( googleSlot, context ).catch( function ( error ) {
                report( context, 'google_pay', 'sdk_failed', errorDetail( error ) );
                return false;
            } ) );
        }

        if ( options.config.applePay ) {
            var appleSlot = document.createElement( 'div' );
            appleSlot.className = 'bmspay-wallet bmspay-wallet-apple-pay';
            container.appendChild( appleSlot );
            mounts.push( mountApplePay( appleSlot, context ).catch( function ( error ) {
                report( context, 'apple_pay', 'sdk_failed', errorDetail( error ) );
                return false;
            } ) );
        }

        Promise.all( mounts ).then( function ( results ) {
            if ( context.destroyed ) {
                return;
            }
            var count = results.filter( Boolean ).length;
            Array.prototype.forEach.call( container.querySelectorAll( '.bmspay-wallet' ), function ( slot ) {
                if ( ! slot.firstChild ) {
                    slot.remove();
                }
            } );
            if ( options.onMounted ) {
                options.onMounted( count );
            }
        } );

        return {
            destroy: function () {
                context.destroyed = true;
                container.innerHTML = '';
            }
        };
    }

    window.BmspayWallets = {
        mount: mount
    };
} )();
