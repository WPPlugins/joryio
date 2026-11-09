/**
 * Joryio cart recovery page (1.6.17): opening a recovery link changes
 * nothing; this script sends the page's form (a POST with a WordPress nonce)
 * once, which restores the cart. Without scripts the "Restore my cart"
 * button does the same. Loaded as a file, never inline.
 */
(function () {
    function send() {
        var form = document.getElementById('joryio-cart-restore-form');
        if (!form || form.getAttribute('data-joryio-sent')) {
            return;
        }
        form.setAttribute('data-joryio-sent', '1');
        form.submit();
    }
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', send);
    } else {
        send();
    }
})();
