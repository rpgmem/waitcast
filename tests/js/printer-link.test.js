import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest';
import { createRequire } from 'node:module';
import { fakeBridge } from './fake-bridge.js';

const require = createRequire( import.meta.url );
const { createLink, paperState, bridgePaper, usbEndpoints, SERVICES, CHUNK, STATUS_WAIT, CONNECT_WAIT, PRINTER_CLASS, BRIDGE, BRIDGE_API, BRIDGE_WAIT, BRIDGE_PRINT_WAIT } = require( '../../assets/js/printer-link.js' );

/** A DataView over one byte, as a printer's answer arrives. */
const byte = ( value ) => new DataView( Uint8Array.from( [ value ] ).buffer );

/** A USB printer: a printer-class interface with bulk OUT 2 and IN 1. */
function usbDevice( options ) {
	const opts = options || {};
	const answers = opts.answers || [];
	const device = {
		productName: 'TM-T20X',
		vendorId: 0x04b8,
		configuration: opts.unconfigured ? null : undefined,
		configurations: [ { interfaces: [ { interfaceNumber: 0, alternates: [ { interfaceClass: opts.interfaceClass || PRINTER_CLASS } ] } ] } ],
		written: [],
		open: vi.fn( () => Promise.resolve() ),
		close: vi.fn( () => Promise.resolve() ),
		selectConfiguration: vi.fn( () => {
			device.configuration = device.config;
			return Promise.resolve();
		} ),
		claimInterface: vi.fn( () => Promise.resolve() ),
		transferOut: vi.fn( ( endpoint, bytes ) => {
			if ( opts.failWrite ) {
				return Promise.reject( new Error( 'gone' ) );
			}
			device.written.push( [ endpoint, Array.from( bytes ) ] );
			return Promise.resolve( { status: 'ok' } );
		} ),
		transferIn: vi.fn( () => ( opts.silent ? new Promise( () => {} ) : Promise.resolve( { data: answers.length ? byte( answers.shift() ) : new DataView( new ArrayBuffer( 0 ) ) } ) ) ),
	};
	device.config = {
		interfaces: [
			{
				interfaceNumber: opts.iface || 0,
				alternate: {
					interfaceClass: opts.interfaceClass || PRINTER_CLASS,
					endpoints: opts.endpoints || [
						{ type: 'bulk', direction: 'in', endpointNumber: 1 },
						{ type: 'bulk', direction: 'out', endpointNumber: 2 },
					],
				},
			},
		],
	};
	if ( ! opts.unconfigured ) {
		device.configuration = device.config;
	}
	return device;
}

/** A navigator.usb that hands over the device it is given. */
function usbApi( device, allowed ) {
	const handlers = {};
	return {
		handlers,
		requestDevice: vi.fn( () => Promise.resolve( device ) ),
		getDevices: vi.fn( () => Promise.resolve( allowed || [] ) ),
		addEventListener: ( type, fn ) => {
			handlers[ type ] = fn;
		},
	};
}

/** A Bluetooth LE printer behind one of the known services. */
function bleDevice( options ) {
	const opts = options || {};
	const listeners = {};
	const notifyListeners = [];
	const write = {
		properties: opts.withoutResponse ? { writeWithoutResponse: true } : { write: true },
		writeValueWithResponse: vi.fn( () => Promise.resolve() ),
		writeValueWithoutResponse: vi.fn( () => Promise.resolve() ),
	};
	const notify = {
		properties: { notify: true },
		startNotifications: vi.fn( () => Promise.resolve() ),
		addEventListener: ( type, fn ) => notifyListeners.push( fn ),
	};
	const characteristics = opts.noNotify ? [ write ] : [ { properties: {} }, write, notify ];
	const service = opts.service || 0xff00;
	const device = {
		name: 'MPT-II',
		write,
		notify,
		answer: ( value ) => notifyListeners.forEach( ( fn ) => fn( { target: { value: byte( value ) } } ) ),
		listeners,
		addEventListener: ( type, fn ) => {
			listeners[ type ] = fn;
		},
		gatt: {
			connected: true,
			disconnect: vi.fn(),
			connect: vi.fn( () => Promise.resolve( {
				getPrimaryService: vi.fn( ( uuid ) => {
					if ( uuid === 0x18f0 && opts.emptyFirst ) {
						return Promise.resolve( { getCharacteristics: () => Promise.resolve( [ { properties: { read: true } } ] ) } );
					}
					return uuid === service
						? Promise.resolve( { getCharacteristics: () => Promise.resolve( characteristics ) } )
						: Promise.reject( new Error( 'NotFoundError' ) );
				} ),
			} ) ),
		},
	};
	return device;
}

