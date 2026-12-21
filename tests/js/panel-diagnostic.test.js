import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest';
import { createRequire } from 'node:module';
import { readFileSync } from 'node:fs';
import { runInThisContext } from 'node:vm';

const require = createRequire( import.meta.url );
const path = require.resolve( '../../assets/js/panel-diagnostic.js' );
const { createDiagnostic, megabytes, siteTime, REFRESH } = require( path );
const { format } = require( '../../assets/js/format.js' );

const WORDS = 'data-wc-yes="Yes" data-wc-no="No" data-wc-unknown="?" data-wc-seconds="%s s" data-wc-ago="%s s ago" data-wc-of="%1$s of %2$s"';
const KEYS = [ 'location', 'panel', 'version', 'revision', 'site_pwa', 'site_time', 'clock_offset', 'answered', 'failures', 'site_errors', 'voice_failures', 'stream_failures', 'storage', 'stalled', 'playing', 'voice', 'sound', 'fullscreen' ];
// The failure counters the page lists from `DeviceHealth::counters()` (#688).
const COUNTS = [ 'failures', 'site_errors', 'voice_failures', 'stream_failures' ];

function markup() {
	document.body.innerHTML = `<div data-wc-panel="root" class="wc-panel"></div>
<aside data-wc-panel="diagnostic" hidden ${ WORDS }><dl>${ KEYS.map( ( key ) => `<dd data-wc-diag="${ key }"${ COUNTS.includes( key ) ? ' data-wc-diag-count' : '' }></dd>` ).join( '' ) }</dl></aside>`;
}

const field = ( key ) => document.querySelector( `[data-wc-diag="${ key }"]` ).textContent;
const card = () => document.querySelector( '[data-wc-panel="diagnostic"]' );
const panel = () => document.querySelector( '[data-wc-panel="root"]' );

function fakeDevice( body ) {
	return {
		snapshot: vi.fn( () => Promise.resolve( body || {
			clock_offset: 2,
			voice: true,
			voice_failures: 3,
			stream_failures: 4,
			fullscreen: false,
			cache_bytes: 1048576 * 3,
			cache_limit: 1048576 * 10,
			stalled_items: 1,
			stall_step: 'decode',
		} ) ),
		health: vi.fn( () => Promise.resolve() ),
		about: () => ( { label: 'Hall', version: '1.3.0', revision: 'abc' } ),
		now: () => Date.UTC( 2026, 0, 1, 12, 0, 0 ),
		token: 'secret-token-never-shown',
	};
}

function setup( device ) {
	markup();
	const made = createDiagnostic( { window, device: device || fakeDevice(), card: card(), panel: panel(), config: { locale: 'pt-BR', timezone: 'America/Sao_Paulo' } } );
	return made;
}

const detail = ( id, extra ) => Object.assign( { id, seconds: 180, location: 'Reception', read: () => ( { answered: Date.now() - 4000, failures: 2, site_errors: 0 } ) }, extra || {} );

beforeEach( () => {
	vi.useFakeTimers();
	window.localStorage.clear();
} );

afterEach( () => {
	vi.useRealTimers();
	delete window.SitePwa;
	delete window.WaitCast;
} );

describe( 'megabytes', () => {
	it( 'writes megabytes with one decimal, never below zero', () => {
		expect( megabytes( 1048576 * 1.25 ) ).toBe( '1.3 MB' );
		expect( megabytes( -5 ) ).toBe( '0.0 MB' );
		expect( megabytes( 'x' ) ).toBe( '0.0 MB' );
	} );
} );

describe( 'siteTime', () => {
	it( 'writes the time of day in the site\'s zone, and the device\'s when the zone is unknown (#707)', () => {
		const noon = Date.UTC( 2026, 0, 1, 12, 0, 0 );
		expect( siteTime( noon, { locale: 'pt-BR', timezone: 'America/Sao_Paulo' } ) ).toBe( '09:00:00' );
		expect( siteTime( noon, { locale: 'pt-BR', timezone: 'Asia/Tokyo' } ) ).toBe( '21:00:00' );
		expect( siteTime( noon, { locale: 'pt-BR', timezone: '+99:99' } ) ).toBe( new Date( noon ).toLocaleTimeString() );
	} );
} );

