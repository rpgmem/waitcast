import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest';
import { createRequire } from 'node:module';

const require = createRequire( import.meta.url );
const { init, snapshot, POLL } = require( '../../assets/js/admin-print-test.js' );

const WAITING = { active: false, reason: '', waiting: true, status: 'waiting', message: 'Sent to the issuer.' };
const PRINTED = { active: true, reason: '', waiting: false, status: 'printed', message: 'Printed at 14:32.' };

function markup( { disabled = false, reason = '', waiting = false, paper = 'ticket' } = {} ) {
	document.body.innerHTML = `
		<form id="waitcast-issuer"><input name="print_width" value="80"><input type="checkbox" name="print" value="1" checked></form>
		<button type="button" data-wc-print-test-button="ticket" data-wc-print-test-idle="Print test" ${ disabled ? 'disabled' : '' }><span data-wc-print-test-label>Print test</span></button>
		<button type="button" data-wc-print-test-button="tables" data-wc-print-test-idle="Test tables" ${ disabled ? 'disabled' : '' }><span data-wc-print-test-label>Test tables</span></button>
		<div data-wc-print-test="7" data-wc-print-test-waiting="${ waiting ? '1' : '0' }" data-wc-print-test-paper="${ paper }"
			data-wc-print-test-busy="Printing…"
			data-wc-print-test-dirty="Save first." data-wc-print-test-failed="Could not send.">
			<p data-wc-print-test-reason ${ reason ? '' : 'hidden' }>${ reason }</p>
			<p class="wc-print-test-result" data-wc-print-test-result></p>
		</div>`;
}

const $ = ( selector ) => document.querySelector( selector );
const button = () => $( '[data-wc-print-test-button]' );
const label = () => $( '[data-wc-print-test-label]' ).textContent;
const tables = () => $( '[data-wc-print-test-button="tables"]' );
const tablesLabel = () => tables().querySelector( '[data-wc-print-test-label]' ).textContent;
const reason = () => $( '[data-wc-print-test-reason]' );
const result = () => $( '[data-wc-print-test-result]' );

function answer( ok, data ) {
	return Promise.resolve( { ok, json: () => ( undefined === data ? Promise.reject( new Error( 'no json' ) ) : Promise.resolve( data ) ) } );
}

