/**
 * What a panel showed (#649): the day's running totals per thing shown,
 * kept in the browser so a lost connection loses nothing, and sent with
 * the health report until the site took them.
 *
 * A row is one day and one thing: a content item (`ref` its id), a post
 * of a posts item (`item:post`), a panel message or an emergency notice
 * (their ids). It counts the plays, the time on the screen and the first
 * and last time it was shown. How a kind counts is the site's (`counts`
 * in the manifest, from `Content\Kinds`): `plays` adds a play each time it
 * reaches the screen, `post` the same per post, `time` only its time,
 * because it stays on the screen rather than coming and going.
 *
 * The totals only grow and the site keeps the greater value, so a report
 * sent twice never counts twice. A row is sent again only when it changed
 * since the site last took it; a day's rows are dropped once the site has
 * them all and the day is over, or after LATE_DAYS whatever happened,
 * because the site no longer takes that day.
 *
 * Times are the site's ({@link env.now}, `WaitCast.device.now()`), the day
 * is the site's calendar ({@link env.day}), and what is sent is the
 * seconds since, never an instant of the panel's clock.
 */
( function ( root ) {
	'use strict';

	/**
	 * Where the totals are kept.
	 */
	var KEY = 'waitcast-plays';

	/**
	 * The days back a report may still change, as the site takes them
	 * (`Reports\Plays::LATE_DAYS`).
	 */
	var LATE_DAYS = 7;

	/**
	 * The most rows one report carries (`Reports\Plays::MAX_ROWS`); the
	 * rest goes with the next one.
	 */
	var MAX_ROWS = 300;

	/**
	 * The longest title kept, as the site keeps it.
	 */
	var TITLE_MAX = 120;

	var DAY_MS = 86400000;

	/**
	 * A counter.
	 *
	 * @param {Object}   env         What it runs against.
	 * @param {Storage}  env.storage Where the totals live; may be missing or throw.
	 * @param {Function} env.now     The site's time, in milliseconds.
	 * @param {Function} env.day     The site's calendar day, `Y-m-d`, of a time in milliseconds.
	 * @return {Object} The counter.
	 */
	function create( env ) {
		var rows = load();
		// What is on the screen now, by channel: the screen list, the music
		// and the ticker run side by side, each with one thing at a time.
		var open = {};
		// What each report carried, by its list, so the site's answer to one
		// report never marks what a later one read (the diagnostic card
		// reads a report without sending it).
		var pending = 'function' === typeof WeakMap ? new WeakMap() : null;

		function load() {
			try {
				var kept = JSON.parse( env.storage.getItem( KEY ) || 'null' );
				return kept && 'object' === typeof kept.rows && null !== kept.rows ? kept.rows : {};
			} catch {
				return {};
			}
		}

		function save() {
			try {
				env.storage.setItem( KEY, JSON.stringify( { rows: rows } ) );
			} catch {
				// Without storage the totals live as long as the page.
			}
		}

		/**
		 * The row of a thing on a day, made when there is none.
		 *
		 * @param {string} day   The day.
		 * @param {string} kind  Its kind.
		 * @param {string} ref   Its reference.
		 * @param {string} title Its title.
		 * @param {number} at    When it was shown.
		 * @return {Object} The row.
		 */
		function row( day, kind, ref, title, at ) {
			var key = day + '|' + kind + '|' + ref;
			if ( ! rows[ key ] ) {
				rows[ key ] = { day: day, kind: kind, ref: ref, title: '', plays: 0, ms: 0, first: at, last: at, sent: '' };
			}
			var found = rows[ key ];
			found.title = String( title || '' ).replace( /\s+/g, ' ' ).trim().slice( 0, TITLE_MAX );
			found.last = Math.max( found.last, at );
			found.first = Math.min( found.first, at );
			return found;
		}

		/**
		 * Add the time each open thing has been on the screen so far.
		 *
		 * @param {number} now The site's time.
		 */
		function tick( now ) {
			Object.keys( open ).forEach( function ( channel ) {
				var found = rows[ open[ channel ].key ];
				if ( found ) {
					found.ms += Math.max( 0, now - open[ channel ].since );
					found.last = Math.max( found.last, now );
				}
				open[ channel ].since = now;
			} );
		}

		/**
		 * Whether a row is on the screen now, on any channel.
		 *
		 * @param {string} key The row's key.
		 * @return {boolean} Whether it is.
		 */
		function isOpen( key ) {
			return Object.keys( open ).some( function ( channel ) {
				return open[ channel ].key === key;
			} );
		}

		/**
		 * Something reached the screen; it counts until the next one on its
		 * channel, or until {@link stop}.
		 *
		 * @param {Object} thing        What was shown.
		 * @param {string} thing.kind   Its kind.
		 * @param {string} thing.ref    Its reference.
		 * @param {string} thing.title  Its title.
		 * @param {string} thing.counts How its kind counts: `plays`, `post` or `time`.
		 * @param {string} [channel]    Where it plays: `screen` (the default), `music` or `ticker`.
		 * @param {boolean} [resumed]   It goes on after a pause: its time counts, no new play.
		 */
		function start( thing, channel, resumed ) {
			var on = channel || 'screen';
			var now = env.now();
			stop( on );
			if ( ! thing || ! thing.kind || ! thing.ref ) {
				return;
			}
			var found = row( env.day( now ), String( thing.kind ), String( thing.ref ), thing.title, now );
			if ( 'time' !== thing.counts && ! resumed ) {
				found.plays++;
			}
			open[ on ] = { key: found.day + '|' + found.kind + '|' + found.ref, since: now };
			save();
		}

		/**
		 * What was on a channel left the screen; every channel without one.
		 *
		 * @param {string} [channel] The channel.
		 */
		function stop( channel ) {
			var closing = channel ? [ channel ] : Object.keys( open );
			var any = false;
			tick( env.now() );
			closing.forEach( function ( on ) {
				if ( open[ on ] ) {
					delete open[ on ];
					any = true;
				}
			} );
			if ( any ) {
				save();
			}
		}

		/**
		 * A message or a notice is on the screen now: its first and last
		 * time are kept, and nothing else.
		 *
		 * @param {string} kind  `message` or `emergency`.
		 * @param {string} ref   Its id.
		 * @param {string} title Its title.
		 */
		function seen( kind, ref, title ) {
			if ( ! kind || ! ref ) {
				return;
			}
			var now = env.now();
			row( env.day( now ), String( kind ), String( ref ), title, now );
			save();
		}

		function signature( found ) {
			return [ found.plays, Math.floor( found.ms / 1000 ), found.first, found.last, found.title ].join( '|' );
		}

		/**
		 * Drop what the site no longer takes, and the days it has whole.
		 *
		 * @param {number} now The site's time.
		 */
		function prune( now ) {
			var today = env.day( now );
			var oldest = env.day( now - LATE_DAYS * DAY_MS );
			Object.keys( rows ).forEach( function ( key ) {
				var found = rows[ key ];
				if ( found.day < oldest || ( found.day < today && ! isOpen( key ) && found.sent === signature( found ) ) ) {
					delete rows[ key ];
				}
			} );
		}

		/**
		 * The fields the health report carries: the rows that changed since
		 * the site last took them, oldest day first.
		 *
		 * @return {Object} `{plays: [...]}`, or nothing when nothing changed.
		 */
		function report() {
			var now = env.now();
			tick( now );
			prune( now );
			save();
			var changed = Object.keys( rows ).filter( function ( key ) {
				return rows[ key ].sent !== signature( rows[ key ] );
			} ).sort( function ( a, b ) {
				return rows[ a ].day < rows[ b ].day ? -1 : ( rows[ a ].day > rows[ b ].day ? 1 : 0 );
			} ).slice( 0, MAX_ROWS );
			if ( ! changed.length ) {
				return {};
			}
			var list = changed.map( function ( key ) {
				var found = rows[ key ];
				return {
					day: found.day,
					kind: found.kind,
					ref: found.ref,
					title: found.title,
					plays: found.plays,
					seconds: Math.floor( found.ms / 1000 ),
					first_ago: Math.max( 0, Math.round( ( now - found.first ) / 1000 ) ),
					last_ago: Math.max( 0, Math.round( ( now - found.last ) / 1000 ) ),
				};
			} );
			if ( pending ) {
				pending.set( list, changed.map( function ( key ) {
					return { key: key, sig: signature( rows[ key ] ) };
				} ) );
			}
			return { plays: list };
		}

		/**
		 * The site took a report: its rows are sent as they were then, so a
		 * row that changed since goes again.
		 *
		 * @param {Object} body The report's body, as {@link report} filled it.
		 */
		function sent( body ) {
			var items = pending && body && body.plays ? pending.get( body.plays ) : null;
			if ( ! items ) {
				return;
			}
			pending.delete( body.plays );
			items.forEach( function ( item ) {
				if ( rows[ item.key ] ) {
					rows[ item.key ].sent = item.sig;
				}
			} );
			prune( env.now() );
			save();
		}

		return {
			start: start,
			stop: stop,
			seen: seen,
			report: report,
			sent: sent,
			rows: function () {
				return rows;
			},
		};
	}

	/**
	 * The site's calendar day of a time, in the panel's timezone setting;
	 * the device's own where the browser does not know it.
	 *
	 * @param {string} timezone The site's timezone.
	 * @return {Function} The day of a time in milliseconds, `Y-m-d`.
	 */
	function dayIn( timezone ) {
		var format;
		try {
			format = new Intl.DateTimeFormat( 'en-CA', { timeZone: timezone || undefined, year: 'numeric', month: '2-digit', day: '2-digit' } );
		} catch {
			format = new Intl.DateTimeFormat( 'en-CA', { year: 'numeric', month: '2-digit', day: '2-digit' } );
		}
		return function ( ms ) {
			return format.format( new Date( ms ) );
		};
	}

	var shared = null;

	/**
	 * The panel's one counter, which the board and the content player both
	 * feed, joined to the device's health report on first use.
	 *
	 * @param {Object} device  `WaitCast.device`.
	 * @param {Object} config  The panel's page data (timezone).
	 * @param {Window} win     The window.
	 * @return {Object} The counter.
	 */
	function panel( device, config, win ) {
		if ( ! shared ) {
			var storage = null;
			try {
				storage = win.localStorage;
			} catch {
				storage = null;
			}
			shared = create( {
				storage: storage,
				now: function () {
					return device && 'function' === typeof device.now ? device.now() : Date.now();
				},
				day: dayIn( config && config.timezone ),
			} );
			if ( device && 'function' === typeof device.report ) {
				device.report( shared.report, shared.sent );
			}
		}
		return shared;
	}

	var api = {
		KEY: KEY,
		LATE_DAYS: LATE_DAYS,
		MAX_ROWS: MAX_ROWS,
		TITLE_MAX: TITLE_MAX,
		create: create,
		dayIn: dayIn,
		panel: panel,
	};

	if ( typeof module === 'object' && module.exports ) {
		module.exports = api;
		return;
	}

	root.WaitCast = root.WaitCast || {};
	root.WaitCast.plays = api;
}( typeof window !== 'undefined' ? window : this ) );
