import { describe, it, expect, beforeEach } from 'vitest';
import { createRequire } from 'node:module';

const require = createRequire( import.meta.url );
const { init, apply } = require( '../../assets/js/admin-docs.js' );

function screen() {
	document.body.innerHTML = `
		<div class="wc-docs">
			<section id="waitcast-doc-start">Getting started with a location</section>
			<section id="waitcast-doc-content">Content plays music on panels</section>
			<section id="waitcast-doc-reports">Reports count the day</section>
			<nav>
				<input type="search" data-wc-docs-search>
				<ul class="wc-docs-tree">
					<li><a href="#waitcast-doc-start">Getting started</a></li>
					<li class="wc-docs-branch"><details><summary>Screens</summary>
						<ul><li><a href="#waitcast-doc-content">Content</a></li></ul>
					</details></li>
					<li class="wc-docs-branch"><details><summary>Operation</summary>
						<ul><li><a href="#waitcast-doc-reports">Reports</a></li></ul>
					</details></li>
				</ul>
				<p data-wc-docs-none hidden>Nothing matches.</p>
			</nav>
		</div>`;
}

const card = ( id ) => document.getElementById( 'waitcast-doc-' + id );
const branch = ( title ) => Array.from( document.querySelectorAll( 'details' ) ).find( ( d ) => d.querySelector( 'summary' ).textContent === title );

describe( 'the documentation search', () => {
	beforeEach( screen );

	it( 'shows only the cards and links that hold the query, opening their branch', () => {
		expect( apply( document, '  CONTENT ' ) ).toBe( 1 );
		expect( card( 'content' ).hidden ).toBe( false );
		expect( card( 'reports' ).hidden ).toBe( true );
		expect( card( 'start' ).hidden ).toBe( true );
		expect( branch( 'Screens' ).open ).toBe( true );
		expect( branch( 'Operation' ).open ).toBe( false );
		expect( branch( 'Operation' ).closest( 'li' ).hidden ).toBe( true );
		expect( document.querySelector( '[data-wc-docs-none]' ).hidden ).toBe( true );
	} );

	it( 'says so when nothing matches, and an empty query restores everything closed', () => {
		expect( apply( document, 'zzz' ) ).toBe( 0 );
		expect( document.querySelector( '[data-wc-docs-none]' ).hidden ).toBe( false );
		expect( apply( document, '' ) ).toBe( 3 );
		document.querySelectorAll( '[id^="waitcast-doc-"], .wc-docs-tree li' ).forEach( ( el ) => expect( el.hidden ).toBe( false ) );
		document.querySelectorAll( 'details' ).forEach( ( d ) => expect( d.open ).toBe( false ) );
		expect( document.querySelector( '[data-wc-docs-none]' ).hidden ).toBe( true );
	} );

	it( 'filters as the person types', () => {
		expect( init( window ) ).toBe( true );
		const input = document.querySelector( '[data-wc-docs-search]' );
		input.value = 'reports';
		input.dispatchEvent( new Event( 'input' ) );
		expect( card( 'reports' ).hidden ).toBe( false );
		expect( card( 'content' ).hidden ).toBe( true );
	} );

	it( 'does nothing on a screen without the search box', () => {
		document.body.innerHTML = '<p>No docs</p>';
		expect( init( window ) ).toBe( false );
		expect( apply( document, 'x' ) ).toBe( 0 );
	} );
} );
