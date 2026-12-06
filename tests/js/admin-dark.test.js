import { describe, it, expect, beforeEach } from 'vitest';
import { createRequire } from 'node:module';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import vm from 'node:vm';

const require = createRequire( import.meta.url );
const { apply } = require( '../../assets/js/admin-dark.js' );
const FILE = resolve( 'assets/js/admin-dark.js' );

/**
 * A media query that can change.
 *
 * @param {boolean} matches Whether the device prefers dark.
 */
function query( matches ) {
	const listeners = [];
	return {
		matches,
		addEventListener: ( type, fn ) => listeners.push( fn ),
		flip( value ) {
			this.matches = value;
			listeners.forEach( ( fn ) => fn() );
		},
		listeners,
	};
}

/**
 * Run the script as the browser does, its tag carrying a mode.
 *
 * @param {?string}  mode The tag's data-mode, or null for none.
 * @param {?Object}  mq   What matchMedia answers, or null for no matchMedia.
 */
function run( mode, mq ) {
	const script = document.createElement( 'script' );
	if ( null !== mode ) {
		script.setAttribute( 'data-mode', mode );
	}
	const context = vm.createContext( {
		document: { currentScript: script, documentElement: document.documentElement },
		window: mq ? { matchMedia: () => mq } : {},
	} );
	vm.runInContext( readFileSync( FILE, 'utf8' ), context, { filename: FILE } );
}

describe( 'admin-dark', () => {
	beforeEach( () => {
		document.documentElement.className = '';
	} );

	it( 'puts the class for on, whatever the device prefers', () => {
		expect( apply( document.documentElement, 'on', query( false ) ) ).toBe( true );
		expect( document.documentElement.classList.contains( 'wc-admin-dark' ) ).toBe( true );
	} );

	it( 'follows the device for auto, and stays light without a query', () => {
		expect( apply( document.documentElement, 'auto', query( true ) ) ).toBe( true );
		expect( apply( document.documentElement, 'auto', query( false ) ) ).toBe( false );
		expect( apply( document.documentElement, 'auto', null ) ).toBe( false );
		expect( document.documentElement.classList.contains( 'wc-admin-dark' ) ).toBe( false );
	} );

	it( 'takes the class away for off', () => {
		document.documentElement.classList.add( 'wc-admin-dark' );
		expect( apply( document.documentElement, 'off', query( true ) ) ).toBe( false );
		expect( document.documentElement.classList.contains( 'wc-admin-dark' ) ).toBe( false );
	} );

	it( 'reads the mode from its tag and, for auto, follows a change of the device', () => {
		const mq = query( false );
		run( 'auto', mq );
		expect( document.documentElement.classList.contains( 'wc-admin-dark' ) ).toBe( false );
		mq.flip( true );
		expect( document.documentElement.classList.contains( 'wc-admin-dark' ) ).toBe( true );
	} );

	it( 'listens to nothing for on, and does nothing without a mode', () => {
		const mq = query( false );
		run( 'on', mq );
		expect( document.documentElement.classList.contains( 'wc-admin-dark' ) ).toBe( true );
		expect( mq.listeners ).toHaveLength( 0 );

		document.documentElement.className = '';
		run( null, null );
		expect( document.documentElement.classList.contains( 'wc-admin-dark' ) ).toBe( false );
	} );
} );
