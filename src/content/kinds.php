<?php
/**
 * What each kind of content item is (#655).
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Content;

use WaitCast\Model\ContentItems;

/**
 * Every kind of content item, declared once: where its content comes from,
 * which list of the manifest it joins, what it accepts and how it is built.
 * The model, the schedule and the routes ask a kind what it can do here,
 * never compare its name, so a new kind is one entry; a capability no
 * kind has yet joins every entry as a new key, never as a branch on a name.
 *
 * Media keeps the file types, sizes and checks of the kinds made of a file
 * ({@see Media::TYPES}), which is the same registry seen from the file.
 *
 * @phpstan-type Kind array{
 *     source: string,
 *     list: string,
 *     entry: string,
 *     label: string,
 *     fits: list<string>,
 *     caption: list<string>,
 *     title: bool,
 *     single: bool,
 *     card: bool,
 *     card_image: bool,
 *     panel_file: string,
 *     sound: bool,
 *     subtitles: bool,
 *     sources: bool,
 *     track: bool,
 *     preview: bool,
 *     frequency: bool,
 *     duration: bool,
 *     columns: string,
 *     measured: bool,
 *     seconds: int,
 *     counts: string,
 *     headlines: bool
 * }
 */
final class Kinds {

	/**
	 * A file of the Media Library.
	 */
	public const SOURCE_FILE = 'file';

	/**
	 * An address.
	 */
	public const SOURCE_URL = 'url';

	/**
	 * The site's posts.
	 */
	public const SOURCE_POSTS = 'posts';

	/**
	 * Nothing outside the item's own columns.
	 */
	public const SOURCE_NONE = 'none';

	/**
	 * The screen list of the manifest.
	 */
	public const LIST_SCREEN = 'items';

	/**
	 * The music list.
	 */
	public const LIST_MUSIC = 'music';

	/**
	 * The tickers, beside the screen list.
	 */
	public const LIST_TICKERS = 'tickers';

	/**
	 * The ticker's own columns (#476, #648).
	 */
	public const COLUMNS_TICKER = 'ticker';

	/**
	 * The agenda's own columns (#477).
	 */
	public const COLUMNS_AGENDA = 'agenda';

	/**
	 * The countdown's own columns (#196).
	 */
	public const COLUMNS_COUNTDOWN = 'countdown';

	/**
	 * The online video's own column, when it ends (#652).
	 */
	public const COLUMNS_STREAM = 'stream';

	/**
	 * Each time it reaches the screen counts as a play (#649).
	 */
	public const COUNTS_PLAYS = 'plays';

	/**
	 * Each post it shows counts as a play of that post (#649).
	 */
	public const COUNTS_POST = 'post';

	/**
	 * Only its time on the screen counts: it stays there rather than
	 * coming and going (#649).
	 */
	public const COUNTS_TIME = 'time';

	/**
	 * Each run of its pages counts as one play, and every page's time
	 * counts (#650): a document is shown once, whatever its length.
	 */
	public const COUNTS_RUN = 'run';

	/**
	 * The parts of a caption: a title, a text, where it sits, the ground
	 * under it and when it shows.
	 */
	public const CAPTION_PARTS = array( 'title', 'text', 'place', 'ground', 'show' );

