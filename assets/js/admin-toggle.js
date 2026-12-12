/**
 * A setting that only matters while a toggle is on (#356).
 *
 * An element carrying `data-wc-shown-by="<id>"` shows only while the
 * checkbox with that id is ticked, and hides the moment it is unticked.
 * The server renders it with `hidden` already set, so it never flashes,
 * and a hidden field still posts, so turning the toggle off never loses
 * what is under it. Without this script the element keeps what the server
 * rendered.
 *
 * The control may also be a `<select>` (#376): the element then names the
 * values it shows for in `data-wc-shown-for`, separated by spaces, and
 * shows while the select holds one of them.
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
				element.hidden = ! on( toggle, element );
			}
		} );
	}

	/**
	 * Whether a control shows an element: a ticked checkbox, or a select
	 * holding one of the element's `data-wc-shown-for` values.
	 *
	 * @param {Element} toggle  The checkbox or the select.
	 * @param {Element} element The dependent element.
	 * @return {boolean} Whether it shows.
	 */
	function on( toggle, element ) {
		if ( 'checkbox' === toggle.type ) {
			return toggle.checked;
		}
		var values = ( element.getAttribute( 'data-wc-shown-for' ) || '' ).split( ' ' );
		return -1 !== values.indexOf( toggle.value );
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
			if ( seen[ id ] || ! toggle || ( 'checkbox' !== toggle.type && 'SELECT' !== toggle.tagName ) ) {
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
