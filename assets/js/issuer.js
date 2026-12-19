/**
 * The issuer app: how the person will be served, the service, the full name,
 * and the ticket; or a booking's code, read from a handheld reader or the
 * camera (#60), which gives the name and, when the booking's calendar is
 * linked to one, the service.
 *
 * An issuer whose mode includes bookings (#306) also books a later day of a
 * calendar a source offers: the service it is linked to (#444), day, time, full name, e-mail, CPF or
 * RF, consent, then the receipt with its QR. WaitCast only carries these to
 * the source, which books on its own path. The CPF or RF is typed on a
 * keypad, never drawn in clear, and, like everything typed, leaves memory on
 * the receipt, Back and the idle return.
 *
 * An issuer that records access (#377) asks for an entry: the full name
 * where it is typed here, each field its settings ask for (CPF or RF,
 * e-mail, a photo from the front camera), then a confirmation with the notice
 * and the age declaration. An access-only issuer records the entry alone; one
 * that also serves the queue sends it with the ticket. Nothing is sent before
 * the confirmation, and the photo, like everything typed, leaves memory with
 * the entry, Back past its step or the idle return.
 *
 * It starts when the device page reports a paired device of the issuer kind
 * (`waitcast:device`), and reaches the routes through the device controller,
 * so the token and its rotation stay in one place. The location's state is
 * asked again when its change signal moves (#520): the screen reads that
 * small file every SIGNAL_EVERY and asks the route when it changes, at the
 * signal's heartbeat, at `changes_at` (the moment issuing turns on or off,
 * which no write marks) or when the file cannot be read; without a signal
 * it asks every POLL_EVERY. A person who walks away is returned to the
 * start after IDLE_STEPS, and the issued ticket stays IDLE_ISSUED.
 *
 * The name is typed on the page's own keyboard: the device's keyboard stays
 * closed (`inputmode="none"`), and the dead keys ´ ~ ^ compose the accented
 * letters of a Portuguese name.
 */
