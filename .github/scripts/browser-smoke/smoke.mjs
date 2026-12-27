/**
 * The devices and the console in a real browser (#538). Vitest drives each
 * script under jsdom, which has no layout, no media and no server, so a break
 * between a device page, its REST routes and its script passes every other
 * check. This script runs them in Chromium against a WordPress filled by
 * `.github/scripts/screenshots/seed.php`:
 *
 * 1. the panel boots and shows the board, and the line under its logo
 *    (weather, clock, device state) is one line that fits its column at
 *    1920×1080, 1280×720 and 1080×1920 (#816);
 * 2. the issuer issues a ticket and shows its code;
 * 3. that ticket's follow page shows the same code;
 * 4. the console's Next list turns to its second page;
 * 5. the console finishes its ticket and calls the next one, and the panel
 *    shows that call;
 * 6. an issuer on a computer finds the local bridge (answered here, never a
 *    real program), chooses its printer and sends the test paper to it;
 * 7. two panels of a sync group (#651), opened seconds apart, show the
 *    same slot.
 * 8. a panel plays an online video's HLS stream (#652), made locally by the
 *    workflow, natively and through hls.js.
 *
 * Any uncaught page error, and any WaitCast REST answer of 400 or more,
 * fails the run. So does a serious or critical axe-core finding on any screen
 * it stops at (#627), unless ACCEPTED names it with its reason.
 *
 * Usage:
 *   node .github/scripts/browser-smoke/smoke.mjs <base-url> <tokens.json>
 *
 * <tokens.json> is the file seed.php wrote, run with WAITCAST_SMOKE=1 so it
 * also pairs the bridge issuer, the sync group's panels and the online video's panel. The account is read from
 * WAITCAST_SMOKE_USER / WAITCAST_SMOKE_PASS (default admin / admin, what a
 * throwaway install uses). Playwright and axe-core are not dependencies of
 * the plugin: the script loads the ones on NODE_PATH, as capture.mjs does,
 * and the workflow pins both.
 */

import { createRequire } from 'node:module';
import { readFileSync } from 'node:fs';

