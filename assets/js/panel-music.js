/**
 * A panel's music (#34, #188, #194): the tracks the manifest lists, chosen in
 * order or shuffled by rounds, played through two players that alternate,
 * the next track made ready before the one playing ends and crossfaded in
 * over its last seconds, and the playlist strip naming what plays.
 *
 * The content player owns the manifest, the cache, the loudness and when the
 * music may sound, and hands them over in `create()`; this module only picks
 * and plays the tracks. How long a crossfade lasts (`fadeFor()`) needs no
 * player, so it is exported on its own.
 */
( function ( root ) {
	'use strict';

	// The next track is made ready this long before the one playing ends,
	// so the change never waits on reading a file.
	var PREPARE_AHEAD = 30;
	// The crossfade is a share of the track, within these bounds; a track
	// shorter than MUSIC_FADE_FROM changes without one.
	var MUSIC_FADE_SHARE = 0.05;
	var MUSIC_FADE_MIN = 1000;
	var MUSIC_FADE_MAX = 4000;
	var MUSIC_FADE_FROM = 20;
	var MUSIC_FADE_STEP = 100;

	/**
	 * How long the crossfade into the next track lasts for a track of
	 * this length: a share of it within bounds, none for a short one.
	 *
	 * @param {number} duration The track's length, in seconds.
	 * @return {number} Milliseconds; 0 for none.
	 */
	function fadeFor( duration ) {
		if ( ! ( duration >= MUSIC_FADE_FROM ) ) {
			return 0;
		}
		return Math.round( Math.min( MUSIC_FADE_MAX, Math.max( MUSIC_FADE_MIN, duration * 1000 * MUSIC_FADE_SHARE ) ) );
	}


	/**
	 * A panel's music.
	 *
	 * @param {Object}   env            What the content player hands over.
	 * @param {Document} env.doc        The panel's document.
	 * @param {Window}   env.win        Its window.
	 * @param {Object}   env.timers     The player's timers, `music` and `fade` among them.
	 * @param {?Object}  env.plays      The play counter, or null.
	 * @param {Function} env.random     A number from 0 to 1.
	 * @param {number}   env.volume     The content's volume, 0–1.
	 * @param {number}   env.idleCheck  How long to wait before looking again for a track, in milliseconds.
	 * @param {Function} env.manifest   The manifest, or null.
	 * @param {Function} env.status     The board's status, or null.
	 * @param {Function} env.offline    Whether the panel is offline.
	 * @param {Function} env.running    Whether the player runs.
	 * @param {Function} env.naming     What the playlist strip names.
	 * @param {Function} env.playlist   The playlist strip, or null.
	 * @param {Function} env.voiced     Whether a video plays its sound.
	 * @param {Function} env.cached     The files at hand, by key.
	 * @param {Function} env.musicMay   Whether the music may sound now.
	 * @param {Function} env.playable   Whether an entry plays at a time.
	 * @param {Function} env.now        The site's `{day, time}`.
	 * @param {Function} env.clear      Clear one of the timers.
	 * @param {Function} env.source     A promise of an entry's address.
	 * @param {Function} env.revoke     Free an address made for a file.
	 * @param {Function} env.amplify    Route an element through its gain.
	 * @param {Function} env.setLevel   Set an element's level.
	 * @param {Function} env.canLevel   Whether an element's level can be set.
	 * @param {Function} env.counted    Count an entry that played (#649).
	 * @param {Function} env.soundButton Show or hide the sound button.
	 * @param {Function} env.keyOf      An entry's cache key.
	 * @param {Function} env.draw       The next of a shuffled round.
	 * @param {Function} env.byRule     The entries the play rule lets run.
	 * @return {Object} The music.
	 */
	function create( env ) {
		var doc = env.doc;
		var win = env.win;
		var timers = env.timers;
		var plays = env.plays;
		var random = env.random;
		var MUSIC_VOLUME = env.volume;
		var IDLE_CHECK = env.idleCheck;
		var musicMay = env.musicMay;
		var playable = env.playable;
		var now = env.now;
		var clear = env.clear;
		var source = env.source;
		var revoke = env.revoke;
		var amplify = env.amplify;
		var setLevel = env.setLevel;
		var canLevel = env.canLevel;
		var counted = env.counted;
		var soundButton = env.soundButton;
		var keyOf = env.keyOf;
		var draw = env.draw;
		var byRule = env.byRule;
		var tracks = [];
		var last = null;
		var audio = null;
		// The two players the music alternates between, the next track made
		// ready in the one not playing, and the crossfade under way.
		var players = [];
		var prepared = null;
		var preparing = null;
		var fading = null;
		var volumeWorks = null;
		var track = null;
		var trackUrl = '';
		var waitingTouch = false;
		// The track whose play was counted (#649), so a track resumed after a
		// pause adds its time and no new play.
		var countedTrack = null;

		/**
		 * The music tracks that play now.
		 *
		 * @return {Array} The entries.
		 */
		function musicList() {
			var time = now().time;
			return byRule( ( ( env.manifest() && env.manifest().music ) || [] ).filter( function ( entry ) {
				return playable( entry, time );
			} ), env.status(), env.offline() );
		}

		/**
		 * Choose the track after the one playing, without taking the turn:
		 * {@link commit} takes it when the track starts.
		 *
		 * @param {Array} list The tracks that play now.
		 * @return {Object} `{ entry, round }`.
		 */
		function choose( list ) {
			if ( 'random' === env.manifest().music_order ) {
				// The music shuffles by its own rounds (#194).
				return draw( list, tracks, last, random );
			}
			var at = track ? list.findIndex( function ( item ) {
				return item.id === track.id;
			} ) : -1;
			return { entry: list[ ( at + 1 ) % list.length ], round: null };
		}

		function commit( choice ) {
			if ( 'random' === env.manifest().music_order ) {
				tracks = choice.round;
				last = choice.entry;
			} else {
				tracks = [];
			}
		}

		/**
		 * Start the next music track, or stop when none plays now.
		 */
		function music() {
			clear( 'music' );
			if ( ! env.running() || ! env.manifest() ) {
				return;
			}
			var list = musicList();
			if ( 0 === list.length ) {
				stopMusic();
				timers.music = win.setTimeout( music, IDLE_CHECK );
				return;
			}
			var ready = usable( list );
			if ( ready ) {
				switchTo( ready, 0 );
				return;
			}
			var choice = choose( list );
			commit( choice );
			var entry = choice.entry;
			var token = {};
			track = Object.assign( {}, entry, { token: token } );
			source( entry ).then( function ( url ) {
				if ( ! track || track.token !== token ) {
					revoke( url );
					return;
				}
				if ( ! url ) {
					delete env.cached()[ keyOf( entry ) ];
					track = null;
					timers.music = win.setTimeout( music, IDLE_CHECK );
					return;
				}
				if ( ! audio ) {
					audio = player();
				}
				finishFade();
				revoke( trackUrl );
				trackUrl = url;
				audio.src = url;
				amplify( audio, url );
				setLevel( audio, MUSIC_VOLUME );
				name( label( entry ) );
				if ( musicMay() ) {
					play();
				}
			} );
		}

		/**
		 * Make a music player, which acts only while it is the one playing
		 * or the one holding the next track.
		 *
		 * @return {HTMLAudioElement} The player.
		 */
		function player() {
			var made = new win.Audio();
			made.preload = 'auto';
			made.addEventListener( 'ended', function () {
				if ( made === audio ) {
					music();
				}
			} );
			// The music's time is the time it played (#649): a pause for a
			// video with sound or a call stops it, and the same track going on
			// adds its time and no new play.
			made.addEventListener( 'playing', function () {
				if ( made === audio && track ) {
					var resumed = countedTrack === track.token;
					countedTrack = track.token;
					counted( track, 'music', resumed );
				}
			} );
			made.addEventListener( 'pause', function () {
				if ( made === audio && plays ) {
					plays.stop( 'music' );
				}
			} );
			made.addEventListener( 'error', function () {
				if ( made === audio ) {
					// A track the device cannot play shows no name (#69).
					name( '' );
					timers.music = win.setTimeout( music, IDLE_CHECK );
					return;
				}
				if ( prepared && prepared.player === made ) {
					// The next track will not load: it is read again at the change.
					drop();
				}
			} );
			made.addEventListener( 'timeupdate', function () {
				if ( made === audio ) {
					near();
				}
			} );
			players.push( made );
			return made;
		}

		/**
		 * The player not playing, made on first need.
		 *
		 * @return {HTMLAudioElement} The player.
		 */
		function spare() {
			var other = players.filter( function ( item ) {
				return item !== audio;
			} )[ 0 ];
			return other || player();
		}

		/**
		 * Whether the device lets the page set a player's volume; iOS does
		 * not, and there a player that is not routed changes track without
		 * a crossfade.
		 *
		 * @param {HTMLAudioElement} el A player.
		 * @return {boolean} Whether it does.
		 */
		function volumeSettable( el ) {
			if ( null === volumeWorks ) {
				var was = el.volume;
				el.volume = 0.5;
				volumeWorks = Math.abs( el.volume - 0.5 ) < 0.01;
				el.volume = 'number' === typeof was && was >= 0 && was <= 1 ? was : 1;
			}
			return volumeWorks;
		}

		/**
		 * Follow the track playing to its end: make the next one ready in
		 * time, and start the crossfade when it is due.
		 */
		function near() {
			if ( fading || ! track || ! audio ) {
				return;
			}
			var duration = Number( audio.duration );
			if ( ! isFinite( duration ) || duration <= 0 ) {
				return;
			}
			var left = duration - ( Number( audio.currentTime ) || 0 );
			if ( left <= PREPARE_AHEAD ) {
				prepare();
			}
			var fade = fadeFor( duration );
			if ( fade > 0 && left * 1000 <= fade && musicMay() ) {
				var ready = usable( musicList() );
				if ( ready && canLevel( audio ) && canLevel( ready.player ) ) {
					switchTo( ready, Math.max( MUSIC_FADE_STEP, left * 1000 ) );
				}
			}
		}

		/**
		 * Read the next track into the spare player, once per track.
		 */
		function prepare() {
			if ( prepared || ( preparing && preparing === track.token ) ) {
				return;
			}
			var list = musicList();
			if ( 0 === list.length ) {
				return;
			}
			var token = track.token;
			var choice = choose( list );
			preparing = token;
			source( choice.entry ).then( function ( url ) {
				if ( ! track || track.token !== token || ! url ) {
					revoke( url );
					return;
				}
				var next = spare();
				next.src = url;
				amplify( next, url );
				prepared = { choice: choice, url: url, player: next, token: token };
			} );
		}

		/**
		 * The prepared track, when it was made ready after the track playing
		 * and still plays now.
		 *
		 * @param {Array} list The tracks that play now.
		 * @return {?Object} The prepared track, or null.
		 */
		function usable( list ) {
			if ( ! prepared ) {
				return null;
			}
			var entry = prepared.choice.entry;
			var still = list.some( function ( item ) {
				return item.id === entry.id && keyOf( item ) === keyOf( entry );
			} );
			if ( ! track || prepared.token !== track.token || ! still ) {
				drop();
				return null;
			}
			return prepared;
		}

		/**
		 * Let the prepared track go.
		 */
		function drop() {
			if ( prepared ) {
				empty( prepared.player );
				revoke( prepared.url );
			}
			prepared = null;
		}

		/**
		 * Change to the prepared track: at once, or fading it in over the
		 * one playing.
		 *
		 * @param {Object} ready The prepared track.
		 * @param {number} fade  The crossfade, in milliseconds; 0 for none.
		 */
		function switchTo( ready, fade ) {
			finishFade();
			var outgoing = audio;
			var outUrl = trackUrl;
			prepared = null;
			preparing = null;
			commit( ready.choice );
			track = Object.assign( {}, ready.choice.entry, { token: {} } );
			audio = ready.player;
			trackUrl = ready.url;
			name( label( track ) );
			if ( fade > 0 && outgoing && musicMay() ) {
				setLevel( audio, 0 );
				fading = { out: outgoing, url: outUrl, start: Date.now(), ms: fade };
				timers.fade = win.setInterval( step, MUSIC_FADE_STEP );
			} else {
				retire( outgoing, outUrl );
				setLevel( audio, MUSIC_VOLUME );
			}
			if ( musicMay() ) {
				play();
			}
		}

		/**
		 * One step of the crossfade, on an equal-power curve, so the sum
		 * sounds as loud as one track at the music's volume.
		 */
		function step() {
			if ( ! fading ) {
				clear( 'fade' );
				return;
			}
			var share = Math.min( 1, ( Date.now() - fading.start ) / fading.ms );
			setLevel( audio, MUSIC_VOLUME * Math.sin( share * Math.PI / 2 ) );
			setLevel( fading.out, MUSIC_VOLUME * Math.cos( share * Math.PI / 2 ) );
			if ( share >= 1 ) {
				finishFade();
			}
		}

		/**
		 * End a crossfade at once: the old track stops, the new one is at
		 * the music's volume.
		 */
		function finishFade() {
			clear( 'fade' );
			if ( ! fading ) {
				return;
			}
			retire( fading.out, fading.url );
			fading = null;
			if ( audio ) {
				setLevel( audio, MUSIC_VOLUME );
			}
		}

		function retire( el, url ) {
			if ( el ) {
				el.pause();
				empty( el );
				setLevel( el, MUSIC_VOLUME );
			}
			revoke( url );
		}

		/**
		 * Take a player's file away and let it go: without `load()` a
		 * browser keeps what it decoded until the next file arrives.
		 *
		 * @param {HTMLAudioElement} el A player.
		 */
		function empty( el ) {
			el.removeAttribute( 'src' );
			el.load();
		}

		/**
		 * Pause the music, ending a crossfade first so only one track waits.
		 */
		function pauseMusic() {
			finishFade();
			if ( audio ) {
				audio.pause();
			}
		}

		function stopMusic() {
			if ( plays ) {
				plays.stop( 'music' );
			}
			finishFade();
			drop();
			preparing = null;
			if ( audio ) {
				audio.pause();
				empty( audio );
			}
			revoke( trackUrl );
			trackUrl = '';
			track = null;
			name( '' );
		}

		/**
		 * What the playlist says of a track: its name, artist and album, as
		 * far as the panel's configuration names each and the file has it
		 * (#121).
		 *
		 * @param {Object} entry The track's entry.
		 * @return {string} The text, empty for nothing.
		 */
		function label( entry ) {
			return [
				env.naming().title ? entry.title : '',
				env.naming().artist ? entry.artist : '',
				env.naming().album ? entry.album : '',
			].filter( function ( part ) {
				return !! part;
			} ).join( ' · ' );
		}

		/**
		 * Show the track's name in the playlist region: in its
		 * `data-waitcast-track="name"` slot, beside the note and the "Now
		 * playing" lead the configuration turns on (#133); a layout without
		 * the slot takes the name as the whole region's text. The region
		 * hides while an item plays its own sound (#677).
		 *
		 * @param {string} title The text, empty to hide the region.
		 */
		function name( title ) {
			if ( ! env.playlist() ) {
				return;
			}
			var slot = env.playlist().querySelector( '[data-waitcast-track="name"]' );
			var lead = env.playlist().querySelector( '[data-waitcast-track="lead"]' );
			if ( slot ) {
				slot.textContent = title;
			} else {
				env.playlist().textContent = title;
			}
			if ( lead ) {
				lead.hidden = ! env.naming().lead;
			}
			// An item playing its own sound hides the name of a track nobody
			// hears (#677); a call only holds the music, so it keeps it.
			env.playlist().hidden = '' === title || env.voiced();
		}

		/**
		 * Play the track, waiting for a touch where the browser blocks sound.
		 */
		function play() {
			if ( ! audio || ! trackUrl ) {
				return;
			}
			var started = audio.play();
			if ( started && 'function' === typeof started.catch ) {
				started.catch( function () {
					if ( waitingTouch ) {
						return;
					}
					waitingTouch = true;
					// The same button the voice shows when sound is blocked, so a
					// panel that only plays music says why it is silent (#69).
					soundButton( true );
					doc.addEventListener( 'pointerdown', function touched() {
						doc.removeEventListener( 'pointerdown', touched );
						waitingTouch = false;
						soundButton( false );
						if ( musicMay() ) {
							play();
						}
					} );
				} );
			}
		}

		return {
			music: music,
			pause: pauseMusic,
			play: play,
			stop: stopMusic,
			name: name,
			label: label,
			volumeSettable: volumeSettable,
			// A new volume for the music (#1015): a crossfade under way
			// reads it on its next step, a track playing takes it now.
			volume: function ( value ) {
				MUSIC_VOLUME = value;
				if ( audio && ! fading ) {
					setLevel( audio, value );
				}
			},
			track: function () {
				return track;
			},
			state: function () {
				return { track: track, fading: !! fading, prepared: prepared ? prepared.choice.entry.id : null };
			},
			// A stopped player starts its shuffle again from a new round.
			reset: function () {
				tracks = [];
				last = null;
			},
		};
	}

	var api = {
		create: create,
		fadeFor: fadeFor,
		PREPARE_AHEAD: PREPARE_AHEAD,
		MUSIC_FADE_STEP: MUSIC_FADE_STEP,
	};

	if ( typeof module === 'object' && module.exports ) {
		module.exports = api;
		return;
	}

	root.WaitCast = root.WaitCast || {};
	root.WaitCast.music = api;
}( typeof window !== 'undefined' ? window : this ) );
