import { describe, it, expect, afterEach, vi } from 'vitest';
import { createRequire } from 'node:module';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';
import path from 'node:path';

const require = createRequire( import.meta.url );
const Music = require( '../../assets/js/panel-music.js' );
const { create, fadeFor, PREPARE_AHEAD, MUSIC_FADE_STEP } = Music;

/** A player that records what is asked of it; `play()` answers `s.blocked`. */
function audioClass( s ) {
	return class FakeAudio extends EventTarget {
		constructor() {
			super();
			this.paused = true;
			this.duration = NaN;
			this.currentTime = 0;
			s.players.push( this );
		}

		play() {
			this.paused = false;
			return s.blocked ? Promise.reject( new Error( 'blocked' ) ) : Promise.resolve();
		}

		pause() {
			this.paused = true;
		}

		load() {
			this.loaded = ( this.loaded || 0 ) + 1;
		}

		removeAttribute( name ) {
			delete this[ name ];
		}
	};
}

/**
 * The music with what the content player would hand over; `s` holds what a
 * test changes.
 */
function mount( state ) {
	vi.useFakeTimers();
	document.body.innerHTML = '<div data-strip hidden><span data-waitcast-track="lead" hidden></span><span data-waitcast-track="name"></span></div>';
	const s = Object.assign( {
		manifest: { music: [ track( 1 ), track( 2 ), track( 3 ) ] },
		running: true,
		naming: { title: true, artist: true, album: false, lead: true },
		voiced: false,
		may: true,
		blocked: false,
		cached: {},
		players: [],
		url: ( entry ) => 'blob:' + entry.id,
	}, state || {} );
	const plays = { stop: vi.fn() };
	const env = {
		doc: document,
		win: Object.assign( Object.create( window ), { Audio: audioClass( s ), setTimeout: ( fn, ms ) => setTimeout( fn, ms ), setInterval: ( fn, ms ) => setInterval( fn, ms ), clearTimeout, clearInterval } ),
		timers: { music: null, fade: null },
		plays,
		random: () => 0,
		volume: 0.8,
		idleCheck: 30000,
		manifest: () => s.manifest,
		status: () => null,
		offline: () => false,
		running: () => s.running,
		naming: () => s.naming,
		playlist: () => document.querySelector( '[data-strip]' ),
		voiced: () => s.voiced,
		cached: () => s.cached,
		musicMay: () => s.may,
		playable: () => true,
		now: () => ( { day: '2026-05-20', time: '10:00' } ),
		clear: vi.fn( ( name ) => {
			clearTimeout( env.timers[ name ] );
			env.timers[ name ] = null;
		} ),
		source: vi.fn( ( entry ) => Promise.resolve( s.url( entry ) ) ),
		revoke: vi.fn(),
		amplify: vi.fn(),
		setLevel: vi.fn(),
		canLevel: () => true,
		counted: vi.fn(),
		soundButton: vi.fn(),
		keyOf: ( entry ) => ( s.keyOf ? s.keyOf( entry ) : 'k' + entry.id ),
		draw: vi.fn( ( list, round ) => ( { entry: list[ list.length - 1 ], round: round.concat( [ list[ list.length - 1 ] ] ) } ) ),
		byRule: ( list ) => list,
	};
	return { s, env, plays, music: create( env ), strip: () => document.querySelector( '[data-waitcast-track="name"]' ) };
}

function track( id ) {
	return { id, title: 'Song ' + id, artist: 'Band', album: 'Album' };
}

const settle = async () => {
	await Promise.resolve();
	await Promise.resolve();
	await Promise.resolve();
};

afterEach( () => {
	vi.useRealTimers();
	document.body.innerHTML = '';
} );

