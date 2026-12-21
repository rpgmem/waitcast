import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest';
import { createRequire } from 'node:module';

/*
 * A panel runs for days without a reload (#705). These tests drive the
 * panel and the content player through simulated days of changing boards,
 * calls, notices, drops and failures, and fail when what the page holds
 * grows from one day to the next: pending timers, elements and listeners
 * on what is still in the document. A leak of one timer an hour passes
 * every other test, which runs minutes; here it is a day's worth.
 */

const require = createRequire( import.meta.url );
const { createPanel } = require( '../../assets/js/panel.js' );
const { createContent } = require( '../../assets/js/panel-content.js' );
const loudness = require( '../../assets/js/loudness.js' );

const HOUR = 60 * 60 * 1000;
const DAY = 24 * HOUR;
// How often the page is measured: often enough to see each state it passes.
const SAMPLE = 10 * 60 * 1000;
// Days driven after the first, which only settles the page.
const DAYS = 1;

// The panel's markup, as in panel.test.js: the regions and tokens the
// script reads, with layouts that differ in what they hold.
const CALL = `<section data-waitcast-panel="call">
	<span class="t" data-waitcast-if="ticket">{{ticket}}</span>
	<span class="c" data-waitcast-if="counter">{{counter}}</span>
	<span class="s" data-waitcast-if="kind">{{kind}}</span>
	<span class="w" data-waitcast-unless="ticket"><span data-waitcast-if="wake">{{wake}}</span><span data-waitcast-if="closed">Closed</span></span>
</section>`;
const QUEUE = `${ CALL }
<section data-waitcast-panel="previous"><span class="t">{{ticket}}</span></section>
<section data-waitcast-panel="next">
	<ol data-waitcast-list><li data-waitcast-item><span class="t">{{ticket}}</span><span class="s">{{service}}</span></li></ol>
	<span data-waitcast-panel="more">+{{more}}</span>
</section>
<div data-waitcast-panel="offline" hidden>No connection</div>`;
const STAGE = '<div data-waitcast-panel="content"><span>{{location}}</span></div><div data-waitcast-media hidden></div><div data-waitcast-panel="playlist" hidden></div>' +
	'<div data-waitcast-panel="message" hidden><p>{{title}}</p><p data-waitcast-if="body">{{body}}</p></div>';
const HEAD = '<div data-waitcast-panel="logo"></div><time data-waitcast-panel="clock"></time>' +
	'<span><span data-waitcast-status="net" hidden></span><span data-waitcast-status="download" hidden></span></span>';
const MARKUP = `
<div data-wc-part="paired"></div>
<section data-wc-panel="root" hidden></section>
<section data-wc-panel="dark" hidden><time data-wc-dark="clock"></time></section>
<section data-wc-panel="emergency" hidden><p data-wc-emergency="label"></p><p data-wc-emergency="title"></p><p data-wc-emergency="body" hidden></p></section>
<template data-waitcast-layout="a"><div>${ STAGE }<aside>${ HEAD }${ QUEUE }</aside></div></template>
<template data-waitcast-layout="b"><div>${ STAGE }<footer>${ HEAD }${ QUEUE }</footer></div></template>
<template data-waitcast-layout="d"><div>${ STAGE }<footer>${ HEAD }</footer></div></template>`;

/**
 * The listeners still reachable: those on the window, the document and
 * any element still in it. A listener on an element that left the page
 * goes with it, so it is not counted.
 */
function listenerProbe() {
	const added = new Map();
	const add = EventTarget.prototype.addEventListener;
	const remove = EventTarget.prototype.removeEventListener;
	const key = ( type, fn, options ) => type + '|' + ( true === options || ( options && options.capture ) ? 1 : 0 );
	vi.spyOn( EventTarget.prototype, 'addEventListener' ).mockImplementation( function ( type, fn, options ) {
		if ( fn ) {
			const list = added.get( this ) || [];
			const id = key( type, fn, options );
			if ( ! list.some( ( entry ) => entry.id === id && entry.fn === fn ) ) {
				list.push( { id, fn } );
			}
			added.set( this, list );
		}
		return add.call( this, type, fn, options );
	} );
	vi.spyOn( EventTarget.prototype, 'removeEventListener' ).mockImplementation( function ( type, fn, options ) {
		const list = added.get( this );
		if ( list ) {
			const id = key( type, fn, options );
			const at = list.findIndex( ( entry ) => entry.id === id && entry.fn === fn );
			if ( at >= 0 ) {
				list.splice( at, 1 );
			}
		}
		return remove.call( this, type, fn, options );
	} );
	return () => {
		let count = 0;
		added.forEach( ( list, target ) => {
			if ( target === window || target === document || ( target && true === target.isConnected ) ) {
				count += list.length;
			}
		} );
		return count;
	};
}

