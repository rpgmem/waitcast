import { describe, it, expect, beforeEach, vi, afterEach } from 'vitest';
import { createRequire } from 'node:module';
import { readFileSync } from 'node:fs';
import { runInThisContext } from 'node:vm';
import { resolve } from 'node:path';

const require = createRequire( import.meta.url );
const { init } = require( '../../assets/js/admin-toggle.js' );

const q = ( selector ) => document.querySelector( selector );

function flip( checked ) {
	const box = q( '#close' );
	box.checked = checked;
	box.dispatchEvent( new Event( 'change', { bubbles: true } ) );
}

describe( 'a setting shown by a toggle (#356)', () => {
	beforeEach( () => {
		document.body.innerHTML = `
			<label class="wc-toggle"><input id="close" type="checkbox" value="1"></label>
			<fieldset data-wc-shown-by="close" hidden><input type="radio" name="rule" value="last" checked></fieldset>
			<p data-wc-shown-by="close" hidden>Note</p>
			<p data-wc-shown-by="missing">Kept</p>`;
	} );

	it( 'follows the toggle both ways, and leaves alone what names no checkbox', () => {
		expect( init( window ) ).toBe( 1 );
		expect( q( 'fieldset' ).hidden ).toBe( true );
		flip( true );
		expect( q( 'fieldset' ).hidden ).toBe( false );
		expect( q( 'p' ).hidden ).toBe( false );
		flip( false );
		expect( q( 'fieldset' ).hidden ).toBe( true );
		expect( q( '[data-wc-shown-by="missing"]' ).hidden ).toBe( false );
	} );

	it( 'corrects what the server rendered from the toggle\'s state', () => {
		q( '#close' ).checked = true;
		init( window );
		expect( q( 'fieldset' ).hidden ).toBe( false );
	} );

	it( 'still posts a hidden field', () => {
		init( window );
		expect( q( 'input[name="rule"]' ).disabled ).toBe( false );
	} );
} );

describe( 'a setting shown by a select (#376)', () => {
	beforeEach( () => {
		document.body.innerHTML = `
			<select id="purpose"><option value="queue">Queue</option><option value="access">Access</option><option value="queue_access">Both</option></select>
			<div data-wc-shown-by="purpose" data-wc-shown-for="queue queue_access"><select name="mode"></select></div>
			<p data-wc-shown-by="purpose">Never</p>`;
	} );

	function pick( value ) {
		const select = q( '#purpose' );
		select.value = value;
		select.dispatchEvent( new Event( 'change', { bubbles: true } ) );
	}

	it( 'shows only for the values it names', () => {
		expect( init( window ) ).toBe( 1 );
		expect( q( 'div' ).hidden ).toBe( false );
		pick( 'access' );
		expect( q( 'div' ).hidden ).toBe( true );
		pick( 'queue_access' );
		expect( q( 'div' ).hidden ).toBe( false );
		expect( q( 'p' ).hidden ).toBe( true, 'an element naming no value never shows' );
	} );
} );

describe( 'what the script leaves alone', () => {
	it( 'follows a toggle named twice once, and ignores a control that is neither a checkbox nor a select', () => {
		document.body.innerHTML = `
			<input id="close" type="checkbox">
			<p data-wc-shown-by="close" hidden>One</p>
			<p data-wc-shown-by="close" hidden>Two</p>
			<input id="name" type="text">
			<p data-wc-shown-by="name">Kept</p>`;
		expect( init( window ) ).toBe( 1 );
		expect( q( '[data-wc-shown-by="name"]' ).hidden ).toBe( false );
	} );
} );

describe( 'the browser boot', () => {
	const file = resolve( process.cwd(), 'assets/js/admin-toggle.js' );
	const run = () => runInThisContext( readFileSync( file, 'utf8' ), { filename: file } );

	beforeEach( () => {
		document.body.innerHTML = `
			<input id="close" type="checkbox" checked>
			<p data-wc-shown-by="close" hidden>Note</p>`;
	} );

	afterEach( () => {
		vi.restoreAllMocks();
	} );

	it( 'applies the toggles at once on a parsed page', () => {
		run();
		expect( q( 'p' ).hidden ).toBe( false );
	} );

	it( 'waits for the page to be parsed while it is still loading', () => {
		vi.spyOn( document, 'readyState', 'get' ).mockReturnValue( 'loading' );
		run();
		expect( q( 'p' ).hidden ).toBe( true );
		document.dispatchEvent( new Event( 'DOMContentLoaded' ) );
		expect( q( 'p' ).hidden ).toBe( false );
	} );
} );
