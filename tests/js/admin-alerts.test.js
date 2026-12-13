import { describe, it, expect, beforeEach, vi } from 'vitest';
import { createRequire } from 'node:module';
import { readFileSync } from 'node:fs';
import { runInThisContext } from 'node:vm';

const require = createRequire( import.meta.url );
const { init, isFor } = require( '../../assets/js/admin-alerts.js' );

function page( { emergency = true, recent = true } = {} ) {
	document.body.innerHTML = `<form data-wc-alerts action="#">
		<input type="radio" name="kind" value="message" checked data-wc-alerts-kind>
		${ emergency ? '<input type="radio" name="kind" value="emergency" data-wc-alerts-kind>' : '' }
		<ul>
			${ emergency ? '<li data-wc-alerts-only="emergency"><input type="checkbox" name="where[]" value="all" data-wc-alerts-all data-wc-alerts-label="Every location"></li>' : '' }
			<li data-wc-alerts-location>
				<input type="checkbox" name="where[]" value="location:1" data-wc-alerts-parent data-wc-alerts-label="Reception">
				<ul>
					<li><input type="checkbox" name="where[]" value="panel:1" data-wc-alerts-child data-wc-alerts-label="Reception · Hall"></li>
					<li><input type="checkbox" name="where[]" value="panel:2" data-wc-alerts-child data-wc-alerts-label="Reception · Side"></li>
				</ul>
			</li>
		</ul>
		<p data-wc-alerts-prompt hidden>Tick a target.</p>
		<div data-wc-alerts-rest>
		${ emergency ? `<fieldset data-wc-alerts-only="emergency">
			<input type="radio" name="level" value="yellow" data-wc-alerts-level data-wc-alerts-label="Attention">
			<input type="radio" name="level" value="red" data-wc-alerts-level data-wc-alerts-label="Emergency">
		</fieldset>` : '' }
		<input name="title" required data-wc-alerts-title>
		<textarea name="body" data-wc-alerts-body></textarea>
		<label data-wc-alerts-only="message"><input type="radio" name="minutes" value="5" checked data-wc-alerts-default="message"></label>
		<label data-wc-alerts-only="message emergency"><input type="radio" name="minutes" value="15" data-wc-alerts-default="emergency"></label>
		<label data-wc-alerts-only="emergency"><input type="radio" name="minutes" value="120" data-wc-alerts-default=""></label>
		<label><input type="radio" name="minutes" value="other" data-wc-alerts-other></label>
		<p data-wc-alerts-custom><input type="number" name="minutes_custom" value="5"></p>
		<div data-wc-alerts-preview hidden><div data-wc-alerts-screen>
			<span data-wc-alerts-show="level"></span><strong data-wc-alerts-show="title"></strong><span data-wc-alerts-show="body"></span>
		</div></div>
		<div data-wc-alerts-confirm hidden>
			<dd data-wc-alerts-sum="level"></dd><dd data-wc-alerts-sum="where"></dd><dd data-wc-alerts-sum="minutes"></dd>
			<button type="button" data-wc-alerts-yes>Send now</button><button type="button" data-wc-alerts-no>Back</button>
		</div>
		<p data-wc-alerts-submit><button type="submit">Send</button></p>
		</div>
	</form>
	${ recent ? `<section data-wc-alerts-recent hidden>
		<button type="button" data-wc-alerts-reuse data-kind="emergency" data-level="red" data-title="Again" data-body="Body"><span>Use again</span></button>
		<button type="button" data-wc-alerts-reuse data-kind="message" data-level="" data-title="Plain" data-body="">Use</button>
	</section>` : '' }`;
}

const q = ( selector ) => document.querySelector( selector );

function pick( selector ) {
	const el = q( selector );
	el.checked = true;
	el.dispatchEvent( new Event( 'change', { bubbles: true } ) );
	return el;
}

function untick( selector ) {
	const el = q( selector );
	el.checked = false;
	el.dispatchEvent( new Event( 'change', { bubbles: true } ) );
}

