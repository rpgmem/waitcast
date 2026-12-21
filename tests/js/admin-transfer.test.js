import { describe, it, expect, beforeEach, vi } from 'vitest';
import { createRequire } from 'node:module';
import { readFileSync } from 'node:fs';
import { runInThisContext } from 'node:vm';
import { resolve } from 'node:path';

const require = createRequire( import.meta.url );
const { init, move, act, filter } = require( '../../assets/js/admin-transfer.js' );

/**
 * One item, as `Admin\TransferList` prints it.
 *
 * @param {number}  id     The id.
 * @param {string}  name   The name.
 * @param {number}  order  Its place.
 * @param {boolean} chosen Whether it is on the right.
 * @param {boolean} fixed  Whether it never moves.
 * @return {string} The markup.
 */
function item( id, name, order, chosen, fixed = false ) {
	const input = fixed ? '' : `<input type="hidden" name="p[]" value="${ id }"${ chosen ? '' : ' disabled' }>`;
	return `<li class="wc-transfer-item${ fixed ? ' is-fixed' : '' }" role="option" aria-selected="false"${ fixed ? ' aria-disabled="true"' : ' tabindex="0"' } data-wc-transfer-item="${ id }" data-wc-transfer-order="${ order }" data-wc-transfer-search="${ name.toLowerCase() }"><span class="wc-transfer-name">${ name }</span>${ input }</li>`;
}

/**
 * A list: Ana and Cid on the left, Bia chosen and Boss fixed on the right.
 *
 * @return {string} The markup.
 */
function page() {
	const col = ( side, items ) => `<div class="wc-transfer-col" data-wc-transfer-side="${ side }"><span data-wc-transfer-count>0</span><input type="search" data-wc-transfer-filter id="f-${ side }"><ul class="wc-transfer-items" id="${ side }">${ items }</ul></div>`;
	const button = ( action ) => `<button type="button" data-wc-transfer-action="${ action }" id="b-${ action }"><span>${ action }</span></button>`;
	return `<form id="form"><div data-wc-transfer id="list">${ col( 'available', item( 1, 'Ana', 0, false ) + item( 3, 'Cid', 2, false ) ) }<div>${ [ 'add', 'add-all', 'remove', 'remove-all' ].map( button ).join( '' ) }</div>${ col( 'selected', item( 2, 'Bia', 1, true ) + item( 9, 'Boss', 3, true, true ) ) }</div></form>`;
}

const ids = ( side ) => Array.from( document.querySelectorAll( `#${ side } [data-wc-transfer-item]` ) ).map( ( li ) => li.getAttribute( 'data-wc-transfer-item' ) );
const posted = () => new FormData( document.getElementById( 'form' ) ).getAll( 'p[]' );
const li = ( id ) => document.querySelector( `[data-wc-transfer-item="${ id }"]` );
const list = () => document.getElementById( 'list' );

