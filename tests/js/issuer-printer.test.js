import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest';
import { createRequire } from 'node:module';

const require = createRequire( import.meta.url );
const { createPrinter, paperTicket, paperTest, clock, HOLD, RING, MOVE, IDLE, LENGTH, STORE_KEY } = require( '../../assets/js/issuer-printer.js' );
const escpos = require( '../../assets/js/escpos.js' );
const { keyboard } = require( '../../assets/js/device.js' );

const STRINGS = {
	checking: 'Checking…',
	failed: 'Could not check.',
	none: 'No printer connected',
	unavailable: 'Not available here',
	priority: 'Priority',
	advice: 'Watch the panel.',
	testBanner: '*** TEST PRINT ***',
	testInvalid: 'Not a valid ticket',
	connected: 'Connected',
	ready: 'Printer ready',
	noPaper: 'Out of paper',
	lost: 'Disconnected',
	connecting: 'Connecting…',
	connectFailed: 'Could not connect',
	noSample: 'Nothing to print',
};
const CONFIG = { locale: 'pt-BR', timezone: 'America/Sao_Paulo', strings: STRINGS };
// 2026-12-19 14:32 in São Paulo (UTC-3).
const NOW = Date.UTC( 2026, 11, 19, 17, 32 );

const MARKUP = `
	<header class="wc-issuer-bar">
		<span data-wc-issuer="logo"><img alt=""></span>
		<span data-wc-issuer="location">Centro</span>
	</header>
	<div data-wc-printer="panel" hidden>
		<button data-wc-printer-action="close">Close</button>
		<div data-wc-printer="code">
			<div data-wc-printer="digits"><span></span><span></span><span></span><span></span><span></span><span></span></div>
			<div data-wc-printer="keys"></div>
			<button data-wc-printer-action="erase">Erase</button>
			<button data-wc-printer="confirm" data-wc-printer-action="confirm" disabled>Confirm</button>
			<p data-wc-printer="error"></p>
		</div>
		<div data-wc-printer="printer" hidden>
			<ul>
				<li data-wc-printer="usb"><small data-wc-printer="usb-state"></small><button data-wc-printer-action="connect" data-wc-printer-kind="usb">Connect</button></li>
				<li data-wc-printer="bluetooth"><small data-wc-printer="bluetooth-state"></small><button data-wc-printer-action="connect" data-wc-printer-kind="bluetooth">Connect</button></li>
			</ul>
			<p data-wc-printer="state"></p>
			<button data-wc-printer="test" data-wc-printer-action="test" hidden>Print a test</button>
		</div>
	</div>`;

const ON = { print: true, connection: 'bluetooth', width: 58, header: [ 'Centro' ], setup_until: null, sample: null, follow_length: 80 };

function part( key ) {
	return document.querySelector( '[data-wc-printer="' + key + '"]' );
}

function digits() {
	return Array.from( part( 'digits' ).children ).map( ( box ) => box.textContent ).join( '' );
}

function pointer( el, type, x = 10, y = 10 ) {
	const event = new window.MouseEvent( type, { bubbles: true, cancelable: true, clientX: x, clientY: y, button: 0 } );
	el.dispatchEvent( event );
	return event;
}

// Each test binds a new panel to the one document; the listeners a panel
// left there are taken off after its test, so no old panel hears the next.
const bound = [];
const listen = document.addEventListener.bind( document );
beforeEach( () => {
	document.addEventListener = ( type, fn, opts ) => {
		bound.push( [ type, fn, opts ] );
		listen( type, fn, opts );
	};
} );
afterEach( () => {
	bound.splice( 0 ).forEach( ( [ type, fn, opts ] ) => document.removeEventListener( type, fn, opts ) );
	document.addEventListener = listen;
} );

describe( 'the timings agreed for the panel', () => {
	it( 'holds for five seconds, rings from the second, and closes after a minute idle', () => {
		expect( [ HOLD, RING, IDLE, LENGTH ] ).toEqual( [ 5000, 2000, 60000, 6 ] );
	} );
} );

