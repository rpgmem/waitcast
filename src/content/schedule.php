<?php
/**
 * What a panel plays today.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Content;

use WaitCast\Model\ContentItems;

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
 * `card` it draws ({@see Posts}).
 *
 * @phpstan-import-type Item from ContentItems
 * @phpstan-import-type Source from Media
 * @phpstan-import-type Card from Posts
 * @phpstan-type Entry array{id: int, kind: string, url: string, title: string, bytes: int, version: string, seconds: int, reload: int, same: bool, from: string|null, to: string|null, sources?: list<Source>, post?: int, card?: Card, artist?: string, album?: string}
 * @phpstan-type Manifest array{day: string, items: list<Entry>, music: list<Entry>, bytes: int, limit: int, over_limit: bool}
 */
final class Schedule {

	/**
	 * The cache a panel may fill, from the epic's decision 6.
	 */
	public const LIMIT_BYTES = 1024 * Media::MB;

	/**
	 * A panel's manifest for a day.
	 *
	 * @param array<string, mixed> $device The panel's row.
	 * @param string               $day    The day, `Y-m-d`, in the site's timezone.
	 * @return Manifest
	 */
	public static function manifest( array $device, string $day ): array {
		$visual = array();
		$music  = array();
		$bytes  = 0;
		foreach ( self::items( (int) $device['location_id'], (int) $device['id'], $day ) as $item ) {
			if ( ContentItems::KIND_POST === $item['kind'] ) {
				// A posts item plays as one card per post (#100).
				foreach ( Posts::entries( $item, self::window( $item ) ) as $entry ) {
					$bytes   += $entry['bytes'];
					$visual[] = $entry;
				}
				continue;
			}
			$entry = self::entry( $item, $day );
			if ( null === $entry ) {
				continue;
			}
			$bytes += $entry['bytes'];
			if ( ContentItems::KIND_MUSIC === $item['kind'] ) {
				$music[] = $entry;
			} else {
				$visual[] = $entry;
			}
		}
		return array(
			'day'        => $day,
			'items'      => $visual,
			'music'      => $music,
			'bytes'      => $bytes,
			'limit'      => self::LIMIT_BYTES,
			'over_limit' => $bytes > self::LIMIT_BYTES,
		);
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
		$weekday = (int) gmdate( 'w', (int) strtotime( $day . ' 00:00:00 UTC' ) );
		return array_values(
			array_filter(
				ContentItems::forLocation( $location ),
				static function ( array $item ) use ( $panel, $day, $weekday ): bool {
					$panels = ContentItems::panelIds( $item );
					return ( null === $item['starts_on'] || $item['starts_on'] <= $day )
						&& ( null === $item['ends_on'] || $item['ends_on'] >= $day )
						&& 0 !== ( $item['weekdays'] & ( 1 << $weekday ) )
						&& ( array() === $panels || in_array( $panel, $panels, true ) );
				}
			)
		);
	}

	/**
	 * An item's time window as the device reads it, `HH:MM` or null.
	 *
	 * @param array<string, mixed> $item The item.
	 * @phpstan-param Item $item
	 * @return array{from: string|null, to: string|null}
	 */
	private static function window( array $item ): array {
		return array(
			'from' => null === $item['time_from'] ? null : substr( $item['time_from'], 0, 5 ),
			'to'   => null === $item['time_to'] ? null : substr( $item['time_to'], 0, 5 ),
		);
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
		if ( ContentItems::KIND_PAGE === $item['kind'] ) {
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
		if ( ContentItems::KIND_IMAGE === $item['kind'] ) {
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
		}
		if ( ContentItems::KIND_MUSIC === $item['kind'] ) {
			// What the playlist may add to the name, as the panel chooses (#121).
			$track           = Media::track( $attachment );
			$entry['artist'] = $track['artist'];
			$entry['album']  = $track['album'];
		}
		return $entry;
	}
}
