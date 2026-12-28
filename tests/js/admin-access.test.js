import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest';
import { createRequire } from 'node:module';

const require = createRequire( import.meta.url );
const { init, reveal, account } = require( '../../assets/js/admin-access.js' );

function screen() {
	document.body.innerHTML = `
		<p data-wc-access-error data-wc-failed="Not revealed." data-wc-photo-alt="Photo" data-wc-link-label="Link to that account" hidden></p>
		<p data-wc-access-done data-wc-created="Created." data-wc-linked="Linked." hidden></p>
		<table><tbody>
			<tr data-wc-visitor="7">
				<td data-wc-field="name">Maria S.</td>
				<td data-wc-field="document">***.***.***-**</td>
				<td data-wc-field="email">***@***</td>
				<td data-wc-field="photo">Yes</td>
				<td data-wc-field="account">Linked</td>
				<td><button type="button" data-wc-reveal="7">Reveal</button><button type="button" data-wc-account="7"><span>Create user</span></button></td>
			</tr>
		</tbody></table>`;
}

const field = ( key ) => document.querySelector( `[data-wc-field="${ key }"]` );
const button = () => document.querySelector( '[data-wc-reveal]' );
const box = () => document.querySelector( '[data-wc-access-error]' );
const create = () => document.querySelector( '[data-wc-account]' );
const said = () => document.querySelector( '[data-wc-access-done]' );
const answer = ( ok, body ) => vi.fn( () => Promise.resolve( { ok, json: () => Promise.resolve( body ) } ) );

describe( 'the search by CPF or RF (#795)', () => {
	it( 'writes the CPF or RF as it is typed', () => {
		screen();
		document.body.insertAdjacentHTML( 'afterbegin', '<input type="search" name="document" data-wc-access-document>' );
		init( window );
		const search = document.querySelector( '[data-wc-access-document]' );
		search.value = '12345678909';
		search.dispatchEvent( new Event( 'input' ) );
		expect( search.value ).toBe( '123.456.789-09' );
	} );
} );

