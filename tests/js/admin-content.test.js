import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest';
import { createRequire } from 'node:module';
import { readFileSync } from 'node:fs';
import { runInThisContext } from 'node:vm';

const require = createRequire( import.meta.url );
const path = require.resolve( '../../assets/js/admin-content.js' );
const { createScreen, fileKind, listOf, partial, ruled, size, rules: rulesOf, canCapture, grab, EVERY_DAY } = require( path );

// What the site says each kind can do: the file ContentPageTest holds to
// ContentPage::kinds() (#655).
const CAN = JSON.parse( readFileSync( require.resolve( '../fixtures/content-kinds.json' ), 'utf8' ) );
const rules = ( form, kind ) => rulesOf( form, kind, CAN );

// The shape of templates/admin/content.php: what the script reads.
const KINDS = [ 'image', 'video', 'pdf', 'page', 'music', 'post', 'link', 'figures', 'countdown', 'text', 'ticker', 'agenda', 'stream' ].map( ( kind ) => `<span data-wc-kind="${ kind }" hidden></span>` ).join( '' );
const DAYS = [ 1, 2, 3, 4, 5, 6, 0 ].map( ( bit ) => `<label><input type="checkbox" name="weekdays" value="${ bit }"> D${ bit }</label>` ).join( '' );
const CATEGORIES = [ 3, 9 ].map( ( id ) => `<label><input type="checkbox" name="post_categories" value="${ id }"> C${ id }</label>` ).join( '' );
const SHOWS = ( defaults ) => [ 1, 2, 4 ].map( ( bit ) => `<label><input type="checkbox" name="post_show" value="${ bit }"${ defaults && 1 === bit ? ' checked' : '' }> S${ bit }</label>` ).join( '' );
const AGENDA = ( title ) => `<input type="text" name="${ title }">
	<input type="number" name="agenda_days" value="7"><input type="number" name="agenda_count" value="5">
	<label><input type="checkbox" name="agenda_schedules" value="3" data-wc-agenda-schedule></label><label><input type="checkbox" name="agenda_schedules" value="4" data-wc-agenda-schedule></label>
	<fieldset data-wc-agenda-spaces>
		<label data-wc-agenda-of="3"><input type="checkbox" name="agenda_spaces" value="31"></label>
		<label data-wc-agenda-of="3"><input type="checkbox" name="agenda_spaces" value="32"></label>
		<label data-wc-agenda-of="4"><input type="checkbox" name="agenda_spaces" value="41"></label>
	</fieldset>
	<label><input type="checkbox" name="agenda_audiences" value="7"></label><label><input type="checkbox" name="agenda_audiences" value="8"></label>
	<label><input type="checkbox" name="agenda_show" value="1" checked></label><label><input type="checkbox" name="agenda_show" value="2" checked></label>`;
const TICKER_FIELDS = `<input type="radio" name="ticker_source" value="posts" checked><input type="radio" name="ticker_source" value="feeds"><input type="radio" name="ticker_source" value="both">
	<fieldset data-wc-ticker-feeds hidden><ol data-wc-feeds></ol><button type="button" data-wc-feed-add data-max="3">Add a feed</button>
		<input type="number" name="ticker_every" value="60"></fieldset>
	<div data-wc-ticker-posts><input type="text" name="ticker_site"></div>
	<label><input type="checkbox" name="ticker_show" value="1"></label><label><input type="checkbox" name="ticker_show" value="2"></label>
	<input type="radio" name="ticker_order" value="date" checked><input type="radio" name="ticker_order" value="alternate"><input type="radio" name="ticker_order" value="grouped">
	<input type="radio" name="ticker_under" value="all" checked><input type="radio" name="ticker_under" value="kinds"><input type="radio" name="ticker_under" value="items">
	<fieldset data-wc-ticker-under="kinds" hidden><input type="checkbox" name="ticker_kinds" value="image"><input type="checkbox" name="ticker_kinds" value="video"></fieldset>
	<fieldset data-wc-ticker-under="items" hidden><ul data-wc-ticker-items></ul><p data-wc-ticker-items-empty hidden>Nothing</p></fieldset>
	<div data-wc-ticker-behind hidden></div>
	<input type="checkbox" name="ticker_cycle" value="1">
	<div data-wc-ticker-cycle hidden><input type="number" name="ticker_on" value="2"><input type="number" name="ticker_off" value="1"></div>`;
const FEED_ROW = `<template data-wc-feed-row><li><input type="url" name="ticker_feed_url"><input type="text" name="ticker_feed_name">
	<button type="button" data-wc-feed-remove>Remove</button><p data-wc-feed-status hidden></p></li></template>`;
const MARKUP = `
<div data-wc-content>
	<div data-wc-error hidden><p data-wc-error-text></p></div>
	<div data-wc-none hidden></div>
	<div data-wc-screen hidden>
		<ol data-wc-list="screen"></ol><ol data-wc-drafts></ol><p data-wc-empty="screen">Nothing</p>
		<div class="wc-content-add">
			<button type="button" data-wc-add-menu aria-expanded="false">Add</button>
			<div data-wc-add-options hidden>
				<button type="button" data-wc-add="screen" data-wc-frame-title="Pick" data-wc-frame-button="Add">Images or videos</button>
				<button type="button" data-wc-draft="page">Web page</button>
				<button type="button" data-wc-draft="latest">The latest posts</button>
				<button type="button" data-wc-draft="one">One post or page</button>
				<button type="button" data-wc-draft="link">Link card</button>
				<button type="button" data-wc-draft="figures">Today's figures</button>
				<button type="button" data-wc-draft="countdown">Countdown</button>
				<button type="button" data-wc-draft="text">Text only</button>
				<button type="button" data-wc-draft="agenda">Agenda</button>
				<button type="button" data-wc-draft="stream">Online video</button>
			</div>
		</div>
		<ol data-wc-list="ticker"></ol><ol data-wc-ticker-drafts></ol><p data-wc-empty="ticker">No ticker</p>
		<button type="button" data-wc-draft="ticker">Add a ticker</button>
		<ol data-wc-list="music"></ol><p data-wc-empty="music">No music</p>
		<button type="button" data-wc-add="music" data-wc-frame-title="Music" data-wc-frame-button="Add music">Add music</button>
		<div data-wc-location-field><select data-wc-location><option value="" data-wc-location-none>Choose a location</option></select><p data-wc-location-prompt>Choose first.</p></div>
		<div data-wc-needs-location></div>
		<select data-wc-play-order="screen"><option value="sequential">In order</option><option value="random">Shuffled</option></select>
		<select data-wc-play-order="music"><option value="sequential">In order</option><option value="random">Shuffled</option></select>
		<p data-wc-usage> {{used}} of {{limit}} </p>
		<div><span data-wc-meter></span></div>
		<div data-wc-over hidden></div>
	</div>
	<span data-wc-status></span>
	<span hidden data-wc-string="saved">Saved.</span>
	<span hidden data-wc-string="paused">Paused.</span>
	<span hidden data-wc-string="released">Public again.</span>
	<span hidden data-wc-string="resumed">Resumed.</span>
	<span hidden data-wc-string="framing">Saved, shown as a card.</span>
	<span hidden data-wc-string="framing_here">Saved, refused here.</span>
	<span hidden data-wc-string="embedded">Saved, embedded.</span>
	<span hidden data-wc-string="removed">Removed.</span>
	<span hidden data-wc-string="failed">No answer.</span>
	<span hidden data-wc-string="protected">Now panels only.</span>
	<span hidden data-wc-string="captured">Captured.</span>
	<span hidden data-wc-string="capture_failed">Capture failed.</span>
	<template data-wc-draft-template="page"><li><form data-wc-draft-form>
		<input type="hidden" name="kind" value="page"><input type="url" name="url">
		<button type="submit">Add</button><button type="button" data-wc-draft-cancel>Cancel</button>
	</form></li></template>
	<template data-wc-draft-template="stream"><li><form data-wc-draft-form>
		<input type="hidden" name="kind" value="stream"><input type="url" name="url">
		<button type="submit">Add</button><button type="button" data-wc-draft-cancel>Cancel</button>
	</form></li></template>
	<template data-wc-draft-template="figures"><li><form data-wc-draft-form>
		<input type="hidden" name="kind" value="figures"><input type="text" name="caption_title">
		<button type="submit">Add</button><button type="button" data-wc-draft-cancel>Cancel</button>
	</form></li></template>
	<template data-wc-draft-template="text"><li><form data-wc-draft-form>
		<input type="hidden" name="kind" value="text"><input type="text" name="caption_title"><input type="text" name="caption_text">
		<button type="submit">Add</button><button type="button" data-wc-draft-cancel>Cancel</button>
	</form></li></template>
	<template data-wc-draft-template="agenda"><li><form data-wc-draft-form>
		<input type="hidden" name="kind" value="agenda">${ AGENDA( 'caption_title' ) }
		<button type="submit">Add</button><button type="button" data-wc-draft-cancel>Cancel</button>
	</form></li></template>
	<template data-wc-draft-template="ticker"><li><form data-wc-draft-form>
		<input type="hidden" name="kind" value="ticker">${ TICKER_FIELDS }
		<input type="number" name="post_count" value="5"><input type="number" name="post_offset" value="0"><input type="number" name="post_days" value="0">
		<fieldset data-wc-ticker-posts>${ CATEGORIES }</fieldset>
		<button type="submit">Add</button><button type="button" data-wc-draft-cancel>Cancel</button>
	</form></li></template>
	<template data-wc-draft-template="countdown"><li><form data-wc-draft-form>
		<input type="hidden" name="kind" value="countdown"><input type="text" name="caption_title"><input type="datetime-local" name="countdown_at">
		<select name="countdown_show"><option value="d">Days</option><option value="hms">Hours</option></select><input type="text" name="caption_text">
		<button type="submit">Add</button><button type="button" data-wc-draft-cancel>Cancel</button>
	</form></li></template>
	<template data-wc-draft-template="link"><li><form data-wc-draft-form>
		<input type="hidden" name="kind" value="link"><input type="url" name="url"><input type="text" name="caption_title"><input type="text" name="caption_text">
		<button type="submit">Add</button><button type="button" data-wc-draft-cancel>Cancel</button>
	</form></li></template>
	<template data-wc-draft-template="post"><li><form data-wc-draft-form>
		<input type="hidden" name="kind" value="post"><input type="hidden" name="source" value="latest">
		<p data-wc-source="latest">Latest</p><p data-wc-source="one" hidden>One</p>
		<div data-wc-source="latest"><input type="number" name="post_count" value="3"><input type="number" name="post_offset" value="0"><input type="number" name="post_days" value="0"></div>
		<fieldset data-wc-source="latest">${ CATEGORIES }</fieldset>
		<div data-wc-source="one" hidden><input type="search" data-wc-post-search disabled><select name="post_id" data-wc-post-select disabled></select></div>
		<p data-wc-post-none hidden>Nothing found.</p>
		${ SHOWS( true ) }
		<button type="submit">Add</button><button type="button" data-wc-draft-cancel>Cancel</button>
	</form></li></template>
	${ FEED_ROW }
	<template data-wc-item><li>
		${ KINDS }
		<strong data-wc-title></strong>
		<span data-wc-paused hidden>Paused</span><span data-wc-day="soon" hidden><span data-wc-day-label></span></span><span data-wc-day="ended" hidden><span data-wc-day-label></span></span><span data-wc-day="off" hidden><span data-wc-day-label></span></span><span data-wc-day="hours" hidden><span data-wc-day-label></span></span><span data-wc-seconds> {{seconds}} s </span><span data-wc-size></span><span data-wc-ruled hidden>With rules</span><span data-wc-card hidden>Shown as a card</span><span data-wc-embed hidden>Shown embedded</span><span data-wc-only data-wc-removed="a removed panel" hidden> Only on: {{panels}} </span><span data-wc-sync="On {{marked}} of {{count}} in {{group}}." hidden></span>
		<button type="button" data-wc-move="-1">Up</button><button type="button" data-wc-move="1">Down</button>
		<button type="button" data-wc-toggle aria-expanded="false"><span data-wc-label="rules">Rules</span><span data-wc-label="music" hidden>Details and rules</span></button>
		<button type="button" data-wc-pause>Pause</button><button type="button" data-wc-resume hidden>Resume</button>
		<button type="button" data-wc-protect hidden aria-expanded="false">Public: make panels only</button>
		<button type="button" data-wc-release hidden aria-expanded="false">Panels only: make public</button>
		<button type="button" data-wc-remove>Remove</button>
		<div data-wc-protect-ask hidden><button type="button" data-wc-protect-yes>Make panels only</button><button type="button" data-wc-protect-no>Cancel</button></div>
		<div data-wc-release-ask hidden><button type="button" data-wc-release-yes>Make public</button><button type="button" data-wc-release-no>Cancel</button></div>
		<form data-wc-rules hidden>
			<fieldset data-wc-for="music"><input name="track_title"><input name="track_artist"><input name="track_album"></fieldset>
			<label data-wc-can="timed"><input type="number" name="duration"></label>
			<div data-wc-for="agenda" data-wc-agenda-rules>${ AGENDA( 'agenda_title' ) }</div>
			<fieldset data-wc-for="text"><input type="text" name="text_title"><input type="text" name="text_text"></fieldset>
			<fieldset data-wc-for="figures"><input type="text" name="figures_title"></fieldset>
			<fieldset data-wc-for="countdown"><input type="text" name="countdown_caption_title"><input type="datetime-local" name="countdown_at">
				<select name="countdown_show"><option value="d">Days</option><option value="dhm">Days, hours and minutes</option></select><input type="text" name="countdown_caption_text"></fieldset>
			<div data-wc-for="page" data-wc-stream-address>A video address.</div>
			<label data-wc-for="stream"><input type="url" name="stream_url"></label>
			<fieldset data-wc-for="stream"><input type="radio" name="stream_end" value="video"><input type="radio" name="stream_end" value="time"></fieldset>
			<fieldset data-wc-for="stream" data-wc-stream-turn hidden><input type="radio" name="stream_turn" value="whole"><input type="radio" name="stream_turn" value="one"></fieldset>
			<fieldset data-wc-for="video stream"><input type="checkbox" name="video_sound" value="1"><p data-wc-for="video">Muted under the music.</p><p data-wc-for="stream">Muted until it plays.</p></fieldset>
			<fieldset data-wc-for="video">
				<input type="radio" name="video_fit" value="whole"><input type="radio" name="video_fit" value="cover">
				<div data-wc-video-blur><input type="radio" name="video_blur" value="contain"><input type="radio" name="video_blur" value="frame"><input type="radio" name="video_blur" value="blur"></div>
				<input type="radio" name="video_show" value="start"><input type="radio" name="video_show" value="whole"><input type="radio" name="video_show" value="card">
				<div data-wc-video-ground><input type="radio" name="video_ground" value="band"><input type="radio" name="video_ground" value="fade"></div>
				<input name="video_title"><input name="video_text">
			</fieldset>
			<fieldset data-wc-for="video" data-wc-subtitles>
				<input type="hidden" name="subtitle_id" value="">
				<p data-wc-subtitle-none>None</p><p data-wc-subtitle-chosen hidden><strong data-wc-subtitle-name></strong></p>
				<p data-wc-subtitle-match hidden>Found by name</p>
				<button type="button" data-wc-subtitle-choose>Choose a subtitle file</button><button type="button" data-wc-subtitle-remove hidden>Remove</button>
				<input type="radio" name="subtitle_color" value="white"><input type="radio" name="subtitle_color" value="yellow">
				<input type="radio" name="subtitle_size" value="normal"><input type="radio" name="subtitle_size" value="large">
				<input type="radio" name="subtitle_when" value="always"><input type="radio" name="subtitle_when" value="muted">
			</fieldset>
			<fieldset data-wc-for="link"><input type="url" name="link_url"><input type="text" name="link_title"><input type="text" name="link_text"></fieldset>
			<label data-wc-for="page"><input type="number" name="reload"></label>
			<fieldset data-wc-for="image">
				<input type="radio" name="image_fit" value="contain"><input type="radio" name="image_fit" value="cover">
				<input type="radio" name="caption_place" value="top"><input type="radio" name="caption_place" value="middle"><input type="radio" name="caption_place" value="bottom">
				<input type="radio" name="caption_ground" value="band"><input type="radio" name="caption_ground" value="fade">
				<input type="text" name="caption_title"><input type="text" name="caption_text">
			</fieldset>
			<fieldset data-wc-for="pdf" data-wc-pdf>
				<p data-wc-pages-count data-format="Pages converted to images: %d"></p>
				<ol data-wc-pages data-alt="Page %d"></ol>
				<p data-wc-pages-none>Not converted yet.</p>
				<input type="radio" name="pdf_fit" value="contain"><input type="radio" name="pdf_fit" value="cover">
				<p data-wc-pages-total data-format="The whole PDF stays %d seconds."></p>
			</fieldset>
			<fieldset data-wc-can="card_image" data-wc-picture>
				<input type="hidden" name="card_image" value=""><img src="" alt="" data-wc-picture-preview hidden>
				<p data-wc-picture-label="page">The page's own</p><p data-wc-picture-label="link">None</p><p data-wc-picture-label="countdown">No background</p><p data-wc-picture-label="chosen" hidden>Yours</p>
				<button type="button" data-wc-picture-choose>Choose an image</button>
				<button type="button" data-wc-picture-capture hidden>Capture the page</button>
				<button type="button" data-wc-picture-reset hidden>Use the page's picture</button>
			</fieldset>
			<label data-wc-can="latest" data-wc-latest><input type="number" name="post_count"></label>
			<label data-wc-can="latest" data-wc-latest><input type="number" name="post_offset"></label>
			<label data-wc-can="latest" data-wc-latest><input type="number" name="post_days"></label>
			<fieldset data-wc-can="card">
				<input type="radio" name="card_style" value="card"><input type="radio" name="card_style" value="over">
				<div data-wc-card-fallback><input type="radio" name="card_fallback" value="plain"><input type="radio" name="card_fallback" value="default"></div>
			</fieldset>
			<fieldset data-wc-can="latest" data-wc-latest data-wc-ticker-posts>${ CATEGORIES }</fieldset>
			<div data-wc-for="ticker">${ TICKER_FIELDS }</div>
			<fieldset data-wc-for="post">${ SHOWS( false ) }</fieldset>
			<input type="date" name="starts_on"><input type="date" name="ends_on">
			<input type="time" name="time_from"><input type="time" name="time_to">
			<select name="play_when" data-wc-play-when><option value="always">Always</option><option value="open">During</option><option value="busy">Busy</option><option value="closed">Outside</option></select>
			<label data-wc-waiting-field hidden><input type="number" name="waiting_min" disabled></label>
			<fieldset data-wc-can="frequency">
				<select name="frequency" data-wc-frequency><option value="normal">Normal</option><option value="more">More</option><option value="less">Less</option></select>
				<label data-wc-frequency-field hidden data-max-more="20" data-max-less="10"><span data-wc-frequency-label="more">Between</span><span data-wc-frequency-label="less">Rounds</span><input type="number" name="frequency_every" min="2" disabled></label>
			</fieldset>
			${ DAYS }
			<fieldset data-wc-panels-field><span data-wc-panels></span></fieldset>
			<button type="submit">Save rules</button>
		</form>
	</li></template>
</div>`;

const CONFIG = {
	rest: 'https://site.test/wp-json/waitcast/v1/',
	search: 'https://site.test/wp-json/wp/v2/search',
	nonce: 'fake-nonce',
	limit: 1024 * 1048576,
	locations: [
		{ id: 1, name: 'Reception', panels: [ { id: 7, label: 'Hall' }, { id: 8, label: 'Door' } ] },
		{ id: 2, name: 'Library', panels: [] },
	],
	types: { screen: [ 'image/jpeg', 'video/mp4' ], music: [ 'audio/mpeg' ] },
	kinds: CAN,
};

function item( id, kind, extra ) {
	return Object.assign( {
		id,
		location_id: 1,
		kind,
		attachment_id: 'page' === kind ? null : 100 + id,
		url: 'page' === kind ? 'https://news.test/' : '',
		position: id,
		duration: null,
		reload: 0,
		starts_on: null,
		ends_on: null,
		weekdays: EVERY_DAY,
		time_from: null,
		time_to: null,
		panels: '',
		title: 'page' === kind ? 'https://news.test/' : 'File ' + id,
		mime: '',
		bytes: 'page' === kind ? 0 : 2 * 1048576,
		seconds: 'video' === kind ? 42 : 10,
		card: 'page' === kind,
	}, extra || {} );
}

const LIST = [ item( 1, 'image' ), item( 2, 'video', { starts_on: '2026-12-01' } ), item( 3, 'page' ), item( 4, 'music' ), item( 5, 'music' ) ];

function listing( items, extra ) {
	return Object.assign( { items, bytes: 8 * 1048576, limit: CONFIG.limit, over_limit: false }, extra || {} );
}

/**
 * A fetch answering from a queue of handlers, falling back to the list.
 */
function fakeFetch( list ) {
	const answers = [];
	const fn = vi.fn( ( url, init ) => {
		const next = answers.shift();
		const answer = next ? next( url, init ) : { status: 200, body: listing( list || LIST ) };
		if ( answer instanceof Error ) {
			return Promise.reject( answer );
		}
		return Promise.resolve( {
			ok: answer.status >= 200 && answer.status < 300,
			status: answer.status,
			json: () => ( undefined === answer.body ? Promise.reject( new Error( 'no body' ) ) : Promise.resolve( answer.body ) ),
		} );
	} );
	fn.answers = answers;
	fn.body = ( index ) => JSON.parse( fn.mock.calls[ index ][ 1 ].body );
	return fn;
}

function fakeMedia( chosen ) {
	const frames = [];
	const media = vi.fn( ( options ) => {
		const handlers = {};
		const frame = {
			options,
			on: ( name, fn ) => {
				handlers[ name ] = fn;
			},
			open: vi.fn( () => handlers.select() ),
			state: () => ( { get: () => ( { toJSON: () => chosen } ) } ),
		};
		frames.push( frame );
		return frame;
	} );
	media.frames = frames;
	return media;
}

const q = ( selector ) => document.querySelector( selector );
const shared = () => {
	const track = { stop: vi.fn() };
	return { track, stream: { getTracks: () => [ track ] } };
};
const rows = ( list ) => Array.from( document.querySelectorAll( `[data-wc-list="${ list }"] > li` ) );
const flush = () => new Promise( ( resolve ) => setTimeout( resolve, 0 ) );

function setup( options ) {
	const opts = options || {};
	const fetch = fakeFetch( opts.list );
	const screen = createScreen( { window, config: Object.assign( {}, CONFIG, opts.config || {} ), fetch, media: 'media' in opts ? opts.media : fakeMedia( [] ), grab: opts.grab } );
	return { screen, fetch };
}

/**
 * Start the screen as a manager would: with several locations, pick the
 * first one, which the screen no longer does by itself (#418).
 *
 * @param {Object} screen The screen.
 * @return {Promise<void>} Settles when drawn.
 */
async function startAt( screen ) {
	await screen.start();
	if ( null === screen.state().location ) {
		await screen.choose( 1 );
	}
}

beforeEach( () => {
	document.body.innerHTML = MARKUP;
	document.documentElement.lang = 'en-US';
} );

afterEach( () => {
	vi.restoreAllMocks();
} );

describe( 'helpers', () => {
	it( 'plays a file as the kind of its list whose types share its family', () => {
		expect( fileKind( 'video/mp4', 'screen', CAN ) ).toBe( 'video' );
		expect( fileKind( 'video/quicktime', 'screen', CAN ) ).toBe( 'video' );
		expect( fileKind( 'image/webp', 'screen', CAN ) ).toBe( 'image' );
		expect( fileKind( 'application/pdf', 'screen', CAN ) ).toBe( 'pdf' );
		expect( fileKind( 'audio/mpeg', 'music', CAN ) ).toBe( 'music' );
		// Anything else is the list's first file kind, which the site refuses with its reason.
		expect( fileKind( undefined, 'screen', CAN ) ).toBe( 'image' );
		expect( fileKind( 'audio/mpeg', 'screen', CAN ) ).toBe( 'image' );
		expect( fileKind( 'image/png', 'ticker', CAN ) ).toBe( '' );
		expect( fileKind( 'image/png', 'screen', null ) ).toBe( '' );
	} );

	it( 'puts an item in the list its kind names', () => {
		expect( listOf( { kind: 'music' }, CAN ) ).toBe( 'music' );
		expect( listOf( { kind: 'ticker' }, CAN ) ).toBe( 'ticker' );
		expect( listOf( { kind: 'link' }, CAN ) ).toBe( 'screen' );
		expect( listOf( { kind: 'gone' }, CAN ) ).toBe( 'screen' );
	} );

	it( 'keeps own fields only for kinds the site knows', () => {
		const bare = document.createElement( 'form' );
		// An unknown kind takes no shared field and none of its own.
		expect( Object.keys( rulesOf( bare, 'gone', CAN ) ).sort() ).toEqual( [ 'ends_on', 'panels', 'play_when', 'starts_on', 'time_from', 'time_to', 'waiting_min', 'weekdays' ] );
	} );

	it( 'tells an item with a rule from one that plays always', () => {
		expect( ruled( item( 1, 'image' ) ) ).toBe( false );
		expect( ruled( item( 1, 'image', { weekdays: 62 } ) ) ).toBe( true );
		expect( ruled( item( 1, 'image', { panels: '7' } ) ) ).toBe( true );
		expect( ruled( item( 1, 'image', { time_from: '08:00:00', time_to: '12:00:00' } ) ) ).toBe( true );
		expect( ruled( item( 1, 'image', { weekdays: 0 } ) ) ).toBe( false );
	} );

	it( 'writes a size in megabytes', () => {
		expect( size( 1048576 * 2.5, 'en-US' ) ).toBe( '2.5 MB' );
		expect( size( 1048576 * 1024, 'en-US' ) ).toBe( '1,024 MB' );
		expect( size( 1048576, 'not a locale!' ) ).toBe( '1.0 MB' );
	} );
} );