const load = createRequire( import.meta.url );
const { chromium } = load( 'playwright' );
const axeSource = load( 'axe-core' ).source;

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
 * The console errors each page logged, read when a check on it fails so the
 * report names a cause (#819).
 *
 * @type {Map<import('playwright').Page, string[]>}
 */
const consoleErrors = new Map();

/**
 * Record every uncaught error and every failed WaitCast REST answer of a page.
 *
 * @param {import('playwright').Page} page The page.
 * @param {string}                    name What the page is, for the report.
 */
function watch( page, name ) {
	consoleErrors.set( page, [] );
	page.on( 'console', ( message ) => {
		if ( 'error' === message.type() ) {
			consoleErrors.get( page ).push( message.text() );
		}
	} );
	page.on( 'pageerror', ( error ) => check( `${ name }: no page error`, false, error.message ) );
	page.on( 'response', ( response ) => {
		if ( response.url().includes( '/waitcast/v1/' ) && response.status() >= 400 ) {
			check( `${ name }: no failed request`, false, `${ response.status() } ${ new URL( response.url() ).pathname }` );
		}
	} );
}

/**
 * The findings axe-core may report without failing the run (#627). Each names
 * its rule, the screen it was seen on and a part of the element's selector,
 * and says why it stays; an entry that matches nothing is reported, so the
 * list cannot outlive what it accepts.
 *
 * @type {Array<{rule: string, screen: string, target: string, reason: string}>}
 */
const ACCEPTED = [];

/** The impacts that fail the run; minor and moderate are only printed. */
const BLOCKING = [ 'serious', 'critical' ];

const accepted = new Set();

/**
 * Run axe-core over what a page shows now (#627). A serious or critical
 * finding fails the run unless ACCEPTED names it; every other finding is
 * printed, so the log is the audit.
 *
 * A page of the plugin's own (a device, the follow page) is checked whole. The
 * console is a shortcode inside the theme's page, so only its own root is: the
 * theme's navigation, its landmarks and the admin bar are not the plugin's to
 * fix, and the page-level rules then do not run.
 *
 * @param {import('playwright').Page} page     The page.
 * @param {string}                    screen   What the page shows, for the report.
 * @param {string}                    [within] A selector for the plugin's part of a page it does not own.
 */
async function accessible( page, screen, within ) {
	await page.evaluate( axeSource );
	const { violations } = await page.evaluate( ( selector ) => window.axe.run( selector ? { include: [ selector ] } : document, { resultTypes: [ 'violations' ] } ), within || '' );
	let blocking = 0;
	for ( const violation of violations ) {
		for ( const node of violation.nodes ) {
			const target = node.target.join( ' ' );
			const exception = ACCEPTED.find( ( entry ) => entry.rule === violation.id && entry.screen === screen && target.includes( entry.target ) );
			if ( exception ) {
				accepted.add( exception );
			}
			const blocks = BLOCKING.includes( violation.impact ) && ! exception;
			blocking += blocks ? 1 : 0;
			console.log( `${ blocks ? 'A11Y' : 'note' }  ${ screen }: ${ violation.id } (${ violation.impact }${ exception ? ', accepted' : '' }) ${ target }` );
		}
	}
	check( `${ screen }: no serious accessibility finding`, 0 === blocking, `${ blocking } element(s)` );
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
 * Wait for something this script holds to become true.
 *
 * @param {Function} test Returns whether it is true.
 * @return {Promise<boolean>} Whether it became true before WAIT.
 */
async function until( test ) {
	const started = Date.now();
	while ( ! test() ) {
		if ( Date.now() - started > WAIT ) {
			return false;
		}
		await new Promise( ( resolve ) => setTimeout( resolve, 200 ) );
	}
	return true;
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
 * @param {Function}                     [prepare] Called with the context before the page opens.
 * @return {Promise<import('playwright').Page>} The page.
 */
async function device( browser, token, viewport, name, prepare ) {
	const context = await browser.newContext( { viewport } );
	if ( prepare ) {
		await prepare( context );
	}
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

/**
 * Whether the line under the panel's logo is one line inside its column
 * (#816): every shown part of it shares a middle, and none reaches past the
 * head or the screen. The clock is the time alone.
 *
 * @param {import('playwright').Page} page The panel.
 * @return {Promise<string>} What is wrong, or '' when it fits.
 */
async function headLine( page ) {
	return page.evaluate( () => {
		const now = document.querySelector( '.wc-panel-now' );
		if ( ! now ) {
			return 'no line under the logo';
		}
		const edge = Math.min( now.parentElement.getBoundingClientRect().right, window.innerWidth ) + 1;
		// The logo, or the site's name, shares the row with the line (#816).
		const logo = now.parentElement.querySelector( ':scope > .wc-panel-logo' );
		const parts = [ ...now.children, logo ].filter( Boolean ).map( ( el ) => el.getBoundingClientRect() ).filter( ( box ) => box.width > 0 );
		const middles = parts.map( ( box ) => box.top + ( box.height / 2 ) );
		const shortest = Math.min( ...parts.map( ( box ) => box.height ) );
		const clock = document.querySelector( '[data-waitcast-panel="clock"]' );
		if ( Math.max( ...middles ) - Math.min( ...middles ) > shortest / 2 ) {
			return 'the logo and its parts take more than one line';
		}
		// A part shrunk to its box may still be laid out past it, clipped.
		const past = now.scrollWidth > now.clientWidth + 1 || now.getBoundingClientRect().right > edge;
		if ( past ) {
			return 'it runs past its column';
		}
		return clock && ! /^\d{2}:\d{2}$/.test( clock.textContent.trim() ) ? `the clock reads "${ clock.textContent }"` : '';
	} );
}

const browser = await chromium.launch();

try {
	// 1. The panel.
	const panel = await device( browser, tokens.panel, { width: 1920, height: 1080 }, 'panel' );
	check( 'the panel shows the board', await held( panel.locator( '[data-waitcast-panel="call"]' ).first().waitFor( { state: 'visible', timeout: WAIT } ) ) );
	await accessible( panel, 'panel' );
	for ( const [ width, height ] of [ [ 1920, 1080 ], [ 1280, 720 ], [ 1080, 1920 ] ] ) {
		await panel.setViewportSize( { width, height } );
		// A standing screen is a panel set to portrait: the class its option writes.
		await panel.evaluate( ( standing ) => {
			const root = document.querySelector( '.wc-panel' );
			root.classList.toggle( 'is-portrait', standing );
			root.classList.toggle( 'is-landscape', ! standing );
		}, height > width );
		const wrong = await headLine( panel );
		check( `the line under the panel's logo fits at ${ width }×${ height }`, '' === wrong, wrong );
	}
	await panel.setViewportSize( { width: 1920, height: 1080 } );
	await panel.evaluate( () => document.querySelector( '.wc-panel' ).classList.replace( 'is-portrait', 'is-landscape' ) );

	// 2. The issuer issues a ticket.
	const issuer = await device( browser, tokens.issuer, { width: 1280, height: 800 }, 'issuer' );
	let ticket = null;
	issuer.on( 'response', async ( response ) => {
		if ( response.url().includes( '/issuer/tickets' ) && 'POST' === response.request().method() && response.ok() ) {
			ticket = await response.json().catch( () => null );
		}
	} );
	await issuer.locator( '[data-wc-screen="type"] [data-wc-type="general"]' ).waitFor( { state: 'visible', timeout: WAIT } );
	await accessible( issuer, 'issuer: type' );
	await issuer.locator( '[data-wc-screen="type"] [data-wc-type="general"]' ).click( { timeout: WAIT } );
	await issuer.locator( '[data-wc-issuer="services"] .wc-issuer-service' ).first().waitFor( { state: 'visible', timeout: WAIT } );
	await accessible( issuer, 'issuer: services' );
	await issuer.locator( '[data-wc-issuer="services"] .wc-issuer-service' ).first().click( { timeout: WAIT } );
	await issuer.locator( '[data-wc-issuer="name"]' ).fill( 'Smoke Test Person' );
	await accessible( issuer, 'issuer: name' );
	await issuer.locator( '[data-wc-issuer="issue"]' ).click();
	const code = issuer.locator( '[data-wc-screen="issued"] [data-wc-issuer="code"]' );
	const issued = await held( code.waitFor( { state: 'visible', timeout: WAIT } ) );
	const shown = issued ? ( await code.textContent() ).trim() : '';
	check( 'the issuer issues a ticket and shows its code', issued && /^[A-Z]+\d+$/.test( shown ), shown );
	if ( issued ) {
		await accessible( issuer, 'issuer: issued' );
	}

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
		await accessible( phone, 'follow page' );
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
	await accessible( desk, 'console', '[data-wc-console="root"]' );

	if ( calledCode ) {
		const onPanel = await held( panel.waitForFunction( ( wanted ) => [ ...document.querySelectorAll( '.wc-panel-ticket' ) ].some( ( el ) => el.textContent.trim() === wanted ), calledCode, { timeout: WAIT } ) );
		check( 'the panel shows the call', onPanel, calledCode );
	}

	// 6. An issuer on a computer finds the local bridge (#605), chooses its
	// printer and prints a test. The bridge is answered here, as
	// bridge/README.md describes it, so no program runs.
	check( 'the seed paired an issuer that prints through the bridge', !! tokens.bridge && !! tokens.bridge_id );
	if ( tokens.bridge ) {
		const bridge = { selected: '', printed: 0 };
		const station = await device( browser, tokens.bridge, { width: 1280, height: 800 }, 'bridge issuer', async ( context ) => {
			const headers = { 'access-control-allow-origin': '*', 'access-control-allow-headers': '*', 'content-type': 'application/json' };
			await context.route( 'http://127.0.0.1:17901/**', ( route ) => {
				const request = route.request();
				const path = new URL( request.url() ).pathname;
				let body = {};
				if ( 'OPTIONS' === request.method() ) {
					return route.fulfill( { status: 204, headers } );
				} else if ( '/v1/version' === path ) {
					body = { api: 'v1', version: '1.0.0' };
				} else if ( '/v1/printers' === path ) {
					body = { printers: [ { name: 'Smoke Receipt', port_kind: 'usb', receipt: true, physical: true } ], selected: bridge.selected };
				} else if ( '/v1/printer' === path ) {
					bridge.selected = JSON.parse( request.postData() ).name;
					body = { name: bridge.selected };
				} else if ( '/v1/status' === path ) {
					body = { printer: bridge.selected, connected: bridge.selected ? true : null, paper: bridge.selected ? 'ok' : 'unknown' };
				} else if ( '/v1/print' === path ) {
					bridge.printed += request.postDataBuffer().length;
					body = { printed: request.postDataBuffer().length };
				}
				return route.fulfill( { status: 200, headers, body: JSON.stringify( body ) } );
			} );
		} );
		// The printer panel opens with a setup code made on Devices after the
		// issuer is running, as a manager would.
		await station.locator( '[data-wc-screen]:not([hidden])' ).first().waitFor( { timeout: WAIT } );
		await desk.goto( `${ base }/wp-admin/admin.php?page=waitcast&section=devices&issuer=${ tokens.bridge_id }` );
		await desk.locator( 'button[form="waitcast-printer-setup"]' ).click( { timeout: WAIT } );
		const setup = ( await desk.locator( '.wc-printer-setup strong' ).textContent( { timeout: WAIT } ) || '' ).trim();
		check( 'Devices makes a printer setup code', /^\d{6}$/.test( setup ), setup );
		const opened = await held( station.locator( '[data-wc-printer="panel"]' ).waitFor( { state: 'visible', timeout: WAIT } ) );
		if ( opened ) {
			await accessible( station, 'issuer: printer setup' );
			for ( const digit of setup ) {
				await station.locator( `[data-wc-printer="keys"] [data-wc-key="${ digit }"]` ).click();
			}
			await station.locator( '[data-wc-printer="confirm"]' ).click();
		}
		const listed = await held( station.locator( '[data-wc-printer-name="Smoke Receipt"]' ).waitFor( { state: 'visible', timeout: WAIT } ) );
		check( 'the printer panel finds the bridge and lists its printer', opened && listed );
		if ( listed ) {
			await accessible( station, 'issuer: printers' );
		}
		if ( listed ) {
			await station.locator( '[data-wc-printer-name="Smoke Receipt"]' ).click();
			await station.locator( '[data-wc-printer="test"]' ).click( { timeout: WAIT } );
			const printed = await until( () => bridge.printed > 0 );
			check( 'the test paper reaches the bridge', printed, `${ bridge.printed } bytes` );
		}
	}

	// 7. Two panels of a sync group (#651), opened apart, show the same slot.
	check( 'the seed paired a sync group\'s two panels', !! tokens.sync_a && !! tokens.sync_b );
	if ( tokens.sync_a && tokens.sync_b ) {
		const slot = ( page ) => page.evaluate( () => {
			const state = window.WaitCast && window.WaitCast.content ? window.WaitCast.content.state() : null;
			const shown = state && state.shown;
			return shown && shown.sync ? shown.sync.start + ':' + shown.sync.key : '';
		} );
		const left = await device( browser, tokens.sync_a, { width: 1280, height: 720 }, 'sync panel left' );
		await held( left.waitForFunction( () => window.WaitCast && window.WaitCast.content && window.WaitCast.content.state().shown, null, { timeout: WAIT } ) );
		await new Promise( ( resolve ) => setTimeout( resolve, 3000 ) );
		const right = await device( browser, tokens.sync_b, { width: 1280, height: 720 }, 'sync panel right' );
		await held( right.waitForFunction( () => window.WaitCast && window.WaitCast.content && window.WaitCast.content.state().shown, null, { timeout: WAIT } ) );
		const one = await slot( left );
		const two = await slot( right );
		// A slot that turned between the two reads is read again.
		const same = '' !== one && ( one === two || ( await slot( left ) ) === ( await slot( right ) ) );
		check( 'a sync group\'s panels show the same slot', same, `${ one } / ${ two }` );
	}

	// 8. An online video (#652): a local HLS stream plays, natively and, on a
	// browser that cannot, through hls.js loaded from the site.
	check( 'the seed paired the online video\'s panel', !! tokens.stream );
	if ( tokens.stream ) {
		const plays = ( page ) => held( page.waitForFunction( () => {
			const video = document.querySelector( 'video.wc-panel-stream' );
			return !! video && ! video.paused && video.currentTime > 1;
		}, null, { timeout: WAIT } ) );
		// What a stream check reports when it fails (#819): the video's state
		// and the page's console errors, so a failure that does not come back
		// still names its cause.
		const why = async ( page ) => {
			const video = await page.evaluate( () => {
				const el = document.querySelector( 'video.wc-panel-stream' );
				return el ? `currentTime ${ el.currentTime.toFixed( 2 ) }, paused ${ el.paused }, readyState ${ el.readyState }, networkState ${ el.networkState }, error ${ el.error ? el.error.code : 'none' }` : 'no video.wc-panel-stream';
			} ).catch( ( error ) => `video unreadable: ${ error.message }` );
			const errors = consoleErrors.get( page ) || [];
			return `${ video }; console errors: ${ errors.length ? errors.slice( -3 ).join( ' | ' ) : 'none' }`;
		};
		const native = await device( browser, tokens.stream, { width: 1280, height: 720 }, 'stream panel' );
		const nativePlays = await plays( native );
		check( 'the panel plays a local HLS stream', nativePlays, nativePlays ? '' : await why( native ) );
		const viaScript = await device( browser, tokens.stream, { width: 1280, height: 720 }, 'stream panel without native HLS', ( context ) => context.addInitScript( () => {
			// A browser without native HLS, as most desktop ones are.
			const canPlay = HTMLMediaElement.prototype.canPlayType;
			HTMLMediaElement.prototype.canPlayType = function ( type ) {
				return /mpegurl/i.test( type ) ? '' : canPlay.call( this, type );
			};
		} ) );
		// The three conditions apart, so a failure says which one it was.
		const scriptPlays = await plays( viaScript );
		const loaded = await viaScript.evaluate( () => ( {
			script: !! document.querySelector( 'script[src*="libs/js/hls"]' ),
			hls: 'function' === typeof window.Hls,
		} ) );
		const missing = [
			scriptPlays ? '' : 'the video did not play past one second',
			loaded.script ? '' : 'no libs/js/hls script in the page',
			loaded.hls ? '' : 'window.Hls is not a function',
		].filter( Boolean );
		check( 'a panel without native HLS plays it through hls.js', 0 === missing.length, missing.length ? `${ missing.join( '; ' ) }; ${ await why( viaScript ) }` : '' );
	}
} finally {
	await browser.close();
}

for ( const entry of ACCEPTED ) {
	check( `accepted finding still seen: ${ entry.rule } on ${ entry.screen }`, accepted.has( entry ) );
}

if ( failures.length ) {
	console.error( `\n${ failures.length } check(s) failed.` );
	process.exit( 1 );
}
console.log( '\nAll checks passed.' );
