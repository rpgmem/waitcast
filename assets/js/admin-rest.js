/**
 * The admin screens' one REST request (#690).
 *
 * Every request an admin script sends to `waitcast/v1` goes through
 * `WaitCast.adminRest.request()`, never its own `fetch()`:
 *
 * - it asks for the administrator's language (`_locale=user`) and for JSON,
 *   because WordPress honours the parameter on a JSON request only (#654);
 * - it carries the REST nonce the screen was given;
 * - a body that is an object goes as JSON, a `Blob` as itself with its type;
 * - it always resolves `{ ok, status, data }`, `status` 0 when the site did
 *   not answer, so a caller reads a refusal and a failure the same way.
 *
 * `WaitCast.adminRest.message()` is the site's message on a refusal, or the
 * screen's own text when the site gave none. Device, console and follow
 * requests stay out: they keep the site's language.
 */
( function ( root ) {
	'use strict';

	/**
	 * Send a request.
	 *
	 * @param {string} url              The route's address.
	 * @param {Object} [options]        What to send.
	 * @param {string} [options.method] GET by default.
	 * @param {*}      [options.body]   An object sent as JSON, or a Blob.
	 * @param {string} [options.type]   A Blob's type when it carries none.
	 * @param {string} [options.nonce]  The REST nonce.
	 * @param {Window} [options.window] The screen's window, whose fetch() it uses.
	 * @param {Function} [options.fetch] fetch(), the window's by default.
	 * @return {Promise<{ok: boolean, status: number, data: *}>} The answer.
	 */
	function request( url, options ) {
		var opts = options || {};
		var host = opts.window || root;
		var send = opts.fetch || ( host && 'function' === typeof host.fetch ? function ( address, init ) {
			return host.fetch( address, init );
		} : null );
		if ( ! url || ! send ) {
			return Promise.resolve( { ok: false, status: 0, data: null } );
		}
		var address = url + ( -1 === url.indexOf( '?' ) ? '?' : '&' ) + '_locale=user';
		var headers = { Accept: 'application/json', 'X-WP-Nonce': opts.nonce || '' };
		var body;
		if ( undefined !== opts.body && null !== opts.body ) {
			var blob = 'undefined' !== typeof Blob && opts.body instanceof Blob;
			headers[ 'Content-Type' ] = blob ? opts.body.type || opts.type || 'application/octet-stream' : 'application/json';
			body = blob ? opts.body : JSON.stringify( opts.body );
		}
		var init = { method: opts.method || 'GET', credentials: 'same-origin', headers: headers };
		if ( undefined !== body ) {
			init.body = body;
		}
		var sent;
		try {
			sent = Promise.resolve( send( address, init ) );
		} catch ( error ) {
			sent = Promise.reject( error );
		}
		return sent.then( function ( response ) {
			var read = response && 'function' === typeof response.json ? Promise.resolve().then( function () {
				return response.json();
			} ) : Promise.resolve( null );
			return read.catch( function () {
				return null;
			} ).then( function ( data ) {
				return { ok: true === response.ok, status: Number( response.status ) || 0, data: data };
			} );
		}, function () {
			return { ok: false, status: 0, data: null };
		} );
	}

	/**
	 * The site's message on a refusal.
	 *
	 * @param {Object} answer   What request() resolved.
	 * @param {string} fallback The screen's own text.
	 * @return {string} The message.
	 */
	function message( answer, fallback ) {
		var data = answer && answer.data;
		if ( data && 'string' === typeof data.message && '' !== data.message ) {
			return data.message;
		}
		return fallback || '';
	}

	var api = { request: request, message: message };

	if ( 'undefined' !== typeof module && module.exports ) {
		module.exports = api;
	}
	if ( root && root.document ) {
		root.WaitCast = root.WaitCast || {};
		root.WaitCast.adminRest = api;
	}
}( 'undefined' !== typeof window ? window : null ) );
