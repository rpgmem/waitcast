<?php
/**
 * A location's opening hours.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Model;

use DateInterval;
use DateTimeImmutable;
use WaitCast\Database\Schema;
use WaitCast\Database\TableRepository;
use WP_Error;

/**
 * One row per location and weekday it opens; a weekday with no row is closed.
 *
 * The three times are wall-clock values in the site's timezone. A ticket is
 * issued from `opens` until `last_issue`, which leaves the time up to `closes`
 * for the queue to empty.
 */
final class OpeningHours extends TableRepository {

	protected const TABLE = Schema::HOURS;

	/**
	 * How many days ahead the next opening is looked for.
	 */
	public const LOOKAHEAD_DAYS = 14;

	/**
	 * How long before the opening and after the closing count as "before" and
	 * "after" (#189, #338).
	 */
	public const WINDOW = HOUR_IN_SECONDS;

	public const PHASE_OPEN   = 'open';
	public const PHASE_BEFORE = 'before';
	public const PHASE_AFTER  = 'after';
	public const PHASE_CLOSED = 'closed';

	protected const COLUMNS = array(
		'location_id' => array(
			'type' => 'int',
			'ref'  => Locations::class,
		),
		'weekday'     => array(
			'type'  => 'int',
			'range' => array( 0, 6 ),
		),
		'opens'       => array( 'type' => 'time' ),
		'closes'      => array( 'type' => 'time' ),
		'last_issue'  => array( 'type' => 'time' ),
	);

	/**
	 * Whether a location issues tickets at a moment.
	 *
	 * A closure or a holiday that day closes it, and so does a working day an
	 * operator or a manager closed (#349, {@see LocationDay::closed()}). A
	 * location with no hours configured is always open, so a new one works
	 * before anyone sets them; once any day has hours, a weekday without a
	 * row is closed. Inside an open day, a ticket is issued from `opens` up
	 * to, not including, `last_issue`.
	 *
	 * @param int $location Location id.
	 * @param int $now      The moment, Unix UTC seconds.
	 */
	public static function issuing( int $location, int $now ): bool {
		if ( LocationDay::closed( $location, $now ) || self::closed( $location, (string) wp_date( 'Y-m-d', $now ) ) ) {
			return false;
		}
		$hours = self::where( array( 'location_id' => $location ) );
		if ( ! $hours ) {
			return true;
		}
		$weekday = (int) wp_date( 'w', $now );
		$time    = (string) wp_date( 'H:i:s', $now );
		foreach ( $hours as $row ) {
			if ( $row['weekday'] === $weekday ) {
				return $row['opens'] <= $time && $time < $row['last_issue'];
			}
		}
		return false;
	}

	/**
	 * When a location stops issuing today, while it issues (#520): today's
	 * `last_issue`. Null when it does not issue now, and for a location with
	 * no hours, which never stops.
	 *
	 * @param int $location Location id.
	 * @param int $now      The moment, Unix UTC seconds.
	 * @return int|null Unix UTC seconds, or null.
	 */
	public static function issuingUntil( int $location, int $now ): ?int {
		if ( ! self::issuing( $location, $now ) ) {
			return null;
		}
		$day = self::today( $location, $now );
		return null === $day ? null : $day['last_issue'];
	}

	/**
	 * When a location next starts issuing after a moment, within two weeks.
	 *
	 * Skips its closed days, the holidays, the days without hours and an
	 * opening inside a working day that was closed (#349); today counts while
	 * `opens` is still ahead. A location with no hours configured never stops
	 * issuing, so it has no next opening.
	 *
	 * @param int $location Location id.
	 * @param int $now      The moment, Unix UTC seconds.
	 * @return int|null Unix UTC seconds, or null when nothing opens in that time.
	 */
	public static function nextOpening( int $location, int $now ): ?int {
		$hours = array();
		foreach ( self::where( array( 'location_id' => $location ) ) as $row ) {
			$hours[ (int) $row['weekday'] ] = (string) $row['opens'];
		}
		if ( ! $hours ) {
			return null;
		}
		$today  = new DateTimeImmutable( (string) wp_date( 'Y-m-d', $now ), wp_timezone() );
		$closed = array_flip(
			array_merge(
				array_map( 'strval', array_column( Closures::where( array( 'location_id' => $location ) ), 'day' ) ),
				array_column( Holidays::from( $today->format( 'Y-m-d' ) ), 'day' )
			)
		);
		$shut   = LocationDay::closedDay( $location );
		for ( $offset = 0; $offset < self::LOOKAHEAD_DAYS; $offset++ ) {
			$date    = $today->add( new DateInterval( 'P' . $offset . 'D' ) );
			$weekday = (int) $date->format( 'w' );
			if ( ! isset( $hours[ $weekday ] ) || isset( $closed[ $date->format( 'Y-m-d' ) ] ) ) {
				continue;
			}
			$time  = array_map( 'intval', explode( ':', $hours[ $weekday ] ) );
			$opens = $date->setTime( $time[0], $time[1] ?? 0, $time[2] ?? 0 )->getTimestamp();
			if ( $opens > $now && ( null === $shut || LocationDay::day( $location, $opens ) !== $shut ) ) {
				return $opens;
			}
		}
		return null;
	}

