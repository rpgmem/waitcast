import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest';
import { createRequire } from 'node:module';

const require = createRequire( import.meta.url );
const stream = require( '../../assets/js/panel-stream.js' );
const { open, parse, originOf, youtubeState, START_WAIT, HLS_TYPE } = stream;

const YOUTUBE = 'https://www.youtube-nocookie.com/embed/abc?autoplay=1&mute=1&enablejsapi=1';
const VIMEO = 'https://player.vimeo.com/video/123?autoplay=1&muted=1';
const PLAYLIST = 'https://cdn.test/live/index.m3u8';

/** A window whose message listeners the test calls. */
function page( extra ) {
	const listeners = [];
	return Object.assign( {
		document,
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
		listeners,
		say( event ) {
			listeners.filter( ( item ) => 'message' === item.name ).forEach( ( item ) => item.fn( event ) );
		},
	}, extra || {} );
}

/** A player opened on the page, its frame in the document, its calls recorded. */
function player( provider, url, extra ) {
	const { window: own, playlist, ...rest } = extra || {};
	const win = own && own.listeners ? own : page( own );
	const calls = { start: 0, end: 0, fail: [] };
	const made = open( { url, title: 'Live', stream: { provider, ends: 'video', live: false, playlist: !! playlist } }, Object.assign( {
		window: win,
		document,
		onStart: () => calls.start++,
		onEnd: () => calls.end++,
		onFail: ( why ) => calls.fail.push( why ),
	}, rest ) );
	document.body.appendChild( made.element );
	const sent = [];
	if ( made.element.contentWindow ) {
		made.element.contentWindow.postMessage = ( data, origin ) => sent.push( { data: JSON.parse( data ), origin } );
	}
	const from = ( data, origin ) => win.say( { source: made.element.contentWindow, origin: origin || originOf( url ), data } );
	return { made, win, calls, sent, from };
}

beforeEach( () => {
	vi.useFakeTimers();
	stream.reset();
	document.body.textContent = '';
	document.head.querySelectorAll( 'script' ).forEach( ( el ) => el.remove() );
} );

afterEach( () => {
	vi.useRealTimers();
	vi.restoreAllMocks();
} );

describe( 'the helpers', () => {
	it( 'reads a message as JSON text or an object, and nothing else', () => {
		expect( parse( '{"event":"ready"}' ) ).toEqual( { event: 'ready' } );
		expect( parse( { event: 'play' } ) ).toEqual( { event: 'play' } );
		expect( parse( 'not json' ) ).toBe( null );
		expect( parse( '7' ) ).toBe( null );
		expect( parse( 7 ) ).toBe( null );
		expect( parse( null ) ).toBe( null );
	} );

	it( 'takes the origin of an absolute address only', () => {
		expect( originOf( 'HTTPS://Player.Vimeo.com/video/1?x=1' ) ).toBe( 'https://player.vimeo.com' );
		expect( originOf( '/embed/x' ) ).toBe( '' );
		expect( originOf( undefined ) ).toBe( '' );
	} );

	it( 'reads YouTube\'s state from a change or from the info it delivers', () => {
		expect( youtubeState( { event: 'onStateChange', info: 1 } ) ).toBe( 1 );
		expect( youtubeState( { event: 'infoDelivery', info: { playerState: 0 } } ) ).toBe( 0 );
		expect( youtubeState( { event: 'infoDelivery', info: { currentTime: 3 } } ) ).toBe( null );
		expect( youtubeState( { event: 'onStateChange', info: '1' } ) ).toBe( null );
		expect( youtubeState( { event: 'initialDelivery', info: 1 } ) ).toBe( null );
	} );

	it( 'gives a start 20 seconds, the decision the player waits on', () => {
		expect( START_WAIT ).toBe( 20000 );
		expect( HLS_TYPE ).toBe( 'application/vnd.apple.mpegurl' );
	} );
} );

