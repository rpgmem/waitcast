import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest';
import { createRequire } from 'node:module';

const require = createRequire( import.meta.url );
const { createIssuer, accessSteps, PHOTO_SIDE, IDLE_STEPS, IDLE_ISSUED } = require( '../../assets/js/issuer.js' );
const { keyboard } = require( '../../assets/js/device.js' );

const STRINGS = {
	step: 'Step %1$d of %2$d',
	general: 'General',
	priority: 'Priority',
	nameShort: 'Full name, please.',
	issuing: 'Issuing…',
	rate: 'Wait a moment.',
	failed: 'Could not issue.',
	returning: 'Back in %d s.',
	bookingFor: 'Booking: %s',
	emailInvalid: 'Bad e-mail.',
	documentInvalid: 'Bad document.',
	entryChip: 'Entry',
	photoUnavailable: 'No camera.',
	photoFailed: 'No photo.',
	photoNeeded: 'Take the photo.',
	recording: 'Recording…',
	recordFailed: 'Could not record.',
	lookingUp: 'Looking…',
};

const CONFIG = { locale: 'pt-BR', timezone: 'America/Sao_Paulo', strings: STRINGS };

// The parts of templates/issuer.php the access flow reads (#377).
const MARKUP = `
<div data-wc-part="paired"></div>
<section data-wc-issuer="root" hidden>
	<button type="button" data-wc-issuer="back" hidden>Back</button>
	<span data-wc-issuer="location"></span>
	<span data-wc-issuer="chip" hidden></span>
	<span data-wc-issuer="step"></span>
	<span data-wc-issuer="clock"></span>
	<p data-wc-issuer="flow-error"></p>
	<div data-wc-screen="loading">Loading</div>
	<div data-wc-screen="offline" hidden>No connection</div>
	<div data-wc-screen="type" hidden>
		<h1 data-wc-issuer="type-title">Type</h1><h1 data-wc-issuer="book-title" hidden>Book</h1><h1 data-wc-issuer="entry-title" hidden>Entry</h1>
		<div data-wc-issuer="types">
			<button type="button" data-wc-type="general">General</button>
			<button type="button" data-wc-type="priority">Priority</button>
		</div>
		<div data-wc-issuer="access-card" hidden><button type="button" data-wc-issuer="access-start">Start</button></div>
		<button type="button" data-wc-issuer="schedule-card" hidden><span data-wc-issuer="schedule-both">Booking</span><span data-wc-issuer="schedule-qr" hidden>Have a booking?</span><span data-wc-issuer="schedule-book" hidden>Book another day</span></button>
	</div>
	<div data-wc-screen="schedule" hidden>
		<button type="button" data-wc-issuer="booking-start">I have a booking</button>
		<button type="button" data-wc-issuer="book-start">Book another day</button>
	</div>
	<div data-wc-screen="booking" hidden>
		<form data-wc-issuer="booking-form"><input data-wc-issuer="booking-code"></form>
		<button type="button" data-wc-issuer="camera" hidden>Camera</button>
		<p data-wc-issuer="booking-error"></p>
	</div>
	<div data-wc-screen="service" hidden>
		<div data-wc-issuer="services"></div>
		<template data-wc-issuer="service-template"><button type="button"><span data-wc-field="name"></span><span data-wc-field="wait"><span data-wc-field="wait-text"></span></span></button></template>
	</div>
	<div data-wc-screen="name" hidden>
		<form data-wc-issuer="name-form">
			<input data-wc-issuer="name">
			<button type="submit" data-wc-issuer="issue"><span data-wc-issuer="issue-label">Issue</span><span data-wc-issuer="next-label" hidden>Next</span></button>
			<p data-wc-issuer="name-error"></p>
			<p data-wc-issuer="name-privacy"></p>
			<p data-wc-issuer="name-access" hidden></p>
			<div data-wc-issuer="name-keys"></div>
			<button type="button" data-wc-key="space">Space</button>
		</form>
	</div>
	<div data-wc-screen="email" hidden>
		<form data-wc-issuer="email-form"><input data-wc-issuer="email" readonly><p data-wc-issuer="email-error"></p>
		<p data-wc-issuer="email-optional" hidden></p><p data-wc-issuer="email-book"></p><p data-wc-issuer="email-access" hidden></p>
		<div data-wc-issuer="email-keys"></div>
		<button type="button" data-wc-key="@">@</button><button type="button" data-wc-key=".com">.com</button><button type="button" data-wc-key="backspace">Delete</button></form>
	</div>
	<div data-wc-screen="document" hidden>
		<form data-wc-issuer="document-form"><output data-wc-issuer="document"></output><p data-wc-issuer="document-error"></p>
		<p data-wc-issuer="document-optional" hidden></p><p data-wc-issuer="document-book"></p><p data-wc-issuer="document-access" hidden></p>
		<div>${ '0123456789'.split( '' ).map( ( d ) => `<button type="button" data-wc-key="${ d }" data-keypad>${ d }</button>` ).join( '' ) }<button type="button" data-wc-key="backspace" data-keypad>Delete</button></div></form>
	</div>
	<div data-wc-screen="known" hidden>
		<p data-wc-issuer="known-name"></p>
		<figure data-wc-issuer="known-frame" hidden><img data-wc-issuer="known-photo" alt=""></figure>
		<p data-wc-issuer="known-compare" hidden></p><p data-wc-issuer="known-due" hidden></p>
		<button type="button" data-wc-issuer="known-other" hidden>Not this person</button>
		<button type="button" data-wc-issuer="known-continue">Continue</button>
	</div>
	<div data-wc-screen="photo" hidden>
		<video data-wc-issuer="photo-video" hidden></video><img data-wc-issuer="photo-shot" alt="" hidden>
		<p data-wc-issuer="photo-error"></p><p data-wc-issuer="photo-optional" hidden></p>
		<button type="button" data-wc-issuer="photo-take">Take</button>
		<button type="button" data-wc-issuer="photo-retake" hidden>Again</button>
		<button type="button" data-wc-issuer="photo-next">Next</button>
	</div>
	<div data-wc-screen="entry" hidden>
		<p data-wc-issuer="entry-notice" hidden></p>
		<p data-wc-issuer="entry-error"></p>
		<button type="button" data-wc-issuer="entry-send"><span data-wc-issuer="entry-send-entry">Confirm</span><span data-wc-issuer="entry-send-ticket" hidden>Confirm and issue</span></button>
	</div>
	<div data-wc-screen="entered" hidden>
		<span data-wc-issuer="entered-countdown"></span><button type="button" data-wc-issuer="entered-done">Done</button>
	</div>
	<div data-wc-screen="issued" hidden>
		<span data-wc-issuer="code"></span><span data-wc-issuer="ticket-service"></span><span data-wc-issuer="ahead"></span>
		<figure data-wc-issuer="follow" hidden><div data-wc-issuer="follow-code"></div></figure>
		<span data-wc-issuer="countdown"></span><button type="button" data-wc-issuer="done">Done</button>
	</div>
	<div data-wc-screen="closed" hidden><h1 data-wc-issuer="closed-title">Closed</h1><p data-wc-issuer="closed-text"></p></div>
</section>`;

const FIELDS = { document: 'required', email: 'optional', photo: 'required' };
const NOTICE = 'Entries are recorded for the building\'s security.';
const SERVICES = [ { id: 3, name: 'Matrícula', waits: null } ];
const ACCESS = { location: { id: 1, name: 'Portaria' }, issuing: false, services: [], purpose: 'access', mode: 'tickets', access: { fields: FIELDS, notice: NOTICE } };
const BOTH = { location: { id: 1, name: 'Centro' }, issuing: true, services: SERVICES, purpose: 'queue_access', mode: 'tickets', bookings: true, access: { fields: FIELDS, notice: '' } };
const PHOTO = 'data:image/jpeg;base64,' + 'A'.repeat( 40 );

function answer( status, data ) {
	return () => ( { status, data } );
}

