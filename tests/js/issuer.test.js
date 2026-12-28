import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest';
import { createRequire } from 'node:module';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import vm from 'node:vm';

const require = createRequire( import.meta.url );
const { lastHour, LAST_HOUR } = require( '../../assets/js/device.js' );
const issuerApi = require( '../../assets/js/issuer.js' );
const { createIssuer, compose, capitalize, cleanName, isFullName, waitText, aheadText, NAME_ROWS, POLL_EVERY, SIGNAL_EVERY, RETRY_STEP, RETRY_MAX, CACHE_KEY, CACHE_MAX_AGE, IDLE_STEPS, IDLE_ISSUED, OFFLINE_AFTER } = issuerApi;
const { TIMEOUT: SIGNAL_TIMEOUT } = require( '../../assets/js/signal.js' );
const { keyboard } = require( '../../assets/js/device.js' );

const STRINGS = {
	step: 'Step %1$d of %2$d',
	general: 'General',
	priority: 'Priority',
	noWait: 'No wait now',
	waitAbout: 'About %d min',
	aheadNone: 'Your ticket is next',
	aheadOne: '1 person ahead',
	aheadMany: '%d people ahead',
	estimate: 'about %d min',
	closedAt: 'Open again on %s.',
	closedUnknown: 'Not issuing now.',
	noLocation: 'No location.',
	noServices: 'No service now.',
	nameShort: 'Full name, please.',
	issuing: 'Issuing…',
	rate: 'Wait a moment.',
	failed: 'Could not issue.',
	returning: 'Back in %d s.',
	reading: 'Reading…',
	readFailed: 'Could not read.',
	scanHint: 'Point the camera.',
	cameraFailed: 'No camera.',
	bookingFor: 'Booking: %s',
	servicesOne: '1 service',
	servicesMany: '%d services',
	sectorWait: 'wait about %d min',
	sectorOpens: 'Closed now · opens %s',
	sectorClosed: 'Closed now',
};

const CONFIG = { locale: 'pt-BR', timezone: 'America/Sao_Paulo', strings: STRINGS };

// The parts of templates/issuer.php the script reads.
const MARKUP = `
<div data-wc-part="paired"></div>
<section data-wc-issuer="root" hidden>
	<button type="button" data-wc-issuer="back" hidden>Back</button>
	<span data-wc-issuer="logo" hidden></span>
	<span data-wc-issuer="location"></span>
	<span data-wc-issuer="chip" hidden></span>
	<span data-wc-issuer="step"></span>
	<span data-wc-issuer="clock"></span>
	<p data-wc-issuer="flow-error"></p>
	<div data-wc-screen="loading">Loading</div>
	<div data-wc-screen="offline" hidden>No connection</div>
	<div data-wc-screen="sector" hidden>
		<h1 data-wc-issuer="sector-title">Which queue will serve you?</h1>
		<div data-wc-issuer="sectors"></div>
		<template data-wc-issuer="sector-template"><button type="button"><span data-wc-field="name"></span><span data-wc-field="place"></span><span data-wc-field="note"></span></button></template>
	</div>
	<div data-wc-screen="type" hidden>
		<button type="button" data-wc-type="general"><span>General</span></button>
		<button type="button" data-wc-type="priority">Priority</button>
		<div data-wc-issuer="tiers"></div>
		<template data-wc-issuer="tier-template"><button type="button" data-wc-type="priority"><span data-wc-group="elderly-80">80+</span><span data-wc-group="elderly">60+</span><span data-wc-group="pregnant">P</span><span data-wc-field="name"></span><span data-wc-field="text"></span></button></template>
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
		<template data-wc-issuer="service-template"><button type="button"><span data-wc-field="name"></span><span data-wc-field="wait"><svg></svg><span data-wc-field="wait-text"></span></span></button></template>
	</div>
	<div data-wc-screen="name" hidden>
		<form data-wc-issuer="name-form">
			<input data-wc-issuer="name">
			<button type="submit" data-wc-issuer="issue">Issue</button>
			<p data-wc-issuer="name-error"></p>
			<div data-wc-issuer="name-keys"></div>
			<button type="button" data-wc-key="space">Space</button>
			<button type="button" data-wc-key="backspace">Delete</button>
			<button type="button" data-wc-key="clear">Clear</button>
		</form>
	</div>
	<div data-wc-screen="issued" hidden>
		<div data-wc-issuer="ticket"><span data-wc-issuer="priority-badge" hidden><span data-wc-issuer="priority-level">Priority</span></span>
		<span data-wc-issuer="code"></span>
		<span data-wc-issuer="sector" hidden></span>
		<span data-wc-issuer="place-line" hidden><svg></svg><span data-wc-issuer="place"></span></span>
		<span data-wc-issuer="ticket-service"></span></div>
		<span data-wc-issuer="ahead"></span>
		<p data-wc-issuer="wait-note"></p>
		<figure data-wc-issuer="follow" hidden><div data-wc-issuer="follow-code"></div></figure>
		<span data-wc-issuer="countdown"></span>
		<button type="button" data-wc-issuer="done">Done</button>
	</div>
	<div data-wc-screen="closed" hidden><h1 data-wc-issuer="closed-title" data-wc-default="Issuing is closed">Issuing is closed</h1><p data-wc-issuer="closed-text"></p></div>
</section>`;

const OPEN = {
	location: { id: 1, name: 'Centro' },
	issuing: true,
	next_opening: null,
	services: [
		{ id: 3, name: 'Matrícula', waits: { general: { ahead: 4, minutes: 12 }, priority: { ahead: 0, minutes: 0 } } },
		{ id: 5, name: 'Declarações', waits: { general: { ahead: 2, minutes: null }, priority: { ahead: 1, minutes: 0 } } },
	],
};

/**
 * A device controller answering from a list of handlers.
 *
 * @param {Array<Function>} answers One per request, given (path, options), returning {status, data} or an Error.
 */
