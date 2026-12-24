/**
 * WaitCast → Content (#36): a location's screen list and music, read and
 * written through `waitcast/v1/content` with the REST nonce.
 *
 * The page prints the shell, every string and one `<template data-wc-item>`;
 * this script fills the lists from `GET content`, clones the template per
 * item, and sends each change as one request: an item added from the Media
 * Library's picker (several at once, one request each, in the order picked)
 * or by address, a move (`content/order` with the whole order), the rules of
 * one item, a removal. After each change it reads the list again, so what it
 * shows is what the site stored. A refusal shows the site's message and marks
 * the field it names.
 *
 * The rules stay folded until "Rules" opens them. An empty field is no rule;
 * no weekday ticked is every day; no panel ticked is every panel.
 *
 * One Add button (#115) opens a short menu: images or videos open the Media
 * Library; a web page, the latest posts or one post or page put a new item
 * at the end of the list, open with only its own fields. Nothing reaches the
 * site until its Add; Cancel drops it, and one new item is open at a time.
 *
 * Posts of this site (#102): the latest posts (how many, the categories) or
 * one post or page, picked from what `wp/v2/search` finds, with what the
 * card shows. A posts item's rules edit what its card shows and, for the
 * latest posts, how many and which categories; a fixed post is changed by
 * adding another.
 *
 * A page's card picture (#154): a picture from the Media Library, or a frame
 * of the page captured in this browser through `getDisplayMedia()` and sent
 * to `content/capture`, which keeps it in the Media Library. Either replaces
 * the picture the page offers once the rules are saved; nothing outside this
 * site is asked to draw the page.
 *
 * A link card (#180) takes an address, a title and a text, and the same
 * picture from the Media Library as a page's card, with no capture.
 *
 * Today's figures (#186) take an optional title and the duration; the
 * numbers are the panel's own.
 *
 * The script never compares a kind's name (#655): what more than one kind
 * takes is a capability the site sends in `config.kinds`, and a field of
 * the form names it with `data-wc-can`; what one kind keeps of its own is
 * its entry in `OWN`. A new kind is a new entry, never a new branch.
 */
