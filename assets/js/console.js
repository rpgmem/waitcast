/**
 * The operator's console (#22): choose the desk, call, call again, finish,
 * forward, mark absent and issue, all through `waitcast/v1/console`.
 *
 * The Absent button shows only where the location lets operators mark a
 * ticket absent (#365). Where it does (#346), the Absent tab holds the
 * day's absent tickets the desk could serve, with Return to queue where the
 * location's call order has a Returned block, disabled while the ticket may
 * not go back and once its window has passed (#367); marking absent a ticket
 * with no return left asks first, inline, because that absence is final. In
 * the queue, a returned ticket says the place it took ("returned · back
 * 2nd").
 *
 * Next and Absent are two tabs of one card (#510), each with its count;
 * Next is the default, a call goes back to it and a return stays on
 * Absent. Return to queue is held like Close the day, so a slip returns
 * nobody, and the list waits to redraw until the hold ends.
 *
 * Every route answers the console's whole state, so the screen redraws from
 * each answer and holds nothing of its own. The state is asked again every
 * few seconds while the page is visible; the clock in the state keeps the
 * elapsed times right on a computer whose clock is off.
 *
 * Close the day (#349) sits in the bar beside End shift, disabled with the
 * reason when the state's `close` refuses it. It opens a modal dialog that
 * says what the close leaves behind and asks what becomes of the waiting
 * tickets; its last button is held for `config.hold` milliseconds, with the
 * pointer or with Space or Enter, and a tap or an early release does
 * nothing. While the close can be undone, a notice counts the seconds left
 * on the server's clock with Undo; then the console shows the closed day in
 * place of Call next.
 *
 * With Site PWA's device library (#74), a console out of sight keeps asking,
 * more slowly, and shows a notification through `SitePwa.notify()` when a
 * ticket arrives at a desk whose queue was empty. The notice carries the
 * code and the service, never a name, because it shows on a locked screen.
 *
 * With a desk, the state carries its location's change signal (#518): the
 * screen reads that small file every SIGNAL_EVERY and asks the route only
 * when it moved or its heartbeat is due, and during a pause only at the
 * heartbeat. Without a desk or a signal it asks every `config.poll` seconds,
 * as before.
 *
 * The state's `wake` is the new-ticket alert of a panel that shows the
 * desk's queues (#547): with the desk free, the panel's card in the free
 * card's status's place, Call next kept under it (#551), with the panel's own
 * two rising notes (WAKE_NOTES, the panel's, drawn), for WAKE_FOR or until a
 * ticket is called. While the desk serves a ticket only the notes play, so no
 * action leaves the screen mid-service. An alert already there when the
 * console opens is not shown, and each shows once. The notes play only once
 * the operator has touched the page, because a browser keeps sound off until
 * then.
 */