function fakeDevice( answers ) {
	const calls = [];
	let paired = { id: 7, kind: 'issuer' };
	return {
		calls,
		unpair() {
			paired = null;
		},
		device: () => paired,
		request: vi.fn( ( path, options ) => {
			calls.push( { path, options } );
			const handler = answers.shift() || ( () => ( { status: 200, data: OPEN } ) );
			const answer = handler( path, options );
			if ( answer instanceof Error ) {
				return Promise.reject( answer );
			}
			return Promise.resolve( { ok: answer.status >= 200 && answer.status < 300, status: answer.status, data: answer.data } );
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

function press( key ) {
	click( `[data-wc-key="${ key }"]` );
}

function typeWord( word ) {
	Array.from( word.toUpperCase() ).forEach( press );
}

async function started( answers ) {
	const device = fakeDevice( answers || [] );
	const issuer = createIssuer( { window, config: CONFIG, device, keyboard } );
	await issuer.start();
	return { device, issuer };
}

describe( 'the name rules', () => {
	it( 'composes the accents a Portuguese name needs', () => {
		expect( compose( '´', 'A' ) ).toBe( 'Á' );
		expect( compose( '´', 'e' ) ).toBe( 'é' );
		expect( compose( '~', 'O' ) ).toBe( 'Õ' );
		expect( compose( '^', 'E' ) ).toBe( 'Ê' );
		expect( compose( '~', 'T' ) ).toBe( 'T' );
		expect( compose( '?', 'A' ) ).toBe( 'A' );
	} );

	it( 'capitalizes each part of a name', () => {
		expect( capitalize( 'MARIA DA SILVA-OLIVEIRA' ) ).toBe( 'Maria Da Silva-Oliveira' );
		expect( capitalize( "joão d'ávila" ) ).toBe( "João D'ávila" );
	} );

	it( 'cleans and checks a name as the site does', () => {
		expect( cleanName( '  Ana   Souza ' ) ).toBe( 'Ana Souza' );
		expect( cleanName( 'A'.repeat( 120 ) ) ).toHaveLength( 100 );
		expect( cleanName( null ) ).toBe( '' );
		expect( isFullName( 'Ana Souza' ) ).toBe( true );
		expect( isFullName( "Ana D'Ávila-Souza" ) ).toBe( true );
		expect( isFullName( 'Ana' ) ).toBe( false );
		expect( isFullName( 'Ana 2' ) ).toBe( false );
		expect( isFullName( '-Ana Souza' ) ).toBe( false );
	} );

	it( 'keeps the keyboard to letters, the dead keys and the name signs', () => {
		expect( NAME_ROWS.join( '' ) ).toContain( 'Ç' );
		[ '´', '~', '^', '-', "'" ].forEach( ( key ) => expect( NAME_ROWS.join( '' ) ).toContain( key ) );
	} );
} );

describe( 'the words', () => {
	it( 'says nothing rather than guess a wait', () => {
		expect( waitText( null, STRINGS ) ).toBe( '' );
		expect( waitText( { ahead: 0, minutes: null }, STRINGS ) ).toBe( 'No wait now' );
		expect( waitText( { ahead: 3, minutes: null }, STRINGS ) ).toBe( '' );
		expect( waitText( { ahead: 3, minutes: 0 }, STRINGS ) ).toBe( 'About 1 min' );
		expect( waitText( { ahead: 3, minutes: 14 }, STRINGS ) ).toBe( 'About 14 min' );
	} );

	it( 'counts the people ahead', () => {
		expect( aheadText( 0, STRINGS ) ).toBe( 'Your ticket is next' );
		expect( aheadText( 1, STRINGS ) ).toBe( '1 person ahead' );
		expect( aheadText( 4, STRINGS ) ).toBe( '4 people ahead' );
		expect( aheadText( null, STRINGS ) ).toBe( '', 'the issuer does not show the people ahead (#332)' );
		expect( aheadText( undefined, STRINGS ) ).toBe( '' );
	} );

	it( 'words the estimate alone when the people ahead are not shown', () => {
		expect( waitText( { ahead: null, minutes: 0 }, STRINGS ) ).toBe( 'About 1 min' );
		expect( waitText( { ahead: null, minutes: 9 }, STRINGS ) ).toBe( 'About 9 min' );
		expect( waitText( { ahead: null, minutes: null }, STRINGS ) ).toBe( '' );
	} );
} );

describe( 'the issuer', () => {
	beforeEach( () => {
		vi.useFakeTimers();
		window.localStorage.clear();
		document.body.innerHTML = MARKUP;
	} );

	afterEach( () => {
		vi.useRealTimers();
		document.body.innerHTML = '';
	} );

	it( 'shows the time of day on the site\'s clock, not the tablet\'s (#707)', async () => {
		vi.setSystemTime( new Date( '2026-12-07T13:00:00Z' ) );
		const device = fakeDevice( [] );
		// The site is 2 hours 5 minutes ahead of the tablet.
		device.now = () => Date.now() + ( 2 * 60 + 5 ) * 60 * 1000;
		const issuer = createIssuer( { window, config: CONFIG, device, keyboard } );
		await issuer.start();
		// 15:05 UTC is 12:05 in São Paulo.
		expect( el( 'clock' ).textContent ).toBe( '12:05' );
	} );

	it( 'takes the screen over and asks for the location', async () => {
		const { device } = await started();
		expect( el( 'root' ).hidden ).toBe( false );
		expect( document.querySelector( '[data-wc-part="paired"]' ).hidden ).toBe( true );
		expect( device.calls[ 0 ].path ).toBe( 'issuer' );
		expect( screen() ).toBe( 'type' );
		expect( el( 'location' ).textContent ).toBe( 'Centro' );
		expect( el( 'step' ).textContent ).toBe( 'Step 1 of 3' );
		expect( el( 'back' ).hidden ).toBe( true );
		expect( el( 'clock' ).textContent ).toMatch( /\d{2}:\d{2}/ );
	} );

	it( 'hands the printing block to the printer panel on every state, and null without one (#599)', async () => {
		const heard = [];
		const listen = ( event ) => heard.push( event.detail );
		document.addEventListener( 'waitcast:issuer-state', listen );
		const printing = { print: true, connection: 'bluetooth', width: 58 };
		await started( [ () => ( { status: 200, data: { ...OPEN, printing } } ) ] );
		await started();
		document.removeEventListener( 'waitcast:issuer-state', listen );
		expect( heard ).toEqual( [ printing, null ] );
	} );

	it( 'walks the steps and issues a ticket', async () => {
		const { device, issuer } = await started();
		click( '[data-wc-type="priority"]' );
		expect( screen() ).toBe( 'service' );
		expect( el( 'chip' ).textContent ).toBe( 'Priority' );
		expect( el( 'chip' ).classList.contains( 'is-priority' ) ).toBe( true );
		const waits = Array.from( document.querySelectorAll( '[data-wc-field="wait-text"]' ) ).map( ( n ) => n.textContent );
		expect( waits ).toEqual( [ 'No wait now', 'About 1 min' ] );

		click( '[data-wc-service="3"]' );
		expect( screen() ).toBe( 'name' );
		expect( el( 'chip' ).textContent ).toBe( 'Priority · Matrícula' );
		expect( el( 'step' ).textContent ).toBe( 'Step 3 of 3' );

		typeWord( 'jo' );
		press( '~' );
		expect( document.querySelector( '[data-wc-issuer="name-keys"] [data-wc-key="~"]' ).getAttribute( 'aria-pressed' ) ).toBe( 'true' );
		press( 'A' );
		typeWord( 'o' );
		press( 'space' );
		press( 'space' );
		typeWord( 'sous' );
		press( 'A' );
		expect( el( 'name' ).value ).toBe( 'João Sousa' );

		device.request.mockImplementationOnce( ( path, options ) => {
			device.calls.push( { path, options } );
			return Promise.resolve( { ok: true, status: 201, data: { code: 'P015', type: 'priority', service: 'Matrícula', ahead: 3, minutes: 15 } } );
		} );
		el( 'name-form' ).dispatchEvent( new window.Event( 'submit', { cancelable: true } ) );
		await vi.waitFor( () => expect( screen() ).toBe( 'issued' ) );
		const post = device.calls.find( ( c ) => 'issuer/tickets' === c.path );
		expect( post.options ).toEqual( { method: 'POST', body: { service: 3, type: 'priority', name: 'João Sousa' } } );
		expect( el( 'code' ).textContent ).toBe( 'P015' );
		expect( el( 'ticket-service' ).textContent ).toBe( 'Priority · Matrícula' );
		expect( el( 'ahead' ).textContent ).toBe( '3 people ahead · about 15 min' );
		expect( el( 'sector' ).hidden ).toBe( true, 'One queue: no sector.' );
		expect( el( 'place-line' ).hidden ).toBe( true );
		expect( el( 'countdown' ).textContent ).toBe( `Back in ${ IDLE_ISSUED } s.` );
		expect( issuer.state().name ).toBe( '' );

		vi.advanceTimersByTime( 1000 );
		expect( el( 'countdown' ).textContent ).toBe( `Back in ${ IDLE_ISSUED - 1 } s.` );
		vi.advanceTimersByTime( ( IDLE_ISSUED - 1 ) * 1000 );
		expect( screen() ).toBe( 'type' );
	} );

	it( 'shows on the ticket only what the issuer sends, and the note only with the estimate (#332)', async () => {
		const { device } = await started( [ () => ( { status: 200, data: { ...OPEN, display: { ahead: false, estimate: false } } } ) ] );
		expect( el( 'wait-note' ).hidden ).toBe( true );
		click( '[data-wc-type="general"]' );
		click( '[data-wc-service="3"]' );
		typeWord( 'ana' );
		press( 'space' );
		typeWord( 'souza' );
		device.request.mockImplementationOnce( ( path, options ) => {
			device.calls.push( { path, options } );
			return Promise.resolve( { ok: true, status: 201, data: { code: 'A001', type: 'general', service: 'Matrícula', ahead: null, minutes: null } } );
		} );
		el( 'name-form' ).dispatchEvent( new window.Event( 'submit', { cancelable: true } ) );
		await vi.waitFor( () => expect( screen() ).toBe( 'issued' ) );
		expect( el( 'ahead' ).hidden ).toBe( true );

		click( '[data-wc-issuer="done"]' );
		click( '[data-wc-type="general"]' );
		click( '[data-wc-service="3"]' );
		typeWord( 'ana' );
		press( 'space' );
		typeWord( 'lima' );
		device.request.mockImplementationOnce( ( path, options ) => {
			device.calls.push( { path, options } );
			return Promise.resolve( { ok: true, status: 201, data: { code: 'A002', type: 'general', service: 'Matrícula', ahead: null, minutes: 7 } } );
		} );
		el( 'name-form' ).dispatchEvent( new window.Event( 'submit', { cancelable: true } ) );
		await vi.waitFor( () => expect( el( 'code' ).textContent ).toBe( 'A002' ) );
		expect( el( 'ahead' ).hidden ).toBe( false );
		expect( el( 'ahead' ).textContent ).toBe( 'about 7 min' );
	} );

	it( 'names the sector and where it is on the ticket where several queues serve (#591)', async () => {
		const { device } = await started();
		const issue = async ( data, word ) => {
			click( '[data-wc-type="general"]' );
			click( '[data-wc-service="3"]' );
			typeWord( 'ana' );
			press( 'space' );
			typeWord( word );
			device.request.mockImplementationOnce( ( path, options ) => {
				device.calls.push( { path, options } );
				return Promise.resolve( { ok: true, status: 201, data: { type: 'general', service: 'Matrícula', ahead: 2, minutes: null, ...data } } );
			} );
			el( 'name-form' ).dispatchEvent( new window.Event( 'submit', { cancelable: true } ) );
			await vi.waitFor( () => expect( el( 'code' ).textContent ).toBe( data.code ) );
		};
		await issue( { code: 'RH 012', sector: 'Human resources', place: '2nd floor, room 204' }, 'lima' );
		expect( el( 'sector' ).textContent ).toBe( 'Human resources' );
		expect( el( 'sector' ).hidden ).toBe( false );
		expect( el( 'place' ).textContent ).toBe( '2nd floor, room 204' );
		expect( el( 'place-line' ).hidden ).toBe( false );
		expect( el( 'ticket' ).contains( el( 'ahead' ) ) ).toBe( false, 'The people ahead sit below the colour.' );

		click( '[data-wc-issuer="done"]' );
		await issue( { code: 'RH 013', sector: 'Human resources', place: '' }, 'reis' );
		expect( el( 'place-line' ).hidden ).toBe( true, 'No place, no pin.' );
		expect( el( 'sector' ).hidden ).toBe( false );
	} );

	it( 'paints the issued ticket in its service\'s card colour and badges a priority one (#428)', async () => {
		const { device } = await started();
		const issue = async ( data, last ) => {
			click( '[data-wc-type="' + data.type + '"]' );
			click( '[data-wc-service="3"]' );
			typeWord( 'ana' );
			press( 'space' );
			typeWord( last );
			device.request.mockImplementationOnce( ( path, options ) => {
				device.calls.push( { path, options } );
				return Promise.resolve( { ok: true, status: 201, data: { service: 'Matrícula', ahead: 0, minutes: null, ...data } } );
			} );
			el( 'name-form' ).dispatchEvent( new window.Event( 'submit', { cancelable: true } ) );
			await vi.waitFor( () => expect( el( 'code' ).textContent ).toBe( data.code ) );
		};
		const card = () => el( 'ticket' );

		await issue( { code: 'P001', type: 'priority', color: '#facc15', ink: '#000000' }, 'souza' );
		expect( card().style.getPropertyValue( '--wc-accent' ) ).toBe( '#facc15' );
		expect( card().style.getPropertyValue( '--wc-accent-ink' ) ).toBe( '#000000' );
		expect( el( 'priority-badge' ).hidden ).toBe( false );

		click( '[data-wc-issuer="done"]' );
		await issue( { code: 'A002', type: 'general', color: '', ink: '' }, 'lima' );
		expect( card().style.getPropertyValue( '--wc-accent' ) ).toBe( '', 'A ticket never keeps the previous one\'s colour.' );
		expect( el( 'priority-badge' ).hidden ).toBe( true );

		click( '[data-wc-issuer="done"]' );
		await issue( { code: 'A003', type: 'general', color: 'red', ink: '#ffffff' }, 'reis' );
		expect( card().style.getPropertyValue( '--wc-accent' ) ).toBe( '', 'A value that is not a colour paints nothing.' );

		// A colour needs its ink: one without paints nothing (#802).
		click( '[data-wc-issuer="done"]' );
		await issue( { code: 'A004', type: 'general', color: '#112233', ink: 'nope' }, 'melo' );
		expect( card().style.getPropertyValue( '--wc-accent' ) ).toBe( '' );
		expect( card().style.getPropertyValue( '--wc-accent-ink' ) ).toBe( '' );

		// Both leave with the ticket that set them.
		click( '[data-wc-issuer="done"]' );
		await issue( { code: 'A005', type: 'general', color: '#112233', ink: '#ffffff' }, 'dias' );
		click( '[data-wc-issuer="done"]' );
		await issue( { code: 'A006', type: 'general' }, 'rosa' );
		expect( card().style.getPropertyValue( '--wc-accent-ink' ) ).toBe( '' );
	} );

	it( 'shows the follow QR with the ticket and takes it away with it', async () => {
		const qr = vi.fn( ( text, doc ) => {
			const svg = doc.createElementNS( 'http://www.w3.org/2000/svg', 'svg' );
			svg.setAttribute( 'data-text', text );
			return svg;
		} );
		window.WaitCast = { lastHour, qr };
		try {
			const { issuer, device } = await started();
			click( '[data-wc-type="general"] span' );
			click( '[data-wc-service="5"]' );
			typeWord( 'ana' );
			press( 'space' );
			typeWord( 'lima' );
			device.request.mockImplementationOnce( () => Promise.resolve( { ok: true, status: 201, data: { code: 'A016', type: 'general', service: 'Matrícula', ahead: 0, minutes: 0, follow: 'https://example.org/waitcast/follow/#token' } } ) );
			el( 'name-form' ).dispatchEvent( new window.Event( 'submit', { cancelable: true } ) );
			await vi.waitFor( () => expect( screen() ).toBe( 'issued' ) );
			expect( qr ).toHaveBeenCalledWith( 'https://example.org/waitcast/follow/#token', document );
			expect( el( 'follow' ).hidden ).toBe( false );
			expect( el( 'follow-code' ).querySelector( 'svg' ).getAttribute( 'data-text' ) ).toBe( 'https://example.org/waitcast/follow/#token' );

			click( '[data-wc-issuer="done"]' );
			expect( el( 'follow' ).hidden ).toBe( true );
			expect( el( 'follow-code' ).childNodes ).toHaveLength( 0 );

			// An answer without the address, or a QR that does not fit, shows the ticket alone.
			issuer.go( 'issued' );
			expect( el( 'follow' ).hidden ).toBe( true );
			qr.mockReturnValueOnce( null );
			click( '[data-wc-issuer="done"]' );
			expect( el( 'follow' ).hidden ).toBe( true );
		} finally {
			delete window.WaitCast;
		}
	} );

	it( 'shows the ticket without a QR when the encoder is missing', async () => {
		const { device } = await started();
		click( '[data-wc-type="general"] span' );
		click( '[data-wc-service="5"]' );
		typeWord( 'ana' );
		press( 'space' );
		typeWord( 'lima' );
		device.request.mockImplementationOnce( () => Promise.resolve( { ok: true, status: 201, data: { code: 'A017', type: 'general', service: 'Matrícula', ahead: 0, minutes: 0, follow: 'https://example.org/waitcast/follow/#token' } } ) );
		el( 'name-form' ).dispatchEvent( new window.Event( 'submit', { cancelable: true } ) );
		await vi.waitFor( () => expect( screen() ).toBe( 'issued' ) );
		expect( el( 'code' ).textContent ).toBe( 'A017' );
		expect( el( 'follow' ).hidden ).toBe( true );
	} );

	it( 'shows the ticket without a QR when the encoder is not a function, or the figure is gone (#802)', async () => {
		window.WaitCast = { lastHour };
		el( 'follow-code' ).remove();
		try {
			const { device } = await started();
			click( '[data-wc-type="general"]' );
			click( '[data-wc-service="5"]' );
			typeWord( 'ana' );
			press( 'space' );
			typeWord( 'lima' );
			device.request.mockImplementationOnce( () => Promise.resolve( { ok: true, status: 201, data: { code: 'A018', type: 'general', service: 'Declarações', ahead: 0, minutes: 0, follow: 'https://example.org/waitcast/follow/#token' } } ) );
			el( 'name-form' ).dispatchEvent( new window.Event( 'submit', { cancelable: true } ) );
			await vi.waitFor( () => expect( el( 'code' ).textContent ).toBe( 'A018' ) );
			expect( el( 'follow' ).hidden ).toBe( true );
		} finally {
			delete window.WaitCast;
		}
	} );

	it( 'returns at once on Done and goes back a step at a time', async () => {
		const { issuer } = await started();
		click( '[data-wc-type="general"] span' );
		click( '[data-wc-service="5"]' );
		expect( el( 'back' ).hidden ).toBe( false );
		click( '[data-wc-issuer="back"]' );
		expect( screen() ).toBe( 'service' );
		click( '[data-wc-issuer="back"]' );
		expect( screen() ).toBe( 'type' );
		expect( issuer.state().kind ).toBeNull();

		issuer.go( 'issued' );
		click( '[data-wc-issuer="done"]' );
		expect( screen() ).toBe( 'type' );
	} );

	it( 'edits the name with delete, clear and a cancelled accent', async () => {
		const { issuer } = await started();
		issuer.go( 'name' );
		press( 'space' );
		expect( issuer.state().name ).toBe( '' );
		typeWord( 'ana' );
		press( '´' );
		press( '´' );
		expect( issuer.state().dead ).toBeNull();
		press( '^' );
		press( 'T' );
		expect( issuer.state().name ).toBe( 'Anat' );
		press( 'backspace' );
		expect( issuer.state().name ).toBe( 'Ana' );
		press( 'clear' );
		expect( el( 'name' ).value ).toBe( '' );
		issuer.type( 'A'.repeat( 1 ) );
		for ( let i = 0; i < 120; i++ ) {
			issuer.type( 'B' );
		}
		expect( Array.from( issuer.state().name ) ).toHaveLength( 100 );
	} );

	it( 'takes a physical keyboard too, keeping only name characters', async () => {
		const { issuer } = await started();
		issuer.go( 'name' );
		const input = el( 'name' );
		input.value = 'maria 2 silva!';
		input.dispatchEvent( new window.Event( 'input' ) );
		expect( issuer.state().name ).toBe( 'Maria  Silva' );
	} );

	it( 'refuses a one-word name without asking the site', async () => {
		const { device, issuer } = await started();
		click( '[data-wc-type="general"]' );
		click( '[data-wc-service="3"]' );
		typeWord( 'ana' );
		expect( await issuer.issue() ).toBe( false );
		expect( el( 'name-error' ).textContent ).toBe( 'Full name, please.' );
		expect( device.calls.filter( ( c ) => 'issuer/tickets' === c.path ) ).toHaveLength( 0 );
	} );

	it( 'issues nothing before a service is chosen', async () => {
		const { issuer } = await started();
		expect( await issuer.issue() ).toBe( false );
	} );

	it.each( [
		[ 'a 429', () => ( { status: 429, data: { message: 'server words' } } ), 'Wait a moment.' ],
		[ 'a 400 with its message', () => ( { status: 400, data: { message: 'This service is not available.' } } ), 'This service is not available.' ],
		[ 'a 400 without a message', () => ( { status: 400, data: null } ), 'Could not issue.' ],
		[ 'a 500', () => ( { status: 500, data: { message: 'database' } } ), 'Could not issue.' ],
		[ 'no network', () => new Error( 'offline' ), 'Could not issue.' ],
	] )( 'stays on the name and says why after %s', async ( label, answer, message ) => {
		const { device, issuer } = await started();
		click( '[data-wc-type="general"]' );
		click( '[data-wc-service="3"]' );
		typeWord( 'ana' );
		press( 'space' );
		typeWord( 'lima' );
		device.request.mockImplementationOnce( () => {
			const out = answer();
			return out instanceof Error ? Promise.reject( out ) : Promise.resolve( { ok: false, status: out.status, data: out.data } );
		} );
		const first = issuer.issue();
		expect( el( 'issue' ).disabled ).toBe( true );
		expect( await issuer.issue() ).toBe( false );
		expect( await first ).toBe( false );
		expect( screen() ).toBe( 'name' );
		expect( el( 'name-error' ).textContent ).toBe( message );
		expect( el( 'issue' ).disabled ).toBe( false );
		expect( issuer.state().name ).toBe( 'Ana Lima' );
	} );

	it( 'returns to the start after a person walks away', async () => {
		const { issuer } = await started();
		click( '[data-wc-type="general"]' );
		vi.advanceTimersByTime( IDLE_STEPS - 1000 );
		el( 'root' ).dispatchEvent( new window.Event( 'pointerdown' ) );
		vi.advanceTimersByTime( IDLE_STEPS - 1000 );
		expect( screen() ).toBe( 'service' );
		vi.advanceTimersByTime( 1000 );
		expect( screen() ).toBe( 'type' );
		expect( issuer.state().kind ).toBeNull();
	} );

	it( 'shows the next opening while closed, and opens when the site does', async () => {
		const closed = { ...OPEN, issuing: false, next_opening: Date.UTC( 2026, 11, 7, 11, 0 ) / 1000 };
		const { issuer } = await started( [ () => ( { status: 200, data: closed } ) ] );
		expect( screen() ).toBe( 'closed' );
		expect( el( 'closed-text' ).textContent ).toMatch( /^Open again on .*08:00\.$/ );

		await issuer.refresh();
		expect( screen() ).toBe( 'type' );
	} );

	it( 'opens on the loading screen, and shows the closed one without the queues first (#399)', async () => {
		const closed = { ...OPEN, issuing: false };
		let answer;
		const device = fakeDevice( [ () => ( { status: 200, data: closed } ) ] );
		device.request.mockImplementationOnce( () => new Promise( ( done ) => {
			answer = done;
		} ) );
		const issuer = createIssuer( { window, config: CONFIG, device, keyboard } );
		const started = issuer.start();
		expect( screen() ).toBe( 'loading' );
		click( '[data-wc-type="general"]' );
		expect( issuer.state().kind ).toBeNull();
		expect( screen() ).toBe( 'loading' );

		answer( { ok: true, status: 200, data: closed } );
		await started;
		expect( screen() ).toBe( 'closed' );
	} );

	it( 'stays on the loading screen until the site answers, then shows the queues (#399)', async () => {
		const { issuer } = await started( [ () => new Error( 'offline' ) ] );
		expect( screen() ).toBe( 'loading' );
		await issuer.refresh();
		expect( screen() ).toBe( 'type' );
	} );

	it( 'keeps a closed state, and shows it at once on the next start (#399)', async () => {
		const closed = { ...OPEN, issuing: false, next_opening: Math.floor( Date.now() / 1000 ) + 3600 };
		const first = await started( [ () => ( { status: 200, data: closed } ) ] );
		first.issuer.stop();
		expect( JSON.parse( window.localStorage.getItem( CACHE_KEY ) ).state.issuing ).toBe( false );

		let answer;
		const device = fakeDevice( [] );
		device.request.mockImplementationOnce( () => new Promise( ( done ) => {
			answer = done;
		} ) );
		const issuer = createIssuer( { window, config: CONFIG, device, keyboard } );
		const starting = issuer.start();
		expect( screen() ).toBe( 'closed' );

		// The site decides: it is open now, and the kept state goes.
		answer( { ok: true, status: 200, data: OPEN } );
		await starting;
		expect( screen() ).toBe( 'type' );
		expect( window.localStorage.getItem( CACHE_KEY ) ).toBeNull();
	} );

	it( 'ignores a kept state past its opening, too old or unreadable (#399)', () => {
		const now = Date.now();
		const kept = [
			{ at: now, state: { ...OPEN, issuing: false, next_opening: Math.floor( now / 1000 ) - 60 } },
			{ at: now - CACHE_MAX_AGE - 1000, state: { ...OPEN, issuing: false } },
			{ at: now + 60000, state: { ...OPEN, issuing: false } },
			{ at: 'yesterday', state: { ...OPEN, issuing: false } },
			{ at: now },
			'not json',
		];
		kept.forEach( ( value ) => {
			window.localStorage.setItem( CACHE_KEY, 'string' === typeof value ? value : JSON.stringify( value ) );
			const device = fakeDevice( [] );
			device.request.mockImplementationOnce( () => new Promise( () => {} ) );
			const issuer = createIssuer( { window, config: CONFIG, device, keyboard } );
			issuer.start();
			expect( screen() ).toBe( 'loading' );
			issuer.stop();
		} );
	} );

	it( 'reads the opening on the site\'s clock (#399)', () => {
		const now = Date.now();
		window.localStorage.setItem( CACHE_KEY, JSON.stringify( { at: now, state: { ...OPEN, issuing: false, next_opening: Math.floor( now / 1000 ) + 60 } } ) );
		const device = fakeDevice( [] );
		device.request.mockImplementationOnce( () => new Promise( () => {} ) );
		device.now = () => now + 120000;
		const issuer = createIssuer( { window, config: CONFIG, device, keyboard } );
		issuer.start();
		expect( screen() ).toBe( 'loading' );
		issuer.stop();
	} );

	it( 'works without storage (#399)', async () => {
		const storage = vi.spyOn( window, 'localStorage', 'get' ).mockImplementation( () => {
			throw new Error( 'denied' );
		} );
		try {
			const { issuer } = await started( [ () => ( { status: 200, data: { ...OPEN, issuing: false } } ) ] );
			expect( screen() ).toBe( 'closed' );
			issuer.stop();
		} finally {
			storage.mockRestore();
		}
	} );

	it( 'says it has no connection after a while, asking again sooner each time up to the poll (#399)', async () => {
		const answers = Array.from( { length: 8 }, () => () => new Error( 'offline' ) );
		const { device, issuer } = await started( answers );
		expect( device.calls ).toHaveLength( 1 );
		expect( screen() ).toBe( 'loading' );

		// 5 s, then 10 s more, then 15 s more: 30 s after the start.
		await vi.advanceTimersByTimeAsync( RETRY_STEP );
		expect( device.calls ).toHaveLength( 2 );
		await vi.advanceTimersByTimeAsync( RETRY_STEP * 2 );
		expect( device.calls ).toHaveLength( 3 );
		await vi.advanceTimersByTimeAsync( RETRY_STEP * 3 - 1 );
		expect( screen() ).toBe( 'loading' );
		await vi.advanceTimersByTimeAsync( 1 );
		expect( screen() ).toBe( 'offline' );
		expect( device.calls ).toHaveLength( 4 );

		// 20 s, 25 s, then every 30 s.
		await vi.advanceTimersByTimeAsync( RETRY_STEP * 4 );
		expect( device.calls ).toHaveLength( 5 );
		await vi.advanceTimersByTimeAsync( RETRY_STEP * 5 );
		expect( device.calls ).toHaveLength( 6 );
		await vi.advanceTimersByTimeAsync( RETRY_MAX - 1 );
		expect( device.calls ).toHaveLength( 6 );
		await vi.advanceTimersByTimeAsync( 1 );
		expect( device.calls ).toHaveLength( 7 );
		await vi.advanceTimersByTimeAsync( RETRY_MAX );
		expect( device.calls ).toHaveLength( 8 );

		// The site answers: the queues, and only the poll asks again.
		await vi.advanceTimersByTimeAsync( RETRY_MAX );
		expect( device.calls ).toHaveLength( 9 );
		expect( screen() ).toBe( 'type' );
		await vi.advanceTimersByTimeAsync( POLL_EVERY );
		expect( device.calls ).toHaveLength( 10 );
		issuer.stop();
	} );

	it( 'counts an error answer as no answer, and starts again from 5 s after an answer (#399)', async () => {
		const { device, issuer } = await started( [ () => ( { status: 503, data: null } ) ] );
		expect( screen() ).toBe( 'loading' );
		await vi.advanceTimersByTimeAsync( RETRY_STEP );
		expect( device.calls ).toHaveLength( 2 );
		expect( screen() ).toBe( 'type' );

		// The queues are up; the site stops answering on the next poll,
		// POLL_EVERY after the last answer.
		device.request.mockImplementation( () => Promise.reject( new Error( 'offline' ) ) );
		await vi.advanceTimersByTimeAsync( POLL_EVERY );
		expect( device.request ).toHaveBeenCalledTimes( 3 );
		await vi.advanceTimersByTimeAsync( RETRY_STEP );
		expect( device.request ).toHaveBeenCalledTimes( 4 );
		await vi.advanceTimersByTimeAsync( RETRY_STEP * 2 );
		expect( device.request ).toHaveBeenCalledTimes( 5 );
		expect( screen() ).toBe( 'type' );
		await vi.advanceTimersByTimeAsync( RETRY_STEP * 3 );
		// 30 s without an answer: the queues give way.
		expect( device.request ).toHaveBeenCalledTimes( 6 );
		expect( screen() ).toBe( 'offline' );

		// It answers, then fails again: the retries start over from 5 s.
		device.request.mockImplementation( () => Promise.resolve( { ok: true, status: 200, data: OPEN } ) );
		await vi.advanceTimersByTimeAsync( RETRY_STEP * 4 );
		expect( device.request ).toHaveBeenCalledTimes( 7 );
		expect( screen() ).toBe( 'type' );
		device.request.mockImplementation( () => Promise.reject( new Error( 'offline' ) ) );
		const answered = device.request.mock.calls.length;
		while ( device.request.mock.calls.length === answered ) {
			await vi.advanceTimersByTimeAsync( 1000 );
		}
		await vi.advanceTimersByTimeAsync( RETRY_STEP - 1000 );
		expect( device.request ).toHaveBeenCalledTimes( answered + 1 );
		await vi.advanceTimersByTimeAsync( 1000 );
		expect( device.request ).toHaveBeenCalledTimes( answered + 2 );
		expect( screen() ).toBe( 'type' );
		issuer.stop();
	} );

	it( 'reports its unanswered asks and the errors the site answered of the last hour, never a refused token (#688)', async () => {
		const device = fakeDevice( [
			() => ( { status: 200, data: OPEN } ),
			() => ( { status: 503, data: null } ),
			() => ( { status: 401, data: null } ),
			() => ( { status: 403, data: null } ),
			() => new Error( 'offline' ),
		] );
		let reporter = null;
		device.report = ( fn ) => {
			reporter = fn;
		};
		const issuer = createIssuer( { window, config: CONFIG, device, keyboard } );
		await issuer.start();
		expect( reporter() ).toEqual( { failures: 0, site_errors: 0 }, 'An issuer that answers reports zero, so Devices clears its warnings.' );

		while ( device.calls.length < 5 ) {
			await vi.advanceTimersByTimeAsync( 1000 );
		}
		await vi.advanceTimersByTimeAsync( 2000 );
		const report = reporter();
		expect( report.site_errors ).toBe( 1, 'A 401 or a 403 is the token, not the site.' );
		expect( report.failures ).toBe( 1 );
		expect( report.site_error_ago ).toBeGreaterThan( 0 );
		expect( report.failure_ago ).toBeGreaterThanOrEqual( 2 );

		await vi.advanceTimersByTimeAsync( LAST_HOUR );
		expect( reporter() ).toMatchObject( { failures: 0, site_errors: 0 } );
		issuer.stop();
	} );

	it( 'leaves the closed screen alone while the site is away (#399)', async () => {
		const { device, issuer } = await started( [ () => ( { status: 200, data: { ...OPEN, issuing: false } } ) ] );
		device.request.mockImplementation( () => Promise.reject( new Error( 'offline' ) ) );
		await vi.advanceTimersByTimeAsync( POLL_EVERY + RETRY_MAX * 3 );
		expect( screen() ).toBe( 'closed' );
		issuer.stop();
	} );

	it( 'leaves a person halfway alone until the idle return (#399)', async () => {
		const { device, issuer } = await started( [ () => ( { status: 200, data: OPEN } ) ] );
		device.request.mockImplementation( () => Promise.reject( new Error( 'offline' ) ) );
		await vi.advanceTimersByTimeAsync( POLL_EVERY );
		click( '[data-wc-type="general"]' );
		await vi.advanceTimersByTimeAsync( RETRY_MAX + RETRY_STEP );
		expect( screen() ).toBe( 'service' );
		issuer.stop();
	} );

	it( 'says when it does not know the next opening or has no location', async () => {
		const { issuer } = await started( [
			() => ( { status: 200, data: { ...OPEN, issuing: false } } ),
			() => ( { status: 200, data: { location: null, issuing: false, next_opening: null, services: [] } } ),
		] );
		expect( el( 'closed-text' ).textContent ).toBe( 'Not issuing now.' );
		await issuer.refresh();
		expect( el( 'closed-text' ).textContent ).toBe( 'No location.' );
	} );

	it( 'shows the issuer\'s own closed title, and the default without one (#342)', async () => {
		const { issuer } = await started( [
			() => ( { status: 200, data: { ...OPEN, issuing: false, closed_title: 'Closed for today' } } ),
			() => ( { status: 200, data: { ...OPEN, issuing: false, closed_title: '' } } ),
		] );
		expect( el( 'closed-title' ).textContent ).toBe( 'Closed for today' );
		await issuer.refresh();
		expect( el( 'closed-title' ).textContent ).toBe( 'Issuing is closed' );
	} );

	it( 'keeps a person mid-way when the location closes, and redraws the services', async () => {
		const { issuer } = await started( [
			() => ( { status: 200, data: OPEN } ),
			() => ( { status: 200, data: { ...OPEN, services: [ OPEN.services[ 1 ] ] } } ),
			() => ( { status: 200, data: { ...OPEN, issuing: false } } ),
		] );
		click( '[data-wc-type="general"]' );
		expect( document.querySelectorAll( '[data-wc-service]' ) ).toHaveLength( 2 );
		await issuer.refresh();
		expect( document.querySelectorAll( '[data-wc-service]' ) ).toHaveLength( 1 );
		await issuer.refresh();
		expect( screen() ).toBe( 'service' );
	} );

	it( 'loads a newer page only at the first step or while closed, and says a person holds it (#278, #416)', async () => {
		const { device, issuer } = await started();
		device.outdated = vi.fn( () => true );
		device.update = vi.fn( () => true );
		click( '[data-wc-type="general"]' );
		await issuer.refresh();
		expect( device.update ).toHaveBeenLastCalledWith( { waiting: [ 'busy' ] } );

		click( '[data-wc-issuer="back"]' );
		expect( screen() ).toBe( 'type' );
		await issuer.refresh();
		expect( device.update ).toHaveBeenLastCalledWith( { waiting: [] } );
		expect( device.update ).toHaveBeenCalledTimes( 2 );

		device.outdated.mockReturnValue( false );
		await issuer.refresh();
		expect( device.update ).toHaveBeenCalledTimes( 2 );
	} );

	it( 'lists no service when none takes tickets', async () => {
		await started( [ () => ( { status: 200, data: { ...OPEN, services: [] } } ) ] );
		click( '[data-wc-type="general"]' );
		expect( el( 'services' ).textContent ).toBe( 'No service now.' );
	} );

	it( 'keeps the last state when the site does not answer, and polls', async () => {
		const { device } = await started( [
			() => ( { status: 200, data: OPEN } ),
			() => new Error( 'offline' ),
			() => ( { status: 503, data: null } ),
		] );
		await vi.advanceTimersByTimeAsync( POLL_EVERY );
		// A failure asks again sooner than the poll (#399).
		await vi.advanceTimersByTimeAsync( RETRY_STEP );
		expect( device.calls.filter( ( c ) => 'issuer' === c.path ) ).toHaveLength( 3 );
		expect( el( 'location' ).textContent ).toBe( 'Centro' );
		expect( screen() ).toBe( 'type' );
	} );

	it( 'stops polling once the device is no longer paired', async () => {
		const { device, issuer } = await started();
		device.unpair();
		await issuer.refresh();
		await vi.advanceTimersByTimeAsync( POLL_EVERY * 2 );
		expect( device.calls ).toHaveLength( 1 );
	} );

	it( 'starts again on a new pairing without binding twice', async () => {
		const { device, issuer } = await started();
		await issuer.start();
		click( '[data-wc-type="general"]' );
		expect( screen() ).toBe( 'service' );
		expect( device.calls ).toHaveLength( 2 );
		expect( document.querySelectorAll( '[data-wc-issuer="name-keys"] [data-wc-key]' ) ).toHaveLength( NAME_ROWS.join( '' ).length );
	} );

	it( 'falls back to the device zone when the browser does not know the site zone', async () => {
		const device = fakeDevice( [] );
		const issuer = createIssuer( { window, config: { locale: 'pt-BR', timezone: '+99:99', strings: STRINGS }, device, keyboard } );
		await issuer.start();
		expect( el( 'clock' ).textContent ).toMatch( /\d{2}:\d{2}/ );
	} );
} );

describe( 'priority levels at the issuer (#503)', () => {
	const TIERS = [
		{ id: 't1', name: 'Priority 80+', color: 'red', groups: [ 'elderly-80' ], text: 'Aged 80 or over.' },
		{ id: 't2', name: 'Priority service', color: 'gold', groups: [ 'elderly', 'pregnant' ], text: 'Every other group.' },
	];
	const WAITS = { general: { ahead: 4, minutes: 12 }, priority: { ahead: 3, minutes: 9 }, tiers: { t1: { ahead: 0, minutes: 0 }, t2: { ahead: 3, minutes: 9 } } };
	const LEVELS = { ...OPEN, bookings: true, tiers: TIERS, services: [ { id: 3, name: 'Matrícula', waits: WAITS } ] };
	const CODE = 'https://example.org/valid/#token=' + 'ab'.repeat( 32 );

	function answer( status, data ) {
		return () => ( { status, data } );
	}

	function cards() {
		return Array.from( el( 'tiers' ).querySelectorAll( '[data-wc-tier]' ) );
	}

	beforeEach( () => {
		vi.useFakeTimers();
		window.localStorage.clear();
		document.body.innerHTML = MARKUP;
	} );

	afterEach( () => {
		vi.useRealTimers();
		document.body.innerHTML = '';
	} );

	it( 'draws one card per level, in order, with its colour, name, text and groups', async () => {
		await started( [ answer( 200, LEVELS ) ] );
		expect( cards().map( ( c ) => c.getAttribute( 'data-wc-tier' ) ) ).toEqual( [ 't1', 't2' ] );
		expect( cards()[ 0 ].classList.contains( 'is-tier-red' ) ).toBe( true );
		expect( cards()[ 1 ].classList.contains( 'is-tier-gold' ) ).toBe( true );
		expect( cards()[ 0 ].querySelector( '[data-wc-field="name"]' ).textContent ).toBe( 'Priority 80+' );
		expect( cards()[ 1 ].querySelector( '[data-wc-field="text"]' ).textContent ).toBe( 'Every other group.' );
		expect( Array.from( cards()[ 0 ].querySelectorAll( '[data-wc-group]' ) ).map( ( g ) => g.getAttribute( 'data-wc-group' ) ) ).toEqual( [ 'elderly-80' ] );
		expect( Array.from( cards()[ 1 ].querySelectorAll( '[data-wc-group]' ) ).map( ( g ) => g.getAttribute( 'data-wc-group' ) ) ).toEqual( [ 'elderly', 'pregnant' ] );
	} );

	it( 'never paints a colour that is not a palette slug', async () => {
		await started( [ answer( 200, { ...LEVELS, tiers: [ { ...TIERS[ 0 ], color: 'red;x' } ] } ) ] );
		expect( Array.from( cards()[ 0 ].classList ).some( ( c ) => 0 === c.indexOf( 'is-tier-' ) ) ).toBe( false );
	} );

	it( 'sends the level chosen, shows its wait and names it on the ticket', async () => {
		// Every poll answers with the levels.
		const { device, issuer } = await started( Array.from( { length: 8 }, () => answer( 200, LEVELS ) ) );
		cards()[ 0 ].click();
		expect( screen() ).toBe( 'service' );
		expect( el( 'chip' ).textContent ).toBe( 'Priority 80+' );
		expect( el( 'chip' ).classList.contains( 'is-tier-red' ) ).toBe( true );
		expect( document.querySelector( '[data-wc-field="wait-text"]' ).textContent ).toBe( 'No wait now' );

		click( '[data-wc-service="3"]' );
		expect( el( 'chip' ).textContent ).toBe( 'Priority 80+ · Matrícula' );
		typeWord( 'ana' );
		press( 'space' );
		typeWord( 'lima' );
		device.request.mockImplementationOnce( ( path, options ) => {
			device.calls.push( { path, options } );
			return Promise.resolve( { ok: true, status: 201, data: { code: 'SA001', type: 'priority', service: 'Matrícula', ahead: 0, minutes: 0, level: 'Priority 80+', level_color: 'red' } } );
		} );
		el( 'name-form' ).dispatchEvent( new window.Event( 'submit', { cancelable: true } ) );
		await vi.waitFor( () => expect( screen() ).toBe( 'issued' ) );
		const post = device.calls.find( ( c ) => 'issuer/tickets' === c.path );
		expect( post.options.body ).toEqual( { service: 3, type: 'priority', name: 'Ana Lima', tier: 't1' } );
		expect( el( 'priority-level' ).textContent ).toBe( 'Priority 80+' );
		expect( el( 'priority-badge' ).classList.contains( 'is-tier-red' ) ).toBe( true );
		expect( el( 'ticket-service' ).textContent ).toBe( 'Priority 80+ · Matrícula' );

		// The next ticket starts with no level and no colour left over.
		click( '[data-wc-issuer="done"]' );
		expect( issuer.state().tier ).toBe( null );
		cards()[ 1 ].click();
		expect( document.querySelector( '[data-wc-field="wait-text"]' ).textContent ).toBe( 'About 9 min' );
		click( '[data-wc-issuer="back"]' );
		click( '[data-wc-type="general"]' );
		expect( el( 'chip' ).classList.contains( 'is-tier-gold' ) ).toBe( false );
		click( '[data-wc-service="3"]' );
		typeWord( 'rui' );
		press( 'space' );
		typeWord( 'reis' );
		device.request.mockImplementationOnce( ( path, options ) => {
			device.calls.push( { path, options } );
			return Promise.resolve( { ok: true, status: 201, data: { code: 'A002', type: 'general', service: 'Matrícula', ahead: 0, minutes: 0, level: '', level_color: '' } } );
		} );
		el( 'name-form' ).dispatchEvent( new window.Event( 'submit', { cancelable: true } ) );
		await vi.waitFor( () => expect( el( 'code' ).textContent ).toBe( 'A002' ) );
		expect( device.calls.filter( ( c ) => 'issuer/tickets' === c.path )[ 1 ].options.body ).toEqual( { service: 3, type: 'general', name: 'Rui Reis' } );
		expect( el( 'priority-badge' ).hidden ).toBe( true );
		expect( el( 'priority-badge' ).classList.contains( 'is-tier-red' ) ).toBe( false );
		expect( el( 'priority-level' ).textContent ).toBe( 'Priority' );
	} );

	it( 'keeps only the last level while a booking is read across a new state (#802)', async () => {
		const { issuer } = await started( [
			answer( 200, LEVELS ),
			answer( 200, { name: 'José S.', service: 3, services: [] } ),
			answer( 200, LEVELS ),
		] );
		click( '[data-wc-issuer="schedule-card"]' );
		el( 'booking-code' ).value = CODE;
		el( 'booking-form' ).dispatchEvent( new window.Event( 'submit', { cancelable: true } ) );
		await vi.waitFor( () => expect( screen() ).toBe( 'type' ) );
		await issuer.refresh();
		expect( cards().map( ( c ) => c.hidden ) ).toEqual( [ true, false ] );
		issuer.stop();
	} );

	it( 'offers only the last level while a booking is read, and sends no level with it', async () => {
		const { device } = await started( [
			answer( 200, LEVELS ),
			answer( 200, { name: 'José S.', service: 3, services: [] } ),
			answer( 201, { code: 'PA001', type: 'priority', service: 'Matrícula', ahead: 0, minutes: 0, level: 'Priority service', level_color: 'gold' } ),
		] );
		expect( cards().map( ( c ) => c.hidden ) ).toEqual( [ false, false ] );
		click( '[data-wc-issuer="schedule-card"]' );
		el( 'booking-code' ).value = CODE;
		el( 'booking-form' ).dispatchEvent( new window.Event( 'submit', { cancelable: true } ) );
		await vi.waitFor( () => expect( screen() ).toBe( 'type' ) );
		expect( cards().map( ( c ) => c.hidden ) ).toEqual( [ true, false ] );
		cards()[ 1 ].click();
		await vi.waitFor( () => expect( screen() ).toBe( 'issued' ) );
		expect( device.calls[ 2 ].options.body ).toEqual( { code: CODE, service: 3, type: 'priority' } );
		click( '[data-wc-issuer="done"]' );
		expect( cards().map( ( c ) => c.hidden ) ).toEqual( [ false, false ] );
	} );
} );

describe( 'a booking at the issuer (#60)', () => {
	const CODE = 'https://example.org/valid/#token=' + 'ab'.repeat( 32 );
	const WITH_BOOKINGS = { ...OPEN, bookings: true };

	function answer( status, data ) {
		return () => ( { status, data } );
	}

	function reader( code ) {
		el( 'booking-code' ).value = code;
		el( 'booking-form' ).dispatchEvent( new window.Event( 'submit', { cancelable: true } ) );
	}

	async function atBooking( answers ) {
		const run = await started( [ answer( 200, WITH_BOOKINGS ), ...( answers || [] ) ] );
		click( '[data-wc-issuer="schedule-card"]' );
		return run;
	}

	beforeEach( () => {
		vi.useFakeTimers();
		window.localStorage.clear();
		document.body.innerHTML = MARKUP;
	} );

	afterEach( () => {
		vi.useRealTimers();
		document.body.innerHTML = '';
		delete window.SitePwa;
	} );

	it( 'offers the booking only where a source is registered', async () => {
		await started();
		expect( el( 'schedule-card' ).hidden ).toBe( true );
		document.body.innerHTML = MARKUP;
		await started( [ answer( 200, WITH_BOOKINGS ) ] );
		expect( el( 'schedule-card' ).hidden ).toBe( false );
		// The QR alone: the card wears its name and opens the reader.
		expect( el( 'schedule-qr' ).hidden ).toBe( false );
		expect( el( 'schedule-both' ).hidden ).toBe( true );
		click( '[data-wc-issuer="schedule-card"]' );
		expect( screen() ).toBe( 'booking' );
	} );

	it( 'draws the site logo once, and nothing without one', async () => {
		await started();
		expect( el( 'logo' ).hidden ).toBe( true );
		expect( el( 'logo' ).querySelector( 'img' ) ).toBeNull();

		document.body.innerHTML = MARKUP;
		const device = fakeDevice( [ answer( 200, OPEN ), answer( 200, OPEN ) ] );
		const issuer = createIssuer( { window, config: Object.assign( {}, CONFIG, { logo: 'https://example.test/logo.png', site: 'Escola' } ), device, keyboard } );
		await issuer.start();
		await issuer.start();
		expect( el( 'logo' ).hidden ).toBe( false );
		expect( el( 'logo' ).querySelectorAll( 'img' ) ).toHaveLength( 1 );
		expect( el( 'logo' ).querySelector( 'img' ).getAttribute( 'src' ) ).toBe( 'https://example.test/logo.png' );
		expect( el( 'logo' ).querySelector( 'img' ).alt ).toBe( 'Escola' );
		issuer.stop();
	} );

	it( 'reads a linked booking from a handheld reader and issues after the kind, without a name', async () => {
		const { device, issuer } = await atBooking( [
			answer( 200, { name: 'Maria S.', service: 5, services: [] } ),
			answer( 201, { code: 'A020', type: 'general', service: 'Declarações', ahead: 0, minutes: 0 } ),
		] );
		expect( screen() ).toBe( 'booking' );
		expect( document.activeElement ).toBe( el( 'booking-code' ) );
		expect( el( 'back' ).hidden ).toBe( false );
		expect( el( 'camera' ).hidden ).toBe( true );

		reader( '  ' + CODE + '  ' );
		expect( el( 'booking-code' ).value ).toBe( '' );
		await vi.waitFor( () => expect( screen() ).toBe( 'type' ) );
		expect( device.calls[ 1 ] ).toEqual( { path: 'issuer/booking', options: { method: 'POST', body: { code: CODE } } } );
		expect( el( 'chip' ).textContent ).toBe( 'Booking: Maria S.' );
		expect( el( 'chip' ).hidden ).toBe( false );
		expect( el( 'step' ).textContent ).toBe( '' );
		expect( el( 'back' ).hidden ).toBe( false );

		click( '[data-wc-type="general"]' );
		await vi.waitFor( () => expect( screen() ).toBe( 'issued' ) );
		expect( device.calls[ 2 ] ).toEqual( { path: 'issuer/booking/ticket', options: { method: 'POST', body: { code: CODE, service: 5, type: 'general' } } } );
		expect( el( 'code' ).textContent ).toBe( 'A020' );
		expect( issuer.state().booking ).toBe( null );
	} );

	it( 'asks for the service when the booking is linked to none', async () => {
		const { device } = await atBooking( [
			answer( 200, { name: 'José S.', service: null, services: [] } ),
			answer( 201, { code: 'P021', type: 'priority', service: 'Matrícula', ahead: 2, minutes: 9 } ),
		] );
		reader( CODE );
		await vi.waitFor( () => expect( screen() ).toBe( 'type' ) );
		click( '[data-wc-type="priority"]' );
		expect( screen() ).toBe( 'service' );
		expect( el( 'chip' ).textContent ).toBe( 'Priority · Booking: José S.' );

		// Back to the kind keeps the booking; the kind is chosen again.
		click( '[data-wc-issuer="back"]' );
		expect( screen() ).toBe( 'type' );
		expect( el( 'chip' ).textContent ).toBe( 'Booking: José S.' );
		click( '[data-wc-type="priority"]' );
		click( '[data-wc-service="3"]' );
		await vi.waitFor( () => expect( screen() ).toBe( 'issued' ) );
		expect( device.calls[ 2 ].options.body ).toEqual( { code: CODE, service: 3, type: 'priority' } );
		expect( device.calls.some( ( c ) => 'issuer/tickets' === c.path ) ).toBe( false );
	} );

	it( 'shows why a booking is refused and stays to read another', async () => {
		const { issuer } = await atBooking( [
			answer( 400, { code: 'waitcast_booking_day', message: 'This booking is for another day.' } ),
			answer( 429, { message: 'Too many.' } ),
			answer( 500, { message: 'Internal detail.' } ),
			() => new Error( 'offline' ),
		] );
		reader( CODE );
		expect( el( 'booking-error' ).textContent ).toBe( 'Reading…' );
		await vi.waitFor( () => expect( el( 'booking-error' ).textContent ).toBe( 'This booking is for another day.' ) );
		reader( CODE );
		await vi.waitFor( () => expect( el( 'booking-error' ).textContent ).toBe( 'Wait a moment.' ) );
		reader( CODE );
		await vi.waitFor( () => expect( el( 'booking-error' ).textContent ).toBe( 'Could not read.' ) );
		el( 'booking-error' ).textContent = '';
		reader( CODE );
		await vi.waitFor( () => expect( el( 'booking-error' ).textContent ).toBe( 'Could not read.' ) );
		expect( screen() ).toBe( 'booking' );
		expect( issuer.state().booking ).toBe( null );

		// An empty read asks nothing.
		const before = issuer.state();
		expect( await issuer.read( '   ' ) ).toBe( false );
		expect( before.step ).toBe( 'booking' );
	} );

	it( 'reads again when the ticket is refused, and keeps the booking on a failure', async () => {
		const { issuer } = await atBooking( [
			answer( 200, { name: 'Maria S.', service: 5, services: [] } ),
			answer( 500, {} ),
			answer( 429, {} ),
			answer( 400, { code: 'waitcast_booking_used', message: 'This booking already has a ticket today.' } ),
		] );
		reader( CODE );
		await vi.waitFor( () => expect( screen() ).toBe( 'type' ) );
		click( '[data-wc-type="general"]' );
		await vi.waitFor( () => expect( el( 'flow-error' ).textContent ).toBe( 'Could not issue.' ) );
		expect( screen() ).toBe( 'type' );
		expect( issuer.state().booking.name ).toBe( 'Maria S.' );
		click( '[data-wc-type="general"]' );
		await vi.waitFor( () => expect( el( 'flow-error' ).textContent ).toBe( 'Wait a moment.' ) );
		click( '[data-wc-type="general"]' );
		await vi.waitFor( () => expect( screen() ).toBe( 'booking' ) );
		expect( el( 'booking-error' ).textContent ).toBe( 'This booking already has a ticket today.' );
		expect( issuer.state().booking ).toBe( null );
	} );

	it( 'drops the booking on Back and when the person walks away', async () => {
		const { issuer } = await atBooking( [
			answer( 200, { name: 'Maria S.', service: 5, services: [] } ),
			answer( 200, { name: 'Maria S.', service: 5, services: [] } ),
		] );
		reader( CODE );
		await vi.waitFor( () => expect( screen() ).toBe( 'type' ) );
		click( '[data-wc-issuer="back"]' );
		expect( screen() ).toBe( 'type' );
		expect( issuer.state().booking ).toBe( null );
		expect( el( 'chip' ).hidden ).toBe( true );
		expect( el( 'back' ).hidden ).toBe( true );

		click( '[data-wc-issuer="schedule-card"]' );
		reader( CODE );
		await vi.waitFor( () => expect( screen() ).toBe( 'type' ) );
		vi.advanceTimersByTime( IDLE_STEPS );
		expect( issuer.state().booking ).toBe( null );
		expect( el( 'step' ).textContent ).toBe( 'Step 1 of 3' );

		// The booking screen returns too.
		click( '[data-wc-issuer="schedule-card"]' );
		vi.advanceTimersByTime( IDLE_STEPS );
		expect( screen() ).toBe( 'type' );
	} );

	it( 'reads with the camera where Site PWA can scan', async () => {
		const scan = vi.fn()
			.mockResolvedValueOnce( { ok: false, error: 'cancelled' } )
			.mockResolvedValueOnce( { ok: false, error: 'denied' } )
			.mockRejectedValueOnce( new Error( 'broken' ) )
			.mockResolvedValueOnce( { ok: true, value: { text: CODE, format: 'qr_code' } } );
		window.SitePwa = { api: 1, supports: ( name ) => 'scan' === name, scan };
		const { device } = await atBooking( [ answer( 200, { name: 'Maria S.', service: 5, services: [] } ) ] );
		expect( el( 'camera' ).hidden ).toBe( false );

		click( '[data-wc-issuer="camera"]' );
		await vi.waitFor( () => expect( scan ).toHaveBeenCalledTimes( 1 ) );
		expect( scan ).toHaveBeenCalledWith( { hint: 'Point the camera.', facing: 'environment', switchable: false } );
		await Promise.resolve();
		expect( el( 'booking-error' ).textContent ).toBe( '' );

		click( '[data-wc-issuer="camera"]' );
		await vi.waitFor( () => expect( el( 'booking-error' ).textContent ).toBe( 'No camera.' ) );
		el( 'booking-error' ).textContent = '';
		click( '[data-wc-issuer="camera"]' );
		await vi.waitFor( () => expect( el( 'booking-error' ).textContent ).toBe( 'No camera.' ) );

		click( '[data-wc-issuer="camera"]' );
		await vi.waitFor( () => expect( screen() ).toBe( 'type' ) );
		expect( device.calls[ 1 ].options.body ).toEqual( { code: CODE } );
	} );

	it( 'asks Site PWA for the camera the issuer is set to, and the switch where it is on (#332)', async () => {
		const scan = vi.fn().mockResolvedValue( { ok: false, error: 'cancelled' } );
		window.SitePwa = { api: 1, supports: ( name ) => 'scan' === name, scan };
		await started( [ answer( 200, { ...WITH_BOOKINGS, camera: 'user', camera_switch: true } ) ] );
		click( '[data-wc-issuer="schedule-card"]' );
		click( '[data-wc-issuer="camera"]' );
		await vi.waitFor( () => expect( scan ).toHaveBeenCalledWith( { hint: 'Point the camera.', facing: 'user', switchable: true } ) );
	} );

	it( 'hides the camera where the device cannot scan', async () => {
		window.SitePwa = { api: 1, supports: () => false, scan: vi.fn() };
		await atBooking();
		expect( el( 'camera' ).hidden ).toBe( true );
	} );

	/*
	 * The read's own rules (#802): what it refuses to ask, what it does with
	 * an answer that arrives after the person left, and what each answer
	 * the site can give says on the screen.
	 */
	const asks = ( device, path ) => device.calls.filter( ( c ) => path === c.path ).length;

	it( 'asks nothing for an empty code, off the booking screen, or while a read is out', async () => {
		let release;
		const { device, issuer } = await atBooking( [
			() => new Promise( ( resolve ) => {
				release = resolve;
			} ),
		] );
		device.request.mockImplementationOnce( ( path, options ) => {
			device.calls.push( { path, options } );
			return new Promise( ( resolve ) => {
				release = () => resolve( { ok: true, status: 200, data: { name: 'Maria S.', service: 5 } } );
			} );
		} );
		expect( await issuer.read( '   ' ) ).toBe( false );
		expect( asks( device, 'issuer/booking' ) ).toBe( 0 );

		const first = issuer.read( CODE );
		expect( el( 'booking-error' ).textContent ).toBe( 'Reading…' );
		expect( await issuer.read( CODE ) ).toBe( false );
		expect( asks( device, 'issuer/booking' ) ).toBe( 1 );
		release();
		expect( await first ).toBe( true );
		expect( screen() ).toBe( 'type' );

		expect( await issuer.read( CODE ) ).toBe( false, 'Not on the booking screen.' );
		expect( asks( device, 'issuer/booking' ) ).toBe( 1 );
	} );

	it( 'drops a booking read after the person walked away, and reads again later', async () => {
		let release;
		const { device, issuer } = await atBooking( [ answer( 200, { name: 'Ana L.', service: 3 } ) ] );
		device.request.mockImplementationOnce( ( path, options ) => {
			device.calls.push( { path, options } );
			return new Promise( ( resolve ) => {
				release = () => resolve( { ok: true, status: 200, data: { name: 'Maria S.', service: 5 } } );
			} );
		} );
		const late = issuer.read( CODE );
		issuer.go( 'type' );
		release();
		expect( await late ).toBe( false );
		expect( screen() ).toBe( 'type' );
		expect( issuer.state().booking ).toBe( null );

		issuer.go( 'booking' );
		expect( await issuer.read( CODE ) ).toBe( true );
		expect( issuer.state().booking ).toEqual( { code: CODE, name: 'Ana L.', service: 3 } );
	} );

	it( 'keeps no linked service a booking does not name', async () => {
		const { issuer } = await atBooking( [ answer( 200, { name: 'Ana L.' } ) ] );
		expect( await issuer.read( CODE ) ).toBe( true );
		expect( issuer.state().booking.service ).toBe( null );
	} );

	it.each( [
		[ 'an answer with no body', answer( 200, null ) ],
		[ 'a body with no name', answer( 200, { service: 3 } ) ],
		[ 'a refusal with no message', answer( 400, { code: 'x' } ) ],
		[ 'a refusal with no body', answer( 400, null ) ],
		[ 'a server error that carries a message', answer( 500, { message: 'Internal detail.' } ) ],
	] )( 'says it could not read on %s', async ( _, reply ) => {
		const { issuer } = await atBooking( [ reply ] );
		expect( await issuer.read( CODE ) ).toBe( false );
		expect( el( 'booking-error' ).textContent ).toBe( 'Could not read.' );
		expect( screen() ).toBe( 'booking' );
	} );

	it( 'clears the last error when the booking screen opens, and empties the code', async () => {
		const { issuer } = await atBooking( [ answer( 400, { message: 'Another day.' } ) ] );
		await issuer.read( CODE );
		expect( el( 'booking-error' ).textContent ).toBe( 'Another day.' );
		issuer.go( 'type' );
		el( 'booking-code' ).value = 'left';
		issuer.go( 'booking' );
		expect( el( 'booking-error' ).textContent ).toBe( '' );
		expect( el( 'booking-code' ).value ).toBe( '' );
		expect( document.activeElement ).toBe( el( 'booking-code' ) );
	} );

	it( 'scans where the library cannot say what it supports', async () => {
		window.SitePwa = { api: 1, scan: vi.fn().mockResolvedValue( { ok: false, error: 'cancelled' } ) };
		await atBooking();
		expect( el( 'camera' ).hidden ).toBe( false );
	} );

	it( 'opens no camera while a read is out, clears the last error first, and fails on an empty result', async () => {
		const scan = vi.fn()
			.mockResolvedValueOnce( { ok: false, error: 'cancelled' } )
			.mockResolvedValueOnce( null )
			.mockResolvedValueOnce( { ok: true } );
		window.SitePwa = { api: 1, supports: () => true, scan };
		let release;
		const { device, issuer } = await atBooking();
		el( 'booking-error' ).textContent = 'old';
		expect( await issuer.read( '' ) ).toBe( false );
		click( '[data-wc-issuer="camera"]' );
		await vi.waitFor( () => expect( scan ).toHaveBeenCalledTimes( 1 ) );
		expect( el( 'booking-error' ).textContent ).toBe( '' );

		click( '[data-wc-issuer="camera"]' );
		await vi.waitFor( () => expect( el( 'booking-error' ).textContent ).toBe( 'No camera.' ) );
		el( 'booking-error' ).textContent = '';
		click( '[data-wc-issuer="camera"]' );
		await vi.waitFor( () => expect( el( 'booking-error' ).textContent ).toBe( 'No camera.' ) );

		device.request.mockImplementationOnce( ( path, options ) => {
			device.calls.push( { path, options } );
			return new Promise( ( resolve ) => {
				release = () => resolve( { ok: false, status: 400, data: { message: 'No.' } } );
			} );
		} );
		const out = issuer.read( CODE );
		click( '[data-wc-issuer="camera"]' );
		expect( scan ).toHaveBeenCalledTimes( 3 );
		release();
		await out;
	} );

	it( 'issues one booked ticket at a time, says it is issuing, and asks the state again after', async () => {
		let release;
		const { device } = await atBooking( [ answer( 200, { name: 'Maria S.', service: 5 } ) ] );
		reader( CODE );
		await vi.waitFor( () => expect( screen() ).toBe( 'type' ) );
		device.request.mockImplementationOnce( ( path, options ) => {
			device.calls.push( { path, options } );
			return new Promise( ( resolve ) => {
				release = () => resolve( { ok: true, status: 201, data: { code: 'A021', type: 'general', service: 'Declarações', ahead: 0, minutes: 0 } } );
			} );
		} );
		el( 'flow-error' ).textContent = 'old';
		click( '[data-wc-type="general"]' );
		expect( el( 'flow-error' ).textContent ).toBe( 'Issuing…' );
		click( '[data-wc-type="general"]' );
		expect( asks( device, 'issuer/booking/ticket' ) ).toBe( 1 );
		const before = device.calls.length;
		release();
		await vi.waitFor( () => expect( screen() ).toBe( 'issued' ) );
		expect( el( 'flow-error' ).textContent ).toBe( '' );
		expect( device.calls.slice( before ).some( ( c ) => 'issuer' === c.path ) ).toBe( true );
	} );

	it( 'keeps the booking on a server error that carries a message, and frees the issue after a lost answer', async () => {
		const { device, issuer } = await atBooking( [
			answer( 200, { name: 'Maria S.', service: 5 } ),
			answer( 500, { message: 'Internal detail.' } ),
			() => new Error( 'offline' ),
			answer( 201, { code: 'A022', type: 'general', service: 'Declarações', ahead: 0, minutes: 0 } ),
		] );
		reader( CODE );
		await vi.waitFor( () => expect( screen() ).toBe( 'type' ) );
		click( '[data-wc-type="general"]' );
		await vi.waitFor( () => expect( el( 'flow-error' ).textContent ).toBe( 'Could not issue.' ) );
		expect( screen() ).toBe( 'type' );
		expect( issuer.state().booking.name ).toBe( 'Maria S.' );
		el( 'flow-error' ).textContent = '';
		click( '[data-wc-type="general"]' );
		await vi.waitFor( () => expect( el( 'flow-error' ).textContent ).toBe( 'Could not issue.' ) );
		click( '[data-wc-type="general"]' );
		await vi.waitFor( () => expect( screen() ).toBe( 'issued' ) );
		expect( asks( device, 'issuer/booking/ticket' ) ).toBe( 3 );
	} );
} );

describe( 'booking a later day at the issuer (#306)', () => {
	const { isEmail, isDocument, mask, bookSteps, EMAIL_ROWS, IDLE_RECEIPT } = issuerApi;
	const BOOK_STRINGS = Object.assign( {}, STRINGS, {
		bookNone: 'No booking here.',
		freeOne: '1 free',
		freeMany: '%d free',
		timeRange: '%1$s–%2$s',
		loading: 'Loading…',
		loadFailed: 'Could not load.',
		noDays: 'No day free.',
		noSlots: 'No time free.',
		emailInvalid: 'Bad e-mail.',
		documentInvalid: 'Bad document.',
		consentNeeded: 'Tick the box.',
		booking: 'Booking…',
		bookRate: 'Too many.',
		bookFailed: 'Could not book.',
		booked: 'Confirmed',
		bookedPending: 'Awaiting approval',
		bookedWaitlist: 'Waiting list',
		receiptSent: 'Sent by e-mail.',
		receiptPending: 'Answer by e-mail.',
		receiptWaitlist: 'Told by e-mail.',
	} );
	const BOOK_CONFIG = Object.assign( {}, CONFIG, { strings: BOOK_STRINGS } );
	const SCREENS = `
	<div data-wc-screen="calendar" hidden><div data-wc-issuer="calendars"></div></div>
	<div data-wc-screen="day" hidden><p data-wc-issuer="day-error"></p>
		<div data-wc-issuer="month" hidden><button type="button" data-wc-month="-1">Prev</button><strong data-wc-issuer="month-title"></strong>
		<button type="button" data-wc-month="1">Next</button><div data-wc-issuer="days"></div></div></div>
	<div data-wc-screen="slot" hidden><p data-wc-issuer="slot-day"></p><p data-wc-issuer="slot-error"></p><div data-wc-issuer="slots"></div></div>
	<div data-wc-screen="email" hidden>
		<form data-wc-issuer="email-form"><input data-wc-issuer="email" readonly><p data-wc-issuer="email-error"></p>
		<div data-wc-issuer="email-keys"></div>
		<button type="button" data-wc-key="@">@</button><button type="button" data-wc-key=".com">.com</button></form>
	</div>
	<div data-wc-screen="document" hidden>
		<form data-wc-issuer="document-form"><output data-wc-issuer="document"></output><p data-wc-issuer="document-error"></p>
		<div class="wc-keypad">${ '0123456789'.split( '' ).map( ( d ) => `<button type="button" data-wc-key="${ d }" data-keypad>${ d }</button>` ).join( '' ) }</div></form>
	</div>
	<div data-wc-screen="consent" hidden>
		<p data-wc-issuer="summary"></p><p data-wc-issuer="approval" hidden></p>
		<label><input type="checkbox" data-wc-issuer="consent"><span data-wc-issuer="consent-text"></span></label>
		<p data-wc-issuer="consent-error"></p><button type="button" data-wc-issuer="book">Book</button>
	</div>
	<div data-wc-screen="receipt" hidden>
		<span data-wc-issuer="receipt-head"></span><span data-wc-issuer="receipt-calendar"></span><span data-wc-issuer="receipt-day"></span>
		<span data-wc-issuer="receipt-time"></span><span data-wc-issuer="receipt-note"></span>
		<figure data-wc-issuer="receipt-qr" hidden><div data-wc-issuer="receipt-code"></div></figure>
		<span data-wc-issuer="receipt-countdown"></span><button type="button" data-wc-issuer="receipt-done">Done</button>
	</div>`;
	const BOOK_MARKUP = MARKUP
		.replace( '<div data-wc-screen="type" hidden>', '<div data-wc-screen="type" hidden><h1 data-wc-issuer="type-title">Type</h1><h1 data-wc-issuer="book-title" hidden>Book</h1><div data-wc-issuer="types">' )
		.replace( '<button type="button" data-wc-issuer="schedule-card"', '</div><button type="button" data-wc-issuer="schedule-card"' )
		.replace( '<button type="submit" data-wc-issuer="issue">Issue</button>', '<button type="submit" data-wc-issuer="issue"><span data-wc-issuer="issue-label">Issue</span><span data-wc-issuer="next-label" hidden>Next</span></button><p data-wc-issuer="name-privacy"></p>' )
		.replace( '<div data-wc-screen="closed"', SCREENS + '<div data-wc-screen="closed"' );
	// One choice per service (#444): `name` is the service's, never the source's calendar.
	const CALENDAR = { calendar: 'ffc:7', service: 3, name: 'Visits', consent: 'I agree.', approval: false };
	const SLOT = { id: '09:00', start: '09:00', end: '09:30', free: 2, label: '' };

	function answer( status, data ) {
		return () => ( { status, data } );
	}

	async function booking( mode, calendars, answers ) {
		const device = fakeDevice( [ answer( 200, { ...OPEN, mode } ), answer( 200, calendars ), ...( answers || [] ) ] );
		// The site's clock: 1 December 2026, noon in São Paulo.
		device.now = () => Date.parse( '2026-12-01T15:00:00Z' );
		const issuer = createIssuer( { window, config: BOOK_CONFIG, device, keyboard } );
		await issuer.start();
		return { device, issuer };
	}

	function keypad( digits ) {
		digits.split( '' ).forEach( ( d ) => click( `[data-keypad][data-wc-key="${ d }"]` ) );
	}

	function emailKey( key ) {
		click( '@' === key ? '[data-wc-key="@"]' : `[data-wc-issuer="email-keys"] [data-wc-key="${ key }"]` );
	}

	function submit( key ) {
		el( key ).dispatchEvent( new window.Event( 'submit', { cancelable: true } ) );
	}

	async function toConsent( issuer, answers ) {
		click( '[data-wc-issuer="schedule-card"]' );
		await vi.waitFor( () => expect( document.querySelector( '[data-wc-day]' ) ).not.toBeNull() );
		expect( el( 'back' ).hidden ).toBe( false );
		click( '[data-wc-day="2026-12-10"]' );
		await vi.waitFor( () => expect( document.querySelector( '[data-wc-slot]' ) ).not.toBeNull() );
		expect( screen() ).toBe( 'slot' );
		expect( el( 'back' ).hidden ).toBe( false );
		click( '[data-wc-slot="0"]' );
		typeWord( 'ana' );
		press( 'space' );
		typeWord( 'souza' );
		submit( 'name-form' );
		Array.from( 'ana@x' ).forEach( emailKey );
		click( '[data-wc-key=".com"]' );
		submit( 'email-form' );
		keypad( '51817842080' );
		submit( 'document-form' );
		return answers;
	}

	beforeEach( () => {
		vi.useFakeTimers( { toFake: [ 'setTimeout', 'setInterval', 'clearTimeout', 'clearInterval', 'Date' ] } );
		window.localStorage.clear();
		document.body.innerHTML = BOOK_MARKUP;
	} );

	afterEach( () => {
		vi.useRealTimers();
		document.body.innerHTML = '';
		delete window.WaitCast;
	} );

	it( 'checks an e-mail and a CPF or RF as the site does, and never shows the digits', () => {
		expect( isEmail( 'ana@example.org' ) ).toBe( true );
		expect( isEmail( 'ana@example' ) ).toBe( false );
		expect( isEmail( 'ana example.org' ) ).toBe( false );
		expect( isDocument( '5181780' ) ).toBe( true );
		expect( isDocument( '51817842080' ) ).toBe( true );
		expect( isDocument( '518178420' ) ).toBe( false );
		expect( mask( '518' ) ).toBe( '•••' );
		expect( bookSteps( 1 ) ).toEqual( [ 'day', 'slot', 'name', 'email', 'document', 'consent' ] );
		expect( bookSteps( 2 )[ 0 ] ).toBe( 'calendar' );
		expect( EMAIL_ROWS.join( '' ) ).toContain( '.' );
	} );

	it( 'offers no booking in the tickets mode and asks nothing for it', async () => {
		const device = fakeDevice( [] );
		const issuer = createIssuer( { window, config: BOOK_CONFIG, device, keyboard } );
		await issuer.start();
		expect( device.calls.map( ( c ) => c.path ) ).toEqual( [ 'issuer' ] );
		expect( el( 'schedule-card' ).hidden ).toBe( true );
		expect( el( 'types' ).hidden ).toBe( false );
	} );

	it( 'never asks for a sector in the bookings mode, whatever the state lists (#585)', async () => {
		const sectors = [ { id: 10, name: 'HR', place: '', services: 1, open: true, opens: '' }, { id: 11, name: 'Desk', place: '', services: 1, open: true, opens: '' } ];
		const device = fakeDevice( [ answer( 200, { ...OPEN, mode: 'bookings', sectors } ), answer( 200, [ CALENDAR ] ) ] );
		device.now = () => Date.parse( '2026-12-01T15:00:00Z' );
		await createIssuer( { window, config: BOOK_CONFIG, device, keyboard } ).start();
		expect( screen() ).toBe( 'type' );
		expect( el( 'schedule-card' ).closest( '[data-wc-screen]' ).getAttribute( 'data-wc-screen' ) ).toBe( 'type' );
	} );

	it( 'shows only the booking in the bookings mode, and closes without a calendar', async () => {
		await booking( 'bookings', [ CALENDAR ] );
		expect( el( 'types' ).hidden ).toBe( true );
		expect( el( 'type-title' ).hidden ).toBe( true );
		expect( el( 'book-title' ).hidden ).toBe( false );
		expect( el( 'schedule-card' ).hidden ).toBe( false );
		expect( screen() ).toBe( 'type' );

		document.body.innerHTML = BOOK_MARKUP;
		await booking( 'bookings', [] );
		expect( screen() ).toBe( 'closed' );
		expect( el( 'closed-text' ).textContent ).toBe( 'No booking here.' );
	} );

	it( 'walks a booking to its receipt and forgets what was typed', async () => {
		window.WaitCast = { lastHour, qr: () => document.createElementNS( 'http://www.w3.org/2000/svg', 'svg' ) };
		const { device, issuer } = await booking( 'both', [ CALENDAR ], [
			answer( 200, [ { day: '2026-12-10', free: 3 } ] ),
			answer( 200, [ SLOT ] ),
			answer( 201, { status: 'confirmed', code: 'https://example.org/r/abc', day: '2026-12-10', start: '09:00', end: '09:30', label: '', calendar: 'Personal calendar 7' } ),
		] );
		click( '[data-wc-issuer="schedule-card"]' );
		expect( screen() ).toBe( 'day' );
		expect( el( 'step' ).textContent ).toBe( 'Step 1 of 6' );
		expect( el( 'chip' ).textContent ).toBe( 'Visits' );
		await vi.waitFor( () => expect( document.querySelector( '[data-wc-day]' ) ).not.toBeNull() );
		expect( device.calls[ 2 ].path ).toBe( 'issuer/book/days?calendar=ffc%3A7' );
		expect( document.querySelector( '[data-wc-day]' ).getAttribute( 'aria-label' ) ).toContain( '3 free' );

		click( '[data-wc-day="2026-12-10"]' );
		await vi.waitFor( () => expect( document.querySelector( '[data-wc-slot]' ) ).not.toBeNull() );
		expect( device.calls[ 3 ].path ).toBe( 'issuer/book/slots?calendar=ffc%3A7&day=2026-12-10' );
		expect( document.querySelector( '[data-wc-slot]' ).textContent ).toContain( '09:00–09:30' );

		click( '[data-wc-slot="0"]' );
		expect( screen() ).toBe( 'name' );
		expect( el( 'next-label' ).hidden ).toBe( false );
		expect( el( 'issue-label' ).hidden ).toBe( true );
		expect( el( 'name-privacy' ).hidden ).toBe( true );
		typeWord( 'ana' );
		submit( 'name-form' );
		expect( el( 'name-error' ).textContent ).toBe( 'Full name, please.' );
		press( 'space' );
		typeWord( 'souza' );
		submit( 'name-form' );
		expect( screen() ).toBe( 'email' );

		Array.from( 'ana@x' ).forEach( emailKey );
		emailKey( '@' );
		submit( 'email-form' );
		expect( el( 'email-error' ).textContent ).toBe( 'Bad e-mail.' );
		click( '[data-wc-key=".com"]' );
		expect( el( 'email' ).value ).toBe( 'ana@x.com' );
		submit( 'email-form' );
		expect( screen() ).toBe( 'document' );

		keypad( '518178420' );
		submit( 'document-form' );
		expect( el( 'document-error' ).textContent ).toBe( 'Bad document.' );
		keypad( '80' );
		expect( el( 'document' ).textContent ).toBe( '•••••••••••' );
		expect( document.body.innerHTML ).not.toContain( '51817842080' );
		submit( 'document-form' );
		expect( screen() ).toBe( 'consent' );
		expect( el( 'consent-text' ).textContent ).toBe( 'I agree.' );
		expect( el( 'approval' ).hidden ).toBe( true );

		click( '[data-wc-issuer="book"]' );
		expect( el( 'consent-error' ).textContent ).toBe( 'Tick the box.' );
		el( 'consent' ).checked = true;
		click( '[data-wc-issuer="book"]' );
		await vi.waitFor( () => expect( screen() ).toBe( 'receipt' ) );
		expect( el( 'back' ).hidden ).toBe( true );
		expect( device.calls[ 4 ] ).toEqual( {
			path: 'issuer/book',
			options: { method: 'POST', body: { calendar: 'ffc:7', day: '2026-12-10', slot: '09:00', name: 'Ana Souza', email: 'ana@x.com', document: '51817842080', consent: true } },
		} );
		expect( el( 'receipt-head' ).textContent ).toBe( 'Confirmed' );
		expect( el( 'receipt-calendar' ).textContent ).toBe( 'Visits' );
		expect( el( 'receipt-note' ).textContent ).toBe( 'Sent by e-mail.' );
		expect( el( 'receipt-qr' ).hidden ).toBe( false );
		expect( issuer.state() ).toMatchObject( { name: '', email: '', document: '', plan: null, flow: 'ticket' } );

		vi.advanceTimersByTime( IDLE_RECEIPT * 1000 );
		expect( screen() ).toBe( 'type' );
		expect( el( 'receipt-qr' ).hidden ).toBe( true );
	} );

	it( 'opens the bookings choice with both, and goes straight to the one left (#430)', async () => {
		let state = { ...OPEN, mode: 'both', bookings: true };
		const reply = ( path ) => {
			if ( 'issuer' === path ) {
				return { status: 200, data: state };
			}
			return { status: 200, data: 'issuer/book' === path ? [ CALENDAR ] : [ { day: '2026-12-10', free: 3 } ] };
		};
		const device = fakeDevice( Array.from( { length: 40 }, () => reply ) );
		const issuer = createIssuer( { window, config: BOOK_CONFIG, device, keyboard } );
		await issuer.start();
		expect( el( 'schedule-card' ).hidden ).toBe( false );
		expect( el( 'schedule-both' ).hidden ).toBe( false );
		expect( el( 'schedule-qr' ).hidden ).toBe( true );
		expect( el( 'schedule-book' ).hidden ).toBe( true );

		click( '[data-wc-issuer="schedule-card"]' );
		expect( screen() ).toBe( 'schedule' );
		expect( el( 'step' ).textContent ).toBe( 'Step 1 of 3' );
		expect( el( 'back' ).hidden ).toBe( false );
		click( '[data-wc-issuer="back"]' );
		expect( screen() ).toBe( 'type' );

		// Back from either option returns to the choice.
		click( '[data-wc-issuer="schedule-card"]' );
		click( '[data-wc-issuer="booking-start"]' );
		expect( screen() ).toBe( 'booking' );
		click( '[data-wc-issuer="back"]' );
		expect( screen() ).toBe( 'schedule' );
		click( '[data-wc-issuer="book-start"]' );
		expect( screen() ).toBe( 'day' );
		click( '[data-wc-issuer="back"]' );
		expect( screen() ).toBe( 'schedule' );
		expect( issuer.state().flow ).toBe( 'ticket' );

		// Walking away returns to the start.
		await vi.advanceTimersByTimeAsync( IDLE_STEPS );
		expect( screen() ).toBe( 'type' );

		// The QR leaves: the card goes straight to booking a later day.
		click( '[data-wc-issuer="schedule-card"]' );
		state = { ...OPEN, mode: 'both' };
		await vi.advanceTimersByTimeAsync( POLL_EVERY + SIGNAL_EVERY );
		expect( screen() ).toBe( 'type' );
		expect( el( 'schedule-both' ).hidden ).toBe( true );
		expect( el( 'schedule-book' ).hidden ).toBe( false );
		click( '[data-wc-issuer="schedule-card"]' );
		expect( screen() ).toBe( 'day' );
		click( '[data-wc-issuer="back"]' );
		expect( screen() ).toBe( 'type' );
		issuer.stop();
	} );

	it( 'draws the days as a month from Sunday, a dot on each day with a free place (#439)', async () => {
		await booking( 'both', [ CALENDAR ], [
			answer( 200, [ { day: '2026-12-02', free: 4 }, { day: '2026-12-10', free: 1 } ] ),
		] );
		click( '[data-wc-issuer="schedule-card"]' );
		await vi.waitFor( () => expect( el( 'month' ).hidden ).toBe( false ) );
		const grid = el( 'days' );
		expect( grid.querySelectorAll( '.wc-issuer-month-head' ) ).toHaveLength( 7 );
		// 1 December 2026 is a Tuesday: two blanks after the heads.
		const cells = [ ...grid.children ].slice( 7 );
		expect( cells[ 0 ].textContent ).toBe( '' );
		expect( cells[ 1 ].textContent ).toBe( '' );
		expect( cells[ 2 ].textContent ).toBe( '1' );
		expect( cells ).toHaveLength( 2 + 31 );
		expect( [ ...grid.querySelectorAll( 'button[data-wc-day]' ) ].map( ( b ) => b.getAttribute( 'data-wc-day' ) ) ).toEqual( [ '2026-12-02', '2026-12-10' ] );
		expect( grid.querySelector( '[data-wc-day="2026-12-02"] .wc-issuer-month-dot' ) ).not.toBeNull();
		expect( grid.querySelector( '[data-wc-day="2026-12-10"]' ).getAttribute( 'aria-label' ) ).toContain( '1 free' );
		expect( el( 'month-title' ).textContent ).toContain( '2026' );
		expect( document.querySelector( '[data-wc-month="-1"]' ).disabled ).toBe( true );
		expect( document.querySelector( '[data-wc-month="1"]' ).disabled ).toBe( true );
	} );

	it( 'never offers today, even when the source lists it, and marks it (#439)', async () => {
		await booking( 'both', [ CALENDAR ], [
			answer( 200, [ { day: '2026-12-01', free: 9 }, { day: '2026-12-03', free: 2 } ] ),
		] );
		click( '[data-wc-issuer="schedule-card"]' );
		await vi.waitFor( () => expect( el( 'month' ).hidden ).toBe( false ) );
		expect( document.querySelector( '[data-wc-day="2026-12-01"]' ) ).toBeNull();
		expect( document.querySelector( '[data-wc-day="2026-12-03"]' ) ).not.toBeNull();
		const today = document.querySelector( '.wc-issuer-month-day.is-today' );
		expect( today.textContent ).toBe( '1' );
		expect( today.tagName ).toBe( 'SPAN' );
	} );

	it( 'moves only between months that hold a free place, skipping a closed one (#439)', async () => {
		await booking( 'both', [ CALENDAR ], [
			answer( 200, [ { day: '2026-12-21', free: 2 }, { day: '2027-02-03', free: 5 } ] ),
			answer( 200, [ SLOT ] ),
			answer( 200, [ { day: '2026-12-21', free: 2 }, { day: '2027-02-03', free: 5 } ] ),
		] );
		click( '[data-wc-issuer="schedule-card"]' );
		await vi.waitFor( () => expect( document.querySelector( '[data-wc-day="2026-12-21"]' ) ).not.toBeNull() );
		const prev = document.querySelector( '[data-wc-month="-1"]' );
		const next = document.querySelector( '[data-wc-month="1"]' );
		expect( prev.disabled ).toBe( true );
		expect( next.disabled ).toBe( false );
		click( '[data-wc-month="1"]' );
		// January has no free place, so the arrow goes straight to February.
		expect( document.querySelector( '[data-wc-day="2027-02-03"]' ) ).not.toBeNull();
		expect( el( 'month-title' ).textContent ).toMatch( /fevereiro/i );
		expect( next.disabled ).toBe( true );
		expect( prev.disabled ).toBe( false );
		click( '[data-wc-month="1"]' );
		expect( el( 'month-title' ).textContent ).toMatch( /fevereiro/i );
		click( '[data-wc-day="2027-02-03"]' );
		await vi.waitFor( () => expect( document.querySelector( '[data-wc-slot]' ) ).not.toBeNull() );
		click( '[data-wc-issuer="back"]' );
		// Back to the days, it opens on the month of the day chosen.
		await vi.waitFor( () => expect( document.querySelector( '[data-wc-day="2027-02-03"]' ) ).not.toBeNull() );
		expect( el( 'month-title' ).textContent ).toMatch( /fevereiro/i );
	} );

	it( 'opens another calendar on its own first month (#439)', async () => {
		await booking( 'both', [ CALENDAR, { ...CALENDAR, calendar: 'ffc:8', name: 'Meetings' } ], [
			answer( 200, [ { day: '2026-12-21', free: 2 }, { day: '2027-02-03', free: 5 } ] ),
			answer( 200, [ { day: '2026-12-22', free: 1 }, { day: '2027-02-04', free: 1 } ] ),
		] );
		click( '[data-wc-issuer="schedule-card"]' );
		click( '[data-wc-calendar="0"]' );
		await vi.waitFor( () => expect( document.querySelector( '[data-wc-day="2026-12-21"]' ) ).not.toBeNull() );
		click( '[data-wc-month="1"]' );
		click( '[data-wc-issuer="back"]' );
		click( '[data-wc-calendar="1"]' );
		await vi.waitFor( () => expect( document.querySelector( '[data-wc-day="2026-12-22"]' ) ).not.toBeNull() );
		expect( el( 'month-title' ).textContent ).toMatch( /dezembro/i );
	} );

	it( 'offers two services that share a calendar as two choices (#444)', async () => {
		const { device } = await booking( 'both', [ CALENDAR, { ...CALENDAR, service: 5, name: 'Hiring' } ], [
			answer( 200, [ { day: '2026-12-10', free: 1 } ] ),
		] );
		click( '[data-wc-issuer="schedule-card"]' );
		expect( screen() ).toBe( 'calendar' );
		expect( [ ...el( 'calendars' ).querySelectorAll( '.wc-issuer-service-name' ) ].map( ( node ) => node.textContent ) ).toEqual( [ 'Visits', 'Hiring' ] );
		click( '[data-wc-calendar="1"]' );
		expect( el( 'chip' ).textContent ).toBe( 'Hiring' );
		await vi.waitFor( () => expect( device.calls.some( ( call ) => 'issuer/book/days?calendar=ffc%3A7' === call.path ) ).toBe( true ) );
	} );

	it( 'hides the month when no day has a free place', async () => {
		await booking( 'both', [ CALENDAR ], [ answer( 200, [] ) ] );
		click( '[data-wc-issuer="schedule-card"]' );
		await vi.waitFor( () => expect( el( 'day-error' ).textContent ).not.toBe( 'Loading…' ) );
		expect( el( 'month' ).hidden ).toBe( true );
		expect( el( 'days' ).children ).toHaveLength( 0 );
	} );

	it( 'lists the services when several book, and steps back one at a time', async () => {
		const { issuer } = await booking( 'both', [ CALENDAR, { ...CALENDAR, calendar: 'ffc:8', service: 4, name: 'Meetings', approval: true } ], [
			answer( 200, [ { day: '2026-12-10', free: 1 } ] ),
		] );
		click( '[data-wc-issuer="schedule-card"]' );
		expect( screen() ).toBe( 'calendar' );
		expect( el( 'step' ).textContent ).toBe( 'Step 1 of 7' );
		expect( [ ...el( 'calendars' ).querySelectorAll( '.wc-issuer-service-name' ) ].map( ( node ) => node.textContent ) ).toEqual( [ 'Visits', 'Meetings' ] );
		click( '[data-wc-calendar="1"]' );
		expect( screen() ).toBe( 'day' );
		expect( el( 'chip' ).textContent ).toBe( 'Meetings' );
		await vi.waitFor( () => expect( document.querySelector( '[data-wc-day]' ).getAttribute( 'aria-label' ) ).toContain( '1 free' ) );
		click( '[data-wc-issuer="back"]' );
		expect( screen() ).toBe( 'calendar' );
		click( '[data-wc-issuer="back"]' );
		expect( screen() ).toBe( 'type' );
		expect( issuer.state().flow ).toBe( 'ticket' );
	} );

	it( 'says why a list is empty or failed', async () => {
		await booking( 'both', [ CALENDAR ], [ answer( 200, [] ) ] );
		click( '[data-wc-issuer="schedule-card"]' );
		await vi.waitFor( () => expect( el( 'day-error' ).textContent ).toBe( 'No day free.' ) );

		document.body.innerHTML = BOOK_MARKUP;
		await booking( 'both', [ CALENDAR ], [ answer( 503, { message: 'down' } ) ] );
		click( '[data-wc-issuer="schedule-card"]' );
		await vi.waitFor( () => expect( el( 'day-error' ).textContent ).toBe( 'Could not load.' ) );

		document.body.innerHTML = BOOK_MARKUP;
		await booking( 'both', [ CALENDAR ], [ () => new Error( 'offline' ) ] );
		click( '[data-wc-issuer="schedule-card"]' );
		await vi.waitFor( () => expect( el( 'day-error' ).textContent ).toBe( 'Could not load.' ) );
	} );

	it( 'routes each refusal to the step it concerns', async () => {
		const days = answer( 200, [ { day: '2026-12-10', free: 3 } ] );
		const slots = answer( 200, [ SLOT ] );
		const { issuer } = await booking( 'both', [ CALENDAR ], [ days, slots, answer( 400, { code: 'waitcast_book_invalid', message: 'Check the e-mail.', data: { field: 'email' } } ) ] );
		await toConsent( issuer );
		el( 'consent' ).checked = true;
		click( '[data-wc-issuer="book"]' );
		await vi.waitFor( () => expect( screen() ).toBe( 'email' ) );
		expect( el( 'email-error' ).textContent ).toBe( 'Check the e-mail.' );
		expect( issuer.state().document ).toBe( '51817842080' );

		click( '[data-wc-issuer="back"]' );
		expect( screen() ).toBe( 'name' );
	} );

	it( 'reloads the times when the slot is gone, and says when it is too many or failed', async () => {
		const { device, issuer } = await booking( 'both', [ CALENDAR ], [
			answer( 200, [ { day: '2026-12-10', free: 3 } ] ),
			answer( 200, [ SLOT ] ),
			answer( 409, { code: 'waitcast_slot_gone', message: 'Taken.' } ),
			answer( 200, [ SLOT ] ),
		] );
		await toConsent( issuer );
		el( 'consent' ).checked = true;
		click( '[data-wc-issuer="book"]' );
		await vi.waitFor( () => expect( screen() ).toBe( 'slot' ) );
		await vi.waitFor( () => expect( device.calls ).toHaveLength( 6 ) );
		await vi.waitFor( () => expect( el( 'slot-error' ).textContent ).toBe( 'Taken.' ) );

		click( '[data-wc-slot="0"]' );
		expect( screen() ).toBe( 'name' );
		expect( issuer.state().name ).toBe( 'Ana Souza' );

		submit( 'name-form' );
		submit( 'email-form' );
		submit( 'document-form' );
		el( 'consent' ).checked = true;
		device.request.mockImplementationOnce( () => Promise.resolve( { ok: false, status: 429, data: { message: 'x' } } ) );
		click( '[data-wc-issuer="book"]' );
		await vi.waitFor( () => expect( el( 'consent-error' ).textContent ).toBe( 'Too many.' ) );
		device.request.mockImplementationOnce( () => Promise.resolve( { ok: false, status: 503, data: { message: 'raw' } } ) );
		click( '[data-wc-issuer="book"]' );
		await vi.waitFor( () => expect( el( 'consent-error' ).textContent ).toBe( 'Could not book.' ) );
		device.request.mockImplementationOnce( () => Promise.resolve( { ok: false, status: 400, data: { message: 'Closed that day.' } } ) );
		click( '[data-wc-issuer="book"]' );
		await vi.waitFor( () => expect( el( 'consent-error' ).textContent ).toBe( 'Closed that day.' ) );
		device.request.mockImplementationOnce( () => Promise.reject( new Error( 'offline' ) ) );
		click( '[data-wc-issuer="book"]' );
		await vi.waitFor( () => expect( el( 'consent-error' ).textContent ).toBe( 'Could not book.' ) );
	} );

	/*
	 * Sending the booking (#802).
	 */
	const DAYS = () => answer( 200, [ { day: '2026-12-10', free: 3 } ] );
	const SLOTS = () => answer( 200, [ SLOT ] );
	const MADE = { status: 'confirmed', code: 'tok', day: '2026-12-10', start: '09:00', end: '09:30', label: '' };

	function bookCalls( device ) {
		return device.calls.filter( ( made ) => 'issuer/book' === made.path && made.options && 'POST' === made.options.method );
	}

	it( 'sums the booking up on the confirmation, with the box clear every time', async () => {
		const { issuer } = await booking( 'both', [ CALENDAR ], [ DAYS(), SLOTS() ] );
		await toConsent( issuer );
		expect( el( 'summary' ).textContent ).toBe( 'Visits · quinta-feira, 10 de dezembro · 09:00–09:30' );
		el( 'consent' ).checked = true;
		click( '[data-wc-issuer="back"]' );
		submit( 'document-form' );
		expect( screen() ).toBe( 'consent' );
		expect( el( 'consent' ).checked ).toBe( false );
	} );

	it( 'asks for the consent even where the page has no box for it', async () => {
		el( 'consent' ).remove();
		const { device, issuer } = await booking( 'both', [ CALENDAR ], [ DAYS(), SLOTS() ] );
		await toConsent( issuer );
		expect( screen() ).toBe( 'consent' );
		await expect( issuer.book() ).resolves.toBe( false );
		expect( el( 'consent-error' ).textContent ).toBe( 'Tick the box.' );
		expect( bookCalls( device ) ).toHaveLength( 0 );
	} );

	it( 'books nothing outside a booking or before a time is chosen', async () => {
		const { device, issuer } = await booking( 'both', [ CALENDAR ], [ DAYS() ] );
		el( 'consent' ).checked = true;
		await expect( issuer.book() ).resolves.toBe( false );
		expect( el( 'consent-error' ).textContent ).toBe( '' );
		click( '[data-wc-issuer="schedule-card"]' );
		await vi.waitFor( () => expect( document.querySelector( '[data-wc-day]' ) ).not.toBeNull() );
		el( 'consent' ).checked = true;
		await expect( issuer.book() ).resolves.toBe( false );
		expect( el( 'consent-error' ).textContent ).toBe( '' );
		expect( bookCalls( device ) ).toHaveLength( 0 );
	} );

	it( 'sends one booking at a time, saying so with its button off', async () => {
		const { device, issuer } = await booking( 'both', [ CALENDAR ], [ DAYS(), SLOTS() ] );
		await toConsent( issuer );
		el( 'consent' ).checked = true;
		let release;
		device.request.mockImplementationOnce( () => new Promise( ( resolve ) => {
			release = () => resolve( { ok: true, status: 201, data: MADE } );
		} ) );
		const sent = issuer.book();
		expect( el( 'book' ).disabled ).toBe( true );
		expect( el( 'consent-error' ).textContent ).toBe( 'Booking…' );
		await expect( issuer.book() ).resolves.toBe( false );
		expect( device.request.mock.calls.filter( ( made ) => 'issuer/book' === made[ 0 ] && made[ 1 ] && 'POST' === made[ 1 ].method ) ).toHaveLength( 1 );
		release();
		await expect( sent ).resolves.toBe( true );
		expect( el( 'book' ).disabled ).toBe( false );
	} );

	it( 'opens the step a refusal names, and keeps any other on the confirmation', async () => {
		const { device, issuer } = await booking( 'both', [ CALENDAR ], [ DAYS(), SLOTS() ] );
		await toConsent( issuer );
		const refuse = ( status, data ) => device.request.mockImplementationOnce( () => Promise.resolve( { ok: false, status, data } ) );
		const again = async ( step ) => {
			while ( 'consent' !== screen() ) {
				submit( `${ step }-form` );
				step = { name: 'email', email: 'document', document: 'consent' }[ step ];
			}
			el( 'consent' ).checked = true;
		};
		for ( const field of [ 'name', 'document' ] ) {
			el( 'consent' ).checked = true;
			refuse( 400, { message: `Check the ${ field }.`, data: { field } } );
			await expect( issuer.book() ).resolves.toBe( false );
			expect( screen() ).toBe( field );
			expect( el( `${ field }-error` ).textContent ).toBe( `Check the ${ field }.` );
			await again( field );
		}
		refuse( 400, { data: { field: 'document' } } );
		await issuer.book();
		expect( el( 'document-error' ).textContent ).toBe( '' );
		await again( 'document' );
		refuse( 400, { message: 'Tick it.', data: { field: 'consent' } } );
		await issuer.book();
		expect( screen() ).toBe( 'consent' );
		expect( el( 'consent-error' ).textContent ).toBe( 'Tick it.' );
		el( 'consent' ).checked = true;
		refuse( 403, { message: 'Not you.', data: { field: 'name' } } );
		await issuer.book();
		expect( screen() ).toBe( 'consent' );
		expect( el( 'consent-error' ).textContent ).toBe( 'Not you.' );
		refuse( 400, { message: 'Not that.', data: { field: 'calendar' } } );
		await issuer.book();
		expect( screen() ).toBe( 'consent' );
		expect( el( 'consent-error' ).textContent ).toBe( 'Not that.' );
		refuse( 500, { message: 'Internal.' } );
		await issuer.book();
		expect( el( 'consent-error' ).textContent ).toBe( 'Could not book.' );
		device.request.mockImplementationOnce( () => Promise.reject( new Error( 'offline' ) ) );
		await expect( issuer.book() ).resolves.toBe( false );
		expect( el( 'book' ).disabled ).toBe( false );
	} );

	it( 'books where the page has no button of its own', async () => {
		el( 'book' ).remove();
		const { issuer } = await booking( 'both', [ CALENDAR ], [ DAYS(), SLOTS(), answer( 201, MADE ) ] );
		await toConsent( issuer );
		el( 'consent' ).checked = true;
		await expect( issuer.book() ).resolves.toBe( true );
		expect( screen() ).toBe( 'receipt' );
	} );

	it( 'drops a refusal that comes after the person left', async () => {
		const { device, issuer } = await booking( 'both', [ CALENDAR ], [ DAYS(), SLOTS() ] );
		await toConsent( issuer );
		el( 'consent' ).checked = true;
		let release;
		device.request.mockImplementationOnce( () => new Promise( ( resolve ) => {
			release = () => resolve( { ok: false, status: 400, data: { message: 'Check the e-mail.', data: { field: 'email' } } } );
		} ) );
		const sent = issuer.book();
		issuer.go( 'type' );
		release();
		await expect( sent ).resolves.toBe( false );
		expect( screen() ).toBe( 'type' );
	} );

	it( 'reloads the times with no reason when the site gives none', async () => {
		const { device, issuer } = await booking( 'both', [ CALENDAR ], [ DAYS(), SLOTS(), answer( 409, {} ), SLOTS() ] );
		await toConsent( issuer );
		el( 'consent' ).checked = true;
		await issuer.book();
		expect( screen() ).toBe( 'slot' );
		await vi.waitFor( () => expect( device.calls ).toHaveLength( 6 ) );
		expect( el( 'slot-error' ).textContent ).toBe( '' );
	} );

	it( 'says a waiting-list or plain booking, with its day, and counts down a second at a time', async () => {
		const { issuer } = await booking( 'both', [ CALENDAR ], [ DAYS(), SLOTS(), answer( 201, { ...MADE, status: 'waitlist' } ) ] );
		await toConsent( issuer );
		el( 'consent' ).checked = true;
		await issuer.book();
		expect( el( 'receipt-head' ).textContent ).toBe( 'Waiting list' );
		expect( el( 'receipt-note' ).textContent ).toBe( 'Told by e-mail.' );
		expect( el( 'receipt-day' ).textContent ).toBe( 'quinta-feira, 10 de dezembro de 2026' );
		expect( el( 'receipt-countdown' ).textContent ).toBe( `Back in ${ IDLE_RECEIPT } s.` );
		vi.advanceTimersByTime( 1000 );
		expect( screen() ).toBe( 'receipt' );
		expect( el( 'receipt-countdown' ).textContent ).toBe( `Back in ${ IDLE_RECEIPT - 1 } s.` );

		document.body.innerHTML = BOOK_MARKUP;
		const plain = await booking( 'both', [ CALENDAR ], [ DAYS(), SLOTS(), answer( 201, { ...MADE, status: undefined } ) ] );
		await toConsent( plain.issuer );
		el( 'consent' ).checked = true;
		await plain.issuer.book();
		expect( el( 'receipt-head' ).textContent ).toBe( 'Confirmed' );
	} );

	it( 'says a pending or waiting-list booking as such', async () => {
		const { issuer } = await booking( 'both', [ { ...CALENDAR, approval: true } ], [
			answer( 200, [ { day: '2026-12-10', free: 1 } ] ),
			answer( 200, [ { ...SLOT, label: 'Room 2', free: 1 } ] ),
			answer( 201, { status: 'pending', code: 'tok', day: '2026-12-10', start: '09:00', end: '09:30', label: 'Room 2', calendar: 'Visits' } ),
		] );
		await toConsent( issuer );
		expect( el( 'approval' ).hidden ).toBe( false );
		el( 'consent' ).checked = true;
		click( '[data-wc-issuer="book"]' );
		await vi.waitFor( () => expect( screen() ).toBe( 'receipt' ) );
		expect( el( 'receipt-head' ).textContent ).toBe( 'Awaiting approval' );
		expect( el( 'receipt-time' ).textContent ).toBe( '09:00–09:30 · Room 2' );
		expect( el( 'receipt-qr' ).hidden ).toBe( true );
		click( '[data-wc-issuer="receipt-done"]' );
		expect( screen() ).toBe( 'type' );
	} );

	it( 'forgets the booking when the person walks away', async () => {
		const { issuer } = await booking( 'both', [ CALENDAR ], [ answer( 200, [ { day: '2026-12-10', free: 1 } ] ), answer( 200, [ SLOT ] ) ] );
		await toConsent( issuer );
		expect( issuer.state().document ).toBe( '51817842080' );
		vi.advanceTimersByTime( IDLE_STEPS * 1000 );
		expect( screen() ).toBe( 'type' );
		expect( issuer.state() ).toMatchObject( { name: '', email: '', document: '', plan: null } );
	} );

	/*
	 * What the booking leaves behind and what its header says (#802).
	 */
	it( 'clears what was shown for the booking when it is forgotten', async () => {
		const { issuer } = await booking( 'both', [ CALENDAR ], [ answer( 200, [ { day: '2026-12-10', free: 1 } ] ), answer( 200, [ SLOT ] ) ] );
		await toConsent( issuer );
		el( 'consent' ).checked = true;
		expect( el( 'document' ).textContent ).not.toBe( '' );
		issuer.go( 'type' );
		expect( el( 'email' ).value ).toBe( '' );
		expect( el( 'document' ).textContent ).toBe( '' );
		expect( el( 'consent' ).checked ).toBe( false );
	} );

	it( 'forgets the digits on the way back from the document, and only there', async () => {
		const { issuer } = await booking( 'both', [ CALENDAR ], [ answer( 200, [ { day: '2026-12-10', free: 1 } ] ), answer( 200, [ SLOT ] ) ] );
		await toConsent( issuer );
		click( '[data-wc-issuer="back"]' );
		expect( screen() ).toBe( 'document' );
		expect( issuer.state().document ).toBe( '51817842080' );
		click( '[data-wc-issuer="back"]' );
		expect( screen() ).toBe( 'email' );
		expect( issuer.state().document ).toBe( '' );
		expect( el( 'document' ).textContent ).toBe( '' );
	} );

	it( 'names the calendar on the chip only once one is chosen, and counts only the booking steps', async () => {
		const OTHER = { ...CALENDAR, calendar: 'ffc:8', name: 'Clinic' };
		const { issuer } = await booking( 'both', [ CALENDAR, OTHER ], [ answer( 200, [ { day: '2026-12-10', free: 1 } ] ) ] );
		click( '[data-wc-issuer="schedule-card"]' );
		expect( screen() ).toBe( 'calendar' );
		expect( el( 'step' ).textContent ).toBe( 'Step 1 of 7' );
		expect( el( 'chip' ).textContent ).toBe( '' );
		expect( el( 'chip' ).hidden ).toBe( true );
		issuer.state().plan.calendar = OTHER;
		issuer.go( 'calendar' );
		expect( el( 'chip' ).textContent ).toBe( '' );
		click( '[data-wc-calendar="0"]' );
		expect( screen() ).toBe( 'day' );
		expect( el( 'step' ).textContent ).toBe( 'Step 2 of 7' );
		expect( el( 'chip' ).textContent ).toBe( 'Visits' );
		expect( el( 'chip' ).hidden ).toBe( false );
	} );

	it( 'shows the receipt\'s code as a QR, and none without an encoder', async () => {
		window.WaitCast = { lastHour, qr: () => document.createElementNS( 'http://www.w3.org/2000/svg', 'svg' ) };
		try {
			const { issuer } = await booking( 'both', [ CALENDAR ], [
				answer( 200, [ { day: '2026-12-10', free: 1 } ] ),
				answer( 200, [ SLOT ] ),
				answer( 201, { status: 'confirmed', code: 'https://example.org/r/abc', day: '2026-12-10', start: '09:00', end: '09:30', label: '', calendar: 'Visits' } ),
			] );
			await toConsent( issuer );
			el( 'consent' ).checked = true;
			click( '[data-wc-issuer="book"]' );
			await vi.waitFor( () => expect( screen() ).toBe( 'receipt' ) );
			expect( el( 'receipt-code' ).querySelectorAll( 'svg' ) ).toHaveLength( 1 );

			window.WaitCast = { lastHour, qr: 'not a function' };
			issuer.go( 'receipt' );
			expect( el( 'receipt-qr' ).hidden ).toBe( false, 'The receipt step keeps its code.' );
		} finally {
			delete window.WaitCast;
		}
	} );

	it( 'asks for no calendar where the issuer records access, and keeps none the site refuses', async () => {
		const access = fakeDevice( [ answer( 200, { ...OPEN, mode: 'both', purpose: 'access', access: { fields: [] } } ) ] );
		await createIssuer( { window, config: BOOK_CONFIG, device: access, keyboard } ).start();
		expect( access.calls.map( ( c ) => c.path ) ).not.toContain( 'issuer/book' );

		document.body.innerHTML = BOOK_MARKUP;
		const { device, issuer } = await booking( 'both', null );
		expect( device.calls[ 1 ].path ).toBe( 'issuer/book' );
		expect( issuer.state().calendars ).toEqual( [] );
		issuer.startBook();
		expect( issuer.state().flow ).toBe( 'ticket' );
		expect( screen() ).toBe( 'type' );
	} );

	it( 'keeps no calendar list from a failed answer that carries one', async () => {
		const device = fakeDevice( [ answer( 200, { ...OPEN, mode: 'both' } ), answer( 500, [ CALENDAR ] ) ] );
		const issuer = createIssuer( { window, config: BOOK_CONFIG, device, keyboard } );
		await issuer.start();
		expect( issuer.state().calendars ).toEqual( [] );
	} );

	it( 'starts a booking from a clean ticket, with nothing chosen', async () => {
		const { issuer } = await booking( 'both', [ CALENDAR ], [ answer( 200, [] ) ] );
		click( '[data-wc-type="general"]' );
		expect( issuer.state().kind ).toBe( 'general' );
		issuer.startBook();
		expect( issuer.state().kind ).toBe( null );
		expect( issuer.state().plan ).toMatchObject( { calendar: CALENDAR, day: null, month: null, slot: null } );
		expect( issuer.state().plan.slots ).toEqual( [] );
	} );

	it( 'opens nothing from a hidden bookings card in the tickets mode', async () => {
		const { issuer } = await booking( 'tickets', [ CALENDAR ] );
		click( '[data-wc-issuer="schedule-card"]' );
		expect( screen() ).toBe( 'type' );
		expect( issuer.state().flow ).toBe( 'ticket' );
	} );

	it( 'labels the name step for a ticket as the last step, and for a booking as one more', async () => {
		el( 'root' ).insertAdjacentHTML( 'beforeend', '<p data-wc-issuer="document-book" hidden></p><p data-wc-issuer="document-access"></p>' );
		await booking( 'both', [ CALENDAR ], [ answer( 200, [ { day: '2026-12-10', free: 1 } ] ), answer( 200, [ SLOT ] ) ] );
		click( '[data-wc-type="general"]' );
		click( '[data-wc-service="3"]' );
		expect( el( 'issue-label' ).hidden ).toBe( false );
		expect( el( 'next-label' ).hidden ).toBe( true );
		expect( el( 'name-privacy' ).hidden ).toBe( false );
		expect( el( 'document-book' ).hidden ).toBe( false );
		expect( el( 'document-access' ).hidden ).toBe( true );
	} );

	it( 'shows what was typed again on the way back to the e-mail and the document', async () => {
		const { issuer } = await booking( 'both', [ CALENDAR ], [ answer( 200, [ { day: '2026-12-10', free: 1 } ] ), answer( 200, [ SLOT ] ) ] );
		await toConsent( issuer );
		expect( screen() ).toBe( 'consent' );
		el( 'document' ).textContent = 'stale';
		el( 'email' ).value = 'stale';
		click( '[data-wc-issuer="back"]' );
		expect( screen() ).toBe( 'document' );
		expect( el( 'document' ).textContent ).toBe( '•••••••••••' );
		submit( 'document-form' );
		issuer.go( 'email' );
		expect( el( 'email' ).value ).toBe( 'ana@x.com' );
	} );

	it( 'draws each choice as a button, with its detail only where there is one', async () => {
		const OTHER = { ...CALENDAR, calendar: 'ffc:8', name: 'Clinic' };
		await booking( 'both', [ CALENDAR, OTHER ], [
			answer( 200, [ { day: '2026-12-10', free: 1 } ] ),
			answer( 200, [ SLOT, { ...SLOT, id: '10:00', start: '10:00', end: '10:30', free: 1, label: 'Room 2' } ] ),
		] );
		click( '[data-wc-issuer="schedule-card"]' );
		const calendar = document.querySelector( '[data-wc-calendar="1"]' );
		expect( calendar.type ).toBe( 'button' );
		expect( calendar.className ).toBe( 'wc-issuer-service' );
		expect( calendar.querySelector( '.wc-issuer-service-name' ).textContent ).toBe( 'Clinic' );
		expect( calendar.children ).toHaveLength( 1 );
		click( '[data-wc-calendar="0"]' );
		await vi.waitFor( () => expect( document.querySelector( '[data-wc-day]' ) ).not.toBeNull() );
		click( '[data-wc-day="2026-12-10"]' );
		await vi.waitFor( () => expect( document.querySelector( '[data-wc-slot]' ) ).not.toBeNull() );
		const slots = Array.from( document.querySelectorAll( '[data-wc-slot]' ) );
		expect( slots.map( ( b ) => b.querySelector( '.wc-issuer-service-wait' ).textContent ) ).toEqual( [ '2 free', '1 free' ] );
		expect( slots[ 0 ].querySelector( '.wc-issuer-service-wait' ).className ).toBe( 'wc-issuer-service-wait wc-muted' );
		expect( slots[ 1 ].querySelector( '.wc-issuer-service-name' ).textContent ).toBe( '10:00–10:30 · Room 2' );
	} );

	it( 'names the day as written, whatever the site\'s zone', async () => {
		const far = Object.assign( {}, BOOK_CONFIG, { timezone: 'Pacific/Kiritimati', locale: 'en-US' } );
		const device = fakeDevice( [ answer( 200, { ...OPEN, mode: 'both' } ), answer( 200, [ CALENDAR ] ), answer( 200, [ { day: '2026-12-10', free: 1 } ] ), answer( 200, [ SLOT ] ) ] );
		device.now = () => Date.parse( '2026-12-01T15:00:00Z' );
		await createIssuer( { window, config: far, device, keyboard } ).start();
		click( '[data-wc-issuer="schedule-card"]' );
		await vi.waitFor( () => expect( document.querySelector( '[data-wc-day]' ) ).not.toBeNull() );
		click( '[data-wc-day="2026-12-10"]' );
		expect( el( 'slot-day' ).textContent ).toBe( 'Thursday, December 10' );

		document.body.innerHTML = BOOK_MARKUP;
		const west = Object.assign( {}, BOOK_CONFIG, { timezone: 'Pacific/Pago_Pago', locale: 'en-US' } );
		const other = fakeDevice( [ answer( 200, { ...OPEN, mode: 'both' } ), answer( 200, [ CALENDAR ] ), answer( 200, [ { day: '2026-12-10', free: 1 } ] ), answer( 200, [ SLOT ] ) ] );
		other.now = () => Date.parse( '2026-12-01T15:00:00Z' );
		await createIssuer( { window, config: west, device: other, keyboard } ).start();
		click( '[data-wc-issuer="schedule-card"]' );
		await vi.waitFor( () => expect( document.querySelector( '[data-wc-day]' ) ).not.toBeNull() );
		click( '[data-wc-day="2026-12-10"]' );
		expect( el( 'slot-day' ).textContent ).toBe( 'Thursday, December 10' );
	} );

	it( 'empties the list and says it is loading while a list is asked', async () => {
		let release;
		const { device } = await booking( 'both', [ CALENDAR ] );
		device.request.mockImplementationOnce( ( path, options ) => {
			device.calls.push( { path, options } );
			return new Promise( ( resolve ) => {
				release = () => resolve( { ok: true, status: 200, data: [ { day: '2026-12-10', free: 1 } ] } );
			} );
		} );
		el( 'days' ).innerHTML = '<button>old</button>';
		el( 'month' ).hidden = false;
		click( '[data-wc-issuer="schedule-card"]' );
		expect( el( 'days' ).textContent ).toBe( '' );
		expect( el( 'month' ).hidden ).toBe( true );
		expect( el( 'day-error' ).textContent ).toBe( 'Loading…' );
		release();
		await vi.waitFor( () => expect( el( 'day-error' ).textContent ).toBe( '' ) );
		expect( el( 'month' ).hidden ).toBe( false );
	} );

	it( 'draws nothing a list answers after the person left the step', async () => {
		let release;
		const { device, issuer } = await booking( 'both', [ CALENDAR ] );
		device.request.mockImplementationOnce( ( path, options ) => {
			device.calls.push( { path, options } );
			return new Promise( ( resolve ) => {
				release = () => resolve( { ok: true, status: 200, data: [ { day: '2026-12-10', free: 1 } ] } );
			} );
		} );
		click( '[data-wc-issuer="schedule-card"]' );
		issuer.go( 'type' );
		release();
		await Promise.resolve();
		await Promise.resolve();
		expect( document.querySelector( '[data-wc-day]' ) ).toBeNull();
		expect( screen() ).toBe( 'type' );
	} );

	it.each( [
		[ 'a body that is no list', answer( 200, { days: [] } ), 'Could not load.' ],
		[ 'a refusal with its message', answer( 400, { message: 'Calendar closed.' } ), 'Calendar closed.' ],
		[ 'a server error that carries a message', answer( 500, { message: 'Internal detail.' } ), 'Could not load.' ],
		[ 'an empty list', answer( 200, [] ), 'No day free.' ],
	] )( 'says why on %s', async ( _, reply, said ) => {
		const { issuer } = await booking( 'both', [ CALENDAR ], [ reply ] );
		click( '[data-wc-issuer="schedule-card"]' );
		await vi.waitFor( () => expect( el( 'day-error' ).textContent ).toBe( said ) );
		expect( issuer.state().plan.days ).toEqual( [] );
	} );

	it( 'draws the calendars afresh each time, and says one free place in its own words', async () => {
		const OTHER = { ...CALENDAR, calendar: 'ffc:8', name: 'Clinic' };
		const words = Object.assign( {}, BOOK_CONFIG, { strings: Object.assign( {}, BOOK_STRINGS, { freeOne: 'Last place' } ) } );
		const device = fakeDevice( [ answer( 200, { ...OPEN, mode: 'both' } ), answer( 200, [ CALENDAR, OTHER ] ), answer( 200, [ { day: '2026-12-10', free: 1 } ] ), answer( 200, [ { ...SLOT, free: 1 } ] ) ] );
		device.now = () => Date.parse( '2026-12-01T15:00:00Z' );
		const issuer = createIssuer( { window, config: words, device, keyboard } );
		await issuer.start();
		click( '[data-wc-issuer="schedule-card"]' );
		issuer.go( 'calendar' );
		expect( el( 'calendars' ).childNodes ).toHaveLength( 2 );
		click( '[data-wc-calendar="0"]' );
		await vi.waitFor( () => expect( document.querySelector( '[data-wc-day]' ) ).not.toBeNull() );
		click( '[data-wc-day="2026-12-10"]' );
		await vi.waitFor( () => expect( document.querySelector( '[data-wc-slot]' ) ).not.toBeNull() );
		expect( document.querySelector( '[data-wc-slot] .wc-issuer-service-wait' ).textContent ).toBe( 'Last place' );
	} );

	/*
	 * The month grid and the two keypads (#802).
	 */
	async function toEmail( issuer ) {
		click( '[data-wc-issuer="schedule-card"]' );
		await vi.waitFor( () => expect( document.querySelector( '[data-wc-day]' ) ).not.toBeNull() );
		click( '[data-wc-day="2026-12-10"]' );
		await vi.waitFor( () => expect( document.querySelector( '[data-wc-slot]' ) ).not.toBeNull() );
		click( '[data-wc-slot="0"]' );
		typeWord( 'ana' );
		press( 'space' );
		typeWord( 'souza' );
		submit( 'name-form' );
		expect( screen() ).toBe( 'email' );
		return issuer;
	}

	it( 'opens on the earliest month whatever the order of the days, and redraws it whole', async () => {
		await booking( 'both', [ CALENDAR ], [
			answer( 200, [ { day: '2027-01-05', free: 2 }, { day: '2026-12-10', free: 3 } ] ),
		] );
		click( '[data-wc-issuer="schedule-card"]' );
		await vi.waitFor( () => expect( el( 'month' ).hidden ).toBe( false ) );
		const expected = new Intl.DateTimeFormat( 'pt-BR', { timeZone: 'UTC', month: 'long', year: 'numeric' } ).format( new Date( '2026-12-01T12:00:00Z' ) );
		expect( el( 'month-title' ).textContent ).toBe( expected );
		const count = el( 'days' ).childNodes.length;
		click( '[data-wc-month="1"]' );
		click( '[data-wc-month="-1"]' );
		expect( el( 'month-title' ).textContent ).toBe( expected );
		expect( el( 'days' ).childNodes ).toHaveLength( count );		expect( el( 'days' ).firstChild.className ).toBe( 'wc-issuer-month-head' );

		// The arrow before the first month moves nowhere.
		click( '[data-wc-month="-1"]' );
		expect( el( 'month' ).hidden ).toBe( false );
		expect( el( 'month-title' ).textContent ).toBe( expected );
	} );

	it( 'heads the week with the narrow day names, hidden from a reader, and labels each open day in full', async () => {
		await booking( 'both', [ CALENDAR ], [ answer( 200, [ { day: '2026-12-10', free: 3 } ] ) ] );
		click( '[data-wc-issuer="schedule-card"]' );
		await vi.waitFor( () => expect( el( 'month' ).hidden ).toBe( false ) );
		const narrow = new Intl.DateTimeFormat( 'pt-BR', { timeZone: 'UTC', weekday: 'narrow' } );
		const heads = Array.from( el( 'days' ).querySelectorAll( '.wc-issuer-month-head' ) );
		expect( heads.map( ( h ) => h.textContent ) ).toEqual( [ 1, 2, 3, 4, 5, 6, 7 ].map( ( d ) => narrow.format( new Date( `2026-11-0${ d }T12:00:00Z` ) ) ) );
		expect( heads.every( ( h ) => 'true' === h.getAttribute( 'aria-hidden' ) ) ).toBe( true );
		const open = document.querySelector( '[data-wc-day="2026-12-10"]' );
		expect( open.type ).toBe( 'button' );
		expect( open.className ).toBe( 'wc-issuer-month-day is-open' );
		const full = new Intl.DateTimeFormat( 'pt-BR', { timeZone: 'UTC', weekday: 'long', day: 'numeric', month: 'long' } ).format( new Date( '2026-12-10T12:00:00Z' ) );
		expect( open.getAttribute( 'aria-label' ) ).toBe( full + ', 3 free' );
		expect( open.firstChild.nodeValue ).toBe( '10' );
		expect( open.querySelector( '.wc-issuer-month-dot' ).getAttribute( 'aria-hidden' ) ).toBe( 'true' );
		expect( el( 'days' ).querySelectorAll( '.is-today' ) ).toHaveLength( 1 );
	} );

	it( 'reads today off the browser clock where the device gives none, on the site\'s calendar', async () => {
		vi.setSystemTime( new Date( '2026-12-01T15:00:00Z' ) );
		const us = Object.assign( {}, BOOK_CONFIG, { locale: 'en-US' } );
		const device = fakeDevice( [ answer( 200, { ...OPEN, mode: 'both' } ), answer( 200, [ CALENDAR ] ), answer( 200, [ { day: '2026-12-01', free: 9 }, { day: '2026-12-03', free: 2 } ] ) ] );
		await createIssuer( { window, config: us, device, keyboard } ).start();
		click( '[data-wc-issuer="schedule-card"]' );
		await vi.waitFor( () => expect( el( 'month' ).hidden ).toBe( false ) );
		expect( document.querySelector( '[data-wc-day="2026-12-01"]' ) ).toBeNull();
		expect( document.querySelector( '.is-today' ).textContent ).toBe( '1' );
	} );

	it( 'types the e-mail in lower case, one at sign, up to its longest, and clears its error', async () => {
		const { issuer } = await booking( 'both', [ CALENDAR ], [ answer( 200, [ { day: '2026-12-10', free: 1 } ] ), answer( 200, [ SLOT ] ) ] );
		await toEmail( issuer );
		issuer.press( 'AB' );
		issuer.press( '@' );
		issuer.press( '@' );
		expect( el( 'email' ).value ).toBe( 'ab@' );
		issuer.press( 'backspace' );
		expect( issuer.state().email ).toBe( 'ab' );
		el( 'email-error' ).textContent = 'Bad e-mail.';
		issuer.press( 'clear' );
		expect( issuer.state().email ).toBe( '' );
		expect( el( 'email' ).value ).toBe( '' );
		expect( el( 'email-error' ).textContent ).toBe( '' );

		issuer.press( 'a'.repeat( 250 ) );
		issuer.press( 'bcdef' );
		expect( issuer.state().email ).toHaveLength( 250 );
		issuer.press( 'bcde' );
		expect( issuer.state().email ).toHaveLength( 254 );
	} );

	it( 'types the document one digit at a time, at most eleven, and clears its error', async () => {
		const { issuer } = await booking( 'both', [ CALENDAR ], [ answer( 200, [ { day: '2026-12-10', free: 1 } ] ), answer( 200, [ SLOT ] ) ] );
		await toEmail( issuer );
		Array.from( 'ana@x.com' ).forEach( ( k ) => issuer.press( k ) );
		submit( 'email-form' );
		expect( screen() ).toBe( 'document' );
		issuer.press( '12' );
		issuer.press( 'x' );
		issuer.press( 'x1' );
		issuer.press( '1x' );
		expect( issuer.state().document ).toBe( '' );
		'123456789012'.split( '' ).forEach( ( d ) => issuer.press( d ) );
		expect( issuer.state().document ).toBe( '12345678901' );
		issuer.press( 'backspace' );
		expect( issuer.state().document ).toBe( '1234567890' );
		el( 'document-error' ).textContent = 'Bad document.';
		issuer.press( 'clear' );
		expect( issuer.state().document ).toBe( '' );
		expect( el( 'document' ).textContent ).toBe( '' );
		expect( el( 'document-error' ).textContent ).toBe( '' );
	} );
} );

describe( 'the change signal (#520)', () => {
	const SIGNAL = { url: 'https://example.org/wp-content/uploads/waitcast-signal/abc.txt', heartbeat: 300 };
	let fetched;
	let body;

	beforeEach( () => {
		vi.useFakeTimers();
		window.localStorage.clear();
		document.body.innerHTML = MARKUP;
		fetched = [];
		body = '100';
		window.fetch = vi.fn( ( address, options ) => {
			fetched.push( { address, options } );
			if ( body instanceof Error ) {
				return Promise.reject( body );
			}
			return Promise.resolve( { ok: true, text: () => Promise.resolve( body ) } );
		} );
	} );

	afterEach( () => {
		vi.useRealTimers();
		delete window.fetch;
		document.body.innerHTML = '';
	} );

	async function signalled( extra ) {
		const device = fakeDevice( [] );
		device.request.mockImplementation( () => {
			device.calls.push( {} );
			return Promise.resolve( { ok: true, status: 200, data: { ...OPEN, signal: SIGNAL, ...( extra || {} ) } } );
		} );
		device.now = () => Date.now();
		const issuer = createIssuer( { window, config: CONFIG, device, keyboard } );
		await issuer.start();
		return { device, issuer };
	}

	it( 'reads the file every SIGNAL_EVERY and asks the route only when it moves', async () => {
		const { device, issuer } = await signalled();
		expect( device.request ).toHaveBeenCalledTimes( 1 );

		// The first read sets the mark.
		await vi.advanceTimersByTimeAsync( SIGNAL_EVERY );
		expect( fetched ).toHaveLength( 1 );
		expect( fetched[ 0 ].address ).toMatch( /^https:\/\/example\.org\/.+\/abc\.txt\?v=\d+$/ );
		expect( fetched[ 0 ].options ).toMatchObject( { cache: 'no-store', credentials: 'omit' } );
		expect( device.request ).toHaveBeenCalledTimes( 2 );

		// Still: nothing asked, well past the old 30 s poll.
		await vi.advanceTimersByTimeAsync( POLL_EVERY * 2 );
		expect( fetched.length ).toBeGreaterThan( 6 );
		expect( device.request ).toHaveBeenCalledTimes( 2 );

		// It moves: the route, once.
		body = '200';
		await vi.advanceTimersByTimeAsync( SIGNAL_EVERY );
		expect( device.request ).toHaveBeenCalledTimes( 3 );
		await vi.advanceTimersByTimeAsync( SIGNAL_EVERY );
		expect( device.request ).toHaveBeenCalledTimes( 3 );
		issuer.stop();
	} );

	it( 'asks the route at the heartbeat however still the file', async () => {
		const { device, issuer } = await signalled();
		await vi.advanceTimersByTimeAsync( SIGNAL_EVERY );
		expect( device.request ).toHaveBeenCalledTimes( 2 );
		await vi.advanceTimersByTimeAsync( SIGNAL.heartbeat * 1000 - SIGNAL_EVERY );
		expect( device.request ).toHaveBeenCalledTimes( 2 );
		await vi.advanceTimersByTimeAsync( SIGNAL_EVERY );
		expect( device.request ).toHaveBeenCalledTimes( 3 );
		issuer.stop();
	} );

	it( 'asks the route when a read fails or says nothing it trusts', async () => {
		const { device, issuer } = await signalled();
		await vi.advanceTimersByTimeAsync( SIGNAL_EVERY );
		expect( device.request ).toHaveBeenCalledTimes( 2 );
		body = new Error( 'gone' );
		await vi.advanceTimersByTimeAsync( SIGNAL_EVERY );
		expect( device.request ).toHaveBeenCalledTimes( 3 );
		body = '<html>';
		await vi.advanceTimersByTimeAsync( SIGNAL_EVERY );
		expect( device.request ).toHaveBeenCalledTimes( 4 );
		await vi.advanceTimersByTimeAsync( SIGNAL_EVERY );
		expect( device.request ).toHaveBeenCalledTimes( 5 );
		issuer.stop();
	} );

	it( 'gives a read up SIGNAL_TIMEOUT later', async () => {
		const { device, issuer } = await signalled();
		await vi.advanceTimersByTimeAsync( SIGNAL_EVERY );
		const aborted = [];
		window.fetch = vi.fn( ( address, options ) => new Promise( ( resolve, reject ) => {
			options.signal.addEventListener( 'abort', () => {
				aborted.push( address );
				reject( new Error( 'aborted' ) );
			} );
		} ) );
		await vi.advanceTimersByTimeAsync( SIGNAL_EVERY + SIGNAL_TIMEOUT - 1 );
		expect( aborted ).toHaveLength( 0 );
		await vi.advanceTimersByTimeAsync( 1 );
		expect( aborted ).toHaveLength( 1 );
		expect( device.request ).toHaveBeenCalledTimes( 3 );
		issuer.stop();
	} );

	it( 'asks the route once when the clock reaches changes_at, which no write marks', async () => {
		const at = Math.floor( Date.now() / 1000 ) + 20;
		const { device, issuer } = await signalled( { changes_at: at } );
		await vi.advanceTimersByTimeAsync( SIGNAL_EVERY );
		expect( device.request ).toHaveBeenCalledTimes( 2 );
		await vi.advanceTimersByTimeAsync( 10 * 1000 );
		expect( device.request ).toHaveBeenCalledTimes( 2 );
		await vi.advanceTimersByTimeAsync( 10 * 1000 );
		expect( device.request ).toHaveBeenCalledTimes( 3 );
		await vi.advanceTimersByTimeAsync( 30 * 1000 );
		expect( device.request ).toHaveBeenCalledTimes( 3 );
		issuer.stop();
	} );

	it( 'reads the site clock for changes_at, not the device clock', async () => {
		const at = Math.floor( Date.now() / 1000 ) + 3600;
		const device = fakeDevice( [] );
		device.request.mockImplementation( () => Promise.resolve( { ok: true, status: 200, data: { ...OPEN, signal: SIGNAL, changes_at: at } } ) );
		device.now = () => Date.now() + 3600 * 1000;
		const issuer = createIssuer( { window, config: CONFIG, device, keyboard } );
		await issuer.start();
		// The turn, then the first read of the file.
		await vi.advanceTimersByTimeAsync( SIGNAL_EVERY );
		expect( device.request ).toHaveBeenCalledTimes( 2 );
		expect( fetched ).toHaveLength( 0 );
		await vi.advanceTimersByTimeAsync( SIGNAL_EVERY );
		expect( device.request ).toHaveBeenCalledTimes( 3 );
		issuer.stop();
	} );

	it( 'asks at changes_at to the millisecond, on the device clock where the site gives none (#802)', async () => {
		vi.setSystemTime( Math.ceil( Date.now() / 1000 ) * 1000 );
		const at = Date.now() / 1000 + 20;
		const device = fakeDevice( [] );
		device.request.mockImplementation( () => Promise.resolve( { ok: true, status: 200, data: { ...OPEN, signal: SIGNAL, changes_at: at } } ) );
		const issuer = createIssuer( { window, config: CONFIG, device, keyboard } );
		await issuer.start();
		await vi.advanceTimersByTimeAsync( SIGNAL_EVERY );
		expect( device.request ).toHaveBeenCalledTimes( 2 );
		// The beat at 20 s is the moment itself.
		await vi.advanceTimersByTimeAsync( 3 * SIGNAL_EVERY );
		expect( device.request ).toHaveBeenCalledTimes( 3 );
		issuer.stop();
	} );

	it( 'reads nothing while a request to the route is out', async () => {
		const { device, issuer } = await signalled();
		await vi.advanceTimersByTimeAsync( SIGNAL_EVERY );
		expect( device.request ).toHaveBeenCalledTimes( 2 );
		body = '200';
		device.request.mockImplementation( () => new Promise( () => {} ) );
		await vi.advanceTimersByTimeAsync( SIGNAL_EVERY );
		expect( device.request ).toHaveBeenCalledTimes( 3 );
		const reads = fetched.length;
		body = '300';
		await vi.advanceTimersByTimeAsync( SIGNAL_EVERY * 3 );
		expect( fetched ).toHaveLength( reads );
		expect( device.request ).toHaveBeenCalledTimes( 3 );
		issuer.stop();
	} );

	it( 'asks every POLL_EVERY without a signal', async () => {
		const { device, issuer } = await started();
		await vi.advanceTimersByTimeAsync( POLL_EVERY - SIGNAL_EVERY );
		expect( device.calls ).toHaveLength( 1 );
		await vi.advanceTimersByTimeAsync( SIGNAL_EVERY );
		expect( device.calls ).toHaveLength( 2 );
		expect( fetched ).toHaveLength( 0 );
		issuer.stop();
	} );

	it( 'reads nothing while the retries own the pace', async () => {
		const { device, issuer } = await signalled();
		await vi.advanceTimersByTimeAsync( SIGNAL_EVERY );
		device.request.mockImplementation( () => Promise.reject( new Error( 'offline' ) ) );
		body = '300';
		await vi.advanceTimersByTimeAsync( SIGNAL_EVERY );
		expect( device.request ).toHaveBeenCalledTimes( 3 );
		const reads = fetched.length;
		await vi.advanceTimersByTimeAsync( RETRY_STEP - 1 );
		expect( fetched ).toHaveLength( reads );
		issuer.stop();
	} );

	it( 'starts the mark again when the signal names another file', async () => {
		const { device, issuer } = await signalled();
		await vi.advanceTimersByTimeAsync( SIGNAL_EVERY );
		expect( device.request ).toHaveBeenCalledTimes( 2 );
		const moved = { url: SIGNAL.url.replace( 'abc', 'def' ), heartbeat: 300 };
		device.request.mockImplementation( () => Promise.resolve( { ok: true, status: 200, data: { ...OPEN, signal: moved } } ) );
		body = '200';
		await vi.advanceTimersByTimeAsync( SIGNAL_EVERY );
		expect( device.request ).toHaveBeenCalledTimes( 3 );
		await vi.advanceTimersByTimeAsync( SIGNAL_EVERY );
		expect( fetched[ fetched.length - 1 ].address ).toContain( '/def.txt?' );
		expect( device.request ).toHaveBeenCalledTimes( 4 );
		await vi.advanceTimersByTimeAsync( SIGNAL_EVERY );
		expect( device.request ).toHaveBeenCalledTimes( 4 );
		issuer.stop();
	} );
} );

describe( 'the sector step (#585)', () => {
	const SECTORS = {
		...OPEN,
		bookings: true,
		services: [
			{ id: 3, name: 'Férias', queue: 10, waits: { general: { ahead: 4, minutes: 15 }, priority: { ahead: 0, minutes: 0 } } },
			{ id: 4, name: 'Licenças', queue: 10, waits: { general: { ahead: 1, minutes: 8 }, priority: { ahead: 0, minutes: 0 } } },
			{ id: 5, name: 'Posse', queue: 11, waits: { general: { ahead: 0, minutes: 0 }, priority: { ahead: 0, minutes: 0 } } },
		],
		sectors: [
			{ id: 10, name: 'Recursos Humanos', place: '2º andar, sala 204', services: 2, open: true, opens: '' },
			{ id: 11, name: 'Posse', place: '', services: 1, open: true, opens: '' },
			{ id: 12, name: 'Biblioteca', place: 'Anexo', services: 1, open: false, opens: 'tomorrow at 08:00' },
			{ id: 13, name: 'Arquivo', place: '', services: 3, open: false, opens: '' },
		],
		terms: { ask: 'Which sector will serve you?' },
	};
	const sector = ( id ) => document.querySelector( `[data-wc-sector="${ id }"]` );

	beforeEach( () => {
		vi.useFakeTimers();
		window.localStorage.clear();
		document.body.innerHTML = MARKUP;
	} );

	afterEach( () => {
		vi.useRealTimers();
		document.body.innerHTML = '';
	} );

	it( 'starts at the sectors, named in the location\'s term, with the bookings\' card under them', async () => {
		await started( [ () => ( { status: 200, data: SECTORS } ) ] );
		expect( screen() ).toBe( 'sector' );
		expect( el( 'sector-title' ).textContent ).toBe( 'Which sector will serve you?' );
		expect( el( 'step' ).textContent ).toBe( 'Step 1 of 4' );
		expect( el( 'back' ).hidden ).toBe( true );
		expect( el( 'schedule-card' ).closest( '[data-wc-screen]' ).getAttribute( 'data-wc-screen' ) ).toBe( 'sector' );
		expect( el( 'schedule-card' ).hidden ).toBe( false );
		const card = sector( 10 );
		expect( card.querySelector( '[data-wc-field="name"]' ).textContent ).toBe( 'Recursos Humanos' );
		expect( card.querySelector( '[data-wc-field="place"]' ).textContent ).toBe( '2º andar, sala 204' );
		expect( card.querySelector( '[data-wc-field="note"]' ).textContent ).toBe( '2 services · wait about 8 min' );
		expect( sector( 11 ).querySelector( '[data-wc-field="place"]' ).hidden ).toBe( true );
		expect( sector( 11 ).querySelector( '[data-wc-field="note"]' ).textContent ).toBe( '1 service' );
		expect( sector( 12 ).disabled ).toBe( true );
		expect( sector( 12 ).classList.contains( 'is-closed' ) ).toBe( true );
		expect( sector( 12 ).querySelector( '[data-wc-field="note"]' ).textContent ).toBe( 'Closed now · opens tomorrow at 08:00' );
		expect( sector( 13 ).querySelector( '[data-wc-field="note"]' ).textContent ).toBe( 'Closed now' );
		expect( sector( 10 ).disabled ).toBe( false );
	} );

	it( 'asks the kind, then only the sector\'s services, and goes back the same way', async () => {
		const { device } = await started( [ () => ( { status: 200, data: SECTORS } ) ] );
		click( '[data-wc-sector="10"]' );
		expect( screen() ).toBe( 'type' );
		expect( el( 'chip' ).textContent ).toBe( 'Recursos Humanos · 2º andar, sala 204' );
		expect( el( 'step' ).textContent ).toBe( 'Step 2 of 4' );
		expect( el( 'back' ).hidden ).toBe( false );
		click( '[data-wc-type="general"]' );
		expect( screen() ).toBe( 'service' );
		expect( el( 'chip' ).textContent ).toBe( 'General · Recursos Humanos · 2º andar, sala 204' );
		expect( Array.from( document.querySelectorAll( '[data-wc-service]' ) ).map( ( n ) => n.getAttribute( 'data-wc-service' ) ) ).toEqual( [ '3', '4' ] );
		click( '[data-wc-issuer="back"]' );
		expect( screen() ).toBe( 'type' );
		expect( el( 'chip' ).textContent ).toBe( 'Recursos Humanos · 2º andar, sala 204' );
		click( '[data-wc-type="general"]' );
		click( '[data-wc-service="4"]' );
		expect( screen() ).toBe( 'name' );
		expect( el( 'step' ).textContent ).toBe( 'Step 4 of 4' );
		click( '[data-wc-issuer="back"]' );
		expect( screen() ).toBe( 'service' );
		click( '[data-wc-issuer="back"]' );
		click( '[data-wc-issuer="back"]' );
		expect( screen() ).toBe( 'sector' );
		expect( device.calls.filter( ( c ) => 'issuer/tickets' === c.path ) ).toEqual( [] );
	} );

	it( 'skips the service step for a sector with one service, and issues for it', async () => {
		const { device } = await started( Array.from( { length: 5 }, () => () => ( { status: 200, data: SECTORS } ) ) );
		click( '[data-wc-sector="11"]' );
		click( '[data-wc-type="general"]' );
		expect( screen() ).toBe( 'name' );
		expect( el( 'step' ).textContent ).toBe( 'Step 3 of 3' );
		expect( el( 'chip' ).textContent ).toBe( 'General · Posse' );
		typeWord( 'ana' );
		press( 'space' );
		typeWord( 'lima' );
		device.request.mockImplementationOnce( ( path, options ) => {
			device.calls.push( { path, options } );
			return Promise.resolve( { ok: true, status: 201, data: { code: 'PO001', type: 'general', service: 'Posse', ahead: 0, minutes: 0 } } );
		} );
		el( 'name-form' ).dispatchEvent( new window.Event( 'submit', { cancelable: true } ) );
		await vi.waitFor( () => expect( screen() ).toBe( 'issued' ) );
		expect( device.calls.find( ( c ) => 'issuer/tickets' === c.path ).options.body ).toEqual( { service: 5, type: 'general', name: 'Ana Lima' } );
		click( '[data-wc-issuer="done"]' );
		expect( screen() ).toBe( 'sector' );
		click( '[data-wc-sector="11"]' );
		click( '[data-wc-type="general"]' );
		click( '[data-wc-issuer="back"]' );
		expect( screen() ).toBe( 'type' );
		expect( el( 'chip' ).textContent ).toBe( 'Posse' );
	} );

	it( 'does not open a closed sector, and returns to the sectors when left midway', async () => {
		await started( [ () => ( { status: 200, data: SECTORS } ) ] );
		sector( 12 ).disabled = false;
		click( '[data-wc-sector="12"]' );
		expect( screen() ).toBe( 'sector' );
		click( '[data-wc-sector="10"]' );
		vi.advanceTimersByTime( IDLE_STEPS );
		expect( screen() ).toBe( 'sector' );
		expect( el( 'chip' ).hidden ).toBe( true );
	} );

	it( 'follows the state: sectors that leave send the start back to the kinds, and back again', async () => {
		const { issuer } = await started( [
			() => ( { status: 200, data: SECTORS } ),
			() => ( { status: 200, data: { ...SECTORS, sectors: null } } ),
			() => ( { status: 200, data: SECTORS } ),
			() => ( { status: 200, data: { ...SECTORS, sectors: [ SECTORS.sectors[ 1 ], SECTORS.sectors[ 0 ] ] } } ),
			() => ( { status: 200, data: { ...SECTORS, sectors: [ SECTORS.sectors[ 0 ] ] } } ),
		] );
		await issuer.refresh();
		expect( screen() ).toBe( 'type' );
		expect( el( 'schedule-card' ).closest( '[data-wc-screen]' ).getAttribute( 'data-wc-screen' ) ).toBe( 'type' );
		expect( el( 'step' ).textContent ).toBe( 'Step 1 of 3' );
		await issuer.refresh();
		expect( screen() ).toBe( 'sector' );
		await issuer.refresh();
		expect( document.querySelector( '[data-wc-issuer="sectors"] button' ).getAttribute( 'data-wc-sector' ) ).toBe( '11' );
		click( '[data-wc-sector="10"]' );
		await issuer.refresh();
		expect( screen() ).toBe( 'type' );
		expect( el( 'chip' ).textContent ).toBe( 'Recursos Humanos · 2º andar, sala 204' );
	} );

	it( 'drops a sector that left or closed, and closes from the sectors with the location', async () => {
		const { issuer } = await started( [
			() => ( { status: 200, data: SECTORS } ),
			() => ( { status: 200, data: { ...SECTORS, sectors: [ SECTORS.sectors[ 1 ], SECTORS.sectors[ 2 ] ] } } ),
			() => ( { status: 200, data: { ...SECTORS, issuing: false, sectors: null } } ),
		] );
		click( '[data-wc-sector="10"]' );
		expect( screen() ).toBe( 'type' );
		await issuer.refresh();
		expect( screen() ).toBe( 'sector' );
		expect( el( 'chip' ).hidden ).toBe( true );
		await issuer.refresh();
		expect( screen() ).toBe( 'closed' );
	} );

	it( 'gives the sectors way to the offline screen when the site stops answering', async () => {
		const { device } = await started( [ () => ( { status: 200, data: SECTORS } ) ] );
		device.request.mockImplementation( () => Promise.reject( new Error( 'offline' ) ) );
		await vi.advanceTimersByTimeAsync( POLL_EVERY + RETRY_STEP * 3 );
		expect( screen() ).toBe( 'sector' );
		await vi.advanceTimersByTimeAsync( RETRY_STEP * 3 );
		expect( screen() ).toBe( 'offline' );
	} );

	it( 'loads a newer page at the sectors, and says a person holds it once a sector is chosen', async () => {
		const { device, issuer } = await started( Array.from( { length: 3 }, () => () => ( { status: 200, data: SECTORS } ) ) );
		device.outdated = vi.fn( () => true );
		device.update = vi.fn( () => true );
		await issuer.refresh();
		expect( device.update ).toHaveBeenLastCalledWith( { waiting: [] } );
		click( '[data-wc-sector="10"]' );
		await issuer.refresh();
		expect( device.update ).toHaveBeenLastCalledWith( { waiting: [ 'busy' ] } );
	} );

	it( 'reads a booking from the sectors\' start and comes back to it', async () => {
		await started( [ () => ( { status: 200, data: SECTORS } ) ] );
		click( '[data-wc-issuer="schedule-card"]' );
		expect( screen() ).toBe( 'booking' );
		click( '[data-wc-issuer="back"]' );
		expect( screen() ).toBe( 'sector' );
	} );
} );

/*
 * What each step leaves behind (#802): the choice, the countdown, the
 * receipt's code and every error line belong to the ticket being made, and
 * a step that starts another one clears them; the chip names only what was
 * chosen so far.
 */
describe( 'what a step clears and names (#802)', () => {
	const TIERS = [
		{ id: 't1', name: 'Priority 80+', color: 'red', groups: [ 'elderly-80' ], text: 'Aged 80 or over.' },
		{ id: 't2', name: 'Priority service', color: 'gold', groups: [ 'elderly' ] },
	];
	const LEVELS = { ...OPEN, tiers: TIERS };
	const levels = () => ( { status: 200, data: LEVELS } );

	beforeEach( () => {
		vi.useFakeTimers();
		window.localStorage.clear();
		document.body.innerHTML = MARKUP;
	} );

	afterEach( () => {
		vi.useRealTimers();
		document.body.innerHTML = '';
	} );

	/** At the name step with a priority ticket for service 3, a name typed. */
	async function midway() {
		const run = await started();
		click( '[data-wc-type="priority"]' );
		click( '[data-wc-service="3"]' );
		typeWord( 'ana' );
		return run;
	}

	async function issued( run ) {
		run.device.request.mockImplementationOnce( ( path, options ) => {
			run.device.calls.push( { path, options } );
			return Promise.resolve( { ok: true, status: 201, data: { code: 'A001', type: 'general', service: 'Matrícula', ahead: 0, minutes: 0 } } );
		} );
		click( '[data-wc-type="general"]' );
		click( '[data-wc-service="3"]' );
		typeWord( 'ana' );
		press( 'space' );
		typeWord( 'lima' );
		el( 'name-form' ).dispatchEvent( new window.Event( 'submit', { cancelable: true } ) );
		await vi.waitFor( () => expect( screen() ).toBe( 'issued' ) );
	}

	it.each( [ 'loading', 'offline', 'sector', 'schedule', 'closed', 'issued', 'booking', 'receipt', 'entered' ] )( 'drops the choice and the name on the %s step', async ( next ) => {
		const { issuer } = await midway();
		expect( issuer.state().kind ).toBe( 'priority' );
		issuer.go( next );
		expect( issuer.state() ).toMatchObject( { kind: null, tier: null, service: null, name: '' } );
	} );

	it( 'keeps the choice on a step of the same ticket', async () => {
		const { issuer } = await midway();
		issuer.go( 'service' );
		expect( issuer.state() ).toMatchObject( { kind: 'priority', service: OPEN.services[ 0 ] } );
	} );

	it( 'stops the return countdown when a step outside the ticket opens', async () => {
		const run = await started();
		await issued( run );
		run.issuer.go( 'offline' );
		vi.advanceTimersByTime( ( IDLE_ISSUED + 2 ) * 1000 );
		expect( screen() ).toBe( 'offline' );
	} );

	it.each( [ 'receipt', 'entered' ] )( 'keeps the return countdown running into the %s step', async ( next ) => {
		const run = await started();
		await issued( run );
		run.issuer.go( next );
		vi.advanceTimersByTime( ( IDLE_ISSUED + 2 ) * 1000 );
		expect( screen() ).toBe( 'type' );
	} );

	it( 'takes the receipt\'s code away with the receipt', async () => {
		el( 'root' ).insertAdjacentHTML( 'beforeend', '<figure data-wc-issuer="receipt-qr"><div data-wc-issuer="receipt-code"></div></figure>' );
		const { issuer } = await started();
		issuer.go( 'receipt' );
		el( 'receipt-code' ).textContent = 'CODE';
		issuer.go( 'receipt' );
		expect( el( 'receipt-code' ).textContent ).toBe( 'CODE' );
		issuer.go( 'type' );
		expect( el( 'receipt-code' ).textContent ).toBe( '' );
	} );

	it( 'clears every error line on each step', async () => {
		const keys = [ 'name', 'flow', 'day', 'slot', 'email', 'document', 'consent', 'photo', 'entry' ];
		keys.filter( ( key ) => ! el( key + '-error' ) ).forEach( ( key ) => el( 'root' ).insertAdjacentHTML( 'beforeend', `<p data-wc-issuer="${ key }-error"></p>` ) );
		const { issuer } = await started();
		keys.forEach( ( key ) => {
			el( key + '-error' ).textContent = 'old';
		} );
		issuer.go( 'type' );
		expect( keys.map( ( key ) => el( key + '-error' ).textContent ) ).toEqual( keys.map( () => '' ) );
	} );

	it( 'names on the chip only what was chosen, and marks only a priority ticket', async () => {
		await started();
		click( '[data-wc-type="general"]' );
		expect( el( 'chip' ).textContent ).toBe( 'General' );
		expect( el( 'chip' ).classList.contains( 'is-priority' ) ).toBe( false );
		click( '[data-wc-service="3"]' );
		expect( el( 'chip' ).textContent ).toBe( 'General · Matrícula' );
		click( '[data-wc-issuer="back"]' );
		expect( screen() ).toBe( 'service' );
		expect( el( 'chip' ).textContent ).toBe( 'General' );
		click( '[data-wc-issuer="back"]' );
		expect( screen() ).toBe( 'type' );
		expect( el( 'chip' ).textContent ).toBe( '' );
		expect( el( 'chip' ).hidden ).toBe( true );
	} );

	it( 'names and paints the level chosen, not the first one', async () => {
		await started( Array.from( { length: 4 }, () => levels ) );
		el( 'tiers' ).querySelector( '[data-wc-tier="t2"]' ).click();
		expect( el( 'chip' ).textContent ).toBe( 'Priority service' );
		expect( el( 'chip' ).classList.contains( 'is-tier-gold' ) ).toBe( true );
		expect( el( 'chip' ).classList.contains( 'is-tier-red' ) ).toBe( false );
	} );

	it( 'draws the level cards alone in their box, with no text for a level without one', async () => {
		await started( [ levels ] );
		const box = el( 'tiers' );
		expect( Array.from( box.childNodes ).map( ( n ) => n.nodeType ) ).toEqual( [ 1, 1 ] );
		expect( box.querySelector( '[data-wc-tier="t2"] [data-wc-field="text"]' ).textContent ).toBe( '' );
	} );

	it( 'fills a step only when it opens', async () => {
		await started();
		expect( screen() ).toBe( 'type' );
		expect( el( 'services' ).children.length ).toBe( 0 );
		expect( el( 'closed-text' ).textContent ).toBe( '' );
		el( 'booking-code' ).value = 'kept';
		click( '[data-wc-type="general"]' );
		expect( el( 'booking-code' ).value ).toBe( 'kept' );
		expect( document.activeElement ).not.toBe( el( 'booking-code' ) );
	} );

	it( 'forgets the sector on a step outside the ticket', async () => {
		const SECTORS = {
			...OPEN,
			services: OPEN.services.map( ( service ) => ( { ...service, queue: 10 } ) ),
			sectors: [
				{ id: 10, name: 'Recursos Humanos', place: '', services: 2, open: true, opens: '' },
				{ id: 11, name: 'Posse', place: '', services: 0, open: true, opens: '' },
			],
		};
		const { issuer } = await started( Array.from( { length: 4 }, () => () => ( { status: 200, data: SECTORS } ) ) );
		expect( screen() ).toBe( 'sector' );
		click( '[data-wc-sector="10"]' );
		expect( screen() ).toBe( 'type' );
		expect( el( 'back' ).hidden ).toBe( false );
		issuer.go( 'closed' );
		issuer.go( 'type', false, true );
		expect( screen() ).toBe( 'type' );
		expect( el( 'back' ).hidden ).toBe( true, 'No sector is left to go back from.' );
	} );

	it.each( [
		[ 'an older device library', { api: 0, supports: () => true, scan: () => {} } ],
		[ 'a library without the scan', { api: 1, supports: () => true } ],
	] )( 'offers no camera with %s', async ( _, api ) => {
		window.SitePwa = api;
		try {
			const { issuer } = await started();
			issuer.go( 'booking' );
			expect( el( 'camera' ).hidden ).toBe( true );
		} finally {
			delete window.SitePwa;
		}
	} );

	it( 'starts with nothing chosen or typed', async () => {
		const { issuer } = await started();
		expect( issuer.state() ).toMatchObject( { kind: null, tier: null, service: null, name: '', booking: null, flow: 'ticket', plan: null, email: '', document: '', calendars: [], capture: null, photo: '' } );
	} );

	it( 'stays put when a card names a service the state no longer lists', async () => {
		const { issuer } = await started();
		click( '[data-wc-type="general"]' );
		el( 'services' ).insertAdjacentHTML( 'beforeend', '<button type="button" data-wc-service="99">Gone</button>' );
		click( '[data-wc-service="99"]' );
		expect( screen() ).toBe( 'service' );
		expect( issuer.state().service ).toBe( null );
	} );

	it( 'takes the service chosen, not the first one', async () => {
		const { issuer } = await started();
		click( '[data-wc-type="general"]' );
		click( '[data-wc-service="5"]' );
		expect( issuer.state().service ).toBe( OPEN.services[ 1 ] );
		expect( el( 'chip' ).textContent ).toBe( 'General · Declarações' );
	} );

	it.each( [ 'tiers', 'tier-template', 'chip', 'back' ] )( 'runs without the %s part', async ( key ) => {
		el( key ).remove();
		await started( [ levels ] );
		click( '[data-wc-type="priority"]' );
		expect( screen() ).toBe( 'service' );
	} );
} );

describe( 'what the state shows and keeps (#802)', () => {
	beforeEach( () => {
		vi.useFakeTimers();
		window.localStorage.clear();
		document.body.innerHTML = MARKUP;
	} );

	afterEach( () => {
		vi.useRealTimers();
		document.body.innerHTML = '';
	} );

	const state = ( data ) => () => ( { status: 200, data } );

	it( 'shows a service\'s wait line only when there is a wait to say', async () => {
		await started();
		click( '[data-wc-type="general"]' );
		const line = ( id ) => document.querySelector( `[data-wc-service="${ id }"] [data-wc-field="wait"]` );
		expect( line( 3 ).hidden ).toBe( false );
		expect( line( 5 ).hidden ).toBe( true );
	} );

	it( 'draws the sectors once, with the shortest wait whatever the order, and no place where none is given', async () => {
		const sectors = {
			...OPEN,
			services: [
				{ id: 3, name: 'A', queue: 10, waits: { general: { ahead: 1, minutes: 8 } } },
				{ id: 4, name: 'B', queue: 10, waits: { general: { ahead: 4, minutes: 15 } } },
			],
			sectors: [ { id: 10, name: 'RH', place: '', services: 2, open: true, opens: '' } ],
		};
		const { issuer } = await started( [ state( sectors ), state( sectors ) ] );
		expect( screen() ).toBe( 'sector' );
		const card = document.querySelector( '[data-wc-sector="10"]' );
		expect( card.querySelector( '[data-wc-field="note"]' ).textContent ).toBe( '2 services · wait about 8 min' );
		expect( card.querySelector( '[data-wc-field="place"]' ).textContent ).toBe( '' );
		await issuer.refresh();
		expect( el( 'sectors' ).childNodes ).toHaveLength( 1 );
	} );

	it( 'starts without the sector or closed parts the page left out', async () => {
		document.querySelector( '[data-wc-issuer="sector-template"]' ).remove();
		await started( [ state( { ...OPEN, sectors: [ { id: 10, name: 'RH', place: '', services: 2, open: true, opens: '' } ] } ) ] );
		expect( screen() ).toBe( 'sector' );
		expect( el( 'step' ).textContent ).toBe( 'Step 1 of 4' );

		document.body.innerHTML = MARKUP;
		el( 'closed-title' ).remove();
		await started( [ state( { ...OPEN, issuing: false } ) ] );
		expect( screen() ).toBe( 'closed' );
		expect( el( 'closed-text' ).textContent ).toBe( 'Not issuing now.' );
		expect( el( 'back' ).hidden ).toBe( true );
	} );

	it( 'opens nothing without a location, whatever else the state says', async () => {
		await started( [ state( { ...OPEN, location: null, access: { fields: {} }, purpose: 'access' } ) ] );
		expect( screen() ).toBe( 'closed' );
		expect( el( 'location' ).textContent ).toBe( '' );

		document.body.innerHTML = MARKUP;
		await started( [ state( { ...OPEN, location: null } ) ] );
		expect( screen() ).toBe( 'closed' );
	} );

	it( 'lists the services, says when there are none, and skips a list the page left out', async () => {
		await started( [ state( { ...OPEN, services: [] } ) ] );
		click( '[data-wc-type="general"]' );
		const empty = el( 'services' ).querySelector( 'p' );
		expect( empty.textContent ).toBe( 'No service now.' );
		expect( empty.className ).toBe( 'wc-muted' );

		document.body.innerHTML = MARKUP;
		document.querySelector( '[data-wc-issuer="service-template"]' ).remove();
		await started();
		click( '[data-wc-type="general"]' );
		expect( screen() ).toBe( 'service' );
		expect( el( 'step' ).textContent ).toBe( 'Step 2 of 3' );
	} );

	it( 'notes the estimates unless the issuer hides them', async () => {
		const { issuer } = await started( [ state( OPEN ), state( { ...OPEN, display: { estimate: true } } ) ] );
		expect( el( 'wait-note' ).hidden ).toBe( false );
		await issuer.refresh();
		expect( el( 'wait-note' ).hidden ).toBe( false );
	} );

	it( 'closes from the start or the bookings\' choice when the issuer closes', async () => {
		const closed = { ...OPEN, issuing: false };
		const both = { ...OPEN, bookings: true, mode: 'both' };
		const { issuer } = await started( [ state( OPEN ), state( closed ) ] );
		expect( screen() ).toBe( 'type' );
		await issuer.refresh();
		expect( screen() ).toBe( 'closed' );
		issuer.stop();

		document.body.innerHTML = MARKUP;
		const calendars = [ { calendar: 'ffc:7', service: 3, name: 'Visits', consent: '', approval: false } ];
		const run = await started( [ state( both ), state( calendars ), state( both ), state( calendars ), state( { ...closed, mode: 'tickets' } ) ] );
		run.issuer.go( 'schedule' );
		await run.issuer.refresh();
		expect( screen() ).toBe( 'schedule' );
		await run.issuer.refresh();
		expect( screen() ).toBe( 'closed' );
		run.issuer.stop();
	} );

	it( 'keeps a recalled state as it was, and ignores one that opens this very moment', async () => {
		const now = Date.now();
		const kept = JSON.stringify( { at: now - 1000, state: { ...OPEN, issuing: false } } );
		window.localStorage.setItem( CACHE_KEY, kept );
		const device = fakeDevice( [] );
		device.request.mockImplementationOnce( () => new Promise( () => {} ) );
		const issuer = createIssuer( { window, config: CONFIG, device, keyboard } );
		issuer.start();
		expect( screen() ).toBe( 'closed' );
		expect( window.localStorage.getItem( CACHE_KEY ) ).toBe( kept );
		issuer.stop();

		// Exactly CACHE_MAX_AGE old still holds.
		window.localStorage.setItem( CACHE_KEY, JSON.stringify( { at: now - CACHE_MAX_AGE, state: { ...OPEN, issuing: false } } ) );
		const aged = fakeDevice( [] );
		aged.request.mockImplementationOnce( () => new Promise( () => {} ) );
		const old = createIssuer( { window, config: CONFIG, device: aged, keyboard } );
		old.start();
		expect( screen() ).toBe( 'closed' );
		old.stop();

		window.localStorage.setItem( CACHE_KEY, JSON.stringify( { at: now, state: { ...OPEN, issuing: false, next_opening: 2000 } } ) );
		const late = fakeDevice( [] );
		late.request.mockImplementationOnce( () => new Promise( () => {} ) );
		late.now = () => 2000 * 1000;
		const again = createIssuer( { window, config: CONFIG, device: late, keyboard } );
		again.start();
		expect( screen() ).toBe( 'loading' );
		again.stop();
	} );

	it( 'keeps the last state when the site answers an error with a body', async () => {
		const { issuer } = await started( [ state( OPEN ), () => ( { status: 500, data: { message: 'Internal.' } } ) ] );
		await issuer.refresh();
		expect( screen() ).toBe( 'type' );
		expect( el( 'location' ).textContent ).toBe( 'Centro' );
	} );

	it( 'counts each error the site answered, apart from a refused token', async () => {
		const device = fakeDevice( [ state( OPEN ), () => ( { status: 503, data: null } ), () => ( { status: 503, data: null } ), () => ( { status: 401, data: null } ) ] );
		let reporter = null;
		device.report = ( fn ) => {
			reporter = fn;
		};
		const issuer = createIssuer( { window, config: CONFIG, device, keyboard } );
		await issuer.start();
		await issuer.refresh();
		await issuer.refresh();
		await issuer.refresh();
		expect( reporter().site_errors ).toBe( 2 );
		issuer.stop();
	} );

	it( 'stops asking once the device is unpaired', async () => {
		const { device, issuer } = await started();
		device.unpair();
		await issuer.refresh();
		const asked = device.calls.length;
		await vi.advanceTimersByTimeAsync( POLL_EVERY * 3 );
		expect( device.calls ).toHaveLength( asked );
	} );
} );

describe( 'the ticket, the keys and the start (#802)', () => {
	beforeEach( () => {
		vi.useFakeTimers();
		window.localStorage.clear();
		document.body.innerHTML = MARKUP;
	} );

	afterEach( () => {
		vi.useRealTimers();
		vi.restoreAllMocks();
		document.body.innerHTML = '';
	} );

	const TICKET = { code: 'A016', type: 'general', service: 'Matrícula', ahead: 2, minutes: 0 };

	function toName() {
		click( '[data-wc-type="general"]' );
		click( '[data-wc-service="3"]' );
		typeWord( 'ana' );
		press( 'space' );
		typeWord( 'souza' );
	}

	it( 'says nobody is busy while loading, offline or closed', async () => {
		const { device, issuer } = await started( [ () => ( { status: 500, data: null } ) ] );
		expect( screen() ).toBe( 'loading' );
		device.outdated = vi.fn( () => true );
		device.update = vi.fn( () => false );
		device.request.mockImplementationOnce( () => Promise.resolve( { ok: false, status: 500, data: null } ) );
		await issuer.refresh();
		expect( device.update ).toHaveBeenLastCalledWith( { waiting: [] } );
		issuer.go( 'offline' );
		device.request.mockImplementationOnce( () => Promise.resolve( { ok: false, status: 500, data: null } ) );
		await issuer.refresh();
		expect( device.update ).toHaveBeenLastCalledWith( { waiting: [] } );
		device.request.mockImplementationOnce( () => Promise.resolve( { ok: true, status: 200, data: { ...OPEN, issuing: false } } ) );
		await issuer.refresh();
		expect( screen() ).toBe( 'closed' );
		expect( device.update ).toHaveBeenLastCalledWith( { waiting: [] } );
		issuer.stop();
	} );

	it( 'arms only the dead key pressed, marks it pressed, and clears the error on a key', async () => {
		const { issuer } = await started();
		click( '[data-wc-type="general"]' );
		click( '[data-wc-service="3"]' );
		el( 'name-form' ).dispatchEvent( new window.Event( 'submit', { cancelable: true } ) );
		expect( el( 'name-error' ).textContent ).toBe( 'Full name, please.' );
		press( 'A' );
		expect( el( 'name-error' ).textContent ).toBe( '' );
		press( '~' );
		const keys = Array.from( document.querySelectorAll( '[data-wc-issuer="name-keys"] [data-wc-key]' ) );
		expect( keys.filter( ( key ) => key.classList.contains( 'is-armed' ) ).map( ( key ) => key.getAttribute( 'data-wc-key' ) ) ).toEqual( [ '~' ] );
		expect( document.querySelector( '[data-wc-issuer="name-keys"] [data-wc-key="A"]' ).hasAttribute( 'aria-pressed' ) ).toBe( false );
		press( '~' );
		expect( document.querySelector( '[data-wc-issuer="name-keys"] [data-wc-key="~"]' ).getAttribute( 'aria-pressed' ) ).toBe( 'false' );
		issuer.stop();
	} );

	it( 'types without a name field on the page', async () => {
		el( 'name' ).remove();
		const { issuer } = await started();
		click( '[data-wc-type="general"]' );
		click( '[data-wc-service="3"]' );
		typeWord( 'ana' );
		expect( issuer.state().name ).toBe( 'Ana' );
		issuer.stop();
	} );

	it( 'shows a general ticket plainly, leaves out what it does not carry, and tells the page', async () => {
		const { device, issuer } = await started( [ () => ( { status: 200, data: OPEN } ), () => ( { status: 201, data: TICKET } ) ] );
		const heard = [];
		document.addEventListener( 'waitcast:ticket-issued', ( event ) => heard.push( event.detail ) );
		toName();
		await expect( issuer.issue() ).resolves.toBe( true );
		expect( screen() ).toBe( 'issued' );
		expect( el( 'priority-badge' ).hidden ).toBe( true );
		expect( el( 'ahead' ).textContent ).toBe( '2 people ahead' );
		expect( el( 'sector' ).textContent ).toBe( '' );
		expect( el( 'place' ).textContent ).toBe( '' );
		expect( heard ).toEqual( [ TICKET ] );
		// The new state is asked at once, the person ahead now counted.
		expect( device.calls.map( ( call ) => call.path ) ).toEqual( [ 'issuer', 'issuer/tickets', 'issuer' ] );
		issuer.stop();
	} );

	it( 'shows no estimate without minutes, and names an unknown kind by its service', async () => {
		const tickets = [ { ...TICKET, minutes: null }, { ...TICKET, minutes: undefined }, { ...TICKET, type: 'other', ahead: null, minutes: 3 } ];
		const { device, issuer } = await started();
		for ( const ticket of tickets ) {
			issuer.go( 'type' );
			toName();
			device.request.mockImplementationOnce( () => Promise.resolve( { ok: true, status: 201, data: ticket } ) );
			await issuer.issue();
		}
		expect( el( 'ahead' ).textContent ).toBe( 'about 3 min' );
		expect( el( 'ticket-service' ).textContent ).toBe( ' · Matrícula' );
		issuer.stop();

		document.body.innerHTML = MARKUP;
		const again = await started();
		toName();
		again.device.request.mockImplementationOnce( () => Promise.resolve( { ok: true, status: 201, data: { ...TICKET, minutes: null } } ) );
		await again.issuer.issue();
		expect( el( 'ahead' ).textContent ).toBe( '2 people ahead' );
		again.issuer.stop();
	} );

	it( 'answers what the name step did', async () => {
		const { issuer } = await started( [ () => ( { status: 200, data: OPEN } ), () => ( { status: 503, data: null } ), () => new Error( 'offline' ) ] );
		toName();
		await expect( issuer.nameSubmit() ).resolves.toBe( false );
		await expect( issuer.issue() ).resolves.toBe( false );
		expect( el( 'name-error' ).textContent ).toBe( 'Could not issue.' );
		issuer.stop();
	} );

	it( 'keeps every submit on the page', async () => {
		const { issuer } = await started();
		for ( const key of [ 'name-form', 'booking-form' ] ) {
			const event = new window.Event( 'submit', { cancelable: true } );
			el( key ).dispatchEvent( event );
			expect( event.defaultPrevented ).toBe( true );
		}
		issuer.stop();
	} );

	it( 'gives the booking field its focus back while the booking screen shows', async () => {
		const { issuer } = await started();
		issuer.go( 'booking' );
		const code = el( 'booking-code' );
		code.focus();
		code.blur();
		expect( document.activeElement ).not.toBe( code );
		vi.advanceTimersByTime( 0 );
		expect( document.activeElement ).toBe( code );

		// Typed into, the field keeps the screen from timing out.
		vi.advanceTimersByTime( IDLE_STEPS - 1000 );
		code.dispatchEvent( new window.Event( 'input' ) );
		vi.advanceTimersByTime( 2000 );
		expect( screen() ).toBe( 'booking' );

		issuer.go( 'type' );
		code.focus();
		code.blur();
		vi.advanceTimersByTime( 0 );
		expect( document.activeElement ).not.toBe( code );
		issuer.stop();
	} );

	it( 'takes a name from a physical keyboard, cleaned and capped, and waits on it', async () => {
		const { issuer } = await started();
		click( '[data-wc-type="general"]' );
		click( '[data-wc-service="3"]' );
		const input = el( 'name' );
		input.value = 'ana souza1';
		input.dispatchEvent( new window.Event( 'input' ) );
		expect( issuer.state().name ).toBe( 'Ana Souza' );
		expect( input.value ).toBe( 'Ana Souza' );
		input.value = 'a'.repeat( 150 );
		input.dispatchEvent( new window.Event( 'input' ) );
		expect( Array.from( issuer.state().name ) ).toHaveLength( 100 );

		vi.advanceTimersByTime( IDLE_STEPS - 1000 );
		input.dispatchEvent( new window.Event( 'input' ) );
		vi.advanceTimersByTime( 2000 );
		expect( screen() ).toBe( 'name' );
		issuer.stop();
	} );

	it( 'binds once and keeps one set of timers over a second start', async () => {
		const device = fakeDevice( [] );
		const issuer = createIssuer( { window, config: CONFIG, device, keyboard } );
		await issuer.start();
		await issuer.start();
		click( '[data-wc-type="general"]' );
		click( '[data-wc-service="3"]' );
		press( 'A' );
		expect( issuer.state().name ).toBe( 'A' );
		const asked = device.calls.length;
		await vi.advanceTimersByTimeAsync( POLL_EVERY );
		expect( device.calls.length - asked ).toBe( 1 );
		issuer.stop();
		await vi.advanceTimersByTimeAsync( POLL_EVERY * 2 );
		expect( device.calls.length - asked ).toBe( 1 );
	} );

	it( 'starts without the paired card or the name keys on the page', async () => {
		document.querySelector( '[data-wc-part="paired"]' ).remove();
		el( 'name-keys' ).remove();
		const { issuer } = await started();
		expect( screen() ).toBe( 'type' );
		issuer.stop();
	} );

	it( 'leaves a person halfway alone when the first answer is late', async () => {
		const device = fakeDevice( [] );
		device.request.mockImplementationOnce( () => new Promise( () => {} ) );
		const issuer = createIssuer( { window, config: CONFIG, device, keyboard } );
		issuer.start();
		issuer.go( 'name' );
		vi.advanceTimersByTime( OFFLINE_AFTER );
		expect( screen() ).toBe( 'name' );
		issuer.stop();
	} );
} );

describe( 'the issuer page on its own (#802)', () => {
	const FILE = resolve( 'assets/js/issuer.js' );
	const { JSDOM } = require( 'jsdom' );
	let dom;

	afterEach( () => {
		dom.window.close();
	} );

	// Run the script as the page does, in a page of its own: no module,
	// the window as its root.
	function load( device ) {
		dom = new JSDOM( MARKUP, { url: 'https://example.org/', runScripts: 'outside-only' } );
		const shared = { lastHour, signal: require( '../../assets/js/signal.js' ), format: require( '../../assets/js/format.js' ).format, document: require( '../../assets/js/document.js' ), color: require( '../../assets/js/color.js' ) };
		dom.window.WaitCast = device ? { ...shared, device, keyboard } : shared;
		vm.runInContext( readFileSync( FILE, 'utf8' ), dom.getInternalVMContext(), { filename: FILE } );
		return dom.window.document;
	}

	const paired = ( doc, detail ) => doc.dispatchEvent( new dom.window.CustomEvent( 'waitcast:device', { detail } ) );

	it( 'starts the issuer for a paired issuer, at once and again when it pairs', async () => {
		const device = fakeDevice( [] );
		const doc = load( device );
		await vi.waitFor( () => expect( device.calls ).toHaveLength( 1 ) );
		expect( device.calls[ 0 ].path ).toBe( 'issuer' );
		expect( doc.querySelector( '[data-wc-issuer="root"]' ).hidden ).toBe( false );
		paired( doc, { id: 7, kind: 'issuer' } );
		await vi.waitFor( () => expect( device.calls ).toHaveLength( 2 ) );
	} );

	it( 'waits for an issuer to pair', async () => {
		const device = fakeDevice( [] );
		device.unpair();
		const doc = load( device );
		paired( doc, { id: 8, kind: 'panel' } );
		paired( doc, null );
		expect( doc.querySelector( '[data-wc-issuer="root"]' ).hidden ).toBe( true );
		paired( doc, { id: 7, kind: 'issuer' } );
		expect( doc.querySelector( '[data-wc-issuer="root"]' ).hidden ).toBe( false );
	} );

	it( 'reads the page\'s own settings', async () => {
		const device = fakeDevice( [] );
		dom = new JSDOM( MARKUP, { url: 'https://example.org/', runScripts: 'outside-only' } );
		dom.window.waitcastIssuer = CONFIG;
		dom.window.WaitCast = { lastHour, signal: require( '../../assets/js/signal.js' ), format: require( '../../assets/js/format.js' ).format, document: require( '../../assets/js/document.js' ), color: require( '../../assets/js/color.js' ), device, keyboard };
		vm.runInContext( readFileSync( FILE, 'utf8' ), dom.getInternalVMContext(), { filename: FILE } );
		const doc = dom.window.document;
		await vi.waitFor( () => expect( doc.querySelector( '[data-wc-screen="type"]' ).hidden ).toBe( false ) );
		expect( doc.querySelector( '[data-wc-issuer="step"]' ).textContent ).toBe( 'Step 1 of 3' );
	} );

	it( 'starts nothing without the device library', () => {
		const doc = load( null );
		paired( doc, { id: 7, kind: 'issuer' } );
		expect( doc.querySelector( '[data-wc-issuer="root"]' ).hidden ).toBe( true );
	} );
} );
