import { describe, it, expect, beforeEach, vi } from 'vitest';
import { createRequire } from 'node:module';

const require = createRequire( import.meta.url );
const { init, cap } = require( '../../assets/js/admin-sound.js' );

function card( chime = 90, content = 70 ) {
	document.body.innerHTML = `<section data-wc-sound data-wc-sound-gap="20" data-wc-sound-code="B007">
		<select data-wc-sound-target><option value="">This computer</option><option value="7">Hall</option></select>
		<p data-wc-sound-status hidden data-sent="Sent." data-failed="Failed." data-local="Panel only."></p>
		<input type="range" data-wc-sound-chime min="50" max="100" value="${ chime }">
		<output data-wc-sound-show="chime"></output>
		<input type="range" data-wc-sound-content min="30" max="80" value="${ content }">
		<output data-wc-sound-show="content"></output>
		<span data-wc-sound-show="cap"></span>
		<p data-wc-sound-lowered hidden><span data-wc-sound-show="content-plain"></span></p>
		<button type="button" data-wc-sound-test="emergency">Test</button>
		<button type="button" data-wc-sound-test="voice">Test</button>
		<button type="button" data-wc-sound-test="chime">Test</button>
		<button type="button" data-wc-sound-test="content">Test</button>
		<input id="waitcast-call-desk" value="" placeholder="Ticket {{ticket}}, desk {{counter}}">
		<input id="waitcast-call-alone" value=" Ticket {{ticket}} ">
		<input id="waitcast-chime" value="">
	</section>`;
}

const q = ( selector ) => document.querySelector( selector );
const shown = ( name ) => q( `[data-wc-sound-show="${ name }"]` ).textContent;

function move( el, value ) {
	el.value = String( value );
	el.dispatchEvent( new Event( 'input' ) );
}

