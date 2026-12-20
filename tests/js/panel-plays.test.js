import { describe, it, expect } from 'vitest';
import { createRequire } from 'node:module';

const require = createRequire( import.meta.url );
const plays = require( '../../assets/js/panel-plays.js' );

// 2026-12-07 07:00 in São Paulo.
const START = Date.UTC( 2026, 11, 7, 10, 0, 0 );

/** A store like localStorage, or one that throws. */
function store( broken ) {
	const data = {};
	return {
		data,
		getItem: ( key ) => {
			if ( broken ) {
				throw new Error( 'denied' );
			}
			return Object.prototype.hasOwnProperty.call( data, key ) ? data[ key ] : null;
		},
		setItem: ( key, value ) => {
			if ( broken ) {
				throw new Error( 'denied' );
			}
			data[ key ] = String( value );
		},
	};
}

/** A counter on a clock the test moves. */
function counter( storage ) {
	const clock = { now: START };
	const env = {
		storage: storage || store(),
		now: () => clock.now,
		day: ( ms ) => new Intl.DateTimeFormat( 'en-CA', { timeZone: 'America/Sao_Paulo', year: 'numeric', month: '2-digit', day: '2-digit' } ).format( new Date( ms ) ),
	};
	return { clock, env, plays: plays.create( env ) };
}

const VIDEO = { kind: 'video', ref: '12', title: 'Vaccination', counts: 'plays' };
const TICKER = { kind: 'ticker', ref: '3', title: 'Headlines', counts: 'time' };

