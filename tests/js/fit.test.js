import { describe, it, expect, afterEach, vi } from 'vitest';
import { createRequire } from 'node:module';

const require = createRequire( import.meta.url );
const { one, watch, VAR } = require( '../../assets/js/fit.js' );

/** A code whose box and content widths the test sets, as jsdom lays out nothing. */
function code( room, need, extra ) {
	const el = document.createElement( 'span' );
	el.className = 'code';
	el.textContent = 'RH 1006';
	Object.defineProperty( el, 'clientWidth', { configurable: true, get: () => ( typeof room === 'function' ? room() : room ) } );
	Object.defineProperty( el, 'scrollWidth', { configurable: true, get: () => ( typeof need === 'function' ? need() : need ) } );
	Object.assign( el, extra || {} );
	return el;
}

describe( 'fitting one code (#759)', () => {
	it( 'leaves a code that fits at its size', () => {
		const el = code( 300, 300 );
		expect( one( el ) ).toBe( 1 );
		expect( el.style.getPropertyValue( VAR ) ).toBe( '' );
	} );

	it( 'leaves a code a pixel over, which is rounding', () => {
		expect( one( code( 300, 301 ) ) ).toBe( 1 );
	} );

	it( 'shrinks a code that overflows to its box, never rounding up', () => {
		const el = code( 960, 1080 );
		expect( one( el ) ).toBe( 0.888 );
		expect( el.style.getPropertyValue( VAR ) ).toBe( '0.888' );
	} );

	it( 'measures again at full size, so a shorter code grows back', () => {
		let need = 1200;
		const el = code( 600, () => need );
		one( el );
		expect( el.style.getPropertyValue( VAR ) ).toBe( '0.5' );
		need = 500;
		expect( one( el ) ).toBe( 1 );
		expect( el.style.getPropertyValue( VAR ) ).toBe( '' );
	} );

	it( 'measures nothing in a hidden code', () => {
		const el = code( 0, 400 );
		expect( one( el ) ).toBe( 1 );
		expect( el.style.getPropertyValue( VAR ) ).toBe( '' );
	} );
} );

describe( 'fitting a box that wraps (#816)', () => {
	/**
	 * A site's name two lines tall, whose text needs `height * scale`
	 * pixels down at a scale and always fits across.
	 */
	function name( height, attr ) {
		const el = code( 300, 300 );
		if ( attr ) {
			el.setAttribute( 'data-wc-fit', 'lines' );
		}
		const scale = () => Number( el.style.getPropertyValue( VAR ) || 1 );
		Object.defineProperty( el, 'clientHeight', { configurable: true, get: () => 46 } );
		Object.defineProperty( el, 'scrollHeight', { configurable: true, get: () => height * scale() } );
		return el;
	}

	it( 'leaves a name that fits its two lines', () => {
		const el = name( 46, true );
		expect( one( el ) ).toBe( 1 );
		expect( el.style.getPropertyValue( VAR ) ).toBe( '' );
	} );

	it( 'shrinks a name that needs more lines to the largest scale that fits', () => {
		const el = name( 90, true );
		const scale = one( el );
		expect( 90 * scale ).toBeLessThanOrEqual( 47 );
		expect( scale ).toBeGreaterThan( 0.5 );
		expect( el.style.getPropertyValue( VAR ) ).toBe( String( scale ) );
	} );

	it( 'reads the height only of a box that may wrap', () => {
		expect( one( name( 90, false ) ) ).toBe( 1 );
	} );
} );