( function ( root ) {
	'use strict';

	var TICK_EVERY = 1000;
	var HIDDEN_POLL = 30000;
	var SIGNAL_EVERY = 2000;
	var SIGNAL_TIMEOUT = 5000;
	var HOLD_MS = 4000;
	var TAB_NEXT = 'next';
	var TAB_ABSENT = 'absent';
	var SETTLE_ASK = 2;
	var MODE_CARRY = 'carry';
	var MODE_DISCARD = 'discard';
	var SCOPE_QUEUE = 'queue';
	var SCOPE_LOCATION = 'location';
	var WAKE_FOR = 10000;
	// The panel's alert notes (panel-voice.js), at the chime's default level.
	var WAKE_NOTES = [
		{ at: 0, frequency: 587.33 },
		{ at: 0.35, frequency: 783.99 },
	];
	var WAKE_PEAK = 0.6;

	/**
	 * A level's colour slug as the server sends it (#504): anything else
	 * never reaches a class name.
	 */
	var TIER_COLOR = /^[a-z]{1,12}$/;

	/**
	 * A count in words: none, one or many.
	 *
	 * @param {number} count The count.
	 * @param {string} none  The words for zero.
	 * @param {string} one   The words for one.
	 * @param {string} many  The words for more, with `%d`.
	 * @return {string} The words.
	 */
	function counted( count, none, one, many ) {
		if ( count <= 0 ) {
			return none;
		}
		return 1 === count ? one : format( many, [ count ] );
	}

	/**
	 * A translated string with its placeholders filled: `%s`, `%d`, the
	 * positional `%1$s` and a zero-padded width such as `%02d`.
	 *
	 * @param {string} text The string.
	 * @param {Array}  args The values.
	 * @return {string} The string.
	 */
	function format( text, args ) {
		var next = 0;
		return String( text ).replace( /%(?:(\d+)\$)?(0(\d+))?([sd])/g, function ( match, position, pad, width, kind ) {
			var value = args[ position ? Number( position ) - 1 : next++ ];
			value = 'd' === kind ? String( Math.trunc( Number( value ) || 0 ) ) : String( value );
			if ( pad ) {
				while ( value.length < Number( width ) ) {
					value = '0' + value;
				}
			}
			return value;
		} );
	}

	/**
	 * A length of time as the screen writes it.
	 *
	 * @param {number} seconds The seconds.
	 * @param {Object} strings The page's strings.
	 * @return {string} The duration.
	 */
	function duration( seconds, strings ) {
		var total = Math.max( 0, Math.floor( seconds ) );
		if ( total < 60 ) {
			return strings.lessMinute;
		}
		var minutes = Math.floor( total / 60 );
		if ( minutes < 60 ) {
			return format( strings.minutes, [ minutes ] );
		}
		return format( strings.hours, [ Math.floor( minutes / 60 ), minutes % 60 ] );
	}

	/**
	 * A moment's time of day in the site's timezone.
	 *
	 * @param {number} instant Unix seconds.
	 * @param {Object} config  The page's data (locale, timezone).
	 * @return {string} The time, `HH:MM`.
	 */
	function timeOf( instant, config ) {
		var options = { hour: '2-digit', minute: '2-digit' };
		var date = new Date( instant * 1000 );
		try {
			return new Intl.DateTimeFormat( config.locale, Object.assign( { timeZone: config.timezone }, options ) ).format( date );
		} catch {
			return new Intl.DateTimeFormat( undefined, options ).format( date );
		}
	}

	/**
	 * The calling rule of the desk's queues, as the console says it (#82).
	 *
	 * @param {?Object} value   The state's `rule`: `order` and `ratio`.
	 * @param {Object}  strings The page's strings.
	 * @return {string} The text, empty without a rule.
	 */
	function rule( value, strings ) {
		if ( ! value ) {
			return '';
		}
		if ( 'ratio' === value.order ) {
			return format( strings.ruleRatio, [ value.ratio ] );
		}
		return 'mixed' === value.order ? strings.ruleMixed : strings.ruleAlways;
	}

	/**
	 * Wire a console.
	 *
	 * @param {Object}   env          What the console runs against.
	 * @param {Element}  env.root     The console's markup.
	 * @param {Object}   env.config   The page's data.
	 * @param {Function} env.fetch    The window's fetch.
	 * @param {Function} env.now      Milliseconds now.
	 * @param {Function} [env.audio]  The page's audio context once sound is allowed, or null.
	 * @param {Object}   env.location Where End shift goes (`assign()`).
	 * @return {Object} The console's actions, for the tests.
	 */
	function createConsole( env ) {
		var rootEl = env.root;
		var config = env.config;
		var strings = config.strings || {};
		var doc = rootEl.ownerDocument;
		var state = null;
		var busy = false;
		var polling = false;
		var acted = 0;
		var offset = 0;
		var holdMs = Number( config.hold ) || HOLD_MS;
		var closeMode = MODE_DISCARD;
		var closeOpener = null;
		// What the dialog closes (#579): a queue's day or the location's.
		var closeScope = SCOPE_QUEUE;
		var closeQueue = 0;
		var holdTimer = null;
		var holding = false;
		var tab = TAB_NEXT;
		// The page each list shows (#534), sent with every request so an
		// action or a poll answers with the same page.
		var pages = { next: 1, absent: 1 };
		var returnHold = null;
		var reclassifyFor = 0;
		var absentStale = false;
		var undoUntil = 0;
		var settleAsked = 0;
		var asked = 0;
		var signalLast = null;
		var signalUrl = null;
		var wakeSeen = null;
		var wakeTimer = null;

		function part( name ) {
			return rootEl.querySelector( '[data-wc-console="' + name + '"]' );
		}

		/**
		 * Show the follow QR of the ticket just issued, or clear it (#40).
		 * It needs `WaitCast.qr`, from qr.js; without it the notice shows
		 * the code alone.
		 *
		 * @param {string} [address] The ticket's follow address; none clears.
		 */
		function follow( address ) {
			var figure = part( 'follow' );
			var holder = part( 'follow-code' );
			if ( ! figure || ! holder ) {
				return;
			}
			var win = doc.defaultView;
			var draw = env.qr || ( win && win.WaitCast && win.WaitCast.qr );
			holder.textContent = '';
			var svg = address && 'function' === typeof draw ? draw( address, doc ) : null;
			if ( svg ) {
				holder.appendChild( svg );
			}
			figure.hidden = ! svg;
		}

		/**
		 * Clear the issued notice and its QR once the operator has moved on
		 * (#516): the person it was issued for has been dealt with, and the
		 * QR would only invite someone else to scan it. Only an action the
		 * site took clears it, so a refused call or a stray tap does not.
		 *
		 * @param {Promise<Object|null>} done The action's answer.
		 * @return {Promise<Object|null>} The same answer.
		 */
		function movedOn( done ) {
			return done.then( function ( data ) {
				if ( data ) {
					part( 'issued' ).hidden = true;
					follow( '' );
				}
				return data;
			} );
		}

		function field( scope, name ) {
			return scope.querySelector( '[data-wc-field="' + name + '"]' );
		}

		function setText( scope, name, text ) {
			var el = field( scope, name );
			if ( el ) {
				el.textContent = text;
			}
		}

		/**
		 * A close-the-day label in the term the desk's location gives its
		 * queues (#583), or the page's own while the state carries none.
		 *
		 * @param {string} key      The label's key in `state.terms`.
		 * @param {string} fallback The page's string.
		 * @return {string} The label.
		 */
		function term( key, fallback ) {
			return state && state.terms && state.terms[ key ] ? state.terms[ key ] : fallback;
		}

		/**
		 * Put the location's term in the labels the page prints (#583).
		 */
		function renderTerms() {
			if ( ! state.terms ) {
				return;
			}
			setText( rootEl, 'close-queue-label', state.terms.closeTitle );
			setText( rootEl, 'close-which', state.terms.which );
			setText( rootEl, 'close-queue-note', state.terms.closeNote );
		}

		function serverNow() {
			return ( env.now() + offset ) / 1000;
		}

		function since( instant ) {
			return duration( serverNow() - instant, strings );
		}

		function notice( text, signIn ) {
			var box = part( 'notice' );
			part( 'notice-text' ).textContent = text || '';
			var link = part( 'notice-link' );
			link.hidden = ! signIn;
			if ( signIn ) {
				link.href = env.location.href || '';
			}
			box.hidden = ! text;
		}

		function setBusy( on ) {
			busy = on;
			rootEl.classList.toggle( 'is-busy', on );
			rootEl.querySelectorAll( 'button, input, select' ).forEach( function ( control ) {
				if ( on ) {
					control.setAttribute( 'data-wc-was-disabled', control.disabled ? '1' : '0' );
					control.disabled = true;
				} else if ( control.hasAttribute( 'data-wc-was-disabled' ) ) {
					control.disabled = '1' === control.getAttribute( 'data-wc-was-disabled' );
					control.removeAttribute( 'data-wc-was-disabled' );
				}
			} );
		}

		function request( method, path, body ) {
			var options = {
				method: method,
				credentials: 'same-origin',
				headers: { 'X-WP-Nonce': config.nonce, Accept: 'application/json' },
			};
			if ( body ) {
				options.headers[ 'Content-Type' ] = 'application/json';
				options.body = JSON.stringify( body );
			}
			// A list past its first page names it; the first is the default.
			var address = config.root + path;
			var query = [];
			if ( pages.next > 1 ) {
				query.push( 'next_page=' + pages.next );
			}
			if ( pages.absent > 1 ) {
				query.push( 'absent_page=' + pages.absent );
			}
			if ( query.length ) {
				address += ( -1 === address.indexOf( '?' ) ? '?' : '&' ) + query.join( '&' );
			}
			return env.fetch( address, options ).then( function ( response ) {
				return response.json().catch( function () {
					return {};
				} ).then( function ( data ) {
					if ( ! response.ok ) {
						var error = new Error( data && data.message ? data.message : strings.failed );
						error.status = response.status;
						error.data = data;
						throw error;
					}
					return data;
				} );
			} );
		}

		/**
		 * Tell an operator out of sight that a ticket waits (#74): only when
		 * the desk serves nothing and its queue was empty before this answer,
		 * so a queue that keeps growing makes no noise. A refused or missing
		 * notification changes nothing.
		 *
		 * @param {Object|null} before The state before this answer.
		 * @param {Object}      after  The state of this answer.
		 */
		function announce( before, after ) {
			var device = env.device;
			if ( ! device || 'function' !== typeof device.notify || ! env.hidden || ! env.hidden() ) {
				return;
			}
			if ( ! before || ! before.desk || before.next || ! after.desk || after.serving || ! after.next ) {
				return;
			}
			device.notify( {
				title: format( strings.notifyTitle, [ after.next.code ] ),
				body: after.next.service,
				tag: 'waitcast-console',
				url: env.location.href,
			} );
		}

		/**
		 * Play the alert's notes, where the page holds a running audio context.
		 *
		 * @return {boolean} Whether they played.
		 */
		function wakeTones() {
			var ctx = env.audio ? env.audio() : null;
			if ( ! ctx || 'running' !== ctx.state ) {
				return false;
			}
			WAKE_NOTES.forEach( function ( note ) {
				var start = ctx.currentTime + note.at;
				var oscillator = ctx.createOscillator();
				var gain = ctx.createGain();
				oscillator.type = 'sine';
				oscillator.frequency.value = note.frequency;
				gain.gain.setValueAtTime( 0.0001, start );
				gain.gain.exponentialRampToValueAtTime( WAKE_PEAK, start + 0.08 );
				gain.gain.exponentialRampToValueAtTime( 0.0001, start + 0.9 );
				oscillator.connect( gain );
				gain.connect( ctx.destination );
				oscillator.start( start );
				oscillator.stop( start + 1 );
			} );
			return true;
		}

		function hideWake() {
			if ( wakeTimer ) {
				clearTimeout( wakeTimer );
				wakeTimer = null;
			}
			part( 'wake' ).hidden = true;
			rootEl.querySelector( '[data-wc-state="free"]' ).classList.remove( 'is-wake' );
		}

		/**
		 * Show a new alert once: the first answer only learns what is there.
		 *
		 * @param {Object} data The new state.
		 */
		function wake( data ) {
			var id = data.wake ? data.wake.id : '';
			if ( data.serving ) {
				// A call took the desk: the card leaves with the free card.
				hideWake();
			}
			if ( null === wakeSeen ) {
				wakeSeen = id;
				return;
			}
			if ( '' === id || id === wakeSeen ) {
				return;
			}
			wakeSeen = id;
			wakeTones();
			if ( data.serving ) {
				// Serving another queue's ticket: the notes, and no card (#551).
				return;
			}
			part( 'wake-text' ).textContent = data.wake.text;
			rootEl.querySelector( '[data-wc-state="free"]' ).classList.add( 'is-wake' );
			part( 'wake' ).hidden = false;
			if ( wakeTimer ) {
				clearTimeout( wakeTimer );
			}
			wakeTimer = setTimeout( hideWake, WAKE_FOR );
		}

		function apply( data ) {
			announce( state, data );
			wake( data );
			state = data;
			pages.next = data.queue_page ? data.queue_page.page : 1;
			pages.absent = data.absent && data.absent.page ? data.absent.page.page : 1;
			offset = data.now * 1000 - env.now();
			notice( '' );
			render();
			return data;
		}

		function fail( error ) {
			if ( error && ( 401 === error.status || 403 === error.status ) ) {
				notice( strings.signedOut, true );
			} else {
				notice( error && error.status ? error.message : strings.failed, false );
			}
			return null;
		}

		/**
		 * @param {string}   method   The HTTP method.
		 * @param {string}   path     The route under the console's root.
		 * @param {Object}   [body]   What to send.
		 * @param {Function} [failed] Where a refusal goes in place of the notice at the top.
		 * @return {Promise<Object|null>} The answer, or null on failure.
		 */
		function act( method, path, body, failed ) {
			if ( busy ) {
				return Promise.resolve( null );
			}
			setBusy( true );
			acted++;
			return request( method, path, body ).then( apply, failed || fail ).then( function ( result ) {
				setBusy( false );
				render();
				return result;
			} );
		}

		/**
		 * Ask the site for the state in the background. Unlike an action it
		 * leaves the controls alone, so the screen does not flicker on every
		 * poll; an answer equal to the one shown, its clock aside, redraws
		 * nothing, which also keeps an open list or a typed value in place.
		 * An answer is dropped when an action started after it was asked,
		 * because the action's own answer is newer.
		 *
		 * @return {Promise<Object|null>} The state, or null on failure.
		 */
		function refresh() {
			if ( busy || polling ) {
				return Promise.resolve( null );
			}
			polling = true;
			asked = env.now();
			var since = acted;
			return request( 'GET', '' ).then( function ( data ) {
				polling = false;
				if ( busy || since !== acted ) {
					return null;
				}
				if ( state && same( state, data ) ) {
					state.now = data.now;
					offset = data.now * 1000 - env.now();
					notice( '' );
					tick();
					return data;
				}
				return apply( data );
			}, function ( error ) {
				polling = false;
				return fail( error );
			} );
		}

		/**
		 * Whether two states differ only in the server's clock.
		 *
		 * @param {Object} a A state.
		 * @param {Object} b Another state.
		 * @return {boolean} Whether they show the same.
		 */
		function same( a, b ) {
			var strip = function ( key, value ) {
				return 'now' === key ? undefined : value;
			};
			return JSON.stringify( a, strip ) === JSON.stringify( b, strip );
		}

		function code( el, ticket ) {
			el.textContent = ticket.code;
			if ( ticket.priority ) {
				// One mark per priority ticket, on its level's colour: "80+"
				// for that level, the priority icon for the others. The
				// level's name is what a screen reader says and a long press
				// shows.
				var mark = doc.createElement( 'span' );
				mark.className = 'wc-console-level';
				if ( TIER_COLOR.test( String( ticket.level_color || '' ) ) ) {
					mark.classList.add( 'is-tier-' + ticket.level_color );
				}
				mark.setAttribute( 'role', 'img' );
				mark.setAttribute( 'aria-label', ticket.level || strings.priority );
				mark.title = ticket.level || strings.priority;
				if ( ticket.level_mark ) {
					mark.textContent = ticket.level_mark;
				} else {
					var icon = part( 'priority-icon' );
					if ( icon && icon.content && icon.content.firstElementChild ) {
						mark.appendChild( icon.content.firstElementChild.cloneNode( true ) );
					}
				}
				el.appendChild( mark );
			}
		}

		/**
		 * The waiting counts: the general tickets, then each priority level
		 * in calling order, a level with nobody waiting included (#504).
		 *
		 * @param {Object} waiting `{ total, priority, tiers }`.
		 * @param {Array}  tiers   The levels, `{ id, name }`, in calling order.
		 * @return {string} The line.
		 */
		function counts( waiting, tiers ) {
			var parts = [ format( strings.countsGeneral, [ waiting.total - waiting.priority ] ) ];
			var byTier = waiting.tiers || {};
			( tiers || [] ).forEach( function ( tier ) {
				parts.push( format( strings.countsLevel, [ Number( byTier[ tier.id ] ) || 0, tier.name ] ) );
			} );
			return parts.join( ' · ' );
		}

		function show( name ) {
			rootEl.querySelectorAll( '[data-wc-screen]' ).forEach( function ( screen ) {
				screen.hidden = screen.getAttribute( 'data-wc-screen' ) !== name;
			} );
		}

		/**
		 * The muted line under a desk: its location, and why it cannot be
		 * taken. A desk in use says so before the hours (#245).
		 *
		 * @param {Object} desk The desk.
		 * @return {string} The line.
		 */
		function deskWhere( desk ) {
			if ( desk.taken ) {
				return desk.location + ' · ' + strings.taken;
			}
			if ( desk.closed ) {
				return desk.location + ' · ' + ( desk.reopens ? format( strings.closedUntil, [ desk.reopens ] ) : strings.closed );
			}
			return desk.location;
		}

		function renderDesks() {
			var list = part( 'desks' );
			var template = part( 'desk-template' );
			list.textContent = '';
			state.desks.forEach( function ( desk ) {
				var button = template.content.firstElementChild.cloneNode( true );
				setText( button, 'label', desk.label );
				setText( button, 'where', deskWhere( desk ) );
				button.disabled = !! ( desk.taken || desk.closed );
				button.classList.toggle( 'is-closed', !! desk.closed && ! desk.taken );
				button.setAttribute( 'data-wc-desk', String( desk.id ) );
				list.appendChild( button );
			} );
			part( 'no-desks' ).hidden = state.desks.length > 0;
		}

		function options( select, services, exclude ) {
			var chosen = select.value;
			select.textContent = '';
			services.forEach( function ( service ) {
				if ( service.id === exclude ) {
					return;
				}
				var option = doc.createElement( 'option' );
				option.value = String( service.id );
				option.textContent = service.name;
				select.appendChild( option );
			} );
			if ( chosen ) {
				select.value = chosen;
			}
		}

		/**
		 * The pin and where a sector is (#591), from the page's template.
		 *
		 * @param {string} place Where it is.
		 * @return {Object|null} The node, or null without a place.
		 */
		function placeNode( place ) {
			var model = part( 'forward-place' );
			if ( ! place || ! model || ! model.content ) {
				return null;
			}
			var node = model.content.firstElementChild.cloneNode( true );
			node.querySelector( '[data-wc-place]' ).textContent = place;
			return node;
		}

		/**
		 * The services a ticket may be forwarded to, as choices, grouped by
		 * sector with where each is where several sectors serve (#591). A
		 * redraw keeps the choice made.
		 *
		 * @param {Object} box      The list.
		 * @param {Array}  services The location's active services.
		 * @param {Array}  sectors  Its sectors, none where one queue serves.
		 * @param {number} exclude  The service the ticket is in.
		 */
		function forwardOptions( box, services, sectors, exclude ) {
			var checked = box.querySelector( 'input:checked' );
			var chosen = checked ? checked.value : '';
			box.textContent = '';
			var groups = sectors.length ? sectors : [ { id: 0, name: '', place: '' } ];
			groups.forEach( function ( sector ) {
				var members = services.filter( function ( service ) {
					return service.id !== exclude && ( ! sector.id || service.queue === sector.id );
				} );
				if ( ! members.length ) {
					return;
				}
				if ( sector.id ) {
					var head = doc.createElement( 'div' );
					head.className = 'wc-console-forward-group';
					var name = doc.createElement( 'strong' );
					name.textContent = sector.name;
					head.appendChild( name );
					var place = placeNode( sector.place );
					if ( place ) {
						head.appendChild( place );
					}
					box.appendChild( head );
				}
				members.forEach( function ( service ) {
					var label = doc.createElement( 'label' );
					label.className = 'wc-console-option';
					var input = doc.createElement( 'input' );
					input.type = 'radio';
					input.name = 'wc-console-forward-to';
					input.value = String( service.id );
					input.checked = input.value === chosen;
					input.setAttribute( 'data-wc-sector', String( sector.id ) );
					var text = doc.createElement( 'span' );
					text.textContent = service.name;
					label.appendChild( input );
					label.appendChild( text );
					box.appendChild( label );
				} );
			} );
			forwardReady();
		}

		function forwardChoice() {
			return part( 'forward-to' ).querySelector( 'input:checked' );
		}

		function forwardReady() {
			part( 'forward-go' ).disabled = ! forwardChoice();
		}

		function serviceId( name ) {
			var found = state.services.filter( function ( service ) {
				return service.name === name;
			} );
			return found.length ? found[ 0 ].id : 0;
		}

		function renderWork() {
			var desk = state.desk;
			setText( rootEl, 'desk', desk.label );
			setText( rootEl, 'location', desk.location );
			var session = field( rootEl, 'session' );
			session.hidden = ! state.session_until;
			session.textContent = state.session_until ? format( strings.sessionUntil, [ timeOf( state.session_until, config ) ] ) : '';
			rootEl.querySelector( '[data-wc-action="pause-open"]' ).disabled = !! state.serving;
			renderReasons();

			var serving = state.serving;
			var free = rootEl.querySelector( '[data-wc-state="free"]' );
			var card = rootEl.querySelector( '[data-wc-state="serving"]' );
			var dayClosed = isDayClosed();
			free.hidden = !! serving || dayClosed;
			card.hidden = ! serving;
			var closedCard = rootEl.querySelector( '[data-wc-state="closed"]' );
			if ( closedCard ) {
				closedCard.hidden = ! locationClosed() || !! serving;
			}
			// Issuing is refused on a closed day: the form goes with it.
			rootEl.querySelector( '[data-wc-action="issue-open"]' ).hidden = dayClosed;
			if ( dayClosed ) {
				toggle( 'issue', 'issue-open', false );
			}
			renderClose();

			if ( ! serving || ! serving.final_absence ) {
				part( 'absent-confirm' ).hidden = true;
			}
			// A location that does not let operators mark absent draws no Absent
			// button; the server refuses it too, for a console drawn before (#365).
			rootEl.querySelector( '[data-wc-action="absent"]' ).hidden = 'off' === ( state.absent || { mode: 'off' } ).mode;
			// Reclassifying is for the ticket being served, once, never a
			// booking's (#514): the server says whether this one may.
			rootEl.querySelector( '[data-wc-action="reclassify-open"]' ).hidden = ! serving || ! serving.reclassify;
			if ( ! serving || ! serving.reclassify || serving.id !== reclassifyFor ) {
				closeReclassify();
			}
			if ( serving ) {
				moved( '' );
			}
			if ( serving ) {
				code( field( card, 'code' ), serving );
				setText( card, 'name', serving.name );
				setText( card, 'detail', [ serving.forwarded ? strings.forwarded : '', serving.service ].filter( Boolean ).join( ' · ' ) );
				forwardOptions( part( 'forward-to' ), state.services, state.sectors || [], serviceId( serving.service ) );
			} else {
				part( 'forward' ).hidden = true;
				var last = state.last;
				setText( free, 'last', last ? format( last.absent ? strings.lastAbsent : strings.lastFinished, [ last.code, timeOf( last.finished_at || last.called_at || state.now, config ) ] ) : '' );
				var next = state.next;
				part( 'next' ).hidden = ! next;
				// Nobody waiting turns the button neutral (#516). It still
				// calls: the poll can lag behind a ticket just issued.
				var call = part( 'call' );
				call.classList.toggle( 'wc-btn-primary', !! next );
				call.classList.toggle( 'wc-btn-neutral', ! next );
				field( call, 'call-ready' ).hidden = ! next;
				field( call, 'call-idle' ).hidden = !! next;
				if ( next ) {
					code( field( free, 'next-code' ), next );
					setText( free, 'next-text', [ next.name, next.service ].filter( Boolean ).join( ' · ' ) );
				}
			}

			var figures = state.figures;
			setText( rootEl, 'finished', String( figures.finished ) );
			setText( rootEl, 'absent', String( figures.absent ) );
			setText( rootEl, 'wait-mean', null === figures.wait_mean ? strings.none : duration( figures.wait_mean, strings ) );
			setText( rootEl, 'service-mean', null === figures.service_mean ? strings.none : duration( figures.service_mean, strings ) );

			var waiting = state.waiting;
			setText( rootEl, 'counts', counts( waiting, state.tiers ) );
			setText( rootEl, 'next-count', String( waiting ? waiting.total : 0 ) );
			setText( rootEl, 'open-desks', [ rule( state.rule, strings ), format( strings.openDesks, [ state.open_desks ] ) ].filter( Boolean ).join( ' · ' ) );

			var list = part( 'queue' );
			var template = part( 'queue-template' );
			list.textContent = '';
			state.queue.forEach( function ( ticket ) {
				var item = template.content.firstElementChild.cloneNode( true );
				code( field( item, 'code' ), ticket );
				setText( item, 'service', ticket.service );
				setText( item, 'name', ticket.name );
				var back = field( item, 'returned' );
				if ( back ) {
					back.textContent = ticket.back ? format( strings.returnedBack, [ ordinal( ticket.back ) ] ) : '';
					back.hidden = ! ticket.back;
				}
				var mark = field( item, 'reclassified' );
				if ( mark ) {
					mark.hidden = ! ticket.reclassified;
				}
				item.setAttribute( 'data-wc-issued', String( ticket.issued_at ) );
				list.appendChild( item );
			} );
			pager( TAB_NEXT, state.queue_page );
			options( part( 'issue-service' ), state.services, 0 );
			renderAbsent();
			tick();
		}

		/**
		 * What an absent ticket's line says under its name: when it was
		 * marked absent and the returns left, or, once returned, where it
		 * went back in the queue.
		 *
		 * @param {Object} item An item of the state's `absent.list`.
		 * @return {string} The line.
		 */
		function absentWhen( item ) {
			if ( 'returned' === item.state ) {
				if ( item.ahead <= 0 ) {
					return strings.backNext;
				}
				return 1 === item.ahead ? strings.backOne : format( strings.backAfter, [ item.ahead ] );
			}
			var parts = [ item.absent_at ? format( strings.absentAt, [ timeOf( item.absent_at, config ) ] ) : '' ];
			if ( 'return' === state.absent.mode ) {
				if ( item.returns_left <= 0 ) {
					parts.push( strings.returnedMax );
				} else {
					parts.push( 1 === item.returns_left ? strings.oneReturn : format( strings.returnsLeft, [ item.returns_left ] ) );
				}
			}
			return parts.filter( Boolean ).join( ' · ' );
		}

		function renderAbsent() {
			var absent = state.absent || { mode: 'off', list: [] };
			var tabButton = rootEl.querySelector( '[data-wc-tab="' + TAB_ABSENT + '"]' );
			tabButton.hidden = 'off' === absent.mode;
			if ( tabButton.hidden ) {
				showTab( TAB_NEXT );
				return;
			}
			showTab( tab );
			// A redraw would take the held button from under the finger.
			if ( returnHold ) {
				absentStale = true;
				return;
			}
			absentStale = false;
			var list = part( 'absent-list' );
			var template = part( 'absent-template' );
			list.textContent = '';
			var marked = 0;
			absent.list.forEach( function ( item ) {
				var row = template.content.firstElementChild.cloneNode( true );
				code( field( row, 'code' ), item );
				setText( row, 'service', item.service );
				setText( row, 'name', item.name );
				setText( row, 'when', absentWhen( item ) );
				var button = row.querySelector( '[data-wc-return]' );
				// Return shows only where the order has a Returned block, for a
				// ticket still absent with a return left, and is disabled while
				// it may not go back, or once its window has passed (#367).
				button.hidden = 'return' !== absent.mode || 'absent' !== item.state || item.returns_left <= 0;
				button.disabled = ! item.can_return;
				button.setAttribute( 'data-wc-return', String( item.id ) );
				if ( item.return_until ) {
					button.setAttribute( 'data-wc-until', String( item.return_until ) );
				} else {
					button.removeAttribute( 'data-wc-until' );
				}
				var why = field( row, 'why' );
				why.textContent = item.reason || '';
				why.hidden = ! item.reason || button.hidden;
				row.classList.toggle( 'is-returned', 'returned' === item.state );
				if ( 'absent' === item.state ) {
					marked++;
				}
				list.appendChild( row );
			} );
			setText( rootEl, 'absent-count', String( 'number' === typeof absent.absent ? absent.absent : marked ) );
			part( 'absent-empty' ).hidden = absent.list.length > 0;
			pager( TAB_ABSENT, absent.page );
		}

		/**
		 * Move a list a page (#534) and ask for it at once. It counts as an
		 * action, so a poll already on its way, which asked for the old page,
		 * is dropped.
		 *
		 * @param {string} list `next` or `absent`.
		 * @param {number} step -1 or 1.
		 */
		function turn( list, step ) {
			if ( busy || ! Object.prototype.hasOwnProperty.call( pages, list ) ) {
				return null;
			}
			pages[ list ] = Math.max( 1, pages[ list ] + ( step < 0 ? -1 : 1 ) );
			return act( 'GET', '' );
		}

		/**
		 * Draw a list's pager (#534): hidden while the list fits one page,
		 * otherwise the range shown and the two steps, the one at an edge
		 * disabled.
		 *
		 * @param {string}      list `next` or `absent`.
		 * @param {Object|null} view The state's page of that list.
		 */
		function pager( list, view ) {
			var nav = rootEl.querySelector( '[data-wc-pager="' + list + '"]' );
			if ( ! nav ) {
				return;
			}
			var size = view && view.size ? view.size : 1;
			var last = view ? Math.max( 1, Math.ceil( view.total / size ) ) : 1;
			nav.hidden = last <= 1;
			if ( nav.hidden ) {
				return;
			}
			var from = ( view.page - 1 ) * size + 1;
			setText( nav, 'range', format( strings.pageRange, [ from, Math.min( view.total, from + size - 1 ), view.total ] ) );
			nav.querySelectorAll( '[data-wc-page]' ).forEach( function ( button ) {
				var step = Number( button.getAttribute( 'data-wc-step' ) );
				button.setAttribute( 'data-wc-edge', ( step < 0 ? view.page <= 1 : view.page >= last ) ? '1' : '0' );
				button.disabled = busy || '1' === button.getAttribute( 'data-wc-edge' );
			} );
		}

		/**
		 * Show one of the two tabs (#510); Absent only while its tab is
		 * offered, Next otherwise.
		 *
		 * @param {string}  name  `next` or `absent`.
		 * @param {boolean} focus Whether to move the focus to the tab.
		 */
		function showTab( name, focus ) {
			var absentTab = rootEl.querySelector( '[data-wc-tab="' + TAB_ABSENT + '"]' );
			tab = TAB_ABSENT === name && absentTab && ! absentTab.hidden ? TAB_ABSENT : TAB_NEXT;
			rootEl.querySelectorAll( '[data-wc-tab]' ).forEach( function ( button ) {
				var on = button.getAttribute( 'data-wc-tab' ) === tab;
				button.setAttribute( 'aria-selected', on ? 'true' : 'false' );
				button.tabIndex = on ? 0 : -1;
				button.classList.toggle( 'is-active', on );
				if ( on && focus ) {
					button.focus();
				}
			} );
			rootEl.querySelectorAll( '[data-wc-panel]' ).forEach( function ( panel ) {
				panel.hidden = panel.getAttribute( 'data-wc-panel' ) !== tab;
			} );
		}

		/**
		 * Begin holding a held button: Return to queue on one absent ticket
		 * (#510) or Hold to reclassify (#514). It acts only when held to the end.
		 *
		 * @param {Element} button The ticket's Return button.
		 */
		function returnStart( button ) {
			if ( returnHold || busy || button.disabled || button.hidden ) {
				return;
			}
			button.classList.add( 'is-holding' );
			returnHold = {
				button: button,
				timer: setTimeout( function () {
					returnDone( button );
				}, holdMs ),
			};
		}

		function returnStop() {
			if ( ! returnHold ) {
				return;
			}
			clearTimeout( returnHold.timer );
			returnHold.button.classList.remove( 'is-holding' );
			returnHold = null;
			if ( absentStale && state ) {
				renderAbsent();
			}
		}

		function returnDone( button ) {
			var allowed = ! button.disabled;
			returnStop();
			if ( ! allowed ) {
				return Promise.resolve( null );
			}
			if ( button.hasAttribute( 'data-wc-reclassify' ) ) {
				return actions.reclassify();
			}
			return actions.giveBack( Number( button.getAttribute( 'data-wc-return' ) ) );
		}

		/**
		 * The kinds the served ticket can be reclassified as (#514): general,
		 * then each level in calling order, the current one marked so it is
		 * drawn but cannot be picked.
		 *
		 * @param {Object} serving The served ticket.
		 * @return {Array} `{ type, tier, name, current }` per kind.
		 */
		function kinds( serving ) {
			var list = [ { type: 'general', tier: '', name: strings.kindGeneral } ];
			( state.tiers || [] ).forEach( function ( tier ) {
				list.push( { type: 'priority', tier: tier.id, name: tier.name } );
			} );
			return list.map( function ( kind ) {
				kind.current = serving.priority ? 'priority' === kind.type && kind.tier === serving.tier : 'general' === kind.type;
				return kind;
			} );
		}

		function reclassifyHold() {
			return part( 'reclassify' ).querySelector( '[data-wc-reclassify]' );
		}

		/**
		 * Open the reclassify panel for the served ticket, with no kind
		 * chosen: the hold stays off until one is.
		 *
		 * @param {Object} serving The served ticket.
		 */
		function openReclassify( serving ) {
			var box = part( 'reclassify-options' );
			box.textContent = '';
			kinds( serving ).forEach( function ( kind ) {
				var label = doc.createElement( 'label' );
				label.className = 'wc-console-option' + ( kind.current ? ' is-current' : '' );
				var input = doc.createElement( 'input' );
				input.type = 'radio';
				input.name = 'wc-console-reclassify-kind';
				input.value = kind.type + ':' + kind.tier;
				input.disabled = kind.current;
				input.setAttribute( 'data-wc-name', kind.name );
				var text = doc.createElement( 'span' );
				text.textContent = kind.current ? format( strings.kindCurrent, [ kind.name ] ) : kind.name;
				label.appendChild( input );
				label.appendChild( text );
				box.appendChild( label );
			} );
			setText( part( 'reclassify' ), 'reclassify-hint', format( strings.reclassifyHint, [ timeOf( serving.issued_at, config ) ] ) );
			reclassifyHold().disabled = true;
			reclassifyFor = serving.id;
			toggle( 'forward', 'forward-open', false );
			toggle( 'reclassify', 'reclassify-open', true );
			// The panel takes the buttons' place, so Finish is not under the
			// thumb while a kind is chosen and held.
			servingActions( false );
		}

		function servingActions( shown ) {
			var row = part( 'serving-actions' );
			if ( row ) {
				row.hidden = ! shown;
			}
		}

		function closeReclassify() {
			if ( returnHold && returnHold.button === reclassifyHold() ) {
				returnStop();
			}
			reclassifyFor = 0;
			toggle( 'reclassify', 'reclassify-open', false );
			servingActions( true );
		}

		/**
		 * Say where a reclassified ticket went (#514), on the free desk's
		 * card, until the next ticket is called.
		 *
		 * @param {string} text The line, or '' to clear it.
		 */
		function moved( text, place ) {
			var line = part( 'moved' );
			if ( line ) {
				part( 'moved-text' ).textContent = text;
				part( 'moved-place' ).textContent = place || '';
				part( 'moved-place-line' ).hidden = ! place;
				line.hidden = ! text;
			}
		}

		/**
		 * Whether the location's day is closed, in the Undo window or for
		 * good (#349).
		 *
		 * @return {boolean} Whether it is closed.
		 */
		function locationClosed() {
			var close = state && state.close;
			return !! ( close && ( close.closed || ( close.pending || [] ).some( function ( item ) {
				return 0 === item.queue;
			} ) ) );
		}

		/**
		 * Whether this desk has nothing left to call today: the location's
		 * day is closed, or the day of every queue it serves (#579).
		 *
		 * @return {boolean} Whether it is closed.
		 */
		function isDayClosed() {
			var close = state && state.close;
			if ( locationClosed() ) {
				return true;
			}
			return !! ( close && ! ( close.open_queues || [] ).length && ( close.closed_queues || [] ).length );
		}

		function dialog() {
			return part( 'close-dialog' );
		}

		function dialogOpen() {
			var box = dialog();
			return !! ( box && box.hasAttribute( 'open' ) );
		}

		function holdButton() {
			return rootEl.querySelector( '[data-wc-hold]' );
		}

		/**
		 * The offer the dialog is drawn from: the location's, or the chosen
		 * queue's, else the first queue that may close (#579).
		 *
		 * @return {?Object} The offer, null when there is none.
		 */
		function currentOffer() {
			var close = state && state.close;
			if ( ! close ) {
				return null;
			}
			if ( SCOPE_LOCATION === closeScope ) {
				return close.location || null;
			}
			var queues = close.queues || [];
			var chosen = queues.filter( function ( offer ) {
				return offer.queue === closeQueue;
			} )[ 0 ];
			return chosen || queues.filter( function ( offer ) {
				return offer.allowed;
			} )[ 0 ] || queues[ 0 ] || null;
		}

		/**
		 * Draw one Close the day entry: hidden with nothing to offer,
		 * disabled when nothing may close, with the first reason why.
		 *
		 * @param {string} scope  `queue` or `location`.
		 * @param {Array}  offers The scope's offers.
		 * @param {string} why    The field that says why.
		 */
		function renderEntry( scope, offers, why ) {
			var entry = rootEl.querySelector( '[data-wc-console="close-entry"][data-wc-close-scope="' + scope + '"]' );
			if ( ! entry ) {
				return;
			}
			var allowed = offers.some( function ( offer ) {
				return offer.allowed;
			} );
			var reason = ! allowed && offers.length ? offers[ 0 ].why || '' : '';
			var line = field( rootEl, why );
			entry.hidden = ! offers.length;
			entry.querySelector( '[data-wc-action="close-open"]' ).disabled = ! allowed;
			line.textContent = reason;
			line.hidden = ! reason;
		}

		/**
		 * Draw the Close the day entries, the dialog while open and the
		 * notice of a close that can still be undone.
		 */
		function renderClose() {
			var close = state.close || null;
			renderEntry( SCOPE_QUEUE, close ? close.queues || [] : [], 'close-why' );
			renderEntry( SCOPE_LOCATION, close && close.location ? [ close.location ] : [], 'close-location-why' );
			if ( dialogOpen() ) {
				if ( currentOffer() ) {
					renderDialog();
				} else {
					closeDialog();
				}
			}
			var box = part( 'close-pending' );
			if ( box ) {
				var pending = firstPending();
				box.hidden = ! pending;
				setText( rootEl, 'close-pending-text', pending ? pendingText( pending ) : '' );
				undoUntil = pending ? state.now + Math.max( 0, Number( pending.seconds_left ) || 0 ) : 0;
				tickPending();
			}
			renderQueuesClosed();
		}

		/**
		 * The close still in its Undo window the notice shows: the
		 * location's first, as the server lists it.
		 *
		 * @return {?Object} The pending close.
		 */
		function firstPending() {
			var pending = state && state.close && state.close.pending;
			return pending && pending.length ? pending[ 0 ] : null;
		}

		function pendingText( pending ) {
			return 0 === pending.queue ? strings.dayClosed : format( term( 'closed', strings.queueClosed ), [ pending.name ] );
		}

		/**
		 * The card of a desk some of whose queues closed their day while
		 * the location goes on (#579): which closed, and what it still calls.
		 */
		function renderQueuesClosed() {
			var card = rootEl.querySelector( '[data-wc-state="queues-closed"]' );
			if ( ! card ) {
				return;
			}
			var close = state.close || {};
			var closed = close.closed_queues || [];
			var open = close.open_queues || [];
			card.hidden = ! closed.length || locationClosed() || !! state.serving;
			setText( card, 'queues-closed', closed.length ? format( term( 'isClosed', strings.queuesClosed ), [ closed.join( ', ' ) ] ) : '' );
			setText( card, 'queues-open', open.length ? format( strings.queuesOpen, [ open.join( ', ' ) ] ) : term( 'noneOpen', strings.queuesNoneOpen ) );
		}

		/**
		 * The queues a queue close may choose from, as radios, when there is
		 * more than one; one that may not close says why.
		 *
		 * @param {Object} offer The chosen offer.
		 */
		function renderQueueChoice( offer ) {
			var set = part( 'close-queues' );
			if ( ! set ) {
				return;
			}
			var queues = SCOPE_QUEUE === closeScope ? state.close.queues || [] : [];
			set.hidden = queues.length < 2;
			var list = part( 'close-queue-list' );
			list.textContent = '';
			if ( set.hidden ) {
				return;
			}
			queues.forEach( function ( item ) {
				var label = doc.createElement( 'label' );
				var input = doc.createElement( 'input' );
				input.type = 'radio';
				input.name = 'wc-console-close-queue';
				input.value = String( item.queue );
				input.setAttribute( 'data-wc-close-queue', '' );
				input.checked = item.queue === offer.queue;
				input.disabled = ! item.allowed;
				var text = doc.createElement( 'span' );
				text.textContent = item.allowed || ! item.why ? item.name : item.name + ' · ' + item.why;
				label.appendChild( input );
				label.appendChild( text );
				list.appendChild( label );
			} );
		}

		/**
		 * Fill the dialog from the state: what the close leaves behind, and
		 * why it may no longer close when the state changed meanwhile.
		 */
		function renderDialog() {
			var offer = currentOffer();
			closeQueue = SCOPE_QUEUE === closeScope ? offer.queue : 0;
			setText( rootEl, 'close-title', SCOPE_LOCATION === closeScope ? strings.closeLocationTitle : term( 'closeTitle', strings.closeQueueTitle ) );
			dialog().querySelectorAll( '[data-wc-close-for]' ).forEach( function ( line ) {
				line.hidden = line.getAttribute( 'data-wc-close-for' ) !== closeScope;
			} );
			renderQueueChoice( offer );
			setText(
				rootEl,
				'close-counts',
				[
					counted( offer.waiting, strings.waitingNone, strings.waitingOne, strings.waitingMany ),
					counted( offer.open_desks, strings.desksNone, strings.desksOne, strings.desksMany ),
				].join( ' · ' )
			);
			var reason = offer.allowed ? '' : offer.why || strings.closeDone;
			var refused = field( rootEl, 'close-refused' );
			refused.textContent = reason;
			refused.hidden = ! reason;
			var button = holdButton();
			button.disabled = ! offer.allowed;
			if ( ! offer.allowed ) {
				holdStop();
			}
		}

		/**
		 * Choose another queue in the dialog: its default mode and its counts.
		 *
		 * @param {number} queue The queue.
		 */
		function chooseQueue( queue ) {
			closeQueue = queue;
			chooseMode( currentOffer().default_mode );
			renderDialog();
		}

		function chooseMode( mode ) {
			closeMode = MODE_CARRY === mode ? MODE_CARRY : MODE_DISCARD;
			dialog().querySelectorAll( '[data-wc-close-mode]' ).forEach( function ( input ) {
				input.checked = input.value === closeMode;
			} );
		}

		/**
		 * Open the dialog for a scope, with its default mode chosen. A
		 * browser with `showModal()` keeps the rest of the page out of
		 * reach; Esc closes it either way, and the focus goes back to the
		 * entry.
		 *
		 * @param {string} scope `queue` or `location`.
		 */
		function openDialog( scope ) {
			var box = dialog();
			if ( ! box || dialogOpen() || ! state || ! state.close ) {
				return;
			}
			closeScope = SCOPE_LOCATION === scope ? SCOPE_LOCATION : SCOPE_QUEUE;
			closeQueue = 0;
			// The entry is disabled while its scope may not close.
			var offer = currentOffer();
			if ( ! offer ) {
				return;
			}
			closeOpener = rootEl.querySelector( '[data-wc-action="close-open"][data-wc-close-scope="' + closeScope + '"]' );
			chooseMode( offer.default_mode );
			renderDialog();
			if ( 'function' === typeof box.showModal ) {
				box.showModal();
			} else {
				box.setAttribute( 'open', '' );
			}
			var first = box.querySelector( '[data-wc-close-queue]:checked, [data-wc-close-mode]:checked' ) || holdButton();
			first.focus();
		}

		function closeDialog() {
			var box = dialog();
			holdStop();
			if ( ! box || ! dialogOpen() ) {
				return;
			}
			if ( 'function' === typeof box.close ) {
				box.close();
			}
			box.removeAttribute( 'open' );
			// Back to the entry; once the day closed it is disabled, and Undo
			// is where the operator goes next.
			var back = [ closeOpener, rootEl.querySelector( '[data-wc-action="close-undo"]' ) ].filter( function ( control ) {
				return control && control.isConnected && ! control.disabled && ! control.hidden && ! control.closest( '[hidden]' );
			} )[ 0 ];
			closeOpener = null;
			if ( back ) {
				back.focus();
			}
		}

		/**
		 * Begin the hold on the dialog's last button: the day closes only
		 * when it is held to the end.
		 */
		function holdStart() {
			var button = holdButton();
			if ( holding || busy || ! button || button.disabled ) {
				return;
			}
			holding = true;
			button.classList.add( 'is-holding' );
			holdTimer = setTimeout( holdDone, holdMs );
		}

		function holdStop() {
			clearTimeout( holdTimer );
			holdTimer = null;
			holding = false;
			var button = holdButton();
			if ( button ) {
				button.classList.remove( 'is-holding' );
			}
		}

		function holdDone() {
			var body = { mode: closeMode, queue: closeQueue };
			holdStop();
			return movedOn( act( 'POST', '/close', body ) ).then( function ( data ) {
				// A refusal shows in the notice, which the dialog would cover.
				closeDialog();
				return data;
			} );
		}

		/**
		 * Count down the seconds left to undo on the server's clock, and ask
		 * for the settled state once they are spent.
		 */
		function tickPending() {
			var pending = firstPending();
			var undo = rootEl.querySelector( '[data-wc-action="close-undo"]' );
			if ( ! pending ) {
				if ( undo ) {
					undo.hidden = true;
				}
				return;
			}
			var now = serverNow();
			var left = Math.max( 0, Math.ceil( undoUntil - now ) );
			var can = !! pending.can_undo && left > 0;
			setText( rootEl, 'close-left', can ? format( strings.undoLeft, [ left ] ) : '' );
			if ( undo ) {
				undo.hidden = ! can;
			}
			if ( left <= 0 && now - settleAsked >= SETTLE_ASK ) {
				settleAsked = now;
				refresh();
			}
		}

		function renderReasons() {
			var list = part( 'reasons' );
			list.textContent = '';
			( state.reasons || [] ).forEach( function ( reason ) {
				var button = doc.createElement( 'button' );
				button.type = 'button';
				button.className = 'wc-btn wc-btn-neutral';
				button.textContent = reason.label;
				button.setAttribute( 'data-wc-reason', reason.id );
				list.appendChild( button );
			} );
		}

		function renderPaused() {
			var pause = state.pause;
			setText( rootEl, 'pause-reason', pause.label || strings.paused );
			part( 'pause-taken' ).hidden = pause.back;
			toggle( 'pause', 'pause-open', false );
		}

		function render() {
			if ( ! state ) {
				return;
			}
			// Close the day belongs to the desk's screen: leaving it closes the dialog.
			if ( state.pause || ! state.desk ) {
				closeDialog();
			}
			if ( state.pause ) {
				show( 'paused' );
				renderPaused();
				tick();
				return;
			}
			if ( ! state.desk ) {
				show( 'choose' );
				renderDesks();
				if ( part( 'released' ) ) {
					part( 'released' ).hidden = ! state.released;
				}
				return;
			}
			show( 'work' );
			renderTerms();
			renderWork();
		}

		function tick() {
			if ( state && state.pause ) {
				var pause = state.pause;
				var where = pause.desk ? format( strings.pausedDesk, [ pause.desk ] ) : '';
				var when = pause.since ? format( strings.pausedSince, [ timeOf( pause.since, config ), since( pause.since ) ] ) : '';
				setText( rootEl, 'pause-since', [ when, where ].filter( Boolean ).join( ' · ' ) );
				return;
			}
			if ( ! state || ! state.desk ) {
				return;
			}
			tickPending();
			var serving = state.serving;
			if ( serving ) {
				var called = serving.called_at || state.now;
				var card = rootEl.querySelector( '[data-wc-state="serving"]' );
				setText(
					card,
					'called',
					format( strings.calledAt, [ timeOf( called, config ) ] ) + ' · ' + format( strings.serving, [ since( called ) ] ) + ' · ' + format( strings.issuedAt, [ timeOf( serving.issued_at, config ), duration( called - serving.issued_at, strings ) ] )
				);
			}
			if ( state.next ) {
				setText( rootEl, 'next-wait', format( strings.waitingFor, [ since( state.next.issued_at ) ] ) );
			}
			part( 'queue' ).querySelectorAll( '[data-wc-issued]' ).forEach( function ( item ) {
				setText( item, 'wait', since( Number( item.getAttribute( 'data-wc-issued' ) ) ) );
			} );
			lateReturns();
		}

		/**
		 * Disable Return on every absent ticket whose window has passed since
		 * the last answer, and say why (#367).
		 */
		function lateReturns() {
			var list = part( 'absent-list' );
			if ( ! list ) {
				return;
			}
			var now = serverNow();
			list.querySelectorAll( '[data-wc-until]' ).forEach( function ( button ) {
				if ( button.disabled || now <= Number( button.getAttribute( 'data-wc-until' ) ) ) {
					return;
				}
				button.disabled = true;
				var row = button.closest( 'li' );
				var why = row ? field( row, 'why' ) : null;
				if ( why ) {
					why.textContent = strings.returnLate || '';
					why.hidden = button.hidden || ! why.textContent;
				}
			} );
		}

		/**
		 * A place in the queue as an ordinal, by the locale's ordinal
		 * category: 1st, 2nd, 3rd, 4th in English, 1º, 2º in Portuguese.
		 *
		 * @param {number} place The place, 1 for first.
		 * @return {string} The ordinal.
		 */
		function ordinal( place ) {
			var category = 'other';
			var Rules = doc.defaultView && doc.defaultView.Intl && doc.defaultView.Intl.PluralRules;
			if ( Rules ) {
				try {
					category = new Rules( doc.documentElement.lang || 'en', { type: 'ordinal' } ).select( place );
				} catch {
					category = 'other';
				}
			}
			var key = { one: 'ordinalOne', two: 'ordinalTwo', few: 'ordinalFew' }[ category ] || 'ordinalOther';
			return format( strings[ key ] || strings.ordinalOther || '%d', [ place ] );
		}

		/**
		 * Say why a ticket was not issued inside the form, beside the button
		 * the operator just pressed (#516): the notice at the top is out of
		 * sight on a phone, and the form stays open to try again. A session
		 * that ended still goes to the top, with its sign-in link.
		 *
		 * @param {Object} error The refusal.
		 * @return {null} Nothing was issued.
		 */
		function issueFailed( error ) {
			if ( error && ( 401 === error.status || 403 === error.status ) ) {
				return fail( error );
			}
			issueError( error && error.status ? error.message : strings.failed );
			return null;
		}

		function issueError( text ) {
			var line = part( 'issue-error' );
			line.textContent = text;
			line.hidden = '' === text;
		}

		function issue( form ) {
			var type = form.querySelector( 'input[name="type"]:checked' );
			var body = {
				service: Number( part( 'issue-service' ).value ),
				type: type ? type.value : 'general',
				name: form.querySelector( 'input[name="name"]' ).value,
			};
			// A priority choice names its level (#504).
			var tier = type ? type.getAttribute( 'data-wc-tier' ) : null;
			if ( tier ) {
				body.tier = tier;
			}
			issueError( '' );
			return act( 'POST', '/tickets', body, issueFailed ).then( function ( data ) {
				var issued = part( 'issued' );
				if ( data && data.issued ) {
					form.reset();
					toggle( 'issue', 'issue-open', false );
					issued.textContent = format( strings.issued, [ data.issued.code ] );
					issued.hidden = false;
					follow( data.issued.follow );
				}
				return data;
			} );
		}

		function toggle( name, opener, open ) {
			part( name ).hidden = ! open;
			var button = rootEl.querySelector( '[data-wc-action="' + opener + '"]' );
			if ( button ) {
				button.setAttribute( 'aria-expanded', open ? 'true' : 'false' );
			}
		}

		function ticketId() {
			return state && state.serving ? state.serving.id : 0;
		}

		var actions = {
			call: function () {
				showTab( TAB_NEXT );
				return movedOn( act( 'POST', '/call' ) ).then( function ( data ) {
					if ( data ) {
						hideWake();
					}
					return data;
				} );
			},
			recall: function () {
				return act( 'POST', '/recall', { ticket: ticketId() } );
			},
			finish: function () {
				return act( 'POST', '/finish', { ticket: ticketId() } );
			},
			absent: function () {
				// A returned ticket with no return left goes for good: ask first.
				if ( state && state.serving && state.serving.final_absence ) {
					part( 'absent-confirm' ).hidden = false;
					return Promise.resolve( null );
				}
				return act( 'POST', '/absent', { ticket: ticketId() } );
			},
			'absent-confirm': function () {
				part( 'absent-confirm' ).hidden = true;
				return act( 'POST', '/absent', { ticket: ticketId() } );
			},
			'absent-cancel': function () {
				part( 'absent-confirm' ).hidden = true;
				return Promise.resolve( null );
			},
			giveBack: function ( id ) {
				return act( 'POST', '/return', { ticket: id } );
			},
			forward: function () {
				var chosen = forwardChoice();
				var serving = state && state.serving;
				if ( ! chosen || ! serving ) {
					return Promise.resolve( null );
				}
				// Said where it went: the sector and where it is, or the
				// service where one queue serves (#591).
				var sector = ( state.sectors || [] ).filter( function ( item ) {
					return String( item.id ) === chosen.getAttribute( 'data-wc-sector' );
				} )[ 0 ];
				var target = sector ? sector.name : chosen.parentNode.textContent;
				var said = format( strings.forwardedTo, [ serving.code, target ] );
				return act( 'POST', '/forward', { ticket: serving.id, service: Number( chosen.value ) } ).then( function ( data ) {
					if ( data ) {
						toggle( 'forward', 'forward-open', false );
						moved( said, sector ? sector.place : '' );
					}
					return data;
				} );
			},
			'forward-open': function () {
				var open = part( 'forward' ).hidden;
				if ( open ) {
					closeReclassify();
				}
				toggle( 'forward', 'forward-open', open );
				return Promise.resolve( null );
			},
			'reclassify-open': function () {
				if ( ! part( 'reclassify' ).hidden ) {
					closeReclassify();
				} else if ( state && state.serving && state.serving.reclassify ) {
					openReclassify( state.serving );
				}
				return Promise.resolve( null );
			},
			'reclassify-close': function () {
				closeReclassify();
				return Promise.resolve( null );
			},
			reclassify: function () {
				var serving = state && state.serving;
				var chosen = part( 'reclassify-options' ).querySelector( 'input:checked' );
				if ( ! serving || ! chosen ) {
					return Promise.resolve( null );
				}
				var kind = chosen.value.split( ':' );
				var said = format( strings.reclassified, [ serving.code, chosen.getAttribute( 'data-wc-name' ), timeOf( serving.issued_at, config ) ] );
				return act( 'POST', '/reclassify', { ticket: serving.id, type: kind[ 0 ], tier: kind[ 1 ] || '' } ).then( function ( data ) {
					if ( data ) {
						closeReclassify();
						moved( said );
					}
					return data;
				} );
			},
			'forward-close': function () {
				toggle( 'forward', 'forward-open', false );
				return Promise.resolve( null );
			},
			'issue-open': function () {
				part( 'issued' ).hidden = true;
				follow( '' );
				toggle( 'issue', 'issue-open', part( 'issue' ).hidden );
				return Promise.resolve( null );
			},
			'pause-open': function () {
				toggle( 'pause', 'pause-open', part( 'pause' ).hidden );
				return Promise.resolve( null );
			},
			'pause-close': function () {
				toggle( 'pause', 'pause-open', false );
				return Promise.resolve( null );
			},
			resume: function () {
				return act( 'POST', '/resume' );
			},
			'issue-close': function () {
				issueError( '' );
				toggle( 'issue', 'issue-open', false );
				return Promise.resolve( null );
			},
			'close-open': function ( target ) {
				openDialog( target.getAttribute( 'data-wc-close-scope' ) );
				return Promise.resolve( null );
			},
			'close-cancel': function () {
				closeDialog();
				return Promise.resolve( null );
			},
			'close-undo': function () {
				var pending = firstPending();
				return act( 'POST', '/close/undo', { queue: pending ? pending.queue : 0 } );
			},
			end: function () {
				return movedOn( act( 'POST', '/release' ) ).then( function ( data ) {
					// Inside the app the sign-in stays: the desk is released and
					// the console offers the desks again.
					if ( data && config.logout ) {
						env.location.assign( config.logout );
					}
					return data;
				} );
			},
		};

		rootEl.addEventListener( 'click', function ( event ) {
			var target = event.target.closest( '[data-wc-action], [data-wc-desk], [data-wc-reason], [data-wc-return], [data-wc-tab], [data-wc-page]' );
			if ( ! target || target.disabled ) {
				return;
			}
			if ( target.hasAttribute( 'data-wc-return' ) ) {
				// A tap returns nobody: only the hold does (#510).
				event.preventDefault();
				return;
			}
			if ( target.hasAttribute( 'data-wc-tab' ) ) {
				showTab( target.getAttribute( 'data-wc-tab' ) );
				return;
			}
			if ( target.hasAttribute( 'data-wc-page' ) ) {
				turn( target.getAttribute( 'data-wc-page' ), Number( target.getAttribute( 'data-wc-step' ) ) );
				return;
			}
			if ( target.hasAttribute( 'data-wc-reason' ) ) {
				movedOn( act( 'POST', '/pause', { reason: target.getAttribute( 'data-wc-reason' ) } ) );
				return;
			}
			if ( target.hasAttribute( 'data-wc-desk' ) ) {
				act( 'POST', '/desk', { desk: Number( target.getAttribute( 'data-wc-desk' ) ), app: !! config.app } );
				return;
			}
			var action = actions[ target.getAttribute( 'data-wc-action' ) ];
			if ( action ) {
				action( target );
			}
		} );

		part( 'issue' ).addEventListener( 'submit', function ( event ) {
			event.preventDefault();
			issue( event.target );
		} );

		wireDialog();
		wireHolds( part( 'absent-list' ), '[data-wc-return]' );
		wireHolds( part( 'reclassify' ), '[data-wc-reclassify]' );
		wireReclassifyChoice();
		wireForwardChoice();
		wireTabs();

		/**
		 * The dialog's keys and the hold's pointer and keyboard (#349).
		 */
		function wireDialog() {
			var box = dialog();
			var button = holdButton();
			if ( ! box || ! button ) {
				return;
			}
			var held = function ( event ) {
				return ' ' === event.key || 'Enter' === event.key;
			};
			box.addEventListener( 'change', function ( event ) {
				if ( event.target.hasAttribute( 'data-wc-close-mode' ) ) {
					chooseMode( event.target.value );
				}
				if ( event.target.hasAttribute( 'data-wc-close-queue' ) ) {
					chooseQueue( Number( event.target.value ) );
				}
			} );
			// The browser's own Esc on a modal dialog: close it our way.
			box.addEventListener( 'cancel', function ( event ) {
				event.preventDefault();
				closeDialog();
			} );
			box.addEventListener( 'keydown', function ( event ) {
				if ( 'Escape' === event.key ) {
					event.preventDefault();
					closeDialog();
					return;
				}
				if ( 'Tab' === event.key ) {
					trap( event );
				}
			} );
			button.addEventListener( 'pointerdown', function ( event ) {
				if ( 'number' === typeof event.button && event.button > 0 ) {
					return;
				}
				event.preventDefault();
				button.focus();
				holdStart();
			} );
			[ 'pointerup', 'pointerleave', 'pointercancel', 'blur' ].forEach( function ( type ) {
				button.addEventListener( type, holdStop );
			} );
			button.addEventListener( 'keydown', function ( event ) {
				if ( held( event ) ) {
					// Enter would click on its own: only the hold closes the day.
					event.preventDefault();
					event.stopPropagation();
					if ( ! event.repeat ) {
						holdStart();
					}
				}
			} );
			button.addEventListener( 'keyup', function ( event ) {
				if ( held( event ) ) {
					event.preventDefault();
					holdStop();
				}
			} );
			// A tap is a click, and a long press would open a menu: neither closes the day.
			button.addEventListener( 'click', function ( event ) {
				event.preventDefault();
			} );
			button.addEventListener( 'contextmenu', function ( event ) {
				event.preventDefault();
			} );
		}

		/**
		 * Choosing a kind turns the hold on (#514); choosing another while it
		 * runs lets it go, so what is held is always what is chosen.
		 */
		/**
		 * Choosing where to forward turns Forward on (#591).
		 */
		function wireForwardChoice() {
			var box = part( 'forward-to' );
			if ( box ) {
				box.addEventListener( 'change', forwardReady );
			}
		}

		function wireReclassifyChoice() {
			var box = part( 'reclassify-options' );
			if ( ! box ) {
				return;
			}
			box.addEventListener( 'change', function () {
				var hold = reclassifyHold();
				if ( returnHold && returnHold.button === hold ) {
					returnStop();
				}
				hold.disabled = ! box.querySelector( 'input:checked' );
			} );
		}

		/**
		 * The pointer and keyboard of a held button (#510, #514): Return to
		 * queue on the absent list, whose rows are drawn again on every
		 * answer, and Hold to reclassify.
		 *
		 * @param {Element|null} list     The element that holds the buttons.
		 * @param {string}       selector The held buttons.
		 */
		function wireHolds( list, selector ) {
			if ( ! list ) {
				return;
			}
			var held = function ( event ) {
				return ' ' === event.key || 'Enter' === event.key;
			};
			var returnOf = function ( event ) {
				return event.target && event.target.closest ? event.target.closest( selector ) : null;
			};
			list.addEventListener( 'pointerdown', function ( event ) {
				var button = returnOf( event );
				if ( ! button || ( 'number' === typeof event.button && event.button > 0 ) ) {
					return;
				}
				event.preventDefault();
				button.focus();
				returnStart( button );
			} );
			[ 'pointerup', 'pointercancel' ].forEach( function ( type ) {
				list.addEventListener( type, returnStop );
			} );
			// Leaving the held button, by the pointer or the focus, lets it go.
			list.addEventListener( 'pointerout', function ( event ) {
				if ( returnHold && returnOf( event ) === returnHold.button && ! returnHold.button.contains( event.relatedTarget ) ) {
					returnStop();
				}
			} );
			list.addEventListener( 'focusout', function ( event ) {
				if ( returnHold && returnOf( event ) === returnHold.button ) {
					returnStop();
				}
			} );
			list.addEventListener( 'keydown', function ( event ) {
				var button = returnOf( event );
				if ( button && held( event ) ) {
					// A key repeat finds the hold already running: returnStart() ignores it.
					event.preventDefault();
					returnStart( button );
				}
			} );
			list.addEventListener( 'keyup', function ( event ) {
				if ( returnOf( event ) && held( event ) ) {
					event.preventDefault();
					returnStop();
				}
			} );
			list.addEventListener( 'contextmenu', function ( event ) {
				if ( returnOf( event ) ) {
					event.preventDefault();
				}
			} );
		}

		/**
		 * The tab list's arrow keys, as a tab list's are (#510).
		 */
		function wireTabs() {
			var list = rootEl.querySelector( '[role="tablist"]' );
			if ( ! list ) {
				return;
			}
			list.addEventListener( 'keydown', function ( event ) {
				if ( 'ArrowRight' !== event.key && 'ArrowLeft' !== event.key && 'Home' !== event.key && 'End' !== event.key ) {
					return;
				}
				var tabs = Array.prototype.filter.call( list.querySelectorAll( '[data-wc-tab]' ), function ( button ) {
					return ! button.hidden;
				} );
				var at = tabs.indexOf( doc.activeElement );
				if ( at < 0 ) {
					return;
				}
				event.preventDefault();
				var next = 'Home' === event.key ? 0 : 'End' === event.key ? tabs.length - 1 : ( at + ( 'ArrowRight' === event.key ? 1 : tabs.length - 1 ) ) % tabs.length;
				showTab( tabs[ next ].getAttribute( 'data-wc-tab' ), true );
			} );
		}

		/**
		 * Keep Tab inside the dialog where the browser does not.
		 *
		 * @param {KeyboardEvent} event The Tab.
		 */
		function trap( event ) {
			var focusable = Array.prototype.filter.call( dialog().querySelectorAll( 'button, input' ), function ( control ) {
				return ! control.disabled && ! control.hidden;
			} );
			if ( ! focusable.length ) {
				return;
			}
			var first = focusable[ 0 ];
			var last = focusable[ focusable.length - 1 ];
			if ( event.shiftKey && doc.activeElement === first ) {
				event.preventDefault();
				last.focus();
			} else if ( ! event.shiftKey && doc.activeElement === last ) {
				event.preventDefault();
				first.focus();
			}
		}

		/**
		 * The state's change signal, or null.
		 *
		 * @return {Object|null} `url` and `heartbeat`.
		 */
		function signal() {
			var value = state && state.signal;
			return value && value.url && Number( value.heartbeat ) > 0 ? value : null;
		}

		/**
		 * Read the signal file, never from a cache.
		 *
		 * @param {string} url The file's address.
		 * @return {Promise<string|null>} What it says, null when it could not be read.
		 */
		function readSignal( url ) {
			var win = doc.defaultView;
			var controller = win && 'function' === typeof win.AbortController ? new win.AbortController() : null;
			var guard = setTimeout( function () {
				if ( controller ) {
					controller.abort();
				}
			}, SIGNAL_TIMEOUT );
			var address = url + ( -1 === url.indexOf( '?' ) ? '?' : '&' ) + 'v=' + env.now();
			return env.fetch( address, { cache: 'no-store', credentials: 'omit', signal: controller ? controller.signal : undefined } ).then( function ( response ) {
				return response.ok ? response.text() : null;
			} ).then( function ( body ) {
				clearTimeout( guard );
				var value = null === body ? '' : String( body ).trim();
				return /^\d+$/.test( value ) ? value : null;
			}, function () {
				clearTimeout( guard );
				return null;
			} );
		}

		/**
		 * One step of the signal loop (#518): the route at the heartbeat;
		 * during a pause nothing else; otherwise the signal, and the route
		 * only when it moved or could not be read.
		 *
		 * @return {Promise<*>} Settles when the step is done.
		 */
		function beat() {
			var current = signal();
			if ( ! current ) {
				return Promise.resolve( null );
			}
			if ( current.url !== signalUrl ) {
				signalUrl = current.url;
				signalLast = null;
			}
			if ( env.now() - asked >= current.heartbeat * 1000 ) {
				return refresh();
			}
			if ( state.pause || busy || polling ) {
				return Promise.resolve( null );
			}
			return readSignal( current.url ).then( function ( value ) {
				if ( null !== value && value === signalLast ) {
					return null;
				}
				signalLast = value;
				return refresh();
			} );
		}

		return {
			refresh: refresh,
			beat: beat,
			signalled: function () {
				return null !== signal();
			},
			tick: tick,
			actions: actions,
			issue: function () {
				return issue( part( 'issue' ) );
			},
			state: function () {
				return state;
			},
			hold: {
				start: holdStart,
				stop: holdStop,
			},
			returnHold: {
				start: returnStart,
				stop: returnStop,
			},
			tab: function () {
				return tab;
			},
			notifies: function () {
				return !! ( env.device && 'function' === typeof env.device.supports && env.device.supports( 'notify' ) && state && state.desk );
			},
		};
	}

	/**
	 * Start the console on the page, and keep it current while it is seen.
	 *
	 * @param {Window} win The window.
	 * @return {Object|null} The console, or null when the page has none.
	 */
	function boot( win ) {
		var el = win.document.querySelector( '[data-wc-console="root"]' );
		if ( ! el || ! win.fetch ) {
			return null;
		}
		var config = win.waitcastConsole || {};
		// A browser starts sound only after a gesture, so the context is made
		// or resumed on the operator's first touch.
		var AudioCtor = win.AudioContext || win.webkitAudioContext;
		var sound = null;
		var unlock = function () {
			if ( ! sound && AudioCtor ) {
				sound = new AudioCtor();
			}
			if ( sound && 'suspended' === sound.state ) {
				sound.resume();
			}
		};
		win.document.addEventListener( 'pointerdown', unlock );
		win.document.addEventListener( 'keydown', unlock );
		var app = createConsole( {
			root: el,
			config: config,
			fetch: win.fetch.bind( win ),
			now: function () {
				return Date.now();
			},
			location: win.location,
			// Site PWA's device library, read when used: the page may load it after this script.
			get device() {
				return win.SitePwa || null;
			},
			hidden: function () {
				return !! win.document.hidden;
			},
			audio: function () {
				return sound;
			},
		} );
		app.refresh();
		win.setInterval( function () {
			if ( ! win.document.hidden && ! app.signalled() ) {
				app.refresh();
			}
		}, Math.max( 5, Number( config.poll ) || 10 ) * 1000 );
		win.setInterval( function () {
			if ( ! win.document.hidden ) {
				app.beat();
			}
		}, SIGNAL_EVERY );
		win.setInterval( function () {
			if ( win.document.hidden && app.notifies() ) {
				app.refresh();
			}
		}, HIDDEN_POLL );
		win.setInterval( app.tick, TICK_EVERY );
		win.document.addEventListener( 'visibilitychange', function () {
			if ( ! win.document.hidden ) {
				app.refresh();
			}
		} );
		return app;
	}

	var api = { SIGNAL_EVERY: SIGNAL_EVERY, WAKE_FOR: WAKE_FOR, WAKE_NOTES: WAKE_NOTES, format: format, rule: rule, duration: duration, timeOf: timeOf, counted: counted, createConsole: createConsole, boot: boot };

	if ( typeof module === 'object' && module.exports ) {
		module.exports = api;
		return;
	}

	if ( 'loading' === root.document.readyState ) {
		root.document.addEventListener( 'DOMContentLoaded', function () {
			boot( root );
		} );
	} else {
		boot( root );
	}
}( typeof window !== 'undefined' ? window : this ) );