// A lookup of the CPF or RF (#379) is answered apart, from `lookups`, so
// the other answers keep their order: nobody is found unless a test says so.
function fakeDevice( answers, fallback, lookups ) {
	const calls = [];
	const looked = [];
	return {
		calls,
		looked,
		device: () => ( { id: 7, kind: 'issuer' } ),
		request: vi.fn( ( path, options ) => {
			if ( 'issuer/access/lookup' === path ) {
				looked.push( options.body.document );
				const next = ( lookups && lookups.shift() ) || answer( 200, { found: false } );
				const made = next( path, options );
				if ( made instanceof Error ) {
					return Promise.reject( made );
				}
				return Promise.resolve( { ok: made.status >= 200 && made.status < 300, status: made.status, data: made.data } );
			}
			calls.push( { path, options } );
			const handler = answers.shift() || ( () => ( { status: 200, data: fallback } ) );
			const made = handler( path, options );
			if ( made instanceof Error ) {
				return Promise.reject( made );
			}
			return Promise.resolve( { ok: made.status >= 200 && made.status < 300, status: made.status, data: made.data } );
		} ),
	};
}

function el( key ) {
	return document.querySelector( `[data-wc-issuer="${ key }"]` );
}

function screen() {
	return document.querySelector( '[data-wc-screen]:not([hidden])' ).getAttribute( 'data-wc-screen' );
}

function click( selector ) {
	document.querySelector( selector ).dispatchEvent( new window.MouseEvent( 'click', { bubbles: true } ) );
}

function tap( key ) {
	click( `[data-wc-issuer="${ key }"]` );
}

function submit( key ) {
	el( key ).dispatchEvent( new window.Event( 'submit', { cancelable: true } ) );
}

function typeName( words ) {
	words.split( ' ' ).forEach( ( word, index ) => {
		if ( index ) {
			click( '[data-wc-key="space"]' );
		}
		Array.from( word.toUpperCase() ).forEach( ( key ) => click( `[data-wc-issuer="name-keys"] [data-wc-key="${ key }"]` ) );
	} );
}

function keypad( digits ) {
	digits.split( '' ).forEach( ( d ) => click( `[data-keypad][data-wc-key="${ d }"]` ) );
}

async function started( state, answers, lookups ) {
	const device = fakeDevice( [ answer( 200, state ), ...( answers || [] ) ], state, lookups );
	const issuer = createIssuer( { window, config: CONFIG, device, keyboard } );
	await issuer.start();
	return { device, issuer };
}

/**
 * A camera for the photo step: the tracks it gave, and whether they stopped.
 *
 * @param {boolean} [refuse] Whether the browser refuses the camera.
 */
function camera( refuse ) {
	const tracks = [];
	const getUserMedia = vi.fn( () => {
		if ( refuse ) {
			return Promise.reject( new Error( 'NotAllowedError' ) );
		}
		const track = { stop: vi.fn() };
		tracks.push( track );
		return Promise.resolve( { getTracks: () => [ track ] } );
	} );
	Object.defineProperty( window.navigator, 'mediaDevices', { configurable: true, value: { getUserMedia } } );
	return { tracks, getUserMedia };
}

function canvas( dataUrl ) {
	const drawImage = vi.fn();
	vi.spyOn( window.HTMLCanvasElement.prototype, 'getContext' ).mockImplementation( () => ( { drawImage } ) );
	vi.spyOn( window.HTMLCanvasElement.prototype, 'toDataURL' ).mockImplementation( () => dataUrl );
	return drawImage;
}

function frame( width, height ) {
	const video = el( 'photo-video' );
	Object.defineProperty( video, 'videoWidth', { configurable: true, value: width } );
	Object.defineProperty( video, 'videoHeight', { configurable: true, value: height } );
}

describe( 'the steps of an access entry (#377)', () => {
	it( 'asks the CPF or RF first, then the name, each other field that is not off, then the confirmation', () => {
		expect( accessSteps( { fields: FIELDS }, true ) ).toEqual( [ 'document', 'name', 'email', 'photo', 'entry' ] );
		expect( accessSteps( { fields: { document: 'required', email: 'off', photo: 'off' } }, true ) ).toEqual( [ 'document', 'name', 'entry' ] );
		expect( accessSteps( { fields: { document: 'off', email: 'optional', photo: 'off' } }, true ) ).toEqual( [ 'name', 'email', 'entry' ] );
		expect( accessSteps( { fields: { document: 'off', email: 'off', photo: 'off' } }, false ) ).toEqual( [ 'entry' ] );
		expect( accessSteps( null, false ) ).toEqual( [ 'entry' ] );
		expect( accessSteps( { fields: { photo: 'sometimes' } }, false ) ).toEqual( [ 'entry' ] );
	} );
} );

