/**
 * WaitCast → Locations → General → Weather (#225): find a place by name.
 *
 * The card asks `GET waitcast/v1/weather/places?name=` with the REST nonce
 * and lists what it answers, each place a button; picking one fills the
 * place, the latitude and the longitude, which stay editable and are saved
 * with the location's form. The strings live in the card's data attributes.
 * Without this script the fields are typed by hand.
 */
( function ( root ) {
	'use strict';

	/**
	 * Wire the card.
	 *
	 * @param {Window} win The window.
	 * @return {{search: function(string): Promise<number>}|null} The controls, or null without the card.
	 */
	function init( win ) {
		var doc = win.document;
		var card = doc.querySelector( '[data-wc-weather]' );
		if ( ! card || typeof win.fetch !== 'function' ) {
			return null;
		}
		var url = card.getAttribute( 'data-wc-weather' );
		var nonce = card.getAttribute( 'data-wc-weather-nonce' ) || '';
		var query = card.querySelector( '[data-wc-weather-query]' );
		var find = card.querySelector( '[data-wc-weather-find]' );
		var status = card.querySelector( '[data-wc-weather-status]' );
		var list = card.querySelector( '[data-wc-weather-results]' );

		function say( key ) {
			if ( status ) {
				status.textContent = key ? status.getAttribute( 'data-' + key ) || '' : '';
			}
		}

		function field( name ) {
			return card.querySelector( '[data-wc-weather-field="' + name + '"]' );
		}

		function pick( place ) {
			[ 'label', 'latitude', 'longitude' ].forEach( function ( name ) {
				var input = field( name );
				if ( input ) {
					input.value = place[ name ];
					input.removeAttribute( 'aria-invalid' );
				}
			} );
			list.replaceChildren();
			list.hidden = true;
			say( 'picked' );
		}

		function show( places ) {
			list.replaceChildren();
			places.forEach( function ( place ) {
				var item = doc.createElement( 'li' );
				var button = doc.createElement( 'button' );
				button.type = 'button';
				button.className = 'wc-weather-result';
				button.textContent = place.label + ' (' + place.latitude + ', ' + place.longitude + ')';
				button.addEventListener( 'click', function () {
					pick( place );
				} );
				item.appendChild( button );
				list.appendChild( item );
			} );
			list.hidden = ! places.length;
		}

		function search( name ) {
			name = String( name || '' ).trim();
			if ( ! name ) {
				return Promise.resolve( 0 );
			}
			say( 'searching' );
			var address = url + ( url.indexOf( '?' ) === -1 ? '?' : '&' ) + 'name=' + encodeURIComponent( name ) + '&_locale=user';
			return win.fetch( address, {
				credentials: 'same-origin',
				headers: { Accept: 'application/json', 'X-WP-Nonce': nonce },
			} ).then( function ( response ) {
				if ( ! response.ok ) {
					throw new Error( 'search' );
				}
				return response.json();
			} ).then( function ( data ) {
				var places = data && Array.isArray( data.places ) ? data.places : [];
				show( places );
				say( places.length ? '' : 'none' );
				return places.length;
			} ).catch( function () {
				show( [] );
				say( 'failed' );
				return -1;
			} );
		}

		if ( find ) {
			find.addEventListener( 'click', function () {
				search( query ? query.value : '' );
			} );
		}
		if ( query ) {
			query.addEventListener( 'keydown', function ( event ) {
				if ( 'Enter' === event.key ) {
					event.preventDefault();
					search( query.value );
				}
			} );
		}
		return { search: search };
	}

	if ( typeof module === 'object' && module.exports ) {
		module.exports = { init: init };
		return;
	}

	if ( 'loading' === root.document.readyState ) {
		root.document.addEventListener( 'DOMContentLoaded', function () {
			init( root );
		} );
	} else {
		init( root );
	}
}( typeof window !== 'undefined' ? window : this ) );
