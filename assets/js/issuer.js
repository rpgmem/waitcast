/**
 * The issuer app: how the person will be served, the service, the full name,
 * and the ticket; or a booking's code, read from a handheld reader or the
 * camera (#60), which gives the name and, when the booking's calendar is
 * linked to one, the service.
 *
 * It starts when the device page reports a paired device of the issuer kind
 * (`waitcast:device`), and reaches the routes through the device controller,
 * so the token and its rotation stay in one place. The location's state is
 * asked again every POLL_EVERY; a person who walks away is returned to the
 * start after IDLE_STEPS, and the issued ticket stays IDLE_ISSUED.
 *
 * The name is typed on the page's own keyboard: the device's keyboard stays
 * closed (`inputmode="none"`), and the dead keys ´ ~ ^ compose the accented
 * letters of a Portuguese name.
 */
( function ( root ) {
	'use strict';

	var POLL_EVERY = 30 * 1000;
	var IDLE_STEPS = 45 * 1000;
	var IDLE_ISSUED = 15;
	var CLOCK_EVERY = 15 * 1000;
	var NAME_MAX = 100;

	// The keyboard's letter rows; the space, delete and clear keys are buttons
	// of the template.
	var NAME_ROWS = [ 'QWERTYUIOP´', 'ASDFGHJKLÇ~', 'ZXCVBNM^-\'' ];

	var DEAD = {
		'´': { a: 'á', e: 'é', i: 'í', o: 'ó', u: 'ú' },
		'~': { a: 'ã', o: 'õ', n: 'ñ' },
		'^': { a: 'â', e: 'ê', o: 'ô' },
	};

	// Issuer::NAME_PATTERN, the same rule the site applies.
	var FULL_NAME = /^\p{L}[\p{L}'’-]*(?: \p{L}[\p{L}'’-]*)+$/u;

	/**
	 * A letter with a dead key's accent, or the letter alone when the accent
	 * does not go on it.
	 *
	 * @param {string} dead   The dead key.
	 * @param {string} letter The letter.
	 * @return {string} The composed letter.
	 */
	function compose( dead, letter ) {
		var table = DEAD[ dead ] || {};
		var lower = letter.toLowerCase();
		var out = table[ lower ];
		if ( ! out ) {
			return letter;
		}
		return lower === letter ? out : out.toUpperCase();
	}

	/**
	 * A name as a person writes it: a capital at the start of each part,
	 * small letters after it.
	 *
	 * @param {string} text The name.
	 * @return {string} The name.
	 */
	function capitalize( text ) {
		var start = true;
		return Array.from( String( text ) ).map( function ( c ) {
			var out = start ? c.toUpperCase() : c.toLowerCase();
			start = ' ' === c || '-' === c;
			return out;
		} ).join( '' );
	}

	/**
	 * A name as the site keeps it: single spaces, trimmed, at most NAME_MAX.
	 *
	 * @param {string} text The name.
	 * @return {string} The name.
	 */
	function cleanName( text ) {
		return Array.from( String( text || '' ).replace( /\s+/g, ' ' ).trim() ).slice( 0, NAME_MAX ).join( '' );
	}

	/**
	 * Whether a name has two words or more, as the site requires.
	 *
	 * @param {string} text The name.
	 * @return {boolean} Whether it is a full name.
	 */
	function isFullName( text ) {
		return FULL_NAME.test( cleanName( text ) );
	}

	/**
	 * Fill `%d` / `%s` in a string, in order, or `%1$d` by position, as a
	 * translation may reorder them.
	 *
	 * @param {string} text   The string.
	 * @param {...*}   values The values.
	 * @return {string} The string.
	 */
	function format( text ) {
		var values = Array.prototype.slice.call( arguments, 1 );
		var next = 0;
		return String( text || '' ).replace( /%(?:(\d+)\$)?[ds]/g, function ( match, position ) {
			var index = position ? Number( position ) - 1 : next++;
			return index < values.length ? String( values[ index ] ) : '';
		} );
	}

	/**
	 * The words for a service's wait.
	 *
	 * @param {?{ahead: number, minutes: ?number}} wait    The estimate.
	 * @param {Object}                              strings The strings.
	 * @return {string} The text, empty when there is no estimate.
	 */
	function waitText( wait, strings ) {
		if ( ! wait ) {
			return '';
		}
		if ( 0 === wait.ahead ) {
			return strings.noWait;
		}
		if ( null === wait.minutes || undefined === wait.minutes ) {
			return '';
		}
		return format( strings.waitAbout, Math.max( 1, wait.minutes ) );
	}

	/**
	 * The words for the people ahead of an issued ticket.
	 *
	 * @param {number} ahead   People ahead.
	 * @param {Object} strings The strings.
	 * @return {string} The text.
	 */
	function aheadText( ahead, strings ) {
		if ( ahead < 1 ) {
			return strings.aheadNone;
		}
		return 1 === ahead ? strings.aheadOne : format( strings.aheadMany, ahead );
	}

	/**
	 * A date formatter in the site's language and time zone, or the device's
	 * when the browser does not know the site's zone.
	 *
	 * @param {Object} config  The page's data (locale, timezone).
	 * @param {Object} options Intl options.
	 * @return {Intl.DateTimeFormat} The formatter.
	 */
	function dateFormat( config, options ) {
		var locale = config.locale || undefined;
		try {
			return new Intl.DateTimeFormat( locale, Object.assign( { timeZone: config.timezone }, options ) );
		} catch {
			try {
				return new Intl.DateTimeFormat( locale, options );
			} catch {
				return new Intl.DateTimeFormat( undefined, options );
			}
		}
	}

	/**
	 * The issuer's controller.
	 *
	 * @param {Object}   env          What it runs against.
	 * @param {Window}   env.window   The window.
	 * @param {Object}   env.config   The page's data (strings, locale, timezone).
	 * @param {Object}   env.device   The device controller (request(), device()).
	 * @param {Function} env.keyboard The device page's keyboard builder.
	 * @return {Object} The controller.
	 */
	function createIssuer( env ) {
		var win = env.window;
		var doc = win.document;
		var config = env.config || {};
		var strings = config.strings || {};
		var data = null;
		var step = 'type';
		var kind = null;
		var service = null;
		var name = '';
		var dead = null;
		var busy = false;
		var reading = false;
		// The booking read (#60): its code, the name it gives and the linked
		// service, or null. Held in memory only, until the ticket or a reset.
		var booking = null;
		var bound = false;
		var timers = { poll: null, clock: null, idle: null, countdown: null };

		function part( key ) {
			return doc.querySelector( '[data-wc-issuer="' + key + '"]' );
		}

		function text( key, value ) {
			var el = part( key );
			if ( el ) {
				el.textContent = value || '';
			}
		}

		/**
		 * Show the follow QR of a ticket, or clear it (#40). It needs
		 * `WaitCast.qr`, from qr.js; without it the ticket shows alone.
		 *
		 * @param {string} [address] The ticket's follow address; none clears.
		 */
		function follow( address ) {
			var figure = part( 'follow' );
			var holder = part( 'follow-code' );
			if ( ! figure || ! holder ) {
				return;
			}
			holder.textContent = '';
			var svg = address && win.WaitCast && 'function' === typeof win.WaitCast.qr ? win.WaitCast.qr( address, doc ) : null;
			if ( svg ) {
				holder.appendChild( svg );
			}
			figure.hidden = ! svg;
		}

		/**
		 * Draw the site's logo in the header, once: the page names it in
		 * `config.logo`, and without one the header shows the location alone.
		 */
		function drawLogo() {
			var holder = part( 'logo' );
			if ( ! holder || ! config.logo || holder.firstChild ) {
				return;
			}
			var img = doc.createElement( 'img' );
			img.src = config.logo;
			img.alt = config.site || '';
			holder.appendChild( img );
			holder.hidden = false;
		}

		function clear( timer ) {
			if ( timers[ timer ] ) {
				win.clearInterval( timers[ timer ] );
				win.clearTimeout( timers[ timer ] );
				timers[ timer ] = null;
			}
		}

		function serviceById( id ) {
			var services = data && data.services ? data.services : [];
			for ( var i = 0; i < services.length; i++ ) {
				if ( services[ i ].id === id ) {
					return services[ i ];
				}
			}
			return null;
		}

		function header() {
			var numbers = { type: 1, service: 2, name: 3 };
			// A booking skips the name, and maybe the service: no count.
			text( 'step', ! booking && numbers[ step ] ? format( strings.step, numbers[ step ], 3 ) : '' );
			var back = part( 'back' );
			if ( back ) {
				back.hidden = ! midway();
			}
			var chip = part( 'chip' );
			if ( chip ) {
				var label = kind && 'type' !== step ? strings[ kind ] : '';
				if ( 'name' === step && service ) {
					label += ' · ' + service.name;
				}
				if ( booking && ( 'type' === step || 'service' === step ) ) {
					label = ( label ? label + ' · ' : '' ) + format( strings.bookingFor, booking.name );
				}
				chip.textContent = label;
				chip.hidden = '' === label;
				chip.classList.toggle( 'is-priority', 'priority' === kind && 'type' !== step );
			}
		}

		/**
		 * Whether the person is halfway through a ticket: Back shows, and
		 * walking away returns to the start.
		 *
		 * @return {boolean} Whether a step past the first is open.
		 */
		function midway() {
			return 'service' === step || 'name' === step || 'booking' === step || ( 'type' === step && !! booking );
		}

		function armIdle() {
			clear( 'idle' );
			if ( midway() ) {
				timers.idle = win.setTimeout( function () {
					go( 'type' );
				}, IDLE_STEPS );
			}
		}

		/**
		 * Show a step.
		 *
		 * @param {string}  next          type, booking, service, name, issued or closed.
		 * @param {boolean} [keepBooking] Keep the booking read (the kind step after it).
		 */
		function go( next, keepBooking ) {
			step = next;
			// The name leaves the screen as soon as the ticket is out.
			if ( 'type' === next || 'closed' === next || 'issued' === next || 'booking' === next ) {
				kind = null;
				service = null;
				typeName( 'clear' );
				if ( ! keepBooking ) {
					booking = null;
				}
			}
			if ( 'issued' !== next ) {
				clear( 'countdown' );
				// The follow address leaves the screen with the ticket.
				follow( '' );
			}
			doc.querySelectorAll( '[data-wc-screen]' ).forEach( function ( screen ) {
				screen.hidden = screen.getAttribute( 'data-wc-screen' ) !== next;
			} );
			if ( 'service' === next ) {
				renderServices();
			}
			if ( 'closed' === next ) {
				renderClosed();
			}
			if ( 'booking' === next ) {
				openBooking();
			}
			text( 'name-error', '' );
			text( 'flow-error', '' );
			header();
			armIdle();
		}

		/**
		 * Whether Site PWA's device library can read a code with the camera.
		 *
		 * @return {boolean} Whether the camera button shows.
		 */
		function canScan() {
			var api = win.SitePwa;
			if ( ! api || ! ( api.api >= 1 ) || 'function' !== typeof api.scan ) {
				return false;
			}
			return 'function' !== typeof api.supports || !! api.supports( 'scan' );
		}

		function openBooking() {
			var input = part( 'booking-code' );
			if ( input ) {
				input.value = '';
				input.focus();
			}
			var camera = part( 'camera' );
			if ( camera ) {
				camera.hidden = ! canScan();
			}
			text( 'booking-error', '' );
		}

		/**
		 * Read a booking's code: who it is for and the linked service, then
		 * the kind step. A refusal stays on the booking screen.
		 *
		 * @param {string} code The text a reader or the camera read.
		 * @return {Promise<boolean>} Whether the booking can give a ticket.
		 */
		function read( code ) {
			var input = part( 'booking-code' );
			if ( input ) {
				// The code never stays on the screen.
				input.value = '';
			}
			code = String( code || '' ).trim();
			if ( reading || 'booking' !== step || '' === code ) {
				return Promise.resolve( false );
			}
			reading = true;
			text( 'booking-error', strings.reading );
			function refused( message ) {
				reading = false;
				text( 'booking-error', message );
				return false;
			}
			return env.device.request( 'issuer/booking', { method: 'POST', body: { code: code } } ).then( function ( answer ) {
				if ( answer.ok && answer.data && answer.data.name ) {
					reading = false;
					if ( 'booking' !== step ) {
						// The person walked away while it was read.
						return false;
					}
					booking = { code: code, name: answer.data.name, service: answer.data.service || null };
					go( 'type', true );
					return true;
				}
				if ( 429 === answer.status ) {
					return refused( strings.rate );
				}
				return refused( answer.status < 500 && answer.data && answer.data.message ? answer.data.message : strings.readFailed );
			}, function () {
				return refused( strings.readFailed );
			} );
		}

		function camera() {
			if ( ! canScan() || reading ) {
				return Promise.resolve( false );
			}
			text( 'booking-error', '' );
			return Promise.resolve( win.SitePwa.scan( { hint: strings.scanHint } ) ).then( function ( result ) {
				if ( result && result.ok && result.value ) {
					return read( result.value.text );
				}
				if ( ! result || 'cancelled' !== result.error ) {
					text( 'booking-error', strings.cameraFailed );
				}
				return false;
			}, function () {
				text( 'booking-error', strings.cameraFailed );
				return false;
			} );
		}

		/**
		 * Issue the ticket of the booking read, for the kind chosen and the
		 * service linked or chosen. The site reads the code again, so the
		 * name is the source's, never this page's.
		 *
		 * @param {number} id The service.
		 * @return {Promise<boolean>} Whether a ticket was issued.
		 */
		function issueBooking( id ) {
			if ( busy || ! booking || ! kind ) {
				return Promise.resolve( false );
			}
			busy = true;
			text( 'flow-error', strings.issuing );
			return env.device.request( 'issuer/booking/ticket', {
				method: 'POST',
				body: { code: booking.code, service: id, type: kind },
			} ).then( function ( answer ) {
				busy = false;
				if ( answer.ok && answer.data && answer.data.code ) {
					showIssued( answer.data );
					refresh();
					return true;
				}
				if ( 429 === answer.status ) {
					text( 'flow-error', strings.rate );
					return false;
				}
				if ( answer.status < 500 && answer.data && answer.data.message ) {
					// The booking was refused since it was read: read another.
					go( 'booking' );
					text( 'booking-error', answer.data.message );
					return false;
				}
				text( 'flow-error', strings.failed );
				return false;
			}, function () {
				busy = false;
				text( 'flow-error', strings.failed );
				return false;
			} );
		}

		function renderServices() {
			var list = part( 'services' );
			var template = part( 'service-template' );
			if ( ! list || ! template ) {
				return;
			}
			list.textContent = '';
			var services = data && data.services ? data.services : [];
			if ( ! services.length ) {
				var empty = doc.createElement( 'p' );
				empty.className = 'wc-muted';
				empty.textContent = strings.noServices;
				list.appendChild( empty );
				return;
			}
			services.forEach( function ( item ) {
				var button = template.content.firstElementChild.cloneNode( true );
				button.setAttribute( 'data-wc-service', String( item.id ) );
				button.querySelector( '[data-wc-field="name"]' ).textContent = item.name;
				var wait = waitText( item.waits ? item.waits[ kind ] : null, strings );
				var line = button.querySelector( '[data-wc-field="wait"]' );
				button.querySelector( '[data-wc-field="wait-text"]' ).textContent = wait;
				line.hidden = '' === wait;
				list.appendChild( button );
			} );
		}

		function renderClosed() {
			if ( ! data || ! data.location ) {
				text( 'closed-text', strings.noLocation );
				return;
			}
			if ( data.next_opening ) {
				var when = dateFormat( config, { weekday: 'long', day: 'numeric', month: 'long', hour: '2-digit', minute: '2-digit' } ).format( new Date( data.next_opening * 1000 ) );
				text( 'closed-text', format( strings.closedAt, when ) );
				return;
			}
			text( 'closed-text', strings.closedUnknown );
		}

		/**
		 * Take the location's state in, and move to or from the closed screen.
		 *
		 * @param {Object} state The answer of GET issuer.
		 */
		function apply( state ) {
			data = state;
			text( 'location', state.location ? state.location.name : '' );
			var card = part( 'booking-card' );
			if ( card ) {
				card.hidden = ! state.bookings;
			}
			var open = !! ( state.location && state.issuing );
			if ( ! open && ( 'type' === step || 'closed' === step ) ) {
				go( 'closed' );
			} else if ( open && 'closed' === step ) {
				go( 'type' );
			} else if ( 'service' === step ) {
				renderServices();
			}
		}

		/**
		 * Ask the site for the location's state.
		 *
		 * @return {Promise<void>} Settles when the answer is in.
		 */
		function refresh() {
			if ( ! env.device.device() ) {
				stop();
				return Promise.resolve();
			}
			return env.device.request( 'issuer' ).then( function ( answer ) {
				if ( answer.ok && answer.data ) {
					apply( answer.data );
				}
				renew();
			}, function () {
				// The last state stays until the site answers again.
			} );
		}

		/**
		 * Reload into a newer device page while the issuer sits on its start
		 * or closed screen, with nobody halfway through taking a ticket
		 * (#278). The device controller adds its once-per-revision guard; an
		 * issuer plays no sound, so the sound guard does not apply.
		 *
		 * @return {boolean} Whether the page reloads.
		 */
		function renew() {
			var device = env.device;
			if ( ! device || 'function' !== typeof device.outdated || ! device.outdated() ) {
				return false;
			}
			if ( 'type' !== step && 'closed' !== step ) {
				return false;
			}
			return device.update();
		}

		function tick() {
			text( 'clock', dateFormat( config, { hour: '2-digit', minute: '2-digit' } ).format( new Date() ) );
		}

		function showName() {
			var input = part( 'name' );
			if ( input ) {
				input.value = name;
			}
			doc.querySelectorAll( '[data-wc-issuer="name-keys"] [data-wc-key]' ).forEach( function ( key ) {
				var armed = key.getAttribute( 'data-wc-key' ) === dead;
				key.classList.toggle( 'is-armed', armed );
				if ( DEAD[ key.getAttribute( 'data-wc-key' ) ] ) {
					key.setAttribute( 'aria-pressed', armed ? 'true' : 'false' );
				}
			} );
		}

		/**
		 * Press a key of the name keyboard.
		 *
		 * @param {string} key A letter, a dead key, space, backspace or clear.
		 */
		function typeName( key ) {
			if ( DEAD[ key ] ) {
				dead = dead === key ? null : key;
			} else if ( 'clear' === key ) {
				name = '';
				dead = null;
			} else if ( 'backspace' === key ) {
				name = Array.from( name ).slice( 0, -1 ).join( '' );
				dead = null;
			} else if ( 'space' === key ) {
				if ( name && ' ' !== name.slice( -1 ) ) {
					name += ' ';
				}
				dead = null;
			} else if ( Array.from( name ).length < NAME_MAX ) {
				name = capitalize( name + ( dead ? compose( dead, key ) : key ) );
				dead = null;
			}
			text( 'name-error', '' );
			showName();
		}

		function showIssued( ticket ) {
			text( 'code', ticket.code );
			text( 'ticket-service', ( strings[ ticket.type ] || '' ) + ' · ' + ticket.service );
			var line = aheadText( ticket.ahead, strings );
			if ( ticket.ahead > 0 && null !== ticket.minutes && undefined !== ticket.minutes ) {
				line += ' · ' + format( strings.estimate, Math.max( 1, ticket.minutes ) );
			}
			text( 'ahead', line );
			follow( ticket.follow );
			go( 'issued' );
			var left = IDLE_ISSUED;
			text( 'countdown', format( strings.returning, left ) );
			timers.countdown = win.setInterval( function () {
				left -= 1;
				if ( left <= 0 ) {
					go( 'type' );
					return;
				}
				text( 'countdown', format( strings.returning, left ) );
			}, 1000 );
		}

		/**
		 * Issue the ticket for the chosen kind, service and name.
		 *
		 * @return {Promise<boolean>} Whether a ticket was issued.
		 */
		function issue() {
			if ( busy || ! kind || ! service ) {
				return Promise.resolve( false );
			}
			if ( ! isFullName( name ) ) {
				text( 'name-error', strings.nameShort );
				return Promise.resolve( false );
			}
			busy = true;
			var button = part( 'issue' );
			if ( button ) {
				button.disabled = true;
			}
			text( 'name-error', strings.issuing );
			function done( message ) {
				busy = false;
				if ( button ) {
					button.disabled = false;
				}
				text( 'name-error', message );
				return false;
			}
			return env.device.request( 'issuer/tickets', {
				method: 'POST',
				body: { service: service.id, type: kind, name: cleanName( name ) },
			} ).then( function ( answer ) {
				if ( answer.ok && answer.data && answer.data.code ) {
					done( '' );
					showIssued( answer.data );
					refresh();
					return true;
				}
				if ( 429 === answer.status ) {
					return done( strings.rate );
				}
				return done( answer.status < 500 && answer.data && answer.data.message ? answer.data.message : strings.failed );
			}, function () {
				return done( strings.failed );
			} );
		}

		function bind() {
			bound = true;
			var section = part( 'root' );
			var keys = part( 'name-keys' );
			if ( keys ) {
				env.keyboard( keys, NAME_ROWS.map( function ( row ) {
					return Array.from( row );
				} ), typeName );
			}
			section.addEventListener( 'click', function ( event ) {
				var target = event.target.closest( 'button' );
				if ( ! target || ! section.contains( target ) ) {
					return;
				}
				if ( target.hasAttribute( 'data-wc-type' ) ) {
					kind = target.getAttribute( 'data-wc-type' );
					if ( booking && booking.service ) {
						issueBooking( booking.service );
					} else {
						go( 'service', true );
					}
				} else if ( target.hasAttribute( 'data-wc-service' ) ) {
					service = serviceById( Number( target.getAttribute( 'data-wc-service' ) ) );
					if ( service && booking ) {
						issueBooking( service.id );
					} else if ( service ) {
						go( 'name' );
					}
				} else if ( 'booking-start' === target.getAttribute( 'data-wc-issuer' ) ) {
					go( 'booking' );
				} else if ( 'camera' === target.getAttribute( 'data-wc-issuer' ) ) {
					camera();
				} else if ( 'back' === target.getAttribute( 'data-wc-issuer' ) ) {
					if ( 'name' === step ) {
						go( 'service' );
					} else if ( 'service' === step && booking ) {
						go( 'type', true );
					} else {
						go( 'type' );
					}
				} else if ( 'done' === target.getAttribute( 'data-wc-issuer' ) ) {
					go( 'type' );
				} else if ( target.hasAttribute( 'data-wc-key' ) && ! ( keys && keys.contains( target ) ) ) {
					typeName( target.getAttribute( 'data-wc-key' ) );
				}
			} );
			section.addEventListener( 'pointerdown', armIdle );
			var form = part( 'name-form' );
			if ( form ) {
				form.addEventListener( 'submit', function ( event ) {
					event.preventDefault();
					issue();
				} );
			}
			var bookingForm = part( 'booking-form' );
			var bookingCode = part( 'booking-code' );
			if ( bookingForm && bookingCode ) {
				// A handheld reader types the code and an Enter.
				bookingForm.addEventListener( 'submit', function ( event ) {
					event.preventDefault();
					read( bookingCode.value );
				} );
				bookingCode.addEventListener( 'input', armIdle );
				// The field keeps the focus, so the next read lands in it.
				bookingCode.addEventListener( 'blur', function () {
					win.setTimeout( function () {
						if ( 'booking' === step && doc.activeElement !== bookingCode ) {
							bookingCode.focus();
						}
					}, 0 );
				} );
			}
			var input = part( 'name' );
			if ( input ) {
				input.addEventListener( 'input', function () {
					// A physical keyboard, where a totem has one.
					name = capitalize( Array.from( input.value.replace( /[^\p{L}'’ -]/gu, '' ) ).slice( 0, NAME_MAX ).join( '' ) );
					showName();
					armIdle();
				} );
			}
		}

		/**
		 * Take the screen over from the device page and start the timers.
		 *
		 * @return {Promise<void>} Settles when the first state is in.
		 */
		function start() {
			if ( ! bound ) {
				bind();
			}
			stop();
			var paired = doc.querySelector( '[data-wc-part="paired"]' );
			if ( paired ) {
				paired.hidden = true;
			}
			part( 'root' ).hidden = false;
			drawLogo();
			go( 'type' );
			tick();
			timers.clock = win.setInterval( tick, CLOCK_EVERY );
			timers.poll = win.setInterval( refresh, POLL_EVERY );
			return refresh();
		}

		/**
		 * Stop every timer: the device is no longer paired.
		 */
		function stop() {
			Object.keys( timers ).forEach( clear );
		}

		return {
			start: start,
			stop: stop,
			refresh: refresh,
			go: go,
			type: typeName,
			issue: issue,
			read: read,
			state: function () {
				return { step: step, kind: kind, service: service, name: name, dead: dead, data: data, booking: booking };
			},
		};
	}

	var api = {
		createIssuer: createIssuer,
		compose: compose,
		capitalize: capitalize,
		cleanName: cleanName,
		isFullName: isFullName,
		waitText: waitText,
		aheadText: aheadText,
		format: format,
		NAME_ROWS: NAME_ROWS,
		POLL_EVERY: POLL_EVERY,
		IDLE_STEPS: IDLE_STEPS,
		IDLE_ISSUED: IDLE_ISSUED,
	};

	if ( typeof module === 'object' && module.exports ) {
		module.exports = api;
		return;
	}

	var waitcast = root.WaitCast || {};
	var issuer = null;
	function begin( device ) {
		if ( ! device || 'issuer' !== device.kind || ! waitcast.device ) {
			return;
		}
		issuer = issuer || createIssuer( {
			window: root,
			config: root.waitcastIssuer || {},
			device: waitcast.device,
			keyboard: waitcast.keyboard,
		} );
		issuer.start();
	}
	root.document.addEventListener( 'waitcast:device', function ( event ) {
		begin( event.detail );
	} );
	begin( waitcast.device ? waitcast.device.device() : null );
}( typeof window !== 'undefined' ? window : this ) );