describe( 'paper', () => {
	it( 'reads the site\'s clock in its time zone', () => {
		expect( clock( NOW, CONFIG ) ).toEqual( { when: '19/12/2026, 14:32', hour: 14, minute: 32 } );
		expect( clock( NOW, { timezone: 'Not/AZone' } ).minute ).toBe( 32 );
	} );

	it( 'prints a ticket from what the issuer received, never its name or its wait', () => {
		const paper = paperTicket( { code: 'RH 012', sector: 'RH', place: '2º andar', service: 'Protocolo', type: 'priority', level: '', follow: 'https://x.test/#t', name: 'Maria', ahead: 3, minutes: 9 }, ON, NOW, CONFIG );
		expect( paper ).toEqual( {
			header: [ 'Centro' ],
			when: '19/12/2026, 14:32',
			level: 'Priority',
			code: 'RH 012',
			sector: 'RH',
			place: '2º andar',
			service: 'Protocolo',
			follow: 'https://x.test/#t',
			advice: 'Watch the panel.',
		} );
		expect( paperTicket( { code: 'A001', type: 'general' }, {}, NOW, { strings: {} } ) ).toMatchObject( { header: [], level: '', sector: '', follow: '', advice: '' } );
		expect( paperTicket( { code: 'P001', type: 'priority', level: 'Gestante' }, ON, NOW, CONFIG ).level ).toBe( 'Gestante' );
	} );

	it( 'makes the test print from the sample and the clock, and none without a service', () => {
		const sample = { prefix: 'RH ', sector: 'Recursos Humanos', place: 'Sala 3', service: 'Protocolo' };
		expect( paperTest( { ...ON, sample }, NOW, CONFIG, escpos ) ).toEqual( {
			banner: [ '*** TEST PRINT ***', 'Not a valid ticket' ],
			header: [ 'Centro' ],
			when: '19/12/2026, 14:32',
			level: '',
			code: 'RH 432',
			sector: 'Recursos Humanos',
			place: 'Sala 3',
			service: 'Protocolo',
			advice: 'Watch the panel.',
			length: 80,
		} );
		expect( paperTest( ON, NOW, CONFIG, escpos ) ).toBeNull();
		expect( paperTest( { sample: { prefix: 'A' } }, NOW, { strings: {}, timezone: 'America/Sao_Paulo' }, escpos ) ).toMatchObject( { banner: [], header: [], code: 'A432', sector: '', length: 0 } );
	} );
} );

