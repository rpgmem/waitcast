import { describe, it, expect, vi, afterEach } from 'vitest';
import { createRequire } from 'node:module';
import { readFileSync } from 'node:fs';
import { runInThisContext } from 'node:vm';

const require = createRequire( import.meta.url );
const normal = require( '../../assets/js/loudness.js' );
const { loudness, truePeak, gainFor, gainOf, parseGain, parseMakeup, compressor, measure, GAIN_MAX, GAIN_TARGET, CEILING, MAKEUP_MIN, MAKEUP_MAX, MEASURE_RATE } = normal;

/**
 * A sine on one channel.
 *
 * @param {number} freq    Hz.
 * @param {number} amp     Amplitude.
 * @param {number} samples How many samples.
 * @param {number} rate    Sample rate.
 * @param {number} phase   Radians.
 * @param {number} offset  A constant added to every sample.
 * @return {Float32Array} The samples.
 */
function sine( freq, amp, samples, rate = MEASURE_RATE, phase = 0, offset = 0 ) {
	const data = new Float32Array( samples );
	for ( let i = 0; i < samples; i++ ) {
		data[ i ] = offset + amp * Math.sin( 2 * Math.PI * freq * i / rate + phase );
	}
	return data;
}

function joined( ...parts ) {
	const data = new Float32Array( parts.reduce( ( sum, part ) => sum + part.length, 0 ) );
	let at = 0;
	parts.forEach( ( part ) => {
		data.set( part, at );
		at += part.length;
	} );
	return data;
}

/**
 * The K-weighting's gain at a frequency, from the coefficients BS.1770-4
 * publishes for 48 kHz: an oracle that shares no code with the module.
 *
 * @param {number} freq Hz.
 * @return {number} The squared magnitude.
 */
function kGain( freq ) {
	const stages = [
		{ b: [ 1.53512485958697, -2.69169618940638, 1.19839281085285 ], a: [ 1, -1.69065929318241, 0.73248077421585 ] },
		{ b: [ 1, -2, 1 ], a: [ 1, -1.99004745483398, 0.99007225036621 ] },
	];
	const w = 2 * Math.PI * freq / 48000;
	return stages.reduce( ( gain, { b, a } ) => {
		const at = ( c ) => {
			const re = c[ 0 ] + c[ 1 ] * Math.cos( w ) + c[ 2 ] * Math.cos( 2 * w );
			const im = -c[ 1 ] * Math.sin( w ) - c[ 2 ] * Math.sin( 2 * w );
			return re * re + im * im;
		};
		return gain * at( b ) / at( a );
	}, 1 );
}

describe( 'the loudness at its edges (#802)', () => {
	it( 'weights by frequency as the K-filter BS.1770 publishes at 48 kHz', () => {
		[ 30, 100, 1000, 6000 ].forEach( ( freq ) => {
			// One channel counts as two, so a sine of amplitude A reads A² |H|².
			const expected = -0.691 + 10 * Math.log10( 0.25 * kGain( freq ) );
			expect( loudness( [ sine( freq, 0.5, 96000, 48000 ) ], 48000 ).lufs ).toBeCloseTo( expected, 1, freq + ' Hz' );
		} );
	} );

	it( 'reads nothing from no samples, and nothing from a track under the absolute gate', () => {
		expect( loudness( [], MEASURE_RATE ) ).toEqual( { lufs: null, peak: 0 } );
		expect( loudness( [ new Float32Array( 0 ) ], MEASURE_RATE ) ).toEqual( { lufs: null, peak: 0 } );
		const faint = sine( 1000, 0.0002, MEASURE_RATE * 2 );
		expect( loudness( [ faint ], MEASURE_RATE ) ).toEqual( { lufs: null, peak: truePeak( [ faint ] ) } );
	} );

	it( 'drops the blocks quieter than the relative gate', () => {
		const loud = sine( 1000, 0.5, MEASURE_RATE * 2 );
		const quiet = sine( 1000, 0.5 * Math.pow( 10, -15 / 20 ), MEASURE_RATE * 2 );
		const alone = loudness( [ loud ], MEASURE_RATE ).lufs;
		expect( loudness( [ joined( loud, quiet ) ], MEASURE_RATE ).lufs ).toBeCloseTo( alone, 0 );
	} );

	it( 'steps the blocks by a tenth of a second, so a tail shorter than a step is not read', () => {
		const block = sine( 1000, 0.5, MEASURE_RATE * 0.4 );
		const tail = new Float32Array( MEASURE_RATE * 0.1 - 1 );
		expect( loudness( [ joined( block, tail ) ], MEASURE_RATE ).lufs ).toBe( loudness( [ block ], MEASURE_RATE ).lufs );
	} );
} );

