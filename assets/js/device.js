/**
 * The device page: pairing, the device's token, its health, and the hand-off
 * to the app of its kind.
 *
 * The token is the device's only identity. It lives in localStorage, goes in
 * the X-WaitCast-Device header of every request, and is replaced when an
 * answer offers the next one in X-WaitCast-Device-Next. A 401 means the
 * device was revoked or forgotten: the token is dropped and the pairing
 * screen returns.
 *
 * The app of each kind listens for `waitcast:device` on `document`, and
 * reaches the routes through `window.WaitCast.device.request()`.
 *
 * Every device route answers with the site's time in X-WaitCast-Time, in
 * milliseconds (#266). The offset between that and this computer's clock is
 * taken from the answer with the shortest round trip of the last few, kept
 * for a restart without a connection, and read through `now()`, so an app
 * follows the site's time even when the computer's clock is wrong.
 *
 * Every device route also answers the device page's revision in
 * X-WaitCast-Revision (#278). When it differs from the page's own, the page
 * is outdated, and the app of the device's kind calls `update()` at a moment
 * nobody would notice. `update()` reloads at most once per revision within
 * RELOAD_GUARD, so a page cache serving the old page cannot loop; and a
 * caller that plays sound passes `sound`, which reloads only where the last
 * load played sound without a tap (`sound()` records it), so an update never
 * leaves a panel silent until someone touches it. The app passes what it
 * waits for as `waiting`; those reasons and the guards' (`blockers()`) are
 * kept and sent as `update_hold` in the health report while the page is
 * outdated, so Devices says why it has not updated (#416).
 */