function bleApi( device, allowed ) {
	return {
		requestDevice: vi.fn( () => Promise.resolve( device ) ),
		getDevices: allowed ? vi.fn( () => Promise.resolve( allowed ) ) : undefined,
	};
}

const named = ( name ) => Object.assign( new Error( name ), { name } );

beforeEach( () => {
	vi.useFakeTimers();
} );

afterEach( () => {
	vi.useRealTimers();
} );

describe( 'what a printer answers', () => {
	it( 'reads the paper sensor of DLE EOT 4, and nothing out of shape', () => {
		expect( paperState( 0x12 ) ).toBe( 'ready' );
		expect( paperState( 0x72 ) ).toBe( 'no_paper' );
		expect( paperState( 0x32 ) ).toBe( 'no_paper' );
		expect( paperState( 0x52 ) ).toBe( 'no_paper' );
		expect( paperState( 0x13 ) ).toBeNull();
		expect( paperState( 0x92 ) ).toBeNull();
		expect( paperState( 0x10 ) ).toBeNull();
		expect( paperState( 0x02 ) ).toBeNull();
		expect( paperState( null ) ).toBeNull();
	} );

	it( 'writes to a printer-class interface first, to any bulk OUT otherwise', () => {
		const endpoints = ( out, input ) => [ { type: 'interrupt', direction: 'out', endpointNumber: 9 }, { type: 'bulk', direction: 'out', endpointNumber: out }, { type: 'bulk', direction: 'out', endpointNumber: out + 1 }, ...( input ? [ { type: 'bulk', direction: 'in', endpointNumber: input }, { type: 'bulk', direction: 'in', endpointNumber: input + 1 } ] : [] ) ];
		expect( usbEndpoints( {
			interfaces: [
				{ interfaceNumber: 0, alternates: [ { interfaceClass: 255, endpoints: endpoints( 3, 4 ) } ] },
				{ interfaceNumber: 1, alternates: [ null, { interfaceClass: PRINTER_CLASS, endpoints: endpoints( 5 ) } ] },
				{ interfaceNumber: 2, alternates: [ { interfaceClass: PRINTER_CLASS, endpoints: endpoints( 7 ) } ] },
			],
		} ) ).toEqual( { iface: 1, out: 5, in: null } );
		expect( usbEndpoints( { interfaces: [ { interfaceNumber: 3, alternate: { interfaceClass: 255, endpoints: endpoints( 2, 1 ) } } ] } ) ).toEqual( { iface: 3, out: 2, in: 1 } );
		expect( usbEndpoints( { interfaces: [ { interfaceNumber: 0, alternates: [ { interfaceClass: PRINTER_CLASS, endpoints: [ { type: 'bulk', direction: 'in', endpointNumber: 1 } ] } ] } ] } ) ).toBeNull();
		expect( usbEndpoints( null ) ).toBeNull();
	} );

	it( 'keeps the agreed numbers', () => {
		expect( [ PRINTER_CLASS, CHUNK, STATUS_WAIT, CONNECT_WAIT ] ).toEqual( [ 7, 20, 1500, 10000 ] );
		expect( SERVICES[ 0 ] ).toBe( 0x18f0 );
	} );
} );

