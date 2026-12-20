/**
 * The ↑ / ↓ buttons of a location's queues, services and desks (#340).
 *
 * A list is a `data-wc-order` element (`queues`, `services` or `desks`, with
 * `data-wc-order-location` and, for services, `data-wc-order-queue`); its items
 * are its `data-wc-order-item` children, each carrying its id, and an item owns
 * the siblings after it up to the next one (a row of errors under a table
 * row). A move changes places in the page, then saves the whole order through
 * `POST waitcast/v1/locations/<id>/order`; a refusal puts the list back. The
 * tab's form is left alone, so what was typed and not saved stays. The
 * Content screen's items move the same way through its own script.
 */
( function ( root ) {
	'use strict';

	/**
	 * An item's own move buttons, not those of a list inside it.
	 *
	 * @param {Element} item The item.
	 * @return {Element[]} Its buttons.
	 */
	function buttons( item ) {
		return Array.prototype.filter.call( item.querySelectorAll( '[data-wc-move]' ), function ( button ) {
			return button.closest( '[data-wc-order-item]' ) === item;
		} );
	}

	/**
	 * A list's items, in page order.
	 *
	 * @param {Element} list The list.
	 * @return {Element[]} The items.
	 */
	function items( list ) {
		return Array.prototype.filter.call( list.children, function ( child ) {
			return child.hasAttribute( 'data-wc-order-item' );
		} );
	}

	/**
	 * Disable ↑ on the first item and ↓ on the last.
	 *
	 * @param {Element} list The list.
	 */
	function edges( list ) {
		var all = items( list );
		all.forEach( function ( item, index ) {
			buttons( item ).forEach( function ( button ) {
				var up = '-1' === button.getAttribute( 'data-wc-move' );
				button.disabled = up ? 0 === index : index === all.length - 1;
			} );
		} );
	}

	/**
	 * An item and the siblings it owns.
	 *
	 * @param {Element} item The item.
	 * @return {Node[]} The nodes, in page order.
	 */
	function group( item ) {
		var nodes = [ item ];
		var next = item.nextSibling;
		while ( next && ! ( next.nodeType === 1 && next.hasAttribute( 'data-wc-order-item' ) ) ) {
			nodes.push( next );
			next = next.nextSibling;
		}
		return nodes;
	}

	/**
	 * Put a list's items in the given order.
	 *
	 * @param {Element}   list  The list.
	 * @param {Element[]} order Every item of the list.
	 */
	function place( list, order ) {
		var groups = items( list ).map( group );
		var last = groups[ groups.length - 1 ];
		var anchor = last ? last[ last.length - 1 ].nextSibling : null;
		order.forEach( function ( item ) {
			group( item ).forEach( function ( node ) {
				list.insertBefore( node, anchor );
			} );
		} );
	}

	/**
	 * Say how the last move went.
	 *
	 * @param {Document} doc   The document.
	 * @param {string}   text  The words.
	 * @param {boolean}  error Whether it failed.
	 */
	function status( doc, text, error ) {
		var slot = doc.querySelector( '[data-wc-order-status]' );
		if ( ! slot ) {
			return;
		}
		slot.textContent = text;
		slot.classList.toggle( 'is-error', error );
	}

	/**
	 * Save a list's order.
	 *
	 * @param {Window}  win  The window.
	 * @param {Element} list The list.
	 * @return {Promise<boolean>} Whether the site took it.
	 */
	function save( win, list ) {
		var config = win.waitcastOrder || {};
		var body = {
			kind: list.getAttribute( 'data-wc-order' ),
			ids: items( list ).map( function ( item ) {
				return parseInt( item.getAttribute( 'data-wc-order-item' ), 10 );
			} ),
		};
		if ( list.hasAttribute( 'data-wc-order-queue' ) ) {
			body.queue = parseInt( list.getAttribute( 'data-wc-order-queue' ), 10 );
		}
		if ( typeof win.fetch !== 'function' || ! config.url ) {
			return Promise.resolve( false );
		}
		return win.fetch( config.url + list.getAttribute( 'data-wc-order-location' ) + '/order?_locale=user', {
			method: 'POST',
			credentials: 'same-origin',
			headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-WP-Nonce': config.nonce || '' },
			body: JSON.stringify( body ),
		} ).then( function ( answer ) {
			return answer.ok;
		}, function () {
			return false;
		} );
	}

	/**
	 * Move an item one place and save the order; a refusal puts it back.
	 *
	 * @param {Window}  win    The window.
	 * @param {Element} button The ↑ or ↓ button.
	 * @return {Promise<boolean>} Whether the move was saved.
	 */
	function move( win, button ) {
		var config = win.waitcastOrder || {};
		var item = button.closest( '[data-wc-order-item]' );
		var list = item ? item.parentElement : null;
		if ( ! list || ! list.hasAttribute( 'data-wc-order' ) || list.getAttribute( 'aria-busy' ) === 'true' ) {
			return Promise.resolve( false );
		}
		var before = items( list );
		var at = before.indexOf( item );
		var to = at + parseInt( button.getAttribute( 'data-wc-move' ), 10 );
		if ( to < 0 || to >= before.length ) {
			return Promise.resolve( false );
		}
		var after = before.slice();
		after.splice( to, 0, after.splice( at, 1 )[ 0 ] );
		place( list, after );
		edges( list );
		if ( button.disabled ) {
			var other = buttons( item ).filter( function ( each ) {
				return ! each.disabled;
			} )[ 0 ];
			if ( other ) {
				other.focus();
			}
		} else {
			button.focus();
		}
		list.setAttribute( 'aria-busy', 'true' );
		return save( win, list ).then( function ( ok ) {
			list.removeAttribute( 'aria-busy' );
			if ( ! ok ) {
				place( list, before );
				edges( list );
			}
			status( win.document, ok ? config.saved || '' : config.failed || '', ! ok );
			return ok;
		} );
	}

	/**
	 * Set the buttons of every list and listen for a move.
	 *
	 * @param {Window} win The window.
	 * @return {number} How many lists were found.
	 */
	function init( win ) {
		var lists = win.document.querySelectorAll( '[data-wc-order]' );
		Array.prototype.forEach.call( lists, edges );
		win.document.addEventListener( 'click', function ( event ) {
			var button = event.target && event.target.closest ? event.target.closest( '[data-wc-order-item] [data-wc-move]' ) : null;
			if ( button ) {
				event.preventDefault();
				move( win, button );
			}
		} );
		return lists.length;
	}

	if ( typeof module === 'object' && module.exports ) {
		module.exports = { init: init, move: move, edges: edges };
		return;
	}

	init( root );
}( typeof window !== 'undefined' ? window : this ) );
