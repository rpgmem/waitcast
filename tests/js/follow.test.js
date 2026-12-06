import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest';
import { createRequire } from 'node:module';

const require = createRequire( import.meta.url );
const { createFollow, tokenOf, format, POLL_EVERY, OFFLINE_AFTER } = require( '../../assets/js/follow.js' );

// The shape of templates/follow.php: the parts and strings the script reads.
const MARKUP = `
<main data-wc-follow="root">
	<p data-wc-follow="boot">Loading</p>
	<section data-wc-follow="gone" hidden>Gone</section>
	<section data-wc-follow="ticket" hidden>
		<p data-wc-follow="location"></p>
		<p data-wc-follow="code"></p>
		<p data-wc-follow="service"></p>
		<div data-wc-state="waiting" hidden>
			<p data-wc-follow="ahead" data-none="You are next" data-one="1 person ahead of you" data-many="%d people ahead of you"></p>
			<p data-wc-follow="estimate" data-about="Estimated wait: about %d min" data-none="There is no estimate yet."></p>
		</div>
		<div data-wc-state="called" hidden><p data-wc-follow="counter" data-at="Go to %s" data-none="Go to the service desk"></p></div>
		<div data-wc-state="done" hidden>Done</div>
		<div data-wc-state="closed" hidden>Closed</div>
	</section>
	<section data-wc-follow="calling" hidden><ul data-wc-follow="calls"></ul></section>
	<p data-wc-follow="offline" hidden>Offline</p>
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

function reply( status, body, etag ) {
	return {
		status,
		ok: status >= 200 && status < 300,
		headers: { get: ( name ) => ( 'ETag' === name ? etag || '' : null ) },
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
		return createFollow( { document, window: win, config: { rest: 'https://example.org/wp-json/waitcast/v1/follow', header: 'X-WaitCast-Ticket' } } );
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
		expect( format( '%d people', 4 ) ).toBe( '4 people' );
		expect( format( undefined, 4 ) ).toBe( '' );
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
		expect( part( 'service' ).textContent ).toBe( 'Matrícula' );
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
		expect( part( 'ahead' ).textContent ).toBe( 'You are next' );
		expect( part( 'estimate' ).hidden ).toBe( true );

		follow.draw( state( { ahead: 1, minutes: null } ) );
		expect( part( 'ahead' ).textContent ).toBe( '1 person ahead of you' );
		expect( part( 'estimate' ).hidden ).toBe( false );
		expect( part( 'estimate' ).textContent ).toBe( 'There is no estimate yet.' );
		expect( document.title ).toBe( 'A023 · Your ticket' );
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

	it( 'says it has no connection after OFFLINE_AFTER failures, keeps the ticket, and recovers', async () => {
		const follow = setup();
		answers.push( reply( 200, state(), '"v1"' ) );
		for ( let i = 0; i < OFFLINE_AFTER - 1; i++ ) {
			answers.push( new Error( 'offline' ) );
		}
		answers.push( reply( 503, null ), reply( 304, null ) );
		await follow.start();

		await vi.advanceTimersByTimeAsync( POLL_EVERY * ( OFFLINE_AFTER - 1 ) );
		expect( part( 'offline' ).hidden ).toBe( true );
		await vi.advanceTimersByTimeAsync( POLL_EVERY );
		expect( part( 'offline' ).hidden ).toBe( false );
		expect( part( 'code' ).textContent ).toBe( 'A023' );

		await vi.advanceTimersByTimeAsync( POLL_EVERY );
		expect( part( 'offline' ).hidden ).toBe( true );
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
} );