describe( 'the Reveal button', () => {
	beforeEach( () => {
		screen();
		window.waitcastAccess = { root: '/wp-json/waitcast/v1/access/visitors/', nonce: 'n' };
	} );

	afterEach( () => {
		delete window.fetch;
		delete window.waitcastAccess;
	} );

	it( 'posts with the nonce and fills the row', async () => {
		window.fetch = answer( true, { name: 'Maria Silva', document: '123.456.789-09', email: 'm@example.org', photo: 'data:image/jpeg;base64,AAAA', account: 'Maria' } );
		expect( await reveal( window, button() ) ).toBe( true );
		expect( window.fetch ).toHaveBeenCalledWith( '/wp-json/waitcast/v1/access/visitors/7/reveal?_locale=user', expect.objectContaining( { method: 'POST', headers: { Accept: 'application/json', 'X-WP-Nonce': 'n' } } ) );
		expect( field( 'name' ).textContent ).toBe( 'Maria Silva' );
		expect( field( 'document' ).textContent ).toBe( '123.456.789-09' );
		expect( field( 'email' ).textContent ).toBe( 'm@example.org' );
		expect( field( 'account' ).textContent ).toBe( 'Maria' );
		const img = field( 'photo' ).querySelector( 'img' );
		expect( img.getAttribute( 'src' ) ).toBe( 'data:image/jpeg;base64,AAAA' );
		expect( img.alt ).toBe( 'Photo' );
		expect( button().hidden ).toBe( true );
		expect( box().hidden ).toBe( true );
	} );

	it( 'keeps a mask where the answer is empty and never draws another kind of image', async () => {
		window.fetch = answer( true, { name: 'Maria Silva', document: '', email: '', photo: 'javascript:alert(1)', account: '' } );
		await reveal( window, button() );
		expect( field( 'email' ).textContent ).toBe( '***@***' );
		expect( field( 'account' ).textContent ).toBe( 'Linked' );
		expect( field( 'photo' ).querySelector( 'img' ) ).toBeNull();
	} );

	it( 'lists the photo history as text, with the previous photo only while it is kept (#379)', async () => {
		window.fetch = answer( true, {
			name: 'Maria Silva', document: '', email: '', photo: 'data:image/jpeg;base64,AAAA', account: '',
			history: [
				{ label: 'Current photo', when: 'Dec 1, 10:00', by: 'At an issuer', reason: '', until: '', photo: null },
				{ label: 'Previous photo', when: 'Jan 2, 09:00', by: '<b>Ana</b>', reason: 'Not this person', until: 'To be deleted on Dec 8', photo: 'data:image/jpeg;base64,BBBB' },
				{ label: 'Older', when: '', by: '', reason: '', until: 'Deleted', photo: 'javascript:alert(1)' },
			],
		} );
		await reveal( window, button() );
		const items = field( 'photo' ).querySelectorAll( '.wc-access-history li' );
		expect( items ).toHaveLength( 3 );
		expect( items[ 0 ].textContent ).toBe( 'Current photoDec 1, 10:00 · At an issuer' );
		expect( items[ 0 ].querySelector( 'img' ) ).toBeNull();
		expect( items[ 1 ].querySelector( 'strong' ).textContent ).toBe( 'Previous photo' );
		expect( items[ 1 ].querySelector( 'b' ) ).toBeNull();
		expect( items[ 1 ].textContent ).toContain( '<b>Ana</b>' );
		expect( items[ 1 ].querySelector( 'img' ).getAttribute( 'src' ) ).toBe( 'data:image/jpeg;base64,BBBB' );
		expect( items[ 2 ].querySelector( 'img' ) ).toBeNull();
		expect( field( 'photo' ).querySelectorAll( 'img' ) ).toHaveLength( 2 );
	} );

	it( 'says the site\'s refusal and lets the button try again', async () => {
		window.fetch = answer( false, { code: 'waitcast_access_unaudited', message: 'Not logged now.' } );
		expect( await reveal( window, button() ) ).toBe( false );
		expect( box().hidden ).toBe( false );
		expect( box().textContent ).toBe( 'Not logged now.' );
		expect( button().disabled ).toBe( false );
		expect( field( 'name' ).textContent ).toBe( 'Maria S.' );
	} );

	it( 'falls back to its own words when the request fails', async () => {
		window.fetch = vi.fn( () => Promise.reject( new TypeError( '' ) ) );
		expect( await reveal( window, button() ) ).toBe( false );
		expect( box().textContent ).toBe( 'Not revealed.' );
	} );

	it( 'does nothing without its configuration or while disabled', async () => {
		window.fetch = answer( true, {} );
		button().disabled = true;
		expect( await reveal( window, button() ) ).toBe( false );
		button().disabled = false;
		delete window.waitcastAccess;
		expect( await reveal( window, button() ) ).toBe( false );
		expect( window.fetch ).not.toHaveBeenCalled();
	} );

	it( 'reveals on a click', async () => {
		window.fetch = answer( true, { name: 'Maria Silva' } );
		expect( init( window ) ).toBe( 1 );
		button().click();
		await vi.waitFor( () => expect( field( 'name' ).textContent ).toBe( 'Maria Silva' ) );
	} );

	it( 'creates an account and names it in the row', async () => {
		window.fetch = answer( true, { account: 'Maria Silva', created: true } );
		expect( await account( window, create() ) ).toBe( true );
		const [ url, options ] = window.fetch.mock.calls[ 0 ];
		expect( url ).toBe( '/wp-json/waitcast/v1/access/visitors/7/account?_locale=user' );
		expect( options.headers.Accept ).toBe( 'application/json' );
		expect( options.headers[ 'X-WP-Nonce' ] ).toBe( 'n' );
		expect( JSON.parse( options.body ) ).toEqual( { link: false } );
		expect( field( 'account' ).textContent ).toBe( 'Maria Silva' );
		expect( create().hidden ).toBe( true );
		expect( said().hidden ).toBe( false );
		expect( said().textContent ).toBe( 'Created.' );
	} );

	it( 'offers the existing account when the e-mail is taken, then links it', async () => {
		window.fetch = answer( false, { code: 'waitcast_access_email_taken', message: 'An account already uses this e-mail.' } );
		expect( await account( window, create() ) ).toBe( false );
		expect( box().textContent ).toBe( 'An account already uses this e-mail.' );
		expect( create().textContent ).toBe( 'Link to that account' );
		expect( create().disabled ).toBe( false );

		window.fetch = answer( true, { account: 'Maria on the site', created: false } );
		expect( await account( window, create() ) ).toBe( true );
		expect( JSON.parse( window.fetch.mock.calls[ 0 ][ 1 ].body ) ).toEqual( { link: true } );
		expect( field( 'account' ).textContent ).toBe( 'Maria on the site' );
		expect( said().textContent ).toBe( 'Linked.' );
		expect( box().hidden ).toBe( true );
	} );

	it( 'keeps the button on any other refusal', async () => {
		window.fetch = answer( false, { code: 'waitcast_access_no_email', message: 'No e-mail.' } );
		expect( await account( window, create() ) ).toBe( false );
		expect( create().textContent ).toBe( 'Create user' );
		expect( create().hidden ).toBe( false );
		delete window.waitcastAccess;
		expect( await account( window, create() ) ).toBe( false );
	} );

	it( 'creates on a click', async () => {
		window.fetch = answer( true, { account: 'Maria Silva' } );
		init( window );
		create().querySelector( 'span' ).click();
		await vi.waitFor( () => expect( field( 'account' ).textContent ).toBe( 'Maria Silva' ) );
	} );
} );
