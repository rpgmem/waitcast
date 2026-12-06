import { describe, it, expect, beforeEach, vi } from 'vitest';
import { createRequire } from 'node:module';

const require = createRequire( import.meta.url );
const { createField } = require( '../../assets/js/admin-post-image.js' );

const BUILTIN = 'https://example.test/wp-content/plugins/waitcast/assets/img/post-default-800.jpg';

/**
 * The card as the Panels tab prints it.
 *
 * @param {number} id The stored attachment, 0 for the built-in image.
 */
function markup( id ) {
	document.body.innerHTML = `
<section data-wc-post-image>
	<figure>
		<img src="${ id > 0 ? 'https://example.test/chosen-300x225.jpg' : BUILTIN }" alt="" data-wc-post-image-preview>
		<figcaption>
			<span data-wc-post-image-label="builtin" ${ id > 0 ? 'hidden' : '' }>Built-in</span>
			<span data-wc-post-image-label="chosen" ${ id > 0 ? '' : 'hidden' }>Chosen</span>
		</figcaption>
	</figure>
	<input type="hidden" name="waitcast_settings[post_image]" value="${ id }" data-wc-post-image-input>
	<button type="button" data-wc-post-image-choose data-wc-frame-title="Default post image" data-wc-frame-button="Use this image">Choose</button>
	<button type="button" data-wc-post-image-reset ${ id > 0 ? '' : 'hidden' }>Reset</button>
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

describe( 'the default post image field', () => {
	beforeEach( () => markup( 0 ) );

	it( 'does nothing on a page without the card', () => {
		document.body.innerHTML = '';
		expect( createField( { doc: document, builtin: BUILTIN, media: null } ) ).toBeNull();
	} );

	it( 'takes the picked image, previewed at its medium size', () => {
		const media = fakeMedia( {
			id: 42,
			url: 'https://example.test/full.jpg',
			sizes: { medium: { url: 'https://example.test/medium.jpg' } },
		} );
		createField( { doc: document, builtin: BUILTIN, media } );

		q( '[data-wc-post-image-choose]' ).click();

		expect( media ).toHaveBeenCalledWith( expect.objectContaining( {
			title: 'Default post image',
			button: { text: 'Use this image' },
			multiple: false,
			library: { type: [ 'image/jpeg', 'image/png', 'image/webp' ] },
		} ) );
		expect( q( '[data-wc-post-image-input]' ).value ).toBe( '42' );
		expect( q( '[data-wc-post-image-preview]' ).src ).toBe( 'https://example.test/medium.jpg' );
		expect( q( '[data-wc-post-image-reset]' ).hidden ).toBe( false );
		expect( q( '[data-wc-post-image-label="builtin"]' ).hidden ).toBe( true );
		expect( q( '[data-wc-post-image-label="chosen"]' ).hidden ).toBe( false );
	} );

	it( 'opens one picker however often it is asked', () => {
		const media = fakeMedia( { id: 7, url: 'https://example.test/full.jpg' } );
		createField( { doc: document, builtin: BUILTIN, media } );

		q( '[data-wc-post-image-choose]' ).click();
		q( '[data-wc-post-image-choose]' ).click();

		expect( media ).toHaveBeenCalledTimes( 1 );
		expect( media.frame.open ).toHaveBeenCalledTimes( 2 );
		expect( q( '[data-wc-post-image-preview]' ).src ).toBe( 'https://example.test/full.jpg', 'An image without a medium size previews whole.' );
	} );

	it( 'goes back to the built-in image', () => {
		markup( 42 );
		createField( { doc: document, builtin: BUILTIN, media: fakeMedia( {} ) } );

		q( '[data-wc-post-image-reset]' ).click();

		expect( q( '[data-wc-post-image-input]' ).value ).toBe( '0' );
		expect( q( '[data-wc-post-image-preview]' ).src ).toBe( BUILTIN );
		expect( q( '[data-wc-post-image-reset]' ).hidden ).toBe( true );
		expect( q( '[data-wc-post-image-label="builtin"]' ).hidden ).toBe( false );
		expect( q( '[data-wc-post-image-label="chosen"]' ).hidden ).toBe( true );
	} );

	it( 'hides the choice without the Media Library, and keeps the reset', () => {
		markup( 42 );
		const field = createField( { doc: document, builtin: BUILTIN, media: null } );

		expect( q( '[data-wc-post-image-choose]' ).hidden ).toBe( true );
		field.open();
		expect( q( '[data-wc-post-image-input]' ).value ).toBe( '42' );
		q( '[data-wc-post-image-reset]' ).click();
		expect( q( '[data-wc-post-image-input]' ).value ).toBe( '0' );
	} );

	it( 'reads a picked attachment without an address as the built-in image', () => {
		const field = createField( { doc: document, builtin: BUILTIN, media: null } );
		expect( field.previewUrl( {} ) ).toBe( '' );
		field.set( 9, '' );
		expect( q( '[data-wc-post-image-preview]' ).src ).toBe( BUILTIN );
	} );
} );
