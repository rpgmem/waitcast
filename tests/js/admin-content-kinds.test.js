import { describe, it, expect, afterEach } from 'vitest';
import { createRequire } from 'node:module';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';
import path from 'node:path';

const require = createRequire( import.meta.url );
const { OWN, postFields, pdfPages, pdfTotal } = require( '../../assets/js/admin-content-kinds.js' );

// What the site says each kind can do (#655): the kinds it knows.
const CAN = JSON.parse( readFileSync( require.resolve( '../fixtures/content-kinds.json' ), 'utf8' ) );

const CATEGORIES = [ 3, 9 ].map( ( id ) => `<label><input type="checkbox" name="post_categories" value="${ id }"> C${ id }</label>` ).join( '' );
const SHOWS = ( defaults ) => [ 1, 2, 4 ].map( ( bit ) => `<label><input type="checkbox" name="post_show" value="${ bit }"${ defaults && 1 === bit ? ' checked' : '' }> S${ bit }</label>` ).join( '' );

/** A rules form with these fields, and the readers the screen hands a kind. */
function form( html ) {
	document.body.innerHTML = '<form>' + html + '</form>';
	const el = document.querySelector( 'form' );
	const value = ( name ) => {
		const field = el.elements.namedItem( name );
		return field ? field.value : '';
	};
	const set = ( name, to ) => {
		const field = el.elements.namedItem( name );
		if ( field ) {
			field.value = undefined === to || null === to ? '' : to;
		}
	};
	return { el, value, set };
}

afterEach( () => {
	document.body.innerHTML = '';
} );

describe( 'the kinds of their own (#655, #762)', () => {
	it( 'names only kinds the site knows, each with what it reads', () => {
		expect( Object.keys( OWN ).filter( ( kind ) => ! ( kind in CAN ) ) ).toEqual( [] );
		Object.keys( OWN ).forEach( ( kind ) => {
			expect( typeof OWN[ kind ].read ).toBe( 'function' );
			[ 'add', 'fill', 'watch' ].forEach( ( hook ) => {
				expect( [ 'undefined', 'function' ] ).toContain( typeof OWN[ kind ][ hook ] );
			} );
		} );
	} );

	it( 'reads an image\'s fit and text, with their defaults', () => {
		const { el, value } = form( '<input name="caption_title" value="Hi">' );
		expect( OWN.image.read( value, el ) ).toEqual( { image_fit: 'contain', caption_title: 'Hi', caption_text: '', caption_place: 'bottom', caption_ground: 'band' } );
	} );

	it( 'reads a video\'s sound, fit, lower third and subtitles, and fills them back (#473, #474, #494)', () => {
		const { el, value, set } = form( '<input type="checkbox" name="video_sound" checked><input name="video_fit" value="whole"><input name="video_blur" value="light"><input name="video_show" value="card"><input name="video_ground" value="none"><input name="subtitle_id" value="7"><input name="video_title"><input name="video_text">' );
		expect( OWN.video.read( value, el ) ).toMatchObject( { video_sound: 1, image_fit: 'light', caption_show: 'card', caption_ground: 'band', subtitle_id: 7, subtitle_color: 'white' } );
		el.elements.namedItem( 'video_show' ).value = 'start';
		expect( OWN.video.read( value, el ).caption_ground ).toBe( 'none' );
		let told = null;
		OWN.video.fill( el, { image_fit: 'cover', caption_title: 'T', subtitle_id: 9, subtitle_name: 'en.vtt', subtitle_match: 1 }, set, { subtitle: ( ...args ) => {
			told = args.slice( 1 );
		} } );
		expect( value( 'video_fit' ) ).toBe( 'cover' );
		expect( value( 'video_blur' ) ).toBe( 'blur' );
		expect( value( 'video_title' ) ).toBe( 'T' );
		expect( told ).toEqual( [ 9, 'en.vtt', true ] );
	} );

	it( 'reads an online video\'s turns only for a playlist, and offers the choice only then (#652, #732)', () => {
		const { el, value, set } = form( '<input name="stream_url" value="https://www.youtube.com/watch?v=x"><input name="stream_turn" value="one"><div data-wc-stream-turn><input></div><div data-wc-stream-check></div>' );
		expect( OWN.stream.read( value, el ) ).toMatchObject( { stream_turn: 'whole', stream_end: 'video', video_sound: 0 } );
		OWN.stream.fill( el, { url: 'https://www.youtube.com/playlist?list=PLabcdefghij12', stream_turn: 'one' }, set );
		expect( el.querySelector( '[data-wc-stream-check]' ).hidden ).toBe( true );
		expect( OWN.stream.read( value, el ).stream_turn ).toBe( 'one' );
		expect( el.querySelector( '[data-wc-stream-turn]' ).hidden ).toBe( false );
		OWN.stream.watch( el );
		const address = el.elements.namedItem( 'stream_url' );
		address.value = 'https://example.com/live.m3u8';
		address.dispatchEvent( new Event( 'input' ) );
		expect( el.querySelector( '[data-wc-stream-turn]' ).hidden ).toBe( true );
	} );

	it( 'adds what a new item of a kind sends, named apart from its rules', () => {
		const { el } = form( '' );
		const field = ( name ) => ( { url: '/a', caption_title: 'Title', caption_text: 'Text' }[ name ] );
		expect( OWN.page.add( field, el ) ).toEqual( { url: '/a' } );
		expect( OWN.link.add( field, el ) ).toEqual( { url: '/a', caption_title: 'Title', caption_text: 'Text' } );
		expect( OWN.figures.add( field, el ) ).toEqual( { caption_title: 'Title' } );
		expect( OWN.text.add( field, el ) ).toEqual( { caption_title: 'Title', caption_text: 'Text' } );
	} );

	it( 'fills a countdown\'s moment as a date-time field reads it (#196)', () => {
		const { el, value, set } = form( '<input name="countdown_at"><input name="countdown_show"><input name="countdown_caption_title">' );
		OWN.countdown.fill( el, { countdown_at: '2026-12-31 23:59:00', caption_title: 'New year' }, set );
		expect( value( 'countdown_at' ) ).toBe( '2026-12-31T23:59' );
		expect( value( 'countdown_show' ) ).toBe( 'd' );
		expect( value( 'countdown_caption_title' ) ).toBe( 'New year' );
		OWN.countdown.fill( el, {}, set );
		expect( value( 'countdown_at' ) ).toBe( '' );
	} );

	it( 'keeps an agenda\'s stored fields when Free Form Certificate draws none (#477)', () => {
		const { el, value } = form( '<input name="agenda_title" value="x">' );
		expect( OWN.agenda.read( value, el ) ).toEqual( {} );
	} );

	it( 'reads a track\'s tags, and a page\'s reload (#121)', () => {
		const { el, value } = form( '<input name="track_title" value="Song"><input name="track_artist" value="Band"><input name="reload" value="x">' );
		expect( OWN.music.read( value, el ) ).toEqual( { track_title: 'Song', track_artist: 'Band', track_album: '' } );
		expect( OWN.page.read( value, el ) ).toEqual( { reload: 0 } );
	} );
} );

