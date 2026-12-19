/**
 * The issuer's printer panel (#599), hidden over the issuer's screen.
 *
 * It opens two ways, and both ask for the six-digit setup code a manager
 * makes on Devices: holding the logo (or the location's name, where the
 * issuer shows no logo) for {@see HOLD} ms, with a ring from {@see RING} ms
 * that a moving or lifted finger cancels; or by itself, when the issuer's
 * state brings a setup code that was not there before. The code is checked
 * by the site (`POST issuer/printer/setup`), which spends it; only then does
 * the panel show the printer. It is an overlay, so the issuer never leaves
 * the page and fullscreen holds, and it closes itself after {@see IDLE} ms
 * without a touch.
 *
 * Nothing of it exists on an issuer whose printing is off: the hold does
 * nothing and a setup code does not open it. The issuer passes its state on
 * through the `waitcast:issuer-state` event, so this file never reaches into
 * the issuer's controller.
 *
 * `paperTicket()` and `paperTest()` turn a ticket, or the state's sample,
 * into what `WaitCast.escpos` prints; connecting to a printer is still to
 * come, so the panel's Connect and Print test stay hidden until it does.
 */
( function ( root ) {
	'use strict';

	// How long the logo is held before the panel opens, and when the ring
	// that shows it is being held appears.
	var HOLD = 5000;
	var RING = 2000;
	// How far a finger may move, in CSS pixels, before the hold is cancelled.
	var MOVE = 12;
	// How long the panel stays open without a touch.
	var IDLE = 60000;
	// The setup code's digits.
	var LENGTH = 6;
	// The on-screen keypad.
	var KEYS = [ [ '1', '2', '3' ], [ '4', '5', '6' ], [ '7', '8', '9' ], [ '0' ] ];

	/**
	 * The date and the hour and minute of a moment on the site's clock.
	 *
	 * @param {number} ms       Unix milliseconds.
	 * @param {Object} config   The page's data (locale, timezone).
	 * @return {{when: string, hour: number, minute: number}} What the paper shows.
	 */
	function clock( ms, config ) {
		var date = new Date( ms );
		var options = { day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit', hourCycle: 'h23' };
		var parts = {};
		var formatter;
		try {
			formatter = new Intl.DateTimeFormat( config.locale || undefined, Object.assign( { timeZone: config.timezone || undefined }, options ) );
		} catch {
			formatter = new Intl.DateTimeFormat( undefined, options );
		}
		formatter.formatToParts( date ).forEach( function ( part ) {
			parts[ part.type ] = part.value;
		} );
		return {
			when: formatter.format( date ),
			hour: parseInt( parts.hour, 10 ) % 24,
			minute: parseInt( parts.minute, 10 ),
		};
	}

	/**
	 * What a ticket's paper prints, from the ticket the issuer received.
	 * Never its name, its wait or its place in the queue.
	 *
	 * @param {Object} ticket   The issued ticket (code, sector, place, service, level, follow).
	 * @param {Object} printing The state's printing block.
	 * @param {number} ms       When it was issued, Unix milliseconds.
	 * @param {Object} config   The page's data (locale, timezone, strings).
	 * @return {Object} The paper's fields for `WaitCast.escpos.ticket()`.
	 */
	function paperTicket( ticket, printing, ms, config ) {
		var strings = config.strings || {};
		return {
			header: printing.header || [],
			when: clock( ms, config ).when,
			level: ticket.level || ( 'priority' === ticket.type ? strings.priority || '' : '' ),
			code: ticket.code || '',
			sector: ticket.sector || '',
			place: ticket.place || '',
			service: ticket.service || '',
			follow: ticket.follow || '',
			advice: strings.advice || '',
		};
	}

	/**
	 * What a test print prints: the state's sample, with a code made from
	 * the clock. Null when the location has no service to show.
	 *
	 * @param {Object} printing The state's printing block.
	 * @param {number} ms       Now, Unix milliseconds on the site's clock.
	 * @param {Object} config   The page's data (locale, timezone, strings).
	 * @param {Object} escpos   `WaitCast.escpos`.
	 * @return {?Object} The paper's fields for `WaitCast.escpos.test()`.
	 */
	function paperTest( printing, ms, config, escpos ) {
		var sample = printing.sample;
		if ( ! sample ) {
			return null;
		}
		var strings = config.strings || {};
		var now = clock( ms, config );
		return {
			banner: [ strings.testBanner || '', strings.testInvalid || '' ].filter( Boolean ),
			header: printing.header || [],
			when: now.when,
			level: '',
			code: escpos.testCode( sample.prefix, now.hour, now.minute ),
			sector: sample.sector || '',
			place: sample.place || '',
			service: sample.service || '',
			advice: strings.advice || '',
			length: printing.follow_length || 0,
		};
	}

	/**
	 * The printer panel's controller.
	 *
	 * @param {Object}   env          What it runs against.
	 * @param {Window}   env.window   The window.
	 * @param {Object}   env.config   The page's data (strings).
	 * @param {Object}   env.device   The device controller (request(), now()).
	 * @param {Function} env.keyboard The device page's keyboard builder.
	 * @return {Object} The controller.
	 */
	function createPrinter( env ) {
		var win = env.window;
		var doc = win.document;
		var strings = ( env.config || {} ).strings || {};
		var printing = null;
		var shown = null;
		var digits = '';
		var sending = false;
		var seen = null;
		var hold = null;
		var timers = { ring: null, hold: null, idle: null };

		function part( key ) {
			return doc.querySelector( '[data-wc-printer="' + key + '"]' );
		}

		function text( key, value ) {
			var el = part( key );
			if ( el ) {
				el.textContent = value || '';
			}
		}

		function clear( name ) {
			if ( timers[ name ] ) {
				win.clearTimeout( timers[ name ] );
				timers[ name ] = null;
			}
		}

		function now() {
			return env.device && 'function' === typeof env.device.now ? env.device.now() : Date.now();
		}

		function enabled() {
			return !! ( printing && true === printing.print );
		}

		function armIdle() {
			clear( 'idle' );
			timers.idle = win.setTimeout( close, IDLE );
		}

		/**
		 * Show a step of the panel: `code` or `printer`.
		 *
		 * @param {string} step The step.
		 */
		function show( step ) {
			var panel = part( 'panel' );
			if ( ! panel ) {
				return;
			}
			shown = step;
			panel.hidden = false;
			[ 'code', 'printer' ].forEach( function ( key ) {
				var el = part( key );
				if ( el ) {
					el.hidden = key !== step;
				}
			} );
			armIdle();
		}

		function draw() {
			var boxes = part( 'digits' );
			if ( boxes ) {
				Array.prototype.forEach.call( boxes.children, function ( box, index ) {
					box.textContent = digits.charAt( index );
					box.classList.toggle( 'is-filled', index < digits.length );
				} );
			}
			var confirm = part( 'confirm' );
			if ( confirm ) {
				confirm.disabled = sending || digits.length !== LENGTH;
			}
		}

		/**
		 * Open the panel at the code, when printing is on.
		 *
		 * @return {boolean} Whether it opened.
		 */
		function open() {
			if ( ! enabled() ) {
				return false;
			}
			digits = '';
			text( 'error', '' );
			draw();
			show( 'code' );
			return true;
		}

		function close() {
			var panel = part( 'panel' );
			clear( 'idle' );
			shown = null;
			digits = '';
			draw();
			text( 'error', '' );
			if ( panel ) {
				panel.hidden = true;
			}
		}

		/**
		 * Press a key of the keypad, or erase the last digit.
		 *
		 * @param {string} key A digit, or `erase`.
		 */
		function press( key ) {
			if ( sending ) {
				return;
			}
			armIdle();
			if ( 'erase' === key ) {
				digits = digits.slice( 0, -1 );
			} else if ( /^[0-9]$/.test( key ) && digits.length < LENGTH ) {
				digits += key;
			}
			text( 'error', '' );
			draw();
		}

		/**
		 * Show the printer: how this tablet can reach one. Connecting is
		 * still to come, so the state says none is connected.
		 */
		function showPrinter() {
			var nav = win.navigator || {};
			var reach = { usb: !! nav.usb, bluetooth: !! nav.bluetooth };
			[ 'usb', 'bluetooth' ].forEach( function ( kind ) {
				var row = part( kind );
				if ( row ) {
					row.classList.toggle( 'is-unavailable', ! reach[ kind ] );
					row.classList.toggle( 'is-preferred', printing && kind === printing.connection );
				}
				text( kind + '-state', reach[ kind ] ? '' : strings.unavailable );
			} );
			text( 'state', strings.none );
			show( 'printer' );
		}

		/**
		 * Send the code typed. The site spends it, right or wrong.
		 *
		 * @return {Promise<boolean>} Whether it was the code.
		 */
		function confirm() {
			if ( sending || digits.length !== LENGTH || ! env.device ) {
				return Promise.resolve( false );
			}
			sending = true;
			armIdle();
			draw();
			text( 'error', strings.checking );
			function refused( message ) {
				sending = false;
				digits = '';
				draw();
				text( 'error', message );
				return false;
			}
			return env.device.request( 'issuer/printer/setup', { method: 'POST', body: { code: digits } } ).then( function ( answer ) {
				if ( answer && answer.ok ) {
					sending = false;
					digits = '';
					draw();
					text( 'error', '' );
					showPrinter();
					return true;
				}
				return refused( answer && answer.status < 500 && answer.data && answer.data.message ? answer.data.message : strings.failed );
			}, function () {
				return refused( strings.failed );
			} );
		}

		/**
		 * Take the issuer's state: whether it prints, and a setup code made
		 * since the last one, which opens the panel by itself.
		 *
		 * @param {?Object} state The state's printing block.
		 */
		function update( state ) {
			printing = state && 'object' === typeof state ? state : null;
			if ( ! enabled() ) {
				seen = null;
				cancel();
				if ( shown ) {
					close();
				}
				return;
			}
			var until = 'number' === typeof printing.setup_until ? printing.setup_until : null;
			if ( null !== until && until !== seen && until * 1000 > now() ) {
				seen = until;
				if ( ! shown ) {
					open();
				}
			} else if ( null === until ) {
				seen = null;
			}
		}

		function cancel() {
			clear( 'ring' );
			clear( 'hold' );
			if ( hold && hold.target ) {
				hold.target.classList.remove( 'is-holding' );
			}
			hold = null;
		}

		function holdStart( event ) {
			if ( ! enabled() || shown || ( event.button && 0 !== event.button ) ) {
				return;
			}
			cancel();
			var target = event.currentTarget;
			hold = { x: event.clientX, y: event.clientY, target: target };
			timers.ring = win.setTimeout( function () {
				target.classList.add( 'is-holding' );
			}, RING );
			timers.hold = win.setTimeout( function () {
				cancel();
				open();
			}, HOLD );
		}

		function holdMove( event ) {
			if ( hold && Math.hypot( event.clientX - hold.x, event.clientY - hold.y ) > MOVE ) {
				cancel();
			}
		}

		function bind() {
			[ doc.querySelector( '[data-wc-issuer="logo"]' ), doc.querySelector( '[data-wc-issuer="location"]' ) ].forEach( function ( el ) {
				if ( ! el ) {
					return;
				}
				el.addEventListener( 'pointerdown', holdStart );
				el.addEventListener( 'pointermove', holdMove );
				[ 'pointerup', 'pointercancel', 'pointerleave' ].forEach( function ( type ) {
					el.addEventListener( type, cancel );
				} );
				// A long press must not open the image's menu or select text.
				el.addEventListener( 'contextmenu', function ( event ) {
					event.preventDefault();
				} );
			} );
			var panel = part( 'panel' );
			if ( panel ) {
				panel.addEventListener( 'pointerdown', armIdle );
				panel.addEventListener( 'click', function ( event ) {
					var button = event.target.closest( '[data-wc-printer-action]' );
					if ( ! button ) {
						return;
					}
					var action = button.getAttribute( 'data-wc-printer-action' );
					if ( 'close' === action ) {
						close();
					} else if ( 'erase' === action ) {
						press( 'erase' );
					} else if ( 'confirm' === action ) {
						confirm();
					}
				} );
			}
			var keys = part( 'keys' );
			if ( keys && 'function' === typeof env.keyboard ) {
				env.keyboard( keys, KEYS, press );
			}
			doc.addEventListener( 'waitcast:issuer-state', function ( event ) {
				update( event.detail );
			} );
		}

		return {
			bind: bind,
			update: update,
			open: open,
			close: close,
			press: press,
			confirm: confirm,
			state: function () {
				return { shown: shown, digits: digits, sending: sending, holding: !! hold, printing: printing };
			},
		};
	}

	var api = {
		createPrinter: createPrinter,
		paperTicket: paperTicket,
		paperTest: paperTest,
		clock: clock,
		HOLD: HOLD,
		RING: RING,
		MOVE: MOVE,
		IDLE: IDLE,
		LENGTH: LENGTH,
	};

	if ( typeof module === 'object' && module.exports ) {
		module.exports = api;
		return;
	}

	var waitcast = root.WaitCast || {};
	var printer = createPrinter( {
		window: root,
		config: root.waitcastPrinter || {},
		device: waitcast.device,
		keyboard: waitcast.keyboard,
	} );
	printer.bind();
	waitcast.printer = api;
}( typeof window !== 'undefined' ? window : this ) );
