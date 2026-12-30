<?php
/**
 * What a location's panels play.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Model;

use WaitCast\Content\PageCapture;
use WaitCast\Content\Kinds;
use WaitCast\Content\Media;
use WaitCast\Content\Streams;
use WaitCast\Content\Subtitles;
use WaitCast\Content\TickerFeeds;
use WaitCast\Database\Schema;
use WaitCast\Database\TableRepository;
use WP_Error;

/**
 * One item of a location's content (#32): an image, a video or a piece of
 * music from the Media Library, a web page by its address, or the site's
 * posts (#100).
 *
 * With nothing but a kind and a file, an item plays every day, all day, on
 * every panel of its location, in `position` order; that is the simple case
 * the epic asks to be immediate. The rules narrow it: a date range and a time
 * window on the wall clock (Category B: no timezone semantics), weekdays as a
 * bitmask (bit N is `date( 'w' )` N, so 127 is every day), and a list of the
 * location's panels. A time window runs from `time_from` up to, not
 * including, `time_to`, and never crosses midnight.
 *
 * `duration` is the seconds an image or a page shows, NULL for its kind's
 * default; a video and a piece of music last as long as their file. `reload`
 * reloads a page every so many seconds, 0 for never.
 *
 * A posts item names one published post (`post_id`), or asks for the latest
 * `post_count` posts, 1 to POST_COUNT_MAX, of the categories in
 * `post_categories` (empty for every category), after skipping the newest
 * `post_offset`, 0 to POST_OFFSET_MAX, so items in one list can follow on
 * from each other (#174), and published in the last `post_days`, 1 to
 * POST_DAYS_MAX, 0 for any age (#178); `post_show` is a bitmask of
 * what the card shows besides the title and the QR: SHOW_EXCERPT (on by
 * default), SHOW_DATE and SHOW_CATEGORY. `duration` is each post's time.
 *
 * An image's `image_fit` is `contain` (whole, with bars) or `cover` (fills
 * the screen, cropped), and its `caption_title` and `caption_text`, plain,
 * lie over it at `caption_place`, so one background carries different
 * messages (#176); every other kind keeps their defaults. A video's is
 * `blur` (whole, over a blurred copy of itself that fills the screen, the
 * default for a new video), `frame` (the same, drawn from the video's frame
 * about once a second instead of a second copy playing, for a weak panel,
 * #496), `contain` or `cover` (#494).
 *
 * A link card (#180) is an address of any site (`url`), shown as a card with
 * a title (`caption_title`, required) and a text (`caption_text`) and the
 * address's QR; it reuses an image's text columns rather than adding its own.
 *
 * `play_when` ties an item to its location's state (#189): `always`, or
 * `open` while it issues tickets, `empty` and `busy` while it does with
 * nobody waiting or with at least `waiting_min` (1 to WAITING_MAX, 0 for
 * every other rule) waiting, `before` and `after` in the hour around the
 * hours, and `closed` whenever it does not issue. The panel's player
 * decides, from the board's `phase` and `waiting`.
 *
 * A video's `video_sound` plays its sound (#188), pausing the music while
 * it plays; off, the video plays muted as every other one. No other kind
 * takes it.
 *
 * A countdown (#196) counts to `countdown_at`, a wall-clock date and time
 * in the site's timezone, under its `caption_title` (required), with its
 * `caption_text` under the count, showing the units `countdown_show` names
 * (COUNTDOWN_SHOW), over its `card_image` when it has one. No other kind
 * takes the two columns.
 *
 * A text-only item (#475) is its `caption_title` (required) and its
 * `caption_text`, on the panel's colours, with no file and no address.
 *
 * A headlines ticker (#476) reads the latest posts as a posts item does
 * (`post_count`, `post_offset`, `post_days`, `post_categories`, never a
 * `post_id`) and scrolls their titles under the stage, outside the screen
 * list: it takes no `duration` and plays at the normal frequency. Its
 * `ticker_source` (#648) reads the site's posts, up to FEEDS_MAX outside
 * RSS or Atom feeds (`ticker_feeds`, JSON of `url` and an optional `name`),
 * or both; the site reads the feeds every `ticker_every` minutes
 * (FEED_EVERY_RANGE) and the panel never reaches them ({@see TickerFeeds}).
 * The post columns count, skip and age the feeds' titles too, each feed on
 * its own. `ticker_site` names the site's posts, empty for the site's name,
 * and `ticker_show` adds the source's name (TICKER_SOURCE) and the age
 * (TICKER_AGE) to each title. `ticker_order` (#675) orders the titles of
 * several sources by date, alternating the sources or one source at a
 * time; `ticker_under` keeps the ticker to every item of the screen list,
 * to the kinds in `ticker_kinds` or to the items in `ticker_items`; and
 * `ticker_on` / `ticker_off` alternate it with the other tickers, visible
 * for so many passes of its titles and out for so many, both 0 for never.
 * Every other kind keeps the defaults.
 *
 * `frequency` (#198) plays an item of the screen list more often than its
 * turn, every `frequency_every` other items (FREQUENCY_MORE_RANGE), or less
 * often, in one round out of `frequency_every` (FREQUENCY_LESS_RANGE);
 * `normal` keeps it to once a round with `frequency_every` 0. The music
 * takes no frequency. The panel's player builds the rounds.
 *
 * A page's `card_image` is the Media Library image its card shows in place of
 * the page's own picture (#154), NULL for the page's; a link card's is its
 * only picture, NULL for none; a countdown's is its background, NULL for
 * none. No other kind takes one.
 *
 * `caption_ground` is what an image's text lies on (#472): `band`, a band in
 * the panel's colours, or `fade`, a dark gradient under white text.
 * `card_style` draws a post, link or page card beside its picture (`card`)
 * or over it (`over`); `card_fallback` says what `over` does when the item
 * has no picture of its own: the plain card (`plain`) or the default post
 * image (`default`). Every other kind keeps the three defaults.
 *
 * A video takes `caption_title`, `caption_text` and `caption_ground` too
 * (#473), as a lower third, and `caption_show` says when: `start` for the
 * first seconds, `whole` for the whole video, or `card` as an opening card
 * over the still first frame before it plays, which adds to its time. Every
 * other kind keeps `start`.
 *
 * An agenda (#477) lists the coming events of Free Form Certificate's
 * public audience calendars, read through its `ffc_audience_api` contract
 * ({@see Agenda}): the calendars in `agenda_schedules` (at least one), the
 * spaces in `agenda_spaces` and the audiences in `agenda_audiences` (empty
 * for every one), over the next `agenda_days`, 1 to AGENDA_DAYS_MAX, today
 * included, at most `agenda_count` events, 1 to AGENDA_COUNT_MAX, under its
 * `caption_title` (required); `agenda_show` is a bitmask of what an event
 * shows besides its time and title: AGENDA_SPACE and AGENDA_AUDIENCE. Every
 * other kind keeps the defaults.
 *
 * A video's `subtitle_id` is a WebVTT file of the Media Library (#474),
 * drawn in `subtitle_color` (white or yellow) at `subtitle_size`, and
 * `subtitle_when` it plays `always` or only when its sound is off (`muted`).
 * Every other kind keeps NULL and the three defaults.
 * A capture it stops showing, replaced or with its item removed, is let go
 * ({@see PageCapture::release()}).
 *
 * @phpstan-type Item array{id: int, location_id: int, kind: string, attachment_id: int|null, url: string, position: int, duration: int|null, reload: int, starts_on: string|null, ends_on: string|null, weekdays: int, time_from: string|null, time_to: string|null, panels: string, post_id: int|null, post_count: int, post_offset: int, post_days: int, post_categories: string, post_show: int, card_image: int|null, image_fit: string, caption_title: string, caption_text: string, caption_place: string, caption_ground: string, caption_show: string, subtitle_id: int|null, subtitle_color: string, subtitle_size: string, subtitle_when: string, card_style: string, card_fallback: string, play_when: string, waiting_min: int, video_sound: int, countdown_at: string|null, countdown_show: string, stream_end: string, stream_turn: string, frequency: string, frequency_every: int, agenda_schedules: string, agenda_spaces: string, agenda_audiences: string, agenda_days: int, agenda_count: int, agenda_show: int, ticker_source: string, ticker_feeds: string, ticker_every: int, ticker_site: string, ticker_show: int, ticker_order: string, ticker_under: string, ticker_kinds: string, ticker_items: string, ticker_on: int, ticker_off: int, paused: bool}
 */
