import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest';
import { createRequire } from 'node:module';

const require = createRequire( import.meta.url );
const { lastHour, LAST_HOUR } = require( '../../assets/js/device.js' );
const { createPanel, fillText, present, POLL_EVERY, POLL_OFFLINE, OFFLINE_AFTER, CALL_HOLD, AFTER_SOUND, SHOW_CAP, WAKE_STALE, ORBIT_EVERY, ORBIT_MIN, ORBIT_KEY, SOUND_TEST_KEY, ORBIT_REACH, DARK_MOVE, orbit, orbitPixels, darkSpot, highlightFor, HIGHLIGHT_MIN, HIGHLIGHT_MAX, HIGHLIGHT_DEFAULT, LOADING_MIN, CONNECTING_AT, LOADING_GIVE_UP, BOOT_RETRY, BOARD_KEY, keepable } = require( '../../assets/js/panel.js' );
const Signals = require( '../../assets/js/signal.js' );
const Fit = require( '../../assets/js/fit.js' );
const { TIMEOUT: SIGNAL_TIMEOUT } = Signals;

// The shape of templates/panel/*.php: the regions and tokens the script reads.
const CALL = `<section data-waitcast-panel="call">
	<span data-waitcast-if="ticket">Now calling</span>
	<span class="pb" data-waitcast-if="priority" data-waitcast-tier role="img" aria-label="Priority"><span class="pi" data-waitcast-unless="mark">I</span><span class="px" data-waitcast-if="mark">{{mark}}</span></span>
	<span class="t" data-waitcast-if="ticket">{{ticket}}</span>
	<span class="n" data-waitcast-if="name">{{name}}</span>
	<span class="c" data-waitcast-if="counter">{{counter}}</span>
	<span class="p" data-waitcast-if="place">{{place}}</span>
	<span class="s" data-waitcast-if="kind">{{kind}}<span class="sv" data-waitcast-if="service"> · {{service}}</span></span>
	<span class="r" data-waitcast-if="ticket">Back</span>
	<span class="w" data-waitcast-unless="ticket"><span class="wk" data-waitcast-if="wake">Attention <span class="wt">{{wake}}</span></span><span class="wr" data-waitcast-if="resting">Wait for your call</span><span class="wq" data-waitcast-if="queued">Please wait to be called<span class="q1" data-waitcast-if="queued_one">{{queued_one}} person waiting</span><span class="qn" data-waitcast-if="queued_many">{{queued_many}} people waiting</span></span><span class="wc" data-waitcast-if="closed">Service closed<span class="wo" data-waitcast-if="opens">Reopens {{opens}}</span></span><span class="we" data-waitcast-if="open"><span class="wd" data-waitcast-unless="idle_title">Take a ticket</span><span class="wi" data-waitcast-if="idle_title">{{idle_title}}</span><span class="xd" data-waitcast-unless="idle_text">at the issuer nearby</span><span class="xi" data-waitcast-if="idle_text">{{idle_text}}</span></span></span>
</section>`;
const QUEUE = `${ CALL }
<section data-waitcast-panel="previous"><span data-waitcast-unless="last">Previous</span><span data-waitcast-if="last">Last call</span><span class="t">{{ticket}}</span><span class="c" data-waitcast-if="counter">{{counter}}</span></section>
<section data-waitcast-panel="next">
	<span>Next</span>
	<ol data-waitcast-list><li data-waitcast-item><span class="pm" data-waitcast-if="priority" data-waitcast-tier aria-label="Priority"><span class="pi" data-waitcast-unless="mark">I</span><span class="px" data-waitcast-if="mark">{{mark}}</span></span><span class="t">{{ticket}}</span><span class="s">{{service}}</span></li></ol>
	<span data-waitcast-panel="more">…</span>
	<!-- No built-in part shows the counts any more (#1030); a layout's own part still may (#777). -->
	<span class="count" data-waitcast-if="waiting">Waiting: {{general}} general · {{priority}} priority</span>
</section>
<div data-waitcast-panel="offline" hidden>No connection</div>`;
const STAGE = '<div data-waitcast-panel="content"><span class="p">{{location}}</span></div><div data-waitcast-media hidden></div><div data-waitcast-panel="playlist" hidden></div>' +
	'<div data-waitcast-panel="message" hidden><p class="mt">{{title}}</p><p class="mb" data-waitcast-if="body">{{body}}</p></div>';
const HEAD = '<div data-waitcast-panel="logo"></div><div data-waitcast-panel="weather" hidden>' +
	'<span data-waitcast-weather="clear-sky" hidden></span><span data-waitcast-weather="rain" hidden></span>' +
	'<span class="wn">{{temperature}}°</span><span class="wr">↑ {{high}}° ↓ {{low}}°</span></div><time data-waitcast-panel="clock"></time>' +
	'<span><span data-waitcast-status="net" hidden></span><span data-waitcast-status="download" hidden></span><span data-waitcast-status="storage" hidden></span></span>';

const MARKUP = `
<div data-wc-part="paired"></div>
<section data-wc-panel="root" hidden></section>
<section data-wc-panel="dark" hidden><time data-wc-dark="clock"></time></section>
<section data-wc-panel="emergency" hidden><p data-wc-emergency="label"></p><p data-wc-emergency="title"></p><p data-wc-emergency="body" hidden></p></section>
<template data-waitcast-layout="a"><div class="layout-a">${ STAGE }<aside>${ HEAD }${ QUEUE }</aside></div></template>
<template data-waitcast-layout="b"><div class="layout-b">${ STAGE }<footer>${ HEAD }${ QUEUE }</footer></div></template>
<template data-waitcast-layout="d"><div class="layout-d">${ STAGE }<footer>${ HEAD }</footer></div></template>`;

const CONFIG = { locale: 'pt-BR', timezone: 'America/Sao_Paulo', logo: '', site: 'Escola' };

function options( extra ) {
	return Object.assign( {
		layout: 'a',
		orientation: 'landscape',
		accent: '#f5b942',
		accent_ink: '#000000',
		background: '#0f1720',
		background_ink: '#ffffff',
		next_count: 3,
		show_name: false,
		logo: true,
		clock: true,
		track_title: true,
		track_artist: true,
		track_album: false,
		now_playing: false,
		queues: [],
	}, extra || {} );
}

function board( extra ) {
	return Object.assign( {
		day: '2026-12-06',
		location: 'Centro',
		config: options(),
		current: { key: '7-100', code: 'A023', counter: 'Guichê 2', kind: 'Priority', service: 'Matrícula', name: null },
		previous: { key: '6-90', code: 'A022', counter: 'Guichê 1', service: 'Matrícula', name: null },
		next: [ { code: 'A024', service: 'Matrícula' }, { code: 'P003', service: 'Declarações' } ],
		more: 4,
		waiting: { total: 6, general: 4, priority: 2 },
	}, extra || {} );
}

function headers( etag ) {
	return { get: ( name ) => ( 'ETag' === name ? etag : null ) };
}

/**
 * A device controller whose answers are queued by the test.
 *
 * @return {Object} The fake.
 */
function fakeDevice() {
	const calls = [];
	const answers = [];
	return {
		calls,
		answers,
		request( path, opts ) {
			calls.push( { path, opts } );
			const next = answers.length ? answers.shift() : { ok: false, status: 0, data: null, headers: headers( null ) };
			return next instanceof Error ? Promise.reject( next ) : Promise.resolve( next );
		},
	};
}

function ok( data, etag ) {
	return { ok: true, status: 200, data, headers: headers( etag || '"v1"' ) };
}

const q = ( selector ) => document.querySelector( selector );
const root = () => q( '[data-wc-panel="root"]' );

describe( 'panel helpers', () => {
	it( 'fills tokens and leaves unknown ones empty', () => {
		expect( fillText( '{{ticket}} at {{ counter }}', { ticket: 'A1', counter: 'Desk 2' } ) ).toBe( 'A1 at Desk 2' );
		expect( fillText( '{{ticket}}-{{name}}', { ticket: 'A1', name: null } ) ).toBe( 'A1-' );
	} );

	it( 'sweeps each axis over its whole reach and back, one step a tick (#239)', () => {
		expect( orbit( 0 ) ).toEqual( { x: -ORBIT_REACH, y: -19 } );
		expect( orbit( 40 ).x ).toBe( ORBIT_REACH );
		expect( orbit( 80 ).x ).toBe( -ORBIT_REACH );
		const xs = new Set();
		const ys = new Set();
		for ( let tick = 0; tick < 80; tick++ ) {
			const at = orbit( tick );
			const next = orbit( tick + 1 );
			expect( Math.abs( next.x - at.x ) ).toBe( 1 );
			expect( Math.abs( next.y - at.y ) ).toBeLessThanOrEqual( 1 );
			expect( Math.abs( at.x ) ).toBeLessThanOrEqual( ORBIT_REACH );
			expect( Math.abs( at.y ) ).toBeLessThanOrEqual( ORBIT_REACH );
			xs.add( at.x );
			ys.add( at.y );
		}
		expect( xs.size ).toBe( 2 * ORBIT_REACH + 1, 'A sweep and back covers the whole width of the margin.' );
		expect( ys.size ).toBe( 39 );
		expect( orbit( 80 ) ).not.toEqual( orbit( 0 ), 'The periods differ, so the next sweep takes another path.' );
		expect( orbit( -1 ) ).toEqual( orbit( 80 * 76 - 1 ) );
		// A sweep and back takes 20 to 40 minutes, a step every 15 to 30 s (#276).
		expect( [ 80 * ORBIT_MIN / 60000, 80 * ORBIT_EVERY / 60000 ] ).toEqual( [ 20, 40 ] );
	} );

	it( 'rounds an orbit step to whole pixels of the screen\'s short side', () => {
		expect( orbitPixels( 1, 1080 ) ).toBe( 1 );
		expect( orbitPixels( ORBIT_REACH, 1080 ) ).toBe( 22 );
		expect( orbitPixels( ORBIT_REACH, 2160 ) ).toBe( 43 );
		expect( orbitPixels( -3, 1080 ) ).toBe( -3 );
		expect( orbitPixels( 0, 1080 ) ).toBe( 0 );
		expect( Number.isInteger( orbitPixels( 7, 1366 ) ) ).toBe( true );
	} );

	it( 'moves the dark clock over nine spots in turn', () => {
		const spots = new Set();
		for ( let i = 0; i < 9; i++ ) {
			const spot = darkSpot( i );
			expect( [ 25, 50, 75 ] ).toContain( spot.x );
			expect( [ 25, 50, 75 ] ).toContain( spot.y );
			expect( spot ).not.toEqual( darkSpot( i + 1 ) );
			spots.add( spot.x + ',' + spot.y );
		}
		expect( spots.size ).toBe( 9 );
		expect( darkSpot( 9 ) ).toEqual( darkSpot( 0 ) );
		expect( darkSpot( -1 ) ).toEqual( darkSpot( 8 ) );
	} );

	it( 'tells a value from no value', () => {
		expect( present( 'A1' ) ).toBe( true );
		expect( present( 3 ) ).toBe( true );
		[ null, undefined, '', 0 ].forEach( ( v ) => expect( present( v ) ).toBe( false ) );
	} );
} );

