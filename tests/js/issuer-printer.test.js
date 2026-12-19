import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest';
import { createRequire } from 'node:module';

const require = createRequire( import.meta.url );
const { createPrinter, paperTicket, paperTest, clock, HOLD, RING, MOVE, IDLE, LENGTH } = require( '../../assets/js/issuer-printer.js' );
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
				<li data-wc-printer="usb"><small data-wc-printer="usb-state"></small></li>
				<li data-wc-printer="bluetooth"><small data-wc-printer="bluetooth-state"></small></li>
			</ul>
			<p data-wc-printer="state"></p>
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