describe( 'a crossfade\'s length (#748)', () => {
	it( 'is a share of the track within bounds, and none for a short one', () => {
		expect( fadeFor( NaN ) ).toBe( 0 );
		expect( fadeFor( 19.9 ) ).toBe( 0 );
		expect( fadeFor( 20 ) ).toBe( 1000 );
		expect( fadeFor( 60 ) ).toBe( 3000 );
		expect( fadeFor( 300 ) ).toBe( 4000 );
	} );

	it( 'is what the content player exports', () => {
		const Content = require( '../../assets/js/panel-content.js' );
		expect( Content.fadeFor ).toBe( fadeFor );
		expect( Content.PREPARE_AHEAD ).toBe( PREPARE_AHEAD );
		expect( Content.MUSIC_FADE_STEP ).toBe( MUSIC_FADE_STEP );
	} );
} );

describe( 'the music (#34, #748)', () => {
	it( 'plays the tracks in order at the content\'s volume, naming each, and wraps around', async () => {
		const { music, env, strip, s } = mount();
		music.music();
		await settle();
		const audio = s.players[ 0 ];
		expect( audio.src ).toBe( 'blob:1' );
		expect( audio.paused ).toBe( false );
		expect( env.setLevel ).toHaveBeenCalledWith( audio, 0.8 );
		expect( env.amplify ).toHaveBeenCalledWith( audio, 'blob:1' );
		expect( strip().textContent ).toBe( 'Song 1 · Band' );
		expect( document.querySelector( '[data-strip]' ).hidden ).toBe( false );
		expect( document.querySelector( '[data-waitcast-track="lead"]' ).hidden ).toBe( false );
		expect( music.track().id ).toBe( 1 );

		for ( const next of [ 2, 3, 1 ] ) {
			audio.dispatchEvent( new Event( 'ended' ) );
			await settle();
			expect( audio.src ).toBe( 'blob:' + next );
		}
		expect( env.revoke ).toHaveBeenCalledWith( 'blob:1' );
	} );

	it( 'shuffles by its own rounds, and starts a new one once reset', async () => {
		const { music, env, s } = mount( { manifest: { music_order: 'random', music: [ track( 1 ), track( 2 ) ] } } );
		music.music();
		await settle();
		expect( env.draw ).toHaveBeenLastCalledWith( s.manifest.music, [], null, env.random );
		s.players[ 0 ].dispatchEvent( new Event( 'ended' ) );
		await settle();
		expect( env.draw.mock.calls[ 1 ][ 1 ] ).toEqual( [ track( 2 ) ] );
		expect( env.draw.mock.calls[ 1 ][ 2 ] ).toEqual( track( 2 ) );
		music.reset();
		music.music();
		await settle();
		expect( env.draw.mock.calls[ 2 ][ 1 ] ).toEqual( [] );
		expect( env.draw.mock.calls[ 2 ][ 2 ] ).toBeNull();
	} );

	it( 'counts a track once when it plays, and its time again when it resumes (#649)', async () => {
		const { music, env, plays, s } = mount();
		music.music();
		await settle();
		const audio = s.players[ 0 ];
		audio.dispatchEvent( new Event( 'playing' ) );
		audio.dispatchEvent( new Event( 'pause' ) );
		audio.dispatchEvent( new Event( 'playing' ) );
		expect( env.counted.mock.calls.map( ( call ) => call[ 2 ] ) ).toEqual( [ false, true ] );
		expect( plays.stop ).toHaveBeenCalledWith( 'music' );
	} );

	it( 'waits and looks again when no track plays now, or the player is not running', async () => {
		const { music, s, env } = mount( { manifest: { music: [] } } );
		music.music();
		expect( s.players ).toEqual( [] );
		expect( env.timers.music ).not.toBeNull();
		s.manifest = { music: [ track( 7 ) ] };
		vi.advanceTimersByTime( 30000 );
		await settle();
		expect( s.players[ 0 ].src ).toBe( 'blob:7' );
		s.running = false;
		env.source.mockClear();
		music.music();
		expect( env.source ).not.toHaveBeenCalled();
	} );

	it( 'forgets a file it could not read and looks again', async () => {
		const { music, s, env } = mount( { url: () => '', cached: { k1: true, k2: true } } );
		music.music();
		await settle();
		expect( s.cached ).toEqual( { k2: true } );
		expect( music.track() ).toBeNull();
		expect( env.timers.music ).not.toBeNull();
	} );

	it( 'names nothing for a track the device cannot play (#69)', async () => {
		const { music, s, strip } = mount();
		music.music();
		await settle();
		s.players[ 0 ].dispatchEvent( new Event( 'error' ) );
		expect( strip().textContent ).toBe( '' );
		expect( document.querySelector( '[data-strip]' ).hidden ).toBe( true );
	} );

	it( 'loads a track without sounding it while the music may not play, and plays it when asked', async () => {
		const { music, s } = mount( { may: false } );
		music.music();
		await settle();
		expect( s.players[ 0 ].paused ).toBe( true );
		music.play();
		expect( s.players[ 0 ].paused ).toBe( false );
		music.pause();
		expect( s.players[ 0 ].paused ).toBe( true );
	} );

	it( 'asks for a touch once where the browser blocks the sound, and plays after it', async () => {
		const { music, s, env } = mount( { blocked: true } );
		music.music();
		await settle();
		music.play();
		await settle();
		expect( env.soundButton ).toHaveBeenCalledTimes( 1 );
		expect( env.soundButton ).toHaveBeenCalledWith( true );
		s.blocked = false;
		s.players[ 0 ].pause();
		document.dispatchEvent( new Event( 'pointerdown' ) );
		expect( env.soundButton ).toHaveBeenLastCalledWith( false );
		expect( s.players[ 0 ].paused ).toBe( false );
	} );

	it( 'stops: lets the file go, names nothing, and says what it holds', async () => {
		const { music, s, env, plays, strip } = mount();
		music.music();
		await settle();
		expect( music.state() ).toEqual( { track: music.track(), fading: false, prepared: null } );
		music.stop();
		expect( s.players[ 0 ].paused ).toBe( true );
		// The file is let go, so the browser frees what it decoded.
		expect( s.players[ 0 ].src ).toBeUndefined();
		expect( s.players[ 0 ].loaded ).toBe( 1 );
		expect( env.revoke ).toHaveBeenCalledWith( 'blob:1' );
		expect( plays.stop ).toHaveBeenCalledWith( 'music' );
		expect( music.track() ).toBeNull();
		expect( strip().textContent ).toBe( '' );
		expect( music.state() ).toEqual( { track: null, fading: false, prepared: null } );
	} );

	it( 'names a track as far as the configuration says, and hides the name under a voiced item (#121, #677)', () => {
		const { music, s, strip } = mount( { naming: { title: true, artist: false, album: true, lead: false } } );
		expect( music.label( track( 4 ) ) ).toBe( 'Song 4 · Album' );
		s.voiced = true;
		music.name( 'Song 4' );
		expect( strip().textContent ).toBe( 'Song 4' );
		expect( document.querySelector( '[data-strip]' ).hidden ).toBe( true );
		expect( document.querySelector( '[data-waitcast-track="lead"]' ).hidden ).toBe( true );
	} );

	it( 'writes the whole strip where the layout has no slot, and nothing without a strip', () => {
		const { music } = mount();
		document.body.innerHTML = '<div data-strip hidden></div>';
		music.name( 'Song 5' );
		expect( document.querySelector( '[data-strip]' ).textContent ).toBe( 'Song 5' );
		document.body.innerHTML = '';
		expect( () => music.name( 'Song 6' ) ).not.toThrow();
	} );
} );

