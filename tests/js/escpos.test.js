import { describe, it, expect } from 'vitest';
import { createRequire } from 'node:module';

const require = createRequire( import.meta.url );
const escpos = require( '../../assets/js/escpos.js' );

const ESC = 0x1b;
const GS = 0x1d;

/**
 * Where a run of bytes starts inside another, or -1.
 *
 * @param {Uint8Array} bytes  The bytes.
 * @param {number[]}   needle The run.
 * @param {number}     [from] Where to start looking.
 * @return {number} The index.
 */
function find( bytes, needle, from = 0 ) {
	for ( let i = from; i <= bytes.length - needle.length; i++ ) {
		let j = 0;
		while ( j < needle.length && bytes[ i + j ] === needle[ j ] ) {
			j++;
		}
		if ( j === needle.length ) {
			return i;
		}
	}
	return -1;
}

function count( bytes, needle ) {
	let n = 0;
	let at = find( bytes, needle );
	while ( -1 !== at ) {
		n++;
		at = find( bytes, needle, at + 1 );
	}
	return n;
}

function ascii( text ) {
	return Array.from( text, ( ch ) => ch.charCodeAt( 0 ) );
}

const TICKET = {
	header: [ 'SECRETARIA DE EDUCAÇÃO', 'Unidade Centro' ],
	when: '19/12/2026 14:32',
	level: 'Gestante',
	code: 'RH 012',
	sector: 'Recursos Humanos',
	place: '2º andar, sala 3',
	service: 'Protocolo',
	follow: 'https://example.test/waitcast/follow/#abc',
	advice: 'Fique atento ao painel.',
};

describe( 'encode', () => {
	it( 'keeps ASCII and draws Portuguese letters in code page 860', () => {
		expect( escpos.encode( 'Ab 1', 'cp860' ) ).toEqual( [ 0x41, 0x62, 0x20, 0x31 ] );
		expect( escpos.encode( 'çÇãÃõéêáúóº', 'cp860' ) ).toEqual( [ 0x87, 0x80, 0x84, 0x8e, 0x94, 0x82, 0x88, 0xa0, 0xa3, 0xa2, 0xa7 ] );
	} );

	it( 'draws the same letters in code page 850, where they sit elsewhere', () => {
		expect( escpos.encode( 'çÇãÃõéêáúóºÊ', 'cp850' ) ).toEqual( [ 0x87, 0x80, 0xc6, 0xc7, 0xe4, 0x82, 0x88, 0xa0, 0xa3, 0xa2, 0xa7, 0xd2 ] );
	} );

	it( 'drops the accents without code page 860, and prints ? for what neither draws', () => {
		expect( escpos.encode( 'Ação', 'ascii' ) ).toEqual( ascii( 'Acao' ) );
		expect( escpos.encode( '€', 'cp860' ) ).toEqual( [ 0x3f ] );
		expect( escpos.encode( 'º', 'ascii' ) ).toEqual( [ 0x3f ] );
	} );

	it( 'leaves out control characters, which a printer would read as commands', () => {
		expect( escpos.encode( 'a\x1b@\nb\x7f', 'cp860' ) ).toEqual( ascii( 'a@b' ) );
	} );
} );

describe( 'wrap', () => {
	it( 'cuts at spaces and splits a word longer than the line', () => {
		expect( escpos.wrap( 'one two three', 7 ) ).toEqual( [ 'one two', 'three' ] );
		expect( escpos.wrap( 'abcdefghij x', 4 ) ).toEqual( [ 'abcd', 'efgh', 'ij x' ] );
		expect( escpos.wrap( 'a b', 3 ) ).toEqual( [ 'a b' ] );
		expect( escpos.wrap( '   ', 10 ) ).toEqual( [] );
	} );
} );

