import { describe, it, expect } from 'vitest';
import { createRequire } from 'node:module';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';

const require = createRequire( import.meta.url );
const color = require( '../../assets/js/color.js' );

// The answers `WaitCast\Color` gives; `ColorRuleTest` holds the site to the same file (#693).
const FIXTURE = JSON.parse( readFileSync( resolve( __dirname, '../fixtures/colors.json' ), 'utf8' ) );

describe( 'a colour, in one place (#693)', () => {
	it( 'chooses the same ink as the site on every colour of the shared fixture', () => {
		const entries = Object.entries( FIXTURE.ink );
		expect( entries.length ).toBeGreaterThan( 10 );
		expect( new Set( Object.values( FIXTURE.ink ) ) ).toEqual( new Set( [ '#000000', '#ffffff' ] ) );
		for ( const [ value, ink ] of entries ) {
			expect( color.ink( value ), value ).toBe( ink );
		}
	} );

	it( 'reads a colour as the site stores it, from the shared fixture', () => {
		for ( const [ value, stored ] of Object.entries( FIXTURE.hex ) ) {
			expect( color.hex( value ), JSON.stringify( value ) ).toBe( stored );
		}
		expect( color.hex( null ) ).toBe( '' );
		expect( color.hex( 0x1d4ed8 ) ).toBe( '' );
	} );

	it( 'measures the same contrast as the site on the shared fixture', () => {
		expect( FIXTURE.contrast.length ).toBeGreaterThan( 0 );
		for ( const [ a, b, ratio ] of FIXTURE.contrast ) {
			expect( Math.abs( color.contrast( a, b ) - ratio ), a + ' on ' + b ).toBeLessThan( 0.0001 );
		}
	} );

	it( 'measures contrast from 1 to 21, and its ink always reads at 4.5:1 or above', () => {
		expect( color.contrast( '#000000', '#ffffff' ) ).toBeCloseTo( 21, 5 );
		expect( color.contrast( '#ffffff', '#000000' ) ).toBeCloseTo( 21, 5 );
		expect( color.contrast( '#f5b942', '#f5b942' ) ).toBeCloseTo( 1, 5 );
		let worst = 21;
		for ( let r = 0; r < 256; r += 15 ) {
			for ( let g = 0; g < 256; g += 15 ) {
				for ( let b = 0; b < 256; b += 15 ) {
					const value = '#' + [ r, g, b ].map( ( v ) => v.toString( 16 ).padStart( 2, '0' ) ).join( '' );
					worst = Math.min( worst, color.contrast( value, color.ink( value ) ) );
				}
			}
		}
		expect( worst ).toBeGreaterThanOrEqual( 4.5 );
	} );

	it( 'is WaitCast.color on a page', () => {
		expect( window.WaitCast.color ).toBe( color );
	} );
} );