final class ContentItems extends TableRepository {

	protected const TABLE = Schema::CONTENT;

	/**
	 * What an item's dates and weekdays make of a day (#1046): it plays, its
	 * start date has not come, its end date has passed, or the day is not
	 * one of its weekdays.
	 */
	public const DAY_PLAYS = '';
	public const DAY_SOON  = 'soon';
	public const DAY_ENDED = 'ended';
	public const DAY_OFF   = 'off';

	public const KIND_IMAGE     = 'image';
	public const KIND_VIDEO     = 'video';
	public const KIND_PDF       = 'pdf';
	public const KIND_PAGE      = 'page';
	public const KIND_MUSIC     = 'music';
	public const KIND_POST      = 'post';
	public const KIND_LINK      = 'link';
	public const KIND_FIGURES   = 'figures';
	public const KIND_COUNTDOWN = 'countdown';
	public const KIND_TEXT      = 'text';
	public const KIND_TICKER    = 'ticker';
	public const KIND_AGENDA    = 'agenda';
	public const KIND_STREAM    = 'stream';
	public const KINDS          = array( self::KIND_IMAGE, self::KIND_VIDEO, self::KIND_PDF, self::KIND_PAGE, self::KIND_MUSIC, self::KIND_POST, self::KIND_LINK, self::KIND_FIGURES, self::KIND_COUNTDOWN, self::KIND_TEXT, self::KIND_TICKER, self::KIND_AGENDA, self::KIND_STREAM );

	public const AGENDA_DAYS_MAX  = 14;
	public const AGENDA_COUNT_MAX = 10;
	public const AGENDA_SPACE     = 1;
	public const AGENDA_AUDIENCE  = 2;

	public const POST_COUNT_MAX = 10;

	/**
	 * Where a headlines ticker's titles come from (#648): the site's posts,
	 * outside feeds, or both.
	 */
	public const TICKER_POSTS   = 'posts';
	public const TICKER_FEEDS   = 'feeds';
	public const TICKER_BOTH    = 'both';
	public const TICKER_SOURCES = array( self::TICKER_POSTS, self::TICKER_FEEDS, self::TICKER_BOTH );

	/**
	 * At most this many feeds per ticker, each address at most FEED_URL_MAX
	 * characters and each name FEED_NAME_MAX.
	 */
	public const FEEDS_MAX     = 5;
	public const FEED_URL_MAX  = 500;
	public const FEED_NAME_MAX = 80;

	/**
	 * Minutes between two reads of a ticker's feeds, as the maintainer set
	 * them (#648): never more often than half an hour, never less than
	 * every four hours.
	 */
	public const FEED_EVERY_RANGE = array( 30, 240 );
	public const FEED_EVERY       = 60;

	/**
	 * What a ticker shows beside each title (#648): its source's name, and
	 * how long ago it was published.
	 */
	public const TICKER_SOURCE = 1;
	public const TICKER_AGE    = 2;

	/**
	 * How a ticker orders the titles of several sources (#675): every title
	 * by its date, one title of each source in turn, or each source whole
	 * before the next.
	 */
	public const TICKER_BY_DATE   = 'date';
	public const TICKER_ALTERNATE = 'alternate';
	public const TICKER_GROUPED   = 'grouped';
	public const TICKER_ORDERS    = array( self::TICKER_BY_DATE, self::TICKER_ALTERNATE, self::TICKER_GROUPED );

	/**
	 * Which screen items a ticker runs under (#675): every one, the kinds
	 * in `ticker_kinds`, or the items in `ticker_items`.
	 */
	public const UNDER_ALL   = 'all';
	public const UNDER_KINDS = 'kinds';
	public const UNDER_ITEMS = 'items';
	public const UNDERS      = array( self::UNDER_ALL, self::UNDER_KINDS, self::UNDER_ITEMS );

	/**
	 * The passes a ticker stays visible, and stays out, when it alternates
	 * with the other tickers (#675).
	 */
	public const TICKER_PASSES = array( 1, 20 );

	public const POST_OFFSET_MAX = 30;

	public const POST_DAYS_MAX = 365;

	public const SHOW_EXCERPT  = 1;
	public const SHOW_DATE     = 2;
	public const SHOW_CATEGORY = 4;

	public const EVERY_DAY = 127;

	public const FIT_CONTAIN = 'contain';
	public const FIT_COVER   = 'cover';
	public const FIT_BLUR    = 'blur';
	public const FIT_FRAME   = 'frame';

	public const PLACES = array( 'top', 'middle', 'bottom' );

	public const GROUND_BAND = 'band';
	public const GROUND_FADE = 'fade';

	public const SHOW_START = 'start';
	public const SHOW_WHOLE = 'whole';
	public const SHOW_CARD  = 'card';

