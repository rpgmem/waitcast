/**
 * The encryption key card on Settings → WaitCast: a suggested line for
 * wp-config.php, made here and never sent.
 *
 * The key is 48 characters from a 64-character alphabet, each taken from one
 * byte of crypto.getRandomValues() by its six low bits, so every character is
 * equally likely: 288 bits. The alphabet has no quote and no backslash, so the
 * line pastes into PHP as it is.
 */
( function ( root ) {
	'use strict';

	var ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-_';
	var LENGTH = 48;

	/**
	 * A random key.
	 *
	 * @param {Crypto} crypto The browser's crypto.
	 * @return {string} The key.
	 */
	function generate( crypto ) {
		var bytes = new Uint8Array( LENGTH );
		crypto.getRandomValues( bytes );
		var out = '';
		for ( var i = 0; i < bytes.length; i++ ) {
			out += ALPHABET.charAt( bytes[ i ] & 63 );
		}
		return out;
	}

	/**
	 * The line to paste.
	 *
	 * @param {string} constant The constant's name.
	 * @param {string} key      The key.
	 * @return {string} The line.
	 */
	function line( constant, key ) {
		return "define( '" + constant + "', '" + key + "' );";
	}

	/**
	 * Wire the card.
	 *
	 * @param {Window} win    The window.
	 * @param {Object} config The page's data (constant, strings).
	 * @return {Object|null} The card's actions, or null when it is not there.
	 */
	function init( win, config ) {
		var doc = win.document;
		var field = doc.querySelector( '[data-wc-key-line]' );
		if ( ! field || ! win.crypto || ! win.crypto.getRandomValues ) {
			return null;
		}
		var note = doc.querySelector( '[data-wc-key-note]' );
		var strings = config.strings || {};

		function say( text ) {
			if ( note ) {
				note.textContent = text || '';
			}
		}

		function fresh() {
			field.value = line( config.constant, generate( win.crypto ) );
			say( '' );
		}

		function copy() {
			var manual = function () {
				field.focus();
				field.select();
				say( strings.manual );
			};
			if ( ! win.navigator.clipboard || ! win.navigator.clipboard.writeText ) {
				manual();
				return Promise.resolve( false );
			}
			return win.navigator.clipboard.writeText( field.value ).then( function () {
				say( strings.copied );
				return true;
			}, function () {
				manual();
				return false;
			} );
		}

		var generateButton = doc.querySelector( '[data-wc-key-generate]' );
		var copyButton = doc.querySelector( '[data-wc-key-copy]' );
		if ( generateButton ) {
			generateButton.addEventListener( 'click', fresh );
		}
		if ( copyButton ) {
			copyButton.addEventListener( 'click', copy );
		}
		fresh();
		return { fresh: fresh, copy: copy };
	}

	var api = { generate: generate, line: line, init: init, ALPHABET: ALPHABET, LENGTH: LENGTH };

	if ( typeof module === 'object' && module.exports ) {
		module.exports = api;
		return;
	}

	init( root, root.waitcastKey || {} );
}( typeof window !== 'undefined' ? window : this ) );
