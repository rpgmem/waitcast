/**
 * A colour, in one place (#693): `WaitCast.color`.
 *
 * The plugin stores a colour as `#rrggbb` in lowercase and draws text on it
 * in black or white, whichever contrasts more (WCAG 2). Both rules live here
 * and in `WaitCast\Color`, and nowhere else: `ColorRuleTest` refuses a copy,
 * and holds the two sides to the same answers on `tests/fixtures/colors.json`.
 *
 * - `hex( value )`: the colour as stored, from `#rrggbb` or `#rgb` in any
 *   case, or '' for anything else;
 * - `ink( color )`: '#000000' or '#ffffff';
 * - `contrast( a, b )`: the WCAG ratio, from 1 to 21.
 */
( function ( root ) {
	'use strict';

	var PATTERN = /^#[0-9a-f]{6}$/;
	var SHORT = /^#([0-9a-f])([0-9a-f])([0-9a-f])$/;

	/**
	 * @param {*} value The value.
	 * @return {string} `#rrggbb` in lowercase, or ''.
	 */
	function hex( value ) {
		if ( 'string' !== typeof value ) {
			return '';
		}
		var color = value.trim().toLowerCase();
		var short = SHORT.exec( color );
		if ( short ) {
			color = '#' + short[ 1 ] + short[ 1 ] + short[ 2 ] + short[ 2 ] + short[ 3 ] + short[ 3 ];
		}
		return PATTERN.test( color ) ? color : '';
	}

	/**
	 * @param {string} color A `#rrggbb` colour.
	 * @return {number} Its relative luminance, from 0 to 1.
	 */
	function luminance( color ) {
		var channels = [ 1, 3, 5 ].map( function ( at ) {
			var value = parseInt( color.substr( at, 2 ), 16 ) / 255;
			return value <= 0.04045 ? value / 12.92 : Math.pow( ( value + 0.055 ) / 1.055, 2.4 );
		} );
		return 0.2126 * channels[ 0 ] + 0.7152 * channels[ 1 ] + 0.0722 * channels[ 2 ];
	}

	/**
	 * @param {string} a A `#rrggbb` colour.
	 * @param {string} b Another.
	 * @return {number} The WCAG contrast ratio, from 1 to 21.
	 */
	function contrast( a, b ) {
		var la = luminance( a );
		var lb = luminance( b );
		return ( Math.max( la, lb ) + 0.05 ) / ( Math.min( la, lb ) + 0.05 );
	}

	/**
	 * @param {string} color A `#rrggbb` colour.
	 * @return {string} '#000000' or '#ffffff', whichever contrasts more.
	 */
	function ink( color ) {
		return contrast( color, '#000000' ) >= contrast( color, '#ffffff' ) ? '#000000' : '#ffffff';
	}

	var api = { hex: hex, ink: ink, contrast: contrast };

	if ( 'undefined' !== typeof module && module.exports ) {
		module.exports = api;
	}
	if ( root && root.document ) {
		root.WaitCast = root.WaitCast || {};
		root.WaitCast.color = api;
	}
}( 'undefined' !== typeof window ? window : null ) );
