/**
 * The follow page: one ticket's state, kept fresh (#38).
 *
 * The token is the address's fragment, which the browser never sends, so it
 * reaches the site only in the `X-WaitCast-Ticket` header of `GET follow`.
 * The page sends the last ETag, so a 304 changes nothing, and asks at once
 * when it comes back into sight. Between asks it reads the location's change
 * signal every POLL_EVERY (#518), whose address and heartbeat come in the
 * route's headers: it asks the route only when the signal moved, when its
 * heartbeat is due, or when the signal cannot be read, and every POLL_EVERY
 * while the answer carries no signal. A 404 means the token names no ticket
 * of today, and the page stops asking; so does a finished ticket, whose
 * state no longer changes. A ticket closed as absent keeps asking, because
 * it can be returned to the queue (#346).
 *
 * The page keeps the last state on screen when it cannot ask, dims the
 * figures and says why: the device is offline (the browser's `offline`
 * event, at once, and a new ask on `online`), or the site did not answer
 * OFFLINE_AFTER times in a row.
 *
 * The card's head takes the service's colour and its ink (#518), or the
 * site's follow accent from the configuration, as the issuer paints the
 * ticket; a priority ticket shows its level's mark, "80+" or the priority
 * icon, as the console does.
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
 * no estimate. It says why it moved and when it is called (#591), and the
 * page stops asking until its queue opens that day (`resume`), asking again
 * then, or when it comes back into sight or online after that moment.
 *
 * Where several queues serve, the head names the ticket's sector and where
 * it is (#591); a ticket forwarded from another sector says where from and
 * to, with the new place, below the colour.
 */
