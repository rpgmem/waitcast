import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest';
import { createRequire } from 'node:module';
import { readFileSync } from 'node:fs';
import { runInThisContext } from 'node:vm';
import { resolve } from 'node:path';

const require = createRequire( import.meta.url );
const { createFollow, tokenOf, POLL_EVERY, OFFLINE_AFTER } = require( '../../assets/js/follow.js' );
const Signals = require( '../../assets/js/signal.js' );
const Fit = require( '../../assets/js/fit.js' );
const { HEADER: SIGNAL_HEADER, HEARTBEAT_HEADER, TIMEOUT: SIGNAL_TIMEOUT } = Signals;

// The shape of templates/follow.php: the parts and strings the script reads.
const MARKUP = `
<main data-wc-follow="root">
	<p data-wc-follow="boot">Loading</p>
	<section data-wc-follow="gone" hidden>Gone</section>
	<p data-wc-follow="offline" hidden>Offline</p>
	<p data-wc-follow="unreachable" hidden>Unreachable</p>
	<section data-wc-follow="ticket" hidden>
		<div data-wc-follow="head">
			<p data-wc-follow="location"></p>
			<span data-wc-follow="level" hidden></span>
			<p data-wc-follow="code"></p>
			<p data-wc-follow="sector" hidden></p>
			<p data-wc-follow="place-line" hidden><svg></svg><span data-wc-follow="place"></span></p>
			<p data-wc-follow="service" data-general="General service" data-priority="Priority"></p>
		</div>
		<p data-wc-follow="stale" hidden>Information may be out of date.</p>
		<div data-wc-state="waiting" hidden>
			<p data-wc-follow="ahead" data-none="Your ticket is next" data-one="1 person ahead of you" data-many="%d people ahead of you"></p>
			<p data-wc-follow="estimate" data-about="Estimated wait: about %d min" data-none="There is no estimate yet."></p>
			<p data-wc-follow="keep"><span data-wc-follow="estimate-note">Service may vary.</span> Keep this page open.</p>
			<p data-wc-follow="returned" hidden>Your ticket went back to the queue.</p>
			<p data-wc-follow="reclassified" data-general="Your ticket was moved to general service and keeps its place from when it was issued." data-level="Your ticket was moved to the level %s and keeps its place from when it was issued." hidden></p>
			<div data-wc-follow="forwarded" hidden>
				<p data-wc-follow="forwarded-from" data-from="from %s"></p>
				<p data-wc-follow="forwarded-to" data-to="to %s"></p>
				<p data-wc-follow="forwarded-place-line" hidden><svg></svg><span data-wc-follow="forwarded-place"></span></p>
			</div>
			<div data-wc-follow="carried" hidden>
				<p data-wc-follow="carried-day" data-tomorrow="Service tomorrow" data-on="Service on %s" hidden></p>
				<p data-wc-follow="carried-note" data-closed="Today's service ended before your turn." data-forwarded="Your ticket was forwarded after today's service hours." data-tomorrow="It moved to tomorrow: called from %s." data-on="It moved to %1$s: called from %2$s." data-moved="Your ticket was carried over from an earlier day."></p>
				<p data-wc-follow="carried-pause" data-tomorrow="Resumes tomorrow at %s." data-on="Resumes on %1$s at %2$s." hidden></p>
			</div>
			<div data-wc-follow="alert" hidden>
				<p data-wc-follow="alert-note" data-ahead="Notify at %d ahead"></p>
				<button type="button" data-wc-follow="alert-on">Notify me</button>
				<p data-wc-follow="alert-set" hidden>On <button type="button" data-wc-follow="alert-off">Turn off</button></p>
				<p data-wc-follow="alert-error" hidden data-denied="Blocked" data-failed="Could not"></p>
			</div>
		</div>
		<div data-wc-state="called" hidden><p data-wc-follow="counter" data-at="Go to %s" data-none="Go to the service desk"></p></div>
		<div data-wc-state="done" hidden>Done
			<form data-wc-follow="survey" hidden>
				<input type="radio" name="score" value="1"><input type="radio" name="score" value="5">
				<textarea name="comment"></textarea>
				<p data-wc-follow="survey-error" hidden data-failed="Could not send"></p>
				<button type="submit">Send</button>
			</form>
			<p data-wc-follow="survey-sent" hidden>Thanks</p>
		</div>
		<div data-wc-state="closed" hidden>Closed</div>
	</section>
	<section data-wc-follow="calling" hidden><ul data-wc-follow="calls"></ul></section>
	<template data-wc-follow="priority-icon"><svg class="wc-icon-priority"></svg></template>
	<template data-wc-follow="call"><li><span data-wc-call="code"></span><span data-wc-call="counter"></span><span data-wc-call="queue"></span></li></template>
</main>`;

const TOKEN = 'abcdefghijABCDEFGHIJ0123456789_-abcdefghijk';

function state( extra ) {
	return Object.assign( {
		code: 'A023',
		service: 'Matrícula',
		type: 'general',
		status: 'waiting',
		ahead: 3,
		minutes: 12,
		counter: '',
		key: '',
		location: 'Centro',
		calling: [],
	}, extra || {} );
}

function reply( status, body, etag, extra ) {
	const headers = Object.assign( { ETag: etag || '' }, extra || {} );
	return {
		status,
		ok: status >= 200 && status < 300,
		headers: { get: ( name ) => ( name in headers ? headers[ name ] : null ) },
		json: () => Promise.resolve( body ),
	};
}

function part( name ) {
	return document.querySelector( '[data-wc-follow="' + name + '"]' );
}

function visibleState() {
	return [ ...document.querySelectorAll( '[data-wc-state]' ) ].filter( ( node ) => ! node.hidden ).map( ( node ) => node.dataset.wcState );
}