describe( 'the printer panel', () => {
	let printer;
	let device;
	let now;

	beforeEach( () => {
		vi.useFakeTimers();
		document.body.innerHTML = MARKUP;
		now = NOW;
		device = { request: vi.fn(), now: () => now };
		printer = createPrinter( { window, config: CONFIG, device, keyboard } );
		printer.bind();
	} );

	afterEach( () => {
		vi.useRealTimers();
		delete window.navigator.usb;
		delete window.navigator.bluetooth;
	} );

	function state( printing ) {
		document.dispatchEvent( new window.CustomEvent( 'waitcast:issuer-state', { detail: printing } ) );
	}

	function type( code ) {
		Array.from( code ).forEach( ( key ) => {
			document.querySelector( '[data-wc-printer="keys"] [data-wc-key="' + key + '"]' ).click();
		} );
	}

	it( 'opens on a held logo, with the ring from the second second', () => {
		state( ON );
		const logo = document.querySelector( '[data-wc-issuer="logo"]' );
		pointer( logo, 'pointerdown' );
		vi.advanceTimersByTime( RING - 1 );
		expect( logo.classList.contains( 'is-holding' ) ).toBe( false );
		vi.advanceTimersByTime( 1 );
		expect( logo.classList.contains( 'is-holding' ) ).toBe( true );
		vi.advanceTimersByTime( HOLD - RING - 1 );
		expect( part( 'panel' ).hidden ).toBe( true );
		vi.advanceTimersByTime( 1 );
		expect( part( 'panel' ).hidden ).toBe( false );
		expect( part( 'code' ).hidden ).toBe( false );
		expect( part( 'printer' ).hidden ).toBe( true );
		expect( logo.classList.contains( 'is-holding' ) ).toBe( false );
	} );

	it( 'opens on the location\'s name too, where the issuer shows no logo', () => {
		state( ON );
		pointer( document.querySelector( '[data-wc-issuer="location"]' ), 'pointerdown' );
		vi.advanceTimersByTime( HOLD );
		expect( printer.state().shown ).toBe( 'code' );
	} );

	it( 'gives up the hold when the finger moves, lifts or leaves', () => {
		state( ON );
		const logo = document.querySelector( '[data-wc-issuer="logo"]' );
		pointer( logo, 'pointerdown', 10, 10 );
		pointer( logo, 'pointermove', 10 + MOVE, 10 );
		expect( printer.state().holding ).toBe( true );
		pointer( logo, 'pointermove', 10 + MOVE + 1, 10 );
		expect( printer.state().holding ).toBe( false );
		[ 'pointerup', 'pointercancel', 'pointerleave' ].forEach( ( end ) => {
			pointer( logo, 'pointerdown' );
			vi.advanceTimersByTime( RING );
			pointer( logo, end );
			expect( logo.classList.contains( 'is-holding' ), end ).toBe( false );
		} );
		vi.advanceTimersByTime( HOLD );
		expect( part( 'panel' ).hidden ).toBe( true );
	} );

	it( 'does nothing on an issuer that does not print, and ignores another button', () => {
		const logo = document.querySelector( '[data-wc-issuer="logo"]' );
		pointer( logo, 'pointerdown' );
		vi.advanceTimersByTime( HOLD );
		expect( part( 'panel' ).hidden ).toBe( true );
		state( { ...ON, print: false, setup_until: Math.floor( NOW / 1000 ) + 600 } );
		vi.advanceTimersByTime( HOLD );
		expect( part( 'panel' ).hidden ).toBe( true );
		expect( printer.open() ).toBe( false );
		state( ON );
		logo.dispatchEvent( new window.MouseEvent( 'pointerdown', { button: 2 } ) );
		vi.advanceTimersByTime( HOLD );
		expect( part( 'panel' ).hidden ).toBe( true );
	} );

	it( 'keeps the long press from opening the image menu', () => {
		const event = pointer( document.querySelector( '[data-wc-issuer="logo"]' ), 'contextmenu' );
		expect( event.defaultPrevented ).toBe( true );
	} );

	it( 'opens by itself for a new setup code, once per code', () => {
		const until = Math.floor( NOW / 1000 ) + 600;
		state( { ...ON, setup_until: until - 700 } );
		expect( part( 'panel' ).hidden ).toBe( true );
		state( { ...ON, setup_until: until } );
		expect( printer.state().shown ).toBe( 'code' );
		printer.close();
		state( { ...ON, setup_until: until } );
		expect( part( 'panel' ).hidden ).toBe( true );
		state( { ...ON, setup_until: until + 60 } );
		expect( printer.state().shown ).toBe( 'code' );
		printer.close();
		state( ON );
		state( { ...ON, setup_until: until + 60 } );
		expect( printer.state().shown ).toBe( 'code' );
	} );

	it( 'types the code on its keypad and confirms it only whole', () => {
		state( ON );
		printer.open();
		type( '12345' );
		expect( digits() ).toBe( '12345' );
		expect( part( 'confirm' ).disabled ).toBe( true );
		type( '67' );
		expect( digits() ).toBe( '123456' );
		expect( part( 'confirm' ).disabled ).toBe( false );
		document.querySelector( '[data-wc-printer-action="erase"]' ).click();
		expect( digits() ).toBe( '12345' );
		printer.press( 'x' );
		expect( printer.state().digits ).toBe( '12345' );
	} );

	it( 'shows the printer once the site takes the code', async () => {
		window.navigator.bluetooth = {};
		device.request.mockResolvedValue( { ok: true, status: 200, data: { ok: true } } );
		state( ON );
		printer.open();
		type( '482917' );
		document.querySelector( '[data-wc-printer-action="confirm"]' ).click();
		expect( part( 'error' ).textContent ).toBe( 'Checking…' );
		expect( part( 'confirm' ).disabled ).toBe( true );
		printer.press( '1' );
		expect( printer.state().digits ).toBe( '482917' );
		await vi.runAllTicks();
		await Promise.resolve();
		expect( device.request ).toHaveBeenCalledWith( 'issuer/printer/setup', { method: 'POST', body: { code: '482917' } } );
		expect( printer.state().shown ).toBe( 'printer' );
		expect( part( 'code' ).hidden ).toBe( true );
		expect( part( 'state' ).textContent ).toBe( 'No printer connected' );
		expect( part( 'usb' ).classList.contains( 'is-unavailable' ) ).toBe( true );
		expect( part( 'usb-state' ).textContent ).toBe( 'Not available here' );
		expect( part( 'bluetooth' ).classList.contains( 'is-unavailable' ) ).toBe( false );
		expect( part( 'bluetooth' ).classList.contains( 'is-preferred' ) ).toBe( true );
		expect( part( 'usb' ).classList.contains( 'is-preferred' ) ).toBe( false );
		expect( digits() ).toBe( '' );
	} );

	it( 'says why a code is refused, and starts the code again', async () => {
		state( ON );
		printer.open();
		device.request.mockResolvedValueOnce( { ok: false, status: 403, data: { message: 'That is not the code.' } } );
		type( '000000' );
		expect( await printer.confirm() ).toBe( false );
		expect( part( 'error' ).textContent ).toBe( 'That is not the code.' );
		expect( digits() ).toBe( '' );
		expect( printer.state().shown ).toBe( 'code' );

		device.request.mockResolvedValueOnce( { ok: false, status: 500, data: { message: 'Database error.' } } );
		type( '000000' );
		await printer.confirm();
		expect( part( 'error' ).textContent ).toBe( 'Could not check.' );

		device.request.mockRejectedValueOnce( new Error( 'timeout' ) );
		type( '000000' );
		await printer.confirm();
		expect( part( 'error' ).textContent ).toBe( 'Could not check.' );
		expect( printer.state().sending ).toBe( false );

		type( '1' );
		expect( part( 'error' ).textContent ).toBe( '' );
		expect( await printer.confirm() ).toBe( false );
		expect( device.request ).toHaveBeenCalledTimes( 3 );
	} );

	it( 'closes by itself after a minute without a touch, and a touch keeps it open', () => {
		state( ON );
		printer.open();
		vi.advanceTimersByTime( IDLE - 1 );
		pointer( part( 'panel' ), 'pointerdown' );
		vi.advanceTimersByTime( IDLE - 1 );
		expect( part( 'panel' ).hidden ).toBe( false );
		vi.advanceTimersByTime( 1 );
		expect( part( 'panel' ).hidden ).toBe( true );
		expect( printer.state().shown ).toBeNull();
	} );

	it( 'closes on Close, and when printing is turned off', () => {
		state( ON );
		printer.open();
		type( '12' );
		document.querySelector( '[data-wc-printer-action="close"]' ).click();
		expect( part( 'panel' ).hidden ).toBe( true );
		expect( digits() ).toBe( '' );
		printer.open();
		state( { ...ON, print: false } );
		expect( part( 'panel' ).hidden ).toBe( true );
		state( null );
		expect( printer.state().printing ).toBeNull();
	} );

	it( 'reads the time from Date.now() without a device clock, and needs a panel to show', async () => {
		document.body.innerHTML = '';
		const bare = createPrinter( { window, config: {} } );
		bare.bind();
		bare.update( { print: true, setup_until: Math.floor( Date.now() / 1000 ) + 600 } );
		expect( bare.state().shown ).toBeNull();
		expect( await bare.confirm() ).toBe( false );
		bare.close();
		expect( bare.state().digits ).toBe( '' );
	} );
} );

