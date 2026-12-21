/**
 * The change signal a screen reads between asks of its route (#687).
 *
 * The site writes a small static file per location that holds the moment of
 * the last change (`Panel\Signal`), so a screen reads that file, which the
 * web server answers without WordPress, and asks its route only when the
 * file moved, when it could not be read, or once its heartbeat has passed
 * since the route was last asked. The panel, its content player, the follow
 * page, the issuer and the console all read it through this one module.
 *
 * `WaitCast.signal.create( options )` returns a tracker:
 *
 * - `follow( url, seconds )` keeps the file's address and the heartbeat, from
 *   a route's headers (`fromHeaders()`) or a state body; an address that
 *   changes forgets the last value, and no address or no heartbeat turns
 *   the signal off, so the screen asks its route on every beat.
 * - `polled()` marks the moment the route was asked.
 * - `due( every )` says whether to ask the route without reading the file:
 *   the heartbeat has passed since `polled()`, or, while the signal is off,
 *   `every` milliseconds have (at once when none is given).
 * - `check()` reads the file and resolves whether to ask the route: true
 *   when the value moved or could not be read, false when it stands still.
 *   A read that failed keeps the last value, so the next read that finds it
 *   unchanged asks nothing more.
 *
 * The heartbeat is counted from the last ask, never in beats, so a retry
 * or a request that skipped beats does not stretch it.
 */
( function ( root ) {
	'use strict';

	/**
	 * The header of a route's answer that carries the file's address.
	 */
	var HEADER = 'X-WaitCast-Signal';

	/**
	 * The header that carries the heartbeat, in seconds.
	 */
	var HEARTBEAT_HEADER = 'X-WaitCast-Heartbeat';

	/**
	 * How long a read of the file may take, in milliseconds.
	 */
	var TIMEOUT = 5 * 1000;

	/**
	 * Read the file, never from a cache and without cookies.
	 *
	 * @param {string} url     The file's address.
	 * @param {Object} options `fetch`, `setTimeout`, `clearTimeout`, `AbortController`, `now`.
	 * @return {Promise<string|null>} What it says, null when it could not be read.
	 */
	function read( url, options ) {
		if ( ! url || 'function' !== typeof options.fetch ) {
			return Promise.resolve( null );
		}
		var Abort = options.AbortController;
		var controller = 'function' === typeof Abort ? new Abort() : null;
		var guard = null;
		// The read gives up on its own at TIMEOUT, even where the abort
		// does not reach the request.
		var late = new Promise( function ( resolve ) {
			guard = options.setTimeout( function () {
				if ( controller ) {
					controller.abort();
				}
				resolve( null );
			}, TIMEOUT );
		} );
		var address = url + ( -1 === url.indexOf( '?' ) ? '?' : '&' ) + 'v=' + options.now();
		var answer = Promise.resolve().then( function () {
			return options.fetch( address, { cache: 'no-store', credentials: 'omit', signal: controller ? controller.signal : undefined } );
		} ).then( function ( response ) {
			return response && response.ok ? response.text() : null;
		} ).then( function ( body ) {
			var value = null === body || undefined === body ? '' : String( body ).trim();
			return /^\d+$/.test( value ) ? value : null;
		}, function () {
			return null;
		} );
		return Promise.race( [ answer, late ] ).then( function ( value ) {
			options.clearTimeout( guard );
			return value;
		} );
	}

	/**
	 * A tracker of one signal.
	 *
	 * @param {Object} [options] `fetch`, `setTimeout`, `clearTimeout`, `AbortController` and `now`, the window's by default.
	 * @return {Object} The tracker.
	 */
	function create( options ) {
		var given = options || {};
		var win = root || {};
		var env = {
			fetch: given.fetch || ( 'function' === typeof win.fetch ? win.fetch.bind( win ) : null ),
			// The timers are the window's own functions, called through a
			// closure: called as methods of this object they throw "Illegal
			// invocation" in a browser.
			setTimeout: given.setTimeout || function ( fn, ms ) {
				return setTimeout( fn, ms );
			},
			clearTimeout: given.clearTimeout || function ( id ) {
				clearTimeout( id );
			},
			AbortController: Object.prototype.hasOwnProperty.call( given, 'AbortController' ) ? given.AbortController : win.AbortController,
			now: given.now || function () {
				return Date.now();
			},
		};
		var url = null;
		var heartbeat = 0;
		var last = null;
		var asked = 0;

		var tracker = {
			/**
			 * Keep the file's address and the heartbeat.
			 *
			 * @param {?string} address The file's address, or null.
			 * @param {number}  seconds The heartbeat, in seconds.
			 */
			follow: function ( address, seconds ) {
				var next = address || null;
				var beat = Number( seconds ) || 0;
				if ( next !== url ) {
					last = null;
				}
				url = next && beat > 0 ? next : null;
				heartbeat = url ? beat * 1000 : 0;
			},

			/**
			 * Keep the signal a route's answer names in its headers.
			 *
			 * @param {Headers|undefined} headers The answer's headers.
			 */
			fromHeaders: function ( headers ) {
				var has = headers && 'function' === typeof headers.get;
				tracker.follow( has ? headers.get( HEADER ) : null, has ? headers.get( HEARTBEAT_HEADER ) : 0 );
			},

			/**
			 * Mark that the route was asked now.
			 */
			polled: function () {
				asked = env.now();
			},

			/**
			 * Whether to ask the route without reading the file: its
			 * heartbeat has passed since the last ask, or, while the signal
			 * is off, `every` has (each beat when none is given).
			 *
			 * @param {number} [every] Milliseconds between asks while the signal is off.
			 * @return {boolean} Whether the route is due.
			 */
			due: function ( every ) {
				return env.now() - asked >= ( url ? heartbeat : Number( every ) || 0 );
			},

			/**
			 * Read the file and say whether to ask the route.
			 *
			 * @return {Promise<boolean>} Whether the value moved or could not be read.
			 */
			check: function () {
				if ( ! url ) {
					return Promise.resolve( true );
				}
				return read( url, env ).then( function ( value ) {
					if ( null === value ) {
						return true;
					}
					if ( value === last ) {
						return false;
					}
					last = value;
					return true;
				} );
			},

			/**
			 * The file's address, or null while the signal is off.
			 *
			 * @return {?string} The address.
			 */
			url: function () {
				return url;
			},

			/**
			 * The heartbeat, in milliseconds; 0 while the signal is off.
			 *
			 * @return {number} The heartbeat.
			 */
			heartbeat: function () {
				return heartbeat;
			},
		};
		return tracker;
	}

	var api = { create: create, read: read, HEADER: HEADER, HEARTBEAT_HEADER: HEARTBEAT_HEADER, TIMEOUT: TIMEOUT };

	if ( 'undefined' !== typeof module && module.exports ) {
		module.exports = api;
	}
	if ( root && root.document ) {
		root.WaitCast = root.WaitCast || {};
		root.WaitCast.signal = api;
	}
}( 'undefined' !== typeof window ? window : null ) );
