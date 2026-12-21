/**
 * Capture the pictures in docs/screenshots/ from a WordPress filled by
 * seed.php and then signage.php: the stills the plugin's "View details"
 * lists (PNG) and the animations the README shows (GIF, #646).
 *
 * Usage:
 *   NODE_PATH=$(npm root -g) node .github/scripts/screenshots/capture.mjs <base-url> <tokens.json> [out-dir]
 *
 * <tokens.json> is the file the two seeds wrote: the paired devices' tokens
 * and the signage panels' ids. The admin account is read from
 * WAITCAST_SHOT_USER / WAITCAST_SHOT_PASS (default admin / admin, which is
 * what a throwaway install uses).
 *
 * A panel plays an H.264 video, which the Chromium Playwright installs does
 * not decode: WAITCAST_SHOT_CHROME names a Google Chrome binary to use in
 * its place (default /usr/bin/google-chrome when it exists). The GIFs are
 * put together by ffmpeg, which must be on the PATH.
 *
 * Devices talk to the site over HTTPS only. A local site served over plain
 * HTTP needs `define( 'WP_ENVIRONMENT_TYPE', 'local' );` in wp-config.php,
 * which turns that requirement off (Devices\Transport). The warning the
 * admin prints while that is so is left out of the pictures, because a real
 * install serves HTTPS and never shows it. Define `WAITCAST_ENCRYPTION_KEY`
 * there too, so the overview's "Getting started" card has nothing left to
 * ask and leaves. PHP's built-in server needs PHP_CLI_SERVER_WORKERS above 1,
 * because a panel's web page is checked by a request the site makes to
 * itself.
 *
 * A device on a real install runs in fullscreen with Site PWA giving it a
 * voice. Headless Chrome has neither, so each device page is told it is in
 * fullscreen and given a voice, or its health report would put the devices
 * under "Needs a look".
 */

