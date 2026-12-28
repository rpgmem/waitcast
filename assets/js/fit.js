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
 * A box that may wrap (`data-wc-fit="lines"`, such as the site's name
 * beside the panel's logo, #816) is bounded by its height too: it takes
 * its lines first and shrinks only when its text needs more of them.
 *
 * - `one( el )`: fit one code now; returns the scale, 1 when it fits;
 * - `watch( root, selector, win )`: fit every match now, and again on the
 *   next frame after a code's text, a class, the structure, the window's
 *   size or a web font changes; returns a function that stops watching.
 */
( function ( root ) {
	'use strict';

	/**
	 * The variable the stylesheet multiplies a code's size by.
	 */
	var VAR = '--wc-fit';

	/**
	 * Write a scale, the one place this file sets a style.
	 *
	 * @param {Element} el    The box.
	 * @param {number}  scale The scale.
	 * @return {number} The scale.
	 */
	function put( el, scale ) {
		el.style.setProperty( VAR, String( scale ) );
		return scale;
	}

	/**
	 * Fit one code to its box.
	 *
	 * @param {Element} el The code.
	 * @return {number} The scale written, 1 when none was needed.
	 */
	function one( el ) {
		el.style.removeProperty( VAR );
		var room = el.clientWidth;
		// A hidden code measures nothing; it is fitted again once shown.
		if ( ! room ) {
			return 1;
		}
		if ( 'lines' === el.getAttribute( 'data-wc-fit' ) ) {
			return lines( el );
		}
		var need = el.scrollWidth;
		if ( need <= room + 1 ) {
			return 1;
		}
		return put( el, Math.floor( ( room / need ) * 1000 ) / 1000 );
	}

	/**
	 * Whether a box's text runs past it, across or down.
	 *
	 * @param {Element} el The box.
	 * @return {boolean} Whether it overflows.
	 */
	function over( el ) {
		return el.scrollWidth > el.clientWidth + 1 || el.scrollHeight > el.clientHeight + 1;
	}

	/**
	 * Fit a box that wraps: smaller text takes more words a line, so the
	 * scale is not a ratio of two sizes but the largest that fits, found by
	 * halving the range a few times.
	 *
	 * @param {Element} el The box.
	 * @return {number} The scale written, 1 when none was needed.
	 */
	function lines( el ) {
		if ( ! over( el ) ) {
			return 1;
		}
		var low = 0.2;
		var high = 1;
		for ( var step = 0; step < 8; step++ ) {
			var mid = ( low + high ) / 2;
			put( el, mid );
			if ( over( el ) ) {
				high = mid;
			} else {
				low = mid;
			}
		}
		return put( el, Math.floor( low * 1000 ) / 1000 );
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
		/**
		 * Whether a change can move a code: a class or `hidden` anywhere, an
		 * element added or removed, or text inside a code. Text written
		 * elsewhere, a clock's every tick, changes no code's box.
		 *
		 * @param {MutationRecord} record The change.
		 * @return {boolean} Whether to fit again.
		 */
		var moves = function ( record ) {
			if ( 'attributes' === record.type ) {
				return true;
			}
			var element = function ( node ) {
				return 1 === node.nodeType;
			};
			if ( Array.prototype.some.call( record.addedNodes || [], element ) || Array.prototype.some.call( record.removedNodes || [], element ) ) {
				return true;
			}
			var at = 1 === record.target.nodeType ? record.target : record.target.parentNode;
			return !! ( at && at.closest && at.closest( selector ) );
		};
		all();
		var observer = null;
		if ( win.MutationObserver ) {
			// A `style` write of our own is not watched, so fitting never
			// starts itself again.
			observer = new win.MutationObserver( function ( records ) {
				if ( records.some( moves ) ) {
					soon();
				}
			} );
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
