/**
 * The bytes a receipt printer prints a ticket from (#599), in ESC/POS.
 *
 * `window.WaitCast.escpos` builds the paper and nothing else: which printer
 * the bytes reach, and how, is the issuer's printer panel's business. Every
 * builder is pure, so the tests read the bytes themselves.
 *
 * A ticket prints the location's paper header, the date and time, the
 * priority level as text, the code in large type, the sector, where it is
 * and the service, the follow QR with a line about it, a line about the panel,
 * then cuts. Never a name, never the wait: both would be stale or private on
 * a paper that stays in a pocket. A test print is the same paper with a code
 * made from the clock, a QR that opens nothing, and a banner at the top and
 * the bottom; it creates no ticket.
 *
 * Text goes out in code page 860 (Portuguese) or 850 (Latin-1), the one the
 * issuer's settings name: both hold every accented letter the language uses,
 * and a printer has at least one of them. `ascii` drops the accents instead.
 * A character the code page cannot draw loses its accent, or prints as `?`.
 *
 * A printer brand (#610) may wrap the paper in commands only its printers
 * take ({@see BRANDS}); every other brand prints plain ESC/POS.
 */
( function ( root ) {
	'use strict';

	var format = 'undefined' !== typeof module && module.exports ? require( './format.js' ).format : root.WaitCast.format;

	var ESC = 0x1b;
	var GS = 0x1d;
	var LF = 0x0a;

	// Characters per line in the printer's standard font, by paper width.
	var COLUMNS = { 80: 48, 58: 32 };

	// The dots a line holds, by its characters: the standard font is 12
	// dots wide (42 columns are a 512-dot head).
	var DOTS = { 48: 576, 42: 512, 32: 384 };

	// Rows per raster command: a few KB at most, under the smallest buffers.
	var BAND = 64;

	// The QR's module, in dots, by the size the issuer chose (#719): no
	// smaller than 4, because a thermal print bleeds and a phone then
	// misreads a 3-dot module.
	var QR_SIZES = { large: 6, medium: 5, small: 4 };

	// The size a paper prints at when the issuer names none: what each paper
	// printed before the size could be chosen (`Printing::QR_SIZE_DEFAULTS`).
	var QR_SIZE_DEFAULTS = { 80: 'large', 58: 'medium' };

	// What a brand's paper sends before its first command and after its
	// last (#610), by the brand's id in the issuer's settings. A Bematech
	// leaves the factory in its own ESC/Bema mode, whose bold, size and cut
	// differ: GS F9h SP 1 selects ESC/POS until GS F9h 1Fh 1 returns to the
	// mode before (MP-4200 TH programmer's manual, p. 88).
	var BRANDS = {
		bematech: { start: [ GS, 0xf9, 0x20, 0x31 ], end: [ GS, 0xf9, 0x1f, 0x31 ] },
	};

	// What the test print's QR holds, repeated: plain words, no link. In mixed
	// case, so `qrcodegen` encodes it in byte mode as it does a follow address
	// (lower case, `/`, `#`): all capitals would take the denser alphanumeric
	// mode and print a smaller QR than a real ticket's (#719).
	var TEST_QR = 'Teste de impressao - senha invalida';

	// ESC t n: the code page's number in the ESC/POS table.
	var CODE_PAGES = { cp860: 3, cp850: 2 };

	// Each code page's upper half, from 0x80, as the characters it draws.
	var TABLES = {
		cp860: 'ÇüéâãàÁçêÊèÍÔìÃÂÉÀÈôõòÚùÌÕÜ¢£Ù₧ÓáíóúñÑªº¿Ò¬½¼¡«»',
		cp850: 'ÇüéâäàåçêëèïîìÄÅÉæÆôöòûùÿÖÜø£Ø×ƒáíóúñÑªº¿®¬½¼¡«»░▒▓│┤ÁÂÀ©╣║╗╝¢¥┐└┴┬├─┼ãÃ╚╔╩╦╠═╬¤ðÐÊËÈıÍÎÏ┘┌█▄¦Ì▀ÓßÔÒõÕµþÞÚÛÙýÝ¯´\u00ad±‗¾¶§÷¸°¨·¹³²■\u00a0',
	};

	/**
	 * A code page's upper half, or '' for one this file does not know.
	 *
	 * @param {string} codepage The code page's name.
	 * @return {string} The characters, from 0x80.
	 */
	function table( codepage ) {
		return Object.prototype.hasOwnProperty.call( TABLES, codepage ) ? TABLES[ codepage ] : '';
	}

	/**
	 * The bytes of a text in a code page.
	 *
	 * @param {string} text     The text.
	 * @param {string} codepage `cp860`, `cp850` or `ascii`.
	 * @return {number[]} The bytes.
	 */
	function encode( text, codepage ) {
		var bytes = [];
		var chars = Array.from( String( text ) );
		for ( var i = 0; i < chars.length; i++ ) {
			var ch = chars[ i ];
			var code = ch.codePointAt( 0 );
			if ( code < 0x20 || 0x7f === code ) {
				continue;
			}
			if ( code < 0x7f ) {
				bytes.push( code );
				continue;
			}
			var at = table( codepage ).indexOf( ch );
			if ( -1 !== at ) {
				bytes.push( 0x80 + at );
				continue;
			}
			var bare = ch.normalize( 'NFD' ).replace( /[\u0300-\u036f]/g, '' );
			bytes.push( 1 === bare.length && bare.charCodeAt( 0 ) < 0x7f ? bare.charCodeAt( 0 ) : 0x3f );
		}
		return bytes;
	}

	/**
	 * A text cut into lines of a width, at spaces where it can.
	 *
	 * @param {string} text  The text.
	 * @param {number} width The characters a line holds.
	 * @return {string[]} The lines; none for an empty text.
	 */
	function wrap( text, width ) {
		var words = String( text ).trim().split( /\s+/ ).filter( Boolean );
		var lines = [];
		var line = '';
		words.forEach( function ( word ) {
			var chars = Array.from( word );
			while ( chars.length > width ) {
				if ( line ) {
					lines.push( line );
					line = '';
				}
				lines.push( chars.splice( 0, width ).join( '' ) );
			}
			word = chars.join( '' );
			if ( ! word ) {
				return;
			}
			if ( ! line ) {
				line = word;
			} else if ( Array.from( line ).length + 1 + chars.length <= width ) {
				line += ' ' + word;
			} else {
				lines.push( line );
				line = word;
			}
		} );
		if ( line ) {
			lines.push( line );
		}
		return lines;
	}

	/**
	 * A QR's matrix, from `qrcodegen` at error correction M, the printer
	 * command's level.
	 *
	 * @param {string} value The text.
	 * @param {Object} lib   The `qrcodegen` namespace.
	 * @return {?boolean[][]} The rows of dark modules, or null when it cannot be drawn.
	 */
	function matrix( value, lib ) {
		if ( ! lib || ! lib.QrCode ) {
			return null;
		}
		var qr;
		try {
			qr = lib.QrCode.encodeText( String( value ), lib.QrCode.Ecc.MEDIUM );
		} catch {
			return null;
		}
		var rows = [];
		for ( var y = 0; y < qr.size; y++ ) {
			var row = [];
			for ( var x = 0; x < qr.size; x++ ) {
				row.push( qr.getModule( x, y ) );
			}
			rows.push( row );
		}
		return rows;
	}

	/**
	 * The raster commands (`GS v 0`, normal density) of a matrix, each
	 * module a square of dots, in bands of {@link BAND} rows.
	 *
	 * @param {boolean[][]} rows   The matrix.
	 * @param {number}      module The dots a module takes.
	 * @return {number[]} The bytes.
	 */
	function raster( rows, module ) {
		var size = rows.length * module;
		var across = Math.ceil( size / 8 );
		var lines = rows.map( function ( row ) {
			var line = new Array( across ).fill( 0 );
			for ( var dot = 0; dot < size; dot++ ) {
				if ( row[ Math.floor( dot / module ) ] ) {
					line[ dot >> 3 ] |= 0x80 >> ( dot & 7 );
				}
			}
			return line;
		} );
		var bytes = [];
		for ( var top = 0; top < size; top += BAND ) {
			var height = Math.min( BAND, size - top );
			bytes.push( GS, 0x76, 0x30, 0x00, across & 0xff, across >> 8, height & 0xff, height >> 8 );
			for ( var y = top; y < top + height; y++ ) {
				bytes.push.apply( bytes, lines[ Math.floor( y / module ) ] );
			}
		}
		return bytes;
	}

	/**
	 * A paper being written: commands and text, in order.
	 *
	 * @param {Object}  options           The paper.
	 * @param {number}  options.width     80 or 58 (mm).
	 * @param {string}  options.codepage  `cp860`, `cp850` or `ascii`.
	 * @param {?number} options.number    The code page's number for `ESC t`, or null for Epson's.
	 * @param {number}  options.columns   48, 42 or 32; anything else takes the paper's.
	 * @param {string}  options.qr        `image` (the default) or `printer`.
	 * @param {string}  options.qrSize    `large`, `medium` or `small`; anything else takes the paper's.
	 * @param {Object}  options.qrcodegen The encoder; the page's `qrcodegen` when absent.
	 * @param {string}  options.profile   The printer's brand, for the commands only it takes.
	 * @return {Object} The writer.
	 */
	function paper( options ) {
		var width = 58 === options.width ? 58 : 80;
		var codepage = 'ascii' === options.codepage || table( options.codepage ) ? options.codepage : 'cp860';
		var columns = DOTS[ options.columns ] ? options.columns : COLUMNS[ width ];
		var number = savedNumber( options, codepage );
		var image = 'printer' !== options.qr;
		var qrDots = QR_SIZES[ Object.prototype.hasOwnProperty.call( QR_SIZES, options.qrSize ) ? options.qrSize : QR_SIZE_DEFAULTS[ width ] ];
		var lib = options.qrcodegen || root.qrcodegen;
		var brand = Object.prototype.hasOwnProperty.call( BRANDS, options.profile ) ? BRANDS[ options.profile ] : null;
		var bytes = ( brand ? brand.start : [] ).concat( [ ESC, 0x40 ] );
		if ( 'ascii' !== codepage ) {
			bytes.push( ESC, 0x74, number );
		}
		var writer = {
			columns: columns,
			align: function ( where ) {
				bytes.push( ESC, 0x61, { left: 0, center: 1, right: 2 }[ where ] || 0 );
				return writer;
			},
			bold: function ( on ) {
				bytes.push( ESC, 0x45, on ? 1 : 0 );
				return writer;
			},
			// GS ! n: the width and the height multipliers, 1 to 8.
			size: function ( times ) {
				var n = Math.max( 1, Math.min( 8, times ) ) - 1;
				bytes.push( GS, 0x21, ( n << 4 ) | n );
				return writer;
			},
			// Lines of text, wrapped to what the paper holds at a size.
			text: function ( value, times ) {
				wrap( value, Math.floor( columns / ( times || 1 ) ) ).forEach( function ( line ) {
					bytes.push.apply( bytes, encode( line, codepage ) );
					bytes.push( LF );
				} );
				return writer;
			},
			feed: function ( lines ) {
				bytes.push( ESC, 0x64, lines );
				return writer;
			},
			// A QR as an image, at the chosen size's module or as large as
			// the line leaves room for; or, when it cannot be drawn or the
			// printer draws it (GS ( k), model 2, error correction M.
			qr: function ( value ) {
				var rows = image ? matrix( value, lib ) : null;
				// The largest QR (177 modules) still takes 2 dots on 384.
				if ( rows ) {
					bytes.push.apply( bytes, raster( rows, Math.min( qrDots, Math.floor( DOTS[ columns ] / rows.length ) ) ) );
					bytes.push( LF );
					return writer;
				}
				var data = encode( value, 'ascii' );
				var length = data.length + 3;
				bytes.push( GS, 0x28, 0x6b, 0x04, 0x00, 0x31, 0x41, 0x32, 0x00 );
				bytes.push( GS, 0x28, 0x6b, 0x03, 0x00, 0x31, 0x43, qrDots );
				bytes.push( GS, 0x28, 0x6b, 0x03, 0x00, 0x31, 0x45, 0x31 );
				bytes.push( GS, 0x28, 0x6b, length & 0xff, length >> 8, 0x31, 0x50, 0x30 );
				bytes.push.apply( bytes, data );
				bytes.push( GS, 0x28, 0x6b, 0x03, 0x00, 0x31, 0x51, 0x30 );
				bytes.push( LF );
				return writer;
			},
			// Feed past the cutter, then a partial cut (GS V 66).
			cut: function () {
				bytes.push( GS, 0x56, 0x42, 0x03 );
				return writer;
			},
			// Bytes as they are, for a paper that writes its own commands.
			raw: function ( values ) {
				bytes.push.apply( bytes, values );
				return writer;
			},
			bytes: function () {
				return Uint8Array.from( brand ? bytes.concat( brand.end ) : bytes );
			},
		};
		return writer;
	}

	/**
	 * The size the code prints at: three times, or twice when it would not
	 * fit the paper's line.
	 *
	 * @param {string} code    The code.
	 * @param {number} columns The characters a line holds.
	 * @return {number} The multiplier.
	 */
	function codeSize( code, columns ) {
		return Array.from( String( code ) ).length * 3 <= columns ? 3 : 2;
	}

	/**
	 * The body every paper shares, between the header and the cut.
	 *
	 * @param {Object} out    The writer.
	 * @param {Object} ticket What it prints.
	 * @param {string} qr     What the QR holds.
	 */
	function body( out, ticket, qr ) {
		out.align( 'center' ).bold( true );
		( ticket.header || [] ).forEach( function ( line ) {
			out.text( line );
		} );
		out.bold( false );
		if ( ticket.when ) {
			out.text( ticket.when );
		}
		out.feed( 1 );
		if ( ticket.level ) {
			out.text( ticket.level );
		}
		var times = codeSize( ticket.code, out.columns );
		out.bold( true ).size( times ).text( ticket.code, times ).size( 1 ).bold( false );
		[ ticket.sector, ticket.place, ticket.service ].forEach( function ( line ) {
			if ( line ) {
				out.text( line );
			}
		} );
		// The line about the QR code only under one, then where the panel is (#721).
		if ( qr ) {
			out.feed( 1 ).qr( qr );
			if ( ticket.followNote ) {
				out.text( ticket.followNote );
			}
		}
		if ( ticket.panelNote ) {
			out.text( ticket.panelNote );
		}
	}

	/**
	 * The paper of a ticket.
	 *
	 * @param {Object}   ticket         What it prints.
	 * @param {string[]} ticket.header  The paper header's lines.
	 * @param {string}   ticket.when    The date and time, already written.
	 * @param {string}   ticket.level   The priority level, or ''.
	 * @param {string}   ticket.code    The code, as the issuer shows it.
	 * @param {string}   ticket.sector  The sector, or ''.
	 * @param {string}   ticket.place   Where it is, or ''.
	 * @param {string}   ticket.service The service.
	 * @param {string}   ticket.follow  The follow address, or '' for no QR.
	 * @param {string}   ticket.followNote The line about the QR, printed only under one.
	 * @param {string}   ticket.panelNote  The line about the panel.
	 * @param {Object}   options        The paper ({ width, codepage }).
	 * @return {Uint8Array} The bytes.
	 */
	function ticketPaper( ticket, options ) {
		var out = paper( options || {} );
		body( out, ticket, ticket.follow );
		return out.feed( 3 ).cut().bytes();
	}

	/**
	 * The code a test print shows: the prefix of a real ticket, then the
	 * last digit of the hour and the minutes (14:32 → 432).
	 *
	 * @param {string} prefix The prefix, as the issuer shows it.
	 * @param {number} hour   The hour on the site's clock, 0 to 23.
	 * @param {number} minute The minute, 0 to 59.
	 * @return {string} The code.
	 */
	function testCode( prefix, hour, minute ) {
		return String( prefix || '' ) + ( hour % 10 ) + ( minute < 10 ? '0' : '' ) + minute;
	}

	/**
	 * What a test print's QR holds: the fixed text, repeated to the length
	 * of a follow address, so it prints at a real ticket's size and density.
	 *
	 * @param {number} length The characters of a follow address.
	 * @return {string} The text; one whole copy at least.
	 */
	function testQr( length ) {
		var text = TEST_QR;
		while ( text.length < length ) {
			text += ' ' + TEST_QR;
		}
		return text.slice( 0, Math.max( TEST_QR.length, length ) );
	}

	/**
	 * The paper of a test print: a ticket's, between two banners.
	 *
	 * @param {Object}   test        What it prints: a ticket's fields, without `follow`.
	 * @param {string[]} test.banner The banner's lines.
	 * @param {number}   test.length The characters of a follow address.
	 * @param {Object}   options     The paper ({ width, codepage }).
	 * @return {Uint8Array} The bytes.
	 */
	function testPaper( test, options ) {
		var out = paper( options || {} );
		function banner() {
			out.align( 'center' ).bold( true );
			( test.banner || [] ).forEach( function ( line ) {
				out.text( line );
			} );
			out.bold( false ).feed( 1 );
		}
		banner();
		body( out, test, testQr( test.length || 0 ) );
		out.feed( 1 );
		banner();
		return out.feed( 2 ).cut().bytes();
	}

	/**
	 * The tables a table test prints (#610): 0 to 19, every number the
	 * makers' manuals give a Western table.
	 */
	var TABLE_COUNT = 20;

	/**
	 * What each line of a table test prints after its number: the
	 * accents Portuguese uses, capital and small.
	 */
	var TABLES_SAMPLE = 'ÁÉÍÓÚ ÂÊÔ ÃÕ Ç áéíóú ãõ ç';

	/**
	 * The table number a paper selects now: the issuer's own, or the usual
	 * one for its code page, as `paper()` decides it.
	 *
	 * @param {Object} options  The paper's options.
	 * @param {string} codepage `cp860` or `cp850` (`ascii` selects none).
	 * @return {number} The number.
	 */
	function savedNumber( options, codepage ) {
		return Number.isInteger( options.number ) && options.number >= 0 && options.number <= 255 ? options.number : CODE_PAGES[ codepage ];
	}

	/**
	 * The paper of a table test (#610): the accents encoded in the issuer's
	 * code page, once under each table, so the line that prints them right
	 * names the printer's number for that page. Each line selects table 0
	 * before its own, so a number the printer does not know repeats line 0
	 * and never looks right by chance. The words print without accents,
	 * which read the same on every table.
	 *
	 * @param {Object}   test        What it prints.
	 * @param {string}   test.title  The title.
	 * @param {string}   test.label  The location's name, from the paper's header.
	 * @param {string}   test.before What to do, above the lines.
	 * @param {string}   test.after  Where to type the number, below them.
	 * @param {string}   test.saved  The line naming what prints now: `%1$s` the
	 *                               table number, `%2$s` the brand. The line of
	 *                               that number is marked with `<`.
	 * @param {string}   test.brand  The issuer's brand, as the screen names it.
	 * @param {string}   test.when   The date and time.
	 * @param {Object}   options     The paper ({ width, codepage, number, columns, profile }).
	 * @return {Uint8Array} The bytes.
	 */
	function tablesPaper( test, options ) {
		var codepage = table( options && options.codepage ) ? options.codepage : 'cp860';
		var out = paper( Object.assign( {}, options, { codepage: 'ascii' } ) );
		var sample = encode( TABLES_SAMPLE, codepage );
		out.align( 'center' ).bold( true ).size( 2 ).text( test.title || '' ).size( 1 ).bold( false );
		out.text( [ test.label || '', codepage.toUpperCase() ].filter( Boolean ).join( ' - ' ) ).feed( 1 );
		var saved = savedNumber( options || {}, codepage );
		if ( test.saved ) {
			out.text( format( test.saved, [ String( saved ), test.brand || '-' ] ) ).feed( 1 );
		}
		out.text( test.before || '' ).text( '-'.repeat( out.columns ) ).align( 'left' );
		for ( var n = 0; n < TABLE_COUNT; n++ ) {
			out.raw( [ ESC, 0x74, 0, ESC, 0x74, n ] ).raw( encode( ( n < 10 ? ' ' : '' ) + n + '  ', 'ascii' ) ).raw( sample );
			out.raw( encode( n === saved ? ' <' : '', 'ascii' ) ).raw( [ LF ] );
		}
		out.raw( [ ESC, 0x74, 0 ] ).align( 'center' ).text( '-'.repeat( out.columns ) );
		out.text( test.after || '' ).feed( 1 ).text( test.when || '' );
		return out.feed( 2 ).cut().bytes();
	}

	var api = {
		encode: encode,
		wrap: wrap,
		ticket: ticketPaper,
		test: testPaper,
		tables: tablesPaper,
		TABLE_COUNT: TABLE_COUNT,
		TABLES_SAMPLE: TABLES_SAMPLE,
		testCode: testCode,
		testQr: testQr,
		matrix: matrix,
		COLUMNS: COLUMNS,
		DOTS: DOTS,
		BRANDS: BRANDS,
		TEST_QR: TEST_QR,
		QR_SIZES: QR_SIZES,
	};

	if ( typeof module === 'object' && module.exports ) {
		module.exports = api;
		return;
	}
	root.WaitCast = root.WaitCast || {};
	root.WaitCast.escpos = api;
}( typeof window !== 'undefined' ? window : this ) );