describe( 'panel-plays', () => {
	it( 'counts a play each time a thing reaches the screen, and its time there', () => {
		const { clock, plays: counter1 } = counter();
		counter1.start( VIDEO );
		clock.now += 30000;
		counter1.start( { kind: 'image', ref: '4', title: 'Enrolment', counts: 'plays' } );
		clock.now += 10000;
		counter1.start( VIDEO );
		clock.now += 15500;
		counter1.stop();
		const sent = counter1.report().plays;
		expect( sent ).toEqual( [
			{ day: '2026-12-07', kind: 'video', ref: '12', title: 'Vaccination', plays: 2, seconds: 45, first_ago: 56, last_ago: 0 },
			{ day: '2026-12-07', kind: 'image', ref: '4', title: 'Enrolment', plays: 1, seconds: 10, first_ago: 26, last_ago: 16 },
		] );
	} );

	it( 'counts only the time of a kind that stays on the screen', () => {
		const { clock, plays: c } = counter();
		c.start( TICKER );
		clock.now += 60000;
		// A long stay reports the time so far without stopping.
		expect( c.report().plays[ 0 ] ).toMatchObject( { plays: 0, seconds: 60 } );
		clock.now += 30000;
		expect( c.report().plays[ 0 ] ).toMatchObject( { plays: 0, seconds: 90, last_ago: 0 } );
	} );

	it( 'counts the screen, the music and the ticker side by side', () => {
		const { clock, plays: c } = counter();
		c.start( VIDEO );
		c.start( { kind: 'music', ref: '7', title: 'Song', counts: 'plays' }, 'music' );
		c.start( TICKER, 'ticker' );
		clock.now += 20000;
		c.stop( 'ticker' );
		clock.now += 10000;
		c.stop( 'music' );
		c.stop( 'music' );
		// A track that goes on after a pause adds its time, not a play.
		c.start( { kind: 'music', ref: '7', title: 'Song', counts: 'plays' }, 'music', true );
		c.stop( 'music' );
		clock.now += 5000;
		c.stop();
		clock.now += 5000;
		c.stop();
		const seconds = Object.fromEntries( c.report().plays.map( ( row ) => [ row.kind, [ row.plays, row.seconds ] ] ) );
		expect( seconds ).toEqual( { video: [ 1, 35 ], music: [ 1, 30 ], ticker: [ 0, 20 ] } );
	} );

	it( 'keeps a message or a notice by its first and last time only', () => {
		const { clock, plays: c } = counter();
		c.seen( 'emergency', '0123456789abcdef', 'Evacuation drill' );
		clock.now += 120000;
		c.seen( 'emergency', '0123456789abcdef', 'Evacuation drill' );
		expect( c.report().plays ).toEqual( [
			{ day: '2026-12-07', kind: 'emergency', ref: '0123456789abcdef', title: 'Evacuation drill', plays: 0, seconds: 0, first_ago: 120, last_ago: 0 },
		] );
		c.seen( '', 'x', 'Nothing' );
		c.seen( 'message', '', 'Nothing' );
		expect( Object.keys( c.rows() ) ).toHaveLength( 1 );
	} );

	it( 'sends a row again only when it changed since the site took it', () => {
		const { clock, plays: c } = counter();
		c.start( VIDEO );
		clock.now += 5000;
		c.stop();
		const taken = c.report();
		expect( taken.plays ).toHaveLength( 1 );
		c.sent( taken );
		expect( c.report() ).toEqual( {} );

		// Changed after the report was made: the site's answer does not cover it.
		c.start( VIDEO );
		const made = c.report();
		const before = made.plays[ 0 ];
		clock.now += 4000;
		c.stop();
		// A body this counter never made, or one without rows, marks nothing.
		c.sent( { plays: [ before ] } );
		c.sent( {} );
		c.sent( null );
		c.sent( made );
		c.sent( made );
		const again = c.report().plays;
		expect( again ).toHaveLength( 1 );
		expect( again[ 0 ].seconds ).toBe( before.seconds + 4 );

		// A report that failed sends the same rows next time.
		expect( c.report().plays ).toHaveLength( 1 );
	} );

	it( 'drops a day the site has whole once it is over, and any day it no longer takes', () => {
		const { clock, plays: c } = counter();
		c.start( VIDEO );
		c.stop();
		c.report();
		clock.now += 24 * 3600000;
		c.start( { kind: 'image', ref: '4', title: 'Enrolment', counts: 'plays' } );
		c.stop();
		// Yesterday was never taken: it stays.
		const both = c.report();
		expect( both.plays.map( ( row ) => row.day ) ).toEqual( [ '2026-12-07', '2026-12-08' ] );
		c.sent( both );
		expect( Object.values( c.rows() ).map( ( row ) => row.day ) ).toEqual( [ '2026-12-08' ] );

		// Never taken, and past the window: dropped all the same.
		const late = counter();
		late.plays.start( VIDEO );
		late.plays.stop();
		late.clock.now += ( plays.LATE_DAYS + 1 ) * 24 * 3600000;
		expect( late.plays.report() ).toEqual( {} );
		expect( plays.LATE_DAYS ).toBe( 7 );
	} );

	it( 'keeps what is on the screen even when its day is over', () => {
		const { clock, plays: c } = counter();
		c.start( TICKER );
		c.sent( c.report() );
		clock.now += 24 * 3600000;
		const late = c.report();
		expect( late.plays[ 0 ] ).toMatchObject( { day: '2026-12-07', seconds: 86400 } );
		// The site took yesterday's row while it is still open: it stays, and goes on counting.
		c.sent( late );
		clock.now += 10000;
		expect( c.report().plays[ 0 ] ).toMatchObject( { day: '2026-12-07', seconds: 86410 } );
	} );

	it( 'keeps the totals across a reload and survives storage that throws', () => {
		const storage = store();
		const first = counter( storage );
		first.plays.start( VIDEO );
		first.clock.now += 8000;
		first.plays.stop();
		const second = counter( storage );
		second.clock.now = first.clock.now;
		expect( second.plays.report().plays[ 0 ] ).toMatchObject( { plays: 1, seconds: 8 } );

		storage.data[ plays.KEY ] = '{not json';
		expect( counter( storage ).plays.report() ).toEqual( {} );
		storage.data[ plays.KEY ] = '{"rows":null}';
		expect( counter( storage ).plays.report() ).toEqual( {} );

		const broken = counter( store( true ) );
		broken.plays.start( VIDEO );
		broken.plays.stop();
		expect( broken.plays.report().plays ).toHaveLength( 1 );
	} );

	it( 'leaves out what names nothing and keeps titles plain and short', () => {
		const { plays: c } = counter();
		c.start( null );
		c.start( { kind: 'video', ref: '', title: 'x', counts: 'plays' } );
		c.start( { kind: 'post', ref: '4:51', title: '  Science\n  fair  ' + 'x'.repeat( 200 ), counts: 'post' } );
		const row = c.report().plays[ 0 ];
		expect( row.ref ).toBe( '4:51' );
		expect( row.plays ).toBe( 1 );
		expect( row.title ).toHaveLength( plays.TITLE_MAX );
		expect( row.title.startsWith( 'Science fair xx' ) ).toBe( true );
		expect( Object.keys( c.rows() ) ).toHaveLength( 1 );
	} );

	it( 'sends at most MAX_ROWS rows, oldest day first, and the rest next time', () => {
		const { clock, plays: c } = counter();
		for ( let i = 1; i <= plays.MAX_ROWS + 3; i++ ) {
			c.start( { kind: 'image', ref: String( i ), title: 'i', counts: 'plays' } );
		}
		c.stop();
		clock.now += 24 * 3600000;
		c.start( VIDEO );
		c.stop();
		const report = c.report();
		const first = report.plays;
		expect( first ).toHaveLength( plays.MAX_ROWS );
		expect( first.every( ( row ) => '2026-12-07' === row.day ) ).toBe( true );
		c.sent( report );
		const rest = c.report().plays;
		expect( rest ).toHaveLength( 4 );
		expect( rest[ rest.length - 1 ].day ).toBe( '2026-12-08' );
	} );

	it( 'reads the day on the site\'s calendar, and on the device\'s where the zone is unknown', () => {
		const late = Date.UTC( 2026, 11, 8, 1, 30, 0 );
		expect( plays.dayIn( 'America/Sao_Paulo' )( late ) ).toBe( '2026-12-07' );
		expect( plays.dayIn( 'Asia/Tokyo' )( late ) ).toBe( '2026-12-08' );
		expect( plays.dayIn( 'Not/AZone' )( late ) ).toMatch( /^\d{4}-\d{2}-\d{2}$/ );
		expect( plays.dayIn( '' )( late ) ).toMatch( /^\d{4}-\d{2}-\d{2}$/ );
	} );

	it( 'gives the panel one counter, joined to the health report once', () => {
		const storage = store();
		const joined = [];
		const device = {
			now: () => START,
			report: ( reporter, taken ) => joined.push( [ reporter, taken ] ),
		};
		const win = { localStorage: storage };
		const one = plays.panel( device, { timezone: 'America/Sao_Paulo' }, win );
		expect( plays.panel( device, {}, win ) ).toBe( one );
		expect( joined ).toHaveLength( 1 );
		one.start( VIDEO );
		const body = joined[ 0 ][ 0 ]();
		expect( body.plays[ 0 ] ).toMatchObject( { day: '2026-12-07', ref: '12', plays: 1 } );
		joined[ 0 ][ 1 ]( body );
		expect( joined[ 0 ][ 0 ]() ).toEqual( {} );
		expect( JSON.parse( storage.data[ plays.KEY ] ).rows ).toBeTruthy();
	} );

	it( 'runs in the browser as WaitCast.plays', async () => {
		const { readFileSync } = await import( 'node:fs' );
		const { runInThisContext } = await import( 'node:vm' );
		const path = require.resolve( '../../assets/js/panel-plays.js' );
		const saved = globalThis.module;
		globalThis.window = globalThis.window || {};
		runInThisContext( readFileSync( path, 'utf8' ), { filename: path } );
		expect( typeof window.WaitCast.plays.create ).toBe( 'function' );
		globalThis.module = saved;
	} );
} );