describe( 'a YouTube player', () => {
	it( 'is a muted frame of the address, sandboxed, with the site as its referrer', () => {
		const { made } = player( 'youtube', YOUTUBE );
		const frame = made.element;
		expect( frame.tagName ).toBe( 'IFRAME' );
		expect( frame.className ).toBe( 'wc-panel-stream' );
		expect( frame.src ).toBe( YOUTUBE );
		expect( frame.getAttribute( 'sandbox' ) ).toBe( 'allow-scripts allow-same-origin allow-presentation' );
		expect( frame.getAttribute( 'allow' ) ).toBe( 'autoplay; encrypted-media; picture-in-picture' );
		expect( frame.getAttribute( 'referrerpolicy' ) ).toBe( 'strict-origin' );
		expect( frame.getAttribute( 'title' ) ).toBe( 'Live' );
		expect( made.started ).toBe( false );
		expect( made.ended ).toBe( false );
		made.close();
	} );

	it( 'says it listens on load and every second until the player answers, then sends what was asked', () => {
		const { made, sent, from } = player( 'youtube', YOUTUBE );
		made.element.dispatchEvent( new Event( 'load' ) );
		expect( sent ).toEqual( [ { data: { event: 'listening', id: 'waitcast', channel: 'widget' }, origin: 'https://www.youtube-nocookie.com' } ] );
		// Asked before the player listens: kept.
		made.mute( false );
		expect( sent ).toHaveLength( 1 );
		vi.advanceTimersByTime( 1000 );
		expect( sent ).toHaveLength( 2 );
		from( '{"event":"initialDelivery","info":{}}' );
		const commands = sent.slice( 2 ).map( ( item ) => item.data.func + ( item.data.args.length ? ':' + item.data.args[ 0 ] : '' ) );
		expect( commands ).toEqual( [ 'addEventListener:onStateChange', 'addEventListener:onError', 'unMute', 'setVolume:100', 'playVideo' ] );
		// It stops saying it listens.
		const listening = () => sent.filter( ( item ) => 'listening' === item.data.event ).length;
		const count = listening();
		vi.advanceTimersByTime( 3000 );
		expect( listening() ).toBe( count );
		made.close();
	} );

	it( 'starts once when it plays and ends when the video does', () => {
		const { made, calls, from } = player( 'youtube', YOUTUBE );
		from( '{"event":"onStateChange","info":1}' );
		from( '{"event":"infoDelivery","info":{"playerState":1}}' );
		expect( calls.start ).toBe( 1 );
		expect( made.started ).toBe( true );
		from( '{"event":"onStateChange","info":0}' );
		expect( calls.end ).toBe( 1 );
		expect( made.ended ).toBe( true );
		// Played again, it is no longer at its end.
		from( '{"event":"onStateChange","info":1}' );
		expect( made.ended ).toBe( false );
		made.close();
	} );

	it( 'plays again from the start at the end of a looped item, never ending it', () => {
		const { made, calls, sent, from } = player( 'youtube', YOUTUBE, { loop: true } );
		from( '{"event":"onStateChange","info":1}' );
		const before = sent.length;
		from( '{"event":"onStateChange","info":0}' );
		expect( calls.end ).toBe( 0 );
		expect( sent.slice( before ).map( ( item ) => item.data.func ) ).toEqual( [ 'seekTo', 'playVideo' ] );
		expect( sent[ before ].data.args ).toEqual( [ 0 ] );
		made.close();
	} );

	it( 'ends a playlist with its last video only, as the player reports it (#728)', () => {
		const { made, calls, from } = player( 'youtube', YOUTUBE, { playlist: true } );
		from( '{"event":"infoDelivery","info":{"playerState":1,"playlist":["a","b","c"],"playlistIndex":0}}' );
		from( '{"event":"onStateChange","info":0}' );
		from( '{"event":"infoDelivery","info":{"playlistIndex":1}}' );
		from( '{"event":"onStateChange","info":0}' );
		expect( calls.end ).toBe( 0 );
		from( '{"event":"infoDelivery","info":{"playlistIndex":2}}' );
		from( '{"event":"onStateChange","info":0}' );
		expect( calls.end ).toBe( 1 );
		made.close();
	} );

	it( 'goes back to a playlist\'s first video when it loops or restarts (#728)', () => {
		const { made, calls, sent, from } = player( 'youtube', YOUTUBE, { playlist: true, loop: true } );
		from( '{"event":"infoDelivery","info":{"playerState":1,"playlist":["a","b"],"playlistIndex":1}}' );
		const before = sent.length;
		from( '{"event":"onStateChange","info":0}' );
		expect( calls.end ).toBe( 0 );
		expect( sent.slice( before ).map( ( item ) => [ item.data.func, item.data.args ] ) ).toEqual( [ [ 'playVideoAt', [ 0 ] ], [ 'playVideo', [] ] ] );
		const restart = sent.length;
		made.restart();
		expect( sent[ restart ].data ).toMatchObject( { func: 'playVideoAt', args: [ 0 ] } );
		made.close();
	} );

	/** The commands sent to the player, by name, with their argument. */
	const asked = ( sent, name ) => sent.filter( ( item ) => name === item.data.func ).map( ( item ) => item.data.args[ 0 ] );

	it( 'tells a player that stopped on its own to play, a few times, until it plays (#734)', () => {
		const { made, sent, from } = player( 'youtube', YOUTUBE, { playlist: true } );
		from( '{"event":"initialDelivery","info":{}}' );
		const plays = () => asked( sent, 'playVideo' ).length;
		expect( plays() ).toBe( 1 );
		// Cued and never playing: told again every 2 seconds, 5 times at most.
		from( '{"event":"onStateChange","info":5}' );
		vi.advanceTimersByTime( 1999 );
		expect( plays() ).toBe( 1 );
		vi.advanceTimersByTime( 1 );
		expect( plays() ).toBe( 2 );
		vi.advanceTimersByTime( 60000 );
		expect( plays() ).toBe( 6 );
		// Playing stops it; stopping on its own again starts it over.
		from( '{"event":"onStateChange","info":1}' );
		from( '{"event":"onStateChange","info":2}' );
		vi.advanceTimersByTime( 2000 );
		expect( plays() ).toBe( 7 );
		from( '{"event":"onStateChange","info":1}' );
		vi.advanceTimersByTime( 60000 );
		expect( plays() ).toBe( 7 );
		made.close();
	} );

	it( 'leaves a player the panel paused alone, and insists again when it plays on (#734)', () => {
		const { made, sent, from } = player( 'youtube', YOUTUBE );
		from( '{"event":"initialDelivery","info":{}}' );
		from( '{"event":"onStateChange","info":1}' );
		made.pause();
		from( '{"event":"onStateChange","info":2}' );
		const plays = () => asked( sent, 'playVideo' ).length;
		const before = plays();
		vi.advanceTimersByTime( 60000 );
		expect( plays() ).toBe( before );
		made.play();
		expect( plays() ).toBe( before + 1 );
		vi.advanceTimersByTime( 2000 );
		expect( plays() ).toBe( before + 2 );
		// A pause while it insists ends the insisting.
		from( '{"event":"onStateChange","info":5}' );
		made.pause();
		const paused = plays();
		vi.advanceTimersByTime( 60000 );
		expect( plays() ).toBe( paused );
		made.close();
		vi.advanceTimersByTime( 60000 );
		expect( plays() ).toBe( paused );
	} );

	it( 'follows each move to another video with a play (#734)', () => {
		const { sent, from } = player( 'youtube', YOUTUBE, { playlist: true, turn: 'one', each: 30000, first: 1 } );
		from( '{"event":"infoDelivery","info":{"playerState":5,"playlist":["a","b"],"playlistIndex":0}}' );
		from( '{"event":"infoDelivery","info":{"playlist":["a","b"],"playlistIndex":0}}' );
		const funcs = sent.map( ( item ) => item.data.func ).filter( Boolean );
		expect( asked( sent, 'playVideoAt' ) ).toEqual( [ 1 ], 'Asked for once.' );
		expect( funcs[ funcs.indexOf( 'playVideoAt' ) + 1 ] ).toBe( 'playVideo' );
	} );

	it( 'plays a whole playlist each video for its time, then ends after the last (#732)', () => {
		const videos = [];
		const { calls, sent, from } = player( 'youtube', YOUTUBE, { playlist: true, turn: 'whole', each: 30000, onVideo: ( index, size ) => videos.push( [ index, size ] ) } );
		from( '{"event":"infoDelivery","info":{"playerState":1,"playlist":["a","b","c"],"playlistIndex":0}}' );
		expect( videos ).toEqual( [ [ 0, 3 ] ] );
		vi.advanceTimersByTime( 29999 );
		expect( asked( sent, 'playVideoAt' ) ).toEqual( [] );
		vi.advanceTimersByTime( 1 );
		expect( asked( sent, 'playVideoAt' ) ).toEqual( [ 1 ] );
		from( '{"event":"infoDelivery","info":{"playlistIndex":1}}' );
		expect( videos ).toEqual( [ [ 0, 3 ], [ 1, 3 ] ] );
		// A video that ends before its time goes on to the next.
		from( '{"event":"onStateChange","info":0}' );
		expect( asked( sent, 'playVideoAt' ) ).toEqual( [ 1, 2 ] );
		from( '{"event":"infoDelivery","info":{"playerState":1,"playlistIndex":2}}' );
		expect( calls.end ).toBe( 0 );
		vi.advanceTimersByTime( 30000 );
		expect( calls.end ).toBe( 1 );
	} );

	it( 'plays one video a turn from the one asked for, and ends when it is done (#732)', () => {
		const videos = [];
		const { calls, sent, from } = player( 'youtube', YOUTUBE, { playlist: true, turn: 'one', each: 30000, first: 2, onVideo: ( index ) => videos.push( index ) } );
		from( '{"event":"infoDelivery","info":{"playerState":1,"playlist":["a","b","c"],"playlistIndex":0}}' );
		expect( asked( sent, 'playVideoAt' ) ).toEqual( [ 2 ] );
		expect( videos ).toEqual( [] );
		vi.advanceTimersByTime( 60000 );
		expect( calls.end ).toBe( 0 );
		from( '{"event":"infoDelivery","info":{"playlistIndex":2}}' );
		expect( videos ).toEqual( [ 2 ] );
		vi.advanceTimersByTime( 30000 );
		expect( calls.end ).toBe( 1 );
	} );

	it( 'starts one video a turn again from the first past the last (#732)', () => {
		const { sent, from } = player( 'youtube', YOUTUBE, { playlist: true, turn: 'one', each: 30000, first: 3 } );
		from( '{"event":"infoDelivery","info":{"playerState":1,"playlist":["a","b","c"],"playlistIndex":1}}' );
		expect( asked( sent, 'playVideoAt' ) ).toEqual( [ 0 ] );
	} );

	it( 'ends one video a turn when it ends, or when the player moves on by itself (#732)', () => {
		const ending = player( 'youtube', YOUTUBE, { playlist: true, turn: 'one', each: 300000 } );
		ending.from( '{"event":"infoDelivery","info":{"playerState":1,"playlist":["a","b"],"playlistIndex":0}}' );
		ending.from( '{"event":"onStateChange","info":0}' );
		expect( ending.calls.end ).toBe( 1 );
		const moving = player( 'youtube', YOUTUBE, { playlist: true, turn: 'one', each: 300000 } );
		moving.from( '{"event":"infoDelivery","info":{"playerState":1,"playlist":["a","b"],"playlistIndex":0}}' );
		moving.from( '{"event":"infoDelivery","info":{"playlistIndex":1}}' );
		expect( moving.calls.end ).toBe( 1 );
	} );

	it( 'gives a paused playlist video its whole time again (#732)', () => {
		const { made, calls, from } = player( 'youtube', YOUTUBE, { playlist: true, turn: 'one', each: 30000 } );
		from( '{"event":"infoDelivery","info":{"playerState":1,"playlist":["a","b"],"playlistIndex":0}}' );
		vi.advanceTimersByTime( 20000 );
		made.pause();
		vi.advanceTimersByTime( 60000 );
		expect( calls.end ).toBe( 0 );
		made.play();
		vi.advanceTimersByTime( 29999 );
		expect( calls.end ).toBe( 0 );
		vi.advanceTimersByTime( 1 );
		expect( calls.end ).toBe( 1 );
	} );

	it( 'ends a playlist whose size the player never said at its first end', () => {
		const { made, calls, from } = player( 'youtube', YOUTUBE, { playlist: true } );
		from( '{"event":"onStateChange","info":1}' );
		from( '{"event":"onStateChange","info":0}' );
		expect( calls.end ).toBe( 1 );
		made.close();
	} );

	it( 'fails once on the player\'s error', () => {
		const { made, calls, from } = player( 'youtube', YOUTUBE );
		from( '{"event":"onError","info":150}' );
		from( '{"event":"onError","info":150}' );
		expect( calls.fail ).toEqual( [ 'error' ] );
		made.close();
	} );

	it( 'fails when it has not started in START_WAIT, and not once it has', () => {
		const late = player( 'youtube', YOUTUBE );
		vi.advanceTimersByTime( START_WAIT - 1 );
		expect( late.calls.fail ).toEqual( [] );
		vi.advanceTimersByTime( 1 );
		expect( late.calls.fail ).toEqual( [ 'start' ] );
		late.made.close();

		const playing = player( 'youtube', YOUTUBE );
		playing.from( '{"event":"onStateChange","info":1}' );
		vi.advanceTimersByTime( START_WAIT * 2 );
		expect( playing.calls.fail ).toEqual( [] );
		playing.made.close();
	} );

	it( 'hears only its own frame, from the provider\'s origin', () => {
		const { made, calls, win } = player( 'youtube', YOUTUBE );
		win.say( { source: made.element.contentWindow, origin: 'https://evil.test', data: '{"event":"onStateChange","info":1}' } );
		win.say( { source: {}, origin: 'https://www.youtube-nocookie.com', data: '{"event":"onStateChange","info":1}' } );
		win.say( { source: made.element.contentWindow, origin: 'https://www.youtube-nocookie.com', data: 'garbage' } );
		expect( calls.start ).toBe( 0 );
		made.close();
	} );

	it( 'sends nothing to a frame whose address is not the provider\'s', () => {
		const { made, sent } = player( 'youtube', 'https://evil.test/embed/abc' );
		made.element.dispatchEvent( new Event( 'load' ) );
		vi.advanceTimersByTime( 3000 );
		expect( sent ).toEqual( [] );
		made.close();
	} );

	it( 'pauses, plays and starts again on the content player\'s word', () => {
		const { made, sent, from } = player( 'youtube', YOUTUBE );
		from( '{"event":"onStateChange","info":1}' );
		const at = sent.length;
		made.pause();
		expect( sent.slice( at ).map( ( item ) => item.data.func ) ).toEqual( [ 'mute', 'pauseVideo' ] );
		const again = sent.length;
		made.play();
		expect( sent.slice( again ).map( ( item ) => item.data.func ) ).toEqual( [ 'mute', 'playVideo' ] );
		from( '{"event":"onStateChange","info":0}' );
		const restart = sent.length;
		made.restart();
		expect( made.ended ).toBe( false );
		expect( sent.slice( restart ).map( ( item ) => item.data.func ) ).toEqual( [ 'seekTo', 'mute', 'playVideo' ] );
		made.close();
	} );

	it( 'closes once: it hears nothing more, says nothing more and blanks the frame', () => {
		const { made, calls, win, from } = player( 'youtube', YOUTUBE );
		made.close();
		made.close();
		expect( made.element.getAttribute( 'src' ) ).toBe( 'about:blank' );
		expect( win.listeners ).toEqual( [] );
		from( '{"event":"onStateChange","info":1}' );
		vi.advanceTimersByTime( START_WAIT );
		expect( calls ).toEqual( { start: 0, end: 0, fail: [] } );
	} );
} );

