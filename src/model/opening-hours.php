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
	 * A closure that day closes it. A location with no hours configured is
	 * always open, so a new one works before anyone sets them; once any day
	 * has hours, a weekday without a row is closed. Inside an open day, a
	 * ticket is issued from `opens` up to, not including, `last_issue`.
	 *
	 * @param int $location Location id.
	 * @param int $now      The moment, Unix UTC seconds.
	 */
	public static function issuing( int $location, int $now ): bool {
		if ( Closures::where(
			array(
				'location_id' => $location,
				'day'         => wp_date( 'Y-m-d', $now ),
			)
		) ) {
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
	 * When a location next starts issuing after a moment, within two weeks.
	 *
	 * Skips the days it is closed and those without hours; today counts while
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
		$closed = array_flip( array_map( 'strval', array_column( Closures::where( array( 'location_id' => $location ) ), 'day' ) ) );
		$today  = new DateTimeImmutable( (string) wp_date( 'Y-m-d', $now ), wp_timezone() );
		for ( $offset = 0; $offset < self::LOOKAHEAD_DAYS; $offset++ ) {
			$date    = $today->add( new DateInterval( 'P' . $offset . 'D' ) );
			$weekday = (int) $date->format( 'w' );
			if ( ! isset( $hours[ $weekday ] ) || isset( $closed[ $date->format( 'Y-m-d' ) ] ) ) {
				continue;
			}
			$time  = array_map( 'intval', explode( ':', $hours[ $weekday ] ) );
			$opens = $date->setTime( $time[0], $time[1] ?? 0, $time[2] ?? 0 )->getTimestamp();
			if ( $opens > $now ) {
				return $opens;
			}
		}
		return null;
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
