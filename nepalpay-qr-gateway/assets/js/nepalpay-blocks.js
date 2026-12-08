/**
 * WooCommerce Checkout Blocks integration for NEPALPAY Dynamic QR.
 */
(function () {
    'use strict';

    if (!window.wc || !window.wc.wcBlocksRegistry || !window.wc.wcSettings || !window.wp || !window.wp.element) {
        return;
    }

    var registerPaymentMethod = window.wc.wcBlocksRegistry.registerPaymentMethod;
    var getSetting = window.wc.wcSettings.getSetting;
    var createElement = window.wp.element.createElement;
    var useEffect = window.wp.element.useEffect;
    var decodeEntities = window.wp.htmlEntities.decodeEntities;

    var settings = getSetting('nepalpay_qr_data', {});
    var title = decodeEntities(settings.title || 'NEPALPAY QR');
    var description = decodeEntities(settings.description || '');

    var Label = function () {
        var children = [createElement('span', { key: 'label', style: { fontWeight: 600 } }, title)];
        if (settings.logoUrl) {
            children.push(
                createElement('img', {
                    key: 'logo',
                    src: settings.logoUrl,
                    alt: title,
                    style: { height: '32px', width: 'auto', marginLeft: '10px', verticalAlign: 'middle' }
                })
            );
        }
        return createElement('span', { style: { display: 'inline-flex', alignItems: 'center' } }, children);
    };

    var Content = function (props) {
        var eventRegistration = props && props.eventRegistration;
        var emitResponse = props && props.emitResponse;

        if (useEffect && eventRegistration) {
            useEffect(function () {
                var unsubSetup = null;
                var unsubSuccess = null;

                if (typeof eventRegistration.onPaymentSetup === 'function') {
                    unsubSetup = eventRegistration.onPaymentSetup(function () {
                        var isMobile = (typeof window !== 'undefined' && window.innerWidth) ? window.innerWidth <= 768 : false;
                        var usePopup = window.NepalpayQRCheckout
                            && typeof window.NepalpayQRCheckout.shouldUsePopupMode === 'function'
                            && typeof window.NepalpayQRCheckout.openOrderModal === 'function'
                            && window.NepalpayQRCheckout.shouldUsePopupMode(window.NepalpayQRModalConfig, window.innerWidth);
                        if (usePopup && emitResponse && emitResponse.responseTypes) {
                            return {
                                type: emitResponse.responseTypes.SUCCESS,
                                meta: {
                                    paymentMethodData: {
                                        nepalpay_qr_popup: '1',
                                        nepalpay_qr_mobile: isMobile ? '1' : '0'
                                    }
                                }
                            };
                        }
                        if (emitResponse && emitResponse.responseTypes) {
                            return {
                                type: emitResponse.responseTypes.SUCCESS,
                                meta: {
                                    paymentMethodData: {
                                        nepalpay_qr_popup: '0',
                                        nepalpay_qr_mobile: isMobile ? '1' : '0'
                                    }
                                }
                            };
                        }
                        return true;
                    });
                }

                if (typeof eventRegistration.onCheckoutSuccess === 'function') {
                    unsubSuccess = eventRegistration.onCheckoutSuccess(function (checkoutData) {
                        var redirectUrl = checkoutData && checkoutData.redirectUrl;
                        if (redirectUrl
                            && window.NepalpayQRCheckout
                            && typeof window.NepalpayQRCheckout.parsePopupHash === 'function'
                            && typeof window.NepalpayQRCheckout.openOrderModal === 'function'
                        ) {
                            var parsed = window.NepalpayQRCheckout.parsePopupHash(redirectUrl);
                            if (parsed) {
                                window.NepalpayQRCheckout.openOrderModal(parsed.orderId, parsed.orderKey);
                            }
                        }
                        return true;
                    });
                }

                return function () {
                    if (typeof unsubSetup === 'function') unsubSetup();
                    if (typeof unsubSuccess === 'function') unsubSuccess();
                };
            }, [eventRegistration, emitResponse]);
        }

        return createElement('div', null, description);
    };

    var Edit = function () {
        return createElement('div', null, description);
    };

    registerPaymentMethod({
        name: 'nepalpay_qr',
        label: createElement(Label, null),
        content: createElement(Content, null),
        edit: createElement(Edit, null),
        canMakePayment: function () { return true; },
        ariaLabel: title,
        supports: {
            features: settings.supports || ['products']
        }
    });
})();
