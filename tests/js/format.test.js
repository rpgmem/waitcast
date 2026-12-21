import { describe, it, expect } from 'vitest';
import { createRequire } from 'node:module';

const require = createRequire( import.meta.url );
const { format } = require( '../../assets/js/format.js' );

describe( 'format (#689)', () => {
	it( 'fills plain placeholders in order', () => {
		expect( format( 'Ticket %s at desk %d', [ 'G001', 3 ] ) ).toBe( 'Ticket G001 at desk 3' );
		expect( format( 'Ticket %s at desk %d', 'G001', 3 ) ).toBe( 'Ticket G001 at desk 3', 'The values may follow the string.' );
	} );

	it( 'takes a numbered placeholder by its position, as a translation reorders them', () => {
		expect( format( '%2$s, %1$s', [ 'a', 'b' ] ) ).toBe( 'b, a' );
		expect( format( 'Step %1$d of %2$d', 2, 3 ) ).toBe( 'Step 2 of 3' );
		expect( format( '%1$s and %1$s', [ 'x' ] ) ).toBe( 'x and x' );
		expect( format( '%10$s', [ 1, 2, 3, 4, 5, 6, 7, 8, 9, 'ten' ] ) ).toBe( 'ten' );
	} );

	it( 'writes %d as PHP\'s sprintf does', () => {
		expect( format( '%d', [ 4.9 ] ) ).toBe( '4' );
		expect( format( '%d', [ -4.9 ] ) ).toBe( '-4' );
		expect( format( '%d', [ '12' ] ) ).toBe( '12' );
		expect( format( '%d min', [ 'x' ] ) ).toBe( '0 min' );
		expect( format( '%s', [ 4.9 ] ) ).toBe( '4.9' );
	} );

	it( 'pads a width with zeros', () => {
		expect( format( '%1$d h %2$02d', [ 1, 5 ] ) ).toBe( '1 h 05' );
		expect( format( '%03d', [ 1234 ] ) ).toBe( '1234' );
		expect( format( '%02s', [ '7' ] ) ).toBe( '07' );
	} );

	it( 'leaves out a placeholder with no value, never prints it', () => {
		expect( format( '%d and %d', [ 1 ] ) ).toBe( '1 and ' );
		expect( format( '%s', [ null ] ) ).toBe( '' );
		expect( format( '%2$s', [ 'a' ] ) ).toBe( '' );
		expect( format( '%d', [ 0 ] ) ).toBe( '0' );
	} );

	it( 'writes %% as a percent sign, and leaves other signs alone', () => {
		expect( format( '%d%% done', [ 40 ] ) ).toBe( '40% done' );
		expect( format( '100%', [] ) ).toBe( '100%' );
		expect( format( '%x', [ 1 ] ) ).toBe( '%x' );
	} );

	it( 'reads a missing string as empty', () => {
		expect( format( undefined, [ 4 ] ) ).toBe( '' );
		expect( format( null ) ).toBe( '' );
		expect( format( 'plain' ) ).toBe( 'plain' );
	} );
} );
