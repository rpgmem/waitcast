/**
 * The panel's voice (#30): a chime, then the call spoken aloud.
 *
 * It hears `waitcast:call` from the panel app. The chime is drawn with Web
 * Audio (two falling tones), unless the site names an audio file in
 * `waitcastVoice.chime`. The call is spoken by the device's own voice through
 * Site PWA's `SitePwa.speak()`, from the phrase with a desk or the one without
 * (`waitcastVoice.phrases`); a device with no voice in the site's language,
 * or without the device library, plays the chime and stays quiet. The call
 * repeats as many more times as its `repeat` says, REPEAT_GAP apart, and a
 * newer call or the panel going offline (`waitcast:offline`) cancels what is
 * left. `waitcast:speaking` says when a call starts and ends, for the music
 * to pause around it.
 *
 * A browser that blocks sound until someone touches the screen (after every
 * restart, unless it runs in a kiosk mode that allows it) makes the chime or
 * the voice answer blocked: the "tap to turn on the sound" button shows, and
 * the tap plays the call that was waiting and hides it.
 *
 * A panel message (`waitcast:message`, #88) plays the chime once and says
 * nothing; a message that was already showing before a reload, or that
 * arrives while the panel is offline, plays nothing.
 *
 * An emergency notice (`waitcast:emergency`, #215) plays its level's alert
 * tone (#253, `WaitCast.alertTones`), never the chime nor the site's chime
 * file, when it arrives fresh; by its level (#217), again every `every`
 * seconds while it shows (EMERGENCY_EVERY for a notice that only says
 * `repeat`), with the level and the title spoken after the tone where the
 * level says `speak`, and keeping calls quiet until it leaves (`quiet`): it
 * cuts what was left of a call, the console still calls, and the panel
 * neither chimes nor speaks a call. Without the tones the chime stands in.
 */