	/**
	 * The kinds.
	 *
	 * - `source`: where its content comes from (a SOURCE_* value);
	 * - `list`: the manifest's list it joins (a LIST_* value);
	 * - `entry`: how {@see Schedule} builds its entry, or its entries (`pages`, one per page of a PDF, #650);
	 * - `label`: how the manager's list names it ({@see \WaitCast\Rest\ContentController});
	 * - `fits`: the fits it takes, the first one its default;
	 * - `caption`: the parts of a caption it takes;
	 * - `title`: whether it needs a title;
	 * - `single`: whether a posts kind may name one post;
	 * - `card` / `card_image`: whether it plays as a card, and takes its own picture;
	 * - `panel_file`: the column naming the file a panel downloads for it;
	 * - `sound` / `subtitles`: whether its sound may play, and it takes subtitles;
	 * - `sources`: whether it offers the image's sizes;
	 * - `track` / `preview`: whether it has a track's details, or a page's preview;
	 * - `frequency` / `duration`: whether it takes a frequency and a duration;
	 * - `columns`: the group of columns only it owns (a COLUMNS_* value), or '';
	 * - `measured` / `seconds`: whether its file says how long it plays, and its default;
	 * - `counts`: how a panel counts what it showed (a COUNTS_* value, #649);
	 * - `headlines`: whether a headlines ticker may run under it (#675): every
	 *   kind of the screen list, a post's and a link's card too (#730); the
	 *   music and the tickers are not on the screen list.
	 *
	 * @var array<string, Kind>
	 */
	private const KINDS = array(
		ContentItems::KIND_IMAGE     => array(
			'source'     => self::SOURCE_FILE,
			'list'       => self::LIST_SCREEN,
			'entry'      => 'file',
			'label'      => 'file',
			'fits'       => array( ContentItems::FIT_CONTAIN, ContentItems::FIT_COVER ),
			'caption'    => array( 'title', 'text', 'place', 'ground' ),
			'title'      => false,
			'single'     => false,
			'card'       => false,
			'card_image' => false,
			'panel_file' => 'attachment_id',
			'sound'      => false,
			'subtitles'  => false,
			'sources'    => true,
			'track'      => false,
			'preview'    => false,
			'frequency'  => true,
			'duration'   => true,
			'columns'    => '',
			'measured'   => false,
			'seconds'    => Media::IMAGE_SECONDS,
			'counts'     => self::COUNTS_PLAYS,
			'headlines'  => true,
		),
		ContentItems::KIND_VIDEO     => array(
			'source'     => self::SOURCE_FILE,
			'list'       => self::LIST_SCREEN,
			'entry'      => 'file',
			'label'      => 'file',
			'fits'       => array( ContentItems::FIT_BLUR, ContentItems::FIT_FRAME, ContentItems::FIT_CONTAIN, ContentItems::FIT_COVER ),
			'caption'    => array( 'title', 'text', 'ground', 'show' ),
			'title'      => false,
			'single'     => false,
			'card'       => false,
			'card_image' => false,
			'panel_file' => 'attachment_id',
			'sound'      => true,
			'subtitles'  => true,
			'sources'    => false,
			'track'      => false,
			'preview'    => false,
			'frequency'  => true,
			'duration'   => true,
			'columns'    => '',
			'measured'   => true,
			'seconds'    => Media::IMAGE_SECONDS,
			'counts'     => self::COUNTS_PLAYS,
			'headlines'  => true,
		),
		ContentItems::KIND_PDF       => array(
			'source'     => self::SOURCE_FILE,
			'list'       => self::LIST_SCREEN,
			'entry'      => 'pages',
			'label'      => 'file',
			'fits'       => array( ContentItems::FIT_CONTAIN, ContentItems::FIT_COVER ),
			'caption'    => array(),
			'title'      => false,
			'single'     => false,
			'card'       => false,
			'card_image' => false,
			'panel_file' => 'attachment_id',
			'sound'      => false,
			'subtitles'  => false,
			'sources'    => false,
			'track'      => false,
			'preview'    => false,
			'frequency'  => true,
			'duration'   => true,
			'columns'    => '',
			'measured'   => false,
			'seconds'    => Media::IMAGE_SECONDS,
			'counts'     => self::COUNTS_RUN,
			'headlines'  => true,
		),
		ContentItems::KIND_PAGE      => array(
			'source'     => self::SOURCE_URL,
			'list'       => self::LIST_SCREEN,
			'entry'      => 'page',
			'label'      => 'file',
			'fits'       => array( ContentItems::FIT_CONTAIN ),
			'caption'    => array(),
			'title'      => false,
			'single'     => false,
			'card'       => true,
			'card_image' => true,
			'panel_file' => 'attachment_id',
			'sound'      => false,
			'subtitles'  => false,
			'sources'    => false,
			'track'      => false,
			'preview'    => true,
			'frequency'  => true,
			'duration'   => true,
			'columns'    => '',
			'measured'   => false,
			'seconds'    => Media::PAGE_SECONDS,
			'counts'     => self::COUNTS_PLAYS,
			'headlines'  => true,
		),
		ContentItems::KIND_MUSIC     => array(
			'source'     => self::SOURCE_FILE,
			'list'       => self::LIST_MUSIC,
			'entry'      => 'file',
			'label'      => 'file',
			'fits'       => array( ContentItems::FIT_CONTAIN ),
			'caption'    => array(),
			'title'      => false,
			'single'     => false,
			'card'       => false,
			'card_image' => false,
			'panel_file' => 'attachment_id',
			'sound'      => false,
			'subtitles'  => false,
			'sources'    => false,
			'track'      => true,
			'preview'    => false,
			'frequency'  => false,
			'duration'   => true,
			'columns'    => '',
			'measured'   => true,
			'seconds'    => Media::IMAGE_SECONDS,
			'counts'     => self::COUNTS_PLAYS,
			'headlines'  => false,
		),
		ContentItems::KIND_POST      => array(
			'source'     => self::SOURCE_POSTS,
			'list'       => self::LIST_SCREEN,
			'entry'      => 'posts',
			'label'      => 'posts',
			'fits'       => array( ContentItems::FIT_CONTAIN ),
			'caption'    => array(),
			'title'      => false,
			'single'     => true,
			'card'       => true,
			'card_image' => false,
			'panel_file' => 'attachment_id',
			'sound'      => false,
			'subtitles'  => false,
			'sources'    => false,
			'track'      => false,
			'preview'    => false,
			'frequency'  => true,
			'duration'   => true,
			'columns'    => '',
			'measured'   => false,
			'seconds'    => Media::POST_SECONDS,
			'counts'     => self::COUNTS_POST,
			'headlines'  => true,
		),
		ContentItems::KIND_LINK      => array(
			'source'     => self::SOURCE_URL,
			'list'       => self::LIST_SCREEN,
			'entry'      => 'link',
			'label'      => 'caption',
			'fits'       => array( ContentItems::FIT_CONTAIN ),
			'caption'    => array( 'title', 'text' ),
			'title'      => true,
			'single'     => false,
			'card'       => true,
			'card_image' => true,
			'panel_file' => 'attachment_id',
			'sound'      => false,
			'subtitles'  => false,
			'sources'    => false,
			'track'      => false,
			'preview'    => false,
			'frequency'  => true,
			'duration'   => true,
			'columns'    => '',
			'measured'   => false,
			'seconds'    => Media::POST_SECONDS,
			'counts'     => self::COUNTS_PLAYS,
			'headlines'  => true,
		),
		ContentItems::KIND_FIGURES   => array(
			'source'     => self::SOURCE_NONE,
			'list'       => self::LIST_SCREEN,
			'entry'      => 'figures',
			'label'      => 'figures',
			'fits'       => array( ContentItems::FIT_CONTAIN ),
			'caption'    => array( 'title' ),
			'title'      => false,
			'single'     => false,
			'card'       => false,
			'card_image' => false,
			'panel_file' => 'attachment_id',
			'sound'      => false,
			'subtitles'  => false,
			'sources'    => false,
			'track'      => false,
			'preview'    => false,
			'frequency'  => true,
			'duration'   => true,
			'columns'    => '',
			'measured'   => false,
			'seconds'    => Media::POST_SECONDS,
			'counts'     => self::COUNTS_PLAYS,
			'headlines'  => true,
		),
		ContentItems::KIND_COUNTDOWN => array(
			'source'     => self::SOURCE_NONE,
			'list'       => self::LIST_SCREEN,
			'entry'      => 'countdown',
			'label'      => 'caption',
			'fits'       => array( ContentItems::FIT_CONTAIN ),
			'caption'    => array( 'title', 'text' ),
			'title'      => true,
			'single'     => false,
			'card'       => false,
			'card_image' => true,
			'panel_file' => 'card_image',
			'sound'      => false,
			'subtitles'  => false,
			'sources'    => false,
			'track'      => false,
			'preview'    => false,
			'frequency'  => true,
			'duration'   => true,
			'columns'    => self::COLUMNS_COUNTDOWN,
			'measured'   => false,
			'seconds'    => Media::POST_SECONDS,
			'counts'     => self::COUNTS_PLAYS,
			'headlines'  => true,
		),
		ContentItems::KIND_TEXT      => array(
			'source'     => self::SOURCE_NONE,
			'list'       => self::LIST_SCREEN,
			'entry'      => 'text',
			'label'      => 'caption',
			'fits'       => array( ContentItems::FIT_CONTAIN ),
			'caption'    => array( 'title', 'text' ),
			'title'      => true,
			'single'     => false,
			'card'       => false,
			'card_image' => false,
			'panel_file' => 'attachment_id',
			'sound'      => false,
			'subtitles'  => false,
			'sources'    => false,
			'track'      => false,
			'preview'    => false,
			'frequency'  => true,
			'duration'   => true,
			'columns'    => '',
			'measured'   => false,
			'seconds'    => Media::POST_SECONDS,
			'counts'     => self::COUNTS_PLAYS,
			'headlines'  => true,
		),
		ContentItems::KIND_TICKER    => array(
			'source'     => self::SOURCE_POSTS,
			'list'       => self::LIST_TICKERS,
			'entry'      => 'ticker',
			'label'      => 'ticker',
			'fits'       => array( ContentItems::FIT_CONTAIN ),
			'caption'    => array(),
			'title'      => false,
			'single'     => false,
			'card'       => false,
			'card_image' => false,
			'panel_file' => 'attachment_id',
			'sound'      => false,
			'subtitles'  => false,
			'sources'    => false,
			'track'      => false,
			'preview'    => false,
			'frequency'  => false,
			'duration'   => false,
			'columns'    => self::COLUMNS_TICKER,
			'measured'   => false,
			'seconds'    => Media::IMAGE_SECONDS,
			'counts'     => self::COUNTS_TIME,
			'headlines'  => false,
		),
		ContentItems::KIND_AGENDA    => array(
			'source'     => self::SOURCE_NONE,
			'list'       => self::LIST_SCREEN,
			'entry'      => 'agenda',
			'label'      => 'caption',
			'fits'       => array( ContentItems::FIT_CONTAIN ),
			'caption'    => array( 'title' ),
			'title'      => true,
			'single'     => false,
			'card'       => false,
			'card_image' => false,
			'panel_file' => 'attachment_id',
			'sound'      => false,
			'subtitles'  => false,
			'sources'    => false,
			'track'      => false,
			'preview'    => false,
			'frequency'  => true,
			'duration'   => true,
			'columns'    => self::COLUMNS_AGENDA,
			'measured'   => false,
			'seconds'    => Media::POST_SECONDS,
			'counts'     => self::COUNTS_TIME,
			'headlines'  => true,
		),
		ContentItems::KIND_STREAM    => array(
			'source'     => self::SOURCE_URL,
			'list'       => self::LIST_SCREEN,
			'entry'      => 'stream',
			'label'      => 'file',
			'fits'       => array( ContentItems::FIT_CONTAIN ),
			'caption'    => array(),
			'title'      => false,
			'single'     => false,
			'card'       => false,
			'card_image' => false,
			'panel_file' => 'attachment_id',
			'sound'      => true,
			'subtitles'  => false,
			'sources'    => false,
			'track'      => false,
			'preview'    => false,
			'frequency'  => true,
			'duration'   => true,
			'columns'    => self::COLUMNS_STREAM,
			'measured'   => false,
			'seconds'    => Media::STREAM_SECONDS,
			'counts'     => self::COUNTS_PLAYS,
			'headlines'  => true,
		),
	);

