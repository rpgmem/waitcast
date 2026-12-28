import { describe, it, expect, afterEach, vi } from 'vitest';
import { createRequire } from 'node:module';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';
import path from 'node:path';

const require = createRequire( import.meta.url );
const { create, SETTLE_ASK } = require( '../../assets/js/console-close.js' );

const STRINGS = {
	closeDone: 'The day is already closed',
	closeQueueTitle: 'Close the queue\'s day',
	closeLocationTitle: 'Close the location\'s day',
	dayClosed: 'Location\'s day closed',
	queueClosed: 'Day of the queue %s closed',
	queuesClosed: 'The day of the queue %s is closed',
	queuesOpen: 'Still open: %s',
	queuesNoneOpen: 'Every queue of this desk is closed for the day.',
	undoLeft: '%s s to undo',
	waitingNone: 'nobody waiting',
	waitingOne: 'one waiting',
	waitingMany: '%s waiting',
	desksNone: 'no desk open',
	desksOne: 'one desk open',
	desksMany: '%s desks open',
};

const MARKUP = `
	<span data-wc-console="close-entry" data-wc-close-scope="queue" hidden><button type="button" data-wc-action="close-open" data-wc-close-scope="queue">Close</button><span data-wc-field="close-why" hidden></span></span>
	<span data-wc-console="close-entry" data-wc-close-scope="location" hidden><button type="button" data-wc-action="close-open" data-wc-close-scope="location">Close all</button><span data-wc-field="close-location-why" hidden></span></span>
	<div data-wc-console="close-pending" hidden><span data-wc-field="close-pending-text"></span><span data-wc-field="close-left"></span><button type="button" data-wc-action="close-undo" hidden>Undo</button></div>
	<div data-wc-state="queues-closed" hidden><span data-wc-field="queues-closed"></span><p data-wc-field="queues-open"></p></div>
	<dialog data-wc-console="close-dialog">
		<h2 data-wc-field="close-title"></h2>
		<fieldset data-wc-console="close-queues" hidden><div data-wc-console="close-queue-list"></div></fieldset>
		<p data-wc-field="close-counts"></p>
		<p data-wc-close-for="location">Location</p><p data-wc-close-for="queue">Queue</p>
		<input type="radio" name="mode" value="discard" data-wc-close-mode><input type="radio" name="mode" value="carry" data-wc-close-mode>
		<p data-wc-field="close-refused" hidden></p>
		<button type="button" data-wc-hold>Hold to close the day</button>
		<button type="button" data-wc-action="close-cancel">Cancel</button>
	</dialog>`;

function queue( id, extra ) {
	return Object.assign( { queue: id, name: 'Q' + id, allowed: true, waiting: 2, open_desks: 1, default_mode: 'discard' }, extra || {} );
}

/** The day close on a console root, with what the console would hand over. */
function mount( state, opts ) {
	vi.useFakeTimers();
	document.body.innerHTML = '<div data-root>' + MARKUP + '</div>';
	const root = document.querySelector( '[data-root]' );
	const s = { state, busy: false, now: state ? state.now : 0 };
	const field = ( scope, name ) => scope.querySelector( '[data-wc-field="' + name + '"]' );
	const env = {
		root,
		strings: STRINGS,
		holdMs: 1000,
		state: () => s.state,
		busy: () => s.busy,
		part: ( name ) => root.querySelector( '[data-wc-console="' + name + '"]' ),
		field,
		setText: ( scope, name, text ) => {
			const el = field( scope, name );
			if ( el ) {
				el.textContent = text;
			}
		},
		term: ( key, fallback ) => ( opts && opts.terms && opts.terms[ key ] ) || fallback,
		serverNow: () => s.now,
		movedOn: vi.fn( ( done ) => done ),
		act: vi.fn( () => Promise.resolve( { ok: true } ) ),
		refresh: vi.fn(),
		counted: ( count, none, one, many ) => ( 0 === count ? none : 1 === count ? one : many.replace( '%s', count ) ),
	};
	const closing = create( env );
	closing.wire();
	return { closing, env, s, root, dialog: () => root.querySelector( 'dialog' ), hold: () => root.querySelector( '[data-wc-hold]' ), text: ( name ) => field( root, name ).textContent };
}

