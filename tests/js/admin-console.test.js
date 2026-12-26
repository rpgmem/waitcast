import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest';
import { createRequire } from 'node:module';

const require = createRequire( import.meta.url );
const { init, copy, drawQrs, COPIED_FOR } = require( '../../assets/js/admin-console.js' );

const APP = 'https://example.test/app/s/waitcast-console/';
const PAGE = 'https://example.test/console/';

function screen() {
	document.body.innerHTML = `
		<div class="wc-console-address">
			<p><code class="wc-console-url">${ APP }</code></p>
			<p class="wc-admin-console-actions">
				<button type="button" data-wc-copy="${ APP }" data-wc-copied="Copied"><span data-wc-copy-label>Copy</span></button>
			</p>
			<div data-wc-qr="${ APP }"></div>
		</div>
		<div class="wc-console-address">
			<div data-wc-qr="${ PAGE }"></div>
		</div>`;
}

const button = () => document.querySelector( '[data-wc-copy]' );
const label = () => document.querySelector( '[data-wc-copy-label]' );
// jsdom's Selection does not stringify, so read the range it holds.
const selected = () => ( window.getSelection().rangeCount ? window.getSelection().getRangeAt( 0 ).toString() : '' );

describe( 'the console addresses', () => {
	beforeEach( () => {
		screen();
	} );

	afterEach( () => {
		vi.useRealTimers();
		window.getSelection().removeAllRanges();
	} );

	it( 'draws a QR for every address', () => {
		const qr = vi.fn( () => document.createElementNS( 'http://www.w3.org/2000/svg', 'svg' ) );
		expect( drawQrs( { document, WaitCast: { qr } } ) ).toBe( 2 );
		expect( qr.mock.calls.map( ( call ) => call[ 0 ] ) ).toEqual( [ APP, PAGE ] );
		document.querySelectorAll( '[data-wc-qr]' ).forEach( ( slot ) => {
			expect( slot.firstChild.nodeName ).toBe( 'svg' );
		} );
	} );

	it( 'hides the slots without the encoder, or when it cannot draw', () => {
		expect( drawQrs( { document } ) ).toBe( 0 );
		document.querySelectorAll( '[data-wc-qr]' ).forEach( ( slot ) => expect( slot.hidden ).toBe( true ) );
		screen();
		expect( drawQrs( { document, WaitCast: { qr: () => null } } ) ).toBe( 0 );
		expect( document.querySelector( '[data-wc-qr]' ).hidden ).toBe( true );
	} );

	it( 'copies the value and says so for a moment', async () => {
		vi.useFakeTimers();
		const writeText = vi.fn( () => Promise.resolve() );
		const win = { document, navigator: { clipboard: { writeText } }, setTimeout: window.setTimeout.bind( window ) };
		expect( await copy( win, button() ) ).toBe( true );
		expect( writeText ).toHaveBeenCalledWith( APP );
		expect( label().textContent ).toBe( 'Copied' );
		vi.advanceTimersByTime( COPIED_FOR );
		expect( label().textContent ).toBe( 'Copy' );
	} );

	it( 'selects the address when the clipboard is missing or refuses', async () => {
		const win = { document, navigator: {}, getSelection: () => window.getSelection() };
		expect( await copy( win, button() ) ).toBe( false );
		expect( selected() ).toBe( APP );
		expect( label().textContent ).toBe( 'Copy' );

		window.getSelection().removeAllRanges();
		const refused = { ...win, navigator: { clipboard: { writeText: () => Promise.reject( new Error( 'denied' ) ) } } };
		expect( await copy( refused, button() ) ).toBe( false );
		expect( selected() ).toBe( APP );
	} );

	it( 'leaves a button without a label or a code alone', async () => {
		document.body.innerHTML = '<button data-wc-copy="x"></button>';
		const writeText = vi.fn( () => Promise.resolve() );
		expect( await copy( { document, navigator: { clipboard: { writeText } } }, document.querySelector( 'button' ) ) ).toBe( true );
		expect( await copy( { document, navigator: {}, getSelection: () => window.getSelection() }, document.querySelector( 'button' ) ) ).toBe( false );
	} );

	it( 'copies on a click inside the button', async () => {
		const writeText = vi.fn( () => Promise.resolve() );
		init( { document, navigator: { clipboard: { writeText } }, setTimeout: () => 0 } );
		label().click();
		await Promise.resolve();
		expect( writeText ).toHaveBeenCalledWith( APP );
		document.body.click();
		expect( writeText ).toHaveBeenCalledTimes( 1 );
	} );
} );
