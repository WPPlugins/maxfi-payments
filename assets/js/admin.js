/**
 * "Connect website" and "Disconnect" on the MAXFI settings page.
 */
( function () {
	'use strict';
	var cfg = window.maxfiAdmin || {};
	var t = cfg.i18n || {};
	var connectBtn = document.getElementById( 'maxfi-connect' );
	var disconnectBtn = document.getElementById( 'maxfi-disconnect' );
	var statusBox = document.getElementById( 'maxfi-connect-status' );

	function call( action ) {
		var body = new window.FormData();
		body.append( 'action', action );
		body.append( 'nonce', cfg.nonce );
		return window.fetch( cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body } ).then( function ( r ) {
			return r.json().catch( function () {
				return { success: false, data: {} };
			} );
		} );
	}

	function status( text, isError ) {
		if ( ! statusBox ) {
			return;
		}
		statusBox.textContent = text || '';
		statusBox.style.color = isError ? '#b32d2e' : '';
	}

	function showLink( url ) {
		if ( ! statusBox ) {
			return;
		}
		var a = document.createElement( 'a' );
		a.href = url;
		a.target = '_blank';
		a.rel = 'noopener';
		a.textContent = t.openAgain || 'Open';
		statusBox.appendChild( document.createElement( 'br' ) );
		statusBox.appendChild( a );
	}

	function poll( interval, startedAt ) {
		if ( Date.now() - startedAt > 30 * 60 * 1000 ) {
			status( t.pollTimedOut, true );
			connectBtn.disabled = false;
			return;
		}
		window.setTimeout( function () {
			call( 'maxfi_connect_poll' ).then( function ( res ) {
				var d = res && res.data ? res.data : {};
				if ( res && res.success && 'connected' === d.status ) {
					status( t.connected );
					window.location.reload();
					return;
				}
				if ( res && res.success ) {
					poll( interval, startedAt );
					return;
				}
				status( d.message || t.genericError, true );
				connectBtn.disabled = false;
			} ).catch( function () {
				poll( interval, startedAt );
			} );
		}, interval * 1000 );
	}

	if ( connectBtn ) {
		connectBtn.addEventListener( 'click', function () {
			// Opened synchronously inside the click, otherwise browsers block the tab.
			var tab = window.open( 'about:blank', '_blank' );
			connectBtn.disabled = true;
			status( '' );
			call( 'maxfi_connect_start' ).then( function ( res ) {
				var d = res && res.data ? res.data : {};
				if ( ! res || ! res.success || ! d.approve_url ) {
					if ( tab ) {
						tab.close();
					}
					status( d.message || t.genericError, true );
					connectBtn.disabled = false;
					return;
				}
				if ( tab ) {
					tab.opener = null;
					tab.location.href = d.approve_url;
					status( t.waiting );
				} else {
					status( t.popupBlocked );
				}
				showLink( d.approve_url );
				poll( d.poll_interval || 3, Date.now() );
			} ).catch( function () {
				if ( tab ) {
					tab.close();
				}
				status( t.genericError, true );
				connectBtn.disabled = false;
			} );
		} );
	}

	if ( disconnectBtn ) {
		disconnectBtn.addEventListener( 'click', function () {
			if ( ! window.confirm( t.confirmLeave ) ) {
				return;
			}
			disconnectBtn.disabled = true;
			call( 'maxfi_disconnect' ).then( function () {
				window.location.reload();
			} );
		} );
	}
} )();
