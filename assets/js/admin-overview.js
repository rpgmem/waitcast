/**
 * WaitCast → Overview (#213): refresh the Getting started (#288), Today and
 * Needs a look cards.
 *
 * Every `data-waitcast-live-seconds` while the tab is visible, and at once on
 * a return to it when a refresh is due, the screen asks
 * `GET waitcast/v1/overview` with the REST nonce and puts the partials it
 * answers in place. The server prints them with the same templates as the
 * screen. A failed request keeps what is shown; without this script the
 * screen is simply the one that was opened.
 */
( function ( root ) {
	'use strict';

	/**
	 * Start refreshing the cards.
	 *
	 * @param {Window} win The window.
	 * @return {{refresh: function(): Promise<boolean>, stop: function(): void}|null} The controls, or null without the screen.
	 */
	function init( win ) {
		var doc = win.document;
		var screen = doc.querySelector( '[data-waitcast-live-url]' );
		if ( ! screen || typeof win.fetch !== 'function' ) {
			return null;
		}
		var url = screen.getAttribute( 'data-waitcast-live-url' );
		var nonce = screen.getAttribute( 'data-waitcast-live-nonce' ) || '';
		var seconds = parseInt( screen.getAttribute( 'data-waitcast-live-seconds' ), 10 ) || 30;
		var last = Date.now();
		var busy = false;

		function place( name, html ) {
			var slot = screen.querySelector( '[data-waitcast-live="' + name + '"]' );
			if ( slot && typeof html === 'string' ) {
				slot.innerHTML = html;
			}
		}

		function refresh() {
			if ( busy ) {
				return Promise.resolve( false );
			}
			busy = true;
			last = Date.now();
			return win.fetch( url + ( url.indexOf( '?' ) === -1 ? '?' : '&' ) + '_locale=user', {
				credentials: 'same-origin',
				headers: { Accept: 'application/json', 'X-WP-Nonce': nonce },
			} ).then( function ( response ) {
				if ( ! response.ok ) {
					return false;
				}
				return response.json().then( function ( data ) {
					place( 'setup', data && data.setup );
					place( 'today', data && data.today );
					place( 'attention', data && data.attention );
					return true;
				} );
			} ).catch( function () {
				return false;
			} ).then( function ( done ) {
				busy = false;
				return done;
			} );
		}

		function due() {
			return Date.now() - last >= seconds * 1000;
		}

		var timer = win.setInterval( function () {
			if ( ! doc.hidden && due() ) {
				refresh();
			}
		}, seconds * 1000 );

		function onVisible() {
			if ( ! doc.hidden && due() ) {
				refresh();
			}
		}
		doc.addEventListener( 'visibilitychange', onVisible );

		return {
			refresh: refresh,
			stop: function () {
				win.clearInterval( timer );
				doc.removeEventListener( 'visibilitychange', onVisible );
			},
		};
	}

	if ( typeof module === 'object' && module.exports ) {
		module.exports = { init: init };
		return;
	}

	init( root );
}( typeof window !== 'undefined' ? window : this ) );
