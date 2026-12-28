import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest';
import { createRequire } from 'node:module';

const require = createRequire( import.meta.url );
const { create, headline, PER_CHAR, MIN_SECONDS } = require( '../../assets/js/panel-ticker.js' );

const STAGE = '<div class="wc-panel-c"><div class="wc-panel-stage"><div data-m></div>'
	+ '<div class="wc-panel-ticker" data-waitcast-ticker hidden>'
	+ '<div data-waitcast-ticker-track></div></div></div>'
	+ '<div class="wc-panel-band"></div></div>';

const tickerOf = ( id, headlines, extra ) => Object.assign( { id, version: 'v' + id, headlines }, extra || {} );

/**
 * A ticker on a stage of its own, with what the content player would hand
 * over held in `state`, which a test changes.
 */
function mount( state ) {
	document.body.innerHTML = STAGE;
	Object.defineProperty( document.querySelector( '.wc-panel-band' ), 'offsetHeight', { value: 40 } );
	const counted = vi.fn();
	const plays = { stop: vi.fn() };
	const s = Object.assign( { running: true, tickers: [], shown: { id: 1, kind: 'text' }, time: '10:00', now: 1_700_000_000_000, allowed: ( list ) => list }, state || {} );
	const ticker = create( {
		doc: document,
		win: window,
		media: () => document.querySelector( '[data-m]' ),
		running: () => s.running,
		manifest: () => ( s.tickers ? { tickers: s.tickers } : null ),
		shown: () => s.shown,
		time: () => s.time,
		siteNow: () => s.now,
		inWindow: ( entry, time ) => ! entry.from || time >= entry.from,
		allowed: ( list ) => s.allowed( list ),
		counted,
		plays,
	} );
	return {
		s,
		ticker,
		counted,
		plays,
		stage: document.querySelector( '.wc-panel-stage' ),
		bar: document.querySelector( '[data-waitcast-ticker]' ),
		track: document.querySelector( '[data-waitcast-ticker-track]' ),
		items: () => [ ...document.querySelectorAll( '.wc-panel-ticker-pass' )[ 0 ].children ].map( ( el ) => el.firstChild.textContent || el.textContent ),
		pass: () => document.querySelector( '[data-waitcast-ticker-track]' ).dispatchEvent( new window.Event( 'animationiteration' ) ),
	};
}

describe( 'a headline (#648)', () => {
	it( 'reads a manifest\'s object with its source and moment', () => {
		expect( headline( { text: 'Rain', source: 'News', at: 100 } ) ).toEqual( { text: 'Rain', source: 'News', at: 100 } );
	} );

	it( 'reads a plain title from a manifest before sources', () => {
		expect( headline( 'Rain' ) ).toEqual( { text: 'Rain', source: '', at: null } );
	} );

	it( 'leaves out a moment that is missing, null, zero or not a number', () => {
		[ undefined, null, 0, -5, 'soon', Infinity ].forEach( ( at ) => {
			expect( headline( { text: 'x', at } ).at ).toBe( null );
		} );
		expect( headline( { text: 'x', at: '120' } ).at ).toBe( 120 );
	} );
} );