describe( 'the screen', () => {
	it( 'says there is no location yet, and draws nothing else', async () => {
		const { screen, fetch } = setup( { config: { locations: [] } } );
		await screen.start();
		expect( q( '[data-wc-none]' ).hidden ).toBe( false );
		expect( q( '[data-wc-screen]' ).hidden ).toBe( true );
		expect( fetch ).not.toHaveBeenCalled();
	} );

	it( 'starts nowhere without its markup', async () => {
		document.body.innerHTML = '';
		const { screen, fetch } = setup();
		await screen.start();
		expect( fetch ).not.toHaveBeenCalled();
	} );

	it( 'draws the first location\'s lists, in order, with the space they take', async () => {
		const { screen, fetch } = setup();
		await startAt( screen );
		expect( fetch.mock.calls[ 0 ][ 0 ] ).toBe( CONFIG.rest + 'content?location_id=1&_locale=user' );
		expect( fetch.mock.calls[ 0 ][ 1 ].headers[ 'X-WP-Nonce' ] ).toBe( 'fake-nonce' );
		expect( fetch.mock.calls[ 0 ][ 1 ].credentials ).toBe( 'same-origin' );
		expect( q( '[data-wc-screen]' ).hidden ).toBe( false );
		expect( q( '[data-wc-location-field]' ).hidden ).toBe( false );
		expect( Array.from( q( '[data-wc-location]' ).options ).map( ( o ) => o.textContent ) ).toEqual( [ 'Reception', 'Library' ] );

		const screenRows = rows( 'screen' );
		expect( screenRows.map( ( li ) => li.querySelector( '[data-wc-title]' ).textContent ) ).toEqual( [ 'File 1', 'File 2', 'https://news.test/' ] );
		expect( rows( 'music' ) ).toHaveLength( 2 );
		expect( q( '[data-wc-empty="screen"]' ).hidden ).toBe( true );
		const video = screenRows[ 1 ];
		expect( video.querySelector( '[data-wc-kind="video"]' ).hidden ).toBe( false );
		expect( video.querySelector( '[data-wc-kind="image"]' ).hidden ).toBe( true );
		expect( video.querySelector( '[data-wc-seconds]' ).textContent ).toBe( '42 s' );
		expect( video.querySelector( '[data-wc-size]' ).textContent ).toBe( '2 MB' );
		expect( video.querySelector( '[data-wc-ruled]' ).hidden ).toBe( false );
		expect( screenRows[ 2 ].querySelector( '[data-wc-size]' ).hidden ).toBe( true );
		expect( screenRows[ 2 ].querySelector( '[data-wc-card]' ).hidden ).toBe( false );
		expect( video.querySelector( '[data-wc-card]' ).hidden ).toBe( true );
		expect( screenRows[ 2 ].querySelector( '[data-wc-embed]' ).hidden ).toBe( true );
		expect( screenRows[ 0 ].querySelector( '[data-wc-move="-1"]' ).disabled ).toBe( true );
		expect( screenRows[ 2 ].querySelector( '[data-wc-move="1"]' ).disabled ).toBe( true );

		expect( q( '[data-wc-usage]' ).textContent ).toBe( '8 MB of 1,024 MB' );
		expect( q( '[data-wc-meter]' ).style.width ).toMatch( /^0\.78/ );
		expect( q( '[data-wc-over]' ).hidden ).toBe( true );
	} );

	it( 'warns past the limit, and says when a list is empty', async () => {
		const { screen, fetch } = setup( { list: [] } );
		fetch.answers.push( () => ( { status: 200, body: listing( [], { bytes: 2048 * 1048576, over_limit: true } ) } ) );
		await startAt( screen );
		expect( q( '[data-wc-over]' ).hidden ).toBe( false );
		expect( q( '[data-wc-meter]' ).style.width ).toBe( '100%' );
		expect( q( '[data-wc-empty="music"]' ).hidden ).toBe( false );
	} );

	it( 'waits for a location to be picked when there are several, and reads nothing before (#418)', async () => {
		const { screen, fetch } = setup();
		await screen.start();
		const select = q( '[data-wc-location]' );
		expect( fetch ).not.toHaveBeenCalled();
		expect( screen.state().location ).toBe( null );
		expect( select.value ).toBe( '' );
		expect( q( '[data-wc-needs-location]' ).hidden ).toBe( true );
		expect( q( '[data-wc-location-prompt]' ).hidden ).toBe( false );

		// The placeholder picked again does nothing.
		select.dispatchEvent( new Event( 'change' ) );
		await flush();
		expect( fetch ).not.toHaveBeenCalled();

		select.value = '2';
		select.dispatchEvent( new Event( 'change' ) );
		await flush();
		expect( fetch.mock.calls[ 0 ][ 0 ] ).toBe( CONFIG.rest + 'content?location_id=2&_locale=user' );
		expect( q( '[data-wc-needs-location]' ).hidden ).toBe( false );
		expect( q( '[data-wc-location-prompt]' ).hidden ).toBe( true );
		expect( q( '[data-wc-location-none]' ) ).toBe( null );
		expect( Array.from( select.options ).map( ( o ) => o.textContent ) ).toEqual( [ 'Reception', 'Library' ] );
	} );

	it( 'draws the only location at once (#418)', async () => {
		const { screen, fetch } = setup( { config: { locations: [ CONFIG.locations[ 0 ] ] } } );
		await screen.start();
		expect( fetch.mock.calls[ 0 ][ 0 ] ).toBe( CONFIG.rest + 'content?location_id=1&_locale=user' );
		expect( q( '[data-wc-needs-location]' ).hidden ).toBe( false );
	} );

	it( 'hides the picker for one location, and reads another when picked', async () => {
		const one = setup( { config: { locations: [ CONFIG.locations[ 0 ] ] } } );
		await startAt( one.screen );
		expect( q( '[data-wc-location-field]' ).hidden ).toBe( true );

		document.body.innerHTML = MARKUP;
		const { screen, fetch } = setup();
		await startAt( screen );
		const select = q( '[data-wc-location]' );
		select.value = '2';
		select.dispatchEvent( new Event( 'change' ) );
		await flush();
		expect( fetch.mock.calls[ 1 ][ 0 ] ).toBe( CONFIG.rest + 'content?location_id=2&_locale=user' );
		expect( screen.state().location ).toBe( 2 );
	} );

	it( 'shows and saves each list\'s play order per location, putting it back when refused (#192, #194)', async () => {
		const locations = [ { id: 1, name: 'Reception', order: 'random', music: 'sequential', panels: [] }, { id: 2, name: 'Library', order: 'sequential', music: 'random', panels: [] } ];
		const { screen, fetch } = setup( { config: { locations } } );
		await startAt( screen );
		const order = q( '[data-wc-play-order="screen"]' );
		const music = q( '[data-wc-play-order="music"]' );
		expect( [ order.value, music.value ] ).toEqual( [ 'random', 'sequential' ] );

		fetch.answers.push( () => ( { status: 200, body: { play_order: 'sequential', music_order: 'sequential' } } ) );
		order.value = 'sequential';
		order.dispatchEvent( new Event( 'change' ) );
		await flush();
		let sent = fetch.mock.calls.length - 1;
		expect( fetch.mock.calls[ sent ][ 0 ] ).toBe( CONFIG.rest + 'content/play-order?_locale=user' );
		expect( fetch.body( sent ) ).toEqual( { location_id: 1, play_order: 'sequential' } );
		expect( locations[ 0 ].order ).toBe( 'sequential' );

		fetch.answers.push( () => ( { status: 200, body: { play_order: 'sequential', music_order: 'random' } } ) );
		music.value = 'random';
		music.dispatchEvent( new Event( 'change' ) );
		await flush();
		sent = fetch.mock.calls.length - 1;
		expect( fetch.body( sent ) ).toEqual( { location_id: 1, music_order: 'random' } );
		expect( locations[ 0 ].music ).toBe( 'random' );

		await screen.choose( 2 );
		expect( [ order.value, music.value ] ).toEqual( [ 'sequential', 'random' ] );
		fetch.answers.push( () => ( { status: 400, body: { code: 'rest_invalid_param', message: 'Refused.' } } ) );
		music.value = 'sequential';
		await screen.playOrder( 'music', 'sequential' );
		expect( music.value ).toBe( 'random' );
		expect( locations[ 1 ].music ).toBe( 'random' );
		expect( q( '[data-wc-error-text]' ).textContent ).toBe( 'Refused.' );
	} );

	it( 'shows the site\'s message when the list cannot be read', async () => {
		const { screen, fetch } = setup();
		fetch.answers.push( () => ( { status: 403, body: { code: 'rest_forbidden', message: 'Not allowed.' } } ) );
		await startAt( screen );
		expect( q( '[data-wc-error]' ).hidden ).toBe( false );
		expect( q( '[data-wc-error-text]' ).textContent ).toBe( 'Not allowed.' );
	} );

	it( 'says the site did not answer when the request fails', async () => {
		const { screen, fetch } = setup();
		fetch.answers.push( () => new Error( 'offline' ) );
		await startAt( screen );
		expect( q( '[data-wc-error-text]' ).textContent ).toBe( 'No answer.' );
		fetch.answers.push( () => ( { status: 500 } ) );
		await screen.load();
		expect( q( '[data-wc-error-text]' ).textContent ).toBe( 'No answer.' );
	} );
} );

