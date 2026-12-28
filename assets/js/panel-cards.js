/**
 * The cards a panel draws from its page's templates (#748): a post, today's
 * figures, a text, an agenda and a countdown. Each fills its `<template>`
 * with the entry's text, never markup, places itself on the stage once its
 * image can be drawn, and moves the show on after its time.
 *
 * The content player owns the stage, the show and its timers, and hands
 * them over in `create()`; this module only draws the cards. What an
 * agenda or a countdown shows at a moment (`agendaEvents()`,
 * `countdownParts()`) needs no stage, so it is exported on its own.
 */
( function ( root ) {
	'use strict';

	var Colors = 'undefined' !== typeof module && module.exports ? require( './color.js' ) : root.WaitCast.color;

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
	 * A panel's cards.
	 *
	 * @param {Object}   env              What the content player hands over.
	 * @param {Document} env.doc          The panel's document.
	 * @param {Window}   env.win          Its window.
	 * @param {Object}   env.timers       The player's timers, `item` and `tick` among them.
	 * @param {Function} env.advance      Move the show on.
	 * @param {Function} env.revoke       Free an object address made for an image.
	 * @param {Function} env.fromTemplate A copy of a template's first element.
	 * @param {Function} env.inset        Make room for the strips over the stage.
	 * @param {Function} env.place        Put an element on the stage.
	 * @param {Function} env.now          The site's `{day, time}`.
	 * @param {Function} env.siteNow      The site's clock, in milliseconds.
	 * @param {Function} env.reach        Note a step of the show (#256).
	 * @param {Function} env.decoded      A promise of an image ready to draw.
	 * @param {Function} env.fillDots     Fill a list with the show's dots.
	 * @param {Function} env.dots         Which dots show, `{media, posts}`.
	 * @param {Function} env.shown        The entry on the stage, or null.
	 * @param {Function} env.figures      The board's last numbers, or null.
	 * @param {?Function} env.qr          A QR code element for an address.
	 * @return {Object} The cards: `post`, `figures`, `text`, `agenda`,
	 *                  `countdown`, `left` and `fillFigures`.
	 */
	function create( env ) {
		var doc = env.doc;
		var win = env.win;
		var timers = env.timers;
		var advance = env.advance;
		var revoke = env.revoke;
		var fromTemplate = env.fromTemplate;
		var inset = env.inset;
		var place = env.place;
		var now = env.now;
		var siteNow = env.siteNow;
		var reach = env.reach;
		var decoded = env.decoded;
		var fillDots = env.fillDots;

		/**
		 * A card's template: the one the panel's layout brings, when it brings
		 * one (#777), else the built-in one.
		 *
		 * @param {string} kind The card: `post`, `figures`, `countdown`, `text` or `agenda`.
		 * @return {?HTMLTemplateElement} The template, null when the page has none.
		 */
		function cardTemplate( kind ) {
			var panel = doc.querySelector( '[data-wc-layout]' );
			var layout = panel ? panel.getAttribute( 'data-wc-layout' ) : '';
			var own = layout && /^[a-z0-9-]+$/.test( layout ) ? doc.querySelector( 'template[data-waitcast-' + kind + '][data-waitcast-for="' + layout + '"]' ) : null;
			return own || doc.querySelector( 'template[data-waitcast-' + kind + ']:not([data-waitcast-for])' );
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
			var template = cardTemplate( 'post' );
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
			if ( marks && ! ( env.dots().posts && fillDots( marks ) ) ) {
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
			var at = env.shown();
			var token = at ? at.token : null;
			reach( 'decode', at );
			decoded( img ).then( function () {
				if ( ! env.shown() || env.shown().token !== token ) {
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
			var template = cardTemplate( 'figures' );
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
			var template = cardTemplate( 'text' );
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
			var template = cardTemplate( 'agenda' );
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
				// The audience's colour, as the site stores it, on its dot.
				var dot = Colors.hex( audience.color );
				if ( dot ) {
					chip.style.setProperty( '--wc-agenda-dot', dot );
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
			var template = cardTemplate( 'countdown' );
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
				var at = env.shown();
				tick();
				// A count already over moved the show on.
				if ( env.shown() !== at ) {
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
			var figures = env.figures();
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

		return {
			post: post,
			figures: figuresCard,
			text: textCard,
			agenda: agendaCard,
			countdown: countdownCard,
			left: left,
			fillFigures: fillFigures,
		};
	}

	var api = {
		create: create,
		agendaEvents: agendaEvents,
		countdownParts: countdownParts,
	};

	if ( typeof module === 'object' && module.exports ) {
		module.exports = api;
		return;
	}

	root.WaitCast = root.WaitCast || {};
	root.WaitCast.cards = api;
}( typeof window !== 'undefined' ? window : this ) );
