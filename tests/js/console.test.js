import { describe, it, expect, beforeEach, vi } from 'vitest';
import { createRequire } from 'node:module';

const require = createRequire( import.meta.url );
const { createConsole, format, rule, duration, timeOf, boot } = require( '../../assets/js/console.js' );

const STRINGS = {
	calledAt: 'Called at %s',
	serving: '%s in service',
	issuedAt: 'issued at %1$s (waited %2$s)',
	waitingFor: 'waiting %s',
	lastFinished: 'Last: %1$s finished at %2$s',
	lastAbsent: 'Last: %1$s absent at %2$s',
	counts: '%1$d general · %2$d priority',
	openDesks: 'Open desks: %d',
	ruleAlways: 'Rule: priority first',
	ruleRatio: 'Rule: one priority after every %d general',
	ruleMixed: 'Rule: set per queue',
	minutes: '%d min',
	hours: '%1$d h %2$02d',
	lessMinute: 'under 1 min',
	none: '—',
	priority: 'Priority',
	forwarded: 'Forwarded',
	taken: 'In use',
	closed: 'Closed now',
	closedUntil: 'Closed now · reopens %s',
	sessionUntil: 'Session until %s',
	issued: 'Ticket %s issued.',
	failed: 'The site did not answer.',
	signedOut: 'Your session has ended.',
	notifyTitle: 'Ticket %s is waiting',
	paused: 'Paused',
	pausedSince: 'Since %1$s (%2$s)',
	pausedDesk: 'Left %s free',
	absentAt: 'Absent at %s',
	noReturnLeft: 'No return left',
	oneReturn: '1 return left',
	returnsLeft: '%d returns left',
	backNext: 'Back in the queue: next',
	backOne: 'Back in the queue: after 1 call',
	backAfter: 'Back in the queue: after %d calls',
	absentCount: '%d today',
};

const CONFIG = { root: 'https://example.test/wp-json/waitcast/v1/console', nonce: 'fake-nonce', logout: 'https://example.test/logout', locale: 'pt-BR', timezone: 'UTC', poll: 10, strings: STRINGS };

// The parts of templates/console.php the script reads.
const MARKUP = `
<div data-wc-console="root">
	<div data-wc-console="notice" hidden><span data-wc-console="notice-text"></span><a data-wc-console="notice-link" href="" hidden>Sign in again</a></div>
	<p data-wc-screen="loading">Loading</p>
	<section data-wc-screen="choose" hidden><div data-wc-console="desks"></div><p data-wc-console="no-desks" hidden>None</p></section>
	<section data-wc-screen="paused" hidden>
		<p data-wc-field="pause-reason"></p><p data-wc-field="pause-since"></p><p data-wc-console="pause-taken" hidden></p>
		<button type="button" data-wc-action="resume">Resume</button>
	</section>
	<section data-wc-screen="work" hidden>
		<span data-wc-field="desk"></span><span data-wc-field="location"></span><span data-wc-field="session" hidden></span>
		<button type="button" data-wc-action="pause-open" aria-expanded="false">Pause</button>
		<div data-wc-console="pause" hidden><div data-wc-console="reasons"></div><button type="button" data-wc-action="pause-close">Cancel</button></div>
		<button type="button" data-wc-action="end">End shift</button>
		<div data-wc-state="free" hidden>
			<span data-wc-field="last"></span>
			<button type="button" data-wc-action="call">Call next</button>
			<div data-wc-console="next" hidden><span data-wc-field="next-code"></span><span data-wc-field="next-text"></span><span data-wc-field="next-wait"></span></div>
			<p data-wc-console="empty" hidden></p>
		</div>
		<div data-wc-state="serving" hidden>
			<span data-wc-field="called"></span>
			<span data-wc-field="code"></span><span data-wc-field="name"></span><span data-wc-field="detail"></span>
			<button type="button" data-wc-action="finish">Finish</button>
			<button type="button" data-wc-action="recall">Call again</button>
			<button type="button" data-wc-action="forward-open" aria-expanded="false">Forward…</button>
			<button type="button" data-wc-action="absent">Absent</button>
			<div data-wc-console="forward" hidden><select data-wc-console="forward-to"></select><button type="button" data-wc-action="forward">Forward</button><button type="button" data-wc-action="forward-close">Cancel</button></div>
			<div data-wc-console="absent-confirm" hidden><button type="button" data-wc-action="absent-confirm">Mark absent</button><button type="button" data-wc-action="absent-cancel">Cancel</button></div>
		</div>
		<strong data-wc-field="finished"></strong><strong data-wc-field="absent"></strong><strong data-wc-field="wait-mean"></strong><strong data-wc-field="service-mean"></strong>
		<button type="button" data-wc-action="issue-open" aria-expanded="false">Issue ticket</button>
		<form data-wc-console="issue" hidden>
			<select name="service" data-wc-console="issue-service"></select>
			<input type="radio" name="type" value="general" checked><input type="radio" name="type" value="priority">
			<input type="text" name="name">
			<button type="submit">Issue</button>
			<button type="button" data-wc-action="issue-close">Cancel</button>
		</form>
		<p data-wc-console="issued" hidden></p>
		<figure data-wc-console="follow" hidden><div data-wc-console="follow-code"></div></figure>
		<span data-wc-field="counts"></span><ol data-wc-console="queue"></ol><p data-wc-field="open-desks"></p>
		<div data-wc-console="absent" hidden><span data-wc-field="absent-count"></span><ol data-wc-console="absent-list"></ol><p data-wc-console="absent-empty" hidden></p></div>
	</section>
	<template data-wc-console="desk-template"><button type="button"><span data-wc-field="label"></span><span data-wc-field="where"></span></button></template>
	<template data-wc-console="queue-template"><li><span data-wc-field="code"></span><span data-wc-field="service"></span><span data-wc-field="name"></span><span data-wc-field="wait"></span></li></template>
	<template data-wc-console="absent-template"><li><span data-wc-field="code"></span><span data-wc-field="service"></span><span data-wc-field="name"></span><span data-wc-field="when"></span><span data-wc-field="why" hidden></span><button type="button" data-wc-return hidden>Return to queue</button></li></template>
	<template data-wc-console="priority-icon"><svg class="wc-console-priority"></svg></template>
</div>`;

