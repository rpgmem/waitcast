import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest';
import { createRequire } from 'node:module';

const require = createRequire( import.meta.url );
const checker = require( '../../assets/js/admin-stream-check.js' );
const { create, read, errorText, WAIT, DELAY, SIZE_WAIT } = checker;

const PLAYER = 'https://www.youtube-nocookie.com/embed/abc?autoplay=1&mute=1&enablejsapi=1';
const STRINGS = {
	checking: 'checking',
	asking: 'asking',
	plays: 'plays',
	live: 'live',
	playlist: 'playlist of %d',
	playlistUnknown: 'playlist unknown',
	missing: 'missing',
	refused: 'refused',
	error: 'error %d',
	silent: 'silent',
};

/** A form with a marked address field and its box, in the document. */
function form() {
	document.body.innerHTML = '<form><input data-wc-stream-check-url><div data-wc-stream-check hidden><p data-wc-stream-check-text></p></div></form>';
	return {
		input: document.querySelector( 'input' ),
		box: document.querySelector( '[data-wc-stream-check]' ),
		text: () => document.querySelector( '[data-wc-stream-check-text]' ).textContent,
	};
}

/** A checker whose site answers `answer`, and the requests it made. */
function setup( answer ) {
	const listeners = [];
	const win = {
		setTimeout: ( fn, ms ) => setTimeout( fn, ms ),
		clearTimeout: ( id ) => clearTimeout( id ),
		setInterval: ( fn, ms ) => setInterval( fn, ms ),
		clearInterval: ( id ) => clearInterval( id ),
		addEventListener: ( name, fn ) => listeners.push( { name, fn } ),
		removeEventListener: ( name, fn ) => {
			const at = listeners.findIndex( ( item ) => item.name === name && item.fn === fn );
			if ( at >= 0 ) {
				listeners.splice( at, 1 );
			}
		},
	};
	const requests = [];
	const fetch = ( url, init ) => {
		requests.push( { url, init } );
		return Promise.resolve( { ok: true, status: 200, json: () => Promise.resolve( answer ) } );
	};
	const made = create( { window: win, document, config: { rest: 'https://site.test/wp-json/waitcast/v1/', nonce: 'fake-nonce', strings: STRINGS }, fetch } );
	const frame = () => document.querySelector( 'iframe' );
	const sent = [];
	const say = ( data, origin ) => {
		listeners.filter( ( item ) => 'message' === item.name ).forEach( ( item ) => item.fn( { source: frame().contentWindow, origin: origin || 'https://www.youtube-nocookie.com', data } ) );
	};
	const spy = () => {
		frame().contentWindow.postMessage = ( data ) => sent.push( JSON.parse( data ) );
	};
	return { made, requests, frame, say, sent, spy, listeners };
}

const youtube = ( extra ) => Object.assign( { ok: true, message: '', provider: 'youtube', player: PLAYER, playlist: false, live: false }, extra || {} );

beforeEach( () => {
	vi.useFakeTimers();
} );

afterEach( () => {
	vi.useRealTimers();
	document.body.textContent = '';
} );

describe( 'the helpers', () => {
	it( 'reads the state, the error and a playlist\'s size from the player\'s messages', () => {
		expect( read( '{"event":"onStateChange","info":1}' ) ).toMatchObject( { state: 1, error: null, size: null } );
		expect( read( '{"event":"onError","info":150}' ) ).toMatchObject( { error: 150 } );
		expect( read( { event: 'infoDelivery', info: { playerState: 1, playlist: [ 'a', 'b' ] } } ) ).toMatchObject( { state: 1, size: 2 } );
		expect( read( 'not json' ) ).toBeNull();
		expect( read( 7 ) ).toBeNull();
	} );

	it( 'names each of YouTube\'s errors', () => {
		expect( errorText( 100, STRINGS ) ).toBe( 'missing' );
		expect( errorText( 101, STRINGS ) ).toBe( 'refused' );
		expect( errorText( 150, STRINGS ) ).toBe( 'refused' );
		expect( errorText( 2, STRINGS ) ).toBe( 'error 2' );
	} );
} );

describe( 'a pasted address', () => {
	it( 'is checked after the typing stops, through the site\'s route', async () => {
		const { input } = form();
		const { made, requests } = setup( { ok: true, message: '', provider: 'vimeo', player: '', playlist: false, live: false } );
		made.bind();
		input.value = 'https://vimeo.com/1';
		input.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		input.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		expect( requests ).toHaveLength( 0 );
		await vi.advanceTimersByTimeAsync( DELAY );
		expect( requests ).toHaveLength( 1 );
		expect( requests[ 0 ].url ).toContain( 'content/stream-check' );
		expect( JSON.parse( requests[ 0 ].init.body ) ).toEqual( { url: 'https://vimeo.com/1' } );
	} );

	it( 'shows the site\'s refusal, and nothing for a video only the save checks', async () => {
		const { input, box, text } = form();
		input.value = 'https://youtube.com/playlist?list=RDabc';
		await setup( { ok: false, message: 'a Mix', provider: '', player: '', playlist: false, live: false } ).made.check( input );
		expect( box.hidden ).toBe( false );
		expect( box.classList.contains( 'is-warning' ) ).toBe( true );
		expect( text() ).toBe( 'a Mix' );

		input.value = 'https://vimeo.com/1';
		await setup( { ok: true, message: '', provider: 'vimeo', player: '', playlist: false, live: false } ).made.check( input );
		expect( box.hidden ).toBe( true );
	} );

	it( 'hides the box for an empty field, without asking', async () => {
		const { input, box } = form();
		const { made, requests } = setup( youtube() );
		await made.check( input );
		expect( box.hidden ).toBe( true );
		expect( requests ).toHaveLength( 0 );
	} );
} );