	public const SUBTITLE_WHITE  = 'white';
	public const SUBTITLE_YELLOW = 'yellow';
	public const SUBTITLE_NORMAL = 'normal';
	public const SUBTITLE_LARGE  = 'large';
	public const SUBTITLE_ALWAYS = 'always';
	public const SUBTITLE_MUTED  = 'muted';

	public const STYLE_CARD = 'card';
	public const STYLE_OVER = 'over';

	public const FALLBACK_PLAIN   = 'plain';
	public const FALLBACK_DEFAULT = 'default';

	public const CAPTION_TITLE_MAX = 80;
	public const CAPTION_TEXT_MAX  = 240;

	public const DURATION_MAX = 3600;

	public const PLAY_ALWAYS = 'always';
	public const PLAY_OPEN   = 'open';
	public const PLAY_EMPTY  = 'empty';
	public const PLAY_BUSY   = 'busy';
	public const PLAY_BEFORE = 'before';
	public const PLAY_AFTER  = 'after';
	public const PLAY_CLOSED = 'closed';
	public const PLAY_WHEN   = array( self::PLAY_ALWAYS, self::PLAY_OPEN, self::PLAY_EMPTY, self::PLAY_BUSY, self::PLAY_BEFORE, self::PLAY_AFTER, self::PLAY_CLOSED );

	public const WAITING_MAX = 99;

	public const FREQUENCY_NORMAL     = 'normal';
	public const FREQUENCY_MORE       = 'more';
	public const FREQUENCY_LESS       = 'less';
	public const FREQUENCIES          = array( self::FREQUENCY_NORMAL, self::FREQUENCY_MORE, self::FREQUENCY_LESS );
	public const FREQUENCY_MORE_RANGE = array( 2, 20 );
	public const FREQUENCY_LESS_RANGE = array( 2, 10 );

	/**
	 * What a countdown shows (#196): days; days and hours; days, hours and
	 * minutes; days to seconds; hours, minutes and seconds with the days
	 * turned into hours. Under a day every choice with days shows hours,
	 * minutes and seconds.
	 */
	public const COUNTDOWN_DAYS    = 'd';
	public const COUNTDOWN_HOURS   = 'dh';
	public const COUNTDOWN_MINUTES = 'dhm';
	public const COUNTDOWN_SECONDS = 'dhms';
	public const COUNTDOWN_CLOCK   = 'hms';
	public const COUNTDOWN_SHOW    = array( self::COUNTDOWN_DAYS, self::COUNTDOWN_HOURS, self::COUNTDOWN_MINUTES, self::COUNTDOWN_SECONDS, self::COUNTDOWN_CLOCK );

	/**
	 * When an online video ends (#652): with the video, its duration a
	 * maximum, or after its duration, playing again until then.
	 */
	public const STREAM_END_VIDEO = 'video';
	public const STREAM_END_TIME  = 'time';
	public const STREAM_ENDS      = array( self::STREAM_END_VIDEO, self::STREAM_END_TIME );

	/**
	 * What a YouTube playlist plays each time its item comes round (#732):
	 * the whole playlist, or the video after the one the panel played last.
	 */
	public const STREAM_TURN_WHOLE = 'whole';
	public const STREAM_TURN_ONE   = 'one';
	public const STREAM_TURNS      = array( self::STREAM_TURN_WHOLE, self::STREAM_TURN_ONE );

	public const RELOAD_MAX = 86400;

