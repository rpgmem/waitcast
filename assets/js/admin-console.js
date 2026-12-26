/**
 * WaitCast → Operator console (#127): Copy buttons and the QR of each
 * address.
 *
 * The screen prints every address as text; this draws its QR with
 * `WaitCast.qr()` and copies a `data-wc-copy` value to the clipboard. Without
 * the encoder a QR slot is hidden, and without the clipboard the button
 * selects the text beside it so it can be copied by hand.
 */
( function ( root ) {
	'use strict';

	/**
	 * How long the button says "Copied", in milliseconds.
	 */
	var COPIED_FOR = 2000;

	/**
	 * Draw the QR of every `data-wc-qr` slot.
	 *
	 * @param {Window} win The window.
	 * @return {number} How many were drawn.
	 */
	function drawQrs( win ) {
		var doc = win.document;
		var qr = win.WaitCast && typeof win.WaitCast.qr === 'function' ? win.WaitCast.qr : null;
		var drawn = 0;
		Array.prototype.forEach.call( doc.querySelectorAll( '[data-wc-qr]' ), function ( slot ) {
			var url = slot.getAttribute( 'data-wc-qr' );
			var svg = qr && url ? qr( url, doc ) : null;
			if ( ! svg ) {
				slot.hidden = true;
				return;
			}
			slot.textContent = '';
			slot.appendChild( svg );
			drawn++;
		} );
		return drawn;
	}

	/**
	 * Select the text of the `code` beside a button, for a copy by hand.
	 *
	 * @param {Window}  win    The window.
	 * @param {Element} button The button.
	 */
	function selectBeside( win, button ) {
		var holder = button.closest( '.wc-console-address' ) || button.closest( '.wc-admin-console-actions' );
		var code = holder ? holder.querySelector( '.wc-console-url' ) : null;
		var selection = win.getSelection ? win.getSelection() : null;
		if ( ! code || ! selection ) {
			return;
		}
		var range = win.document.createRange();
		range.selectNodeContents( code );
		selection.removeAllRanges();
		selection.addRange( range );
	}

	/**
	 * Say "Copied" on the button for a moment.
	 *
	 * @param {Window}  win    The window.
	 * @param {Element} button The button.
	 */
	function confirm( win, button ) {
		var label = button.querySelector( '[data-wc-copy-label]' );
		if ( ! label ) {
			return;
		}
		if ( ! button.hasAttribute( 'data-wc-copy-text' ) ) {
			button.setAttribute( 'data-wc-copy-text', label.textContent );
		}
		label.textContent = button.getAttribute( 'data-wc-copied' ) || label.textContent;
		win.setTimeout( function () {
			label.textContent = button.getAttribute( 'data-wc-copy-text' );
		}, COPIED_FOR );
	}

	/**
	 * Copy a button's value.
	 *
	 * @param {Window}  win    The window.
	 * @param {Element} button The button.
	 * @return {Promise<boolean>} Whether it reached the clipboard.
	 */
	function copy( win, button ) {
		var text = button.getAttribute( 'data-wc-copy' ) || '';
		var clipboard = win.navigator && win.navigator.clipboard;
		if ( ! clipboard || typeof clipboard.writeText !== 'function' ) {
			selectBeside( win, button );
			return Promise.resolve( false );
		}
		return clipboard.writeText( text ).then( function () {
			confirm( win, button );
			return true;
		}, function () {
			selectBeside( win, button );
			return false;
		} );
	}

	/**
	 * Draw the QR codes and listen for Copy.
	 *
	 * @param {Window} win The window.
	 * @return {number} How many QR codes were drawn.
	 */
	function init( win ) {
		win.document.addEventListener( 'click', function ( event ) {
			var button = event.target && event.target.closest ? event.target.closest( '[data-wc-copy]' ) : null;
			if ( button ) {
				event.preventDefault();
				copy( win, button );
			}
		} );
		return drawQrs( win );
	}

	if ( typeof module === 'object' && module.exports ) {
		module.exports = { init: init, copy: copy, drawQrs: drawQrs, COPIED_FOR: COPIED_FOR };
		return;
	}

	init( root );
}( typeof window !== 'undefined' ? window : this ) );