describe( 'the panel', () => {
	let device;
	let panel;

	beforeEach( () => {
		vi.useFakeTimers();
		vi.setSystemTime( new Date( '2026-12-06T13:05:00Z' ) );
		window.localStorage.clear();
		document.body.innerHTML = MARKUP;
		device = fakeDevice();
		panel = createPanel( { window, config: CONFIG, device } );
	} );

	afterEach( () => {
		panel.stop();
		vi.useRealTimers();
	} );

	it( 'keeps the first and last time each message and notice was on the screen (#649)', () => {
		const counting = require( '../../assets/js/panel-plays.js' );
		const plays = counting.create( { storage: null, now: () => Date.now(), day: counting.dayIn( 'America/Sao_Paulo' ) } );
		const counted = createPanel( { window, config: CONFIG, device, plays } );
		const note = { id: '0123456789abcdef', title: 'Vaccination today', body: '', seconds: 600 };
		const alarm = { id: 'fedcba9876543210', title: 'Drill', body: '', seconds: 600, level: 'red', label: 'Red' };
		counted.draw( board( { message: note, emergency: alarm } ) );
		vi.advanceTimersByTime( 60000 );
		counted.draw( board( { message: note, emergency: alarm } ) );
		vi.advanceTimersByTime( 60000 );
		// Taken off: the board that drops them closes them.
		counted.draw( board( { message: null, emergency: null } ) );
		vi.advanceTimersByTime( 60000 );
		counted.draw( board( { message: null, emergency: null } ) );
		const rows = plays.report().plays;
		expect( rows.map( ( row ) => [ row.kind, row.ref, row.title, row.plays, row.seconds, row.first_ago, row.last_ago ] ) ).toEqual( [
			[ 'message', note.id, note.title, 0, 0, 180, 60 ],
			[ 'emergency', alarm.id, alarm.title, 0, 0, 180, 60 ],
		] );
		counted.stop();
	} );

	it( 'takes the screen over and draws layout A from the first board', async () => {
		device.answers.push( ok( board() ) );
		await panel.start();

		expect( q( '[data-wc-part="paired"]' ).hidden ).toBe( true );
		expect( root().hidden ).toBe( false );
		expect( q( '.layout-a' ) ).not.toBeNull();
		expect( root().className ).toBe( 'wc-panel wc-panel-layout-a wc-panel-theme-default is-landscape is-loading', 'The loading screen still covers the first board (#307).' );
		expect( root().style.getPropertyValue( '--wc-p-accent' ) ).toBe( '#f5b942' );
		expect( root().style.getPropertyValue( '--wc-p-bg-ink' ) ).toBe( '#ffffff' );

		const call = q( '[data-waitcast-panel="call"]' );
		expect( call.querySelector( '.t' ).textContent ).toBe( 'A023' );
		expect( call.querySelector( '.c' ).textContent ).toBe( 'Guichê 2' );
		expect( call.querySelector( '.n' ).hidden ).toBe( true );
		expect( call.querySelector( '.w' ).hidden ).toBe( true );
		expect( call.querySelector( '.s' ).textContent ).toBe( 'Priority · Matrícula' );
		expect( call.querySelector( '.p' ).hidden ).toBe( true, 'No place: a panel of one queue (#589).' );
		expect( call.querySelector( '.r' ).hidden ).toBe( false );
		expect( root().style.getPropertyValue( '--wc-p-hold' ) ).toBe( ( CALL_HOLD / 1000 ) + 's' );

		expect( q( '[data-waitcast-panel="previous"] .t' ).textContent ).toBe( 'A022' );
		const items = document.querySelectorAll( '[data-waitcast-item]' );
		expect( Array.from( items ).map( ( li ) => li.querySelector( '.t' ).textContent ) ).toEqual( [ 'A024', 'P003' ] );
		expect( items[ 1 ].querySelector( '.s' ).textContent ).toBe( 'Declarações' );
		expect( q( '[data-waitcast-panel="more"]' ).hidden ).toBe( false, 'The board left tickets out: the ellipsis shows (#1030).' );
		expect( q( '[data-waitcast-panel="next"] .count' ).textContent ).toBe( 'Waiting: 4 general · 2 priority' );
		expect( q( '[data-waitcast-panel="next"] .count' ).hidden ).toBe( false );
		expect( q( '[data-waitcast-panel="content"] .p' ).textContent ).toBe( 'Centro' );
		expect( q( '[data-waitcast-panel="playlist"]' ).hidden ).toBe( true );
		expect( q( '[data-waitcast-panel="logo"] span' ).textContent ).toBe( 'Escola' );
		// Up to two lines before it shrinks (#816).
		expect( q( '[data-waitcast-panel="logo"] span' ).getAttribute( 'data-wc-fit' ) ).toBe( 'lines' );
		expect( q( '[data-waitcast-panel="clock"]' ).textContent ).toMatch( /10:05/ );
		// The first board is not a new call: it was announced before a reload.
		expect( root().classList.contains( 'is-calling' ) ).toBe( false );
	} );

	it( 'hands the stage to the content player once, and again when it changes', async () => {
		const heard = vi.fn();
		document.addEventListener( 'waitcast:stage', ( event ) => heard( event.detail ) );
		device.answers.push( ok( board(), '"1"' ) );
		await panel.start();
		expect( heard ).toHaveBeenCalledTimes( 1 );
		expect( heard.mock.calls[ 0 ][ 0 ].media ).toBe( q( '[data-waitcast-media]' ) );
		expect( heard.mock.calls[ 0 ][ 0 ].playlist ).toBe( q( '[data-waitcast-panel="playlist"]' ) );

		panel.draw( board() );
		expect( heard ).toHaveBeenCalledTimes( 1 );

		// The configuration names nothing of the track: the region hides and is not handed over.
		q( '[data-waitcast-panel="playlist"]' ).hidden = false;
		panel.draw( board( { config: options( { track_title: false, track_artist: false } ) } ) );
		expect( heard ).toHaveBeenCalledTimes( 2 );
		expect( heard.mock.calls[ 1 ][ 0 ].playlist ).toBe( null );
		expect( q( '[data-waitcast-panel="playlist"]' ).hidden ).toBe( true );

		// A new layout is a new stage.
		panel.draw( board( { config: options( { layout: 'b', track_title: false, track_artist: false } ) } ) );
		expect( heard ).toHaveBeenCalledTimes( 3 );
		expect( heard.mock.calls[ 2 ][ 0 ].media ).toBe( q( '.layout-b [data-waitcast-media]' ) );

		// The dots are on until the configuration turns one off, which is a new stage too (#119).
		expect( heard.mock.calls[ 2 ][ 0 ].dots ).toEqual( { media: true, posts: true } );
		panel.draw( board( { config: options( { layout: 'b', track_title: false, track_artist: false, dots_posts: false } ) } ) );
		expect( heard ).toHaveBeenCalledTimes( 4 );
		expect( heard.mock.calls[ 3 ][ 0 ].dots ).toEqual( { media: true, posts: false } );

		// The album alone keeps the playlist, and says what to name (#121).
		panel.draw( board( { config: options( { layout: 'b', track_title: false, track_artist: false, track_album: true, dots_posts: false } ) } ) );
		expect( heard ).toHaveBeenCalledTimes( 5 );
		expect( heard.mock.calls[ 4 ][ 0 ].playlist ).toBe( q( '.layout-b [data-waitcast-panel="playlist"]' ) );
		expect( heard.mock.calls[ 4 ][ 0 ].track ).toEqual( { title: false, artist: false, album: true, lead: false } );

		// "Now playing" is off until the configuration turns it on, which is a new stage (#133).
		panel.draw( board( { config: options( { layout: 'b', track_title: false, track_artist: false, track_album: true, dots_posts: false, now_playing: true } ) } ) );
		expect( heard ).toHaveBeenCalledTimes( 6 );
		expect( heard.mock.calls[ 5 ][ 0 ].track.lead ).toBe( true );
	} );

	it( 'puts a value in as text, never as markup', async () => {
		device.answers.push( ok( board( { current: { key: '1-1', code: '<b>X</b>', counter: '<img src=x>', service: 's', name: 'Maria S. O.' } } ) ) );
		await panel.start();

		expect( q( '[data-waitcast-panel="call"] .t' ).textContent ).toBe( '<b>X</b>' );
		expect( q( '[data-waitcast-panel="call"] b' ) ).toBeNull();
		expect( q( '[data-waitcast-panel="call"] img' ) ).toBeNull();
		expect( q( '[data-waitcast-panel="call"] .n' ).hidden ).toBe( false );
	} );

	it( 'says where a called sector is, as text (#589)', async () => {
		device.answers.push( ok( board( { current: { key: '1-1', code: 'RH 012', counter: 'Guichê 3', service: '', place: '2º andar <i>204</i>', sector: 'Recursos Humanos', name: null } } ) ) );
		await panel.start();

		const place = q( '[data-waitcast-panel="call"] .p' );
		expect( place.hidden ).toBe( false );
		expect( place.textContent ).toBe( '2º andar <i>204</i>' );
		expect( place.querySelector( 'i' ) ).toBeNull();
	} );

	it( 'says it waits for the first call, and hides what is empty', async () => {
		device.answers.push( ok( board( { current: null, previous: null, next: [], more: 0, waiting: { total: 0, general: 0, priority: 0 } } ) ) );
		await panel.start();

		expect( q( '[data-waitcast-panel="next"] .count' ).hidden ).toBe( true );
		expect( q( '[data-waitcast-panel="call"] .r' ).hidden ).toBe( true );

		expect( q( '[data-waitcast-panel="call"] .w' ).hidden ).toBe( false );
		expect( q( '[data-waitcast-panel="call"] .we' ).hidden ).toBe( false );
		expect( q( '[data-waitcast-panel="call"] .wq' ).hidden ).toBe( true );
		expect( q( '[data-waitcast-panel="call"]' ).classList.contains( 'is-idle' ) ).toBe( true );
		expect( q( '[data-waitcast-panel="call"] .t' ).hidden ).toBe( true );
		expect( q( '[data-waitcast-panel="previous"]' ).hidden ).toBe( true );
		expect( q( '[data-waitcast-panel="next"]' ).hidden ).toBe( true );
	} );

	it( 'invites with the panel\'s own texts when set, and the template\'s otherwise (#560)', async () => {
		const idle = { current: null, previous: null, next: [], more: 0, waiting: { total: 0, general: 0, priority: 0 } };
		device.answers.push( ok( board( Object.assign( { config: Object.assign( options(), { idle_title: 'Pegue <b>senha</b>', idle_text: '' } ) }, idle ) ) ) );
		await panel.start();

		const call = '[data-waitcast-panel="call"] ';
		expect( q( call + '.wi' ).hidden ).toBe( false );
		expect( q( call + '.wi' ).textContent ).toBe( 'Pegue <b>senha</b>', 'Filled as text, never as markup.' );
		expect( q( call + '.wi b' ) ).toBeNull();
		expect( q( call + '.wd' ).hidden ).toBe( true );
		expect( q( call + '.xi' ).hidden ).toBe( true, 'An empty text keeps the template\'s.' );
		expect( q( call + '.xd' ).hidden ).toBe( false );
	} );

	it( 'says where the location stands before it hands over the stage (#313)', async () => {
		const said = [];
		const status = () => said.push( 'status' );
		const stage = () => said.push( 'stage' );
		document.addEventListener( 'waitcast:status', status );
		document.addEventListener( 'waitcast:stage', stage );
		device.answers.push( ok( board( { phase: 'closed' } ) ) );
		await panel.start();
		document.removeEventListener( 'waitcast:status', status );
		document.removeEventListener( 'waitcast:stage', stage );
		expect( said ).toEqual( [ 'status', 'stage' ] );
	} );

	it( 'hands each board\'s volumes to the players (#1015)', async () => {
		const seen = [];
		const hear = ( event ) => seen.push( event.detail );
		document.addEventListener( 'waitcast:volumes', hear );
		device.answers.push( ok( board( { volumes: { chime: 0.9, content: 0.7, stream: 0.45 } } ) ) );
		await panel.start();
		panel.draw( board() );
		document.removeEventListener( 'waitcast:volumes', hear );
		expect( seen ).toEqual( [ { chime: 0.9, content: 0.7, stream: 0.45 }, null ] );
	} );

	it( 'hands each board\'s figures to the content player (#186)', async () => {
		const seen = [];
		const hear = ( event ) => seen.push( event.detail );
		document.addEventListener( 'waitcast:figures', hear );
		device.answers.push( ok( board( { figures: { served: 3, wait: 6 } } ) ) );
		await panel.start();
		panel.draw( board() );
		document.removeEventListener( 'waitcast:figures', hear );
		expect( seen ).toEqual( [ { served: 3, wait: 6 }, null ] );
	} );

	it( 'hands the location\'s phase and queue to the content player (#189)', async () => {
		const seen = [];
		const hear = ( event ) => seen.push( event.detail );
		document.addEventListener( 'waitcast:status', hear );
		device.answers.push( ok( board( { phase: 'after', waiting: { total: 4, general: 3, priority: 1 } } ) ) );
		await panel.start();
		panel.draw( board( { phase: 'open', waiting: null } ) );
		panel.draw( board() );
		document.removeEventListener( 'waitcast:status', hear );
		expect( seen ).toEqual( [ { phase: 'after', waiting: 4, dark: true }, { phase: 'open', waiting: 0, dark: true }, null ] );
	} );

	it( 'hands a sync group\'s status instead of the panel\'s own (#651)', async () => {
		const seen = [];
		const hear = ( event ) => seen.push( event.detail );
		document.addEventListener( 'waitcast:status', hear );
		device.answers.push( ok( board( { phase: 'open', waiting: { total: 1, general: 1, priority: 0 }, sync: { phase: 'after', waiting: '6', dark: false } } ) ) );
		await panel.start();
		panel.draw( board( { phase: 'open', waiting: { total: 1, general: 1, priority: 0 }, sync: { phase: 'closed', waiting: null, dark: true } } ) );
		document.removeEventListener( 'waitcast:status', hear );
		expect( seen ).toEqual( [ { phase: 'after', waiting: 6, dark: false }, { phase: 'closed', waiting: 0, dark: true } ] );
	} );

	it( 'says when the panel keeps "Always" on outside the hours (#239)', async () => {
		const seen = [];
		const hear = ( event ) => seen.push( event.detail );
		document.addEventListener( 'waitcast:status', hear );
		device.answers.push( ok( board( { phase: 'closed', config: options( { dark_closed: false } ) } ) ) );
		await panel.start();
		document.removeEventListener( 'waitcast:status', hear );
		expect( seen ).toEqual( [ { phase: 'closed', waiting: 6, dark: false } ] );
	} );

	it( 'says the service is closed outside the hours, unless people still wait (#184)', async () => {
		const empty = { current: null, previous: null, next: [], more: 0, waiting: { total: 0, general: 0, priority: 0 } };
		device.answers.push( ok( board( { ...empty, issuing: false, opens: 'tomorrow at 08:00' } ) ) );
		await panel.start();
		expect( q( '[data-waitcast-panel="call"] .wc' ).hidden ).toBe( false );
		expect( q( '[data-waitcast-panel="call"] .wo' ).textContent ).toBe( 'Reopens tomorrow at 08:00' );
		expect( q( '[data-waitcast-panel="call"] .we' ).hidden ).toBe( true );
		expect( q( '[data-waitcast-panel="call"] .wq' ).hidden ).toBe( true );

		panel.draw( board( { ...empty, issuing: false, opens: '' } ) );
		expect( q( '[data-waitcast-panel="call"] .wc' ).hidden ).toBe( false );
		expect( q( '[data-waitcast-panel="call"] .wo' ).hidden ).toBe( true );

		panel.draw( board( { ...empty, issuing: false, opens: 'at 13:00', waiting: { total: 2, general: 2, priority: 0 } } ) );
		expect( q( '[data-waitcast-panel="call"] .wq' ).hidden ).toBe( false );
		expect( q( '[data-waitcast-panel="call"] .wc' ).hidden ).toBe( true );

		panel.draw( board( { ...empty, issuing: true, opens: '' } ) );
		expect( q( '[data-waitcast-panel="call"] .we' ).hidden ).toBe( false );
		expect( q( '[data-waitcast-panel="call"] .wc' ).hidden ).toBe( true );
	} );

	it( 'asks people to wait while nobody is served, then announces the next call (#144)', async () => {
		device.answers.push( ok( board() ) );
		await panel.start();
		expect( q( '[data-waitcast-panel="call"]' ).classList.contains( 'is-idle' ) ).toBe( false );
		expect( q( '[data-waitcast-panel="call"] .w' ).hidden ).toBe( true );

		const calls = [];
		document.addEventListener( 'waitcast:call', ( event ) => calls.push( event.detail.code ) );
		panel.draw( board( { current: null, previous: board().current } ) );
		expect( q( '[data-waitcast-panel="call"]' ).classList.contains( 'is-idle' ) ).toBe( true );
		expect( q( '[data-waitcast-panel="call"] .wq' ).hidden ).toBe( false );
		expect( q( '[data-waitcast-panel="call"] .we' ).hidden ).toBe( true );
		expect( q( '[data-waitcast-panel="previous"]' ).hidden ).toBe( false );
		expect( calls ).toEqual( [] );

		panel.draw( board( { current: { ...board().current, key: '99-1', code: 'A099' } } ) );
		expect( q( '[data-waitcast-panel="call"]' ).classList.contains( 'is-idle' ) ).toBe( false );
		expect( calls ).toEqual( [ 'A099' ] );
	} );

	it( 'says how many wait under "Please wait to be called", one or more (#1030)', async () => {
		const idle = { current: null, previous: board().current, next: [], more: 0 };
		device.answers.push( ok( board( { ...idle, waiting: { total: 1, general: 1, priority: 0 } } ) ) );
		await panel.start();
		const call = q( '[data-waitcast-panel="call"]' );
		expect( call.querySelector( '.wq' ).hidden ).toBe( false );
		expect( call.querySelector( '.q1' ).hidden ).toBe( false );
		expect( call.querySelector( '.q1' ).textContent ).toBe( '1 person waiting' );
		expect( call.querySelector( '.qn' ).hidden ).toBe( true );

		panel.draw( board( { ...idle, waiting: { total: 20, general: 15, priority: 5 } } ) );
		expect( call.querySelector( '.q1' ).hidden ).toBe( true );
		expect( call.querySelector( '.qn' ).hidden ).toBe( false );
		expect( call.querySelector( '.qn' ).textContent ).toBe( '20 people waiting' );

		panel.draw( board( { ...idle, waiting: { total: 2, general: 2, priority: 0 } } ) );
		expect( call.querySelector( '.qn' ).textContent ).toBe( '2 people waiting' );
	} );

	it( 'keeps only the next tickets that fit their box, and says more wait (#1030)', async () => {
		// jsdom lays nothing out: each shown item is 10 pixels tall and the
		// list's box holds 25, so two fit.
		const proto = window.HTMLOListElement.prototype;
		const visible = ( el ) => Array.from( el.children ).filter( ( li ) => ! li.hidden ).length;
		Object.defineProperty( proto, 'scrollHeight', { configurable: true, get() {
			return visible( this ) * 10;
		} } );
		Object.defineProperty( proto, 'clientHeight', { configurable: true, get() {
			return 25;
		} } );
		try {
			const three = [ board().next[ 0 ], board().next[ 1 ], { ...board().next[ 0 ], code: 'A030' } ];
			device.answers.push( ok( board( { next: three, more: 0 } ) ) );
			await panel.start();
			const items = Array.from( document.querySelectorAll( '[data-waitcast-item]' ) );
			expect( items.map( ( li ) => li.hidden ) ).toEqual( [ false, false, true ] );
			expect( q( '[data-waitcast-panel="more"]' ).hidden ).toBe( false );

			panel.draw( board( { next: three.slice( 0, 2 ), more: 0 } ) );
			expect( Array.from( document.querySelectorAll( '[data-waitcast-item]' ) ).map( ( li ) => li.hidden ) ).toEqual( [ false, false ] );
			expect( q( '[data-waitcast-panel="more"]' ).hidden ).toBe( true, 'Everything fits and nothing was left out.' );
		} finally {
			delete proto.scrollHeight;
			delete proto.clientHeight;
		}
	} );

	it( 'shows the more badge alone when no next ticket is listed', async () => {
		device.answers.push( ok( board( { next: [], more: 2 } ) ) );
		await panel.start();

		expect( q( '[data-waitcast-panel="next"]' ).hidden ).toBe( false );
		expect( document.querySelectorAll( '[data-waitcast-item]' ) ).toHaveLength( 0 );
		expect( q( '[data-waitcast-panel="more"]' ).hidden ).toBe( false );

		// A board without counts (a cached answer from before them): the line hides.
		panel.draw( board( { next: [], more: 2, waiting: undefined } ) );
		expect( q( '[data-waitcast-panel="next"] .count' ).hidden ).toBe( true );
	} );

	it( 'shows the logo picture, and hides the logo and the clock when the panel says so', async () => {
		panel = createPanel( { window, config: Object.assign( {}, CONFIG, { logo: 'https://example.test/logo.png' } ), device } );
		device.answers.push( ok( board() ) );
		await panel.start();
		const img = q( '[data-waitcast-panel="logo"] img' );
		expect( img.getAttribute( 'src' ) ).toBe( 'https://example.test/logo.png' );
		expect( img.alt ).toBe( 'Escola' );

		panel.draw( board( { config: options( { logo: false, clock: false } ) } ) );
		expect( q( '[data-waitcast-panel="logo"]' ).hidden ).toBe( true );
		expect( q( '[data-waitcast-panel="clock"]' ).hidden ).toBe( true );
	} );

	it( 'shows the weather with its icon, and hides it without a forecast or when the panel says so (#225)', async () => {
		device.answers.push( ok( board( { weather: { icon: 'rain', temperature: 21, high: 24, low: 17, fetched_at: 1 } } ) ) );
		await panel.start();
		const shown = q( '[data-waitcast-panel="weather"]' );
		expect( shown.hidden ).toBe( false );
		expect( shown.querySelector( '.wn' ).textContent ).toBe( '21°' );
		expect( shown.querySelector( '.wr' ).textContent ).toBe( '↑ 24° ↓ 17°' );
		expect( shown.querySelector( '[data-waitcast-weather="rain"]' ).hidden ).toBe( false );
		expect( shown.querySelector( '[data-waitcast-weather="clear-sky"]' ).hidden ).toBe( true );

		panel.draw( board( { weather: { icon: 'clear-sky', temperature: 0, high: 3, low: -2, fetched_at: 2 } } ) );
		expect( shown.querySelector( '.wn' ).textContent ).toBe( '0°' );
		expect( shown.querySelector( '[data-waitcast-weather="clear-sky"]' ).hidden ).toBe( false );
		expect( shown.querySelector( '[data-waitcast-weather="rain"]' ).hidden ).toBe( true );

		panel.draw( board( { weather: { icon: 'rain', temperature: 21, high: 24, low: 17, fetched_at: 1 }, config: options( { weather: false } ) } ) );
		expect( shown.hidden ).toBe( true );

		panel.draw( board() );
		expect( shown.hidden ).toBe( true );
	} );

	it( 'sends the last ETag, and a 304 changes nothing', async () => {
		device.answers.push( ok( board(), '"v1"' ) );
		await panel.start();
		expect( device.calls[ 0 ].path ).toBe( 'panel' );
		expect( device.calls[ 0 ].opts.headers ).toEqual( {} );

		device.answers.push( { ok: false, status: 304, data: null, headers: headers( null ) } );
		await vi.advanceTimersByTimeAsync( POLL_EVERY );
		expect( device.calls[ 1 ].opts.headers ).toEqual( { 'If-None-Match': '"v1"' } );
		expect( q( '[data-waitcast-panel="call"] .t' ).textContent ).toBe( 'A023' );
		expect( panel.state().etag ).toBe( '"v1"' );
	} );

	it( 'marks a new call, and a call again, for a while', async () => {
		device.answers.push( ok( board() ) );
		await panel.start();
		const heard = vi.fn();
		document.addEventListener( 'waitcast:call', heard );

		device.answers.push( ok( board( { current: { key: '8-120', code: 'A024', counter: 'Guichê 1', service: 'Matrícula', name: null } } ), '"v2"' ) );
		await vi.advanceTimersByTimeAsync( POLL_EVERY );
		expect( root().classList.contains( 'is-calling' ) ).toBe( true );
		expect( heard ).toHaveBeenCalledTimes( 1 );
		expect( heard.mock.calls[ 0 ][ 0 ].detail.code ).toBe( 'A024' );
		expect( heard.mock.calls[ 0 ][ 0 ].detail.repeat ).toBe( 0 );

		// The same board again: no new call.
		device.answers.push( ok( board( { current: { key: '8-120', code: 'A024', counter: 'Guichê 1', service: 'Matrícula', name: null } } ), '"v3"' ) );
		await vi.advanceTimersByTimeAsync( POLL_EVERY );
		expect( heard ).toHaveBeenCalledTimes( 1 );

		await vi.advanceTimersByTimeAsync( CALL_HOLD );
		expect( root().classList.contains( 'is-calling' ) ).toBe( false );

		// Called again: the same ticket, a new key.
		device.answers.push( ok( board( { current: { key: '8-150', code: 'A024', counter: 'Guichê 1', service: 'Matrícula', name: null } } ), '"v4"' ) );
		await vi.advanceTimersByTimeAsync( POLL_EVERY * 6 );
		expect( heard ).toHaveBeenCalledTimes( 2 );

		// A new call while one holds restarts the hold.
		await vi.advanceTimersByTimeAsync( CALL_HOLD - POLL_EVERY );
		device.answers.push( ok( board( { current: { key: '9-200', code: 'P004', counter: 'Guichê 2', kind: 'Priority', service: 'Matrícula', name: null } } ), '"v5"' ) );
		await vi.advanceTimersByTimeAsync( POLL_EVERY );
		expect( heard ).toHaveBeenCalledTimes( 3 );
		await vi.advanceTimersByTimeAsync( CALL_HOLD - POLL_EVERY );
		expect( root().classList.contains( 'is-calling' ) ).toBe( true );
		await vi.advanceTimersByTimeAsync( POLL_EVERY );
		expect( root().classList.contains( 'is-calling' ) ).toBe( false );
		document.removeEventListener( 'waitcast:call', heard );
	} );

	it( 'redraws when the layout or the orientation changes', async () => {
		device.answers.push( ok( board() ) );
		await panel.start();

		panel.draw( board( { config: options( { layout: 'b', orientation: 'portrait' } ) } ) );
		expect( q( '.layout-a' ) ).toBeNull();
		expect( q( '.layout-b' ) ).not.toBeNull();
		expect( root().className ).toBe( 'wc-panel wc-panel-layout-b wc-panel-theme-default is-portrait is-loading' );
		expect( q( '[data-waitcast-panel="call"] .t' ).textContent ).toBe( 'A023' );
	} );

	it( 'takes the theme\'s class and tokens, and drops them on a switch (#777)', async () => {
		device.answers.push( ok( board( { config: options( { theme: 'calm', theme_tokens: { '--wc-p-radius': '12px', '--wc-p-gap': '3vmin', 'color': 'red' } } ) } ) ) );
		await panel.start();
		expect( root().classList.contains( 'wc-panel-theme-calm' ) ).toBe( true );
		expect( root().getAttribute( 'data-wc-layout' ) ).toBe( 'a' );
		expect( root().style.getPropertyValue( '--wc-p-radius' ) ).toBe( '12px' );
		expect( root().style.getPropertyValue( '--wc-p-gap' ) ).toBe( '3vmin' );
		expect( root().style.getPropertyValue( 'color' ) ).toBe( '' );

		panel.draw( board( { config: options( { theme: 'default', theme_tokens: {} } ) } ) );
		expect( root().classList.contains( 'wc-panel-theme-calm' ) ).toBe( false );
		expect( root().classList.contains( 'wc-panel-theme-default' ) ).toBe( true );
		expect( root().style.getPropertyValue( '--wc-p-radius' ) ).toBe( '' );
		expect( root().style.getPropertyValue( '--wc-p-gap' ) ).toBe( '' );
		// The panel's own colours stay.
		expect( root().style.getPropertyValue( '--wc-p-accent' ) ).not.toBe( '' );
	} );

	it( 'falls back to the content-only layout for one the page does not have', async () => {
		device.answers.push( ok( board( { config: options( { layout: 'zz' } ) } ) ) );
		await panel.start();
		expect( q( '.layout-d' ) ).not.toBeNull();
		expect( q( '[data-waitcast-panel="call"]' ) ).toBeNull();
	} );

	it( 'draws nothing when the page has no layout at all', async () => {
		document.querySelectorAll( 'template' ).forEach( ( t ) => t.remove() );
		device.answers.push( ok( board() ) );
		await panel.start();
		expect( root().children ).toHaveLength( 0 );
		expect( panel.state().layout ).toBeNull();
	} );

	it( 'shows the offline notice after repeated failures, and hides it on the next answer', async () => {
		device.answers.push( ok( board() ) );
		await panel.start();
		const said = [];
		document.addEventListener( 'waitcast:offline', ( event ) => said.push( event.detail ) );

		device.answers.push( new Error( 'network' ) );
		device.answers.push( { ok: false, status: 503, data: null, headers: headers( null ) } );
		await vi.advanceTimersByTimeAsync( POLL_EVERY * 2 );
		expect( q( '[data-waitcast-panel="offline"]' ).hidden ).toBe( true );

		device.answers.push( new Error( 'network' ) );
		await vi.advanceTimersByTimeAsync( POLL_EVERY );
		expect( panel.state().failures ).toBe( OFFLINE_AFTER );
		expect( q( '[data-waitcast-panel="offline"]' ).hidden ).toBe( false );
		expect( root().classList.contains( 'is-offline' ) ).toBe( true );
		// The last board stays drawn under the notice.
		expect( q( '[data-waitcast-panel="call"] .t' ).textContent ).toBe( 'A023' );

		// Offline, it asks less often.
		device.answers.push( { ok: false, status: 304, data: null, headers: headers( null ) } );
		await vi.advanceTimersByTimeAsync( POLL_EVERY );
		expect( device.calls ).toHaveLength( 4 );
		await vi.advanceTimersByTimeAsync( POLL_OFFLINE - POLL_EVERY );
		expect( device.calls ).toHaveLength( 5 );
		expect( q( '[data-waitcast-panel="offline"]' ).hidden ).toBe( true );
		expect( root().classList.contains( 'is-offline' ) ).toBe( false );
		// Each change is said once, for the voice (#30).
		expect( said ).toEqual( [ true, false ] );
	} );

	it( 'shows the connection glyph from the first failed poll to the next answer, and reports the failures of the last hour (#238)', async () => {
		device.answers.push( ok( board() ) );
		await panel.start();
		const net = () => q( '[data-waitcast-status="net"]' );
		expect( net().hidden ).toBe( true );
		expect( panel.health() ).toEqual( { failures: 0, site_errors: 0 } );

		device.answers.push( new Error( 'network' ) );
		await vi.advanceTimersByTimeAsync( POLL_EVERY );
		expect( net().hidden ).toBe( false );
		// Before the offline notice, which needs more failures.
		expect( q( '[data-waitcast-panel="offline"]' ).hidden ).toBe( true );

		device.answers.push( { ok: false, status: 304, data: null, headers: headers( null ) } );
		await vi.advanceTimersByTimeAsync( POLL_EVERY );
		expect( net().hidden ).toBe( true );

		// The count and the seconds since the last, never the device's clock.
		vi.setSystemTime( Date.now() + 30 * 1000 );
		expect( panel.health() ).toEqual( { failures: 1, site_errors: 0, failure_ago: 32 } );
		vi.setSystemTime( Date.now() + LAST_HOUR );
		expect( panel.health() ).toEqual( { failures: 0, site_errors: 0 } );
	} );

	it( 'keeps the connection glyph off when the site answers with an error, and reports those apart (#281)', async () => {
		device.answers.push( ok( board() ) );
		await panel.start();
		const net = () => q( '[data-waitcast-status="net"]' );

		device.answers.push( { ok: false, status: 503, data: null, headers: headers( null ) } );
		await vi.advanceTimersByTimeAsync( POLL_EVERY );
		expect( net().hidden ).toBe( true );
		expect( panel.state().failures ).toBe( 1 );
		expect( panel.state().dropped ).toBe( 0 );

		// A poll with no answer after it lights the glyph.
		device.answers.push( new Error( 'network' ) );
		await vi.advanceTimersByTimeAsync( POLL_EVERY );
		expect( net().hidden ).toBe( false );

		vi.setSystemTime( Date.now() + 10 * 1000 );
		expect( panel.health() ).toEqual( { failures: 1, site_errors: 1, failure_ago: 10, site_error_ago: 12 } );

		// Both kinds count towards the offline screen: the board is stale either way.
		device.answers.push( { ok: false, status: 500, data: null, headers: headers( null ) } );
		await vi.advanceTimersByTimeAsync( POLL_EVERY );
		expect( panel.state().failures ).toBe( OFFLINE_AFTER );
		expect( q( '[data-waitcast-panel="offline"]' ).hidden ).toBe( false );
	} );

	it( 'shows the download ring and the storage glyph as the content player says, across a redraw (#238)', async () => {
		device.answers.push( ok( board() ) );
		await panel.start();
		const download = () => q( '[data-waitcast-status="download"]' );
		const storage = () => q( '[data-waitcast-status="storage"]' );
		expect( download().hidden ).toBe( true );
		expect( storage().hidden ).toBe( true );

		panel.media( { downloading: true, progress: 0.416, full: true } );
		expect( download().hidden ).toBe( false );
		expect( download().style.getPropertyValue( '--wc-p-progress' ) ).toBe( '42' );
		// Never both: the storage glyph waits for the download to end.
		expect( storage().hidden ).toBe( true );

		// Another layout starts from the template, and keeps the state.
		panel.draw( board( { config: options( { layout: 'b' } ) } ) );
		expect( download().hidden ).toBe( false );
		expect( storage().hidden ).toBe( true );

		panel.media( { downloading: false, progress: 1, full: true } );
		expect( download().hidden ).toBe( true );
		expect( storage().hidden ).toBe( false );

		panel.media( { downloading: false, progress: 5, full: false } );
		expect( download().hidden ).toBe( true );
		expect( storage().hidden ).toBe( true );
		panel.media( null );
		expect( panel.state().media ).toEqual( { downloading: false, progress: 0, full: false } );
	} );

	it( 'moves the layout a whole pixel at a time, never while a call is highlighted (#239)', async () => {
		window.innerWidth = 1920;
		window.innerHeight = 1080;
		device.answers.push( ok( board( { current: null } ) ) );
		await panel.start();
		const x = () => root().style.getPropertyValue( '--wc-p-orbit-x' );
		const y = () => root().style.getPropertyValue( '--wc-p-orbit-y' );
		expect( x() ).toBe( '-22px' );
		expect( y() ).toBe( '-21px' );

		await vi.advanceTimersByTimeAsync( ORBIT_EVERY );
		expect( x() ).toBe( '-21px' );

		// A call holds the layout still while it is highlighted: called at
		// 32 s and lit for 60 s, the step due at 60 s waits for the rest.
		device.answers.push( ok( board( { config: { ...board().config, highlight: 60 }, current: { key: '8-120', code: 'A024', counter: 'Guichê 1', service: 'Matrícula', name: null } } ), '"v2"' ) );
		await vi.advanceTimersByTimeAsync( POLL_EVERY );
		expect( root().classList.contains( 'is-calling' ) ).toBe( true );
		const held = x();
		panel.changed();
		expect( x() ).toBe( held, 'A new item on the stage does not move it during a call either.' );
		await vi.advanceTimersByTimeAsync( CALL_HOLD );
		expect( root().classList.contains( 'is-calling' ) ).toBe( false );
		await vi.advanceTimersByTimeAsync( ORBIT_EVERY );
		expect( panel.state().resting ).toBe( false );
		expect( x() ).toBe( held, 'Lit after the hold, the call still holds the layout.' );
		await vi.advanceTimersByTimeAsync( 25 * 1000 );
		expect( panel.state().resting ).toBe( true );
		expect( x() ).not.toBe( held, 'At rest, the layout takes the step it missed.' );
	} );

	it( 'reloads into a newer page only at a moment nobody would notice, and says what holds it (#278, #416)', async () => {
		const updates = [];
		device.outdated = () => true;
		// The controller reloads only when the app waits for nothing.
		device.update = ( options ) => {
			updates.push( options );
			return 0 === options.waiting.length;
		};
		const last = () => updates[ updates.length - 1 ];
		const quiet = { current: null, waiting: { total: 0, general: 0, priority: 0 } };

		// Open, nobody waiting, nothing lit: only a new item on the stage.
		device.answers.push( ok( board( quiet ) ) );
		await panel.start();
		expect( last() ).toEqual( { sound: true, waiting: [ 'stage' ] } );
		panel.changed();
		expect( last() ).toEqual( { sound: true, waiting: [] } );

		// Somebody waiting holds it, a new item or not.
		panel.draw( board( { current: null } ) );
		panel.changed();
		expect( last().waiting ).toEqual( [ 'waiting' ] );

		// A call lit holds it.
		panel.draw( board( { waiting: quiet.waiting } ) );
		panel.changed();
		expect( last().waiting ).toEqual( [ 'calling' ] );

		// A message or an emergency holds it, even closed.
		panel.draw( board( Object.assign( {}, quiet, { phase: 'closed', message: { id: 'm1', title: 'Hi', body: '', seconds: 30 } } ) ) );
		panel.changed();
		// The call drawn before is still lit, and is named too.
		expect( last().waiting ).toEqual( [ 'alert', 'calling' ] );
		panel.draw( board( Object.assign( {}, quiet, { phase: 'closed', emergency: { id: 'e1', title: 'Leave', body: '', seconds: 30, level: 'red', label: 'Red' } } ) ) );
		panel.changed();
		expect( last().waiting ).toContain( 'alert' );
		panel.draw( board( Object.assign( {}, quiet, { phase: 'closed' } ) ) );
		panel.changed();
		expect( last().waiting ).not.toEqual( [] );
		expect( updates.filter( ( options ) => 0 === options.waiting.length ) ).toHaveLength( 1 );
	} );

	it( 'reloads a closed location on its poll, without waiting for a new item (#278)', async () => {
		let outdated = false;
		const update = vi.fn( () => true );
		device.outdated = () => outdated;
		device.update = update;
		const closed = { current: null, phase: 'closed', waiting: { total: 0, general: 0, priority: 0 } };
		device.answers.push( ok( board( closed ) ) );
		await panel.start();
		expect( update ).not.toHaveBeenCalled();

		outdated = true;
		device.answers.push( { ok: false, status: 304, data: null, headers: headers( '"v1"' ) } );
		await vi.advanceTimersByTimeAsync( POLL_EVERY );
		expect( update ).toHaveBeenCalledWith( { sound: true, waiting: [] } );
	} );

	it( 'leaves the page alone with a device that cannot update (#278)', async () => {
		device.answers.push( ok( board( { current: null, waiting: { total: 0 } } ) ) );
		await panel.start();
		expect( () => panel.changed() ).not.toThrow();
	} );

	it( 'steps on a new item on the stage once ORBIT_MIN has passed, and keeps the count for a reload (#276)', async () => {
		window.innerWidth = 1920;
		window.innerHeight = 1080;
		device.answers.push( ok( board( { current: null } ) ) );
		await panel.start();
		expect( panel.state().orbit ).toBe( 0 );

		await vi.advanceTimersByTimeAsync( ORBIT_MIN - 1000 );
		panel.changed();
		expect( panel.state().orbit ).toBe( 0, 'Too soon after the last step: the change waits.' );

		await vi.advanceTimersByTimeAsync( 1000 );
		panel.changed();
		expect( panel.state().orbit ).toBe( 1, 'A change after ORBIT_MIN takes the step.' );
		expect( root().style.getPropertyValue( '--wc-p-orbit-x' ) ).toBe( '-21px' );
		expect( window.localStorage.getItem( ORBIT_KEY ) ).toBe( '1' );

		// Without a change, the step comes ORBIT_EVERY after the last one.
		await vi.advanceTimersByTimeAsync( ORBIT_EVERY - 1000 );
		expect( panel.state().orbit ).toBe( 1 );
		await vi.advanceTimersByTimeAsync( 1000 );
		expect( panel.state().orbit ).toBe( 2 );
		panel.stop();

		// A reload carries on along the path.
		const again = createPanel( { window, config: CONFIG, device } );
		device.answers.push( ok( board( { current: null } ) ) );
		await again.start();
		expect( again.state().orbit ).toBe( 2 );
		expect( root().style.getPropertyValue( '--wc-p-orbit-x' ) ).toBe( orbitPixels( orbit( 2 ).x, 1080 ) + 'px' );
		again.stop();
	} );

	it( 'still moves where the browser refuses storage (#276)', async () => {
		const get = vi.spyOn( Storage.prototype, 'getItem' ).mockImplementation( () => {
			throw new Error( 'denied' );
		} );
		const set = vi.spyOn( Storage.prototype, 'setItem' ).mockImplementation( () => {
			throw new Error( 'denied' );
		} );
		const fresh = createPanel( { window, config: CONFIG, device } );
		device.answers.push( ok( board( { current: null } ) ) );
		await fresh.start();
		await vi.advanceTimersByTimeAsync( ORBIT_EVERY );
		expect( fresh.state().orbit ).toBe( 1 );
		fresh.stop();
		get.mockRestore();
		set.mockRestore();
	} );

	it( 'turns the call block neutral after the highlight time, counted from the end of the voice (#239)', async () => {
		const call = () => q( '[data-waitcast-panel="call"]' );
		const previous = () => q( '[data-waitcast-panel="previous"]' );
		device.answers.push( ok( board( { config: { ...board().config, highlight: 30 } } ) ) );
		await panel.start();
		expect( call().classList.contains( 'is-resting' ) ).toBe( false, 'After a load the call shows for a highlight time too.' );
		expect( call().textContent ).toContain( 'A023' );
		expect( previous().textContent ).toContain( 'Previous' );

		await vi.advanceTimersByTimeAsync( 30 * 1000 );
		expect( panel.state().resting ).toBe( true );
		expect( root().classList.contains( 'is-resting' ) ).toBe( true );
		expect( call().classList.contains( 'is-resting' ) ).toBe( true );
		expect( call().classList.contains( 'is-idle' ) ).toBe( true );
		expect( call().textContent ).toContain( 'Wait for your call' );
		expect( call().textContent ).not.toContain( 'A023' );
		expect( previous().hidden ).toBe( false );
		expect( previous().textContent ).toContain( 'Last call' );
		expect( previous().textContent ).toContain( 'A023', 'The call stays readable as the last call.' );
		expect( previous().textContent ).toContain( 'Guichê 2', 'With its desk.' );

		// A new call lights the block again; the time waits while the voice speaks.
		panel.draw( board( { config: { ...board().config, highlight: 30 }, current: { ...board().current, key: '9-1', code: 'A030' } } ) );
		expect( panel.state().resting ).toBe( false );
		expect( call().textContent ).toContain( 'A030' );
		expect( previous().textContent ).toContain( 'Previous' );
		panel.speaking( true );
		await vi.advanceTimersByTimeAsync( 60 * 1000 );
		expect( panel.state().resting ).toBe( false, 'Not while the voice speaks.' );
		panel.speaking( false );
		await vi.advanceTimersByTimeAsync( 30 * 1000 - 1 );
		expect( panel.state().resting ).toBe( false, 'The time counts from the end of the voice.' );
		await vi.advanceTimersByTimeAsync( 1 );
		expect( panel.state().resting ).toBe( true );

		// The block stays at rest across a redraw, and no call clears it.
		panel.draw( board( { config: { ...board().config, highlight: 30 }, current: { ...board().current, key: '9-1', code: 'A030' } } ) );
		expect( call().classList.contains( 'is-resting' ) ).toBe( true );
		panel.draw( board( { current: null } ) );
		expect( panel.state().resting ).toBe( false );
		expect( root().classList.contains( 'is-resting' ) ).toBe( false );
	} );

	it( 'paints the call in its service\'s card colour and leaves the next tickets neutral (#345, #428)', async () => {
		const call = () => q( '[data-waitcast-panel="call"]' );
		const items = () => Array.from( document.querySelectorAll( '[data-waitcast-item]' ) );
		const colored = board( {
			config: { ...board().config, highlight: 30 },
			current: { ...board().current, color: '#1d4ed8', ink: '#ffffff' },
			previous: { ...board().previous, color: '#b91c1c', ink: '#ffffff' },
			next: [ { code: 'A024', service: 'Matrícula', priority: false, color: '#facc15', ink: '#000000' }, { code: 'P003', service: 'Declarações', priority: true, level: 'Priority 80+', level_color: 'red', level_mark: '80+' } ],
		} );
		device.answers.push( ok( colored ) );
		await panel.start();

		expect( call().style.getPropertyValue( '--wc-p-accent' ) ).toBe( '#1d4ed8' );
		expect( call().style.getPropertyValue( '--wc-p-accent-ink' ) ).toBe( '#ffffff' );
		expect( call().classList.contains( 'has-color' ) ).toBe( true );
		expect( root().style.getPropertyValue( '--wc-p-accent' ) ).toBe( '#f5b942', 'The panel keeps its own accent.' );
		expect( q( '[data-waitcast-panel="previous"]' ).getAttribute( 'style' ) ).toBeNull( 'The previous ticket stays muted.' );
		expect( items()[ 0 ].getAttribute( 'style' ) ).toBeNull( 'A next ticket stays neutral, even if its service has a colour.' );
		expect( items()[ 0 ].classList.contains( 'has-color' ) ).toBe( false );
		expect( items()[ 0 ].querySelector( '.pm' ).hidden ).toBe( true );
		expect( items()[ 1 ].querySelector( '.pm' ).hidden ).toBe( false, 'A priority ticket carries the mark.' );
		expect( items()[ 1 ].querySelector( '.pm' ).classList.contains( 'is-tier-red' ) ).toBe( true, 'The mark wears its level\'s colour (#504).' );
		expect( items()[ 0 ].querySelector( '.pm' ).className ).toBe( 'pm' );
		// One mark (#512): "80+" alone, the level's name its label.
		expect( items()[ 1 ].querySelector( '.px' ).hidden ).toBe( false );
		expect( items()[ 1 ].querySelector( '.px' ).textContent ).toBe( '80+' );
		expect( items()[ 1 ].querySelector( '.pi' ).hidden ).toBe( true );
		expect( items()[ 1 ].querySelector( '.pm' ).getAttribute( 'aria-label' ) ).toBe( 'Priority 80+' );

		// Resting, the block reads "Wait for your call" in the panel's accent.
		await vi.advanceTimersByTimeAsync( 30 * 1000 );
		expect( call().classList.contains( 'is-resting' ) ).toBe( true );
		expect( call().style.getPropertyValue( '--wc-p-accent' ) ).toBe( '' );
		expect( call().classList.contains( 'has-color' ) ).toBe( false );

		// A new call of a service without a colour takes the panel's accent.
		panel.draw( board( { current: { ...board().current, key: '9-1', code: 'A030', color: '', ink: '' } } ) );
		vi.advanceTimersByTime( AFTER_SOUND );
		expect( call().textContent ).toContain( 'A030' );
		expect( call().style.getPropertyValue( '--wc-p-accent' ) ).toBe( '' );

		// A coloured call, then nobody served: the idle block keeps no colour.
		panel.draw( board( { current: { ...board().current, key: '9-2', code: 'A031', color: '#0f766e', ink: '#ffffff' } } ) );
		vi.advanceTimersByTime( AFTER_SOUND );
		expect( call().style.getPropertyValue( '--wc-p-accent' ) ).toBe( '#0f766e' );
		panel.draw( board( { current: null } ) );
		vi.advanceTimersByTime( AFTER_SOUND );
		expect( call().classList.contains( 'is-idle' ) ).toBe( true );
		expect( call().style.getPropertyValue( '--wc-p-accent' ) ).toBe( '' );
		expect( call().style.getPropertyValue( '--wc-p-accent-ink' ) ).toBe( '' );

		// A value that is not a colour paints nothing.
		panel.draw( board( { current: { ...board().current, key: '9-3', color: 'red', ink: '#ffffff' } } ) );
		vi.advanceTimersByTime( AFTER_SOUND );
		expect( call().style.getPropertyValue( '--wc-p-accent' ) ).toBe( '' );
	} );

	it( 'shows one priority mark on a priority call only, in its level (#428, #504, #512)', async () => {
		const badge = () => q( '[data-waitcast-panel="call"] .pb' );
		device.answers.push( ok( board( { current: { ...board().current, priority: true, level: 'Priority 80+', level_color: 'red', level_mark: '80+', color: '#1d4ed8', ink: '#ffffff' } } ) ) );
		await panel.start();
		expect( badge().hidden ).toBe( false );
		expect( badge().querySelector( '.px' ).hidden ).toBe( false );
		expect( badge().querySelector( '.px' ).textContent ).toBe( '80+' );
		expect( badge().querySelector( '.pi' ).hidden ).toBe( true, '80+ never wears the icon beside it.' );
		expect( badge().getAttribute( 'aria-label' ) ).toBe( 'Priority 80+' );
		expect( badge().classList.contains( 'is-tier-red' ) ).toBe( true );
		panel.draw( board( { current: { ...board().current, key: '9-5', priority: true, level: 'Priority service', level_color: 'gold' } } ) );
		vi.advanceTimersByTime( AFTER_SOUND );
		expect( badge().querySelector( '.pi' ).hidden ).toBe( false, 'Every other level wears the icon.' );
		expect( badge().querySelector( '.px' ).hidden ).toBe( true );
		expect( badge().getAttribute( 'aria-label' ) ).toBe( 'Priority service' );
		expect( badge().classList.contains( 'is-tier-red' ) ).toBe( false, 'A new call never keeps the last level\'s colour.' );
		expect( badge().classList.contains( 'is-tier-gold' ) ).toBe( true );
		panel.draw( board( { current: { ...board().current, key: '9-6', priority: true, level: '', level_color: 'is-x bad' } } ) );
		vi.advanceTimersByTime( AFTER_SOUND );
		expect( badge().className ).toBe( 'pb' );
		expect( badge().getAttribute( 'aria-label' ) ).toBe( 'Priority', 'With no level name, the mark keeps the template\'s label.' );
		panel.draw( board( { current: { ...board().current, key: '9-4', priority: false } } ) );
		vi.advanceTimersByTime( AFTER_SOUND );
		expect( badge().hidden ).toBe( true );
	} );

	it( 'holds the highlight time to the setting\'s range', () => {
		expect( highlightFor( {} ) ).toBe( HIGHLIGHT_DEFAULT * 1000 );
		expect( highlightFor( { highlight: 'x' } ) ).toBe( HIGHLIGHT_DEFAULT * 1000 );
		expect( highlightFor( { highlight: 3 } ) ).toBe( HIGHLIGHT_MIN * 1000 );
		expect( highlightFor( { highlight: 999 } ) ).toBe( HIGHLIGHT_MAX * 1000 );
		expect( highlightFor( { highlight: 45 } ) ).toBe( 45000 );
		expect( highlightFor( null ) ).toBe( HIGHLIGHT_DEFAULT * 1000 );
	} );

	it( 'goes dark while closed with nothing to play, and lights for a call, a message or an emergency (#239)', async () => {
		const dark = () => q( '[data-wc-panel="dark"]' );
		device.answers.push( ok( board( { phase: 'open' } ) ) );
		await panel.start();
		expect( dark().hidden ).toBe( true, 'Open, the panel shows.' );

		panel.draw( board( { phase: 'closed' } ) );
		expect( dark().hidden ).toBe( false );
		expect( root().classList.contains( 'is-dark' ) ).toBe( true );
		expect( q( '[data-wc-dark="clock"]' ).textContent ).toMatch( /\d{2}:\d{2}/ );
		const where = () => dark().style.getPropertyValue( '--wc-p-dark-x' ) + ' ' + dark().style.getPropertyValue( '--wc-p-dark-y' );
		const spot = where();
		expect( spot ).toMatch( /^\d+% \d+%$/ );

		// An item marked for outside the hours plays: the panel shows.
		panel.playing( true );
		expect( dark().hidden ).toBe( true );
		panel.playing( false );
		expect( dark().hidden ).toBe( false );

		// The clock moves every few minutes.
		await vi.advanceTimersByTimeAsync( DARK_MOVE );
		expect( where() ).not.toBe( spot );

		// A message lights it for its seconds.
		panel.draw( board( { phase: 'closed', message: { id: 'm1', title: 'Hi', body: '', seconds: 30 } } ) );
		expect( dark().hidden ).toBe( true );
		await vi.advanceTimersByTimeAsync( 30 * 1000 );
		expect( dark().hidden ).toBe( false );

		// So does an emergency notice.
		panel.draw( board( { phase: 'closed', emergency: { id: 'e1', title: 'Leave', body: '', seconds: 30, level: 'red', label: 'Red' } } ) );
		expect( dark().hidden ).toBe( true );
		await vi.advanceTimersByTimeAsync( 30 * 1000 );
		expect( dark().hidden ).toBe( false );

		// And a call, while it is highlighted.
		panel.draw( board( { phase: 'closed', current: { key: '8-120', code: 'A024', counter: 'Guichê 1', service: 'Matrícula', name: null } } ) );
		expect( dark().hidden ).toBe( true );
		await vi.advanceTimersByTimeAsync( CALL_HOLD );
		expect( dark().hidden ).toBe( false );

		panel.stop();
		expect( dark().hidden ).toBe( true );
	} );

	it( 'keeps the layout lit when closed if the panel says so (#239)', async () => {
		device.answers.push( ok( board( { phase: 'closed', config: options( { dark_closed: false } ) } ) ) );
		await panel.start();
		expect( q( '[data-wc-panel="dark"]' ).hidden ).toBe( true );
		expect( panel.state().dark ).toBe( false );
	} );

	describe( 'the call queue (#543)', () => {
		const call = ( key, code ) => ( { key, code, counter: 'Guichê 1', kind: 'General', service: 'Matrícula', name: null } );
		const A = call( '1-10', 'A001' );
		const B = call( '2-20', 'A002' );
		const C = call( '3-20', 'A003' );
		const D = call( '4-21', 'A004' );
		const shown = () => q( '[data-waitcast-panel="call"] .t' ).textContent;
		const before = () => q( '[data-waitcast-panel="previous"] .t' ).textContent;
		let heard;

		beforeEach( () => {
			heard = [];
			document.addEventListener( 'waitcast:call', record );
		} );

		afterEach( () => {
			document.removeEventListener( 'waitcast:call', record );
		} );

		function record( event ) {
			heard.push( event.detail.code );
		}

		it( 'announces the calls of one poll one after another, in call order', async () => {
			expect( AFTER_SOUND ).toBe( 2000, 'Two seconds on screen after the sound ends: the maintainer\'s decision.' );
			device.answers.push( ok( board( { current: A, previous: null, calls: [ A ] } ) ) );
			await panel.start();
			expect( heard ).toEqual( [], 'The first board after a load announces nothing.' );

			panel.draw( board( { current: D, previous: C, calls: [ A, B, C, D ] } ) );
			expect( heard ).toEqual( [ 'A002' ] );
			expect( shown() ).toBe( 'A002' );
			expect( before() ).toBe( 'A001', 'Previous is the call shown before.' );
			expect( panel.state().queued ).toBe( 2 );

			vi.advanceTimersByTime( AFTER_SOUND - 1 );
			expect( heard ).toEqual( [ 'A002' ] );
			vi.advanceTimersByTime( 1 );
			expect( heard ).toEqual( [ 'A002', 'A003' ] );
			expect( shown() ).toBe( 'A003' );
			expect( before() ).toBe( 'A002' );

			vi.advanceTimersByTime( AFTER_SOUND );
			expect( heard ).toEqual( [ 'A002', 'A003', 'A004' ] );
			expect( shown() ).toBe( 'A004' );
			expect( before() ).toBe( 'A003' );

			// The same board again queues nothing.
			panel.draw( board( { current: D, previous: C, calls: [ A, B, C, D ] } ) );
			vi.advanceTimersByTime( AFTER_SOUND );
			expect( heard ).toHaveLength( 3 );
			expect( panel.state().showing ).toBeNull();
			expect( panel.state().queued ).toBe( 0 );
		} );

		it( 'waits for the voice to end, then AFTER_SOUND, before the next call', async () => {
			device.answers.push( ok( board( { current: A, calls: [ A ] } ) ) );
			await panel.start();
			// The voice says it speaks the moment a call reaches it.
			const voice = () => panel.speaking( true );
			document.addEventListener( 'waitcast:call', voice );

			panel.draw( board( { current: C, calls: [ A, B, C ] } ) );
			expect( heard ).toEqual( [ 'A002' ] );
			vi.advanceTimersByTime( SHOW_CAP / 2 );
			expect( heard ).toEqual( [ 'A002' ], 'A call is never cut while its voice speaks.' );

			panel.speaking( false );
			vi.advanceTimersByTime( AFTER_SOUND - 1 );
			expect( heard ).toEqual( [ 'A002' ] );
			vi.advanceTimersByTime( 1 );
			expect( heard ).toEqual( [ 'A002', 'A003' ] );

			// A voice that never says it ended holds a call SHOW_CAP at most.
			panel.draw( board( { current: D, calls: [ A, B, C, D ] } ) );
			vi.advanceTimersByTime( SHOW_CAP - 1 );
			expect( heard ).toEqual( [ 'A002', 'A003' ] );
			vi.advanceTimersByTime( 1 );
			expect( heard ).toEqual( [ 'A002', 'A003', 'A004' ] );
			document.removeEventListener( 'waitcast:call', voice );
		} );

		it( 'ignores a call again of a ticket still waiting to be announced', async () => {
			device.answers.push( ok( board( { current: A, calls: [ A ] } ) ) );
			await panel.start();

			panel.draw( board( { current: C, calls: [ A, B, C ] } ) );
			expect( heard ).toEqual( [ 'A002' ] );
			const recalled = { ...C, key: '3-25' };
			panel.draw( board( { current: recalled, calls: [ A, B, recalled ] } ) );
			expect( panel.state().queued ).toBe( 1, 'A003 waits once.' );
			vi.advanceTimersByTime( 3 * AFTER_SOUND );
			expect( heard ).toEqual( [ 'A002', 'A003' ] );

			// Once announced, a call again is a new call.
			const again = { ...C, key: '3-40' };
			panel.draw( board( { current: again, calls: [ A, B, again ] } ) );
			expect( heard ).toEqual( [ 'A002', 'A003', 'A003' ] );
		} );

		it( 'announces a call again, and a call already over, then shows the board', async () => {
			device.answers.push( ok( board( { current: A, calls: [ A ] } ) ) );
			await panel.start();

			const again = { ...A, key: '1-30' };
			panel.draw( board( { current: again, calls: [ again ] } ) );
			expect( heard ).toEqual( [ 'A001' ], 'A call again is a new call.' );
			vi.advanceTimersByTime( AFTER_SOUND );

			// B was called and finished within one poll: nobody is served.
			panel.draw( board( { current: null, previous: B, calls: [ again, B ] } ) );
			expect( heard ).toEqual( [ 'A001', 'A002' ] );
			expect( shown() ).toBe( 'A002' );
			vi.advanceTimersByTime( AFTER_SOUND );
			expect( q( '[data-waitcast-panel="call"]' ).classList.contains( 'is-idle' ) ).toBe( true, 'Its time over, the board shows nobody served.' );
			expect( before() ).toBe( 'A002' );
		} );
	} );

	describe( 'the new-ticket alert (#546)', () => {
		const A = { key: '1-10', code: 'A001', counter: 'Guichê 1', kind: 'General', service: 'Matrícula', name: null };
		const B = { key: '2-20', code: 'A002', counter: 'Guichê 2', kind: 'General', service: 'Matrícula', name: null };
		const wake = ( id ) => ( { id, text: 'Nova senha na fila. Aguarde ser chamado.' } );
		const callEl = () => q( '[data-waitcast-panel="call"]' );
		let woke;
		let called;

		beforeEach( () => {
			woke = [];
			called = [];
			document.addEventListener( 'waitcast:wake', hearWake );
			document.addEventListener( 'waitcast:call', hearCall );
		} );

		afterEach( () => {
			document.removeEventListener( 'waitcast:wake', hearWake );
			document.removeEventListener( 'waitcast:call', hearCall );
		} );

		function hearWake( event ) {
			woke.push( event.detail.id );
		}

		function hearCall( event ) {
			called.push( event.detail.code );
		}

		it( 'shows once in the call\'s place, hands its text to the voice and leaves AFTER_SOUND past it', async () => {
			expect( WAKE_STALE ).toBe( 60 * 1000 );
			device.answers.push( ok( board( { current: A, calls: [ A ], wake: wake( 'w0' ) } ) ) );
			await panel.start();
			expect( woke ).toEqual( [], 'An alert raised before a load is not played again.' );
			panel.draw( board( { current: A, calls: [ A ], wake: wake( 'w0' ) } ) );
			expect( woke ).toEqual( [], 'Nor on the boards after it.' );

			panel.draw( board( { current: A, calls: [ A ], wake: wake( 'w1' ) } ) );
			expect( woke ).toEqual( [ 'w1' ] );
			expect( callEl().classList.contains( 'is-wake' ) ).toBe( true );
			expect( callEl().classList.contains( 'is-idle' ) ).toBe( true, 'Option A: the outline, not the solid block.' );
			expect( q( '.wt' ).textContent ).toBe( 'Nova senha na fila. Aguarde ser chamado.' );
			expect( q( '.wk' ).hidden ).toBe( false );
			expect( q( '[data-waitcast-panel="call"] .t' ).hidden ).toBe( true, 'No ticket on the card.' );
			expect( q( '[data-waitcast-panel="previous"] .t' ).textContent ).toBe( 'A001', 'The last call stays readable.' );
			expect( root().classList.contains( 'is-calling' ) ).toBe( true, 'Music and video behave as for a call.' );
			expect( panel.state().showing ).toBe( 'wake:w1' );

			panel.speaking( true );
			vi.advanceTimersByTime( SHOW_CAP / 2 );
			expect( callEl().classList.contains( 'is-wake' ) ).toBe( true );
			panel.speaking( false );
			vi.advanceTimersByTime( AFTER_SOUND - 1 );
			expect( callEl().classList.contains( 'is-wake' ) ).toBe( true );
			vi.advanceTimersByTime( 1 );
			expect( callEl().classList.contains( 'is-wake' ) ).toBe( false );
			expect( q( '[data-waitcast-panel="call"] .t' ).textContent ).toBe( 'A001', 'The board shows again.' );

			panel.draw( board( { current: A, calls: [ A ], wake: wake( 'w1' ) } ) );
			expect( woke ).toEqual( [ 'w1' ], 'The same alert plays once.' );
		} );

		it( 'gives way to a call that arrives before it shows or while it shows', async () => {
			device.answers.push( ok( board( { current: A, calls: [ A ] } ) ) );
			await panel.start();

			panel.draw( board( { current: B, calls: [ A, B ], wake: wake( 'w1' ) } ) );
			expect( called ).toEqual( [ 'A002' ] );
			vi.advanceTimersByTime( AFTER_SOUND );
			expect( woke ).toEqual( [], 'A call on the same board drops the alert.' );

			panel.draw( board( { current: B, calls: [ A, B ], wake: wake( 'w2' ) } ) );
			expect( woke ).toEqual( [ 'w2' ] );
			const C = { ...A, key: '3-30', code: 'A003' };
			panel.draw( board( { current: C, calls: [ A, B, C ], wake: wake( 'w2' ) } ) );
			expect( called ).toEqual( [ 'A002', 'A003' ], 'A call takes the alert\'s place at once.' );
			expect( callEl().classList.contains( 'is-wake' ) ).toBe( false );
			expect( q( '[data-waitcast-panel="call"] .t' ).textContent ).toBe( 'A003' );
		} );

		it( 'waits behind a call and a message, and is dropped when stale or under an emergency', async () => {
			device.answers.push( ok( board( { current: A, calls: [ A ] } ) ) );
			await panel.start();

			const again = { ...A, key: '1-11' };
			panel.draw( board( { current: again, calls: [ again ] } ) );
			panel.draw( board( { current: again, calls: [ again ], wake: wake( 'w1' ) } ) );
			expect( woke ).toEqual( [], 'Behind the call on screen.' );
			vi.advanceTimersByTime( AFTER_SOUND );
			expect( woke ).toEqual( [ 'w1' ], 'Then it shows.' );
			vi.advanceTimersByTime( AFTER_SOUND );

			const later = { ...A, key: '1-12' };
			const last = { ...A, key: '1-13' };
			panel.draw( board( { current: later, calls: [ later ] } ) );
			panel.draw( board( { current: later, calls: [ later ], wake: wake( 'w1b' ) } ) );
			panel.draw( board( { current: last, calls: [ later, last ], wake: wake( 'w1b' ) } ) );
			vi.advanceTimersByTime( 3 * AFTER_SOUND );
			expect( woke ).toEqual( [ 'w1' ], 'A call that arrives while it waits drops it.' );

			panel.draw( board( { current: last, calls: [ later, last ], wake: wake( 'w2' ), message: { id: 'm1', title: 'Hi', body: '', seconds: 10 } } ) );
			expect( woke ).toEqual( [ 'w1' ], 'A message on screen keeps it back.' );
			vi.advanceTimersByTime( 10 * 1000 );
			expect( woke ).toEqual( [ 'w1', 'w2' ], 'It goes when the message leaves.' );
			vi.advanceTimersByTime( AFTER_SOUND );

			panel.draw( board( { current: last, calls: [ later, last ], wake: wake( 'w3' ), message: { id: 'm2', title: 'Long', body: '', seconds: 90 } } ) );
			vi.advanceTimersByTime( 90 * 1000 );
			expect( woke ).toEqual( [ 'w1', 'w2' ], 'Kept back past WAKE_STALE, it is old news.' );
			expect( panel.state().queued ).toBe( 0 );

			panel.draw( board( { current: last, calls: [ later, last ], wake: wake( 'w4' ), emergency: { id: 'e1', title: 'Leave', body: '', seconds: 30, level: 'red', label: 'Red' } } ) );
			expect( woke ).toEqual( [ 'w1', 'w2' ], 'Never during an emergency.' );
		} );
	} );

	it( 'hands the configuration\'s repeat to the voice with a new call', async () => {
		device.answers.push( ok( board() ) );
		await panel.start();
		const heard = vi.fn();
		document.addEventListener( 'waitcast:call', heard );
		device.answers.push( ok( board( { config: options( { repeat: 2 } ), current: { key: '9-1', code: 'P003', counter: '', service: '', name: null } } ), '"v2"' ) );
		await vi.advanceTimersByTimeAsync( POLL_EVERY );
		expect( heard.mock.calls[ 0 ][ 0 ].detail ).toMatchObject( { code: 'P003', repeat: 2 } );
	} );

	it( 'shows a message over the media for its seconds, and says each change', async () => {
		const heard = vi.fn();
		document.addEventListener( 'waitcast:message', heard );
		const region = () => q( '[data-waitcast-panel="message"]' );
		device.answers.push( ok( board( { message: { id: 'm1', title: 'Was showing', body: '', seconds: 30 } } ) ) );
		await panel.start();
		expect( region().hidden ).toBe( false );
		expect( q( '.mt' ).textContent ).toBe( 'Was showing' );
		expect( q( '.mb' ).hidden ).toBe( true );
		expect( heard.mock.calls[ 0 ][ 0 ].detail.fresh ).toBe( false );

		device.answers.push( ok( board( { message: { id: 'm2', title: '<b>Down</b>', body: 'Please wait', seconds: 10 } } ), '"v2"' ) );
		await vi.advanceTimersByTimeAsync( POLL_EVERY );
		expect( q( '.mt' ).textContent ).toBe( '<b>Down</b>' );
		expect( q( '.mt b' ) ).toBeNull();
		expect( q( '.mb' ).textContent ).toBe( 'Please wait' );
		expect( root().classList.contains( 'has-message' ) ).toBe( true );
		expect( heard ).toHaveBeenCalledTimes( 2 );
		expect( heard.mock.calls[ 1 ][ 0 ].detail ).toMatchObject( { id: 'm2', fresh: true } );

		// The same message on the next board says nothing again.
		device.answers.push( ok( board( { message: { id: 'm2', title: '<b>Down</b>', body: 'Please wait', seconds: 8 } } ), '"v3"' ) );
		await vi.advanceTimersByTimeAsync( POLL_EVERY );
		expect( heard ).toHaveBeenCalledTimes( 2 );

		// It leaves on the panel's own clock, with no answer from the site.
		device.answers.push( { ok: false, status: 304, data: null, headers: headers( null ) } );
		await vi.advanceTimersByTimeAsync( 10 * 1000 );
		expect( region().hidden ).toBe( true );
		expect( root().classList.contains( 'has-message' ) ).toBe( false );
		expect( heard.mock.calls[ heard.mock.calls.length - 1 ][ 0 ].detail ).toBeNull();
		expect( panel.state().message ).toBe( '' );
		document.removeEventListener( 'waitcast:message', heard );
	} );

	it( 'keeps the message class across a redraw, and drops a message with no time left', async () => {
		device.answers.push( ok( board( { message: { id: 'm1', title: 'T', body: '', seconds: 30 } } ) ) );
		await panel.start();
		panel.draw( board( { config: options( { layout: 'b' } ), message: { id: 'm1', title: 'T', body: '', seconds: 28 } } ) );
		expect( root().classList.contains( 'has-message' ) ).toBe( true );
		expect( q( '.layout-b .mt' ).textContent ).toBe( 'T' );
		panel.draw( board( { message: { id: 'm3', title: 'Late', body: '', seconds: 0 } } ) );
		expect( root().classList.contains( 'has-message' ) ).toBe( false );
	} );

	it( 'shows an emergency notice over the whole screen for its seconds, and says each change', async () => {
		const heard = vi.fn();
		document.addEventListener( 'waitcast:emergency', heard );
		const el = () => q( '[data-wc-panel="emergency"]' );
		const part = ( name ) => q( `[data-wc-emergency="${ name }"]` );
		device.answers.push( ok( board( { emergency: { id: 'e1', level: 'yellow', label: 'Attention', title: 'Was showing', body: '', seconds: 30 } } ) ) );
		await panel.start();
		expect( el().hidden ).toBe( false );
		expect( part( 'title' ).textContent ).toBe( 'Was showing' );
		expect( part( 'body' ).hidden ).toBe( true );
		expect( root().classList.contains( 'has-emergency' ) ).toBe( true );
		expect( heard.mock.calls[ 0 ][ 0 ].detail.fresh ).toBe( false );
		expect( part( 'label' ).textContent ).toBe( 'Attention' );
		expect( el().classList.contains( 'is-level-yellow' ) ).toBe( true );

		device.answers.push( ok( board( { config: options( { layout: 'b' } ), emergency: { id: 'e2', level: 'Red!', label: 'Emergency', title: '<b>Leave</b>', body: 'By the stairs', seconds: 10 } } ), '"v2"' ) );
		await vi.advanceTimersByTimeAsync( POLL_EVERY );
		expect( part( 'title' ).textContent ).toBe( '<b>Leave</b>' );
		expect( q( '[data-wc-emergency="title"] b' ) ).toBeNull();
		expect( part( 'body' ).textContent ).toBe( 'By the stairs' );
		expect( part( 'body' ).hidden ).toBe( false );
		expect( root().classList.contains( 'has-emergency' ) ).toBe( true );
		expect( heard.mock.calls[ 1 ][ 0 ].detail ).toMatchObject( { id: 'e2', fresh: true } );
		expect( panel.state().emergency ).toBe( 'e2' );
		expect( part( 'label' ).textContent ).toBe( 'Emergency' );
		expect( el().className ).not.toMatch( /is-level-/ );

		device.answers.push( { ok: false, status: 304, data: null, headers: headers( null ) } );
		await vi.advanceTimersByTimeAsync( 10 * 1000 );
		expect( el().hidden ).toBe( true );
		expect( root().classList.contains( 'has-emergency' ) ).toBe( false );
		expect( heard.mock.calls[ heard.mock.calls.length - 1 ][ 0 ].detail ).toBeNull();
		document.removeEventListener( 'waitcast:emergency', heard );
	} );

	it( 'says when the diagnostic card comes and goes, once per card, with what the panel knows (#292)', async () => {
		const heard = vi.fn();
		document.addEventListener( 'waitcast:diagnostic', heard );
		device.answers.push( ok( board( { diagnostic: { id: 'd1', seconds: 180 } } ) ) );
		await panel.start();
		expect( heard ).toHaveBeenCalledTimes( 1 );
		const detail = heard.mock.calls[ 0 ][ 0 ].detail;
		expect( detail ).toMatchObject( { id: 'd1', seconds: 180 } );
		expect( typeof detail.location ).toBe( 'string' );
		expect( detail.read() ).toMatchObject( { failures: 0, answered: Date.now() } );
		expect( panel.state().diagnostic ).toBe( 'd1' );

		panel.draw( board( { diagnostic: { id: 'd1', seconds: 120 } } ) );
		expect( heard ).toHaveBeenCalledTimes( 1 );

		panel.draw( board( { diagnostic: null } ) );
		expect( heard ).toHaveBeenCalledTimes( 2 );
		expect( heard.mock.calls[ 1 ][ 0 ].detail ).toBeNull();
		expect( panel.state().diagnostic ).toBe( '' );
		document.removeEventListener( 'waitcast:diagnostic', heard );
	} );

	it( 'says a sound test once per id, with what and the levels, even after a reload (#321)', async () => {
		const heard = vi.fn();
		document.addEventListener( 'waitcast:sound-test', heard );
		device.answers.push( ok( board( { sound_test: { id: 't1', what: 'chime', chime: 75, content: 50 } } ) ) );
		await panel.start();
		expect( heard ).toHaveBeenCalledTimes( 1 );
		expect( heard.mock.calls[ 0 ][ 0 ].detail ).toEqual( { id: 't1', what: 'chime', chime: 75, content: 50 } );
		expect( window.localStorage.getItem( SOUND_TEST_KEY ) ).toBe( 't1' );

		panel.draw( board( { sound_test: { id: 't1' } } ) );
		panel.draw( board( { sound_test: null } ) );
		expect( heard ).toHaveBeenCalledTimes( 1 );
		expect( keepable( board( { sound_test: { id: 't1' } } ) ) ).not.toHaveProperty( 'sound_test' );

		const reloaded = createPanel( { window, config: CONFIG, device } );
		reloaded.draw( board( { sound_test: { id: 't1' } } ) );
		expect( heard ).toHaveBeenCalledTimes( 1 );
		reloaded.draw( board( { sound_test: { id: 't2' } } ) );
		expect( heard ).toHaveBeenCalledTimes( 2 );
		document.removeEventListener( 'waitcast:sound-test', heard );
	} );

	it( 'keeps the offline class across a redraw', async () => {
		device.answers.push( ok( board() ) );
		await panel.start();
		root().classList.add( 'is-offline' );
		panel.draw( board() );
		expect( root().classList.contains( 'is-offline' ) ).toBe( true );
	} );

	it( 'stops when the device is no longer a paired panel', async () => {
		device.answers.push( ok( board() ) );
		await panel.start();

		device.answers.push( { ok: false, status: 401, data: null, headers: headers( null ) } );
		await vi.advanceTimersByTimeAsync( POLL_EVERY );
		expect( panel.state().running ).toBe( false );
		await vi.advanceTimersByTimeAsync( POLL_EVERY * 5 );
		expect( device.calls ).toHaveLength( 2 );
	} );

	it( 'shows the site\'s time when the computer\'s clock is off (#266)', async () => {
		device.now = () => Date.now() + 2 * 60 * 60 * 1000;
		device.answers.push( ok( board() ) );
		await panel.start();
		expect( q( '[data-waitcast-panel="clock"]' ).textContent ).toMatch( /12:05/ );
		expect( q( '[data-waitcast-panel="clock"]' ).getAttribute( 'datetime' ) ).toBe( '2026-12-06T15:05:00.000Z' );
	} );

	it( 'shows the time alone, on the 24-hour clock whatever the locale (#816)', async () => {
		// 16:05 in São Paulo, which a 12-hour locale would write as 04:05 PM.
		device.now = () => Date.now() + 6 * 60 * 60 * 1000;
		panel = createPanel( { window, config: Object.assign( {}, CONFIG, { locale: 'en-US' } ), device } );
		device.answers.push( ok( board() ) );
		await panel.start();
		expect( q( '[data-waitcast-panel="clock"]' ).textContent ).toBe( '16:05', 'No weekday, day or month, and no AM/PM.' );

		panel.draw( board( { phase: 'closed' } ) );
		expect( q( '[data-wc-dark="clock"]' ).textContent ).toBe( '16:05' );
	} );

	it( 'keeps the clock in the device timezone when the site one is unknown', async () => {
		panel = createPanel( { window, config: Object.assign( {}, CONFIG, { locale: 'en-US', timezone: 'Not/AZone' } ), device } );
		device.answers.push( ok( board() ) );
		await panel.start();
		expect( q( '[data-waitcast-panel="clock"]' ).textContent ).toMatch( /^\d{2}:\d{2}$/ );
		expect( q( '[data-waitcast-panel="clock"]' ).getAttribute( 'datetime' ) ).toBe( '2026-12-06T13:05:00.000Z' );
	} );
} );