describe( 'an entry at an access issuer (#377)', () => {
	beforeEach( () => {
		vi.useFakeTimers( { toFake: [ 'setTimeout', 'setInterval', 'clearTimeout', 'clearInterval' ] } );
		window.localStorage.clear();
		document.body.innerHTML = MARKUP;
		vi.spyOn( window.HTMLMediaElement.prototype, 'play' ).mockImplementation( () => Promise.resolve() );
	} );

	afterEach( () => {
		vi.useRealTimers();
		vi.restoreAllMocks();
		document.body.innerHTML = '';
		delete window.navigator.mediaDevices;
	} );

	async function toPhoto( state, answers ) {
		const run = await started( state || ACCESS, answers );
		tap( 'access-start' );
		keypad( '5181780' );
		submit( 'document-form' );
		await vi.waitFor( () => expect( screen() ).toBe( 'name' ) );
		typeName( 'Ana Souza' );
		submit( 'name-form' );
		submit( 'email-form' );
		return run;
	}

	it( 'offers the entry instead of a ticket, whatever the hours', async () => {
		await started( ACCESS );
		expect( screen() ).toBe( 'type' );
		expect( el( 'types' ).hidden ).toBe( true );
		expect( el( 'type-title' ).hidden ).toBe( true );
		expect( el( 'book-title' ).hidden ).toBe( true );
		expect( el( 'entry-title' ).hidden ).toBe( false );
		expect( el( 'access-card' ).hidden ).toBe( false );
	} );

	it( 'shows no entry where the queue issuer records nothing', async () => {
		const { issuer } = await started( { ...BOTH, purpose: 'queue', access: null } );
		expect( el( 'access-card' ).hidden ).toBe( true );
		click( '[data-wc-type="general"]' );
		click( '[data-wc-service="3"]' );
		expect( el( 'issue-label' ).hidden ).toBe( false );
		expect( el( 'name-access' ).hidden ).toBe( true );
		issuer.startEntry();
		expect( issuer.state().flow ).toBe( 'ticket' );
	} );

	it( 'walks the name, the fields and the photo, then records the entry', async () => {
		const cam = camera();
		const draw = canvas( PHOTO );
		const { device, issuer } = await started( ACCESS, [ answer( 201, { recorded: true } ) ] );
		tap( 'access-start' );
		expect( screen() ).toBe( 'document' );
		expect( el( 'step' ).textContent ).toBe( 'Step 1 of 5' );
		expect( el( 'chip' ).textContent ).toBe( 'Entry' );
		expect( el( 'back' ).hidden ).toBe( false );
		expect( el( 'document-optional' ).hidden ).toBe( true );
		expect( el( 'document-access' ).hidden ).toBe( false );
		submit( 'document-form' );
		expect( el( 'document-error' ).textContent ).toBe( 'Bad document.' );
		keypad( '5181780' );
		expect( el( 'document' ).textContent ).toBe( '•••••••' );
		submit( 'document-form' );
		expect( el( 'document-error' ).textContent ).toBe( 'Looking…' );

		// Nobody was found: the name is typed.
		await vi.waitFor( () => expect( screen() ).toBe( 'name' ) );
		expect( device.looked ).toEqual( [ '5181780' ] );
		expect( el( 'step' ).textContent ).toBe( 'Step 2 of 5' );
		expect( el( 'next-label' ).hidden ).toBe( false );
		expect( el( 'issue-label' ).hidden ).toBe( true );
		expect( el( 'name-access' ).hidden ).toBe( false );
		expect( el( 'name-privacy' ).hidden ).toBe( true );
		typeName( 'Ana' );
		submit( 'name-form' );
		expect( el( 'name-error' ).textContent ).toBe( 'Full name, please.' );
		typeName( ' Souza' );
		submit( 'name-form' );

		expect( screen() ).toBe( 'email' );
		expect( el( 'email-optional' ).hidden ).toBe( false );
		expect( el( 'email-access' ).hidden ).toBe( false );
		expect( el( 'email-book' ).hidden ).toBe( true );
		click( '[data-wc-key="@"]' );
		submit( 'email-form' );
		expect( el( 'email-error' ).textContent ).toBe( 'Bad e-mail.' );
		click( '[data-wc-key="@"]' );
		expect( issuer.state().email ).toBe( '@' );
		click( '[data-wc-issuer="email-form"] [data-wc-key="backspace"]' );
		expect( issuer.state().email ).toBe( '' );
		submit( 'email-form' );

		expect( screen() ).toBe( 'photo' );
		expect( el( 'photo-optional' ).hidden ).toBe( true );
		await vi.waitFor( () => expect( cam.getUserMedia ).toHaveBeenCalledWith( { video: { facingMode: 'user' }, audio: false } ) );
		await vi.waitFor( () => expect( el( 'photo-video' ).hidden ).toBe( false ) );
		tap( 'photo-next' );
		expect( el( 'photo-error' ).textContent ).toBe( 'Take the photo.' );

		frame( 1600, 1200 );
		tap( 'photo-take' );
		expect( draw ).toHaveBeenCalledWith( el( 'photo-video' ), 0, 0, PHOTO_SIDE, 600 );
		expect( window.HTMLCanvasElement.prototype.toDataURL ).toHaveBeenCalledWith( 'image/jpeg', 0.85 );
		expect( cam.tracks[ 0 ].stop ).toHaveBeenCalled();
		expect( el( 'photo-shot' ).hidden ).toBe( false );
		expect( el( 'photo-shot' ).getAttribute( 'src' ) ).toBe( PHOTO );
		expect( el( 'photo-video' ).hidden ).toBe( true );
		expect( el( 'photo-take' ).hidden ).toBe( true );
		expect( el( 'photo-retake' ).hidden ).toBe( false );
		tap( 'photo-next' );

		expect( screen() ).toBe( 'entry' );
		expect( el( 'step' ).textContent ).toBe( 'Step 5 of 5' );
		expect( el( 'entry-notice' ).textContent ).toBe( NOTICE );
		expect( el( 'entry-notice' ).hidden ).toBe( false );
		expect( el( 'entry-send-entry' ).hidden ).toBe( false );
		expect( el( 'entry-send-ticket' ).hidden ).toBe( true );
		tap( 'entry-send' );
		expect( el( 'entry-error' ).textContent ).toBe( 'Recording…' );
		expect( el( 'entry-send' ).disabled ).toBe( true );

		await vi.waitFor( () => expect( screen() ).toBe( 'entered' ) );
		expect( el( 'back' ).hidden ).toBe( true, 'The entry is made: nothing to go back to.' );
		expect( device.calls[ 1 ] ).toEqual( {
			path: 'issuer/access',
			options: { method: 'POST', body: { name: 'Ana Souza', email: '', document: '5181780', photo: PHOTO, mismatch: false } },
		} );
		// Everything typed leaves with the entry.
		const state = issuer.state();
		expect( [ state.name, state.email, state.document, state.photo, state.capture, state.flow ] ).toEqual( [ '', '', '', '', null, 'ticket' ] );
		expect( el( 'photo-shot' ).hasAttribute( 'src' ) ).toBe( false );
		expect( el( 'entered-countdown' ).textContent ).toBe( `Back in ${ IDLE_ISSUED } s.` );
		vi.advanceTimersByTime( IDLE_ISSUED * 1000 );
		expect( screen() ).toBe( 'type' );
		issuer.stop();
	} );

	it( 'takes the photo again, and ends Done at once', async () => {
		camera();
		canvas( PHOTO );
		const { issuer } = await toPhoto( ACCESS, [ answer( 201, { recorded: true } ) ] );
		await vi.waitFor( () => expect( el( 'photo-video' ).hidden ).toBe( false ) );
		frame( 640, 480 );
		tap( 'photo-take' );
		expect( issuer.state().photo ).toBe( PHOTO );
		tap( 'photo-retake' );
		expect( issuer.state().photo ).toBe( '' );
		expect( el( 'photo-shot' ).hidden ).toBe( true );
		await vi.waitFor( () => expect( el( 'photo-video' ).hidden ).toBe( false ) );
		frame( 640, 480 );
		tap( 'photo-take' );
		tap( 'photo-next' );
		tap( 'entry-send' );
		await vi.waitFor( () => expect( screen() ).toBe( 'entered' ) );
		tap( 'entered-done' );
		expect( screen() ).toBe( 'type' );
		issuer.stop();
	} );

	it( 'says when the camera cannot open or take the photo, and goes on without an optional one', async () => {
		const { issuer } = await toPhoto();
		expect( el( 'photo-error' ).textContent ).toBe( 'No camera.' );
		expect( el( 'photo-take' ).hidden ).toBe( true );
		expect( issuer.photoNext() ).toBe( false );
		issuer.stop();

		document.body.innerHTML = MARKUP;
		camera( true );
		await toPhoto();
		await vi.waitFor( () => expect( el( 'photo-error' ).textContent ).toBe( 'No camera.' ) );

		document.body.innerHTML = MARKUP;
		camera();
		vi.spyOn( window.HTMLCanvasElement.prototype, 'getContext' ).mockImplementation( () => null );
		const optional = { ...ACCESS, access: { fields: { ...FIELDS, photo: 'optional' }, notice: '' } };
		const run = await toPhoto( optional );
		await vi.waitFor( () => expect( el( 'photo-video' ).hidden ).toBe( false ) );
		tap( 'photo-take' );
		expect( el( 'photo-error' ).textContent ).toBe( 'No photo.' );
		frame( 640, 480 );
		tap( 'photo-take' );
		expect( el( 'photo-error' ).textContent ).toBe( 'No photo.' );
		expect( el( 'photo-optional' ).hidden ).toBe( false );
		tap( 'photo-next' );
		expect( screen() ).toBe( 'entry' );
		expect( el( 'entry-notice' ).hidden ).toBe( true );
		run.issuer.stop();
	} );

	it( 'refuses a JPEG the canvas cannot make', async () => {
		camera();
		canvas( 'data:,' );
		const { issuer } = await toPhoto();
		await vi.waitFor( () => expect( el( 'photo-video' ).hidden ).toBe( false ) );
		frame( 640, 480 );
		tap( 'photo-take' );
		expect( el( 'photo-error' ).textContent ).toBe( 'No photo.' );
		expect( issuer.state().photo ).toBe( '' );
		issuer.stop();
	} );

	it( 'stops the camera when the step is left, even before it opened', async () => {
		const cam = camera();
		const { issuer } = await toPhoto();
		// Back before the camera answered: its stream is closed on arrival.
		tap( 'back' );
		expect( screen() ).toBe( 'email' );
		await vi.waitFor( () => expect( cam.tracks ).toHaveLength( 1 ) );
		await vi.waitFor( () => expect( cam.tracks[ 0 ].stop ).toHaveBeenCalled() );

		// Back into the document keeps it; back past it returns to the start.
		tap( 'back' );
		expect( screen() ).toBe( 'name' );
		tap( 'back' );
		expect( screen() ).toBe( 'document' );
		expect( issuer.state().document ).toBe( '5181780' );
		submit( 'document-form' );
		await vi.waitFor( () => expect( screen() ).toBe( 'name' ) );
		submit( 'name-form' );
		submit( 'email-form' );
		await vi.waitFor( () => expect( el( 'photo-video' ).hidden ).toBe( false ) );
		tap( 'back' );
		expect( cam.tracks[ 1 ].stop ).toHaveBeenCalled();
		issuer.stop();
	} );

	it( 'opens the step a refusal names, and says what the site said otherwise', async () => {
		camera();
		canvas( PHOTO );
		const { issuer } = await toPhoto( ACCESS, [
			answer( 400, { code: 'waitcast_access_document', message: 'Check the digits.', data: { status: 400, field: 'document' } } ),
			answer( 429, { code: 'waitcast_rate_limited', message: 'Wait.' } ),
			answer( 403, { code: 'waitcast_access_unavailable', message: 'This issuer does not record access.' } ),
			answer( 500, { message: 'Internal.' } ),
			() => new Error( 'offline' ),
		] );
		await vi.waitFor( () => expect( el( 'photo-video' ).hidden ).toBe( false ) );
		frame( 640, 480 );
		tap( 'photo-take' );
		tap( 'photo-next' );
		tap( 'entry-send' );
		await vi.waitFor( () => expect( screen() ).toBe( 'document' ) );
		expect( el( 'document-error' ).textContent ).toBe( 'Check the digits.' );
		expect( issuer.state().photo ).toBe( PHOTO );

		// Eight digits are neither an RF nor a CPF.
		keypad( '2' );
		submit( 'document-form' );
		expect( el( 'document-error' ).textContent ).toBe( 'Bad document.' );
		// Eleven digits whose check digits do not match are no CPF (#795).
		keypad( '021' );
		submit( 'document-form' );
		expect( el( 'document-error' ).textContent ).toBe( 'Bad document.' );
		click( '[data-keypad][data-wc-key="backspace"]' );
		keypad( '0' );
		expect( issuer.state().document ).toBe( '51817802020' );
		submit( 'document-form' );
		await vi.waitFor( () => expect( screen() ).toBe( 'name' ) );
		submit( 'name-form' );
		submit( 'email-form' );
		expect( screen() ).toBe( 'photo' );
		tap( 'photo-next' );

		tap( 'entry-send' );
		await vi.waitFor( () => expect( el( 'entry-error' ).textContent ).toBe( 'Wait a moment.' ) );
		expect( el( 'entry-send' ).disabled ).toBe( false );
		tap( 'entry-send' );
		await vi.waitFor( () => expect( el( 'entry-error' ).textContent ).toBe( 'This issuer does not record access.' ) );
		tap( 'entry-send' );
		await vi.waitFor( () => expect( el( 'entry-error' ).textContent ).toBe( 'Could not record.' ) );
		tap( 'entry-send' );
		await vi.waitFor( () => expect( el( 'entry-error' ).textContent ).toBe( 'Could not record.' ) );
		expect( screen() ).toBe( 'entry' );
		issuer.stop();
	} );

	it( 'returns to the start from the first step, and after a while away', async () => {
		const { issuer } = await started( ACCESS );
		tap( 'access-start' );
		keypad( '5181780' );
		tap( 'back' );
		expect( screen() ).toBe( 'type' );
		expect( issuer.state().document ).toBe( '' );
		expect( issuer.state().capture ).toBe( null );

		tap( 'access-start' );
		keypad( '5181780' );
		submit( 'document-form' );
		await vi.waitFor( () => expect( screen() ).toBe( 'name' ) );
		typeName( 'Ana Souza' );
		vi.advanceTimersByTime( IDLE_STEPS );
		expect( screen() ).toBe( 'type' );
		expect( issuer.state().name ).toBe( '' );
		issuer.stop();
	} );
} );

