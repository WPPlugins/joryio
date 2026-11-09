/**
 * Joryio - the block cart and checkout notice for a coupon code from a Joryio
 * apply link (plugin 1.6.29).
 *
 * The Store API cart carries `extensions.joryio.coupon_notice` while a code
 * from the link waits for the shopper's email (a personal code), was refused,
 * or was just applied. This shows it as a notice in the block cart / checkout,
 * once per state, and removes it when there is nothing to say. The classic
 * cart and checkout show WooCommerce's own notices instead; this does nothing
 * there.
 */
(function () {
    'use strict';
    var wpData = window.wp && window.wp.data;
    if (!wpData || typeof wpData.subscribe !== 'function') {
        return;
    }
    var NOTICE_ID = 'joryio-coupon';
    var CONTEXTS = ['wc/checkout', 'wc/cart'];
    var lastKey = null;

    function cartStore() {
        try {
            return wpData.select('wc/store/cart');
        } catch (e) {
            return null;
        }
    }

    function seen(key) {
        try {
            return window.sessionStorage.getItem('joryio_coupon_notice') === key;
        } catch (e) {
            return false;
        }
    }

    function remember(key) {
        try {
            window.sessionStorage.setItem('joryio_coupon_notice', key);
        } catch (e) {
            // Private mode: the notice may show again on the next page.
        }
    }

    function clear(notices) {
        CONTEXTS.forEach(function (context) {
            notices.removeNotice(NOTICE_ID, context);
        });
    }

    function update() {
        var store = cartStore();
        if (!store || typeof store.getCartData !== 'function') {
            return;
        }
        var cart = store.getCartData();
        var ext = cart && cart.extensions && cart.extensions.joryio;
        var notice = ext && ext.coupon_notice;
        var key = notice && notice.key ? String(notice.key) : '';
        if (key === lastKey) {
            return;
        }
        lastKey = key;
        var notices = wpData.dispatch('core/notices');
        if (!notices) {
            return;
        }
        clear(notices);
        if (!notice || !notice.message) {
            return;
        }
        // "Applied" is said once; the waiting / refused states stay on screen
        // while they hold.
        if (notice.status === 'apply') {
            if (seen(key)) {
                return;
            }
            remember(key);
        }
        // Already on the page as one of WooCommerce's notices (said on a page load).
        var shown = document.querySelectorAll('.woocommerce-info, .woocommerce-error, .woocommerce-message, .wc-block-components-notice-banner');
        for (var i = 0; i < shown.length; i++) {
            if ((shown[i].textContent || '').indexOf(String(notice.message)) !== -1) {
                return;
            }
        }
        var status = notice.status === 'apply' ? 'success' : (notice.status === 'needs_email' ? 'info' : 'warning');
        var context = document.querySelector('.wp-block-woocommerce-checkout') ? 'wc/checkout' : 'wc/cart';
        notices.createNotice(status, String(notice.message), {
            id: NOTICE_ID,
            context: context,
            isDismissible: true
        });
    }

    wpData.subscribe(update);
}());
