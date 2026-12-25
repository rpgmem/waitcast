/**
 * What a panel plays and in what order (#34, #194, #651, #748): whether an
 * entry's window and rule let it play now, how often each entry comes back,
 * the shuffled and the planned rounds, and a sync group's timeline that
 * every member works out alike from the site's clock.
 *
 * Every function here reads only its arguments: the content player keeps
 * the manifest, the status and the clock, and asks.
 */
( function ( root ) {
	'use strict';

	/**
	 * Whether a time of day falls in an entry's window, which runs from
	 * `from` up to, not including, `to`; no window is all day.
	 *
	 * @param {Object} entry A manifest entry.
	 * @param {string} time  `HH:MM`.
	 * @return {boolean} Whether it plays.
	 */
	function inWindow( entry, time ) {
		if ( ! entry.from || ! entry.to ) {
			return true;
		}
		return time >= entry.from && time < entry.to;
	}

	/**
	 * The player.
	 *
	 * @param {Object}  env          What it runs against.
	 * @param {Window}  env.window   The window.
	 * @param {Object}  env.config   The panel's page data (timezone).
	 * @param {Object}  env.device   The device controller.
	 * @param {Function} env.fetch   fetch().
	 * @param {Function} [env.qr]    `WaitCast.qr()`, which draws a post's code.
	 * @return {Object} The player.
	 */
	/**
	 * The precedence outside the hours (#189): the first rule with an entry
	 * that can play wins, so a specific programme replaces the general one.
	 */
	var TIERS = {
		before: [ 'before', 'closed', 'always' ],
		after: [ 'after', 'closed', 'always' ],
		closed: [ 'closed', 'always' ],
	};

	/**
	 * The entries an item's play rule lets through (#189), out of those
	 * that can play now. During the hours the rules add up: always, open,
	 * and the queue rules when the count holds, never offline, since the
	 * count is stale. Outside them the most specific rule with an entry
	 * wins ({@link TIERS}). Before the first board only `always` plays. A
	 * dark status (#239) takes `always` out of the closed phase.
	 *
	 * @param {Object[]}    list    The entries that can play now.
	 * @param {Object|null} status  `{phase, waiting, dark}` from the board.
	 * @param {boolean}     offline Whether the board stopped answering.
	 * @return {Object[]} The entries that play.
	 */
	function byRule( list, status, offline ) {
		function when( entry ) {
			return entry.when || 'always';
		}
		var phase = status ? status.phase : '';
		if ( 'open' === phase ) {
			var waiting = Number( status.waiting ) || 0;
			return list.filter( function ( entry ) {
				var rule = when( entry );
				if ( 'empty' === rule ) {
					return ! offline && 0 === waiting;
				}
				if ( 'busy' === rule ) {
					return ! offline && waiting >= ( Number( entry.waiting ) || 1 );
				}
				return 'always' === rule || 'open' === rule;
			} );
		}
		var tiers = 'closed' === phase && status.dark ? [ 'closed' ] : TIERS[ phase ] || [ 'always' ];
		for ( var i = 0; i < tiers.length; i++ ) {
			var tier = list.filter( function ( entry ) {
				return when( entry ) === tiers[ i ];
			} );
			if ( tier.length ) {
				return tier;
			}
		}
		return [];
	}

	/**
	 * The key of a screen entry: a posts item is one entry per post, and a
	 * PDF one per page (#650).
	 *
	 * @param {Object} entry A manifest entry.
	 * @return {string} The key.
	 */
	function entryKey( entry ) {
		return entry.id + ':' + ( entry.post || 0 ) + ( entry.page ? ':' + entry.page.index : '' );
	}

	/**
	 * The page a run of an item's pages goes on with (#650): the next page
	 * of the entry just shown that plays now, or null when the run is over
	 * or the entry has no pages.
	 *
	 * @param {?Object}  last The entry just shown.
	 * @param {Object[]} list The entries that can play now.
	 * @return {Object|null} The page.
	 */
	function nextPage( last, list ) {
		if ( ! last || ! last.page ) {
			return null;
		}
		var next = null;
		list.forEach( function ( entry ) {
			if ( entry.id === last.id && entry.page && entry.page.index > last.page.index && ( ! next || entry.page.index < next.page.index ) ) {
				next = entry;
			}
		} );
		return next;
	}

	/**
	 * The entries that take a turn (#650): an item made of pages takes it
	 * with its first page that plays now, and the rest follow it in a row
	 * ({@link nextPage}), so a draw or a frequency never splits them.
	 *
	 * @param {Object[]} list The entries that can play now.
	 * @return {Object[]} The entries that lead.
	 */
	function leads( list ) {
		return list.filter( function ( entry ) {
			return ! entry.page || ! list.some( function ( other ) {
				return other.id === entry.id && other.page && other.page.index < entry.page.index;
			} );
		} );
	}

	/**
	 * The next entry of a shuffled round (#192). Nothing plays twice before
	 * every entry that can play now has played once; a new round never opens
	 * with the entry that closed the last one, unless it is the only one.
	 *
	 * @param {Object[]}    list   The entries that can play now.
	 * @param {string[]}    round  The keys played in this round.
	 * @param {Object|null} last   The entry shown last.
	 * @param {Function}    random A number in [0, 1).
	 * @return {{entry: Object, round: string[], index: number}} The entry,
	 *     the round with it, and its place in the round for the dots.
	 */
	function draw( list, round, last, random ) {
		var keys = list.map( entryKey );
		var played = round.filter( function ( key ) {
			return keys.indexOf( key ) >= 0;
		} );
		var left = list.filter( function ( entry ) {
			return played.indexOf( entryKey( entry ) ) < 0;
		} );
		if ( 0 === left.length ) {
			played = [];
			left = list.filter( function ( entry ) {
				return list.length < 2 || ! last || entryKey( entry ) !== entryKey( last );
			} );
		}
		var at = Math.min( left.length - 1, Math.floor( Math.max( 0, Number( random() ) || 0 ) * left.length ) );
		var entry = left[ at ];
		played = played.concat( [ entryKey( entry ) ] );
		return { entry: entry, round: played, index: played.length - 1 };
	}

	/**
	 * An entry's frequency (#198): `normal`, `more` or `less`, and its N.
	 *
	 * @param {Object} entry A manifest entry.
	 * @return {{mode: string, every: number}} The rule.
	 */
	function frequencyOf( entry ) {
		var rule = entry.frequency || {};
		var mode = 'more' === rule.mode || 'less' === rule.mode ? rule.mode : 'normal';
		return { mode: mode, every: Math.max( 2, Number( rule.every ) || 2 ) };
	}

	/**
	 * A round of the screen list by frequency (#198): `base` holds the
	 * entries that take their turn, the less-often ones only in their own
	 * round (one out of N, each item from its own start), and `more` the
	 * ones slotted in every N other entries. With nothing to take a turn,
	 * every entry plays as a normal one.
	 *
	 * @param {Object[]} list   The entries that can play now.
	 * @param {number}   rounds The rounds completed.
	 * @return {{base: Object[], more: Object[]}} The two lists.
	 */
	function plan( list, rounds ) {
		var more = list.filter( function ( entry ) {
			return 'more' === frequencyOf( entry ).mode;
		} );
		var base = list.filter( function ( entry ) {
			var rule = frequencyOf( entry );
			return 'more' !== rule.mode && ( 'less' !== rule.mode || 0 === ( rounds + Number( entry.id ) ) % rule.every );
		} );
		return base.length ? { base: base, more: more } : { base: list, more: [] };
	}

	/**
	 * A sync group's rounds start again every SYNC_PERIOD on the site's
	 * clock (#651), so every member counts its place from the same instant
	 * and none walks a day of rounds to find it.
	 */
	var SYNC_PERIOD = 60 * 60 * 1000;

	/**
	 * A number generator every member seeds alike (#651), mulberry32: the
	 * same seed gives the same numbers on every panel.
	 *
	 * @param {number} seed A 32-bit seed.
	 * @return {Function} A number in [0, 1).
	 */
	function seeded( seed ) {
		var state = seed >>> 0;
		return function () {
			state = ( state + 0x6D2B79F5 ) >>> 0;
			var value = state;
			value = Math.imul( value ^ ( value >>> 15 ), value | 1 );
			value ^= value + Math.imul( value ^ ( value >>> 7 ), value | 61 );
			return ( ( value ^ ( value >>> 14 ) ) >>> 0 ) / 4294967296;
		};
	}

	/**
	 * A sync group's round (#651): the same slots on every member, built
	 * the way {@link advance} picks alone. The less-often items join their
	 * own rounds ({@link plan}), the random order is a shuffle seeded by
	 * the group, the period and the round, a more-often item slots in
	 * every N other entries, and a PDF's pages follow their first page.
	 *
	 * @param {Object[]} list    The entries the rules let play, cached or not.
	 * @param {number}   round   The round, counted from the period's start.
	 * @param {Object}   options `{order, seed}`.
	 * @param {Object}   state   What carries from round to round: `more`
	 *     (each more-often item's next entry) and `last` (the key that
	 *     closed the last round).
	 * @return {Array<{entry: Object, run: number, runs: number}>} The slots.
	 */
	function syncRound( list, round, options, state ) {
		var heads = leads( list );
		var planned = plan( heads, round );
		var base = planned.base.slice();
		if ( 'random' === options.order ) {
			var random = seeded( ( options.seed ^ Math.imul( round + 1, 0x9E3779B1 ) ) >>> 0 );
			for ( var i = base.length - 1; i > 0; i-- ) {
				var at = Math.floor( random() * ( i + 1 ) );
				var swap = base[ i ];
				base[ i ] = base[ at ];
				base[ at ] = swap;
			}
			if ( base.length > 1 && entryKey( base[ 0 ] ) === state.last ) {
				base.push( base.shift() );
			}
		}
		var groups = [];
		planned.more.forEach( function ( entry ) {
			var group = groups.find( function ( item ) {
				return item.id === entry.id;
			} );
			if ( ! group ) {
				group = { id: entry.id, every: frequencyOf( entry ).every, entries: [] };
				groups.push( group );
			}
			group.entries.push( entry );
		} );
		var turns = [];
		base.forEach( function ( entry, index ) {
			turns.push( entry );
			groups.forEach( function ( group ) {
				if ( 0 === ( index + 1 ) % group.every ) {
					var next = state.more[ group.id ] || 0;
					turns.push( group.entries[ next % group.entries.length ] );
					state.more[ group.id ] = next + 1;
				}
			} );
		} );
		if ( turns.length ) {
			state.last = entryKey( turns[ turns.length - 1 ] );
		}
		var slots = [];
		turns.forEach( function ( head, run ) {
			slots.push( { entry: head, run: run, runs: turns.length } );
			if ( ! head.page ) {
				return;
			}
			var page = nextPage( head, list );
			while ( page ) {
				slots.push( { entry: page, run: run, runs: turns.length, continues: true } );
				page = nextPage( page, list );
			}
		} );
		return slots;
	}

	/**
	 * Where a sync group stands at an instant (#651): the slot every member
	 * shows, worked out from the site's clock alone, so a panel that joins
	 * late, comes back from a call or restarts lands on the same slot as
	 * the others. In spread the member's place moves by its share of the
	 * first round, so the members show different slots of the same list.
	 *
	 * @param {Object[]} list    The entries the rules let play, cached or not.
	 * @param {number}   at      Milliseconds on the site's clock.
	 * @param {Object}   options `{order, seed, length, mode, index, count}`;
	 *     `length` gives a slot's milliseconds.
	 * @return {?Object} `{entry, start, end, run, runs, continues, slots,
	 *     position}`, the start and end on the site's clock and `slots` the
	 *     round it is in, or null when nothing plays.
	 */
	function timeline( list, at, options ) {
		if ( ! list.length ) {
			return null;
		}
		var period = Math.floor( at / SYNC_PERIOD ) * SYNC_PERIOD;
		var seed = ( ( Number( options.seed ) || 0 ) ^ Math.floor( period / 1000 ) ) >>> 0;
		var settings = { order: options.order, seed: seed };
		var state = { more: {}, last: '' };
		var shift = 0;
		if ( 'spread' === options.mode && options.count > 1 ) {
			var first = syncRound( list, 0, settings, { more: {}, last: '' } ).reduce( function ( sum, slot ) {
				return sum + options.length( slot.entry );
			}, 0 );
			shift = Math.floor( first * ( options.index % options.count ) / options.count );
		}
		var target = at + shift;
		var time = period;
		for ( var round = 0; ; round++ ) {
			var slots = syncRound( list, round, settings, state );
			for ( var i = 0; i < slots.length; i++ ) {
				var length = Math.max( 1000, options.length( slots[ i ].entry ) );
				if ( time + length > target ) {
					return Object.assign( {}, slots[ i ], { start: time - shift, end: time + length - shift, slots: slots, position: i } );
				}
				time += length;
			}
		}
	}

	var api = {
		inWindow: inWindow,
		byRule: byRule,
		entryKey: entryKey,
		nextPage: nextPage,
		leads: leads,
		draw: draw,
		frequencyOf: frequencyOf,
		plan: plan,
		seeded: seeded,
		syncRound: syncRound,
		timeline: timeline,
		TIERS: TIERS,
		SYNC_PERIOD: SYNC_PERIOD,
	};

	if ( typeof module === 'object' && module.exports ) {
		module.exports = api;
		return;
	}

	root.WaitCast = root.WaitCast || {};
	root.WaitCast.plan = api;
}( typeof window !== 'undefined' ? window : this ) );