/** A printer link the test drives: what connect() answers, what is written. */
function fakeLink( options ) {
	const opts = options || {};
	const listeners = [];
	const link = {
		open: null,
		written: [],
		paperAnswer: 'paperAnswer' in opts ? opts.paperAnswer : 'ready',
		connectAnswer: opts.connectAnswer || { ok: true },
		restoreAnswer: 'restoreAnswer' in opts ? opts.restoreAnswer : true,
		writeAnswer: true,
		connect: vi.fn( ( kind ) => {
			if ( link.connectAnswer.ok ) {
				link.open = { kind, name: opts.name || '' };
			}
			return Promise.resolve( link.connectAnswer );
		} ),
		// As the real link does: the printer is open only once it answers.
		restore: vi.fn( ( kind ) => Promise.resolve().then( () => {
			if ( link.restoreAnswer ) {
				link.open = { kind, name: 'Again' };
			}
			return link.restoreAnswer;
		} ) ),
		write: vi.fn( ( bytes ) => {
			link.written.push( bytes );
			if ( ! link.writeAnswer ) {
				// As the real link does: a failed write lost the printer.
				link.open = null;
				link.change();
			}
			return Promise.resolve( link.writeAnswer );
		} ),
		paper: vi.fn( () => Promise.resolve( link.paperAnswer ) ),
		current: () => link.open,
		onChange: ( fn ) => listeners.push( fn ),
		change: () => listeners.forEach( ( fn ) => fn() ),
	};
	return link;
}

