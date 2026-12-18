import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest';
import { createRequire } from 'node:module';
import { readFileSync } from 'node:fs';
import { runInThisContext } from 'node:vm';
import { resolve } from 'node:path';

const require = createRequire( import.meta.url );
const { init, add, drop, mark, nextKey } = require( '../../assets/js/admin-rows.js' );

const PAGE = `
	<form>
		<section data-wc-removable>
			<label><input type="checkbox" name="delete_queues[]" value="3" data-wc-remove data-wc-remove-cascade></label>
			<input id="queue-name" name="queues[3][name]" required>
			<input id="locked" name="queues[3][code]" disabled>
			<table>
				<tbody>
					<tr data-wc-removable>
						<td><input id="service-name" name="services[5][name]"></td>
						<td><label><input id="service-box" type="checkbox" name="delete_services[]" value="5" data-wc-remove></label></td>
					</tr>
				</tbody>
				<tbody id="waitcast-services-3">
					<tr data-wc-none-for="waitcast-services-3"><td>No service yet.</td></tr>
				</tbody>
			</table>
			<template id="waitcast-new-service-3">
				<tr data-wc-new-row="__KEY__"><td><input type="hidden" name="new_services[__KEY__][queue_id]" value="3"><input name="new_services[__KEY__][name]"></td><td><button type="button" data-wc-drop>Remove</button></td></tr>
			</template>
			<button type="button" id="adder" data-wc-add="waitcast-new-service-3" data-wc-into="waitcast-services-3">Add a service</button>
		</section>
		<button type="button" id="broken" data-wc-add="missing" data-wc-into="waitcast-services-3">Broken</button>
		<template id="empty"><p>Nothing to copy</p></template>
		<button type="button" id="hollow" data-wc-add="empty" data-wc-into="waitcast-services-3">Hollow</button>
	</form>`;

const q = ( selector, doc = document ) => doc.querySelector( selector );

/**
 * A window of its own, so each test's listeners stay with its document.
 *
 * @param {string} html The body.
 * @return {{document: Document, Element: typeof Element}} The window.
 */
function freshWindow( html ) {
	const doc = document.implementation.createHTMLDocument( 'rows' );
	doc.body.innerHTML = html;
	return { document: doc, Element: window.Element };
}

describe( 'rows added in the list (#575)', () => {
	beforeEach( () => {
		document.body.innerHTML = PAGE;
	} );

	it( 'adds a copy with a key no other added row has, and drops the empty line', () => {
		const row = add( document, q( '#adder' ) );
		expect( row.getAttribute( 'data-wc-new-row' ) ).toBe( '1' );
		expect( q( '[name="new_services[1][name]"]' ) ).not.toBeNull();
		expect( q( '[name="new_services[1][queue_id]"]' ).value ).toBe( '3' );
		expect( q( '[data-wc-none-for]' ) ).toBeNull();
		expect( document.activeElement ).toBe( q( '[name="new_services[1][name]"]' ) );
		expect( add( document, q( '#adder' ) ).getAttribute( 'data-wc-new-row' ) ).toBe( '2' );
		expect( q( '#waitcast-services-3' ).children ).toHaveLength( 2 );
	} );

	it( 'counts the keys a refused save printed back', () => {
		q( '#waitcast-services-3' ).insertAdjacentHTML( 'beforeend', '<tr data-wc-new-row="7"></tr><tr data-wc-new-row="x"></tr>' );
		expect( nextKey( document ) ).toBe( 8 );
		expect( add( document, q( '#adder' ) ).getAttribute( 'data-wc-new-row' ) ).toBe( '8' );
	} );

	it( 'adds nothing when the page lacks the template, the place or the row', () => {
		expect( add( document, q( '#broken' ) ) ).toBeNull();
		expect( add( document, q( '#hollow' ) ) ).toBeNull();
		expect( q( '[data-wc-none-for]' ) ).not.toBeNull();
	} );

	it( 'drops an added row with the reasons printed under it', () => {
		q( '#waitcast-services-3' ).insertAdjacentHTML( 'beforeend', '<tr data-wc-new-row="4"><td><button type="button" data-wc-drop>Remove</button></td></tr><tr data-wc-new-error="4"><td>Use one letter.</td></tr><tr data-wc-new-error="9"><td>Other.</td></tr>' );
		drop( q( '[data-wc-new-row="4"] [data-wc-drop]' ) );
		expect( q( '[data-wc-new-row="4"]' ) ).toBeNull();
		expect( q( '[data-wc-new-error="4"]' ) ).toBeNull();
		expect( q( '[data-wc-new-error="9"]' ) ).not.toBeNull();
		const loose = document.createElement( 'button' );
		expect( () => drop( loose ) ).not.toThrow();
	} );
} );