describe( 'the Print test button', () => {
	let win;

	beforeEach( () => {
		vi.useFakeTimers();
		win = { document, FormData: window.FormData, setTimeout, clearTimeout, fetch: vi.fn(), waitcastPrintTest: { root: 'https://x.test/wp-json/waitcast/v1/devices/', nonce: 'n1' } };
	} );

	afterEach( () => {
		vi.useRealTimers();
		document.body.innerHTML = '';
	} );

	it( 'does nothing on a screen without the card', () => {
		document.body.innerHTML = '';
		expect( init( win ) ).toBeNull();
	} );

	it( 'asks the issuer, shows the request waiting and reads it until it is answered', async () => {
		markup();
		const controls = init( win );
		win.fetch.mockReturnValueOnce( answer( true, WAITING ) );
		button().click();
		expect( button().disabled ).toBe( true );
		expect( label() ).toBe( 'Printing…' );
		await vi.advanceTimersByTimeAsync( 0 );
		expect( win.fetch ).toHaveBeenCalledWith( 'https://x.test/wp-json/waitcast/v1/devices/7/print-test?_locale=user', expect.objectContaining( { method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json', 'X-WP-Nonce': 'n1', 'Content-Type': 'application/json' }, body: '{"paper":"ticket"}' } ) );
		expect( result().textContent ).toBe( 'Sent to the issuer.' );
		expect( result().className ).toBe( 'wc-print-test-result is-waiting' );
		expect( label() ).toBe( 'Printing…' );

		win.fetch.mockReturnValueOnce( answer( false ) );
		await vi.advanceTimersByTimeAsync( POLL );
		expect( win.fetch ).toHaveBeenLastCalledWith( expect.stringMatching( /\/7\/print-test\?_locale=user$/ ), expect.objectContaining( { method: 'GET', headers: { Accept: 'application/json', 'X-WP-Nonce': 'n1' } } ) );
		expect( result().textContent ).toBe( 'Sent to the issuer.' );

		win.fetch.mockReturnValueOnce( answer( true, PRINTED ) );
		await vi.advanceTimersByTimeAsync( POLL );
		expect( result().className ).toBe( 'wc-print-test-result is-printed' );
		expect( result().textContent ).toBe( 'Printed at 14:32.' );
		expect( button().disabled ).toBe( false );
		expect( label() ).toBe( 'Print test' );
		const calls = win.fetch.mock.calls.length;
		await vi.advanceTimersByTimeAsync( POLL * 3 );
		expect( win.fetch.mock.calls.length ).toBe( calls );
		expect( typeof controls.read ).toBe( 'function' );
	} );

	it( 'asks for the table test with its own button, which alone says it prints (#610)', async () => {
		markup();
		init( win );
		win.fetch.mockReturnValueOnce( answer( true, { ...WAITING, paper: 'tables' } ) );
		tables().click();
		expect( tablesLabel() ).toBe( 'Printing…' );
		expect( label() ).toBe( 'Print test' );
		expect( button().disabled ).toBe( true );
		await vi.advanceTimersByTimeAsync( 0 );
		expect( win.fetch ).toHaveBeenCalledWith( expect.stringMatching( /\/7\/print-test\?_locale=user$/ ), expect.objectContaining( { method: 'POST', body: '{"paper":"tables"}' } ) );
		expect( tablesLabel() ).toBe( 'Printing…' );
		expect( label() ).toBe( 'Print test' );
		win.fetch.mockReturnValueOnce( answer( true, { ...PRINTED, paper: 'tables' } ) );
		await vi.advanceTimersByTimeAsync( POLL );
		expect( tablesLabel() ).toBe( 'Test tables' );
		expect( tables().disabled ).toBe( false );
	} );

	it( 'shows which paper waits when the page opens on a table test', () => {
		markup( { disabled: true, waiting: true, paper: 'tables' } );
		init( win );
		expect( tablesLabel() ).toBe( 'Printing…' );
		expect( label() ).toBe( 'Print test' );
	} );

	it( 'reads a request already waiting when the page opens, and keeps reading through a network error', async () => {
		markup( { disabled: true, waiting: true } );
		init( win );
		expect( label() ).toBe( 'Printing…' );
		win.fetch.mockImplementationOnce( () => Promise.reject( new Error( 'down' ) ) );
		await vi.advanceTimersByTimeAsync( POLL );
		win.fetch.mockReturnValueOnce( answer( true, { ...PRINTED, status: 'failed', message: 'Out of paper.' } ) );
		await vi.advanceTimersByTimeAsync( POLL );
		expect( win.fetch ).toHaveBeenCalledTimes( 2 );
		expect( result().className ).toBe( 'wc-print-test-result is-failed' );
		expect( result().textContent ).toBe( 'Out of paper.' );
	} );

	it( 'keeps the site\'s reason and stays off when it may not ask', () => {
		markup( { disabled: true, reason: 'Printing is off on this issuer.' } );
		const controls = init( win );
		expect( button().disabled ).toBe( true );
		expect( reason().hidden ).toBe( false );
		expect( reason().textContent ).toBe( 'Printing is off on this issuer.' );
		return controls.ask().then( () => {
			expect( win.fetch ).not.toHaveBeenCalled();
		} );
	} );

	it( 'asks to save first while the form has changes, and lets go once they are undone', () => {
		markup();
		const controls = init( win );
		expect( reason().hidden ).toBe( true );
		const width = $( '[name="print_width"]' );
		width.value = '58';
		width.dispatchEvent( new window.Event( 'input', { bubbles: true } ) );
		expect( controls.dirty() ).toBe( true );
		expect( button().disabled ).toBe( true );
		expect( reason().textContent ).toBe( 'Save first.' );
		expect( reason().hidden ).toBe( false );
		width.value = '80';
		width.dispatchEvent( new window.Event( 'change', { bubbles: true } ) );
		expect( button().disabled ).toBe( false );
		expect( reason().hidden ).toBe( true );
	} );

	it( 'says why the site refused, or that it could not be sent', async () => {
		markup();
		init( win );
		win.fetch.mockReturnValueOnce( answer( false, { message: 'A test is already waiting for the issuer.' } ) );
		button().click();
		await vi.advanceTimersByTimeAsync( 0 );
		expect( result().textContent ).toBe( 'A test is already waiting for the issuer.' );
		expect( result().className ).toBe( 'wc-print-test-result is-failed' );
		expect( button().disabled ).toBe( false );

		win.fetch.mockReturnValueOnce( answer( false ) );
		button().click();
		await vi.advanceTimersByTimeAsync( 0 );
		expect( result().textContent ).toBe( 'Could not send.' );

		win.fetch.mockImplementationOnce( () => Promise.reject( new Error( 'down' ) ) );
		button().click();
		await vi.advanceTimersByTimeAsync( 0 );
		expect( result().textContent ).toBe( 'Could not send.' );
		expect( label() ).toBe( 'Print test' );
	} );

	it( 'cannot send without the route', async () => {
		markup();
		delete win.waitcastPrintTest;
		init( win );
		button().click();
		await vi.advanceTimersByTimeAsync( 0 );
		expect( win.fetch ).not.toHaveBeenCalled();
		expect( result().textContent ).toBe( 'Could not send.' );
	} );

	it( 'works on a card with no form and no result line', async () => {
		markup();
		$( '#waitcast-issuer' ).remove();
		result().remove();
		const controls = init( win );
		expect( controls.dirty() ).toBe( false );
		win.fetch.mockReturnValueOnce( answer( true, { active: 'yes' } ) );
		button().click();
		await vi.advanceTimersByTimeAsync( 0 );
		expect( button().disabled ).toBe( true, 'only a true active turns it on' );
		expect( reason().hidden ).toBe( true );
	} );

	it( 'reads a form\'s fields in order, files as empty', () => {
		document.body.innerHTML = '<form id="f"><input name="a" value="1"><input type="file" name="b"><input name="a" value="2"></form>';
		expect( snapshot( $( '#f' ), window ) ).toBe( 'a=1&b=&a=2' );
	} );
} );