/**
 * What the page holds now.
 *
 * @param {Function} listeners The probe.
 * @return {Object} The counts.
 */
function measure( listeners ) {
	return {
		timers: vi.getTimerCount(),
		nodes: document.getElementsByTagName( '*' ).length,
		listeners: listeners(),
	};
}

/**
 * The largest of each count over a run of samples.
 *
 * @param {Array<Object>} samples The samples.
 * @return {Object} The peaks.
 */
function peak( samples ) {
	return samples.reduce( ( most, sample ) => ( {
		timers: Math.max( most.timers, sample.timers ),
		nodes: Math.max( most.nodes, sample.nodes ),
		listeners: Math.max( most.listeners, sample.listeners ),
	} ), { timers: 0, nodes: 0, listeners: 0 } );
}

/**
 * Drive the page for the first day and then DAYS more, sampling every
 * SAMPLE, and return each day's peaks.
 *
 * @param {Function} listeners The probe.
 * @param {Function} look      Called at each sample, to note what is shown.
 * @return {Promise<Array<Object>>} One peak per day, the first included.
 */
async function soak( listeners, look ) {
	const days = [];
	for ( let day = 0; day <= DAYS; day++ ) {
		const samples = [];
		for ( let at = 0; at < DAY; at += SAMPLE ) {
			await vi.advanceTimersByTimeAsync( SAMPLE );
			samples.push( measure( listeners ) );
			look();
		}
		days.push( peak( samples ) );
	}
	return days;
}

/**
 * Every later day stays within the first day's peaks.
 *
 * @param {Array<Object>} days The peaks.
 */
function bounded( days ) {
	const first = days[ 0 ];
	days.slice( 1 ).forEach( ( day, index ) => {
		const label = 'day ' + ( index + 2 ) + ' against day 1';
		expect( day.timers, label + ': pending timers' ).toBeLessThanOrEqual( first.timers );
		expect( day.nodes, label + ': elements' ).toBeLessThanOrEqual( first.nodes );
		expect( day.listeners, label + ': listeners' ).toBeLessThanOrEqual( first.listeners );
	} );
}

