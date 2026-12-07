/**
 * WaitCast → Documentation: the quick navigation's search, as Free Form
 * Certificate's documentation has.
 *
 * Typing filters the topic cards (`#waitcast-doc-*`) and the navigation's
 * links by their text; a branch opens while it holds a match and closes again
 * when the query is cleared. Without the script every card shows and the
 * branches open by hand.
 */
( function ( root ) {
	'use strict';

	/**
	 * Whether an element's text holds the query.
	 *
	 * @param {Element} el    The element.
	 * @param {string}  query The query, lower case; empty matches everything.
	 * @return {boolean} Whether it matches.
	 */
	function matches( el, query ) {
		return '' === query || el.textContent.toLowerCase().indexOf( query ) !== -1;
	}

	/**
	 * Filter the cards and the navigation by a query.
	 *
	 * @param {Document} doc   The document.
	 * @param {string}   value What was typed.
	 * @return {number} How many cards still show.
	 */
	function apply( doc, value ) {
		var query = String( value || '' ).trim().toLowerCase();
		var shown = 0;
		Array.prototype.forEach.call( doc.querySelectorAll( '.wc-docs [id^="waitcast-doc-"]' ), function ( card ) {
			var hit = matches( card, query );
			card.hidden = ! hit;
			shown += hit ? 1 : 0;
		} );
		Array.prototype.forEach.call( doc.querySelectorAll( '.wc-docs-tree li' ), function ( item ) {
			item.hidden = ! matches( item, query );
		} );
		Array.prototype.forEach.call( doc.querySelectorAll( '.wc-docs-tree details' ), function ( branch ) {
			branch.open = '' !== query && matches( branch, query );
		} );
		var none = doc.querySelector( '[data-wc-docs-none]' );
		if ( none ) {
			none.hidden = 0 !== shown;
		}
		return shown;
	}

	/**
	 * Listen to the search box.
	 *
	 * @param {Window} win The window.
	 * @return {boolean} Whether the screen has a search box.
	 */
	function init( win ) {
		var doc = win.document;
		var input = doc.querySelector( '[data-wc-docs-search]' );
		if ( ! input ) {
			return false;
		}
		input.addEventListener( 'input', function () {
			apply( doc, input.value );
		} );
		return true;
	}

	if ( typeof module === 'object' && module.exports ) {
		module.exports = { init: init, apply: apply };
		return;
	}

	init( root );
}( typeof window !== 'undefined' ? window : this ) );
