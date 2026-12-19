import { vi } from 'vitest';
import { createRequire } from 'node:module';

const require = createRequire( import.meta.url );
const { BRIDGE, BRIDGE_API } = require( '../../assets/js/printer-link.js' );

/**
 * A local bridge (#605) as `bridge/README.md` describes it, behind a fetch.
 * `state` is what it answers; `calls` what it was asked.
 */
export function fakeBridge( overrides ) {
	const state = Object.assign( {
		api: BRIDGE_API,
		version: '1.9.0',
		printers: [
			{ name: 'EPSON TM-T20X Receipt', port_kind: 'usb', receipt: true, physical: true },
			{ name: 'HP LaserJet', port_kind: 'network', receipt: false, physical: true },
		],
		virtual: [ { name: 'Microsoft Print to PDF', port_kind: 'virtual', receipt: false, physical: false } ],
		selected: '',
		connected: true,
		paper: 'ok',
		print: 200,
		down: false,
		hang: null,
	}, overrides );
	const calls = [];
	const reply = ( status, data ) => ( { ok: status < 300, status, json: () => ( undefined === data ? Promise.reject( new Error( 'no body' ) ) : Promise.resolve( data ) ) } );
	const fetch = vi.fn( ( url, options ) => {
		const path = url.slice( BRIDGE.length );
		calls.push( { path, method: options.method, body: options.body, headers: options.headers } );
		if ( state.down ) {
			return Promise.reject( new TypeError( 'Failed to fetch' ) );
		}
		if ( state.hang === path ) {
			return new Promise( () => {} );
		}
		if ( '/v1/version' === path ) {
			return Promise.resolve( reply( 200, { api: state.api, version: state.version } ) );
		}
		if ( '/v1/printers' === path || '/v1/printers?all=1' === path ) {
			const all = path.endsWith( 'all=1' );
			return Promise.resolve( reply( 200, { printers: all ? state.printers.concat( state.virtual ) : state.printers, selected: state.selected } ) );
		}
		if ( '/v1/printer' === path ) {
			const name = JSON.parse( options.body ).name;
			if ( ! state.printers.concat( state.virtual ).some( ( printer ) => printer.name === name ) ) {
				return Promise.resolve( reply( 404, { error: 'unknown_printer' } ) );
			}
			state.selected = name;
			return Promise.resolve( reply( 200, { name } ) );
		}
		if ( '/v1/status' === path ) {
			return Promise.resolve( reply( 200, { printer: state.selected, connected: state.connected, paper: state.paper } ) );
		}
		if ( '/v1/print' === path ) {
			return Promise.resolve( 200 === state.print ? reply( 200, { printed: options.body.length } ) : reply( state.print, { error: 'print_failed' } ) );
		}
		return Promise.resolve( reply( 404 ) );
	} );
	return { state, calls, fetch };
}

