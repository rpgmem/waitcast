import { describe, it, expect, beforeEach, vi } from 'vitest';
import { createRequire } from 'node:module';

const require = createRequire( import.meta.url );
const { generate, line, init, ALPHABET, LENGTH } = require( '../../assets/js/admin-key.js' );

const CONFIG = {
	constant: 'WAITCAST_ENCRYPTION_KEY',
	strings: { copied: 'Copied.', manual: 'Copy by hand.' },
};

const MARKUP = `
<textarea data-wc-key-line readonly></textarea>
<button type="button" data-wc-key-copy>Copy</button>
<button type="button" data-wc-key-generate>Generate another</button>
<span data-wc-key-note></span>`;

/**
 * A window over the test document with a given clipboard.
 *
 * @param {?Object} clipboard navigator.clipboard, or null for none.
 */
function fakeWindow( clipboard ) {
	return {
		document,
		crypto: globalThis.crypto,
		navigator: clipboard ? { clipboard } : {},
	};
}

function field() {
	return document.querySelector( '[data-wc-key-line]' );
}

function note() {
	return document.querySelector( '[data-wc-key-note]' ).textContent;
}

describe( 'the key', () => {
	it( 'is 48 characters of a 64-character alphabet with nothing PHP would read', () => {
		expect( ALPHABET ).toHaveLength( 64 );
		expect( new Set( ALPHABET ).size ).toBe( 64 );
		expect( ALPHABET ).not.toMatch( /['"\\$]/ );
		const key = generate( globalThis.crypto );
		expect( key ).toHaveLength( LENGTH );
		expect( LENGTH ).toBeGreaterThanOrEqual( 32 );
		expect( key ).toMatch( /^[A-Za-z0-9_-]+$/ );
		expect( generate( globalThis.crypto ) ).not.toBe( key );
	} );

	it( 'takes every character from one random byte, evenly', () => {
		const crypto = { getRandomValues: ( bytes ) => bytes.forEach( ( b, i ) => ( bytes[ i ] = i * 4 + 255 ) ) };
		const key = generate( crypto );
		expect( key.charAt( 0 ) ).toBe( ALPHABET.charAt( 255 & 63 ) );
		expect( key.charAt( 1 ) ).toBe( ALPHABET.charAt( 259 & 255 & 63 ) );
	} );

	it( 'makes a line that pastes into wp-config.php', () => {
		expect( line( 'WAITCAST_ENCRYPTION_KEY', 'abc' ) ).toBe( "define( 'WAITCAST_ENCRYPTION_KEY', 'abc' );" );
	} );
} );

describe( 'the card', () => {
	beforeEach( () => {
		document.body.innerHTML = MARKUP;
	} );

	it( 'fills a line at once and another on request', () => {
		const card = init( fakeWindow( null ), CONFIG );
		const first = field().value;
		expect( first ).toMatch( /^define\( 'WAITCAST_ENCRYPTION_KEY', '[A-Za-z0-9_-]{48}' \);$/ );
		document.querySelector( '[data-wc-key-generate]' ).click();
		expect( field().value ).not.toBe( first );
		expect( typeof card.copy ).toBe( 'function' );
	} );

	it( 'copies through the clipboard', async () => {
		const writeText = vi.fn( () => Promise.resolve() );
		const card = init( fakeWindow( { writeText } ), CONFIG );
		expect( await card.copy() ).toBe( true );
		expect( writeText ).toHaveBeenCalledWith( field().value );
		expect( note() ).toBe( 'Copied.' );
		document.querySelector( '[data-wc-key-generate]' ).click();
		expect( note() ).toBe( '' );
	} );

	it( 'selects the line when the clipboard refuses or is missing', async () => {
		const refused = init( fakeWindow( { writeText: () => Promise.reject( new Error( 'denied' ) ) } ), CONFIG );
		expect( await refused.copy() ).toBe( false );
		expect( note() ).toBe( 'Copy by hand.' );
		expect( document.activeElement ).toBe( field() );

		document.body.innerHTML = MARKUP;
		const none = init( fakeWindow( null ), CONFIG );
		document.querySelector( '[data-wc-key-copy]' ).click();
		expect( await none.copy() ).toBe( false );
		expect( note() ).toBe( 'Copy by hand.' );
	} );

	it( 'does nothing where the card or a random source is missing', () => {
		expect( init( { document, crypto: null, navigator: {} }, CONFIG ) ).toBeNull();
		document.body.innerHTML = '';
		expect( init( fakeWindow( null ), CONFIG ) ).toBeNull();
	} );

	it( 'works without the buttons or the note, and without strings', () => {
		document.body.innerHTML = '<textarea data-wc-key-line></textarea>';
		const card = init( fakeWindow( null ), { constant: 'K' } );
		expect( field().value ).toMatch( /^define\( 'K', / );
		return card.copy().then( ( copied ) => expect( copied ).toBe( false ) );
	} );
} );
