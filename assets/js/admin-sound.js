/**
 * WaitCast → Settings → Panels → Sound (#283): the two volumes and a test
 * call.
 *
 * The voice is the reference and plays at full volume (#320); the content
 * is never louder than the chime minus the card's gap: lowering the chime
 * below that lowers the content at once and says so, and the content's
 * slider stops there. `Settings::sanitize()` applies the same rule on save,
 * so this script is only the screen's half of it. The test call plays the
 * chime at its volume and the phrase as typed on the card, through the
 * panel's own voice (`WaitCast.voice`). The strings live in the card.
 */
( function ( root ) {
	'use strict';

	/**
	 * The highest content volume a chime volume allows.
	 *
	 * @param {number} chime The chime volume, in percent.
	 * @param {number} gap  The points between them.
	 * @param {number} min  The content's lowest value.
	 * @param {number} max  The content's highest value.
	 * @return {number} The cap.
	 */
	function cap( chime, gap, min, max ) {
		return Math.max( min, Math.min( max, chime - gap ) );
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
		var chime = card.querySelector( '[data-wc-sound-chime]' );
		var content = card.querySelector( '[data-wc-sound-content]' );
		var lowered = card.querySelector( '[data-wc-sound-lowered]' );
		var gap = Number( card.getAttribute( 'data-wc-sound-gap' ) ) || 20;
		if ( ! chime || ! content ) {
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
		 * Hold the content under the chime's cap and redraw the values.
		 *
		 * @param {boolean} fromChime Whether the chime moved, which may lower the content.
		 */
		function sync( fromChime ) {
			var top = cap( Number( chime.value ), gap, min, max );
			var was = Number( content.value );
			if ( was > top ) {
				content.value = String( top );
			}
			if ( lowered ) {
				if ( fromChime && was > top ) {
					lowered.hidden = false;
				} else if ( ! fromChime ) {
					lowered.hidden = true;
				}
			}
			show( 'chime', chime.value + '%' );
			show( 'content', content.value + '%' );
			show( 'content-plain', content.value );
			show( 'cap', String( top ) );
		}

		function field( id ) {
			var el = doc.getElementById( id );
			return el ? String( el.value || el.getAttribute( 'placeholder' ) || '' ).trim() : '';
		}

		/**
		 * Play a call the way a panel would: the chime at the chosen volume,
		 * the phrase at full volume.
		 *
		 * @return {Promise} Settles when the call ends.
		 */
		function test() {
			var voice = win.WaitCast && win.WaitCast.voice;
			if ( ! voice || 'function' !== typeof voice.createVoice ) {
				return Promise.resolve();
			}
			var button = card.querySelector( '[data-wc-sound-test]' );
			var file = doc.getElementById( 'waitcast-chime' );
			var player = voice.createVoice( {
				window: win,
				config: {
					phrases: { desk: field( 'waitcast-call-desk' ), alone: field( 'waitcast-call-alone' ) },
					chime: file ? String( file.value || '' ).trim() : '',
					volume: Number( chime.value ) / 100,
				},
			} );
			return player.announce( { code: ( button && button.getAttribute( 'data-wc-sound-code' ) ) || 'A012', counter: '1', service: '' } );
		}

		chime.addEventListener( 'input', function () {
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