( function ( root ) {
	'use strict';

	var format = 'undefined' !== typeof module && module.exports ? require( './format.js' ).format : root.WaitCast.format;
	var Rest = 'undefined' !== typeof module && module.exports ? require( './admin-rest.js' ) : root.WaitCast.adminRest;

	var EVERY_DAY = 127;
	var MB = 1048576;
	var SEARCH_DELAY = 300;
	var SEARCH_COUNT = 20;
	var CAPTURE_WIDTH = 1280;
	var CAPTURE_QUALITY = 0.85;
	var PICTURE_TYPES = [ 'image/jpeg', 'image/png', 'image/webp' ];
	// What a subtitle file is once uploaded (#474): WordPress keeps an .srt
	// as WebVTT for a content manager.
	var SUBTITLE_TYPES = [ 'text/vtt' ];

	/**
	 * Each list's play order: the field the route takes and the key of the
	 * page's location data.
	 */
	var ORDER_KEYS = {
		screen: { field: 'play_order', data: 'order' },
		music: { field: 'music_order', data: 'music' },
	};
	// A link card's (#180) and today's figures' (#186) rules form name their
	// columns apart from an image's.
	var ALIASES = { url: [ 'link_url' ], caption_title: [ 'link_title', 'figures_title', 'countdown_caption_title', 'video_title', 'text_title', 'agenda_title' ], caption_text: [ 'link_text', 'countdown_caption_text', 'video_text', 'text_text' ], caption_ground: [ 'video_ground' ], caption_show: [ 'video_show' ] };

	/**
	 * Whether this browser can capture a tab or window.
	 *
	 * @param {Window} win The window.
	 * @return {boolean} Whether getDisplayMedia() is there.
	 */
	function canCapture( win ) {
		var devices = win.navigator && win.navigator.mediaDevices;
		return !! devices && 'function' === typeof devices.getDisplayMedia;
	}

	/**
	 * One frame of a shared screen as a JPEG, at most CAPTURE_WIDTH wide. The
	 * stream's tracks are stopped whatever happens, so the browser's sharing
	 * notice goes away with the capture.
	 *
	 * @param {Document}    doc    The document.
	 * @param {MediaStream} stream The shared screen.
	 * @return {Promise<Blob>} The picture.
	 */
	function grab( doc, stream ) {
		var stop = function () {
			stream.getTracks().forEach( function ( track ) {
				track.stop();
			} );
		};
		var video = doc.createElement( 'video' );
		video.muted = true;
		video.playsInline = true;
		video.srcObject = stream;
		return new Promise( function ( resolve, reject ) {
			video.onloadeddata = resolve;
			video.onerror = reject;
		} ).then( function () {
			return video.play();
		} ).then( function () {
			var scale = Math.min( 1, CAPTURE_WIDTH / ( video.videoWidth || CAPTURE_WIDTH ) );
			var canvas = doc.createElement( 'canvas' );
			canvas.width = Math.round( ( video.videoWidth || CAPTURE_WIDTH ) * scale );
			canvas.height = Math.round( ( video.videoHeight || CAPTURE_WIDTH * 0.5625 ) * scale );
			canvas.getContext( '2d' ).drawImage( video, 0, 0, canvas.width, canvas.height );
			stop();
			return new Promise( function ( resolve, reject ) {
				canvas.toBlob( function ( blob ) {
					return blob ? resolve( blob ) : reject( new Error( 'empty' ) );
				}, 'image/jpeg', CAPTURE_QUALITY );
			} );
		} ).catch( function ( reason ) {
			stop();
			throw reason;
		} );
	}

	/**
	 * Whether an address is a YouTube playlist a panel plays (#732), as
	 * `Content\Streams::playlist()` reads it: a list named PL, OL, UU or FL.
	 *
	 * @param {string} address The address.
	 * @return {boolean} Whether it is.
	 */
	function playlistAddress( address ) {
		var url;
		try {
			url = new URL( String( address || '' ).trim() );
		} catch {
			return false;
		}
		var host = url.hostname.toLowerCase().replace( /^(www|m)\./, '' );
		if ( 'youtube.com' !== host && 'youtube-nocookie.com' !== host ) {
			return false;
		}
		return /^(PL|OL|UU|FL)[A-Za-z0-9_-]{10,}$/.test( url.searchParams.get( 'list' ) || '' );
	}

	/**
	 * Show what a playlist plays each turn (#732) only for a playlist.
	 *
	 * @param {HTMLFormElement} form The rules form.
	 */
	function turnChoice( form ) {
		var box = form.querySelector( '[data-wc-stream-turn]' );
		var address = form.elements.namedItem( 'stream_url' );
		if ( box ) {
			box.hidden = ! playlistAddress( address ? address.value : '' );
		}
	}

	/**
	 * The sum of the values of a form's ticked boxes of one name.
	 *
	 * @param {Element} form The form.
	 * @param {string}  name The boxes' name.
	 * @return {Array<number>} The values ticked.
	 */
	function ticked( form, name ) {
		var out = [];
		form.querySelectorAll( 'input[name="' + name + '"]:checked' ).forEach( function ( box ) {
			if ( ! box.disabled ) {
				out.push( Number( box.value ) );
			}
		} );
		return out;
	}

	/**
	 * What a posts form says about the card and, unless the field is off,
	 * the latest posts.
	 *
	 * @param {Element} form The form.
	 * @return {Object} post_show, and post_count with post_offset, post_days
	 * and post_categories.
	 */
	function postFields( form ) {
		var data = {
			post_show: ticked( form, 'post_show' ).reduce( function ( sum, bit ) {
				return sum + bit;
			}, 0 ),
		};
		var count = form.querySelector( 'input[name="post_count"]' );
		if ( count && ! count.disabled ) {
			data.post_count = Number( count.value ) || 0;
			var offset = form.querySelector( 'input[name="post_offset"]' );
			data.post_offset = offset ? Number( offset.value ) || 0 : 0;
			var days = form.querySelector( 'input[name="post_days"]' );
			data.post_days = days ? Number( days.value ) || 0 : 0;
			data.post_categories = ticked( form, 'post_categories' );
		}
		return data;
	}

	/**
	 * What an agenda's fields say (#477), as the REST route takes them; a
	 * space whose calendar is not ticked is left out.
	 *
	 * @param {Element} form  The form.
	 * @param {string}  title The title field's name.
	 * @return {Object} caption_title and the agenda's columns.
	 */
	function agendaFields( form, title ) {
		var number = function ( name ) {
			var input = form.querySelector( 'input[name="' + name + '"]' );
			return input ? Number( input.value ) || 0 : 0;
		};
		var heading = form.querySelector( 'input[name="' + title + '"]' );
		return {
			caption_title: heading ? String( heading.value ).trim() : '',
			agenda_schedules: ticked( form, 'agenda_schedules' ).join( ',' ),
			agenda_spaces: ticked( form, 'agenda_spaces' ).join( ',' ),
			agenda_audiences: ticked( form, 'agenda_audiences' ).join( ',' ),
			agenda_days: number( 'agenda_days' ),
			agenda_count: number( 'agenda_count' ),
			agenda_show: ticked( form, 'agenda_show' ).reduce( function ( sum, bit ) {
				return sum + bit;
			}, 0 ),
		};
	}

	/**
	 * Show an agenda's spaces of the ticked calendars only (#477); a space
	 * hidden is unticked, so it never narrows what the agenda reads.
	 *
	 * @param {Element} form The form.
	 */
	function agendaSpaces( form ) {
		var chosen = ticked( form, 'agenda_schedules' ).map( String );
		var box = form.querySelector( '[data-wc-agenda-spaces]' );
		if ( ! box ) {
			return;
		}
		var any = false;
		box.querySelectorAll( '[data-wc-agenda-of]' ).forEach( function ( label ) {
			var shown = -1 !== chosen.indexOf( label.getAttribute( 'data-wc-agenda-of' ) );
			var input = label.querySelector( 'input' );
			label.hidden = ! shown;
			input.disabled = ! shown;
			if ( ! shown ) {
				input.checked = false;
			}
			any = any || shown;
		} );
		box.hidden = ! any;
	}

	/**
	 * Tick an agenda's stored choices in its rules form (#477).
	 *
	 * @param {Element} form The form.
	 * @param {Object}  item The item.
	 */
	function fillAgenda( form, item ) {
		var title = form.querySelector( 'input[name="agenda_title"]' );
		if ( ! title ) {
			return;
		}
		title.value = item.caption_title || '';
		[ 'agenda_days', 'agenda_count' ].forEach( function ( name ) {
			var input = form.querySelector( 'input[name="' + name + '"]' );
			input.value = String( item[ name ] || 1 );
		} );
		[ 'agenda_schedules', 'agenda_spaces', 'agenda_audiences' ].forEach( function ( name ) {
			var ids = String( item[ name ] || '' ).split( ',' ).filter( Boolean );
			form.querySelectorAll( 'input[name="' + name + '"]' ).forEach( function ( box ) {
				box.checked = -1 !== ids.indexOf( box.value );
			} );
		} );
		var show = Number( item.agenda_show );
		form.querySelectorAll( 'input[name="agenda_show"]' ).forEach( function ( box ) {
			box.checked = 0 !== ( show & Number( box.value ) );
		} );
	}

	/**
	 * Follow an agenda's calendars with its spaces (#477).
	 *
	 * @param {Element} form The form.
	 */
	function watchAgenda( form ) {
		form.querySelectorAll( '[data-wc-agenda-schedule]' ).forEach( function ( box ) {
			box.addEventListener( 'change', function () {
				agendaSpaces( form );
			} );
		} );
		agendaSpaces( form );
	}

	/**
	 * Where a ticker's headlines come from (#648): `posts`, `feeds` or `both`.
	 *
	 * @param {Element} form The form.
	 * @return {string} The source ticked.
	 */
	function tickerSource( form ) {
		var picked = form.querySelector( 'input[name="ticker_source"]:checked' );
		return picked ? picked.value : 'posts';
	}

	/**
	 * What a ticker's fields say (#648), as the REST route takes them: the
	 * feeds and how often they are read only with feeds, the site's name
	 * only with posts. The categories need no rule here: without posts their
	 * boxes are disabled, and `ticked()` leaves a disabled box out.
	 *
	 * @param {Element} form The form.
	 * @return {Object} The post fields and the ticker's columns.
	 */
	function tickerFields( form ) {
		var data = postFields( form );
		delete data.post_show;
		var source = tickerSource( form );
		var feeds = [];
		form.querySelectorAll( '[data-wc-feeds] > li' ).forEach( function ( li ) {
			var url = String( li.querySelector( 'input[name="ticker_feed_url"]' ).value ).trim();
			if ( '' !== url ) {
				feeds.push( { url: url, name: String( li.querySelector( 'input[name="ticker_feed_name"]' ).value ).trim() } );
			}
		} );
		var every = form.querySelector( 'input[name="ticker_every"]' );
		var site = form.querySelector( 'input[name="ticker_site"]' );
		data.ticker_source = source;
		data.ticker_feeds = 'posts' === source ? [] : feeds;
		data.ticker_every = 'posts' === source || ! every ? 0 : Number( every.value ) || 0;
		data.ticker_site = 'feeds' === source || ! site ? '' : String( site.value ).trim();
		data.ticker_show = ticked( form, 'ticker_show' ).reduce( function ( sum, bit ) {
			return sum + bit;
		}, 0 );
		var order = form.querySelector( 'input[name="ticker_order"]:checked' );
		data.ticker_order = order ? order.value : 'date';
		// The other step's boxes are disabled, so they send nothing.
		data.ticker_under = tickerUnder( form );
		data.ticker_kinds = picked( form, 'ticker_kinds' );
		data.ticker_items = picked( form, 'ticker_items' ).map( Number );
		var cycle = form.querySelector( 'input[name="ticker_cycle"]' );
		var on = cycle && cycle.checked;
		data.ticker_on = on ? Number( form.querySelector( 'input[name="ticker_on"]' ).value ) || 0 : 0;
		data.ticker_off = on ? Number( form.querySelector( 'input[name="ticker_off"]' ).value ) || 0 : 0;
		return data;
	}

	/**
	 * The values of the boxes ticked under a name, as text, leaving a
	 * disabled one out.
	 *
	 * @param {Element} form The form.
	 * @param {string}  name The boxes' name.
	 * @return {string[]} The values.
	 */
	function picked( form, name ) {
		var out = [];
		form.querySelectorAll( 'input[name="' + name + '"]:checked' ).forEach( function ( box ) {
			if ( ! box.disabled ) {
				out.push( String( box.value ) );
			}
		} );
		return out;
	}

	/**
	 * Which screen items a ticker runs under (#675): `all`, `kinds` or
	 * `items`.
	 *
	 * @param {Element} form The form.
	 * @return {string} The scale's step ticked.
	 */
	function tickerUnder( form ) {
		var under = form.querySelector( 'input[name="ticker_under"]:checked' );
		return under ? under.value : 'all';
	}

	/**
	 * List this location's screen items in a ticker's form (#675), each a
	 * box to tick, keeping the ones ticked.
	 *
	 * @param {Element}  form    The form.
	 * @param {Object[]} choices `id` and `title` of each screen item.
	 * @param {number[]} chosen  The ids to tick.
	 */
	function tickerItems( form, choices, chosen ) {
		var list = form.querySelector( '[data-wc-ticker-items]' );
		if ( ! list ) {
			return;
		}
		var doc = list.ownerDocument;
		list.replaceChildren();
		choices.forEach( function ( choice ) {
			var li = doc.createElement( 'li' );
			var label = doc.createElement( 'label' );
			var box = doc.createElement( 'input' );
			box.type = 'checkbox';
			box.name = 'ticker_items';
			box.value = String( choice.id );
			box.checked = chosen.indexOf( Number( choice.id ) ) >= 0;
			label.appendChild( box );
			label.appendChild( doc.createTextNode( ' ' + choice.title ) );
			li.appendChild( label );
			list.appendChild( li );
		} );
		form.querySelector( '[data-wc-ticker-items-empty]' ).hidden = choices.length > 0;
	}

	/**
	 * Show the kinds or the items a ticker runs under only with that step of
	 * the scale, and the passes only while it takes turns (#675); a hidden
	 * field is disabled, so it neither posts nor blocks the form.
	 *
	 * @param {Element} form The form.
	 */
	function tickerPlace( form ) {
		var under = tickerUnder( form );
		var cycle = form.querySelector( 'input[name="ticker_cycle"]' );
		var parts = [];
		form.querySelectorAll( '[data-wc-ticker-under]' ).forEach( function ( el ) {
			parts.push( [ el, el.getAttribute( 'data-wc-ticker-under' ) === under ] );
		} );
		form.querySelectorAll( '[data-wc-ticker-cycle]' ).forEach( function ( el ) {
			parts.push( [ el, !! ( cycle && cycle.checked ) ] );
		} );
		parts.forEach( function ( pair ) {
			pair[ 0 ].hidden = ! pair[ 1 ];
			pair[ 0 ].querySelectorAll( 'input' ).forEach( function ( input ) {
				input.disabled = ! pair[ 1 ];
			} );
		} );
	}

	/**
	 * Show a ticker's feeds only with feeds, and its categories and site's
	 * name only with posts (#648); a hidden field is disabled, so it neither
	 * posts nor blocks the form. A new list of feeds opens with one row, and
	 * Add a feed stops at the most a ticker reads.
	 *
	 * @param {Element} form     The form.
	 * @param {Element} template The feed row's template.
	 */
	function tickerParts( form, template ) {
		var source = tickerSource( form );
		var parts = [ [ '[data-wc-ticker-feeds]', 'posts' !== source ], [ '[data-wc-ticker-posts]', 'feeds' !== source ] ];
		parts.forEach( function ( pair ) {
			form.querySelectorAll( pair[ 0 ] ).forEach( function ( el ) {
				el.hidden = ! pair[ 1 ];
				el.querySelectorAll( 'input' ).forEach( function ( input ) {
					input.disabled = ! pair[ 1 ];
				} );
			} );
		} );
		var list = form.querySelector( '[data-wc-feeds]' );
		if ( ! list ) {
			return;
		}
		if ( 'posts' !== source && 0 === list.children.length ) {
			feedRow( form, template, { url: '', name: '' }, null );
		}
		var add = form.querySelector( '[data-wc-feed-add]' );
		add.disabled = list.children.length >= ( Number( add.getAttribute( 'data-max' ) ) || 1 );
	}

	/**
	 * Add a feed's row to a ticker's form (#648), with what the site last
	 * read of it when there is a reading.
	 *
	 * @param {Element}  form     The form.
	 * @param {Element}  template The feed row's template.
	 * @param {Object}   feed     `url` and `name`.
	 * @param {?Object}  status   `ok` and `text`, or null.
	 * @return {Element} The row.
	 */
	function feedRow( form, template, feed, status ) {
		var li = template.content.firstElementChild.cloneNode( true );
		li.querySelector( 'input[name="ticker_feed_url"]' ).value = feed.url || '';
		li.querySelector( 'input[name="ticker_feed_name"]' ).value = feed.name || '';
		var note = li.querySelector( '[data-wc-feed-status]' );
		if ( status ) {
			note.textContent = status.text;
			note.hidden = false;
			note.classList.toggle( 'is-failing', ! status.ok );
		}
		li.querySelector( '[data-wc-feed-remove]' ).addEventListener( 'click', function () {
			li.remove();
			tickerParts( form, template );
		} );
		form.querySelector( '[data-wc-feeds]' ).appendChild( li );
		return li;
	}

	/**
	 * Fill a ticker's stored source in its rules form (#648).
	 *
	 * @param {Element}  form     The form.
	 * @param {Element}  template The feed row's template.
	 * @param {Object}   item     The item.
	 * @param {Object[]} choices  `id` and `title` of this location's screen items.
	 */
	function fillTicker( form, template, item, choices ) {
		var source = item.ticker_source || 'posts';
		form.querySelectorAll( 'input[name="ticker_source"]' ).forEach( function ( radio ) {
			radio.checked = radio.value === source;
		} );
		var list = form.querySelector( '[data-wc-feeds]' );
		list.replaceChildren();
		var feeds = [];
		try {
			feeds = JSON.parse( item.ticker_feeds || '[]' ) || [];
		} catch {
			feeds = [];
		}
		var statuses = Array.isArray( item.feeds_status ) ? item.feeds_status : [];
		feeds.forEach( function ( feed ) {
			var status = statuses.filter( function ( entry ) {
				return entry.url === feed.url;
			} )[ 0 ] || null;
			feedRow( form, template, feed, status );
		} );
		form.querySelector( 'input[name="ticker_every"]' ).value = String( Number( item.ticker_every ) || 60 );
		form.querySelector( 'input[name="ticker_site"]' ).value = item.ticker_site || '';
		var show = Number( item.ticker_show ) || 0;
		form.querySelectorAll( 'input[name="ticker_show"]' ).forEach( function ( box ) {
			box.checked = 0 !== ( show & Number( box.value ) );
		} );
		var order = item.ticker_order || 'date';
		form.querySelectorAll( 'input[name="ticker_order"]' ).forEach( function ( radio ) {
			radio.checked = radio.value === order;
		} );
		var under = item.ticker_under || 'all';
		form.querySelectorAll( 'input[name="ticker_under"]' ).forEach( function ( radio ) {
			radio.checked = radio.value === under;
		} );
		var kinds = String( item.ticker_kinds || '' ).split( ',' ).filter( Boolean );
		form.querySelectorAll( 'input[name="ticker_kinds"]' ).forEach( function ( box ) {
			box.checked = kinds.indexOf( box.value ) >= 0;
		} );
		tickerItems( form, choices, String( item.ticker_items || '' ).split( ',' ).filter( Boolean ).map( Number ) );
		var on = Number( item.ticker_on ) || 0;
		form.querySelector( 'input[name="ticker_cycle"]' ).checked = on > 0;
		if ( on > 0 ) {
			form.querySelector( 'input[name="ticker_on"]' ).value = String( on );
			form.querySelector( 'input[name="ticker_off"]' ).value = String( Number( item.ticker_off ) || 1 );
		}
		tickerPlace( form );
	}

	/**
	 * Follow a ticker's source and its Add a feed (#648), and where it runs
	 * and whether it takes turns (#675).
	 *
	 * @param {Element}  form     The form.
	 * @param {Element}  template The feed row's template.
	 * @param {Object[]} choices  `id` and `title` of this location's screen items.
	 */
	function watchTicker( form, template, choices ) {
		form.querySelectorAll( 'input[name="ticker_source"]' ).forEach( function ( radio ) {
			radio.addEventListener( 'change', function () {
				tickerParts( form, template );
			} );
		} );
		form.querySelector( '[data-wc-feed-add]' ).addEventListener( 'click', function () {
			var li = feedRow( form, template, { url: '', name: '' }, null );
			tickerParts( form, template );
			li.querySelector( 'input' ).focus();
		} );
		tickerParts( form, template );
		form.querySelectorAll( 'input[name="ticker_under"], input[name="ticker_cycle"]' ).forEach( function ( input ) {
			input.addEventListener( 'change', function () {
				tickerPlace( form );
			} );
		} );
		var list = form.querySelector( '[data-wc-ticker-items]' );
		if ( list && 0 === list.children.length ) {
			tickerItems( form, choices || [], [] );
		}
		tickerPlace( form );
	}

	/**
	 * What the site says a kind can do (#655): its entry of `config.kinds`,
	 * which `ContentPage::kinds()` reads off the server's registry. An
	 * unknown kind can do nothing.
	 *
	 * @param {?Object} kinds `config.kinds`.
	 * @param {string}  kind  A kind's name.
	 * @return {Object} What it can do.
	 */
	function about( kinds, kind ) {
		return ( kinds && kinds[ kind ] ) || {};
	}

	/**
	 * The list an item sits in on the screen: the music, the headlines
	 * ticker (#476) or the screen list.
	 *
	 * @param {Object}  item  The item.
	 * @param {?Object} kinds `config.kinds`.
	 * @return {string} `music`, `ticker` or `screen`.
	 */
	function listOf( item, kinds ) {
		return about( kinds, item.kind ).list || 'screen';
	}

	/**
	 * The sync groups an item is marked on only in part (#651): a screen
	 * item kept to some panels plays on none of a group's members unless it
	 * is kept to every one of them, so each such group comes back with how
	 * many of its panels the item names. Music and tickers stay each
	 * panel's, so they never come back.
	 *
	 * @param {Object}   item   The item.
	 * @param {Object[]} groups The location's groups, `{ label, members }`.
	 * @param {?Object}  kinds  `config.kinds`.
	 * @return {Object[]} `{ label, marked, count }` per group.
	 */
	function partial( item, groups, kinds ) {
		var panels = String( item.panels || '' ).split( ',' ).filter( Boolean ).map( Number );
		if ( 'screen' !== listOf( item, kinds ) ) {
			return [];
		}
		var found = [];
		( groups || [] ).forEach( function ( group ) {
			var marked = group.members.filter( function ( id ) {
				return panels.indexOf( id ) !== -1;
			} ).length;
			if ( marked > 0 && marked < group.members.length ) {
				found.push( { label: group.label, marked: marked, count: group.members.length } );
			}
		} );
		return found;
	}

	/**
	 * The kind a Media Library file plays as on a list (#655): the kind of
	 * that list whose types share the file's family (`image/`, `video/`),
	 * else the list's first kind made of a file, which the site then
	 * refuses with its reason.
	 *
	 * @param {string}  mime  The attachment's MIME type.
	 * @param {string}  list  `screen` or `music`.
	 * @param {?Object} kinds `config.kinds`.
	 * @return {string} The kind, or empty when the list takes no file.
	 */
	function fileKind( mime, list, kinds ) {
		var family = String( mime ).split( '/' )[ 0 ];
		var files = Object.keys( kinds || {} ).filter( function ( name ) {
			return kinds[ name ].list === list && ( kinds[ name ].types || [] ).length > 0;
		} );
		var same = files.filter( function ( name ) {
			return kinds[ name ].types.some( function ( type ) {
				return type.split( '/' )[ 0 ] === family;
			} );
		} );
		return same[ 0 ] || files[ 0 ] || '';
	}

	/**
	 * Whether an item has a rule that narrows it.
	 *
	 * @param {Object} item The item.
	 * @return {boolean} Whether it does.
	 */
	function ruled( item ) {
		return !! ( item.starts_on || item.ends_on || item.time_from || item.time_to || item.panels ) ||
			( item.play_when && 'always' !== item.play_when ) ||
			( item.frequency && 'normal' !== item.frequency ) ||
			( Number( item.weekdays ) || EVERY_DAY ) !== EVERY_DAY;
	}

	/**
	 * A size in megabytes, in the page's language.
	 *
	 * @param {number} bytes  The size.
	 * @param {string} locale The language.
	 * @return {string} The size.
	 */
	function size( bytes, locale ) {
		var value = Number( bytes ) / MB;
		try {
			return new Intl.NumberFormat( locale || undefined, { style: 'unit', unit: 'megabyte', maximumFractionDigits: value < 10 ? 1 : 0 } ).format( value );
		} catch {
			return value.toFixed( 1 ) + ' MB';
		}
	}

	/**
	 * A countdown's fields (#196): its title and text, named with a prefix
	 * in the rules form, the moment it counts to and what it shows.
	 *
	 * @param {HTMLFormElement} form   The form.
	 * @param {string}          prefix What the title and text's names start with.
	 * @return {Object} The columns.
	 */
	function countdownFields( form, prefix ) {
		var read = function ( name ) {
			var el = form.elements.namedItem( name );
			return el ? String( el.value ).trim() : '';
		};
		return {
			caption_title: read( prefix + 'caption_title' ),
			caption_text: read( prefix + 'caption_text' ),
			countdown_at: read( 'countdown_at' ),
			countdown_show: read( 'countdown_show' ) || 'd',
		};
	}

	/**
	 * A PDF's pages on its rules form (#650): one picture each, numbered,
	 * and how many there are; a PDF not converted yet says so.
	 *
	 * @param {HTMLFormElement} form  The rules form.
	 * @param {Array<string>}   pages Each page's picture.
	 */
	function pdfPages( form, pages ) {
		var strip = form.querySelector( '[data-wc-pages]' );
		var count = form.querySelector( '[data-wc-pages-count]' );
		var none = form.querySelector( '[data-wc-pages-none]' );
		if ( ! strip || ! count || ! none ) {
			return;
		}
		strip.textContent = '';
		pages.forEach( function ( url, index ) {
			var li = form.ownerDocument.createElement( 'li' );
			var img = form.ownerDocument.createElement( 'img' );
			var number = form.ownerDocument.createElement( 'span' );
			img.src = url;
			img.alt = format( strip.getAttribute( 'data-alt' ), [ index + 1 ] );
			img.loading = 'lazy';
			number.textContent = String( index + 1 );
			number.setAttribute( 'aria-hidden', 'true' );
			li.appendChild( img );
			li.appendChild( number );
			strip.appendChild( li );
		} );
		form.setAttribute( 'data-wc-page-count', String( pages.length ) );
		count.textContent = format( count.getAttribute( 'data-format' ), [ pages.length ] );
		count.hidden = 0 === pages.length;
		strip.hidden = 0 === pages.length;
		none.hidden = pages.length > 0;
		pdfTotal( form );
	}

	/**
	 * How long a whole PDF stays on screen: its seconds on screen are each
	 * page's (#650).
	 *
	 * @param {HTMLFormElement} form The rules form.
	 */
	function pdfTotal( form ) {
		var total = form.querySelector( '[data-wc-pages-total]' );
		var duration = form.elements.namedItem( 'duration' );
		if ( ! total || ! duration ) {
			return;
		}
		// An empty field plays the kind's default, which the site's figure says.
		var each = Number( duration.value ) || Number( form.getAttribute( 'data-wc-page-seconds' ) ) || 0;
		var seconds = each * ( Number( form.getAttribute( 'data-wc-page-count' ) ) || 0 );
		total.textContent = format( total.getAttribute( 'data-format' ), [ seconds ] );
		total.hidden = 0 === seconds;
	}

	/**
	 * What each kind keeps in fields of its own (#655), named apart in the
	 * rules form: `read` gives the columns its rules send, `add` what a new
	 * item of it sends, `fill` puts a stored item in its rules and `watch`
	 * follows its fields. What more than one kind takes is a capability in
	 * `config.kinds`, never an entry here, so a new kind adds one entry and
	 * a new capability adds a key.
	 */
	var OWN = {
		image: {
			// What lies over the picture, and how it fits the screen (#176).
			read: function ( value ) {
				return {
					image_fit: value( 'image_fit' ) || 'contain',
					caption_title: value( 'caption_title' ),
					caption_text: value( 'caption_text' ),
					caption_place: value( 'caption_place' ) || 'bottom',
					caption_ground: value( 'caption_ground' ) || 'band',
				};
			},
		},
		video: {
			read: function ( value, form ) {
				var sound = form.elements.namedItem( 'video_sound' );
				var data = {
					// The music waits while it plays (#188).
					video_sound: sound && sound.checked ? 1 : 0,
					// Cropped, or whole over a background: in motion, light
					// or off (#494, #496).
					image_fit: 'cover' === value( 'video_fit' ) ? 'cover' : value( 'video_blur' ) || 'blur',
					// Its lower third, and when it shows (#473).
					caption_title: value( 'video_title' ),
					caption_text: value( 'video_text' ),
					caption_show: value( 'video_show' ) || 'start',
					// Its subtitles (#474); 0 is none.
					subtitle_id: Number( value( 'subtitle_id' ) ) || 0,
					subtitle_color: value( 'subtitle_color' ) || 'white',
					subtitle_size: value( 'subtitle_size' ) || 'normal',
					subtitle_when: value( 'subtitle_when' ) || 'always',
				};
				// The opening card lies on its own gradient.
				data.caption_ground = 'card' === data.caption_show ? 'band' : value( 'video_ground' ) || 'band';
				return data;
			},
			fill: function ( form, item, set, screen ) {
				set( 'video_fit', 'cover' === item.image_fit ? 'cover' : 'whole' );
				set( 'video_blur', 'cover' === item.image_fit ? 'blur' : item.image_fit || 'blur' );
				set( 'video_title', item.caption_title );
				set( 'video_text', item.caption_text );
				set( 'video_ground', item.caption_ground || 'band' );
				set( 'video_show', item.caption_show || 'start' );
				set( 'subtitle_color', item.subtitle_color || 'white' );
				set( 'subtitle_size', item.subtitle_size || 'normal' );
				set( 'subtitle_when', item.subtitle_when || 'always' );
				screen.subtitle( form, item.subtitle_id || 0, item.subtitle_name || '', !! item.subtitle_match );
			},
		},
		pdf: {
			// Its pages, drawn on the site (#650), and how they fit the screen.
			read: function ( value ) {
				return { image_fit: 'cover' === value( 'pdf_fit' ) ? 'cover' : 'contain' };
			},
			fill: function ( form, item, set ) {
				var pages = item.pages || [];
				set( 'pdf_fit', 'cover' === item.image_fit ? 'cover' : 'contain' );
				// The site's seconds are the whole PDF's.
				form.setAttribute( 'data-wc-page-seconds', String( pages.length ? Math.round( ( Number( item.seconds ) || 0 ) / pages.length ) : 0 ) );
				pdfPages( form, pages );
			},
			watch: function ( form ) {
				var duration = form.elements.namedItem( 'duration' );
				if ( duration ) {
					duration.addEventListener( 'input', function () {
						pdfTotal( form );
					} );
				}
			},
		},
		page: {
			read: function ( value ) {
				return { reload: Number( value( 'reload' ) ) || 0 };
			},
			add: function ( field ) {
				return { url: field( 'url' ) };
			},
			// A page saved before an online video was its own kind may hold
			// a video's address (#652): it still plays, and the form says so.
			fill: function ( form, item ) {
				form.querySelector( '[data-wc-stream-address]' ).hidden = ! item.stream_address;
			},
		},
		stream: {
			// Its address, how it ends and its sound (#652).
			read: function ( value, form ) {
				var sound = form.elements.namedItem( 'video_sound' );
				return {
					url: value( 'stream_url' ),
					stream_end: value( 'stream_end' ) || 'video',
					// Only a playlist plays by turns (#732).
					stream_turn: playlistAddress( value( 'stream_url' ) ) ? value( 'stream_turn' ) || 'whole' : 'whole',
					video_sound: sound && sound.checked ? 1 : 0,
				};
			},
			add: function ( field ) {
				return { url: field( 'url' ) };
			},
			fill: function ( form, item, set ) {
				// A check shown for the item opened before is not this one's (#728).
				var check = form.querySelector( '[data-wc-stream-check]' );
				if ( check ) {
					check.hidden = true;
				}
				set( 'stream_url', item.url );
				set( 'stream_end', item.stream_end || 'video' );
				set( 'stream_turn', item.stream_turn || 'whole' );
				turnChoice( form );
			},
			watch: function ( form ) {
				var address = form.querySelector( 'input[name="stream_url"]' );
				if ( address ) {
					address.addEventListener( 'input', function () {
						turnChoice( form );
					} );
				}
			},
		},
		link: {
			// A link card's fields carry their own names in the rules form,
			// apart from an image's text (#180).
			read: function ( value ) {
				return { url: value( 'link_url' ), caption_title: value( 'link_title' ), caption_text: value( 'link_text' ) };
			},
			add: function ( field ) {
				return { url: field( 'url' ), caption_title: field( 'caption_title' ), caption_text: field( 'caption_text' ) };
			},
			fill: function ( form, item, set ) {
				set( 'link_url', item.url );
				set( 'link_title', item.caption_title );
				set( 'link_text', item.caption_text );
			},
		},
		figures: {
			read: function ( value ) {
				return { caption_title: value( 'figures_title' ) };
			},
			add: function ( field ) {
				return { caption_title: field( 'caption_title' ) };
			},
			fill: function ( form, item, set ) {
				set( 'figures_title', item.caption_title );
			},
		},
		agenda: {
			// Without Free Form Certificate its fields are not drawn, and what
			// is stored is kept (#477).
			read: function ( value, form ) {
				return form.querySelector( '[data-wc-agenda-rules]' ) ? agendaFields( form, 'agenda_title' ) : {};
			},
			add: function ( field, form ) {
				return agendaFields( form, 'caption_title' );
			},
			fill: function ( form, item ) {
				fillAgenda( form, item );
			},
			watch: function ( form ) {
				watchAgenda( form );
			},
		},
		text: {
			// Text only (#475), named apart in the rules form.
			read: function ( value ) {
				return { caption_title: value( 'text_title' ), caption_text: value( 'text_text' ) };
			},
			add: function ( field ) {
				return { caption_title: field( 'caption_title' ), caption_text: field( 'caption_text' ) };
			},
			fill: function ( form, item, set ) {
				set( 'text_title', item.caption_title );
				set( 'text_text', item.caption_text );
			},
		},
		countdown: {
			// A countdown's fields carry their own names in the rules form (#196).
			read: function ( value, form ) {
				return countdownFields( form, 'countdown_' );
			},
			add: function ( field, form ) {
				return countdownFields( form, '' );
			},
			fill: function ( form, item, set ) {
				set( 'countdown_caption_title', item.caption_title );
				set( 'countdown_caption_text', item.caption_text );
				// A datetime-local input reads `Y-m-dTH:i`.
				set( 'countdown_at', item.countdown_at ? String( item.countdown_at ).replace( ' ', 'T' ).slice( 0, 16 ) : '' );
				set( 'countdown_show', item.countdown_show || 'd' );
			},
		},
		post: {
			read: function ( value, form ) {
				return postFields( form );
			},
		},
		ticker: {
			// The headlines of the latest posts (#476) and of feeds (#648).
			read: function ( value, form ) {
				return tickerFields( form );
			},
			add: function ( field, form ) {
				return tickerFields( form );
			},
			fill: function ( form, item, set, screen ) {
				fillTicker( form, screen.feed, item, screen.choices );
			},
			watch: function ( form, feed, choices ) {
				watchTicker( form, feed, choices );
			},
		},
		music: {
			// Saved to the file in the Media Library (#121).
			read: function ( value ) {
				return { track_title: value( 'track_title' ), track_artist: value( 'track_artist' ), track_album: value( 'track_album' ) };
			},
		},
	};

	/**
	 * The rules a form says, as the REST route takes them.
	 *
	 * @param {HTMLFormElement} form  The item's rules form.
	 * @param {string}          kind  The item's kind.
	 * @param {?Object}         kinds `config.kinds`.
	 * @return {Object} The fields.
	 */
	function rules( form, kind, kinds ) {
		var can = about( kinds, kind );
		var value = function ( name ) {
			var input = form.elements.namedItem( name );
			return input ? String( input.value ).trim() : '';
		};
		var weekdays = 0;
		form.querySelectorAll( 'input[name="weekdays"]:checked' ).forEach( function ( box ) {
			weekdays += 1 << Number( box.value );
		} );
		var panels = [];
		form.querySelectorAll( 'input[name="panels"]:checked' ).forEach( function ( box ) {
			panels.push( Number( box.value ) );
		} );
		var data = {
			starts_on: value( 'starts_on' ),
			ends_on: value( 'ends_on' ),
			time_from: value( 'time_from' ),
			time_to: value( 'time_to' ),
			weekdays: weekdays || EVERY_DAY,
			panels: panels.join( ',' ),
			play_when: value( 'play_when' ) || 'always',
		};
		// N counts only for "at least N waiting" (#189).
		data.waiting_min = 'busy' === data.play_when ? Number( value( 'waiting_min' ) ) || 0 : 0;
		if ( can.frequency ) {
			// N counts only off normal (#198).
			data.frequency = value( 'frequency' ) || 'normal';
			data.frequency_every = 'normal' === data.frequency ? 0 : Number( value( 'frequency_every' ) ) || 0;
		}
		if ( can.timed ) {
			data.duration = '' === value( 'duration' ) ? '' : Number( value( 'duration' ) );
		}
		if ( can.card ) {
			// Beside or over its picture, and what over does without one (#472).
			data.card_style = value( 'card_style' ) || 'card';
			data.card_fallback = 'over' === data.card_style ? value( 'card_fallback' ) || 'plain' : 'plain';
		}
		if ( can.card_image ) {
			// 0 is none: a page's own picture (#154), no picture or no background.
			data.card_image = Number( value( 'card_image' ) ) || 0;
		}
		if ( OWN[ kind ] ) {
			Object.assign( data, OWN[ kind ].read( value, form ) );
		}
		return data;
	}

	/**
	 * The screen's controller.
	 *
	 * @param {Object}   env          What it runs against.
	 * @param {Window}   env.window   The window.
	 * @param {Object}   env.config   `waitcastContent`: rest, search, nonce, locations, limit, types, kinds.
	 * @param {Function} env.fetch    fetch().
	 * @param {?Function} env.media   `wp.media`, or null without the picker.
	 * @param {Function} [env.grab]   One frame of a stream as a Blob; {@see grab}.
	 * @return {Object} The controller.
	 */
	function createScreen( env ) {
		var win = env.window;
		var doc = win.document;
		var config = env.config || {};
		var rootEl = doc.querySelector( '[data-wc-content]' );
		var locale = doc.documentElement.lang || undefined;
		var location = null;
		var items = [];
		var frameOf = env.grab || function ( stream ) {
			return grab( doc, stream );
		};

		function q( selector ) {
			return rootEl.querySelector( selector );
		}

		function text( name ) {
			var el = q( '[data-wc-string="' + name + '"]' );
			return el ? el.textContent.trim() : '';
		}

		function status( message ) {
			q( '[data-wc-status]' ).textContent = message || '';
		}

		function error( message ) {
			var box = q( '[data-wc-error]' );
			box.hidden = ! message;
			q( '[data-wc-error-text]' ).textContent = message || '';
		}

		/**
		 * Call a route as the signed-in manager.
		 *
		 * @param {string} path      Route under the namespace, or a whole address.
		 * @param {Object} [options] method and body.
		 * @return {Promise<{ok: boolean, status: number, data: *}>} The answer.
		 */
		function api( path, options ) {
			var opts = options || {};
			return Rest.request( /^https?:/.test( path ) ? path : config.rest + path, {
				method: opts.method,
				body: opts.body,
				nonce: config.nonce,
				fetch: env.fetch,
			} );
		}

		/**
		 * Show a refused answer: the site's message, or that it did not
		 * answer, and the field it names marked in the form given.
		 *
		 * @param {Object}  answer The answer.
		 * @param {?Element} form  The form the request came from.
		 * @return {boolean} Whether it was refused.
		 */
		function refused( answer, form ) {
			if ( answer.ok ) {
				return false;
			}
			error( answer.data && answer.data.message ? answer.data.message : text( 'failed' ) );
			var column = answer.data && answer.data.data ? answer.data.data.column : '';
			if ( form && column ) {
				var field = form.elements.namedItem( column );
				( ALIASES[ column ] || [] ).forEach( function ( name ) {
					// A link card's and the figures' rules name their columns
					// apart (#180, #186): the one in use is the one enabled.
					var alias = form.elements.namedItem( name );
					if ( ( ! field || field.disabled ) && alias && ! alias.disabled ) {
						field = alias;
					}
				} );
				if ( field && field.setAttribute ) {
					field.setAttribute( 'aria-invalid', 'true' );
					field.focus();
				}
			}
			return true;
		}

		function current() {
			return ( config.locations || [] ).find( function ( entry ) {
				return entry.id === location;
			} ) || null;
		}

		/**
		 * Read the location's list again and draw it.
		 *
		 * @return {Promise<void>} Settles when drawn.
		 */
		function load() {
			return api( 'content?location_id=' + location ).then( function ( answer ) {
				if ( refused( answer, null ) ) {
					return;
				}
				items = answer.data.items || [];
				draw( answer.data );
			} );
		}

		function draw( data ) {
			[ 'screen', 'ticker', 'music' ].forEach( function ( list ) {
				var el = q( '[data-wc-list="' + list + '"]' );
				if ( ! el ) {
					return;
				}
				var mine = items.filter( function ( item ) {
					return listOf( item, config.kinds ) === list;
				} );
				el.replaceChildren.apply( el, mine.map( function ( item, index ) {
					return row( item, index, mine.length );
				} ) );
				q( '[data-wc-empty="' + list + '"]' ).hidden = mine.length > 0;
			} );
			empty();
			var limit = Number( data.limit ) || Number( config.limit ) || 0;
			var usage = q( '[data-wc-usage]' );
			if ( ! usage.hasAttribute( 'data-wc-pattern' ) ) {
				usage.setAttribute( 'data-wc-pattern', usage.textContent.trim() );
			}
			usage.textContent = usage.getAttribute( 'data-wc-pattern' )
				.replace( '{{used}}', size( data.bytes, locale ) )
				.replace( '{{limit}}', size( limit, locale ) );
			q( '[data-wc-meter]' ).style.width = Math.min( 100, limit ? ( data.bytes / limit ) * 100 : 0 ) + '%';
			q( '[data-wc-over]' ).hidden = ! data.over_limit;
		}

		/**
		 * Hide the screen list's and the ticker's empty notes while each
		 * has items or a new one.
		 */
		function empty() {
			[ [ 'screen', '[data-wc-drafts]' ], [ 'ticker', '[data-wc-ticker-drafts]' ] ].forEach( function ( pair ) {
				var note = q( '[data-wc-empty="' + pair[ 0 ] + '"]' );
				var drafts = q( pair[ 1 ] );
				if ( ! note ) {
					return;
				}
				note.hidden = items.some( function ( item ) {
					return listOf( item, config.kinds ) === pair[ 0 ];
				} ) || ( !! drafts && drafts.children.length > 0 );
			} );
		}

		/**
		 * One item's row from the template.
		 *
		 * @param {Object} item  The item.
		 * @param {number} index Its place in its list.
		 * @param {number} count How many its list holds.
		 * @return {Element} The row.
		 */
		function row( item, index, count ) {
			var can = about( config.kinds, item.kind );
			var li = q( 'template[data-wc-item]' ).content.firstElementChild.cloneNode( true );
			li.setAttribute( 'data-wc-id', String( item.id ) );
			li.querySelectorAll( '[data-wc-kind]' ).forEach( function ( el ) {
				el.hidden = el.getAttribute( 'data-wc-kind' ) !== item.kind;
			} );
			li.querySelector( '[data-wc-title]' ).textContent = [ item.title || item.url || '', item.track_artist || '' ].filter( Boolean ).join( ' · ' );
			li.querySelectorAll( '[data-wc-label]' ).forEach( function ( el ) {
				// A track's rules also edit its details (#121).
				el.hidden = !! can.track !== ( 'music' === el.getAttribute( 'data-wc-label' ) );
			} );
			var seconds = li.querySelector( '[data-wc-seconds]' );
			seconds.textContent = seconds.textContent.trim().replace( '{{seconds}}', String( item.seconds ) );
			// A kind without a duration, the ticker, runs beside the screen
			// for no set time (#476).
			seconds.hidden = ! can.duration;
			var bytes = li.querySelector( '[data-wc-size]' );
			bytes.textContent = item.bytes > 0 ? size( item.bytes, locale ) : '';
			bytes.hidden = ! ( item.bytes > 0 );
			li.querySelector( '[data-wc-ruled]' ).hidden = ! ruled( item );
			var privacy = 'boolean' === typeof item.panels_only;
			li.querySelector( '[data-wc-private]' ).hidden = ! ( privacy && item.panels_only );
			li.querySelector( '[data-wc-public]' ).hidden = ! ( privacy && ! item.panels_only );
			li.querySelector( '[data-wc-card]' ).hidden = ! item.card;
			li.querySelector( '[data-wc-embed]' ).hidden = ! item.embed;
			var only = li.querySelector( '[data-wc-only]' );
			var names = scope( item, only.getAttribute( 'data-wc-removed' ) );
			only.textContent = names.length ? only.textContent.trim().replace( '{{panels}}', names.join( ', ' ) ) : '';
			only.hidden = 0 === names.length;
			li.classList.toggle( 'is-only', names.length > 0 );
			var sync = li.querySelector( '[data-wc-sync]' );
			var text = sync.getAttribute( 'data-wc-sync' );
			var groups = partial( item, ( current() || {} ).groups, config.kinds );
			sync.textContent = groups.map( function ( group ) {
				return text.replace( '{{marked}}', String( group.marked ) ).replace( '{{count}}', String( group.count ) ).replace( '{{group}}', group.label );
			} ).join( ' ' );
			sync.hidden = 0 === groups.length;
			li.querySelector( '[data-wc-move="-1"]' ).disabled = 0 === index;
			li.querySelector( '[data-wc-move="1"]' ).disabled = index === count - 1;

			var form = li.querySelector( '[data-wc-rules]' );
			fillRules( form, item );
			form.querySelector( '[data-wc-frequency]' ).addEventListener( 'change', function () {
				frequencyField( form );
			} );
			form.querySelector( '[data-wc-play-when]' ).addEventListener( 'change', function () {
				waitingField( form );
			} );
			form.querySelectorAll( 'input[name="card_style"]' ).forEach( function ( radio ) {
				radio.addEventListener( 'change', function () {
					cardField( form );
				} );
			} );
			form.querySelectorAll( 'input[name="video_show"], input[name="video_fit"]' ).forEach( function ( radio ) {
				radio.addEventListener( 'change', function () {
					videoField( form );
				} );
			} );
			if ( OWN[ item.kind ] && OWN[ item.kind ].watch ) {
				OWN[ item.kind ].watch( form, q( 'template[data-wc-feed-row]' ), choices() );
			}
			li.querySelector( '[data-wc-move="-1"]' ).addEventListener( 'click', function () {
				move( item, -1, this );
			} );
			li.querySelector( '[data-wc-move="1"]' ).addEventListener( 'click', function () {
				move( item, 1, this );
			} );
			var toggle = li.querySelector( '[data-wc-toggle]' );
			toggle.addEventListener( 'click', function () {
				form.hidden = ! form.hidden;
				toggle.setAttribute( 'aria-expanded', String( ! form.hidden ) );
			} );
			li.querySelector( '[data-wc-remove]' ).addEventListener( 'click', function () {
				remove( item );
			} );
			wireProtect( item, li, privacy && ! item.panels_only );

			form.addEventListener( 'submit', function ( event ) {
				event.preventDefault();
				save( item, form );
			} );
			wirePicture( item, form );
			wireSubtitle( form );
			return li;
		}

		/**
		 * Wire Make panels only (#255): the button opens the warning, and
		 * only its own button there moves the file.
		 *
		 * @param {Object}  item  The item.
		 * @param {Element} li    The item's row.
		 * @param {boolean} offer Whether the file may be moved.
		 */
		function wireProtect( item, li, offer ) {
			var button = li.querySelector( '[data-wc-protect]' );
			var ask = li.querySelector( '[data-wc-protect-ask]' );
			button.hidden = ! offer;
			button.addEventListener( 'click', function () {
				ask.hidden = ! ask.hidden;
				button.setAttribute( 'aria-expanded', String( ! ask.hidden ) );
			} );
			ask.querySelector( '[data-wc-protect-no]' ).addEventListener( 'click', function () {
				ask.hidden = true;
				button.setAttribute( 'aria-expanded', 'false' );
			} );
			ask.querySelector( '[data-wc-protect-yes]' ).addEventListener( 'click', function ( event ) {
				event.currentTarget.disabled = true;
				protect( item );
			} );
		}

		/**
		 * Wire a rules form's picture buttons; Capture shows only where the
		 * browser can share a screen.
		 *
		 * @param {Object}  item The item.
		 * @param {Element} form The rules form.
		 */
		function wirePicture( item, form ) {
			var choose = form.querySelector( '[data-wc-picture-choose]' );
			var capture = form.querySelector( '[data-wc-picture-capture]' );
			choose.hidden = ! env.media;
			choose.addEventListener( 'click', function () {
				choosePicture( form, choose );
			} );
			// Only a kind with a preview, a page, has something to capture.
			capture.hidden = ! canCapture( win ) || ! about( config.kinds, item.kind ).preview;
			capture.addEventListener( 'click', function () {
				capturePicture( item, form );
			} );
			form.querySelector( '[data-wc-picture-reset]' ).addEventListener( 'click', function () {
				picture( form, 0, '' );
			} );
		}

		/**
		 * The names of the panels an item is kept to, none when it plays on
		 * every panel (#123). A panel no longer paired keeps a place, named
		 * as removed, so an item left playing nowhere says so.
		 *
		 * @param {Object} item    The item.
		 * @param {string} removed The name of a panel no longer paired.
		 * @return {string[]} The names.
		 */
		function scope( item, removed ) {
			var panels = ( current() || {} ).panels || [];
			var names = [];
			String( item.panels || '' ).split( ',' ).filter( Boolean ).map( Number ).forEach( function ( id ) {
				var panel = panels.find( function ( entry ) {
					return entry.id === id;
				} );
				var name = panel ? panel.label : removed;
				if ( names.indexOf( name ) === -1 ) {
					names.push( name );
				}
			} );
			return names;
		}

		/**
		 * Show the N field only for "at least N waiting" (#189).
		 *
		 * @param {HTMLFormElement} form The item's rules form.
		 */
		function waitingField( form ) {
			var field = form.querySelector( '[data-wc-waiting-field]' );
			var select = form.querySelector( '[data-wc-play-when]' );
			if ( ! field || ! select ) {
				return;
			}
			field.hidden = 'busy' !== select.value;
			field.querySelector( 'input' ).disabled = field.hidden;
		}

		/**
		 * Ask what a card without an image of its own does only when it lies
		 * over the image (#472).
		 *
		 * @param {HTMLFormElement} form The item's rules form.
		 */
		function cardField( form ) {
			var field = form.querySelector( '[data-wc-card-fallback]' );
			var style = form.elements.namedItem( 'card_style' );
			if ( ! field || ! style ) {
				return;
			}
			field.hidden = 'over' !== style.value;
			field.querySelectorAll( 'input' ).forEach( function ( input ) {
				input.disabled = field.hidden;
			} );
		}

		/**
		 * Ask for a video's text background only while the text lies over
		 * the playing video; the opening card has its own gradient (#473).
		 *
		 * @param {HTMLFormElement} form The item's rules form.
		 */
		function videoField( form ) {
			var field = form.querySelector( '[data-wc-video-ground]' );
			var show = form.elements.namedItem( 'video_show' );
			if ( ! field || ! show ) {
				return;
			}
			var can = about( config.kinds, form.getAttribute( 'data-wc-item-kind' ) );
			// A ground under a caption that has a moment to show (#473).
			field.hidden = -1 === ( can.caption || [] ).indexOf( 'show' ) || 'card' === show.value;
			field.querySelectorAll( 'input' ).forEach( function ( input ) {
				input.disabled = field.hidden;
			} );
			// The blurred background only fills the room a whole video
			// leaves (#496).
			var blur = form.querySelector( '[data-wc-video-blur]' );
			var fit = form.elements.namedItem( 'video_fit' );
			if ( blur && fit ) {
				// Its fieldset is the video's own, so only the fit decides.
				blur.hidden = 'cover' === fit.value;
			}
		}

		/**
		 * Show N only off normal, named and bounded by the mode (#198).
		 *
		 * @param {HTMLFormElement} form The item's rules form.
		 */
		function frequencyField( form ) {
			var field = form.querySelector( '[data-wc-frequency-field]' );
			var select = form.querySelector( '[data-wc-frequency]' );
			if ( ! field || ! select ) {
				return;
			}
			var mode = select.value;
			var input = field.querySelector( 'input' );
			field.hidden = 'normal' === mode || ! about( config.kinds, form.getAttribute( 'data-wc-item-kind' ) ).frequency;
			input.disabled = field.hidden;
			input.max = field.getAttribute( 'less' === mode ? 'data-max-less' : 'data-max-more' ) || '';
			field.querySelectorAll( '[data-wc-frequency-label]' ).forEach( function ( label ) {
				label.hidden = label.getAttribute( 'data-wc-frequency-label' ) !== mode;
			} );
		}

		function fillRules( form, item ) {
			var can = about( config.kinds, item.kind );
			form.setAttribute( 'data-wc-item-kind', item.kind );
			// `data-wc-can` names a capability more than one kind has (#655),
			// `data-wc-for` the kinds whose own field it is.
			form.querySelectorAll( '[data-wc-for], [data-wc-can]' ).forEach( function ( el ) {
				var shown = el.hasAttribute( 'data-wc-can' ) ? !! can[ el.getAttribute( 'data-wc-can' ) ] : el.getAttribute( 'data-wc-for' ).split( ' ' ).indexOf( item.kind ) !== -1;
				el.hidden = ! shown;
				el.querySelectorAll( 'input' ).forEach( function ( input ) {
					input.disabled = ! shown;
				} );
			} );
			var set = function ( name, value ) {
				var input = form.elements.namedItem( name );
				if ( input ) {
					input.value = null === value || undefined === value ? '' : String( value );
				}
			};
			set( 'duration', item.duration );
			set( 'track_title', item.track_title );
			set( 'track_artist', item.track_artist );
			set( 'track_album', item.track_album );
			set( 'reload', item.reload || 0 );
			set( 'image_fit', item.image_fit || 'contain' );
			set( 'caption_title', item.caption_title );
			set( 'caption_text', item.caption_text );
			set( 'caption_place', item.caption_place || 'bottom' );
			set( 'caption_ground', item.caption_ground || 'band' );
			set( 'card_style', item.card_style || 'card' );
			set( 'card_fallback', item.card_fallback || 'plain' );
			set( 'starts_on', item.starts_on );
			set( 'ends_on', item.ends_on );
			set( 'time_from', item.time_from ? String( item.time_from ).slice( 0, 5 ) : '' );
			set( 'time_to', item.time_to ? String( item.time_to ).slice( 0, 5 ) : '' );
			set( 'play_when', item.play_when || 'always' );
			var sound = form.elements.namedItem( 'video_sound' );
			if ( sound ) {
				sound.checked = 1 === Number( item.video_sound );
			}
			set( 'waiting_min', item.waiting_min || '' );
			waitingField( form );
			set( 'frequency', item.frequency || 'normal' );
			set( 'frequency_every', item.frequency_every || '' );
			frequencyField( form );
			cardField( form );
			if ( OWN[ item.kind ] && OWN[ item.kind ].fill ) {
				OWN[ item.kind ].fill( form, item, set, { subtitle: subtitle, feed: q( 'template[data-wc-feed-row]' ), choices: choices() } );
			}
			videoField( form );
			if ( can.card_image ) {
				picture( form, item.card_image || 0, item.card_image_url || '' );
			}
			if ( can.latest ) {
				// A fixed post has no count or categories to edit.
				form.querySelectorAll( '[data-wc-latest]' ).forEach( function ( el ) {
					el.hidden = null !== item.post_id && undefined !== item.post_id;
					el.querySelectorAll( 'input' ).forEach( function ( input ) {
						input.disabled = el.hidden;
					} );
				} );
				set( 'post_count', item.post_count || '' );
				set( 'post_offset', item.post_offset || 0 );
				set( 'post_days', item.post_days || 0 );
				var categories = String( item.post_categories || '' ).split( ',' ).filter( Boolean ).map( Number );
				form.querySelectorAll( 'input[name="post_categories"]' ).forEach( function ( box ) {
					box.checked = categories.indexOf( Number( box.value ) ) !== -1;
				} );
				var show = Number( item.post_show ) || 0;
				form.querySelectorAll( 'input[name="post_show"]' ).forEach( function ( box ) {
					box.checked = 0 !== ( show & Number( box.value ) );
				} );
			}
			var days = Number( item.weekdays ) || EVERY_DAY;
			form.querySelectorAll( 'input[name="weekdays"]' ).forEach( function ( box ) {
				// Every day shows as none ticked: the simple case stays empty.
				box.checked = days !== EVERY_DAY && 0 !== ( days & ( 1 << Number( box.value ) ) );
			} );
			var chosen = String( item.panels || '' ).split( ',' ).filter( Boolean ).map( Number );
			var place = form.querySelector( '[data-wc-panels]' );
			var panels = ( current() || {} ).panels || [];
			form.querySelector( '[data-wc-panels-field]' ).hidden = 0 === panels.length;
			place.replaceChildren.apply( place, panels.map( function ( panel ) {
				var label = doc.createElement( 'label' );
				var box = doc.createElement( 'input' );
				box.type = 'checkbox';
				box.name = 'panels';
				box.value = String( panel.id );
				box.checked = chosen.indexOf( panel.id ) !== -1;
				label.appendChild( box );
				label.appendChild( doc.createTextNode( ' ' + panel.label ) );
				return label;
			} ) );
		}

		/**
		 * Show a page's card picture in its form: the chosen one, or the
		 * page's own when the id is 0.
		 *
		 * @param {Element} form The rules form.
		 * @param {number}  id   The attachment, or 0.
		 * @param {string}  url  Its address, or empty.
		 */
		function picture( form, id, url ) {
			var chosen = Number( id ) > 0;
			form.elements.namedItem( 'card_image' ).value = chosen ? String( id ) : '';
			var preview = form.querySelector( '[data-wc-picture-preview]' );
			preview.hidden = ! ( chosen && url );
			preview.src = chosen && url ? url : '';
			var kind = form.getAttribute( 'data-wc-item-kind' ) || 'page';
			form.querySelectorAll( '[data-wc-picture-label]' ).forEach( function ( el ) {
				var label = el.getAttribute( 'data-wc-picture-label' );
				el.hidden = 'chosen' === label ? ! chosen : chosen || label !== kind;
			} );
			form.querySelector( '[data-wc-picture-reset]' ).hidden = ! chosen;
		}

		/**
		 * Show a video's subtitle file (#474): its name, and the note that it
		 * was found by the video's name, which asks for nothing.
		 *
		 * @param {Element} form  The rules form.
		 * @param {number}  id    The file, 0 for none.
		 * @param {string}  name  Its file name.
		 * @param {boolean} match Whether it is named as the video is.
		 */
		function subtitle( form, id, name, match ) {
			var field = form.querySelector( '[data-wc-subtitles]' );
			if ( ! field ) {
				return;
			}
			var chosen = Number( id ) > 0;
			form.elements.namedItem( 'subtitle_id' ).value = chosen ? String( id ) : '';
			field.querySelector( '[data-wc-subtitle-name]' ).textContent = chosen ? name : '';
			field.querySelector( '[data-wc-subtitle-chosen]' ).hidden = ! chosen;
			field.querySelector( '[data-wc-subtitle-none]' ).hidden = chosen;
			field.querySelector( '[data-wc-subtitle-match]' ).hidden = ! ( chosen && match );
			field.querySelector( '[data-wc-subtitle-remove]' ).hidden = ! chosen;
		}

		/**
		 * Wire a rules form's subtitle buttons: choose a file from the Media
		 * Library, a choice by hand, or remove it.
		 *
		 * @param {Element} form The rules form.
		 */
		function wireSubtitle( form ) {
			var field = form.querySelector( '[data-wc-subtitles]' );
			if ( ! field ) {
				return;
			}
			var choose = field.querySelector( '[data-wc-subtitle-choose]' );
			choose.hidden = ! env.media;
			choose.addEventListener( 'click', function () {
				if ( ! env.media ) {
					return;
				}
				var frame = env.media( {
					title: choose.textContent.trim(),
					button: { text: choose.textContent.trim() },
					multiple: false,
					library: { type: SUBTITLE_TYPES },
				} );
				frame.on( 'select', function () {
					var picked = frame.state().get( 'selection' ).first().toJSON();
					subtitle( form, picked.id, picked.filename || picked.title || '', false );
				} );
				frame.open();
			} );
			field.querySelector( '[data-wc-subtitle-remove]' ).addEventListener( 'click', function () {
				subtitle( form, 0, '', false );
			} );
		}

		/**
		 * Pick a page's card picture from the Media Library.
		 *
		 * @param {Element} form   The rules form.
		 * @param {Element} button The Choose button, whose label titles the frame.
		 */
		function choosePicture( form, button ) {
			if ( ! env.media ) {
				return;
			}
			var frame = env.media( {
				title: button.textContent.trim(),
				button: { text: button.textContent.trim() },
				multiple: false,
				library: { type: PICTURE_TYPES },
			} );
			frame.on( 'select', function () {
				var chosen = frame.state().get( 'selection' ).first().toJSON();
				var sizes = chosen.sizes || {};
				picture( form, chosen.id, ( sizes.medium || sizes.full || chosen ).url || '' );
			} );
			frame.open();
		}

		/**
		 * Capture a page's card picture from a tab or window the manager
		 * shares, and keep it in the Media Library. A cancelled share says
		 * nothing.
		 *
		 * @param {Object}  item The item.
		 * @param {Element} form The rules form.
		 * @return {Promise<void>} Settles when done.
		 */
		function capturePicture( item, form ) {
			error( '' );
			var devices = win.navigator.mediaDevices;
			return devices.getDisplayMedia( { video: true, audio: false } ).then( function ( stream ) {
				return frameOf( stream );
			} ).then( function ( blob ) {
				// The picture the form shows now, unsaved or not: the site lets
				// it go when it is an earlier capture nothing shows (#160).
				var replaces = Number( form.elements.namedItem( 'card_image' ).value ) || 0;
				var query = [];
				if ( item.url ) {
					query.push( 'page=' + encodeURIComponent( item.url ) );
				}
				if ( replaces > 0 ) {
					query.push( 'replaces=' + replaces );
				}
				var address = config.rest + 'content/capture' + ( query.length ? '?' + query.join( '&' ) : '' );
				return Rest.request( address, { method: 'POST', body: blob, type: 'image/jpeg', nonce: config.nonce, fetch: env.fetch } );
			} ).then( function ( answer ) {
				if ( refused( answer, null ) ) {
					return;
				}
				picture( form, answer.data.id, answer.data.url );
				status( text( 'captured' ) );
			}, function ( reason ) {
				if ( reason && 'NotAllowedError' === reason.name ) {
					return;
				}
				error( text( 'capture_failed' ) );
			} );
		}

		/**
		 * Add items in turn, stopping at the first refusal, then redraw.
		 *
		 * @param {Array<Object>} bodies The items to add.
		 * @param {?Element}      form   The form they came from.
		 * @return {Promise<void>} Settles when redrawn.
		 */
		function add( bodies, form ) {
			var framed = '';
			error( '' );
			return bodies.reduce( function ( chain, body ) {
				return chain.then( function ( stop ) {
					if ( stop ) {
						return true;
					}
					return api( 'content?location_id=' + location, { method: 'POST', body: body } ).then( function ( answer ) {
						var stop = refused( answer, form );
						framed = framed || framing( answer );
						return stop;
					} );
				} );
			}, Promise.resolve( false ) ).then( function ( stopped ) {
				if ( ! stopped ) {
					status( text( framed || 'saved' ) );
				}
				return load();
			} );
		}

		/**
		 * Open the Media Library's picker for a list.
		 *
		 * @param {Element} button The list's add button.
		 */
		function pick( button ) {
			var list = button.getAttribute( 'data-wc-add' );
			if ( ! env.media ) {
				return;
			}
			var frame = env.media( {
				title: button.getAttribute( 'data-wc-frame-title' ),
				button: { text: button.getAttribute( 'data-wc-frame-button' ) },
				multiple: true,
				library: { type: ( config.types || {} )[ list ] },
			} );
			frame.on( 'select', function () {
				var chosen = frame.state().get( 'selection' ).toJSON();
				add( chosen.map( function ( attachment ) {
					return {
						kind: fileKind( attachment.mime, list, config.kinds ),
						attachment_id: attachment.id,
					};
				} ), null );
			} );
			frame.open();
		}

		/**
		 * This location's screen items, in their order, as a ticker's form
		 * lists them (#675): each one's id and what the list calls it.
		 *
		 * @return {Object[]} `id` and `title` of each.
		 */
		function choices() {
			return items.filter( function ( entry ) {
				return 'screen' === listOf( entry, config.kinds );
			} ).map( function ( entry ) {
				return { id: Number( entry.id ), title: String( entry.title || entry.filename || entry.url || '#' + entry.id ) };
			} );
		}

		/**
		 * Move an item one place within its list, as the locations' lists do
		 * (#683): the row moves at once and keeps focus, the list is busy
		 * until the site answers, a refusal puts it back. The order sent is
		 * the one on screen, so a click while a move saves is ignored rather
		 * than sending an order read before it.
		 *
		 * @param {Object}   item     The item.
		 * @param {number}   step     -1 or 1.
		 * @param {?Element} [button] The button pressed, to keep focus on.
		 * @return {Promise<boolean>} Whether the move was saved.
		 */
		function move( item, step, button ) {
			var mine = listOf( item, config.kinds );
			var el = q( '[data-wc-list="' + mine + '"]' );
			if ( el && el.getAttribute( 'aria-busy' ) === 'true' ) {
				return Promise.resolve( false );
			}
			var list = items.filter( function ( entry ) {
				return listOf( entry, config.kinds ) === mine;
			} );
			var at = list.indexOf( item );
			var to = at + step;
			if ( at < 0 || to < 0 || to >= list.length ) {
				return Promise.resolve( false );
			}
			var before = items;
			var other = list[ to ];
			// A new array: the one read may be shared with whoever answered.
			items = items.slice();
			items.splice( items.indexOf( item ), 1 );
			items.splice( items.indexOf( other ) + ( step > 0 ? 1 : 0 ), 0, item );
			place( el, mine );
			if ( button ) {
				focusMove( el, item, step );
			}
			var ids = [ 'screen', 'ticker', 'music' ].reduce( function ( all, name ) {
				return all.concat( items.filter( function ( entry ) {
					return listOf( entry, config.kinds ) === name;
				} ) );
			}, [] ).map( function ( entry ) {
				return entry.id;
			} );
			error( '' );
			if ( el ) {
				el.setAttribute( 'aria-busy', 'true' );
			}
			return api( 'content/order', { method: 'POST', body: { location_id: location, ids: ids } } ).then( function ( answer ) {
				if ( el ) {
					el.removeAttribute( 'aria-busy' );
				}
				if ( refused( answer, null ) ) {
					items = before;
					place( el, mine );
					return false;
				}
				return true;
			} );
		}

		/**
		 * Put a list's rows in the order of `items` and set its ends.
		 *
		 * @param {?Element} el   The list.
		 * @param {string}   name Its name.
		 */
		function place( el, name ) {
			if ( ! el ) {
				return;
			}
			var mine = items.filter( function ( entry ) {
				return listOf( entry, config.kinds ) === name;
			} );
			mine.forEach( function ( entry, index ) {
				var li = el.querySelector( ':scope > [data-wc-id="' + entry.id + '"]' );
				if ( ! li ) {
					return;
				}
				el.appendChild( li );
				li.querySelector( '[data-wc-move="-1"]' ).disabled = 0 === index;
				li.querySelector( '[data-wc-move="1"]' ).disabled = index === mine.length - 1;
			} );
		}

		/**
		 * Keep focus on the moved row's button, or its other one when the
		 * row reached an end.
		 *
		 * @param {?Element} el   The list.
		 * @param {Object}   item The item moved.
		 * @param {number}   step -1 or 1.
		 */
		function focusMove( el, item, step ) {
			var li = el ? el.querySelector( ':scope > [data-wc-id="' + item.id + '"]' ) : null;
			if ( ! li ) {
				return;
			}
			var same = li.querySelector( '[data-wc-move="' + step + '"]' );
			var back = li.querySelector( '[data-wc-move="' + -step + '"]' );
			( same.disabled ? back : same ).focus();
		}

		function save( item, form ) {
			error( '' );
			form.querySelectorAll( '[aria-invalid]' ).forEach( function ( el ) {
				el.removeAttribute( 'aria-invalid' );
			} );
			return api( 'content/' + item.id, { method: 'POST', body: rules( form, item.kind, config.kinds ) } ).then( function ( answer ) {
				if ( refused( answer, form ) ) {
					return null;
				}
				status( text( framing( answer ) || 'saved' ) );
				return load();
			} );
		}

		/**
		 * The warning for a saved page that refuses a panel's frame, whose card
		 * panels play instead (#52): `framing` for another site's page,
		 * `framing_here` for one this site still refuses (#94), `embedded` for
		 * one whose embeddable version plays instead (#150), empty otherwise.
		 *
		 * @param {{ok: boolean, data: *}} answer The site's answer.
		 * @return {string} The string's key, or empty.
		 */
		function framing( answer ) {
			var value = answer.ok && answer.data ? answer.data.framing : '';
			if ( 'refused' === value ) {
				return 'framing';
			}
			if ( 'embedded' === value ) {
				return 'embedded';
			}
			return 'refused_here' === value ? 'framing_here' : '';
		}

		/**
		 * Show the posts form's fields for the source ticked: the latest
		 * posts, or one post or page.
		 *
		 * @param {Element} form The posts form.
		 */
		function source( form ) {
			var field = form.elements.namedItem( 'source' );
			var value = field && field.value ? field.value : 'latest';
			form.querySelectorAll( '[data-wc-source]' ).forEach( function ( el ) {
				el.hidden = el.getAttribute( 'data-wc-source' ) !== value;
				el.querySelectorAll( 'input, select' ).forEach( function ( input ) {
					input.disabled = el.hidden;
				} );
			} );
			if ( 'one' === value && 0 === form.querySelector( '[data-wc-post-select]' ).options.length ) {
				search( form, '' );
			}
		}

		/**
		 * Fill the post picker with what the site finds for a term: posts
		 * and pages, the latest first when the term is empty.
		 *
		 * @param {Element} form The posts form.
		 * @param {string}  term What was typed.
		 * @return {Promise<void>} Settles when filled.
		 */
		function search( form, term ) {
			var select = form.querySelector( '[data-wc-post-select]' );
			var url = config.search + ( config.search.indexOf( '?' ) === -1 ? '?' : '&' ) +
				'type=post&subtype=post,page&per_page=' + SEARCH_COUNT + '&search=' + encodeURIComponent( term );
			return api( url ).then( function ( answer ) {
				if ( refused( answer, null ) ) {
					return;
				}
				var found = Array.isArray( answer.data ) ? answer.data : [];
				select.replaceChildren.apply( select, found.map( function ( entry ) {
					var option = doc.createElement( 'option' );
					option.value = String( entry.id );
					option.textContent = plain( entry.title );
					return option;
				} ) );
				form.querySelector( '[data-wc-post-none]' ).hidden = found.length > 0;
			} );
		}

		/**
		 * A title as text: the site sends it with HTML entities.
		 *
		 * @param {*} value The title.
		 * @return {string} The text.
		 */
		function plain( value ) {
			var parsed = new win.DOMParser().parseFromString( String( value || '' ), 'text/html' );
			return parsed.documentElement.textContent.trim();
		}

		/**
		 * Add what the posts form says.
		 *
		 * @param {Element} form The posts form.
		 * @return {Promise<void>} Settles when redrawn.
		 */
		function addPosts( form ) {
			var body = Object.assign( { kind: 'post' }, postFields( form ) );
			var select = form.querySelector( '[data-wc-post-select]' );
			if ( ! select.disabled ) {
				body.post_id = Number( select.value ) || '';
			}
			form.querySelectorAll( '[aria-invalid]' ).forEach( function ( el ) {
				el.removeAttribute( 'aria-invalid' );
			} );
			return add( [ body ], form );
		}

		/**
		 * Open or close the Add menu.
		 *
		 * @param {boolean} open Whether it opens.
		 */
		function menu( open ) {
			var button = q( '[data-wc-add-menu]' );
			var options = q( '[data-wc-add-options]' );
			if ( ! button || ! options ) {
				return;
			}
			options.hidden = ! open;
			button.setAttribute( 'aria-expanded', String( open ) );
			if ( open ) {
				var first = options.querySelector( 'button' );
				if ( first ) {
					first.focus();
				}
			}
		}

		/**
		 * Drop the new item, if one is open.
		 */
		function cancel() {
			q( '[data-wc-drafts]' ).replaceChildren();
			var tickers = q( '[data-wc-ticker-drafts]' );
			if ( tickers ) {
				tickers.replaceChildren();
			}
			empty();
		}

		/**
		 * Put a new item at the end of its list, open with its fields: the
		 * screen list, or the ticker's for a headlines ticker (#476).
		 *
		 * @param {string} type `page`, `link`, `figures`, `countdown`, `text`, `agenda`, `latest`, `one` or `ticker`.
		 * @return {?Element} The new item's form.
		 */
		function draft( type ) {
			var posts = 'latest' === type || 'one' === type;
			var template = q( 'template[data-wc-draft-template="' + ( posts ? 'post' : type ) + '"]' );
			if ( ! template ) {
				return null;
			}
			menu( false );
			error( '' );
			var li = template.content.firstElementChild.cloneNode( true );
			var form = li.querySelector( '[data-wc-draft-form]' );
			// One new item at a time, whichever list it joins.
			cancel();
			var place = q( 'ticker' === about( config.kinds, type ).list ? '[data-wc-ticker-drafts]' : '[data-wc-drafts]' );
			place.replaceChildren( li );
			empty();
			li.querySelector( '[data-wc-draft-cancel]' ).addEventListener( 'click', cancel );
			if ( posts ) {
				form.elements.namedItem( 'source' ).value = type;
				var timer = null;
				form.querySelector( '[data-wc-post-search]' ).addEventListener( 'input', function ( event ) {
					win.clearTimeout( timer );
					timer = win.setTimeout( function () {
						search( form, String( event.target.value ).trim() );
					}, SEARCH_DELAY );
				} );
				source( form );
			}
			if ( OWN[ type ] && OWN[ type ].watch ) {
				OWN[ type ].watch( form, q( 'template[data-wc-feed-row]' ), choices() );
			}
			form.addEventListener( 'submit', function ( event ) {
				event.preventDefault();
				submitDraft( form );
			} );
			var first = form.querySelector( 'input:not([type="hidden"]):not([disabled]), select:not([disabled])' );
			if ( first ) {
				first.focus();
			}
			return form;
		}

		/**
		 * Move an item's file to panels only and draw the list again.
		 *
		 * @param {Object} item The item.
		 * @return {Promise<void>} Settles when drawn.
		 */
		function protect( item ) {
			error( '' );
			return api( 'content/media/' + item.attachment_id + '/protect', { method: 'POST', body: {} } ).then( function ( answer ) {
				if ( ! refused( answer, null ) ) {
					status( text( 'protected' ) );
				}
				return load();
			} );
		}

		/**
		 * Add what a new item says; it leaves for its stored row once the
		 * site takes it, and stays open with the field marked otherwise.
		 *
		 * @param {Element} form The new item's form.
		 * @return {Promise<void>} Settles when redrawn.
		 */
		function submitDraft( form ) {
			var kind = form.elements.namedItem( 'kind' ).value;
			var field = function ( name ) {
				return String( form.elements.namedItem( name ).value ).trim();
			};
			// A field the site refused before is asked again.
			form.querySelectorAll( '[aria-invalid]' ).forEach( function ( el ) {
				el.removeAttribute( 'aria-invalid' );
			} );
			// The posts, one or the latest, take the posts form's own add.
			var sent = OWN[ kind ] && OWN[ kind ].add ?
				add( [ Object.assign( { kind: kind }, OWN[ kind ].add( field, form ) ) ], form ) :
				addPosts( form );
			return sent.then( function () {
				if ( q( '[data-wc-error]' ).hidden ) {
					cancel();
				}
			} );
		}

		function remove( item ) {
			error( '' );
			return api( 'content/' + item.id, { method: 'DELETE' } ).then( function ( answer ) {
				if ( ! refused( answer, null ) ) {
					status( text( 'removed' ) );
				}
				return load();
			} );
		}

		/**
		 * Draw the screen for a location.
		 *
		 * @param {number} id The location's id.
		 * @return {Promise<void>} Settles when drawn.
		 */
		function choose( id ) {
			location = id;
			error( '' );
			chosen( true );
			targets();
			[ 'screen', 'music' ].forEach( function ( list ) {
				var order = q( '[data-wc-play-order="' + list + '"]' );
				if ( order ) {
					order.value = 'random' === here()[ ORDER_KEYS[ list ].data ] ? 'random' : 'sequential';
				}
			} );
			return load();
		}

		/**
		 * Show the lists once a location is chosen, and the prompt until
		 * then (#418): with several locations nothing is drawn, read or
		 * saved before the manager picks one, so an edit never lands on a
		 * location chosen for them.
		 *
		 * @param {boolean} yes Whether a location is chosen.
		 */
		function chosen( yes ) {
			rootEl.querySelectorAll( '[data-wc-needs-location]' ).forEach( function ( el ) {
				el.hidden = ! yes;
			} );
			var prompt = q( '[data-wc-location-prompt]' );
			if ( prompt ) {
				prompt.hidden = yes;
			}
			var none = q( '[data-wc-location-none]' );
			if ( yes && none ) {
				none.remove();
			}
		}

		/**
		 * List the other locations to copy to (#500); the card shows only
		 * when there is one.
		 */
		function targets() {
			var card = q( '[data-wc-copy]' );
			var box = q( '[data-wc-copy-targets]' );
			if ( ! card || ! box ) {
				return;
			}
			box.querySelectorAll( 'label' ).forEach( function ( label ) {
				label.remove();
			} );
			var others = ( config.locations || [] ).filter( function ( entry ) {
				return entry.id !== location;
			} );
			others.forEach( function ( entry ) {
				var label = doc.createElement( 'label' );
				var input = doc.createElement( 'input' );
				input.type = 'checkbox';
				input.name = 'copy_to';
				input.value = String( entry.id );
				label.appendChild( input );
				label.appendChild( doc.createTextNode( ' ' + entry.name ) );
				box.appendChild( label );
			} );
			card.hidden = 0 === others.length;
			asking( false );
		}

		/**
		 * Show or close the replace question (#558). While it is open its
		 * two buttons are the card's only actions, so Copy steps aside.
		 *
		 * @param {boolean} open Whether the question shows.
		 */
		function asking( open ) {
			q( '[data-wc-copy-confirm]' ).hidden = ! open;
			var go = q( '[data-wc-copy-go]' );
			if ( go ) {
				go.hidden = open;
			}
		}

		/**
		 * Copy the chosen location's content to the ticked locations (#500).
		 * Replace asks first, in the card: the first call shows the question,
		 * the call from its button sends.
		 *
		 * @param {boolean} confirmed Whether a replace was confirmed.
		 * @return {Promise<boolean>} Whether it was copied.
		 */
		function copy( confirmed ) {
			var to = Array.prototype.map.call( rootEl.querySelectorAll( '[data-wc-copy-targets] input:checked' ), function ( input ) {
				return parseInt( input.value, 10 );
			} );
			var mode = q( '[data-wc-copy-mode]:checked' );
			var replace = !! mode && 'replace' === mode.value;
			var orders = q( '[data-wc-copy-orders]' ).checked;
			error( '' );
			if ( 0 === to.length ) {
				error( text( 'copy_none' ) );
				return Promise.resolve( false );
			}
			if ( replace && ! confirmed ) {
				asking( true );
				q( '[data-wc-copy-yes]' ).focus();
				return Promise.resolve( false );
			}
			asking( false );
			var body = { location_id: location, to: to, mode: replace ? 'replace' : 'add', orders: orders };
			return api( 'content/copy', { method: 'POST', body: body } ).then( function ( answer ) {
				if ( refused( answer, null ) ) {
					return false;
				}
				if ( orders ) {
					var source = here();
					( config.locations || [] ).forEach( function ( entry ) {
						if ( -1 !== to.indexOf( entry.id ) ) {
							entry.order = source.order;
							entry.music = source.music;
						}
					} );
				}
				rootEl.querySelectorAll( '[data-wc-copy-targets] input' ).forEach( function ( input ) {
					input.checked = false;
				} );
				status( text( 'copied' ) );
				return true;
			} );
		}

		/**
		 * The chosen location's entry of the page's data.
		 *
		 * @return {Object} The location, or an empty object.
		 */
		function here() {
			return ( config.locations || [] ).find( function ( entry ) {
				return entry.id === location;
			} ) || {};
		}

		/**
		 * Save how one of the location's lists plays, the screen list (#192)
		 * or the music (#194); a refusal puts the stored value back.
		 *
		 * @param {string} list  `screen` or `music`.
		 * @param {string} value `sequential` or `random`.
		 * @return {Promise<void>} Settles when saved.
		 */
		function playOrder( list, value ) {
			var keys = ORDER_KEYS[ list ];
			var entry = here();
			var order = q( '[data-wc-play-order="' + list + '"]' );
			var body = { location_id: location };
			body[ keys.field ] = value;
			error( '' );
			return api( 'content/play-order', { method: 'POST', body: body } ).then( function ( answer ) {
				if ( refused( answer, null ) ) {
					order.value = 'random' === entry[ keys.data ] ? 'random' : 'sequential';
					return;
				}
				entry[ keys.data ] = value;
			} );
		}

		/**
		 * Start: the locations into the picker, then the list of the only one,
		 * or nothing until a location is picked (#418).
		 *
		 * @return {Promise<void>} Settles when drawn.
		 */
		function start() {
			if ( ! rootEl ) {
				return Promise.resolve();
			}
			var locations = config.locations || [];
			if ( 0 === locations.length ) {
				q( '[data-wc-none]' ).hidden = false;
				return Promise.resolve();
			}
			q( '[data-wc-screen]' ).hidden = false;
			var select = q( '[data-wc-location]' );
			locations.forEach( function ( entry ) {
				var option = doc.createElement( 'option' );
				option.value = String( entry.id );
				option.textContent = entry.name;
				select.appendChild( option );
			} );
			// One location needs no picker; several wait for a choice (#418).
			q( '[data-wc-location-field]' ).hidden = locations.length < 2;
			select.value = '';
			select.addEventListener( 'change', function () {
				if ( '' !== select.value ) {
					choose( Number( select.value ) );
				}
			} );
			rootEl.querySelectorAll( '[data-wc-play-order]' ).forEach( function ( order ) {
				order.addEventListener( 'change', function () {
					playOrder( order.getAttribute( 'data-wc-play-order' ), order.value );
				} );
			} );
			rootEl.querySelectorAll( '[data-wc-add]' ).forEach( function ( button ) {
				button.addEventListener( 'click', function () {
					menu( false );
					pick( button );
				} );
			} );
			rootEl.querySelectorAll( '[data-wc-draft]' ).forEach( function ( button ) {
				button.addEventListener( 'click', function () {
					draft( button.getAttribute( 'data-wc-draft' ) );
				} );
			} );
			var addButton = q( '[data-wc-add-menu]' );
			if ( addButton ) {
				addButton.addEventListener( 'click', function () {
					menu( q( '[data-wc-add-options]' ).hidden );
				} );
				doc.addEventListener( 'keydown', function ( event ) {
					if ( 'Escape' === event.key && ! q( '[data-wc-add-options]' ).hidden ) {
						menu( false );
						addButton.focus();
					}
				} );
				doc.addEventListener( 'click', function ( event ) {
					if ( ! q( '[data-wc-add-options]' ).hidden && ! q( '.wc-content-add' ).contains( event.target ) ) {
						menu( false );
					}
				} );
			}
			var copyButton = q( '[data-wc-copy-go]' );
			if ( copyButton ) {
				copyButton.addEventListener( 'click', function () {
					copy( false );
				} );
				q( '[data-wc-copy-yes]' ).addEventListener( 'click', function () {
					copy( true );
				} );
				q( '[data-wc-copy-no]' ).addEventListener( 'click', function () {
					asking( false );
					copyButton.focus();
				} );
				// A question asked about other choices is not an answer to these (#558).
				q( '[data-wc-copy]' ).addEventListener( 'change', function () {
					asking( false );
				} );
			}
			if ( 1 === locations.length ) {
				return choose( locations[ 0 ].id );
			}
			chosen( false );
			return Promise.resolve();
		}

		return {
			start: start,
			choose: choose,
			playOrder: playOrder,
			copy: copy,
			load: load,
			add: add,
			move: move,
			save: save,
			remove: remove,
			protect: protect,
			pick: pick,
			picture: picture,
			choosePicture: choosePicture,
			capturePicture: capturePicture,
			search: search,
			addPosts: addPosts,
			source: source,
			menu: menu,
			draft: draft,
			cancel: cancel,
			submitDraft: submitDraft,
			state: function () {
				return { location: location, items: items };
			},
		};
	}

	var api = {
		pdfPages: pdfPages,
		pdfTotal: pdfTotal,
		createScreen: createScreen,
		fileKind: fileKind,
		ruled: ruled,
		listOf: listOf,
		partial: partial,
		size: size,
		rules: rules,
		postFields: postFields,
		canCapture: canCapture,
		grab: grab,
		EVERY_DAY: EVERY_DAY,
	};

	if ( typeof module === 'object' && module.exports ) {
		module.exports = api;
		return;
	}

	createScreen( {
		window: root,
		config: root.waitcastContent || {},
		fetch: root.fetch.bind( root ),
		media: root.wp && root.wp.media ? root.wp.media : null,
	} ).start();
}( typeof window !== 'undefined' ? window : this ) );