describe( 'the ticker module (#748)', () => {
	afterEach( () => {
		document.body.innerHTML = '';
		vi.useRealTimers();
	} );

	it( 'builds two passes of the first ticker that may run, paced by its length', () => {
		const lines = [ 'x'.repeat( 200 ) ];
		const { ticker, bar, stage, track, counted } = mount( { tickers: [ tickerOf( 9, [ 'Later' ], { from: '11:00' } ), tickerOf( 8, lines ) ] } );
		ticker.headlines();
		expect( bar.hidden ).toBe( false );
		expect( stage.classList.contains( 'has-ticker' ) ).toBe( true );
		expect( stage.style.getPropertyValue( '--wc-ticker-bottom' ) ).toBe( '40px' );
		expect( track.querySelectorAll( '.wc-panel-ticker-pass' ).length ).toBe( 2 );
		expect( track.textContent ).not.toContain( 'Later' );
		expect( track.style.getPropertyValue( '--wc-ticker-seconds' ) ).toBe( Math.round( 200 * PER_CHAR ) + 's' );
		expect( counted ).toHaveBeenCalledWith( expect.objectContaining( { id: 8 } ), 'ticker' );
	} );

	it( 'never paces a short list under the floor', () => {
		const { ticker, track } = mount( { tickers: [ tickerOf( 1, [ 'Hi' ] ) ] } );
		ticker.headlines();
		expect( track.style.getPropertyValue( '--wc-ticker-seconds' ) ).toBe( MIN_SECONDS + 's' );
	} );

	it( 'hides the strip and stops counting when the player stops', () => {
		const { s, ticker, bar, stage, plays } = mount( { tickers: [ tickerOf( 1, [ 'Hi' ] ) ] } );
		ticker.headlines();
		s.running = false;
		ticker.headlines();
		expect( bar.hidden ).toBe( true );
		expect( stage.classList.contains( 'has-ticker' ) ).toBe( false );
		expect( plays.stop ).toHaveBeenCalledWith( 'ticker' );
	} );

	it( 'keeps a ticker only under the kinds or items it is placed under (#675)', () => {
		const { s, ticker, bar } = mount( { tickers: [ tickerOf( 1, [ 'Hi' ], { under: { kinds: [ 'image' ], items: [ 7 ] } } ) ] } );
		ticker.headlines();
		expect( bar.hidden ).toBe( true );
		s.shown = { id: 7, kind: 'text' };
		ticker.headlines();
		expect( bar.hidden ).toBe( false );
	} );

	it( 'reads a link card as its listed kind (#730)', () => {
		const { ticker, bar } = mount( { shown: { id: 2, kind: 'post', listed: 'link' }, tickers: [ tickerOf( 1, [ 'Hi' ], { under: { kinds: [ 'link' ] } } ) ] } );
		ticker.headlines();
		expect( bar.hidden ).toBe( false );
	} );

	it( 'leaves out the tickers the play rule does not let run', () => {
		const { ticker, bar } = mount( { tickers: [ tickerOf( 1, [ 'Hi' ] ) ], allowed: () => [] } );
		ticker.headlines();
		expect( bar.hidden ).toBe( true );
	} );

	it( 'changes ticker only at the end of a pass, alternating by passes (#675)', () => {
		const { ticker, track, pass } = mount( { tickers: [ tickerOf( 1, [ 'One' ], { cycle: { on: 2, off: 1 } } ), tickerOf( 2, [ 'Two' ] ) ] } );
		ticker.headlines();
		expect( track.textContent ).toContain( 'One' );
		pass();
		expect( track.textContent ).toContain( 'One' );
		pass();
		expect( track.textContent ).toContain( 'Two' );
		expect( track.textContent ).not.toContain( 'One' );
	} );

	it( 'keeps the scroll of the same ticker at the same version, and rebuilds it on a new one', () => {
		const { s, ticker, track, pass } = mount( { tickers: [ tickerOf( 1, [ 'Hi' ] ) ] } );
		ticker.headlines();
		const first = track.firstChild;
		ticker.headlines();
		pass();
		expect( track.firstChild ).toBe( first );
		s.tickers = [ tickerOf( 1, [ 'Hello' ], { version: 'v1b' } ) ];
		pass();
		expect( track.firstChild ).not.toBe( first );
		expect( track.textContent ).toContain( 'Hello' );
	} );

	it( 'says how long ago each headline was published, in minutes, hours and days', () => {
		const now = 1_700_000_000_000;
		const seconds = now / 1000;
		const { ticker, track } = mount( { now, tickers: [ tickerOf( 1, [ { text: 'A', at: seconds - 120 }, { text: 'E', at: seconds - 50 * 60 }, { text: 'B', at: seconds - 5 * 3600 }, { text: 'C', at: seconds - 3 * 86400 }, { text: 'D', at: seconds + 600 } ] ) ] } );
		ticker.headlines();
		const ages = [ ...track.querySelectorAll( '.wc-panel-ticker-pass' )[ 0 ].querySelectorAll( '.wc-panel-ticker-age' ) ];
		const format = new Intl.RelativeTimeFormat( undefined, { numeric: 'always', style: 'short' } );
		expect( ages.map( ( el ) => el.textContent ) ).toEqual( [ format.format( -2, 'minute' ), format.format( -50, 'minute' ), format.format( -5, 'hour' ), format.format( -3, 'day' ), '' ] );
		expect( ages[ 4 ].hidden ).toBe( true );
	} );

	it( 'shows the source before the headline', () => {
		const { ticker, track } = mount( { tickers: [ tickerOf( 1, [ { text: 'Rain', source: 'News' } ] ) ] } );
		ticker.headlines();
		const item = track.querySelector( '.wc-panel-ticker-item' );
		expect( item.querySelector( '.wc-panel-ticker-source' ).textContent ).toBe( 'News' );
		expect( item.textContent ).toBe( 'NewsRain' );
	} );

	describe( 'where the track does not scroll', () => {
		beforeEach( () => {
			vi.useFakeTimers();
			vi.spyOn( window, 'getComputedStyle' ).mockReturnValue( { animationName: 'none' } );
		} );

		afterEach( () => {
			vi.restoreAllMocks();
		} );

		it( 'ends a pass by a clock of the pass\'s length', () => {
			const { ticker, track } = mount( { tickers: [ tickerOf( 1, [ 'One' ], { cycle: { on: 1, off: 1 } } ), tickerOf( 2, [ 'Two' ] ) ] } );
			ticker.headlines();
			expect( track.textContent ).toContain( 'One' );
			vi.advanceTimersByTime( MIN_SECONDS * 1000 );
			expect( track.textContent ).toContain( 'Two' );
		} );
	} );
} );
