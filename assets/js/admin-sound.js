/**
 * WaitCast → Devices → Panel defaults → Sound (#283): the two volumes and a test
 * beside each sound (#321).
 *
 * The voice is the reference and plays at full volume (#320); the content
 * is never louder than the chime minus the card's gap: lowering the chime
 * below that lowers the content at once and says so, and the content's
 * slider stops there. `Settings::sanitize()` applies the same rule on save,
 * so this script is only the screen's half of it.
 *
 * Each row's Test plays its sound at the level the row shows now, saved or
 * not. On "This computer" it plays through the panel's own voice
 * (`WaitCast.voice`), with the phrases and chime file as typed on the card;
 * on a panel it posts `devices/<id>/sound-test` (`waitcastSound`: the REST
 * root and nonce), which the panel plays at its next request. The content
 * is tested on a panel only. The strings live in the card.
 *
 * A panel's own Volumes card (#1021) is drawn the same way and wired by the
 * same code. There each volume carries a toggle (`data-wc-sound-own`):
 * off, its slider is locked on the site's value (`data-wc-sound-site`), held
 * to the cap of the chime the panel plays, and nothing of it is posted, which
 * `PanelSettings::input()` reads as following the site; the card's target is
 * the panel itself, so a Test plays there.
 */
( function ( root ) {
	'use strict';

	var Rest = 'undefined' !== typeof module && module.exports ? require( './admin-rest.js' ) : root.WaitCast.adminRest;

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
	 * @return {{sync: function(boolean): void, test: function(string): Promise}|null} The controls, or null without the card.
	 */
	function init( win ) {
		var doc = win.document;
		var card = doc.querySelector( '[data-wc-sound]' );
		if ( ! card ) {
			return null;
		}
		var chime = card.querySelector( '[data-wc-sound-chime]' );
		var content = card.querySelector( '[data-wc-sound-content]' );
		var stream = card.querySelector( '[data-wc-sound-stream]' );
		var lowered = card.querySelector( '[data-wc-sound-lowered]' );
		var gap = Number( card.getAttribute( 'data-wc-sound-gap' ) ) || 20;
		if ( ! chime || ! content ) {
			return null;
		}
		var min = Number( content.min ) || 0;
		var max = Number( content.max ) || 100;

		/**
		 * Lock a slider whose toggle is off on the site's value, which the cap
		 * then holds as it holds any other, and free it when the toggle is on
		 * (#1021). A slider without a toggle, as on the Sound card, is left
		 * alone.
		 *
		 * @param {Element|null} range The slider.
		 */
		function follow( range ) {
			var own = range ? card.querySelector( '[data-wc-sound-own="' + range.name + '"]' ) : null;
			if ( ! own ) {
				return;
			}
			range.disabled = ! own.checked;
			if ( ! own.checked ) {
				range.value = range.getAttribute( 'data-wc-sound-site' ) || range.value;
			}
		}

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
			follow( chime );
			follow( content );
			follow( stream );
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
			// The streams' volume (#1015) keeps the same distance from the chime.
			if ( stream && Number( stream.value ) > top ) {
				stream.value = String( top );
			}
			show( 'chime', chime.value + '%' );
			show( 'content', content.value + '%' );
			show( 'stream', stream ? stream.value + '%' : '' );
			show( 'content-plain', content.value );
			show( 'cap', String( top ) );
		}

		function field( id ) {
			var el = doc.getElementById( id );
			return el ? String( el.value || el.getAttribute( 'placeholder' ) || '' ).trim() : '';
		}

		var status = card.querySelector( '[data-wc-sound-status]' );
		var target = card.querySelector( '[data-wc-sound-target]' );
		var rest = win.waitcastSound || {};

		function say( key, message ) {
			if ( ! status ) {
				return;
			}
			status.textContent = message || status.getAttribute( 'data-' + key ) || '';
			status.hidden = '' === status.textContent;
		}

		/**
		 * Play one sound on this computer, the way a panel would.
		 *
		 * @param {string} what `voice`, `chime` or `emergency`.
		 * @return {Promise} Settles when it ends.
		 */
		function local( what ) {
			var voice = win.WaitCast && win.WaitCast.voice;
			if ( ! voice || 'function' !== typeof voice.createVoice ) {
				return Promise.resolve();
			}
			var file = doc.getElementById( 'waitcast-chime' );
			var player = voice.createVoice( {
				window: win,
				config: {
					phrases: { desk: field( 'waitcast-call-desk' ), alone: field( 'waitcast-call-alone' ) },
					chime: file ? String( file.value || '' ).trim() : '',
					volume: Number( chime.value ) / 100,
					test: card.getAttribute( 'data-wc-sound-code' ) || 'A012',
				},
			} );
			return player.test( { what: what, chime: Number( chime.value ) } );
		}

		/**
		 * Ask a panel to play one sound at the levels shown.
		 *
		 * @param {string} panel The panel's id.
		 * @param {string} what  The sound.
		 * @return {Promise} Settles when the site answers.
		 */
		function remote( panel, what ) {
			if ( ! rest.root ) {
				say( 'failed' );
				return Promise.resolve();
			}
			return Rest.request( rest.root + encodeURIComponent( panel ) + '/sound-test', {
				window: win,
				method: 'POST',
				nonce: rest.nonce,
				body: { what: what, chime: Number( chime.value ), content: Number( content.value ) },
			} ).then( function ( answer ) {
				say( answer.ok ? 'sent' : 'failed', answer.ok ? '' : Rest.message( answer, '' ) );
			} );
		}

		/**
		 * Test one sound where the card says.
		 *
		 * @param {string} what The sound.
		 * @return {Promise} Settles when it is played or sent.
		 */
		function test( what ) {
			var panel = target ? String( target.value || '' ) : '';
			if ( panel ) {
				return remote( panel, what );
			}
			if ( 'content' === what ) {
				say( 'local' );
				return Promise.resolve();
			}
			say( '' );
			return local( what );
		}

		chime.addEventListener( 'input', function () {
			sync( true );
		} );
		content.addEventListener( 'input', function () {
			sync( false );
		} );
		if ( stream ) {
			stream.addEventListener( 'input', function () {
				sync( false );
			} );
		}
		card.addEventListener( 'change', function ( event ) {
			if ( event.target && event.target.hasAttribute && event.target.hasAttribute( 'data-wc-sound-own' ) ) {
				sync( 'chime_volume' === event.target.getAttribute( 'data-wc-sound-own' ) );
			}
		} );
		card.addEventListener( 'click', function ( event ) {
			var el = event.target && event.target.closest ? event.target.closest( '[data-wc-sound-test]' ) : null;
			if ( el ) {
				event.preventDefault();
				test( el.getAttribute( 'data-wc-sound-test' ) || '' );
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
