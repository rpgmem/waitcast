/**
 * Loudness normalisation (#284, #318): one gain per sound file, so every
 * file a panel plays starts from the same loudness and the volumes set on
 * Settings → Panels → Sound apply over a known level.
 *
 * The content player measures music and videos with sound when they enter
 * its cache; the voice measures a chime file named in the settings before
 * it first plays it. Both reach this through `WaitCast.loudness`, so the
 * target, the gates and the caps are one. The voice of a call is speech
 * synthesis, which never passes through the page's audio graph, so it
 * cannot be measured here.
 */
( function ( root ) {
	'use strict';

	// The decode for a measure runs at MEASURE_RATE, enough for
	// a loudness figure at a fraction of the memory; blocks of
	// MEASURE_BLOCK seconds are gated below GATE_ABSOLUTE dBFS (silence)
	// and GATE_RELATIVE dB under the mean of the rest, and the gated mean
	// is brought to GAIN_TARGET dBFS RMS, an absolute target, so no track
	// changes another's gain. The gain never takes the peak above full
	// scale and never raises a track by more than GAIN_MAX.
	var MEASURE_RATE = 16000;
	var MEASURE_BLOCK = 0.4;
	var GATE_ABSOLUTE = -60;
	var GATE_RELATIVE = -10;
	var GAIN_TARGET = -18;
	var GAIN_MAX = 4;

	/**
	 * A decoded track's gated loudness and its peak (#284): the mean power
	 * of the blocks above the absolute gate, then of those within the
	 * relative gate of that mean, the channels averaged.
	 *
	 * @param {Float32Array[]} channels The samples, one array per channel.
	 * @param {number}         rate     Samples per second.
	 * @return {{power: number, peak: number}} Mean power (0 when nothing passed the gates) and the largest sample.
	 */
	function loudness( channels, rate ) {
		var peak = 0;
		var length = channels.length ? channels[ 0 ].length : 0;
		var size = Math.max( 1, Math.round( rate * MEASURE_BLOCK ) );
		var blocks = [];
		for ( var start = 0; start < length; start += size ) {
			var end = Math.min( length, start + size );
			var sum = 0;
			for ( var c = 0; c < channels.length; c++ ) {
				var data = channels[ c ];
				for ( var i = start; i < end; i++ ) {
					var sample = data[ i ];
					sum += sample * sample;
					var level = sample < 0 ? -sample : sample;
					if ( level > peak ) {
						peak = level;
					}
				}
			}
			blocks.push( sum / ( ( end - start ) * channels.length ) );
		}
		var floor = Math.pow( 10, GATE_ABSOLUTE / 10 );
		var loud = blocks.filter( function ( power ) {
			return power > floor;
		} );
		if ( 0 === loud.length ) {
			return { power: 0, peak: peak };
		}
		var relative = mean( loud ) * Math.pow( 10, GATE_RELATIVE / 10 );
		return {
			power: mean( loud.filter( function ( power ) {
				return power > relative;
			} ) ),
			peak: peak,
		};
	}

	function mean( list ) {
		var sum = 0;
		list.forEach( function ( value ) {
			sum += value;
		} );
		return list.length ? sum / list.length : 0;
	}

	/**
	 * The gain that brings a track to the target: 1 for silence, never
	 * past full scale at the peak, never above GAIN_MAX.
	 *
	 * @param {{power: number, peak: number}} measured What {@link loudness} found.
	 * @return {number} The gain, rounded to three decimals.
	 */
	function gainFor( measured ) {
		if ( ! measured || ! ( measured.power > 0 ) || ! ( measured.peak > 0 ) ) {
			return 1;
		}
		var gain = Math.pow( 10, GAIN_TARGET / 20 ) / Math.sqrt( measured.power );
		gain = Math.min( gain, GAIN_MAX, 1 / measured.peak );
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
	 * The gain of a decoded buffer, at whatever rate it was decoded: the
	 * content measures at MEASURE_RATE, the chime at its context's (#318).
	 *
	 * @param {AudioBuffer} decoded The buffer.
	 * @return {number} The gain.
	 */
	function gainOf( decoded ) {
		var channels = [];
		for ( var c = 0; c < decoded.numberOfChannels; c++ ) {
			channels.push( decoded.getChannelData( c ) );
		}
		return gainFor( loudness( channels, decoded.sampleRate ) );
	}

	/**
	 * Decode a file at MEASURE_RATE and work out its gain: null where the
	 * device has no Web Audio, so nothing is stored and nothing retried,
	 * and 1 for a file it cannot decode, kept so it is not decoded again.
	 *
	 * @param {Window}      win    The window.
	 * @param {ArrayBuffer} buffer The file.
	 * @return {Promise<?number>} The gain.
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
		} ).then( gainOf ).catch( function () {
			return 1;
		} );
	}

	var api = {
		MEASURE_RATE: MEASURE_RATE,
		GAIN_TARGET: GAIN_TARGET,
		GAIN_MAX: GAIN_MAX,
		loudness: loudness,
		gainFor: gainFor,
		gainOf: gainOf,
		parseGain: parseGain,
		measure: measure,
	};

	if ( typeof module === 'object' && module.exports ) {
		module.exports = api;
		return;
	}

	root.WaitCast = root.WaitCast || {};
	root.WaitCast.loudness = api;
}( typeof window !== 'undefined' ? window : this ) );
