import { describe, it, expect } from 'vitest';
import { createRequire } from 'node:module';

const require = createRequire( import.meta.url );
const { typeFits, matches, declared, files, pick, CACHE_NAME, MANIFEST_KEY } = require( '../../assets/js/panel-content.js' );

// What each kind is, as the player treats it (#802): the families of file it
// takes, whether its download is checked by size, and whether it plays live
// with no file to keep. An unknown kind is a picture.
const KINDS = {
	image: { families: [ 'image' ], sized: false, live: false },
	pdf: { families: [ 'image' ], sized: false, live: false },
	video: { families: [ 'video' ], sized: true, live: false },
	page: { families: [], sized: false, live: true },
	music: { families: [ 'audio', 'video' ], sized: true, live: false },
	post: { families: [ 'image' ], sized: false, live: false },
	figures: { families: [], sized: false, live: false },
	text: { families: [], sized: false, live: false },
	agenda: { families: [], sized: false, live: false },
	countdown: { families: [ 'image' ], sized: false, live: false },
	ticker: { families: [], sized: false, live: false },
	stream: { families: [], sized: false, live: true },
	mystery: { families: [ 'image' ], sized: false, live: false },
};

/**
 * A response's headers, read by name.
 *
 * @param {Object} values The headers by name.
 * @return {{get: Function}} The headers.
 */
function headers( values ) {
	return { get: ( name ) => ( Object.prototype.hasOwnProperty.call( values, name ) ? values[ name ] : null ) };
}

describe( 'what each kind of entry is (#802)', () => {
	for ( const [ kind, is ] of Object.entries( KINDS ) ) {
		it( `takes the files a ${ kind } takes`, () => {
			for ( const family of [ 'image', 'video', 'audio' ] ) {
				expect( typeFits( kind, `${ family }/x-test` ), family ).toBe( is.families.includes( family ) );
			}
		} );

		it( `checks the size of a ${ kind } only when it is sized`, () => {
			expect( matches( { kind, bytes: 10 }, '', 20 ) ).toBe( ! is.sized );
			expect( matches( { kind, bytes: 10 }, '', 10 ) ).toBe( true );
		} );

		it( `keeps a ${ kind }'s file only when it is not live`, () => {
			const entry = { kind, url: 'https://cdn.test/a', version: '1', bytes: 1 };
			expect( files( { items: [ entry ] } ).length ).toBe( is.live ? 0 : 1 );
		} );
	}
} );

describe( 'the type and the size of a download (#802)', () => {
	it( 'passes a type that is only blanks before its parameters', () => {
		expect( typeFits( 'video', '  ; charset=binary' ) ).toBe( true );
	} );

	it( 'refuses an XML type in a family the kind takes, but not an SVG', () => {
		expect( typeFits( 'image', 'image/x-icon+xml' ) ).toBe( false );
		expect( typeFits( 'image', 'image/svg+xml' ) ).toBe( true );
	} );

	it( 'skips the size when it is not known', () => {
		expect( matches( { kind: 'video', bytes: 10 }, 'video/mp4', undefined ) ).toBe( true );
		expect( matches( { kind: 'video', bytes: 10 }, 'video/mp4', null ) ).toBe( true );
	} );

	it( 'reads a length beside an identity encoding written loosely', () => {
		expect( declared( headers( { 'Content-Encoding': ' Identity ', 'Content-Length': '12' } ) ) ).toBe( 12 );
	} );

	it( 'reads a length with blanks around it, and nothing that is not a number', () => {
		expect( declared( headers( { 'Content-Length': ' 12 ' } ) ) ).toBe( 12 );
		expect( declared( headers( { 'Content-Length': 'abc12' } ) ) ).toBe( null );
		expect( declared( headers( { 'Content-Length': '12abc' } ) ) ).toBe( null );
	} );
} );

describe( 'the files that fit the limit (#802)', () => {
	const file = ( name, bytes ) => ( { kind: 'image', url: `https://cdn.test/${ name }`, version: '1', bytes } );

	it( 'fits a file that fills the limit exactly', () => {
		expect( files( { limit: 10, items: [ file( 'a', 10 ) ] } )[ 0 ].fits ).toBe( true );
	} );

	it( 'counts only the files that fit', () => {
		const fits = files( { limit: 10, items: [ file( 'a', 8 ), file( 'b', 5 ), file( 'c', 2 ) ] } ).map( ( f ) => f.fits );
		expect( fits ).toEqual( [ true, false, true ] );
	} );
} );

describe( 'the version of an image for an empty box (#802)', () => {
	const entry = { kind: 'image', url: 'https://cdn.test/big.jpg', bytes: 9, sources: [ { url: 'https://cdn.test/small.jpg', width: 100, height: 50, bytes: 1 } ] };

	it( 'plays the entry as it is when the box has no width or no height', () => {
		expect( pick( entry, { width: 0, height: 100 } ) ).toBe( entry );
		expect( pick( entry, { width: 100, height: 0 } ) ).toBe( entry );
		expect( pick( entry, { width: 100, height: -1 } ) ).toBe( entry );
	} );
} );

describe( 'the names a panel keeps its content under (#802)', () => {
	// Stored on every panel: a new name strands the files and the manifest
	// already kept under the old one.
	it( 'keeps the files and the manifest under the names they were stored with', () => {
		expect( CACHE_NAME ).toBe( 'waitcast-content-v1' );
		expect( MANIFEST_KEY ).toBe( 'waitcast-content-manifest' );
	} );
} );
