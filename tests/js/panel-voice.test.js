import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest';
import { createRequire } from 'node:module';
import { readFileSync } from 'node:fs';
import { runInThisContext } from 'node:vm';

const require = createRequire( import.meta.url );
const { lastHour, LAST_HOUR } = require( '../../assets/js/device.js' );
const path = require.resolve( '../../assets/js/panel-voice.js' );
const { createVoice, phrase, repeats, volume, CHIME_VOLUME, REPEAT_MAX, REPEAT_GAP, CHIME_LENGTH, CHIME_TIMEOUT, CHIME_PEAK, RESUME_WAIT, EMERGENCY_EVERY, TEST_LEVEL, WAKE_NOTES, WAKE_PEAK, WAKE_LENGTH } = require( path );

const tones = require( '../../assets/js/alert-tones.js' );

const PHRASES = { desk: 'Senha {{ticket}}, {{counter}}', alone: 'Senha {{ticket}}' };
const CALL = { key: '7-100', code: 'A023', counter: 'Guichê 2', service: 'Matrícula', name: null, repeat: 0 };

/** A Web Audio context that records the tones it is asked to play. */
function audioContext( state ) {
	const ctx = {
		state: state || 'running',
		currentTime: 0,
		destination: {},
		tones: [],
		resume: vi.fn( () => {
			ctx.state = ctx.unlockable ? 'running' : ctx.state;
			return Promise.resolve();
		} ),
		createOscillator: () => {
			const oscillator = {
				frequency: {},
				connect: () => {},
				start: () => ctx.tones.push( oscillator.frequency.value ),
				stop: () => {},
			};
			return oscillator;
		},
		peaks: [],
		createGain: () => ( {
			gain: { setValueAtTime: () => {}, exponentialRampToValueAtTime: ( value ) => ctx.peaks.push( value ) },
			connect: () => {},
		} ),
	};
	return ctx;
}

/** Site PWA's speak(), answering as the test says. */
function sitePwa( answer ) {
	return {
		api: 1,
		speak: vi.fn( () => Promise.resolve( answer || { ok: true, value: { name: 'Luciana', lang: 'pt-BR' } } ) ),
	};
}

function setup( options ) {
	const opts = options || {};
	const ctx = opts.ctx === null ? null : opts.ctx || audioContext();
	window.AudioContext = ctx ? function () {
		return ctx;
	} : undefined;
	window.webkitAudioContext = undefined;
	window.SitePwa = 'site' in opts ? opts.site : sitePwa();
	const voice = createVoice( { window, tones: opts.tones, config: Object.assign( { phrases: PHRASES, chime: '' }, opts.config || {} ) } );
	return { voice, ctx, site: window.SitePwa };
}

beforeEach( () => {
	document.body.innerHTML = '<button type="button" data-wc-panel="sound" hidden>Tap</button>';
	vi.useFakeTimers();
} );

afterEach( () => {
	vi.useRealTimers();
	delete window.SitePwa;
	delete window.AudioContext;
	delete window.Audio;
} );

const button = () => document.querySelector( '[data-wc-panel="sound"]' );

describe( 'phrase and repeats', () => {
	it( 'names the sector first, or where the phrase places it, never by its code (#589)', () => {
		const call = { code: 'RH 012', voiced: '012', counter: 'Guichê 3', sector: 'Recursos Humanos' };
		expect( phrase( PHRASES, call ) ).toBe( 'Recursos Humanos, Senha 0 1 2, Guichê 3' );
		expect( phrase( PHRASES, Object.assign( {}, call, { counter: '' } ) ) ).toBe( 'Recursos Humanos, Senha 0 1 2', 'The phrase without a desk too.' );
		expect( phrase( { desk: 'Senha {{ticket}}, {{ sector }}, {{counter}}' }, call ) ).toBe( 'Senha 0 1 2, Recursos Humanos, Guichê 3', 'Where the token stands, once.' );
		expect( phrase( { desk: '{{ticket}} {{counter}}' }, Object.assign( {}, call, { sector: '' } ) ) ).toBe( '0 1 2 Guichê 3', 'No sector, nothing added.' );
		expect( phrase( { desk: '{{sector}} {{ticket}}' }, Object.assign( {}, call, { sector: '' } ) ) ).toBe( '0 1 2', 'An empty token leaves no gap.' );
	} );

	it( 'fills the phrase with a desk, or the one without', () => {
		expect( phrase( PHRASES, CALL ) ).toBe( 'Senha A 0 2 3, Guichê 2' );
		expect( phrase( PHRASES, { code: 'P003', counter: '' } ) ).toBe( 'Senha P 0 0 3' );
		expect( phrase( { desk: '{{ticket}} {{service}} {{nope}}  ' }, CALL ) ).toBe( 'A 0 2 3 Matrícula' );
		expect( phrase( {}, { code: 'A1' } ) ).toBe( 'A 1' );
	} );

	it( 'never says the sector code (#569)', () => {
		expect( phrase( PHRASES, { code: 'RH 012', voiced: '012', counter: 'Guichê 2' } ) ).toBe( 'Senha 0 1 2, Guichê 2' );
		expect( phrase( PHRASES, { code: 'RH 012', voiced: '', counter: '' } ) ).toBe( 'Senha R H 0 1 2' );
	} );

	it( 'spells a two-letter code one character at a time (#504)', () => {
		expect( phrase( PHRASES, { code: 'SA001', counter: '' } ) ).toBe( 'Senha S A 0 0 1' );
	} );

	it( 'holds the repeats to 0…REPEAT_MAX', () => {
		expect( repeats( undefined ) ).toBe( 0 );
		expect( repeats( '1' ) ).toBe( 1 );
		expect( repeats( 9 ) ).toBe( REPEAT_MAX );
		expect( repeats( -3 ) ).toBe( 0 );
		expect( repeats( 'x' ) ).toBe( 0 );
	} );
} );

