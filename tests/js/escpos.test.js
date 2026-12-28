import { describe, it, expect } from 'vitest';
import { createRequire } from 'node:module';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

const require = createRequire( import.meta.url );
const escpos = require( '../../assets/js/escpos.js' );

// The vendored encoder, as the browser runs it: a script that declares one global.
const LIB = require.resolve( '../../libs/js/qrcodegen-1.8.0.min.js' );
const sandbox = {};
vm.runInNewContext( readFileSync( LIB, 'utf8' ), sandbox, { filename: LIB } );
const qrcodegen = sandbox.qrcodegen;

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
	followNote: 'Acompanhe sua senha pelo QR code acima.',
	panelNote: 'Painel no térreo, ao lado da entrada.',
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
		[ 'Unidade Centro', '19/12/2026 14:32', 'Gestante', 'Recursos Humanos', 'Protocolo', 'Acompanhe sua senha pelo QR code acima.', 'Painel no térreo, ao lado da entrada.' ].forEach( ( line ) => {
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
		const bytes = escpos.ticket( TICKET, { width: 80, qr: 'printer', qrcodegen } );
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

	it( 'prints the line about the QR under it only, and the line about the panel after it (#721)', () => {
		const notes = { followNote: 'Follow it above.', panelNote: 'Panel on the ground floor.' };
		const bytes = escpos.ticket( { ...TICKET, ...notes }, { width: 80, qr: 'printer' } );
		const qr = find( bytes, [ GS, 0x28, 0x6b, 0x03, 0x00, 0x31, 0x51, 0x30 ] );
		const follow = find( bytes, ascii( 'Follow it above.' ) );
		const panel = find( bytes, ascii( 'Panel on the ground floor.' ) );
		expect( qr ).not.toBe( -1 );
		expect( follow ).toBeGreaterThan( qr );
		expect( panel ).toBeGreaterThan( follow );

		const bare = escpos.ticket( { code: 'A001', service: 'Protocolo', ...notes }, {} );
		expect( find( bare, ascii( 'Follow it above.' ) ) ).toBe( -1 );
		expect( find( bare, ascii( 'Panel on the ground floor.' ) ) ).not.toBe( -1 );

		const long = 'Painel de chamadas no terreo, ao lado da entrada principal do predio';
		escpos.wrap( long, 32 ).forEach( ( line ) => expect( find( escpos.ticket( { code: 'A001', panelNote: long }, { width: 58 } ), ascii( line ) ) ).not.toBe( -1 ) );
	} );

	it( 'fits 58 mm paper: 32 characters a line, a smaller QR, a smaller code when it would not fit', () => {
		const long = 'Atendimento de protocolo geral da unidade';
		const bytes = escpos.ticket( { ...TICKET, service: long, code: 'RHP 0012345' }, { width: 58, qr: 'printer' } );
		escpos.wrap( long, 32 ).forEach( ( line ) => {
			expect( line.length ).toBeLessThanOrEqual( 32 );
			expect( find( bytes, ascii( line ) ) ).not.toBe( -1 );
		} );
		expect( find( bytes, [ GS, 0x28, 0x6b, 0x03, 0x00, 0x31, 0x43, 5 ] ) ).not.toBe( -1 );
		expect( find( bytes, [ GS, 0x21, 0x11 ] ) ).not.toBe( -1 );
		expect( find( bytes, [ GS, 0x21, 0x22 ] ) ).toBe( -1 );
		expect( escpos.COLUMNS[ 58 ] ).toBe( 32 );
	} );

	it( 'prints the printer\'s QR at the chosen size, or at the paper\'s when none is chosen', () => {
		const module = ( options ) => {
			const bytes = escpos.ticket( TICKET, { qr: 'printer', ...options } );
			const at = find( bytes, [ GS, 0x28, 0x6b, 0x03, 0x00, 0x31, 0x43 ] );
			expect( at ).not.toBe( -1 );
			return bytes[ at + 7 ];
		};
		expect( module( { width: 80, qrSize: 'large' } ) ).toBe( 6 );
		expect( module( { width: 80, qrSize: 'medium' } ) ).toBe( 5 );
		expect( module( { width: 80, qrSize: 'small' } ) ).toBe( 4 );
		expect( module( { width: 58, qrSize: 'large' } ) ).toBe( 6 );
		expect( module( { width: 80 } ) ).toBe( 6 );
		expect( module( { width: 58 } ) ).toBe( 5 );
		expect( module( { width: 80, qrSize: 'huge' } ) ).toBe( 6 );
		expect( module( { width: 80, qrSize: 'toString' } ) ).toBe( 6 );
	} );

	it( 'draws the QR image at the chosen size, each module a square of that many dots', () => {
		const modules = escpos.matrix( TICKET.follow, qrcodegen ).length;
		const across = ( options ) => {
			const bytes = escpos.ticket( TICKET, { width: 80, qrcodegen, ...options } );
			const at = find( bytes, [ GS, 0x76, 0x30, 0x00 ] );
			expect( at ).not.toBe( -1 );
			return bytes[ at + 4 ] | ( bytes[ at + 5 ] << 8 );
		};
		expect( across( { qrSize: 'small' } ) ).toBe( Math.ceil( ( modules * 4 ) / 8 ) );
		expect( across( { qrSize: 'medium' } ) ).toBe( Math.ceil( ( modules * 5 ) / 8 ) );
		expect( across( {} ) ).toBe( Math.ceil( ( modules * 6 ) / 8 ) );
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
		expect( escpos.TEST_QR ).toMatch( /^[A-Za-z -]+$/ );
	} );

	it( 'draws the test QR as large as a real ticket\'s, in the same encoding mode', () => {
		const token = 'Zx9_-aB3cD4eF5gH6iJ7kL8mN9oP0qR1sT2uV3wX4yZ';
		[ 'https://reception.example.org', 'https://deeppink-dog-866880.hostingersite.com', 'https://a.example' ].forEach( ( home ) => {
			const follow = home + '/waitcast/follow/#' + token;
			const real = escpos.matrix( follow, qrcodegen );
			const test = escpos.matrix( escpos.testQr( follow.length ), qrcodegen );
			expect( test.length, follow ).toBe( real.length );
		} );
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

/**
 * The matrix a run of raster commands prints, read back module by module.
 *
 * @param {Uint8Array} bytes  The paper.
 * @param {number}     module The dots a module takes.
 * @return {{rows: boolean[][], bands: number[], across: number}} What it prints.
 */
function unraster( bytes, module ) {
	const dots = [];
	const bands = [];
	let across = 0;
	let end = -1;
	let at = find( bytes, [ GS, 0x76, 0x30, 0x00 ] );
	while ( -1 !== at ) {
		across = bytes[ at + 4 ] | ( bytes[ at + 5 ] << 8 );
		const height = bytes[ at + 6 ] | ( bytes[ at + 7 ] << 8 );
		bands.push( height );
		end = at + 8 + height * across;
		for ( let y = 0; y < height; y++ ) {
			dots.push( Array.from( bytes.slice( at + 8 + y * across, at + 8 + ( y + 1 ) * across ) ) );
		}
		at = find( bytes, [ GS, 0x76, 0x30, 0x00 ], at + 8 + height * across );
	}
	const size = dots.length / module;
	const rows = [];
	for ( let y = 0; y < size; y++ ) {
		const row = [];
		for ( let x = 0; x < size; x++ ) {
			const dot = x * module;
			row.push( 0 !== ( dots[ y * module ][ dot >> 3 ] & ( 0x80 >> ( dot & 7 ) ) ) );
		}
		rows.push( row );
	}
	return { rows, bands, across, dots, end };
}

describe( 'QR as an image', () => {
	const follow = 'https://example.test/waitcast/follow/#' + 'x'.repeat( 43 );

	it( 'prints the matrix the printer would draw, at error correction M, by default', () => {
		const bytes = escpos.ticket( { ...TICKET, follow }, { width: 80, qrcodegen } );
		expect( find( bytes, [ GS, 0x28, 0x6b ] ) ).toBe( -1 );
		const want = qrcodegen.QrCode.encodeText( follow, qrcodegen.QrCode.Ecc.MEDIUM );
		const printed = unraster( bytes, 6 );
		expect( printed.rows.length ).toBe( want.size );
		printed.rows.forEach( ( row, y ) => row.forEach( ( dark, x ) => expect( dark ).toBe( want.getModule( x, y ) ) ) );
		expect( printed.rows ).toEqual( escpos.matrix( follow, qrcodegen ) );
		// A line feed after the image, as after the printer's QR, before the line about it.
		expect( Array.from( bytes.slice( printed.end, printed.end + 1 ) ) ).toEqual( [ 0x0a ] );
	} );

	it( 'draws each module as a square of dots, in bands of 64 rows at most', () => {
		const printed = unraster( escpos.ticket( { ...TICKET, follow }, { width: 80, qrcodegen } ), 6 );
		const size = printed.rows.length * 6;
		expect( printed.across ).toBe( Math.ceil( size / 8 ) );
		expect( printed.bands.reduce( ( a, b ) => a + b, 0 ) ).toBe( size );
		expect( Math.max( ...printed.bands ) ).toBe( 64 );
		for ( let y = 0; y < size; y++ ) {
			expect( printed.dots[ y ] ).toEqual( printed.dots[ y - ( y % 6 ) ] );
		}
	} );

	it( 'is as large as the printer would draw it, and smaller when the line holds fewer dots', () => {
		const big = 'https://example.test/' + 'y'.repeat( 250 );
		const size = escpos.matrix( big, qrcodegen ).length;
		expect( size * 6 ).toBeGreaterThan( 384 );
		const narrow = unraster( escpos.ticket( { ...TICKET, follow: big }, { width: 58, qrcodegen } ), Math.floor( 384 / size ) );
		expect( narrow.dots.length ).toBe( size * Math.floor( 384 / size ) );
		expect( narrow.dots.length ).toBeLessThanOrEqual( 384 );
		expect( unraster( escpos.ticket( { ...TICKET, follow }, { width: 58, qrcodegen } ), 5 ).rows.length ).toBe( escpos.matrix( follow, qrcodegen ).length );
	} );

	it( 'falls back to the printer\'s QR without the encoder, or with a text it cannot draw', () => {
		expect( find( escpos.ticket( TICKET, { width: 80 } ), [ GS, 0x28, 0x6b, 0x04, 0x00, 0x31, 0x41 ] ) ).not.toBe( -1 );
		expect( find( escpos.ticket( { ...TICKET, follow: 'z'.repeat( 3000 ) }, { width: 80, qrcodegen } ), [ GS, 0x28, 0x6b, 0x04, 0x00, 0x31, 0x41 ] ) ).not.toBe( -1 );
		expect( escpos.matrix( 'a', {} ) ).toBeNull();
	} );

	it( 'is the test print\'s QR too', () => {
		const bytes = escpos.test( { ...TICKET, banner: [ 'TESTE' ], length: 80 }, { width: 80, qrcodegen } );
		expect( unraster( bytes, 6 ).rows ).toEqual( escpos.matrix( escpos.testQr( 80 ), qrcodegen ) );
	} );
} );

describe( 'columns and the code page number', () => {
	it( 'wraps at 42 characters on an 80 mm printer that holds 42', () => {
		const long = 'Atendimento de protocolo geral da unidade escola central';
		expect( escpos.wrap( long, 48 )[ 0 ] ).not.toBe( escpos.wrap( long, 42 )[ 0 ] );
		const bytes = escpos.ticket( { ...TICKET, service: long }, { width: 80, columns: 42 } );
		escpos.wrap( long, 42 ).forEach( ( line ) => expect( find( bytes, ascii( line ) ) ).not.toBe( -1 ) );
		expect( find( bytes, ascii( escpos.wrap( long, 48 )[ 0 ] ) ) ).toBe( -1 );
	} );

	it( 'fits the QR image in the 512 dots a 42-column line holds', () => {
		const big = 'https://example.test/' + 'y'.repeat( 700 );
		const size = escpos.matrix( big, qrcodegen ).length;
		expect( size * 6 ).toBeGreaterThan( 512 );
		const printed = unraster( escpos.ticket( { ...TICKET, follow: big }, { width: 80, columns: 42, qrcodegen } ), Math.floor( 512 / size ) );
		expect( printed.dots.length ).toBeLessThanOrEqual( 512 );
		expect( printed.rows ).toEqual( escpos.matrix( big, qrcodegen ) );
	} );

	it( 'takes the paper\'s columns for a count it does not know', () => {
		const long = 'Atendimento de protocolo geral da unidade escola central';
		const bytes = escpos.ticket( { ...TICKET, service: long }, { width: 80, columns: 40 } );
		expect( find( bytes, ascii( escpos.wrap( long, 48 )[ 0 ] ) ) ).not.toBe( -1 );
	} );

	it( 'selects the table by the number the printer gives it, and Epson\'s without one', () => {
		expect( Array.from( escpos.ticket( TICKET, { codepage: 'cp860', number: 16 } ).slice( 0, 5 ) ) ).toEqual( [ ESC, 0x40, ESC, 0x74, 16 ] );
		expect( Array.from( escpos.ticket( TICKET, { codepage: 'cp850', number: 0 } ).slice( 0, 5 ) ) ).toEqual( [ ESC, 0x40, ESC, 0x74, 0 ] );
		[ null, 256, -1, 2.5, '7' ].forEach( ( number ) => {
			expect( Array.from( escpos.ticket( TICKET, { codepage: 'cp850', number } ).slice( 0, 5 ) ), String( number ) ).toEqual( [ ESC, 0x40, ESC, 0x74, 2 ] );
		} );
		expect( find( escpos.ticket( TICKET, { codepage: 'ascii', number: 16 } ), [ ESC, 0x74 ] ) ).toBe( -1 );
	} );
} );

describe( 'printer brands (#610)', () => {
	const GS = 0x1d;

	it( 'switches a Bematech to ESC/POS before the paper and back after the cut', () => {
		const bytes = Array.from( escpos.ticket( TICKET, { profile: 'bematech' } ) );
		expect( bytes.slice( 0, 6 ) ).toEqual( [ GS, 0xf9, 0x20, 0x31, ESC, 0x40 ] );
		expect( bytes.slice( -8 ) ).toEqual( [ GS, 0x56, 0x42, 0x03, GS, 0xf9, 0x1f, 0x31 ] );
		const test = Array.from( escpos.test( { banner: [ 'TEST' ], length: 40, code: 'A100', service: 'S' }, { profile: 'bematech' } ) );
		expect( test.slice( 0, 4 ) ).toEqual( [ GS, 0xf9, 0x20, 0x31 ] );
		expect( test.slice( -4 ) ).toEqual( [ GS, 0xf9, 0x1f, 0x31 ] );
	} );

	it( 'sends plain ESC/POS for every other brand, and for a name it does not know', () => {
		[ undefined, 'generic', 'epson', 'elgin', 'custom', 'toString', '__proto__' ].forEach( ( profile ) => {
			const bytes = escpos.ticket( TICKET, { profile } );
			expect( Array.from( bytes.slice( 0, 2 ) ), String( profile ) ).toEqual( [ ESC, 0x40 ] );
			expect( find( bytes, [ GS, 0xf9 ] ), String( profile ) ).toBe( -1 );
		} );
	} );
} );

describe( 'the table test (#610)', () => {
	const LF = 0x0a;
	const TEST = { title: 'CODE TABLE TEST', label: 'Centro', before: 'Note the line.', after: 'Type the number.', when: '19/12/2026 17:42' };
	const saved = { cp860: 3, cp850: 2 };
	const line = ( n, codepage, mark = n === saved[ codepage ] ) => [ ESC, 0x74, 0, ESC, 0x74, n, ...escpos.encode( ( n < 10 ? ' ' : '' ) + n + '  ', 'ascii' ), ...escpos.encode( escpos.TABLES_SAMPLE, codepage ), ...( mark ? escpos.encode( ' <', 'ascii' ) : [] ), LF ];

	it( 'prints the accents under each table, each after table 0, in the issuer\'s code page', () => {
		const bytes = escpos.tables( TEST, { codepage: 'cp850' } );
		let from = 0;
		for ( let n = 0; n < escpos.TABLE_COUNT; n++ ) {
			const at = find( bytes, line( n, 'cp850' ), from );
			expect( at, String( n ) ).toBeGreaterThan( from - 1 );
			from = at + 1;
		}
		expect( escpos.TABLE_COUNT ).toBe( 20 );
		expect( find( bytes, line( 3, 'cp860', false ) ) ).toBe( -1 );
		expect( find( escpos.tables( TEST, {} ), line( 3, 'cp860' ) ) ).toBeGreaterThan( 0 );
		expect( find( escpos.tables( TEST, { codepage: 'ascii' } ), line( 3, 'cp860' ) ) ).toBeGreaterThan( 0 );
	} );

	it( 'says what the issuer prints with now and marks that line, so a right line only needs confirming', () => {
		const SAVED = { ...TEST, saved: 'Saved now: table %1$s, brand %2$s. If line %1$s prints right, keep it.', brand: 'Elgin' };
		const usual = escpos.tables( SAVED, { codepage: 'cp860' } );
		expect( find( usual, escpos.encode( 'Saved now: table 3, brand Elgin.', 'ascii' ) ) ).toBeGreaterThan( 0 );
		expect( find( usual, escpos.encode( 'If line 3', 'ascii' ) ) ).toBeGreaterThan( 0 );
		expect( find( usual, line( 3, 'cp860', true ) ) ).toBeGreaterThan( 0 );
		expect( find( usual, line( 16, 'cp860', false ) ) ).toBeGreaterThan( 0 );

		const own = escpos.tables( SAVED, { codepage: 'cp860', number: 16 } );
		expect( find( own, escpos.encode( 'Saved now: table 16, brand Elgin.', 'ascii' ) ) ).toBeGreaterThan( 0 );
		expect( find( own, line( 16, 'cp860', true ) ) ).toBeGreaterThan( 0 );
		expect( find( own, line( 3, 'cp860', false ) ) ).toBeGreaterThan( 0, 'only the saved line is marked' );
		expect( find( escpos.tables( { ...SAVED, brand: '' }, {} ), escpos.encode( 'brand -.', 'ascii' ) ) ).toBeGreaterThan( 0 );
		expect( find( escpos.tables( TEST, {} ), escpos.encode( 'Saved now', 'ascii' ) ) ).toBe( -1 );
	} );

	it( 'writes its words in ASCII and returns to table 0 after the lines', () => {
		const bytes = Array.from( escpos.tables( { ...TEST, after: 'Número' }, { codepage: 'cp860' } ) );
		expect( bytes.slice( 0, 2 ) ).toEqual( [ ESC, 0x40 ] );
		expect( bytes[ 2 ] ).not.toBe( 0x74 );
		expect( find( Uint8Array.from( bytes ), escpos.encode( 'Numero', 'ascii' ) ) ).toBeGreaterThan( 0 );
		const last = find( Uint8Array.from( bytes ), line( 19, 'cp860' ) ) + line( 19, 'cp860' ).length;
		expect( bytes.slice( last, last + 3 ) ).toEqual( [ ESC, 0x74, 0 ] );
		expect( find( Uint8Array.from( bytes ), escpos.encode( 'CP860', 'ascii' ) ) ).toBeGreaterThan( 0 );
		expect( find( Uint8Array.from( bytes ), escpos.encode( 'Centro - CP860', 'ascii' ) ) ).toBeGreaterThan( 0 );
		expect( find( Uint8Array.from( bytes ), escpos.encode( '19/12/2026 17:42', 'ascii' ) ) ).toBeGreaterThan( 0 );
		expect( bytes.slice( -4 ) ).toEqual( [ GS, 0x56, 0x42, 0x03 ] );
		expect( find( escpos.tables( { title: 'T' }, { codepage: 'cp860' } ), escpos.encode( 'CP860', 'ascii' ) ) ).toBeGreaterThan( 0 );
	} );

	it( 'wraps a Bematech in its mode switch like every other paper', () => {
		const bytes = Array.from( escpos.tables( TEST, { profile: 'bematech' } ) );
		expect( bytes.slice( 0, 4 ) ).toEqual( [ GS, 0xf9, 0x20, 0x31 ] );
		expect( bytes.slice( -4 ) ).toEqual( [ GS, 0xf9, 0x1f, 0x31 ] );
	} );
} );