describe( 'a post\'s fields', () => {
	it( 'reads the card\'s boxes, leaving out what is switched off', () => {
		const form = document.createElement( 'form' );
		form.innerHTML = SHOWS( true ) + CATEGORIES + '<input type="number" name="post_count" value="2">';
		form.querySelector( '[name="post_categories"][value="3"]' ).checked = true;
		form.querySelector( '[name="post_categories"][value="3"]' ).disabled = true;
		expect( postFields( form ) ).toEqual( { post_show: 1, post_count: 2, post_offset: 0, post_days: 0, post_categories: [] } );
		form.insertAdjacentHTML( 'beforeend', '<input type="number" name="post_offset" value="5"><input type="number" name="post_days" value="60">' );
		expect( postFields( form ).post_offset ).toBe( 5 );
		expect( postFields( form ).post_days ).toBe( 60 );
		form.querySelector( '[name="post_offset"]' ).value = '';
		expect( postFields( form ).post_offset ).toBe( 0 );
		form.querySelector( '[name="post_count"]' ).value = 'x';
		expect( postFields( form ).post_count ).toBe( 0 );
		expect( postFields( document.createElement( 'form' ) ) ).toEqual( { post_show: 0 } );
	} );
} );

describe( 'a PDF\'s pages (#650)', () => {
	it( 'draws the pages again from nothing', () => {
		document.body.innerHTML = `<form><input name="duration" value="4"><p data-wc-pages-count data-format="%d"></p><ol data-wc-pages data-alt="P%d"></ol><p data-wc-pages-none></p><p data-wc-pages-total data-format="%d"></p></form>`;
		const form = document.querySelector( 'form' );
		pdfPages( form, [ '/a.jpg', '/b.jpg' ] );
		pdfPages( form, [ '/c.jpg' ] );
		expect( Array.from( form.querySelectorAll( '[data-wc-pages] img' ), ( img ) => img.getAttribute( 'src' ) ) ).toEqual( [ '/c.jpg' ] );
		expect( form.querySelector( '[data-wc-pages-total]' ).textContent ).toBe( '4' );
	} );

	it( 'counts the seconds of every page from the duration of one', () => {
		document.body.innerHTML = '<form data-wc-page-seconds="5" data-wc-page-count="3"><input name="duration" value=""><p data-wc-pages-total data-format="%d"></p></form>';
		const el = document.querySelector( 'form' );
		pdfTotal( el );
		expect( el.querySelector( '[data-wc-pages-total]' ).textContent ).toBe( '15' );
		el.elements.namedItem( 'duration' ).value = '2';
		OWN.pdf.watch( el );
		el.elements.namedItem( 'duration' ).dispatchEvent( new Event( 'input' ) );
		expect( el.querySelector( '[data-wc-pages-total]' ).textContent ).toBe( '6' );
	} );
} );

describe( 'in the browser (#762)', () => {
	it( 'is `WaitCast.contentKinds`, beside what was there', () => {
		const file = path.resolve( __dirname, '../../assets/js/admin-content-kinds.js' );
		const sandbox = { window: { WaitCast: { format: () => '' } } };
		vm.runInNewContext( readFileSync( file, 'utf8' ), sandbox, { filename: file } );
		expect( typeof sandbox.window.WaitCast.format ).toBe( 'function' );
		expect( Object.keys( sandbox.window.WaitCast.contentKinds ) ).toEqual( [ 'OWN', 'postFields', 'pdfPages', 'pdfTotal' ] );
	} );
} );