/**
 * The true peak as BS.1770 reads it, by brute force: every sample, and four
 * times oversampled between every pair, with no pair skipped.
 *
 * @param {Float32Array[]} channels The samples.
 * @return {number} The peak.
 */
function oversampled( channels ) {
	const half = 8;
	const phases = [ 1, 2, 3 ].map( ( p ) => {
		const taps = [];
		for ( let k = 1 - half; k <= half; k++ ) {
			const t = k - p / 4;
			taps.push( Math.sin( Math.PI * t ) / ( Math.PI * t ) * 0.5 * ( 1 + Math.cos( Math.PI * t / half ) ) );
		}
		const sum = taps.reduce( ( a, b ) => a + b, 0 );
		return taps.map( ( tap ) => tap / sum );
	} );
	let peak = 0;
	channels.forEach( ( data ) => {
		data.forEach( ( x ) => {
			peak = Math.max( peak, Math.abs( x ) );
		} );
		for ( let i = 0; i + 1 < data.length; i++ ) {
			phases.forEach( ( taps ) => {
				let value = 0;
				taps.forEach( ( tap, k ) => {
					const at = i + k + 1 - half;
					value += at >= 0 && at < data.length ? data[ at ] * tap : 0;
				} );
				peak = Math.max( peak, Math.abs( value ) );
			} );
		}
	} );
	return peak;
}

describe( 'the true peak at its edges (#802)', () => {
	it( 'reads what brute-force oversampling reads, though it skips the quiet pairs', () => {
		let seed = 7;
		const random = () => ( seed = ( seed * 1103515245 + 12345 ) % 2147483648 ) / 2147483648;
		for ( let n = 0; n < 400; n++ ) {
			const data = new Float32Array( 24 );
			for ( let i = 0; i < data.length; i++ ) {
				// Mostly a quiet signal, with a sharp pulse here and there.
				data[ i ] = ( random() - 0.5 ) * ( random() < 0.2 ? 2 : 0.3 );
			}
			expect( truePeak( [ data ] ) ).toBeCloseTo( oversampled( [ data ] ), 9 );
		}
	} );

	it( 'is none for no channel, and the loudest sample of any channel, either sign', () => {
		expect( truePeak( [] ) ).toBe( 0 );
		const spike = new Float32Array( 64 );
		spike[ 30 ] = -0.9;
		expect( truePeak( [ new Float32Array( 64 ), spike ] ) ).toBe( Math.fround( 0.9 ) );
		spike[ 30 ] = 0.9;
		spike[ 40 ] = 0.1;
		expect( truePeak( [ spike ] ) ).toBe( Math.fround( 0.9 ) );
	} );

	it( 'finds the peak between two samples of either sign, around an offset', () => {
		// A quarter of the rate at 45 degrees: the samples at ±0.354, the wave at ±0.5.
		[ 0.2, -0.2 ].forEach( ( offset ) => {
			const wave = sine( MEASURE_RATE / 4, 0.5, 400, MEASURE_RATE, Math.PI / 4, offset );
			expect( Math.max( ...wave.map( Math.abs ) ) ).toBeCloseTo( 0.554, 2 );
			expect( truePeak( [ wave ] ) ).toBeCloseTo( 0.7, 1, String( offset ) );
		} );
	} );

	it( 'reads between the first samples and the last, where the wave meets silence', () => {
		const pair = new Float32Array( [ 0.5, 0.5 ] );
		const peak = truePeak( [ pair ] );
		expect( peak ).toBeGreaterThan( 0.6 );
		expect( peak ).toBeLessThan( 0.7 );
		const edge = joined( new Float32Array( [ 0.5, 0.5 ] ), new Float32Array( 20 ) );
		expect( truePeak( [ edge ] ) ).toBe( peak );
		expect( truePeak( [ joined( new Float32Array( 20 ), pair ) ] ) ).toBe( peak );
	} );
} );

