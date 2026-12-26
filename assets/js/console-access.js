/**
 * WaitCast console: register a visitor's entry (#377).
 *
 * An operator with `waitcast_register_access` registers an entry at a
 * station, an issuer whose purpose records access, through
 * `waitcast/v1/console/access` under their own account. The stations come
 * from the site once, when the console opens: each says which of e-mail and
 * photo it asks, and its notice. The CPF or RF is always asked here.
 *
 * The photo is taken with the device's own camera through a file input,
 * scaled to `PHOTO_SIDE` and sent as a JPEG; what was typed and the photo
 * leave memory once the entry is recorded or the form is closed.
 */
( function ( root ) {
	'use strict';

	var PHOTO_SIDE = 800;
	var PHOTO_QUALITY = 0.85;
	var FIELDS = [ 'name', 'document', 'email', 'photo' ];
	var Doc = 'undefined' !== typeof module && module.exports ? require( './document.js' ) : root.WaitCast.document;

	/**
	 * Wire the entry form.
	 *
	 * @param {Object}   env        What it runs against.
	 * @param {Element}  env.root   The `[data-wc-access="root"]` section.
	 * @param {Object}   env.config The console's data (`root`, `nonce`, `strings`).
	 * @param {Function} env.fetch  The window's fetch.
	 * @return {Object} Its actions, for the tests.
	 */
	function createAccess( env ) {
		var rootEl = env.root;
		var config = env.config;
		var strings = config.strings || {};
		var doc = rootEl.ownerDocument;
		var stations = [];
		var photo = '';
		var sending = false;

		function part( name ) {
			return rootEl.querySelector( '[data-wc-access="' + name + '"]' );
		}

		function say( name, text ) {
			var el = part( name );
			if ( el ) {
				el.textContent = text || '';
			}
		}

		function request( method, body ) {
			var options = {
				method: method,
				credentials: 'same-origin',
				headers: { 'X-WP-Nonce': config.nonce, Accept: 'application/json' },
			};
			if ( body ) {
				options.headers[ 'Content-Type' ] = 'application/json';
				options.body = JSON.stringify( body );
			}
			return env.fetch( config.root + '/access', options ).then( function ( response ) {
				return response.json().catch( function () {
					return {};
				} ).then( function ( data ) {
					return { ok: response.ok, status: response.status, data: data || {} };
				} );
			} );
		}

		function station() {
			var id = Number( part( 'station' ).value );
			for ( var i = 0; i < stations.length; i++ ) {
				if ( stations[ i ].id === id ) {
					return stations[ i ];
				}
			}
			return stations[ 0 ] || null;
		}

		function state( field ) {
			var chosen = station();
			return chosen && chosen.fields && chosen.fields[ field ] ? chosen.fields[ field ] : 'off';
		}

		/**
		 * Show the fields and the notice of the chosen station.
		 */
		function applyStation() {
			var chosen = station();
			[ 'email', 'photo' ].forEach( function ( field ) {
				part( field + '-row' ).hidden = 'off' === state( field );
				part( field ).required = 'required' === state( field );
			} );
			if ( 'off' === state( 'email' ) ) {
				part( 'email' ).value = '';
			}
			if ( 'off' === state( 'photo' ) ) {
				forgetPhoto();
			}
			var notice = chosen ? chosen.notice || '' : '';
			say( 'notice', notice );
			part( 'notice' ).hidden = '' === notice;
			say( 'place', chosen ? chosen.location : '' );
		}

		function forgetPhoto() {
			photo = '';
			var input = part( 'photo' );
			input.value = '';
			var preview = part( 'photo-preview' );
			preview.removeAttribute( 'src' );
			preview.hidden = true;
		}

		function clearErrors() {
			FIELDS.forEach( function ( field ) {
				say( field + '-error', '' );
			} );
			say( 'error', '' );
		}

		function show( open ) {
			part( 'form' ).hidden = ! open;
			part( 'open' ).setAttribute( 'aria-expanded', open ? 'true' : 'false' );
			if ( open ) {
				part( 'done' ).hidden = true;
				part( 'name' ).focus();
			}
		}

		/**
		 * Forget everything typed and close the form.
		 */
		function close() {
			part( 'form' ).reset();
			forgetPhoto();
			clearErrors();
			applyStation();
			show( false );
		}

		/**
		 * Load the stations the operator may register at; with none the
		 * section stays hidden.
		 *
		 * @return {Promise<number>} How many stations there are.
		 */
		function load() {
			return request( 'GET' ).then( function ( answer ) {
				stations = answer.ok && Array.isArray( answer.data.stations ) ? answer.data.stations : [];
				var select = part( 'station' );
				select.textContent = '';
				stations.forEach( function ( item ) {
					var option = doc.createElement( 'option' );
					option.value = String( item.id );
					option.textContent = item.location ? item.label + ' · ' + item.location : item.label;
					select.appendChild( option );
				} );
				part( 'station-row' ).hidden = stations.length < 2;
				rootEl.hidden = 0 === stations.length;
				if ( stations.length ) {
					applyStation();
				}
				return stations.length;
			}, function () {
				rootEl.hidden = true;
				return 0;
			} );
		}

		/**
		 * Read a picked photo, scaled to `PHOTO_SIDE` as a JPEG.
		 *
		 * @param {File} file The picked file.
		 * @return {Promise<boolean>} Whether a photo was kept.
		 */
		function takePhoto( file ) {
			forgetPhoto();
			say( 'photo-error', '' );
			var win = doc.defaultView;
			if ( ! file ) {
				return Promise.resolve( false );
			}
			if ( ! win || 'function' !== typeof win.createImageBitmap ) {
				say( 'photo-error', strings.accessPhotoFailed );
				return Promise.resolve( false );
			}
			return win.createImageBitmap( file ).then( function ( bitmap ) {
				var scale = Math.min( 1, PHOTO_SIDE / Math.max( bitmap.width, bitmap.height ) );
				var canvas = doc.createElement( 'canvas' );
				canvas.width = Math.round( bitmap.width * scale );
				canvas.height = Math.round( bitmap.height * scale );
				var context = canvas.getContext( '2d' );
				var taken = context ? ( context.drawImage( bitmap, 0, 0, canvas.width, canvas.height ), canvas.toDataURL( 'image/jpeg', PHOTO_QUALITY ) ) : '';
				if ( 'function' === typeof bitmap.close ) {
					bitmap.close();
				}
				if ( ! canvas.width || ! canvas.height || 0 !== taken.indexOf( 'data:image/jpeg' ) ) {
					throw new Error( 'photo' );
				}
				photo = taken;
				var preview = part( 'photo-preview' );
				preview.src = taken;
				preview.hidden = false;
				return true;
			} ).catch( function () {
				forgetPhoto();
				say( 'photo-error', strings.accessPhotoFailed );
				return false;
			} );
		}

		/**
		 * Send the entry. A refused field shows its message beside it.
		 *
		 * @return {Promise<boolean>} Whether it was recorded.
		 */
		function send() {
			var chosen = station();
			if ( sending || ! chosen ) {
				return Promise.resolve( false );
			}
			clearErrors();
			// Checked here by the site's rule (#795), so a mistyped digit is
			// caught before the round trip; the site checks it again.
			var typed = part( 'document' ).value;
			if ( '' !== Doc.digits( typed ) && '' === Doc.kind( typed ) ) {
				say( 'document-error', strings.accessDocument );
				part( 'document' ).focus();
				return Promise.resolve( false );
			}
			sending = true;
			part( 'send' ).disabled = true;
			var body = {
				issuer: chosen.id,
				name: part( 'name' ).value,
				document: Doc.digits( typed ),
				email: 'off' === state( 'email' ) ? '' : part( 'email' ).value,
				photo: photo,
			};
			var done = function ( recorded ) {
				sending = false;
				part( 'send' ).disabled = false;
				return recorded;
			};
			return request( 'POST', body ).then( function ( answer ) {
				if ( answer.ok ) {
					close();
					say( 'done', strings.accessRecorded );
					part( 'done' ).hidden = false;
					return done( true );
				}
				var field = answer.data.data && answer.data.data.field;
				if ( 400 === answer.status && -1 !== FIELDS.indexOf( field ) ) {
					say( field + '-error', answer.data.message || '' );
					part( field ).focus();
				} else {
					say( 'error', answer.data.message || strings.failed );
				}
				return done( false );
			}, function () {
				say( 'error', strings.failed );
				return done( false );
			} );
		}

		part( 'open' ).addEventListener( 'click', function () {
			if ( part( 'form' ).hidden ) {
				show( true );
			} else {
				close();
			}
		} );
		part( 'close' ).addEventListener( 'click', close );
		part( 'station' ).addEventListener( 'change', applyStation );
		// The CPF or RF takes its written shape as it is typed (#795).
		part( 'document' ).addEventListener( 'input', function () {
			var input = part( 'document' );
			input.value = Doc.shape( input.value );
			say( 'document-error', '' );
		} );
		part( 'photo' ).addEventListener( 'change', function ( event ) {
			var files = event.target.files;
			takePhoto( files && files.length ? files[ 0 ] : null );
		} );
		part( 'form' ).addEventListener( 'submit', function ( event ) {
			event.preventDefault();
			send();
		} );

		return {
			load: load,
			send: send,
			takePhoto: takePhoto,
			close: close,
			photo: function () {
				return photo;
			},
		};
	}

	/**
	 * Start the form on the page, for an operator who may register entries.
	 *
	 * @param {Window} win The window.
	 * @return {Object|null} The form, or null when the page has none.
	 */
	function boot( win ) {
		var el = win.document.querySelector( '[data-wc-access="root"]' );
		var config = win.waitcastConsole || {};
		if ( ! el || ! win.fetch || ! config.access ) {
			return null;
		}
		var app = createAccess( { root: el, config: config, fetch: win.fetch.bind( win ) } );
		app.load();
		return app;
	}

	var api = { createAccess: createAccess, boot: boot, PHOTO_SIDE: PHOTO_SIDE };

	if ( typeof module === 'object' && module.exports ) {
		module.exports = api;
		return;
	}

	if ( 'loading' === root.document.readyState ) {
		root.document.addEventListener( 'DOMContentLoaded', function () {
			boot( root );
		} );
	} else {
		boot( root );
	}
}( typeof window !== 'undefined' ? window : this ) );
