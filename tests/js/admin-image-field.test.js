import { describe, it, expect, beforeEach, vi } from 'vitest';
import { createRequire } from 'node:module';

const require = createRequire( import.meta.url );
const { createFields, createPanes } = require( '../../assets/js/admin-image-field.js' );

const BUILTIN = 'https://example.test/wp-content/plugins/waitcast/assets/img/post-default-800.jpg';

/**
 * The card as the Panels tab prints it.
 *
 * @param {number} id The stored attachment, 0 for the built-in image.
 */
function markup( id ) {
	document.body.innerHTML = `
<section data-wc-image-field="post_image">
	<figure>
		<img src="${ id > 0 ? 'https://example.test/chosen-300x225.jpg' : BUILTIN }" alt="" data-wc-image-preview>
		<figcaption>
			<span data-wc-image-label="fallback" ${ id > 0 ? 'hidden' : '' }>Built-in</span>
			<span data-wc-image-label="chosen" ${ id > 0 ? '' : 'hidden' }>Chosen</span>
		</figcaption>
	</figure>
	<input type="hidden" name="waitcast_settings[post_image]" value="${ id }" data-wc-image-input>
	<button type="button" data-wc-image-choose data-wc-frame-title="Default post image" data-wc-frame-button="Use this image">Choose</button>
	<button type="button" data-wc-image-reset ${ id > 0 ? '' : 'hidden' }>Reset</button>
</section>`;
}

function q( selector ) {
	return document.querySelector( selector );
}

/**
 * A stand-in for wp.media that hands back one attachment on open.
 *
 * @param {Object} attachment What the picker selects.
 */
function fakeMedia( attachment ) {
	const handlers = {};
	const frame = {
		on: vi.fn( ( event, handler ) => {
			handlers[ event ] = handler;
		} ),
		open: vi.fn( () => handlers.select && handlers.select() ),
		state: () => ( { get: () => ( { first: () => ( { toJSON: () => attachment } ) } ) } ),
	};
	const media = vi.fn( () => frame );
	media.frame = frame;
	return media;
}

describe( 'an image field', () => {
	beforeEach( () => markup( 0 ) );

	it( 'does nothing on a page without the card', () => {
		document.body.innerHTML = '';
		expect( createFields( { doc: document, fallbacks: { post_image: BUILTIN }, media: null } ) ).toEqual( [] );
	} );

	it( 'takes the picked image, previewed at its medium size', () => {
		const media = fakeMedia( {
			id: 42,
			url: 'https://example.test/full.jpg',
			sizes: { medium: { url: 'https://example.test/medium.jpg' } },
		} );
		createFields( { doc: document, fallbacks: { post_image: BUILTIN }, media } )[ 0 ];

		q( '[data-wc-image-choose]' ).click();

		expect( media ).toHaveBeenCalledWith( expect.objectContaining( {
			title: 'Default post image',
			button: { text: 'Use this image' },
			multiple: false,
			library: { type: [ 'image/jpeg', 'image/png', 'image/webp' ] },
		} ) );
		expect( q( '[data-wc-image-input]' ).value ).toBe( '42' );
		expect( q( '[data-wc-image-preview]' ).src ).toBe( 'https://example.test/medium.jpg' );
		expect( q( '[data-wc-image-reset]' ).hidden ).toBe( false );
		expect( q( '[data-wc-image-label="fallback"]' ).hidden ).toBe( true );
		expect( q( '[data-wc-image-label="chosen"]' ).hidden ).toBe( false );
	} );

	it( 'opens one picker however often it is asked', () => {
		const media = fakeMedia( { id: 7, url: 'https://example.test/full.jpg' } );
		createFields( { doc: document, fallbacks: { post_image: BUILTIN }, media } )[ 0 ];

		q( '[data-wc-image-choose]' ).click();
		q( '[data-wc-image-choose]' ).click();

		expect( media ).toHaveBeenCalledTimes( 1 );
		expect( media.frame.open ).toHaveBeenCalledTimes( 2 );
		expect( q( '[data-wc-image-preview]' ).src ).toBe( 'https://example.test/full.jpg', 'An image without a medium size previews whole.' );
	} );

	it( 'goes back to the built-in image', () => {
		markup( 42 );
		createFields( { doc: document, fallbacks: { post_image: BUILTIN }, media: fakeMedia( {} ) } );

		q( '[data-wc-image-reset]' ).click();

		expect( q( '[data-wc-image-input]' ).value ).toBe( '0' );
		expect( q( '[data-wc-image-preview]' ).src ).toBe( BUILTIN );
		expect( q( '[data-wc-image-reset]' ).hidden ).toBe( true );
		expect( q( '[data-wc-image-label="fallback"]' ).hidden ).toBe( false );
		expect( q( '[data-wc-image-label="chosen"]' ).hidden ).toBe( true );
	} );

	it( 'hides the choice without the Media Library, and keeps the reset', () => {
		markup( 42 );
		const field = createFields( { doc: document, fallbacks: { post_image: BUILTIN }, media: null } )[ 0 ];

		expect( q( '[data-wc-image-choose]' ).hidden ).toBe( true );
		field.open();
		expect( q( '[data-wc-image-input]' ).value ).toBe( '42' );
		q( '[data-wc-image-reset]' ).click();
		expect( q( '[data-wc-image-input]' ).value ).toBe( '0' );
	} );

	it( 'reads a picked attachment without an address as the built-in image', () => {
		const field = createFields( { doc: document, fallbacks: { post_image: BUILTIN }, media: null } )[ 0 ];
		expect( field.previewUrl( {} ) ).toBe( '' );
		field.set( 9, '' );
		expect( q( '[data-wc-image-preview]' ).src ).toBe( BUILTIN );
	} );
} );