	protected const COLUMNS = array(
		'location_id'      => array(
			'type' => 'int',
			'ref'  => Locations::class,
		),
		'kind'             => array(
			'type'   => 'enum',
			'values' => self::KINDS,
		),
		'attachment_id'    => array(
			'type'    => 'int',
			'null'    => true,
			'default' => null,
		),
		'url'              => array(
			'type'    => 'string',
			'max'     => 500,
			'default' => '',
		),
		'position'         => array(
			'type'    => 'int',
			'range'   => array( 0, 65535 ),
			'default' => 0,
		),
		'duration'         => array(
			'type'    => 'int',
			'range'   => array( 1, self::DURATION_MAX ),
			'null'    => true,
			'default' => null,
		),
		'reload'           => array(
			'type'    => 'int',
			'range'   => array( 0, self::RELOAD_MAX ),
			'default' => 0,
		),
		'starts_on'        => array(
			'type'    => 'date',
			'null'    => true,
			'default' => null,
		),
		'ends_on'          => array(
			'type'    => 'date',
			'null'    => true,
			'default' => null,
		),
		'weekdays'         => array(
			'type'    => 'int',
			'range'   => array( 1, self::EVERY_DAY ),
			'default' => self::EVERY_DAY,
		),
		'time_from'        => array(
			'type'    => 'time',
			'null'    => true,
			'default' => null,
		),
		'time_to'          => array(
			'type'    => 'time',
			'null'    => true,
			'default' => null,
		),
		'panels'           => array(
			'type'    => 'string',
			'max'     => 255,
			'pattern' => '/^(\d+(,\d+)*)?$/',
			'default' => '',
		),
		'post_id'          => array(
			'type'    => 'int',
			'null'    => true,
			'default' => null,
		),
		'post_count'       => array(
			'type'    => 'int',
			'range'   => array( 0, self::POST_COUNT_MAX ),
			'default' => 0,
		),
		'post_offset'      => array(
			'type'    => 'int',
			'range'   => array( 0, self::POST_OFFSET_MAX ),
			'default' => 0,
		),
		'post_days'        => array(
			'type'    => 'int',
			'range'   => array( 0, self::POST_DAYS_MAX ),
			'default' => 0,
		),
		'post_categories'  => array(
			'type'    => 'string',
			'max'     => 255,
			'pattern' => '/^(\d+(,\d+)*)?$/',
			'default' => '',
		),
		'post_show'        => array(
			'type'    => 'int',
			'range'   => array( 0, self::SHOW_EXCERPT | self::SHOW_DATE | self::SHOW_CATEGORY ),
			'default' => self::SHOW_EXCERPT,
		),
		'card_image'       => array(
			'type'    => 'int',
			'null'    => true,
			'default' => null,
		),
		'image_fit'        => array(
			'type'    => 'enum',
			'values'  => array( self::FIT_CONTAIN, self::FIT_COVER, self::FIT_BLUR, self::FIT_FRAME ),
			'default' => self::FIT_CONTAIN,
		),
		'caption_title'    => array(
			'type'    => 'string',
			'max'     => self::CAPTION_TITLE_MAX,
			'default' => '',
		),
		'caption_text'     => array(
			'type'    => 'string',
			'max'     => self::CAPTION_TEXT_MAX,
			'default' => '',
		),
		'caption_place'    => array(
			'type'    => 'enum',
			'values'  => self::PLACES,
			'default' => 'bottom',
		),
		'caption_ground'   => array(
			'type'    => 'enum',
			'values'  => array( self::GROUND_BAND, self::GROUND_FADE ),
			'default' => self::GROUND_BAND,
		),
		'caption_show'     => array(
			'type'    => 'enum',
			'values'  => array( self::SHOW_START, self::SHOW_WHOLE, self::SHOW_CARD ),
			'default' => self::SHOW_START,
		),
		'subtitle_id'      => array(
			'type'    => 'int',
			'null'    => true,
			'default' => null,
		),
		'subtitle_color'   => array(
			'type'    => 'enum',
			'values'  => array( self::SUBTITLE_WHITE, self::SUBTITLE_YELLOW ),
			'default' => self::SUBTITLE_WHITE,
		),
		'subtitle_size'    => array(
			'type'    => 'enum',
			'values'  => array( self::SUBTITLE_NORMAL, self::SUBTITLE_LARGE ),
			'default' => self::SUBTITLE_NORMAL,
		),
		'subtitle_when'    => array(
			'type'    => 'enum',
			'values'  => array( self::SUBTITLE_ALWAYS, self::SUBTITLE_MUTED ),
			'default' => self::SUBTITLE_ALWAYS,
		),
		'card_style'       => array(
			'type'    => 'enum',
			'values'  => array( self::STYLE_CARD, self::STYLE_OVER ),
			'default' => self::STYLE_CARD,
		),
		'card_fallback'    => array(
			'type'    => 'enum',
			'values'  => array( self::FALLBACK_PLAIN, self::FALLBACK_DEFAULT ),
			'default' => self::FALLBACK_PLAIN,
		),
		'play_when'        => array(
			'type'    => 'enum',
			'values'  => self::PLAY_WHEN,
			'default' => self::PLAY_ALWAYS,
		),
		'waiting_min'      => array(
			'type'    => 'int',
			'range'   => array( 0, self::WAITING_MAX ),
			'default' => 0,
		),
		'video_sound'      => array(
			'type'    => 'bool',
			'default' => 0,
		),
		'countdown_at'     => array(
			'type'    => 'datetime',
			'null'    => true,
			'default' => null,
		),
		'countdown_show'   => array(
			'type'    => 'enum',
			'values'  => self::COUNTDOWN_SHOW,
			'default' => self::COUNTDOWN_DAYS,
		),
		'stream_end'       => array(
			'type'    => 'enum',
			'values'  => self::STREAM_ENDS,
			'default' => self::STREAM_END_VIDEO,
		),
		'stream_turn'      => array(
			'type'    => 'enum',
			'values'  => self::STREAM_TURNS,
			'default' => self::STREAM_TURN_WHOLE,
		),
		'frequency'        => array(
			'type'    => 'enum',
			'values'  => self::FREQUENCIES,
			'default' => self::FREQUENCY_NORMAL,
		),
		'frequency_every'  => array(
			'type'    => 'int',
			'range'   => array( 0, 20 ),
			'default' => 0,
		),
		'agenda_schedules' => array(
			'type'    => 'string',
			'max'     => 255,
			'pattern' => '/^(\d+(,\d+)*)?$/',
			'default' => '',
		),
		'agenda_spaces'    => array(
			'type'    => 'string',
			'max'     => 255,
			'pattern' => '/^(\d+(,\d+)*)?$/',
			'default' => '',
		),
		'agenda_audiences' => array(
			'type'    => 'string',
			'max'     => 255,
			'pattern' => '/^(\d+(,\d+)*)?$/',
			'default' => '',
		),
		'agenda_days'      => array(
			'type'    => 'int',
			'range'   => array( 0, self::AGENDA_DAYS_MAX ),
			'default' => 0,
		),
		'agenda_count'     => array(
			'type'    => 'int',
			'range'   => array( 0, self::AGENDA_COUNT_MAX ),
			'default' => 0,
		),
		'agenda_show'      => array(
			'type'    => 'int',
			'range'   => array( 0, self::AGENDA_SPACE | self::AGENDA_AUDIENCE ),
			'default' => self::AGENDA_SPACE | self::AGENDA_AUDIENCE,
		),
		'ticker_source'    => array(
			'type'    => 'enum',
			'values'  => self::TICKER_SOURCES,
			'default' => self::TICKER_POSTS,
		),
		'ticker_feeds'     => array(
			'type'    => 'string',
			'max'     => 4000,
			'raw'     => true,
			'default' => '',
		),
		'ticker_every'     => array(
			'type'    => 'int',
			'range'   => array( 0, self::FEED_EVERY_RANGE[1] ),
			'default' => 0,
		),
		'ticker_site'      => array(
			'type'    => 'string',
			'max'     => self::FEED_NAME_MAX,
			'default' => '',
		),
		'ticker_show'      => array(
			'type'    => 'int',
			'range'   => array( 0, self::TICKER_SOURCE | self::TICKER_AGE ),
			'default' => 0,
		),
		'ticker_order'     => array(
			'type'    => 'enum',
			'values'  => self::TICKER_ORDERS,
			'default' => self::TICKER_BY_DATE,
		),
		'ticker_under'     => array(
			'type'    => 'enum',
			'values'  => self::UNDERS,
			'default' => self::UNDER_ALL,
		),
		'ticker_kinds'     => array(
			'type'    => 'string',
			'max'     => 255,
			'pattern' => '/^([a-z]+(,[a-z]+)*)?$/',
			'default' => '',
		),
		'ticker_items'     => array(
			'type'    => 'string',
			'max'     => 255,
			'pattern' => '/^(\d+(,\d+)*)?$/',
			'default' => '',
		),
		'ticker_on'        => array(
			'type'    => 'int',
			'range'   => array( 0, self::TICKER_PASSES[1] ),
			'default' => 0,
		),
		'ticker_off'       => array(
			'type'    => 'int',
			'range'   => array( 0, self::TICKER_PASSES[1] ),
			'default' => 0,
		),
		// A paused item stays listed and downloaded, and no panel plays it (#1040).
		'paused'           => array(
			'type'    => 'bool',
			'default' => 0,
		),
	);

	/**
	 * The fits a kind may take: an image whole or cropped (#176), a video
	 * also over its own blurred copy (#494) or its blurred frame (#496),
	 * any other kind whole.
	 *
	 * @param string $kind A KIND_* value.
	 * @return list<string>
	 */
	public static function fits( string $kind ): array {
		return Kinds::value( $kind, 'fits', array( self::FIT_CONTAIN ) );
	}

