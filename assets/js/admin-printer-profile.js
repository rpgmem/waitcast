/**
 * WaitCast → Devices → an issuer → Printing (#610): the printer's brand.
 *
 * Choosing a brand fills the paper's three fields (the QR, the characters
 * per line, the table number) with the brand's values, which the field
 * carries in `data-wc-printer-profiles`; the fields stay editable, and the
 * "adjusted" mark shows while they differ from the brand's. Custom has no
 * values, so choosing it changes no field. The suggestion's button picks
 * its brand in the form the same way, and nothing is kept until the form
 * is saved: that save is the confirmation.
 */
( function ( root ) {
	'use strict';

	/**
	 * The checked radio's value in a group, or ''.
	 *
	 * @param {HTMLFormElement} form The form.
	 * @param {string}          name The group's name.
	 * @return {string} The value.
	 */
	function checked( form, name ) {
		var radio = form.querySelector( 'input[name="' + name + '"]:checked' );
		return radio ? radio.value : '';
	}

	/**
	 * Check the radio of a group that holds a value.
	 *
	 * @param {HTMLFormElement} form  The form.
	 * @param {string}          name  The group's name.
	 * @param {string}          value The value.
	 */
	function check( form, name, value ) {
		Array.prototype.forEach.call( form.querySelectorAll( 'input[name="' + name + '"]' ), function ( radio ) {
			radio.checked = radio.value === value;
		} );
	}

	/**
	 * Wire the brand field.
	 *
	 * @param {Window} win The window.
	 * @return {?{adjusted: function(): boolean}} The control, or null without the field.
	 */
	function init( win ) {
		var doc = win.document;
		var field = doc.querySelector( '[data-wc-printer-profiles]' );
		var select = doc.querySelector( 'select[name="print_profile"]' );
		var form = select ? select.form : null;
		if ( ! field || ! form ) {
			return null;
		}
		var profiles = {};
		try {
			profiles = JSON.parse( field.getAttribute( 'data-wc-printer-profiles' ) || '{}' ) || {};
		} catch ( e ) {
			profiles = {};
		}
		var mark = field.querySelector( '[data-wc-printer-adjusted]' );
		var number = form.querySelector( 'input[name="print_codepage_number"]' );

		function adjusted() {
			var brand = profiles[ select.value ];
			if ( ! brand ) {
				return false;
			}
			return brand.qr !== checked( form, 'print_qr' ) ||
				String( brand.columns ) !== checked( form, 'print_columns' ) ||
				brand.number !== ( number ? number.value.trim() : '' );
		}

		function render() {
			if ( mark ) {
				mark.hidden = ! adjusted();
			}
		}

		function fill() {
			var brand = profiles[ select.value ];
			if ( brand ) {
				check( form, 'print_qr', brand.qr );
				check( form, 'print_columns', String( brand.columns ) );
				if ( number ) {
					number.value = brand.number;
				}
			}
			render();
		}

		select.addEventListener( 'change', fill );
		form.addEventListener( 'input', render );
		form.addEventListener( 'change', function ( event ) {
			if ( event.target !== select ) {
				render();
			}
		} );
		Array.prototype.forEach.call( doc.querySelectorAll( '[data-wc-printer-suggest]' ), function ( button ) {
			button.addEventListener( 'click', function () {
				var id = button.getAttribute( 'data-wc-printer-suggest' ) || '';
				if ( ! profiles[ id ] ) {
					return;
				}
				select.value = id;
				fill();
				// The form changed: let the other scripts know, as a person's choice would.
				select.dispatchEvent( new win.Event( 'input', { bubbles: true } ) );
				var box = button.closest( '[data-wc-printer-suggestion]' );
				if ( box ) {
					box.hidden = true;
				}
				select.focus();
			} );
		} );
		render();
		return { adjusted: adjusted };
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