describe( 'a Vimeo player', () => {
	it( 'subscribes to its events when ready and sends what was asked', () => {
		const { made, sent, from } = player( 'vimeo', VIMEO );
		made.mute( false );
		expect( sent ).toEqual( [] );
		from( { event: 'ready' }, 'https://player.vimeo.com' );
		expect( sent.map( ( item ) => item.data ) ).toEqual( [
			{ method: 'addEventListener', value: 'play' },
			{ method: 'addEventListener', value: 'playing' },
			{ method: 'addEventListener', value: 'ended' },
			{ method: 'addEventListener', value: 'error' },
			{ method: 'setMuted', value: false },
			{ method: 'setVolume', value: 1 },
			{ method: 'play' },
		] );
		expect( sent[ 0 ].origin ).toBe( 'https://player.vimeo.com' );
		const at = sent.length;
		made.mute( true );
		made.pause();
		expect( sent.slice( at ).map( ( item ) => item.data ) ).toEqual( [
			{ method: 'setMuted', value: true },
			{ method: 'setVolume', value: 0 },
			{ method: 'play' },
			{ method: 'setMuted', value: true },
			{ method: 'setVolume', value: 0 },
			{ method: 'pause' },
		] );
		made.close();
	} );

	it( 'starts, ends and fails on its events', () => {
		const { made, calls, from } = player( 'vimeo', VIMEO );
		from( '{"event":"play"}' );
		expect( calls.start ).toBe( 1 );
		from( '{"event":"ended"}' );
		expect( calls.end ).toBe( 1 );
		from( '{"event":"error"}' );
		expect( calls.fail ).toEqual( [ 'error' ] );
		made.close();

		const other = player( 'vimeo', VIMEO );
		other.from( '{"event":"playing"}' );
		expect( other.calls.start ).toBe( 1 );
		other.made.close();
	} );

	it( 'loops with setCurrentTime and restarts the same way', () => {
		const { made, calls, sent, from } = player( 'vimeo', VIMEO, { loop: true } );
		from( '{"event":"play"}' );
		from( '{"event":"ended"}' );
		expect( calls.end ).toBe( 0 );
		expect( sent.map( ( item ) => item.data ) ).toEqual( [ { method: 'setCurrentTime', value: 0 }, { method: 'play' } ] );
		made.close();
	} );

	it( 'hears an event page\'s player on vimeo.com', () => {
		const { made, calls, from } = player( 'vimeo', 'https://vimeo.com/event/9/embed' );
		from( '{"event":"play"}', 'https://vimeo.com' );
		expect( calls.start ).toBe( 1 );
		made.close();
	} );
} );

