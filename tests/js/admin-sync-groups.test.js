import { describe, it, expect, beforeEach, vi, afterEach } from 'vitest';
import { createRequire } from 'node:module';
import { readFileSync } from 'node:fs';
import { runInThisContext } from 'node:vm';
import { resolve } from 'node:path';

const require = createRequire( import.meta.url );
const { init } = require( '../../assets/js/admin-sync-groups.js' );

const q = ( selector ) => document.querySelector( selector );

const page = () => `
	<form data-wc-sync-form>
		<select data-wc-sync-location>
			<option value="1" selected>Reception</option>
			<option value="2">Annex</option>
			<option value="3">Empty</option>
		</select>
		<ul>
			<li id="left" data-wc-sync-panel="1"><input type="checkbox" name="panels[]" value="11" checked></li>
			<li id="right" data-wc-sync-panel="1"><input type="checkbox" name="panels[]" value="12"></li>
			<li id="annex" data-wc-sync-panel="2"><input type="checkbox" name="panels[]" value="21" checked></li>
		</ul>
		<p data-wc-sync-none hidden>None</p>
	</form>`;

function choose( value ) {
	const select = q( '[data-wc-sync-location]' );
	select.value = value;
	select.dispatchEvent( new Event( 'change', { bubbles: true } ) );
}

describe( 'the panels of a sync group\'s location (#651)', () => {
	beforeEach( () => {
		document.body.innerHTML = page();
	} );

	it( 'shows only the chosen location\'s panels, and unticks a hidden one at once', () => {
		expect( init( window ) ).toBe( 1 );
		expect( q( '#left' ).hidden ).toBe( false );
		expect( q( '#right' ).hidden ).toBe( false );
		expect( q( '#annex' ).hidden ).toBe( true );
		expect( q( '#annex input' ).checked ).toBe( false );
		expect( q( '#left input' ).checked ).toBe( true );
		expect( q( '[data-wc-sync-none]' ).hidden ).toBe( true );
	} );

	it( 'follows another location, and says so when it has no panel', () => {
		init( window );
		choose( '2' );
		expect( q( '#annex' ).hidden ).toBe( false );
		expect( q( '#left' ).hidden ).toBe( true );
		expect( q( '#left input' ).checked ).toBe( false );
		expect( q( '[data-wc-sync-none]' ).hidden ).toBe( true );
		choose( '3' );
		expect( q( '#annex' ).hidden ).toBe( true );
		expect( q( '[data-wc-sync-none]' ).hidden ).toBe( false );
	} );

	it( 'leaves a form without a location alone', () => {
		document.body.innerHTML = '<form data-wc-sync-form><li data-wc-sync-panel="1">Kept</li></form>';
		expect( init( window ) ).toBe( 0 );
		expect( q( '[data-wc-sync-panel]' ).hidden ).toBe( false );
	} );
} );

describe( 'the browser boot', () => {
	const file = resolve( process.cwd(), 'assets/js/admin-sync-groups.js' );
	const run = () => runInThisContext( readFileSync( file, 'utf8' ), { filename: file } );

	beforeEach( () => {
		document.body.innerHTML = page();
	} );

	afterEach( () => {
		vi.restoreAllMocks();
	} );

	it( 'applies the location at once on a parsed page', () => {
		run();
		expect( q( '#annex' ).hidden ).toBe( true );
	} );

	it( 'waits for the page to be parsed while it is still loading', () => {
		vi.spyOn( document, 'readyState', 'get' ).mockReturnValue( 'loading' );
		run();
		expect( q( '#annex' ).hidden ).toBe( false );
		document.dispatchEvent( new Event( 'DOMContentLoaded' ) );
		expect( q( '#annex' ).hidden ).toBe( true );
	} );
} );