describe( 'an entry with a ticket (#377)', () => {
	const CODE = 'https://example.org/valid/#token=' + 'ab'.repeat( 32 );
	const ISSUED = { code: 'A020', type: 'general', service: 'Matrícula', ahead: 0, minutes: 0 };
	const LEAN = { ...BOTH, access: { fields: { document: 'required', email: 'off', photo: 'off' }, notice: '' } };

	beforeEach( () => {
		vi.useFakeTimers( { toFake: [ 'setTimeout', 'setInterval', 'clearTimeout', 'clearInterval' ] } );
		window.localStorage.clear();
		document.body.innerHTML = MARKUP;
	} );

	afterEach( () => {
		vi.useRealTimers();
		vi.restoreAllMocks();
		document.body.innerHTML = '';
	} );

	it( 'asks the fields after the name, and issues the ticket with them', async () => {
		const { device, issuer } = await started( LEAN, [ answer( 201, ISSUED ) ] );
		expect( el( 'access-card' ).hidden ).toBe( true );
		expect( el( 'types' ).hidden ).toBe( false );
		click( '[data-wc-type="priority"]' );
		click( '[data-wc-service="3"]' );
		expect( el( 'next-label' ).hidden ).toBe( false );
		expect( el( 'name-access' ).hidden ).toBe( false );
		submit( 'name-form' );
		expect( el( 'name-error' ).textContent ).toBe( 'Full name, please.' );
		typeName( 'Ana Souza' );
		submit( 'name-form' );

		expect( screen() ).toBe( 'document' );
		expect( el( 'step' ).textContent ).toBe( 'Step 1 of 2' );
		expect( el( 'chip' ).textContent ).toBe( 'Priority · Matrícula' );
		expect( el( 'chip' ).classList.contains( 'is-priority' ) ).toBe( true );

		// Back from the first field returns to the name, which stays.
		tap( 'back' );
		expect( screen() ).toBe( 'name' );
		expect( issuer.state().name ).toBe( 'Ana Souza' );
		expect( issuer.state().flow ).toBe( 'ticket' );
		submit( 'name-form' );

		keypad( '51817842080' );
		submit( 'document-form' );
		await vi.waitFor( () => expect( screen() ).toBe( 'entry' ) );
		expect( el( 'entry-send-ticket' ).hidden ).toBe( false );
		expect( el( 'entry-send-entry' ).hidden ).toBe( true );
		tap( 'entry-send' );
		expect( el( 'entry-error' ).textContent ).toBe( 'Issuing…' );
		await vi.waitFor( () => expect( screen() ).toBe( 'issued' ) );
		expect( device.calls[ 1 ] ).toEqual( {
			path: 'issuer/tickets',
			options: { method: 'POST', body: { service: 3, type: 'priority', name: 'Ana Souza', email: '', document: '51817842080', photo: '', mismatch: false } },
		} );
		expect( issuer.state().document ).toBe( '' );
		issuer.stop();
	} );

	it( 'opens the field a refusal names, and keeps a refusal of the ticket on the confirmation', async () => {
		const { issuer } = await started( LEAN, [
			answer( 400, { code: 'waitcast_access_document', message: 'Check the digits.', data: { status: 400, field: 'document' } } ),
			answer( 400, { code: 'waitcast_service_closed', message: 'Closed.', data: { status: 400 } } ),
			answer( 429, {} ),
			() => new Error( 'offline' ),
		] );
		click( '[data-wc-type="general"]' );
		click( '[data-wc-service="3"]' );
		typeName( 'Ana Souza' );
		submit( 'name-form' );
		keypad( '5181780' );
		submit( 'document-form' );
		await vi.waitFor( () => expect( screen() ).toBe( 'entry' ) );
		tap( 'entry-send' );
		await vi.waitFor( () => expect( screen() ).toBe( 'document' ) );
		expect( el( 'document-error' ).textContent ).toBe( 'Check the digits.' );
		submit( 'document-form' );
		await vi.waitFor( () => expect( screen() ).toBe( 'entry' ) );
		tap( 'entry-send' );
		await vi.waitFor( () => expect( el( 'entry-error' ).textContent ).toBe( 'Closed.' ) );
		tap( 'entry-send' );
		await vi.waitFor( () => expect( el( 'entry-error' ).textContent ).toBe( 'Wait a moment.' ) );
		tap( 'entry-send' );
		await vi.waitFor( () => expect( el( 'entry-error' ).textContent ).toBe( 'Could not issue.' ) );
		issuer.stop();
	} );

	it( 'asks the fields after a booking is read, and issues with its code', async () => {
		const { device, issuer } = await started( LEAN, [
			answer( 200, { name: 'Maria S.', service: 3, services: [] } ),
			answer( 400, { code: 'waitcast_access_document', message: 'Check the digits.', data: { status: 400, field: 'document' } } ),
			answer( 201, ISSUED ),
		] );
		tap( 'schedule-card' );
		el( 'booking-code' ).value = CODE;
		submit( 'booking-form' );
		await vi.waitFor( () => expect( screen() ).toBe( 'type' ) );
		click( '[data-wc-type="general"]' );
		expect( screen() ).toBe( 'document' );
		expect( el( 'step' ).textContent ).toBe( 'Step 1 of 2' );

		// Back to the kind keeps the booking read.
		tap( 'back' );
		expect( screen() ).toBe( 'type' );
		expect( issuer.state().booking.code ).toBe( CODE );
		click( '[data-wc-type="general"]' );

		keypad( '5181780' );
		submit( 'document-form' );
		await vi.waitFor( () => expect( screen() ).toBe( 'entry' ) );
		tap( 'entry-send' );
		await vi.waitFor( () => expect( screen() ).toBe( 'document' ) );
		expect( el( 'document-error' ).textContent ).toBe( 'Check the digits.' );
		submit( 'document-form' );
		await vi.waitFor( () => expect( screen() ).toBe( 'entry' ) );
		tap( 'entry-send' );
		await vi.waitFor( () => expect( screen() ).toBe( 'issued' ) );
		expect( device.calls[ 3 ] ).toEqual( {
			path: 'issuer/booking/ticket',
			options: { method: 'POST', body: { code: CODE, service: 3, type: 'general', email: '', document: '5181780', photo: '', mismatch: false } },
		} );
		expect( issuer.state().booking ).toBe( null );
		issuer.stop();
	} );

	it( 'returns to the service from the first field of a booking with no service linked', async () => {
		const { issuer } = await started( LEAN, [ answer( 200, { name: 'Maria S.', service: null, services: [] } ) ] );
		tap( 'schedule-card' );
		el( 'booking-code' ).value = CODE;
		submit( 'booking-form' );
		await vi.waitFor( () => expect( screen() ).toBe( 'type' ) );
		click( '[data-wc-type="general"]' );
		expect( screen() ).toBe( 'service' );
		click( '[data-wc-service="3"]' );
		expect( screen() ).toBe( 'document' );
		tap( 'back' );
		expect( screen() ).toBe( 'service' );
		expect( issuer.state().flow ).toBe( 'ticket' );
		issuer.stop();
	} );
} );

