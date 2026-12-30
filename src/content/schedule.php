<?php
/**
 * What a panel plays today.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Content;

use WaitCast\Model\ContentItems;
use WaitCast\Model\Locations;
use WaitCast\Model\SyncGroups;

/**
 * A panel's content manifest (#32): the items of its location that play on a
 * day, in order, each with what the device needs to download it before it
 * plays. The date range, the weekdays and the panel list are applied here;
 * the time window is handed over as it is, because the device decides minute
 * by minute and keeps playing from its cache when the site does not answer.
 *
 * A file item whose attachment no longer exists, or no longer fits its kind,
 * is left out rather than handed to a device that could not play it. Pages
 * carry no size: they show live and are not downloaded. An image carries
 * its versions in `sources` (#98), and its `url` and `bytes` are the largest
 * of them, so the total is what a panel could download at most. A posts
 * item is one entry per post, of kind `post`, with its `post` id and the
 * `card` it draws ({@see Posts}). An image also carries its `fit` and, when
 * it has text, its `caption` (#176); neither enters the file's version. A
 * link card (#180) plays as a card entry too, like a refused page's. A
 * video says whether it plays its `sound` (#188).
 *
 * @phpstan-import-type Item from ContentItems
 * @phpstan-import-type Source from Media
 * @phpstan-import-type Card from Posts
 * @phpstan-import-type Preview from PagePreview
 * @phpstan-type Window array{from: string|null, to: string|null, when: string, waiting: int, frequency: array{mode: string, every: int}}
 * @phpstan-type Entry array{id: int, kind: string, url: string, title: string, bytes: int, version: string, seconds: int, reload: int, same: bool, embed?: bool, from: string|null, to: string|null, when: string, waiting: int, frequency: array{mode: string, every: int}, sources?: list<Source>, post?: int, card?: Card, artist?: string, album?: string, fit?: string, sound?: bool, caption?: array{title: string, text: string, place: string, ground: string, show?: string}, subtitles?: array{cues: list<array{0: float, 1: float, 2: string}>, color: string, size: string, when: string}, style?: string, countdown?: array{target: int, show: string, text: string}, text?: string, agenda?: array<string, mixed>, page?: array{index: int, of: int}, auth?: bool, stream?: array{provider: string, ends: string, live: bool, playlist: bool, turn: string}, listed?: string}
 * @phpstan-type Ticker array{id: int, kind: string, version: string, headlines: list<array{text: string, source: string, at: int|null}>, under: array{kinds: list<string>, items: list<int>}|null, cycle: array{on: int, off: int}|null, from: string|null, to: string|null, when: string, waiting: int, frequency: array{mode: string, every: int}}
 * @phpstan-type Manifest array{day: string, order: string, music_order: string, items: list<Entry>, music: list<Entry>, tickers: list<Ticker>, kept: list<Entry>, bytes: int, limit: int, over_limit: bool, counts: array<string, string>, sync: Sync|null}
 * @phpstan-type Sync array{group: int, mode: string, index: int, count: int, sound: bool}
 */
final class Schedule {

	/**
	 * The cache a panel may fill, from the epic's decision 6.
	 */
	public const LIMIT_BYTES = 1024 * Media::MB;