describe( 'follow page', () => {
	let win;
	let answers;

	function setup( extra ) {
		answers = [];
		win = Object.assign( {
			location: { hash: '#' + TOKEN },
			navigator: { vibrate: vi.fn( () => true ) },
			fetch: vi.fn( () => {
				const next = answers.shift();
				return next instanceof Error ? Promise.reject( next ) : Promise.resolve( next );
			} ),
		}, extra || {} );
		return createFollow( { document, window: win, config: { rest: 'https://example.org/wp-json/waitcast/v1/follow', header: 'X-WaitCast-Ticket', rating: 'https://example.org/wp-json/waitcast/v1/follow/rating' } } );
	}

	beforeEach( () => {
		vi.useFakeTimers();
		document.body.innerHTML = MARKUP;
		document.title = 'Your ticket';
		Object.defineProperty( document, 'visibilityState', { configurable: true, get: () => 'visible' } );
	} );

	afterEach( () => {
		vi.useRealTimers();
	} );

	it( 'reads the token from the fragment only when it has a token\'s shape', () => {
		expect( tokenOf( '#' + TOKEN ) ).toBe( TOKEN );
		expect( tokenOf( TOKEN ) ).toBe( TOKEN );
		expect( tokenOf( '#short' ) ).toBe( '' );
		expect( tokenOf( '#%E0%A4%A' ) ).toBe( '' );
		expect( tokenOf( '' ) ).toBe( '' );
		expect( tokenOf( undefined ) ).toBe( '' );
	} );

	it( 'sends the token in its header, never in the address, and draws a waiting ticket', async () => {
		const follow = setup();
		answers.push( reply( 200, state(), '"v1"' ) );
		await follow.start();

		const [ url, init ] = win.fetch.mock.calls[ 0 ];
		expect( url ).toBe( 'https://example.org/wp-json/waitcast/v1/follow' );
		expect( url ).not.toContain( TOKEN );
		expect( init.headers[ 'X-WaitCast-Ticket' ] ).toBe( TOKEN );
		expect( init.headers[ 'If-None-Match' ] ).toBeUndefined();
		expect( init.credentials ).toBe( 'omit' );

		expect( part( 'boot' ).hidden ).toBe( true );
		expect( part( 'ticket' ).hidden ).toBe( false );
		expect( part( 'code' ).textContent ).toBe( 'A023' );
		expect( part( 'service' ).textContent ).toBe( 'General service · Matrícula' );
		expect( part( 'location' ).textContent ).toBe( 'Centro' );
		expect( visibleState() ).toEqual( [ 'waiting' ] );
		expect( part( 'ahead' ).textContent ).toBe( '3 people ahead of you' );
		expect( part( 'estimate' ).textContent ).toBe( 'Estimated wait: about 12 min' );
		expect( part( 'calling' ).hidden ).toBe( true );
		expect( document.title ).toBe( 'A023 · Your ticket' );
		expect( win.navigator.vibrate ).not.toHaveBeenCalled();
	} );

	it( 'words the place in line and the estimate for each case', () => {
		const follow = setup();
		follow.draw( state( { ahead: 0, minutes: 0 } ) );
		expect( part( 'ahead' ).textContent ).toBe( 'Your ticket is next' );
		expect( part( 'estimate' ).hidden ).toBe( true );

		follow.draw( state( { ahead: 1, minutes: null } ) );
		expect( part( 'ahead' ).textContent ).toBe( '1 person ahead of you' );
		expect( part( 'estimate' ).hidden ).toBe( false );
		expect( part( 'estimate' ).textContent ).toBe( 'There is no estimate yet.' );
		expect( document.title ).toBe( 'A023 · Your ticket' );
	} );

	it( 'says a ticket marked absent went back to the queue (#346)', () => {
		const follow = setup();
		follow.draw( state() );
		expect( part( 'returned' ).hidden ).toBe( true );
		follow.draw( state( { returned: true, ahead: 2 } ) );
		expect( part( 'returned' ).hidden ).toBe( false );
		expect( part( 'ahead' ).textContent ).toBe( '2 people ahead of you' );
		follow.draw( state( { status: 'called', returned: false } ) );
		expect( part( 'returned' ).hidden ).toBe( true );
	} );

	it( 'says a reclassified ticket keeps its place, by the kind it moved to (#514)', () => {
		const follow = setup();
		follow.draw( state() );
		expect( part( 'reclassified' ).hidden ).toBe( true );
		follow.draw( state( { reclassified: 'general' } ) );
		expect( part( 'reclassified' ).hidden ).toBe( false );
		expect( part( 'reclassified' ).textContent ).toBe( 'Your ticket was moved to general service and keeps its place from when it was issued.' );
		follow.draw( state( { reclassified: 'Priority 80+' } ) );
		expect( part( 'reclassified' ).textContent ).toBe( 'Your ticket was moved to the level Priority 80+ and keeps its place from when it was issued.' );
		follow.draw( state( { reclassified: '' } ) );
		expect( part( 'reclassified' ).hidden ).toBe( true );
		expect( part( 'reclassified' ).textContent ).toBe( '' );
	} );

	it( 'says a carried ticket moves to the next service day, with its date and no estimate until it begins (#349)', () => {
		const follow = setup();
		follow.draw( state() );
		expect( part( 'carried' ).hidden ).toBe( true );

		// Tomorrow, after its sector closed (#591).
		follow.draw( state( { carried: true, day: '12/14/2026', tomorrow: true, reason: 'closed', opens: '08:00', resume: 1, ahead: 4, minutes: null } ) );
		expect( part( 'carried' ).hidden ).toBe( false );
		expect( part( 'carried-day' ).hidden ).toBe( false );
		expect( part( 'carried-day' ).textContent ).toBe( 'Service tomorrow' );
		expect( part( 'carried-note' ).textContent ).toBe( 'Today\'s service ended before your turn. It moved to tomorrow: called from 08:00.' );
		expect( part( 'carried-pause' ).textContent ).toBe( 'Resumes tomorrow at 08:00.' );
		expect( part( 'carried-pause' ).hidden ).toBe( false );
		expect( part( 'ahead' ).textContent ).toBe( '4 people ahead of you' );
		expect( part( 'ahead' ).hidden ).toBe( false );
		expect( part( 'estimate' ).hidden ).toBe( true );
		expect( part( 'estimate-note' ).hidden ).toBe( true );
		expect( part( 'keep' ).hidden ).toBe( true );

		// A later day, forwarded after its new queue closed.
		follow.draw( state( { carried: true, day: '12/22/2026', tomorrow: false, reason: 'forwarded', opens: '09:30', resume: 1, ahead: 0 } ) );
		expect( part( 'carried-day' ).textContent ).toBe( 'Service on 12/22/2026' );
		expect( part( 'carried-note' ).textContent ).toBe( 'Your ticket was forwarded after today\'s service hours. It moved to 12/22/2026: called from 09:30.' );
		expect( part( 'carried-pause' ).textContent ).toBe( 'Resumes on 12/22/2026 at 09:30.' );

		// No moment to resume at: no promise to resume.
		follow.draw( state( { carried: true, day: '12/22/2026', reason: 'closed', opens: '', resume: 0 } ) );
		expect( part( 'carried-pause' ).hidden ).toBe( true );
		expect( part( 'carried-pause' ).textContent ).toBe( '' );

		// Its day began: the estimate comes back, and the note says where it came from.
		follow.draw( state( { carried: true, day: '', ahead: 4, minutes: 20 } ) );
		expect( part( 'carried' ).hidden ).toBe( false );
		expect( part( 'carried-note' ).textContent ).toBe( 'Your ticket was carried over from an earlier day.' );
		expect( part( 'carried-day' ).hidden ).toBe( true );
		expect( part( 'carried-day' ).textContent ).toBe( '' );
		expect( part( 'carried-pause' ).hidden ).toBe( true );
		expect( part( 'estimate' ).hidden ).toBe( false );
		expect( part( 'estimate' ).textContent ).toBe( 'Estimated wait: about 20 min' );
		expect( part( 'keep' ).hidden ).toBe( false );

		// Once called it is just a call.
		follow.draw( state( { status: 'called', carried: true, day: '' } ) );
		expect( part( 'carried' ).hidden ).toBe( true );
	} );

	it( 'names the sector and where it is, and where a forwarded ticket went (#591)', () => {
		const follow = setup();
		follow.draw( state() );
		expect( part( 'sector' ).hidden ).toBe( true, 'One queue: no sector.' );
		expect( part( 'place-line' ).hidden ).toBe( true );
		expect( part( 'forwarded' ).hidden ).toBe( true );

		follow.draw( state( { code: 'RH 012', sector: 'Human resources', place: '2nd floor' } ) );
		expect( part( 'sector' ).textContent ).toBe( 'Human resources' );
		expect( part( 'sector' ).hidden ).toBe( false );
		expect( part( 'place' ).textContent ).toBe( '2nd floor' );
		expect( part( 'place-line' ).hidden ).toBe( false );
		expect( part( 'forwarded' ).hidden ).toBe( true );

		follow.draw( state( { code: 'RH 012', sector: 'Human resources', place: '' } ) );
		expect( part( 'place-line' ).hidden ).toBe( true, 'No place, no pin.' );

		// Forwarded: the place leaves the head for the box below.
		follow.draw( state( { code: 'RH 012', sector: 'Finance', place: 'Annex', from: 'Human resources', ahead: 0 } ) );
		expect( part( 'sector' ).textContent ).toBe( 'Finance' );
		expect( part( 'place-line' ).hidden ).toBe( true );
		expect( part( 'forwarded' ).hidden ).toBe( false );
		expect( part( 'forwarded-from' ).textContent ).toBe( 'from Human resources' );
		expect( part( 'forwarded-to' ).textContent ).toBe( 'to Finance' );
		expect( part( 'forwarded-place' ).textContent ).toBe( 'Annex' );
		expect( part( 'forwarded-place-line' ).hidden ).toBe( false );
		expect( part( 'ahead' ).textContent ).toBe( 'Your ticket is next' );

		follow.draw( state( { sector: 'Finance', place: '', from: 'Human resources' } ) );
		expect( part( 'forwarded-place-line' ).hidden ).toBe( true );

		// Carried to its day, the place stays in the head and the box goes.
		follow.draw( state( { sector: 'Finance', place: 'Annex', from: 'Human resources', carried: true, day: '12/14/2026', reason: 'forwarded', tomorrow: true, opens: '08:00', resume: 1 } ) );
		expect( part( 'forwarded' ).hidden ).toBe( true );
		expect( part( 'place-line' ).hidden ).toBe( false );

		// Called, the box goes too.
		follow.draw( state( { status: 'called', sector: 'Finance', place: 'Annex', from: 'Human resources' } ) );
		expect( part( 'forwarded' ).hidden ).toBe( true );
		expect( part( 'forwarded-from' ).textContent ).toBe( '' );
	} );

	it( 'stops asking while a carried ticket waits for its queue to open, and asks again then (#591)', async () => {
		const listeners = {};
		const follow = setup( { addEventListener: ( name, fn ) => {
			listeners[ name ] = fn;
		} } );
		const opens = Math.floor( Date.now() / 1000 ) + 3 * 3600;
		answers.push( reply( 200, state( { carried: true, day: '12/14/2026', tomorrow: true, reason: 'closed', opens: '08:00', resume: opens, resume_in: 3 * 3600 } ), '"v1"' ) );
		await follow.start();
		expect( win.fetch ).toHaveBeenCalledTimes( 1 );

		// Hours pass with no ask, an hour at a time.
		await vi.advanceTimersByTimeAsync( 3 * 3600 * 1000 - 1000 );
		expect( win.fetch ).toHaveBeenCalledTimes( 1 );

		// Coming back into sight before the opening asks nothing either.
		document.dispatchEvent( new window.Event( 'visibilitychange' ) );
		await vi.advanceTimersByTimeAsync( 0 );
		expect( win.fetch ).toHaveBeenCalledTimes( 1 );
		// Nor does the connection coming back.
		listeners.online();
		await vi.advanceTimersByTimeAsync( 0 );
		expect( win.fetch ).toHaveBeenCalledTimes( 1 );

		// At the opening it asks again, and keeps asking as usual.
		answers.push( reply( 200, state(), '"v2"' ), reply( 304, null, '"v2"' ) );
		await vi.advanceTimersByTimeAsync( 1000 );
		expect( win.fetch ).toHaveBeenCalledTimes( 2 );
		await vi.advanceTimersByTimeAsync( POLL_EVERY );
		expect( win.fetch ).toHaveBeenCalledTimes( 3 );
	} );

	it( 'counts the wait for the opening on the phone\'s own clock, whatever the site\'s instant reads on it (#707)', async () => {
		const follow = setup();
		// The phone runs two hours ahead of the site: by its clock the
		// site's opening has passed, yet it is three hours away.
		const opens = Math.floor( Date.now() / 1000 ) - 2 * 3600 + 3 * 3600;
		answers.push( reply( 200, state( { carried: true, day: '12/14/2026', tomorrow: true, reason: 'closed', opens: '08:00', resume: opens - 2 * 3600, resume_in: 3 * 3600 } ), '"v1"' ) );
		await follow.start();
		await vi.advanceTimersByTimeAsync( 3 * 3600 * 1000 - 1000 );
		expect( win.fetch ).toHaveBeenCalledTimes( 1 );
		answers.push( reply( 304, null, '"v1"' ) );
		await vi.advanceTimersByTimeAsync( 1000 );
		expect( win.fetch ).toHaveBeenCalledTimes( 2 );
	} );

	it( 'asks at once when it comes back into sight or online after the opening (#591)', async () => {
		const follow = setup();
		const opens = Math.floor( Date.now() / 1000 ) + 60;
		answers.push( reply( 200, state( { carried: true, day: '12/14/2026', tomorrow: true, reason: 'closed', opens: '08:00', resume: opens, resume_in: 60 } ), '"v1"' ) );
		await follow.start();
		// The phone slept past the opening: no timer fired.
		vi.setSystemTime( Date.now() + 120 * 1000 );
		answers.push( reply( 304, null, '"v1"' ) );
		document.dispatchEvent( new window.Event( 'visibilitychange' ) );
		await vi.advanceTimersByTimeAsync( 0 );
		expect( win.fetch ).toHaveBeenCalledTimes( 2 );
		expect( follow.wake ).toBeTypeOf( 'function' );
	} );

	it( 'hides what the issuer turned off, and shows both for an answer without the switches (#332)', () => {
		const follow = setup();
		follow.draw( state( { ahead: null, minutes: null, display: { ahead: false, estimate: false } } ) );
		expect( part( 'ahead' ).hidden ).toBe( true );
		expect( part( 'estimate' ).hidden ).toBe( true );
		expect( part( 'estimate-note' ).hidden ).toBe( true );

		follow.draw( state( { ahead: null, minutes: 5, display: { ahead: false, estimate: true } } ) );
		expect( part( 'ahead' ).hidden ).toBe( true );
		expect( part( 'estimate' ).hidden ).toBe( false );
		expect( part( 'estimate' ).textContent ).toBe( 'Estimated wait: about 5 min' );
		expect( part( 'estimate-note' ).hidden ).toBe( false );

		follow.draw( state() );
		expect( part( 'ahead' ).hidden ).toBe( false );
		expect( part( 'estimate' ).hidden ).toBe( false );
	} );

	it( 'asks again with the ETag every POLL_EVERY, and a 304 changes nothing', async () => {
		const follow = setup();
		answers.push( reply( 200, state(), '"v1"' ), reply( 304, null, '"v1"' ) );
		await follow.start();
		expect( win.fetch ).toHaveBeenCalledTimes( 1 );

		await vi.advanceTimersByTimeAsync( POLL_EVERY );
		expect( win.fetch ).toHaveBeenCalledTimes( 2 );
		expect( win.fetch.mock.calls[ 1 ][ 1 ].headers[ 'If-None-Match' ] ).toBe( '"v1"' );
		expect( part( 'code' ).textContent ).toBe( 'A023' );
	} );

	it( 'shows the call with its desk, vibrates once per call, and lists what is being called', async () => {
		const follow = setup();
		const called = state( {
			status: 'called',
			ahead: null,
			minutes: null,
			counter: 'Guichê 2',
			key: '7-100',
			calling: [ { queue: 'Geral', code: 'A023', counter: 'Guichê 2' }, { queue: 'Documentos', code: 'D004', counter: 'Guichê 5' } ],
		} );
		answers.push( reply( 200, called, '"v1"' ), reply( 200, called, '"v2"' ), reply( 200, Object.assign( {}, called, { key: '7-160' } ), '"v3"' ) );
		await follow.start();

		expect( visibleState() ).toEqual( [ 'called' ] );
		expect( part( 'counter' ).textContent ).toBe( 'Go to Guichê 2' );
		expect( part( 'root' ).classList.contains( 'is-called' ) ).toBe( true );
		expect( win.navigator.vibrate ).toHaveBeenCalledTimes( 1 );
		expect( part( 'calling' ).hidden ).toBe( false );
		const rows = [ ...part( 'calls' ).querySelectorAll( 'li' ) ];
		expect( rows.map( ( row ) => row.textContent ) ).toEqual( [ 'A023Guichê 2Geral', 'D004Guichê 5Documentos' ] );

		await vi.advanceTimersByTimeAsync( POLL_EVERY );
		expect( win.navigator.vibrate ).toHaveBeenCalledTimes( 1 );
		expect( part( 'calls' ).querySelectorAll( 'li' ) ).toHaveLength( 2 );

		await vi.advanceTimersByTimeAsync( POLL_EVERY );
		expect( win.navigator.vibrate ).toHaveBeenCalledTimes( 2 );
	} );

	it( 'vibrates through Site PWA when the page has its device library', () => {
		const sitePwa = { vibrate: vi.fn() };
		const follow = setup( { SitePwa: sitePwa } );
		follow.draw( state( { status: 'called', counter: '', key: '1-1' } ) );
		expect( sitePwa.vibrate ).toHaveBeenCalledTimes( 1 );
		expect( win.navigator.vibrate ).not.toHaveBeenCalled();
		expect( part( 'counter' ).textContent ).toBe( 'Go to the service desk' );
	} );

	it( 'survives a browser that refuses to vibrate, or has no vibration', () => {
		let follow = setup( { navigator: { vibrate: () => {
			throw new Error( 'refused' );
		} } } );
		expect( () => follow.draw( state( { status: 'called', key: '1-1' } ) ) ).not.toThrow();
		follow = setup( { navigator: {} } );
		expect( () => follow.draw( state( { status: 'called', key: '1-2' } ) ) ).not.toThrow();
	} );

	it( 'shows a finished and a closed ticket', () => {
		const follow = setup();
		follow.draw( state( { status: 'done' } ) );
		expect( visibleState() ).toEqual( [ 'done' ] );
		expect( part( 'root' ).classList.contains( 'is-called' ) ).toBe( false );
		follow.draw( state( { status: 'closed' } ) );
		expect( visibleState() ).toEqual( [ 'closed' ] );
	} );

	it( 'stops on a 404 and says the ticket is gone', async () => {
		const follow = setup();
		answers.push( reply( 404, { code: 'waitcast_ticket_gone' } ) );
		await follow.start();
		expect( part( 'gone' ).hidden ).toBe( false );
		expect( part( 'ticket' ).hidden ).toBe( true );
		expect( part( 'boot' ).hidden ).toBe( true );

		await vi.advanceTimersByTimeAsync( POLL_EVERY * 3 );
		expect( win.fetch ).toHaveBeenCalledTimes( 1 );
		await follow.poll();
		expect( win.fetch ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'says it is gone without asking when the address has no token', async () => {
		const follow = setup( { location: { hash: '' } } );
		await follow.start();
		expect( win.fetch ).not.toHaveBeenCalled();
		expect( part( 'gone' ).hidden ).toBe( false );
	} );

	it( 'says the site is unreachable after OFFLINE_AFTER failures, keeps the ticket dimmed, and recovers', async () => {
		const follow = setup();
		answers.push( reply( 200, state(), '"v1"' ) );
		for ( let i = 0; i < OFFLINE_AFTER - 1; i++ ) {
			answers.push( new Error( 'offline' ) );
		}
		answers.push( reply( 503, null ), reply( 304, null ) );
		await follow.start();

		await vi.advanceTimersByTimeAsync( POLL_EVERY * ( OFFLINE_AFTER - 1 ) );
		expect( part( 'unreachable' ).hidden ).toBe( true );
		expect( part( 'stale' ).hidden ).toBe( true );
		await vi.advanceTimersByTimeAsync( POLL_EVERY );
		expect( part( 'unreachable' ).hidden ).toBe( false );
		expect( part( 'offline' ).hidden ).toBe( true );
		expect( part( 'stale' ).hidden ).toBe( false );
		expect( part( 'root' ).classList.contains( 'is-stale' ) ).toBe( true );
		expect( part( 'code' ).textContent ).toBe( 'A023' );

		await vi.advanceTimersByTimeAsync( POLL_EVERY );
		expect( part( 'unreachable' ).hidden ).toBe( true );
		expect( part( 'stale' ).hidden ).toBe( true );
		expect( part( 'root' ).classList.contains( 'is-stale' ) ).toBe( false );
	} );

	it( 'says at once that the device is offline, and asks at once when it is back', async () => {
		const listeners = {};
		const navigator = { onLine: true, vibrate: vi.fn() };
		const follow = setup( { navigator, addEventListener: ( name, fn ) => {
			listeners[ name ] = fn;
		} } );
		answers.push( reply( 200, state(), '"v1"' ) );
		await follow.start();

		navigator.onLine = false;
		listeners.offline();
		expect( part( 'offline' ).hidden ).toBe( false );
		expect( part( 'unreachable' ).hidden ).toBe( true );
		expect( part( 'stale' ).hidden ).toBe( false );

		navigator.onLine = true;
		answers.push( reply( 304, null ) );
		listeners.online();
		expect( part( 'offline' ).hidden ).toBe( true );
		expect( part( 'stale' ).hidden ).toBe( true );
		await vi.advanceTimersByTimeAsync( 0 );
		expect( win.fetch ).toHaveBeenCalledTimes( 2 );
	} );

	it( 'reads the signal between asks, and asks only when it moved or its heartbeat is due (#518)', async () => {
		const signal = { [ SIGNAL_HEADER ]: 'https://example.org/signal/x.txt', [ HEARTBEAT_HEADER ]: '300' };
		const follow = setup();
		const text = ( value ) => ( { ok: true, status: 200, text: () => Promise.resolve( value ) } );
		answers.push(
			reply( 200, state(), '"v1"', signal ),
			text( '100' ), reply( 304, null, '', signal ),
			text( '100' ),
			text( '100' ),
			text( '200' ), reply( 200, state( { ahead: 1 } ), '"v2"', signal ),
			text( 'nonsense' ), reply( 304, null, '', signal )
		);
		await follow.start();
		const urls = () => win.fetch.mock.calls.map( ( call ) => call[ 0 ] );

		await vi.advanceTimersByTimeAsync( POLL_EVERY );
		expect( urls()[ 1 ] ).toMatch( /^https:\/\/example\.org\/signal\/x\.txt\?v=\d+$/ );
		expect( win.fetch.mock.calls[ 1 ][ 1 ].credentials ).toBe( 'omit' );
		expect( urls()[ 2 ] ).toBe( 'https://example.org/wp-json/waitcast/v1/follow' );

		await vi.advanceTimersByTimeAsync( POLL_EVERY * 2 );
		expect( win.fetch ).toHaveBeenCalledTimes( 5 );

		await vi.advanceTimersByTimeAsync( POLL_EVERY );
		expect( win.fetch ).toHaveBeenCalledTimes( 7 );
		expect( part( 'ahead' ).textContent ).toBe( '1 person ahead of you' );

		await vi.advanceTimersByTimeAsync( POLL_EVERY );
		expect( urls()[ 8 ] ).toBe( 'https://example.org/wp-json/waitcast/v1/follow' );
	} );

	it( 'asks the route at the heartbeat even when the signal stands still', async () => {
		const signal = { [ SIGNAL_HEADER ]: 'https://example.org/signal/x.txt', [ HEARTBEAT_HEADER ]: '10' };
		const follow = setup();
		win.fetch = vi.fn( ( url ) => Promise.resolve( url.includes( 'signal' ) ? { ok: true, status: 200, text: () => Promise.resolve( '100' ) } : reply( 304, null, '', signal ) ) );
		answers.push( reply( 200, state(), '"v1"', signal ) );
		win.fetch.mockImplementationOnce( () => Promise.resolve( answers.shift() ) );
		await follow.start();
		const routes = () => win.fetch.mock.calls.filter( ( call ) => ! call[ 0 ].includes( 'signal' ) ).length;

		await vi.advanceTimersByTimeAsync( POLL_EVERY * 2 );
		expect( routes() ).toBe( 2 );
		await vi.advanceTimersByTimeAsync( POLL_EVERY * 2 );
		expect( routes() ).toBe( 3 );
	} );

	it( 'stops asking once the ticket is finished, and hides the calls of others', async () => {
		const follow = setup();
		answers.push( reply( 200, state( { status: 'done', calling: [ { code: 'B001', counter: '2', queue: 'Geral' } ] } ), '"v1"' ) );
		await follow.start();
		expect( part( 'calling' ).hidden ).toBe( true );
		await vi.advanceTimersByTimeAsync( POLL_EVERY * 5 );
		expect( win.fetch ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'keeps asking for a ticket closed as absent, which can be returned (#346)', async () => {
		const follow = setup();
		answers.push( reply( 200, state( { status: 'closed' } ), '"v1"' ), reply( 304, null ) );
		await follow.start();
		await vi.advanceTimersByTimeAsync( POLL_EVERY );
		expect( win.fetch ).toHaveBeenCalledTimes( 2 );
	} );

	it( 'paints the head in the service colour, and the root in the follow accent (#518)', async () => {
		setup();
		win.fetch = vi.fn( () => Promise.resolve( reply( 200, state( { color: '#1d4ed8', ink: '#ffffff' } ), '"v1"' ) ) );
		const accented = createFollow( { document, window: win, config: { rest: 'https://example.org/f', accent: '#8a5a00', accent_ink: '#ffffff' } } );
		await accented.start();
		expect( document.documentElement.style.getPropertyValue( '--wc-f-head' ) ).toBe( '#8a5a00' );
		expect( part( 'head' ).style.getPropertyValue( '--wc-f-head' ) ).toBe( '#1d4ed8' );
		expect( part( 'head' ).style.getPropertyValue( '--wc-f-head-ink' ) ).toBe( '#ffffff' );

		accented.draw( state( { color: 'red;background:url(x)', ink: '#ffffff' } ) );
		expect( part( 'head' ).style.getPropertyValue( '--wc-f-head' ) ).toBe( '' );
		expect( part( 'head' ).style.getPropertyValue( '--wc-f-head-ink' ) ).toBe( '', 'No ink without its colour.' );
		accented.draw( state( { color: '', ink: '' } ) );
		expect( part( 'head' ).style.getPropertyValue( '--wc-f-head-ink' ) ).toBe( '' );

		createFollow( { document, window: win, config: { rest: '', accent: 'blue' } } ).start();
		expect( document.documentElement.style.getPropertyValue( '--wc-f-head' ) ).toBe( '' );
		createFollow( { document, window: win, config: { rest: '', accent: '#123456', accent_ink: '#ffffff' } } ).start();
		expect( document.documentElement.style.getPropertyValue( '--wc-f-head' ) ).toBe( '#123456' );
		expect( part( 'gone' ).hidden ).toBe( false );
	} );

	it( 'marks a priority ticket with its level, "80+" or the icon, in its colour', () => {
		const follow = setup();
		follow.draw( state( { type: 'priority', level: '80+', level_color: 'red', level_mark: '80+' } ) );
		expect( part( 'level' ).hidden ).toBe( false );
		expect( part( 'level' ).textContent ).toBe( '80+' );
		expect( part( 'level' ).className ).toBe( 'wc-follow-level is-tier-red' );
		expect( part( 'level' ).getAttribute( 'aria-label' ) ).toBe( '80+' );
		expect( part( 'service' ).textContent ).toBe( '80+ · Matrícula' );

		follow.draw( state( { type: 'priority', level: 'Priority by law', level_color: 'evil" onclick', level_mark: '' } ) );
		expect( part( 'level' ).querySelector( 'svg' ) ).not.toBeNull();
		expect( part( 'level' ).className ).toBe( 'wc-follow-level' );
		expect( part( 'service' ).textContent ).toBe( 'Priority by law · Matrícula' );

		follow.draw( state( { type: 'priority', service: '' } ) );
		expect( part( 'level' ).hidden ).toBe( true );
		expect( part( 'service' ).textContent ).toBe( 'Priority' );
	} );

	it( 'does not ask while hidden, and asks at once when it comes back', async () => {
		let visibility = 'visible';
		Object.defineProperty( document, 'visibilityState', { configurable: true, get: () => visibility } );
		const follow = setup();
		answers.push( reply( 200, state(), '"v1"' ), reply( 304, null ) );
		visibility = 'hidden';
		await follow.start();

		await vi.advanceTimersByTimeAsync( POLL_EVERY * 3 );
		expect( win.fetch ).toHaveBeenCalledTimes( 1 );

		visibility = 'visible';
		document.dispatchEvent( new Event( 'visibilitychange' ) );
		await vi.advanceTimersByTimeAsync( 0 );
		expect( win.fetch ).toHaveBeenCalledTimes( 2 );
	} );

	it( 'shows the survey only while it is open, and the thank-you once sent', () => {
		const follow = setup();
		follow.draw( state( { status: 'done', survey: '' } ) );
		expect( part( 'survey' ).hidden ).toBe( true );
		expect( part( 'survey-sent' ).hidden ).toBe( true );

		follow.draw( state( { status: 'done', survey: 'open' } ) );
		expect( part( 'survey' ).hidden ).toBe( false );
		expect( part( 'survey-sent' ).hidden ).toBe( true );

		follow.draw( state( { status: 'done', survey: 'sent' } ) );
		expect( part( 'survey' ).hidden ).toBe( true );
		expect( part( 'survey-sent' ).hidden ).toBe( false );
	} );

	it( 'sends the score and the comment with the token, and a redraw does not ask again', async () => {
		const follow = setup();
		follow.draw( state( { status: 'done', survey: 'open' } ) );
		const event = { preventDefault: vi.fn() };

		await follow.rate( event );
		expect( win.fetch ).not.toHaveBeenCalled();

		part( 'survey' ).querySelector( 'input[value="5"]' ).checked = true;
		part( 'survey' ).querySelector( 'textarea' ).value = 'Fast';
		answers.push( reply( 201, { survey: 'sent' } ) );
		await follow.rate( event );

		expect( event.preventDefault ).toHaveBeenCalled();
		const [ url, init ] = win.fetch.mock.calls[ 0 ];
		expect( url ).toBe( 'https://example.org/wp-json/waitcast/v1/follow/rating' );
		expect( init.method ).toBe( 'POST' );
		expect( init.credentials ).toBe( 'omit' );
		expect( init.headers[ 'X-WaitCast-Ticket' ] ).toBe( TOKEN );
		expect( JSON.parse( init.body ) ).toEqual( { score: 5, comment: 'Fast' } );
		expect( part( 'survey' ).hidden ).toBe( true );
		expect( part( 'survey-sent' ).hidden ).toBe( false );

		follow.draw( state( { status: 'done', survey: 'open' } ) );
		expect( part( 'survey' ).hidden ).toBe( true );
		expect( part( 'survey-sent' ).hidden ).toBe( false );
	} );

	it( 'reads a 409 as already sent', async () => {
		const follow = setup();
		follow.draw( state( { status: 'done', survey: 'open' } ) );
		part( 'survey' ).querySelector( 'input[value="1"]' ).checked = true;
		answers.push( reply( 409, {} ) );
		await follow.rate( { preventDefault: () => {} } );
		expect( part( 'survey-sent' ).hidden ).toBe( false );
	} );

	it( 'says when the answer could not be sent, and lets it be sent again', async () => {
		const follow = setup();
		follow.draw( state( { status: 'done', survey: 'open' } ) );
		part( 'survey' ).querySelector( 'input[value="1"]' ).checked = true;
		answers.push( reply( 500, {} ), new Error( 'offline' ), reply( 201, { survey: 'sent' } ) );

		await follow.rate( { preventDefault: () => {} } );
		expect( part( 'survey-error' ).hidden ).toBe( false );
		expect( part( 'survey-error' ).textContent ).toBe( 'Could not send' );
		expect( part( 'survey' ).querySelector( 'button' ).disabled ).toBe( false );

		await follow.rate( { preventDefault: () => {} } );
		expect( part( 'survey-error' ).hidden ).toBe( false );

		await follow.rate( { preventDefault: () => {} } );
		expect( part( 'survey-error' ).hidden ).toBe( true );
		expect( part( 'survey-sent' ).hidden ).toBe( false );
	} );

	it( 'draws on a page that lacks its optional parts, and still asks', async () => {
		// No root, notices, survey, calls or icon template; a carried box without its day.
		document.body.innerHTML = `<section data-wc-follow="ticket" hidden>
			<p data-wc-follow="code"></p>
			<span data-wc-follow="level" hidden></span>
			<p data-wc-follow="service"></p>
			<div data-wc-follow="carried" hidden><p data-wc-follow="carried-note" data-moves="Moves" data-moved="Moved"></p></div>
		</section>`;
		const follow = setup();
		answers.push( reply( 200, state( { type: 'priority', level: 'Priority by law', status: 'called', key: '1-1', carried: true, day: '12/14/2026', calling: [ { code: 'B001', counter: '2', queue: 'Geral' } ] } ), '"v1"' ), new Error( 'offline' ) );
		await follow.start();
		expect( part( 'ticket' ).hidden ).toBe( false );
		expect( part( 'code' ).textContent ).toBe( 'A023' );
		expect( part( 'level' ).hidden ).toBe( false );
		expect( part( 'level' ).childNodes ).toHaveLength( 0 );
		expect( part( 'service' ).textContent ).toBe( 'Priority by law · Matrícula' );
		expect( part( 'carried' ).hidden ).toBe( true, 'A carried box without its day is left as it was.' );

		follow.draw( state( { type: 'general', level: '', service: 'Matrícula' } ) );
		expect( part( 'service' ).textContent ).toBe( 'Matrícula' );

		await vi.advanceTimersByTimeAsync( POLL_EVERY );
		expect( win.fetch ).toHaveBeenCalledTimes( 2 );
		follow.draw( state( { status: 'done' } ) );
		expect( part( 'code' ).textContent ).toBe( 'A023' );

		// Not even the level or the service line.
		document.body.innerHTML = '<section data-wc-follow="ticket" hidden><p data-wc-follow="code"></p></section>';
		follow.draw( state( { code: 'P007', type: 'priority', level: '80+', level_mark: '80+' } ) );
		expect( part( 'code' ).textContent ).toBe( 'P007' );
	} );

	it( 'clears the calls of others when an answer carries none', () => {
		const follow = setup();
		follow.draw( state( { status: 'called', calling: [ { code: 'B001', counter: '2', queue: 'Geral' } ] } ) );
		expect( part( 'calling' ).hidden ).toBe( false );
		follow.draw( state( { status: 'called', calling: undefined } ) );
		expect( part( 'calling' ).hidden ).toBe( true );
		expect( part( 'calls' ).children ).toHaveLength( 0 );
	} );

	it( 'sends the token in the default header when the configuration names none', async () => {
		setup();
		const follow = createFollow( { document, window: win, config: { rest: 'https://example.org/f', rating: 'https://example.org/r' } } );
		answers.push( reply( 200, state( { status: 'done', survey: 'open' } ), '"v1"' ), reply( 201, {} ) );
		await follow.start();
		expect( win.fetch.mock.calls[ 0 ][ 1 ].headers[ 'X-WaitCast-Ticket' ] ).toBe( TOKEN );

		part( 'survey' ).querySelector( 'input[value="5"]' ).checked = true;
		await follow.rate( { preventDefault: () => {} } );
		expect( win.fetch.mock.calls[ 1 ][ 1 ].headers[ 'X-WaitCast-Ticket' ] ).toBe( TOKEN );
	} );

	it( 'gives up on a signal that does not answer within SIGNAL_TIMEOUT and asks the route', async () => {
		const signal = { [ SIGNAL_HEADER ]: 'https://example.org/signal/x.txt', [ HEARTBEAT_HEADER ]: '300' };
		const follow = setup( { AbortController } );
		win.fetch = vi.fn( ( url, init ) => {
			if ( url.includes( 'signal' ) ) {
				return new Promise( ( done, fail ) => {
					init.signal.addEventListener( 'abort', () => fail( new Error( 'aborted' ) ) );
				} );
			}
			return Promise.resolve( reply( 200, state(), '"v1"', signal ) );
		} );
		await follow.start();
		await vi.advanceTimersByTimeAsync( POLL_EVERY );
		expect( win.fetch ).toHaveBeenCalledTimes( 2 );
		expect( win.fetch.mock.calls[ 1 ][ 1 ].signal ).toBeInstanceOf( AbortSignal );

		await vi.advanceTimersByTimeAsync( SIGNAL_TIMEOUT );
		expect( win.fetch ).toHaveBeenCalledTimes( 3 );
		expect( win.fetch.mock.calls[ 2 ][ 0 ] ).toBe( 'https://example.org/wp-json/waitcast/v1/follow' );
	} );

	it( 'gives up on a signal it cannot abort on a browser without AbortController, and asks the route (#687)', async () => {
		const signal = { [ SIGNAL_HEADER ]: 'https://example.org/signal/x.txt', [ HEARTBEAT_HEADER ]: '300' };
		const follow = setup();
		win.fetch = vi.fn( ( url ) => ( url.includes( 'signal' ) ? new Promise( () => {} ) : Promise.resolve( reply( 200, state(), '"v1"', signal ) ) ) );
		await follow.start();
		await vi.advanceTimersByTimeAsync( POLL_EVERY );
		expect( win.fetch.mock.calls[ 1 ][ 1 ].signal ).toBeUndefined();
		await vi.advanceTimersByTimeAsync( SIGNAL_TIMEOUT );
		expect( win.fetch ).toHaveBeenCalledTimes( 3 );
		expect( win.fetch.mock.calls[ 2 ][ 0 ] ).toBe( 'https://example.org/wp-json/waitcast/v1/follow' );
	} );

	it( 'joins the signal address with & when it already has a query', async () => {
		const signal = { [ SIGNAL_HEADER ]: 'https://example.org/?waitcast_signal=1', [ HEARTBEAT_HEADER ]: '300' };
		const follow = setup();
		answers.push( reply( 200, state(), '"v1"', signal ), { ok: true, status: 200, text: () => Promise.resolve( '1' ) }, reply( 304, null, '', signal ) );
		await follow.start();
		await vi.advanceTimersByTimeAsync( POLL_EVERY );
		expect( win.fetch.mock.calls[ 1 ][ 0 ] ).toMatch( /^https:\/\/example\.org\/\?waitcast_signal=1&v=\d+$/ );
	} );

	it( 'asks the route when the signal answers with an error, whatever its body says', async () => {
		const signal = { [ SIGNAL_HEADER ]: 'https://example.org/signal/x.txt', [ HEARTBEAT_HEADER ]: '300' };
		const follow = setup();
		const text = ( ok, value ) => ( { ok, status: ok ? 200 : 500, text: () => Promise.resolve( value ) } );
		answers.push(
			reply( 200, state(), '"v1"', signal ),
			text( true, '100' ), reply( 304, null, '', signal ),
			text( false, '100' ), reply( 304, null, '', signal )
		);
		await follow.start();
		await vi.advanceTimersByTimeAsync( POLL_EVERY * 2 );
		expect( win.fetch ).toHaveBeenCalledTimes( 5 );
		expect( win.fetch.mock.calls[ 4 ][ 0 ] ).toBe( 'https://example.org/wp-json/waitcast/v1/follow' );
	} );

	it( 'asks the route, not the signal, after a failed ask', async () => {
		const signal = { [ SIGNAL_HEADER ]: 'https://example.org/signal/x.txt', [ HEARTBEAT_HEADER ]: '300' };
		const follow = setup();
		answers.push(
			reply( 200, state(), '"v1"', signal ),
			{ ok: true, status: 200, text: () => Promise.resolve( '1' ) }, reply( 503, null ),
			reply( 304, null, '', signal )
		);
		await follow.start();
		await vi.advanceTimersByTimeAsync( POLL_EVERY * 2 );
		expect( win.fetch ).toHaveBeenCalledTimes( 4 );
		expect( win.fetch.mock.calls[ 3 ][ 0 ] ).toBe( 'https://example.org/wp-json/waitcast/v1/follow' );
	} );

	it( 'reads no signal once a finished ticket stopped the page', async () => {
		const signal = { [ SIGNAL_HEADER ]: 'https://example.org/signal/x.txt', [ HEARTBEAT_HEADER ]: '300' };
		const follow = setup();
		answers.push( reply( 200, state( { status: 'done' } ), '"v1"', signal ) );
		await follow.start();
		await follow.beat();
		expect( win.fetch ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'does not ask at once when the page is hidden again, and stops once it is', async () => {
		let visibility = 'visible';
		Object.defineProperty( document, 'visibilityState', { configurable: true, get: () => visibility } );
		const follow = setup();
		answers.push( reply( 200, state(), '"v1"' ) );
		await follow.start();
		visibility = 'hidden';
		answers.push( reply( 304, null ) );
		document.dispatchEvent( new Event( 'visibilitychange' ) );
		await vi.advanceTimersByTimeAsync( 0 );
		expect( win.fetch ).toHaveBeenCalledTimes( 1 );

		// The ask already planned still runs, and is the last while hidden.
		await vi.advanceTimersByTimeAsync( POLL_EVERY * 3 );
		expect( win.fetch ).toHaveBeenCalledTimes( 2 );
	} );
} );

describe( 'the follow page\'s browser boot', () => {
	const file = resolve( process.cwd(), 'assets/js/follow.js' );
	const run = () => runInThisContext( readFileSync( file, 'utf8' ), { filename: file } );

	beforeEach( () => {
		document.body.innerHTML = MARKUP;
		window.location.hash = '#' + TOKEN;
		// signal.js and fit.js load before this script on the page.
		window.WaitCast = Object.assign( {}, window.WaitCast, { signal: Signals, fit: Fit } );
	} );

	afterEach( () => {
		delete window.waitcastFollow;
		vi.unstubAllGlobals();
		window.location.hash = '';
	} );

	it( 'starts by itself with the page\'s configuration', async () => {
		const fetch = vi.fn( () => Promise.resolve( reply( 200, state( { status: 'done' } ), '"v1"' ) ) );
		vi.stubGlobal( 'fetch', fetch );
		window.waitcastFollow = { rest: 'https://example.org/f' };
		run();
		await vi.waitFor( () => expect( part( 'code' ).textContent ).toBe( 'A023' ) );
		expect( fetch.mock.calls[ 0 ][ 1 ].headers[ 'X-WaitCast-Ticket' ] ).toBe( TOKEN );
	} );

	it( 'does nothing on a page without the configuration', () => {
		const fetch = vi.fn();
		vi.stubGlobal( 'fetch', fetch );
		run();
		expect( fetch ).not.toHaveBeenCalled();
		expect( part( 'gone' ).hidden ).toBe( true );
	} );
} );

describe( 'follow page push alert (#746)', () => {
	const SUBSCRIPTION = { endpoint: 'https://fcm.googleapis.com/fcm/send/fake-1', p256dh: 'fake-key', auth: 'fake-auth' };
	const ALERT = 'https://example.org/wp-json/waitcast/v1/follow/alert';
	let win;
	let answers;

	function setup( push, subscribe, permission ) {
		answers = [];
		win = {
			location: { hash: '#' + TOKEN },
			navigator: { vibrate: vi.fn( () => true ), serviceWorker: {} },
			PushManager: function () {},
			Notification: { permission: permission || 'default' },
			SitePwa: subscribe ? { push: { subscribe } } : undefined,
			fetch: vi.fn( () => Promise.resolve( answers.shift() ) ),
		};
		return createFollow( { document, window: win, config: { rest: 'https://example.org/wp-json/waitcast/v1/follow', alert: ALERT, push: push, header: 'X-WaitCast-Ticket' } } );
	}

	beforeEach( () => {
		vi.useFakeTimers();
		document.body.innerHTML = MARKUP;
	} );

	afterEach( () => {
		vi.useRealTimers();
	} );

	it( 'is not offered without Site PWA\'s channel or without push in the browser', async () => {
		let follow = setup( '', vi.fn() );
		answers.push( reply( 200, state(), '"v1"' ) );
		await follow.start();
		expect( part( 'alert' ).hidden ).toBe( true );

		document.body.innerHTML = MARKUP;
		follow = setup( '1', null );
		answers.push( reply( 200, state(), '"v1"' ) );
		await follow.start();
		expect( part( 'alert' ).hidden ).toBe( true );

		document.body.innerHTML = MARKUP;
		follow = setup( '1', vi.fn() );
		delete win.PushManager;
		answers.push( reply( 200, state(), '"v1"' ) );
		await follow.start();
		// Safari outside the Home Screen has no PushManager.
		expect( part( 'alert' ).hidden ).toBe( true );
	} );

	it( 'asks for permission only on a tap and hands the subscription to the site', async () => {
		const subscribe = vi.fn( () => Promise.resolve( SUBSCRIPTION ) );
		const follow = setup( '1', subscribe );
		answers.push( reply( 200, state( { alert: false, alert_ahead: 4 } ), '"v1"' ) );
		await follow.start();
		expect( part( 'alert' ).hidden ).toBe( false );
		expect( part( 'alert-note' ).textContent ).toBe( 'Notify at 4 ahead' );
		expect( part( 'alert-set' ).hidden ).toBe( true );
		expect( subscribe ).not.toHaveBeenCalled();

		answers.push( reply( 201, { alert: true } ) );
		await follow.alertStart();
		expect( subscribe ).toHaveBeenCalledTimes( 1 );
		const [ url, init ] = win.fetch.mock.calls[ 1 ];
		expect( url ).toBe( ALERT );
		expect( init.method ).toBe( 'POST' );
		expect( init.headers[ 'X-WaitCast-Ticket' ] ).toBe( TOKEN );
		expect( JSON.parse( init.body ) ).toEqual( SUBSCRIPTION );
		expect( part( 'alert-on' ).hidden ).toBe( true );
		expect( part( 'alert-set' ).hidden ).toBe( false );
		expect( part( 'alert-error' ).hidden ).toBe( true );
	} );

	it( 'says when the browser blocks notifications, and sends nothing', async () => {
		const follow = setup( '1', vi.fn( () => Promise.resolve( null ) ), 'denied' );
		answers.push( reply( 200, state(), '"v1"' ) );
		await follow.start();
		await follow.alertStart();
		expect( win.fetch ).toHaveBeenCalledTimes( 1 );
		expect( part( 'alert-error' ).hidden ).toBe( false );
		expect( part( 'alert-error' ).textContent ).toBe( 'Blocked' );
		expect( part( 'alert-on' ).hidden ).toBe( false );
	} );

	it( 'says when the site refuses the subscription', async () => {
		const follow = setup( '1', vi.fn( () => Promise.resolve( SUBSCRIPTION ) ) );
		answers.push( reply( 200, state(), '"v1"' ), reply( 503, {} ) );
		await follow.start();
		await follow.alertStart();
		expect( part( 'alert-error' ).textContent ).toBe( 'Could not' );
		expect( part( 'alert-set' ).hidden ).toBe( true );
	} );

	it( 'shows an alert already on and turns it off', async () => {
		const follow = setup( '1', vi.fn() );
		answers.push( reply( 200, state( { alert: true } ), '"v1"' ), reply( 200, { alert: false } ) );
		await follow.start();
		expect( part( 'alert-set' ).hidden ).toBe( false );
		expect( part( 'alert-note' ).hidden ).toBe( true );
		await follow.alertStop();
		const [ url, init ] = win.fetch.mock.calls[ 1 ];
		expect( url ).toBe( ALERT );
		expect( init.method ).toBe( 'DELETE' );
		expect( part( 'alert-on' ).hidden ).toBe( false );
		expect( part( 'alert-set' ).hidden ).toBe( true );
	} );

	it( 'is not offered once the ticket is called', async () => {
		const follow = setup( '1', vi.fn() );
		answers.push( reply( 200, state( { status: 'called', counter: 'Desk 2', key: '1-1' } ), '"v1"' ) );
		await follow.start();
		expect( part( 'alert' ).hidden ).toBe( true );
	} );
} );

describe( 'the follow page\'s survey and alert, as a phone uses them (#802)', () => {
	const SUBSCRIPTION = { endpoint: 'https://fcm.googleapis.com/fcm/send/fake-2', p256dh: 'fake-key', auth: 'fake-auth' };
	const ALERT = 'https://example.org/wp-json/waitcast/v1/follow/alert';
	let win;
	let answers;

	function setup( { subscribe, permission, header = 'X-WaitCast-Ticket' } = {} ) {
		answers = [];
		win = {
			location: { hash: '#' + TOKEN },
			navigator: { vibrate: vi.fn( () => true ), serviceWorker: {} },
			PushManager: function () {},
			Notification: { permission: permission || 'default' },
			SitePwa: subscribe ? { push: { subscribe } } : undefined,
			addEventListener: vi.fn(),
			fetch: vi.fn( () => {
				const next = answers.shift();
				return next instanceof Error ? Promise.reject( next ) : Promise.resolve( next );
			} ),
		};
		return createFollow( { document, window: win, config: { rest: 'https://example.org/wp-json/waitcast/v1/follow', rating: 'https://example.org/wp-json/waitcast/v1/follow/rating', alert: ALERT, push: '1', header } } );
	}

	const flush = async () => {
		for ( let i = 0; i < 10; i++ ) {
			await Promise.resolve();
		}
	};

	beforeEach( () => {
		vi.useFakeTimers();
		document.body.innerHTML = MARKUP;
	} );

	afterEach( () => {
		vi.useRealTimers();
	} );

	it( 'sends the survey on its form\'s submit, as JSON, uncached, with the button locked while it goes', async () => {
		const follow = setup();
		answers.push( reply( 200, state( { status: 'done', survey: 'open' } ), '"v1"' ) );
		await follow.start();
		const form = part( 'survey' );
		form.querySelector( 'input[value="5"]' ).checked = true;
		let release;
		answers.push( new Promise( ( done ) => {
			release = done;
		} ) );
		win.fetch.mockImplementationOnce( () => answers.shift() );
		const event = new Event( 'submit', { cancelable: true } );
		form.dispatchEvent( event );
		expect( event.defaultPrevented ).toBe( true );
		const [ , init ] = win.fetch.mock.calls[ 1 ];
		expect( init.headers[ 'Content-Type' ] ).toBe( 'application/json' );
		expect( init.cache ).toBe( 'no-store' );
		expect( form.querySelector( 'button' ).disabled ).toBe( true );
		await follow.rate( { preventDefault: () => {} } );
		expect( win.fetch ).toHaveBeenCalledTimes( 2 );
		release( reply( 201, {} ) );
		await flush();
		expect( form.querySelector( 'button' ).disabled ).toBe( false );
		expect( part( 'survey-sent' ).hidden ).toBe( false );
	} );

	it( 'offers the alert by a tap on its button, locks it while subscribing, and turns it off by a tap', async () => {
		let release;
		const subscribe = vi.fn( () => new Promise( ( done ) => {
			release = done;
		} ) );
		const follow = setup( { subscribe } );
		answers.push( reply( 200, state( { alert: false } ), '"v1"' ) );
		await follow.start();
		const on = part( 'alert-on' );
		on.click();
		expect( subscribe ).toHaveBeenCalledTimes( 1 );
		expect( on.disabled ).toBe( true );
		await follow.alertStart();
		await follow.alertStop();
		expect( subscribe ).toHaveBeenCalledTimes( 1, 'A second tap while subscribing asks nothing.' );
		expect( win.fetch ).toHaveBeenCalledTimes( 1, 'Nor does Turn off.' );
		follow.draw( state( { alert: false } ) );
		expect( part( 'alert-set' ).hidden ).toBe( true, 'A redraw while subscribing keeps what the tap drew.' );
		answers.push( reply( 201, {} ) );
		release( SUBSCRIPTION );
		await flush();
		const [ , init ] = win.fetch.mock.calls[ 1 ];
		expect( init.headers[ 'Content-Type' ] ).toBe( 'application/json' );
		expect( init.credentials ).toBe( 'omit' );
		expect( init.cache ).toBe( 'no-store' );
		expect( on.disabled ).toBe( false );
		expect( part( 'alert-set' ).hidden ).toBe( false );

		answers.push( reply( 200, {} ) );
		part( 'alert-off' ).click();
		await flush();
		const [ url, off ] = win.fetch.mock.calls[ 2 ];
		expect( url ).toBe( ALERT );
		expect( off.method ).toBe( 'DELETE' );
		expect( off.credentials ).toBe( 'omit' );
		expect( off.cache ).toBe( 'no-store' );
		expect( part( 'alert-on' ).hidden ).toBe( false );
	} );

	it( 'clears an earlier error when the alert is tried again, and says "failed" when it is not blocked', async () => {
		const subscribe = vi.fn( () => Promise.resolve( null ) );
		const follow = setup( { subscribe } );
		answers.push( reply( 200, state(), '"v1"' ) );
		await follow.start();
		await follow.alertStart();
		expect( part( 'alert-error' ).textContent ).toBe( 'Could not', 'Permission not denied: the subscription failed.' );
		subscribe.mockImplementationOnce( () => Promise.resolve( SUBSCRIPTION ) );
		answers.push( reply( 201, {} ) );
		await follow.alertStart();
		expect( part( 'alert-error' ).hidden ).toBe( true );
		expect( part( 'alert-error' ).textContent ).toBe( '' );

		delete win.Notification;
		subscribe.mockImplementationOnce( () => Promise.resolve( null ) );
		await follow.alertStart();
		expect( part( 'alert-error' ).textContent ).toBe( 'Could not', 'A browser without Notification is not "blocked".' );
	} );

	it( 'says "failed" when subscribing throws, and frees the button', async () => {
		const follow = setup( { subscribe: vi.fn( () => Promise.reject( new Error( 'no' ) ) ) } );
		answers.push( reply( 200, state(), '"v1"' ) );
		await follow.start();
		await follow.alertStart();
		expect( part( 'alert-error' ).textContent ).toBe( 'Could not' );
		expect( part( 'alert-error' ).hidden ).toBe( false );
		expect( part( 'alert-on' ).disabled ).toBe( false );
		await follow.alertStart();
		expect( part( 'alert-error' ).textContent ).toBe( 'Could not', 'Not busy any more: the second tap tries again.' );
		expect( win.SitePwa.push.subscribe ).toHaveBeenCalledTimes( 2 );
	} );

	it( 'says the ticket is gone when the site no longer knows it at subscription', async () => {
		const follow = setup( { subscribe: vi.fn( () => Promise.resolve( SUBSCRIPTION ) ) } );
		answers.push( reply( 200, state(), '"v1"' ), reply( 404, {} ) );
		await follow.start();
		await follow.alertStart();
		expect( part( 'gone' ).hidden ).toBe( false );
		expect( part( 'ticket' ).hidden ).toBe( true );
		expect( part( 'alert-error' ).hidden ).toBe( true );
	} );

	it( 'keeps the alert on when turning it off is refused or fails, and can try again', async () => {
		const follow = setup( { subscribe: vi.fn() } );
		answers.push( reply( 200, state( { alert: true } ), '"v1"' ), reply( 500, {} ), new Error( 'offline' ), reply( 200, {} ) );
		await follow.start();
		await follow.alertStop();
		expect( part( 'alert-set' ).hidden ).toBe( false );
		await follow.alertStop();
		expect( part( 'alert-set' ).hidden ).toBe( false );
		await follow.alertStop();
		expect( part( 'alert-set' ).hidden ).toBe( true );
	} );

	it( 'is not offered when Site PWA has no subscribe, and a tap then does nothing', async () => {
		const follow = setup( { subscribe: vi.fn() } );
		win.SitePwa.push.subscribe = 'no';
		answers.push( reply( 200, state(), '"v1"' ) );
		await follow.start();
		expect( part( 'alert' ).hidden ).toBe( true );
		await follow.alertStart();
		expect( win.fetch ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'leaves the alert as drawn when the box is hidden, and words the default distance', async () => {
		const follow = setup( { subscribe: vi.fn() } );
		answers.push( reply( 200, state( { alert: true } ), '"v1"' ) );
		await follow.start();
		expect( part( 'alert-note' ).textContent ).toBe( 'Notify at 3 ahead' );
		follow.draw( state( { status: 'called', alert: false, counter: 'Desk 1', key: '1-1' } ) );
		expect( part( 'alert-set' ).hidden ).toBe( false, 'A hidden box is not redrawn.' );
	} );

	it( 'sends the alert and the survey with the default header when none is configured', async () => {
		const follow = setup( { subscribe: vi.fn( () => Promise.resolve( SUBSCRIPTION ) ), header: '' } );
		answers.push( reply( 200, state(), '"v1"' ), reply( 201, {} ) );
		await follow.start();
		await follow.alertStart();
		expect( win.fetch.mock.calls[ 1 ][ 1 ].headers ).toEqual( { 'Content-Type': 'application/json', 'X-WaitCast-Ticket': TOKEN } );
		follow.draw( state( { status: 'done', survey: 'open' } ) );
		part( 'survey' ).querySelector( 'input[value="1"]' ).checked = true;
		answers.push( reply( 201, {} ) );
		await follow.rate( { preventDefault: () => {} } );
		expect( win.fetch.mock.calls[ 2 ][ 1 ].headers ).toEqual( { 'Content-Type': 'application/json', 'X-WaitCast-Ticket': TOKEN } );
	} );

	it( 'keeps the alert drawn off when the first answer lands while subscribing', async () => {
		let release;
		const follow = setup( { subscribe: vi.fn( () => new Promise( ( done ) => {
			release = done;
		} ) ) } );
		follow.alertStart();
		follow.draw( state( { alert: true } ) );
		expect( part( 'alert-set' ).hidden ).toBe( true );
		release( null );
		await flush();
	} );

	it( 'turns the alert off once at a time, and clears an earlier error first', async () => {
		const follow = setup( { subscribe: vi.fn( () => Promise.resolve( null ) ) } );
		answers.push( reply( 200, state( { alert: true } ), '"v1"' ) );
		await follow.start();
		await follow.alertStart();
		expect( part( 'alert-error' ).hidden ).toBe( false );
		let release;
		win.fetch.mockImplementationOnce( () => new Promise( ( done ) => {
			release = done;
		} ) );
		follow.alertStop();
		expect( part( 'alert-error' ).hidden ).toBe( true );
		follow.alertStop();
		expect( win.fetch ).toHaveBeenCalledTimes( 2 );
		release( reply( 200, {} ) );
		await flush();
		expect( part( 'alert-set' ).hidden ).toBe( true );
	} );

	it( 'works on a page without the alert\'s button, note or error', async () => {
		[ 'alert-on', 'alert-note', 'alert-error' ].forEach( ( name ) => part( name ).remove() );
		const follow = setup( { subscribe: vi.fn( () => Promise.resolve( null ) ) } );
		answers.push( reply( 200, state(), '"v1"' ) );
		document.title = 'Your ticket';
		await follow.start();
		expect( part( 'alert' ).hidden ).toBe( false );
		expect( document.title ).toBe( 'A023 · Your ticket', 'The draw went on past the alert.' );
		await expect( follow.alertStart() ).resolves.toBeUndefined();
		win.SitePwa.push.subscribe = vi.fn( () => Promise.resolve( SUBSCRIPTION ) );
		answers.push( reply( 201, {} ) );
		await expect( follow.alertStart() ).resolves.toBeUndefined();
		expect( part( 'alert-set' ).hidden ).toBe( false );
	} );
} );

describe( 'the follow page\'s token, drawing and asking, at their edges (#802)', () => {
	let win;
	let answers;
	const listeners = {};

	function setup( extra, config ) {
		answers = [];
		win = Object.assign( {
			location: { hash: '#' + TOKEN },
			navigator: { vibrate: vi.fn( () => true ), onLine: true },
			addEventListener: ( name, fn ) => {
				listeners[ name ] = fn;
			},
			fetch: vi.fn( () => {
				const next = answers.shift();
				if ( undefined === next ) {
					return new Promise( () => {} );
				}
				return next instanceof Error ? Promise.reject( next ) : Promise.resolve( next );
			} ),
		}, extra || {} );
		return createFollow( { document, window: win, config: Object.assign( { rest: 'https://example.org/wp-json/waitcast/v1/follow', header: 'X-WaitCast-Ticket' }, config || {} ) } );
	}

	const routes = () => win.fetch.mock.calls.length;

	beforeEach( () => {
		vi.useFakeTimers();
		document.body.innerHTML = MARKUP;
		document.title = 'Your ticket';
		Object.defineProperty( document, 'visibilityState', { configurable: true, get: () => 'visible' } );
	} );

	afterEach( () => {
		vi.useRealTimers();
		vi.restoreAllMocks();
	} );

	it( 'reads a percent-encoded token, and refuses one with anything before or after it', () => {
		expect( tokenOf( '#' + TOKEN.replace( 'a', '%61' ) ) ).toBe( TOKEN );
		expect( tokenOf( '#x' + TOKEN ) ).toBe( '' );
		expect( tokenOf( '#' + TOKEN + 'x' ) ).toBe( '' );
		expect( tokenOf( TOKEN.slice( 0, 20 ) + '#' + TOKEN.slice( 20 ) ) ).toBe( '', 'Only a leading # is the fragment\'s.' );
	} );

	it( 'fits the ticket\'s code on the page it draws', () => {
		const watch = vi.spyOn( Fit, 'watch' ).mockImplementation( () => {} );
		setup();
		expect( watch ).toHaveBeenCalledWith( part( 'root' ), '.wc-follow-code', win );
	} );

	it( 'names every tier\'s colour on the level', () => {
		const follow = setup();
		[ 'gold', 'red', 'orange', 'purple', 'blue', 'teal', 'green', 'pink' ].forEach( ( tier ) => {
			follow.draw( state( { type: 'priority', level: 'L', level_color: tier, level_mark: 'L' } ) );
			expect( part( 'level' ).className ).toBe( 'wc-follow-level is-tier-' + tier );
		} );
	} );

	it( 'paints the accent only when both its colours are valid, ink included', async () => {
		let follow = setup( {}, { accent: '#8a5a00', accent_ink: '#ffffff' } );
		answers.push( reply( 200, state(), '"v1"' ) );
		await follow.start();
		expect( document.documentElement.style.getPropertyValue( '--wc-f-head-ink' ) ).toBe( '#ffffff' );
		follow = setup( {}, { accent: '#8a5a00', accent_ink: 'nope' } );
		answers.push( reply( 200, state(), '"v1"' ) );
		await follow.start();
		expect( document.documentElement.style.getPropertyValue( '--wc-f-head' ) ).toBe( '' );
		expect( document.documentElement.style.getPropertyValue( '--wc-f-head-ink' ) ).toBe( '' );
	} );

	it( 'vibrates with the call\'s pattern, through the phone when Site PWA cannot, and survives no navigator', () => {
		let follow = setup( { SitePwa: {} } );
		follow.draw( state( { status: 'called', key: '1-1', counter: 'Desk 1' } ) );
		expect( win.navigator.vibrate ).toHaveBeenCalledWith( [ 300, 150, 300, 150, 600 ] );
		follow = setup( { navigator: undefined } );
		expect( () => follow.draw( state( { status: 'called', key: '1-2', counter: 'Desk 1' } ) ) ).not.toThrow();
	} );

	it( 'hides everything but "gone" on a 404, a call list and a stale notice included, and a later draw undoes it', async () => {
		const follow = setup();
		answers.push( reply( 200, state( { calling: [ { code: 'B001', counter: 'Desk 1', queue: 'Q' } ] } ), '"v1"' ) );
		await follow.start();
		win.navigator.onLine = false;
		listeners.offline();
		expect( part( 'calling' ).hidden ).toBe( false );
		expect( part( 'offline' ).hidden ).toBe( false );
		answers.push( reply( 404, null ) );
		await follow.poll();
		[ 'ticket', 'calling', 'offline', 'unreachable', 'stale', 'boot' ].forEach( ( name ) => {
			expect( part( name ).hidden ).toBe( true, name );
		} );
		expect( part( 'gone' ).hidden ).toBe( false );
		follow.draw( state() );
		expect( part( 'gone' ).hidden ).toBe( true );

		document.body.innerHTML = MARKUP;
		const other = setup();
		answers.push( new Error( 'x' ), new Error( 'x' ), new Error( 'x' ), reply( 404, null ) );
		for ( let i = 0; i < OFFLINE_AFTER; i++ ) {
			await other.poll();
		}
		expect( part( 'unreachable' ).hidden ).toBe( false );
		await other.poll();
		expect( part( 'unreachable' ).hidden ).toBe( true );
	} );

	it( 'draws an answer with its optional values missing as empty, not as a placeholder', () => {
		const follow = setup();
		follow.draw( { status: 'waiting', ahead: 2 } );
		expect( part( 'location' ).textContent ).toBe( '' );
		expect( part( 'code' ).textContent ).toBe( '' );
		expect( part( 'estimate' ).textContent ).toBe( 'There is no estimate yet.' );
		expect( part( 'sector' ).textContent ).toBe( '' );
		expect( part( 'place' ).textContent ).toBe( '' );
		expect( part( 'forwarded-to' ).textContent ).toBe( '' );
		expect( part( 'forwarded-place' ).textContent ).toBe( '' );
		expect( part( 'calls' ).textContent ).toBe( '' );
	} );

	it( 'words a carry to tomorrow without an opening time as such', () => {
		const follow = setup();
		follow.draw( state( { carried: true, day: '2026-12-29', tomorrow: true } ) );
		expect( part( 'carried-note' ).textContent ).toBe( 'Today\'s service ended before your turn. It moved to tomorrow: called from .' );
	} );

	it( 'skips the carry note, the forward lines and the call list on a page that lacks one of their parts', () => {
		[ 'carried-day', 'carried-note', 'carried-pause', 'forwarded-to', 'call' ].forEach( ( name ) => {
			document.body.innerHTML = MARKUP;
			part( name ).remove();
			const follow = setup();
			expect( () => follow.draw( state( { carried: true, day: '2026-12-29', tomorrow: true, opens: '08:00', resume: 1, from: 'Desk', sector: 'Hall', calling: [ { code: 'B1', counter: 'D', queue: 'Q' } ] } ) ) ).not.toThrow();
			expect( part( 'carried' ).hidden ).toBe( name.startsWith( 'carried' ), name );
		} );
	} );

	it( 'hides the offline notice once the ticket is finished', () => {
		const follow = setup();
		win.navigator.onLine = false;
		follow.draw( state() );
		listeners.offline = null;
		follow.start();
		expect( part( 'offline' ).hidden ).toBe( false, 'Said at once, before the first answer.' );
		follow.draw( state( { status: 'done' } ) );
		expect( part( 'offline' ).hidden ).toBe( true );
		expect( part( 'stale' ).hidden ).toBe( true );
	} );

	it( 'asks uncached, keeps no ETag the answer did not give, and recovers on a full answer too', async () => {
		const follow = setup();
		answers.push( new Error( 'x' ), new Error( 'x' ), new Error( 'x' ), reply( 200, state(), '' ) );
		await follow.poll();
		await follow.poll();
		await follow.poll();
		expect( part( 'unreachable' ).hidden ).toBe( false );
		await follow.poll();
		expect( part( 'unreachable' ).hidden ).toBe( true );
		answers.push( reply( 304, null ) );
		await follow.poll();
		const init = win.fetch.mock.calls[ 4 ][ 1 ];
		expect( init.cache ).toBe( 'no-store' );
		expect( init.headers ).toEqual( { 'X-WaitCast-Ticket': TOKEN } );
	} );

	it( 'reads the signal a 304 names, so the next beat reads it before the route', async () => {
		const signal = { [ SIGNAL_HEADER ]: 'https://example.org/signal/x.txt', [ HEARTBEAT_HEADER ]: '300' };
		const follow = setup();
		answers.push( reply( 200, state(), '"v1"' ), reply( 304, null, '', signal ) );
		await follow.poll();
		await follow.poll();
		answers.push( { ok: true, status: 200, text: () => Promise.resolve( '100' ) } );
		follow.beat();
		await vi.advanceTimersByTimeAsync( 0 );
		expect( win.fetch.mock.calls[ 2 ][ 0 ] ).toMatch( /^https:\/\/example\.org\/signal\/x\.txt/ );
	} );

	it( 'keeps one timer: a poll, a return to sight or coming online drops the one already set', async () => {
		const follow = setup();
		answers.push( reply( 200, state(), '"v1"' ) );
		await follow.start();
		answers.push( reply( 304, null ) );
		await follow.poll();
		answers.push( reply( 304, null ), reply( 304, null ) );
		await vi.advanceTimersByTimeAsync( POLL_EVERY );
		expect( routes() ).toBe( 3, 'One beat, not two.' );

		document.dispatchEvent( new Event( 'visibilitychange' ) );
		expect( routes() ).toBe( 4 );
		await vi.advanceTimersByTimeAsync( POLL_EVERY );
		expect( routes() ).toBe( 4, 'The answer is still pending: the old timer asked nothing.' );

		answers.length = 0;
		document.body.innerHTML = MARKUP;
		const other = setup();
		answers.push( reply( 200, state(), '"v1"' ) );
		await other.start();
		listeners.online();
		expect( routes() ).toBe( 2 );
		await vi.advanceTimersByTimeAsync( POLL_EVERY );
		expect( routes() ).toBe( 2 );
	} );
} );