	/**
	 * The kinds' names, in the order the screens offer them.
	 *
	 * @return list<string>
	 */
	public static function names(): array {
		return array_keys( self::KINDS );
	}

	/**
	 * What each kind is called on the screens, in the order of {@see names()}:
	 * the content screen's Add menu and the plays report read it (#649).
	 *
	 * @return array<string, string>
	 */
	public static function titles(): array {
		return array(
			ContentItems::KIND_IMAGE     => __( 'Image', 'waitcast' ),
			ContentItems::KIND_VIDEO     => __( 'Video', 'waitcast' ),
			ContentItems::KIND_PDF       => __( 'PDF', 'waitcast' ),
			ContentItems::KIND_PAGE      => __( 'Web page', 'waitcast' ),
			ContentItems::KIND_MUSIC     => __( 'Music', 'waitcast' ),
			ContentItems::KIND_POST      => __( 'Posts', 'waitcast' ),
			ContentItems::KIND_LINK      => __( 'Link card', 'waitcast' ),
			ContentItems::KIND_FIGURES   => __( 'Today\'s figures', 'waitcast' ),
			ContentItems::KIND_COUNTDOWN => __( 'Countdown', 'waitcast' ),
			ContentItems::KIND_TEXT      => __( 'Text only', 'waitcast' ),
			ContentItems::KIND_TICKER    => __( 'Headlines ticker', 'waitcast' ),
			ContentItems::KIND_AGENDA    => __( 'Agenda', 'waitcast' ),
			ContentItems::KIND_STREAM    => __( 'Online video', 'waitcast' ),
		);
	}