	/**
	 * A panel's manifest for a day.
	 *
	 * A post plays once per panel (#261): the one-post items claim their
	 * posts first, then each latest-posts item, in list order, skips what
	 * is claimed ({@see Posts::posts()}'s `$skip`). The manifest is per
	 * panel, so items kept to disjoint panels never compete, nor do items
	 * whose time windows do not overlap ({@see self::taken()}, #303).
	 *
	 * @param array<string, mixed> $device The panel's row.
	 * @param string               $day    The day, `Y-m-d`, in the site's timezone.
	 * @return Manifest
	 */
	public static function manifest( array $device, string $day ): array {
		$visual  = array();
		$music   = array();
		$tickers = array();
		$bytes   = 0;
		$sync    = SyncGroups::of( $device );
		$held    = array();
		$all     = self::items( (int) $device['location_id'], (int) $device['id'], $day );
		if ( null !== $sync ) {
			$all = self::common( $all, $sync['members'] );
		}
		// A paused item plays nowhere and claims no post (#1040).
		$items   = array_values( array_filter( $all, static fn( array $item ): bool => ! $item['paused'] ) );
		$claimed = self::fixedPosts( $items );
		foreach ( $items as $item ) {
			$list = Kinds::value( $item['kind'], 'list' );
			if ( Kinds::LIST_TICKERS === $list ) {
				// A headlines ticker (#476) runs beside the screen list, never in it.
				$ticker = self::ticker( $item );
				if ( null !== $ticker ) {
					$tickers[] = $ticker;
				}
				continue;
			}
			if ( Kinds::from( $item['kind'], Kinds::SOURCE_POSTS ) ) {
				// A posts item plays as one card per post (#100), and a post
				// another item of this panel plays in an overlapping time
				// window is left to that item (#261, #303).
				$fixed = null !== $item['post_id'];
				foreach ( Posts::entries( $item, self::window( $item ), $fixed ? array() : self::taken( $claimed, $item ) ) as $entry ) {
					$bytes    += $entry['bytes'];
					$visual[]  = $entry;
					$claimed[] = self::claim( (int) ( $entry['post'] ?? 0 ), $item );
				}
				continue;
			}
			foreach ( self::entries( $item, $day ) as $entry ) {
				$bytes += $entry['bytes'];
				if ( Kinds::LIST_MUSIC === $list ) {
					$music[] = $entry;
				} else {
					$visual[] = $entry;
				}
			}
		}
		// What the panel keeps and does not play today (#1040, #1049): a
		// paused item, so resuming it plays at once, and one whose start
		// date has not come or whose weekdays leave today out, so it is on
		// the panel when its day comes, even offline. An ended item is not
		// kept: it never plays again unless its dates change.
		$later = self::later( (int) $device['location_id'], (int) $device['id'], $day );
		if ( null !== $sync ) {
			$later = self::common( $later, $sync['members'] );
		}
		$kept = array_merge( array_values( array_filter( $all, static fn( array $item ): bool => $item['paused'] ) ), $later );
		foreach ( $kept as $item ) {
			if ( Kinds::LIST_TICKERS === Kinds::value( $item['kind'], 'list' ) ) {
				continue;
			}
			$entries = Kinds::from( $item['kind'], Kinds::SOURCE_POSTS )
				? Posts::entries( $item, self::window( $item ), null !== $item['post_id'] ? array() : self::taken( $claimed, $item ) )
				: self::entries( $item, $day );
			foreach ( $entries as $entry ) {
				$bytes += $entry['bytes'];
				$held[] = $entry;
			}
		}
		$location = Locations::find( (int) $device['location_id'] );
		return array(
			'day'         => $day,
			// How the screen list (#192) and the music list (#194) play.
			'order'       => self::order( $location['play_order'] ?? null ),
			'music_order' => self::order( $location['music_order'] ?? null ),
			'items'       => $visual,
			'music'       => $music,
			'tickers'     => $tickers,
			// What the panel keeps and does not play today (#1040, #1049):
			// downloaded, never played.
			'kept'        => $held,
			'bytes'       => $bytes,
			'limit'       => self::LIMIT_BYTES,
			'over_limit'  => $bytes > self::LIMIT_BYTES,
			// How each kind counts what the panel showed (#649), so the
			// player never keeps its own copy of the rule.
			'counts'      => self::counts(),
			// The panel's sync group (#651), or null when it plays alone.
			'sync'        => null === $sync ? null : array(
				'group' => $sync['group'],
				'mode'  => $sync['mode'],
				'index' => $sync['index'],
				'count' => $sync['count'],
				// In sync one panel plays a video's sound, so the hall hears no echo.
				'sound' => SyncGroups::MODE_SYNC !== $sync['mode'] || 0 === $sync['index'],
			),
		);
	}

	/**
	 * A grouped panel's items (#651): its screen list keeps only the items
	 * every member of its group plays, so the members build one list; the
	 * music and the tickers stay its own.
	 *
	 * @param array<int, array<string, mixed>> $items   The panel's items.
	 * @param int[]                            $members The group's panel ids.
	 * @phpstan-param list<Item> $items
	 * @phpstan-param list<int> $members
	 * @return list<Item>
	 */
	public static function common( array $items, array $members ): array {
		return array_values(
			array_filter(
				$items,
				static function ( array $item ) use ( $members ): bool {
					$panels = ContentItems::panelIds( $item );
					return Kinds::LIST_SCREEN !== Kinds::value( $item['kind'], 'list' )
						|| array() === $panels
						|| array() === array_diff( $members, $panels );
				}
			)
		);
	}

