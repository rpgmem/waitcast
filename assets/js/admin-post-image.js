/**
 * The default post image on WaitCast → Settings → Panels (#106): pick an
 * image from the Media Library, or go back to the built-in one. The choice
 * is an attachment id in a hidden field, saved with the form; the strings
 * live in the template, and the built-in image's address comes from
 * `waitcastPostImage`, never from the page's text.
 */
( function ( root ) {
	'use strict';

	/**
	 * Wire the card.
	 *
	 * @param {Object}    env         What the card needs.
	 * @param {Document}  env.doc     The document.
	 * @param {?Function} env.media   `wp.media`, or null without the picker.
	 * @param {string}    env.builtin The built-in image's address.
	 * @return {?Object} The controller, or null on a page without the card.
	 */
	function createField( env ) {
		var card = env.doc.querySelector( '[data-wc-post-image]' );
		if ( ! card ) {
			return null;
		}
		var input = card.querySelector( '[data-wc-post-image-input]' );
		var preview = card.querySelector( '[data-wc-post-image-preview]' );
		var choose = card.querySelector( '[data-wc-post-image-choose]' );
		var reset = card.querySelector( '[data-wc-post-image-reset]' );
		var frame = null;

		/**
		 * Show a choice: an attachment's id and address, or 0 for the
		 * built-in image.
		 *
		 * @param {number} id  The attachment, 0 for the built-in image.
		 * @param {string} url Its preview address.
		 */
		function set( id, url ) {
			input.value = String( id );
			preview.src = id > 0 && url ? url : env.builtin;
			reset.hidden = ! ( id > 0 );
			card.querySelector( '[data-wc-post-image-label="builtin"]' ).hidden = id > 0;
			card.querySelector( '[data-wc-post-image-label="chosen"]' ).hidden = ! ( id > 0 );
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
		reset.addEventListener( 'click', function () {
			set( 0, '' );
		} );

		return { set: set, open: open, previewUrl: previewUrl };
	}

	if ( typeof module !== 'undefined' && module.exports ) {
		module.exports = { createField: createField };
		return;
	}

	createField( {
		doc: root.document,
		media: root.wp && root.wp.media ? root.wp.media : null,
		builtin: ( root.waitcastPostImage || {} ).builtin || '',
	} );
}( typeof window !== 'undefined' ? window : this ) );
