/**
 * An online video on a panel (#652): a YouTube or Vimeo player, or an HLS
 * stream, behind one controller the content player drives.
 *
 * A provider's player is its own page in a frame, muted and without its
 * controls, as the site gives its address (`Content\Streams::player()`).
 * It is driven over `postMessage` alone, never through the provider's
 * script: that script would run in the panel's page, beside the device's
 * token. A message is taken only from the frame's own window and the
 * provider's origin.
 *
 * An HLS stream plays in a `<video>`: natively where the browser plays
 * HLS (Safari, most TVs), otherwise through hls.js, loaded from this site
 * the first time one is needed and never on a panel that plays none.
 *
 * A player that has not started in START_WAIT, or that reports an error,
 * fails once; the content player then shows the next item and counts it.
 */
( function ( root ) {
	'use strict';

	/**
	 * How long a player may take to start playing before it counts as
	 * failed: a provider's page, its player and the first segment.
	 */
	var START_WAIT = 20000;

	/**
	 * The type a browser that plays HLS itself says it can play.
	 */
	var HLS_TYPE = 'application/vnd.apple.mpegurl';

	/**
	 * The origins each provider's player speaks from.
	 */
	var ORIGINS = {
		youtube: [ 'https://www.youtube-nocookie.com', 'https://www.youtube.com' ],
		vimeo: [ 'https://player.vimeo.com', 'https://vimeo.com' ],
	};

	/**
	 * YouTube's player states the controller reads.
	 */
	var YT_ENDED = 0;
	var YT_PLAYING = 1;

	/**
	 * The states in which a YouTube player that should play has stopped on
	 * its own (#734): unstarted, paused and cued.
	 */
	var YT_STOPPED = [ -1, 2, 5 ];

	/**
	 * How often, and how many times, a stopped YouTube player is told to
	 * play again (#734): a command sent while a playlist loads can be lost.
	 */
	var KICK_EVERY = 2000;
	var KICK_TRIES = 5;

	/**
	 * A message from a frame as an object: the providers send JSON text,
	 * Vimeo sometimes an object.
	 *
	 * @param {*} data The message's data.
	 * @return {?Object} The message, or null.
	 */
	function parse( data ) {
		if ( data && 'object' === typeof data ) {
			return data;
		}
		if ( 'string' !== typeof data ) {
			return null;
		}
		try {
			var value = JSON.parse( data );
			return value && 'object' === typeof value ? value : null;
		} catch ( e ) {
			return null;
		}
	}

	/**
	 * The origin of an address, or '' for one that is not absolute.
	 *
	 * @param {string} url The address.
	 * @return {string} Its origin.
	 */
	function originOf( url ) {
		var match = /^(https?:\/\/[^/?#]+)/i.exec( String( url || '' ) );
		return match ? match[ 1 ].toLowerCase() : '';
	}

	/**
	 * YouTube's state from one of its messages, or null when it says none:
	 * a state change, or the info it delivers while it plays.
	 *
	 * @param {Object} message The message.
	 * @return {?number} The state.
	 */
	function youtubeState( message ) {
		if ( 'onStateChange' === message.event && 'number' === typeof message.info ) {
			return message.info;
		}
		if ( 'infoDelivery' === message.event && message.info && 'number' === typeof message.info.playerState ) {
			return message.info.playerState;
		}
		return null;
	}

	/**
	 * Load hls.js once, from this site; a second ask waits on the first.
	 *
	 * @param {Object} env The page: `window`, `document` and `hls`, its address.
	 * @return {Promise<?Function>} The Hls class, or null where it cannot run.
	 */
	function loadHls( env ) {
		var win = env.window;
		if ( win.Hls ) {
			return Promise.resolve( win.Hls );
		}
		if ( ! env.hls ) {
			return Promise.resolve( null );
		}
		if ( ! loading ) {
			loading = new Promise( function ( resolve ) {
				var script = env.document.createElement( 'script' );
				script.src = env.hls;
				script.async = true;
				script.onload = function () {
					resolve( win.Hls || null );
				};
				script.onerror = function () {
					// A next stream asks again.
					loading = null;
					resolve( null );
				};
				env.document.head.appendChild( script );
			} );
		}
		return loading;
	}
	var loading = null;

	/**
	 * A player's volume, 0–1 (#1015): the one given, or full scale when it
	 * is not one.
	 *
	 * @param {*} value The volume asked for.
	 * @return {number} The volume.
	 */
	function levelOf( value ) {
		var level = Number( value );
		return isFinite( level ) && level >= 0 && level <= 1 ? level : 1;
	}

	/**
	 * Open an entry's player.
	 *
	 * @param {Object} entry The manifest entry, with `url` and `stream`.
	 * @param {Object} env   `window`, `document`, `hls` (hls.js's address),
	 *                       `volume` (0–1, the level once unmuted, #1015),
	 *                       `loop` (start again at the end instead of ending),
	 *                       and the callbacks `onStart`, `onEnd`, `onFail`.
	 * @return {{element: Element, ended: boolean, started: boolean, mute: Function, level: Function, pause: Function, play: Function, restart: Function, close: Function}} The controller.
	 */
	function open( entry, env ) {
		var provider = entry.stream && entry.stream.provider ? String( entry.stream.provider ) : '';
		return 'hls' === provider ? hls( entry, env ) : framed( entry, env, provider );
	}

	/**
	 * What every controller shares: the start watch, and callbacks that
	 * fire once each and never after close().
	 *
	 * @param {Object} env The page and callbacks.
	 * @return {Object} The shared state.
	 */
	function base( env ) {
		var win = env.window;
		var self = {
			started: false,
			ended: false,
			failed: false,
			closed: false,
			watch: null,
		};
		self.start = function () {
			if ( self.closed || self.started ) {
				return;
			}
			self.started = true;
			win.clearTimeout( self.watch );
			if ( 'function' === typeof env.onStart ) {
				env.onStart();
			}
		};
		self.end = function () {
			if ( self.closed ) {
				return;
			}
			self.ended = true;
			if ( 'function' === typeof env.onEnd ) {
				env.onEnd();
			}
		};
		self.fail = function ( why ) {
			if ( self.closed || self.failed ) {
				return;
			}
			self.failed = true;
			win.clearTimeout( self.watch );
			if ( 'function' === typeof env.onFail ) {
				env.onFail( why );
			}
		};
		self.unwatch = function () {
			win.clearTimeout( self.watch );
		};
		// A start clears it, so it fires only for a player that never started.
		self.watch = win.setTimeout( function () {
			self.fail( 'start' );
		}, START_WAIT );
		return self;
	}

	/**
	 * A provider's player in a frame, driven over postMessage.
	 *
	 * @param {Object} entry    The entry.
	 * @param {Object} env      The page and callbacks.
	 * @param {string} provider `youtube` or `vimeo`.
	 * @return {Object} The controller.
	 */
	function framed( entry, env, provider ) {
		var win = env.window;
		var doc = env.document;
		var vimeo = 'vimeo' === provider;
		var allowed = ORIGINS[ provider ] || [];
		var target = originOf( entry.url );
		var self = base( env );
		var frame = doc.createElement( 'iframe' );
		frame.className = 'wc-panel-stream';
		frame.setAttribute( 'allow', 'autoplay; encrypted-media; picture-in-picture' );
		// The players refuse to play without knowing the site they are on.
		frame.setAttribute( 'referrerpolicy', 'strict-origin' );
		frame.setAttribute( 'sandbox', 'allow-scripts allow-same-origin allow-presentation' );
		frame.setAttribute( 'tabindex', '-1' );
		frame.setAttribute( 'title', entry.title || '' );
		// Until the player answers, a command is kept and sent then.
		var ready = false;
		var muted = true;
		var paused = false;
		var volume = levelOf( env.volume );
		var listen = null;
		// A YouTube playlist (#728): its size and the video playing, as the
		// player reports them, so the item ends with the last video only.
		var playlist = !! ( entry.stream && entry.stream.playlist ) && ! vimeo;
		var size = 0;
		var index = 0;
		// A playlist played by turns (#732): the whole of it, or one video,
		// each video for `each` milliseconds at most, starting at `first`.
		// `timed` is the video whose time runs, `aim` the one asked for and
		// not playing yet, and `state` the player's last state.
		var turn = playlist && ( 'whole' === env.turn || 'one' === env.turn ) ? env.turn : '';
		var each = Math.max( 0, Number( env.each ) || 0 );
		var aim = turn && Number( env.first ) > 0 ? Math.floor( Number( env.first ) ) : -1;
		var timed = -1;
		var state = -1;
		var clock = null;
		// Tries left to make a stopped player play (#734), and their timer.
		var kicks = 0;
		var kicker = null;
		var insisting = false;
		// Whether the video asked for first was asked for already (#734).
		var aimed = false;

		function send( message ) {
			if ( ! frame.contentWindow || -1 === allowed.indexOf( target ) ) {
				return;
			}
			frame.contentWindow.postMessage( JSON.stringify( message ), target );
		}

		function command( name, value ) {
			if ( vimeo ) {
				send( undefined === value ? { method: name } : { method: name, value: value } );
				return;
			}
			send( { event: 'command', func: name, args: undefined === value ? [] : [ value ] } );
		}

		function apply() {
			if ( ! ready ) {
				return;
			}
			sound();
			command( paused ? ( vimeo ? 'pause' : 'pauseVideo' ) : ( vimeo ? 'play' : 'playVideo' ) );
		}

		/**
		 * Tell the player whether it is muted and, unmuted, its volume (#1015):
		 * Vimeo takes 0–1, YouTube 0–100.
		 */
		function sound() {
			if ( vimeo ) {
				command( 'setMuted', muted );
				command( 'setVolume', muted ? 0 : volume );
				return;
			}
			command( muted ? 'mute' : 'unMute' );
			if ( ! muted ) {
				command( 'setVolume', Math.round( volume * 100 ) );
			}
		}

		function started() {
			self.ended = false;
			self.start();
		}

		/**
		 * Tell a stopped YouTube player to play again, a few times (#734),
		 * unless the panel paused it or it plays.
		 */
		function kick() {
			win.clearTimeout( kicker );
			if ( vimeo || ! ready || paused || self.closed || YT_PLAYING === state || kicks < 1 ) {
				return;
			}
			kicks--;
			command( 'playVideo' );
			kicker = win.setTimeout( kick, KICK_EVERY );
		}

		/**
		 * Start insisting that the player plays (#734).
		 */
		function insist() {
			if ( vimeo ) {
				return;
			}
			insisting = true;
			kicks = KICK_TRIES;
			win.clearTimeout( kicker );
			kicker = win.setTimeout( kick, KICK_EVERY );
		}

		/**
		 * Go to a video of the playlist, and make sure it plays (#734).
		 *
		 * @param {number} at The video's index.
		 */
		function playAt( at ) {
			command( 'playVideoAt', at );
			command( 'playVideo' );
			insist();
		}

		/**
		 * Time the video playing now (#732), once it is the one asked for:
		 * a new video in a whole playlist gets its own time, and one after
		 * the video it played ends a playlist played one video a turn.
		 */
		function track() {
			if ( ! turn || YT_PLAYING !== state ) {
				return;
			}
			if ( aim >= 0 ) {
				if ( index !== aim ) {
					return;
				}
				aim = -1;
			}
			if ( timed === index ) {
				return;
			}
			if ( timed >= 0 && 'one' === turn ) {
				self.end();
				return;
			}
			timed = index;
			win.clearTimeout( clock );
			if ( each > 0 ) {
				clock = win.setTimeout( onward, each );
			}
			if ( 'function' === typeof env.onVideo ) {
				env.onVideo( index, size );
			}
		}

		/**
		 * The video asked for first (#732), once the playlist's size is
		 * known: past the last, the first; asked for when another plays.
		 */
		function aimAt() {
			if ( aim < 0 || size < 1 ) {
				return;
			}
			if ( aim >= size ) {
				aim = 0;
			}
			if ( aim !== index && ! aimed ) {
				aimed = true;
				playAt( aim );
			}
		}

		/**
		 * A video's time is up, or it ended (#732): the next video of a
		 * whole playlist, or the item's end after one video or the last.
		 */
		function onward() {
			win.clearTimeout( clock );
			if ( 'one' === turn || size < 1 || index >= size - 1 ) {
				self.end();
				return;
			}
			playAt( index + 1 );
		}

		function ended() {
			if ( turn ) {
				onward();
				return;
			}
			if ( playlist && index < size - 1 ) {
				// YouTube goes on to the playlist's next video by itself.
				return;
			}
			if ( playlist && env.loop ) {
				playAt( 0 );
				return;
			}
			if ( env.loop ) {
				// An item shown for its time plays the video again until then.
				command( vimeo ? 'setCurrentTime' : 'seekTo', 0 );
				command( vimeo ? 'play' : 'playVideo' );
				return;
			}
			self.end();
		}

		function onMessage( event ) {
			if ( event.source !== frame.contentWindow || -1 === allowed.indexOf( String( event.origin ).toLowerCase() ) ) {
				return;
			}
			var message = parse( event.data );
			if ( ! message ) {
				return;
			}
			if ( vimeo ) {
				if ( 'ready' === message.event ) {
					[ 'play', 'playing', 'ended', 'error' ].forEach( function ( name ) {
						command( 'addEventListener', name );
					} );
					ready = true;
					apply();
				} else if ( 'play' === message.event || 'playing' === message.event ) {
					started();
				} else if ( 'ended' === message.event ) {
					ended();
				} else if ( 'error' === message.event ) {
					self.fail( 'error' );
				}
				return;
			}
			if ( ! ready ) {
				// The first answer means the player listens.
				ready = true;
				command( 'addEventListener', 'onStateChange' );
				command( 'addEventListener', 'onError' );
				apply();
				// Until it reports playing, it is told again (#734).
				if ( ! paused ) {
					insist();
				}
			}
			if ( 'onError' === message.event ) {
				self.fail( 'error' );
				return;
			}
			var info = message.info;
			if ( playlist && 'infoDelivery' === message.event && info && 'object' === typeof info ) {
				if ( Array.isArray( info.playlist ) ) {
					size = info.playlist.length;
				}
				if ( 'number' === typeof info.playlistIndex ) {
					index = info.playlistIndex;
				}
				aimAt();
			}
			var now = youtubeState( message );
			if ( null !== now ) {
				state = now;
			}
			if ( YT_PLAYING === now ) {
				insisting = false;
				win.clearTimeout( kicker );
				started();
			} else if ( YT_ENDED === now ) {
				ended();
				return;
			} else if ( -1 !== YT_STOPPED.indexOf( now ) && ! paused && ! insisting ) {
				// Stopped on its own: a command lost while it loaded (#734).
				insist();
			}
			track();
		}

		win.addEventListener( 'message', onMessage );
		if ( ! vimeo ) {
			// YouTube's player talks once told someone listens, and the
			// frame may not be loaded the first time this is said.
			var hello = function () {
				send( { event: 'listening', id: 'waitcast', channel: 'widget' } );
			};
			frame.addEventListener( 'load', hello );
			listen = win.setInterval( function () {
				if ( ready ) {
					win.clearInterval( listen );
					return;
				}
				hello();
			}, 1000 );
		}
		frame.src = entry.url;

		return controller( self, frame, {
			mute: function ( on ) {
				muted = !! on;
				apply();
			},
			level: function ( value ) {
				volume = levelOf( value );
				if ( ready ) {
					sound();
				}
			},
			pause: function () {
				paused = true;
				win.clearTimeout( clock );
				apply();
			},
			play: function () {
				paused = false;
				if ( ready ) {
					insist();
				}
				if ( timed >= 0 && each > 0 ) {
					// A paused video's time starts over.
					win.clearTimeout( clock );
					clock = win.setTimeout( onward, each );
				}
				apply();
			},
			restart: function () {
				self.ended = false;
				paused = false;
				timed = -1;
				win.clearTimeout( clock );
				if ( playlist ) {
					playAt( 0 );
				} else {
					command( vimeo ? 'setCurrentTime' : 'seekTo', 0 );
				}
				apply();
			},
			close: function () {
				win.removeEventListener( 'message', onMessage );
				win.clearInterval( listen );
				win.clearTimeout( clock );
				win.clearTimeout( kicker );
				frame.src = 'about:blank';
			},
		} );
	}

	/**
	 * An HLS stream in a video element.
	 *
	 * @param {Object} entry The entry.
	 * @param {Object} env   The page and callbacks.
	 * @return {Object} The controller.
	 */
	function hls( entry, env ) {
		var doc = env.document;
		var self = base( env );
		var video = doc.createElement( 'video' );
		var engine = null;
		video.className = 'wc-panel-stream';
		video.volume = levelOf( env.volume );
		video.muted = true;
		video.setAttribute( 'muted', '' );
		video.autoplay = true;
		video.playsInline = true;
		video.setAttribute( 'playsinline', '' );
		video.loop = !! env.loop;
		video.addEventListener( 'playing', function () {
			self.ended = false;
			self.start();
		} );
		video.addEventListener( 'ended', function () {
			self.end();
		} );
		video.addEventListener( 'error', function () {
			self.fail( 'error' );
		} );

		function go() {
			var going = video.play();
			if ( going && 'function' === typeof going.catch ) {
				going.catch( function () {} );
			}
		}

		if ( video.canPlayType && video.canPlayType( HLS_TYPE ) ) {
			video.src = entry.url;
			go();
		} else {
			loadHls( env ).then( function ( Hls ) {
				if ( self.closed ) {
					return;
				}
				if ( ! Hls || 'function' !== typeof Hls.isSupported || ! Hls.isSupported() ) {
					self.fail( 'unsupported' );
					return;
				}
				engine = new Hls();
				engine.on( Hls.Events.ERROR, function ( name, data ) {
					if ( data && data.fatal ) {
						self.fail( 'error' );
					}
				} );
				engine.loadSource( entry.url );
				engine.attachMedia( video );
				go();
			} );
		}

		return controller( self, video, {
			mute: function ( on ) {
				video.muted = !! on;
			},
			level: function ( value ) {
				video.volume = levelOf( value );
			},
			pause: function () {
				video.pause();
			},
			play: go,
			restart: function () {
				self.ended = false;
				try {
					video.currentTime = 0;
				} catch ( e ) {
					// A live stream has no start to go back to.
				}
				go();
			},
			close: function () {
				if ( engine ) {
					engine.destroy();
					engine = null;
				}
				video.pause();
				video.removeAttribute( 'src' );
				if ( 'function' === typeof video.load ) {
					video.load();
				}
			},
		} );
	}

	/**
	 * The controller the content player holds.
	 *
	 * @param {Object}  self  The shared state.
	 * @param {Element} el    What goes on the stage.
	 * @param {Object}  parts The player's own commands.
	 * @return {Object} The controller.
	 */
	function controller( self, el, parts ) {
		var api = {
			element: el,
			mute: parts.mute,
			level: parts.level,
			pause: parts.pause,
			play: parts.play,
			restart: parts.restart,
			close: function () {
				if ( self.closed ) {
					return;
				}
				self.closed = true;
				self.unwatch();
				parts.close();
			},
		};
		Object.defineProperty( api, 'started', {
			get: function () {
				return self.started;
			},
		} );
		Object.defineProperty( api, 'ended', {
			get: function () {
				return self.ended;
			},
		} );
		return api;
	}

	var api = {
		START_WAIT: START_WAIT,
		HLS_TYPE: HLS_TYPE,
		ORIGINS: ORIGINS,
		open: open,
		parse: parse,
		originOf: originOf,
		youtubeState: youtubeState,
		reset: function () {
			loading = null;
		},
	};

	if ( typeof module === 'object' && module.exports ) {
		module.exports = api;
		return;
	}

	root.WaitCast = root.WaitCast || {};
	root.WaitCast.stream = api;
}( typeof window !== 'undefined' ? window : this ) );