	/**
	 * How each kind counts on a panel, from its descriptor (#649).
	 *
	 * @return array<string, string> A COUNTS_* value by kind.
	 */
	public static function counts(): array {
		$counts = array();
		foreach ( Kinds::names() as $kind ) {
			$counts[ $kind ] = (string) Kinds::value( $kind, 'counts', Kinds::COUNTS_PLAYS );
		}
		return $counts;
	}

	/**
	 * The posts the panel's one-post items play (#261). They are claimed
	 * before any latest-posts item reads, wherever they sit in the list, so
	 * a post chosen by hand always plays from its own item.
	 *
	 * @param list<array<string, mixed>> $items The panel's items for the day.
	 * @phpstan-param list<Item> $items
	 * @return list<array{post: int, from: string, to: string}>
	 */
	private static function fixedPosts( array $items ): array {
		$fixed = array();
		foreach ( $items as $item ) {
			if ( ! Kinds::can( $item['kind'], 'single' ) || null === $item['post_id'] ) {
				continue;
			}
			foreach ( Posts::posts( $item ) as $post ) {
				$fixed[] = self::claim( (int) $post->ID, $item );
			}
		}
		return $fixed;
	}

	/**
	 * A post claimed by an item, with the part of the day the item plays:
	 * its time window, or the whole day without one. A window runs from
	 * `time_from` up to, not including, `time_to`, and never crosses
	 * midnight, so `HH:MM:SS` strings compare in order.
	 *
	 * @param int                  $post The post's id.
	 * @param array<string, mixed> $item The item that plays it.
	 * @phpstan-param Item $item
	 * @return array{post: int, from: string, to: string}
	 */
	private static function claim( int $post, array $item ): array {
		return array(
			'post' => $post,
			'from' => $item['time_from'] ?? '00:00:00',
			'to'   => $item['time_to'] ?? '24:00:00',
		);
	}

	/**
	 * The claimed posts an item must leave alone (#303): those claimed for
	 * a part of the day that overlaps its own. Items in separate windows
	 * play to different people, so a post may play in both.
	 *
	 * @param list<array{post: int, from: string, to: string}> $claimed The claims so far.
	 * @param array<string, mixed>                             $item    The item about to read.
	 * @phpstan-param Item $item
	 * @return list<int>
	 */
	private static function taken( array $claimed, array $item ): array {
		$own   = self::claim( 0, $item );
		$taken = array();
		foreach ( $claimed as $claim ) {
			if ( $claim['from'] < $own['to'] && $own['from'] < $claim['to'] ) {
				$taken[] = $claim['post'];
			}
		}
		return array_values( array_unique( $taken ) );
	}

	/**
	 * A headlines ticker as the panel draws it (#476): the titles of the
	 * latest posts it reads, and of its outside feeds as the site last read
	 * them (#648), newest first, plain; null while it has none. Each title
	 * carries its source's name and its moment of publication only when the
	 * ticker shows them (`ticker_show`), so the version, and with it the
	 * redraw, changes only with what is on screen. The panel turns the
	 * moment into "5 min ago" on its own clock.
	 * It claims nothing: a post can show as a card and as a headline at once.
	 *
	 * @param array<string, mixed> $item The item.
	 * @phpstan-param Item $item
	 * @return Ticker|null
	 */
	private static function ticker( array $item ): ?array {
		$groups = array();
		if ( ContentItems::TICKER_FEEDS !== $item['ticker_source'] ) {
			$site  = '' !== $item['ticker_site'] ? $item['ticker_site'] : Posts::plain( (string) get_bloginfo( 'name' ) );
			$posts = array();
			foreach ( Posts::posts( $item ) as $post ) {
				$title = Posts::plain( get_the_title( $post ) );
				if ( '' !== $title ) {
					$at      = get_post_timestamp( $post );
					$posts[] = array(
						'text'   => $title,
						'source' => $site,
						'at'     => false === $at ? null : $at,
					);
				}
			}
			if ( array() !== $posts ) {
				$groups[] = $posts;
			}
		}
		$groups = array_merge( $groups, TickerFeeds::groups( $item, time() ) );
		if ( array() === $groups ) {
			return null;
		}
		$show      = (int) $item['ticker_show'];
		$headlines = array();
		foreach ( self::headlineOrder( $groups, (string) $item['ticker_order'] ) as $line ) {
			$headlines[] = array(
				'text'   => $line['text'],
				'source' => 0 !== ( $show & ContentItems::TICKER_SOURCE ) ? $line['source'] : '',
				'at'     => 0 !== ( $show & ContentItems::TICKER_AGE ) ? $line['at'] : null,
			);
		}
		return array(
			'id'        => $item['id'],
			'kind'      => $item['kind'],
			'version'   => substr( md5( 'ticker|' . (string) wp_json_encode( $headlines ) ), 0, 12 ),
			'headlines' => $headlines,
			// Where it runs (#675): null under every item, else the kinds or
			// the items it is kept to; an empty list keeps it off the screen.
			'under'     => match ( $item['ticker_under'] ) {
				ContentItems::UNDER_KINDS => array(
					'kinds' => ContentItems::tickerKinds( $item ),
					'items' => array(),
				),
				ContentItems::UNDER_ITEMS => array(
					'kinds' => array(),
					'items' => ContentItems::tickerItems( $item ),
				),
				default                   => null,
			},
			// How it alternates with the other tickers (#675), in passes.
			'cycle'     => 0 === (int) $item['ticker_on'] ? null : array(
				'on'  => (int) $item['ticker_on'],
				'off' => (int) $item['ticker_off'],
			),
		) + self::window( $item );
	}

