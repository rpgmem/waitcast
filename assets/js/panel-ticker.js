/**
 * The headlines ticker of a panel (#476): the strip under the stage that
 * scrolls the headlines of the tickers the manifest lists, whatever the
 * stage shows (#730).
 *
 * Which ticker runs changes only at the end of a pass (#675), so a scroll
 * is never cut: one that alternates keeps the strip for its passes visible,
 * then waits its passes out. Each headline says how long ago it was
 * published (#648), in the panel's language, from the browser's formatter.
 *
 * The content player owns the stage, the manifest and the clock, and hands
 * them over in `create()`; this module only builds and paces the strip.
 */
( function ( root ) {
	'use strict';

	/**
	 * How fast the strip scrolls (#476): seconds per character of one pass,
	 * never under the floor, so a short list does not race.
	 */
	var PER_CHAR = 0.22;
	var MIN_SECONDS = 20;

	/**
	 * A headline of the manifest (#648): an object with its source and
	 * when it was published, or a plain title from a manifest before it.
	 *
	 * @param {*} entry The manifest's headline.
	 * @return {{text: string, source: string, at: ?number}} The headline.
	 */
	function headline( entry ) {
		if ( entry && 'object' === typeof entry ) {
			var at = Number( entry.at );
			return {
				text: String( entry.text || '' ),
				source: String( entry.source || '' ),
				at: null !== entry.at && undefined !== entry.at && isFinite( at ) && at > 0 ? at : null,
			};
		}
		return { text: String( entry ), source: '', at: null };
	}

	/**
	 * A panel's ticker.
	 *
	 * @param {Object}   env           What the content player hands over.
	 * @param {Document} env.doc       The panel's document.
	 * @param {Window}   env.win       Its window.
	 * @param {Function} env.media     The stage's media layer, or null.
	 * @param {Function} env.running   Whether the player runs.
	 * @param {Function} env.manifest  The manifest, or null.
	 * @param {Function} env.shown     The entry on the stage, or null.
	 * @param {Function} env.time      The site's `HH:MM`.
	 * @param {Function} env.siteNow   The site's clock, in milliseconds.
	 * @param {Function} env.inWindow  Whether an entry is in its time window.
	 * @param {Function} env.allowed   The entries the play rule lets run now.
	 * @param {Function} env.counted   Count an entry that reached a channel (#649).
	 * @param {?Object}  env.plays     The play counter, or null.
	 * @return {{headlines: Function}} The ticker.
	 */
	function create( env ) {
		var doc = env.doc;
		var win = env.win;
		// The ticker on screen, by id and version, the entry it was built
		// from and the passes it has run since (#675).
		var tickerKey = '';
		var tickerOn = null;
		var tickerPasses = 0;
		// Tickers out of the strip (#675): id => passes still to wait.
		var tickerRest = {};
		// A pass's end where the track does not scroll (reduced motion).
		var tickerClock = null;
		// The browser's relative time formatter, made on first use (#648).
		var relativeFormat;

		/**
		 * The headlines ticker under the stage (#476), whatever is on the
		 * stage, a post's card too (#730); layout C lifts it above its
		 * band. Which ticker runs changes only at the end of a pass (#675),
		 * whatever the stage does meanwhile, so a scroll is never cut: this
		 * builds the strip when it is empty and hides it at once when the
		 * stage has no room, and `passed()` does the rest. Between passes
		 * only how long ago each headline was published moves on.
		 */
		function headlines() {
			var media = env.media();
			var stage = media ? media.parentNode : null;
			var bar = stage && stage.querySelector ? stage.querySelector( '[data-waitcast-ticker]' ) : null;
			if ( ! bar ) {
				return;
			}
			if ( ! env.running() || ! env.manifest() || media.hidden || ! env.shown() ) {
				strip( bar, null );
				return;
			}
			if ( tickerKey ) {
				ages( bar.querySelector( '[data-waitcast-ticker-track]' ) );
				return;
			}
			strip( bar, nextTicker() );
		}

		/**
		 * The tickers that may run under what the stage shows now (#675), in
		 * the manifest's order: in their time window and play rule, with
		 * headlines, and kept to nothing or to the shown item's kind or id.
		 *
		 * @return {Array<Object>} The tickers.
		 */
		function tickersHere() {
			var manifest = env.manifest();
			var shown = env.shown();
			if ( ! manifest || ! Array.isArray( manifest.tickers ) || ! shown ) {
				return [];
			}
			var time = env.time();
			return env.allowed( manifest.tickers.filter( function ( entry ) {
				if ( ! env.inWindow( entry, time ) || ! Array.isArray( entry.headlines ) || 0 === entry.headlines.length ) {
					return false;
				}
				var under = entry.under;
				if ( ! under ) {
					return true;
				}
				var kinds = Array.isArray( under.kinds ) ? under.kinds : [];
				var items = Array.isArray( under.items ) ? under.items : [];
				// A link card, or a page shown as a card, plays as a post's
				// and is listed as its own kind (#730).
				return -1 !== kinds.indexOf( shown.listed || shown.kind ) || -1 !== items.indexOf( shown.id );
			} ) );
		}

		/**
		 * The ticker the strip should run next (#675). One that alternates
		 * keeps the strip for its passes visible, then waits its passes out
		 * and hands the strip to the next one after it; one that does not
		 * keeps it while it is the first that may run, as before. A ticker
		 * waiting out is passed over, unless it is the only one.
		 *
		 * @return {?Object} The ticker, or null for none.
		 */
		function nextTicker() {
			var here = tickersHere();
			var ready = here.filter( function ( entry ) {
				return ! tickerRest[ entry.id ];
			} );
			if ( tickerOn && tickerOn.cycle && ! tickerRest[ tickerOn.id ] ) {
				for ( var i = 0; i < ready.length; i++ ) {
					if ( ready[ i ].id === tickerOn.id ) {
						return ready[ i ];
					}
				}
			}
			if ( 0 === ready.length ) {
				return here[ 0 ] || null;
			}
			if ( tickerOn && tickerOn.cycle ) {
				var order = env.manifest().tickers.map( function ( entry ) {
					return entry.id;
				} );
				var after = order.indexOf( tickerOn.id );
				for ( var j = 0; j < ready.length; j++ ) {
					if ( order.indexOf( ready[ j ].id ) > after ) {
						return ready[ j ];
					}
				}
			}
			return ready[ 0 ];
		}

		/**
		 * The end of one pass of the strip (#675): a full scroll of its
		 * headlines. It counts toward the ticker's passes visible and every
		 * other ticker's passes out, sends one that has run its passes out,
		 * and only then lets another ticker, or new headlines, take the strip.
		 */
		function passed() {
			if ( ! tickerKey || ! tickerOn ) {
				return;
			}
			tickerPasses++;
			Object.keys( tickerRest ).forEach( function ( id ) {
				tickerRest[ id ]--;
				if ( tickerRest[ id ] <= 0 ) {
					delete tickerRest[ id ];
				}
			} );
			var cycle = tickerOn.cycle;
			if ( cycle && tickerPasses >= cycle.on ) {
				tickerRest[ tickerOn.id ] = cycle.off;
			}
			var media = env.media();
			var stage = media ? media.parentNode : null;
			var bar = stage && stage.querySelector ? stage.querySelector( '[data-waitcast-ticker]' ) : null;
			if ( bar ) {
				strip( bar, nextTicker() );
			}
		}

		/**
		 * Put a ticker on the strip, or take the strip away (#675). The same
		 * ticker at the same version leaves the scroll alone; another one,
		 * or new headlines, rebuild it from the start.
		 *
		 * @param {Element} bar    The ticker's bar.
		 * @param {?Object} chosen The ticker, or null.
		 */
		function strip( bar, chosen ) {
			var stage = bar.parentNode;
			stage.classList.toggle( 'has-ticker', !! chosen );
			bar.hidden = ! chosen;
			var track = bar.querySelector( '[data-waitcast-ticker-track]' );
			if ( ! chosen ) {
				if ( tickerKey && env.plays ) {
					env.plays.stop( 'ticker' );
				}
				tickerKey = '';
				tickerOn = null;
				tickerPasses = 0;
				pace( track, 0 );
				return;
			}
			var layout = stage.closest ? stage.closest( '.wc-panel-c' ) : null;
			var band = layout ? layout.querySelector( '.wc-panel-band' ) : null;
			stage.style.setProperty( '--wc-ticker-bottom', ( band ? band.offsetHeight : 0 ) + 'px' );
			var key = chosen.id + '|' + chosen.version;
			if ( key === tickerKey ) {
				tickerOn = chosen;
				ages( track );
				return;
			}
			if ( ! tickerOn || tickerOn.id !== chosen.id || tickerRest[ chosen.id ] ) {
				// A ticker counts its passes from its own start; one back
				// as the only choice starts over (#675).
				tickerPasses = 0;
				delete tickerRest[ chosen.id ];
			}
			tickerKey = key;
			tickerOn = chosen;
			// A ticker counts its time only, so new headlines of the same one
			// just go on counting (#649).
			env.counted( chosen, 'ticker' );
			var lines = chosen.headlines.map( function ( entry ) {
				return headline( entry );
			} );
			var pass = function () {
				var part = doc.createElement( 'span' );
				part.className = 'wc-panel-ticker-pass';
				lines.forEach( function ( line ) {
					var item = doc.createElement( 'span' );
					item.className = 'wc-panel-ticker-item';
					if ( line.source ) {
						var from = doc.createElement( 'span' );
						from.className = 'wc-panel-ticker-source';
						from.textContent = line.source;
						item.appendChild( from );
					}
					item.appendChild( doc.createTextNode( line.text ) );
					if ( null !== line.at ) {
						var when = doc.createElement( 'span' );
						when.className = 'wc-panel-ticker-age';
						when.setAttribute( 'data-at', String( line.at ) );
						item.appendChild( when );
					}
					part.appendChild( item );
				} );
				return part;
			};
			// Two passes side by side, so the loop joins without a gap.
			var second = pass();
			second.setAttribute( 'aria-hidden', 'true' );
			track.replaceChildren( pass(), second );
			ages( track );
			var chars = lines.reduce( function ( sum, line ) {
				return sum + line.text.length + line.source.length;
			}, 0 );
			var seconds = Math.max( MIN_SECONDS, Math.round( chars * PER_CHAR ) );
			track.style.setProperty( '--wc-ticker-seconds', seconds + 's' );
			pace( track, seconds );
		}

		/**
		 * How the strip learns a pass has ended (#675): from the scroll's
		 * own loop, so a change lands where the loop joins; where the track
		 * does not scroll (reduced motion), from a clock of the same length.
		 *
		 * @param {Element} track   The ticker's track.
		 * @param {number}  seconds A pass's length, 0 to stop the clock.
		 */
		function pace( track, seconds ) {
			if ( tickerClock ) {
				clearInterval( tickerClock );
				tickerClock = null;
			}
			if ( ! track ) {
				return;
			}
			if ( ! track.hasAttribute( 'data-wc-paced' ) ) {
				track.setAttribute( 'data-wc-paced', '' );
				track.addEventListener( 'animationiteration', passed );
			}
			var view = doc.defaultView;
			if ( seconds > 0 && view && view.getComputedStyle && 'none' === view.getComputedStyle( track ).animationName ) {
				tickerClock = setInterval( passed, seconds * 1000 );
			}
		}

		/**
		 * Write how long ago each headline was published (#648), counted on
		 * the site's clock and said in the panel's language by the browser,
		 * so no string travels for it; a browser without the formatter, or a
		 * date ahead of the clock, shows none.
		 *
		 * @param {Element} track The ticker's track.
		 */
		function ages( track ) {
			var spans = track.querySelectorAll( '[data-at]' );
			if ( 0 === spans.length ) {
				return;
			}
			var format = relative();
			var seconds = Math.floor( env.siteNow() / 1000 );
			spans.forEach( function ( span ) {
				var gone = seconds - Number( span.getAttribute( 'data-at' ) );
				var said = '';
				if ( format && gone >= 0 ) {
					var minutes = Math.max( 1, Math.floor( gone / 60 ) );
					if ( minutes < 60 ) {
						said = format.format( -minutes, 'minute' );
					} else if ( minutes < 1440 ) {
						said = format.format( -Math.floor( minutes / 60 ), 'hour' );
					} else {
						said = format.format( -Math.floor( minutes / 1440 ), 'day' );
					}
				}
				span.textContent = said;
				span.hidden = '' === said;
			} );
		}

		/**
		 * The browser's relative time formatter in the panel's language, made
		 * once (#648), or null where the browser has none.
		 *
		 * @return {?Object} The formatter.
		 */
		function relative() {
			if ( undefined === relativeFormat ) {
				relativeFormat = null;
				var Format = win.Intl && win.Intl.RelativeTimeFormat;
				if ( Format ) {
					try {
						relativeFormat = new Format( doc.documentElement.lang || undefined, { numeric: 'always', style: 'short' } );
					} catch {
						relativeFormat = null;
					}
				}
			}
			return relativeFormat;
		}

		return {
			headlines: headlines,
		};
	}

	var api = {
		PER_CHAR: PER_CHAR,
		MIN_SECONDS: MIN_SECONDS,
		create: create,
		headline: headline,
	};

	if ( typeof module === 'object' && module.exports ) {
		module.exports = api;
		return;
	}

	root.WaitCast = root.WaitCast || {};
	root.WaitCast.ticker = api;
}( typeof window !== 'undefined' ? window : this ) );
