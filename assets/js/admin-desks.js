/**
 * How a desk serves each service, on a location's Desks tab (#581).
 *
 * Each desk card has a table with one row per service of the location's
 * queues, grouped by queue (`data-wc-desk-queue`), three modes and a First
 * column that takes one mark per desk. Here: a service set to Not served
 * cannot be First, and loses the mark to No first; the groups of the queues
 * the desk does not call from are hidden (every group while no queue is
 * ticked, which means every queue); a desk that serves nothing shows the
 * reason the save will give; and a First set where the location's call
 * order has no Desk's service block (`data-wc-desk-block="0"` on the list)
 * shows the warning. The server checks all of it again; without the script
 * the form still saves.
 */
( function ( root ) {
	'use strict';

	/**
	 * Bring one desk card in line with what is chosen in it.
	 *
	 * @param {Element} card The desk's `data-wc-desk` card.
	 */
	function sync( card ) {
		var boxes = Array.prototype.slice.call( card.querySelectorAll( '[data-wc-desk-queue-box]' ) );
		var ticked = boxes.filter( function ( box ) {
			return box.checked;
		} ).map( function ( box ) {
			return box.value;
		} );
		var served = 0;
		var services = 0;
		Array.prototype.forEach.call( card.querySelectorAll( '[data-wc-desk-queue]' ), function ( group ) {
			var shown = 0 === ticked.length || -1 !== ticked.indexOf( group.getAttribute( 'data-wc-desk-queue' ) );
			group.hidden = ! shown;
			Array.prototype.forEach.call( group.querySelectorAll( '[data-wc-desk-service]' ), function ( row ) {
				var mode = row.querySelector( '[data-wc-desk-mode]:checked' );
				var off = null !== mode && 'none' === mode.value;
				var first = row.querySelector( '[data-wc-desk-first]' );
				if ( first ) {
					first.disabled = off;
					if ( off && first.checked ) {
						first.checked = false;
						var none = card.querySelector( '[data-wc-desk-first][value="0"]' );
						if ( none ) {
							none.checked = true;
						}
					}
				}
				if ( shown ) {
					services += 1;
					served += off ? 0 : 1;
				}
			} );
		} );
		var reason = card.querySelector( '[data-wc-desk-none]' );
		if ( reason ) {
			reason.hidden = 0 === services || served > 0;
		}
		var warning = card.querySelector( '[data-wc-desk-block-warning]' );
		var list = card.closest( '[data-wc-desk-block]' );
		if ( warning ) {
			var chosen = card.querySelector( '[data-wc-desk-first]:checked' );
			warning.hidden = ! list || '0' !== list.getAttribute( 'data-wc-desk-block' ) || ! chosen || '0' === chosen.value;
		}
	}

	/**
	 * Wire the page.
	 *
	 * @param {Window} win The window.
	 * @return {number} How many desk cards were found.
	 */
	function init( win ) {
		var doc = win.document;
		var cards = doc.querySelectorAll( '[data-wc-desk]' );
		Array.prototype.forEach.call( cards, sync );
		doc.addEventListener( 'change', function ( event ) {
			var target = event.target instanceof win.Element ? event.target : null;
			var card = target ? target.closest( '[data-wc-desk]' ) : null;
			if ( card ) {
				sync( card );
			}
		} );
		return cards.length;
	}

	if ( typeof module === 'object' && module.exports ) {
		module.exports = { init: init, sync: sync };
		return;
	}

	if ( 'loading' === root.document.readyState ) {
		root.document.addEventListener( 'DOMContentLoaded', function () {
			init( root );
		} );
	} else {
		init( root );
	}
}( typeof window !== 'undefined' ? window : this ) );