describe( 'the gain and the stored values at their edges (#802)', () => {
	it( 'leaves the gain at unity without a peak above zero', () => {
		expect( gainFor( { lufs: -30, peak: 0 } ) ).toBe( 1 );
		expect( gainFor( { lufs: -30, peak: NaN } ) ).toBe( 1 );
		expect( gainFor( { lufs: -Infinity, peak: 0.5 } ) ).toBe( 1 );
		expect( gainFor( { lufs: null, peak: 0.5 } ) ).toBe( 1 );
		expect( gainFor( { lufs: -30, peak: 0.1 } ) ).toBe( 3.981 );
	} );

	it( 'takes a gain or a makeup at both ends of its range, and nothing past them', () => {
		expect( parseGain( '0.001' ) ).toBe( 0.001 );
		expect( parseGain( '-0.5' ) ).toBe( 1 );
		expect( parseGain( 'Infinity' ) ).toBe( 1 );
		expect( parseMakeup( String( MAKEUP_MIN ) ) ).toBe( MAKEUP_MIN );
		expect( parseMakeup( String( MAKEUP_MAX ) ) ).toBe( MAKEUP_MAX );
		expect( parseMakeup( 'Infinity' ) ).toBe( null );
		expect( parseMakeup( 3 ) ).toBe( 3 );
	} );

	it( 'needs a context to make a compressor', () => {
		expect( compressor( undefined ) ).toBe( null );
		expect( compressor( { createDynamicsCompressor: 'no' } ) ).toBe( null );
	} );
} );

/**
 * An offline context that renders its graph: the source, times the gain,
 * reaches the output only through every connection the module makes.
 */
function offline( decoded, options = {} ) {
	const made = [];
	class Offline {
		constructor( channels, length, rate ) {
			if ( options.refuse && 1 !== length ) {
				throw new Error( 'no' );
			}
			this.args = [ channels, length, rate ];
			this.destination = { name: 'destination' };
			const node = ( name, extra ) => Object.assign( { name, to: null, connect( next ) {
				this.to = next;
			} }, extra );
			this.nodes = {};
			if ( ! options.noCompressor ) {
				this.createDynamicsCompressor = () => ( this.nodes.squeeze = node( 'squeeze', { threshold: {}, knee: {}, ratio: {}, attack: {}, release: {} } ) );
			}
			if ( ! options.noSource ) {
				this.createBufferSource = () => ( this.nodes.source = node( 'source', { started: false, start() {
					this.started = true;
				} } ) );
			}
			this.createGain = () => {
				if ( options.noGain ) {
					throw new Error( 'no' );
				}
				return ( this.nodes.level = node( 'level', { gain: { value: 1 } } ) );
			};
			if ( ! options.noRender ) {
				this.startRendering = () => {
					const { source, level, squeeze } = this.nodes;
					const wired = source.started && source.to === level && level.to === squeeze && squeeze.to === this.destination;
					const out = Array.from( { length: source.buffer.numberOfChannels }, ( _, c ) => {
						const data = source.buffer.getChannelData( c );
						return options.render ? options.render( data ) : data.map( ( x ) => ( wired ? x * level.gain.value * SQUEEZE : 0 ) );
					} );
					const rendered = { numberOfChannels: out.length, sampleRate: source.buffer.sampleRate, getChannelData: ( c ) => out[ c ] };
					if ( options.promise ) {
						return Promise.resolve( rendered );
					}
					setTimeout( () => this.oncomplete( { renderedBuffer: rendered } ), 0 );
					return undefined;
				};
			}
			made.push( this );
		}

		decodeAudioData( buffer, ok, fail ) {
			if ( options.decodePromise ) {
				return Promise.resolve( decoded );
			}
			if ( options.decodeFails ) {
				setTimeout( () => fail( new Error( 'bad' ) ), 0 );
				return undefined;
			}
			// Some browsers answer the callback later than the call returns.
			setTimeout( () => ok( decoded ), 0 );
			return undefined;
		}
	}
	return { win: { OfflineAudioContext: Offline }, made };
}

