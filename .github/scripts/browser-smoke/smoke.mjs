/**
 * The devices and the console in a real browser (#538). Vitest drives each
 * script under jsdom, which has no layout, no media and no server, so a break
 * between a device page, its REST routes and its script passes every other
 * check. This script runs them in Chromium against a WordPress filled by
 * `.github/scripts/screenshots/seed.php`:
 *
 * 1. the panel boots and shows the board;
 * 2. the issuer issues a ticket and shows its code;
 * 3. that ticket's follow page shows the same code;
 * 4. the console's Next list turns to its second page;
 * 5. the console finishes its ticket and calls the next one, and the panel
 *    shows that call.
 *
 * Any uncaught page error, and any WaitCast REST answer of 400 or more,
 * fails the run.
 *
 * Usage:
 *   node .github/scripts/browser-smoke/smoke.mjs <base-url> <tokens.json>
 *
 * <tokens.json> is the file seed.php wrote. The account is read from
 * WAITCAST_SMOKE_USER / WAITCAST_SMOKE_PASS (default admin / admin, what a
 * throwaway install uses). Playwright is not a dependency of the plugin: the
 * script loads the one on NODE_PATH, as capture.mjs does.
 */

import { createRequire } from 'node:module';
import { readFileSync } from 'node:fs';

const { chromium } = createRequire( import.meta.url )( 'playwright' );

const [ rawBase, tokensFile ] = process.argv.slice( 2 );
const base = ( rawBase || '' ).replace( /\/$/, '' );
if ( ! base || ! tokensFile ) {
	console.error( 'Usage: node smoke.mjs <base-url> <tokens.json>' );
	process.exit( 1 );
}
const tokens = JSON.parse( readFileSync( tokensFile, 'utf8' ) );
const user = process.env.WAITCAST_SMOKE_USER || 'admin';
const pass = process.env.WAITCAST_SMOKE_PASS || 'admin';
const WAIT = 30000;

const failures = [];
const reported = new Set();
function check( label, ok, detail = '' ) {
	// A page that polls repeats a failure; it is reported once.
	if ( ! ok && reported.has( label + detail ) ) {
		return;
	}
	reported.add( label + detail );
	console.log( `${ ok ? 'PASS' : 'FAIL' }  ${ label }${ ok || ! detail ? '' : ` (${ detail })` }` );
	if ( ! ok ) {
		failures.push( label );
	}
}

/**
 * Record every uncaught error and every failed WaitCast REST answer of a page.
 *
 * @param {import('playwright').Page} page The page.
 * @param {string}                    name What the page is, for the report.
 */
function watch( page, name ) {
	page.on( 'pageerror', ( error ) => check( `${ name }: no page error`, false, error.message ) );
	page.on( 'response', ( response ) => {
		if ( response.url().includes( '/waitcast/v1/' ) && response.status() >= 400 ) {
			check( `${ name }: no failed request`, false, `${ response.status() } ${ new URL( response.url() ).pathname }` );
		}
	} );
}

/**
 * Wait for a condition, answering whether it held.
 *
 * @param {Promise<unknown>} promise What to wait for.
 * @return {Promise<boolean>} Whether it settled before the timeout.
 */
async function held( promise ) {
	try {
		await promise;
		return true;
	} catch {
		return false;
	}
}

/**
 * Open the device page as a paired device. The token lives in the browser,
 * so it is set before the page's own script reads it; fullscreen and a voice
 * are faked as capture.mjs does, because headless Chromium has neither.
 *
 * @param {import('playwright').Browser} browser  The browser.
 * @param {string}                       token    The device's token.
 * @param {{width: number, height: number}} viewport The screen.
 * @param {string}                       name     What the device is.
 * @return {Promise<import('playwright').Page>} The page.
 */
async function device( browser, token, viewport, name ) {
	const context = await browser.newContext( { viewport } );
	await context.addInitScript( ( value ) => {
		localStorage.setItem( 'waitcast-device-token', value );
		const media = window.matchMedia.bind( window );
		window.matchMedia = ( query ) => ( '(display-mode: fullscreen)' === query ? { matches: true, media: query, addEventListener() {}, removeEventListener() {} } : media( query ) );
		window.SitePwa = { api: 1, voice: () => Promise.resolve( { ok: true } ) };
	}, token );
	const page = await context.newPage();
	watch( page, name );
	await page.goto( `${ base }/waitcast/device/` );
	return page;
}

const browser = await chromium.launch();

