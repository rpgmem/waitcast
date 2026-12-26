import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest';
import { createRequire } from 'node:module';

const require = createRequire( import.meta.url );
const { createAccess, boot, PHOTO_SIDE } = require( '../../assets/js/console-access.js' );

const STRINGS = {
	failed: 'The site did not answer.',
	accessRecorded: 'Entry recorded.',
	accessPhotoFailed: 'This photo could not be read. Take it again.',
	accessDocument: 'This CPF or RF is not valid. Check the digits.',
};

const CONFIG = { root: 'https://example.test/wp-json/waitcast/v1/console', nonce: 'fake-nonce', access: true, strings: STRINGS };

// The parts of templates/console.php the script reads.
const MARKUP = `
<section data-wc-access="root" hidden>
	<button type="button" data-wc-access="open" aria-expanded="false">Register entry</button>
	<form data-wc-access="form" hidden>
		<p data-wc-access="station-row" hidden><select data-wc-access="station"></select></p>
		<p data-wc-access="place"></p>
		<input type="text" data-wc-access="name"><p data-wc-access="name-error"></p>
		<input type="text" data-wc-access="document"><p data-wc-access="document-error"></p>
		<div data-wc-access="email-row" hidden><input type="email" data-wc-access="email"><p data-wc-access="email-error"></p></div>
		<div data-wc-access="photo-row" hidden><input type="file" data-wc-access="photo"><img data-wc-access="photo-preview" hidden><p data-wc-access="photo-error"></p></div>
		<p data-wc-access="notice" hidden></p>
		<p data-wc-access="error"></p>
		<button type="submit" data-wc-access="send">Confirm entry</button>
		<button type="button" data-wc-access="close">Cancel</button>
	</form>
	<p data-wc-access="done" hidden></p>
</section>`;

const STATIONS = [
	{ id: 4, label: 'Front door', location: 'Main office', fields: { document: 'required', email: 'off', photo: 'required' }, notice: 'Your data is kept for 90 days.' },
	{ id: 7, label: 'Side gate', location: 'Annex', fields: { document: 'optional', email: 'optional', photo: 'off' }, notice: '' },
];

function reply( status, data ) {
	return Promise.resolve( { ok: status >= 200 && status < 300, status, json: () => Promise.resolve( data ) } );
}

function flush() {
	return new Promise( ( resolve ) => setTimeout( resolve, 0 ) );
}

function setup( stations = STATIONS ) {
	document.body.innerHTML = MARKUP;
	const root = document.querySelector( '[data-wc-access="root"]' );
	const fetch = vi.fn( ( url, options ) => ( 'GET' === options.method ? reply( 200, { unavailable: '', stations } ) : reply( 201, { recorded: true } ) ) );
	const app = createAccess( { root, config: CONFIG, fetch } );
	const part = ( name ) => root.querySelector( `[data-wc-access="${ name }"]` );
	return { root, fetch, app, part };
}

function bitmapFake( width, height ) {
	window.createImageBitmap = vi.fn( () => Promise.resolve( { width, height, close: vi.fn() } ) );
}