const settle = async () => {
	await Promise.resolve();
	await Promise.resolve();
};

afterEach( () => {
	vi.useRealTimers();
	document.body.innerHTML = '';
} );

describe( 'whether the day is closed (#349, #579)', () => {
	it( 'reads the location closed for good, or in its Undo window', () => {
		expect( mount( null ).closing.locationClosed() ).toBe( false );
		expect( mount( { close: { closed: true } } ).closing.locationClosed() ).toBe( true );
		expect( mount( { close: { pending: [ { queue: 0 } ] } } ).closing.locationClosed() ).toBe( true );
		expect( mount( { close: { pending: [ { queue: 4 } ] } } ).closing.locationClosed() ).toBe( false );
	} );

	it( 'reads the desk\'s day closed when none of its queues is open and one closed', () => {
		expect( mount( { close: { open_queues: [], closed_queues: [ 'A' ] } } ).closing.isDayClosed() ).toBe( true );
		expect( mount( { close: { open_queues: [ 'B' ], closed_queues: [ 'A' ] } } ).closing.isDayClosed() ).toBe( false );
		expect( mount( { close: { open_queues: [], closed_queues: [] } } ).closing.isDayClosed() ).toBe( false );
		expect( mount( { close: { closed: true } } ).closing.isDayClosed() ).toBe( true );
	} );
} );

describe( 'the close entries and the closed card', () => {
	it( 'offers each scope it may close, and says why one may not', () => {
		const { closing, root } = mount( { now: 100, close: { queues: [ queue( 1 ) ], location: queue( 0, { allowed: false, why: 'A desk is open' } ), closed_queues: [ 'B' ], open_queues: [ 'C' ] } } );
		closing.renderClose();
		const entry = ( scope ) => root.querySelector( '[data-wc-console="close-entry"][data-wc-close-scope="' + scope + '"]' );
		expect( entry( 'queue' ).hidden ).toBe( false );
		expect( entry( 'queue' ).querySelector( 'button' ).disabled ).toBe( false );
		expect( entry( 'location' ).querySelector( 'button' ).disabled ).toBe( true );
		expect( root.querySelector( '[data-wc-field="close-location-why"]' ).textContent ).toBe( 'A desk is open' );
		expect( root.querySelector( '[data-wc-field="close-location-why"]' ).hidden ).toBe( false );
		expect( root.querySelector( '[data-wc-field="close-why"]' ).hidden ).toBe( true );
		const card = root.querySelector( '[data-wc-state="queues-closed"]' );
		expect( card.hidden ).toBe( false );
		expect( card.textContent ).toContain( 'The day of the queue B is closed' );
		expect( card.textContent ).toContain( 'Still open: C' );
	} );

	it( 'hides the closed card while a ticket is served, and names the location\'s terms', () => {
		const served = mount( { now: 1, serving: { id: 1 }, close: { closed_queues: [ 'B' ], open_queues: [] } } );
		served.closing.renderClose();
		expect( served.root.querySelector( '[data-wc-state="queues-closed"]' ).hidden ).toBe( true );
		const named = mount( { now: 1, close: { closed_queues: [ 'B' ], open_queues: [] } }, { terms: { noneOpen: 'Nothing open here' } } );
		named.closing.renderClose();
		expect( named.text( 'queues-open' ) ).toBe( 'Nothing open here' );
	} );
} );

