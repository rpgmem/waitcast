/**
 * A QR code as an SVG element (#40), through the vendored `qrcodegen`.
 *
 * `window.WaitCast.qr( text, doc )` returns an `<svg>` built node by node, so
 * the text never lands as markup, or null when the encoder is missing or the
 * text does not fit. Medium error correction: a code on a kiosk screen or a
 * monitor is read through glass, at an angle. Four modules of quiet zone, as
 * the standard asks, on a white ground whatever the page's colours.
 */
( function ( root ) {
	'use strict';

	var NS = 'http://www.w3.org/2000/svg';
	var BORDER = 4;

	/**
	 * The SVG of a QR code.
	 *
	 * @param {Object} lib  The `qrcodegen` namespace.
	 * @param {string} text The text to encode.
	 * @param {Object} doc  The document to build in.
	 * @return {?Element} The `<svg>`, or null.
	 */
	function draw( lib, text, doc ) {
		if ( ! lib || ! lib.QrCode || ! text ) {
			return null;
		}
		var qr;
		try {
			qr = lib.QrCode.encodeText( String( text ), lib.QrCode.Ecc.MEDIUM );
		} catch {
			return null;
		}
		var size = qr.size + BORDER * 2;
		var path = '';
		for ( var y = 0; y < qr.size; y++ ) {
			for ( var x = 0; x < qr.size; x++ ) {
				if ( qr.getModule( x, y ) ) {
					path += 'M' + ( x + BORDER ) + ' ' + ( y + BORDER ) + 'h1v1h-1z';
				}
			}
		}
		var svg = doc.createElementNS( NS, 'svg' );
		svg.setAttribute( 'viewBox', '0 0 ' + size + ' ' + size );
		svg.setAttribute( 'shape-rendering', 'crispEdges' );
		svg.setAttribute( 'aria-hidden', 'true' );
		svg.setAttribute( 'focusable', 'false' );
		var ground = doc.createElementNS( NS, 'rect' );
		ground.setAttribute( 'width', String( size ) );
		ground.setAttribute( 'height', String( size ) );
		ground.setAttribute( 'fill', '#fff' );
		var modules = doc.createElementNS( NS, 'path' );
		modules.setAttribute( 'd', path );
		modules.setAttribute( 'fill', '#000' );
		svg.appendChild( ground );
		svg.appendChild( modules );
		return svg;
	}

	if ( 'undefined' !== typeof module && module.exports ) {
		module.exports = { draw: draw };
	}
	if ( root && root.document ) {
		root.WaitCast = root.WaitCast || {};
		root.WaitCast.qr = function ( text, doc ) {
			return draw( root.qrcodegen, text, doc || root.document );
		};
	}
}( 'undefined' !== typeof window ? window : null ) );
