import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest';
import { createRequire } from 'node:module';
import { readFileSync } from 'node:fs';
import { runInThisContext } from 'node:vm';

const require = createRequire( import.meta.url );
const { createConsole, rule, duration, timeOf, boot, counted, SIGNAL_EVERY, WAKE_FOR, WAKE_NOTES } = require( '../../assets/js/console.js' );
const panelVoice = require( '../../assets/js/panel-voice.js' );

const STRINGS = {
	calledAt: 'Called at %s',
	serving: '%s in service',
	issuedAt: 'issued at %1$s (waited %2$s)',
	waitingFor: 'waiting %s',
	lastFinished: 'Last: %1$s finished at %2$s',
	lastAbsent: 'Last: %1$s absent at %2$s',
	countsGeneral: '%d general',
	countsLevel: '%1$d %2$s',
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
	forwardedFor: 'Forwarded: %s',
	noReason: 'No reason',
	forwardedTo: '%1$s forwarded to %2$s.',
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
	returnedMax: 'Already returned the maximum allowed',
	oneReturn: '1 return left',
	returnsLeft: '%d returns left',
	backNext: 'Back in the queue: next',
	backOne: 'Back in the queue: 1 ticket ahead',
	backAfter: 'Back in the queue: %d tickets ahead',
	closeDone: 'The day is already closed',
	closeQueueTitle: 'Close the queue\'s day',
	closeLocationTitle: 'Close the location\'s day',
	dayClosed: 'Location\'s day closed',
	queueClosed: 'Day of the queue %s closed',
	queuesClosed: 'The day of the queue %s is closed',
	queuesOpen: 'This desk still calls %s.',
	queuesNoneOpen: 'Every queue of this desk is closed for the day.',
	waitingNone: 'No ticket waiting',
	waitingOne: '1 ticket waiting',
	waitingMany: '%d tickets waiting',
	desksNone: 'No other desk open',
	desksOne: '1 desk still open',
	desksMany: '%d desks still open',
	undoLeft: '%d s left to undo',
	returnLate: 'The time to return this ticket is over.',
	returnedBack: 'returned · back %s',
	ordinalOne: '%dst',
	ordinalTwo: '%dnd',
	ordinalFew: '%drd',
	ordinalOther: '%dth',
	kindGeneral: 'General service',
	kindCurrent: '%s (current kind)',
	reclassifyHint: 'The ticket goes back to the queue with the kind chosen, in its place from %s. Its code stays.',
	reclassified: '%1$s went back to the queue as %2$s, in its place from %3$s.',
	pageRange: '%1$d–%2$d of %3$d',
};

const CONFIG = { root: 'https://example.test/wp-json/waitcast/v1/console', nonce: 'fake-nonce', logout: 'https://example.test/logout', locale: 'pt-BR', timezone: 'UTC', poll: 10, strings: STRINGS };

// A list's pager, as templates/console.php prints it (#534).
function pagerMarkup( list ) {
	return `<nav data-wc-pager="${ list }" hidden><button type="button" data-wc-page="${ list }" data-wc-step="-1">Previous</button><span data-wc-field="range"></span><button type="button" data-wc-page="${ list }" data-wc-step="1">Next</button></nav>`;
}

