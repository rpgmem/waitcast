import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest';
import { createRequire } from 'node:module';
import { readFileSync } from 'node:fs';
import { runInThisContext } from 'node:vm';
import { resolve } from 'node:path';

const require = createRequire( import.meta.url );
const { createDevice, fitHeight, normalizeCode, keyboard, rowsOf, TOKEN_KEY, OFFSET_KEY, TIME_HEADER, REVISION_HEADER, RELOAD_KEY, RELOAD_GUARD, SOUND_KEY, HEALTH_EVERY, REQUEST_TIMEOUT, lastHour, LAST_HOUR, installButton } = require( '../../assets/js/device.js' );

const ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

const CONFIG = {
	rest: 'https://example.test/wp-json/waitcast/v1/',
	version: '0.1.0',
	alphabet: ALPHABET,
	length: '8',
	strings: {
		pairing: 'Pairing…',
		failed: 'Failed.',
		short: 'Type the whole code.',
		unpaired: 'No longer paired.',
		issuer: 'Ticket issuer',
		panel: 'Panel',
	},
};

// The parts of templates/device.php the script reads.
const MARKUP = `
<main data-wc-part="boot"><p>Starting…</p></main>
<main data-wc-part="pair" hidden>
	<form data-wc-part="pair-form">
		<input data-wc-part="code">
		<p data-wc-part="error"></p>
		<div data-wc-part="keys"></div>
		<button type="button" data-wc-key="backspace">Delete</button>
		<button type="button" data-wc-key="clear">Clear</button>
		<button type="submit">Pair</button>
	</form>
</main>
<main data-wc-part="app" hidden><h1 data-wc-part="label"></h1><p data-wc-part="kind"></p></main>`;

const DEVICE = { id: 7, location_id: 1, kind: 'issuer', label: 'Entrance' };

/**
 * A fetch answering from a list of handlers, recording every call.
 *
 * @param {Array<Function>} answers One per call, given (url, init), returning {status, body, next}.
 */
function fakeFetch( answers ) {
	const calls = [];
	const fn = vi.fn( ( url, init ) => {
		calls.push( { url, init } );
		const answer = ( answers.shift() || ( () => ( { status: 200, body: {} } ) ) )( url, init );
		if ( answer instanceof Error ) {
			return Promise.reject( answer );
		}
		return Promise.resolve( {
			ok: answer.status >= 200 && answer.status < 300,
			status: answer.status,
			headers: {
				get: ( name ) => {
					if ( 'X-WaitCast-Device-Next' === name ) {
						return answer.next || null;
					}
					return 'X-WaitCast-Time' === name && undefined !== answer.time ? String( answer.time ) : null;
				},
			},
			json: () => ( undefined === answer.body ? Promise.reject( new Error( 'no body' ) ) : Promise.resolve( answer.body ) ),
		} );
	} );
	fn.calls = calls;
	return fn;
}

const part = ( name ) => document.querySelector( `[data-wc-part="${ name }"]` );
const flush = () => new Promise( ( resolve ) => setTimeout( resolve, 0 ) );

function device( fetch ) {
	return createDevice( { window, config: CONFIG, fetch } );
}

beforeEach( () => {
	document.body.innerHTML = MARKUP;
	localStorage.clear();
	window.history.replaceState( null, '', '/waitcast/device/' );
	delete window.SitePwa;
} );

afterEach( () => {
	vi.useRealTimers();
} );

describe( 'fitHeight (#432)', () => {
	afterEach( () => {
		document.documentElement.style.removeProperty( '--wc-height' );
	} );

	it( 'writes the visible height, and again when it changes', () => {
		let height = 854;
		const win = { document, innerHeight: 0, addEventListener: window.addEventListener.bind( window ) };
		Object.defineProperty( win, 'innerHeight', { get: () => height } );
		const write = fitHeight( win );
		const value = () => document.documentElement.style.getPropertyValue( '--wc-height' );
		expect( value() ).toBe( '854px' );

		height = 900;
		window.dispatchEvent( new window.Event( 'resize' ) );
		expect( value() ).toBe( '900px' );
		height = 600;
		window.dispatchEvent( new window.Event( 'orientationchange' ) );
		expect( value() ).toBe( '600px' );
		height = 960;
		document.dispatchEvent( new window.Event( 'fullscreenchange' ) );
		expect( value() ).toBe( '960px' );

		// A window that reports no height leaves the last one.
		height = 0;
		write();
		expect( value() ).toBe( '960px' );
	} );
} );

describe( 'normalizeCode', () => {
	it( 'keeps the alphabet, upper case, up to the length', () => {
		expect( normalizeCode( 'ab-cd 0o1i lmnpqr', ALPHABET, 8 ) ).toBe( 'ABCDMNPQ' );
		expect( normalizeCode( '', ALPHABET, 8 ) ).toBe( '' );
		expect( normalizeCode( null, ALPHABET, 8 ) ).toBe( '' );
	} );
} );

describe( 'keyboard', () => {
	it( 'draws rows of keys and reports the key pressed', () => {
		const box = document.createElement( 'div' );
		document.body.appendChild( box );
		const pressed = [];
		keyboard( box, rowsOf( 'ABCDE', 2 ), ( key ) => pressed.push( key ) );
		expect( box.querySelectorAll( '.wc-keyboard-row' ) ).toHaveLength( 3 );
		box.querySelector( '[data-wc-key="D"]' ).click();
		box.querySelector( '.wc-keyboard-row' ).click();
		expect( pressed ).toEqual( [ 'D' ] );
	} );
} );