function type( selector, value ) {
	const el = q( selector );
	el.value = value;
	el.dispatchEvent( new Event( 'input', { bubbles: true } ) );
}

function submit() {
	const event = new Event( 'submit', { bubbles: true, cancelable: true } );
	q( '[data-wc-alerts]' ).dispatchEvent( event );
	return event;
}

describe( 'the Alerts form (#286)', () => {
	beforeEach( () => {
		page();
	} );

	it( 'does nothing without the form', () => {
		document.body.innerHTML = '';
		expect( init( window ) ).toBeNull();
	} );

	it( 'reads which kinds an element is for', () => {
		const el = document.createElement( 'span' );
		el.setAttribute( 'data-wc-alerts-only', 'message emergency' );
		expect( isFor( el, 'emergency' ) ).toBe( true );
		expect( isFor( document.createElement( 'span' ), 'message' ) ).toBe( false );
	} );

	it( 'hides and disables what a message does not use', () => {
		init( window );
		expect( q( '[data-wc-alerts-all]' ).disabled ).toBe( true );
		expect( q( '[data-wc-alerts-all]' ).closest( 'li' ).hidden ).toBe( true );
		expect( q( '[data-wc-alerts-level]' ).disabled ).toBe( true );
		expect( q( 'input[value="120"]' ).disabled ).toBe( true );
		expect( q( 'input[value="5"]' ).disabled ).toBe( false );
		expect( q( '[data-wc-alerts-custom]' ).hidden ).toBe( true );
		expect( q( '[data-wc-alerts-preview]' ).hidden ).toBe( false );
	} );

	it( 'switches to an emergency, moving to its default duration', () => {
		const form = init( window );
		pick( 'input[name="kind"][value="emergency"]' );
		expect( form.kind() ).toBe( 'emergency' );
		expect( q( '[data-wc-alerts-all]' ).disabled ).toBe( false );
		expect( q( 'input[value="5"]' ).disabled ).toBe( true );
		expect( q( 'input[value="15"]' ).checked ).toBe( true );
		pick( 'input[value="120"]' );
		pick( 'input[name="kind"][value="message"]' );
		expect( q( 'input[value="5"]' ).checked ).toBe( true, 'A hidden choice falls back to the kind\'s default.' );
	} );

	it( 'keeps a duration both kinds offer', () => {
		init( window );
		pick( 'input[value="15"]' );
		pick( 'input[name="kind"][value="emergency"]' );
		expect( q( 'input[value="15"]' ).checked ).toBe( true );
	} );

	it( 'asks for the minutes only under Other', () => {
		init( window );
		const input = q( '[data-wc-alerts-custom] input' );
		expect( input.disabled ).toBe( true );
		pick( '[data-wc-alerts-other]' );
		expect( q( '[data-wc-alerts-custom]' ).hidden ).toBe( false );
		expect( input.required ).toBe( true );
		expect( input.disabled ).toBe( false );
	} );

	it( 'ticks a location\'s panels with it and leaves them out of the post', () => {
		init( window );
		const children = document.querySelectorAll( '[data-wc-alerts-child]' );
		pick( '[data-wc-alerts-child][value="panel:1"]' );
		expect( q( '[data-wc-alerts-parent]' ).indeterminate ).toBe( true );
		pick( '[data-wc-alerts-parent]' );
		expect( [ ...children ].every( ( c ) => c.checked && c.disabled ) ).toBe( true );
		expect( q( '[data-wc-alerts-parent]' ).indeterminate ).toBe( false );
		untick( '[data-wc-alerts-parent]' );
		expect( [ ...children ].some( ( c ) => c.checked || c.disabled ) ).toBe( false );
	} );

	it( 'unticks the location when one of its panels leaves', () => {
		init( window );
		pick( '[data-wc-alerts-parent]' );
		const child = q( '[data-wc-alerts-child][value="panel:2"]' );
		child.disabled = false;
		untick( '[data-wc-alerts-child][value="panel:2"]' );
		expect( q( '[data-wc-alerts-parent]' ).checked ).toBe( false );
		expect( q( '[data-wc-alerts-child][value="panel:1"]' ).checked ).toBe( true );
	} );

	it( 'lets every location hold the rest', () => {
		init( window );
		pick( 'input[name="kind"][value="emergency"]' );
		pick( '[data-wc-alerts-all]' );
		expect( q( '[data-wc-alerts-parent]' ).disabled ).toBe( true );
		expect( q( '[data-wc-alerts-child]' ).disabled ).toBe( true );
	} );

	it( 'shows the rest of the form only once a location or panel is ticked (#419)', () => {
		page();
		init( window );
		const rest = q( '[data-wc-alerts-rest]' );
		const prompt = q( '[data-wc-alerts-prompt]' );
		expect( rest.hidden ).toBe( true );
		expect( prompt.hidden ).toBe( false );

		pick( '[data-wc-alerts-child][value="panel:2"]' );
		expect( rest.hidden ).toBe( false );
		expect( prompt.hidden ).toBe( true );
		q( '[data-wc-alerts-title]' ).value = 'Kept';
		untick( '[data-wc-alerts-child][value="panel:2"]' );
		expect( rest.hidden ).toBe( true );
		expect( q( '[data-wc-alerts-title]' ).value ).toBe( 'Kept' );

		pick( '[data-wc-alerts-parent]' );
		expect( rest.hidden ).toBe( false );
		untick( '[data-wc-alerts-parent]' );

		// Every location counts only for an emergency, where it is enabled.
		pick( '[data-wc-alerts-all]' );
		expect( rest.hidden ).toBe( true );
		pick( '[data-wc-alerts-kind][value="emergency"]' );
		expect( rest.hidden ).toBe( false );
	} );

	it( 'draws the preview in the level\'s colours', () => {
		init( window );
		type( '[data-wc-alerts-title]', 'Water' );
		type( '[data-wc-alerts-body]', 'Off at noon' );
		const screen = q( '[data-wc-alerts-screen]' );
		expect( screen.className ).toBe( 'wc-alerts-screen is-message' );
		expect( q( '[data-wc-alerts-show="title"]' ).textContent ).toBe( 'Water' );
		expect( q( '[data-wc-alerts-show="body"]' ).textContent ).toBe( 'Off at noon' );
		expect( q( '[data-wc-alerts-show="level"]' ).textContent ).toBe( '' );
		pick( 'input[name="kind"][value="emergency"]' );
		expect( screen.className ).toBe( 'wc-alerts-screen is-level-red' );
		pick( '[data-wc-alerts-level][value="yellow"]' );
		expect( screen.className ).toBe( 'wc-alerts-screen is-level-yellow' );
		expect( q( '[data-wc-alerts-show="level"]' ).textContent ).toBe( 'Attention' );
	} );

	it( 'sends a message without asking', () => {
		init( window );
		expect( submit().defaultPrevented ).toBe( false );
	} );

	it( 'asks before an emergency, with a summary, and goes back on Back', () => {
		init( window );
		pick( 'input[name="kind"][value="emergency"]' );
		pick( '[data-wc-alerts-level][value="red"]' );
		pick( '[data-wc-alerts-child][value="panel:1"]' );
		pick( '[data-wc-alerts-child][value="panel:2"]' );
		pick( '[data-wc-alerts-other]' );
		q( '[data-wc-alerts-custom] input' ).value = '45';
		expect( submit().defaultPrevented ).toBe( true );
		expect( q( '[data-wc-alerts-confirm]' ).hidden ).toBe( false );
		expect( q( '[data-wc-alerts-submit]' ).hidden ).toBe( true );
		expect( q( '[data-wc-alerts-sum="level"]' ).textContent ).toBe( 'Emergency' );
		expect( q( '[data-wc-alerts-sum="where"]' ).textContent ).toBe( 'Reception · Hall, Reception · Side' );
		expect( q( '[data-wc-alerts-sum="minutes"]' ).textContent ).toBe( '45' );
		q( '[data-wc-alerts-no]' ).click();
		expect( q( '[data-wc-alerts-confirm]' ).hidden ).toBe( true );
		expect( q( '[data-wc-alerts-submit]' ).hidden ).toBe( false );
	} );

	it( 'names every location in the summary and sends on Send now', () => {
		init( window );
		const form = q( '[data-wc-alerts]' );
		const sent = vi.fn( ( event ) => event.preventDefault() );
		pick( 'input[name="kind"][value="emergency"]' );
		pick( '[data-wc-alerts-all]' );
		type( '[data-wc-alerts-title]', 'Leave' );
		submit();
		expect( q( '[data-wc-alerts-sum="where"]' ).textContent ).toBe( 'Every location' );
		expect( q( '[data-wc-alerts-sum="level"]' ).textContent ).toBe( '' );
		expect( q( '[data-wc-alerts-sum="minutes"]' ).textContent ).toBe( '15' );
		form.addEventListener( 'submit', sent );
		q( '[data-wc-alerts-yes]' ).click();
		expect( sent ).toHaveBeenCalledTimes( 1 );
		expect( sent.mock.calls[ 0 ][ 0 ].defaultPrevented ).toBe( true, 'Only the test listener stopped it; the form let it go.' );
	} );

	it( 'falls back to submit() without requestSubmit', () => {
		init( window );
		const form = q( '[data-wc-alerts]' );
		form.requestSubmit = undefined;
		form.submit = vi.fn();
		pick( 'input[name="kind"][value="emergency"]' );
		submit();
		q( '[data-wc-alerts-yes]' ).click();
		expect( form.submit ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'shows the recent alerts and fills the form with one', () => {
		init( window );
		expect( q( '[data-wc-alerts-recent]' ).hidden ).toBe( false );
		q( '[data-wc-alerts-reuse] span' ).click();
		expect( q( 'input[name="kind"][value="emergency"]' ).checked ).toBe( true );
		expect( q( '[data-wc-alerts-level][value="red"]' ).checked ).toBe( true );
		expect( q( '[data-wc-alerts-title]' ).value ).toBe( 'Again' );
		expect( q( '[data-wc-alerts-body]' ).value ).toBe( 'Body' );
		// No target yet: the first one takes the focus (#419).
		expect( document.activeElement ).toBe( q( '[data-wc-alerts-all]' ) );
		pick( '[data-wc-alerts-parent]' );
		q( '[data-wc-alerts-reuse] span' ).click();
		expect( document.activeElement ).toBe( q( '[data-wc-alerts-title]' ) );
		expect( q( '[data-wc-alerts-show="title"]' ).textContent ).toBe( 'Again' );
		document.querySelectorAll( '[data-wc-alerts-reuse]' )[ 1 ].click();
		expect( q( 'input[name="kind"][value="message"]' ).checked ).toBe( true );
		expect( q( '[data-wc-alerts-body]' ).value ).toBe( '' );
		q( '[data-wc-alerts-recent]' ).click();
	} );

	it( 'works with messages only, and with a bare form', () => {
		page( { emergency: false, recent: false } );
		const form = init( window );
		expect( form.kind() ).toBe( 'message' );
		form.reuse( document.createElement( 'button' ) );
		expect( q( '[data-wc-alerts-title]' ).value ).toBe( '' );

		document.body.innerHTML = '<form data-wc-alerts><input type="radio" name="kind" value="message" data-wc-alerts-kind></form>';
		const bare = init( window );
		expect( bare.kind() ).toBe( 'message' );
		const event = new Event( 'submit', { cancelable: true } );
		document.querySelector( 'form' ).dispatchEvent( event );
		expect( event.defaultPrevented ).toBe( false );
	} );

	it( 'starts by itself in a page', () => {
		const file = require.resolve( '../../assets/js/admin-alerts.js' );
		const source = readFileSync( file, 'utf8' ).replace( "typeof module === 'object' && module.exports", 'false' );
		page();
		runInThisContext( source, { filename: file } );
		expect( q( '[data-wc-alerts-recent]' ).hidden ).toBe( false );
	} );
} );
