/**
 * MAXFI widget on the WooCommerce order-pay page.
 *
 * The payment session is created by the store server (admin-ajax, secret key stays on
 * the server); this script only knows the publishable key. The order is confirmed by
 * the signed MAXFI webhook or the status check, not by this script.
 */
( function () {
	'use strict';
	var cfg = window.maxfiWidget || {};
	var button = document.getElementById( 'maxfi-widget-pay' );
	var errorBox = document.getElementById( 'maxfi-widget-error' );
	if ( ! button || typeof window.Maxfi !== 'function' || ! cfg.publishableKey ) {
		return;
	}
	function showError() {
		if ( errorBox ) {
			errorBox.textContent = cfg.i18n && cfg.i18n.error ? cfg.i18n.error : 'Error';
			errorBox.style.display = 'block';
		}
	}
	function open() {
		if ( errorBox ) {
			errorBox.style.display = 'none';
		}
		var maxfi = new window.Maxfi( cfg.publishableKey );
		maxfi.openCheckout( {
			sessionUrl: cfg.sessionUrl,
			onSuccess: function () {
				window.location.href = cfg.returnUrl;
			},
			onError: showError
		} );
	}
	button.addEventListener( 'click', open );
	open();
} )();