describe( 'a panel left running for days (#705)', () => {
	let panel;
	let listeners;
	let asks;

	/**
	 * The board for the n-th answer of the site: a call changes every few
	 * answers, the layout now and then, a message and an emergency come
	 * and go, the location closes at night.
	 *
	 * @param {number} n The answer.
	 * @return {Object} The board.
	 */
	function boardFor( n ) {
		const hour = new Date( Date.now() ).getUTCHours();
		const closed = hour < 10 || hour >= 22;
		const call = Math.floor( n / 3 );
		const code = 'A' + String( call % 1000 ).padStart( 3, '0' );
		return {
			day: new Date( Date.now() ).toISOString().slice( 0, 10 ),
			location: 'Centro',
			phase: closed ? 'closed' : 'open',
			config: {
				layout: 0 === Math.floor( n / 400 ) % 2 ? 'a' : 'b',
				orientation: 'landscape',
				accent: '#f5b942',
				accent_ink: '#000000',
				background: '#0f1720',
				background_ink: '#ffffff',
				next_count: 3,
				dark_closed: true,
				queues: [],
			},
			current: closed ? null : { key: call + '-' + n, code, counter: 'Desk ' + ( call % 4 + 1 ), kind: 'General', service: 'Enrolment' },
			calls: closed ? [] : [ { key: call + '-' + n, code, counter: 'Desk ' + ( call % 4 + 1 ) } ],
			previous: { key: 'p' + call, code: 'A' + ( call % 1000 ), counter: 'Desk 1' },
			next: Array.from( { length: n % 5 }, ( unused, i ) => ( { code: 'B' + ( n + i ), service: 'Enrolment' } ) ),
			more: n % 7,
			waiting: { total: closed ? 0 : n % 6, general: 1, priority: 0 },
			message: 0 === Math.floor( n / 90 ) % 5 ? { id: 'm' + Math.floor( n / 450 ), title: 'Vaccination today', body: n % 2 ? 'Room 3' : '', seconds: 120 } : null,
			emergency: 7 === Math.floor( n / 90 ) % 11 ? { id: 'e' + Math.floor( n / 990 ), title: 'Drill', body: '', seconds: 60, level: 'red', label: 'Red' } : null,
			wake: 3 === n % 13 ? { id: 'w' + n, text: 'New ticket' } : null,
		};
	}

	function answer( status, data, etag ) {
		return Promise.resolve( { ok: 200 === status, status, data: data || null, headers: { get: ( name ) => ( 'ETag' === name ? etag : null ) } } );
	}

	beforeEach( () => {
		vi.useFakeTimers();
		vi.setSystemTime( new Date( '2026-12-06T09:00:00Z' ) );
		window.localStorage.clear();
		document.body.innerHTML = MARKUP;
		listeners = listenerProbe();
		asks = 0;
		const device = {
			now: () => Date.now(),
			report: () => {},
			request: () => {
				asks++;
				// A drop of the connection every so often, a few asks long,
				// and an error of the site now and then.
				if ( asks % 997 < 4 ) {
					return Promise.reject( new Error( 'offline' ) );
				}
				if ( 0 === asks % 211 ) {
					return answer( 500 );
				}
				// The board moves every tenth ask; in between it is the same.
				if ( 0 !== asks % 10 ) {
					return answer( 304, null, '"v' + Math.floor( asks / 10 ) + '"' );
				}
				return answer( 200, boardFor( asks / 10 ), '"v' + ( asks / 10 ) + '"' );
			},
		};
		window.fetch = () => Promise.reject( new Error( 'no signal' ) );
		panel = createPanel( { window, config: { locale: 'pt-BR', timezone: 'America/Sao_Paulo', logo: '', site: 'Escola' }, device } );
		panel.start();
	} );

	afterEach( () => {
		panel.stop();
		vi.restoreAllMocks();
		vi.useRealTimers();
		delete window.fetch;
	} );

	it( 'holds no more timers, elements or listeners on later days than on the first', async () => {
		const shown = new Set();
		const days = await soak( listeners, () => {
			const state = panel.state();
			[ 'layout:' + state.layout, state.message ? 'message' : '', state.emergency ? 'emergency' : '', state.dark ? 'dark' : '', state.failures ? 'failing' : '', state.showing ? 'calling' : '' ].forEach( ( what ) => what && shown.add( what ) );
		} );
		// The run really drove the panel through every state it has.
		expect( asks ).toBeGreaterThan( ( DAYS + 1 ) * DAY / 3000 );
		expect( [ ...shown ].sort() ).toEqual( [ 'calling', 'dark', 'emergency', 'failing', 'layout:a', 'layout:b', 'message' ] );
		expect( days[ 0 ].nodes ).toBeGreaterThan( 20 );
		expect( days[ 0 ].timers ).toBeGreaterThan( 0 );
		bounded( days );
	}, 120000 );
} );

