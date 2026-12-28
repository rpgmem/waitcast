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
		keyOf: ( entry ) => 'k' + entry.id,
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
