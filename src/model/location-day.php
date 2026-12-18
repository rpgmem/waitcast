<?php
/**
 * A location's working day.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Model;

use DateTimeImmutable;
use DateTimeZone;

/**
 * The one place a location's day is decided (#348).
 *
 * A location's day ends at its `day_turnover`, a wall-clock time between
 * 00:00 and 12:00 in the site's timezone, instead of at midnight: with 04:00,
 * a ticket issued at 01:30 joins the previous day's queue and numbering. The
 * day is decided by comparing the moment with the instant the local date's
 * turnover falls on, never by subtracting a day's worth of seconds, so a day
 * the clock moves still turns over at the turnover's wall-clock time. A
 * turnover the clock skips begins the day when the clock jumps past it; one
 * the clock repeats begins it at its first occurrence, so the day never goes
 * back. With 00:00 every answer is the calendar date, as before the setting.
 *
 * An unknown location (a deleted one, or 0 where a caller has none) turns
 * over at midnight. The turnover is read through {@see Locations}, whose
 * reads are cached.
 */
final class LocationDay {

	/**
	 * The turnover of a location that has not changed it: midnight, the
	 * calendar date.
	 */
	public const MIDNIGHT = '00:00:00';

	/**
	 * The latest turnover allowed. A later one would make a morning belong to
	 * the day before.
	 */
	public const LATEST = '12:00:00';

	/**
	 * The turnover moves in steps of this many minutes.
	 */
	public const STEP_MINUTES = 15;

	/**
	 * A location's turnover, `H:i:s`.
	 *
	 * @param int $location Location id.
	 */
	public static function turnover( int $location ): string {
		$row   = $location > 0 ? Locations::find( $location ) : null;
		$value = null === $row ? '' : (string) ( $row['day_turnover'] ?? '' );
		return self::valid( $value ) ? $value : self::MIDNIGHT;
	}

	/**
	 * Whether a stored time is a turnover the setting allows: from 00:00 to
	 * 12:00, on a {@see self::STEP_MINUTES} step, with no seconds.
	 *
	 * @param string $time `H:i:s`.
	 */
	public static function valid( string $time ): bool {
		if ( 1 !== preg_match( '/^(\d{2}):(\d{2}):00$/', $time, $m ) ) {
			return false;
		}
		return $time <= self::LATEST && 0 === ( (int) $m[2] ) % self::STEP_MINUTES;
	}

	/**
	 * A location's working day at a moment, `Y-m-d`: the local date, or the
	 * date before it while the moment is before that date's turnover.
	 *
	 * @param int $location Location id.
	 * @param int $now      The moment, Unix UTC seconds.
	 */
	public static function day( int $location, int $now ): string {
		$date = ( new DateTimeImmutable( '@' . $now ) )->setTimezone( wp_timezone() )->format( 'Y-m-d' );
		if ( self::MIDNIGHT === self::turnover( $location ) || $now >= self::start( $location, $date ) ) {
			return $date;
		}
		return self::shift( $date, -1 );
	}

	/**
	 * The moment a location's working day begins: the day's date at the
	 * turnover, on the site's clock. When the clock skips the turnover that
	 * day, the day begins at the jump; when it repeats it, at the first time.
	 *
	 * @param int    $location Location id.
	 * @param string $day      The working day, `Y-m-d`.
	 * @return int Unix UTC seconds.
	 */
	public static function start( int $location, string $day ): int {
		$turnover = self::turnover( $location );
		$time     = array_map( 'intval', explode( ':', $turnover ) );
		$timezone = wp_timezone();
		$start    = ( new DateTimeImmutable( $day . ' 00:00:00', $timezone ) )->setTime( $time[0], $time[1], $time[2] );
		$moment   = $start->getTimestamp();
		if ( $start->format( 'H:i:s' ) === $turnover ) {
			return $moment;
		}
		// A skipped time is pushed past the jump; the day begins at the jump.
		$jumps = $timezone->getTransitions( $moment - 2 * HOUR_IN_SECONDS, $moment );
		$last  = is_array( $jumps ) ? end( $jumps ) : false;
		return is_array( $last ) && $last['ts'] <= $moment ? (int) $last['ts'] : $moment;
	}

	/**
	 * The last second of a location's working day: the second before the
	 * next day begins. A location that turns over at midnight ends at the
	 * day's 23:59:59, as the console and the pauses always did.
	 *
	 * @param int    $location Location id.
	 * @param string $day      The working day, `Y-m-d`.
	 * @return int Unix UTC seconds.
	 */
	public static function end( int $location, string $day ): int {
		if ( self::MIDNIGHT === self::turnover( $location ) ) {
			return ( new DateTimeImmutable( $day . ' 23:59:59', wp_timezone() ) )->getTimestamp();
		}
		return self::start( $location, self::shift( $day, 1 ) ) - 1;
	}

