import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest';
import { createRequire } from 'node:module';
import { readFileSync } from 'node:fs';
import { runInThisContext } from 'node:vm';
import { resolve } from 'node:path';

const require = createRequire( import.meta.url );
const { init, sync } = require( '../../assets/js/admin-desks.js' );

/**
 * One service row.
 *
 * @param {number} id   The service.
 * @param {string} mode The mode checked.
 * @param {boolean} first Whether it is First.
 * @return {string} The row.
 */
function row( id, mode, first = false ) {
	const radio = ( value ) => `<td><input type="radio" name="desks[1][modes][${ id }]" value="${ value }" data-wc-desk-mode${ mode === value ? ' checked' : '' }></td>`;
	return `<tr data-wc-desk-service="${ id }"><th>S${ id }</th>${ radio( 'none' ) }${ radio( 'all' ) }${ radio( 'priority' ) }<td><input type="radio" name="desks[1][first]" value="${ id }" data-wc-desk-first${ first ? ' checked' : '' }></td></tr>`;
}

/**
 * The tab with one desk.
 *
 * @param {string} block The list's `data-wc-desk-block`.
 * @return {string} The markup.
 */
function page( block = '1' ) {
	return `
	<div data-wc-desk-block="${ block }">
		<article data-wc-desk id="desk">
			<input type="checkbox" value="10" data-wc-desk-queue-box id="q10">
			<input type="checkbox" value="20" data-wc-desk-queue-box id="q20">
			<table>
				<tbody data-wc-desk-queue="10" id="g10">${ row( 1, 'all', true ) }${ row( 2, 'all' ) }</tbody>
				<tbody data-wc-desk-queue="20" id="g20">${ row( 3, 'priority' ) }</tbody>
				<tbody><tr><td><input type="radio" name="desks[1][first]" value="0" data-wc-desk-first id="nofirst"></td></tr></tbody>
			</table>
			<p data-wc-desk-none hidden id="none"></p>
			<div data-wc-desk-block-warning hidden id="warn"></div>
		</article>
	</div>`;
}

const q = ( selector ) => document.querySelector( selector );
const pick = ( service, mode ) => {
	const radio = q( `[name="desks[1][modes][${ service }]"][value="${ mode }"]` );
	radio.checked = true;
	radio.dispatchEvent( new Event( 'change', { bubbles: true } ) );
};

