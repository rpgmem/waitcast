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
 *
 * A new-ticket alert (`waitcast:wake`, #546) plays its own sound, two soft
 * rising notes drawn here (never the call's chime nor the chime file), then
 * says its text once, then the two notes again, at the chime's volume. Like
 * a call it says `waitcast:speaking`, a newer call cuts it, and an emergency
 * that keeps calls quiet keeps it quiet too.
 *
 * A test from the Sound card (`waitcast:sound-test`, #321) plays one sound
 * once: the voice's phrase with `config.test` as its ticket, the chime at
 * the level the test names, or the red emergency tone; the content's test
 * is the content player's. A blocked one shows the sound button, whose tap
 * plays it.
 */
( function ( root ) {
	'use strict';

	var REPEAT_MAX = 2;
	var REPEAT_GAP = 3 * 1000;
	var CHIME_LENGTH = 1100;
	var CHIME_TIMEOUT = 8 * 1000;
	var RESUME_WAIT = 400;
	var EMERGENCY_EVERY = 60 * 1000;
	// The level whose tone the Sound card's test plays (#321): the loudest
	// pattern a panel plays, which is what the room must hear.
	var TEST_LEVEL = 'red';
	// The chime's peak at full scale (#268), scaled by the chime volume
	// (#283, #320); its two notes overlap for a moment, so each peaks a little
	// under 1 and the sum never clips.
	var CHIME_PEAK = 0.95;
	// What a call's chime plays at when the page names no volume (#283): the
	// setting's default. The voice is the reference and speaks at full
	// scale (#320): speech synthesis can only be lowered.
	var CHIME_VOLUME = 0.9;
	var CHIME_NOTES = [
		{ at: 0, frequency: 880 },
		{ at: 0.3, frequency: 659.25 },
	];

	// The new-ticket alert's sound (#546): two soft notes rising a fourth,
	// so it reads as "look up", never as a call's falling chime.
	var WAKE_NOTES = [
		{ at: 0, frequency: 587.33 },
		{ at: 0.35, frequency: 783.99 },
	];
	var WAKE_PEAK = 0.6;
	var WAKE_LENGTH = 1300;

	// The device's failure counter (#688), read when it is first needed, so
	// the voice does not depend on loading after the device script (#774);
	// the settings screen lends the voice for its sound test without the
	// device, and reports nothing.
	function LastHour( count, ago ) {
		var real = 'undefined' !== typeof module && module.exports ? require( './device.js' ).lastHour : root.WaitCast && root.WaitCast.lastHour;
		if ( real ) {
			return real( count, ago );
		}
		return {
			add: function () {},
			fields: function () {
				return {};
			},
		};
	}
	var TOKEN = /\{\{\s*([a-z]+)\s*\}\}/g;

	/**
	 * A ticket's code as it is spoken (#504): one character at a time, so
	 * a level's letter and the service's (`SA001`) are never read as a word
	 * and the digits never as one number.
	 *
	 * @param {string} code The code.
	 * @return {string} The characters, spaced.
	 */
	function spell( code ) {
		return String( code ).replace( /\s+/g, '' ).split( '' ).join( ' ' );
	}

	/**
	 * The words a call is spoken with. The sector is said by its name, never
	 * its code (#589): where the phrase has no `{{sector}}`, the name comes
	 * first ("Human Resources, ticket 1 2, desk 3").
	 *
	 * @param {Object} phrases `{ desk, alone }`, with `{{ticket}}`, `{{counter}}`, `{{service}}` and `{{sector}}`.
	 * @param {Object} call    The call: `code`, `voiced` (the code without its sector, #569), `counter`, `service`, `sector` (the sector's name, where the panel says it).
	 * @return {string} The words.
	 */
	function phrase( phrases, call ) {
		var values = {
			ticket: spell( call.voiced || call.code || '' ),
			counter: call.counter || '',
			service: call.service || '',
			sector: call.sector || '',
		};
		var template = String( ( values.counter ? phrases.desk : phrases.alone ) || '{{ticket}}' );
		if ( values.sector && ! /\{\{\s*sector\s*\}\}/.test( template ) ) {
			template = '{{sector}}, ' + template;
		}
		return template.replace( TOKEN, function ( match, key ) {
			return Object.prototype.hasOwnProperty.call( values, key ) ? values[ key ] : '';
		} ).replace( /\s+/g, ' ' ).trim();
	}

	/**
	 * The chime volume, 0–1: the page's, or CHIME_VOLUME when it names none.
	 *
	 * @param {*} value The configuration's value.
	 * @return {number} The volume.
	 */
	function volume( value ) {
		var level = Number( value );
		return isFinite( level ) && level > 0 && level <= 1 ? level : CHIME_VOLUME;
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
	 * @param {Object} [env.config] `waitcastVoice`: `phrases`, `chime`, `volume`, `test`.
	 * @param {Object} [env.tones]  The alert tones; `WaitCast.alertTones` when absent.
	 * @param {Object} [env.loudness] The measurement; `WaitCast.loudness` when absent (#318).
	 * @param {Function} [env.fetch]  The fetch for a chime file; the window's when absent.
	 * @return {Object} The voice.
	 */
	function createVoice( env ) {
		var win = env.window;
		var tones = env.tones || ( win.WaitCast && win.WaitCast.alertTones ) || null;
		var doc = win.document;
		var config = env.config || {};
		var phrases = config.phrases || {};
		// A call's chime plays at this; its voice, an emergency's tone and
		// words at full scale (#283, #320).
		var level = volume( config.volume );
		var audio = null;
		var waiting = null;
		var generation = 0;
		var offline = false;
		var timers = [];
		var urgent = null;
		var hushed = false;
		var silent = LastHour( 'voice_failures', 'voice_failure_ago' );
		var waitingTest = null;
		var alarm = null;
		// The chime file, fetched and decoded once with its normalising gain
		// (#318): a promise of `{ buffer, gain }`, or of null where it plays
		// through an element instead.
		var chimeFile = null;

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
		 * Play the new-ticket alert's two notes (#546).
		 *
		 * @return {Promise<boolean>} False when the browser blocked sound.
		 */
		function wakeTones() {
			var ctx = context();
			if ( ! ctx ) {
				return Promise.resolve( true );
			}
			return running( ctx ).then( function ( ok ) {
				if ( ! ok ) {
					return false;
				}
				WAKE_NOTES.forEach( function ( note ) {
					var start = ctx.currentTime + note.at;
					var oscillator = ctx.createOscillator();
					var gain = ctx.createGain();
					oscillator.type = 'sine';
					oscillator.frequency.value = note.frequency;
					gain.gain.setValueAtTime( 0.0001, start );
					gain.gain.exponentialRampToValueAtTime( WAKE_PEAK * level, start + 0.08 );
					gain.gain.exponentialRampToValueAtTime( 0.0001, start + 0.9 );
					oscillator.connect( gain );
					gain.connect( ctx.destination );
					oscillator.start( start );
					oscillator.stop( start + 0.95 );
				} );
				return later( WAKE_LENGTH ).then( function () {
					return true;
				} );
			} );
		}

		/**
		 * The new-ticket alert (#546): its notes, its text once, its notes
		 * again, cutting what was left of a call.
		 *
		 * @param {?Object} alert `{ id, text }`.
		 * @return {Promise} Settles when it is done.
		 */
		function wake( alert ) {
			if ( ! alert || hushed || offline ) {
				return Promise.resolve();
			}
			cancel();
			var run = generation;
			return speaking( wakeTones().then( function ( played ) {
				if ( ! played ) {
					blocked( null );
					return false;
				}
				// A newer call cancels the notes' timer, so this runs only
				// while the alert is still the latest.
				return words( String( alert.text || '' ), 1 );
			} ).then( function ( spoken ) {
				if ( false === spoken ) {
					return null;
				}
				return run === generation ? wakeTones() : null;
			} ) );
		}

		/**
		 * The chime file decoded, with the gain that brings it to the
		 * content's loudness (#318). Null without Web Audio, `fetch` or the
		 * measurement, or when the file cannot be decoded; a failed fetch is
		 * asked again at the next chime, since the site may be back.
		 *
		 * @return {Promise<?{buffer: AudioBuffer, gain: number}>} The chime.
		 */
		function loadChime() {
			if ( chimeFile ) {
				return chimeFile;
			}
			var ctx = context();
			var normal = env.loudness || ( win.WaitCast && win.WaitCast.loudness ) || null;
			var get = env.fetch || ( 'function' === typeof win.fetch ? win.fetch.bind( win ) : null );
			if ( ! ctx || 'function' !== typeof ctx.decodeAudioData || ! normal || ! get ) {
				chimeFile = Promise.resolve( null );
				return chimeFile;
			}
			chimeFile = Promise.resolve( get( config.chime, { credentials: 'same-origin' } ) ).then( function ( response ) {
				if ( ! response || ! response.ok ) {
					throw new Error( 'fetch' );
				}
				return response.arrayBuffer();
			} ).then( function ( data ) {
				return new Promise( function ( resolve, reject ) {
					var pending = ctx.decodeAudioData( data, resolve, reject );
					if ( pending && 'function' === typeof pending.then ) {
						pending.then( resolve, reject );
					}
				} ).then( function ( decoded ) {
					return { buffer: decoded, gain: normal.gainOf( decoded ) };
				}, function () {
					return null;
				} );
			}, function () {
				chimeFile = null;
				return null;
			} );
			return chimeFile;
		}

		/**
		 * The site's own chime file, normalised and played through a gain
		 * node, which also sets its level where a device ignores an
		 * element's volume (iOS, #301); through an element where it cannot
		 * be decoded.
		 *
		 * @param {number} gainAt The chime volume, 0–1.
		 * @return {Promise<boolean>} False when the browser blocked it.
		 */
		function file( gainAt ) {
			return loadChime().then( function ( loaded ) {
				if ( ! loaded ) {
					return element( gainAt );
				}
				var ctx = context();
				return running( ctx ).then( function ( ok ) {
					if ( ! ok ) {
						return false;
					}
					return new Promise( function ( resolve ) {
						var settled = false;
						function done() {
							if ( ! settled ) {
								settled = true;
								resolve( true );
							}
						}
						var source = ctx.createBufferSource();
						var gain = ctx.createGain();
						source.buffer = loaded.buffer;
						// The gain never takes the file's peak past full scale (#284).
						gain.gain.value = loaded.gain * gainAt;
						source.connect( gain );
						gain.connect( ctx.destination );
						source.onended = done;
						timers.push( win.setTimeout( done, CHIME_TIMEOUT ) );
						source.start();
					} );
				} );
			} );
		}

		/**
		 * The chime file through an element, as before #318.
		 *
		 * @param {number} gainAt The chime volume, 0–1.
		 * @return {Promise<boolean>} False when the browser blocked it.
		 */
		function element( gainAt ) {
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
			return words( phrase( phrases, call ), 1 );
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
				if ( result && ! result.ok && 'failed' === result.error ) {
					silent.add();
				}
				return ! ( result && ! result.ok && 'denied' === result.error );
			}, function () {
				silent.add();
				return true;
			} );
		}

		/**
		 * What the voice adds to the device's health report: the words of
		 * the last hour Site PWA took and could not say (`failed`, or a
		 * throw), with the seconds since the last. A refusal before a tap
		 * (`denied`), a call cut by the next (`cancelled`) and no voice at
		 * all (`unsupported`, reported as `voice`) are not counted.
		 *
		 * @return {Object} The fields.
		 */
		function health() {
			return silent.fields();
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
			// A chime file plays through the context too (#318).
			var ctx = context();
			if ( ctx && 'suspended' === ctx.state && ctx.resume ) {
				// Inside the tap, which is what lets it resume.
				ctx.resume();
			}
			var call = waiting;
			waiting = null;
			if ( waitingTest ) {
				var pending = waitingTest;
				waitingTest = null;
				return test( pending );
			}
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

		/**
		 * Play a test from the Sound card (#321), once, cutting what was
		 * left of a call; the content holds until `waitcast:speaking` says
		 * false.
		 *
		 * @param {?Object} detail `{ what, chime }`, the chime a percent.
		 * @return {Promise} Settles when it is done.
		 */
		function test( detail ) {
			var what = detail ? detail.what : '';
			var play;
			if ( 'voice' === what ) {
				play = function () {
					return words( phrase( phrases, { code: config.test || 'A012', counter: '1' } ), 1 );
				};
			} else if ( 'chime' === what ) {
				play = function () {
					return chime( volume( Number( detail.chime ) / 100 ) );
				};
			} else if ( 'emergency' === what ) {
				play = function () {
					return tone( TEST_LEVEL );
				};
			} else {
				return Promise.resolve();
			}
			cancel();
			return speaking( play().then( function ( played ) {
				if ( ! played ) {
					blocked( null );
					waitingTest = detail;
				}
			} ) );
		}

		function setOffline( shown ) {
			offline = !! shown;
			if ( offline ) {
				cancel();
				tell( false );
			}
		}

		function start() {
			var device = win.WaitCast && win.WaitCast.device;
			if ( device && 'function' === typeof device.report ) {
				device.report( health );
			}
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
			doc.addEventListener( 'waitcast:wake', function ( event ) {
				wake( event.detail );
			} );
			doc.addEventListener( 'waitcast:sound-test', function ( event ) {
				test( event.detail );
			} );
			doc.addEventListener( 'waitcast:volumes', function ( event ) {
				volumes( event.detail );
			} );
			var el = button();
			if ( el ) {
				el.addEventListener( 'click', unlock );
			}
		}

		/**
		 * Take the chime's volume from a board (#1015), for the calls after
		 * it; a value that is not a volume keeps the one in use.
		 *
		 * @param {?Object} levels `{ chime }`, 0–1.
		 */
		function volumes( levels ) {
			var chimeAt = Number( levels && levels.chime );
			if ( isFinite( chimeAt ) && chimeAt > 0 && chimeAt <= 1 ) {
				level = chimeAt;
			}
		}

		return {
			volumes: volumes,
			start: start,
			announce: announce,
			notice: notice,
			emergency: emergency,
			wake: wake,
			test: test,
			unlock: unlock,
			offline: setOffline,
			health: health,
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
		CHIME_VOLUME: CHIME_VOLUME,
		REPEAT_MAX: REPEAT_MAX,
		REPEAT_GAP: REPEAT_GAP,
		CHIME_LENGTH: CHIME_LENGTH,
		CHIME_TIMEOUT: CHIME_TIMEOUT,
		CHIME_PEAK: CHIME_PEAK,
		RESUME_WAIT: RESUME_WAIT,
		EMERGENCY_EVERY: EMERGENCY_EVERY,
		TEST_LEVEL: TEST_LEVEL,
		WAKE_NOTES: WAKE_NOTES,
		WAKE_PEAK: WAKE_PEAK,
		WAKE_LENGTH: WAKE_LENGTH,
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
