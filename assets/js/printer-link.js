/**
 * The way from the issuer's tablet to its receipt printer (#599): Web USB or
 * Web Bluetooth, whichever the issuer's printer panel asks for.
 *
 * It knows no printer by name. Over USB it asks the browser for any device
 * of the printer class (7) and writes to the first bulk OUT endpoint it
 * finds; over Bluetooth it asks for any device and looks for a writable
 * characteristic in the services receipt printers are sold with
 * ({@see SERVICES}), writing in pieces of {@see CHUNK} bytes, the most one
 * packet carries without a larger MTU. What it writes is `WaitCast.escpos`'s
 * bytes; this file never builds a paper.
 *
 * The browser asks the person to pick the printer once, on a tap
 * (`connect()`); after a reload `restore()` reopens one already allowed,
 * without a tap, where the browser lists those (`getDevices()`, always for
 * USB, behind a flag for Bluetooth in Chrome today). A printer that goes
 * away calls the `lost` listener, and a USB printer plugged in again is
 * reopened by itself.
 *
 * `paper()` asks the printer for its paper (DLE EOT 4) and waits
 * {@see STATUS_WAIT} ms. A printer that never answers is not asked again,
 * so a read left pending can never pile up; an answer out of shape reads as
 * unknown.
 */
( function ( root ) {
	'use strict';

	// The USB class of a printer.
	var PRINTER_CLASS = 7;

	// The Bluetooth LE services receipt printers expose, most common first:
	// the 0x18F0 printer service, two vendors' serial-over-LE services, the
	// ISSC (Microchip) transparent UART, Nordic's UART, and the generic
	// 0xFF00 / 0xFFE0 / 0xFFF0 ranges many cheap modules use.
	var SERVICES = [
		0x18f0,
		'e7810a71-73ae-499d-8c15-faa9aef0c3f2',
		'49535343-fe7d-4ae5-8fa9-9fafd205e455',
		'6e400001-b5a3-f393-e0a9-e50e24dcca9e',
		0xff00,
		0xffe0,
		0xfff0,
	];

	// Bytes per Bluetooth write: a default MTU of 23 leaves 20 for data.
	var CHUNK = 20;

	// How long a status answer or a reconnection is waited for, in ms.
	var STATUS_WAIT = 1500;
	var CONNECT_WAIT = 10000;

	// DLE EOT 4: the paper sensor's status.
	var PAPER_STATUS = [ 0x10, 0x04, 0x04 ];

	/**
	 * What a DLE EOT 4 answer says of the paper.
	 *
	 * Bits 1 and 4 are always set and bits 0 and 7 always clear; bits 5 and
	 * 6 say the paper ran out.
	 *
	 * @param {?number} value The byte the printer sent, or null.
	 * @return {?string} `ready`, `no_paper`, or null when it is not an answer.
	 */
	function paperState( value ) {
		if ( 'number' !== typeof value || 0x12 !== ( value & 0x93 ) ) {
			return null;
		}
		return value & 0x60 ? 'no_paper' : 'ready';
	}

	/**
	 * A promise that gives up after a while.
	 *
	 * @param {Object}  win     The window (timers).
	 * @param {Promise} promise The promise.
	 * @param {number}  ms      How long to wait.
	 * @param {*}       value   What it settles with on giving up.
	 * @return {Promise} The first to settle.
	 */
	function within( win, promise, ms, value ) {
		return new Promise( function ( resolve, reject ) {
			var timer = win.setTimeout( function () {
				resolve( value );
			}, ms );
			promise.then( function ( result ) {
				win.clearTimeout( timer );
				resolve( result );
			}, function ( error ) {
				win.clearTimeout( timer );
				reject( error );
			} );
		} );
	}

	/**
	 * The interface and endpoints a USB printer is written through: a
	 * printer-class interface first, any interface with a bulk OUT after.
	 *
	 * @param {Object} configuration The device's active configuration.
	 * @return {?{iface: number, out: number, in: ?number}} Where to write.
	 */
	function usbEndpoints( configuration ) {
		var found = null;
		( configuration && configuration.interfaces || [] ).forEach( function ( iface ) {
			var alternates = iface.alternates && iface.alternates.length ? iface.alternates : [ iface.alternate ];
			alternates.forEach( function ( alternate ) {
				if ( ! alternate ) {
					return;
				}
				var out = null;
				var input = null;
				( alternate.endpoints || [] ).forEach( function ( endpoint ) {
					if ( 'bulk' !== endpoint.type ) {
						return;
					}
					if ( 'out' === endpoint.direction && null === out ) {
						out = endpoint.endpointNumber;
					} else if ( 'in' === endpoint.direction && null === input ) {
						input = endpoint.endpointNumber;
					}
				} );
				var printer = PRINTER_CLASS === alternate.interfaceClass;
				if ( null !== out && ( ! found || ( printer && ! found.printer ) ) ) {
					found = { iface: iface.interfaceNumber, out: out, in: input, printer: printer };
				}
			} );
		} );
		return found ? { iface: found.iface, out: found.out, in: found.in } : null;
	}

	/**
	 * Whether a USB device offers a printer-class interface.
	 *
	 * @param {Object} device The USB device.
	 * @return {boolean} A printer.
	 */
	function usbPrinter( device ) {
		return ( device.configurations || [] ).some( function ( configuration ) {
			return ( configuration.interfaces || [] ).some( function ( iface ) {
				return ( iface.alternates || [ iface.alternate ] ).some( function ( alternate ) {
					return !! alternate && PRINTER_CLASS === alternate.interfaceClass;
				} );
			} );
		} );
	}

	/**
	 * Open a USB printer.
	 *
	 * @param {Object} device The USB device the browser gave.
	 * @return {Promise<Object>} The open way: write(), read(), close().
	 */
	function openUsb( device ) {
		return device.open().then( function () {
			return device.configuration ? null : device.selectConfiguration( 1 );
		} ).then( function () {
			var at = usbEndpoints( device.configuration );
			if ( ! at ) {
				throw new Error( 'no-endpoint' );
			}
			return device.claimInterface( at.iface ).then( function () {
				return {
					kind: 'usb',
					name: device.productName || '',
					device: device,
					write: function ( bytes ) {
						return device.transferOut( at.out, bytes );
					},
					read: null === at.in ? null : function () {
						return device.transferIn( at.in, 1 ).then( function ( result ) {
							return result && result.data && result.data.byteLength ? result.data.getUint8( 0 ) : null;
						} );
					},
					close: function () {
						return device.close();
					},
				};
			} );
		} );
	}

	/**
	 * The writable characteristic of the first known service the printer
	 * has, and one that notifies, for its answers, where the service has it.
	 *
	 * @param {Object} server The GATT server.
	 * @return {Promise<{write: Object, notify: ?Object}>} The characteristics.
	 */
	function bleCharacteristics( server ) {
		var index = 0;
		function next() {
			if ( index >= SERVICES.length ) {
				return Promise.reject( new Error( 'no-service' ) );
			}
			var uuid = SERVICES[ index++ ];
			return server.getPrimaryService( uuid ).then( function ( service ) {
				return service.getCharacteristics();
			} ).then( function ( list ) {
				var write = null;
				var notify = null;
				list.forEach( function ( characteristic ) {
					var props = characteristic.properties || {};
					if ( ! write && ( props.write || props.writeWithoutResponse ) ) {
						write = characteristic;
					}
					if ( ! notify && ( props.notify || props.indicate ) ) {
						notify = characteristic;
					}
				} );
				return write ? { write: write, notify: notify } : next();
			}, next );
		}
		return next();
	}

	/**
	 * Open a Bluetooth LE printer.
	 *
	 * @param {Object} device The Bluetooth device the browser gave.
	 * @return {Promise<Object>} The open way: write(), read(), close().
	 */
	function openBle( device ) {
		return device.gatt.connect().then( bleCharacteristics ).then( function ( found ) {
			var props = found.write.properties || {};
			// With a response when the printer offers it: slower, but a
			// piece is never dropped while the printer's buffer is full.
			var send = props.write ? 'writeValueWithResponse' : 'writeValueWithoutResponse';
			var waiting = null;
			var listening = null;
			function listen() {
				if ( ! listening ) {
					found.notify.addEventListener( 'characteristicvaluechanged', function ( event ) {
						var value = event.target && event.target.value;
						if ( waiting && value && value.byteLength ) {
							var resolve = waiting;
							waiting = null;
							resolve( value.getUint8( 0 ) );
						}
					} );
					listening = found.notify.startNotifications();
				}
				return listening;
			}
			return {
				kind: 'bluetooth',
				name: device.name || '',
				device: device,
				write: function ( bytes ) {
					var chain = Promise.resolve();
					for ( var at = 0; at < bytes.length; at += CHUNK ) {
						( function ( piece ) {
							chain = chain.then( function () {
								return found.write[ send ]( piece );
							} );
						}( bytes.slice( at, at + CHUNK ) ) );
					}
					return chain;
				},
				read: found.notify ? function () {
					return listen().then( function () {
						return new Promise( function ( resolve ) {
							waiting = resolve;
						} );
					} );
				} : null,
				close: function () {
					if ( device.gatt.connected ) {
						device.gatt.disconnect();
					}
				},
			};
		} );
	}

	/**
	 * A failure in one of the four words the issuer's panel shows.
	 *
	 * @param {*} error What the browser threw.
	 * @return {string} `cancelled`, `denied`, `unsupported` or `failed`.
	 */
	function reason( error ) {
		var name = error && error.name;
		if ( 'NotFoundError' === name || 'AbortError' === name ) {
			return 'cancelled';
		}
		if ( 'SecurityError' === name || 'NotAllowedError' === name ) {
			return 'denied';
		}
		return 'failed';
	}

	/**
	 * The link to the printer.
	 *
	 * @param {Object} env           What it runs against.
	 * @param {Window} env.window    The window (timers).
	 * @param {Object} env.navigator The navigator (usb, bluetooth).
	 * @return {Object} The link.
	 */
	function createLink( env ) {
		var win = env.window;
		var nav = env.navigator || {};
		var open = null;
		var wanted = null;
		var silent = false;
		var listeners = [];

		// Every caller checks that the printer it lost is still the open one.
		function lost() {
			open = null;
			listeners.forEach( function ( listener ) {
				listener();
			} );
		}

		function adopt( way ) {
			if ( open ) {
				try {
					open.close();
				} catch {
					// The old printer is let go either way.
				}
			}
			open = way;
			silent = false;
			if ( 'bluetooth' === way.kind && way.device.addEventListener ) {
				way.device.addEventListener( 'gattserverdisconnected', function () {
					if ( open === way ) {
						lost();
					}
				} );
			}
			return way;
		}

		if ( nav.usb && nav.usb.addEventListener ) {
			nav.usb.addEventListener( 'disconnect', function ( event ) {
				if ( open && 'usb' === open.kind && event.device === open.device ) {
					lost();
				}
			} );
			// The same printer plugged in again reopens by itself.
			nav.usb.addEventListener( 'connect', function ( event ) {
				if ( ! open && 'usb' === wanted && event.device && usbPrinter( event.device ) ) {
					openUsb( event.device ).then( function ( way ) {
						adopt( way );
						listeners.forEach( function ( listener ) {
							listener();
						} );
					}, function () {} );
				}
			} );
		}

		/**
		 * Ask the person for a printer and open it. Called from a tap.
		 *
		 * @param {string} kind `usb` or `bluetooth`.
		 * @return {Promise<{ok: boolean, error?: string}>} The answer.
		 */
		function connect( kind ) {
			wanted = kind;
			var request;
			try {
				if ( 'usb' === kind && nav.usb ) {
					request = nav.usb.requestDevice( { filters: [ { classCode: PRINTER_CLASS } ] } ).then( openUsb );
				} else if ( 'bluetooth' === kind && nav.bluetooth ) {
					request = nav.bluetooth.requestDevice( { acceptAllDevices: true, optionalServices: SERVICES } ).then( openBle );
				} else {
					return Promise.resolve( { ok: false, error: 'unsupported' } );
				}
			} catch ( error ) {
				return Promise.resolve( { ok: false, error: reason( error ) } );
			}
			return request.then( function ( way ) {
				adopt( way );
				return { ok: true };
			}, function ( error ) {
				return { ok: false, error: reason( error ) };
			} );
		}

		/**
		 * Reopen a printer this page was allowed before, without a tap.
		 *
		 * @param {string} kind `usb` or `bluetooth`.
		 * @return {Promise<boolean>} Whether one is open now.
		 */
		function restore( kind ) {
			wanted = kind;
			if ( open ) {
				return Promise.resolve( open.kind === kind );
			}
			var api = 'usb' === kind ? nav.usb : nav.bluetooth;
			if ( ! api || 'function' !== typeof api.getDevices ) {
				return Promise.resolve( false );
			}
			return api.getDevices().then( function ( devices ) {
				var list = 'usb' === kind ? devices.filter( usbPrinter ) : devices;
				if ( ! list.length ) {
					return false;
				}
				var opening = 'usb' === kind ? openUsb( list[ 0 ] ) : openBle( list[ 0 ] );
				return within( win, opening, CONNECT_WAIT, null ).then( function ( way ) {
					if ( ! way ) {
						return false;
					}
					adopt( way );
					return true;
				} );
			} ).catch( function () {
				return false;
			} );
		}

		/**
		 * Write bytes to the printer. A failure means it went away.
		 *
		 * @param {Uint8Array} bytes What to print.
		 * @return {Promise<boolean>} Whether it was written.
		 */
		function write( bytes ) {
			var way = open;
			if ( ! way ) {
				return Promise.resolve( false );
			}
			return Promise.resolve().then( function () {
				return way.write( bytes );
			} ).then( function () {
				return true;
			}, function () {
				if ( open === way ) {
					lost();
				}
				return false;
			} );
		}

		/**
		 * Ask the printer for its paper.
		 *
		 * @return {Promise<?string>} `ready`, `no_paper`, or null when it cannot say.
		 */
		function paper() {
			var way = open;
			if ( ! way || ! way.read || silent ) {
				return Promise.resolve( null );
			}
			var answer = way.read();
			return Promise.resolve( way.write( Uint8Array.from( PAPER_STATUS ) ) ).then( function () {
				return within( win, answer, STATUS_WAIT, undefined );
			} ).then( function ( value ) {
				if ( undefined === value ) {
					silent = true;
					return null;
				}
				return paperState( value );
			}, function () {
				return null;
			} );
		}

		return {
			connect: connect,
			restore: restore,
			write: write,
			paper: paper,
			/**
			 * The printer open now.
			 *
			 * @return {?{kind: string, name: string}} It, or null.
			 */
			current: function () {
				return open ? { kind: open.kind, name: open.name } : null;
			},
			/**
			 * Listen for the printer going away, or coming back by itself.
			 *
			 * @param {Function} listener Called with nothing.
			 */
			onChange: function ( listener ) {
				listeners.push( listener );
			},
		};
	}

	var api = {
		createLink: createLink,
		paperState: paperState,
		usbEndpoints: usbEndpoints,
		SERVICES: SERVICES,
		CHUNK: CHUNK,
		STATUS_WAIT: STATUS_WAIT,
		CONNECT_WAIT: CONNECT_WAIT,
		PRINTER_CLASS: PRINTER_CLASS,
	};

	if ( typeof module === 'object' && module.exports ) {
		module.exports = api;
		return;
	}
	root.WaitCast = root.WaitCast || {};
	root.WaitCast.printerLink = api;
}( typeof window !== 'undefined' ? window : this ) );