describe( 'connecting and printing', () => {
	let device;
	let link;
	let printer;
	let reporter;

	function start( options ) {
		document.body.innerHTML = MARKUP;
		window.localStorage.clear();
		if ( options && options.stored ) {
			window.localStorage.setItem( STORE_KEY, options.stored );
		}
		window.navigator.usb = {};
		window.navigator.bluetooth = {};
		link = fakeLink( options );
		reporter = null;
		device = { request: vi.fn(), now: () => NOW, report: ( fn ) => {
			reporter = fn;
		} };
		printer = createPrinter( { window, config: CONFIG, device, keyboard, escpos, link: options && options.noLink ? null : link } );
		printer.bind();
	}

	function state( printing ) {
		document.dispatchEvent( new window.CustomEvent( 'waitcast:issuer-state', { detail: printing } ) );
	}

	const flush = () => vi.advanceTimersByTimeAsync( 0 );
	const SAMPLE = Object.assign( {}, ON, { codepage: 'cp850', sample: { prefix: 'A', sector: '', place: '', service: 'Protocolo' } } );

	beforeEach( () => {
		vi.useFakeTimers();
	} );

	afterEach( () => {
		vi.useRealTimers();
		delete window.navigator.usb;
		delete window.navigator.bluetooth;
		window.localStorage.clear();
	} );

	it( 'connects the printer picked on a tap, keeps its kind and shows it ready', async () => {
		start( { name: 'TM-T20X', paperAnswer: null } );
		state( ON );
		await flush();
		expect( link.restore ).not.toHaveBeenCalled();
		document.querySelector( '[data-wc-printer-kind="usb"]' ).click();
		expect( part( 'state' ).textContent ).toBe( 'Connecting…' );
		expect( document.querySelector( '[data-wc-printer-kind="bluetooth"]' ).disabled ).toBe( true );
		expect( part( 'test' ).disabled ).toBe( true );
		expect( await printer.connect( 'usb' ) ).toBe( false );
		await flush();
		expect( link.connect ).toHaveBeenCalledTimes( 1 );
		expect( link.connect ).toHaveBeenCalledWith( 'usb' );
		expect( window.localStorage.getItem( STORE_KEY ) ).toBe( 'usb' );
		expect( part( 'usb' ).classList.contains( 'is-connected' ) ).toBe( true );
		expect( part( 'bluetooth' ).classList.contains( 'is-connected' ) ).toBe( false );
		expect( part( 'usb-state' ).textContent ).toBe( 'TM-T20X' );
		expect( part( 'bluetooth-state' ).textContent ).toBe( '' );
		expect( part( 'state' ).textContent ).toBe( 'Printer ready' );
		expect( part( 'test' ).hidden ).toBe( false );
		expect( part( 'test' ).disabled ).toBe( false );
		expect( link.paper ).toHaveBeenCalled();
		expect( printer.state().paper ).toBeNull();
	} );

	it( 'names a printer with no name as connected, and says when it is out of paper', async () => {
		start( { paperAnswer: 'no_paper' } );
		state( ON );
		await printer.connect( 'bluetooth' );
		await flush();
		expect( part( 'bluetooth-state' ).textContent ).toBe( 'Connected' );
		expect( part( 'state' ).textContent ).toBe( 'Out of paper' );
		expect( reporter() ).toEqual( { printer: 'no_paper' } );
	} );

	it( 'says nothing of a cancelled pick, and that a failed one failed', async () => {
		start( { connectAnswer: { ok: false, error: 'cancelled' } } );
		state( ON );
		expect( await printer.connect( 'usb' ) ).toBe( false );
		expect( part( 'state' ).textContent ).toBe( 'No printer connected' );
		expect( window.localStorage.getItem( STORE_KEY ) ).toBeNull();
		link.connectAnswer = { ok: false, error: 'failed' };
		await printer.connect( 'usb' );
		expect( part( 'state' ).textContent ).toBe( 'Could not connect' );
		expect( part( 'test' ).hidden ).toBe( true );
	} );

	it( 'connects nothing without a link', async () => {
		start( { noLink: true } );
		state( SAMPLE );
		expect( await printer.connect( 'usb' ) ).toBe( false );
		expect( await printer.printTest() ).toBe( false );
		expect( part( 'state' ).textContent ).toBe( 'Nothing to print' );
		expect( await printer.printTicket( { code: 'A001' } ) ).toBe( false );
		expect( reporter() ).toEqual( { printer: 'none' } );
	} );

	it( 'prints the test paper from the sample in the issuer\'s accents table, and nothing without a sample', async () => {
		start();
		state( SAMPLE );
		await printer.connect( 'usb' );
		document.querySelector( '[data-wc-printer-action="test"]' ).click();
		await flush();
		expect( link.written ).toHaveLength( 1 );
		const fields = paperTest( SAMPLE, NOW, CONFIG, escpos );
		expect( Array.from( link.written[ 0 ] ) ).toEqual( Array.from( escpos.test( fields, { width: 58, codepage: 'cp850' } ) ) );
		expect( reporter() ).toEqual( { printer: 'ready', printed_ago: 0 } );
		await flush();

		state( ON );
		expect( await printer.printTest() ).toBe( false );
		expect( part( 'state' ).textContent ).toBe( 'Nothing to print' );
		expect( link.written ).toHaveLength( 1 );
	} );

	it( 'prints every ticket the issuer shows, once, and only with a printer and printing on', async () => {
		start();
		const ticket = { code: 'A012', service: 'Protocolo', type: 'general', follow: 'https://x.test/f#t' };
		const issued = () => document.dispatchEvent( new window.CustomEvent( 'waitcast:ticket-issued', { detail: ticket } ) );
		state( ON );
		issued();
		await flush();
		expect( link.written ).toHaveLength( 0 );
		await printer.connect( 'bluetooth' );
		issued();
		await flush();
		expect( link.written ).toHaveLength( 1 );
		const expected = escpos.ticket( paperTicket( ticket, ON, NOW, CONFIG ), { width: 58, codepage: undefined } );
		expect( Array.from( link.written[ 0 ] ) ).toEqual( Array.from( expected ) );
		expect( await printer.printTicket( null ) ).toBe( false );

		state( Object.assign( {}, ON, { print: false } ) );
		issued();
		await flush();
		expect( link.written ).toHaveLength( 1 );
		expect( reporter() ).toEqual( {} );
	} );

	it( 'reports a write that failed as a lost printer, without a print time', async () => {
		start( { stored: 'usb' } );
		state( ON );
		await flush();
		expect( reporter() ).toEqual( { printer: 'ready' } );
		link.writeAnswer = false;
		expect( await printer.printTicket( { code: 'A001' } ) ).toBe( false );
		expect( part( 'state' ).textContent ).toBe( 'Disconnected' );
		expect( reporter() ).toEqual( { printer: 'disconnected' } );
		// No printer, nothing written.
		expect( await printer.printTicket( { code: 'A001' } ) ).toBe( false );
		expect( link.written ).toHaveLength( 1 );
	} );

	it( 'reopens the printer kept here on the first state, once at a time', async () => {
		start( { stored: 'bluetooth' } );
		state( ON );
		state( ON );
		await flush();
		expect( link.restore ).toHaveBeenCalledTimes( 1 );
		expect( link.restore ).toHaveBeenCalledWith( 'bluetooth' );
		expect( link.current().kind ).toBe( 'bluetooth' );
		expect( link.paper ).toHaveBeenCalled();
		state( ON );
		await flush();
		expect( link.restore ).toHaveBeenCalledTimes( 1 );
		expect( reporter() ).toEqual( { printer: 'ready' } );
		await printer.printTicket( { code: 'A001' } );
		await vi.advanceTimersByTimeAsync( 5000 );
		expect( reporter() ).toEqual( { printer: 'ready', printed_ago: 5 } );
	} );

	it( 'keeps reporting a printer it could not reopen as disconnected, and ignores a stored value it does not know', async () => {
		start( { stored: 'usb', restoreAnswer: false } );
		state( ON );
		await flush();
		expect( link.paper ).not.toHaveBeenCalled();
		expect( reporter() ).toEqual( { printer: 'disconnected' } );

		start( { stored: 'serial' } );
		state( ON );
		await flush();
		expect( link.restore ).not.toHaveBeenCalled();
		expect( reporter() ).toEqual( { printer: 'none' } );
	} );

	it( 'forgets the paper when the printer changes, and keeps the last answer when the printer says nothing', async () => {
		start( { paperAnswer: 'no_paper' } );
		state( ON );
		await printer.connect( 'usb' );
		await flush();
		expect( printer.state().paper ).toBe( 'no_paper' );
		link.paperAnswer = null;
		reporter();
		await flush();
		expect( printer.state().paper ).toBe( 'no_paper' );
		link.change();
		expect( printer.state().paper ).toBeNull();

		// Connecting again starts with no answer.
		link.paperAnswer = 'no_paper';
		reporter();
		await flush();
		link.paperAnswer = null;
		await printer.connect( 'usb' );
		await flush();
		expect( printer.state().paper ).toBeNull();
	} );

	it( 'works without storage', async () => {
		start();
		const getItem = vi.spyOn( window.Storage.prototype, 'getItem' ).mockImplementation( () => {
			throw new Error( 'blocked' );
		} );
		const setItem = vi.spyOn( window.Storage.prototype, 'setItem' ).mockImplementation( () => {
			throw new Error( 'blocked' );
		} );
		state( ON );
		expect( await printer.connect( 'usb' ) ).toBe( true );
		expect( reporter().printer ).toBe( 'ready' );
		getItem.mockRestore();
		setItem.mockRestore();
	} );
} );