try {
	// 1. The panel.
	const panel = await device( browser, tokens.panel, { width: 1920, height: 1080 }, 'panel' );
	check( 'the panel shows the board', await held( panel.locator( '[data-waitcast-panel="call"]' ).first().waitFor( { state: 'visible', timeout: WAIT } ) ) );

	// 2. The issuer issues a ticket.
	const issuer = await device( browser, tokens.issuer, { width: 1280, height: 800 }, 'issuer' );
	let ticket = null;
	issuer.on( 'response', async ( response ) => {
		if ( response.url().includes( '/issuer/tickets' ) && 'POST' === response.request().method() && response.ok() ) {
			ticket = await response.json().catch( () => null );
		}
	} );
	await issuer.locator( '[data-wc-screen="type"] [data-wc-type="general"]' ).click( { timeout: WAIT } );
	await issuer.locator( '[data-wc-issuer="services"] .wc-issuer-service' ).first().click( { timeout: WAIT } );
	await issuer.locator( '[data-wc-issuer="name"]' ).fill( 'Smoke Test Person' );
	await issuer.locator( '[data-wc-issuer="issue"]' ).click();
	const code = issuer.locator( '[data-wc-screen="issued"] [data-wc-issuer="code"]' );
	const issued = await held( code.waitFor( { state: 'visible', timeout: WAIT } ) );
	const shown = issued ? ( await code.textContent() ).trim() : '';
	check( 'the issuer issues a ticket and shows its code', issued && /^[A-Z]+\d+$/.test( shown ), shown );

	// 3. Its follow page.
	const follow = ticket && ( ticket.follow || ( ticket.ticket && ticket.ticket.follow ) );
	check( 'the issued ticket has a follow address', !! follow );
	if ( follow ) {
		const phone = await ( await browser.newContext( { viewport: { width: 390, height: 844 } } ) ).newPage();
		watch( phone, 'follow page' );
		await phone.goto( follow );
		const followCode = phone.locator( '[data-wc-follow="code"]' );
		const followed = await held( followCode.waitFor( { state: 'visible', timeout: WAIT } ) );
		check( 'the follow page shows the ticket', followed && ( await followCode.textContent() ).trim() === shown, followed ? await followCode.textContent() : '' );
	}

	// 4 and 5. The console, signed in.
	const desk = await ( await browser.newContext( { viewport: { width: 1440, height: 900 } } ) ).newPage();
	watch( desk, 'console' );
	await desk.goto( `${ base }/wp-login.php` );
	await desk.fill( '#user_login', user );
	await desk.fill( '#user_pass', pass );
	await Promise.all( [ desk.waitForNavigation(), desk.click( '#wp-submit' ) ] );
	await desk.goto( `${ base }/console/` );
	const working = await held( desk.locator( '[data-wc-screen="work"]' ).waitFor( { state: 'visible', timeout: WAIT } ) );
	check( 'the console opens at the desk', working );

	const range = desk.locator( '[data-wc-pager="next"] [data-wc-field="range"]' );
	if ( await held( desk.locator( '[data-wc-pager="next"]' ).waitFor( { state: 'visible', timeout: WAIT } ) ) ) {
		await desk.locator( '[data-wc-page="next"][data-wc-step="1"]' ).click();
		check( 'the Next list turns to its second page', await held( desk.waitForFunction( ( el ) => /^11\D/.test( el.textContent.trim() ), await range.elementHandle(), { timeout: WAIT } ) ), await range.textContent() );
	} else {
		check( 'the Next list shows its pager', false );
	}

	await desk.locator( '[data-wc-state="serving"] [data-wc-action="finish"]' ).click( { timeout: WAIT } );
	await desk.locator( '[data-wc-state="free"] [data-wc-action="call"]' ).click( { timeout: WAIT } );
	const serving = desk.locator( '[data-wc-state="serving"] [data-wc-field="code"]' );
	const called = await held( desk.waitForFunction( ( el ) => !! el.offsetParent && '' !== el.textContent.trim(), await serving.elementHandle(), { timeout: WAIT } ) );
	// The field holds the code as its first text, then a priority level's
	// mark ("80+") as an element: only the text is the code.
	const calledCode = called ? await serving.evaluate( ( el ) => ( el.firstChild && 3 === el.firstChild.nodeType ? el.firstChild.textContent : '' ).trim() ) : '';
	check( 'the console finishes and calls the next ticket', called, calledCode );

	if ( calledCode ) {
		const onPanel = await held( panel.waitForFunction( ( wanted ) => [ ...document.querySelectorAll( '.wc-panel-ticket' ) ].some( ( el ) => el.textContent.trim() === wanted ), calledCode, { timeout: WAIT } ) );
		check( 'the panel shows the call', onPanel, calledCode );
	}
} finally {
	await browser.close();
}

if ( failures.length ) {
	console.error( `\n${ failures.length } check(s) failed.` );
	process.exit( 1 );
}
console.log( '\nAll checks passed.' );
