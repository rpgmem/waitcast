/**
 * The image fields of WaitCast → Settings: the default post image on Panels
 * (#106) and the logo on General (#152). Each card picks an image from the
 * Media Library or goes back to its fallback. The choice is an attachment id
 * in a hidden field, saved with the form; the strings live in the template,
 * and each fallback's address comes from `waitcastImageFields`, by the card's
 * `data-wc-image-field`, never from the page's text. An empty fallback hides
 * the preview, and a card may have no reset button. A `[data-wc-panes]` card
 * shows the `[data-wc-pane]` its ticked `[data-wc-pane-switch]` radio names,
 * so the logo switches between the site's and the custom image, which stays
 * stored.
 */
( function ( root ) {
	'use strict';

	/**
	 * Wire one card.
	 *
	 * @param {Object}    env          What the card needs.
	 * @param {Element}   env.card     The card, `[data-wc-image-field]`.
	 * @param {?Function} env.media    `wp.media`, or null without the picker.
	 * @param {string}    env.fallback The fallback image's address, or empty.
	 * @return {Object} The controller.
	 */
	function createField( env ) {
		var card = env.card;
		var input = card.querySelector( '[data-wc-image-input]' );
		var preview = card.querySelector( '[data-wc-image-preview]' );
		var choose = card.querySelector( '[data-wc-image-choose]' );
		var reset = card.querySelector( '[data-wc-image-reset]' );
		var frame = null;

		/**
		 * Show a choice: an attachment's id and address, or 0 for the
		 * fallback.
		 *
		 * @param {number} id  The attachment, 0 for the fallback.
		 * @param {string} url Its preview address.
		 */
		function set( id, url ) {
			var src = id > 0 && url ? url : env.fallback;
			input.value = String( id );
			preview.src = src;
			preview.hidden = '' === src;
			if ( reset ) {
				reset.hidden = ! ( id > 0 );
			}
			card.querySelector( '[data-wc-image-label="fallback"]' ).hidden = id > 0;
			card.querySelector( '[data-wc-image-label="chosen"]' ).hidden = ! ( id > 0 );
		}

		/**
		 * The address a chosen attachment is previewed at: its medium size
		 * when WordPress made one.
		 *
		 * @param {Object} attachment The attachment, as the picker gives it.
		 * @return {string} The address.
		 */
		function previewUrl( attachment ) {
			var sizes = attachment.sizes || {};
			return ( sizes.medium && sizes.medium.url ) || attachment.url || '';
		}

		function open() {
			if ( ! env.media ) {
				return;
			}
			if ( ! frame ) {
				frame = env.media( {
					title: choose.getAttribute( 'data-wc-frame-title' ),
					button: { text: choose.getAttribute( 'data-wc-frame-button' ) },
					multiple: false,
					library: { type: [ 'image/jpeg', 'image/png', 'image/webp' ] },
				} );
				frame.on( 'select', function () {
					var attachment = frame.state().get( 'selection' ).first().toJSON();
					set( attachment.id, previewUrl( attachment ) );
				} );
			}
			frame.open();
		}

		choose.hidden = ! env.media;
		choose.addEventListener( 'click', open );
		if ( reset ) {
			reset.addEventListener( 'click', function () {
				set( 0, '' );
			} );
		}

		return { set: set, open: open, previewUrl: previewUrl };
	}

	/**
	 * Wire every card on the page.
	 *
	 * @param {Object}    env           What the cards need.
	 * @param {Document}  env.doc       The document.
	 * @param {?Function} env.media     `wp.media`, or null without the picker.
	 * @param {Object}    env.fallbacks Each card's fallback address, by its key.
	 * @return {Object[]} The controllers, by the cards' order.
	 */
	function createFields( env ) {
		var cards = env.doc.querySelectorAll( '[data-wc-image-field]' );
		var fallbacks = env.fallbacks || {};
		return Array.prototype.map.call( cards, function ( card ) {
			var key = card.getAttribute( 'data-wc-image-field' );
			var fallback = Object.prototype.hasOwnProperty.call( fallbacks, key ) ? String( fallbacks[ key ] || '' ) : '';
			return createField( { card: card, media: env.media, fallback: fallback } );
		} );
	}

	/**
	 * Wire every card with panes: show the pane its ticked radio names.
	 *
	 * @param {Document} doc The document.
	 * @return {number} How many cards were wired.
	 */
	function createPanes( doc ) {
		var cards = doc.querySelectorAll( '[data-wc-panes]' );
		Array.prototype.forEach.call( cards, function ( card ) {
			var radios = card.querySelectorAll( '[data-wc-pane-switch]' );
			var show = function () {
				var ticked = card.querySelector( '[data-wc-pane-switch]:checked' );
				var value = ticked ? ticked.value : '';
				card.querySelectorAll( '[data-wc-pane]' ).forEach( function ( pane ) {
					pane.hidden = pane.getAttribute( 'data-wc-pane' ) !== value;
				} );
			};
			Array.prototype.forEach.call( radios, function ( radio ) {
				radio.addEventListener( 'change', show );
			} );
			show();
		} );
		return cards.length;
	}

	if ( typeof module !== 'undefined' && module.exports ) {
		module.exports = { createField: createField, createFields: createFields, createPanes: createPanes };
		return;
	}

	createPanes( root.document );

	createFields( {
		doc: root.document,
		media: root.wp && root.wp.media ? root.wp.media : null,
		fallbacks: root.waitcastImageFields || {},
	} );
}( typeof window !== 'undefined' ? window : this ) );