	/**
	 * A ticker's titles in the order it shows them (#675), from one list
	 * per source, each already newest first: by date mixes every source by its
	 * moment of publication, alternate takes the next title of each source
	 * in turn, and grouped shows each source whole before the next. With
	 * one source the three agree.
	 *
	 * @param list<list<array{text: string, source: string, at: int|null}>> $groups The titles by source, in the ticker's order.
	 * @param string                                                        $order  A TICKER_* order.
	 * @return list<array{text: string, source: string, at: int|null}>
	 */
	public static function headlineOrder( array $groups, string $order ): array {
		if ( ContentItems::TICKER_GROUPED === $order ) {
			return array_merge( array(), ...$groups );
		}
		if ( ContentItems::TICKER_ALTERNATE !== $order ) {
			return TickerFeeds::newestFirst( array_merge( array(), ...$groups ) );
		}
		$lines = array();
		$turn  = 0;
		do {
			$more = false;
			foreach ( $groups as $group ) {
				if ( isset( $group[ $turn ] ) ) {
					$lines[] = $group[ $turn ];
					$more    = true;
				}
			}
			++$turn;
		} while ( $more );
		return $lines;
	}

	/**
	 * A countdown as the panel draws it (#196): the moment it counts to as a
	 * Unix instant, read in the site's timezone, so the panel counts on its
	 * own clock; null once that moment has passed or when it cannot be read.
	 *
	 * @param array<string, mixed> $item   The item.
	 * @param array<string, mixed> $window Its time window.
	 * @phpstan-param Window $window
	 * @phpstan-param Item $item
	 * @return Entry|null
	 */
	private static function countdown( array $item, array $window ): ?array {
		$at = date_create_immutable_from_format( 'Y-m-d H:i:s', (string) $item['countdown_at'], wp_timezone() );
		if ( false === $at || $at->getTimestamp() <= time() ) {
			return null;
		}
		// Its background, downloaded like any picture and drawn under the count.
		$sources = array();
		$chosen  = (int) $item['card_image'];
		if ( $chosen > 0 && true === Media::check( $chosen, ContentItems::KIND_IMAGE ) ) {
			$sources = Media::sources( $chosen );
		}
		$largest = end( $sources );
		$entry   = array(
			'id'        => $item['id'],
			'kind'      => $item['kind'],
			'url'       => false === $largest ? '' : $largest['url'],
			'title'     => $item['caption_title'],
			'bytes'     => false === $largest ? 0 : $largest['bytes'],
			'version'   => substr( md5( 'countdown|' . $item['countdown_at'] . '|' . $item['countdown_show'] . '|' . $item['caption_title'] . '|' . $item['caption_text'] . '|' . ( false === $largest ? '' : $largest['url'] . '|' . $largest['bytes'] ) ), 0, 12 ),
			'seconds'   => Media::seconds( $item ),
			'reload'    => 0,
			'same'      => false,
			'countdown' => array(
				'target' => $at->getTimestamp(),
				'show'   => $item['countdown_show'],
				'text'   => $item['caption_text'],
			),
		) + $window;
		if ( array() !== $sources ) {
			$entry['sources'] = $sources;
		}
		return PrivateMedia::entry( $entry, (int) $item['id'], $chosen );
	}