describe( 'the device page', () => {
	it( 'shows the pairing screen when no token is kept', async () => {
		const fetch = fakeFetch( [] );
		await device( fetch ).boot();
		expect( part( 'pair' ).hidden ).toBe( false );
		expect( part( 'boot' ).hidden ).toBe( true );
		expect( fetch ).not.toHaveBeenCalled();
		expect( part( 'keys' ).querySelectorAll( '.wc-key' ) ).toHaveLength( ALPHABET.length );
	} );

	it( 'pairs from the on-screen keyboard and hands the device to its app', async () => {
		const heard = vi.fn();
		document.addEventListener( 'waitcast:device', ( event ) => heard( event.detail ), { once: true } );
		const fetch = fakeFetch( [
			() => ( { status: 201, body: { token: 'fake-token-1', device: DEVICE } } ),
			() => ( { status: 200, body: {} } ),
		] );
		await device( fetch ).boot();

		for ( const key of 'ABCDEFGX' ) {
			part( 'keys' ).querySelector( `[data-wc-key="${ key }"]` )?.click();
		}
		document.querySelector( '[data-wc-key="backspace"]' ).click();
		for ( const key of 'H' ) {
			part( 'keys' ).querySelector( `[data-wc-key="${ key }"]` ).click();
		}
		expect( part( 'code' ).value ).toBe( 'ABCDEFGH' );

		part( 'pair-form' ).dispatchEvent( new Event( 'submit', { cancelable: true } ) );
		await flush();

		const [ pairCall, healthCall ] = fetch.calls;
		expect( pairCall.url ).toBe( CONFIG.rest + 'devices/pair' );
		expect( JSON.parse( pairCall.init.body ) ).toEqual( { code: 'ABCDEFGH' } );
		expect( pairCall.init.headers[ 'X-WaitCast-Device' ] ).toBeUndefined();
		expect( pairCall.init.credentials ).toBe( 'omit' );
		expect( localStorage.getItem( TOKEN_KEY ) ).toBe( 'fake-token-1' );
		expect( part( 'app' ).hidden ).toBe( false );
		expect( part( 'label' ).textContent ).toBe( 'Entrance' );
		expect( part( 'kind' ).textContent ).toBe( 'Ticket issuer' );
		expect( document.documentElement.getAttribute( 'data-wc-kind' ) ).toBe( 'issuer' );
		expect( heard ).toHaveBeenCalledWith( DEVICE );
		expect( healthCall.url ).toBe( CONFIG.rest + 'devices/health' );
		expect( healthCall.init.headers[ 'X-WaitCast-Device' ] ).toBe( 'fake-token-1' );
		expect( JSON.parse( healthCall.init.body ) ).toEqual( { version: '0.1.0', fullscreen: false } );
	} );

	it( 'clears the code, and refuses a short one without calling the site', async () => {
		const fetch = fakeFetch( [] );
		await device( fetch ).boot();
		part( 'code' ).value = 'abc';
		part( 'code' ).dispatchEvent( new Event( 'input' ) );
		expect( part( 'code' ).value ).toBe( 'ABC' );
		part( 'pair-form' ).dispatchEvent( new Event( 'submit', { cancelable: true } ) );
		await flush();
		expect( part( 'error' ).textContent ).toBe( 'Type the whole code.' );
		document.querySelector( '[data-wc-key="clear"]' ).click();
		expect( part( 'code' ).value ).toBe( '' );
		expect( fetch ).not.toHaveBeenCalled();
	} );

	it( 'shows the site’s reason when a code is refused, and a plain one when it is unreachable', async () => {
		const fetch = fakeFetch( [
			() => ( { status: 400, body: { code: 'waitcast_pair_invalid', message: 'Not valid.' } } ),
			() => new Error( 'offline' ),
			() => ( { status: 502 } ),
		] );
		const page = device( fetch );
		await page.boot();
		expect( await page.pair( 'ABCDEFGH' ) ).toBe( false );
		expect( part( 'error' ).textContent ).toBe( 'Not valid.' );
		expect( await page.pair( 'ABCDEFGH' ) ).toBe( false );
		expect( part( 'error' ).textContent ).toBe( 'Failed.' );
		expect( await page.pair( 'ABCDEFGH' ) ).toBe( false );
		expect( part( 'error' ).textContent ).toBe( 'Failed.' );
		expect( localStorage.getItem( TOKEN_KEY ) ).toBeNull();
	} );

	it( 'claims a code from the address and takes it out of the address', async () => {
		window.history.replaceState( null, '', '/waitcast/device/?code=abcd-efgh&x=1' );
		const fetch = fakeFetch( [ () => ( { status: 201, body: { token: 'fake-token-2', device: DEVICE } } ) ] );
		await device( fetch ).boot();
		expect( window.location.search ).toBe( '?x=1' );
		expect( JSON.parse( fetch.calls[ 0 ].init.body ) ).toEqual( { code: 'ABCDEFGH' } );
		expect( localStorage.getItem( TOKEN_KEY ) ).toBe( 'fake-token-2' );

		window.history.replaceState( null, '', '/waitcast/device/?code=' );
		document.body.innerHTML = MARKUP;
		await device( fakeFetch( [] ) ).boot();
		expect( window.location.search ).toBe( '' );
		expect( part( 'error' ).textContent ).toBe( 'Type the whole code.' );
	} );

	it( 'asks who a kept token is, and switches to the next token offered', async () => {
		localStorage.setItem( TOKEN_KEY, 'fake-token-old' );
		const fetch = fakeFetch( [
			() => ( { status: 200, body: DEVICE, next: 'fake-token-new' } ),
			() => ( { status: 200, body: {} } ),
		] );
		await device( fetch ).boot();
		expect( fetch.calls[ 0 ].url ).toBe( CONFIG.rest + 'devices/me' );
		expect( fetch.calls[ 0 ].init.headers[ 'X-WaitCast-Device' ] ).toBe( 'fake-token-old' );
		expect( localStorage.getItem( TOKEN_KEY ) ).toBe( 'fake-token-new' );
		expect( fetch.calls[ 1 ].init.headers[ 'X-WaitCast-Device' ] ).toBe( 'fake-token-new' );
		expect( part( 'app' ).hidden ).toBe( false );
	} );

	it( 'sends the caller headers, never over its own, and hands the answer headers back', async () => {
		localStorage.setItem( TOKEN_KEY, 'fake-token-1' );
		const fetch = fakeFetch( [ () => ( { status: 304 } ) ] );
		const answer = await device( fetch ).request( 'panel', { headers: { 'If-None-Match': '"v1"', Accept: 'text/html' } } );
		expect( fetch.calls[ 0 ].init.headers[ 'If-None-Match' ] ).toBe( '"v1"' );
		expect( fetch.calls[ 0 ].init.headers.Accept ).toBe( 'application/json' );
		expect( fetch.calls[ 0 ].init.headers[ 'X-WaitCast-Device' ] ).toBe( 'fake-token-1' );
		expect( answer.status ).toBe( 304 );
		expect( answer.data ).toBeNull();
		expect( typeof answer.headers.get ).toBe( 'function' );
	} );

	it( 'joins a path\'s query to a REST address that already has one (#306)', async () => {
		localStorage.setItem( TOKEN_KEY, 'fake-token-1' );
		const plain = fakeFetch( [ () => ( { status: 200, body: [] } ) ] );
		await device( plain ).request( 'issuer/book/days?calendar=ffc%3A7' );
		expect( plain.calls[ 0 ].url ).toBe( 'https://example.test/wp-json/waitcast/v1/issuer/book/days?calendar=ffc%3A7' );
		const fetch = fakeFetch( [ () => ( { status: 200, body: [] } ) ] );
		const page = createDevice( { window, config: Object.assign( {}, CONFIG, { rest: 'https://example.test/?rest_route=/waitcast/v1/' } ), fetch } );
		await page.request( 'issuer/book/slots?calendar=ffc%3A7&day=2026-12-10' );
		expect( fetch.calls[ 0 ].url ).toBe( 'https://example.test/?rest_route=/waitcast/v1/issuer/book/slots&calendar=ffc%3A7&day=2026-12-10' );
	} );

	it( 'reports whether a panel has a voice, and nothing about it for an issuer (#30)', async () => {
		const panelDevice = Object.assign( {}, DEVICE, { kind: 'panel' } );
		const body = ( fetch ) => JSON.parse( fetch.calls[ 1 ].init.body );
		const boot = async ( found, site ) => {
			localStorage.setItem( TOKEN_KEY, 'fake-token-1' );
			window.SitePwa = site;
			const fetch = fakeFetch( [ () => ( { status: 200, body: found } ), () => ( { status: 200, body: {} } ) ] );
			await device( fetch ).boot();
			await flush();
			return fetch;
		};

		expect( body( await boot( panelDevice, { api: 1, voice: () => Promise.resolve( { ok: true, value: {} } ) } ) ).voice ).toBe( true );
		expect( body( await boot( panelDevice, { api: 1, voice: () => Promise.resolve( { ok: false, error: 'unsupported' } ) } ) ).voice ).toBe( false );
		expect( body( await boot( panelDevice, { api: 1, voice: () => Promise.reject( new Error( 'x' ) ) } ) ).voice ).toBe( false );
		expect( body( await boot( panelDevice, undefined ) ).voice ).toBe( false );
		expect( body( await boot( DEVICE, { api: 1, voice: vi.fn() } ) ) ).not.toHaveProperty( 'voice' );
	} );

	it( 'forgets a revoked token and returns to the pairing screen', async () => {
		localStorage.setItem( TOKEN_KEY, 'fake-token-revoked' );
		const fetch = fakeFetch( [ () => ( { status: 401, body: { code: 'waitcast_device_revoked' } } ) ] );
		await device( fetch ).boot();
		expect( localStorage.getItem( TOKEN_KEY ) ).toBeNull();
		expect( part( 'pair' ).hidden ).toBe( false );
		expect( part( 'error' ).textContent ).toBe( 'No longer paired.' );
	} );

	it( 'says the site is unreachable and asks again', async () => {
		vi.useFakeTimers();
		localStorage.setItem( TOKEN_KEY, 'fake-token-1' );
		const fetch = fakeFetch( [
			() => new Error( 'offline' ),
			() => ( { status: 500, body: {} } ),
			() => ( { status: 200, body: DEVICE } ),
		] );
		await device( fetch ).boot();
		expect( part( 'boot' ).textContent ).toBe( 'Failed.' );
		expect( fetch ).toHaveBeenCalledTimes( 1 );
		await vi.advanceTimersByTimeAsync( 10000 );
		expect( fetch ).toHaveBeenCalledTimes( 2 );
		await vi.advanceTimersByTimeAsync( 10000 );
		expect( part( 'app' ).hidden ).toBe( false );
	} );

	it( 'says why when the site is not on HTTPS, keeps its token and asks again (#219)', async () => {
		vi.useFakeTimers();
		localStorage.setItem( TOKEN_KEY, 'fake-token-1' );
		const fetch = fakeFetch( [
			() => ( { status: 426, body: { code: 'waitcast_device_insecure', message: 'Turn HTTPS on.' } } ),
			() => ( { status: 200, body: DEVICE } ),
		] );
		await device( fetch ).boot();
		expect( part( 'boot' ).textContent ).toBe( 'Turn HTTPS on.' );
		expect( localStorage.getItem( TOKEN_KEY ) ).toBe( 'fake-token-1' );
		await vi.advanceTimersByTimeAsync( 10000 );
		expect( part( 'app' ).hidden ).toBe( false );
	} );

	it( 'reports its health every few minutes until it is revoked', async () => {
		vi.useFakeTimers();
		localStorage.setItem( TOKEN_KEY, 'fake-token-1' );
		const fetch = fakeFetch( [
			() => ( { status: 200, body: DEVICE } ),
			() => ( { status: 200, body: {} } ),
			() => ( { status: 200, body: {} } ),
			() => ( { status: 401, body: {} } ),
		] );
		const page = device( fetch );
		await page.boot();
		expect( page.device() ).toEqual( DEVICE );
		await vi.advanceTimersByTimeAsync( HEALTH_EVERY );
		expect( fetch ).toHaveBeenCalledTimes( 3 );
		await vi.advanceTimersByTimeAsync( HEALTH_EVERY );
		expect( fetch ).toHaveBeenCalledTimes( 4 );
		expect( page.device() ).toBeNull();
		await vi.advanceTimersByTimeAsync( HEALTH_EVERY * 2 );
		expect( fetch ).toHaveBeenCalledTimes( 4 );
	} );

	it( 'adds what each reporter says to the health, and leaves out one that fails', async () => {
		localStorage.setItem( TOKEN_KEY, 'fake-token-1' );
		const fetch = fakeFetch( [ () => ( { status: 200, body: {} } ) ] );
		const page = device( fetch );
		const reporter = () => ( { cache_bytes: 300, pending_items: 2 } );
		page.report( reporter );
		page.report( reporter );
		page.report( () => {
			throw new Error( 'broken' );
		} );
		page.report( () => null );
		page.report( 'not a function' );
		await page.health();
		expect( JSON.parse( fetch.calls[ 0 ].init.body ) ).toEqual( { version: '0.1.0', fullscreen: false, cache_bytes: 300, pending_items: 2 } );
	} );

	it( 'tells each reporter which report the site took, and only that one (#649)', async () => {
		localStorage.setItem( TOKEN_KEY, 'fake-token-1' );
		const fetch = fakeFetch( [
			() => ( { status: 500, body: {} } ),
			() => new Error( 'offline' ),
			() => ( { status: 200, body: {} } ),
		] );
		const page = device( fetch );
		const taken = [];
		page.report( () => ( { plays: [ 1 ] } ), ( body ) => taken.push( body ) );
		page.report( () => ( {} ), () => {
			throw new Error( 'broken' );
		} );
		page.report( () => ( {} ), 'not a function' );
		await page.health();
		await page.health();
		expect( taken ).toHaveLength( 0 );
		await page.health();
		expect( taken ).toHaveLength( 1 );
		expect( taken[ 0 ] ).toEqual( JSON.parse( fetch.calls[ 2 ].init.body ) );
	} );

	it( 'reads the health without sending it, and says who it is without the token (#292)', async () => {
		localStorage.setItem( TOKEN_KEY, 'fake-token-1' );
		const fetch = fakeFetch( [ () => ( { status: 200, body: {} } ) ] );
		const page = device( fetch );
		page.report( () => ( { pending_items: 4 } ) );
		const body = await page.snapshot();
		expect( fetch.calls ).toHaveLength( 0 );
		expect( body ).toMatchObject( { version: '0.1.0', fullscreen: false, pending_items: 4 } );
		await page.health();
		expect( JSON.parse( fetch.calls[ 0 ].init.body ) ).toEqual( body );

		const about = page.about();
		expect( Object.keys( about ) ).toEqual( [ 'label', 'version', 'revision' ] );
		expect( about.version ).toBe( '0.1.0' );
		expect( JSON.stringify( about ) ).not.toContain( 'fake-token-1' );
	} );

	it( 'follows the site’s clock from the answer with the shortest round trip, and reports how far off it is (#266)', async () => {
		vi.useFakeTimers();
		const start = Date.UTC( 2026, 11, 8, 12, 0, 0 );
		vi.setSystemTime( start );
		localStorage.setItem( TOKEN_KEY, 'fake-token-1' );
		expect( TIME_HEADER ).toBe( 'X-WaitCast-Time' );
		let slow = null;
		const fetch = vi.fn( () => {
			const answer = ( headers ) => ( { ok: true, status: 200, headers: { get: ( name ) => headers[ name ] || null }, json: () => Promise.resolve( {} ) } );
			if ( 1 === fetch.mock.calls.length ) {
				// The site's clock is 5 minutes ahead, read on a quick answer.
				return Promise.resolve( answer( { 'X-WaitCast-Time': String( Date.now() + 300000 ) } ) );
			}
			if ( 2 === fetch.mock.calls.length ) {
				// A slow answer that says otherwise loses to the quick one.
				return new Promise( ( resolve ) => {
					slow = () => resolve( answer( { 'X-WaitCast-Time': String( Date.now() + 900000 ) } ) );
				} );
			}
			return Promise.resolve( answer( {} ) );
		} );
		const page = device( fetch );
		expect( page.now() ).toBe( start );

		await page.request( 'panel' );
		expect( page.now() ).toBe( start + 300000 );
		expect( localStorage.getItem( OFFSET_KEY ) ).toBe( '300000' );

		const pending = page.request( 'panel' );
		await vi.advanceTimersByTimeAsync( 4000 );
		slow();
		await pending;
		expect( page.now() - Date.now() ).toBe( 300000 );

		// An answer without the header leaves the offset as it was.
		await page.request( 'panel' );
		expect( page.now() - Date.now() ).toBe( 300000 );

		await page.health();
		expect( JSON.parse( fetch.mock.calls[ 3 ][ 1 ].body ).clock_offset ).toBe( 300 );
	} );

	describe( 'a newer device page (#278)', () => {
		const answering = ( revision ) => vi.fn( () => Promise.resolve( {
			ok: true,
			status: 200,
			headers: { get: ( name ) => ( REVISION_HEADER === name ? revision : null ) },
			json: () => Promise.resolve( {} ),
		} ) );
		const page = ( fetch, reload ) => createDevice( { window, config: Object.assign( {}, CONFIG, { revision: '1.3.1.100' } ), fetch, reload } );

		beforeEach( () => {
			localStorage.setItem( TOKEN_KEY, 'fake-token-1' );
		} );

		it( 'is outdated only when an answer names another revision', async () => {
			expect( REVISION_HEADER ).toBe( 'X-WaitCast-Revision' );
			const same = page( answering( '1.3.1.100' ), vi.fn() );
			await same.request( 'panel' );
			expect( same.outdated() ).toBe( false );
			expect( same.update() ).toBe( false );

			const none = page( answering( null ), vi.fn() );
			await none.request( 'panel' );
			expect( none.outdated() ).toBe( false );

			const reload = vi.fn();
			const newer = page( answering( '1.3.2.200' ), reload );
			await newer.request( 'panel' );
			expect( newer.outdated() ).toBe( true );
			expect( newer.update() ).toBe( true );
			expect( reload ).toHaveBeenCalledTimes( 1 );
			expect( JSON.parse( localStorage.getItem( RELOAD_KEY ) ).revision ).toBe( '1.3.2.200' );
		} );

		it( 'reloads once per revision within four hours, so a cached old page cannot loop', async () => {
			vi.useFakeTimers();
			vi.setSystemTime( Date.UTC( 2026, 11, 9, 12, 0, 0 ) );
			expect( RELOAD_GUARD ).toBe( 4 * 60 * 60 * 1000 );
			const reload = vi.fn();
			const first = page( answering( '1.3.2.200' ), reload );
			await first.request( 'panel' );
			expect( first.update() ).toBe( true );

			// The reload brought the old page back (a page cache): it waits.
			const again = page( answering( '1.3.2.200' ), reload );
			await again.request( 'panel' );
			expect( again.update() ).toBe( false );
			// Another revision is another update.
			const other = page( answering( '1.3.3.300' ), reload );
			await other.request( 'panel' );
			expect( other.update() ).toBe( true );

			vi.setSystemTime( Date.now() + RELOAD_GUARD );
			await again.request( 'panel' );
			expect( again.update() ).toBe( true );
			expect( reload ).toHaveBeenCalledTimes( 3 );
		} );

		it( 'reloads a page that plays sound only where its last load played it without a tap', async () => {
			const reload = vi.fn();
			const panel = page( answering( '1.3.2.200' ), reload );
			await panel.request( 'panel' );
			expect( SOUND_KEY ).toBe( 'waitcast-sound' );
			expect( panel.update( { sound: true } ) ).toBe( false );
			panel.sound( 'tap' );
			expect( panel.update( { sound: true } ) ).toBe( false );
			panel.sound( 'loud' );
			expect( localStorage.getItem( SOUND_KEY ) ).toBe( 'tap' );
			panel.sound( 'free' );
			expect( panel.update( { sound: true } ) ).toBe( true );
			expect( reload ).toHaveBeenCalledTimes( 1 );
		} );

		it( 'stays as it is where the browser keeps nothing', async () => {
			const reload = vi.fn();
			const panel = page( answering( '1.3.2.200' ), reload );
			await panel.request( 'panel' );
			const set = vi.spyOn( Storage.prototype, 'setItem' ).mockImplementation( () => {
				throw new Error( 'refused' );
			} );
			const get = vi.spyOn( Storage.prototype, 'getItem' ).mockImplementation( () => {
				throw new Error( 'refused' );
			} );
			panel.sound( 'free' );
			expect( panel.update( { sound: true } ) ).toBe( false );
			expect( panel.update() ).toBe( false );
			set.mockRestore();
			get.mockRestore();
			expect( reload ).not.toHaveBeenCalled();
		} );

		it( 'reads a broken record of the last reload as none', async () => {
			localStorage.setItem( RELOAD_KEY, '{broken' );
			const reload = vi.fn();
			const panel = page( answering( '1.3.2.200' ), reload );
			await panel.request( 'panel' );
			expect( panel.update() ).toBe( true );
		} );

		it( 'reports why it has not reloaded while outdated, the app\'s reasons with its own (#416)', async () => {
			vi.useFakeTimers();
			vi.setSystemTime( Date.UTC( 2026, 11, 13, 12, 0, 0 ) );
			const reload = vi.fn();
			const current = page( answering( '1.3.1.100' ), reload );
			await current.request( 'panel' );
			expect( current.update( { waiting: [ 'stage' ] } ) ).toBe( false );
			expect( ( await current.snapshot() ).update_hold ).toBeUndefined();

			const panel = page( answering( '1.3.2.200' ), reload );
			await panel.request( 'panel' );
			expect( ( await panel.snapshot() ).update_hold ).toBeUndefined();
			// The app waits, and the sound guard is named beside it.
			expect( panel.update( { sound: true, waiting: [ 'waiting' ] } ) ).toBe( false );
			expect( ( await panel.snapshot() ).update_hold ).toEqual( [ 'waiting', 'sound' ] );
			panel.sound( 'free' );
			expect( panel.update( { sound: true, waiting: [ 'stage' ] } ) ).toBe( false );
			expect( ( await panel.snapshot() ).update_hold ).toEqual( [ 'stage' ] );
			expect( reload ).not.toHaveBeenCalled();
			expect( panel.update( { sound: true, waiting: [] } ) ).toBe( true );

			// Back on the old page within the guard: repeat.
			const again = page( answering( '1.3.2.200' ), reload );
			await again.request( 'panel' );
			expect( again.update( { sound: true, waiting: [] } ) ).toBe( false );
			expect( ( await again.snapshot() ).update_hold ).toEqual( [ 'repeat' ] );
			expect( reload ).toHaveBeenCalledTimes( 1 );
		} );

		it( 'reports storage alone where the browser keeps nothing (#416)', async () => {
			const reload = vi.fn();
			const panel = page( answering( '1.3.2.200' ), reload );
			await panel.request( 'panel' );
			const set = vi.spyOn( Storage.prototype, 'setItem' ).mockImplementation( () => {
				throw new Error( 'refused' );
			} );
			expect( panel.update( { sound: true, waiting: [ 'waiting' ] } ) ).toBe( false );
			set.mockRestore();
			expect( ( await panel.snapshot() ).update_hold ).toEqual( [ 'waiting', 'storage' ] );
			expect( reload ).not.toHaveBeenCalled();
		} );
	} );

	it( 'keeps the offset for a restart without a connection, and ignores one it cannot read (#266)', async () => {
		vi.useFakeTimers();
		vi.setSystemTime( Date.UTC( 2026, 11, 8, 12, 0, 0 ) );
		localStorage.setItem( OFFSET_KEY, '-120000' );
		expect( device( fakeFetch( [] ) ).now() - Date.now() ).toBe( -120000 );

		localStorage.setItem( OFFSET_KEY, 'soon' );
		const page = device( fakeFetch( [] ) );
		expect( page.now() ).toBe( Date.now() );
		localStorage.setItem( TOKEN_KEY, 'fake-token-1' );
		const fetch = fakeFetch( [ () => ( { status: 200, body: {}, time: Date.now() + 1000 * 60 * 60 * 24 } ) ] );
		const later = device( fetch );
		await later.request( 'panel' );
		expect( later.now() - Date.now() ).toBe( 1000 * 60 * 60 * 24 );
		// A round trip longer than the limit says nothing about the clock.
		const late = vi.fn( () => new Promise( ( resolve ) => setTimeout( () => resolve( { ok: true, status: 200, headers: { get: () => String( Date.now() ) }, json: () => Promise.resolve( {} ) } ), 11000 ) ) );
		const slow = device( late );
		const asked = slow.request( 'panel' );
		await vi.advanceTimersByTimeAsync( 11000 );
		await asked;
		expect( slow.now() - Date.now() ).toBe( 1000 * 60 * 60 * 24 );
	} );

	it( 'keeps the screen on and asks Site PWA for fullscreen on the first tap', async () => {
		window.SitePwa = { api: 1, keepAwake: vi.fn(), kiosk: vi.fn() };
		localStorage.setItem( TOKEN_KEY, 'fake-token-1' );
		await device( fakeFetch( [ () => ( { status: 200, body: DEVICE } ) ] ) ).boot();
		expect( window.SitePwa.keepAwake ).toHaveBeenCalledWith( 'waitcast-device', true );
		expect( window.SitePwa.kiosk ).not.toHaveBeenCalled();
		document.dispatchEvent( new Event( 'pointerdown' ) );
		document.dispatchEvent( new Event( 'pointerdown' ) );
		expect( window.SitePwa.kiosk ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'ignores a Site PWA too old to speak the contract', async () => {
		window.SitePwa = { api: 0, keepAwake: vi.fn() };
		localStorage.setItem( TOKEN_KEY, 'fake-token-1' );
		await device( fakeFetch( [ () => ( { status: 200, body: DEVICE } ) ] ) ).boot();
		expect( window.SitePwa.keepAwake ).not.toHaveBeenCalled();
	} );

	it( 'works when the browser keeps nothing', async () => {
		const spy = vi.spyOn( Storage.prototype, 'getItem' ).mockImplementation( () => {
			throw new Error( 'denied' );
		} );
		const set = vi.spyOn( Storage.prototype, 'setItem' ).mockImplementation( () => {
			throw new Error( 'denied' );
		} );
		const page = device( fakeFetch( [ () => ( { status: 201, body: { token: 'fake-token-3', device: DEVICE } } ) ] ) );
		await page.boot();
		expect( part( 'pair' ).hidden ).toBe( false );
		expect( await page.pair( 'ABCDEFGH' ) ).toBe( true );
		expect( page.token() ).toBe( '' );
		spy.mockRestore();
		set.mockRestore();
	} );
} );

describe( 'a request that gets no answer', () => {
	beforeEach( () => {
		vi.useFakeTimers( { toFake: [ 'setTimeout', 'clearTimeout' ] } );
	} );

	afterEach( () => {
		vi.useRealTimers();
	} );

	it( 'gives up after 25 seconds, before the issuer says it has no connection', () => {
		// 25 s was chosen to outlast a slow connection and still fail before
		// the issuer's 30 s without an answer (#403).
		const { OFFLINE_AFTER } = require( '../../assets/js/issuer.js' );
		expect( REQUEST_TIMEOUT ).toBe( 25 * 1000 );
		expect( REQUEST_TIMEOUT ).toBeLessThan( OFFLINE_AFTER );
	} );

	it( 'fails after REQUEST_TIMEOUT and aborts the fetch', async () => {
		let signal;
		const fetch = vi.fn( ( url, init ) => {
			signal = init.signal;
			return new Promise( () => {} );
		} );
		const failed = vi.fn();
		device( fetch ).request( 'issuer' ).catch( failed );

		await vi.advanceTimersByTimeAsync( REQUEST_TIMEOUT - 1 );
		expect( failed ).not.toHaveBeenCalled();
		expect( signal.aborted ).toBe( false );
		await vi.advanceTimersByTimeAsync( 1 );
		expect( failed.mock.calls[ 0 ][ 0 ].message ).toBe( 'timeout' );
		expect( signal.aborted ).toBe( true );
	} );

	it( 'takes its own limit, and fails without AbortController too', async () => {
		const abort = window.AbortController;
		window.AbortController = undefined;
		try {
			const fetch = vi.fn( () => new Promise( () => {} ) );
			const failed = vi.fn();
			device( fetch ).request( 'issuer', { timeout: 1000 } ).catch( failed );
			expect( fetch.mock.calls[ 0 ][ 1 ].signal ).toBeUndefined();
			await vi.advanceTimersByTimeAsync( 1000 );
			expect( failed ).toHaveBeenCalled();
		} finally {
			window.AbortController = abort;
		}
	} );

	it( 'expires an answer whose body never ends', async () => {
		const fetch = vi.fn( () => Promise.resolve( { ok: true, status: 200, headers: { get: () => null }, json: () => new Promise( () => {} ) } ) );
		const failed = vi.fn();
		device( fetch ).request( 'issuer' ).catch( failed );
		await vi.advanceTimersByTimeAsync( REQUEST_TIMEOUT );
		expect( failed ).toHaveBeenCalled();
	} );

	it( 'leaves no timer behind an answer or a failure', async () => {
		const answered = vi.fn( () => Promise.resolve( { ok: true, status: 200, headers: { get: () => null }, json: () => Promise.resolve( {} ) } ) );
		await expect( device( answered ).request( 'issuer' ) ).resolves.toMatchObject( { ok: true } );
		const dropped = vi.fn( () => Promise.reject( new TypeError( 'Failed to fetch' ) ) );
		await expect( device( dropped ).request( 'issuer' ) ).rejects.toThrow( 'Failed to fetch' );
		expect( vi.getTimerCount() ).toBe( 0 );
	} );
} );

describe( 'lastHour (#688)', () => {
	it( 'is one hour, the window every health counter shares', () => {
		expect( LAST_HOUR ).toBe( 60 * 60 * 1000 );
	} );

	it( 'always sends its count, and the seconds since the last only while there is one', () => {
		let now = 1_000_000;
		const counter = lastHour( 'failures', 'failure_ago', () => now );
		expect( counter.fields() ).toEqual( { failures: 0 }, 'A quiet hour sends 0, so the server clears its count.' );
		expect( counter.size() ).toBe( 0 );

		counter.add();
		now += 2_000;
		counter.add();
		now += 5_400;
		expect( counter.fields() ).toEqual( { failures: 2, failure_ago: 5 } );
		expect( counter.size() ).toBe( 2 );
	} );

	it( 'forgets a failure an hour old', () => {
		let now = 0;
		const counter = lastHour( 'site_errors', 'site_error_ago', () => now );
		counter.add();
		now = LAST_HOUR - 1;
		counter.add();
		expect( counter.size() ).toBe( 2 );

		now = LAST_HOUR;
		expect( counter.size() ).toBe( 1, 'The first is exactly an hour old.' );
		expect( counter.fields() ).toEqual( { site_errors: 1, site_error_ago: 0 } );

		now = 2 * LAST_HOUR;
		expect( counter.fields() ).toEqual( { site_errors: 0 } );
	} );

	it( 'reads the elapsed time from Date.now() by default', () => {
		vi.useFakeTimers();
		try {
			vi.setSystemTime( 10_000 );
			const counter = lastHour( 'voice_failures', 'voice_failure_ago' );
			counter.add();
			vi.setSystemTime( 13_000 );
			expect( counter.fields() ).toEqual( { voice_failures: 1, voice_failure_ago: 3 } );
		} finally {
			vi.useRealTimers();
		}
	} );
} );

describe( 'installButton (#792)', () => {
	function setup( { install, media = [] } = {} ) {
		document.body.innerHTML = '<button type="button" data-wc-part="install" hidden>Install the app</button>';
		const button = document.querySelector( 'button' );
		const win = {
			navigator: install ? { install } : {},
			matchMedia: ( query ) => ( { matches: media.includes( query ) } ),
		};
		return { button, win };
	}

	const settle = async () => {
		await Promise.resolve();
		await Promise.resolve();
	};

	it( 'stays hidden where the browser has no navigator.install', () => {
		const { button, win } = setup();
		expect( installButton( button, win ) ).toBe( false );
		expect( button.hidden ).toBe( true );
	} );

	it.each( [ '(display-mode: standalone)', '(display-mode: fullscreen)' ] )( 'stays hidden when the page already runs installed (%s)', ( query ) => {
		const install = vi.fn();
		const { button, win } = setup( { install, media: [ query ] } );
		expect( installButton( button, win ) ).toBe( false );
		expect( button.hidden ).toBe( true );
	} );

	it( 'shows the button, installs the page\'s own app on a click and goes away', async () => {
		const install = vi.fn( () => Promise.resolve( {} ) );
		const { button, win } = setup( { install } );
		expect( installButton( button, win ) ).toBe( true );
		expect( button.hidden ).toBe( false );

		button.click();
		expect( install ).toHaveBeenCalledWith();
		await settle();
		expect( button.hidden ).toBe( true );
	} );

	it( 'keeps the button after a cancel', async () => {
		const install = vi.fn( () => Promise.reject( new DOMException( 'cancelled', 'AbortError' ) ) );
		const { button, win } = setup( { install } );
		installButton( button, win );
		button.click();
		await settle();
		expect( button.hidden ).toBe( false );
	} );

	it( 'goes away on any other refusal', async () => {
		const install = vi.fn( () => Promise.reject( new DOMException( 'bad manifest', 'DataError' ) ) );
		const { button, win } = setup( { install } );
		installButton( button, win );
		button.click();
		await settle();
		expect( button.hidden ).toBe( true );
	} );

	it( 'does nothing without the button', () => {
		expect( installButton( null, { navigator: { install: vi.fn() } } ) ).toBe( false );
	} );
} );

describe( 'the device page at its edges (#802)', () => {
	const answer = ( headers, body, status = 200 ) => ( { ok: status >= 200 && status < 300, status, headers: { get: ( name ) => ( name in headers ? headers[ name ] : null ) }, json: () => Promise.resolve( body || {} ) } );

	it( 'keeps the names a paired device stores, and reports every five minutes', () => {
		expect( TOKEN_KEY ).toBe( 'waitcast-device-token', 'A stored key: renaming it unpairs every device.' );
		expect( RELOAD_KEY ).toBe( 'waitcast-reload' );
		expect( OFFSET_KEY ).toBe( 'waitcast-clock-offset' );
		expect( HEALTH_EVERY ).toBe( 5 * 60 * 1000 );
	} );

	it( 'clears what the keyboard\'s container held, and splits the alphabet into whole rows only', () => {
		const box = document.createElement( 'div' );
		box.textContent = 'old';
		keyboard( box, [ [ 'A' ] ], () => {} );
		expect( box.textContent ).toBe( 'A' );
		expect( rowsOf( 'ABCDEFGH', 8 ) ).toEqual( [ [ 'A', 'B', 'C', 'D', 'E', 'F', 'G', 'H' ] ] );
		expect( rowsOf( 'ABCDEFGHJ', 8 ) ).toHaveLength( 2 );
	} );

	it( 'takes the clock from the middle of the round trip, at the limit too, and never from a clock that went back', async () => {
		vi.useFakeTimers();
		vi.setSystemTime( 1_000_000 );
		localStorage.setItem( TOKEN_KEY, 'fake-token-1' );
		let wait = 0;
		let site = 0;
		const fetch = vi.fn( () => new Promise( ( resolve ) => {
			setTimeout( () => resolve( answer( { 'X-WaitCast-Time': String( site ) } ) ), wait );
		} ) );
		const page = device( fetch );
		const ask = async ( trip, at ) => {
			wait = trip;
			site = at;
			const pending = page.request( 'panel' );
			await vi.advanceTimersByTimeAsync( trip );
			await pending;
		};
		await ask( 2000, 1_000_000 + 1000 + 60_000 );
		expect( localStorage.getItem( OFFSET_KEY ) ).toBe( '60000', 'Read at half the 2-second trip.' );

		const quick = createDevice( { window, config: CONFIG, fetch } );
		wait = 10_000;
		site = Date.now() + 5000 + 30_000;
		const limit = quick.request( 'panel' );
		await vi.advanceTimersByTimeAsync( 10_000 );
		await limit;
		expect( localStorage.getItem( OFFSET_KEY ) ).toBe( '30000', 'A trip of exactly 10 seconds still counts.' );

		const back = createDevice( { window, config: CONFIG, fetch: vi.fn( () => {
			vi.setSystemTime( Date.now() - 5000 );
			return Promise.resolve( answer( { 'X-WaitCast-Time': String( Date.now() + 999_000 ) } ) );
		} ) } );
		localStorage.removeItem( OFFSET_KEY );
		await back.request( 'panel' );
		expect( localStorage.getItem( OFFSET_KEY ) ).toBeNull();
	} );

	it( 'keeps the quickest of the last five answers, the first of a tie, and drops the sixth back', async () => {
		vi.useFakeTimers();
		vi.setSystemTime( 1_000_000 );
		localStorage.setItem( TOKEN_KEY, 'fake-token-1' );
		let wait = 0;
		let ahead = 0;
		const fetch = vi.fn( () => new Promise( ( resolve ) => {
			const at = Date.now();
			setTimeout( () => resolve( answer( { 'X-WaitCast-Time': String( at + wait / 2 + ahead ) } ) ), wait );
		} ) );
		const page = device( fetch );
		const ask = async ( trip, offset ) => {
			wait = trip;
			ahead = offset;
			const pending = page.request( 'panel' );
			await vi.advanceTimersByTimeAsync( trip );
			await pending;
			return Number( localStorage.getItem( OFFSET_KEY ) );
		};
		expect( await ask( 100, 1000 ) ).toBe( 1000 );
		expect( await ask( 100, 2000 ) ).toBe( 1000, 'A tie keeps the first.' );
		expect( await ask( 400, 3000 ) ).toBe( 1000 );
		expect( await ask( 400, 4000 ) ).toBe( 1000 );
		expect( await ask( 400, 5000 ) ).toBe( 1000 );
		expect( await ask( 400, 6000 ) ).toBe( 2000, 'The sixth answer pushes the first out.' );
		expect( await ask( 50, 7000 ) ).toBe( 7000, 'A quicker answer wins wherever it lands.' );
	} );

	it( 'reports no clock offset when the browser refuses to read it', async () => {
		const get = vi.spyOn( Storage.prototype, 'getItem' ).mockImplementation( ( key ) => {
			if ( OFFSET_KEY === key ) {
				throw new Error( 'denied' );
			}
			return 'fake-token-1';
		} );
		const fetch = fakeFetch( [] );
		await device( fetch ).health();
		expect( 'clock_offset' in JSON.parse( fetch.calls[ 0 ].init.body ) ).toBe( false );
		get.mockRestore();
	} );

	it( 'asks with GET, uncached and with no body by default, and POSTs JSON when it has a body', async () => {
		const fetch = fakeFetch( [] );
		const page = device( fetch );
		await page.request( 'devices/me' );
		const get = fetch.calls[ 0 ].init;
		expect( get.method ).toBe( 'GET' );
		expect( get.cache ).toBe( 'no-store' );
		expect( get.body ).toBeUndefined();
		expect( 'Content-Type' in get.headers ).toBe( false );
		await page.health();
		const post = fetch.calls[ 1 ].init;
		expect( post.method ).toBe( 'POST' );
		expect( post.headers[ 'Content-Type' ] ).toBe( 'application/json' );
	} );

	it( 'draws on a page without its boot, error or code parts', async () => {
		[ 'boot', 'error', 'code' ].forEach( ( name ) => part( name ).remove() );
		const page = device( fakeFetch( [] ) );
		await expect( page.boot() ).resolves.toBeUndefined();
		expect( part( 'pair' ).hidden ).toBe( false );
		await expect( page.pair( 'AB' ) ).resolves.toBe( false );
	} );

	it( 'clears the code and any message when it shows the pairing screen, and leaves the error empty without a string', async () => {
		part( 'code' ).value = 'ABC';
		part( 'error' ).textContent = 'old';
		const page = createDevice( { window, config: Object.assign( {}, CONFIG, { strings: {} } ), fetch: fakeFetch( [] ) } );
		await page.boot();
		expect( part( 'code' ).value ).toBe( '' );
		expect( part( 'error' ).textContent ).toBe( '' );
		await page.pair( 'AB' );
		expect( part( 'error' ).textContent ).toBe( '', 'No "short" string: nothing, not a placeholder.' );
	} );

	it( 'says it is pairing while it asks, and refuses a token in a refusal', async () => {
		let release;
		const fetch = vi.fn( () => new Promise( ( resolve ) => {
			release = resolve;
		} ) );
		const page = device( fetch );
		const pending = page.pair( 'ABCDEFGH' );
		expect( part( 'error' ).textContent ).toBe( 'Pairing…' );
		expect( fetch.mock.calls[ 0 ][ 1 ].method ).toBe( 'POST' );
		release( answer( {}, { token: 'fake-token-9', message: 'Expired.' }, 410 ) );
		expect( await pending ).toBe( false );
		expect( part( 'error' ).textContent ).toBe( 'Expired.' );
		expect( localStorage.getItem( TOKEN_KEY ) ).toBeNull();
	} );

	it( 'binds the keyboard once however often it boots, prevents the form\'s own submit, and clears a message on a key', async () => {
		const page = device( fakeFetch( [] ) );
		await page.boot();
		await page.boot();
		part( 'error' ).textContent = 'Type the whole code.';
		part( 'keys' ).querySelector( '[data-wc-key="A"]' ).click();
		expect( part( 'code' ).value ).toBe( 'A', 'One listener: one character.' );
		expect( part( 'error' ).textContent ).toBe( '' );
		const submit = new Event( 'submit', { cancelable: true } );
		part( 'pair-form' ).dispatchEvent( submit );
		expect( submit.defaultPrevented ).toBe( true );
	} );

	it( 'skips the keyboard on a page without one of its parts', async () => {
		[ 'keys', 'pair-form', 'code' ].forEach( ( name ) => {
			document.body.innerHTML = MARKUP;
			part( name ).remove();
			expect( () => device( fakeFetch( [] ) ).boot() ).not.toThrow();
			const keys = part( 'keys' );
			expect( keys ? keys.children.length : 0 ).toBe( 0, name );
		} );
	} );

	it( 'shows the pairing screen when it claims a code from the address, and leaves no query behind it', async () => {
		window.history.replaceState( null, '', '/waitcast/device/?code=AB' );
		let release;
		const page = device( vi.fn( () => new Promise( ( resolve ) => {
			release = resolve;
		} ) ) );
		page.boot();
		expect( part( 'pair' ).hidden ).toBe( false );
		expect( window.location.href.endsWith( '/waitcast/device/' ) ).toBe( true );
		expect( release ).toBeUndefined();
	} );

	it( 'retries a boot only for a reason it can say: the site\'s 426 message, else the plain one, never on 401', async () => {
		vi.useFakeTimers();
		localStorage.setItem( TOKEN_KEY, 'fake-token-1' );
		const say = () => part( 'boot' ).querySelector( 'p' ).textContent;
		await device( vi.fn( () => Promise.resolve( answer( {}, { message: 'Use HTTPS.' }, 426 ) ) ) ).boot();
		expect( say() ).toBe( 'Use HTTPS.' );
		await device( vi.fn( () => Promise.resolve( answer( {}, { message: 'Broken.' }, 500 ) ) ) ).boot();
		expect( say() ).toBe( 'Failed.', 'Only a 426 carries a reason worth showing.' );
		await device( vi.fn( () => Promise.resolve( { ok: false, status: 426, headers: { get: () => null }, json: () => Promise.reject( new Error( 'none' ) ) } ) ) ).boot();
		expect( say() ).toBe( 'Failed.' );
		const timers = vi.getTimerCount();
		localStorage.setItem( TOKEN_KEY, 'fake-token-1' );
		await device( vi.fn( () => Promise.resolve( answer( {}, {}, 401 ) ) ) ).boot();
		expect( vi.getTimerCount() ).toBe( timers, 'A revoked token is not retried.' );
		part( 'boot' ).remove();
		localStorage.setItem( TOKEN_KEY, 'fake-token-1' );
		await expect( device( vi.fn( () => Promise.reject( new Error( 'x' ) ) ) ).boot() ).resolves.toBeUndefined();
	} );

	it( 'says who it is with empty values where it knows none', () => {
		const page = createDevice( { window, config: { rest: CONFIG.rest, alphabet: ALPHABET, length: '8' }, fetch: fakeFetch( [] ) } );
		expect( page.about() ).toEqual( { label: '', version: '', revision: '' } );
	} );

	it( 'draws a device without a label or a known kind as empty, and without the label or kind parts', async () => {
		localStorage.setItem( TOKEN_KEY, 'fake-token-1' );
		await device( fakeFetch( [ () => ( { status: 200, body: { id: 1, kind: 'robot' } } ) ] ) ).boot();
		expect( part( 'label' ).textContent ).toBe( '' );
		expect( part( 'kind' ).textContent ).toBe( 'robot' );
		document.body.innerHTML = MARKUP;
		await device( fakeFetch( [ () => ( { status: 200, body: { id: 1 } } ) ] ) ).boot();
		expect( part( 'kind' ).textContent ).toBe( '' );
		expect( document.documentElement.getAttribute( 'data-wc-kind' ) ).toBe( '' );
		document.body.innerHTML = MARKUP;
		part( 'label' ).remove();
		part( 'kind' ).remove();
		await expect( device( fakeFetch( [ () => ( { status: 200, body: DEVICE } ) ] ) ).boot() ).resolves.toBeUndefined();
		expect( part( 'app' ).hidden ).toBe( false );
	} );

	it( 'asks Site PWA for a kiosk in any orientation', async () => {
		window.SitePwa = { api: 1, kiosk: vi.fn() };
		localStorage.setItem( TOKEN_KEY, 'fake-token-1' );
		await device( fakeFetch( [ () => ( { status: 200, body: DEVICE } ) ] ) ).boot();
		document.dispatchEvent( new Event( 'pointerdown' ) );
		expect( window.SitePwa.kiosk ).toHaveBeenCalledWith( { orientation: 'any' } );
	} );

	it( 'reports a voice only from a Site PWA that speaks the contract and offers one', async () => {
		localStorage.setItem( TOKEN_KEY, 'fake-token-1' );
		const voice = vi.fn( () => Promise.resolve( { ok: true } ) );
		window.SitePwa = { api: 0, voice };
		const panel = device( fakeFetch( [ () => ( { status: 200, body: { id: 2, kind: 'panel', label: 'Hall' } } ) ] ) );
		await panel.boot();
		expect( ( await panel.snapshot() ).voice ).toBe( false );
		window.SitePwa = { api: 1 };
		expect( ( await panel.snapshot() ).voice ).toBe( false );
		window.SitePwa = { api: 1, voice };
		expect( ( await panel.snapshot() ).voice ).toBe( true );
	} );

	it( 'reports fullscreen from the document or the display mode, and no voice for an issuer', async () => {
		const page = device( fakeFetch( [] ) );
		expect( ( await page.snapshot() ).fullscreen ).toBe( false );
		expect( 'voice' in ( await page.snapshot() ) ).toBe( false );
		Object.defineProperty( document, 'fullscreenElement', { configurable: true, get: () => document.body } );
		expect( ( await page.snapshot() ).fullscreen ).toBe( true );
		delete document.fullscreenElement;
		window.matchMedia = vi.fn( ( query ) => ( { matches: '(display-mode: fullscreen)' === query } ) );
		expect( ( await page.snapshot() ).fullscreen ).toBe( true );
		delete window.matchMedia;
	} );

	it( 'takes a reporter once, and only a function as a reporter or a taker', async () => {
		const reporter = vi.fn( () => ( { a: 1 } ) );
		const fetch = fakeFetch( [] );
		const page = device( fetch );
		page.report( reporter );
		page.report( reporter );
		page.report( 'no' );
		page.report( () => ( { b: 2 } ), 'no' );
		await page.health();
		expect( reporter ).toHaveBeenCalledTimes( 1 );
		expect( JSON.parse( fetch.calls[ 0 ].init.body ) ).toMatchObject( { a: 1, b: 2 } );
	} );

	it( 'reloads again once a reload is older than the guard, and holds for storage when the record cannot be written', async () => {
		vi.useFakeTimers();
		vi.setSystemTime( Date.UTC( 2026, 11, 9, 12, 0, 0 ) );
		localStorage.setItem( TOKEN_KEY, 'fake-token-1' );
		const config = Object.assign( {}, CONFIG, { revision: '1' } );
		const newer = () => vi.fn( () => Promise.resolve( answer( { [ REVISION_HEADER ]: '2' } ) ) );
		localStorage.setItem( RELOAD_KEY, JSON.stringify( { revision: '2', at: Date.now() - RELOAD_GUARD - 1 } ) );
		const reload = vi.fn();
		const page = createDevice( { window, config, fetch: newer(), reload } );
		await page.request( 'panel' );
		expect( page.update() ).toBe( true );

		const set = Storage.prototype.setItem;
		const spy = vi.spyOn( Storage.prototype, 'setItem' ).mockImplementation( function ( key, value ) {
			if ( RELOAD_KEY === key ) {
				throw new Error( 'full' );
			}
			return set.call( this, key, value );
		} );
		const full = createDevice( { window, config, fetch: newer(), reload } );
		localStorage.removeItem( RELOAD_KEY );
		await full.request( 'panel' );
		expect( full.update() ).toBe( false );
		expect( ( await full.snapshot() ).update_hold ).toEqual( [ 'storage' ] );
		expect( reload ).toHaveBeenCalledTimes( 1 );
		spy.mockRestore();
	} );

	it( 'reloads the page itself when no reload is handed in', async () => {
		localStorage.setItem( TOKEN_KEY, 'fake-token-1' );
		const reload = vi.fn();
		const win = new Proxy( window, {
			get: ( target, key ) => {
				if ( 'location' === key ) {
					return { reload, search: '', pathname: '/' };
				}
				const value = target[ key ];
				return 'function' === typeof value && ! /^[A-Z]/.test( String( key ) ) ? value.bind( target ) : value;
			},
		} );
		const page = createDevice( { window: win, config: Object.assign( {}, CONFIG, { revision: '1' } ), fetch: vi.fn( () => Promise.resolve( answer( { [ REVISION_HEADER ]: '2' } ) ) ) } );
		await page.request( 'panel' );
		expect( page.update() ).toBe( true );
		expect( reload ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'names the paired device, and clears "Pairing…" once paired', async () => {
		const page = device( fakeFetch( [ () => ( { status: 201, body: { token: 'fake-token-4', device: DEVICE } } ) ] ) );
		expect( await page.pair( 'ABCDEFGH' ) ).toBe( true );
		expect( part( 'error' ).textContent ).toBe( '' );
		expect( page.about().label ).toBe( 'Entrance' );
	} );

	it( 'reloads once the last reload is exactly the guard old', async () => {
		vi.useFakeTimers();
		vi.setSystemTime( Date.UTC( 2026, 11, 9, 12, 0, 0 ) );
		localStorage.setItem( TOKEN_KEY, 'fake-token-1' );
		localStorage.setItem( RELOAD_KEY, JSON.stringify( { revision: '2', at: Date.now() - RELOAD_GUARD } ) );
		const reload = vi.fn();
		const page = createDevice( { window, config: Object.assign( {}, CONFIG, { revision: '1' } ), fetch: vi.fn( () => Promise.resolve( answer( { [ REVISION_HEADER ]: '2' } ) ) ), reload } );
		await page.request( 'panel' );
		expect( page.update() ).toBe( true );
	} );
} );

describe( 'the device page\'s browser boot (#802)', () => {
	const file = resolve( process.cwd(), 'assets/js/device.js' );
	const run = () => runInThisContext( readFileSync( file, 'utf8' ), { filename: file } );

	afterEach( () => {
		delete window.waitcastDevice;
		delete window.WaitCast;
		delete window.navigator.install;
		vi.unstubAllGlobals();
	} );

	it( 'boots by itself with the page\'s configuration, keeps what WaitCast already held, and offers the install', async () => {
		document.body.insertAdjacentHTML( 'beforeend', '<button data-wc-part="install" hidden>Install</button>' );
		window.navigator.install = vi.fn( () => Promise.resolve() );
		const fetch = vi.fn();
		vi.stubGlobal( 'fetch', fetch );
		window.WaitCast = { other: 1 };
		window.waitcastDevice = CONFIG;
		run();
		expect( window.WaitCast.other ).toBe( 1 );
		expect( typeof window.WaitCast.keyboard ).toBe( 'function' );
		expect( typeof window.WaitCast.lastHour ).toBe( 'function' );
		expect( typeof window.WaitCast.device.boot ).toBe( 'function' );
		expect( part( 'pair' ).hidden ).toBe( false, 'It booted: no token, the pairing screen.' );
		expect( part( 'keys' ).querySelectorAll( '.wc-key' ) ).toHaveLength( ALPHABET.length );
		expect( document.documentElement.style.getPropertyValue( '--wc-height' ) ).toBe( window.innerHeight + 'px' );
		expect( part( 'install' ).hidden ).toBe( false );
		expect( fetch ).not.toHaveBeenCalled();
	} );

	it( 'asks the site through the window\'s own fetch once a token is kept', async () => {
		localStorage.setItem( TOKEN_KEY, 'fake-token-1' );
		const fetch = fakeFetch( [ () => ( { status: 200, body: DEVICE } ) ] );
		vi.stubGlobal( 'fetch', fetch );
		window.waitcastDevice = CONFIG;
		run();
		await vi.waitFor( () => expect( part( 'app' ).hidden ).toBe( false ) );
		expect( fetch.calls[ 0 ].url ).toBe( CONFIG.rest + 'devices/me' );
	} );
} );
