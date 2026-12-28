import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest';
import { createRequire } from 'node:module';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

const require = createRequire( import.meta.url );
const { createPrinter, paperTicket, paperTest, paperTables, clock, HOLD, RING, MOVE, IDLE, LENGTH, STORE_KEY } = require( '../../assets/js/issuer-printer.js' );
const escpos = require( '../../assets/js/escpos.js' );
const { keyboard } = require( '../../assets/js/device.js' );
const { createLink } = require( '../../assets/js/printer-link.js' );
import { fakeBridge } from './fake-bridge.js';

// The vendored encoder, as the browser runs it: a script that declares one global.
const LIB = require.resolve( '../../libs/js/qrcodegen-1.8.0.min.js' );
const sandbox = {};
vm.runInNewContext( readFileSync( LIB, 'utf8' ), sandbox, { filename: LIB } );

const STRINGS = {
	checking: 'Checking…',
	failed: 'Could not check.',
	none: 'No printer connected',
	unavailable: 'Not available here',
	priority: 'Priority',
	testBanner: '*** TEST PRINT ***',
	testInvalid: 'Not a valid ticket',
	connected: 'Connected',
	ready: 'Printer ready',
	noPaper: 'Out of paper',
	lost: 'Disconnected',
	connecting: 'Connecting…',
	connectFailed: 'Could not connect',
	noSample: 'Nothing to print',
	tablesTitle: 'CODE TABLE TEST',
	tablesBefore: 'Note the line.',
	tablesAfter: 'Type the number.',
	tablesSaved: 'Saved: %1$s, %2$s.',
	tablesBrands: { generic: 'Generic', elgin: 'Elgin' },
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

const ON = { print: true, connection: 'bluetooth', width: 58, header: [ 'Centro' ], notes: { follow: 'Follow it above.', panel: 'Panel by the door.' }, setup_until: null, sample: null, follow_length: 80 };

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
			followNote: 'Follow it above.',
			panelNote: 'Panel by the door.',
		} );
		expect( paperTicket( { code: 'A001', type: 'general' }, {}, NOW, { strings: {} } ) ).toMatchObject( { header: [], level: '', sector: '', follow: '', followNote: '', panelNote: '' } );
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
			followNote: 'Follow it above.',
			panelNote: 'Panel by the door.',
			length: 80,
		} );
		expect( paperTest( ON, NOW, CONFIG, escpos ) ).toBeNull();
		expect( paperTest( { sample: { prefix: 'A' } }, NOW, { strings: {}, timezone: 'America/Sao_Paulo' }, escpos ) ).toMatchObject( { banner: [], header: [], code: 'A432', sector: '', length: 0 } );
	} );

	it( 'leaves every missing field empty, a general ticket without a level, and a priority one without its string', () => {
		expect( paperTicket( {}, {}, NOW, CONFIG ) ).toMatchObject( { level: '', code: '', sector: '', place: '', service: '', follow: '' } );
		expect( paperTicket( { type: 'general' }, ON, NOW, CONFIG ).level ).toBe( '' );
		expect( paperTicket( { type: 'priority' }, ON, NOW, { strings: {} } ).level ).toBe( '' );
		expect( paperTest( { sample: { prefix: 'A', service: 'X' } }, NOW, CONFIG, escpos ) ).toMatchObject( { sector: '', place: '', service: 'X', followNote: '', panelNote: '' } );
		expect( paperTest( { sample: { prefix: 'A' } }, NOW, CONFIG, escpos ).service ).toBe( '' );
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

	it( 'starts empty, opens clean and says so, and shows the code or the printer step alone', async () => {
		expect( printer.state().digits ).toBe( '' );
		state( ON );
		part( 'error' ).textContent = 'old';
		expect( printer.open() ).toBe( true );
		expect( part( 'error' ).textContent ).toBe( '' );
		type( '123' );
		expect( part( 'digits' ).querySelectorAll( '.is-filled' ) ).toHaveLength( 3 );
		printer.open();
		expect( digits() ).toBe( '', 'Opened again: the boxes are drawn empty.' );
		expect( part( 'digits' ).querySelectorAll( '.is-filled' ) ).toHaveLength( 0 );
		type( '123456' );
		device.request.mockResolvedValueOnce( { ok: true } );
		expect( await printer.confirm() ).toBe( true );
		expect( part( 'error' ).textContent ).toBe( '' );
		expect( part( 'printer' ).hidden ).toBe( false );
		expect( part( 'code' ).hidden ).toBe( true );
		printer.open();
		expect( part( 'printer' ).hidden ).toBe( true );
		part( 'error' ).textContent = 'old';
		printer.close();
		expect( part( 'error' ).textContent ).toBe( '' );
	} );

	it( 'closes a minute after it opened untouched, and every key, confirm or connect keeps it open', async () => {
		state( ON );
		printer.open();
		vi.advanceTimersByTime( IDLE );
		expect( part( 'panel' ).hidden ).toBe( true );
		printer.open();
		vi.advanceTimersByTime( IDLE - 1 );
		printer.press( '1' );
		vi.advanceTimersByTime( IDLE - 1 );
		expect( part( 'panel' ).hidden ).toBe( false, 'A key re-arms the minute.' );
		type( '23456' );
		device.request.mockReturnValueOnce( new Promise( () => {} ) );
		vi.advanceTimersByTime( IDLE - 1 );
		printer.confirm();
		vi.advanceTimersByTime( IDLE - 1 );
		expect( part( 'panel' ).hidden ).toBe( false, 'Confirm re-arms the minute.' );
	} );

	it( 'takes no key while it checks a code, and only a single digit', () => {
		state( ON );
		printer.open();
		printer.press( '12' );
		printer.press( 'a1' );
		printer.press( '1a' );
		expect( digits() ).toBe( '' );
		type( '123456' );
		device.request.mockReturnValueOnce( new Promise( () => {} ) );
		printer.confirm();
		printer.press( 'erase' );
		expect( printer.state().digits ).toBe( '123456' );
	} );

	it( 'reads the time from a device without a clock of its own', () => {
		const bare = createPrinter( { window, config: CONFIG, device: { request: vi.fn() }, keyboard } );
		bare.bind();
		bare.update( { ...ON, setup_until: Math.floor( Date.now() / 1000 ) + 600 } );
		expect( bare.state().shown ).toBe( 'code' );
	} );

	it( 'reads a state that is not an object as none, and lets a hold go when printing stops', () => {
		state( 'yes' );
		expect( printer.state().printing ).toBeNull();
		state( ON );
		pointer( document.querySelector( '[data-wc-issuer="logo"]' ), 'pointerdown' );
		expect( printer.state().holding ).toBe( true );
		state( { ...ON, print: false } );
		expect( printer.state().holding ).toBe( false );
	} );

	it( 'opens for a setup code only while it is ahead of the clock, never over the printer step, and once per code', async () => {
		const until = Math.floor( NOW / 1000 );
		state( { ...ON, setup_until: until } );
		expect( printer.state().shown ).toBeNull( 'Ending now is ended.' );
		state( { ...ON, setup_until: String( until + 600 ) } );
		expect( printer.state().shown ).toBeNull( 'Not a number.' );
		state( { ...ON, setup_until: until + 600 } );
		expect( printer.state().shown ).toBe( 'code' );
		printer.close();
		state( { ...ON, setup_until: until + 600 } );
		state( { ...ON, setup_until: until + 600 } );
		expect( printer.state().shown ).toBeNull();
		printer.open();
		type( '123456' );
		device.request.mockResolvedValueOnce( { ok: true } );
		await printer.confirm();
		state( { ...ON, setup_until: until + 900 } );
		expect( printer.state().shown ).toBe( 'printer', 'A new code does not take the printer step away.' );
	} );

	it( 'lets the ring go with the hold, holds once at a time, and never while the panel is open', () => {
		state( ON );
		const logo = document.querySelector( '[data-wc-issuer="logo"]' );
		pointer( logo, 'pointerdown' );
		pointer( logo, 'pointerup' );
		vi.advanceTimersByTime( HOLD );
		expect( logo.classList.contains( 'is-holding' ) ).toBe( false );
		pointer( logo, 'pointerdown' );
		pointer( logo, 'pointerdown' );
		pointer( logo, 'pointerup' );
		vi.advanceTimersByTime( HOLD );
		expect( part( 'panel' ).hidden ).toBe( true, 'The first hold was dropped by the second.' );
		printer.open();
		type( '12' );
		pointer( logo, 'pointerdown' );
		vi.advanceTimersByTime( HOLD );
		expect( digits() ).toBe( '12' );
	} );

	it( 'works on a page without the printer step, a connect button, the test button or the keys', async () => {
		const reach = async ( page ) => {
			page.update( ON );
			page.open();
			'123456'.split( '' ).forEach( ( key ) => page.press( key ) );
			device.request.mockResolvedValueOnce( { ok: true } );
			return page.confirm();
		};
		for ( const name of [ 'printer', 'test', 'keys' ] ) {
			document.body.innerHTML = MARKUP;
			part( name ).remove();
			const page = createPrinter( { window, config: CONFIG, device, keyboard } );
			expect( () => page.bind() ).not.toThrow();
			expect( await reach( page ) ).toBe( true, name );
		}
		document.body.innerHTML = MARKUP;
		part( 'usb' ).remove();
		part( 'bluetooth' ).querySelector( 'button' ).remove();
		const page = createPrinter( { window, config: CONFIG, device } );
		expect( () => page.bind() ).not.toThrow();
		expect( await reach( page ) ).toBe( true );
		expect( part( 'bluetooth-state' ).textContent ).toBe( 'Not available here', 'The printer step was drawn.' );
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
		// The encoder only where a test puts it, so the QR prints as before.
		delete window.qrcodegen;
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

	it( 'prints in the columns, the table number and the QR the issuer\'s settings name (#610, #719)', async () => {
		// The page's encoder, so the default would print the QR as an image.
		start();
		window.qrcodegen = sandbox.qrcodegen;
		const set = Object.assign( {}, SAMPLE, { width: 80, columns: 42, codepage_number: 16, qr: 'printer', qr_size: 'small' } );
		const ticket = { code: 'A012', service: 'Atendimento de protocolo geral da unidade escola central', type: 'general', follow: 'https://x.test/f#t' };
		state( set );
		await printer.connect( 'usb' );
		await printer.printTest();
		await printer.printTicket( ticket );
		const options = { width: 80, codepage: 'cp860', number: 16, columns: 42, qr: 'printer', qrSize: 'small' };
		expect( Array.from( link.written[ 0 ] ) ).toEqual( Array.from( escpos.test( paperTest( set, NOW, CONFIG, escpos ), options ) ) );
		expect( Array.from( link.written[ 1 ] ) ).toEqual( Array.from( escpos.ticket( paperTicket( ticket, set, NOW, CONFIG ), options ) ) );
		expect( Array.from( link.written[ 1 ].slice( 0, 5 ) ) ).toEqual( [ 0x1b, 0x40, 0x1b, 0x74, 16 ] );
		expect( Array.from( link.written[ 1 ] ) ).not.toEqual( Array.from( escpos.ticket( paperTicket( ticket, set, NOW, CONFIG ), Object.assign( {}, options, { columns: 48 } ) ) ) );
		expect( Array.from( link.written[ 1 ] ) ).not.toEqual( Array.from( escpos.ticket( paperTicket( ticket, set, NOW, CONFIG ), Object.assign( {}, options, { qr: 'image' } ) ) ) );
		expect( Array.from( link.written[ 1 ] ) ).not.toEqual( Array.from( escpos.ticket( paperTicket( ticket, set, NOW, CONFIG ), Object.assign( {}, options, { qrSize: 'large' } ) ) ) );
	} );

	it( 'prints with the brand the issuer\'s settings name, and reports a USB printer\'s vendor (#610)', async () => {
		start( { stored: 'usb' } );
		const set = Object.assign( {}, SAMPLE, { width: 80, profile: 'bematech' } );
		state( set );
		await flush();
		link.open = { kind: 'usb', name: 'MP-4200 TH', vendor: 0x0b1b };
		await printer.printTest();
		const options = { width: 80, codepage: 'cp850', number: null, columns: 0, qr: 'image', profile: 'bematech' };
		expect( Array.from( link.written[ 0 ] ) ).toEqual( Array.from( escpos.test( paperTest( set, NOW, CONFIG, escpos ), options ) ) );
		expect( Array.from( link.written[ 0 ].slice( 0, 4 ) ) ).toEqual( [ 0x1d, 0xf9, 0x20, 0x31 ] );
		expect( reporter() ).toMatchObject( { printer_name: 'MP-4200 TH', printer_vendor: 0x0b1b } );
		link.open = { kind: 'bridge', name: 'MP-4200 TH', vendor: null };
		expect( reporter() ).not.toHaveProperty( 'printer_vendor' );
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
		// The printer's name travels for the Devices list (#605).
		expect( reporter() ).toEqual( { printer: 'ready', printer_name: 'Again' } );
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
		expect( reporter() ).toEqual( { printer: 'ready', printer_name: 'Again' } );
		await printer.printTicket( { code: 'A001' } );
		await vi.advanceTimersByTimeAsync( 5000 );
		expect( reporter() ).toEqual( { printer: 'ready', printed_ago: 5, printer_name: 'Again' } );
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

	it( 'enables a connect button only where the browser reaches it and there is a link', async () => {
		start();
		delete window.navigator.bluetooth;
		state( ON );
		printer.open();
		'123456'.split( '' ).forEach( ( key ) => printer.press( key ) );
		device.request.mockResolvedValueOnce( { ok: true } );
		await printer.confirm();
		const button = ( kind ) => part( kind ).querySelector( 'button' );
		expect( button( 'usb' ).disabled ).toBe( false );
		expect( button( 'bluetooth' ).disabled ).toBe( true );
		start( { noLink: true } );
		state( ON );
		printer.open();
		'123456'.split( '' ).forEach( ( key ) => printer.press( key ) );
		device.request.mockResolvedValueOnce( { ok: true } );
		await printer.confirm();
		expect( button( 'usb' ).disabled ).toBe( true );
	} );

	it( 'keeps the panel open on a connect or a test, and checks the paper after a print', async () => {
		start( { paperAnswer: 'no_paper' } );
		state( SAMPLE );
		printer.open();
		vi.advanceTimersByTime( IDLE - 1 );
		printer.connect( 'usb' );
		await flush();
		vi.advanceTimersByTime( IDLE - 1 );
		expect( part( 'panel' ).hidden ).toBe( false );
		printer.printTest();
		await flush();
		vi.advanceTimersByTime( IDLE - 1 );
		expect( part( 'panel' ).hidden ).toBe( false );
		link.paper.mockClear();
		await printer.printTicket( { code: 'A001', type: 'general' } );
		await flush();
		expect( link.paper ).toHaveBeenCalled();
	} );

	it( 'prints no test before printing is on', async () => {
		start();
		expect( await printer.printTest() ).toBe( false );
		expect( part( 'state' ).textContent ).toBe( 'Nothing to print' );
		expect( link.write ).not.toHaveBeenCalled();
	} );

	it( 'reopens no bridge kept here once the issuer prints by USB or Bluetooth, and draws a reopened printer', async () => {
		start( { stored: 'bridge' } );
		state( ON );
		await flush();
		expect( link.restore ).not.toHaveBeenCalled();
		start( { stored: 'bluetooth', paperAnswer: null } );
		state( ON );
		await flush();
		expect( part( 'state' ).textContent ).toBe( 'Printer ready' );
	} );

	it( 'redraws when the link says the printer changed', async () => {
		start();
		state( ON );
		await printer.connect( 'usb' );
		await flush();
		expect( part( 'state' ).textContent ).toBe( 'Printer ready' );
		link.open = null;
		link.change();
		expect( part( 'state' ).textContent ).toBe( 'Disconnected' );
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

	it( 'prints the table test a request names, even with no service to sample (#610)', async () => {
		start( { stored: 'usb' } );
		printer.update( { ...ON, test: { id: 't1', until: UNTIL, paper: 'tables' } } );
		await vi.waitFor( () => expect( told() ).toEqual( [ { request: 't1', result: 'printed' } ] ) );
		const fields = paperTables( ON, NOW, CONFIG );
		expect( fields ).toEqual( { title: 'CODE TABLE TEST', label: 'Centro', before: 'Note the line.', after: 'Type the number.', saved: 'Saved: %1$s, %2$s.', brand: '', when: clock( NOW, CONFIG ).when } );
		expect( paperTables( { ...ON, profile: 'elgin' }, NOW, CONFIG ).brand ).toBe( 'Elgin' );
		expect( Array.from( link.written[ 0 ] ) ).toEqual( Array.from( escpos.tables( fields, { width: 58, codepage: undefined, number: undefined, columns: undefined, qr: undefined, profile: undefined } ) ) );
		expect( paperTables( {}, NOW, { strings: {} } ) ).toMatchObject( { title: '', label: '', before: '', after: '', saved: '', brand: '' } );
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

	it( 'answers "no sample" without the encoder, and prints without any device', async () => {
		start( { stored: 'bluetooth' } );
		const bare = createPrinter( { window, config: CONFIG, device, link } );
		bare.update( SAMPLE );
		await vi.waitFor( () => expect( link.current() ).not.toBeNull() );
		expect( await bare.answerTest( { id: 'fake-t1', until: UNTIL } ) ).toBe( 'no_sample' );
		const mute = createPrinter( { window, config: CONFIG, device: { now: () => NOW }, escpos, link } );
		mute.update( SAMPLE );
		expect( await mute.answerTest( { id: 'fake-t3', until: UNTIL } ) ).toBe( 'printed', 'A device that cannot ask the site.' );
		const alone = createPrinter( { window, config: CONFIG, escpos, link } );
		alone.update( SAMPLE );
		expect( await alone.answerTest( { id: 'fake-t2', until: Math.floor( Date.now() / 1000 ) + 600 } ) ).toBe( 'printed', 'Its own clock, and no device to tell.' );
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

describe( 'printing through the local bridge', () => {
	const BRIDGE_STRINGS = Object.assign( {}, STRINGS, {
		bridgeFound: 'Bridge %s found',
		bridgeMissing: 'Bridge not found on this computer',
		bridgeOld: 'Bridge %s is out of date.',
		searching: 'Looking for the bridge…',
		noPrinters: 'The bridge sees no printer.',
		receipt: 'Receipt',
		showAll: 'Show all printers',
		showHidden: 'Show all printers (hidden: %d)',
		showReceipt: 'Show receipt printers only',
		chooseFailed: 'The bridge could not take that printer.',
		ports: { usb: 'USB', network: 'Network', virtual: 'Virtual', other: 'Other' },
	} );
	const DOWNLOADS = {
		windows: 'https://github.com/rpgmem/waitcast/releases/download/v1.9.0/waitcast-bridge-1.9.0-windows-amd64.exe',
		linux: 'https://github.com/rpgmem/waitcast/releases/download/v1.9.0/waitcast-bridge-1.9.0-linux-amd64',
		checksums: 'https://github.com/rpgmem/waitcast/releases/download/v1.9.0/waitcast-bridge-1.9.0.sha256',
	};
	const BRIDGE_MARKUP = MARKUP.replace( '<ul>', '<ul data-wc-printer="ways">' ).replace( '<p data-wc-printer="state"></p>', `
			<div data-wc-printer="bridge" hidden>
				<p data-wc-printer="bridge-state"></p>
				<div data-wc-printer="bridge-found" hidden>
					<ul data-wc-printer="bridge-list"></ul>
					<p data-wc-printer="bridge-empty" hidden></p>
					<button data-wc-printer="bridge-all" data-wc-printer-action="all" hidden></button>
				</div>
				<div data-wc-printer="bridge-missing" hidden>
					<a data-wc-printer="bridge-windows" href="#">Windows</a>
					<a data-wc-printer="bridge-linux" href="#">Linux</a>
					<a data-wc-printer="bridge-checksums" href="#">SHA-256</a>
				</div>
				<button data-wc-printer-action="find">Search again</button>
			</div>
			<p data-wc-printer="state"></p>` );
	const VIA = Object.assign( {}, ON, { connection: 'bridge', width: 80, codepage: 'cp860', sample: { prefix: 'A', sector: '', place: '', service: 'Protocolo' } } );

	let bridge;
	let printer;
	let reporter;
	let device;

	function start( overrides, config ) {
		document.body.innerHTML = BRIDGE_MARKUP;
		window.localStorage.clear();
		bridge = fakeBridge( overrides );
		reporter = null;
		device = {
			request: vi.fn( () => Promise.resolve( { ok: true } ) ),
			now: () => NOW,
			report: ( fn ) => {
				reporter = fn;
			},
		};
		const link = createLink( { window, navigator: {}, fetch: bridge.fetch } );
		printer = createPrinter( { window, config: config || Object.assign( {}, CONFIG, { strings: BRIDGE_STRINGS, bridge: DOWNLOADS } ), device, keyboard, escpos, link } );
		printer.bind();
	}

	function state( printing ) {
		document.dispatchEvent( new window.CustomEvent( 'waitcast:issuer-state', { detail: printing } ) );
	}

	const flush = () => vi.advanceTimersByTimeAsync( 0 );
	const names = () => Array.from( part( 'bridge-list' ).querySelectorAll( '[data-wc-printer-action="choose"]' ) ).map( ( button ) => button.getAttribute( 'data-wc-printer-name' ) );
	const option = ( name ) => part( 'bridge-list' ).querySelector( '[data-wc-printer-name="' + name + '"]' );

	async function openPanel() {
		device.request.mockResolvedValueOnce( { ok: true } );
		printer.open();
		'123456'.split( '' ).forEach( ( key ) => printer.press( key ) );
		await printer.confirm();
		await flush();
	}

	beforeEach( () => {
		vi.useFakeTimers();
	} );

	afterEach( () => {
		vi.useRealTimers();
		window.localStorage.clear();
	} );

	it( 'shows the bridge in place of USB and Bluetooth, and lists its printers, receipt ones first', async () => {
		start();
		state( VIA );
		await flush();
		await openPanel();
		expect( part( 'ways' ).hidden ).toBe( true );
		expect( part( 'bridge' ).hidden ).toBe( false );
		expect( part( 'bridge-state' ).textContent ).toBe( 'Bridge 1.9.0 found' );
		expect( part( 'bridge-state' ).classList.contains( 'is-found' ) ).toBe( true );
		expect( part( 'bridge-found' ).hidden ).toBe( false );
		expect( part( 'bridge-missing' ).hidden ).toBe( true );
		expect( names() ).toEqual( [ 'EPSON TM-T20X Receipt', 'HP LaserJet' ] );
		expect( option( 'EPSON TM-T20X Receipt' ).querySelector( '.wc-printer-kind' ).textContent ).toBe( 'Receipt · USB' );
		expect( option( 'HP LaserJet' ).querySelector( '.wc-printer-kind' ).textContent ).toBe( 'Network' );
		expect( option( 'EPSON TM-T20X Receipt' ).getAttribute( 'aria-pressed' ) ).toBe( 'false' );
		expect( part( 'bridge-all' ).hidden ).toBe( false );
		expect( part( 'bridge-all' ).textContent ).toBe( 'Show all printers (hidden: 1)' );
		expect( part( 'state' ).textContent ).toBe( 'No printer connected' );
		expect( part( 'test' ).hidden ).toBe( true );
	} );

	it( 'shows every printer on request, and only the physical ones again', async () => {
		start();
		state( VIA );
		await openPanel();
		part( 'bridge-all' ).click();
		expect( names() ).toContain( 'Microsoft Print to PDF' );
		expect( option( 'Microsoft Print to PDF' ).querySelector( '.wc-printer-kind' ).textContent ).toBe( 'Virtual' );
		expect( part( 'bridge-all' ).textContent ).toBe( 'Show receipt printers only' );
		part( 'bridge-all' ).click();
		expect( names() ).not.toContain( 'Microsoft Print to PDF' );
	} );

	it( 'offers no toggle when nothing is hidden, and says when the bridge sees no printer', async () => {
		start( { virtual: [] } );
		state( VIA );
		await openPanel();
		expect( part( 'bridge-all' ).hidden ).toBe( true );
		expect( part( 'bridge-empty' ).hidden ).toBe( true );

		start( { printers: [], virtual: [ { name: 'PDF', port_kind: 'virtual' } ] } );
		state( VIA );
		await openPanel();
		expect( names() ).toEqual( [] );
		expect( part( 'bridge-empty' ).hidden ).toBe( false );
		expect( part( 'bridge-empty' ).textContent ).toBe( 'The bridge sees no printer.' );
		expect( part( 'bridge-all' ).textContent ).toBe( 'Show all printers (hidden: 1)' );
		part( 'bridge-all' ).click();
		expect( names() ).toEqual( [ 'PDF' ] );
		expect( part( 'bridge-empty' ).hidden ).toBe( true );
	} );

	it( 'connects by choosing a printer, marks it, remembers the bridge and prints the test to it', async () => {
		start();
		state( VIA );
		await openPanel();
		option( 'EPSON TM-T20X Receipt' ).click();
		expect( part( 'state' ).textContent ).toBe( 'Connecting…' );
		expect( option( 'HP LaserJet' ).disabled ).toBe( true );
		await flush();
		expect( bridge.state.selected ).toBe( 'EPSON TM-T20X Receipt' );
		expect( window.localStorage.getItem( STORE_KEY ) ).toBe( 'bridge' );
		expect( option( 'EPSON TM-T20X Receipt' ).getAttribute( 'aria-pressed' ) ).toBe( 'true' );
		expect( option( 'EPSON TM-T20X Receipt' ).classList.contains( 'is-chosen' ) ).toBe( true );
		expect( option( 'HP LaserJet' ).disabled ).toBe( false );
		expect( part( 'state' ).textContent ).toBe( 'Printer ready' );
		expect( part( 'test' ).hidden ).toBe( false );

		part( 'test' ).click();
		await flush();
		const job = bridge.calls.find( ( call ) => '/v1/print' === call.path );
		expect( Array.from( job.body ) ).toEqual( Array.from( escpos.test( paperTest( VIA, NOW, { ...CONFIG, strings: BRIDGE_STRINGS }, escpos ), { width: 80, codepage: 'cp860' } ) ) );
	} );

	it( 'says when the bridge would not take the printer', async () => {
		start();
		state( VIA );
		await openPanel();
		bridge.state.printers = [];
		bridge.state.virtual = [];
		option( 'HP LaserJet' ).click();
		await flush();
		expect( part( 'state' ).textContent ).toBe( 'The bridge could not take that printer.' );
		expect( printer.state().bridge.selected ).toBe( '' );
		expect( window.localStorage.getItem( STORE_KEY ) ).toBeNull();
		expect( await printer.choose( '' ) ).toBe( false );
	} );

	it( 'opens the printer the bridge already keeps, marked, without a tap', async () => {
		start( { selected: 'HP LaserJet' } );
		state( VIA );
		await flush();
		await openPanel();
		expect( option( 'HP LaserJet' ).getAttribute( 'aria-pressed' ) ).toBe( 'true' );
		expect( part( 'state' ).textContent ).toBe( 'Printer ready' );
		expect( reporter() ).toMatchObject( { printer: 'ready', printer_name: 'HP LaserJet', bridge: 'found', bridge_version: '1.9.0' } );
	} );

	it( 'offers the bridge of this release when none answers, and finds it on Search again', async () => {
		start( { down: true } );
		state( VIA );
		await openPanel();
		expect( part( 'bridge-state' ).textContent ).toBe( 'Bridge not found on this computer' );
		expect( part( 'bridge-state' ).classList.contains( 'is-missing' ) ).toBe( true );
		expect( part( 'bridge-found' ).hidden ).toBe( true );
		expect( part( 'bridge-missing' ).hidden ).toBe( false );
		expect( part( 'bridge-windows' ).getAttribute( 'href' ) ).toBe( DOWNLOADS.windows );
		expect( part( 'bridge-linux' ).getAttribute( 'href' ) ).toBe( DOWNLOADS.linux );
		expect( part( 'bridge-checksums' ).getAttribute( 'href' ) ).toBe( DOWNLOADS.checksums );
		expect( reporter() ).toEqual( { printer: 'none', bridge: 'missing' } );

		bridge.state.down = false;
		document.querySelector( '[data-wc-printer-action="find"]' ).click();
		expect( part( 'bridge-state' ).textContent ).toBe( 'Looking for the bridge…' );
		await flush();
		expect( part( 'bridge-state' ).textContent ).toBe( 'Bridge 1.9.0 found' );
		expect( part( 'bridge-missing' ).hidden ).toBe( true );
		expect( names() ).toHaveLength( 2 );
	} );

	it( 'calls a bridge of another API out of date and lists nothing from it', async () => {
		start( { api: 'v0', version: '0.9.0' } );
		state( VIA );
		await openPanel();
		expect( part( 'bridge-state' ).textContent ).toBe( 'Bridge 0.9.0 is out of date.' );
		expect( part( 'bridge-missing' ).hidden ).toBe( false );
		expect( bridge.calls.some( ( call ) => call.path.startsWith( '/v1/printers' ) ) ).toBe( false );
		expect( reporter() ).toEqual( { printer: 'none', bridge: 'outdated', bridge_version: '0.9.0' } );
	} );

	it( 'reports nothing of the bridge before it was looked for, and keeps links it was not given', async () => {
		start( { down: true }, Object.assign( {}, CONFIG, { strings: BRIDGE_STRINGS } ) );
		expect( reporter() ).toEqual( {} );
		state( Object.assign( {}, VIA, { connection: 'usb' } ) );
		await flush();
		expect( reporter() ).toEqual( { printer: 'none' } );
		expect( bridge.calls ).toHaveLength( 0 );
		state( VIA );
		await openPanel();
		expect( part( 'bridge-windows' ).getAttribute( 'href' ) ).toBe( '#' );
	} );

	it( 'shows USB and Bluetooth again on an issuer that stopped printing through the bridge', async () => {
		start();
		state( VIA );
		await openPanel();
		state( Object.assign( {}, VIA, { connection: 'usb' } ) );
		printer.close();
		await openPanel();
		expect( part( 'ways' ).hidden ).toBe( false );
		expect( part( 'bridge' ).hidden ).toBe( true );
	} );

	it( 'reconnects through the bridge at the next report, once the bridge or its printer is back', async () => {
		start( { down: true, selected: 'EPSON TM-T20X Receipt' } );
		window.localStorage.setItem( STORE_KEY, 'bridge' );
		state( VIA );
		await flush();
		expect( reporter() ).toEqual( { printer: 'disconnected', bridge: 'missing' } );
		await flush();
		bridge.state.down = false;
		// Each report looks again while no printer is open.
		reporter();
		await flush();
		expect( reporter() ).toMatchObject( { printer: 'ready', printer_name: 'EPSON TM-T20X Receipt', bridge: 'found' } );

		// The printer goes offline: a report's paper check loses it, and a
		// later report finds it again once it is back.
		bridge.state.connected = false;
		reporter();
		await flush();
		expect( reporter() ).toMatchObject( { printer: 'disconnected', bridge: 'found' } );
		await flush();
		bridge.state.connected = true;
		reporter();
		await flush();
		expect( reporter() ).toMatchObject( { printer: 'ready' } );
	} );

	it( 'draws each option as a button with its mark, name and kind, the kept one chosen and marked', async () => {
		start( { selected: 'HP LaserJet' } );
		state( VIA );
		await openPanel();
		const chosen = option( 'HP LaserJet' );
		expect( chosen.type ).toBe( 'button' );
		expect( chosen.className ).toBe( 'wc-printer-option is-chosen' );
		expect( chosen.getAttribute( 'aria-pressed' ) ).toBe( 'true' );
		expect( chosen.querySelector( '.wc-printer-pick' ).getAttribute( 'aria-hidden' ) ).toBe( 'true' );
		expect( chosen.querySelector( '.wc-printer-name' ).textContent ).toBe( 'HP LaserJet' );
		expect( option( 'EPSON TM-T20X Receipt' ).classList.contains( 'is-chosen' ) ).toBe( false );
		expect( option( 'EPSON TM-T20X Receipt' ).querySelector( '.wc-printer-kind' ).className ).toBe( 'wc-printer-kind is-receipt' );
		expect( part( 'bridge-list' ).childNodes ).toHaveLength( 2 );
		expect( part( 'bridge-state' ).classList.contains( 'is-missing' ) ).toBe( false );
		expect( part( 'test' ).hidden ).toBe( false, 'The kept printer reopened and drew the test.' );
	} );

	it( 'names a kind without the port strings, a receipt printer with no port alone, and "Show all printers" with nothing hidden', async () => {
		const strings = Object.assign( {}, BRIDGE_STRINGS );
		delete strings.ports;
		start( { virtual: [], printers: [ { name: 'R', port_kind: 'odd', receipt: true, physical: true }, { name: 'N', port_kind: 'odd', receipt: false, physical: true } ] }, Object.assign( {}, CONFIG, { strings, bridge: DOWNLOADS } ) );
		state( VIA );
		await openPanel();
		expect( option( 'R' ).querySelector( '.wc-printer-kind' ).textContent ).toBe( 'Receipt' );
		expect( option( 'N' ).querySelector( '.wc-printer-kind' ).textContent ).toBe( '' );
		expect( part( 'bridge-all' ).textContent ).toBe( 'Show all printers' );
	} );

	it( 'lists nothing and says nothing of printers where no bridge answers', async () => {
		start( { down: true } );
		state( VIA );
		await openPanel();
		expect( part( 'bridge-list' ).childNodes ).toHaveLength( 0 );
		expect( part( 'bridge-empty' ).textContent ).toBe( '' );
	} );

	it( 'works on a bridge screen without its list, its state, its found or missing parts, or its toggle', async () => {
		for ( const name of [ 'bridge-list', 'bridge-state', 'bridge-found', 'bridge-missing', 'bridge-empty', 'bridge-all' ] ) {
			start();
			part( name ).remove();
			state( VIA );
			await openPanel();
			expect( part( 'bridge' ).hidden ).toBe( false, name );
		}
	} );

	it( 'looks for the bridge only on an issuer that prints through it, and only on Search again', async () => {
		start();
		state( Object.assign( {}, VIA, { connection: 'usb' } ) );
		await openPanel();
		expect( bridge.calls ).toHaveLength( 0 );
		start();
		state( VIA );
		await openPanel();
		const asked = bridge.calls.length;
		part( 'panel' ).insertAdjacentHTML( 'beforeend', '<button data-wc-printer-action="other">Other</button>' );
		part( 'panel' ).querySelector( '[data-wc-printer-action="other"]' ).click();
		await flush();
		expect( bridge.calls ).toHaveLength( asked );
	} );

	it( 'keeps the panel open on a choice, takes one before any list, says so, and frees the list after a refusal', async () => {
		start();
		state( VIA );
		await flush();
		expect( await printer.choose( 'HP LaserJet' ) ).toBe( true, 'No list drawn yet: the choice still counts.' );
		await flush();
		expect( bridge.calls.some( ( call ) => '/v1/status' === call.path ) ).toBe( true, 'The paper is read after the choice.' );
		await openPanel();
		vi.advanceTimersByTime( IDLE - 1 );
		printer.choose( 'EPSON TM-T20X Receipt' );
		await flush();
		vi.advanceTimersByTime( IDLE - 1 );
		expect( part( 'panel' ).hidden ).toBe( false );
		expect( await printer.choose( 'Nobody' ) ).toBe( false );
		expect( option( 'HP LaserJet' ).disabled ).toBe( false );
		expect( part( 'test' ).disabled ).toBe( false );
	} );

	it( 'reports through the bridge without a link, and before the bridge was looked for', () => {
		start();
		const bare = createPrinter( { window, config: CONFIG } );
		bare.update( VIA );
		expect( () => bare.health() ).not.toThrow();
		const link = createLink( { window, navigator: {}, fetch: vi.fn( () => new Promise( () => {} ) ) } );
		const early = createPrinter( { window, config: CONFIG, link } );
		early.update( VIA );
		expect( () => early.health() ).not.toThrow();
	} );

	it( 'reads no list when one of the two lists fails, and reopens the kept printer through the bridge', async () => {
		start( { selected: 'HP LaserJet' } );
		const link = createLink( { window, navigator: {}, fetch: bridge.fetch } );
		const restore = vi.spyOn( link, 'restore' );
		const all = link.bridge.printers;
		link.bridge.printers = ( every ) => ( every ? Promise.resolve( null ) : all( every ) );
		const page = createPrinter( { window, config: Object.assign( {}, CONFIG, { strings: BRIDGE_STRINGS, bridge: DOWNLOADS } ), device, keyboard, escpos, link } );
		await page.findBridge();
		expect( page.state().bridge ).toBeNull();
		expect( restore ).toHaveBeenCalledWith( 'bridge' );
	} );

	it( 'does nothing of the bridge without a link', () => {
		document.body.innerHTML = BRIDGE_MARKUP;
		const lone = createPrinter( { window, config: CONFIG, device: { request: vi.fn() }, keyboard, escpos, link: null } );
		lone.bind();
		lone.update( VIA );
		return Promise.all( [ lone.findBridge(), lone.choose( 'X' ) ] ).then( ( answers ) => {
			expect( answers[ 1 ] ).toBe( false );
		} );
	} );
} );

describe( 'the printer panel\'s browser boot (#802)', () => {
	const file = require.resolve( '../../assets/js/issuer-printer.js' );
	const run = () => vm.runInThisContext( readFileSync( file, 'utf8' ), { filename: file } );

	afterEach( () => {
		delete window.WaitCast;
		delete window.waitcastPrinter;
	} );

	it( 'binds itself with the page\'s configuration, the device and a link, and publishes its api', () => {
		vi.useFakeTimers();
		document.body.innerHTML = MARKUP;
		const made = [];
		const device = { request: vi.fn( () => new Promise( () => {} ) ), now: () => NOW, report: vi.fn() };
		window.WaitCast = { device, keyboard, escpos, printerLink: { createLink: ( options ) => {
			made.push( options );
			return fakeLink();
		} } };
		window.waitcastPrinter = CONFIG;
		run();
		expect( typeof window.WaitCast.printer.createPrinter ).toBe( 'function' );
		expect( made[ 0 ].window ).toBe( window );
		expect( made[ 0 ].navigator ).toBe( window.navigator );
		expect( device.report ).toHaveBeenCalled();
		document.dispatchEvent( new window.CustomEvent( 'waitcast:issuer-state', { detail: ON } ) );
		pointer( document.querySelector( '[data-wc-issuer="logo"]' ), 'pointerdown' );
		vi.advanceTimersByTime( HOLD );
		expect( part( 'panel' ).hidden ).toBe( false );
		'123456'.split( '' ).forEach( ( key ) => document.querySelector( '[data-wc-key="' + key + '"]' ).click() );
		part( 'confirm' ).click();
		expect( part( 'error' ).textContent ).toBe( 'Checking…', 'The page\'s strings.' );
		vi.useRealTimers();
	} );
} );