describe( 'the panel\'s loading screen (#307)', () => {
	const LOADING = '<section data-wc-panel="loading" hidden data-wc-loading-text="Loading" data-wc-connecting-text="Connecting">' +
		'<span data-wc-loading="mark"></span><img data-wc-loading="logo" alt="" hidden><p data-wc-loading="text"></p></section>';
	const screen = () => q( '[data-wc-panel="loading"]' );
	const text = () => q( '[data-wc-loading="text"]' ).textContent;
	const never = () => new Promise( () => {} );
	let device;
	let panel;

	function make( config ) {
		device = fakeDevice();
		panel = createPanel( { window, config: Object.assign( {}, CONFIG, config || {} ), device } );
	}

	beforeEach( () => {
		vi.useFakeTimers();
		vi.setSystemTime( new Date( '2026-12-06T13:05:00Z' ) );
		window.localStorage.clear();
		document.body.innerHTML = MARKUP + LOADING;
		make();
	} );

	afterEach( () => {
		panel.stop();
		vi.restoreAllMocks();
		vi.useRealTimers();
	} );

	it( 'keeps a board without what is bound to a moment', () => {
		const data = board( { message: { id: 'm' }, emergency: { id: 'e' }, diagnostic: { id: 'd' } } );
		const kept = keepable( data );
		expect( kept ).not.toHaveProperty( 'message' );
		expect( kept ).not.toHaveProperty( 'emergency' );
		expect( kept ).not.toHaveProperty( 'diagnostic' );
		expect( kept.current.code ).toBe( 'A023' );
		expect( data.message.id ).toBe( 'm', 'The board drawn is left alone.' );
	} );

	it( 'covers the layout until the first board, for at least LOADING_MIN, with WaitCast\'s mark', async () => {
		device.answers.push( ok( board() ) );
		await panel.start();
		expect( screen().hidden ).toBe( false );
		expect( root().classList.contains( 'is-loading' ) ).toBe( true );
		expect( text() ).toBe( 'Loading' );
		expect( q( '[data-wc-loading="mark"]' ).hidden ).toBe( false );
		expect( q( '[data-wc-loading="logo"]' ).hidden ).toBe( true );
		// The board is already drawn under it.
		expect( q( '[data-waitcast-panel="call"] .t' ).textContent ).toBe( 'A023' );

		await vi.advanceTimersByTimeAsync( LOADING_MIN - 1 );
		expect( screen().hidden ).toBe( false );
		await vi.advanceTimersByTimeAsync( 1 );
		expect( screen().hidden ).toBe( true );
		expect( root().classList.contains( 'is-loading' ) ).toBe( false );
		expect( panel.state().loading ).toBe( false );
		expect( window.localStorage.getItem( BOARD_KEY ) ).toContain( 'A023' );
	} );

	it( 'shows the site\'s logo when the settings ask for it', async () => {
		make( { loading: true, logo: 'https://example.org/logo.png' } );
		device.answers.push( never() );
		panel.start();
		expect( q( '[data-wc-loading="logo"]' ).hidden ).toBe( false );
		expect( q( '[data-wc-loading="logo"]' ).getAttribute( 'src' ) ).toBe( 'https://example.org/logo.png' );
		expect( q( '[data-wc-loading="mark"]' ).hidden ).toBe( true );
	} );

	it( 'leaves at once for a board that carries a message or an emergency', async () => {
		device.answers.push( ok( board( { message: { id: 'm1', title: 'Hi', body: '', seconds: 30 } } ) ) );
		await panel.start();
		expect( screen().hidden ).toBe( true );
	} );

	it( 'leaves for a new call that comes while it still shows', async () => {
		device.answers.push( ok( board(), '"v1"' ) );
		await panel.start();
		expect( screen().hidden ).toBe( false );
		panel.draw( board( { current: { key: '8-120', code: 'A024', counter: 'Guichê 1', service: 'Matrícula', name: null } } ) );
		expect( screen().hidden ).toBe( true );
		expect( root().classList.contains( 'is-calling' ) ).toBe( true );
	} );

	it( 'says Connecting from CONNECTING_AT, and draws the stored board at LOADING_GIVE_UP', async () => {
		window.localStorage.setItem( BOARD_KEY, JSON.stringify( board() ) );
		device.answers.push( never() );
		panel.start();
		await vi.advanceTimersByTimeAsync( CONNECTING_AT - 1 );
		expect( text() ).toBe( 'Loading' );
		await vi.advanceTimersByTimeAsync( 1 );
		expect( text() ).toBe( 'Connecting' );

		await vi.advanceTimersByTimeAsync( LOADING_GIVE_UP - CONNECTING_AT );
		expect( screen().hidden ).toBe( true );
		expect( q( '[data-waitcast-panel="call"] .t' ).textContent ).toBe( 'A023' );
		expect( q( '[data-waitcast-panel="offline"]' ).hidden ).toBe( false );
	} );

	it( 'ignores a stored board of another day', async () => {
		window.localStorage.setItem( BOARD_KEY, JSON.stringify( board( { day: '2026-12-05' } ) ) );
		device.answers.push( new Error( 'network' ) );
		await panel.start();
		expect( screen().hidden ).toBe( true );
		expect( panel.state().board ).toBeNull();
	} );

	it( 'shows what is stored at once when the first poll gets no answer, then asks on BOOT_RETRY', async () => {
		window.localStorage.setItem( BOARD_KEY, JSON.stringify( board() ) );
		device.answers.push( new Error( 'network' ) );
		await panel.start();
		expect( screen().hidden ).toBe( true, 'A failed first poll leaves the loading screen.' );
		expect( q( '[data-waitcast-panel="call"] .t' ).textContent ).toBe( 'A023' );
		expect( root().classList.contains( 'is-calling' ) ).toBe( false, 'A stored call is not announced again.' );

		let asked = 1;
		for ( const wait of BOOT_RETRY.concat( [ BOOT_RETRY[ BOOT_RETRY.length - 1 ] ] ) ) {
			device.answers.push( new Error( 'network' ) );
			await vi.advanceTimersByTimeAsync( wait - 1 );
			expect( device.calls ).toHaveLength( asked );
			await vi.advanceTimersByTimeAsync( 1 );
			expect( device.calls ).toHaveLength( ++asked );
		}

		// The first board returns it to the normal poll.
		device.answers.push( ok( board() ) );
		await vi.advanceTimersByTimeAsync( BOOT_RETRY[ BOOT_RETRY.length - 1 ] );
		expect( panel.state().backoff ).toBeNull();
		expect( q( '[data-waitcast-panel="offline"]' ).hidden ).toBe( true );
		const before = device.calls.length;
		await vi.advanceTimersByTimeAsync( POLL_EVERY );
		expect( device.calls ).toHaveLength( before + 1 );
	} );

	it( 'skips the timings when the browser says it has no network', async () => {
		vi.spyOn( window.navigator, 'onLine', 'get' ).mockReturnValue( false );
		window.localStorage.setItem( BOARD_KEY, JSON.stringify( board() ) );
		await panel.start();
		expect( device.calls ).toHaveLength( 0 );
		expect( screen().hidden ).toBe( true );
		expect( q( '[data-waitcast-panel="call"] .t' ).textContent ).toBe( 'A023' );
		device.answers.push( ok( board() ) );
		await vi.advanceTimersByTimeAsync( BOOT_RETRY[ 0 ] );
		expect( device.calls ).toHaveLength( 1 );
	} );

	it( 'leaves for a site error, which is an answer, only on the normal timings', async () => {
		device.answers.push( { ok: false, status: 503, data: null, headers: headers( null ) } );
		await panel.start();
		expect( screen().hidden ).toBe( false );
		expect( panel.state().backoff ).toBeNull();
	} );

	it( 'goes straight to black for a closed, dark location, never showing the queue', async () => {
		device.answers.push( ok( board( { phase: 'closed' } ) ) );
		await panel.start();
		expect( q( '[data-wc-panel="dark"]' ).hidden ).toBe( false );
		expect( root().classList.contains( 'is-loading' ) ).toBe( true, 'The layout stays hidden under the black.' );
		await vi.advanceTimersByTimeAsync( LOADING_MIN );
		expect( q( '[data-wc-panel="dark"]' ).hidden ).toBe( false );
	} );

	it( 'keeps going where storage is refused', async () => {
		vi.spyOn( Storage.prototype, 'setItem' ).mockImplementation( () => {
			throw new Error( 'quota' );
		} );
		vi.spyOn( Storage.prototype, 'getItem' ).mockImplementation( () => {
			throw new Error( 'denied' );
		} );
		device.answers.push( new Error( 'network' ) );
		await panel.start();
		expect( screen().hidden ).toBe( true );
		device.answers.push( ok( board() ) );
		await vi.advanceTimersByTimeAsync( BOOT_RETRY[ 0 ] );
		expect( q( '[data-waitcast-panel="call"] .t' ).textContent ).toBe( 'A023' );
	} );
} );