	/**
	 * A next opening in words, in the site's timezone: "at 07:00" today,
	 * "tomorrow at 07:00", otherwise the weekday.
	 *
	 * @param int $at  The opening, Unix UTC seconds.
	 * @param int $now The moment, Unix UTC seconds.
	 */
	public static function inWords( int $at, int $now ): string {
		$time = (string) wp_date( (string) get_option( 'time_format', 'H:i' ), $at );
		$day  = (string) wp_date( 'Y-m-d', $at );
		if ( wp_date( 'Y-m-d', $now ) === $day ) {
			/* translators: %s: the time a location opens again today. */
			return sprintf( __( 'at %s', 'waitcast' ), $time );
		}
		if ( wp_date( 'Y-m-d', $now + DAY_IN_SECONDS ) === $day ) {
			/* translators: %s: the time a location opens again tomorrow. */
			return sprintf( __( 'tomorrow at %s', 'waitcast' ), $time );
		}
		/* translators: 1: a weekday's name, 2: the time a location opens again that day. */
		return sprintf( __( '%1$s at %2$s', 'waitcast' ), (string) wp_date( 'l', $at ), $time );
	}

	/**
	 * Where a location stands at a moment (#189): `open` while it issues
	 * tickets, `before` within WINDOW of its next opening, `after` from
	 * today's last issue until WINDOW past today's closing (#338: from the
	 * last issue alone, a 16:30 last issue and a 17:00 close ended it at
	 * 17:30), and `closed` otherwise. Before wins when
	 * the two windows meet, since the next opening is what people arriving
	 * want; a closed day has neither, and a location with no hours is open.
	 *
	 * @param int      $location Location id.
	 * @param int      $now      The moment, Unix UTC seconds.
	 * @param int|null $next Its next opening, when the caller has it.
	 */
	public static function phase( int $location, int $now, ?int $next = null ): string {
		if ( self::issuing( $location, $now ) ) {
			return self::PHASE_OPEN;
		}
		$next ??= self::nextOpening( $location, $now );
		if ( null !== $next && $next - $now <= self::WINDOW ) {
			return self::PHASE_BEFORE;
		}
		// A working day closed early (#349) has no after phase: it is closed.
		$day = LocationDay::closed( $location, $now ) ? null : self::today( $location, $now );
		if ( null !== $day && $day['last_issue'] <= $now && $now < $day['closes'] + self::WINDOW ) {
			return self::PHASE_AFTER;
		}
		return self::PHASE_CLOSED;
	}

	/**
	 * Today's last issue and closing at a moment, or null on a day it does
	 * not open.
	 *
	 * @param int $location Location id.
	 * @param int $now      The moment, Unix UTC seconds.
	 * @return array{last_issue: int, closes: int}|null
	 */
	private static function today( int $location, int $now ): ?array {
		$day = (string) wp_date( 'Y-m-d', $now );
		if ( self::closed( $location, $day ) ) {
			return null;
		}
		$weekday = (int) wp_date( 'w', $now );
		$start   = new DateTimeImmutable( $day, wp_timezone() );
		$at      = static function ( string $time ) use ( $start ): int {
			$parts = array_map( 'intval', explode( ':', $time ) );
			return $start->setTime( $parts[0], $parts[1] ?? 0, $parts[2] ?? 0 )->getTimestamp();
		};
		foreach ( self::where( array( 'location_id' => $location ) ) as $row ) {
			if ( $row['weekday'] === $weekday ) {
				return array(
					'last_issue' => $at( (string) $row['last_issue'] ),
					'closes'     => $at( (string) $row['closes'] ),
				);
			}
		}
		return null;
	}

	/**
	 * Whether a location opens on a calendar date (#349): not one of its
	 * closed days nor a holiday, and a weekday with hours; with no hours
	 * configured at all, every such date opens.
	 *
	 * @param int    $location Location id.
	 * @param string $day      The date, `Y-m-d`.
	 */
	public static function opensOn( int $location, string $day ): bool {
		if ( self::closed( $location, $day ) ) {
			return false;
		}
		$hours = self::where( array( 'location_id' => $location ) );
		return ! $hours || null !== self::opensAt( $location, $day );
	}

	/**
	 * The moment a location opens on a calendar date by its hours (#349), or
	 * null when that weekday has none. Closed days are not asked here.
	 *
	 * @param int    $location Location id.
	 * @param string $day      The date, `Y-m-d`.
	 * @return int|null Unix UTC seconds.
	 */
	public static function opensAt( int $location, string $day ): ?int {
		$date    = new DateTimeImmutable( $day, wp_timezone() );
		$weekday = (int) $date->format( 'w' );
		foreach ( self::where( array( 'location_id' => $location ) ) as $row ) {
			if ( $row['weekday'] === $weekday ) {
				$time = array_map( 'intval', explode( ':', (string) $row['opens'] ) );
				return $date->setTime( $time[0], $time[1] ?? 0, $time[2] ?? 0 )->getTimestamp();
			}
		}
		return null;
	}

	/**
	 * Whether a location is closed on a day: its own closure, or a holiday of
	 * either kind (#200).
	 *
	 * @param int    $location Location id.
	 * @param string $day      The day, `Y-m-d`.
	 */
	public static function closed( int $location, string $day ): bool {
		return Holidays::closes( $day ) || array() !== Closures::where(
			array(
				'location_id' => $location,
				'day'         => $day,
			)
		);
	}

	/**
	 * The last issue falls inside the day's hours: opens < last issue <= closes.
	 *
	 * @param array<string, mixed> $row The row as it would be stored.
	 * @param int|null             $id  The row's id, null on insert.
	 */
	protected static function check( array $row, ?int $id ): ?WP_Error {
		unset( $id );
		if ( ! ( $row['opens'] < $row['last_issue'] && $row['last_issue'] <= $row['closes'] ) ) {
			return self::invalid( 'last_issue' );
		}
		return null;
	}
}
