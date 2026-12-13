/**
 * The Reveal buttons of WaitCast → Access records (#378).
 *
 * The list arrives masked. A tap on a row's Reveal (`data-wc-reveal`, the
 * visitor's id) posts to `waitcast/v1/access/visitors/<id>/reveal` with the
 * REST nonce; the site logs the reveal in Free Form Certificate before it
 * answers, and the answer fills that row's `data-wc-field` cells. Nothing
 * revealed is kept: a reload shows the list masked again. The strings come
 * from the error element's data attributes, so the script holds none.
 */
( function ( root ) {
	'use strict';

	/**
	 * Show or clear the screen's error.
	 *
	 * @param {Document} doc     The document.
	 * @param {string}   message What to say, empty to clear.
	 */
	function error( doc, message ) {
		var box = doc.querySelector( '[data-wc-access-error]' );
		if ( ! box ) {
			return;
		}
		box.textContent = message || box.getAttribute( 'data-wc-failed' ) || '';
		box.hidden = '' === message;
	}

	/**
	 * Fill a row with what the site revealed.
	 *
	 * @param {Element} row  The row.
	 * @param {Object}  data The answer: name, document, email, photo, account.
	 */
	function fill( row, data ) {
		var doc = row.ownerDocument;
		[ 'name', 'document', 'email', 'account' ].forEach( function ( key ) {
			var cell = row.querySelector( '[data-wc-field="' + key + '"]' );
			if ( cell && 'string' === typeof data[ key ] && '' !== data[ key ] ) {
				cell.textContent = data[ key ];
			}
		} );
		var photo = row.querySelector( '[data-wc-field="photo"]' );
		if ( photo && 'string' === typeof data.photo && 0 === data.photo.indexOf( 'data:image/jpeg;base64,' ) ) {
			var box = doc.querySelector( '[data-wc-access-error]' );
			var img = doc.createElement( 'img' );
			img.src = data.photo;
			img.alt = box ? box.getAttribute( 'data-wc-photo-alt' ) || '' : '';
			img.className = 'wc-access-photo';
			photo.textContent = '';
			photo.appendChild( img );
		}
		row.classList.add( 'is-revealed' );
	}

	/**
	 * Reveal one visitor's row.
	 *
	 * @param {Window}  win    The window.
	 * @param {Element} button The Reveal button.
	 * @return {Promise<boolean>} Whether the row was filled.
	 */
	function reveal( win, button ) {
		var config = win.waitcastAccess || {};
		var id = parseInt( button.getAttribute( 'data-wc-reveal' ), 10 );
		var row = button.closest( 'tr' );
		if ( ! id || ! row || button.disabled || ! config.root ) {
			return Promise.resolve( false );
		}
		button.disabled = true;
		error( win.document, '' );
		return win.fetch( config.root + id + '/reveal', {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'X-WP-Nonce': config.nonce || '' },
		} ).then( function ( response ) {
			return response.json().then( function ( body ) {
				if ( ! response.ok ) {
					throw new Error( body && 'string' === typeof body.message ? body.message : '' );
				}
				return body;
			} );
		} ).then( function ( body ) {
			fill( row, body || {} );
			button.hidden = true;
			return true;
		} ).catch( function ( failure ) {
			button.disabled = false;
			error( win.document, failure && failure.message ? failure.message : null );
			return false;
		} );
	}

	/**
	 * Listen for a Reveal.
	 *
	 * @param {Window} win The window.
	 * @return {number} How many Reveal buttons the page holds.
	 */
	function init( win ) {
		win.document.addEventListener( 'click', function ( event ) {
			var button = event.target && event.target.closest ? event.target.closest( '[data-wc-reveal]' ) : null;
			if ( button ) {
				event.preventDefault();
				reveal( win, button );
			}
		} );
		return win.document.querySelectorAll( '[data-wc-reveal]' ).length;
	}

	if ( 'undefined' !== typeof module && module.exports ) {
		module.exports = { init: init, reveal: reveal, fill: fill, error: error };
	} else {
		init( root );
	}
}( 'undefined' !== typeof window ? window : this ) );