	/**
	 * A kind, or null for a name that is none.
	 *
	 * @param string $kind A kind's name.
	 * @return Kind|null
	 */
	public static function get( string $kind ): ?array {
		return self::KINDS[ $kind ] ?? null;
	}

	/**
	 * Whether a kind has a capability that is on or off; an unknown kind has none.
	 *
	 * @param string $kind A kind's name.
	 * @param string $key  One of the boolean keys of a kind.
	 */
	public static function can( string $kind, string $key ): bool {
		return true === ( self::KINDS[ $kind ][ $key ] ?? false );
	}

	/**
	 * A value of a kind, or the default for an unknown one.
	 *
	 * @param string $kind     A kind's name.
	 * @param string $key      One of the keys of a kind.
	 * @param mixed  $fallback What an unknown kind answers.
	 */
	public static function value( string $kind, string $key, mixed $fallback = '' ): mixed {
		return self::KINDS[ $kind ][ $key ] ?? $fallback;
	}

	/**
	 * Whether a kind's content comes from a source.
	 *
	 * @param string $kind   A kind's name.
	 * @param string $source A SOURCE_* value.
	 */
	public static function from( string $kind, string $source ): bool {
		return isset( self::KINDS[ $kind ] ) && self::KINDS[ $kind ]['source'] === $source;
	}