	/**
	 * A stored play order as the panel reads it: random, else sequential.
	 *
	 * @param mixed $stored The column's value.
	 */
	private static function order( mixed $stored ): string {
		return Locations::ORDER_RANDOM === $stored ? Locations::ORDER_RANDOM : Locations::ORDER_SEQUENTIAL;
	}

	/**
	 * The items of a location that play on a day for one panel, in order.
	 *
	 * @param int    $location Location id.
	 * @param int    $panel    The panel's device id.
	 * @param string $day      The day, `Y-m-d`.
	 * @return list<Item>
	 */
	public static function items( int $location, int $panel, string $day ): array {
		return array_values(
			array_filter(
				ContentItems::forLocation( $location ),
				static function ( array $item ) use ( $panel, $day ): bool {
					$panels = ContentItems::panelIds( $item );
					return ContentItems::DAY_PLAYS === ContentItems::dayState( $item, $day )
						&& ( array() === $panels || in_array( $panel, $panels, true ) );
				}
			)
		);
	}

	/**
	 * A location's items for a panel that do not play on a day and will on
	 * a later one (#1049): their start date has not come, or the day is not
	 * one of their weekdays. Not an ended item.
	 *
	 * @param int    $location Location id.
	 * @param int    $panel    The panel's device id.
	 * @param string $day      The day, `Y-m-d`.
	 * @return list<Item>
	 */
	public static function later( int $location, int $panel, string $day ): array {
		return array_values(
			array_filter(
				ContentItems::forLocation( $location ),
				static function ( array $item ) use ( $panel, $day ): bool {
					$panels = ContentItems::panelIds( $item );
					return in_array( ContentItems::dayState( $item, $day ), array( ContentItems::DAY_SOON, ContentItems::DAY_OFF ), true )
						&& ( array() === $panels || in_array( $panel, $panels, true ) );
				}
			)
		);
	}

	/**
	 * An item's time window as the device reads it, `HH:MM` or null, and
	 * its play rule (#189): `when` and the `waiting` count `busy` needs, and
	 * its frequency (#198), which the player reads on the screen list only.
	 *
	 * @param array<string, mixed> $item The item.
	 * @phpstan-param Item $item
	 * @return Window
	 */
	private static function window( array $item ): array {
		return array(
			'from'      => null === $item['time_from'] ? null : substr( $item['time_from'], 0, 5 ),
			'to'        => null === $item['time_to'] ? null : substr( $item['time_to'], 0, 5 ),
			'when'      => $item['play_when'],
			'waiting'   => $item['waiting_min'],
			'frequency' => array(
				'mode'  => $item['frequency'],
				'every' => $item['frequency_every'],
			),
		);
	}

	/**
	 * An item's entries: one, or none when it cannot play, and one per page
	 * for a PDF (#650).
	 *
	 * @param array<string, mixed> $item The item.
	 * @param string               $day  The day, `Y-m-d`.
	 * @phpstan-param Item $item
	 * @return list<Entry>
	 */
	private static function entries( array $item, string $day ): array {
		if ( 'pages' === Kinds::value( $item['kind'], 'entry' ) ) {
			return self::pages( $item, self::window( $item ) );
		}
		$entry = self::entry( $item, $day );
		return null === $entry ? array() : array( $entry );
	}

	/**
	 * A PDF's pages, each played as a picture for the item's seconds and
	 * carrying its place (`page`: its number and how many there are), so the
	 * panel plays them in a row. The pages are those converted, even while
	 * a changed file converts again in the background
	 * ({@see PdfPages::pages()}); a page too large to play is left out.
	 *
	 * @param array<string, mixed> $item   The item.
	 * @param array<string, mixed> $window Its time window.
	 * @phpstan-param Item $item
	 * @phpstan-param Window $window
	 * @return list<Entry>
	 */
	private static function pages( array $item, array $window ): array {
		$pdf = (int) $item['attachment_id'];
		if ( ! in_array( (string) get_post_mime_type( $pdf ), Media::TYPES[ $item['kind'] ] ?? array(), true ) ) {
			return array();
		}
		$title  = html_entity_decode( get_the_title( $pdf ), ENT_QUOTES, 'UTF-8' );
		$played = array();
		foreach ( PdfPages::pages( $pdf ) as $page ) {
			$sources = Media::sources( $page );
			$largest = end( $sources );
			if ( false !== $largest ) {
				$played[] = array( $page, $sources, $largest );
			}
		}
		$entries = array();
		foreach ( $played as $index => [ $page, $sources, $largest ] ) {
			$entry     = array(
				'id'      => $item['id'],
				'kind'    => $item['kind'],
				'url'     => $largest['url'],
				'title'   => $title,
				'bytes'   => $largest['bytes'],
				'version' => substr( md5( $largest['url'] . '|' . $largest['bytes'] ), 0, 12 ),
				'seconds' => Media::seconds( $item ),
				'reload'  => 0,
				'same'    => false,
				'sources' => $sources,
				'fit'     => $item['image_fit'],
				'page'    => array(
					'index' => $index + 1,
					'of'    => count( $played ),
				),
			) + $window;
			$entries[] = PrivateMedia::entry( $entry, (int) $item['id'], $page );
		}
		return $entries;
	}

