/**
 * A CPF or RF on the screen (#795): the site's rule, and its written shape.
 *
 * `kind()` is `Access\Capture::kind()` in JavaScript: `cpf` for eleven
 * digits whose two check digits match, `rf` for seven digits whose check
 * digit matches (#797), '' for
 * anything else, a repeated digit (`111.111.111-11`) included. A screen
 * checks with it before sending, so a mistyped digit is caught where it was
 * typed; the site checks again and stays the authority.
 *
 * `shape()` writes the digits as they are typed: up to seven as an RF
 * (`000.000-0`), more as a CPF (`000.000.000-00`). `digits()` is what is
 * sent: a request carries digits only, never the punctuation.
 */
( function ( root ) {
	'use strict';

	/**
	 * @param {*} value What was typed.
	 * @return {string} Its digits.
	 */
	function digits( value ) {
		return String( null === value || undefined === value ? '' : value ).replace( /\D/g, '' );
	}

	/**
	 * @param {*} value What was typed, with or without punctuation.
	 * @return {string} `cpf`, `rf` or ''.
	 */
	function kind( value ) {
		var d = digits( value );
		if ( '' === d || /^(\d)\1+$/.test( d ) ) {
			return '';
		}
		if ( 7 === d.length ) {
			var weighted = 0;
			for ( var i = 0; i < 6; i++ ) {
				weighted += Number( d.charAt( i ) ) * ( 7 - i );
			}
			return ( 11 - ( weighted % 11 ) ) % 10 === Number( d.charAt( 6 ) ) ? 'rf' : '';
		}
		if ( 11 !== d.length ) {
			return '';
		}
		for ( var t = 9; t < 11; t++ ) {
			var sum = 0;
			for ( var c = 0; c < t; c++ ) {
				sum += Number( d.charAt( c ) ) * ( t + 1 - c );
			}
			if ( ( ( 10 * sum ) % 11 ) % 10 !== Number( d.charAt( t ) ) ) {
				return '';
			}
		}
		return 'cpf';
	}

	/**
	 * @param {*} value What was typed.
	 * @return {string} The digits written as an RF (up to seven) or a CPF.
	 */
	function shape( value ) {
		var d = digits( value ).slice( 0, 11 );
		if ( d.length <= 7 ) {
			return d.replace( /^(\d{3})(\d)/, '$1.$2' ).replace( /^(\d{3})\.(\d{3})(\d)/, '$1.$2-$3' );
		}
		return d.replace( /^(\d{3})(\d{3})(\d{1,3})/, '$1.$2.$3' ).replace( /^(\d{3})\.(\d{3})\.(\d{3})(\d)/, '$1.$2.$3-$4' );
	}

	var api = { digits: digits, kind: kind, shape: shape };

	if ( 'undefined' !== typeof module && module.exports ) {
		module.exports = api;
	}
	if ( root && root.document ) {
		root.WaitCast = root.WaitCast || {};
		root.WaitCast.document = api;
	}
}( 'undefined' !== typeof window ? window : null ) );
