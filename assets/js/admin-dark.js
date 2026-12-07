/**
 * The WaitCast page in the dark (#148). The mode comes from the tag: `on`,
 * or `auto`, which follows the device and changes with it. Runs in the head,
 * so the page never flashes light first.
 */
( function () {
	'use strict';

	/**
	 * Put or take the dark class.
	 *
	 * @param {Element}             root  The <html> element.
	 * @param {string}              mode  `on`, `auto` or `off`.
	 * @param {MediaQueryList|null} query The device's dark preference.
	 * @return {boolean} Whether it is dark.
	 */
	function apply( root, mode, query ) {
		var dark = 'on' === mode || ( 'auto' === mode && !! query && query.matches );
		root.classList.toggle( 'wc-admin-dark', dark );
		return dark;
	}

	if ( typeof module !== 'undefined' && module.exports ) {
		module.exports = { apply: apply };
		return;
	}

	var script = document.currentScript;
	var mode = script ? script.getAttribute( 'data-mode' ) : 'off';
	var query = window.matchMedia ? window.matchMedia( '(prefers-color-scheme: dark)' ) : null;
	apply( document.documentElement, mode, query );
	if ( 'auto' === mode && query && query.addEventListener ) {
		query.addEventListener( 'change', function () {
			apply( document.documentElement, mode, query );
		} );
	}
}() );
