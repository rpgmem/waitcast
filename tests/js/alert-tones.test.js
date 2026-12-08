import { describe, it, expect, afterEach, vi } from 'vitest';
import { createRequire } from 'node:module';
import { readFileSync } from 'node:fs';
import { runInThisContext } from 'node:vm';

const require = createRequire( import.meta.url );
const path = require.resolve( '../../assets/js/alert-tones.js' );
const tones = require( path );

const LEVELS = [ 'green', 'yellow', 'orange', 'red', 'purple' ];

/** A Web Audio context that records each oscillator it is asked for. */
function audioContext( state ) {
	const ctx = {
		state: state || 'running',
		currentTime: 2,
		destination: {},
		played: [],
		resume: vi.fn( () => {
			ctx.state = 'running';
			return Promise.resolve();
		} ),
		createOscillator: () => {
			const oscillator = {
				frequency: {
					ramps: [],
					setValueAtTime: () => {},
					linearRampToValueAtTime: ( value ) => oscillator.frequency.ramps.push( value ),
				},
				connect: () => {},
				start: ( at ) => ctx.played.push( { at, type: oscillator.type, frequency: oscillator.frequency.value, to: oscillator.frequency.ramps[ 0 ] } ),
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

afterEach( () => {
	document.body.innerHTML = '';
	delete window.AudioContext;
	delete window.WaitCast;
} );

/** A pattern's rhythm: the gaps between note starts, rounded. */
function rhythm( level ) {
	const starts = tones.notes( level ).map( ( note ) => note.at );
	return starts.slice( 1 ).map( ( at, i ) => Math.round( ( at - starts[ i ] ) * 100 ) );
}

describe( 'the alert tones (#253)', () => {
	it( 'has one pattern per level, each with its own rhythm', () => {
		expect( Object.keys( tones.PATTERNS ) ).toEqual( LEVELS );
		const shapes = LEVELS.map( ( level ) => JSON.stringify( [ tones.notes( level ).length, rhythm( level ) ] ) );
		expect( new Set( shapes ).size ).toBe( LEVELS.length );
	} );

	it( 'grows in length with the level', () => {
		const lengths = LEVELS.map( tones.duration );
		expect( lengths ).toEqual( [ ...lengths ].sort( ( a, b ) => a - b ) );
		expect( lengths[ 0 ] ).toBeLessThan( 1000 );
		expect( lengths[ 4 ] ).toBeGreaterThan( 5000 );
	} );

	it( 'never plays the call chime nor the evacuation pattern', () => {
		LEVELS.forEach( ( level ) => {
			const frequencies = tones.notes( level ).map( ( note ) => note.frequency );
			expect( frequencies ).not.toEqual( [ 880, 659.25 ] );
		} );
		// Temporal-3: three 0.5 s tones 1 s apart, then a pause.
		LEVELS.forEach( ( level ) => {
			expect( rhythm( level ).slice( 0, 2 ) ).not.toEqual( [ 100, 100 ] );
		} );
	} );

	it( 'plays at full scale, with no two notes of a level sounding at once (#268)', () => {
		expect( tones.PEAK ).toBe( 1 );
		LEVELS.forEach( ( level ) => {
			const ctx = audioContext();
			tones.play( ctx, level );
			expect( Math.max( ...ctx.peaks ) ).toBe( 1 );
			const list = tones.notes( level );
			list.slice( 1 ).forEach( ( note, i ) => {
				expect( note.at + 1e-9 ).toBeGreaterThanOrEqual( list[ i ].at + list[ i ].length, `${ level }: a note starts before the last one ends, and the sum would clip.` );
			} );
		} );
	} );

	it( 'reads an unknown level as red, as a notice without a level reads', () => {
		expect( tones.known( 'blue' ) ).toBe( 'red' );
		expect( tones.known( undefined ) ).toBe( 'red' );
		expect( tones.notes( 'blue' ) ).toBe( tones.PATTERNS.red );
		expect( tones.known( 'green' ) ).toBe( 'green' );
	} );

	it( 'schedules every note from the context clock and answers the length', () => {
		const ctx = audioContext();
		expect( tones.play( ctx, 'orange' ) ).toBe( tones.duration( 'orange' ) );
		expect( ctx.played ).toHaveLength( 9 );
		expect( ctx.played[ 0 ] ).toMatchObject( { at: 2, type: 'triangle', frequency: 988 } );

		const sweep = audioContext();
		tones.play( sweep, 'purple' );
		expect( sweep.played.every( ( note ) => 500 === note.frequency && 1200 === note.to ) ).toBe( true );
	} );

	it( 'plays a level on the form\'s Listen button, inside the tap', () => {
		const ctx = audioContext( 'suspended' );
		window.AudioContext = function () {
			return ctx;
		};
		document.body.innerHTML = '<label><button type="button" data-wc-listen="yellow"><span>Listen</span></button></label><p>Other</p>';
		const stop = tones.listen( window );
		document.querySelector( 'p' ).click();
		expect( ctx.played ).toHaveLength( 0 );

		document.querySelector( 'span' ).click();
		expect( ctx.resume ).toHaveBeenCalledTimes( 1 );
		expect( ctx.played ).toHaveLength( 4 );
		stop();
		document.querySelector( 'span' ).click();
		expect( ctx.played ).toHaveLength( 4 );
	} );

	it( 'does nothing on a browser without Web Audio', () => {
		document.body.innerHTML = '<button type="button" data-wc-listen="red">Listen</button>';
		const stop = tones.listen( window );
		expect( () => document.querySelector( 'button' ).click() ).not.toThrow();
		stop();
	} );

	it( 'boots on a page, wiring the buttons only where there are some', () => {
		document.body.innerHTML = '<button type="button" data-wc-listen="green">Listen</button>';
		const ctx = audioContext();
		window.AudioContext = function () {
			return ctx;
		};
		runInThisContext( readFileSync( path, 'utf8' ), { filename: path } );
		expect( window.WaitCast.alertTones.duration( 'green' ) ).toBe( tones.duration( 'green' ) );
		document.querySelector( 'button' ).click();
		expect( ctx.played ).toHaveLength( 1 );

		document.body.innerHTML = '';
		delete window.WaitCast;
		runInThisContext( readFileSync( path, 'utf8' ), { filename: path } );
		expect( window.WaitCast.alertTones ).toBeTruthy();
	} );
} );