const NOW = 1_700_000_000;

function ticket( extra = {} ) {
	return { id: 7, code: 'G004', priority: false, name: 'Maria S. O.', service: 'Enrolment', forwarded: false, issued_at: NOW - 900, called_at: null, recalled_at: null, ...extra };
}

function state( extra = {} ) {
	return {
		now: NOW,
		day: '2023-11-14',
		desk: { id: 3, label: 'Desk 1', location_id: 1, location: 'Reception', open: true, taken: false },
		desks: [],
		serving: null,
		next: ticket(),
		queue: [ ticket(), ticket( { id: 8, code: 'P002', priority: true, name: '', issued_at: NOW - 120 } ) ],
		last: { code: 'G003', absent: false, called_at: NOW - 600, finished_at: NOW - 300 },
		waiting: { total: 7, priority: 2 },
		figures: { finished: 12, absent: 1, wait_mean: 420, service_mean: null },
		open_desks: 2,
		rule: { order: 'always', ratio: 0 },
		services: [ { id: 1, name: 'Enrolment' }, { id: 2, name: 'Documents' } ],
		pause: null,
		reasons: [ { id: 'break', label: 'Break' }, { id: 'lunch', label: 'Lunch' } ],
		absent: { mode: 'off', list: [] },
		...extra,
	};
}

function reply( status, body ) {
	return Promise.resolve( { ok: status >= 200 && status < 300, status, json: () => Promise.resolve( body ) } );
}

let root;
let fetch;
let location;
let app;
let clock;

function start( answers, config ) {
	fetch = vi.fn( () => answers.length > 1 ? answers.shift() : answers[ 0 ] );
	app = createConsole( { root, config: Object.assign( {}, CONFIG, config || {} ), fetch, now: () => clock, location } );
	return app;
}

function el( selector ) {
	return root.querySelector( selector );
}

function lastCall() {
	const [ url, options ] = fetch.mock.calls[ fetch.mock.calls.length - 1 ];
	return { url, options, body: options.body ? JSON.parse( options.body ) : null };
}

beforeEach( () => {
	document.body.innerHTML = MARKUP;
	root = document.querySelector( '[data-wc-console="root"]' );
	location = { href: 'https://example.test/console/', assign: vi.fn() };
	clock = NOW * 1000;
} );

describe( 'helpers', () => {
	it( 'fills placeholders, positional and padded', () => {
		expect( format( '%1$d h %2$02d', [ 1, 5 ] ) ).toBe( '1 h 05' );
		expect( format( 'Ticket %s issued.', [ 'G001' ] ) ).toBe( 'Ticket G001 issued.' );
		expect( format( '%d min', [ 'x' ] ) ).toBe( '0 min' );
	} );

	it( 'writes durations under a minute, in minutes and in hours', () => {
		expect( duration( 30, STRINGS ) ).toBe( 'under 1 min' );
		expect( duration( -5, STRINGS ) ).toBe( 'under 1 min' );
		expect( duration( 600, STRINGS ) ).toBe( '10 min' );
		expect( duration( 3900, STRINGS ) ).toBe( '1 h 05' );
	} );

	it( 'writes a time of day in the site timezone, and survives a bad one', () => {
		expect( timeOf( Date.UTC( 2023, 0, 1, 14, 5 ) / 1000, { locale: 'pt-BR', timezone: 'UTC' } ) ).toBe( '14:05' );
		expect( timeOf( NOW, { locale: 'pt-BR', timezone: 'Not/AZone' } ) ).toMatch( /\d{2}:\d{2}/ );
	} );
} );

