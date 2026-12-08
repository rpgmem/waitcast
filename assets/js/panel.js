/**
 * The panel app: the layout its configuration names, filled from the board.
 *
 * It starts when the device page reports a paired device of the panel kind
 * (`waitcast:device`) and asks `GET panel` every POLL_EVERY through the
 * device controller, sending the last ETag; a 304 changes nothing. A layout
 * is a `<template data-waitcast-layout>` printed by the page: the script
 * clones it, and fills each region (`data-waitcast-panel`) by replacing the
 * tokens of its text nodes, so a value always lands as text, never as markup.
 * Inside a region, `data-waitcast-if="token"` shows an element only when the
 * token has a value, `data-waitcast-unless` only when it has none, and the
 * `data-waitcast-item` of a `data-waitcast-list` repeats once per next ticket.
 *
 * A new call (a new `key`, which a call again also gives) marks the panel
 * `is-calling` for CALL_HOLD; layout B uses it to give the call the
 * content's area, with a bar counting CALL_HOLD down (`--wc-p-hold`), and `waitcast:call` carries it, with the configuration's `repeat`,
 * to the voice. After OFFLINE_AFTER failed polls in a row the `offline`
 * region shows, and the next answer hides it; `waitcast:offline` says each
 * change. The stage's media layer and the playlist go to the content player
 * through `waitcast:stage`.
 *
 * A message (#88) fills the stage's `message` region over the media and
 * marks the panel `has-message` for the seconds the board gives it, on the
 * panel's own clock, so it leaves without waiting for a poll; a 304 keeps
 * it. `waitcast:message` says each change: the message when one arrives or
 * replaces another, null when it leaves. `waitcast:figures` hands each
 * board's figures of the day to the content player (#186), and
 * `waitcast:status` its location's `phase` and the tickets `waiting`, which
 * an item's play rule reads (#189).
 *
 * An emergency notice (#215) fills the page's `emergency` element, outside
 * the layout, over the whole screen, for the seconds the board gives it, on
 * the same terms as a message, in its level's colours (`is-level-<level>`)
 * and with its level's name (#217); `waitcast:emergency` says each change,
 * which the voice reads to chime and, by the level, keep calls quiet, and
 * the content player to pause.
 *
 * Right of the clock, the device's own state (#238): a failed poll shows the
 * connection glyph until the next answer, the content player's
 * `waitcast:media` shows the download ring and the storage glyph. The poll
 * failures of the last hour go to the device's health report, as a count and
 * the seconds since the last one, so the device's clock never reaches the
 * site.
 */
