import { describe, it, expect, beforeEach } from 'vitest';
import { createRequire } from 'node:module';

const require = createRequire( import.meta.url );
const { install, VIEWS } = require( '../../assets/js/admin-media-private.js' );

const STRINGS = {
	label: 'Filter by visibility',
	all: 'All files',
	public: 'Public',
	panels: 'Panels only',
	toPublic: 'Uploading to: Public library',
	toPanels: 'Uploading to: Panels only, off the internet',
	exposed: 'Panels only is unavailable.',
	overview: 'See the Overview',
	details: 'Panels only (WaitCast).',
	lockLabel: 'Panels only',
};

/**
 * A model with the slice of Backbone's events the filter uses.
 *
 * @param {Object} attrs Starting attributes.
 * @return {Object} The model.
 */
function model( attrs ) {
	const handlers = {};
	return {
		attrs: Object.assign( {}, attrs ),
		get( key ) {
			return this.attrs[ key ];
		},
		set( props ) {
			Object.keys( props ).forEach( ( key ) => {
				this.attrs[ key ] = props[ key ];
				( handlers[ 'change:' + key ] || [] ).forEach( ( fn ) => fn( this, props[ key ] ) );
			} );
		},
		on( name, fn ) {
			( handlers[ name ] = handlers[ name ] || [] ).push( fn );
		},
	};
}

/**
 * A view class with Backbone's `extend`.
 *
 * @param {Object} proto Its prototype.
 * @return {Function} The class.
 */
function viewClass( proto ) {
	function View( options ) {
		this.options = options || {};
		this.model = this.options.model;
		this.el = document.createElement( 'div' );
		if ( this.initialize ) {
			this.initialize( this.options );
		}
	}
	Object.assign( View.prototype, proto );
	View.extend = function ( child ) {
		const parent = this;
		function Child( options ) {
			parent.call( this, options );
		}
		Child.prototype = Object.create( parent.prototype );
		Object.assign( Child.prototype, child );
		Child.extend = View.extend;
		return Child;
	};
	return View;
}

/**
 * The parts of `wp.media` and `wp.Uploader` the script touches.
 *
 * @return {Object} `wp`.
 */
function fakeWp() {
	const AttachmentFilters = viewClass( {
		initialize() {
			this.createFilters();
		},
		listenTo( target, name, fn ) {
			target.on( name, fn );
		},
		render() {
			this.el = document.createElement( 'select' );
			Object.keys( this.filters ).forEach( ( key ) => {
				const option = document.createElement( 'option' );
				option.value = key;
				option.textContent = this.filters[ key ].text;
				this.el.appendChild( option );
			} );
			return this;
		},
		change() {
			this.model.set( this.filters[ this.el.value ].props );
		},
	} );
	const Label = viewClass( {
		render() {
			this.el.textContent = this.options.value;
			return this;
		},
	} );
	const AttachmentsBrowser = viewClass( {
		createToolbar() {
			const set = {};
			this.toolbar = {
				set( name, view ) {
					set[ name ] = view;
				},
				views: set,
			};
		},
	} );
	const UploaderInline = viewClass( {
		ready() {
			this.el.innerHTML = '<div class="upload-ui"><h2>Drop files</h2></div>';
			return 'ready';
		},
	} );
	const Attachment = viewClass( {
		template: '<div class="attachment-preview"></div>',
		render() {
			this.el.innerHTML = this.template;
			return this;
		},
	} );
	const Details = Attachment.extend( { template: '<div class="details"><div class="filename">a.jpg</div></div>' } );
	Attachment.Details = Details;
	function Uploader() {}
	Uploader.prototype.init = function () {
		this.initialised = true;
	};
	return {
		media: { view: { AttachmentFilters, Label, AttachmentsBrowser, UploaderInline, Attachment } },
		Uploader,
	};
}

/**
 * Install against a fresh window state.
 *
 * @param {Object} [config] Overrides.
 * @return {Object} The installed choice and `wp`.
 */
function setup( config ) {
	document.body.innerHTML = '';
	window.wp = fakeWp();
	window.waitcastPrivateMedia = Object.assign( { param: 'waitcast_panels_only', exposed: false, overview: 'https://example.test/wp-admin/admin.php?page=waitcast&section=overview', strings: STRINGS }, config || {} );
	return { choice: install( window ), wp: window.wp };
}

/**
 * A browser's toolbar, built as the modal does.
 *
 * @param {Object} wp `wp`.
 * @return {Object} The toolbar's views and the library's props.
 */
function toolbar( wp ) {
	const props = model( {} );
	const browser = new wp.media.view.AttachmentsBrowser( {} );
	browser.collection = { props };
	browser.createToolbar();
	return { views: browser.toolbar.views, props };
}

/**
 * An uploader's drop zone, attached to the page.
 *
 * @param {Object} wp `wp`.
 * @return {Element} Its line.
 */
function dropZone( wp ) {
	const inline = new wp.media.view.UploaderInline( {} );
	expect( inline.ready() ).toBe( 'ready' );
	document.body.appendChild( inline.el );
	return inline.el.querySelector( '.waitcast-upload-destination' );
}