describe( 'the dialog', () => {
	it( 'opens on the first queue it may close, with its counts and default mode, and closes the day when held', async () => {
		const { closing, env, dialog, hold, text } = mount( { close: { queues: [ queue( 1, { allowed: false, why: 'Busy' } ), queue( 2, { default_mode: 'carry', waiting: 0, open_desks: 3 } ) ] } } );
		closing.open( 'queue' );
		expect( dialog().hasAttribute( 'open' ) ).toBe( true );
		expect( text( 'close-title' ) ).toBe( 'Close the queue\'s day' );
		expect( text( 'close-counts' ) ).toBe( 'nobody waiting · 3 desks open' );
		expect( dialog().querySelector( '[value="carry"]' ).checked ).toBe( true );
		expect( dialog().querySelector( '[data-wc-close-for="location"]' ).hidden ).toBe( true );
		const choices = dialog().querySelectorAll( '[data-wc-close-queue]' );
		expect( [ ...choices ].map( ( c ) => [ c.value, c.checked, c.disabled ] ) ).toEqual( [ [ '1', false, true ], [ '2', true, false ] ] );
		expect( choices[ 0 ].nextSibling.textContent ).toBe( 'Q1 · Busy' );

		hold().dispatchEvent( new Event( 'pointerdown' ) );
		expect( hold().classList.contains( 'is-holding' ) ).toBe( true );
		vi.advanceTimersByTime( 999 );
		expect( env.act ).not.toHaveBeenCalled();
		vi.advanceTimersByTime( 1 );
		expect( env.act ).toHaveBeenCalledWith( 'POST', '/close', { mode: 'carry', queue: 2 } );
		expect( env.movedOn ).toHaveBeenCalled();
		await settle();
		expect( dialog().hasAttribute( 'open' ) ).toBe( false );
	} );

	it( 'closes the location\'s day with queue 0 and the mode chosen', () => {
		const { closing, env, dialog, hold, text } = mount( { close: { queues: [ queue( 1 ) ], location: { name: 'All', allowed: true, waiting: 1, open_desks: 1, default_mode: 'discard' } } } );
		closing.open( 'location' );
		expect( text( 'close-title' ) ).toBe( 'Close the location\'s day' );
		expect( dialog().querySelector( '[data-wc-console="close-queues"]' ).hidden ).toBe( true );
		const carry = dialog().querySelector( '[value="carry"]' );
		carry.checked = true;
		carry.dispatchEvent( new Event( 'change', { bubbles: true } ) );
		hold().dispatchEvent( new KeyboardEvent( 'keydown', { key: 'Enter' } ) );
		vi.advanceTimersByTime( 1000 );
		expect( env.act ).toHaveBeenCalledWith( 'POST', '/close', { mode: 'carry', queue: 0 } );
	} );

	it( 'lets the hold go when released early, and never holds while a request runs or when refused', () => {
		const { closing, env, s, hold, text } = mount( { close: { queues: [ queue( 1 ), queue( 2, { allowed: false } ) ] } } );
		closing.open( 'queue' );
		hold().dispatchEvent( new Event( 'pointerdown' ) );
		vi.advanceTimersByTime( 500 );
		hold().dispatchEvent( new Event( 'pointerup' ) );
		vi.advanceTimersByTime( 1000 );
		expect( env.act ).not.toHaveBeenCalled();
		s.busy = true;
		closing.holdStart();
		expect( hold().classList.contains( 'is-holding' ) ).toBe( false );
		s.busy = false;
		const other = document.querySelector( '[data-wc-close-queue][value="2"]' );
		other.disabled = false;
		other.checked = true;
		other.dispatchEvent( new Event( 'change', { bubbles: true } ) );
		expect( hold().disabled ).toBe( true );
		expect( text( 'close-refused' ) ).toBe( 'The day is already closed' );
	} );

	it( 'closes on Escape or the browser\'s cancel, giving the focus back to its entry', () => {
		const { closing, dialog, root } = mount( { close: { queues: [ queue( 1 ) ] } } );
		root.querySelector( '[data-wc-console="close-entry"][data-wc-close-scope="queue"]' ).hidden = false;
		closing.open( 'queue' );
		dialog().dispatchEvent( new KeyboardEvent( 'keydown', { key: 'Escape' } ) );
		expect( dialog().hasAttribute( 'open' ) ).toBe( false );
		expect( document.activeElement ).toBe( root.querySelector( '[data-wc-action="close-open"][data-wc-close-scope="queue"]' ) );
		closing.open( 'queue' );
		dialog().dispatchEvent( new Event( 'cancel', { cancelable: true } ) );
		expect( dialog().hasAttribute( 'open' ) ).toBe( false );
	} );

	it( 'keeps Tab inside the dialog', () => {
		const { closing, dialog } = mount( { close: { queues: [ queue( 1 ) ] } } );
		closing.open( 'queue' );
		const cancel = dialog().querySelector( '[data-wc-action="close-cancel"]' );
		cancel.focus();
		dialog().dispatchEvent( new KeyboardEvent( 'keydown', { key: 'Tab', bubbles: true } ) );
		expect( document.activeElement ).toBe( dialog().querySelector( '[data-wc-close-mode]' ) );
		dialog().dispatchEvent( new KeyboardEvent( 'keydown', { key: 'Tab', shiftKey: true, bubbles: true } ) );
		expect( document.activeElement ).toBe( cancel );
	} );

	it( 'does not open without a close to offer, and shuts when its offer is gone', () => {
		const none = mount( { close: { queues: [] } } );
		none.closing.open( 'queue' );
		expect( none.dialog().hasAttribute( 'open' ) ).toBe( false );
		const { closing, s, dialog } = mount( { now: 1, close: { queues: [ queue( 1 ) ] } } );
		closing.open( 'queue' );
		s.state = { now: 1, close: { queues: [] } };
		closing.renderClose();
		expect( dialog().hasAttribute( 'open' ) ).toBe( false );
	} );
} );

