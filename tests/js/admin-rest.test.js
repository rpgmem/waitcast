import { describe, it, expect, vi } from 'vitest';
import { createRequire } from 'node:module';

const require = createRequire( import.meta.url );
const { request, message } = require( '../../assets/js/admin-rest.js' );

const URL = 'https://example.test/wp-json/waitcast/v1/thing';

function answering( response ) {
	return vi.fn( () => Promise.resolve( response ) );
}

describe( 'adminRest.request (#690)', () => {
	it( 'asks for JSON in the administrator\'s language, with the nonce, and reads the answer', async () => {
		const fetch = answering( { ok: true, status: 200, json: () => Promise.resolve( { a: 1 } ) } );
		const answer = await request( URL, { nonce: 'fake-nonce', fetch } );
		expect( answer ).toEqual( { ok: true, status: 200, data: { a: 1 } } );
		expect( fetch ).toHaveBeenCalledWith( URL + '?_locale=user', {
			method: 'GET',
			credentials: 'same-origin',
			headers: { Accept: 'application/json', 'X-WP-Nonce': 'fake-nonce' },
		} );
	} );

	it( 'joins an address that already has a query with &', async () => {
		const fetch = answering( { ok: true, status: 200, json: () => Promise.resolve( null ) } );
		await request( URL + '?page=2', { fetch } );
		expect( fetch.mock.calls[ 0 ][ 0 ] ).toBe( URL + '?page=2&_locale=user' );
		expect( fetch.mock.calls[ 0 ][ 1 ].headers[ 'X-WP-Nonce' ] ).toBe( '' );
	} );

	it( 'sends an object as JSON and a Blob as itself', async () => {
		const fetch = answering( { ok: true, status: 201, json: () => Promise.resolve( {} ) } );
		await request( URL, { method: 'POST', body: { link: 3 }, fetch } );
		expect( fetch.mock.calls[ 0 ][ 1 ].method ).toBe( 'POST' );
		expect( fetch.mock.calls[ 0 ][ 1 ].body ).toBe( '{"link":3}' );
		expect( fetch.mock.calls[ 0 ][ 1 ].headers[ 'Content-Type' ] ).toBe( 'application/json' );

		const typed = new Blob( [ 'x' ], { type: 'image/png' } );
		await request( URL, { method: 'POST', body: typed, type: 'image/jpeg', fetch } );
		expect( fetch.mock.calls[ 1 ][ 1 ].body ).toBe( typed );
		expect( fetch.mock.calls[ 1 ][ 1 ].headers[ 'Content-Type' ] ).toBe( 'image/png', 'A Blob keeps its own type.' );

		await request( URL, { method: 'POST', body: new Blob( [ 'x' ] ), type: 'image/jpeg', fetch } );
		expect( fetch.mock.calls[ 2 ][ 1 ].headers[ 'Content-Type' ] ).toBe( 'image/jpeg', 'A Blob without one takes the type given.' );
		await request( URL, { method: 'POST', body: new Blob( [ 'x' ] ), fetch } );
		expect( fetch.mock.calls[ 3 ][ 1 ].headers[ 'Content-Type' ] ).toBe( 'application/octet-stream' );
	} );

	it( 'sends no body and no type when there is none', async () => {
		const fetch = answering( { ok: true, status: 200, json: () => Promise.resolve( {} ) } );
		await request( URL, { body: null, fetch } );
		expect( 'body' in fetch.mock.calls[ 0 ][ 1 ] ).toBe( false );
		expect( fetch.mock.calls[ 0 ][ 1 ].headers[ 'Content-Type' ] ).toBeUndefined();
	} );

	it( 'reads a refusal with its status and message', async () => {
		const fetch = answering( { ok: false, status: 403, json: () => Promise.resolve( { message: 'No.' } ) } );
		const answer = await request( URL, { fetch } );
		expect( answer ).toEqual( { ok: false, status: 403, data: { message: 'No.' } } );
	} );

	it( 'answers with no data when the body is not JSON or there is no body to read', async () => {
		expect( await request( URL, { fetch: answering( { ok: true, status: 204, json: () => Promise.reject( new Error( 'empty' ) ) } ) } ) )
			.toEqual( { ok: true, status: 204, data: null } );
		expect( await request( URL, { fetch: answering( { ok: true, status: 200 } ) } ) ).toEqual( { ok: true, status: 200, data: null } );
		expect( await request( URL, { fetch: answering( { ok: true, status: 200, json: () => {
			throw new Error( 'sync' );
		} } ) } ) ).toEqual( { ok: true, status: 200, data: null } );
		expect( await request( URL, { fetch: answering( { ok: 1 } ) } ) ).toEqual( { ok: false, status: 0, data: null }, 'Only a true ok is ok.' );
	} );

	it( 'answers status 0 when the site did not answer or could not be asked', async () => {
		expect( await request( URL, { fetch: vi.fn( () => Promise.reject( new Error( 'offline' ) ) ) } ) ).toEqual( { ok: false, status: 0, data: null } );
		expect( await request( URL, { fetch: vi.fn( () => {
			throw new Error( 'sync' );
		} ) } ) ).toEqual( { ok: false, status: 0, data: null } );
		const fetch = answering( {} );
		expect( await request( '', { fetch } ) ).toEqual( { ok: false, status: 0, data: null } );
		expect( fetch ).not.toHaveBeenCalled();
		expect( await request( URL, { window: {} } ) ).toEqual( { ok: false, status: 0, data: null } );
	} );

	it( 'calls fetch at once, through the window given, as the window\'s own method', () => {
		const win = { fetch: vi.fn( function () {
			expect( this ).toBe( win );
			return Promise.resolve( { ok: true, status: 200 } );
		} ) };
		request( URL, { window: win } );
		expect( win.fetch ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'uses the page\'s window when given none', async () => {
		const original = globalThis.window.fetch;
		globalThis.window.fetch = vi.fn( () => Promise.resolve( { ok: true, status: 200 } ) );
		try {
			await request( URL );
			expect( globalThis.window.fetch ).toHaveBeenCalledTimes( 1 );
		} finally {
			globalThis.window.fetch = original;
		}
	} );
} );

describe( 'adminRest.message (#690)', () => {
	it( 'is the site\'s message, or the screen\'s text when the site gave none', () => {
		expect( message( { data: { message: 'Too large.' } }, 'Failed.' ) ).toBe( 'Too large.' );
		expect( message( { data: { message: '' } }, 'Failed.' ) ).toBe( 'Failed.' );
		expect( message( { data: { message: 3 } }, 'Failed.' ) ).toBe( 'Failed.' );
		expect( message( { data: null }, 'Failed.' ) ).toBe( 'Failed.' );
		expect( message( null ) ).toBe( '' );
	} );
} );