describe( 'a content player left running for days (#705)', () => {
	const STAGE = '<template data-waitcast-text><article class="wc-text"><h2 data-wc-text="title"></h2><p data-wc-text="text" hidden></p></article></template>'
		+ '<div class="wc-panel-c"><div class="wc-panel-stage"><div data-m></div>'
		+ '<div class="wc-panel-ticker" data-waitcast-ticker hidden><span>Latest</span><div><div data-waitcast-ticker-track></div></div></div></div>'
		+ '<div class="wc-panel-band"></div></div><div data-playlist hidden></div>';

	/**
	 * An audio element that plays for as long as it is told and ends.
	 */
	class SoakAudio {
		constructor() {
			this.listeners = {};
			this.paused = true;
			this.src = '';
			this.volume = 1;
			this.duration = 30;
			this.currentTime = 0;
		}

		addEventListener( name, fn ) {
			this.listeners[ name ] = fn;
		}

		removeEventListener( name ) {
			delete this.listeners[ name ];
		}

		play() {
			this.paused = false;
			return Promise.resolve();
		}

		pause() {
			this.paused = true;
		}

		removeAttribute( name ) {
			this[ name ] = '';
		}

		load() {}
	}

	let content;
	let listeners;
	let asks;
	let downloads;
	let urls;

	const entry = ( id, kind, extra ) => Object.assign( {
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

	/**
	 * The manifest of the hour: the items change version, come and go.
	 *
	 * @param {number} hour Hours since the start.
	 * @return {Object} The manifest.
	 */
	function manifestFor( hour ) {
		const items = [
			entry( 1, 'image', { version: 'v1-' + Math.floor( hour / 5 ) } ),
			entry( 2, 'video' ),
			entry( 3, 'text', { url: '', bytes: 0, seconds: 15, title: 'Closed on Friday ' + hour, text: hour % 2 ? 'Room 3' : '' } ),
		];
		if ( hour % 3 ) {
			items.push( entry( 10 + ( hour % 4 ), 'image' ) );
		}
		return {
			day: new Date( Date.now() ).toISOString().slice( 0, 10 ),
			items,
			music: hour % 6 ? [ entry( 20, 'music', { seconds: 30 } ), entry( 21 + ( hour % 2 ), 'music', { seconds: 30 } ) ] : [],
			tickers: [ { id: 30, kind: 'ticker', version: 't' + hour, headlines: [ 'Flu shots ' + hour, 'New hours' ], from: null, to: null, when: 'always', waiting: 0 } ],
			bytes: 400,
			limit: 100000,
			over_limit: false,
		};
	}

	function served( url ) {
		const type = /\.mp4/.test( url ) ? 'video/mp4' : ( /\.mp3/.test( url ) ? 'audio/mpeg' : 'image/jpeg' );
		return { ok: true, status: 200, statusText: 'OK', headers: new Headers( { 'Content-Type': type, 'Content-Length': '100' } ), blob: async () => new Blob( [ 'x'.repeat( 100 ) ], { type } ) };
	}

	beforeEach( () => {
		vi.useFakeTimers();
		vi.setSystemTime( new Date( '2026-12-07T09:00:00Z' ) );
		window.localStorage.clear();
		document.body.innerHTML = STAGE;
		Object.defineProperty( document.querySelector( '.wc-panel-band' ), 'offsetHeight', { value: 90 } );
		HTMLImageElement.prototype.decode = () => Promise.resolve();
		listeners = listenerProbe();
		asks = 0;
		downloads = 0;
		urls = 0;
		const start = Date.now();
		const store = new Map();
		const cache = {
			keys: async () => Array.from( store.keys() ).map( ( url ) => ( { url } ) ),
			delete: async ( request ) => store.delete( request.url ),
			put: async ( key, response ) => {
				store.set( 'string' === typeof key ? key : key.url, response );
			},
			match: async ( key ) => {
				const url = 'string' === typeof key ? key : key.url;
				const kept = store.get( url );
				return kept ? { headers: kept.headers || new Headers(), blob: async () => new Blob( [ url ] ) } : undefined;
			},
		};
		const env = {
			WaitCast: { loudness },
			document,
			localStorage: window.localStorage,
			caches: { open: async () => cache },
			Response,
			Headers,
			setTimeout: ( fn, ms ) => setTimeout( fn, ms ),
			clearTimeout: ( id ) => clearTimeout( id ),
			setInterval: ( fn, ms ) => setInterval( fn, ms ),
			clearInterval: ( id ) => clearInterval( id ),
			URL: { createObjectURL: () => 'blob:wc-' + ( ++urls ), revokeObjectURL: () => {} },
			Audio: SoakAudio,
			CustomEvent: window.CustomEvent,
		};
		const device = {
			token: () => 'tok-1',
			now: () => Date.now(),
			request: () => {
				asks++;
				const hour = Math.floor( ( Date.now() - start ) / HOUR );
				// The connection drops now and then, a few asks long.
				if ( asks % 53 < 2 ) {
					return Promise.reject( new Error( 'offline' ) );
				}
				const etag = '"e' + hour + '"';
				return Promise.resolve( { ok: true, status: 200, data: manifestFor( hour ), headers: new Headers( { ETag: etag } ) } );
			},
		};
		// One download in seven fails.
		const fetch = async ( url ) => {
			downloads++;
			if ( 0 === downloads % 7 ) {
				throw new Error( 'offline' );
			}
			return served( url );
		};
		content = createContent( { window: env, config: { timezone: 'America/Sao_Paulo' }, device, fetch } );
		content.attach( { media: document.querySelector( '[data-m]' ), playlist: document.querySelector( '[data-playlist]' ) } );
		content.start();
	} );

	afterEach( () => {
		content.stop();
		delete HTMLImageElement.prototype.decode;
		vi.restoreAllMocks();
		vi.useRealTimers();
	} );

	it( 'holds no more timers, elements or listeners on later days than on the first', async () => {
		const shown = new Set();
		const media = document.querySelector( '[data-m]' );
		const days = await soak( listeners, () => {
			[ 'img', 'video', '.wc-text' ].forEach( ( what ) => media.querySelector( what ) && shown.add( what ) );
			if ( ! document.querySelector( '[data-waitcast-ticker]' ).hidden ) {
				shown.add( 'ticker' );
			}
		} );
		// The run really drove the player: it asked, downloaded and showed
		// every kind it was given.
		expect( asks ).toBeGreaterThan( DAYS + 1 );
		expect( downloads ).toBeGreaterThan( 10 );
		expect( [ ...shown ].sort() ).toEqual( [ '.wc-text', 'img', 'ticker', 'video' ] );
		expect( days[ 0 ].timers ).toBeGreaterThan( 0 );
		bounded( days );
	}, 120000 );
} );