	/**
	 * The working day a location's day was closed on (#349), pending or
	 * applied, or null when none is recorded. A close only ever holds its own
	 * day: once the working day moves on, the location is open again.
	 *
	 * @param int $location Location id.
	 */
	public static function closedDay( int $location ): ?string {
		$row = $location > 0 ? Locations::find( $location ) : null;
		$day = null === $row ? '' : (string) ( $row['closed_day'] ?? '' );
		return '' === $day ? null : $day;
	}

	/**
	 * The working day a queue's day was closed on (#579), pending or
	 * applied, or null when none is recorded.
	 *
	 * @param int $queue Queue id.
	 */
	public static function queueClosedDay( int $queue ): ?string {
		$row = $queue > 0 ? Queues::find( $queue ) : null;
		$day = null === $row ? '' : (string) ( $row['closed_day'] ?? '' );
		return '' === $day ? null : $day;
	}

	/**
	 * Whether a queue's working day at a moment was closed (#579): its own
	 * close, or its location's.
	 *
	 * @param int $location Location id.
	 * @param int $queue    Queue id.
	 * @param int $now      The moment, Unix UTC seconds.
	 */
	public static function queueClosed( int $location, int $queue, int $now ): bool {
		return self::queueClosedOn( $location, $queue, self::day( $location, $now ) );
	}

	/**
	 * Whether a queue's working day was closed early (#579): its own close,
	 * or its location's.
	 *
	 * @param int    $location Location id.
	 * @param int    $queue    Queue id.
	 * @param string $day      The working day, `Y-m-d`.
	 */
	public static function queueClosedOn( int $location, int $queue, string $day ): bool {
		return self::closedDay( $location ) === $day || self::queueClosedDay( $queue ) === $day;
	}

	/**
	 * Whether a location's working day at a moment was closed (#349): from
	 * the close, while its Undo is still possible too, until the day turns
	 * over.
	 *
	 * @param int $location Location id.
	 * @param int $now      The moment, Unix UTC seconds.
	 */
	public static function closed( int $location, int $now ): bool {
		$day = self::closedDay( $location );
		return null !== $day && self::day( $location, $now ) === $day;
	}

	/**
	 * The locations whose working day at a moment is not yet the calendar
	 * date: those still before their turnover. Their earlier day is still
	 * open, so the daily job neither closes nor counts it.
	 *
	 * @param int $now The moment, Unix UTC seconds.
	 * @return array<int, string> Location id => its working day, `Y-m-d`.
	 */
	public static function held( int $now ): array {
		$today = (string) wp_date( 'Y-m-d', $now );
		$held  = array();
		foreach ( Locations::where() as $location ) {
			$day = self::day( (int) $location['id'], $now );
			if ( $day < $today ) {
				$held[ (int) $location['id'] ] = $day;
			}
		}
		return $held;
	}

	/**
	 * The locations that turn over later than midnight.
	 *
	 * @return array<int, string> Location id => its turnover, `H:i:s`.
	 */
	public static function late(): array {
		$late = array();
		foreach ( Locations::where() as $location ) {
			$turnover = self::turnover( (int) $location['id'] );
			if ( self::MIDNIGHT !== $turnover ) {
				$late[ (int) $location['id'] ] = $turnover;
			}
		}
		return $late;
	}

	/**
	 * A SQL condition that keeps the rows of closed days only: a `day` before
	 * the calendar date, except a held location's day that is still open.
	 * Built from fixed pieces, every value a placeholder.
	 *
	 * @param string             $today  The calendar date, `Y-m-d`.
	 * @param array<int, string> $held   {@see self::held()}.
	 * @param string             $prefix The table's alias with its dot, or empty.
	 * @return array{0: string, 1: list<int|string>} The condition and its values.
	 */
	public static function closedSql( string $today, array $held, string $prefix = '' ): array {
		$sql    = $prefix . 'day < %s';
		$args   = array( $today );
		$groups = array();
		foreach ( $held as $location => $day ) {
			$groups[ $day ][] = $location;
		}
		foreach ( $groups as $day => $locations ) {
			$sql .= ' AND NOT ( ' . $prefix . 'location_id IN (' . implode( ', ', array_fill( 0, count( $locations ), '%d' ) ) . ') AND ' . $prefix . 'day >= %s )';
			$args = array_merge( $args, $locations, array( (string) $day ) );
		}
		return array( '( ' . $sql . ' )', $args );
	}

	/**
	 * A date some days away, `Y-m-d`, by the calendar alone.
	 *
	 * @param string $date `Y-m-d`.
	 * @param int    $days Days to add, negative to go back.
	 */
	public static function shift( string $date, int $days ): string {
		return ( new DateTimeImmutable( $date . ' 12:00:00', new DateTimeZone( 'UTC' ) ) )->modify( sprintf( '%+d days', $days ) )->format( 'Y-m-d' );
	}
}