describe( 'admin-transfer', () => {
	beforeEach( () => {
		document.body.innerHTML = page();
		init( document );
	} );

	it( 'posts only what is on the right', () => {
		expect( posted() ).toEqual( [ '2' ] );
	} );

	it( 'moves a highlighted item on click of Add, to its place, and posts it', () => {
		li( 3 ).click();
		expect( li( 3 ).getAttribute( 'aria-selected' ) ).toBe( 'true' );
		document.getElementById( 'b-add' ).click();
		expect( ids( 'selected' ) ).toEqual( [ '2', '3', '9' ] );
		expect( ids( 'available' ) ).toEqual( [ '1' ] );
		expect( posted() ).toEqual( [ '2', '3' ] );
		expect( li( 3 ).getAttribute( 'aria-selected' ) ).toBe( 'false' );
		expect( document.querySelector( '[data-wc-transfer-side="selected"] [data-wc-transfer-count]' ).textContent ).toBe( '3' );
		expect( document.querySelector( '[data-wc-transfer-side="available"] [data-wc-transfer-count]' ).textContent ).toBe( '1' );
	} );

	it( 'a second click takes the highlight off', () => {
		li( 1 ).click();
		li( 1 ).click();
		document.getElementById( 'b-add' ).click();
		expect( ids( 'available' ) ).toEqual( [ '1', '3' ] );
	} );

	it( 'removes, and never moves a fixed item', () => {
		li( 9 ).click();
		expect( li( 9 ).getAttribute( 'aria-selected' ) ).toBe( 'false' );
		document.getElementById( 'b-remove-all' ).click();
		expect( ids( 'selected' ) ).toEqual( [ '9' ] );
		expect( ids( 'available' ) ).toEqual( [ '1', '2', '3' ] );
		expect( posted() ).toEqual( [] );
		li( 9 ).dispatchEvent( new MouseEvent( 'dblclick', { bubbles: true } ) );
		expect( ids( 'selected' ) ).toEqual( [ '9' ] );
	} );

	it( 'adds every visible item, leaving the filtered out', () => {
		const field = document.getElementById( 'f-available' );
		field.value = 'an';
		field.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		expect( li( 3 ).hidden ).toBe( true );
		document.getElementById( 'b-add-all' ).click();
		expect( ids( 'available' ) ).toEqual( [ '3' ] );
		field.value = '';
		filter( list() );
		expect( li( 3 ).hidden ).toBe( false );
	} );

	it( 'moves on a double click and on Enter, and toggles on Space', () => {
		li( 1 ).dispatchEvent( new MouseEvent( 'dblclick', { bubbles: true } ) );
		expect( ids( 'selected' ) ).toContain( '1' );
		li( 2 ).dispatchEvent( new KeyboardEvent( 'keydown', { key: 'Enter', bubbles: true } ) );
		expect( ids( 'available' ) ).toContain( '2' );
		li( 3 ).dispatchEvent( new KeyboardEvent( 'keydown', { key: ' ', bubbles: true } ) );
		expect( li( 3 ).getAttribute( 'aria-selected' ) ).toBe( 'true' );
		li( 3 ).dispatchEvent( new KeyboardEvent( 'keydown', { key: 'a', bubbles: true } ) );
		expect( li( 3 ).getAttribute( 'aria-selected' ) ).toBe( 'true' );
	} );

	it( 'keeps Enter in a filter from submitting the form', () => {
		const event = new KeyboardEvent( 'keydown', { key: 'Enter', bubbles: true, cancelable: true } );
		document.getElementById( 'f-selected' ).dispatchEvent( event );
		expect( event.defaultPrevented ).toBe( true );
		const other = new KeyboardEvent( 'keydown', { key: 'x', bubbles: true, cancelable: true } );
		document.getElementById( 'f-selected' ).dispatchEvent( other );
		expect( other.defaultPrevented ).toBe( false );
	} );

	it( 'announces a change, and nothing when nothing moved', () => {
		const heard = vi.fn();
		list().addEventListener( 'wc:transfer-change', heard );
		expect( act( list(), 'add' ) ).toBe( 0 );
		expect( heard ).not.toHaveBeenCalled();
		expect( move( list(), [ li( 1 ) ], 'selected' ) ).toBe( 1 );
		expect( move( list(), [ li( 1 ) ], 'selected' ) ).toBe( 0 );
		expect( heard ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'binds once, and tolerates a list with a column missing', () => {
		init( document );
		li( 1 ).click();
		expect( li( 1 ).getAttribute( 'aria-selected' ) ).toBe( 'true' );
		document.body.innerHTML = '<div data-wc-transfer id="list"><button data-wc-transfer-action="add">a</button></div>';
		init( document );
		expect( act( list(), 'add' ) ).toBe( 0 );
		expect( move( list(), [], 'selected' ) ).toBe( 0 );
		list().dispatchEvent( new MouseEvent( 'dblclick', { bubbles: true } ) );
		list().dispatchEvent( new KeyboardEvent( 'keydown', { key: 'Enter', bubbles: true } ) );
	} );

	it( 'wires itself in a browser, now or once the page has loaded', () => {
		const file = resolve( process.cwd(), 'assets/js/admin-transfer.js' );
		const code = readFileSync( file, 'utf8' );
		const savedModule = globalThis.module;
		globalThis.module = undefined;
		try {
			document.body.innerHTML = page();
			runInThisContext( code, { filename: file } );
			li( 1 ).click();
			expect( li( 1 ).getAttribute( 'aria-selected' ) ).toBe( 'true' );

			document.body.innerHTML = page();
			Object.defineProperty( document, 'readyState', { configurable: true, get: () => 'loading' } );
			runInThisContext( code, { filename: file } );
			li( 1 ).click();
			expect( li( 1 ).getAttribute( 'aria-selected' ) ).toBe( 'false' );
			document.dispatchEvent( new Event( 'DOMContentLoaded' ) );
			li( 1 ).click();
			expect( li( 1 ).getAttribute( 'aria-selected' ) ).toBe( 'true' );
		} finally {
			delete document.readyState;
			globalThis.module = savedModule;
		}
	} );
} );