describe( 'an HLS stream', () => {
	function media( canPlay ) {
		const calls = { play: 0, pause: 0, load: 0 };
		vi.spyOn( HTMLMediaElement.prototype, 'canPlayType' ).mockImplementation( ( type ) => ( canPlay && HLS_TYPE === type ? 'maybe' : '' ) );
		vi.spyOn( HTMLMediaElement.prototype, 'play' ).mockImplementation( () => {
			calls.play++;
			return Promise.reject( new Error( 'NotAllowedError' ) );
		} );
		vi.spyOn( HTMLMediaElement.prototype, 'pause' ).mockImplementation( () => calls.pause++ );
		vi.spyOn( HTMLMediaElement.prototype, 'load' ).mockImplementation( () => calls.load++ );
		return calls;
	}

	/** A stand-in for hls.js. */
	function fakeHls( supported ) {
		class Hls {
			constructor() {
				Hls.made.push( this );
				this.handlers = {};
				this.destroyed = false;
			}

			static isSupported() {
				return supported;
			}

			on( name, fn ) {
				this.handlers[ name ] = fn;
			}

			loadSource( url ) {
				this.source = url;
			}

			attachMedia( video ) {
				this.video = video;
			}

			destroy() {
				this.destroyed = true;
			}
		}
		Hls.made = [];
		Hls.Events = { ERROR: 'hlsError' };
		return Hls;
	}

	it( 'plays natively where the browser plays HLS, muted and inline', () => {
		const calls = media( true );
		const { made } = player( 'hls', PLAYLIST );
		const video = made.element;
		expect( video.tagName ).toBe( 'VIDEO' );
		expect( video.className ).toBe( 'wc-panel-stream' );
		expect( video.src ).toBe( PLAYLIST );
		expect( video.muted ).toBe( true );
		expect( video.hasAttribute( 'playsinline' ) ).toBe( true );
		expect( video.loop ).toBe( false );
		expect( calls.play ).toBe( 1 );
		made.close();
		expect( video.hasAttribute( 'src' ) ).toBe( false );
		expect( calls.load ).toBe( 1 );
	} );

	it( 'loops a looped item, and goes back to the start on restart', () => {
		media( true );
		const { made } = player( 'hls', PLAYLIST, { loop: true } );
		expect( made.element.loop ).toBe( true );
		made.element.currentTime = 30;
		made.restart();
		expect( made.element.currentTime ).toBe( 0 );
		made.close();
	} );

	it( 'starts, ends and fails on the video\'s events, and mutes on the word', () => {
		const calls = media( true );
		const { made, calls: said } = player( 'hls', PLAYLIST );
		made.element.dispatchEvent( new Event( 'playing' ) );
		expect( said.start ).toBe( 1 );
		made.mute( false );
		expect( made.element.muted ).toBe( false );
		made.pause();
		expect( calls.pause ).toBe( 1 );
		made.play();
		expect( calls.play ).toBe( 2 );
		made.element.dispatchEvent( new Event( 'ended' ) );
		expect( said.end ).toBe( 1 );
		expect( made.ended ).toBe( true );
		made.element.dispatchEvent( new Event( 'playing' ) );
		expect( made.ended ).toBe( false, 'Playing again, it is no longer at its end.' );
		expect( said.start ).toBe( 1 );
		made.element.dispatchEvent( new Event( 'error' ) );
		expect( said.fail ).toEqual( [ 'error' ] );
		made.close();
	} );

	it( 'goes through hls.js where the browser cannot play it, failing only on a fatal error', async () => {
		media( false );
		const Hls = fakeHls( true );
		const { made, calls } = player( 'hls', PLAYLIST, { window: { Hls } } );
		await Promise.resolve();
		await Promise.resolve();
		const engine = Hls.made[ 0 ];
		expect( engine.source ).toBe( PLAYLIST );
		expect( engine.video ).toBe( made.element );
		expect( made.element.hasAttribute( 'src' ) ).toBe( false );
		engine.handlers.hlsError( 'hlsError', { fatal: false } );
		expect( calls.fail ).toEqual( [] );
		engine.handlers.hlsError( 'hlsError', { fatal: true } );
		expect( calls.fail ).toEqual( [ 'error' ] );
		made.close();
		expect( engine.destroyed ).toBe( true );
	} );

	it( 'fails where hls.js cannot run or there is none to load', async () => {
		media( false );
		const refused = player( 'hls', PLAYLIST, { window: { Hls: fakeHls( false ) } } );
		await Promise.resolve();
		await Promise.resolve();
		expect( refused.calls.fail ).toEqual( [ 'unsupported' ] );
		refused.made.close();

		const none = player( 'hls', PLAYLIST );
		await Promise.resolve();
		await Promise.resolve();
		expect( none.calls.fail ).toEqual( [ 'unsupported' ] );
		none.made.close();
	} );

	it( 'loads hls.js from the site once, and asks again after a failed load', async () => {
		media( false );
		const first = player( 'hls', PLAYLIST, { hls: 'https://site.test/libs/js/hls-light-1.7.5.min.js' } );
		const second = player( 'hls', PLAYLIST, { hls: 'https://site.test/libs/js/hls-light-1.7.5.min.js', window: first.win } );
		const scripts = document.head.querySelectorAll( 'script' );
		expect( scripts ).toHaveLength( 1 );
		expect( scripts[ 0 ].src ).toBe( 'https://site.test/libs/js/hls-light-1.7.5.min.js' );
		expect( scripts[ 0 ].async ).toBe( true );
		const Hls = fakeHls( true );
		first.win.Hls = Hls;
		second.made.close();
		scripts[ 0 ].onload();
		await Promise.resolve();
		await Promise.resolve();
		expect( Hls.made ).toHaveLength( 1 );
		expect( Hls.made[ 0 ].video ).toBe( first.made.element );
		first.made.close();

		// A new page loads it again.
		stream.reset();
		const broken = player( 'hls', PLAYLIST, { hls: 'https://site.test/x.js' } );
		const tag = document.head.querySelectorAll( 'script' )[ 1 ];
		tag.onerror();
		await Promise.resolve();
		await Promise.resolve();
		expect( broken.calls.fail ).toEqual( [ 'unsupported' ] );
		broken.made.close();
		player( 'hls', PLAYLIST, { hls: 'https://site.test/x.js' } ).made.close();
		expect( document.head.querySelectorAll( 'script' ) ).toHaveLength( 3 );
	} );
} );