( function ( root ) {
	'use strict';

	var POLL_EVERY = 5 * 1000;
	var REST_STEP = 60 * 60 * 1000;
	var OFFLINE_AFTER = 3;
	var VIBRATION = [ 300, 150, 300, 150, 600 ];

	// The change signal (#518), as the panel reads it (#450).
	var SIGNAL_HEADER = 'X-WaitCast-Signal';
	var HEARTBEAT_HEADER = 'X-WaitCast-Heartbeat';
	var SIGNAL_TIMEOUT = 5 * 1000;

	// The level colours a priority ticket may carry; any other is dropped.
	var TIERS = [ 'gold', 'red', 'orange', 'purple', 'blue', 'teal', 'green', 'pink' ];
	var HEX = /^#[0-9a-f]{6}$/i;

	/**
	 * Set or clear a colour property, only for a `#rrggbb` value.
	 *
	 * @param {Object} node  The element.
	 * @param {string} name  The custom property.
	 * @param {string} value The colour.
	 */
	function paint( node, name, value ) {
		if ( ! node || ! node.style ) {
			return;
		}
		if ( HEX.test( String( value || '' ) ) ) {
			node.style.setProperty( name, value );
		} else {
			node.style.removeProperty( name );
		}
	}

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
	 * A format string with numbered placeholders (`%1$s`, `%2$s`) replaced.
	 *
	 * @param {string} format The format.
	 * @param {Array}  values The values, the first for `%1$s`.
	 * @return {string} The text.
	 */
	function formatEach( format, values ) {
		return String( format || '' ).replace( /%(\d)\$[ds]/g, function ( match, index ) {
			var value = values[ Number( index ) - 1 ];
			return undefined === value ? match : String( value );
		} );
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
	 * @param {Object} env.config       `waitcastFollow`: `rest`, `rating`, `header`, `accent` and `accent_ink`.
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
		var signal = { url: null, heartbeat: 0, last: null, polled: 0 };
		// A ticket carried to a later day (#591) is not asked about until
		// its queue opens then: the moment, in milliseconds, or 0.
		var resumeAt = 0;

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
			show( 'unreachable', false );
			show( 'stale', false );
			show( 'gone', true );
		}

		/**
		 * Say why the page cannot ask, and dim the figures while it cannot:
		 * the device first, because then the site cannot be judged.
		 */
		function connection() {
			var nav = win.navigator;
			var offline = !! ( nav && false === nav.onLine );
			var unreachable = ! offline && failures >= OFFLINE_AFTER;
			var stale = ! stopped && ( offline || unreachable );
			show( 'offline', ! stopped && offline );
			show( 'unreachable', ! stopped && unreachable );
			show( 'stale', stale );
			var root = part( 'root' );
			if ( root ) {
				root.classList.toggle( 'is-stale', stale );
			}
		}

		/**
		 * Draw a priority ticket's level, "80+" or the priority icon, in its
		 * colour, and the kind and service under the code.
		 *
		 * @param {Object} state The answer.
		 */
		function level( state ) {
			var level = part( 'level' );
			var name = state.level || '';
			if ( level ) {
				level.className = 'wc-follow-level' + ( -1 === TIERS.indexOf( state.level_color ) ? '' : ' is-tier-' + state.level_color );
				level.textContent = '';
				if ( state.level_mark ) {
					level.textContent = state.level_mark;
				} else {
					var icon = part( 'priority-icon' );
					if ( icon ) {
						level.appendChild( doc.importNode( icon.content, true ) );
					}
				}
				level.setAttribute( 'aria-label', name );
				level.setAttribute( 'title', name );
				level.hidden = '' === name;
			}
			var service = part( 'service' );
			if ( service ) {
				var label = name || ( 'priority' === state.type ? service.dataset.priority : service.dataset.general ) || '';
				service.textContent = [ label, state.service || '' ].filter( Boolean ).join( ' · ' );
			}
			var head = part( 'head' );
			var ok = HEX.test( String( state.color || '' ) ) && HEX.test( String( state.ink || '' ) );
			paint( head, '--wc-f-head', ok ? state.color : '' );
			paint( head, '--wc-f-head-ink', ok ? state.ink : '' );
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
			var later = !! ( state.carried && state.day );
			show( 'boot', false );
			show( 'gone', false );
			show( 'ticket', true );
			text( 'location', state.location || '' );
			text( 'code', state.code || '' );
			level( state );
			where( state, later );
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
			var estimate = part( 'estimate' );
			if ( estimate ) {
				estimate.textContent = null === state.minutes || undefined === state.minutes ? estimate.dataset.none : format( estimate.dataset.about, Math.max( 1, state.minutes ) );
				estimate.hidden = ! shown.estimate || 0 === state.ahead || later;
			}
			var note = part( 'estimate-note' );
			if ( note ) {
				note.hidden = ! shown.estimate || later;
			}
			// Paused until its day (#591), the page does not update by itself.
			var keep = part( 'keep' );
			if ( keep ) {
				keep.hidden = later;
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

			// A finished ticket no longer changes: the page stops asking,
			// and the calls of others are no longer its concern.
			var done = 'done' === state.status;
			if ( done ) {
				stopped = true;
				clearTimeout( timer );
				connection();
			}
			var calls = done ? [] : ( state.calling || [] );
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
			var pause = part( 'carried-pause' );
			if ( ! box || ! note || ! day || ! pause ) {
				return;
			}
			box.hidden = ! state.carried || 'waiting' !== state.status;
			var tomorrow = !! state.tomorrow;
			var opens = state.opens || '';
			day.textContent = ! later ? '' : ( tomorrow ? day.dataset.tomorrow : format( day.dataset.on, state.day ) );
			day.hidden = ! later;
			// Why it moved, and from when it is called (#591).
			var why = 'forwarded' === state.reason ? note.dataset.forwarded : note.dataset.closed;
			var when = tomorrow ? format( note.dataset.tomorrow, opens ) : formatEach( note.dataset.on, [ state.day, opens ] );
			note.textContent = later ? why + ' ' + when : note.dataset.moved;
			var pausing = later && state.resume > 0;
			pause.textContent = ! pausing ? '' : ( tomorrow ? format( pause.dataset.tomorrow, opens ) : formatEach( pause.dataset.on, [ state.day, opens ] ) );
			pause.hidden = ! pausing;
			resumeAt = pausing ? state.resume * 1000 : 0;
		}

		/**
		 * The sector and where it is, in the head, or, for a ticket
		 * forwarded from another sector, where it went, below (#591).
		 *
		 * @param {Object}  state The answer.
		 * @param {boolean} later Whether its day has not begun.
		 */
		function where( state, later ) {
			var waiting = 'waiting' === state.status;
			var moved = waiting && !! state.from && ! later;
			text( 'sector', state.sector || '' );
			show( 'sector', !! state.sector );
			text( 'place', state.place || '' );
			show( 'place-line', !! state.place && ! moved );
			var from = part( 'forwarded-from' );
			var to = part( 'forwarded-to' );
			if ( from && to ) {
				from.textContent = moved ? format( from.dataset.from, state.from ) : '';
				to.textContent = moved ? format( to.dataset.to, state.sector ) : '';
			}
			text( 'forwarded-place', state.place || '' );
			show( 'forwarded-place-line', moved && !! state.place );
			show( 'forwarded', moved );
		}

		/**
		 * Whether a carried ticket still waits for its queue to open.
		 *
		 * @return {boolean} Whether asking waits.
		 */
		function resting() {
			return resumeAt > 0 && Date.now() < resumeAt;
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
			if ( stopped || 'hidden' === doc.visibilityState ) {
				return;
			}
			if ( resting() ) {
				// Asked again when the queue opens, an hour at most at a time,
				// so a sleeping phone's clock cannot push it out of reach.
				timer = setTimeout( wake, Math.min( resumeAt - Date.now(), REST_STEP ) );
				return;
			}
			timer = setTimeout( beat, POLL_EVERY );
		}

		function wake() {
			if ( resting() ) {
				schedule();
				return Promise.resolve();
			}
			return poll();
		}

		function failed() {
			failures += 1;
			connection();
		}

		/**
		 * Keep the signal's address and heartbeat from the route's answer;
		 * an answer without them turns the signal off.
		 *
		 * @param {Object} headers The answer's headers.
		 */
		function follow( headers ) {
			var url = ( headers && headers.get( SIGNAL_HEADER ) ) || null;
			var seconds = Number( headers && headers.get( HEARTBEAT_HEADER ) ) || 0;
			if ( url !== signal.url ) {
				signal.last = null;
			}
			signal.url = url && seconds > 0 ? url : null;
			signal.heartbeat = seconds * 1000;
		}

		/**
		 * Read the signal file, never from a cache.
		 *
		 * @return {Promise<string|null>} What it says, null when it could not be read.
		 */
		function readSignal() {
			var controller = 'function' === typeof win.AbortController ? new win.AbortController() : null;
			var guard = setTimeout( function () {
				if ( controller ) {
					controller.abort();
				}
			}, SIGNAL_TIMEOUT );
			var url = signal.url + ( -1 === signal.url.indexOf( '?' ) ? '?' : '&' ) + 'v=' + Date.now();
			return win.fetch( url, { cache: 'no-store', credentials: 'omit', signal: controller ? controller.signal : undefined } ).then( function ( response ) {
				return response.ok ? response.text() : null;
			} ).then( function ( body ) {
				clearTimeout( guard );
				var value = null === body ? '' : String( body ).trim();
				return /^\d+$/.test( value ) ? value : null;
			}, function () {
				clearTimeout( guard );
				return null;
			} );
		}

		/**
		 * One step of the loop: the route while the signal is off, failing
		 * or due its heartbeat; otherwise the signal, and the route only when
		 * it moved. A signal that cannot be read falls back to the route.
		 *
		 * @return {Promise<void>} Settles when the step is done.
		 */
		function beat() {
			if ( stopped ) {
				return Promise.resolve();
			}
			if ( ! signal.url || failures > 0 || Date.now() - signal.polled >= signal.heartbeat ) {
				return poll();
			}
			return readSignal().then( function ( value ) {
				if ( null === value || value !== signal.last ) {
					signal.last = value;
					return poll();
				}
				return schedule();
			} );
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
			signal.polled = Date.now();
			return win.fetch( config.rest, { headers: headers, credentials: 'omit', cache: 'no-store' } ).then( function ( response ) {
				if ( 404 === response.status ) {
					gone();
					return null;
				}
				if ( 304 === response.status ) {
					failures = 0;
					follow( response.headers );
					connection();
					return null;
				}
				if ( ! response.ok ) {
					failed();
					return null;
				}
				failures = 0;
				follow( response.headers );
				connection();
				etag = response.headers.get( 'ETag' ) || '';
				return response.json().then( draw );
			} ).catch( failed ).then( schedule );
		}

		function start() {
			// The site's accent, which the gone card's head takes too.
			var html = doc.documentElement;
			var accent = HEX.test( String( config.accent || '' ) ) && HEX.test( String( config.accent_ink || '' ) );
			paint( html, '--wc-f-head', accent ? config.accent : '' );
			paint( html, '--wc-f-head-ink', accent ? config.accent_ink : '' );
			if ( ! token || ! config.rest ) {
				gone();
				return Promise.resolve();
			}
			var form = part( 'survey' );
			if ( form ) {
				form.addEventListener( 'submit', rate );
			}
			if ( 'function' === typeof win.addEventListener ) {
				win.addEventListener( 'offline', connection );
				win.addEventListener( 'online', function () {
					connection();
					clearTimeout( timer );
					wake();
				} );
			}
			connection();
			doc.addEventListener( 'visibilitychange', function () {
				if ( 'visible' === doc.visibilityState ) {
					clearTimeout( timer );
					wake();
				}
			} );
			return poll();
		}

		return {
			start: start,
			poll: poll,
			beat: beat,
			wake: wake,
			draw: draw,
			rate: rate,
		};
	}

	if ( 'undefined' !== typeof module && module.exports ) {
		module.exports = { createFollow: createFollow, tokenOf: tokenOf, format: format, formatEach: formatEach, POLL_EVERY: POLL_EVERY, REST_STEP: REST_STEP, OFFLINE_AFTER: OFFLINE_AFTER, SIGNAL_HEADER: SIGNAL_HEADER, HEARTBEAT_HEADER: HEARTBEAT_HEADER, SIGNAL_TIMEOUT: SIGNAL_TIMEOUT };
	}
	if ( root && root.document && root.waitcastFollow ) {
		createFollow( { document: root.document, window: root, config: root.waitcastFollow } ).start();
	}
}( 'undefined' !== typeof window ? window : null ) );
