/**
 * The Reveal buttons of WaitCast → Access records (#378).
 *
 * The list arrives masked. A tap on a row's Reveal (`data-wc-reveal`, the
 * visitor's id) posts to `waitcast/v1/access/visitors/<id>/reveal` with the
 * REST nonce; the site logs the reveal in Free Form Certificate before it
 * answers, and the answer fills that row's `data-wc-field` cells. Nothing
 * revealed is kept: a reload shows the list masked again.
 *
 * Create user (`data-wc-account`, the visitor's id) posts to
 * `.../<id>/account`; a 409 `waitcast_access_email_taken` turns the button
 * into "Link to that account", which posts again with `link`. The account is
 * never named by the page: the site finds it by the record's own e-mail.
 * The strings come from the two state elements' data attributes, so the
 * script holds none.
 */
( function ( root ) {
	'use strict';

	var Doc = 'undefined' !== typeof module && module.exports ? require( './document.js' ) : root.WaitCast.document;
	var Rest = 'undefined' !== typeof module && module.exports ? require( './admin-rest.js' ) : root.WaitCast.adminRest;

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
	 * @param {Object}  data The answer: name, document, email, photo, account, history.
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
		var box = doc.querySelector( '[data-wc-access-error]' );
		var alt = box ? box.getAttribute( 'data-wc-photo-alt' ) || '' : '';
		if ( photo && jpeg( data.photo ) ) {
			photo.textContent = '';
			photo.appendChild( image( doc, data.photo, alt ) );
		}
		if ( photo && Array.isArray( data.history ) && data.history.length ) {
			photo.appendChild( history( doc, data.history, alt ) );
		}
		row.classList.add( 'is-revealed' );
	}

	/**
	 * Whether a value is a JPEG the site sent as a data address.
	 *
	 * @param {*} value The value.
	 * @return {boolean} Whether it is one.
	 */
	function jpeg( value ) {
		return 'string' === typeof value && 0 === value.indexOf( 'data:image/jpeg;base64,' );
	}

	/**
	 * A revealed photo.
	 *
	 * @param {Document} doc The document.
	 * @param {string}   src The JPEG as a data address.
	 * @param {string}   alt Its alternative text.
	 * @return {HTMLImageElement} The image.
	 */
	function image( doc, src, alt ) {
		var img = doc.createElement( 'img' );
		img.src = src;
		img.alt = alt;
		img.className = 'wc-access-photo';
		return img;
	}

	/**
	 * The record's photo history (#379): when each was taken and by whom,
	 * why the previous one was replaced, when its file goes, and the file
	 * itself while it is kept. Every value is text.
	 *
	 * @param {Document}      doc     The document.
	 * @param {Array<Object>} entries The answer's `history`.
	 * @param {string}        alt     The photos' alternative text.
	 * @return {HTMLUListElement} The list.
	 */
	function history( doc, entries, alt ) {
		var list = doc.createElement( 'ul' );
		list.className = 'wc-access-history';
		entries.forEach( function ( entry ) {
			var item = doc.createElement( 'li' );
			[ entry.label, [ entry.when, entry.by ].filter( Boolean ).join( ' · ' ), entry.reason, entry.until ].forEach( function ( line, index ) {
				if ( 'string' !== typeof line || '' === line ) {
					return;
				}
				var part = doc.createElement( 0 === index ? 'strong' : 'span' );
				part.textContent = line;
				item.appendChild( part );
			} );
			if ( jpeg( entry.photo ) ) {
				item.appendChild( image( doc, entry.photo, alt ) );
			}
			list.appendChild( item );
		} );
		return list;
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
		return Rest.request( config.root + id + '/reveal', {
			window: win,
			method: 'POST',
			nonce: config.nonce,
		} ).then( function ( answer ) {
			if ( ! answer.ok ) {
				throw new Error( Rest.message( answer, '' ) );
			}
			return answer.data;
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
	 * Say what was done, or clear it.
	 *
	 * @param {Document} doc The document.
	 * @param {string}   key `created`, `linked` or '' to clear.
	 */
	function done( doc, key ) {
		var box = doc.querySelector( '[data-wc-access-done]' );
		if ( ! box ) {
			return;
		}
		box.textContent = key ? box.getAttribute( 'data-wc-' + key ) || '' : '';
		box.hidden = ! key;
	}

	/**
	 * Create an account from a record, or link it to the account of its
	 * e-mail once the site said one exists.
	 *
	 * @param {Window}  win    The window.
	 * @param {Element} button The Create user button.
	 * @return {Promise<boolean>} Whether the record is now linked.
	 */
	function account( win, button ) {
		var config = win.waitcastAccess || {};
		var id = parseInt( button.getAttribute( 'data-wc-account' ), 10 );
		var row = button.closest( 'tr' );
		var link = 'true' === button.getAttribute( 'data-wc-link' );
		if ( ! id || ! row || button.disabled || ! config.root ) {
			return Promise.resolve( false );
		}
		button.disabled = true;
		error( win.document, '' );
		done( win.document, '' );
		return Rest.request( config.root + id + '/account', {
			window: win,
			method: 'POST',
			nonce: config.nonce,
			body: { link: link },
		} ).then( function ( answer ) {
			if ( ! answer.ok ) {
				var failure = new Error( Rest.message( answer, '' ) );
				failure.code = answer.data && answer.data.code;
				throw failure;
			}
			return answer.data || {};
		} ).then( function ( body ) {
			var cell = row.querySelector( '[data-wc-field="account"]' );
			if ( cell && 'string' === typeof body.account && '' !== body.account ) {
				cell.textContent = body.account;
			}
			button.hidden = true;
			done( win.document, link ? 'linked' : 'created' );
			return true;
		} ).catch( function ( failure ) {
			button.disabled = false;
			error( win.document, failure && failure.message ? failure.message : null );
			if ( failure && 'waitcast_access_email_taken' === failure.code ) {
				var box = win.document.querySelector( '[data-wc-access-error]' );
				var label = button.querySelector( 'span' ) || button;
				button.setAttribute( 'data-wc-link', 'true' );
				label.textContent = box ? box.getAttribute( 'data-wc-link-label' ) || '' : '';
			}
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
			var target = event.target && event.target.closest ? event.target : null;
			var button = target ? target.closest( '[data-wc-reveal]' ) : null;
			var create = target ? target.closest( '[data-wc-account]' ) : null;
			if ( button ) {
				event.preventDefault();
				reveal( win, button );
			} else if ( create ) {
				event.preventDefault();
				account( win, create );
			}
		} );
		// The search's CPF or RF takes its written shape as it is typed (#795).
		var search = win.document.querySelector( '[data-wc-access-document]' );
		if ( search ) {
			search.addEventListener( 'input', function () {
				search.value = Doc.shape( search.value );
			} );
		}
		return win.document.querySelectorAll( '[data-wc-reveal]' ).length;
	}

	if ( 'undefined' !== typeof module && module.exports ) {
		module.exports = { init: init, reveal: reveal, account: account, fill: fill, error: error };
	} else {
		init( root );
	}
}( 'undefined' !== typeof window ? window : this ) );