( function ( root ) {
	'use strict';

	var REPEAT_MAX = 2;
	var REPEAT_GAP = 3 * 1000;
	var CHIME_LENGTH = 1100;
	var CHIME_TIMEOUT = 8 * 1000;
	var RESUME_WAIT = 400;
	var EMERGENCY_EVERY = 60 * 1000;
	// The chime's peak at full scale (#268), scaled by the call's volume
	// (#283); its two notes overlap for a moment, so each peaks a little
	// under 1 and the sum never clips.
	var CHIME_PEAK = 0.95;
	// What a call plays at when the page names no volume (#283): the
	// setting's default, below the emergency tones at full scale.
	var CALL_VOLUME = 0.9;
	var CHIME_NOTES = [
		{ at: 0, frequency: 880 },
		{ at: 0.3, frequency: 659.25 },
	];

	var TOKEN = /\{\{\s*([a-z]+)\s*\}\}/g;

	/**
	 * The words a call is spoken with.
	 *
	 * @param {Object} phrases `{ desk, alone }`, with `{{ticket}}`, `{{counter}}` and `{{service}}`.
	 * @param {Object} call    The call: `code`, `counter`, `service`.
	 * @return {string} The words.
	 */
	function phrase( phrases, call ) {
		var values = {
			ticket: call.code || '',
			counter: call.counter || '',
			service: call.service || '',
		};
		var template = ( values.counter ? phrases.desk : phrases.alone ) || '{{ticket}}';
		return String( template ).replace( TOKEN, function ( match, key ) {
			return Object.prototype.hasOwnProperty.call( values, key ) ? values[ key ] : '';
		} ).replace( /\s+/g, ' ' ).trim();
	}

	/**
	 * The call's volume, 0–1: the page's, or CALL_VOLUME when it names none.
	 *
	 * @param {*} value The configuration's value.
	 * @return {number} The volume.
	 */
	function volume( value ) {
		var level = Number( value );
		return isFinite( level ) && level > 0 && level <= 1 ? level : CALL_VOLUME;
	}

	/**
	 * How many more times a call is said, held to 0…REPEAT_MAX.
	 *
	 * @param {*} value The configuration's value.
	 * @return {number} The count.
	 */
	function repeats( value ) {
		var count = Math.floor( Number( value ) );
		return count > 0 ? Math.min( REPEAT_MAX, count ) : 0;
	}

	/**
	 * Create the voice.
	 *
	 * @param {Object} env          The environment.
	 * @param {Window} env.window   The window.
	 * @param {Object} [env.config] `waitcastVoice`: `phrases`, `chime`, `volume`.
	 * @param {Object} [env.tones]  The alert tones; `WaitCast.alertTones` when absent.
	 * @return {Object} The voice.
	 */
	function createVoice( env ) {
		var win = env.window;
		var tones = env.tones || ( win.WaitCast && win.WaitCast.alertTones ) || null;
		var doc = win.document;
		var config = env.config || {};
		var phrases = config.phrases || {};
		// The chime and the voice of a call play at this; an emergency's
		// tone and words at full scale (#283).
		var level = volume( config.volume );
		var audio = null;
		var waiting = null;
		var generation = 0;
		var offline = false;
		var timers = [];
		var urgent = null;
		var hushed = false;
		var alarm = null;

		function later( ms ) {
			return new Promise( function ( resolve ) {
				timers.push( win.setTimeout( resolve, ms ) );
			} );
		}

		function cancel() {
			generation++;
			timers.forEach( function ( id ) {
				win.clearTimeout( id );
			} );
			timers = [];
		}

		function button() {
			return doc.querySelector( '[data-wc-panel="sound"]' );
		}

		/**
		 * Tell the device page whether this load plays sound without a tap,
		 * which its automatic reload asks before it reloads a panel (#278).
		 *
		 * @param {string} state `free` or `tap`.
		 */
		function heard( state ) {
			var device = win.WaitCast && win.WaitCast.device;
			if ( device && 'function' === typeof device.sound ) {
				device.sound( state );
			}
		}

		function blocked( call ) {
			heard( 'tap' );
			waiting = call;
			var el = button();
			if ( el ) {
				el.hidden = false;
			}
		}

		function context() {
			if ( ! audio ) {
				var Context = win.AudioContext || win.webkitAudioContext;
				audio = Context ? new Context() : null;
			}
			return audio;
		}

		/**
		 * Whether the audio context runs, asking it to resume first.
		 *
		 * @param {Object} ctx The context.
		 * @return {Promise<boolean>} Whether sound may play.
		 */
		function running( ctx ) {
			if ( 'suspended' !== ctx.state ) {
				return Promise.resolve( true );
			}
			var resumed = Promise.resolve( ctx.resume ? ctx.resume() : null ).then( function () {
				return 'suspended' !== ctx.state;
			}, function () {
				return false;
			} );
			return Promise.race( [ resumed, later( RESUME_WAIT ).then( function () {
				return false;
			} ) ] );
		}

		function chimeTones( ctx, gainAt ) {
			CHIME_NOTES.forEach( function ( note ) {
				var start = ctx.currentTime + note.at;
				var oscillator = ctx.createOscillator();
				var gain = ctx.createGain();
				oscillator.type = 'sine';
				oscillator.frequency.value = note.frequency;
				gain.gain.setValueAtTime( 0.0001, start );
				gain.gain.exponentialRampToValueAtTime( CHIME_PEAK * gainAt, start + 0.02 );
				gain.gain.exponentialRampToValueAtTime( 0.0001, start + 0.8 );
				oscillator.connect( gain );
				gain.connect( ctx.destination );
				oscillator.start( start );
				oscillator.stop( start + 0.85 );
			} );
		}

		/**
		 * The site's own chime file.
		 *
		 * @return {Promise<boolean>} False when the browser blocked it.
		 */
		function file( gainAt ) {
			return new Promise( function ( resolve ) {
				var sound = new win.Audio( config.chime );
				sound.volume = gainAt;
				var settled = false;
				function done( played ) {
					if ( ! settled ) {
						settled = true;
						resolve( played );
					}
				}
				timers.push( win.setTimeout( function () {
					done( true );
				}, CHIME_TIMEOUT ) );
				sound.addEventListener( 'ended', function () {
					done( true );
				} );
				// A file that does not load is not a reason to stay silent.
				sound.addEventListener( 'error', function () {
					done( true );
				} );
				Promise.resolve( sound.play() ).catch( function ( error ) {
					done( ! ( error && 'NotAllowedError' === error.name ) );
				} );
			} );
		}

		/**
		 * Play the chime.
		 *
		 * @param {number} [gainAt] Its volume, 0–1; the call's when absent.
		 * @return {Promise<boolean>} False when the browser blocked sound.
		 */
		function chime( gainAt ) {
			var at = 'number' === typeof gainAt ? gainAt : level;
			if ( config.chime ) {
				return file( at );
			}
			var ctx = context();
			if ( ! ctx ) {
				return Promise.resolve( true );
			}
			return running( ctx ).then( function ( ok ) {
				if ( ! ok ) {
					return false;
				}
				chimeTones( ctx, at );
				return later( CHIME_LENGTH ).then( function () {
					return true;
				} );
			} );
		}

		/**
		 * Play a level's alert tone, or the chime where the tones are absent.
		 *
		 * @param {string} level The level's slug.
		 * @return {Promise<boolean>} False when the browser blocked sound.
		 */
		function tone( level ) {
			if ( ! tones ) {
				return chime( 1 );
			}
			var ctx = context();
			if ( ! ctx ) {
				return Promise.resolve( true );
			}
			return running( ctx ).then( function ( ok ) {
				if ( ! ok ) {
					return false;
				}
				return later( tones.play( ctx, level ) ).then( function () {
					return true;
				} );
			} );
		}

		/**
		 * Say the call.
		 *
		 * @param {Object} call The call.
		 * @return {Promise<boolean>} False when the browser blocked the voice.
		 */
		function say( call ) {
			return words( phrase( phrases, call ), level );
		}

		/**
		 * Speak some words through Site PWA.
		 *
		 * @param {string} text     The words.
		 * @param {number} [gainAt] Their volume, 0–1; full scale when absent.
		 * @return {Promise<boolean>} False when the browser blocked the voice.
		 */
		function words( text, gainAt ) {
			var api = win.SitePwa;
			if ( ! text || ! api || ! ( api.api >= 1 ) || 'function' !== typeof api.speak ) {
				return Promise.resolve( true );
			}
			return Promise.resolve( api.speak( text, { interrupt: true, volume: 'number' === typeof gainAt ? gainAt : 1 } ) ).then( function ( result ) {
				return ! ( result && ! result.ok && 'denied' === result.error );
			}, function () {
				return true;
			} );
		}

		function play( call, left, run ) {
			if ( run !== generation || offline ) {
				return Promise.resolve();
			}
			return chime().then( function ( played ) {
				if ( run !== generation || offline ) {
					return null;
				}
				if ( ! played ) {
					blocked( call );
					return null;
				}
				return say( call ).then( function ( spoken ) {
					if ( run !== generation ) {
						return null;
					}
					if ( ! spoken ) {
						blocked( call );
						return null;
					}
					if ( left > 0 ) {
						return later( REPEAT_GAP ).then( function () {
							return play( call, left - 1, run );
						} );
					}
					return null;
				} );
			} );
		}

		/**
		 * Chime and say a new call, cancelling what was left of the last.
		 *
		 * @param {?Object} call The call, with its `repeat`.
		 * @return {Promise} Settles when it is done.
		 */
		function announce( call ) {
			if ( ! call || ! call.code || hushed ) {
				return Promise.resolve();
			}
			cancel();
			return speaking( play( call, repeats( call.repeat ), generation ) );
		}

		/**
		 * Say `waitcast:speaking` true now and false when a run ends, unless
		 * a newer one took over, so the music (#34) resumes after the voice.
		 *
		 * @param {Promise} run The run.
		 * @return {Promise} The same run.
		 */
		function speaking( run ) {
			var mine = generation;
			tell( true );
			return run.then( function () {
				if ( mine === generation ) {
					tell( false );
				}
			} );
		}

		function tell( value ) {
			doc.dispatchEvent( new win.CustomEvent( 'waitcast:speaking', { detail: value } ) );
		}

		/**
		 * The tap that lets sound play: resume the audio, hide the button,
		 * and play the call that was waiting, once.
		 *
		 * @return {Promise} Settles when it is done.
		 */
		function unlock() {
			var el = button();
			if ( el ) {
				el.hidden = true;
			}
			var ctx = config.chime && ! ( alarm && tones ) ? null : context();
			if ( ctx && 'suspended' === ctx.state && ctx.resume ) {
				// Inside the tap, which is what lets it resume.
				ctx.resume();
			}
			var call = waiting;
			waiting = null;
			if ( hushed || ( ! call && alarm ) ) {
				return ring();
			}
			if ( ! call ) {
				return Promise.resolve();
			}
			cancel();
			return speaking( play( call, 0, generation ) );
		}

		/**
		 * Chime for a new panel message.
		 *
		 * @param {?Object} message The message, or null when it leaves.
		 * @return {Promise<void>} Settles when the chime ends.
		 */
		function notice( message ) {
			if ( ! message || ! message.fresh || offline ) {
				return Promise.resolve();
			}
			return chime().then( function () {} );
		}

		/**
		 * The emergency's tone, then its level and title where the level
		 * speaks; a blocked one shows the sound button, whose tap rings it
		 * again.
		 *
		 * @return {Promise<void>} Settles when the tone (and the words) end.
		 */
		function ring() {
			var notice = alarm;
			if ( ! notice ) {
				return Promise.resolve();
			}
			return tone( notice.level ).then( function ( played ) {
				if ( ! played ) {
					blocked( null );
					return null;
				}
				if ( ! notice.speak || notice !== alarm ) {
					return null;
				}
				var text = [ notice.label, notice.title ].map( function ( part ) {
					return String( part || '' ).trim();
				} ).filter( Boolean ).join( '. ' );
				return words( text ).then( function ( spoken ) {
					if ( ! spoken ) {
						blocked( null );
					}
				} );
			} ).then( function () {} );
		}

		/**
		 * How often a notice's tone plays again, in milliseconds: its
		 * level's `every`, EMERGENCY_EVERY for one that only says `repeat`,
		 * 0 for once.
		 *
		 * @param {Object} notice The notice.
		 * @return {number} The interval.
		 */
		function interval( notice ) {
			var every = Math.floor( Number( notice.every ) );
			if ( every > 0 ) {
				return every * 1000;
			}
			return notice.repeat ? EMERGENCY_EVERY : 0;
		}

		/**
		 * Start or stop an emergency notice: its tone now when it is fresh,
		 * and by its level again every {@link interval} while it shows and
		 * with calls quiet.
		 *
		 * @param {?Object} notice The notice, or null when it leaves.
		 * @return {Promise<void>} Settles when the first chime ends.
		 */
		function emergency( notice ) {
			if ( null !== urgent ) {
				win.clearInterval( urgent );
				urgent = null;
			}
			alarm = notice || null;
			hushed = !! ( notice && notice.quiet );
			if ( ! notice ) {
				return Promise.resolve();
			}
			if ( hushed ) {
				cancel();
				waiting = null;
				tell( false );
			}
			var every = interval( notice );
			if ( every > 0 ) {
				urgent = win.setInterval( ring, every );
			}
			return notice.fresh ? ring() : Promise.resolve();
		}

		function setOffline( shown ) {
			offline = !! shown;
			if ( offline ) {
				cancel();
				tell( false );
			}
		}

		function start() {
			// A browser that lets this page play sound starts its audio
			// running; one that waits for a tap starts it suspended.
			var ctx = context();
			if ( ctx ) {
				heard( 'suspended' === ctx.state ? 'tap' : 'free' );
			}
			doc.addEventListener( 'waitcast:call', function ( event ) {
				announce( event.detail );
			} );
			doc.addEventListener( 'waitcast:offline', function ( event ) {
				setOffline( event.detail );
			} );
			doc.addEventListener( 'waitcast:message', function ( event ) {
				notice( event.detail );
			} );
			doc.addEventListener( 'waitcast:emergency', function ( event ) {
				emergency( event.detail );
			} );
			var el = button();
			if ( el ) {
				el.addEventListener( 'click', unlock );
			}
		}

		return {
			start: start,
			announce: announce,
			notice: notice,
			emergency: emergency,
			unlock: unlock,
			offline: setOffline,
			state: function () {
				return { waiting: waiting, offline: offline, generation: generation, urgent: null !== urgent, hushed: hushed };
			},
		};
	}

	var api = {
		createVoice: createVoice,
		phrase: phrase,
		repeats: repeats,
		volume: volume,
		CALL_VOLUME: CALL_VOLUME,
		REPEAT_MAX: REPEAT_MAX,
		REPEAT_GAP: REPEAT_GAP,
		CHIME_LENGTH: CHIME_LENGTH,
		CHIME_TIMEOUT: CHIME_TIMEOUT,
		CHIME_PEAK: CHIME_PEAK,
		RESUME_WAIT: RESUME_WAIT,
		EMERGENCY_EVERY: EMERGENCY_EVERY,
	};

	if ( typeof module === 'object' && module.exports ) {
		module.exports = api;
		return;
	}

	// The settings screen plays a test call through the same voice (#283);
	// only the device page, which names `waitcastVoice`, starts one.
	root.WaitCast = root.WaitCast || {};
	root.WaitCast.voice = api;
	if ( root.waitcastVoice ) {
		createVoice( { window: root, config: root.waitcastVoice } ).start();
	}
}( typeof window !== 'undefined' ? window : this ) );
