import { describe, it, expect } from 'vitest';
import { createRequire } from 'node:module';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';
import path from 'node:path';

const require = createRequire( import.meta.url );
const { inWindow, byRule, draw, plan, nextPage, leads, seeded, syncRound, timeline, SYNC_PERIOD } = require( '../../assets/js/panel-plan.js' );

const NOW = new Date( '2026-12-07T13:00:00Z' );

/** An entry of the manifest, as the site sends it. */
function entry( id, kind, extra ) {
	return Object.assign( {
		id,
		kind,
		url: 'https://site.test/wp-content/uploads/' + id + ( 'video' === kind ? '.mp4' : ( 'music' === kind ? '.mp3' : '.jpg' ) ),
		title: 'Item ' + id,
		bytes: 100,
		version: 'v' + id,
		seconds: 'video' === kind ? 20 : 10,
		reload: 0,
		from: null,
		to: null,
	}, extra || {} );
}

describe( 'an entry\'s window', () => {
	it( 'reads a window from its start up to, not including, its end', () => {
		const item = { from: '08:00', to: '12:00' };
		expect( inWindow( item, '07:59' ) ).toBe( false );
		expect( inWindow( item, '08:00' ) ).toBe( true );
		expect( inWindow( item, '11:59' ) ).toBe( true );
		expect( inWindow( item, '12:00' ) ).toBe( false );
		expect( inWindow( { from: null, to: null }, '03:00' ) ).toBe( true );
	} );
} );

describe( 'the play rule (#189)', () => {
	const rule = ( id, when, waiting ) => entry( id, 'image', { when, waiting: waiting || 0 } );
	const ids = ( list ) => list.map( ( item ) => item.id );
	const all = [
		rule( 1, 'always' ),
		rule( 2, 'open' ),
		rule( 3, 'empty' ),
		rule( 4, 'busy', 3 ),
		rule( 5, 'before' ),
		rule( 6, 'after' ),
		rule( 7, 'closed' ),
	];

	it( 'adds up the rules during the hours, the queue ones by the count', () => {
		expect( ids( byRule( all, { phase: 'open', waiting: 0 }, false ) ) ).toEqual( [ 1, 2, 3 ] );
		expect( ids( byRule( all, { phase: 'open', waiting: 2 }, false ) ) ).toEqual( [ 1, 2 ] );
		expect( ids( byRule( all, { phase: 'open', waiting: 3 }, false ) ) ).toEqual( [ 1, 2, 4 ] );
		expect( ids( byRule( all, { phase: 'open', waiting: 0 }, true ) ) ).toEqual( [ 1, 2 ], 'Offline, the count is stale.' );
	} );

	it( 'lets the most specific rule win outside the hours', () => {
		expect( ids( byRule( all, { phase: 'before', waiting: 0 }, false ) ) ).toEqual( [ 5 ] );
		expect( ids( byRule( all, { phase: 'after', waiting: 0 }, false ) ) ).toEqual( [ 6 ] );
		expect( ids( byRule( all, { phase: 'closed', waiting: 0 }, false ) ) ).toEqual( [ 7 ] );
		const general = all.filter( ( item ) => 'before' !== item.when && 'after' !== item.when );
		expect( ids( byRule( general, { phase: 'before', waiting: 0 }, false ) ) ).toEqual( [ 7 ] );
		const plain = [ rule( 1, 'always' ), rule( 2, 'open' ), rule( 9 ) ];
		expect( ids( byRule( plain, { phase: 'after', waiting: 0 }, true ) ) ).toEqual( [ 1, 9 ], 'With nothing specific, always plays; no rule is always.' );
		expect( byRule( [ rule( 2, 'open' ) ], { phase: 'closed', waiting: 0 }, false ) ).toEqual( [] );
	} );

	it( 'keeps "Always" out of the closed phase when the panel turns off outside the hours (#239)', () => {
		const plain = [ rule( 1, 'always' ), rule( 2, 'open' ), rule( 6, 'after' ) ];
		expect( byRule( plain, { phase: 'closed', waiting: 0, dark: true }, false ) ).toEqual( [], 'Nothing marked for outside the hours: dark.' );
		expect( ids( byRule( plain, { phase: 'closed', waiting: 0, dark: false }, false ) ) ).toEqual( [ 1 ], 'Turned off, always plays at night as before.' );
		expect( ids( byRule( all, { phase: 'closed', waiting: 0, dark: true }, false ) ) ).toEqual( [ 7 ] );
		expect( ids( byRule( plain, { phase: 'after', waiting: 0, dark: true }, false ) ) ).toEqual( [ 6 ], 'The hour after closing plays as usual.' );
		expect( ids( byRule( [ rule( 1, 'always' ) ], { phase: 'before', waiting: 0, dark: true }, false ) ) ).toEqual( [ 1 ] );
	} );

	it( 'plays only what always plays before the first board', () => {
		expect( ids( byRule( all, null, false ) ) ).toEqual( [ 1 ] );
		expect( ids( byRule( all, { phase: 'unknown' }, false ) ) ).toEqual( [ 1 ] );
	} );
} );

