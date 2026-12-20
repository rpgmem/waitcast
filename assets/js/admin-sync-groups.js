/**
 * Devices → Sync groups (#651): the side card lists only the panels of the
 * location chosen for the group.
 *
 * Each panel's row carries `data-wc-sync-panel="<location id>"`. Choosing
 * another location shows that location's panels, and unticks the ones it
 * hides, so a group never posts a panel of another location. The server
 * renders the rows of the stored location already shown, and refuses a
 * panel of another location whatever is posted; without this script every
 * row the server rendered stays as it is.
 */
( function ( root ) {
	'use strict';

	/**
	 * Show the panels of the chosen location, hide and untick the others,
	 * and say so when the location has none.
	 *
	 * @param {Element} form The group's form.
	 * @return {number} The panels shown.
	 */
	function follow( form ) {
		var location = form.querySelector( '[data-wc-sync-location]' );
		var shown = 0;
		Array.prototype.forEach.call( form.querySelectorAll( '[data-wc-sync-panel]' ), function ( row ) {
			var here = row.getAttribute( 'data-wc-sync-panel' ) === location.value;
			row.hidden = ! here;
			if ( here ) {
				shown++;
				return;
			}
			Array.prototype.forEach.call( row.querySelectorAll( 'input[type="checkbox"]' ), function ( box ) {
				box.checked = false;
			} );
		} );
		var none = form.querySelector( '[data-wc-sync-none]' );
		if ( none ) {
			none.hidden = shown > 0;
		}
		return shown;
	}

	/**
	 * Tie the panel list to the location of each group form.
	 *
	 * @param {Window} win The window.
	 * @return {number} The forms followed.
	 */
	function init( win ) {
		var count = 0;
		Array.prototype.forEach.call( win.document.querySelectorAll( '[data-wc-sync-form]' ), function ( form ) {
			var location = form.querySelector( '[data-wc-sync-location]' );
			if ( ! location ) {
				return;
			}
			count++;
			location.addEventListener( 'change', function () {
				follow( form );
			} );
			follow( form );
		} );
		return count;
	}

	if ( typeof module === 'object' && module.exports ) {
		module.exports = { init: init, follow: follow };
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