describe( 'the card', () => {
	it( 'fills its fields from the device and the panel, and leaves at its end', async () => {
		window.SitePwa = { api: 2, keepAwake: () => {} };
		window.WaitCast = { content: { state: () => ( { shown: { kind: 'video', title: 'Welcome' }, step: { name: 'play' } } ) } };
		window.localStorage.setItem( 'waitcast-sound', 'free' );
		const diagnostic = setup();
		await diagnostic.set( detail( 'a' ) );

		expect( card().hidden ).toBe( false );
		expect( field( 'location' ) ).toBe( 'Reception' );
		expect( field( 'panel' ) ).toBe( 'Hall' );
		expect( field( 'version' ) ).toBe( '1.3.0' );
		// The device's 12:00 UTC, on the site's clock in the site's zone (#707).
		expect( field( 'site_time' ) ).toBe( '09:00:00' );
		expect( field( 'site_pwa' ) ).toBe( '2' );
		expect( field( 'clock_offset' ) ).toBe( '2 s' );
		expect( field( 'answered' ) ).toBe( '4 s ago' );
		expect( field( 'failures' ) ).toBe( '2' );
		expect( field( 'storage' ) ).toBe( '3.0 MB of 10.0 MB' );
		expect( field( 'stalled' ) ).toBe( '1 · decode' );
		expect( field( 'playing' ) ).toBe( 'video · Welcome · play' );
		expect( field( 'voice' ) ).toBe( 'Yes' );
		expect( field( 'voice_failures' ) ).toBe( '3' );
		// Every counter of the report has its line (#688): the panel's own
		// figure first, the report's for the rest.
		expect( field( 'site_errors' ) ).toBe( '0' );
		expect( field( 'stream_failures' ) ).toBe( '4' );
		expect( field( 'sound' ) ).toBe( 'Yes' );
		expect( field( 'fullscreen' ) ).toBe( 'No' );
		expect( card().textContent ).not.toContain( 'secret-token' );

		await vi.advanceTimersByTimeAsync( 180 * 1000 );
		expect( card().hidden ).toBe( true );
		expect( diagnostic.state().current ).toBeNull();
	} );

	it( 'says unknown for what it cannot read', async () => {
		const device = fakeDevice( {} );
		delete device.about;
		delete device.now;
		const diagnostic = setup( device );
		await diagnostic.set( detail( 'a', { read: undefined, location: undefined } ) );
		expect( field( 'clock_offset' ) ).toBe( '?' );
		expect( field( 'answered' ) ).toBe( '?' );
		expect( field( 'storage' ) ).toBe( '?' );
		expect( field( 'site_pwa' ) ).toBe( 'No' );
		expect( field( 'voice' ) ).toBe( '?' );
		expect( field( 'voice_failures' ) ).toBe( '0' );
		expect( field( 'sound' ) ).toBe( '?' );
		expect( field( 'playing' ) ).toBe( '?' );
		expect( field( 'stalled' ) ).toBe( '0' );
		expect( field( 'location' ) ).toBe( '' );
	} );

	it( 'sends a health report once per new card and refreshes while shown', async () => {
		const device = fakeDevice();
		const diagnostic = setup( device );
		await diagnostic.set( detail( 'a' ) );
		await diagnostic.set( detail( 'a', { seconds: 120 } ) );
		expect( device.health ).toHaveBeenCalledTimes( 1 );
		await diagnostic.set( detail( 'b' ) );
		expect( device.health ).toHaveBeenCalledTimes( 2 );

		const before = device.snapshot.mock.calls.length;
		await vi.advanceTimersByTimeAsync( REFRESH * 2 );
		expect( device.snapshot.mock.calls.length ).toBe( before + 2 );

		await diagnostic.set( null );
		await vi.advanceTimersByTimeAsync( REFRESH * 2 );
		expect( device.snapshot.mock.calls.length ).toBe( before + 2 );
		expect( card().hidden ).toBe( true );
	} );

	it( 'steps aside for a call, a message and an emergency', async () => {
		const diagnostic = setup();
		await diagnostic.set( detail( 'a' ) );
		for ( const name of [ 'is-calling', 'has-message', 'has-emergency' ] ) {
			panel().classList.add( name );
			diagnostic.draw();
			expect( card().hidden ).toBe( true );
			panel().classList.remove( name );
			diagnostic.draw();
			expect( card().hidden ).toBe( false );
		}
	} );

	it( 'draws even when the snapshot fails', async () => {
		const device = fakeDevice();
		device.snapshot = () => Promise.reject( new Error( 'no' ) );
		const diagnostic = setup( device );
		await diagnostic.set( detail( 'a' ) );
		expect( card().hidden ).toBe( false );
	} );
} );

describe( 'in the page', () => {
	it( 'listens for the panel and redraws on a call', async () => {
		markup();
		const device = fakeDevice();
		window.WaitCast = { device, format };
		runInThisContext( readFileSync( path, 'utf8' ).replace( /typeof module === 'object' && module\.exports/, 'false' ), { filename: path } );

		document.dispatchEvent( new CustomEvent( 'waitcast:diagnostic', { detail: detail( 'a' ) } ) );
		await vi.advanceTimersByTimeAsync( 0 );
		expect( card().hidden ).toBe( false );
		expect( device.health ).toHaveBeenCalledTimes( 1 );

		panel().classList.add( 'is-calling' );
		document.dispatchEvent( new CustomEvent( 'waitcast:call' ) );
		await vi.advanceTimersByTimeAsync( 0 );
		expect( card().hidden ).toBe( true );

		document.dispatchEvent( new CustomEvent( 'waitcast:diagnostic', { detail: null } ) );
		await vi.advanceTimersByTimeAsync( 0 );
		expect( card().hidden ).toBe( true );
	} );
} );
