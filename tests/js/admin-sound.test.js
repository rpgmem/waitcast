import { describe, it, expect, beforeEach, vi } from 'vitest';
import { createRequire } from 'node:module';

const require = createRequire( import.meta.url );
const { init, cap } = require( '../../assets/js/admin-sound.js' );

function card( chime = 90, content = 70 ) {
	document.body.innerHTML = `<section data-wc-sound data-wc-sound-gap="20">
		<input type="range" data-wc-sound-chime min="50" max="100" value="${ chime }">
		<output data-wc-sound-show="chime"></output>
		<input type="range" data-wc-sound-content min="30" max="80" value="${ content }">
		<output data-wc-sound-show="content"></output>
		<span data-wc-sound-show="cap"></span>
		<p data-wc-sound-lowered hidden><span data-wc-sound-show="content-plain"></span></p>
		<button type="button" data-wc-sound-test data-wc-sound-code="B007">Listen</button>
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

	it( 'plays a test call through the panel\'s voice, with the phrases as typed and the chime volume', async () => {
		const announce = vi.fn( () => Promise.resolve() );
		const createVoice = vi.fn( () => ( { announce } ) );
		window.WaitCast = { voice: { createVoice } };
		card( 70, 40 );
		init( window );
		q( '[data-wc-sound-test]' ).click();
		await Promise.resolve();
		expect( createVoice ).toHaveBeenCalledWith( {
			window,
			config: {
				phrases: { desk: 'Ticket {{ticket}}, desk {{counter}}', alone: 'Ticket {{ticket}}' },
				chime: '',
				volume: 0.7,
			},
		} );
		expect( announce ).toHaveBeenCalledWith( { code: 'B007', counter: '1', service: '' } );
	} );

	it( 'stays silent without the panel\'s voice', async () => {
		const controls = init( window );
		await expect( controls.test() ).resolves.toBeUndefined();
	} );
} );