import { createRequire } from 'node:module';
import { execFileSync } from 'node:child_process';
import { existsSync, mkdirSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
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
if ( ! tokens.sign_lobby ) {
	console.error( 'Run signage.php after seed.php: the tokens have no signage panels.' );
	process.exit( 1 );
}
const user = process.env.WAITCAST_SHOT_USER || 'admin';
const pass = process.env.WAITCAST_SHOT_PASS || 'admin';
const chrome = process.env.WAITCAST_SHOT_CHROME || ( existsSync( '/usr/bin/google-chrome' ) ? '/usr/bin/google-chrome' : '' );
mkdirSync( outDir, { recursive: true } );
const frames = mkdtempSync( join( tmpdir(), 'waitcast-frames-' ) );

// Panels are drawn at 1600×900 (900×1600 upright); the GIFs are scaled down
// from those frames, the stills kept as drawn.
const LANDSCAPE = { width: 1600, height: 900 };
const PORTRAIT = { width: 900, height: 1600 };
const DESKTOP = { viewport: { width: 1440, height: 900 } };
const PHONE = { viewport: { width: 390, height: 844 }, deviceScaleFactor: 2, isMobile: true, hasTouch: true };
const WAIT = 60000;
const admin = ( section ) => `${ base }/wp-admin/admin.php?page=waitcast&section=${ section }`;

/**
 * Save a still to the output folder.
 *
 * @param {import('playwright').Page} page The page.
 * @param {string} name The file's name, without `.png`.
 */
async function still( page, name ) {
	await page.evaluate( () => document.querySelectorAll( '.wc-admin-notice[role="alert"]' ).forEach( ( notice ) => {
		if ( notice.textContent.includes( 'HTTPS' ) ) {
			notice.remove();
		}
	} ) );
	await page.screenshot( { path: join( outDir, `${ name }.png` ) } );
	console.log( `${ name }.png` );
}

/**
 * Save a frame of an animation; the list keeps the frames in order.
 *
 * @param {import('playwright').Page} page The page.
 * @param {string[]} list The animation's frames so far.
 * @param {string} name A name for the frame.
 */
async function frame( page, list, name ) {
	const path = join( frames, `${ list.length }-${ name }.png` );
	await page.screenshot( { path } );
	list.push( path );
	return path;
}

/**
 * Put frames together into a looping GIF: each frame held for `hold`
 * seconds, with a short cross-fade, fitted into `width` × `height` on the
 * panel's ground, on one palette made from all of them.
 *
 * @param {string} name The file's name, without `.gif`.
 * @param {string[]} list The frames, in order.
 * @param {number} width The GIF's width.
 * @param {number} height The GIF's height.
 * @param {number} hold Seconds each frame shows.
 */
function gif( name, list, width, height, hold = 2.4 ) {
	const fade = 0.4;
	const inputs = list.flatMap( ( file ) => [ '-loop', '1', '-t', String( hold + fade ), '-i', file ] );
	const scaled = list.map( ( _, i ) => `[${ i }:v]scale=${ width }:${ height }:force_original_aspect_ratio=decrease:flags=lanczos,pad=${ width }:${ height }:(ow-iw)/2:(oh-ih)/2:color=0x0f1720,setsar=1,fps=10,format=rgb24[f${ i }]` );
	let last = 'f0';
	const fades = list.slice( 1 ).map( ( _, i ) => {
		const out = `x${ i + 1 }`;
		const step = `[${ last }][f${ i + 1 }]xfade=transition=fade:duration=${ fade }:offset=${ ( ( i + 1 ) * hold ).toFixed( 2 ) }[${ out }]`;
		last = out;
		return step;
	} );
	const graph = [ ...scaled, ...fades, `[${ last }]split[a][b]`, '[a]palettegen=max_colors=192:stats_mode=full[p]', '[b][p]paletteuse=dither=sierra2_4a' ].join( ';' );
	execFileSync( 'ffmpeg', [ '-y', '-loglevel', 'error', ...inputs, '-filter_complex', graph, '-loop', '0', join( outDir, `${ name }.gif` ) ] );
	console.log( `${ name }.gif` );
}

/**
 * Open the device page as a paired device: the token lives in the browser,
 * so it is set before the page's own script reads it.
 *
 * @param {import('playwright').Browser} browser The browser.
 * @param {string} token The device's token.
 * @param {{width: number, height: number}} viewport The screen.
 */
async function device( browser, token, viewport ) {
	const context = await browser.newContext( { viewport } );
	await context.addInitScript( ( value ) => {
		localStorage.setItem( 'waitcast-device-token', value );
		// The burn-in orbit's centre on both axes (panel.js sweep()), so a
		// picture never shows the layout pushed against one edge.
		localStorage.setItem( 'waitcast-orbit', '20' );
		const media = window.matchMedia.bind( window );
		window.matchMedia = ( query ) => ( '(display-mode: fullscreen)' === query ? { matches: true, media: query, addEventListener() {}, removeEventListener() {} } : media( query ) );
		window.SitePwa = { api: 1, voice: () => Promise.resolve( { ok: true } ) };
	}, token );
	const page = await context.newPage();
	await page.goto( `${ base }/waitcast/device/` );
	return page;
}

/**
 * Wait for each kind of item in turn on a content panel and take a frame of
 * it once it has played for `after` milliseconds: what plays is read from
 * the stage, never guessed from the clock.
 *
 * @param {import('playwright').Page} page The panel.
 * @param {Array<{name: string, selector: string, after?: number}>} kinds The items, in play order.
 * @param {string[]} list The animation's frames.
 * @return {Promise<Record<string, string>>} Each kind's frame.
 */
async function playthrough( page, kinds, list ) {
	const taken = {};
	for ( const kind of kinds ) {
		await page.waitForFunction( ( selector ) => {
			const el = document.querySelector( '[data-waitcast-media] ' + selector );
			return !! el && el.getBoundingClientRect().width > 0;
		}, kind.selector, { timeout: WAIT, polling: 200 } );
		await page.waitForTimeout( kind.after ?? 1800 );
		taken[ kind.name ] = await frame( page, list, kind.name );
	}
	return taken;
}

const browser = await chromium.launch( {
	...( chrome ? { executablePath: chrome } : {} ),
	args: [ '--autoplay-policy=no-user-gesture-required' ],
} );

// Signed in: the admin, the console and the REST calls that send alerts.
const desk = await browser.newContext( DESKTOP );
const page = await desk.newPage();
await page.goto( `${ base }/wp-login.php` );
await page.fill( '#user_login', user );
await page.fill( '#user_pass', pass );
await Promise.all( [ page.waitForNavigation(), page.click( '#wp-submit' ) ] );
const nonce = await ( await page.request.get( `${ base }/wp-admin/admin-ajax.php?action=rest-nonce` ) ).text();
const rest = async ( method, route, data ) => {
	const response = await page.request.fetch( `${ base }/wp-json/waitcast/v1/${ route }`, { method, data, headers: { 'X-WP-Nonce': nonce } } );
	if ( response.status() >= 400 ) {
		throw new Error( `${ method } ${ route }: ${ response.status() } ${ await response.text() }` );
	}
	return 204 === response.status() ? null : response.json();
};

// 1. The lobby's TV, content only: an image, a video with its subtitles, a
// post, a web page and a countdown, under the headlines and the music.
const lobby = await device( browser, tokens.sign_lobby, LANDSCAPE );
const signage = [];
const lobbyFrames = await playthrough( lobby, [
	{ name: 'image', selector: '.wc-panel-image' },
	{ name: 'video', selector: '.wc-panel-video', after: 5200 },
	{ name: 'post', selector: '.wc-post' },
	{ name: 'page', selector: '.wc-panel-page', after: 2500 },
	{ name: 'countdown', selector: '.wc-countdown', after: 2500 },
], signage );
gif( '1-signage', signage, 960, 540 );
writeFileSync( join( outDir, '1-signage.png' ), readFileSync( lobbyFrames.video ) );
console.log( '1-signage.png' );

// 2. The lift's upright screen: an image, a phone video over its blurred
// copy, a text and a link card.
const lift = await device( browser, tokens.sign_lift, PORTRAIT );
const portrait = [];
const liftFrames = await playthrough( lift, [
	{ name: 'image', selector: '.wc-panel-image' },
	{ name: 'video', selector: '.wc-panel-video', after: 2500 },
	{ name: 'text', selector: '.wc-text' },
	{ name: 'link', selector: '.wc-post' },
], portrait );
await lift.context().close();
gif( '2-portrait', portrait, 360, 640 );
writeFileSync( join( outDir, '2-portrait.png' ), readFileSync( liftFrames.image ) );
console.log( '2-portrait.png' );

// 3. Alerts on the lobby's TV: what it plays, a message, then an emergency
// notice that turns from yellow to red.
const alerts = [ lobbyFrames.image ];
const panelIds = [ tokens.sign_lobby_id ];
const message = await rest( 'POST', 'messages', { panels: panelIds, title: 'Lunch is served in the hall today', body: 'The canteen reopens tomorrow at 11 am.', minutes: 10 } );
await lobby.waitForSelector( '[data-waitcast-panel="message"]:not([hidden])', { timeout: WAIT } );
await lobby.waitForTimeout( 1500 );
await frame( lobby, alerts, 'message' );
await rest( 'DELETE', `messages/${ message.id }` );
for ( const [ level, title, body ] of [
	[ 'yellow', 'Heavy rain from 4 pm', 'Leave early if you can, and keep away from the river path.' ],
	[ 'red', 'Leave the building now', 'Use the stairs, not the lifts. Meet at the front gate.' ],
] ) {
	const notice = await rest( 'POST', 'emergencies', { panels: panelIds, level, title, body, minutes: 10 } );
	await lobby.waitForFunction( ( wanted ) => {
		const el = document.querySelector( '[data-wc-panel="emergency"]' );
		return !! el && ! el.hidden && el.className.includes( wanted );
	}, level, { timeout: WAIT, polling: 200 } );
	await lobby.waitForTimeout( 1500 );
	const shot = await frame( lobby, alerts, level );
	if ( 'red' === level ) {
		writeFileSync( join( outDir, '3-alerts.png' ), readFileSync( shot ) );
		console.log( '3-alerts.png' );
	}
	await rest( 'DELETE', `emergencies/${ notice.id }` );
}
await lobby.context().close();
gif( '3-alerts', alerts, 960, 540, 2.6 );

// 4. Tickets: the issuer gives one, the phone follows it, the operator calls
// the next and the reception's panel calls it beside its content.
const tickets = [];
const reception = await device( browser, tokens.panel, LANDSCAPE );
const issuer = await device( browser, tokens.issuer, { width: 1280, height: 800 } );
await issuer.locator( '[data-wc-screen="type"] [data-wc-type="general"]' ).waitFor( { timeout: WAIT } );
await issuer.waitForTimeout( 1500 );
await frame( issuer, tickets, 'issuer' );
await issuer.screenshot( { path: join( outDir, '5-issuer.png' ) } );
console.log( '5-issuer.png' );
await issuer.locator( '[data-wc-screen="type"] [data-wc-type="general"]' ).click();
await issuer.locator( '[data-wc-issuer="services"] .wc-issuer-service' ).first().click( { timeout: WAIT } );
await issuer.locator( '[data-wc-issuer="name"]' ).fill( 'Clara Mendes' );
const [ issued ] = await Promise.all( [
	issuer.waitForResponse( ( response ) => response.url().includes( '/issuer/tickets' ) && 'POST' === response.request().method(), { timeout: WAIT } ),
	issuer.locator( '[data-wc-issuer="issue"]' ).click(),
] );
const ticket = await issued.json();
await issuer.waitForTimeout( 1500 );
await frame( issuer, tickets, 'ticket' );
await issuer.context().close();

const phone = await ( await browser.newContext( PHONE ) ).newPage();
await phone.goto( ticket.follow || ticket.ticket.follow );
await phone.locator( '[data-wc-follow="code"]' ).waitFor( { state: 'visible', timeout: WAIT } );
await phone.waitForTimeout( 1200 );
const followShot = join( frames, 'follow-phone.png' );
await phone.screenshot( { path: followShot } );
await phone.context().close();
// The phone stands on a plain ground the size of the other frames.
const followFrame = join( frames, `${ tickets.length }-follow.png` );
execFileSync( 'ffmpeg', [ '-y', '-loglevel', 'error', '-f', 'lavfi', '-i', 'color=c=0xe9edf5:s=1280x800', '-i', followShot, '-filter_complex', '[1:v]scale=-2:720[p];[0:v][p]overlay=(W-w)/2:(H-h)/2', '-frames:v', '1', followFrame ] );
tickets.push( followFrame );

await page.goto( `${ base }/console/` );
await page.locator( '[data-wc-state="serving"] [data-wc-action="finish"]' ).click( { timeout: WAIT } );
await page.locator( '[data-wc-state="free"] [data-wc-action="call"]' ).click( { timeout: WAIT } );
await page.locator( '[data-wc-state="serving"]' ).waitFor( { state: 'visible', timeout: WAIT } );
await page.waitForTimeout( 1500 );
const consoleShot = join( frames, `${ tickets.length }-console.png` );
// The console's top only: the whole Next list would shrink it past reading.
const consoleBox = await page.locator( '.waitcast-console' ).boundingBox();
await page.screenshot( { path: consoleShot, fullPage: true, clip: { x: consoleBox.x, y: consoleBox.y, width: consoleBox.width, height: Math.min( consoleBox.height, Math.round( consoleBox.width * 0.62 ) ) } } );
const consoleFrame = join( frames, `${ tickets.length }-console-framed.png` );
execFileSync( 'ffmpeg', [ '-y', '-loglevel', 'error', '-f', 'lavfi', '-i', 'color=c=0xf0f0f1:s=1280x800', '-i', consoleShot, '-filter_complex', '[1:v]scale=w=1200:h=760:force_original_aspect_ratio=decrease[c];[0:v][c]overlay=(W-w)/2:(H-h)/2', '-frames:v', '1', consoleFrame ] );
tickets.push( consoleFrame );
await page.locator( '.waitcast-console' ).screenshot( { path: join( outDir, '6-console.png' ) } );
console.log( '6-console.png' );

await reception.waitForTimeout( 6000 );
await frame( reception, tickets, 'call' );
await reception.screenshot( { path: join( outDir, '4-tickets.png' ) } );
console.log( '4-tickets.png' );
await reception.context().close();
gif( '4-tickets', tickets, 960, 600, 2.6 );

// 5. The admin: a location's content with one item's rules open, the
// devices and the reports.
await page.goto( admin( 'content' ) );
await page.waitForLoadState( 'networkidle' );
await page.selectOption( '[data-wc-location]', String( tokens.sign_location ) );
await page.locator( '[data-wc-toggle]' ).nth( 1 ).waitFor( { timeout: WAIT } );
await page.waitForTimeout( 1200 );
await still( page, '7-content' );
await page.locator( '[data-wc-toggle]' ).first().click();
await page.waitForTimeout( 800 );
// The schedule, past the item's own details: dates, times and when it plays.
await page.locator( '[data-wc-rules]:not([hidden]) [data-wc-play-when]' ).evaluate( ( el ) => el.scrollIntoView( { block: 'center' } ) );
await page.waitForTimeout( 300 );
await still( page, '8-rules' );

for ( const [ name, section ] of [
	[ '9-devices', 'devices' ],
	[ '10-reports', 'reports' ],
] ) {
	await page.goto( admin( section ) );
	await page.waitForLoadState( 'networkidle' );
	await page.waitForTimeout( 600 );
	await still( page, name );
}

await browser.close();
rmSync( frames, { recursive: true, force: true } );