	/**
	 * Insert an item; a video that names no fit plays over its own blurred
	 * copy (#494), while the column's default stays the one every other
	 * kind needs.
	 *
	 * @param array<string, mixed> $data Column => value.
	 * @return int|WP_Error The new id, or what was wrong.
	 */
	public static function insert( array $data ): int|WP_Error {
		if ( is_string( $data['kind'] ?? null ) && ! array_key_exists( 'image_fit', $data ) ) {
			$data['image_fit'] = self::fits( $data['kind'] )[0];
		}
		$id = parent::insert( $data );
		if ( is_int( $id ) ) {
			self::readFeeds( $id );
		}
		return $id;
	}

	/**
	 * Ask the site to read a ticker's feeds soon (#648), so a ticker saved
	 * with a new address shows its titles within minutes rather than at the
	 * next interval.
	 *
	 * @param int $id Item id.
	 */
	private static function readFeeds( int $id ): void {
		$item = self::find( $id );
		if ( null !== $item && Kinds::owns( $item['kind'], Kinds::COLUMNS_TICKER ) && self::TICKER_POSTS !== $item['ticker_source'] ) {
			TickerFeeds::schedule();
		}
	}

	/**
	 * Update some columns of an item, and let go of a capture its card no
	 * longer shows.
	 *
	 * @param int                  $id   Item id.
	 * @param array<string, mixed> $data Column => value.
	 * @return true|WP_Error
	 */
	public static function update( int $id, array $data ): true|WP_Error {
		$before = (int) ( self::find( $id )['card_image'] ?? 0 );
		$done   = parent::update( $id, $data );
		$after  = (int) ( self::find( $id )['card_image'] ?? 0 );
		if ( true === $done && $before > 0 && $after !== $before ) {
			PageCapture::release( $before );
		}
		if ( true === $done ) {
			self::readFeeds( $id );
		}
		return $done;
	}

	/**
	 * Delete an item, and let go of the capture its card showed.
	 *
	 * @param int $id Item id.
	 * @return true|WP_Error
	 */
	public static function delete( int $id ): true|WP_Error {
		$item = self::find( $id );
		parent::delete( $id );
		self::release( null === $item ? array() : array( $item ) );
		if ( null !== $item ) {
			self::forgetUnder( $item );
		}
		return true;
	}

	/**
	 * Take a deleted item out of the tickers of its location kept to it
	 * (#675), so a ticker never names an item that is gone; one left with
	 * none keeps its setting and shows in Needs a look.
	 *
	 * @param array<string, mixed> $item The deleted item.
	 */
	private static function forgetUnder( array $item ): void {
		$id = (int) $item['id'];
		foreach ( self::where(
			array(
				'location_id'  => (int) $item['location_id'],
				'ticker_under' => self::UNDER_ITEMS,
			)
		) as $ticker ) {
			$items = self::tickerItems( $ticker );
			if ( in_array( $id, $items, true ) ) {
				self::update( (int) $ticker['id'], array( 'ticker_items' => implode( ',', array_values( array_diff( $items, array( $id ) ) ) ) ) );
			}
		}
	}

	/**
	 * The tickers kept to items that have none left (#675): they never run,
	 * so Needs a look names them.
	 *
	 * @return list<Item>
	 */
	public static function strandedTickers(): array {
		/**
		 * The rows of this table.
		 *
		 * @var list<Item> $rows
		 */
		$rows = self::where(
			array(
				'ticker_under' => self::UNDER_ITEMS,
				'ticker_items' => '',
			)
		);
		return $rows;
	}

	/**
	 * Let go of the captures some removed items showed on their cards.
	 *
	 * @param array<int, array<string, mixed>> $items The items, already deleted.
	 */
	public static function release( array $items ): void {
		foreach ( $items as $item ) {
			PageCapture::release( (int) ( $item['card_image'] ?? 0 ) );
		}
	}

	/**
	 * A location's items, in play order.
	 *
	 * @param int $location Location id.
	 * @return list<Item>
	 */
	public static function forLocation( int $location ): array {
		$items = self::where( array( 'location_id' => $location ) );
		usort(
			$items,
			static fn( array $a, array $b ): int => array( $a['position'], $a['id'] ) <=> array( $b['position'], $b['id'] )
		);
		/**
		 * The rows of this table.
		 *
		 * @var list<Item> $items
		 */
		return $items;
	}

