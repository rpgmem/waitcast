/**
 * WaitCast → Settings → Panels → Sound (#283): the two volumes and a test
 * call.
 *
 * The content is never louder than the call minus the card's gap: lowering
 * the call below that lowers the content at once and says so, and the
 * content's slider stops there. `Settings::sanitize()` applies the same rule
 * on save, so this script is only the screen's half of it. The test call
 * plays the chime and the phrase as typed on the card, at the call volume,
 * through the panel's own voice (`WaitCast.voice`). The strings live in the
 * card.
 */
( function ( root ) {
	'use strict';

	/**
	 * The highest content volume a call volume allows.
	 *
	 * @param {number} call The call volume, in percent.
	 * @param {number} gap  The points between them.
	 * @param {number} min  The content's lowest value.
	 * @param {number} max  The content's highest value.
	 * @return {number} The cap.
	 */
	function cap( call, gap, min, max ) {
		return Math.max( min, Math.min( max, call - gap ) );
	}

	/**
	 * Wire the card.
	 *
	 * @param {Window} win The window.
	 * @return {{sync: function(boolean): void, test: function(): Promise}|null} The controls, or null without the card.
	 */
	function init( win ) {
		var doc = win.document;
		var card = doc.querySelector( '[data-wc-sound]' );
		if ( ! card ) {
			return null;
		}
		var call = card.querySelector( '[data-wc-sound-call]' );
		var content = card.querySelector( '[data-wc-sound-content]' );
		var lowered = card.querySelector( '[data-wc-sound-lowered]' );
		var gap = Number( card.getAttribute( 'data-wc-sound-gap' ) ) || 20;
		if ( ! call || ! content ) {
			return null;
		}
		var min = Number( content.min ) || 0;
		var max = Number( content.max ) || 100;

		function show( name, text ) {
			card.querySelectorAll( '[data-wc-sound-show="' + name + '"]' ).forEach( function ( el ) {
				el.textContent = text;
			} );
		}

		/**
		 * Hold the content under the call's cap and redraw the values.
		 *
		 * @param {boolean} fromCall Whether the call moved, which may lower the content.
		 */
		function sync( fromCall ) {
			var top = cap( Number( call.value ), gap, min, max );
			var was = Number( content.value );
			if ( was > top ) {
				content.value = String( top );
			}
			if ( lowered ) {
				if ( fromCall && was > top ) {
					lowered.hidden = false;
				} else if ( ! fromCall ) {
					lowered.hidden = true;
				}
			}
			show( 'call', call.value + '%' );
			show( 'content', content.value + '%' );
			show( 'content-plain', content.value );
			show( 'cap', String( top ) );
		}

		function field( id ) {
			var el = doc.getElementById( id );
			return el ? String( el.value || el.getAttribute( 'placeholder' ) || '' ).trim() : '';
		}

		/**
		 * Play a call the way a panel would, at the chosen call volume.
		 *
		 * @return {Promise} Settles when the call ends.
		 */
		function test() {
			var voice = win.WaitCast && win.WaitCast.voice;
			if ( ! voice || 'function' !== typeof voice.createVoice ) {
				return Promise.resolve();
			}
			var button = card.querySelector( '[data-wc-sound-test]' );
			var chime = doc.getElementById( 'waitcast-chime' );
			var player = voice.createVoice( {
				window: win,
				config: {
					phrases: { desk: field( 'waitcast-call-desk' ), alone: field( 'waitcast-call-alone' ) },
					chime: chime ? String( chime.value || '' ).trim() : '',
					volume: Number( call.value ) / 100,
				},
			} );
			return player.announce( { code: ( button && button.getAttribute( 'data-wc-sound-code' ) ) || 'A012', counter: '1', service: '' } );
		}

		call.addEventListener( 'input', function () {
			sync( true );
		} );
		content.addEventListener( 'input', function () {
			sync( false );
		} );
		card.addEventListener( 'click', function ( event ) {
			var el = event.target && event.target.closest ? event.target.closest( '[data-wc-sound-test]' ) : null;
			if ( el ) {
				event.preventDefault();
				test();
			}
		} );
		sync( false );
		return { sync: sync, test: test };
	}

	if ( typeof module === 'object' && module.exports ) {
		module.exports = { init: init, cap: cap };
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
