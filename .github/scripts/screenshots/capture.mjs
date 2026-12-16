/**
 * Capture the screenshots in docs/screenshots/ from a WordPress seeded by
 * seed.php.
 *
 * Usage:
 *   NODE_PATH=$(npm root -g) node .github/scripts/screenshots/capture.mjs <base-url> <tokens.json> [out-dir]
 *
 * <tokens.json> is the file seed.php wrote: the paired panel's and
 * issuer's tokens. The admin account is read from WAITCAST_SHOT_USER /
 * WAITCAST_SHOT_PASS (default admin / admin, which is what a throwaway
 * install uses).
 *
 * Devices talk to the site over HTTPS only. A local site served over plain
 * HTTP needs `define( 'WP_ENVIRONMENT_TYPE', 'local' );` in wp-config.php,
 * which turns that requirement off (Devices\Transport). The warning the
 * admin prints while that is so is left out of the pictures, because a real
 * install serves HTTPS and never shows it. Define `WAITCAST_ENCRYPTION_KEY`
 * there too, so the overview's "Getting started" card has nothing left to
 * ask and leaves.
 *
 * A device on a real install runs in fullscreen with Site PWA giving it a
 * voice. Headless Chromium has neither, so each device page is told it is
 * in fullscreen and given a voice, or its health report would put both
 * devices under "Needs a look" on the overview.
 */

import { createRequire } from 'node:module';
import { mkdirSync, readFileSync } from 'node:fs';
import { join } from 'node:path';

// Playwright is not a dependency of the plugin: the script uses the one
// installed on the machine, found through NODE_PATH (`npm root -g`).
const { chromium } = createRequire( import.meta.url )( 'playwright' );

const [ base, tokensFile, outDir = 'docs/screenshots' ] = process.argv.slice( 2 );
if ( ! base || ! tokensFile ) {
	console.error( 'Usage: node capture.mjs <base-url> <tokens.json> [out-dir]' );
	process.exit( 1 );
}
const tokens = JSON.parse( readFileSync( tokensFile, 'utf8' ) );
const user = process.env.WAITCAST_SHOT_USER || 'admin';
const pass = process.env.WAITCAST_SHOT_PASS || 'admin';
mkdirSync( outDir, { recursive: true } );

const DESKTOP = { viewport: { width: 1440, height: 900 } };
const admin = ( section ) => `${ base }/wp-admin/admin.php?page=waitcast&section=${ section }`;

async function shot( page, name, settle = 600 ) {
	await page.waitForTimeout( settle );
	await page.evaluate( () => document.querySelectorAll( '.wc-admin-notice[role="alert"]' ).forEach( ( notice ) => {
		if ( notice.textContent.includes( 'HTTPS' ) ) {
			notice.remove();
		}
	} ) );
	await page.screenshot( { path: join( outDir, `${ name }.png` ) } );
	console.log( name );
}

/**
 * Open the device page as a paired device: the token lives in the browser,
 * so it is set before the page's own script reads it.
 */
async function device( browser, token, viewport, settle ) {
	const context = await browser.newContext( { viewport } );
	await context.addInitScript( ( value ) => {
		localStorage.setItem( 'waitcast-device-token', value );
		const media = window.matchMedia.bind( window );
		window.matchMedia = ( query ) => ( '(display-mode: fullscreen)' === query ? { matches: true, media: query, addEventListener() {}, removeEventListener() {} } : media( query ) );
		window.SitePwa = { api: 1, voice: () => Promise.resolve( { ok: true } ) };
	}, token );
	const page = await context.newPage();
	await page.goto( `${ base }/waitcast/device/` );
	await page.waitForTimeout( settle );
	return page;
}

const browser = await chromium.launch();

// The panel, with the call on screen and the content playing.
const panel = await device( browser, tokens.panel, { width: 1920, height: 1080 }, 9000 );
await shot( panel, '1-panel', 0 );

// The issuer's first step.
const issuer = await device( browser, tokens.issuer, { width: 1280, height: 800 }, 5000 );
await shot( issuer, '2-issuer', 0 );

// Signed in: the console, then the admin screens.
const desk = await browser.newContext( DESKTOP );
const page = await desk.newPage();
await page.goto( `${ base }/wp-login.php` );
await page.fill( '#user_login', user );
await page.fill( '#user_pass', pass );
await Promise.all( [ page.waitForNavigation(), page.click( '#wp-submit' ) ] );

await page.goto( `${ base }/console/` );
await page.waitForSelector( '[data-wc-screen="serving"]:not([hidden]), [data-wc-screen="desk"]:not([hidden])', { timeout: 15000 } ).catch( () => {} );
await page.waitForTimeout( 1500 );
await page.locator( '.waitcast-console' ).screenshot( { path: join( outDir, '3-console.png' ) } );
console.log( '3-console' );

for ( const [ name, section ] of [
	[ '4-overview', 'overview' ],
	[ '5-content', 'content' ],
	[ '6-reports', 'reports' ],
] ) {
	await page.goto( admin( section ) );
	await page.waitForLoadState( 'networkidle' );
	await shot( page, name );
}

await browser.close();