describe( 'in the browser (#748)', () => {
	it( 'is `WaitCast.music`, beside what was there', () => {
		const file = path.resolve( __dirname, '../../assets/js/panel-music.js' );
		const sandbox = { window: { WaitCast: { other: 1 } } };
		vm.runInNewContext( readFileSync( file, 'utf8' ), sandbox, { filename: file } );
		expect( sandbox.window.WaitCast.other ).toBe( 1 );
		expect( Object.keys( sandbox.window.WaitCast.music ) ).toEqual( [ 'create', 'fadeFor', 'PREPARE_AHEAD', 'MUSIC_FADE_STEP' ] );
	} );
} );

describe( 'a new volume (#1015)', () => {
	it( 'sets the track playing to it, and the next track plays at it', async () => {
		const { music, s, env } = mount();
		music.volume( 0.3 );
		expect( env.setLevel ).not.toHaveBeenCalled();
		music.music();
		await settle();
		expect( env.setLevel ).toHaveBeenLastCalledWith( s.players[ 0 ], 0.3 );
		music.volume( 0.5 );
		expect( env.setLevel ).toHaveBeenLastCalledWith( s.players[ 0 ], 0.5 );
	} );
} );

describe( 'the music at its edges (#802)', () => {
	it( 'makes a player that loads ahead, and plays nothing after a stop', async () => {
		const { music, s } = mount();
		music.music();
		await settle();
		expect( s.players[ 0 ].preload ).toBe( 'auto' );
		music.stop();
		music.play();
		expect( s.players[ 0 ].paused ).toBe( true );
	} );

	it( 'reads a manifest without music as nothing to play, and waits', () => {
		const { music, s, env } = mount( { manifest: {} } );
		music.music();
		expect( s.players ).toEqual( [] );
		expect( env.clear ).toHaveBeenCalledWith( 'music' );
		expect( env.timers.music ).not.toBeNull();
	} );

	it( 'stops the track playing when nothing is left to play', async () => {
		const { music, s, env, strip } = mount();
		music.music();
		await settle();
		s.manifest = { music: [] };
		s.players[ 0 ].dispatchEvent( new Event( 'ended' ) );
		await settle();
		expect( strip().textContent ).toBe( '' );
		expect( env.revoke ).toHaveBeenCalledWith( 'blob:1' );
		expect( music.track() ).toBeNull();
	} );

	it( 'starts each shuffle afresh after playing in order', async () => {
		const { music, env, s } = mount( { manifest: { music_order: 'random', music: [ track( 1 ), track( 2 ) ] } } );
		music.music();
		await settle();
		s.manifest = { music: [ track( 1 ), track( 2 ) ] };
		s.players[ 0 ].dispatchEvent( new Event( 'ended' ) );
		await settle();
		s.manifest = { music_order: 'random', music: [ track( 1 ), track( 2 ) ] };
		s.players[ 0 ].dispatchEvent( new Event( 'ended' ) );
		await settle();
		const call = env.draw.mock.calls[ 1 ];
		expect( call[ 1 ] ).toEqual( [], 'Played in order: the round starts again.' );
		expect( call[ 2 ] ).toEqual( track( 2 ), 'The last of the shuffle is still the last drawn.' );
	} );

	it( 'keeps only the file of the last track asked for', async () => {
		const { music, s, env } = mount();
		const answers = [];
		env.source.mockImplementation( ( entry ) => new Promise( ( resolve ) => answers.push( () => resolve( 'blob:' + entry.id ) ) ) );
		music.music();
		music.music();
		answers[ 1 ]();
		await settle();
		answers[ 0 ]();
		await settle();
		expect( s.players[ 0 ].src ).toBe( 'blob:2', 'The second ask, for the track after the first.' );
		expect( env.revoke ).toHaveBeenCalledWith( 'blob:1' );
		expect( s.players ).toHaveLength( 1 );
	} );

	it( 'needs no promise from play, and asks for a touch again where a later play is blocked', async () => {
		const { music, s, env } = mount();
		s.players.length = 0;
		music.music();
		await settle();
		s.players[ 0 ].play = () => undefined;
		expect( () => music.play() ).not.toThrow();
		s.players[ 0 ].play = () => ( { catch: 'no' } );
		expect( () => music.play() ).not.toThrow();
		delete s.players[ 0 ].play;
		s.blocked = true;
		music.play();
		await settle();
		document.dispatchEvent( new Event( 'pointerdown' ) );
		await settle();
		expect( env.soundButton.mock.calls ).toEqual( [ [ true ], [ false ], [ true ] ], 'Blocked again after the touch: asked again.' );
		s.blocked = false;
		s.may = false;
		s.players[ 0 ].pause();
		document.dispatchEvent( new Event( 'pointerdown' ) );
		expect( s.players[ 0 ].paused ).toBe( true, 'Touched while the music may not play: nothing plays.' );
		document.dispatchEvent( new Event( 'pointerdown' ) );
		expect( env.soundButton ).toHaveBeenCalledTimes( 4 );
	} );
} );