( function ( root ) {
	'use strict';

	var TOKEN_KEY = 'waitcast-device-token';
	var HEADER = 'X-WaitCast-Device';
	var NEXT_HEADER = 'X-WaitCast-Device-Next';
	var TIME_HEADER = 'X-WaitCast-Time';
	var REVISION_HEADER = 'X-WaitCast-Revision';
	var RELOAD_KEY = 'waitcast-reload';
	var RELOAD_GUARD = 4 * 60 * 60 * 1000;
	var SOUND_KEY = 'waitcast-sound';
	var OFFSET_KEY = 'waitcast-clock-offset';
	var CLOCK_SAMPLES = 5;
	var CLOCK_MAX_TRIP = 10 * 1000;
	var HEALTH_EVERY = 5 * 60 * 1000;
	var RETRY_AFTER = 10 * 1000;
	// A request with no answer this long fails like a dropped connection: a
	// connection that hangs would otherwise hold a poll for minutes, and a
	// panel, which asks again only after an answer, would stop. Below the
	// issuer's 30 s poll, so a slow answer still lands before the next one.
	var REQUEST_TIMEOUT = 25 * 1000;

	/**
	 * A code as the site reads it: upper case, only the alphabet's letters,
	 * at most `length` of them.
	 *
	 * @param {string} text     What was typed.
	 * @param {string} alphabet The code's alphabet.
	 * @param {number} length   The code's length.
	 * @return {string} The code.
	 */
	function normalizeCode( text, alphabet, length ) {
		var out = '';
		String( text || '' ).toUpperCase().split( '' ).forEach( function ( c ) {
			if ( alphabet.indexOf( c ) !== -1 && out.length < length ) {
				out += c;
			}
		} );
		return out;
	}

	/**
	 * Build an on-screen keyboard: one button per key, a row per array.
	 *
	 * @param {Element}                 container Where the keys go.
	 * @param {Array<Array<string>>}    rows      The keys, row by row.
	 * @param {function(string): void}  onKey     Called with the key pressed.
	 */
	function keyboard( container, rows, onKey ) {
		var doc = container.ownerDocument;
		container.textContent = '';
		rows.forEach( function ( keys ) {
			var row = doc.createElement( 'div' );
			row.className = 'wc-keyboard-row';
			keys.forEach( function ( key ) {
				var button = doc.createElement( 'button' );
				button.type = 'button';
				button.className = 'wc-key';
				button.setAttribute( 'data-wc-key', key );
				button.textContent = key;
				row.appendChild( button );
			} );
			container.appendChild( row );
		} );
		container.addEventListener( 'click', function ( event ) {
			var button = event.target.closest( '[data-wc-key]' );
			if ( button && container.contains( button ) ) {
				onKey( button.getAttribute( 'data-wc-key' ) );
			}
		} );
	}

	/**
	 * Split a string into rows of a given width.
	 *
	 * @param {string} chars Characters.
	 * @param {number} width Keys per row.
	 * @return {Array<Array<string>>} Rows.
	 */
	function rowsOf( chars, width ) {
		var rows = [];
		for ( var i = 0; i < chars.length; i += width ) {
			rows.push( chars.slice( i, i + width ).split( '' ) );
		}
		return rows;
	}

	/**
	 * The device page's controller.
	 *
	 * @param {Object} env            What it runs against.
	 * @param {Window} env.window     The window.
	 * @param {Object} env.config     The page's data (rest, version, alphabet, length, strings).
	 * @param {Function} env.fetch    fetch().
	 * @return {Object} The controller.
	 */
	function createDevice( env ) {
		var win = env.window;
		var doc = win.document;
		var config = env.config;
		var strings = config.strings || {};
		// wp_localize_script() hands every number over as a string.
		var length = Number( config.length );
		var device = null;
		var healthTimer = null;
		var bound = false;
		var reporters = [];
		var takers = [];
		var samples = [];
		var offset = storedOffset();
		var latest = '';
		var holds = null;

		function part( name ) {
			return doc.querySelector( '[data-wc-part="' + name + '"]' );
		}

		function show( name ) {
			[ 'boot', 'pair', 'app' ].forEach( function ( n ) {
				var el = part( n );
				if ( el ) {
					el.hidden = n !== name;
				}
			} );
		}

		function token() {
			try {
				return win.localStorage.getItem( TOKEN_KEY ) || '';
			} catch {
				return '';
			}
		}

		function keep( value ) {
			try {
				if ( value ) {
					win.localStorage.setItem( TOKEN_KEY, value );
				} else {
					win.localStorage.removeItem( TOKEN_KEY );
				}
			} catch {
				// A browser that keeps nothing pairs again on each load.
			}
		}

		/**
		 * The offset a previous load measured, or null.
		 *
		 * @return {number|null} Milliseconds the site is ahead of this clock.
		 */
		function storedOffset() {
			try {
				var kept = win.localStorage.getItem( OFFSET_KEY );
				var value = null === kept ? NaN : Number( kept );
				return isFinite( value ) ? value : null;
			} catch {
				return null;
			}
		}

		/**
		 * Learn the offset from an answer that carries the site's time: the
		 * site read its clock somewhere inside the round trip, so the middle
		 * of the shortest trip is the closest guess.
		 *
		 * @param {number}   sent     When the request left, on this clock.
		 * @param {Headers}  headers  The answer's headers.
		 */
		function measure( sent, headers ) {
			var site = Number( headers && headers.get ? headers.get( TIME_HEADER ) : NaN );
			var trip = Date.now() - sent;
			if ( ! ( site > 0 ) || trip < 0 || trip > CLOCK_MAX_TRIP ) {
				return;
			}
			samples.push( { offset: site - ( sent + trip / 2 ), trip: trip } );
			if ( samples.length > CLOCK_SAMPLES ) {
				samples.shift();
			}
			var best = samples.reduce( function ( a, b ) {
				return b.trip < a.trip ? b : a;
			} );
			offset = Math.round( best.offset );
			try {
				win.localStorage.setItem( OFFSET_KEY, String( offset ) );
			} catch {
				// A browser that keeps nothing measures again on each load.
			}
		}

		/**
		 * The time on the site's clock, in milliseconds since the epoch: this
		 * computer's clock until an answer told the offset. A time of day, a
		 * date or a countdown on a device reads this, never `Date.now()`,
		 * which stays only for elapsed times.
		 *
		 * @return {number} Milliseconds.
		 */
		function now() {
			return Date.now() + ( offset || 0 );
		}

		function error( message ) {
			var el = part( 'error' );
			if ( el ) {
				el.textContent = message || '';
			}
		}

		/**
		 * Call a route as the device.
		 *
		 * @param {string} path            Route under the namespace.
		 * @param {Object} [options]       method, body, extra headers and timeout (ms).
		 * @return {Promise<{ok: boolean, status: number, data: *, headers: Headers}>} The answer.
		 */
		function request( path, options ) {
			var opts = options || {};
			var headers = Object.assign( {}, opts.headers || {}, { Accept: 'application/json' } );
			var current = token();
			if ( current ) {
				headers[ HEADER ] = current;
			}
			if ( opts.body !== undefined ) {
				headers[ 'Content-Type' ] = 'application/json';
			}
			var sent = Date.now();
			var timer = null;
			var controller = 'function' === typeof win.AbortController ? new win.AbortController() : null;
			var expired = new Promise( function ( resolve, reject ) {
				timer = win.setTimeout( function () {
					if ( controller ) {
						controller.abort();
					}
					reject( new Error( 'timeout' ) );
				}, opts.timeout || REQUEST_TIMEOUT );
			} );
			// A query in the path joins the base's own one (`?rest_route=`
			// where the site has no pretty permalinks).
			var url = config.rest + ( -1 !== String( config.rest ).indexOf( '?' ) ? String( path ).replace( '?', '&' ) : path );
			var answered = env.fetch( url, {
				method: opts.method || 'GET',
				headers: headers,
				body: opts.body === undefined ? undefined : JSON.stringify( opts.body ),
				credentials: 'omit',
				cache: 'no-store',
				signal: controller ? controller.signal : undefined,
			} ).then( function ( response ) {
				measure( sent, response.headers );
				var revision = response.headers.get( REVISION_HEADER );
				if ( revision && config.revision && revision !== String( config.revision ) ) {
					latest = revision;
				}
				var next = response.headers.get( NEXT_HEADER );
				if ( next && current ) {
					keep( next );
				}
				return response.json().catch( function () {
					return null;
				} ).then( function ( data ) {
					if ( 401 === response.status && current ) {
						forget( strings.unpaired );
					}
					return { ok: response.ok, status: response.status, data: data, headers: response.headers };
				} );
			} );
			// The body counts too: an answer that stops halfway also expires.
			return Promise.race( [ answered, expired ] ).then( function ( result ) {
				win.clearTimeout( timer );
				return result;
			}, function ( error ) {
				win.clearTimeout( timer );
				throw error;
			} );
		}

		function forget( message ) {
			keep( '' );
			device = null;
			if ( healthTimer ) {
				win.clearInterval( healthTimer );
				healthTimer = null;
			}
			showPairing( message );
		}

		function showPairing( message ) {
			show( 'pair' );
			error( message );
			var input = part( 'code' );
			if ( input ) {
				input.value = '';
			}
		}

		/**
		 * Whether a panel can speak a call in the site's language (#30):
		 * what Site PWA's `voice()` answers, false without the device library,
		 * and undefined for any other kind, which says nothing aloud.
		 *
		 * @return {Promise<boolean|undefined>} The answer.
		 */
		function voice() {
			if ( ! device || 'panel' !== device.kind ) {
				return Promise.resolve( undefined );
			}
			var api = win.SitePwa;
			if ( ! api || ! ( api.api >= 1 ) || 'function' !== typeof api.voice ) {
				return Promise.resolve( false );
			}
			return Promise.resolve( api.voice() ).then( function ( result ) {
				return !! ( result && result.ok );
			}, function () {
				return false;
			} );
		}

		/**
		 * The health report's body, given what the voice answered.
		 *
		 * @param {boolean|undefined} speaks Whether the voice is available.
		 * @return {Object} The body.
		 */
		function bodyOf( speaks ) {
			var body = {
				version: config.version,
				fullscreen: !! doc.fullscreenElement || !! ( win.matchMedia && win.matchMedia( '(display-mode: fullscreen)' ).matches ),
			};
			if ( undefined !== speaks ) {
				body.voice = speaks;
			}
			if ( latest && null !== holds ) {
				body.update_hold = holds.slice();
			}
			if ( null !== offset ) {
				body.clock_offset = Math.round( offset / 1000 );
			}
			reporters.forEach( function ( reporter ) {
				try {
					Object.assign( body, reporter() || {} );
				} catch {
					// A reporter that fails leaves its fields out.
				}
			} );
			return body;
		}

		/**
		 * What the device reports, without sending it: the diagnostic card
		 * (#292) shows the same figures.
		 *
		 * @return {Promise<Object>} The report's body.
		 */
		function snapshot() {
			return voice().then( bodyOf );
		}

		function health() {
			return voice().then( function ( speaks ) {
				var body = bodyOf( speaks );
				return request( 'devices/health', { method: 'POST', body: body } ).then( function ( result ) {
					if ( ! result || ! result.ok ) {
						return;
					}
					takers.forEach( function ( taken ) {
						try {
							taken( body );
						} catch {
							// One app's failure never touches another's.
						}
					} );
				} );
			} ).catch( function () {} );
		}

		/**
		 * Who the device is, for the diagnostic card: never its token.
		 *
		 * @return {{label: string, version: string, revision: string}} The facts.
		 */
		function about() {
			return {
				label: device && device.label ? String( device.label ) : '',
				version: String( config.version || '' ),
				revision: String( config.revision || '' ),
			};
		}

		function sitePwa() {
			var api = win.SitePwa;
			if ( ! api || ! ( api.api >= 1 ) ) {
				return;
			}
			if ( api.keepAwake ) {
				api.keepAwake( 'waitcast-device', true );
			}
			if ( api.kiosk ) {
				// Fullscreen needs a tap: the first one anywhere asks for it.
				doc.addEventListener( 'pointerdown', function first() {
					doc.removeEventListener( 'pointerdown', first );
					api.kiosk( { orientation: 'any' } );
				} );
			}
		}

		function start( found ) {
			device = found;
			show( 'app' );
			var label = part( 'label' );
			var kind = part( 'kind' );
			if ( label ) {
				label.textContent = found.label || '';
			}
			if ( kind ) {
				kind.textContent = strings[ found.kind ] || found.kind || '';
			}
			doc.documentElement.setAttribute( 'data-wc-kind', found.kind || '' );
			health();
			healthTimer = win.setInterval( health, HEALTH_EVERY );
			sitePwa();
			doc.dispatchEvent( new win.CustomEvent( 'waitcast:device', { detail: found } ) );
		}

		/**
		 * Claim a pairing code.
		 *
		 * @param {string} code The code.
		 * @return {Promise<boolean>} Whether the device is now paired.
		 */
		function pair( code ) {
			var clean = normalizeCode( code, config.alphabet, length );
			if ( clean.length !== length ) {
				error( strings.short );
				return Promise.resolve( false );
			}
			error( strings.pairing );
			keep( '' );
			return request( 'devices/pair', { method: 'POST', body: { code: clean } } ).then( function ( answer ) {
				if ( answer.ok && answer.data && answer.data.token ) {
					keep( answer.data.token );
					error( '' );
					start( answer.data.device );
					return true;
				}
				error( answer.data && answer.data.message ? answer.data.message : strings.failed );
				return false;
			}, function () {
				error( strings.failed );
				return false;
			} );
		}

		function bindPairing() {
			if ( bound ) {
				return;
			}
			bound = true;
			var input = part( 'code' );
			var form = part( 'pair-form' );
			var keys = part( 'keys' );
			if ( ! input || ! form || ! keys ) {
				return;
			}
			function type( key ) {
				if ( 'backspace' === key ) {
					input.value = input.value.slice( 0, -1 );
				} else if ( 'clear' === key ) {
					input.value = '';
				} else {
					input.value = normalizeCode( input.value + key, config.alphabet, length );
				}
				error( '' );
			}
			keyboard( keys, rowsOf( config.alphabet, 8 ), type );
			form.addEventListener( 'click', function ( event ) {
				var button = event.target.closest( '[data-wc-key]' );
				if ( button && ! keys.contains( button ) ) {
					type( button.getAttribute( 'data-wc-key' ) );
				}
			} );
			input.addEventListener( 'input', function () {
				input.value = normalizeCode( input.value, config.alphabet, length );
			} );
			form.addEventListener( 'submit', function ( event ) {
				event.preventDefault();
				pair( input.value );
			} );
		}

		/**
		 * Start the page: claim a code from the address, or ask who the
		 * device is, or show the pairing screen.
		 *
		 * @return {Promise<void>} Settles once a screen is shown.
		 */
		function boot() {
			bindPairing();
			var params = new win.URLSearchParams( win.location.search );
			var code = params.get( 'code' );
			if ( code !== null ) {
				// The code must not stay in the address bar or the history.
				params.delete( 'code' );
				var query = params.toString();
				win.history.replaceState( null, '', win.location.pathname + ( query ? '?' + query : '' ) );
				show( 'pair' );
				return pair( code ).then( function () {} );
			}
			if ( ! token() ) {
				showPairing( '' );
				return Promise.resolve();
			}
			return request( 'devices/me' ).then( function ( answer ) {
				if ( answer.ok && answer.data ) {
					start( answer.data );
				} else if ( 401 !== answer.status ) {
					// A 426 says why (the site is not on HTTPS, #219); the token stays.
					retry( 426 === answer.status && answer.data && answer.data.message ? String( answer.data.message ) : '' );
				}
			}, function () {
				retry( '' );
			} );
		}

		/**
		 * The site did not answer, or refused for a reason it gave: say so on
		 * the start screen and ask again.
		 *
		 * @param {string} reason What the site said, or '' for the usual text.
		 */
		function retry( reason ) {
			var note = part( 'boot' );
			if ( note ) {
				note.querySelector( 'p' ).textContent = reason || strings.failed;
			}
			win.setTimeout( boot, RETRY_AFTER );
		}

		/**
		 * Add fields to every health report: an app of the device's kind
		 * (the panel's content, #34) reports what only it knows. `taken`
		 * hears the body of each report the site answered, so what the site
		 * already has need not go again (the plays, #649).
		 *
		 * @param {Function} reporter  Returns an object of fields.
		 * @param {Function} [taken]   Called with a report's body once the site took it.
		 */
		function report( reporter, taken ) {
			if ( 'function' === typeof reporter && reporters.indexOf( reporter ) === -1 ) {
				reporters.push( reporter );
				if ( 'function' === typeof taken ) {
					takers.push( taken );
				}
			}
		}

		/**
		 * Whether the site serves a newer device page than this one.
		 *
		 * @return {boolean} Outdated.
		 */
		function outdated() {
			return '' !== latest;
		}

		/**
		 * Record whether this load played sound without a tap.
		 *
		 * @param {string} state `free` or `tap`.
		 */
		function sound( state ) {
			if ( 'free' !== state && 'tap' !== state ) {
				return;
			}
			try {
				win.localStorage.setItem( SOUND_KEY, state );
			} catch {
				// Without storage the sound guard keeps the page as it is.
			}
		}

		function read( key ) {
			try {
				return win.localStorage.getItem( key );
			} catch {
				return null;
			}
		}

		/**
		 * What keeps this page from reloading into the newer one, apart from
		 * the moment the app waits for (#416): `sound` where the caller
		 * plays sound and the last load needed a tap, `repeat` where the
		 * page already reloaded for this revision within RELOAD_GUARD and
		 * still runs the old one, `storage` where the browser keeps none.
		 *
		 * @param {Object}  [options]       Options.
		 * @param {boolean} [options.sound] The page plays sound.
		 * @return {string[]} The reasons, empty when nothing blocks.
		 */
		function blockers( options ) {
			var reasons = [];
			var stored = true;
			try {
				win.localStorage.setItem( RELOAD_KEY + '-probe', '1' );
				win.localStorage.removeItem( RELOAD_KEY + '-probe' );
			} catch {
				stored = false;
			}
			if ( ! stored ) {
				return [ 'storage' ];
			}
			if ( options && options.sound && 'free' !== read( SOUND_KEY ) ) {
				reasons.push( 'sound' );
			}
			var last = null;
			try {
				last = JSON.parse( read( RELOAD_KEY ) || 'null' );
			} catch {
				last = null;
			}
			if ( last && last.revision === latest && Date.now() - Number( last.at ) < RELOAD_GUARD ) {
				reasons.push( 'repeat' );
			}
			return reasons;
		}

		/**
		 * Why the last check did not reload, which the health report
		 * carries while the page is outdated (#416).
		 *
		 * @param {string[]} reasons The app's reasons and the blockers.
		 */
		function hold( reasons ) {
			holds = Array.isArray( reasons ) ? reasons.slice() : null;
		}

		/**
		 * Reload into the newer page, when the guards allow it. The app
		 * passes why the moment is not right, if it is not; the reasons and
		 * the guards' are kept for the health report, and the page reloads
		 * only when there are none.
		 *
		 * @param {Object}   [options]         Options.
		 * @param {boolean}  [options.sound]   The page plays sound: reload
		 *                                     only where the last load
		 *                                     played it without a tap.
		 * @param {string[]} [options.waiting] What the app waits for.
		 * @return {boolean} Whether the page reloads.
		 */
		function update( options ) {
			if ( ! latest ) {
				hold( null );
				return false;
			}
			var reasons = ( ( options && options.waiting ) || [] ).concat( blockers( options ) );
			hold( reasons );
			if ( reasons.length ) {
				return false;
			}
			try {
				win.localStorage.setItem( RELOAD_KEY, JSON.stringify( { revision: latest, at: Date.now() } ) );
			} catch {
				// Without storage the guard cannot hold, so the page stays.
				hold( [ 'storage' ] );
				return false;
			}
			( env.reload || function () {
				win.location.reload();
			} )();
			return true;
		}

		return {
			outdated: outdated,
			update: update,
			sound: sound,
			boot: boot,
			pair: pair,
			request: request,
			now: now,
			health: health,
			snapshot: snapshot,
			about: about,
			report: report,
			device: function () {
				return device;
			},
			token: token,
		};
	}

	/**
	 * Keep the page as tall as what is visible (#432): `--wc-height` on
	 * `<html>` carries `innerHeight`, which device.css prefers to `100dvh`,
	 * because a browser that ignores `dvh` falls back to `100vh`, the height
	 * with its bars retracted, and the page then scrolls by their height.
	 *
	 * @param {Window} win The window.
	 * @return {Function} Writes the height again.
	 */
	function fitHeight( win ) {
		var style = win.document.documentElement.style;
		function write() {
			if ( win.innerHeight > 0 ) {
				style.setProperty( '--wc-height', win.innerHeight + 'px' );
			}
		}
		[ 'resize', 'orientationchange' ].forEach( function ( name ) {
			win.addEventListener( name, write );
		} );
		win.document.addEventListener( 'fullscreenchange', write );
		write();
		return write;
	}

	/**
	 * How long a failure counts in the health report (#688): an hour, as
	 * `DeviceHealth::UNSTABLE_FOR` keeps its warning.
	 */
	var LAST_HOUR = 60 * 60 * 1000;

	/**
	 * A counter of failures over the last hour for the health report (#688),
	 * the one window every counter of `DeviceHealth::counters()` shares: its
	 * fields are the count under `count`, always sent, so a quiet hour clears
	 * the server's, and the seconds since the last under `ago` while there
	 * is one. Elapsed time only, so it reads `Date.now()`, never the site's
	 * clock.
	 *
	 * @param {string}   count The count's key in the report.
	 * @param {string}   ago   The key of the seconds since the last.
	 * @param {Function} [clock] Returns the time in milliseconds.
	 * @return {{add: Function, size: Function, fields: Function}} The counter.
	 */
	function lastHour( count, ago, clock ) {
		var read = clock || function () {
			return Date.now();
		};
		var seen = [];
		function recent() {
			var now = read();
			seen = seen.filter( function ( at ) {
				return now - at < LAST_HOUR;
			} );
			return now;
		}
		return {
			add: function () {
				seen.push( read() );
			},
			size: function () {
				recent();
				return seen.length;
			},
			fields: function () {
				var now = recent();
				var fields = {};
				fields[ count ] = seen.length;
				if ( seen.length ) {
					fields[ ago ] = Math.max( 0, Math.round( ( now - seen[ seen.length - 1 ] ) / 1000 ) );
				}
				return fields;
			},
		};
	}

	/**
	 * The pairing screen's Install the app button (#792). Chrome and Edge 158
	 * or later on a desktop offer `navigator.install()`, which installs the
	 * page's own app (its manifest declares an `id`), the one that may play
	 * sound without a tap. The button shows only where the API exists and
	 * the page is not already running installed; it goes away once the app is
	 * installed, stays after a cancel, and goes away on any other refusal,
	 * when the address bar's Install icon is still there.
	 *
	 * @param {?HTMLElement} button The button, or null.
	 * @param {Window}       win    The window.
	 * @return {boolean} Whether the button is offered.
	 */
	function installButton( button, win ) {
		var nav = win.navigator || {};
		var installed = typeof win.matchMedia === 'function' && ( win.matchMedia( '(display-mode: standalone)' ).matches || win.matchMedia( '(display-mode: fullscreen)' ).matches );
		if ( ! button || typeof nav.install !== 'function' || installed ) {
			return false;
		}
		button.hidden = false;
		button.addEventListener( 'click', function () {
			nav.install().then( function () {
				button.hidden = true;
			}, function ( error ) {
				if ( ! error || error.name !== 'AbortError' ) {
					button.hidden = true;
				}
			} );
		} );
		return true;
	}

	var api = {
		createDevice: createDevice,
		installButton: installButton,
		lastHour: lastHour,
		LAST_HOUR: LAST_HOUR,
		fitHeight: fitHeight,
		normalizeCode: normalizeCode,
		keyboard: keyboard,
		rowsOf: rowsOf,
		TOKEN_KEY: TOKEN_KEY,
		OFFSET_KEY: OFFSET_KEY,
		TIME_HEADER: TIME_HEADER,
		REVISION_HEADER: REVISION_HEADER,
		RELOAD_KEY: RELOAD_KEY,
		RELOAD_GUARD: RELOAD_GUARD,
		SOUND_KEY: SOUND_KEY,
		HEALTH_EVERY: HEALTH_EVERY,
		REQUEST_TIMEOUT: REQUEST_TIMEOUT,
	};

	if ( typeof module === 'object' && module.exports ) {
		module.exports = api;
		return;
	}

	root.WaitCast = root.WaitCast || {};
	root.WaitCast.keyboard = keyboard;
	root.WaitCast.lastHour = lastHour;
	fitHeight( root );
	var controller = createDevice( {
		window: root,
		config: root.waitcastDevice || {},
		fetch: root.fetch.bind( root ),
	} );
	root.WaitCast.device = controller;
	controller.boot();
	installButton( root.document.querySelector( '[data-wc-part="install"]' ), root );
}( typeof window !== 'undefined' ? window : this ) );
