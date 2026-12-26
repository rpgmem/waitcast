import { describe, it, expect, afterEach } from 'vitest';
import { createRequire } from 'node:module';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

const require = createRequire( import.meta.url );
const LIB = require.resolve( '../../libs/js/qrcodegen-1.8.0.min.js' );
const QR = require.resolve( '../../assets/js/qr.js' );

// The vendored encoder, as the browser runs it: a script that declares one global.
const sandbox = {};
vm.runInNewContext( readFileSync( LIB, 'utf8' ), sandbox, { filename: LIB } );
const lib = sandbox.qrcodegen;
const { draw } = require( QR );

const ADDRESS = 'https://example.org/waitcast/follow/#abcdefghijABCDEFGHIJ0123456789_-abcdefghijk';

describe( 'follow QR', () => {
	afterEach( () => {
		delete window.WaitCast;
		delete window.qrcodegen;
	} );

	it( 'draws the address as an SVG whose modules are the encoder\'s, with a quiet zone', () => {
		const svg = draw( lib, ADDRESS, document );
		const code = lib.QrCode.encodeText( ADDRESS, lib.QrCode.Ecc.MEDIUM );
		const size = code.size + 8;
		expect( svg.namespaceURI ).toBe( 'http://www.w3.org/2000/svg' );
		expect( svg.getAttribute( 'viewBox' ) ).toBe( `0 0 ${ size } ${ size }` );
		expect( svg.getAttribute( 'aria-hidden' ) ).toBe( 'true' );
		expect( svg.querySelector( 'rect' ).getAttribute( 'fill' ) ).toBe( '#fff' );

		let dark = 0;
		for ( let y = 0; y < code.size; y++ ) {
			for ( let x = 0; x < code.size; x++ ) {
				dark += code.getModule( x, y ) ? 1 : 0;
			}
		}
		const d = svg.querySelector( 'path' ).getAttribute( 'd' );
		expect( d.match( /M/g ) ).toHaveLength( dark );
		expect( d.startsWith( 'M4 4h1v1h-1z' ) ).toBe( true );
		expect( code.errorCorrectionLevel ).toBe( lib.QrCode.Ecc.MEDIUM );
	} );

	it( 'gives null without the encoder, without a text, or when the text does not fit', () => {
		expect( draw( null, ADDRESS, document ) ).toBeNull();
		expect( draw( {}, ADDRESS, document ) ).toBeNull();
		expect( draw( lib, '', document ) ).toBeNull();
		expect( draw( lib, 'x'.repeat( 4000 ), document ) ).toBeNull();
	} );

	it( 'publishes WaitCast.qr over the global encoder, beside what WaitCast already holds', () => {
		window.WaitCast = { device: { kept: true } };
		window.qrcodegen = lib;
		vm.runInThisContext( readFileSync( QR, 'utf8' ), { filename: QR } );
		expect( window.WaitCast.device.kept ).toBe( true );
		expect( window.WaitCast.qr( ADDRESS ).tagName.toLowerCase() ).toBe( 'svg' );
		delete window.qrcodegen;
		expect( window.WaitCast.qr( ADDRESS ) ).toBeNull();
	} );
} );
