/**
 * The panel's diagnostic card (#292): what the panel knows about itself,
 * shown in a corner while a manager asked for it from Devices.
 *
 * The panel says `waitcast:diagnostic` with `{ id, seconds, location, read }`
 * when the board carries a card and null when it leaves. Opening a new card
 * sends a health report at once, so Devices shows the same figures. The card
 * steps aside while the panel calls, shows a message or an emergency notice
 * (`is-calling`, `has-message`, `has-emergency` on the panel's root), and
 * comes back after. It shows no name, no token and no address.
 *
 * The labels live in the template (`templates/device.php`); the words a
 * value needs (yes, no, the units) in its data attributes, so the script
 * holds no strings.
 *
 * @package WaitCast
 */
( function ( root ) {
	'use strict';

	var REFRESH = 2 * 1000;
	var ASIDE = [ 'is-calling', 'has-message', 'has-emergency' ];
	var format = 'undefined' !== typeof module && module.exports ? require( './format.js' ).format : root.WaitCast.format;

	/**
	 * Bytes as megabytes with one decimal.
	 *
	 * @param {number} bytes The bytes.
	 * @return {string} The size.
	 */
	function megabytes( bytes ) {
		return ( Math.max( 0, Number( bytes ) || 0 ) / 1048576 ).toFixed( 1 ) + ' MB';
	}

	/**
	 * A moment as a time of day in the site's language and time zone (#707),
	 * or the device's zone when the browser does not know the site's.
	 *
	 * @param {number} now    Milliseconds since the epoch.
	 * @param {Object} config The panel's data (locale, timezone).
	 * @return {string} The time.
	 */
	function siteTime( now, config ) {
		var options = { hour: '2-digit', minute: '2-digit', second: '2-digit' };
		try {
			return new Intl.DateTimeFormat( config.locale || undefined, Object.assign( { timeZone: config.timezone }, options ) ).format( new Date( now ) );
		} catch {
			return new Date( now ).toLocaleTimeString();
		}
	}

	/**
	 * The card.
	 *
	 * @param {Object}  env        The environment.
	 * @param {Window}  env.window The window.
	 * @param {Object}  env.device The device controller (WaitCast.device).
	 * @param {Element} env.card   The card's element.
	 * @param {Element} env.panel  The panel's root, read for the step aside.
	 * @param {Object}  env.config The panel's data (locale, timezone).
	 * @return {Object} The card's controls.
	 */
	function createDiagnostic( env ) {
		var win = env.window;
		var card = env.card;
		var current = null;
		var timers = { end: null, tick: null };
		var health = {};

		function words( name ) {
			return card.getAttribute( 'data-wc-' + name ) || '';
		}

		function yes( value ) {
			if ( true === value ) {
				return words( 'yes' );
			}
			return false === value ? words( 'no' ) : words( 'unknown' );
		}

		function clear( name ) {
			if ( timers[ name ] ) {
				win.clearTimeout( timers[ name ] );
				win.clearInterval( timers[ name ] );
				timers[ name ] = null;
			}
		}

		/**
		 * Whether the panel shows something the card must not cover.
		 *
		 * @return {boolean} Whether it does.
		 */
		function aside() {
			return !! env.panel && ASIDE.some( function ( name ) {
				return env.panel.classList.contains( name );
			} );
		}

		/**
		 * What the card says, field => text.
		 *
		 * @return {Object} The values.
		 */
		function values() {
			var device = env.device;
			var about = device && 'function' === typeof device.about ? device.about() : {};
			var panel = current && 'function' === typeof current.read ? current.read() || {} : {};
			var site = win.SitePwa;
			var content = win.WaitCast && win.WaitCast.content ? win.WaitCast.content.state() : null;
			var shown = content && content.shown ? content.shown : null;
			var step = content && content.step ? content.step.name : '';
			var connection = win.navigator && win.navigator.connection ? win.navigator.connection.effectiveType : '';
			var now = device && 'function' === typeof device.now ? device.now() : Date.now();
			var offset = Number( health.clock_offset );
			var screen = win.screen || {};
			var stalled = Number( health.stalled_items ) || 0;
			var sound = '';
			try {
				sound = win.localStorage.getItem( 'waitcast-sound' ) || '';
			} catch {
				// Unknown without storage.
			}
			var all = {
				location: current ? current.location || '' : '',
				panel: about.label || '',
				version: about.version || '',
				revision: about.revision || '',
				site_pwa: site && site.api >= 1 ? String( site.api ) : words( 'no' ),
				site_time: siteTime( now, env.config || {} ),
				clock_offset: isFinite( offset ) && '' !== health.clock_offset && undefined !== health.clock_offset ? format( words( 'seconds' ), [ offset ] ) : words( 'unknown' ),
				answered: panel.answered ? format( words( 'ago' ), [ Math.max( 0, Math.round( ( Date.now() - panel.answered ) / 1000 ) ) ] ) : words( 'unknown' ),
				network: connection || words( 'unknown' ),
				storage: undefined === health.cache_bytes ? words( 'unknown' ) : format( words( 'of' ), [ megabytes( health.cache_bytes ), megabytes( health.cache_limit ) ] ),
				pending: String( Number( health.pending_items ) || 0 ),
				excluded: String( Number( health.excluded_items ) || 0 ),
				rejected: String( Number( health.rejected_items ) || 0 ),
				stalled: stalled ? stalled + ( health.stall_step ? ' · ' + health.stall_step : '' ) : '0',
				playing: shown ? [ shown.kind, shown.title, step ].filter( Boolean ).join( ' · ' ) : ( step || words( 'unknown' ) ),
				voice: yes( undefined === health.voice ? null : !! health.voice ),
				sound: sound ? yes( 'free' === sound ) : words( 'unknown' ),
				fullscreen: yes( undefined === health.fullscreen ? null : !! health.fullscreen ),
				awake: yes( !! ( site && site.api >= 1 && 'function' === typeof site.keepAwake ) ),
				resolution: ( screen.width || 0 ) + ' × ' + ( screen.height || 0 ) + ( win.devicePixelRatio ? ' @' + win.devicePixelRatio + 'x' : '' ),
			};
			// Every failure counter of the report (#688), one line each as
			// the page lists them: the panel's own figure while it has it,
			// otherwise the report's.
			Array.prototype.forEach.call( card.querySelectorAll( '[data-wc-diag-count]' ), function ( el ) {
				var key = el.getAttribute( 'data-wc-diag' );
				all[ key ] = String( Number( undefined === panel[ key ] ? health[ key ] : panel[ key ] ) || 0 );
			} );
			return all;
		}

		/**
		 * Fill the card's fields and show it, or keep it aside.
		 */
		function draw() {
			if ( ! current ) {
				card.hidden = true;
				return;
			}
			var all = values();
			Array.prototype.forEach.call( card.querySelectorAll( '[data-wc-diag]' ), function ( el ) {
				var key = el.getAttribute( 'data-wc-diag' );
				el.textContent = undefined === all[ key ] ? '' : all[ key ];
			} );
			card.hidden = aside();
		}

		/**
		 * Read what the device would report, then draw.
		 *
		 * @return {Promise<void>} Settles when drawn.
		 */
		function refresh() {
			var device = env.device;
			var read = device && 'function' === typeof device.snapshot ? device.snapshot() : Promise.resolve( {} );
			return Promise.resolve( read ).then( function ( body ) {
				health = body || {};
			}, function () {} ).then( draw );
		}

		/**
		 * Show the card the board carries, or take it off.
		 *
		 * @param {?Object} detail `{ id, seconds, location, read }`, or null.
		 * @return {Promise<void>} Settles when drawn.
		 */
		function set( detail ) {
			var fresh = !! detail && ( ! current || current.id !== detail.id );
			clear( 'end' );
			clear( 'tick' );
			current = detail || null;
			if ( ! current ) {
				health = {};
				draw();
				return Promise.resolve();
			}
			timers.end = win.setTimeout( function () {
				timers.end = null;
				set( null );
			}, Math.max( 0, Number( current.seconds ) || 0 ) * 1000 );
			timers.tick = win.setInterval( refresh, REFRESH );
			if ( fresh && env.device && 'function' === typeof env.device.health ) {
				// Devices shows the same figures as the card.
				env.device.health();
			}
			return refresh();
		}

		return {
			set: set,
			draw: draw,
			values: values,
			state: function () {
				return { current: current, hidden: card.hidden };
			},
		};
	}

	var api = {
		createDiagnostic: createDiagnostic,
		megabytes: megabytes,
		siteTime: siteTime,
		REFRESH: REFRESH,
	};

	if ( typeof module === 'object' && module.exports ) {
		module.exports = api;
		return;
	}

	var doc = root.document;
	var diagnostic = null;
	function card() {
		if ( ! diagnostic ) {
			var el = doc.querySelector( '[data-wc-panel="diagnostic"]' );
			var waitcast = root.WaitCast || {};
			if ( ! el || ! waitcast.device ) {
				return null;
			}
			diagnostic = createDiagnostic( {
				window: root,
				device: waitcast.device,
				card: el,
				panel: doc.querySelector( '[data-wc-panel="root"]' ),
				config: root.waitcastPanel || {},
			} );
		}
		return diagnostic;
	}
	doc.addEventListener( 'waitcast:diagnostic', function ( event ) {
		var made = card();
		if ( made ) {
			made.set( event.detail || null );
		}
	} );
	// Step aside and back at once, rather than at the next refresh.
	[ 'waitcast:call', 'waitcast:message', 'waitcast:emergency', 'waitcast:speaking' ].forEach( function ( name ) {
		doc.addEventListener( name, function () {
			if ( diagnostic ) {
				root.setTimeout( diagnostic.draw, 0 );
			}
		} );
	} );
}( typeof window !== 'undefined' ? window : this ) );