describe( 'the panel on the device page', () => {
	afterEach( () => {
		delete window.WaitCast;
		delete window.waitcastPanel;
		vi.useRealTimers();
		vi.resetModules();
	} );

	it( 'starts for a panel and ignores an issuer', async () => {
		vi.useFakeTimers();
		document.body.innerHTML = MARKUP;
		const device = fakeDevice();
		device.answers.push( ok( board( { phase: 'closed', current: null } ) ) );
		let current = { kind: 'issuer' };
		window.WaitCast = { lastHour, device: Object.assign( device, { device: () => current } ), signal: Signals, fit: Fit };
		window.waitcastPanel = CONFIG;

		const { readFileSync } = await import( 'node:fs' );
		const { runInThisContext } = await import( 'node:vm' );
		const file = require.resolve( '../../assets/js/panel.js' );
		// Run under its real name, without module, as the browser loads it.
		runInThisContext( readFileSync( file, 'utf8' ), { filename: file } );
		expect( device.calls ).toHaveLength( 0 );

		// The content player may speak before the panel starts (#238).
		document.dispatchEvent( new CustomEvent( 'waitcast:media', { detail: { downloading: true, progress: 0.5, full: false } } ) );
		let reporter = null;
		device.report = ( fn ) => {
			reporter = fn;
		};

		current = { kind: 'panel' };
		document.dispatchEvent( new CustomEvent( 'waitcast:device', { detail: current } ) );
		await vi.advanceTimersByTimeAsync( 0 );
		expect( device.calls ).toHaveLength( 1 );
		expect( root().hidden ).toBe( false );
		expect( q( '[data-waitcast-status="download"]' ).hidden ).toBe( false );
		expect( reporter() ).toEqual( { failures: 0, site_errors: 0 } );
		document.dispatchEvent( new CustomEvent( 'waitcast:media', { detail: null } ) );
		expect( q( '[data-waitcast-status="download"]' ).hidden ).toBe( true );
		// And whether something plays, which lights a closed panel (#239).
		expect( q( '[data-wc-panel="dark"]' ).hidden ).toBe( false );
		document.dispatchEvent( new CustomEvent( 'waitcast:playing', { detail: true } ) );
		expect( q( '[data-wc-panel="dark"]' ).hidden ).toBe( true );
		// And a new item on the stage, which takes the orbit's step (#276).
		const before = window.localStorage.getItem( 'waitcast-orbit' );
		await vi.advanceTimersByTimeAsync( 15 * 1000 );
		document.dispatchEvent( new CustomEvent( 'waitcast:shown' ) );
		expect( window.localStorage.getItem( 'waitcast-orbit' ) ).not.toBe( before );
	} );
} );

