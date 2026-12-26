import { describe, it, expect, afterEach, vi } from 'vitest';
import { createRequire } from 'node:module';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';
import path from 'node:path';

const require = createRequire( import.meta.url );
const Cards = require( '../../assets/js/panel-cards.js' );
const { create, agendaEvents, countdownParts } = Cards;

const TEMPLATES = '<template data-waitcast-post><article class="wc-post">'
	+ '<div data-wc-post="image"></div><h2 data-wc-post="title"></h2><p data-wc-post="excerpt"></p>'
	+ '<p data-wc-post="meta"><span data-wc-post="category"></span><span data-wc-post="date"></span></p>'
	+ '<p data-wc-post="address"></p><div data-wc-post="qr"></div><ol data-wc-post="dots"></ol></article></template>'
	+ '<template data-waitcast-figures><section><h2 data-wc-figures="title">Today</h2><b data-wc-figures="served"></b>'
	+ '<p data-wc-figures="wait-block"><b data-wc-figures="wait"></b></p></section></template>'
	+ '<template data-waitcast-text><section><h2 data-wc-text="title"></h2><p data-wc-text="text"></p></section></template>'
	+ '<template data-waitcast-countdown><section><h2 data-wc-countdown="title"></h2><p data-wc-countdown="text"></p>'
	+ '<ol data-wc-countdown="parts" data-unit-day="day" data-unit-days="days" data-unit-hour="hour" data-unit-hours="hours"'
	+ ' data-unit-minute="minute" data-unit-minutes="minutes" data-unit-second="second" data-unit-seconds="seconds"></ol></section></template>'
	+ '<template data-waitcast-agenda><section data-wc-agenda-now="Now"><h2 data-wc-agenda="title"></h2>'
	+ '<p data-wc-agenda="subtitle"></p><div data-wc-agenda="body"></div></section></template>'
	+ '<div data-stage></div>';

/**
 * The cards on a stage of their own, with what the content player would
 * hand over; `s` holds what a test changes.
 */
function mount( state, markup ) {
	document.body.innerHTML = undefined === markup ? TEMPLATES : markup;
	const stage = document.querySelector( '[data-stage]' );
	const s = Object.assign( { shown: { token: 1 }, figures: null, dots: { media: true, posts: true }, now: 1_000_000_000_000, day: '2026-05-20', time: '10:00', decode: Promise.resolve() }, state || {} );
	const timers = { item: null, tick: null };
	const placed = [];
	const env = {
		doc: document,
		win: window,
		timers,
		advance: vi.fn(),
		revoke: vi.fn(),
		fromTemplate: ( template ) => template.content.firstElementChild.cloneNode( true ),
		inset: vi.fn(),
		place: vi.fn( ( el, url ) => {
			placed.push( url );
			stage.replaceChildren( el );
		} ),
		now: () => ( { day: s.day, time: s.time } ),
		siteNow: () => s.now,
		reach: vi.fn(),
		decoded: () => s.decode,
		fillDots: vi.fn( ( list ) => {
			list.textContent = '•';
			return s.dotsFilled;
		} ),
		dots: () => s.dots,
		shown: () => s.shown,
		figures: () => s.figures,
		qr: ( link ) => {
			const el = document.createElement( 'svg' );
			el.setAttribute( 'data-link', link );
			return el;
		},
	};
	return { s, env, timers, placed, stage, cards: create( env ), card: () => stage.firstElementChild };
}

afterEach( () => {
	vi.useRealTimers();
	document.body.innerHTML = '';
} );

