import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest';
import { readFileSync } from 'node:fs';
import { runInThisContext } from 'node:vm';
import { resolve } from 'node:path';

// The sheet of blank tickets (#498) only runs for its effects, so it is run
// under its real file name for V8 to attribute its coverage.
const file = resolve( process.cwd(), 'assets/js/manual-sheet.js' );

describe( 'the sheet of blank tickets', () => {
	let listeners;

	beforeEach( () => {
		listeners = [];
		const add = window.addEventListener.bind( window );
		vi.spyOn( window, 'addEventListener' ).mockImplementation( ( name, fn, options ) => {
			listeners.push( [ name, fn ] );
			add( name, fn, options );
		} );
		runInThisContext( readFileSync( file, 'utf8' ), { filename: file } );
	} );

	afterEach( () => {
		listeners.forEach( ( [ name, fn ] ) => window.removeEventListener( name, fn ) );
		vi.restoreAllMocks();
		vi.unstubAllGlobals();
	} );

	it( 'opens the print dialog once the page has loaded, and not before', () => {
		const print = vi.fn();
		vi.stubGlobal( 'print', print );
		expect( print ).not.toHaveBeenCalled();
		window.dispatchEvent( new Event( 'load' ) );
		expect( print ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'does nothing on a browser without a print dialog', () => {
		vi.stubGlobal( 'print', undefined );
		expect( () => listeners.find( ( [ name ] ) => 'load' === name )[ 1 ]() ).not.toThrow();
	} );
} );
