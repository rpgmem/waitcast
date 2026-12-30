import { describe, it, expect, beforeEach, afterEach, vi, onTestFinished } from 'vitest';
import { createRequire } from 'node:module';
import { readFileSync } from 'node:fs';
import { runInThisContext } from 'node:vm';
import { Blob as NodeBlob } from 'node:buffer';

const require = createRequire( import.meta.url );
const { lastHour, LAST_HOUR } = require( '../../assets/js/device.js' );
const path = require.resolve( '../../assets/js/panel-content.js' );
const {
	createContent,
	keyOf,
	syncSound,
	SYNC_PERIOD,
	SYNC_DRIFT,
	SYNC_CHECK,
	countdownParts,
	pick,
	fit,
	files,
	MANIFEST_EVERY,
	IDLE_CHECK,
	VIDEO_SLACK,
	VIDEO_WAIT,
	MUSIC_HOLD,
	SAMPLE_SECONDS,
	SAMPLE_WAIT,
	REFERENCE_SECONDS,
	REFERENCE_PEAK,
	PREPARE_AHEAD,
	MUSIC_FADE_STEP,
	CONTENT_VOLUME,
	contentVolume,
	fadeFor,
	MANIFEST_KEY,
	typeFits,
	matches,
	declared,
	REJECT_AFTER,
	STALL_AFTER,
	GAIN_HEADER,
	METHOD_HEADER,
	MAKEUP_HEADER,
	agendaEvents,
} = require( path );
const Signals = require( '../../assets/js/signal.js' );
const Ticker = require( '../../assets/js/panel-ticker.js' );
const Cards = require( '../../assets/js/panel-cards.js' );
const Music = require( '../../assets/js/panel-music.js' );
const Plan = require( '../../assets/js/panel-plan.js' );
const { TIMEOUT: SIGNAL_TIMEOUT } = Signals;
// The shared measurement (#318), which the player reads from WaitCast.loudness.
const normal = require( '../../assets/js/loudness.js' );
const { loudness, truePeak, gainFor, parseGain, parseMakeup, compressor, measure, GAIN_MAX, GAIN_TARGET, CEILING, METHOD, COMPRESSOR, MAKEUP_MIN, MAKEUP_MAX, MEASURE_RATE } = normal;

// Each file's size by URL, as the manifest gives it, so a fake download
// answers with the length and type the panel checks (#243). Every test
// starts from the responsive sources alone (#781): a size another test
// recorded never answers for this one.
const SIZES = new Map();

/**
 * Empties the sizes but the responsive sources', before each test (#781).
 */
function resetSizes() {
	SIZES.clear();
	SOURCES.forEach( ( source ) => SIZES.set( source.url, source.bytes ) );
}

function typeOf( url ) {
	if ( /\.mp4(\?|$)/.test( url ) ) {
		return 'video/mp4';
	}
	return /\.mp3(\?|$)/.test( url ) ? 'audio/mpeg' : 'image/jpeg';
}

/**
 * A download as a server answers it: status 200 with the file's length
 * and type, or what `extra` says instead.
 */
function served( url, extra ) {
	const headers = new Headers( { 'Content-Type': typeOf( url ), 'Content-Length': String( SIZES.has( url ) ? SIZES.get( url ) : 100 ) } );
	Object.entries( ( extra || {} ).headers || {} ).forEach( ( [ name, value ] ) => ( null === value ? headers.delete( name ) : headers.set( name, value ) ) );
	return Object.assign( { ok: true, status: 200, statusText: 'OK' }, extra || {}, { headers } );
}

// 10:00 on 2026-12-07 in São Paulo.
const NOW = new Date( '2026-12-07T13:00:00Z' );