describe( 'panel change signal (#450)', () => {
	let device;
	let panel;
	let read;
	let said;

	function signalHeaders( etag, url, heartbeat ) {
		const values = { ETag: etag, 'X-WaitCast-Signal': url, 'X-WaitCast-Heartbeat': heartbeat };
		return { get: ( name ) => ( undefined === values[ name ] ? null : values[ name ] ) };
	}

	function okSignal( data, etag ) {
		return { ok: true, status: 200, data, headers: signalHeaders( etag || '"v1"', 'https://example.org/wp-content/uploads/waitcast-signal/abc.txt', '30' ) };
	}

	function notModified() {
		return { ok: false, status: 304, data: null, headers: signalHeaders( '"v1"', 'https://example.org/wp-content/uploads/waitcast-signal/abc.txt', '30' ) };
	}

	beforeEach( () => {
		vi.useFakeTimers();
		vi.setSystemTime( new Date( '2026-12-06T13:05:00Z' ) );
		window.localStorage.clear();
		document.body.innerHTML = MARKUP;
		device = fakeDevice();
		said = '100';
		read = vi.fn( () => Promise.resolve( null === said ? { ok: false, text: () => Promise.resolve( '' ) } : { ok: true, text: () => Promise.resolve( said + '\n' ) } ) );
		window.fetch = read;
		panel = createPanel( { window, config: CONFIG, device } );
	} );

	afterEach( () => {
		panel.stop();
		delete window.fetch;
		vi.useRealTimers();
	} );

	it( 'reads the signal between polls and asks the route only when it moves', async () => {
		device.answers.push( okSignal( board() ) );
		await panel.start();
		expect( panel.state().signal ).toBe( 'https://example.org/wp-content/uploads/waitcast-signal/abc.txt' );
		expect( panel.state().heartbeat ).toBe( 30000 );

		// The first read learns the value and asks the route once.
		device.answers.push( notModified() );
		await vi.advanceTimersByTimeAsync( POLL_EVERY );
		expect( read ).toHaveBeenCalledTimes( 1 );
		expect( read.mock.calls[ 0 ][ 0 ] ).toMatch( /abc\.txt\?v=\d+$/ );
		expect( read.mock.calls[ 0 ][ 1 ].cache ).toBe( 'no-store' );
		expect( device.calls ).toHaveLength( 2 );

		// The same value: the route is left alone.
		await vi.advanceTimersByTimeAsync( POLL_EVERY * 3 );
		expect( read ).toHaveBeenCalledTimes( 4 );
		expect( device.calls ).toHaveLength( 2 );

		// It moved: the route is asked and draws the new board.
		said = '200';
		device.answers.push( okSignal( board( { current: { key: '8-120', code: 'A024', counter: 'Guichê 1', service: 'Matrícula', name: null } } ), '"v2"' ) );
		await vi.advanceTimersByTimeAsync( POLL_EVERY );
		expect( device.calls ).toHaveLength( 3 );
		expect( q( '[data-waitcast-panel="call"] .t' ).textContent ).toBe( 'A024' );
	} );

	it( 'asks the route on the heartbeat even when the signal stays', async () => {
		device.answers.push( okSignal( board() ) );
		await panel.start();
		device.answers.push( notModified() );
		await vi.advanceTimersByTimeAsync( POLL_EVERY );
		const before = device.calls.length;
		for ( let i = 0; i < 20; i++ ) {
			device.answers.push( notModified() );
		}
		await vi.advanceTimersByTimeAsync( 30000 );
		expect( device.calls.length - before ).toBe( 1, 'One poll of the route in a heartbeat while nothing moved.' );
	} );

	it( 'falls back to the route when the signal cannot be read', async () => {
		device.answers.push( okSignal( board() ) );
		await panel.start();
		said = null;
		for ( let i = 0; i < 5; i++ ) {
			device.answers.push( notModified() );
		}
		await vi.advanceTimersByTimeAsync( POLL_EVERY * 3 );
		expect( read ).toHaveBeenCalledTimes( 3 );
		expect( device.calls ).toHaveLength( 4 );
	} );

	it( 'takes anything but a number as unreadable', async () => {
		device.answers.push( okSignal( board() ) );
		await panel.start();
		said = '<html>not found</html>';
		device.answers.push( notModified() );
		device.answers.push( notModified() );
		await vi.advanceTimersByTimeAsync( POLL_EVERY * 2 );
		expect( device.calls ).toHaveLength( 3 );
	} );

	it( 'falls back to the route when a read never answers', async () => {
		device.answers.push( okSignal( board() ) );
		await panel.start();
		read.mockImplementation( ( url, opts ) => new Promise( ( resolve, reject ) => {
			opts.signal.addEventListener( 'abort', () => reject( new Error( 'aborted' ) ) );
		} ) );
		device.answers.push( notModified() );
		await vi.advanceTimersByTimeAsync( POLL_EVERY + SIGNAL_TIMEOUT );
		expect( device.calls ).toHaveLength( 2 );
	} );

	it( 'polls the route every time without a signal', async () => {
		device.answers.push( ok( board() ) );
		await panel.start();
		device.answers.push( { ok: false, status: 304, data: null, headers: headers( null ) } );
		device.answers.push( { ok: false, status: 304, data: null, headers: headers( null ) } );
		await vi.advanceTimersByTimeAsync( POLL_EVERY * 2 );
		expect( read ).not.toHaveBeenCalled();
		expect( device.calls ).toHaveLength( 3 );
		expect( panel.state().signal ).toBe( null );
	} );

	it( 'polls the route while it fails, the signal aside', async () => {
		device.answers.push( okSignal( board() ) );
		await panel.start();
		device.answers.push( { ok: false, status: 503, data: null, headers: headers( null ) } );
		said = null;
		await vi.advanceTimersByTimeAsync( POLL_EVERY );
		read.mockClear();
		said = '100';
		device.answers.push( notModified() );
		await vi.advanceTimersByTimeAsync( POLL_EVERY );
		expect( read ).not.toHaveBeenCalled();
		expect( device.calls ).toHaveLength( 3 );
	} );
} );