	/**
	 * Whether a ticker sits behind an earlier one that does not take turns
	 * (#1038): the panel keeps the strip on the first such ticker in play
	 * order (`nextTicker()` in panel-ticker.js), so this one shows only
	 * when that one cannot, outside its hours, days, panels or items. A
	 * paused ticker keeps nothing off the strip (#1040).
	 *
	 * @param array<string, mixed> $item The ticker.
	 */
	public static function tickerBehind( array $item ): bool {
		foreach ( self::forLocation( (int) $item['location_id'] ) as $other ) {
			if ( (int) $other['id'] === (int) $item['id'] ) {
				return false;
			}
			if ( Kinds::LIST_TICKERS === Kinds::value( $other['kind'], 'list' ) && 0 === (int) $other['ticker_on'] && ! $other['paused'] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * What an item's dates and weekdays make of a day (#1046), the one rule
	 * the panel's manifest and the content list both read. The time window
	 * is not part of it: an item whose window opens later still plays that
	 * day.
	 *
	 * @param array<string, mixed> $item The item.
	 * @param string               $day  The day, `Y-m-d` (Category B).
	 * @return string One of the `DAY_*` constants.
	 */
	public static function dayState( array $item, string $day ): string {
		if ( null !== $item['starts_on'] && $item['starts_on'] > $day ) {
			return self::DAY_SOON;
		}
		if ( null !== $item['ends_on'] && $item['ends_on'] < $day ) {
			return self::DAY_ENDED;
		}
		$weekday = (int) gmdate( 'w', (int) strtotime( $day . ' 00:00:00 UTC' ) );
		return 0 === ( (int) $item['weekdays'] & ( 1 << $weekday ) ) ? self::DAY_OFF : self::DAY_PLAYS;
	}

	/**
	 * The panel ids an item is limited to; empty for every panel.
	 *
	 * @param array<string, mixed> $item The item.
	 * @return list<int>
	 */
	public static function panelIds( array $item ): array {
		$panels = (string) ( $item['panels'] ?? '' );
		return '' === $panels ? array() : array_map( 'intval', explode( ',', $panels ) );
	}

	/**
	 * The category ids a posts item is limited to; empty for every category.
	 *
	 * @param array<string, mixed> $item The item.
	 * @return list<int>
	 */
	public static function categoryIds( array $item ): array {
		$ids = (string) ( $item['post_categories'] ?? '' );
		return '' === $ids ? array() : array_map( 'intval', explode( ',', $ids ) );
	}

	/**
	 * The ids of one of an agenda's lists (#477): `agenda_schedules`,
	 * `agenda_spaces` or `agenda_audiences`; empty for every one.
	 *
	 * @param array<string, mixed> $item   The item.
	 * @param string               $column The column.
	 * @return list<int>
	 */
	public static function agendaIds( array $item, string $column ): array {
		$ids = (string) ( $item[ $column ] ?? '' );
		return '' === $ids ? array() : array_map( 'intval', explode( ',', $ids ) );
	}

	/**
	 * Whether a post can show on a panel: published, public and without a
	 * password, since a panel is a public screen.
	 *
	 * @param int $post Post id.
	 */
	public static function showable( int $post ): bool {
		$row = get_post( $post );
		return $row instanceof \WP_Post && 'publish' === $row->post_status && '' === $row->post_password
			&& 'attachment' !== $row->post_type && is_post_type_viewable( $row->post_type );
	}

	/**
	 * Set the order of a location's items: the ids given come first, in that
	 * order, and the rest follow in the order they had ({@see arrange()}).
	 *
	 * @param int   $location Location id.
	 * @param int[] $ids      Item ids.
	 * @phpstan-param list<int> $ids
	 * @return true|WP_Error
	 */
	public static function reorder( int $location, array $ids ): true|WP_Error {
		return self::arrange( array( 'location_id' => $location ), $ids );
	}

	/**
	 * Why an item's frequency (#198) cannot be stored, or null: N within its
	 * mode's range, 0 for normal, and nothing on the music.
	 *
	 * @param array<string, mixed> $row The row as it would be stored.
	 */
	private static function checkFrequency( array $row ): ?string {
		$every = (int) $row['frequency_every'];
		if ( self::FREQUENCY_NORMAL === $row['frequency'] ) {
			return 0 === $every ? null : 'normal';
		}
		if ( ! Kinds::can( (string) $row['kind'], 'frequency' ) ) {
			return 'music';
		}
		$range = self::FREQUENCY_MORE === $row['frequency'] ? self::FREQUENCY_MORE_RANGE : self::FREQUENCY_LESS_RANGE;
		return $every >= $range[0] && $every <= $range[1] ? null : 'range';
	}

	/**
	 * The rules across columns: a page has an address and no file, a file
	 * item has a file that fits its kind, the dates and times are in order,
	 * and the panels are panels of the item's location.
	 *
	 * @param array<string, mixed> $row The row as it would be stored.
	 * @param int|null             $id  The row's id, null on insert.
	 */
	protected static function check( array $row, ?int $id ): ?WP_Error {
		$kind = (string) $row['kind'];
		// A headlines ticker (#476): the latest posts, outside the screen list.
		$ticker = Kinds::owns( $kind, Kinds::COLUMNS_TICKER );
		if ( Kinds::from( $kind, Kinds::SOURCE_POSTS ) && ( ( ! Kinds::can( $kind, 'single' ) && null !== $row['post_id'] ) || ( ! Kinds::can( $kind, 'duration' ) && null !== $row['duration'] ) ) ) {
			return self::invalid( null !== $row['post_id'] ? 'post_id' : 'duration' );
		}
		$error = self::checkTicker( $row, $ticker );
		if ( null !== $error ) {
			return $error;
		}
		// An agenda (#477): no file, no address, a title and its filters.
		$error = self::checkAgenda( $row, Kinds::owns( $kind, Kinds::COLUMNS_AGENDA ) );
		if ( null !== $error ) {
			return $error;
		}
		// A countdown (#196): no file, no address, a title and a moment.
		$countdown = Kinds::owns( $kind, Kinds::COLUMNS_COUNTDOWN );
		if ( ! $countdown && ( null !== $row['countdown_at'] || self::COUNTDOWN_DAYS !== $row['countdown_show'] ) ) {
			return self::invalid( 'countdown_at' );
		}
		// An online video (#652) says when it ends; nothing else does.
		if ( ! Kinds::owns( $kind, Kinds::COLUMNS_STREAM ) && self::STREAM_END_VIDEO !== $row['stream_end'] ) {
			return self::invalid( 'stream_end' );
		}
		// Only a YouTube playlist plays one video a turn (#732).
		if ( self::STREAM_TURN_WHOLE !== $row['stream_turn'] && ( ! Kinds::owns( $kind, Kinds::COLUMNS_STREAM ) || ! Streams::playlist( (string) $row['url'] ) ) ) {
			return self::invalid( 'stream_turn' );
		}
		if ( null !== $row['card_image'] && ( ! Kinds::can( $kind, 'card_image' ) || true !== Media::check( (int) $row['card_image'], self::KIND_IMAGE ) ) ) {
			return self::invalid( 'card_image' );
		}
		// An image fits whole or cropped, a video also over its own blurred
		// copy (#494), and nothing else fits at all.
		if ( ! in_array( $row['image_fit'], self::fits( $kind ), true ) ) {
			return self::invalid( 'image_fit' );
		}
		// The caption's parts a kind does not take keep their defaults: an
		// image places its text, a video carries a lower third (#473), a card
		// or a text has a title and a text, the figures and an agenda a title.
		if ( ( ! Kinds::captions( $kind, 'place' ) && 'bottom' !== $row['caption_place'] ) || ( ! Kinds::captions( $kind, 'ground' ) && self::GROUND_BAND !== $row['caption_ground'] ) ) {
			return self::invalid( 'image_fit' );
		}
		if ( ( ! Kinds::captions( $kind, 'title' ) && '' !== $row['caption_title'] ) || ( ! Kinds::captions( $kind, 'text' ) && '' !== $row['caption_text'] ) ) {
			return self::invalid( 'image_fit' );
		}
		if ( ! Kinds::captions( $kind, 'show' ) && self::SHOW_START !== $row['caption_show'] ) {
			return self::invalid( 'caption_show' );
		}
		$subtitles = Kinds::can( $kind, 'subtitles' );
		if ( null !== $row['subtitle_id'] && ( ! $subtitles || ! Subtitles::is( (int) $row['subtitle_id'] ) ) ) {
			return self::invalid( 'subtitle_id' );
		}
		if ( ! $subtitles && ( self::SUBTITLE_WHITE !== $row['subtitle_color'] || self::SUBTITLE_NORMAL !== $row['subtitle_size'] || self::SUBTITLE_ALWAYS !== $row['subtitle_when'] ) ) {
			return self::invalid( 'subtitle_color' );
		}
		// Only a card draws over its picture (#472), and the fallback means
		// something only then.
		if ( ! Kinds::can( $kind, 'card' ) && self::STYLE_CARD !== $row['card_style'] ) {
			return self::invalid( 'card_style' );
		}
		if ( self::STYLE_OVER !== $row['card_style'] && self::FALLBACK_PLAIN !== $row['card_fallback'] ) {
			return self::invalid( 'card_fallback' );
		}
		if ( 0 !== (int) $row['video_sound'] && ! Kinds::can( $kind, 'sound' ) ) {
			return self::invalid( 'video_sound' );
		}
		$frequency = self::checkFrequency( $row );
		if ( null !== $frequency ) {
			return self::invalid( 'music' === $frequency ? 'frequency' : 'frequency_every' );
		}
		if ( ( self::PLAY_BUSY === $row['play_when'] ) !== ( $row['waiting_min'] > 0 ) ) {
			return self::invalid( 'waiting_min' );
		}
		$error = self::checkSource( $row, $kind, $id );
		if ( null !== $error ) {
			return $error;
		}
		if ( null !== $row['starts_on'] && null !== $row['ends_on'] && $row['ends_on'] < $row['starts_on'] ) {
			return self::invalid( 'ends_on' );
		}
		if ( ( null === $row['time_from'] ) !== ( null === $row['time_to'] ) || ( null !== $row['time_from'] && $row['time_to'] <= $row['time_from'] ) ) {
			return self::invalid( 'time_to' );
		}
		foreach ( self::panelIds( $row ) as $panel ) {
			$device = Devices::find( $panel );
			if ( null === $device || Devices::KIND_PANEL !== $device['kind'] || $device['location_id'] !== (int) $row['location_id'] ) {
				return self::invalid( 'panels' );
			}
		}
		return null;
	}

	/**
	 * The rules of where an item's content comes from: a posts kind reads
	 * posts and names no file, a kind of its own columns names neither a file
	 * nor an address, an address is a web address, and a file fits its kind.
	 * A kind that needs a title has one, and a countdown its moment. An
	 * online video's address is a stream (#652), and a framed page's never is.
	 *
	 * @param array<string, mixed> $row  The row as it would be stored.
	 * @param string               $kind The row's kind.
	 * @param int|null             $id   The row's id, null on insert.
	 */
	private static function checkSource( array $row, string $kind, ?int $id ): ?WP_Error {
		$posts = Kinds::from( $kind, Kinds::SOURCE_POSTS );
		if ( ! $posts && ( null !== $row['post_id'] || 0 !== $row['post_count'] || 0 !== $row['post_offset'] || 0 !== $row['post_days'] || '' !== $row['post_categories'] ) ) {
			return self::invalid( 'post_id' );
		}
		$untitled = Kinds::can( $kind, 'title' ) && '' === trim( (string) $row['caption_title'] );
		if ( $posts ) {
			return self::checkPosts( $row );
		}
		if ( Kinds::from( $kind, Kinds::SOURCE_NONE ) ) {
			if ( '' !== $row['url'] || null !== $row['attachment_id'] ) {
				return self::invalid( 'attachment_id' );
			}
			if ( $untitled ) {
				return self::invalid( 'caption_title' );
			}
			if ( Kinds::owns( $kind, Kinds::COLUMNS_COUNTDOWN ) && null === $row['countdown_at'] ) {
				return self::invalid( 'countdown_at' );
			}
			return null;
		}
		if ( Kinds::from( $kind, Kinds::SOURCE_URL ) ) {
			$url = (string) $row['url'];
			if ( null !== $row['attachment_id'] || '' === $url || esc_url_raw( $url, array( 'http', 'https' ) ) !== $url ) {
				return self::invalid( 'url' );
			}
			if ( Kinds::owns( $kind, Kinds::COLUMNS_STREAM ) ) {
				// The stream is reached once, when its address changes, so a
				// gateway switched off never blocks another edit of the item.
				$stored = null === $id ? null : self::find( $id );
				return Streams::check( $url, null === $stored || $stored['url'] !== $url );
			}
			if ( Kinds::can( $kind, 'preview' ) && null !== Streams::parse( $url ) ) {
				// A framed page never ends with a video: an online video does.
				return new WP_Error(
					'waitcast_invalid',
					__( 'This is a video address (YouTube, Vimeo or an HLS stream): add it as an Online video, which ends with the video, instead of a Web page.', 'waitcast' ),
					array(
						'status' => 400,
						'column' => 'url',
					)
				);
			}
			return $untitled ? self::invalid( 'caption_title' ) : null;
		}
		if ( '' !== $row['url'] || null === $row['attachment_id'] ) {
			return self::invalid( 'attachment_id' );
		}
		$media = Media::check( (int) $row['attachment_id'], $kind );
		return $media instanceof WP_Error ? $media : null;
	}

	/**
	 * The rules of an agenda's columns (#477): an agenda names a calendar,
	 * its days and its count, and every other kind keeps the defaults. The
	 * ids are not checked against Free Form Certificate: a calendar it no
	 * longer answers is left out when the events are read, so an item stays
	 * editable while the other plugin is off.
	 *
	 * @param array<string, mixed> $row    The row as it would be stored.
	 * @param bool                 $agenda Whether the row is an agenda.
	 */
	private static function checkAgenda( array $row, bool $agenda ): ?WP_Error {
		if ( ! $agenda ) {
			foreach ( array( 'agenda_schedules', 'agenda_spaces', 'agenda_audiences', 'agenda_days', 'agenda_count', 'agenda_show' ) as $column ) {
				if ( self::COLUMNS[ $column ]['default'] !== $row[ $column ] ) {
					return self::invalid( $column );
				}
			}
			return null;
		}
		if ( '' === $row['agenda_schedules'] ) {
			return self::invalid( 'agenda_schedules' );
		}
		if ( $row['agenda_days'] < 1 ) {
			return self::invalid( 'agenda_days' );
		}
		if ( $row['agenda_count'] < 1 ) {
			return self::invalid( 'agenda_count' );
		}
		return null;
	}

	/**
	 * The rules of a ticker's own columns (#648): a ticker that reads feeds
	 * names one to FEEDS_MAX of them and how often they are read; one that
	 * reads only feeds has no categories and no site name; every other kind
	 * keeps the defaults.
	 *
	 * @param array<string, mixed> $row    The row as it would be stored.
	 * @param bool                 $ticker Whether the row is a ticker.
	 */
	private static function checkTicker( array $row, bool $ticker ): ?WP_Error {
		if ( ! $ticker ) {
			foreach ( array( 'ticker_source', 'ticker_feeds', 'ticker_every', 'ticker_site', 'ticker_show', 'ticker_order', 'ticker_under', 'ticker_kinds', 'ticker_items', 'ticker_on', 'ticker_off' ) as $column ) {
				if ( self::COLUMNS[ $column ]['default'] !== $row[ $column ] ) {
					return self::invalid( $column );
				}
			}
			return null;
		}
		$error = self::checkPlacement( $row );
		if ( null !== $error ) {
			return $error;
		}
		$posts = self::TICKER_FEEDS !== $row['ticker_source'];
		if ( self::TICKER_POSTS === $row['ticker_source'] ) {
			if ( '' !== $row['ticker_feeds'] ) {
				return self::invalid( 'ticker_feeds' );
			}
			return 0 === $row['ticker_every'] ? null : self::invalid( 'ticker_every' );
		}
		if ( null === self::feeds( $row ) ) {
			return self::invalid( 'ticker_feeds' );
		}
		// The column caps it at the top (FEED_EVERY_RANGE[1]); feeds ask for a floor too.
		if ( $row['ticker_every'] < self::FEED_EVERY_RANGE[0] ) {
			return self::invalid( 'ticker_every' );
		}
		if ( ! $posts && ( '' !== $row['post_categories'] || '' !== $row['ticker_site'] ) ) {
			return self::invalid( '' !== $row['post_categories'] ? 'post_categories' : 'ticker_site' );
		}
		return null;
	}

	/**
	 * Where a ticker runs and how it alternates (#675): kept to kinds, it
	 * names one or more kinds a ticker may run under, each once; kept to
	 * items, it names items of its own location's screen list that a ticker
	 * may run under, each once, and may name none, which is what deleting
	 * the last of them leaves ({@see self::delete()}) and what Needs a look
	 * reports; otherwise both lists stay empty. Alternating takes a number
	 * of passes visible and out within TICKER_PASSES, both or neither.
	 *
	 * @param array<string, mixed> $row The ticker as it would be stored.
	 */
	private static function checkPlacement( array $row ): ?WP_Error {
		$kinds = '' === $row['ticker_kinds'] ? array() : explode( ',', (string) $row['ticker_kinds'] );
		$items = self::tickerItems( $row );
		if ( self::UNDER_KINDS !== $row['ticker_under'] && array() !== $kinds ) {
			return self::invalid( 'ticker_kinds' );
		}
		if ( self::UNDER_ITEMS !== $row['ticker_under'] && array() !== $items ) {
			return self::invalid( 'ticker_items' );
		}
		if ( self::UNDER_KINDS === $row['ticker_under'] && ( array() === $kinds || count( array_unique( $kinds ) ) !== count( $kinds ) || array() !== array_diff( $kinds, Kinds::underHeadlines() ) ) ) {
			return self::invalid( 'ticker_kinds' );
		}
		if ( count( array_unique( $items ) ) !== count( $items ) ) {
			return self::invalid( 'ticker_items' );
		}
		foreach ( $items as $id ) {
			$item = self::find( $id );
			if ( null === $item || (int) $item['location_id'] !== (int) $row['location_id'] || ! Kinds::can( (string) $item['kind'], 'headlines' ) ) {
				return self::invalid( 'ticker_items' );
			}
		}
		$on  = (int) $row['ticker_on'];
		$off = (int) $row['ticker_off'];
		if ( ( 0 === $on ) !== ( 0 === $off ) || ( 0 !== $on && ( $on < self::TICKER_PASSES[0] || $off < self::TICKER_PASSES[0] ) ) ) {
			return self::invalid( 0 === $on ? 'ticker_on' : 'ticker_off' );
		}
		return null;
	}

	/**
	 * The items a ticker is kept to (#675), in the order it names them;
	 * empty when it is not kept to items.
	 *
	 * @param array<string, mixed> $item The ticker or the row.
	 * @return list<int>
	 */
	public static function tickerItems( array $item ): array {
		$ids = (string) ( $item['ticker_items'] ?? '' );
		return '' === $ids ? array() : array_map( 'intval', explode( ',', $ids ) );
	}

	/**
	 * The kinds a ticker is kept to (#675); empty when it is not kept to kinds.
	 *
	 * @param array<string, mixed> $item The ticker or the row.
	 * @return list<string>
	 */
	public static function tickerKinds( array $item ): array {
		$kinds = (string) ( $item['ticker_kinds'] ?? '' );
		return '' === $kinds ? array() : explode( ',', $kinds );
	}

	/**
	 * A ticker's feeds (#648), in its order, or null when the column holds
	 * none or anything but one to FEEDS_MAX distinct http(s) addresses,
	 * each with a plain name or none. Nothing here asks the network: the
	 * manifest reads this on every build, and an address of the local
	 * network is refused when the site reads it (`wp_safe_remote_request()`
	 * through `fetch_feed()`), which then shows as a failing feed.
	 *
	 * @param array<string, mixed> $item The item or the row.
	 * @return list<array{url: string, name: string}>|null
	 */
	public static function feeds( array $item ): ?array {
		$list = json_decode( (string) ( $item['ticker_feeds'] ?? '' ), true );
		if ( ! is_array( $list ) || ! array_is_list( $list ) || array() === $list || count( $list ) > self::FEEDS_MAX ) {
			return null;
		}
		$feeds = array();
		foreach ( $list as $feed ) {
			if ( ! is_array( $feed ) || ! is_string( $feed['url'] ?? null ) || ! is_string( $feed['name'] ?? '' ) ) {
				return null;
			}
			$url  = $feed['url'];
			$name = (string) ( $feed['name'] ?? '' );
			if ( mb_strlen( $url ) > self::FEED_URL_MAX || esc_url_raw( $url, array( 'http', 'https' ) ) !== $url || '' === (string) wp_parse_url( $url, PHP_URL_HOST )
				|| mb_strlen( $name ) > self::FEED_NAME_MAX || sanitize_text_field( $name ) !== $name || isset( $feeds[ $url ] ) ) {
				return null;
			}
			$feeds[ $url ] = array(
				'url'  => $url,
				'name' => $name,
			);
		}
		return array_values( $feeds );
	}

	/**
	 * The rules of a posts item: no file and no address; one showable post,
	 * or a count with categories that exist.
	 *
	 * @param array<string, mixed> $row The row as it would be stored.
	 */
	private static function checkPosts( array $row ): ?WP_Error {
		if ( '' !== $row['url'] || null !== $row['attachment_id'] ) {
			return self::invalid( 'attachment_id' );
		}
		if ( null !== $row['post_id'] ) {
			if ( 0 !== $row['post_count'] || 0 !== $row['post_offset'] || 0 !== $row['post_days'] || '' !== $row['post_categories'] || ! self::showable( (int) $row['post_id'] ) ) {
				return self::invalid( 'post_id' );
			}
			return null;
		}
		if ( $row['post_count'] < 1 ) {
			return self::invalid( 'post_count' );
		}
		foreach ( self::categoryIds( $row ) as $category ) {
			if ( ! term_exists( $category, 'category' ) ) {
				return self::invalid( 'post_categories' );
			}
		}
		return null;
	}
}