// What the fake compressor keeps of the level, so the makeup is not unity.
const SQUEEZE = 0.4;

function decodedOf( data ) {
	return { numberOfChannels: 1, sampleRate: MEASURE_RATE, length: data.length, getChannelData: () => data };
}

/** The makeup the module derives from what the compressor rendered. */
function makeupOf( rendered ) {
	const measured = loudness( [ rendered ], MEASURE_RATE );
	let back = Math.pow( 10, ( GAIN_TARGET - measured.lufs ) / 20 );
	back = Math.min( back, Math.pow( 10, CEILING / 20 ) / measured.peak );
	return Math.floor( Math.min( MAKEUP_MAX, Math.max( MAKEUP_MIN, back ) ) * 1000 ) / 1000;
}

describe( 'the measurement through Web Audio at its edges (#802)', () => {
	const data = sine( 1000, 0.05, MEASURE_RATE * 2 );
	const decoded = decodedOf( data );

	afterEach( () => {
		vi.useRealTimers();
	} );

	it( 'renders the decoded track through the gain and the compressor, by callback or by promise', async () => {
		const gain = gainOf( decoded );
		const rendered = data.map( ( x ) => x * gain * SQUEEZE );
		expect( makeupOf( rendered ) ).toBeGreaterThan( 2 );
		const { win, made } = offline( decoded );
		expect( await measure( win, new ArrayBuffer( 8 ) ) ).toEqual( { gain, makeup: makeupOf( rendered ) } );
		expect( made[ 1 ].args ).toEqual( [ 1, data.length, MEASURE_RATE ] );
		expect( made[ 1 ].nodes.level.gain.value ).toBe( gain );
		const promised = offline( decoded, { decodePromise: true, promise: true } );
		expect( await measure( promised.win, new ArrayBuffer( 8 ) ) ).toEqual( { gain, makeup: makeupOf( rendered ) } );
	} );

	it( 'reads the prefixed context where the standard one is missing', async () => {
		const { win } = offline( decoded );
		const prefixed = { webkitOfflineAudioContext: win.OfflineAudioContext };
		expect( ( await measure( prefixed, new ArrayBuffer( 8 ) ) ).gain ).toBe( gainOf( decoded ) );
	} );

	it( 'has no makeup where the context cannot render the chain', async () => {
		for ( const option of [ 'refuse', 'noCompressor', 'noSource', 'noRender', 'noGain' ] ) {
			const { win } = offline( decoded, { [ option ]: true } );
			expect( await measure( win, new ArrayBuffer( 8 ) ) ).toEqual( { gain: gainOf( decoded ), makeup: null }, option );
		}
	} );

	it( 'leaves the makeup at unity for a render that is silent or under the gate', async () => {
		const silent = offline( decoded, { render: ( d ) => new Float32Array( d.length ) } );
		expect( ( await measure( silent.win, new ArrayBuffer( 8 ) ) ).makeup ).toBe( 1 );
		const faint = offline( decoded, { render: ( d ) => d.map( ( x ) => x * 0.002 ) } );
		expect( ( await measure( faint.win, new ArrayBuffer( 8 ) ) ).makeup ).toBe( 1 );
	} );

	it( 'is unity and no makeup for a track that does not decode', async () => {
		const { win } = offline( decoded, { decodeFails: true } );
		expect( await measure( win, new ArrayBuffer( 8 ) ) ).toEqual( { gain: 1, makeup: null } );
	} );
} );

describe( 'the loudness\'s browser boot (#802)', () => {
	const file = require.resolve( '../../assets/js/loudness.js' );

	afterEach( () => {
		delete window.WaitCast;
	} );

	it( 'publishes itself on WaitCast, keeping what is already there', () => {
		const device = {};
		window.WaitCast = { device };
		runInThisContext( readFileSync( file, 'utf8' ), { filename: file } );
		expect( window.WaitCast.device ).toBe( device );
		expect( window.WaitCast.loudness.GAIN_MAX ).toBe( GAIN_MAX );
		delete window.WaitCast;
		runInThisContext( readFileSync( file, 'utf8' ), { filename: file } );
		expect( typeof window.WaitCast.loudness.measure ).toBe( 'function' );
	} );
} );
