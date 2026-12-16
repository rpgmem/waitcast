/**
 * The follow page: one ticket's state, kept fresh (#38).
 *
 * The token is the address's fragment, which the browser never sends, so it
 * reaches the site only in the `X-WaitCast-Ticket` header of `GET follow`.
 * The page asks every POLL_EVERY while it is visible, at once when it comes
 * back into sight, and sends the last ETag, so a 304 changes nothing. A 404
 * means the token names no ticket of today, and the page stops asking.
 * After OFFLINE_AFTER failures in a row it says it has no connection, and
 * keeps the last state on screen.
 *
 * A new call (a new `key`, which a call again also gives) vibrates the
 * phone: through Site PWA's `SitePwa.vibrate()` when the page has its device
 * library, which honours the person's Preferences switch, or the browser's
 * own otherwise. The strings live in the template.
 *
 * Once the service is finished, `survey` says whether to ask for a score
 * (#221): `open` shows the form, which posts to `follow/rating` with the same
 * header, and `sent` the thank-you. A redraw never resets a form being
 * filled in; a 409 (already rated) also ends in the thank-you.
 *
 * A ticket carried to a later day (#349) says so; until that day begins the
 * answer carries the day, already written as the site writes a date, and
 * no estimate.
 */
( function ( root ) {
	'use strict';

	var POLL_EVERY = 5 * 1000;
	var OFFLINE_AFTER = 3;
	var VIBRATION = [ 300, 150, 300, 150, 600 ];

	/**
	 * A format string with its one placeholder replaced.
	 *
	 * @param {string} format The format, with `%d` or `%s`.
	 * @param {*}      value  The value.
	 * @return {string} The text.
	 */
	function format( format, value ) {
		return String( format || '' ).replace( /%[ds]/, String( value ) );
	}

	/**
	 * The token in an address's fragment, or empty.
	 *
	 * @param {string} hash `location.hash`.
	 * @return {string} The token.
	 */
	function tokenOf( hash ) {
		var raw = String( hash || '' ).replace( /^#/, '' );
		try {
			raw = decodeURIComponent( raw );
		} catch {
			return '';
		}
		return /^[A-Za-z0-9_-]{43}$/.test( raw ) ? raw : '';
	}

	/**
	 * The page's controller.
	 *
	 * @param {Object} env              What it runs against.
	 * @param {Object} env.document     The document.
	 * @param {Object} env.window       The window, for the timers, `fetch` and `SitePwa`.
	 * @param {Object} env.config       `waitcastFollow`: `rest`, `rating` and `header`.
	 * @return {Object} Its controls, for the tests.
	 */
	function createFollow( env ) {
		var doc = env.document;
		var win = env.window;
		var config = env.config || {};
		var token = tokenOf( win.location && win.location.hash );
		var etag = '';
		var failures = 0;
		var lastKey = '';
		var timer = null;
		var stopped = false;
		var sent = false;
		var sending = false;

		function part( name ) {
			return doc.querySelector( '[data-wc-follow="' + name + '"]' );
		}

		function show( name, visible ) {
			var node = part( name );
			if ( node ) {
				node.hidden = ! visible;
			}
		}

		function gone() {
			stopped = true;
			clearTimeout( timer );
			show( 'boot', false );
			show( 'ticket', false );
			show( 'calling', false );
			show( 'offline', false );
			show( 'gone', true );
		}

		function vibrate() {
			var api = win.SitePwa;
			if ( api && 'function' === typeof api.vibrate ) {
				api.vibrate( VIBRATION );
				return;
			}
			var nav = win.navigator;
			if ( nav && 'function' === typeof nav.vibrate ) {
				try {
					nav.vibrate( VIBRATION );
				} catch {
					// A browser may refuse before the person has touched the page.
				}
			}
		}

		function text( name, value ) {
			var node = part( name );
			if ( node ) {
				node.textContent = value;
			}
			return node;
		}

		function draw( state ) {
			show( 'boot', false );
			show( 'gone', false );
			show( 'ticket', true );
			text( 'location', state.location || '' );
			text( 'code', state.code || '' );
			text( 'service', state.service || '' );
			doc.querySelectorAll( '[data-wc-state]' ).forEach( function ( node ) {
				node.hidden = node.getAttribute( 'data-wc-state' ) !== state.status;
			} );

			// What the issuing device lets the page show (#332); an older
			// answer without it shows both.
			var shown = state.display || { ahead: true, estimate: true };
			var ahead = part( 'ahead' );
			if ( ahead ) {
				var count = state.ahead || 0;
				ahead.textContent = 0 === count ? ahead.dataset.none : ( 1 === count ? ahead.dataset.one : format( ahead.dataset.many, count ) );
				ahead.hidden = ! shown.ahead;
			}
			// A ticket carried to a later day (#349) has no estimate until that
			// day begins: the page says the day instead.
			var later = !! ( state.carried && state.day );
			var estimate = part( 'estimate' );
			if ( estimate ) {
				estimate.textContent = null === state.minutes || undefined === state.minutes ? estimate.dataset.none : format( estimate.dataset.about, Math.max( 1, state.minutes ) );
				estimate.hidden = ! shown.estimate || 0 === state.ahead || later;
			}
			var note = part( 'estimate-note' );
			if ( note ) {
				note.hidden = ! shown.estimate || later;
			}
			carried( state, later );
			// A ticket marked absent and returned to the queue says so (#346).
			var returned = part( 'returned' );
			if ( returned ) {
				returned.hidden = ! state.returned;
			}
			// A ticket given another kind at a desk says so (#514).
			var moved = part( 'reclassified' );
			if ( moved ) {
				var kind = state.reclassified || '';
				moved.textContent = '' === kind ? '' : ( 'general' === kind ? moved.dataset.general : format( moved.dataset.level, kind ) );
				moved.hidden = '' === kind;
			}
			var counter = part( 'counter' );
			if ( counter ) {
				counter.textContent = state.counter ? format( counter.dataset.at, state.counter ) : counter.dataset.none;
			}

			survey( state.survey || '' );

			var root = part( 'root' );
			if ( root ) {
				root.classList.toggle( 'is-called', 'called' === state.status );
			}
			doc.title = state.code ? state.code + ' · ' + ( doc.title.split( ' · ' ).pop() ) : doc.title;
			if ( state.key && state.key !== lastKey ) {
				vibrate();
			}
			lastKey = state.key || '';

			var calls = state.calling || [];
			var list = part( 'calls' );
			var row = part( 'call' );
			show( 'calling', calls.length > 0 );
			if ( list && row ) {
				list.textContent = '';
				calls.forEach( function ( call ) {
					var item = row.content.cloneNode( true );
					item.querySelector( '[data-wc-call="code"]' ).textContent = call.code;
					item.querySelector( '[data-wc-call="counter"]' ).textContent = call.counter;
					item.querySelector( '[data-wc-call="queue"]' ).textContent = call.queue;
					list.appendChild( item );
				} );
			}
		}

		/**
		 * Say a waiting ticket was carried from the day it was issued on
		 * (#349): that it moves to the next service day, and which day while
		 * that day has not begun, or, once it has, that it came from an
		 * earlier one.
		 *
		 * @param {Object}  state The answer.
		 * @param {boolean} later Whether its day has not begun.
		 */
		function carried( state, later ) {
			var box = part( 'carried' );
			var note = part( 'carried-note' );
			var day = part( 'carried-day' );
			if ( ! box || ! note || ! day ) {
				return;
			}
			box.hidden = ! state.carried || 'waiting' !== state.status;
			note.textContent = later ? note.dataset.moves : note.dataset.moved;
			day.textContent = later ? format( day.dataset.on, state.day ) : '';
			day.hidden = ! later;
		}

		/**
		 * Show the survey's form or its thank-you.
		 *
		 * @param {string} state `open`, `sent` or ''.
		 */
		function survey( state ) {
			show( 'survey', 'open' === state && ! sent );
			show( 'survey-sent', 'sent' === state || sent );
		}

		/**
		 * Send the score and the comment.
		 *
		 * @param {Event} event The form's submit.
		 * @return {Promise<void>} Settles when the answer is drawn.
		 */
		function rate( event ) {
			event.preventDefault();
			var form = part( 'survey' );
			var error = part( 'survey-error' );
			var chosen = form.querySelector( 'input[name="score"]:checked' );
			if ( ! chosen || sending ) {
				return Promise.resolve();
			}
			sending = true;
			var button = form.querySelector( 'button' );
			button.disabled = true;
			error.hidden = true;
			var headers = { 'Content-Type': 'application/json' };
			headers[ config.header || 'X-WaitCast-Ticket' ] = token;
			return win.fetch( config.rating, {
				method: 'POST',
				headers: headers,
				credentials: 'omit',
				cache: 'no-store',
				body: JSON.stringify( { score: Number( chosen.value ), comment: form.querySelector( 'textarea' ).value } ),
			} ).then( function ( response ) {
				if ( response.ok || 409 === response.status ) {
					sent = true;
					survey( 'sent' );
					return;
				}
				error.textContent = error.dataset.failed;
				error.hidden = false;
			}, function () {
				error.textContent = error.dataset.failed;
				error.hidden = false;
			} ).then( function () {
				sending = false;
				button.disabled = false;
			} );
		}

		function schedule() {
			clearTimeout( timer );
			if ( ! stopped && 'hidden' !== doc.visibilityState ) {
				timer = setTimeout( poll, POLL_EVERY );
			}
		}

		function failed() {
			failures += 1;
			if ( failures >= OFFLINE_AFTER ) {
				show( 'offline', true );
			}
		}

		function poll() {
			if ( stopped ) {
				return Promise.resolve();
			}
			var headers = {};
			headers[ config.header || 'X-WaitCast-Ticket' ] = token;
			if ( etag ) {
				headers[ 'If-None-Match' ] = etag;
			}
			return win.fetch( config.rest, { headers: headers, credentials: 'omit', cache: 'no-store' } ).then( function ( response ) {
				if ( 404 === response.status ) {
					gone();
					return null;
				}
				if ( 304 === response.status ) {
					failures = 0;
					show( 'offline', false );
					return null;
				}
				if ( ! response.ok ) {
					failed();
					return null;
				}
				failures = 0;
				show( 'offline', false );
				etag = response.headers.get( 'ETag' ) || '';
				return response.json().then( draw );
			} ).catch( failed ).then( schedule );
		}

		function start() {
			if ( ! token || ! config.rest ) {
				gone();
				return Promise.resolve();
			}
			var form = part( 'survey' );
			if ( form ) {
				form.addEventListener( 'submit', rate );
			}
			doc.addEventListener( 'visibilitychange', function () {
				if ( 'visible' === doc.visibilityState ) {
					clearTimeout( timer );
					poll();
				}
			} );
			return poll();
		}

		return {
			start: start,
			poll: poll,
			draw: draw,
			rate: rate,
		};
	}

	if ( 'undefined' !== typeof module && module.exports ) {
		module.exports = { createFollow: createFollow, tokenOf: tokenOf, format: format, POLL_EVERY: POLL_EVERY, OFFLINE_AFTER: OFFLINE_AFTER };
	}
	if ( root && root.document && root.waitcastFollow ) {
		createFollow( { document: root.document, window: root, config: root.waitcastFollow } ).start();
	}
}( 'undefined' !== typeof window ? window : null ) );