describe( 'the panel, what its first lines decide (#802)', () => {
	let device;
	let panel;

	beforeEach( () => {
		vi.useFakeTimers();
		vi.setSystemTime( new Date( '2026-12-06T13:05:00Z' ) );
		window.localStorage.clear();
		document.body.innerHTML = MARKUP;
		device = fakeDevice();
		panel = createPanel( { window, config: CONFIG, device } );
	} );

	afterEach( () => {
		panel.stop();
		vi.useRealTimers();
		vi.restoreAllMocks();
	} );

	it( 'keeps the names its stored values live under', () => {
		// The browser keeps these from one version to the next: a new name
		// would forget the last board and the last sound test on upgrade.
		expect( BOARD_KEY ).toBe( 'waitcast-board' );
		expect( SOUND_TEST_KEY ).toBe( 'waitcast-sound-test' );
		expect( ORBIT_KEY ).toBe( 'waitcast-orbit' );
	} );

	it( 'fills a token with no value as nothing', () => {
		expect( fillText( '[{{a}}|{{b}}]', { a: undefined, b: null } ) ).toBe( '[|]' );
	} );

	it( 'starts at rest, before any board', () => {
		expect( panel.state() ).toMatchObject( {
			running: false,
			loading: false,
			dark: false,
			resting: false,
			playing: false,
			message: '',
			emergency: '',
			diagnostic: '',
			media: { downloading: false, progress: 0, full: false },
		} );
	} );

	it( 'fits its texts in the root, and starts without one', () => {
		const watch = vi.spyOn( Fit, 'watch' );
		const fitted = createPanel( { window, config: CONFIG, device } );
		expect( watch ).toHaveBeenCalledWith( root(), expect.stringContaining( '.wc-panel-ticket' ), window );
		fitted.stop();

		watch.mockClear();
		document.body.innerHTML = '';
		expect( () => createPanel( { window, config: CONFIG, device } ) ).not.toThrow();
		expect( watch ).not.toHaveBeenCalled();
	} );

	it( 'takes counters without a `seen` as none', () => {
		const counted = createPanel( { window, config: CONFIG, device, plays: {} } );
		expect( () => counted.draw( board( { message: { id: '0123456789abcdef', title: 'Note', body: '', seconds: 600 } } ) ) ).not.toThrow();
		counted.stop();
	} );

	it( 'draws nothing without a layout to draw in', () => {
		document.querySelectorAll( 'template' ).forEach( ( template ) => template.remove() );
		panel.draw( board() );
		expect( root().className ).toBe( '' );
		expect( root().children ).toHaveLength( 0 );
		expect( panel.state().layout ).toBeNull();
	} );

	it( 'sets every colour of the panel', () => {
		panel.draw( board() );
		expect( root().style.getPropertyValue( '--wc-p-accent-ink' ) ).toBe( '#000000' );
		expect( root().style.getPropertyValue( '--wc-p-bg' ) ).toBe( '#0f1720' );
	} );

	it( 'paints a call only with both its colours', () => {
		const call = () => q( '[data-waitcast-panel="call"]' );
		panel.draw( board( { current: { ...board().current, color: '#1d4ed8', ink: 'nope' } } ) );
		expect( call().style.getPropertyValue( '--wc-p-accent' ) ).toBe( '' );
		expect( call().style.getPropertyValue( '--wc-p-accent-ink' ) ).toBe( '' );
		expect( call().classList.contains( 'has-color' ) ).toBe( false );
	} );

	it( 'starts the orbit over from a stored count below zero', async () => {
		window.localStorage.setItem( ORBIT_KEY, '-3' );
		const fresh = createPanel( { window, config: CONFIG, device } );
		expect( fresh.state().orbit ).toBe( 0 );
		fresh.stop();
	} );

	it( 'names the site in the logo\'s place, and nothing when it has no name', () => {
		panel.draw( board() );
		expect( q( '[data-waitcast-panel="logo"]' ).textContent ).toBe( 'Escola' );
		panel.stop();

		document.body.innerHTML = MARKUP;
		const nameless = createPanel( { window, config: { ...CONFIG, site: '' }, device } );
		nameless.draw( board() );
		expect( q( '[data-waitcast-panel="logo"]' ).textContent ).toBe( '' );
		nameless.stop();

		document.body.innerHTML = MARKUP;
		const pictured = createPanel( { window, config: { ...CONFIG, site: '', logo: 'https://example.org/logo.png' }, device } );
		pictured.draw( board() );
		expect( q( '[data-waitcast-panel="logo"] img' ).getAttribute( 'alt' ) ).toBe( '' );
		expect( q( '[data-waitcast-panel="logo"]' ).childNodes ).toHaveLength( 1 );
		pictured.stop();
	} );

	it( 'draws a layout without a logo, and darkens a screen without a dark clock', async () => {
		document.body.innerHTML = '<section data-wc-panel="root" hidden></section><section data-wc-panel="dark" hidden></section>' +
			'<template data-waitcast-layout="d"><div class="bare">' + STAGE + QUEUE + '</div></template>';
		const bare = createPanel( { window, config: CONFIG, device } );
		device.answers.push( ok( board( { current: null, phase: 'closed', waiting: { total: 0, general: 0, priority: 0 } } ) ) );
		await bare.start();
		expect( q( '.bare' ) ).not.toBeNull();
		await vi.advanceTimersByTimeAsync( LOADING_GIVE_UP );
		expect( bare.state().dark ).toBe( true );
		expect( q( '[data-wc-panel="dark"]' ).hidden ).toBe( false );
		bare.stop();
	} );

	it( 'darkens the panel without a dark screen to show', async () => {
		document.querySelector( '[data-wc-panel="dark"]' ).remove();
		device.answers.push( ok( board( { current: null, phase: 'closed', waiting: { total: 0, general: 0, priority: 0 } } ) ) );
		await panel.start();
		await vi.advanceTimersByTimeAsync( LOADING_GIVE_UP );
		expect( panel.state().dark ).toBe( true );
		expect( root().classList.contains( 'is-dark' ) ).toBe( true );
	} );

	it( 'lists the next tickets alone, each with its own mark', () => {
		panel.draw( board( { next: [ { code: 'A024', service: 'Matrícula', priority: true } ], more: 0 } ) );
		const list = q( '[data-waitcast-list]' );
		expect( list.childNodes ).toHaveLength( 1 );
		const mark = list.querySelector( '.pm' );
		expect( mark.getAttribute( 'aria-label' ) ).toBe( 'Priority', 'No level: the template\'s name.' );
		expect( mark.querySelector( '.px' ).hidden ).toBe( true, 'No level mark: the icon.' );
		expect( mark.querySelector( '.pi' ).hidden ).toBe( false );
		expect( q( '[data-waitcast-panel="more"]' ).hidden ).toBe( true, 'Nobody more.' );
		expect( q( '[data-waitcast-panel="next"]' ).hidden ).toBe( false, 'A next ticket shows the region.' );
	} );

	it( 'hands the stage again on any change of what it names', () => {
		const heard = vi.fn();
		const hear = ( event ) => heard( event.detail );
		document.addEventListener( 'waitcast:stage', hear );
		const last = () => heard.mock.calls[ heard.mock.calls.length - 1 ][ 0 ];
		const playlist = () => q( '[data-waitcast-panel="playlist"]' );
		try {
			panel.draw( board() );
			expect( heard ).toHaveBeenCalledTimes( 1 );
			expect( last().track ).toEqual( { title: true, artist: true, album: false, lead: false } );
			expect( last().dots ).toEqual( { media: true, posts: true } );

			panel.draw( board( { config: options( { dots_media: false } ) } ) );
			expect( heard ).toHaveBeenCalledTimes( 2 );
			expect( last().dots ).toEqual( { media: false, posts: true } );

			panel.draw( board() );
			expect( heard ).toHaveBeenCalledTimes( 3 );

			panel.draw( board( { config: options( { track_title: false } ) } ) );
			expect( heard ).toHaveBeenCalledTimes( 4 );
			expect( last().track.title ).toBe( false );
			expect( last().playlist ).toBe( playlist(), 'The artist alone keeps the playlist.' );

			panel.draw( board() );
			panel.draw( board( { config: options( { track_artist: false } ) } ) );
			expect( heard ).toHaveBeenCalledTimes( 6 );
			expect( last().track ).toMatchObject( { title: true, artist: false } );
			expect( last().playlist ).toBe( playlist(), 'The title alone keeps the playlist.' );

			panel.draw( board( { config: options( { track_artist: false, track_album: true } ) } ) );
			expect( heard ).toHaveBeenCalledTimes( 7 );
			expect( last().track.album ).toBe( true );
		} finally {
			document.removeEventListener( 'waitcast:stage', hear );
		}
	} );

	it( 'shows an alert uncoloured, with the last call under it as the last', () => {
		const A = { key: '1-10', code: 'A001', counter: 'Guichê 1', kind: 'General', service: 'Matrícula', name: null, color: '#1d4ed8', ink: '#ffffff' };
		const call = () => q( '[data-waitcast-panel="call"]' );
		const previous = () => q( '[data-waitcast-panel="previous"]' );
		panel.draw( board( { current: A, calls: [ A ], wake: null } ) );
		vi.advanceTimersByTime( AFTER_SOUND );
		expect( call().style.getPropertyValue( '--wc-p-accent' ) ).toBe( '#1d4ed8' );

		panel.draw( board( { current: A, calls: [ A ], wake: { id: 'w1', text: 'New ticket.' } } ) );
		expect( panel.state().showing ).toBe( 'wake:w1' );
		expect( call().style.getPropertyValue( '--wc-p-accent' ) ).toBe( '' );
		expect( previous().hidden ).toBe( false );
		expect( previous().querySelector( '[data-waitcast-if="last"]' ).hidden ).toBe( false );
		expect( previous().querySelector( '[data-waitcast-unless="last"]' ).hidden ).toBe( true );
	} );

	it( 'shows an alert with nobody called and no last call', () => {
		const previous = () => q( '[data-waitcast-panel="previous"]' );
		panel.draw( board( { current: null, calls: [], wake: null } ) );
		panel.draw( board( { current: null, calls: [], wake: { id: 'w1', text: 'New ticket.' } } ) );
		expect( panel.state().showing ).toBe( 'wake:w1' );
		expect( previous().hidden ).toBe( true );
	} );
} );