describe( 'a recurring visitor (#379)', () => {
	const FOUND = { found: true, first_name: 'Ana', photo: PHOTO, photo_due: false };
	const OPTIONAL = { ...ACCESS, access: { fields: { document: 'required', email: 'optional', photo: 'optional' }, notice: '' } };

	beforeEach( () => {
		vi.useFakeTimers( { toFake: [ 'setTimeout', 'setInterval', 'clearTimeout', 'clearInterval' ] } );
		window.localStorage.clear();
		document.body.innerHTML = MARKUP;
		vi.spyOn( window.HTMLMediaElement.prototype, 'play' ).mockImplementation( () => Promise.resolve() );
	} );

	afterEach( () => {
		vi.useRealTimers();
		vi.restoreAllMocks();
		document.body.innerHTML = '';
		delete window.navigator.mediaDevices;
	} );

	async function toKnown( state, found, answers ) {
		const run = await started( state, answers, [ answer( 200, found ) ] );
		tap( 'access-start' );
		keypad( '5181780' );
		submit( 'document-form' );
		await vi.waitFor( () => expect( screen() ).toBe( 'known' ) );
		return run;
	}

	it( 'shows the first name and the photo, and records without typing again', async () => {
		const { device, issuer } = await toKnown( OPTIONAL, FOUND, [ answer( 201, { recorded: true } ) ] );
		expect( el( 'known-name' ).textContent ).toBe( 'Ana' );
		expect( el( 'known-photo' ).getAttribute( 'src' ) ).toBe( PHOTO );
		expect( el( 'known-frame' ).hidden ).toBe( false );
		expect( el( 'known-compare' ).hidden ).toBe( false );
		expect( el( 'known-due' ).hidden ).toBe( true );
		expect( el( 'known-other' ).hidden ).toBe( false );
		expect( el( 'step' ).textContent ).toBe( 'Step 2 of 6' );
		tap( 'known-continue' );
		expect( screen() ).toBe( 'entry' );
		expect( el( 'step' ).textContent ).toBe( 'Step 3 of 3' );
		tap( 'entry-send' );
		await vi.waitFor( () => expect( screen() ).toBe( 'entered' ) );
		expect( device.calls[ 1 ].options.body ).toEqual( { name: '', email: '', document: '5181780', photo: '', mismatch: false } );
		expect( el( 'known-photo' ).hasAttribute( 'src' ) ).toBe( false );
		issuer.stop();
	} );

	it( 'asks a new photo when the one on record is a year old, even where it is optional', async () => {
		camera();
		canvas( PHOTO );
		const { issuer } = await toKnown( OPTIONAL, { ...FOUND, photo_due: true } );
		expect( el( 'known-due' ).hidden ).toBe( false );
		tap( 'known-continue' );
		expect( screen() ).toBe( 'photo' );
		tap( 'photo-next' );
		expect( el( 'photo-error' ).textContent ).toBe( 'Take the photo.' );
		await vi.waitFor( () => expect( el( 'photo-video' ).hidden ).toBe( false ) );
		frame( 640, 480 );
		tap( 'photo-take' );
		tap( 'photo-next' );
		expect( screen() ).toBe( 'entry' );
		issuer.stop();
	} );

	it( 'takes a new photo marked as not matching, and forgets the visitor on Back', async () => {
		camera();
		canvas( PHOTO );
		const { device, issuer } = await toKnown( OPTIONAL, FOUND, [ answer( 201, { recorded: true } ) ] );
		tap( 'known-other' );
		expect( screen() ).toBe( 'photo' );
		tap( 'photo-next' );
		expect( el( 'photo-error' ).textContent ).toBe( 'Take the photo.' );

		// Back to the visitor and back again to the CPF or RF forgets them.
		tap( 'back' );
		expect( screen() ).toBe( 'known' );
		tap( 'back' );
		expect( screen() ).toBe( 'document' );
		expect( el( 'known-photo' ).hasAttribute( 'src' ) ).toBe( false );
		expect( issuer.state().capture.steps ).toEqual( [ 'document', 'name', 'email', 'photo', 'entry' ] );

		submit( 'document-form' );
		await vi.waitFor( () => expect( screen() ).toBe( 'name' ) );
		expect( device.looked ).toEqual( [ '5181780', '5181780' ] );
		issuer.stop();

		document.body.innerHTML = MARKUP;
		const again = await toKnown( OPTIONAL, FOUND, [ answer( 201, { recorded: true } ) ] );
		tap( 'known-other' );
		await vi.waitFor( () => expect( el( 'photo-video' ).hidden ).toBe( false ) );
		frame( 640, 480 );
		tap( 'photo-take' );
		tap( 'photo-next' );
		tap( 'entry-send' );
		await vi.waitFor( () => expect( screen() ).toBe( 'entered' ) );
		expect( again.device.calls[ 1 ].options.body ).toEqual( { name: '', email: '', document: '5181780', photo: PHOTO, mismatch: true } );
		again.issuer.stop();
	} );

	it( 'offers no photo where the issuer takes none, or the record has none', async () => {
		const off = { ...ACCESS, access: { fields: { document: 'required', email: 'off', photo: 'off' }, notice: '' } };
		const { issuer } = await toKnown( off, { ...FOUND, photo: null, photo_due: true } );
		expect( el( 'known-frame' ).hidden ).toBe( true );
		expect( el( 'known-compare' ).hidden ).toBe( true );
		expect( el( 'known-due' ).hidden ).toBe( true );
		expect( el( 'known-other' ).hidden ).toBe( true );
		tap( 'known-continue' );
		expect( screen() ).toBe( 'entry' );
		issuer.stop();
	} );

	it( 'goes on to type the data when the lookup is refused or fails, and names a bad document', async () => {
		const { issuer } = await started( OPTIONAL, [], [
			answer( 429, { code: 'waitcast_access_lookup_limit' } ),
			() => new Error( 'offline' ),
			answer( 400, { code: 'waitcast_access_document', message: 'Check the digits.' } ),
			answer( 400, {} ),
		] );
		tap( 'access-start' );
		keypad( '5181780' );
		submit( 'document-form' );
		await vi.waitFor( () => expect( screen() ).toBe( 'name' ) );
		tap( 'back' );
		submit( 'document-form' );
		await vi.waitFor( () => expect( screen() ).toBe( 'name' ) );
		tap( 'back' );
		submit( 'document-form' );
		await vi.waitFor( () => expect( el( 'document-error' ).textContent ).toBe( 'Check the digits.' ) );
		expect( screen() ).toBe( 'document' );
		submit( 'document-form' );
		await vi.waitFor( () => expect( el( 'document-error' ).textContent ).toBe( 'Bad document.' ) );
		issuer.stop();
	} );

	it( 'looks one document up at a time, with its button off until the answer', async () => {
		let release;
		const { device } = await started( OPTIONAL, [], [
			() => ( { status: 200, data: { found: false } } ),
		] );
		const lookup = device.request.getMockImplementation();
		device.request.mockImplementation( ( path, options ) => {
			if ( 'issuer/access/lookup' !== path ) {
				return lookup( path, options );
			}
			device.looked.push( options.body.document );
			return new Promise( ( resolve ) => {
				release = () => resolve( { ok: true, status: 200, data: { found: false } } );
			} );
		} );
		el( 'document-form' ).insertAdjacentHTML( 'beforeend', '<button type="submit" data-wc-issuer="document-next">Next</button>' );
		tap( 'access-start' );
		keypad( '5181780' );
		submit( 'document-form' );
		expect( el( 'document-next' ).disabled ).toBe( true );
		submit( 'document-form' );
		expect( device.looked ).toEqual( [ '5181780' ] );
		release();
		await vi.waitFor( () => expect( screen() ).toBe( 'name' ) );
		expect( el( 'document-next' ).disabled ).toBe( false );
	} );
} );