describe( 'adding', () => {
	it( 'adds what the picker chose, in order and by kind, then reads the list again', async () => {
		const media = fakeMedia( [ { id: 31, mime: 'image/png' }, { id: 32, mime: 'video/mp4' } ] );
		const { screen, fetch } = setup( { media } );
		await startAt( screen );
		fetch.answers.push( () => ( { status: 201, body: {} } ), () => ( { status: 201, body: {} } ) );
		q( '[data-wc-add="screen"]' ).click();
		await flush();
		await flush();
		expect( media.frames[ 0 ].options ).toEqual( { title: 'Pick', button: { text: 'Add' }, multiple: true, library: { type: CONFIG.types.screen } } );
		expect( fetch.mock.calls[ 1 ][ 0 ] ).toBe( CONFIG.rest + 'content?location_id=1&_locale=user' );
		expect( fetch.mock.calls[ 1 ][ 1 ].method ).toBe( 'POST' );
		expect( fetch.body( 1 ) ).toEqual( { kind: 'image', attachment_id: 31 } );
		expect( fetch.body( 2 ) ).toEqual( { kind: 'video', attachment_id: 32 } );
		expect( fetch.mock.calls[ 3 ][ 1 ].method ).toBe( 'GET' );
		expect( q( '[data-wc-status]' ).textContent ).toBe( 'Saved.' );
	} );

	it( 'adds music as music', async () => {
		const media = fakeMedia( [ { id: 41, mime: 'audio/mpeg' } ] );
		const { screen, fetch } = setup( { media } );
		await startAt( screen );
		fetch.answers.push( () => ( { status: 201, body: {} } ) );
		q( '[data-wc-add="music"]' ).click();
		await flush();
		expect( media.frames[ 0 ].options.library.type ).toEqual( [ 'audio/mpeg' ] );
		expect( fetch.body( 1 ) ).toEqual( { kind: 'music', attachment_id: 41 } );
	} );

	it( 'stops at the first file refused, saying why', async () => {
		const media = fakeMedia( [ { id: 31, mime: 'video/mp4' }, { id: 32, mime: 'image/png' } ] );
		const { screen, fetch } = setup( { media } );
		await startAt( screen );
		fetch.answers.push( () => ( { status: 400, body: { code: 'waitcast_media_codec', message: 'This video is HEVC (H.265).', data: { status: 400 } } } ) );
		q( '[data-wc-add="screen"]' ).click();
		await flush();
		await flush();
		expect( q( '[data-wc-error-text]' ).textContent ).toBe( 'This video is HEVC (H.265).' );
		// The refused one, then the list again; the second file is not sent.
		expect( fetch ).toHaveBeenCalledTimes( 3 );
		expect( fetch.mock.calls[ 2 ][ 1 ].method ).toBe( 'GET' );
	} );

	it( 'does nothing without the Media Library picker', async () => {
		const { screen, fetch } = setup( { media: null } );
		await startAt( screen );
		q( '[data-wc-add="screen"]' ).click();
		await flush();
		expect( fetch ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'opens one Add menu, closed by Escape, a click outside or a choice', async () => {
		const { screen } = setup();
		await startAt( screen );
		const button = q( '[data-wc-add-menu]' );
		const options = q( '[data-wc-add-options]' );
		button.click();
		expect( options.hidden ).toBe( false );
		expect( button.getAttribute( 'aria-expanded' ) ).toBe( 'true' );
		expect( document.activeElement ).toBe( q( '[data-wc-add="screen"]' ) );
		document.dispatchEvent( new KeyboardEvent( 'keydown', { key: 'Escape' } ) );
		expect( options.hidden ).toBe( true );
		expect( document.activeElement ).toBe( button );
		button.click();
		document.body.click();
		expect( options.hidden ).toBe( true );
		button.click();
		button.click();
		expect( button.getAttribute( 'aria-expanded' ) ).toBe( 'false' );
		button.click();
		q( '[data-wc-draft="page"]' ).click();
		expect( options.hidden ).toBe( true );
		expect( q( '[data-wc-drafts] [data-wc-draft-form]' ) ).not.toBeNull();
	} );

	it( 'opens a new web page at the end of the list, and Cancel drops it without a request', async () => {
		const { screen, fetch } = setup( { list: [] } );
		await startAt( screen );
		expect( q( '[data-wc-empty="screen"]' ).hidden ).toBe( false );
		const form = screen.draft( 'page' );
		expect( document.activeElement ).toBe( form.elements.namedItem( 'url' ) );
		expect( q( '[data-wc-empty="screen"]' ).hidden ).toBe( true );
		// One new item at a time.
		screen.draft( 'latest' );
		expect( q( '[data-wc-drafts]' ).children.length ).toBe( 1 );
		q( '[data-wc-draft-cancel]' ).click();
		expect( q( '[data-wc-drafts]' ).children.length ).toBe( 0 );
		expect( q( '[data-wc-empty="screen"]' ).hidden ).toBe( false );
		expect( fetch ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'adds a new web page, and keeps it open with the address marked when it is refused', async () => {
		const { screen, fetch } = setup();
		await startAt( screen );
		let form = screen.draft( 'page' );
		form.elements.namedItem( 'url' ).value = ' https://news.test/ ';
		fetch.answers.push( () => ( { status: 201, body: {} } ) );
		form.dispatchEvent( new Event( 'submit', { cancelable: true } ) );
		await flush();
		await flush();
		expect( fetch.body( 1 ) ).toEqual( { kind: 'page', url: 'https://news.test/' } );
		expect( q( '[data-wc-drafts]' ).children.length ).toBe( 0 );
		expect( q( '[data-wc-status]' ).textContent ).toBe( 'Saved.' );

		// A page that refuses a panel's frame saves with the card notice (#52).
		form = screen.draft( 'page' );
		form.elements.namedItem( 'url' ).value = 'https://news.test/other/';
		fetch.answers.push( () => ( { status: 201, body: { framing: 'refused' } } ) );
		await screen.submitDraft( form );
		expect( q( '[data-wc-status]' ).textContent ).toBe( 'Saved, shown as a card.' );

		// One this site still refuses names the server or the CDN (#94).
		form = screen.draft( 'page' );
		form.elements.namedItem( 'url' ).value = 'https://site.test/news/';
		fetch.answers.push( () => ( { status: 201, body: { framing: 'refused_here' } } ) );
		await screen.submitDraft( form );
		expect( q( '[data-wc-status]' ).textContent ).toBe( 'Saved, refused here.' );

		// One whose embeddable version plays instead says so (#150).
		form = screen.draft( 'page' );
		form.elements.namedItem( 'url' ).value = 'https://video.test/watch/';
		fetch.answers.push( () => ( { status: 201, body: { framing: 'embedded' } } ) );
		await screen.submitDraft( form );
		expect( q( '[data-wc-status]' ).textContent ).toBe( 'Saved, embedded.' );

		form = screen.draft( 'page' );
		const url = form.elements.namedItem( 'url' );
		url.value = 'ftp://x';
		fetch.answers.push( () => ( { status: 400, body: { code: 'waitcast_invalid', message: 'The value of url is not valid.', data: { column: 'url', status: 400 } } } ) );
		await screen.submitDraft( form );
		expect( q( '[data-wc-drafts]' ).contains( form ) ).toBe( true );
		expect( url.value ).toBe( 'ftp://x' );
		expect( url.getAttribute( 'aria-invalid' ) ).toBe( 'true' );

		// Sent again, the mark goes.
		fetch.answers.push( () => ( { status: 400, body: { message: 'No.' } } ) );
		await screen.submitDraft( form );
		expect( url.hasAttribute( 'aria-invalid' ) ).toBe( false );
	} );
} );

describe( 'an item', () => {
	it( 'moves within its own list, sending the whole order', async () => {
		const { screen, fetch } = setup();
		await startAt( screen );
		fetch.answers.push( () => ( { status: 200, body: [] } ) );
		const down = rows( 'screen' )[ 0 ].querySelector( '[data-wc-move="1"]' );
		down.click();
		// The row moves at once, keeps focus and the list is busy until the site answers.
		expect( rows( 'screen' ).map( ( li ) => li.getAttribute( 'data-wc-id' ) ) ).toEqual( [ '2', '1', '3' ] );
		expect( document.activeElement ).toBe( down );
		expect( rows( 'screen' )[ 0 ].querySelector( '[data-wc-move="-1"]' ).disabled ).toBe( true );
		expect( down.closest( 'li' ).querySelector( '[data-wc-move="-1"]' ).disabled ).toBe( false );
		expect( document.querySelector( '[data-wc-list="screen"]' ).getAttribute( 'aria-busy' ) ).toBe( 'true' );
		await flush();
		expect( fetch.mock.calls[ 1 ][ 0 ] ).toBe( CONFIG.rest + 'content/order?_locale=user' );
		expect( fetch.body( 1 ) ).toEqual( { location_id: 1, ids: [ 2, 1, 3, 4, 5 ] } );
		expect( document.querySelector( '[data-wc-list="screen"]' ).hasAttribute( 'aria-busy' ) ).toBe( false );
		expect( fetch ).toHaveBeenCalledTimes( 2 );

		fetch.answers.push( () => ( { status: 200, body: [] } ) );
		rows( 'music' )[ 1 ].querySelector( '[data-wc-move="-1"]' ).click();
		await flush();
		expect( fetch.body( 2 ) ).toEqual( { location_id: 1, ids: [ 2, 1, 3, 5, 4 ] } );
	} );

	it( 'ignores a click while a move saves, so the order sent is the one on screen', async () => {
		const { screen, fetch } = setup();
		await startAt( screen );
		fetch.answers.push( () => ( { status: 200, body: [] } ) );
		rows( 'screen' )[ 0 ].querySelector( '[data-wc-move="1"]' ).click();
		rows( 'screen' )[ 1 ].querySelector( '[data-wc-move="1"]' ).click();
		await flush();
		expect( fetch ).toHaveBeenCalledTimes( 2 );
		fetch.answers.push( () => ( { status: 200, body: [] } ) );
		rows( 'screen' )[ 1 ].querySelector( '[data-wc-move="1"]' ).click();
		await flush();
		expect( fetch.body( 2 ) ).toEqual( { location_id: 1, ids: [ 2, 3, 1, 4, 5 ] } );
		expect( rows( 'screen' ).map( ( li ) => li.getAttribute( 'data-wc-id' ) ) ).toEqual( [ '2', '3', '1' ] );
	} );

	it( 'puts a refused move back and says why', async () => {
		const { screen, fetch } = setup();
		await startAt( screen );
		fetch.answers.push( () => ( { status: 409, body: { message: 'Not now.' } } ) );
		rows( 'screen' )[ 2 ].querySelector( '[data-wc-move="-1"]' ).click();
		expect( rows( 'screen' ).map( ( li ) => li.getAttribute( 'data-wc-id' ) ) ).toEqual( [ '1', '3', '2' ] );
		expect( rows( 'screen' )[ 1 ].querySelector( '[data-wc-move="1"]' ).disabled ).toBe( false );
		expect( rows( 'screen' )[ 2 ].querySelector( '[data-wc-move="1"]' ).disabled ).toBe( true );
		await flush();
		expect( rows( 'screen' ).map( ( li ) => li.getAttribute( 'data-wc-id' ) ) ).toEqual( [ '1', '2', '3' ] );
		expect( rows( 'screen' )[ 2 ].querySelector( '[data-wc-move="1"]' ).disabled ).toBe( true );
		expect( document.querySelector( '[data-wc-error-text]' ).textContent ).toBe( 'Not now.' );
		expect( screen.state().items.map( ( item ) => item.id ) ).toEqual( [ 1, 2, 3, 4, 5 ] );
	} );

	it( 'moves focus to the other button when a row reaches an end', async () => {
		const { screen, fetch } = setup();
		await startAt( screen );
		fetch.answers.push( () => ( { status: 200, body: [] } ) );
		rows( 'screen' )[ 1 ].querySelector( '[data-wc-move="-1"]' ).click();
		expect( document.activeElement ).toBe( rows( 'screen' )[ 0 ].querySelector( '[data-wc-move="1"]' ) );
		await flush();
	} );

	it( 'does not move past either end', async () => {
		const { screen, fetch } = setup();
		await startAt( screen );
		await screen.move( screen.state().items[ 0 ], -1 );
		await screen.move( screen.state().items[ 4 ], 1 );
		await screen.move( { id: 99, kind: 'image' }, 1 );
		expect( fetch ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'folds its rules until asked, with only the fields of its kind', async () => {
		const { screen } = setup();
		await startAt( screen );
		const [ image, video, page ] = rows( 'screen' );
		const toggle = image.querySelector( '[data-wc-toggle]' );
		const form = image.querySelector( '[data-wc-rules]' );
		expect( form.hidden ).toBe( true );
		toggle.click();
		expect( form.hidden ).toBe( false );
		expect( toggle.getAttribute( 'aria-expanded' ) ).toBe( 'true' );
		toggle.click();
		expect( form.hidden ).toBe( true );

		expect( image.querySelector( '[data-wc-for="page"]' ).hidden ).toBe( true );
		expect( image.querySelector( '[name="reload"]' ).disabled ).toBe( true );
		expect( video.querySelector( '[data-wc-can="timed"]' ).hidden ).toBe( true );
		expect( image.querySelector( '[name="post_show"]' ).disabled ).toBe( true );
		expect( page.querySelector( 'label[data-wc-for="page"]' ).hidden ).toBe( false );
		expect( video.querySelector( '[name="starts_on"]' ).value ).toBe( '2026-12-01' );
		// Every day shows as no day ticked.
		expect( image.querySelectorAll( '[name="weekdays"]:checked' ) ).toHaveLength( 0 );
		expect( Array.from( image.querySelectorAll( '[name="panels"]' ) ).map( ( b ) => b.parentElement.textContent.trim() ) ).toEqual( [ 'Hall', 'Door' ] );
	} );

	it( 'marks an item kept to some panels, and leaves an every-panel item unmarked', async () => {
		const list = [
			item( 1, 'image' ),
			item( 2, 'image', { panels: '8,7' } ),
			item( 3, 'video', { panels: '99' } ),
		];
		const { screen } = setup( { list } );
		await startAt( screen );
		const items = rows( 'screen' );
		const only = ( li ) => li.querySelector( '[data-wc-only]' );

		expect( only( items[ 0 ] ).hidden ).toBe( true );
		expect( items[ 0 ].classList.contains( 'is-only' ) ).toBe( false );
		expect( only( items[ 1 ] ).hidden ).toBe( false );
		expect( only( items[ 1 ] ).textContent ).toBe( 'Only on: Door, Hall' );
		expect( items[ 1 ].classList.contains( 'is-only' ) ).toBe( true );
		// A panel no longer paired still marks the item, as removed.
		expect( only( items[ 2 ] ).textContent ).toBe( 'Only on: a removed panel' );
	} );

	it( 'warns about an item marked on only part of a sync group (#651)', async () => {
		const groups = [ { label: 'Front', members: [ 7, 8 ] }, { label: 'Back', members: [ 9, 10 ] } ];
		const config = { locations: [ Object.assign( {}, CONFIG.locations[ 0 ], { groups } ), CONFIG.locations[ 1 ] ] };
		const list = [
			item( 1, 'image', { panels: '7' } ),
			item( 2, 'image', { panels: '7,8' } ),
			item( 3, 'image' ),
			item( 4, 'image', { panels: '8,9' } ),
			item( 5, 'music', { panels: '7' } ),
		];
		const { screen } = setup( { list, config } );
		await startAt( screen );
		const sync = ( li ) => li.querySelector( '[data-wc-sync]' );
		const [ part, whole, every, two ] = rows( 'screen' );

		expect( sync( part ).hidden ).toBe( false );
		expect( sync( part ).textContent ).toBe( 'On 1 of 2 in Front.' );
		expect( sync( whole ).hidden ).toBe( true );
		expect( sync( every ).hidden ).toBe( true );
		expect( sync( two ).textContent ).toBe( 'On 1 of 2 in Front. On 1 of 2 in Back.' );
		// Music stays each panel's, so a group never warns about it.
		expect( sync( rows( 'music' )[ 0 ] ).hidden ).toBe( true );
	} );

	it( 'finds the groups an item is marked on in part, and none without groups', () => {
		const groups = [ { label: 'Front', members: [ 7, 8, 9 ] } ];
		expect( partial( { kind: 'video', panels: '9,8' }, groups, CAN ) ).toEqual( [ { label: 'Front', marked: 2, count: 3 } ] );
		expect( partial( { kind: 'video', panels: '1' }, groups, CAN ) ).toEqual( [] );
		expect( partial( { kind: 'video', panels: '7' }, undefined, CAN ) ).toEqual( [] );
		expect( partial( { kind: 'ticker', panels: '7' }, groups, CAN ) ).toEqual( [] );
	} );

	it( 'shows the rules it has, and hides the panels where the location has none', async () => {
		const list = [ item( 1, 'page', { duration: 20, reload: 300, weekdays: 2 + 4, time_from: '08:00:00', time_to: '12:30:00', panels: '8' } ) ];
		const { screen } = setup( { list } );
		await startAt( screen );
		const form = rows( 'screen' )[ 0 ].querySelector( '[data-wc-rules]' );
		expect( form.elements.namedItem( 'duration' ).value ).toBe( '20' );
		expect( form.elements.namedItem( 'reload' ).value ).toBe( '300' );
		expect( form.elements.namedItem( 'time_from' ).value ).toBe( '08:00' );
		expect( form.elements.namedItem( 'time_to' ).value ).toBe( '12:30' );
		expect( Array.from( form.querySelectorAll( '[name="weekdays"]:checked' ) ).map( ( b ) => b.value ) ).toEqual( [ '1', '2' ] );
		expect( Array.from( form.querySelectorAll( '[name="panels"]:checked' ) ).map( ( b ) => b.value ) ).toEqual( [ '8' ] );

		await screen.choose( 2 );
		expect( rows( 'screen' )[ 0 ].querySelector( '[data-wc-panels-field]' ).hidden ).toBe( true );
	} );

	it( 'edits a track\'s name, artist and album with its rules, and names the artist in the list', async () => {
		const list = [ item( 4, 'music', { title: 'Song', track_title: 'Song', track_artist: 'Band', track_album: '' } ), item( 1, 'image' ) ];
		const { screen, fetch } = setup( { list } );
		await startAt( screen );
		const [ track ] = rows( 'music' );
		const [ image ] = rows( 'screen' );
		expect( track.querySelector( '[data-wc-title]' ).textContent ).toBe( 'Song · Band' );
		expect( track.querySelector( '[data-wc-label="music"]' ).hidden ).toBe( false );
		expect( track.querySelector( '[data-wc-label="rules"]' ).hidden ).toBe( true );
		expect( image.querySelector( '[data-wc-label="music"]' ).hidden ).toBe( true );
		expect( image.querySelector( '[name="track_title"]' ).disabled ).toBe( true );
		const form = track.querySelector( '[data-wc-rules]' );
		expect( form.elements.namedItem( 'track_artist' ).value ).toBe( 'Band' );
		form.elements.namedItem( 'track_title' ).value = ' Song (live) ';
		form.elements.namedItem( 'track_album' ).value = 'Tour';
		form.dispatchEvent( new Event( 'submit', { cancelable: true } ) );
		await flush();
		expect( fetch.mock.calls[ 1 ][ 0 ] ).toBe( CONFIG.rest + 'content/4?_locale=user' );
		expect( fetch.body( 1 ) ).toMatchObject( { track_title: 'Song (live)', track_artist: 'Band', track_album: 'Tour' } );
		expect( fetch.body( 1 ) ).not.toHaveProperty( 'duration' );
	} );

	it( 'edits an image\'s fit and the text over it, and sends neither for another kind (#176)', async () => {
		const list = [
			item( 1, 'image', { image_fit: 'cover', caption_title: 'Enrolment', caption_text: 'Until Friday.', caption_place: 'top' } ),
			item( 2, 'image' ),
			item( 3, 'video', { mime: 'video/mp4' } ),
		];
		const { screen, fetch } = setup( { list } );
		await startAt( screen );
		const [ captioned, plain, video ] = rows( 'screen' );
		const form = captioned.querySelector( '[data-wc-rules]' );
		expect( form.elements.namedItem( 'image_fit' ).value ).toBe( 'cover' );
		expect( form.elements.namedItem( 'caption_place' ).value ).toBe( 'top' );
		expect( form.elements.namedItem( 'caption_title' ).value ).toBe( 'Enrolment' );
		expect( form.elements.namedItem( 'caption_text' ).value ).toBe( 'Until Friday.' );
		const bare = plain.querySelector( '[data-wc-rules]' );
		expect( bare.elements.namedItem( 'image_fit' ).value ).toBe( 'contain' );
		expect( bare.elements.namedItem( 'caption_place' ).value ).toBe( 'bottom' );
		expect( bare.elements.namedItem( 'caption_title' ).value ).toBe( '' );
		expect( video.querySelector( '[name="caption_title"]' ).disabled ).toBe( true );

		form.elements.namedItem( 'caption_text' ).value = ' Until Saturday. ';
		form.querySelector( '[name="caption_place"][value="middle"]' ).checked = true;
		form.dispatchEvent( new Event( 'submit', { cancelable: true } ) );
		await flush();
		expect( fetch.mock.calls[ 1 ][ 0 ] ).toBe( CONFIG.rest + 'content/1?_locale=user' );
		expect( fetch.body( 1 ) ).toMatchObject( { image_fit: 'cover', caption_title: 'Enrolment', caption_text: 'Until Saturday.', caption_place: 'middle', caption_ground: 'band' } );
		expect( fetch.body( 1 ) ).not.toHaveProperty( 'card_style' );
	} );

	it( 'edits an image\'s text background (#472)', async () => {
		const { screen, fetch } = setup( { list: [ item( 1, 'image', { caption_title: 'Open', caption_ground: 'fade' } ) ] } );
		await startAt( screen );
		const form = rows( 'screen' )[ 0 ].querySelector( '[data-wc-rules]' );
		expect( form.elements.namedItem( 'caption_ground' ).value ).toBe( 'fade' );
		form.querySelector( '[name="caption_ground"][value="band"]' ).checked = true;
		form.dispatchEvent( new Event( 'submit', { cancelable: true } ) );
		await flush();
		expect( fetch.body( 1 ) ).toMatchObject( { caption_ground: 'band' } );
	} );

	it( 'edits a video\'s text and when it shows, asking for its ground only over the playing video (#473)', async () => {
		const VIDEO = item( 1, 'video', { image_fit: 'cover', caption_title: 'Enrolment', caption_text: 'Until Friday.', caption_ground: 'fade', caption_show: 'whole' } );
		const { screen, fetch } = setup( { list: [ VIDEO, item( 2, 'image' ) ] } );
		await startAt( screen );
		const [ video, image ] = rows( 'screen' ).map( ( row ) => row.querySelector( '[data-wc-rules]' ) );
		// Its fit is its own field, apart from an image's (#494).
		expect( video.elements.namedItem( 'video_fit' ).value ).toBe( 'cover' );
		expect( image.elements.namedItem( 'video_fit' ).value ).toBe( '' );
		expect( video.elements.namedItem( 'video_title' ).value ).toBe( 'Enrolment' );
		expect( video.elements.namedItem( 'video_text' ).value ).toBe( 'Until Friday.' );
		expect( video.elements.namedItem( 'video_show' ).value ).toBe( 'whole' );
		expect( video.elements.namedItem( 'video_ground' ).value ).toBe( 'fade' );
		const ground = video.querySelector( '[data-wc-video-ground]' );
		expect( ground.hidden ).toBe( false );
		expect( image.querySelector( '[data-wc-video-ground]' ).hidden ).toBe( true );
		expect( image.elements.namedItem( 'video_title' ).disabled ).toBe( true );

		const card = video.querySelector( '[name="video_show"][value="card"]' );
		card.checked = true;
		card.dispatchEvent( new Event( 'change' ) );
		expect( ground.hidden ).toBe( true );
		expect( ground.querySelector( 'input' ).disabled ).toBe( true );
		await screen.save( VIDEO, video );
		expect( fetch.body( 1 ) ).toMatchObject( { image_fit: 'cover', caption_title: 'Enrolment', caption_text: 'Until Friday.', caption_show: 'card', caption_ground: 'band' } );
		expect( rules( image, 'image' ) ).not.toHaveProperty( 'caption_show' );
	} );

	it( 'splits a video\'s fit from its blurred background, off, light or in motion, asked only for a whole video (#496)', async () => {
		const LIGHT = item( 1, 'video', { image_fit: 'frame' } );
		const { screen, fetch } = setup( { list: [ LIGHT, item( 2, 'video', { image_fit: 'cover' } ), item( 3, 'video', { image_fit: 'contain' } ), item( 4, 'video' ) ] } );
		await startAt( screen );
		const [ light, cover, off, plain ] = rows( 'screen' ).map( ( row ) => row.querySelector( '[data-wc-rules]' ) );
		expect( [ light, cover, off, plain ].map( ( form ) => form.elements.namedItem( 'video_fit' ).value ) ).toEqual( [ 'whole', 'cover', 'whole', 'whole' ] );
		expect( [ light, off, plain ].map( ( form ) => form.elements.namedItem( 'video_blur' ).value ) ).toEqual( [ 'frame', 'contain', 'blur' ] );
		const blur = light.querySelector( '[data-wc-video-blur]' );
		expect( blur.hidden ).toBe( false );
		expect( cover.querySelector( '[data-wc-video-blur]' ).hidden ).toBe( true );
		expect( rules( light, 'video' ).image_fit ).toBe( 'frame' );
		expect( rules( cover, 'video' ).image_fit ).toBe( 'cover' );
		expect( rules( off, 'video' ).image_fit ).toBe( 'contain' );

		const fill = light.querySelector( '[name="video_fit"][value="cover"]' );
		fill.checked = true;
		fill.dispatchEvent( new Event( 'change' ) );
		expect( blur.hidden ).toBe( true );
		await screen.save( LIGHT, light );
		expect( fetch.body( 1 ) ).toMatchObject( { image_fit: 'cover' } );
		const whole = light.querySelector( '[name="video_fit"][value="whole"]' );
		whole.checked = true;
		whole.dispatchEvent( new Event( 'change' ) );
		expect( blur.hidden ).toBe( false );
		expect( rules( light, 'video' ).image_fit ).toBe( 'frame' );
	} );

	it( 'shows a video\'s subtitle file, says when it was found by the name, and changes it by hand (#474)', async () => {
		const VIDEO = item( 1, 'video', { subtitle_id: 9, subtitle_name: 'class.vtt', subtitle_match: true, subtitle_color: 'yellow', subtitle_size: 'large', subtitle_when: 'muted' } );
		const selected = { id: 12, filename: 'other.vtt' };
		const frames = [];
		const media = vi.fn( ( options ) => {
			const handlers = {};
			const frame = {
				options,
				on: ( name, fn ) => {
					handlers[ name ] = fn;
				},
				open: () => handlers.select(),
				state: () => ( { get: () => ( { first: () => ( { toJSON: () => selected } ) } ) } ),
			};
			frames.push( frame );
			return frame;
		} );
		const { screen, fetch } = setup( { list: [ VIDEO, item( 2, 'video' ) ], media } );
		await startAt( screen );
		const [ video, bare ] = rows( 'screen' ).map( ( row ) => row.querySelector( '[data-wc-rules]' ) );
		const field = video.querySelector( '[data-wc-subtitles]' );
		expect( field.querySelector( '[data-wc-subtitle-name]' ).textContent ).toBe( 'class.vtt' );
		expect( field.querySelector( '[data-wc-subtitle-match]' ).hidden ).toBe( false );
		expect( field.querySelector( '[data-wc-subtitle-none]' ).hidden ).toBe( true );
		expect( video.elements.namedItem( 'subtitle_color' ).value ).toBe( 'yellow' );
		expect( video.elements.namedItem( 'subtitle_size' ).value ).toBe( 'large' );
		expect( video.elements.namedItem( 'subtitle_when' ).value ).toBe( 'muted' );
		expect( bare.querySelector( '[data-wc-subtitle-none]' ).hidden ).toBe( false );
		expect( bare.querySelector( '[data-wc-subtitle-remove]' ).hidden ).toBe( true );

		field.querySelector( '[data-wc-subtitle-choose]' ).click();
		expect( frames[ 0 ].options.library ).toEqual( { type: [ 'text/vtt' ] } );
		expect( field.querySelector( '[data-wc-subtitle-name]' ).textContent ).toBe( 'other.vtt' );
		expect( field.querySelector( '[data-wc-subtitle-match]' ).hidden ).toBe( true, 'A file chosen by hand was not found by the name.' );
		await screen.save( VIDEO, video );
		expect( fetch.body( 1 ) ).toMatchObject( { subtitle_id: 12, subtitle_color: 'yellow', subtitle_size: 'large', subtitle_when: 'muted' } );

		field.querySelector( '[data-wc-subtitle-remove]' ).click();
		expect( field.querySelector( '[data-wc-subtitle-none]' ).hidden ).toBe( false );
		await screen.save( VIDEO, video );
		expect( fetch.body( 3 ) ).toMatchObject( { subtitle_id: 0 } );
	} );

	it( 'asks what a card without its own picture does only when it lies over the picture (#472)', async () => {
		const POST = item( 1, 'post', { attachment_id: null, post_id: 5, card_style: 'over', card_fallback: 'default' } );
		const LINK = item( 2, 'link', { attachment_id: null, url: 'https://example.test/', caption_title: 'Survey' } );
		const { screen, fetch } = setup( { list: [ POST, LINK ] } );
		await startAt( screen );
		const [ post, link ] = rows( 'screen' ).map( ( row ) => row.querySelector( '[data-wc-rules]' ) );
		expect( post.elements.namedItem( 'card_style' ).value ).toBe( 'over' );
		expect( post.elements.namedItem( 'card_fallback' ).value ).toBe( 'default' );
		expect( post.querySelector( '[data-wc-card-fallback]' ).hidden ).toBe( false );
		const fallback = link.querySelector( '[data-wc-card-fallback]' );
		expect( fallback.hidden ).toBe( true );
		expect( fallback.querySelector( 'input' ).disabled ).toBe( true );

		const over = link.querySelector( '[name="card_style"][value="over"]' );
		over.checked = true;
		over.dispatchEvent( new Event( 'change' ) );
		expect( fallback.hidden ).toBe( false );
		link.querySelector( '[name="card_fallback"][value="default"]' ).checked = true;
		await screen.save( LINK, link );
		expect( fetch.body( 1 ) ).toMatchObject( { card_style: 'over', card_fallback: 'default' } );

		post.querySelector( '[name="card_style"][value="card"]' ).checked = true;
		await screen.save( POST, post );
		expect( fetch.body( 3 ) ).toMatchObject( { card_style: 'card', card_fallback: 'plain' } );
	} );


	it( 'saves its rules, and marks the field a refusal names', async () => {
		const { screen, fetch } = setup();
		await startAt( screen );
		const page = rows( 'screen' )[ 2 ];
		const form = page.querySelector( '[data-wc-rules]' );
		form.elements.namedItem( 'duration' ).value = '45';
		form.elements.namedItem( 'reload' ).value = '600';
		form.elements.namedItem( 'time_from' ).value = '12:00';
		form.elements.namedItem( 'time_to' ).value = '08:00';
		form.querySelector( '[name="weekdays"][value="1"]' ).checked = true;
		form.querySelector( '[name="weekdays"][value="5"]' ).checked = true;
		form.querySelector( '[name="panels"][value="7"]' ).checked = true;
		fetch.answers.push( () => ( { status: 400, body: { code: 'waitcast_invalid', message: 'The value of time_to is not valid.', data: { column: 'time_to', status: 400 } } } ) );
		form.dispatchEvent( new Event( 'submit', { cancelable: true } ) );
		await flush();
		expect( fetch.mock.calls[ 1 ][ 0 ] ).toBe( CONFIG.rest + 'content/3?_locale=user' );
		expect( fetch.mock.calls[ 1 ][ 1 ].method ).toBe( 'POST' );
		expect( fetch.body( 1 ) ).toEqual( {
			starts_on: '',
			ends_on: '',
			time_from: '12:00',
			time_to: '08:00',
			weekdays: 2 + 32,
			panels: '7',
			play_when: 'always',
			waiting_min: 0,
			frequency: 'normal',
			frequency_every: 0,
			duration: 45,
			reload: 600,
			card_image: 0,
			card_style: 'card',
			card_fallback: 'plain',
		} );
		expect( form.elements.namedItem( 'time_to' ).getAttribute( 'aria-invalid' ) ).toBe( 'true' );
		expect( fetch ).toHaveBeenCalledTimes( 2 );

		form.elements.namedItem( 'time_to' ).value = '18:00';
		fetch.answers.push( () => ( { status: 200, body: {} } ) );
		form.dispatchEvent( new Event( 'submit', { cancelable: true } ) );
		await flush();
		await flush();
		expect( form.elements.namedItem( 'time_to' ).hasAttribute( 'aria-invalid' ) ).toBe( false );
		expect( q( '[data-wc-status]' ).textContent ).toBe( 'Saved.' );
		expect( fetch.mock.calls[ 3 ][ 1 ].method ).toBe( 'GET' );
	} );

	it( 'sends no duration or reload for a kind that has none, and every day for no day ticked', () => {
		document.body.innerHTML = MARKUP;
		const form = q( 'template[data-wc-item]' ).content.querySelector( 'form' ).cloneNode( true );
		form.elements.namedItem( 'duration' ).value = '';
		expect( rules( form, 'video' ) ).toEqual( { starts_on: '', ends_on: '', time_from: '', time_to: '', weekdays: EVERY_DAY, panels: '', play_when: 'always', waiting_min: 0, frequency: 'normal', frequency_every: 0, video_sound: 0, image_fit: 'blur', caption_title: '', caption_text: '', caption_show: 'start', caption_ground: 'band', subtitle_id: 0, subtitle_color: 'white', subtitle_size: 'normal', subtitle_when: 'always' } );
		expect( rules( form, 'image' ).duration ).toBe( '' );
		expect( rules( form, 'page' ).reload ).toBe( 0 );
		expect( rules( form, 'image' ) ).toMatchObject( { image_fit: 'contain', caption_title: '', caption_text: '', caption_place: 'bottom' } );
		expect( rules( form, 'page' ) ).not.toHaveProperty( 'image_fit' );
		const bare = document.createElement( 'form' );
		expect( rules( bare, 'music' ).starts_on ).toBe( '' );
		expect( rules( bare, 'music' ).play_when ).toBe( 'always' );
	} );

	it( 'turns a video\'s sound on and off, and offers it on videos only (#188)', async () => {
		const { screen, fetch } = setup( { list: [ item( 1, 'video', { video_sound: 1 } ), item( 2, 'image' ) ] } );
		await startAt( screen );
		const [ video, image ] = rows( 'screen' );
		const form = video.querySelector( '[data-wc-rules]' );
		const box = form.elements.namedItem( 'video_sound' );
		expect( box.checked ).toBe( true );
		expect( box.disabled ).toBe( false );
		expect( image.querySelector( '[data-wc-rules]' ).elements.namedItem( 'video_sound' ).disabled ).toBe( true );
		box.checked = false;
		fetch.answers.push( () => ( { status: 200, body: {} } ) );
		await screen.save( item( 1, 'video' ), form );
		expect( fetch.body( 1 ) ).toMatchObject( { video_sound: 0 } );
		box.checked = true;
		expect( rules( form, 'video' ).video_sound ).toBe( 1 );
		expect( rules( form, 'image' ) ).not.toHaveProperty( 'video_sound' );
		expect( rules( document.createElement( 'form' ), 'video' ).video_sound ).toBe( 0 );
	} );

	it( 'edits when an item plays, with N only for "at least N waiting" (#189)', async () => {
		const { screen, fetch } = setup( { list: [ item( 1, 'image', { play_when: 'busy', waiting_min: 4 } ), item( 2, 'image' ) ] } );
		await startAt( screen );
		const [ busy, plain ] = rows( 'screen' );
		expect( busy.querySelector( '[data-wc-ruled]' ).hidden ).toBe( false );
		expect( plain.querySelector( '[data-wc-ruled]' ).hidden ).toBe( true );
		const form = busy.querySelector( '[data-wc-rules]' );
		const field = form.querySelector( '[data-wc-waiting-field]' );
		expect( form.elements.namedItem( 'play_when' ).value ).toBe( 'busy' );
		expect( form.elements.namedItem( 'waiting_min' ).value ).toBe( '4' );
		expect( field.hidden ).toBe( false );
		expect( form.elements.namedItem( 'waiting_min' ).disabled ).toBe( false );

		const select = form.elements.namedItem( 'play_when' );
		select.value = 'closed';
		select.dispatchEvent( new Event( 'change' ) );
		expect( field.hidden ).toBe( true );
		expect( form.elements.namedItem( 'waiting_min' ).disabled ).toBe( true );
		fetch.answers.push( () => ( { status: 200, body: {} } ) );
		await screen.save( item( 1, 'image' ), form );
		expect( fetch.body( 1 ) ).toMatchObject( { play_when: 'closed', waiting_min: 0 } );

		select.value = 'busy';
		select.dispatchEvent( new Event( 'change' ) );
		form.elements.namedItem( 'waiting_min' ).value = '7';
		expect( rules( form, 'image' ) ).toMatchObject( { play_when: 'busy', waiting_min: 7 } );
	} );

	it( 'edits how often an item plays, with N bounded by its mode, never on music (#198)', async () => {
		const { screen, fetch } = setup( { list: [ item( 1, 'image', { frequency: 'less', frequency_every: 3 } ), item( 2, 'image' ) ] } );
		await startAt( screen );
		const [ rare, plain ] = rows( 'screen' );
		expect( rare.querySelector( '[data-wc-ruled]' ).hidden ).toBe( false );
		expect( plain.querySelector( '[data-wc-ruled]' ).hidden ).toBe( true );
		const form = rare.querySelector( '[data-wc-rules]' );
		const field = form.querySelector( '[data-wc-frequency-field]' );
		const every = form.elements.namedItem( 'frequency_every' );
		expect( [ form.elements.namedItem( 'frequency' ).value, every.value, field.hidden, every.disabled, every.max ] ).toEqual( [ 'less', '3', false, false, '10' ] );
		expect( field.querySelector( '[data-wc-frequency-label="less"]' ).hidden ).toBe( false );
		expect( field.querySelector( '[data-wc-frequency-label="more"]' ).hidden ).toBe( true );

		const select = form.elements.namedItem( 'frequency' );
		select.value = 'more';
		select.dispatchEvent( new Event( 'change' ) );
		expect( every.max ).toBe( '20' );
		expect( field.querySelector( '[data-wc-frequency-label="more"]' ).hidden ).toBe( false );
		every.value = '12';
		fetch.answers.push( () => ( { status: 400, body: { message: 'The value of frequency_every is not valid.', data: { column: 'frequency_every' } } } ) );
		await screen.save( item( 1, 'image' ), form );
		expect( fetch.body( 1 ) ).toMatchObject( { frequency: 'more', frequency_every: 12 } );
		expect( every.getAttribute( 'aria-invalid' ) ).toBe( 'true' );

		select.value = 'normal';
		select.dispatchEvent( new Event( 'change' ) );
		expect( [ field.hidden, every.disabled ] ).toEqual( [ true, true ] );
		expect( rules( form, 'image' ) ).toMatchObject( { frequency: 'normal', frequency_every: 0 } );
		expect( rules( form, 'music' ) ).not.toHaveProperty( 'frequency' );
		const music = setup( { list: [ item( 4, 'music' ) ] } );
		await startAt( music.screen );
		const track = rows( 'music' )[ 0 ].querySelector( '[data-wc-rules]' );
		expect( track.querySelector( '[data-wc-frequency-field]' ).parentElement.hidden ).toBe( true, 'music takes no frequency' );
		const odd = setup( { list: [ item( 5, 'music', { frequency: 'more', frequency_every: 3 } ) ] } );
		await startAt( odd.screen );
		const kept = rows( 'music' )[ 0 ].querySelector( '[data-wc-rules]' );
		expect( kept.querySelector( '[data-wc-frequency-field]' ).hidden ).toBe( true, 'a kind without a frequency never opens N' );
		expect( kept.elements.namedItem( 'frequency_every' ).disabled ).toBe( true );
	} );

	it( 'shows a file\'s lock open or closed, and moves a public one after the warning', async () => {
		const list = [ item( 1, 'image', { panels_only: true } ), item( 2, 'video', { panels_only: false } ), item( 3, 'page', { panels_only: null } ) ];
		const { screen, fetch } = setup( { list } );
		await startAt( screen );
		const [ locked, open, page ] = rows( 'screen' );
		const shown = ( row ) => [ row.querySelector( '[data-wc-protect]' ).hidden, row.querySelector( '[data-wc-release]' ).hidden ];
		expect( shown( locked ) ).toEqual( [ true, false ] );
		expect( shown( open ) ).toEqual( [ false, true ] );
		expect( shown( page ) ).toEqual( [ true, true ] );

		const ask = open.querySelector( '[data-wc-protect-ask]' );
		open.querySelector( '[data-wc-protect]' ).click();
		expect( ask.hidden ).toBe( false );
		expect( open.querySelector( '[data-wc-protect]' ).getAttribute( 'aria-expanded' ) ).toBe( 'true' );
		ask.querySelector( '[data-wc-protect-no]' ).click();
		expect( ask.hidden ).toBe( true );
		expect( fetch ).toHaveBeenCalledTimes( 1 );

		open.querySelector( '[data-wc-protect]' ).click();
		fetch.answers.push( () => ( { status: 200, body: { id: 102 } } ) );
		ask.querySelector( '[data-wc-protect-yes]' ).click();
		expect( ask.querySelector( '[data-wc-protect-yes]' ).disabled ).toBe( true );
		await flush();
		await flush();
		expect( fetch.mock.calls[ 1 ][ 0 ] ).toBe( CONFIG.rest + 'content/media/102/protect?_locale=user' );
		expect( fetch.mock.calls[ 1 ][ 1 ].method ).toBe( 'POST' );
		expect( q( '[data-wc-status]' ).textContent ).toBe( 'Now panels only.' );

		fetch.answers.push( () => ( { status: 409, body: { message: 'Exposed.' } } ) );
		await screen.protect( list[ 1 ] );
		expect( q( '[data-wc-error-text]' ).textContent ).toBe( 'Exposed.' );
	} );

	it( 'makes a panels-only file public again after its own warning (#1041)', async () => {
		const list = [ item( 1, 'image', { panels_only: true } ) ];
		const { screen, fetch } = setup( { list } );
		await startAt( screen );
		const [ locked ] = rows( 'screen' );
		const ask = locked.querySelector( '[data-wc-release-ask]' );
		locked.querySelector( '[data-wc-release]' ).click();
		expect( ask.hidden ).toBe( false );
		expect( locked.querySelector( '[data-wc-protect-ask]' ).hidden ).toBe( true );
		ask.querySelector( '[data-wc-release-no]' ).click();
		expect( ask.hidden ).toBe( true );
		expect( fetch ).toHaveBeenCalledTimes( 1 );

		locked.querySelector( '[data-wc-release]' ).click();
		fetch.answers.push( () => ( { status: 200, body: { id: 101 } } ) );
		ask.querySelector( '[data-wc-release-yes]' ).click();
		await flush();
		await flush();
		expect( fetch.mock.calls[ 1 ][ 0 ] ).toBe( CONFIG.rest + 'content/media/101/release?_locale=user' );
		expect( q( '[data-wc-status]' ).textContent ).toBe( 'Public again.' );
	} );

	it( 'is removed, keeping the file, and a refusal says why', async () => {
		const { screen, fetch } = setup();
		await startAt( screen );
		fetch.answers.push( () => ( { status: 204 } ) );
		rows( 'music' )[ 0 ].querySelector( '[data-wc-remove]' ).click();
		await flush();
		await flush();
		expect( fetch.mock.calls[ 1 ][ 0 ] ).toBe( CONFIG.rest + 'content/4?_locale=user' );
		expect( fetch.mock.calls[ 1 ][ 1 ].method ).toBe( 'DELETE' );
		expect( q( '[data-wc-status]' ).textContent ).toBe( 'Removed.' );

		fetch.answers.push( () => ( { status: 404, body: { message: 'The record no longer exists.' } } ) );
		await screen.remove( { id: 9 } );
		expect( q( '[data-wc-error-text]' ).textContent ).toBe( 'The record no longer exists.' );
	} );
} );

describe( 'pause (#1040)', () => {
	it( 'pauses and resumes an item with its state alone, and shows which it is', async () => {
		const { screen, fetch } = setup();
		await startAt( screen );
		const row = rows( 'music' )[ 0 ];
		expect( row.classList.contains( 'is-paused' ) ).toBe( false );
		expect( row.querySelector( '[data-wc-paused]' ).hidden ).toBe( true );
		expect( row.querySelector( '[data-wc-resume]' ).hidden ).toBe( true );
		fetch.answers.push( () => ( { status: 200, body: {} } ) );
		row.querySelector( '[data-wc-pause]' ).click();
		await flush();
		await flush();
		expect( fetch.mock.calls[ 1 ][ 0 ] ).toBe( CONFIG.rest + 'content/4?_locale=user' );
		expect( JSON.parse( fetch.mock.calls[ 1 ][ 1 ].body ) ).toEqual( { paused: true } );
		expect( q( '[data-wc-status]' ).textContent ).toBe( 'Paused.' );

		fetch.answers.push( () => ( { status: 200, body: {} } ) );
		await screen.pause( { id: 4 }, false );
		expect( JSON.parse( fetch.mock.calls[ fetch.mock.calls.length - 2 ][ 1 ].body ) ).toEqual( { paused: false } );
		expect( q( '[data-wc-status]' ).textContent ).toBe( 'Resumed.' );
	} );

	it( 'draws a paused item dimmed, with Resume in place of Pause', async () => {
		const { screen } = setup( { list: [ item( 4, 'music', { paused: true } ) ] } );
		await startAt( screen );
		const row = rows( 'music' )[ 0 ];
		expect( row.classList.contains( 'is-paused' ) ).toBe( true );
		expect( row.querySelector( '[data-wc-paused]' ).hidden ).toBe( false );
		expect( row.querySelector( '[data-wc-pause]' ).hidden ).toBe( true );
		expect( row.querySelector( '[data-wc-resume]' ).hidden ).toBe( false );
	} );
} );

describe( 'today (#1046)', () => {
	const shown = ( row ) => Array.from( row.querySelectorAll( '[data-wc-day]' ) ).filter( ( badge ) => ! badge.hidden ).map( ( badge ) => [ badge.getAttribute( 'data-wc-day' ), badge.textContent ] );

	it( 'says what holds each item today, and dims a row its dates hold', async () => {
		const list = [
			item( 1, 'image', { today: { state: 'soon', label: 'Scheduled: starts on 10/03' } } ),
			item( 2, 'image', { today: { state: 'ended', label: 'Ended on 28/02' } } ),
			item( 3, 'image', { today: { state: 'off', label: 'Not today: only Mon' } } ),
			item( 5, 'page', { today: { state: 'hours', label: 'Today from 14:00 to 16:00' } } ),
			item( 6, 'image', { today: { state: '', label: '' } } ),
		];
		const { screen } = setup( { list } );
		await startAt( screen );
		const [ soon, ended, off, hours, plays ] = rows( 'screen' );
		expect( shown( soon ) ).toEqual( [ [ 'soon', 'Scheduled: starts on 10/03' ] ] );
		expect( shown( ended ) ).toEqual( [ [ 'ended', 'Ended on 28/02' ] ] );
		expect( shown( off ) ).toEqual( [ [ 'off', 'Not today: only Mon' ] ] );
		expect( shown( hours ) ).toEqual( [ [ 'hours', 'Today from 14:00 to 16:00' ] ] );
		expect( shown( plays ) ).toEqual( [] );
		expect( [ soon, ended, off, hours, plays ].map( ( row ) => [ 'is-soon', 'is-ended', 'is-off' ].filter( ( name ) => row.classList.contains( name ) ) ) )
			.toEqual( [ [ 'is-soon' ], [ 'is-ended' ], [ 'is-off' ], [], [] ] );
	} );

	it( 'shows only Paused on a paused item, whatever its dates', async () => {
		const { screen } = setup( { list: [ item( 1, 'image', { paused: true, today: { state: 'soon', label: 'Scheduled: starts on 10/03' } } ), item( 2, 'image' ) ] } );
		await startAt( screen );
		const [ paused, plain ] = rows( 'screen' );
		expect( shown( paused ) ).toEqual( [] );
		expect( paused.classList.contains( 'is-soon' ) ).toBe( false );
		expect( paused.querySelector( '[data-wc-paused]' ).hidden ).toBe( false );
		expect( shown( plain ) ).toEqual( [], 'An item the list sends without a state shows none.' );
	} );
} );

describe( 'posts', () => {
	const POSTS = [
		item( 1, 'post', { attachment_id: null, post_id: null, post_count: 3, post_offset: 2, post_days: 30, post_categories: '9', post_show: 5, title: 'The latest 3 posts', bytes: 0, seconds: 15 } ),
		item( 2, 'post', { attachment_id: null, post_id: 42, post_count: 0, post_categories: '', post_show: 1, title: 'Spring fair', bytes: 0, seconds: 15 } ),
	];

	it( 'adds the latest posts of the categories ticked, with what the card shows', async () => {
		const { screen, fetch } = setup();
		await startAt( screen );
		q( '[data-wc-draft="latest"]' ).click();
		const form = q( '[data-wc-drafts] [data-wc-draft-form]' );
		expect( form.querySelector( 'div[data-wc-source="one"]' ).hidden ).toBe( true );
		expect( form.querySelector( '[data-wc-post-select]' ).disabled ).toBe( true );
		expect( document.activeElement ).toBe( form.elements.namedItem( 'post_count' ) );
		form.elements.namedItem( 'post_count' ).value = '5';
		form.elements.namedItem( 'post_offset' ).value = '3';
		form.elements.namedItem( 'post_days' ).value = '14';
		form.querySelector( '[name="post_categories"][value="9"]' ).checked = true;
		form.querySelector( '[name="post_show"][value="2"]' ).checked = true;
		fetch.answers.push( () => ( { status: 201, body: {} } ) );
		form.dispatchEvent( new Event( 'submit', { cancelable: true } ) );
		await flush();
		await flush();
		expect( fetch.mock.calls[ 1 ][ 0 ] ).toBe( CONFIG.rest + 'content?location_id=1&_locale=user' );
		expect( fetch.body( 1 ) ).toEqual( { kind: 'post', post_show: 3, post_count: 5, post_offset: 3, post_days: 14, post_categories: [ 9 ] } );
		expect( q( '[data-wc-status]' ).textContent ).toBe( 'Saved.' );
		expect( q( '[data-wc-drafts]' ).children.length ).toBe( 0 );
	} );
	it( 'finds one post by a search, and adds it without a count', async () => {
		vi.useFakeTimers();
		try {
			const { screen, fetch } = setup();
			await startAt( screen );
			fetch.answers.push( ( url ) => ( { status: 200, body: url.endsWith( 'search=&_locale=user' ) ? [ { id: 42, title: 'Spring &amp; fair' }, { id: 43, title: 'About' } ] : [] } ) );
			const form = screen.draft( 'one' );
			await vi.advanceTimersByTimeAsync( 0 );
			expect( fetch.mock.calls[ 1 ][ 0 ] ).toBe( CONFIG.search + '?type=post&subtype=post,page&per_page=20&search=&_locale=user' );
			expect( fetch.mock.calls[ 1 ][ 1 ].headers[ 'X-WP-Nonce' ] ).toBe( 'fake-nonce' );
			const select = form.querySelector( '[data-wc-post-select]' );
			expect( Array.from( select.options ).map( ( o ) => [ o.value, o.textContent ] ) ).toEqual( [ [ '42', 'Spring & fair' ], [ '43', 'About' ] ] );
			expect( form.querySelector( 'div[data-wc-source="latest"]' ).hidden ).toBe( true );
			expect( form.querySelector( 'p[data-wc-source="one"]' ).hidden ).toBe( false );
			expect( form.elements.namedItem( 'post_count' ).disabled ).toBe( true );
			expect( document.activeElement ).toBe( form.querySelector( '[data-wc-post-search]' ) );

			// Typing waits for a pause, and an empty answer says so.
			const box = form.querySelector( '[data-wc-post-search]' );
			box.value = 'fa';
			box.dispatchEvent( new Event( 'input' ) );
			box.value = 'zzz';
			box.dispatchEvent( new Event( 'input' ) );
			fetch.answers.push( () => ( { status: 200, body: [] } ) );
			await vi.advanceTimersByTimeAsync( 300 );
			expect( fetch ).toHaveBeenCalledTimes( 3 );
			expect( fetch.mock.calls[ 2 ][ 0 ] ).toContain( '&search=zzz' );
			expect( select.options.length ).toBe( 0 );
			expect( form.querySelector( '[data-wc-post-none]' ).hidden ).toBe( false );

			// A refused search says why.
			fetch.answers.push( () => ( { status: 403, body: { message: 'Sorry, you are not allowed.' } } ) );
			await screen.search( form, 'x' );
			expect( q( '[data-wc-error-text]' ).textContent ).toBe( 'Sorry, you are not allowed.' );

			const option = document.createElement( 'option' );
			option.value = '42';
			select.appendChild( option );
			fetch.answers.push( () => ( { status: 400, body: { message: 'The value of post_id is not valid.', data: { column: 'post_id' } } } ) );
			await screen.submitDraft( form );
			expect( fetch.body( 4 ) ).toEqual( { kind: 'post', post_show: 1, post_id: 42 } );
			expect( select.getAttribute( 'aria-invalid' ) ).toBe( 'true' );
			expect( q( '[data-wc-drafts]' ).contains( form ) ).toBe( true );
		} finally {
			vi.useRealTimers();
		}
	} );
	it( 'edits the latest posts\' count, categories and card, and only the card of a fixed post', async () => {
		const { screen, fetch } = setup( { list: POSTS } );
		await startAt( screen );
		const [ latest, fixed ] = rows( 'screen' );
		expect( latest.querySelector( '[data-wc-kind="post"]' ).hidden ).toBe( false );
		const form = latest.querySelector( '[data-wc-rules]' );
		expect( form.elements.namedItem( 'post_count' ).value ).toBe( '3' );
		expect( form.elements.namedItem( 'post_offset' ).value ).toBe( '2' );
		expect( form.elements.namedItem( 'post_days' ).value ).toBe( '30' );
		expect( form.querySelector( '[name="post_categories"][value="9"]' ).checked ).toBe( true );
		expect( form.querySelector( '[name="post_categories"][value="3"]' ).checked ).toBe( false );
		expect( Array.from( form.querySelectorAll( '[name="post_show"]' ) ).map( ( b ) => b.checked ) ).toEqual( [ true, false, true ] );
		expect( form.querySelector( '[data-wc-can="timed"]' ).hidden ).toBe( false );

		form.querySelector( '[name="post_categories"][value="9"]' ).checked = false;
		form.elements.namedItem( 'post_count' ).value = '10';
		form.elements.namedItem( 'post_offset' ).value = '4';
		form.elements.namedItem( 'post_days' ).value = '0';
		fetch.answers.push( () => ( { status: 200, body: {} } ) );
		form.dispatchEvent( new Event( 'submit', { cancelable: true } ) );
		await flush();
		expect( fetch.body( 1 ) ).toMatchObject( { post_show: 5, post_count: 10, post_offset: 4, post_days: 0, post_categories: [], duration: '' } );

		const own = fixed.querySelector( '[data-wc-rules]' );
		own.querySelectorAll( '[data-wc-latest]' ).forEach( ( el ) => expect( el.hidden ).toBe( true ) );
		expect( own.elements.namedItem( 'post_count' ).disabled ).toBe( true );
		expect( own.elements.namedItem( 'post_offset' ).disabled ).toBe( true );
		expect( own.elements.namedItem( 'post_days' ).disabled ).toBe( true );
		const body = rules( own, 'post' );
		expect( body.post_show ).toBe( 1 );
		expect( 'post_count' in body ).toBe( false );
		expect( 'post_offset' in body ).toBe( false );
		expect( 'post_days' in body ).toBe( false );
	} );
} );

describe( 'wiring', () => {
	afterEach( () => {
		delete window.waitcastContent;
		delete window.wp;
		delete window.WaitCast;
	} );

	it( 'boots on the page from waitcastContent', async () => {
		// The kind editors (#762) load ahead of it on the page.
		window.WaitCast = { contentKinds: require( '../../assets/js/admin-content-kinds.js' ) };
		window.waitcastContent = { rest: CONFIG.rest, nonce: 'fake-nonce', locations: [] };
		window.wp = { media: fakeMedia( [] ) };
		// Run under its real name, without module, as the browser loads it.
		runInThisContext( readFileSync( path, 'utf8' ), { filename: path } );
		await flush();
		expect( q( '[data-wc-none]' ).hidden ).toBe( false );
		delete window.wp;
		document.body.innerHTML = MARKUP;
		runInThisContext( readFileSync( path, 'utf8' ), { filename: path } );
		await flush();
		expect( q( '[data-wc-none]' ).hidden ).toBe( false );
	} );
} );

describe( 'a link card', () => {
	const LINK = item( 6, 'link', { attachment_id: null, url: 'https://forms.test/s', caption_title: 'Survey', caption_text: 'One minute.', title: 'Survey', bytes: 0, seconds: 15, card: false } );

	it( 'adds a new link card with its address, title and text, and marks the field a refusal names', async () => {
		const { screen, fetch } = setup( { list: [] } );
		await startAt( screen );
		q( '[data-wc-draft="link"]' ).click();
		const form = q( '[data-wc-drafts] [data-wc-draft-form]' );
		expect( form.elements.namedItem( 'kind' ).value ).toBe( 'link' );
		expect( document.activeElement ).toBe( form.elements.namedItem( 'url' ) );
		form.elements.namedItem( 'url' ).value = ' https://forms.test/s ';
		form.elements.namedItem( 'caption_title' ).value = ' Survey ';
		form.elements.namedItem( 'caption_text' ).value = 'One minute.';
		fetch.answers.push( () => ( { status: 400, body: { message: 'The value of caption_title is not valid.', data: { column: 'caption_title' } } } ) );
		await screen.submitDraft( form );
		expect( fetch.body( 1 ) ).toEqual( { kind: 'link', url: 'https://forms.test/s', caption_title: 'Survey', caption_text: 'One minute.' } );
		expect( form.elements.namedItem( 'caption_title' ).getAttribute( 'aria-invalid' ) ).toBe( 'true' );
		expect( q( '[data-wc-drafts]' ).contains( form ) ).toBe( true );

		fetch.answers.push( () => ( { status: 201, body: {} } ) );
		await screen.submitDraft( form );
		expect( q( '[data-wc-drafts]' ).children.length ).toBe( 0 );
		expect( q( '[data-wc-status]' ).textContent ).toBe( 'Saved.' );
	} );

	it( 'edits its address, title, text and picture under their own names, with no capture', async () => {
		const list = [ item( 1, 'image' ), LINK ];
		const { screen, fetch } = setup( { list } );
		await startAt( screen );
		const row = rows( 'screen' )[ 1 ];
		expect( row.querySelector( '[data-wc-kind="link"]' ).hidden ).toBe( false );
		expect( row.querySelector( '[data-wc-title]' ).textContent ).toBe( 'Survey' );
		const form = row.querySelector( '[data-wc-rules]' );
		expect( form.elements.namedItem( 'link_url' ).value ).toBe( 'https://forms.test/s' );
		expect( form.elements.namedItem( 'link_title' ).value ).toBe( 'Survey' );
		expect( form.elements.namedItem( 'link_text' ).value ).toBe( 'One minute.' );
		expect( form.elements.namedItem( 'caption_title' ).disabled ).toBe( true, 'an image\'s text is not its' );
		expect( form.querySelector( '[data-wc-picture]' ).hidden ).toBe( false );
		expect( form.querySelector( '[data-wc-picture-label="link"]' ).hidden ).toBe( false );
		expect( form.querySelector( '[data-wc-picture-label="page"]' ).hidden ).toBe( true );
		expect( form.querySelector( '[data-wc-picture-capture]' ).hidden ).toBe( true );

		form.elements.namedItem( 'link_title' ).value = 'Tell us';
		form.elements.namedItem( 'duration' ).value = '20';
		fetch.answers.push( () => ( { status: 400, body: { message: 'The value of url is not valid.', data: { column: 'url' } } } ) );
		await screen.save( LINK, form );
		expect( fetch.body( 1 ) ).toMatchObject( { url: 'https://forms.test/s', caption_title: 'Tell us', caption_text: 'One minute.', card_image: 0, duration: 20 } );
		expect( 'reload' in fetch.body( 1 ) ).toBe( false );
		expect( form.elements.namedItem( 'link_url' ).getAttribute( 'aria-invalid' ) ).toBe( 'true' );

		expect( rows( 'screen' )[ 0 ].querySelector( '[data-wc-picture]' ).hidden ).toBe( true, 'an image has no card' );
	} );

	it( 'shows a chosen picture and removes it', async () => {
		const linked = Object.assign( {}, LINK, { card_image: 55, card_image_url: 'https://site.test/a-300.jpg' } );
		const { screen } = setup( { list: [ linked ] } );
		await startAt( screen );
		const form = rows( 'screen' )[ 0 ].querySelector( '[data-wc-rules]' );
		expect( form.querySelector( '[data-wc-picture-preview]' ).hidden ).toBe( false );
		expect( form.querySelector( '[data-wc-picture-label="link"]' ).hidden ).toBe( true );
		expect( rules( form, 'link' ).card_image ).toBe( 55 );
		form.querySelector( '[data-wc-picture-reset]' ).click();
		expect( form.querySelector( '[data-wc-picture-label="link"]' ).hidden ).toBe( false );
		expect( rules( form, 'link' ).card_image ).toBe( 0 );
	} );
} );

describe( 'an online video (#652)', () => {
	const STREAM = item( 7, 'stream', { attachment_id: null, url: 'https://youtu.be/abcdefghijk', stream_end: 'time', video_sound: 1, title: 'https://youtu.be/abcdefghijk', bytes: 0, seconds: 300, card: false } );

	it( 'adds one with its address alone, and keeps it open when the address is refused', async () => {
		const { screen, fetch } = setup( { list: [] } );
		await startAt( screen );
		q( '[data-wc-draft="stream"]' ).click();
		const form = q( '[data-wc-drafts] [data-wc-draft-form]' );
		expect( form.elements.namedItem( 'kind' ).value ).toBe( 'stream' );
		form.elements.namedItem( 'url' ).value = ' https://youtu.be/abcdefghijk ';
		fetch.answers.push( () => ( { status: 400, body: { message: 'Not a video.', data: { column: 'url' } } } ) );
		await screen.submitDraft( form );
		expect( fetch.body( 1 ) ).toEqual( { kind: 'stream', url: 'https://youtu.be/abcdefghijk' } );
		expect( form.elements.namedItem( 'url' ).getAttribute( 'aria-invalid' ) ).toBe( 'true' );
		expect( q( '[data-wc-drafts]' ).contains( form ) ).toBe( true );
	} );

	it( 'edits its address, how it ends and its sound under its own names, with its own sound note', async () => {
		const { screen, fetch } = setup( { list: [ STREAM, item( 2, 'video' ) ] } );
		await startAt( screen );
		const [ row, video ] = rows( 'screen' );
		expect( row.querySelector( '[data-wc-kind="stream"]' ).hidden ).toBe( false );
		const form = row.querySelector( '[data-wc-rules]' );
		expect( form.elements.namedItem( 'stream_url' ).value ).toBe( 'https://youtu.be/abcdefghijk' );
		expect( form.querySelector( 'input[name="stream_end"][value="time"]' ).checked ).toBe( true );
		expect( rules( form, 'stream' ).stream_end ).toBe( 'time' );
		expect( form.elements.namedItem( 'video_sound' ).checked ).toBe( true );
		expect( form.elements.namedItem( 'video_sound' ).disabled ).toBe( false );
		expect( form.querySelector( 'p[data-wc-for="stream"]' ).hidden ).toBe( false );
		expect( form.querySelector( 'p[data-wc-for="video"]' ).hidden ).toBe( true );
		expect( form.elements.namedItem( 'duration' ).disabled ).toBe( false );
		expect( form.querySelector( '[data-wc-stream-address]' ).hidden ).toBe( true );
		const other = video.querySelector( '[data-wc-rules]' );
		expect( other.elements.namedItem( 'stream_url' ).disabled ).toBe( true, 'a library video has no address' );
		expect( other.querySelector( 'p[data-wc-for="stream"]' ).hidden ).toBe( true );

		form.elements.namedItem( 'stream_url' ).value = ' https://vimeo.com/76979871 ';
		form.querySelector( 'input[name="stream_end"][value="video"]' ).checked = true;
		form.elements.namedItem( 'video_sound' ).checked = false;
		fetch.answers.push( () => ( { status: 200, body: {} } ) );
		await screen.save( STREAM, form );
		expect( fetch.body( 1 ) ).toMatchObject( { url: 'https://vimeo.com/76979871', stream_end: 'video', video_sound: 0 } );
		expect( 'image_fit' in fetch.body( 1 ) ).toBe( false, 'nothing of a library video' );
	} );

	it( 'ends with the video when nothing is chosen, and fills that for an item without the column', async () => {
		const { screen } = setup( { list: [ item( 7, 'stream', { attachment_id: null, url: 'https://youtu.be/abcdefghijk', bytes: 0, card: false } ) ] } );
		await startAt( screen );
		const form = rows( 'screen' )[ 0 ].querySelector( '[data-wc-rules]' );
		expect( form.querySelector( 'input[name="stream_end"][value="video"]' ).checked ).toBe( true );
		form.querySelectorAll( 'input[name="stream_end"]' ).forEach( ( radio ) => {
			radio.checked = false;
		} );
		expect( rules( form, 'stream' ).stream_end ).toBe( 'video' );
		expect( rules( document.createElement( 'form' ), 'stream' ).video_sound ).toBe( 0 );
	} );

	it( 'offers what a playlist plays each turn for a playlist address only (#732)', async () => {
		const LIST = 'https://www.youtube.com/playlist?list=PLabcdefghij12';
		const { screen, fetch } = setup( { list: [ item( 7, 'stream', { attachment_id: null, url: LIST, stream_turn: 'one', bytes: 0, card: false } ), STREAM ] } );
		await startAt( screen );
		const [ playlist, single ] = rows( 'screen' );
		const form = playlist.querySelector( '[data-wc-rules]' );
		const box = form.querySelector( '[data-wc-stream-turn]' );
		expect( box.hidden ).toBe( false );
		expect( form.querySelector( 'input[name="stream_turn"][value="one"]' ).checked ).toBe( true );
		expect( rules( form, 'stream' ).stream_turn ).toBe( 'one' );
		expect( single.querySelector( '[data-wc-stream-turn]' ).hidden ).toBe( true, 'A single video has no turns.' );
		// A Mix or a video address hides it and saves the whole playlist.
		const address = form.elements.namedItem( 'stream_url' );
		address.value = 'https://www.youtube.com/watch?v=abcdefghijk&list=RDabcdefghijk';
		address.dispatchEvent( new Event( 'input' ) );
		expect( box.hidden ).toBe( true );
		expect( rules( form, 'stream' ).stream_turn ).toBe( 'whole' );
		address.value = 'https://m.youtube.com/watch?v=abcdefghijk&list=PLabcdefghij12';
		address.dispatchEvent( new Event( 'input' ) );
		expect( box.hidden ).toBe( false );
		fetch.answers.push( () => ( { status: 200, body: {} } ) );
		await screen.save( item( 7, 'stream', { url: LIST } ), form );
		expect( fetch.body( 1 ) ).toMatchObject( { stream_turn: 'one' } );
	} );

	it( 'warns on a web page that holds a video\'s address, and on no other page', async () => {
		const page = ( id, url, address ) => item( id, 'page', { attachment_id: null, url, title: url, bytes: 0, card: false, stream_address: address } );
		const { screen } = setup( { list: [ page( 1, 'https://vimeo.com/76979871', true ), page( 2, 'https://example.test/', false ) ] } );
		await startAt( screen );
		const [ video, plain ] = rows( 'screen' );
		expect( video.querySelector( '[data-wc-stream-address]' ).hidden ).toBe( false );
		expect( plain.querySelector( '[data-wc-stream-address]' ).hidden ).toBe( true );
	} );
} );

describe( 'today\'s figures (#186)', () => {
	const FIGURES = item( 8, 'figures', { attachment_id: null, url: '', caption_title: 'Our day', title: 'Our day', bytes: 0, seconds: 15, card: false } );

	it( 'adds them with an optional title', async () => {
		const { screen, fetch } = setup( { list: [] } );
		await startAt( screen );
		q( '[data-wc-draft="figures"]' ).click();
		const form = q( '[data-wc-drafts] [data-wc-draft-form]' );
		expect( form.elements.namedItem( 'kind' ).value ).toBe( 'figures' );
		form.elements.namedItem( 'caption_title' ).value = ' Our day ';
		fetch.answers.push( () => ( { status: 201, body: {} } ) );
		await screen.submitDraft( form );
		expect( fetch.body( 1 ) ).toEqual( { kind: 'figures', caption_title: 'Our day' } );
		expect( q( '[data-wc-drafts]' ).children.length ).toBe( 0 );
	} );

	it( 'edits the title under its own name and the duration, and marks a refused title', async () => {
		const { screen, fetch } = setup( { list: [ item( 1, 'image' ), FIGURES ] } );
		await startAt( screen );
		const row = rows( 'screen' )[ 1 ];
		expect( row.querySelector( '[data-wc-kind="figures"]' ).hidden ).toBe( false );
		const form = row.querySelector( '[data-wc-rules]' );
		expect( form.elements.namedItem( 'figures_title' ).value ).toBe( 'Our day' );
		expect( form.elements.namedItem( 'caption_title' ).disabled ).toBe( true );
		expect( form.elements.namedItem( 'link_title' ).disabled ).toBe( true );
		expect( form.querySelector( '[data-wc-picture]' ).hidden ).toBe( true );

		form.elements.namedItem( 'figures_title' ).value = 'Today';
		form.elements.namedItem( 'duration' ).value = '20';
		fetch.answers.push( () => ( { status: 400, body: { message: 'The value of caption_title is not valid.', data: { column: 'caption_title' } } } ) );
		await screen.save( FIGURES, form );
		expect( fetch.body( 1 ) ).toMatchObject( { caption_title: 'Today', duration: 20 } );
		expect( 'url' in fetch.body( 1 ) ).toBe( false );
		expect( form.elements.namedItem( 'figures_title' ).getAttribute( 'aria-invalid' ) ).toBe( 'true' );
	} );
} );

describe( 'a countdown (#196)', () => {
	const COUNTDOWN = item( 9, 'countdown', { attachment_id: null, url: '', caption_title: 'Enrolment', caption_text: 'Bring your documents.', countdown_at: '2027-02-01 08:00:00', countdown_show: 'dhm', title: 'Enrolment', bytes: 0, seconds: 15, card: false } );

	it( 'adds one with its title, moment, choice and text', async () => {
		const { screen, fetch } = setup( { list: [] } );
		await startAt( screen );
		q( '[data-wc-draft="countdown"]' ).click();
		const form = q( '[data-wc-drafts] [data-wc-draft-form]' );
		form.elements.namedItem( 'caption_title' ).value = ' Enrolment ';
		form.elements.namedItem( 'countdown_at' ).value = '2027-02-01T08:00';
		form.elements.namedItem( 'countdown_show' ).value = 'hms';
		fetch.answers.push( () => ( { status: 201, body: {} } ) );
		await screen.submitDraft( form );
		expect( fetch.body( 1 ) ).toEqual( { kind: 'countdown', caption_title: 'Enrolment', caption_text: '', countdown_at: '2027-02-01T08:00', countdown_show: 'hms' } );
		expect( q( '[data-wc-drafts]' ).children.length ).toBe( 0 );
	} );

	it( 'edits its fields under their own names and marks a refused moment', async () => {
		const { screen, fetch } = setup( { list: [ item( 1, 'image' ), COUNTDOWN ] } );
		await startAt( screen );
		const row = rows( 'screen' )[ 1 ];
		expect( row.querySelector( '[data-wc-kind="countdown"]' ).hidden ).toBe( false );
		const form = row.querySelector( '[data-wc-rules]' );
		expect( form.elements.namedItem( 'countdown_caption_title' ).value ).toBe( 'Enrolment' );
		expect( form.elements.namedItem( 'countdown_caption_text' ).value ).toBe( 'Bring your documents.' );
		expect( form.elements.namedItem( 'countdown_at' ).value ).toBe( '2027-02-01T08:00' );
		expect( form.elements.namedItem( 'countdown_show' ).value ).toBe( 'dhm' );
		expect( form.querySelector( '[data-wc-picture]' ).hidden ).toBe( false, 'a countdown takes a background' );
		expect( form.querySelector( '[data-wc-picture-label="countdown"]' ).hidden ).toBe( false );
		expect( form.querySelector( '[data-wc-picture-capture]' ).hidden ).toBe( true, 'nothing to capture' );
		expect( form.elements.namedItem( 'caption_title' ).disabled ).toBe( true, 'an image\'s text is not its' );
		expect( form.elements.namedItem( 'figures_title' ).disabled ).toBe( true );

		form.elements.namedItem( 'countdown_caption_title' ).value = 'Enrolment opens';
		form.elements.namedItem( 'duration' ).value = '20';
		fetch.answers.push( () => ( { status: 400, body: { message: 'The value of countdown_at is not valid.', data: { column: 'countdown_at' } } } ) );
		await screen.save( COUNTDOWN, form );
		expect( fetch.body( 1 ) ).toMatchObject( { caption_title: 'Enrolment opens', caption_text: 'Bring your documents.', countdown_at: '2027-02-01T08:00', countdown_show: 'dhm', duration: 20, card_image: 0 } );
		expect( 'url' in fetch.body( 1 ) ).toBe( false );
		expect( form.elements.namedItem( 'countdown_at' ).getAttribute( 'aria-invalid' ) ).toBe( 'true' );

		fetch.answers.push( () => ( { status: 400, body: { message: 'The value of caption_title is not valid.', data: { column: 'caption_title' } } } ) );
		await screen.save( COUNTDOWN, form );
		expect( form.elements.namedItem( 'countdown_caption_title' ).getAttribute( 'aria-invalid' ) ).toBe( 'true' );
	} );
} );

describe( 'a text-only item (#475)', () => {
	const TEXT = item( 11, 'text', { attachment_id: null, url: '', caption_title: 'Closed on Friday', caption_text: 'Reopens on Monday.', title: 'Closed on Friday', bytes: 0, seconds: 15, card: false } );

	it( 'adds one with its title and text', async () => {
		const { screen, fetch } = setup( { list: [] } );
		await startAt( screen );
		q( '[data-wc-draft="text"]' ).click();
		const form = q( '[data-wc-drafts] [data-wc-draft-form]' );
		form.elements.namedItem( 'caption_title' ).value = ' Closed on Friday ';
		form.elements.namedItem( 'caption_text' ).value = 'Reopens on Monday.';
		fetch.answers.push( () => ( { status: 201, body: {} } ) );
		await screen.submitDraft( form );
		expect( fetch.body( 1 ) ).toEqual( { kind: 'text', caption_title: 'Closed on Friday', caption_text: 'Reopens on Monday.' } );
		expect( q( '[data-wc-drafts]' ).children.length ).toBe( 0 );
	} );

	it( 'edits its fields under their own names and marks a refused title', async () => {
		const { screen, fetch } = setup( { list: [ item( 1, 'image' ), TEXT ] } );
		await startAt( screen );
		const row = rows( 'screen' )[ 1 ];
		expect( row.querySelector( '[data-wc-kind="text"]' ).hidden ).toBe( false );
		const form = row.querySelector( '[data-wc-rules]' );
		expect( form.elements.namedItem( 'text_title' ).value ).toBe( 'Closed on Friday' );
		expect( form.elements.namedItem( 'text_text' ).value ).toBe( 'Reopens on Monday.' );
		expect( form.elements.namedItem( 'caption_title' ).disabled ).toBe( true, 'an image\'s text is not its' );
		expect( form.elements.namedItem( 'countdown_caption_title' ).disabled ).toBe( true );
		expect( form.elements.namedItem( 'duration' ).disabled ).toBe( false );

		form.elements.namedItem( 'text_text' ).value = 'Reopens on Tuesday.';
		form.elements.namedItem( 'duration' ).value = '20';
		fetch.answers.push( () => ( { status: 400, body: { message: 'The value of caption_title is not valid.', data: { column: 'caption_title' } } } ) );
		await screen.save( TEXT, form );
		expect( fetch.body( 1 ) ).toMatchObject( { caption_title: 'Closed on Friday', caption_text: 'Reopens on Tuesday.', duration: 20 } );
		expect( 'url' in fetch.body( 1 ) ).toBe( false );
		expect( 'card_image' in fetch.body( 1 ) ).toBe( false );
		expect( form.elements.namedItem( 'text_title' ).getAttribute( 'aria-invalid' ) ).toBe( 'true' );
	} );
} );

describe( 'a PDF (#650)', () => {
	const PAGES = [ '/p1.jpg', '/p2.jpg', '/p3.jpg' ];
	const PDF = item( 12, 'pdf', { duration: 12, seconds: 36, image_fit: 'cover', pages: PAGES, title: 'Menu.pdf', bytes: 2000 } );

	it( 'shows each page, its count and how long the whole PDF plays', async () => {
		const { screen } = setup( { list: [ item( 1, 'image' ), PDF ] } );
		await startAt( screen );
		const row = rows( 'screen' )[ 1 ];
		expect( row.querySelector( '[data-wc-kind="pdf"]' ).hidden ).toBe( false );
		expect( row.querySelector( '[data-wc-seconds]' ).textContent ).toBe( '36 s' );
		const form = row.querySelector( '[data-wc-rules]' );
		expect( form.querySelector( '[data-wc-pdf]' ).hidden ).toBe( false );
		const pictures = form.querySelectorAll( '[data-wc-pages] img' );
		expect( Array.from( pictures, ( img ) => img.getAttribute( 'src' ) ) ).toEqual( PAGES );
		expect( Array.from( pictures, ( img ) => img.alt ) ).toEqual( [ 'Page 1', 'Page 2', 'Page 3' ] );
		expect( Array.from( form.querySelectorAll( '[data-wc-pages] span' ), ( span ) => span.textContent ) ).toEqual( [ '1', '2', '3' ] );
		expect( form.querySelector( '[data-wc-pages-count]' ).textContent ).toBe( 'Pages converted to images: 3' );
		expect( form.querySelector( '[data-wc-pages-none]' ).hidden ).toBe( true );
		expect( form.querySelector( '[data-wc-pages-total]' ).textContent ).toBe( 'The whole PDF stays 36 seconds.' );
		expect( form.elements.namedItem( 'pdf_fit' ).value ).toBe( 'cover' );
		expect( form.querySelector( 'input[name="image_fit"]' ).disabled ).toBe( true, 'an image\'s fit is not its' );

		const duration = form.elements.namedItem( 'duration' );
		duration.value = '5';
		duration.dispatchEvent( new window.Event( 'input' ) );
		expect( form.querySelector( '[data-wc-pages-total]' ).textContent ).toBe( 'The whole PDF stays 15 seconds.' );
		duration.value = '';
		duration.dispatchEvent( new window.Event( 'input' ) );
		expect( form.querySelector( '[data-wc-pages-total]' ).textContent ).toBe( 'The whole PDF stays 36 seconds.', 'an empty field plays what the site says' );
	} );

	it( 'saves its fit as the item\'s and nothing of an image\'s', async () => {
		const { screen, fetch } = setup( { list: [ PDF ] } );
		await startAt( screen );
		const form = rows( 'screen' )[ 0 ].querySelector( '[data-wc-rules]' );
		form.elements.namedItem( 'pdf_fit' ).value = 'contain';
		fetch.answers.push( () => ( { status: 200, body: PDF } ) );
		await screen.save( PDF, form );
		expect( fetch.body( 1 ) ).toMatchObject( { image_fit: 'contain', duration: 12 } );
		expect( 'caption_title' in fetch.body( 1 ) ).toBe( false );
		form.elements.namedItem( 'pdf_fit' ).value = 'cover';
		fetch.answers.push( () => ( { status: 200, body: PDF } ) );
		await screen.save( PDF, form );
		const posted = fetch.mock.calls.map( ( call, index ) => index ).filter( ( index ) => fetch.mock.calls[ index ][ 1 ].body );
		expect( posted.length ).toBe( 2 );
		expect( fetch.body( posted[ 1 ] ) ).toMatchObject( { image_fit: 'cover' } );
	} );


	it( 'says when no page is converted yet', async () => {
		const bare = item( 13, 'pdf', { pages: [], seconds: 10 } );
		const { screen } = setup( { list: [ bare ] } );
		await startAt( screen );
		const form = rows( 'screen' )[ 0 ].querySelector( '[data-wc-rules]' );
		expect( form.querySelector( '[data-wc-pages-none]' ).hidden ).toBe( false );
		expect( form.querySelector( '[data-wc-pages]' ).hidden ).toBe( true );
		expect( form.querySelector( '[data-wc-pages-count]' ).hidden ).toBe( true );
		expect( form.querySelector( '[data-wc-pages-total]' ).hidden ).toBe( true );
		expect( form.elements.namedItem( 'pdf_fit' ).value ).toBe( 'contain' );
	} );
} );

describe( 'an agenda (#477)', () => {
	const AGENDA_ITEM = item( 12, 'agenda', { attachment_id: null, url: '', caption_title: 'This week', title: 'This week', bytes: 0, seconds: 15, card: false, agenda_schedules: '3', agenda_spaces: '32', agenda_audiences: '8', agenda_days: 3, agenda_count: 4, agenda_show: 2 } );

	it( 'adds one with its filters, the spaces following the calendars ticked', async () => {
		const { screen, fetch } = setup( { list: [] } );
		await startAt( screen );
		q( '[data-wc-draft="agenda"]' ).click();
		const form = q( '[data-wc-drafts] [data-wc-draft-form]' );
		const box = form.querySelector( '[data-wc-agenda-spaces]' );
		expect( box.hidden ).toBe( true, 'no calendar ticked, no space offered' );

		const calendar = form.querySelector( 'input[name="agenda_schedules"][value="3"]' );
		calendar.checked = true;
		calendar.dispatchEvent( new Event( 'change' ) );
		expect( box.hidden ).toBe( false );
		const space = ( id ) => form.querySelector( 'input[name="agenda_spaces"][value="' + id + '"]' );
		expect( [ space( 31 ).closest( 'label' ).hidden, space( 41 ).closest( 'label' ).hidden ] ).toEqual( [ false, true ] );
		expect( space( 41 ).disabled ).toBe( true );
		space( 32 ).checked = true;
		space( 41 ).checked = true;

		form.elements.namedItem( 'caption_title' ).value = ' This week ';
		form.elements.namedItem( 'agenda_days' ).value = '3';
		form.querySelector( 'input[name="agenda_audiences"][value="8"]' ).checked = true;
		form.querySelector( 'input[name="agenda_show"][value="1"]' ).checked = false;
		fetch.answers.push( () => ( { status: 201, body: {} } ) );
		await screen.submitDraft( form );
		expect( fetch.body( 1 ) ).toEqual( { kind: 'agenda', caption_title: 'This week', agenda_schedules: '3', agenda_spaces: '32', agenda_audiences: '8', agenda_days: 3, agenda_count: 5, agenda_show: 2 } );
	} );

	it( 'unticks a space whose calendar is unticked', async () => {
		const { screen } = setup( { list: [] } );
		await startAt( screen );
		q( '[data-wc-draft="agenda"]' ).click();
		const form = q( '[data-wc-drafts] [data-wc-draft-form]' );
		const calendar = form.querySelector( 'input[name="agenda_schedules"][value="3"]' );
		calendar.checked = true;
		calendar.dispatchEvent( new Event( 'change' ) );
		form.querySelector( 'input[name="agenda_spaces"][value="31"]' ).checked = true;
		calendar.checked = false;
		calendar.dispatchEvent( new Event( 'change' ) );
		expect( form.querySelector( 'input[name="agenda_spaces"][value="31"]' ).checked ).toBe( false );
		expect( form.querySelector( '[data-wc-agenda-spaces]' ).hidden ).toBe( true );
	} );

	it( 'fills its rules from the item and saves them under the item\'s columns', async () => {
		const { screen, fetch } = setup( { list: [ item( 1, 'image' ), AGENDA_ITEM ] } );
		await startAt( screen );
		const row = rows( 'screen' )[ 1 ];
		expect( row.querySelector( '[data-wc-kind="agenda"]' ).hidden ).toBe( false );
		const form = row.querySelector( '[data-wc-rules]' );
		const named = ( name, value ) => form.querySelector( 'input[name="' + name + '"][value="' + value + '"]' );
		expect( form.elements.namedItem( 'agenda_title' ).value ).toBe( 'This week' );
		expect( form.querySelector( '[data-wc-agenda-rules] input[name="agenda_days"]' ).value ).toBe( '3' );
		expect( form.querySelector( '[data-wc-agenda-rules] input[name="agenda_count"]' ).value ).toBe( '4' );
		expect( [ named( 'agenda_schedules', 3 ).checked, named( 'agenda_schedules', 4 ).checked ] ).toEqual( [ true, false ] );
		expect( [ named( 'agenda_spaces', 31 ).checked, named( 'agenda_spaces', 32 ).checked, named( 'agenda_spaces', 41 ).closest( 'label' ).hidden ] ).toEqual( [ false, true, true ] );
		expect( [ named( 'agenda_audiences', 7 ).checked, named( 'agenda_audiences', 8 ).checked ] ).toEqual( [ false, true ] );
		expect( [ named( 'agenda_show', 1 ).checked, named( 'agenda_show', 2 ).checked ] ).toEqual( [ false, true ] );

		named( 'agenda_schedules', 4 ).checked = true;
		named( 'agenda_schedules', 4 ).dispatchEvent( new Event( 'change' ) );
		named( 'agenda_spaces', 41 ).checked = true;
		form.elements.namedItem( 'duration' ).value = '20';
		fetch.answers.push( () => ( { status: 400, body: { message: 'The value of caption_title is not valid.', data: { column: 'caption_title' } } } ) );
		await screen.save( AGENDA_ITEM, form );
		expect( fetch.body( 1 ) ).toMatchObject( { caption_title: 'This week', agenda_schedules: '3,4', agenda_spaces: '32,41', agenda_audiences: '8', agenda_days: 3, agenda_count: 4, agenda_show: 2, duration: 20 } );
		expect( form.elements.namedItem( 'agenda_title' ).getAttribute( 'aria-invalid' ) ).toBe( 'true' );
	} );

	it( 'keeps an agenda\'s stored filters when Free Form Certificate is gone and its fields with it', async () => {
		const { screen, fetch } = setup( { list: [ AGENDA_ITEM ] } );
		await startAt( screen );
		const form = rows( 'screen' )[ 0 ].querySelector( '[data-wc-rules]' );
		form.querySelector( '[data-wc-agenda-rules]' ).remove();
		fetch.answers.push( () => ( { status: 200, body: AGENDA_ITEM } ) );
		await screen.save( AGENDA_ITEM, form );
		expect( 'agenda_schedules' in fetch.body( 1 ) ).toBe( false );
		expect( 'caption_title' in fetch.body( 1 ) ).toBe( false );
	} );
} );

describe( 'a page\'s card picture', () => {
	const pageForm = () => rows( 'screen' )[ 2 ].querySelector( '[data-wc-rules]' );
	let displayMedia;

	beforeEach( () => {
		displayMedia = undefined;
		Object.defineProperty( window.navigator, 'mediaDevices', { configurable: true, get: () => displayMedia } );
	} );

	afterEach( () => {
		delete window.navigator.mediaDevices;
	} );

	it( 'shows the page\'s own picture by default and sends 0 for it', async () => {
		const { screen } = setup();
		await startAt( screen );
		const form = pageForm();
		expect( form.querySelector( '[data-wc-picture]' ).hidden ).toBe( false );
		expect( form.querySelector( '[data-wc-picture-preview]' ).hidden ).toBe( true );
		expect( form.querySelector( '[data-wc-picture-reset]' ).hidden ).toBe( true );
		expect( form.querySelector( '[data-wc-picture-label="page"]' ).hidden ).toBe( false );
		expect( form.querySelector( '[data-wc-picture-capture]' ).hidden ).toBe( true, 'no getDisplayMedia here' );
		expect( rules( form, 'page' ).card_image ).toBe( 0 );
		expect( rules( form, 'image' ).card_image ).toBeUndefined();
		expect( rows( 'screen' )[ 0 ].querySelector( '[data-wc-picture]' ).hidden ).toBe( true, 'an image has no card' );
	} );

	it( 'shows a chosen picture, sends its id, and goes back to the page\'s', async () => {
		const list = [ item( 1, 'image' ), item( 2, 'video' ), item( 3, 'page', { card_image: 55, card_image_url: 'https://site.test/a-300.jpg' } ) ];
		const { screen, fetch } = setup( { list } );
		await startAt( screen );
		const form = pageForm();
		const preview = form.querySelector( '[data-wc-picture-preview]' );
		expect( preview.hidden ).toBe( false );
		expect( preview.getAttribute( 'src' ) ).toBe( 'https://site.test/a-300.jpg' );
		expect( form.querySelector( '[data-wc-picture-label="chosen"]' ).hidden ).toBe( false );
		expect( form.querySelector( '[data-wc-picture-reset]' ).hidden ).toBe( false );
		expect( rules( form, 'page' ).card_image ).toBe( 55 );

		form.querySelector( '[data-wc-picture-reset]' ).click();
		expect( preview.hidden ).toBe( true );
		expect( form.querySelector( '[data-wc-picture-reset]' ).hidden ).toBe( true );
		await screen.save( list[ 2 ], form );
		expect( fetch.body( 1 ).card_image ).toBe( 0 );
	} );

	it( 'picks one image from the Media Library', async () => {
		const handlers = {};
		const media = vi.fn( ( options ) => ( {
			options,
			on: ( name, fn ) => {
				handlers[ name ] = fn;
			},
			open: () => handlers.select(),
			state: () => ( { get: () => ( { first: () => ( { toJSON: () => ( { id: 77, url: 'https://site.test/b.jpg', sizes: { medium: { url: 'https://site.test/b-300.jpg' } } } ) } ) } ) } ),
		} ) );
		const { screen } = setup( { media } );
		await startAt( screen );
		const form = pageForm();
		form.querySelector( '[data-wc-picture-choose]' ).click();
		expect( media.mock.calls[ 0 ][ 0 ].multiple ).toBe( false );
		expect( media.mock.calls[ 0 ][ 0 ].library.type ).toEqual( [ 'image/jpeg', 'image/png', 'image/webp' ] );
		expect( media.mock.calls[ 0 ][ 0 ].title ).toBe( 'Choose an image' );
		expect( form.elements.namedItem( 'card_image' ).value ).toBe( '77' );
		expect( form.querySelector( '[data-wc-picture-preview]' ).getAttribute( 'src' ) ).toBe( 'https://site.test/b-300.jpg' );
	} );

	it( 'hides Choose without the picker', async () => {
		const { screen } = setup( { media: null } );
		await startAt( screen );
		expect( pageForm().querySelector( '[data-wc-picture-choose]' ).hidden ).toBe( true );
		screen.choosePicture( pageForm(), pageForm().querySelector( '[data-wc-picture-choose]' ) );
	} );

	it( 'captures a shared tab and keeps it in the Media Library', async () => {
		const { stream } = shared();
		displayMedia = { getDisplayMedia: vi.fn( () => Promise.resolve( stream ) ) };
		const blob = new Blob( [ 'jpeg' ], { type: 'image/jpeg' } );
		const grabbed = vi.fn( () => Promise.resolve( blob ) );
		const { screen, fetch } = setup( { grab: grabbed } );
		await startAt( screen );
		const form = pageForm();
		const capture = form.querySelector( '[data-wc-picture-capture]' );
		expect( capture.hidden ).toBe( false );
		expect( rows( 'screen' )[ 0 ].querySelector( '[data-wc-picture-capture]' ).hidden ).toBe( true, 'only a kind with a preview captures' );

		fetch.answers.push( () => ( { status: 201, body: { id: 90, url: 'https://site.test/c-300.jpg' } } ) );
		await screen.capturePicture( item( 3, 'page' ), form );
		expect( displayMedia.getDisplayMedia ).toHaveBeenCalledWith( { video: true, audio: false } );
		expect( grabbed ).toHaveBeenCalledWith( stream );
		const call = fetch.mock.calls[ 1 ];
		expect( call[ 0 ] ).toBe( CONFIG.rest + 'content/capture?page=' + encodeURIComponent( 'https://news.test/' ) + '&_locale=user' );
		expect( call[ 1 ].method ).toBe( 'POST' );
		expect( call[ 1 ].body ).toBe( blob );
		expect( call[ 1 ].headers[ 'Content-Type' ] ).toBe( 'image/jpeg' );
		expect( call[ 1 ].headers[ 'X-WP-Nonce' ] ).toBe( 'fake-nonce' );
		expect( form.elements.namedItem( 'card_image' ).value ).toBe( '90' );
		expect( q( '[data-wc-status]' ).textContent ).toBe( 'Captured.' );

		fetch.answers.push( () => ( { status: 201, body: { id: 91, url: 'https://site.test/d-300.jpg' } } ) );
		await screen.capturePicture( item( 3, 'page' ), form );
		expect( fetch.mock.calls[ 2 ][ 0 ] ).toBe( CONFIG.rest + 'content/capture?page=' + encodeURIComponent( 'https://news.test/' ) + '&replaces=90&_locale=user' );
		expect( form.elements.namedItem( 'card_image' ).value ).toBe( '91' );
	} );

	it( 'says nothing when the share is cancelled, and says so when the capture fails', async () => {
		const cancelled = Object.assign( new Error( 'no' ), { name: 'NotAllowedError' } );
		displayMedia = { getDisplayMedia: vi.fn( () => Promise.reject( cancelled ) ) };
		const { screen, fetch } = setup();
		await startAt( screen );
		const form = pageForm();
		await screen.capturePicture( item( 3, 'page', { url: '' } ), form );
		expect( q( '[data-wc-error]' ).hidden ).toBe( true );

		displayMedia.getDisplayMedia = vi.fn( () => Promise.reject( new Error( 'broken' ) ) );
		await screen.capturePicture( item( 3, 'page' ), form );
		expect( q( '[data-wc-error-text]' ).textContent ).toBe( 'Capture failed.' );
		expect( fetch ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'shows the site\'s refusal of a capture', async () => {
		displayMedia = { getDisplayMedia: () => Promise.resolve( shared().stream ) };
		const { screen, fetch } = setup( { grab: () => Promise.resolve( new Blob( [ 'x' ] ) ) } );
		await startAt( screen );
		fetch.answers.push( () => ( { status: 400, body: { message: 'Too large.' } } ) );
		await screen.capturePicture( item( 3, 'page', { url: '' } ), pageForm() );
		expect( fetch.mock.calls[ 1 ][ 0 ] ).toBe( CONFIG.rest + 'content/capture?_locale=user' );
		expect( fetch.mock.calls[ 1 ][ 1 ].headers[ 'Content-Type' ] ).toBe( 'image/jpeg' );
		expect( q( '[data-wc-error-text]' ).textContent ).toBe( 'Too large.' );
		expect( pageForm().elements.namedItem( 'card_image' ).value ).toBe( '' );
	} );

	it( 'knows a browser that can share a screen', () => {
		expect( canCapture( { navigator: {} } ) ).toBe( false );
		expect( canCapture( { navigator: { mediaDevices: {} } } ) ).toBe( false );
		expect( canCapture( { navigator: { mediaDevices: { getDisplayMedia: () => null } } } ) ).toBe( true );
	} );
} );

describe( 'grab', () => {
	function fakeDoc( options ) {
		const opts = options || {};
		const drawn = [];
		const video = { play: vi.fn( () => Promise.resolve() ), videoWidth: opts.width || 2560, videoHeight: opts.height || 1440 };
		const canvas = {
			getContext: () => ( { drawImage: ( ...args ) => drawn.push( args ) } ),
			toBlob: ( fn, type, quality ) => fn( opts.empty ? null : { type, quality } ),
		};
		return {
			video,
			canvas,
			drawn,
			createElement: ( tag ) => ( 'video' === tag ? video : canvas ),
		};
	}

	it( 'draws one frame at most 1280 wide as a JPEG and stops the share', async () => {
		const doc = fakeDoc();
		const { track, stream } = shared();
		const promise = grab( doc, stream );
		expect( doc.video.srcObject ).toBe( stream );
		expect( doc.video.muted ).toBe( true );
		doc.video.onloadeddata();
		const blob = await promise;
		expect( blob ).toEqual( { type: 'image/jpeg', quality: 0.85 } );
		expect( doc.canvas.width ).toBe( 1280 );
		expect( doc.canvas.height ).toBe( 720 );
		expect( doc.drawn[ 0 ][ 0 ] ).toBe( doc.video );
		expect( track.stop ).toHaveBeenCalled();
	} );

	it( 'keeps a small frame at its size, and stops the share on a failure', async () => {
		const small = fakeDoc( { width: 800, height: 600 } );
		const first = grab( small, shared().stream );
		small.video.onloadeddata();
		await first;
		expect( small.canvas.width ).toBe( 800 );

		const empty = fakeDoc( { empty: true } );
		const { track, stream } = shared();
		const second = grab( empty, stream );
		empty.video.onloadeddata();
		await expect( second ).rejects.toThrow( 'empty' );
		expect( track.stop ).toHaveBeenCalled();

		const broken = fakeDoc();
		const third = grab( broken, shared().stream );
		broken.video.onerror( new Error( 'video' ) );
		await expect( third ).rejects.toThrow( 'video' );
	} );
} );

describe( 'a headlines ticker (#476)', () => {
	const TICKER = ( id, extra ) => item( id, 'ticker', Object.assign( { attachment_id: null, url: '', post_id: null, post_count: 4, post_offset: 1, post_days: 7, post_categories: '9', post_show: 0, title: 'The latest 4 posts', bytes: 0, seconds: 15, card: false }, extra || {} ) );

	it( 'adds one in its own list, with no card to show', async () => {
		const { screen, fetch } = setup( { list: [] } );
		await startAt( screen );
		expect( q( '[data-wc-empty="ticker"]' ).hidden ).toBe( false );
		q( '[data-wc-draft="ticker"]' ).click();
		const form = q( '[data-wc-ticker-drafts] [data-wc-draft-form]' );
		expect( form ).not.toBeNull();
		expect( q( '[data-wc-drafts]' ).children.length ).toBe( 0 );
		expect( q( '[data-wc-empty="ticker"]' ).hidden ).toBe( true );
		form.elements.namedItem( 'post_count' ).value = '6';
		form.querySelector( 'input[name="post_categories"][value="3"]' ).checked = true;
		fetch.answers.push( () => ( { status: 201, body: {} } ) );
		await screen.submitDraft( form );
		expect( fetch.body( 1 ) ).toEqual( { kind: 'ticker', post_count: 6, post_offset: 0, post_days: 0, post_categories: [ 3 ], ticker_source: 'posts', ticker_feeds: [], ticker_every: 0, ticker_site: '', ticker_show: 0, ticker_order: 'date', ticker_under: 'all', ticker_kinds: [], ticker_items: [], ticker_on: 0, ticker_off: 0 } );
		expect( q( '[data-wc-ticker-drafts]' ).children.length ).toBe( 0 );
	} );

	it( 'keeps one new item open at a time, whichever list it joins', async () => {
		const { screen } = setup( { list: [] } );
		await startAt( screen );
		q( '[data-wc-draft="text"]' ).click();
		expect( q( '[data-wc-drafts]' ).children.length ).toBe( 1 );
		q( '[data-wc-draft="ticker"]' ).click();
		expect( q( '[data-wc-drafts]' ).children.length ).toBe( 0 );
		expect( q( '[data-wc-ticker-drafts]' ).children.length ).toBe( 1 );
		q( '[data-wc-ticker-drafts] [data-wc-draft-cancel]' ).click();
		expect( q( '[data-wc-ticker-drafts]' ).children.length ).toBe( 0 );
		expect( q( '[data-wc-empty="ticker"]' ).hidden ).toBe( false );
	} );

	it( 'lists apart, edits the latest posts\' rules and takes no frequency or seconds', async () => {
		const { screen, fetch } = setup( { list: [ item( 1, 'image' ), TICKER( 7 ), item( 4, 'music' ) ] } );
		await startAt( screen );
		expect( rows( 'screen' ).length ).toBe( 1 );
		expect( rows( 'music' ).length ).toBe( 1 );
		const row = rows( 'ticker' )[ 0 ];
		expect( q( '[data-wc-empty="ticker"]' ).hidden ).toBe( true );
		expect( row.querySelector( '[data-wc-kind="ticker"]' ).hidden ).toBe( false );
		expect( row.querySelector( '[data-wc-seconds]' ).hidden ).toBe( true );
		expect( rows( 'screen' )[ 0 ].querySelector( '[data-wc-seconds]' ).hidden ).toBe( false );
		const form = row.querySelector( '[data-wc-rules]' );
		expect( form.elements.namedItem( 'post_count' ).value ).toBe( '4' );
		expect( form.elements.namedItem( 'post_count' ).disabled ).toBe( false );
		expect( form.querySelector( 'input[name="post_categories"][value="9"]' ).checked ).toBe( true );
		expect( form.querySelector( '[data-wc-frequency]' ).closest( 'fieldset' ).hidden ).toBe( true );
		expect( form.elements.namedItem( 'duration' ).disabled ).toBe( true );

		form.elements.namedItem( 'post_days' ).value = '3';
		fetch.answers.push( () => ( { status: 200, body: {} } ) );
		await screen.save( screen.state().items[ 1 ], form );
		const body = fetch.body( 1 );
		expect( body ).toMatchObject( { post_count: 4, post_offset: 1, post_days: 3, post_categories: [ 9 ] } );
		[ 'post_show', 'frequency', 'frequency_every', 'duration' ].forEach( ( key ) => {
			expect( key in body ).toBe( false, key );
		} );
	} );

	it( 'reads feeds (#648): one row to start, up to the most, posts-only fields out', async () => {
		const { screen, fetch } = setup( { list: [] } );
		await startAt( screen );
		q( '[data-wc-draft="ticker"]' ).click();
		const form = q( '[data-wc-ticker-drafts] [data-wc-draft-form]' );
		const feeds = form.querySelector( '[data-wc-feeds]' );
		expect( form.querySelector( '[data-wc-ticker-feeds]' ).hidden ).toBe( true );
		expect( feeds.children.length ).toBe( 0 );
		form.querySelector( 'input[name="post_categories"][value="3"]' ).checked = true;
		form.elements.namedItem( 'ticker_site' ).value = 'Typed before';
		const feedsRadio = form.querySelector( 'input[name="ticker_source"][value="feeds"]' );
		feedsRadio.checked = true;
		feedsRadio.dispatchEvent( new Event( 'change' ) );
		expect( form.querySelector( '[data-wc-ticker-feeds]' ).hidden ).toBe( false );
		expect( form.querySelector( '[data-wc-ticker-posts]' ).hidden ).toBe( true );
		expect( form.querySelector( 'input[name="ticker_site"]' ).disabled ).toBe( true );
		expect( form.querySelector( 'input[name="post_categories"][value="3"]' ).disabled ).toBe( true );
		expect( feeds.children.length ).toBe( 1 );
		const add = form.querySelector( '[data-wc-feed-add]' );
		add.click();
		add.click();
		expect( feeds.children.length ).toBe( 3 );
		expect( add.disabled ).toBe( true );
		feeds.children[ 2 ].querySelector( '[data-wc-feed-remove]' ).click();
		expect( feeds.children.length ).toBe( 2 );
		expect( add.disabled ).toBe( false );
		feeds.children[ 0 ].querySelector( 'input[name="ticker_feed_url"]' ).value = ' https://news.test/feed ';
		feeds.children[ 0 ].querySelector( 'input[name="ticker_feed_name"]' ).value = 'News';
		form.elements.namedItem( 'ticker_every' ).value = '90';
		form.querySelectorAll( 'input[name="ticker_show"]' ).forEach( ( box ) => {
			box.checked = true;
		} );
		fetch.answers.push( () => ( { status: 201, body: {} } ) );
		await screen.submitDraft( form );
		expect( fetch.body( 1 ) ).toEqual( { kind: 'ticker', post_count: 5, post_offset: 0, post_days: 0, post_categories: [], ticker_source: 'feeds', ticker_feeds: [ { url: 'https://news.test/feed', name: 'News' } ], ticker_every: 90, ticker_site: '', ticker_show: 3, ticker_order: 'date', ticker_under: 'all', ticker_kinds: [], ticker_items: [], ticker_on: 0, ticker_off: 0 } );
	} );

	it( 'sends where a new ticker runs and its turns (#675), each step\'s fields only with that step', async () => {
		const { screen, fetch } = setup( { list: [ item( 1, 'image', { title: 'Welcome' } ), item( 2, 'video', { title: '' } ), item( 4, 'music' ) ] } );
		await startAt( screen );
		q( '[data-wc-draft="ticker"]' ).click();
		const form = q( '[data-wc-ticker-drafts] [data-wc-draft-form]' );
		const kinds = form.querySelector( '[data-wc-ticker-under="kinds"]' );
		const items = form.querySelector( '[data-wc-ticker-under="items"]' );
		const cycle = form.querySelector( '[data-wc-ticker-cycle]' );
		expect( kinds.hidden ).toBe( true );
		expect( items.hidden ).toBe( true );
		expect( cycle.hidden ).toBe( true );
		expect( form.elements.namedItem( 'ticker_on' ).disabled ).toBe( true );
		const boxes = items.querySelectorAll( 'input[name="ticker_items"]' );
		expect( Array.from( boxes ).map( ( box ) => box.value ) ).toEqual( [ '1', '2' ] );
		expect( boxes[ 0 ].closest( 'label' ).textContent.trim() ).toBe( 'Welcome' );
		expect( form.querySelector( '[data-wc-ticker-items-empty]' ).hidden ).toBe( true );

		const pick = ( value ) => {
			const radio = form.querySelector( 'input[name="ticker_under"][value="' + value + '"]' );
			radio.checked = true;
			radio.dispatchEvent( new Event( 'change' ) );
		};
		pick( 'kinds' );
		expect( kinds.hidden ).toBe( false );
		expect( items.hidden ).toBe( true );
		form.querySelector( 'input[name="ticker_kinds"][value="video"]' ).checked = true;
		boxes[ 1 ].checked = true;
		pick( 'items' );
		expect( kinds.hidden ).toBe( true );
		expect( items.hidden ).toBe( false );
		expect( form.querySelector( 'input[name="ticker_kinds"][value="video"]' ).disabled ).toBe( true );
		const turns = form.elements.namedItem( 'ticker_cycle' );
		turns.checked = true;
		turns.dispatchEvent( new Event( 'change' ) );
		expect( cycle.hidden ).toBe( false );
		form.elements.namedItem( 'ticker_on' ).value = '3';
		form.elements.namedItem( 'ticker_off' ).value = '2';
		form.querySelector( 'input[name="ticker_order"][value="grouped"]' ).checked = true;
		fetch.answers.push( () => ( { status: 201, body: {} } ) );
		await screen.submitDraft( form );
		expect( fetch.body( 1 ) ).toMatchObject( { ticker_order: 'grouped', ticker_under: 'items', ticker_kinds: [], ticker_items: [ 2 ], ticker_on: 3, ticker_off: 2 } );
	} );

	it( 'warns on a ticker an earlier one keeps off the strip (#1038)', async () => {
		const { screen } = setup( { list: [ TICKER( 7, { ticker_behind: false } ), TICKER( 8, { ticker_behind: true } ) ] } );
		await startAt( screen );
		const [ first, second ] = rows( 'ticker' ).map( ( row ) => row.querySelector( '[data-wc-rules] [data-wc-ticker-behind]' ) );
		expect( first.hidden ).toBe( true );
		expect( second.hidden ).toBe( false );
	} );

	it( 'says when nothing plays on screen to run under (#675)', async () => {
		const { screen } = setup( { list: [ item( 4, 'music' ) ] } );
		await startAt( screen );
		q( '[data-wc-draft="ticker"]' ).click();
		const form = q( '[data-wc-ticker-drafts] [data-wc-draft-form]' );
		expect( form.querySelectorAll( 'input[name="ticker_items"]' ).length ).toBe( 0 );
		expect( form.querySelector( '[data-wc-ticker-items-empty]' ).hidden ).toBe( false );
	} );

	it( 'fills where a stored ticker runs and its turns (#675), and sends them back', async () => {
		const { screen, fetch } = setup( { list: [ item( 1, 'image', { title: 'Welcome' } ), item( 2, 'video' ), TICKER( 7, { ticker_order: 'alternate', ticker_under: 'kinds', ticker_kinds: 'image,video', ticker_items: '', ticker_on: 4, ticker_off: 2 } ), TICKER( 8, { ticker_under: 'items', ticker_items: '2' } ) ] } );
		await startAt( screen );
		const form = rows( 'ticker' )[ 0 ].querySelector( '[data-wc-rules]' );
		expect( form.querySelector( 'input[name="ticker_order"]:checked' ).value ).toBe( 'alternate' );
		expect( form.querySelector( 'input[name="ticker_under"]:checked' ).value ).toBe( 'kinds' );
		expect( form.querySelector( '[data-wc-ticker-under="kinds"]' ).hidden ).toBe( false );
		expect( Array.from( form.querySelectorAll( 'input[name="ticker_kinds"]:checked' ) ).map( ( box ) => box.value ) ).toEqual( [ 'image', 'video' ] );
		expect( form.elements.namedItem( 'ticker_cycle' ).checked ).toBe( true );
		expect( form.querySelector( '[data-wc-ticker-cycle]' ).hidden ).toBe( false );
		expect( form.elements.namedItem( 'ticker_on' ).value ).toBe( '4' );
		expect( form.elements.namedItem( 'ticker_off' ).value ).toBe( '2' );
		fetch.answers.push( () => ( { status: 200, body: {} } ) );
		await screen.save( screen.state().items[ 2 ], form );
		expect( fetch.body( 1 ) ).toMatchObject( { ticker_order: 'alternate', ticker_under: 'kinds', ticker_kinds: [ 'image', 'video' ], ticker_items: [], ticker_on: 4, ticker_off: 2 } );

		const other = rows( 'ticker' )[ 1 ].querySelector( '[data-wc-rules]' );
		expect( other.querySelector( '[data-wc-ticker-under="items"]' ).hidden ).toBe( false );
		expect( Array.from( other.querySelectorAll( 'input[name="ticker_items"]:checked' ) ).map( ( box ) => box.value ) ).toEqual( [ '2' ] );
		expect( other.elements.namedItem( 'ticker_cycle' ).checked ).toBe( false );
		expect( other.elements.namedItem( 'ticker_on' ).disabled ).toBe( true );
		const turns = other.elements.namedItem( 'ticker_cycle' );
		turns.checked = true;
		turns.dispatchEvent( new Event( 'change' ) );
		fetch.answers.push( () => ( { status: 200, body: {} } ) );
		await screen.save( screen.state().items[ 3 ], other );
		expect( fetch.body( 3 ) ).toMatchObject( { ticker_under: 'items', ticker_items: [ 2 ], ticker_on: 2, ticker_off: 1 } );
	} );

	it( 'fills a ticker with feeds (#648), each with what the site last read of it', async () => {
		const status = [ { url: 'https://a.test/rss', ok: true, text: 'Read at 10:00.' }, { url: 'https://b.test/rss', ok: false, text: 'Failing since 09:00.' } ];
		const feeds = JSON.stringify( [ { url: 'https://a.test/rss', name: '' }, { url: 'https://b.test/rss', name: 'B' }, { url: 'https://c.test/rss', name: '' } ] );
		const { screen, fetch } = setup( { list: [ TICKER( 7, { ticker_source: 'both', ticker_feeds: feeds, ticker_every: 120, ticker_site: 'Our school', ticker_show: 2, feeds_status: status } ) ] } );
		await startAt( screen );
		const form = rows( 'ticker' )[ 0 ].querySelector( '[data-wc-rules]' );
		const rowsOf = form.querySelectorAll( '[data-wc-feeds] > li' );
		expect( rowsOf.length ).toBe( 3 );
		expect( rowsOf[ 1 ].querySelector( 'input[name="ticker_feed_name"]' ).value ).toBe( 'B' );
		expect( rowsOf[ 0 ].querySelector( '[data-wc-feed-status]' ).textContent ).toBe( 'Read at 10:00.' );
		expect( rowsOf[ 0 ].querySelector( '[data-wc-feed-status]' ).classList.contains( 'is-failing' ) ).toBe( false );
		expect( rowsOf[ 1 ].querySelector( '[data-wc-feed-status]' ).classList.contains( 'is-failing' ) ).toBe( true );
		expect( rowsOf[ 2 ].querySelector( '[data-wc-feed-status]' ).hidden ).toBe( true );
		expect( form.querySelector( '[data-wc-feed-add]' ).disabled ).toBe( true );
		expect( form.querySelector( 'input[name="ticker_source"]:checked' ).value ).toBe( 'both' );
		expect( form.elements.namedItem( 'ticker_every' ).value ).toBe( '120' );
		expect( form.elements.namedItem( 'ticker_site' ).value ).toBe( 'Our school' );
		expect( form.querySelector( 'input[name="ticker_show"][value="2"]' ).checked ).toBe( true );
		expect( form.querySelector( 'input[name="ticker_show"][value="1"]' ).checked ).toBe( false );
		expect( form.querySelector( 'input[name="post_categories"][value="9"]' ).disabled ).toBe( false );

		fetch.answers.push( () => ( { status: 200, body: {} } ) );
		await screen.save( screen.state().items[ 0 ], form );
		expect( fetch.body( 1 ) ).toMatchObject( { ticker_source: 'both', ticker_every: 120, ticker_site: 'Our school', ticker_show: 2, post_categories: [ 9 ], ticker_feeds: [ { url: 'https://a.test/rss', name: '' }, { url: 'https://b.test/rss', name: 'B' }, { url: 'https://c.test/rss', name: '' } ] } );

		const posts = form.querySelector( 'input[name="ticker_source"][value="posts"]' );
		posts.checked = true;
		posts.dispatchEvent( new Event( 'change' ) );
		expect( form.querySelector( '[data-wc-ticker-feeds]' ).hidden ).toBe( true );
		fetch.answers.push( () => ( { status: 200, body: {} } ) );
		await screen.save( screen.state().items[ 0 ], form );
		expect( fetch.body( fetch.mock.calls.findLastIndex( ( call ) => call[ 1 ] && call[ 1 ].body ) ) ).toMatchObject( { ticker_source: 'posts', ticker_feeds: [], ticker_every: 0, ticker_site: 'Our school' } );
	} );

	it( 'reads a stored list of feeds it cannot parse as none (#648)', async () => {
		const { screen } = setup( { list: [ TICKER( 7, { ticker_source: 'feeds', ticker_feeds: '{broken' } ) ] } );
		await startAt( screen );
		const form = rows( 'ticker' )[ 0 ].querySelector( '[data-wc-rules]' );
		// None stored: one empty row to fill.
		expect( form.querySelectorAll( '[data-wc-feeds] > li' ).length ).toBe( 1 );
		expect( form.elements.namedItem( 'ticker_every' ).value ).toBe( '60' );
	} );

	it( 'moves within its own list, keeping the others in place', async () => {
		const { screen, fetch } = setup( { list: [ item( 1, 'image' ), TICKER( 7 ), item( 2, 'image' ), TICKER( 8 ), item( 4, 'music' ) ] } );
		await startAt( screen );
		fetch.answers.push( () => ( { status: 200, body: [] } ) );
		rows( 'ticker' )[ 1 ].querySelector( '[data-wc-move="-1"]' ).click();
		await flush();
		expect( fetch.body( 1 ) ).toEqual( { location_id: 1, ids: [ 1, 2, 8, 7, 4 ] } );
	} );
} );

describe( 'copy to other locations (#500)', () => {
	const COPY = `<div data-wc-needs-location data-wc-copy hidden>
		<fieldset data-wc-copy-targets><legend>Copy to</legend></fieldset>
		<input type="radio" name="copy_mode" value="add" checked data-wc-copy-mode>
		<input type="radio" name="copy_mode" value="replace" data-wc-copy-mode>
		<input type="checkbox" data-wc-copy-orders>
		<button type="button" data-wc-copy-go>Copy</button>
		<div data-wc-copy-confirm hidden><button type="button" data-wc-copy-yes>Replace</button><button type="button" data-wc-copy-no>Cancel</button></div>
	</div>
	<span hidden data-wc-string="copied">Copied.</span>
	<span hidden data-wc-string="copy_none">Choose one.</span>`;
	const places = () => [
		{ id: 1, name: 'Reception', order: 'random', music: 'random', panels: [] },
		{ id: 2, name: 'Library <b>', order: 'sequential', music: 'sequential', panels: [] },
		{ id: 3, name: 'Annex', order: 'sequential', music: 'sequential', panels: [] },
	];

	beforeEach( () => {
		q( '[data-wc-content]' ).insertAdjacentHTML( 'beforeend', COPY );
	} );

	const tick = ( id ) => {
		q( `[data-wc-copy-targets] input[value="${ id }"]` ).checked = true;
	};

	it( 'lists the other locations as text, and hides itself with only one', async () => {
		const { screen } = setup( { config: { locations: places() } } );
		await startAt( screen );
		const labels = Array.from( document.querySelectorAll( '[data-wc-copy-targets] label' ) );
		expect( labels.map( ( label ) => label.textContent.trim() ) ).toEqual( [ 'Library <b>', 'Annex' ] );
		expect( q( '[data-wc-copy-targets] b' ) ).toBeNull();
		expect( q( '[data-wc-copy]' ).hidden ).toBe( false );

		await screen.choose( 2 );
		expect( Array.from( document.querySelectorAll( '[data-wc-copy-targets] input' ) ).map( ( input ) => input.value ) ).toEqual( [ '1', '3' ] );

		document.body.innerHTML = MARKUP;
		q( '[data-wc-content]' ).insertAdjacentHTML( 'beforeend', COPY );
		const alone = setup( { config: { locations: [ places()[ 0 ] ] } } );
		await alone.screen.start();
		expect( q( '[data-wc-copy]' ).hidden ).toBe( true );
	} );

	it( 'asks for a location, then adds to the ticked ones', async () => {
		const locations = places();
		const { screen, fetch } = setup( { config: { locations } } );
		await startAt( screen );
		const calls = fetch.mock.calls.length;
		q( '[data-wc-copy-go]' ).click();
		await flush();
		expect( fetch.mock.calls.length ).toBe( calls );
		expect( q( '[data-wc-error-text]' ).textContent ).toBe( 'Choose one.' );

		tick( 3 );
		fetch.answers.push( () => ( { status: 200, body: { copied: [ { location_id: 3, items: 5 } ] } } ) );
		q( '[data-wc-copy-go]' ).click();
		await flush();
		const sent = fetch.mock.calls.length - 1;
		expect( fetch.mock.calls[ sent ][ 0 ] ).toBe( CONFIG.rest + 'content/copy?_locale=user' );
		expect( fetch.body( sent ) ).toEqual( { location_id: 1, to: [ 3 ], mode: 'add', orders: false } );
		expect( q( '[data-wc-status]' ).textContent ).toBe( 'Copied.' );
		expect( q( '[data-wc-copy-targets] input[value="3"]' ).checked ).toBe( false );
		expect( locations[ 2 ].order ).toBe( 'sequential' );
	} );

	it( 'replaces only once confirmed, and carries the play orders when asked', async () => {
		const locations = places();
		const { screen, fetch } = setup( { config: { locations } } );
		await startAt( screen );
		tick( 2 );
		q( '[data-wc-copy-mode][value="replace"]' ).checked = true;
		q( '[data-wc-copy-orders]' ).checked = true;
		const calls = fetch.mock.calls.length;

		q( '[data-wc-copy-go]' ).click();
		await flush();
		expect( fetch.mock.calls.length ).toBe( calls );
		expect( q( '[data-wc-copy-confirm]' ).hidden ).toBe( false );

		q( '[data-wc-copy-no]' ).click();
		expect( q( '[data-wc-copy-confirm]' ).hidden ).toBe( true );
		expect( fetch.mock.calls.length ).toBe( calls );

		q( '[data-wc-copy-go]' ).click();
		fetch.answers.push( () => ( { status: 200, body: { copied: [] } } ) );
		q( '[data-wc-copy-yes]' ).click();
		await flush();
		expect( fetch.body( fetch.mock.calls.length - 1 ) ).toEqual( { location_id: 1, to: [ 2 ], mode: 'replace', orders: true } );
		expect( q( '[data-wc-copy-confirm]' ).hidden ).toBe( true );
		expect( [ locations[ 1 ].order, locations[ 1 ].music ] ).toEqual( [ 'random', 'random' ] );
		expect( locations[ 2 ].order ).toBe( 'sequential' );
	} );

	it( 'puts Copy aside while asking, and closes the question when a choice changes (#558)', async () => {
		const { screen, fetch } = setup( { config: { locations: places() } } );
		await startAt( screen );
		tick( 2 );
		q( '[data-wc-copy-mode][value="replace"]' ).checked = true;
		const calls = fetch.mock.calls.length;

		q( '[data-wc-copy-go]' ).click();
		await flush();
		expect( q( '[data-wc-copy-confirm]' ).hidden ).toBe( false );
		expect( q( '[data-wc-copy-go]' ).hidden ).toBe( true );

		q( '[data-wc-copy-no]' ).click();
		expect( q( '[data-wc-copy-confirm]' ).hidden ).toBe( true );
		expect( q( '[data-wc-copy-go]' ).hidden ).toBe( false );

		q( '[data-wc-copy-go]' ).click();
		await flush();
		const add = q( '[data-wc-copy-mode][value="add"]' );
		add.checked = true;
		add.dispatchEvent( new Event( 'change', { bubbles: true } ) );
		expect( q( '[data-wc-copy-confirm]' ).hidden ).toBe( true );
		expect( q( '[data-wc-copy-go]' ).hidden ).toBe( false );
		expect( fetch.mock.calls.length ).toBe( calls );
	} );

	it( 'keeps the ticks and shows the site\'s message when refused', async () => {
		const { screen, fetch } = setup( { config: { locations: places() } } );
		await startAt( screen );
		tick( 2 );
		fetch.answers.push( () => ( { status: 400, body: { code: 'waitcast_invalid', message: 'This location has no content to copy.' } } ) );
		expect( await screen.copy( false ) ).toBe( false );
		expect( q( '[data-wc-error-text]' ).textContent ).toBe( 'This location has no content to copy.' );
		expect( q( '[data-wc-copy-targets] input[value="2"]' ).checked ).toBe( true );
	} );
} );

describe( 'the helpers and the lists, where mutation found them unchecked (#802)', () => {
	const MB = 1048576;
	const formOf = ( html ) => {
		const form = document.createElement( 'form' );
		form.innerHTML = html;
		document.body.appendChild( form );
		return form;
	};
	const refuse = ( fetch, column ) => fetch.answers.push( () => ( { status: 400, body: { message: 'No.', data: { column } } } ) );

	it( 'grabs a playing, inline frame of the shared screen, on a 2d canvas, at 16:9 when the video gives no size', async () => {
		const made = [];
		const contexts = [];
		const video = { play: vi.fn( () => Promise.resolve() ), videoWidth: 0, videoHeight: 0 };
		const canvas = {
			getContext: ( type ) => {
				contexts.push( type );
				return { drawImage: () => {} };
			},
			toBlob: ( fn ) => fn( { type: 'image/jpeg' } ),
		};
		const doc = { createElement: ( tag ) => {
			made.push( tag );
			return 'video' === tag ? video : canvas;
		} };
		const promise = grab( doc, shared().stream );
		expect( video.playsInline ).toBe( true );
		video.onloadeddata();
		await promise;
		expect( video.play ).toHaveBeenCalled();
		expect( made ).toEqual( [ 'video', 'canvas' ] );
		expect( contexts ).toEqual( [ '2d' ] );
		expect( canvas.width ).toBe( 1280 );
		expect( canvas.height ).toBe( 720 );
	} );

	it( 'stops the share when the video fails', async () => {
		const { track, stream } = shared();
		const video = {};
		const promise = grab( { createElement: () => video }, stream );
		video.onerror( new Error( 'video' ) );
		await expect( promise ).rejects.toThrow( 'video' );
		expect( track.stop ).toHaveBeenCalled();
	} );

	it( 'reads the panels of an item number by number, empty ones aside', () => {
		const groups = [ { label: 'Hall', members: [ 7, 0 ] }, { label: 'Wing', members: [ 17, 18 ] } ];
		expect( partial( { kind: 'image', panels: '7,' }, groups, CAN ) ).toEqual( [ { label: 'Hall', marked: 1, count: 2 } ] );
		expect( partial( { kind: 'image', panels: '17' }, groups, CAN ) ).toEqual( [ { label: 'Wing', marked: 1, count: 2 } ] );
	} );

	it( 'takes as a file kind only one with types, matching on any of them', () => {
		expect( fileKind( 'image/png', 'screen', { bare: { list: 'screen' } } ) ).toBe( '' );
		const kinds = { still: { list: 'screen', types: [ 'image/png' ] }, moving: { list: 'screen', types: [ 'image/gif', 'video/mp4' ] } };
		expect( fileKind( 'video/webm', 'screen', kinds ) ).toBe( 'moving' );
	} );

	it( 'takes playing always and at the normal frequency as no rule, and anything else as one', () => {
		expect( ruled( item( 1, 'image', { play_when: 'always', frequency: 'normal' } ) ) ).toBe( false );
		expect( ruled( item( 1, 'image', { play_when: 'open' } ) ) ).toBe( true );
		expect( ruled( item( 1, 'image', { frequency: 'more' } ) ) ).toBe( true );
	} );

	it( 'writes a size of ten megabytes or more in whole megabytes', () => {
		expect( size( 10.4 * MB, 'en-US' ) ).toBe( '10 MB' );
	} );

	it( 'reads the dates and panels of a form, and the defaults of a card and a frequency', () => {
		const form = formOf( '<input name="starts_on" value="2026-01-01"><input name="ends_on" value="2026-02-01"><input type="checkbox" name="panels" value="7" checked><input type="checkbox" name="panels" value="8" checked><input type="radio" name="card_style" value="over" checked>' );
		const read = rulesOf( form, 'mixed', { mixed: { frequency: true, card: true } } );
		expect( read.starts_on ).toBe( '2026-01-01' );
		expect( read.ends_on ).toBe( '2026-02-01' );
		expect( read.panels ).toBe( '7,8' );
		expect( read.frequency ).toBe( 'normal' );
		expect( read.card_fallback ).toBe( 'plain' );
		expect( rulesOf( formOf( '' ), 'mixed', { mixed: { card: true } } ).card_style ).toBe( 'card' );
	} );

	it( 'marks the field a refusal names, or the one alias still in use, and focuses it', async () => {
		const { screen, fetch } = setup();
		await startAt( screen );
		const aliases = { url: [ 'link_url' ], caption_title: [ 'link_title', 'figures_title', 'countdown_caption_title', 'video_title', 'text_title', 'agenda_title' ], caption_text: [ 'link_text', 'countdown_caption_text', 'video_text', 'text_text' ], caption_ground: [ 'video_ground' ], caption_show: [ 'video_show' ] };
		for ( const [ column, names ] of Object.entries( aliases ) ) {
			for ( const name of names ) {
				const form = formOf( `<input name="${ column }" disabled><input name="${ name }">` );
				refuse( fetch, column );
				await screen.save( item( 9, 'gone' ), form );
				expect( form.elements.namedItem( name ).getAttribute( 'aria-invalid' ) ).toBe( 'true', `${ column } is ${ name } here` );
				expect( document.activeElement ).toBe( form.elements.namedItem( name ) );
				form.remove();
			}
		}
		const both = formOf( '<input name="caption_title"><input name="link_title">' );
		refuse( fetch, 'caption_title' );
		await screen.save( item( 9, 'gone' ), both );
		expect( both.elements.namedItem( 'caption_title' ).getAttribute( 'aria-invalid' ) ).toBe( 'true' );
		expect( both.elements.namedItem( 'link_title' ).hasAttribute( 'aria-invalid' ) ).toBe( false );
	} );

	it( 'marks nothing for a refusal naming no field, or a group of radios', async () => {
		const { screen, fetch } = setup();
		await startAt( screen );
		const form = formOf( '<input type="radio" name="image_fit" value="a"><input type="radio" name="image_fit" value="b">' );
		refuse( fetch, 'nothing' );
		await expect( screen.save( item( 9, 'gone' ), form ) ).resolves.toBeNull();
		refuse( fetch, 'image_fit' );
		await expect( screen.save( item( 9, 'gone' ), form ) ).resolves.toBeNull();
		expect( form.querySelector( '[aria-invalid]' ) ).toBeNull();
	} );

	it( 'says a list it could not read was refused, naming the column or not', async () => {
		const { screen, fetch } = setup();
		await startAt( screen );
		refuse( fetch, 'location_id' );
		await screen.choose( 1 );
		expect( q( '[data-wc-error]' ).hidden ).toBe( false );
		expect( q( '[data-wc-error-text]' ).textContent ).toBe( 'No.' );
	} );

	it( 'clears the error text once a save goes through, and trims the strings it says', async () => {
		const { screen, fetch } = setup();
		await startAt( screen );
		const form = rows( 'screen' )[ 0 ].querySelector( '[data-wc-rules]' );
		refuse( fetch, 'nothing' );
		await screen.save( LIST[ 0 ], form );
		expect( q( '[data-wc-error-text]' ).textContent ).toBe( 'No.' );
		q( '[data-wc-string="saved"]' ).textContent = '  Saved.  ';
		await screen.save( LIST[ 0 ], form );
		expect( q( '[data-wc-error-text]' ).textContent ).toBe( '' );
		expect( q( '[data-wc-status]' ).textContent ).toBe( 'Saved.' );
		q( '[data-wc-string="saved"]' ).remove();
		await screen.save( LIST[ 0 ], q( '[data-wc-list="screen"] [data-wc-rules]' ) );
		expect( q( '[data-wc-status]' ).textContent ).toBe( '' );
	} );

	it( 'draws a list the site sent without items, and a page without the ticker list or its note', async () => {
		q( '[data-wc-list="ticker"]' ).remove();
		q( '[data-wc-empty="ticker"]' ).remove();
		const { screen, fetch } = setup();
		fetch.answers.push( () => ( { status: 200, body: { bytes: 0, limit: CONFIG.limit } } ) );
		await expect( startAt( screen ) ).resolves.toBeUndefined();
		expect( rows( 'screen' ) ).toHaveLength( 0 );
	} );

	it( 'hides each empty note once its list holds items or a draft, and only then', async () => {
		const { screen, fetch } = setup( { list: [ item( 1, 'image' ) ] } );
		await startAt( screen );
		expect( q( '[data-wc-empty="ticker"]' ).hidden ).toBe( false );
		expect( q( '[data-wc-empty="music"]' ).hidden ).toBe( false );
		fetch.answers.push( () => ( { status: 200, body: listing( LIST ) } ) );
		await screen.choose( 1 );
		expect( q( '[data-wc-empty="music"]' ).hidden ).toBe( true );

		const empty = setup( { list: [] } );
		await startAt( empty.screen );
		q( '[data-wc-draft="page"]' ).click();
		await empty.screen.choose( 1 );
		expect( q( '[data-wc-empty="screen"]' ).hidden ).toBe( true, 'A draft open fills the list.' );
	} );

	it( 'measures against the site\'s limit, or the page\'s, and redraws the usage from its pattern', async () => {
		const { screen, fetch } = setup();
		fetch.answers.push( () => ( { status: 200, body: listing( LIST, { limit: 0 } ) } ) );
		await startAt( screen );
		expect( q( '[data-wc-usage]' ).textContent ).toBe( '8 MB of 1,024 MB' );
		fetch.answers.push( () => ( { status: 200, body: listing( LIST, { bytes: 3 * MB } ) } ) );
		await screen.choose( 1 );
		expect( q( '[data-wc-usage]' ).textContent ).toBe( '3 MB of 1,024 MB' );
	} );

	it( 'writes sizes in the browser\'s language where the page names none', async () => {
		document.documentElement.lang = '';
		const { screen } = setup();
		await startAt( screen );
		expect( rows( 'screen' )[ 0 ].querySelector( '[data-wc-size]' ).textContent ).toBe( '2 MB' );
	} );

	it( 'names an item by its artist alone, and shows no size, privacy or panels it lacks', async () => {
		const { screen } = setup( { list: [ item( 1, 'music', { title: '', url: '', track_artist: 'Band' } ), item( 2, 'page', { panels_only: false } ) ] } );
		await startAt( screen );
		expect( rows( 'music' )[ 0 ].querySelector( '[data-wc-title]' ).textContent ).toBe( 'Band' );
		const page = rows( 'screen' )[ 0 ];
		expect( page.querySelector( '[data-wc-size]' ).textContent ).toBe( '' );
		expect( page.querySelector( '[data-wc-protect]' ).hidden ).toBe( false );
		expect( page.querySelector( '[data-wc-release]' ).hidden ).toBe( true );
		expect( page.querySelector( '[data-wc-only]' ).textContent ).toBe( '' );
		expect( rows( 'music' )[ 0 ].querySelector( '[data-wc-size]' ).hidden ).toBe( false );
	} );

	it( 'keeps an item\'s rules form on the page when it is sent', async () => {
		const { screen } = setup();
		await startAt( screen );
		const form = rows( 'screen' )[ 0 ].querySelector( '[data-wc-rules]' );
		const event = new Event( 'submit', { cancelable: true } );
		form.dispatchEvent( event );
		expect( event.defaultPrevented ).toBe( true );
	} );
} );

describe( 'an item\'s rules form, where mutation found it unchecked (#802)', () => {
	const template = () => q( 'template[data-wc-item]' ).content;
	const formAt = ( list, index = 0 ) => rows( list )[ index ].querySelector( '[data-wc-rules]' );
	const field = ( form, name ) => form.elements.namedItem( name );

	afterEach( () => {
		delete window.navigator.mediaDevices;
	} );

	it( 'closes the panels-only question, and captures a page from its button', async () => {
		const getDisplayMedia = vi.fn( () => Promise.reject( Object.assign( new Error( 'no' ), { name: 'NotAllowedError' } ) ) );
		Object.defineProperty( window.navigator, 'mediaDevices', { configurable: true, get: () => ( { getDisplayMedia } ) } );
		const { screen } = setup( { list: [ item( 3, 'page', { panels_only: false } ) ] } );
		await startAt( screen );
		const li = rows( 'screen' )[ 0 ];
		const protect = li.querySelector( '[data-wc-protect]' );
		protect.click();
		expect( protect.getAttribute( 'aria-expanded' ) ).toBe( 'true' );
		li.querySelector( '[data-wc-protect-no]' ).click();
		expect( protect.getAttribute( 'aria-expanded' ) ).toBe( 'false' );
		li.querySelector( '[data-wc-picture-capture]' ).click();
		expect( getDisplayMedia ).toHaveBeenCalled();
	} );

	it( 'names a removed panel once, however many of them an item names', async () => {
		const { screen } = setup( { list: [ item( 1, 'image', { panels: '98,99' } ) ] } );
		await startAt( screen );
		expect( rows( 'screen' )[ 0 ].querySelector( '[data-wc-only]' ).textContent ).toBe( 'Only on: a removed panel' );
	} );

	it( 'draws rules forms that lack their optional fields', async () => {
		[ '[data-wc-waiting-field]', '[data-wc-card-fallback]', '[data-wc-video-ground]', '[data-wc-frequency-field]', '[data-wc-video-blur]', 'input[name="reload"]', 'input[name="video_sound"]' ].forEach( ( selector ) => template().querySelector( selector ).remove() );
		const { screen } = setup( { list: [ item( 1, 'image' ), item( 2, 'video' ), item( 3, 'page' ) ] } );
		await expect( startAt( screen ) ).resolves.toBeUndefined();
		expect( rows( 'screen' ) ).toHaveLength( 3 );
	} );

	it( 'leaves no top to the frequency where the field names none', async () => {
		template().querySelector( '[data-wc-frequency-field]' ).removeAttribute( 'data-max-more' );
		const { screen } = setup( { list: [ item( 1, 'image', { frequency: 'more', frequency_every: 3 } ) ] } );
		await startAt( screen );
		expect( field( formAt( 'screen' ), 'frequency_every' ).max ).toBe( '' );
	} );

	it( 'fills each field from the item, and the defaults where it has none', async () => {
		const { screen } = setup( { list: [
			item( 1, 'image', { caption_title: null, ends_on: '2026-03-01' } ),
			item( 2, 'video', { video_sound: 0 } ),
			item( 3, 'page', { card_image: 5 } ),
			item( 4, 'music', { track_title: 'Song', track_album: 'Album' } ),
		] } );
		await startAt( screen );
		const image = formAt( 'screen', 0 );
		expect( field( image, 'caption_title' ).value ).toBe( '' );
		expect( field( image, 'ends_on' ).value ).toBe( '2026-03-01' );
		expect( field( image, 'caption_ground' ).value ).toBe( 'band' );
		expect( field( image, 'play_when' ).value ).toBe( 'always' );
		expect( field( image, 'frequency' ).value ).toBe( 'normal' );
		expect( image.querySelector( '[data-wc-picture-label="page"]' ).hidden ).toBe( false, 'An image has no card picture to draw.' );
		expect( image.querySelector( 'input[name="post_count"]' ).closest( '[data-wc-latest]' ).hidden ).toBe( true );
		expect( image.querySelector( '[data-wc-panels-field]' ).hidden ).toBe( false );
		expect( image.querySelector( '[data-wc-panels] label' ).textContent ).toBe( ' Hall' );
		expect( field( formAt( 'screen', 1 ), 'video_sound' ).checked ).toBe( false );
		const page = formAt( 'screen', 2 );
		expect( field( page, 'card_style' ).value ).toBe( 'card' );
		expect( field( page, 'card_fallback' ).value ).toBe( 'plain' );
		expect( page.querySelector( '[data-wc-picture-preview]' ).hidden ).toBe( true, 'A picture without its address draws none.' );
		const music = formAt( 'music' );
		expect( field( music, 'track_title' ).value ).toBe( 'Song' );
		expect( field( music, 'track_album' ).value ).toBe( 'Album' );
	} );

	it( 'reads an item\'s panels and categories as whole numbers', async () => {
		const latest = item( 6, 'post', { post_categories: '39', panels: '78' } );
		const { screen } = setup( { list: [ latest ] } );
		await startAt( screen );
		const form = formAt( 'screen' );
		expect( [ ...form.querySelectorAll( 'input[name="post_categories"]' ) ].map( ( box ) => box.checked ) ).toEqual( [ false, false ] );
		expect( [ ...form.querySelectorAll( 'input[name="panels"]' ) ].map( ( box ) => box.checked ) ).toEqual( [ false, false ] );
		expect( form.querySelector( 'input[name="post_count"]' ).closest( '[data-wc-latest]' ).hidden ).toBe( false, 'Without a post of its own, the latest posts.' );
	} );
} );

describe( 'the pickers, captures, adds and moves, where mutation found them unchecked (#802)', () => {
	const template = () => q( 'template[data-wc-item]' ).content;
	const formAt = ( list, index = 0 ) => rows( list )[ index ].querySelector( '[data-wc-rules]' );

	// A media frame that hands back what is picked and records what it was asked.
	function picker( picked ) {
		const asked = [];
		const named = [];
		const media = vi.fn( ( options ) => {
			const handlers = {};
			asked.push( options );
			return {
				on: ( name, fn ) => {
					handlers[ name ] = fn;
				},
				open: () => handlers.select(),
				state: () => ( { get: ( name ) => {
					named.push( name );
					return { first: () => ( { toJSON: () => picked[ 0 ] } ), toJSON: () => picked };
				} } ),
			};
		} );
		return { media, asked, named };
	}

	afterEach( () => {
		delete window.navigator.mediaDevices;
	} );

	it( 'shows a chosen picture only with its address, and none for an address without a choice', async () => {
		const { media, asked, named } = picker( [ { id: 5 } ] );
		const { screen } = setup( { media, list: [ item( 3, 'page', { card_image: 0, card_image_url: 'https://site.test/x.jpg' } ) ] } );
		await startAt( screen );
		const form = formAt( 'screen' );
		const preview = form.querySelector( '[data-wc-picture-preview]' );
		expect( preview.hidden ).toBe( true );
		const choose = form.querySelector( '[data-wc-picture-choose]' );
		choose.textContent = '  Choose an image  ';
		choose.click();
		expect( asked[ 0 ] ).toMatchObject( { title: 'Choose an image', button: { text: 'Choose an image' }, multiple: false } );
		expect( named ).toEqual( [ 'selection' ] );
		expect( form.elements.namedItem( 'card_image' ).value ).toBe( '5' );
		expect( preview.hidden ).toBe( true );
		expect( preview.getAttribute( 'src' ) ).toBe( '' );
	} );

	it( 'chooses and removes a video\'s subtitle, and offers the choice only with the picker', async () => {
		const { media, asked, named } = picker( [ { id: 12 } ] );
		const { screen } = setup( { media, list: [ item( 2, 'video', { subtitle_id: 11, subtitle_name: 'old.vtt' } ) ] } );
		await startAt( screen );
		const form = formAt( 'screen' );
		const choose = form.querySelector( '[data-wc-subtitle-choose]' );
		expect( choose.hidden ).toBe( false );
		choose.textContent = '  Choose a subtitle file  ';
		choose.click();
		expect( asked[ 0 ] ).toMatchObject( { title: 'Choose a subtitle file', button: { text: 'Choose a subtitle file' }, multiple: false } );
		expect( named ).toEqual( [ 'selection' ] );
		expect( form.elements.namedItem( 'subtitle_id' ).value ).toBe( '12' );
		expect( form.querySelector( '[data-wc-subtitle-name]' ).textContent ).toBe( '' );

		form.querySelector( '[data-wc-subtitle-remove]' ).click();
		expect( form.elements.namedItem( 'subtitle_id' ).value ).toBe( '' );
		expect( form.querySelector( '[data-wc-subtitle-name]' ).textContent ).toBe( '' );
		expect( form.querySelector( '[data-wc-subtitle-chosen]' ).hidden ).toBe( true );

		const bare = setup( { media: null, list: [ item( 2, 'video' ) ] } );
		await startAt( bare.screen );
		const hidden = formAt( 'screen' ).querySelector( '[data-wc-subtitle-choose]' );
		expect( hidden.hidden ).toBe( true );
		expect( () => hidden.click() ).not.toThrow();
	} );

	it( 'draws a video on a page without the subtitle field', async () => {
		template().querySelector( '[data-wc-subtitles]' ).remove();
		const { screen } = setup( { list: [ item( 2, 'video', { subtitle_id: 11 } ) ] } );
		await expect( startAt( screen ) ).resolves.toBeUndefined();
	} );

	it( 'keeps the picture and says nothing captured when the site refuses the capture', async () => {
		const { stream } = shared();
		Object.defineProperty( window.navigator, 'mediaDevices', { configurable: true, get: () => ( { getDisplayMedia: () => Promise.resolve( stream ) } ) } );
		const { screen, fetch } = setup( { grab: () => Promise.resolve( new Blob( [ 'x' ] ) ), list: [ item( 3, 'page' ) ] } );
		await startAt( screen );
		fetch.answers.push( () => ( { status: 400, body: { message: 'Too big.' } } ) );
		await screen.capturePicture( item( 3, 'page' ), formAt( 'screen' ) );
		expect( q( '[data-wc-status]' ).textContent ).toBe( '' );
		expect( q( '[data-wc-error-text]' ).textContent ).toBe( 'Too big.' );
	} );

	it( 'stops adding at the first refusal, and says nothing was saved', async () => {
		const { media, named } = picker( [ { id: 31, mime: 'image/png' }, { id: 32, mime: 'image/png' } ] );
		const { screen, fetch } = setup( { media } );
		await startAt( screen );
		fetch.answers.push( () => ( { status: 400, body: { message: 'Too big.' } } ) );
		screen.pick( q( '[data-wc-add="screen"]' ) );
		await vi.waitFor( () => expect( fetch ).toHaveBeenCalledTimes( 3 ) );
		await flush();
		expect( named ).toEqual( [ 'selection' ] );
		expect( fetch.mock.calls.filter( ( [ , init ] ) => 'POST' === init.method ) ).toHaveLength( 1 );
		expect( q( '[data-wc-status]' ).textContent ).toBe( '' );
	} );

	it( 'moves nothing while a move is under way, posts the order, and says how it went', async () => {
		const { screen, fetch } = setup();
		await startAt( screen );
		q( '[data-wc-error-text]' ).textContent = 'Old.';
		let release;
		fetch.answers.push( () => new Promise( () => {} ) );
		fetch.mockImplementationOnce( () => new Promise( ( resolve ) => {
			release = resolve;
		} ) );
		const first = screen.move( screen.state().items[ 0 ], 1 );
		expect( q( '[data-wc-error-text]' ).textContent ).toBe( '' );
		expect( fetch.mock.calls[ 1 ][ 1 ].method ).toBe( 'POST' );
		await expect( screen.move( screen.state().items[ 1 ], 1 ) ).resolves.toBe( false );
		release( { ok: true, status: 200, json: () => Promise.resolve( {} ) } );
		await expect( first ).resolves.toBe( true );
		await expect( screen.move( screen.state().items[ 0 ], -1 ) ).resolves.toBe( false );
		fetch.answers.length = 0;
		fetch.answers.push( () => ( { status: 400, body: { message: 'No.' } } ) );
		await expect( screen.move( screen.state().items[ 1 ], 1 ) ).resolves.toBe( false );
	} );

	it( 'moves without the focus unless a button moved it', async () => {
		const { screen } = setup();
		await startAt( screen );
		document.body.focus();
		await screen.move( screen.state().items[ 0 ], 1 );
		expect( document.activeElement ).toBe( document.body );
	} );

	it( 'moves an item whose list or row the page left out', async () => {
		const { screen } = setup();
		await startAt( screen );
		q( '[data-wc-list="music"]' ).remove();
		await expect( screen.move( screen.state().items[ 3 ], 1, {} ) ).resolves.toBe( true );
		rows( 'screen' )[ 0 ].remove();
		await expect( screen.move( screen.state().items[ 0 ], 1, {} ) ).resolves.toBe( true );
	} );
} );

describe( 'the posts, drafts, menu and location, where mutation found them unchecked (#802)', () => {
	const postForm = ( html ) => {
		const form = document.createElement( 'form' );
		form.innerHTML = html;
		document.body.appendChild( form );
		return form;
	};
	const SOURCES = '<div data-wc-source="latest"><input name="post_count"></div><div data-wc-source="one"><select data-wc-post-select></select></div><p data-wc-post-none hidden></p>';

	afterEach( () => {
		vi.useRealTimers();
	} );

	it( 'shows the latest posts where the form names no source, or an empty one', async () => {
		const { screen } = setup();
		await startAt( screen );
		const bare = postForm( SOURCES );
		screen.source( bare );
		expect( bare.querySelector( '[data-wc-source="latest"]' ).hidden ).toBe( false );
		const blank = postForm( `<input type="hidden" name="source" value="">${ SOURCES }` );
		screen.source( blank );
		expect( blank.querySelector( '[data-wc-source="latest"]' ).hidden ).toBe( false );
	} );

	it( 'searches once for one post, not again while it has choices', async () => {
		const { screen, fetch } = setup();
		await startAt( screen );
		const form = postForm( `<input type="hidden" name="source" value="one">${ SOURCES }` );
		form.querySelector( 'select' ).append( new Option( 'A', '1' ) );
		screen.source( form );
		expect( fetch ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'searches an address with a query of its own, or on plain http', async () => {
		const answer = { status: 200, body: [] };
		const one = setup( { config: { search: 'https://site.test/?rest_route=/wp/v2/search' } } );
		await startAt( one.screen );
		one.fetch.answers.push( () => answer );
		await one.screen.search( postForm( SOURCES ), 'x' );
		expect( one.fetch.mock.calls[ 1 ][ 0 ] ).toBe( 'https://site.test/?rest_route=/wp/v2/search&type=post&subtype=post,page&per_page=20&search=x&_locale=user' );

		const two = setup( { config: { search: 'http://site.test/wp-json/wp/v2/search' } } );
		await startAt( two.screen );
		two.fetch.answers.push( () => answer );
		await two.screen.search( postForm( SOURCES ), 'x' );
		expect( two.fetch.mock.calls[ 1 ][ 0 ] ).toMatch( /^http:\/\/site\.test\/wp-json\/wp\/v2\/search\?/ );
	} );

	it( 'keeps the choices of a refused search, reads a strange answer as none, and plain titles', async () => {
		const { screen, fetch } = setup();
		await startAt( screen );
		const form = postForm( SOURCES );
		const select = form.querySelector( 'select' );
		select.append( new Option( 'A', '1' ) );
		fetch.answers.push( () => ( { status: 403, body: { message: 'No.' } } ) );
		await screen.search( form, 'x' );
		expect( select.options ).toHaveLength( 1 );

		fetch.answers.push( () => ( { status: 200, body: { id: 1 } } ) );
		await screen.search( form, 'x' );
		expect( select.options ).toHaveLength( 0 );

		fetch.answers.push( () => ( { status: 200, body: [ { id: 4, title: null }, { id: 5, title: '  Fair  ' } ] } ) );
		await screen.search( form, 'x' );
		expect( [ ...select.options ].map( ( option ) => option.textContent ) ).toEqual( [ '', 'Fair' ] );
		expect( form.querySelector( '[data-wc-post-none]' ).hidden ).toBe( true );
	} );

	it( 'searches the trimmed words typed', async () => {
		vi.useFakeTimers();
		const { screen, fetch } = setup();
		await startAt( screen );
		fetch.answers.push( () => ( { status: 200, body: [] } ) );
		const form = screen.draft( 'one' );
		await vi.advanceTimersByTimeAsync( 0 );
		const box = form.querySelector( '[data-wc-post-search]' );
		box.value = '  fair  ';
		box.dispatchEvent( new Event( 'input' ) );
		fetch.answers.push( () => ( { status: 200, body: [] } ) );
		await vi.advanceTimersByTimeAsync( 300 );
		expect( fetch.mock.calls[ 2 ][ 0 ] ).toContain( '&search=fair&' );
	} );

	it( 'adds one post with no post chosen as an empty choice, its marks cleared first', async () => {
		const { screen, fetch } = setup();
		await startAt( screen );
		const form = screen.draft( 'one' );
		await flush();
		const select = form.querySelector( '[data-wc-post-select]' );
		select.replaceChildren();
		select.disabled = false;
		select.setAttribute( 'aria-invalid', 'true' );
		fetch.answers.push( () => new Promise( () => {} ) );
		screen.addPosts( form );
		expect( select.hasAttribute( 'aria-invalid' ) ).toBe( false );
		await flush();
		const posted = fetch.mock.calls.findIndex( ( [ , init ] ) => 'POST' === init.method );
		expect( fetch.body( posted ).post_id ).toBe( '' );
	} );

	it( 'opens the add menu on its first choice, and closes it without moving the focus', async () => {
		const { screen } = setup();
		await startAt( screen );
		document.body.focus();
		screen.menu( false );
		expect( document.activeElement ).toBe( document.body );
		q( '[data-wc-add-options]' ).replaceChildren();
		expect( () => screen.menu( true ) ).not.toThrow();
		q( '[data-wc-add-menu]' ).remove();
		expect( () => screen.menu( true ) ).not.toThrow();
	} );

	it( 'opens no draft of an unknown kind, keeps a draft from leaving the page, and drafts with nothing to focus', async () => {
		const { screen } = setup();
		await startAt( screen );
		expect( screen.draft( 'nothing' ) ).toBeNull();
		q( '[data-wc-error-text]' ).textContent = 'Old.';
		const form = screen.draft( 'page' );
		expect( q( '[data-wc-error-text]' ).textContent ).toBe( '' );
		const event = new Event( 'submit', { cancelable: true } );
		form.dispatchEvent( event );
		expect( event.defaultPrevented ).toBe( true );
		q( 'template[data-wc-draft-template="figures"]' ).content.querySelector( 'input[name="caption_title"]' ).remove();
		expect( screen.draft( 'figures' ) ).not.toBeNull();
		q( '[data-wc-ticker-drafts]' ).remove();
		expect( () => screen.cancel() ).not.toThrow();
	} );

	it( 'clears the error before protecting, removing or choosing a location', async () => {
		const { screen } = setup();
		await startAt( screen );
		const cleared = async ( run ) => {
			q( '[data-wc-error-text]' ).textContent = 'Old.';
			const done = run();
			expect( q( '[data-wc-error-text]' ).textContent ).toBe( '' );
			await done;
		};
		await cleared( () => screen.protect( LIST[ 0 ] ) );
		await cleared( () => screen.remove( LIST[ 0 ] ) );
		await cleared( () => screen.choose( 1 ) );
	} );

	it( 'shows the music\'s own play order, and chooses a location on a page without the order or the prompt', async () => {
		const locations = [ { id: 1, name: 'Reception', panels: [], order: 'sequential', music: 'random' }, { id: 2, name: 'Library', panels: [] } ];
		const { screen } = setup( { config: { locations } } );
		await startAt( screen );
		expect( q( '[data-wc-play-order="music"]' ).value ).toBe( 'random' );
		expect( q( '[data-wc-play-order="screen"]' ).value ).toBe( 'sequential' );
		q( '[data-wc-play-order="music"]' ).remove();
		q( '[data-wc-location-prompt]' ).remove();
		await expect( screen.choose( 2 ) ).resolves.toBeUndefined();
	} );
} );

describe( 'copy, play order and start, where mutation found them unchecked (#802)', () => {
	const COPY = `<div data-wc-needs-location data-wc-copy hidden>
		<fieldset data-wc-copy-targets><legend>Copy to</legend></fieldset>
		<input type="radio" name="copy_mode" value="add" checked data-wc-copy-mode>
		<input type="radio" name="copy_mode" value="replace" data-wc-copy-mode>
		<input type="checkbox" data-wc-copy-orders>
		<button type="button" data-wc-copy-go>Copy</button>
		<div data-wc-copy-confirm hidden><button type="button" data-wc-copy-yes>Replace</button><button type="button" data-wc-copy-no>Cancel</button></div>
	</div>
	<span hidden data-wc-string="copied">Copied.</span>
	<span hidden data-wc-string="copy_none">Choose one.</span>`;
	const places = () => [
		{ id: 1, name: 'Reception', order: 'random', music: 'random', panels: [] },
		{ id: 2, name: 'Library', order: 'sequential', music: 'sequential', panels: [] },
		{ id: 3, name: 'Annex', order: 'sequential', music: 'sequential', panels: [] },
	];
	const tick = ( id ) => {
		q( `[data-wc-copy-targets] input[value="${ id }"]` ).checked = true;
	};

	beforeEach( () => {
		q( '[data-wc-content]' ).insertAdjacentHTML( 'beforeend', COPY );
	} );

	afterEach( () => {
		delete window.waitcastContent;
		delete window.wp;
		delete window.WaitCast;
	} );

	it( 'names each other location as a copy target, and closes the question on a new location', async () => {
		const { screen } = setup( { config: { locations: places() } } );
		await startAt( screen );
		const input = q( '[data-wc-copy-targets] input' );
		expect( input.name ).toBe( 'copy_to' );
		expect( input.parentNode.textContent ).toBe( ' Library' );
		tick( 2 );
		q( '[data-wc-copy-mode][value="replace"]' ).checked = true;
		expect( await screen.copy( false ) ).toBe( false );
		expect( q( '[data-wc-copy-confirm]' ).hidden ).toBe( false );
		await screen.choose( 2 );
		expect( q( '[data-wc-copy-confirm]' ).hidden ).toBe( true );
	} );

	it( 'answers whether it copied, posts it, clears the error and carries the order of the location chosen', async () => {
		const locations = places();
		const { screen, fetch } = setup( { config: { locations } } );
		await startAt( screen );
		await screen.choose( 2 );
		expect( await screen.copy( false ) ).toBe( false );
		tick( 3 );
		q( '[data-wc-copy-orders]' ).checked = true;
		fetch.answers.push( () => ( { status: 200, body: { copied: [] } } ) );
		const done = screen.copy( false );
		expect( q( '[data-wc-error-text]' ).textContent ).toBe( '' );
		expect( await done ).toBe( true );
		expect( fetch.mock.calls[ fetch.mock.calls.length - 1 ][ 1 ].method ).toBe( 'POST' );
		expect( [ locations[ 2 ].order, locations[ 2 ].music ] ).toEqual( [ 'sequential', 'sequential' ] );
	} );

	it( 'gives the Copy focus back when the question is cancelled', async () => {
		const { screen } = setup( { config: { locations: places() } } );
		await startAt( screen );
		tick( 2 );
		q( '[data-wc-copy-mode][value="replace"]' ).checked = true;
		q( '[data-wc-copy-go]' ).click();
		await flush();
		q( '[data-wc-copy-no]' ).click();
		expect( document.activeElement ).toBe( q( '[data-wc-copy-go]' ) );
	} );

	it( 'chooses a location on a page without the copy targets or the Copy button', async () => {
		q( '[data-wc-copy-go]' ).remove();
		const { screen } = setup( { config: { locations: places() } } );
		await startAt( screen );
		q( '[data-wc-copy-targets]' ).remove();
		await expect( screen.choose( 2 ) ).resolves.toBeUndefined();
	} );

	it( 'posts a play order and puts back the stored one when refused', async () => {
		const { screen, fetch } = setup( { config: { locations: places() } } );
		await startAt( screen );
		await screen.choose( 2 );
		const order = q( '[data-wc-play-order="screen"]' );
		order.value = 'random';
		q( '[data-wc-error-text]' ).textContent = 'Old.';
		fetch.answers.push( () => ( { status: 400, body: { message: 'No.' } } ) );
		const done = screen.playOrder( 'screen', 'random' );
		expect( q( '[data-wc-error-text]' ).textContent ).toBe( '' );
		await done;
		expect( fetch.mock.calls[ fetch.mock.calls.length - 1 ][ 1 ].method ).toBe( 'POST' );
		expect( order.value ).toBe( 'sequential' );
	} );

	it( 'says there is nowhere to go without a list of locations, and starts on the prompt', async () => {
		const { screen } = setup( { config: { locations: undefined } } );
		await screen.start();
		expect( q( '[data-wc-none]' ).hidden ).toBe( false );
		expect( q( '[data-wc-screen]' ).hidden ).toBe( true );

		document.body.innerHTML = MARKUP;
		const two = setup();
		await two.screen.start();
		expect( q( '[data-wc-location]' ).selectedIndex ).toBe( 0 );
	} );

	it( 'closes the menu on picking files, and on Escape only while it is open', async () => {
		const { screen } = setup();
		await startAt( screen );
		const button = q( '[data-wc-add-menu]' );
		button.click();
		const press = ( key ) => document.dispatchEvent( new KeyboardEvent( 'keydown', { key, bubbles: true } ) );
		press( 'a' );
		expect( q( '[data-wc-add-options]' ).hidden ).toBe( false );
		q( '[data-wc-add="screen"]' ).click();
		expect( q( '[data-wc-add-options]' ).hidden ).toBe( true );
		const elsewhere = document.createElement( 'input' );
		document.body.appendChild( elsewhere );
		elsewhere.focus();
		press( 'Escape' );
		expect( document.activeElement ).toBe( elsewhere );
	} );

	it( 'starts on a page without the add menu', async () => {
		q( '[data-wc-add-menu]' ).remove();
		const { screen } = setup();
		await expect( startAt( screen ) ).resolves.toBeUndefined();
	} );

	it( 'boots with the media library the page offers', async () => {
		window.WaitCast = { contentKinds: require( '../../assets/js/admin-content-kinds.js' ), adminRest: require( '../../assets/js/admin-rest.js' ) };
		window.waitcastContent = { ...CONFIG, locations: [ CONFIG.locations[ 0 ] ] };
		const media = fakeMedia( [] );
		window.wp = { media };
		const saved = window.fetch;
		window.fetch = fakeFetch();
		try {
			runInThisContext( readFileSync( path, 'utf8' ), { filename: path } );
			await flush();
			q( '[data-wc-add="screen"]' ).click();
			expect( media ).toHaveBeenCalled();
		} finally {
			window.fetch = saved;
		}
	} );
} );

describe( 'the last of the rules form, where mutation found it unchecked (#802)', () => {
	afterEach( () => {
		delete window.navigator.mediaDevices;
		vi.restoreAllMocks();
	} );

	it( 'draws a video on a page that has the blur but not the fit', async () => {
		q( 'template[data-wc-item]' ).content.querySelectorAll( 'input[name="video_fit"]' ).forEach( ( input ) => input.remove() );
		const { screen } = setup( { list: [ item( 2, 'video' ) ] } );
		await expect( startAt( screen ) ).resolves.toBeUndefined();
	} );

	it( 'shows no address for a picture not chosen, and reads a form without a kind as a page', async () => {
		const { screen } = setup( { list: [ item( 3, 'page' ) ] } );
		await startAt( screen );
		const form = rows( 'screen' )[ 0 ].querySelector( '[data-wc-rules]' );
		screen.picture( form, 0, 'https://site.test/x.jpg' );
		expect( form.querySelector( '[data-wc-picture-preview]' ).getAttribute( 'src' ) ).toBe( '' );
		form.removeAttribute( 'data-wc-item-kind' );
		screen.picture( form, 0, '' );
		expect( form.querySelector( '[data-wc-picture-label="page"]' ).hidden ).toBe( false );
		expect( form.querySelector( '[data-wc-picture-label="link"]' ).hidden ).toBe( true );
	} );

	it( 'captures through its own video element where the page gives no grab', async () => {
		const stream = { getTracks: () => [] };
		Object.defineProperty( window.navigator, 'mediaDevices', { configurable: true, get: () => ( { getDisplayMedia: () => Promise.resolve( stream ) } ) } );
		const { screen } = setup( { list: [ item( 3, 'page' ) ] } );
		await startAt( screen );
		const made = [];
		const create = document.createElement.bind( document );
		vi.spyOn( document, 'createElement' ).mockImplementation( ( tag ) => {
			made.push( tag );
			return create( tag );
		} );
		screen.capturePicture( item( 3, 'page' ), rows( 'screen' )[ 0 ].querySelector( '[data-wc-rules]' ) );
		await flush();
		expect( made ).toContain( 'video' );
	} );
} );