describe( 'the voice (#30)', () => {
	it( 'plays the chime, then says the call', async () => {
		const { voice, ctx, site } = setup();
		const done = voice.announce( CALL );
		await vi.advanceTimersByTimeAsync( 0 );
		expect( ctx.tones ).toEqual( [ 880, 659.25 ] );
		// At the chime volume, the default when the page names none (#283), and the two overlapping notes never sum past 1 (#268).
		expect( ctx.peaks.filter( ( value ) => value > 0.01 ) ).toEqual( [ CHIME_PEAK * CHIME_VOLUME, CHIME_PEAK * CHIME_VOLUME ] );
		expect( CHIME_PEAK ).toBeGreaterThanOrEqual( 0.9 );
		expect( CHIME_PEAK * ( 1 + Math.pow( 0.0001 / CHIME_PEAK, 0.3 / 0.78 ) ) ).toBeLessThanOrEqual( 1 );
		expect( site.speak ).not.toHaveBeenCalled();

		await vi.advanceTimersByTimeAsync( CHIME_LENGTH );
		await done;
		expect( site.speak ).toHaveBeenCalledWith( 'Senha A 0 2 3, Guichê 2', { interrupt: true, volume: 1 } );
		expect( button().hidden ).toBe( true );
	} );

	it( 'plays the chime at the page\'s chime volume and says the call at full volume (#283, #320)', async () => {
		const { voice, ctx, site } = setup( { config: { volume: 0.6 } } );
		const done = voice.announce( CALL );
		await vi.advanceTimersByTimeAsync( CHIME_LENGTH );
		await done;
		expect( ctx.peaks.filter( ( value ) => value > 0.01 ) ).toEqual( [ CHIME_PEAK * 0.6, CHIME_PEAK * 0.6 ] );
		expect( site.speak ).toHaveBeenCalledWith( 'Senha A 0 2 3, Guichê 2', { interrupt: true, volume: 1 } );
	} );

	it( 'reads a volume only within 0–1, the default otherwise (#283)', () => {
		expect( volume( 0.5 ) ).toBe( 0.5 );
		expect( volume( '0.7' ) ).toBe( 0.7 );
		expect( volume( 1 ) ).toBe( 1 );
		expect( volume( 0 ) ).toBe( CHIME_VOLUME );
		expect( volume( 2 ) ).toBe( CHIME_VOLUME );
		expect( volume( undefined ) ).toBe( CHIME_VOLUME );
		expect( volume( 'x' ) ).toBe( CHIME_VOLUME );
	} );

	it( 'repeats as the call says, REPEAT_GAP apart', async () => {
		const { voice, site } = setup();
		const done = voice.announce( Object.assign( {}, CALL, { repeat: 2 } ) );
		await vi.advanceTimersByTimeAsync( CHIME_LENGTH );
		expect( site.speak ).toHaveBeenCalledTimes( 1 );
		await vi.advanceTimersByTimeAsync( REPEAT_GAP + CHIME_LENGTH );
		expect( site.speak ).toHaveBeenCalledTimes( 2 );
		await vi.advanceTimersByTimeAsync( REPEAT_GAP + CHIME_LENGTH );
		await done;
		expect( site.speak ).toHaveBeenCalledTimes( 3 );
	} );

	it( 'drops what is left of a call when a newer one comes', async () => {
		const { voice, site } = setup();
		voice.announce( Object.assign( {}, CALL, { repeat: 2 } ) );
		await vi.advanceTimersByTimeAsync( CHIME_LENGTH );
		voice.announce( { code: 'A024', counter: 'Guichê 1' } );
		await vi.advanceTimersByTimeAsync( 5 * ( REPEAT_GAP + CHIME_LENGTH ) );
		expect( site.speak.mock.calls.map( ( call ) => call[ 0 ] ) ).toEqual( [ 'Senha A 0 2 3, Guichê 2', 'Senha A 0 2 4, Guichê 1' ] );
	} );

	it( 'stops while offline, and speaks again once back', async () => {
		const { voice, site } = setup();
		voice.announce( Object.assign( {}, CALL, { repeat: 2 } ) );
		await vi.advanceTimersByTimeAsync( CHIME_LENGTH );
		voice.offline( true );
		await vi.advanceTimersByTimeAsync( 5 * ( REPEAT_GAP + CHIME_LENGTH ) );
		expect( site.speak ).toHaveBeenCalledTimes( 1 );

		await voice.announce( CALL );
		expect( site.speak ).toHaveBeenCalledTimes( 1 );

		voice.offline( false );
		const done = voice.announce( CALL );
		await vi.advanceTimersByTimeAsync( CHIME_LENGTH );
		await done;
		expect( site.speak ).toHaveBeenCalledTimes( 2 );
	} );

	it( 'says when it speaks, for the music to pause around the call', async () => {
		const heard = [];
		const listener = ( event ) => heard.push( event.detail );
		document.addEventListener( 'waitcast:speaking', listener );
		const { voice } = setup();
		const done = voice.announce( CALL );
		expect( heard ).toEqual( [ true ] );
		await vi.advanceTimersByTimeAsync( CHIME_LENGTH );
		await done;
		expect( heard ).toEqual( [ true, false ] );

		// A newer call takes over: only its end says false.
		voice.announce( Object.assign( {}, CALL, { repeat: 2 } ) );
		await vi.advanceTimersByTimeAsync( CHIME_LENGTH );
		const second = voice.announce( CALL );
		await vi.advanceTimersByTimeAsync( CHIME_LENGTH );
		await second;
		expect( heard ).toEqual( [ true, false, true, true, false ] );

		// Going offline ends it too.
		voice.announce( Object.assign( {}, CALL, { repeat: 2 } ) );
		voice.offline( true );
		expect( heard.slice( -2 ) ).toEqual( [ true, false ] );
		document.removeEventListener( 'waitcast:speaking', listener );
	} );

	it( 'still chimes on a device with no voice or no device library', async () => {
		const unsupported = setup( { site: sitePwa( { ok: false, error: 'unsupported' } ) } );
		const first = unsupported.voice.announce( CALL );
		await vi.advanceTimersByTimeAsync( CHIME_LENGTH );
		await first;
		expect( unsupported.ctx.tones ).toHaveLength( 2 );
		expect( button().hidden ).toBe( true );

		const bare = setup( { site: undefined } );
		const second = bare.voice.announce( CALL );
		await vi.advanceTimersByTimeAsync( CHIME_LENGTH );
		await second;
		expect( bare.ctx.tones ).toHaveLength( 2 );

		const silent = setup( { ctx: null, site: sitePwa() } );
		await silent.voice.announce( CALL );
		expect( silent.site.speak ).toHaveBeenCalledTimes( 1 );

		const failing = setup( { site: { api: 1, speak: () => Promise.reject( new Error( 'x' ) ) } } );
		const third = failing.voice.announce( CALL );
		await vi.advanceTimersByTimeAsync( CHIME_LENGTH );
		await third;
		expect( button().hidden ).toBe( true );
	} );

	it( 'counts the calls the voice could not say for the health report, never a refusal or a cut (#602)', async () => {
		const answers = [ { ok: false, error: 'failed' }, { ok: false, error: 'denied' }, { ok: false, error: 'cancelled' }, { ok: false, error: 'unsupported' }, { ok: true } ];
		const site = { api: 1, speak: vi.fn( () => Promise.resolve( answers.shift() ) ) };
		const { voice } = setup( { site } );
		expect( voice.health() ).toEqual( { voice_failures: 0 } );
		for ( let i = 0; i < 5; i++ ) {
			const done = voice.announce( Object.assign( {}, CALL, { key: 'k' + i } ) );
			await vi.advanceTimersByTimeAsync( CHIME_LENGTH );
			await done;
		}
		expect( site.speak ).toHaveBeenCalledTimes( 5 );
		await vi.advanceTimersByTimeAsync( 9000 );
		expect( voice.health() ).toEqual( { voice_failures: 1, voice_failure_ago: 9 + Math.round( 4 * CHIME_LENGTH / 1000 ) } );

		// A throw counts too; each leaves an hour after it.
		site.speak.mockImplementation( () => Promise.reject( new Error( 'x' ) ) );
		const thrown = voice.announce( Object.assign( {}, CALL, { key: 'k9' } ) );
		await vi.advanceTimersByTimeAsync( CHIME_LENGTH );
		await thrown;
		expect( voice.health() ).toEqual( { voice_failures: 2, voice_failure_ago: 0 } );
		await vi.advanceTimersByTimeAsync( LAST_HOUR - CHIME_LENGTH - 1 );
		expect( voice.health().voice_failures ).toBe( 1 );
		await vi.advanceTimersByTimeAsync( CHIME_LENGTH + 1 );
		expect( voice.health() ).toEqual( { voice_failures: 0 } );
		expect( LAST_HOUR ).toBe( 60 * 60 * 1000 );
	} );

	it( 'ignores a call with no ticket', async () => {
		const { voice, ctx } = setup();
		await voice.announce( null );
		await voice.announce( { code: '' } );
		expect( ctx.tones ).toHaveLength( 0 );
	} );

	it( 'asks for a tap when the voice is denied, and the tap plays the call once', async () => {
		const { voice, site } = setup( { site: sitePwa( { ok: false, error: 'denied' } ) } );
		const done = voice.announce( Object.assign( {}, CALL, { repeat: 2 } ) );
		await vi.advanceTimersByTimeAsync( CHIME_LENGTH );
		await done;
		expect( button().hidden ).toBe( false );
		expect( voice.state().waiting.code ).toBe( 'A023' );

		site.speak.mockImplementation( () => Promise.resolve( { ok: true } ) );
		const tapped = voice.unlock();
		expect( button().hidden ).toBe( true );
		await vi.advanceTimersByTimeAsync( 5 * ( REPEAT_GAP + CHIME_LENGTH ) );
		await tapped;
		expect( site.speak ).toHaveBeenCalledTimes( 2 );
		expect( voice.state().waiting ).toBeNull();

		// A tap with nothing waiting says nothing.
		await voice.unlock();
		expect( site.speak ).toHaveBeenCalledTimes( 2 );
	} );

	it( 'asks for a tap when the audio cannot resume, and resumes it inside the tap', async () => {
		const ctx = audioContext( 'suspended' );
		const { voice, site } = setup( { ctx } );
		const done = voice.announce( CALL );
		await vi.advanceTimersByTimeAsync( RESUME_WAIT );
		await done;
		expect( ctx.tones ).toHaveLength( 0 );
		expect( site.speak ).not.toHaveBeenCalled();
		expect( button().hidden ).toBe( false );

		ctx.unlockable = true;
		const tapped = voice.unlock();
		expect( ctx.resume ).toHaveBeenCalled();
		await vi.advanceTimersByTimeAsync( CHIME_LENGTH );
		await tapped;
		expect( ctx.tones ).toHaveLength( 2 );
		expect( site.speak ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'treats a resume that fails as blocked', async () => {
		const ctx = audioContext( 'suspended' );
		ctx.resume = () => Promise.reject( new Error( 'no' ) );
		const { voice } = setup( { ctx } );
		await voice.announce( CALL );
		expect( button().hidden ).toBe( false );
	} );
} );

describe( 'what the device page learns about sound (#278)', () => {
	/** A voice on a document of its own, so start() leaves no listener behind. */
	function apart( ctx, device ) {
		const doc = document.implementation.createHTMLDocument( '' );
		const win = {
			document: doc,
			AudioContext: function () {
				return ctx;
			},
			WaitCast: device ? { device } : undefined,
			setTimeout,
			clearTimeout,
		};
		return createVoice( { window: win, config: { phrases: PHRASES, chime: '' } } );
	}

	it( 'records sound as free when the audio starts running', () => {
		const device = { sound: vi.fn() };
		apart( audioContext(), device ).start();
		expect( device.sound ).toHaveBeenCalledWith( 'free' );
	} );

	it( 'records a tap when the audio starts suspended', () => {
		const device = { sound: vi.fn() };
		apart( audioContext( 'suspended' ), device ).start();
		expect( device.sound ).toHaveBeenCalledWith( 'tap' );
	} );

	it( 'records a tap when a call is blocked', async () => {
		window.WaitCast = { lastHour, device: { sound: vi.fn() } };
		const { voice } = setup( { ctx: audioContext( 'suspended' ) } );
		const done = voice.announce( CALL );
		await vi.advanceTimersByTimeAsync( RESUME_WAIT );
		await done;
		expect( window.WaitCast.device.sound ).toHaveBeenCalledWith( 'tap' );
		delete window.WaitCast;
	} );

	it( 'goes on without the device library', () => {
		expect( () => apart( audioContext() ).start() ).not.toThrow();
	} );
} );

describe( 'a chime file', () => {
	function audioFile( behaviour ) {
		const made = [];
		window.Audio = function ( url ) {
			const listeners = {};
			const sound = {
				url,
				addEventListener: ( type, fn ) => {
					listeners[ type ] = fn;
				},
				play: () => behaviour( listeners ),
			};
			made.push( sound );
			return sound;
		};
		return made;
	}

	it( 'plays the site file instead of the tones, and speaks when it ends', async () => {
		const made = audioFile( ( listeners ) => {
			setTimeout( () => listeners.ended(), 500 );
			return Promise.resolve();
		} );
		const { voice, ctx, site } = setup( { config: { chime: 'https://example.org/chime.mp3', volume: 0.7 } } );
		const done = voice.announce( CALL );
		await vi.advanceTimersByTimeAsync( 500 );
		await done;
		expect( made[ 0 ].url ).toBe( 'https://example.org/chime.mp3' );
		expect( made[ 0 ].volume ).toBe( 0.7 );
		expect( ctx.tones ).toHaveLength( 0 );
		expect( site.speak ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'goes on when the file fails or never ends', async () => {
		audioFile( ( listeners ) => {
			listeners.error();
			return Promise.reject( new Error( 'decode' ) );
		} );
		const broken = setup( { config: { chime: '/chime.mp3' } } );
		await broken.voice.announce( CALL );
		expect( broken.site.speak ).toHaveBeenCalledTimes( 1 );

		audioFile( () => undefined );
		const stuck = setup( { config: { chime: '/chime.mp3' } } );
		const done = stuck.voice.announce( CALL );
		await vi.advanceTimersByTimeAsync( CHIME_TIMEOUT );
		await done;
		expect( stuck.site.speak ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'asks for a tap when the browser blocks the file', async () => {
		audioFile( () => Promise.reject( Object.assign( new Error( 'blocked' ), { name: 'NotAllowedError' } ) ) );
		const { voice, site } = setup( { config: { chime: '/chime.mp3' } } );
		await voice.announce( CALL );
		expect( button().hidden ).toBe( false );
		expect( site.speak ).not.toHaveBeenCalled();
	} );
} );

describe( 'a chime file, normalised (#318)', () => {
	const loudness = require( '../../assets/js/loudness.js' );

	/** One second of a 440 Hz tone at the amplitude given. */
	function decodedTone( amplitude ) {
		const data = new Float32Array( loudness.MEASURE_RATE );
		for ( let i = 0; i < data.length; i++ ) {
			data[ i ] = amplitude * Math.sin( 2 * Math.PI * 440 * i / loudness.MEASURE_RATE );
		}
		return { numberOfChannels: 1, sampleRate: loudness.MEASURE_RATE, getChannelData: () => data };
	}

	/** A context that decodes the file and plays it through a buffer source. */
	function decodingContext( decoded, state ) {
		const ctx = audioContext( state );
		ctx.gains = [];
		ctx.sources = [];
		ctx.decodeAudioData = vi.fn( ( data, ok, fail ) => ( decoded ? ok( decoded ) : fail( new Error( 'decode' ) ) ) );
		ctx.createGain = () => {
			const node = { gain: { value: 1 }, connect: () => {} };
			ctx.gains.push( node );
			return node;
		};
		ctx.createBufferSource = () => {
			const source = {
				connect: () => {},
				start: () => setTimeout( () => source.onended(), 300 ),
			};
			ctx.sources.push( source );
			return source;
		};
		return ctx;
	}

	function voiceWith( ctx, fetch, volume ) {
		window.AudioContext = function () {
			return ctx;
		};
		window.SitePwa = sitePwa();
		const voice = createVoice( { window, loudness, fetch, config: { phrases: PHRASES, chime: '/chime.mp3', volume } } );
		return { voice, site: window.SitePwa };
	}

	const served = () => vi.fn( () => Promise.resolve( { ok: true, arrayBuffer: () => Promise.resolve( new ArrayBuffer( 8 ) ) } ) );

	it( 'plays the file at its normalising gain times the call volume, fetched once', async () => {
		const decoded = decodedTone( 0.05 );
		const ctx = decodingContext( decoded );
		const fetch = served();
		const { voice, site } = voiceWith( ctx, fetch, 0.7 );

		const first = voice.announce( CALL );
		await vi.advanceTimersByTimeAsync( 300 );
		await first;
		const expected = loudness.gainOf( decoded ) * 0.7;
		expect( loudness.gainOf( decoded ) ).toBeGreaterThan( 1, 'A quiet file is raised to the target.' );
		expect( ctx.gains[ 0 ].gain.value ).toBeCloseTo( expected, 5 );
		expect( ctx.sources[ 0 ].buffer ).toBe( decoded );
		expect( ctx.tones ).toHaveLength( 0 );
		expect( site.speak ).toHaveBeenCalledTimes( 1 );

		const second = voice.announce( Object.assign( {}, CALL, { key: '7-101' } ) );
		await vi.advanceTimersByTimeAsync( 300 );
		await second;
		expect( fetch ).toHaveBeenCalledTimes( 1 );
		expect( ctx.sources ).toHaveLength( 2 );
	} );

	it( 'brings a loud and a quiet file to the same level', async () => {
		const quiet = decodingContext( decodedTone( 0.05 ) );
		const loud = decodingContext( decodedTone( 0.6 ) );
		const a = voiceWith( quiet, served(), 0.9 );
		const doneA = a.voice.announce( CALL );
		await vi.advanceTimersByTimeAsync( 300 );
		await doneA;
		const b = voiceWith( loud, served(), 0.9 );
		const doneB = b.voice.announce( CALL );
		await vi.advanceTimersByTimeAsync( 300 );
		await doneB;
		expect( 0.05 * quiet.gains[ 0 ].gain.value ).toBeCloseTo( 0.6 * loud.gains[ 0 ].gain.value, 3 );
	} );

	it( 'plays through an element when the file cannot be decoded', async () => {
		const made = [];
		window.Audio = function ( url ) {
			const sound = { url, addEventListener: () => {}, play: () => Promise.resolve() };
			made.push( sound );
			return sound;
		};
		const ctx = decodingContext( null );
		const { voice } = voiceWith( ctx, served(), 0.7 );
		const done = voice.announce( CALL );
		await vi.advanceTimersByTimeAsync( CHIME_TIMEOUT );
		await done;
		expect( made ).toHaveLength( 1 );
		expect( made[ 0 ].volume ).toBe( 0.7 );
		expect( ctx.sources ).toHaveLength( 0 );
	} );

	it( 'asks for the file again after a failed fetch', async () => {
		window.Audio = function () {
			return { addEventListener: () => {}, play: () => Promise.resolve() };
		};
		const ctx = decodingContext( decodedTone( 0.2 ) );
		const fetch = vi.fn()
			.mockImplementationOnce( () => Promise.reject( new Error( 'offline' ) ) )
			.mockImplementation( () => Promise.resolve( { ok: true, arrayBuffer: () => Promise.resolve( new ArrayBuffer( 8 ) ) } ) );
		const { voice } = voiceWith( ctx, fetch, 0.7 );
		const first = voice.announce( CALL );
		await vi.advanceTimersByTimeAsync( CHIME_TIMEOUT );
		await first;
		expect( ctx.sources ).toHaveLength( 0 );
		const second = voice.announce( Object.assign( {}, CALL, { key: '7-101' } ) );
		await vi.advanceTimersByTimeAsync( 300 );
		await second;
		expect( fetch ).toHaveBeenCalledTimes( 2 );
		expect( ctx.sources ).toHaveLength( 1 );
	} );

	it( 'asks for a tap when the audio stays suspended', async () => {
		const ctx = decodingContext( decodedTone( 0.2 ), 'suspended' );
		const { voice, site } = voiceWith( ctx, served(), 0.7 );
		const done = voice.announce( CALL );
		await vi.advanceTimersByTimeAsync( RESUME_WAIT );
		await done;
		expect( button().hidden ).toBe( false );
		expect( site.speak ).not.toHaveBeenCalled();
		expect( ctx.sources ).toHaveLength( 0 );
	} );
} );

describe( 'panel messages (#88)', () => {
	it( 'chimes once for a fresh message and says nothing', async () => {
		const { voice, ctx, site } = setup();
		const done = voice.notice( { id: 'm1', title: 'T', fresh: true } );
		await vi.advanceTimersByTimeAsync( CHIME_LENGTH );
		await done;
		expect( ctx.tones ).toEqual( [ 880, 659.25 ] );
		expect( site.speak ).not.toHaveBeenCalled();
	} );

	it( 'stays quiet for a message shown before a reload, one that leaves, or while offline', async () => {
		const { voice, ctx } = setup();
		await voice.notice( { id: 'm1', fresh: false } );
		await voice.notice( null );
		voice.offline( true );
		await voice.notice( { id: 'm2', fresh: true } );
		expect( ctx.tones ).toEqual( [] );
	} );
} );

describe( 'an emergency notice (#215)', () => {
	it( 'chimes when it arrives, again every minute, and stops when it leaves', async () => {
		const { voice, ctx, site } = setup();
		const done = voice.emergency( { id: 'e1', title: 'Leave', repeat: true, quiet: true, fresh: true } );
		await vi.advanceTimersByTimeAsync( CHIME_LENGTH );
		await done;
		expect( ctx.tones ).toHaveLength( 2 );
		expect( voice.state().urgent ).toBe( true );

		await vi.advanceTimersByTimeAsync( EMERGENCY_EVERY + CHIME_LENGTH );
		expect( ctx.tones ).toHaveLength( 4 );
		expect( site.speak ).not.toHaveBeenCalled();

		await voice.emergency( null );
		expect( voice.state().urgent ).toBe( false );
		await vi.advanceTimersByTimeAsync( EMERGENCY_EVERY * 2 );
		expect( ctx.tones ).toHaveLength( 4 );
	} );

	it( 'waits for the minute when it was showing before a reload', async () => {
		const { voice, ctx } = setup();
		await voice.emergency( { id: 'e1', repeat: true, quiet: true, fresh: false } );
		expect( ctx.tones ).toHaveLength( 0 );
		await vi.advanceTimersByTimeAsync( EMERGENCY_EVERY + CHIME_LENGTH );
		expect( ctx.tones ).toHaveLength( 2 );
		await voice.emergency( null );
	} );

	it( 'keeps calls quiet while it shows, cutting the one being said', async () => {
		const speak = vi.fn( () => new Promise( () => {} ) );
		const { voice, ctx, site } = setup( { site: { api: 1, speak } } );
		const heard = vi.fn();
		document.addEventListener( 'waitcast:speaking', heard );
		voice.announce( Object.assign( {}, CALL, { repeat: 2 } ) );
		await vi.advanceTimersByTimeAsync( CHIME_LENGTH );
		expect( site.speak ).toHaveBeenCalledTimes( 1 );

		await voice.emergency( { id: 'e1', repeat: true, quiet: true, fresh: false } );
		expect( heard.mock.calls[ heard.mock.calls.length - 1 ][ 0 ].detail ).toBe( false );
		await voice.announce( Object.assign( {}, CALL, { key: '7-101', code: 'A024' } ) );
		expect( ctx.tones ).toHaveLength( 2 );
		expect( site.speak ).toHaveBeenCalledTimes( 1 );

		await voice.emergency( null );
		voice.announce( Object.assign( {}, CALL, { key: '7-102', code: 'A025' } ) );
		await vi.advanceTimersByTimeAsync( CHIME_LENGTH );
		expect( site.speak ).toHaveBeenCalledTimes( 2 );
		document.removeEventListener( 'waitcast:speaking', heard );
	} );

	it( 'asks for a tap when the chime is blocked, and the tap rings it', async () => {
		const ctx = audioContext( 'suspended' );
		const { voice } = setup( { ctx } );
		const done = voice.emergency( { id: 'e1', repeat: true, quiet: true, fresh: true } );
		await vi.advanceTimersByTimeAsync( RESUME_WAIT );
		await done;
		expect( button().hidden ).toBe( false );

		ctx.unlockable = true;
		const tapped = voice.unlock();
		await vi.advanceTimersByTimeAsync( CHIME_LENGTH );
		await tapped;
		expect( ctx.tones ).toHaveLength( 2 );
		await voice.emergency( null );
	} );
} );

describe( 'emergency levels (#217)', () => {
	it( 'chimes once at yellow, and calls go on', async () => {
		const { voice, ctx, site } = setup();
		const done = voice.emergency( { id: 'e1', level: 'yellow', repeat: false, quiet: false, fresh: true } );
		await vi.advanceTimersByTimeAsync( CHIME_LENGTH );
		await done;
		expect( ctx.tones ).toHaveLength( 2 );
		expect( voice.state() ).toMatchObject( { urgent: false, hushed: false } );
		await vi.advanceTimersByTimeAsync( EMERGENCY_EVERY * 2 );
		expect( ctx.tones ).toHaveLength( 2 );

		voice.announce( CALL );
		await vi.advanceTimersByTimeAsync( CHIME_LENGTH );
		expect( site.speak ).toHaveBeenCalledTimes( 1 );
		await voice.emergency( null );
	} );

	it( 'chimes every minute at orange, and calls go on', async () => {
		const { voice, ctx, site } = setup();
		const done = voice.emergency( { id: 'e1', level: 'orange', repeat: true, quiet: false, fresh: true } );
		await vi.advanceTimersByTimeAsync( CHIME_LENGTH );
		await done;
		expect( voice.state() ).toMatchObject( { urgent: true, hushed: false } );
		await vi.advanceTimersByTimeAsync( EMERGENCY_EVERY + CHIME_LENGTH );
		expect( ctx.tones ).toHaveLength( 4 );

		voice.announce( CALL );
		await vi.advanceTimersByTimeAsync( CHIME_LENGTH );
		expect( site.speak ).toHaveBeenCalledTimes( 1 );
		await voice.emergency( null );
		expect( voice.state().urgent ).toBe( false );
	} );

	it( 'rings, not the last call, on a tap while a mild notice shows', async () => {
		const ctx = audioContext( 'suspended' );
		const { voice } = setup( { ctx } );
		const done = voice.emergency( { id: 'e1', repeat: false, quiet: false, fresh: true } );
		await vi.advanceTimersByTimeAsync( RESUME_WAIT );
		await done;
		ctx.unlockable = true;
		const tapped = voice.unlock();
		await vi.advanceTimersByTimeAsync( CHIME_LENGTH );
		await tapped;
		expect( ctx.tones ).toHaveLength( 2 );
		await voice.emergency( null );
	} );
} );

describe( 'alert tones by level (#253)', () => {
	const RED = { id: 'e1', level: 'red', label: 'Emergency', title: 'Leave by the stairs', repeat: true, every: 60, speak: true, quiet: true, fresh: true };

	it( 'plays the level\'s tone, never the chime, then speaks the level and the title', async () => {
		const { voice, ctx, site } = setup( { tones } );
		const done = voice.emergency( RED );
		await vi.advanceTimersByTimeAsync( 0 );
		expect( ctx.tones ).toEqual( tones.notes( 'red' ).map( ( note ) => note.frequency ) );
		expect( ctx.tones ).not.toContain( 880 );
		expect( site.speak ).not.toHaveBeenCalled();

		await vi.advanceTimersByTimeAsync( tones.duration( 'red' ) );
		await done;
		expect( site.speak ).toHaveBeenCalledWith( 'Emergency. Leave by the stairs', { interrupt: true, volume: 1 } );
		await voice.emergency( null );
	} );

	it( 'plays the tone even where the site names a chime file', async () => {
		window.Audio = vi.fn();
		const { voice, ctx } = setup( { tones, config: { chime: 'https://example.org/chime.mp3' } } );
		const done = voice.emergency( Object.assign( {}, RED, { level: 'green', speak: false, every: 0, repeat: false, quiet: false } ) );
		await vi.advanceTimersByTimeAsync( tones.duration( 'green' ) );
		await done;
		expect( window.Audio ).not.toHaveBeenCalled();
		expect( ctx.tones ).toEqual( [ 440 ] );
	} );

	it( 'says nothing after the tone where the level does not speak, or the title is empty', async () => {
		const { voice, site } = setup( { tones } );
		let done = voice.emergency( Object.assign( {}, RED, { level: 'yellow', speak: false, every: 0, repeat: false, quiet: false } ) );
		await vi.advanceTimersByTimeAsync( tones.duration( 'yellow' ) );
		await done;
		expect( site.speak ).not.toHaveBeenCalled();

		done = voice.emergency( Object.assign( {}, RED, { id: 'e2', label: '', title: ' Leave ' } ) );
		await vi.advanceTimersByTimeAsync( tones.duration( 'red' ) );
		await done;
		expect( site.speak ).toHaveBeenCalledWith( 'Leave', { interrupt: true, volume: 1 } );
		await voice.emergency( null );
	} );

	it( 'repeats at the level\'s own interval', async () => {
		const { voice, ctx } = setup( { tones } );
		const purple = Object.assign( {}, RED, { level: 'purple', every: 30, fresh: false } );
		const per = tones.notes( 'purple' ).length;
		await voice.emergency( purple );
		expect( ctx.tones ).toHaveLength( 0 );
		await vi.advanceTimersByTimeAsync( 30 * 1000 + tones.duration( 'purple' ) );
		expect( ctx.tones ).toHaveLength( per );
		await vi.advanceTimersByTimeAsync( 30 * 1000 );
		expect( ctx.tones ).toHaveLength( per * 2 );
		await voice.emergency( null );
		await vi.advanceTimersByTimeAsync( 60 * 1000 );
		expect( ctx.tones ).toHaveLength( per * 2 );
	} );

	it( 'asks for a tap when the voice is denied after the tone, and the tap rings again', async () => {
		const { voice, ctx, site } = setup( { tones, site: sitePwa( { ok: false, error: 'denied' } ) } );
		const done = voice.emergency( RED );
		await vi.advanceTimersByTimeAsync( tones.duration( 'red' ) );
		await done;
		expect( button().hidden ).toBe( false );

		site.speak.mockImplementation( () => Promise.resolve( { ok: true } ) );
		const tapped = voice.unlock();
		await vi.advanceTimersByTimeAsync( tones.duration( 'red' ) );
		await tapped;
		expect( ctx.tones ).toHaveLength( tones.notes( 'red' ).length * 2 );
		expect( site.speak ).toHaveBeenCalledTimes( 2 );
		await voice.emergency( null );
	} );

	it( 'stays silent where the device has no Web Audio, and leaves no words for a notice gone', async () => {
		const { voice, site } = setup( { tones, ctx: null } );
		await voice.emergency( RED );
		expect( site.speak ).toHaveBeenCalledTimes( 1 );
		await voice.emergency( null );

		const second = setup( { tones } );
		const done = second.voice.emergency( RED );
		await second.voice.emergency( null );
		await vi.advanceTimersByTimeAsync( tones.duration( 'red' ) );
		await done;
		expect( second.site.speak ).not.toHaveBeenCalled();
	} );

	it( 'resumes the audio inside the tap even with a chime file, while a notice shows', async () => {
		const ctx = audioContext( 'suspended' );
		const { voice } = setup( { tones, ctx, config: { chime: 'https://example.org/chime.mp3' } } );
		const done = voice.emergency( RED );
		await vi.advanceTimersByTimeAsync( RESUME_WAIT );
		await done;
		expect( button().hidden ).toBe( false );
		ctx.unlockable = true;
		const tapped = voice.unlock();
		expect( ctx.resume ).toHaveBeenCalled();
		await vi.advanceTimersByTimeAsync( tones.duration( 'red' ) );
		await tapped;
		expect( ctx.tones ).toHaveLength( tones.notes( 'red' ).length );
		await voice.emergency( null );
	} );

	it( 'finds the tones on the page', () => {
		window.WaitCast = { lastHour, alertTones: tones };
		const { voice } = setup();
		expect( voice ).toBeTruthy();
		delete window.WaitCast;
	} );
} );

describe( 'wiring', () => {
	it( 'hears the panel events and the tap', async () => {
		const report = vi.fn();
		window.WaitCast = { lastHour, device: { report } };
		const { voice, site } = setup( { site: sitePwa( { ok: false, error: 'denied' } ) } );
		voice.start();
		delete window.WaitCast;
		// It joins the device's health report (#602).
		expect( report ).toHaveBeenCalledWith( voice.health );
		document.dispatchEvent( new CustomEvent( 'waitcast:call', { detail: CALL } ) );
		await vi.advanceTimersByTimeAsync( CHIME_LENGTH );
		expect( button().hidden ).toBe( false );

		document.dispatchEvent( new CustomEvent( 'waitcast:offline', { detail: true } ) );
		expect( voice.state().offline ).toBe( true );
		document.dispatchEvent( new CustomEvent( 'waitcast:offline', { detail: false } ) );

		site.speak.mockImplementation( () => Promise.resolve( { ok: true } ) );
		button().click();
		await vi.advanceTimersByTimeAsync( CHIME_LENGTH );
		expect( site.speak ).toHaveBeenCalledTimes( 2 );

		document.dispatchEvent( new CustomEvent( 'waitcast:message', { detail: { id: 'm1', fresh: true } } ) );
		await vi.advanceTimersByTimeAsync( CHIME_LENGTH );
		expect( site.speak ).toHaveBeenCalledTimes( 2 );

		document.dispatchEvent( new CustomEvent( 'waitcast:emergency', { detail: { id: 'e1', repeat: true, quiet: true, fresh: false } } ) );
		expect( voice.state().urgent ).toBe( true );
		expect( voice.state().hushed ).toBe( true );
		document.dispatchEvent( new CustomEvent( 'waitcast:emergency', { detail: null } ) );
		expect( voice.state().urgent ).toBe( false );
	} );

	it( 'plays each sound of the Sound card once, and shows the button when blocked (#321)', async () => {
		const { voice, ctx, site } = setup( { config: { test: 'A012' } } );
		// Listen once: voices started by earlier tests still hear the document.
		const listen = vi.spyOn( document, 'addEventListener' );
		voice.start();
		const heard = listen.mock.calls.find( ( call ) => 'waitcast:sound-test' === call[ 0 ] );
		listen.mockRestore();
		heard[ 1 ]( new CustomEvent( 'waitcast:sound-test', { detail: { id: 't1', what: 'voice', chime: 90 } } ) );
		await vi.advanceTimersByTimeAsync( 5 * REPEAT_GAP );
		expect( site.speak.mock.calls ).toEqual( [ [ 'Senha A 0 1 2, 1', { interrupt: true, volume: 1 } ] ] );
		expect( ctx.tones ).toEqual( [] );

		const chimed = voice.test( { what: 'chime', chime: 60 } );
		await vi.advanceTimersByTimeAsync( CHIME_LENGTH );
		await chimed;
		expect( ctx.peaks.filter( ( value ) => value > 0.01 ) ).toEqual( [ CHIME_PEAK * 0.6, CHIME_PEAK * 0.6 ] );
		expect( site.speak ).toHaveBeenCalledTimes( 1 );

		const play = vi.fn( () => 100 );
		const loud = setup( { tones: { play } } );
		const rung = loud.voice.test( { what: 'emergency' } );
		await vi.advanceTimersByTimeAsync( 100 );
		await rung;
		expect( play ).toHaveBeenCalledWith( loud.ctx, TEST_LEVEL );
		expect( TEST_LEVEL ).toBe( 'red' );
		await expect( loud.voice.test( { what: 'content' } ) ).resolves.toBeUndefined();
		await expect( loud.voice.test( null ) ).resolves.toBeUndefined();

		const denied = setup( { site: sitePwa( { ok: false, error: 'denied' } ) } );
		await denied.voice.test( { what: 'voice' } );
		expect( button().hidden ).toBe( false );
		denied.site.speak.mockImplementation( () => Promise.resolve( { ok: true } ) );
		await denied.voice.unlock();
		expect( denied.site.speak ).toHaveBeenCalledTimes( 2 );
		expect( button().hidden ).toBe( true );
	} );

	it( 'boots on the page from waitcastVoice, and starts without a button', () => {
		document.body.innerHTML = '';
		window.waitcastVoice = { phrases: PHRASES };
		// Run under its real name, without module, as the browser loads it.
		expect( () => runInThisContext( readFileSync( path, 'utf8' ), { filename: path } ) ).not.toThrow();
		expect( typeof window.WaitCast.voice.createVoice ).toBe( 'function' );
		delete window.waitcastVoice;
	} );

	it( 'only lends itself where the page names no voice, as on the settings screen (#283)', () => {
		delete window.waitcastVoice;
		delete window.WaitCast;
		const listen = vi.spyOn( document, 'addEventListener' );
		runInThisContext( readFileSync( path, 'utf8' ), { filename: path } );
		expect( typeof window.WaitCast.voice.createVoice ).toBe( 'function' );
		expect( listen.mock.calls.map( ( call ) => call[ 0 ] ) ).not.toContain( 'waitcast:call' );
		listen.mockRestore();
		delete window.WaitCast;
	} );
} );

describe( 'the new-ticket alert (#546)', () => {
	const ALERT = { id: 'w1', text: 'Nova senha na fila. Aguarde ser chamado.' };

	it( 'plays its own rising notes, says its text once, then the notes again', async () => {
		const heard = [];
		const listener = ( event ) => heard.push( event.detail );
		document.addEventListener( 'waitcast:speaking', listener );
		const { voice, ctx, site } = setup( { config: { volume: 0.6, chime: 'https://example.org/bell.mp3' } } );
		const done = voice.wake( ALERT );
		expect( heard ).toEqual( [ true ] );
		await vi.advanceTimersByTimeAsync( 0 );
		const [ low, high ] = WAKE_NOTES.map( ( note ) => note.frequency );
		expect( high ).toBeGreaterThan( low, 'Rising, never the call\'s falling chime.' );
		expect( ctx.tones ).toEqual( [ low, high ], 'Drawn, never the site\'s chime file.' );
		expect( ctx.peaks.filter( ( value ) => value > 0.01 ) ).toEqual( [ WAKE_PEAK * 0.6, WAKE_PEAK * 0.6 ], 'At the chime\'s volume.' );
		expect( site.speak ).not.toHaveBeenCalled();

		await vi.advanceTimersByTimeAsync( WAKE_LENGTH );
		expect( site.speak ).toHaveBeenCalledWith( ALERT.text, { interrupt: true, volume: 1 } );
		await vi.advanceTimersByTimeAsync( WAKE_LENGTH );
		await done;
		expect( ctx.tones ).toEqual( [ low, high, low, high ] );
		expect( site.speak ).toHaveBeenCalledTimes( 1 );
		expect( heard ).toEqual( [ true, false ] );
		document.removeEventListener( 'waitcast:speaking', listener );
	} );

	it( 'hears the panel\'s event', async () => {
		const { voice, ctx } = setup();
		voice.start();
		const before = voice.state().generation;
		document.dispatchEvent( new CustomEvent( 'waitcast:wake', { detail: ALERT } ) );
		await vi.advanceTimersByTimeAsync( 0 );
		expect( voice.state().generation ).toBe( before + 1, 'This voice took the alert.' );
		expect( ctx.tones ).toContain( WAKE_NOTES[ 0 ].frequency );
	} );

	it( 'gives way to a call, and stays quiet offline or under a quiet emergency', async () => {
		const { voice, ctx, site } = setup();
		voice.wake( ALERT );
		await vi.advanceTimersByTimeAsync( 0 );
		voice.announce( CALL );
		await vi.advanceTimersByTimeAsync( 3 * WAKE_LENGTH );
		expect( site.speak.mock.calls.map( ( call ) => call[ 0 ] ) ).toEqual( [ 'Senha A 0 2 3, Guichê 2' ], 'The call cut the alert before its words.' );

		const before = ctx.tones.length;
		voice.offline( true );
		await voice.wake( ALERT );
		voice.offline( false );
		await voice.emergency( { id: 'e1', repeat: false, quiet: true, fresh: false } );
		await voice.wake( ALERT );
		expect( ctx.tones ).toHaveLength( before );
		await voice.wake( null );
		expect( ctx.tones ).toHaveLength( before );
		await voice.emergency( null );
	} );

	it( 'asks for a tap when the browser blocks it, and says nothing', async () => {
		const ctx = audioContext( 'suspended' );
		const { voice, site } = setup( { ctx } );
		const done = voice.wake( ALERT );
		await vi.advanceTimersByTimeAsync( RESUME_WAIT );
		await done;
		expect( button().hidden ).toBe( false );
		expect( site.speak ).not.toHaveBeenCalled();
	} );
} );

describe( 'the chime volume a board brings (#1015)', () => {
	const peaks = async ( voice, ctx ) => {
		ctx.peaks.length = 0;
		const done = voice.announce( CALL );
		await vi.advanceTimersByTimeAsync( CHIME_LENGTH );
		await done;
		return ctx.peaks.filter( ( value ) => value > 0.01 );
	};

	it( 'chimes the next call at the new volume, and keeps it for one that is not a volume', async () => {
		const { voice, ctx } = setup( { config: { volume: 0.6 } } );
		voice.volumes( { chime: 0.8 } );
		expect( await peaks( voice, ctx ) ).toEqual( [ CHIME_PEAK * 0.8, CHIME_PEAK * 0.8 ] );
		[ null, {}, { chime: 0 }, { chime: 1.5 }, { chime: 'loud' } ].forEach( ( levels ) => voice.volumes( levels ) );
		expect( await peaks( voice, ctx ) ).toEqual( [ CHIME_PEAK * 0.8, CHIME_PEAK * 0.8 ] );
	} );

	it( 'hears the board\'s volumes once started', async () => {
		const { voice, ctx } = setup( { config: { volume: 0.6 } } );
		voice.start();
		document.dispatchEvent( new CustomEvent( 'waitcast:volumes', { detail: { chime: 0.9 } } ) );
		expect( await peaks( voice, ctx ) ).toEqual( [ CHIME_PEAK * 0.9, CHIME_PEAK * 0.9 ] );
	} );
} );
