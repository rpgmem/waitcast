<?php
/**
 * What each panel showed, per day (#649).
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Reports;

use DateInterval;
use DateTimeImmutable;
use WaitCast\Content\Kinds;
use WaitCast\Database\Schema;

/**
 * A panel's daily totals of what it showed: a content item, a post of a
 * posts item, a panel message or an emergency notice.
 *
 * The panel counts on its own and sends the running totals of the days it
 * has not finished sending with its health report; a total is kept by the
 * greater value, so a report sent twice never counts twice. A day takes a
 * report for {@see LATE_DAYS} days, for a panel that was offline, and then
 * stays as it is. No person, address or device detail is kept.
 *
 * @phpstan-type Play array{
 *     day: string,
 *     kind: string,
 *     ref: string,
 *     title: string,
 *     plays: int,
 *     seconds: int,
 *     first_at: int,
 *     last_at: int
 * }
 */
final class Plays {

	/**
	 * A panel message.
	 */
	public const KIND_MESSAGE = 'message';

	/**
	 * An emergency notice.
	 */
	public const KIND_EMERGENCY = 'emergency';

	/**
	 * How many days back a report may still change a day.
	 */
	public const LATE_DAYS = 7;

	/**
	 * The most rows one report may carry; the rest waits for the next one.
	 */
	public const MAX_ROWS = 300;

	/**
	 * The longest title kept, as the column holds it.
	 */
	public const TITLE_MAX = 120;

	/**
	 * The most plays one row may claim in a day.
	 */
	public const MAX_PLAYS = 100000;

	/**
	 * A message or a notice's id, as `Panel\Messages` and `Panel\Emergency` make it.
	 */
	private const NOTICE_REF = '/^[0-9a-f]{16}$/';

	/**
	 * Record what a panel reports, from the field `plays` of its health
	 * report. A row that is not of the expected shape, of a day outside
	 * the window or of a kind that is none is left out.
	 *
	 * @param int   $device   The panel's id.
	 * @param int   $location The panel's location.
	 * @param mixed $input    The rows sent.
	 * @param int   $now      Unix UTC timestamp.
	 * @return int The rows written.
	 */
	public static function record( int $device, int $location, mixed $input, int $now ): int {
		$rows = self::clean( $input, $now );
		if ( array() === $rows ) {
			return 0;
		}
		global $wpdb;
		$values = array();
		$args   = array( Schema::table( Schema::PLAYS ) );
		foreach ( $rows as $row ) {
			$values[] = '(%s, %d, %s, %s, %d, %s, %d, %d, %d, %d)';
			array_push( $args, $row['day'], $device, $row['kind'], $row['ref'], $location, $row['title'], $row['plays'], $row['seconds'], $row['first_at'], $row['last_at'] );
		}
		$sql = 'INSERT INTO %i (day, device_id, kind, ref, location_id, title, plays, seconds, first_at, last_at) VALUES ' . implode( ', ', $values )
			. ' ON DUPLICATE KEY UPDATE location_id = VALUES(location_id), title = VALUES(title), plays = GREATEST(plays, VALUES(plays)), seconds = GREATEST(seconds, VALUES(seconds)), first_at = LEAST(first_at, VALUES(first_at)), last_at = GREATEST(last_at, VALUES(last_at))';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- the plugin's own table, written once per report; the VALUES list is fixed placeholder groups and every value goes through prepare().
		$wpdb->query( $wpdb->prepare( $sql, ...$args ) );
		return count( $rows );
	}

