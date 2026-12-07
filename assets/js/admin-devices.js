/**
 * WaitCast → Devices (#48): the QR of a new pairing code's address.
 *
 * The screen prints the code and the address as text; this draws the QR of
 * the address with `WaitCast.qr()`, so a tablet's camera opens the device
 * page with the code. Without the encoder the card shows the text alone.
 */
( function ( root ) {
	'use strict';

	/**
	 * Draw the QR in the code card.
	 *
	 * @param {Window} win The window.
	 * @return {boolean} Whether a QR was drawn.
	 */
	function init( win ) {
		var doc = win.document;
		var card = doc.querySelector( '[data-wc-pair]' );
		var slot = card ? card.querySelector( '[data-wc-pair-qr]' ) : null;
		var url = card ? card.getAttribute( 'data-wc-pair-url' ) : '';
		var qr = win.WaitCast && typeof win.WaitCast.qr === 'function' ? win.WaitCast.qr : null;
		if ( ! slot || ! url || ! qr ) {
			if ( slot ) {
				slot.hidden = true;
			}
			return false;
		}
		var svg = qr( url, doc );
		if ( ! svg ) {
			slot.hidden = true;
			return false;
		}
		slot.textContent = '';
		slot.appendChild( svg );
		return true;
	}

	if ( typeof module === 'object' && module.exports ) {
		module.exports = { init: init };
		return;
	}

	init( root );
}( typeof window !== 'undefined' ? window : this ) );
