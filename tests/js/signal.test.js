import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest';
import { createRequire } from 'node:module';
import { readFileSync } from 'node:fs';
import { runInThisContext } from 'node:vm';

const require = createRequire( import.meta.url );
const file = require.resolve( '../../assets/js/signal.js' );
const { create, read, HEADER, HEARTBEAT_HEADER, TIMEOUT } = require( file );

const URL = 'https://example.org/wp-content/uploads/waitcast-signal/abc.txt';

/**
 * A file's answer.
 *
 * @param {string}  body What it says.
 * @param {boolean} ok   Whether the server answered 2xx.
 * @return {Object} The response.
 */
function says( body, ok = true ) {
	return { ok, status: ok ? 200 : 500, text: () => Promise.resolve( body ) };
}

/**
 * Headers as a route answers them.
 *
 * @param {Object} values Name → value.
 * @return {Object} An object with `get()`.
 */
function headers( values ) {
	return { get: ( name ) => ( name in values ? values[ name ] : null ) };
}

describe( 'the change signal (#687)', () => {
	let clock;
	let fetch;
	let tracker;

	beforeEach( () => {
		vi.useFakeTimers();
		clock = 1000000;
		fetch = vi.fn( () => Promise.resolve( says( '1' ) ) );
		tracker = create( { fetch, now: () => clock, AbortController } );
	} );

	afterEach( () => {
		vi.useRealTimers();
	} );

	it( 'is off until an answer names an address and a heartbeat, and asks the route each beat', async () => {
		expect( tracker.url() ).toBeNull();
		expect( tracker.due() ).toBe( true );
		expect( await tracker.check() ).toBe( true );
		expect( fetch ).not.toHaveBeenCalled();

		tracker.fromHeaders( headers( { [ HEADER ]: URL } ) );
		expect( tracker.url() ).toBeNull();
		tracker.fromHeaders( headers( { [ HEARTBEAT_HEADER ]: '30' } ) );
		expect( tracker.url() ).toBeNull();
		tracker.fromHeaders( headers( { [ HEADER ]: URL, [ HEARTBEAT_HEADER ]: '0' } ) );
		expect( tracker.url() ).toBeNull();
		expect( tracker.heartbeat() ).toBe( 0 );
		tracker.fromHeaders( undefined );
		expect( tracker.url() ).toBeNull();

		tracker.fromHeaders( headers( { [ HEADER ]: URL, [ HEARTBEAT_HEADER ]: '30' } ) );
		expect( tracker.url() ).toBe( URL );
		expect( tracker.heartbeat() ).toBe( 30000 );
	} );

	it( 'is due at its heartbeat, counted from the last ask whatever the beats', () => {
		tracker.follow( URL, 30 );
		tracker.polled();
		clock += 29999;
		expect( tracker.due() ).toBe( false );
		clock += 1;
		expect( tracker.due() ).toBe( true );
		tracker.polled();
		expect( tracker.due() ).toBe( false );
	} );

	it( 'while off, is due every `every` milliseconds when given, else at once', () => {
		tracker.polled();
		expect( tracker.due() ).toBe( true );
		expect( tracker.due( 30000 ) ).toBe( false );
		clock += 30000;
		expect( tracker.due( 30000 ) ).toBe( true );
		tracker.follow( URL, 300 );
		expect( tracker.due( 30000 ) ).toBe( false );
	} );

	it( 'asks the route when the value moves, and not while it stands still', async () => {
		tracker.follow( URL, 30 );
		fetch.mockResolvedValueOnce( says( '100' ) ).mockResolvedValueOnce( says( ' 100\n' ) ).mockResolvedValueOnce( says( '200' ) );
		expect( await tracker.check() ).toBe( true );
		expect( await tracker.check() ).toBe( false );
		expect( await tracker.check() ).toBe( true );
	} );

	it( 'asks the route when the file cannot be read, and keeps the last value for the next read', async () => {
		tracker.follow( URL, 30 );
		fetch.mockResolvedValueOnce( says( '100' ) )
			.mockResolvedValueOnce( says( '100', false ) )
			.mockResolvedValueOnce( says( 'nonsense' ) )
			.mockRejectedValueOnce( new Error( 'offline' ) )
			.mockResolvedValueOnce( null )
			.mockResolvedValueOnce( says( '100' ) );
		expect( await tracker.check() ).toBe( true );
		expect( await tracker.check() ).toBe( true );
		expect( await tracker.check() ).toBe( true );
		expect( await tracker.check() ).toBe( true );
		expect( await tracker.check() ).toBe( true );
		expect( await tracker.check() ).toBe( false );
	} );

	it( 'forgets the last value when the address changes', async () => {
		tracker.follow( URL, 30 );
		fetch.mockResolvedValue( says( '100' ) );
		expect( await tracker.check() ).toBe( true );
		tracker.follow( URL, 60 );
		expect( await tracker.check() ).toBe( false );
		tracker.follow( URL + '?x', 60 );
		expect( await tracker.check() ).toBe( true );
	} );

	it( 'reads without cookies or a cache, and adds a cache-buster with ? or &', async () => {
		tracker.follow( URL, 30 );
		await tracker.check();
		expect( fetch.mock.calls[ 0 ][ 0 ] ).toBe( URL + '?v=' + clock );
		expect( fetch.mock.calls[ 0 ][ 1 ] ).toMatchObject( { cache: 'no-store', credentials: 'omit' } );
		expect( fetch.mock.calls[ 0 ][ 1 ].signal ).toBeInstanceOf( AbortSignal );

		tracker.follow( 'https://example.org/?waitcast_signal=1', 30 );
		await tracker.check();
		expect( fetch.mock.calls[ 1 ][ 0 ] ).toBe( 'https://example.org/?waitcast_signal=1&v=' + clock );
	} );

	it( 'gives a read up TIMEOUT later, aborting it', async () => {
		const aborted = [];
		fetch.mockImplementation( ( address, options ) => new Promise( ( resolve, reject ) => {
			options.signal.addEventListener( 'abort', () => {
				aborted.push( address );
				reject( new Error( 'aborted' ) );
			} );
		} ) );
		tracker.follow( URL, 30 );
		let moved = 'pending';
		tracker.check().then( ( value ) => {
			moved = value;
		} );
		await vi.advanceTimersByTimeAsync( TIMEOUT - 1 );
		expect( moved ).toBe( 'pending' );
		expect( aborted ).toHaveLength( 0 );
		await vi.advanceTimersByTimeAsync( 1 );
		expect( aborted ).toHaveLength( 1 );
		expect( moved ).toBe( true );
	} );

	it( 'gives a read up TIMEOUT later where it cannot abort it', async () => {
		const hanging = vi.fn( () => new Promise( () => {} ) );
		const bare = create( { fetch: hanging, now: () => clock, AbortController: undefined } );
		bare.follow( URL, 30 );
		let moved = 'pending';
		bare.check().then( ( value ) => {
			moved = value;
		} );
		await vi.advanceTimersByTimeAsync( 0 );
		expect( hanging.mock.calls[ 0 ][ 1 ].signal ).toBeUndefined();
		await vi.advanceTimersByTimeAsync( TIMEOUT );
		expect( moved ).toBe( true );
	} );

	it( 'reads nothing without an address or a fetch', async () => {
		expect( await read( '', { fetch } ) ).toBeNull();
		expect( await read( URL, {} ) ).toBeNull();
		expect( fetch ).not.toHaveBeenCalled();
	} );

	it( 'takes the window\'s fetch, timers and clock by default', async () => {
		const own = vi.fn( () => Promise.resolve( says( '7' ) ) );
		vi.stubGlobal( 'fetch', own );
		try {
			const plain = create();
			plain.follow( URL, 30 );
			expect( await plain.check() ).toBe( true );
			expect( own ).toHaveBeenCalledTimes( 1 );
			plain.polled();
			expect( plain.due() ).toBe( false );
		} finally {
			vi.unstubAllGlobals();
		}
	} );

	it( 'publishes itself as WaitCast.signal in the browser', () => {
		const before = window.WaitCast;
		window.WaitCast = { device: 'kept' };
		try {
			runInThisContext( readFileSync( file, 'utf8' ), { filename: file } );
			expect( window.WaitCast.device ).toBe( 'kept' );
			expect( typeof window.WaitCast.signal.create ).toBe( 'function' );
			expect( window.WaitCast.signal.TIMEOUT ).toBe( TIMEOUT );
		} finally {
			window.WaitCast = before;
		}
	} );
} );

describe( 'the window timers by default', () => {
	afterEach( () => {
		vi.unstubAllGlobals();
	} );

	it( 'calls them as functions, never as methods of its options', async () => {
		// A browser's timers throw "Illegal invocation" when `this` is not
		// the window: the console and the follow page pass none of them.
		const strict = ( real ) => function ( ...args ) {
			if ( undefined !== this && globalThis !== this ) {
				throw new TypeError( 'Illegal invocation' );
			}
			return real( ...args );
		};
		vi.stubGlobal( 'setTimeout', strict( globalThis.setTimeout.bind( globalThis ) ) );
		vi.stubGlobal( 'clearTimeout', strict( globalThis.clearTimeout.bind( globalThis ) ) );
		const fetch = vi.fn( () => Promise.resolve( says( '7' ) ) );
		const tracker = create( { fetch } );
		tracker.follow( URL, 30 );
		tracker.polled();

		await tracker.check();
		expect( fetch ).toHaveBeenCalledTimes( 1 );
	} );
} );