describe( 'the panel\'s call queue, rest, messages and notices (#802)', () => {
	const lit = highlightFor( options() );
	const X = { key: '1-1', code: 'X001', counter: 'Guichê 1', kind: 'General', service: 'Matrícula', name: null };
	const A = { key: '2-2', code: 'A002', counter: 'Guichê 2', kind: 'General', service: 'Matrícula', name: null };
	const B = { key: '3-3', code: 'B003', counter: 'Guichê 3', kind: 'General', service: 'Matrícula', name: null };
	const P = { key: '9-9', code: 'P009', counter: 'Guichê 9', service: 'Matrícula', name: null };
	const quiet = { total: 0, general: 0, priority: 0 };
	let device;
	let panel;
	let called;
	let notices;
	const call = () => q( '[data-waitcast-panel="call"]' );
	const previous = () => q( '[data-waitcast-panel="previous"]' );
	const hearCall = ( event ) => called.push( event.detail.code );
	const hearNotice = ( event ) => notices.push( event.detail );

	beforeEach( () => {
		vi.useFakeTimers();
		vi.setSystemTime( new Date( '2026-12-06T13:05:00Z' ) );
		window.localStorage.clear();
		document.body.innerHTML = MARKUP;
		device = fakeDevice();
		panel = createPanel( { window, config: CONFIG, device } );
		called = [];
		notices = [];
		document.addEventListener( 'waitcast:call', hearCall );
		document.addEventListener( 'waitcast:emergency', hearNotice );
	} );

	afterEach( () => {
		panel.stop();
		document.removeEventListener( 'waitcast:call', hearCall );
		document.removeEventListener( 'waitcast:emergency', hearNotice );
		vi.useRealTimers();
	} );

	it( 'reads the board\'s previous ticket under a call it shows on time', () => {
		panel.draw( board( { current: X, previous: null } ) );
		panel.draw( board( { current: A, previous: P } ) );
		expect( panel.state().showing ).toBe( A.key );
		expect( previous().querySelector( '.t' ).textContent ).toBe( 'P009' );
	} );

	it( 'reads the ticket shown before under a call the board has passed', () => {
		panel.draw( board( { current: X, previous: null } ) );
		panel.draw( board( { current: B, previous: P, calls: [ A, B ] } ) );
		expect( panel.state().showing ).toBe( A.key );
		expect( previous().querySelector( '.t' ).textContent ).toBe( 'X001' );
	} );

	it( 'rests the call, keeps it resting through the voice, and lights it again after an alert', () => {
		panel.draw( board( { current: A, calls: [ A ] } ) );
		vi.advanceTimersByTime( lit );
		expect( panel.state().resting ).toBe( true );
		expect( call().querySelector( '.wr' ).hidden ).toBe( false, 'Wait for your call.' );
		expect( previous().querySelector( '[data-waitcast-if="last"]' ).hidden ).toBe( false, 'The call reads as the last one.' );
		expect( previous().querySelector( '.t' ).textContent ).toBe( 'A002' );

		panel.speaking( true );
		panel.speaking( false );
		expect( panel.state().resting ).toBe( true, 'The voice ending does not light a resting call.' );

		panel.draw( board( { current: A, calls: [ A ], wake: { id: 'w1', text: 'New ticket.' } } ) );
		expect( panel.state().showing ).toBe( 'wake:w1' );
		vi.advanceTimersByTime( AFTER_SOUND );
		expect( panel.state().showing ).toBeNull();
		expect( panel.state().resting ).toBe( false );
		expect( call().classList.contains( 'is-resting' ) ).toBe( false, 'The call is lit again, and drawn so.' );
		expect( call().querySelector( '.t' ).hidden ).toBe( false );
	} );

	it( 'rests a call a highlight after it was shown, not after its sound', () => {
		panel.draw( board( { current: X, calls: [ X ] } ) );
		panel.draw( board( { current: A, calls: [ X, A ] } ) );
		vi.advanceTimersByTime( lit - 1 );
		expect( panel.state().resting ).toBe( false );
		vi.advanceTimersByTime( 1 );
		expect( panel.state().resting ).toBe( true );
	} );

	it( 'lights a new call for a whole highlight of its own', () => {
		panel.draw( board( { current: X, calls: [ X ] } ) );
		vi.advanceTimersByTime( lit / 2 );
		panel.draw( board( { current: A, calls: [ X, A ] } ) );
		vi.advanceTimersByTime( lit / 2 + 1000 );
		expect( panel.state().resting ).toBe( false, 'The last call\'s timer went with it.' );
		vi.advanceTimersByTime( lit / 2 );
		expect( panel.state().resting ).toBe( true );
	} );

	it( 'never rests with nobody called', () => {
		panel.draw( board( { current: null, calls: [] } ) );
		vi.advanceTimersByTime( lit );
		expect( panel.state().resting ).toBe( false );
		panel.speaking( true );
		panel.speaking( false );
		vi.advanceTimersByTime( lit );
		expect( panel.state().resting ).toBe( false );

		panel.draw( board( { current: null, calls: [], wake: { id: 'w1', text: 'New ticket.' } } ) );
		expect( panel.state().showing ).toBe( 'wake:w1' );
		panel.speaking( true );
		panel.speaking( false );
		vi.advanceTimersByTime( AFTER_SOUND + lit );
		expect( panel.state().showing ).toBeNull();
		expect( panel.state().resting ).toBe( false );
	} );

	it( 'reads the panel\'s own idle texts, and the template\'s without them', () => {
		const idle = { current: null, previous: null, next: [], more: 0, waiting: quiet };
		panel.draw( board( { ...idle, config: options( { idle_title: 'Welcome', idle_text: 'Take one here' } ) } ) );
		expect( call().querySelector( '.wi' ).textContent ).toBe( 'Welcome' );
		expect( call().querySelector( '.xi' ).textContent ).toBe( 'Take one here' );
		expect( call().querySelector( '.xd' ).hidden ).toBe( true );

		panel.draw( board( idle ) );
		expect( call().querySelector( '.wd' ).hidden ).toBe( false );
		expect( call().querySelector( '.wi' ).hidden ).toBe( true );
		expect( call().querySelector( '.xd' ).hidden ).toBe( false );
		expect( call().querySelector( '.xi' ).hidden ).toBe( true );
	} );

	it( 'announces only the recent calls that are calls', () => {
		panel.draw( board( { current: X, calls: [ X ] } ) );
		expect( () => panel.draw( board( { current: A, calls: [ null, { code: 'Z009' }, X, A ] } ) ) ).not.toThrow();
		vi.advanceTimersByTime( AFTER_SOUND * 3 );
		expect( called ).toEqual( [ 'A002' ] );
	} );

	it( 'announces tickets whose numbers start alike', () => {
		const seven = { ...A, key: '7-1', code: 'A007' };
		const seventy = { ...A, key: '70-1', code: 'A070' };
		panel.draw( board( { current: X, calls: [ X ] } ) );
		panel.draw( board( { current: seventy, calls: [ X, seven, seventy ] } ) );
		vi.advanceTimersByTime( AFTER_SOUND * 3 );
		expect( called ).toEqual( [ 'A007', 'A070' ] );
	} );

	it( 'announces tickets whose numbers start alike, the longer first', () => {
		const seven = { ...A, key: '7-1', code: 'A007' };
		const seventy = { ...A, key: '70-1', code: 'A070' };
		panel.draw( board( { current: X, calls: [ X ] } ) );
		panel.draw( board( { current: seven, calls: [ X, seventy, seven ] } ) );
		vi.advanceTimersByTime( AFTER_SOUND * 3 );
		expect( called ).toEqual( [ 'A070', 'A007' ] );
	} );

	it( 'takes no alert without an id, and an alert without a text as silent', () => {
		panel.draw( board( { current: X, calls: [ X ] } ) );
		panel.draw( board( { current: X, calls: [ X ], wake: { text: 'New ticket.' } } ) );
		expect( panel.state().showing ).toBeNull();
		panel.draw( board( { current: X, calls: [ X ], wake: { id: 'w1' } } ) );
		expect( panel.state().showing ).toBe( 'wake:w1' );
		expect( q( '.wt' ).textContent ).toBe( '' );
	} );

	it( 'keeps an alert behind a message through other boards, and shows it as the message ends', () => {
		const note = { id: '0123456789abcdef', title: 'Note', body: '', seconds: WAKE_STALE / 1000 };
		panel.draw( board( { current: X, calls: [ X ] } ) );
		panel.draw( board( { current: X, calls: [ X ], message: note, wake: { id: 'w1', text: 'New ticket.' } } ) );
		expect( panel.state().showing ).toBeNull();
		vi.advanceTimersByTime( 1000 );
		panel.draw( board( { current: X, calls: [ X ], message: note, wake: { id: 'w1', text: 'New ticket.' } } ) );
		vi.advanceTimersByTime( WAKE_STALE - 1000 );
		expect( panel.state().message ).toBe( '' );
		expect( panel.state().showing ).toBe( 'wake:w1', 'Exactly WAKE_STALE old: not stale yet.' );
	} );

	it( 'shows a call at once over a message', () => {
		const note = { id: '0123456789abcdef', title: 'Note', body: '', seconds: 60 };
		panel.draw( board( { current: X, calls: [ X ], message: note } ) );
		panel.draw( board( { current: A, calls: [ X, A ], message: note } ) );
		expect( panel.state().showing ).toBe( A.key );
	} );

	it( 'draws the board again when a call leaves and only a held alert waits', () => {
		const note = { id: '0123456789abcdef', title: 'Note', body: '', seconds: 60 };
		panel.draw( board( { current: X, calls: [ X ] } ) );
		panel.draw( board( { current: A, calls: [ X, A ] } ) );
		panel.draw( board( { current: null, calls: [ X, A ], message: note, wake: { id: 'w1', text: 'New ticket.' } } ) );
		expect( call().querySelector( '.t' ).textContent ).toBe( 'A002' );
		vi.advanceTimersByTime( AFTER_SOUND );
		expect( panel.state().showing ).toBeNull();
		expect( call().classList.contains( 'is-idle' ) ).toBe( true );
		expect( call().querySelector( '.t' ).hidden ).toBe( true );
	} );

	it( 'keeps the last call shown under the calls after an alert', () => {
		panel.draw( board( { current: X, calls: [ X ] } ) );
		panel.draw( board( { current: X, calls: [ X ], wake: { id: 'w1', text: 'New ticket.' } } ) );
		vi.advanceTimersByTime( AFTER_SOUND );
		panel.draw( board( { current: B, previous: P, calls: [ A, B ] } ) );
		expect( panel.state().showing ).toBe( A.key );
		expect( previous().querySelector( '.t' ).textContent ).toBe( 'X001' );
	} );

	it( 'shows an alert on a layout without a call', () => {
		panel.draw( board( { config: options( { layout: 'd' } ), current: X, calls: [ X ] } ) );
		expect( () => panel.draw( board( { config: options( { layout: 'd' } ), current: X, calls: [ X ], wake: { id: 'w1', text: 'New ticket.' } } ) ) ).not.toThrow();
		expect( panel.state().showing ).toBe( 'wake:w1' );
	} );

	it( 'keeps the orbit still while an alert is on the screen', async () => {
		device.answers.push( ok( board( { current: null, calls: [] } ) ) );
		await panel.start();
		await vi.advanceTimersByTimeAsync( ORBIT_EVERY );
		expect( panel.state().orbit ).toBe( 1 );
		await vi.advanceTimersByTimeAsync( ORBIT_MIN + 1000 );
		panel.draw( board( { current: null, calls: [], wake: { id: 'w1', text: 'New ticket.' } } ) );
		expect( root().classList.contains( 'is-calling' ) ).toBe( true );
		panel.changed();
		expect( panel.state().orbit ).toBe( 1 );
	} );

	it( 'holds a new call\'s bar for its own CALL_HOLD', () => {
		panel.draw( board( { current: X, calls: [ X ] } ) );
		panel.draw( board( { current: A, calls: [ X, A ] } ) );
		vi.advanceTimersByTime( CALL_HOLD / 2 );
		panel.draw( board( { current: B, calls: [ X, A, B ] } ) );
		vi.advanceTimersByTime( CALL_HOLD / 2 + 1 );
		expect( root().classList.contains( 'is-calling' ) ).toBe( true );
		vi.advanceTimersByTime( CALL_HOLD / 2 );
		expect( root().classList.contains( 'is-calling' ) ).toBe( false );
	} );

	it( 'gives a message its own time, and lets a call queued behind a call wait for it', () => {
		const one = { id: '0123456789abcdef', title: 'One', body: '', seconds: 10 };
		const two = { id: 'fedcba9876543210', title: 'Two', body: '', seconds: 30 };
		panel.draw( board( { current: X, calls: [ X ], message: one } ) );
		vi.advanceTimersByTime( 5000 );
		panel.draw( board( { current: X, calls: [ X ], message: two } ) );
		vi.advanceTimersByTime( 6000 );
		expect( panel.state().message ).toBe( two.id );

		panel.draw( board( { current: B, calls: [ X, A, B ], message: two } ) );
		panel.speaking( true );
		expect( panel.state().showing ).toBe( A.key );
		vi.advanceTimersByTime( 30 * 1000 - 6000 );
		expect( panel.state().message ).toBe( '' );
		expect( panel.state().showing ).toBe( A.key, 'The end of a message does not cut a call short.' );
	} );

	it( 'darkens a closed screen as its message, and its emergency, end', async () => {
		const closed = { current: null, calls: [], phase: 'closed', waiting: quiet };
		device.answers.push( ok( board( closed ) ) );
		await panel.start();
		await vi.advanceTimersByTimeAsync( LOADING_GIVE_UP );
		expect( panel.state().dark ).toBe( true );
		// The clock ticks every 15 s from the start, and shades the screen
		// too: both ends fall between its ticks.
		panel.draw( board( { ...closed, message: { id: '0123456789abcdef', title: 'Note', body: '', seconds: 5 } } ) );
		expect( panel.state().dark ).toBe( false );
		vi.advanceTimersByTime( 5000 );
		expect( panel.state().dark ).toBe( true );

		panel.draw( board( { ...closed, emergency: { id: 'fedcba9876543210', title: 'Drill', body: '', seconds: 3, level: 'red', label: 'Red' } } ) );
		expect( panel.state().dark ).toBe( false );
		vi.advanceTimersByTime( 3000 );
		expect( panel.state().dark ).toBe( true );
	} );

	it( 'lights a closed screen as a queued call takes the place', async () => {
		const closed = { phase: 'closed', waiting: quiet };
		device.answers.push( ok( board( { ...closed, current: X, calls: [ X ] } ) ) );
		await panel.start();
		await vi.advanceTimersByTimeAsync( LOADING_GIVE_UP );
		panel.draw( board( { ...closed, current: B, calls: [ X, A, B ] } ) );
		panel.speaking( true );
		vi.advanceTimersByTime( CALL_HOLD );
		expect( panel.state().dark ).toBe( true, 'The bar is over: the call is still on, the screen dark.' );
		panel.speaking( false );
		vi.advanceTimersByTime( AFTER_SOUND );
		expect( panel.state().showing ).toBe( B.key );
		expect( panel.state().dark ).toBe( false );
	} );

	it( 'counts a message without a title under no title', () => {
		const counting = require( '../../assets/js/panel-plays.js' );
		const plays = counting.create( { storage: null, now: () => Date.now(), day: counting.dayIn( 'America/Sao_Paulo' ) } );
		const counted = createPanel( { window, config: CONFIG, device, plays } );
		counted.draw( board( { message: { id: '0123456789abcdef', body: '', seconds: 600 } } ) );
		expect( plays.report().plays[ 0 ].title ).toBe( '' );
		counted.stop();
	} );

	it( 'names no sound test kind it was not given', () => {
		const heard = [];
		const hear = ( event ) => heard.push( event.detail );
		document.addEventListener( 'waitcast:sound-test', hear );
		panel.draw( board( { sound_test: { id: 's1' } } ) );
		document.removeEventListener( 'waitcast:sound-test', hear );
		expect( heard ).toEqual( [ { id: 's1', what: '', chime: 0, content: 0 } ] );
	} );

	it( 'shows an emergency with time left once, and ends it at its own time', () => {
		const alarm = { id: 'fedcba9876543210', title: 'Drill', body: '', seconds: 10, level: 'red', label: 'Red' };
		const screen = () => q( '[data-wc-panel="emergency"]' );
		screen().classList.add( 'wc-own' );
		panel.draw( board() );
		expect( notices ).toEqual( [], 'Nothing to take off.' );
		panel.draw( board( { emergency: { ...alarm, seconds: 0 } } ) );
		expect( screen().hidden ).toBe( true, 'No time left: not shown.' );

		panel.draw( board( { emergency: alarm } ) );
		panel.draw( board( { emergency: alarm } ) );
		expect( notices ).toHaveLength( 1 );
		expect( screen().classList.contains( 'is-level-red' ) ).toBe( true );
		expect( screen().classList.contains( 'wc-own' ) ).toBe( true );

		vi.advanceTimersByTime( 5000 );
		panel.draw( board( { emergency: { ...alarm, id: '0123456789abcdef', seconds: 30, label: '' } } ) );
		expect( q( '[data-wc-emergency="label"]' ).textContent ).toBe( '' );
		vi.advanceTimersByTime( 6000 );
		expect( panel.state().emergency ).toBe( '0123456789abcdef' );
		expect( screen().classList.contains( 'wc-own' ) ).toBe( true, 'Only the level\'s class goes.' );

		panel.draw( board( { emergency: null } ) );
		expect( q( '[data-wc-emergency="label"]' ).textContent ).toBe( '' );
		expect( screen().hidden ).toBe( true );
	} );

	it( 'shows an emergency on a page without its screen, or without a label', () => {
		const alarm = { id: 'fedcba9876543210', title: 'Drill', body: '', seconds: 10, level: 'red', label: 'Red' };
		q( '[data-wc-emergency="label"]' ).remove();
		panel.draw( board( { emergency: alarm } ) );
		expect( q( '[data-wc-emergency="title"]' ).textContent ).toBe( 'Drill' );
		panel.stop();

		q( '[data-wc-panel="emergency"]' ).remove();
		const bare = createPanel( { window, config: CONFIG, device } );
		expect( () => bare.draw( board( { emergency: alarm } ) ) ).not.toThrow();
		expect( root().classList.contains( 'has-emergency' ) ).toBe( true );
		bare.stop();
	} );
} );

