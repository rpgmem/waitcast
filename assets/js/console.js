/**
 * The operator's console (#22): choose the desk, call, call again, finish,
 * forward, mark absent and issue, all through `waitcast/v1/console`.
 *
 * Where the location shows absent tickets (#346), the Absent list holds the
 * day's absent tickets the desk could serve, with Return to queue where the
 * location allows it; marking absent a ticket with no return left asks
 * first, inline, because that absence is final.
 *
 * Every route answers the console's whole state, so the screen redraws from
 * each answer and holds nothing of its own. The state is asked again every
 * few seconds while the page is visible; the clock in the state keeps the
 * elapsed times right on a computer whose clock is off.
 *
 * With Site PWA's device library (#74), a console out of sight keeps asking,
 * more slowly, and shows a notification through `SitePwa.notify()` when a
 * ticket arrives at a desk whose queue was empty. The notice carries the
 * code and the service, never a name, because it shows on a locked screen.
 */
( function ( root ) {
	'use strict';

	var TICK_EVERY = 1000;
	var HIDDEN_POLL = 30000;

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

		function field( scope, name ) {
			return scope.querySelector( '[data-wc-field="' + name + '"]' );
		}

		function setText( scope, name, text ) {
			var el = field( scope, name );
			if ( el ) {
				el.textContent = text;
			}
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
			return env.fetch( config.root + path, options ).then( function ( response ) {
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

		function apply( data ) {
			announce( state, data );
			state = data;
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

		function act( method, path, body ) {
			if ( busy ) {
				return Promise.resolve( null );
			}
			setBusy( true );
			acted++;
			return request( method, path, body ).then( apply, fail ).then( function ( result ) {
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
				var icon = part( 'priority-icon' );
				if ( icon && icon.content && icon.content.firstElementChild ) {
					el.appendChild( icon.content.firstElementChild.cloneNode( true ) );
				}
				var label = doc.createElement( 'span' );
				label.className = 'screen-reader-text';
				label.textContent = strings.priority;
				el.appendChild( label );
			}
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
			free.hidden = !! serving;
			card.hidden = ! serving;

			if ( ! serving || ! serving.final_absence ) {
				part( 'absent-confirm' ).hidden = true;
			}
			if ( serving ) {
				code( field( card, 'code' ), serving );
				setText( card, 'name', serving.name );
				setText( card, 'detail', [ serving.forwarded ? strings.forwarded : '', serving.service ].filter( Boolean ).join( ' · ' ) );
				options( part( 'forward-to' ), state.services, serviceId( serving.service ) );
			} else {
				part( 'forward' ).hidden = true;
				var last = state.last;
				setText( free, 'last', last ? format( last.absent ? strings.lastAbsent : strings.lastFinished, [ last.code, timeOf( last.finished_at || last.called_at || state.now, config ) ] ) : '' );
				var next = state.next;
				part( 'next' ).hidden = ! next;
				part( 'empty' ).hidden = !! next;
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
			setText( rootEl, 'counts', format( strings.counts, [ waiting.total - waiting.priority, waiting.priority ] ) );
			setText( rootEl, 'open-desks', [ rule( state.rule, strings ), format( strings.openDesks, [ state.open_desks ] ) ].filter( Boolean ).join( ' · ' ) );

			var list = part( 'queue' );
			var template = part( 'queue-template' );
			list.textContent = '';
			state.queue.forEach( function ( ticket ) {
				var item = template.content.firstElementChild.cloneNode( true );
				code( field( item, 'code' ), ticket );
				setText( item, 'service', ticket.service );
				setText( item, 'name', ticket.name );
				item.setAttribute( 'data-wc-issued', String( ticket.issued_at ) );
				list.appendChild( item );
			} );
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
					parts.push( strings.noReturnLeft );
				} else {
					parts.push( 1 === item.returns_left ? strings.oneReturn : format( strings.returnsLeft, [ item.returns_left ] ) );
				}
			}
			return parts.filter( Boolean ).join( ' · ' );
		}

		function renderAbsent() {
			var box = part( 'absent' );
			var absent = state.absent || { mode: 'off', list: [] };
			box.hidden = 'off' === absent.mode;
			if ( box.hidden ) {
				return;
			}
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
				var why = field( row, 'why' );
				why.textContent = item.reason || '';
				why.hidden = ! item.reason || 'absent' !== item.state || item.returns_left <= 0;
				var button = row.querySelector( '[data-wc-return]' );
				button.hidden = ! item.can_return;
				button.setAttribute( 'data-wc-return', String( item.id ) );
				row.classList.toggle( 'is-returned', 'returned' === item.state );
				if ( 'absent' === item.state ) {
					marked++;
				}
				list.appendChild( row );
			} );
			setText( rootEl, 'absent-count', format( strings.absentCount, [ marked ] ) );
			part( 'absent-empty' ).hidden = absent.list.length > 0;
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
			if ( state.pause ) {
				show( 'paused' );
				renderPaused();
				tick();
				return;
			}
			if ( ! state.desk ) {
				show( 'choose' );
				renderDesks();
				return;
			}
			show( 'work' );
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
		}

		function issue( form ) {
			var type = form.querySelector( 'input[name="type"]:checked' );
			var body = {
				service: Number( part( 'issue-service' ).value ),
				type: type ? type.value : 'general',
				name: form.querySelector( 'input[name="name"]' ).value,
			};
			return act( 'POST', '/tickets', body ).then( function ( data ) {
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
				return act( 'POST', '/call' );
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
				return act( 'POST', '/forward', { ticket: ticketId(), service: Number( part( 'forward-to' ).value ) } ).then( function ( data ) {
					if ( data ) {
						toggle( 'forward', 'forward-open', false );
					}
					return data;
				} );
			},
			'forward-open': function () {
				toggle( 'forward', 'forward-open', part( 'forward' ).hidden );
				return Promise.resolve( null );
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
				toggle( 'issue', 'issue-open', false );
				return Promise.resolve( null );
			},
			end: function () {
				return act( 'POST', '/release' ).then( function ( data ) {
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
			var target = event.target.closest( '[data-wc-action], [data-wc-desk], [data-wc-reason], [data-wc-return]' );
			if ( ! target || target.disabled ) {
				return;
			}
			if ( target.hasAttribute( 'data-wc-return' ) ) {
				actions.giveBack( Number( target.getAttribute( 'data-wc-return' ) ) );
				return;
			}
			if ( target.hasAttribute( 'data-wc-reason' ) ) {
				act( 'POST', '/pause', { reason: target.getAttribute( 'data-wc-reason' ) } );
				return;
			}
			if ( target.hasAttribute( 'data-wc-desk' ) ) {
				act( 'POST', '/desk', { desk: Number( target.getAttribute( 'data-wc-desk' ) ), app: !! config.app } );
				return;
			}
			var action = actions[ target.getAttribute( 'data-wc-action' ) ];
			if ( action ) {
				action();
			}
		} );

		part( 'issue' ).addEventListener( 'submit', function ( event ) {
			event.preventDefault();
			issue( event.target );
		} );

		return {
			refresh: refresh,
			tick: tick,
			actions: actions,
			issue: function () {
				return issue( part( 'issue' ) );
			},
			state: function () {
				return state;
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
		} );
		app.refresh();
		win.setInterval( function () {
			if ( ! win.document.hidden ) {
				app.refresh();
			}
		}, Math.max( 5, Number( config.poll ) || 10 ) * 1000 );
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

	var api = { format: format, rule: rule, duration: duration, timeOf: timeOf, createConsole: createConsole, boot: boot };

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
