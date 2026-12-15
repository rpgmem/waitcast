/**
 * The sheet of blank tickets (#498): open the print dialog once the page has
 * loaded, where the sheet is printed or saved as PDF.
 */
( function ( win ) {
	'use strict';

	win.addEventListener( 'load', function () {
		if ( 'function' === typeof win.print ) {
			win.print();
		}
	} );
}( window ) );
