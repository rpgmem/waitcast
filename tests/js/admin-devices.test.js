import { describe, it, expect, beforeEach, vi } from 'vitest';
import { createRequire } from 'node:module';

const require = createRequire( import.meta.url );
const { init } = require( '../../assets/js/admin-devices.js' );

const URL = 'https://example.test/waitcast/device/?code=ABCD2345';

function card( url = URL ) {
	document.body.innerHTML = `<section data-wc-pair data-wc-pair-url="${ url }"><div data-wc-pair-qr></div></section>`;
}

function slot() {
	return document.querySelector( '[data-wc-pair-qr]' );
}

describe( 'the pairing QR', () => {
	beforeEach( () => {
		document.body.innerHTML = '';
	} );

	it( 'draws the QR of the address the card names', () => {
		card();
		const svg = document.createElementNS( 'http://www.w3.org/2000/svg', 'svg' );
		const qr = vi.fn( () => svg );
		expect( init( { document, WaitCast: { qr } } ) ).toBe( true );
		expect( qr ).toHaveBeenCalledWith( URL, document );
		expect( slot().firstChild ).toBe( svg );
		expect( slot().hidden ).toBe( false );
	} );

	it( 'hides the slot when the encoder is missing', () => {
		card();
		expect( init( { document } ) ).toBe( false );
		expect( slot().hidden ).toBe( true );
	} );

	it( 'hides the slot when the encoder cannot draw the text', () => {
		card();
		expect( init( { document, WaitCast: { qr: () => null } } ) ).toBe( false );
		expect( slot().hidden ).toBe( true );
	} );

	it( 'does nothing on a screen with no code', () => {
		const qr = vi.fn();
		expect( init( { document, WaitCast: { qr } } ) ).toBe( false );
		expect( qr ).not.toHaveBeenCalled();
	} );

	it( 'draws nothing for a card without an address', () => {
		card( '' );
		const qr = vi.fn();
		expect( init( { document, WaitCast: { qr } } ) ).toBe( false );
		expect( qr ).not.toHaveBeenCalled();
	} );
} );
