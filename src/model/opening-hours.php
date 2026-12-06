<?php
/**
 * A location's opening hours.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Model;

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