describe( 'the lookup and the steps of an entry (#802)', () => {
	const FOUND = { found: true, first_name: 'Ana', photo: PHOTO, photo_due: true };
	const OPTIONAL = { ...ACCESS, access: { fields: { document: 'required', email: 'optional', photo: 'optional' }, notice: '' } };
	const NO_PHOTO = { ...ACCESS, access: { fields: { document: 'required', email: 'optional', photo: 'off' }, notice: '' } };

	beforeEach( () => {
		vi.useFakeTimers( { toFake: [ 'setTimeout', 'setInterval', 'clearTimeout', 'clearInterval' ] } );
		window.localStorage.clear();
		document.body.innerHTML = MARKUP;
	} );

	afterEach( () => {
		vi.useRealTimers();
		vi.restoreAllMocks();
		document.body.innerHTML = '';
	} );

	// A lookup held open until the test answers it.
	function held( device ) {
		const pending = {};
		const lookup = device.request.getMockImplementation();
		device.request.mockImplementation( ( path, options ) => {
			if ( 'issuer/access/lookup' !== path ) {
				return lookup( path, options );
			}
			return new Promise( ( resolve, reject ) => {
				pending.resolve = ( data ) => resolve( { ok: true, status: 200, data } );
				pending.reject = () => reject( new Error( 'offline' ) );
			} );
		} );
		return pending;
	}

	it( 'posts the digits, and says whether the visitor was found', async () => {
		const { device, issuer } = await started( OPTIONAL, [], [
			answer( 200, FOUND ),
			answer( 200, { found: false } ),
			answer( 400, {} ),
			() => new Error( 'offline' ),
		] );
		tap( 'access-start' );
		keypad( '5181780' );
		expect( await issuer.documentNext() ).toBe( true );
		expect( screen() ).toBe( 'known' );
		const call = device.request.mock.calls.find( ( made ) => 'issuer/access/lookup' === made[ 0 ] );
		expect( call[ 1 ] ).toEqual( { method: 'POST', body: { document: '5181780' } } );
		tap( 'back' );
		expect( await issuer.documentNext() ).toBe( false );
		expect( screen() ).toBe( 'name' );
		tap( 'back' );
		expect( await issuer.documentNext() ).toBe( false );
		expect( screen() ).toBe( 'document' );
		expect( await issuer.documentNext() ).toBe( false );
		expect( screen() ).toBe( 'name' );
		issuer.stop();
	} );

	it( 'does not open a visitor the site did not answer for', async () => {
		const { issuer } = await started( OPTIONAL, [], [ answer( 500, FOUND ) ] );
		tap( 'access-start' );
		keypad( '5181780' );
		expect( await issuer.documentNext() ).toBe( false );
		expect( screen() ).toBe( 'name' );
		issuer.stop();
	} );

	it( 'drops an answer that comes after the step was left', async () => {
		const { device, issuer } = await started( OPTIONAL );
		const pending = held( device );
		tap( 'access-start' );
		keypad( '5181780' );
		const found = issuer.documentNext();
		// The optional e-mail moves the entry on from the CPF or RF step.
		issuer.emailNext();
		expect( screen() ).toBe( 'name' );
		pending.resolve( FOUND );
		expect( await found ).toBe( false );
		expect( screen() ).toBe( 'name' );

		tap( 'back' );
		const failed = issuer.documentNext();
		issuer.emailNext();
		pending.reject();
		expect( await failed ).toBe( false );
		expect( screen() ).toBe( 'name' );
		issuer.stop();
	} );

	it( 'answers a failed lookup on the step with the data to type', async () => {
		const { device, issuer } = await started( OPTIONAL );
		const pending = held( device );
		tap( 'access-start' );
		keypad( '5181780' );
		const failed = issuer.documentNext();
		pending.reject();
		expect( await failed ).toBe( false );
		expect( screen() ).toBe( 'name' );
		issuer.stop();
	} );

	it( 'shows the photo on record but asks no new one where the issuer takes none', async () => {
		const { issuer } = await started( NO_PHOTO, [], [ answer( 200, FOUND ), answer( 200, { ...FOUND, photo: null } ) ] );
		tap( 'access-start' );
		keypad( '5181780' );
		await issuer.documentNext();
		expect( screen() ).toBe( 'known' );
		expect( el( 'known-frame' ).hidden ).toBe( false );
		expect( el( 'known-due' ).hidden ).toBe( true );
		expect( el( 'known-other' ).hidden ).toBe( true );
		tap( 'back' );
		await issuer.documentNext();
		expect( el( 'known-photo' ).hasAttribute( 'src' ) ).toBe( false );
		expect( el( 'known-frame' ).hidden ).toBe( true );
		issuer.stop();
	} );

	it( 'opens the found visitor without a picture element', async () => {
		el( 'known-photo' ).remove();
		const { issuer } = await started( OPTIONAL, [], [ answer( 200, FOUND ) ] );
		tap( 'access-start' );
		keypad( '5181780' );
		expect( await issuer.documentNext() ).toBe( true );
		expect( el( 'known-name' ).textContent ).toBe( 'Ana' );
		issuer.stop();
	} );

	it( 'moves only between the entry\'s own steps', async () => {
		const { issuer } = await started( OPTIONAL );
		// No entry yet: an optional photo left out goes nowhere.
		expect( () => issuer.photoNext() ).not.toThrow();
		expect( screen() ).toBe( 'type' );
		tap( 'access-start' );
		keypad( '5181780' );
		await issuer.documentNext();
		typeName( 'Ana Souza' );
		submit( 'name-form' );
		submit( 'email-form' );
		issuer.photoNext();
		expect( screen() ).toBe( 'entry' );
		// The confirmation is the last step: nothing follows it.
		issuer.emailNext();
		expect( screen() ).toBe( 'entry' );
		issuer.stop();
	} );

	it( 'shows the chip and marks only a priority ticket', async () => {
		const lean = { ...BOTH, access: { fields: { document: 'required', email: 'off', photo: 'off' }, notice: '' } };
		const { issuer } = await started( lean );
		click( '[data-wc-type="general"]' );
		click( '[data-wc-service="3"]' );
		typeName( 'Ana Souza' );
		submit( 'name-form' );
		expect( screen() ).toBe( 'document' );
		expect( el( 'chip' ).hidden ).toBe( false );
		expect( el( 'chip' ).textContent ).toBe( 'General · Matrícula' );
		expect( el( 'chip' ).classList.contains( 'is-priority' ) ).toBe( false );
		issuer.stop();
	} );

	it( 'walks an entry with no chip on the screen', async () => {
		el( 'chip' ).remove();
		const { issuer } = await started( OPTIONAL );
		tap( 'access-start' );
		expect( screen() ).toBe( 'document' );
		expect( el( 'step' ).textContent ).toBe( 'Step 1 of 5' );
		issuer.stop();
	} );
} );