// The parts of templates/console.php the script reads.
const MARKUP = `
<div data-wc-console="root">
	<div data-wc-console="notice" hidden><span data-wc-console="notice-text"></span><a data-wc-console="notice-link" href="" hidden>Sign in again</a></div>
	<p data-wc-screen="loading">Loading</p>
	<section data-wc-screen="choose" hidden><p data-wc-console="released" hidden></p><div data-wc-console="desks"></div><p data-wc-console="no-desks" hidden>None</p></section>
	<section data-wc-screen="paused" hidden>
		<p data-wc-field="pause-reason"></p><p data-wc-field="pause-since"></p><p data-wc-console="pause-taken" hidden></p>
		<button type="button" data-wc-action="resume">Resume</button>
	</section>
	<section data-wc-screen="work" hidden>
		<span data-wc-field="desk"></span><span data-wc-field="location"></span><span data-wc-field="session" hidden></span>
		<button type="button" data-wc-action="pause-open" aria-expanded="false">Pause</button>
		<div data-wc-console="pause" hidden><div data-wc-console="reasons"></div><button type="button" data-wc-action="pause-close">Cancel</button></div>
		<span data-wc-console="close-entry" data-wc-close-scope="queue" hidden><button type="button" data-wc-action="close-open" data-wc-close-scope="queue"><span data-wc-field="close-queue-label">Close the queue's day</span></button><span data-wc-field="close-why" hidden></span></span>
		<span data-wc-console="close-entry" data-wc-close-scope="location" hidden><button type="button" data-wc-action="close-open" data-wc-close-scope="location">Close the location's day</button><span data-wc-field="close-location-why" hidden></span></span>
		<button type="button" data-wc-action="end">End shift</button>
		<div data-wc-console="close-pending" hidden><span data-wc-field="close-pending-text"></span><span data-wc-field="close-left"></span><button type="button" data-wc-action="close-undo" hidden>Undo</button></div>
		<div data-wc-state="closed" hidden>The day is closed at this location</div>
		<div data-wc-state="queues-closed" hidden><span data-wc-field="queues-closed"></span><p data-wc-field="queues-open"></p></div>
		<div data-wc-state="free" hidden>
			<div data-wc-console="wake" hidden><strong>Attention</strong><span data-wc-console="wake-text"></span></div>
			<span data-wc-field="last"></span>
			<p data-wc-console="moved" hidden><span data-wc-console="moved-text"></span><span data-wc-console="moved-place-line" hidden><span data-wc-console="moved-place"></span></span></p>
			<button type="button" class="wc-btn wc-btn-primary" data-wc-action="call" data-wc-console="call"><span data-wc-field="call-ready">Call next</span><span data-wc-field="call-idle" hidden>No ticket waiting</span></button>
			<div data-wc-console="next" hidden><span data-wc-field="next-code"></span><span data-wc-field="next-text"></span><span data-wc-field="next-wait"></span></div>
		</div>
		<div data-wc-state="serving" hidden>
			<span data-wc-field="called"></span>
			<span data-wc-field="code"></span><span data-wc-field="name"></span><span data-wc-field="detail"></span>
			<div data-wc-console="serving-actions"><button type="button" data-wc-action="finish">Finish</button>
			<button type="button" data-wc-action="recall">Call again</button>
			<button type="button" data-wc-action="reclassify-open" aria-expanded="false" hidden>Reclassify…</button>
			<button type="button" data-wc-action="forward-open" aria-expanded="false">Forward…</button>
			<button type="button" data-wc-action="absent">Absent</button></div>
			<div data-wc-console="forward" hidden><div data-wc-console="forward-to"></div><div data-wc-console="forward-reason-box" hidden><select data-wc-console="forward-reason"></select></div><template data-wc-console="forward-place"><span class="wc-console-place"><svg></svg><span data-wc-place></span></span></template><button type="button" data-wc-action="forward" data-wc-console="forward-go" disabled>Forward</button><button type="button" data-wc-action="forward-close">Cancel</button></div>
			<div data-wc-console="reclassify" hidden><p data-wc-field="reclassify-hint"></p><div data-wc-console="reclassify-options"></div><button type="button" data-wc-reclassify disabled><span>Hold to reclassify</span></button><button type="button" data-wc-action="reclassify-close">Cancel</button></div>
			<div data-wc-console="absent-confirm" hidden><button type="button" data-wc-action="absent-confirm">Mark absent</button><button type="button" data-wc-action="absent-cancel">Cancel</button></div>
		</div>
		<strong data-wc-field="finished"></strong><strong data-wc-field="absent"></strong><strong data-wc-field="wait-mean"></strong><strong data-wc-field="service-mean"></strong>
		<button type="button" data-wc-action="issue-open" aria-expanded="false">Issue ticket</button>
		<form data-wc-console="issue" hidden>
			<select name="service" data-wc-console="issue-service"></select>
			<input type="radio" name="type" value="general" checked><input type="radio" name="type" value="priority" data-wc-tier="t1"><input type="radio" name="type" value="priority" data-wc-tier="t2">
			<input type="text" name="name">
			<p data-wc-console="issue-error" hidden></p>
			<button type="submit">Issue</button>
			<button type="button" data-wc-action="issue-close">Cancel</button>
		</form>
		<p data-wc-console="issued" hidden></p>
		<figure data-wc-console="follow" hidden><div data-wc-console="follow-code"></div></figure>
		<div role="tablist">
			<button type="button" role="tab" aria-selected="true" data-wc-tab="next">Next <span data-wc-field="next-count"></span></button>
			<button type="button" role="tab" aria-selected="false" tabindex="-1" data-wc-tab="absent" hidden>Absent <span data-wc-field="absent-count"></span></button>
		</div>
		<div role="tabpanel" data-wc-panel="next"><span data-wc-field="counts"></span><ol data-wc-console="queue"></ol>${ pagerMarkup( 'next' ) }<p data-wc-field="open-desks"></p></div>
		<div role="tabpanel" data-wc-panel="absent" data-wc-console="absent" hidden><ol data-wc-console="absent-list"></ol><p data-wc-console="absent-empty" hidden></p>${ pagerMarkup( 'absent' ) }</div>
	</section>
	<dialog data-wc-console="close-dialog">
		<h2 data-wc-field="close-title"></h2>
		<fieldset data-wc-console="close-queues" hidden><legend data-wc-field="close-which">Which queue</legend><div data-wc-console="close-queue-list"></div></fieldset>
		<p data-wc-field="close-counts"></p>
		<p data-wc-close-for="location">Location</p><p data-wc-close-for="queue" data-wc-field="close-queue-note">Queue</p>
		<input type="radio" name="mode" value="discard" data-wc-close-mode><input type="radio" name="mode" value="carry" data-wc-close-mode>
		<p data-wc-field="close-refused" hidden></p>
		<button type="button" data-wc-hold>Hold to close the day</button>
		<button type="button" data-wc-action="close-cancel">Cancel</button>
	</dialog>
	<template data-wc-console="desk-template"><button type="button"><span data-wc-field="label"></span><span data-wc-field="where"></span></button></template>
	<template data-wc-console="queue-template"><li><span data-wc-field="code"></span><span data-wc-field="service"></span><span data-wc-field="name"></span><span data-wc-field="wait"></span><span data-wc-field="returned" hidden></span><span data-wc-field="reclassified" hidden>reclassified</span></li></template>
	<template data-wc-console="absent-template"><li><span data-wc-field="code"></span><span data-wc-field="service"></span><span data-wc-field="name"></span><span data-wc-field="when"></span><span data-wc-field="why" hidden></span><button type="button" data-wc-return hidden><span>Hold to return to queue</span></button></li></template>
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
		queue: [ ticket(), ticket( { id: 8, code: 'P002', priority: true, level: 'Priority service', level_color: 'gold', name: '', issued_at: NOW - 120 } ) ],
		last: { code: 'G003', absent: false, called_at: NOW - 600, finished_at: NOW - 300 },
		waiting: { total: 7, priority: 2, tiers: { t1: 0, t2: 2 } },
		tiers: [ { id: 't1', name: 'Priority 80+' }, { id: 't2', name: 'Priority service' } ],
		figures: { finished: 12, absent: 1, wait_mean: 420, service_mean: null },
		open_desks: 2,
		rule: { order: 'always', ratio: 0 },
		services: [ { id: 1, name: 'Enrolment', queue: 1 }, { id: 2, name: 'Documents', queue: 1 } ],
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
		expect( el( '[data-wc-console="call"]' ).classList.contains( 'wc-btn-primary' ) ).toBe( true );
		expect( el( '[data-wc-console="call"]' ).classList.contains( 'wc-btn-neutral' ) ).toBe( false );
		expect( el( '[data-wc-field="call-ready"]' ).hidden ).toBe( false );
		expect( el( '[data-wc-field="call-idle"]' ).hidden ).toBe( true );
		expect( el( '[data-wc-field="finished"]' ).textContent ).toBe( '12' );
		expect( el( '[data-wc-field="wait-mean"]' ).textContent ).toBe( '7 min' );
		expect( el( '[data-wc-field="service-mean"]' ).textContent ).toBe( '—' );
		expect( el( '[data-wc-field="counts"]' ).textContent ).toBe( '5 general · 0 Priority 80+ · 2 Priority service' );
		expect( el( '[data-wc-field="open-desks"]' ).textContent ).toBe( 'Rule: priority first · Open desks: 2' );

		const items = root.querySelectorAll( '[data-wc-console="queue"] li' );
		expect( items ).toHaveLength( 2 );
		// One mark (#512): the icon inside the level's pill, the name its label.
		const mark = items[ 1 ].querySelector( '.wc-console-level' );
		expect( items[ 1 ].querySelectorAll( '.wc-console-level' ) ).toHaveLength( 1 );
		expect( mark.querySelector( '.wc-console-priority' ) ).not.toBeNull();
		expect( mark.textContent ).toBe( '' );
		expect( mark.getAttribute( 'role' ) ).toBe( 'img' );
		expect( mark.getAttribute( 'aria-label' ) ).toBe( 'Priority service' );
		expect( mark.title ).toBe( 'Priority service' );
		expect( mark.classList.contains( 'is-tier-gold' ) ).toBe( true );
		expect( items[ 0 ].querySelector( '.wc-console-level' ) ).toBeNull();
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

	it( 'draws an empty queue: a neutral button that still calls (#516)', async () => {
		start( [ reply( 200, state( { next: null, queue: [], last: { code: 'G003', absent: true, called_at: NOW - 60, finished_at: null } } ) ), reply( 200, state() ) ] );
		await app.refresh();
		const call = el( '[data-wc-console="call"]' );
		expect( el( '[data-wc-console="next"]' ).hidden ).toBe( true );
		expect( call.classList.contains( 'wc-btn-neutral' ) ).toBe( true );
		expect( call.classList.contains( 'wc-btn-primary' ) ).toBe( false );
		expect( el( '[data-wc-field="call-idle"]' ).hidden ).toBe( false );
		expect( el( '[data-wc-field="call-ready"]' ).hidden ).toBe( true );
		expect( call.disabled ).toBe( false );
		expect( el( '[data-wc-field="last"]' ).textContent ).toMatch( /^Last: G003 absent at/ );

		// A ticket that arrived since the last poll is still called.
		call.click();
		await vi.waitFor( () => expect( lastCall().url ).toBe( CONFIG.root + '/call' ) );
		await vi.waitFor( () => expect( call.classList.contains( 'wc-btn-primary' ) ).toBe( true ) );
		expect( call.classList.contains( 'wc-btn-neutral' ) ).toBe( false );
		expect( el( '[data-wc-field="call-ready"]' ).hidden ).toBe( false );
		expect( el( '[data-wc-field="call-idle"]' ).hidden ).toBe( true );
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
		const serving = ticket( { priority: true, level: 'Priority 80+', level_color: 'red', level_mark: '80+', forwarded: true, called_at: NOW - 300, service: 'Documents' } );
		start( [ reply( 200, state( { serving } ) ) ] );
		await app.refresh();
		expect( el( '[data-wc-state="serving"]' ).hidden ).toBe( false );
		expect( el( '[data-wc-state="free"]' ).hidden ).toBe( true );
		// The 80+ level wears "80+" alone (#512): no icon beside it.
		expect( el( '[data-wc-field="code"]' ).textContent ).toBe( 'G00480+' );
		expect( el( '[data-wc-field="code"]' ).querySelector( 'svg' ) ).toBeNull();
		expect( el( '[data-wc-field="code"] .wc-console-level' ).getAttribute( 'aria-label' ) ).toBe( 'Priority 80+' );
		expect( el( '[data-wc-field="code"] .wc-console-level' ).classList.contains( 'is-tier-red' ) ).toBe( true );
		expect( el( '[data-wc-field="detail"]' ).textContent ).toBe( 'Forwarded · Documents' );
		expect( el( '[data-wc-field="called"]' ).textContent ).toMatch( /^Called at \d{2}:\d{2} · 5 min in service · issued at \d{2}:\d{2} \(waited 10 min\)$/ );
		const choices = [ ...root.querySelectorAll( '[data-wc-console="forward-to"] label' ) ].map( ( o ) => o.textContent );
		expect( choices ).toEqual( [ 'Enrolment' ], 'The ticket\'s own service is not a destination.' );

		for ( const [ action, path ] of [ [ 'finish', '/finish' ], [ 'recall', '/recall' ], [ 'absent', '/absent' ] ] ) {
			await app.actions[ action ]();
			expect( lastCall().url ).toBe( CONFIG.root + path );
			expect( lastCall().options.method ).toBe( 'POST' );
			expect( lastCall().body ).toEqual( { ticket: 7 } );
		}
	} );

	describe( 'reclassifying the ticket being served (#514)', () => {
		function pointer( target, type, extra = {} ) {
			const event = new Event( type, { bubbles: true, cancelable: true } );
			Object.assign( event, extra );
			target.dispatchEvent( event );
			return event;
		}

		function hold() {
			return el( '[data-wc-reclassify]' );
		}

		function options() {
			return [ ...root.querySelectorAll( '[data-wc-console="reclassify-options"] input' ) ];
		}

		function choose( value ) {
			const input = options().find( ( option ) => option.value === value );
			input.checked = true;
			input.dispatchEvent( new Event( 'change', { bubbles: true } ) );
		}

		const served = ( extra = {} ) => ticket( { id: 9, code: 'SA001', priority: true, tier: 't1', level: 'Priority 80+', called_at: NOW - 30, issued_at: NOW - 3600, reclassify: true, ...extra } );

		beforeEach( () => {
			vi.useFakeTimers();
		} );

		afterEach( () => {
			vi.useRealTimers();
		} );

		it( 'shows the button only for a ticket the server lets be reclassified', async () => {
			start( [ reply( 200, state( { serving: served() } ) ), reply( 200, state( { serving: served( { reclassify: false } ) } ) ), reply( 200, state() ) ] );
			await app.refresh();
			const open = el( '[data-wc-action="reclassify-open"]' );
			expect( open.hidden ).toBe( false );
			await app.refresh();
			expect( open.hidden ).toBe( true, 'Once only, and never a booking\'s ticket.' );
			await app.refresh();
			expect( open.hidden ).toBe( true );
		} );

		it( 'offers general and every level, the current kind drawn but not chosen', async () => {
			start( [ reply( 200, state( { serving: served() } ) ) ] );
			await app.refresh();
			el( '[data-wc-action="forward-open"]' ).click();
			el( '[data-wc-action="reclassify-open"]' ).click();
			expect( el( '[data-wc-console="reclassify"]' ).hidden ).toBe( false );
			expect( el( '[data-wc-console="forward"]' ).hidden ).toBe( true, 'One panel at a time.' );
			expect( el( '[data-wc-action="reclassify-open"]' ).getAttribute( 'aria-expanded' ) ).toBe( 'true' );
			expect( options().map( ( option ) => [ option.value, option.disabled, option.nextElementSibling.textContent ] ) ).toEqual( [
				[ 'general:', false, 'General service' ],
				[ 'priority:t1', true, 'Priority 80+ (current kind)' ],
				[ 'priority:t2', false, 'Priority service' ],
			] );
			expect( el( '[data-wc-field="reclassify-hint"]' ).textContent ).toMatch( /in its place from \d\d:\d\d\. Its code stays\.$/ );
			expect( hold().disabled ).toBe( true, 'Nothing is held before a kind is chosen.' );
			expect( el( '[data-wc-console="serving-actions"]' ).hidden ).toBe( true, 'The panel takes the buttons\' place.' );

			el( '[data-wc-action="forward-open"]' ).click();
			expect( el( '[data-wc-console="reclassify"]' ).hidden ).toBe( true );
		} );

		it( 'marks a general ticket\'s general option as current', async () => {
			start( [ reply( 200, state( { serving: served( { priority: false, tier: '' } ) } ) ) ] );
			await app.refresh();
			el( '[data-wc-action="reclassify-open"]' ).click();
			expect( options().map( ( option ) => option.disabled ) ).toEqual( [ true, false, false ] );
		} );

		it( 'reclassifies only when held to the end, and says where the ticket went', async () => {
			start( [ reply( 200, state( { serving: served() } ) ), reply( 200, state( { queue: [ ticket( { id: 9, code: 'SA001', reclassified: true } ), ticket( { id: 12, code: 'G005', reclassified: false } ) ] } ) ), reply( 200, state( { serving: served( { id: 10 } ) } ) ) ] );
			await app.refresh();
			const calls = fetch.mock.calls.length;
			el( '[data-wc-action="reclassify-open"]' ).click();
			choose( 'general:' );
			expect( hold().disabled ).toBe( false );

			pointer( hold(), 'pointerdown', { button: 0 } );
			vi.advanceTimersByTime( 3000 );
			choose( 'priority:t2' );
			expect( hold().classList.contains( 'is-holding' ) ).toBe( false, 'Another choice lets the hold go.' );
			vi.advanceTimersByTime( 4000 );
			expect( fetch.mock.calls.length ).toBe( calls );

			choose( 'general:' );
			pointer( hold(), 'pointerdown', { button: 0 } );
			vi.advanceTimersByTime( 4000 );
			await vi.waitFor( () => expect( fetch.mock.calls.length ).toBe( calls + 1 ) );
			expect( lastCall().url ).toBe( CONFIG.root + '/reclassify' );
			expect( lastCall().body ).toEqual( { ticket: 9, type: 'general', tier: '' } );
			await vi.waitFor( () => expect( el( '[data-wc-console="moved"]' ).hidden ).toBe( false ) );
			expect( el( '[data-wc-console="moved"]' ).textContent ).toMatch( /^SA001 went back to the queue as General service, in its place from \d\d:\d\d\.$/ );
			expect( el( '[data-wc-console="reclassify"]' ).hidden ).toBe( true );
			const marks = [ ...root.querySelectorAll( '[data-wc-console="queue"] [data-wc-field="reclassified"]' ) ].map( ( mark ) => mark.hidden );
			expect( marks ).toEqual( [ false, true ], 'The queue marks it, and only it.' );

			await app.refresh();
			expect( el( '[data-wc-console="moved"]' ).hidden ).toBe( true, 'The next call clears the line.' );
		} );

		it( 'sends a level with its id, and keeps the panel on a refused answer', async () => {
			start( [ reply( 200, state( { serving: served( { priority: false, tier: '' } ) } ) ), reply( 409, { code: 'waitcast_reclassify_again', message: 'This ticket was already reclassified.' } ) ] );
			await app.refresh();
			el( '[data-wc-action="reclassify-open"]' ).click();
			choose( 'priority:t1' );
			await app.actions.reclassify();
			expect( lastCall().body ).toEqual( { ticket: 9, type: 'priority', tier: 't1' } );
			expect( el( '[data-wc-console="reclassify"]' ).hidden ).toBe( false );
			expect( el( '[data-wc-console="moved"]' ).hidden ).toBe( true );
		} );

		it( 'sends nothing without a choice, and Cancel or a new ticket closes the panel', async () => {
			start( [ reply( 200, state( { serving: served() } ) ), reply( 200, state( { serving: served( { id: 11 } ) } ) ) ] );
			await app.refresh();
			const calls = fetch.mock.calls.length;
			el( '[data-wc-action="reclassify-open"]' ).click();
			expect( await app.actions.reclassify() ).toBe( null );
			expect( fetch.mock.calls.length ).toBe( calls );

			choose( 'general:' );
			el( '[data-wc-action="reclassify-close"]' ).click();
			expect( el( '[data-wc-console="reclassify"]' ).hidden ).toBe( true );
			expect( el( '[data-wc-console="serving-actions"]' ).hidden ).toBe( false, 'Cancel brings the buttons back.' );
			el( '[data-wc-action="reclassify-open"]' ).click();
			expect( hold().disabled ).toBe( true, 'Opened again, nothing is chosen and nothing can be held.' );
			el( '[data-wc-action="reclassify-close"]' ).click();
			el( '[data-wc-action="reclassify-open"]' ).click();
			el( '[data-wc-action="reclassify-open"]' ).click();
			expect( el( '[data-wc-console="reclassify"]' ).hidden ).toBe( true, 'The button toggles it.' );

			el( '[data-wc-action="reclassify-open"]' ).click();
			choose( 'general:' );
			pointer( hold(), 'pointerdown', { button: 0 } );
			await app.refresh();
			expect( el( '[data-wc-console="reclassify"]' ).hidden ).toBe( true, 'Another ticket served closes it.' );
			expect( hold().classList.contains( 'is-holding' ) ).toBe( false );
			vi.advanceTimersByTime( 5000 );
			expect( fetch.mock.calls.length ).toBe( calls + 1 );
		} );
	} );

	it( 'opens the forward panel and forwards to the chosen service', async () => {
		const serving = ticket( { called_at: NOW - 30 } );
		start( [ reply( 200, state( { serving } ) ), reply( 200, state() ) ] );
		await app.refresh();
		el( '[data-wc-action="forward-open"]' ).click();
		expect( el( '[data-wc-console="forward"]' ).hidden ).toBe( false );
		expect( el( '[data-wc-action="forward-open"]' ).getAttribute( 'aria-expanded' ) ).toBe( 'true' );
		expect( el( '[data-wc-console="forward-go"]' ).disabled ).toBe( true, 'Forward waits for a choice.' );
		const calls = fetch.mock.calls.length;
		await app.actions.forward();
		expect( fetch.mock.calls.length ).toBe( calls, 'Nothing is sent without a choice.' );
		expect( root.querySelector( '.wc-console-forward-group' ) ).toBeNull( 'One queue: no groups.' );
		const choice = el( '[data-wc-console="forward-to"] input[value="2"]' );
		choice.checked = true;
		choice.dispatchEvent( new window.Event( 'change', { bubbles: true } ) );
		expect( el( '[data-wc-console="forward-go"]' ).disabled ).toBe( false );
		await app.actions.forward();
		expect( lastCall().body ).toEqual( { ticket: 7, service: 2 } );
		expect( el( '[data-wc-console="forward"]' ).hidden ).toBe( true );
		expect( el( '[data-wc-console="moved-text"]' ).textContent ).toBe( 'G004 forwarded to Documents.', 'One queue: the service.' );
		expect( el( '[data-wc-console="moved-place-line"]' ).hidden ).toBe( true );

		el( '[data-wc-action="forward-open"]' ).click();
		el( '[data-wc-action="forward-close"]' ).click();
		expect( el( '[data-wc-console="forward"]' ).hidden ).toBe( true );
	} );

	it( 'offers the forward reasons, sends the one chosen and shows the reason a ticket came with (#741)', async () => {
		const reasons = [ { id: 'doc', label: 'Missing document' }, { id: 'sign', label: 'Signature' } ];
		const serving = ticket( { called_at: NOW - 30, forwarded: true, forward_reason: 'Signature' } );
		start( [ reply( 200, state( { serving, forward_reasons: reasons } ) ), reply( 200, state( { serving, forward_reasons: reasons } ) ), reply( 200, state() ) ] );
		await app.refresh();
		expect( el( '[data-wc-field="detail"]' ).textContent ).toBe( 'Forwarded: Signature · Enrolment', 'The next desk reads why it came.' );
		const select = el( '[data-wc-console="forward-reason"]' );
		expect( el( '[data-wc-console="forward-reason-box"]' ).hidden ).toBe( false );
		expect( [ ...select.options ].map( ( o ) => [ o.value, o.textContent ] ) ).toEqual( [ [ '', 'No reason' ], [ 'doc', 'Missing document' ], [ 'sign', 'Signature' ] ] );

		select.value = 'doc';
		await app.refresh();
		expect( select.value ).toBe( 'doc', 'A redraw keeps the reason chosen.' );

		const choice = el( '[data-wc-console="forward-to"] input[value="2"]' );
		choice.checked = true;
		await app.actions.forward();
		expect( lastCall().body ).toEqual( { ticket: 7, service: 2, reason: 'doc' } );
		expect( select.value ).toBe( '', 'The next forward starts without a reason.' );
	} );

	it( 'hides the reason without a list and reads a forwarded ticket without one plainly (#741)', async () => {
		const serving = ticket( { called_at: NOW - 30, forwarded: true, forward_reason: '' } );
		start( [ reply( 200, state( { serving, forward_reasons: [] } ) ) ] );
		await app.refresh();
		expect( el( '[data-wc-console="forward-reason-box"]' ).hidden ).toBe( true );
		expect( el( '[data-wc-field="detail"]' ).textContent ).toBe( 'Forwarded · Enrolment' );
	} );

	it( 'groups the forward by sector, each with where it is, and says where the ticket went (#591)', async () => {
		const serving = ticket( { code: 'RH 012', called_at: NOW - 30, service: 'Leave' } );
		const sectors = {
			services: [ { id: 1, name: 'Leave', queue: 10 }, { id: 2, name: 'Holidays', queue: 10 }, { id: 3, name: 'Payment', queue: 20 }, { id: 4, name: 'General', queue: 30 } ],
			sectors: [ { id: 10, name: 'Human resources', place: '2nd floor' }, { id: 20, name: 'Finance', place: 'Annex' }, { id: 30, name: 'Protocol', place: '' } ],
		};
		start( [ reply( 200, state( { serving, ...sectors } ) ), reply( 200, state( { serving: { ...serving, name: 'Maria S.' }, ...sectors } ) ), reply( 200, state( sectors ) ) ] );
		await app.refresh();
		const box = el( '[data-wc-console="forward-to"]' );
		const drawn = [ ...box.children ].map( ( node ) => node.textContent );
		expect( drawn ).toEqual( [ 'Human resources2nd floor', 'Holidays', 'FinanceAnnex', 'Payment', 'Protocol', 'General' ] );
		expect( box.querySelectorAll( '.wc-console-forward-group .wc-console-place' ).length ).toBe( 2, 'A sector with no place has no pin.' );
		expect( box.querySelector( '.wc-console-forward-group svg' ) ).not.toBeNull();
		box.querySelector( 'input[value="3"]' ).checked = true;
		await app.refresh();
		expect( box.querySelector( 'input[value="3"]' ).checked ).toBe( true, 'A redraw keeps the choice.' );
		await app.actions.forward();
		expect( lastCall().body ).toEqual( { ticket: 7, service: 3 } );
		expect( el( '[data-wc-console="moved-text"]' ).textContent ).toBe( 'RH 012 forwarded to Finance.' );
		expect( el( '[data-wc-console="moved-place"]' ).textContent ).toBe( 'Annex' );
		expect( el( '[data-wc-console="moved-place-line"]' ).hidden ).toBe( false );
		expect( el( '[data-wc-console="moved"]' ).hidden ).toBe( false );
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

	describe( 'moving on clears the issued ticket (#516)', () => {
		const shown = () => {
			el( '[data-wc-console="issued"]' ).hidden = false;
			el( '[data-wc-console="follow"]' ).hidden = false;
			el( '[data-wc-console="follow-code"]' ).appendChild( document.createElement( 'span' ) );
		};
		const cleared = () => {
			expect( el( '[data-wc-console="issued"]' ).hidden ).toBe( true );
			expect( el( '[data-wc-console="follow"]' ).hidden ).toBe( true );
			expect( el( '[data-wc-console="follow-code"]' ).childNodes ).toHaveLength( 0 );
		};
		const kept = () => {
			expect( el( '[data-wc-console="issued"]' ).hidden ).toBe( false );
			expect( el( '[data-wc-console="follow"]' ).hidden ).toBe( false );
			expect( el( '[data-wc-console="follow-code"]' ).childNodes ).toHaveLength( 1 );
		};

		it( 'on a call', async () => {
			start( [ reply( 200, state() ), reply( 200, state( { serving: ticket( { called_at: NOW } ), next: null } ) ) ] );
			await app.refresh();
			shown();
			el( '[data-wc-action="call"]' ).click();
			await vi.waitFor( () => expect( el( '[data-wc-state="serving"]' ).hidden ).toBe( false ) );
			cleared();
		} );

		it( 'not on a refused call, nor on a tap that does nothing at the site', async () => {
			start( [ reply( 200, state() ), reply( 409, { code: 'waitcast_queue_empty', message: 'Nobody waiting.' } ) ] );
			await app.refresh();
			shown();
			el( '[data-wc-tab="absent"]' ).click();
			el( '[data-wc-action="pause-open"]' ).click();
			el( '[data-wc-action="pause-close"]' ).click();
			kept();
			el( '[data-wc-action="call"]' ).click();
			await vi.waitFor( () => expect( el( '[data-wc-console="notice-text"]' ).textContent ).toBe( 'Nobody waiting.' ) );
			kept();
		} );

		it( 'on a pause', async () => {
			start( [ reply( 200, state() ), reply( 200, state( { desk: null, pause: { reason: 'break', label: 'Break', since: NOW, desk: 'Desk 1', back: true } } ) ) ] );
			await app.refresh();
			shown();
			el( '[data-wc-action="pause-open"]' ).click();
			root.querySelector( '[data-wc-reason]' ).click();
			await vi.waitFor( () => expect( el( '[data-wc-screen="paused"]' ).hidden ).toBe( false ) );
			cleared();
		} );

		it( 'on the end of the shift', async () => {
			start( [ reply( 200, state() ), reply( 200, state( { desk: null } ) ) ] );
			await app.refresh();
			shown();
			el( '[data-wc-action="end"]' ).click();
			await vi.waitFor( () => expect( lastCall().url ).toBe( CONFIG.root + '/release' ) );
			await vi.waitFor( cleared );
		} );
	} );

	it( 'issues a ticket from the form and says its code', async () => {
		start( [ reply( 200, state() ), reply( 201, { ...state(), issued: { code: 'P009' } } ) ] );
		await app.refresh();
		el( '[data-wc-action="issue-open"]' ).click();
		expect( el( '[data-wc-console="issue"]' ).hidden ).toBe( false );
		el( '[data-wc-console="issue-service"]' ).value = '2';
		root.querySelector( 'input[data-wc-tier="t2"]' ).checked = true;
		root.querySelector( 'input[name="name"]' ).value = 'Ana Souza';
		el( '[data-wc-console="issue"]' ).dispatchEvent( new Event( 'submit', { cancelable: true } ) );
		await vi.waitFor( () => expect( el( '[data-wc-console="issued"]' ).hidden ).toBe( false ) );
		expect( lastCall().url ).toBe( CONFIG.root + '/tickets' );
		expect( lastCall().body ).toEqual( { service: 2, type: 'priority', name: 'Ana Souza', tier: 't2' } );
		expect( el( '[data-wc-console="issued"]' ).textContent ).toBe( 'Ticket P009 issued.' );
		expect( el( '[data-wc-console="issue"]' ).hidden ).toBe( true );
		expect( root.querySelector( 'input[name="name"]' ).value ).toBe( '' );

		el( '[data-wc-action="issue-open"]' ).click();
		expect( el( '[data-wc-console="issued"]' ).hidden ).toBe( true );
		el( '[data-wc-action="issue-close"]' ).click();
		expect( el( '[data-wc-console="issue"]' ).hidden ).toBe( true );
	} );

	it( 'sends no level for a general ticket, and names a level the board lacks as Priority (#504)', async () => {
		const odd = ticket( { id: 9, code: 'P003', priority: true, level: '', level_color: 'Not a slug', name: '' } );
		start( [ reply( 200, state( { queue: [ odd ], waiting: { total: 1, priority: 1 } } ) ), reply( 201, { ...state(), issued: { code: 'G010' } } ) ] );
		await app.refresh();
		const label = root.querySelector( '[data-wc-console="queue"] li .wc-console-level' );
		expect( label.getAttribute( 'aria-label' ) ).toBe( 'Priority' );
		expect( label.title ).toBe( 'Priority' );
		expect( label.className ).toBe( 'wc-console-level' );
		expect( el( '[data-wc-field="counts"]' ).textContent ).toBe( '0 general · 0 Priority 80+ · 0 Priority service' );

		el( '[data-wc-action="issue-open"]' ).click();
		el( '[data-wc-console="issue-service"]' ).value = '1';
		root.querySelector( 'input[name="name"]' ).value = 'Ana Souza';
		el( '[data-wc-console="issue"]' ).dispatchEvent( new Event( 'submit', { cancelable: true } ) );
		await vi.waitFor( () => expect( el( '[data-wc-console="issued"]' ).hidden ).toBe( false ) );
		expect( lastCall().body ).toEqual( { service: 1, type: 'general', name: 'Ana Souza' } );
	} );

	it( 'keeps the form open and shows the reason inside it, beside Issue, when issuing is refused (#516)', async () => {
		const closed = 'Ticket not issued: the location is outside its issuing hours. Issuing resumes at 08:00.';
		start( [ reply( 200, state() ), reply( 409, { code: 'waitcast_closed', message: closed } ), Promise.reject( new Error( 'offline' ) ), reply( 201, { ...state(), issued: { code: 'G010' } } ) ] );
		await app.refresh();
		el( '[data-wc-action="issue-open"]' ).click();
		expect( await app.issue() ).toBeNull();
		const error = el( '[data-wc-console="issue-error"]' );
		expect( error.hidden ).toBe( false );
		expect( error.textContent ).toBe( closed );
		expect( el( '[data-wc-console="notice"]' ).hidden ).toBe( true );
		expect( el( '[data-wc-console="issue"]' ).hidden ).toBe( false );

		// No answer at all says so in the same place.
		expect( await app.issue() ).toBeNull();
		expect( error.textContent ).toBe( 'The site did not answer.' );
		expect( el( '[data-wc-console="notice"]' ).hidden ).toBe( true );

		// Trying again clears it; so does Cancel.
		await app.issue();
		expect( error.hidden ).toBe( true );
		expect( error.textContent ).toBe( '' );
		error.textContent = 'stale';
		error.hidden = false;
		el( '[data-wc-action="issue-close"]' ).click();
		expect( error.hidden ).toBe( true );
	} );

	it( 'still sends an ended session to the notice at the top, with its link', async () => {
		start( [ reply( 200, state() ), reply( 401, { code: 'rest_not_logged_in', message: 'Not signed in.' } ) ] );
		await app.refresh();
		el( '[data-wc-action="issue-open"]' ).click();
		expect( await app.issue() ).toBeNull();
		expect( el( '[data-wc-console="notice-text"]' ).textContent ).toBe( 'Your session has ended.' );
		expect( el( '[data-wc-console="issue-error"]' ).hidden ).toBe( true );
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

	it( 'shows no Absent tab while the location keeps it off', async () => {
		start( [ reply( 200, state() ) ] );
		await app.refresh();
		expect( el( '[data-wc-tab="absent"]' ).hidden ).toBe( true );
		expect( el( '[data-wc-console="absent"]' ).hidden ).toBe( true );
		expect( el( '[data-wc-panel="next"]' ).hidden ).toBe( false );
		expect( el( '[data-wc-field="next-count"]' ).textContent ).toBe( '7', 'The Next tab counts every waiting ticket, not only the ones listed.' );
	} );

	it( 'draws the Absent button only where the location lets operators mark absent (#365)', async () => {
		const serving = ticket( { called_at: NOW - 30 } );
		start( [ reply( 200, state( { serving } ) ), reply( 200, state( { serving, absent: { mode: 'see', list: [] } } ) ), reply( 200, state( { serving, absent: { mode: 'return', list: [] } } ) ) ] );
		await app.refresh();
		expect( el( '[data-wc-action="absent"]' ).hidden ).toBe( true );
		await app.refresh();
		expect( el( '[data-wc-action="absent"]' ).hidden ).toBe( false );
		await app.refresh();
		expect( el( '[data-wc-action="absent"]' ).hidden ).toBe( false );
	} );

	it( 'lists the day\'s absent tickets read only in See mode', async () => {
		start( [ reply( 200, state( { absent: { mode: 'see', list: [ item( { can_return: false, returns_left: 0 } ) ] } } ) ) ] );
		await app.refresh();
		expect( el( '[data-wc-tab="absent"]' ).hidden ).toBe( false );
		expect( el( '[data-wc-console="absent"]' ).hidden ).toBe( true, 'Next is the default tab (#510).' );
		el( '[data-wc-tab="absent"]' ).click();
		expect( el( '[data-wc-console="absent"]' ).hidden ).toBe( false );
		expect( el( '[data-wc-panel="next"]' ).hidden ).toBe( true );
		const row = el( '[data-wc-console="absent-list"] li' );
		expect( row.querySelector( '[data-wc-field="code"]' ).textContent ).toBe( 'G002' );
		expect( row.querySelector( '[data-wc-field="name"]' ).textContent ).toBe( 'Ana S.' );
		expect( row.querySelector( '[data-wc-field="when"]' ).textContent ).toMatch( /^Absent at \d{2}:\d{2}$/ );
		expect( row.querySelector( '[data-wc-return]' ).hidden ).toBe( true );
		expect( el( '[data-wc-field="absent-count"]' ).textContent ).toBe( '1' );
		expect( el( '[data-wc-console="absent-empty"]' ).hidden ).toBe( true );
	} );

	it( 'returns a ticket to the queue and says where it went back', async () => {
		const returned = [ item( { state: 'returned', ahead: 1, can_return: false } ), item( { id: 22, code: 'G003', state: 'returned', ahead: 0, can_return: false } ), item( { id: 23, code: 'G005', state: 'returned', ahead: 3, can_return: false } ) ];
		start( [ reply( 200, state( { absent: { mode: 'return', list: [ item( { returns_left: 2 } ), item( { id: 24, returns_left: 0, can_return: false, reason: 'This ticket has no return left.' } ), item( { id: 25, can_return: false, reason: 'The time to return this ticket is over.' } ) ] } } ) ), reply( 200, state( { absent: { mode: 'return', list: returned } } ) ) ], { hold: 5 } );
		await app.refresh();
		const rows = root.querySelectorAll( '[data-wc-console="absent-list"] li' );
		expect( rows[ 0 ].querySelector( '[data-wc-field="when"]' ).textContent ).toMatch( / · 2 returns left$/ );
		expect( rows[ 1 ].querySelector( '[data-wc-field="when"]' ).textContent ).toMatch( / · Already returned the maximum allowed$/ );
		expect( rows[ 1 ].querySelector( '[data-wc-field="why"]' ).hidden ).toBe( true, 'The line already says it.' );
		expect( rows[ 2 ].querySelector( '[data-wc-field="when"]' ).textContent ).toMatch( / · 1 return left$/ );
		expect( rows[ 2 ].querySelector( '[data-wc-field="why"]' ).hidden ).toBe( false );
		expect( rows[ 2 ].querySelector( '[data-wc-return]' ).hidden ).toBe( false, 'A refused return stays in view, disabled, beside its reason (#367).' );
		expect( rows[ 2 ].querySelector( '[data-wc-return]' ).disabled ).toBe( true );

		const button = rows[ 0 ].querySelector( '[data-wc-return]' );
		expect( button.hidden ).toBe( false );
		el( '[data-wc-tab="absent"]' ).click();
		const calls = fetch.mock.calls.length;
		const tap = new MouseEvent( 'click', { bubbles: true, cancelable: true } );
		button.dispatchEvent( tap );
		expect( tap.defaultPrevented ).toBe( true );
		expect( fetch.mock.calls.length ).toBe( calls, 'A tap returns nobody (#510).' );
		app.returnHold.start( button );
		app.returnHold.stop();
		app.returnHold.start( button );
		await vi.waitFor( () => expect( lastCall().url ).toBe( CONFIG.root + '/return' ) );
		expect( lastCall().options.method ).toBe( 'POST' );
		expect( lastCall().body ).toEqual( { ticket: 21 } );
		await vi.waitFor( () => expect( root.querySelectorAll( '[data-wc-console="absent-list"] li' ) ).toHaveLength( 3 ) );
		await vi.waitFor( () => expect( el( '[data-wc-console="absent-list"] li [data-wc-field="when"]' ).textContent ).toBe( 'Back in the queue: 1 ticket ahead' ) );
		const texts = [ ...root.querySelectorAll( '[data-wc-console="absent-list"] [data-wc-field="when"]' ) ].map( ( when ) => when.textContent );
		expect( texts ).toEqual( [ 'Back in the queue: 1 ticket ahead', 'Back in the queue: next', 'Back in the queue: 3 tickets ahead' ] );
		expect( el( '[data-wc-field="absent-count"]' ).textContent ).toBe( '0' );
		expect( app.tab() ).toBe( 'absent', 'A return stays on the Absent tab.' );
		expect( el( '[data-wc-console="absent"]' ).hidden ).toBe( false );
	} );

	describe( 'Return to queue is held (#510)', () => {
		function key( target, type, name, extra = {} ) {
			const event = new KeyboardEvent( type, { key: name, bubbles: true, cancelable: true, ...extra } );
			target.dispatchEvent( event );
			return event;
		}

		function pointer( target, type, extra = {} ) {
			const event = new Event( type, { bubbles: true, cancelable: true } );
			Object.assign( event, extra );
			target.dispatchEvent( event );
			return event;
		}

		function returnButton() {
			return el( '[data-wc-console="absent-list"] [data-wc-return]' );
		}

		async function listed( answers = [] ) {
			start( [ reply( 200, state( { absent: { mode: 'return', list: [ item() ] } } ) ), ...answers ] );
			await app.refresh();
			el( '[data-wc-tab="absent"]' ).click();
			return fetch.mock.calls.length;
		}

		beforeEach( () => {
			vi.useFakeTimers();
		} );

		afterEach( () => {
			vi.useRealTimers();
		} );

		it( 'returns only after 4 s held with the pointer, never on an early release or a secondary button', async () => {
			const calls = await listed( [ reply( 200, state( { absent: { mode: 'return', list: [ item( { state: 'returned', can_return: false } ) ] } } ) ) ] );
			pointer( returnButton(), 'pointerdown', { button: 2 } );
			expect( returnButton().classList.contains( 'is-holding' ) ).toBe( false );

			pointer( returnButton(), 'pointerdown', { button: 0 } );
			expect( returnButton().classList.contains( 'is-holding' ) ).toBe( true );
			vi.advanceTimersByTime( 3900 );
			pointer( returnButton(), 'pointerup' );
			expect( returnButton().classList.contains( 'is-holding' ) ).toBe( false );
			vi.advanceTimersByTime( 5000 );
			expect( fetch.mock.calls.length ).toBe( calls );

			// Leaving the button lets go, as a release does; its own label does not.
			pointer( returnButton(), 'pointerdown', { button: 0 } );
			pointer( returnButton(), 'pointerout', { relatedTarget: returnButton().querySelector( 'span' ) } );
			expect( returnButton().classList.contains( 'is-holding' ) ).toBe( true );
			pointer( returnButton(), 'pointerout', { relatedTarget: document.body } );
			expect( returnButton().classList.contains( 'is-holding' ) ).toBe( false );
			vi.advanceTimersByTime( 5000 );
			expect( fetch.mock.calls.length ).toBe( calls );

			pointer( returnButton(), 'pointerdown', { button: 0 } );
			vi.advanceTimersByTime( 4000 );
			await vi.waitFor( () => expect( fetch.mock.calls.length ).toBe( calls + 1 ) );
			expect( lastCall().url ).toBe( CONFIG.root + '/return' );
			expect( lastCall().body ).toEqual( { ticket: 21 } );
		} );

		it( 'holds from the keyboard: Space or Enter held 4 s, never a key repeat or an early key up', async () => {
			const calls = await listed();
			expect( key( returnButton(), 'keydown', 'Enter' ).defaultPrevented ).toBe( true );
			vi.advanceTimersByTime( 2000 );
			key( returnButton(), 'keyup', 'Enter' );
			vi.advanceTimersByTime( 4000 );
			expect( fetch.mock.calls.length ).toBe( calls );

			key( returnButton(), 'keydown', ' ' );
			vi.advanceTimersByTime( 1000 );
			key( returnButton(), 'keydown', ' ', { repeat: true } );
			key( returnButton(), 'keydown', 'a' );
			vi.advanceTimersByTime( 3000 );
			await vi.waitFor( () => expect( fetch.mock.calls.length ).toBe( calls + 1 ) );
			expect( lastCall().url ).toBe( CONFIG.root + '/return' );
		} );

		it( 'lets go when the button loses the focus', async () => {
			const calls = await listed();
			key( returnButton(), 'keydown', 'Enter' );
			returnButton().dispatchEvent( new FocusEvent( 'focusout', { bubbles: true } ) );
			expect( returnButton().classList.contains( 'is-holding' ) ).toBe( false );
			vi.advanceTimersByTime( 5000 );
			expect( fetch.mock.calls.length ).toBe( calls );
		} );

		it( 'keeps the held button through a redraw, and redraws once it is let go', async () => {
			const calls = await listed( [ reply( 200, state( { absent: { mode: 'return', list: [ item(), item( { id: 22, code: 'G009' } ) ] } } ) ) ] );
			const held = returnButton();
			pointer( held, 'pointerdown', { button: 0 } );
			await app.refresh();
			expect( returnButton() ).toBe( held, 'The poll waits while the operator holds.' );
			expect( held.classList.contains( 'is-holding' ) ).toBe( true );
			pointer( held, 'pointerup' );
			expect( root.querySelectorAll( '[data-wc-console="absent-list"] li' ) ).toHaveLength( 2 );
			expect( el( '[data-wc-field="absent-count"]' ).textContent ).toBe( '2' );
			expect( fetch.mock.calls.length ).toBe( calls + 1 );
		} );

		it( 'starts on no disabled or hidden button, and sends nothing once the button went disabled under the hold', async () => {
			const calls = await listed();
			returnButton().disabled = true;
			app.returnHold.start( returnButton() );
			expect( returnButton().classList.contains( 'is-holding' ) ).toBe( false );
			returnButton().disabled = false;
			app.returnHold.start( returnButton() );
			returnButton().disabled = true;
			vi.advanceTimersByTime( 4000 );
			await Promise.resolve();
			expect( fetch.mock.calls.length ).toBe( calls );
		} );

		it( 'ignores what is not a Return button', async () => {
			await listed();
			const row = el( '[data-wc-console="absent-list"] li' );
			pointer( row, 'pointerdown', { button: 0 } );
			key( row, 'keydown', 'Enter' );
			expect( returnButton().classList.contains( 'is-holding' ) ).toBe( false );
			const menu = pointer( returnButton(), 'contextmenu' );
			expect( menu.defaultPrevented ).toBe( true, 'A long press opens no menu.' );
			expect( pointer( row, 'contextmenu' ).defaultPrevented ).toBe( false );
		} );
	} );

	describe( 'the Next and Absent tabs (#510)', () => {
		function key( target, name ) {
			const event = new KeyboardEvent( 'keydown', { key: name, bubbles: true, cancelable: true } );
			target.dispatchEvent( event );
			return event;
		}

		it( 'goes back to Next on a call and on an Absent tab no longer offered', async () => {
			const seen = () => reply( 200, state( { absent: { mode: 'see', list: [ item() ] } } ) );
			start( [ seen(), seen(), seen(), reply( 200, state() ) ] );
			await app.refresh();
			el( '[data-wc-tab="absent"]' ).click();
			expect( el( '[data-wc-tab="absent"]' ).getAttribute( 'aria-selected' ) ).toBe( 'true' );
			expect( el( '[data-wc-tab="next"]' ).tabIndex ).toBe( -1 );
			await app.refresh();
			expect( app.tab() ).toBe( 'absent', 'A poll keeps the tab.' );
			await app.actions.call();
			expect( app.tab() ).toBe( 'next' );
			expect( el( '[data-wc-panel="next"]' ).hidden ).toBe( false );
			expect( el( '[data-wc-console="absent"]' ).hidden ).toBe( true );

			el( '[data-wc-tab="absent"]' ).click();
			await app.refresh();
			expect( app.tab() ).toBe( 'next', 'Absent turned off: back to Next.' );
			expect( el( '[data-wc-tab="absent"]' ).hidden ).toBe( true );
			expect( el( '[data-wc-console="absent"]' ).hidden ).toBe( true );
		} );

		it( 'moves between the tabs with the arrow keys, Home and End', async () => {
			start( [ reply( 200, state( { absent: { mode: 'see', list: [] } } ) ) ] );
			await app.refresh();
			const next = el( '[data-wc-tab="next"]' );
			const absent = el( '[data-wc-tab="absent"]' );
			next.focus();
			expect( key( next, 'ArrowRight' ).defaultPrevented ).toBe( true );
			expect( document.activeElement ).toBe( absent );
			expect( app.tab() ).toBe( 'absent' );
			key( absent, 'ArrowRight' );
			expect( app.tab() ).toBe( 'next' );
			key( next, 'ArrowLeft' );
			expect( app.tab() ).toBe( 'absent' );
			key( absent, 'Home' );
			expect( app.tab() ).toBe( 'next' );
			key( next, 'End' );
			expect( app.tab() ).toBe( 'absent' );
			expect( key( absent, 'a' ).defaultPrevented ).toBe( false );
			absent.blur();
			expect( key( el( '[role="tablist"]' ), 'ArrowRight' ).defaultPrevented ).toBe( false, 'Only from a tab.' );
		} );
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

	it( 'disables Return once its window has passed, on the server clock (#367)', async () => {
		start( [ reply( 200, state( { absent: { mode: 'return', list: [ item( { return_until: NOW + 60 } ), item( { id: 22, return_until: null } ) ] } } ) ) ] );
		await app.refresh();
		const rows = root.querySelectorAll( '[data-wc-console="absent-list"] li' );
		const button = rows[ 0 ].querySelector( '[data-wc-return]' );
		expect( button.hidden ).toBe( false );
		expect( button.disabled ).toBe( false );
		expect( button.getAttribute( 'data-wc-until' ) ).toBe( String( NOW + 60 ) );
		expect( rows[ 1 ].querySelector( '[data-wc-return]' ).hasAttribute( 'data-wc-until' ) ).toBe( false );

		clock = ( NOW + 30 ) * 1000;
		app.tick();
		expect( button.disabled ).toBe( false );

		clock = ( NOW + 61 ) * 1000;
		app.tick();
		expect( button.disabled ).toBe( true );
		expect( rows[ 0 ].querySelector( '[data-wc-field="why"]' ).textContent ).toBe( 'The time to return this ticket is over.' );
		expect( rows[ 0 ].querySelector( '[data-wc-field="why"]' ).hidden ).toBe( false );
		expect( rows[ 1 ].querySelector( '[data-wc-return]' ).disabled ).toBe( false, 'No window, nothing to expire.' );
	} );

	it( 'disables Return the server refuses, and hides it with no return left or in See mode (#367)', async () => {
		start( [ reply( 200, state( { absent: { mode: 'return', list: [ item( { can_return: false, reason: 'Not now.' } ), item( { id: 22, returns_left: 0, can_return: false } ), item( { id: 23, state: 'returned', can_return: false } ) ] } } ) ), reply( 200, state( { absent: { mode: 'see', list: [ item() ] } } ) ) ] );
		await app.refresh();
		const buttons = [ ...root.querySelectorAll( '[data-wc-console="absent-list"] [data-wc-return]' ) ];
		expect( buttons.map( ( button ) => button.hidden ) ).toEqual( [ false, true, true ] );
		expect( buttons[ 0 ].disabled ).toBe( true );
		await app.refresh();
		expect( el( '[data-wc-console="absent-list"] [data-wc-return]' ).hidden ).toBe( true );
	} );
} );

describe( 'returned tickets in the queue (#367)', () => {
	it( 'says where a returned ticket went back, as an ordinal of the page\'s language', async () => {
		document.documentElement.lang = 'en-US';
		const queue = [ ticket(), ticket( { id: 8, code: 'G002', back: 2 } ), ticket( { id: 9, code: 'G003', back: 1 } ), ticket( { id: 10, code: 'G006', back: 3 } ), ticket( { id: 11, code: 'G007', back: 4 } ) ];
		start( [ reply( 200, state( { queue } ) ) ] );
		await app.refresh();
		const labels = [ ...root.querySelectorAll( '[data-wc-console="queue"] [data-wc-field="returned"]' ) ];
		expect( labels.map( ( label ) => label.hidden ) ).toEqual( [ true, false, false, false, false ] );
		expect( labels.slice( 1 ).map( ( label ) => label.textContent ) ).toEqual( [ 'returned · back 2nd', 'returned · back 1st', 'returned · back 3rd', 'returned · back 4th' ] );
	} );

	it( 'falls back to the other form where the locale has no ordinal rules', async () => {
		document.documentElement.lang = 'not a locale!';
		start( [ reply( 200, state( { queue: [ ticket( { back: 2 } ) ] } ) ) ] );
		await app.refresh();
		expect( el( '[data-wc-console="queue"] [data-wc-field="returned"]' ).textContent ).toBe( 'returned · back 2th' );
		document.documentElement.lang = '';
	} );
} );

describe( 'closing a queue\'s or the location\'s day (#349, #579)', () => {
	function offer( extra = {} ) {
		return { queue: 4, name: 'Finance', allowed: true, refusal: null, why: '', waiting: 5, open_desks: 1, default_mode: 'carry', ...extra };
	}

	function close( extra = {} ) {
		return { location: null, queues: [ offer() ], pending: [], closed: false, closed_queues: [], open_queues: [ 'Finance' ], ...extra };
	}

	function pend( extra = {} ) {
		return { queue: 0, name: '', mode: 'carry', seconds_left: 15, by_me: true, can_undo: true, ...extra };
	}

	const entry = ( scope ) => el( `[data-wc-console="close-entry"][data-wc-close-scope="${ scope }"]` );
	const opener = ( scope ) => el( `[data-wc-action="close-open"][data-wc-close-scope="${ scope }"]` );

	function dialog() {
		return el( '[data-wc-console="close-dialog"]' );
	}

	function hold() {
		return el( '[data-wc-hold]' );
	}

	function key( target, type, name, extra = {} ) {
		const event = new KeyboardEvent( type, { key: name, bubbles: true, cancelable: true, ...extra } );
		target.dispatchEvent( event );
		return event;
	}

	function pointer( target, type, extra = {} ) {
		const event = new Event( type, { bubbles: true, cancelable: true } );
		Object.assign( event, extra );
		target.dispatchEvent( event );
		return event;
	}

	async function opened( extra = {}, answers = [], scope = 'queue' ) {
		start( [ reply( 200, state( { close: close( extra ) } ) ), ...answers ] );
		await app.refresh();
		opener( scope ).click();
	}

	it( 'words the counts', () => {
		expect( counted( 0, 'none', 'one', '%d many' ) ).toBe( 'none' );
		expect( counted( 1, 'none', 'one', '%d many' ) ).toBe( 'one' );
		expect( counted( 3, 'none', 'one', '%d many' ) ).toBe( '3 many' );
	} );

	it( 'offers no entry without a close in the state', async () => {
		start( [ reply( 200, state() ) ] );
		await app.refresh();
		expect( entry( 'queue' ).hidden ).toBe( true );
		expect( entry( 'location' ).hidden ).toBe( true );
		expect( opener( 'queue' ).disabled ).toBe( true );
		opener( 'queue' ).click();
		expect( dialog().hasAttribute( 'open' ) ).toBe( false );
	} );

	it( 'hides an entry with nothing to offer, and keeps the closed day', async () => {
		start( [
			reply( 200, state( { close: close( { queues: [] } ) } ) ),
			reply( 200, state( { close: close( { queues: [], closed: true } ) } ) ),
		] );
		await app.refresh();
		expect( entry( 'queue' ).hidden ).toBe( true );
		expect( entry( 'location' ).hidden ).toBe( true );
		expect( el( '[data-wc-state="closed"]' ).hidden ).toBe( true );
		await app.refresh();
		expect( el( '[data-wc-state="closed"]' ).hidden ).toBe( false );
		expect( el( '[data-wc-state="free"]' ).hidden ).toBe( true );
	} );

	it( 'enables the queue entry when one queue may close, and says why when none may', async () => {
		const refused = offer( { queue: 5, name: 'Front desk', allowed: false, why: 'This queue closes at 17:00.' } );
		start( [
			reply( 200, state( { close: close( { queues: [ refused, offer() ] } ) } ) ),
			reply( 200, state( { close: close( { queues: [ refused, offer( { allowed: false, why: 'Other desks are open.' } ) ] } ) } ) ),
		] );
		await app.refresh();
		expect( entry( 'queue' ).hidden ).toBe( false );
		expect( opener( 'queue' ).disabled ).toBe( false );
		expect( el( '[data-wc-field="close-why"]' ).hidden ).toBe( true );
		await app.refresh();
		expect( opener( 'queue' ).disabled ).toBe( true );
		expect( el( '[data-wc-field="close-why"]' ).hidden ).toBe( false );
		expect( el( '[data-wc-field="close-why"]' ).textContent ).toBe( 'This queue closes at 17:00.' );
		opener( 'queue' ).click();
		expect( dialog().hasAttribute( 'open' ) ).toBe( false );
	} );

	it( 'shows the location entry only when the state offers it, disabled with the reason', async () => {
		start( [
			reply( 200, state( { close: close( { location: offer( { queue: 0, name: 'Reception' } ) } ) } ) ),
			reply( 200, state( { close: close( { location: offer( { queue: 0, name: 'Reception', allowed: false, why: 'A ticket is being served.' } ) } ) } ) ),
		] );
		await app.refresh();
		expect( entry( 'location' ).hidden ).toBe( false );
		expect( opener( 'location' ).disabled ).toBe( false );
		await app.refresh();
		expect( opener( 'location' ).disabled ).toBe( true );
		expect( el( '[data-wc-field="close-location-why"]' ).textContent ).toBe( 'A ticket is being served.' );
		expect( el( '[data-wc-field="close-location-why"]' ).hidden ).toBe( false );
	} );

	it( 'opens the queue dialog with the counts and the queue\'s default chosen', async () => {
		await opened();
		expect( dialog().hasAttribute( 'open' ) ).toBe( true );
		expect( el( '[data-wc-field="close-title"]' ).textContent ).toBe( 'Close the queue\'s day' );
		expect( el( '[data-wc-close-for="queue"]' ).hidden ).toBe( false );
		expect( el( '[data-wc-close-for="location"]' ).hidden ).toBe( true );
		expect( el( '[data-wc-console="close-queues"]' ).hidden ).toBe( true, 'One queue needs no choice.' );
		expect( el( '[data-wc-field="close-counts"]' ).textContent ).toBe( '5 tickets waiting · 1 desk still open' );
		expect( el( 'input[value="carry"]' ).checked ).toBe( true );
		expect( el( 'input[value="discard"]' ).checked ).toBe( false );
		expect( document.activeElement ).toBe( el( 'input[value="carry"]' ) );
		expect( el( '[data-wc-field="close-refused"]' ).hidden ).toBe( true );
		expect( hold().disabled ).toBe( false );
	} );

	it( 'words one ticket and no other desk, and preselects Discard', async () => {
		await opened( { queues: [ offer( { waiting: 1, open_desks: 0, default_mode: 'discard' } ) ] } );
		expect( el( '[data-wc-field="close-counts"]' ).textContent ).toBe( '1 ticket waiting · No other desk open' );
		expect( el( 'input[value="discard"]' ).checked ).toBe( true );
	} );

	it( 'opens the location dialog from its own entry', async () => {
		await opened( { location: offer( { queue: 0, name: 'Reception', waiting: 9, open_desks: 2, default_mode: 'discard' } ) }, [], 'location' );
		expect( el( '[data-wc-field="close-title"]' ).textContent ).toBe( 'Close the location\'s day' );
		expect( el( '[data-wc-close-for="location"]' ).hidden ).toBe( false );
		expect( el( '[data-wc-close-for="queue"]' ).hidden ).toBe( true );
		expect( el( '[data-wc-field="close-counts"]' ).textContent ).toBe( '9 tickets waiting · 2 desks still open' );
		expect( el( 'input[value="discard"]' ).checked ).toBe( true );
	} );

	it( 'never opens a refused location close', async () => {
		await opened( { location: offer( { queue: 0, allowed: false } ) }, [], 'location' );
		expect( dialog().hasAttribute( 'open' ) ).toBe( false );
	} );

	it( 'lets a desk of several queues choose which, a refused one saying why', async () => {
		const front = offer( { queue: 1, name: 'Front desk', allowed: false, why: 'This queue closes at 17:00.' } );
		const finance = offer( { queue: 4, name: 'Finance', waiting: 2, open_desks: 0, default_mode: 'discard' } );
		const archive = offer( { queue: 6, name: 'Archive', waiting: 7, open_desks: 3, default_mode: 'carry' } );
		await opened( { queues: [ front, finance, archive ] } );
		expect( el( '[data-wc-console="close-queues"]' ).hidden ).toBe( false );
		const radios = [ ...root.querySelectorAll( '[data-wc-close-queue]' ) ];
		expect( radios.map( ( radio ) => radio.value ) ).toEqual( [ '1', '4', '6' ] );
		expect( radios.map( ( radio ) => radio.disabled ) ).toEqual( [ true, false, false ] );
		expect( radios.map( ( radio ) => radio.checked ) ).toEqual( [ false, true, false ], 'The first queue that may close is chosen.' );
		expect( radios[ 0 ].parentElement.textContent ).toBe( 'Front desk · This queue closes at 17:00.' );
		expect( radios[ 1 ].parentElement.textContent ).toBe( 'Finance' );
		expect( document.activeElement ).toBe( radios[ 1 ] );
		expect( el( '[data-wc-field="close-counts"]' ).textContent ).toBe( '2 tickets waiting · No other desk open' );
		expect( el( 'input[value="discard"]' ).checked ).toBe( true );

		radios[ 2 ].click();
		expect( el( '[data-wc-field="close-counts"]' ).textContent ).toBe( '7 tickets waiting · 3 desks still open' );
		expect( el( 'input[value="carry"]' ).checked ).toBe( true );
		expect( root.querySelector( '[data-wc-close-queue][value="6"]' ).checked ).toBe( true );
	} );

	it( 'names a refused queue alone when the state gives no reason', async () => {
		await opened( { queues: [ offer(), offer( { queue: 6, name: 'Archive', allowed: false } ) ] } );
		expect( root.querySelector( '[data-wc-close-queue][value="6"]' ).parentElement.textContent ).toBe( 'Archive' );
	} );

	it( 'closes on Esc and on Cancel, and gives the focus back to its entry', async () => {
		await opened();
		key( dialog(), 'keydown', 'Escape' );
		expect( dialog().hasAttribute( 'open' ) ).toBe( false );
		expect( document.activeElement ).toBe( opener( 'queue' ) );
		opener( 'queue' ).click();
		el( '[data-wc-action="close-cancel"]' ).click();
		expect( dialog().hasAttribute( 'open' ) ).toBe( false );
		opener( 'queue' ).click();
		dialog().dispatchEvent( new Event( 'cancel', { cancelable: true } ) );
		expect( dialog().hasAttribute( 'open' ) ).toBe( false );
	} );

	it( 'uses the browser\'s modal dialog where it has one', async () => {
		const box = el( '[data-wc-console="close-dialog"]' );
		box.showModal = vi.fn( () => box.setAttribute( 'open', '' ) );
		box.close = vi.fn();
		await opened();
		expect( box.showModal ).toHaveBeenCalled();
		el( '[data-wc-action="close-cancel"]' ).click();
		expect( box.close ).toHaveBeenCalled();
		expect( box.hasAttribute( 'open' ) ).toBe( false );
	} );

	it( 'keeps Tab inside the dialog', async () => {
		await opened();
		const cancel = el( '[data-wc-action="close-cancel"]' );
		cancel.focus();
		expect( key( dialog(), 'keydown', 'Tab' ).defaultPrevented ).toBe( true );
		expect( document.activeElement ).toBe( el( 'input[value="discard"]' ) );
		expect( key( dialog(), 'keydown', 'Tab', { shiftKey: true } ).defaultPrevented ).toBe( true );
		expect( document.activeElement ).toBe( cancel );
		hold().focus();
		expect( key( dialog(), 'keydown', 'Tab' ).defaultPrevented ).toBe( false );
	} );

	describe( 'the hold', () => {
		beforeEach( () => {
			vi.useFakeTimers();
		} );

		afterEach( () => {
			vi.useRealTimers();
		} );

		it( 'does nothing on a tap or an early release, and closes the queue after 4 s with the chosen mode', async () => {
			await opened( {}, [ reply( 200, state( { close: close( { queues: [], pending: [ pend( { queue: 4, name: 'Finance', mode: 'discard' } ) ] } ) } ) ) ] );
			const calls = fetch.mock.calls.length;
			const click = new MouseEvent( 'click', { bubbles: true, cancelable: true } );
			hold().dispatchEvent( click );
			expect( click.defaultPrevented ).toBe( true );

			pointer( hold(), 'pointerdown', { button: 0 } );
			expect( hold().classList.contains( 'is-holding' ) ).toBe( true );
			vi.advanceTimersByTime( 3900 );
			pointer( hold(), 'pointerup' );
			expect( hold().classList.contains( 'is-holding' ) ).toBe( false );
			vi.advanceTimersByTime( 5000 );
			expect( fetch.mock.calls.length ).toBe( calls );

			// A secondary button never starts it.
			pointer( hold(), 'pointerdown', { button: 2 } );
			expect( hold().classList.contains( 'is-holding' ) ).toBe( false );

			el( 'input[value="discard"]' ).click();
			// Closing the day clears the ticket just issued (#516).
			el( '[data-wc-console="issued"]' ).hidden = false;
			pointer( hold(), 'pointerdown', { button: 0 } );
			vi.advanceTimersByTime( 4000 );
			await vi.waitFor( () => expect( dialog().hasAttribute( 'open' ) ).toBe( false ) );
			expect( el( '[data-wc-console="issued"]' ).hidden ).toBe( true );
			const { url, options, body } = lastCall();
			expect( url ).toBe( CONFIG.root + '/close' );
			expect( options.method ).toBe( 'POST' );
			expect( body ).toEqual( { mode: 'discard', queue: 4 } );
		} );

		it( 'closes the location with queue 0', async () => {
			await opened( { location: offer( { queue: 0, name: 'Reception' } ) }, [ reply( 200, state( { close: close( { closed: true } ) } ) ) ], 'location' );
			app.hold.start();
			vi.advanceTimersByTime( 4000 );
			await vi.waitFor( () => expect( dialog().hasAttribute( 'open' ) ).toBe( false ) );
			expect( lastCall().body ).toEqual( { mode: 'carry', queue: 0 } );
		} );

		it( 'closes the queue chosen in the dialog', async () => {
			await opened( { queues: [ offer(), offer( { queue: 6, name: 'Archive' } ) ] }, [ reply( 200, state( { close: close() } ) ) ] );
			root.querySelector( '[data-wc-close-queue][value="6"]' ).click();
			app.hold.start();
			vi.advanceTimersByTime( 4000 );
			await vi.waitFor( () => expect( dialog().hasAttribute( 'open' ) ).toBe( false ) );
			expect( lastCall().body ).toEqual( { mode: 'carry', queue: 6 } );
		} );

		it( 'holds from the keyboard: Space or Enter held 4 s, never a key repeat or an early key up', async () => {
			await opened( {}, [ reply( 200, state( { close: close( { queues: [], closed: true } ) } ) ) ] );
			const calls = fetch.mock.calls.length;
			const down = key( hold(), 'keydown', 'Enter' );
			expect( down.defaultPrevented ).toBe( true );
			vi.advanceTimersByTime( 2000 );
			key( hold(), 'keyup', 'Enter' );
			vi.advanceTimersByTime( 4000 );
			expect( fetch.mock.calls.length ).toBe( calls );

			key( hold(), 'keydown', ' ' );
			vi.advanceTimersByTime( 1000 );
			key( hold(), 'keydown', ' ', { repeat: true } );
			key( hold(), 'keydown', 'a' );
			vi.advanceTimersByTime( 3000 );
			await vi.waitFor( () => expect( fetch.mock.calls.length ).toBe( calls + 1 ) );
			expect( lastCall().body ).toEqual( { mode: 'carry', queue: 4 } );
		} );

		it( 'uses the hold the page names', async () => {
			start( [ reply( 200, state( { close: close() } ) ) ], { hold: 1000 } );
			await app.refresh();
			opener( 'queue' ).click();
			const calls = fetch.mock.calls.length;
			app.hold.start();
			vi.advanceTimersByTime( 1000 );
			await vi.waitFor( () => expect( fetch.mock.calls.length ).toBe( calls + 1 ) );
		} );

		it( 'closes the dialog on a refusal, which the notice says', async () => {
			await opened( {}, [ reply( 409, { message: 'A ticket is being served. Finish it first.' } ) ] );
			app.hold.start();
			vi.advanceTimersByTime( 4000 );
			await vi.waitFor( () => expect( dialog().hasAttribute( 'open' ) ).toBe( false ) );
			expect( el( '[data-wc-console="notice"]' ).hidden ).toBe( false );
			expect( el( '[data-wc-console="notice-text"]' ).textContent ).toBe( 'A ticket is being served. Finish it first.' );
		} );
	} );

	it( 'disables the hold and says why when a redraw refuses while open', async () => {
		await opened( {}, [
			reply( 200, state( { close: close( { queues: [ offer( { allowed: false, why: 'A ticket is being served.' } ) ] } ) } ) ),
			reply( 200, state( { close: close( { queues: [ offer( { allowed: false } ) ] } ) } ) ),
		] );
		app.hold.start();
		await app.refresh();
		expect( dialog().hasAttribute( 'open' ) ).toBe( true );
		expect( hold().disabled ).toBe( true );
		expect( hold().classList.contains( 'is-holding' ) ).toBe( false );
		expect( el( '[data-wc-field="close-refused"]' ).textContent ).toBe( 'A ticket is being served.' );
		expect( el( '[data-wc-field="close-refused"]' ).hidden ).toBe( false );
		// A tap on the disabled hold does not start it.
		app.hold.start();
		expect( hold().classList.contains( 'is-holding' ) ).toBe( false );
		// A refusal with no words falls back to the closed day.
		await app.refresh();
		expect( el( '[data-wc-field="close-refused"]' ).textContent ).toBe( 'The day is already closed' );
	} );

	it( 'closes the dialog when the desk is gone, or its offer is', async () => {
		await opened( {}, [ reply( 200, state( { desk: null, close: null } ) ) ] );
		await app.refresh();
		expect( dialog().hasAttribute( 'open' ) ).toBe( false );
		await opened( {}, [ reply( 200, state( { close: close( { queues: [] } ) } ) ) ] );
		expect( dialog().hasAttribute( 'open' ) ).toBe( true );
		await app.refresh();
		expect( dialog().hasAttribute( 'open' ) ).toBe( false );
	} );

	it( 'shows the location\'s day closed with Undo while it lasts, counting down, and posts the undo', async () => {
		start( [ reply( 200, state( { close: close( { queues: [], pending: [ pend() ] } ) } ) ), reply( 200, state( { close: close() } ) ) ] );
		await app.refresh();
		expect( el( '[data-wc-console="close-pending"]' ).hidden ).toBe( false );
		expect( el( '[data-wc-field="close-pending-text"]' ).textContent ).toBe( 'Location\'s day closed' );
		expect( el( '[data-wc-field="close-left"]' ).textContent ).toBe( '15 s left to undo' );
		expect( el( '[data-wc-action="close-undo"]' ).hidden ).toBe( false );
		expect( el( '[data-wc-state="closed"]' ).hidden ).toBe( false );
		expect( el( '[data-wc-state="free"]' ).hidden ).toBe( true );
		expect( el( '[data-wc-action="issue-open"]' ).hidden ).toBe( true );

		clock += 6000;
		app.tick();
		expect( el( '[data-wc-field="close-left"]' ).textContent ).toBe( '9 s left to undo' );

		el( '[data-wc-action="close-undo"]' ).click();
		await vi.waitFor( () => expect( el( '[data-wc-console="close-pending"]' ).hidden ).toBe( true ) );
		const { url, options, body } = lastCall();
		expect( url ).toBe( CONFIG.root + '/close/undo' );
		expect( options.method ).toBe( 'POST' );
		expect( body ).toEqual( { queue: 0 } );
		expect( el( '[data-wc-state="closed"]' ).hidden ).toBe( true );
		expect( el( '[data-wc-state="free"]' ).hidden ).toBe( false );
		expect( el( '[data-wc-action="issue-open"]' ).hidden ).toBe( false );
	} );

	it( 'names a queue\'s close in Undo, which undoes that queue, and the desk still calls the rest', async () => {
		start( [
			reply( 200, state( { close: close( { queues: [], pending: [ pend( { queue: 4, name: 'Finance' } ) ], closed_queues: [ 'Finance' ], open_queues: [ 'Archive' ] } ) } ) ),
			reply( 200, state( { close: close() } ) ),
		] );
		await app.refresh();
		expect( el( '[data-wc-field="close-pending-text"]' ).textContent ).toBe( 'Day of the queue Finance closed' );
		expect( el( '[data-wc-state="closed"]' ).hidden ).toBe( true );
		expect( el( '[data-wc-state="free"]' ).hidden ).toBe( false );
		const card = el( '[data-wc-state="queues-closed"]' );
		expect( card.hidden ).toBe( false );
		expect( card.querySelector( '[data-wc-field="queues-closed"]' ).textContent ).toBe( 'The day of the queue Finance is closed' );
		expect( card.querySelector( '[data-wc-field="queues-open"]' ).textContent ).toBe( 'This desk still calls Archive.' );
		el( '[data-wc-action="close-undo"]' ).click();
		await vi.waitFor( () => expect( el( '[data-wc-console="close-pending"]' ).hidden ).toBe( true ) );
		expect( lastCall().body ).toEqual( { queue: 4 } );
		expect( card.hidden ).toBe( true );
	} );

	it( 'names the queues in the term the desk\'s location gives them, and keeps the page\'s own without one (#583)', async () => {
		const terms = {
			closeTitle: 'Close the sector\'s day',
			closed: 'Day of the sector %s closed',
			isClosed: 'The day of the sector %s is closed',
			noneOpen: 'Every sector of this desk is closed for the day.',
			which: 'Which sector',
			closeNote: 'Issuing and calling stop at once for this sector. For 15 seconds you can undo it.',
		};
		start( [
			reply( 200, state( { terms, close: close( { queues: [], pending: [ pend( { queue: 4, name: 'Finance' } ) ], closed_queues: [ 'Finance' ], open_queues: [] } ) } ) ),
			reply( 200, state( { terms, close: close( { queues: [ offer(), offer( { queue: 5, name: 'Archive' } ) ] } ) } ) ),
			reply( 200, state( { terms: null, close: close( { queues: [], pending: [ pend( { queue: 4, name: 'Finance' } ) ], closed_queues: [ 'Finance' ], open_queues: [] } ) } ) ),
		] );
		await app.refresh();
		expect( el( '[data-wc-field="close-pending-text"]' ).textContent ).toBe( 'Day of the sector Finance closed' );
		const card = el( '[data-wc-state="queues-closed"]' );
		expect( card.querySelector( '[data-wc-field="queues-closed"]' ).textContent ).toBe( 'The day of the sector Finance is closed' );
		expect( card.querySelector( '[data-wc-field="queues-open"]' ).textContent ).toBe( 'Every sector of this desk is closed for the day.' );
		expect( el( '[data-wc-field="close-queue-label"]' ).textContent ).toBe( 'Close the sector\'s day' );
		expect( el( '[data-wc-field="close-which"]' ).textContent ).toBe( 'Which sector' );
		expect( el( '[data-wc-field="close-queue-note"]' ).textContent ).toBe( terms.closeNote );
		await app.refresh();
		opener( 'queue' ).click();
		expect( el( '[data-wc-field="close-title"]' ).textContent ).toBe( 'Close the sector\'s day' );
		await app.refresh();
		expect( el( '[data-wc-field="close-pending-text"]' ).textContent ).toBe( 'Day of the queue Finance closed', 'A state without terms keeps the page\'s strings.' );
		expect( el( '[data-wc-field="close-queue-label"]' ).textContent ).toBe( 'Close the sector\'s day', 'What the page printed stays until a state names another.' );
	} );

	it( 'treats a desk whose every queue closed as a closed day, without the location\'s card', async () => {
		start( [ reply( 200, state( { close: close( { queues: [], closed_queues: [ 'Finance', 'Archive' ], open_queues: [] } ) } ) ) ] );
		await app.refresh();
		expect( el( '[data-wc-state="free"]' ).hidden ).toBe( true );
		expect( el( '[data-wc-action="issue-open"]' ).hidden ).toBe( true );
		expect( el( '[data-wc-state="closed"]' ).hidden ).toBe( true );
		const card = el( '[data-wc-state="queues-closed"]' );
		expect( card.hidden ).toBe( false );
		expect( card.querySelector( '[data-wc-field="queues-closed"]' ).textContent ).toBe( 'The day of the queue Finance, Archive is closed' );
		expect( card.querySelector( '[data-wc-field="queues-open"]' ).textContent ).toBe( 'Every queue of this desk is closed for the day.' );
	} );

	it( 'hides the queues card while a ticket is served, and under the location\'s closed day', async () => {
		start( [
			reply( 200, state( { serving: ticket( { called_at: NOW - 30 } ), close: close( { closed_queues: [ 'Finance' ] } ) } ) ),
			reply( 200, state( { close: close( { closed: true, closed_queues: [ 'Finance' ] } ) } ) ),
		] );
		await app.refresh();
		expect( el( '[data-wc-state="queues-closed"]' ).hidden ).toBe( true );
		await app.refresh();
		expect( el( '[data-wc-state="queues-closed"]' ).hidden ).toBe( true );
		expect( el( '[data-wc-state="closed"]' ).hidden ).toBe( false );
	} );

	it( 'offers no Undo to an operator who may not undo', async () => {
		start( [ reply( 200, state( { close: close( { pending: [ pend( { mode: 'discard', seconds_left: 10, by_me: false, can_undo: false } ) ] } ) } ) ) ] );
		await app.refresh();
		expect( el( '[data-wc-console="close-pending"]' ).hidden ).toBe( false );
		expect( el( '[data-wc-action="close-undo"]' ).hidden ).toBe( true );
		expect( el( '[data-wc-field="close-left"]' ).textContent ).toBe( '' );
	} );

	it( 'asks for the settled state once the Undo window is spent, then shows the closed day', async () => {
		start( [
			reply( 200, state( { close: close( { queues: [], pending: [ pend( { seconds_left: 2 } ) ] } ) } ) ),
			reply( 200, state( { next: null, close: close( { queues: [], closed: true } ) } ) ),
		] );
		await app.refresh();
		const calls = fetch.mock.calls.length;
		clock += 3000;
		app.tick();
		expect( el( '[data-wc-action="close-undo"]' ).hidden ).toBe( true );
		await vi.waitFor( () => expect( fetch.mock.calls.length ).toBe( calls + 1 ) );
		await vi.waitFor( () => expect( el( '[data-wc-console="close-pending"]' ).hidden ).toBe( true ) );
		expect( el( '[data-wc-state="closed"]' ).hidden ).toBe( false );
		expect( el( '[data-wc-action="call"]' ).closest( '[hidden]' ) ).not.toBeNull();
		// Asked once: another tick at once asks nothing more.
		app.tick();
		expect( fetch.mock.calls.length ).toBe( calls + 1 );
	} );

	it( 'says on the desk list that a close released the desk', async () => {
		start( [ reply( 200, state( { desk: null, close: null, released: true } ) ), reply( 200, state( { desk: null, close: null, released: false } ) ) ] );
		await app.refresh();
		expect( el( '[data-wc-console="released"]' ).hidden ).toBe( false );
		await app.refresh();
		expect( el( '[data-wc-console="released"]' ).hidden ).toBe( true );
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

describe( 'the new-ticket alert (#547)', () => {
	const ALERT = { id: '9-1700000000', text: 'New ticket in the queue.' };

	// A fake audio context that records the notes it is asked to play.
	function audio( running ) {
		const notes = [];
		const param = () => ( { value: 0, setValueAtTime: vi.fn(), exponentialRampToValueAtTime: vi.fn() } );
		return {
			notes,
			ctx: {
				state: running ? 'running' : 'suspended',
				currentTime: 0,
				destination: {},
				createGain: () => ( { gain: param(), connect: vi.fn() } ),
				createOscillator: () => {
					const oscillator = { frequency: param(), connect: vi.fn(), start: ( at ) => notes.push( { at, frequency: oscillator.frequency.value } ), stop: vi.fn() };
					return oscillator;
				},
			},
		};
	}

	function wakeConsole( answers, sound ) {
		fetch = vi.fn( () => answers.length > 1 ? answers.shift() : answers[ 0 ] );
		app = createConsole( { root, config: CONFIG, fetch, now: () => clock, location, audio: () => ( sound ? sound.ctx : null ) } );
		return app;
	}

	const band = () => el( '[data-wc-console="wake"]' );
	const takesStatus = () => el( '[data-wc-state="free"]' ).classList.contains( 'is-wake' );

	afterEach( () => {
		vi.useRealTimers();
	} );

	it( 'plays the panel\'s own notes', () => {
		expect( WAKE_NOTES ).toEqual( panelVoice.WAKE_NOTES );
	} );

	it( 'shows a new alert once, with its notes, and hides it after its time', async () => {
		vi.useFakeTimers();
		const sound = audio( true );
		wakeConsole( [ reply( 200, state( { wake: null } ) ), reply( 200, state( { wake: ALERT, open_desks: 3 } ) ), reply( 200, state( { wake: ALERT, open_desks: 4 } ) ) ], sound );
		await app.refresh();
		expect( band().hidden ).toBe( true );

		await app.refresh();
		expect( band().hidden ).toBe( false );
		expect( takesStatus() ).toBe( true );
		expect( el( '[data-wc-console="wake-text"]' ).textContent ).toBe( ALERT.text );
		expect( sound.notes.map( ( note ) => note.frequency ) ).toEqual( WAKE_NOTES.map( ( note ) => note.frequency ) );

		// The same alert in a later answer neither plays nor keeps the band.
		await app.refresh();
		expect( sound.notes ).toHaveLength( 2 );
		await vi.advanceTimersByTimeAsync( WAKE_FOR - 1 );
		expect( band().hidden ).toBe( false );
		await vi.advanceTimersByTimeAsync( 1 );
		expect( band().hidden ).toBe( true );
		expect( takesStatus() ).toBe( false );
	} );

	it( 'only plays the notes while the desk serves a ticket (#551)', async () => {
		const sound = audio( true );
		const serving = ticket( { called_at: NOW } );
		wakeConsole( [ reply( 200, state( { wake: null, serving, next: null } ) ), reply( 200, state( { wake: ALERT, serving, next: null, open_desks: 3 } ) ) ], sound );
		await app.refresh();
		await app.refresh();
		expect( sound.notes ).toHaveLength( WAKE_NOTES.length );
		expect( band().hidden ).toBe( true );
		expect( takesStatus() ).toBe( false );
		expect( el( '[data-wc-state="serving"]' ).hidden ).toBe( false );
	} );

	it( 'leaves when the desk starts serving, whoever called (#551)', async () => {
		wakeConsole( [ reply( 200, state( { wake: null } ) ), reply( 200, state( { wake: ALERT, open_desks: 3 } ) ), reply( 200, state( { wake: ALERT, serving: ticket( { called_at: NOW } ), next: null, open_desks: 4 } ) ) ], null );
		await app.refresh();
		await app.refresh();
		expect( takesStatus() ).toBe( true );
		await app.refresh();
		expect( band().hidden ).toBe( true );
		expect( takesStatus() ).toBe( false );
	} );

	it( 'does not show an alert already there when the console opens', async () => {
		const sound = audio( true );
		wakeConsole( [ reply( 200, state( { wake: ALERT } ) ) ], sound );
		await app.refresh();
		expect( band().hidden ).toBe( true );
		expect( sound.notes ).toHaveLength( 0 );
	} );

	it( 'shows the next alert after one ends, and stays silent until sound is allowed', async () => {
		const sound = audio( false );
		const later = { id: '10-1700000100', text: 'Another.' };
		wakeConsole( [ reply( 200, state( { wake: null } ) ), reply( 200, state( { wake: ALERT, open_desks: 3 } ) ), reply( 200, state( { wake: null, open_desks: 4 } ) ), reply( 200, state( { wake: later, open_desks: 5 } ) ) ], sound );
		await app.refresh();
		await app.refresh();
		expect( band().hidden ).toBe( false );
		expect( sound.notes ).toHaveLength( 0 );
		await app.refresh();
		await app.refresh();
		expect( el( '[data-wc-console="wake-text"]' ).textContent ).toBe( 'Another.' );
	} );

	it( 'leaves when this operator calls a ticket', async () => {
		vi.useFakeTimers();
		wakeConsole( [ reply( 200, state( { wake: null } ) ), reply( 200, state( { wake: ALERT, open_desks: 3 } ) ), reply( 200, state( { wake: ALERT, serving: ticket( { called_at: NOW } ), next: null } ) ) ], null );
		await app.refresh();
		await app.refresh();
		expect( band().hidden ).toBe( false );
		el( '[data-wc-action="call"]' ).click();
		await vi.advanceTimersByTimeAsync( 0 );
		expect( lastCall().url ).toBe( CONFIG.root + '/call' );
		expect( band().hidden ).toBe( true );
	} );

	it( 'keeps the card when the call is refused', async () => {
		wakeConsole( [ reply( 200, state( { wake: null } ) ), reply( 200, state( { wake: ALERT, open_desks: 3 } ) ), reply( 409, { code: 'x', message: 'Taken' } ) ], null );
		await app.refresh();
		await app.refresh();
		await app.actions.call();
		expect( band().hidden ).toBe( false );
	} );
} );

describe( 'sound on the console (#547)', () => {
	it( 'makes the audio context on the first touch and resumes it after', () => {
		const made = [];
		const win = {
			document,
			location,
			waitcastConsole: CONFIG,
			fetch: vi.fn( () => new Promise( () => {} ) ),
			setInterval: vi.fn(),
			AudioContext: function () {
				this.state = 'suspended';
				this.resume = vi.fn();
				made.push( this );
			},
		};
		boot( win );
		expect( made ).toHaveLength( 0 );
		document.dispatchEvent( new Event( 'pointerdown' ) );
		expect( made ).toHaveLength( 1 );
		expect( made[ 0 ].resume ).toHaveBeenCalledTimes( 1 );
		document.dispatchEvent( new Event( 'keydown' ) );
		expect( made ).toHaveLength( 1 );
		expect( made[ 0 ].resume ).toHaveBeenCalledTimes( 2 );
	} );
} );

describe( 'the change signal (#518)', () => {
	const SIGNAL = { url: 'https://example.test/wp-content/uploads/waitcast-signal/x.txt', heartbeat: 30 };

	function text( value ) {
		return Promise.resolve( { ok: true, status: 200, text: () => Promise.resolve( value ) } );
	}

	function withSignal( extra ) {
		const routes = [];
		const reads = [];
		let signal = '100';
		fetch = vi.fn( ( url ) => {
			if ( url.startsWith( SIGNAL.url ) ) {
				reads.push( url );
				return text( signal );
			}
			routes.push( url );
			return reply( 200, state( { signal: SIGNAL, ...( extra || {} ) } ) );
		} );
		app = createConsole( { root, config: CONFIG, fetch, now: () => clock, location } );
		return { routes, reads, move: ( value ) => {
			signal = value;
		} };
	}

	it( 'asks the route only when the signal moves', async () => {
		const loop = withSignal();
		await app.refresh();
		expect( app.signalled() ).toBe( true );
		await app.beat();
		expect( loop.reads ).toHaveLength( 1 );
		expect( loop.reads[ 0 ] ).toMatch( /\?v=\d+$/ );
		expect( loop.routes ).toHaveLength( 2 );
		await app.beat();
		await app.beat();
		expect( loop.reads ).toHaveLength( 3 );
		expect( loop.routes ).toHaveLength( 2 );
		loop.move( '200' );
		await app.beat();
		expect( loop.routes ).toHaveLength( 3 );
	} );

	it( 'asks the route at the heartbeat, and only then during a pause', async () => {
		const loop = withSignal( { pause: { reason: 'break', label: 'Break', since: NOW, desk: 'Desk 1', back: true } } );
		await app.refresh();
		await app.beat();
		expect( loop.reads ).toHaveLength( 0 );
		expect( loop.routes ).toHaveLength( 1 );
		clock += 29_000;
		await app.beat();
		expect( loop.routes ).toHaveLength( 1 );
		clock += 1_000;
		await app.beat();
		expect( loop.routes ).toHaveLength( 2 );
	} );

	it( 'falls back to the route when the signal cannot be read', async () => {
		const loop = withSignal();
		await app.refresh();
		loop.move( 'oops' );
		await app.beat();
		await app.beat();
		expect( loop.routes ).toHaveLength( 3 );
	} );

	it( 'does nothing without a signal, which leaves the poll to boot', async () => {
		start( [ reply( 200, state() ) ] );
		await app.refresh();
		expect( app.signalled() ).toBe( false );
		await app.beat();
		expect( fetch ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'leaves the poll to boot for a signal without a heartbeat (#687)', async () => {
		start( [ reply( 200, state( { signal: { url: 'https://example.org/signal/x.txt', heartbeat: 0 } } ) ) ] );
		await app.refresh();
		expect( app.signalled() ).toBe( false );
		await app.beat();
		expect( fetch ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'boots with the signal loop in place of the poll', async () => {
		vi.useFakeTimers();
		const win = {
			document,
			location,
			waitcastConsole: { ...CONFIG, poll: 5 },
			fetch: vi.fn( ( url ) => ( url.startsWith( SIGNAL.url ) ? text( '100' ) : reply( 200, state( { signal: SIGNAL } ) ) ) ),
			setInterval: ( fn, ms ) => setInterval( fn, ms ),
		};
		boot( win );
		await vi.advanceTimersByTimeAsync( 0 );
		const routes = () => win.fetch.mock.calls.filter( ( call ) => ! call[ 0 ].startsWith( SIGNAL.url ) ).length;
		await vi.advanceTimersByTimeAsync( SIGNAL_EVERY );
		expect( routes() ).toBe( 2 );
		await vi.advanceTimersByTimeAsync( 20_000 );
		expect( routes() ).toBe( 2 );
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

describe( 'the pages of the lists (#534)', () => {
	const page = ( number, total ) => ( { page: number, total, size: 10 } );

	it( 'hides the pager while a list fits one page', async () => {
		start( [ reply( 200, state( { queue_page: page( 1, 7 ) } ) ) ] );
		await app.refresh();
		expect( el( '[data-wc-pager="next"]' ).hidden ).toBe( true );
		expect( el( '[data-wc-pager="absent"]' ).hidden ).toBe( true );
	} );

	it( 'turns the Next list a page and keeps it on every poll and action', async () => {
		start( [
			reply( 200, state( { queue_page: page( 1, 25 ) } ) ),
			reply( 200, state( { queue_page: page( 2, 25 ) } ) ),
			reply( 200, state( { queue_page: page( 2, 25 ) } ) ),
			reply( 200, state( { queue_page: page( 2, 24 ) } ) ),
		] );
		await app.refresh();
		const nav = el( '[data-wc-pager="next"]' );
		const back = nav.querySelector( '[data-wc-step="-1"]' );
		const forth = nav.querySelector( '[data-wc-step="1"]' );
		expect( nav.hidden ).toBe( false );
		expect( nav.querySelector( '[data-wc-field="range"]' ).textContent ).toBe( '1–10 of 25' );
		expect( back.disabled ).toBe( true );
		expect( forth.disabled ).toBe( false );
		expect( lastCall().url ).toBe( CONFIG.root );

		forth.click();
		await vi.waitFor( () => expect( nav.querySelector( '[data-wc-field="range"]' ).textContent ).toBe( '11–20 of 25' ) );
		expect( lastCall().url ).toBe( CONFIG.root + '?next_page=2' );
		expect( back.disabled ).toBe( false );

		await app.refresh();
		expect( lastCall().url ).toBe( CONFIG.root + '?next_page=2' );

		el( '[data-wc-action="call"]' ).click();
		await vi.waitFor( () => expect( lastCall().url ).toBe( CONFIG.root + '/call?next_page=2' ) );
	} );

	it( 'turns the page even while a poll is on its way, and drops that poll', async () => {
		let answer;
		const slow = new Promise( ( resolve ) => {
			answer = resolve;
		} );
		start( [
			reply( 200, state( { queue_page: page( 1, 25 ) } ) ),
			slow,
			reply( 200, state( { queue_page: page( 2, 25 ) } ) ),
		] );
		await app.refresh();
		const polled = app.refresh();
		const nav = el( '[data-wc-pager="next"]' );
		nav.querySelector( '[data-wc-step="1"]' ).click();
		await vi.waitFor( () => expect( nav.querySelector( '[data-wc-field="range"]' ).textContent ).toBe( '11–20 of 25' ) );
		answer( { ok: true, status: 200, json: () => Promise.resolve( state( { queue_page: page( 1, 25 ) } ) ) } );
		await polled;
		expect( nav.querySelector( '[data-wc-field="range"]' ).textContent ).toBe( '11–20 of 25' );
	} );

	it( 'follows the page the site answers, the last one past the end', async () => {
		start( [ reply( 200, state( { queue_page: page( 3, 25 ) } ) ), reply( 200, state( { queue_page: page( 1, 5 ) } ) ) ] );
		await app.refresh();
		const nav = el( '[data-wc-pager="next"]' );
		expect( nav.querySelector( '[data-wc-field="range"]' ).textContent ).toBe( '21–25 of 25' );
		expect( nav.querySelector( '[data-wc-step="1"]' ).disabled ).toBe( true );
		await app.refresh();
		expect( lastCall().url ).toBe( CONFIG.root + '?next_page=3' );
		expect( nav.hidden ).toBe( true );
		await app.refresh();
		expect( lastCall().url ).toBe( CONFIG.root );
	} );

	it( 'pages the Absent list on its own and counts every absent ticket on its tab', async () => {
		const item = ( id, extra = {} ) => ( { id, code: 'G0' + id, priority: false, name: '', service: 'Enrolment', state: 'absent', absent_at: NOW - 60, returns_left: 1, ahead: 0, can_return: true, reason: '', return_until: null, ...extra } );
		const absent = ( number ) => ( { mode: 'return', list: [ item( 11 ), item( 12, { state: 'returned' } ) ], page: page( number, 13 ), absent: 12 } );
		start( [ reply( 200, state( { absent: absent( 1 ) } ) ), reply( 200, state( { absent: absent( 2 ) } ) ) ] );
		await app.refresh();
		expect( el( '[data-wc-field="absent-count"]' ).textContent ).toBe( '12' );
		const nav = el( '[data-wc-pager="absent"]' );
		expect( nav.hidden ).toBe( false );
		nav.querySelector( '[data-wc-step="1"]' ).click();
		await vi.waitFor( () => expect( nav.querySelector( '[data-wc-field="range"]' ).textContent ).toBe( '11–13 of 13' ) );
		expect( lastCall().url ).toBe( CONFIG.root + '?absent_page=2' );
		expect( el( '[data-wc-pager="next"]' ).hidden ).toBe( true );
	} );
} );

describe( 'the console, what its first lines decide (#802)', () => {
	it( 'counts a whole minute, and a whole hour, as such', () => {
		expect( duration( 60, STRINGS ) ).toBe( '1 min' );
		expect( duration( 3600, STRINGS ) ).toBe( '1 h 00' );
	} );

	it( 'writes a time on the site\'s clock, not the computer\'s', () => {
		expect( timeOf( Date.UTC( 2023, 0, 1, 14, 5 ) / 1000, { locale: 'pt-BR', timezone: 'America/Sao_Paulo' } ) ).toBe( '11:05' );
	} );

	it( 'sends JSON only with a body, and asks for JSON always', async () => {
		start( [ reply( 200, state() ) ] );
		await app.refresh();
		expect( lastCall().options.headers.Accept ).toBe( 'application/json' );
		expect( lastCall().options.headers ).not.toHaveProperty( 'Content-Type' );
		expect( lastCall().options ).not.toHaveProperty( 'body' );
		el( '[data-wc-action="issue-open"]' ).click();
		el( '[data-wc-console="issue-service"]' ).value = '2';
		el( '[data-wc-console="issue"]' ).dispatchEvent( new Event( 'submit', { cancelable: true } ) );
		await vi.waitFor( () => expect( fetch ).toHaveBeenCalledTimes( 2 ) );
		expect( lastCall().options.headers[ 'Content-Type' ] ).toBe( 'application/json' );
		expect( lastCall().options.headers.Accept ).toBe( 'application/json' );
	} );

	it( 'adds the page to an address that already has a query', async () => {
		start( [ reply( 200, state( { queue_page: { page: 2, pages: 3, per: 10, total: 25 } } ) ) ], { root: 'https://example.test/?rest_route=/waitcast/v1/console' } );
		await app.refresh();
		await app.refresh();
		expect( lastCall().url ).toBe( 'https://example.test/?rest_route=/waitcast/v1/console&next_page=2' );
	} );

	it( 'gives back each control the state it had before a request', async () => {
		start( [ reply( 200, state() ) ] );
		await app.refresh();
		const kept = document.createElement( 'button' );
		kept.disabled = true;
		const open = document.createElement( 'button' );
		root.append( kept, open );
		let added = null;
		fetch.mockImplementationOnce( () => {
			// A control drawn disabled while the request runs keeps its state.
			added = document.createElement( 'button' );
			added.disabled = true;
			root.append( added );
			return reply( 200, state() );
		} );
		await app.actions.recall();
		expect( kept.disabled ).toBe( true );
		expect( open.disabled ).toBe( false );
		expect( added.disabled ).toBe( true );
		expect( kept.hasAttribute( 'data-wc-was-disabled' ) ).toBe( false );
	} );

	it( 'leaves an empty sign-in link where the page has no address', async () => {
		location = { href: '', assign: vi.fn() };
		start( [ reply( 401, { code: 'rest_forbidden', message: 'No' } ) ] );
		await app.refresh();
		expect( el( '[data-wc-console="notice-link"]' ).hidden ).toBe( false );
		expect( el( '[data-wc-console="notice-link"]' ).getAttribute( 'href' ) ).toBe( '' );
	} );

	it( 'draws without a field the template left out', async () => {
		el( '[data-wc-field="desk"]' ).remove();
		start( [ reply( 200, state() ) ] );
		await expect( app.refresh() ).resolves.toBeTruthy();
		expect( el( '[data-wc-field="location"]' ).textContent ).toBe( 'Reception' );
	} );

	it( 'issues a ticket with no way to draw its QR, and a page with no place for it', async () => {
		const issued = { ...state(), issued: { code: 'P009', follow: 'https://example.org/waitcast/follow/#tok' } };
		start( [ reply( 200, state() ), reply( 201, issued ) ] );
		await app.refresh();
		el( '[data-wc-action="issue-open"]' ).click();
		el( '[data-wc-console="issue-service"]' ).value = '2';
		el( '[data-wc-console="issue"]' ).dispatchEvent( new Event( 'submit', { cancelable: true } ) );
		await vi.waitFor( () => expect( el( '[data-wc-console="issued"]' ).hidden ).toBe( false ) );
		expect( el( '[data-wc-console="follow"]' ).hidden ).toBe( true );

		el( '[data-wc-console="follow"]' ).remove();
		start( [ reply( 200, state() ), reply( 201, issued ) ] );
		await app.refresh();
		el( '[data-wc-action="issue-open"]' ).click();
		el( '[data-wc-console="issue-service"]' ).value = '2';
		el( '[data-wc-console="issue"]' ).dispatchEvent( new Event( 'submit', { cancelable: true } ) );
		await vi.waitFor( () => expect( el( '[data-wc-console="issued"]' ).hidden ).toBe( false ) );
	} );

	it( 'draws no QR as it moves on', async () => {
		const qr = vi.fn( ( text, doc ) => doc.createElementNS( 'http://www.w3.org/2000/svg', 'svg' ) );
		start( [ reply( 200, state() ), reply( 200, state( { serving: ticket( { called_at: NOW } ), next: null } ) ) ] );
		app = createConsole( { root, config: CONFIG, fetch, now: () => clock, location, qr } );
		await app.refresh();
		await app.actions.call();
		expect( qr ).not.toHaveBeenCalled();
		expect( el( '[data-wc-console="follow"]' ).hidden ).toBe( true );
	} );

	it( 'plays each note of the alert at its time, shaped and heard', async () => {
		const ALERT = { id: '9-1700000000', text: 'New ticket in the queue.' };
		const made = [];
		const destination = {};
		const param = () => ( { value: 0, setValueAtTime: vi.fn(), exponentialRampToValueAtTime: vi.fn() } );
		const ctx = {
			state: 'running',
			currentTime: 5,
			destination,
			createGain: () => {
				const gain = { gain: param(), connect: vi.fn() };
				made.push( { gain } );
				return gain;
			},
			createOscillator: () => {
				const oscillator = { type: '', frequency: param(), connect: vi.fn(), start: vi.fn(), stop: vi.fn() };
				made[ made.length ] = { oscillator };
				return oscillator;
			},
		};
		fetch = vi.fn( () => reply( 200, state( { wake: null } ) ) );
		app = createConsole( { root, config: CONFIG, fetch, now: () => clock, location, audio: () => ctx } );
		await app.refresh();
		fetch.mockImplementation( () => reply( 200, state( { wake: ALERT, open_desks: 3 } ) ) );
		await app.refresh();
		const oscillators = made.filter( ( entry ) => entry.oscillator ).map( ( entry ) => entry.oscillator );
		const gains = made.filter( ( entry ) => entry.gain ).map( ( entry ) => entry.gain );
		expect( oscillators ).toHaveLength( WAKE_NOTES.length );
		WAKE_NOTES.forEach( ( note, i ) => {
			const at = 5 + note.at;
			const oscillator = oscillators[ i ];
			const gain = gains[ i ];
			expect( oscillator.type ).toBe( 'sine' );
			expect( oscillator.frequency.value ).toBe( note.frequency );
			expect( gain.gain.setValueAtTime ).toHaveBeenCalledWith( 0.0001, at );
			expect( gain.gain.exponentialRampToValueAtTime.mock.calls[ 0 ][ 1 ] ).toBeCloseTo( at + 0.08 );
			expect( gain.gain.exponentialRampToValueAtTime.mock.calls[ 1 ] ).toEqual( [ 0.0001, expect.closeTo( at + 0.9 ) ] );
			expect( oscillator.connect ).toHaveBeenCalledWith( gain );
			expect( gain.connect ).toHaveBeenCalledWith( destination );
			expect( oscillator.start ).toHaveBeenCalledWith( at );
			expect( oscillator.stop ).toHaveBeenCalledWith( at + 1 );
		} );
	} );
} );

describe( 'the console\'s answers and its lists of choices (#802)', () => {
	afterEach( () => {
		vi.useRealTimers();
	} );

	it( 'gives a second alert its own time on the screen', async () => {
		vi.useFakeTimers();
		const one = { id: '9-1700000000', text: 'One.' };
		const two = { id: '10-1700000100', text: 'Two.' };
		start( [ reply( 200, state( { wake: null } ) ), reply( 200, state( { wake: one, open_desks: 3 } ) ), reply( 200, state( { wake: two, open_desks: 4 } ) ) ] );
		await app.refresh();
		await app.refresh();
		await vi.advanceTimersByTimeAsync( WAKE_FOR / 2 );
		await app.refresh();
		await vi.advanceTimersByTimeAsync( WAKE_FOR / 2 + 1 );
		expect( el( '[data-wc-console="wake"]' ).hidden ).toBe( false, 'The first alert\'s time went with it.' );
		expect( el( '[data-wc-console="wake-text"]' ).textContent ).toBe( 'Two.' );
	} );

	it( 'asks for the absent list\'s page it is on', async () => {
		start( [ reply( 200, state( { absent: { mode: 'list', list: [], page: { page: 2, pages: 3, per: 10, total: 25 } } } ) ) ] );
		await app.refresh();
		await app.refresh();
		expect( lastCall().url ).toBe( CONFIG.root + '?absent_page=2' );
		expect( lastCall().options.method ).toBe( 'GET' );
	} );

	it( 'says the site did not answer for a failure without a status', async () => {
		fetch = vi.fn( () => Promise.reject( new Error( 'network down' ) ) );
		app = createConsole( { root, config: CONFIG, fetch, now: () => clock, location } );
		await app.refresh();
		expect( el( '[data-wc-console="notice-text"]' ).textContent ).toBe( 'The site did not answer.' );
	} );

	it( 'takes the site\'s clock and clears a notice from an answer that changes nothing else', async () => {
		start( [ reply( 200, state() ), reply( 500, { message: 'Down' } ), reply( 200, state( { now: NOW + 600 } ) ) ] );
		await app.refresh();
		expect( el( '[data-wc-field="next-wait"]' ).textContent ).toBe( 'waiting 15 min' );
		await app.refresh();
		expect( el( '[data-wc-console="notice"]' ).hidden ).toBe( false );
		await app.refresh();
		expect( el( '[data-wc-console="notice"]' ).hidden ).toBe( true );
		expect( el( '[data-wc-console="notice-text"]' ).textContent ).toBe( '' );
		expect( el( '[data-wc-field="next-wait"]' ).textContent ).toBe( 'waiting 25 min', 'Drawn again on the site\'s new time.' );
	} );

	it( 'draws a priority mark without an icon to put in it, and the whole icon when there is one', async () => {
		el( '[data-wc-console="priority-icon"]' ).innerHTML = '<svg class="wc-console-priority"><path d="M0 0"></path></svg>';
		start( [ reply( 200, state() ) ] );
		await app.refresh();
		expect( root.querySelector( '[data-wc-console="queue"] .wc-console-level svg path' ) ).not.toBeNull();

		el( '[data-wc-console="priority-icon"]' ).remove();
		start( [ reply( 200, state( { now: NOW + 1, open_desks: 5 } ) ) ] );
		await expect( app.refresh() ).resolves.toBeTruthy();
		expect( root.querySelector( '[data-wc-console="queue"] .wc-console-level' ) ).not.toBeNull();
	} );

	it( 'counts the general tickets alone without priority levels', async () => {
		start( [ reply( 200, state( { tiers: undefined } ) ) ] );
		await app.refresh();
		expect( el( '[data-wc-field="counts"]' ).textContent ).toBe( '5 general' );
	} );

	it( 'lists the desks to choose, each with its name', async () => {
		const desks = [ { id: 3, label: 'Desk 1', location: 'Reception' }, { id: 4, label: 'Desk 2', location: 'Reception', taken: true } ];
		start( [ reply( 200, state( { desk: null, desks } ) ) ] );
		await app.refresh();
		const list = el( '[data-wc-console="desks"]' );
		expect( list.childNodes ).toHaveLength( 2 );
		expect( [ ...list.children ].map( ( button ) => button.querySelector( '[data-wc-field="label"]' ).textContent ) ).toEqual( [ 'Desk 1', 'Desk 2' ] );
	} );

	it( 'offers every service to issue, first chosen, and keeps the one chosen', async () => {
		start( [ reply( 200, state() ), reply( 200, state( { open_desks: 5 } ) ) ] );
		await app.refresh();
		const select = el( '[data-wc-console="issue-service"]' );
		expect( select.childNodes ).toHaveLength( 2 );
		expect( select.value ).toBe( '1' );
		select.value = '2';
		await app.refresh();
		expect( select.value ).toBe( '2' );
	} );

	it( 'forwards only to the other services, under the sectors that have any, and drops a choice that left', async () => {
		const serving = ticket( { called_at: NOW - 30 } );
		const services = [ { id: 1, name: 'Enrolment', queue: 10 }, { id: 2, name: 'Documents', queue: 20 } ];
		const sectors = [ { id: 10, name: 'Front', place: '' }, { id: 20, name: 'Back', place: '' }, { id: 30, name: 'Empty', place: '' } ];
		start( [ reply( 200, state( { serving, services, sectors } ) ), reply( 200, state( { serving, services: [ services[ 0 ] ], sectors, open_desks: 5 } ) ) ] );
		await app.refresh();
		const box = el( '[data-wc-console="forward-to"]' );
		expect( [ ...box.childNodes ].map( ( node ) => node.textContent ) ).toEqual( [ 'Back', 'Documents' ] );
		const input = box.querySelector( 'input' );
		expect( input.name ).toBe( 'wc-console-forward-to' );
		expect( input.closest( 'label' ).className ).toBe( 'wc-console-option' );
		input.checked = true;
		input.dispatchEvent( new window.Event( 'change', { bubbles: true } ) );
		expect( el( '[data-wc-console="forward-go"]' ).disabled ).toBe( false );

		await app.refresh();
		expect( box.childNodes ).toHaveLength( 0 );
		expect( el( '[data-wc-console="forward-go"]' ).disabled ).toBe( true, 'The service chosen left: nothing to forward to.' );
	} );

	it( 'keeps the reason chosen through a redraw, and none until one is', async () => {
		const reasons = [ { id: 'doc', label: 'Missing document' }, { id: 'sign', label: 'Signature' } ];
		const serving = ticket( { called_at: NOW - 30 } );
		start( [ reply( 200, state( { serving, forward_reasons: reasons } ) ), reply( 200, state( { serving, forward_reasons: reasons, open_desks: 5 } ) ), reply( 200, state( { serving, forward_reasons: reasons, open_desks: 6 } ) ) ] );
		await app.refresh();
		const select = el( '[data-wc-console="forward-reason"]' );
		expect( select.childNodes ).toHaveLength( 3 );
		expect( select.value ).toBe( '' );
		await app.refresh();
		expect( select.value ).toBe( '' );
		select.value = 'doc';
		await app.refresh();
		expect( select.value ).toBe( 'doc' );
	} );

	it( 'reads a ticket that was not forwarded by its service alone', async () => {
		start( [ reply( 200, state( { serving: ticket( { called_at: NOW - 30 } ) } ) ) ] );
		await app.refresh();
		expect( el( '[data-wc-field="detail"]' ).textContent ).toBe( 'Enrolment' );
	} );
} );

describe( 'the console\'s work screen, drawn from each answer (#802)', () => {
	const absentItem = ( extra = {} ) => ( { id: 21, code: 'G002', priority: false, name: 'Ana S.', service: 'Enrolment', state: 'absent', absent_at: NOW - 300, returns_left: 1, ahead: 0, can_return: true, reason: '', ...extra } );

	it( 'draws without a closed card, and closes the issue panel once the day is closed', async () => {
		el( '[data-wc-state="closed"]' ).remove();
		start( [ reply( 200, state() ), reply( 200, state( { close: { closed: true } } ) ) ] );
		await app.refresh();
		el( '[data-wc-action="issue-open"]' ).click();
		expect( el( '[data-wc-console="issue"]' ).hidden ).toBe( false );
		await app.refresh();
		expect( el( '[data-wc-console="issue"]' ).hidden ).toBe( true );
		expect( el( '[data-wc-action="issue-open"]' ).getAttribute( 'aria-expanded' ) ).toBe( 'false' );
	} );

	it( 'keeps the final-absence question only while the ticket served is a final absence', async () => {
		const final = ticket( { called_at: NOW - 30, returns_left: 0, final_absence: true } );
		start( [ reply( 200, state( { serving: final } ) ), reply( 200, state( { serving: final, open_desks: 5 } ) ), reply( 200, state( { serving: { ...final, final_absence: false } } ) ) ] );
		await app.refresh();
		await app.actions.absent();
		const confirm = el( '[data-wc-console="absent-confirm"]' );
		expect( confirm.hidden ).toBe( false );
		await app.refresh();
		expect( confirm.hidden ).toBe( false );
		await app.refresh();
		expect( confirm.hidden ).toBe( true );
	} );

	it( 'hides the Absent button when the answer has no absent list at all', async () => {
		start( [ reply( 200, state( { serving: ticket( { called_at: NOW - 30 } ), absent: undefined } ) ) ] );
		await app.refresh();
		expect( el( '[data-wc-action="absent"]' ).hidden ).toBe( true );
		expect( el( '[data-wc-tab="absent"]' ).hidden ).toBe( true );
	} );

	it( 'clears what moved once a ticket is served, and closes the forward once none is', async () => {
		const serving = ticket( { called_at: NOW - 30, name: 'Ana S.' } );
		start( [ reply( 200, state() ), reply( 200, state( { serving } ) ), reply( 200, state() ) ] );
		await app.refresh();
		el( '[data-wc-console="moved-text"]' ).textContent = 'G001 forwarded.';
		el( '[data-wc-console="moved"]' ).hidden = false;
		await app.refresh();
		expect( el( '[data-wc-console="moved"]' ).hidden ).toBe( true );
		expect( el( '[data-wc-state="serving"] [data-wc-field="name"]' ).textContent ).toBe( 'Ana S.' );
		expect( el( '[data-wc-console="forward-reason-box"]' ).hidden ).toBe( true, 'No reasons in the answer: no box.' );
		el( '[data-wc-action="forward-open"]' ).click();
		expect( el( '[data-wc-console="forward"]' ).hidden ).toBe( false );
		await app.refresh();
		expect( el( '[data-wc-console="forward"]' ).hidden ).toBe( true );
	} );

	it( 'says when the last ticket finished, or was called, or now', async () => {
		const at = ( instant ) => timeOf( instant, CONFIG );
		start( [
			reply( 200, state( { last: { code: 'G003', absent: false, called_at: NOW - 6000, finished_at: NOW - 3000 } } ) ),
			reply( 200, state( { last: { code: 'G003', absent: true, called_at: NOW - 6000, finished_at: null } } ) ),
			reply( 200, state( { last: { code: 'G003', absent: true, called_at: null, finished_at: null } } ) ),
			reply( 200, state( { last: null } ) ),
		] );
		const last = () => el( '[data-wc-state="free"] [data-wc-field="last"]' ).textContent;
		await app.refresh();
		expect( last() ).toBe( 'Last: G003 finished at ' + at( NOW - 3000 ) );
		await app.refresh();
		expect( last() ).toBe( 'Last: G003 absent at ' + at( NOW - 6000 ) );
		await app.refresh();
		expect( last() ).toBe( 'Last: G003 absent at ' + at( NOW ) );
		await app.refresh();
		expect( last() ).toBe( '' );
	} );

	it( 'reads the next ticket without a name by its service alone', async () => {
		start( [ reply( 200, state( { next: ticket( { name: '' } ) } ) ) ] );
		await app.refresh();
		expect( el( '[data-wc-field="next-text"]' ).textContent ).toBe( 'Enrolment' );
	} );

	it( 'writes each figure of the day, and the open desks alone without a rule', async () => {
		start( [ reply( 200, state( { figures: { finished: 12, absent: 4, wait_mean: null, service_mean: 3600 }, rule: null } ) ) ] );
		await app.refresh();
		expect( el( '[data-wc-field="absent"]' ).textContent ).toBe( '4' );
		expect( el( '[data-wc-field="wait-mean"]' ).textContent ).toBe( '—' );
		expect( el( '[data-wc-field="service-mean"]' ).textContent ).toBe( '1 h 00' );
		expect( el( '[data-wc-field="open-desks"]' ).textContent ).toBe( 'Open desks: 2' );
	} );

	it( 'draws each waiting ticket once, with its service, its name and nothing it does not carry', async () => {
		start( [ reply( 200, state() ), reply( 200, state( { open_desks: 5 } ) ) ] );
		await app.refresh();
		await app.refresh();
		const rows = root.querySelectorAll( '[data-wc-console="queue"] li' );
		expect( el( '[data-wc-console="queue"]' ).childNodes ).toHaveLength( 2 );
		expect( rows[ 0 ].querySelector( '[data-wc-field="service"]' ).textContent ).toBe( 'Enrolment' );
		expect( rows[ 0 ].querySelector( '[data-wc-field="name"]' ).textContent ).toBe( 'Maria S. O.' );
		expect( rows[ 0 ].querySelector( '[data-wc-field="returned"]' ).textContent ).toBe( '' );
	} );

	it( 'draws a waiting ticket in a row without the returned and reclassified marks', async () => {
		el( '[data-wc-console="queue-template"]' ).innerHTML = '<li><span data-wc-field="code"></span><span data-wc-field="service"></span><span data-wc-field="name"></span><span data-wc-field="wait"></span></li>';
		start( [ reply( 200, state( { queue: [ ticket( { back: 1, reclassified: true } ) ] } ) ) ] );
		await expect( app.refresh() ).resolves.toBeTruthy();
		expect( root.querySelectorAll( '[data-wc-console="queue"] li' ) ).toHaveLength( 1 );
	} );

	it( 'draws an absent ticket with no time by its returns alone, and its rows once', async () => {
		start( [ reply( 200, state( { absent: { mode: 'return', list: [ absentItem( { absent_at: null, returns_left: 2 } ) ] } } ) ), reply( 200, state( { absent: { mode: 'return', list: [ absentItem( { absent_at: null, returns_left: 2 } ) ] }, open_desks: 5 } ) ) ] );
		await app.refresh();
		await app.refresh();
		const rows = root.querySelectorAll( '[data-wc-console="absent-list"] li' );
		expect( el( '[data-wc-console="absent-list"]' ).childNodes ).toHaveLength( 1 );
		expect( rows[ 0 ].querySelector( '[data-wc-field="when"]' ).textContent ).toBe( '2 returns left' );
		expect( rows[ 0 ].querySelector( '[data-wc-field="service"]' ).textContent ).toBe( 'Enrolment' );
		expect( rows[ 0 ].querySelector( '[data-wc-field="why"]' ).textContent ).toBe( '' );
		expect( rows[ 0 ].classList.contains( 'is-returned' ) ).toBe( false );
	} );

	it( 'drops a return\'s deadline the ticket no longer has, and marks a returned one', async () => {
		start( [
			reply( 200, state( { absent: { mode: 'return', list: [ absentItem( { return_until: NOW + 60 } ) ] } } ) ),
			reply( 200, state( { absent: { mode: 'return', list: [ absentItem( { return_until: null } ), absentItem( { id: 22, state: 'returned', ahead: 2 } ) ] } } ) ),
		] );
		await app.refresh();
		expect( el( '[data-wc-return="21"]' ).getAttribute( 'data-wc-until' ) ).toBe( String( NOW + 60 ) );
		await app.refresh();
		expect( el( '[data-wc-return="21"]' ).hasAttribute( 'data-wc-until' ) ).toBe( false );
		const rows = root.querySelectorAll( '[data-wc-console="absent-list"] li' );
		expect( rows[ 0 ].classList.contains( 'is-returned' ) ).toBe( false );
		expect( rows[ 1 ].classList.contains( 'is-returned' ) ).toBe( true );
	} );

	it( 'goes back to Next when the Absent tab leaves, and stays on Absent while it is there', async () => {
		const list = { mode: 'see', list: [ absentItem() ] };
		start( [ reply( 200, state( { absent: list } ) ), reply( 200, state( { absent: list, open_desks: 5 } ) ), reply( 200, state() ) ] );
		await app.refresh();
		el( '[data-wc-tab="absent"]' ).click();
		await app.refresh();
		expect( el( '[data-wc-panel="next"]' ).hidden ).toBe( true );
		expect( el( '[data-wc-tab="next"]' ).getAttribute( 'aria-selected' ) ).toBe( 'false' );
		await app.refresh();
		expect( el( '[data-wc-panel="next"]' ).hidden ).toBe( false );
		expect( el( '[data-wc-tab="absent"]' ).getAttribute( 'aria-selected' ) ).toBe( 'false' );
	} );

	it( 'turns a page back, never below the first, and not while busy', async () => {
		const page = ( number ) => ( { page: number, total: 25, size: 10 } );
		start( [ reply( 200, state( { queue_page: page( 3 ) } ) ), reply( 200, state( { queue_page: page( 2 ) } ) ) ] );
		await app.refresh();
		const back = el( '[data-wc-pager="next"] [data-wc-step="-1"]' );
		expect( back.getAttribute( 'data-wc-edge' ) ).toBe( '0' );
		expect( el( '[data-wc-pager="next"] [data-wc-step="1"]' ).getAttribute( 'data-wc-edge' ) ).toBe( '1' );
		back.click();
		expect( back.disabled ).toBe( true, 'Busy while the page turns.' );
		back.removeAttribute( 'disabled' );
		back.click();
		await vi.waitFor( () => expect( el( '[data-wc-pager="next"] [data-wc-field="range"]' ).textContent ).toBe( '11–20 of 25' ) );
		expect( fetch ).toHaveBeenCalledTimes( 2 );
		expect( lastCall().url ).toBe( CONFIG.root + '?next_page=2' );
		expect( lastCall().options.method ).toBe( 'GET' );
	} );

	it( 'turns no page of a list it does not know', async () => {
		start( [ reply( 200, state() ) ] );
		await app.refresh();
		const odd = document.createElement( 'button' );
		odd.setAttribute( 'data-wc-page', 'toString' );
		odd.setAttribute( 'data-wc-step', '1' );
		root.appendChild( odd );
		odd.click();
		expect( fetch ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'draws a list without its pager', async () => {
		el( '[data-wc-pager="next"]' ).remove();
		start( [ reply( 200, state( { queue_page: { page: 2, total: 25, size: 10 } } ) ) ] );
		await expect( app.refresh() ).resolves.toBeTruthy();
	} );
} );

describe( 'the console\'s screens, clock and requests (#802)', () => {
	const absentItem = ( extra = {} ) => ( { id: 21, code: 'G002', priority: false, name: 'Ana S.', service: 'Enrolment', state: 'absent', absent_at: NOW - 300, returns_left: 1, ahead: 0, can_return: true, reason: '', ...extra } );
	const submit = () => el( '[data-wc-console="issue"]' ).dispatchEvent( new Event( 'submit', { cancelable: true } ) );

	afterEach( () => {
		document.documentElement.lang = '';
	} );

	it( 'draws a served ticket on a page without the moved line', async () => {
		el( '[data-wc-console="moved"]' ).remove();
		start( [ reply( 200, state( { serving: ticket( { called_at: NOW - 30 } ) } ) ) ] );
		await expect( app.refresh() ).resolves.toBeTruthy();
	} );

	it( 'draws each pause reason once, as a plain button, and none without a list', async () => {
		start( [ reply( 200, state() ), reply( 200, state( { open_desks: 5 } ) ), reply( 200, state( { reasons: undefined } ) ) ] );
		await app.refresh();
		await app.refresh();
		const buttons = root.querySelectorAll( '[data-wc-console="reasons"] button' );
		expect( buttons ).toHaveLength( 2 );
		expect( buttons[ 0 ].type ).toBe( 'button' );
		expect( buttons[ 0 ].className ).toBe( 'wc-btn wc-btn-neutral' );
		await app.refresh();
		expect( el( '[data-wc-console="reasons"]' ).childNodes ).toHaveLength( 0 );
	} );

	it( 'closes the pause panel once the desk is paused', async () => {
		const pause = { reason: 'lunch', label: 'Lunch', since: NOW - 600, desk: 'Desk 1', back: true };
		start( [ reply( 200, state() ), reply( 200, state( { desk: null, pause } ) ) ] );
		await app.refresh();
		el( '[data-wc-action="pause-open"]' ).click();
		await app.refresh();
		expect( el( '[data-wc-console="pause"]' ).hidden ).toBe( true );
		expect( el( '[data-wc-action="pause-open"]' ).getAttribute( 'aria-expanded' ) ).toBe( 'false' );
	} );

	it( 'answers an action that fails before any answer, and ticks with nothing to draw', async () => {
		start( [ reply( 500, { message: 'Down' } ) ] );
		expect( () => app.tick() ).not.toThrow();
		await expect( app.actions.call() ).resolves.toBeNull();
		expect( el( '[data-wc-console="notice-text"]' ).textContent ).toBe( 'Down' );
	} );

	it( 'lists the desks on a page without the released line, and ticks without a desk', async () => {
		el( '[data-wc-console="released"]' ).remove();
		start( [ reply( 200, state( { desk: null, desks: [], released: true } ) ) ] );
		await expect( app.refresh() ).resolves.toBeTruthy();
		expect( () => app.tick() ).not.toThrow();
	} );

	it( 'ticks on a page without the absent list', async () => {
		el( '[data-wc-console="absent-list"]' ).remove();
		start( [ reply( 200, state() ) ] );
		await app.refresh();
		expect( () => app.tick() ).not.toThrow();
	} );

	it( 'keeps a return open up to its last second, and says why it closed only where it can be used', async () => {
		start( [
			reply( 200, state( { absent: { mode: 'return', list: [ absentItem( { return_until: NOW } ) ] } } ) ),
			reply( 200, state( { absent: { mode: 'see', list: [ absentItem( { return_until: NOW - 5 } ) ] } } ) ),
		] );
		await app.refresh();
		expect( el( '[data-wc-return="21"]' ).disabled ).toBe( false );
		clock += 1000;
		app.tick();
		expect( el( '[data-wc-return="21"]' ).disabled ).toBe( true );
		await app.refresh();
		const why = el( '[data-wc-console="absent-list"] [data-wc-field="why"]' );
		expect( why.textContent ).toBe( STRINGS.returnLate );
		expect( why.hidden ).toBe( true, 'See mode has no return button to explain.' );
	} );

	it( 'leaves the late reason empty and hidden where the page has no text for it', async () => {
		start( [ reply( 200, state( { absent: { mode: 'return', list: [ absentItem( { return_until: NOW - 5 } ) ] } } ) ) ], { strings: { ...STRINGS, returnLate: undefined } } );
		await app.refresh();
		const why = el( '[data-wc-console="absent-list"] [data-wc-field="why"]' );
		expect( why.textContent ).toBe( '' );
		expect( why.hidden ).toBe( true );
	} );

	it( 'reads the ordinal in English when the page names no language, and as a bare number without ordinal texts', async () => {
		start( [ reply( 200, state( { queue: [ ticket( { back: 2 } ) ] } ) ) ] );
		await app.refresh();
		expect( el( '[data-wc-console="queue"] [data-wc-field="returned"]' ).textContent ).toBe( 'returned · back 2nd' );

		const bare = { ...STRINGS };
		[ 'ordinalOne', 'ordinalTwo', 'ordinalFew', 'ordinalOther' ].forEach( ( key ) => delete bare[ key ] );
		start( [ reply( 200, state( { queue: [ ticket( { back: 2 } ) ] } ) ) ], { strings: bare } );
		await app.refresh();
		expect( el( '[data-wc-console="queue"] [data-wc-field="returned"]' ).textContent ).toBe( 'returned · back 2' );
	} );

	it( 'reads a refused issue of an ended session as signed out', async () => {
		start( [ reply( 200, state() ), reply( 403, { code: 'rest_forbidden', message: 'No' } ) ] );
		await app.refresh();
		el( '[data-wc-action="issue-open"]' ).click();
		expect( await app.issue() ).toBeNull();
		expect( el( '[data-wc-console="notice-text"]' ).textContent ).toBe( STRINGS.signedOut );
		expect( el( '[data-wc-console="issue-error"]' ).hidden ).toBe( true );
	} );

	it( 'issues a general ticket where no type is chosen, posting it, and closes the form\'s opener', async () => {
		start( [ reply( 200, state() ), reply( 201, { ...state(), issued: { code: 'G010' } } ) ] );
		await app.refresh();
		el( '[data-wc-action="issue-open"]' ).click();
		root.querySelectorAll( 'input[name="type"]' ).forEach( ( input ) => {
			input.checked = false;
		} );
		submit();
		await vi.waitFor( () => expect( el( '[data-wc-console="issued"]' ).hidden ).toBe( false ) );
		expect( lastCall().options.method ).toBe( 'POST' );
		expect( lastCall().body.type ).toBe( 'general' );
		expect( el( '[data-wc-action="issue-open"]' ).getAttribute( 'aria-expanded' ) ).toBe( 'false' );
	} );

	it( 'opens a panel whose opener the page left out', async () => {
		el( '[data-wc-action="forward-open"]' ).remove();
		const serving = ticket( { called_at: NOW - 30 } );
		start( [ reply( 200, state( { serving } ) ), reply( 200, state() ) ] );
		await expect( app.refresh() ).resolves.toBeTruthy();
		await expect( app.refresh() ).resolves.toBeTruthy();
		expect( el( '[data-wc-console="forward"]' ).hidden ).toBe( true );
	} );

	it( 'marks no ticket absent while none is served', async () => {
		start( [ reply( 200, state() ), reply( 200, state() ) ] );
		await app.refresh();
		await app.actions.absent();
		expect( lastCall().body ).toEqual( { ticket: 0 } );
	} );

	it( 'posts a call and hides the alert even when the call finds no ticket', async () => {
		const ALERT = { id: '9-1700000000', text: 'New ticket in the queue.' };
		start( [ reply( 200, state( { wake: null } ) ), reply( 200, state( { wake: ALERT, open_desks: 3 } ) ), reply( 200, state( { wake: ALERT, open_desks: 4, next: null } ) ) ] );
		await app.refresh();
		await app.refresh();
		expect( el( '[data-wc-console="wake"]' ).hidden ).toBe( false );
		await app.actions.call();
		expect( lastCall().options.method ).toBe( 'POST' );
		expect( el( '[data-wc-console="wake"]' ).hidden ).toBe( true );
	} );
} );

describe( 'the console\'s actions, holds, tabs and start (#802)', () => {
	const absentItem = ( extra = {} ) => ( { id: 21, code: 'G002', priority: false, name: 'Ana S.', service: 'Enrolment', state: 'absent', absent_at: NOW - 300, returns_left: 1, ahead: 0, can_return: true, reason: '', ...extra } );
	const listedAbsent = () => state( { absent: { mode: 'return', list: [ absentItem(), absentItem( { id: 22, code: 'G009' } ) ] } } );
	const returnButtons = () => root.querySelectorAll( '[data-wc-console="absent-list"] [data-wc-return]' );
	const holding = ( button ) => button.classList.contains( 'is-holding' );

	function fire( target, type, extra = {} ) {
		const event = new Event( type, { bubbles: true, cancelable: true } );
		Object.assign( event, extra );
		target.dispatchEvent( event );
		return event;
	}

	function errors() {
		const seen = [];
		const listener = ( event ) => {
			seen.push( event.error );
			event.preventDefault();
		};
		window.addEventListener( 'error', listener );
		return { seen, stop: () => window.removeEventListener( 'error', listener ) };
	}

	afterEach( () => {
		vi.useRealTimers();
	} );

	it( 'posts every action that changes the desk', async () => {
		const serving = ticket( { called_at: NOW - 30 } );
		start( [ reply( 200, state( { serving } ) ) ] );
		await app.refresh();
		await app.actions.recall();
		await app.actions.finish();
		await app.actions[ 'absent-confirm' ]();
		await app.actions.giveBack( 21 );
		await app.actions.resume();
		await app.actions[ 'close-undo' ]();
		await app.actions.end();
		root.querySelector( '[data-wc-reason]' ).click();
		await vi.waitFor( () => expect( lastCall().url ).toBe( CONFIG.root + '/pause' ) );
		const methods = fetch.mock.calls.slice( 1 ).map( ( [ , options ] ) => options.method );
		expect( methods ).toEqual( Array( 8 ).fill( 'POST' ) );
	} );

	it( 'posts the desk chosen', async () => {
		start( [ reply( 200, state( { desk: null, desks: [ { id: 3, label: 'Desk 1', location: 'Reception' } ] } ) ), reply( 200, state() ) ] );
		await app.refresh();
		el( '[data-wc-desk="3"]' ).click();
		await vi.waitFor( () => expect( fetch ).toHaveBeenCalledTimes( 2 ) );
		expect( lastCall().options.method ).toBe( 'POST' );
		expect( lastCall().url ).toBe( CONFIG.root + '/desk' );
	} );

	it( 'asks nothing of a console with no answer yet', () => {
		start( [ reply( 200, state() ) ] );
		expect( () => app.actions.absent() ).not.toThrow();
		expect( () => app.actions[ 'reclassify-open' ]() ).not.toThrow();
		expect( app.state() ).toBeNull();
	} );

	it( 'opens no reclassification for a ticket that may not take one, or with none served', async () => {
		start( [ reply( 200, state() ), reply( 200, state( { serving: ticket( { called_at: NOW - 30 } ) } ) ) ] );
		await app.refresh();
		expect( app.state().open_desks ).toBe( 2 );
		expect( () => app.actions[ 'reclassify-open' ]() ).not.toThrow();
		await app.refresh();
		app.actions[ 'reclassify-open' ]();
		expect( el( '[data-wc-console="reclassify"]' ).hidden ).toBe( true );
	} );

	it( 'closes the reclassification once it is done, even when the same ticket is still served', async () => {
		const serving = ticket( { called_at: NOW - 30, reclassify: true } );
		start( [ reply( 200, state( { serving } ) ) ] );
		await app.refresh();
		app.actions[ 'reclassify-open' ]();
		expect( el( '[data-wc-console="reclassify"]' ).hidden ).toBe( false );
		el( '[data-wc-console="reclassify-options"] input:not(:disabled)' ).checked = true;
		await app.actions.reclassify();
		expect( lastCall().options.method ).toBe( 'POST' );
		expect( el( '[data-wc-console="reclassify"]' ).hidden ).toBe( true );
	} );

	it( 'posts a forward to its route, and keeps the panel and the reason when it is refused', async () => {
		const reasons = [ { id: 'doc', label: 'Missing document' } ];
		const serving = ticket( { called_at: NOW - 30 } );
		start( [ reply( 200, state( { serving, forward_reasons: reasons } ) ), reply( 409, { code: 'x', message: 'Taken' } ), reply( 200, state() ) ] );
		await app.refresh();
		el( '[data-wc-action="forward-open"]' ).click();
		el( '[data-wc-console="forward-to"] input[value="2"]' ).checked = true;
		el( '[data-wc-console="forward-reason"]' ).value = 'doc';
		await app.actions.forward();
		expect( lastCall().url ).toBe( CONFIG.root + '/forward' );
		expect( lastCall().options.method ).toBe( 'POST' );
		expect( el( '[data-wc-console="forward"]' ).hidden ).toBe( false );
		expect( el( '[data-wc-console="forward-reason"]' ).value ).toBe( 'doc' );
		expect( el( '[data-wc-console="moved"]' ).hidden ).toBe( true );
		await app.actions.forward();
		expect( el( '[data-wc-action="forward-open"]' ).getAttribute( 'aria-expanded' ) ).toBe( 'false' );
	} );

	it( 'says on each opener whether its panel is open', async () => {
		start( [ reply( 200, state( { serving: ticket( { called_at: NOW - 30 } ) } ) ) ] );
		await app.refresh();
		const expanded = ( action ) => el( `[data-wc-action="${ action }"]` ).getAttribute( 'aria-expanded' );
		el( '[data-wc-action="forward-open"]' ).click();
		el( '[data-wc-action="forward-close"]' ).click();
		expect( expanded( 'forward-open' ) ).toBe( 'false' );
		el( '[data-wc-action="issue-open"]' ).click();
		expect( expanded( 'issue-open' ) ).toBe( 'true' );
		el( '[data-wc-action="issue-close"]' ).click();
		expect( expanded( 'issue-open' ) ).toBe( 'false' );
		app.actions[ 'pause-open' ]();
		expect( expanded( 'pause-open' ) ).toBe( 'true' );
		el( '[data-wc-action="pause-close"]' ).click();
		expect( expanded( 'pause-open' ) ).toBe( 'false' );
	} );

	it( 'ignores an action it does not know, and keeps the form from leaving the page', async () => {
		start( [ reply( 200, state() ) ] );
		await app.refresh();
		const odd = document.createElement( 'button' );
		odd.setAttribute( 'data-wc-action', 'nothing' );
		root.appendChild( odd );
		const caught = errors();
		odd.click();
		caught.stop();
		expect( caught.seen ).toEqual( [] );
		el( '[data-wc-action="issue-open"]' ).click();
		expect( fire( el( '[data-wc-console="issue"]' ), 'submit' ).defaultPrevented ).toBe( true );
	} );

	it( 'starts on a page without the forward choices, the reclassify options, the absent list or the tabs', () => {
		[ 'forward-to', 'reclassify-options', 'absent-list' ].forEach( ( name ) => el( `[data-wc-console="${ name }"]` ).remove() );
		el( '[role="tablist"]' ).remove();
		expect( () => start( [ reply( 200, state() ) ] ) ).not.toThrow();
	} );

	it( 'holds a Return from the pointer with the focus on it, and lets go on a cancel', async () => {
		vi.useFakeTimers();
		start( [ reply( 200, listedAbsent() ) ] );
		await app.refresh();
		el( '[data-wc-tab="absent"]' ).click();
		const [ first ] = returnButtons();
		expect( fire( first, 'pointerdown', { button: 0 } ).defaultPrevented ).toBe( true );
		expect( document.activeElement ).toBe( first );
		fire( first, 'pointercancel' );
		expect( holding( first ) ).toBe( false );
	} );

	it( 'holds a Return only with Space or Enter, and lets go only on their release', async () => {
		vi.useFakeTimers();
		start( [ reply( 200, listedAbsent() ) ] );
		await app.refresh();
		el( '[data-wc-tab="absent"]' ).click();
		const [ first ] = returnButtons();
		fire( first, 'keydown', { key: 'a' } );
		expect( holding( first ) ).toBe( false );
		fire( first, 'keydown', { key: ' ' } );
		expect( holding( first ) ).toBe( true );
		fire( first, 'keyup', { key: 'a' } );
		expect( holding( first ) ).toBe( true );
		expect( fire( first, 'keyup', { key: ' ' } ).defaultPrevented ).toBe( true );
		expect( holding( first ) ).toBe( false );
	} );

	it( 'keeps a held Return while another button or no button is left', async () => {
		vi.useFakeTimers();
		start( [ reply( 200, listedAbsent() ) ] );
		await app.refresh();
		el( '[data-wc-tab="absent"]' ).click();
		const [ first, second ] = returnButtons();
		const caught = errors();
		fire( first, 'pointerout', { relatedTarget: document.body } );
		first.dispatchEvent( new FocusEvent( 'focusout', { bubbles: true } ) );
		caught.stop();
		expect( caught.seen ).toEqual( [] );
		fire( first, 'pointerdown', { button: 0 } );
		fire( second, 'pointerout', { relatedTarget: document.body } );
		second.dispatchEvent( new FocusEvent( 'focusout', { bubbles: true } ) );
		expect( holding( first ) ).toBe( true );
		const text = document.createTextNode( 'x' );
		el( '[data-wc-console="absent-list"] li' ).appendChild( text );
		const late = errors();
		text.dispatchEvent( new Event( 'pointerdown', { bubbles: true } ) );
		late.stop();
		expect( late.seen ).toEqual( [] );
	} );

	it( 'keeps a held Return when a reclassification is chosen', async () => {
		vi.useFakeTimers();
		const serving = ticket( { called_at: NOW - 30, reclassify: true } );
		start( [ reply( 200, { ...listedAbsent(), serving } ) ] );
		await app.refresh();
		app.actions[ 'reclassify-open' ]();
		el( '[data-wc-tab="absent"]' ).click();
		const [ first ] = returnButtons();
		fire( first, 'pointerdown', { button: 0 } );
		const option = el( '[data-wc-console="reclassify-options"] input:not(:disabled)' );
		option.checked = true;
		option.dispatchEvent( new Event( 'change', { bubbles: true } ) );
		expect( holding( first ) ).toBe( true );
	} );

	it( 'moves between three tabs by their order', async () => {
		const extra = document.createElement( 'button' );
		extra.setAttribute( 'data-wc-tab', 'extra' );
		el( '[role="tablist"]' ).appendChild( extra );
		start( [ reply( 200, state( { absent: { mode: 'see', list: [] } } ) ) ] );
		await app.refresh();
		const next = el( '[data-wc-tab="next"]' );
		const press = ( target, key ) => target.dispatchEvent( new KeyboardEvent( 'keydown', { key, bubbles: true, cancelable: true } ) );
		next.focus();
		press( next, 'ArrowRight' );
		expect( app.tab() ).toBe( 'absent' );
		const at = ( key ) => {
			extra.focus();
			press( extra, key );
			return app.tab();
		};
		expect( at( 'Home' ) ).toBe( 'next' );
		expect( at( 'End' ) ).toBe( 'next' );
		expect( at( 'ArrowRight' ) ).toBe( 'next' );
		expect( at( 'ArrowLeft' ) ).toBe( 'absent' );
	} );

	it( 'asks the device whether it notifies', async () => {
		const supports = vi.fn( () => true );
		start( [ reply( 200, state() ) ] );
		app = createConsole( { root, config: CONFIG, fetch, now: () => clock, location, device: { supports } } );
		await app.refresh();
		expect( app.notifies() ).toBe( true );
		expect( supports ).toHaveBeenCalledWith( 'notify' );
	} );

	describe( 'boot', () => {
		let hidden;

		function page( extra = {} ) {
			const timers = [];
			return {
				timers,
				win: {
					document,
					location,
					waitcastConsole: { ...CONFIG },
					fetch: vi.fn( () => reply( 200, state() ) ),
					setInterval: vi.fn( ( fn, ms ) => timers.push( { fn, ms } ) ),
					...extra,
				},
			};
		}

		beforeEach( () => {
			hidden = false;
			Object.defineProperty( document, 'hidden', { configurable: true, get: () => hidden } );
		} );

		afterEach( () => {
			delete document.hidden;
		} );

		it( 'polls at the page\'s pace, never faster than 5 s, and every 10 s without one', () => {
			const pace = ( poll ) => {
				const { win, timers } = page( { waitcastConsole: { ...CONFIG, poll } } );
				boot( win );
				return timers[ 0 ].ms;
			};
			expect( pace( 2 ) ).toBe( 5000 );
			expect( pace( 7 ) ).toBe( 7000 );
			expect( pace( undefined ) ).toBe( 10000 );
		} );

		it( 'ticks the clock, beats only while seen and asks again only on coming back', async () => {
			const { win, timers } = page( { fetch: vi.fn( () => reply( 200, state( { signal: { url: 'https://example.test/signal.txt', heartbeat: 30 } } ) ) ) } );
			const app = boot( win );
			await vi.waitFor( () => expect( app.state() ).not.toBeNull() );
			expect( timers ).toHaveLength( 4 );
			expect( timers[ 3 ].fn ).toBe( app.tick );
			hidden = true;
			const calls = win.fetch.mock.calls.length;
			timers[ 1 ].fn();
			document.dispatchEvent( new Event( 'visibilitychange' ) );
			await Promise.resolve();
			expect( win.fetch.mock.calls.length ).toBe( calls );
		} );

		it( 'reads the elapsed time on the computer\'s clock, and notifies only out of sight', async () => {
			const notify = vi.fn();
			const answers = [ reply( 200, state( { next: null } ) ), reply( 200, state() ), reply( 200, state( { next: null } ) ), reply( 200, state() ) ];
			const { win } = page( { fetch: vi.fn( () => answers.shift() ), SitePwa: { notify } } );
			const app = boot( win );
			await vi.waitFor( () => expect( app.state() ).not.toBeNull() );
			hidden = true;
			await app.refresh();
			expect( el( '[data-wc-field="next-wait"]' ).textContent ).toBe( 'waiting 15 min' );
			expect( notify ).toHaveBeenCalledTimes( 1 );
			hidden = false;
			await app.refresh();
			await app.refresh();
			expect( notify ).toHaveBeenCalledTimes( 1 );
		} );

		it( 'plays the alert on the audio a touch made, and resumes it only while suspended', async () => {
			const made = [];
			const ALERT = { id: '9-1700000000', text: 'New ticket in the queue.' };
			const param = () => ( { value: 0, setValueAtTime: vi.fn(), exponentialRampToValueAtTime: vi.fn() } );
			const answers = [ reply( 200, state( { wake: null } ) ), reply( 200, state( { wake: ALERT, open_desks: 3 } ) ) ];
			const { win } = page( {
				fetch: vi.fn( () => answers.shift() ),
				AudioContext: function () {
					this.state = 'running';
					this.resume = vi.fn();
					this.currentTime = 0;
					this.destination = {};
					this.createGain = () => ( { gain: param(), connect: vi.fn() } );
					this.createOscillator = vi.fn( () => ( { frequency: param(), connect: vi.fn(), start: vi.fn(), stop: vi.fn() } ) );
					made.push( this );
				},
			} );
			const app = boot( win );
			await vi.waitFor( () => expect( app.state() ).not.toBeNull() );
			document.dispatchEvent( new Event( 'pointerdown' ) );
			expect( made[ 0 ].resume ).not.toHaveBeenCalled();
			await app.refresh();
			expect( made[ 0 ].createOscillator ).toHaveBeenCalledTimes( WAKE_NOTES.length );
		} );

		it( 'starts by itself in the browser, at once or once the page has loaded', async () => {
			const file = require.resolve( '../../assets/js/console.js' );
			const source = readFileSync( file, 'utf8' );
			window.WaitCast = { signal: require( '../../assets/js/signal.js' ), format: require( '../../assets/js/format.js' ).format, consoleClose: require( '../../assets/js/console-close.js' ) };
			window.waitcastConsole = CONFIG;
			const saved = window.fetch;
			const setInterval = vi.spyOn( window, 'setInterval' ).mockImplementation( () => 0 );
			try {
				window.fetch = vi.fn( () => new Promise( () => {} ) );
				runInThisContext( source, { filename: file } );
				expect( window.fetch ).toHaveBeenCalledTimes( 1 );

				window.fetch = vi.fn( () => new Promise( () => {} ) );
				Object.defineProperty( document, 'readyState', { configurable: true, value: 'loading' } );
				runInThisContext( source, { filename: file } );
				expect( window.fetch ).not.toHaveBeenCalled();
				document.dispatchEvent( new Event( 'DOMContentLoaded' ) );
				expect( window.fetch ).toHaveBeenCalledTimes( 1 );
			} finally {
				delete document.readyState;
				setInterval.mockRestore();
				window.fetch = saved;
				delete window.WaitCast;
				delete window.waitcastConsole;
			}
		} );
	} );
} );

describe( 'the console, what the first pass left (#802)', () => {
	const absentItem = ( extra = {} ) => ( { id: 21, code: 'G002', priority: false, name: 'Ana S.', service: 'Enrolment', state: 'absent', absent_at: NOW - 300, returns_left: 1, ahead: 0, can_return: true, reason: '', ...extra } );
	const listedAbsent = () => state( { absent: { mode: 'return', list: [ absentItem(), absentItem( { id: 22, code: 'G009' } ) ] } } );
	const returnButtons = () => root.querySelectorAll( '[data-wc-console="absent-list"] [data-wc-return]' );
	const holding = ( button ) => button.classList.contains( 'is-holding' );

	function errors() {
		const seen = [];
		const listener = ( event ) => {
			seen.push( event.error );
			event.preventDefault();
		};
		window.addEventListener( 'error', listener );
		return { seen, stop: () => window.removeEventListener( 'error', listener ) };
	}

	afterEach( () => {
		vi.useRealTimers();
	} );

	it( 'turns the first page of a list before any answer', () => {
		start( [ new Promise( () => {} ) ] );
		const forth = document.createElement( 'button' );
		forth.setAttribute( 'data-wc-page', 'next' );
		forth.setAttribute( 'data-wc-step', '1' );
		root.appendChild( forth );
		forth.click();
		expect( lastCall().url ).toBe( CONFIG.root + '?next_page=2' );
	} );

	it( 'asks for both pages at once when both lists are past their first', async () => {
		start( [ reply( 200, state( { queue_page: { page: 2, total: 25, size: 10 }, absent: { mode: 'see', list: [], page: { page: 3, total: 25, size: 10 } } } ) ) ] );
		await app.refresh();
		await app.refresh();
		expect( lastCall().url ).toBe( CONFIG.root + '?next_page=2&absent_page=3' );
	} );

	it( 'offers no sign-in for a failure that is not about the session', async () => {
		start( [ reply( 500, { message: 'Down' } ) ] );
		await app.refresh();
		expect( el( '[data-wc-console="notice-link"]' ).hidden ).toBe( true );
		expect( el( '[data-wc-console="notice-link"]' ).getAttribute( 'href' ) ).toBe( '' );
	} );

	it( 'issues a ticket on a page with the QR figure but no place to draw it', async () => {
		el( '[data-wc-console="follow-code"]' ).remove();
		start( [ reply( 200, state() ), reply( 201, { ...state(), issued: { code: 'P009', follow: 'https://example.org/waitcast/follow/#tok' } } ) ] );
		await app.refresh();
		el( '[data-wc-action="issue-open"]' ).click();
		await expect( app.issue() ).resolves.toBeTruthy();
		expect( el( '[data-wc-console="issued"]' ).hidden ).toBe( false );
	} );

	it( 'keeps what moved until a ticket is served', async () => {
		const serving = ticket( { called_at: NOW - 30 } );
		start( [ reply( 200, state( { serving } ) ), reply( 200, state() ), reply( 200, state( { open_desks: 5 } ) ) ] );
		await app.refresh();
		el( '[data-wc-console="forward-to"] input[value="2"]' ).checked = true;
		await app.actions.forward();
		await app.refresh();
		expect( el( '[data-wc-console="moved"]' ).hidden ).toBe( false );
	} );

	it( 'shows why a ticket may not return', async () => {
		start( [ reply( 200, state( { absent: { mode: 'return', list: [ absentItem( { can_return: false, reason: 'Not now.' } ) ] } } ) ) ] );
		await app.refresh();
		expect( el( '[data-wc-console="absent-list"] [data-wc-field="why"]' ).textContent ).toBe( 'Not now.' );
	} );

	it( 'holds one Return at a time, none while a request runs, and lets go of nothing', async () => {
		vi.useFakeTimers();
		start( [ reply( 200, listedAbsent() ) ] );
		await app.refresh();
		const [ first, second ] = returnButtons();
		const caught = errors();
		first.dispatchEvent( new Event( 'pointerup', { bubbles: true } ) );
		caught.stop();
		expect( caught.seen ).toEqual( [] );
		app.returnHold.start( first );
		app.returnHold.start( second );
		expect( holding( second ) ).toBe( false );
		app.returnHold.stop();
		expect( returnButtons()[ 0 ] ).toBe( first, 'Nothing changed under the hold: no redraw.' );

		fetch.mockImplementationOnce( () => new Promise( () => {} ) );
		app.actions.recall();
		second.disabled = false;
		app.returnHold.start( second );
		expect( holding( second ) ).toBe( false );
	} );

	it( 'draws the reclassification choices once, named and marked, beside a closed forward', async () => {
		const serving = ticket( { called_at: NOW - 30, reclassify: true } );
		start( [ reply( 200, state( { serving, tiers: undefined } ) ) ] );
		await app.refresh();
		el( '[data-wc-action="forward-open"]' ).click();
		app.actions[ 'reclassify-open' ]();
		app.actions[ 'reclassify-open' ]();
		app.actions[ 'reclassify-open' ]();
		const box = el( '[data-wc-console="reclassify-options"]' );
		expect( box.childNodes ).toHaveLength( 1 );
		expect( box.firstChild.className ).toBe( 'wc-console-option is-current' );
		expect( box.querySelector( 'input' ).name ).toBe( 'wc-console-reclassify-kind' );
		expect( el( '[data-wc-action="forward-open"]' ).getAttribute( 'aria-expanded' ) ).toBe( 'false' );
		app.actions[ 'reclassify-close' ]();
		expect( el( '[data-wc-action="reclassify-open"]' ).getAttribute( 'aria-expanded' ) ).toBe( 'false' );
	} );

	it( 'marks only the current kind among the reclassification choices', async () => {
		const serving = ticket( { called_at: NOW - 30, reclassify: true } );
		start( [ reply( 200, state( { serving } ) ) ] );
		await app.refresh();
		app.actions[ 'reclassify-open' ]();
		const labels = [ ...el( '[data-wc-console="reclassify-options"]' ).children ];
		expect( labels.map( ( label ) => label.className ) ).toEqual( [ 'wc-console-option is-current', 'wc-console-option', 'wc-console-option' ] );
	} );

	it( 'reclassifies and closes a forward on a page without the serving actions row or the forward opener', async () => {
		const row = el( '[data-wc-console="serving-actions"]' );
		row.replaceWith( ...row.childNodes );
		el( '[data-wc-action="forward-open"]' ).remove();
		const serving = ticket( { called_at: NOW - 30, reclassify: true } );
		start( [ reply( 200, state( { serving } ) ) ] );
		await app.refresh();
		expect( () => app.actions[ 'reclassify-open' ]() ).not.toThrow();
		expect( () => app.actions[ 'forward-close' ]() ).not.toThrow();
	} );
} );