describe( 'whether a player\'s volume can be set (#802)', () => {
	function element( settable, volume ) {
		let level = volume;
		return {
			get volume() {
				return level;
			},
			set volume( value ) {
				if ( settable ) {
					level = value;
				}
			},
		};
	}

	it( 'asks the first element only, and puts back the volume it had', () => {
		const { music } = mount();
		const first = element( true, 0.3 );
		expect( music.volumeSettable( first ) ).toBe( true );
		expect( first.volume ).toBe( 0.3 );
		const second = element( false, 0.7 );
		expect( music.volumeSettable( second ) ).toBe( true );
		expect( second.volume ).toBe( 0.7 );
	} );

	it( 'puts back a volume in range, and full volume for anything else', () => {
		[ [ 0, 0 ], [ 1, 1 ], [ -0.1, 1 ], [ 1.1, 1 ], [ '0.5', 1 ], [ undefined, 1 ] ].forEach( ( [ was, back ] ) => {
			const { music } = mount();
			const el = element( true, was );
			music.volumeSettable( el );
			expect( el.volume ).toBe( back, String( was ) );
		} );
	} );

	it( 'says no where the element keeps its volume', () => {
		const { music } = mount();
		expect( music.volumeSettable( element( false, 1 ) ) ).toBe( false );
	} );
} );

