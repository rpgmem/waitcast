/**
 * WaitCast → Devices → an issuer → Printing (#605): the Print test and
 * Test tables buttons (#610).
 *
 * A button asks the issuer to print its paper (`data-wc-print-test-button`:
 * `ticket` or `tables`) through
 * `devices/<id>/print-test` (`waitcastPrintTest`: the REST root and nonce),
 * then reads the same route every few seconds while the request waits, and
 * shows what the issuer reported. Whether it may ask, and why not, comes
 * from the site; this script adds one reason of its own: the issuer form
 * has changes not saved yet, and the test prints with the saved settings.
 * The strings live in the card.
 */
( function ( root ) {
	'use strict';

	/**
	 * How often a waiting request is read again, in milliseconds.
	 */
	var POLL = 3000;

	/**
	 * A form's fields as one string, to tell whether anything changed.
	 *
	 * @param {HTMLFormElement} form The form.
	 * @param {Window}          win  The window.
	 * @return {string} The fields.
	 */
	function snapshot( form, win ) {
		var parts = [];
		new win.FormData( form ).forEach( function ( value, key ) {
			parts.push( key + '=' + ( 'string' === typeof value ? value : '' ) );
		} );
		return parts.join( '&' );
	}

	/**
	 * Wire the card.
	 *
	 * @param {Window} win The window.
	 * @return {?{ask: function(): Promise, read: function(): Promise, dirty: function(): boolean}} The controls, or null without the card.
	 */
	function init( win ) {
		var doc = win.document;
		var card = doc.querySelector( '[data-wc-print-test]' );
		var buttons = Array.prototype.slice.call( doc.querySelectorAll( '[data-wc-print-test-button]' ) );
		if ( ! card || ! buttons.length ) {
			return null;
		}
		var rest = win.waitcastPrintTest || {};
		var id = card.getAttribute( 'data-wc-print-test' ) || '';
		var reasonEl = card.querySelector( '[data-wc-print-test-reason]' );
		var resultEl = card.querySelector( '[data-wc-print-test-result]' );
		var form = doc.getElementById( 'waitcast-issuer' );
		var saved = form ? snapshot( form, win ) : '';
		var server = {
			active: ! buttons[ 0 ].disabled,
			reason: reasonEl ? reasonEl.textContent : '',
			waiting: '1' === card.getAttribute( 'data-wc-print-test-waiting' ),
			paper: card.getAttribute( 'data-wc-print-test-paper' ) || 'ticket',
		};
		var sending = false;

		function dirty() {
			return !! form && snapshot( form, win ) !== saved;
		}

		/**
		 * Draw the button and the reason from the site's answer and the form.
		 */
		function render() {
			var changed = dirty();
			buttons.forEach( function ( button ) {
				var label = button.querySelector( '[data-wc-print-test-label]' );
				var busy = ( server.waiting || sending ) && server.paper === button.getAttribute( 'data-wc-print-test-button' );
				button.disabled = sending || ! server.active || changed;
				if ( label ) {
					label.textContent = ( busy ? card.getAttribute( 'data-wc-print-test-busy' ) : button.getAttribute( 'data-wc-print-test-idle' ) ) || '';
				}
			} );
			var reason = changed && ! server.waiting ? card.getAttribute( 'data-wc-print-test-dirty' ) || '' : server.reason;
			if ( reasonEl ) {
				reasonEl.textContent = reason;
				reasonEl.hidden = '' === reason;
			}
		}

		/**
		 * Show a line under the button.
		 *
		 * @param {string} status `waiting`, `printed`, `failed`, `expired` or empty.
		 * @param {string} text   The line.
		 */
		function say( status, text ) {
			if ( ! resultEl ) {
				return;
			}
			resultEl.className = 'wc-print-test-result' + ( status ? ' is-' + status : '' );
			resultEl.textContent = text || '';
		}

		// Only one read is ever pending: the page's first, or the one a read
		// or an ask leaves, and the button is off while a request waits.
		function schedule() {
			if ( server.waiting ) {
				win.setTimeout( read, POLL );
			}
		}

		/**
		 * Take what the site says of the test.
		 *
		 * @param {Object} view `PrintTest::view()`.
		 */
		function apply( view ) {
			server = {
				active: true === view.active,
				reason: 'string' === typeof view.reason ? view.reason : '',
				waiting: true === view.waiting,
				paper: 'string' === typeof view.paper ? view.paper : 'ticket',
			};
			say( 'string' === typeof view.status ? view.status : '', 'string' === typeof view.message ? view.message : '' );
			render();
			schedule();
		}

		function call( method, paper ) {
			if ( ! rest.root || ! id || 'function' !== typeof win.fetch ) {
				return Promise.reject( new Error( 'no route' ) );
			}
			return win.fetch( rest.root + encodeURIComponent( id ) + '/print-test?_locale=user', {
				method: method,
				credentials: 'same-origin',
				headers: paper ? { Accept: 'application/json', 'X-WP-Nonce': rest.nonce || '', 'Content-Type': 'application/json' } : { Accept: 'application/json', 'X-WP-Nonce': rest.nonce || '' },
				body: paper ? JSON.stringify( { paper: paper } ) : undefined,
			} ).then( function ( response ) {
				return response.json().then( function ( data ) {
					return { ok: response.ok, data: data };
				}, function () {
					return { ok: response.ok, data: null };
				} );
			} );
		}

		/**
		 * Read the test's outcome again.
		 *
		 * @return {Promise} Settles once it was read or failed.
		 */
		function read() {
			return call( 'GET' ).then( function ( answer ) {
				if ( answer.ok && answer.data ) {
					apply( answer.data );
				} else {
					schedule();
				}
			}, schedule );
		}

		/**
		 * Ask the issuer to print a test paper.
		 *
		 * @param {string} paper `ticket` (the default) or `tables`.
		 * @return {Promise} Settles once the site answered.
		 */
		function ask( paper ) {
			paper = 'tables' === paper ? 'tables' : 'ticket';
			if ( buttons[ 0 ].disabled ) {
				return Promise.resolve();
			}
			sending = true;
			server.paper = paper;
			render();
			function refused( message ) {
				sending = false;
				say( 'failed', message || card.getAttribute( 'data-wc-print-test-failed' ) || '' );
				render();
			}
			return call( 'POST', paper ).then( function ( answer ) {
				if ( answer.ok && answer.data ) {
					sending = false;
					apply( answer.data );
					return;
				}
				refused( answer.data && 'string' === typeof answer.data.message ? answer.data.message : '' );
			}, function () {
				refused( '' );
			} );
		}

		buttons.forEach( function ( button ) {
			button.addEventListener( 'click', function ( event ) {
				event.preventDefault();
				ask( button.getAttribute( 'data-wc-print-test-button' ) );
			} );
		} );
		if ( form ) {
			[ 'input', 'change' ].forEach( function ( type ) {
				form.addEventListener( type, render );
			} );
		}
		render();
		schedule();
		return { ask: ask, read: read, dirty: dirty };
	}

	if ( typeof module === 'object' && module.exports ) {
		module.exports = { init: init, snapshot: snapshot, POLL: POLL };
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