describe( 'a desk\'s services (#581)', () => {
	beforeEach( () => {
		document.body.innerHTML = page();
	} );

	it( 'shows every queue while none is ticked, and only the ticked ones after', () => {
		expect( init( window ) ).toBe( 1 );
		expect( q( '#g10' ).hidden ).toBe( false );
		expect( q( '#g20' ).hidden ).toBe( false );
		q( '#q20' ).checked = true;
		q( '#q20' ).dispatchEvent( new Event( 'change', { bubbles: true } ) );
		expect( q( '#g10' ).hidden ).toBe( true );
		expect( q( '#g20' ).hidden ).toBe( false );
	} );

	it( 'takes First away from a service set to Not served, and gives it back to No first', () => {
		init( window );
		pick( 1, 'none' );
		const first = q( '[data-wc-desk-first][value="1"]' );
		expect( first.disabled ).toBe( true );
		expect( first.checked ).toBe( false );
		expect( q( '#nofirst' ).checked ).toBe( true );
		pick( 1, 'priority' );
		expect( first.disabled ).toBe( false );
	} );

	it( 'leaves No first alone when the service set aside was not First', () => {
		sync( q( '#desk' ) );
		pick( 2, 'none' );
		expect( q( '[data-wc-desk-first][value="1"]' ).checked ).toBe( true );
		expect( q( '#nofirst' ).checked ).toBe( false );
	} );

	it( 'says the desk must serve a service only when every shown service is Not served', () => {
		init( window );
		pick( 1, 'none' );
		pick( 2, 'none' );
		// Service 3 is still served, priority only.
		expect( q( '#none' ).hidden ).toBe( true );
		pick( 3, 'none' );
		expect( q( '#none' ).hidden ).toBe( false );
		pick( 3, 'priority' );
		expect( q( '#none' ).hidden ).toBe( true );
	} );

	it( 'counts only the services of the queues the desk calls from', () => {
		init( window );
		pick( 1, 'none' );
		pick( 2, 'none' );
		q( '#q10' ).checked = true;
		q( '#q10' ).dispatchEvent( new Event( 'change', { bubbles: true } ) );
		expect( q( '#none' ).hidden ).toBe( false );
		q( '#q20' ).checked = true;
		q( '#q20' ).dispatchEvent( new Event( 'change', { bubbles: true } ) );
		expect( q( '#none' ).hidden ).toBe( true );
	} );

	it( 'warns about the call order only with a First and no Desk\'s service block', () => {
		init( window );
		expect( q( '#warn' ).hidden ).toBe( true );
		document.body.innerHTML = page( '0' );
		sync( q( '#desk' ) );
		expect( q( '#warn' ).hidden ).toBe( false );
		q( '#nofirst' ).checked = true;
		sync( q( '#desk' ) );
		expect( q( '#warn' ).hidden ).toBe( true );
	} );

	it( 'ignores a change outside a desk card', () => {
		init( window );
		document.body.insertAdjacentHTML( 'beforeend', '<input id="other" type="checkbox">' );
		q( '#g10' ).hidden = true;
		q( '#other' ).dispatchEvent( new Event( 'change', { bubbles: true } ) );
		expect( q( '#g10' ).hidden ).toBe( true );
	} );

	it( 'keeps the reason and the warning hidden on a card with no service and no list', () => {
		document.body.innerHTML = '<article data-wc-desk id="empty"><p data-wc-desk-none id="r"></p><div data-wc-desk-block-warning id="w"></div></article>';
		sync( q( '#empty' ) );
		expect( q( '#r' ).hidden ).toBe( true );
		expect( q( '#w' ).hidden ).toBe( true );
	} );

	it( 'shows no warning while no First mark is chosen at all', () => {
		document.body.innerHTML = page( '0' );
		document.querySelectorAll( '[data-wc-desk-first]' ).forEach( ( radio ) => {
			radio.checked = false;
		} );
		sync( q( '#desk' ) );
		expect( q( '#warn' ).hidden ).toBe( true );
	} );

	it( 'ignores a change event that has no element behind it', () => {
		init( window );
		const errors = vi.fn();
		window.addEventListener( 'error', errors );
		document.dispatchEvent( new Event( 'change' ) );
		window.removeEventListener( 'error', errors );
		expect( errors ).not.toHaveBeenCalled();
	} );

	it( 'keeps a card with nothing to sync quiet', () => {
		document.body.innerHTML = '<article data-wc-desk id="bare"></article>';
		expect( () => sync( q( '#bare' ) ) ).not.toThrow();
	} );
} );

describe( 'the browser boot', () => {
	const file = resolve( process.cwd(), 'assets/js/admin-desks.js' );
	const run = () => runInThisContext( readFileSync( file, 'utf8' ), { filename: file } );

	beforeEach( () => {
		document.body.innerHTML = page( '0' );
	} );

	afterEach( () => {
		vi.restoreAllMocks();
	} );

	it( 'syncs the cards at once when the page is parsed', () => {
		run();
		expect( q( '#warn' ).hidden ).toBe( false );
	} );

	it( 'waits for the page to be parsed while it is still loading', () => {
		vi.spyOn( document, 'readyState', 'get' ).mockReturnValue( 'loading' );
		run();
		expect( q( '#warn' ).hidden ).toBe( true );
		document.dispatchEvent( new Event( 'DOMContentLoaded' ) );
		expect( q( '#warn' ).hidden ).toBe( false );
	} );
} );
