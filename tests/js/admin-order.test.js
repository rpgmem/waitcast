import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest';
import { createRequire } from 'node:module';

const require = createRequire( import.meta.url );
const { init, move, edges } = require( '../../assets/js/admin-order.js' );

const arrows = '<button type="button" data-wc-move="-1">Up</button><button type="button" data-wc-move="1">Down</button>';

function screen() {
	document.body.innerHTML = `
		<p data-wc-order-status></p>
		<form data-wc-order="queues" data-wc-order-location="7">
			<input type="hidden" name="location" value="7">
			<section data-wc-order-item="1">${ arrows }
				<table><tbody data-wc-order="services" data-wc-order-location="7" data-wc-order-queue="1">
					<tr data-wc-order-item="11"><td><input name="services[11][name]" value="A"></td><td>${ arrows }</td></tr>
					<tr class="wc-structure-error"><td>A refusal of 11</td></tr>
					<tr data-wc-order-item="12"><td>${ arrows }</td></tr>
				</tbody></table>
			</section>
			<section data-wc-order-item="2">${ arrows }</section>
		</form>`;
}

const ids = ( list ) => Array.from( list.children ).filter( ( el ) => el.hasAttribute( 'data-wc-order-item' ) ).map( ( el ) => el.getAttribute( 'data-wc-order-item' ) );
const queues = () => document.querySelector( '[data-wc-order="queues"]' );
const services = () => document.querySelector( '[data-wc-order="services"]' );
const own = ( id, step ) => Array.from( document.querySelectorAll( `[data-wc-order-item="${ id }"] [data-wc-move="${ step }"]` ) ).find( ( b ) => b.closest( '[data-wc-order-item]' ).getAttribute( 'data-wc-order-item' ) === String( id ) );
const status = () => document.querySelector( '[data-wc-order-status]' );

describe( 'the order arrows', () => {
	beforeEach( () => {
		screen();
		window.waitcastOrder = { url: '/wp-json/waitcast/v1/locations/', nonce: 'n', saved: 'Order saved.', failed: 'Not saved.' };
	} );

	afterEach( () => {
		delete window.fetch;
		delete window.waitcastOrder;
	} );

	it( 'disables up on the first item and down on the last, list by list', () => {
		expect( init( window ) ).toBe( 2 );
		expect( own( 1, -1 ).disabled ).toBe( true );
		expect( own( 1, 1 ).disabled ).toBe( false );
		expect( own( 2, 1 ).disabled ).toBe( true );
		expect( own( 11, -1 ).disabled ).toBe( true );
		expect( own( 12, 1 ).disabled ).toBe( true );
		expect( own( 12, -1 ).disabled ).toBe( false );
	} );

	it( 'moves a service with its error row, keeps what was typed and saves the order', async () => {
		window.fetch = vi.fn( () => Promise.resolve( { ok: true } ) );
		edges( services() );
		document.querySelector( '[name="services[11][name]"]' ).value = 'Typed';

		await expect( move( window, own( 12, -1 ) ) ).resolves.toBe( true );

		expect( ids( services() ) ).toEqual( [ '12', '11' ] );
		expect( services().lastElementChild.className ).toBe( 'wc-structure-error' );
		expect( document.querySelector( '[name="services[11][name]"]' ).value ).toBe( 'Typed' );
		const [ url, options ] = window.fetch.mock.calls[ 0 ];
		expect( url ).toBe( '/wp-json/waitcast/v1/locations/7/order?_locale=user' );
		expect( options.headers[ 'X-WP-Nonce' ] ).toBe( 'n' );
		expect( JSON.parse( options.body ) ).toEqual( { kind: 'services', ids: [ 12, 11 ], queue: 1 } );
		expect( status().textContent ).toBe( 'Order saved.' );
		expect( status().classList.contains( 'is-error' ) ).toBe( false );
		expect( own( 12, -1 ).disabled ).toBe( true );
		expect( document.activeElement ).toBe( own( 12, 1 ) );
	} );

	it( 'moves a queue without touching the lists inside it', async () => {
		window.fetch = vi.fn( () => Promise.resolve( { ok: true } ) );
		await move( window, own( 1, 1 ) );
		expect( ids( queues() ) ).toEqual( [ '2', '1' ] );
		expect( ids( services() ) ).toEqual( [ '11', '12' ] );
		expect( JSON.parse( window.fetch.mock.calls[ 0 ][ 1 ].body ) ).toEqual( { kind: 'queues', ids: [ 2, 1 ] } );
	} );

	it( 'puts the list back and says so when the site refuses or cannot be reached', async () => {
		window.fetch = vi.fn( () => Promise.resolve( { ok: false } ) );
		await expect( move( window, own( 1, 1 ) ) ).resolves.toBe( false );
		expect( ids( queues() ) ).toEqual( [ '1', '2' ] );
		expect( status().textContent ).toBe( 'Not saved.' );
		expect( status().classList.contains( 'is-error' ) ).toBe( true );

		window.fetch = vi.fn( () => Promise.resolve( { ok: false, status: 403, json: () => Promise.resolve( { message: 'Not allowed.' } ) } ) );
		await expect( move( window, own( 1, 1 ) ) ).resolves.toBe( false );
		expect( status().textContent ).toBe( 'Not allowed.', 'The site\'s own message wins over the screen\'s (#690).' );

		window.fetch = vi.fn( () => Promise.reject( new Error( 'offline' ) ) );
		await expect( move( window, own( 12, -1 ) ) ).resolves.toBe( false );
		expect( ids( services() ) ).toEqual( [ '11', '12' ] );
		expect( services().children[ 1 ].className ).toBe( 'wc-structure-error' );
	} );

	it( 'does nothing past an edge, while a move is saving, or without a route', async () => {
		window.fetch = vi.fn( () => Promise.resolve( { ok: true } ) );
		await expect( move( window, own( 1, -1 ) ) ).resolves.toBe( false );
		queues().setAttribute( 'aria-busy', 'true' );
		await expect( move( window, own( 1, 1 ) ) ).resolves.toBe( false );
		queues().removeAttribute( 'aria-busy' );
		expect( window.fetch ).not.toHaveBeenCalled();

		delete window.waitcastOrder;
		await expect( move( window, own( 1, 1 ) ) ).resolves.toBe( false );
		expect( ids( queues() ) ).toEqual( [ '1', '2' ] );

		const loose = document.createElement( 'button' );
		loose.setAttribute( 'data-wc-move', '1' );
		document.body.appendChild( loose );
		await expect( move( window, loose ) ).resolves.toBe( false );
	} );

	it( 'moves on a click and works without a status line', async () => {
		window.fetch = vi.fn( () => Promise.resolve( { ok: true } ) );
		status().remove();
		init( window );
		own( 2, -1 ).click();
		await vi.waitFor( () => expect( window.fetch ).toHaveBeenCalled() );
		expect( ids( queues() ) ).toEqual( [ '2', '1' ] );
	} );
} );
