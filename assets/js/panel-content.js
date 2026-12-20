/**
 * The panel's content (#34): the manifest of `GET panel/content`,
 * downloaded and played.
 *
 * The manifest is asked for every MANIFEST_EVERY with its ETag, and the last
 * one is kept in `localStorage`, so a panel restarted without a connection
 * plays what it already holds. Its files are downloaded one at a time into
 * Cache Storage, in play order, until the next one would pass the manifest's
 * `limit`; what left the manifest is deleted from the cache. A browser without
 * Cache Storage (an address that is not HTTPS) plays the files from the site
 * while it answers, and nothing offline.
 *
 * An image comes with its versions (`sources`, #98), and only the one that
 * fits the content area at the screen's pixel density is downloaded and
 * played ({@link pick}); a panel that changes layout chooses again.
 *
 * The images, videos and pages play in order in the stage's media layer
 * (`data-waitcast-media`, which the panel hands over in `waitcast:stage`),
 * each only inside its time window on the site's clock: an image or a page
 * for its `seconds`, a video to its end, muted. A page shows live, so it is
 * skipped while the panel is offline (`waitcast:offline`), and reloads every
 * `reload` seconds while it shows. With nothing to play the layer hides and
 * the location's name shows through.
 *
 * The music items play one after another on a loop, with no gap: the next
 * track is read into a second player PREPARE_AHEAD seconds before the end,
 * and fades in over the last seconds of the one playing ({@link fadeFor});
 * the fade runs on the players' GainNodes when both are routed through Web
 * Audio ({@link setLevel}), and on their volumes otherwise, so only where
 * neither works (iOS without a running audio context) does it start at the
 * end, with no fade. Anything that pauses the music ends a fade first. The playlist region
 * names the track by what the panel's configuration shows of its name,
 * artist and album (#121). A call
 * (`waitcast:call`) pauses the music, and the voice finishing
 * (`waitcast:speaking` false), or MUSIC_HOLD at most, resumes it. Sound a
 * browser blocks until someone touches the screen starts at the first touch.
 *
 * A video whose item plays its sound (`sound`, #188) takes the sound from
 * the music, which pauses where it is and goes on when the video ends, is
 * skipped or fails; a call pauses that video with the music and resumes
 * both after the voice, its time held, while a muted video plays through.
 * Where the browser refuses sound until a touch, the video plays muted
 * and the music goes on.
 *
 * A panel message (`waitcast:message`, #88) pauses both while it shows: the
 * video and the music stop where they are, no item advances, and when it
 * leaves the next item plays and the music goes on, unless a call holds it.
 * An emergency notice (`waitcast:emergency`, #215) does the same for as long
 * as it shows.
 *
 * A posts item (#100) is one entry per post, drawn as a card from the
 * page's post template, with its image downloaded like an image's.
 *
 * Today's figures (#186) are drawn from the page's figures template with the
 * numbers the panel's board brought last (`waitcast:figures`), and follow
 * them while they show; the item is skipped with nothing served yet, and
 * while the panel is offline, since the numbers would be stale.
 *
 * Each entry carries its play rule (#189): `when` and the `waiting` count,
 * read against the location's phase and queue the board brought last
 * (`waitcast:status`) when the next item or track is picked
 * ({@link byRule}); the music has its own rotation under the same rules.
 * With the panel's "Turn off outside opening hours" (#239) the status
 * carries `dark`, and in the closed phase only "Outside opening hours"
 * plays, never "Always". `waitcast:playing` says whether an item is on the
 * stage, each time that changes, so the panel knows when to go dark.
 *
 * Dots show where the entry on screen stands among every entry that plays
 * now, media and posts counted together (#119). The panel's configuration
 * turns them off for media (images, videos and pages) and for posts apart:
 * off for one, they are missing only while one of those shows.
 *
 * The device's health carries `cache_bytes` and `cache_limit`, the
 * `pending_items` still to download and, apart, the `excluded_items` that
 * do not fit the limit with the `short_bytes` they lack (#238), through the
 * device controller's `report()`. `waitcast:media` tells the panel whether
 * it is downloading, how far by bytes, and whether something does not fit.
 *
 * A download is checked against its entry before it is stored (#243): its
 * size against the entry's `bytes` and its type against the entry's kind
 * ({@link matches}), so a cut file or an error page answered with 200 never
 * reaches the cache. A file that fails REJECT_AFTER times in a row is set
 * aside until its entry changes, and reported as `rejected_items`. Each sync
 * also drops a cached file whose stored headers do not match, without
 * reading its body.
 */
