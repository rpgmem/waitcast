/**
 * The panels-only choice inside WordPress's media modal (#255).
 *
 * For a manager of content, the modal gains, through its own views:
 * a third filter beside type and date (All files, Public, Panels only),
 * sent with the library's query as `waitcast_visibility`; a line above the
 * drop zone saying where an upload goes, which follows that filter; the
 * upload parameter that sends a file to the protected folder, set on each
 * upload from the filter; and a lock on a panels-only file, with a line in
 * its details. While the folder is reachable from the internet, Panels only
 * cannot be chosen and the line says why, linking to the Overview.
 *
 * The server side is `WaitCast\Content\PrivateMedia`; nothing here decides
 * who may see a file.
 */
( function ( root ) {
	'use strict';

	/**
	 * The filter's values.
	 */
	var VIEWS = [ 'all', 'public', 'panels' ];

	/**
	 * Install the choice into the modal.
	 *
	 * @param {Window} win The window, with `wp.media` and `waitcastPrivateMedia`.
	 * @return {?Object} The installed choice, or null without the modal.
	 */
	function install( win ) {
		var wp = win.wp;
		var config = win.waitcastPrivateMedia;
		if ( ! wp || ! wp.media || ! wp.media.view || ! config ) {
			return null;
		}
		var media = wp.media;
		var doc = win.document;
		var strings = config.strings || {};
		var lines = [];
		var current = { view: 'all' };

		/**
		 * Whether an upload now goes to the protected folder.
		 *
		 * @return {boolean} True for Panels only.
		 */
		function toPanels() {
			return 'panels' === current.view && ! config.exposed;
		}

		/**
		 * Write where an upload goes into a line.
		 *
		 * @param {Element} line The line.
		 */
		function describe( line ) {
			line.textContent = '';
			line.classList.toggle( 'is-panels', toPanels() );
			line.appendChild( doc.createTextNode( toPanels() ? strings.toPanels : strings.toPublic ) );
			if ( ! config.exposed ) {
				return;
			}
			var warning = doc.createElement( 'span' );
			warning.className = 'waitcast-upload-exposed';
			warning.appendChild( doc.createTextNode( ' ' + strings.exposed + ' ' ) );
			var link = doc.createElement( 'a' );
			link.href = config.overview;
			link.textContent = strings.overview;
			warning.appendChild( link );
			line.appendChild( warning );
		}

		/**
		 * Choose a view and redraw every line.
		 *
		 * @param {string} view `all`, `public` or `panels`.
		 */
		function choose( view ) {
			current.view = VIEWS.indexOf( view ) >= 0 ? view : 'all';
			lines = lines.filter( function ( line ) {
				return doc.contains( line );
			} );
			lines.forEach( describe );
		}

		/**
		 * A line above a drop zone.
		 *
		 * @param {Element} holder Where it goes.
		 * @return {Element} The line.
		 */
		function line( holder ) {
			var found = holder.querySelector( '.waitcast-upload-destination' );
			if ( found ) {
				describe( found );
				return found;
			}
			var made = doc.createElement( 'p' );
			made.className = 'waitcast-upload-destination';
			describe( made );
			holder.insertBefore( made, holder.firstChild );
			lines.push( made );
			return made;
		}

		var Filter = media.view.AttachmentFilters.extend( {
			id: 'waitcast-visibility-filter',
			createFilters: function () {
				var filters = {};
				VIEWS.forEach( function ( view, index ) {
					filters[ view ] = {
						text: strings[ view ],
						props: { waitcast_visibility: 'all' === view ? '' : view },
						priority: ( index + 1 ) * 10,
					};
				} );
				this.filters = filters;
			},
			initialize: function () {
				media.view.AttachmentFilters.prototype.initialize.apply( this, arguments );
				this.listenTo( this.model, 'change:waitcast_visibility', function ( model, value ) {
					choose( value || 'all' );
				} );
			},
			render: function () {
				media.view.AttachmentFilters.prototype.render.apply( this, arguments );
				var panels = this.el.querySelector( 'option[value="panels"]' );
				if ( panels && config.exposed ) {
					panels.disabled = true;
					panels.title = strings.exposed;
				}
				return this;
			},
		} );

		var browser = media.view.AttachmentsBrowser && media.view.AttachmentsBrowser.prototype;
		if ( browser && browser.createToolbar ) {
			var createToolbar = browser.createToolbar;
			browser.createToolbar = function () {
				createToolbar.apply( this, arguments );
				if ( ! this.toolbar || ! this.collection || ! this.collection.props ) {
					return;
				}
				if ( media.view.Label ) {
					this.toolbar.set( 'waitcastVisibilityLabel', new media.view.Label( {
						value: strings.label,
						attributes: { for: 'waitcast-visibility-filter' },
						priority: -71,
					} ).render() );
				}
				this.toolbar.set( 'waitcastVisibility', new Filter( {
					controller: this.controller,
					model: this.collection.props,
					priority: -71,
				} ).render() );
			};
		}

		var inline = media.view.UploaderInline && media.view.UploaderInline.prototype;
		if ( inline && inline.ready ) {
			var ready = inline.ready;
			inline.ready = function () {
				var result = ready.apply( this, arguments );
				var holder = this.el.querySelector( '.upload-ui' ) || this.el;
				line( holder );
				return result;
			};
		}

		var uploader = wp.Uploader && wp.Uploader.prototype;
		if ( uploader ) {
			var init = uploader.init;
			uploader.init = function () {
				if ( typeof init === 'function' ) {
					init.apply( this, arguments );
				}
				if ( this.uploader && typeof this.uploader.bind === 'function' ) {
					this.uploader.bind( 'BeforeUpload', beforeUpload );
				}
			};
		}

		/**
		 * Set or clear the parameter on the upload about to go.
		 *
		 * @param {Object} up The plupload uploader.
		 */
		function beforeUpload( up ) {
			var params = Object.assign( {}, up.settings.multipart_params || {} );
			if ( toPanels() ) {
				params[ config.param ] = '1';
			} else {
				delete params[ config.param ];
			}
			up.settings.multipart_params = params;
		}

		var attachment = media.view.Attachment && media.view.Attachment.prototype;
		if ( attachment && attachment.render ) {
			var render = attachment.render;
			attachment.render = function () {
				var result = render.apply( this, arguments );
				mark( this.el, !! ( this.model && this.model.get( 'waitcastPanelsOnly' ) ) );
				return result;
			};
		}

		/**
		 * Mark a file's tile with the lock, or its details with the line.
		 *
		 * @param {Element} el The view's element.
		 * @param {boolean} on Whether the file is panels only.
		 */
		function mark( el, on ) {
			el.classList.toggle( 'waitcast-panels-only', on );
			var details = el.querySelector( '.details' );
			var old = el.querySelector( details ? '.waitcast-panels-only-note' : '.waitcast-lock' );
			if ( old ) {
				old.parentNode.removeChild( old );
			}
			if ( ! on ) {
				return;
			}
			if ( details ) {
				var note = doc.createElement( 'div' );
				note.className = 'waitcast-panels-only-note';
				note.textContent = strings.details;
				details.appendChild( note );
				return;
			}
			var lock = doc.createElement( 'span' );
			lock.className = 'waitcast-lock';
			lock.title = strings.lockLabel;
			lock.setAttribute( 'role', 'img' );
			lock.setAttribute( 'aria-label', strings.lockLabel );
			( el.querySelector( '.attachment-preview' ) || el ).appendChild( lock );
		}

		return {
			choose: choose,
			toPanels: toPanels,
			line: line,
			beforeUpload: beforeUpload,
			mark: mark,
			Filter: Filter,
		};
	}

	if ( typeof module === 'object' && module.exports ) {
		module.exports = { install: install, VIEWS: VIEWS };
		return;
	}

	install( root );
}( typeof window !== 'undefined' ? window : this ) );