describe( 'rows marked for deletion on save', () => {
	beforeEach( () => {
		document.body.innerHTML = PAGE;
	} );

	it( 'greys a row out and disables its fields, so a required one cannot block the save', () => {
		const box = q( '#service-box' );
		mark( box, true );
		expect( box.closest( 'tr' ).classList.contains( 'is-removing' ) ).toBe( true );
		expect( q( '#service-name' ).disabled ).toBe( true );
		expect( box.disabled ).toBe( false );
		mark( box, false );
		expect( box.closest( 'tr' ).classList.contains( 'is-removing' ) ).toBe( false );
		expect( q( '#service-name' ).disabled ).toBe( false );
	} );

	it( 'marks a queue\'s services with it and leaves disabled what the page disabled', () => {
		const box = q( '[data-wc-remove-cascade]' );
		box.checked = true;
		mark( box, true );
		expect( q( '#service-box' ).checked ).toBe( true );
		expect( q( '#queue-name' ).disabled ).toBe( true );
		mark( box, false );
		expect( q( '#service-box' ).checked ).toBe( false );
		expect( q( '#service-name' ).disabled ).toBe( false );
		expect( q( '#queue-name' ).disabled ).toBe( false );
		expect( q( '#locked' ).disabled ).toBe( true );
	} );

	it( 'does nothing for a box outside a removable row', () => {
		const box = document.createElement( 'input' );
		box.setAttribute( 'data-wc-remove', '' );
		expect( () => mark( box, true ) ).not.toThrow();
	} );
} );

describe( 'the page wired', () => {
	it( 'adds, drops and marks through its own clicks and changes', () => {
		const win = freshWindow( PAGE );
		const doc = win.document;
		expect( init( win ) ).toBe( 2 );
		q( '#adder', doc ).click();
		expect( q( '[data-wc-new-row="1"]', doc ) ).not.toBeNull();
		q( '[data-wc-new-row="1"] [data-wc-drop]', doc ).click();
		expect( q( '[data-wc-new-row="1"]', doc ) ).toBeNull();
		q( 'form', doc ).click();
		const box = q( '#service-box', doc );
		box.checked = true;
		box.dispatchEvent( new Event( 'change', { bubbles: true } ) );
		expect( q( '#service-name', doc ).disabled ).toBe( true );
		q( '#service-name', doc ).dispatchEvent( new Event( 'change', { bubbles: true } ) );
		expect( q( '#service-name', doc ).disabled ).toBe( true );
	} );

	it( 'greys out what a refused save printed still ticked', () => {
		const win = freshWindow( PAGE.replace( 'value="5" data-wc-remove', 'value="5" checked data-wc-remove' ) );
		init( win );
		expect( q( '#service-name', win.document ).disabled ).toBe( true );
		expect( q( '#queue-name', win.document ).disabled ).toBe( false );
	} );
} );

describe( 'the browser boot', () => {
	const file = resolve( process.cwd(), 'assets/js/admin-rows.js' );
	const run = () => runInThisContext( readFileSync( file, 'utf8' ), { filename: file } );

	beforeEach( () => {
		document.body.innerHTML = PAGE.replace( 'value="5" data-wc-remove', 'value="5" checked data-wc-remove' );
	} );

	afterEach( () => {
		vi.restoreAllMocks();
	} );

	it( 'wires the page at once when it is parsed', () => {
		run();
		expect( q( '#service-name' ).disabled ).toBe( true );
	} );

	it( 'waits for the page to be parsed while it is still loading', () => {
		vi.spyOn( document, 'readyState', 'get' ).mockReturnValue( 'loading' );
		run();
		expect( q( '#service-name' ).disabled ).toBe( false );
		document.dispatchEvent( new Event( 'DOMContentLoaded' ) );
		expect( q( '#service-name' ).disabled ).toBe( true );
	} );
} );