( function ( root ) {
	'use strict';

	var POLL_EVERY = 2 * 1000;
	var POLL_OFFLINE = 5 * 1000;
	var OFFLINE_AFTER = 3;
	var CALL_HOLD = 10 * 1000;
	var CLOCK_EVERY = 15 * 1000;
	var FAILURES_FOR = 60 * 60 * 1000;

	var TOKEN = /\{\{\s*([a-z]+)\s*\}\}/g;

	/**
	 * Replace the tokens of a text.
	 *
	 * @param {string} text   The text.
	 * @param {Object} values Token => value.
	 * @return {string} The text.
	 */
	function fillText( text, values ) {
		return String( text ).replace( TOKEN, function ( match, key ) {
			var value = values[ key ];
			return null === value || undefined === value ? '' : String( value );
		} );
	}

	/**
	 * Whether a token has a value worth showing.
	 *
	 * @param {*} value The value.
	 * @return {boolean} Whether it shows.
	 */
	function present( value ) {
		return null !== value && undefined !== value && '' !== value && 0 !== value;
	}

	/**
	 * Replace the tokens of every text node under a node, in place, and
	 * apply its conditions.
	 *
	 * @param {Node}   node   An element or a fragment.
	 * @param {Object} values Token => value.
	 */
	function apply( node, values ) {
		var walker = node.ownerDocument.createTreeWalker( node, 4 );
		var text = walker.nextNode();
		while ( text ) {
			if ( text.nodeValue.indexOf( '{{' ) !== -1 ) {
				text.nodeValue = fillText( text.nodeValue, values );
			}
			text = walker.nextNode();
		}
		node.querySelectorAll( '[data-waitcast-if]' ).forEach( function ( el ) {
			el.hidden = ! present( values[ el.getAttribute( 'data-waitcast-if' ) ] );
		} );
		node.querySelectorAll( '[data-waitcast-unless]' ).forEach( function ( el ) {
			el.hidden = present( values[ el.getAttribute( 'data-waitcast-unless' ) ] );
		} );
	}

	/**
	 * Fill a copy of a region's pristine children into the region.
	 *
	 * @param {Element}          region   The region.
	 * @param {DocumentFragment} pristine Its children as the template had them.
	 * @param {Object}           values   Token => value.
	 */
	function fillRegion( region, pristine, values ) {
		var copy = pristine.cloneNode( true );
		apply( copy, values );
		region.replaceChildren.apply( region, Array.from( copy.childNodes ) );
	}

	/**
	 * A call's tokens.
	 *
	 * @param {?Object} call The call, or null.
	 * @return {Object} Token => value.
	 */
	function callValues( call ) {
		return call ? {
			ticket: call.code,
			counter: call.counter,
			kind: call.kind,
			service: call.service,
			name: call.name,
		} : {};
	}

	/**
	 * The panel's controller.
	 *
	 * @param {Object} env        What it runs against.
	 * @param {Window} env.window The window.
	 * @param {Object} env.config The page's data (locale, timezone, logo, site).
	 * @param {Object} env.device The device controller.
	 * @return {Object} The controller.
	 */
	function createPanel( env ) {
		var win = env.window;
		var doc = win.document;
		var config = env.config || {};
		var rootEl = doc.querySelector( '[data-wc-panel="root"]' );
		var layout = null;
		var regions = {};
		var etag = '';
		var lastKey = null;
		var board = null;
		var failures = 0;
		var lost = [];
		var media = { downloading: false, progress: 0, full: false };
		var running = false;
		var timers = { poll: null, clock: null, hold: null, message: null, emergency: null };
		var messageId = '';
		var emergencyId = '';
		var drawn = false;
		var clockFormat = null;
		var stageSaid = { media: undefined, playlist: undefined, dots: undefined, track: undefined };

		function clear( name ) {
			if ( timers[ name ] ) {
				win.clearTimeout( timers[ name ] );
				win.clearInterval( timers[ name ] );
				timers[ name ] = null;
			}
		}

		/**
		 * Clone the layout the configuration names, once per change, and
		 * keep each region's pristine children to fill from.
		 *
		 * @param {string} id The layout's id.
		 * @return {boolean} Whether the layout is there.
		 */
		function mount( id ) {
			if ( layout === id ) {
				return true;
			}
			var template = doc.querySelector( 'template[data-waitcast-layout="' + id + '"]' ) ||
				doc.querySelector( 'template[data-waitcast-layout="d"]' );
			if ( ! template ) {
				return false;
			}
			layout = id;
			regions = {};
			rootEl.replaceChildren( template.content.cloneNode( true ) );
			rootEl.querySelectorAll( '[data-waitcast-panel]' ).forEach( function ( el ) {
				var name = el.getAttribute( 'data-waitcast-panel' );
				// A region nested in another (more, inside next) is filled
				// with its parent's copy, so it is looked up again after.
				if ( el.parentElement.closest( '[data-waitcast-panel]' ) ) {
					return;
				}
				var pristine = doc.createDocumentFragment();
				Array.from( el.childNodes ).forEach( function ( child ) {
					pristine.appendChild( child.cloneNode( true ) );
				} );
				regions[ name ] = { el: el, pristine: pristine };
			} );
			drawLogo();
			tick();
			glyphs();
			return true;
		}

		/**
		 * Show the device's state right of the clock (#238).
		 */
		function glyphs() {
			function show( name, shown ) {
				var el = rootEl.querySelector( '[data-waitcast-status="' + name + '"]' );
				if ( el ) {
					el.hidden = ! shown;
				}
				return el;
			}
			show( 'net', failures > 0 );
			var ring = show( 'download', media.downloading );
			if ( ring ) {
				ring.style.setProperty( '--wc-p-progress', String( Math.round( media.progress * 100 ) ) );
			}
			// One media glyph at a time: the download while it lasts, then
			// what did not fit.
			show( 'storage', media.full && ! media.downloading );
		}

		/**
		 * The content player's state of its media (#238).
		 *
		 * @param {?Object} value `{ downloading, progress, full }`.
		 */
		function setMedia( value ) {
			media = {
				downloading: !! ( value && value.downloading ),
				progress: value ? Math.min( 1, Math.max( 0, Number( value.progress ) || 0 ) ) : 0,
				full: !! ( value && value.full ),
			};
			glyphs();
		}

		/**
		 * What the panel adds to the device's health report (#238): its
		 * failed polls of the last hour and the seconds since the last.
		 *
		 * @return {Object} The fields.
		 */
		function health() {
			var now = Date.now();
			lost = lost.filter( function ( at ) {
				return now - at < FAILURES_FOR;
			} );
			var fields = { failures: lost.length };
			if ( lost.length ) {
				fields.failure_ago = Math.max( 0, Math.round( ( now - lost[ lost.length - 1 ] ) / 1000 ) );
			}
			return fields;
		}

		function region( name ) {
			return regions[ name ] ? regions[ name ].el : null;
		}

		function drawLogo() {
			var el = region( 'logo' );
			if ( ! el ) {
				return;
			}
			el.textContent = '';
			if ( config.logo ) {
				var img = doc.createElement( 'img' );
				img.src = config.logo;
				img.alt = config.site || '';
				el.appendChild( img );
			} else {
				var name = doc.createElement( 'span' );
				name.textContent = config.site || '';
				el.appendChild( name );
			}
		}

		/**
		 * The clock, in the site's timezone.
		 */
		function tick() {
			var el = region( 'clock' );
			if ( ! el ) {
				return;
			}
			var now = new Date( Date.now() );
			if ( ! clockFormat ) {
				try {
					clockFormat = new Intl.DateTimeFormat( config.locale || undefined, {
						timeZone: config.timezone || undefined,
						weekday: 'short',
						day: 'numeric',
						month: 'short',
						hour: '2-digit',
						minute: '2-digit',
					} );
				} catch {
					// A timezone the browser does not know: the device's own.
					clockFormat = new Intl.DateTimeFormat( config.locale || undefined, {
						weekday: 'short',
						day: 'numeric',
						month: 'short',
						hour: '2-digit',
						minute: '2-digit',
					} );
				}
			}
			el.textContent = clockFormat.format( now );
			el.setAttribute( 'datetime', now.toISOString() );
		}

		/**
		 * The panel's options as classes and its colours as custom
		 * properties.
		 *
		 * @param {Object} options The configuration.
		 */
		function style( options ) {
			var kept = [ 'is-calling', 'is-offline', 'has-message', 'has-emergency' ].filter( function ( name ) {
				return rootEl.classList.contains( name );
			} );
			rootEl.className = [ 'wc-panel', 'wc-panel-layout-' + layout,
				'is-' + ( 'portrait' === options.orientation ? 'portrait' : 'landscape' ) ].concat( kept ).join( ' ' );
			rootEl.style.setProperty( '--wc-p-accent', options.accent );
			rootEl.style.setProperty( '--wc-p-accent-ink', options.accent_ink );
			rootEl.style.setProperty( '--wc-p-bg', options.background );
			rootEl.style.setProperty( '--wc-p-bg-ink', options.background_ink );
			rootEl.style.setProperty( '--wc-p-hold', ( CALL_HOLD / 1000 ) + 's' );
			toggle( 'logo', !! options.logo );
			toggle( 'clock', !! options.clock );
		}

		/**
		 * Hand the stage to the content player (#34): the media layer, the
		 * playlist region when the configuration names any of the track's
		 * name, artist or album (#121), which of them it names, which the
		 * player fills and shows, and where the position dots show (#119).
		 * Said again only when any of them changes.
		 *
		 * @param {Object} options The configuration.
		 */
		function stage( options ) {
			var media = rootEl.querySelector( '[data-waitcast-media]' );
			var list = region( 'playlist' );
			var track = { title: false !== options.track_title, artist: false !== options.track_artist, album: !! options.track_album, lead: !! options.now_playing };
			if ( list && ! ( track.title || track.artist || track.album ) ) {
				list.hidden = true;
				list = null;
			}
			var dots = { media: false !== options.dots_media, posts: false !== options.dots_posts };
			var same = stageSaid.dots && dots.media === stageSaid.dots.media && dots.posts === stageSaid.dots.posts &&
				track.title === stageSaid.track.title && track.artist === stageSaid.track.artist && track.album === stageSaid.track.album && track.lead === stageSaid.track.lead;
			if ( media === stageSaid.media && list === stageSaid.playlist && same ) {
				return;
			}
			stageSaid = { media: media, playlist: list, dots: dots, track: track };
			doc.dispatchEvent( new win.CustomEvent( 'waitcast:stage', { detail: stageSaid } ) );
		}

		function toggle( name, shown ) {
			var el = region( name );
			if ( el ) {
				el.hidden = ! shown;
			}
		}

		function fill( name, values, shown ) {
			var entry = regions[ name ];
			if ( ! entry ) {
				return;
			}
			fillRegion( entry.el, entry.pristine, values );
			entry.el.hidden = false === shown;
		}

		/**
		 * The weather beside the clock (#225): the icon of its conditions,
		 * the temperature and today's range, or nothing when the location
		 * has no forecast or the configuration hides it.
		 *
		 * @param {?Object} current The board's weather, or null.
		 * @param {boolean} wanted  Whether the configuration shows it.
		 */
		function weather( current, wanted ) {
			var shown = wanted && !! current;
			fill( 'weather', shown ? { temperature: current.temperature, high: current.high, low: current.low } : {}, shown );
			if ( shown && regions.weather ) {
				regions.weather.el.querySelectorAll( '[data-waitcast-weather]' ).forEach( function ( el ) {
					el.hidden = el.getAttribute( 'data-waitcast-weather' ) !== current.icon;
				} );
			}
		}

		function fillNext( data ) {
			var entry = regions.next;
			if ( ! entry ) {
				return;
			}
			var waiting = data.waiting || {};
			fillRegion( entry.el, entry.pristine, {
				more: data.more,
				waiting: waiting.total,
				general: waiting.general,
				priority: waiting.priority,
			} );
			var list = entry.el.querySelector( '[data-waitcast-list]' );
			var item = entry.pristine.querySelector( '[data-waitcast-item]' );
			if ( list ) {
				list.textContent = '';
				data.next.forEach( function ( ticket ) {
					if ( item ) {
						var copy = item.cloneNode( true );
						apply( copy, { ticket: ticket.code, service: ticket.service } );
						list.appendChild( copy );
					}
				} );
			}
			var more = entry.el.querySelector( '[data-waitcast-panel="more"]' );
			if ( more ) {
				more.hidden = ! ( data.more > 0 );
			}
			entry.el.hidden = 0 === data.next.length && ! ( data.more > 0 );
		}

		/**
		 * Mark a new call for CALL_HOLD. The first board after a load is not
		 * a new call: it was announced before the reload.
		 *
		 * @param {?Object} current The call.
		 * @param {number}  repeat  How many more times the voice says it.
		 */
		function announce( current, repeat ) {
			var key = current ? current.key : '';
			var first = null === lastKey;
			if ( key === lastKey ) {
				return;
			}
			lastKey = key;
			if ( first || ! current ) {
				return;
			}
			// A call that arrives while another holds restarts the return
			// bar: the class comes off, a reflow, and it goes back on.
			rootEl.classList.remove( 'is-calling' );
			rootEl.getBoundingClientRect();
			rootEl.classList.add( 'is-calling' );
			clear( 'hold' );
			timers.hold = win.setTimeout( function () {
				timers.hold = null;
				rootEl.classList.remove( 'is-calling' );
			}, CALL_HOLD );
			doc.dispatchEvent( new win.CustomEvent( 'waitcast:call', { detail: Object.assign( {}, current, { repeat: Number( repeat ) || 0 } ) } ) );
		}

		/**
		 * Show the board's message, or take it off. The region is filled
		 * again on every board, since a new layout starts it pristine.
		 *
		 * `fresh` is false on the first board after a load: the message was
		 * announced before the reload, so the chime does not play again.
		 *
		 * @param {?Object} current `{ id, title, body, seconds }`, or null.
		 */
		function message( current ) {
			var shown = !! ( current && current.id && current.seconds > 0 );
			fill( 'message', shown ? { title: current.title, body: current.body } : {}, shown );
			var id = shown ? String( current.id ) : '';
			if ( id === messageId ) {
				return;
			}
			messageId = id;
			clear( 'message' );
			rootEl.classList.toggle( 'has-message', shown );
			if ( shown ) {
				timers.message = win.setTimeout( function () {
					timers.message = null;
					message( null );
				}, current.seconds * 1000 );
			}
			doc.dispatchEvent( new win.CustomEvent( 'waitcast:message', { detail: shown ? Object.assign( {}, current, { fresh: drawn } ) : null } ) );
		}

		/**
		 * Show the board's emergency notice, or take it off. The element
		 * lives outside the layout, so a redraw never touches it.
		 *
		 * @param {?Object} current `{ id, title, body, seconds }`, or null.
		 */
		function emergency( current ) {
			var shown = !! ( current && current.id && current.seconds > 0 );
			var id = shown ? String( current.id ) : '';
			if ( id === emergencyId ) {
				return;
			}
			emergencyId = id;
			clear( 'emergency' );
			var el = doc.querySelector( '[data-wc-panel="emergency"]' );
			if ( el ) {
				var label = el.querySelector( '[data-wc-emergency="label"]' );
				var title = el.querySelector( '[data-wc-emergency="title"]' );
				if ( label ) {
					label.textContent = shown ? String( current.label || '' ) : '';
				}
				Array.prototype.slice.call( el.classList ).forEach( function ( name ) {
					if ( 0 === name.indexOf( 'is-level-' ) ) {
						el.classList.remove( name );
					}
				} );
				if ( shown && /^[a-z]+$/.test( String( current.level || '' ) ) ) {
					el.classList.add( 'is-level-' + current.level );
				}
				var body = el.querySelector( '[data-wc-emergency="body"]' );
				if ( title ) {
					title.textContent = shown ? String( current.title || '' ) : '';
				}
				if ( body ) {
					body.textContent = shown ? String( current.body || '' ) : '';
					body.hidden = ! ( shown && current.body );
				}
				el.hidden = ! shown;
			}
			rootEl.classList.toggle( 'has-emergency', shown );
			if ( shown ) {
				timers.emergency = win.setTimeout( function () {
					timers.emergency = null;
					emergency( null );
				}, current.seconds * 1000 );
			}
			doc.dispatchEvent( new win.CustomEvent( 'waitcast:emergency', { detail: shown ? Object.assign( {}, current, { fresh: drawn } ) : null } ) );
		}

		/**
		 * Draw a board.
		 *
		 * @param {Object} data The panel route's answer.
		 */
		function draw( data ) {
			board = data;
			var options = data.config || {};
			if ( ! mount( options.layout || 'd' ) ) {
				return;
			}
			style( options );
			stage( options );
			fill( 'content', { location: data.location } );
			var queued = ( data.waiting || {} ).total;
			// Outside the hours (#184) an empty queue reads "Service closed";
			// a board without `issuing` is open, as before.
			var closed = ! queued && false === data.issuing;
			fill( 'call', Object.assign( callValues( data.current ), {
				queued: queued,
				// 1 or 0: `present()` counts false as a value.
				closed: closed ? 1 : 0,
				open: ! queued && ! closed ? 1 : 0,
				opens: closed ? data.opens || '' : '',
			} ) );
			if ( regions.call ) {
				regions.call.el.classList.toggle( 'is-idle', ! data.current );
			}
			fill( 'previous', callValues( data.previous ), !! data.previous );
			weather( data.weather || null, false !== options.weather );
			fillNext( data );
			message( data.message || null );
			emergency( data.emergency || null );
			// Today's figures, which a figures item draws (#186).
			doc.dispatchEvent( new win.CustomEvent( 'waitcast:figures', { detail: data.figures || null } ) );
			// Where the location stands, for the items' play rules (#189).
			doc.dispatchEvent( new win.CustomEvent( 'waitcast:status', { detail: data.phase ? { phase: data.phase, waiting: Number( ( data.waiting || {} ).total ) || 0 } : null } ) );
			announce( data.current, options.repeat );
			drawn = true;
		}

		function offline( shown ) {
			toggle( 'offline', shown );
			if ( rootEl.classList.contains( 'is-offline' ) !== shown ) {
				// The voice stops while the site does not answer (#30).
				doc.dispatchEvent( new win.CustomEvent( 'waitcast:offline', { detail: shown } ) );
			}
			rootEl.classList.toggle( 'is-offline', shown );
		}

		function failed() {
			failures++;
			lost.push( Date.now() );
			if ( failures >= OFFLINE_AFTER ) {
				offline( true );
			}
			glyphs();
		}

		function answered() {
			failures = 0;
			offline( false );
			glyphs();
		}

		/**
		 * Ask for the board once, sending the last ETag.
		 *
		 * @return {Promise<void>} Settles when the answer is drawn.
		 */
		function poll() {
			var headers = etag ? { 'If-None-Match': etag } : {};
			return env.device.request( 'panel', { headers: headers } ).then( function ( answer ) {
				if ( 401 === answer.status || 403 === answer.status ) {
					// No longer a panel: the device page shows the pairing.
					stop();
					return;
				}
				if ( 304 === answer.status ) {
					answered();
					return;
				}
				if ( ! answer.ok || ! answer.data ) {
					failed();
					return;
				}
				answered();
				etag = ( answer.headers && answer.headers.get( 'ETag' ) ) || '';
				draw( answer.data );
			}, failed );
		}

		function schedule() {
			if ( ! running ) {
				return;
			}
			timers.poll = win.setTimeout( function () {
				timers.poll = null;
				poll().then( schedule );
			}, failures >= OFFLINE_AFTER ? POLL_OFFLINE : POLL_EVERY );
		}

		/**
		 * Take the screen over from the device page and start polling.
		 *
		 * @return {Promise<void>} Settles when the first board is in.
		 */
		function start() {
			stop();
			running = true;
			var paired = doc.querySelector( '[data-wc-part="paired"]' );
			if ( paired ) {
				paired.hidden = true;
			}
			rootEl.hidden = false;
			if ( env.device.report ) {
				env.device.report( health );
			}
			timers.clock = win.setInterval( tick, CLOCK_EVERY );
			return poll().then( schedule );
		}

		/**
		 * Stop every timer.
		 */
		function stop() {
			running = false;
			Object.keys( timers ).forEach( clear );
		}

		return {
			start: start,
			stop: stop,
			poll: poll,
			draw: draw,
			media: setMedia,
			health: health,
			state: function () {
				return { layout: layout, etag: etag, failures: failures, lost: lost.length, media: media, board: board, running: running, message: messageId, emergency: emergencyId };
			},
		};
	}

	var api = {
		createPanel: createPanel,
		fillText: fillText,
		fillRegion: fillRegion,
		present: present,
		POLL_EVERY: POLL_EVERY,
		POLL_OFFLINE: POLL_OFFLINE,
		OFFLINE_AFTER: OFFLINE_AFTER,
		CALL_HOLD: CALL_HOLD,
		FAILURES_FOR: FAILURES_FOR,
	};

	if ( typeof module === 'object' && module.exports ) {
		module.exports = api;
		return;
	}

	var waitcast = root.WaitCast || {};
	var panel = null;
	function begin( device ) {
		if ( ! device || 'panel' !== device.kind || ! waitcast.device ) {
			return;
		}
		panel = panel || createPanel( {
			window: root,
			config: root.waitcastPanel || {},
			device: waitcast.device,
		} );
		panel.media( mediaState );
		panel.start();
	}
	// Kept, so a panel made after the content player spoke has it (#238).
	var mediaState = null;
	root.document.addEventListener( 'waitcast:media', function ( event ) {
		mediaState = event.detail || null;
		if ( panel ) {
			panel.media( mediaState );
		}
	} );
	root.document.addEventListener( 'waitcast:device', function ( event ) {
		begin( event.detail );
	} );
	begin( waitcast.device ? waitcast.device.device() : null );
}( typeof window !== 'undefined' ? window : this ) );