describe( 'the typed fields and the photo of an entry (#802)', () => {
	const OPTIONAL = { ...ACCESS, access: { fields: { document: 'optional', email: 'optional', photo: 'optional' } } };

	beforeEach( () => {
		vi.useFakeTimers( { toFake: [ 'setTimeout', 'setInterval', 'clearTimeout', 'clearInterval' ] } );
		window.localStorage.clear();
		document.body.innerHTML = MARKUP;
	} );

	afterEach( () => {
		vi.useRealTimers();
		vi.restoreAllMocks();
		document.body.innerHTML = '';
		delete window.navigator.mediaDevices;
	} );

	// A camera whose every opening waits for the test.
	function heldCamera() {
		const opens = [];
		const getUserMedia = vi.fn( () => new Promise( ( resolve, reject ) => {
			const track = { stop: vi.fn() };
			opens.push( { track, open: () => resolve( { getTracks: () => [ track ] } ), refuse: () => reject( new Error( 'NotAllowedError' ) ) } );
		} ) );
		Object.defineProperty( window.navigator, 'mediaDevices', { configurable: true, value: { getUserMedia } } );
		return opens;
	}

	async function toPhotoStep( state ) {
		const run = await started( state || OPTIONAL );
		tap( 'access-start' );
		submit( 'document-form' );
		typeName( 'Ana Souza' );
		submit( 'name-form' );
		submit( 'email-form' );
		expect( screen() ).toBe( 'photo' );
		return run;
	}

	it( 'leaves an empty optional field out, and checks one that was typed', async () => {
		const { issuer } = await started( OPTIONAL );
		tap( 'access-start' );
		expect( issuer.documentNext() ).toBe( true );
		typeName( 'Ana Souza' );
		submit( 'name-form' );
		expect( issuer.emailNext() ).toBe( true );
		expect( screen() ).toBe( 'photo' );
		tap( 'back' );
		'ana@'.split( '' ).forEach( ( key ) => issuer.press( key ) );
		expect( issuer.emailNext() ).toBe( false );
		expect( el( 'email-error' ).textContent ).toBe( 'Bad e-mail.' );
		'x.org'.split( '' ).forEach( ( key ) => issuer.press( key ) );
		expect( issuer.emailNext() ).toBe( true );
		expect( screen() ).toBe( 'photo' );

		// Back to the empty CPF or RF: the e-mail typed does not make it typed.
		tap( 'back' );
		tap( 'back' );
		tap( 'back' );
		expect( screen() ).toBe( 'document' );
		expect( issuer.documentNext() ).toBe( true );
		expect( screen() ).toBe( 'name' );
		issuer.stop();
	} );

	it( 'says there is no camera where the browser offers none to open', async () => {
		Object.defineProperty( window.navigator, 'mediaDevices', { configurable: true, value: {} } );
		const { issuer } = await toPhotoStep();
		expect( el( 'photo-error' ).textContent ).toBe( 'No camera.' );
		expect( el( 'photo-take' ).hidden ).toBe( true );
		await expect( issuer.retakePhoto() ).resolves.toBe( false );
		issuer.stop();
	} );

	it( 'hides the button and answers false when the camera is refused', async () => {
		const opens = heldCamera();
		const { issuer } = await toPhotoStep();
		const retaken = issuer.retakePhoto();
		opens[ 1 ].refuse();
		await expect( retaken ).resolves.toBe( false );
		expect( el( 'photo-take' ).hidden ).toBe( true );
		issuer.stop();
	} );

	it( 'closes a camera that opens after the step was left or the photo taken', async () => {
		const opens = heldCamera();
		canvas( PHOTO );
		const { issuer } = await toPhotoStep();
		const late = issuer.retakePhoto();
		opens[ 1 ].open();
		await expect( late ).resolves.toBe( true );
		frame( 640, 480 );
		expect( issuer.takePhoto() ).toBe( true );
		expect( opens[ 1 ].track.stop ).toHaveBeenCalled();
		opens[ 0 ].open();
		await vi.waitFor( () => expect( opens[ 0 ].track.stop ).toHaveBeenCalled() );
		expect( el( 'photo-video' ).srcObject ).toBe( null );
		expect( el( 'photo-video' ).hidden ).toBe( true );

		const away = issuer.retakePhoto();
		tap( 'back' );
		opens[ 2 ].open();
		await expect( away ).resolves.toBe( false );
		expect( opens[ 2 ].track.stop ).toHaveBeenCalled();
		issuer.stop();
	} );

	it( 'lets go of the camera stream when the step is left', async () => {
		const opens = heldCamera();
		const { issuer } = await toPhotoStep();
		opens[ 0 ].open();
		await vi.waitFor( () => expect( el( 'photo-video' ).srcObject ).not.toBe( null ) );
		tap( 'back' );
		expect( el( 'photo-video' ).srcObject ).toBe( null );
		issuer.stop();
	} );

	it( 'quiets a refused playback, and plays where play() returns nothing', async () => {
		const quiet = vi.fn();
		const play = vi.spyOn( window.HTMLMediaElement.prototype, 'play' ).mockImplementation( () => ( { catch: quiet } ) );
		const opens = heldCamera();
		const { issuer } = await toPhotoStep();
		opens[ 0 ].open();
		await vi.waitFor( () => expect( quiet ).toHaveBeenCalled() );
		play.mockImplementation( () => undefined );
		const retaken = issuer.retakePhoto();
		opens[ 1 ].open();
		await expect( retaken ).resolves.toBe( true );
		play.mockImplementation( () => ( {} ) );
		const plain = issuer.retakePhoto();
		opens[ 2 ].open();
		await expect( plain ).resolves.toBe( true );
		issuer.stop();
	} );

	it( 'takes a photo only from an open camera with a picture, and through a 2D canvas', async () => {
		vi.spyOn( window.HTMLMediaElement.prototype, 'play' ).mockImplementation( () => Promise.resolve() );
		const opens = heldCamera();
		canvas( PHOTO );
		const { issuer } = await toPhotoStep();
		frame( 640, 480 );
		expect( issuer.takePhoto() ).toBe( false );
		expect( el( 'photo-error' ).textContent ).toBe( 'No photo.' );
		opens[ 0 ].open();
		await vi.waitFor( () => expect( el( 'photo-video' ).hidden ).toBe( false ) );
		frame( 640, 0 );
		expect( issuer.takePhoto() ).toBe( false );
		frame( 640, 480 );
		expect( issuer.takePhoto() ).toBe( true );
		expect( window.HTMLCanvasElement.prototype.getContext ).toHaveBeenCalledWith( '2d' );
		expect( el( 'photo-error' ).textContent ).toBe( '' );

		// Again: what the last try said leaves with it.
		el( 'photo-error' ).textContent = 'No photo.';
		const again = issuer.retakePhoto();
		expect( el( 'photo-error' ).textContent ).toBe( '' );
		opens[ 1 ].open();
		await again;
		window.HTMLCanvasElement.prototype.getContext.mockImplementation( () => null );
		expect( issuer.takePhoto() ).toBe( false );
		expect( el( 'photo-error' ).textContent ).toBe( 'No photo.' );
		window.HTMLCanvasElement.prototype.getContext.mockImplementation( () => ( { drawImage: vi.fn() } ) );
		window.HTMLCanvasElement.prototype.toDataURL.mockImplementation( () => 'data:,' );
		expect( issuer.takePhoto() ).toBe( false );
		issuer.stop();
	} );

	it( 'shows a photo taken without the picture or the video on the page', async () => {
		vi.spyOn( window.HTMLMediaElement.prototype, 'play' ).mockImplementation( () => Promise.resolve() );
		el( 'photo-shot' ).remove();
		const opens = heldCamera();
		canvas( PHOTO );
		const { issuer } = await toPhotoStep();
		opens[ 0 ].open();
		await vi.waitFor( () => expect( el( 'photo-video' ).hidden ).toBe( false ) );
		frame( 640, 480 );
		expect( issuer.takePhoto() ).toBe( true );
		expect( issuer.photoNext() ).toBe( true );
		expect( screen() ).toBe( 'entry' );
		el( 'photo-video' ).remove();
		tap( 'back' );
		expect( screen() ).toBe( 'photo' );
		expect( el( 'photo-retake' ).hidden ).toBe( false );
		const again = issuer.retakePhoto();
		opens[ 1 ].open();
		await expect( again ).resolves.toBe( true );
		issuer.stop();
	} );

	it( 'asks a new photo only when the one on record is due and there is one', async () => {
		const known = { found: true, first_name: 'Ana', photo: null, photo_due: true };
		heldCamera();
		const run = await started( { ...OPTIONAL, access: { fields: { document: 'required', email: 'optional', photo: 'optional' } } }, [], [ answer( 200, known ), answer( 200, { ...known, photo: PHOTO, photo_due: false } ) ] );
		tap( 'access-start' );
		keypad( '5181780' );
		await run.issuer.documentNext();
		tap( 'known-continue' );
		expect( screen() ).toBe( 'photo' );
		expect( run.issuer.photoNext() ).toBe( true );
		expect( screen() ).toBe( 'entry' );

		tap( 'back' );
		tap( 'back' );
		tap( 'back' );
		expect( screen() ).toBe( 'document' );
		await run.issuer.documentNext();
		expect( screen() ).toBe( 'known' );
		// A photo on record that is not due asks for none.
		expect( run.issuer.photoNext() ).toBe( true );
		expect( el( 'photo-error' ).textContent ).toBe( '' );
		run.issuer.stop();
	} );

	it( 'says nothing on the confirmation where the issuer has no notice', async () => {
		const { issuer } = await started( { ...OPTIONAL, access: { fields: { document: 'off', email: 'off', photo: 'off' } } } );
		tap( 'access-start' );
		typeName( 'Ana Souza' );
		submit( 'name-form' );
		expect( screen() ).toBe( 'entry' );
		expect( el( 'entry-notice' ).textContent ).toBe( '' );
		expect( el( 'entry-notice' ).hidden ).toBe( true );
		issuer.stop();
	} );
} );

