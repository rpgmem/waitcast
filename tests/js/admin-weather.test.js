import { describe, it, expect, beforeEach, vi } from 'vitest';
import { createRequire } from 'node:module';

const require = createRequire( import.meta.url );
const { init } = require( '../../assets/js/admin-weather.js' );

const URL = 'https://example.test/wp-json/waitcast/v1/weather/places';

function card( url = URL ) {
	document.body.innerHTML = `<section data-wc-weather="${ url }" data-wc-weather-nonce="fake-nonce">
		<input data-wc-weather-query>
		<button type="button" data-wc-weather-find>Search</button>
		<p data-wc-weather-status data-searching="Searching" data-none="None" data-failed="Failed" data-picked="Picked"></p>
		<ul data-wc-weather-results hidden></ul>
		<input data-wc-weather-field="label" value="">
		<input data-wc-weather-field="latitude" value="" aria-invalid="true">
		<input data-wc-weather-field="longitude" value="">
	</section>`;
}

const q = ( selector ) => document.querySelector( selector );
const status = () => q( '[data-wc-weather-status]' ).textContent;

function answer( body, ok = true ) {
	return vi.fn( () => Promise.resolve( { ok, json: () => Promise.resolve( body ) } ) );
}

const PLACE = { label: 'Pinheiros, São Paulo, Brasil', latitude: '-23.5672', longitude: '-46.7019' };

describe( 'the Weather card', () => {
	beforeEach( () => card() );

	it( 'does nothing without the card or without fetch', () => {
		document.body.innerHTML = '';
		expect( init( { document, fetch: answer( {} ) } ) ).toBeNull();
		card();
		expect( init( { document } ) ).toBeNull();
	} );

	it( 'asks with the nonce, lists the places and fills the fields with the one picked', async () => {
		const fetch = answer( { places: [ PLACE ] } );
		const controls = init( { document, fetch } );
		expect( await controls.search( '  Pinheiros ' ) ).toBe( 1 );
		expect( fetch ).toHaveBeenCalledWith( URL + '?name=Pinheiros', { credentials: 'same-origin', headers: { 'X-WP-Nonce': 'fake-nonce' } } );
		const list = q( '[data-wc-weather-results]' );
		expect( list.hidden ).toBe( false );
		const button = list.querySelector( 'button' );
		expect( button.textContent ).toBe( 'Pinheiros, São Paulo, Brasil (-23.5672, -46.7019)' );
		button.click();
		expect( q( '[data-wc-weather-field="label"]' ).value ).toBe( PLACE.label );
		expect( q( '[data-wc-weather-field="latitude"]' ).value ).toBe( '-23.5672' );
		expect( q( '[data-wc-weather-field="latitude"]' ).hasAttribute( 'aria-invalid' ) ).toBe( false );
		expect( q( '[data-wc-weather-field="longitude"]' ).value ).toBe( '-46.7019' );
		expect( list.hidden ).toBe( true );
		expect( status() ).toBe( 'Picked' );
	} );

	it( 'says when nothing matches or the search fails, and asks nothing for an empty name', async () => {
		let controls = init( { document, fetch: answer( { places: [] } ) } );
		expect( await controls.search( 'Nowhere' ) ).toBe( 0 );
		expect( status() ).toBe( 'None' );

		card();
		controls = init( { document, fetch: answer( {}, false ) } );
		expect( await controls.search( 'Pinheiros' ) ).toBe( -1 );
		expect( status() ).toBe( 'Failed' );

		card();
		const fetch = answer( {} );
		controls = init( { document, fetch } );
		expect( await controls.search( '   ' ) ).toBe( 0 );
		expect( fetch ).not.toHaveBeenCalled();
	} );

	it( 'searches on the button and on Enter, and joins a query address with &', async () => {
		card( 'https://example.test/?rest_route=/waitcast/v1/weather/places' );
		const fetch = answer( { places: [ PLACE ] } );
		init( { document, fetch } );
		q( '[data-wc-weather-query]' ).value = 'Pinheiros';
		q( '[data-wc-weather-find]' ).click();
		const event = new KeyboardEvent( 'keydown', { key: 'Enter', cancelable: true } );
		q( '[data-wc-weather-query]' ).dispatchEvent( event );
		q( '[data-wc-weather-query]' ).dispatchEvent( new KeyboardEvent( 'keydown', { key: 'a' } ) );
		expect( event.defaultPrevented ).toBe( true );
		expect( fetch ).toHaveBeenCalledTimes( 2 );
		expect( fetch.mock.calls[ 0 ][ 0 ] ).toBe( 'https://example.test/?rest_route=/waitcast/v1/weather/places&name=Pinheiros' );
	} );
} );
