/**
 * A ticket code that fits its box (#759): `WaitCast.fit`.
 *
 * A day's number has no ceiling, so a code grows past three digits, and a
 * code with its sector (`RH 1000`) or a service prefix (`PC1006`) is wider
 * still. A code keeps its size wherever it fits; where it would overflow,
 * this shrinks it to the box's width, on one line.
 *
 * The stylesheet sizes a code as `calc( <size> * var( --wc-fit, 1 ) )` and
 * bounds it with `max-width: 100%`, so the code's box is the space it may
 * take and its scroll width the space it needs; this writes their ratio
 * into `--wc-fit` only when the code needs more than it has.
 *
 * - `one( el )`: fit one code now; returns the scale, 1 when it fits;
 * - `watch( root, selector, win )`: fit every match now, and again on the
 *   next frame after the content, a class, the window's size or a web font
 *   changes; returns a function that stops watching.
 */
( function ( root ) {
	'use strict';

	/**
	 * The variable the stylesheet multiplies a code's size by.
	 */
	var VAR = '--wc-fit';

	/**
	 * Fit one code to its box.
	 *
	 * @param {Element} el The code.
	 * @return {number} The scale written, 1 when none was needed.
	 */
	function one( el ) {
		el.style.removeProperty( VAR );
		var room = el.clientWidth;
		var need = el.scrollWidth;
		// A hidden code measures nothing; it is fitted again once shown.
		if ( ! room || need <= room + 1 ) {
			return 1;
		}
		var scale = Math.floor( ( room / need ) * 1000 ) / 1000;
		el.style.setProperty( VAR, String( scale ) );
		return scale;
	}

	/**
	 * Fit every code under a root, now and whenever the screen changes.
	 *
	 * @param {Element} scope    Where the codes are.
	 * @param {string}  selector The codes.
	 * @param {Window}  win      The window.
	 * @return {Function} Stops watching.
	 */
	function watch( scope, selector, win ) {
		var pending = false;
		var all = function () {
			pending = false;
			scope.querySelectorAll( selector ).forEach( one );
		};
		// Many changes in one frame fit once, after they are all made.
		var soon = function () {
			if ( pending ) {
				return;
			}
			pending = true;
			( win.requestAnimationFrame || function ( fn ) {
				return win.setTimeout( fn, 16 );
			} ).call( win, all );
		};
		all();
		var observer = null;
		if ( win.MutationObserver ) {
			// A `style` write of our own is not watched, so fitting never
			// starts itself again.
			observer = new win.MutationObserver( soon );
			observer.observe( scope, { childList: true, subtree: true, characterData: true, attributes: true, attributeFilter: [ 'class', 'hidden' ] } );
		}
		var sized = 'function' === typeof win.addEventListener;
		if ( sized ) {
			win.addEventListener( 'resize', soon );
		}
		var fonts = win.document && win.document.fonts;
		if ( fonts && fonts.addEventListener ) {
			fonts.addEventListener( 'loadingdone', soon );
		}
		return function () {
			if ( observer ) {
				observer.disconnect();
			}
			if ( sized ) {
				win.removeEventListener( 'resize', soon );
			}
			if ( fonts && fonts.removeEventListener ) {
				fonts.removeEventListener( 'loadingdone', soon );
			}
		};
	}

	var api = {
		VAR: VAR,
		one: one,
		watch: watch,
	};

	if ( typeof module === 'object' && module.exports ) {
		module.exports = api;
		return;
	}

	root.WaitCast = root.WaitCast || {};
	root.WaitCast.fit = api;
}( typeof window !== 'undefined' ? window : this ) );