	/**
	 * One item as the device takes it, or null when its file cannot play.
	 *
	 * @param array<string, mixed> $item The item.
	 * @param string               $day  The day, `Y-m-d`, which signs a page on this site.
	 * @phpstan-param Item $item
	 * @return Entry|null
	 */
	private static function entry( array $item, string $day ): ?array {
		$window = self::window( $item );
		$build  = Kinds::value( $item['kind'], 'entry' );
		if ( 'link' === $build ) {
			return self::link( $item, $window );
		}
		if ( 'countdown' === $build ) {
			return self::countdown( $item, $window );
		}
		if ( 'stream' === $build ) {
			// An online video (#652): a provider's player or an HLS stream.
			return Streams::entry( $item, $window );
		}
		if ( 'agenda' === $build ) {
			// An agenda (#477): Free Form Certificate's coming events.
			return Agenda::entry( $item, $day, $window );
		}
		if ( 'text' === $build ) {
			// Text only (#475): the title and the text are the whole item.
			return array(
				'id'      => $item['id'],
				'kind'    => $item['kind'],
				'url'     => '',
				'title'   => $item['caption_title'],
				'bytes'   => 0,
				'version' => substr( md5( 'text|' . $item['caption_title'] . '|' . $item['caption_text'] ), 0, 12 ),
				'seconds' => Media::seconds( $item ),
				'reload'  => 0,
				'same'    => false,
				'text'    => $item['caption_text'],
			) + $window;
		}
		if ( 'figures' === $build ) {
			// The numbers are the board's, live (#186): the entry holds only
			// what the card says above them.
			return array(
				'id'      => $item['id'],
				'kind'    => $item['kind'],
				'url'     => '',
				'title'   => $item['caption_title'],
				'bytes'   => 0,
				'version' => substr( md5( 'figures|' . $item['caption_title'] ), 0, 12 ),
				'seconds' => Media::seconds( $item ),
				'reload'  => 0,
				'same'    => false,
			) + $window;
		}
		if ( 'page' === $build ) {
			$preview = PagePreview::get( $item['id'], $item['url'] );
			if ( null !== $preview && true === $preview['refused'] && '' !== $preview['embed'] ) {
				// The page refuses the frame, but its embeddable version (a
				// video's player, say) does not: that plays in its place (#150).
				return array(
					'id'      => $item['id'],
					'kind'    => $item['kind'],
					'url'     => $preview['embed'],
					'title'   => '',
					'bytes'   => 0,
					'version' => substr( md5( $preview['embed'] ), 0, 12 ),
					'same'    => false,
					'embed'   => true,
					'seconds' => Media::seconds( $item ),
					'reload'  => 0,
				) + $window;
			}
			if ( null !== $preview && true === $preview['refused'] ) {
				// The page refuses the panel's frame: its card plays instead (#52).
				return self::card( $item, $preview, $window );
			}
			return array(
				'id'      => $item['id'],
				'kind'    => $item['kind'],
				// A page on this site carries the day's signature, which lets it
				// be framed here even when the site refuses framing (#94).
				'url'     => Frame::sign( $item['url'], $day ),
				'title'   => '',
				'bytes'   => 0,
				'version' => substr( md5( $item['url'] ), 0, 12 ),
				'same'    => Frame::sameSite( $item['url'] ),
				'seconds' => Media::seconds( $item ),
				'reload'  => $item['reload'],
			) + $window;
		}

		$attachment = (int) $item['attachment_id'];
		$url        = wp_get_attachment_url( $attachment );
		if ( ! is_string( $url ) || true !== Media::check( $attachment, $item['kind'] ) ) {
			return null;
		}
		$bytes   = Media::bytes( $attachment );
		$post    = get_post( $attachment );
		$version = substr( md5( $url . '|' . $bytes . '|' . ( null === $post ? '' : $post->post_modified_gmt ) ), 0, 12 );
		$sources = null;
		if ( Kinds::can( $item['kind'], 'sources' ) ) {
			$sources = Media::sources( $attachment );
			$largest = end( $sources );
			if ( false === $largest ) {
				return null;
			}
			$url   = $largest['url'];
			$bytes = $largest['bytes'];
		}
		$entry = array(
			'id'      => $item['id'],
			'kind'    => $item['kind'],
			'url'     => $url,
			// The playlist names the track by it.
			'title'   => html_entity_decode( get_the_title( $attachment ), ENT_QUOTES, 'UTF-8' ),
			'bytes'   => $bytes,
			// A file replaced in the Media Library changes its version, so the
			// device downloads it again.
			'version' => $version,
			'seconds' => Media::seconds( $item ),
			'reload'  => 0,
			'same'    => false,
		) + $window;
		if ( null !== $sources ) {
			$entry['sources'] = $sources;
			$entry['fit']     = $item['image_fit'];
			if ( '' !== $item['caption_title'] || '' !== $item['caption_text'] ) {
				$entry['caption'] = array(
					'title'  => $item['caption_title'],
					'text'   => $item['caption_text'],
					'place'  => $item['caption_place'],
					'ground' => $item['caption_ground'],
				);
			}
		}
		if ( Kinds::can( $item['kind'], 'sound' ) ) {
			// Its sound plays, and the music waits for it (#188).
			$entry['sound'] = 1 === (int) $item['video_sound'];
			// Whole over its blurred copy, whole, or cropped (#494).
			$entry['fit'] = $item['image_fit'];
		}
		if ( Kinds::captions( $item['kind'], 'show' ) && ( '' !== $item['caption_title'] || '' !== $item['caption_text'] ) ) {
			// Its lower third, and when it shows (#473).
			$entry['caption'] = array(
				'title'  => $item['caption_title'],
				'text'   => $item['caption_text'],
				'place'  => 'bottom',
				'ground' => $item['caption_ground'],
				'show'   => $item['caption_show'],
			);
		}
		// Its subtitles' cues, drawn by the panel (#474); a file gone or
		// holding none adds nothing.
		$cues = ! Kinds::can( $item['kind'], 'subtitles' ) || null === $item['subtitle_id'] ? array() : Subtitles::forAttachment( (int) $item['subtitle_id'] );
		if ( array() !== $cues ) {
			$entry['subtitles'] = array(
				'cues'  => $cues,
				'color' => $item['subtitle_color'],
				'size'  => $item['subtitle_size'],
				'when'  => $item['subtitle_when'],
			);
		}
		if ( Kinds::can( $item['kind'], 'track' ) ) {
			// What the playlist may add to the name, as the panel chooses (#121).
			$track           = Media::track( $attachment );
			$entry['artist'] = $track['artist'];
			$entry['album']  = $track['album'];
		}
		return PrivateMedia::entry( $entry, (int) $item['id'], $attachment );
	}