( function ( root ) {
	'use strict';

	var POLL_EVERY = 30 * 1000;
	// How often the change signal is read (#520), and how long a read may take.
	var SIGNAL_EVERY = 5 * 1000;
	var SIGNAL_TIMEOUT = 5 * 1000;
	// With no answer this long after the start, the issuer says it has no
	// connection instead of loading forever (#399). Until the site answers it
	// asks again RETRY_STEP after the first failure, one RETRY_STEP later after
	// each further one, and every RETRY_MAX once it gets there.
	var OFFLINE_AFTER = 30 * 1000;
	var RETRY_STEP = 5 * 1000;
	var RETRY_MAX = 30 * 1000;
	// The last closed state, kept to show the closed screen at once on a
	// reload (#399), and only for this long. It holds no personal data.
	var CACHE_KEY = 'waitcast-issuer-state';
	var CACHE_MAX_AGE = 12 * 60 * 60 * 1000;
	var IDLE_STEPS = 45 * 1000;
	var IDLE_ISSUED = 15;
	var CLOCK_EVERY = 15 * 1000;
	var NAME_MAX = 100;
	var EMAIL_MAX = 254;
	var IDLE_RECEIPT = 45;

	// The fields an access entry may ask for (#377), in the order they are
	// asked; each is off, optional or required on the issuer's settings.
	var ACCESS_FIELDS = [ 'document', 'email', 'photo' ];

	// The longest side of the photo sent, in pixels, and its JPEG quality:
	// well inside the site's limit (PhotoStore::MAX_BYTES, MAX_SIDE).
	var PHOTO_SIDE = 800;
	var PHOTO_QUALITY = 0.85;

	// The e-mail keyboard's rows; @, .com, .br, delete and clear are buttons
	// of the template.
	var EMAIL_ROWS = [ '1234567890', 'qwertyuiop', 'asdfghjkl.', 'zxcvbnm_-' ];

	// The order of the booking steps; `calendar` is skipped with one only.
	var BOOK_STEPS = [ 'calendar', 'day', 'slot', 'name', 'email', 'document', 'consent' ];

	// An address the site will accept (Booking::person() asks is_email()).
	var EMAIL = /^[^@\s]+@[^@\s.]+(?:\.[^@\s.]+)+$/;

	// A service's card colour as the server stores it (#345, #428).
	var CARD_COLOR = /^#[0-9a-f]{6}$/;

	// A level's colour is a slug of the issuer's palette (#503), never a value.
	var TIER_COLOR = /^[a-z]{1,12}$/;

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
	 * Whether an e-mail address looks complete.
	 *
	 * @param {string} text The address.
	 * @return {boolean} Whether it does.
	 */
	function isEmail( text ) {
		return EMAIL.test( String( text || '' ) );
	}

	/**
	 * Whether a CPF or RF has its length: 11 digits or 7.
	 *
	 * @param {string} digits The digits.
	 * @return {boolean} Whether it does.
	 */
	function isDocument( digits ) {
		return /^(?:\d{7}|\d{11})$/.test( String( digits || '' ) );
	}

	/**
	 * A CPF or RF as the screen shows it: one dot per digit, never a digit.
	 *
	 * @param {string} digits The digits.
	 * @return {string} The mask.
	 */
	function mask( digits ) {
		return '•'.repeat( String( digits || '' ).length );
	}

	/**
	 * The steps of a booking, given how many calendars are offered.
	 *
	 * @param {number} calendars How many calendars.
	 * @return {Array<string>} The steps, in order.
	 */
	function bookSteps( calendars ) {
		return calendars > 1 ? BOOK_STEPS.slice() : BOOK_STEPS.slice( 1 );
	}

	/**
	 * The steps of an access entry (#377): the CPF or RF first where it is
	 * asked, so a recurring visitor is found before typing anything else
	 * (#379), then the name where it is typed here, each other field the
	 * issuer asks for, and the confirmation.
	 *
	 * @param {Object|null} access   The `access` of GET issuer.
	 * @param {boolean}     withName Whether the name is one of the steps.
	 * @return {Array<string>} The steps, in order.
	 */
	function accessSteps( access, withName ) {
		var fields = access && access.fields ? access.fields : {};
		var asked = function ( field ) {
			return 'optional' === fields[ field ] || 'required' === fields[ field ];
		};
		var steps = asked( 'document' ) ? [ 'document' ] : [];
		if ( withName ) {
			steps.push( 'name' );
		}
		ACCESS_FIELDS.forEach( function ( field ) {
			if ( 'document' !== field && asked( field ) ) {
				steps.push( field );
			}
		} );
		steps.push( 'entry' );
		return steps;
	}

	/**
	 * The steps after a recurring visitor was found (#379): a photo when the
	 * one on record is due or did not match, then the confirmation. Nothing
	 * else is typed again.
	 *
	 * @param {Array<string>} steps    The entry's steps up to the found visitor.
	 * @param {Object}        known    What the lookup answered.
	 * @param {boolean}       mismatch Whether the photo did not match.
	 * @param {boolean}       photos   Whether the issuer takes photos.
	 * @return {Array<string>} The steps, in order.
	 */
	function knownSteps( steps, known, mismatch, photos ) {
		var next = steps.slice( 0, steps.indexOf( 'known' ) + 1 );
		if ( photos && ( mismatch || known.photo_due ) ) {
			next.push( 'photo' );
		}
		next.push( 'entry' );
		return next;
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
	 * @param {?{ahead: ?number, minutes: ?number}} wait    The estimate; the
	 *                                                people ahead are null
	 *                                                when the issuer hides them.
	 * @param {Object}                               strings The strings.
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
	 * @param {?number} ahead   People ahead, null when the issuer hides them.
	 * @param {Object}  strings The strings.
	 * @return {string} The text, empty when hidden.
	 */
	/**
	 * Give the issued ticket's card its service's colour (#428), as its call
	 * will on the panels: the accent and its text colour on that card only.
	 * With no colour, or one that is not `#rrggbb`, the card keeps the
	 * issuer's accent, so a ticket never keeps the previous one's colour.
	 *
	 * @param {?Element} el     The card.
	 * @param {Object}   ticket The ticket, with `color` and `ink`.
	 */
	function paint( el, ticket ) {
		if ( ! el ) {
			return;
		}
		var color = CARD_COLOR.test( String( ticket.color || '' ) ) ? ticket.color : '';
		var ink = color && CARD_COLOR.test( String( ticket.ink || '' ) ) ? ticket.ink : '';
		if ( color && ink ) {
			el.style.setProperty( '--wc-accent', color );
			el.style.setProperty( '--wc-accent-ink', ink );
		} else {
			el.style.removeProperty( '--wc-accent' );
			el.style.removeProperty( '--wc-accent-ink' );
		}
	}

	function aheadText( ahead, strings ) {
		if ( null === ahead || undefined === ahead ) {
			return '';
		}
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
		// The priority level chosen (#503): its id, or null for a general
		// ticket and for a priority one that names none (the last level).
		var tier = null;
		var service = null;
		// The sector chosen (#585), and whether the location asks for one:
		// coded per sector with more than one queue offering a service.
		var sector = null;
		var grouping = false;
		var name = '';
		var dead = null;
		var busy = false;
		var reading = false;
		// The booking read (#60): its code, the name it gives and the linked
		// service, or null. Held in memory only, until the ticket or a reset.
		var booking = null;
		var bound = false;
		// Whether apply() is drawing the kept state, which it must not keep again.
		var cached = false;
		// Requests in a row that got no answer, for retry().
		var failures = 0;
		// When the first of those failures happened (elapsed time), or 0.
		var failingSince = 0;
		// How long since the route was last asked, counted in beats so that
		// only the timers measure it; whether a request to it is out; the
		// signal's address and its last value; and the `changes_at` already
		// asked for (#520).
		var since = 0;
		var asking = false;
		var signalUrl = null;
		var signalLast = null;
		var changesAsked = null;
		var timers = { poll: null, clock: null, idle: null, countdown: null, offline: null, retry: null };
		// The booking of a later day (#306): the calendars offered, then what
		// the person chose and typed. The document is digits only, never drawn.
		var calendars = [];
		// What the bookings' card opens (#430): a booking's QR, a later day.
		var offers = { qr: false, book: false };
		var flow = 'ticket';
		var plan = null;
		var email = '';
		var documentDigits = '';
		var sending = false;
		// An access entry being made (#377), with `flow` 'access': its steps,
		// the step Back returns to from the first, what the last one sends,
		// and the label of the header's chip. The photo is a JPEG data URL,
		// held in memory only, like everything typed.
		var capture = null;
		var photo = '';
		var stream = null;
		// A recurring visitor the CPF or RF found (#379): the first name, the
		// photo on record and whether a new one is due, held only while the
		// entry is made; and whether the operator said it is not this person.
		var known = null;
		var mismatch = false;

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
			if ( 'book' === flow ) {
				bookHeader();
				return;
			}
			if ( 'access' === flow ) {
				accessHeader();
				return;
			}
			// The bookings' choice (#430) is still the first step.
			// With sectors (#585) the sector comes first, and a sector with a
			// single service skips the service step.
			var skip = !! sector && 1 === sectorServices().length;
			var numbers = grouping ? { sector: 1, schedule: 1, type: 2, service: 3, name: skip ? 3 : 4 } : { type: 1, schedule: 1, service: 2, name: 3 };
			var total = grouping && ! skip ? 4 : 3;
			// A booking skips the name, and maybe the service: no count.
			text( 'step', ! booking && numbers[ step ] ? format( strings.step, numbers[ step ], total ) : '' );
			var back = part( 'back' );
			if ( back ) {
				back.hidden = ! midway();
			}
			var chip = part( 'chip' );
			if ( chip ) {
				var label = kind && 'type' !== step ? kindLabel() : '';
				if ( 'name' === step && service ) {
					label += ' · ' + service.name;
				}
				if ( sector && ( 'type' === step || 'service' === step ) ) {
					label = ( label ? label + ' · ' : '' ) + where( sector );
				}
				if ( booking && ( 'type' === step || 'service' === step ) ) {
					label = ( label ? label + ' · ' : '' ) + format( strings.bookingFor, booking.name );
				}
				chip.textContent = label;
				chip.hidden = '' === label;
				chip.classList.toggle( 'is-priority', 'priority' === kind && 'type' !== step );
				tint( chip, 'priority' === kind && 'type' !== step ? tierById( tier ) : null );
			}
		}

		/**
		 * The level of an id in the issuer's state, or null.
		 *
		 * @param {?string} id Level id.
		 * @return {?Object} The level.
		 */
		function tierById( id ) {
			var tiers = data && Array.isArray( data.tiers ) ? data.tiers : [];
			for ( var i = 0; i < tiers.length; i++ ) {
				if ( tiers[ i ].id === id ) {
					return tiers[ i ];
				}
			}
			return null;
		}

		/**
		 * What the chosen kind is called: the level's name for a priority
		 * ticket that chose one (#503), the kind's otherwise.
		 *
		 * @return {string} The label.
		 */
		function kindLabel() {
			var level = 'priority' === kind ? tierById( tier ) : null;
			return level ? level.name : strings[ kind ];
		}

		/**
		 * Give an element its level's colour class (#503), or none.
		 *
		 * @param {?Element} el    The element.
		 * @param {?Object}  level The level, with `color`.
		 */
		function tint( el, level ) {
			if ( ! el ) {
				return;
			}
			Array.from( el.classList ).forEach( function ( name ) {
				if ( 0 === name.indexOf( 'is-tier-' ) ) {
					el.classList.remove( name );
				}
			} );
			if ( level && TIER_COLOR.test( String( level.color || '' ) ) ) {
				el.classList.add( 'is-tier-' + level.color );
			}
		}

		/**
		 * Draw one card per priority level (#503), in calling order, from
		 * the template: the level's name, text and colour, and the icons of
		 * its groups. A state with no levels leaves the cards as they are.
		 */
		function renderTiers() {
			var box = part( 'tiers' );
			var template = part( 'tier-template' );
			if ( ! box || ! template || ! data || ! Array.isArray( data.tiers ) ) {
				return;
			}
			box.textContent = '';
			data.tiers.forEach( function ( level ) {
				var button = template.content.firstElementChild.cloneNode( true );
				button.setAttribute( 'data-wc-tier', String( level.id ) );
				button.querySelector( '[data-wc-field="name"]' ).textContent = level.name;
				button.querySelector( '[data-wc-field="text"]' ).textContent = level.text || '';
				var groups = Array.isArray( level.groups ) ? level.groups : [];
				button.querySelectorAll( '[data-wc-group]' ).forEach( function ( icon ) {
					if ( -1 === groups.indexOf( icon.getAttribute( 'data-wc-group' ) ) ) {
						icon.remove();
					}
				} );
				tint( button, level );
				box.appendChild( button );
			} );
		}

		/**
		 * Whether the person is halfway through a ticket: Back shows, and
		 * walking away returns to the start.
		 *
		 * @return {boolean} Whether a step past the first is open.
		 */
		function midway() {
			if ( 'book' === flow && -1 !== BOOK_STEPS.indexOf( step ) ) {
				return true;
			}
			if ( 'access' === flow && capture && -1 !== capture.steps.indexOf( step ) ) {
				return true;
			}
			return 'schedule' === step || 'service' === step || 'name' === step || 'booking' === step || ( 'type' === step && ( !! booking || !! sector ) );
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
		 * @param {string}  next          loading, offline, sector, type, schedule, booking, service, name, issued or closed.
		 * @param {boolean} [keepBooking] Keep the booking read (the kind step after it).
		 * @param {boolean} [keepSector]  Keep the sector chosen (the kind step after it, #585).
		 */
		function go( next, keepBooking, keepSector ) {
			// The start is the sector step where the location asks for one;
			// the kind step is then reached with a sector, or a booking read.
			if ( 'type' === next && ! keepSector ) {
				sector = null;
				if ( grouping && ! keepBooking ) {
					next = 'sector';
				}
			}
			step = next;
			// The name leaves the screen as soon as the ticket is out.
			if ( 'loading' === next || 'offline' === next || 'sector' === next || 'type' === next || 'schedule' === next || 'closed' === next || 'issued' === next || 'booking' === next || 'receipt' === next || 'entered' === next ) {
				kind = null;
				tier = null;
				service = null;
				if ( 'type' !== next ) {
					sector = null;
				}
				typeName( 'clear' );
				if ( ! keepBooking ) {
					booking = null;
				}
				// Everything typed for a booking leaves with it (#306).
				forgetBook();
				forgetKnown();
			}
			if ( 'issued' !== next && 'receipt' !== next && 'entered' !== next ) {
				clear( 'countdown' );
			}
			if ( 'issued' !== next ) {
				// The follow address leaves the screen with the ticket.
				follow( '' );
			}
			if ( 'receipt' !== next ) {
				receiptCode( '' );
			}
			if ( 'photo' !== next ) {
				// The camera is on only while the photo step shows.
				stopCamera();
			}
			doc.querySelectorAll( '[data-wc-screen]' ).forEach( function ( screen ) {
				screen.hidden = screen.getAttribute( 'data-wc-screen' ) !== next;
			} );
			if ( 'service' === next ) {
				renderServices();
			}
			if ( 'sector' === next ) {
				renderSectors();
			}
			if ( 'type' === next ) {
				bookingTiers();
			}
			if ( 'closed' === next ) {
				renderClosed();
			}
			if ( 'booking' === next ) {
				openBooking();
			}
			// Cleared before the step is filled, which may say something.
			[ 'name', 'flow', 'day', 'slot', 'email', 'document', 'consent', 'photo', 'entry' ].forEach( function ( key ) {
				text( key + '-error', '' );
			} );
			enterBookStep( next );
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
			return Promise.resolve( win.SitePwa.scan( { hint: strings.scanHint, facing: data && 'user' === data.camera ? 'user' : 'environment', switchable: !! ( data && true === data.camera_switch ) } ) ).then( function ( result ) {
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
				body: withCapture( { code: booking.code, service: id, type: kind } ),
			} ).then( function ( answer ) {
				busy = false;
				if ( answer.ok && answer.data && answer.data.code ) {
					text( 'flow-error', '' );
					showIssued( answer.data );
					refresh();
					return true;
				}
				if ( 429 === answer.status ) {
					text( 'flow-error', strings.rate );
					return false;
				}
				if ( refusedField( answer ) ) {
					text( 'flow-error', '' );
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

		/**
		 * Issue a booking's ticket, through the entry's steps first where the
		 * issuer records access (#377).
		 *
		 * @param {number} id     The service.
		 * @param {string} before The step Back returns to from the entry.
		 * @return {Promise<boolean>|undefined} What issuing answered, when it ran.
		 */
		function bookedTicket( id, before ) {
			if ( ! needsCapture() ) {
				return issueBooking( id );
			}
			startCapture( false, before, function () {
				return issueBooking( id );
			}, true );
		}

		function show( key, visible ) {
			var el = part( key );
			if ( el ) {
				el.hidden = ! visible;
			}
		}

		/**
		 * Draw a booking's QR on the receipt, or clear it.
		 *
		 * @param {string} [code] The booking's code; none clears.
		 */
		function receiptCode( code ) {
			var figure = part( 'receipt-qr' );
			var holder = part( 'receipt-code' );
			if ( ! figure || ! holder ) {
				return;
			}
			holder.textContent = '';
			var svg = code && win.WaitCast && 'function' === typeof win.WaitCast.qr ? win.WaitCast.qr( code, doc ) : null;
			if ( svg ) {
				holder.appendChild( svg );
			}
			figure.hidden = ! svg;
		}

		/**
		 * Forget the booking being made: what was chosen and typed.
		 */
		function forgetBook() {
			flow = 'ticket';
			plan = null;
			capture = null;
			email = '';
			documentDigits = '';
			forgetPhoto();
			showEmail();
			showDocument();
			var box = part( 'consent' );
			if ( box ) {
				box.checked = false;
			}
		}

		/**
		 * Ask for the calendars this issuer books, when its mode includes
		 * bookings; none otherwise, or when the site does not answer.
		 *
		 * @param {Object} state The answer of GET issuer.
		 * @return {Promise<void>} Settles when the list is in.
		 */
		function loadCalendars( state ) {
			if ( ! state.location || 'tickets' === ( state.mode || 'tickets' ) || 'access' === state.purpose ) {
				calendars = [];
				return Promise.resolve();
			}
			return env.device.request( 'issuer/book' ).then( function ( answer ) {
				calendars = answer.ok && Array.isArray( answer.data ) ? answer.data : [];
			}, function () {
				// The last list stays until the site answers again.
			} );
		}

		function startBook() {
			if ( ! calendars.length ) {
				return;
			}
			go( 'type' );
			flow = 'book';
			plan = { calendar: 1 === calendars.length ? calendars[ 0 ] : null, day: null, month: null, slot: null, days: [], slots: [] };
			go( plan.calendar ? 'day' : 'calendar' );
		}

		function bookHeader() {
			var steps = bookSteps( calendars.length );
			var at = steps.indexOf( step );
			text( 'step', -1 !== at ? format( strings.step, at + 1, steps.length ) : '' );
			show( 'back', midway() );
			var chip = part( 'chip' );
			if ( chip ) {
				var label = plan && plan.calendar && 'calendar' !== step ? plan.calendar.name : '';
				chip.textContent = label;
				chip.hidden = '' === label;
				chip.classList.remove( 'is-priority' );
			}
		}

		/**
		 * Back from a booking step: the step before, or the start from the
		 * first. The CPF or RF is forgotten on the way back.
		 */
		function backBook() {
			var steps = bookSteps( calendars.length );
			var at = steps.indexOf( step );
			if ( 'document' === step ) {
				documentDigits = '';
				showDocument();
			}
			go( at > 0 ? steps[ at - 1 ] : bookingsHome() );
		}

		/**
		 * Where Back leaves a booking's first screen: the bookings' choice
		 * while it offers both, the start otherwise (#430).
		 *
		 * @return {string} The step.
		 */
		function bookingsHome() {
			return offers.qr && offers.book ? 'schedule' : 'type';
		}

		/**
		 * The bookings' card on the start (#430): the choice with both, or
		 * straight to the one offered.
		 */
		function startSchedule() {
			if ( offers.qr && offers.book ) {
				go( 'schedule' );
			} else if ( offers.qr ) {
				go( 'booking' );
			} else if ( offers.book ) {
				startBook();
			}
		}

		/**
		 * Fill the booking step being shown.
		 *
		 * @param {string} next The step.
		 */
		function enterBookStep( next ) {
			var booking = 'book' === flow;
			var capturing = 'access' === flow;
			// Where the issuer records access, the name step leads to the
			// entry's other steps, and the name is kept with the entry.
			var asks = ! booking && needsCapture();
			show( 'issue-label', ! booking && ! asks );
			show( 'next-label', booking || asks );
			show( 'name-privacy', ! booking && ! asks );
			show( 'name-access', asks );
			show( 'email-book', ! capturing );
			show( 'email-access', capturing );
			show( 'document-book', ! capturing );
			show( 'document-access', capturing );
			if ( capturing ) {
				enterAccessStep( next );
				return;
			}
			if ( ! booking ) {
				return;
			}
			if ( 'calendar' === next ) {
				renderCalendars();
			} else if ( 'day' === next ) {
				loadDays();
			} else if ( 'slot' === next ) {
				loadSlots( plan.gone );
				plan.gone = '';
			} else if ( 'email' === next ) {
				showEmail();
			} else if ( 'document' === next ) {
				showDocument();
			} else if ( 'consent' === next ) {
				renderConsent();
			}
		}

		/**
		 * A list of choice buttons.
		 *
		 * @param {string}   key   The list's part.
		 * @param {Array}    items The items.
		 * @param {string}   attr  The attribute naming the item.
		 * @param {Function} label The item's lines: [main, detail].
		 */
		function choices( key, items, attr, label ) {
			var list = part( key );
			if ( ! list ) {
				return;
			}
			list.textContent = '';
			items.forEach( function ( item, index ) {
				var lines = label( item, index );
				var button = doc.createElement( 'button' );
				button.type = 'button';
				button.className = 'wc-issuer-service';
				button.setAttribute( attr, lines[ 2 ] );
				var main = doc.createElement( 'span' );
				main.className = 'wc-issuer-service-name';
				main.textContent = lines[ 0 ];
				button.appendChild( main );
				if ( lines[ 1 ] ) {
					var detail = doc.createElement( 'span' );
					detail.className = 'wc-issuer-service-wait wc-muted';
					detail.textContent = lines[ 1 ];
					button.appendChild( detail );
				}
				list.appendChild( button );
			} );
		}

		function freeText( free ) {
			return 1 === free ? strings.freeOne : format( strings.freeMany, free );
		}

		function dayText( day, options ) {
			return dateFormat( config, Object.assign( { timeZone: 'UTC' }, options ) ).format( new Date( day + 'T12:00:00Z' ) );
		}

		function timeText( slot ) {
			var range = format( strings.timeRange, slot.start, slot.end );
			return slot.label ? range + ' · ' + slot.label : range;
		}

		function renderCalendars() {
			choices( 'calendars', calendars, 'data-wc-calendar', function ( item, index ) {
				return [ item.name, '', String( index ) ];
			} );
		}

		/**
		 * Ask the site for a booking list and draw it, or say why there is none.
		 *
		 * @param {string}   path    The route, with its query.
		 * @param {string}   key     The list's part.
		 * @param {string}   error   The error's part.
		 * @param {string}   empty   What to say with nothing to choose.
		 * @param {Function} draw    Draws the items.
		 * @return {Promise<Array>} The items.
		 */
		function loadList( path, key, error, empty, draw ) {
			var list = part( key );
			var asked = step;
			if ( list ) {
				list.textContent = '';
			}
			text( error, strings.loading );
			return env.device.request( path ).then( function ( answer ) {
				if ( asked !== step || 'book' !== flow ) {
					return [];
				}
				if ( ! answer.ok || ! Array.isArray( answer.data ) ) {
					text( error, answer.status < 500 && answer.data && answer.data.message ? answer.data.message : strings.loadFailed );
					return [];
				}
				text( error, answer.data.length ? '' : empty );
				draw( answer.data );
				return answer.data;
			}, function () {
				text( error, strings.loadFailed );
				return [];
			} );
		}

		function loadDays() {
			var month = part( 'month' );
			if ( month ) {
				month.hidden = true;
			}
			return loadList( 'issuer/book/days?calendar=' + encodeURIComponent( plan.calendar.calendar ), 'days', 'day-error', strings.noDays, function ( days ) {
				plan.days = days;
				var months = monthsOf( days );
				// Back from the times keeps the month on screen; otherwise the first.
				if ( -1 === months.indexOf( plan.month ) ) {
					plan.month = months[ 0 ] || null;
				}
				renderMonth();
			} );
		}

		/**
		 * The months that hold a day with a free place, in order (#439). Only
		 * these can be shown, so the arrows never reach a month closed for
		 * booking, even one between two open ones.
		 *
		 * @param {Array} days The days, `{day, free}`.
		 * @return {Array<string>} `YYYY-MM`.
		 */
		function monthsOf( days ) {
			var months = [];
			days.forEach( function ( item ) {
				var key = String( item.day ).slice( 0, 7 );
				if ( /^\d{4}-\d{2}$/.test( key ) && -1 === months.indexOf( key ) ) {
					months.push( key );
				}
			} );
			return months.sort();
		}

		/**
		 * Draw `plan.month` as a grid from Sunday, as Free Form Certificate's
		 * calendar does: a day with a free place is a button marked with a dot,
		 * and every other day is only its number.
		 */
		function renderMonth() {
			var month = part( 'month' );
			var grid = part( 'days' );
			if ( ! month || ! grid ) {
				return;
			}
			var months = monthsOf( plan.days );
			var index = months.indexOf( plan.month );
			month.hidden = -1 === index;
			grid.textContent = '';
			if ( -1 === index ) {
				return;
			}
			var today = todayKey();
			var free = {};
			plan.days.forEach( function ( item ) {
				free[ item.day ] = item.free;
			} );
			var year = Number( plan.month.slice( 0, 4 ) );
			var number = Number( plan.month.slice( 5, 7 ) );
			text( 'month-title', dayText( plan.month + '-01', { month: 'long', year: 'numeric' } ) );
			month.querySelectorAll( '[data-wc-month]' ).forEach( function ( arrow ) {
				var to = index + Number( arrow.getAttribute( 'data-wc-month' ) );
				arrow.disabled = to < 0 || to >= months.length;
			} );
			// 2026-11-01 was a Sunday: the week's heads follow it.
			for ( var head = 1; head <= 7; head++ ) {
				var name = doc.createElement( 'span' );
				name.className = 'wc-issuer-month-head';
				name.setAttribute( 'aria-hidden', 'true' );
				name.textContent = dayText( '2026-11-0' + head, { weekday: 'narrow' } );
				grid.appendChild( name );
			}
			var first = new Date( Date.UTC( year, number - 1, 1 ) ).getUTCDay();
			var length = new Date( Date.UTC( year, number, 0 ) ).getUTCDate();
			for ( var blank = 0; blank < first; blank++ ) {
				grid.appendChild( doc.createElement( 'span' ) );
			}
			for ( var date = 1; date <= length; date++ ) {
				var day = plan.month + '-' + ( date < 10 ? '0' : '' ) + date;
				var cell;
				// Today is never booked here: that is the tickets' day (#439).
				if ( free[ day ] && day > today ) {
					cell = doc.createElement( 'button' );
					cell.type = 'button';
					cell.className = 'wc-issuer-month-day is-open';
					cell.setAttribute( 'data-wc-day', day );
					cell.setAttribute( 'aria-label', dayText( day, { weekday: 'long', day: 'numeric', month: 'long' } ) + ', ' + freeText( free[ day ] ) );
					var mark = doc.createElement( 'span' );
					mark.className = 'wc-issuer-month-dot';
					mark.setAttribute( 'aria-hidden', 'true' );
					cell.appendChild( doc.createTextNode( String( date ) ) );
					cell.appendChild( mark );
				} else {
					cell = doc.createElement( 'span' );
					cell.className = 'wc-issuer-month-day';
					cell.textContent = String( date );
				}
				if ( day === today ) {
					cell.classList.add( 'is-today' );
				}
				grid.appendChild( cell );
			}
		}

		/**
		 * The site's date now, `YYYY-MM-DD`, on the site's clock.
		 *
		 * @return {string} The day.
		 */
		function todayKey() {
			var now = env.device && 'function' === typeof env.device.now ? env.device.now() : Date.now();
			var parts = {};
			dateFormat( config, { year: 'numeric', month: '2-digit', day: '2-digit' } ).formatToParts( new Date( now ) ).forEach( function ( piece ) {
				parts[ piece.type ] = piece.value;
			} );
			return parts.year + '-' + parts.month + '-' + parts.day;
		}

		/**
		 * Move to the next or previous month that holds a free place.
		 *
		 * @param {number} step 1 or -1.
		 */
		function stepMonth( step ) {
			var months = monthsOf( plan.days );
			var to = months.indexOf( plan.month ) + step;
			if ( to >= 0 && to < months.length ) {
				plan.month = months[ to ];
				renderMonth();
			}
		}

		/**
		 * Ask for the chosen day's times.
		 *
		 * @param {string} [message] What to say over the list, once it is in.
		 * @return {Promise<Array>} The times.
		 */
		function loadSlots( message ) {
			text( 'slot-day', dayText( plan.day, { weekday: 'long', day: 'numeric', month: 'long' } ) );
			var path = 'issuer/book/slots?calendar=' + encodeURIComponent( plan.calendar.calendar ) + '&day=' + encodeURIComponent( plan.day );
			return loadList( path, 'slots', 'slot-error', strings.noSlots, function ( slots ) {
				plan.slots = slots;
				choices( 'slots', slots, 'data-wc-slot', function ( item, index ) {
					return [ timeText( item ), freeText( item.free ), String( index ) ];
				} );
			} ).then( function ( slots ) {
				if ( message ) {
					text( 'slot-error', message );
				}
				return slots;
			} );
		}

		function nameNext() {
			if ( ! isFullName( name ) ) {
				text( 'name-error', strings.nameShort );
				return false;
			}
			go( 'email' );
			return true;
		}

		function showEmail() {
			var input = part( 'email' );
			if ( input ) {
				input.value = email;
			}
		}

		/**
		 * Press a key of the e-mail keyboard.
		 *
		 * @param {string} key A character, a suffix, backspace or clear.
		 */
		function typeEmail( key ) {
			if ( 'clear' === key ) {
				email = '';
			} else if ( 'backspace' === key ) {
				email = email.slice( 0, -1 );
			} else if ( '@' === key && -1 !== email.indexOf( '@' ) ) {
				return;
			} else if ( email.length + key.length <= EMAIL_MAX ) {
				email += key.toLowerCase();
			}
			text( 'email-error', '' );
			showEmail();
		}

		function emailNext() {
			if ( 'access' === flow ) {
				return fieldNext( 'email', isEmail( email ), strings.emailInvalid );
			}
			if ( ! isEmail( email ) ) {
				text( 'email-error', strings.emailInvalid );
				return false;
			}
			go( 'document' );
			return true;
		}

		function showDocument() {
			text( 'document', mask( documentDigits ) );
		}

		/**
		 * Press a key of the CPF or RF keypad.
		 *
		 * @param {string} key A digit, backspace or clear.
		 */
		function typeDocument( key ) {
			if ( 'clear' === key ) {
				documentDigits = '';
			} else if ( 'backspace' === key ) {
				documentDigits = documentDigits.slice( 0, -1 );
			} else if ( /^\d$/.test( key ) && documentDigits.length < 11 ) {
				documentDigits += key;
			}
			text( 'document-error', '' );
			showDocument();
		}

		function documentNext() {
			if ( 'access' === flow ) {
				forgetKnown();
				capture.steps = capture.base.slice();
				if ( '' !== documentDigits && isDocument( documentDigits ) ) {
					return lookUp();
				}
				return fieldNext( 'document', isDocument( documentDigits ), strings.documentInvalid );
			}
			if ( ! isDocument( documentDigits ) ) {
				text( 'document-error', strings.documentInvalid );
				return false;
			}
			go( 'consent' );
			return true;
		}

		/**
		 * Whether this issuer records an entry with what it issues (#377).
		 *
		 * @return {boolean} Whether it does.
		 */
		function needsCapture() {
			return !! ( data && data.access && 'queue' !== data.purpose );
		}

		/**
		 * How one of the entry's fields is asked for.
		 *
		 * @param {string} field email, document or photo.
		 * @return {string} off, optional or required.
		 */
		function fieldState( field ) {
			var fields = data && data.access && data.access.fields ? data.access.fields : {};
			return fields[ field ] || 'off';
		}

		/**
		 * Begin an entry's steps. An access-only issuer begins them from the
		 * start and sends with `issuer/access` (`startEntry()`); a queue-and-access
		 * one after the name or a booking's kind, sending with `issuer/tickets` or
		 * `issuer/booking/ticket`.
		 *
		 * @param {boolean}  withName Whether the name is typed among them.
		 * @param {string}   before   The step Back returns to from the first.
		 * @param {Function} send     What the confirmation sends.
		 * @param {boolean}  ticket   Whether a ticket is issued with the entry.
		 */
		function startCapture( withName, before, send, ticket ) {
			flow = 'access';
			email = '';
			documentDigits = '';
			forgetPhoto();
			forgetKnown();
			var chip = ticket && kind ? kindLabel() + ( service ? ' · ' + service.name : '' ) : strings.entryChip;
			var steps = accessSteps( data && data.access, withName );
			capture = { steps: steps, base: steps.slice(), before: before, send: send, ticket: ticket, chip: chip };
			go( capture.steps[ 0 ] );
		}

		/**
		 * Look the CPF or RF up (#379). A visitor found opens their first
		 * name and photo; anyone else, a refusal of the hourly limit or a
		 * failure goes on to type the data.
		 *
		 * @return {Promise<boolean>} Whether the found visitor's step opened.
		 */
		function lookUp() {
			if ( busy ) {
				return Promise.resolve( false );
			}
			busy = true;
			var button = part( 'document-next' );
			if ( button ) {
				button.disabled = true;
			}
			text( 'document-error', strings.lookingUp );
			function done( found ) {
				busy = false;
				if ( button ) {
					button.disabled = false;
				}
				return found;
			}
			return env.device.request( 'issuer/access/lookup', {
				method: 'POST',
				body: { document: documentDigits },
			} ).then( function ( answer ) {
				if ( 'document' !== step || ! capture ) {
					return done( false );
				}
				text( 'document-error', '' );
				if ( answer.ok && answer.data && answer.data.found ) {
					known = answer.data;
					capture.steps.splice( capture.steps.indexOf( 'document' ) + 1, 0, 'known' );
					go( 'known' );
					return done( true );
				}
				if ( 400 === answer.status ) {
					text( 'document-error', answer.data && answer.data.message ? answer.data.message : strings.documentInvalid );
					return done( false );
				}
				captureNext();
				return done( false );
			}, function () {
				if ( 'document' === step && capture ) {
					text( 'document-error', '' );
					captureNext();
				}
				return done( false );
			} );
		}

		/**
		 * The found visitor's step: the first name, the photo on record and
		 * what happens next.
		 */
		function showKnown() {
			var photos = 'off' !== fieldState( 'photo' );
			text( 'known-name', known ? known.first_name : '' );
			var image = part( 'known-photo' );
			var has = !! ( known && known.photo );
			if ( image ) {
				if ( has ) {
					image.src = known.photo;
				} else {
					image.removeAttribute( 'src' );
				}
			}
			show( 'known-frame', has );
			show( 'known-compare', has );
			show( 'known-due', !! ( photos && known && known.photo_due && has ) );
			show( 'known-other', photos && has );
		}

		/**
		 * Go on with the found visitor.
		 *
		 * @param {boolean} other Whether the photo is not of this person.
		 */
		function knownNext( other ) {
			if ( ! known || ! capture ) {
				return;
			}
			mismatch = other;
			capture.steps = knownSteps( capture.steps, known, mismatch, 'off' !== fieldState( 'photo' ) );
			captureNext();
		}

		/**
		 * Forget the found visitor, the photo on record leaving the screen.
		 */
		function forgetKnown() {
			known = null;
			mismatch = false;
			var image = part( 'known-photo' );
			if ( image ) {
				image.removeAttribute( 'src' );
			}
		}

		function captureNext() {
			var at = capture ? capture.steps.indexOf( step ) : -1;
			if ( -1 !== at && at + 1 < capture.steps.length ) {
				go( capture.steps[ at + 1 ] );
			}
		}

		/**
		 * Back from an entry's step: the step before, or where the entry
		 * began from the first, forgetting what the entry typed. Back from
		 * `known` forgets the found visitor and restores the entry's own steps.
		 */
		function backCapture() {
			var at = capture.steps.indexOf( step );
			if ( at > 0 ) {
				if ( 'document' === step ) {
					documentDigits = '';
				}
				if ( 'known' === step ) {
					forgetKnown();
					capture.steps = capture.base.slice();
				}
				go( capture.steps[ at - 1 ] );
				return;
			}
			var before = capture.before;
			if ( 'type' === before ) {
				go( 'type', !! booking );
				return;
			}
			flow = 'ticket';
			capture = null;
			email = '';
			documentDigits = '';
			forgetPhoto();
			forgetKnown();
			go( before );
		}

		function accessHeader() {
			var at = capture ? capture.steps.indexOf( step ) : -1;
			text( 'step', -1 !== at ? format( strings.step, at + 1, capture.steps.length ) : '' );
			show( 'back', midway() );
			var chip = part( 'chip' );
			if ( chip ) {
				var label = capture && -1 !== at ? capture.chip : '';
				chip.textContent = label;
				chip.hidden = '' === label;
				chip.classList.toggle( 'is-priority', !! ( capture && capture.ticket && 'priority' === kind ) );
			}
		}

		/**
		 * Fill the entry's step being shown.
		 *
		 * @param {string} next The step.
		 */
		function enterAccessStep( next ) {
			if ( 'email' === next ) {
				showEmail();
			} else if ( 'document' === next ) {
				showDocument();
			} else if ( 'photo' === next ) {
				showPhoto();
			} else if ( 'known' === next ) {
				showKnown();
			} else if ( 'entry' === next ) {
				renderEntry();
			}
			var optional = -1 !== ACCESS_FIELDS.indexOf( next ) && 'optional' === fieldState( next );
			show( next + '-optional', optional );
		}

		/**
		 * Go on from a typed field of the entry: an empty optional one is
		 * left out, anything else must be valid.
		 *
		 * @param {string}  field   email or document.
		 * @param {boolean} valid   Whether what was typed is valid.
		 * @param {string}  message What to say when it is not.
		 * @return {boolean} Whether the next step opened.
		 */
		function fieldNext( field, valid, message ) {
			var typed = 'email' === field ? email : documentDigits;
			if ( '' === typed && 'optional' === fieldState( field ) ) {
				captureNext();
				return true;
			}
			if ( ! valid ) {
				text( field + '-error', message );
				return false;
			}
			captureNext();
			return true;
		}

		/**
		 * Whether the browser can open a camera for the photo.
		 *
		 * @return {boolean} Whether it can.
		 */
		function canPhoto() {
			var media = win.navigator && win.navigator.mediaDevices;
			return !! ( media && 'function' === typeof media.getUserMedia );
		}

		function stopCamera() {
			if ( stream ) {
				stream.getTracks().forEach( function ( track ) {
					track.stop();
				} );
				stream = null;
			}
			var video = part( 'photo-video' );
			if ( video ) {
				video.srcObject = null;
			}
		}

		function forgetPhoto() {
			photo = '';
			stopCamera();
			var shot = part( 'photo-shot' );
			if ( shot ) {
				shot.removeAttribute( 'src' );
				shot.hidden = true;
			}
		}

		/**
		 * The photo step: the photo taken, or the front camera, which stays
		 * open only while this step shows.
		 *
		 * @return {Promise<boolean>} Whether the camera is on.
		 */
		function showPhoto() {
			var shot = part( 'photo-shot' );
			var video = part( 'photo-video' );
			show( 'photo-take', ! photo );
			show( 'photo-retake', !! photo );
			if ( photo ) {
				if ( shot ) {
					shot.src = photo;
					shot.hidden = false;
				}
				if ( video ) {
					video.hidden = true;
				}
				return Promise.resolve( false );
			}
			if ( shot ) {
				shot.hidden = true;
			}
			if ( ! canPhoto() ) {
				show( 'photo-take', false );
				text( 'photo-error', strings.photoUnavailable );
				return Promise.resolve( false );
			}
			return Promise.resolve( win.navigator.mediaDevices.getUserMedia( { video: { facingMode: 'user' }, audio: false } ) ).then( function ( opened ) {
				if ( 'photo' !== step || photo ) {
					opened.getTracks().forEach( function ( track ) {
						track.stop();
					} );
					return false;
				}
				stream = opened;
				if ( video ) {
					video.srcObject = opened;
					video.hidden = false;
					var playing = video.play();
					if ( playing && 'function' === typeof playing.catch ) {
						playing.catch( function () {} );
					}
				}
				return true;
			}, function () {
				show( 'photo-take', false );
				text( 'photo-error', strings.photoUnavailable );
				return false;
			} );
		}

		/**
		 * Take the photo from the camera, at most PHOTO_SIDE on its longer
		 * side, as a JPEG.
		 *
		 * @return {boolean} Whether a photo was taken.
		 */
		function takePhoto() {
			var video = part( 'photo-video' );
			var width = video ? video.videoWidth : 0;
			var height = video ? video.videoHeight : 0;
			if ( ! stream || ! width || ! height ) {
				text( 'photo-error', strings.photoFailed );
				return false;
			}
			var scale = Math.min( 1, PHOTO_SIDE / Math.max( width, height ) );
			var canvas = doc.createElement( 'canvas' );
			canvas.width = Math.round( width * scale );
			canvas.height = Math.round( height * scale );
			var context = canvas.getContext( '2d' );
			if ( ! context ) {
				text( 'photo-error', strings.photoFailed );
				return false;
			}
			context.drawImage( video, 0, 0, canvas.width, canvas.height );
			var taken = canvas.toDataURL( 'image/jpeg', PHOTO_QUALITY );
			if ( 0 !== taken.indexOf( 'data:image/jpeg' ) ) {
				text( 'photo-error', strings.photoFailed );
				return false;
			}
			stopCamera();
			photo = taken;
			text( 'photo-error', '' );
			showPhoto();
			return true;
		}

		function retakePhoto() {
			forgetPhoto();
			text( 'photo-error', '' );
			return showPhoto();
		}

		function photoNext() {
			// A found visitor's photo is due again when the one on record is a
			// year old, and always when it is not of this person (#379).
			var renew = !! ( known && ( mismatch || ( known.photo_due && known.photo ) ) );
			if ( ! photo && ( renew || 'required' === fieldState( 'photo' ) ) ) {
				text( 'photo-error', strings.photoNeeded );
				return false;
			}
			captureNext();
			return true;
		}

		/**
		 * The confirmation: the issuer's notice, the declaration of age and
		 * the button that sends.
		 */
		function renderEntry() {
			var notice = data && data.access ? data.access.notice || '' : '';
			text( 'entry-notice', notice );
			show( 'entry-notice', '' !== notice );
			var ticket = !! ( capture && capture.ticket );
			show( 'entry-send-entry', ! ticket );
			show( 'entry-send-ticket', ticket );
		}

		/**
		 * A ticket's body with its level (#503), when a priority level was
		 * chosen; with none, the server files it under the last level.
		 *
		 * @param {Object} body The body.
		 * @return {Object} The body.
		 */
		function withTier( body ) {
			if ( 'priority' === kind && tier ) {
				body.tier = tier;
			}
			return body;
		}

		/**
		 * While a booking is read, only the last level's card stays (#503):
		 * a booking's priority ticket always goes there.
		 */
		function bookingTiers() {
			var box = part( 'tiers' );
			if ( ! box ) {
				return;
			}
			var cards = box.querySelectorAll( '[data-wc-tier]' );
			cards.forEach( function ( card, at ) {
				card.hidden = !! booking && at !== cards.length - 1;
			} );
		}

		/**
		 * A request's body, with what the entry asked for while one is made.
		 *
		 * @param {Object} body The body.
		 * @return {Object} The body.
		 */
		function withCapture( body ) {
			if ( 'access' === flow ) {
				body.email = email;
				body.document = documentDigits;
				body.photo = photo;
				body.mismatch = mismatch;
			}
			return body;
		}

		/**
		 * Open the step a refusal names, with its message.
		 *
		 * @param {Object} answer The site's answer.
		 * @return {boolean} Whether the refusal named a step of the entry.
		 */
		function refusedField( answer ) {
			var body = answer.data || {};
			var field = body.data && body.data.field;
			if ( 'access' !== flow || 400 !== answer.status || ! capture || -1 === capture.steps.indexOf( field ) ) {
				return false;
			}
			go( field );
			text( field + '-error', body.message || '' );
			return true;
		}

		/**
		 * Record an entry with no ticket, at an access issuer.
		 *
		 * @return {Promise<boolean>} Whether it was recorded.
		 */
		function recordEntry() {
			if ( busy || 'access' !== flow ) {
				return Promise.resolve( false );
			}
			busy = true;
			var button = part( 'entry-send' );
			if ( button ) {
				button.disabled = true;
			}
			text( 'entry-error', strings.recording );
			function done( message ) {
				busy = false;
				if ( button ) {
					button.disabled = false;
				}
				text( 'entry-error', message );
				return false;
			}
			return env.device.request( 'issuer/access', {
				method: 'POST',
				body: withCapture( { name: cleanName( name ) } ),
			} ).then( function ( answer ) {
				if ( answer.ok ) {
					done( '' );
					showEntered();
					return true;
				}
				if ( 429 === answer.status ) {
					return done( strings.rate );
				}
				if ( refusedField( answer ) ) {
					busy = false;
					if ( button ) {
						button.disabled = false;
					}
					return false;
				}
				return done( answer.status < 500 && answer.data && answer.data.message ? answer.data.message : strings.recordFailed );
			}, function () {
				return done( strings.recordFailed );
			} );
		}

		function showEntered() {
			go( 'entered' );
			var left = IDLE_ISSUED;
			text( 'entered-countdown', format( strings.returning, left ) );
			timers.countdown = win.setInterval( function () {
				left -= 1;
				if ( left <= 0 ) {
					go( 'type' );
					return;
				}
				text( 'entered-countdown', format( strings.returning, left ) );
			}, 1000 );
		}

		/**
		 * The start of an entry at an access issuer.
		 */
		function startEntry() {
			if ( ! data || ! data.access || 'access' !== data.purpose ) {
				return;
			}
			go( 'type' );
			startCapture( true, 'type', recordEntry, false );
		}

		/**
		 * A key of the template's own rows, for the screen being shown.
		 *
		 * @param {string} key The key.
		 */
		function press( key ) {
			if ( 'email' === step ) {
				typeEmail( key );
			} else if ( 'document' === step ) {
				typeDocument( key );
			} else {
				typeName( key );
			}
		}

		function renderConsent() {
			text( 'summary', [ plan.calendar.name, dayText( plan.day, { weekday: 'long', day: 'numeric', month: 'long' } ), timeText( plan.slot ) ].join( ' · ' ) );
			text( 'consent-text', plan.calendar.consent );
			show( 'approval', !! plan.calendar.approval );
			var box = part( 'consent' );
			if ( box ) {
				box.checked = false;
			}
		}

		/**
		 * Send the booking. A refusal opens the step it concerns.
		 *
		 * @return {Promise<boolean>} Whether it was booked.
		 */
		function book() {
			var box = part( 'consent' );
			if ( sending || 'book' !== flow || ! plan || ! plan.slot ) {
				return Promise.resolve( false );
			}
			if ( ! box || ! box.checked ) {
				text( 'consent-error', strings.consentNeeded );
				return Promise.resolve( false );
			}
			sending = true;
			var button = part( 'book' );
			if ( button ) {
				button.disabled = true;
			}
			text( 'consent-error', strings.booking );
			function done() {
				sending = false;
				if ( button ) {
					button.disabled = false;
				}
			}
			return env.device.request( 'issuer/book', {
				method: 'POST',
				body: {
					calendar: plan.calendar.calendar,
					day: plan.day,
					slot: plan.slot.id,
					name: cleanName( name ),
					email: email,
					document: documentDigits,
					consent: true,
				},
			} ).then( function ( answer ) {
				done();
				var body = answer.data || {};
				if ( answer.ok && body.code ) {
					showReceipt( body, plan.calendar.name );
					return true;
				}
				if ( 'book' !== flow ) {
					return false;
				}
				var field = body.data && body.data.field;
				if ( 429 === answer.status ) {
					text( 'consent-error', strings.bookRate );
				} else if ( 409 === answer.status ) {
					// The times are asked again on the way in, and the reason
					// stays over the new list.
					plan.gone = body.message || '';
					go( 'slot' );
				} else if ( 400 === answer.status && -1 !== [ 'name', 'email', 'document', 'consent' ].indexOf( field ) ) {
					go( field );
					text( field + '-error', body.message || '' );
				} else {
					text( 'consent-error', answer.status < 500 && body.message ? body.message : strings.bookFailed );
				}
				return false;
			}, function () {
				done();
				text( 'consent-error', strings.bookFailed );
				return false;
			} );
		}

		/**
		 * The booking made: the day, the time and the code to photograph.
		 *
		 * @param {Object} made    The answer of POST issuer/book.
		 * @param {string} service The service booked, which the receipt
		 *                         names rather than the source's calendar (#444).
		 */
		function showReceipt( made, service ) {
			go( 'receipt' );
			var status = 'pending' === made.status || 'waitlist' === made.status ? made.status : 'confirmed';
			text( 'receipt-head', { confirmed: strings.booked, pending: strings.bookedPending, waitlist: strings.bookedWaitlist }[ status ] );
			text( 'receipt-note', { confirmed: strings.receiptSent, pending: strings.receiptPending, waitlist: strings.receiptWaitlist }[ status ] );
			text( 'receipt-calendar', service );
			text( 'receipt-day', dayText( made.day, { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' } ) );
			text( 'receipt-time', timeText( made ) );
			receiptCode( made.code );
			var left = IDLE_RECEIPT;
			text( 'receipt-countdown', format( strings.returning, left ) );
			timers.countdown = win.setInterval( function () {
				left -= 1;
				if ( left <= 0 ) {
					go( 'type' );
					return;
				}
				text( 'receipt-countdown', format( strings.returning, left ) );
			}, 1000 );
		}

		function renderServices() {
			var list = part( 'services' );
			var template = part( 'service-template' );
			if ( ! list || ! template ) {
				return;
			}
			list.textContent = '';
			var services = sectorServices();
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
				var wait = waitText( waitOf( item.waits ), strings );
				var line = button.querySelector( '[data-wc-field="wait"]' );
				button.querySelector( '[data-wc-field="wait-text"]' ).textContent = wait;
				line.hidden = '' === wait;
				list.appendChild( button );
			} );
		}

		/**
		 * The services offered now, only the chosen sector's where there is
		 * one (#585).
		 *
		 * @return {Array} The services.
		 */
		function sectorServices() {
			var services = data && data.services ? data.services : [];
			return sector ? services.filter( function ( item ) {
				return item.queue === sector.id;
			} ) : services;
		}

		/**
		 * A sector's name with where it is, when it says.
		 *
		 * @param {Object} item The sector.
		 * @return {string} The text.
		 */
		function where( item ) {
			return item.place ? item.name + ' · ' + item.place : item.name;
		}

		/**
		 * A sector of the state by its id, or null.
		 *
		 * @param {number} id Queue id.
		 * @return {?Object} The sector.
		 */
		function sectorById( id ) {
			var found = null;
			( data && data.sectors ? data.sectors : [] ).forEach( function ( item ) {
				if ( item.id === id ) {
					found = item;
				}
			} );
			return found;
		}

		/**
		 * Draw the sector step (#585): each sector with where it is, how many
		 * services it has and the shortest general wait among them, where
		 * the issuer shows the estimate; a closed one is greyed, with when it
		 * opens again, and cannot be chosen.
		 */
		function renderSectors() {
			var list = part( 'sectors' );
			var template = part( 'sector-template' );
			if ( ! list || ! template ) {
				return;
			}
			var title = part( 'sector-title' );
			if ( title && data && data.terms && data.terms.ask ) {
				title.textContent = data.terms.ask;
			}
			list.textContent = '';
			( data && data.sectors ? data.sectors : [] ).forEach( function ( item ) {
				var button = template.content.firstElementChild.cloneNode( true );
				button.setAttribute( 'data-wc-sector', String( item.id ) );
				button.querySelector( '[data-wc-field="name"]' ).textContent = item.name;
				var place = button.querySelector( '[data-wc-field="place"]' );
				place.textContent = item.place || '';
				place.hidden = ! item.place;
				var note = [];
				if ( item.open ) {
					note.push( 1 === item.services ? strings.servicesOne : format( strings.servicesMany, item.services ) );
					var shortest = null;
					( data.services || [] ).forEach( function ( service ) {
						var minutes = service.queue === item.id && service.waits && service.waits.general ? service.waits.general.minutes : null;
						if ( 'number' === typeof minutes && ( null === shortest || minutes < shortest ) ) {
							shortest = minutes;
						}
					} );
					if ( shortest ) {
						note.push( format( strings.sectorWait, shortest ) );
					}
				} else {
					note.push( item.opens ? format( strings.sectorOpens, item.opens ) : strings.sectorClosed );
					button.disabled = true;
					button.classList.add( 'is-closed' );
				}
				button.querySelector( '[data-wc-field="note"]' ).textContent = note.join( ' · ' );
				list.appendChild( button );
			} );
		}

		/**
		 * Put the bookings' card on the start screen: the sector step where
		 * there is one (#585), the kind step otherwise.
		 */
		function placeSchedule() {
			var card = part( 'schedule-card' );
			var home = doc.querySelector( '[data-wc-screen="' + ( grouping ? 'sector' : 'type' ) + '"]' );
			if ( card && home && card.parentNode !== home ) {
				home.appendChild( card );
			}
		}

		/**
		 * A service's wait for the kind and level chosen (#503): the level's
		 * own where the state carries one, the kind's otherwise.
		 *
		 * @param {?Object} waits The service's waits.
		 * @return {?Object} The wait.
		 */
		function waitOf( waits ) {
			if ( ! waits ) {
				return null;
			}
			if ( 'priority' === kind && tier && waits.tiers && waits.tiers[ tier ] ) {
				return waits.tiers[ tier ];
			}
			return waits[ kind ] || null;
		}

		function renderClosed() {
			var title = part( 'closed-title' );
			if ( title ) {
				title.textContent = ( data && data.closed_title ) || title.getAttribute( 'data-wc-default' ) || title.textContent;
			}
			if ( ! data || ! data.location ) {
				text( 'closed-text', strings.noLocation );
				return;
			}
			if ( 'bookings' === data.mode ) {
				text( 'closed-text', strings.bookNone );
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
			// The printer panel (#599) takes the printing block on its own; an
			// absent block arrives as null, as a CustomEvent's detail does.
			doc.dispatchEvent( new win.CustomEvent( 'waitcast:issuer-state', { detail: state.printing } ) );
			text( 'location', state.location ? state.location.name : '' );
			var mode = state.mode || 'tickets';
			// An access-only issuer (#377) gives no ticket: it records entries,
			// whatever the hours, because the site does not gate them.
			var entries = !! ( state.location && state.access && 'access' === state.purpose );
			var queue = ! entries;
			var tickets = !! ( queue && state.location && state.issuing && 'bookings' !== mode );
			var books = !! ( queue && state.location && 'tickets' !== mode && calendars.length );
			grouping = tickets && !! ( state.sectors && state.sectors.length );
			if ( sector ) {
				// The chosen sector as the new state sees it, or none.
				sector = grouping ? sectorById( sector.id ) : null;
			}
			placeSchedule();
			renderTiers();
			// A booking's priority ticket goes to the last level (#503), so
			// only that level's card stays while a booking is read.
			bookingTiers();
			show( 'types', tickets );
			show( 'type-title', tickets );
			show( 'book-title', queue && ! tickets );
			show( 'entry-title', entries );
			show( 'access-card', entries );
			// One card for both kinds of booking (#430), worded for what it opens.
			offers = { qr: tickets && !! state.bookings, book: books };
			show( 'schedule-card', offers.qr || offers.book );
			show( 'schedule-both', offers.qr && offers.book );
			show( 'schedule-qr', offers.qr && ! offers.book );
			show( 'schedule-book', offers.book && ! offers.qr );
			// The note about estimates goes with them (#332).
			show( 'wait-note', ! state.display || false !== state.display.estimate );
			var open = tickets || books || entries;
			remember( state, open );
			if ( 'loading' === step || 'offline' === step ) {
				clear( 'offline' );
				go( open ? 'type' : 'closed' );
			} else if ( ! open && ( 'sector' === step || 'type' === step || 'schedule' === step || 'closed' === step ) ) {
				go( 'closed' );
			} else if ( 'schedule' === step && ! ( offers.qr && offers.book ) ) {
				// The choice left with one of its options.
				go( 'type' );
			} else if ( open && 'closed' === step ) {
				go( 'type' );
			} else if ( 'sector' === step ) {
				if ( grouping ) {
					renderSectors();
				} else {
					go( 'type' );
				}
			} else if ( 'type' === step && grouping && ! sector && ! booking ) {
				// Sectors appeared while the start showed the kinds.
				go( 'type' );
			} else if ( 'service' === step ) {
				renderServices();
			}
		}

		/**
		 * Keep the state of a closed issuer, so a reload shows the closed
		 * screen at once (#399); an open one is forgotten, because the queues
		 * need the site anyway. Storage that fails keeps nothing.
		 *
		 * @param {Object}  state The answer of GET issuer.
		 * @param {boolean} open  Whether anything can be done.
		 */
		function remember( state, open ) {
			if ( cached ) {
				return;
			}
			try {
				if ( open ) {
					win.localStorage.removeItem( CACHE_KEY );
				} else {
					win.localStorage.setItem( CACHE_KEY, JSON.stringify( { at: Date.now(), state: state } ) );
				}
			} catch {
				// Nothing kept: the start waits for the site.
			}
		}

		/**
		 * The closed state kept by remember(), while it still holds: younger
		 * than CACHE_MAX_AGE and before its next opening on the site's clock.
		 *
		 * @return {Object|null} The state, or null.
		 */
		function recalled() {
			var kept = null;
			try {
				kept = JSON.parse( win.localStorage.getItem( CACHE_KEY ) || 'null' );
			} catch {
				return null;
			}
			if ( ! kept || 'object' !== typeof kept || ! kept.state || 'number' !== typeof kept.at ) {
				return null;
			}
			var age = Date.now() - kept.at;
			if ( age < 0 || age > CACHE_MAX_AGE ) {
				return null;
			}
			var opens = kept.state.next_opening;
			var now = env.device && 'function' === typeof env.device.now ? env.device.now() : Date.now();
			if ( opens && opens * 1000 <= now ) {
				return null;
			}
			return kept.state;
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
			since = 0;
			asking = true;
			return env.device.request( 'issuer' ).then( function ( answer ) {
				if ( ! answer.ok || ! answer.data ) {
					return null;
				}
				return loadCalendars( answer.data ).then( function () {
					apply( answer.data );
					return true;
				} );
			} ).then( function ( answered ) {
				asking = false;
				retry( null === answered );
				renew();
			}, function () {
				asking = false;
				// The last state stays until the site answers again.
				retry( true );
			} );
		}

		/**
		 * The state's change signal, or null.
		 *
		 * @return {Object|null} `url` and `heartbeat`.
		 */
		function signal() {
			var value = data && data.signal;
			return value && value.url && Number( value.heartbeat ) > 0 ? value : null;
		}

		/**
		 * Read the signal file, never from a cache and without cookies.
		 *
		 * @param {string} url The file's address.
		 * @return {Promise<string|null>} What it says, null when it could not be read.
		 */
		function readSignal( url ) {
			if ( 'function' !== typeof win.fetch ) {
				return Promise.resolve( null );
			}
			var controller = 'function' === typeof win.AbortController ? new win.AbortController() : null;
			var guard = win.setTimeout( function () {
				if ( controller ) {
					controller.abort();
				}
			}, SIGNAL_TIMEOUT );
			var address = url + ( -1 === url.indexOf( '?' ) ? '?' : '&' ) + 'v=' + Date.now();
			return Promise.resolve( win.fetch( address, { cache: 'no-store', credentials: 'omit', signal: controller ? controller.signal : undefined } ) ).then( function ( response ) {
				return response && response.ok ? response.text() : null;
			} ).then( function ( body ) {
				win.clearTimeout( guard );
				var value = null === body ? '' : String( body ).trim();
				return /^\d+$/.test( value ) ? value : null;
			}, function () {
				win.clearTimeout( guard );
				return null;
			} );
		}

		/**
		 * Whether the clock reached the state's `changes_at` not yet asked
		 * for: issuing turns on or off then, and no write marks it.
		 *
		 * @return {boolean} Whether to ask the route for it.
		 */
		function turned() {
			var at = data && Number( data.changes_at );
			if ( ! at || at === changesAsked ) {
				return false;
			}
			var now = env.device && 'function' === typeof env.device.now ? env.device.now() : Date.now();
			if ( now < at * 1000 ) {
				return false;
			}
			changesAsked = at;
			return true;
		}

		/**
		 * One step of the loop (#520): nothing while the retries own the
		 * pace or a request is out; the route every POLL_EVERY without a
		 * signal, and with one at its heartbeat, at `changes_at`, or when
		 * the file moved or could not be read.
		 *
		 * @return {Promise<*>} Settles when the step is done.
		 */
		function beat() {
			if ( timers.retry || asking ) {
				return Promise.resolve( null );
			}
			since += SIGNAL_EVERY;
			var current = signal();
			if ( ! current ) {
				return since >= POLL_EVERY ? refresh() : Promise.resolve( null );
			}
			if ( current.url !== signalUrl ) {
				signalUrl = current.url;
				signalLast = null;
			}
			if ( since >= current.heartbeat * 1000 || turned() ) {
				return refresh();
			}
			return readSignal( current.url ).then( function ( value ) {
				if ( null !== value && value === signalLast ) {
					return null;
				}
				signalLast = value;
				return refresh();
			} );
		}

		/**
		 * Ask again sooner than the poll while the site does not answer
		 * (#399): RETRY_STEP more after each failure, up to RETRY_MAX, and
		 * from RETRY_STEP again once an answer came in between. The queues
		 * give way to the offline screen after OFFLINE_AFTER without an
		 * answer; a person halfway through, or the closed screen, stays.
		 *
		 * @param {boolean} failed Whether the last request got no answer.
		 */
		function retry( failed ) {
			clear( 'retry' );
			if ( ! failed ) {
				failures = 0;
				failingSince = 0;
				return;
			}
			failures++;
			failingSince = failingSince || Date.now();
			if ( ( 'type' === step || 'sector' === step ) && Date.now() - failingSince >= OFFLINE_AFTER ) {
				go( 'offline' );
			}
			timers.retry = win.setTimeout( refresh, Math.min( failures * RETRY_STEP, RETRY_MAX ) );
		}

		/**
		 * Reload into a newer device page while the issuer sits on its start
		 * or closed screen, with nobody halfway through taking a ticket
		 * (#278). The device controller adds its once-per-revision guard; an
		 * issuer plays no sound, so the sound guard does not apply. A person
		 * halfway through is passed as `busy`, which the health report
		 * carries (#416).
		 *
		 * @return {boolean} Whether the page reloads.
		 */
		function renew() {
			var device = env.device;
			if ( ! device || 'function' !== typeof device.outdated || ! device.outdated() ) {
				return false;
			}
			var busy = ( 'loading' !== step && 'offline' !== step && 'type' !== step && 'sector' !== step && 'closed' !== step ) || ( 'type' === step && !! sector );
			return device.update( { waiting: busy ? [ 'busy' ] : [] } );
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
			paint( part( 'ticket' ), ticket );
			// The badge says priority whatever the colour (#428).
			show( 'priority-badge', 'priority' === ticket.type );
			// The badge names the level, in its colour (#503).
			var level = 'priority' === ticket.type && ticket.level ? { name: ticket.level, color: ticket.level_color } : null;
			text( 'priority-level', level ? level.name : strings.priority );
			tint( part( 'priority-badge' ), level );
			text( 'ticket-service', ( level ? level.name : ( strings[ ticket.type ] || '' ) ) + ' · ' + ticket.service );
			// Where several queues serve, the sector and where it is (#591).
			text( 'sector', ticket.sector || '' );
			show( 'sector', !! ticket.sector );
			text( 'place', ticket.place || '' );
			show( 'place-line', !! ticket.place );
			// Either half may be left out by the issuer's switches (#332).
			var parts = [];
			var ahead = aheadText( ticket.ahead, strings );
			if ( ahead ) {
				parts.push( ahead );
			}
			if ( null !== ticket.minutes && undefined !== ticket.minutes && ticket.minutes > 0 ) {
				parts.push( format( strings.estimate, Math.max( 1, ticket.minutes ) ) );
			}
			text( 'ahead', parts.join( ' · ' ) );
			show( 'ahead', parts.length > 0 );
			follow( ticket.follow );
			go( 'issued' );
			// The printer panel prints it, where a printer is connected (#599).
			doc.dispatchEvent( new win.CustomEvent( 'waitcast:ticket-issued', { detail: ticket } ) );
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
			// With an entry (#377), the confirmation sends and says.
			var capturing = 'access' === flow;
			var error = capturing ? 'entry-error' : 'name-error';
			busy = true;
			var button = part( capturing ? 'entry-send' : 'issue' );
			if ( button ) {
				button.disabled = true;
			}
			text( error, strings.issuing );
			function done( message ) {
				busy = false;
				if ( button ) {
					button.disabled = false;
				}
				text( error, message );
				return false;
			}
			return env.device.request( 'issuer/tickets', {
				method: 'POST',
				body: withCapture( withTier( { service: service.id, type: kind, name: cleanName( name ) } ) ),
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
				if ( refusedField( answer ) ) {
					busy = false;
					if ( button ) {
						button.disabled = false;
					}
					return false;
				}
				return done( answer.status < 500 && answer.data && answer.data.message ? answer.data.message : strings.failed );
			}, function () {
				return done( strings.failed );
			} );
		}

		/**
		 * The name typed: the next step of the flow being made.
		 *
		 * @return {boolean|Promise<boolean>} What the step answered.
		 */
		function nameSubmit() {
			if ( 'book' === flow ) {
				return nameNext();
			}
			if ( 'access' !== flow && ! needsCapture() ) {
				return issue();
			}
			if ( ! isFullName( name ) ) {
				text( 'name-error', strings.nameShort );
				return false;
			}
			if ( 'access' === flow ) {
				captureNext();
			} else {
				startCapture( false, 'name', issue, true );
			}
			return true;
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
			var emailKeys = part( 'email-keys' );
			if ( emailKeys ) {
				env.keyboard( emailKeys, EMAIL_ROWS.map( function ( row ) {
					return Array.from( row );
				} ), typeEmail );
			}
			section.addEventListener( 'click', function ( event ) {
				var target = event.target.closest( 'button' );
				if ( ! target || ! section.contains( target ) ) {
					return;
				}
				// A touch that lands as its screen leaves does nothing (#399).
				var screen = target.closest( '[data-wc-screen]' );
				if ( screen && screen.hidden ) {
					return;
				}
				if ( target.hasAttribute( 'data-wc-type' ) ) {
					kind = target.getAttribute( 'data-wc-type' );
					tier = 'priority' === kind ? target.getAttribute( 'data-wc-tier' ) : null;
					var offered = sectorServices();
					if ( booking && booking.service ) {
						bookedTicket( booking.service, 'type' );
					} else if ( sector && 1 === offered.length ) {
						// A sector with one service skips the service step (#585).
						service = offered[ 0 ];
						go( 'name' );
					} else {
						go( 'service', true );
					}
				} else if ( target.hasAttribute( 'data-wc-sector' ) ) {
					sector = sectorById( Number( target.getAttribute( 'data-wc-sector' ) ) );
					if ( sector && sector.open ) {
						go( 'type', false, true );
					} else {
						sector = null;
					}
				} else if ( target.hasAttribute( 'data-wc-service' ) ) {
					service = serviceById( Number( target.getAttribute( 'data-wc-service' ) ) );
					if ( service && booking ) {
						bookedTicket( service.id, 'service' );
					} else if ( service ) {
						go( 'name' );
					}
				} else if ( 'schedule-card' === target.getAttribute( 'data-wc-issuer' ) ) {
					startSchedule();
				} else if ( 'booking-start' === target.getAttribute( 'data-wc-issuer' ) ) {
					go( 'booking' );
				} else if ( 'camera' === target.getAttribute( 'data-wc-issuer' ) ) {
					camera();
				} else if ( 'access-start' === target.getAttribute( 'data-wc-issuer' ) ) {
					startEntry();
				} else if ( 'photo-take' === target.getAttribute( 'data-wc-issuer' ) ) {
					takePhoto();
				} else if ( 'photo-retake' === target.getAttribute( 'data-wc-issuer' ) ) {
					retakePhoto();
				} else if ( 'photo-next' === target.getAttribute( 'data-wc-issuer' ) ) {
					photoNext();
				} else if ( 'known-continue' === target.getAttribute( 'data-wc-issuer' ) ) {
					knownNext( false );
				} else if ( 'known-other' === target.getAttribute( 'data-wc-issuer' ) ) {
					knownNext( true );
				} else if ( 'entry-send' === target.getAttribute( 'data-wc-issuer' ) ) {
					if ( capture ) {
						capture.send();
					}
				} else if ( 'back' === target.getAttribute( 'data-wc-issuer' ) ) {
					if ( 'access' === flow && capture ) {
						backCapture();
					} else if ( 'book' === flow ) {
						backBook();
					} else if ( 'name' === step && sector && 1 === sectorServices().length ) {
						go( 'type', false, true );
					} else if ( 'name' === step ) {
						go( 'service' );
					} else if ( 'service' === step && booking ) {
						go( 'type', true );
					} else if ( 'service' === step && sector ) {
						go( 'type', false, true );
					} else if ( 'booking' === step ) {
						go( bookingsHome() );
					} else {
						go( 'type' );
					}
				} else if ( 'done' === target.getAttribute( 'data-wc-issuer' ) || 'receipt-done' === target.getAttribute( 'data-wc-issuer' ) || 'entered-done' === target.getAttribute( 'data-wc-issuer' ) ) {
					go( 'type' );
				} else if ( 'book-start' === target.getAttribute( 'data-wc-issuer' ) ) {
					startBook();
				} else if ( target.hasAttribute( 'data-wc-calendar' ) ) {
					plan.calendar = calendars[ Number( target.getAttribute( 'data-wc-calendar' ) ) ] || null;
					plan.month = null;
					if ( plan.calendar ) {
						go( 'day' );
					}
				} else if ( target.hasAttribute( 'data-wc-month' ) ) {
					stepMonth( Number( target.getAttribute( 'data-wc-month' ) ) );
				} else if ( target.hasAttribute( 'data-wc-day' ) ) {
					plan.day = target.getAttribute( 'data-wc-day' );
					go( 'slot' );
				} else if ( target.hasAttribute( 'data-wc-slot' ) ) {
					plan.slot = plan.slots[ Number( target.getAttribute( 'data-wc-slot' ) ) ] || null;
					if ( plan.slot ) {
						go( 'name' );
					}
				} else if ( 'book' === target.getAttribute( 'data-wc-issuer' ) ) {
					book();
				} else if ( target.hasAttribute( 'data-wc-key' ) && ! ( keys && keys.contains( target ) ) && ! ( emailKeys && emailKeys.contains( target ) ) ) {
					press( target.getAttribute( 'data-wc-key' ) );
				}
			} );
			section.addEventListener( 'pointerdown', armIdle );
			var form = part( 'name-form' );
			if ( form ) {
				form.addEventListener( 'submit', function ( event ) {
					event.preventDefault();
					nameSubmit();
				} );
			}
			var emailForm = part( 'email-form' );
			if ( emailForm ) {
				emailForm.addEventListener( 'submit', function ( event ) {
					event.preventDefault();
					emailNext();
				} );
			}
			var documentForm = part( 'document-form' );
			if ( documentForm ) {
				documentForm.addEventListener( 'submit', function ( event ) {
					event.preventDefault();
					documentNext();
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
			// Neither the queues nor the closed screen until the site says
			// which (#399): a reload while closed showed the queues first.
			go( 'loading' );
			// A closed state kept from before shows at once; the site's answer
			// then decides, as it does on every poll.
			var kept = recalled();
			if ( kept ) {
				cached = true;
				apply( kept );
				cached = false;
			} else {
				timers.offline = win.setTimeout( function () {
					if ( 'loading' === step ) {
						go( 'offline' );
					}
				}, OFFLINE_AFTER );
			}
			tick();
			timers.clock = win.setInterval( tick, CLOCK_EVERY );
			// The retries own the pace while the start has no answer.
			timers.poll = win.setInterval( beat, SIGNAL_EVERY );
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
			beat: beat,
			go: go,
			type: typeName,
			issue: issue,
			read: read,
			startBook: startBook,
			book: book,
			startEntry: startEntry,
			takePhoto: takePhoto,
			retakePhoto: retakePhoto,
			photoNext: photoNext,
			nameSubmit: nameSubmit,
			emailNext: emailNext,
			documentNext: documentNext,
			press: press,
			state: function () {
				return { step: step, kind: kind, tier: tier, service: service, name: name, dead: dead, data: data, booking: booking, flow: flow, plan: plan, email: email, document: documentDigits, calendars: calendars, capture: capture, photo: photo };
			},
		};
	}

	var api = {
		createIssuer: createIssuer,
		compose: compose,
		capitalize: capitalize,
		cleanName: cleanName,
		isFullName: isFullName,
		isEmail: isEmail,
		isDocument: isDocument,
		mask: mask,
		bookSteps: bookSteps,
		accessSteps: accessSteps,
		PHOTO_SIDE: PHOTO_SIDE,
		EMAIL_ROWS: EMAIL_ROWS,
		IDLE_RECEIPT: IDLE_RECEIPT,
		waitText: waitText,
		aheadText: aheadText,
		format: format,
		NAME_ROWS: NAME_ROWS,
		POLL_EVERY: POLL_EVERY,
		SIGNAL_EVERY: SIGNAL_EVERY,
		SIGNAL_TIMEOUT: SIGNAL_TIMEOUT,
		OFFLINE_AFTER: OFFLINE_AFTER,
		RETRY_STEP: RETRY_STEP,
		RETRY_MAX: RETRY_MAX,
		CACHE_KEY: CACHE_KEY,
		CACHE_MAX_AGE: CACHE_MAX_AGE,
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