describe( 'console access form', () => {
	let drawn;

	beforeEach( () => {
		drawn = null;
		vi.spyOn( HTMLCanvasElement.prototype, 'getContext' ).mockImplementation( function () {
			const canvas = this;
			return { drawImage: () => {
				drawn = { width: canvas.width, height: canvas.height };
			} };
		} );
		vi.spyOn( HTMLCanvasElement.prototype, 'toDataURL' ).mockReturnValue( 'data:image/jpeg;base64,AAAA' );
	} );

	afterEach( () => {
		vi.restoreAllMocks();
		delete window.createImageBitmap;
	} );

	it( 'stays hidden with no station', async () => {
		const { root, app } = setup( [] );
		expect( await app.load() ).toBe( 0 );
		expect( root.hidden ).toBe( true );
	} );

	it( 'stays hidden when the site refuses or does not answer', async () => {
		const first = setup();
		first.fetch.mockImplementationOnce( () => reply( 403, { code: 'rest_forbidden' } ) );
		expect( await first.app.load() ).toBe( 0 );
		expect( first.root.hidden ).toBe( true );

		const second = setup();
		second.fetch.mockImplementationOnce( () => Promise.reject( new Error( 'offline' ) ) );
		expect( await second.app.load() ).toBe( 0 );
		expect( second.root.hidden ).toBe( true );
	} );

	it( 'lists the stations and shows the chosen one\'s fields and notice', async () => {
		const { root, app, part, fetch } = setup();
		expect( await app.load() ).toBe( 2 );
		expect( fetch.mock.calls[ 0 ][ 0 ] ).toBe( CONFIG.root + '/access' );
		expect( fetch.mock.calls[ 0 ][ 1 ].headers[ 'X-WP-Nonce' ] ).toBe( 'fake-nonce' );
		expect( root.hidden ).toBe( false );
		expect( part( 'station-row' ).hidden ).toBe( false );
		expect( part( 'station' ).options[ 0 ].textContent ).toBe( 'Front door · Main office' );
		expect( part( 'email-row' ).hidden ).toBe( true );
		expect( part( 'photo-row' ).hidden ).toBe( false );
		expect( part( 'photo' ).required ).toBe( true );
		expect( part( 'notice' ).hidden ).toBe( false );
		expect( part( 'notice' ).textContent ).toBe( 'Your data is kept for 90 days.' );
		expect( part( 'place' ).textContent ).toBe( 'Main office' );

		part( 'station' ).value = '7';
		part( 'station' ).dispatchEvent( new Event( 'change' ) );
		expect( part( 'email-row' ).hidden ).toBe( false );
		expect( part( 'email' ).required ).toBe( false );
		expect( part( 'photo-row' ).hidden ).toBe( true );
		expect( part( 'notice' ).hidden ).toBe( true );
	} );

	it( 'hides the station choice when there is only one', async () => {
		const { app, part } = setup( [ { id: 9, label: 'Lobby', location: '', fields: {}, notice: '' } ] );
		await app.load();
		expect( part( 'station-row' ).hidden ).toBe( true );
		expect( part( 'station' ).options[ 0 ].textContent ).toBe( 'Lobby' );
		expect( part( 'email-row' ).hidden ).toBe( true );
	} );

	it( 'opens and closes the form, forgetting what was typed', async () => {
		const { app, part } = setup();
		await app.load();
		part( 'open' ).click();
		expect( part( 'form' ).hidden ).toBe( false );
		expect( part( 'open' ).getAttribute( 'aria-expanded' ) ).toBe( 'true' );
		part( 'name' ).value = 'Ana Souza';
		part( 'close' ).click();
		expect( part( 'form' ).hidden ).toBe( true );
		expect( part( 'name' ).value ).toBe( '' );
		part( 'open' ).click();
		part( 'open' ).click();
		expect( part( 'form' ).hidden ).toBe( true );
	} );

	it( 'scales a picked photo to a JPEG no larger than the limit', async () => {
		const { app, part } = setup();
		await app.load();
		bitmapFake( 3000, 4000 );
		expect( await app.takePhoto( new Blob( [ 'x' ] ) ) ).toBe( true );
		expect( drawn ).toEqual( { width: 600, height: PHOTO_SIDE } );
		expect( app.photo() ).toBe( 'data:image/jpeg;base64,AAAA' );
		expect( part( 'photo-preview' ).hidden ).toBe( false );
	} );

	it( 'reads the photo from the file input', async () => {
		const { app, part } = setup();
		await app.load();
		bitmapFake( 400, 300 );
		const input = part( 'photo' );
		Object.defineProperty( input, 'files', { value: [ new Blob( [ 'x' ] ) ] } );
		input.dispatchEvent( new Event( 'change' ) );
		await flush();
		expect( drawn ).toEqual( { width: 400, height: 300 } );
		expect( app.photo() ).not.toBe( '' );
	} );

	it( 'says when a photo cannot be read', async () => {
		const { app, part } = setup();
		await app.load();
		expect( await app.takePhoto( null ) ).toBe( false );
		expect( await app.takePhoto( new Blob( [ 'x' ] ) ) ).toBe( false );
		expect( part( 'photo-error' ).textContent ).toBe( STRINGS.accessPhotoFailed );

		window.createImageBitmap = vi.fn( () => Promise.reject( new Error( 'bad' ) ) );
		expect( await app.takePhoto( new Blob( [ 'x' ] ) ) ).toBe( false );
		expect( app.photo() ).toBe( '' );

		bitmapFake( 100, 100 );
		HTMLCanvasElement.prototype.toDataURL.mockReturnValue( 'data:image/png;base64,AAAA' );
		expect( await app.takePhoto( new Blob( [ 'x' ] ) ) ).toBe( false );

		HTMLCanvasElement.prototype.getContext.mockReturnValue( null );
		expect( await app.takePhoto( new Blob( [ 'x' ] ) ) ).toBe( false );
		expect( part( 'photo-preview' ).hidden ).toBe( true );
	} );

	it( 'writes the CPF or RF as it is typed, and clears its error (#795)', async () => {
		const { app, part } = setup();
		await app.load();
		part( 'document-error' ).textContent = 'Old message';
		part( 'document' ).value = '12345678909';
		part( 'document' ).dispatchEvent( new Event( 'input' ) );
		expect( part( 'document' ).value ).toBe( '123.456.789-09' );
		expect( part( 'document-error' ).textContent ).toBe( '' );
		part( 'document' ).value = '5181784';
		part( 'document' ).dispatchEvent( new Event( 'input' ) );
		expect( part( 'document' ).value ).toBe( '518.178-4' );
	} );

	it.each( [ '123.456.789-00', '111.111.111-11', '12345678' ] )( 'refuses %s on the screen, without sending (#795)', async ( typed ) => {
		const { app, part, fetch } = setup();
		await app.load();
		part( 'open' ).click();
		part( 'name' ).value = 'Ana Souza';
		part( 'document' ).value = typed;
		expect( await app.send() ).toBe( false );
		expect( fetch ).toHaveBeenCalledTimes( 1 );
		expect( part( 'document-error' ).textContent ).toBe( STRINGS.accessDocument );
		expect( document.activeElement ).toBe( part( 'document' ) );
		expect( part( 'send' ).disabled ).toBe( false );
	} );

	it( 'records an entry and forgets it', async () => {
		const { app, part, fetch } = setup();
		await app.load();
		bitmapFake( 100, 100 );
		await app.takePhoto( new Blob( [ 'x' ] ) );
		part( 'open' ).click();
		part( 'name' ).value = 'Ana Souza';
		part( 'document' ).value = '123.456.789-09';
		part( 'form' ).dispatchEvent( new Event( 'submit', { cancelable: true } ) );
		await flush();
		const [ url, options ] = fetch.mock.calls[ 1 ];
		expect( url ).toBe( CONFIG.root + '/access' );
		expect( options.method ).toBe( 'POST' );
		expect( JSON.parse( options.body ) ).toEqual( { issuer: 4, name: 'Ana Souza', document: '12345678909', email: '', photo: 'data:image/jpeg;base64,AAAA' } );
		expect( part( 'form' ).hidden ).toBe( true );
		expect( part( 'done' ).hidden ).toBe( false );
		expect( part( 'done' ).textContent ).toBe( STRINGS.accessRecorded );
		expect( part( 'name' ).value ).toBe( '' );
		expect( app.photo() ).toBe( '' );
		expect( part( 'send' ).disabled ).toBe( false );
	} );

	it( 'sends the e-mail only where the station asks it', async () => {
		const { app, part, fetch } = setup();
		await app.load();
		part( 'station' ).value = '7';
		part( 'station' ).dispatchEvent( new Event( 'change' ) );
		part( 'email' ).value = 'ana@example.test';
		await app.send();
		expect( JSON.parse( fetch.mock.calls[ 1 ][ 1 ].body ) ).toMatchObject( { issuer: 7, email: 'ana@example.test' } );
	} );

	it( 'shows a refused field beside it', async () => {
		const { app, part, fetch } = setup();
		await app.load();
		part( 'open' ).click();
		part( 'name' ).value = 'Ana';
		fetch.mockImplementationOnce( () => reply( 400, { code: 'waitcast_access_document', message: 'Type a valid CPF or RF.', data: { status: 400, field: 'document' } } ) );
		expect( await app.send() ).toBe( false );
		expect( part( 'document-error' ).textContent ).toBe( 'Type a valid CPF or RF.' );
		expect( document.activeElement ).toBe( part( 'document' ) );
		expect( part( 'form' ).hidden ).toBe( false );
		expect( part( 'name' ).value ).toBe( 'Ana' );
	} );

	it( 'shows any other refusal and a site that does not answer', async () => {
		const { app, part, fetch } = setup();
		await app.load();
		fetch.mockImplementationOnce( () => reply( 403, { code: 'waitcast_access_station', message: 'This station does not record access.', data: { status: 403 } } ) );
		await app.send();
		expect( part( 'error' ).textContent ).toBe( 'This station does not record access.' );

		fetch.mockImplementationOnce( () => Promise.resolve( { ok: false, status: 500, json: () => Promise.reject( new Error( 'html' ) ) } ) );
		await app.send();
		expect( part( 'error' ).textContent ).toBe( STRINGS.failed );

		fetch.mockImplementationOnce( () => Promise.reject( new Error( 'offline' ) ) );
		await app.send();
		expect( part( 'error' ).textContent ).toBe( STRINGS.failed );
		expect( part( 'send' ).disabled ).toBe( false );
	} );

	it( 'sends once while an answer is pending, and never without a station', async () => {
		const { app, fetch } = setup();
		await app.load();
		const first = app.send();
		expect( await app.send() ).toBe( false );
		await first;
		expect( fetch ).toHaveBeenCalledTimes( 2 );

		const empty = setup( [] );
		await empty.app.load();
		expect( await empty.app.send() ).toBe( false );
		expect( empty.fetch ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'boots only for an operator who may register entries', async () => {
		document.body.innerHTML = MARKUP;
		const win = { document, fetch: vi.fn( () => reply( 200, { stations: STATIONS } ) ), waitcastConsole: { ...CONFIG, access: false } };
		expect( boot( win ) ).toBeNull();
		win.waitcastConsole = CONFIG;
		expect( boot( win ) ).not.toBeNull();
		await flush();
		expect( document.querySelector( '[data-wc-access="root"]' ).hidden ).toBe( false );
		expect( boot( { document, waitcastConsole: CONFIG } ) ).toBeNull();
		document.body.innerHTML = '';
		expect( boot( { document, fetch: win.fetch, waitcastConsole: CONFIG } ) ).toBeNull();
	} );
} );