describe( 'USB', () => {
	it( 'asks for a printer-class device on a tap, opens it and writes to its bulk OUT', async () => {
		const device = usbDevice( { unconfigured: true } );
		const usb = usbApi( device );
		const link = createLink( { window, navigator: { usb } } );
		expect( link.current() ).toBeNull();
		expect( await link.connect( 'usb' ) ).toEqual( { ok: true } );
		expect( usb.requestDevice ).toHaveBeenCalledWith( { filters: [ { classCode: PRINTER_CLASS } ] } );
		expect( device.selectConfiguration ).toHaveBeenCalledWith( 1 );
		expect( device.claimInterface ).toHaveBeenCalledWith( 0 );
		expect( link.current() ).toEqual( { kind: 'usb', name: 'TM-T20X', vendor: 0x04b8 } );
		expect( await link.write( Uint8Array.from( [ 0x1b, 0x40 ] ) ) ).toBe( true );
		expect( device.written ).toEqual( [ [ 2, [ 0x1b, 0x40 ] ] ] );
	} );

	it( 'keeps a configured device as it is, and refuses one with no way in', async () => {
		const device = usbDevice();
		const link = createLink( { window, navigator: { usb: usbApi( device ) } } );
		await link.connect( 'usb' );
		expect( device.selectConfiguration ).not.toHaveBeenCalled();

		const blind = usbDevice( { endpoints: [ { type: 'bulk', direction: 'in', endpointNumber: 1 } ] } );
		const other = createLink( { window, navigator: { usb: usbApi( blind ) } } );
		expect( await other.connect( 'usb' ) ).toEqual( { ok: false, error: 'failed' } );
		expect( other.current() ).toBeNull();
	} );

	it( 'tells a cancelled pick, a refusal, a failure and a missing API apart', async () => {
		const answer = async ( error ) => createLink( { window, navigator: { usb: { requestDevice: () => Promise.reject( error ) } } } ).connect( 'usb' );
		expect( await answer( named( 'NotFoundError' ) ) ).toEqual( { ok: false, error: 'cancelled' } );
		expect( await answer( named( 'AbortError' ) ) ).toEqual( { ok: false, error: 'cancelled' } );
		expect( await answer( named( 'SecurityError' ) ) ).toEqual( { ok: false, error: 'denied' } );
		expect( await answer( named( 'NotAllowedError' ) ) ).toEqual( { ok: false, error: 'denied' } );
		expect( await answer( new Error( 'x' ) ) ).toEqual( { ok: false, error: 'failed' } );
		expect( await answer( null ) ).toEqual( { ok: false, error: 'failed' } );
		const throwing = createLink( { window, navigator: { usb: { requestDevice: () => {
			throw named( 'SecurityError' );
		} } } } );
		expect( await throwing.connect( 'usb' ) ).toEqual( { ok: false, error: 'denied' } );
		expect( await createLink( { window, navigator: {} } ).connect( 'usb' ) ).toEqual( { ok: false, error: 'unsupported' } );
		expect( await createLink( { window } ).connect( 'bluetooth' ) ).toEqual( { ok: false, error: 'unsupported' } );
	} );

	it( 'reopens an allowed printer without a tap, and nothing when none is allowed', async () => {
		const device = usbDevice();
		const usb = usbApi( device, [ usbDevice( { interfaceClass: 255 } ), device ] );
		usb.getDevices.mockResolvedValueOnce( [] );
		const link = createLink( { window, navigator: { usb } } );
		expect( await link.restore( 'usb' ) ).toBe( false );
		expect( await link.restore( 'usb' ) ).toBe( true );
		expect( device.open ).toHaveBeenCalled();
		expect( link.current().kind ).toBe( 'usb' );
		expect( await link.restore( 'usb' ) ).toBe( true );
		expect( await link.restore( 'bluetooth' ) ).toBe( false );
		expect( usb.getDevices ).toHaveBeenCalledTimes( 2 );
	} );

	it( 'gives up a reopening that hangs, or fails', async () => {
		const hanging = usbDevice();
		hanging.open = () => new Promise( () => {} );
		const link = createLink( { window, navigator: { usb: usbApi( hanging, [ hanging ] ) } } );
		const restored = link.restore( 'usb' );
		await vi.advanceTimersByTimeAsync( CONNECT_WAIT - 1 );
		expect( link.current() ).toBeNull();
		await vi.advanceTimersByTimeAsync( 1 );
		expect( await restored ).toBe( false );

		const broken = { getDevices: () => Promise.reject( new Error( 'x' ) ) };
		expect( await createLink( { window, navigator: { usb: broken } } ).restore( 'usb' ) ).toBe( false );
		expect( await createLink( { window, navigator: { usb: {} } } ).restore( 'usb' ) ).toBe( false );
	} );

	it( 'loses the printer when it is unplugged, or a write fails, and tells its listener', async () => {
		const device = usbDevice();
		const usb = usbApi( device );
		const link = createLink( { window, navigator: { usb } } );
		const changed = vi.fn();
		link.onChange( changed );
		await link.connect( 'usb' );
		usb.handlers.disconnect( { device: usbDevice() } );
		expect( link.current() ).not.toBeNull();
		usb.handlers.disconnect( { device } );
		expect( link.current() ).toBeNull();
		expect( changed ).toHaveBeenCalledTimes( 1 );
		usb.handlers.disconnect( { device } );
		expect( changed ).toHaveBeenCalledTimes( 1 );
		expect( await link.write( Uint8Array.from( [ 1 ] ) ) ).toBe( false );

		const failing = usbDevice( { failWrite: true } );
		const other = createLink( { window, navigator: { usb: usbApi( failing ) } } );
		const lost = vi.fn();
		other.onChange( lost );
		await other.connect( 'usb' );
		expect( await other.write( Uint8Array.from( [ 1 ] ) ) ).toBe( false );
		expect( other.current() ).toBeNull();
		expect( lost ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'reopens a printer plugged in again, only after one was wanted and only a printer', async () => {
		const device = usbDevice();
		const usb = usbApi( device );
		const link = createLink( { window, navigator: { usb } } );
		const changed = vi.fn();
		link.onChange( changed );
		usb.handlers.connect( { device } );
		await vi.advanceTimersByTimeAsync( 0 );
		expect( link.current() ).toBeNull();

		await link.connect( 'usb' );
		usb.handlers.disconnect( { device } );
		usb.handlers.connect( { device: usbDevice( { interfaceClass: 255 } ) } );
		usb.handlers.connect( {} );
		await vi.advanceTimersByTimeAsync( 0 );
		expect( link.current() ).toBeNull();

		const again = usbDevice();
		usb.handlers.connect( { device: again } );
		await vi.advanceTimersByTimeAsync( 0 );
		expect( link.current() ).toEqual( { kind: 'usb', name: 'TM-T20X', vendor: 0x04b8 } );
		expect( changed ).toHaveBeenCalledTimes( 2 );

		const broken = usbDevice();
		broken.open = () => Promise.reject( new Error( 'busy' ) );
		usb.handlers.disconnect( { device: again } );
		usb.handlers.connect( { device: broken } );
		await vi.advanceTimersByTimeAsync( 0 );
		expect( link.current() ).toBeNull();
	} );

	it( 'asks for the paper, and stops asking a printer that never answers', async () => {
		// An empty answer is no answer, and the printer is asked again.
		const empty = usbDevice( { answers: [] } );
		const first = createLink( { window, navigator: { usb: usbApi( empty ) } } );
		await first.connect( 'usb' );
		expect( await first.paper() ).toBeNull();
		empty.transferIn.mockResolvedValueOnce( { data: byte( 0x12 ) } );
		expect( await first.paper() ).toBe( 'ready' );

		const device = usbDevice( { answers: [ 0x12, 0x72, 0x13 ] } );
		const link = createLink( { window, navigator: { usb: usbApi( device ) } } );
		expect( await link.paper() ).toBeNull();
		await link.connect( 'usb' );
		expect( await link.paper() ).toBe( 'ready' );
		expect( device.written[ 0 ] ).toEqual( [ 2, [ 0x10, 0x04, 0x04 ] ] );
		expect( await link.paper() ).toBe( 'no_paper' );
		expect( await link.paper() ).toBeNull();
		expect( await link.paper() ).toBeNull();

		const quiet = usbDevice( { silent: true } );
		const other = createLink( { window, navigator: { usb: usbApi( quiet ) } } );
		await other.connect( 'usb' );
		const asked = other.paper();
		await vi.advanceTimersByTimeAsync( STATUS_WAIT );
		expect( await asked ).toBeNull();
		expect( await other.paper() ).toBeNull();
		expect( quiet.transferIn ).toHaveBeenCalledTimes( 1 );

		const failing = usbDevice();
		failing.transferIn = () => Promise.reject( new Error( 'stall' ) );
		const third = createLink( { window, navigator: { usb: usbApi( failing ) } } );
		await third.connect( 'usb' );
		expect( await third.paper() ).toBeNull();

		const writeOnly = usbDevice( { endpoints: [ { type: 'bulk', direction: 'out', endpointNumber: 2 } ] } );
		const fourth = createLink( { window, navigator: { usb: usbApi( writeOnly ) } } );
		await fourth.connect( 'usb' );
		expect( await fourth.paper() ).toBeNull();
		expect( writeOnly.written ).toEqual( [] );
	} );

	it( 'lets the old printer go when another is connected', async () => {
		const first = usbDevice();
		const second = usbDevice();
		const usb = usbApi( first );
		const link = createLink( { window, navigator: { usb } } );
		await link.connect( 'usb' );
		usb.requestDevice.mockResolvedValueOnce( second );
		await link.connect( 'usb' );
		expect( first.close ).toHaveBeenCalled();

		second.close = () => {
			throw new Error( 'x' );
		};
		usb.requestDevice.mockResolvedValueOnce( usbDevice() );
		expect( await link.connect( 'usb' ) ).toEqual( { ok: true } );
	} );
} );

describe( 'Bluetooth', () => {
	it( 'asks for any device with the known services and writes in pieces, with a response', async () => {
		const device = bleDevice();
		const bluetooth = bleApi( device );
		const link = createLink( { window, navigator: { bluetooth } } );
		expect( await link.connect( 'bluetooth' ) ).toEqual( { ok: true } );
		expect( bluetooth.requestDevice ).toHaveBeenCalledWith( { acceptAllDevices: true, optionalServices: SERVICES } );
		expect( link.current() ).toEqual( { kind: 'bluetooth', name: 'MPT-II', vendor: null } );
		const bytes = Uint8Array.from( { length: 45 }, ( _, i ) => i );
		expect( await link.write( bytes ) ).toBe( true );
		const pieces = device.write.writeValueWithResponse.mock.calls.map( ( call ) => Array.from( call[ 0 ] ) );
		expect( pieces.map( ( piece ) => piece.length ) ).toEqual( [ 20, 20, 5 ] );
		expect( pieces.flat() ).toEqual( Array.from( bytes ) );
		expect( device.write.writeValueWithoutResponse ).not.toHaveBeenCalled();
	} );

	it( 'writes without a response where that is all the printer offers, and skips a service with nothing to write', async () => {
		const device = bleDevice( { withoutResponse: true, service: 0x18f0, emptyFirst: false } );
		const link = createLink( { window, navigator: { bluetooth: bleApi( device ) } } );
		await link.connect( 'bluetooth' );
		await link.write( Uint8Array.from( [ 1, 2 ] ) );
		expect( device.write.writeValueWithoutResponse ).toHaveBeenCalledTimes( 1 );

		const later = bleDevice( { emptyFirst: true, service: 0xfff0 } );
		const other = createLink( { window, navigator: { bluetooth: bleApi( later ) } } );
		expect( await other.connect( 'bluetooth' ) ).toEqual( { ok: true } );

		const none = bleDevice( { service: 'unknown' } );
		expect( await createLink( { window, navigator: { bluetooth: bleApi( none ) } } ).connect( 'bluetooth' ) ).toEqual( { ok: false, error: 'failed' } );
	} );

	it( 'reads the paper through the notifying characteristic, and cannot without one', async () => {
		const device = bleDevice();
		const link = createLink( { window, navigator: { bluetooth: bleApi( device ) } } );
		await link.connect( 'bluetooth' );
		const asked = link.paper();
		await vi.advanceTimersByTimeAsync( 0 );
		device.answer( 0x72 );
		expect( await asked ).toBe( 'no_paper' );
		const again = link.paper();
		await vi.advanceTimersByTimeAsync( 0 );
		device.answer( 0x12 );
		expect( await again ).toBe( 'ready' );
		expect( device.notify.startNotifications ).toHaveBeenCalledTimes( 1 );
		// An answer nobody asked for is dropped.
		device.answer( 0x72 );

		const mute = bleDevice( { noNotify: true } );
		const other = createLink( { window, navigator: { bluetooth: bleApi( mute ) } } );
		await other.connect( 'bluetooth' );
		expect( await other.paper() ).toBeNull();
	} );

	it( 'loses the printer when it disconnects, and closes it when another comes', async () => {
		const device = bleDevice();
		const bluetooth = bleApi( device );
		const link = createLink( { window, navigator: { bluetooth } } );
		const changed = vi.fn();
		link.onChange( changed );
		await link.connect( 'bluetooth' );
		const next = bleDevice();
		bluetooth.requestDevice.mockResolvedValueOnce( next );
		await link.connect( 'bluetooth' );
		expect( device.gatt.disconnect ).toHaveBeenCalled();
		// The old one's disconnection is not the new one's.
		device.listeners.gattserverdisconnected();
		expect( link.current() ).not.toBeNull();
		next.gatt.connected = false;
		next.listeners.gattserverdisconnected();
		expect( link.current() ).toBeNull();
		expect( changed ).toHaveBeenCalledTimes( 1 );
		// One already disconnected is not disconnected again.
		const third = bleDevice();
		bluetooth.requestDevice.mockResolvedValueOnce( third );
		await link.connect( 'bluetooth' );
		third.gatt.connected = false;
		bluetooth.requestDevice.mockResolvedValueOnce( bleDevice() );
		await link.connect( 'bluetooth' );
		expect( third.gatt.disconnect ).not.toHaveBeenCalled();
	} );

	it( 'reopens an allowed printer where the browser lists them, and not otherwise', async () => {
		const device = bleDevice();
		const link = createLink( { window, navigator: { bluetooth: bleApi( device, [ device ] ) } } );
		expect( await link.restore( 'bluetooth' ) ).toBe( true );
		expect( link.current().kind ).toBe( 'bluetooth' );
		expect( await link.restore( 'usb' ) ).toBe( false );
		expect( await createLink( { window, navigator: { bluetooth: bleApi( device ) } } ).restore( 'bluetooth' ) ).toBe( false );
		expect( await createLink( { window, navigator: { bluetooth: bleApi( device, [] ) } } ).restore( 'bluetooth' ) ).toBe( false );
	} );
} );

describe( 'the local bridge', () => {
	it( 'reads the bridge\'s paper as the panel words it', () => {
		expect( bridgePaper( { paper: 'ok' } ) ).toBe( 'ready' );
		expect( bridgePaper( { paper: 'near_end' } ) ).toBe( 'ready' );
		expect( bridgePaper( { paper: 'out' } ) ).toBe( 'no_paper' );
		expect( bridgePaper( { paper: 'unknown' } ) ).toBeNull();
		expect( bridgePaper( null ) ).toBeNull();
		// The bridge's own address and API, which bridge/README.md fixes.
		expect( BRIDGE ).toBe( 'http://127.0.0.1:17901' );
		expect( BRIDGE_API ).toBe( 'v1' );
	} );

	it( 'finds the bridge, and calls one of another API out of date', async () => {
		const bridge = fakeBridge();
		const link = createLink( { window, navigator: {}, fetch: bridge.fetch } );
		expect( link.bridge.last() ).toBeNull();
		expect( await link.bridge.find() ).toEqual( { found: true, version: '1.9.0', outdated: false } );
		bridge.state.api = 'v2';
		expect( await link.bridge.find() ).toEqual( { found: true, version: '1.9.0', outdated: true } );
		bridge.state.down = true;
		expect( await link.bridge.find() ).toEqual( { found: false, version: '', outdated: false } );
		expect( link.bridge.last().found ).toBe( false );
		expect( bridge.calls[ 0 ] ).toMatchObject( { path: '/v1/version', method: 'GET' } );
	} );

	it( 'reads no bridge from an answer out of shape, or with no fetch at all', async () => {
		const odd = vi.fn( () => Promise.resolve( { ok: true, status: 200, json: () => Promise.resolve( [ 'v1' ] ) } ) );
		expect( ( await createLink( { window, navigator: {}, fetch: odd } ).bridge.find() ).found ).toBe( false );
		const noBody = vi.fn( () => Promise.resolve( { ok: true, status: 200, json: () => Promise.reject( new Error( 'html' ) ) } ) );
		expect( ( await createLink( { window, navigator: {}, fetch: noBody } ).bridge.find() ).found ).toBe( false );
		const throws = vi.fn( () => {
			throw new TypeError( 'blocked' );
		} );
		expect( ( await createLink( { window, navigator: {}, fetch: throws } ).bridge.find() ).found ).toBe( false );
		const bare = createLink( { window: { setTimeout, clearTimeout }, navigator: {} } );
		expect( ( await bare.bridge.find() ).found ).toBe( false );
		expect( await bare.bridge.printers( false ) ).toBeNull();
		expect( await bare.bridge.choose( 'X' ) ).toEqual( { ok: false, error: 'unsupported' } );
	} );

	it( 'gives up a bridge that never answers', async () => {
		const bridge = fakeBridge( { hang: '/v1/version' } );
		const link = createLink( { window, navigator: {}, fetch: bridge.fetch } );
		const finding = link.bridge.find();
		await vi.advanceTimersByTimeAsync( BRIDGE_WAIT - 1 );
		expect( link.bridge.last() ).toBeNull();
		await vi.advanceTimersByTimeAsync( 1 );
		expect( ( await finding ).found ).toBe( false );
	} );

	it( 'lists the physical printers, or every one, and drops a nameless entry', async () => {
		const bridge = fakeBridge();
		bridge.state.printers.push( { name: '' }, null );
		const link = createLink( { window, navigator: {}, fetch: bridge.fetch } );
		const physical = await link.bridge.printers( false );
		expect( physical.printers.map( ( printer ) => printer.name ) ).toEqual( [ 'EPSON TM-T20X Receipt', 'HP LaserJet' ] );
		expect( physical.selected ).toBe( '' );
		const all = await link.bridge.printers( true );
		expect( all.printers.map( ( printer ) => printer.name ) ).toContain( 'Microsoft Print to PDF' );
		bridge.state.down = true;
		expect( await link.bridge.printers( false ) ).toBeNull();
	} );

	it( 'connects by having the bridge keep a printer, and prints the bytes to it', async () => {
		const bridge = fakeBridge();
		const link = createLink( { window, navigator: {}, fetch: bridge.fetch } );
		const changed = vi.fn();
		link.onChange( changed );
		expect( await link.bridge.choose( 'Nope' ) ).toEqual( { ok: false, error: 'failed' } );
		expect( link.current() ).toBeNull();
		expect( await link.bridge.choose( 'EPSON TM-T20X Receipt' ) ).toEqual( { ok: true } );
		expect( link.current() ).toEqual( { kind: 'bridge', name: 'EPSON TM-T20X Receipt', vendor: null } );
		const choice = bridge.calls.find( ( call ) => '/v1/printer' === call.path && call.body.includes( 'EPSON' ) );
		expect( choice ).toMatchObject( { method: 'POST', headers: { 'Content-Type': 'application/json' } } );
		expect( JSON.parse( choice.body ) ).toEqual( { name: 'EPSON TM-T20X Receipt' } );

		const bytes = Uint8Array.from( [ 0x1b, 0x40, 0x41 ] );
		expect( await link.write( bytes ) ).toBe( true );
		const job = bridge.calls.find( ( call ) => '/v1/print' === call.path );
		expect( job ).toMatchObject( { method: 'POST', headers: { 'Content-Type': 'application/octet-stream' } } );
		expect( job.body ).toBe( bytes );

		// A job the bridge refuses loses the printer, as a failed USB write does.
		bridge.state.print = 502;
		expect( await link.write( bytes ) ).toBe( false );
		expect( link.current() ).toBeNull();
		expect( changed ).toHaveBeenCalledTimes( 1 );
		// connect() has nothing to offer for the bridge: the panel chooses.
		expect( await link.connect( 'bridge' ) ).toEqual( { ok: false, error: 'unsupported' } );
	} );

	it( 'tells a bridge gone from one that refused the printer', async () => {
		const bridge = fakeBridge();
		const link = createLink( { window, navigator: {}, fetch: bridge.fetch } );
		bridge.state.down = true;
		expect( await link.bridge.choose( 'EPSON TM-T20X Receipt' ) ).toEqual( { ok: false, error: 'missing' } );
	} );

	it( 'waits longer for a print than for a question', async () => {
		const bridge = fakeBridge( { hang: '/v1/print' } );
		const link = createLink( { window, navigator: {}, fetch: bridge.fetch } );
		await link.bridge.choose( 'EPSON TM-T20X Receipt' );
		const writing = link.write( Uint8Array.from( [ 1 ] ) );
		await vi.advanceTimersByTimeAsync( BRIDGE_PRINT_WAIT - 1 );
		expect( link.current() ).not.toBeNull();
		await vi.advanceTimersByTimeAsync( 1 );
		expect( await writing ).toBe( false );
		expect( BRIDGE_PRINT_WAIT ).toBeGreaterThan( BRIDGE_WAIT );
	} );

	it( 'reads the paper from the bridge, and loses a printer offline, changed or gone', async () => {
		const bridge = fakeBridge();
		const link = createLink( { window, navigator: {}, fetch: bridge.fetch } );
		await link.bridge.choose( 'EPSON TM-T20X Receipt' );
		expect( await link.paper() ).toBe( 'ready' );
		bridge.state.paper = 'out';
		expect( await link.paper() ).toBe( 'no_paper' );
		bridge.state.paper = 'unknown';
		expect( await link.paper() ).toBeNull();
		expect( link.current() ).not.toBeNull();

		bridge.state.connected = false;
		expect( await link.paper() ).toBeNull();
		expect( link.current() ).toBeNull();

		bridge.state.connected = null;
		await link.bridge.choose( 'EPSON TM-T20X Receipt' );
		bridge.state.selected = 'HP LaserJet';
		expect( await link.paper() ).toBeNull();
		expect( link.current() ).toBeNull();

		await link.bridge.choose( 'EPSON TM-T20X Receipt' );
		bridge.state.down = true;
		expect( await link.paper() ).toBeNull();
		expect( link.current() ).toBeNull();
	} );

	it( 'does not lose a printer chosen again while the paper was asked', async () => {
		const bridge = fakeBridge();
		const link = createLink( { window, navigator: {}, fetch: bridge.fetch } );
		await link.bridge.choose( 'EPSON TM-T20X Receipt' );
		bridge.state.connected = false;
		const asking = link.paper();
		await link.bridge.choose( 'HP LaserJet' );
		expect( await asking ).toBeNull();
		expect( link.current().name ).toBe( 'HP LaserJet' );
	} );

	it( 'reopens the printer the bridge keeps without a tap, and nothing otherwise', async () => {
		const bridge = fakeBridge();
		const link = createLink( { window, navigator: {}, fetch: bridge.fetch } );
		// No printer kept yet.
		expect( await link.restore( 'bridge' ) ).toBe( false );
		bridge.state.selected = 'EPSON TM-T20X Receipt';
		bridge.state.connected = false;
		expect( await link.restore( 'bridge' ) ).toBe( false );
		bridge.state.connected = null;
		expect( await link.restore( 'bridge' ) ).toBe( true );
		expect( link.current() ).toEqual( { kind: 'bridge', name: 'EPSON TM-T20X Receipt', vendor: null } );
		expect( await link.restore( 'bridge' ) ).toBe( true );

		const old = fakeBridge( { api: 'v0', selected: 'EPSON TM-T20X Receipt' } );
		const stale = createLink( { window, navigator: {}, fetch: old.fetch } );
		expect( await stale.restore( 'bridge' ) ).toBe( false );
		expect( old.calls.some( ( call ) => '/v1/status' === call.path ) ).toBe( false );

		const gone = fakeBridge( { down: true } );
		expect( await createLink( { window, navigator: {}, fetch: gone.fetch } ).restore( 'bridge' ) ).toBe( false );
	} );

	it( 'keeps a printer opened while the bridge was being asked', async () => {
		const bridge = fakeBridge( { selected: 'EPSON TM-T20X Receipt' } );
		const link = createLink( { window, navigator: {}, fetch: bridge.fetch } );
		const restoring = link.restore( 'bridge' );
		await link.bridge.choose( 'HP LaserJet' );
		expect( await restoring ).toBe( true );
		expect( link.current().name ).toBe( 'HP LaserJet' );
	} );

	it( 'ignores the paper of a printer chosen away while the bridge answered', async () => {
		const bridge = fakeBridge( { selected: 'EPSON TM-T20X Receipt' } );
		let release;
		const held = new Promise( ( resolve ) => {
			release = resolve;
		} );
		// The status answer waits until another printer has been chosen.
		const fetch = ( url, options ) => ( url.endsWith( '/v1/status' ) ? held.then( () => bridge.fetch( url, options ) ) : bridge.fetch( url, options ) );
		const link = createLink( { window, navigator: {}, fetch } );
		await link.bridge.choose( 'EPSON TM-T20X Receipt' );
		const asking = link.paper();
		await link.bridge.choose( 'HP LaserJet' );
		release();
		expect( await asking ).toBeNull();
		expect( link.current() ).toEqual( { kind: 'bridge', name: 'HP LaserJet', vendor: null } );
	} );
} );
