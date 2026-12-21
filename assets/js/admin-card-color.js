/**
 * A service's card colour on a location's Services tab (#345).
 *
 * Each `data-wc-card-color` fieldset holds radios named `[card_color]`: ''
 * for the panel's own colour, a swatch's `#rrggbb`, or `custom`, which takes
 * the colour field beside it. Choosing in the colour field ticks `custom`, and
 * the sample card (`data-wc-card-preview`) shows the chosen colour with the
 * text colour a panel would put on it: black or white, whichever contrasts
 * more, as `WaitCast.color.ink()` decides, the same rule as the site's
 * `WaitCast\Color::ink()`. With the panel's colour the sample hides, since
 * each panel has its own. Without this script the radios and the colour
 * field still post, and the sample stays hidden.
 */
( function ( root ) {
	'use strict';

	var Colors = 'undefined' !== typeof module && module.exports ? require( './color.js' ) : root.WaitCast.color;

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
		return Colors.hex( value );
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
			preview.style.setProperty( '--wc-card-ink', Colors.ink( color ) );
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
