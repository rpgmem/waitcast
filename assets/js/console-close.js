/**
 * The console's day close (#349, #579): the dialog that closes a queue's day
 * or the location's, with its choice of what happens to who is waiting, the
 * hold-to-confirm button, and the notice that counts down the Undo window.
 *
 * The console owns the state, the requests and the page, and hands them over
 * in `create()`; this module only draws the close and runs the dialog.
 */
( function ( root ) {
	'use strict';

	var format = 'undefined' !== typeof module && module.exports ? require( './format.js' ).format : root.WaitCast.format;
	// The settled state is asked again at most this often, in seconds, once
	// the Undo window is spent.
	var SETTLE_ASK = 2;
	var MODE_CARRY = 'carry';
	var MODE_DISCARD = 'discard';
	var SCOPE_QUEUE = 'queue';
	var SCOPE_LOCATION = 'location';

	/**
	 * A console's day close.
	 *
	 * @param {Object}   env           What the console hands over.
	 * @param {Element}  env.root      The console's root.
	 * @param {Object}   env.strings   Its strings.
	 * @param {number}   env.holdMs    How long the close is held, in milliseconds.
	 * @param {Function} env.state     The console's state, or null.
	 * @param {Function} env.busy      Whether a request is under way.
	 * @param {Function} env.part      An element of the console by name.
	 * @param {Function} env.field     A field inside a scope by name.
	 * @param {Function} env.setText   Write a field's text.
	 * @param {Function} env.term      A term the location names, or its fallback.
	 * @param {Function} env.serverNow The server's clock, in seconds.
	 * @param {Function} env.movedOn   Mark that the console acted.
	 * @param {Function} env.act       Send an action.
	 * @param {Function} env.refresh   Ask for the state again.
	 * @param {Function} env.counted   A count in words: none, one or many.
	 * @return {Object} The day close.
	 */
	function create( env ) {
		var rootEl = env.root;
		var doc = rootEl.ownerDocument;
		var strings = env.strings;
		var holdMs = env.holdMs;
		var part = env.part;
		var field = env.field;
		var setText = env.setText;
		var term = env.term;
		var serverNow = env.serverNow;
		var movedOn = env.movedOn;
		var act = env.act;
		var refresh = env.refresh;
		var counted = env.counted;
		var closeMode = MODE_DISCARD;
		var closeOpener = null;
		// What the dialog closes (#579): a queue's day or the location's.
		var closeScope = SCOPE_QUEUE;
		var closeQueue = 0;
		var holdTimer = null;
		var holding = false;
		var undoUntil = 0;
		var settleAsked = 0;

		/**
		 * Whether the location's day is closed, in the Undo window or for
		 * good (#349).
		 *
		 * @return {boolean} Whether it is closed.
		 */
		function locationClosed() {
			var close = env.state() && env.state().close;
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
			var close = env.state() && env.state().close;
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
			var close = env.state() && env.state().close;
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
			var close = env.state().close || null;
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
				undoUntil = pending ? env.state().now + Math.max( 0, Number( pending.seconds_left ) || 0 ) : 0;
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
			var pending = env.state() && env.state().close && env.state().close.pending;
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
			var close = env.state().close || {};
			var closed = close.closed_queues || [];
			var open = close.open_queues || [];
			card.hidden = ! closed.length || locationClosed() || !! env.state().serving;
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
			var queues = SCOPE_QUEUE === closeScope ? env.state().close.queues || [] : [];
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
			if ( ! box || dialogOpen() || ! env.state() || ! env.state().close ) {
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
			if ( holding || env.busy() || ! button || button.disabled ) {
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

		return {
			locationClosed: locationClosed,
			isDayClosed: isDayClosed,
			renderClose: renderClose,
			open: openDialog,
			closeDialog: closeDialog,
			firstPending: firstPending,
			tickPending: tickPending,
			holdStart: holdStart,
			holdStop: holdStop,
			wire: wireDialog,
		};
	}

	var api = { create: create, SETTLE_ASK: SETTLE_ASK };

	if ( typeof module === 'object' && module.exports ) {
		module.exports = api;
		return;
	}

	root.WaitCast = root.WaitCast || {};
	root.WaitCast.consoleClose = api;
}( typeof window !== 'undefined' ? window : this ) );