	/**
	 * The card a panel shows for a page that refuses its frame: the page's
	 * title (else its address), description and site name, its picture copied
	 * to this site (else the default post image) and a QR of the page, played
	 * the way a post plays (#52).
	 *
	 * @param array<string, mixed> $item    The item.
	 * @param array<string, mixed> $preview The page's preview.
	 * @param array<string, mixed> $window  The item's time window.
	 * @phpstan-param Window $window
	 * @phpstan-param Item $item
	 * @phpstan-param Preview $preview
	 * @return Entry
	 */
	private static function card( array $item, array $preview, array $window ): array {
		$address = Posts::address( $item['url'] );
		$host    = (string) wp_parse_url( $item['url'], PHP_URL_HOST );
		$sources = self::cardSources( $item, $preview );
		$own     = array() !== $sources;
		if ( ! $own ) {
			$sources = Posts::defaultSources();
		}
		$largest = end( $sources );
		$card    = array(
			'title'    => '' === $preview['title'] ? $address : $preview['title'],
			'excerpt'  => '' === $preview['description'] ? null : $preview['description'],
			'date'     => null,
			'category' => '' !== $preview['site'] ? $preview['site'] : ( '' === $host ? null : (string) preg_replace( '/^www\./i', '', $host ) ),
			'link'     => $item['url'],
			'address'  => $address,
		);
		$entry   = array(
			'id'      => $item['id'],
			'post'    => 0,
			'kind'    => ContentItems::KIND_POST,
			// The kind it is listed as, which a ticker kept to kinds matches (#730).
			'listed'  => $item['kind'],
			'url'     => false === $largest ? '' : $largest['url'],
			'title'   => $card['title'],
			'bytes'   => false === $largest ? 0 : $largest['bytes'],
			// The card's text and picture, so a page that changed them is
			// shown anew.
			'version' => substr( md5( $item['url'] . '|' . $card['title'] . '|' . (string) $card['excerpt'] . '|' . ( false === $largest ? '' : $largest['url'] . '|' . $largest['bytes'] ) ), 0, 12 ),
			'seconds' => Media::seconds( $item ),
			'reload'  => 0,
			'same'    => false,
			'card'    => $card,
		) + $window;
		if ( array() !== $sources ) {
			$entry['sources'] = $sources;
		}
		if ( Posts::over( $item, $own ) ) {
			$entry['style'] = ContentItems::STYLE_OVER;
		}
		return $entry;
	}

