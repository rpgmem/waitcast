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
 * `is-calling` for CALL_HOLD. The board's `calls` are the recent calls,
 * oldest first (#543): the new ones queue and show one at a time, each
 * staying AFTER_SOUND past the end of its sound (`waitcast:speaking`
 * false) before the next, so calls made within one poll are neither lost
 * nor cut, with "Previous" showing the call before the one on screen; a
 * call again of a ticket still waiting there is ignored, since it will be
 * announced anyway; layout B uses it to give the call the
 * content's area, with a bar counting CALL_HOLD down (`--wc-p-hold`), and `waitcast:call` carries it, with the configuration's `repeat`,
 * to the voice. After OFFLINE_AFTER failed polls in a row the `offline`
 * region shows, and the next answer hides it; `waitcast:offline` says each
 * change. The stage's media layer and the playlist go to the content player
 * through `waitcast:stage`.
 *
 * A new-ticket alert (#546), the board's `wake`, joins that queue after
 * the calls: shown once per id in the call's place (`is-wake`, the call
 * block's outline with "Attention" and its text, the last call under
 * "Previous"), marking the panel `is-calling` like a call, and handed to the
 * voice through `waitcast:wake`. A call that arrives before it shows, or
 * while it shows, takes its place and drops it; a message on screen makes
 * it wait, and one left waiting WAKE_STALE is dropped. The first board
 * after a load shows none.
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
 * Right of the clock, the device's own state (#238): a poll that got no
 * answer shows the connection glyph until the next answer, the content
 * player's `waitcast:media` shows the download ring and the storage glyph.
 * A poll the site answered with an error (a 5xx, the 503 of WordPress's
 * maintenance mode during an update) is the site's, not the panel's
 * connection, so it never lights the glyph (#281); either kind counts
 * towards the offline screen, because the board is stale either way. The
 * failures of the last hour go to the device's health report apart, each as
 * a count and the seconds since the last one, so the device's clock never
 * reaches the site.
 *
 * Burn-in protection (#239). The layout sits inside a margin of ORBIT_REACH
 * steps of 0.1vmin on each side and moves one step on each axis along a path
 * ({@link orbit}) on which each axis sweeps the whole margin and back, on
 * periods that differ, so the corners are visited in turn. A step is taken
 * when the content player puts a new item on the stage (`waitcast:shown`)
 * and ORBIT_MIN has passed since the last one, so the move hides in a change
 * the eye expects; ORBIT_EVERY without one takes it anyway (#276). The steps
 * are counted in localStorage, so a reload keeps the path. Each offset is
 * rounded to whole pixels, and no step is taken while a call is highlighted. With the
 * configuration's `dark_closed` the location's closed phase blacks the
 * screen out when the content player (`waitcast:playing`) has nothing on the
 * stage, with a dim clock that moves every DARK_MOVE ({@link darkSpot}); a
 * call, a message or an emergency lights the panel again. A call's solid
 * block lights only around the call: the configuration's `highlight`
 * seconds ({@link highlightFor}) after it, counted again from the end of
 * the voice (`waitcast:speaking` false), the block rests, a dark outline
 * reading "Wait for your call", and the call moves to the previous ticket's
 * place as the last call, so whoever looked away still finds it there.
 */
( function ( root ) {
	'use strict';

	var POLL_EVERY = 2 * 1000;
	var POLL_OFFLINE = 5 * 1000;
	// The change signal (#450, #687): its address and the heartbeat come in
	// the route's headers, and signal.js reads it.
	var Signals = 'undefined' !== typeof module && module.exports ? require( './signal.js' ) : root.WaitCast.signal;
	var LastHour = 'undefined' !== typeof module && module.exports ? require( './device.js' ).lastHour : root.WaitCast.lastHour;
	var Colors = 'undefined' !== typeof module && module.exports ? require( './color.js' ) : root.WaitCast.color;
	var Fit = 'undefined' !== typeof module && module.exports ? require( './fit.js' ) : root.WaitCast.fit;
	var OFFLINE_AFTER = 3;
	var CALL_HOLD = 10 * 1000;
	// The call queue (#543): each call stays on screen AFTER_SOUND past the
	// end of its sound before the next takes its place, and never longer
	// than SHOW_CAP when the voice does not say it ended.
	var AFTER_SOUND = 2 * 1000;
	var SHOW_CAP = 30 * 1000;
	// A new-ticket alert (#546) left waiting longer than this is old news.
	var WAKE_STALE = 60 * 1000;
	var CLOCK_EVERY = 15 * 1000;
	// The clocks show the time alone, on the 24-hour clock in every locale (#816).
	var CLOCK_PARTS = { hour: '2-digit', minute: '2-digit', hourCycle: 'h23' };
	var ORBIT_EVERY = 30 * 1000;
	var ORBIT_MIN = 15 * 1000;
	var ORBIT_KEY = 'waitcast-orbit';
	// The last test call played (#321).
	var SOUND_TEST_KEY = 'waitcast-sound-test';
	var ORBIT_REACH = 20;
	var ORBIT_PERIOD_X = 80;
	var ORBIT_PERIOD_Y = 76;
	var DARK_MOVE = 3 * 60 * 1000;
	var HIGHLIGHT_MIN = 10;
	var HIGHLIGHT_MAX = 120;
	var HIGHLIGHT_DEFAULT = 20;
	// The loading screen (#307): at least LOADING_MIN, "Connecting" from
	// CONNECTING_AT, and the stored board at LOADING_GIVE_UP.
	var LOADING_MIN = 2500;
	var CONNECTING_AT = 5 * 1000;
	var LOADING_GIVE_UP = 20 * 1000;
	// A panel started without a network asks again after these, then every
	// last one, until the site answers.
	var BOOT_RETRY = [ 10 * 1000, 20 * 1000, 40 * 1000, 80 * 1000, 160 * 1000 ];
	var BOARD_KEY = 'waitcast-board';
	// A priority level's colour slug, as the board sends it (#504).
	var TIER_COLOR = /^[a-z]{1,12}$/;

	/**
	 * A board as it is kept for a restart without a network (#307): what is
	 * bound to a moment (a message, an emergency, the diagnostic card) is
	 * left out, since its seconds would be counted again from the restart.
	 *
	 * @param {Object} data The panel route's answer.
	 * @return {Object} The board to keep.
	 */
	function keepable( data ) {
		var kept = Object.assign( {}, data );
		delete kept.message;
		delete kept.emergency;
		delete kept.diagnostic;
		delete kept.sound_test;
		return kept;
	}

	/**
	 * How long a call stays highlighted (#239), from the configuration's
	 * `highlight` seconds, held to the range the setting allows.
	 *
	 * @param {Object} options The configuration.
	 * @return {number} Milliseconds.
	 */
	function highlightFor( options ) {
		var seconds = Number( options && options.highlight );
		if ( ! isFinite( seconds ) || seconds <= 0 ) {
			seconds = HIGHLIGHT_DEFAULT;
		}
		return Math.min( HIGHLIGHT_MAX, Math.max( HIGHLIGHT_MIN, Math.round( seconds ) ) ) * 1000;
	}

	/**
	 * A triangle wave over `-reach..reach`, one step a tick.
	 *
	 * @param {number} tick   The tick.
	 * @param {number} period Ticks for a whole sweep and back.
	 * @return {number} The step.
	 */
	function sweep( tick, period ) {
		var half = period / 2;
		var at = ( ( tick % period ) + period ) % period;
		return ( at <= half ? at : period - at ) - half / 2;
	}

	/**
	 * Where the layout stands at a tick of the orbit (#239), in steps of
	 * 0.1vmin from the centre: each axis sweeps its whole reach and back,
	 * and the two periods differ, so the path drifts over every corner.
	 *
	 * @param {number} tick The tick.
	 * @return {{x: number, y: number}} The steps.
	 */
	function orbit( tick ) {
		return { x: sweep( tick, ORBIT_PERIOD_X ), y: sweep( tick, ORBIT_PERIOD_Y ) };
	}

	/**
	 * A number of 0.1vmin steps in whole pixels, since a fractional offset
	 * blurs text on a TV.
	 *
	 * @param {number} steps The steps.
	 * @param {number} short The screen's short side, in pixels.
	 * @return {number} The pixels.
	 */
	function orbitPixels( steps, short ) {
		return Math.round( steps * short / 1000 ) || 0;
	}

	/**
	 * Where the dark screen's clock stands, in percent of the screen: the
	 * cells of a three-by-three grid, in an order that jumps across the
	 * screen.
	 *
	 * @param {number} index The move.
	 * @return {{x: number, y: number}} The position.
	 */
	function darkSpot( index ) {
		var order = [ 4, 0, 8, 2, 6, 1, 7, 3, 5 ];
		var cell = order[ ( ( index % order.length ) + order.length ) % order.length ];
		var at = [ 25, 50, 75 ];
		return { x: at[ cell % 3 ], y: at[ Math.floor( cell / 3 ) ] };
	}

	var TOKEN = /\{\{\s*([a-z_]+)\s*\}\}/g;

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
		// A priority level's colour (#504), on what wears it: a slug only,
		// so nothing else reaches a class name.
		if ( TIER_COLOR.test( String( values.tier || '' ) ) ) {
			node.querySelectorAll( '[data-waitcast-tier]' ).forEach( function ( el ) {
				el.classList.add( 'is-tier-' + values.tier );
			} );
		}
		// The level's name on its one mark, for a screen reader (#512): the
		// mark shows "80+" or the icon, never the name beside it.
		if ( present( values.level ) ) {
			node.querySelectorAll( '[data-waitcast-tier]' ).forEach( function ( el ) {
				el.setAttribute( 'aria-label', String( values.level ) );
			} );
		}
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
	 * Show as many of a list's items as its box holds, in order, and the
	 * ellipsis after them when any ticket is left out, here or by the board
	 * (#1030). The list's box is what the layout gives it, with its overflow
	 * hidden, so a list that would run past it, down or across, loses its
	 * last items until it fits; the first always stays.
	 *
	 * @param {Element}  list The list.
	 * @param {?Element} more The ellipsis.
	 * @param {boolean}  past Whether the board already left tickets out.
	 * @return {number} How many items were left out here.
	 */
	function trimList( list, more, past ) {
		var items = Array.prototype.filter.call( list.children, function ( el ) {
			return el.hasAttribute( 'data-waitcast-item' );
		} );
		items.forEach( function ( el ) {
			el.hidden = false;
		} );
		if ( more ) {
			more.hidden = ! past;
		}
		var over = function () {
			return list.scrollHeight > list.clientHeight + 1 || list.scrollWidth > list.clientWidth + 1;
		};
		var cut = 0;
		for ( var i = items.length - 1; i > 0 && over(); i-- ) {
			items[ i ].hidden = true;
			cut++;
			// Shown now, it takes its own room, which the loop then measures.
			if ( more ) {
				more.hidden = false;
			}
		}
		return cut;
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
			// 1 or 0: `present()` counts false as a value.
			priority: call.priority ? 1 : 0,
			level: call.level || '',
			mark: call.level_mark || '',
			tier: call.level_color || '',
			service: call.service,
			place: call.place || '',
			name: call.name,
		} : {};
	}

	/**
	 * Give a ticket's card its service's colour (#345): the accent and its
	 * text colour on that element, so the card reads in the service's colour
	 * and everything else keeps the panel's. With no colour, or no ticket,
	 * the properties go and the card takes the panel's accent again, so a
	 * resting or idle call never keeps the last service's colour.
	 *
	 * @param {?Element} el     The card.
	 * @param {?Object}  ticket The ticket, with `color` and `ink`, or null.
	 */
	function tint( el, ticket ) {
		if ( ! el ) {
			return;
		}
		var color = ticket ? Colors.hex( ticket.color ) : '';
		var ink = color ? Colors.hex( ticket.ink ) : '';
		if ( color && ink ) {
			el.style.setProperty( '--wc-p-accent', color );
			el.style.setProperty( '--wc-p-accent-ink', ink );
		} else {
			el.style.removeProperty( '--wc-p-accent' );
			el.style.removeProperty( '--wc-p-accent-ink' );
		}
		el.classList.toggle( 'has-color', !! ( color && ink ) );
	}

	/**
	 * The panel's controller.
	 *
	 * @param {Object} env        What it runs against.
	 * @param {Window} env.window The window.
	 * @param {Object} env.config The page's data (locale, timezone, logo, site).
	 * @param {Object} env.device The device controller.
	 * @param {Object} [env.plays] The counter of what the panel showed (#649).
	 * @return {Object} The controller.
	 */
	function createPanel( env ) {
		var win = env.window;
		var doc = win.document;
		var config = env.config || {};
		var rootEl = doc.querySelector( '[data-wc-panel="root"]' );
		// A code shrinks to its box rather than overflow it, whatever its
		// length (#759): the call's and the next tickets'. So do the site's
		// name and the line beside it, which share one row (#816).
		if ( rootEl ) {
			Fit.watch( rootEl, '.wc-panel-ticket, .wc-panel-previous-ticket, .wc-panel-next-ticket, .wc-panel-logo > span, .wc-panel-now', win );
		}
		// The next tickets are trimmed to their box again when it changes
		// size, and when a web font changes theirs (#1030).
		var trimPending = false;
		var trimSoon = function () {
			if ( trimPending ) {
				return;
			}
			trimPending = true;
			( win.requestAnimationFrame || function ( fn ) {
				return win.setTimeout( fn, 16 );
			} ).call( win, function () {
				trimPending = false;
				trimNext();
			} );
		};
		var sizes = win.ResizeObserver ? new win.ResizeObserver( trimSoon ) : null;
		if ( 'function' === typeof win.addEventListener ) {
			win.addEventListener( 'resize', trimSoon );
		}
		if ( doc.fonts && doc.fonts.addEventListener ) {
			doc.fonts.addEventListener( 'loadingdone', trimSoon );
		}
		var layout = null;
		// The tokens the current theme set on the root (#777).
		var themed = [];
		var regions = {};
		var etag = '';
		// The change signal (#450): the file's address, the heartbeat, what
		// it said last and when the route was last asked.
		var signal = Signals.create( {
			fetch: function ( url, options ) {
				return win.fetch( url, options );
			},
			setTimeout: function ( fn, ms ) {
				return win.setTimeout( fn, ms );
			},
			clearTimeout: function ( id ) {
				win.clearTimeout( id );
			},
			AbortController: win.AbortController,
		} );
		var lastKey = null;
		// The call queue (#543): the keys of the board's recent calls, null
		// before the first board; the calls still to announce; the one on
		// screen ({ call, prior, repeat }); and the last one shown.
		var seen = null;
		var pending = [];
		var showing = null;
		var lastShown = null;
		// The last new-ticket alert queued (#546), null before the first board.
		var wakeSeen = null;
		var board = null;
		var failures = 0;
		var dropped = 0;
		var lost = LastHour( 'failures', 'failure_ago' );
		var refused = LastHour( 'site_errors', 'site_error_ago' );
		var media = { downloading: false, progress: 0, full: false };
		var playing = false;
		var dark = false;
		var darkFormat = null;
		var resting = false;

		/**
		 * The time on the site's clock (#266): the device's measure of it, or
		 * this computer's clock where the device has none.
		 *
		 * @return {number} Milliseconds since the epoch.
		 */
		function siteNow() {
			return env.device && 'function' === typeof env.device.now ? env.device.now() : Date.now();
		}
		var speaking = false;
		var running = false;
		var timers = { poll: null, clock: null, hold: null, rest: null, after: null, cap: null, message: null, emergency: null, orbit: null, connecting: null, giveUp: null, loaded: null };
		var orbitCount = storedOrbit();
		var orbitAt = null;
		var messageId = '';
		var diagnosticId = '';
		var soundTestId = storedSoundTest();
		var lastAnswer = 0;
		var emergencyId = '';
		var drawn = false;
		// What the panel showed (#649): a message or a notice keeps the first
		// and the last time it was on the screen, by kind.
		var plays = env.plays && 'function' === typeof env.plays.seen ? env.plays : null;
		var noticed = { message: null, emergency: null };
		var clockFormat = null;
		var loading = false;
		var loadingAt = 0;
		var backoff = null;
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
			// Imported, never cloned: a clone stays in the template's inert
			// document, where an image does not load (#256).
			rootEl.replaceChildren( doc.importNode( template.content, true ) );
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
			show( 'net', dropped > 0 );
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
		 * Whether the content player has an item on the stage (#239).
		 *
		 * @param {boolean} value Whether it has.
		 */
		function setPlaying( value ) {
			playing = true === value;
			shade();
		}

		/**
		 * The steps taken so far, kept by the browser so a reload carries on
		 * along the path; 0 where storage is refused.
		 *
		 * @return {number} The count.
		 */
		function storedOrbit() {
			try {
				var value = parseInt( win.localStorage.getItem( ORBIT_KEY ), 10 );
				return isFinite( value ) && value >= 0 ? value : 0;
			} catch ( e ) {
				return 0;
			}
		}

		/**
		 * Put the layout where the orbit stands.
		 */
		function place() {
			var at = orbit( orbitCount );
			var short = Math.min( win.innerWidth || 0, win.innerHeight || 0 );
			rootEl.style.setProperty( '--wc-p-orbit-x', orbitPixels( at.x, short ) + 'px' );
			rootEl.style.setProperty( '--wc-p-orbit-y', orbitPixels( at.y, short ) + 'px' );
		}

		/**
		 * Take the orbit's next step (#239, #276) when one is due: on a new
		 * item on the stage once ORBIT_MIN has passed, otherwise once
		 * ORBIT_EVERY has; never while a call is highlighted (held, or lit
		 * before it rests), which keeps it where people are reading it.
		 *
		 * @param {boolean} [change] Whether the stage just changed.
		 */
		function step( change ) {
			if ( null === orbitAt ) {
				orbitAt = Date.now();
				place();
			}
			clear( 'orbit' );
			timers.orbit = win.setTimeout( step, ORBIT_EVERY );
			if ( rootEl.classList.contains( 'is-calling' ) || ( board && board.current && ! resting ) ) {
				return;
			}
			var since = Date.now() - orbitAt;
			if ( since < ( true === change ? ORBIT_MIN : ORBIT_EVERY ) ) {
				clear( 'orbit' );
				timers.orbit = win.setTimeout( step, ORBIT_EVERY - since );
				return;
			}
			orbitCount += 1;
			orbitAt = Date.now();
			try {
				win.localStorage.setItem( ORBIT_KEY, String( orbitCount ) );
			} catch ( e ) {
				// The step still moves the screen; only a reload restarts the path.
			}
			place();
		}

		/**
		 * Black the screen out while the location is closed and nothing
		 * plays, when the configuration says so (#239); a call, a message
		 * and an emergency keep it lit.
		 */
		function shade() {
			var el = doc.querySelector( '[data-wc-panel="dark"]' );
			var options = ( board && board.config ) || {};
			dark = running && !! board && 'closed' === board.phase && false !== options.dark_closed && ! playing &&
				! [ 'is-calling', 'has-message', 'has-emergency' ].some( function ( name ) {
					return rootEl.classList.contains( name );
				} );
			rootEl.classList.toggle( 'is-dark', dark );
			if ( ! el ) {
				return;
			}
			el.hidden = ! dark;
			if ( ! dark ) {
				return;
			}
			var clock = el.querySelector( '[data-wc-dark="clock"]' );
			if ( clock ) {
				var now = new Date( siteNow() );
				darkFormat = darkFormat || new Intl.DateTimeFormat( config.locale || undefined, Object.assign( { timeZone: config.timezone || undefined }, CLOCK_PARTS ) );
				clock.textContent = darkFormat.format( now );
				clock.setAttribute( 'datetime', now.toISOString() );
				var spot = darkSpot( Math.floor( siteNow() / DARK_MOVE ) );
				el.style.setProperty( '--wc-p-dark-x', spot.x + '%' );
				el.style.setProperty( '--wc-p-dark-y', spot.y + '%' );
			}
		}

		/**
		 * What the panel adds to the device's health report (#238): the polls
		 * of the last hour that got no answer and those the site answered
		 * with an error (#281), each with the seconds since the last.
		 *
		 * @return {Object} The fields.
		 */
		function health() {
			return Object.assign( lost.fields(), refused.fields() );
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
				// Up to two lines, then smaller (#816).
				name.setAttribute( 'data-wc-fit', 'lines' );
				name.textContent = config.site || '';
				el.appendChild( name );
			}
		}

		/**
		 * The clock, in the site's timezone: the time alone, on the 24-hour
		 * clock whatever the locale, so the line under the logo always fits
		 * its column (#816).
		 */
		function tick() {
			step();
			shade();
			var el = region( 'clock' );
			if ( ! el ) {
				return;
			}
			var now = new Date( siteNow() );
			if ( ! clockFormat ) {
				try {
					clockFormat = new Intl.DateTimeFormat( config.locale || undefined, Object.assign( { timeZone: config.timezone || undefined }, CLOCK_PARTS ) );
				} catch {
					// A timezone the browser does not know: the device's own.
					clockFormat = new Intl.DateTimeFormat( config.locale || undefined, CLOCK_PARTS );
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
			var kept = [ 'is-calling', 'is-resting', 'is-offline', 'is-loading', 'has-message', 'has-emergency' ].filter( function ( name ) {
				return rootEl.classList.contains( name );
			} );
			rootEl.className = [ 'wc-panel', 'wc-panel-layout-' + layout, 'wc-panel-theme-' + ( options.theme || 'default' ),
				'is-' + ( 'portrait' === options.orientation ? 'portrait' : 'landscape' ) ].concat( kept ).join( ' ' );
			// The layout a card is drawn for (#777), and the theme's tokens:
			// the previous theme's leave first, so a switch takes nothing along.
			rootEl.setAttribute( 'data-wc-layout', layout );
			themed.forEach( function ( name ) {
				rootEl.style.removeProperty( name );
			} );
			themed = Object.keys( options.theme_tokens || {} ).filter( function ( name ) {
				return /^--wc-p-[a-z0-9-]+$/.test( name );
			} );
			themed.forEach( function ( name ) {
				rootEl.style.setProperty( name, String( options.theme_tokens[ name ] ) );
			} );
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
						// The next tickets stay neutral (#428): only the call
						// wears its service's colour.
						apply( copy, {
							ticket: ticket.code,
							service: ticket.service,
							priority: ticket.priority ? 1 : 0,
							level: ticket.level || '',
							mark: ticket.level_mark || '',
							tier: ticket.level_color || '',
						} );
						list.appendChild( copy );
					}
				} );
			}
			entry.el.hidden = 0 === data.next.length && ! ( data.more > 0 );
			if ( sizes ) {
				sizes.disconnect();
				if ( list ) {
					sizes.observe( list );
				}
			}
			trimNext();
		}

		/**
		 * Fit the next tickets to the list's box (#1030).
		 */
		function trimNext() {
			var entry = regions.next;
			var list = entry ? entry.el.querySelector( '[data-waitcast-list]' ) : null;
			if ( ! list || ! board ) {
				return;
			}
			trimList( list, entry.el.querySelector( '[data-waitcast-panel="more"]' ), board.more > 0 );
		}

		/**
		 * Fill the call and the previous ticket from the board. While the
		 * call rests (#239) the block reads "Wait for your call" and the
		 * call takes the previous ticket's place as the last call.
		 */
		function drawCall() {
			var data = board || {};
			if ( regions.call ) {
				regions.call.el.classList.toggle( 'is-wake', !! ( showing && showing.wake ) );
			}
			if ( showing && showing.wake ) {
				// The alert in the call's place (#546); the last call reads
				// under "Previous", as while the block rests.
				fill( 'call', { wake: showing.wake.text } );
				if ( regions.call ) {
					regions.call.el.classList.add( 'is-idle' );
					regions.call.el.classList.remove( 'is-resting' );
					tint( regions.call.el, null );
				}
				var called = data.current || null;
				fill( 'previous', Object.assign( callValues( called ), { last: called ? 1 : 0 } ), !! called );
				rootEl.classList.remove( 'is-resting' );
				return;
			}
			var current = data.current || null;
			var prior = data.previous;
			if ( showing && ( ! current || showing.call.key !== current.key ) ) {
				// A queued call on screen (#543): the board has moved on.
				current = showing.call;
				prior = showing.prior;
			}
			var rests = resting && !! current;
			var queued = ( data.waiting || {} ).total;
			// Outside the hours (#184) an empty queue reads "Service closed";
			// a board without `issuing` is open, as before.
			var closed = ! queued && false === data.issuing;
			fill( 'call', rests ? { resting: 1 } : Object.assign( callValues( current ), {
				queued: queued,
				// How many wait, in the form for one or for more (#1030).
				queued_one: 1 === queued ? 1 : 0,
				queued_many: queued > 1 ? queued : 0,
				// 1 or 0: `present()` counts false as a value.
				closed: closed ? 1 : 0,
				open: ! queued && ! closed ? 1 : 0,
				opens: closed ? data.opens || '' : '',
				// The panel's own texts when nobody waits (#560); empty keeps the template's.
				idle_title: ( data.config || {} ).idle_title || '',
				idle_text: ( data.config || {} ).idle_text || '',
			} ) );
			if ( regions.call ) {
				regions.call.el.classList.toggle( 'is-idle', ! current || rests );
				regions.call.el.classList.toggle( 'is-resting', rests );
				tint( regions.call.el, rests ? null : current );
			}
			var last = rests ? current : prior;
			fill( 'previous', Object.assign( callValues( last ), { last: rests ? 1 : 0 } ), !! last );
			rootEl.classList.toggle( 'is-resting', rests );
		}

		/**
		 * Light the call block for the highlight time, counted from now, or
		 * clear it when there is no call (#239). While the voice speaks the
		 * time does not run; it starts again when the voice ends.
		 *
		 * @param {?Object} current The call.
		 */
		function light( current ) {
			clear( 'rest' );
			var was = resting;
			resting = false;
			if ( current && ! speaking ) {
				timers.rest = win.setTimeout( function () {
					timers.rest = null;
					resting = true;
					drawCall();
					step();
				}, highlightFor( ( board && board.config ) || {} ) );
			}
			if ( was && regions.call ) {
				drawCall();
			}
		}

		/**
		 * The voice's state (#239): the highlight time waits while it
		 * speaks and counts again from its end.
		 *
		 * @param {boolean} value Whether the voice speaks.
		 */
		function setSpeaking( value ) {
			speaking = true === value;
			var shown = showing ? showing.call || null : board && board.current;
			if ( speaking ) {
				clear( 'rest' );
				clear( 'after' );
			} else {
				if ( shown && ! resting ) {
					light( shown );
				}
				if ( showing ) {
					settle();
				}
			}
		}

		/**
		 * The calls a board brings, oldest first (#543): its `calls`, or its
		 * call alone on a board from before them.
		 *
		 * @param {Object} data The board.
		 * @return {Array<Object>} The calls.
		 */
		function recentCalls( data ) {
			if ( Array.isArray( data.calls ) ) {
				return data.calls.filter( function ( call ) {
					return call && call.key;
				} );
			}
			return data.current ? [ data.current ] : [];
		}

		/**
		 * Queue the board's new calls and announce the first (#543). A call
		 * is new when its key (which a call again changes) was not on the
		 * last board; the first board after a load announces nothing, since
		 * its calls were announced before the reload.
		 *
		 * @param {Object} data   The board.
		 * @param {number} repeat How many more times the voice says each.
		 */
		function announce( data, repeat ) {
			var current = data.current || null;
			var key = current ? current.key : '';
			var changed = key !== lastKey;
			lastKey = key;
			var list = recentCalls( data );
			var keys = list.map( function ( call ) {
				return call.key;
			} );
			var wake = data.wake && data.wake.id ? data.wake : null;
			if ( null === seen ) {
				seen = keys;
				wakeSeen = wake ? String( wake.id ) : '';
				lastShown = current;
				// After a load the call shows for a highlight time too (#239).
				light( current );
				return;
			}
			var before = seen;
			seen = keys;
			var called = false;
			list.forEach( function ( call, index ) {
				if ( -1 === before.indexOf( call.key ) ) {
					called = true;
					// A call again of a ticket still waiting to be announced
					// is ignored: the panel announces it anyway (#543).
					if ( waits( call.key ) ) {
						return;
					}
					pending.push( {
						call: call,
						prior: index > 0 ? list[ index - 1 ] : lastShown || data.previous || null,
						repeat: Number( repeat ) || 0,
					} );
				}
			} );
			if ( called ) {
				// A call outranks an alert that has not finished (#546).
				pending = pending.filter( function ( entry ) {
					return ! entry.wake;
				} );
			}
			if ( wake && String( wake.id ) !== wakeSeen ) {
				wakeSeen = String( wake.id );
				if ( ! called ) {
					pending.push( { wake: { id: wakeSeen, text: String( wake.text || '' ) }, at: Date.now() } );
				}
			}
			if ( showing ) {
				if ( showing.wake && called ) {
					done();
				}
				return;
			}
			if ( ! advance() && changed ) {
				light( current );
			}
		}

		/**
		 * Whether a call of this key's ticket still waits in the queue. A
		 * key is the ticket's id, a dash and the time of its last call.
		 *
		 * @param {string} key The call's key.
		 * @return {boolean} Whether it waits.
		 */
		function waits( key ) {
			var ticket = String( key ).split( '-' )[ 0 ];
			return pending.some( function ( entry ) {
				return entry.call && String( entry.call.key ).split( '-' )[ 0 ] === ticket;
			} );
		}

		/**
		 * Show the next queued entry, leaving out an alert that is stale or
		 * meets an emergency, and keeping one back while a message shows.
		 *
		 * @return {boolean} Whether something is on screen now.
		 */
		function advance() {
			while ( pending.length ) {
				var entry = pending[ 0 ];
				if ( entry.wake ) {
					if ( Date.now() - entry.at > WAKE_STALE || rootEl.classList.contains( 'has-emergency' ) ) {
						pending.shift();
						continue;
					}
					if ( rootEl.classList.contains( 'has-message' ) ) {
						return false;
					}
				}
				show( pending.shift() );
				return true;
			}
			return false;
		}

		/**
		 * Put a call on screen, mark the panel `is-calling` for CALL_HOLD
		 * and hand the call to the voice.
		 *
		 * @param {Object} entry The queued call.
		 */
		function show( entry ) {
			showing = entry;
			if ( entry.wake ) {
				clear( 'rest' );
			} else {
				lastShown = entry.call;
				light( entry.call );
			}
			drawCall();
			// A call is never kept behind the loading screen (#307).
			leaveLoading();
			// A call that arrives while another holds restarts the return
			// bar: the class comes off, a reflow, and it goes back on.
			rootEl.classList.remove( 'is-calling' );
			rootEl.getBoundingClientRect();
			rootEl.classList.add( 'is-calling' );
			clear( 'hold' );
			shade();
			timers.hold = win.setTimeout( function () {
				timers.hold = null;
				rootEl.classList.remove( 'is-calling' );
				step();
				shade();
			}, CALL_HOLD );
			clear( 'after' );
			clear( 'cap' );
			timers.cap = win.setTimeout( done, SHOW_CAP );
			if ( entry.wake ) {
				doc.dispatchEvent( new win.CustomEvent( 'waitcast:wake', { detail: Object.assign( {}, entry.wake ) } ) );
			} else {
				doc.dispatchEvent( new win.CustomEvent( 'waitcast:call', { detail: Object.assign( {}, entry.call, { repeat: entry.repeat } ) } ) );
			}
			// The voice says at once whether it speaks; a panel with no
			// voice keeps the call AFTER_SOUND all the same.
			if ( ! speaking ) {
				settle();
			}
		}

		/**
		 * Count AFTER_SOUND from now, then let the next call in.
		 */
		function settle() {
			clear( 'after' );
			timers.after = win.setTimeout( done, AFTER_SOUND );
		}

		/**
		 * The call on screen has had its time: the next queued call takes its
		 * place, or the board is shown again.
		 */
		function done() {
			clear( 'after' );
			clear( 'cap' );
			var was = showing;
			showing = null;
			if ( advance() ) {
				return;
			}
			drawCall();
			if ( was && was.wake && board && board.current ) {
				light( board.current );
			}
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
			witness( 'message', current, shown );
			fill( 'message', shown ? { title: current.title, body: current.body } : {}, shown );
			var id = shown ? String( current.id ) : '';
			if ( id === messageId ) {
				return;
			}
			messageId = id;
			clear( 'message' );
			rootEl.classList.toggle( 'has-message', shown );
			shade();
			if ( shown ) {
				timers.message = win.setTimeout( function () {
					timers.message = null;
					message( null );
					// An alert kept back by the message goes now (#546).
					if ( ! showing ) {
						advance();
					}
				}, current.seconds * 1000 );
			}
			doc.dispatchEvent( new win.CustomEvent( 'waitcast:message', { detail: shown ? Object.assign( {}, current, { fresh: drawn } ) : null } ) );
		}

		/**
		 * Keep the time a message or a notice is on the screen (#649): each
		 * board that still carries it moves its last time, and the one that
		 * takes it off closes it.
		 *
		 * @param {string}  kind    `message` or `emergency`.
		 * @param {?Object} current The board's one, or null.
		 * @param {boolean} shown   Whether it is on the screen.
		 */
		function witness( kind, current, shown ) {
			if ( ! plays ) {
				return;
			}
			var before = noticed[ kind ];
			var id = shown ? String( current.id ) : '';
			if ( before && before.id !== id ) {
				plays.seen( kind, before.id, before.title );
			}
			noticed[ kind ] = shown ? { id: id, title: String( current.title || '' ) } : null;
			if ( shown ) {
				plays.seen( kind, id, noticed[ kind ].title );
			}
		}

		/**
		 * Say the diagnostic card the board carries (#292), when it changes:
		 * `panel-diagnostic.js` draws it, reading the panel's own figures
		 * through `read`.
		 *
		 * @param {?Object} current `{ id, seconds }`, or null.
		 */
		function diagnostic( current ) {
			var id = current && current.id ? String( current.id ) : '';
			if ( id === diagnosticId ) {
				return;
			}
			diagnosticId = id;
			doc.dispatchEvent( new win.CustomEvent( 'waitcast:diagnostic', { detail: id ? {
				id: id,
				seconds: Number( current.seconds ) || 0,
				location: board ? board.location : '',
				read: function () {
					return Object.assign( health(), { answered: lastAnswer } );
				},
			} : null } ) );
		}

		/**
		 * The last test call this panel played, kept so a reload within the
		 * command's life does not play it again (#321).
		 *
		 * @return {string} Its id, or ''.
		 */
		function storedSoundTest() {
			try {
				return String( win.localStorage.getItem( SOUND_TEST_KEY ) || '' );
			} catch ( error ) {
				return '';
			}
		}

		/**
		 * Say a test sent from the Sound card (#321), once per id: the voice
		 * plays the voice, the chime and the emergency tone, the content
		 * player its music.
		 *
		 * @param {?Object} current `{ id, what, chime, content }`, or null.
		 */
		function soundTest( current ) {
			var id = current && current.id ? String( current.id ) : '';
			if ( ! id || id === soundTestId ) {
				return;
			}
			soundTestId = id;
			try {
				win.localStorage.setItem( SOUND_TEST_KEY, id );
			} catch ( error ) {
				// Without storage a reload may play it once more; harmless.
			}
			doc.dispatchEvent( new win.CustomEvent( 'waitcast:sound-test', { detail: {
				id: id,
				what: String( current.what || '' ),
				chime: Number( current.chime ) || 0,
				content: Number( current.content ) || 0,
			} } ) );
		}

		/**
		 * Show the board's emergency notice, or take it off. The element
		 * lives outside the layout, so a redraw never touches it.
		 *
		 * @param {?Object} current `{ id, title, body, seconds }`, or null.
		 */
		function emergency( current ) {
			var shown = !! ( current && current.id && current.seconds > 0 );
			witness( 'emergency', current, shown );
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
			shade();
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
			// Where the location stands, for the items' play rules (#189); a
			// sync group's members read their group's, so they decide alike (#651). Said
			// before the stage, so the content player's first pick on a new
			// stage already knows a closed, dark location (#313).
			doc.dispatchEvent( new win.CustomEvent( 'waitcast:status', { detail: data.sync ? { phase: data.sync.phase, waiting: Number( data.sync.waiting ) || 0, dark: !! data.sync.dark } : data.phase ? { phase: data.phase, waiting: Number( ( data.waiting || {} ).total ) || 0, dark: false !== options.dark_closed } : null } ) );
			stage( options );
			fill( 'content', { location: data.location } );
			drawCall();
			weather( data.weather || null, false !== options.weather );
			fillNext( data );
			message( data.message || null );
			emergency( data.emergency || null );
			diagnostic( data.diagnostic || null );
			soundTest( data.sound_test || null );
			// The site's volumes (#1015), so a change in the Sound card
			// reaches the players on this board, not on the next load.
			doc.dispatchEvent( new win.CustomEvent( 'waitcast:volumes', { detail: data.volumes || null } ) );
			// Today's figures, which a figures item draws (#186).
			doc.dispatchEvent( new win.CustomEvent( 'waitcast:figures', { detail: data.figures || null } ) );
			announce( data, options.repeat );
			drawn = true;
			shade();
		}

		function offline( shown ) {
			toggle( 'offline', shown );
			if ( rootEl.classList.contains( 'is-offline' ) !== shown ) {
				// The voice stops while the site does not answer (#30).
				doc.dispatchEvent( new win.CustomEvent( 'waitcast:offline', { detail: shown } ) );
			}
			rootEl.classList.toggle( 'is-offline', shown );
		}

		/**
		 * Count a failed poll.
		 *
		 * @param {boolean} answered True when the site answered with an error,
		 *                           false (or an Error) when no answer came.
		 */
		function failed( answered ) {
			if ( true !== answered && loading && ! lastAnswer ) {
				// No network at the first ask (#307): what is stored, at once.
				bootOffline();
			}
			failures++;
			if ( true === answered ) {
				refused.add();
			} else {
				dropped++;
				lost.add();
			}
			if ( failures >= OFFLINE_AFTER ) {
				offline( true );
			}
			glyphs();
		}

		function answered() {
			backoff = null;
			lastAnswer = Date.now();
			failures = 0;
			dropped = 0;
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
			signal.polled();
			return env.device.request( 'panel', { headers: headers } ).then( function ( answer ) {
				if ( 401 === answer.status || 403 === answer.status ) {
					// No longer a panel: the device page shows the pairing.
					stop();
					return;
				}
				if ( answer.ok || 304 === answer.status ) {
					signal.fromHeaders( answer.headers );
				}
				if ( 304 === answer.status ) {
					answered();
					leaveLoading();
					renew( false );
					return;
				}
				if ( ! answer.ok || ! answer.data ) {
					// The site answered: an error of the site, not the connection.
					failed( true );
					return;
				}
				answered();
				etag = ( answer.headers && answer.headers.get( 'ETag' ) ) || '';
				draw( answer.data );
				store( answer.data );
				loaded( answer.data );
				renew( false );
			}, failed );
		}

		/**
		 * Reload into a newer device page, at a moment nobody would notice
		 * (#278): no message and no emergency notice, nobody waiting, no
		 * call lit, and either another item has just reached the stage or
		 * the location is closed. The device controller adds its own
		 * guards (once per revision in four hours, and only where the last
		 * load played sound without a tap). What the panel waits for is
		 * passed as `waiting`, so the health report says why (#416).
		 *
		 * @param {boolean} change Called for a new item on the stage.
		 * @return {boolean} Whether the page reloads.
		 */
		function renew( change ) {
			var device = env.device;
			if ( ! device || 'function' !== typeof device.outdated || ! device.outdated() || ! board ) {
				return false;
			}
			var waiting = [];
			if ( rootEl.classList.contains( 'has-message' ) || rootEl.classList.contains( 'has-emergency' ) ) {
				waiting.push( 'alert' );
			}
			if ( rootEl.classList.contains( 'is-calling' ) || ( board.current && ! resting ) ) {
				waiting.push( 'calling' );
			}
			if ( ( Number( ( board.waiting || {} ).total ) || 0 ) > 0 ) {
				waiting.push( 'waiting' );
			}
			if ( ! waiting.length && true !== change && 'closed' !== board.phase ) {
				waiting.push( 'stage' );
			}
			return device.update( { sound: true, waiting: waiting } );
		}

		/**
		 * One step of the loop: the route itself while the signal is off,
		 * failing or due its heartbeat; otherwise the signal, and the route
		 * only when it moved (#450). A signal that cannot be read falls back
		 * to the route, so the loop is never worse than polling it.
		 *
		 * @return {Promise<void>} Settles when the step is done.
		 */
		function beat() {
			if ( failures > 0 || null !== backoff || signal.due() ) {
				return poll();
			}
			return signal.check().then( function ( moved ) {
				return moved ? poll() : undefined;
			} );
		}

		function schedule() {
			if ( ! running ) {
				return;
			}
			var wait = failures >= OFFLINE_AFTER ? POLL_OFFLINE : POLL_EVERY;
			if ( null !== backoff ) {
				wait = BOOT_RETRY[ Math.min( backoff, BOOT_RETRY.length - 1 ) ];
				backoff++;
			}
			timers.poll = win.setTimeout( function () {
				timers.poll = null;
				beat().then( schedule );
			}, wait );
		}

		function loadingEl() {
			return doc.querySelector( '[data-wc-panel="loading"]' );
		}

		function loadingText( which ) {
			var el = loadingEl();
			var text = el && el.querySelector( '[data-wc-loading="text"]' );
			if ( text ) {
				text.textContent = el.getAttribute( 'data-wc-' + which + '-text' ) || '';
			}
		}

		/**
		 * Cover the layout until the first board is drawn (#307), with the
		 * logo where the settings ask for it and WaitCast's mark otherwise.
		 */
		function showLoading() {
			var el = loadingEl();
			loading = true;
			loadingAt = Date.now();
			rootEl.classList.add( 'is-loading' );
			if ( ! el ) {
				return;
			}
			var logo = el.querySelector( '[data-wc-loading="logo"]' );
			var mark = el.querySelector( '[data-wc-loading="mark"]' );
			var useLogo = !! ( config.loading && config.logo && logo );
			if ( useLogo ) {
				logo.src = config.logo;
			}
			if ( logo ) {
				logo.hidden = ! useLogo;
			}
			if ( mark ) {
				mark.hidden = useLogo;
			}
			loadingText( 'loading' );
			el.hidden = false;
			timers.connecting = win.setTimeout( function () {
				timers.connecting = null;
				loadingText( 'connecting' );
			}, CONNECTING_AT );
			timers.giveUp = win.setTimeout( function () {
				timers.giveUp = null;
				// No board in time: what is stored, and the normal logic.
				leaveLoading();
				restore();
				offline( true );
			}, LOADING_GIVE_UP );
		}

		function leaveLoading() {
			[ 'connecting', 'giveUp', 'loaded' ].forEach( clear );
			if ( ! loading ) {
				return;
			}
			loading = false;
			rootEl.classList.remove( 'is-loading' );
			var el = loadingEl();
			if ( el ) {
				el.hidden = true;
			}
		}

		/**
		 * The first board is in: leave the loading screen, after LOADING_MIN
		 * so it never flashes, or at once when the board carries a message
		 * or an emergency.
		 *
		 * @param {Object} data The board.
		 */
		function loaded( data ) {
			if ( ! loading ) {
				return;
			}
			var left = LOADING_MIN - ( Date.now() - loadingAt );
			if ( left <= 0 || data.message || data.emergency ) {
				leaveLoading();
				return;
			}
			clear( 'connecting' );
			clear( 'giveUp' );
			if ( ! timers.loaded ) {
				timers.loaded = win.setTimeout( leaveLoading, left );
			}
		}

		/**
		 * Started without a network: the stored board at once, and the
		 * slower asks of BOOT_RETRY until the site answers.
		 */
		function bootOffline() {
			leaveLoading();
			restore();
			offline( true );
			backoff = 0;
		}

		/**
		 * Today on the site's clock, as the board's `day`.
		 *
		 * @return {string} The day, `Y-m-d`.
		 */
		function today() {
			try {
				return new Intl.DateTimeFormat( 'en-CA', { timeZone: config.timezone || undefined, year: 'numeric', month: '2-digit', day: '2-digit' } ).format( new Date( siteNow() ) );
			} catch {
				return new Intl.DateTimeFormat( 'en-CA', { year: 'numeric', month: '2-digit', day: '2-digit' } ).format( new Date( siteNow() ) );
			}
		}

		function store( data ) {
			try {
				win.localStorage.setItem( BOARD_KEY, JSON.stringify( keepable( data ) ) );
			} catch {
				// Without storage, a restart offline shows the layout alone.
			}
		}

		/**
		 * Draw the board kept from the last answer, when it is today's and
		 * no board was drawn since the load.
		 *
		 * @return {boolean} Whether one was drawn.
		 */
		function restore() {
			if ( board ) {
				return false;
			}
			var kept = null;
			try {
				kept = JSON.parse( win.localStorage.getItem( BOARD_KEY ) || 'null' );
			} catch {
				kept = null;
			}
			if ( ! kept || 'object' !== typeof kept || kept.day !== today() ) {
				return false;
			}
			draw( kept );
			return true;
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
			showLoading();
			if ( false === ( win.navigator || {} ).onLine ) {
				bootOffline();
				schedule();
				return Promise.resolve();
			}
			return poll().then( schedule );
		}

		/**
		 * Stop every timer.
		 */
		function stop() {
			running = false;
			leaveLoading();
			Object.keys( timers ).forEach( clear );
			showing = null;
			pending = [];
			shade();
		}

		return {
			start: start,
			stop: stop,
			poll: poll,
			draw: draw,
			media: setMedia,
			playing: setPlaying,
			speaking: setSpeaking,
			changed: function () {
				step( true );
				renew( true );
			},
			health: health,
			state: function () {
				return { queued: pending.length, showing: showing ? ( showing.wake ? 'wake:' + showing.wake.id : showing.call.key ) : null, loading: loading, backoff: backoff, layout: layout, etag: etag, failures: failures, dropped: dropped, lost: lost.size(), refused: refused.size(), media: media, board: board, running: running, message: messageId, emergency: emergencyId, diagnostic: diagnosticId, answered: lastAnswer, playing: playing, dark: dark, resting: resting, orbit: orbitCount, signal: signal.url(), heartbeat: signal.heartbeat() };
			},
		};
	}

	var api = {
		createPanel: createPanel,
		fillText: fillText,
		fillRegion: fillRegion,
		trimList: trimList,
		present: present,
		POLL_EVERY: POLL_EVERY,
		POLL_OFFLINE: POLL_OFFLINE,
		OFFLINE_AFTER: OFFLINE_AFTER,
		CALL_HOLD: CALL_HOLD,
		AFTER_SOUND: AFTER_SOUND,
		SHOW_CAP: SHOW_CAP,
		WAKE_STALE: WAKE_STALE,
		ORBIT_EVERY: ORBIT_EVERY,
		ORBIT_MIN: ORBIT_MIN,
		ORBIT_KEY: ORBIT_KEY,
		SOUND_TEST_KEY: SOUND_TEST_KEY,
		ORBIT_REACH: ORBIT_REACH,
		DARK_MOVE: DARK_MOVE,
		orbit: orbit,
		orbitPixels: orbitPixels,
		darkSpot: darkSpot,
		HIGHLIGHT_MIN: HIGHLIGHT_MIN,
		HIGHLIGHT_MAX: HIGHLIGHT_MAX,
		HIGHLIGHT_DEFAULT: HIGHLIGHT_DEFAULT,
		highlightFor: highlightFor,
		LOADING_MIN: LOADING_MIN,
		CONNECTING_AT: CONNECTING_AT,
		LOADING_GIVE_UP: LOADING_GIVE_UP,
		BOOT_RETRY: BOOT_RETRY,
		BOARD_KEY: BOARD_KEY,
		keepable: keepable,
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
			// The counter the content player shares (#649).
			plays: waitcast.plays ? waitcast.plays.panel( waitcast.device, root.waitcastPanel || {}, root ) : null,
		} );
		panel.media( mediaState );
		panel.playing( playingState );
		panel.speaking( speakingState );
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
	// A new item on the stage is when the orbit steps (#276).
	root.document.addEventListener( 'waitcast:shown', function () {
		if ( panel ) {
			panel.changed();
		}
	} );
	// Kept for the same reason (#239).
	var playingState = false;
	root.document.addEventListener( 'waitcast:playing', function ( event ) {
		playingState = true === event.detail;
		if ( panel ) {
			panel.playing( playingState );
		}
	} );
	// The voice's state, for the highlight time (#239).
	var speakingState = false;
	root.document.addEventListener( 'waitcast:speaking', function ( event ) {
		speakingState = true === event.detail;
		if ( panel ) {
			panel.speaking( speakingState );
		}
	} );
	root.document.addEventListener( 'waitcast:device', function ( event ) {
		begin( event.detail );
	} );
	begin( waitcast.device ? waitcast.device.device() : null );
}( typeof window !== 'undefined' ? window : this ) );