describe( 'a test asked from Devices', () => {
	let device;
	let link;
	let printer;
	const UNTIL = Math.floor( NOW / 1000 ) + 600;
	const SAMPLE = Object.assign( {}, ON, { codepage: 'cp860', sample: { prefix: 'A', sector: '', place: '', service: 'Protocolo' } } );

	function start( options ) {
		document.body.innerHTML = MARKUP;
		window.localStorage.clear();
		if ( options && options.stored ) {
			window.localStorage.setItem( STORE_KEY, options.stored );
		}
		link = fakeLink( options );
		device = { request: vi.fn( () => Promise.resolve( { ok: true } ) ), now: () => NOW };
		printer = createPrinter( { window, config: CONFIG, device, keyboard, escpos, link: options && options.noLink ? null : link } );
		printer.bind();
	}

	function told() {
		return device.request.mock.calls.filter( ( call ) => 'issuer/printer/test' === call[ 0 ] ).map( ( call ) => call[ 1 ].body );
	}

	afterEach( () => {
		window.localStorage.clear();
	} );

	it( 'prints once the printer reopened and says it printed', async () => {
		start( { stored: 'usb' } );
		printer.update( { ...SAMPLE, test: { id: 'a1', until: UNTIL } } );
		await vi.waitFor( () => expect( told() ).toEqual( [ { request: 'a1', result: 'printed' } ] ) );
		expect( link.restore ).toHaveBeenCalledWith( 'usb' );
		expect( link.written ).toHaveLength( 1 );
		expect( device.request.mock.calls.find( ( call ) => 'issuer/printer/test' === call[ 0 ] )[ 1 ].method ).toBe( 'POST' );

		printer.update( { ...SAMPLE, test: { id: 'a1', until: UNTIL } } );
		await Promise.resolve();
		expect( await printer.answerTest( { id: 'a1', until: UNTIL } ) ).toBeNull();
		expect( link.written ).toHaveLength( 1 );
		expect( told() ).toHaveLength( 1 );
	} );

	it( 'answers nothing to a request that ended or is out of shape', async () => {
		start( { stored: 'usb' } );
		printer.update( SAMPLE );
		expect( await printer.answerTest( { id: 'b1', until: Math.floor( NOW / 1000 ) } ) ).toBeNull();
		expect( await printer.answerTest( { id: 7, until: UNTIL } ) ).toBeNull();
		expect( await printer.answerTest( { id: 'b2' } ) ).toBeNull();
		expect( await printer.answerTest( null ) ).toBeNull();
		expect( told() ).toEqual( [] );
		expect( link.written ).toHaveLength( 0 );
	} );

	it( 'says why it could not print', async () => {
		start( {} );
		printer.update( SAMPLE );
		expect( await printer.answerTest( { id: 'c1', until: UNTIL } ) ).toBe( 'none' );

		start( { stored: 'usb', restoreAnswer: false } );
		printer.update( SAMPLE );
		expect( await printer.answerTest( { id: 'c2', until: UNTIL } ) ).toBe( 'disconnected' );

		start( { stored: 'usb', noLink: true } );
		printer.update( SAMPLE );
		expect( await printer.answerTest( { id: 'c3', until: UNTIL } ) ).toBe( 'disconnected' );

		start( { stored: 'usb' } );
		printer.update( ON );
		expect( await printer.answerTest( { id: 'c4', until: UNTIL } ) ).toBe( 'no_sample' );

		start( { stored: 'usb', paperAnswer: 'no_paper' } );
		printer.update( SAMPLE );
		expect( await printer.answerTest( { id: 'c5', until: UNTIL } ) ).toBe( 'no_paper' );
		expect( link.written ).toHaveLength( 0 );

		start( { stored: 'usb' } );
		link.writeAnswer = false;
		printer.update( SAMPLE );
		expect( await printer.answerTest( { id: 'c6', until: UNTIL } ) ).toBe( 'failed' );
		expect( told().map( ( body ) => body.result ) ).toEqual( [ 'failed' ] );
	} );

	it( 'keeps its result when the site cannot be told, and needs no device to print', async () => {
		start( { stored: 'usb' } );
		device.request = vi.fn( () => Promise.reject( new Error( 'offline' ) ) );
		printer.update( SAMPLE );
		expect( await printer.answerTest( { id: 'd1', until: UNTIL } ) ).toBe( 'printed' );

		document.body.innerHTML = MARKUP;
		link = fakeLink( { stored: 'usb' } );
		window.localStorage.setItem( STORE_KEY, 'usb' );
		printer = createPrinter( { window, config: CONFIG, escpos, link } );
		printer.update( SAMPLE );
		expect( await printer.answerTest( { id: 'd2', until: Math.floor( Date.now() / 1000 ) + 600 } ) ).toBe( 'printed' );
	} );
} );
