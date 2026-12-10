/**
 * MAXFI payment method for the WooCommerce block checkout.
 *
 * No card fields here: after "Place order" the server creates the MAXFI session and
 * the checkout follows the redirect to the MAXFI payment page (or the widget page).
 */
( function () {
	'use strict';
	var registry = window.wc && window.wc.wcBlocksRegistry;
	var settings = window.wc && window.wc.wcSettings;
	var element = window.wp && window.wp.element;
	var entities = window.wp && window.wp.htmlEntities;
	if ( ! registry || ! settings || ! element ) {
		return;
	}
	var data = settings.getSetting( 'maxfi_data', {} );
	var decode = entities && entities.decodeEntities ? entities.decodeEntities : function ( s ) {
		return s;
	};
	var title = decode( data.title || 'MAXFI' );
	var el = element.createElement;

	var Label = function () {
		var children = [ el( 'span', { key: 't' }, title ) ];
		if ( data.testMode ) {
			children.push(
				el(
					'span',
					{
						key: 'm',
						style: { marginLeft: '8px', padding: '1px 6px', borderRadius: '3px', background: '#fcf0c3', color: '#5a4500', fontSize: '0.8em' }
					},
					decode( data.testLabel || 'Test mode' )
				)
			);
		}
		return el( 'span', null, children );
	};
	var Content = function () {
		return el( 'div', null, decode( data.description || '' ) );
	};

	registry.registerPaymentMethod( {
		name: 'maxfi',
		label: el( Label ),
		content: el( Content ),
		edit: el( Content ),
		canMakePayment: function () {
			return true;
		},
		ariaLabel: title,
		supports: { features: data.supports || [ 'products' ] }
	} );
} )();
