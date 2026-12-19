import { describe, it, expect, beforeEach } from 'vitest';
import { createRequire } from 'node:module';

const require = createRequire( import.meta.url );
const { init } = require( '../../assets/js/admin-printer-profile.js' );

const PROFILES = {
	generic: { qr: 'image', columns: 0, number: '' },
	epson: { qr: 'printer', columns: 0, number: '' },
	bematech: { qr: 'image', columns: 0, number: '' },
};

const q = ( selector ) => document.querySelector( selector );

function radio( name, value ) {
	return q( 'input[name="' + name + '"][value="' + value + '"]' );
}

function choose( value ) {
	q( '#profile' ).value = value;
	q( '#profile' ).dispatchEvent( new Event( 'change', { bubbles: true } ) );
}

function pick( name, value ) {
	radio( name, value ).checked = true;
	radio( name, value ).dispatchEvent( new Event( 'change', { bubbles: true } ) );
}

function markup( profile, qr, columns, number, suggest ) {
	const option = ( id ) => `<option value="${ id }" ${ id === profile ? 'selected' : '' }>${ id }</option>`;
	const box = ( name, value, on ) => `<input type="radio" name="${ name }" value="${ value }" ${ on ? 'checked' : '' }>`;
	document.body.innerHTML = `
		<form id="waitcast-issuer">
			<div data-wc-printer-profiles='${ JSON.stringify( PROFILES ) }'>
				<select id="profile" name="print_profile">${ [ 'generic', 'epson', 'bematech', 'custom' ].map( option ).join( '' ) }</select>
				<span data-wc-printer-adjusted hidden>adjusted</span>
			</div>
			${ suggest ? `<div data-wc-printer-suggestion><button type="button" data-wc-printer-suggest="${ suggest }">Use</button></div>` : '' }
			<input name="print_codepage_number" value="${ number }">
			${ [ 0, 48, 42, 32 ].map( ( c ) => box( 'print_columns', c, c === columns ) ).join( '' ) }
			${ box( 'print_qr', 'image', 'image' === qr ) }${ box( 'print_qr', 'printer', 'printer' === qr ) }
		</form>`;
}

describe( 'the printer brand (#610)', () => {
	beforeEach( () => markup( 'generic', 'image', 0, '', '' ) );

	it( 'fills the three fields with the brand chosen, and Custom changes none', () => {
		pick( 'print_columns', '42' );
		q( '[name="print_codepage_number"]' ).value = '16';
		init( window );
		choose( 'epson' );
		expect( radio( 'print_qr', 'printer' ).checked ).toBe( true );
		expect( radio( 'print_columns', '0' ).checked ).toBe( true );
		expect( q( '[name="print_codepage_number"]' ).value ).toBe( '' );
		expect( q( '[data-wc-printer-adjusted]' ).hidden ).toBe( true );
		pick( 'print_qr', 'image' );
		choose( 'custom' );
		expect( radio( 'print_qr', 'image' ).checked ).toBe( true );
		expect( q( '[data-wc-printer-adjusted]' ).hidden ).toBe( true );
	} );

	it( 'marks a brand adjusted while any of its fields differs, and keeps the brand', () => {
		const control = init( window );
		expect( control.adjusted() ).toBe( false );
		pick( 'print_qr', 'printer' );
		expect( q( '[data-wc-printer-adjusted]' ).hidden ).toBe( false );
		expect( q( '#profile' ).value ).toBe( 'generic' );
		pick( 'print_qr', 'image' );
		expect( q( '[data-wc-printer-adjusted]' ).hidden ).toBe( true );
		pick( 'print_columns', '32' );
		expect( control.adjusted() ).toBe( true );
		pick( 'print_columns', '0' );
		const number = q( '[name="print_codepage_number"]' );
		number.value = ' 3 ';
		number.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		expect( q( '[data-wc-printer-adjusted]' ).hidden ).toBe( false );
		number.value = ' ';
		number.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		expect( q( '[data-wc-printer-adjusted]' ).hidden ).toBe( true );
	} );

	it( 'shows the mark for what the server rendered', () => {
		markup( 'epson', 'image', 0, '', '' );
		init( window );
		expect( q( '[data-wc-printer-adjusted]' ).hidden ).toBe( false );
	} );

	it( 'applies a suggestion only in the form, and tells the form it changed', () => {
		markup( 'generic', 'image', 0, '', 'epson' );
		init( window );
		let told = 0;
		q( 'form' ).addEventListener( 'input', () => told++ );
		q( '[data-wc-printer-suggest]' ).click();
		expect( q( '#profile' ).value ).toBe( 'epson' );
		expect( radio( 'print_qr', 'printer' ).checked ).toBe( true );
		expect( q( '[data-wc-printer-suggestion]' ).hidden ).toBe( true );
		expect( told ).toBe( 1 );
		expect( document.activeElement ).toBe( q( '#profile' ) );
	} );

	it( 'ignores a suggestion of a brand it does not know', () => {
		markup( 'generic', 'image', 0, '', 'daruma' );
		init( window );
		q( '[data-wc-printer-suggest]' ).click();
		expect( q( '#profile' ).value ).toBe( 'generic' );
		expect( q( '[data-wc-printer-suggestion]' ).hidden ).toBe( false );
	} );

	it( 'does nothing without the field, and reads broken values as none', () => {
		document.body.innerHTML = '<form></form>';
		expect( init( window ) ).toBeNull();
		markup( 'generic', 'printer', 0, '', '' );
		q( '[data-wc-printer-profiles]' ).setAttribute( 'data-wc-printer-profiles', '{broken' );
		const control = init( window );
		expect( control.adjusted() ).toBe( false );
		choose( 'epson' );
		expect( radio( 'print_qr', 'printer' ).checked ).toBe( true );
	} );
} );