describe( 'sending an entry (#802)', () => {
	const LIGHT = { ...ACCESS, access: { fields: { document: 'optional', email: 'off', photo: 'off' }, notice: '' } };

	beforeEach( () => {
		vi.useFakeTimers( { toFake: [ 'setTimeout', 'setInterval', 'clearTimeout', 'clearInterval' ] } );
		window.localStorage.clear();
		document.body.innerHTML = MARKUP;
	} );

	afterEach( () => {
		vi.useRealTimers();
		vi.restoreAllMocks();
		document.body.innerHTML = '';
	} );

	async function toEntry( answers, state ) {
		const run = await started( state || LIGHT, answers );
		tap( 'access-start' );
		submit( 'document-form' );
		typeName( 'Ana Souza' );
		submit( 'name-form' );
		expect( screen() ).toBe( 'entry' );
		return run;
	}

	it( 'sends one entry at a time', async () => {
		const { device, issuer } = await toEntry();
		let release;
		device.request.mockImplementationOnce( () => new Promise( ( resolve ) => {
			release = () => resolve( { ok: true, status: 201, data: { recorded: true } } );
		} ) );
		tap( 'entry-send' );
		tap( 'entry-send' );
		expect( device.request.mock.calls.filter( ( made ) => 'issuer/access' === made[ 0 ] ) ).toHaveLength( 1 );
		release();
		await vi.waitFor( () => expect( screen() ).toBe( 'entered' ) );
		issuer.stop();
	} );

	it( 'opens only a field the refusal names with a 400, and frees the button', async () => {
		const { device, issuer } = await toEntry( [
			answer( 403, { message: 'Refused.', data: { status: 403, field: 'document' } } ),
			answer( 400, { data: { status: 400, field: 'document' } } ),
			answer( 201, { recorded: true } ),
		] );
		tap( 'entry-send' );
		await vi.waitFor( () => expect( el( 'entry-error' ).textContent ).toBe( 'Refused.' ) );
		expect( screen() ).toBe( 'entry' );
		tap( 'entry-send' );
		await vi.waitFor( () => expect( screen() ).toBe( 'document' ) );
		expect( el( 'document-error' ).textContent ).toBe( '' );
		submit( 'document-form' );
		submit( 'name-form' );
		expect( screen() ).toBe( 'entry' );
		expect( el( 'entry-send' ).disabled ).toBe( false );
		tap( 'entry-send' );
		await vi.waitFor( () => expect( screen() ).toBe( 'entered' ) );
		expect( device.calls.filter( ( made ) => 'issuer/access' === made.path ) ).toHaveLength( 3 );
		issuer.stop();
	} );

	it( 'counts down to the start a second at a time', async () => {
		const { issuer } = await toEntry( [ answer( 201, { recorded: true } ) ] );
		tap( 'entry-send' );
		await vi.waitFor( () => expect( screen() ).toBe( 'entered' ) );
		vi.advanceTimersByTime( 1000 );
		expect( screen() ).toBe( 'entered' );
		expect( el( 'entered-countdown' ).textContent ).toBe( `Back in ${ IDLE_ISSUED - 1 } s.` );
		vi.advanceTimersByTime( ( IDLE_ISSUED - 1 ) * 1000 );
		expect( screen() ).toBe( 'type' );
		issuer.stop();
	} );

	it( 'begins an entry only at an access issuer with its fields, and from a clean start', async () => {
		const both = await started( BOTH );
		both.issuer.startEntry();
		expect( both.issuer.state().flow ).toBe( 'ticket' );
		both.issuer.stop();

		document.body.innerHTML = MARKUP;
		const bare = await started( { ...ACCESS, access: null } );
		bare.issuer.startEntry();
		expect( bare.issuer.state().flow ).toBe( 'ticket' );
		bare.issuer.stop();

		document.body.innerHTML = MARKUP;
		const { issuer } = await toEntry();
		issuer.startEntry();
		expect( issuer.state().name ).toBe( '' );
		expect( screen() ).toBe( 'document' );
		issuer.stop();
	} );
} );

describe( 'issuing a ticket with an entry (#802)', () => {
	const LEAN = { ...BOTH, access: { fields: { document: 'optional', email: 'off', photo: 'off' }, notice: '' } };

	beforeEach( () => {
		vi.useFakeTimers( { toFake: [ 'setTimeout', 'setInterval', 'clearTimeout', 'clearInterval' ] } );
		window.localStorage.clear();
		document.body.innerHTML = MARKUP;
	} );

	afterEach( () => {
		vi.useRealTimers();
		vi.restoreAllMocks();
		document.body.innerHTML = '';
	} );

	it( 'holds the confirmation while the ticket is out, and frees it after a refusal', async () => {
		const { device, issuer } = await started( LEAN );
		click( '[data-wc-type="general"]' );
		click( '[data-wc-service="3"]' );
		typeName( 'Ana Souza' );
		submit( 'name-form' );
		submit( 'document-form' );
		expect( screen() ).toBe( 'entry' );
		let release;
		device.request.mockImplementationOnce( () => new Promise( ( resolve ) => {
			release = () => resolve( { ok: false, status: 400, data: { message: 'Check it.', data: { status: 400, field: 'document' } } } );
		} ) );
		const sent = issuer.issue();
		expect( el( 'entry-send' ).disabled ).toBe( true );
		release();
		await expect( sent ).resolves.toBe( false );
		expect( screen() ).toBe( 'document' );
		expect( el( 'entry-send' ).disabled ).toBe( false );
		submit( 'document-form' );
		device.request.mockImplementationOnce( () => Promise.reject( new Error( 'offline' ) ) );
		await expect( issuer.issue() ).resolves.toBe( false );
		issuer.stop();
	} );

	it( 'keeps the e-mail and the document submits on the page', async () => {
		const { issuer } = await started( LEAN );
		for ( const key of [ 'email-form', 'document-form' ] ) {
			const event = new window.Event( 'submit', { cancelable: true } );
			el( key ).dispatchEvent( event );
			expect( event.defaultPrevented ).toBe( true );
		}
		issuer.stop();
	} );

	it( 'answers what the name step of an entry did', async () => {
		const { issuer } = await started( { ...ACCESS, access: { fields: { document: 'off', email: 'off', photo: 'off' }, notice: '' } } );
		tap( 'access-start' );
		expect( issuer.nameSubmit() ).toBe( false );
		typeName( 'Ana Souza' );
		expect( issuer.nameSubmit() ).toBe( true );
		expect( screen() ).toBe( 'entry' );
		issuer.stop();
	} );
} );

describe( 'a queue issuer that keeps an access setting (#802)', () => {
	beforeEach( () => {
		vi.useFakeTimers( { toFake: [ 'setTimeout', 'setInterval', 'clearTimeout', 'clearInterval' ] } );
		window.localStorage.clear();
		document.body.innerHTML = MARKUP;
	} );

	afterEach( () => {
		vi.useRealTimers();
		document.body.innerHTML = '';
	} );

	it( 'issues from the name step and asks for no entry', async () => {
		await started( { ...BOTH, purpose: 'queue' } );
		click( '[data-wc-type="general"]' );
		click( '[data-wc-service="3"]' );
		expect( el( 'issue-label' ).hidden ).toBe( false );
		expect( el( 'next-label' ).hidden ).toBe( true );
		expect( el( 'name-access' ).hidden ).toBe( true );
	} );
} );
