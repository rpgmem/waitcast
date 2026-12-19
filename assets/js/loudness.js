/**
 * Loudness normalisation (#284, #318, #324): one gain per sound file, so
 * every file a panel plays starts from the same loudness and the volumes
 * set on Devices → Panel defaults → Sound apply over a known level.
 *
 * The content player measures music and videos with sound when they enter
 * its cache; the voice measures a chime file named in the settings before
 * it first plays it. Both reach this through `WaitCast.loudness`, so the
 * target, the gates and the caps are one. The voice of a call is speech
 * synthesis, which never passes through the page's audio graph, so it
 * cannot be measured here.
 *
 * The loudness is ITU-R BS.1770's integrated loudness (#324): the samples
 * go through the K-weighting filter, 400 ms blocks overlapping by 75 % are
 * gated at an absolute GATE_ABSOLUTE LUFS and GATE_RELATIVE LU under the
 * mean of the rest, and the gated mean is brought to GAIN_TARGET LUFS, an
 * absolute target, so no track changes another's gain. The gain never
 * takes the true peak, read 4× oversampled, above CEILING dBTP and never
 * raises a track by more than GAIN_MAX.
 *
 * Music and videos with sound then play through a gentle compressor
 * (COMPRESSOR), which narrows a wide track's range; the Web Audio
 * compressor adds a makeup gain of its own, so each file is also rendered
 * through it once, offline, and the gain that brings the result back to
 * the target is kept with the file ({@link measure}).
 */
