import { describe, expect, it } from 'vitest';

const { digits, kind, shape } = require( '../../assets/js/document.js' );

// The same cases as tests/Unit/DocumentParityTest.php reads from Capture::kind().
const CASES = require( '../fixtures/document-cases.json' );

describe( 'WaitCast.document (#795, #797)', () => {
	it.each( CASES )( 'reads %s as %j, as the site does', ( value, expected ) => {
		expect( kind( value ) ).toBe( expected );
	} );

	it( 'reads a CPF or RF written with its punctuation', () => {
		expect( kind( '123.456.789-09' ) ).toBe( 'cpf' );
		expect( kind( '518.178-0' ) ).toBe( 'rf' );
		expect( digits( '123.456.789-09' ) ).toBe( '12345678909' );
		expect( digits( null ) ).toBe( '' );
	} );

	it.each( [
		[ '', '' ],
		[ '123', '123' ],
		[ '1234', '123.4' ],
		[ '123456', '123.456' ],
		[ '1234567', '123.456-7' ],
		[ '12345678', '123.456.78' ],
		[ '123456789', '123.456.789' ],
		[ '1234567890', '123.456.789-0' ],
		[ '12345678909', '123.456.789-09' ],
		[ '123456789099', '123.456.789-09' ],
		[ '123.456-7', '123.456-7' ],
		[ 'a1b2c3d4', '123.4' ],
	] )( 'writes %j as %j while it is typed', ( typed, expected ) => {
		expect( shape( typed ) ).toBe( expected );
	} );
} );