describe( 'YouTube\'s player', () => {
	it( 'is loaded with the panel\'s address, told to play muted, and says it plays', async () => {
		const { input, box, text } = form();
		input.value = 'https://youtu.be/abc';
		const { made, frame, say, sent, spy, listeners } = setup( youtube() );
		await made.check( input );
		expect( frame().src ).toBe( PLAYER );
		expect( frame().getAttribute( 'sandbox' ) ).toBe( 'allow-scripts allow-same-origin allow-presentation' );
		expect( text() ).toBe( 'asking' );
		spy();
		say( '{"event":"initialDelivery","info":{}}' );
		expect( sent.map( ( item ) => item.func || item.event ) ).toEqual( [ 'addEventListener', 'addEventListener', 'mute', 'playVideo' ] );
		say( '{"event":"onStateChange","info":1}' );
		expect( box.classList.contains( 'is-success' ) ).toBe( true );
		expect( text() ).toBe( 'plays' );
		// Done: the player is gone and nothing listens any more.
		expect( frame() ).toBeNull();
		expect( listeners ).toHaveLength( 0 );
	} );

	it( 'says a live stream plays as one', async () => {
		const { input, text } = form();
		input.value = 'https://www.youtube.com/channel/UCx/live';
		const { made, say } = setup( youtube( { live: true } ) );
		await made.check( input );
		say( '{"event":"onStateChange","info":1}' );
		expect( text() ).toBe( 'live' );
	} );

	it( 'gives a playlist\'s size, waiting for it after the start', async () => {
		const { input, text } = form();
		input.value = 'https://www.youtube.com/playlist?list=PLabcdefghij';
		const { made, say } = setup( youtube( { playlist: true } ) );
		await made.check( input );
		say( '{"event":"onStateChange","info":1}' );
		expect( text() ).toBe( 'asking' );
		say( '{"event":"infoDelivery","info":{"playlist":["a","b","c"]}}' );
		expect( text() ).toBe( 'playlist of 3' );
	} );

	it( 'says it plays when a playlist never says its size', async () => {
		const { input, box, text } = form();
		input.value = 'https://www.youtube.com/playlist?list=PLabcdefghij';
		const { made, say } = setup( youtube( { playlist: true } ) );
		await made.check( input );
		say( '{"event":"onStateChange","info":1}' );
		await vi.advanceTimersByTimeAsync( SIZE_WAIT );
		expect( text() ).toBe( 'playlist unknown' );
		expect( box.classList.contains( 'is-info' ) ).toBe( true );
	} );

	it( 'gives the reason of the player\'s error', async () => {
		const { input, box, text } = form();
		input.value = 'https://youtu.be/abc';
		const { made, say } = setup( youtube() );
		await made.check( input );
		say( '{"event":"onError","info":150}' );
		expect( box.classList.contains( 'is-warning' ) ).toBe( true );
		expect( text() ).toBe( 'refused' );
	} );

	it( 'says when the player has not started in WAIT, saying hello every second until then', async () => {
		const { input, text } = form();
		input.value = 'https://youtu.be/abc';
		const { made, sent, spy } = setup( youtube() );
		await made.check( input );
		spy();
		await vi.advanceTimersByTimeAsync( 3000 );
		expect( sent.filter( ( item ) => 'listening' === item.event ).length ).toBe( 3 );
		await vi.advanceTimersByTimeAsync( WAIT );
		expect( text() ).toBe( 'silent' );
	} );

	it( 'hears only its own frame, from YouTube\'s origin', async () => {
		const { input, text } = form();
		input.value = 'https://youtu.be/abc';
		const { made, say } = setup( youtube() );
		await made.check( input );
		say( '{"event":"onStateChange","info":1}', 'https://evil.test' );
		expect( text() ).toBe( 'asking' );
	} );

	it( 'drops the answer for an address the field no longer holds', async () => {
		const { input, box } = form();
		input.value = 'https://youtu.be/abc';
		const { made, say } = setup( youtube() );
		await made.check( input );
		input.value = 'https://youtu.be/other';
		say( '{"event":"onStateChange","info":1}' );
		expect( box.hidden ).toBe( true );
	} );
} );