describe( 'ticket', () => {
	it( 'starts the printer clean, in code page 860, and ends with a cut', () => {
		const bytes = escpos.ticket( TICKET, { width: 80 } );
		expect( Array.from( bytes.slice( 0, 5 ) ) ).toEqual( [ ESC, 0x40, ESC, 0x74, 3 ] );
		expect( Array.from( bytes.slice( -4 ) ) ).toEqual( [ GS, 0x56, 0x42, 0x03 ] );
	} );

	it( 'prints every line of the paper, the code in large type', () => {
		const bytes = escpos.ticket( TICKET, { width: 80 } );
		[ 'Unidade Centro', '19/12/2026 14:32', 'Gestante', 'Recursos Humanos', 'Protocolo', 'Fique atento ao painel.' ].forEach( ( line ) => {
			expect( find( bytes, escpos.encode( line, 'cp860' ) ), line ).not.toBe( -1 );
		} );
		expect( find( bytes, escpos.encode( 'SECRETARIA DE EDUCAÇÃO', 'cp860' ) ) ).not.toBe( -1 );
		expect( find( bytes, escpos.encode( '2º andar, sala 3', 'cp860' ) ) ).not.toBe( -1 );
		const code = find( bytes, ascii( 'RH 012' ) );
		const big = find( bytes, [ GS, 0x21, 0x22 ] );
		expect( big ).not.toBe( -1 );
		expect( big ).toBeLessThan( code );
		expect( find( bytes, [ GS, 0x21, 0x00 ], code ) ).not.toBe( -1 );
	} );

	it( 'has the printer draw the follow QR, model 2 with medium correction', () => {
		const bytes = escpos.ticket( TICKET, { width: 80 } );
		const length = TICKET.follow.length + 3;
		expect( find( bytes, [ GS, 0x28, 0x6b, 0x04, 0x00, 0x31, 0x41, 0x32, 0x00 ] ) ).not.toBe( -1 );
		expect( find( bytes, [ GS, 0x28, 0x6b, 0x03, 0x00, 0x31, 0x43, 6 ] ) ).not.toBe( -1 );
		expect( find( bytes, [ GS, 0x28, 0x6b, 0x03, 0x00, 0x31, 0x45, 0x31 ] ) ).not.toBe( -1 );
		const store = find( bytes, [ GS, 0x28, 0x6b, length & 0xff, length >> 8, 0x31, 0x50, 0x30 ] );
		expect( store ).not.toBe( -1 );
		expect( Array.from( bytes.slice( store + 8, store + 8 + TICKET.follow.length ) ) ).toEqual( ascii( TICKET.follow ) );
		expect( find( bytes, [ GS, 0x28, 0x6b, 0x03, 0x00, 0x31, 0x51, 0x30 ], store ) ).not.toBe( -1 );
	} );

	it( 'never prints a name or the wait, which it is not given', () => {
		const bytes = escpos.ticket( { ...TICKET, name: 'Maria Souza', ahead: 4 }, { width: 80 } );
		expect( find( bytes, ascii( 'Maria' ) ) ).toBe( -1 );
	} );

	it( 'leaves out the QR without a follow address, and empty lines', () => {
		const bytes = escpos.ticket( { code: 'A001', service: 'Protocolo' }, {} );
		expect( find( bytes, [ GS, 0x28, 0x6b ] ) ).toBe( -1 );
		expect( find( bytes, ascii( 'A001' ) ) ).not.toBe( -1 );
	} );

	it( 'fits 58 mm paper: 32 characters a line, a smaller QR, a smaller code when it would not fit', () => {
		const long = 'Atendimento de protocolo geral da unidade';
		const bytes = escpos.ticket( { ...TICKET, service: long, code: 'RHP 0012345' }, { width: 58 } );
		escpos.wrap( long, 32 ).forEach( ( line ) => {
			expect( line.length ).toBeLessThanOrEqual( 32 );
			expect( find( bytes, ascii( line ) ) ).not.toBe( -1 );
		} );
		expect( find( bytes, [ GS, 0x28, 0x6b, 0x03, 0x00, 0x31, 0x43, 5 ] ) ).not.toBe( -1 );
		expect( find( bytes, [ GS, 0x21, 0x11 ] ) ).not.toBe( -1 );
		expect( find( bytes, [ GS, 0x21, 0x22 ] ) ).toBe( -1 );
		expect( escpos.COLUMNS[ 58 ] ).toBe( 32 );
	} );

	it( 'selects code page 850 when the issuer names it, and 860 for a name it does not know', () => {
		expect( Array.from( escpos.ticket( TICKET, { codepage: 'cp850' } ).slice( 0, 5 ) ) ).toEqual( [ ESC, 0x40, ESC, 0x74, 2 ] );
		expect( find( escpos.ticket( TICKET, { codepage: 'cp850' } ), [ 0x45, 0x44, 0x55, 0x43, 0x41, 0x80, 0xc7, 0x4f ] ) ).not.toBe( -1 );
		expect( Array.from( escpos.ticket( TICKET, { codepage: 'toString' } ).slice( 0, 5 ) ) ).toEqual( [ ESC, 0x40, ESC, 0x74, 3 ] );
	} );

	it( 'selects no code page for a printer without 860, and drops the accents', () => {
		const bytes = escpos.ticket( TICKET, { codepage: 'ascii' } );
		expect( find( bytes, [ ESC, 0x74 ] ) ).toBe( -1 );
		expect( find( bytes, ascii( 'SECRETARIA DE EDUCACAO' ) ) ).not.toBe( -1 );
	} );
} );

describe( 'test print', () => {
	it( 'makes the code from the prefix, the last digit of the hour and the minutes', () => {
		expect( escpos.testCode( 'RH ', 14, 32 ) ).toBe( 'RH 432' );
		expect( escpos.testCode( 'A', 9, 5 ) ).toBe( 'A905' );
		expect( escpos.testCode( '', 20, 0 ) ).toBe( '000' );
	} );

	it( 'fills the QR to the length of a follow address with text that opens nothing', () => {
		const qr = escpos.testQr( 100 );
		expect( qr ).toHaveLength( 100 );
		expect( qr.startsWith( escpos.TEST_QR + ' ' + escpos.TEST_QR ) ).toBe( true );
		expect( escpos.testQr( 5 ) ).toBe( escpos.TEST_QR );
		expect( escpos.TEST_QR ).toMatch( /^[A-Z -]+$/ );
	} );

	it( 'prints the banner at the top and the bottom, around a ticket\'s paper', () => {
		const bytes = escpos.test( { ...TICKET, follow: 'https://ignored.test/', banner: [ '*** TEST PRINT ***', 'Not a valid ticket' ], length: 80 }, { width: 58 } );
		expect( count( bytes, ascii( '*** TEST PRINT ***' ) ) ).toBe( 2 );
		expect( count( bytes, ascii( 'Not a valid ticket' ) ) ).toBe( 2 );
		const first = find( bytes, ascii( '*** TEST PRINT ***' ) );
		const code = find( bytes, ascii( 'RH 012' ) );
		expect( first ).toBeLessThan( code );
		expect( find( bytes, ascii( '*** TEST PRINT ***' ), code ) ).not.toBe( -1 );
		const store = find( bytes, [ GS, 0x28, 0x6b, 83, 0, 0x31, 0x50, 0x30 ] );
		expect( store ).not.toBe( -1 );
		expect( Array.from( bytes.slice( store + 8, store + 88 ) ) ).toEqual( ascii( escpos.testQr( 80 ) ) );
		expect( find( bytes, ascii( 'ignored' ) ) ).toBe( -1 );
		expect( Array.from( bytes.slice( -4 ) ) ).toEqual( [ GS, 0x56, 0x42, 0x03 ] );
	} );
} );
