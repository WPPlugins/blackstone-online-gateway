/**
 * Blackstone payment method for the WooCommerce Cart & Checkout Blocks.
 *
 * Renders the card form in the Checkout Block, runs 3D Secure before the order
 * is placed, and hands the card data to BMSPay_Blackstone_Payment::process_payment()
 * through paymentMethodData, which the Store API exposes to it as $_POST.
 */
( function () {
    'use strict';

    var registry = window.wc && window.wc.wcBlocksRegistry;
    var settingsApi = window.wc && window.wc.wcSettings;

    if ( ! registry || ! settingsApi ) {
        return;
    }

    var element = window.wp.element;
    var el = element.createElement;
    var useState = element.useState;
    var useEffect = element.useEffect;
    var useRef = element.useRef;
    var __ = window.wp.i18n.__;
    var decodeEntities = window.wp.htmlEntities.decodeEntities;

    var GATEWAY_ID = 'bmspay_blackstone_payment';
    var STORE_NAMESPACE = 'bmspay-blackstone';
    var TEXT_DOMAIN = 'blackstone-online-gateway';
    var THREEDS_TIMEOUT_MS = 10 * 60 * 1000;

    // Settles once the server knows the selected payment method (see reportActiveMethod()),
    // so the cart total used for 3DS already includes the surcharge and card difference.
    var methodUpdate = Promise.resolve();
    var updatesInFlight = 0;
    var methodUpdateFailed = false;

    var settings = ( settingsApi.getPaymentMethodData && settingsApi.getPaymentMethodData( GATEWAY_ID ) ) ||
        settingsApi.getSetting( GATEWAY_ID + '_data', {} );
    var title = decodeEntities( settings.title || __( 'Blackstone', TEXT_DOMAIN ) );

    // ISO 3166-1 alpha-2 to numeric, as the 3DS API expects (same map as bmspay-checkout.js).
    var COUNTRY_CODES = {
        US: '840', ES: '724', GB: '826', FR: '250', DE: '276',
        IT: '380', CA: '124', AU: '036', JP: '392', CN: '156',
        IN: '356', BR: '076', MX: '484', NL: '528', SE: '752',
        CH: '756', BE: '056', AT: '040'
    };

    /* ------------------------------------------------------------------ */
    /* Card validation (mirrors Bmspay_Card_Validator)                     */
    /* ------------------------------------------------------------------ */

    function digitsOnly( value ) {
        return String( value || '' ).replace( /\D/g, '' );
    }

    function isValidCardNumber( number ) {
        var digits = digitsOnly( number );
        if ( digits.length < 13 || digits.length > 19 ) {
            return false;
        }
        var total = 0;
        var odd = false;
        for ( var i = digits.length - 1; i >= 0; i-- ) {
            var digit = parseInt( digits.charAt( i ), 10 );
            if ( odd ) {
                digit *= 2;
                if ( digit > 9 ) {
                    digit -= 9;
                }
            }
            total += digit;
            odd = ! odd;
        }
        return total % 10 === 0;
    }

    function parseExpiry( expiry ) {
        var match = String( expiry || '' ).match( /^(0[1-9]|1[0-2])\s*\/\s*([0-9]{2}|[0-9]{4})$/ );
        if ( ! match ) {
            return null;
        }
        var year = parseInt( match[ 2 ], 10 );
        if ( year < 100 ) {
            year += 2000;
        }
        var now = new Date();
        var month = parseInt( match[ 1 ], 10 );
        if ( year < now.getFullYear() || ( year === now.getFullYear() && month < now.getMonth() + 1 ) ) {
            return null;
        }
        return { month: match[ 1 ], year: match[ 2 ] };
    }

    function isValidCvc( cvc ) {
        var length = digitsOnly( cvc ).length;
        return length === 3 || length === 4;
    }

    function formatCardNumber( value ) {
        return digitsOnly( value ).slice( 0, 19 ).replace( /(\d{4})(?=\d)/g, '$1 ' );
    }

    function formatExpiry( value ) {
        var digits = digitsOnly( value ).slice( 0, 4 );
        return digits.length > 2 ? digits.slice( 0, 2 ) + '/' + digits.slice( 2 ) : digits;
    }

    /* ------------------------------------------------------------------ */
    /* 3D Secure                                                           */
    /* ------------------------------------------------------------------ */

    function postAjax( data ) {
        var body = new window.URLSearchParams( data );
        return window.fetch( settings.threeds.logAjaxUrl, {
            method: 'POST',
            credentials: 'same-origin',
            body: body
        } );
    }

    function serverLog( level, message ) {
        if ( ! settings.threeds || ! settings.threeds.logNonce ) {
            return;
        }
        postAjax( {
            action: 'bmspay_3ds_client_log',
            nonce: settings.threeds.logNonce,
            level: level,
            message: '[blocks] ' + message
        } ).catch( function () {} );
    }

    /**
     * The cart total as the server last calculated it, in currency units.
     * The billing prop can lag behind a cart update that has just finished.
     */
    function currentCartTotal( billing ) {
        var blocksDataStore = window.wc.wcBlocksData;
        var totals = blocksDataStore && window.wp.data.select( blocksDataStore.CART_STORE_KEY ).getCartTotals();
        if ( totals && totals.total_price !== undefined ) {
            return parseInt( totals.total_price, 10 ) / Math.pow( 10, totals.currency_minor_unit );
        }
        return billing.cartTotal.value / Math.pow( 10, billing.currency.minorUnit );
    }

    function toBase64( text ) {
        var bytes = new window.TextEncoder().encode( text );
        var binary = '';
        for ( var i = 0; i < bytes.length; i++ ) {
            binary += String.fromCharCode( bytes[ i ] );
        }
        return window.btoa( binary );
    }

    function generateClientTransactionId() {
        if ( window.crypto && typeof window.crypto.randomUUID === 'function' ) {
            return window.crypto.randomUUID();
        }
        return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace( /[xy]/g, function ( c ) {
            var r = Math.random() * 16 | 0;
            return ( c === 'x' ? r : ( r & 0x3 | 0x8 ) ).toString( 16 );
        } );
    }

    // Same detection as bmspay-checkout.js: the SDK reports errors as strings or objects.
    function is401Error( errorObj, message ) {
        if ( errorObj && typeof errorObj === 'object' ) {
            if ( errorObj.statusCode === 401 || errorObj.status === 401 || errorObj.code === 401 ) {
                return true;
            }
            if ( errorObj.response && errorObj.response.status === 401 ) {
                return true;
            }
        }
        return /\b401\b/.test( message ) ||
            message.toLowerCase().indexOf( 'unauthorized' ) !== -1 ||
            /(jwt|token).*(expired|invalid)/i.test( message );
    }

    function refreshThreeDsToken() {
        return postAjax( {
            action: 'bmspay_3ds_refresh_token',
            nonce: settings.threeds.refreshTokenNonce
        } ).then( function ( response ) {
            return response.json();
        } ).then( function ( json ) {
            if ( json && json.success && json.data && json.data.apiKey && json.data.token ) {
                settings.threeds.apiKey = json.data.apiKey;
                settings.threeds.token = json.data.token;
                return;
            }
            throw ( json && json.data && json.data.message ) || __( 'Could not refresh the 3D Secure credentials.', TEXT_DOMAIN );
        } );
    }

    function openModal() {
        var overlay = document.createElement( 'div' );
        overlay.className = 'bmspay-3ds-overlay';
        overlay.setAttribute( 'role', 'dialog' );
        overlay.setAttribute( 'aria-modal', 'true' );
        overlay.setAttribute( 'aria-label', __( '3D Secure verification', TEXT_DOMAIN ) );
        overlay.innerHTML =
            '<div class="bmspay-3ds-dialog">' +
                '<p class="bmspay-3ds-title"></p>' +
                '<div class="bmspay-3ds-frame"><p class="bmspay-3ds-loading"></p></div>' +
                '<p class="bmspay-3ds-hint"></p>' +
            '</div>';
        overlay.querySelector( '.bmspay-3ds-title' ).textContent = __( '3D Secure verification', TEXT_DOMAIN );
        overlay.querySelector( '.bmspay-3ds-loading' ).textContent = __( 'Processing security verification…', TEXT_DOMAIN );
        overlay.querySelector( '.bmspay-3ds-hint' ).textContent = __( 'Please do not close this window.', TEXT_DOMAIN );
        document.body.appendChild( overlay );
        return overlay;
    }

    /**
     * Run 3DS for a new card. Resolves with the SDK response, rejects with a message.
     */
    function runThreeDS( card, billing, amount, isRetry ) {
        if ( typeof window.ThreeDS !== 'function' ) {
            serverLog( 'error', '3DS: SDK not loaded' );
            return Promise.reject( __( '3D Secure verification could not start. Please reload the page and try again.', TEXT_DOMAIN ) );
        }

        var config = settings.threeds;
        var formId = 'bmspay-blocks-3ds-form';
        var iframeId = 'bmspay-blocks-3ds-' + Date.now();
        var lastFour = card.number.slice( -4 );
        var clientTransactionId = generateClientTransactionId();

        var existing = document.getElementById( formId );
        if ( existing ) {
            existing.remove();
        }

        var form = document.createElement( 'form' );
        form.id = formId;
        form.style.display = 'none';
        var fields = {
            amount: amount,
            pan: card.number,
            month: card.month,
            year: card.year,
            cvv: card.cvc,
            cardHolderName: ( ( billing.first_name || '' ) + ' ' + ( billing.last_name || '' ) ).trim(),
            email: billing.email || '',
            billingLine1: billing.address_1 || '',
            billingCity: billing.city || '',
            billingState: billing.state || '',
            billingPostCode: billing.postcode || '',
            billingCountry: COUNTRY_CODES[ String( billing.country || '' ).toUpperCase() ] || '840'
        };
        Object.keys( fields ).forEach( function ( key ) {
            var input = document.createElement( 'input' );
            input.type = 'hidden';
            input.value = fields[ key ];
            input.setAttribute( 'data-threeds', key );
            form.appendChild( input );
        } );
        document.body.appendChild( form );

        var overlay = openModal();
        var iframe = document.createElement( 'iframe' );
        iframe.id = iframeId;
        iframe.name = iframeId;
        iframe.title = __( '3D Secure verification', TEXT_DOMAIN );
        iframe.onload = function () {
            var loading = overlay.querySelector( '.bmspay-3ds-loading' );
            if ( loading ) {
                loading.remove();
            }
        };
        overlay.querySelector( '.bmspay-3ds-frame' ).appendChild( iframe );

        var timer = null;

        function cleanup() {
            window.clearTimeout( timer );
            form.remove();
            overlay.remove();
            window.tds = undefined;
        }

        serverLog( 'debug', '3DS: verify started — card=****' + lastFour + ' amount=' + amount + ' clientTxnId=' + clientTransactionId + ( isRetry ? ' (retry)' : '' ) );

        return new Promise( function ( resolve, reject ) {
            // A challenge can take the cardholder a while; this only catches an SDK that never answers.
            timer = window.setTimeout( function () {
                serverLog( 'error', '3DS: no answer from the SDK after ' + ( THREEDS_TIMEOUT_MS / 1000 ) + 's — card=****' + lastFour );
                cleanup();
                reject( __( '3D Secure verification timed out. Please try again.', TEXT_DOMAIN ) );
            }, THREEDS_TIMEOUT_MS );

            try {
                startVerify( resolve, reject );
            } catch ( e ) {
                serverLog( 'error', '3DS: SDK threw — ' + String( e && e.message ? e.message : e ).substring( 0, 200 ) );
                cleanup();
                reject( __( '3D Secure verification failed. Please try again.', TEXT_DOMAIN ) );
            }
        } );

        function startVerify( resolve, reject ) {
            window.tds = new window.ThreeDS( formId, config.apiKey, config.token, {
                endpoint: config.endpoint,
                autoSubmit: false,
                showChallenge: true,
                popup: false,
                iframeId: iframeId,
                forcedTimeOut: '10',
                challengeWindowSize: '02',
                clientTransactionId: clientTransactionId
            } );

            window.tds.verify(
                function ( response ) {
                    if ( ! response || ( response.status !== 'Y' && response.status !== 'A' ) ) {
                        var status = response && response.status ? response.status : 'unknown';
                        serverLog( 'warning', '3DS: verify callback — status=' + status + ' card=****' + lastFour );
                        cleanup();
                        var detail = response && response.transStatusReasonDetail ? ': ' + response.transStatusReasonDetail : ' (Status: ' + status + ')';
                        reject( __( '3D Secure Verification Failed', TEXT_DOMAIN ) + detail );
                        return;
                    }

                    serverLog( 'debug', '3DS: verify callback — status=' + response.status + ' card=****' + lastFour );
                    if ( window.tds && window.tds.threeDsTransactionId ) {
                        response.threeDsTransactionId = window.tds.threeDsTransactionId;
                    }
                    cleanup();
                    resolve( response );
                },
                function ( error ) {
                    var errorObj = error;
                    var message = '';

                    if ( typeof error === 'string' ) {
                        try {
                            errorObj = JSON.parse( error );
                        } catch ( e ) {
                            message = error.trim();
                        }
                    }
                    if ( ! message && errorObj && typeof errorObj === 'object' ) {
                        message = errorObj.error || errorObj.message || '';
                    }
                    message = typeof message === 'string' ? message : JSON.stringify( message );

                    // Emitted by the SDK's polling loop; not a terminal error (see bmspay-checkout.js).
                    if ( message.indexOf( 'No result found for transaction as yet' ) === 0 ) {
                        return;
                    }

                    cleanup();

                    if ( ! isRetry && is401Error( errorObj, message ) ) {
                        serverLog( 'warning', '3DS: 401 detected, refreshing token — card=****' + lastFour );
                        refreshThreeDsToken().then( function () {
                            return runThreeDS( card, billing, amount, true );
                        } ).then( resolve, reject );
                        return;
                    }

                    serverLog( 'error', '3DS: error callback — ' + ( message || 'no message' ).substring( 0, 200 ) + ' card=****' + lastFour );
                    reject( message || __( '3D Secure verification failed. Please try again.', TEXT_DOMAIN ) );
                },
                {
                    amount: amount,
                    currency: config.currency || '840'
                }
            );
        }
    }

    /* ------------------------------------------------------------------ */
    /* Payment method component                                            */
    /* ------------------------------------------------------------------ */

    function Field( props ) {
        return el(
            'div',
            { className: 'wc-block-components-text-input bmspay-blocks-field is-active' },
            el( 'input', {
                id: props.id,
                type: 'text',
                inputMode: 'numeric',
                autoComplete: props.autoComplete,
                value: props.value,
                placeholder: props.placeholder,
                'aria-label': props.label,
                onChange: function ( event ) {
                    props.onChange( props.format ? props.format( event.target.value ) : event.target.value );
                }
            } ),
            el( 'label', { htmlFor: props.id }, props.label )
        );
    }

    /**
     * Google Pay and Apple Pay buttons (bmspay-wallets.js), above the card fields.
     * Hidden until at least one wallet is available on this device.
     */
    function WalletButtons( props ) {
        var slot = useRef( null );
        var visibleState = useState( false );

        // The handlers change on every render; the buttons call the latest ones.
        var handlers = useRef( props );
        handlers.current = props;

        useEffect( function () {
            if ( ! slot.current || ! window.BmspayWallets ) {
                return;
            }
            var mounted = window.BmspayWallets.mount( slot.current, {
                config: settings.wallets,
                context: 'blocks',
                getTotal: function () {
                    return handlers.current.getTotal();
                },
                canStart: function () {
                    return handlers.current.canStart();
                },
                pay: function ( wallet, token, total ) {
                    return handlers.current.pay( wallet, token, total );
                },
                onError: function ( message ) {
                    handlers.current.onError( message );
                },
                onMounted: function ( count ) {
                    visibleState[ 1 ]( count > 0 );
                }
            } );
            return mounted.destroy;
        }, [] );

        return el(
            'div',
            { className: 'bmspay-wallets', hidden: ! visibleState[ 0 ] },
            el( 'div', { className: 'bmspay-wallets-buttons', ref: slot } ),
            el( 'p', { className: 'bmspay-wallets-separator' }, el( 'span', null, settings.wallets.i18n.or ) )
        );
    }

    /**
     * Whether the checkout fields are valid; shows their errors when not.
     * Checked before opening a wallet sheet, so the customer is not asked to
     * approve a payment for an order that cannot be placed yet.
     */
    function checkoutFieldsAreValid() {
        var blocksDataStore = window.wc.wcBlocksData;
        if ( ! blocksDataStore || ! blocksDataStore.VALIDATION_STORE_KEY ) {
            return true;
        }
        if ( window.wp.data.select( blocksDataStore.VALIDATION_STORE_KEY ).hasValidationErrors() ) {
            window.wp.data.dispatch( blocksDataStore.VALIDATION_STORE_KEY ).showAllValidationErrors();
            return false;
        }
        return true;
    }

    /**
     * New-card form. A saved card is chosen from the Checkout Block's own list,
     * which replaces this component, and "save payment information" is the
     * block's own checkbox (supports.showSaveOption): both reach the gateway
     * through bmspay_store_api_map_payment_data().
     */
    function PaymentForm( props ) {
        var eventRegistration = props.eventRegistration;
        var emitResponse = props.emitResponse;

        var numberState = useState( '' );
        var expiryState = useState( '' );
        var cvcState = useState( '' );

        // onPaymentSetup is registered once; it reads the latest values from here.
        var latest = useRef( {} );
        latest.current = {
            number: numberState[ 0 ],
            expiry: expiryState[ 0 ],
            cvc: cvcState[ 0 ],
            billing: props.billing
        };

        var pendingWallet = useRef( null );

        function settleWallet( succeeded ) {
            var pending = pendingWallet.current;
            if ( ! pending ) {
                return;
            }
            pendingWallet.current = null;
            pending.unsubscribe();
            window.clearTimeout( pending.timer );
            if ( succeeded ) {
                pending.resolve();
            } else {
                pending.reject( '' );
            }
        }

        function totalReady( checkout ) {
            return ! updatesInFlight && ! methodUpdateFailed
                && ( reportedMethod === null || reportedMethod === GATEWAY_ID )
                && ! ( checkout.isCalculating && checkout.isCalculating() );
        }

        function retryMethodUpdate() {
            if ( methodUpdateFailed && ! updatesInFlight && reportedMethod === GATEWAY_ID ) {
                reportedMethod = null;
                reportActiveMethod();
            }
            return methodUpdate;
        }

        // Wallet sheets must open in the click handler. Wait for a fresh click
        // instead of opening with the old total while WooCommerce updates fees.
        function canStartWallet() {
            var checkout = window.wp.data.select( window.wc.wcBlocksData.CHECKOUT_STORE_KEY );
            if ( ! totalReady( checkout ) ) {
                showWalletError( settings.wallets.i18n.invalidTotal );
                retryMethodUpdate();
                return false;
            }
            return ! pendingWallet.current && checkout.isIdle() && checkoutFieldsAreValid();
        }

        function payWithWallet( wallet, token, total ) {
            return new Promise( function ( resolve, reject ) {
                if ( ! canStartWallet() || Number( total ) !== currentCartTotal( latest.current.billing ) ) {
                    reject( settings.wallets.i18n.invalidTotal );
                    return;
                }

                var store = window.wc.wcBlocksData.CHECKOUT_STORE_KEY;
                var pending = { wallet: wallet, token: token, total: total, resolve: resolve, reject: reject };
                pendingWallet.current = pending;

                // onSubmit may enter before_processing and abort synchronously.
                function observeCheckout() {
                    if ( pendingWallet.current !== pending ) {
                        return;
                    }
                    var checkout = window.wp.data.select( store );
                    if ( checkout.isBeforeProcessing() || checkout.isProcessing() || checkout.isAfterProcessing() ) {
                        pending.started = true;
                    } else if ( pending.started && checkout.isIdle() ) {
                        settleWallet( false );
                    }
                }

                pending.unsubscribe = window.wp.data.subscribe( observeCheckout, store );
                pending.timer = window.setTimeout( function () {
                    if ( pendingWallet.current === pending && ! pending.started ) {
                        settleWallet( false );
                    }
                }, 3000 );
                try {
                    props.onSubmit();
                    observeCheckout();
                } catch ( error ) {
                    settleWallet( false );
                    showWalletError( settings.wallets.i18n.failed );
                }
            } );
        }

        function showWalletError( message ) {
            window.wp.data.dispatch( 'core/notices' ).createErrorNotice( message, {
                context: emitResponse.noticeContexts.PAYMENTS,
                id: 'bmspay-wallet-error'
            } );
        }

        useEffect( function () {
            var unsubscribeSuccess = eventRegistration.onCheckoutSuccess( function () {
                settleWallet( true );
                return true;
            } );
            var unsubscribeFail = eventRegistration.onCheckoutFail( function () {
                settleWallet( false );
                return true;
            } );
            return function () {
                unsubscribeSuccess();
                unsubscribeFail();
                settleWallet( false );
            };
        }, [ eventRegistration.onCheckoutSuccess, eventRegistration.onCheckoutFail ] );

        useEffect( function () {
            return eventRegistration.onPaymentSetup( function () {
                var state = latest.current;
                var responseTypes = emitResponse.responseTypes;

                function fail( message ) {
                    return {
                        type: responseTypes.ERROR,
                        message: message,
                        messageContext: emitResponse.noticeContexts.PAYMENTS
                    };
                }

                // Google Pay / Apple Pay: the wallet token replaces the card fields and 3DS.
                if ( pendingWallet.current ) {
                    return {
                        type: responseTypes.SUCCESS,
                        meta: {
                            paymentMethodData: {
                                bmspay_wallet_type: pendingWallet.current.wallet,
                                bmspay_wallet_token: pendingWallet.current.token,
                                bmspay_wallet_total: pendingWallet.current.total
                            }
                        }
                    };
                }

                var number = digitsOnly( state.number );
                var expiry = parseExpiry( state.expiry );
                var cvc = digitsOnly( state.cvc );

                if ( ! isValidCardNumber( number ) ) {
                    return fail( __( 'Please enter a valid card number.', TEXT_DOMAIN ) );
                }
                if ( ! expiry ) {
                    return fail( __( 'Please enter a valid expiry date (MM/YY).', TEXT_DOMAIN ) );
                }
                if ( ! isValidCvc( cvc ) ) {
                    return fail( __( 'Please enter a valid security code (3 or 4 digits).', TEXT_DOMAIN ) );
                }

                var paymentMethodData = {};
                paymentMethodData[ GATEWAY_ID + '-card-number' ] = number;
                paymentMethodData[ GATEWAY_ID + '-card-expiry' ] = expiry.month + '/' + expiry.year;
                paymentMethodData[ GATEWAY_ID + '-card-cvc' ] = cvc;

                if ( ! settings.threeds ) {
                    return { type: responseTypes.SUCCESS, meta: { paymentMethodData: paymentMethodData } };
                }

                var card = { number: number, month: expiry.month, year: expiry.year, cvc: cvc };

                // A failed refresh gets one retry before the 3DS challenge.
                return methodUpdate.then( retryMethodUpdate ).then( function () {
                    var checkout = window.wp.data.select( window.wc.wcBlocksData.CHECKOUT_STORE_KEY );
                    if ( ! totalReady( checkout ) ) {
                        return Promise.reject( __( 'The order total is not available yet. Please wait a moment and try again.', TEXT_DOMAIN ) );
                    }
                    return runThreeDS( card, state.billing.billingAddress || {}, currentCartTotal( state.billing ), false );
                } ).then(
                    function ( response ) {
                        // Base64 so the JSON survives the Store API's wc_clean() untouched
                        // (it strips %xx sequences); decoded by bmspay_store_api_map_payment_data().
                        paymentMethodData.threeds_response_b64 = toBase64( JSON.stringify( response ) );
                        return { type: responseTypes.SUCCESS, meta: { paymentMethodData: paymentMethodData } };
                    },
                    function ( message ) {
                        return fail( String( message ) );
                    }
                );
            } );
        }, [ eventRegistration.onPaymentSetup, emitResponse.responseTypes, emitResponse.noticeContexts ] );

        return el(
            'div',
            { className: 'bmspay-blocks-payment' },
            settings.description ? el( 'p', { className: 'bmspay-blocks-description' }, decodeEntities( settings.description ) ) : null,
            settings.wallets ? el( WalletButtons, {
                getTotal: function () {
                    return currentCartTotal( latest.current.billing );
                },
                canStart: canStartWallet,
                pay: payWithWallet,
                onError: showWalletError
            } ) : null,
            el( Field, {
                id: GATEWAY_ID + '-card-number',
                label: __( 'Card number', TEXT_DOMAIN ),
                autoComplete: 'cc-number',
                placeholder: '•••• •••• •••• ••••',
                value: numberState[ 0 ],
                onChange: numberState[ 1 ],
                format: formatCardNumber
            } ),
            el(
                'div',
                { className: 'bmspay-blocks-row' },
                el( Field, {
                    id: GATEWAY_ID + '-card-expiry',
                    label: __( 'Expiry (MM/YY)', TEXT_DOMAIN ),
                    autoComplete: 'cc-exp',
                    placeholder: 'MM/YY',
                    value: expiryState[ 0 ],
                    onChange: expiryState[ 1 ],
                    format: formatExpiry
                } ),
                el( Field, {
                    id: GATEWAY_ID + '-card-cvc',
                    label: __( 'Card code', TEXT_DOMAIN ),
                    autoComplete: 'cc-csc',
                    placeholder: 'CVC',
                    value: cvcState[ 0 ],
                    onChange: cvcState[ 1 ],
                    format: function ( value ) {
                        return digitsOnly( value ).slice( 0, 4 );
                    }
                } )
            )
        );
    }

    function EditPreview() {
        return el( 'p', null, __( 'The card form is shown to customers at checkout.', TEXT_DOMAIN ) );
    }

    /**
     * Payment method title with the accepted card brands.
     */
    function Label() {
        var icons = settings.icons || [];
        return el(
            'span',
            { className: 'bmspay-blocks-label' },
            el( 'span', null, title ),
            icons.length ? el(
                'span',
                { className: 'bmspay-blocks-icons' },
                icons.map( function ( icon ) {
                    return el( 'img', { key: icon.id, src: icon.src, alt: icon.alt, width: 40, height: 25, loading: 'lazy' } );
                } )
            ) : null
        );
    }

    registry.registerPaymentMethod( {
        name: GATEWAY_ID,
        label: el( Label ),
        ariaLabel: title,
        content: el( PaymentForm ),
        edit: el( EditPreview ),
        canMakePayment: function () {
            return true;
        },
        supports: {
            features: settings.supports || [ 'products' ],
            showSavedCards: true,
            showSaveOption: !! settings.canSaveCard
        }
    } );

    /* ------------------------------------------------------------------ */
    /* Surcharge and card difference                                       */
    /* ------------------------------------------------------------------ */

    var blocksCheckout = window.wc.blocksCheckout;
    var blocksData = window.wc.wcBlocksData;
    var plugins = window.wp.plugins;

    // The fee lines go in the totals, above the Total (the discounts slot, right after the
    // subtotal). Older WooCommerce versions without that slot list them under the Total.
    var ChargesSlot = blocksCheckout && ( blocksCheckout.ExperimentalDiscountsMeta || blocksCheckout.ExperimentalOrderMeta );

    if ( ! blocksCheckout || ! ChargesSlot || ! blocksCheckout.extensionCartUpdate || ! blocksData || ! plugins ) {
        return;
    }

    var useSelect = window.wp.data.useSelect;
    var priceFormat = window.wc.priceFormat;

    /**
     * Tells the server which payment method is selected, so the cart totals
     * include the surcharge and card difference only when paying with Blackstone.
     * Watches the payment store directly: it must not depend on any inner block
     * the merchant may have removed from the Checkout Block.
     */
    var reportedMethod = null;

    function reportActiveMethod() {
        var active = window.wp.data.select( blocksData.PAYMENT_STORE_KEY ).getActivePaymentMethod() || '';
        if ( active === reportedMethod || ( ! active && reportedMethod === null ) ) {
            return;
        }
        reportedMethod = active;
        updatesInFlight++;
        // Serialize the writes to WooCommerce's session as well as the UI updates.
        methodUpdate = methodUpdate.then( function () {
            return blocksCheckout.extensionCartUpdate( {
                namespace: STORE_NAMESPACE,
                data: { payment_method: active }
            } );
        } ).then( function () {
            methodUpdateFailed = false;
        }, function () {
            methodUpdateFailed = true;
        } ).finally( function () {
            updatesInFlight--;
        } );
    }

    if ( document.querySelector( '.wp-block-woocommerce-checkout' ) ) {
        window.wp.data.subscribe( reportActiveMethod, blocksData.PAYMENT_STORE_KEY );
        reportActiveMethod();
    }

    /**
     * Lists the surcharge and card difference in the order totals.
     *
     * In the Cart Block no method is selected yet, but the total still carries the
     * fees while the session remembers Blackstone from an earlier checkout visit:
     * the lines are listed whenever the server reports them, so the total adds up.
     */
    function ChargeLines( props ) {
        var isCheckout = props.context === 'woocommerce/checkout';
        var activeMethod = useSelect( function ( select ) {
            return select( blocksData.PAYMENT_STORE_KEY ).getActivePaymentMethod();
        }, [] );

        var data = props.extensions && props.extensions[ STORE_NAMESPACE ];
        var showLines = isCheckout ? activeMethod === GATEWAY_ID : true;
        var lines = showLines && data && data.lines ? data.lines : [];

        if ( ! lines.length ) {
            return null;
        }

        var currency = priceFormat.getCurrencyFromPriceResponse( props.cart.cartTotals );

        return el(
            'div',
            { className: 'bmspay-blocks-charges' },
            lines.map( function ( line, index ) {
                var label = decodeEntities( line.label ) + ' (' + line.percent + '%)';
                if ( blocksCheckout.TotalsItem ) {
                    return el( blocksCheckout.TotalsItem, {
                        key: 'bmspay-charge-' + index,
                        className: 'bmspay-blocks-charge',
                        currency: currency,
                        label: label,
                        value: parseInt( line.amount, 10 )
                    } );
                }
                return el( 'div', { key: 'bmspay-charge-' + index, className: 'bmspay-blocks-charge' }, label + ': ' + priceFormat.formatPrice( line.amount, currency ) );
            } )
        );
    }

    plugins.registerPlugin( 'bmspay-blackstone-charges', {
        scope: 'woocommerce-checkout',
        render: function () {
            return el( ChargesSlot, null, el( ChargeLines ) );
        }
    } );
} )();