describe( 'a shuffled screen list (#192)', () => {
	const list = [ entry( 1, 'image' ), entry( 2, 'image' ), entry( 3, 'image' ) ];
	const ids = ( round ) => round.map( ( key ) => Number( key.split( ':' )[ 0 ] ) );

	it( 'plays every entry once before any plays again', () => {
		let round = [];
		let last = null;
		const seen = [];
		const values = [ 0.5, 0.9, 0.1, 0.4, 0.7, 0.2 ];
		values.forEach( ( value ) => {
			const drawn = draw( list, round, last, () => value );
			round = drawn.round;
			last = drawn.entry;
			seen.push( drawn.entry.id );
			expect( drawn.index ).toBe( round.length - 1 );
		} );
		expect( [ ...seen.slice( 0, 3 ) ].sort() ).toEqual( [ 1, 2, 3 ] );
		expect( [ ...seen.slice( 3 ) ].sort() ).toEqual( [ 1, 2, 3 ] );
	} );

	it( 'never opens a round with the entry that closed the last one', () => {
		for ( const value of [ 0, 0.5, 0.99 ] ) {
			const drawn = draw( list, [ '1:0', '2:0', '3:0' ], list[ 2 ], () => value );
			expect( drawn.entry.id ).not.toBe( 3 );
			expect( drawn.round ).toEqual( [ drawn.entry.id + ':0' ] );
			expect( drawn.index ).toBe( 0 );
		}
		const alone = draw( [ list[ 0 ] ], [ '1:0' ], list[ 0 ], () => 0.3 );
		expect( alone.entry.id ).toBe( 1, 'The only entry plays again.' );
	} );

	it( 'forgets what can no longer play and counts a post as its own entry', () => {
		const posts = [ entry( 7, 'post', { post: 70 } ), entry( 7, 'post', { post: 71 } ) ];
		const first = draw( posts, [ '4:0' ], null, () => 0 );
		expect( first.round ).toEqual( [ '7:70' ] );
		const second = draw( posts, first.round, first.entry, () => 0 );
		expect( second.entry.post ).toBe( 71 );
		expect( ids( second.round ) ).toEqual( [ 7, 7 ] );
		expect( draw( list, [], null, () => 1 ).entry.id ).toBe( 3, 'A random of one stays in range.' );
		expect( draw( list, [], null, () => NaN ).entry.id ).toBe( 1 );
	} );
} );

describe( 'the frequency of an item (#198)', () => {
	const page = ( id, frequency ) => entry( id, 'page', { url: 'https://news.test/' + id, bytes: 0, seconds: 10, frequency } );
	const MORE = { mode: 'more', every: 2 };
	const LESS = { mode: 'less', every: 2 };
	const ids = ( list ) => list.map( ( item ) => item.id );

	it( 'keeps a less-often item to its own rounds and the more-often ones apart', () => {
		const list = [ page( 1 ), page( 9, MORE ), page( 6, LESS ), page( 7, { mode: 'less', every: 3 } ) ];
		expect( ids( plan( list, 0 ).base ) ).toEqual( [ 1, 6 ] );
		expect( ids( plan( list, 0 ).more ) ).toEqual( [ 9 ] );
		expect( ids( plan( list, 1 ).base ) ).toEqual( [ 1 ] );
		expect( ids( plan( list, 2 ).base ) ).toEqual( [ 1, 6, 7 ], 'each item from its own start' );
		expect( ids( plan( [ page( 1 ), page( 2, { mode: 'odd' } ) ], 0 ).base ) ).toEqual( [ 1, 2 ], 'an unknown rule is normal' );
		const alone = plan( [ page( 9, MORE ), page( 6, LESS ) ], 1 );
		expect( [ ids( alone.base ), alone.more ] ).toEqual( [ [ 9, 6 ], [] ], 'with nothing taking a turn, every item plays as a normal one' );
	} );
} );

