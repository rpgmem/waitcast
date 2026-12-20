import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest';
import { createRequire } from 'node:module';

const require = createRequire( import.meta.url );
const { init } = require( '../../assets/js/admin-overview.js' );

const URL = 'https://example.test/wp-json/waitcast/v1/overview';

function screen() {
	document.body.innerHTML = `<div data-waitcast-live-url="${ URL }" data-waitcast-live-nonce="fake-nonce" data-waitcast-live-seconds="30">
		<div data-waitcast-live="setup"><p>old setup</p></div>
		<div data-waitcast-live="today"><p>old today</p></div>
		<div data-waitcast-live="attention"><p>old attention</p></div>
	</div>`;
}

function answer( body, ok = true ) {
	return vi.fn( () => Promise.resolve( { ok, json: () => Promise.resolve( body ) } ) );
}

function text( name ) {
	return document.querySelector( `[data-waitcast-live="${ name }"]` ).textContent.trim();
}

function hide( hidden ) {
	Object.defineProperty( document, 'hidden', { configurable: true, get: () => hidden } );
}

describe( 'the Overview refresh', () => {
	let controls;

	beforeEach( () => {
		vi.useFakeTimers();
		hide( false );
		screen();
	} );

	afterEach( () => {
		controls?.stop();
		controls = null;
		vi.useRealTimers();
	} );

	it( 'does nothing without the screen', () => {
		document.body.innerHTML = '';
		expect( init( { document, fetch: answer( {} ), setInterval, clearInterval } ) ).toBeNull();
	} );

	it( 'asks with the nonce and puts both cards in place', async () => {
		const fetch = answer( { today: '<p>new today</p>', attention: '<p>new attention</p>' } );
		controls = init( { document, fetch, setInterval, clearInterval } );
		expect( await controls.refresh() ).toBe( true );
		expect( fetch ).toHaveBeenCalledWith( URL + '?_locale=user', { method: 'GET', credentials: 'same-origin', headers: { Accept: 'application/json', 'X-WP-Nonce': 'fake-nonce' } } );
		expect( text( 'today' ) ).toBe( 'new today' );
		expect( text( 'attention' ) ).toBe( 'new attention' );
	} );

	it( 'empties the Getting started card once the site says every step is done (#288)', async () => {
		controls = init( { document, fetch: answer( { setup: '', today: '<p>t</p>', attention: '<p>a</p>' } ), setInterval, clearInterval } );
		expect( await controls.refresh() ).toBe( true );
		expect( text( 'setup' ) ).toBe( '' );
	} );

	it( 'keeps what is shown when the request fails or is refused', async () => {
		controls = init( { document, fetch: answer( {}, false ), setInterval, clearInterval } );
		expect( await controls.refresh() ).toBe( false );
		expect( text( 'today' ) ).toBe( 'old today' );

		controls.stop();
		controls = init( { document, fetch: vi.fn( () => Promise.reject( new Error( 'offline' ) ) ), setInterval, clearInterval } );
		expect( await controls.refresh() ).toBe( false );
		expect( text( 'attention' ) ).toBe( 'old attention' );
	} );

	it( 'refreshes every interval while visible, and on a return when due', async () => {
		const fetch = answer( { today: '<p>new today</p>', attention: '' } );
		controls = init( { document, fetch, setInterval, clearInterval } );

		await vi.advanceTimersByTimeAsync( 30000 );
		expect( fetch ).toHaveBeenCalledTimes( 1 );

		hide( true );
		await vi.advanceTimersByTimeAsync( 60000 );
		expect( fetch ).toHaveBeenCalledTimes( 1 );

		hide( false );
		document.dispatchEvent( new Event( 'visibilitychange' ) );
		await vi.advanceTimersByTimeAsync( 0 );
		expect( fetch ).toHaveBeenCalledTimes( 2 );

		document.dispatchEvent( new Event( 'visibilitychange' ) );
		await vi.advanceTimersByTimeAsync( 0 );
		expect( fetch ).toHaveBeenCalledTimes( 2 );
	} );

	it( 'never asks twice at once', async () => {
		let release;
		const fetch = vi.fn( () => new Promise( ( resolve ) => {
			release = () => resolve( { ok: true, json: () => Promise.resolve( {} ) } );
		} ) );
		controls = init( { document, fetch, setInterval, clearInterval } );
		const first = controls.refresh();
		expect( await controls.refresh() ).toBe( false );
		release();
		expect( await first ).toBe( true );
	} );
} );
