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
 * into what `WaitCast.escpos` prints, and `WaitCast.printerLink` carries the
 * bytes. The panel connects a printer on a tap and prints a test; every
 * ticket the issuer shows afterwards (the `waitcast:ticket-issued` event)
 * prints by itself, and nothing reprints. The kind last connected is kept
 * in the browser under {@see STORE_KEY}, so a reload reopens the printer
 * and a printer that went away reports `disconnected`, never `none`. Every
 * health report says the printer's state and asks it for its paper again,
 * for the next report.
 *
 * Through the local bridge (#605) the panel lists the printers the bridge
 * sees, receipt printers first, and choosing one is the connection: the
 * bridge keeps it, so a reload only asks the bridge again. Where no bridge
 * answers, it offers the bridge's programs of this very release. Every
 * health report then says whether the bridge was found and its version.
 *
 * A test a manager asks from Devices (#605) arrives in the state as `test`;
 * it prints once, after the printer reopened, and the result goes back to
 * the site (`POST issuer/printer/test`), whatever it was.
 */
( function ( root ) {
	'use strict';

	var format = 'undefined' !== typeof module && module.exports ? require( './format.js' ).format : root.WaitCast.format;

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
	// Where the kind of the printer last connected here is kept.
	var STORE_KEY = 'waitcast-printer';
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
			followNote: ( printing.notes || {} ).follow || '',
			panelNote: ( printing.notes || {} ).panel || '',
		};
	}

	/**
	 * What a table test prints (#610): its words, the location's name from
	 * the paper's header, what the issuer prints with now (its brand, and
	 * the line saying so, whose number the paper fills), and the date and time.
	 *
	 * @param {Object} printing The state's printing block.
	 * @param {number} ms       Now, Unix milliseconds on the site's clock.
	 * @param {Object} config   The page's data (locale, timezone, strings).
	 * @return {Object} The paper's fields for `WaitCast.escpos.tables()`.
	 */
	function paperTables( printing, ms, config ) {
		var strings = config.strings || {};
		return {
			title: strings.tablesTitle || '',
			label: ( printing.header || [] )[ 0 ] || '',
			before: strings.tablesBefore || '',
			after: strings.tablesAfter || '',
			saved: strings.tablesSaved || '',
			brand: ( strings.tablesBrands || {} )[ printing.profile ] || '',
			when: clock( ms, config ).when,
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
			followNote: ( printing.notes || {} ).follow || '',
			panelNote: ( printing.notes || {} ).panel || '',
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
	 * @param {Object}   env.link     `WaitCast.printerLink.createLink()`'s link.
	 * @param {Object}   env.escpos   `WaitCast.escpos`.
	 * @return {Object} The controller.
	 */
	function createPrinter( env ) {
		var win = env.window;
		var doc = win.document;
		var config = env.config || {};
		var strings = config.strings || {};
		var link = env.link || null;
		var paperNow = null;
		var printedAt = null;
		var restoring = false;
		var reopening = Promise.resolve();
		var tested = null;
		var connecting = false;
		var printing = null;
		var shown = null;
		var digits = '';
		var sending = false;
		var seen = null;
		var hold = null;
		var showAll = false;
		var bridgeList = null;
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

		function viaBridge() {
			return enabled() && 'bridge' === printing.connection;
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

		function remembered() {
			try {
				var kind = win.localStorage.getItem( STORE_KEY );
				return 'usb' === kind || 'bluetooth' === kind || 'bridge' === kind ? kind : null;
			} catch {
				return null;
			}
		}

		function remember( kind ) {
			try {
				win.localStorage.setItem( STORE_KEY, kind );
			} catch {
				// Without storage a reload starts with no printer.
			}
		}

		/**
		 * What the site is told of the printer.
		 *
		 * @return {string} One of `DeviceHealth::PRINTER_STATES`.
		 */
		function printerState() {
			if ( link && link.current() ) {
				return 'no_paper' === paperNow ? 'no_paper' : 'ready';
			}
			return remembered() ? 'disconnected' : 'none';
		}

		/**
		 * Ask the printer for its paper, for the next report and the panel.
		 *
		 * @return {Promise<void>} Settles once it answered or gave up.
		 */
		function checkPaper() {
			if ( ! link || ! link.current() ) {
				return Promise.resolve();
			}
			return link.paper().then( function ( state ) {
				if ( null !== state ) {
					paperNow = state;
					drawPrinter();
				}
			} );
		}

		/**
		 * Draw the printer step: which ways this tablet has, which one is
		 * connected, and whether a test can print.
		 */
		function drawPrinter() {
			var nav = win.navigator || {};
			var reach = { usb: !! nav.usb, bluetooth: !! nav.bluetooth };
			var current = link ? link.current() : null;
			[ 'usb', 'bluetooth' ].forEach( function ( kind ) {
				var row = part( kind );
				var on = !! current && kind === current.kind;
				if ( row ) {
					row.classList.toggle( 'is-unavailable', ! reach[ kind ] );
					row.classList.toggle( 'is-preferred', !! printing && kind === printing.connection );
					row.classList.toggle( 'is-connected', on );
					var button = row.querySelector( '[data-wc-printer-action="connect"]' );
					if ( button ) {
						button.disabled = connecting || ! reach[ kind ] || ! link;
					}
				}
				text( kind + '-state', reach[ kind ] ? ( on ? current.name || strings.connected : '' ) : strings.unavailable );
			} );
			var ways = part( 'ways' );
			var bridge = part( 'bridge' );
			if ( ways ) {
				ways.hidden = viaBridge();
			}
			if ( bridge ) {
				bridge.hidden = ! viaBridge();
			}
			var state = strings.none;
			if ( current ) {
				state = 'no_paper' === paperNow ? strings.noPaper : strings.ready;
			} else if ( remembered() ) {
				state = strings.lost;
			}
			text( 'state', state );
			var test = part( 'test' );
			if ( test ) {
				test.hidden = ! current;
				test.disabled = connecting;
			}
		}

		function showPrinter() {
			drawPrinter();
			show( 'printer' );
			if ( viaBridge() ) {
				findBridge();
			}
		}

		/**
		 * Draw the bridge's block: what the last look found, its printers,
		 * and where to download it when it was not found or is out of date.
		 */
		function drawBridge() {
			var found = link && link.bridge ? link.bridge.last() : null;
			var ok = !! found && found.found && ! found.outdated;
			var stateEl = part( 'bridge-state' );
			if ( stateEl ) {
				stateEl.classList.toggle( 'is-found', ok );
				stateEl.classList.toggle( 'is-missing', !! found && ! ok );
			}
			if ( ! found ) {
				text( 'bridge-state', strings.searching );
			} else if ( ! found.found ) {
				text( 'bridge-state', strings.bridgeMissing );
			} else if ( found.outdated ) {
				text( 'bridge-state', format( strings.bridgeOld, found.version ) );
			} else {
				text( 'bridge-state', format( strings.bridgeFound, found.version ) );
			}
			var foundEl = part( 'bridge-found' );
			var missingEl = part( 'bridge-missing' );
			if ( foundEl ) {
				foundEl.hidden = ! ok;
			}
			if ( missingEl ) {
				missingEl.hidden = ! found || ok;
			}
			var downloads = config.bridge || {};
			[ 'windows', 'linux', 'checksums' ].forEach( function ( key ) {
				var anchor = part( 'bridge-' + key );
				if ( anchor && 'string' === typeof downloads[ key ] ) {
					anchor.setAttribute( 'href', downloads[ key ] );
				}
			} );
			drawBridgeList();
		}

		/**
		 * Draw the printers the bridge listed, the one it keeps marked.
		 */
		function drawBridgeList() {
			var list = part( 'bridge-list' );
			var empty = part( 'bridge-empty' );
			var more = part( 'bridge-all' );
			if ( ! list ) {
				return;
			}
			list.textContent = '';
			var data = bridgeList;
			var shownList = data ? ( showAll ? data.all : data.physical ) : [];
			// The bridge keeps the chosen printer, and choose() records it in the list.
			var kept = data ? data.selected : '';
			shownList.forEach( function ( printer ) {
				var item = doc.createElement( 'li' );
				var button = doc.createElement( 'button' );
				button.type = 'button';
				button.className = 'wc-printer-option';
				button.setAttribute( 'data-wc-printer-action', 'choose' );
				button.setAttribute( 'data-wc-printer-name', printer.name );
				button.setAttribute( 'aria-pressed', printer.name === kept ? 'true' : 'false' );
				button.classList.toggle( 'is-chosen', printer.name === kept );
				button.disabled = connecting;
				var mark = doc.createElement( 'span' );
				mark.className = 'wc-printer-pick';
				mark.setAttribute( 'aria-hidden', 'true' );
				var name = doc.createElement( 'span' );
				name.className = 'wc-printer-name';
				name.textContent = printer.name;
				var kind = doc.createElement( 'span' );
				kind.className = 'wc-printer-kind' + ( printer.receipt ? ' is-receipt' : '' );
				var port = ( strings.ports || {} )[ printer.port_kind ] || ( strings.ports || {} ).other || '';
				kind.textContent = printer.receipt ? [ strings.receipt, port ].filter( Boolean ).join( ' · ' ) : port;
				button.appendChild( mark );
				button.appendChild( name );
				button.appendChild( kind );
				item.appendChild( button );
				list.appendChild( item );
			} );
			if ( empty ) {
				empty.hidden = !! data && shownList.length > 0;
				empty.textContent = data ? strings.noPrinters : '';
			}
			if ( more ) {
				var hidden = data ? data.all.length - data.physical.length : 0;
				more.hidden = ! data || ( ! showAll && hidden <= 0 );
				more.textContent = showAll ? strings.showReceipt : ( hidden > 0 ? format( strings.showHidden, hidden ) : strings.showAll );
			}
		}

		/**
		 * Look for the bridge and, when it answers, for its printers: the
		 * physical ones and every one, so the panel can say how many hide.
		 *
		 * @return {Promise<void>} Settles once drawn.
		 */
		function findBridge() {
			if ( ! link || ! link.bridge ) {
				return Promise.resolve();
			}
			bridgeList = null;
			text( 'bridge-state', strings.searching );
			return link.bridge.find().then( function ( found ) {
				if ( ! found.found || found.outdated ) {
					drawBridge();
					return null;
				}
				return Promise.all( [ link.bridge.printers( false ), link.bridge.printers( true ) ] ).then( function ( lists ) {
					bridgeList = lists[ 0 ] && lists[ 1 ] ? { physical: lists[ 0 ].printers, all: lists[ 1 ].printers, selected: lists[ 0 ].selected } : null;
					// A printer the bridge keeps opens without a tap.
					return link.current() ? null : link.restore( 'bridge' );
				} ).then( function () {
					drawBridge();
					drawPrinter();
				} );
			} );
		}

		/**
		 * Have the bridge keep a printer: the connection through the bridge.
		 *
		 * @param {string} name The printer's name.
		 * @return {Promise<boolean>} Whether it is connected.
		 */
		function choose( name ) {
			if ( ! link || ! link.bridge || connecting || ! name ) {
				return Promise.resolve( false );
			}
			connecting = true;
			armIdle();
			drawBridgeList();
			text( 'state', strings.connecting );
			return link.bridge.choose( name ).then( function ( answer ) {
				connecting = false;
				if ( answer.ok ) {
					remember( 'bridge' );
					paperNow = null;
					if ( bridgeList ) {
						bridgeList.selected = name;
					}
					drawBridgeList();
					drawPrinter();
					checkPaper();
					return true;
				}
				drawBridgeList();
				drawPrinter();
				text( 'state', strings.chooseFailed );
				return false;
			} );
		}

		/**
		 * Connect a printer the person picks. Called from a tap, which the
		 * browser needs to show its list.
		 *
		 * @param {string} kind `usb` or `bluetooth`.
		 * @return {Promise<boolean>} Whether one is connected.
		 */
		function connect( kind ) {
			if ( ! link || connecting ) {
				return Promise.resolve( false );
			}
			connecting = true;
			armIdle();
			drawPrinter();
			text( 'state', strings.connecting );
			return link.connect( kind ).then( function ( answer ) {
				connecting = false;
				if ( answer.ok ) {
					remember( kind );
					paperNow = null;
					drawPrinter();
					checkPaper();
					return true;
				}
				drawPrinter();
				if ( 'cancelled' !== answer.error ) {
					text( 'state', strings.connectFailed );
				}
				return false;
			} );
		}

		/**
		 * The paper's options, from the issuer's settings.
		 *
		 * @return {Object} The options of `WaitCast.escpos`'s papers.
		 */
		function options() {
			return {
				width: printing.width,
				codepage: printing.codepage,
				number: printing.codepage_number,
				columns: printing.columns,
				qr: printing.qr,
				qrSize: printing.qr_size,
				profile: printing.profile,
			};
		}

		/**
		 * Print the test paper.
		 *
		 * @return {Promise<boolean>} Whether it reached the printer.
		 */
		function printTest() {
			var escpos = env.escpos;
			var fields = enabled() && escpos ? paperTest( printing, now(), config, escpos ) : null;
			if ( ! fields || ! link ) {
				text( 'state', strings.noSample );
				return Promise.resolve( false );
			}
			armIdle();
			return send( escpos.test( fields, options() ) );
		}

		/**
		 * Print a ticket the issuer has just shown.
		 *
		 * @param {Object} ticket The issued ticket.
		 * @return {Promise<boolean>} Whether it reached the printer.
		 */
		function printTicket( ticket ) {
			if ( ! enabled() || ! link || ! link.current() || ! env.escpos || ! ticket ) {
				return Promise.resolve( false );
			}
			return send( env.escpos.ticket( paperTicket( ticket, printing, now(), config ), options() ) );
		}

		function send( bytes ) {
			return link.write( bytes ).then( function ( written ) {
				if ( written ) {
					printedAt = Date.now();
					checkPaper();
				}
				drawPrinter();
				return written;
			} );
		}

		/**
		 * Reopen the printer connected here before, without a tap.
		 */
		function restore() {
			var kind = viaBridge() ? 'bridge' : remembered();
			if ( 'bridge' === kind && ! viaBridge() ) {
				kind = null;
			}
			if ( ! link || restoring || ! kind || link.current() ) {
				return;
			}
			restoring = true;
			reopening = link.restore( kind ).then( function () {
				restoring = false;
				// Asks nothing of a printer that did not reopen.
				checkPaper();
				drawPrinter();
			} );
		}

		/**
		 * Print the test paper a manager asked from Devices, and say what
		 * happened: `PrintTest::RESULTS`.
		 *
		 * @param {string} paper `ticket` or `tables` (#610).
		 * @return {Promise<string>} The result.
		 */
		function testResult( paper ) {
			if ( ! link || ! link.current() ) {
				return Promise.resolve( remembered() ? 'disconnected' : 'none' );
			}
			var escpos = env.escpos;
			var tables = 'tables' === paper;
			var fields = null;
			if ( escpos ) {
				fields = tables ? paperTables( printing, now(), config ) : paperTest( printing, now(), config, escpos );
			}
			if ( ! fields ) {
				return Promise.resolve( 'no_sample' );
			}
			return checkPaper().then( function () {
				if ( 'no_paper' === paperNow ) {
					return 'no_paper';
				}
				return send( tables ? escpos.tables( fields, options() ) : escpos.test( fields, options() ) ).then( function ( written ) {
					return written ? 'printed' : 'failed';
				} );
			} );
		}

		/**
		 * Answer a test request (#605) once: after the printer reopened, so a
		 * request read at start does not find it still closed.
		 *
		 * @param {?Object} test The state's `test`: `{id, until, paper}`.
		 * @return {Promise<?string>} The result reported, or null when there was nothing to answer.
		 */
		function answerTest( test ) {
			if ( ! test || 'string' !== typeof test.id || test.id === tested || 'number' !== typeof test.until || test.until * 1000 <= now() ) {
				return Promise.resolve( null );
			}
			tested = test.id;
			return reopening.then( function () {
				return testResult( test.paper );
			} ).then( function ( result ) {
				if ( ! env.device || 'function' !== typeof env.device.request ) {
					return result;
				}
				var told = function () {
					return result;
				};
				return env.device.request( 'issuer/printer/test', { method: 'POST', body: { request: test.id, result: result } } ).then( told, told );
			} );
		}

		/**
		 * The fields every health report carries while the issuer prints.
		 *
		 * @return {Object} `printer` and, after a print, `printed_ago`.
		 */
		function health() {
			if ( ! enabled() ) {
				return {};
			}
			var fields = { printer: printerState() };
			if ( null !== printedAt ) {
				fields.printed_ago = Math.max( 0, Math.round( ( Date.now() - printedAt ) / 1000 ) );
			}
			var current = link ? link.current() : null;
			if ( current && current.name ) {
				fields.printer_name = current.name;
			}
			// A USB printer's vendor id suggests its brand on Devices (#610).
			if ( current && 'number' === typeof current.vendor ) {
				fields.printer_vendor = current.vendor;
			}
			if ( viaBridge() && link && link.bridge ) {
				var found = link.bridge.last();
				if ( found ) {
					fields.bridge = ! found.found ? 'missing' : ( found.outdated ? 'outdated' : 'found' );
					if ( found.version ) {
						fields.bridge_version = found.version;
					}
				}
				// The bridge started, or its printer came back, since the last look.
				if ( ! current ) {
					restore();
				}
			}
			checkPaper();
			return fields;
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
			restore();
			answerTest( printing.test );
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
					} else if ( 'connect' === action ) {
						connect( button.getAttribute( 'data-wc-printer-kind' ) );
					} else if ( 'test' === action ) {
						printTest();
					} else if ( 'choose' === action ) {
						choose( button.getAttribute( 'data-wc-printer-name' ) );
					} else if ( 'all' === action ) {
						showAll = ! showAll;
						drawBridgeList();
					} else if ( 'find' === action ) {
						findBridge();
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
			doc.addEventListener( 'waitcast:ticket-issued', function ( event ) {
				printTicket( event.detail );
			} );
			if ( link ) {
				link.onChange( function () {
					paperNow = null;
					drawPrinter();
				} );
			}
			if ( env.device && 'function' === typeof env.device.report ) {
				env.device.report( health );
			}
		}

		return {
			bind: bind,
			update: update,
			open: open,
			close: close,
			press: press,
			confirm: confirm,
			connect: connect,
			printTest: printTest,
			printTicket: printTicket,
			answerTest: answerTest,
			findBridge: findBridge,
			choose: choose,
			health: health,
			state: function () {
				return { shown: shown, digits: digits, sending: sending, holding: !! hold, printing: printing, paper: paperNow, bridge: bridgeList, showAll: showAll };
			},
		};
	}

	var api = {
		createPrinter: createPrinter,
		paperTicket: paperTicket,
		paperTest: paperTest,
		paperTables: paperTables,
		clock: clock,
		HOLD: HOLD,
		RING: RING,
		MOVE: MOVE,
		IDLE: IDLE,
		LENGTH: LENGTH,
		STORE_KEY: STORE_KEY,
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
		escpos: waitcast.escpos,
		link: waitcast.printerLink ? waitcast.printerLink.createLink( { window: root, navigator: root.navigator } ) : null,
	} );
	printer.bind();
	waitcast.printer = api;
}( typeof window !== 'undefined' ? window : this ) );
