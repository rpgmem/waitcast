/**
 * The two-column picker of the admin screens (#621), drawn by
 * `Admin\TransferList`: Free Form Certificate's audience picker under this
 * plugin's prefix, without jQuery.
 *
 * A click highlights an item, a double click or Enter moves it, the four
 * buttons move the highlighted or every item, and each column's filter hides
 * what does not match. Every item keeps its server order in either column.
 * Moving an item only moves its `li` and switches its hidden input: enabled on
 * the right, disabled on the left, so the form posts the chosen ids and the
 * page posts the same without the script. A fixed item never moves. Each
 * change dispatches `wc:transfer-change` on the list.
 */
( function ( root ) {
	'use strict';

	/**
	 * One column of a list.
	 *
	 * @param {Element} list The `data-wc-transfer` element.
	 * @param {string}  side `available` or `selected`.
	 * @return {Element|null} The column's `ul`.
	 */
	function items( list, side ) {
		return list.querySelector( '[data-wc-transfer-side="' + side + '"] .wc-transfer-items' );
	}

	/**
	 * Bring the counts in line with the columns.
	 *
	 * @param {Element} list The list.
	 */
	function count( list ) {
		Array.prototype.forEach.call( list.querySelectorAll( '[data-wc-transfer-side]' ), function ( col ) {
			var out = col.querySelector( '[data-wc-transfer-count]' );
			if ( out ) {
				out.textContent = String( col.querySelectorAll( '[data-wc-transfer-item]' ).length );
			}
		} );
	}

	/**
	 * Put an item in a column at its server place.
	 *
	 * @param {Element} ul   The column.
	 * @param {Element} item The item.
	 */
	function place( ul, item ) {
		var order = Number( item.getAttribute( 'data-wc-transfer-order' ) );
		var after = Array.prototype.filter.call( ul.children, function ( other ) {
			return Number( other.getAttribute( 'data-wc-transfer-order' ) ) > order;
		} );
		ul.insertBefore( item, after.length ? after[ 0 ] : null );
	}

	/**
	 * Move items to a side.
	 *
	 * @param {Element}   list  The list.
	 * @param {Element[]} moved The items; fixed ones are left where they are.
	 * @param {string}    side  `available` or `selected`.
	 * @return {number} How many moved.
	 */
	function move( list, moved, side ) {
		var ul = items( list, side );
		var done = 0;
		moved.forEach( function ( item ) {
			if ( ! ul || item.classList.contains( 'is-fixed' ) || item.parentNode === ul ) {
				return;
			}
			place( ul, item );
			item.setAttribute( 'aria-selected', 'false' );
			var input = item.querySelector( 'input[type="hidden"]' );
			if ( input ) {
				input.disabled = 'available' === side;
			}
			done += 1;
		} );
		if ( done > 0 ) {
			count( list );
			filter( list );
			list.dispatchEvent( new CustomEvent( 'wc:transfer-change', { bubbles: true } ) );
		}
		return done;
	}

	/**
	 * Apply each column's filter.
	 *
	 * @param {Element} list The list.
	 */
	function filter( list ) {
		Array.prototype.forEach.call( list.querySelectorAll( '[data-wc-transfer-side]' ), function ( col ) {
			var field = col.querySelector( '[data-wc-transfer-filter]' );
			var term = field ? field.value.trim().toLowerCase() : '';
			Array.prototype.forEach.call( col.querySelectorAll( '[data-wc-transfer-item]' ), function ( item ) {
				item.hidden = '' !== term && -1 === ( item.getAttribute( 'data-wc-transfer-search' ) || '' ).indexOf( term );
			} );
		} );
	}

	/**
	 * The side an item is on.
	 *
	 * @param {Element} item The item.
	 * @return {string} `available` or `selected`.
	 */
	function sideOf( item ) {
		var col = item.closest( '[data-wc-transfer-side]' );
		return col ? col.getAttribute( 'data-wc-transfer-side' ) : '';
	}

	/**
	 * The other side.
	 *
	 * @param {string} side A side.
	 * @return {string} The other one.
	 */
	function other( side ) {
		return 'available' === side ? 'selected' : 'available';
	}

	/**
	 * What a button moves: the highlighted items of one side, or every
	 * visible one.
	 *
	 * @param {Element} list   The list.
	 * @param {string}  action `add`, `add-all`, `remove` or `remove-all`.
	 * @return {number} How many moved.
	 */
	function act( list, action ) {
		var from = 0 === action.indexOf( 'add' ) ? 'available' : 'selected';
		var all = -1 !== action.indexOf( '-all' );
		var ul = items( list, from );
		if ( ! ul ) {
			return 0;
		}
		var chosen = Array.prototype.filter.call( ul.querySelectorAll( '[data-wc-transfer-item]' ), function ( item ) {
			return ! item.hidden && ( all || 'true' === item.getAttribute( 'aria-selected' ) );
		} );
		return move( list, chosen, other( from ) );
	}

	/**
	 * Wire one list.
	 *
	 * @param {Element} list The `data-wc-transfer` element.
	 */
	function bind( list ) {
		if ( list.getAttribute( 'data-wc-transfer-bound' ) ) {
			return;
		}
		list.setAttribute( 'data-wc-transfer-bound', '1' );
		list.addEventListener( 'click', function ( event ) {
			var button = event.target.closest( '[data-wc-transfer-action]' );
			if ( button ) {
				act( list, button.getAttribute( 'data-wc-transfer-action' ) );
				return;
			}
			var item = event.target.closest( '[data-wc-transfer-item]' );
			if ( item && ! item.classList.contains( 'is-fixed' ) ) {
				item.setAttribute( 'aria-selected', 'true' === item.getAttribute( 'aria-selected' ) ? 'false' : 'true' );
			}
		} );
		list.addEventListener( 'dblclick', function ( event ) {
			var item = event.target.closest( '[data-wc-transfer-item]' );
			if ( item ) {
				move( list, [ item ], other( sideOf( item ) ) );
			}
		} );
		list.addEventListener( 'keydown', function ( event ) {
			var item = event.target.closest( '[data-wc-transfer-item]' );
			if ( ! item ) {
				// Enter in a filter must not submit the location's form.
				if ( 'Enter' === event.key && event.target.matches( '[data-wc-transfer-filter]' ) ) {
					event.preventDefault();
				}
				return;
			}
			if ( 'Enter' === event.key ) {
				event.preventDefault();
				move( list, [ item ], other( sideOf( item ) ) );
			} else if ( ' ' === event.key ) {
				event.preventDefault();
				item.setAttribute( 'aria-selected', 'true' === item.getAttribute( 'aria-selected' ) ? 'false' : 'true' );
			}
		} );
		list.addEventListener( 'input', function ( event ) {
			if ( event.target.matches( '[data-wc-transfer-filter]' ) ) {
				filter( list );
			}
		} );
	}

	/**
	 * Wire every list under a root.
	 *
	 * @param {Document|Element} scope Where to look.
	 */
	function init( scope ) {
		Array.prototype.forEach.call( scope.querySelectorAll( '[data-wc-transfer]' ), bind );
	}

	if ( 'undefined' !== typeof module && module.exports ) {
		module.exports = { init: init, move: move, act: act, filter: filter };
	}
	if ( root.document ) {
		if ( 'loading' === root.document.readyState ) {
			root.document.addEventListener( 'DOMContentLoaded', function () {
				init( root.document );
			} );
		} else {
			init( root.document );
		}
	}
}( 'undefined' !== typeof window ? window : this ) );