describe( 'the Undo window', () => {
	it( 'counts down on the server\'s clock and asks for the settled state once it is spent, at most every few seconds', () => {
		const { closing, s, env, root, text } = mount( { now: 100, close: { pending: [ { queue: 3, name: 'Q3', seconds_left: 5, can_undo: true } ] } } );
		closing.renderClose();
		const undo = root.querySelector( '[data-wc-action="close-undo"]' );
		expect( root.querySelector( '[data-wc-console="close-pending"]' ).hidden ).toBe( false );
		expect( text( 'close-pending-text' ) ).toBe( 'Day of the queue Q3 closed' );
		expect( text( 'close-left' ) ).toBe( '5 s to undo' );
		expect( undo.hidden ).toBe( false );
		expect( closing.firstPending().queue ).toBe( 3 );
		s.now = 105;
		closing.tickPending();
		expect( undo.hidden ).toBe( true );
		expect( text( 'close-left' ) ).toBe( '' );
		expect( env.refresh ).toHaveBeenCalledTimes( 1 );
		s.now = 105 + SETTLE_ASK - 1;
		closing.tickPending();
		expect( env.refresh ).toHaveBeenCalledTimes( 1 );
		s.now = 105 + SETTLE_ASK;
		closing.tickPending();
		expect( env.refresh ).toHaveBeenCalledTimes( 2 );
	} );

	it( 'names the location\'s close, and hides Undo with nothing pending', () => {
		const { closing, s, root, text } = mount( { now: 1, close: { pending: [ { queue: 0, seconds_left: 3 } ] } } );
		closing.renderClose();
		expect( text( 'close-pending-text' ) ).toBe( 'Location\'s day closed' );
		expect( root.querySelector( '[data-wc-action="close-undo"]' ).hidden ).toBe( true );
		s.state = { now: 1, close: {} };
		closing.renderClose();
		expect( root.querySelector( '[data-wc-console="close-pending"]' ).hidden ).toBe( true );
	} );
} );

describe( 'in the browser (#761)', () => {
	it( 'is `WaitCast.consoleClose`, beside what was there', () => {
		const file = path.resolve( __dirname, '../../assets/js/console-close.js' );
		const sandbox = { window: { WaitCast: { format: () => '' } } };
		vm.runInNewContext( readFileSync( file, 'utf8' ), sandbox, { filename: file } );
		expect( typeof sandbox.window.WaitCast.format ).toBe( 'function' );
		expect( Object.keys( sandbox.window.WaitCast.consoleClose ) ).toEqual( [ 'create', 'SETTLE_ASK' ] );
	} );
} );