describe( 'a post card (#100, #748)', () => {
	it( 'fills each part from the card, drops the empty ones, and moves on after its time', () => {
		vi.useFakeTimers();
		const { cards, env, card, placed } = mount( { dotsFilled: true } );
		cards.post( { title: 'Entry', card: { title: 'News', excerpt: 'Short', date: 'May 20', link: 'https://example.test/p' } }, '', 5000 );
		const el = card();
		expect( el.querySelector( '[data-wc-post="title"]' ).textContent ).toBe( 'News' );
		expect( el.querySelector( '[data-wc-post="excerpt"]' ).textContent ).toBe( 'Short' );
		expect( el.querySelector( '[data-wc-post="category"]' ) ).toBeNull();
		expect( el.querySelector( '[data-wc-post="address"]' ) ).toBeNull();
		// A date alone keeps the meta line.
		expect( el.querySelector( '[data-wc-post="meta"]' ) ).not.toBeNull();
		expect( el.querySelector( '[data-wc-post="qr"] [data-link]' ).getAttribute( 'data-link' ) ).toBe( 'https://example.test/p' );
		expect( el.querySelector( '[data-wc-post="dots"]' ).textContent ).toBe( '•' );
		expect( el.querySelector( '[data-wc-post="image"]' ) ).toBeNull();
		expect( el.classList.contains( 'is-text' ) ).toBe( true );
		expect( placed ).toEqual( [ '' ] );
		expect( env.inset ).toHaveBeenCalled();
		vi.advanceTimersByTime( 4999 );
		expect( env.advance ).not.toHaveBeenCalled();
		vi.advanceTimersByTime( 1 );
		expect( env.advance ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'takes the entry\'s title, drops the meta line, the code and the dots it cannot fill', () => {
		const { cards, card } = mount( { dots: { media: true, posts: false }, dotsFilled: true } );
		cards.post( { title: 'Entry', card: {} }, '', 5000 );
		const el = card();
		expect( el.querySelector( '[data-wc-post="title"]' ).textContent ).toBe( 'Entry' );
		expect( el.querySelector( '[data-wc-post="meta"]' ) ).toBeNull();
		expect( el.querySelector( '[data-wc-post="qr"]' ) ).toBeNull();
		expect( el.querySelector( '[data-wc-post="dots"]' ) ).toBeNull();
	} );

	it( 'drops the dots when the show has none to fill', () => {
		const { cards, card } = mount( { dotsFilled: false } );
		cards.post( { title: 'Entry' }, '', 5000 );
		expect( card().querySelector( '[data-wc-post="dots"]' ) ).toBeNull();
	} );

	it( 'places a card with an image once it is decoded, over it when the entry says so', async () => {
		const { cards, card, env, placed } = mount();
		cards.post( { title: 'Entry', style: 'over' }, 'blob:one', 5000 );
		expect( placed ).toEqual( [] );
		expect( env.reach ).toHaveBeenCalledWith( 'decode', { token: 1 } );
		await Promise.resolve();
		await Promise.resolve();
		expect( placed ).toEqual( [ 'blob:one' ] );
		expect( card().querySelector( '[data-wc-post="image"] img' ).getAttribute( 'src' ) ).toBe( 'blob:one' );
		expect( card().classList.contains( 'is-overlay' ) ).toBe( true );
		expect( card().classList.contains( 'is-text' ) ).toBe( false );
	} );

	it( 'keeps the text beside an image unless the entry lays it over', async () => {
		const { cards, card } = mount();
		cards.post( { title: 'Entry' }, 'blob:one', 5000 );
		await Promise.resolve();
		await Promise.resolve();
		expect( card().classList.contains( 'is-overlay' ) ).toBe( false );
	} );

	it( 'drops a card the show moved past while its image decoded', async () => {
		const { cards, env, s, placed } = mount();
		cards.post( { title: 'Entry' }, 'blob:one', 5000 );
		s.shown = { token: 2 };
		await Promise.resolve();
		await Promise.resolve();
		expect( placed ).toEqual( [] );
		expect( env.revoke ).toHaveBeenCalledWith( 'blob:one' );
	} );

	it( 'drops a card whose show ended while its image decoded', async () => {
		const { cards, env, s, placed } = mount();
		cards.post( { title: 'Entry' }, 'blob:one', 5000 );
		s.shown = null;
		await Promise.resolve();
		await Promise.resolve();
		expect( placed ).toEqual( [] );
		expect( env.revoke ).toHaveBeenCalledWith( 'blob:one' );
	} );

	it( 'moves on at once, freeing the image, on a page without its template', () => {
		vi.useFakeTimers();
		const { cards, env } = mount( {}, '<div data-stage></div>' );
		cards.post( { title: 'Entry' }, 'blob:one', 5000 );
		expect( env.revoke ).toHaveBeenCalledWith( 'blob:one' );
		vi.advanceTimersByTime( 0 );
		expect( env.advance ).toHaveBeenCalledTimes( 1 );
	} );
} );

describe( 'a layout\'s own card (#777)', () => {
	const OWN = '<template data-waitcast-text data-waitcast-for="tall"><aside class="own"><h2 data-wc-text="title"></h2><p data-wc-text="text"></p></aside></template>';

	it( 'takes the card the panel\'s layout brings, the built-in one for every other layout', () => {
		const { cards, card } = mount( {}, OWN + TEMPLATES + '<div class="wc-panel" data-wc-layout="tall"></div>' );
		cards.text( { card: { title: 'Hello', text: 'World' } }, '', 5000 );
		expect( card().classList.contains( 'own' ) ).toBe( true );

		document.querySelector( '[data-wc-layout]' ).setAttribute( 'data-wc-layout', 'a' );
		cards.text( { card: { title: 'Hello', text: 'World' } }, '', 5000 );
		expect( card().tagName ).toBe( 'SECTION' );
	} );

	it( 'never takes another layout\'s card for the built-in one', () => {
		const { cards, card } = mount( {}, OWN + TEMPLATES );
		cards.text( { card: { title: 'Hello', text: 'World' } }, '', 5000 );
		expect( card().tagName ).toBe( 'SECTION' );
	} );
} );

describe( 'a figures card (#186, #748)', () => {
	it( 'shows the served count and the mean wait, under the entry\'s title', () => {
		vi.useFakeTimers();
		const { cards, card, env } = mount( { figures: { served: 12, wait: 7 } } );
		cards.figures( { title: 'So far' }, 3000 );
		expect( card().querySelector( '[data-wc-figures="title"]' ).textContent ).toBe( 'So far' );
		expect( card().querySelector( '[data-wc-figures="served"]' ).textContent ).toBe( '12' );
		expect( card().querySelector( '[data-wc-figures="wait"]' ).textContent ).toBe( '7' );
		expect( card().querySelector( '[data-wc-figures="wait-block"]' ).hidden ).toBe( false );
		vi.advanceTimersByTime( 3000 );
		expect( env.advance ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'keeps the default title, and hides the wait without a mean', () => {
		const { cards, card } = mount( { figures: { served: 3, wait: null } } );
		cards.figures( {}, 3000 );
		expect( card().querySelector( '[data-wc-figures="title"]' ).textContent ).toBe( 'Today' );
		expect( card().querySelector( '[data-wc-figures="wait"]' ).textContent ).toBe( '' );
		expect( card().querySelector( '[data-wc-figures="wait-block"]' ).hidden ).toBe( true );
	} );

	it( 'fills a card on screen again with new numbers, and zero without any', () => {
		const { cards, card, s } = mount( { figures: { served: 3, wait: 0 } } );
		cards.figures( {}, 3000 );
		expect( card().querySelector( '[data-wc-figures="wait"]' ).textContent ).toBe( '0' );
		s.figures = null;
		cards.fillFigures( card() );
		expect( card().querySelector( '[data-wc-figures="served"]' ).textContent ).toBe( '0' );
		expect( card().querySelector( '[data-wc-figures="wait-block"]' ).hidden ).toBe( true );
	} );

	it( 'moves on at once on a page without its template', () => {
		vi.useFakeTimers();
		const { cards, env } = mount( {}, '<div data-stage></div>' );
		cards.figures( {}, 3000 );
		vi.advanceTimersByTime( 0 );
		expect( env.advance ).toHaveBeenCalledTimes( 1 );
	} );
} );

describe( 'a text card (#475, #748)', () => {
	it( 'shows its title and text, and hides an empty text', () => {
		vi.useFakeTimers();
		const { cards, card, env } = mount();
		cards.text( { title: 'Notice', text: 'Closed at noon' }, 2000 );
		expect( card().querySelector( '[data-wc-text="title"]' ).textContent ).toBe( 'Notice' );
		expect( card().querySelector( '[data-wc-text="text"]' ).hidden ).toBe( false );
		cards.text( { title: 'Notice' }, 2000 );
		expect( card().querySelector( '[data-wc-text="text"]' ).hidden ).toBe( true );
		vi.advanceTimersByTime( 2000 );
		expect( env.advance ).toHaveBeenCalled();
	} );

	it( 'moves on at once on a page without its template', () => {
		vi.useFakeTimers();
		const { cards, env } = mount( {}, '<div data-stage></div>' );
		cards.text( { title: 'Notice' }, 2000 );
		vi.advanceTimersByTime( 0 );
		expect( env.advance ).toHaveBeenCalledTimes( 1 );
	} );
} );

describe( 'a countdown card (#196, #748)', () => {
	const countdown = ( target, extra ) => Object.assign( { title: 'Fair', countdown: { target, text: 'Opens', show: 'dhms' } }, extra || {} );

	it( 'counts every second on the site\'s clock, two digits after the first part', () => {
		vi.useFakeTimers();
		const { cards, card, s, timers } = mount();
		cards.countdown( countdown( s.now / 1000 + 90061 ), 60000, '' );
		const parts = () => [ ...card().querySelectorAll( '.wc-countdown-part' ) ].map( ( li ) => li.textContent );
		expect( parts() ).toEqual( [ '1day', '01hour', '01minute', '01second' ] );
		expect( card().querySelector( '[data-wc-countdown="text"]' ).hidden ).toBe( false );
		s.now += 2000;
		vi.advanceTimersByTime( 1000 );
		expect( parts() ).toEqual( [ '1day', '01hour', '00minutes', '59seconds' ] );
		expect( timers.tick ).not.toBeNull();
	} );

	it( 'moves on when the count reaches zero, and never draws a count already over', () => {
		vi.useFakeTimers();
		const { cards, env, s, placed } = mount();
		const entry = countdown( s.now / 1000 + 2 );
		cards.countdown( entry, 60000, '' );
		expect( placed ).toEqual( [ '' ] );
		s.now += 2000;
		vi.advanceTimersByTime( 1000 );
		expect( env.advance ).toHaveBeenCalledTimes( 1 );
		expect( cards.left( entry ) ).toBe( 0 );
	} );

	it( 'leaves a count over before it is drawn off the stage, freeing its background', async () => {
		const m = mount();
		m.env.advance.mockImplementation( () => {
			m.s.shown = { token: 2 };
		} );
		m.cards.countdown( countdown( m.s.now / 1000 - 1, { countdown: { target: m.s.now / 1000 - 1, show: 'd' } } ), 60000, 'blob:bg' );
		await Promise.resolve();
		await Promise.resolve();
		expect( m.env.advance ).toHaveBeenCalled();
		expect( m.placed ).toEqual( [] );
		expect( m.env.revoke ).toHaveBeenCalledWith( 'blob:bg' );
	} );

	it( 'draws its background under the count and hides an empty text', async () => {
		const { cards, card, s } = mount();
		cards.countdown( countdown( s.now / 1000 + 100, { countdown: { target: s.now / 1000 + 100, show: 'hms' } } ), 60000, 'blob:bg' );
		await Promise.resolve();
		await Promise.resolve();
		expect( card().classList.contains( 'has-image' ) ).toBe( true );
		expect( card().firstElementChild.getAttribute( 'src' ) ).toBe( 'blob:bg' );
		expect( card().querySelector( '[data-wc-countdown="text"]' ).hidden ).toBe( true );
	} );

	it( 'moves on at once, freeing its background, on a page without its template', () => {
		vi.useFakeTimers();
		const { cards, env, s } = mount( {}, '<div data-stage></div>' );
		cards.countdown( countdown( s.now / 1000 + 100 ), 60000, 'blob:bg' );
		expect( env.revoke ).toHaveBeenCalledWith( 'blob:bg' );
		vi.advanceTimersByTime( 0 );
		expect( env.advance ).toHaveBeenCalledTimes( 1 );
	} );
} );

describe( 'an agenda card (#477, #748)', () => {
	const event = ( id, extra ) => Object.assign( { title: 'Event ' + id, last: '2026-05-20', spans: { '2026-05-20': [ '09:00', '18:00' ] }, time: '09:00', strip: 'Today', strip_now: 'Now' }, extra || {} );

	it( 'groups the events by day, marks the one on now, and draws its audiences', () => {
		const { cards, card } = mount();
		cards.agenda( {
			title: 'This week',
			agenda: {
				subtitle: 'Main hall',
				days: { '2026-05-20': 'Wednesday', '2026-05-21': 'Thursday' },
				events: [
					event( 1, { day: '2026-05-20', until: '18:00', space: 'Room 1', audiences: [ { name: 'Staff', color: '#ff0000' }, { name: 'Plain', color: 'bad' } ], more: '+2' } ),
					event( 2, { day: '2026-05-21', last: '2026-05-21', spans: { '2026-05-21': [ '09:00', '10:00' ] } } ),
				],
			},
		}, 5000 );
		const el = card();
		expect( el.querySelector( '[data-wc-agenda="title"]' ).textContent ).toBe( 'This week' );
		expect( el.querySelector( '[data-wc-agenda="subtitle"]' ).hidden ).toBe( false );
		expect( [ ...el.querySelectorAll( '.wc-agenda-day' ) ].map( ( h ) => h.textContent ) ).toEqual( [ 'Wednesday', 'Thursday' ] );
		const first = el.querySelector( '.wc-agenda-item' );
		expect( first.classList.contains( 'is-now' ) ).toBe( true );
		expect( first.querySelector( '.wc-agenda-when' ).textContent ).toBe( 'Now' );
		expect( first.querySelector( '.wc-agenda-now' ).textContent ).toBe( 'Now' );
		expect( first.querySelector( '.wc-agenda-time small' ).textContent ).toBe( '18:00' );
		expect( first.querySelector( '.wc-agenda-place' ).textContent ).toBe( 'Room 1' );
		const chips = first.querySelectorAll( '.wc-agenda-chip' );
		expect( chips[ 0 ].style.getPropertyValue( '--wc-agenda-dot' ) ).toBe( '#ff0000' );
		expect( chips[ 1 ].style.getPropertyValue( '--wc-agenda-dot' ) ).toBe( '' );
		expect( chips[ 2 ].classList.contains( 'is-count' ) ).toBe( true );
		const second = el.querySelectorAll( '.wc-agenda-item' )[ 1 ];
		expect( second.classList.contains( 'is-now' ) ).toBe( false );
		expect( second.querySelector( '.wc-agenda-meta' ) ).toBeNull();
		expect( second.querySelector( '.wc-agenda-now' ) ).toBeNull();
	} );

	it( 'shows the first three side by side only', () => {
		const { cards, card } = mount();
		const events = [ 1, 2, 3, 4 ].map( ( id ) => event( id, { day: '2026-05-20' } ) );
		cards.agenda( { title: 'A', agenda: { days: {}, events } }, 5000 );
		expect( [ ...card().querySelectorAll( '.wc-agenda-item' ) ].map( ( li ) => li.classList.contains( 'is-beyond' ) ) ).toEqual( [ false, false, false, true ] );
	} );

	it( 'drops whole events from the end until the rest fit, and a day left empty', () => {
		const { card, env } = mount();
		let height = 400;
		// jsdom lays out nothing: the body's heights follow the events it holds.
		const fromTemplate = env.fromTemplate;
		env.fromTemplate = ( template ) => {
			const el = fromTemplate( template );
			const body = el.querySelector( '[data-wc-agenda="body"]' );
			if ( body ) {
				Object.defineProperty( body, 'scrollHeight', { get: () => height * body.querySelectorAll( '.wc-agenda-item' ).length / 4 } );
				Object.defineProperty( body, 'clientHeight', { get: () => 200 } );
			}
			return el;
		};
		const cards = create( env );
		const events = [
			event( 1, { day: '2026-05-20' } ),
			event( 2, { day: '2026-05-20' } ),
			event( 3, { day: '2026-05-21', last: '2026-05-21' } ),
			event( 4, { day: '2026-05-21', last: '2026-05-21' } ),
		];
		cards.agenda( { title: 'A', agenda: { days: { '2026-05-20': 'Wed', '2026-05-21': 'Thu' }, events } }, 5000 );
		expect( card().querySelectorAll( '.wc-agenda-item' ).length ).toBe( 2 );
		expect( [ ...card().querySelectorAll( '.wc-agenda-day' ) ].map( ( h ) => h.textContent ) ).toEqual( [ 'Wed' ] );
		// The first event stays, however tall it is.
		height = 10000;
		cards.agenda( { title: 'A', agenda: { days: {}, events } }, 5000 );
		expect( card().querySelectorAll( '.wc-agenda-item' ).length ).toBe( 1 );
	} );

	it( 'hides an empty subtitle, and moves on at once with no event left or no template', () => {
		vi.useFakeTimers();
		const { cards, card, env } = mount();
		cards.agenda( { title: 'A', agenda: { events: [ event( 1, { day: '2026-05-20' } ) ] } }, 5000 );
		expect( card().querySelector( '[data-wc-agenda="subtitle"]' ).hidden ).toBe( true );
		cards.agenda( { title: 'A', agenda: { events: [ event( 1, { last: '2026-05-19' } ) ] } }, 5000 );
		vi.advanceTimersByTime( 0 );
		expect( env.advance ).toHaveBeenCalledTimes( 1 );
		const bare = mount( {}, '<div data-stage></div>' );
		bare.cards.agenda( { title: 'A', agenda: { events: [ event( 1, { day: '2026-05-20' } ) ] } }, 5000 );
		vi.advanceTimersByTime( 0 );
		expect( bare.env.advance ).toHaveBeenCalledTimes( 1 );
	} );
} );

describe( 'what a moment shows (#748)', () => {
	it( 'is the same reading the content player exports', () => {
		const Content = require( '../../assets/js/panel-content.js' );
		expect( Content.agendaEvents ).toBe( agendaEvents );
		expect( Content.countdownParts ).toBe( countdownParts );
	} );
} );

describe( 'in the browser (#748)', () => {
	it( 'is `WaitCast.cards`, beside what was there, reading the page\'s colours', () => {
		const file = path.resolve( __dirname, '../../assets/js/panel-cards.js' );
		const sandbox = { window: { WaitCast: { color: require( '../../assets/js/color.js' ), other: 1 } } };
		vm.runInNewContext( readFileSync( file, 'utf8' ), sandbox, { filename: file } );
		expect( sandbox.window.WaitCast.other ).toBe( 1 );
		expect( Object.keys( sandbox.window.WaitCast.cards ) ).toEqual( [ 'create', 'agendaEvents', 'countdownParts' ] );
	} );
} );
