/**
 * WaitCast → Content: the per-kind editors of an item's form (#655, #762).
 *
 * What one kind keeps of its own is its entry in `OWN`: the fields it adds
 * to the rules it sends, how it fills its form from a stored item, and what
 * it watches while the form is open. The editors of the ticker, the agenda,
 * a post, a countdown, an online video and a PDF's pages live here; they
 * read the form they are handed and no state of the screen, which
 * `admin-content.js` keeps.
 */
( function ( root ) {
	'use strict';

	var format = 'undefined' !== typeof module && module.exports ? require( './format.js' ).format : root.WaitCast.format;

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
		// An earlier ticker that does not take turns keeps the strip (#1038).
		form.querySelector( '[data-wc-ticker-behind]' ).hidden = ! item.ticker_behind;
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

	var api = {
		OWN: OWN,
		postFields: postFields,
		pdfPages: pdfPages,
		pdfTotal: pdfTotal,
	};

	if ( typeof module === 'object' && module.exports ) {
		module.exports = api;
		return;
	}

	root.WaitCast = root.WaitCast || {};
	root.WaitCast.contentKinds = api;
}( typeof window !== 'undefined' ? window : this ) );