describe( 'the Sound card (#283)', () => {
	beforeEach( () => {
		card();
		delete window.WaitCast;
	} );

	it( 'does nothing without the card or its sliders', () => {
		document.body.innerHTML = '';
		expect( init( window ) ).toBeNull();
		document.body.innerHTML = '<section data-wc-sound></section>';
		expect( init( window ) ).toBeNull();
	} );

	it( 'holds the cap within the content\'s range', () => {
		expect( cap( 100, 20, 30, 80 ) ).toBe( 80 );
		expect( cap( 90, 20, 30, 80 ) ).toBe( 70 );
		expect( cap( 75, 20, 30, 80 ) ).toBe( 55 );
		expect( cap( 50, 20, 30, 80 ) ).toBe( 30 );
		expect( cap( 40, 20, 30, 80 ) ).toBe( 30 );
	} );

	it( 'shows the values and the cap on load', () => {
		init( window );
		expect( shown( 'chime' ) ).toBe( '90%' );
		expect( shown( 'content' ) ).toBe( '70%', 'The defaults: the chime at 90, the content 20 points below (#320).' );
		expect( shown( 'cap' ) ).toBe( '70' );
		expect( q( '[data-wc-sound-lowered]' ).hidden ).toBe( true );
	} );

	it( 'lowers the content with the chime and says so, then hides the notice when the content moves', () => {
		init( window );
		const chime = q( '[data-wc-sound-chime]' );
		const content = q( '[data-wc-sound-content]' );

		move( chime, 65 );
		expect( content.value ).toBe( '45' );
		expect( shown( 'content' ) ).toBe( '45%' );
		expect( shown( 'content-plain' ) ).toBe( '45' );
		expect( shown( 'cap' ) ).toBe( '45' );
		expect( q( '[data-wc-sound-lowered]' ).hidden ).toBe( false );

		// The content can not go back above the cap.
		move( content, 60 );
		expect( content.value ).toBe( '45' );
		expect( q( '[data-wc-sound-lowered]' ).hidden ).toBe( true );

		// Raising the chime lowers nothing and says nothing.
		move( chime, 100 );
		expect( content.value ).toBe( '45' );
		expect( shown( 'cap' ) ).toBe( '80' );
		expect( q( '[data-wc-sound-lowered]' ).hidden ).toBe( true );
	} );

	it( 'corrects a content above the cap on load without a notice', () => {
		card( 60, 60 );
		init( window );
		expect( q( '[data-wc-sound-content]' ).value ).toBe( '40' );
		expect( q( '[data-wc-sound-lowered]' ).hidden ).toBe( true );
	} );

	it( 'tests a row on this computer through the panel\'s voice, with the phrases and the chime as on the card (#321)', async () => {
		const test = vi.fn( () => Promise.resolve() );
		const createVoice = vi.fn( () => ( { test } ) );
		window.WaitCast = { voice: { createVoice } };
		card( 70, 40 );
		init( window );
		q( '[data-wc-sound-test="chime"]' ).click();
		await Promise.resolve();
		expect( createVoice ).toHaveBeenCalledWith( {
			window,
			config: {
				phrases: { desk: 'Ticket {{ticket}}, desk {{counter}}', alone: 'Ticket {{ticket}}' },
				chime: '',
				volume: 0.7,
				test: 'B007',
			},
		} );
		expect( test ).toHaveBeenCalledWith( { what: 'chime', chime: 70 } );
		q( '[data-wc-sound-test="voice"]' ).click();
		q( '[data-wc-sound-test="emergency"]' ).click();
		expect( test.mock.calls.map( ( call ) => call[ 0 ].what ) ).toEqual( [ 'chime', 'voice', 'emergency' ] );
	} );

	it( 'says the content is tested on a panel only, and plays nothing here (#321)', async () => {
		const createVoice = vi.fn();
		window.WaitCast = { voice: { createVoice } };
		init( window );
		q( '[data-wc-sound-test="content"]' ).click();
		await Promise.resolve();
		expect( createVoice ).not.toHaveBeenCalled();
		expect( q( '[data-wc-sound-status]' ).hidden ).toBe( false );
		expect( q( '[data-wc-sound-status]' ).textContent ).toBe( 'Panel only.' );
	} );

	it( 'sends a row\'s test to the chosen panel with the levels shown, and says how it went (#321)', async () => {
		window.waitcastSound = { root: 'https://example.test/wp-json/waitcast/v1/devices/', nonce: 'fake-nonce' };
		window.fetch = vi.fn( () => Promise.resolve( { ok: true } ) );
		card( 80, 55 );
		const controls = init( window );
		q( '[data-wc-sound-target]' ).value = '7';
		await controls.test( 'content' );
		expect( window.fetch ).toHaveBeenCalledWith( 'https://example.test/wp-json/waitcast/v1/devices/7/sound-test?_locale=user', {
			method: 'POST',
			credentials: 'same-origin',
			headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-WP-Nonce': 'fake-nonce' },
			body: JSON.stringify( { what: 'content', chime: 80, content: 55 } ),
		} );
		expect( q( '[data-wc-sound-status]' ).textContent ).toBe( 'Sent.' );

		window.fetch = vi.fn( () => Promise.resolve( { ok: false } ) );
		await controls.test( 'voice' );
		expect( q( '[data-wc-sound-status]' ).textContent ).toBe( 'Failed.' );
		window.fetch = vi.fn( () => Promise.resolve( { ok: false, status: 409, json: () => Promise.resolve( { message: 'That panel is offline.' } ) } ) );
		await controls.test( 'voice' );
		expect( q( '[data-wc-sound-status]' ).textContent ).toBe( 'That panel is offline.', 'The site\'s own message wins over the screen\'s (#690).' );
		window.fetch = vi.fn( () => Promise.reject( new Error( 'offline' ) ) );
		await controls.test( 'voice' );
		expect( q( '[data-wc-sound-status]' ).textContent ).toBe( 'Failed.' );

		delete window.waitcastSound;
		await controls.test( 'voice' );
		expect( q( '[data-wc-sound-status]' ).textContent ).toBe( 'Failed.' );
		delete window.fetch;
	} );

	it( 'stays silent without the panel\'s voice', async () => {
		const controls = init( window );
		await expect( controls.test( 'voice' ) ).resolves.toBeUndefined();
	} );
} );

describe( 'the streams\' volume on the Sound card (#1015)', () => {
	function withStream( chime, content, stream ) {
		card( chime, content );
		q( '[data-wc-sound-content]' ).insertAdjacentHTML( 'afterend', `<input type="range" data-wc-sound-stream min="15" max="80" value="${ stream }"><output data-wc-sound-show="stream"></output>` );
		delete window.WaitCast;
	}

	it( 'shows it, holds it under the same cap as the content, and corrects it on load', () => {
		withStream( 90, 70, 45 );
		init( window );
		const stream = q( '[data-wc-sound-stream]' );
		expect( shown( 'stream' ) ).toBe( '45%' );
		move( q( '[data-wc-sound-chime]' ), 55 );
		expect( stream.value ).toBe( '35' );
		expect( shown( 'stream' ) ).toBe( '35%' );
		move( stream, 70 );
		expect( stream.value ).toBe( '35' );
		move( stream, 20 );
		expect( shown( 'stream' ) ).toBe( '20%' );
		expect( q( '[data-wc-sound-content]' ).value ).toBe( '35', 'The content keeps its own value.' );

		withStream( 60, 30, 60 );
		init( window );
		expect( q( '[data-wc-sound-stream]' ).value ).toBe( '40' );
	} );

	it( 'leaves a card without it as it was', () => {
		card();
		init( window );
		expect( () => move( q( '[data-wc-sound-chime]' ), 70 ) ).not.toThrow();
		expect( q( '[data-wc-sound-content]' ).value ).toBe( '50' );
	} );
} );