describe( 'watching a screen\'s codes (#759)', () => {
	afterEach( () => {
		document.body.innerHTML = '';
		vi.useRealTimers();
	} );

	/** A window whose frame the test runs. */
	function frames() {
		const queued = [];
		const fonts = new EventTarget();
		const win = {
			MutationObserver: window.MutationObserver,
			document: { fonts },
			listeners: {},
			requestAnimationFrame: ( fn ) => queued.push( fn ),
			addEventListener: vi.fn( ( type, fn ) => {
				win.listeners[ type ] = fn;
			} ),
			removeEventListener: vi.fn(),
		};
		return { win, fonts, run: () => queued.splice( 0 ).forEach( ( fn ) => fn() ), queued };
	}

	it( 'fits every match now, and again once per frame after the screen changes', async () => {
		const scope = document.createElement( 'div' );
		document.body.append( scope );
		let need = 400;
		const el = code( 300, () => need );
		scope.append( el, code( 300, 900, { className: 'other' } ) );
		const { win, run, queued } = frames();
		const stop = watch( scope, '.code', win );
		expect( el.style.getPropertyValue( VAR ) ).toBe( '0.75' );
		expect( scope.querySelector( '.other' ).style.getPropertyValue( VAR ) ).toBe( '' );

		need = 600;
		el.textContent = 'RH P1006';
		el.className = 'code is-x';
		await Promise.resolve();
		expect( queued.length ).toBe( 1 );
		run();
		expect( el.style.getPropertyValue( VAR ) ).toBe( '0.5' );

		// Its own write does not start it again.
		await Promise.resolve();
		expect( queued.length ).toBe( 0 );
		stop();
	} );

	it( 'fits again when the window is resized or a font loads, and stops when told', () => {
		const scope = document.createElement( 'div' );
		let need = 300;
		scope.append( code( 300, () => need ) );
		const { win, fonts, run, queued } = frames();
		const stop = watch( scope, '.code', win );
		need = 600;
		win.listeners.resize();
		win.listeners.resize();
		expect( queued.length ).toBe( 1 );
		run();
		expect( scope.firstChild.style.getPropertyValue( VAR ) ).toBe( '0.5' );
		need = 900;
		fonts.dispatchEvent( new Event( 'loadingdone' ) );
		run();
		expect( scope.firstChild.style.getPropertyValue( VAR ) ).toBe( '0.333' );
		stop();
		expect( win.removeEventListener ).toHaveBeenCalledWith( 'resize', win.listeners.resize );
		fonts.dispatchEvent( new Event( 'loadingdone' ) );
		expect( queued.length ).toBe( 0 );
	} );

	it( 'leaves text written outside a code, such as a clock, unheard (#759)', async () => {
		const scope = document.createElement( 'div' );
		const clock = document.createElement( 'time' );
		clock.textContent = '10:00';
		let need = 300;
		const el = code( 300, () => need );
		scope.append( clock, el );
		const { win, run, queued } = frames();
		const stop = watch( scope, '.code', win );

		clock.textContent = '10:01';
		clock.firstChild.data = '10:02';
		await Promise.resolve();
		expect( queued.length ).toBe( 0 );

		// Text inside a code is heard, written either way.
		need = 600;
		el.firstChild.data = 'RH P1006';
		await Promise.resolve();
		expect( queued.length ).toBe( 1 );
		run();
		expect( el.style.getPropertyValue( VAR ) ).toBe( '0.5' );
		need = 900;
		el.textContent = 'ADMN P1006';
		await Promise.resolve();
		run();
		expect( el.style.getPropertyValue( VAR ) ).toBe( '0.333' );

		// An element added elsewhere may move a box, so it is heard.
		const row = document.createElement( 'div' );
		scope.append( row );
		await Promise.resolve();
		expect( queued.length ).toBe( 1 );
		run();
		// And so is one removed.
		row.remove();
		await Promise.resolve();
		expect( queued.length ).toBe( 1 );
		stop();
	} );

	it( 'stops hearing the screen once stopped', async () => {
		const scope = document.createElement( 'div' );
		scope.append( code( 300, 300 ) );
		const { win, queued } = frames();
		watch( scope, '.code', win )();
		scope.firstChild.className = 'code is-calling';
		await Promise.resolve();
		expect( queued.length ).toBe( 0 );
	} );

	it( 'falls back to a timer without frames, and to nothing without listeners', () => {
		vi.useFakeTimers();
		const scope = document.createElement( 'div' );
		let need = 300;
		scope.append( code( 300, () => need ) );
		const win = { setTimeout: ( fn, ms ) => setTimeout( fn, ms ), MutationObserver: window.MutationObserver };
		const stop = watch( scope, '.code', win );
		need = 600;
		scope.firstChild.className = 'code is-calling';
		return Promise.resolve().then( () => {
			vi.advanceTimersByTime( 16 );
			expect( scope.firstChild.style.getPropertyValue( VAR ) ).toBe( '0.5' );
			stop();
		} );
	} );
} );
