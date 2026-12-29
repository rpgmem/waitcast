<?php
/**
 * The outside feeds a headlines ticker reads.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Content;

use SimplePie\SimplePie;
use WaitCast\Model\ContentItems;
use WaitCast\Panel\Signal;

/**
 * The RSS and Atom feeds of the headlines tickers (#648), read by the site
 * and never by a panel.
 *
 * WP-Cron reads each address a ticker names, at most as often as the most
 * eager of the tickers naming it asks (`ticker_every`, in minutes), and keeps
 * the plain titles and dates in one option, not autoloaded. A panel gets the
 * titles inside its content manifest; when they change, the refresh marks the
 * content signal of every location whose tickers read that address, so the
 * panels ask for the manifest once. A read that fails keeps the titles read
 * before, tries again after {@see self::RETRY}, and is reported from the
 * moment it first failed until a read succeeds again (Overview → Needs a look
 * and the ticker's own line on Content).
 *
 * The request is WordPress's `fetch_feed()`, whose file class goes through
 * `wp_safe_remote_request()`, so an address of the local network is refused
 * when the site reads it, and shows as a failing feed. SimplePie's own cache is
 * turned off for the request: the option is the cache, and its age is the
 * ticker's interval.
 *
 * @phpstan-type Headline array{title: string, at: int|null}
 * @phpstan-type Entry array{title: string, items: list<Headline>, fetched_at: int, tried_at: int, failing_since: int}
 * @phpstan-type Line array{text: string, source: string, at: int|null}
 * @phpstan-type Status array{url: string, ok: bool, text: string}
 */
final class TickerFeeds {

	/**
	 * The option that keeps what each address answered, by address.
	 */
	public const OPTION = 'waitcast_ticker_feeds';

	/**
	 * The WP-Cron event that reads the feeds that are due.
	 */
	public const HOOK = 'waitcast_ticker_feeds_refresh';

	/**
	 * Seconds before a failed read is tried again.
	 */
	public const RETRY = 10 * MINUTE_IN_SECONDS;

	/**
	 * Seconds a read may take.
	 */
	public const TIMEOUT = 10;

	/**
	 * The titles kept per feed: more than a ticker shows (POST_COUNT_MAX)
	 * after skipping the newest (POST_OFFSET_MAX).
	 */
	public const KEEP = ContentItems::POST_COUNT_MAX + ContentItems::POST_OFFSET_MAX;

	/**
	 * Characters kept of an item's description when it stands in for a
	 * missing title (#1035): a headline's length, not a summary's.
	 */
	public const SUMMARY_MAX = 160;

	/**
	 * Listen for the refresh. Default priority: nothing else runs on it.
	 */
	public static function register(): void {
		add_action( self::HOOK, array( self::class, 'refresh' ) );
	}