	/**
	 * The rows a report may hold, each of its type.
	 *
	 * The instants come as the seconds since (`first_ago`, `last_ago`),
	 * never from the panel's clock, and are held inside the row's day.
	 *
	 * @param mixed $input The rows sent.
	 * @param int   $now   Unix UTC timestamp.
	 * @return list<Play>
	 */
	public static function clean( mixed $input, int $now ): array {
		if ( ! is_array( $input ) ) {
			return array();
		}
		$days = self::days( $now );
		$rows = array();
		foreach ( array_slice( array_values( $input ), 0, self::MAX_ROWS ) as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$day   = is_string( $row['day'] ?? null ) ? $row['day'] : '';
			$kind  = is_string( $row['kind'] ?? null ) ? $row['kind'] : '';
			$ref   = is_string( $row['ref'] ?? null ) ? $row['ref'] : '';
			$first = self::count( $row['first_ago'] ?? null, PHP_INT_MAX );
			$last  = self::count( $row['last_ago'] ?? null, PHP_INT_MAX );
			if ( ! isset( $days[ $day ] ) || ! self::refers( $kind, $ref ) || null === $first || null === $last ) {
				continue;
			}
			[ $start, $end ] = $days[ $day ];
			$first_at        = min( max( $now - $first, $start ), $end );
			$last_at         = min( max( $now - $last, $first_at ), $end );
			$rows[]          = array(
				'day'      => $day,
				'kind'     => $kind,
				'ref'      => $ref,
				'title'    => self::title( $row['title'] ?? null ),
				'plays'    => self::count( $row['plays'] ?? null, self::MAX_PLAYS ) ?? 0,
				'seconds'  => self::count( $row['seconds'] ?? null, DAY_IN_SECONDS ) ?? 0,
				'first_at' => $first_at,
				'last_at'  => $last_at,
			);
		}
		return $rows;
	}

	/**
	 * Whether a reference names something of its kind: a content item's
	 * id, `item:post` for a kind that counts per post, a message's or a
	 * notice's id.
	 *
	 * @param string $kind The kind sent.
	 * @param string $ref  The reference sent.
	 */
	public static function refers( string $kind, string $ref ): bool {
		if ( self::KIND_MESSAGE === $kind || self::KIND_EMERGENCY === $kind ) {
			return 1 === preg_match( self::NOTICE_REF, $ref );
		}
		$counts = Kinds::value( $kind, 'counts', null );
		if ( Kinds::COUNTS_POST === $counts ) {
			return 1 === preg_match( '/^[1-9][0-9]{0,18}:[1-9][0-9]{0,18}$/', $ref );
		}
		return null !== $counts && 1 === preg_match( '/^[1-9][0-9]{0,18}$/', $ref );
	}

	/**
	 * The days a report may change, each with its first and last second:
	 * today and the {@see LATE_DAYS} before it, on the site's calendar.
	 *
	 * @param int $now Unix UTC timestamp.
	 * @return array<string, array{0: int, 1: int}>
	 */
	public static function days( int $now ): array {
		$today = ( new DateTimeImmutable( '@' . $now ) )->setTimezone( wp_timezone() )->setTime( 0, 0 );
		$days  = array();
		for ( $back = 0; $back <= self::LATE_DAYS; $back++ ) {
			$day                             = $today->sub( new DateInterval( 'P' . $back . 'D' ) );
			$days[ $day->format( 'Y-m-d' ) ] = array( $day->getTimestamp(), $day->add( new DateInterval( 'P1D' ) )->getTimestamp() - 1 );
		}
		return $days;
	}

	/**
	 * A title as kept: plain text on one line, cut at {@see TITLE_MAX}.
	 *
	 * @param mixed $value The value sent.
	 */
	private static function title( mixed $value ): string {
		if ( ! is_string( $value ) ) {
			return '';
		}
		return mb_substr( trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $value ) ) ), 0, self::TITLE_MAX );
	}

	/**
	 * A whole number from zero up to a cap, or null for anything else.
	 *
	 * @param mixed $value The value sent.
	 * @param int   $max   The largest kept; a larger one is cut to it.
	 */
	private static function count( mixed $value, int $max ): ?int {
		if ( ! is_int( $value ) || $value < 0 ) {
			return null;
		}
		return min( $value, $max );
	}
}
