/**
 * The check of an online video's address when it is pasted (#728).
 *
 * The site says what the address is, with the save's own parser; for YouTube
 * it also gives the player a panel opens, and this loads that player in the
 * editor, muted, and says what it answers: it plays (a video, a live stream,
 * a playlist of so many videos), the owner does not let it play outside
 * YouTube, it does not exist, or YouTube did not answer. Only the player
 * knows, and it answers the browser that asks, so the check runs here, on
 * the person's network. It is advice: the save keeps its own check.
 *
 * @package WaitCast
 */

( function ( root ) {
	'use strict';

	var format = 'undefined' !== typeof module && module.exports ? require( './format.js' ).format : root.WaitCast.format;
	var Rest = 'undefined' !== typeof module && module.exports ? require( './admin-rest.js' ) : root.WaitCast.adminRest;

	/**
	 * How long a typed address waits before it is checked, in milliseconds.
	 */
	var DELAY = 700;

	/**
	 * How long the player has to start, in milliseconds.
	 */
	var WAIT = 15000;

	/**
	 * How long a playing playlist waits for its size, in milliseconds.
	 */
	var SIZE_WAIT = 2000;

	/**
	 * The origins YouTube's player speaks from.
	 */
	var ORIGINS = [ 'https://www.youtube-nocookie.com', 'https://www.youtube.com' ];

	/**
	 * What one of the player's messages says: its event, the state, an
	 * error, the playlist's size.
	 *
	 * @param {*} data The message's data.
	 * @return {?Object} `{ event, state, error, size }`, or null.
	 */
	function read( data ) {
		var message = data;
		if ( 'string' === typeof data ) {
			try {
				message = JSON.parse( data );
			} catch ( e ) {
				return null;
			}
		}
		if ( ! message || 'object' !== typeof message ) {
			return null;
		}
		var info = message.info;
		var out = { event: String( message.event || '' ), state: null, error: null, size: null };
		if ( 'onStateChange' === out.event && 'number' === typeof info ) {
			out.state = info;
		}
		if ( 'onError' === out.event && 'number' === typeof info ) {
			out.error = info;
		}
		if ( 'infoDelivery' === out.event && info && 'object' === typeof info ) {
			if ( 'number' === typeof info.playerState ) {
				out.state = info.playerState;
			}
			if ( Array.isArray( info.playlist ) ) {
				out.size = info.playlist.length;
			}
		}
		return out;
	}

	/**
	 * The text for one of YouTube's error codes.
	 *
	 * @param {number} code    The code.
	 * @param {Object} strings The texts.
	 * @return {string} What went wrong.
	 */
	function errorText( code, strings ) {
		if ( 100 === code ) {
			return strings.missing;
		}
		if ( 101 === code || 150 === code ) {
			return strings.refused;
		}
		return format( strings.error, code );
	}

	/**
	 * The checker of one page.
	 *
	 * @param {Object} env `window`, `document`, `config` (`rest`, `nonce`,
	 *                     `strings`) and `fetch`.
	 * @return {Object} `check( input )` and `bind()`.
	 */
	function create( env ) {
		var win = env.window;
		var doc = env.document;
		var config = env.config || {};
		var strings = config.strings || {};
		// The run that may still speak, per box: a later paste wins.
		var runs = new WeakMap();
		var timers = new WeakMap();

		function current( run ) {
			return String( run.input.value || '' ).trim() === run.url;
		}

		function boxOf( input ) {
			var form = input.closest( 'form' );
			return form ? form.querySelector( '[data-wc-stream-check]' ) : null;
		}

		function show( box, tone, text ) {
			box.className = 'wc-admin-state wc-stream-check' + ( tone ? ' is-' + tone : '' );
			box.querySelector( '[data-wc-stream-check-text]' ).textContent = text;
			box.hidden = false;
		}

		function stop( box ) {
			var run = runs.get( box );
			if ( run ) {
				run.done = true;
				win.removeEventListener( 'message', run.listen );
				win.clearTimeout( run.timer );
				win.clearInterval( run.hello );
				if ( run.frame ) {
					run.frame.remove();
				}
			}
			runs.delete( box );
		}

		/**
		 * Load the player and say what it answers.
		 *
		 * @param {Element} box    The box.
		 * @param {Object}  run    The run.
		 * @param {Object}  answer The site's answer.
		 */
		function play( box, run, answer ) {
			var frame = doc.createElement( 'iframe' );
			frame.className = 'wc-stream-check-player';
			frame.setAttribute( 'allow', 'autoplay; encrypted-media' );
			frame.setAttribute( 'referrerpolicy', 'strict-origin' );
			frame.setAttribute( 'sandbox', 'allow-scripts allow-same-origin allow-presentation' );
			frame.setAttribute( 'tabindex', '-1' );
			frame.setAttribute( 'aria-hidden', 'true' );
			run.frame = frame;
			var target = ( /^(https:\/\/[^/?#]+)/.exec( answer.player ) || [ '', '' ] )[ 1 ];
			var ready = false;
			var size = null;
			var playing = false;

			function send( message ) {
				if ( frame.contentWindow ) {
					frame.contentWindow.postMessage( JSON.stringify( message ), target );
				}
			}

			function finish( tone, text ) {
				if ( ! current( run ) ) {
					// The field moved on (another item opened in the form).
					box.hidden = true;
					stop( box );
					return;
				}
				show( box, tone, text );
				stop( box );
			}

			function plays() {
				if ( answer.playlist ) {
					finish( size ? 'success' : 'info', size ? format( strings.playlist, size ) : strings.playlistUnknown );
					return;
				}
				finish( 'success', answer.live ? strings.live : strings.plays );
			}

			run.listen = function ( event ) {
				if ( run.done || event.source !== frame.contentWindow || -1 === ORIGINS.indexOf( String( event.origin ).toLowerCase() ) ) {
					return;
				}
				var message = read( event.data );
				if ( ! message ) {
					return;
				}
				if ( ! ready ) {
					ready = true;
					win.clearInterval( run.hello );
					send( { event: 'command', func: 'addEventListener', args: [ 'onStateChange' ] } );
					send( { event: 'command', func: 'addEventListener', args: [ 'onError' ] } );
					send( { event: 'command', func: 'mute', args: [] } );
					send( { event: 'command', func: 'playVideo', args: [] } );
				}
				if ( null !== message.size ) {
					size = message.size;
				}
				if ( null !== message.error ) {
					finish( 'warning', errorText( message.error, strings ) );
					return;
				}
				if ( 1 === message.state && ! playing ) {
					playing = true;
					if ( answer.playlist && ! size ) {
						// The size comes with the player's next report.
						win.clearTimeout( run.timer );
						run.timer = win.setTimeout( plays, SIZE_WAIT );
						return;
					}
					plays();
				} else if ( playing && null !== size ) {
					plays();
				}
			};
			win.addEventListener( 'message', run.listen );
			var hello = function () {
				send( { event: 'listening', id: 'waitcast-check', channel: 'widget' } );
			};
			frame.addEventListener( 'load', hello );
			run.hello = win.setInterval( hello, 1000 );
			run.timer = win.setTimeout( function () {
				finish( 'warning', strings.silent );
			}, WAIT );
			frame.src = answer.player;
			box.appendChild( frame );
		}

		/**
		 * Check an address field's value now.
		 *
		 * @param {Element} input The field.
		 * @return {Promise<void>} Settled once the site answered.
		 */
		function check( input ) {
			var box = boxOf( input );
			if ( ! box ) {
				return Promise.resolve();
			}
			stop( box );
			var url = String( input.value || '' ).trim();
			if ( '' === url ) {
				box.hidden = true;
				return Promise.resolve();
			}
			var run = { done: false, frame: null, listen: null, timer: null, hello: null, input: input, url: url };
			runs.set( box, run );
			show( box, 'info', strings.checking );
			return Rest.request( config.rest + 'content/stream-check', {
				method: 'POST',
				body: { url: url },
				nonce: config.nonce,
				fetch: env.fetch,
			} ).then( function ( reply ) {
				if ( run.done ) {
					return;
				}
				if ( ! current( run ) ) {
					box.hidden = true;
					runs.delete( box );
					return;
				}
				var answer = reply.ok && reply.data ? reply.data : null;
				if ( ! answer ) {
					box.hidden = true;
					runs.delete( box );
					return;
				}
				if ( ! answer.ok ) {
					show( box, 'warning', answer.message || strings.error );
					runs.delete( box );
					return;
				}
				if ( ! answer.player ) {
					// Vimeo and HLS: the save checks what it can.
					box.hidden = true;
					runs.delete( box );
					return;
				}
				show( box, 'info', strings.asking );
				play( box, run, answer );
			} );
		}

		/**
		 * Check every marked address field as it is typed or pasted, in
		 * forms already on the page and in those added later.
		 */
		function bind() {
			doc.addEventListener( 'input', function ( event ) {
				var input = event.target;
				if ( ! input || ! input.matches || ! input.matches( '[data-wc-stream-check-url]' ) ) {
					return;
				}
				win.clearTimeout( timers.get( input ) );
				timers.set( input, win.setTimeout( function () {
					check( input );
				}, DELAY ) );
			} );
		}

		return { check: check, bind: bind };
	}

	var api = { create: create, read: read, errorText: errorText, WAIT: WAIT, DELAY: DELAY, SIZE_WAIT: SIZE_WAIT };

	if ( typeof module === 'object' && module.exports ) {
		module.exports = api;
		return;
	}

	root.WaitCast = root.WaitCast || {};
	root.WaitCast.streamCheck = create( {
		window: root,
		document: root.document,
		config: root.waitcastStreamCheck || {},
		fetch: root.fetch.bind( root ),
	} );
	root.WaitCast.streamCheck.bind();
}( typeof window !== 'undefined' ? window : this ) );