	/**
	 * A link card (#180): the manager's title and text, the address's QR and
	 * the picture chosen for it, or none, which the panel draws as a card of
	 * text alone.
	 *
	 * @param array<string, mixed> $item   The item.
	 * @param array<string, mixed> $window The item's time window.
	 * @phpstan-param Window $window
	 * @phpstan-param Item $item
	 * @return Entry
	 */
	private static function link( array $item, array $window ): array {
		$sources = array();
		$chosen  = (int) $item['card_image'];
		if ( $chosen > 0 && true === Media::check( $chosen, ContentItems::KIND_IMAGE ) ) {
			$sources = Media::sources( $chosen );
		}
		$own = array() !== $sources;
		if ( ! $own && Posts::over( $item, $own ) ) {
			// Over the default image, as the manager chose (#472).
			$sources = Posts::defaultSources();
		}
		$largest = end( $sources );
		$card    = array(
			'title'    => $item['caption_title'],
			'excerpt'  => '' === $item['caption_text'] ? null : $item['caption_text'],
			'date'     => null,
			'category' => null,
			'link'     => $item['url'],
			'address'  => Posts::address( $item['url'] ),
		);
		$entry   = array(
			'id'      => $item['id'],
			'post'    => 0,
			'kind'    => ContentItems::KIND_POST,
			// The kind it is listed as, which a ticker kept to kinds matches (#730).
			'listed'  => $item['kind'],
			'url'     => false === $largest ? '' : $largest['url'],
			'title'   => $card['title'],
			'bytes'   => false === $largest ? 0 : $largest['bytes'],
			// The card's text and picture, so an edited card is shown anew.
			'version' => substr( md5( $item['url'] . '|' . $card['title'] . '|' . (string) $card['excerpt'] . '|' . ( false === $largest ? '' : $largest['url'] . '|' . $largest['bytes'] ) ), 0, 12 ),
			'seconds' => Media::seconds( $item ),
			'reload'  => 0,
			'same'    => false,
			'card'    => $card,
		) + $window;
		if ( array() !== $sources ) {
			$entry['sources'] = $sources;
		}
		if ( Posts::over( $item, $own ) ) {
			$entry['style'] = ContentItems::STYLE_OVER;
		}
		return $entry;
	}

	/**
	 * The versions of a card's picture: the image the manager chose or
	 * captured for it (#154) while it still passes as an image, else the
	 * page's own picture copied to this site, else none, which the caller
	 * replaces with the default post image (#472).
	 *
	 * @param array<string, mixed> $item    The item.
	 * @param array<string, mixed> $preview The page's preview.
	 * @phpstan-param Item $item
	 * @phpstan-param Preview $preview
	 * @return list<array{url: string, width: int, height: int, bytes: int}>
	 */
	private static function cardSources( array $item, array $preview ): array {
		$chosen = (int) $item['card_image'];
		if ( $chosen > 0 && true === Media::check( $chosen, ContentItems::KIND_IMAGE ) ) {
			$sources = Media::sources( $chosen );
			if ( array() !== $sources ) {
				return $sources;
			}
		}
		if ( null === $preview['image'] ) {
			return array();
		}
		return array(
			array(
				'url'    => PagePreview::imageUrl( $preview['image']['file'] ),
				'width'  => $preview['image']['width'],
				'height' => $preview['image']['height'],
				'bytes'  => $preview['image']['bytes'],
			),
		);
	}
}
