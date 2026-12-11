<?php
/**
 * Ticket numbers.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Model;

use WaitCast\Database\Schema;

/**
 * One counter per location and day, so numbering restarts each morning and
 * every service of a location shares it: A023 and P024, never A023 and P023.
 */
final class Sequences {

	/**
	 * The next number of a location's day, taken in one statement.
	 *
	 * The row is created at 1 or incremented, and `LAST_INSERT_ID(expr)` hands
	 * the new value back on this connection only, so two issues at the same
	 * moment never read the same number.
	 *
	 * @param int    $location Location id.
	 * @param string $day      The day, `Y-m-d` in the site's timezone.
	 */
	public static function next( int $location, string $day ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table; a counter must never be read from a cache.
		$wpdb->query(
			$wpdb->prepare(
				'INSERT INTO %i (location_id, day, last) VALUES (%d, %s, LAST_INSERT_ID(1)) ON DUPLICATE KEY UPDATE last = LAST_INSERT_ID(last + 1)',
				Schema::table( Schema::SEQUENCES ),
				$location,
				$day
			)
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- reads the value the statement above set on this connection.
		return (int) $wpdb->get_var( 'SELECT LAST_INSERT_ID()' );
	}

	/**
	 * Make a location's day number on after a number (#349): the counter
	 * becomes at least `$number`, so a day that receives tickets carried
	 * from an earlier day numbers its own after the highest of them and a
	 * code never repeats. One statement; a counter already higher stays.
	 *
	 * @param int    $location Location id.
	 * @param string $day      The day, `Y-m-d`.
	 * @param int    $number   The highest number taken.
	 */
	public static function atLeast( int $location, string $day, int $number ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table; a counter must never be read from a cache.
		$wpdb->query(
			$wpdb->prepare(
				'INSERT INTO %i (location_id, day, last) VALUES (%d, %s, %d) ON DUPLICATE KEY UPDATE last = GREATEST(last, VALUES(last))',
				Schema::table( Schema::SEQUENCES ),
				$location,
				$day,
				$number
			)
		);
	}
}