describe( 'a stream\'s volume (#1015)', () => {
	const commands = ( sent ) => sent.map( ( item ) => item.data.func + ( item.data.args.length ? ':' + item.data.args[ 0 ] : '' ) );

	it( 'unmutes YouTube at the volume it was opened with, and follows a new one', () => {
		const { made, sent, from } = player( 'youtube', YOUTUBE, { volume: 0.45 } );
		made.level( 0.3 );
		expect( sent ).toEqual( [], 'A volume asked for before the player answers waits for it.' );
		from( '{"event":"initialDelivery","info":{}}' );
		made.mute( false );
		expect( commands( sent ).slice( -3 ) ).toEqual( [ 'unMute', 'setVolume:30', 'playVideo' ] );
		const at = sent.length;
		made.level( 0.456 );
		expect( commands( sent.slice( at ) ) ).toEqual( [ 'unMute', 'setVolume:46' ] );
		const muted = sent.length;
		made.mute( true );
		made.level( 0.6 );
		expect( commands( sent.slice( muted ) ) ).toEqual( [ 'mute', 'playVideo', 'mute' ] );
		made.close();
	} );

	it( 'sets Vimeo\'s volume on its own scale, and only once unmuted', () => {
		const { made, sent, from } = player( 'vimeo', VIMEO, { volume: 0.45 } );
		from( { event: 'ready' }, 'https://player.vimeo.com' );
		made.mute( false );
		expect( sent.slice( -2 ).map( ( item ) => item.data ) ).toEqual( [ { method: 'setVolume', value: 0.45 }, { method: 'play' } ] );
		const at = sent.length;
		made.level( 0.2 );
		expect( sent.slice( at ).map( ( item ) => item.data ) ).toEqual( [ { method: 'setMuted', value: false }, { method: 'setVolume', value: 0.2 } ] );
		made.close();
	} );

	it( 'plays at full scale where it is given no volume, or one that is not', () => {
		[ undefined, 'loud', -0.1, 1.5 ].forEach( ( volume ) => {
			const { made, sent, from } = player( 'vimeo', VIMEO, { volume } );
			from( { event: 'ready' }, 'https://player.vimeo.com' );
			made.mute( false );
			expect( sent.slice( -2 )[ 0 ].data ).toEqual( { method: 'setVolume', value: 1 } );
			made.close();
		} );
		const { made, sent, from } = player( 'vimeo', VIMEO, { volume: 0 } );
		from( { event: 'ready' }, 'https://player.vimeo.com' );
		made.mute( false );
		expect( sent.slice( -2 )[ 0 ].data ).toEqual( { method: 'setVolume', value: 0 } );
		made.close();
	} );

	it( 'sets an HLS stream\'s element to its volume', () => {
		vi.spyOn( HTMLMediaElement.prototype, 'canPlayType' ).mockReturnValue( 'maybe' );
		vi.spyOn( HTMLMediaElement.prototype, 'play' ).mockReturnValue( Promise.resolve() );
		const { made } = player( 'hls', PLAYLIST, { volume: 0.45 } );
		expect( made.element.volume ).toBeCloseTo( 0.45 );
		made.level( 0.7 );
		expect( made.element.volume ).toBeCloseTo( 0.7 );
		made.level( 'loud' );
		expect( made.element.volume ).toBe( 1 );
		made.close();
	} );
} );

describe( 'the helpers at their edges (#802)', () => {
	it( 'takes an http origin, only at the start of the address', () => {
		expect( originOf( 'http://cdn.test/live.m3u8' ) ).toBe( 'http://cdn.test' );
		expect( originOf( 'see https://cdn.test/x' ) ).toBe( '' );
	} );

	it( 'reads a state only from the events that carry one', () => {
		expect( youtubeState( { event: 'onReady', info: { playerState: 1 } } ) ).toBe( null );
		expect( youtubeState( { event: 'onReady', info: null } ) ).toBe( null );
	} );

	it( 'opens an entry without a stream as a frame', () => {
		const made = open( { url: YOUTUBE }, { window: page(), document } );
		expect( made.element.tagName ).toBe( 'IFRAME' );
		expect( made.element.getAttribute( 'tabindex' ) ).toBe( '-1' );
		expect( made.element.getAttribute( 'title' ) ).toBe( '' );
		made.close();
	} );
} );