( function ( root ) {
	'use strict';

	// The decode for a measure runs at MEASURE_RATE, enough for a loudness
	// figure at a fraction of the memory.
	var MEASURE_RATE = 16000;
	var MEASURE_BLOCK = 0.4;
	var MEASURE_STEP = 0.1;
	var GATE_ABSOLUTE = -70;
	var GATE_RELATIVE = -10;
	var GAIN_TARGET = -18;
	var GAIN_MAX = 4;
	var CEILING = -1;
	var OVERSAMPLE = 4;

	// The interpolation filter for the true peak: a Hann-windowed sinc of
	// INTERPOLATION_TAPS on each side of the point.
	var INTERPOLATION_TAPS = 8;

	// Which measurement a stored gain came from: a file measured by an
	// older one is measured again from the cache.
	var METHOD = 2;

	// The compressor music and videos with sound play through (#324):
	// gentle, above the loud passages of a track at the target only.
	var COMPRESSOR = {
		threshold: -20,
		knee: 10,
		ratio: 3,
		attack: 0.01,
		release: 0.25,
	};
	var MAKEUP_MIN = 0.25;
	var MAKEUP_MAX = 4;

	/**
	 * The two biquads of BS.1770's K-weighting at a sample rate: the high
	 * shelf, then the high pass, as libebur128 derives them for any rate.
	 *
	 * @param {number} rate Samples per second.
	 * @return {Array<{b: number[], a: number[]}>} The two stages.
	 */
	function kFilter( rate ) {
		var k = Math.tan( Math.PI * 1681.974450955533 / rate );
		var q = 0.7071752369554196;
		var vh = Math.pow( 10, 3.999843853973347 / 20 );
		var vb = Math.pow( vh, 0.4996667741545416 );
		var a0 = 1 + k / q + k * k;
		var shelf = {
			b: [ ( vh + vb * k / q + k * k ) / a0, 2 * ( k * k - vh ) / a0, ( vh - vb * k / q + k * k ) / a0 ],
			a: [ 2 * ( k * k - 1 ) / a0, ( 1 - k / q + k * k ) / a0 ],
		};
		k = Math.tan( Math.PI * 38.13547087602444 / rate );
		q = 0.5003270373238773;
		a0 = 1 + k / q + k * k;
		var pass = {
			b: [ 1, -2, 1 ],
			a: [ 2 * ( k * k - 1 ) / a0, ( 1 - k / q + k * k ) / a0 ],
		};
		return [ shelf, pass ];
	}

	/**
	 * The running sum of a channel's K-weighted squares, so any block's
	 * energy is one subtraction.
	 *
	 * @param {Float32Array} data   The samples.
	 * @param {Array}        stages The filter.
	 * @return {Float64Array} Sums, one longer than the channel.
	 */
	function weightedSums( data, stages ) {
		var sums = new Float64Array( data.length + 1 );
		var s = stages[ 0 ];
		var p = stages[ 1 ];
		var x1 = 0;
		var x2 = 0;
		var y1 = 0;
		var y2 = 0;
		var z1 = 0;
		var z2 = 0;
		for ( var i = 0; i < data.length; i++ ) {
			var x = data[ i ];
			var y = s.b[ 0 ] * x + s.b[ 1 ] * x1 + s.b[ 2 ] * x2 - s.a[ 0 ] * y1 - s.a[ 1 ] * y2;
			x2 = x1;
			x1 = x;
			var z = p.b[ 0 ] * y + p.b[ 1 ] * y1 + p.b[ 2 ] * y2 - p.a[ 0 ] * z1 - p.a[ 1 ] * z2;
			y2 = y1;
			y1 = y;
			z2 = z1;
			z1 = z;
			sums[ i + 1 ] = sums[ i ] + z * z;
		}
		return sums;
	}

	/**
	 * A decoded track's integrated loudness and its true peak (#324). A
	 * mono file counts as played on both speakers, so it reads as the same
	 * track in stereo; a track shorter than a block is one block.
	 *
	 * @param {Float32Array[]} channels The samples, one array per channel.
	 * @param {number}         rate     Samples per second.
	 * @return {{lufs: ?number, peak: number}} The loudness (null when nothing passed the gates) and the true peak.
	 */
	function loudness( channels, rate ) {
		var length = channels.length ? channels[ 0 ].length : 0;
		var peak = truePeak( channels );
		if ( 0 === length ) {
			return { lufs: null, peak: peak };
		}
		var stages = kFilter( rate );
		var sums = channels.map( function ( data ) {
			return weightedSums( data, stages );
		} );
		var size = Math.min( length, Math.max( 1, Math.round( rate * MEASURE_BLOCK ) ) );
		var step = Math.max( 1, Math.round( rate * MEASURE_STEP ) );
		var weight = 2 / channels.length;
		var blocks = [];
		for ( var start = 0; start + size <= length; start += step ) {
			var energy = 0;
			for ( var c = 0; c < sums.length; c++ ) {
				energy += sums[ c ][ start + size ] - sums[ c ][ start ];
			}
			blocks.push( energy * weight / size );
		}
		var loud = blocks.filter( function ( power ) {
			return lufsOf( power ) > GATE_ABSOLUTE;
		} );
		if ( 0 === loud.length ) {
			return { lufs: null, peak: peak };
		}
		var relative = lufsOf( mean( loud ) ) + GATE_RELATIVE;
		var kept = loud.filter( function ( power ) {
			return lufsOf( power ) > relative;
		} );
		return { lufs: lufsOf( mean( kept ) ), peak: peak };
	}

	function lufsOf( power ) {
		return power > 0 ? -0.691 + 10 * Math.log10( power ) : -Infinity;
	}

	function mean( list ) {
		var sum = 0;
		list.forEach( function ( value ) {
			sum += value;
		} );
		return list.length ? sum / list.length : 0;
	}

	/**
	 * The interpolation taps for each point between two samples, each
	 * phase summing to one.
	 *
	 * @return {number[][]} OVERSAMPLE - 1 phases of 2 × INTERPOLATION_TAPS taps.
	 */
	function phases() {
		var list = [];
		for ( var p = 1; p < OVERSAMPLE; p++ ) {
			var taps = [];
			var sum = 0;
			for ( var k = 1 - INTERPOLATION_TAPS; k <= INTERPOLATION_TAPS; k++ ) {
				var t = k - p / OVERSAMPLE;
				var sinc = Math.sin( Math.PI * t ) / ( Math.PI * t );
				var tap = sinc * 0.5 * ( 1 + Math.cos( Math.PI * t / INTERPOLATION_TAPS ) );
				taps.push( tap );
				sum += tap;
			}
			list.push( taps.map( function ( tap ) {
				return tap / sum;
			} ) );
		}
		return list;
	}

	var PHASES = phases();

	/**
	 * The true peak of a track, read OVERSAMPLE times between samples
	 * (#324). Points are worked out only where a neighbouring sample is at
	 * least half the sample peak: far below it, a point between them
	 * cannot come near the peak.
	 *
	 * @param {Float32Array[]} channels The samples.
	 * @return {number} The largest level, linear.
	 */
	function truePeak( channels ) {
		var sample = 0;
		channels.forEach( function ( data ) {
			for ( var i = 0; i < data.length; i++ ) {
				var level = data[ i ] < 0 ? -data[ i ] : data[ i ];
				if ( level > sample ) {
					sample = level;
				}
			}
		} );
		var peak = sample;
		var near = sample / 2;
		channels.forEach( function ( data ) {
			var length = data.length;
			for ( var i = 0; i + 1 < length; i++ ) {
				var here = data[ i ] < 0 ? -data[ i ] : data[ i ];
				var next = data[ i + 1 ] < 0 ? -data[ i + 1 ] : data[ i + 1 ];
				if ( here < near && next < near ) {
					continue;
				}
				for ( var p = 0; p < PHASES.length; p++ ) {
					var taps = PHASES[ p ];
					var value = 0;
					for ( var k = 0; k < taps.length; k++ ) {
						var at = i + k + 1 - INTERPOLATION_TAPS;
						if ( at >= 0 && at < length ) {
							value += data[ at ] * taps[ k ];
						}
					}
					value = value < 0 ? -value : value;
					if ( value > peak ) {
						peak = value;
					}
				}
			}
		} );
		return peak;
	}

	/**
	 * The gain that brings a track to the target: 1 for silence, never
	 * past the ceiling at the true peak, never above GAIN_MAX.
	 *
	 * @param {{lufs: ?number, peak: number}} measured What {@link loudness} found.
	 * @return {number} The gain, rounded down to three decimals.
	 */
	function gainFor( measured ) {
		if ( ! measured || null === measured.lufs || ! isFinite( measured.lufs ) || ! ( measured.peak > 0 ) ) {
			return 1;
		}
		var gain = Math.pow( 10, ( GAIN_TARGET - measured.lufs ) / 20 );
		gain = Math.min( gain, GAIN_MAX, Math.pow( 10, CEILING / 20 ) / measured.peak );
		return Math.max( 0.001, Math.floor( gain * 1000 ) / 1000 );
	}

	/**
	 * A stored gain, or 1 when the header is missing or out of range.
	 *
	 * @param {*} value The header's value.
	 * @return {number} The gain.
	 */
	function parseGain( value ) {
		var gain = Number( value );
		return null !== value && '' !== value && isFinite( gain ) && gain > 0 && gain <= GAIN_MAX ? gain : 1;
	}

	/**
	 * A stored makeup gain, or null when the header is missing or out of
	 * range, which plays the file without the compressor.
	 *
	 * @param {*} value The header's value.
	 * @return {?number} The gain.
	 */
	function parseMakeup( value ) {
		var gain = Number( value );
		return null !== value && '' !== value && isFinite( gain ) && gain >= MAKEUP_MIN && gain <= MAKEUP_MAX ? gain : null;
	}

	function channelsOf( buffer ) {
		var channels = [];
		for ( var c = 0; c < buffer.numberOfChannels; c++ ) {
			channels.push( buffer.getChannelData( c ) );
		}
		return channels;
	}

	/**
	 * The gain of a decoded buffer, at whatever rate it was decoded: the
	 * content measures at MEASURE_RATE, the chime at its context's (#318).
	 *
	 * @param {AudioBuffer} decoded The buffer.
	 * @return {number} The gain.
	 */
	function gainOf( decoded ) {
		return gainFor( loudness( channelsOf( decoded ), decoded.sampleRate ) );
	}

	/**
	 * The compressor music and videos with sound play through, set to
	 * COMPRESSOR; null where the context cannot make one.
	 *
	 * @param {BaseAudioContext} context The context.
	 * @return {?DynamicsCompressorNode} The node.
	 */
	function compressor( context ) {
		if ( ! context || 'function' !== typeof context.createDynamicsCompressor ) {
			return null;
		}
		try {
			var node = context.createDynamicsCompressor();
			Object.keys( COMPRESSOR ).forEach( function ( name ) {
				node[ name ].value = COMPRESSOR[ name ];
			} );
			return node;
		} catch {
			return null;
		}
	}

	/**
	 * Settle with what an offline context renders, whichever way it says.
	 *
	 * @param {OfflineAudioContext} context The context.
	 * @return {Promise<AudioBuffer>} The rendered buffer.
	 */
	function render( context ) {
		return new Promise( function ( resolve, reject ) {
			context.oncomplete = function ( event ) {
				resolve( event.renderedBuffer );
			};
			var pending = context.startRendering();
			if ( pending && 'function' === typeof pending.then ) {
				pending.then( resolve, reject );
			}
		} );
	}

	/**
	 * The gain after the compressor that brings a file, at its gain, back
	 * to the target (#324): the file is rendered once through the gain and
	 * the compressor, and the result measured. Null where the device cannot
	 * render it, which plays the file without the compressor.
	 *
	 * @param {Window}      win     The window.
	 * @param {AudioBuffer} decoded The decoded file.
	 * @param {number}      gain    Its gain.
	 * @return {Promise<?number>} The makeup gain.
	 */
	function makeup( win, decoded, gain ) {
		var Offline = win.OfflineAudioContext || win.webkitOfflineAudioContext;
		var context;
		try {
			context = new Offline( decoded.numberOfChannels, decoded.length, decoded.sampleRate );
		} catch {
			return Promise.resolve( null );
		}
		var squeeze = compressor( context );
		if ( ! squeeze || 'function' !== typeof context.createBufferSource || 'function' !== typeof context.startRendering ) {
			return Promise.resolve( null );
		}
		try {
			var source = context.createBufferSource();
			source.buffer = decoded;
			var level = context.createGain();
			level.gain.value = gain;
			source.connect( level );
			level.connect( squeeze );
			squeeze.connect( context.destination );
			source.start( 0 );
		} catch {
			return Promise.resolve( null );
		}
		return render( context ).then( function ( rendered ) {
			var measured = loudness( channelsOf( rendered ), rendered.sampleRate );
			if ( null === measured.lufs || ! ( measured.peak > 0 ) ) {
				return 1;
			}
			var back = Math.pow( 10, ( GAIN_TARGET - measured.lufs ) / 20 );
			back = Math.min( back, Math.pow( 10, CEILING / 20 ) / measured.peak );
			back = Math.min( MAKEUP_MAX, Math.max( MAKEUP_MIN, back ) );
			return Math.floor( back * 1000 ) / 1000;
		} ).catch( function () {
			return null;
		} );
	}

	/**
	 * Decode a file at MEASURE_RATE and work out its gain and the makeup
	 * after the compressor: null where the device has no Web Audio, so
	 * nothing is stored and nothing retried, and a gain of 1 with no makeup
	 * for a file it cannot decode, kept so it is not decoded again.
	 *
	 * @param {Window}      win    The window.
	 * @param {ArrayBuffer} buffer The file.
	 * @return {Promise<?{gain: number, makeup: ?number}>} What to keep with the file.
	 */
	function measure( win, buffer ) {
		var Offline = win.OfflineAudioContext || win.webkitOfflineAudioContext;
		if ( 'function' !== typeof Offline ) {
			return Promise.resolve( null );
		}
		return new Promise( function ( resolve, reject ) {
			var context = new Offline( 1, 1, MEASURE_RATE );
			var pending = context.decodeAudioData( buffer, resolve, reject );
			if ( pending && 'function' === typeof pending.then ) {
				pending.then( resolve, reject );
			}
		} ).then( function ( decoded ) {
			var gain = gainOf( decoded );
			return makeup( win, decoded, gain ).then( function ( back ) {
				return { gain: gain, makeup: back };
			} );
		} ).catch( function () {
			return { gain: 1, makeup: null };
		} );
	}

	var api = {
		MEASURE_RATE: MEASURE_RATE,
		GAIN_TARGET: GAIN_TARGET,
		GAIN_MAX: GAIN_MAX,
		CEILING: CEILING,
		METHOD: METHOD,
		COMPRESSOR: COMPRESSOR,
		MAKEUP_MIN: MAKEUP_MIN,
		MAKEUP_MAX: MAKEUP_MAX,
		loudness: loudness,
		truePeak: truePeak,
		gainFor: gainFor,
		gainOf: gainOf,
		parseGain: parseGain,
		parseMakeup: parseMakeup,
		compressor: compressor,
		measure: measure,
	};

	if ( typeof module === 'object' && module.exports ) {
		module.exports = api;
		return;
	}

	root.WaitCast = root.WaitCast || {};
	root.WaitCast.loudness = api;
}( typeof window !== 'undefined' ? window : this ) );
