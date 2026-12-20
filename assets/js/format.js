/**
 * A translated string with its placeholders filled (#689).
 *
 * The strings come from the site, translated, so a translation may reorder
 * them (`%2$s … %1$s`) or a source string may gain a placeholder: every
 * script fills them through this one function, `WaitCast.format()`, never
 * by hand.
 *
 * - `%s` is the value as text, `%d` the value as an integer, as PHP's
 *   `sprintf()` writes it (a value that is not a number is 0);
 * - `%1$s` / `%2$d` take the value by its position, the others in order;
 * - a zero-padded width (`%02d`) pads with zeros;
 * - `%%` is a percent sign;
 * - a placeholder with no value is left out, never printed.
 *
 * The values are an array, or the arguments after the string.
 */
( function ( root ) {
	'use strict';

	var PLACEHOLDER = /%(?:%|(?:(\d+)\$)?(0(\d+))?([sd]))/g;

	/**
	 * @param {string} text   The string.
	 * @param {Array|*} values The values, or the first of them.
	 * @return {string} The string with its placeholders filled.
	 */
	function format( text, values ) {
		var list = Array.isArray( values ) ? values : Array.prototype.slice.call( arguments, 1 );
		var next = 0;
		return String( null === text || undefined === text ? '' : text ).replace( PLACEHOLDER, function ( match, position, pad, width, kind ) {
			if ( '%%' === match ) {
				return '%';
			}
			var index = position ? Number( position ) - 1 : next++;
			var value = list[ index ];
			if ( null === value || undefined === value ) {
				return '';
			}
			var shown = 'd' === kind ? String( Math.trunc( Number( value ) ) || 0 ) : String( value );
			if ( pad ) {
				while ( shown.length < Number( width ) ) {
					shown = '0' + shown;
				}
			}
			return shown;
		} );
	}

	if ( 'undefined' !== typeof module && module.exports ) {
		module.exports = { format: format };
	}
	if ( root && root.document ) {
		root.WaitCast = root.WaitCast || {};
		root.WaitCast.format = format;
	}
}( 'undefined' !== typeof window ? window : null ) );