( function ( root ) {
	'use strict';

	var MANIFEST_EVERY = 60 * 1000;
	// The content signal (#452): its address and the heartbeat come in the
	// manifest's headers; the read gives up after SIGNAL_TIMEOUT.
	var SIGNAL_HEADER = 'X-WaitCast-Signal';
	var HEARTBEAT_HEADER = 'X-WaitCast-Heartbeat';
	var SIGNAL_TIMEOUT = 5 * 1000;
	var REJECT_AFTER = 3;
	var IDLE_CHECK = 30 * 1000;
	// The header a panels-only file's download carries the device's token in (#255).
	var DEVICE_HEADER = 'X-WaitCast-Device';
	var VIDEO_SLACK = 5 * 1000;
	// How long a new video may take to have its first frame before it
	// replaces what is on screen all the same.
	var VIDEO_WAIT = 3 * 1000;
	// How long a video's text stays in its first seconds, and how long its
	// opening card holds the still first frame before it plays (#473):
	// fixed, by decision; the card adds to the video's time.
	var VIDEO_TEXT_FOR = 8 * 1000;
	var VIDEO_CARD_FOR = 5 * 1000;
	// A video's blurred copy (#494) is left out when the video's shape is
	// within this share of the stage's, and is put back on the video's
	// time when it drifts further than this, in seconds.
	var BLUR_MATCH = 0.04;
	var BLUR_DRIFT = 0.3;
	// The light blurred background (#496) draws the video's frame this
	// often, at this width: the blur hides the low resolution.
	var FRAME_EVERY = 1000;
	var FRAME_WIDTH = 160;
	// How fast the headlines ticker scrolls (#476): seconds per character
	// of one pass, never under the floor, so a short list does not race.
	var TICKER_PER_CHAR = 0.22;
	var TICKER_MIN = 20;
	// How long an item may take from being picked to being on screen (#256):
	// reading its file, decoding its image, a video's first frame. Past it,
	// the item is skipped and counted, so one stuck item never empties the
	// screen; a sequence that stopped altogether is started again at the
	// next manifest check.
	var STALL_AFTER = 20 * 1000;
	// How long an online video that would not play stays in the health
	// report, as the voice's failures do (#652).
	var STREAM_FAILED_FOR = 60 * 60 * 1000;
	var MUSIC_HOLD = 30 * 1000;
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
	// The content (music and videos with sound) plays at the page's volume,
	// set on Devices → Panel defaults and always at least 20 points below the chime's,
	// so a call and an emergency tone are heard over it (#268, #283, #320). This is
	// the setting's default, for a page that names none.
	var CONTENT_VOLUME = 0.7;
	// The Sound card's content test (#321): ten seconds from the middle of
	// a music track, or a reference tone at the loudness the tracks are
	// brought to (loudness.js GAIN_TARGET, -18 LUFS, #324) where there is
	// none: a sine on both speakers reads its mean square plus 0.691 dB, the
	// K-weighting adding next to nothing at REFERENCE_HZ.
	var SAMPLE_SECONDS = 10;
	var SAMPLE_WAIT = 5000;
	var REFERENCE_HZ = 440;
	var REFERENCE_PEAK = Math.pow( 10, ( -18 + 0.691 ) / 20 );
	var REFERENCE_SECONDS = 3;
	var CACHE_NAME = 'waitcast-content-v1';
	var MANIFEST_KEY = 'waitcast-content-manifest';
	// Loudness normalisation (#284): one gain per file, measured once when
	// it enters the cache by `WaitCast.loudness` (assets/js/loudness.js, #318)
	// and kept as this header of the stored response, so it leaves with the
	// file. Beside it, the measurement that wrote it, so a file measured by
	// an older one is measured again (#324), and the makeup gain after the
	// compressor, without which the file plays uncompressed.
	var GAIN_HEADER = 'X-WaitCast-Gain';
	var METHOD_HEADER = 'X-WaitCast-Loudness';
	var MAKEUP_HEADER = 'X-WaitCast-Makeup';

	/**
	 * The cache key of an entry: its address with its version, so a file
	 * replaced in the Media Library is a new key.
	 *
	 * @param {Object} entry A manifest entry.
	 * @return {string} The key.
	 */
	function keyOf( entry ) {
		return entry.url + ( entry.url.indexOf( '?' ) === -1 ? '?' : '&' ) + 'waitcast-v=' + encodeURIComponent( entry.version );
	}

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
	 * An agenda's events as the panel shows them now (#477): those not over
	 * yet, each marked when it is on, at most the agenda's count. An event
	 * is over once its last day has passed or, on that day, its end time; an
	 * all-day event lasts the whole day. It is on when it books today and,
	 * unless it is all day, the time falls between today's start and end.
	 *
	 * @param {Object} agenda The entry's `agenda`.
	 * @param {string} day    Today, `Y-m-d`.
	 * @param {string} time   `HH:MM`.
	 * @return {Array<Object>} The events, each with `now`.
	 */
	function agendaEvents( agenda, day, time ) {
		var events = agenda && Array.isArray( agenda.events ) ? agenda.events : [];
		var count = agenda && agenda.count > 0 ? agenda.count : events.length;
		var out = [];
		events.forEach( function ( event ) {
			var spans = event.spans || {};
			var last = spans[ event.last ] || [ '', '' ];
			var over = event.last < day || ( event.last === day && ! event.all_day && last[ 1 ] <= time );
			if ( over || out.length >= count ) {
				return;
			}
			var today = spans[ day ];
			var now = !! today && ( event.all_day || ( today[ 0 ] <= time && time < today[ 1 ] ) );
			out.push( Object.assign( {}, event, { now: now } ) );
		} );
		return out;
	}

	/**
	 * An image entry with the version that fits a box (#98): the narrowest of
	 * its `sources` that is as wide as the image can show in the box, or the
	 * widest when none is. The image is drawn whole (`contain`), so the width
	 * it needs is the box's width or, for a picture taller than the box, the
	 * box's height times the picture's proportions. Any other entry, or an
	 * image without sources, comes back as it is.
	 *
	 * @param {Object} entry A manifest entry.
	 * @param {{width: number, height: number}} box The area in device pixels.
	 * @return {Object} The entry to play.
	 */
	function pick( entry, box ) {
		var sources = Array.isArray( entry.sources ) ? entry.sources : [];
		if ( ! sources.length || ! box || ! ( box.width > 0 ) || ! ( box.height > 0 ) ) {
			return entry;
		}
		var widest = sources[ sources.length - 1 ];
		var ratio = widest.width / widest.height;
		var need = Math.ceil( Math.min( box.width, box.height * ratio ) );
		var chosen = widest;
		for ( var i = 0; i < sources.length; i++ ) {
			if ( sources[ i ].width >= need ) {
				chosen = sources[ i ];
				break;
			}
		}
		var copy = {};
		Object.keys( entry ).forEach( function ( key ) {
			copy[ key ] = entry[ key ];
		} );
		copy.url = chosen.url;
		copy.bytes = chosen.bytes;
		return copy;
	}

	/**
	 * A manifest with each image's version chosen for a box.
	 *
	 * @param {Object} value The manifest as the site sent it.
	 * @param {{width: number, height: number}} box The area in device pixels.
	 * @return {Object} The manifest to play.
	 */
	function fit( value, box ) {
		var copy = {};
		Object.keys( value ).forEach( function ( key ) {
			copy[ key ] = value[ key ];
		} );
		copy.items = ( value.items || [] ).map( function ( entry ) {
			return pick( entry, box );
		} );
		return copy;
	}

	/**
	 * What each kind of manifest entry is (#655), the player's side of
	 * `Content\\Kinds`: the player asks an entry's kind what it is, never
	 * compares its name, so a new kind is one entry here and a capability no
	 * kind has yet joins every entry as a new key.
	 *
	 * - `families`: the media families its download may be, an image's for
	 *   a picture; empty when it downloads nothing;
	 * - `sized`: whether a download is checked by its size too;
	 * - `sound`: whether its sound plays: always, never, or when the entry's
	 *   `sound` says so (`'entry'`);
	 * - `live`: shown from its address, online only, never downloaded;
	 * - `element`: what draws it from its file (`img`, `video`), or `card`
	 *   when its file is drawn into its card; a live entry makes its frame;
	 * - `card`: the card drawn for it, and `bare` when only an entry without a
	 *   file is drawn as that card;
	 * - `whole`: whether its card fills the stage, with its own dots and no
	 *   headlines under it.
	 *
	 * An entry whose kind is none of these is a picture.
	 */
	var KINDS = {
		image: { families: [ 'image' ], sized: false, sound: false, live: false, element: 'img', card: '', bare: false, whole: false },
		pdf: { families: [ 'image' ], sized: false, sound: false, live: false, element: 'img', card: '', bare: false, whole: false },
		video: { families: [ 'video' ], sized: true, sound: 'entry', live: false, element: 'video', card: '', bare: false, whole: false },
		page: { families: [], sized: false, sound: false, live: true, element: '', card: '', bare: false, whole: false },
		music: { families: [ 'audio', 'video' ], sized: true, sound: true, live: false, element: '', card: '', bare: false, whole: false },
		post: { families: [ 'image' ], sized: false, sound: false, live: false, element: 'card', card: 'post', bare: true, whole: true },
		figures: { families: [], sized: false, sound: false, live: false, element: 'card', card: 'figures', bare: false, whole: false },
		text: { families: [], sized: false, sound: false, live: false, element: 'card', card: 'text', bare: false, whole: false },
		agenda: { families: [], sized: false, sound: false, live: false, element: 'card', card: 'agenda', bare: false, whole: false },
		countdown: { families: [ 'image' ], sized: false, sound: false, live: false, element: 'card', card: 'countdown', bare: false, whole: false },
		ticker: { families: [], sized: false, sound: false, live: false, element: '', card: '', bare: false, whole: false },
		stream: { families: [], sized: false, sound: 'entry', live: true, element: '', card: '', bare: false, whole: false },
	};

	/**
	 * What an entry's kind is; an unknown kind is a picture.
	 *
	 * @param {?Object} entry A manifest entry.
	 * @return {Object} Its kind.
	 */
	function kindOf( entry ) {
		var name = entry ? String( entry.kind || '' ) : '';
		return Object.prototype.hasOwnProperty.call( KINDS, name ) ? KINDS[ name ] : KINDS.image;
	}

	/**
	 * Whether an entry's sound plays: music, and a video with its sound on.
	 *
	 * @param {?Object} entry A manifest entry.
	 * @return {boolean} Whether it does.
	 */
	function sounds( entry ) {
		var sound = kindOf( entry ).sound;
		return true === sound || ( 'entry' === sound && true === entry.sound );
	}

	/**
	 * The card an entry is drawn as now, or '' when it plays its file: a
	 * post's card without an image counts, one with an image is drawn
	 * around its file.
	 *
	 * @param {Object} entry A manifest entry.
	 * @return {string} The card.
	 */
	function cardOf( entry ) {
		var kind = kindOf( entry );
		return kind.card && ( ! kind.bare || ! entry.url ) ? kind.card : '';
	}

	/**
	 * Whether a type fits an entry's kind (#243), by the kind's `families`:
	 * a video is a video, music is audio (an audio file may come as
	 * video/mp4), a picture is an image. A missing or generic type passes, since a server may
	 * send none; text, HTML and JSON never do, being an error or a portal's
	 * page.
	 *
	 * @param {string} kind The entry's kind.
	 * @param {string} type The Content-Type.
	 * @return {boolean} Whether it fits.
	 */
	function typeFits( kind, type ) {
		var mime = String( type || '' ).split( ';' )[ 0 ].trim().toLowerCase();
		if ( '' === mime || 'application/octet-stream' === mime ) {
			return true;
		}
		if ( 0 === mime.indexOf( 'text/' ) || ( /html|json|xml$/.test( mime ) && 'image/svg+xml' !== mime ) ) {
			return false;
		}
		return kindOf( { kind: kind } ).families.indexOf( mime.split( '/' )[ 0 ] ) >= 0;
	}

	/**
	 * Whether a download matches its entry (#243): the type fits its kind
	 * and, for a video or music, the size is the entry's `bytes`. An image is
	 * checked by type only, since an optimizer or a CDN may serve it smaller
	 * or in another format than the site lists; the cut downloads are the
	 * large files. An unknown size (null) or an entry without `bytes` skips
	 * the size.
	 *
	 * @param {Object}  entry The entry.
	 * @param {string}  type  The Content-Type.
	 * @param {?number} size  The size in bytes, or null when unknown.
	 * @return {boolean} Whether it matches.
	 */
	function matches( entry, type, size ) {
		var bytes = Number( entry.bytes ) || 0;
		if ( kindOf( entry ).sized && null !== size && undefined !== size && bytes > 0 && Number( size ) !== bytes ) {
			return false;
		}
		return typeFits( entry.kind, type );
	}

	/**
	 * The size a response's headers declare, or null when they do not tell
	 * it: no Content-Length, or an encoded body, whose length is not the
	 * file's.
	 *
	 * @param {Headers} headers The headers.
	 * @return {?number} The size.
	 */
	function declared( headers ) {
		var encoding = String( headers.get( 'Content-Encoding' ) || '' ).trim().toLowerCase();
		var length = headers.get( 'Content-Length' );
		if ( ( encoding && 'identity' !== encoding ) || null === length || '' === length || ! /^\d+$/.test( String( length ).trim() ) ) {
			return null;
		}
		return Number( length );
	}

	/**
	 * The downloadable entries of a manifest, in play order, each marked with
	 * whether it fits the limit counted from the first.
	 *
	 * @param {Object} manifest The manifest.
	 * @return {Array<{entry: Object, key: string, fits: boolean}>} The files.
	 */
	function files( manifest ) {
		var limit = Number( manifest.limit ) || 0;
		var used = 0;
		return ( manifest.items || [] ).concat( manifest.music || [] ).filter( function ( entry ) {
			// A page shows live, and a post without an image has no file.
			return ! kindOf( entry ).live && !! entry.url;
		} ).map( function ( entry ) {
			var fits = limit <= 0 || used + entry.bytes <= limit;
			if ( fits ) {
				used += entry.bytes;
			}
			return { entry: entry, key: keyOf( entry ), fits: fits };
		} );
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
	 * and none walks a day of rounds to find it. A video in sync is put
	 * back on the group's time when it drifts past SYNC_DRIFT, checked
	 * every SYNC_CHECK.
	 */
	var SYNC_PERIOD = 60 * 60 * 1000;
	var SYNC_DRIFT = 500;
	var SYNC_CHECK = 2 * 1000;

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

	/**
	 * A sync member's manifest (#651): only the first member of a group in
	 * sync plays a video's sound, so one sound comes out of the room; the
	 * others play the picture muted.
	 *
	 * @param {Object} manifest The manifest the site sent.
	 * @return {Object} The manifest to play.
	 */
	function syncSound( manifest ) {
		if ( ! manifest || ! manifest.sync || false !== manifest.sync.sound ) {
			return manifest;
		}
		return Object.assign( {}, manifest, {
			items: ( manifest.items || [] ).map( function ( entry ) {
				return true === entry.sound ? Object.assign( {}, entry, { sound: false } ) : entry;
			} ),
		} );
	}

	/**
	 * What a countdown shows (#196), by its choice and the seconds left:
	 * `d`, `dh`, `dhm`, `dhms`, or `hms` with the days turned into hours.
	 * Under a day every choice with days shows hours, minutes and seconds.
	 *
	 * @param {number} left Seconds left.
	 * @param {string} show The item's choice.
	 * @return {Array<{unit: string, value: number}>} The parts, largest first.
	 */
	function countdownParts( left, show ) {
		var rest = Math.max( 0, Math.floor( Number( left ) || 0 ) );
		var days = Math.floor( rest / 86400 );
		var hours = Math.floor( ( rest % 86400 ) / 3600 );
		var minutes = Math.floor( ( rest % 3600 ) / 60 );
		var seconds = rest % 60;
		var units = { d: [ 'day' ], dh: [ 'day', 'hour' ], dhm: [ 'day', 'hour', 'minute' ], dhms: [ 'day', 'hour', 'minute', 'second' ] }[ show ];
		if ( 'hms' === show || days < 1 ) {
			return [
				{ unit: 'hour', value: Math.floor( rest / 3600 ) },
				{ unit: 'minute', value: minutes },
				{ unit: 'second', value: seconds },
			];
		}
		var values = { day: days, hour: hours, minute: minutes, second: seconds };
		return ( units || [ 'day' ] ).map( function ( unit ) {
			return { unit: unit, value: values[ unit ] };
		} );
	}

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
	 * The content's volume, 0–1: the page's, or CONTENT_VOLUME when it names
	 * none.
	 *
	 * @param {*} value The page's value.
	 * @return {number} The volume.
	 */
	function contentVolume( value ) {
		var level = Number( value );
		return isFinite( level ) && level > 0 && level <= 1 ? level : CONTENT_VOLUME;
	}

	function createContent( env ) {
		var win = env.window;
		var doc = win.document;
		var config = env.config || {};
		var MUSIC_VOLUME = contentVolume( config.volume );
		// The shared measurement (#318); without it nothing is normalised.
		var normal = env.loudness || ( win.WaitCast && win.WaitCast.loudness ) || null;
		var measurable = null !== normal && 'function' === typeof ( win.OfflineAudioContext || win.webkitOfflineAudioContext );
		// The gain and the makeup gain of each object URL in play, and the
		// players routed through Web Audio (#284, #324).
		var gains = {};
		var makeups = {};
		var routes = [];
		var listening = null;
		var caches = win.caches && 'function' === typeof win.caches.open ? win.caches : null;
		var manifest = null;
		var told = '';
		var onStageSaid = null;
		var sent = null;
		var fitted = '';
		var etag = '';
		// The content signal (#452): the file's address, the milliseconds
		// between asks of the route while it holds, what it said last, when
		// the route was last asked and whether that ask failed.
		var signal = { url: null, heartbeat: 0, last: null, polled: 0, failed: false };
		var cached = {};
		// The element the content test plays through (#321), made once.
		var sampler = null;
		// Whether a sync has listed the cache since the page loaded (#316):
		// until then `cached` is empty because nothing was read, not because
		// nothing is stored.
		var read = false;
		// Failed checks in a row by file and size (#243).
		var rejects = {};
		var syncing = null;
		var again = false;
		var offline = false;
		// The headlines ticker on screen (#476), by id and version, the entry
		// it was built from and the passes it has run since (#675).
		var tickerKey = '';
		var tickerOn = null;
		var tickerPasses = 0;
		// Tickers out of the strip (#675): id => passes still to wait.
		var tickerRest = {};
		// A pass's end where the track does not scroll (reduced motion).
		var tickerClock = null;
		// The browser's relative time formatter, made on first use (#648).
		var relativeFormat;
		var figures = null;
		var status = null;
		var running = false;
		var media = null;
		var playlist = null;
		var shown = null;
		var shownUrl = '';
		// What is on screen, by {@link screenKey}: the same image, video or
		// page again stays where it is rather than blink out and back in.
		var onScreen = '';
		var dots = { media: true, posts: true };
		var naming = { title: true, artist: true, album: false };
		var rotation = { index: 0, count: 0 };
		var round = [];
		// The frequency's state (#198): rounds completed, other entries since
		// each more-often item played, the last entry that took its turn and
		// the last entry of each more-often item.
		var rounds = 0;
		var since = {};
		var lastBase = null;
		var lastMore = {};
		var tracks = [];
		var last = null;
		var random = 'function' === typeof env.random ? env.random : Math.random;
		var timers = { manifest: null, item: null, watch: null, reload: null, music: null, hold: null, tick: null, fade: null, caption: null, card: null, frame: null };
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
		var held = false;
		var quiet = false;
		var waitingTouch = false;
		// What the panel showed (#649): the shared counter, and the track
		// whose play was counted, so a track resumed after a pause adds its
		// time and no new play.
		var plays = env.plays && 'function' === typeof env.plays.start ? env.plays : null;
		var countedTrack = null;
		// A video playing its sound holds the music (#188).
		var voiced = false;
		// What a voiced video had left of its time when a call paused it.
		var videoLeft = 0;
		// Where the screen sequence last got to (#256), read from the
		// console through WaitCast.content.state(): a step, the entry's id
		// and the panel's time, so a sequence that stops says where.
		var reached = null;
		var picked = null;
		// The entries skipped for not reaching the screen, by entry, with the
		// step each was waiting on; one leaves when it reaches the screen.
		var stuck = {};
		var lastStuck = '';
		var videoEnds = 0;
		var clockFormat = null;
		// The online video on the stage (#652), its controller from
		// panel-stream.js, and when one would not play in the last hour.
		var streams = env.stream && 'function' === typeof env.stream.open ? env.stream : null;
		var stream = null;
		var streamFails = [];

		/**
		 * The time on the site's clock (#266): the device's measure of it, or
		 * this computer's clock where the device has none.
		 *
		 * @return {number} Milliseconds since the epoch.
		 */
		function siteNow() {
			return env.device && 'function' === typeof env.device.now ? env.device.now() : Date.now();
		}

		function clear( name ) {
			if ( timers[ name ] ) {
				win.clearTimeout( timers[ name ] );
				win.clearInterval( timers[ name ] );
				timers[ name ] = null;
			}
		}

		/**
		 * The day and the time on the site's clock.
		 *
		 * @return {{day: string, time: string}} `Y-m-d` and `HH:MM`.
		 */
		function now() {
			if ( ! clockFormat ) {
				var parts = { year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', hourCycle: 'h23' };
				try {
					clockFormat = new Intl.DateTimeFormat( 'en-CA', Object.assign( { timeZone: config.timezone || undefined }, parts ) );
				} catch {
					// A timezone the browser does not know: the device's own.
					clockFormat = new Intl.DateTimeFormat( 'en-CA', parts );
				}
			}
			var values = {};
			clockFormat.formatToParts( new Date( siteNow() ) ).forEach( function ( part ) {
				values[ part.type ] = part.value;
			} );
			return {
				day: values.year + '-' + values.month + '-' + values.day,
				time: values.hour + ':' + values.minute,
			};
		}

		function remember( value ) {
			try {
				win.localStorage.setItem( MANIFEST_KEY, JSON.stringify( value ) );
			} catch {
				// A browser that keeps nothing starts empty when offline.
			}
		}

		function recall() {
			try {
				var kept = JSON.parse( win.localStorage.getItem( MANIFEST_KEY ) || 'null' );
				return kept && Array.isArray( kept.items ) ? kept : null;
			} catch {
				return null;
			}
		}

		/**
		 * Download what the manifest lacks and delete what left it. A second
		 * call while one runs makes it run once more at its end.
		 *
		 * @return {Promise<void>} Settles when the cache matches.
		 */
		function sync() {
			if ( syncing ) {
				again = true;
				return syncing;
			}
			if ( ! caches || ! manifest ) {
				return Promise.resolve();
			}
			var wanted = files( manifest );
			syncing = caches.open( CACHE_NAME ).then( function ( cache ) {
				return cache.keys().then( function ( requests ) {
					var keep = {};
					wanted.forEach( function ( file ) {
						if ( file.fits ) {
							keep[ file.key ] = true;
						}
					} );
					var entries = {};
					wanted.forEach( function ( file ) {
						entries[ file.key ] = file.entry;
					} );
					var present = {};
					var unmeasured = [];
					return Promise.all( requests.map( function ( request ) {
						if ( ! keep[ request.url ] ) {
							return cache.delete( request );
						}
						// The stored headers only, never the body (#243).
						return cache.match( request ).then( function ( stored ) {
							var entry = entries[ request.url ];
							if ( stored && matches( entry, stored.headers.get( 'Content-Type' ), declared( stored.headers ) ) ) {
								present[ request.url ] = true;
								if ( needsGain( entry ) && String( normal.METHOD ) !== stored.headers.get( METHOD_HEADER ) ) {
									// A video whose sound was turned on later (#284),
									// or a file measured by an older method (#324).
									unmeasured.push( request );
								}
								return null;
							}
							return cache.delete( request );
						} );
					} ) ).then( function () {
						cached = present;
						if ( ! read ) {
							read = true;
							// The report sent at start knew nothing of the
							// cache: say what is there now (#316).
							if ( env.device && 'function' === typeof env.device.health ) {
								env.device.health();
							}
						}
						tell();
						// What the cache already held plays at once.
						if ( ! shown ) {
							advance();
						}
						if ( ! track ) {
							music();
						}
						return wanted.reduce( function ( chain, file ) {
							return chain.then( function () {
								if ( ! file.fits || cached[ file.key ] || rejected( file ) ) {
									return null;
								}
								return download( cache, file );
							} );
						}, Promise.resolve() ).then( function () {
							return unmeasured.reduce( function ( chain, request ) {
								return chain.then( function () {
									return remeasure( cache, request );
								} );
							}, Promise.resolve() );
						} );
					} );
				} );
			} ).catch( function () {} ).then( function () {
				syncing = null;
				if ( again ) {
					again = false;
					return sync();
				}
				return null;
			} );
			return syncing;
		}

		/**
		 * Download one file into the cache; a failure leaves it pending for
		 * the next sync.
		 *
		 * @param {Cache}  cache The cache.
		 * @param {Object} file  The file.
		 * @return {Promise<void>} Settles when it is stored or failed.
		 */
		function download( cache, file ) {
			var init = { credentials: 'omit', cache: 'no-store' };
			if ( file.entry.auth && env.device ) {
				// A panels-only file answers only the device's token (#255).
				init.headers = {};
				init.headers[ DEVICE_HEADER ] = env.device.token();
			}
			return env.fetch( file.entry.url, init ).then( function ( response ) {
				if ( ! response.ok ) {
					return null;
				}
				return checked( file, response ).then( function ( body ) {
					if ( ! body ) {
						return null;
					}
					return needsGain( file.entry ) ? gained( body ) : body;
				} ).then( function ( body ) {
					if ( ! body ) {
						return null;
					}
					return cache.put( file.key, body ).then( function () {
						stored( file );
					} );
				} );
			} ).catch( function () {} );
		}

		/**
		 * The response to store when it matches its entry, or null after
		 * counting the failure (#243). The size is read from the headers;
		 * only when they do not tell it is the body read, and a new
		 * response is made of it.
		 *
		 * @param {Object}   file     The file.
		 * @param {Response} response The download.
		 * @return {Promise<?Response>} What to store.
		 */
		function checked( file, response ) {
			var type = response.headers.get( 'Content-Type' );
			var size = declared( response.headers );
			if ( null !== size || ! kindOf( file.entry ).sized || ! ( Number( file.entry.bytes ) > 0 ) ) {
				return Promise.resolve( matches( file.entry, type, size ) ? response : refuse( file ) );
			}
			return response.blob().then( function ( blob ) {
				if ( ! matches( file.entry, type, blob.size ) ) {
					return refuse( file );
				}
				return new win.Response( blob, { status: response.status, statusText: response.statusText, headers: response.headers } );
			} );
		}

		/**
		 * Whether an entry's sound plays, so its file gets a gain (#284):
		 * music, and a video with its sound on; a muted video is never
		 * decoded.
		 *
		 * @param {Object} entry A manifest entry.
		 * @return {boolean} Whether it does, on a device that can measure.
		 */
		function needsGain( entry ) {
			return measurable && !! entry && sounds( entry );
		}

		/**
		 * The response with its measured gain, the method and the makeup
		 * gain as headers; the response as it was when the device cannot
		 * measure.
		 *
		 * @param {Response} response The file.
		 * @return {Promise<Response>} What to store.
		 */
		function gained( response ) {
			return response.blob().then( function ( blob ) {
				var read = 'function' === typeof blob.arrayBuffer ? blob.arrayBuffer() : new win.Response( blob ).arrayBuffer();
				return read.then( function ( buffer ) {
					return normal ? normal.measure( win, buffer ) : null;
				} ).then( function ( measured ) {
					var headers = new win.Headers( response.headers );
					if ( measured ) {
						headers.set( GAIN_HEADER, String( measured.gain ) );
						headers.set( METHOD_HEADER, String( normal.METHOD ) );
						if ( null === measured.makeup ) {
							headers.delete( MAKEUP_HEADER );
						} else {
							headers.set( MAKEUP_HEADER, String( measured.makeup ) );
						}
					}
					return new win.Response( blob, { status: response.status, statusText: response.statusText, headers: headers } );
				} );
			} );
		}

		/**
		 * Measure a file already in the cache and store it again with its
		 * gain, without downloading it.
		 *
		 * @param {Cache}   cache   The cache.
		 * @param {Request} request Its key.
		 * @return {Promise<void>} Settles when done or failed.
		 */
		function remeasure( cache, request ) {
			return cache.match( request ).then( function ( stored ) {
				if ( ! stored ) {
					return null;
				}
				return gained( stored ).then( function ( body ) {
					return cache.put( request, body );
				} );
			} ).catch( function () {} );
		}

		/**
		 * Route the element playing a cached file through Web Audio (#284,
		 * #301, #324). A player is routed once, and only while the audio
		 * context runs, since a suspended context would silence it. Routed,
		 * it plays through the file's gain, the compressor and a last node
		 * carrying the makeup gain times the element's level (the content
		 * volume and the crossfade), so the compressor acts on the
		 * normalised sound whatever the level; a file with no makeup gain
		 * passes the compressor at a ratio of 1, untouched, and a context
		 * that cannot make one puts the gain times the level on one node.
		 * The element stays at full volume,
		 * which is what lets the level work where the device will not set an
		 * element's volume (iOS). Not routed (a suspended context, no Web
		 * Audio, a file played from the site), the element's volume carries
		 * the level and the file plays at unity gain.
		 *
		 * @param {HTMLMediaElement} el  The element.
		 * @param {string}           url The object URL it plays.
		 */
		function amplify( el, url ) {
			var route = routeOf( el );
			if ( route ) {
				route.url = url;
				tune( route );
				return;
			}
			if ( ! Object.prototype.hasOwnProperty.call( gains, url ) ) {
				return;
			}
			var context = audioContext();
			if ( ! context ) {
				return;
			}
			if ( 'running' !== context.state ) {
				if ( 'function' === typeof context.resume ) {
					context.resume().catch( function () {} );
				}
				return;
			}
			try {
				var input = context.createMediaElementSource( el );
				var node = context.createGain();
				var squeeze = normal && 'function' === typeof normal.compressor ? normal.compressor( context ) : null;
				var pre = squeeze ? context.createGain() : null;
				var made = { el: el, input: input, pre: pre, squeeze: squeeze, node: node, url: url, level: MUSIC_VOLUME };
				if ( squeeze ) {
					input.connect( pre );
					pre.connect( squeeze );
					squeeze.connect( node );
				} else {
					input.connect( node );
				}
				node.connect( context.destination );
				routes.push( made );
				setLevel( el, MUSIC_VOLUME );
			} catch {
				// The element plays at unity gain.
			}
		}

		/**
		 * Put a route's file and level on its nodes.
		 *
		 * @param {Object} route The route.
		 */
		function tune( route ) {
			var gain = gains[ route.url ] || 1;
			if ( ! route.squeeze ) {
				route.node.gain.value = gain * route.level;
				return;
			}
			var back = Object.prototype.hasOwnProperty.call( makeups, route.url ) ? makeups[ route.url ] : null;
			route.pre.gain.value = gain;
			route.squeeze.ratio.value = null === back ? 1 : normal.COMPRESSOR.ratio;
			route.node.gain.value = ( null === back ? 1 : back ) * route.level;
		}

		/**
		 * The route of an element, or null.
		 *
		 * @param {HTMLMediaElement} el The element.
		 * @return {?Object} The route.
		 */
		function routeOf( el ) {
			return routes.filter( function ( item ) {
				return item.el === el;
			} )[ 0 ] || null;
		}

		/**
		 * Set the level an element plays at, 0–1: on its last node when it
		 * is routed, otherwise on its volume.
		 *
		 * @param {HTMLMediaElement} el    The element.
		 * @param {number}           value The level.
		 */
		function setLevel( el, value ) {
			var route = routeOf( el );
			if ( route ) {
				route.level = value;
				tune( route );
				el.volume = 1;
				return;
			}
			el.volume = value;
		}

		/**
		 * Whether the page can change an element's level: a routed element
		 * always, otherwise where the device sets a volume.
		 *
		 * @param {HTMLMediaElement} el The element.
		 * @return {boolean} Whether it can.
		 */
		function canLevel( el ) {
			return null !== routeOf( el ) || volumeSettable( el );
		}

		/**
		 * The audio context the gains play through, made on first need;
		 * null without Web Audio.
		 *
		 * @return {?AudioContext} The context.
		 */
		function audioContext() {
			if ( null === listening ) {
				var Context = win.AudioContext || win.webkitAudioContext;
				try {
					listening = 'function' === typeof Context ? new Context() : false;
				} catch {
					listening = false;
				}
			}
			return listening || null;
		}

		/**
		 * Let go of the routes of videos other than the one placed.
		 *
		 * @param {Element} keep The element placed.
		 */
		function unroute( keep ) {
			routes = routes.filter( function ( item ) {
				if ( item.el === keep || 'VIDEO' !== item.el.tagName ) {
					return true;
				}
				[ item.input, item.pre, item.squeeze, item.node ].forEach( function ( node ) {
					if ( node ) {
						node.disconnect();
					}
				} );
				return false;
			} );
		}

		function rejectKey( file ) {
			return file.key + '|' + file.entry.bytes;
		}

		/**
		 * Count a failed check; the file is set aside at REJECT_AFTER.
		 *
		 * @param {Object} file The file.
		 * @return {null} Nothing to store.
		 */
		function refuse( file ) {
			rejects[ rejectKey( file ) ] = ( rejects[ rejectKey( file ) ] || 0 ) + 1;
			tell();
			return null;
		}

		/**
		 * Whether a file is set aside until its entry changes (#243).
		 *
		 * @param {Object} file The file.
		 * @return {boolean} Whether it is.
		 */
		function rejected( file ) {
			return ( rejects[ rejectKey( file ) ] || 0 ) >= REJECT_AFTER;
		}

		/**
		 * A file is in the cache: what waited on it can play.
		 *
		 * @param {Object} file The file.
		 */
		function stored( file ) {
			delete rejects[ rejectKey( file ) ];
			cached[ file.key ] = true;
			tell();
			if ( ! shown ) {
				advance();
			}
			if ( ! track ) {
				music();
			}
		}

		/**
		 * What the device reports with its health. Without Cache Storage
		 * nothing downloads, so nothing is pending or left out.
		 *
		 * A file set aside after failed checks counts as `rejected_items`,
		 * not as pending (#243).
		 *
		 * The screen items that stopped before reaching the screen add
		 * `stalled_items` and `stall_step` (#256), and only while one is stuck.
		 *
		 * Until a sync has listed the cache the figures are left out, and the
		 * server stores them as unknown (#316): a report sent before then
		 * would read an empty cache and every file as pending.
		 *
		 * @return {{cache_bytes: number, cache_limit: number, pending_items: number, excluded_items: number, short_bytes: number, rejected_items: number, stalled_items?: number, stall_step?: string}} The figures.
		 */
		function report() {
			var bytes = 0;
			var pending = 0;
			var excluded = 0;
			var refused = 0;
			var total = 0;
			var limit = manifest ? Number( manifest.limit ) || 0 : 0;
			var fields = Object.assign( stallReport(), streamReport() );
			if ( caches && ! read ) {
				return fields;
			}
			if ( manifest && caches ) {
				files( manifest ).forEach( function ( file ) {
					total += file.entry.bytes;
					if ( ! file.fits ) {
						excluded++;
					} else if ( cached[ file.key ] ) {
						bytes += file.entry.bytes;
					} else if ( rejected( file ) ) {
						refused++;
					} else {
						pending++;
					}
				} );
			}
			return Object.assign( fields, {
				cache_bytes: bytes,
				cache_limit: limit,
				pending_items: pending,
				excluded_items: excluded,
				short_bytes: excluded && limit > 0 ? Math.max( 0, total - limit ) : 0,
				rejected_items: refused,
			} );
		}

		/**
		 * Where the media stands for the panel's glyphs (#238): whether a
		 * file that fits is still to download, the share of their bytes
		 * already in the cache, and whether a file does not fit.
		 *
		 * @return {{downloading: boolean, progress: number, full: boolean}} The state.
		 */
		function mediaState() {
			var total = 0;
			var have = 0;
			var downloading = false;
			var full = false;
			if ( manifest && caches ) {
				files( manifest ).forEach( function ( file ) {
					if ( ! file.fits ) {
						full = true;
						return;
					}
					if ( rejected( file ) ) {
						// Set aside (#243): nothing downloads until it changes.
						return;
					}
					total += file.entry.bytes;
					if ( cached[ file.key ] ) {
						have += file.entry.bytes;
					} else {
						downloading = true;
					}
				} );
			}
			return { downloading: downloading, progress: total > 0 ? have / total : 1, full: full };
		}

		/**
		 * Say the media's state when it changed.
		 */
		/**
		 * Say whether an item is on the stage, when that changed (#239).
		 *
		 * @param {boolean} value Whether one is.
		 */
		function sayPlaying( value ) {
			if ( value === onStageSaid || ! doc || 'function' !== typeof win.CustomEvent ) {
				return;
			}
			onStageSaid = value;
			doc.dispatchEvent( new win.CustomEvent( 'waitcast:playing', { detail: value } ) );
		}

		function tell() {
			var now = mediaState();
			var key = JSON.stringify( now );
			if ( key === told || ! doc || 'function' !== typeof win.CustomEvent ) {
				return;
			}
			told = key;
			doc.dispatchEvent( new win.CustomEvent( 'waitcast:media', { detail: now } ) );
		}

		/**
		 * The cards drawn on the panel (#655), by the name a kind gives in
		 * `card`: whether one can play now, and how it shows.
		 */
		var cards = {
			post: {
				// A card without an image needs neither a file nor a connection.
				plays: function () {
					return true;
				},
				show: function ( entry, seconds ) {
					post( entry, '', seconds );
				},
			},
			figures: {
				plays: function () {
					return ! offline && !! figures && figures.served > 0;
				},
				show: figuresCard,
			},
			text: {
				// A text (#475) needs neither a file nor a connection.
				plays: function () {
					return true;
				},
				show: textCard,
			},
			agenda: {
				// An agenda (#477) plays offline too, while an event is not over.
				plays: function ( entry ) {
					var clock = now();
					return agendaEvents( entry.agenda, clock.day, clock.time ).length > 0;
				},
				show: agendaCard,
			},
			countdown: {
				// It counts on the panel's clock, offline too, until its moment.
				plays: function ( entry ) {
					return !! entry.countdown && left( entry ) > 0;
				},
				// Its background is drawn once at hand; the count never waits for it.
				show: function ( entry, seconds, token ) {
					var ready = entry.url && ( caches ? cached[ keyOf( entry ) ] : ! offline && ! entry.auth );
					if ( ! ready ) {
						countdownCard( entry, seconds, '' );
						return;
					}
					source( entry ).then( function ( url ) {
						if ( ! shown || shown.token !== token ) {
							revoke( url );
							return;
						}
						countdownCard( entry, seconds, url );
					} );
				},
			},
		};

		/**
		 * Whether an entry can play now: inside its window, and a page only
		 * online, a file only once cached (or online without Cache Storage).
		 *
		 * @param {Object} entry A manifest entry.
		 * @param {string} time  `HH:MM`.
		 * @return {boolean} Whether it plays.
		 */
		function playable( entry, time ) {
			if ( ! inWindow( entry, time ) ) {
				return false;
			}
			var card = cardOf( entry );
			if ( card ) {
				return cards[ card ].plays( entry );
			}
			if ( kindOf( entry ).live || ! caches ) {
				// Without Cache Storage a file plays from its address, which a
				// panels-only file does not answer without the token.
				return ! offline && ! ( ! caches && entry.auth );
			}
			return !! cached[ keyOf( entry ) ];
		}

		/**
		 * The address a file plays from: an object URL of the cached copy,
		 * or the site's address without Cache Storage.
		 *
		 * @param {Object} entry A manifest entry.
		 * @return {Promise<string>} The address, empty when it is gone.
		 */
		function source( entry ) {
			if ( ! caches ) {
				return Promise.resolve( entry.url );
			}
			return caches.open( CACHE_NAME ).then( function ( cache ) {
				return cache.match( keyOf( entry ) );
			} ).then( function ( response ) {
				return response ? response.blob().then( function ( blob ) {
					var url = win.URL.createObjectURL( blob );
					gains[ url ] = normal ? normal.parseGain( response.headers.get( GAIN_HEADER ) ) : 1;
					makeups[ url ] = normal ? normal.parseMakeup( response.headers.get( MAKEUP_HEADER ) ) : null;
					return url;
				} ) : '';
			} ).catch( function () {
				return '';
			} );
		}

		function revoke( url ) {
			if ( url && 0 === url.indexOf( 'blob:' ) ) {
				win.URL.revokeObjectURL( url );
			}
			delete gains[ url ];
			delete makeups[ url ];
		}

		/**
		 * Whether the music may play: no call, no message, no video's sound.
		 *
		 * @return {boolean} Whether it may.
		 */
		function musicMay() {
			return ! held && ! quiet && ! voiced;
		}

		/**
		 * Give the sound to a video, or back to the music.
		 *
		 * @param {boolean} on Whether a video plays its sound.
		 */
		function voice( on ) {
			if ( on === voiced ) {
				return;
			}
			voiced = on;
			if ( on ) {
				pauseMusic();
			} else if ( musicMay() ) {
				play();
			}
			// The track's name goes with its sound (#677).
			name( track ? label( track ) : '' );
		}

		/**
		 * The video on the stage while it plays its sound.
		 *
		 * @return {?HTMLVideoElement} The video, or null.
		 */
		function voicedVideo() {
			return voiced && media ? media.querySelector( 'video.wc-panel-video' ) : null;
		}

		/**
		 * The entries that did not reach the screen and have not since
		 * (#256): how many, and the step the last one was waiting on. Each is
		 * marked once, however often it fails again.
		 *
		 * @return {{stalled_items?: number, stall_step?: string}} The fields, none when nothing is stuck.
		 */
		function stallReport() {
			var count = Object.keys( stuck ).length;
			return count > 0 ? { stalled_items: count, stall_step: lastStuck } : {};
		}

		/**
		 * Skip the item on stage when it has not reached the screen in
		 * STALL_AFTER, and mark it with the step it was waiting on (#256).
		 *
		 * @param {Object} token The show it belongs to.
		 */
		function watch( token ) {
			clear( 'watch' );
			timers.watch = win.setTimeout( function () {
				timers.watch = null;
				if ( ! shown || shown.token !== token ) {
					return;
				}
				lastStuck = reached ? reached.name : '';
				stuck[ entryKey( shown ) ] = lastStuck;
				reach( 'stalled', shown );
				advance();
			}, STALL_AFTER );
		}

		/**
		 * Start the sequence again when it has not moved for far longer than
		 * the item on stage lasts (#256): a timer a sleeping screen never ran,
		 * or an error that left nothing to move it on. The slack covers a
		 * video's end, a call holding it and the watch.
		 */
		function revive() {
			if ( ! running || ! media || ! manifest || quiet || ! reached ) {
				return;
			}
			var lasts = shown ? Math.max( 1, Number( shown.seconds ) || 1 ) * 1000 : IDLE_CHECK;
			if ( Date.now() - reached.at > lasts + VIDEO_SLACK + MUSIC_HOLD + STALL_AFTER ) {
				reach( 'revived', shown );
				advance();
			}
		}

		/**
		 * Note where the screen sequence got to (#256).
		 *
		 * @param {string} name  The step.
		 * @param {?Object} entry The entry it concerns, if any.
		 */
		function reach( name, entry ) {
			reached = { name: name, item: entry ? entry.id : null, kind: entry ? entry.kind : null, at: Date.now() };
		}

		/**
		 * Count what reached the screen, the music or the ticker (#649), as
		 * its kind counts by the manifest: a post's card by its item and
		 * post, anything else by its item.
		 *
		 * @param {Object}  entry     What is shown.
		 * @param {string}  channel   `screen`, `music` or `ticker`.
		 * @param {boolean} [resumed] It goes on after a pause.
		 */
		function counted( entry, channel, resumed ) {
			if ( ! plays || ! entry ) {
				return;
			}
			var counts = ( manifest && manifest.counts && manifest.counts[ entry.kind ] ) || 'plays';
			if ( 'run' === counts ) {
				// A run of pages is one play, and every page's time (#650).
				counts = entry.continues ? 'time' : 'plays';
			}
			plays.start( {
				kind: entry.kind,
				ref: 'post' === counts ? entry.id + ':' + ( entry.post || 0 ) : String( entry.id ),
				title: entry.title || '',
				counts: counts,
			}, channel, resumed );
		}

		function idle() {
			reach( 'idle', null );
			if ( plays ) {
				plays.stop( 'screen' );
			}
			voice( false );
			clear( 'item' );
			clear( 'watch' );
			clear( 'reload' );
			clear( 'caption' );
			clear( 'card' );
			shown = null;
			closeStream( null );
			if ( media ) {
				media.textContent = '';
				media.hidden = true;
			}
			revoke( shownUrl );
			shownUrl = '';
			onScreen = '';
			sayPlaying( false );
			headlines();
			timers.item = win.setTimeout( advance, IDLE_CHECK );
		}

		/**
		 * Show the item after the one showing, or the first that plays.
		 */
		function advance() {
			clear( 'item' );
			clear( 'drift' );
			clear( 'watch' );
			clear( 'reload' );
			clear( 'tick' );
			clear( 'caption' );
			clear( 'card' );
			if ( ! running || ! media || ! manifest || quiet ) {
				reach( ! running ? 'stopped' : ! media ? 'no-stage' : ! manifest ? 'no-manifest' : 'quiet', null );
				return;
			}
			var time = now().time;
			if ( manifest.sync ) {
				inGroup( time );
				return;
			}
			var fit = manifest.items.filter( function ( entry ) {
				return playable( entry, time );
			} );
			var all = byRule( fit, status, offline );
			picked = { time: time, items: manifest.items.length, playable: fit.length, rule: all.length };
			if ( 0 === all.length ) {
				idle();
				return;
			}
			// A PDF's pages play in a row, its turn's dot kept (#650).
			var page = nextPage( shown, all );
			if ( page ) {
				show( Object.assign( {}, page, { continues: true } ) );
				return;
			}
			var list = leads( all );
			var planned = plan( list, rounds );
			var groups = moreGroups( planned.more );
			var due = dueGroup( groups );
			if ( due ) {
				since[ due.id ] = 0;
				var entries = due.entries;
				var after = entries.findIndex( function ( entry ) {
					return entryKey( entry ) === lastMore[ due.id ];
				} );
				var pick = entries[ ( after + 1 ) % entries.length ];
				lastMore[ due.id ] = entryKey( pick );
				rotation = { index: planned.base.length + groups.indexOf( due ), count: planned.base.length + groups.length };
				show( pick );
				return;
			}
			var base = planned.base;
			var chosen;
			var index;
			if ( 'random' === manifest.order ) {
				var complete = round.length > 0 && base.every( function ( entry ) {
					return round.indexOf( entryKey( entry ) ) >= 0;
				} );
				var drawRound = round;
				if ( complete ) {
					// A new round: draw() starts it, never with the entry that closed the last.
					rounds++;
					base = plan( list, rounds ).base;
					drawRound = base.map( entryKey );
				}
				var drawn = draw( base, drawRound, lastBase, random );
				round = drawn.round;
				chosen = drawn.entry;
				index = drawn.index;
			} else {
				round = [];
				// A posts item is one entry per post, which share the item's id.
				var at = lastBase ? base.findIndex( function ( entry ) {
					return entryKey( entry ) === entryKey( lastBase );
				} ) : -1;
				index = at + 1;
				if ( index >= base.length ) {
					rounds++;
					base = plan( list, rounds ).base;
					index = 0;
				}
				chosen = base[ index ];
			}
			groups.forEach( function ( group ) {
				since[ group.id ] = ( since[ group.id ] || 0 ) + 1;
			} );
			lastBase = chosen;
			rotation = { index: index, count: base.length + groups.length };
			show( chosen );
		}

		/**
		 * A sync group's turn (#651): the slot the group's clock is at, the
		 * same on every member, held for what is left of it. The list is
		 * made without the cache, so a member still downloading counts the
		 * slots the others play; it shows the next slot it has ready for
		 * the rest of the turn instead, and the sequence stays the group's.
		 *
		 * @param {string} time `HH:MM` on the site's clock.
		 */
		function inGroup( time ) {
			var sync = manifest.sync;
			var all = byRule( manifest.items.filter( function ( entry ) {
				if ( ! inWindow( entry, time ) ) {
					return false;
				}
				var card = cardOf( entry );
				return card ? cards[ card ].plays( entry ) : true;
			} ), status, offline );
			var at = siteNow();
			var slot = timeline( all, at, { order: manifest.order, seed: sync.group, mode: sync.mode, index: sync.index, count: sync.count, length: slotLength } );
			picked = { time: time, items: manifest.items.length, playable: all.length, rule: all.length };
			if ( ! slot ) {
				idle();
				return;
			}
			var left = slot.end - at;
			if ( shown && shown.sync && shown.sync.start === slot.start && shown.sync.key === entryKey( slot.entry ) ) {
				// What is on screen ended early: it holds until the slot ends.
				timers.item = win.setTimeout( advance, left );
				return;
			}
			var entry = null;
			for ( var i = 0; i < slot.slots.length && ! entry; i++ ) {
				var next = slot.slots[ ( slot.position + i ) % slot.slots.length ].entry;
				if ( playable( next, time ) ) {
					entry = next;
				}
			}
			if ( ! entry ) {
				idle();
				return;
			}
			var own = entry === slot.entry;
			rotation = { index: slot.run, count: slot.runs };
			show( Object.assign( {}, entry, {
				seconds: left / 1000,
				continues: !! slot.continues && own,
				sync: { start: slot.start, end: slot.end, key: entryKey( slot.entry ), elapsed: own ? at - slot.start : 0 },
			} ) );
		}

		/**
		 * How long a slot of a sync group lasts (#651): the item's seconds,
		 * and a video's opening card before them.
		 *
		 * @param {Object} entry A manifest entry.
		 * @return {number} Milliseconds.
		 */
		function slotLength( entry ) {
			var seconds = Math.max( 1, Number( entry.seconds ) || 1 ) * 1000;
			var opening = 'video' === kindOf( entry ).element && entry.caption && 'card' === entry.caption.show && ( entry.caption.title || entry.caption.text );
			return seconds + ( opening ? VIDEO_CARD_FOR : 0 );
		}

		/**
		 * The more-often items (#198), one group per item, in list order: a
		 * posts item is one entry per post.
		 *
		 * @param {Object[]} more The more-often entries.
		 * @return {Array<{id: number, every: number, entries: Object[]}>} The groups.
		 */
		function moreGroups( more ) {
			var groups = [];
			more.forEach( function ( entry ) {
				var group = groups.find( function ( item ) {
					return item.id === entry.id;
				} );
				if ( ! group ) {
					group = { id: entry.id, every: frequencyOf( entry ).every, entries: [] };
					groups.push( group );
				}
				group.entries.push( entry );
			} );
			return groups;
		}

		/**
		 * The more-often item whose turn it is (#198): the one longest past
		 * its N other entries, never the one on screen.
		 *
		 * @param {Array} groups From {@link moreGroups}.
		 * @return {Object|null} The group, or null.
		 */
		function dueGroup( groups ) {
			var due = null;
			groups.forEach( function ( group ) {
				var over = ( since[ group.id ] || 0 ) - group.every;
				if ( over < 0 || ( shown && shown.id === group.id ) ) {
					return;
				}
				if ( ! due || over > ( since[ due.id ] || 0 ) - due.every ) {
					due = group;
				}
			} );
			return due;
		}

		/**
		 * Put an entry on the stage and time its end.
		 *
		 * @param {Object} entry A manifest entry.
		 */
		function show( entry ) {
			var seconds = Math.max( 1, Number( entry.seconds ) || 1 ) * 1000;
			var token = {};
			shown = Object.assign( {}, entry, { token: token } );
			reach( 'show', entry );
			watch( token );
			sayPlaying( true );
			// The music pauses for a video with sound and goes on after it.
			voice( sounds( entry ) );
			var kind = kindOf( entry );
			if ( entry.stream ) {
				showStream( entry, seconds );
				return;
			}
			if ( kind.live ) {
				var still = onStage( entry, 'iframe.wc-panel-page' );
				if ( still ) {
					remark();
					reloadEvery( still, entry );
					timers.item = win.setTimeout( advance, seconds );
					return;
				}
				var frame = doc.createElement( 'iframe' );
				frame.className = 'wc-panel-page';
				frame.src = entry.url;
				// An embed's player may refuse to play without knowing the site
				// it is on (YouTube does), so it gets the site's origin and no
				// more; a page gets nothing (#150).
				frame.setAttribute( 'referrerpolicy', entry.embed ? 'strict-origin' : 'no-referrer' );
				if ( entry.embed ) {
					frame.setAttribute( 'allow', 'autoplay; encrypted-media; picture-in-picture' );
				}
				// A page of this site framed with allow-same-origin could reach
				// the panel's own storage, so it runs in an origin of its own (#94).
				frame.setAttribute( 'sandbox', entry.same ? 'allow-scripts allow-forms' : 'allow-scripts allow-same-origin allow-forms' );
				frame.setAttribute( 'tabindex', '-1' );
				place( frame, '' );
				onScreen = screenKey( entry );
				reloadEvery( frame, entry );
				timers.item = win.setTimeout( advance, seconds );
				return;
			}
			var card = cardOf( entry );
			if ( card ) {
				cards[ card ].show( entry, seconds, token );
				return;
			}
			if ( 'img' === kind.element && onStage( entry, 'img.wc-panel-image' ) ) {
				remark();
				timers.item = win.setTimeout( advance, seconds );
				return;
			}
			if ( 'video' === kind.element ) {
				var playing = onStage( entry, 'video.wc-panel-video' );
				if ( playing ) {
					remark();
					playing.currentTime = 0;
					var opening = videoText( playing, entry );
					subtitles( playing, entry );
					if ( true !== entry.sound && ! opening ) {
						var again = playing.play();
						if ( again && 'function' === typeof again.catch ) {
							again.catch( function () {} );
						}
					}
					startVideo( playing, entry, seconds, token, opening );
					return;
				}
			}
			reach( 'source', entry );
			source( entry ).then( function ( url ) {
				if ( ! shown || shown.token !== token ) {
					revoke( url );
					return;
				}
				reach( url ? 'sourced' : 'no-source', entry );
				if ( url && 'card' === kind.element ) {
					post( entry, url, seconds );
					return;
				}
				if ( ! url ) {
					// Gone from the cache since the list was made.
					delete cached[ keyOf( entry ) ];
					advance();
					return;
				}
				if ( 'video' === kind.element ) {
					var video = doc.createElement( 'video' );
					var sound = true === entry.sound;
					// An opening card holds the first frame still (#473).
					var card = !! ( entry.caption && 'card' === entry.caption.show && ( entry.caption.title || entry.caption.text ) );
					video.className = 'cover' === entry.fit ? 'wc-panel-video is-cover' : 'wc-panel-video';
					video.muted = ! sound;
					video.volume = MUSIC_VOLUME;
					video.autoplay = ! sound && ! card;
					video.playsInline = true;
					if ( ! sound ) {
						video.setAttribute( 'muted', '' );
					}
					video.setAttribute( 'playsinline', '' );
					video.preload = 'auto';
					video.addEventListener( 'ended', advance );
					video.addEventListener( 'error', advance );
					video.src = url;
					if ( sound ) {
						amplify( video, url );
					}
					// The old item stays until the new video has its first
					// frame, or for VIDEO_WAIT at most.
					reach( 'first-frame', entry );
					firstFrame( video ).then( function () {
						if ( ! shown || shown.token !== token ) {
							revoke( url );
							return;
						}
						place( video, url );
						backdrop( video, entry );
						onScreen = screenKey( entry );
						var lead = videoText( video, entry );
						subtitles( video, entry );
						startVideo( video, entry, seconds, token, lead );
					} );
					return;
				}
				var img = doc.createElement( 'img' );
				img.className = 'cover' === entry.fit ? 'wc-panel-image is-cover' : 'wc-panel-image';
				img.alt = '';
				img.src = url;
				// The old image stays until the new one can be drawn, so a
				// change never passes through an empty frame.
				reach( 'decode', entry );
				decoded( img ).then( function () {
					if ( ! shown || shown.token !== token ) {
						revoke( url );
						return;
					}
					place( img, url );
					onScreen = screenKey( entry );
					var text = caption( entry.caption );
					if ( text ) {
						media.insertBefore( text, img.nextSibling );
						inset();
					}
					timers.item = win.setTimeout( advance, seconds );
				} );
			} );
		}

		/**
		 * Play an online video (#652). It ends with the video, or at the
		 * item's seconds at most; a stream, an item shown for its time and
		 * a sync group's slot play it again until then. One that would not
		 * play is counted and the next item shows at once.
		 *
		 * @param {Object} entry   The entry, with `stream`.
		 * @param {number} seconds Its milliseconds at most.
		 */
		function showStream( entry, seconds ) {
			if ( ! streams ) {
				timers.item = win.setTimeout( advance, 0 );
				return;
			}
			var still = stream && onStage( entry, '.wc-panel-stream' );
			if ( still && still === stream.element ) {
				remark();
				if ( stream.ended ) {
					stream.restart();
				} else {
					stream.play();
				}
				timers.item = win.setTimeout( advance, seconds );
				return;
			}
			// The player's word counts while it is the one on the stage,
			// however many turns kept it there.
			var current = function () {
				return stream === made && !! shown;
			};
			var made = streams.open( entry, {
				window: win,
				document: doc,
				hls: config.hls || '',
				loop: 'video' !== entry.stream.ends || true === entry.stream.live || !! entry.sync,
				onStart: function () {
					if ( current() && true === entry.sound && ! held && ! quiet ) {
						made.mute( false );
					}
				},
				onEnd: function () {
					if ( current() ) {
						advance();
					}
				},
				onFail: function () {
					if ( ! current() ) {
						return;
					}
					streamFails.push( siteNow() );
					reach( 'stream-failed', entry );
					advance();
				},
			} );
			stream = made;
			place( made.element, '' );
			onScreen = screenKey( entry );
			timers.item = win.setTimeout( advance, seconds );
		}

		/**
		 * Let go of the online video on the stage, if any.
		 *
		 * @param {?Element} keep The element that stays, if it is the video's.
		 */
		function closeStream( keep ) {
			if ( stream && stream.element !== keep ) {
				stream.close();
				stream = null;
			}
		}

		/**
		 * The online videos that would not play in the last hour (#652),
		 * with the seconds since the last, for the health report; none
		 * while there were none, as the stalled items.
		 *
		 * @return {{stream_failures?: number, stream_failure_ago?: number}} The fields.
		 */
		function streamReport() {
			var at = siteNow();
			streamFails = streamFails.filter( function ( when ) {
				return at - when < STREAM_FAILED_FOR;
			} );
			if ( ! streamFails.length ) {
				return {};
			}
			return {
				stream_failures: streamFails.length,
				stream_failure_ago: Math.max( 0, Math.round( ( at - streamFails[ streamFails.length - 1 ] ) / 1000 ) ),
			};
		}

		/**
		 * What tells one item on screen from another of its kind: an image
		 * by its file, fit and caption, a video by its file and sound, a
		 * page by its address and how it is framed.
		 *
		 * @param {Object} entry A manifest entry.
		 * @return {string} The key.
		 */
		function screenKey( entry ) {
			var kind = kindOf( entry );
			if ( kind.live ) {
				return [ entry.kind, entry.url, entry.reload || 0, !! entry.embed, !! entry.same ].join( '|' );
			}
			var key = entry.kind + '|' + keyOf( entry );
			if ( 'entry' === kind.sound ) {
				return key + '|' + ( true === entry.sound ) + '|' + ( entry.fit || '' ) + '|' + JSON.stringify( entry.caption || null ) + '|' + JSON.stringify( entry.subtitles || null );
			}
			return key + '|' + ( entry.fit || '' ) + '|' + JSON.stringify( entry.caption || null );
		}

		/**
		 * The element on screen when the next turn is the same item.
		 *
		 * @param {Object} entry    A manifest entry.
		 * @param {string} selector The element the item draws.
		 * @return {?Element} The element to keep, or null.
		 */
		function onStage( entry, selector ) {
			var el = media.querySelector( selector );
			if ( ! onScreen || onScreen !== screenKey( entry ) || ! el || el.parentNode !== media ) {
				return null;
			}
			return el;
		}

		/**
		 * Draw the dots again on an item kept on screen.
		 */
		function remark() {
			var old = media.querySelector( '.wc-content-dots' );
			if ( old ) {
				old.remove();
			}
			mark();
			settled();
		}

		// The subtitle drawing on the video on screen (#474), let go when the
		// next video takes the screen.
		var subtitleDraw = null;

		// The entry last placed, so the same one placed again is no change.
		var lastPlaced = null;

		/**
		 * The item on stage reached the screen: the watch ends, and a mark it
		 * left while stuck goes.
		 */
		function settled() {
			clear( 'watch' );
			if ( shown ) {
				delete stuck[ entryKey( shown ) ];
			}
			headlines();
			reach( 'placed', shown );
			// It reached the screen: a play counts now, and again when the same
			// thing is placed again (#649).
			counted( shown, 'screen' );
			// The panel steps its burn-in orbit on a change the eye expects
			// (#276): another item, never the same one placed again.
			var placed = shown ? entryKey( shown ) : null;
			if ( placed === lastPlaced ) {
				return;
			}
			lastPlaced = placed;
			if ( 'function' === typeof win.CustomEvent ) {
				doc.dispatchEvent( new win.CustomEvent( 'waitcast:shown' ) );
			}
		}

		/**
		 * Load a page again every so often while it shows.
		 *
		 * @param {HTMLIFrameElement} frame The page's frame.
		 * @param {Object}            entry The page's entry.
		 */
		function reloadEvery( frame, entry ) {
			if ( entry.reload > 0 ) {
				timers.reload = win.setInterval( function () {
					frame.src = entry.url;
				}, entry.reload * 1000 );
			}
		}

		/**
		 * A card from its template, imported into the page's document: a
		 * clone of the template's content stays in the template's inert
		 * document, where an image never loads and `decode()` never settles,
		 * so every image card stalled until the watchdog skipped it (#256).
		 *
		 * @param {HTMLTemplateElement} template The card's template.
		 * @return {Element} The card.
		 */
		function fromTemplate( template ) {
			return doc.importNode( template.content.firstElementChild, true );
		}

		/**
		 * Wait until an image can be drawn; a browser without `decode()`, or
		 * one that fails, goes on at once.
		 *
		 * @param {HTMLImageElement} img The image.
		 * @return {Promise} Settles when it may be placed.
		 */
		function decoded( img ) {
			if ( 'function' !== typeof img.decode ) {
				return Promise.resolve();
			}
			return img.decode().catch( function () {} );
		}

		/**
		 * Wait until a video has its first frame, or fails, or VIDEO_WAIT
		 * passes; with nothing on screen to keep, there is no wait.
		 *
		 * @param {HTMLVideoElement} video The video.
		 * @return {Promise} Settles when it may be placed.
		 */
		function firstFrame( video ) {
			if ( video.readyState >= 2 || media.hidden || ! media.firstElementChild ) {
				return Promise.resolve();
			}
			return new Promise( function ( resolve ) {
				var timer = win.setTimeout( resolve, VIDEO_WAIT );
				var done = function () {
					win.clearTimeout( timer );
					resolve();
				};
				video.addEventListener( 'loadeddata', done, { once: true } );
				video.addEventListener( 'error', done, { once: true } );
			} );
		}

		/**
		 * Whether the device asks for a still screen or draws in forced
		 * colours, where a video plays whole with bars (#494).
		 *
		 * @return {boolean} Whether to leave the blurred copy out.
		 */
		function calm() {
			if ( 'function' !== typeof win.matchMedia ) {
				return false;
			}
			return win.matchMedia( '(prefers-reduced-motion: reduce)' ).matches || win.matchMedia( '(forced-colors: active)' ).matches;
		}

		/**
		 * Lay a video's shape over the stage: the room its picture leaves
		 * at the sides and at the top and bottom when it plays whole, which
		 * its text and subtitles keep inside (#494); none when it is cropped.
		 *
		 * @param {HTMLVideoElement} video The video on screen.
		 * @param {Object}           entry The video's entry.
		 * @return {?{x: number, y: number}} The room in pixels, or null while unknown.
		 */
		function videoArea( video, entry ) {
			var width = Number( video.videoWidth ) || 0;
			var height = Number( video.videoHeight ) || 0;
			var stageWidth = media.clientWidth || 0;
			var stageHeight = media.clientHeight || 0;
			if ( 'cover' === entry.fit || ! width || ! height || ! stageWidth || ! stageHeight ) {
				return null;
			}
			var scale = Math.min( stageWidth / width, stageHeight / height );
			return {
				x: Math.max( 0, Math.round( ( stageWidth - ( width * scale ) ) / 2 ) ),
				y: Math.max( 0, Math.round( ( stageHeight - ( height * scale ) ) / 2 ) ),
			};
		}

		/**
		 * Keep a video's text and subtitles on its picture, and lay a muted
		 * blurred copy of it behind, filling the stage, when it plays with
		 * a blurred background (#494). The copy follows the video's start,
		 * pause and time, and is left out when the video already has the
		 * stage's shape, on a still screen and in forced colours. The light
		 * blurred background draws the video's frame instead (#496).
		 *
		 * @param {HTMLVideoElement} video The video on screen.
		 * @param {Object}           entry The video's entry.
		 * @return {?Element} The copy, or null for none.
		 */
		function backdrop( video, entry ) {
			var shape = function () {
				var area = videoArea( video, entry );
				media.style.setProperty( '--wc-video-x', ( area ? area.x : 0 ) + 'px' );
				media.style.setProperty( '--wc-video-y', ( area ? area.y : 0 ) + 'px' );
				return area;
			};
			// The stage's shape already, within BLUR_MATCH: no room to fill.
			var fits = function ( area ) {
				return !! area && ( area.x * 2 ) / media.clientWidth <= BLUR_MATCH && ( area.y * 2 ) / media.clientHeight <= BLUR_MATCH;
			};
			var copy = null;
			var area = shape();
			if ( video.readyState < 1 ) {
				video.addEventListener( 'loadedmetadata', function () {
					if ( fits( shape() ) && copy ) {
						copy.remove();
						copy.removeAttribute( 'src' );
						copy = null;
					}
				}, { once: true } );
			}
			if ( ( 'blur' !== entry.fit && 'frame' !== entry.fit ) || calm() || fits( area ) ) {
				return null;
			}
			if ( 'frame' === entry.fit ) {
				copy = frameBackdrop( video );
				return copy;
			}
			copy = doc.createElement( 'video' );
			copy.className = 'wc-panel-backdrop';
			copy.setAttribute( 'aria-hidden', 'true' );
			copy.muted = true;
			copy.setAttribute( 'muted', '' );
			copy.playsInline = true;
			copy.setAttribute( 'playsinline', '' );
			copy.preload = 'auto';
			copy.src = video.currentSrc || video.src;
			var follow = function () {
				var at = Number( video.currentTime ) || 0;
				if ( copy && Math.abs( ( Number( copy.currentTime ) || 0 ) - at ) > BLUR_DRIFT ) {
					copy.currentTime = at;
				}
			};
			var play = function () {
				follow();
				var started = copy ? copy.play() : null;
				if ( started && 'function' === typeof started.catch ) {
					started.catch( function () {} );
				}
			};
			var pause = function () {
				if ( copy ) {
					copy.pause();
				}
				follow();
			};
			video.addEventListener( 'play', play );
			video.addEventListener( 'pause', pause );
			video.addEventListener( 'ended', pause );
			video.addEventListener( 'seeked', follow );
			video.addEventListener( 'timeupdate', follow );
			media.insertBefore( copy, video );
			if ( video.paused ) {
				follow();
			} else {
				play();
			}
			return copy;
		}

		/**
		 * Lay a video's frame behind it, blurred, in a small canvas that
		 * fills the stage (#496): drawn about once a second while it plays,
		 * and again when it seeks or pauses, so the panel decodes the video
		 * once. The drawing stops when the item leaves the stage.
		 *
		 * @param {HTMLVideoElement} video The video on screen.
		 * @return {?HTMLCanvasElement} The canvas, or null where the browser draws none.
		 */
		function frameBackdrop( video ) {
			var canvas = doc.createElement( 'canvas' );
			var context = 'function' === typeof canvas.getContext ? canvas.getContext( '2d' ) : null;
			if ( ! context ) {
				return null;
			}
			canvas.className = 'wc-panel-backdrop';
			canvas.setAttribute( 'aria-hidden', 'true' );
			var draw = function () {
				var width = Number( video.videoWidth ) || 0;
				var height = Number( video.videoHeight ) || 0;
				if ( video.readyState < 2 || ! width || ! height ) {
					return;
				}
				var tall = Math.max( 1, Math.round( FRAME_WIDTH * height / width ) );
				if ( canvas.width !== FRAME_WIDTH || canvas.height !== tall ) {
					canvas.width = FRAME_WIDTH;
					canvas.height = tall;
				}
				try {
					context.drawImage( video, 0, 0, canvas.width, canvas.height );
				} catch {
					// A frame the browser will not hand over leaves the last one.
				}
			};
			video.addEventListener( 'loadeddata', draw );
			video.addEventListener( 'seeked', draw );
			video.addEventListener( 'pause', draw );
			media.insertBefore( canvas, video );
			clear( 'frame' );
			// A paused video keeps the frame its pause drew.
			timers.frame = win.setInterval( function () {
				// Gone from the stage: the item has left it.
				if ( canvas.parentNode !== media ) {
					clear( 'frame' );
				} else if ( ! video.paused ) {
					draw();
				}
			}, FRAME_EVERY );
			draw();
			return canvas;
		}

		/**
		 * Give a video on screen its time, and start the one with sound; a
		 * muted one starts by itself.
		 *
		 * @param {HTMLVideoElement} video   The video.
		 * @param {Object}           entry   The video's entry.
		 * @param {number}           seconds Its time, in milliseconds.
		 * @param {Object}           token   The show it belongs to.
		 * @param {number}           [lead]  How long its opening card holds first, in milliseconds.
		 */
		function startVideo( video, entry, seconds, token, lead ) {
			lead = lead || 0;
			if ( entry.sync ) {
				// A sync slot's time already holds the card, and a member
				// that comes in late starts where the group is (#651).
				var behind = entry.sync.elapsed;
				var card = lead;
				lead = Math.max( 0, card - behind );
				seconds = Math.max( 0, seconds - lead );
				videoEnds = Date.now() + lead + seconds;
				timers.item = win.setTimeout( advance, lead + seconds );
				keepInStep( video, entry, card, token );
				if ( ! lead && card ) {
					var gone = media.querySelector( '.wc-panel-caption.is-opening' );
					if ( gone ) {
						gone.remove();
					}
				}
				if ( behind > card ) {
					video.currentTime = ( behind - card ) / 1000;
				}
				if ( ! lead && card && true !== entry.sound ) {
					var going = video.play();
					if ( going && 'function' === typeof going.catch ) {
						going.catch( function () {} );
					}
				}
			} else {
				videoEnds = Date.now() + lead + seconds + VIDEO_SLACK;
				timers.item = win.setTimeout( advance, lead + seconds + VIDEO_SLACK );
			}
			if ( ! lead ) {
				if ( true === entry.sound ) {
					speakVideo( video, token );
				}
				return;
			}
			// The opening card goes, and the video starts where it stands;
			// a call holding a voiced one starts it on release (#473).
			timers.card = win.setTimeout( function () {
				timers.card = null;
				if ( ! shown || shown.token !== token || quiet ) {
					return;
				}
				var opening = media.querySelector( '.wc-panel-caption.is-opening' );
				if ( opening ) {
					opening.remove();
				}
				if ( true === entry.sound ) {
					if ( ! held ) {
						speakVideo( video, token );
					}
					return;
				}
				var started = video.play();
				if ( started && 'function' === typeof started.catch ) {
					started.catch( function () {} );
				}
			}, lead );
		}

		/**
		 * Keep a sync member's video on the group's time (#651): every
		 * SYNC_CHECK, a video playing more than SYNC_DRIFT off the time the
		 * group's clock gives is moved to it.
		 *
		 * @param {HTMLVideoElement} video The video.
		 * @param {Object}           entry The video's entry, with `sync`.
		 * @param {number}           card  The opening card's milliseconds.
		 * @param {Object}           token The show it belongs to.
		 */
		function keepInStep( video, entry, card, token ) {
			clear( 'drift' );
			timers.drift = win.setInterval( function () {
				if ( ! shown || shown.token !== token ) {
					clear( 'drift' );
					return;
				}
				if ( video.paused ) {
					return;
				}
				var due = ( siteNow() - entry.sync.start - card ) / 1000;
				if ( due > 0 && Math.abs( video.currentTime - due ) * 1000 > SYNC_DRIFT ) {
					video.currentTime = due;
				}
			}, SYNC_CHECK );
		}

		/**
		 * Lay a video's text over it (#473): at the bottom for its first
		 * seconds, for the whole video, or as an opening card over the still
		 * first frame, whose time comes before the video's own.
		 *
		 * @param {HTMLVideoElement} video The video on screen.
		 * @param {Object}           entry The video's entry.
		 * @return {number} How long the opening card holds, 0 for none.
		 */
		/**
		 * Draw a video's subtitles (#474) from the cues its entry carries,
		 * one at a time, at the bottom, or at the top while a lower third is
		 * on screen; none under an opening card, and none with "only without
		 * sound" when the video plays its sound.
		 *
		 * @param {HTMLVideoElement} video The video on screen.
		 * @param {Object}           entry The video's entry.
		 */
		function subtitles( video, entry ) {
			var old = media.querySelector( '.wc-panel-subtitle' );
			if ( old ) {
				old.remove();
			}
			if ( subtitleDraw ) {
				subtitleDraw.video.removeEventListener( 'timeupdate', subtitleDraw.draw );
				subtitleDraw.video.removeEventListener( 'seeked', subtitleDraw.draw );
				subtitleDraw = null;
			}
			var data = entry.subtitles;
			var cues = data && Array.isArray( data.cues ) ? data.cues : [];
			// "Only without sound" follows the item's setting (#474).
			if ( ! cues.length || ( 'muted' === data.when && true === entry.sound ) ) {
				return;
			}
			var box = doc.createElement( 'div' );
			box.className = 'wc-panel-subtitle' + ( 'yellow' === data.color ? ' is-yellow' : '' ) + ( 'large' === data.size ? ' is-large' : '' );
			box.hidden = true;
			var line = doc.createElement( 'p' );
			line.className = 'wc-panel-subtitle-text';
			box.appendChild( line );
			media.appendChild( box );
			var current = -1;
			var draw = function () {
				var at = Number( video.currentTime ) || 0;
				var third = media.querySelector( '.wc-panel-caption' );
				var opening = !! third && third.classList.contains( 'is-opening' );
				// A lower third on screen pushes the subtitle to the top.
				box.classList.toggle( 'is-top', !! third && ! opening && ! third.classList.contains( 'is-gone' ) );
				var found = -1;
				for ( var i = 0; ! opening && i < cues.length; i++ ) {
					if ( at >= cues[ i ][ 0 ] && at < cues[ i ][ 1 ] ) {
						found = i;
						break;
					}
				}
				if ( found === current ) {
					return;
				}
				current = found;
				box.hidden = found < 0;
				line.textContent = found < 0 ? '' : String( cues[ found ][ 2 ] );
			};
			video.addEventListener( 'timeupdate', draw );
			video.addEventListener( 'seeked', draw );
			subtitleDraw = { video: video, draw: draw };
			draw();
		}

		function videoText( video, entry ) {
			clear( 'caption' );
			clear( 'card' );
			var old = media.querySelector( '.wc-panel-caption' );
			if ( old ) {
				old.remove();
			}
			var box = caption( entry.caption );
			if ( ! box ) {
				return 0;
			}
			var show = entry.caption.show;
			if ( 'card' === show ) {
				box.className = 'wc-panel-caption is-opening';
				video.pause();
			}
			media.insertBefore( box, video.nextSibling );
			inset();
			if ( 'card' === show ) {
				return VIDEO_CARD_FOR;
			}
			if ( 'whole' !== show ) {
				timers.caption = win.setTimeout( function () {
					timers.caption = null;
					box.classList.add( 'is-gone' );
				}, VIDEO_TEXT_FOR );
			}
			return 0;
		}

		/**
		 * Start a video with its sound; where the browser refuses sound
		 * until a touch, play it muted and give the sound back to the music.
		 *
		 * @param {HTMLVideoElement} video The video.
		 * @param {Object}           token The show it belongs to.
		 */
		function speakVideo( video, token ) {
			var started = video.play();
			if ( ! started || 'function' !== typeof started.catch ) {
				return;
			}
			started.catch( function () {
				if ( ! shown || shown.token !== token ) {
					return;
				}
				video.muted = true;
				video.setAttribute( 'muted', '' );
				var again = video.play();
				if ( again && 'function' === typeof again.catch ) {
					again.catch( function () {} );
				}
				voice( false );
			} );
		}

		/**
		 * Draw a post's card (#100) from the page's `<template
		 * data-waitcast-post>`, which holds every string: the text of each
		 * `data-wc-post` element, the code of the post's short address, a dot
		 * per post of its item, and the image when it has one. What the item
		 * does not show is removed.
		 *
		 * @param {Object} entry   The post's entry.
		 * @param {string} url     The image's address, empty for none.
		 * @param {number} seconds How long it shows, in milliseconds.
		 */
		function post( entry, url, seconds ) {
			var template = doc.querySelector( 'template[data-waitcast-post]' );
			var card = entry.card || {};
			if ( ! template ) {
				revoke( url );
				timers.item = win.setTimeout( advance, 0 );
				return;
			}
			var root = fromTemplate( template );
			function part( name ) {
				return root.querySelector( '[data-wc-post="' + name + '"]' );
			}
			function fill( name, text ) {
				var el = part( name );
				if ( ! el ) {
					return;
				}
				if ( text ) {
					el.textContent = text;
				} else {
					el.remove();
				}
			}
			fill( 'title', card.title || entry.title || '' );
			fill( 'excerpt', card.excerpt );
			fill( 'category', card.category );
			fill( 'date', card.date );
			fill( 'address', card.address );
			if ( ! card.category && ! card.date ) {
				fill( 'meta', '' );
			}
			var qr = part( 'qr' );
			var code = card.link && env.qr ? env.qr( card.link ) : null;
			if ( qr && code ) {
				qr.appendChild( code );
			} else if ( qr ) {
				qr.remove();
			}
			var marks = part( 'dots' );
			if ( marks && ! ( dots.posts && fillDots( marks ) ) ) {
				marks.remove();
			}
			var image = part( 'image' );
			var img = null;
			if ( url && image ) {
				img = doc.createElement( 'img' );
				img.alt = '';
				img.src = url;
				image.appendChild( img );
				// The text lies over the picture, on a gradient (#472).
				root.classList.toggle( 'is-overlay', 'over' === entry.style );
			} else {
				if ( image ) {
					image.remove();
				}
				root.classList.add( 'is-text' );
			}
			whenDrawn( img, url, function () {
				inset();
				place( root, url );
				timers.item = win.setTimeout( advance, seconds );
			} );
		}

		/**
		 * Run once a card's image can be drawn, so the card never replaces
		 * what is on screen with an empty space where its image goes; a card
		 * the show has moved past is dropped.
		 *
		 * @param {?HTMLImageElement} img  The card's image, or null.
		 * @param {string}            url  The image's address, empty for none.
		 * @param {Function}          then What places the card.
		 */
		function whenDrawn( img, url, then ) {
			if ( ! img ) {
				then();
				return;
			}
			var token = shown ? shown.token : null;
			reach( 'decode', shown );
			decoded( img ).then( function () {
				if ( ! shown || shown.token !== token ) {
					revoke( url );
					return;
				}
				then();
			} );
		}

		/**
		 * Draw today's figures (#186) from the page's `<template
		 * data-waitcast-figures>`, which holds every string; the entry's
		 * title replaces the default one, and the wait leaves with no mean.
		 *
		 * @param {Object} entry   The figures entry.
		 * @param {number} seconds How long it shows, in milliseconds.
		 */
		function figuresCard( entry, seconds ) {
			var template = doc.querySelector( 'template[data-waitcast-figures]' );
			if ( ! template ) {
				timers.item = win.setTimeout( advance, 0 );
				return;
			}
			var root = fromTemplate( template );
			var title = root.querySelector( '[data-wc-figures="title"]' );
			if ( title && entry.title ) {
				title.textContent = entry.title;
			}
			fillFigures( root );
			inset();
			place( root, '' );
			timers.item = win.setTimeout( advance, seconds );
		}

		/**
		 * Draw a text-only item (#475) from the page's `<template
		 * data-waitcast-text>`: its title, and its text when it has one.
		 *
		 * @param {Object} entry   The text entry.
		 * @param {number} seconds How long it shows, in milliseconds.
		 */
		function textCard( entry, seconds ) {
			var template = doc.querySelector( 'template[data-waitcast-text]' );
			if ( ! template ) {
				timers.item = win.setTimeout( advance, 0 );
				return;
			}
			var root = fromTemplate( template );
			root.querySelector( '[data-wc-text="title"]' ).textContent = entry.title || '';
			var body = root.querySelector( '[data-wc-text="text"]' );
			body.textContent = entry.text || '';
			body.hidden = ! entry.text;
			inset();
			place( root, '' );
			timers.item = win.setTimeout( advance, seconds );
		}

		/**
		 * Draw an agenda (#477) from the page's `<template
		 * data-waitcast-agenda>`: its title and subtitle, then its events
		 * grouped by day. Events that do not fit are dropped from the end, so
		 * no event shows cut; a wide strip shows the first three side by side.
		 *
		 * @param {Object} entry   The agenda entry.
		 * @param {number} seconds How long it shows, in milliseconds.
		 */
		function agendaCard( entry, seconds ) {
			var template = doc.querySelector( 'template[data-waitcast-agenda]' );
			var clock = now();
			var events = agendaEvents( entry.agenda, clock.day, clock.time );
			if ( ! template || ! events.length ) {
				timers.item = win.setTimeout( advance, 0 );
				return;
			}
			var root = fromTemplate( template );
			var label = root.getAttribute( 'data-wc-agenda-now' ) || '';
			root.querySelector( '[data-wc-agenda="title"]' ).textContent = entry.title || '';
			var sub = root.querySelector( '[data-wc-agenda="subtitle"]' );
			sub.textContent = entry.agenda.subtitle || '';
			sub.hidden = ! entry.agenda.subtitle;
			var body = root.querySelector( '[data-wc-agenda="body"]' );
			var days = entry.agenda.days || {};
			var list = null;
			var group = '';
			events.forEach( function ( event, index ) {
				if ( event.day !== group ) {
					group = event.day;
					var section = doc.createElement( 'section' );
					section.className = 'wc-agenda-group';
					var heading = doc.createElement( 'h3' );
					heading.className = 'wc-agenda-day';
					heading.textContent = days[ event.day ] || '';
					list = doc.createElement( 'ul' );
					list.className = 'wc-agenda-list';
					section.append( heading, list );
					body.appendChild( section );
				}
				list.appendChild( agendaItem( event, index, label ) );
			} );
			inset();
			place( root, '' );
			// What does not fit leaves from the end, a whole event at a time.
			var items = body.querySelectorAll( '.wc-agenda-item' );
			for ( var i = items.length - 1; i > 0 && body.scrollHeight > body.clientHeight; i-- ) {
				var parent = items[ i ].parentNode;
				items[ i ].remove();
				if ( ! parent.children.length ) {
					parent.parentNode.remove();
				}
			}
			timers.item = win.setTimeout( advance, seconds );
		}

		/**
		 * One event of an agenda (#477).
		 *
		 * @param {Object} event The event, with `now`.
		 * @param {number} index Its place among the events shown.
		 * @param {string} label The badge of an event on now.
		 * @return {Element} The item.
		 */
		function agendaItem( event, index, label ) {
			var span = function ( name, text ) {
				var el = doc.createElement( 'span' );
				el.className = name;
				el.textContent = text;
				return el;
			};
			var li = doc.createElement( 'li' );
			li.className = 'wc-agenda-item';
			li.classList.toggle( 'is-now', event.now );
			// A wide strip shows the first three only.
			li.classList.toggle( 'is-beyond', index > 2 );
			li.appendChild( span( 'wc-agenda-when', event.now ? event.strip_now : event.strip ) );
			var time = span( 'wc-agenda-time', event.time );
			if ( event.until ) {
				var until = doc.createElement( 'small' );
				until.textContent = event.until;
				until.classList.toggle( 'is-range', !! event.several );
				time.appendChild( until );
			}
			var main = doc.createElement( 'div' );
			main.className = 'wc-agenda-main';
			var what = doc.createElement( 'div' );
			what.className = 'wc-agenda-what';
			what.appendChild( span( 'wc-agenda-name', event.title ) );
			if ( event.now && label ) {
				what.appendChild( span( 'wc-agenda-now', label ) );
			}
			main.appendChild( what );
			var meta = doc.createElement( 'div' );
			meta.className = 'wc-agenda-meta';
			if ( event.space ) {
				meta.appendChild( span( 'wc-agenda-place', event.space ) );
			}
			( event.audiences || [] ).forEach( function ( audience ) {
				var chip = span( 'wc-agenda-chip', audience.name );
				// The audience's colour, a hex the site checked, on its dot.
				if ( /^#[0-9a-f]{3,8}$/i.test( audience.color || '' ) ) {
					chip.style.setProperty( '--wc-agenda-dot', audience.color );
				}
				meta.appendChild( chip );
			} );
			if ( event.more ) {
				meta.appendChild( span( 'wc-agenda-chip is-count', event.more ) );
			}
			if ( meta.children.length ) {
				main.appendChild( meta );
			}
			li.append( time, main );
			return li;
		}

		/**
		 * The seconds left to a countdown's moment, on the site's clock.
		 *
		 * @param {Object} entry A countdown entry.
		 * @return {number} Seconds, negative once it passed.
		 */
		function left( entry ) {
			return Number( entry.countdown.target ) - siteNow() / 1000;
		}

		/**
		 * Draw a countdown from its template, over its background when it has
		 * one, and count every second; it moves on at its time on screen, or
		 * when the count reaches zero.
		 *
		 * @param {Object} entry   A countdown entry.
		 * @param {number} seconds Its time on screen, in milliseconds.
		 * @param {string} url     Its background's address, empty for none.
		 */
		function countdownCard( entry, seconds, url ) {
			var template = doc.querySelector( 'template[data-waitcast-countdown]' );
			if ( ! template ) {
				revoke( url );
				timers.item = win.setTimeout( advance, 0 );
				return;
			}
			var root = fromTemplate( template );
			var image = null;
			if ( url ) {
				image = doc.createElement( 'img' );
				image.className = 'wc-countdown-image';
				image.alt = '';
				image.src = url;
				root.insertBefore( image, root.firstChild );
				root.classList.add( 'has-image' );
			}
			root.querySelector( '[data-wc-countdown="title"]' ).textContent = entry.title || '';
			var text = root.querySelector( '[data-wc-countdown="text"]' );
			text.textContent = entry.countdown.text || '';
			text.hidden = ! entry.countdown.text;
			var parts = root.querySelector( '[data-wc-countdown="parts"]' );
			var tick = function () {
				var rest = left( entry );
				if ( rest <= 0 ) {
					advance();
					return;
				}
				fillCountdown( parts, countdownParts( Math.ceil( rest ), entry.countdown.show ) );
			};
			whenDrawn( image, url, function () {
				var at = shown;
				tick();
				// A count already over moved the show on.
				if ( shown !== at ) {
					revoke( url );
					return;
				}
				inset();
				place( root, url );
				timers.tick = win.setInterval( tick, 1000 );
				timers.item = win.setTimeout( advance, seconds );
			} );
		}

		/**
		 * Write a countdown's parts: each a number and its unit's name, one or
		 * many, from the list's own attributes; every part after the first
		 * keeps two digits.
		 *
		 * @param {Element} list  The parts list.
		 * @param {Array}   parts From {@link countdownParts}.
		 */
		function fillCountdown( list, parts ) {
			list.replaceChildren.apply( list, parts.map( function ( part, index ) {
				var li = doc.createElement( 'li' );
				li.className = 'wc-countdown-part';
				var number = doc.createElement( 'strong' );
				number.className = 'wc-countdown-number';
				number.textContent = index > 0 && part.value < 10 ? '0' + part.value : String( part.value );
				var unit = doc.createElement( 'span' );
				unit.className = 'wc-countdown-unit';
				unit.textContent = list.getAttribute( 'data-unit-' + part.unit + ( 1 === part.value ? '' : 's' ) ) || '';
				li.appendChild( number );
				li.appendChild( unit );
				return li;
			} ) );
		}

		/**
		 * Put the last numbers in a figures card.
		 *
		 * @param {Element} root The card.
		 */
		function fillFigures( root ) {
			var served = root.querySelector( '[data-wc-figures="served"]' );
			var wait = root.querySelector( '[data-wc-figures="wait"]' );
			var block = root.querySelector( '[data-wc-figures="wait-block"]' );
			if ( served ) {
				served.textContent = String( figures ? figures.served : 0 );
			}
			var minutes = figures && null !== figures.wait && undefined !== figures.wait ? figures.wait : null;
			if ( wait ) {
				wait.textContent = null === minutes ? '' : String( minutes );
			}
			if ( block ) {
				block.hidden = null === minutes;
			}
		}

		/**
		 * Take the numbers the board brought, and redraw a figures card on
		 * screen with them.
		 *
		 * @param {?Object} value `{ served, wait }`, or null.
		 */
		function setFigures( value ) {
			figures = value && 'object' === typeof value ? { served: Number( value.served ) || 0, wait: null === value.wait || undefined === value.wait ? null : Number( value.wait ) } : null;
			if ( shown && 'figures' === cardOf( shown ) && media && media.firstElementChild ) {
				fillFigures( media.firstElementChild );
			}
		}

		/**
		 * The text an image carries over it (#176), as text, never markup;
		 * null without any.
		 *
		 * @param {?Object} data The entry's caption: title, text and place.
		 * @return {?Element} The caption.
		 */
		function caption( data ) {
			if ( ! data || ( ! data.title && ! data.text ) ) {
				return null;
			}
			var box = doc.createElement( 'div' );
			var place = -1 !== [ 'top', 'middle', 'bottom' ].indexOf( data.place ) ? data.place : 'bottom';
			box.className = 'wc-panel-caption is-' + place + ( 'fade' === data.ground ? ' is-fade' : '' );
			[ [ 'title', 'wc-panel-caption-title' ], [ 'text', 'wc-panel-caption-text' ] ].forEach( function ( part ) {
				if ( data[ part[ 0 ] ] ) {
					var line = doc.createElement( 'p' );
					line.className = part[ 1 ];
					line.textContent = String( data[ part[ 0 ] ] );
					box.appendChild( line );
				}
			} );
			return box;
		}

		/**
		 * Keep a card clear of what a layout lays over the media: in layout
		 * C the head and the band cover its top and bottom.
		 */
		function inset() {
			var layout = media.closest ? media.closest( '.wc-panel-c' ) : null;
			var head = layout ? layout.querySelector( '.wc-panel-head' ) : null;
			var band = layout ? layout.querySelector( '.wc-panel-band' ) : null;
			media.style.setProperty( '--wc-post-top', ( head ? head.offsetHeight : 0 ) + 'px' );
			media.style.setProperty( '--wc-post-bottom', ( band ? band.offsetHeight : 0 ) + 'px' );
		}

		/**
		 * The headlines ticker under the stage (#476), while something other
		 * than a post's card is on the stage; layout C lifts it above its
		 * band. Which ticker runs changes only at the end of a pass (#675),
		 * whatever the stage does meanwhile, so a scroll is never cut: this
		 * builds the strip when it is empty and hides it at once when the
		 * stage has no room, and `passed()` does the rest. Between passes
		 * only how long ago each headline was published moves on.
		 */
		function headlines() {
			var stage = media ? media.parentNode : null;
			var bar = stage && stage.querySelector ? stage.querySelector( '[data-waitcast-ticker]' ) : null;
			if ( ! bar ) {
				return;
			}
			if ( ! running || ! manifest || media.hidden || ! shown || kindOf( shown ).whole ) {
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
			if ( ! manifest || ! Array.isArray( manifest.tickers ) || ! shown ) {
				return [];
			}
			var time = now().time;
			return byRule( manifest.tickers.filter( function ( entry ) {
				if ( ! inWindow( entry, time ) || ! Array.isArray( entry.headlines ) || 0 === entry.headlines.length ) {
					return false;
				}
				var under = entry.under;
				if ( ! under ) {
					return true;
				}
				var kinds = Array.isArray( under.kinds ) ? under.kinds : [];
				var items = Array.isArray( under.items ) ? under.items : [];
				return -1 !== kinds.indexOf( shown.kind ) || -1 !== items.indexOf( shown.id );
			} ), status, offline );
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
				var order = manifest.tickers.map( function ( entry ) {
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
				if ( tickerKey && plays ) {
					plays.stop( 'ticker' );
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
			counted( chosen, 'ticker' );
			var lines = chosen.headlines.map( headline );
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
			var seconds = Math.max( TICKER_MIN, Math.round( chars * TICKER_PER_CHAR ) );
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
			var seconds = Math.floor( siteNow() / 1000 );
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

		function place( el, url ) {
			closeStream( el );
			revoke( shownUrl );
			shownUrl = url;
			onScreen = '';
			unroute( el );
			media.replaceChildren( el );
			// A video's shape is laid again by its own backdrop() (#494);
			// its drawn frame stops on the next tick (#496).
			media.style.removeProperty( '--wc-video-x' );
			media.style.removeProperty( '--wc-video-y' );
			mark();
			media.hidden = false;
			settled();
		}

		/**
		 * Add the dots to the stage, unless a post's card carries its own.
		 */
		function mark() {
			var marks = doc.createElement( 'ol' );
			marks.className = 'wc-content-dots';
			marks.setAttribute( 'aria-hidden', 'true' );
			var marked = !! ( shown && ! kindOf( shown ).whole && dots.media && fillDots( marks ) );
			if ( marked ) {
				media.appendChild( marks );
			}
			// A caption at the bottom rises above the dots (#176).
			media.classList.toggle( 'has-dots', marked );
			pageOf();
		}

		/**
		 * Say which page of its PDF is on the stage, "2 / 4" (#650), in the
		 * words the stage's template gives.
		 */
		function pageOf() {
			var old = media.querySelector( '.wc-content-page' );
			if ( old ) {
				old.remove();
			}
			var page = shown && shown.page;
			var format = media.getAttribute( 'data-waitcast-page-format' );
			if ( ! page || ! format || page.of < 2 ) {
				return;
			}
			var label = doc.createElement( 'p' );
			label.className = 'wc-content-page';
			label.textContent = format.replace( '%1$d', String( page.index ) ).replace( '%2$d', String( page.of ) );
			media.appendChild( label );
		}

		/**
		 * Fill a list with one dot per entry that plays now, the one on
		 * screen marked; with fewer than two there is nothing to follow.
		 *
		 * @param {Element} list The list.
		 * @return {boolean} Whether it holds dots.
		 */
		function fillDots( list ) {
			if ( rotation.count < 2 ) {
				return false;
			}
			for ( var i = 0; i < rotation.count; i++ ) {
				var dot = doc.createElement( 'li' );
				if ( i === rotation.index ) {
					dot.className = 'is-current';
				}
				list.appendChild( dot );
			}
			return true;
		}

		/**
		 * The music tracks that play now.
		 *
		 * @return {Array} The entries.
		 */
		function musicList() {
			var time = now().time;
			return byRule( ( ( manifest && manifest.music ) || [] ).filter( function ( entry ) {
				return playable( entry, time );
			} ), status, offline );
		}

		/**
		 * Choose the track after the one playing, without taking the turn:
		 * {@link commit} takes it when the track starts.
		 *
		 * @param {Array} list The tracks that play now.
		 * @return {Object} `{ entry, round }`.
		 */
		function choose( list ) {
			if ( 'random' === manifest.music_order ) {
				// The music shuffles by its own rounds (#194).
				return draw( list, tracks, last, random );
			}
			var at = track ? list.findIndex( function ( item ) {
				return item.id === track.id;
			} ) : -1;
			return { entry: list[ ( at + 1 ) % list.length ], round: null };
		}

		function commit( choice ) {
			if ( 'random' === manifest.music_order ) {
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
			if ( ! running || ! manifest ) {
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
					delete cached[ keyOf( entry ) ];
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
				naming.title ? entry.title : '',
				naming.artist ? entry.artist : '',
				naming.album ? entry.album : '',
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
			if ( ! playlist ) {
				return;
			}
			var slot = playlist.querySelector( '[data-waitcast-track="name"]' );
			var lead = playlist.querySelector( '[data-waitcast-track="lead"]' );
			if ( slot ) {
				slot.textContent = title;
			} else {
				playlist.textContent = title;
			}
			if ( lead ) {
				lead.hidden = ! naming.lead;
			}
			// An item playing its own sound hides the name of a track nobody
			// hears (#677); a call only holds the music, so it keeps it.
			playlist.hidden = '' === title || voiced;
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

		/**
		 * Show or hide the panel's "Tap to turn on the sound" button.
		 *
		 * @param {boolean} shown Whether it shows.
		 */
		function soundButton( shown ) {
			var el = doc.querySelector( '[data-wc-panel="sound"]' );
			if ( el ) {
				el.hidden = ! shown;
			}
		}

		function hold() {
			var video = voicedVideo();
			if ( video && ! held ) {
				// The call takes the sound: the video waits where it is (#188).
				video.pause();
				videoLeft = Math.max( 0, videoEnds - Date.now() );
				clear( 'item' );
			}
			if ( stream && voiced ) {
				// An online video goes on under the call, without its sound.
				stream.mute( true );
			}
			held = true;
			pauseMusic();
			clear( 'hold' );
			timers.hold = win.setTimeout( release, MUSIC_HOLD );
		}

		function release() {
			clear( 'hold' );
			if ( ! held ) {
				return;
			}
			held = false;
			if ( stream && voiced && stream.started && ! quiet ) {
				stream.mute( false );
			}
			var video = voicedVideo();
			if ( video && ! quiet ) {
				// A sync member's slot ends with the group's, whatever the call took (#651).
				var left = shown && shown.sync ? Math.max( 0, shown.sync.end - siteNow() ) : videoLeft;
				videoEnds = Date.now() + left;
				timers.item = win.setTimeout( advance, left );
				// Under its opening card it waits for the card (#473).
				var resumed = timers.card ? null : video.play();
				if ( resumed && 'function' === typeof resumed.catch ) {
					resumed.catch( function () {} );
				}
			}
			if ( musicMay() ) {
				play();
			}
		}

		/**
		 * Play the Sound card's content test (#321): the music and any video
		 * hold, then SAMPLE_SECONDS from the middle of the first track that
		 * can play (cached, or any where there is no cache) at `level`,
		 * through the same gain as the music; with no track, a reference
		 * tone. A track the browser refuses shows the sound button.
		 *
		 * @param {number} level The content volume to test, 0–1.
		 * @return {Promise} Settles when the test is done.
		 */
		function sample( level ) {
			var at = contentVolume( level );
			hold();
			// The test, not MUSIC_HOLD, decides when the music goes on.
			clear( 'hold' );
			var entry = ( ( manifest && manifest.music ) || [] ).filter( function ( item ) {
				return ! caches || Object.prototype.hasOwnProperty.call( cached, keyOf( item ) );
			} )[ 0 ];
			var played = entry ? source( entry ).then( function ( url ) {
				return url ? excerpt( url, at ) : reference( at );
			} ) : reference( at );
			return played.then( function () {
				release();
			} );
		}

		/**
		 * Play SAMPLE_SECONDS of a track from its middle.
		 *
		 * @param {string} url   The track's address.
		 * @param {number} level The level.
		 * @return {Promise} Settles when it stops.
		 */
		function excerpt( url, level ) {
			if ( ! sampler ) {
				sampler = new win.Audio();
				sampler.preload = 'auto';
			}
			var el = sampler;
			return new Promise( function ( resolve ) {
				var timer = null;
				var done = false;
				function end() {
					if ( done ) {
						return;
					}
					done = true;
					win.clearTimeout( timer );
					el.pause();
					revoke( url );
					resolve();
				}
				function start() {
					var length = Number( el.duration );
					if ( isFinite( length ) && length > SAMPLE_SECONDS ) {
						el.currentTime = ( length - SAMPLE_SECONDS ) / 2;
					}
					win.clearTimeout( timer );
					timer = win.setTimeout( end, SAMPLE_SECONDS * 1000 );
					var playing = el.play();
					if ( playing && 'function' === typeof playing.catch ) {
						playing.catch( function () {
							soundButton( true );
							end();
						} );
					}
				}
				el.onloadedmetadata = start;
				el.onerror = end;
				timer = win.setTimeout( end, SAMPLE_WAIT );
				el.src = url;
				amplify( el, url );
				setLevel( el, level );
			} );
		}

		/**
		 * The reference tone, for a panel with no track to sample.
		 *
		 * @param {number} level The level.
		 * @return {Promise} Settles when it ends.
		 */
		function reference( level ) {
			var context = audioContext();
			if ( ! context ) {
				return Promise.resolve();
			}
			if ( 'running' !== context.state && 'function' === typeof context.resume ) {
				context.resume().catch( function () {} );
			}
			try {
				var oscillator = context.createOscillator();
				var node = context.createGain();
				oscillator.frequency.value = REFERENCE_HZ;
				node.gain.value = REFERENCE_PEAK * level;
				oscillator.connect( node );
				node.connect( context.destination );
				oscillator.start();
				oscillator.stop( context.currentTime + REFERENCE_SECONDS );
			} catch {
				return Promise.resolve();
			}
			return new Promise( function ( resolve ) {
				win.setTimeout( resolve, REFERENCE_SECONDS * 1000 );
			} );
		}

		/**
		 * Pause everything for a panel message, or go on after it.
		 *
		 * @param {boolean} on Whether a message shows.
		 */
		function setQuiet( on ) {
			on = !! on;
			if ( on === quiet ) {
				return;
			}
			quiet = on;
			if ( quiet ) {
				clear( 'item' );
				clear( 'watch' );
				clear( 'reload' );
				pauseMusic();
				var video = media ? media.querySelector( 'video.wc-panel-video' ) : null;
				if ( video ) {
					video.pause();
				}
				if ( stream ) {
					stream.pause();
				}
				return;
			}
			// The next item decides whether the sound is a video's (#188).
			voiced = false;
			if ( shown && shown.sync ) {
				// A sync member puts its slot back on the group's time (#651).
				shown.sync = null;
			}
			advance();
			if ( musicMay() ) {
				play();
			}
		}

		/**
		 * The content area in device pixels: the media layer once the panel
		 * handed it over, the window before that.
		 *
		 * @return {{width: number, height: number}} The box.
		 */
		function box() {
			var rect = media && media.getBoundingClientRect ? media.getBoundingClientRect() : null;
			var width = rect && rect.width > 0 ? rect.width : win.innerWidth;
			var height = rect && rect.height > 0 ? rect.height : win.innerHeight;
			var ratio = win.devicePixelRatio > 0 ? win.devicePixelRatio : 1;
			var area = { width: Math.round( width * ratio ), height: Math.round( height * ratio ) };
			fitted = area.width + 'x' + area.height;
			return area;
		}

		/**
		 * Take a manifest: keep it, play from it, and download for it.
		 *
		 * @param {Object} value The manifest.
		 * @return {Promise<void>} Settles when the cache matches.
		 */
		function take( value ) {
			sent = syncSound( value );
			manifest = fit( sent, box() );
			tell();
			if ( ! shown ) {
				advance();
			}
			if ( ! track ) {
				music();
			}
			return sync();
		}

		/**
		 * Ask for the manifest once, sending the last ETag.
		 *
		 * @return {Promise<void>} Settles when it is taken.
		 */
		function poll() {
			var headers = etag ? { 'If-None-Match': etag } : {};
			signal.polled = Date.now();
			signal.failed = true;
			return env.device.request( 'panel/content', { headers: headers } ).then( function ( answer ) {
				if ( answer && ( 200 === answer.status || 304 === answer.status ) ) {
					signal.failed = false;
					follow( answer.headers );
				}
				if ( 200 !== answer.status || ! answer.data || ! Array.isArray( answer.data.items ) ) {
					return null;
				}
				etag = ( answer.headers && answer.headers.get( 'ETag' ) ) || '';
				remember( answer.data );
				return take( answer.data );
			}, function () {} );
		}

		/**
		 * Keep the signal's address and heartbeat from the route's answer;
		 * an answer without them turns the signal off (#452).
		 *
		 * @param {Headers|undefined} headers The answer's headers.
		 */
		function follow( headers ) {
			var url = ( headers && headers.get( SIGNAL_HEADER ) ) || null;
			var seconds = Number( headers && headers.get( HEARTBEAT_HEADER ) ) || 0;
			if ( url !== signal.url ) {
				signal.last = null;
			}
			signal.url = url && seconds > 0 ? url : null;
			signal.heartbeat = seconds * 1000;
		}

		/**
		 * Read the signal file, never from a cache.
		 *
		 * @return {Promise<string|null>} What it says, null when it could not be read.
		 */
		function readSignal() {
			var controller = 'function' === typeof win.AbortController ? new win.AbortController() : null;
			var timer = null;
			// The read gives up on its own at SIGNAL_TIMEOUT, even where
			// the abort does not reach the request.
			var late = new Promise( function ( resolve ) {
				timer = win.setTimeout( function () {
					if ( controller ) {
						controller.abort();
					}
					resolve( null );
				}, SIGNAL_TIMEOUT );
			} );
			var url = signal.url + ( -1 === signal.url.indexOf( '?' ) ? '?' : '&' ) + 'v=' + Date.now();
			var read = Promise.resolve().then( function () {
				return env.fetch( url, { cache: 'no-store', credentials: 'omit', signal: controller ? controller.signal : undefined } );
			} ).then( function ( response ) {
				return response && response.ok ? response.text() : null;
			} ).then( function ( text ) {
				var value = null === text ? '' : String( text ).trim();
				return /^\d+$/.test( value ) ? value : null;
			}, function () {
				return null;
			} );
			return Promise.race( [ read, late ] ).then( function ( value ) {
				win.clearTimeout( timer );
				return value;
			} );
		}

		/**
		 * One check: the route itself while the signal is off, the last ask
		 * failed or the heartbeat is due; otherwise the signal, and the route
		 * only when it moved (#452). A signal that cannot be read falls back
		 * to the route, so a check is never worse than asking it.
		 *
		 * @return {Promise<void>} Settles when the check is done.
		 */
		function beat() {
			if ( ! signal.url || signal.failed || Date.now() - signal.polled >= signal.heartbeat ) {
				return poll();
			}
			return readSignal().then( function ( value ) {
				if ( null === value ) {
					return poll();
				}
				if ( value === signal.last ) {
					return undefined;
				}
				signal.last = value;
				return poll();
			} );
		}

		function schedule() {
			if ( ! running ) {
				return;
			}
			timers.manifest = win.setTimeout( function () {
				timers.manifest = null;
				revive();
				// A new day on the site's clock is a new manifest, which no
				// write announces: ask the route whatever the signal says.
				if ( manifest && manifest.day !== now().day ) {
					etag = '';
					poll().then( schedule );
					return;
				}
				beat().then( schedule );
			}, MANIFEST_EVERY );
		}

		/**
		 * The stage the panel mounted: the media layer, the playlist region
		 * when its configuration shows it, and where the dots show.
		 *
		 * @param {Object} stage `{ media, playlist, dots, track }`.
		 */
		function attach( stage ) {
			var moved = media !== ( stage.media || null );
			var marks = stage.dots || {};
			dots = { media: false !== marks.media, posts: false !== marks.posts };
			media = stage.media || null;
			playlist = stage.playlist || null;
			var says = stage.track || {};
			naming = { title: false !== says.title, artist: false !== says.artist, album: !! says.album, lead: !! says.lead };
			name( track ? label( track ) : '' );
			if ( moved ) {
				shown = null;
				// Another layout is another content area, which may want
				// another version of each image.
				if ( sent ) {
					var before = fitted;
					var next = fit( sent, box() );
					if ( fitted !== before ) {
						manifest = next;
						sync();
					}
				}
				advance();
			}
		}

		function setOffline( value ) {
			offline = !! value;
			if ( offline && shown && kindOf( shown ).live ) {
				advance();
			} else if ( ! offline && ! shown ) {
				advance();
			}
		}

		/**
		 * Start: play the kept manifest at once, then ask for a new one.
		 *
		 * @return {Promise<void>} Settles when the first answer is taken.
		 */
		function start() {
			if ( running ) {
				return Promise.resolve();
			}
			running = true;
			var kept = recall();
			var first = kept ? take( kept ) : Promise.resolve();
			return first.then( poll ).then( schedule );
		}

		function stop() {
			running = false;
			held = false;
			voiced = false;
			round = [];
			rounds = 0;
			since = {};
			lastBase = null;
			lastMore = {};
			tracks = [];
			last = null;
			stopMusic();
			idle();
			Object.keys( timers ).forEach( clear );
		}

		return {
			start: start,
			stop: stop,
			poll: poll,
			sync: sync,
			attach: attach,
			advance: advance,
			report: report,
			media: mediaState,
			offline: setOffline,
			figures: setFigures,
			status: function ( value ) {
				// Read when the next item is picked, never mid-item (#189).
				status = value && 'object' === typeof value && value.phase ? { phase: String( value.phase ), waiting: Number( value.waiting ) || 0, dark: true === value.dark } : null;
			},
			hold: hold,
			release: release,
			sample: sample,
			quiet: setQuiet,
			state: function () {
				return {
					manifest: manifest,
					etag: etag,
					signal: signal.url,
					heartbeat: signal.heartbeat,
					cached: Object.keys( cached ),
					shown: shown,
					track: track,
					fading: !! fading,
					prepared: prepared ? prepared.choice.entry.id : null,
					held: held,
					quiet: quiet,
					voiced: voiced,
					offline: offline,
					figures: figures,
					status: status,
					running: running,
					step: reached,
					stuck: stuck,
					picked: picked,
				};
			},
		};
	}

	var api = {
		createContent: createContent,
		SIGNAL_TIMEOUT: SIGNAL_TIMEOUT,
		keyOf: keyOf,
		inWindow: inWindow,
		byRule: byRule,
		draw: draw,
		plan: plan,
		nextPage: nextPage,
		leads: leads,
		seeded: seeded,
		syncRound: syncRound,
		timeline: timeline,
		syncSound: syncSound,
		SYNC_PERIOD: SYNC_PERIOD,
		SYNC_DRIFT: SYNC_DRIFT,
		SYNC_CHECK: SYNC_CHECK,
		countdownParts: countdownParts,
		agendaEvents: agendaEvents,
		pick: pick,
		fit: fit,
		files: files,
		typeFits: typeFits,
		matches: matches,
		declared: declared,
		REJECT_AFTER: REJECT_AFTER,
		STALL_AFTER: STALL_AFTER,
		fadeFor: fadeFor,
		MANIFEST_EVERY: MANIFEST_EVERY,
		IDLE_CHECK: IDLE_CHECK,
		VIDEO_SLACK: VIDEO_SLACK,
		VIDEO_WAIT: VIDEO_WAIT,
		MUSIC_HOLD: MUSIC_HOLD,
		PREPARE_AHEAD: PREPARE_AHEAD,
		MUSIC_FADE_STEP: MUSIC_FADE_STEP,
		CONTENT_VOLUME: CONTENT_VOLUME,
		SAMPLE_SECONDS: SAMPLE_SECONDS,
		SAMPLE_WAIT: SAMPLE_WAIT,
		REFERENCE_SECONDS: REFERENCE_SECONDS,
		REFERENCE_PEAK: REFERENCE_PEAK,
		contentVolume: contentVolume,
		GAIN_HEADER: GAIN_HEADER,
		METHOD_HEADER: METHOD_HEADER,
		MAKEUP_HEADER: MAKEUP_HEADER,
		CACHE_NAME: CACHE_NAME,
		MANIFEST_KEY: MANIFEST_KEY,
	};

	if ( typeof module === 'object' && module.exports ) {
		module.exports = api;
		return;
	}

	var waitcast = root.WaitCast || {};
	var content = null;
	var stage = null;
	function player() {
		if ( ! content && waitcast.device ) {
			content = createContent( {
				window: root,
				config: root.waitcastPanel || {},
				device: waitcast.device,
				fetch: root.fetch.bind( root ),
				qr: waitcast.qr,
				stream: waitcast.stream,
				// The board's counter too (#649), joined to the health report once.
				plays: waitcast.plays ? waitcast.plays.panel( waitcast.device, root.waitcastPanel || {}, root ) : null,
			} );
			if ( waitcast.device.report ) {
				waitcast.device.report( content.report );
			}
			// Read-only, for the console (#256): WaitCast.content.state().
			waitcast.content = { state: content.state };
			root.WaitCast = waitcast;
		}
		return content;
	}
	function begin( device ) {
		if ( ! device || 'panel' !== device.kind || ! player() ) {
			return;
		}
		// The status first, so the first pick on the stage knows it (#313).
		content.status( standing );
		content.quiet( messaging || alarming );
		content.figures( numbers );
		if ( stage ) {
			content.attach( stage );
		}
		content.start();
	}
	var doc = root.document;
	doc.addEventListener( 'waitcast:stage', function ( event ) {
		stage = event.detail || null;
		if ( content && stage ) {
			content.attach( stage );
		}
	} );
	doc.addEventListener( 'waitcast:offline', function ( event ) {
		if ( content ) {
			content.offline( event.detail );
		}
	} );
	doc.addEventListener( 'waitcast:call', function () {
		if ( content ) {
			content.hold();
		}
	} );
	// A test from the Sound card (#321): the content's own plays here; the
	// others hold the content until the voice ends, as a call does.
	doc.addEventListener( 'waitcast:sound-test', function ( event ) {
		var detail = event.detail || {};
		if ( ! content ) {
			return;
		}
		if ( 'content' === detail.what ) {
			content.sample( Number( detail.content ) / 100 );
		} else {
			content.hold();
		}
	} );
	doc.addEventListener( 'waitcast:speaking', function ( event ) {
		if ( content && ! event.detail ) {
			content.release();
		}
	} );
	// Kept, so a player made after the board arrived has its figures (#186).
	var numbers = null;
	doc.addEventListener( 'waitcast:figures', function ( event ) {
		numbers = event.detail || null;
		if ( content ) {
			content.figures( numbers );
		}
	} );
	// Kept, so a player made after the board arrived follows its rules (#189).
	var standing = null;
	doc.addEventListener( 'waitcast:status', function ( event ) {
		standing = event.detail || null;
		if ( content ) {
			content.status( standing );
		}
	} );
	// Kept, so a player made after the message arrived starts paused.
	var messaging = false;
	var alarming = false;
	doc.addEventListener( 'waitcast:message', function ( event ) {
		messaging = !! event.detail;
		if ( content ) {
			content.quiet( messaging || alarming );
		}
	} );
	doc.addEventListener( 'waitcast:emergency', function ( event ) {
		alarming = !! event.detail;
		if ( content ) {
			content.quiet( messaging || alarming );
		}
	} );
	doc.addEventListener( 'waitcast:device', function ( event ) {
		begin( event.detail );
	} );
	begin( waitcast.device ? waitcast.device.device() : null );
}( typeof window !== 'undefined' ? window : this ) );
