/**
 * A service's card colour on a location's Services tab (#345).
 *
 * Each `data-wc-card-color` fieldset holds radios named `[card_color]`: ''
 * for the panel's own colour, a swatch's `#rrggbb`, or `custom`, which takes
 * the colour field beside it. Choosing in the colour field ticks `custom`, and
 * the sample card (`data-wc-card-preview`) shows the chosen colour with the
 * text colour a panel would put on it: black or white, whichever contrasts
 * more, as `Panel\Config::ink()` decides. With the panel's colour the sample
 * hides, since each panel has its own. Without this script the radios and the
 * colour field still post, and the sample stays hidden.
 */
( function ( root ) {
	'use strict';

	var COLOR = /^#[0-9a-f]{6}$/;

	/**
	 * A colour's relative luminance (WCAG 2).
	 *
	 * @param {string} color A `#rrggbb` colour.
	 * @return {number} From 0 to 1.
	 */
	function luminance( color ) {
		var channels = [ 1, 3, 5 ].map( function ( at ) {
			var value = parseInt( color.substr( at, 2 ), 16 ) / 255;
			return value <= 0.04045 ? value / 12.92 : Math.pow( ( value + 0.055 ) / 1.055, 2.4 );
		} );
		return 0.2126 * channels[ 0 ] + 0.7152 * channels[ 1 ] + 0.0722 * channels[ 2 ];
	}

	/**
	 * The WCAG contrast ratio of two colours.
	 *
	 * @param {string} a A `#rrggbb` colour.
	 * @param {string} b Another.
	 * @return {number} From 1 to 21.
	 */
	function contrast( a, b ) {
		var la = luminance( a );
		var lb = luminance( b );
		return ( Math.max( la, lb ) + 0.05 ) / ( Math.min( la, lb ) + 0.05 );
	}

	/**
	 * The text colour on a card: black or white, whichever contrasts more.
	 *
	 * @param {string} color A `#rrggbb` colour.
	 * @return {string} `#000000` or `#ffffff`.
	 */
	function ink( color ) {
		return contrast( color, '#000000' ) >= contrast( color, '#ffffff' ) ? '#000000' : '#ffffff';
	}

	/**
	 * The colour a fieldset holds now: '' for the panel's, else `#rrggbb`.
	 *
	 * @param {Element} set The fieldset.
	 * @return {string} The colour, or ''.
	 */
	function chosen( set ) {
		var radio = set.querySelector( 'input[type="radio"]:checked' );
		var value = radio ? radio.value : '';
		if ( 'custom' === value ) {
			var field = set.querySelector( 'input[type="color"]' );
			value = field ? field.value : '';
		}
		value = String( value ).toLowerCase();
		return COLOR.test( value ) ? value : '';
	}

	/**
	 * Paint a fieldset's sample card.
	 *
	 * @param {Element} set The fieldset.
	 */
	function paint( set ) {
		var preview = set.querySelector( '[data-wc-card-preview]' );
		if ( ! preview ) {
			return;
		}
		var color = chosen( set );
		preview.hidden = '' === color;
		if ( color ) {
			preview.style.setProperty( '--wc-card-bg', color );
			preview.style.setProperty( '--wc-card-ink', ink( color ) );
		}
	}

	/**
	 * Wire every card colour on the page.
	 *
	 * @param {Window} win The window.
	 * @return {number} How many fieldsets were wired.
	 */
	function init( win ) {
		var sets = win.document.querySelectorAll( '[data-wc-card-color]' );
		Array.prototype.forEach.call( sets, function ( set ) {
			var field = set.querySelector( 'input[type="color"]' );
			var custom = set.querySelector( 'input[type="radio"][value="custom"]' );
			if ( field && custom ) {
				field.addEventListener( 'input', function () {
					custom.checked = true;
					paint( set );
				} );
			}
			set.addEventListener( 'change', function () {
				paint( set );
			} );
			paint( set );
		} );
		return sets.length;
	}

	if ( typeof module === 'object' && module.exports ) {
		module.exports = { init: init, ink: ink, contrast: contrast };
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