describe( 'several image fields', () => {
	const LOGO = 'https://example.test/wp-content/uploads/site-logo.png';

	beforeEach( () => {
		document.body.innerHTML = ['post_image', 'logo'].map( ( key ) => `
<section data-wc-image-field="${ key }">
	<img src="" alt="" data-wc-image-preview hidden>
	<span data-wc-image-label="fallback">Fallback</span>
	<span data-wc-image-label="chosen" hidden>Chosen</span>
	<input type="hidden" name="waitcast_settings[${ key }]" value="0" data-wc-image-input>
	<button type="button" data-wc-image-choose>Choose</button>
	<button type="button" data-wc-image-reset hidden>Reset</button>
</section>` ).join( '' );
	} );

	it( 'wires each card with its own fallback, and never another\'s', () => {
		const fields = createFields( { doc: document, fallbacks: { post_image: BUILTIN, logo: LOGO }, media: null } );
		const previews = document.querySelectorAll( '[data-wc-image-preview]' );

		expect( fields ).toHaveLength( 2 );
		fields[ 1 ].set( 5, 'https://example.test/chosen-logo.png' );
		fields[ 1 ].set( 0, '' );
		fields[ 0 ].set( 0, '' );

		expect( previews[ 0 ].src ).toBe( BUILTIN );
		expect( previews[ 1 ].src ).toBe( LOGO );
		expect( document.querySelectorAll( '[data-wc-image-input]' )[ 0 ].value ).toBe( '0' );
	} );

	it( 'hides the preview when the fallback is empty, as on a site with no logo', () => {
		const fields = createFields( { doc: document, fallbacks: { post_image: BUILTIN, logo: '' }, media: null } );
		const preview = document.querySelectorAll( '[data-wc-image-preview]' )[ 1 ];

		fields[ 1 ].set( 0, '' );
		expect( preview.hidden ).toBe( true );
		fields[ 1 ].set( 8, 'https://example.test/chosen-logo.png' );
		expect( preview.hidden ).toBe( false );
	} );

	it( 'reads a card whose key has no fallback as having none', () => {
		const fields = createFields( { doc: document, fallbacks: { toString: BUILTIN }, media: null } );
		fields[ 1 ].set( 0, '' );
		expect( document.querySelectorAll( '[data-wc-image-preview]' )[ 1 ].hidden ).toBe( true );
		expect( createFields( { doc: document, media: null } ) ).toHaveLength( 2 );
	} );
} );

describe( 'a card with panes', () => {
	beforeEach( () => {
		document.body.innerHTML = `
<section data-wc-panes>
	<label><input type="radio" name="waitcast_settings[logo_source]" value="site" checked data-wc-pane-switch> Site</label>
	<label><input type="radio" name="waitcast_settings[logo_source]" value="custom" data-wc-pane-switch> Custom</label>
	<div data-wc-pane="site"></div>
	<div data-wc-pane="custom" data-wc-image-field="logo" hidden>
		<img src="https://example.test/chosen-logo.png" alt="" data-wc-image-preview>
		<span data-wc-image-label="fallback" hidden>None yet</span>
		<span data-wc-image-label="chosen">Chosen</span>
		<input type="hidden" name="waitcast_settings[logo]" value="12" data-wc-image-input>
		<button type="button" data-wc-image-choose>Choose</button>
	</div>
</section>`;
	} );

	it( 'shows the pane the ticked choice names, and keeps the custom image when it hides', () => {
		expect( createPanes( document ) ).toBe( 1 );
		const site = q( '[data-wc-pane="site"]' );
		const custom = q( '[data-wc-pane="custom"]' );
		expect( site.hidden ).toBe( false );
		expect( custom.hidden ).toBe( true );

		const radios = document.querySelectorAll( '[data-wc-pane-switch]' );
		radios[ 1 ].checked = true;
		radios[ 1 ].dispatchEvent( new Event( 'change' ) );
		expect( site.hidden ).toBe( true );
		expect( custom.hidden ).toBe( false );

		radios[ 0 ].checked = true;
		radios[ 0 ].dispatchEvent( new Event( 'change' ) );
		expect( custom.hidden ).toBe( true );
		expect( q( '[data-wc-image-input]' ).value ).toBe( '12', 'Switching to the site\'s logo keeps the custom image.' );
	} );

	it( 'wires a card without a reset button', () => {
		const [ field ] = createFields( { doc: document, fallbacks: {}, media: null } );
		field.set( 0, '' );
		expect( q( '[data-wc-image-input]' ).value ).toBe( '0' );
		expect( q( '[data-wc-image-preview]' ).hidden ).toBe( true );
		expect( q( '[data-wc-image-label="fallback"]' ).hidden ).toBe( false );
	} );

	it( 'hides every pane when nothing is ticked', () => {
		document.querySelectorAll( '[data-wc-pane-switch]' ).forEach( ( radio ) => {
			radio.checked = false;
		} );
		createPanes( document );
		expect( q( '[data-wc-pane="site"]' ).hidden ).toBe( true );
		expect( q( '[data-wc-pane="custom"]' ).hidden ).toBe( true );
	} );
} );