describe( 'the console', () => {
	it( 'asks the state with the nonce and draws the free desk', async () => {
		start( [ reply( 200, state() ) ] );
		await app.refresh();
		const { url, options } = lastCall();
		expect( url ).toBe( CONFIG.root );
		expect( options.headers[ 'X-WP-Nonce' ] ).toBe( 'fake-nonce' );
		expect( options.credentials ).toBe( 'same-origin' );

		expect( el( '[data-wc-screen="work"]' ).hidden ).toBe( false );
		expect( el( '[data-wc-screen="loading"]' ).hidden ).toBe( true );
		expect( el( '[data-wc-field="desk"]' ).textContent ).toBe( 'Desk 1' );
		expect( el( '[data-wc-action="pause-open"]' ).disabled ).toBe( false );
		expect( el( '[data-wc-screen="paused"]' ).hidden ).toBe( true );
		expect( el( '[data-wc-state="free"]' ).hidden ).toBe( false );
		expect( el( '[data-wc-state="serving"]' ).hidden ).toBe( true );
		expect( el( '[data-wc-field="last"]' ).textContent ).toMatch( /^Last: G003 finished at \d{2}:\d{2}$/ );
		expect( el( '[data-wc-field="next-code"]' ).textContent ).toBe( 'G004' );
		expect( el( '[data-wc-field="next-text"]' ).textContent ).toBe( 'Maria S. O. · Enrolment' );
		expect( el( '[data-wc-field="next-wait"]' ).textContent ).toBe( 'waiting 15 min' );
		expect( el( '[data-wc-console="empty"]' ).hidden ).toBe( true );
		expect( el( '[data-wc-field="finished"]' ).textContent ).toBe( '12' );
		expect( el( '[data-wc-field="wait-mean"]' ).textContent ).toBe( '7 min' );
		expect( el( '[data-wc-field="service-mean"]' ).textContent ).toBe( '—' );
		expect( el( '[data-wc-field="counts"]' ).textContent ).toBe( '5 general · 2 priority' );
		expect( el( '[data-wc-field="open-desks"]' ).textContent ).toBe( 'Rule: priority first · Open desks: 2' );

		const items = root.querySelectorAll( '[data-wc-console="queue"] li' );
		expect( items ).toHaveLength( 2 );
		expect( items[ 1 ].querySelector( '.wc-console-priority' ) ).not.toBeNull();
		expect( items[ 1 ].querySelector( '.screen-reader-text' ).textContent ).toBe( 'Priority' );
		expect( items[ 1 ].querySelector( '[data-wc-field="wait"]' ).textContent ).toBe( '2 min' );
		expect( root.querySelectorAll( '[data-wc-console="issue-service"] option' ) ).toHaveLength( 2 );
	} );

	it( 'says when the session ends, and nothing when the state has no end', async () => {
		const end = Date.UTC( 2023, 10, 14, 23, 59, 59 ) / 1000;
		start( [ reply( 200, state( { session_until: end } ) ), reply( 200, state( { session_until: null } ) ) ] );
		await app.refresh();
		expect( el( '[data-wc-field="session"]' ).hidden ).toBe( false );
		expect( el( '[data-wc-field="session"]' ).textContent ).toBe( 'Session until 23:59' );
		await app.refresh();
		expect( el( '[data-wc-field="session"]' ).hidden ).toBe( true );
		expect( el( '[data-wc-field="session"]' ).textContent ).toBe( '' );
	} );

	it( 'keeps elapsed times on the server clock', async () => {
		clock = ( NOW - 3600 ) * 1000;
		start( [ reply( 200, state() ) ] );
		await app.refresh();
		expect( el( '[data-wc-field="next-wait"]' ).textContent ).toBe( 'waiting 15 min' );
		clock += 120_000;
		app.tick();
		expect( el( '[data-wc-field="next-wait"]' ).textContent ).toBe( 'waiting 17 min' );
	} );

	it( 'draws an empty queue', async () => {
		start( [ reply( 200, state( { next: null, queue: [], last: { code: 'G003', absent: true, called_at: NOW - 60, finished_at: null } } ) ) ] );
		await app.refresh();
		expect( el( '[data-wc-console="next"]' ).hidden ).toBe( true );
		expect( el( '[data-wc-console="empty"]' ).hidden ).toBe( false );
		expect( el( '[data-wc-field="last"]' ).textContent ).toMatch( /^Last: G003 absent at/ );
	} );

	it( 'offers the desks, the taken ones disabled, and takes the chosen one', async () => {
		const desks = [
			{ id: 3, label: 'Desk 1', location_id: 1, location: 'Reception', open: false, taken: false },
			{ id: 4, label: 'Desk 2', location_id: 1, location: 'Reception', open: true, taken: true },
		];
		start( [ reply( 200, state( { desk: null, desks } ) ), reply( 200, state() ) ] );
		await app.refresh();
		expect( el( '[data-wc-screen="choose"]' ).hidden ).toBe( false );
		const buttons = root.querySelectorAll( '[data-wc-desk]' );
		expect( buttons ).toHaveLength( 2 );
		expect( buttons[ 1 ].disabled ).toBe( true );
		expect( buttons[ 1 ].querySelector( '[data-wc-field="where"]' ).textContent ).toBe( 'Reception · In use' );
		expect( el( '[data-wc-console="no-desks"]' ).hidden ).toBe( true );

		buttons[ 1 ].click();
		expect( fetch ).toHaveBeenCalledTimes( 1 );
		buttons[ 0 ].querySelector( 'span' ).click();
		await vi.waitFor( () => expect( el( '[data-wc-screen="work"]' ).hidden ).toBe( false ) );
		expect( lastCall().url ).toBe( CONFIG.root + '/desk' );
		expect( lastCall().body ).toEqual( { desk: 3, app: false } );
	} );

	it( 'disables a desk of a closed location and says when it reopens', async () => {
		const desks = [
			{ id: 3, label: 'Desk 1', location_id: 1, location: 'Reception', open: false, taken: false, closed: true, reopens: 'tomorrow at 08:00' },
			{ id: 4, label: 'Desk 2', location_id: 1, location: 'Reception', open: false, taken: false, closed: true, reopens: '' },
			{ id: 5, label: 'Desk 3', location_id: 1, location: 'Reception', open: true, taken: true, closed: true, reopens: 'tomorrow at 08:00' },
			{ id: 6, label: 'Desk 4', location_id: 2, location: 'Annex', open: false, taken: false, closed: false, reopens: '' },
		];
		start( [ reply( 200, state( { desk: null, desks } ) ) ] );
		await app.refresh();
		const buttons = root.querySelectorAll( '[data-wc-desk]' );
		const where = ( i ) => buttons[ i ].querySelector( '[data-wc-field="where"]' ).textContent;
		expect( where( 0 ) ).toBe( 'Reception · Closed now · reopens tomorrow at 08:00' );
		expect( where( 1 ) ).toBe( 'Reception · Closed now' );
		expect( where( 2 ) ).toBe( 'Reception · In use' );
		expect( where( 3 ) ).toBe( 'Annex' );
		expect( [ ...buttons ].map( ( b ) => b.disabled ) ).toEqual( [ true, true, true, false ] );
		expect( [ ...buttons ].map( ( b ) => b.classList.contains( 'is-closed' ) ) ).toEqual( [ true, true, false, false ] );

		buttons[ 0 ].click();
		expect( fetch ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'says when no desk is set up', async () => {
		start( [ reply( 200, state( { desk: null, desks: [] } ) ) ] );
		await app.refresh();
		expect( el( '[data-wc-console="no-desks"]' ).hidden ).toBe( false );
	} );

	it( 'draws the ticket being served and acts on it', async () => {
		const serving = ticket( { priority: true, forwarded: true, called_at: NOW - 300, service: 'Documents' } );
		start( [ reply( 200, state( { serving } ) ) ] );
		await app.refresh();
		expect( el( '[data-wc-state="serving"]' ).hidden ).toBe( false );
		expect( el( '[data-wc-state="free"]' ).hidden ).toBe( true );
		expect( el( '[data-wc-field="code"]' ).textContent ).toBe( 'G004Priority' );
		expect( el( '[data-wc-field="code"] svg' ) ).not.toBeNull();
		expect( el( '[data-wc-field="detail"]' ).textContent ).toBe( 'Forwarded · Documents' );
		expect( el( '[data-wc-field="called"]' ).textContent ).toMatch( /^Called at \d{2}:\d{2} · 5 min in service · issued at \d{2}:\d{2} \(waited 10 min\)$/ );
		const choices = [ ...root.querySelectorAll( '[data-wc-console="forward-to"] option' ) ].map( ( o ) => o.textContent );
		expect( choices ).toEqual( [ 'Enrolment' ], 'The ticket\'s own service is not a destination.' );

		for ( const [ action, path ] of [ [ 'finish', '/finish' ], [ 'recall', '/recall' ], [ 'absent', '/absent' ] ] ) {
			await app.actions[ action ]();
			expect( lastCall().url ).toBe( CONFIG.root + path );
			expect( lastCall().options.method ).toBe( 'POST' );
			expect( lastCall().body ).toEqual( { ticket: 7 } );
		}
	} );

	it( 'opens the forward panel and forwards to the chosen service', async () => {
		const serving = ticket( { called_at: NOW - 30 } );
		start( [ reply( 200, state( { serving } ) ) ] );
		await app.refresh();
		el( '[data-wc-action="forward-open"]' ).click();
		expect( el( '[data-wc-console="forward"]' ).hidden ).toBe( false );
		expect( el( '[data-wc-action="forward-open"]' ).getAttribute( 'aria-expanded' ) ).toBe( 'true' );
		el( '[data-wc-console="forward-to"]' ).value = '2';
		await app.actions.forward();
		expect( lastCall().body ).toEqual( { ticket: 7, service: 2 } );
		expect( el( '[data-wc-console="forward"]' ).hidden ).toBe( true );

		el( '[data-wc-action="forward-open"]' ).click();
		el( '[data-wc-action="forward-close"]' ).click();
		expect( el( '[data-wc-console="forward"]' ).hidden ).toBe( true );
	} );

	it( 'pauses for a chosen reason, resumes and calls the next ticket (#202)', async () => {
		const pause = { reason: 'lunch', label: 'Lunch', since: NOW - 600, desk: 'Desk 1', back: true };
		start( [ reply( 200, state() ), reply( 200, state( { desk: null, pause } ) ), reply( 200, state() ) ] );
		await app.refresh();
		const open = el( '[data-wc-action="pause-open"]' );
		open.click();
		expect( el( '[data-wc-console="pause"]' ).hidden ).toBe( false );
		expect( open.getAttribute( 'aria-expanded' ) ).toBe( 'true' );
		const reasons = root.querySelectorAll( '[data-wc-reason]' );
		expect( [ ...reasons ].map( ( button ) => button.textContent ) ).toEqual( [ 'Break', 'Lunch' ] );
		el( '[data-wc-action="pause-close"]' ).click();
		expect( el( '[data-wc-console="pause"]' ).hidden ).toBe( true );

		open.click();
		reasons[ 1 ].click();
		await vi.waitFor( () => expect( lastCall().url ).toBe( CONFIG.root + '/pause' ) );
		expect( lastCall().body ).toEqual( { reason: 'lunch' } );
		await vi.waitFor( () => expect( el( '[data-wc-screen="paused"]' ).hidden ).toBe( false ) );
		expect( el( '[data-wc-screen="work"]' ).hidden ).toBe( true );
		expect( el( '[data-wc-field="pause-reason"]' ).textContent ).toBe( 'Lunch' );
		expect( el( '[data-wc-field="pause-since"]' ).textContent ).toMatch( /^Since \d{2}:\d{2} \(10 min\) · Left Desk 1 free$/ );
		expect( el( '[data-wc-console="pause-taken"]' ).hidden ).toBe( true );
		clock += 300_000;
		app.tick();
		expect( el( '[data-wc-field="pause-since"]' ).textContent ).toMatch( /\(15 min\)/ );

		el( '[data-wc-action="resume"]' ).click();
		await vi.waitFor( () => expect( lastCall().url ).toBe( CONFIG.root + '/resume' ) );
		await vi.waitFor( () => expect( el( '[data-wc-screen="work"]' ).hidden ).toBe( false ) );
		el( '[data-wc-action="call"]' ).click();
		await vi.waitFor( () => expect( lastCall().url ).toBe( CONFIG.root + '/call' ) );
	} );

	it( 'says when the desk was taken meanwhile, and names an old pause without a reason', async () => {
		start( [ reply( 200, state( { desk: null, pause: { reason: '', label: '', since: null, desk: '', back: false } } ) ) ] );
		await app.refresh();
		expect( el( '[data-wc-field="pause-reason"]' ).textContent ).toBe( 'Paused' );
		expect( el( '[data-wc-field="pause-since"]' ).textContent ).toBe( '' );
		expect( el( '[data-wc-console="pause-taken"]' ).hidden ).toBe( false );
	} );

	it( 'offers no pause while a ticket is served', async () => {
		start( [ reply( 200, state( { serving: ticket( { called_at: NOW - 60 } ) } ) ) ] );
		await app.refresh();
		expect( el( '[data-wc-action="pause-open"]' ).disabled ).toBe( true );
	} );

	it( 'polls quietly: no control disabled, nothing redrawn when only the clock moved (#142)', async () => {
		let resolve;
		start( [ reply( 200, state() ) ] );
		await app.refresh();
		const item = el( '[data-wc-console="queue"] li' );
		const option = el( '[data-wc-console="forward-to"]' ).innerHTML;
		fetch.mockImplementationOnce( () => new Promise( ( r ) => {
			resolve = r;
		} ) );
		const pending = app.refresh();
		expect( el( '[data-wc-action="call"]' ).disabled ).toBe( false );
		expect( root.classList.contains( 'is-busy' ) ).toBe( false );
		expect( await app.refresh() ).toBeNull();
		resolve( await reply( 200, state( { now: NOW + 10 } ) ) );
		await pending;
		expect( el( '[data-wc-console="queue"] li' ) ).toBe( item );
		expect( el( '[data-wc-console="forward-to"]' ).innerHTML ).toBe( option );
		fetch.mockImplementationOnce( () => reply( 200, state( { waiting: { total: 8, priority: 2 } } ) ) );
		await app.refresh();
		expect( el( '[data-wc-field="counts"]' ).textContent ).toContain( '6' );
	} );

	it( 'drops a poll answer that arrives while an action runs', async () => {
		let resolve;
		start( [ reply( 200, state() ) ] );
		await app.refresh();
		fetch.mockImplementationOnce( () => new Promise( ( r ) => {
			resolve = r;
		} ) );
		const poll = app.refresh();
		fetch.mockImplementationOnce( () => reply( 200, state( { serving: ticket( { called_at: NOW } ), next: null } ) ) );
		el( '[data-wc-action="call"]' ).click();
		resolve( await reply( 200, state() ) );
		expect( await poll ).toBeNull();
		await vi.waitFor( () => expect( el( '[data-wc-state="serving"]' ).hidden ).toBe( false ) );
	} );

	it( 'ignores a second action while one is on its way', async () => {
		let release;
		start( [ reply( 200, state() ) ] );
		await app.refresh();
		fetch.mockImplementationOnce( () => new Promise( ( resolve ) => {
			release = resolve;
		} ) );
		const first = app.actions.call();
		expect( el( '[data-wc-action="call"]' ).disabled ).toBe( true );
		expect( await app.actions.call() ).toBeNull();
		expect( fetch ).toHaveBeenCalledTimes( 2 );
		release( { ok: true, status: 200, json: () => Promise.resolve( state() ) } );
		await first;
		expect( el( '[data-wc-action="call"]' ).disabled ).toBe( false );
	} );

	it( 'shows the follow QR of a ticket issued here, until the next issue', async () => {
		start( [ reply( 200, state() ), reply( 201, { ...state(), issued: { code: 'P009', follow: 'https://example.org/waitcast/follow/#tok' } } ) ] );
		const qr = vi.fn( ( text, doc ) => doc.createElementNS( 'http://www.w3.org/2000/svg', 'svg' ) );
		window.WaitCast = { qr };
		try {
			await app.refresh();
			el( '[data-wc-action="issue-open"]' ).click();
			el( '[data-wc-console="issue-service"]' ).value = '2';
			el( '[data-wc-console="issue"]' ).dispatchEvent( new Event( 'submit', { cancelable: true } ) );
			await vi.waitFor( () => expect( el( '[data-wc-console="follow"]' ).hidden ).toBe( false ) );
			expect( qr ).toHaveBeenCalledWith( 'https://example.org/waitcast/follow/#tok', document );
			expect( el( '[data-wc-console="follow-code"]' ).querySelectorAll( 'svg' ) ).toHaveLength( 1 );

			el( '[data-wc-action="issue-open"]' ).click();
			expect( el( '[data-wc-console="follow"]' ).hidden ).toBe( true );
			expect( el( '[data-wc-console="follow-code"]' ).childNodes ).toHaveLength( 0 );
		} finally {
			delete window.WaitCast;
		}
	} );

	it( 'issues a ticket from the form and says its code', async () => {
		start( [ reply( 200, state() ), reply( 201, { ...state(), issued: { code: 'P009' } } ) ] );
		await app.refresh();
		el( '[data-wc-action="issue-open"]' ).click();
		expect( el( '[data-wc-console="issue"]' ).hidden ).toBe( false );
		el( '[data-wc-console="issue-service"]' ).value = '2';
		root.querySelector( 'input[value="priority"]' ).checked = true;
		root.querySelector( 'input[name="name"]' ).value = 'Ana Souza';
		el( '[data-wc-console="issue"]' ).dispatchEvent( new Event( 'submit', { cancelable: true } ) );
		await vi.waitFor( () => expect( el( '[data-wc-console="issued"]' ).hidden ).toBe( false ) );
		expect( lastCall().url ).toBe( CONFIG.root + '/tickets' );
		expect( lastCall().body ).toEqual( { service: 2, type: 'priority', name: 'Ana Souza' } );
		expect( el( '[data-wc-console="issued"]' ).textContent ).toBe( 'Ticket P009 issued.' );
		expect( el( '[data-wc-console="issue"]' ).hidden ).toBe( true );
		expect( root.querySelector( 'input[name="name"]' ).value ).toBe( '' );

		el( '[data-wc-action="issue-open"]' ).click();
		expect( el( '[data-wc-console="issued"]' ).hidden ).toBe( true );
		el( '[data-wc-action="issue-close"]' ).click();
		expect( el( '[data-wc-console="issue"]' ).hidden ).toBe( true );
	} );

	it( 'keeps the form open and shows the reason when issuing is refused', async () => {
		start( [ reply( 200, state() ), reply( 409, { code: 'waitcast_duplicate', message: 'Already issued.' } ) ] );
		await app.refresh();
		el( '[data-wc-action="issue-open"]' ).click();
		expect( await app.issue() ).toBeNull();
		expect( el( '[data-wc-console="notice"]' ).hidden ).toBe( false );
		expect( el( '[data-wc-console="notice-text"]' ).textContent ).toBe( 'Already issued.' );
		expect( el( '[data-wc-console="notice-link"]' ).hidden ).toBe( true );
		expect( el( '[data-wc-console="issue"]' ).hidden ).toBe( false );
	} );

	it( 'says the session ended on a 401 or 403, with a way back', async () => {
		start( [ reply( 403, { code: 'rest_forbidden', message: 'Forbidden' } ) ] );
		await app.refresh();
		expect( el( '[data-wc-console="notice-text"]' ).textContent ).toBe( 'Your session has ended.' );
		expect( el( '[data-wc-console="notice-link"]' ).hidden ).toBe( false );
		expect( el( '[data-wc-console="notice-link"]' ).getAttribute( 'href' ) ).toBe( location.href );
	} );

	it( 'says the site did not answer when the network fails or the answer is not JSON', async () => {
		start( [ Promise.reject( new TypeError( 'offline' ) ) ] );
		await app.refresh();
		expect( el( '[data-wc-console="notice-text"]' ).textContent ).toBe( 'The site did not answer.' );

		fetch.mockImplementationOnce( () => Promise.resolve( { ok: false, status: 500, json: () => Promise.reject( new SyntaxError( 'html' ) ) } ) );
		await app.refresh();
		expect( el( '[data-wc-console="notice-text"]' ).textContent ).toBe( 'The site did not answer.' );

		fetch.mockImplementationOnce( () => reply( 200, state() ) );
		await app.refresh();
		expect( el( '[data-wc-console="notice"]' ).hidden ).toBe( true );
	} );

	it( 'ends the shift by releasing the desk, then signs out', async () => {
		start( [ reply( 200, state() ), reply( 200, state( { desk: null } ) ) ] );
		await app.refresh();
		await app.actions.end();
		expect( lastCall().url ).toBe( CONFIG.root + '/release' );
		expect( location.assign ).toHaveBeenCalledWith( CONFIG.logout );
	} );

	it( 'inside the app, releases the desk and keeps the sign-in', async () => {
		const desks = [ { id: 3, label: 'Desk 3', location: 'Reception', taken: false } ];
		start( [ reply( 200, state( { desk: null, desks } ) ), reply( 200, state() ), reply( 200, state( { desk: null, desks } ) ) ], { app: true, logout: '' } );
		await app.refresh();
		el( '[data-wc-desk]' ).click();
		await vi.waitFor( () => expect( el( '[data-wc-screen="work"]' ).hidden ).toBe( false ) );
		expect( lastCall().body.app ).toBe( true );

		await app.actions.end();
		expect( lastCall().url ).toBe( CONFIG.root + '/release' );
		expect( location.assign ).not.toHaveBeenCalled();
		expect( el( '[data-wc-screen="choose"]' ).hidden ).toBe( false );
	} );

	it( 'does not sign out when the release fails', async () => {
		start( [ reply( 200, state() ), reply( 409, { code: 'waitcast_desk_busy', message: 'Finish the current ticket first.' } ) ] );
		await app.refresh();
		await app.actions.end();
		expect( location.assign ).not.toHaveBeenCalled();
		expect( el( '[data-wc-console="notice-text"]' ).textContent ).toBe( 'Finish the current ticket first.' );
	} );
} );

describe( 'absent tickets (#346)', () => {
	function item( extra = {} ) {
		return { id: 21, code: 'G002', priority: false, name: 'Ana S.', service: 'Enrolment', state: 'absent', absent_at: NOW - 300, returns_left: 1, ahead: 0, can_return: true, reason: '', ...extra };
	}

	it( 'shows no Absent list while the location keeps it off', async () => {
		start( [ reply( 200, state() ) ] );
		await app.refresh();
		expect( el( '[data-wc-console="absent"]' ).hidden ).toBe( true );
	} );

	it( 'lists the day\'s absent tickets read only in See mode', async () => {
		start( [ reply( 200, state( { absent: { mode: 'see', list: [ item( { can_return: false, returns_left: 0 } ) ] } } ) ) ] );
		await app.refresh();
		expect( el( '[data-wc-console="absent"]' ).hidden ).toBe( false );
		const row = el( '[data-wc-console="absent-list"] li' );
		expect( row.querySelector( '[data-wc-field="code"]' ).textContent ).toBe( 'G002' );
		expect( row.querySelector( '[data-wc-field="name"]' ).textContent ).toBe( 'Ana S.' );
		expect( row.querySelector( '[data-wc-field="when"]' ).textContent ).toMatch( /^Absent at \d{2}:\d{2}$/ );
		expect( row.querySelector( '[data-wc-return]' ).hidden ).toBe( true );
		expect( el( '[data-wc-field="absent-count"]' ).textContent ).toBe( '1 today' );
		expect( el( '[data-wc-console="absent-empty"]' ).hidden ).toBe( true );
	} );

	it( 'returns a ticket to the queue and says where it went back', async () => {
		const returned = [ item( { state: 'returned', ahead: 1, can_return: false } ), item( { id: 22, code: 'G003', state: 'returned', ahead: 0, can_return: false } ), item( { id: 23, code: 'G005', state: 'returned', ahead: 3, can_return: false } ) ];
		start( [ reply( 200, state( { absent: { mode: 'return', list: [ item( { returns_left: 2 } ), item( { id: 24, returns_left: 0, can_return: false, reason: 'This ticket has no return left.' } ), item( { id: 25, can_return: false, reason: 'The time to return this ticket is over.' } ) ] } } ) ), reply( 200, state( { absent: { mode: 'return', list: returned } } ) ) ] );
		await app.refresh();
		const rows = root.querySelectorAll( '[data-wc-console="absent-list"] li' );
		expect( rows[ 0 ].querySelector( '[data-wc-field="when"]' ).textContent ).toMatch( / · 2 returns left$/ );
		expect( rows[ 1 ].querySelector( '[data-wc-field="when"]' ).textContent ).toMatch( / · No return left$/ );
		expect( rows[ 1 ].querySelector( '[data-wc-field="why"]' ).hidden ).toBe( true, 'No return left already says it.' );
		expect( rows[ 2 ].querySelector( '[data-wc-field="when"]' ).textContent ).toMatch( / · 1 return left$/ );
		expect( rows[ 2 ].querySelector( '[data-wc-field="why"]' ).hidden ).toBe( false );
		expect( rows[ 2 ].querySelector( '[data-wc-return]' ).hidden ).toBe( true );

		const button = rows[ 0 ].querySelector( '[data-wc-return]' );
		expect( button.hidden ).toBe( false );
		button.click();
		await vi.waitFor( () => expect( lastCall().url ).toBe( CONFIG.root + '/return' ) );
		expect( lastCall().options.method ).toBe( 'POST' );
		expect( lastCall().body ).toEqual( { ticket: 21 } );
		await vi.waitFor( () => expect( root.querySelectorAll( '[data-wc-console="absent-list"] li' ) ).toHaveLength( 3 ) );
		await vi.waitFor( () => expect( el( '[data-wc-console="absent-list"] li [data-wc-field="when"]' ).textContent ).toBe( 'Back in the queue: after 1 call' ) );
		const texts = [ ...root.querySelectorAll( '[data-wc-console="absent-list"] [data-wc-field="when"]' ) ].map( ( when ) => when.textContent );
		expect( texts ).toEqual( [ 'Back in the queue: after 1 call', 'Back in the queue: next', 'Back in the queue: after 3 calls' ] );
		expect( el( '[data-wc-field="absent-count"]' ).textContent ).toBe( '0 today' );
	} );

	it( 'says when nothing was marked absent', async () => {
		start( [ reply( 200, state( { absent: { mode: 'return', list: [] } } ) ) ] );
		await app.refresh();
		expect( el( '[data-wc-console="absent-empty"]' ).hidden ).toBe( false );
	} );

	it( 'asks before a final absence, and marks it only on confirmation', async () => {
		const serving = ticket( { called_at: NOW - 30, returns_left: 0, final_absence: true } );
		start( [ reply( 200, state( { serving } ) ), reply( 200, state() ) ] );
		await app.refresh();
		const confirm = el( '[data-wc-console="absent-confirm"]' );
		await app.actions.absent();
		expect( confirm.hidden ).toBe( false );
		expect( fetch ).toHaveBeenCalledTimes( 1 );

		el( '[data-wc-action="absent-cancel"]' ).click();
		expect( confirm.hidden ).toBe( true );
		expect( fetch ).toHaveBeenCalledTimes( 1 );

		el( '[data-wc-action="absent"]' ).click();
		expect( confirm.hidden ).toBe( false );
		el( '[data-wc-action="absent-confirm"]' ).click();
		await vi.waitFor( () => expect( lastCall().url ).toBe( CONFIG.root + '/absent' ) );
		expect( lastCall().body ).toEqual( { ticket: 7 } );
		expect( confirm.hidden ).toBe( true );
	} );

	it( 'marks a ticket with returns left absent at once', async () => {
		const serving = ticket( { called_at: NOW - 30, returns_left: 1, final_absence: false } );
		start( [ reply( 200, state( { serving } ) ) ] );
		await app.refresh();
		await app.actions.absent();
		expect( lastCall().url ).toBe( CONFIG.root + '/absent' );
		expect( el( '[data-wc-console="absent-confirm"]' ).hidden ).toBe( true );
	} );
} );

describe( 'boot', () => {
	it( 'returns null without the console on the page', () => {
		document.body.innerHTML = '';
		expect( boot( window ) ).toBeNull();
	} );

	it( 'asks at once, again on each poll while visible and on return', async () => {
		vi.useFakeTimers();
		const win = {
			document,
			location,
			waitcastConsole: { ...CONFIG, poll: 5 },
			fetch: vi.fn( () => reply( 200, state() ) ),
			setInterval: ( fn, ms ) => setInterval( fn, ms ),
		};
		const started = boot( win );
		expect( started ).not.toBeNull();
		expect( win.fetch ).toHaveBeenCalledTimes( 1 );
		await vi.advanceTimersByTimeAsync( 5000 );
		expect( win.fetch ).toHaveBeenCalledTimes( 2 );
		document.dispatchEvent( new Event( 'visibilitychange' ) );
		await vi.advanceTimersByTimeAsync( 0 );
		expect( win.fetch ).toHaveBeenCalledTimes( 3 );
		vi.useRealTimers();
	} );
} );

describe( 'notification out of sight (#74)', () => {
	function withDevice( hidden, answers ) {
		const device = { notify: vi.fn( () => Promise.resolve( { ok: true } ) ), supports: vi.fn( () => true ) };
		fetch = vi.fn( () => answers.shift() );
		app = createConsole( { root, config: CONFIG, fetch, now: () => clock, location, device, hidden: () => hidden } );
		return device;
	}

	it( 'tells an operator out of sight that a ticket reached an empty queue', async () => {
		const device = withDevice( true, [ reply( 200, state( { next: null, queue: [] } ) ), reply( 200, state() ) ] );
		await app.refresh();
		expect( device.notify ).not.toHaveBeenCalled();
		await app.refresh();
		expect( device.notify ).toHaveBeenCalledWith( { title: 'Ticket G004 is waiting', body: 'Enrolment', tag: 'waitcast-console', url: location.href } );
		expect( JSON.stringify( device.notify.mock.calls ) ).not.toContain( 'Maria' );
	} );

	it( 'stays quiet while visible, while serving, when the queue had a ticket, and on the first answer', async () => {
		let device = withDevice( false, [ reply( 200, state( { next: null } ) ), reply( 200, state() ) ] );
		await app.refresh();
		await app.refresh();
		expect( device.notify ).not.toHaveBeenCalled();

		device = withDevice( true, [ reply( 200, state( { next: null } ) ), reply( 200, state( { serving: ticket( { id: 9, called_at: NOW } ) } ) ) ] );
		await app.refresh();
		await app.refresh();
		expect( device.notify ).not.toHaveBeenCalled();

		device = withDevice( true, [ reply( 200, state() ), reply( 200, state( { next: ticket( { id: 10, code: 'G005' } ) } ) ) ] );
		await app.refresh();
		await app.refresh();
		expect( device.notify ).not.toHaveBeenCalled();

		device = withDevice( true, [ reply( 200, state( { desk: null, next: null } ) ), reply( 200, state() ) ] );
		await app.refresh();
		await app.refresh();
		expect( device.notify ).not.toHaveBeenCalled();
	} );

	it( 'does nothing without the device library or after a failed answer', async () => {
		fetch = vi.fn().mockReturnValueOnce( reply( 200, state( { next: null } ) ) ).mockReturnValueOnce( reply( 500, { message: 'x' } ) ).mockReturnValue( reply( 200, state() ) );
		app = createConsole( { root, config: CONFIG, fetch, now: () => clock, location, device: { notify: 'no' }, hidden: () => true } );
		await app.refresh();
		await app.refresh();
		await app.refresh();
		expect( app.notifies() ).toBe( false );
	} );

	it( 'says whether it can notify: the library supports it and a desk is held', async () => {
		const device = withDevice( true, [ reply( 200, state( { desk: null } ) ), reply( 200, state() ) ] );
		expect( app.notifies() ).toBe( false );
		await app.refresh();
		expect( app.notifies() ).toBe( false );
		await app.refresh();
		expect( app.notifies() ).toBe( true );
		device.supports.mockReturnValue( false );
		expect( app.notifies() ).toBe( false );
	} );

	it( 'keeps asking out of sight, every 30 s, only when it can notify', async () => {
		vi.useFakeTimers();
		const win = {
			document,
			location,
			waitcastConsole: { ...CONFIG, poll: 5 },
			fetch: vi.fn( () => reply( 200, state() ) ),
			setInterval: ( fn, ms ) => setInterval( fn, ms ),
			SitePwa: { notify: vi.fn(), supports: () => true },
		};
		Object.defineProperty( document, 'hidden', { configurable: true, get: () => true } );
		boot( win );
		await vi.advanceTimersByTimeAsync( 0 );
		expect( win.fetch ).toHaveBeenCalledTimes( 1 );
		await vi.advanceTimersByTimeAsync( 30000 );
		expect( win.fetch ).toHaveBeenCalledTimes( 2 );
		win.SitePwa = null;
		await vi.advanceTimersByTimeAsync( 30000 );
		expect( win.fetch ).toHaveBeenCalledTimes( 2 );
		delete document.hidden;
		vi.useRealTimers();
	} );
} );

describe( 'the calling rule', () => {
	it( 'says priority first, a ratio, a mix, or nothing', () => {
		expect( rule( { order: 'always', ratio: 0 }, STRINGS ) ).toBe( 'Rule: priority first' );
		expect( rule( { order: 'ratio', ratio: 3 }, STRINGS ) ).toBe( 'Rule: one priority after every 3 general' );
		expect( rule( { order: 'mixed', ratio: 0 }, STRINGS ) ).toBe( 'Rule: set per queue' );
		expect( rule( null, STRINGS ) ).toBe( '' );
	} );
} );
