import { describe, it, expect, beforeEach } from 'vitest';
import { createRequire } from 'node:module';

const require = createRequire( import.meta.url );
const { init, ink, contrast } = require( '../../assets/js/admin-card-color.js' );

// The shape of a service's cell in templates/admin/location/queues.php.
function cell( checked = '', custom = '#f5b942' ) {
	const radio = ( value ) => `<input type="radio" name="services[4][card_color]" value="${ value }"${ value === checked ? ' checked' : '' }>`;
	return `<fieldset data-wc-card-color>
		<label>${ radio( '' ) }</label>
		<label>${ radio( '#1d4ed8' ) }</label>
		<label>${ radio( '#facc15' ) }</label>
		<label>${ radio( 'custom' ) }<input type="color" name="services[4][card_color_custom]" value="${ custom }"></label>
		<span data-wc-card-preview hidden>A001</span>
	</fieldset>`;
}

const q = ( selector ) => document.querySelector( selector );
const preview = () => q( '[data-wc-card-preview]' );

function pick( value ) {
	const radio = q( `input[type="radio"][value="${ value }"]` );
	radio.checked = true;
	radio.dispatchEvent( new Event( 'change', { bubbles: true } ) );
}

describe( 'a service\'s card colour (#345)', () => {
	beforeEach( () => {
		document.body.innerHTML = cell();
	} );

	it( 'chooses black or white text, whichever contrasts more, always at 4.5:1 or above', () => {
		expect( ink( '#1d4ed8' ) ).toBe( '#ffffff' );
		expect( ink( '#facc15' ) ).toBe( '#000000' );
		expect( ink( '#000000' ) ).toBe( '#ffffff' );
		expect( ink( '#ffffff' ) ).toBe( '#000000' );
		let worst = 21;
		for ( let r = 0; r < 256; r += 15 ) {
			for ( let g = 0; g < 256; g += 15 ) {
				for ( let b = 0; b < 256; b += 15 ) {
					const color = '#' + [ r, g, b ].map( ( v ) => v.toString( 16 ).padStart( 2, '0' ) ).join( '' );
					worst = Math.min( worst, contrast( color, ink( color ) ) );
				}
			}
		}
		expect( worst ).toBeGreaterThanOrEqual( 4.5 );
	} );

	it( 'hides the sample with the panel\'s colour and paints it with a swatch', () => {
		expect( init( window ) ).toBe( 1 );
		expect( preview().hidden ).toBe( true );
		pick( '#1d4ed8' );
		expect( preview().hidden ).toBe( false );
		expect( preview().style.getPropertyValue( '--wc-card-bg' ) ).toBe( '#1d4ed8' );
		expect( preview().style.getPropertyValue( '--wc-card-ink' ) ).toBe( '#ffffff' );
		pick( '#facc15' );
		expect( preview().style.getPropertyValue( '--wc-card-ink' ) ).toBe( '#000000' );
		pick( '' );
		expect( preview().hidden ).toBe( true );
	} );

	it( 'ticks Another colour when the colour field changes, and paints what was stored', () => {
		document.body.innerHTML = cell( 'custom', '#0F766E' );
		init( window );
		expect( preview().hidden ).toBe( false );
		expect( preview().style.getPropertyValue( '--wc-card-bg' ) ).toBe( '#0f766e' );
		pick( '' );
		const field = q( 'input[type="color"]' );
		field.value = '#ffeedd';
		field.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		expect( q( 'input[value="custom"]' ).checked ).toBe( true );
		expect( preview().style.getPropertyValue( '--wc-card-bg' ) ).toBe( '#ffeedd' );
		expect( preview().style.getPropertyValue( '--wc-card-ink' ) ).toBe( '#000000' );
	} );

	it( 'does nothing without the fieldset, and leaves a sample-less fieldset alone', () => {
		document.body.innerHTML = '';
		expect( init( window ) ).toBe( 0 );
		document.body.innerHTML = '<fieldset data-wc-card-color><input type="radio" value="#1d4ed8" checked></fieldset>';
		expect( init( window ) ).toBe( 1 );
	} );
} );