	/**
	 * Take the event off, on deactivation.
	 */
	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::HOOK );
	}

	/**
	 * Put a refresh on the queue unless one waits there already: on a save
	 * of a ticker, and when a panel's manifest finds a feed due.
	 */
	public static function schedule(): void {
		if ( false === wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_single_event( time(), self::HOOK );
		}
	}

	/**
	 * A ticker's titles from its feeds, as kept: each feed's own, newer
	 * than `post_days` when set (an undated title is kept), newest first,
	 * after skipping the newest `post_offset`, at most `post_count`, named by
	 * the feed's name or else its own title. Schedules a refresh when a feed
	 * is due.
	 *
	 * @param array<string, mixed> $item The ticker.
	 * @param int                  $now  Unix UTC seconds.
	 * @return list<Line>
	 */
	public static function lines( array $item, int $now ): array {
		return array_merge( array(), ...self::groups( $item, $now ) );
	}

	/**
	 * A ticker's titles from its feeds as {@see self::lines()} reads them,
	 * one list per feed in the ticker's order (#675), so the titles can be
	 * ordered by source; a feed never read yet has none.
	 *
	 * @param array<string, mixed> $item The ticker.
	 * @param int                  $now  Unix UTC seconds.
	 * @return list<list<Line>>
	 */
	public static function groups( array $item, int $now ): array {
		$feeds = ContentItems::feeds( $item );
		if ( null === $feeds || ContentItems::TICKER_POSTS === ( $item['ticker_source'] ?? '' ) ) {
			return array();
		}
		$entries = self::entries();
		$every   = max( ContentItems::FEED_EVERY_RANGE[0], (int) ( $item['ticker_every'] ?? 0 ) ) * MINUTE_IN_SECONDS;
		$days    = (int) ( $item['post_days'] ?? 0 );
		$lines   = array();
		$due     = false;
		foreach ( $feeds as $feed ) {
			$entry = $entries[ $feed['url'] ] ?? null;
			$due   = $due || self::due( $entry, $every, $now );
			if ( null === $entry ) {
				continue;
			}
			$titles = array_values(
				array_filter(
					$entry['items'],
					static fn( array $headline ): bool => 0 === $days || null === $headline['at'] || $headline['at'] >= $now - $days * DAY_IN_SECONDS
				)
			);
			$titles = array_slice( self::newestFirst( $titles ), (int) ( $item['post_offset'] ?? 0 ), max( 1, (int) ( $item['post_count'] ?? 1 ) ) );
			$source = '' !== $feed['name'] ? $feed['name'] : ( '' !== $entry['title'] ? $entry['title'] : (string) wp_parse_url( $feed['url'], PHP_URL_HOST ) );
			$group  = array();
			foreach ( $titles as $headline ) {
				$group[] = array(
					'text'   => $headline['title'],
					'source' => $source,
					'at'     => $headline['at'],
				);
			}
			if ( array() !== $group ) {
				$lines[] = $group;
			}
		}
		if ( $due ) {
			self::schedule();
		}
		return $lines;
	}

	/**
	 * Titles newest first, the undated ones last in the order they came.
	 *
	 * @template T of array{at: int|null}
	 * @param array<int, array<string, mixed>> $titles The titles.
	 * @phpstan-param list<T> $titles
	 * @return list<T>
	 */
	public static function newestFirst( array $titles ): array {
		$order = array_keys( $titles );
		usort(
			$order,
			static fn( int $a, int $b ): int => array( null === $titles[ $a ]['at'] ? 1 : 0, -( $titles[ $a ]['at'] ?? 0 ), $a ) <=> array( null === $titles[ $b ]['at'] ? 1 : 0, -( $titles[ $b ]['at'] ?? 0 ), $b )
		);
		return array_map( static fn( int $key ): array => $titles[ $key ], $order );
	}

	/**
	 * What each of a ticker's feeds last did, for its line on Content: when
	 * it was read and how many titles it gave, or since when it fails, or
	 * that it was never read yet.
	 *
	 * @param array<string, mixed> $item The ticker.
	 * @return list<Status>
	 */
	public static function status( array $item ): array {
		$entries = self::entries();
		$status  = array();
		foreach ( ContentItems::feeds( $item ) ?? array() as $feed ) {
			$entry    = $entries[ $feed['url'] ] ?? null;
			$status[] = array(
				'url'  => $feed['url'],
				'ok'   => null !== $entry && 0 === $entry['failing_since'],
				'text' => self::describe( $feed, $entry ),
			);
		}
		return $status;
	}

	/**
	 * The feeds that fail now, for Needs a look: each address once, with the
	 * moment it first failed.
	 *
	 * @return list<array{url: string, since: int}>
	 */
	public static function failing(): array {
		$failing = array();
		foreach ( self::entries() as $url => $entry ) {
			if ( $entry['failing_since'] > 0 ) {
				$failing[] = array(
					'url'   => $url,
					'since' => $entry['failing_since'],
				);
			}
		}
		return $failing;
	}

	/**
	 * Read every feed a ticker names that is due, once per address, and drop
	 * the addresses no ticker names any more; mark the content signal of the
	 * locations whose tickers read an address whose titles changed. Runs
	 * from WP-Cron.
	 */
	public static function refresh(): void {
		$now     = time();
		$entries = self::entries();
		$wanted  = self::wanted();
		$kept    = array();
		foreach ( $wanted as $url => $want ) {
			$entry = $entries[ $url ] ?? null;
			if ( ! self::due( $entry, $want['every'], $now ) ) {
				if ( null !== $entry ) {
					$kept[ $url ] = $entry;
				}
				continue;
			}
			$read = self::fetch( $url );
			if ( null !== $read ) {
				$kept[ $url ] = $read + array(
					'fetched_at'    => $now,
					'tried_at'      => $now,
					'failing_since' => 0,
				);
				if ( null === $entry || $entry['items'] !== $read['items'] || $entry['title'] !== $read['title'] ) {
					foreach ( $want['locations'] as $location ) {
						Signal::mark( $location, Signal::CONTENT );
					}
				}
				continue;
			}
			$kept[ $url ] = array(
				'title'         => $entry['title'] ?? '',
				'items'         => $entry['items'] ?? array(),
				'fetched_at'    => $entry['fetched_at'] ?? 0,
				'tried_at'      => $now,
				'failing_since' => ( $entry['failing_since'] ?? 0 ) > 0 ? (int) $entry['failing_since'] : $now,
			);
		}
		if ( array() === $kept ) {
			delete_option( self::OPTION );
			return;
		}
		update_option( self::OPTION, $kept, false );
	}

	/**
	 * A feed's title and its newest titles, plain, or null when the address
	 * did not answer with a feed.
	 *
	 * @param string $url The feed's address.
	 * @return array{title: string, items: list<Headline>}|null
	 */
	public static function fetch( string $url ): ?array {
		$options = static function ( SimplePie $feed ): void {
			$feed->enable_cache( false );
			$feed->set_timeout( self::TIMEOUT );
		};
		add_action( 'wp_feed_options', $options );
		$feed = fetch_feed( $url );
		remove_action( 'wp_feed_options', $options );
		if ( is_wp_error( $feed ) ) {
			return null;
		}
		$items = array();
		foreach ( $feed->get_items( 0, self::KEEP ) as $entry ) {
			// A feed often escapes its markup once more than it means to,
			// so what decoding lays bare is stripped again.
			$title = trim( wp_strip_all_tags( Posts::plain( (string) $entry->get_title() ) ) );
			if ( '' === $title ) {
				// RSS 2.0 makes the title optional when the description is
				// there, and some feeds publish no title at all (#1035).
				$title = self::summary( (string) $entry->get_description() );
			}
			if ( '' === $title ) {
				// Kept out here and again on reading (`entries()`).
				continue;
			}
			$at      = (int) $entry->get_date( 'U' );
			$items[] = array(
				'title' => $title,
				'at'    => $at > 0 ? $at : null,
			);
		}
		return array(
			'title' => Posts::plain( (string) $feed->get_title() ),
			'items' => $items,
		);
	}

	/**
	 * An item's description as a headline (#1035): plain, on one line, cut
	 * at a word within {@see self::SUMMARY_MAX} characters with an ellipsis.
	 *
	 * @param string $description The item's description, as the feed has it.
	 */
	public static function summary( string $description ): string {
		$text = trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( Posts::plain( $description ) ) ) );
		if ( mb_strlen( $text ) <= self::SUMMARY_MAX ) {
			return $text;
		}
		$cut   = mb_substr( $text, 0, self::SUMMARY_MAX - 1 );
		$space = mb_strrpos( $cut, ' ' );
		return rtrim( false === $space ? $cut : mb_substr( $cut, 0, $space ), " \t,;:.-" ) . '…';
	}

	/**
	 * Whether an address is due a read: never read, or read longer ago than
	 * its interval and not tried in the last {@see self::RETRY}.
	 *
	 * @param array<string, mixed>|null $entry What it answered, or null.
	 * @param int                       $every Seconds between reads.
	 * @param int                       $now   Unix UTC seconds.
	 * @phpstan-param Entry|null $entry
	 */
	private static function due( ?array $entry, int $every, int $now ): bool {
		return null === $entry || ( $entry['fetched_at'] <= $now - $every && $entry['tried_at'] <= $now - self::RETRY );
	}

	/**
	 * Every address a ticker names, with the shortest interval asked for it
	 * and the locations that read it.
	 *
	 * @return array<string, array{every: int, locations: list<int>}>
	 */
	private static function wanted(): array {
		$wanted = array();
		foreach ( ContentItems::where( array( 'kind' => ContentItems::KIND_TICKER ) ) as $item ) {
			if ( ContentItems::TICKER_POSTS === $item['ticker_source'] ) {
				continue;
			}
			$every = max( ContentItems::FEED_EVERY_RANGE[0], (int) $item['ticker_every'] ) * MINUTE_IN_SECONDS;
			foreach ( ContentItems::feeds( $item ) ?? array() as $feed ) {
				$want                   = $wanted[ $feed['url'] ] ?? array(
					'every'     => $every,
					'locations' => array(),
				);
				$want['every']          = min( $want['every'], $every );
				$want['locations'][]    = (int) $item['location_id'];
				$want['locations']      = array_values( array_unique( $want['locations'] ) );
				$wanted[ $feed['url'] ] = $want;
			}
		}
		return $wanted;
	}

	/**
	 * One feed's line on Content.
	 *
	 * @param array{url: string, name: string} $feed  The feed.
	 * @param array<string, mixed>|null        $entry What it answered, or null.
	 * @phpstan-param Entry|null $entry
	 */
	private static function describe( array $feed, ?array $entry ): string {
		if ( null === $entry ) {
			return __( 'Not read yet: the site reads it in the next minutes.', 'waitcast' );
		}
		$time = (string) get_option( 'time_format' );
		if ( $entry['failing_since'] > 0 && array() === $entry['items'] ) {
			return sprintf(
				/* translators: %s: a time. */
				__( 'Failing since %s; it has no headline to show yet.', 'waitcast' ),
				wp_date( $time, $entry['failing_since'] )
			);
		}
		if ( $entry['failing_since'] > 0 ) {
			return sprintf(
				/* translators: 1: a time, 2: how many titles stay on the panels. */
				_n( 'Failing since %1$s; its last %2$d headline stays on the panels.', 'Failing since %1$s; its last %2$d headlines stay on the panels.', count( $entry['items'] ), 'waitcast' ),
				wp_date( $time, $entry['failing_since'] ),
				count( $entry['items'] )
			);
		}
		$name = '' !== $feed['name'] ? $feed['name'] : $entry['title'];
		return sprintf(
			/* translators: 1: a time, 2: how many titles, 3: the feed's name. */
			_n( 'Read at %1$s: %2$d headline from %3$s.', 'Read at %1$s: %2$d headlines from %3$s.', count( $entry['items'] ), 'waitcast' ),
			wp_date( $time, $entry['fetched_at'] ),
			count( $entry['items'] ),
			'' !== $name ? $name : (string) wp_parse_url( $feed['url'], PHP_URL_HOST )
		);
	}

	/**
	 * What every address answered, each entry checked.
	 *
	 * @return array<string, Entry>
	 */
	private static function entries(): array {
		$stored  = get_option( self::OPTION, array() );
		$entries = array();
		foreach ( is_array( $stored ) ? $stored : array() as $url => $entry ) {
			if ( ! is_string( $url ) || ! is_array( $entry ) ) {
				continue;
			}
			$items = array();
			foreach ( is_array( $entry['items'] ?? null ) ? $entry['items'] : array() as $headline ) {
				if ( is_array( $headline ) && is_string( $headline['title'] ?? null ) && '' !== $headline['title'] ) {
					$items[] = array(
						'title' => $headline['title'],
						'at'    => is_int( $headline['at'] ?? null ) ? $headline['at'] : null,
					);
				}
			}
			$entries[ $url ] = array(
				'title'         => is_string( $entry['title'] ?? null ) ? $entry['title'] : '',
				'items'         => $items,
				'fetched_at'    => (int) ( $entry['fetched_at'] ?? 0 ),
				'tried_at'      => (int) ( $entry['tried_at'] ?? 0 ),
				'failing_since' => (int) ( $entry['failing_since'] ?? 0 ),
			);
		}
		return $entries;
	}
}