describe( 'the next track and the crossfade (#802)', () => {
	/** A minute-long first track, at `at` seconds. */
	async function playing( state ) {
		const mounted = mount( state );
		mounted.music.music();
		await settle();
		return mounted;
	}

	async function at( mounted, seconds, duration = 60, player = mounted.s.players[ 0 ] ) {
		player.duration = duration;
		player.currentTime = seconds;
		player.dispatchEvent( new Event( 'timeupdate' ) );
		await settle();
	}

	it( 'loads the next track 30 seconds before the end, once', async () => {
		const m = await playing();
		m.env.source.mockClear();
		await at( m, 29 );
		expect( m.env.source ).not.toHaveBeenCalled();
		await at( m, 30 );
		await at( m, 31 );
		expect( m.env.source ).toHaveBeenCalledTimes( 1 );
		expect( m.env.source ).toHaveBeenCalledWith( track( 2 ) );
		expect( m.music.state().prepared ).toBe( 2 );
		expect( m.s.players[ 1 ].src ).toBe( 'blob:2' );
		expect( m.env.amplify ).toHaveBeenCalledWith( m.s.players[ 1 ], 'blob:2' );
	} );

	it( 'asks for the next file once while the first answer is on its way', async () => {
		const m = await playing();
		m.env.source.mockClear();
		m.env.source.mockImplementation( () => new Promise( () => {} ) );
		await at( m, 40 );
		await at( m, 41 );
		expect( m.env.source ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'loads nothing for a track of no length, or with nothing left to play', async () => {
		const m = await playing();
		m.env.source.mockClear();
		await at( m, 0, 0 );
		expect( m.env.source ).not.toHaveBeenCalled();
		m.s.manifest = { music: [] };
		await at( m, 50 );
		expect( m.env.source ).not.toHaveBeenCalled();
	} );

	it( 'lets go of a next file that came after the track stopped, or that did not come', async () => {
		const m = await playing();
		let answer;
		m.env.source.mockImplementation( () => new Promise( ( resolve ) => {
			answer = resolve;
		} ) );
		await at( m, 40 );
		m.music.stop();
		answer( 'blob:late' );
		await settle();
		expect( m.env.revoke ).toHaveBeenCalledWith( 'blob:late' );
		expect( m.music.state().prepared ).toBeNull();
	} );

	it( 'crossfades into the next track over its last seconds, and lets the old one go', async () => {
		const m = await playing();
		await at( m, 40 );
		const [ old, next ] = m.s.players;
		await at( m, 56 );
		expect( m.music.state().fading ).toBe( false, 'Four seconds left: more than the three-second fade.' );
		await at( m, 57 );
		expect( m.music.state() ).toMatchObject( { fading: true, prepared: null } );
		expect( m.music.track().id ).toBe( 2 );
		expect( m.env.setLevel ).toHaveBeenCalledWith( next, 0 );
		expect( next.paused ).toBe( false );
		m.env.setLevel.mockClear();
		vi.advanceTimersByTime( 1500 );
		const levels = m.env.setLevel.mock.calls.filter( ( call ) => call[ 0 ] === next ).map( ( call ) => call[ 1 ] );
		expect( levels.length ).toBeGreaterThan( 5 );
		expect( levels[ levels.length - 1 ] ).toBeCloseTo( 0.8 * Math.sin( 0.5 * Math.PI / 2 ), 1 );
		// Events of the player on its way out are not the music's.
		old.dispatchEvent( new Event( 'playing' ) );
		old.dispatchEvent( new Event( 'pause' ) );
		expect( m.env.counted ).not.toHaveBeenCalled();
		expect( m.plays.stop ).not.toHaveBeenCalled();
		vi.advanceTimersByTime( 1500 );
		expect( m.music.state().fading ).toBe( false );
		expect( old.paused ).toBe( true );
		expect( old.src ).toBeUndefined();
		expect( m.env.revoke ).toHaveBeenCalledWith( 'blob:1' );
		expect( m.env.setLevel ).toHaveBeenCalledWith( old, 0.8 );
		expect( m.env.setLevel ).toHaveBeenLastCalledWith( next, 0.8 );
		expect( m.env.timers.fade ).toBeNull();
	} );

	it( 'does not fade a short track, or a track the music may not sound', async () => {
		const m = await playing();
		await at( m, 0, 10 );
		await at( m, 10, 10 );
		expect( m.music.state().fading ).toBe( false );
		expect( m.music.state().prepared ).toBe( 2 );
	} );

	it( 'loads nothing more during a crossfade, and ends it when the new track ends or stops', async () => {
		const m = await playing();
		await at( m, 40 );
		await at( m, 58 );
		const [ old, next ] = m.s.players;
		m.env.source.mockClear();
		await at( m, 59, 60, next );
		expect( m.env.source ).not.toHaveBeenCalled();
		next.dispatchEvent( new Event( 'ended' ) );
		await settle();
		expect( old.paused ).toBe( true, 'The fade was finished before the next track.' );
		expect( old.src ).toBeUndefined();

		const n = await playing();
		await at( n, 40 );
		await at( n, 58 );
		n.music.stop();
		expect( n.s.players[ 0 ].src ).toBeUndefined();
		expect( n.env.timers.fade ).toBeNull();
	} );

	it( 'switches to the loaded track at the end without a fade, at the volume, playing only where it may', async () => {
		const m = await playing();
		await at( m, 40 );
		const next = m.s.players[ 1 ];
		m.s.may = false;
		m.s.players[ 0 ].dispatchEvent( new Event( 'ended' ) );
		await settle();
		expect( m.music.track().id ).toBe( 2 );
		expect( m.env.setLevel ).toHaveBeenLastCalledWith( next, 0.8 );
		expect( next.paused ).toBe( true );
	} );

	it( 'keeps a shuffle\'s round across a crossfade', async () => {
		const m = await playing( { manifest: { music_order: 'random', music: [ track( 1 ), track( 2 ), track( 3 ) ] } } );
		await at( m, 40 );
		await at( m, 58 );
		m.s.players[ 1 ].dispatchEvent( new Event( 'ended' ) );
		await settle();
		expect( m.env.draw.mock.calls[ 2 ][ 1 ] ).toEqual( [ track( 3 ), track( 3 ) ] );
	} );

	it( 'drops a loaded track that is no longer in the list, by its id or its file', async () => {
		const keyOf = ( entry ) => entry.file || 'k' + entry.id;
		const m = await playing( { keyOf } );
		await at( m, 40 );
		m.s.manifest = { music: [ track( 1 ), Object.assign( track( 2 ), { file: 'new' } ), track( 3 ) ] };
		await at( m, 58 );
		expect( m.music.state() ).toMatchObject( { fading: false, prepared: null } );
		expect( m.env.revoke ).toHaveBeenCalledWith( 'blob:2' );

		const n = await playing( { keyOf } );
		await at( n, 40 );
		n.s.manifest = { music: [ track( 1 ), Object.assign( track( 9 ), { file: 'k2' } ) ] };
		await at( n, 58 );
		expect( n.music.state().prepared ).toBeNull();
		expect( n.music.track().id ).toBe( 1, 'Another track with the same file is not the one loaded.' );
	} );

	it( 'loads ahead for the track after one whose loaded next was dropped', async () => {
		const m = await playing();
		await at( m, 40 );
		m.s.manifest = { music: [ track( 1 ), track( 3 ) ] };
		m.s.players[ 0 ].dispatchEvent( new Event( 'ended' ) );
		await settle();
		expect( m.music.track().id ).toBe( 3 );
		m.env.source.mockClear();
		await at( m, 40 );
		expect( m.env.source ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'lets go of a next file that came after the track moved on', async () => {
		const m = await playing();
		let answer;
		m.env.source.mockImplementationOnce( () => new Promise( ( resolve ) => {
			answer = resolve;
		} ) );
		await at( m, 40 );
		m.s.players[ 0 ].dispatchEvent( new Event( 'ended' ) );
		await settle();
		expect( m.music.track().id ).toBe( 2 );
		answer( 'blob:late' );
		await settle();
		expect( m.env.revoke ).toHaveBeenCalledWith( 'blob:late' );
		expect( m.music.state().prepared ).toBeNull();
	} );

	it( 'drops a loaded track its player cannot play, and lets it go on a stop', async () => {
		const m = await playing();
		await at( m, 40 );
		m.s.players[ 1 ].dispatchEvent( new Event( 'error' ) );
		expect( m.music.state().prepared ).toBeNull();
		expect( m.env.revoke ).toHaveBeenCalledWith( 'blob:2' );

		const n = await playing();
		await at( n, 40 );
		n.music.stop();
		expect( n.env.revoke ).toHaveBeenCalledWith( 'blob:2' );
		expect( n.s.players[ 1 ].src ).toBeUndefined();
	} );

	it( 'counts each crossfaded track as new', async () => {
		const m = await playing();
		await at( m, 40 );
		await at( m, 58 );
		vi.advanceTimersByTime( 3000 );
		const second = m.s.players[ 1 ];
		second.dispatchEvent( new Event( 'playing' ) );
		await at( m, 40, 60, second );
		await at( m, 58, 60, second );
		vi.advanceTimersByTime( 3000 );
		m.s.players[ 0 ].dispatchEvent( new Event( 'playing' ) );
		expect( m.env.counted.mock.calls.map( ( call ) => [ call[ 0 ].id, call[ 2 ] ] ) ).toEqual( [ [ 2, false ], [ 3, false ] ] );
	} );
} );

describe( 'in a browser without window (#802)', () => {
	it( 'is published on the global object', () => {
		const file = path.resolve( __dirname, '../../assets/js/panel-music.js' );
		const sandbox = {};
		vm.runInNewContext( readFileSync( file, 'utf8' ), sandbox, { filename: file } );
		expect( typeof sandbox.WaitCast.music.create ).toBe( 'function' );
	} );
} );