describe( 'the panel\'s answers, loading screen and notice screen (#802)', () => {
	const LOADING = '<section data-wc-panel="loading" hidden data-wc-loading-text="Loading" data-wc-connecting-text="Connecting">' +
		'<span data-wc-loading="mark"></span><img data-wc-loading="logo" alt="" hidden><p data-wc-loading="text"></p></section>';
	const SIGNAL = 'https://example.org/wp-content/uploads/waitcast-signal/abc.txt';
	const screen = () => q( '[data-wc-panel="loading"]' );
	const text = () => q( '[data-wc-loading="text"]' ).textContent;
	let device;
	let panel;

	function signalled( answer ) {
		const values = { ETag: '"v1"', 'X-WaitCast-Signal': SIGNAL, 'X-WaitCast-Heartbeat': '30' };
		return Object.assign( answer, { headers: { get: ( name ) => ( undefined === values[ name ] ? null : values[ name ] ) } } );
	}

	function make( config ) {
		device = fakeDevice();
		panel = createPanel( { window, config: Object.assign( {}, CONFIG, config || {} ), device } );
	}

	/**
	 * Let the answers' promises settle, and no timer run.
	 */
	async function settle() {
		for ( let i = 0; i < 10; i++ ) {
			await Promise.resolve();
		}
	}

	beforeEach( () => {
		vi.useFakeTimers();
		vi.setSystemTime( new Date( '2026-12-06T13:05:00Z' ) );
		window.localStorage.clear();
		document.body.innerHTML = MARKUP + LOADING;
		make();
	} );

	afterEach( () => {
		panel.stop();
		vi.useRealTimers();
		vi.restoreAllMocks();
	} );

	it( 'stops being a panel on a 403', async () => {
		device.answers.push( { ok: false, status: 403, data: null, headers: headers( null ) } );
		await panel.start();
		expect( panel.state().running ).toBe( false );
		await vi.advanceTimersByTimeAsync( POLL_EVERY * 3 );
		expect( device.calls ).toHaveLength( 1 );
	} );

	it( 'reads the signal from an answer or a 304, never from an error', async () => {
		device.answers.push( signalled( { ok: false, status: 500, data: null } ) );
		await panel.start();
		expect( panel.state().signal ).toBeNull();
		panel.stop();

		make();
		device.answers.push( signalled( { ok: false, status: 304, data: null } ) );
		await panel.start();
		expect( panel.state().signal ).toBe( SIGNAL );
	} );

	it( 'leaves the loading screen on a first 304, and never comes back to it', async () => {
		device.request = () => Promise.resolve( { ok: false, status: 304, data: null, headers: headers( '"v1"' ) } );
		await panel.start();
		expect( panel.state().loading ).toBe( false );
		expect( screen().hidden ).toBe( true );
		await vi.advanceTimersByTimeAsync( CONNECTING_AT );
		expect( text() ).toBe( 'Loading', 'Connecting was called off with the screen.' );
		const said = [];
		const hear = ( event ) => said.push( event.detail );
		document.addEventListener( 'waitcast:offline', hear );
		await vi.advanceTimersByTimeAsync( LOADING_GIVE_UP );
		document.removeEventListener( 'waitcast:offline', hear );
		expect( said ).toEqual( [], 'Nor does the give-up come.' );
	} );

	it( 'asks an outdated app to update on the stage after a 304', async () => {
		device.outdated = () => true;
		device.update = vi.fn( () => true );
		device.answers.push( ok( board( { current: null, waiting: { total: 0, general: 0, priority: 0 } } ) ) );
		device.answers.push( { ok: false, status: 304, data: null, headers: headers( '"v1"' ) } );
		await panel.start();
		expect( device.update ).toHaveBeenLastCalledWith( { sound: true, waiting: [ 'stage' ] } );
		device.update.mockClear();
		await vi.advanceTimersByTimeAsync( POLL_EVERY );
		expect( device.update ).toHaveBeenLastCalledWith( { sound: true, waiting: [ 'stage' ] } );
	} );

	it( 'asks an outdated app to wait while a call is lit, not while it rests', async () => {
		device.outdated = () => true;
		device.update = vi.fn( () => true );
		device.answers.push( ok( board( { waiting: { total: 0, general: 0, priority: 0 } } ) ) );
		await panel.start();
		expect( device.update ).toHaveBeenLastCalledWith( { sound: true, waiting: [ 'calling' ] } );
		vi.advanceTimersByTime( highlightFor( options() ) );
		panel.changed();
		expect( device.update ).toHaveBeenLastCalledWith( { sound: true, waiting: [] } );
	} );

	it( 'counts an error answer with a body as the site\'s, and draws nothing of it', async () => {
		device.answers.push( { ok: false, status: 500, data: board(), headers: headers( '"v1"' ) } );
		await panel.start();
		expect( panel.state().board ).toBeNull();
		expect( panel.state().refused ).toBe( 1 );
	} );

	it( 'keeps no ETag from an answer without one', async () => {
		device.answers.push( { ok: true, status: 200, data: board(), headers: headers( null ) } );
		await panel.start();
		expect( panel.state().etag ).toBe( '' );
		await vi.advanceTimersByTimeAsync( POLL_EVERY );
		expect( device.calls[ 1 ].opts.headers ).toEqual( {} );
	} );

	it( 'says it is offline once, however many polls fail', async () => {
		const said = [];
		const hear = ( event ) => said.push( event.detail );
		document.addEventListener( 'waitcast:offline', hear );
		device.answers.push( ok( board() ) );
		await panel.start();
		await vi.advanceTimersByTimeAsync( POLL_EVERY * ( OFFLINE_AFTER + 3 ) + POLL_OFFLINE * 3 );
		document.removeEventListener( 'waitcast:offline', hear );
		expect( said ).toEqual( [ true ] );
	} );

	it( 'says it is offline when it starts without a network', async () => {
		vi.spyOn( window.navigator, 'onLine', 'get' ).mockReturnValue( false );
		await panel.start();
		expect( root().classList.contains( 'is-offline' ) ).toBe( true );
	} );

	it( 'keeps the loading screen LOADING_MIN from its start, and no longer', async () => {
		let answer;
		device.request = () => new Promise( ( resolve ) => {
			answer = resolve;
		} );
		panel.start();
		vi.advanceTimersByTime( 1000 );
		answer( ok( board() ) );
		await settle();
		expect( panel.state().loading ).toBe( true );
		vi.advanceTimersByTime( LOADING_MIN - 1000 - 1 );
		expect( panel.state().loading ).toBe( true );
		vi.advanceTimersByTime( 1 );
		expect( panel.state().loading ).toBe( false );
	} );

	it( 'leaves the loading screen at once for a board that took LOADING_MIN', async () => {
		let answer;
		device.request = () => new Promise( ( resolve ) => {
			answer = resolve;
		} );
		panel.start();
		vi.advanceTimersByTime( LOADING_MIN );
		answer( ok( board() ) );
		await settle();
		expect( panel.state().loading ).toBe( false );
	} );

	it( 'reads the day of the stored board on the site\'s clock', async () => {
		vi.setSystemTime( new Date( '2026-12-07T01:00:00Z' ) );
		window.localStorage.setItem( BOARD_KEY, JSON.stringify( board() ) );
		device.answers.push( new Error( 'network' ) );
		await panel.start();
		expect( q( '[data-waitcast-panel="call"] .t' ).textContent ).toBe( 'A023', 'Still the 6th in São Paulo.' );
	} );

	it( 'reads the day on the device\'s clock where the site\'s zone is unknown', async () => {
		make( { timezone: 'Mars/Olympus_Mons' } );
		window.localStorage.setItem( BOARD_KEY, JSON.stringify( board() ) );
		device.answers.push( new Error( 'network' ) );
		await panel.start();
		expect( q( '[data-waitcast-panel="call"] .t' ).textContent ).toBe( 'A023' );
	} );

	it( 'shows the panel\'s logo on the loading screen only when told to', () => {
		make( { logo: 'https://example.org/logo.png', loading: false } );
		panel.start();
		expect( q( '[data-wc-loading="logo"]' ).hidden ).toBe( true );
		expect( q( '[data-wc-loading="logo"]' ).getAttribute( 'src' ) ).toBeNull();
		expect( q( '[data-wc-loading="mark"]' ).hidden ).toBe( false );
	} );

	it( 'draws a loading screen with nothing in it', async () => {
		screen().replaceChildren();
		screen().removeAttribute( 'data-wc-connecting-text' );
		expect( () => panel.start() ).not.toThrow();
		await vi.advanceTimersByTimeAsync( CONNECTING_AT );
		expect( screen().hidden ).toBe( false );

		panel.stop();
		screen().innerHTML = '<p data-wc-loading="text">Loading</p>';
		make();
		panel.start();
		await vi.advanceTimersByTimeAsync( CONNECTING_AT );
		expect( text() ).toBe( '', 'No connecting text: nothing.' );
	} );

	it( 'starts once, however often it is started', async () => {
		device.answers.push( ok( board() ), ok( board() ) );
		await panel.start();
		await panel.start();
		expect( device.calls ).toHaveLength( 2 );
		await vi.advanceTimersByTimeAsync( POLL_EVERY );
		expect( device.calls ).toHaveLength( 3 );
	} );

	it( 'stops everything it started, and its loading screen', async () => {
		device.answers.push( new Promise( () => {} ) );
		panel.start();
		panel.stop();
		expect( panel.state().loading ).toBe( false );
		expect( root().classList.contains( 'is-loading' ) ).toBe( false );
		await vi.advanceTimersByTimeAsync( LOADING_GIVE_UP + POLL_EVERY );
		expect( device.calls ).toHaveLength( 1 );
		expect( root().classList.contains( 'is-offline' ) ).toBe( false );
	} );

	it( 'takes a level only as a plain word, and draws a notice without a title or a body', () => {
		const alarm = { id: 'fedcba9876543210', title: 'Drill', body: 'Leave now', seconds: 600, label: 'Red' };
		const notice = () => q( '[data-wc-panel="emergency"]' );
		panel.draw( board( { emergency: { ...alarm, level: 'Red' } } ) );
		expect( notice().className ).toBe( '' );
		panel.draw( board( { emergency: { ...alarm, id: '0123456789abcdef', level: 'red!' } } ) );
		expect( notice().className ).toBe( '' );

		panel.draw( board( { emergency: { ...alarm, id: '1123456789abcdef', title: '', body: '' } } ) );
		expect( q( '[data-wc-emergency="title"]' ).textContent ).toBe( '' );
		expect( q( '[data-wc-emergency="body"]' ).textContent ).toBe( '' );
		panel.draw( board( { emergency: { ...alarm, id: '2123456789abcdef' } } ) );
		panel.draw( board( { emergency: null } ) );
		expect( q( '[data-wc-emergency="title"]' ).textContent ).toBe( '' );
		expect( q( '[data-wc-emergency="body"]' ).textContent ).toBe( '' );

		q( '[data-wc-emergency="title"]' ).remove();
		q( '[data-wc-emergency="body"]' ).remove();
		expect( () => panel.draw( board( { emergency: alarm } ) ) ).not.toThrow();
		expect( notice().hidden ).toBe( false );
	} );
} );

describe( 'the panel on the device page, before and after it starts (#802)', () => {
	let errors;
	const hearError = ( event ) => {
		errors.push( event.error || event.message );
		event.preventDefault();
	};

	beforeEach( () => {
		vi.useFakeTimers();
		vi.setSystemTime( new Date( '2026-12-06T13:05:00Z' ) );
		window.localStorage.clear();
		document.body.innerHTML = MARKUP;
		errors = [];
		window.addEventListener( 'error', hearError );
	} );

	afterEach( () => {
		window.removeEventListener( 'error', hearError );
		delete window.WaitCast;
		delete window.waitcastPanel;
		vi.useRealTimers();
		vi.resetModules();
	} );

	async function load( device, plays ) {
		window.WaitCast = { lastHour, device, signal: Signals, fit: Fit, color: require( '../../assets/js/color.js' ), plays };
		const { readFileSync } = await import( 'node:fs' );
		const { runInThisContext } = await import( 'node:vm' );
		const file = require.resolve( '../../assets/js/panel.js' );
		runInThisContext( readFileSync( file, 'utf8' ), { filename: file } );
	}

	it( 'keeps what the page said before it starts, and follows it after', async () => {
		const device = fakeDevice();
		let current = { kind: 'issuer' };
		device.device = () => current;
		const plays = { panel: vi.fn( () => null ) };
		const call = () => q( '[data-waitcast-panel="call"]' );
		await load( device, plays );

		// Said before there is a panel: kept, and nothing breaks.
		document.dispatchEvent( new CustomEvent( 'waitcast:speaking', { detail: true } ) );
		document.dispatchEvent( new CustomEvent( 'waitcast:playing', { detail: true } ) );
		document.dispatchEvent( new CustomEvent( 'waitcast:shown' ) );
		expect( errors ).toEqual( [] );

		device.answers.push( ok( board( { phase: 'closed', current: { ...board().current, key: '1-1' }, waiting: { total: 0, general: 0, priority: 0 } } ) ) );
		current = { kind: 'panel' };
		document.dispatchEvent( new CustomEvent( 'waitcast:device', { detail: current } ) );
		await vi.advanceTimersByTimeAsync( 0 );
		expect( plays.panel ).toHaveBeenCalledWith( device, {}, window );
		expect( root().classList.contains( 'is-dark' ) ).toBe( false, 'Something plays: the closed screen stays lit.' );
		await vi.advanceTimersByTimeAsync( highlightFor( options() ) );
		expect( call().classList.contains( 'is-resting' ) ).toBe( false, 'The voice speaks: the call stays lit.' );

		document.dispatchEvent( new CustomEvent( 'waitcast:playing', { detail: false } ) );
		expect( root().classList.contains( 'is-dark' ) ).toBe( true );
		document.dispatchEvent( new CustomEvent( 'waitcast:speaking', { detail: false } ) );
		await vi.advanceTimersByTimeAsync( highlightFor( options() ) );
		expect( call().classList.contains( 'is-resting' ) ).toBe( true );
	} );

	it( 'starts at once on a page that is already a panel\'s, with the voice silent', async () => {
		const device = fakeDevice();
		device.device = () => ( { kind: 'panel' } );
		device.answers.push( ok( board() ) );
		window.waitcastPanel = CONFIG;
		await load( device );
		expect( device.calls ).toHaveLength( 1, 'Asked at once, as the script loads.' );
		await vi.advanceTimersByTimeAsync( highlightFor( options() ) );
		expect( q( '[data-waitcast-panel="call"]' ).classList.contains( 'is-resting' ) ).toBe( true );
	} );
} );

describe( 'trimList (#1030)', () => {
	/**
	 * A list whose items are `size` pixels each, in a box of `room`, in one
	 * direction.
	 *
	 * @param {number} count How many items.
	 * @param {number} room  The box.
	 * @param {string} axis  'Height' or 'Width'.
	 * @return {Object} The list and the ellipsis.
	 */
	function list( count, room, axis = 'Height' ) {
		const ol = document.createElement( 'ol' );
		for ( let i = 0; i < count; i++ ) {
			const li = document.createElement( 'li' );
			li.setAttribute( 'data-waitcast-item', '' );
			ol.appendChild( li );
		}
		const more = document.createElement( 'span' );
		const shown = () => Array.from( ol.children ).filter( ( li ) => ! li.hidden ).length * 10 + ( more.hidden ? 0 : 4 );
		const other = 'Height' === axis ? 'Width' : 'Height';
		Object.defineProperty( ol, 'scroll' + axis, { get: shown } );
		Object.defineProperty( ol, 'client' + axis, { get: () => ol.room } );
		ol.room = room;
		Object.defineProperty( ol, 'scroll' + other, { get: () => 5 } );
		Object.defineProperty( ol, 'client' + other, { get: () => 5 } );
		return { ol, more };
	}
	const { trimList } = require( '../../assets/js/panel.js' );
	const hidden = ( ol ) => Array.from( ol.children ).map( ( li ) => li.hidden );

	it( 'shows every item and no ellipsis when all fit', () => {
		const { ol, more } = list( 3, 30 );
		expect( trimList( ol, more, false ) ).toBe( 0 );
		expect( hidden( ol ) ).toEqual( [ false, false, false ] );
		expect( more.hidden ).toBe( true );
	} );

	it( 'shows the ellipsis when the board left tickets out, even if all fit', () => {
		const { ol, more } = list( 2, 30 );
		expect( trimList( ol, more, true ) ).toBe( 0 );
		expect( more.hidden ).toBe( false );
	} );

	it( 'drops the last items until the rest and the ellipsis fit, down or across', () => {
		[ 'Height', 'Width' ].forEach( ( axis ) => {
			// 3 items and the ellipsis are 34; 2 and it are 24.
			const { ol, more } = list( 5, 30, axis );
			expect( trimList( ol, more, false ) ).toBe( 3 );
			expect( hidden( ol ) ).toEqual( [ false, false, true, true, true ] );
			expect( more.hidden ).toBe( false );
		} );
	} );

	it( 'counts a pixel of rounding as fitting', () => {
		const { ol, more } = list( 3, 29 );
		expect( trimList( ol, more, false ) ).toBe( 0 );
	} );

	it( 'always keeps the first item, and shows again what it hid before', () => {
		const { ol, more } = list( 3, 2 );
		expect( trimList( ol, more, false ) ).toBe( 2 );
		expect( hidden( ol ) ).toEqual( [ false, true, true ] );
		ol.room = 100;
		expect( trimList( ol, more, false ) ).toBe( 0 );
		expect( hidden( ol ) ).toEqual( [ false, false, false ] );
		expect( more.hidden ).toBe( true );
	} );

	it( 'leaves an element that is not an item alone, and works without an ellipsis', () => {
		const { ol } = list( 3, 15 );
		const note = document.createElement( 'li' );
		ol.appendChild( note );
		expect( trimList( ol, null, false ) ).toBe( 2 );
		expect( note.hidden ).toBe( false );
	} );
} );