describe( 'the panels-only choice in the media modal', () => {
	beforeEach( () => {
		delete window.wp;
		delete window.waitcastPrivateMedia;
	} );

	it( 'installs nothing without the modal or its configuration', () => {
		expect( install( window ) ).toBeNull();
		window.wp = { media: fakeWp().media };
		expect( install( window ) ).toBeNull();
	} );

	it( 'adds the visibility filter and its label to the library toolbar', () => {
		const { wp } = setup();
		const { views, props } = toolbar( wp );
		expect( views.waitcastVisibilityLabel.el.textContent ).toBe( 'Filter by visibility' );
		const select = views.waitcastVisibility.el;
		expect( Array.from( select.options ).map( ( o ) => [ o.value, o.textContent, o.disabled ] ) ).toEqual( [
			[ 'all', 'All files', false ],
			[ 'public', 'Public', false ],
			[ 'panels', 'Panels only', false ],
		] );
		select.value = 'panels';
		views.waitcastVisibility.change();
		expect( props.get( 'waitcast_visibility' ) ).toBe( 'panels' );
		select.value = 'all';
		views.waitcastVisibility.change();
		expect( props.get( 'waitcast_visibility' ) ).toBe( '' );
		expect( VIEWS ).toEqual( [ 'all', 'public', 'panels' ] );
	} );

	it( 'says where an upload goes, following the filter, and sends the parameter only for panels only', () => {
		const { choice, wp } = setup();
		const line = dropZone( wp );
		expect( line.textContent ).toBe( 'Uploading to: Public library' );
		expect( line.parentNode.firstChild ).toBe( line );

		const { views, props } = toolbar( wp );
		const up = { settings: { multipart_params: { action: 'upload-attachment' } } };
		props.set( { waitcast_visibility: 'panels' } );
		expect( line.textContent ).toBe( 'Uploading to: Panels only, off the internet' );
		expect( line.classList.contains( 'is-panels' ) ).toBe( true );
		choice.beforeUpload( up );
		expect( up.settings.multipart_params ).toEqual( { action: 'upload-attachment', waitcast_panels_only: '1' } );

		views.waitcastVisibility.el.value = 'public';
		views.waitcastVisibility.change();
		expect( line.textContent ).toBe( 'Uploading to: Public library' );
		choice.beforeUpload( up );
		expect( up.settings.multipart_params ).toEqual( { action: 'upload-attachment' } );

		choice.choose( 'nonsense' );
		expect( choice.toPanels() ).toBe( false );
	} );

	it( 'binds the parameter on every uploader as it starts', () => {
		const { wp } = setup();
		const bound = [];
		const uploader = new wp.Uploader();
		uploader.uploader = {
			bind( name, fn ) {
				bound.push( [ name, fn ] );
			},
		};
		uploader.init();
		expect( uploader.initialised ).toBe( true );
		expect( bound.map( ( b ) => b[ 0 ] ) ).toEqual( [ 'BeforeUpload' ] );
		new wp.Uploader().init();
	} );

	it( 'keeps panels only out of reach while the folder is exposed, and says why', () => {
		const { choice, wp } = setup( { exposed: true } );
		const { views } = toolbar( wp );
		const panels = views.waitcastVisibility.el.querySelector( 'option[value="panels"]' );
		expect( panels.disabled ).toBe( true );
		expect( panels.title ).toBe( 'Panels only is unavailable.' );
		choice.choose( 'panels' );
		expect( choice.toPanels() ).toBe( false );
		const line = dropZone( wp );
		expect( line.textContent ).toContain( 'Uploading to: Public library' );
		const link = line.querySelector( '.waitcast-upload-exposed a' );
		expect( link.getAttribute( 'href' ) ).toContain( 'section=overview' );
		expect( link.textContent ).toBe( 'See the Overview' );
	} );

	it( 'reuses a line already drawn and forgets the lines that left the page', () => {
		const { choice, wp } = setup();
		const line = dropZone( wp );
		expect( choice.line( line.parentNode ) ).toBe( line );
		line.parentNode.parentNode.remove();
		choice.choose( 'panels' );
		expect( line.textContent ).toBe( 'Uploading to: Public library' );
	} );

	it( 'locks a panels-only tile and names it in the details', () => {
		const { wp } = setup();
		const tile = new wp.media.view.Attachment( { model: model( { waitcastPanelsOnly: true } ) } );
		tile.render();
		expect( tile.el.classList.contains( 'waitcast-panels-only' ) ).toBe( true );
		const lock = tile.el.querySelector( '.attachment-preview .waitcast-lock' );
		expect( lock.getAttribute( 'aria-label' ) ).toBe( 'Panels only' );
		tile.render();
		expect( tile.el.querySelectorAll( '.waitcast-lock' ) ).toHaveLength( 1 );

		const plain = new wp.media.view.Attachment( { model: model( {} ) } );
		plain.render();
		expect( plain.el.querySelector( '.waitcast-lock' ) ).toBeNull();

		const details = new wp.media.view.Attachment.Details( { model: model( { waitcastPanelsOnly: true } ) } );
		details.render();
		expect( details.el.querySelector( '.details .waitcast-panels-only-note' ).textContent ).toBe( 'Panels only (WaitCast).' );
		expect( details.el.querySelector( '.waitcast-lock' ) ).toBeNull();
	} );

	it( 'takes the lock off a tile that is no longer panels only', () => {
		const { choice } = setup();
		const el = document.createElement( 'div' );
		el.innerHTML = '<div class="attachment-preview"></div>';
		choice.mark( el, true );
		choice.mark( el, false );
		expect( el.querySelector( '.waitcast-lock' ) ).toBeNull();
		expect( el.classList.contains( 'waitcast-panels-only' ) ).toBe( false );
	} );
} );