describe( 'a PDF\'s pages in the rounds (#650)', () => {
	const page = ( id, index, of, extra ) => entry( id, 'pdf', Object.assign( {
		url: 'https://site.test/wp-content/uploads/' + id + '-page-' + index + '.jpg',
		seconds: 10,
		page: { index, of },
	}, extra || {} ) );
	const pdf = ( id, of ) => Array.from( { length: of }, ( _, at ) => page( id, at + 1, of ) );
	const label = ( media ) => {
		const el = media.querySelector( '.wc-content-page' );
		return el ? el.textContent : '';
	};
	const ready = ( options ) => {
		const made = setup( options );
		made.media.setAttribute( 'data-waitcast-page-format', '%1$d of %2$d' );
		return made;
	};

	it( 'leads with an item\'s first page that plays and goes on with the next one', () => {
		const pages = pdf( 9, 3 );
		const image = entry( 1, 'image' );
		expect( leads( [ pages[ 1 ], image, pages[ 0 ], pages[ 2 ] ] ) ).toEqual( [ image, pages[ 0 ] ] );
		expect( leads( [ pages[ 2 ], pages[ 1 ] ] ) ).toEqual( [ pages[ 1 ] ], 'A missing first page leaves the second to lead.' );
		expect( nextPage( pages[ 0 ], [ pages[ 2 ], image, pages[ 1 ] ] ) ).toBe( pages[ 1 ] );
		expect( nextPage( pages[ 0 ], [ pages[ 2 ], image ] ) ).toBe( pages[ 2 ], 'A page that cannot play is passed.' );
		expect( nextPage( pages[ 2 ], pages ) ).toBe( null, 'The last page ends the run.' );
		expect( nextPage( pages[ 0 ], pdf( 8, 3 ) ) ).toBe( null, 'Another PDF\'s pages are not this one\'s.' );
		expect( nextPage( image, pages ) ).toBe( null );
		expect( nextPage( null, pages ) ).toBe( null );
	} );
} );