describe( 'a YouTube player at its edges (#802)', () => {
	const asked = ( sent, name ) => sent.filter( ( item ) => name === item.data.func ).map( ( item ) => item.data.args[ 0 ] );
	const plays = ( sent ) => asked( sent, 'playVideo' ).length;

	it( 'sends its commands as YouTube\'s command event', () => {
		const { made, sent, from } = player( 'youtube', YOUTUBE );
		from( '{"event":"initialDelivery","info":{}}' );
		expect( sent.filter( ( item ) => item.data.func ).every( ( item ) => 'command' === item.data.event ) ).toBe( true );
		made.close();
	} );

	it( 'runs without the content player\'s callbacks', () => {
		const win = page();
		const made = open( { url: YOUTUBE, stream: { provider: 'youtube' } }, { window: win, document } );
		document.body.appendChild( made.element );
		made.element.contentWindow.postMessage = () => {};
		const say = ( data ) => win.say( { source: made.element.contentWindow, origin: originOf( YOUTUBE ), data } );
		expect( () => {
			say( '{"event":"onStateChange","info":1}' );
			say( '{"event":"onStateChange","info":0}' );
			say( '{"event":"onError","info":150}' );
		} ).not.toThrow();
		expect( made.ended ).toBe( true );
		made.close();
		const hls = open( { url: PLAYLIST, stream: { provider: 'hls' } }, { window: page(), document } );
		expect( () => {
			hls.element.dispatchEvent( new Event( 'playing' ) );
			hls.element.dispatchEvent( new Event( 'ended' ) );
			hls.element.dispatchEvent( new Event( 'error' ) );
		} ).not.toThrow();
		hls.close();
	} );

	it( 'reads a message without info, and a state from no other event', () => {
		const { made, calls, from } = player( 'youtube', YOUTUBE, { playlist: true } );
		expect( () => from( '{"event":"onReady"}' ) ).not.toThrow();
		from( '{"event":"initialDelivery","info":{"playlist":["a","b","c"],"playlistIndex":0}}' );
		from( '{"event":"onStateChange","info":1}' );
		from( '{"event":"onStateChange","info":0}' );
		expect( calls.end ).toBe( 1, 'Its size was never delivered, so its first end is its last.' );
		made.close();
	} );

	it( 'kicks a player that answered but never said a state, and not one it reopened before it answered', () => {
		const ready = player( 'youtube', YOUTUBE );
		ready.from( '{"event":"initialDelivery","info":{}}' );
		vi.advanceTimersByTime( 2000 );
		expect( plays( ready.sent ) ).toBe( 2 );
		ready.made.close();

		const early = player( 'youtube', YOUTUBE, { playlist: true } );
		early.made.restart();
		expect( plays( early.sent ) ).toBe( 1 );
		vi.advanceTimersByTime( 2000 );
		expect( plays( early.sent ) ).toBe( 1, 'Not ready: no kick.' );
		early.made.close();
	} );

	it( 'kicks no playing player, and only on a stop, never while it buffers', () => {
		const { made, sent, from } = player( 'youtube', YOUTUBE );
		from( '{"event":"initialDelivery","info":{}}' );
		from( '{"event":"onStateChange","info":1}' );
		made.play();
		const after = plays( sent );
		vi.advanceTimersByTime( 2000 );
		expect( plays( sent ) ).toBe( after, 'Playing: the kick finds nothing to do.' );
		made.close();
		const buffering = player( 'youtube', YOUTUBE );
		buffering.from( '{"event":"initialDelivery","info":{}}' );
		buffering.from( '{"event":"onStateChange","info":1}' );
		const before = plays( buffering.sent );
		buffering.from( '{"event":"onStateChange","info":3}' );
		vi.advanceTimersByTime( 10000 );
		expect( plays( buffering.sent ) ).toBe( before, 'Buffering is not a stop.' );
		buffering.made.close();
	} );

	it( 'keeps its kicks on time while a stop is said again', () => {
		const { made, sent, from } = player( 'youtube', YOUTUBE );
		from( '{"event":"initialDelivery","info":{}}' );
		vi.advanceTimersByTime( 1500 );
		from( '{"event":"onStateChange","info":2}' );
		vi.advanceTimersByTime( 600 );
		expect( plays( sent ) ).toBe( 2 );
		made.close();
	} );

	it( 'kicks again after moving a playlist back to its start', () => {
		const { made, sent, from } = player( 'youtube', YOUTUBE, { playlist: true } );
		from( '{"event":"infoDelivery","info":{"playerState":1,"playlist":["a","b"],"playlistIndex":1}}' );
		from( '{"event":"infoDelivery","info":{"playerState":3}}' );
		made.restart();
		const after = plays( sent );
		vi.advanceTimersByTime( 2000 );
		expect( plays( sent ) ).toBe( after + 1 );
		made.close();
	} );

	it( 'takes turns only on a playlist with a turn it knows', () => {
		const videos = [];
		const single = player( 'youtube', YOUTUBE, { turn: 'whole', each: 1000, onVideo: ( index ) => videos.push( index ) } );
		single.from( '{"event":"onStateChange","info":1}' );
		vi.advanceTimersByTime( 5000 );
		expect( single.calls.end ).toBe( 0 );
		expect( videos ).toEqual( [] );
		single.made.close();
		const odd = player( 'youtube', YOUTUBE, { playlist: true, turn: 'some', each: 1000, onVideo: ( index ) => videos.push( index ) } );
		odd.from( '{"event":"infoDelivery","info":{"playerState":1,"playlist":["a","b"],"playlistIndex":0}}' );
		vi.advanceTimersByTime( 5000 );
		expect( odd.calls.end ).toBe( 0 );
		expect( asked( odd.sent, 'playVideoAt' ) ).toEqual( [] );
		expect( videos ).toEqual( [] );
		odd.made.close();
	} );

	it( 'starts from where the player is without a first video, and times a video only while it plays', () => {
		const videos = [];
		const { made, sent, from } = player( 'youtube', YOUTUBE, { playlist: true, turn: 'whole', each: 30000, first: 0, onVideo: ( index ) => videos.push( index ) } );
		from( '{"event":"infoDelivery","info":{"playerState":5,"playlist":["a","b","c"],"playlistIndex":1}}' );
		expect( asked( sent, 'playVideoAt' ) ).toEqual( [] );
		expect( videos ).toEqual( [] );
		from( '{"event":"onStateChange","info":1}' );
		from( '{"event":"infoDelivery","info":{"playerState":1,"playlistIndex":1}}' );
		expect( videos ).toEqual( [ 1 ], 'Said twice, timed once.' );
		made.close();
	} );

	it( 'times every video after the first one asked for', () => {
		const videos = [];
		const { made, sent, from } = player( 'youtube', YOUTUBE, { playlist: true, turn: 'whole', each: 30000, first: 1, onVideo: ( index ) => videos.push( index ) } );
		from( '{"event":"infoDelivery","info":{"playerState":1,"playlist":["a","b","c"],"playlistIndex":1}}' );
		expect( asked( sent, 'playVideoAt' ) ).toEqual( [], 'Already there.' );
		vi.advanceTimersByTime( 30000 );
		from( '{"event":"infoDelivery","info":{"playerState":1,"playlistIndex":2}}' );
		expect( videos ).toEqual( [ 1, 2 ] );
		made.close();
	} );

	it( 'waits for the first video past the last to be reached before timing one', () => {
		const videos = [];
		const { made, from } = player( 'youtube', YOUTUBE, { playlist: true, turn: 'one', each: 30000, first: 3, onVideo: ( index ) => videos.push( index ) } );
		from( '{"event":"infoDelivery","info":{"playerState":1,"playlist":["a","b","c"],"playlistIndex":1}}' );
		expect( videos ).toEqual( [] );
		from( '{"event":"infoDelivery","info":{"playerState":1,"playlistIndex":0}}' );
		expect( videos ).toEqual( [ 0 ] );
		made.close();
	} );

	it( 'waits for the playlist\'s size before aiming, and plays a single video for its turn', () => {
		const waiting = player( 'youtube', YOUTUBE, { playlist: true, turn: 'one', each: 30000, first: 2 } );
		waiting.from( '{"event":"infoDelivery","info":{"playerState":1,"playlistIndex":0}}' );
		waiting.from( '{"event":"infoDelivery","info":{"playlist":["a","b","c"]}}' );
		expect( asked( waiting.sent, 'playVideoAt' ) ).toEqual( [ 2 ] );
		waiting.made.close();
		const videos = [];
		const single = player( 'youtube', YOUTUBE, { playlist: true, turn: 'one', each: 30000, first: 2, onVideo: ( index ) => videos.push( index ) } );
		single.from( '{"event":"infoDelivery","info":{"playerState":1,"playlist":["a"],"playlistIndex":0}}' );
		expect( videos ).toEqual( [ 0 ] );
		single.made.close();
	} );

	it( 'keeps the index it knows when the player leaves it out', () => {
		const { made, sent, from } = player( 'youtube', YOUTUBE, { playlist: true, turn: 'whole', each: 30000 } );
		from( '{"event":"infoDelivery","info":{"playerState":1,"playlist":["a","b","c"],"playlistIndex":0}}' );
		from( '{"event":"infoDelivery","info":{"playlist":["a","b","c"]}}' );
		from( '{"event":"onStateChange","info":0}' );
		expect( asked( sent, 'playVideoAt' ) ).toEqual( [ 1 ] );
		made.close();
	} );

	it( 'drops a video\'s time when it moves on, ends early, plays on, or the player closes', () => {
		const moved = player( 'youtube', YOUTUBE, { playlist: true, turn: 'whole', each: 30000 } );
		moved.from( '{"event":"infoDelivery","info":{"playerState":1,"playlist":["a","b","c"],"playlistIndex":0}}' );
		vi.advanceTimersByTime( 10000 );
		moved.from( '{"event":"infoDelivery","info":{"playerState":1,"playlistIndex":1}}' );
		vi.advanceTimersByTime( 20000 );
		expect( asked( moved.sent, 'playVideoAt' ) ).toEqual( [], 'The first video\'s time went with it.' );
		moved.made.close();

		const early = player( 'youtube', YOUTUBE, { playlist: true, turn: 'whole', each: 30000 } );
		early.from( '{"event":"infoDelivery","info":{"playerState":1,"playlist":["a","b","c"],"playlistIndex":0}}' );
		vi.advanceTimersByTime( 10000 );
		early.from( '{"event":"onStateChange","info":0}' );
		vi.advanceTimersByTime( 20000 );
		expect( asked( early.sent, 'playVideoAt' ) ).toEqual( [ 1 ] );
		early.made.close();

		const again = player( 'youtube', YOUTUBE, { playlist: true, turn: 'whole', each: 30000 } );
		again.from( '{"event":"infoDelivery","info":{"playerState":1,"playlist":["a","b","c"],"playlistIndex":0}}' );
		vi.advanceTimersByTime( 10000 );
		again.made.play();
		vi.advanceTimersByTime( 20000 );
		expect( asked( again.sent, 'playVideoAt' ) ).toEqual( [], 'Played on: its whole time again.' );
		again.made.close();
	} );

	it( 'does not time a video with no time, nor one not yet playing when played on', () => {
		const none = player( 'youtube', YOUTUBE, { playlist: true, turn: 'whole', each: 0 } );
		none.from( '{"event":"infoDelivery","info":{"playerState":1,"playlist":["a","b","c"],"playlistIndex":0}}' );
		none.made.play();
		vi.advanceTimersByTime( 1000 );
		expect( asked( none.sent, 'playVideoAt' ) ).toEqual( [] );
		none.made.close();

		const waiting = player( 'youtube', YOUTUBE, { playlist: true, turn: 'whole', each: 30000 } );
		waiting.made.play();
		vi.advanceTimersByTime( 30000 );
		expect( waiting.calls.end ).toBe( 0 );
		waiting.made.close();

		const plain = player( 'youtube', YOUTUBE );
		plain.made.play();
		vi.advanceTimersByTime( 100 );
		expect( plain.calls.end ).toBe( 0 );
		plain.made.close();
	} );

	it( 'times the first video afresh after a restart', () => {
		const videos = [];
		const { made, calls, from } = player( 'youtube', YOUTUBE, { playlist: true, turn: 'one', each: 30000, onVideo: ( index ) => videos.push( index ) } );
		from( '{"event":"infoDelivery","info":{"playerState":1,"playlist":["a","b"],"playlistIndex":0}}' );
		vi.advanceTimersByTime( 20000 );
		made.restart();
		vi.advanceTimersByTime( 10000 );
		expect( calls.end ).toBe( 0, 'The old time went with the restart.' );
		from( '{"event":"infoDelivery","info":{"playerState":1,"playlistIndex":0}}' );
		expect( calls.end ).toBe( 0 );
		expect( videos ).toEqual( [ 0, 0 ] );
		made.close();
	} );

	it( 'keeps no timer it no longer needs: no kick twice, none paused or before it answers, none once it plays, fails or closes', () => {
		// The player's own timers: jsdom's navigation of a closed frame has its own.
		const live = new Set();
		const own = () => ( {
			setTimeout: ( fn, ms ) => {
				const id = setTimeout( () => {
					live.delete( id );
					fn();
				}, ms );
				live.add( id );
				return id;
			},
			clearTimeout: ( id ) => {
				live.delete( id );
				clearTimeout( id );
			},
			setInterval: ( fn, ms ) => {
				const id = setInterval( fn, ms );
				live.add( id );
				return id;
			},
			clearInterval: ( id ) => {
				live.delete( id );
				clearInterval( id );
			},
		} );
		const timers = () => live.size;
		const { made, from } = player( 'youtube', YOUTUBE, { playlist: true, turn: 'whole', each: 30000, window: own() } );
		made.play();
		expect( timers() ).toBe( 2, 'The start watch and the hello; no kick before the player answers.' );
		from( '{"event":"initialDelivery","info":{}}' );
		vi.advanceTimersByTime( 1000 );
		expect( timers() ).toBe( 2, 'The start watch and the kick: the hello stopped once it answered.' );
		made.play();
		expect( timers() ).toBe( 2, 'Insisting again replaces the kick.' );
		from( '{"event":"infoDelivery","info":{"playerState":1,"playlist":["a","b"],"playlistIndex":0}}' );
		expect( timers() ).toBe( 1, 'Playing: only the video\'s time is left.' );
		made.close();
		expect( timers() ).toBe( 0 );

		const kicking = player( 'youtube', YOUTUBE, { window: own() } );
		kicking.from( '{"event":"initialDelivery","info":{}}' );
		kicking.made.close();
		expect( timers() ).toBe( 0, 'Closed while it said hello and insisted: neither goes on.' );

		const paused = player( 'youtube', YOUTUBE, { window: own() } );
		paused.made.pause();
		paused.from( '{"event":"initialDelivery","info":{}}' );
		vi.advanceTimersByTime( 1000 );
		expect( timers() ).toBe( 1, 'Only the start watch: no kick for a paused player.' );
		paused.from( '{"event":"onError","info":150}' );
		expect( timers() ).toBe( 0, 'A failure stops the start watch.' );
		paused.made.close();

		const vimeo = player( 'vimeo', VIMEO, { window: own() } );
		vimeo.from( { event: 'ready' }, 'https://player.vimeo.com' );
		vimeo.made.play();
		expect( timers() ).toBe( 1, 'Vimeo is never kicked.' );
		vimeo.made.close();
		expect( timers() ).toBe( 0 );
	} );
} );

