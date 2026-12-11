/**
 * A setting that only matters while a toggle is on (#356).
 *
 * An element carrying `data-wc-shown-by="<id>"` shows only while the
 * checkbox with that id is ticked, and hides the moment it is unticked.
 * The server renders it with `hidden` already set, so it never flashes,
 * and a hidden field still posts, so turning the toggle off never loses
 * what is under it. Without this script the element keeps what the server
 * rendered.
 */
( function ( root ) {
	'use strict';

	/**
	 * Show or hide every element that follows one toggle.
	 *
	 * @param {Document} doc    The document.
	 * @param {Element}  toggle The checkbox.
	 */
	function follow( doc, toggle ) {
		var shown = doc.querySelectorAll( '[data-wc-shown-by]' );
		Array.prototype.forEach.call( shown, function ( element ) {
			if ( element.getAttribute( 'data-wc-shown-by' ) === toggle.id ) {
				element.hidden = ! toggle.checked;
			}
		} );
	}

	/**
	 * Tie each dependent element to its toggle.
	 *
	 * @param {Window} win The window.
	 * @return {number} The toggles followed.
	 */
	function init( win ) {
		var doc = win.document;
		var seen = {};
		var count = 0;
		Array.prototype.forEach.call( doc.querySelectorAll( '[data-wc-shown-by]' ), function ( element ) {
			var id = element.getAttribute( 'data-wc-shown-by' );
			var toggle = doc.getElementById( id );
			if ( seen[ id ] || ! toggle || 'checkbox' !== toggle.type ) {
				return;
			}
			seen[ id ] = true;
			count++;
			toggle.addEventListener( 'change', function () {
				follow( doc, toggle );
			} );
			follow( doc, toggle );
		} );
		return count;
	}

	if ( typeof module === 'object' && module.exports ) {
		module.exports = { init: init };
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