describe( 'a sync group (#651)', () => {
	const length = ( one ) => one.seconds * 1000;
	const at = ( offset ) => Math.floor( NOW / SYNC_PERIOD ) * SYNC_PERIOD + offset;
	const keys = ( slots ) => slots.map( ( slot ) => slot.entry.id + ( slot.entry.page ? '.' + slot.entry.page.index : '' ) );
	const group = ( extra ) => Object.assign( { order: 'list', seed: 7, mode: 'sync', index: 0, count: 2, length }, extra || {} );
	const images = ( count ) => Array.from( { length: count }, ( _, n ) => entry( n + 1, 'image' ) );

	it( 'puts every member on the same slot, from the clock alone', () => {
		const list = images( 3 );
		expect( timeline( list, at( 0 ), group() ).entry.id ).toBe( 1 );
		expect( timeline( list, at( 9999 ), group() ).entry.id ).toBe( 1 );
		expect( timeline( list, at( 10000 ), group() ).entry.id ).toBe( 2 );
		expect( timeline( list, at( 25000 ), group( { index: 1 } ) ).entry.id ).toBe( 3, 'In sync the member\'s place changes nothing.' );
		expect( timeline( list, at( 35000 ), group() ).entry.id ).toBe( 1, 'The round comes back.' );
		const slot = timeline( list, at( 12000 ), group() );
		expect( [ slot.start, slot.end, slot.run, slot.runs ] ).toEqual( [ at( 10000 ), at( 20000 ), 1, 3 ] );
		expect( timeline( list, at( SYNC_PERIOD + 1000 ), group() ).entry.id ).toBe( 1, 'Each period starts the rounds again.' );
		expect( timeline( [], at( 0 ), group() ) ).toBe( null );
	} );

	it( 'spreads the members over one round', () => {
		const list = images( 4 );
		expect( timeline( list, at( 0 ), group( { mode: 'spread', index: 0 } ) ).entry.id ).toBe( 1 );
		const second = timeline( list, at( 0 ), group( { mode: 'spread', index: 1 } ) );
		expect( second.entry.id ).toBe( 3, 'Half a round on.' );
		expect( second.start ).toBe( at( 0 ), 'The times stay on the site\'s clock.' );
		expect( timeline( list, at( 0 ), group( { mode: 'spread', index: 1, count: 4 } ) ).entry.id ).toBe( 2 );
	} );

	it( 'shuffles alike on every member, each entry once a round, never opening with the last', () => {
		const list = images( 5 );
		const state = () => ( { more: {}, last: '' } );
		const first = keys( syncRound( list, 0, { order: 'random', seed: 3 }, state() ) );
		expect( keys( syncRound( list, 0, { order: 'random', seed: 3 }, state() ) ) ).toEqual( first );
		expect( [ ...first ].sort() ).toEqual( [ '1', '2', '3', '4', '5' ] );
		const rounds = [];
		const carried = state();
		for ( let round = 0; round < 20; round++ ) {
			rounds.push( keys( syncRound( list, round, { order: 'random', seed: 3 }, carried ) ) );
		}
		expect( new Set( rounds.map( ( one ) => one.join() ) ).size ).toBeGreaterThan( 1 );
		rounds.slice( 1 ).forEach( ( one, n ) => expect( one[ 0 ] ).not.toBe( rounds[ n ][ 4 ] ) );
		const random = seeded( 42 );
		const again = seeded( 42 );
		const numbers = [ random(), random(), random() ];
		expect( [ again(), again(), again() ] ).toEqual( numbers );
		numbers.forEach( ( one ) => expect( one >= 0 && one < 1 ).toBe( true ) );
	} );

	it( 'slots a more-often item every N entries, a less-often one in its rounds, and a PDF\'s pages in a row', () => {
		const more = entry( 8, 'image', { frequency: { mode: 'more', every: 2 } } );
		const less = entry( 4, 'image', { frequency: { mode: 'less', every: 2 } } );
		const pages = [ 1, 2 ].map( ( index ) => entry( 9, 'pdf', { seconds: 10, page: { index, of: 2 } } ) );
		const list = [ ...images( 3 ), more, less, ...pages ];
		const state = { more: {}, last: '' };
		const round = ( n ) => keys( syncRound( list, n, { order: 'list', seed: 1 }, state ) );
		expect( round( 0 ) ).toEqual( [ '1', '2', '8', '3', '4', '8', '9.1', '9.2' ] );
		expect( round( 1 ) ).toEqual( [ '1', '2', '8', '3', '9.1', '9.2', '8' ] );
		const posts = [ 1, 2 ].map( ( post ) => entry( 6, 'post', { post, frequency: { mode: 'more', every: 2 } } ) );
		const carried = { more: {}, last: '' };
		expect( syncRound( [ ...images( 4 ), ...posts ], 0, { order: 'list', seed: 1 }, carried ).map( ( slot ) => slot.entry.post || 0 ) ).toEqual( [ 0, 0, 1, 0, 0, 2 ], 'A more-often item\'s posts take turns.' );
		expect( syncRound( [ ...images( 2 ), ...posts ], 1, { order: 'list', seed: 1 }, carried ).map( ( slot ) => slot.entry.post || 0 ) ).toEqual( [ 0, 0, 1 ], 'And go on from round to round.' );
		const slots = syncRound( list, 0, { order: 'list', seed: 1 }, { more: {}, last: '' } );
		expect( slots[ 7 ].continues ).toBe( true );
		expect( slots[ 7 ].run ).toBe( slots[ 6 ].run, 'A page keeps its run\'s dot.' );
	} );
} );

describe( 'the shared number generator (#651)', () => {
	it( 'is mulberry32, so a member on another release still draws the same rounds', () => {
		// The reference values of mulberry32 for seed 1.
		const next = seeded( 1 );
		expect( [ next(), next(), next() ] ).toEqual( [ 0.6270739405881613, 0.002735721180215478, 0.5274470399599522 ] );
	} );
} );

describe( 'in the browser (#748)', () => {
	it( 'is `WaitCast.plan`, beside what was there, and is what the player exports', () => {
		const file = path.resolve( __dirname, '../../assets/js/panel-plan.js' );
		// Run under its real name, without module, as the browser loads it.
		window.WaitCast = { other: 1 };
		vm.runInThisContext( readFileSync( file, 'utf8' ), { filename: file } );
		const loaded = window.WaitCast;
		delete window.WaitCast;
		expect( loaded.other ).toBe( 1 );
		expect( Object.keys( loaded.plan ) ).toEqual( [ 'inWindow', 'byRule', 'entryKey', 'nextPage', 'leads', 'draw', 'frequencyOf', 'plan', 'seeded', 'syncRound', 'timeline', 'TIERS', 'SYNC_PERIOD' ] );
		const Content = require( '../../assets/js/panel-content.js' );
		[ 'inWindow', 'byRule', 'draw', 'plan', 'nextPage', 'leads', 'seeded', 'syncRound', 'timeline', 'SYNC_PERIOD' ].forEach( ( name ) => {
			expect( Content[ name ] ).toBe( require( '../../assets/js/panel-plan.js' )[ name ] );
		} );
	} );
} );