	/**
	 * Whether a kind owns a group of columns.
	 *
	 * @param string $kind    A kind's name.
	 * @param string $columns A COLUMNS_* value.
	 */
	public static function owns( string $kind, string $columns ): bool {
		return isset( self::KINDS[ $kind ] ) && self::KINDS[ $kind ]['columns'] === $columns;
	}

	/**
	 * Whether a kind's caption takes a part.
	 *
	 * @param string $kind A kind's name.
	 * @param string $part One of CAPTION_PARTS.
	 */
	public static function captions( string $kind, string $part ): bool {
		return in_array( $part, self::KINDS[ $kind ]['caption'] ?? array(), true );
	}

	/**
	 * The kinds whose content comes from a source.
	 *
	 * @param string $source A SOURCE_* value.
	 * @return list<string>
	 */
	public static function withSource( string $source ): array {
		return array_keys( array_filter( self::KINDS, static fn( array $kind ): bool => $source === $kind['source'] ) );
	}

	/**
	 * The kinds a headlines ticker may be kept to (#675), in the order the
	 * screens offer them.
	 *
	 * @return list<string>
	 */
	public static function underHeadlines(): array {
		return array_keys( array_filter( self::KINDS, static fn( array $kind ): bool => $kind['headlines'] ) );
	}
}