describe( 'a Vimeo player at its edges (#802)', () => {
	it( 'says nothing until it is ready, ignores an event it does not know, and restarts with setCurrentTime', () => {
		const { made, calls, sent, from } = player( 'vimeo', VIMEO );
		made.element.dispatchEvent( new Event( 'load' ) );
		vi.advanceTimersByTime( 3000 );
		expect( sent ).toEqual( [] );
		from( '{"event":"timeupdate"}' );
		expect( calls.fail ).toEqual( [] );
		made.restart();
		expect( sent[ 0 ].data ).toEqual( { method: 'setCurrentTime', value: 0 } );
		made.close();
	} );
} );

describe( 'an HLS stream at its edges (#802)', () => {
	function media( answer ) {
		const calls = { play: 0, pause: 0 };
		vi.spyOn( HTMLMediaElement.prototype, 'canPlayType' ).mockReturnValue( 'maybe' );
		vi.spyOn( HTMLMediaElement.prototype, 'play' ).mockImplementation( () => {
			calls.play++;
			return answer;
		} );
		vi.spyOn( HTMLMediaElement.prototype, 'pause' ).mockImplementation( () => calls.pause++ );
		vi.spyOn( HTMLMediaElement.prototype, 'load' ).mockImplementation( () => {} );
		return calls;
	}

	it( 'asks to play muted, by itself and inline', () => {
		media( undefined );
		const { made } = player( 'hls', PLAYLIST );
		expect( made.element.getAttribute( 'muted' ) ).toBe( '' );
		expect( made.element.autoplay ).toBe( true );
		expect( made.element.playsInline ).toBe( true );
		expect( made.element.getAttribute( 'playsinline' ) ).toBe( '' );
		made.close();
	} );

	it( 'catches a refused play, and needs no promise from play', () => {
		const going = { catch: vi.fn() };
		media( going );
		player( 'hls', PLAYLIST ).made.close();
		expect( going.catch ).toHaveBeenCalledWith( expect.any( Function ) );
		media( { catch: 'no' } );
		expect( () => player( 'hls', PLAYLIST ).made.close() ).not.toThrow();
	} );

	it( 'plays through hls.js once attached, and fails on an hls.js that cannot say whether it runs', async () => {
		const calls = media( undefined );
		HTMLMediaElement.prototype.canPlayType.mockReturnValue( '' );
		class Hls {
			static isSupported() {
				return true;
			}

			on() {}

			loadSource() {}

			attachMedia() {}

			destroy() {}
		}
		Hls.Events = { ERROR: 'hlsError' };
		const { made } = player( 'hls', PLAYLIST, { window: { Hls } } );
		await Promise.resolve();
		await Promise.resolve();
		expect( calls.play ).toBe( 1 );
		made.close();
		const odd = player( 'hls', PLAYLIST, { window: { Hls: {} } } );
		await Promise.resolve();
		await Promise.resolve();
		expect( odd.calls.fail ).toEqual( [ 'unsupported' ] );
		odd.made.close();
	} );

	it( 'restarts at no end and plays, closes once, pausing, and hears no end once closed', () => {
		const calls = media( undefined );
		const { made, calls: said } = player( 'hls', PLAYLIST );
		made.element.dispatchEvent( new Event( 'ended' ) );
		made.restart();
		expect( made.ended ).toBe( false );
		expect( calls.play ).toBe( 2 );
		made.close();
		made.close();
		expect( calls.pause ).toBe( 1 );
		made.element.dispatchEvent( new Event( 'ended' ) );
		expect( said.end ).toBe( 1 );
		expect( made.ended ).toBe( false );
	} );

	it( 'closes a video that cannot load', () => {
		media( undefined );
		const { made } = player( 'hls', PLAYLIST );
		made.element.load = undefined;
		expect( () => made.close() ).not.toThrow();
	} );
} );

describe( 'the stream\'s browser boot (#802)', () => {
	it( 'publishes itself on WaitCast, keeping what is already there', () => {
		const file = require.resolve( '../../assets/js/panel-stream.js' );
		const { readFileSync } = require( 'node:fs' );
		const { runInThisContext } = require( 'node:vm' );
		const device = {};
		window.WaitCast = { device };
		runInThisContext( readFileSync( file, 'utf8' ), { filename: file } );
		expect( window.WaitCast.device ).toBe( device );
		expect( window.WaitCast.stream.START_WAIT ).toBe( START_WAIT );
		delete window.WaitCast;
		runInThisContext( readFileSync( file, 'utf8' ), { filename: file } );
		expect( typeof window.WaitCast.stream.open ).toBe( 'function' );
		delete window.WaitCast;
	} );
} );
