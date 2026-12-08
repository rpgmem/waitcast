/**
 * The alert tone of each emergency level (#253), drawn with Web Audio.
 *
 * A call and a panel message keep the chime; an emergency notice plays the
 * tone of its level instead, so a person in the room tells them apart by
 * ear. The levels differ by rhythm, not only by pitch, and grow in
 * insistence: one soft tone (green), two rising tones twice (yellow), quick
 * beeps in three threes (orange), a high-low tone (red) and a rising sweep
 * (purple). None copies the fire-alarm evacuation pattern (temporal-3),
 * which a panel must not imitate. No file ships and nothing is fetched, so
 * the tones play offline.
 *
 * The panel's voice plays them on a notice, and the Emergency notice form
 * lets a manager hear each one before sending; both reach them through
 * `WaitCast.alertTones`.
 */
( function ( root ) {
	'use strict';

	// Full scale, over music at 80% (#268); a pattern's notes never overlap,
	// so one note at 1 never clips.
	var PEAK = 1;
	var TAIL = 0.15;
	var FALLBACK = 'red';

	/**
	 * Each level's notes: when it starts (s), its frequency (Hz), where it
	 * glides to (`to`, Hz, optional), how long it lasts (s) and its wave.
	 */
	var PATTERNS = {
		green: [
			{ at: 0, frequency: 440, length: 0.7, wave: 'sine' },
		],
		yellow: [
			{ at: 0, frequency: 523.25, length: 0.3, wave: 'sine' },
			{ at: 0.35, frequency: 659.25, length: 0.45, wave: 'sine' },
			{ at: 1.1, frequency: 523.25, length: 0.3, wave: 'sine' },
			{ at: 1.45, frequency: 659.25, length: 0.45, wave: 'sine' },
		],
		orange: beeps( [ 0, 0.2, 0.4, 1.1, 1.3, 1.5, 2.2, 2.4, 2.6 ], 988, 0.12, 'triangle' ),
		red: alternate( 10, 960, 770, 0.45, 'square' ),
		purple: sweeps( 4, 500, 1200, 1.6, 2, 'sawtooth' ),
	};

	function beeps( starts, frequency, length, wave ) {
		return starts.map( function ( at ) {
			return { at: at, frequency: frequency, length: length, wave: wave };
		} );
	}

	function alternate( count, high, low, length, wave ) {
		var notes = [];
		for ( var i = 0; i < count; i++ ) {
			notes.push( { at: i * length, frequency: 0 === i % 2 ? high : low, length: length, wave: wave } );
		}
		return notes;
	}

	function sweeps( count, from, to, length, gap, wave ) {
		var notes = [];
		for ( var i = 0; i < count; i++ ) {
			notes.push( { at: i * gap, frequency: from, to: to, length: length, wave: wave } );
		}
		return notes;
	}

	/**
	 * The level whose tone plays: the one named, or red for a name the
	 * panel does not know, which is how a notice without a level reads.
	 *
	 * @param {*} level The level's slug.
	 * @return {string} A slug of PATTERNS.
	 */
	function known( level ) {
		return Object.prototype.hasOwnProperty.call( PATTERNS, level ) ? level : FALLBACK;
	}

	/**
	 * A level's notes.
	 *
	 * @param {*} level The level's slug.
	 * @return {Array<Object>} The notes.
	 */
	function notes( level ) {
		return PATTERNS[ known( level ) ];
	}

	/**
	 * How long a level's tone lasts, in milliseconds.
	 *
	 * @param {*} level The level's slug.
	 * @return {number} The length.
	 */
	function duration( level ) {
		var end = 0;
		notes( level ).forEach( function ( note ) {
			end = Math.max( end, note.at + note.length );
		} );
		return Math.round( ( end + TAIL ) * 1000 );
	}

	/**
	 * Schedule a level's tone on an audio context that runs.
	 *
	 * @param {Object} ctx   The audio context.
	 * @param {*}      level The level's slug.
	 * @return {number} How long it lasts, in milliseconds.
	 */
	function play( ctx, level ) {
		var now = ctx.currentTime;
		notes( level ).forEach( function ( note ) {
			var start = now + note.at;
			var end = start + note.length;
			var oscillator = ctx.createOscillator();
			var gain = ctx.createGain();
			oscillator.type = note.wave;
			oscillator.frequency.value = note.frequency;
			if ( note.to && oscillator.frequency.linearRampToValueAtTime ) {
				oscillator.frequency.setValueAtTime( note.frequency, start );
				oscillator.frequency.linearRampToValueAtTime( note.to, end );
			}
			gain.gain.setValueAtTime( 0.0001, start );
			gain.gain.exponentialRampToValueAtTime( PEAK, start + 0.02 );
			gain.gain.setValueAtTime( PEAK, Math.max( start + 0.02, end - 0.05 ) );
			gain.gain.exponentialRampToValueAtTime( 0.0001, end );
			oscillator.connect( gain );
			gain.connect( ctx.destination );
			oscillator.start( start );
			oscillator.stop( end + 0.02 );
		} );
		return duration( level );
	}

	/**
	 * Wire the form's Listen buttons (`data-wc-listen="<level>"`): each tap
	 * makes or resumes the context inside the tap, which is what lets it
	 * sound, and plays that level's tone.
	 *
	 * @param {Window} win The window.
	 * @return {Function} Takes the listener off again.
	 */
	function listen( win ) {
		var ctx = null;
		function heard( event ) {
			var el = event.target && event.target.closest ? event.target.closest( '[data-wc-listen]' ) : null;
			if ( ! el ) {
				return;
			}
			event.preventDefault();
			if ( ! ctx ) {
				var Context = win.AudioContext || win.webkitAudioContext;
				ctx = Context ? new Context() : null;
			}
			if ( ! ctx ) {
				return;
			}
			if ( 'suspended' === ctx.state && ctx.resume ) {
				ctx.resume();
			}
			play( ctx, el.getAttribute( 'data-wc-listen' ) );
		}
		win.document.addEventListener( 'click', heard );
		return function () {
			win.document.removeEventListener( 'click', heard );
		};
	}

	var api = {
		PATTERNS: PATTERNS,
		PEAK: PEAK,
		known: known,
		notes: notes,
		duration: duration,
		play: play,
		listen: listen,
	};

	if ( typeof module === 'object' && module.exports ) {
		module.exports = api;
		return;
	}

	root.WaitCast = root.WaitCast || {};
	root.WaitCast.alertTones = api;
	if ( root.document && root.document.querySelector( '[data-wc-listen]' ) ) {
		listen( root );
	}
}( typeof window !== 'undefined' ? window : this ) );