function entry( id, kind, extra ) {
	const made = Object.assign( {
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
	// The entry built last says the size, as a manifest would (#781).
	if ( made.url ) {
		SIZES.set( made.url, made.bytes );
	}
	return made;
}

/**
 * A health report of the content player, with the default limit.
 *
 * @param {number}  bytes   The bytes cached.
 * @param {number}  pending The files still to download.
 * @param {?Object} extra   Other fields.
 * @return {Object} The report.
 */
function reported( bytes, pending, extra ) {
	return Object.assign( { cache_bytes: bytes, cache_limit: 1000, pending_items: pending, excluded_items: 0, short_bytes: 0, rejected_items: 0, stream_failures: 0 }, extra || {} );
}

function manifest( extra ) {
	return Object.assign( {
		day: '2026-12-07',
		items: [ entry( 1, 'image' ), entry( 2, 'video' ), entry( 3, 'page', { url: 'https://news.test/', bytes: 0, seconds: 30 } ) ],
		music: [ entry( 4, 'music', { seconds: 180 } ), entry( 5, 'music', { seconds: 200 } ) ],
		bytes: 400,
		limit: 1000,
		over_limit: false,
	}, extra || {} );
}

/**
 * Cache Storage held in a Map, keyed by the request URL.
 */
function fakeCaches() {
	const store = new Map();
	const cache = {
		keys: async () => Array.from( store.keys() ).map( ( url ) => ( { url } ) ),
		delete: async ( request ) => store.delete( request.url ),
		put: async ( key, response ) => {
			store.set( 'string' === typeof key ? key : key.url, response );
		},
		match: async ( key ) => {
			const url = 'string' === typeof key ? key : key.url;
			if ( ! store.has( url ) ) {
				return undefined;
			}
			const kept = store.get( url );
			// A body Node can read (#284) is handed back as it was stored.
			return kept instanceof Response || kept.readable ? kept : { headers: kept.headers || new Headers(), blob: async () => new Blob( [ url ] ) };
		},
	};
	return { store, api: { open: vi.fn( async () => cache ) } };
}

class FakeAudio {
	constructor() {
		this.listeners = {};
		this.paused = true;
		this.src = '';
		this.volume = 1;
		this.duration = NaN;
		this.currentTime = 0;
		FakeAudio.last = this;
	}

	addEventListener( name, fn ) {
		this.listeners[ name ] = fn;
	}

	emit( name ) {
		this.listeners[ name ]();
	}

	play() {
		if ( FakeAudio.blocked ) {
			return Promise.reject( new Error( 'NotAllowedError' ) );
		}
		this.paused = false;
		return Promise.resolve();
	}

	pause() {
		this.paused = true;
	}

	removeAttribute( name ) {
		this[ name ] = '';
	}

	load() {
		this.loads = ( this.loads || 0 ) + 1;
	}
}

let urls = 0;

function win( caches ) {
	return {
		WaitCast: { loudness: normal },
		document,
		localStorage: window.localStorage,
		caches: caches ? caches.api : undefined,
		Response,
		Headers,
		setTimeout: ( fn, ms ) => setTimeout( fn, ms ),
		clearTimeout: ( id ) => clearTimeout( id ),
		setInterval: ( fn, ms ) => setInterval( fn, ms ),
		clearInterval: ( id ) => clearInterval( id ),
		URL: {
			createObjectURL: vi.fn( () => 'blob:wc-' + ( ++urls ) ),
			revokeObjectURL: vi.fn(),
		},
		Audio: FakeAudio,
		CustomEvent: window.CustomEvent,
	};
}

function answer( data, status, etag ) {
	return Promise.resolve( {
		ok: 200 === ( status || 200 ),
		status: status || 200,
		data: data || null,
		headers: new Headers( etag ? { ETag: etag } : {} ),
	} );
}

function setup( options ) {
	const opts = options || {};
	const caches = false === opts.caches ? null : fakeCaches();
	const env = win( caches );
	const device = { request: vi.fn( opts.request || ( () => answer( manifest(), 200, '"e1"' ) ) ), token: () => 'tok-1' };
	if ( undefined !== opts.offset ) {
		device.now = () => Date.now() + opts.offset;
	}
	const fetch = vi.fn( opts.fetch || ( async ( url ) => served( url ) ) );
	const content = createContent( { window: env, config: { timezone: 'America/Sao_Paulo', volume: opts.volume, stream: opts.streamVolume, hls: opts.hls }, device, fetch, qr: opts.qr, random: opts.random, plays: opts.plays, stream: opts.stream } );
	const media = document.createElement( 'div' );
	media.hidden = true;
	const playlist = document.createElement( 'div' );
	playlist.hidden = true;
	content.attach( { media, playlist, dots: opts.dots } );
	return { content, caches, env, device, fetch, media, playlist };
}

async function flush() {
	await vi.advanceTimersByTimeAsync( 0 );
}

beforeEach( () => {
	resetSizes();
	vi.useFakeTimers();
	vi.setSystemTime( NOW );
	window.localStorage.clear();
	FakeAudio.blocked = false;
	FakeAudio.last = null;
} );

afterEach( () => {
	vi.useRealTimers();
} );

describe( 'helpers', () => {
	it( 'checks a download\'s type against its kind (#243)', () => {
		expect( typeFits( 'video', 'video/mp4' ) ).toBe( true );
		expect( typeFits( 'video', 'image/jpeg' ) ).toBe( false );
		expect( typeFits( 'music', 'audio/mpeg' ) ).toBe( true );
		expect( typeFits( 'music', 'video/mp4' ) ).toBe( true, 'An audio file may come as video/mp4.' );
		expect( typeFits( 'image', 'IMAGE/PNG; charset=binary' ) ).toBe( true );
		expect( typeFits( 'image', 'image/svg+xml' ) ).toBe( true );
		expect( typeFits( 'post', 'image/webp' ) ).toBe( true );
		expect( typeFits( 'image', '' ) ).toBe( true, 'No type passes.' );
		expect( typeFits( 'video', 'application/octet-stream' ) ).toBe( true );
		[ 'text/html', 'text/plain', 'application/json', 'application/xhtml+xml', 'application/xml' ].forEach( ( type ) => {
			expect( typeFits( 'image', type ) ).toBe( false, type );
		} );
	} );

	it( 'checks a download\'s size against its entry, when both are known (#243)', () => {
		const video = { kind: 'video', bytes: 100 };
		expect( matches( video, 'video/mp4', 100 ) ).toBe( true );
		expect( matches( video, 'video/mp4', 99 ) ).toBe( false );
		expect( matches( video, 'video/mp4', null ) ).toBe( true );
		expect( matches( { kind: 'video', bytes: 0 }, 'video/mp4', 5 ) ).toBe( true );
		expect( matches( video, 'text/html', 100 ) ).toBe( false );
		expect( matches( { kind: 'image', bytes: 100 }, 'image/webp', 40 ) ).toBe( true, 'An optimizer may serve an image smaller.' );
		expect( matches( { kind: 'music', bytes: 100 }, 'audio/mpeg', 40 ) ).toBe( false );
		expect( declared( new Headers( { 'Content-Length': '42' } ) ) ).toBe( 42 );
		expect( declared( new Headers() ) ).toBe( null );
		expect( declared( new Headers( { 'Content-Length': '42', 'Content-Encoding': 'gzip' } ) ) ).toBe( null );
		expect( declared( new Headers( { 'Content-Length': '42', 'Content-Encoding': 'identity' } ) ) ).toBe( 42 );
		expect( declared( new Headers( { 'Content-Length': 'x' } ) ) ).toBe( null );
	} );

	it( 'keys a file by its address and version', () => {
		expect( keyOf( { url: 'https://a.test/x.jpg', version: 'abc' } ) ).toBe( 'https://a.test/x.jpg?waitcast-v=abc' );
		expect( keyOf( { url: 'https://a.test/x.jpg?s=1', version: 'a b' } ) ).toBe( 'https://a.test/x.jpg?s=1&waitcast-v=a%20b' );
	} );

	it( 'leaves pages out of the files and marks what passes the limit, in order', () => {
		const list = files( manifest( { limit: 250 } ) );
		expect( list.map( ( f ) => f.entry.id ) ).toEqual( [ 1, 2, 4, 5 ] );
		expect( list.map( ( f ) => f.fits ) ).toEqual( [ true, true, false, false ] );
		expect( files( manifest( { limit: 0 } ) ).every( ( f ) => f.fits ) ).toBe( true );
	} );
} );

const SOURCES = [
	{ url: 'https://site.test/u/p-768x432.jpg', width: 768, height: 432, bytes: 60 },
	{ url: 'https://site.test/u/p-1536x864.jpg', width: 1536, height: 864, bytes: 200 },
	{ url: 'https://site.test/u/p-scaled.jpg', width: 2560, height: 1440, bytes: 500 },
];

function sized( el, width, height ) {
	el.getBoundingClientRect = () => ( { width, height } );
	return el;
}

// The fake server's sizes belong to the test that built them (#781): each
// entry says its own size, and none outlives its test. In this order, which
// the shuffle keeps, the last test fails when the sizes are not emptied, and
// the second when an earlier entry's size wins over the one built last.
describe( 'the sizes the fake server answers with', { shuffle: false }, () => {
	const url = 'https://site.test/wp-content/uploads/781.jpg';
	const length = () => served( url ).headers.get( 'Content-Length' );

	it( 'answers with the size of the entry built for the address', () => {
		entry( 781, 'image', { bytes: 300 } );
		expect( length() ).toBe( '300' );
	} );

	it( 'answers with this test\'s size, never an earlier test\'s', () => {
		entry( 781, 'image', { bytes: 50 } );
		expect( length() ).toBe( '50' );
		// An entry built again with new bytes, as a changed manifest does.
		entry( 781, 'image', { bytes: 70 } );
		expect( length() ).toBe( '70' );
	} );

	it( 'starts each test without the sizes another one recorded', () => {
		expect( length() ).toBe( '100' );
		expect( served( SOURCES[ 0 ].url ).headers.get( 'Content-Length' ) ).toBe( '60', 'The responsive sources stay.' );
	} );
} );

describe( 'the version of an image', () => {
	const image = entry( 9, 'image', { url: SOURCES[ 2 ].url, bytes: 500, sources: SOURCES } );

	it( 'takes the narrowest version as wide as the image shows', () => {
		expect( pick( image, { width: 1280, height: 720 } ).url ).toBe( SOURCES[ 1 ].url );
		expect( pick( image, { width: 1280, height: 720 } ).bytes ).toBe( 200 );
		expect( pick( image, { width: 700, height: 2000 } ).url ).toBe( SOURCES[ 0 ].url );
		expect( pick( image, { width: 1536, height: 864 } ).url ).toBe( SOURCES[ 1 ].url );
	} );

	it( 'sizes a box taller than the picture by its width, and a wider one by its height', () => {
		// A standing panel: 1080 wide, the picture shown 1080 wide.
		expect( pick( image, { width: 1080, height: 1500 } ).url ).toBe( SOURCES[ 1 ].url );
		// A wide strip: 3000 by 400 shows the picture 711 wide.
		expect( pick( image, { width: 3000, height: 400 } ).url ).toBe( SOURCES[ 0 ].url );
	} );

	it( 'takes the widest when none covers the box', () => {
		expect( pick( image, { width: 3840, height: 2160 } ).url ).toBe( SOURCES[ 2 ].url );
	} );

	it( 'leaves an entry without sources, or an unknown box, as it is', () => {
		const video = entry( 2, 'video' );
		expect( pick( video, { width: 100, height: 100 } ) ).toBe( video );
		expect( pick( image, null ) ).toBe( image );
		expect( pick( image, { width: NaN, height: 10 } ) ).toBe( image );
		expect( pick( entry( 1, 'image', { sources: [] } ), { width: 10, height: 10 } ).url ).toContain( '1.jpg' );
	} );

	it( 'keeps a paused item\'s file last and in the version it will play (#1040)', () => {
		const list = files( manifest( { paused: [ entry( 6, 'image' ) ] } ) );
		expect( list.map( ( f ) => f.entry.id ) ).toEqual( [ 1, 2, 4, 5, 6 ] );
		const fitted = fit( manifest( { items: [], paused: [ image ] } ), { width: 800, height: 450 } );
		expect( fitted.paused[ 0 ].url ).toBe( SOURCES[ 1 ].url );
		expect( fit( { day: 'x' }, { width: 1, height: 1 } ).paused ).toEqual( [] );
	} );

	it( 'fits every item of a manifest and leaves the sent one untouched', () => {
		const sent = manifest( { items: [ image, entry( 2, 'video' ) ] } );
		const fitted = fit( sent, { width: 800, height: 450 } );
		expect( fitted.items[ 0 ].url ).toBe( SOURCES[ 1 ].url );
		expect( fitted.items[ 1 ] ).toBe( sent.items[ 1 ] );
		expect( sent.items[ 0 ].url ).toBe( SOURCES[ 2 ].url );
		expect( fit( { day: 'x' }, { width: 1, height: 1 } ).items ).toEqual( [] );
	} );

	it( 'downloads only the version for the content area at the screen\'s density, and another for a new layout', async () => {
		const image2 = entry( 9, 'image', { url: SOURCES[ 2 ].url, bytes: 500, sources: SOURCES } );
		const { content, env, fetch, caches } = setup( {
			request: () => answer( manifest( { items: [ image2 ], music: [] } ), 200, '"e1"' ),
		} );
		env.devicePixelRatio = 2;
		content.attach( { media: sized( document.createElement( 'div' ), 640, 360 ), playlist: null } );
		await content.start();
		await flush();
		expect( fetch.mock.calls.map( ( call ) => call[ 0 ] ) ).toEqual( [ SOURCES[ 1 ].url ] );
		expect( content.report() ).toEqual( reported( 200, 0 ) );

		content.attach( { media: sized( document.createElement( 'div' ), 1920, 1080 ), playlist: null } );
		await flush();
		expect( fetch.mock.calls.map( ( call ) => call[ 0 ] ) ).toEqual( [ SOURCES[ 1 ].url, SOURCES[ 2 ].url ] );
		expect( Array.from( caches.store.keys() ) ).toEqual( [ SOURCES[ 2 ].url + '?waitcast-v=v9' ] );

		// A stage of the same size chooses nothing new.
		content.attach( { media: sized( document.createElement( 'div' ), 1920, 1080 ), playlist: null } );
		await flush();
		expect( fetch ).toHaveBeenCalledTimes( 2 );
		content.stop();
	} );

	it( 'measures the window before the panel hands over its stage', async () => {
		const image2 = entry( 9, 'image', { url: SOURCES[ 2 ].url, bytes: 500, sources: SOURCES } );
		const caches = fakeCaches();
		const env = Object.assign( win( caches ), { innerWidth: 700, innerHeight: 400 } );
		const fetch = vi.fn( async ( url ) => served( url ) );
		const device = { request: vi.fn( () => answer( manifest( { items: [ image2 ], music: [] } ), 200, '"e1"' ) ) };
		const content = createContent( { window: env, config: { timezone: 'America/Sao_Paulo' }, device, fetch } );
		await content.start();
		expect( fetch.mock.calls[ 0 ][ 0 ] ).toBe( SOURCES[ 0 ].url );
		content.stop();
	} );
} );

// The browser's decode(): an image in a document with no window, as a
// template's content is, never loads, and its decode() never settles (#256).
const browserDecode = () => {
	HTMLImageElement.prototype.decode = function () {
		return this.ownerDocument === document ? Promise.resolve() : new Promise( () => {} );
	};
	onTestFinished( () => delete HTMLImageElement.prototype.decode );
};

const POST_TEMPLATE = '<template data-waitcast-post><article class="wc-post">'
	+ '<div class="wc-post-image" data-wc-post="image"></div><div class="wc-post-body">'
	+ '<p class="wc-post-meta" data-wc-post="meta"><span data-wc-post="category"></span><span data-wc-post="date"></span></p>'
	+ '<h2 data-wc-post="title"></h2><p data-wc-post="excerpt"></p>'
	+ '<div><div data-wc-post="qr"></div><div><strong>Open on your phone</strong><span data-wc-post="address"></span></div>'
	+ '<ol data-wc-post="dots"></ol></div></div></article></template>';

function postEntry( id, post, card, extra ) {
	return entry( id, 'post', Object.assign( {
		post,
		url: '',
		bytes: 0,
		seconds: 15,
		version: 'p' + post,
		title: 'Post ' + post,
		card: Object.assign( { title: 'Post ' + post, excerpt: 'A summary', date: null, category: null, link: 'https://esc.test/' + post, address: 'esc.test/' + post }, card || {} ),
	}, extra || {} ) );
}

describe( 'a post\'s card', () => {
	beforeEach( () => {
		document.body.innerHTML = POST_TEMPLATE;
	} );

	afterEach( () => {
		document.body.innerHTML = '';
	} );

	function qr( text ) {
		const svg = document.createElementNS( 'http://www.w3.org/2000/svg', 'svg' );
		svg.setAttribute( 'data-text', text );
		return svg;
	}

	it( 'draws the text, the code and a dot per post, and leaves out what the item does not show', async () => {
		const items = [
			postEntry( 7, 70, { date: '5 Dec 2026' } ),
			postEntry( 7, 71, { excerpt: null, category: 'News' } ),
		];
		const { content, media, fetch } = setup( { qr, request: () => answer( manifest( { items, music: [] } ), 200, '"e1"' ) } );
		await content.start();
		await flush();
		expect( fetch ).not.toHaveBeenCalled();
		const card = media.querySelector( '.wc-post' );
		expect( card.classList.contains( 'is-text' ) ).toBe( true );
		expect( media.querySelector( '[data-wc-post="image"]' ) ).toBe( null );
		expect( card.querySelector( '[data-wc-post="title"]' ).textContent ).toBe( 'Post 70' );
		expect( card.querySelector( '[data-wc-post="excerpt"]' ).textContent ).toBe( 'A summary' );
		expect( card.querySelector( '[data-wc-post="date"]' ).textContent ).toBe( '5 Dec 2026' );
		expect( card.querySelector( '[data-wc-post="category"]' ) ).toBe( null );
		expect( card.querySelector( '[data-wc-post="address"]' ).textContent ).toBe( 'esc.test/70' );
		expect( card.querySelector( 'svg' ).getAttribute( 'data-text' ) ).toBe( 'https://esc.test/70' );
		expect( Array.from( card.querySelectorAll( 'li' ) ).map( ( li ) => li.className ) ).toEqual( [ 'is-current', '' ] );
		expect( document.querySelector( 'template[data-waitcast-post]' ).content.querySelectorAll( 'li' ) ).toHaveLength( 0 );

		// The second post of the same item follows, not the first again.
		await vi.advanceTimersByTimeAsync( 15 * 1000 );
		const next = media.querySelector( '.wc-post' );
		expect( next.querySelector( '[data-wc-post="title"]' ).textContent ).toBe( 'Post 71' );
		expect( next.querySelector( '[data-wc-post="excerpt"]' ) ).toBe( null );
		expect( next.querySelector( '[data-wc-post="category"]' ).textContent ).toBe( 'News' );
		expect( Array.from( next.querySelectorAll( 'li' ) ).map( ( li ) => li.className ) ).toEqual( [ '', 'is-current' ] );
		await vi.advanceTimersByTimeAsync( 15 * 1000 );
		expect( media.querySelector( '[data-wc-post="title"]' ).textContent ).toBe( 'Post 70' );
		content.stop();
	} );

	it( 'skips a card that throws while it is drawn (#256)', async () => {
		let throws = true;
		const qr = ( text ) => {
			if ( throws ) {
				throw new Error( 'qr' );
			}
			const svg = document.createElementNS( 'http://www.w3.org/2000/svg', 'svg' );
			svg.setAttribute( 'data-text', text );
			return svg;
		};
		const items = [ postEntry( 7, 70 ), postEntry( 8, 80 ) ];
		const { content, media } = setup( { qr, request: () => answer( manifest( { items, music: [] } ) ) } );
		await content.start().catch( () => {} );
		await flush();
		expect( media.querySelector( '.wc-post' ) ).toBe( null );
		throws = false;
		await vi.advanceTimersByTimeAsync( STALL_AFTER );
		expect( media.querySelector( '[data-wc-post="title"]' ).textContent ).toBe( 'Post 80' );
		expect( content.report() ).toMatchObject( { stalled_items: 1, stall_step: 'show' } );
		content.stop();
	} );

	it( 'says where the screen sequence got to (#256)', async () => {
		const items = [ postEntry( 7, 70 ) ];
		const { content } = setup( { qr, request: () => answer( manifest( { items, music: [] } ), 200, '"e1"' ) } );
		await content.start();
		await flush();
		expect( content.state().step ).toMatchObject( { name: 'placed', item: 7, kind: 'post' } );
		expect( content.state().picked ).toMatchObject( { items: 1, playable: 1, rule: 1 } );
		content.quiet( true );
		content.advance();
		expect( content.state().step.name ).toBe( 'quiet' );
		content.stop();
		content.advance();
		expect( content.state().step.name ).toBe( 'stopped' );
	} );

	it( 'counts media and posts together, and each switch hides the dots only on its own kind', async () => {
		const items = [ entry( 1, 'image' ), postEntry( 7, 70 ), entry( 3, 'page', { url: 'https://news.test/', bytes: 0 } ) ];
		const marks = ( root ) => Array.from( root.querySelectorAll( 'li' ) ).map( ( li ) => li.className );
		const both = setup( { caches: false, request: () => answer( manifest( { items, music: [] } ), 200, '"e1"' ) } );
		await both.content.start();
		await flush();
		expect( marks( both.media.querySelector( '.wc-content-dots' ) ) ).toEqual( [ 'is-current', '', '' ] );
		await vi.advanceTimersByTimeAsync( 10 * 1000 );
		expect( both.media.querySelector( '.wc-content-dots' ) ).toBe( null );
		expect( marks( both.media.querySelector( '[data-wc-post="dots"]' ) ) ).toEqual( [ '', 'is-current', '' ] );
		await vi.advanceTimersByTimeAsync( 15 * 1000 );
		expect( marks( both.media.querySelector( '.wc-content-dots' ) ) ).toEqual( [ '', '', 'is-current' ] );
		both.content.stop();

		const noPosts = setup( { caches: false, dots: { media: true, posts: false }, request: () => answer( manifest( { items, music: [] } ), 200, '"e1"' ) } );
		await noPosts.content.start();
		await flush();
		expect( noPosts.media.querySelector( '.wc-content-dots' ) ).not.toBe( null );
		await vi.advanceTimersByTimeAsync( 10 * 1000 );
		expect( noPosts.media.querySelector( '[data-wc-post="dots"]' ) ).toBe( null );
		noPosts.content.stop();

		const noMedia = setup( { caches: false, dots: { media: false, posts: true }, request: () => answer( manifest( { items, music: [] } ), 200, '"e1"' ) } );
		await noMedia.content.start();
		await flush();
		expect( noMedia.media.querySelector( '.wc-content-dots' ) ).toBe( null );
		expect( noMedia.media.querySelector( 'img' ) ).not.toBe( null );
		await vi.advanceTimersByTimeAsync( 10 * 1000 );
		expect( marks( noMedia.media.querySelector( '[data-wc-post="dots"]' ) ) ).toEqual( [ '', 'is-current', '' ] );
		noMedia.content.stop();
	} );

	it( 'shows no dots on media when only one item plays', async () => {
		const { content, media } = setup( { caches: false, request: () => answer( manifest( { items: [ entry( 1, 'image' ) ], music: [] } ), 200, '"e1"' ) } );
		await content.start();
		await flush();
		expect( media.querySelector( 'img' ) ).not.toBe( null );
		expect( media.querySelector( '.wc-content-dots' ) ).toBe( null );
		content.stop();
	} );

	it( 'drops the meta line, the dots and the code when there is nothing for them', async () => {
		const { content, media } = setup( { request: () => answer( manifest( { items: [ postEntry( 7, 70, { card: undefined } ) ], music: [] } ), 200, '"e1"' ) } );
		await content.start();
		await flush();
		expect( media.querySelector( '[data-wc-post="meta"]' ) ).toBe( null );
		expect( media.querySelector( '[data-wc-post="dots"]' ) ).toBe( null );
		expect( media.querySelector( '[data-wc-post="qr"]' ) ).toBe( null );
		content.stop();
	} );

	it( 'shows the featured image from the cache, in the version that fits', async () => {
		const items = [ postEntry( 7, 70, {}, { url: SOURCES[ 2 ].url, bytes: 500, sources: SOURCES } ) ];
		const { content, media, env, fetch } = setup( { qr, request: () => answer( manifest( { items, music: [] } ), 200, '"e1"' ) } );
		env.devicePixelRatio = 1;
		content.attach( { media: sized( media, 700, 400 ), playlist: null } );
		await content.start();
		await flush();
		expect( fetch.mock.calls.map( ( call ) => call[ 0 ] ) ).toEqual( [ SOURCES[ 0 ].url ] );
		const card = media.querySelector( '.wc-post' );
		expect( card.classList.contains( 'is-text' ) ).toBe( false );
		expect( card.querySelector( '[data-wc-post="image"] img' ).src ).toMatch( /^blob:wc-/ );
		content.stop();
	} );

	it( 'draws a card with an image only once its image can be drawn', async () => {
		const items = [ entry( 1, 'image' ), postEntry( 7, 70, {}, { url: SOURCES[ 2 ].url, bytes: 500, sources: SOURCES } ) ];
		const { content, media } = setup( { qr, request: () => answer( manifest( { items, music: [] } ), 200, '"e1"' ) } );
		await content.start();
		await flush();
		const img = media.querySelector( 'img.wc-panel-image' );
		expect( img ).not.toBe( null );
		let release;
		HTMLImageElement.prototype.decode = () => new Promise( ( resolve ) => {
			release = resolve;
		} );
		await vi.advanceTimersByTimeAsync( 10 * 1000 );
		expect( media.querySelector( '.wc-post' ) ).toBe( null );
		expect( media.querySelector( 'img.wc-panel-image' ) ).toBe( img );
		release();
		await flush();
		expect( media.querySelector( '.wc-post [data-wc-post="image"] img' ) ).not.toBe( null );
		delete HTMLImageElement.prototype.decode;
		content.stop();
	} );

	it( 'lays a card over its picture only when the item asks and the card has one (#472)', async () => {
		const over = postEntry( 7, 70, {}, { url: SOURCES[ 2 ].url, bytes: 500, sources: SOURCES, style: 'over' } );
		const { content, media } = setup( { qr, request: () => answer( manifest( { items: [ over ], music: [] } ), 200, '"e1"' ) } );
		await content.start();
		await flush();
		const card = media.querySelector( '.wc-post' );
		expect( card.classList.contains( 'is-overlay' ) ).toBe( true );
		expect( card.querySelector( '[data-wc-post="image"] img' ) ).not.toBe( null );
		content.stop();

		window.localStorage.clear();
		const bare = setup( { qr, request: () => answer( manifest( { items: [ postEntry( 7, 71, {}, { style: 'over' } ) ], music: [] } ), 200, '"e2"' ) } );
		await bare.content.start();
		await flush();
		const plain = bare.media.querySelector( '.wc-post' );
		expect( plain.classList.contains( 'is-overlay' ) ).toBe( false, 'No picture, nothing to lie over.' );
		expect( plain.classList.contains( 'is-text' ) ).toBe( true );
		bare.content.stop();
	} );

	it( 'draws a card whose image belongs to the page, so it decodes (#256)', async () => {
		browserDecode();
		const items = [ postEntry( 7, 70, {}, { url: SOURCES[ 2 ].url, bytes: 500, sources: SOURCES } ) ];
		const { content, media } = setup( { qr, request: () => answer( manifest( { items, music: [] } ), 200, '"e1"' ) } );
		await content.start();
		await flush();
		const card = media.querySelector( '.wc-post' );
		expect( card ).not.toBe( null, 'An image left in the template\'s document stalls at decode.' );
		expect( card.ownerDocument ).toBe( document );
		expect( card.querySelector( '[data-wc-post="image"] img' ).ownerDocument ).toBe( document );
		expect( content.state().stuck ).toEqual( {} );
		content.stop();
	} );

	it( 'lays an image\'s text over it as text, fills the screen when asked, and lifts it above the dots (#176)', async () => {
		const items = [
			entry( 1, 'image', { fit: 'cover', caption: { title: '<b>Enrolment</b>', text: 'Until Friday.', place: 'top' } } ),
			entry( 2, 'image', { caption: { title: '', text: 'Closed on Monday.', place: 'nowhere' } } ),
			entry( 3, 'image', { caption: { title: '', text: '', place: 'top' } } ),
		];
		const { content, media } = setup( { caches: false, request: () => answer( manifest( { items, music: [] } ), 200, '"e1"' ) } );
		await content.start();
		await flush();
		expect( media.querySelector( 'img' ).className ).toBe( 'wc-panel-image is-cover' );
		const box = media.querySelector( '.wc-panel-caption' );
		expect( box.className ).toBe( 'wc-panel-caption is-top' );
		expect( box.querySelector( '.wc-panel-caption-title' ).textContent ).toBe( '<b>Enrolment</b>' );
		expect( box.querySelector( 'b' ) ).toBe( null );
		expect( box.querySelector( '.wc-panel-caption-text' ).textContent ).toBe( 'Until Friday.' );
		expect( media.classList.contains( 'has-dots' ) ).toBe( true );
		expect( box.nextElementSibling.className ).toBe( 'wc-content-dots' );

		await vi.advanceTimersByTimeAsync( 10 * 1000 );
		expect( media.querySelector( 'img' ).className ).toBe( 'wc-panel-image' );
		const second = media.querySelector( '.wc-panel-caption' );
		expect( second.className ).toBe( 'wc-panel-caption is-bottom' );
		expect( second.querySelector( '.wc-panel-caption-title' ) ).toBe( null );

		await vi.advanceTimersByTimeAsync( 10 * 1000 );
		expect( media.querySelector( '.wc-panel-caption' ) ).toBe( null );
		content.stop();

		window.localStorage.clear();
		const faded = setup( { caches: false, request: () => answer( manifest( { items: [ entry( 4, 'image', { caption: { title: 'Open', text: '', place: 'bottom', ground: 'fade' } } ) ], music: [] } ), 200, '"e2"' ) } );
		await faded.content.start();
		await flush();
		expect( faded.media.querySelector( '.wc-panel-caption' ).className ).toBe( 'wc-panel-caption is-bottom is-fade', 'A gradient in place of the band (#472).' );
		faded.content.stop();

		// Another panel, so the first one's kept list does not play first.
		window.localStorage.clear();
		const alone = setup( { caches: false, request: () => answer( manifest( { items: [ items[ 0 ] ], music: [] } ), 200, '"e1"' ) } );
		await alone.content.start();
		await flush();
		expect( alone.media.querySelector( '.wc-panel-caption' ) ).not.toBe( null );
		expect( alone.media.classList.contains( 'has-dots' ) ).toBe( false );
		alone.content.stop();
	} );

	it( 'keeps clear of the head and the band in layout C, and of nothing elsewhere', async () => {
		document.body.innerHTML = POST_TEMPLATE + '<div class="wc-panel-c"><div class="wc-panel-stage"><div data-m></div></div><header class="wc-panel-head"></header><div class="wc-panel-band"></div></div>';
		const layout = document.querySelector( '.wc-panel-c' );
		Object.defineProperty( layout.querySelector( '.wc-panel-head' ), 'offsetHeight', { value: 60 } );
		Object.defineProperty( layout.querySelector( '.wc-panel-band' ), 'offsetHeight', { value: 120 } );
		const media = layout.querySelector( '[data-m]' );
		const { content } = setup( { request: () => answer( manifest( { items: [ postEntry( 7, 70 ) ], music: [] } ), 200, '"e1"' ) } );
		content.attach( { media, playlist: null } );
		await content.start();
		await flush();
		expect( media.style.getPropertyValue( '--wc-post-top' ) ).toBe( '60px' );
		expect( media.style.getPropertyValue( '--wc-post-bottom' ) ).toBe( '120px' );
		content.stop();

		const plain = document.createElement( 'div' );
		const other = setup( { request: () => answer( manifest( { items: [ postEntry( 7, 70 ) ], music: [] } ), 200, '"e1"' ) } );
		other.content.attach( { media: plain, playlist: null } );
		await other.content.start();
		await flush();
		expect( plain.style.getPropertyValue( '--wc-post-top' ) ).toBe( '0px' );
		other.content.stop();
	} );

	it( 'moves on when the page has no card template', async () => {
		document.body.innerHTML = '';
		const items = [ postEntry( 7, 70 ), entry( 1, 'image' ) ];
		const { content, media } = setup( { request: () => answer( manifest( { items, music: [] } ), 200, '"e1"' ) } );
		await content.start();
		await flush();
		await flush();
		expect( media.querySelector( 'img.wc-panel-image' ) ).not.toBe( null );
		content.stop();
	} );

	it( 'leaves a post without an image out of the files', () => {
		expect( files( manifest( { items: [ postEntry( 7, 70 ) ], music: [] } ) ) ).toEqual( [] );
	} );
} );

describe( 'the manifest and the cache', () => {
	it( 'downloads every file in order and reports the cache', async () => {
		const { content, fetch, caches, device } = setup();
		await content.start();
		expect( device.request ).toHaveBeenCalledWith( 'panel/content', { headers: {} } );
		expect( fetch.mock.calls.map( ( call ) => call[ 0 ] ) ).toEqual( [
			'https://site.test/wp-content/uploads/1.jpg',
			'https://site.test/wp-content/uploads/2.mp4',
			'https://site.test/wp-content/uploads/4.mp3',
			'https://site.test/wp-content/uploads/5.mp3',
		] );
		expect( fetch.mock.calls[ 0 ][ 1 ] ).toEqual( { credentials: 'omit', cache: 'no-store' } );
		expect( caches.store.has( 'https://site.test/wp-content/uploads/1.jpg?waitcast-v=v1' ) ).toBe( true );
		expect( content.report() ).toEqual( reported( 400, 0 ) );
		expect( JSON.parse( window.localStorage.getItem( MANIFEST_KEY ) ).items ).toHaveLength( 3 );
		content.stop();
	} );

	it( 'downloads a panels-only file with the device\'s token, and never plays it from its address (#255)', async () => {
		const route = 'https://site.test/wp-json/waitcast/v1/panel/media/9?file=a.jpg';
		const items = [ entry( 9, 'image', { url: route, auth: true } ) ];
		const { content, fetch, caches } = setup( { request: () => answer( manifest( { items, music: [] } ), 200, '"e1"' ) } );
		await content.start();
		expect( fetch ).toHaveBeenCalledWith( route, { credentials: 'omit', cache: 'no-store', headers: { 'X-WaitCast-Device': 'tok-1' } } );
		expect( caches.store.has( route + '&waitcast-v=v9' ) ).toBe( true );
		content.stop();

		// Without Cache Storage it would play from the route, which asks for the token.
		const bare = setup( { caches: false, request: () => answer( manifest( { items: [ items[ 0 ], entry( 3, 'page', { url: 'https://news.test/', bytes: 0 } ) ], music: [] } ), 200, '"e1"' ) } );
		await bare.content.start();
		await flush();
		expect( bare.media.querySelector( 'img' ) ).toBe( null );
		expect( bare.media.querySelector( 'iframe' ) ).not.toBe( null );
		bare.content.stop();
	} );

	it( 'asks again with the ETag, and a 304 changes nothing', async () => {
		const { content, device, fetch } = setup();
		await content.start();
		device.request.mockImplementation( () => answer( null, 304 ) );
		await vi.advanceTimersByTimeAsync( MANIFEST_EVERY );
		expect( device.request ).toHaveBeenLastCalledWith( 'panel/content', { headers: { 'If-None-Match': '"e1"' } } );
		expect( fetch ).toHaveBeenCalledTimes( 4 );
		expect( content.state().etag ).toBe( '"e1"' );
		content.stop();
	} );

	it( 'asks without the ETag once the site\'s day has changed', async () => {
		const { content, device } = setup();
		await content.start();
		vi.setSystemTime( new Date( '2026-12-08T03:30:00Z' ) );
		await vi.advanceTimersByTimeAsync( MANIFEST_EVERY );
		expect( device.request ).toHaveBeenLastCalledWith( 'panel/content', { headers: {} } );
		content.stop();
	} );

	describe( 'content signal (#452)', () => {
		const SIGNAL = 'https://site.test/wp-content/uploads/waitcast-signal/c0ffee.txt';
		const signalled = ( status, heartbeat ) => Promise.resolve( {
			ok: 200 === status,
			status,
			data: 200 === status ? manifest() : null,
			headers: new Headers( { ETag: '"e1"', 'X-WaitCast-Signal': SIGNAL, 'X-WaitCast-Heartbeat': String( heartbeat || 900 ) } ),
		} );
		const reader = ( said ) => async ( url ) => ( url.startsWith( SIGNAL ) ? said.next( url ) : served( url ) );
		const reads = ( fetch ) => fetch.mock.calls.filter( ( [ url ] ) => url.startsWith( SIGNAL ) );

		it( 'reads the signal every check and asks the route only when it moves', async () => {
			let value = '100';
			const said = { next: () => ( { ok: true, text: async () => value } ) };
			const { content, device, fetch } = setup( { request: () => signalled( 200 ), fetch: reader( said ) } );
			await content.start();
			expect( content.state().signal ).toBe( SIGNAL );
			device.request.mockImplementation( () => signalled( 304 ) );
			const asked = device.request.mock.calls.length;
			// The first read learns the value and asks once.
			await vi.advanceTimersByTimeAsync( MANIFEST_EVERY );
			expect( device.request ).toHaveBeenCalledTimes( asked + 1 );
			await vi.advanceTimersByTimeAsync( MANIFEST_EVERY );
			await vi.advanceTimersByTimeAsync( MANIFEST_EVERY );
			expect( device.request ).toHaveBeenCalledTimes( asked + 1 );
			expect( reads( fetch ) ).toHaveLength( 3 );
			expect( reads( fetch )[ 0 ][ 1 ] ).toMatchObject( { cache: 'no-store', credentials: 'omit' } );
			value = '200';
			await vi.advanceTimersByTimeAsync( MANIFEST_EVERY );
			expect( device.request ).toHaveBeenCalledTimes( asked + 2 );
			content.stop();
		} );

		it( 'asks the route when the heartbeat is due, whatever the signal says', async () => {
			const said = { next: () => ( { ok: true, text: async () => '100' } ) };
			const { content, device } = setup( { request: () => signalled( 200, 120 ), fetch: reader( said ) } );
			await content.start();
			device.request.mockImplementation( () => signalled( 304, 120 ) );
			await vi.advanceTimersByTimeAsync( MANIFEST_EVERY );
			const asked = device.request.mock.calls.length;
			await vi.advanceTimersByTimeAsync( MANIFEST_EVERY );
			expect( device.request ).toHaveBeenCalledTimes( asked );
			await vi.advanceTimersByTimeAsync( MANIFEST_EVERY );
			expect( device.request ).toHaveBeenCalledTimes( asked + 1 );
			content.stop();
		} );

		it( 'falls back to the route when the signal cannot be read, is not a number or never answers', async () => {
			let next = () => ( { ok: false, text: async () => '' } );
			const said = { next: ( url ) => next( url ) };
			const { content, device } = setup( { request: () => signalled( 200 ), fetch: reader( said ) } );
			await content.start();
			device.request.mockImplementation( () => signalled( 304 ) );
			let asked = device.request.mock.calls.length;
			await vi.advanceTimersByTimeAsync( MANIFEST_EVERY );
			expect( device.request ).toHaveBeenCalledTimes( ++asked );
			// A page in the file's place, the same twice, is never a value.
			next = () => ( { ok: true, text: async () => '<html>' } );
			await vi.advanceTimersByTimeAsync( MANIFEST_EVERY );
			expect( device.request ).toHaveBeenCalledTimes( ++asked );
			await vi.advanceTimersByTimeAsync( MANIFEST_EVERY );
			expect( device.request ).toHaveBeenCalledTimes( ++asked );
			next = ( url ) => new Promise( () => url );
			await vi.advanceTimersByTimeAsync( MANIFEST_EVERY + SIGNAL_TIMEOUT );
			expect( device.request ).toHaveBeenCalledTimes( ++asked );
			content.stop();
		} );

		it( 'asks the route after a failed ask, and every check without a signal', async () => {
			const said = { next: () => ( { ok: true, text: async () => '100' } ) };
			const { content, device } = setup( { request: () => signalled( 200 ), fetch: reader( said ) } );
			await content.start();
			await vi.advanceTimersByTimeAsync( MANIFEST_EVERY );
			device.request.mockImplementation( () => Promise.reject( new Error( 'offline' ) ) );
			const asked = device.request.mock.calls.length;
			// The value moved: the route is asked and fails.
			said.next = () => ( { ok: true, text: async () => '200' } );
			await vi.advanceTimersByTimeAsync( MANIFEST_EVERY );
			await vi.advanceTimersByTimeAsync( MANIFEST_EVERY );
			expect( device.request ).toHaveBeenCalledTimes( asked + 2 );
			content.stop();

			const bare = setup();
			await bare.content.start();
			expect( bare.content.state().signal ).toBe( null );
			const before = bare.device.request.mock.calls.length;
			await vi.advanceTimersByTimeAsync( MANIFEST_EVERY );
			await vi.advanceTimersByTimeAsync( MANIFEST_EVERY );
			expect( bare.device.request ).toHaveBeenCalledTimes( before + 2 );
			bare.content.stop();
		} );

		it( 'asks the route when the site\'s day turns, whatever the signal says', async () => {
			const said = { next: () => ( { ok: true, text: async () => '100' } ) };
			const { content, device } = setup( { request: () => signalled( 200 ), fetch: reader( said ) } );
			await content.start();
			device.request.mockImplementation( () => signalled( 304 ) );
			await vi.advanceTimersByTimeAsync( MANIFEST_EVERY );
			const asked = device.request.mock.calls.length;
			vi.setSystemTime( new Date( '2026-12-08T03:30:00Z' ) );
			await vi.advanceTimersByTimeAsync( MANIFEST_EVERY );
			expect( device.request ).toHaveBeenCalledTimes( asked + 1 );
			expect( device.request ).toHaveBeenLastCalledWith( 'panel/content', { headers: {} } );
			content.stop();
		} );
	} );

	it( 'deletes what left the manifest and reports what passes the limit apart from what is pending', async () => {
		const { content, caches, fetch } = setup( { request: () => answer( manifest( { limit: 250 } ), 200, '"e2"' ) } );
		caches.store.set( 'https://site.test/old.jpg?waitcast-v=x', {} );
		await content.start();
		expect( caches.store.has( 'https://site.test/old.jpg?waitcast-v=x' ) ).toBe( false );
		expect( fetch ).toHaveBeenCalledTimes( 2 );
		// Two tracks of 100 bytes do not fit 250: 150 short, and none pending (#238).
		expect( content.report() ).toEqual( reported( 200, 0, { cache_limit: 250, excluded_items: 2, short_bytes: 150 } ) );
		expect( content.media() ).toEqual( { downloading: false, progress: 1, full: true } );
		content.stop();
	} );

	it( 'keeps a failed download pending and tries it at the next sync', async () => {
		let fail = true;
		const { content, fetch } = setup( {
			fetch: async ( url ) => {
				if ( url.endsWith( '2.mp4' ) && fail ) {
					return { ok: false };
				}
				if ( url.endsWith( '4.mp3' ) && fail ) {
					throw new Error( 'network' );
				}
				return served( url );
			},
		} );
		await content.start();
		expect( content.report() ).toEqual( reported( 200, 2 ) );
		expect( content.media() ).toEqual( { downloading: true, progress: 0.5, full: false } );
		fail = false;
		await content.sync();
		expect( content.report() ).toEqual( reported( 400, 0 ) );
		expect( fetch ).toHaveBeenCalledTimes( 6 );
		content.stop();
	} );

	it( 'stores no cut file and no error page, and keeps them pending (#243)', async () => {
		const { content, caches } = setup( {
			fetch: async ( url ) => {
				if ( url.endsWith( '2.mp4' ) ) {
					return served( url, { headers: { 'Content-Length': '60' } } );
				}
				if ( url.endsWith( '1.jpg' ) ) {
					return served( url, { headers: { 'Content-Type': 'text/html; charset=UTF-8' } } );
				}
				return served( url );
			},
		} );
		await content.start();
		expect( Array.from( caches.store.keys() ).map( ( key ) => key.split( '?' )[ 0 ].split( '/' ).pop() ) ).toEqual( [ '4.mp3', '5.mp3' ] );
		expect( content.report() ).toEqual( reported( 200, 2 ) );
		content.stop();
	} );

	it( 'reads the body only when the headers do not tell the size, and stores it then (#243)', async () => {
		const { content, caches } = setup( {
			fetch: async ( url ) => {
				const response = served( url, { headers: { 'Content-Length': null, 'Content-Encoding': url.endsWith( '2.mp4' ) ? 'gzip' : null } } );
				// Node's Blob, which a Response can read; jsdom's has no stream().
				response.blob = async () => new NodeBlob( [ 'x'.repeat( url.endsWith( '5.mp3' ) ? 99 : 100 ) ] );
				return response;
			},
		} );
		await content.start();
		const kept = Array.from( caches.store.keys() ).map( ( key ) => key.split( '?' )[ 0 ].split( '/' ).pop() );
		expect( kept ).toEqual( [ '1.jpg', '2.mp4', '4.mp3' ] );
		expect( caches.store.get( 'https://site.test/wp-content/uploads/2.mp4?waitcast-v=v2' ) ).toBeInstanceOf( Response, 'A video read to measure is stored from what was read.' );
		expect( caches.store.get( 'https://site.test/wp-content/uploads/1.jpg?waitcast-v=v1' ) ).not.toBeInstanceOf( Response, 'An image is not read to be measured.' );
		expect( content.report() ).toEqual( reported( 300, 1 ) );
		content.stop();
	} );

	it( 'sets a file aside after three failed checks until its entry changes (#243)', async () => {
		let bytes = 100;
		const answers = { request: () => answer( manifest( { items: [ entry( 1, 'image' ) ], music: [ entry( 4, 'music', { bytes } ) ] } ), 200 ) };
		const { content, fetch } = setup( {
			request: () => answers.request(),
			fetch: async ( url ) => served( url, url.endsWith( '4.mp3' ) ? { headers: { 'Content-Length': '7' } } : {} ),
		} );
		await content.start();
		await content.sync();
		expect( content.report().rejected_items ).toBe( 0 );
		await content.sync();
		expect( content.report() ).toEqual( reported( 100, 0, { rejected_items: 1 } ) );
		expect( content.media().downloading ).toBe( false, 'A file set aside is not shown as downloading.' );
		const tries = fetch.mock.calls.filter( ( call ) => call[ 0 ].endsWith( '4.mp3' ) ).length;
		expect( tries ).toBe( REJECT_AFTER );
		await content.sync();
		expect( fetch.mock.calls.filter( ( call ) => call[ 0 ].endsWith( '4.mp3' ) ).length ).toBe( tries, 'Not tried again.' );

		// The manifest gives the file new bytes: it is tried again.
		bytes = 7;
		answers.request = () => answer( manifest( { items: [ entry( 1, 'image' ) ], music: [ entry( 4, 'music', { bytes } ) ] } ), 200 );
		await content.poll();
		await flush();
		expect( content.report() ).toEqual( reported( 107, 0 ) );
		content.stop();
	} );

	it( 'drops a cached file whose stored headers do not match, without reading it (#243)', async () => {
		const caches = fakeCaches();
		const read = vi.fn();
		const bad = { headers: new Headers( { 'Content-Type': 'text/html', 'Content-Length': '100' } ), blob: read };
		const short = { headers: new Headers( { 'Content-Type': 'video/mp4', 'Content-Length': '12' } ), blob: read };
		const fine = { headers: new Headers( { 'Content-Type': 'audio/mpeg', 'Content-Length': '100' } ), blob: read };
		caches.store.set( 'https://site.test/wp-content/uploads/1.jpg?waitcast-v=v1', bad );
		caches.store.set( 'https://site.test/wp-content/uploads/2.mp4?waitcast-v=v2', short );
		caches.store.set( 'https://site.test/wp-content/uploads/4.mp3?waitcast-v=v4', fine );
		const env = win( caches );
		const fetch = vi.fn( async ( url ) => served( url ) );
		const content = createContent( { window: env, config: { timezone: 'America/Sao_Paulo' }, device: { request: () => answer( manifest(), 200 ) }, fetch } );
		await content.start();
		expect( fetch.mock.calls.map( ( call ) => call[ 0 ].split( '/' ).pop() ) ).toEqual( [ '1.jpg', '2.mp4', '5.mp3' ] );
		expect( caches.store.get( 'https://site.test/wp-content/uploads/4.mp3?waitcast-v=v4' ) ).toBe( fine );
		expect( read ).not.toHaveBeenCalled();
		content.stop();
	} );

	it( 'reports no cache figures until a sync has listed the cache, then asks for one report (#316)', async () => {
		const { content, device } = setup();
		device.health = vi.fn();
		expect( content.report() ).toEqual( { stream_failures: 0 }, 'Before the cache is read, nothing is known.' );
		await content.start();
		await flush();
		expect( content.report() ).toEqual( reported( 400, 0 ) );
		expect( device.health ).toHaveBeenCalledTimes( 1 );
		await content.sync();
		await flush();
		expect( device.health ).toHaveBeenCalledTimes( 1, 'Only the first listing sends a report.' );
		content.stop();
	} );

	it( 'reports what a reloaded page finds stored, not an empty cache (#316)', async () => {
		const first = setup();
		await first.content.start();
		await flush();
		first.content.stop();
		const health = vi.fn();
		const device = { request: () => answer( manifest(), 200, '"e1"' ), token: () => 'tok-1', health };
		const fetch = vi.fn( async ( url ) => served( url ) );
		const again = createContent( { window: first.env, config: { timezone: 'America/Sao_Paulo' }, device, fetch } );
		again.attach( { media: document.createElement( 'div' ), playlist: document.createElement( 'div' ) } );
		expect( again.report() ).toEqual( { stream_failures: 0 } );
		await again.start();
		await flush();
		expect( fetch ).not.toHaveBeenCalled();
		expect( again.report() ).toEqual( reported( 400, 0 ) );
		expect( health ).toHaveBeenCalledTimes( 1 );
		again.stop();
	} );

	it( 'runs once more when a manifest arrives during a sync', async () => {
		const { content, fetch } = setup();
		const first = content.start();
		const second = content.sync();
		await first;
		await second;
		await flush();
		// The second run finds every file stored and downloads nothing again.
		expect( fetch ).toHaveBeenCalledTimes( 4 );
		content.stop();
	} );

	it( 'ignores an answer that is not a manifest, and a request that fails', async () => {
		const { content, fetch } = setup( { request: () => answer( { code: 'x' }, 500 ) } );
		await content.start();
		expect( content.state().manifest ).toBe( null );
		content.stop();
		const failing = setup( { request: () => Promise.reject( new Error( 'down' ) ) } );
		await failing.content.start();
		expect( failing.content.state().manifest ).toBe( null );
		expect( failing.content.report() ).toEqual( { stream_failures: 0 }, 'Without a manifest the cache was never listed (#316).' );
		failing.content.stop();
		expect( fetch ).not.toHaveBeenCalled();
	} );

	it( 'plays the kept manifest from the cache when the site does not answer', async () => {
		window.localStorage.setItem( MANIFEST_KEY, JSON.stringify( manifest( { items: [ entry( 1, 'image' ) ], music: [] } ) ) );
		const { content, caches, media } = setup( { request: () => Promise.reject( new Error( 'offline' ) ) } );
		caches.store.set( 'https://site.test/wp-content/uploads/1.jpg?waitcast-v=v1', {} );
		await content.start();
		await flush();
		expect( media.hidden ).toBe( false );
		expect( media.querySelector( 'img' ).src ).toMatch( /^blob:wc-/ );
		content.stop();
	} );

	it( 'starts empty when the kept manifest cannot be read', async () => {
		window.localStorage.setItem( MANIFEST_KEY, '{broken' );
		const { content } = setup( { request: () => Promise.reject( new Error( 'offline' ) ) } );
		await content.start();
		expect( content.state().manifest ).toBe( null );
		content.stop();
	} );
} );

describe( 'the sequence', () => {
	it( 'shows each item for its time and moves on', async () => {
		const { content, media } = setup();
		await content.start();
		await flush();
		// The page needs no download, so it plays while the files arrive.
		const page = media.querySelector( 'iframe.wc-panel-page' );
		expect( page.src ).toBe( 'https://news.test/' );
		expect( page.getAttribute( 'sandbox' ) ).toBe( 'allow-scripts allow-same-origin allow-forms' );
		expect( page.getAttribute( 'referrerpolicy' ) ).toBe( 'no-referrer' );
		expect( page.hasAttribute( 'allow' ) ).toBe( false );
		await vi.advanceTimersByTimeAsync( 30 * 1000 );
		expect( media.querySelector( 'img.wc-panel-image' ) ).not.toBe( null );
		// jsdom never loads the video, so the image stays for VIDEO_WAIT.
		await vi.advanceTimersByTimeAsync( 10 * 1000 );
		expect( media.querySelector( 'video' ) ).toBe( null );
		expect( media.querySelector( 'img.wc-panel-image' ) ).not.toBe( null );
		await vi.advanceTimersByTimeAsync( VIDEO_WAIT );
		const video = media.querySelector( 'video.wc-panel-video' );
		expect( video.muted ).toBe( true );
		expect( video.hasAttribute( 'playsinline' ) ).toBe( true );
		video.dispatchEvent( new Event( 'ended' ) );
		await flush();
		expect( media.querySelector( 'iframe' ) ).not.toBe( null );
		content.stop();
	} );

	it( 'cuts an item and a track that leave the manifest at once (#1040)', async () => {
		const page = entry( 3, 'page', { url: 'https://news.test/', bytes: 0, seconds: 600 } );
		const sent = [
			manifest( { items: [ page, entry( 1, 'image' ) ] } ),
			manifest( { items: [ entry( 1, 'image' ) ], music: [ entry( 5, 'music', { seconds: 200 } ) ], paused: [ page, entry( 4, 'music', { seconds: 180 } ) ] } ),
		];
		const { content, media } = setup( { request: () => answer( sent.length > 1 ? sent.shift() : sent[ 0 ], 200, '"e' + sent.length + '"' ) } );
		await content.start();
		await flush();
		expect( media.querySelector( 'iframe' ) ).not.toBe( null );
		expect( content.state().track.id ).toBe( 4 );
		await vi.advanceTimersByTimeAsync( MANIFEST_EVERY );
		await flush();
		expect( media.querySelector( 'iframe' ) ).toBe( null );
		expect( media.querySelector( 'img.wc-panel-image' ) ).not.toBe( null );
		expect( content.state().track.id ).toBe( 5 );
		content.stop();
	} );

	it( 'moves past a video that never ends', async () => {
		const { content, media } = setup( { request: () => answer( manifest( { items: [ entry( 2, 'video' ), entry( 1, 'image' ) ], music: [] } ) ) } );
		await content.start();
		await flush();
		expect( media.querySelector( 'video' ) ).not.toBe( null );
		await vi.advanceTimersByTimeAsync( 20 * 1000 + VIDEO_SLACK );
		expect( media.querySelector( 'img' ) ).not.toBe( null );
		content.stop();
	} );

	it( 'says when a new item reaches the stage, and not while the same one stays (#276)', async () => {
		const heard = vi.fn();
		document.addEventListener( 'waitcast:shown', heard );
		onTestFinished( () => document.removeEventListener( 'waitcast:shown', heard ) );
		const { content } = setup( { request: () => answer( manifest( { items: [ entry( 1, 'image' ) ], music: [] } ) ) } );
		await content.start();
		await flush();
		expect( heard ).toHaveBeenCalledTimes( 1 );
		await vi.advanceTimersByTimeAsync( 30 * 1000 );
		expect( heard ).toHaveBeenCalledTimes( 1, 'A lone image kept on screen is no change.' );
		content.stop();
	} );

	it( 'keeps a lone image on screen from one turn to the next instead of drawing it again', async () => {
		const { content, media, env } = setup( { request: () => answer( manifest( { items: [ entry( 1, 'image' ) ], music: [] } ) ) } );
		await content.start();
		await flush();
		const img = media.querySelector( 'img.wc-panel-image' );
		expect( img ).not.toBe( null );
		const made = env.URL.createObjectURL.mock.calls.length;
		await vi.advanceTimersByTimeAsync( 30 * 1000 );
		expect( media.querySelector( 'img.wc-panel-image' ) ).toBe( img );
		expect( env.URL.createObjectURL.mock.calls.length ).toBe( made );
		expect( env.URL.revokeObjectURL ).not.toHaveBeenCalled();
		content.stop();
	} );

	it( 'draws the image again when its fit or caption changed between turns', async () => {
		let fit = 'contain';
		const { content, media } = setup( { request: () => answer( manifest( { items: [ entry( 1, 'image', { fit } ) ], music: [] } ) ) } );
		await content.start();
		await flush();
		const img = media.querySelector( 'img.wc-panel-image' );
		fit = 'cover';
		await content.poll();
		await flush();
		await vi.advanceTimersByTimeAsync( 10 * 1000 );
		await flush();
		const next = media.querySelector( 'img.wc-panel-image' );
		expect( next ).not.toBe( img );
		expect( next.className ).toBe( 'wc-panel-image is-cover' );
		content.stop();
	} );

	it( 'leaves the old image until the new one is decoded', async () => {
		const { content, media } = setup( { request: () => answer( manifest( { items: [ entry( 1, 'image' ), entry( 2, 'image' ) ], music: [] } ) ) } );
		let release;
		// jsdom has no decode(); the browser's is stood in for here.
		HTMLImageElement.prototype.decode = () => new Promise( ( resolve ) => {
			release = resolve;
		} );
		await content.start();
		await flush();
		expect( media.querySelector( 'img' ) ).toBe( null );
		release();
		await flush();
		const first = media.querySelector( 'img.wc-panel-image' );
		expect( first ).not.toBe( null );
		await vi.advanceTimersByTimeAsync( 10 * 1000 );
		expect( media.querySelector( 'img.wc-panel-image' ) ).toBe( first );
		release();
		await flush();
		expect( media.querySelector( 'img.wc-panel-image' ) ).not.toBe( first );
		delete HTMLImageElement.prototype.decode;
		content.stop();
	} );

	it( 'skips an image that never decodes, marks it once and lets the mark go when it shows (#256)', async () => {
		const { content, media } = setup( { request: () => answer( manifest( { items: [ entry( 1, 'image' ), entry( 2, 'image' ) ], music: [] } ) ) } );
		let hang = true;
		HTMLImageElement.prototype.decode = () => ( hang ? new Promise( () => {} ) : Promise.resolve() );
		onTestFinished( () => delete HTMLImageElement.prototype.decode );
		await content.start();
		await flush();
		expect( content.state().step.name ).toBe( 'decode' );
		await vi.advanceTimersByTimeAsync( STALL_AFTER );
		expect( content.report() ).toMatchObject( { stalled_items: 1, stall_step: 'decode' } );
		expect( content.state().step ).toMatchObject( { name: 'decode', item: 2 } );
		// The second fails as well, then both again: still two, never a count of failures.
		await vi.advanceTimersByTimeAsync( STALL_AFTER * 3 );
		expect( content.report().stalled_items ).toBe( 2 );
		hang = false;
		await vi.advanceTimersByTimeAsync( STALL_AFTER );
		expect( media.querySelector( 'img.wc-panel-image' ) ).not.toBe( null );
		expect( content.report().stalled_items ).toBe( 1, 'The one that showed is no longer marked.' );
		await vi.advanceTimersByTimeAsync( 10 * 1000 );
		expect( content.report() ).not.toHaveProperty( 'stalled_items' );
		expect( content.state().stuck ).toEqual( {} );
		delete HTMLImageElement.prototype.decode;
		content.stop();
	} );

	it( 'starts the sequence again when it has not moved for far longer than its item (#256)', async () => {
		const { content, media, env } = setup( { request: () => answer( manifest( { items: [ entry( 1, 'image' ), entry( 2, 'image' ) ], music: [] } ), 200, '"e1"' ) } );
		await content.start();
		await flush();
		const first = media.querySelector( 'img.wc-panel-image' );
		expect( first ).not.toBe( null );
		// A sleeping screen that never runs the item's timer.
		const real = env.setTimeout;
		env.setTimeout = ( fn, ms ) => ( ms === 10 * 1000 ? real( () => {}, ms ) : real( fn, ms ) );
		content.advance();
		await flush();
		const second = media.querySelector( 'img.wc-panel-image' );
		env.setTimeout = real;
		await vi.advanceTimersByTimeAsync( 60 * 1000 );
		expect( media.querySelector( 'img.wc-panel-image' ) ).toBe( second, 'Not yet past its time and the slack.' );
		await vi.advanceTimersByTimeAsync( 60 * 1000 );
		expect( media.querySelector( 'img.wc-panel-image' ) ).not.toBe( second );
		content.stop();
	} );

	it( 'places the image even when the browser cannot decode it ahead', async () => {
		const { content, media } = setup( { request: () => answer( manifest( { items: [ entry( 1, 'image' ) ], music: [] } ) ) } );
		HTMLImageElement.prototype.decode = () => Promise.reject( new Error( 'decode' ) );
		await content.start();
		await flush();
		expect( media.querySelector( 'img.wc-panel-image' ) ).not.toBe( null );
		delete HTMLImageElement.prototype.decode;
		content.stop();
	} );

	it( 'plays a lone video again from the start instead of drawing it again', async () => {
		const play = vi.spyOn( window.HTMLMediaElement.prototype, 'play' ).mockImplementation( () => Promise.resolve() );
		const { content, media, env } = setup( { request: () => answer( manifest( { items: [ entry( 2, 'video' ) ], music: [] } ) ) } );
		await content.start();
		await flush();
		const video = media.querySelector( 'video.wc-panel-video' );
		const made = env.URL.createObjectURL.mock.calls.length;
		video.currentTime = 12;
		video.dispatchEvent( new Event( 'ended' ) );
		await flush();
		expect( media.querySelector( 'video.wc-panel-video' ) ).toBe( video );
		expect( video.currentTime ).toBe( 0 );
		expect( play ).toHaveBeenCalledTimes( 1 );
		expect( env.URL.createObjectURL.mock.calls.length ).toBe( made );
		expect( env.URL.revokeObjectURL ).not.toHaveBeenCalled();
		content.stop();
		play.mockRestore();
	} );

	it( 'lays a video\'s text at the bottom for its first seconds, or for the whole video (#473)', async () => {
		const caption = ( show ) => ( { title: 'Enrolment', text: 'Until Friday.', place: 'bottom', ground: 'fade', show } );
		const first = setup( { request: () => answer( manifest( { items: [ entry( 2, 'video', { seconds: 60, caption: caption( 'start' ) } ) ], music: [] } ) ) } );
		await first.content.start();
		await flush();
		const box = first.media.querySelector( '.wc-panel-caption' );
		expect( box.className ).toBe( 'wc-panel-caption is-bottom is-fade' );
		expect( box.previousElementSibling.tagName ).toBe( 'VIDEO' );
		await vi.advanceTimersByTimeAsync( 7900 );
		expect( box.classList.contains( 'is-gone' ) ).toBe( false );
		await vi.advanceTimersByTimeAsync( 200 );
		expect( box.classList.contains( 'is-gone' ) ).toBe( true, 'It fades after 8 seconds.' );
		first.content.stop();
	} );

	it( 'keeps a video\'s text for the whole video when asked (#473)', async () => {
		const caption = ( show ) => ( { title: 'Enrolment', text: 'Until Friday.', place: 'bottom', ground: 'fade', show } );
		const whole = setup( { request: () => answer( manifest( { items: [ entry( 2, 'video', { seconds: 60, caption: caption( 'whole' ) } ) ], music: [] } ) ) } );
		await whole.content.start();
		await flush();
		await vi.advanceTimersByTimeAsync( 50 * 1000 );
		expect( whole.media.querySelector( '.wc-panel-caption' ).classList.contains( 'is-gone' ) ).toBe( false );
		whole.content.stop();
	} );

	/**
	 * A stage of 1600 x 900 and a video of the given shape (#494).
	 *
	 * @param {HTMLElement} media  The stage.
	 * @param {number}      width  The video's width.
	 * @param {number}      height The video's height.
	 */
	function shaped( media, width, height ) {
		Object.defineProperty( media, 'clientWidth', { configurable: true, value: 1600 } );
		Object.defineProperty( media, 'clientHeight', { configurable: true, value: 900 } );
		Object.defineProperty( window.HTMLVideoElement.prototype, 'videoWidth', { configurable: true, get: () => width } );
		Object.defineProperty( window.HTMLVideoElement.prototype, 'videoHeight', { configurable: true, get: () => height } );
		onTestFinished( () => {
			delete window.HTMLVideoElement.prototype.videoWidth;
			delete window.HTMLVideoElement.prototype.videoHeight;
		} );
	}

	it( 'lays an upright video over a muted blurred copy of itself that follows it (#494)', async () => {
		const played = [];
		const paused = [];
		const play = vi.spyOn( window.HTMLMediaElement.prototype, 'play' ).mockImplementation( function () {
			played.push( this.className );
			return Promise.resolve();
		} );
		const pause = vi.spyOn( window.HTMLMediaElement.prototype, 'pause' ).mockImplementation( function () {
			paused.push( this.className );
		} );
		const { content, media } = setup( { request: () => answer( manifest( { items: [ entry( 2, 'video', { fit: 'blur', seconds: 60 } ) ], music: [] } ) ) } );
		shaped( media, 1080, 1920 );
		await content.start();
		await flush();
		const video = media.querySelector( 'video.wc-panel-video' );
		const copy = media.querySelector( 'video.wc-panel-backdrop' );
		expect( copy ).not.toBe( null );
		expect( copy.nextElementSibling ).toBe( video, 'The copy lies behind the video.' );
		expect( video.className ).toBe( 'wc-panel-video' );
		expect( copy.muted ).toBe( true );
		expect( copy.getAttribute( 'aria-hidden' ) ).toBe( 'true' );
		expect( copy.getAttribute( 'src' ) ).toBe( video.getAttribute( 'src' ) );
		// 1080 x 1920 whole on 1600 x 900: 506 px wide, 547 px each side.
		expect( media.style.getPropertyValue( '--wc-video-x' ) ).toBe( '547px' );
		expect( media.style.getPropertyValue( '--wc-video-y' ) ).toBe( '0px' );
		played.length = 0;
		video.dispatchEvent( new Event( 'play' ) );
		expect( played ).toEqual( [ 'wc-panel-backdrop' ] );
		video.currentTime = 12;
		video.dispatchEvent( new Event( 'seeked' ) );
		expect( copy.currentTime ).toBe( 12 );
		video.currentTime = 12.2;
		video.dispatchEvent( new Event( 'timeupdate' ) );
		expect( copy.currentTime ).toBe( 12, 'A small drift is left alone.' );
		video.dispatchEvent( new Event( 'pause' ) );
		expect( paused ).toContain( 'wc-panel-backdrop' );
		content.stop();
		play.mockRestore();
		pause.mockRestore();
	} );

	it( 'leaves the blurred copy out for a video shaped like the stage, whole or cropped (#494)', async () => {
		const cases = [
			{ fit: 'blur', width: 1920, height: 1080, className: 'wc-panel-video' },
			{ fit: 'contain', width: 1080, height: 1920, className: 'wc-panel-video' },
			{ fit: 'cover', width: 1080, height: 1920, className: 'wc-panel-video is-cover' },
		];
		for ( const shape of cases ) {
			// The panel keeps the last list it read, so each case starts clean.
			window.localStorage.clear();
			const { content, media } = setup( { request: () => answer( manifest( { items: [ entry( 2, 'video', { fit: shape.fit } ) ], music: [] } ) ) } );
			shaped( media, shape.width, shape.height );
			await content.start();
			await flush();
			expect( media.querySelector( '.wc-panel-backdrop' ) ).toBe( null, shape.fit );
			expect( media.querySelector( 'video.wc-panel-video' ).className ).toBe( shape.className );
			// Whole keeps its text on the picture; cropped fills the stage.
			expect( media.style.getPropertyValue( '--wc-video-x' ) ).toBe( 'contain' === shape.fit ? '547px' : '0px' );
			content.stop();
		}
	} );

	it( 'leaves the blurred copy out on a still screen and in forced colours (#494)', async () => {
		for ( const query of [ '(prefers-reduced-motion: reduce)', '(forced-colors: active)' ] ) {
			window.localStorage.clear();
			const { content, media, env } = setup( { request: () => answer( manifest( { items: [ entry( 2, 'video', { fit: 'blur' } ) ], music: [] } ) ) } );
			env.matchMedia = ( asked ) => ( { matches: asked === query } );
			shaped( media, 1080, 1920 );
			await content.start();
			await flush();
			expect( media.querySelector( 'video.wc-panel-video' ) ).not.toBe( null );
			expect( media.querySelector( '.wc-panel-backdrop' ) ).toBe( null, query );
			content.stop();
		}
	} );

	/**
	 * Hand every canvas a 2D context that records what it draws, and give
	 * every video the ready state and pause the case names.
	 *
	 * @param {{ ready: number, paused: boolean }} state The videos' state.
	 * @return {Array<Array>} The drawImage calls, as [ element, w, h ].
	 */
	function drawing( state ) {
		const drawn = [];
		const context = vi.spyOn( window.HTMLCanvasElement.prototype, 'getContext' ).mockImplementation( function () {
			const canvas = this;
			return { drawImage: ( source, x, y, w, h ) => drawn.push( [ source, w, h, canvas ] ) };
		} );
		Object.defineProperty( window.HTMLMediaElement.prototype, 'readyState', { configurable: true, get: () => state.ready } );
		Object.defineProperty( window.HTMLMediaElement.prototype, 'paused', { configurable: true, get: () => state.paused } );
		onTestFinished( () => {
			context.mockRestore();
			delete window.HTMLMediaElement.prototype.readyState;
			delete window.HTMLMediaElement.prototype.paused;
		} );
		return drawn;
	}

	it( 'draws a light blurred background from the video\'s frame, once a second while it plays (#496)', async () => {
		const state = { ready: 4, paused: false };
		const drawn = drawing( state );
		const { content, media } = setup( { request: () => answer( manifest( { items: [ entry( 2, 'video', { fit: 'frame', seconds: 60 } ) ], music: [] } ) ) } );
		shaped( media, 1080, 1920 );
		await content.start();
		await flush();
		const video = media.querySelector( 'video.wc-panel-video' );
		const canvas = media.querySelector( 'canvas.wc-panel-backdrop' );
		expect( canvas ).not.toBe( null );
		expect( media.querySelectorAll( 'video' ).length ).toBe( 1, 'No second video plays.' );
		expect( canvas.nextElementSibling ).toBe( video );
		expect( canvas.getAttribute( 'aria-hidden' ) ).toBe( 'true' );
		expect( media.style.getPropertyValue( '--wc-video-x' ) ).toBe( '547px' );
		// 1080 x 1920 drawn 160 wide: 284 tall.
		expect( drawn.length ).toBe( 1 );
		expect( drawn[ 0 ].slice( 0, 3 ) ).toEqual( [ video, 160, 284 ] );
		expect( [ canvas.width, canvas.height ] ).toEqual( [ 160, 284 ] );
		await vi.advanceTimersByTimeAsync( 900 );
		expect( drawn.length ).toBe( 1 );
		await vi.advanceTimersByTimeAsync( 200 );
		expect( drawn.length ).toBe( 2 );
		// Paused, it keeps the frame the pause drew.
		state.paused = true;
		video.dispatchEvent( new Event( 'pause' ) );
		expect( drawn.length ).toBe( 3 );
		await vi.advanceTimersByTimeAsync( 3000 );
		expect( drawn.length ).toBe( 3 );
		video.dispatchEvent( new Event( 'seeked' ) );
		expect( drawn.length ).toBe( 4 );
		content.stop();
		await vi.advanceTimersByTimeAsync( 3000 );
		expect( drawn.length ).toBe( 4, 'Stopping ends the drawing.' );
	} );

	it( 'draws nothing before the video has a frame, and nothing where the browser gives no canvas (#496)', async () => {
		const state = { ready: 1, paused: false };
		const drawn = drawing( state );
		const { content, media } = setup( { request: () => answer( manifest( { items: [ entry( 2, 'video', { fit: 'frame', seconds: 60 } ) ], music: [] } ) ) } );
		shaped( media, 1080, 1920 );
		await content.start();
		await flush();
		expect( drawn.length ).toBe( 0 );
		state.ready = 2;
		media.querySelector( 'video.wc-panel-video' ).dispatchEvent( new Event( 'loadeddata' ) );
		expect( drawn.length ).toBe( 1 );
		content.stop();

		window.localStorage.clear();
		window.HTMLCanvasElement.prototype.getContext.mockImplementation( () => null );
		const again = setup( { request: () => answer( manifest( { items: [ entry( 2, 'video', { fit: 'frame' } ) ], music: [] } ) ) } );
		shaped( again.media, 1080, 1920 );
		await again.content.start();
		await flush();
		expect( again.media.querySelector( 'video.wc-panel-video' ) ).not.toBe( null );
		expect( again.media.querySelector( '.wc-panel-backdrop' ) ).toBe( null, 'Bars, as with the blurred background off.' );
		again.content.stop();
	} );

	it( 'asks the canvas for a 2D context, and draws none where a canvas has no context at all (#802)', async () => {
		drawing( { ready: 4, paused: false } );
		const { content, media } = setup( { request: () => answer( manifest( { items: [ entry( 2, 'video', { fit: 'frame' } ) ], music: [] } ) ) } );
		shaped( media, 1080, 1920 );
		await content.start();
		await flush();
		expect( window.HTMLCanvasElement.prototype.getContext ).toHaveBeenCalledWith( '2d' );
		content.stop();

		window.localStorage.clear();
		const own = Object.getOwnPropertyDescriptor( window.HTMLCanvasElement.prototype, 'getContext' );
		delete window.HTMLCanvasElement.prototype.getContext;
		onTestFinished( () => Object.defineProperty( window.HTMLCanvasElement.prototype, 'getContext', own ) );
		const again = setup( { request: () => answer( manifest( { items: [ entry( 2, 'video', { fit: 'frame' } ) ], music: [] } ) ) } );
		shaped( again.media, 1080, 1920 );
		await again.content.start();
		await flush();
		expect( again.media.querySelector( 'video.wc-panel-video' ) ).not.toBe( null );
		expect( again.media.querySelector( '.wc-panel-backdrop' ) ).toBe( null );
		again.content.stop();
	} );

	it( 'leaves the light background out for a video shaped like the stage, and on a still screen (#496)', async () => {
		const drawn = drawing( { ready: 4, paused: false } );
		const cases = [ { width: 1920, height: 1080, calm: false }, { width: 1080, height: 1920, calm: true } ];
		for ( const shape of cases ) {
			window.localStorage.clear();
			const { content, media, env } = setup( { request: () => answer( manifest( { items: [ entry( 2, 'video', { fit: 'frame' } ) ], music: [] } ) ) } );
			env.matchMedia = ( asked ) => ( { matches: shape.calm && '(prefers-reduced-motion: reduce)' === asked } );
			shaped( media, shape.width, shape.height );
			await content.start();
			await flush();
			expect( media.querySelector( '.wc-panel-backdrop' ) ).toBe( null );
			content.stop();
		}
		expect( drawn.length ).toBe( 0 );
	} );

	it( 'stops drawing the frame when the next item takes the stage (#496)', async () => {
		const drawn = drawing( { ready: 4, paused: false } );
		const { content, media } = setup( { request: () => answer( manifest( { items: [ entry( 2, 'video', { fit: 'frame', seconds: 10 } ), entry( 1, 'image' ) ], music: [] } ) ) } );
		shaped( media, 1080, 1920 );
		await content.start();
		await flush();
		media.querySelector( 'video.wc-panel-video' ).dispatchEvent( new Event( 'ended' ) );
		await flush();
		expect( media.querySelector( 'img' ) ).not.toBe( null );
		expect( media.querySelector( 'canvas' ) ).toBe( null );
		const count = drawn.length;
		await vi.advanceTimersByTimeAsync( 5000 );
		expect( drawn.length ).toBe( count );
		content.stop();
	} );

	it( 'drops a video\'s shape when the next item takes the stage (#494)', async () => {
		const { content, media } = setup( { request: () => answer( manifest( { items: [ entry( 2, 'video', { fit: 'blur', seconds: 10 } ), entry( 1, 'image' ) ], music: [] } ) ) } );
		shaped( media, 1080, 1920 );
		await content.start();
		await flush();
		expect( media.style.getPropertyValue( '--wc-video-x' ) ).toBe( '547px' );
		media.querySelector( 'video.wc-panel-video' ).dispatchEvent( new Event( 'ended' ) );
		await flush();
		expect( media.querySelector( 'img' ) ).not.toBe( null );
		expect( media.querySelector( '.wc-panel-backdrop' ) ).toBe( null );
		expect( media.style.getPropertyValue( '--wc-video-x' ) ).toBe( '' );
		content.stop();
	} );

	it( 'holds a video\'s first frame under its opening card, then plays it for its own time (#473)', async () => {
		const play = vi.spyOn( window.HTMLMediaElement.prototype, 'play' ).mockImplementation( () => Promise.resolve() );
		const pause = vi.spyOn( window.HTMLMediaElement.prototype, 'pause' ).mockImplementation( () => {} );
		const items = [ entry( 2, 'video', { caption: { title: 'Welcome', text: '', place: 'bottom', ground: 'band', show: 'card' } } ), entry( 1, 'image' ) ];
		const { content, media } = setup( { request: () => answer( manifest( { items, music: [] } ) ) } );
		await content.start();
		await flush();
		const video = media.querySelector( 'video.wc-panel-video' );
		expect( video.autoplay ).toBe( false, 'The card holds the first frame.' );
		expect( pause ).toHaveBeenCalled();
		expect( media.querySelector( '.wc-panel-caption' ).className ).toBe( 'wc-panel-caption is-opening' );
		await vi.advanceTimersByTimeAsync( 4900 );
		expect( play ).not.toHaveBeenCalled();
		await vi.advanceTimersByTimeAsync( 200 );
		expect( media.querySelector( '.wc-panel-caption' ) ).toBe( null );
		expect( play ).toHaveBeenCalledTimes( 1 );
		// The card adds to the video's time: 5 s, then its 20 s and the slack.
		await vi.advanceTimersByTimeAsync( 20 * 1000 + VIDEO_SLACK - 300 );
		expect( media.querySelector( 'video.wc-panel-video' ) ).toBe( video );
		await vi.advanceTimersByTimeAsync( 400 );
		await flush();
		expect( media.querySelector( 'video' ) ).toBe( null );
		content.stop();
		play.mockRestore();
		pause.mockRestore();
	} );

	it( 'starts a voiced video only when its opening card ends, even when a call ends first (#473)', async () => {
		const play = vi.spyOn( window.HTMLMediaElement.prototype, 'play' ).mockImplementation( () => Promise.resolve() );
		const pause = vi.spyOn( window.HTMLMediaElement.prototype, 'pause' ).mockImplementation( () => {} );
		const items = [ entry( 6, 'video', { sound: true, caption: { title: 'Welcome', text: '', place: 'bottom', ground: 'band', show: 'card' } } ) ];
		const { content } = setup( { request: () => answer( manifest( { items, music: [] } ) ) } );
		await content.start();
		await flush();
		play.mockClear();
		await vi.advanceTimersByTimeAsync( 1000 );
		content.hold();
		content.release();
		expect( play ).not.toHaveBeenCalled();
		await vi.advanceTimersByTimeAsync( 4100 );
		expect( play ).toHaveBeenCalledTimes( 1 );
		content.stop();
		play.mockRestore();
		pause.mockRestore();
	} );

	it( 'draws a video\'s subtitles cue by cue, and moves them over a lower third (#474)', async () => {
		const cues = [ [ 1, 3, 'Welcome to the\nreception' ], [ 4, 6, 'Take a ticket' ] ];
		const caption = { title: 'Enrolment', text: '', place: 'bottom', ground: 'band', show: 'start' };
		const { content, media } = setup( { request: () => answer( manifest( { items: [ entry( 2, 'video', { seconds: 60, caption, subtitles: { cues, color: 'yellow', size: 'large', when: 'always' } } ) ], music: [] } ) ) } );
		await content.start();
		await flush();
		const video = media.querySelector( 'video.wc-panel-video' );
		const box = media.querySelector( '.wc-panel-subtitle' );
		expect( box.className ).toBe( 'wc-panel-subtitle is-yellow is-large is-top' );
		expect( box.hidden ).toBe( true, 'Nothing is said before the first cue.' );
		const at = ( seconds ) => {
			video.currentTime = seconds;
			video.dispatchEvent( new Event( 'timeupdate' ) );
		};
		at( 1.5 );
		expect( box.hidden ).toBe( false );
		expect( box.textContent ).toBe( 'Welcome to the\nreception' );
		at( 3.5 );
		expect( box.hidden ).toBe( true );
		at( 5 );
		expect( box.textContent ).toBe( 'Take a ticket' );
		await vi.advanceTimersByTimeAsync( 8100 );
		at( 5.2 );
		expect( box.classList.contains( 'is-top' ) ).toBe( false, 'Back at the bottom once the lower third fades.' );
		content.stop();
	} );

	it( 'leaves the subtitles out when they show only without sound and the video plays its sound (#474)', async () => {
		const play = vi.spyOn( window.HTMLMediaElement.prototype, 'play' ).mockImplementation( () => Promise.resolve() );
		const pause = vi.spyOn( window.HTMLMediaElement.prototype, 'pause' ).mockImplementation( () => {} );
		const cues = [ [ 0, 9, 'Hello' ] ];
		const loud = setup( { request: () => answer( manifest( { items: [ entry( 6, 'video', { sound: true, subtitles: { cues, color: 'white', size: 'normal', when: 'muted' } } ) ], music: [] } ) ) } );
		await loud.content.start();
		await flush();
		expect( loud.media.querySelector( 'video' ) ).not.toBe( null );
		expect( loud.media.querySelector( '.wc-panel-subtitle' ) ).toBe( null );
		loud.content.stop();
		play.mockRestore();
		pause.mockRestore();
	} );

	it( 'holds the subtitles back under an opening card (#474)', async () => {
		const play = vi.spyOn( window.HTMLMediaElement.prototype, 'play' ).mockImplementation( () => Promise.resolve() );
		const pause = vi.spyOn( window.HTMLMediaElement.prototype, 'pause' ).mockImplementation( () => {} );
		const cues = [ [ 0, 9, 'Hello' ] ];
		const card = { title: 'Welcome', text: '', place: 'bottom', ground: 'band', show: 'card' };
		const opening = setup( { request: () => answer( manifest( { items: [ entry( 2, 'video', { caption: card, subtitles: { cues, color: 'white', size: 'normal', when: 'muted' } } ) ], music: [] } ) ) } );
		await opening.content.start();
		await flush();
		const box = opening.media.querySelector( '.wc-panel-subtitle' );
		expect( box.className ).toBe( 'wc-panel-subtitle' );
		expect( box.hidden ).toBe( true, 'The opening card says it alone.' );
		await vi.advanceTimersByTimeAsync( 5100 );
		opening.media.querySelector( 'video' ).dispatchEvent( new Event( 'timeupdate' ) );
		expect( box.hidden ).toBe( false );
		expect( box.textContent ).toBe( 'Hello' );
		opening.content.stop();
		play.mockRestore();
		pause.mockRestore();
	} );

	it( 'leaves the old item until a new video has its first frame', async () => {
		const made = [];
		const create = document.createElement.bind( document );
		const spy = vi.spyOn( document, 'createElement' ).mockImplementation( ( name ) => {
			const el = create( name );
			if ( 'video' === name ) {
				made.push( el );
			}
			return el;
		} );
		const { content, media } = setup( { request: () => answer( manifest( { items: [ entry( 1, 'image' ), entry( 2, 'video' ) ], music: [] } ) ) } );
		await content.start();
		await flush();
		const img = media.querySelector( 'img.wc-panel-image' );
		await vi.advanceTimersByTimeAsync( 10 * 1000 );
		expect( made ).toHaveLength( 1 );
		expect( media.querySelector( 'img.wc-panel-image' ) ).toBe( img );
		made[ 0 ].dispatchEvent( new Event( 'loadeddata' ) );
		await flush();
		expect( media.querySelector( 'video.wc-panel-video' ) ).toBe( made[ 0 ] );
		expect( media.querySelector( 'img' ) ).toBe( null );
		content.stop();
		spy.mockRestore();
	} );

	it( 'keeps a lone page on screen, still reloading it, instead of loading it again', async () => {
		const { content, media } = setup( { request: () => answer( manifest( { items: [ entry( 3, 'page', { url: 'https://news.test/', bytes: 0, seconds: 30, reload: 20 } ) ], music: [] } ) ) } );
		await content.start();
		const page = media.querySelector( 'iframe.wc-panel-page' );
		await vi.advanceTimersByTimeAsync( 30 * 1000 );
		expect( media.querySelector( 'iframe.wc-panel-page' ) ).toBe( page );
		page.src = 'about:blank';
		await vi.advanceTimersByTimeAsync( 20 * 1000 );
		expect( page.src ).toBe( 'https://news.test/' );
		content.stop();
	} );

	it( 'revokes the address of what it stops showing', async () => {
		const { content, env } = setup();
		await content.start();
		await flush();
		await vi.advanceTimersByTimeAsync( 40 * 1000 + VIDEO_WAIT );
		expect( env.URL.revokeObjectURL ).toHaveBeenCalled();
		content.stop();
	} );

	it( 'frames a page of its own site without allow-same-origin', async () => {
		const { content, media } = setup( { request: () => answer( manifest( { items: [ entry( 3, 'page', { url: 'https://site.test/news/?waitcast_frame=20261207.' + 'a'.repeat( 32 ), bytes: 0, seconds: 30, same: true } ) ], music: [] } ) ) } );
		await content.start();
		const page = media.querySelector( 'iframe' );
		expect( page.src ).toContain( 'waitcast_frame=' );
		expect( page.getAttribute( 'sandbox' ) ).toBe( 'allow-scripts allow-forms' );
		content.stop();
	} );

	it( 'frames an embed with the site\'s origin and leave to play on its own (#150)', async () => {
		const { content, media } = setup( { request: () => answer( manifest( { items: [ entry( 3, 'page', { url: 'https://video.test/embed/abc?autoplay=1', bytes: 0, seconds: 30, embed: true } ) ], music: [] } ) ) } );
		await content.start();
		const page = media.querySelector( 'iframe' );
		expect( page.getAttribute( 'referrerpolicy' ) ).toBe( 'strict-origin' );
		expect( page.getAttribute( 'allow' ) ).toBe( 'autoplay; encrypted-media; picture-in-picture' );
		expect( page.getAttribute( 'sandbox' ) ).toBe( 'allow-scripts allow-same-origin allow-forms' );
		content.stop();
	} );

	it( 'reloads a page every so often while it shows', async () => {
		const { content, media } = setup( { request: () => answer( manifest( { items: [ entry( 3, 'page', { url: 'https://news.test/', bytes: 0, seconds: 120, reload: 30 } ) ], music: [] } ) ) } );
		await content.start();
		const page = media.querySelector( 'iframe' );
		page.src = 'about:blank';
		await vi.advanceTimersByTimeAsync( 30 * 1000 );
		expect( page.src ).toBe( 'https://news.test/' );
		content.stop();
	} );

	it( 'skips pages while the panel is offline', async () => {
		const items = [ entry( 3, 'page', { url: 'https://news.test/', bytes: 0, seconds: 30 } ), entry( 1, 'image' ) ];
		const { content, media } = setup( { request: () => answer( manifest( { items, music: [] } ) ) } );
		await content.start();
		expect( media.querySelector( 'iframe' ) ).not.toBe( null );
		content.offline( true );
		await flush();
		expect( media.querySelector( 'iframe' ) ).toBe( null );
		expect( media.querySelector( 'img' ) ).not.toBe( null );
		await vi.advanceTimersByTimeAsync( 10 * 1000 );
		await flush();
		expect( media.querySelector( 'img' ) ).not.toBe( null );
		content.offline( false );
		content.stop();
	} );

	it( 'plays an item only inside its window, and shows the location\'s name when nothing plays', async () => {
		const items = [ entry( 1, 'image', { from: '11:00', to: '12:00' } ) ];
		const { content, media } = setup( { request: () => answer( manifest( { items, music: [] } ) ) } );
		await content.start();
		await flush();
		expect( media.hidden ).toBe( true );
		vi.setSystemTime( new Date( '2026-12-07T14:00:00Z' ) );
		await vi.advanceTimersByTimeAsync( IDLE_CHECK );
		await flush();
		expect( media.hidden ).toBe( false );
		content.stop();
		expect( media.hidden ).toBe( true );
	} );

	it( 'reads an item\'s window on the site\'s clock, not the computer\'s (#266)', async () => {
		// The computer reads 10:00 in São Paulo; the site says 11:00.
		const items = [ entry( 1, 'image', { from: '11:00', to: '12:00' } ) ];
		const windowed = setup( { offset: 3600 * 1000, request: () => answer( manifest( { items, music: [] } ) ) } );
		await windowed.content.start();
		await flush();
		expect( windowed.media.hidden ).toBe( false );
		windowed.content.stop();

	} );

	it( 'drops a file the cache lost since the list was made', async () => {
		const { content, caches, media } = setup( { request: () => answer( manifest( { items: [ entry( 1, 'image' ), entry( 6, 'image' ) ], music: [] } ) ) } );
		await content.start();
		await flush();
		caches.store.delete( 'https://site.test/wp-content/uploads/6.jpg?waitcast-v=v6' );
		await vi.advanceTimersByTimeAsync( 10 * 1000 );
		await flush();
		expect( content.state().cached ).not.toContain( 'https://site.test/wp-content/uploads/6.jpg?waitcast-v=v6' );
		expect( media.querySelector( 'img' ) ).not.toBe( null );
		content.stop();
	} );

	it( 'plays from the site without Cache Storage, and nothing offline', async () => {
		const { content, media, fetch } = setup( { caches: false, request: () => answer( manifest( { items: [ entry( 1, 'image' ) ], music: [] } ) ) } );
		await content.start();
		await flush();
		expect( fetch ).not.toHaveBeenCalled();
		expect( media.querySelector( 'img' ).src ).toBe( 'https://site.test/wp-content/uploads/1.jpg' );
		// Without Cache Storage nothing downloads, so nothing is pending or left out.
		expect( content.report() ).toEqual( reported( 0, 0 ) );
		expect( content.media() ).toEqual( { downloading: false, progress: 1, full: false } );
		content.offline( true );
		await vi.advanceTimersByTimeAsync( 10 * 1000 );
		expect( media.hidden ).toBe( true );
		content.stop();
	} );

	it( 'moves to a new stage the panel mounts', async () => {
		const { content } = setup();
		await content.start();
		await flush();
		const media = document.createElement( 'div' );
		content.attach( { media, playlist: null } );
		await flush();
		expect( media.querySelector( 'img' ) ).not.toBe( null );
		content.stop();
	} );
} );

describe( 'the music', () => {
	it( 'names a track by what the panel shows of its name, artist and album', async () => {
		const music = [ entry( 4, 'music', { seconds: 180, title: 'Song', artist: 'Band', album: 'Tour' } ) ];
		const { content, playlist } = setup( { request: () => answer( manifest( { items: [], music } ), 200, '"e1"' ) } );
		await content.start();
		await flush();
		expect( playlist.textContent ).toBe( 'Song · Band' );
		content.attach( { media: document.createElement( 'div' ), playlist, track: { title: false, artist: true, album: true } } );
		expect( playlist.textContent ).toBe( 'Band · Tour' );
		content.attach( { media: document.createElement( 'div' ), playlist, track: { title: true, artist: true, album: true } } );
		expect( playlist.textContent ).toBe( 'Song · Band · Tour' );
		content.stop();
	} );

	it( 'fills the name slot beside the note, and shows "Now playing" only when the panel turns it on', async () => {
		const music = [ entry( 4, 'music', { seconds: 180, title: 'Song', artist: 'Band' } ) ];
		const { content, playlist } = setup( { request: () => answer( manifest( { items: [], music } ), 200, '"e1"' ) } );
		playlist.innerHTML = '<svg class="waitcast-icon"></svg><span data-waitcast-track="lead" hidden>Now playing:</span><span data-waitcast-track="name"></span>';
		const lead = playlist.querySelector( '[data-waitcast-track="lead"]' );
		const slot = playlist.querySelector( '[data-waitcast-track="name"]' );
		await content.start();
		await flush();
		expect( playlist.hidden ).toBe( false );
		expect( slot.textContent ).toBe( 'Song · Band' );
		expect( playlist.querySelector( 'svg' ) ).not.toBe( null );
		expect( lead.hidden ).toBe( true );
		content.attach( { media: document.createElement( 'div' ), playlist, track: { title: true, artist: true, lead: true } } );
		expect( lead.hidden ).toBe( false );
		expect( slot.textContent ).toBe( 'Song · Band' );
		content.stop();
	} );

	it( 'plays the tracks in turn and names the track', async () => {
		const { content, playlist } = setup();
		await content.start();
		await flush();
		const audio = FakeAudio.last;
		expect( audio.paused ).toBe( false );
		expect( audio.src ).toMatch( /^blob:wc-/ );
		expect( playlist.hidden ).toBe( false );
		expect( playlist.textContent ).toBe( 'Item 4' );
		audio.emit( 'ended' );
		await flush();
		expect( playlist.textContent ).toBe( 'Item 5' );
		audio.emit( 'ended' );
		await flush();
		expect( playlist.textContent ).toBe( 'Item 4' );
		content.stop();
		expect( playlist.hidden ).toBe( true );
		expect( audio.src ).toBe( '' );
		expect( audio.loads ).toBe( 1 );
	} );

	it( 'pauses on a call and resumes when the voice is done, or after the hold', async () => {
		const { content } = setup();
		await content.start();
		await flush();
		const audio = FakeAudio.last;
		content.hold();
		expect( audio.paused ).toBe( true );
		content.release();
		expect( audio.paused ).toBe( false );
		content.hold();
		await vi.advanceTimersByTimeAsync( MUSIC_HOLD );
		expect( audio.paused ).toBe( false );
		content.release();
		expect( content.state().held ).toBe( false );
		content.stop();
	} );

	it( 'tests the content with ten seconds from the middle of a downloaded track, at the level asked, then goes on (#321)', async () => {
		const { content } = setup();
		await content.start();
		await flush();
		const music = FakeAudio.last;
		expect( music.paused ).toBe( false );
		const done = content.sample( 0.5 );
		await flush();
		const sampler = FakeAudio.last;
		expect( sampler ).not.toBe( music );
		expect( music.paused ).toBe( true );
		expect( sampler.src ).toMatch( /^blob:wc-/ );
		expect( sampler.volume ).toBe( 0.5 );
		sampler.duration = 200;
		sampler.onloadedmetadata();
		expect( sampler.currentTime ).toBe( ( 200 - SAMPLE_SECONDS ) / 2 );
		expect( sampler.paused ).toBe( false );
		// The music does not come back while the test plays, past MUSIC_HOLD.
		await vi.advanceTimersByTimeAsync( SAMPLE_SECONDS * 1000 - 1 );
		expect( music.paused ).toBe( true );
		await vi.advanceTimersByTimeAsync( 1 );
		await done;
		expect( sampler.paused ).toBe( true );
		expect( music.paused ).toBe( false );
		expect( content.state().held ).toBe( false );

		// A short track plays from its start; one that never loads gives up.
		const again = content.sample( 0.4 );
		await flush();
		sampler.duration = 6;
		sampler.currentTime = 0;
		sampler.onloadedmetadata();
		expect( sampler.currentTime ).toBe( 0 );
		await vi.advanceTimersByTimeAsync( SAMPLE_SECONDS * 1000 );
		await again;
		const stuck = content.sample( 0.4 );
		await vi.advanceTimersByTimeAsync( SAMPLE_WAIT );
		await stuck;
		expect( content.state().held ).toBe( false );
		content.stop();
	} );

	it( 'shows the sound button when the browser refuses the test, and plays a reference tone with no track (#321)', async () => {
		const button = document.createElement( 'button' );
		button.setAttribute( 'data-wc-panel', 'sound' );
		button.hidden = true;
		document.body.appendChild( button );
		const { content } = setup();
		await content.start();
		await flush();
		FakeAudio.blocked = true;
		const done = content.sample( 0.6 );
		await flush();
		FakeAudio.last.duration = 100;
		FakeAudio.last.onloadedmetadata();
		await flush();
		await done;
		expect( button.hidden ).toBe( false );
		expect( content.state().held ).toBe( false );
		button.remove();
		content.stop();

		const bare = setup( { request: () => answer( manifest( { music: [] } ) ) } );
		await bare.content.start();
		await flush();
		await expect( bare.content.sample( 0.5 ) ).resolves.toBeUndefined();

		const tones = [];
		const context = {
			state: 'suspended',
			currentTime: 0,
			destination: {},
			resume: vi.fn( () => Promise.resolve() ),
			createOscillator: () => ( { frequency: {}, connect: () => {}, start: () => tones.push( 'start' ), stop: ( at ) => tones.push( at ) } ),
			createGain: () => ( { gain: { value: 0 }, connect: () => {} } ),
		};
		const toned = setup( { request: () => answer( manifest( { music: [] } ) ) } );
		toned.env.AudioContext = function () {
			return context;
		};
		await toned.content.start();
		await flush();
		const played = toned.content.sample( 0.5 );
		expect( context.resume ).toHaveBeenCalled();
		expect( tones ).toEqual( [ 'start', REFERENCE_SECONDS ] );
		await vi.advanceTimersByTimeAsync( REFERENCE_SECONDS * 1000 );
		await played;
		expect( loudness( [ tone( REFERENCE_PEAK, 3 ) ], MEASURE_RATE ).lufs ).toBeCloseTo( GAIN_TARGET, 0 );
	} );

	it( 'pauses the media and the music for a panel message, and goes on after it', async () => {
		const { content, media } = setup( { request: () => answer( manifest( { items: [ entry( 2, 'video' ), entry( 1, 'image' ) ], music: [ entry( 4, 'music' ) ] } ) ) } );
		await content.start();
		await flush();
		const audio = FakeAudio.last;
		const video = media.querySelector( 'video' );
		const paused = vi.spyOn( video, 'pause' ).mockImplementation( () => {} );
		content.quiet( true );
		content.quiet( true );
		expect( paused ).toHaveBeenCalledTimes( 1 );
		expect( audio.paused ).toBe( true );
		expect( content.state().quiet ).toBe( true );

		// No item moves while it shows, and a call that ends keeps it quiet.
		await vi.advanceTimersByTimeAsync( 60 * 1000 );
		expect( media.querySelector( 'video' ) ).toBe( video );
		content.hold();
		content.release();
		expect( audio.paused ).toBe( true );
		content.advance();
		expect( media.querySelector( 'video' ) ).toBe( video );

		content.quiet( false );
		await flush();
		expect( audio.paused ).toBe( false );
		expect( media.querySelector( 'img' ) ).not.toBe( null );

		// After a call holds the music, the message's end leaves it held.
		content.hold();
		content.quiet( true );
		content.quiet( false );
		expect( audio.paused ).toBe( true );
		content.stop();
	} );

	it( 'waits for a touch where the browser blocks sound, showing the sound button', async () => {
		const button = document.createElement( 'button' );
		button.setAttribute( 'data-wc-panel', 'sound' );
		button.hidden = true;
		document.body.append( button );
		FakeAudio.blocked = true;
		const { content } = setup();
		await content.start();
		await flush();
		const audio = FakeAudio.last;
		expect( audio.paused ).toBe( true );
		expect( button.hidden ).toBe( false );
		FakeAudio.blocked = false;
		document.dispatchEvent( new Event( 'pointerdown' ) );
		expect( audio.paused ).toBe( false );
		expect( button.hidden ).toBe( true );
		content.stop();
		button.remove();
	} );

	it( 'clears the track\'s name when the device cannot play it', async () => {
		const { content, playlist } = setup();
		await content.start();
		await flush();
		expect( playlist.textContent ).not.toBe( '' );
		FakeAudio.last.emit( 'error' );
		expect( playlist.textContent ).toBe( '' );
		expect( playlist.hidden ).toBe( true );
		content.stop();
	} );

	it( 'stops when no track plays now and tries again later', async () => {
		const music = [ entry( 4, 'music', { from: '11:00', to: '12:00' } ) ];
		const { content, playlist } = setup( { request: () => answer( manifest( { items: [], music } ) ) } );
		await content.start();
		await flush();
		expect( content.state().track ).toBe( null );
		vi.setSystemTime( new Date( '2026-12-07T14:00:00Z' ) );
		await vi.advanceTimersByTimeAsync( IDLE_CHECK );
		await flush();
		expect( playlist.textContent ).toBe( 'Item 4' );
		content.stop();
	} );

	it( 'skips a track that will not load', async () => {
		const { content } = setup();
		await content.start();
		await flush();
		FakeAudio.last.emit( 'error' );
		await vi.advanceTimersByTimeAsync( IDLE_CHECK );
		await flush();
		expect( content.state().track.id ).toBe( 5 );
		content.stop();
	} );

	it( 'fades for a share of the track, within bounds, and not at all under 20 seconds', () => {
		expect( fadeFor( NaN ) ).toBe( 0 );
		expect( fadeFor( 19.9 ) ).toBe( 0 );
		expect( fadeFor( 20 ) ).toBe( 1000 );
		expect( fadeFor( 60 ) ).toBe( 3000 );
		expect( fadeFor( 300 ) ).toBe( 4000 );
	} );

	it( 'makes the next track ready before the end and crossfades into it', async () => {
		const { content, playlist, env } = setup();
		await content.start();
		await flush();
		const first = FakeAudio.last;
		first.duration = 180;
		first.currentTime = 180 - PREPARE_AHEAD - 1;
		first.emit( 'timeupdate' );
		await flush();
		expect( content.state().prepared ).toBe( null );
		first.currentTime = 180 - PREPARE_AHEAD;
		first.emit( 'timeupdate' );
		await flush();
		const next = FakeAudio.last;
		expect( next ).not.toBe( first );
		expect( next.src ).toMatch( /^blob:wc-/ );
		expect( next.paused ).toBe( true );
		expect( content.state().prepared ).toBe( 5 );
		expect( playlist.textContent ).toBe( 'Item 4' );
		const made = env.URL.createObjectURL.mock.calls.length;
		const firstUrl = first.src;

		// 180 s fades for 4 s; with 3.5 s left it fades over what is left.
		first.currentTime = 176.5;
		first.emit( 'timeupdate' );
		expect( content.state().fading ).toBe( true );
		expect( playlist.textContent ).toBe( 'Item 5' );
		expect( next.paused ).toBe( false );
		expect( next.volume ).toBe( 0 );
		expect( first.paused ).toBe( false );
		// The old track ending mid-fade starts nothing.
		first.emit( 'ended' );
		expect( content.state().track.id ).toBe( 5 );
		await vi.advanceTimersByTimeAsync( 1750 );
		expect( next.volume ).toBeCloseTo( CONTENT_VOLUME * Math.SQRT1_2, 1 );
		expect( first.volume ).toBeCloseTo( CONTENT_VOLUME * Math.SQRT1_2, 1 );
		await vi.advanceTimersByTimeAsync( 1750 + MUSIC_FADE_STEP );
		expect( content.state().fading ).toBe( false );
		expect( first.paused ).toBe( true );
		expect( first.src ).toBe( '' );
		expect( first.loads ).toBe( 1, 'The old track\'s buffer is let go at once.' );
		expect( next.volume ).toBe( CONTENT_VOLUME );
		expect( CONTENT_VOLUME ).toBe( 0.7, 'Without a volume on the page, the content plays at the setting\'s default (#283).' );
		expect( env.URL.revokeObjectURL ).toHaveBeenCalledWith( firstUrl );
		expect( env.URL.createObjectURL.mock.calls.length ).toBe( made );

		// The order goes on: after 5 comes 4, in the other player.
		next.duration = 200;
		next.currentTime = 200 - PREPARE_AHEAD;
		next.emit( 'timeupdate' );
		await flush();
		expect( content.state().prepared ).toBe( 4 );
		expect( first.src ).toMatch( /^blob:wc-/ );
		content.stop();
	} );

	it( 'ends a crossfade at once when a call holds the music', async () => {
		const { content } = setup();
		await content.start();
		await flush();
		const first = FakeAudio.last;
		first.duration = 180;
		first.currentTime = 178;
		first.emit( 'timeupdate' );
		await flush();
		const next = FakeAudio.last;
		first.emit( 'timeupdate' );
		expect( content.state().fading ).toBe( true );
		content.hold();
		expect( content.state().fading ).toBe( false );
		expect( first.paused ).toBe( true );
		expect( first.src ).toBe( '' );
		expect( next.paused ).toBe( true );
		expect( next.volume ).toBe( CONTENT_VOLUME );
		content.release();
		expect( next.paused ).toBe( false );
		expect( first.paused ).toBe( true );
		content.stop();
	} );

	it( 'changes without a gap where the volume cannot be set, and without a fade', async () => {
		class FixedVolume extends FakeAudio {
			get volume() {
				return 1;
			}

			set volume( value ) {}
		}
		const { content, playlist, env } = setup();
		env.Audio = FixedVolume;
		await content.start();
		await flush();
		const first = FakeAudio.last;
		first.duration = 180;
		first.currentTime = 178;
		first.emit( 'timeupdate' );
		await flush();
		const next = FakeAudio.last;
		first.emit( 'timeupdate' );
		expect( content.state().fading ).toBe( false );
		expect( playlist.textContent ).toBe( 'Item 4' );
		const made = env.URL.createObjectURL.mock.calls.length;
		first.emit( 'ended' );
		expect( playlist.textContent ).toBe( 'Item 5' );
		expect( next.paused ).toBe( false );
		expect( first.src ).toBe( '' );
		expect( env.URL.createObjectURL.mock.calls.length ).toBe( made );
		content.stop();
	} );

	it( 'plays a short track to its end and changes without a fade', async () => {
		const { content, playlist } = setup();
		await content.start();
		await flush();
		const first = FakeAudio.last;
		first.duration = 15;
		first.currentTime = 14;
		first.emit( 'timeupdate' );
		await flush();
		first.emit( 'timeupdate' );
		expect( content.state().fading ).toBe( false );
		first.emit( 'ended' );
		expect( playlist.textContent ).toBe( 'Item 5' );
		expect( FakeAudio.last.paused ).toBe( false );
		content.stop();
	} );

	it( 'reads the next track again when the prepared one no longer plays', async () => {
		let music = [ entry( 4, 'music' ), entry( 5, 'music' ), entry( 6, 'music' ) ];
		const { content, playlist } = setup( { request: () => answer( manifest( { items: [], music } ) ) } );
		await content.start();
		await flush();
		const first = FakeAudio.last;
		first.duration = 180;
		first.currentTime = 170;
		first.emit( 'timeupdate' );
		await flush();
		expect( content.state().prepared ).toBe( 5 );
		music = [ entry( 4, 'music' ), entry( 6, 'music' ) ];
		await content.poll();
		await flush();
		first.emit( 'ended' );
		await flush();
		expect( content.state().prepared ).toBe( null );
		expect( FakeAudio.last.loads ).toBe( 1, 'The dropped track\'s buffer is let go at once.' );
		expect( playlist.textContent ).toBe( 'Item 6' );
		content.stop();
	} );

	it( 'leaves the playlist alone when the configuration hides it', async () => {
		const { content } = setup();
		const media = document.createElement( 'div' );
		content.attach( { media, playlist: null } );
		await content.start();
		await flush();
		expect( content.state().track.id ).toBe( 4 );
		content.stop();
	} );
} );

describe( 'wiring', () => {
	afterEach( () => {
		delete window.WaitCast;
		delete window.waitcastPanel;
		delete window.Audio;
	} );

	it( 'boots on the page, follows the panel\'s events and reports through the device', async () => {
		window.Audio = FakeAudio;
		window.waitcastPanel = { timezone: 'America/Sao_Paulo' };
		window.fetch = vi.fn( async ( url ) => served( url ) );
		let reporter = null;
		const items = [ entry( 3, 'page', { url: 'https://news.test/', bytes: 0, seconds: 30 } ) ];
		const music = [ entry( 4, 'music' ) ];
		window.WaitCast = {
			lastHour,
			signal: Signals,
			ticker: Ticker,
			cards: Cards,
			music: Music,
			plan: Plan,
			device: {
				device: () => null,
				request: vi.fn( () => answer( manifest( { items, music } ), 200, '"w"' ) ),
				report: ( fn ) => {
					reporter = fn;
				},
			},
		};
		// Run under its real name, without module, as the browser loads it.
		runInThisContext( readFileSync( path, 'utf8' ), { filename: path } );
		expect( window.WaitCast.device.request ).not.toHaveBeenCalled();

		const media = document.createElement( 'div' );
		document.dispatchEvent( new CustomEvent( 'waitcast:device', { detail: { kind: 'issuer' } } ) );
		expect( reporter ).toBe( null );
		document.dispatchEvent( new CustomEvent( 'waitcast:stage', { detail: { media, playlist: null } } ) );
		const said = [];
		document.addEventListener( 'waitcast:media', ( event ) => said.push( event.detail ) );
		document.dispatchEvent( new CustomEvent( 'waitcast:device', { detail: { kind: 'panel' } } ) );
		await flush();
		expect( reporter() ).toEqual( reported( 0, 0 ) );
		// The media's state reaches the panel's glyphs once, unchanged after (#238).
		expect( said ).toEqual( [ { downloading: false, progress: 1, full: false } ] );
		expect( media.querySelector( 'iframe' ) ).not.toBe( null );

		const audio = FakeAudio.last;
		document.dispatchEvent( new CustomEvent( 'waitcast:call', { detail: {} } ) );
		expect( audio.paused ).toBe( true );
		document.dispatchEvent( new CustomEvent( 'waitcast:speaking', { detail: true } ) );
		expect( audio.paused ).toBe( true );
		document.dispatchEvent( new CustomEvent( 'waitcast:speaking', { detail: false } ) );
		expect( audio.paused ).toBe( false );
		// A test call from Devices holds it the same way (#321).
		document.dispatchEvent( new CustomEvent( 'waitcast:sound-test', { detail: { id: 't1' } } ) );
		expect( audio.paused ).toBe( true );
		document.dispatchEvent( new CustomEvent( 'waitcast:speaking', { detail: false } ) );
		expect( audio.paused ).toBe( false );

		document.dispatchEvent( new CustomEvent( 'waitcast:offline', { detail: true } ) );
		expect( media.hidden ).toBe( true );

		const moved = document.createElement( 'div' );
		document.dispatchEvent( new CustomEvent( 'waitcast:offline', { detail: false } ) );
		document.dispatchEvent( new CustomEvent( 'waitcast:stage', { detail: { media: moved, playlist: null } } ) );
		expect( moved.querySelector( 'iframe' ) ).not.toBe( null );

		document.dispatchEvent( new CustomEvent( 'waitcast:message', { detail: { id: 'm1' } } ) );
		expect( audio.paused ).toBe( true );
		document.dispatchEvent( new CustomEvent( 'waitcast:message', { detail: null } ) );
		expect( audio.paused ).toBe( false );

		// An emergency (#215) holds it too, through a message that leaves.
		document.dispatchEvent( new CustomEvent( 'waitcast:emergency', { detail: { id: 'e1' } } ) );
		expect( audio.paused ).toBe( true );
		document.dispatchEvent( new CustomEvent( 'waitcast:message', { detail: { id: 'm2' } } ) );
		document.dispatchEvent( new CustomEvent( 'waitcast:message', { detail: null } ) );
		expect( audio.paused ).toBe( true );
		document.dispatchEvent( new CustomEvent( 'waitcast:emergency', { detail: null } ) );
		expect( audio.paused ).toBe( false );
	} );
} );

const FIGURES_TEMPLATE = '<template data-waitcast-figures><article class="wc-figures">'
	+ '<h2 data-wc-figures="title">Today at this reception</h2>'
	+ '<div><strong data-wc-figures="served"></strong><span>tickets served</span></div>'
	+ '<div data-wc-figures="wait-block"><small>about</small> <strong data-wc-figures="wait"></strong> <small>min</small></div>'
	+ '</article></template>';

describe( 'today\'s figures (#186)', () => {
	beforeEach( () => {
		document.body.innerHTML = FIGURES_TEMPLATE;
	} );

	afterEach( () => {
		document.body.innerHTML = '';
	} );

	const figures = ( extra ) => entry( 5, 'figures', Object.assign( { url: '', bytes: 0, seconds: 15, title: '' }, extra || {} ) );

	it( 'waits for the board\'s numbers, then draws them live and keeps the default title', async () => {
		const { content, media, fetch } = setup( { request: () => answer( manifest( { items: [ figures() ], music: [] } ), 200, '"e1"' ) } );
		await content.start();
		await flush();
		expect( fetch ).not.toHaveBeenCalled();
		expect( media.querySelector( '.wc-figures' ) ).toBe( null );

		content.figures( { served: 0, wait: null } );
		await vi.advanceTimersByTimeAsync( IDLE_CHECK );
		expect( media.querySelector( '.wc-figures' ) ).toBe( null );

		content.figures( { served: 4, wait: null } );
		await vi.advanceTimersByTimeAsync( IDLE_CHECK );
		const card = media.querySelector( '.wc-figures' );
		expect( card ).not.toBe( null );
		expect( card.querySelector( '[data-wc-figures="title"]' ).textContent ).toBe( 'Today at this reception' );
		expect( card.querySelector( '[data-wc-figures="served"]' ).textContent ).toBe( '4' );
		expect( card.querySelector( '[data-wc-figures="wait-block"]' ).hidden ).toBe( true );

		content.figures( { served: 5, wait: 7 } );
		expect( card.querySelector( '[data-wc-figures="served"]' ).textContent ).toBe( '5' );
		expect( card.querySelector( '[data-wc-figures="wait"]' ).textContent ).toBe( '7' );
		expect( card.querySelector( '[data-wc-figures="wait-block"]' ).hidden ).toBe( false );
		expect( content.state().figures ).toEqual( { served: 5, wait: 7 } );
		content.stop();
	} );

	it( 'takes its own title, and is skipped offline or without a template', async () => {
		const { content, media } = setup( { request: () => answer( manifest( { items: [ figures( { title: 'Our day' } ) ], music: [] } ), 200, '"e1"' ) } );
		content.figures( { served: 2, wait: 3 } );
		await content.start();
		await flush();
		expect( media.querySelector( '[data-wc-figures="title"]' ).textContent ).toBe( 'Our day' );

		content.offline( true );
		await vi.advanceTimersByTimeAsync( 15 * 1000 );
		expect( media.querySelector( '.wc-figures' ) ).toBe( null );
		content.offline( false );
		await vi.advanceTimersByTimeAsync( IDLE_CHECK );
		expect( media.querySelector( '.wc-figures' ) ).not.toBe( null );

		content.figures( null );
		expect( content.state().figures ).toBe( null );
		content.stop();

		document.body.innerHTML = '';
		const bare = setup( { request: () => answer( manifest( { items: [ figures(), entry( 1, 'image' ) ], music: [] } ), 200, '"e1"' ) } );
		bare.content.figures( { served: 2, wait: null } );
		await bare.content.start();
		await flush();
		await flush();
		expect( bare.media.querySelector( 'img.wc-panel-image' ) ).not.toBe( null );
		bare.content.stop();
	} );

	it( 'leaves the figures out of the files', () => {
		expect( files( manifest( { items: [ figures() ], music: [] } ) ) ).toEqual( [] );
	} );
} );

describe( 'the play rule (#189)', () => {
	const rule = ( id, when, waiting ) => entry( id, 'image', { when, waiting: waiting || 0 } );

	it( 'applies the rule when the next item or track is picked, never in the middle of one', async () => {
		const { content, media, playlist } = setup( {
			request: () => answer( manifest( {
				items: [ entry( 1, 'image', { when: 'open' } ), entry( 2, 'image', { when: 'closed' } ) ],
				music: [ entry( 4, 'music', { when: 'open' } ), entry( 5, 'music', { when: 'closed' } ) ],
			} ) ),
		} );
		content.status( { phase: 'open', waiting: 1 } );
		await content.start();
		await flush();
		expect( content.state().shown.id ).toBe( 1 );
		expect( playlist.textContent ).toBe( 'Item 4' );

		content.status( { phase: 'closed', waiting: 0 } );
		expect( content.state().shown.id ).toBe( 1, 'What shows keeps its time.' );
		expect( content.state().status ).toEqual( { phase: 'closed', waiting: 0, dark: false } );
		await vi.advanceTimersByTimeAsync( 10 * 1000 );
		expect( content.state().shown.id ).toBe( 2 );
		FakeAudio.last.emit( 'ended' );
		await flush();
		expect( playlist.textContent ).toBe( 'Item 5' );

		content.status( null );
		expect( content.state().status ).toBe( null );
		await vi.advanceTimersByTimeAsync( 10 * 1000 );
		expect( media.hidden ).toBe( true, 'Before a board, only always plays.' );
		content.stop();
	} );

	it( 'follows the panel\'s status event, kept for a player made after it', async () => {
		window.Audio = FakeAudio;
		window.waitcastPanel = { timezone: 'America/Sao_Paulo' };
		window.fetch = vi.fn( async ( url ) => served( url ) );
		const items = [ entry( 1, 'image', { when: 'closed', url: '', bytes: 0 } ), entry( 3, 'page', { url: 'https://news.test/', bytes: 0, seconds: 30, when: 'closed' } ) ];
		window.WaitCast = {
			lastHour,
			signal: Signals,
			ticker: Ticker,
			cards: Cards,
			music: Music,
			plan: Plan,
			device: {
				device: () => null,
				request: vi.fn( () => answer( manifest( { items: [ items[ 1 ] ], music: [] } ), 200, '"s"' ) ),
			},
		};
		runInThisContext( readFileSync( path, 'utf8' ), { filename: path } );
		document.dispatchEvent( new CustomEvent( 'waitcast:status', { detail: { phase: 'closed', waiting: 0 } } ) );
		const media = document.createElement( 'div' );
		const playing = [];
		const hear = ( event ) => playing.push( event.detail );
		document.addEventListener( 'waitcast:playing', hear );
		document.dispatchEvent( new CustomEvent( 'waitcast:stage', { detail: { media, playlist: null } } ) );
		document.dispatchEvent( new CustomEvent( 'waitcast:device', { detail: { kind: 'panel' } } ) );
		await flush();
		expect( media.querySelector( 'iframe' ) ).not.toBe( null );
		// The console reads the player's state, and nothing else (#256).
		expect( Object.keys( window.WaitCast.content ) ).toEqual( [ 'state' ] );
		expect( window.WaitCast.content.state().step.name ).toBe( 'placed' );
		document.dispatchEvent( new CustomEvent( 'waitcast:status', { detail: null } ) );
		await vi.advanceTimersByTimeAsync( 30 * 1000 );
		expect( media.hidden ).toBe( true );
		// The panel hears each change of the stage, once (#239).
		await vi.advanceTimersByTimeAsync( 30 * 1000 );
		document.removeEventListener( 'waitcast:playing', hear );
		expect( playing ).toEqual( [ true, false ] );
		delete window.WaitCast;
		delete window.waitcastPanel;
		delete window.Audio;
	} );
} );

describe( 'a video with its sound (#188)', () => {
	let played;
	let paused;
	let refuse;
	beforeEach( () => {
		played = [];
		paused = [];
		refuse = false;
		vi.spyOn( window.HTMLMediaElement.prototype, 'play' ).mockImplementation( function () {
			played.push( this.muted );
			return refuse && ! this.muted ? Promise.reject( new Error( 'NotAllowedError' ) ) : Promise.resolve();
		} );
		vi.spyOn( window.HTMLMediaElement.prototype, 'pause' ).mockImplementation( function () {
			paused.push( this );
		} );
	} );
	afterEach( () => {
		vi.restoreAllMocks();
	} );

	const start = async ( sound, volume ) => {
		const ctx = setup( {
			caches: false,
			volume,
			request: () => answer( manifest( {
				items: [ entry( 2, 'video', { sound } ), entry( 1, 'image' ) ],
				music: [ entry( 4, 'music' ) ],
			} ) ),
		} );
		await ctx.content.start();
		await flush();
		return ctx;
	};

	it( 'plays its sound and the music at the page\'s content volume (#283)', async () => {
		const { media } = await start( true, 0.4 );
		expect( media.querySelector( 'video' ).volume ).toBe( 0.4 );
		expect( FakeAudio.last.volume ).toBe( 0.4 );
	} );

	it( 'reads a content volume only within 0–1, the default otherwise (#283)', () => {
		expect( contentVolume( 0.3 ) ).toBe( 0.3 );
		expect( contentVolume( 0 ) ).toBe( CONTENT_VOLUME );
		expect( contentVolume( 1.5 ) ).toBe( CONTENT_VOLUME );
		expect( contentVolume( undefined ) ).toBe( CONTENT_VOLUME );
	} );

	it( 'pauses the music while it plays and gives the sound back when it ends', async () => {
		const { content, media, playlist } = await start( true );
		const video = media.querySelector( 'video' );
		expect( video.muted ).toBe( false );
		expect( video.hasAttribute( 'muted' ) ).toBe( false );
		expect( played ).toEqual( [ false ] );
		expect( content.state().voiced ).toBe( true );
		expect( FakeAudio.last.paused ).toBe( true );
		expect( playlist.hidden ).toBe( true, 'No track is named while nobody hears it (#677).' );

		video.dispatchEvent( new Event( 'ended' ) );
		await flush();
		expect( media.querySelector( 'img' ) ).not.toBe( null );
		expect( content.state().voiced ).toBe( false );
		expect( FakeAudio.last.paused ).toBe( false );
		expect( playlist.hidden ).toBe( false, 'The name comes back with the music.' );
		expect( playlist.textContent ).not.toBe( '' );
		content.stop();
	} );

	it( 'leaves the music alone under a muted video', async () => {
		const { content, media, playlist } = await start( false );
		const video = media.querySelector( 'video' );
		expect( video.muted ).toBe( true );
		expect( played ).toEqual( [] );
		expect( FakeAudio.last.paused ).toBe( false );
		expect( playlist.hidden ).toBe( false );
		content.hold();
		expect( paused ).toEqual( [], 'A muted video plays through a call.' );
		expect( playlist.hidden ).toBe( false, 'A call only holds the music, so its name stays (#677).' );
		content.release();
		content.stop();
	} );

	it( 'waits with the music through a call, its time held, and both go on after the voice', async () => {
		const { content, media } = await start( true );
		const video = media.querySelector( 'video' );
		await vi.advanceTimersByTimeAsync( 10 * 1000 );
		content.hold();
		expect( paused ).toEqual( [ video ] );
		await vi.advanceTimersByTimeAsync( 25 * 1000 );
		expect( media.querySelector( 'video' ) ).toBe( video, 'The paused video keeps its place.' );
		content.release();
		expect( played ).toEqual( [ false, false ] );
		expect( FakeAudio.last.paused ).toBe( true, 'The music still waits for the video.' );
		await vi.advanceTimersByTimeAsync( 14 * 1000 );
		expect( media.querySelector( 'video' ) ).toBe( video );
		await vi.advanceTimersByTimeAsync( 1000 );
		expect( media.querySelector( 'img' ) ).not.toBe( null, 'The rest of its time, then the next item.' );
		expect( FakeAudio.last.paused ).toBe( false );
		content.stop();
	} );

	it( 'plays muted with the music where the browser refuses its sound', async () => {
		refuse = true;
		const { content, media } = await start( true );
		const video = media.querySelector( 'video' );
		expect( video.muted ).toBe( true );
		expect( video.hasAttribute( 'muted' ) ).toBe( true );
		expect( played ).toEqual( [ false, true ] );
		expect( content.state().voiced ).toBe( false );
		expect( FakeAudio.last.paused ).toBe( false );
		content.stop();
	} );

	it( 'gives the next item the sound after a panel message', async () => {
		const { content, media } = await start( true );
		content.quiet( true );
		expect( FakeAudio.last.paused ).toBe( true );
		content.quiet( false );
		await flush();
		expect( media.querySelector( 'img' ) ).not.toBe( null );
		expect( content.state().voiced ).toBe( false );
		expect( FakeAudio.last.paused ).toBe( false );
		content.stop();
	} );
} );

describe( 'a shuffled screen list (#192)', () => {
	const list = [ entry( 1, 'image' ), entry( 2, 'image' ), entry( 3, 'image' ) ];

	it( 'shuffles the player only when the manifest asks, and keeps the dots on the round', async () => {
		const marks = ( root ) => Array.from( root.querySelectorAll( 'li' ) ).map( ( li ) => li.className );
		const { content, media } = setup( {
			caches: false,
			random: () => 0.99,
			request: () => answer( manifest( { order: 'random', items: list, music: [] } ), 200, '"e1"' ),
		} );
		await content.start();
		await flush();
		const seen = [ content.state().shown.id ];
		expect( marks( media.querySelector( '.wc-content-dots' ) ) ).toEqual( [ 'is-current', '', '' ] );
		for ( let i = 0; i < 5; i++ ) {
			await vi.advanceTimersByTimeAsync( 10 * 1000 );
			seen.push( content.state().shown.id );
		}
		expect( seen ).toEqual( [ 3, 2, 1, 3, 2, 1 ] );
		expect( marks( media.querySelector( '.wc-content-dots' ) ) ).toEqual( [ '', '', 'is-current' ] );
		content.stop();
		window.localStorage.clear();

		const plain = setup( {
			caches: false,
			random: () => 0.99,
			request: () => answer( manifest( { items: list, music: [] } ), 200, '"e1"' ),
		} );
		await plain.content.start();
		await flush();
		expect( plain.content.state().shown.id ).toBe( 1, 'In order stays as it was.' );
		plain.content.stop();
	} );

	it( 'shuffles the music by its own order, apart from the screen list (#194)', async () => {
		const music = [ entry( 4, 'music' ), entry( 5, 'music' ), entry( 6, 'music' ) ];
		const { content, playlist } = setup( {
			caches: false,
			random: () => 0.99,
			request: () => answer( manifest( { music_order: 'random', items: list, music } ), 200, '"e1"' ),
		} );
		await content.start();
		await flush();
		expect( content.state().shown.id ).toBe( 1, 'The screen list stays in order.' );
		const heard = [ playlist.textContent ];
		for ( let i = 0; i < 5; i++ ) {
			FakeAudio.last.emit( 'ended' );
			await flush();
			heard.push( playlist.textContent );
		}
		expect( heard ).toEqual( [ 'Item 6', 'Item 5', 'Item 4', 'Item 6', 'Item 5', 'Item 4' ] );
		content.stop();
	} );
} );

const COUNTDOWN_TEMPLATE = '<template data-waitcast-countdown><article class="wc-countdown">'
	+ '<h2 data-wc-countdown="title"></h2>'
	+ '<ol data-wc-countdown="parts" data-unit-day="day" data-unit-days="days" data-unit-hour="hour" data-unit-hours="hours"'
	+ ' data-unit-minute="minute" data-unit-minutes="minutes" data-unit-second="second" data-unit-seconds="seconds"></ol>'
	+ '<p data-wc-countdown="text" hidden></p>'
	+ '</article></template>';

describe( 'a countdown (#196)', () => {
	const parts = ( left, show ) => countdownParts( left, show ).map( ( part ) => part.value + ' ' + part.unit ).join( ', ' );
	const DAY = 86400;
	const left = 5 * DAY + 3 * 3600 + 4 * 60 + 9;

	it( 'shows the units its choice names, and hours to seconds under a day', () => {
		expect( parts( left, 'd' ) ).toBe( '5 day' );
		expect( parts( left, 'dh' ) ).toBe( '5 day, 3 hour' );
		expect( parts( left, 'dhm' ) ).toBe( '5 day, 3 hour, 4 minute' );
		expect( parts( left, 'dhms' ) ).toBe( '5 day, 3 hour, 4 minute, 9 second' );
		expect( parts( left, 'hms' ) ).toBe( '123 hour, 4 minute, 9 second', 'The days turn into hours.' );
		for ( const show of [ 'd', 'dh', 'dhm', 'dhms', 'hms' ] ) {
			expect( parts( 3 * 3600 + 5, show ) ).toBe( '3 hour, 0 minute, 5 second' );
		}
		expect( parts( DAY, 'd' ) ).toBe( '1 day' );
		expect( parts( -5, 'dh' ) ).toBe( '0 hour, 0 minute, 0 second' );
		expect( parts( left, 'unknown' ) ).toBe( '5 day' );
	} );

	describe( 'on the panel', () => {
		beforeEach( () => {
			document.body.innerHTML = COUNTDOWN_TEMPLATE;
		} );

		afterEach( () => {
			document.body.innerHTML = '';
		} );

		const countdown = ( target, show, text ) => entry( 6, 'countdown', { url: '', bytes: 0, seconds: 15, title: 'Enrolment', countdown: { target, show, text } } );
		const now = () => Math.floor( Date.now() / 1000 );
		const read = ( media ) => Array.from( media.querySelectorAll( 'li' ) ).filter( ( li ) => li.querySelector( 'strong' ) ).map( ( li ) => li.textContent.replace( /\s+/g, ' ' ).trim() ).join( ' | ' );

		it( 'draws the title, the text and the count, ticking every second', async () => {
			const target = now() + 3600 + 61;
			const { content, media } = setup( { caches: false, request: () => answer( manifest( { items: [ countdown( target, 'dhms', 'Bring your documents.' ) ], music: [] } ), 200, '"e1"' ) } );
			await content.start();
			await flush();
			const card = media.querySelector( '.wc-countdown' );
			expect( card.querySelector( '[data-wc-countdown="title"]' ).textContent ).toBe( 'Enrolment' );
			const text = card.querySelector( '[data-wc-countdown="text"]' );
			expect( [ text.hidden, text.textContent ] ).toEqual( [ false, 'Bring your documents.' ] );
			expect( read( card ) ).toBe( '1hour | 01minute | 01second' );
			await vi.advanceTimersByTimeAsync( 1000 );
			expect( read( card ) ).toBe( '1hour | 01minute | 00seconds' );
			await vi.advanceTimersByTimeAsync( 1000 );
			expect( read( card ) ).toBe( '1hour | 00minutes | 59seconds' );
			content.stop();
		} );

		it( 'counts down on the site\'s clock, not the computer\'s (#266)', async () => {
			const target = now() + 3600 + 10;
			const { content, media } = setup( { caches: false, offset: 3600 * 1000, request: () => answer( manifest( { items: [ countdown( target, 'dhms', '' ) ], music: [] } ), 200, '"e1"' ) } );
			await content.start();
			await flush();
			expect( read( media ) ).toBe( '0hours | 00minutes | 10seconds' );
			content.stop();
		} );

		it( 'leaves no text line without a text, and moves on when the count reaches zero', async () => {
			const target = now() + 3;
			const { content, media } = setup( { caches: false, request: () => answer( manifest( { items: [ countdown( target, 'd', '' ), entry( 1, 'image' ) ], music: [] } ), 200, '"e1"' ) } );
			await content.start();
			await flush();
			expect( content.state().shown.id ).toBe( 6 );
			expect( media.querySelector( '[data-wc-countdown="text"]' ).hidden ).toBe( true );
			expect( read( media ) ).toBe( '0hours | 00minutes | 03seconds', 'Under a day, Days shows hours to seconds.' );
			await vi.advanceTimersByTimeAsync( 3000 );
			expect( content.state().shown.id ).toBe( 1 );
			await vi.advanceTimersByTimeAsync( 10 * 1000 );
			expect( content.state().shown.id ).toBe( 1, 'A countdown whose moment passed is not drawn again.' );
			content.stop();
		} );

		it( 'draws its background under the count, and counts without it until it is at hand', async () => {
			const withImage = ( id ) => entry( id, 'countdown', { url: 'https://site.test/wp-content/uploads/bg.jpg', bytes: 10, seconds: 15, title: 'Enrolment', countdown: { target: now() + 7200, show: 'd', text: '' } } );
			const online = setup( { caches: false, request: () => answer( manifest( { items: [ withImage( 6 ) ], music: [] } ), 200, '"e1"' ) } );
			await online.content.start();
			await flush();
			const card = online.media.querySelector( '.wc-countdown' );
			expect( card.classList.contains( 'has-image' ) ).toBe( true );
			expect( card.querySelector( '.wc-countdown-image' ).src ).toBe( 'https://site.test/wp-content/uploads/bg.jpg' );
			expect( read( card ) ).toBe( '2hours | 00minutes | 00seconds' );
			online.content.stop();
			window.localStorage.clear();

			const waiting = setup( { fetch: async () => ( { ok: false } ), request: () => answer( manifest( { items: [ withImage( 7 ) ], music: [] } ), 200, '"e1"' ) } );
			await waiting.content.start();
			await flush();
			expect( waiting.content.state().shown.id ).toBe( 7, 'a picture not downloaded never holds the count' );
			const bare = waiting.media.querySelector( '.wc-countdown' );
			expect( bare.classList.contains( 'has-image' ) ).toBe( false );
			expect( bare.querySelector( 'img' ) ).toBe( null );
			waiting.content.stop();
			window.localStorage.clear();

			const kept = setup( { request: () => answer( manifest( { items: [ withImage( 8 ) ], music: [] } ), 200, '"e1"' ) } );
			kept.caches.store.set( 'https://site.test/wp-content/uploads/bg.jpg?waitcast-v=v8', {} );
			await kept.content.start();
			await flush();
			await vi.advanceTimersByTimeAsync( 15 * 1000 );
			expect( kept.content.state().shown.id ).toBe( 8 );
			expect( kept.media.querySelector( '.wc-countdown-image' ).src ).toMatch( /^blob:wc-/, 'offline-ready, from the cache' );
			kept.content.stop();
		} );

		it( 'draws its background in the page\'s document, so it decodes and the count shows (#256)', async () => {
			browserDecode();
			const bg = entry( 9, 'countdown', { url: 'https://site.test/wp-content/uploads/bg.jpg', bytes: 10, seconds: 15, title: 'Enrolment', countdown: { target: now() + 7200, show: 'd', text: '' } } );
			const { content, media } = setup( { caches: false, request: () => answer( manifest( { items: [ bg ], music: [] } ), 200, '"e1"' ) } );
			await content.start();
			await flush();
			const card = media.querySelector( '.wc-countdown' );
			expect( card ).not.toBe( null );
			expect( card.querySelector( '.wc-countdown-image' ).ownerDocument ).toBe( document );
			content.stop();
		} );

		it( 'plays offline, on the panel\'s own clock', async () => {
			const { content, media } = setup( { caches: false, request: () => answer( manifest( { items: [ countdown( now() + 2 * 86400 + 30, 'dh', '' ) ], music: [] } ), 200, '"e1"' ) } );
			await content.start();
			await flush();
			content.offline( true );
			await vi.advanceTimersByTimeAsync( 15 * 1000 );
			expect( content.state().shown.id ).toBe( 6 );
			expect( read( media ) ).toBe( '2days | 00hours' );
			content.stop();
		} );
	} );
} );


describe( 'the frequency of an item (#198)', () => {
	const page = ( id, frequency ) => entry( id, 'page', { url: 'https://news.test/' + id, bytes: 0, seconds: 10, frequency } );
	const MORE = { mode: 'more', every: 2 };
	const LESS = { mode: 'less', every: 2 };

	const run = async ( items, extra, count ) => {
		const { content } = setup( { caches: false, random: () => 0.99, request: () => answer( manifest( Object.assign( { items, music: [] }, extra ) ), 200, '"e1"' ) } );
		await content.start();
		await flush();
		const seen = [ content.state().shown.id ];
		for ( let i = 1; i < count; i++ ) {
			await vi.advanceTimersByTimeAsync( 10 * 1000 );
			seen.push( content.state().shown.id );
		}
		content.stop();
		window.localStorage.clear();
		return seen;
	};

	it( 'slots a more-often item every N others and skips a less-often one out of its rounds, in order', async () => {
		const items = [ page( 1 ), page( 2 ), page( 3 ), page( 4 ), page( 9, MORE ), page( 6, LESS ) ];
		expect( await run( items, {}, 16 ) ).toEqual( [ 1, 2, 9, 3, 4, 9, 6, 1, 9, 2, 3, 9, 4, 1, 9, 2 ] );
	} );

	it( 'does the same shuffled, never playing an item twice in a row', async () => {
		const items = [ page( 1 ), page( 2 ), page( 3 ), page( 4 ), page( 9, MORE ) ];
		const seen = await run( items, { order: 'random' }, 24 );
		seen.forEach( ( id, at ) => {
			if ( at > 0 ) {
				expect( id ).not.toBe( seen[ at - 1 ] );
			}
		} );
		const nines = seen.map( ( id, at ) => ( 9 === id ? at : -1 ) ).filter( ( at ) => at >= 0 );
		expect( nines.length ).toBe( 8 );
		nines.slice( 1 ).forEach( ( at, i ) => expect( at - nines[ i ] ).toBe( 3, 'two others between' ) );
		const others = seen.filter( ( id ) => 9 !== id );
		for ( let start = 0; start + 4 <= others.length; start += 4 ) {
			expect( [ ...others.slice( start, start + 4 ) ].sort() ).toEqual( [ 1, 2, 3, 4 ], 'each round plays everyone once' );
		}
	} );

	it( 'alternates more-often items with each other when nothing else plays', async () => {
		expect( await run( [ page( 8, MORE ), page( 9, MORE ) ], {}, 4 ) ).toEqual( [ 8, 9, 8, 9 ] );
	} );
} );

/**
 * A sine of `amplitude` for `seconds`, with `pad` seconds of silence on
 * each side, at MEASURE_RATE.
 */
function tone( amplitude, seconds, pad ) {
	const silence = Math.round( ( pad || 0 ) * MEASURE_RATE );
	const length = Math.round( seconds * MEASURE_RATE );
	const data = new Float32Array( length + 2 * silence );
	for ( let i = 0; i < length; i++ ) {
		data[ silence + i ] = amplitude * Math.sin( 2 * Math.PI * 440 * i / MEASURE_RATE );
	}
	return data;
}

function dbOf( gain, measured ) {
	return measured.lufs + 20 * Math.log10( gain );
}

/**
 * A sine of `hz` at `amplitude` for `seconds`, starting at `phase`.
 */
function sine( hz, amplitude, seconds, phase ) {
	const data = new Float32Array( Math.round( seconds * MEASURE_RATE ) );
	for ( let i = 0; i < data.length; i++ ) {
		data[ i ] = amplitude * Math.sin( 2 * Math.PI * hz * i / MEASURE_RATE + ( phase || 0 ) );
	}
	return data;
}

/**
 * A buffer as decodeAudioData gives it.
 */
function buffered( channels ) {
	return {
		numberOfChannels: channels.length,
		sampleRate: MEASURE_RATE,
		length: channels.length ? channels[ 0 ].length : 0,
		getChannelData: ( c ) => channels[ c ],
	};
}

/**
 * An OfflineAudioContext that decodes into `channels`, or fails; with
 * `louder`, it also renders, the compressor's makeup multiplying what the
 * gain lets through by `louder`.
 */
function offline( channels, fail, louder ) {
	const made = [];
	let decoded = 0;
	class Offline {
		constructor( count, length, rate ) {
			made.push( { count, length, rate } );
		}

		decodeAudioData() {
			decoded++;
			Offline.decoded = decoded;
			if ( fail ) {
				return Promise.reject( new Error( 'EncodingError' ) );
			}
			return Promise.resolve( buffered( channels ) );
		}
	}
	if ( louder ) {
		Object.assign( Offline.prototype, {
			destination: {},
			createBufferSource() {
				return { connect: () => {}, start: () => {} };
			},
			createGain() {
				this.level = { gain: { value: 1 }, connect: () => {} };
				return this.level;
			},
			createDynamicsCompressor() {
				const param = () => ( { value: 0 } );
				this.squeeze = { threshold: param(), knee: param(), ratio: param(), attack: param(), release: param(), connect: () => {} };
				return this.squeeze;
			},
			startRendering() {
				const factor = this.level.gain.value * louder;
				return Promise.resolve( buffered( channels.map( ( data ) => data.map( ( v ) => v * factor ) ) ) );
			},
		} );
	}
	Offline.made = made;
	Offline.decoded = 0;
	return Offline;
}

describe( 'loudness normalisation (#284, #324)', () => {
	it( 'raises a quiet track and lowers a loud one to the same target in LUFS', () => {
		const quiet = loudness( [ tone( 0.05, 5 ) ], MEASURE_RATE );
		const loud = loudness( [ tone( 0.6, 5 ) ], MEASURE_RATE );
		expect( gainFor( quiet ) ).toBeGreaterThan( 1 );
		expect( gainFor( loud ) ).toBeLessThan( 1 );
		expect( dbOf( gainFor( quiet ), quiet ) ).toBeCloseTo( GAIN_TARGET, 0 );
		expect( dbOf( gainFor( loud ), loud ) ).toBeCloseTo( GAIN_TARGET, 0 );
	} );

	it( 'reads a 1 kHz sine on one channel at the BS.1770 reference, and a bass tone quieter (K-weighting)', () => {
		const silent = new Float32Array( MEASURE_RATE * 5 );
		expect( loudness( [ sine( 1000, 1, 5 ), silent ], MEASURE_RATE ).lufs ).toBeCloseTo( -3.01, 0 );
		const bass = loudness( [ sine( 60, 0.3, 5 ) ], MEASURE_RATE ).lufs;
		const middle = loudness( [ sine( 1000, 0.3, 5 ) ], MEASURE_RATE ).lufs;
		expect( middle - bass ).toBeGreaterThan( 3 );
	} );

	it( 'gates the silence out, so padding does not change the gain', () => {
		const bare = gainFor( loudness( [ tone( 0.1, 4 ) ], MEASURE_RATE ) );
		const padded = gainFor( loudness( [ tone( 0.1, 4, 6 ) ], MEASURE_RATE ) );
		// The blocks overlapping an edge count partly, as BS.1770's do.
		expect( Math.abs( 20 * Math.log10( padded / bare ) ) ).toBeLessThan( 0.5 );
	} );

	it( 'reads the true peak between samples, and keeps it under the ceiling', () => {
		// A quarter of the rate at 45 degrees: every sample at 0.707, the wave at 1.
		const between = sine( MEASURE_RATE / 4, 1, 1, Math.PI / 4 );
		expect( Math.max( ...between.map( Math.abs ) ) ).toBeCloseTo( 0.707, 2 );
		expect( truePeak( [ between ] ) ).toBeGreaterThan( 0.98 );
		const ceiling = Math.pow( 10, CEILING / 20 );
		const faint = sine( MEASURE_RATE / 4, 0.05, 4, Math.PI / 4 );
		const measured = loudness( [ faint ], MEASURE_RATE );
		expect( gainFor( measured ) * measured.peak ).toBeLessThanOrEqual( ceiling );
		const clipped = tone( 0.02, 4 );
		clipped[ 100 ] = 1;
		clipped[ 101 ] = -1;
		expect( gainFor( loudness( [ clipped ], MEASURE_RATE ) ) ).toBeLessThan( 1 );
		const spiky = tone( 0.001, 4 );
		spiky[ 50 ] = 0.05;
		expect( gainFor( loudness( [ spiky ], MEASURE_RATE ) ) ).toBeLessThanOrEqual( GAIN_MAX );
	} );

	it( 'leaves silence and an empty track at unity, and reads mono as stereo', () => {
		expect( gainFor( loudness( [ new Float32Array( MEASURE_RATE ) ], MEASURE_RATE ) ) ).toBe( 1 );
		expect( gainFor( loudness( [], MEASURE_RATE ) ) ).toBe( 1 );
		expect( gainFor( null ) ).toBe( 1 );
		const mono = loudness( [ tone( 0.2, 2 ) ], MEASURE_RATE );
		const stereo = loudness( [ tone( 0.2, 2 ), tone( 0.2, 2 ) ], MEASURE_RATE );
		expect( stereo.lufs ).toBeCloseTo( mono.lufs, 6 );
		expect( loudness( [ tone( 0.2, 0.1 ) ], MEASURE_RATE ).lufs ).toBeCloseTo( mono.lufs, 0, 'Shorter than a block is one block.' );
	} );

	it( 'reads a stored gain and makeup, and unity or none for anything out of range', () => {
		expect( parseGain( '0.5' ) ).toBe( 0.5 );
		expect( parseGain( String( GAIN_MAX ) ) ).toBe( GAIN_MAX );
		[ null, '', 'x', '0', '-1', String( GAIN_MAX + 1 ) ].forEach( ( value ) => {
			expect( parseGain( value ) ).toBe( 1, String( value ) );
		} );
		expect( parseMakeup( '0.8' ) ).toBe( 0.8 );
		[ null, '', 'x', String( MAKEUP_MIN / 2 ), String( MAKEUP_MAX + 1 ) ].forEach( ( value ) => {
			expect( parseMakeup( value ) ).toBe( null, String( value ) );
		} );
	} );

	it( 'sets the compressor to its settings, and none where the context has none', () => {
		const param = () => ( { value: 0 } );
		const made = { threshold: param(), knee: param(), ratio: param(), attack: param(), release: param() };
		const node = compressor( { createDynamicsCompressor: () => made } );
		expect( node ).toBe( made );
		Object.keys( COMPRESSOR ).forEach( ( name ) => expect( made[ name ].value ).toBe( COMPRESSOR[ name ] ) );
		expect( compressor( {} ) ).toBe( null );
		expect( compressor( null ) ).toBe( null );
		expect( compressor( { createDynamicsCompressor: () => {
			throw new Error( 'no' );
		} } ) ).toBe( null );
	} );

	it( 'decodes at 16 kHz; unity for a failed decode, nothing without Web Audio, no makeup without rendering', async () => {
		const Offline = offline( [ tone( 0.6, 2 ) ] );
		const measured = await measure( { OfflineAudioContext: Offline }, new ArrayBuffer( 4 ) );
		expect( measured.gain ).toBeLessThan( 1 );
		expect( measured.makeup ).toBe( null );
		expect( Offline.made[ 0 ].rate ).toBe( MEASURE_RATE );
		expect( await measure( { OfflineAudioContext: offline( [], true ) }, new ArrayBuffer( 4 ) ) ).toEqual( { gain: 1, makeup: null } );
		expect( await measure( {}, new ArrayBuffer( 4 ) ) ).toBe( null );
		class Callback {
			decodeAudioData( buffer, done ) {
				done( buffered( [ tone( 0.6, 1 ) ] ) );
			}
		}
		expect( ( await measure( { webkitOfflineAudioContext: Callback }, new ArrayBuffer( 4 ) ) ).gain ).toBeLessThan( 1 );
	} );

	it( 'renders the file through its gain and the compressor, and takes the compressor\'s makeup back to the target', async () => {
		const track = tone( 0.3, 3 );
		const Offline = offline( [ track ], false, 2 );
		const measured = await measure( { OfflineAudioContext: Offline }, new ArrayBuffer( 4 ) );
		expect( Offline.made[ 1 ] ).toEqual( { count: 1, length: track.length, rate: MEASURE_RATE } );
		expect( measured.makeup ).toBeCloseTo( 0.5, 2 );
		const after = loudness( [ track.map( ( v ) => v * measured.gain * 2 * measured.makeup ) ], MEASURE_RATE );
		expect( Math.abs( after.lufs - GAIN_TARGET ) ).toBeLessThan( 1 );

		// A makeup that would pass the ceiling stops there, within its range.
		const loud = await measure( { OfflineAudioContext: offline( [ tone( 0.001, 3 ) ], false, 0.01 ) }, new ArrayBuffer( 4 ) );
		expect( loud.makeup ).toBeLessThanOrEqual( MAKEUP_MAX );
		expect( ( await measure( { OfflineAudioContext: offline( [ new Float32Array( 3 * MEASURE_RATE ) ], false, 2 ) }, new ArrayBuffer( 4 ) ) ).makeup ).toBe( 1 );

		// A render that fails, or a context that cannot be made again, plays uncompressed.
		const failing = offline( [ track ], false, 2 );
		failing.prototype.startRendering = () => Promise.reject( new Error( 'no' ) );
		expect( ( await measure( { OfflineAudioContext: failing }, new ArrayBuffer( 4 ) ) ).makeup ).toBe( null );
		const oncomplete = offline( [ track ], false, 2 );
		const render = oncomplete.prototype.startRendering;
		oncomplete.prototype.startRendering = function () {
			render.call( this ).then( ( buffer ) => this.oncomplete( { renderedBuffer: buffer } ) );
		};
		expect( ( await measure( { OfflineAudioContext: oncomplete }, new ArrayBuffer( 4 ) ) ).makeup ).toBeCloseTo( 0.5, 2 );
		let first = true;
		class Once extends offline( [ track ], false, 2 ) {
			constructor( ...args ) {
				super( ...args );
				if ( ! first ) {
					throw new Error( 'NotSupportedError' );
				}
				first = false;
			}
		}
		expect( ( await measure( { OfflineAudioContext: Once }, new ArrayBuffer( 4 ) ) ).makeup ).toBe( null );
		const broken = offline( [ track ], false, 2 );
		broken.prototype.createBufferSource = () => {
			throw new Error( 'no' );
		};
		expect( ( await measure( { OfflineAudioContext: broken }, new ArrayBuffer( 4 ) ) ).makeup ).toBe( null );
	} );

	/**
	 * A download whose body a Response can read.
	 */
	function readable( url ) {
		const response = served( url );
		response.blob = async () => new NodeBlob( [ 'x'.repeat( SIZES.get( url ) || 100 ) ] );
		response.readable = true;
		return response;
	}

	it( 'stores a gain with music and a video with sound, never with an image or a muted video', async () => {
		// The player reads the Web Audio constructors when it is made.
		const caches = fakeCaches();
		const env = Object.assign( win( caches ), { OfflineAudioContext: offline( [ tone( 0.6, 2 ) ] ) } );
		const items = [ entry( 1, 'image' ), entry( 2, 'video' ), entry( 6, 'video', { sound: true } ) ];
		const device = { request: vi.fn( () => answer( manifest( { items, music: [ entry( 4, 'music' ) ] } ), 200, '"e1"' ) ), token: () => 't' };
		const content = createContent( { window: env, config: { timezone: 'America/Sao_Paulo' }, device, fetch: vi.fn( async ( url ) => readable( url ) ) } );
		content.attach( { media: document.createElement( 'div' ), playlist: document.createElement( 'div' ) } );
		await content.start();
		await content.sync();
		const gainAt = ( name ) => {
			const key = Array.from( caches.store.keys() ).find( ( k ) => k.includes( '/' + name + '?' ) );
			const stored = caches.store.get( key );
			return stored.headers.get( GAIN_HEADER );
		};
		expect( Number( gainAt( '4.mp3' ) || 9 ) ).toBeLessThan( 1 );
		expect( Number( gainAt( '6.mp4' ) || 9 ) ).toBeLessThan( 1 );
		expect( gainAt( '2.mp4' ) ).toBe( null );
		expect( gainAt( '1.jpg' ) ).toBe( null );
		expect( content.report().pending_items ).toBe( 0 );
		content.stop();
	} );

	it( 'measures a cached video whose sound was turned on, once, without downloading it again', async () => {
		const caches = fakeCaches();
		const env = Object.assign( win( caches ), { OfflineAudioContext: offline( [ tone( 0.6, 2 ) ] ) } );
		const video = entry( 7, 'video', { sound: true } );
		const key = keyOf( video );
		caches.store.set( key, readable( video.url ) );
		const fetch = vi.fn( async ( url ) => readable( url ) );
		const device = { request: vi.fn( () => answer( manifest( { items: [ video ], music: [] } ), 200, '"e1"' ) ), token: () => 't' };
		const content = createContent( { window: env, config: { timezone: 'America/Sao_Paulo' }, device, fetch } );
		content.attach( { media: document.createElement( 'div' ), playlist: document.createElement( 'div' ) } );
		await content.start();
		await content.sync();
		expect( fetch ).not.toHaveBeenCalled();
		const stored = caches.store.get( key ).headers.get( GAIN_HEADER );
		expect( stored ).not.toBe( null );
		expect( Number( stored ) ).toBeLessThan( 1 );
		expect( env.OfflineAudioContext.decoded ).toBe( 1 );
		expect( caches.store.get( key ).headers.get( METHOD_HEADER ) ).toBe( String( METHOD ) );
		await content.sync();
		expect( env.OfflineAudioContext.decoded ).toBe( 1, 'A measured file is not decoded again.' );
		content.stop();
	} );

	it( 'stores nothing extra without Web Audio, and plays as before', async () => {
		const { content, caches } = setup( { fetch: async ( url ) => readable( url ) } );
		await content.start();
		const key = Array.from( caches.store.keys() ).find( ( k ) => k.includes( '4.mp3' ) );
		expect( caches.store.get( key ).headers.get( GAIN_HEADER ) ).toBe( null );
		content.stop();
	} );

	/**
	 * An AudioContext that records what is routed.
	 */
	function listener( state ) {
		const routed = [];
		class Context {
			constructor() {
				this.state = state;
				this.destination = {};
				this.resume = vi.fn( async () => {
					this.state = 'running';
				} );
				Context.last = this;
			}

			createMediaElementSource( el ) {
				const input = { el, connect: vi.fn(), disconnect: vi.fn() };
				routed.push( input );
				return input;
			}

			createGain() {
				return { gain: { value: 1 }, connect: vi.fn(), disconnect: vi.fn() };
			}
		}
		Context.routed = routed;
		return Context;
	}

	function playing( gain, state, items ) {
		const caches = fakeCaches();
		const Context = listener( state );
		const env = Object.assign( win( caches ), { AudioContext: Context } );
		const music = [ entry( 4, 'music' ), entry( 5, 'music' ) ];
		music.concat( items || [] ).forEach( ( item ) => {
			caches.store.set( keyOf( item ), { headers: new Headers( { 'Content-Type': typeOf( item.url ), 'Content-Length': String( item.bytes ), [ GAIN_HEADER ]: String( gain ) } ) } );
		} );
		const device = { request: vi.fn( () => answer( manifest( { items: items || [], music } ), 200, '"e1"' ) ), token: () => 't' };
		const content = createContent( { window: env, config: { timezone: 'America/Sao_Paulo' }, device, fetch: vi.fn( async ( url ) => served( url ) ) } );
		const media = document.createElement( 'div' );
		content.attach( { media, playlist: document.createElement( 'div' ) } );
		return { content, Context, media };
	}

	it( 'routes a track through a GainNode at its stored gain times the content volume', async () => {
		const { content, Context } = playing( 1.5, 'running' );
		await content.start();
		await flush();
		const audio = FakeAudio.last;
		expect( Context.routed ).toHaveLength( 1 );
		expect( Context.routed[ 0 ].el ).toBe( audio );
		const node = Context.routed[ 0 ].connect.mock.calls[ 0 ][ 0 ];
		expect( node.gain.value ).toBeCloseTo( 1.5 * CONTENT_VOLUME );
		expect( audio.volume ).toBe( 1, 'The element stays at full volume; the node carries the level.' );
		audio.emit( 'ended' );
		await flush();
		expect( Context.routed ).toHaveLength( 1, 'A player is routed once.' );
		expect( node.gain.value ).toBeCloseTo( 1.5 * CONTENT_VOLUME );
		content.stop();
	} );

	it( 'plays a track through its gain, the compressor and its makeup times the level (#324)', async () => {
		const setUp = ( makeup ) => {
			const Context = listener( 'running' );
			const param = () => ( { value: 0 } );
			Context.prototype.createDynamicsCompressor = function () {
				this.squeeze = { threshold: param(), knee: param(), ratio: param(), attack: param(), release: param(), connect: vi.fn(), disconnect: vi.fn() };
				return this.squeeze;
			};
			const caches = fakeCaches();
			const music = [ entry( 4, 'music' ), entry( 5, 'music' ) ];
			music.forEach( ( item ) => {
				const headers = { 'Content-Type': typeOf( item.url ), 'Content-Length': String( item.bytes ), [ GAIN_HEADER ]: '1.5', [ METHOD_HEADER ]: String( METHOD ) };
				if ( makeup ) {
					headers[ MAKEUP_HEADER ] = makeup;
				}
				caches.store.set( keyOf( item ), { headers: new Headers( headers ) } );
			} );
			const env = Object.assign( win( caches ), { AudioContext: Context } );
			const device = { request: vi.fn( () => answer( manifest( { items: [], music } ), 200, '"e1"' ) ), token: () => 't' };
			const content = createContent( { window: env, config: { timezone: 'America/Sao_Paulo' }, device, fetch: vi.fn( async ( url ) => served( url ) ) } );
			content.attach( { media: document.createElement( 'div' ), playlist: document.createElement( 'div' ) } );
			return { content, Context };
		};

		const { content, Context } = setUp( '0.8' );
		await content.start();
		await flush();
		expect( Context.routed ).toHaveLength( 1 );
		const pre = Context.routed[ 0 ].connect.mock.calls[ 0 ][ 0 ];
		const squeeze = Context.last.squeeze;
		// The file's gain comes before the compressor, the makeup and the level after it.
		expect( pre.gain.value ).toBeCloseTo( 1.5 );
		expect( pre.connect ).toHaveBeenCalledWith( squeeze );
		const last = squeeze.connect.mock.calls[ 0 ][ 0 ];
		expect( last.connect ).toHaveBeenCalledWith( Context.last.destination );
		expect( last.gain.value ).toBeCloseTo( 0.8 * CONTENT_VOLUME );
		expect( squeeze.ratio.value ).toBe( COMPRESSOR.ratio );
		expect( squeeze.threshold.value ).toBe( COMPRESSOR.threshold );
		content.stop();

		const bare = setUp( null );
		await bare.content.start();
		await flush();
		const plain = bare.Context.last.squeeze;
		expect( plain.ratio.value ).toBe( 1, 'With no makeup the compressor lets the sound through.' );
		expect( plain.connect.mock.calls[ 0 ][ 0 ].gain.value ).toBeCloseTo( CONTENT_VOLUME );
		bare.content.stop();
	} );

	it( 'measures again from the cache a file an older method measured (#324)', async () => {
		const caches = fakeCaches();
		const env = Object.assign( win( caches ), { OfflineAudioContext: offline( [ tone( 0.6, 2 ) ] ) } );
		const track = entry( 4, 'music' );
		const key = keyOf( track );
		const old = readable( track.url );
		old.headers.set( GAIN_HEADER, '1.2' );
		caches.store.set( key, old );
		const fetch = vi.fn( async ( url ) => readable( url ) );
		const device = { request: vi.fn( () => answer( manifest( { items: [], music: [ track ] } ), 200, '"e1"' ) ), token: () => 't' };
		const content = createContent( { window: env, config: { timezone: 'America/Sao_Paulo' }, device, fetch } );
		content.attach( { media: document.createElement( 'div' ), playlist: document.createElement( 'div' ) } );
		await content.start();
		await content.sync();
		expect( fetch ).not.toHaveBeenCalled();
		const headers = caches.store.get( key ).headers;
		expect( headers.get( METHOD_HEADER ) ).toBe( String( METHOD ) );
		expect( Number( headers.get( GAIN_HEADER ) ) ).toBeLessThan( 1 );
		expect( headers.get( MAKEUP_HEADER ) ).toBe( null, 'No render here, so no makeup: it plays uncompressed.' );
		content.stop();
	} );

	it( 'crossfades on the GainNodes where the device will not set a volume', async () => {
		class FixedVolume extends FakeAudio {
			get volume() {
				return 1;
			}

			set volume( value ) {}
		}
		const Context = listener( 'running' );
		const caches = fakeCaches();
		const music = [ entry( 4, 'music' ), entry( 5, 'music' ) ];
		music.forEach( ( item ) => {
			caches.store.set( keyOf( item ), { headers: new Headers( { 'Content-Type': typeOf( item.url ), 'Content-Length': String( item.bytes ), [ GAIN_HEADER ]: '2' } ) } );
		} );
		const fixedEnv = Object.assign( win( caches ), { AudioContext: Context, Audio: FixedVolume } );
		const device = { request: vi.fn( () => answer( manifest( { items: [], music } ), 200, '"e1"' ) ), token: () => 't' };
		const player = createContent( { window: fixedEnv, config: { timezone: 'America/Sao_Paulo' }, device, fetch: vi.fn( async ( url ) => served( url ) ) } );
		player.attach( { media: document.createElement( 'div' ), playlist: document.createElement( 'div' ) } );
		await player.start();
		await flush();
		const first = FakeAudio.last;
		first.duration = 180;
		first.currentTime = 178;
		first.emit( 'timeupdate' );
		await flush();
		const next = FakeAudio.last;
		expect( next ).not.toBe( first );
		first.emit( 'timeupdate' );
		expect( player.state().fading ).toBe( true );
		const nodeOf = ( el ) => Context.routed.find( ( input ) => input.el === el ).connect.mock.calls[ 0 ][ 0 ];
		expect( nodeOf( next ).gain.value ).toBe( 0 );
		expect( nodeOf( first ).gain.value ).toBeCloseTo( 2 * CONTENT_VOLUME );
		await vi.advanceTimersByTimeAsync( 1000 );
		expect( nodeOf( next ).gain.value ).toBeGreaterThan( 0 );
		expect( nodeOf( first ).gain.value ).toBeLessThan( 2 * CONTENT_VOLUME );
		await vi.advanceTimersByTimeAsync( 2000 );
		expect( player.state().fading ).toBe( false );
		expect( nodeOf( next ).gain.value ).toBeCloseTo( 2 * CONTENT_VOLUME );
		player.stop();
	} );

	it( 'plays at unity while the audio context is suspended, and asks it to resume', async () => {
		const { content, Context } = playing( 0.5, 'suspended' );
		await content.start();
		await flush();
		expect( Context.routed ).toHaveLength( 0 );
		expect( Context.last.resume ).toHaveBeenCalled();
		content.stop();
	} );

	it( 'routes a cached track at unity gain too, so the node carries the content volume, and none without Web Audio', async () => {
		const unity = playing( 1, 'running' );
		await unity.content.start();
		await flush();
		expect( unity.Context.routed ).toHaveLength( 1 );
		expect( unity.Context.routed[ 0 ].connect.mock.calls[ 0 ][ 0 ].gain.value ).toBeCloseTo( CONTENT_VOLUME );
		unity.content.stop();
		const { content } = setup();
		await content.start();
		await flush();
		expect( FakeAudio.last.paused ).toBe( false );
		content.stop();
	} );

	it( 'routes a video with sound and lets it go when the next item shows', async () => {
		const items = [ entry( 6, 'video', { sound: true } ), entry( 1, 'image' ) ];
		const { content, Context, media } = playing( 0.8, 'running', items );
		await content.start();
		await flush();
		const video = media.querySelector( 'video' );
		expect( video ).not.toBe( null );
		const route = Context.routed.find( ( input ) => input.el === video );
		expect( route ).toBeTruthy();
		video.dispatchEvent( new Event( 'ended' ) );
		await vi.advanceTimersByTimeAsync( VIDEO_WAIT + 100 );
		expect( route.disconnect ).toHaveBeenCalled();
		content.stop();
	} );

	it( 'turns the route to the next track\'s own gain (#802)', async () => {
		const { content, Context } = playing( 1.5, 'running' );
		await content.start();
		await flush();
		const node = Context.routed[ 0 ].connect.mock.calls[ 0 ][ 0 ];
		const first = FakeAudio.last.src;
		expect( node.gain.value ).toBeCloseTo( 1.5 * CONTENT_VOLUME );
		content.stop();

		const caches = fakeCaches();
		const Twice = listener( 'running' );
		let made = 0;
		const Counted = class extends Twice {
			constructor() {
				super();
				made++;
			}
		};
		Counted.routed = Twice.routed;
		const music = [ entry( 4, 'music' ), entry( 5, 'music' ) ];
		music.forEach( ( item, at ) => {
			caches.store.set( keyOf( item ), { headers: new Headers( { 'Content-Type': typeOf( item.url ), 'Content-Length': String( item.bytes ), [ GAIN_HEADER ]: String( [ 1.5, 0.5 ][ at ] ) } ) } );
		} );
		const env = Object.assign( win( caches ), { AudioContext: Counted } );
		const device = { request: vi.fn( () => answer( manifest( { items: [], music } ), 200, '"e1"' ) ), token: () => 't' };
		const both = createContent( { window: env, config: { timezone: 'America/Sao_Paulo' }, device, fetch: vi.fn( async ( url ) => served( url ) ) } );
		both.attach( { media: document.createElement( 'div' ), playlist: document.createElement( 'div' ) } );
		await both.start();
		await flush();
		const audio = FakeAudio.last;
		const level = Counted.routed[ 0 ].connect.mock.calls[ 0 ][ 0 ];
		const gainNow = level.gain.value;
		audio.emit( 'ended' );
		await flush();
		expect( audio.src ).not.toBe( first );
		expect( level.gain.value ).not.toBeCloseTo( gainNow );
		expect( made ).toBe( 1, 'One context for every route.' );
		both.stop();
	} );

	it( 'plays on a context that cannot resume, and routes without a compressor (#802)', async () => {
		const stuck = playing( 1.5, 'suspended' );
		stuck.Context.prototype.resume = undefined;
		const Original = stuck.Context;
		await stuck.content.start();
		await flush();
		expect( FakeAudio.last.paused ).toBe( false );
		expect( Original.routed ).toHaveLength( 0 );
		stuck.content.stop();

		const caches = fakeCaches();
		const Context = listener( 'running' );
		const music = [ entry( 4, 'music' ) ];
		caches.store.set( keyOf( music[ 0 ] ), { headers: new Headers( { 'Content-Type': 'audio/mpeg', 'Content-Length': '100', [ GAIN_HEADER ]: '1.5' } ) } );
		const env = Object.assign( win( caches ), { AudioContext: Context } );
		const device = { request: vi.fn( () => answer( manifest( { items: [], music } ), 200, '"e1"' ) ), token: () => 't' };
		const loud = Object.assign( {}, normal, { compressor: undefined } );
		const content = createContent( { window: env, config: { timezone: 'America/Sao_Paulo' }, device, loudness: loud, fetch: vi.fn( async ( url ) => served( url ) ) } );
		content.attach( { media: document.createElement( 'div' ), playlist: document.createElement( 'div' ) } );
		await content.start();
		await flush();
		expect( Context.routed ).toHaveLength( 1 );
		expect( Context.routed[ 0 ].connect.mock.calls[ 0 ][ 0 ].gain.value ).toBeCloseTo( 1.5 * CONTENT_VOLUME );
		content.stop();
	} );

	it( 'lets go of a video\'s route when the next item takes the stage, and keeps the music\'s (#802)', async () => {
		const video = entry( 6, 'video', { sound: true } );
		const { content, Context } = playing( 1.5, 'running', [ video, entry( 1, 'image' ) ] );
		await content.start();
		await flush();
		const routeOf = ( tag ) => Context.routed.find( ( input ) => tag === input.el.tagName );
		const placed = content.state().shown;
		expect( placed.id ).toBe( 6 );
		const routed = routeOf( 'VIDEO' );
		const music = Context.routed.find( ( input ) => input.el instanceof FakeAudio );
		expect( routed ).toBeTruthy();
		await vi.advanceTimersByTimeAsync( ( video.seconds * 1000 ) + VIDEO_SLACK );
		await flush();
		expect( content.state().shown.id ).toBe( 1 );
		expect( routed.disconnect ).toHaveBeenCalled();
		if ( music ) {
			expect( music.disconnect ).not.toHaveBeenCalled();
		}
		content.stop();
	} );
} );

const TEXT_TEMPLATE = '<template data-waitcast-text><article class="wc-text">'
	+ '<h2 data-wc-text="title"></h2><p data-wc-text="text" hidden></p>'
	+ '</article></template>';

describe( 'a text-only item (#475)', () => {
	beforeEach( () => {
		document.body.innerHTML = TEXT_TEMPLATE;
	} );

	afterEach( () => {
		document.body.innerHTML = '';
	} );

	const text = ( id, title, body ) => entry( id, 'text', { url: '', bytes: 0, seconds: 15, title, text: body } );

	it( 'draws its title and text with nothing to download, offline too', async () => {
		const { content, media, fetch } = setup( { request: () => answer( manifest( { items: [ text( 7, 'Closed on Friday', 'Reopens on Monday.' ) ], music: [] } ), 200, '"e1"' ) } );
		content.offline( true );
		await content.start();
		await flush();
		expect( fetch ).not.toHaveBeenCalled();
		const card = media.querySelector( '.wc-text' );
		expect( card ).not.toBe( null );
		expect( card.querySelector( '[data-wc-text="title"]' ).textContent ).toBe( 'Closed on Friday' );
		const body = card.querySelector( '[data-wc-text="text"]' );
		expect( [ body.hidden, body.textContent ] ).toEqual( [ false, 'Reopens on Monday.' ] );
		content.offline( false );
		content.stop();
	} );

	it( 'keeps the text hidden when the item has none', async () => {
		const { content, media } = setup( { request: () => answer( manifest( { items: [ text( 8, 'Closed', '' ) ], music: [] } ), 200, '"e1"' ) } );
		await content.start();
		await flush();
		const body = media.querySelector( '.wc-text [data-wc-text="text"]' );
		expect( [ body.hidden, body.textContent ] ).toEqual( [ true, '' ] );
		content.stop();
	} );
} );

const AGENDA_TEMPLATE = '<template data-waitcast-agenda><article class="wc-agenda" data-wc-agenda-now="Now">'
	+ '<header><h2 data-wc-agenda="title"></h2><span data-wc-agenda="subtitle"></span></header>'
	+ '<div class="wc-agenda-body" data-wc-agenda="body"></div>'
	+ '</article></template>';

describe( 'an agenda (#477)', () => {
	// The site's clock reads 10:00 on 2026-12-07 in São Paulo.
	const DAY = '2026-12-07';
	const event = ( id, day, extra ) => Object.assign( {
		id,
		title: 'Event ' + id,
		day,
		all_day: false,
		spans: { [ day ]: [ '14:00', '16:00' ] },
		last: day,
		time: '14:00',
		until: 'until 16:00',
		strip: 'Today · 14:00 to 16:00',
		strip_now: 'Now · until 16:00',
		several: false,
		space: '',
		audiences: [],
		more: '',
	}, extra || {} );
	const agenda = ( id, events, extra ) => entry( id, 'agenda', Object.assign( {
		url: '',
		bytes: 0,
		seconds: 15,
		title: 'This week',
		agenda: { subtitle: 'All spaces', count: 5, days: { [ DAY ]: 'Today · Mon, 7 Dec', '2026-12-08': 'Tomorrow · Tue, 8 Dec' }, events },
	}, extra || {} ) );

	beforeEach( () => {
		document.body.innerHTML = AGENDA_TEMPLATE + TEXT_TEMPLATE;
	} );

	afterEach( () => {
		document.body.innerHTML = '';
	} );

	it( 'keeps the events not over yet, marks those on now and stops at the count', () => {
		const shown = agendaEvents( {
			count: 3,
			events: [
				event( 1, DAY, { spans: { [ DAY ]: [ '08:00', '09:30' ] } } ),
				event( 2, DAY, { spans: { [ DAY ]: [ '09:00', '10:00' ] } } ),
				event( 3, DAY, { spans: { [ DAY ]: [ '09:30', '11:00' ] } } ),
				event( 4, '2026-12-06', { all_day: true, spans: { [ DAY ]: [ '', '' ], '2026-12-09': [ '', '' ] }, last: '2026-12-09' } ),
				event( 5, '2026-12-05', { all_day: true, spans: { '2026-12-05': [ '', '' ] }, last: '2026-12-05' } ),
				event( 6, DAY, { all_day: true, spans: { [ DAY ]: [ '', '' ] } } ),
				event( 7, DAY, { spans: { [ DAY ]: [ '10:00', '12:00' ] } } ),
				event( 8, '2026-12-08' ),
			],
		}, DAY, '10:00' );
		expect( shown.map( ( e ) => [ e.id, e.now ] ) ).toEqual( [ [ 3, true ], [ 4, true ], [ 6, true ] ] );
		expect( agendaEvents( { count: 0, events: [ event( 8, '2026-12-08' ), event( 9, '2026-12-08' ) ] }, DAY, '10:00' ).map( ( e ) => [ e.id, e.now ] ) ).toEqual( [ [ 8, false ], [ 9, false ] ] );
		expect( agendaEvents( { count: 2, events: [ event( 7, DAY, { spans: { [ DAY ]: [ '10:00', '12:00' ] } } ) ] }, DAY, '09:59' )[ 0 ].now ).toBe( false );
		// Today's hours are over while its last day is still ahead: shown, not on now.
		const later = event( 10, DAY, { spans: { [ DAY ]: [ '09:00', '10:00' ], '2026-12-08': [ '09:00', '10:00' ] }, last: '2026-12-08' } );
		expect( agendaEvents( { count: 2, events: [ later ] }, DAY, '10:00' ).map( ( e ) => [ e.id, e.now ] ) ).toEqual( [ [ 10, false ] ] );
		expect( agendaEvents( null, DAY, '10:00' ) ).toEqual( [] );
	} );

	it( 'draws the events by day with the badge, the place, the audience and the count', async () => {
		const items = [ agenda( 7, [
			event( 1, DAY, { spans: { [ DAY ]: [ '09:00', '11:30' ] }, time: '09:00', until: 'until 11:30', space: 'Main hall', audiences: [ { name: 'Teachers', color: '#d63638' } ] } ),
			event( 2, DAY, { all_day: true, several: true, spans: { [ DAY ]: [ '', '' ], '2026-12-10': [ '', '' ] }, last: '2026-12-10', time: 'All day', until: 'until Thu, 10 Dec', more: '2 audiences', audiences: [ { name: 'Named', color: 'red' } ] } ),
			event( 3, '2026-12-08', { title: '<b>Parents</b>' } ),
		] ) ];
		const { content, media, fetch } = setup( { request: () => answer( manifest( { items, music: [] } ), 200, '"e1"' ) } );
		content.offline( true );
		await content.start();
		await flush();
		expect( fetch ).not.toHaveBeenCalled();
		const card = media.querySelector( '.wc-agenda' );
		expect( card ).not.toBe( null );
		expect( card.querySelector( '[data-wc-agenda="title"]' ).textContent ).toBe( 'This week' );
		expect( card.querySelector( '[data-wc-agenda="subtitle"]' ).hidden ).toBe( false );
		expect( [ ...card.querySelectorAll( '.wc-agenda-day' ) ].map( ( h ) => h.textContent ) ).toEqual( [ 'Today · Mon, 7 Dec', 'Tomorrow · Tue, 8 Dec' ] );
		const rows = card.querySelectorAll( '.wc-agenda-item' );
		expect( rows.length ).toBe( 3 );
		expect( rows[ 0 ].classList.contains( 'is-now' ) ).toBe( true );
		expect( rows[ 0 ].querySelector( '.wc-agenda-now' ).textContent ).toBe( 'Now' );
		expect( rows[ 0 ].querySelector( '.wc-agenda-when' ).textContent ).toBe( 'Now · until 16:00' );
		expect( rows[ 0 ].querySelector( '.wc-agenda-time' ).textContent ).toBe( '09:00until 11:30' );
		expect( rows[ 0 ].querySelector( '.wc-agenda-place' ).textContent ).toBe( 'Main hall' );
		const chip = rows[ 0 ].querySelector( '.wc-agenda-chip' );
		expect( [ chip.textContent, chip.style.getPropertyValue( '--wc-agenda-dot' ) ] ).toEqual( [ 'Teachers', '#d63638' ] );
		expect( rows[ 1 ].querySelector( '.wc-agenda-time small' ).classList.contains( 'is-range' ) ).toBe( true );
		expect( rows[ 1 ].querySelector( '.wc-agenda-chip' ).style.getPropertyValue( '--wc-agenda-dot' ) ).toBe( '' );
		expect( rows[ 1 ].querySelector( '.wc-agenda-chip.is-count' ).textContent ).toBe( '2 audiences' );
		expect( rows[ 2 ].classList.contains( 'is-now' ) ).toBe( false );
		expect( rows[ 2 ].querySelector( '.wc-agenda-now' ) ).toBe( null );
		expect( rows[ 2 ].querySelector( '.wc-agenda-when' ).textContent ).toBe( 'Today · 14:00 to 16:00' );
		expect( rows[ 2 ].querySelector( '.wc-agenda-name' ).textContent ).toBe( '<b>Parents</b>' );
		expect( rows[ 2 ].querySelector( '.wc-agenda-name b' ) ).toBe( null );
		expect( rows[ 2 ].querySelector( '.wc-agenda-meta' ) ).toBe( null );
		content.offline( false );
		content.stop();
	} );

	it( 'marks the events past the third for a wide strip and hides an empty subtitle', async () => {
		const items = [ agenda( 7, [ 1, 2, 3, 4 ].map( ( id ) => event( id, '2026-12-08' ) ) ) ];
		items[ 0 ].agenda.subtitle = '';
		const { content, media } = setup( { request: () => answer( manifest( { items, music: [] } ), 200, '"e1"' ) } );
		await content.start();
		await flush();
		const rows = [ ...media.querySelectorAll( '.wc-agenda-item' ) ];
		expect( rows.map( ( row ) => row.classList.contains( 'is-beyond' ) ) ).toEqual( [ false, false, false, true ] );
		expect( media.querySelector( '[data-wc-agenda="subtitle"]' ).hidden ).toBe( true );
		content.stop();
	} );

	it( 'drops the events that do not fit from the end, a whole day with its last', async () => {
		const items = [ agenda( 7, [ event( 1, DAY ), event( 2, DAY ), event( 3, '2026-12-08' ) ] ) ];
		// jsdom has no layout: the body's height counts its events, and two do not fit.
		const proto = HTMLElement.prototype;
		Object.defineProperty( proto, 'scrollHeight', { configurable: true, get() {
			return this.classList.contains( 'wc-agenda-body' ) ? this.querySelectorAll( '.wc-agenda-item' ).length * 100 : 0;
		} } );
		Object.defineProperty( proto, 'clientHeight', { configurable: true, get() {
			return this.classList.contains( 'wc-agenda-body' ) ? 150 : 0;
		} } );
		try {
			const { content, media } = setup( { request: () => answer( manifest( { items, music: [] } ), 200, '"e1"' ) } );
			await content.start();
			await flush();
			expect( [ ...media.querySelectorAll( '.wc-agenda-item' ) ].map( ( row ) => row.querySelector( '.wc-agenda-name' ).textContent ) ).toEqual( [ 'Event 1' ] );
			expect( media.querySelectorAll( '.wc-agenda-group' ).length ).toBe( 1 );
			content.stop();
		} finally {
			delete proto.scrollHeight;
			delete proto.clientHeight;
		}
	} );

	it( 'leaves the screen to the board when its one agenda is all over', async () => {
		const items = [ agenda( 7, [ event( 1, DAY, { spans: { [ DAY ]: [ '08:00', '09:00' ] } } ) ] ) ];
		const { content, media } = setup( { request: () => answer( manifest( { items, music: [] } ), 200, '"e1"' ) } );
		await content.start();
		await flush();
		expect( content.state().picked ).toMatchObject( { items: 1, playable: 0 } );
		expect( media.querySelector( '.wc-agenda' ) ).toBe( null );
		content.stop();
	} );

	it( 'skips an agenda whose events are all over', async () => {
		const items = [
			agenda( 7, [ event( 1, DAY, { spans: { [ DAY ]: [ '08:00', '09:00' ] } } ) ] ),
			entry( 8, 'text', { url: '', bytes: 0, seconds: 15, title: 'Closed on Friday', text: '' } ),
		];
		const { content, media } = setup( { request: () => answer( manifest( { items, music: [] } ), 200, '"e1"' ) } );
		await content.start();
		await flush();
		expect( media.querySelector( '.wc-agenda' ) ).toBe( null );
		expect( media.querySelector( '.wc-text' ) ).not.toBe( null );
		content.stop();
	} );
} );

describe( 'what the panel showed (#649)', () => {
	const counting = require( '../../assets/js/panel-plays.js' );
	const counter = () => counting.create( { storage: null, now: () => Date.now(), day: counting.dayIn( 'America/Sao_Paulo' ) } );
	const rows = ( plays ) => Object.fromEntries( ( plays.report().plays || [] ).map( ( row ) => [ row.kind + ':' + row.ref, [ row.plays, row.seconds ] ] ) );
	const COUNTS = { image: 'plays', video: 'plays', music: 'plays', post: 'post', ticker: 'time' };

	it( 'counts each time a thing reaches the screen, and the music by the time it plays', async () => {
		const plays = counter();
		const { content } = setup( { plays, request: () => answer( manifest( { items: [ entry( 1, 'image' ) ], counts: COUNTS } ), 200, '"e1"' ) } );
		await content.start();
		await flush();
		const audio = FakeAudio.last;
		audio.emit( 'playing' );
		await vi.advanceTimersByTimeAsync( 10000 );
		await flush();
		// A pause for a call stops its time; going on adds no play.
		audio.emit( 'pause' );
		await vi.advanceTimersByTimeAsync( 5000 );
		audio.emit( 'playing' );
		await vi.advanceTimersByTimeAsync( 5000 );
		audio.emit( 'ended' );
		await flush();
		FakeAudio.last.emit( 'playing' );
		await vi.advanceTimersByTimeAsync( 2000 );
		content.stop();
		await vi.advanceTimersByTimeAsync( 60000 );
		expect( rows( plays ) ).toEqual( {
			// Placed at 0, 10 and 20 seconds: the same image again is another play.
			'image:1': [ 3, 22 ],
			'music:4': [ 1, 15 ],
			'music:5': [ 1, 2 ],
		} );
	} );

	it( 'counts a post by its item and post, and a kind the manifest does not name as plays', async () => {
		document.body.innerHTML = POST_TEMPLATE;
		const plays = counter();
		const { content } = setup( { plays, request: () => answer( manifest( { items: [ postEntry( 7, 70 ), entry( 2, 'image' ) ], music: [], counts: { post: 'post' } } ), 200, '"e1"' ) } );
		await content.start();
		await flush();
		await vi.advanceTimersByTimeAsync( 15000 );
		await flush();
		content.stop();
		expect( Object.keys( rows( plays ) ) ).toEqual( [ 'post:7:70', 'image:2' ] );
		expect( rows( plays )[ 'image:2' ][ 0 ] ).toBe( 1 );
		document.body.innerHTML = '';
	} );

	it( 'plays on without a counter', async () => {
		const { content, media } = setup( { plays: { start: 'no' } } );
		await content.start();
		await flush();
		expect( media.hidden ).toBe( false );
		content.stop();
	} );
} );

describe( 'a PDF\'s pages (#650)', () => {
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

	it( 'says the page of a PDF of two (#802)', async () => {
		const { content, media } = ready( { caches: false, request: () => answer( manifest( { items: pdf( 9, 2 ), music: [] } ), 200, '"e1"' ) } );
		await content.start();
		await flush();
		expect( label( media ) ).toBe( '1 of 2' );
		content.stop();
	} );

	it( 'plays the pages in a row, under one dot, saying which page is on screen', async () => {
		const items = [ ...pdf( 9, 3 ), entry( 1, 'image' ) ];
		const { content, media } = ready( { caches: false, request: () => answer( manifest( { items, music: [] } ), 200, '"e1"' ) } );
		let changes = 0;
		const changed = () => changes++;
		document.addEventListener( 'waitcast:shown', changed );
		await content.start();
		await flush();
		const seen = [];
		const dot = () => Array.from( media.querySelectorAll( '.wc-content-dots li' ) ).findIndex( ( li ) => 'is-current' === li.className );
		for ( let turn = 0; turn < 5; turn++ ) {
			seen.push( [ label( media ), dot(), changes ] );
			await vi.advanceTimersByTimeAsync( 10000 );
			await flush();
		}
		content.stop();
		document.removeEventListener( 'waitcast:shown', changed );
		// Each page is a change the eye expects (#276).
		expect( seen.map( ( one, at ) => one[ 2 ] - seen[ 0 ][ 2 ] - at ) ).toEqual( [ 0, 0, 0, 0, 0 ] );
		expect( seen.map( ( one ) => one.slice( 0, 2 ) ) ).toEqual( [
			[ '1 of 3', 0 ],
			[ '2 of 3', 0 ],
			[ '3 of 3', 0 ],
			[ '', 1 ],
			[ '1 of 3', 0 ],
		] );
	} );

	it( 'keeps the pages together in a shuffled list and as a more-often item', async () => {
		for ( const order of [ 'random', 'list' ] ) {
			const often = { mode: 'more', every: 2 };
			const items = 'random' === order
				? [ entry( 1, 'image' ), ...pdf( 9, 3 ), entry( 2, 'image' ) ]
				: [ entry( 1, 'image' ), ...pdf( 9, 3 ).map( ( one ) => Object.assign( one, { frequency: often } ) ), entry( 2, 'image' ), entry( 3, 'image' ) ];
			const { content, media } = ready( { caches: false, random: () => 0.6, request: () => answer( manifest( { order, items, music: [] } ), 200, '"e1"' ) } );
			await content.start();
			await flush();
			const labels = [];
			for ( let turn = 0; turn < 12; turn++ ) {
				labels.push( label( media ) || '-' );
				await vi.advanceTimersByTimeAsync( 10000 );
				await flush();
			}
			content.stop();
			const runs = labels.join( ' ' ).split( /\s*-\s*/ ).filter( Boolean );
			expect( runs.length ).toBeGreaterThan( 0 );
			runs.forEach( ( run, at ) => {
				// A run cut by the end of the watch is only ever the last one.
				const whole = '1 of 3 2 of 3 3 of 3';
				expect( at === runs.length - 1 ? whole.startsWith( run ) : run === whole ).toBe( true, order + ': ' + labels.join( ', ' ) );
			} );
		}
	} );

	it( 'shows no page label for a lone page, or without the stage\'s words', async () => {
		const lone = ready( { caches: false, request: () => answer( manifest( { items: [ page( 9, 1, 1 ), entry( 1, 'image' ) ], music: [] } ), 200, '"e1"' ) } );
		await lone.content.start();
		await flush();
		expect( lone.media.querySelector( 'img.wc-panel-image' ) ).not.toBe( null );
		expect( label( lone.media ) ).toBe( '' );
		lone.content.stop();

		const bare = setup( { caches: false, request: () => answer( manifest( { items: pdf( 9, 2 ), music: [] } ), 200, '"e1"' ) } );
		await bare.content.start();
		await flush();
		expect( bare.media.querySelector( 'img.wc-panel-image' ) ).not.toBe( null );
		expect( label( bare.media ) ).toBe( '' );
		bare.content.stop();
	} );

	it( 'counts a run of the pages as one play and every page\'s time', async () => {
		const counting = require( '../../assets/js/panel-plays.js' );
		const plays = counting.create( { storage: null, now: () => Date.now(), day: counting.dayIn( 'America/Sao_Paulo' ) } );
		const items = [ ...pdf( 9, 3 ), entry( 1, 'image' ) ];
		const { content } = ready( { caches: false, plays, request: () => answer( manifest( { items, music: [], counts: { pdf: 'run', image: 'plays' } } ), 200, '"e1"' ) } );
		await content.start();
		await flush();
		await vi.advanceTimersByTimeAsync( 50000 );
		await flush();
		content.stop();
		const rows = Object.fromEntries( ( plays.report().plays || [] ).map( ( row ) => [ row.kind + ':' + row.ref, [ row.plays, row.seconds ] ] ) );
		expect( rows[ 'pdf:9' ] ).toEqual( [ 2, 40 ] );
		expect( rows[ 'image:1' ] ).toEqual( [ 1, 10 ] );
	} );
} );

describe( 'the headlines ticker (#476)', () => {
	const STAGE = '<div class="wc-panel-c"><div class="wc-panel-stage"><div data-m></div>'
		+ '<div class="wc-panel-ticker" data-waitcast-ticker hidden><span>Latest</span>'
		+ '<div><div data-waitcast-ticker-track></div></div></div></div>'
		+ '<div class="wc-panel-band"></div></div>';

	const ticker = ( id, headlines, extra ) => Object.assign( { id, kind: 'ticker', version: 't' + id, headlines, from: null, to: null, when: 'always', waiting: 0 }, extra || {} );
	const text = ( id ) => entry( id, 'text', { url: '', bytes: 0, seconds: 15, title: 'Text ' + id, text: '' } );

	function mount( data ) {
		document.body.innerHTML = TEXT_TEMPLATE + POST_TEMPLATE + STAGE;
		Object.defineProperty( document.querySelector( '.wc-panel-band' ), 'offsetHeight', { value: 90 } );
		const media = document.querySelector( '[data-m]' );
		const made = setup( { request: () => answer( manifest( Object.assign( { music: [] }, data ) ), 200, '"e1"' ) } );
		made.content.attach( { media, playlist: null } );
		return Object.assign( made, {
			media,
			stage: document.querySelector( '.wc-panel-stage' ),
			bar: document.querySelector( '[data-waitcast-ticker]' ),
			track: document.querySelector( '[data-waitcast-ticker-track]' ),
		} );
	}

	afterEach( () => {
		document.body.innerHTML = '';
	} );

	it( 'runs the first ticker that can play, twice over, above the band', async () => {
		const headlines = [ 'Flu shots on Monday', 'New hours' ];
		const { content, stage, bar, track } = mount( { items: [ text( 1 ) ], tickers: [ ticker( 9, [ 'Not this one' ], { from: '11:00', to: '12:00' } ), ticker( 8, headlines ), ticker( 7, [ 'Nor this' ] ) ] } );
		await content.start();
		await flush();
		expect( bar.hidden ).toBe( false );
		expect( stage.classList.contains( 'has-ticker' ) ).toBe( true );
		expect( stage.style.getPropertyValue( '--wc-ticker-bottom' ) ).toBe( '90px' );
		const passes = track.querySelectorAll( '.wc-panel-ticker-pass' );
		expect( passes.length ).toBe( 2 );
		expect( [ ...passes[ 0 ].children ].map( ( el ) => el.textContent ) ).toEqual( headlines );
		expect( passes[ 0 ].hasAttribute( 'aria-hidden' ) ).toBe( false );
		expect( passes[ 1 ].getAttribute( 'aria-hidden' ) ).toBe( 'true' );
		expect( track.style.getPropertyValue( '--wc-ticker-seconds' ) ).toBe( '20s' );
		content.stop();
	} );

	it( 'counts the ticker by its time on the screen, new headlines and all (#649)', async () => {
		const counting = require( '../../assets/js/panel-plays.js' );
		const plays = counting.create( { storage: null, now: () => Date.now(), day: counting.dayIn( 'America/Sao_Paulo' ) } );
		document.body.innerHTML = TEXT_TEMPLATE + POST_TEMPLATE + STAGE;
		Object.defineProperty( document.querySelector( '.wc-panel-band' ), 'offsetHeight', { value: 90 } );
		const media = document.querySelector( '[data-m]' );
		let version = 't8';
		const made = setup( { plays, request: () => answer( manifest( { music: [], items: [ text( 1 ), text( 2 ) ], tickers: [ ticker( 8, [ 'One' ], { version } ) ], counts: { text: 'plays', ticker: 'time' } } ), 200, '"e' + version + '"' ) } );
		made.content.attach( { media, playlist: null } );
		await made.content.start();
		await flush();
		await vi.advanceTimersByTimeAsync( 15000 );
		version = 't8b';
		await made.content.poll();
		await flush();
		await vi.advanceTimersByTimeAsync( 15000 );
		made.content.stop();
		await vi.advanceTimersByTimeAsync( 60000 );
		const sent = Object.fromEntries( plays.report().plays.map( ( row ) => [ row.kind + ':' + row.ref, [ row.plays, row.seconds ] ] ) );
		expect( sent[ 'ticker:8' ] ).toEqual( [ 0, 30 ] );
		expect( sent[ 'text:1' ][ 0 ] + sent[ 'text:2' ][ 0 ] ).toBeGreaterThanOrEqual( 2 );
	} );

	it( 'runs longer with longer headlines', async () => {
		const { content, track } = mount( { items: [ text( 1 ) ], tickers: [ ticker( 8, [ 'x'.repeat( 200 ) ] ) ] } );
		await content.start();
		await flush();
		expect( track.style.getPropertyValue( '--wc-ticker-seconds' ) ).toBe( '44s' );
		content.stop();
	} );

	it( 'keeps its strip as the screen moves on', async () => {
		const { content, track } = mount( { items: [ text( 1 ), text( 2 ) ], tickers: [ ticker( 8, [ 'One' ] ) ] } );
		await content.start();
		await flush();
		const first = track.firstElementChild;
		await vi.advanceTimersByTimeAsync( 15000 );
		await flush();
		expect( document.querySelector( '[data-wc-text="title"]' ).textContent ).toBe( 'Text 2' );
		expect( track.firstElementChild ).toBe( first );
		content.stop();
	} );

	it( 'runs under a post\'s card too (#730)', async () => {
		const { content, stage, bar } = mount( { items: [ postEntry( 7, 70 ) ], tickers: [ ticker( 8, [ 'One' ] ) ] } );
		await content.start();
		await flush();
		expect( bar.hidden ).toBe( false );
		expect( stage.classList.contains( 'has-ticker' ) ).toBe( true );
		expect( bar.textContent ).toContain( 'One' );
		content.stop();
	} );

	it( 'finds a link card by the kind it is listed as, not the post card it plays as (#730)', async () => {
		const links = mount( { items: [ postEntry( 7, 70, null, { listed: 'link' } ) ], tickers: [ ticker( 8, [ 'Links' ], { under: { kinds: [ 'link' ], items: [] } } ) ] } );
		await links.content.start();
		await flush();
		expect( links.bar.hidden ).toBe( false );
		links.content.stop();
	} );

	it( 'leaves a link card out of a ticker kept to posts (#730)', async () => {
		const posts = mount( { items: [ postEntry( 7, 70, null, { listed: 'link' } ) ], tickers: [ ticker( 8, [ 'Posts' ], { under: { kinds: [ 'post' ], items: [] } } ) ] } );
		await posts.content.start();
		await flush();
		expect( posts.bar.hidden ).toBe( true );
		posts.content.stop();
	} );

	it( 'stays hidden with no ticker, or none in its window', async () => {
		const { content, bar } = mount( { items: [ text( 1 ) ], tickers: [ ticker( 9, [ 'Later' ], { from: '11:00', to: '12:00' } ) ] } );
		await content.start();
		await flush();
		expect( bar.hidden ).toBe( true );
		content.stop();
	} );

	it( 'shows where each headline comes from and how long ago, on the site\'s clock (#648)', async () => {
		document.documentElement.lang = 'en';
		const at = ( seconds ) => Math.floor( NOW.getTime() / 1000 ) - seconds;
		const said = new Intl.RelativeTimeFormat( 'en', { numeric: 'always', style: 'short' } );
		const headlines = [
			{ text: 'Flu shots', source: 'Health', at: at( 300 ) },
			{ text: 'New hours', source: '', at: null },
			{ text: 'Old one', source: 'Site', at: at( 3 * 3600 + 60 ) },
			{ text: 'Older', source: '', at: at( 2 * 86400 + 5 ) },
			{ text: 'Just now', source: '', at: at( 10 ) },
			{ text: 'Ahead', source: '', at: at( -600 ) },
		];
		const made = mount( { items: [ text( 1 ), text( 2 ) ], tickers: [ ticker( 8, headlines ) ] } );
		made.env.Intl = Intl;
		await made.content.start();
		await flush();
		const items = [ ...made.track.querySelector( '.wc-panel-ticker-pass' ).children ];
		expect( items[ 0 ].querySelector( '.wc-panel-ticker-source' ).textContent ).toBe( 'Health' );
		expect( items[ 1 ].querySelector( '.wc-panel-ticker-source' ) ).toBe( null );
		expect( items[ 1 ].querySelector( '.wc-panel-ticker-age' ) ).toBe( null );
		const age = ( index ) => items[ index ].querySelector( '.wc-panel-ticker-age' );
		expect( age( 0 ).textContent ).toBe( said.format( -5, 'minute' ) );
		expect( age( 2 ).textContent ).toBe( said.format( -3, 'hour' ) );
		expect( age( 3 ).textContent ).toBe( said.format( -2, 'day' ) );
		expect( age( 4 ).textContent ).toBe( said.format( -1, 'minute' ) );
		expect( age( 5 ).hidden ).toBe( true );
		expect( age( 0 ).hidden ).toBe( false );
		// The headline's own text sits between the two, as text.
		expect( items[ 0 ].childNodes[ 1 ].nodeType ).toBe( 3 );
		expect( items[ 0 ].childNodes[ 1 ].nodeValue ).toBe( 'Flu shots' );
		// Text and source count for the speed: 52 characters × 0.22 is under the floor.
		expect( made.track.style.getPropertyValue( '--wc-ticker-seconds' ) ).toBe( '20s' );

		const first = made.track.firstElementChild;
		await vi.advanceTimersByTimeAsync( 15 * 60000 );
		await flush();
		expect( made.track.firstElementChild ).toBe( first );
		expect( age( 0 ).textContent ).not.toBe( said.format( -5, 'minute' ) );
		expect( age( 0 ).textContent ).toBe( said.format( -Math.floor( ( Date.now() / 1000 - at( 300 ) ) / 60 ), 'minute' ) );
		made.content.stop();
		document.documentElement.lang = '';
	} );

	it( 'counts the source in the speed (#648)', async () => {
		const { content, track } = mount( { items: [ text( 1 ) ], tickers: [ ticker( 8, [ { text: 'x'.repeat( 100 ), source: 'y'.repeat( 100 ), at: null } ] ) ] } );
		await content.start();
		await flush();
		expect( track.style.getPropertyValue( '--wc-ticker-seconds' ) ).toBe( '44s' );
		content.stop();
	} );

	it( 'shows no age where the browser cannot say one (#648)', async () => {
		const { content, track } = mount( { items: [ text( 1 ) ], tickers: [ ticker( 8, [ { text: 'One', source: '', at: Math.floor( NOW.getTime() / 1000 ) - 120 } ] ) ] } );
		await content.start();
		await flush();
		const age = track.querySelector( '.wc-panel-ticker-age' );
		expect( age.hidden ).toBe( true );
		expect( age.textContent ).toBe( '' );
		content.stop();
	} );

	it( 'shows no age where the panel\'s language is one the browser refuses (#648)', async () => {
		document.documentElement.lang = 'not a language!';
		const made = mount( { items: [ text( 1 ) ], tickers: [ ticker( 8, [ { text: 'One', source: '', at: Math.floor( NOW.getTime() / 1000 ) - 120 } ] ) ] } );
		made.env.Intl = Intl;
		await made.content.start();
		await flush();
		expect( made.track.querySelector( '.wc-panel-ticker-age' ).hidden ).toBe( true );
		made.content.stop();
		document.documentElement.lang = '';
	} );

	it( 'leaves a stage without the strip alone', async () => {
		const { content, media } = setup( { request: () => answer( manifest( { items: [ text( 1 ) ], music: [], tickers: [ ticker( 8, [ 'One' ] ) ] } ), 200, '"e1"' ) } );
		document.body.innerHTML = TEXT_TEMPLATE;
		await content.start();
		await flush();
		expect( media.querySelector( '.wc-text' ) ).not.toBe( null );
		content.stop();
	} );

	describe( 'where a ticker runs and how tickers take turns (#675)', () => {
		const on = ( track ) => track.querySelector( '.wc-panel-ticker-pass' ).firstElementChild.textContent;
		const lap = async ( track ) => {
			track.dispatchEvent( new Event( 'animationiteration' ) );
			await flush();
			return on( track );
		};

		it( 'runs only under the kinds or the items it is kept to', async () => {
			const { content, bar, track } = mount( {
				items: [ text( 1 ), text( 2 ) ],
				tickers: [
					ticker( 9, [ 'Images only' ], { under: { kinds: [ 'image' ], items: [] } } ),
					ticker( 8, [ 'Under the second' ], { under: { kinds: [], items: [ 2 ] } } ),
					ticker( 7, [ 'Texts' ], { under: { kinds: [ 'text' ], items: [] } } ),
				],
			} );
			await content.start();
			await flush();
			expect( bar.hidden ).toBe( false );
			expect( on( track ) ).toBe( 'Texts', 'Neither the images\' ticker nor the second item\'s runs under the first text.' );
			await vi.advanceTimersByTimeAsync( 15000 );
			await flush();
			expect( document.querySelector( '[data-wc-text="title"]' ).textContent ).toBe( 'Text 2' );
			expect( on( track ) ).toBe( 'Texts', 'A new item on the stage never cuts a pass.' );
			expect( await lap( track ) ).toBe( 'Under the second', 'At the end of the pass the first ticker that may run takes the strip.' );
			content.stop();
		} );

		it( 'leaves the strip empty, at the end of its pass, under an item no ticker runs under', async () => {
			const { content, bar, track } = mount( {
				items: [ text( 1 ), text( 2 ) ],
				tickers: [ ticker( 8, [ 'First only' ], { under: { kinds: [], items: [ 1 ] } } ) ],
			} );
			await content.start();
			await flush();
			expect( on( track ) ).toBe( 'First only' );
			await vi.advanceTimersByTimeAsync( 15000 );
			await flush();
			expect( bar.hidden ).toBe( false, 'It ends its pass first.' );
			track.dispatchEvent( new Event( 'animationiteration' ) );
			await flush();
			expect( bar.hidden ).toBe( true );
			content.stop();
		} );

		it( 'keeps a ticker for its passes visible, then gives the strip to the next for its passes out', async () => {
			const { content, track } = mount( {
				items: [ text( 1 ) ],
				tickers: [ ticker( 9, [ 'Health' ], { cycle: { on: 2, off: 1 } } ), ticker( 8, [ 'City' ] ) ],
			} );
			await content.start();
			await flush();
			const seen = [ on( track ) ];
			for ( let i = 0; i < 5; i++ ) {
				seen.push( await lap( track ) );
			}
			expect( seen ).toEqual( [ 'Health', 'Health', 'City', 'Health', 'Health', 'City' ] );
			content.stop();
		} );

		it( 'takes turns among alternating tickers, in the manifest\'s order', async () => {
			const { content, track } = mount( {
				items: [ text( 1 ) ],
				tickers: [
					ticker( 9, [ 'One' ], { cycle: { on: 1, off: 1 } } ),
					ticker( 8, [ 'Two' ], { cycle: { on: 1, off: 1 } } ),
					ticker( 7, [ 'Three' ], { cycle: { on: 1, off: 1 } } ),
				],
			} );
			await content.start();
			await flush();
			const seen = [ on( track ) ];
			for ( let i = 0; i < 5; i++ ) {
				seen.push( await lap( track ) );
			}
			expect( seen ).toEqual( [ 'One', 'Two', 'Three', 'One', 'Two', 'Three' ], 'The first is back after one pass out, yet the turn goes on to the third.' );
			content.stop();
		} );

		it( 'keeps an alternating ticker on when nothing else may run', async () => {
			const { content, bar, track } = mount( { items: [ text( 1 ) ], tickers: [ ticker( 9, [ 'Alone' ], { cycle: { on: 1, off: 3 } } ) ] } );
			await content.start();
			await flush();
			const first = track.firstElementChild;
			await lap( track );
			await lap( track );
			expect( bar.hidden ).toBe( false );
			expect( track.firstElementChild ).toBe( first, 'Staying on, its scroll is not rebuilt.' );
			content.stop();
		} );

		it( 'takes new headlines at the end of the pass, not in the middle of it', async () => {
			let headlines = [ 'Old' ];
			let version = 'a';
			document.body.innerHTML = TEXT_TEMPLATE + POST_TEMPLATE + STAGE;
			const media = document.querySelector( '[data-m]' );
			const { content } = setup( { request: () => answer( manifest( { music: [], items: [ text( 1 ) ], tickers: [ ticker( 8, headlines, { version } ) ] } ), 200, '"e' + version + '"' ) } );
			content.attach( { media, playlist: null } );
			const track = document.querySelector( '[data-waitcast-ticker-track]' );
			await content.start();
			await flush();
			headlines = [ 'New' ];
			version = 'b';
			await content.poll();
			await flush();
			expect( on( track ) ).toBe( 'Old' );
			expect( await lap( track ) ).toBe( 'New' );
			content.stop();
		} );

		it( 'counts its passes on a clock where the track does not scroll', async () => {
			const { content, track } = mount( {
				items: [ text( 1 ) ],
				tickers: [ ticker( 9, [ 'One' ], { cycle: { on: 1, off: 1 } } ), ticker( 8, [ 'Two' ], { cycle: { on: 1, off: 1 } } ) ],
			} );
			track.style.animationName = 'none';
			await content.start();
			await flush();
			expect( on( track ) ).toBe( 'One' );
			await vi.advanceTimersByTimeAsync( 20000 );
			await flush();
			expect( on( track ) ).toBe( 'Two', 'A pass of 20 seconds ended on the clock.' );
			content.stop();
			expect( track.hasAttribute( 'data-wc-paced' ) ).toBe( true );
		} );
	} );
} );

describe( 'error and fallback paths (#539)', () => {
	/**
	 * A cache whose stored copies cannot be read back for the files
	 * `refuse` names, while the sync still sees them stored.
	 *
	 * @param {Object}   caches From {@link fakeCaches}.
	 * @param {Function} refuse Whether a key's copy cannot be read.
	 */
	function unreadable( caches, refuse ) {
		const real = caches.api.open.getMockImplementation();
		caches.api.open.mockImplementation( async () => {
			const cache = await real();
			return Object.assign( {}, cache, {
				// The sync asks with a request; playing asks with the key.
				match: ( key ) => ( 'string' === typeof key && refuse( key ) ? Promise.reject( new Error( 'storage' ) ) : cache.match( key ) ),
			} );
		} );
	}

	/**
	 * A promise and the function that settles it.
	 *
	 * @return {{ promise: Promise, resolve: Function }} The pair.
	 */
	function deferred() {
		let resolve;
		const promise = new Promise( ( done ) => {
			resolve = done;
		} );
		return { promise, resolve };
	}

	it( 'moves on at once from a video the device cannot play', async () => {
		const { content, media } = setup( { request: () => answer( manifest( { items: [ entry( 2, 'video', { seconds: 60 } ), entry( 1, 'image' ) ], music: [] } ) ) } );
		await content.start();
		await flush();
		const video = media.querySelector( 'video.wc-panel-video' );
		expect( video ).not.toBe( null );
		video.dispatchEvent( new Event( 'error' ) );
		await flush();
		expect( media.querySelector( 'video' ) ).toBe( null, 'A broken video is not left on screen for its 60 seconds.' );
		expect( media.querySelector( 'img.wc-panel-image' ) ).not.toBe( null );
		content.stop();
	} );

	it( 'skips an item whose stored copy cannot be read, without waiting for the watch', async () => {
		const items = [ entry( 1, 'image' ), entry( 6, 'image' ) ];
		const { content, caches, media } = setup( { request: () => answer( manifest( { items, music: [] } ) ) } );
		unreadable( caches, ( key ) => key.includes( '/1.jpg' ) );
		await content.start();
		await flush();
		expect( content.state().shown.id ).toBe( 6 );
		expect( media.querySelector( 'img.wc-panel-image' ) ).not.toBe( null );
		expect( content.state().cached ).not.toContain( keyOf( items[ 0 ] ) );
		content.stop();
	} );

	it( 'skips an item whose file left the cache since the list was made', async () => {
		const items = [ entry( 1, 'image' ), entry( 6, 'image' ) ];
		const { content, caches, media } = setup( { request: () => answer( manifest( { items, music: [] } ) ) } );
		await content.start();
		await flush();
		expect( content.state().shown.id ).toBe( 1 );
		// The browser evicts the next file under storage pressure.
		caches.store.delete( keyOf( items[ 1 ] ) );
		await vi.advanceTimersByTimeAsync( 10 * 1000 );
		expect( content.state().shown.id ).toBe( 1, 'The evicted item is skipped, and the one left plays again.' );
		expect( content.state().cached ).not.toContain( keyOf( items[ 1 ] ) );
		expect( media.querySelector( 'img.wc-panel-image' ) ).not.toBe( null );
		content.stop();
	} );

	it( 'never puts an image decoded late over the item that replaced it', async () => {
		const { content, media, env } = setup( { request: () => answer( manifest( { items: [ entry( 1, 'image' ), entry( 3, 'page', { url: 'https://news.test/', bytes: 0, seconds: 30 } ) ], music: [] } ) ) } );
		const decode = deferred();
		HTMLImageElement.prototype.decode = () => decode.promise;
		onTestFinished( () => delete HTMLImageElement.prototype.decode );
		await content.start();
		await flush();
		// The page plays while the image downloads; then the image decodes slowly.
		await vi.advanceTimersByTimeAsync( 30 * 1000 );
		expect( content.state().step.name ).toBe( 'decode' );
		const late = env.URL.createObjectURL.mock.results.at( -1 ).value;
		content.advance();
		await flush();
		expect( media.querySelector( 'iframe.wc-panel-page' ) ).not.toBe( null );
		decode.resolve();
		await flush();
		expect( media.querySelector( 'img' ) ).toBe( null );
		expect( media.querySelector( 'iframe.wc-panel-page' ) ).not.toBe( null );
		expect( env.URL.revokeObjectURL ).toHaveBeenCalledWith( late );
		content.stop();
	} );

	it( 'never puts a video that loads late over the item that replaced it', async () => {
		const { content, media } = setup( { request: () => answer( manifest( { items: [ entry( 2, 'video' ), entry( 3, 'page', { url: 'https://news.test/', bytes: 0, seconds: 30 } ) ], music: [] } ) ) } );
		await content.start();
		await flush();
		await vi.advanceTimersByTimeAsync( 30 * 1000 );
		expect( content.state().step.name ).toBe( 'first-frame' );
		content.advance();
		await flush();
		await vi.advanceTimersByTimeAsync( VIDEO_WAIT );
		expect( media.querySelector( 'video' ) ).toBe( null );
		expect( media.querySelector( 'iframe.wc-panel-page' ) ).not.toBe( null );
		content.stop();
	} );

	it( 'drops the blurred copy once the video\'s shape turns out to fill the stage (#494)', async () => {
		const state = { ready: 0 };
		Object.defineProperty( window.HTMLMediaElement.prototype, 'readyState', { configurable: true, get: () => state.ready } );
		onTestFinished( () => delete window.HTMLMediaElement.prototype.readyState );
		const size = { width: 0, height: 0 };
		Object.defineProperty( window.HTMLVideoElement.prototype, 'videoWidth', { configurable: true, get: () => size.width } );
		Object.defineProperty( window.HTMLVideoElement.prototype, 'videoHeight', { configurable: true, get: () => size.height } );
		onTestFinished( () => {
			delete window.HTMLVideoElement.prototype.videoWidth;
			delete window.HTMLVideoElement.prototype.videoHeight;
		} );
		const { content, media } = setup( { request: () => answer( manifest( { items: [ entry( 2, 'video', { fit: 'blur', seconds: 60 } ) ], music: [] } ) ) } );
		Object.defineProperty( media, 'clientWidth', { configurable: true, value: 1600 } );
		Object.defineProperty( media, 'clientHeight', { configurable: true, value: 900 } );
		await content.start();
		await flush();
		// Before its metadata the shape is unknown, so the copy is laid.
		const copy = media.querySelector( 'video.wc-panel-backdrop' );
		expect( copy ).not.toBe( null );
		size.width = 1920;
		size.height = 1080;
		state.ready = 1;
		media.querySelector( 'video.wc-panel-video' ).dispatchEvent( new Event( 'loadedmetadata' ) );
		expect( media.querySelector( '.wc-panel-backdrop' ) ).toBe( null );
		expect( copy.hasAttribute( 'src' ) ).toBe( false, 'The copy stops decoding.' );
		content.stop();
	} );

	it( 'downloads a file a manifest adds while a sync is still running', async () => {
		const slow = deferred();
		let items = [ entry( 1, 'image' ) ];
		const { content, fetch } = setup( {
			request: () => answer( manifest( { items, music: [] } ) ),
			fetch: async ( url ) => {
				if ( url.endsWith( '/1.jpg' ) ) {
					await slow.promise;
				}
				return served( url );
			},
		} );
		const started = content.start();
		await flush();
		expect( fetch ).toHaveBeenCalledTimes( 1 );
		items = [ entry( 1, 'image' ), entry( 6, 'image' ) ];
		const polled = content.poll();
		await flush();
		slow.resolve();
		await started;
		await polled;
		await flush();
		expect( fetch.mock.calls.map( ( call ) => call[ 0 ].split( '/' ).pop() ) ).toEqual( [ '1.jpg', '6.jpg' ], 'Not left for the next check, minutes later.' );
		content.stop();
	} );

	it( 'downloads again after Cache Storage failed once, instead of never again', async () => {
		const { content, caches, fetch } = setup();
		const real = caches.api.open.getMockImplementation();
		caches.api.open.mockImplementationOnce( () => Promise.reject( new Error( 'QuotaExceededError' ) ) );
		caches.api.open.mockImplementation( real );
		await content.start();
		expect( fetch ).not.toHaveBeenCalled();
		await content.sync();
		expect( fetch ).toHaveBeenCalledTimes( 4 );
		expect( content.report() ).toEqual( reported( 400, 0 ) );
		content.stop();
	} );

	it( 'plays the manifest when the browser will not keep a copy of it', async () => {
		const { content, env, media } = setup( { request: () => answer( manifest( { items: [ entry( 1, 'image' ) ], music: [] } ) ) } );
		env.localStorage = {
			getItem: () => null,
			setItem: () => {
				throw new Error( 'QuotaExceededError' );
			},
		};
		await content.start();
		await flush();
		expect( content.state().manifest.items ).toHaveLength( 1 );
		expect( media.querySelector( 'img.wc-panel-image' ) ).not.toBe( null );
		content.stop();
	} );

	it( 'starts empty when the kept manifest has no list of items', async () => {
		window.localStorage.setItem( MANIFEST_KEY, JSON.stringify( { day: '2026-12-07', items: 'none' } ) );
		const { content } = setup( { request: () => Promise.reject( new Error( 'offline' ) ) } );
		await content.start();
		expect( content.state().manifest ).toBe( null );
		content.stop();
	} );

	it( 'keeps to the device\'s own clock when the site\'s timezone is unknown to the browser', async () => {
		const env = win( fakeCaches() );
		const device = { request: () => answer( manifest( { items: [ entry( 1, 'image', { from: '00:00', to: '23:59' } ) ], music: [] } ) ), token: () => 'tok-1' };
		const content = createContent( { window: env, config: { timezone: 'Nowhere/Atlantis' }, device, fetch: async ( url ) => served( url ) } );
		const media = document.createElement( 'div' );
		content.attach( { media, playlist: document.createElement( 'div' ) } );
		await content.start();
		await flush();
		expect( media.querySelector( 'img.wc-panel-image' ) ).not.toBe( null );
		content.stop();
	} );

	it( 'skips a track whose stored copy cannot be read, and plays the next one instead', async () => {
		const { content, caches, playlist } = setup();
		unreadable( caches, ( key ) => key.includes( '/4.mp3' ) );
		await content.start();
		await flush();
		expect( playlist.textContent ).toBe( 'Item 5' );
		expect( FakeAudio.last.paused ).toBe( false );
		expect( content.state().cached ).not.toContain( keyOf( entry( 4, 'music' ) ) );
		content.stop();
	} );

	it( 'plays nothing when the music was stopped while its track was read', async () => {
		const { content, caches } = setup( { request: () => answer( manifest( { items: [], music: [ entry( 4, 'music' ) ] } ) ) } );
		const blob = deferred();
		const real = caches.api.open.getMockImplementation();
		caches.api.open.mockImplementation( async () => {
			const cache = await real();
			return Object.assign( {}, cache, {
				match: async ( key ) => ( 'string' === typeof key ? { headers: new Headers(), blob: () => blob.promise } : cache.match( key ) ),
			} );
		} );
		await content.start();
		await flush();
		expect( content.state().track.id ).toBe( 4 );
		content.stop();
		blob.resolve( new Blob( [ 'x' ] ) );
		await flush();
		expect( FakeAudio.last ).toBe( null, 'No player was made for a track read after the stop.' );
	} );

	it( 'reads the next track again when the one made ready will not load', async () => {
		const { content, playlist } = setup();
		await content.start();
		await flush();
		const first = FakeAudio.last;
		first.duration = 180;
		first.currentTime = 180 - PREPARE_AHEAD;
		first.emit( 'timeupdate' );
		await flush();
		const spare = FakeAudio.last;
		expect( content.state().prepared ).toBe( 5 );
		spare.emit( 'error' );
		expect( content.state().prepared ).toBe( null );
		expect( spare.src ).toBe( '', 'The broken track is let go.' );
		expect( playlist.textContent ).toBe( 'Item 4', 'The track playing goes on.' );
		first.emit( 'ended' );
		await flush();
		expect( playlist.textContent ).toBe( 'Item 5' );
		expect( first.paused ).toBe( false, 'Read again into the player that ended.' );
		expect( first.src ).toMatch( /^blob:wc-/ );
		content.stop();
	} );

	it( 'ends a content test at once when its track will not load, and the music goes on (#321)', async () => {
		const { content } = setup();
		await content.start();
		await flush();
		const music = FakeAudio.last;
		const done = content.sample( 0.5 );
		await flush();
		const sampler = FakeAudio.last;
		expect( music.paused ).toBe( true );
		sampler.onerror();
		await done;
		expect( content.state().held ).toBe( false );
		expect( music.paused ).toBe( false );
		content.stop();
	} );

	it( 'shows the sound button when only the content test is refused (#321)', async () => {
		const button = document.createElement( 'button' );
		button.setAttribute( 'data-wc-panel', 'sound' );
		button.hidden = true;
		document.body.appendChild( button );
		onTestFinished( () => button.remove() );
		const { content } = setup();
		await content.start();
		await flush();
		const done = content.sample( 0.6 );
		await flush();
		const sampler = FakeAudio.last;
		sampler.play = () => Promise.reject( new Error( 'NotAllowedError' ) );
		sampler.duration = 100;
		sampler.onloadedmetadata();
		await done;
		expect( button.hidden ).toBe( false );
		expect( content.state().held ).toBe( false );
		content.stop();
	} );

	it( 'tests the content with the reference tone when the track\'s stored copy cannot be read (#321)', async () => {
		const tones = [];
		const context = {
			state: 'running',
			currentTime: 0,
			destination: {},
			createOscillator: () => ( { frequency: {}, connect: () => {}, start: () => tones.push( 'start' ), stop: () => {} } ),
			createGain: () => ( { gain: { value: 0 }, connect: () => {} } ),
		};
		const { content, caches, env } = setup( { request: () => answer( manifest( { items: [], music: [ entry( 4, 'music' ) ] } ) ) } );
		env.AudioContext = function () {
			return context;
		};
		await content.start();
		await flush();
		unreadable( caches, ( key ) => key.includes( '/4.mp3' ) );
		const made = FakeAudio.last;
		const done = content.sample( 0.5 );
		await flush();
		expect( tones ).toEqual( [ 'start' ] );
		expect( FakeAudio.last ).toBe( made, 'No sampler for a file that cannot be read.' );
		await vi.advanceTimersByTimeAsync( REFERENCE_SECONDS * 1000 );
		await done;
		expect( content.state().held ).toBe( false );
		content.stop();
	} );

	it( 'ends the content test at once when the device cannot make the reference tone (#321)', async () => {
		const { content, env } = setup( { request: () => answer( manifest( { music: [] } ) ) } );
		env.AudioContext = function () {
			return {
				state: 'running',
				createOscillator: () => {
					throw new Error( 'NotSupportedError' );
				},
			};
		};
		await content.start();
		await flush();
		await content.sample( 0.5 );
		expect( content.state().held ).toBe( false );
		content.stop();
	} );

	it( 'lets a video that fails before its first frame go at once', async () => {
		const videos = [];
		const make = document.createElement.bind( document );
		const spy = vi.spyOn( document, 'createElement' ).mockImplementation( ( name ) => {
			const made = make( name );
			if ( 'video' === name ) {
				videos.push( made );
			}
			return made;
		} );
		onTestFinished( () => spy.mockRestore() );
		const { content, media, env } = setup( { request: () => answer( manifest( { items: [ entry( 2, 'video' ), entry( 3, 'page', { url: 'https://news.test/', bytes: 0, seconds: 30 } ) ], music: [] } ) ) } );
		await content.start();
		await flush();
		await vi.advanceTimersByTimeAsync( 30 * 1000 );
		expect( content.state().step.name ).toBe( 'first-frame' );
		const video = videos.at( -1 );
		const url = video.getAttribute( 'src' );
		video.dispatchEvent( new Event( 'error' ) );
		await flush();
		expect( media.querySelector( 'video' ) ).toBe( null );
		expect( env.URL.revokeObjectURL ).toHaveBeenCalledWith( url );
		content.stop();
	} );

	describe( 'a countdown\'s background that arrives late (#196)', () => {
		beforeEach( () => {
			document.body.innerHTML = COUNTDOWN_TEMPLATE;
		} );

		afterEach( () => {
			document.body.innerHTML = '';
		} );

		const PAGE = entry( 3, 'page', { url: 'https://news.test/', bytes: 0, seconds: 30 } );
		const withImage = ( seconds ) => entry( 8, 'countdown', { url: 'https://site.test/wp-content/uploads/bg.jpg', bytes: 10, seconds: 15, title: 'Enrolment', countdown: { target: Math.floor( Date.now() / 1000 ) + seconds, show: 'dhms', text: '' } } );

		it( 'never draws it over the item that replaced it, when its stored copy is read late', async () => {
			const bg = withImage( 7200 );
			const { content, caches, media } = setup( { request: () => answer( manifest( { items: [ bg, PAGE ], music: [] } ) ) } );
			caches.store.set( keyOf( bg ), { headers: new Headers( { 'Content-Type': 'image/jpeg' } ) } );
			const blob = deferred();
			const real = caches.api.open.getMockImplementation();
			caches.api.open.mockImplementation( async () => {
				const cache = await real();
				return Object.assign( {}, cache, {
					match: async ( key ) => ( 'string' === typeof key && key === keyOf( bg ) ? { headers: new Headers(), blob: () => blob.promise } : cache.match( key ) ),
				} );
			} );
			await content.start();
			await flush();
			// The first turn counts without its background; the next one reads it.
			await vi.advanceTimersByTimeAsync( ( 15 + 30 ) * 1000 );
			expect( content.state().step ).toMatchObject( { name: 'show', item: 8 } );
			expect( media.querySelector( '.wc-countdown' ) ).toBe( null, 'Waiting on its background.' );
			content.advance();
			await flush();
			blob.resolve( new Blob( [ 'x' ] ) );
			await flush();
			expect( media.querySelector( '.wc-countdown' ) ).toBe( null );
			expect( media.querySelector( 'iframe.wc-panel-page' ) ).not.toBe( null );
			content.stop();
		} );

		it( 'never draws it over the item that replaced it, when its image decodes late', async () => {
			const decode = deferred();
			HTMLImageElement.prototype.decode = () => decode.promise;
			onTestFinished( () => delete HTMLImageElement.prototype.decode );
			const { content, media } = setup( { caches: false, request: () => answer( manifest( { items: [ withImage( 7200 ), PAGE ], music: [] } ) ) } );
			await content.start();
			await flush();
			expect( content.state().step.name ).toBe( 'decode' );
			content.advance();
			await flush();
			decode.resolve();
			await flush();
			expect( media.querySelector( '.wc-countdown' ) ).toBe( null );
			expect( media.querySelector( 'iframe.wc-panel-page' ) ).not.toBe( null );
			content.stop();
		} );

		it( 'moves on without drawing it when the count ran out while its image decoded', async () => {
			const decode = deferred();
			HTMLImageElement.prototype.decode = () => decode.promise;
			onTestFinished( () => delete HTMLImageElement.prototype.decode );
			const { content, media } = setup( { caches: false, request: () => answer( manifest( { items: [ withImage( 2 ), PAGE ], music: [] } ) ) } );
			await content.start();
			await flush();
			expect( content.state().shown.id ).toBe( 8 );
			await vi.advanceTimersByTimeAsync( 3000 );
			decode.resolve();
			await flush();
			expect( content.state().shown.id ).toBe( 3 );
			expect( media.querySelector( '.wc-countdown' ) ).toBe( null, 'A count at zero is not left on screen.' );
			expect( media.querySelector( 'iframe.wc-panel-page' ) ).not.toBe( null );
			content.stop();
		} );
	} );

	it( 'plays a video whose frame the browser will not hand to the light blurred background (#496)', async () => {
		const context = vi.spyOn( window.HTMLCanvasElement.prototype, 'getContext' ).mockImplementation( () => ( {
			drawImage: () => {
				throw new Error( 'SecurityError' );
			},
		} ) );
		Object.defineProperty( window.HTMLMediaElement.prototype, 'readyState', { configurable: true, get: () => 4 } );
		Object.defineProperty( window.HTMLVideoElement.prototype, 'videoWidth', { configurable: true, get: () => 1080 } );
		Object.defineProperty( window.HTMLVideoElement.prototype, 'videoHeight', { configurable: true, get: () => 1920 } );
		onTestFinished( () => {
			context.mockRestore();
			delete window.HTMLMediaElement.prototype.readyState;
			delete window.HTMLVideoElement.prototype.videoWidth;
			delete window.HTMLVideoElement.prototype.videoHeight;
		} );
		const { content, media } = setup( { request: () => answer( manifest( { items: [ entry( 2, 'video', { fit: 'frame', seconds: 10 } ), entry( 1, 'image' ) ], music: [] } ) ) } );
		Object.defineProperty( media, 'clientWidth', { configurable: true, value: 1600 } );
		Object.defineProperty( media, 'clientHeight', { configurable: true, value: 900 } );
		await content.start();
		await flush();
		const video = media.querySelector( 'video.wc-panel-video' );
		expect( video ).not.toBe( null );
		expect( media.querySelector( 'canvas.wc-panel-backdrop' ) ).not.toBe( null );
		// jsdom never ends a video: its own time, and the slack, move the show on.
		await vi.advanceTimersByTimeAsync( 10 * 1000 + VIDEO_SLACK );
		expect( media.querySelector( 'img.wc-panel-image' ) ).not.toBe( null, 'The video was timed and the show went on.' );
		content.stop();
	} );

	it( 'makes no next track ready when its stored copy cannot be read', async () => {
		const { content, caches, playlist } = setup();
		await content.start();
		await flush();
		unreadable( caches, ( key ) => key.includes( '/5.mp3' ) );
		const first = FakeAudio.last;
		first.duration = 180;
		first.currentTime = 180 - PREPARE_AHEAD;
		first.emit( 'timeupdate' );
		await flush();
		expect( content.state().prepared ).toBe( null );
		// At the fade there is nothing silent to fade into.
		first.currentTime = 176.5;
		first.emit( 'timeupdate' );
		expect( content.state().fading ).toBe( false );
		expect( playlist.textContent ).toBe( 'Item 4' );
		content.stop();
	} );
} );

describe( 'a sync group (#651)', () => {
	const length = ( one ) => one.seconds * 1000;
	const at = ( offset ) => Math.floor( NOW / SYNC_PERIOD ) * SYNC_PERIOD + offset;
	const group = ( extra ) => Object.assign( { order: 'list', seed: 7, mode: 'sync', index: 0, count: 2, length }, extra || {} );
	const images = ( count ) => Array.from( { length: count }, ( _, n ) => entry( n + 1, 'image' ) );

	it( 'mutes a video\'s sound on every member but the first in sync', () => {
		const items = [ entry( 2, 'video', { sound: true } ), entry( 1, 'image' ) ];
		const follower = syncSound( manifest( { items, sync: { group: 1, mode: 'sync', index: 1, count: 2, sound: false } } ) );
		expect( follower.items.map( ( one ) => one.sound ) ).toEqual( [ false, undefined ] );
		const first = manifest( { items, sync: { group: 1, mode: 'sync', index: 0, count: 2, sound: true } } );
		expect( syncSound( first ) ).toBe( first );
		const alone = manifest( { items } );
		expect( syncSound( alone ) ).toBe( alone );
	} );

	describe( 'on the panel', () => {
		let played;
		beforeEach( () => {
			played = [];
			vi.spyOn( window.HTMLMediaElement.prototype, 'play' ).mockImplementation( function () {
				played.push( this );
				return Promise.resolve();
			} );
			vi.spyOn( window.HTMLMediaElement.prototype, 'pause' ).mockImplementation( () => {} );
		} );
		afterEach( () => {
			vi.restoreAllMocks();
		} );
		const sync = ( index ) => ( { group: 5, mode: 'sync', index, count: 2, sound: 0 === index } );
		const shown = ( media ) => {
			const el = media.querySelector( 'img, video' );
			return el ? el.getAttribute( 'src' ) : '';
		};

		it( 'shows what the other members show, whenever it starts', async () => {
			vi.setSystemTime( at( 4000 ) );
			const items = images( 3 );
			const one = setup( { caches: false, request: () => answer( manifest( { items, music: [], sync: sync( 0 ) } ), 200, '"e1"' ) } );
			await one.content.start();
			await flush();
			await vi.advanceTimersByTimeAsync( 13000 );
			const two = setup( { caches: false, request: () => answer( manifest( { items, music: [], sync: sync( 1 ) } ), 200, '"e1"' ) } );
			await two.content.start();
			await flush();
			expect( shown( two.media ) ).toBe( shown( one.media ) );
			expect( shown( one.media ) ).toContain( '/2.jpg' );
			await vi.advanceTimersByTimeAsync( 3100 );
			await flush();
			expect( shown( one.media ) ).toContain( '/3.jpg', 'The turn ends with the group\'s slot, not a full item later.' );
			expect( shown( two.media ) ).toBe( shown( one.media ) );
			one.content.stop();
			two.content.stop();
		} );

		it( 'shows the next ready entry for a slot whose file it lacks', async () => {
			vi.setSystemTime( at( 1000 ) );
			const items = images( 3 );
			const made = setup( {
				request: () => answer( manifest( { items, music: [], sync: sync( 1 ) } ), 200, '"e1"' ),
				fetch: async ( url ) => ( /\/1\.jpg/.test( url ) ? new Response( '', { status: 404 } ) : served( url ) ),
			} );
			await made.content.start();
			await flush();
			await vi.advanceTimersByTimeAsync( 100 );
			await flush();
			const id = () => made.content.state().shown.id;
			expect( id() ).toBe( 2 );
			await vi.advanceTimersByTimeAsync( 9000 );
			await flush();
			expect( id() ).toBe( 2, 'Slot 2 is item 2 itself.' );
			await vi.advanceTimersByTimeAsync( 10000 );
			await flush();
			expect( id() ).toBe( 3 );
			made.content.stop();
		} );

		it( 'starts a video where the group is, keeps it in step and holds it to the slot\'s end', async () => {
			vi.setSystemTime( at( 6000 ) );
			const items = [ entry( 2, 'video', { sound: true } ), entry( 1, 'image' ) ];
			const made = setup( { caches: false, request: () => answer( manifest( { items, music: [], sync: sync( 1 ) } ), 200, '"e1"' ) } );
			await made.content.start();
			await flush();
			await vi.advanceTimersByTimeAsync( VIDEO_WAIT );
			await flush();
			const video = made.media.querySelector( 'video' );
			expect( video ).not.toBe( null );
			expect( video.currentTime ).toBeGreaterThanOrEqual( 6 );
			expect( video.currentTime ).toBeLessThan( 6 + VIDEO_WAIT / 1000 + 0.1 );
			expect( video.muted ).toBe( true, 'Only the first member plays the sound.' );
			Object.defineProperty( video, 'paused', { value: false, configurable: true } );
			video.currentTime = 1;
			await vi.advanceTimersByTimeAsync( SYNC_CHECK );
			const fixed = video.currentTime;
			expect( fixed ).toBeGreaterThan( 6 );
			expect( fixed ).toBeLessThanOrEqual( ( Date.now() - at( 0 ) ) / 1000 );
			expect( fixed ).toBeGreaterThan( ( Date.now() - at( 0 ) - SYNC_CHECK ) / 1000, 'Put on the group\'s time at the last check.' );
			// Just before the next check, a drift under the limit.
			const next = at( 0 ) + fixed * 1000 + SYNC_CHECK;
			await vi.advanceTimersByTimeAsync( next - 1 - Date.now() );
			video.currentTime = ( next - at( 0 ) + SYNC_DRIFT - 100 ) / 1000;
			const close = video.currentTime;
			await vi.advanceTimersByTimeAsync( 1 );
			expect( video.currentTime ).toBe( close, 'A drift under the limit is left alone.' );
			const before = made.content.state().shown;
			video.dispatchEvent( new Event( 'ended' ) );
			await flush();
			expect( made.content.state().shown ).toBe( before, 'A video that ends early holds its slot.' );
			await vi.advanceTimersByTimeAsync( at( 20000 ) - Date.now() );
			await flush();
			expect( made.media.querySelector( 'img' ) ).not.toBe( null );
			made.content.stop();
		} );

		it( 'goes back to the group\'s time after a message and ends a call\'s video with its slot', async () => {
			vi.setSystemTime( at( 2000 ) );
			const items = [ entry( 2, 'video', { sound: true } ), entry( 1, 'image' ) ];
			const made = setup( { caches: false, request: () => answer( manifest( { items, music: [], sync: sync( 0 ) } ), 200, '"e1"' ) } );
			await made.content.start();
			await flush();
			await vi.advanceTimersByTimeAsync( VIDEO_WAIT );
			await flush();
			const first = made.media.querySelector( 'video' );
			made.content.quiet( true );
			await vi.advanceTimersByTimeAsync( 4000 );
			made.content.quiet( false );
			await flush();
			const video = made.media.querySelector( 'video' );
			expect( played ).toContain( video );
			expect( video.currentTime ).toBeCloseTo( ( Date.now() - at( 0 ) ) / 1000, 0 );
			expect( made.content.state().shown.sync.start ).toBe( at( 0 ) );
			expect( first ).toBe( video, 'The same video, moved to the group\'s time.' );
			// A call holds the voiced video; it still ends with its slot.
			made.content.hold();
			await vi.advanceTimersByTimeAsync( 3000 );
			made.content.release();
			await vi.advanceTimersByTimeAsync( at( 20000 ) - Date.now() - 50 );
			expect( made.media.querySelector( 'img' ) ).toBe( null );
			await vi.advanceTimersByTimeAsync( 100 );
			await flush();
			expect( made.media.querySelector( 'img' ) ).not.toBe( null, 'The image\'s slot came on time, not 3 s late.' );
			made.content.stop();
		} );

		it( 'leaves out what is outside its hours, and idles with nothing to play (#802)', async () => {
			vi.setSystemTime( at( 1000 ) );
			const night = { from: '00:00', to: '00:01' };
			const items = [ entry( 1, 'image', night ), entry( 2, 'image' ), entry( 3, 'image' ) ];
			const made = setup( { caches: false, request: () => answer( manifest( { items, music: [], sync: sync( 0 ) } ), 200, '"e1"' ) } );
			await made.content.start();
			await flush();
			const seen = [];
			for ( let turn = 0; turn < 4; turn++ ) {
				seen.push( made.content.state().shown.id );
				await vi.advanceTimersByTimeAsync( 10000 );
				await flush();
			}
			// The group's slots are items 2 and 3 alone, not a slot of 1 filled by the next.
			expect( seen ).toEqual( [ 2, 3, 2, 3 ] );
			made.content.stop();

			window.localStorage.clear();
			const none = setup( { caches: false, request: () => answer( manifest( { items: [ entry( 1, 'image', night ) ], music: [], sync: sync( 0 ) } ), 200, '"e1"' ) } );
			await none.content.start();
			await flush();
			expect( none.content.state().shown ).toBe( null );
			expect( none.media.hidden ).toBe( true );
			none.content.stop();
		} );

		it( 'idles when no slot\'s file is ready (#802)', async () => {
			vi.setSystemTime( at( 1000 ) );
			const made = setup( {
				request: () => answer( manifest( { items: images( 2 ), music: [], sync: sync( 0 ) } ), 200, '"e1"' ),
				fetch: async () => new Response( '', { status: 404 } ),
			} );
			await made.content.start();
			await flush();
			expect( made.content.state().shown ).toBe( null );
			made.content.stop();
		} );

		it( 'adds the card\'s time only to a video\'s opening card with words (#802)', async () => {
			const cases = [
				entry( 1, 'image', { seconds: 10, caption: { title: 'Hello', text: '', place: 'bottom', ground: 'band', show: 'card' } } ),
				entry( 1, 'video', { seconds: 10, caption: { title: 'Hello', text: '', place: 'bottom', ground: 'band', show: 'always' } } ),
				entry( 1, 'video', { seconds: 10, caption: { title: '', text: '', place: 'bottom', ground: 'band', show: 'card' } } ),
			];
			for ( const first of cases ) {
				window.localStorage.clear();
				vi.setSystemTime( at( 10500 ) );
				const made = setup( { caches: false, request: () => answer( manifest( { items: [ first, entry( 2, 'image' ) ], music: [], sync: sync( 1 ) } ), 200, '"e1"' ) } );
				await made.content.start();
				await flush();
				expect( made.content.state().shown.id ).toBe( 2, first.kind + ' ' + first.caption.show );
				made.content.stop();
			}
		} );

		describe( 'a video with an opening card (#802)', () => {
			const card = { title: 'Welcome', text: '', place: 'bottom', ground: 'band', show: 'card' };
			// The card's 5 s come before the video's 10 s in the slot.
			const SLOT = 5000 + 10000;

			/** A member joining the group `offset` ms into the video's slot. */
			async function join( offset, extra, index ) {
				vi.setSystemTime( at( offset ) );
				const items = [ entry( 2, 'video', Object.assign( { caption: card, seconds: 10 }, extra ) ), entry( 1, 'image' ) ];
				const made = setup( { caches: false, request: () => answer( manifest( { items, music: [], sync: sync( undefined === index ? 1 : index ) } ), 200, '"e1"' ) } );
				await made.content.start();
				await flush();
				return made;
			}
			const opening = ( media ) => media.querySelector( '.wc-panel-caption.is-opening' );

			it( 'holds the whole card for a member there from the start, then plays, and ends with the slot', async () => {
				const made = await join( 0 );
				const video = made.media.querySelector( 'video' );
				expect( opening( made.media ) ).not.toBe( null );
				await vi.advanceTimersByTimeAsync( 5000 - 50 );
				expect( opening( made.media ) ).not.toBe( null );
				expect( played ).not.toContain( video );
				await vi.advanceTimersByTimeAsync( 100 );
				expect( opening( made.media ) ).toBe( null );
				expect( played ).toContain( video );
				expect( video.currentTime ).toBe( 0 );
				await vi.advanceTimersByTimeAsync( at( SLOT ) - Date.now() - 50 );
				expect( made.media.querySelector( 'img' ) ).toBe( null );
				await vi.advanceTimersByTimeAsync( 100 );
				await flush();
				expect( made.media.querySelector( 'img' ) ).not.toBe( null );
				made.content.stop();
			} );

			it( 'holds what is left of the card for a member that joins during it', async () => {
				const made = await join( 2000 );
				const video = made.media.querySelector( 'video' );
				expect( opening( made.media ) ).not.toBe( null );
				await vi.advanceTimersByTimeAsync( 3000 - 50 );
				expect( opening( made.media ) ).not.toBe( null );
				await vi.advanceTimersByTimeAsync( 100 );
				expect( opening( made.media ) ).toBe( null );
				expect( played ).toContain( video );
				expect( video.currentTime ).toBe( 0 );
				await vi.advanceTimersByTimeAsync( at( SLOT ) - Date.now() - 50 );
				expect( made.media.querySelector( 'img' ) ).toBe( null );
				made.content.stop();
			} );

			it( 'drops the card and starts where the group is for a member that joins after it', async () => {
				const made = await join( 8000 );
				const video = made.media.querySelector( 'video' );
				expect( opening( made.media ) ).toBe( null );
				expect( video.currentTime ).toBe( 3 );
				expect( played.filter( ( one ) => one === video ) ).toHaveLength( 1 );
				await vi.advanceTimersByTimeAsync( at( SLOT ) - Date.now() - 50 );
				expect( made.media.querySelector( 'img' ) ).toBe( null );
				await vi.advanceTimersByTimeAsync( 100 );
				await flush();
				expect( made.media.querySelector( 'img' ) ).not.toBe( null );
				made.content.stop();
			} );

			it( 'starts a voiced video once, with its sound, for the first member joining after the card', async () => {
				const made = await join( 8000, { sound: true }, 0 );
				const video = made.media.querySelector( 'video' );
				expect( opening( made.media ) ).toBe( null );
				expect( video.muted ).toBe( false );
				expect( played.filter( ( one ) => one === video ) ).toHaveLength( 1 );
				made.content.stop();
			} );

			it( 'catches a late member\'s play, and takes one that answers nothing', async () => {
				const caught = vi.fn();
				window.HTMLMediaElement.prototype.play.mockImplementation( () => ( { catch: caught } ) );
				let made = await join( 8000 );
				expect( caught ).toHaveBeenCalledTimes( 1 );
				made.content.stop();
				window.HTMLMediaElement.prototype.play.mockImplementation( () => undefined );
				made = await join( 8000 );
				expect( made.media.querySelector( 'video' ).currentTime ).toBe( 3 );
				made.content.stop();
			} );

			it( 'leaves a paused member\'s video where it stands', async () => {
				const made = await join( 8000 );
				const video = made.media.querySelector( 'video' );
				Object.defineProperty( video, 'paused', { value: true, configurable: true } );
				video.currentTime = 1;
				await vi.advanceTimersByTimeAsync( SYNC_CHECK * 2 );
				expect( video.currentTime ).toBe( 1 );
				made.content.stop();
			} );
		} );
	} );
} );

describe( 'an online video (#652)', () => {
	/** A stand-in for panel-stream.js that records what the player asks. */
	function fakeStream() {
		const opened = [];
		return {
			opened,
			open( item, env ) {
				const element = document.createElement( 'iframe' );
				element.className = 'wc-panel-stream';
				const made = {
					element,
					item,
					env,
					started: false,
					ended: false,
					closed: false,
					calls: [],
					mute: ( on ) => made.calls.push( 'mute:' + on ),
					pause: () => made.calls.push( 'pause' ),
					play: () => made.calls.push( 'play' ),
					restart: () => made.calls.push( 'restart' ),
					close: () => {
						made.closed = true;
					},
				};
				opened.push( made );
				return made;
			},
		};
	}

	function video( id, extra ) {
		return entry( id, 'stream', Object.assign( {
			url: 'https://www.youtube-nocookie.com/embed/v' + id,
			bytes: 0,
			seconds: 300,
			sound: true,
			stream: { provider: 'youtube', ends: 'video', live: false },
		}, extra || {} ) );
	}

	function run( items, options ) {
		const streams = fakeStream();
		const made = setup( Object.assign( { stream: streams, hls: 'https://site.test/libs/js/hls-light-1.7.5.min.js', request: () => answer( manifest( { items, music: [] } ) ) }, options || {} ) );
		return Object.assign( made, { streams } );
	}

	const PAGE = () => entry( 3, 'page', { url: 'https://news.test/', bytes: 0, seconds: 30 } );

	it( 'opens the player on the stage, unmutes it once it plays and moves on when the video ends', async () => {
		const { content, media, streams, playlist } = run( [ video( 1 ), PAGE() ], { request: () => answer( manifest( { items: [ video( 1 ), PAGE() ], music: [ entry( 4, 'music' ) ] } ) ) } );
		await content.start();
		const player = streams.opened[ 0 ];
		expect( media.querySelector( '.wc-panel-stream' ) ).toBe( player.element );
		expect( media.hidden ).toBe( false );
		expect( player.env.loop ).toBe( false );
		expect( player.env.hls ).toBe( 'https://site.test/libs/js/hls-light-1.7.5.min.js' );
		expect( content.state().voiced ).toBe( true, 'Its sound holds the music.' );
		expect( playlist.hidden ).toBe( true, 'Nor is the paused track named (#677).' );
		player.env.onStart();
		expect( player.calls ).toEqual( [ 'mute:false' ] );
		player.env.onEnd();
		await flush();
		expect( player.closed ).toBe( true );
		expect( media.querySelector( 'iframe.wc-panel-page' ) ).not.toBe( null );
		// A late word from the closed player moves nothing.
		player.env.onEnd();
		player.env.onFail();
		await flush();
		expect( media.querySelector( 'iframe.wc-panel-page' ) ).not.toBe( null );
		expect( content.report() ).toMatchObject( { stream_failures: 0 } );
		expect( content.report() ).not.toHaveProperty( 'stream_failure_ago' );
		content.stop();
	} );

	it( 'ends at the item\'s seconds at most', async () => {
		const { content, media, streams } = run( [ video( 1, { seconds: 60 } ), PAGE() ] );
		await content.start();
		await vi.advanceTimersByTimeAsync( 60 * 1000 - 1 );
		expect( streams.opened[ 0 ].closed ).toBe( false );
		await vi.advanceTimersByTimeAsync( 1 );
		expect( streams.opened[ 0 ].closed ).toBe( true );
		expect( media.querySelector( 'iframe.wc-panel-page' ) ).not.toBe( null );
		content.stop();
	} );

	it( 'plays again until its time an item shown for its time, a stream and a sync slot', async () => {
		const timed = run( [ video( 1, { stream: { provider: 'youtube', ends: 'time', live: false } } ) ] );
		await timed.content.start();
		expect( timed.streams.opened[ 0 ].env.loop ).toBe( true );
		timed.content.stop();
		// Each run starts from its own manifest, never the one kept by the last.
		window.localStorage.clear();

		const live = run( [ video( 1, { stream: { provider: 'hls', ends: 'video', live: true } } ) ] );
		await live.content.start();
		expect( live.streams.opened[ 0 ].env.loop ).toBe( true );
		live.content.stop();
		window.localStorage.clear();

		const streams = fakeStream();
		const member = setup( { stream: streams, caches: false, request: () => answer( manifest( { items: [ video( 1 ) ], music: [], sync: { group: 1, mode: 'sync', index: 0, count: 2, sound: true } } ) ) } );
		await member.content.start();
		await flush();
		expect( streams.opened ).toHaveLength( 1 );
		expect( member.content.state().shown.sync ).toBeTruthy();
		expect( streams.opened[ 0 ].env.loop ).toBe( true, 'A sync group\'s slot is the item\'s time.' );
		member.content.stop();
	} );

	it( 'plays a playlist by turns, each video timed by the player (#732)', async () => {
		const list = ( turn, ends ) => video( 1, { seconds: 60, stream: { provider: 'youtube', ends: ends || 'video', live: false, playlist: true, turn } } );
		const whole = run( [ list( 'whole', 'time' ), PAGE() ] );
		await whole.content.start();
		const player = whole.streams.opened[ 0 ];
		expect( player.env ).toMatchObject( { loop: false, turn: 'whole', each: 60000, first: 0 } );
		// Each video re-arms the item's watch: three videos outlast its seconds.
		for ( let video = 0; video < 3; video++ ) {
			player.env.onVideo( video, 3 );
			await vi.advanceTimersByTimeAsync( 60000 );
			expect( player.closed ).toBe( false );
		}
		player.env.onEnd();
		await flush();
		expect( player.closed ).toBe( true );
		whole.content.stop();
		window.localStorage.clear();

		const one = run( [ list( 'one' ), PAGE() ] );
		await one.content.start();
		expect( one.streams.opened[ 0 ].env ).toMatchObject( { turn: 'one', first: 0 } );
		one.streams.opened[ 0 ].env.onVideo( 4, 6 );
		one.content.stop();
		const again = run( [ list( 'one' ), PAGE() ] );
		await again.content.start();
		expect( again.streams.opened[ 0 ].env.first ).toBe( 5, 'The next turn starts after the video this panel played last.' );
		again.content.stop();
	} );

	it( 'moves a stalled playlist on a little after one video\'s time (#732)', async () => {
		const { content, streams } = run( [ video( 1, { seconds: 60, stream: { provider: 'youtube', ends: 'video', live: false, playlist: true, turn: 'whole' } } ), PAGE() ] );
		await content.start();
		await vi.advanceTimersByTimeAsync( 60000 + 19999 );
		expect( streams.opened[ 0 ].closed ).toBe( false );
		await vi.advanceTimersByTimeAsync( 1 );
		expect( streams.opened[ 0 ].closed ).toBe( true );
		content.stop();
	} );

	it( 'plays by turns only a playlist with a turn it knows, and starts each turn anew (#802)', async () => {
		const list = ( stream ) => video( 1, { seconds: 60, stream: Object.assign( { provider: 'youtube', ends: 'video', live: false }, stream ) } );
		for ( const stream of [ { playlist: false, turn: 'whole' }, { playlist: true, turn: 'all' } ] ) {
			window.localStorage.clear();
			const made = run( [ list( stream ), PAGE() ] );
			await made.content.start();
			expect( made.streams.opened[ 0 ].env.turn ).toBe( '' );
			made.content.stop();
		}
		window.localStorage.clear();
		const lone = run( [ list( { playlist: true, turn: 'whole' } ) ] );
		await lone.content.start();
		lone.streams.opened[ 0 ].env.onEnd();
		await flush();
		expect( lone.streams.opened ).toHaveLength( 2, 'Each turn opens the playlist anew.' );
		expect( lone.streams.opened[ 0 ].closed ).toBe( true );
		lone.content.stop();
	} );

	it( 'keeps only the video a turn by one played while it is on the stage (#802)', async () => {
		const list = ( turn ) => video( 1, { seconds: 60, stream: { provider: 'youtube', ends: 'video', live: false, playlist: true, turn } } );
		const whole = run( [ list( 'whole' ), PAGE() ] );
		await whole.content.start();
		whole.streams.opened[ 0 ].env.onVideo( 4, 6 );
		whole.content.stop();
		// Each run reads its own list, not the one the last run kept.
		window.localStorage.removeItem( MANIFEST_KEY );
		let next = run( [ list( 'one' ), PAGE() ] );
		await next.content.start();
		const player = next.streams.opened.at( -1 );
		expect( player.env.first ).toBe( 0, 'A whole turn keeps no place.' );
		player.env.onVideo( 2, 6 );
		player.env.onEnd();
		await flush();
		player.env.onVideo( 5, 6 );
		next.content.stop();
		window.localStorage.removeItem( MANIFEST_KEY );
		next = run( [ list( 'one' ), PAGE() ] );
		await next.content.start();
		expect( next.streams.opened.at( -1 ).env.first ).toBe( 3, 'A closed player\'s word is not kept.' );
		next.content.stop();
	} );

	it( 'gives the player no HLS library when the panel names none, and leaves a replayed video unstuck (#802)', async () => {
		const streams = fakeStream();
		const made = setup( { stream: streams, request: () => answer( manifest( { items: [ video( 1, { seconds: 600 } ) ], music: [] } ) ) } );
		await made.content.start();
		expect( streams.opened[ 0 ].env.hls ).toBe( '' );
		streams.opened[ 0 ].ended = true;
		streams.opened[ 0 ].env.onEnd();
		await flush();
		expect( streams.opened ).toHaveLength( 1 );
		expect( streams.opened[ 0 ].calls ).toContain( 'restart' );
		await vi.advanceTimersByTimeAsync( STALL_AFTER + 1000 );
		expect( made.content.state().stuck ).toEqual( {} );
		made.content.stop();
	} );

	it( 'plays a playlist in a sync group for the group\'s slot, as before (#732)', async () => {
		const streams = fakeStream();
		const member = setup( { stream: streams, caches: false, request: () => answer( manifest( { items: [ video( 1, { stream: { provider: 'youtube', ends: 'video', live: false, playlist: true, turn: 'one' } } ) ], music: [], sync: { group: 1, mode: 'sync', index: 0, count: 2, sound: true } } ) ) } );
		await member.content.start();
		await flush();
		expect( streams.opened[ 0 ].env ).toMatchObject( { loop: true, turn: '' } );
		member.content.stop();
	} );

	it( 'keeps its sound off when the item has none', async () => {
		const { content, streams } = run( [ video( 1, { sound: false } ) ] );
		await content.start();
		expect( content.state().voiced ).toBe( false );
		streams.opened[ 0 ].env.onStart();
		content.hold();
		content.release();
		expect( streams.opened[ 0 ].calls ).toEqual( [], 'Nothing to mute under a call either.' );
		content.stop();
	} );

	it( 'counts one that would not play, shows the next at once and reports it for an hour', async () => {
		const { content, media, streams } = run( [ video( 1 ), PAGE() ] );
		await content.start();
		await vi.advanceTimersByTimeAsync( 5000 );
		streams.opened[ 0 ].env.onFail( 'start' );
		await flush();
		expect( streams.opened[ 0 ].closed ).toBe( true );
		expect( media.querySelector( 'iframe.wc-panel-page' ) ).not.toBe( null );
		expect( content.report() ).toMatchObject( { stream_failures: 1, stream_failure_ago: 0 } );
		expect( content.state().step.name ).not.toBe( 'stalled' );
		await vi.advanceTimersByTimeAsync( 90 * 1000 );
		expect( content.report() ).toMatchObject( { stream_failures: 1, stream_failure_ago: 90 } );
		await vi.advanceTimersByTimeAsync( 60 * 60 * 1000 - 90 * 1000 );
		expect( content.report() ).toMatchObject( { stream_failures: 0 } );
		expect( content.report() ).not.toHaveProperty( 'stream_failure_ago' );
		content.stop();
	} );

	it( 'goes on without its sound under a call, and gets it back after', async () => {
		const { content, streams } = run( [ video( 1 ) ] );
		await content.start();
		const player = streams.opened[ 0 ];
		content.hold();
		content.release();
		expect( player.calls ).toEqual( [ 'mute:true' ], 'Not started: its sound waits for the start.' );
		player.started = true;
		content.hold();
		expect( player.calls ).toEqual( [ 'mute:true', 'mute:true' ] );
		content.release();
		expect( player.calls ).toEqual( [ 'mute:true', 'mute:true', 'mute:false' ] );
		// Its start under a call keeps the sound off.
		content.hold();
		player.env.onStart();
		expect( player.calls.slice( -1 ) ).toEqual( [ 'mute:true' ] );
		content.stop();
	} );

	it( 'pauses for a message', async () => {
		const { content, streams } = run( [ video( 1 ) ] );
		await content.start();
		content.quiet( true );
		expect( streams.opened[ 0 ].calls ).toEqual( [ 'pause' ] );
		streams.opened[ 0 ].env.onStart();
		expect( streams.opened[ 0 ].calls ).toEqual( [ 'pause' ], 'Its sound waits for the message.' );
		content.stop();
	} );

	it( 'keeps a lone online video playing on the next turn, or starts it again once ended', async () => {
		const { content, media, streams } = run( [ video( 1, { seconds: 60 } ) ] );
		await content.start();
		const player = streams.opened[ 0 ];
		await vi.advanceTimersByTimeAsync( 60 * 1000 );
		expect( streams.opened ).toHaveLength( 1 );
		expect( media.querySelector( '.wc-panel-stream' ) ).toBe( player.element );
		expect( player.calls ).toEqual( [ 'play' ] );
		player.ended = true;
		player.env.onEnd();
		await flush();
		expect( streams.opened ).toHaveLength( 1 );
		expect( player.calls ).toEqual( [ 'play', 'restart' ] );
		content.stop();
		expect( player.closed ).toBe( true );
	} );

	it( 'moves on when the device has no stream player, and when it goes offline', async () => {
		const none = run( [ video( 1 ), PAGE() ], { stream: undefined } );
		await none.content.start();
		await flush();
		expect( none.media.querySelector( 'iframe.wc-panel-page' ) ).not.toBe( null );
		none.content.stop();

		const { content, streams } = run( [ video( 1 ), PAGE() ] );
		await content.start();
		content.offline( true );
		await flush();
		expect( streams.opened[ 0 ].closed ).toBe( true );
		content.stop();
	} );
} );

describe( 'a player just made (#802)', () => {
	it( 'reports no cache until a sync has read it', () => {
		const { content } = setup();
		expect( content.report() ).not.toHaveProperty( 'cache_bytes' );
	} );

	it( 'starts with no video sound holding the music', () => {
		const { content } = setup( { caches: false } );
		expect( content.state().voiced ).toBe( false );
	} );

	it( 'shuffles with the browser\'s own chance when it is given none', async () => {
		const list = [ entry( 1, 'image' ), entry( 2, 'image' ), entry( 3, 'image' ) ];
		const { content } = setup( { caches: false, request: () => answer( manifest( { order: 'random', items: list, music: [] } ), 200, '"e1"' ) } );
		await content.start();
		await flush();
		expect( [ 1, 2, 3 ] ).toContain( content.state().shown.id );
		content.stop();
	} );

	it( 'plays at a volume of 1 when the page asks for it', () => {
		expect( contentVolume( 1 ) ).toBe( 1 );
		expect( contentVolume( 1.01 ) ).toBe( CONTENT_VOLUME );
	} );

	it( 'mutes a group\'s items without a list of its own', () => {
		expect( syncSound( { sync: { sound: false } } ).items ).toEqual( [] );
	} );
} );

describe( 'what the cache keeps (#802)', () => {
	/**
	 * A download whose body a Response can read.
	 */
	function readable( url, extra ) {
		const response = served( url, extra );
		response.blob = async () => new NodeBlob( [ 'x'.repeat( SIZES.get( url ) || 100 ) ] );
		response.readable = true;
		return response;
	}

	/**
	 * A player that measures with `measured`, on music `track`.
	 */
	async function measuring( measured, extra ) {
		const caches = fakeCaches();
		const env = Object.assign( win( caches ), { OfflineAudioContext: function () {} } );
		const track = entry( 4, 'music' );
		const device = { request: vi.fn( () => answer( manifest( { items: [], music: [ track ] } ), 200, '"e1"' ) ), token: () => 't' };
		const loud = Object.assign( {}, normal, { measure: async () => measured } );
		const content = createContent( { window: env, config: { timezone: 'America/Sao_Paulo' }, device, loudness: loud, fetch: vi.fn( async ( url ) => readable( url, extra ) ) } );
		content.attach( { media: document.createElement( 'div' ), playlist: document.createElement( 'div' ) } );
		await content.start();
		await content.sync();
		content.stop();
		return caches.store.get( keyOf( track ) );
	}

	it( 'drops from the cache a file the limit leaves out', async () => {
		const big = entry( 8, 'image', { bytes: 2000 } );
		const { content, caches } = setup( { request: () => answer( manifest( { items: [ big ], music: [] } ), 200, '"e1"' ) } );
		caches.store.set( keyOf( big ), { headers: new Headers( { 'Content-Type': 'image/jpeg', 'Content-Length': '2000' } ) } );
		await content.start();
		await content.sync();
		expect( caches.store.has( keyOf( big ) ) ).toBe( false );
		content.stop();
	} );

	it( 'stores nothing from a download the server refused', async () => {
		const { content, caches } = setup( { fetch: async ( url ) => served( url, { ok: false, status: 404 } ) } );
		await content.start();
		await content.sync();
		expect( caches.store.size ).toBe( 0 );
		content.stop();
	} );

	it( 'keeps the makeup gain a measurement found', async () => {
		const stored = await measuring( { gain: 0.5, makeup: 0.8 } );
		expect( stored.headers.get( GAIN_HEADER ) ).toBe( '0.5' );
		expect( stored.headers.get( MAKEUP_HEADER ) ).toBe( '0.8' );
	} );

	it( 'drops a makeup gain the measurement did not find, even one the server sent', async () => {
		const stored = await measuring( { gain: 0.5, makeup: null }, { headers: { [ MAKEUP_HEADER ]: '0.9' } } );
		expect( stored.headers.get( GAIN_HEADER ) ).toBe( '0.5' );
		expect( stored.headers.get( MAKEUP_HEADER ) ).toBe( null );
	} );

	it( 'stores a file it could not measure, with no gain', async () => {
		const stored = await measuring( null );
		expect( stored ).toBeTruthy();
		expect( stored.headers.get( GAIN_HEADER ) ).toBe( null );
	} );
} );

describe( 'each kind on the stage (#802)', () => {
	const card = { url: '', bytes: 0, seconds: 15, title: 'Card' };
	const KINDS = {
		image: () => entry( 11, 'image' ),
		pdf: () => entry( 11, 'pdf', { page: { index: 1, of: 1 } } ),
		video: () => entry( 11, 'video' ),
		figures: () => entry( 11, 'figures', card ),
		text: () => entry( 11, 'text', Object.assign( { text: 'Closed on Friday' }, card ) ),
		agenda: () => entry( 11, 'agenda', Object.assign( { agenda: { subtitle: '', count: 5, days: { '2026-12-07': 'Today' }, events: [ { id: 1, title: 'Event', day: '2026-12-07', all_day: false, spans: { '2026-12-07': [ '14:00', '16:00' ] }, last: '2026-12-07', time: '14:00', until: 'until 16:00', strip: 'Today', strip_now: 'Now', several: false, space: '', audiences: [], more: '' } ] } }, card ) ),
		countdown: () => entry( 11, 'countdown', Object.assign( { countdown: { target: Math.floor( NOW.getTime() / 1000 ) + 7200, show: 'd', text: '' } }, card ) ),
		'countdown with an image': () => entry( 11, 'countdown', { url: 'https://site.test/wp-content/uploads/bg.jpg', bytes: 10, seconds: 15, title: 'Card', countdown: { target: Math.floor( NOW.getTime() / 1000 ) + 7200, show: 'd', text: '' } } ),
		'post with an image': () => entry( 11, 'post', { title: 'Card', text: 'Body' } ),
	};

	beforeEach( () => {
		document.body.innerHTML = POST_TEMPLATE + FIGURES_TEMPLATE + COUNTDOWN_TEMPLATE + TEXT_TEMPLATE + AGENDA_TEMPLATE;
	} );

	afterEach( () => {
		document.body.innerHTML = '';
	} );

	for ( const [ name, make ] of Object.entries( KINDS ) ) {
		it( `plays a ${ name } silent, holding no music`, async () => {
			const shown = make();
			const { content, media } = setup( { caches: false, request: () => answer( manifest( { items: [ shown, entry( 12, 'image' ) ], music: [] } ), 200, '"e1"' ) } );
			content.figures( { served: 4, wait: null } );
			await content.start();
			await flush();
			expect( content.state().shown.id ).toBe( 11 );
			expect( content.state().voiced ).toBe( false );
			if ( ! name.startsWith( 'post' ) ) {
				expect( media.querySelector( '.wc-content-dots' ), 'Its dots are the stage\'s.' ).not.toBe( null );
			}
			content.stop();
		} );
	}

	it( 'draws a countdown with an image as its card, around the image', async () => {
		const { content, media } = setup( { caches: false, request: () => answer( manifest( { items: [ KINDS[ 'countdown with an image' ]() ], music: [] } ), 200, '"e1"' ) } );
		await content.start();
		await flush();
		expect( media.querySelector( '.wc-countdown' ) ).not.toBe( null );
		content.stop();
	} );
} );

describe( 'where the sequence stands (#802)', () => {
	const counting = require( '../../assets/js/panel-plays.js' );

	it( 'names the step it stopped on: no stage, no manifest, then idle with nothing to play', async () => {
		const env = win( null );
		const device = { request: vi.fn( () => answer( manifest( { items: [], music: [] } ), 200, '"e1"' ) ), token: () => 't' };
		const content = createContent( { window: env, config: { timezone: 'America/Sao_Paulo' }, device, fetch: vi.fn() } );
		content.advance();
		expect( content.state().step.name ).toBe( 'stopped' );
		device.request.mockImplementation( () => new Promise( () => {} ) );
		const started = content.start();
		content.advance();
		expect( content.state().step.name ).toBe( 'no-stage' );
		content.attach( { media: document.createElement( 'div' ), playlist: document.createElement( 'div' ) } );
		content.advance();
		expect( content.state().step.name ).toBe( 'no-manifest' );
		content.stop();
		expect( started ).toBeTruthy();

		const empty = setup( { caches: false, request: () => answer( manifest( { items: [], music: [] } ), 200, '"e1"' ) } );
		await empty.content.start();
		await flush();
		expect( empty.content.state().step.name ).toBe( 'idle' );
		empty.content.stop();
	} );

	it( 'counts a kind the manifest names no count for as plays, with an empty title when it has none', async () => {
		const plays = counting.create( { storage: null, now: () => Date.now(), day: counting.dayIn( 'America/Sao_Paulo' ) } );
		const start = vi.spyOn( plays, 'start' );
		const { content } = setup( { caches: false, plays, request: () => answer( manifest( { items: [ entry( 1, 'image', { title: '' } ), entry( 2, 'image' ) ], music: [] } ), 200, '"e1"' ) } );
		await content.start();
		await flush();
		expect( start ).toHaveBeenCalledWith( { kind: 'image', ref: '1', title: '', counts: 'plays' }, 'screen', undefined );
		await vi.advanceTimersByTimeAsync( 10000 );
		expect( start ).toHaveBeenCalledWith( { kind: 'image', ref: '2', title: 'Item 2', counts: 'plays' }, 'screen', undefined );
		content.stop();
	} );

	it( 'never revokes an address that is not an object URL', async () => {
		const { content, env } = setup( { caches: false, request: () => answer( manifest( { items: [ entry( 1, 'image' ), entry( 2, 'image' ) ], music: [] } ), 200, '"e1"' ) } );
		await content.start();
		await flush();
		await vi.advanceTimersByTimeAsync( 10000 );
		await flush();
		expect( content.state().shown.id ).toBe( 2 );
		env.URL.revokeObjectURL.mock.calls.forEach( ( [ url ] ) => expect( url.startsWith( 'blob:' ) ).toBe( true ) );
		content.stop();
	} );

	it( 'says the media\'s state once while it stays the same', async () => {
		const said = [];
		const listen = ( event ) => said.push( event.detail );
		document.addEventListener( 'waitcast:media', listen );
		const { content } = setup();
		await content.start();
		await content.sync();
		const count = said.length;
		await content.sync();
		await content.poll();
		await flush();
		document.removeEventListener( 'waitcast:media', listen );
		expect( count ).toBeGreaterThan( 0 );
		expect( said.length ).toBe( count );
		content.stop();
	} );

	it( 'plays on a browser that cannot make events', async () => {
		const { content, env } = setup( { caches: false } );
		env.CustomEvent = undefined;
		await content.start();
		await flush();
		expect( content.state().shown ).not.toBe( null );
		content.stop();
	} );

	it( 'draws a panels-only countdown without its image when nothing is cached', async () => {
		document.body.innerHTML = COUNTDOWN_TEMPLATE;
		const bg = entry( 9, 'countdown', { url: 'https://site.test/wp-content/uploads/bg.jpg', bytes: 10, seconds: 15, title: 'Enrolment', auth: true, countdown: { target: Math.floor( NOW.getTime() / 1000 ) + 7200, show: 'd', text: '' } } );
		const { content, media, fetch } = setup( { caches: false, request: () => answer( manifest( { items: [ bg ], music: [] } ), 200, '"e1"' ) } );
		await content.start();
		await flush();
		expect( media.querySelector( '.wc-countdown' ) ).not.toBe( null );
		expect( fetch ).not.toHaveBeenCalledWith( bg.url, expect.anything() );
		content.stop();
		document.body.innerHTML = '';
	} );

} );

describe( 'the turns of more-often items and of a group (#802)', () => {
	const page = ( id, frequency ) => entry( id, 'page', { url: 'https://news.test/' + id, bytes: 0, seconds: 15, frequency } );
	const dots = ( media ) => Array.from( media.querySelectorAll( '.wc-content-dots li' ) ).map( ( li ) => li.className );

	async function run( items, count, extra ) {
		const { content, media } = setup( { caches: false, request: () => answer( manifest( Object.assign( { items, music: [] }, extra || {} ) ), 200, '"e1"' ) } );
		await content.start();
		await flush();
		const seen = [];
		for ( let i = 0; i < count; i++ ) {
			const shown = content.state().shown;
			seen.push( [ shown.id + ( shown.post ? ':' + shown.post : '' ), dots( media ) ] );
			await vi.advanceTimersByTimeAsync( 15 * 1000 );
		}
		content.stop();
		return seen;
	}

	afterEach( () => {
		document.body.innerHTML = '';
	} );

	it( 'gives a more-often item its own dot after the others', async () => {
		const seen = await run( [ page( 1 ), page( 2 ), page( 9, { mode: 'more', every: 2 } ) ], 3 );
		expect( seen ).toEqual( [
			[ '1', [ 'is-current', '', '' ] ],
			[ '2', [ '', 'is-current', '' ] ],
			[ '9', [ '', '', 'is-current' ] ],
		] );
	} );

	it( 'takes a more-often posts item\'s posts in turn', async () => {
		document.body.innerHTML = POST_TEMPLATE;
		const more = { mode: 'more', every: 1 };
		const items = [ page( 1 ), postEntry( 9, 90, null, { frequency: more } ), postEntry( 9, 91, null, { frequency: more } ) ];
		const seen = ( await run( items, 9 ) ).map( ( one ) => one[ 0 ] ).filter( ( id ) => '1' !== id );
		expect( seen ).toEqual( [ '9:90', '9:91', '9:90' ] );
	} );

	it( 'gives the turn to the more-often item longest past its count, never the one on screen', async () => {
		const items = [ page( 1 ), page( 2 ), page( 3 ), page( 8, { mode: 'more', every: 1 } ), page( 9, { mode: 'more', every: 3 } ) ];
		const seen = ( await run( items, 10 ) ).map( ( one ) => one[ 0 ] );
		seen.forEach( ( id, at ) => at > 0 && expect( id ).not.toBe( seen[ at - 1 ] ) );
		expect( seen.filter( ( id ) => '8' === id ).length ).toBeGreaterThan( seen.filter( ( id ) => '9' === id ).length );
		expect( seen ).toContain( '9' );
	} );
} );

describe( 'the same thing on screen again (#802)', () => {
	const SELECTOR = { image: 'img.wc-panel-image', video: 'video.wc-panel-video', page: 'iframe.wc-panel-page' };

	/**
	 * The element on screen for two items in a row: the second the first's
	 * file with `change` on top.
	 */
	async function twice( kind, change ) {
		const play = vi.spyOn( window.HTMLMediaElement.prototype, 'play' ).mockImplementation( () => Promise.resolve() );
		onTestFinished( () => play.mockRestore() );
		// The last call's manifest is remembered: each pair starts from its own.
		window.localStorage.clear();
		const first = 'page' === kind ? entry( 1, 'page', { url: 'https://news.test/', bytes: 0, seconds: 10 } ) : entry( 1, kind, { seconds: 10 } );
		const second = Object.assign( {}, first, { id: 2 }, change );
		const { content, media } = setup( { request: () => answer( manifest( { items: [ first, second ], music: [] } ), 200, '"e1"' ) } );
		await content.start();
		await content.sync();
		await flush();
		const before = media.querySelector( SELECTOR[ kind ] );
		await vi.advanceTimersByTimeAsync( 10000 + ( 'video' === kind ? VIDEO_SLACK : 0 ) );
		await flush();
		expect( content.state().shown.id ).toBe( 2 );
		// A new video takes the stage at its first frame, or at VIDEO_WAIT.
		await vi.advanceTimersByTimeAsync( 'video' === kind ? VIDEO_WAIT : 0 );
		const after = media.querySelector( SELECTOR[ kind ] );
		content.stop();
		expect( before ).not.toBe( null );
		return before === after;
	}

	it( 'keeps an image, a video and a page that come again unchanged', async () => {
		expect( await twice( 'image', {} ) ).toBe( true );
		expect( await twice( 'video', {} ) ).toBe( true );
		expect( await twice( 'page', {} ) ).toBe( true );
	} );

	it( 'draws an image again for another fit or caption', async () => {
		expect( await twice( 'image', { fit: 'cover' } ) ).toBe( false );
		expect( await twice( 'image', { caption: { title: 'Hello', text: '', place: 'bottom', ground: 'band', show: 'always' } } ) ).toBe( false );
	} );

	it( 'draws a video again for its sound, fit, caption or subtitles', async () => {
		expect( await twice( 'video', { sound: true } ) ).toBe( false );
		expect( await twice( 'video', { fit: 'cover' } ) ).toBe( false );
		expect( await twice( 'video', { caption: { title: 'Hello', text: '', place: 'bottom', ground: 'band', show: 'always' } } ) ).toBe( false );
		expect( await twice( 'video', { subtitles: { cues: [], color: 'white', size: 'normal', when: 'always' } } ) ).toBe( false );
	} );

	it( 'frames a page again for another reload, embed or origin', async () => {
		expect( await twice( 'page', { reload: 60 } ) ).toBe( false );
		expect( await twice( 'page', { embed: true } ) ).toBe( false );
		expect( await twice( 'page', { same: true } ) ).toBe( false );
	} );
} );

describe( 'the room a whole video leaves (#802)', () => {
	let size = { width: 0, height: 0 };
	let ready = null;

	beforeEach( () => {
		// Other tests take the media prototype's own readyState away: no
		// metadata yet, whatever ran before.
		ready = Object.getOwnPropertyDescriptor( window.HTMLMediaElement.prototype, 'readyState' );
		Object.defineProperty( window.HTMLMediaElement.prototype, 'readyState', { configurable: true, get: () => 0 } );
		Object.defineProperty( window.HTMLVideoElement.prototype, 'videoWidth', { configurable: true, get: () => size.width } );
		Object.defineProperty( window.HTMLVideoElement.prototype, 'videoHeight', { configurable: true, get: () => size.height } );
		vi.spyOn( window.HTMLMediaElement.prototype, 'play' ).mockImplementation( () => Promise.resolve() );
		vi.spyOn( window.HTMLMediaElement.prototype, 'pause' ).mockImplementation( () => {} );
	} );

	afterEach( () => {
		if ( ready ) {
			Object.defineProperty( window.HTMLMediaElement.prototype, 'readyState', ready );
		} else {
			delete window.HTMLMediaElement.prototype.readyState;
		}
		delete window.HTMLVideoElement.prototype.videoWidth;
		delete window.HTMLVideoElement.prototype.videoHeight;
		vi.restoreAllMocks();
	} );

	/**
	 * A blurred-background video of `width` x `height` on a 1600 x 900 stage.
	 */
	async function placed( width, height ) {
		size = { width, height };
		window.localStorage.clear();
		const made = setup( { request: () => answer( manifest( { items: [ entry( 2, 'video', { fit: 'blur', seconds: 60 } ) ], music: [] } ) ) } );
		Object.defineProperty( made.media, 'clientWidth', { configurable: true, value: 1600 } );
		Object.defineProperty( made.media, 'clientHeight', { configurable: true, value: 900 } );
		await made.content.start();
		await flush();
		return made;
	}

	it( 'leaves room above and below a video wider than the stage', async () => {
		// 2000 x 500 whole on 1600 x 900: 1600 x 400, 250 px above and below.
		const { content, media } = await placed( 2000, 500 );
		expect( media.style.getPropertyValue( '--wc-video-x' ) ).toBe( '0px' );
		expect( media.style.getPropertyValue( '--wc-video-y' ) ).toBe( '250px' );
		expect( media.querySelector( '.wc-panel-backdrop' ) ).not.toBe( null );
		content.stop();
	} );

	it( 'fills the room only past BLUR_MATCH, on either side', async () => {
		// 1600 x 864: 18 px above and below, 4% of the height: the stage's shape.
		let made = await placed( 1600, 864 );
		expect( made.media.querySelector( '.wc-panel-backdrop' ) ).toBe( null );
		made.content.stop();
		// 1600 x 846: 27 px, 6%: room to fill.
		made = await placed( 1600, 846 );
		expect( made.media.querySelector( '.wc-panel-backdrop' ) ).not.toBe( null );
		made.content.stop();
		// 1500 x 900: 50 px each side, 6% of the width.
		made = await placed( 1500, 900 );
		expect( made.media.querySelector( '.wc-panel-backdrop' ) ).not.toBe( null );
		made.content.stop();
	} );

	it( 'drops the copy when the video turns out to have the stage\'s shape, and keeps it otherwise', async () => {
		let made = await placed( 0, 0 );
		const video = made.media.querySelector( 'video.wc-panel-video' );
		expect( made.media.querySelector( '.wc-panel-backdrop' ) ).not.toBe( null );
		size = { width: 1920, height: 1080 };
		video.dispatchEvent( new Event( 'loadedmetadata' ) );
		expect( made.media.querySelector( '.wc-panel-backdrop' ) ).toBe( null );
		made.content.stop();

		made = await placed( 0, 0 );
		size = { width: 1080, height: 1920 };
		made.media.querySelector( 'video.wc-panel-video' ).dispatchEvent( new Event( 'loadedmetadata' ) );
		expect( made.media.querySelector( '.wc-panel-backdrop' ) ).not.toBe( null );
		made.content.stop();
	} );
} );

describe( 'the text over a video and the board\'s numbers (#802)', () => {
	beforeEach( () => {
		vi.spyOn( window.HTMLMediaElement.prototype, 'play' ).mockImplementation( () => Promise.resolve() );
		vi.spyOn( window.HTMLMediaElement.prototype, 'pause' ).mockImplementation( () => {} );
	} );

	afterEach( () => {
		vi.restoreAllMocks();
	} );

	it( 'shows subtitles meant for any sound under a video playing its sound, each until its end', async () => {
		const subtitles = { cues: [ [ 0, 5, 'Hello' ] ], color: 'white', size: 'normal', when: 'always' };
		const { content, media } = setup( { request: () => answer( manifest( { items: [ entry( 6, 'video', { sound: true, seconds: 60, subtitles } ) ], music: [] } ) ) } );
		await content.start();
		await flush();
		const video = media.querySelector( 'video.wc-panel-video' );
		const box = media.querySelector( '.wc-panel-subtitle' );
		expect( box ).not.toBe( null );
		expect( box.querySelector( '.wc-panel-subtitle-text' ).textContent ).toBe( 'Hello' );
		video.currentTime = 5;
		video.dispatchEvent( new Event( 'timeupdate' ) );
		expect( box.hidden ).toBe( true, 'A cue ends where the next time begins.' );
		content.stop();
	} );

	it( 'keeps one subtitle box when a subtitled video follows another', async () => {
		const subtitles = { cues: [ [ 0, 50, 'Hello' ] ], color: 'white', size: 'normal', when: 'always' };
		const items = [ entry( 2, 'video', { seconds: 10, subtitles } ), entry( 3, 'video', { seconds: 10, subtitles } ) ];
		const { content, media } = setup( { request: () => answer( manifest( { items, music: [] } ) ) } );
		await content.start();
		await flush();
		await vi.advanceTimersByTimeAsync( 10000 + VIDEO_SLACK + VIDEO_WAIT );
		await flush();
		expect( content.state().shown.id ).toBe( 3 );
		expect( media.querySelectorAll( '.wc-panel-subtitle' ) ).toHaveLength( 1 );
		content.stop();
	} );

	it( 'places a caption in the middle when asked', async () => {
		const caption = { title: 'Hello', text: '', place: 'middle', ground: 'band', show: 'always' };
		const { content, media } = setup( { request: () => answer( manifest( { items: [ entry( 1, 'image', { caption } ) ], music: [] } ) ) } );
		await content.start();
		await flush();
		expect( media.querySelector( '.wc-panel-caption' ).className ).toBe( 'wc-panel-caption is-middle' );
		content.stop();
	} );

	it( 'lets go of a wide video\'s room when an image takes the stage, and hides the dots from readers', async () => {
		Object.defineProperty( window.HTMLVideoElement.prototype, 'videoWidth', { configurable: true, get: () => 2000 } );
		Object.defineProperty( window.HTMLVideoElement.prototype, 'videoHeight', { configurable: true, get: () => 500 } );
		onTestFinished( () => {
			delete window.HTMLVideoElement.prototype.videoWidth;
			delete window.HTMLVideoElement.prototype.videoHeight;
		} );
		const items = [ entry( 2, 'video', { fit: 'blur', seconds: 10 } ), entry( 1, 'image' ) ];
		const { content, media } = setup( { request: () => answer( manifest( { items, music: [] } ) ) } );
		Object.defineProperty( media, 'clientWidth', { configurable: true, value: 1600 } );
		Object.defineProperty( media, 'clientHeight', { configurable: true, value: 900 } );
		await content.start();
		await flush();
		expect( media.style.getPropertyValue( '--wc-video-y' ) ).toBe( '250px' );
		await vi.advanceTimersByTimeAsync( 10000 + VIDEO_SLACK );
		await flush();
		expect( content.state().shown.id ).toBe( 1 );
		expect( media.style.getPropertyValue( '--wc-video-y' ) ).toBe( '' );
		expect( media.querySelector( '.wc-content-dots' ).getAttribute( 'aria-hidden' ) ).toBe( 'true' );
		content.stop();
	} );

	it( 'takes only numbers the board sends, with no wait when it names none, and leaves another card alone', async () => {
		const { content, media } = setup( { caches: false } );
		content.figures( 5 );
		expect( content.state().figures ).toBe( null );
		content.figures( { served: 3 } );
		expect( content.state().figures ).toEqual( { served: 3, wait: null } );
		await content.start();
		await flush();
		const before = media.innerHTML;
		content.figures( { served: 4, wait: 2 } );
		expect( media.innerHTML ).toBe( before );
		content.stop();
	} );
} );

describe( 'starting a video\'s play (#802)', () => {
	const card = { title: 'Welcome', text: '', place: 'bottom', ground: 'band', show: 'card' };
	let answers;
	let played;

	beforeEach( () => {
		answers = [];
		played = [];
		vi.spyOn( window.HTMLMediaElement.prototype, 'play' ).mockImplementation( function () {
			played.push( this );
			return answers.length ? answers.shift()() : Promise.resolve();
		} );
		vi.spyOn( window.HTMLMediaElement.prototype, 'pause' ).mockImplementation( () => {} );
	} );

	afterEach( () => {
		vi.restoreAllMocks();
	} );

	/** One item, or a video then an image, on a fresh panel. */
	async function showing( video ) {
		window.localStorage.clear();
		const items = [ entry( 2, 'video', Object.assign( { seconds: 10 }, video ) ), entry( 1, 'image' ) ];
		const made = setup( { request: () => answer( manifest( { items, music: [] } ) ) } );
		await made.content.start();
		await flush();
		return made;
	}

	it( 'plays a voiced video muted where the browser refuses its sound, quietly when that is refused too', async () => {
		answers.push( () => Promise.reject( new Error( 'fake-no-sound' ) ), () => Promise.reject( new Error( 'fake-no-play' ) ) );
		const { content, media } = await showing( { sound: true } );
		const video = media.querySelector( 'video.wc-panel-video' );
		expect( played.filter( ( one ) => one === video ) ).toHaveLength( 2 );
		expect( video.muted ).toBe( true );
		expect( video.hasAttribute( 'muted' ) ).toBe( true );
		expect( content.state().voiced ).toBe( false );
		content.stop();
	} );

	it( 'takes a browser whose play answers nothing, or no promise', async () => {
		answers.push( () => Promise.reject( new Error( 'fake-no-sound' ) ), () => undefined );
		let made = await showing( { sound: true } );
		expect( made.media.querySelector( 'video.wc-panel-video' ).muted ).toBe( true );
		made.content.stop();
		answers.push( () => ( {} ) );
		made = await showing( { sound: true } );
		const video = made.media.querySelector( 'video.wc-panel-video' );
		expect( played.filter( ( one ) => one === video ) ).toHaveLength( 1 );
		expect( video.muted ).toBe( false );
		made.content.stop();
	} );

	it( 'leaves a video alone when its sound is refused after it left the stage', async () => {
		let refuse;
		answers.push( () => new Promise( ( _, reject ) => {
			refuse = reject;
		} ) );
		const { content, media } = await showing( { sound: true } );
		const video = media.querySelector( 'video.wc-panel-video' );
		video.dispatchEvent( new Event( 'ended' ) );
		await flush();
		expect( content.state().shown.id ).toBe( 1 );
		refuse( new Error( 'fake-no-sound' ) );
		await flush();
		expect( video.muted ).toBe( false );
		expect( played.filter( ( one ) => one === video ) ).toHaveLength( 1 );
		content.stop();
	} );

	it( 'starts a voiced video with its sound when its opening card goes, unless a call holds it', async () => {
		let made = await showing( { sound: true, caption: card } );
		let video = made.media.querySelector( 'video.wc-panel-video' );
		expect( played ).not.toContain( video );
		await vi.advanceTimersByTimeAsync( 5000 );
		expect( played.filter( ( one ) => one === video ) ).toHaveLength( 1 );
		expect( video.muted ).toBe( false );
		made.content.stop();

		made = await showing( { sound: true, caption: card } );
		video = made.media.querySelector( 'video.wc-panel-video' );
		made.content.hold();
		await vi.advanceTimersByTimeAsync( 5000 );
		expect( made.media.querySelector( '.wc-panel-caption.is-opening' ) ).toBe( null );
		expect( played ).not.toContain( video );
		made.content.stop();
	} );

	it( 'leaves the card\'s video still once the item left or a message took the screen', async () => {
		let made = await showing( { caption: card } );
		let video = made.media.querySelector( 'video.wc-panel-video' );
		video.dispatchEvent( new Event( 'ended' ) );
		await flush();
		await vi.advanceTimersByTimeAsync( 5000 );
		expect( played ).not.toContain( video );
		made.content.stop();

		made = await showing( { caption: card } );
		video = made.media.querySelector( 'video.wc-panel-video' );
		made.content.quiet( true );
		await vi.advanceTimersByTimeAsync( 5000 );
		expect( played ).not.toContain( video );
		made.content.stop();
	} );

	it( 'catches a muted video\'s play after the card, and takes one that answers nothing', async () => {
		const caught = vi.fn();
		let made = await showing( { caption: card } );
		answers.push( () => ( { catch: caught } ) );
		await vi.advanceTimersByTimeAsync( 5000 );
		expect( played ).toContain( made.media.querySelector( 'video.wc-panel-video' ) );
		expect( caught ).toHaveBeenCalledTimes( 1 );
		made.content.stop();
		for ( const nothing of [ () => undefined, () => ( {} ) ] ) {
			made = await showing( { caption: card } );
			answers.push( nothing );
			await vi.advanceTimersByTimeAsync( 5000 );
			expect( made.content.state().shown.id ).toBe( 2 );
			made.content.stop();
		}
	} );

	it( 'catches the muted retry of a voiced video, and gives the sound back to the music', async () => {
		const caught = vi.fn();
		answers.push( () => Promise.reject( new Error( 'fake-no-sound' ) ), () => ( { catch: caught } ) );
		let made = await showing( { sound: true } );
		expect( caught ).toHaveBeenCalledTimes( 1 );
		made.content.stop();
		answers.push( () => Promise.reject( new Error( 'fake-no-sound' ) ), () => ( {} ) );
		made = await showing( { sound: true } );
		expect( made.content.state().voiced ).toBe( false, 'A retry with no promise still gives the sound back.' );
		made.content.stop();
	} );

	it( 'holds a voiced video\'s card and its time through a call, and gives them back after', async () => {
		const { content, media } = await showing( { sound: true, caption: card } );
		await vi.advanceTimersByTimeAsync( 6000 );
		content.hold();
		await vi.advanceTimersByTimeAsync( 4000 );
		content.release();
		// 15 s of card and video and the slack, 6 s of them gone before the call.
		const left = 5000 + 10000 + VIDEO_SLACK - 6000;
		await vi.advanceTimersByTimeAsync( left - 50 );
		expect( content.state().shown.id ).toBe( 2 );
		await vi.advanceTimersByTimeAsync( 100 );
		await flush();
		expect( media.querySelector( 'img' ) ).not.toBe( null );
		content.stop();
	} );
} );

describe( 'the sound test, a call and a message (#802)', () => {
	/** A Web Audio context that records the reference tone's wiring. */
	function toneContext( state, resume ) {
		const wired = [];
		const context = {
			state,
			currentTime: 0,
			destination: { name: 'destination' },
			createOscillator: () => ( { frequency: {}, connect: ( to ) => wired.push( [ 'oscillator', to.name ] ), start: () => {}, stop: () => {} } ),
			createGain: () => {
				const node = { name: 'gain', gain: { value: 0 }, connect: ( to ) => wired.push( [ 'gain', to.name ] ) };
				wired.node = node;
				return node;
			},
		};
		if ( resume ) {
			context.resume = vi.fn( () => Promise.resolve() );
		}
		return { context, wired };
	}

	async function toned( state, resume ) {
		const { context, wired } = toneContext( state, resume );
		const made = setup( { request: () => answer( manifest( { music: [] } ) ) } );
		made.env.AudioContext = function () {
			return context;
		};
		await made.content.start();
		await flush();
		return { made, context, wired };
	}

	it( 'plays the reference tone at the level asked, wired to the speakers, for its whole length', async () => {
		const { made, context, wired } = await toned( 'running', true );
		let done = false;
		made.content.sample( 0.5 ).then( () => {
			done = true;
		} );
		expect( context.resume ).not.toHaveBeenCalled();
		expect( wired.node.gain.value ).toBeCloseTo( REFERENCE_PEAK * contentVolume( 0.5 ), 6 );
		expect( wired.slice() ).toEqual( [ [ 'oscillator', 'gain' ], [ 'gain', 'destination' ] ] );
		await vi.advanceTimersByTimeAsync( REFERENCE_SECONDS * 1000 - 1 );
		expect( done ).toBe( false );
		await vi.advanceTimersByTimeAsync( 1 );
		expect( done ).toBe( true );
		made.content.stop();
	} );

	it( 'plays the tone on a suspended context that cannot be resumed', async () => {
		const { made, wired } = await toned( 'suspended', false );
		const played = made.content.sample( 0.5 );
		expect( wired.slice() ).toHaveLength( 2 );
		await vi.advanceTimersByTimeAsync( REFERENCE_SECONDS * 1000 );
		await played;
		made.content.stop();
	} );

	it( 'samples any track where there is no cache, and the first downloaded one where there is', async () => {
		const tracks = [ entry( 4, 'music' ), entry( 5, 'music' ) ];
		let made = setup( { caches: false, request: () => answer( manifest( { items: [], music: tracks } ), 200, '"e1"' ) } );
		await made.content.start();
		await flush();
		const music = FakeAudio.last;
		made.content.sample( 0.5 );
		await flush();
		expect( FakeAudio.last ).not.toBe( music );
		expect( FakeAudio.last.preload ).toBe( 'auto' );
		made.content.stop();

		window.localStorage.clear();
		made = setup( {
			request: () => answer( manifest( { items: [], music: tracks } ), 200, '"e1"' ),
			fetch: async ( url ) => ( /\/4\./.test( url ) ? new Response( '', { status: 404 } ) : served( url ) ),
		} );
		await made.content.start();
		await flush();
		const player = FakeAudio.last;
		made.content.sample( 0.5 );
		await flush();
		expect( FakeAudio.last ).not.toBe( player, 'Track 5 is sampled, not the tone for a track never downloaded.' );
		expect( FakeAudio.last.src ).toMatch( /^blob:wc-/ );
		made.content.stop();
	} );

	it( 'samples with the same player each time, lets its file go once, and takes a play with no promise', async () => {
		const { content, env } = setup();
		await content.start();
		await flush();
		let played = content.sample( 0.5 );
		await flush();
		const sampler = FakeAudio.last;
		const url = sampler.src;
		sampler.onerror();
		sampler.onerror();
		await played;
		expect( env.URL.revokeObjectURL.mock.calls.filter( ( call ) => call[ 0 ] === url ) ).toHaveLength( 1 );

		played = content.sample( 0.5 );
		await flush();
		expect( FakeAudio.last ).toBe( sampler );
		sampler.play = () => undefined;
		sampler.duration = 100;
		expect( () => sampler.onloadedmetadata() ).not.toThrow();
		sampler.play = () => ( {} );
		expect( () => sampler.onloadedmetadata() ).not.toThrow();
		await vi.advanceTimersByTimeAsync( SAMPLE_SECONDS * 1000 );
		await played;
		content.stop();
	} );

	it( 'falls back to the tone when the list carries no music', async () => {
		const made = setup( { caches: false, request: () => answer( { day: '2026-12-07', items: [] }, 200, '"e1"' ) } );
		await made.content.start();
		await flush();
		const before = FakeAudio.last;
		const played = made.content.sample( 0.5 );
		await flush();
		expect( FakeAudio.last ).toBe( before, 'No track to sample.' );
		await vi.advanceTimersByTimeAsync( REFERENCE_SECONDS * 1000 );
		await expect( played ).resolves.toBeUndefined();
		made.content.stop();
	} );
} );

describe( 'a call over a video, and a message over the panel (#802)', () => {
	let caught;
	let answer2;

	beforeEach( () => {
		caught = vi.fn();
		answer2 = null;
		vi.spyOn( window.HTMLMediaElement.prototype, 'play' ).mockImplementation( function () {
			return answer2 ? answer2() : Promise.resolve();
		} );
		vi.spyOn( window.HTMLMediaElement.prototype, 'pause' ).mockImplementation( () => {} );
	} );

	afterEach( () => {
		vi.restoreAllMocks();
	} );

	async function voicedVideo() {
		window.localStorage.clear();
		const items = [ entry( 2, 'video', { sound: true, seconds: 60 } ), entry( 1, 'image' ) ];
		const made = setup( { request: () => answer( manifest( { items, music: [] } ) ) } );
		await made.content.start();
		await flush();
		return made;
	}

	it( 'resumes a held voiced video, catching its play, and takes one that answers nothing', async () => {
		let made = await voicedVideo();
		made.content.hold();
		answer2 = () => ( { catch: caught } );
		made.content.release();
		expect( caught ).toHaveBeenCalledTimes( 1 );
		made.content.stop();
		made = await voicedVideo();
		made.content.hold();
		answer2 = () => undefined;
		expect( () => made.content.release() ).not.toThrow();
		made.content.hold();
		answer2 = () => ( {} );
		expect( () => made.content.release() ).not.toThrow();
		made.content.stop();
	} );

	it( 'does nothing on a release with no call', async () => {
		const made = await voicedVideo();
		const play = window.HTMLMediaElement.prototype.play;
		const before = play.mock.calls.length;
		made.content.release();
		expect( play.mock.calls.length ).toBe( before );
		made.content.stop();
	} );

	it( 'counts a second call from its own start', async () => {
		const { content } = setup();
		await content.start();
		await flush();
		content.hold();
		await vi.advanceTimersByTimeAsync( MUSIC_HOLD / 2 );
		content.hold();
		await vi.advanceTimersByTimeAsync( MUSIC_HOLD / 2 + 10 );
		expect( content.state().held ).toBe( true );
		await vi.advanceTimersByTimeAsync( MUSIC_HOLD / 2 );
		expect( content.state().held ).toBe( false );
		content.stop();
	} );

	it( 'holds the item, its watch and its page reload while a message shows', async () => {
		const items = [ entry( 1, 'page', { url: 'https://news.test/', bytes: 0, seconds: 10, reload: 5 } ), entry( 3, 'image' ) ];
		const { content, media } = setup( { caches: false, request: () => answer( manifest( { items, music: [] } ), 200, '"e1"' ) } );
		await content.start();
		await flush();
		const frame = media.querySelector( 'iframe' );
		const src = frame.getAttribute( 'src' );
		content.quiet( true );
		frame.setAttribute( 'src', 'about:blank' );
		await vi.advanceTimersByTimeAsync( STALL_AFTER + 30000 );
		expect( content.state().shown.id ).toBe( 1 );
		expect( frame.getAttribute( 'src' ) ).toBe( 'about:blank', 'No reload under a message.' );
		content.quiet( false );
		await flush();
		expect( src ).toContain( 'news.test' );
		content.stop();
	} );
} );

describe( 'the content area\'s size (#802)', () => {
	it( 'measures the window for a stage with no size, and takes a missing density as one', async () => {
		const image = entry( 9, 'image', { url: SOURCES[ 2 ].url, bytes: 500, sources: SOURCES } );
		let made = setup( { request: () => answer( manifest( { items: [ image ], music: [] } ), 200, '"e1"' ) } );
		made.env.devicePixelRatio = 1;
		made.env.innerWidth = 1280;
		made.env.innerHeight = 720;
		made.content.attach( { media: sized( document.createElement( 'div' ), 0, 0 ), playlist: null } );
		await made.content.start();
		await flush();
		expect( made.fetch.mock.calls.map( ( call ) => call[ 0 ] ) ).toEqual( [ SOURCES[ 1 ].url ] );
		made.content.stop();

		window.localStorage.clear();
		made = setup( { request: () => answer( manifest( { items: [ image ], music: [] } ), 200, '"e1"' ) } );
		made.env.devicePixelRatio = 0;
		made.content.attach( { media: sized( document.createElement( 'div' ), 1280, 720 ), playlist: null } );
		await made.content.start();
		await flush();
		expect( made.fetch.mock.calls.map( ( call ) => call[ 0 ] ) ).toEqual( [ SOURCES[ 1 ].url ] );
		made.content.stop();
	} );
} );

describe( 'the page\'s events, before the player and after (#802)', () => {
	let errors;
	const caught = ( event ) => errors.push( event.error || event.message );

	beforeEach( () => {
		errors = [];
		window.addEventListener( 'error', caught );
	} );

	afterEach( () => {
		window.removeEventListener( 'error', caught );
		delete window.WaitCast;
		delete window.waitcastPanel;
		delete window.Audio;
	} );

	/** The script loaded on a page whose device is `kind` from the start. */
	function load( kind, items ) {
		window.Audio = FakeAudio;
		window.fetch = vi.fn( async ( url ) => served( url ) );
		window.WaitCast = {
			lastHour,
			signal: Signals,
			ticker: Ticker,
			cards: Cards,
			music: Music,
			plan: Plan,
			device: {
				device: () => ( kind ? { kind } : null ),
				request: vi.fn( () => answer( manifest( { items: items || [ entry( 1, 'image' ) ], music: [ entry( 4, 'music' ) ] } ), 200, '"w"' ) ),
			},
		};
		runInThisContext( readFileSync( path, 'utf8' ), { filename: path } );
		return window.WaitCast;
	}
	const send = ( name, detail ) => document.dispatchEvent( new CustomEvent( name, { detail } ) );

	it( 'takes every event quietly while there is no player yet', () => {
		load( null );
		send( 'waitcast:stage', null );
		send( 'waitcast:offline', true );
		send( 'waitcast:offline', false );
		send( 'waitcast:call', {} );
		document.dispatchEvent( new CustomEvent( 'waitcast:sound-test' ) );
		send( 'waitcast:sound-test', { what: 'content', content: 50 } );
		send( 'waitcast:speaking', false );
		send( 'waitcast:figures', null );
		send( 'waitcast:volumes', { content: 0.5 } );
		send( 'waitcast:status', null );
		send( 'waitcast:message', null );
		send( 'waitcast:emergency', null );
		expect( errors ).toEqual( [] );
		expect( window.WaitCast.content ).toBe( undefined );
	} );

	it( 'starts at once for a page that is a panel already, without a configuration', async () => {
		const waitcast = load( 'panel' );
		await flush();
		expect( waitcast.device.request ).toHaveBeenCalled();
		expect( waitcast.content.state().running ).toBe( true );
		waitcast.content.state();
		expect( errors ).toEqual( [] );
	} );

	it( 'hands a player the volumes of every board, the one before it and the ones after', async () => {
		load( null );
		send( 'waitcast:volumes', { content: 0.5 } );
		send( 'waitcast:device', { kind: 'panel' } );
		await flush();
		await flush();
		expect( FakeAudio.last.volume ).toBe( 0.5 );
		send( 'waitcast:volumes', { content: 0.6 } );
		expect( FakeAudio.last.volume ).toBe( 0.6 );
	} );

	it( 'hands a late player the figures and the message the page already had', async () => {
		load( null );
		send( 'waitcast:figures', { served: 7, wait: 3 } );
		send( 'waitcast:emergency', { id: 'e1' } );
		send( 'waitcast:device', { kind: 'panel' } );
		await flush();
		const state = window.WaitCast.content.state();
		expect( state.figures ).toEqual( { served: 7, wait: 3 } );
		expect( state.quiet ).toBe( true );
		send( 'waitcast:figures', { served: 8, wait: null } );
		expect( window.WaitCast.content.state().figures ).toEqual( { served: 8, wait: null } );
		send( 'waitcast:figures', null );
		expect( window.WaitCast.content.state().figures ).toBe( null );
	} );

	it( 'plays the content\'s own sound test at the level asked, and holds for any other', async () => {
		load( 'panel' );
		await flush();
		const music = FakeAudio.last;
		send( 'waitcast:sound-test', { what: 'content', content: 30 } );
		await flush();
		const sampler = FakeAudio.last;
		expect( sampler ).not.toBe( music );
		expect( sampler.volume ).toBeCloseTo( contentVolume( 0.3 ), 6 );
		sampler.onerror();
		await flush();
		sampler.src = 'fake-sampled';
		document.dispatchEvent( new CustomEvent( 'waitcast:sound-test' ) );
		send( 'waitcast:sound-test', { what: 'voice', content: 30 } );
		await flush();
		expect( window.WaitCast.content.state().held ).toBe( true );
		expect( sampler.src ).toBe( 'fake-sampled', 'Another sound\'s test samples nothing.' );
		expect( errors ).toEqual( [] );
	} );
} );

describe( 'starting, stopping and the stage (#802)', () => {
	it( 'asks once for a second start, and once more after a stop before the answer', async () => {
		const { content, device } = setup();
		await Promise.all( [ content.start(), content.start() ] );
		await flush();
		const asked = device.request.mock.calls.length;
		content.stop();
		await vi.advanceTimersByTimeAsync( 24 * 3600 * 1000 );
		expect( device.request.mock.calls.length ).toBe( asked );

		const late = setup();
		const started = late.content.start();
		late.content.stop();
		await started;
		const once = late.device.request.mock.calls.length;
		await vi.advanceTimersByTimeAsync( 24 * 3600 * 1000 );
		expect( late.device.request.mock.calls.length ).toBe( once );
	} );

	it( 'lets go of a call and a voice on a stop', async () => {
		vi.spyOn( window.HTMLMediaElement.prototype, 'play' ).mockImplementation( () => Promise.resolve() );
		vi.spyOn( window.HTMLMediaElement.prototype, 'pause' ).mockImplementation( () => {} );
		onTestFinished( () => vi.restoreAllMocks() );
		const { content } = setup( { request: () => answer( manifest( { items: [ entry( 2, 'video', { sound: true, seconds: 60 } ) ], music: [] } ) ) } );
		await content.start();
		await flush();
		expect( content.state().voiced ).toBe( true );
		content.hold();
		content.stop();
		expect( content.state().held ).toBe( false );
		expect( content.state().voiced ).toBe( false );
	} );

	it( 'keeps what is on screen when the same stage comes again', async () => {
		const { content, media } = setup();
		await content.start();
		await flush();
		const before = content.state().shown;
		expect( before ).not.toBe( null );
		content.attach( { media, playlist: null } );
		expect( content.state().shown ).toBe( before );
		content.stop();
	} );

	it( 'keeps the item on screen across a lost and a found connection, and a live one comes back', async () => {
		let made = setup( { request: () => answer( manifest( { items: [ entry( 1, 'image', { seconds: 60 } ) ], music: [] } ) ) } );
		await made.content.start();
		await flush();
		const before = made.content.state().shown;
		made.content.offline( true );
		expect( made.content.state().shown ).toBe( before );
		made.content.offline( false );
		expect( made.content.state().shown ).toBe( before );
		made.content.stop();

		window.localStorage.clear();
		made = setup( { caches: false, request: () => answer( manifest( { items: [ entry( 3, 'page', { url: 'https://news.test/', bytes: 0, seconds: 60 } ) ], music: [] } ), 200, '"e1"' ) } );
		await made.content.start();
		await flush();
		made.content.offline( true );
		expect( made.content.state().shown ).toBe( null );
		made.content.offline( false );
		await flush();
		expect( made.media.querySelector( 'iframe' ) ).not.toBe( null );
		made.content.stop();
	} );
} );

describe( 'a video drawn, and drawn again (#802)', () => {
	let answers;
	let played;
	let errors;
	const caught = ( event ) => errors.push( event.error || event.message );

	beforeEach( () => {
		answers = [];
		played = [];
		errors = [];
		window.addEventListener( 'error', caught );
		vi.spyOn( window.HTMLMediaElement.prototype, 'play' ).mockImplementation( function () {
			played.push( this );
			return answers.length ? answers.shift()() : Promise.resolve();
		} );
		vi.spyOn( window.HTMLMediaElement.prototype, 'pause' ).mockImplementation( () => {} );
	} );

	afterEach( () => {
		window.removeEventListener( 'error', caught );
		vi.restoreAllMocks();
	} );

	async function lone( extra ) {
		window.localStorage.clear();
		const made = setup( { request: () => answer( manifest( { items: [ entry( 2, 'video', Object.assign( { seconds: 60 }, extra ) ) ], music: [] } ) ) } );
		await made.content.start();
		await flush();
		return made;
	}

	it( 'draws a muted video to play by itself, inline, from the start', async () => {
		const { content, media } = await lone( {} );
		const video = media.querySelector( 'video.wc-panel-video' );
		expect( video.autoplay ).toBe( true );
		expect( video.playsInline ).toBe( true );
		expect( video.getAttribute( 'muted' ) ).toBe( '' );
		expect( video.getAttribute( 'playsinline' ) ).toBe( '' );
		expect( video.preload ).toBe( 'auto' );
		content.stop();
	} );

	it( 'draws a voiced video to wait for its start, and with no muted attribute', async () => {
		const { content, media } = await lone( { sound: true } );
		const video = media.querySelector( 'video.wc-panel-video' );
		expect( video.autoplay ).toBe( false );
		expect( video.hasAttribute( 'muted' ) ).toBe( false );
		content.stop();
	} );

	it( 'holds the first frame only for a card with words', async () => {
		for ( const caption of [ { title: '', text: '', place: 'bottom', ground: 'band', show: 'card' }, { title: 'Hello', text: '', place: 'bottom', ground: 'band', show: 'always' } ] ) {
			const { content, media } = await lone( { caption } );
			expect( media.querySelector( 'video.wc-panel-video' ).autoplay ).toBe( true, caption.show );
			content.stop();
		}
	} );

	it( 'plays a lone muted video again, catching its play, and takes one that answers nothing', async () => {
		const spy = vi.fn();
		for ( const again of [ () => ( { catch: spy } ), () => undefined, () => ( {} ) ] ) {
			const { content, media } = await lone( {} );
			const video = media.querySelector( 'video.wc-panel-video' );
			answers.push( again );
			video.dispatchEvent( new Event( 'ended' ) );
			await flush();
			expect( media.querySelector( 'video.wc-panel-video' ) ).toBe( video );
			content.stop();
		}
		expect( spy ).toHaveBeenCalledTimes( 1 );
		expect( errors ).toEqual( [] );
	} );

	it( 'leaves a lone voiced video, or one under its card, to its own start when it comes again', async () => {
		let made = await lone( { sound: true } );
		let video = made.media.querySelector( 'video.wc-panel-video' );
		video.dispatchEvent( new Event( 'ended' ) );
		await flush();
		expect( played.filter( ( one ) => one === video ) ).toHaveLength( 2, 'Once each turn, with its sound.' );
		made.content.stop();

		made = await lone( { caption: { title: 'Hello', text: '', place: 'bottom', ground: 'band', show: 'card' } } );
		video = made.media.querySelector( 'video.wc-panel-video' );
		await vi.advanceTimersByTimeAsync( 5000 );
		const before = played.length;
		video.dispatchEvent( new Event( 'ended' ) );
		await flush();
		expect( played.length ).toBe( before, 'The card holds it again.' );
		made.content.stop();
	} );

	it( 'is not stuck when a lone video comes again', async () => {
		const { content, media } = await lone( { seconds: 600 } );
		media.querySelector( 'video.wc-panel-video' ).dispatchEvent( new Event( 'ended' ) );
		await flush();
		await vi.advanceTimersByTimeAsync( STALL_AFTER + 1000 );
		expect( content.state().stuck ).toEqual( {} );
		content.stop();
	} );

	it( 'lets go of a file that arrives after its item left', async () => {
		window.localStorage.clear();
		const items = [ entry( 2, 'video' ), entry( 1, 'image' ) ];
		const { content, media, env } = setup( { request: () => answer( manifest( { items, music: [] } ) ) } );
		await content.start();
		await flush();
		content.advance();
		content.advance();
		await flush();
		const shownId = content.state().shown.id;
		const made = env.URL.createObjectURL.mock.calls.length;
		expect( made ).toBeGreaterThan( 0 );
		expect( env.URL.revokeObjectURL.mock.calls.length ).toBeGreaterThan( 0 );
		expect( media.querySelectorAll( 'video, img' ) ).toHaveLength( 1 );
		expect( shownId ).toBeDefined();
		content.stop();
	} );
} );

describe( 'the volumes a board brings (#1015)', () => {
	function fakeStream() {
		const opened = [];
		return {
			opened,
			open( item, env ) {
				const made = { element: document.createElement( 'iframe' ), env, levels: [], mute: () => {}, pause: () => {}, play: () => {}, restart: () => {}, close: () => {}, level: ( value ) => made.levels.push( value ) };
				made.element.className = 'wc-panel-stream';
				opened.push( made );
				return made;
			},
		};
	}

	it( 'opens a stream at the page\'s streams volume, full scale where it names none, and changes it live', async () => {
		const stream = entry( 1, 'stream', { url: 'https://www.youtube-nocookie.com/embed/v1', bytes: 0, seconds: 300, sound: true, stream: { provider: 'youtube', ends: 'video', live: false } } );
		const streams = fakeStream();
		const { content } = setup( { stream: streams, streamVolume: 0.45, request: () => answer( manifest( { items: [ stream ], music: [] } ) ) } );
		await content.start();
		const player = streams.opened[ 0 ];
		expect( player.env.volume ).toBe( 0.45 );
		content.volumes( { content: 0.7, stream: 0.3 } );
		expect( player.levels ).toEqual( [ 0.3 ] );
		content.volumes( { stream: 0.3 } );
		content.volumes( { stream: 0 } );
		content.volumes( { stream: 2 } );
		content.volumes( { stream: 'loud' } );
		content.volumes( null );
		expect( player.levels ).toEqual( [ 0.3 ], 'The same volume, or one that is not, sends nothing.' );
		content.stop();

		const bare = fakeStream();
		const plain = setup( { stream: bare, request: () => answer( manifest( { items: [ stream ], music: [] } ) ) } );
		await plain.content.start();
		expect( bare.opened[ 0 ].env.volume ).toBe( 1 );
		plain.content.stop();
	} );

	it( 'sets a playing video and the music to a new content volume, and keeps one that is not', async () => {
		const { content, media } = setup( {
			caches: false,
			volume: 0.4,
			request: () => answer( manifest( { items: [ entry( 2, 'video', { sound: true } ), entry( 1, 'image' ) ], music: [ entry( 4, 'music' ) ] } ) ),
		} );
		await content.start();
		await flush();
		const video = media.querySelector( 'video' );
		expect( video.volume ).toBe( 0.4 );
		content.volumes( { content: 0.6 } );
		expect( video.volume ).toBe( 0.6 );
		expect( FakeAudio.last.volume ).toBe( 0.6 );
		[ 0, 1.2, 'loud', undefined ].forEach( ( value ) => content.volumes( { content: value } ) );
		expect( video.volume ).toBe( 0.6 );
		expect( FakeAudio.last.volume ).toBe( 0.6 );
		content.stop();
	} );

	it( 'takes the volumes of a board that came before the player', async () => {
		const streams = fakeStream();
		const stream = entry( 1, 'stream', { url: 'https://www.youtube-nocookie.com/embed/v1', bytes: 0, seconds: 300, sound: true, stream: { provider: 'youtube', ends: 'video', live: false } } );
		const { content } = setup( { stream: streams, request: () => answer( manifest( { items: [ stream ], music: [] } ) ) } );
		content.volumes( { stream: 0.25 } );
		await content.start();
		expect( streams.opened[ 0 ].env.volume ).toBe( 0.25 );
		content.stop();
	} );
} );
