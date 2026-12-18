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
 * One counter per location, day and kind, so numbering restarts each
 * morning. Under single numbering every ticket of a location shares the one
 * counter (kind ''): A023 and PA024, never A023 and PA023. Under separate
 * numbering (#502) priority tickets count on their own (kind `priority`)
 * and general ones on the '' counter: A023 and PA001.
 *
 * A ticket that opens with its queue's sector code (#569) counts on its
 * sector's counter (kind `s` + the code, `sRH`), and under separate
 * numbering its priority tickets on `sRHp`: each sector numbers from 001.
 * The counter follows the ticket's sector, not its queue, so a ticket
 * forwarded to another sector and carried to the next day stays on the
 * count it was numbered on.
 */
final class Sequences {

	/**
	 * The counter of priority tickets under separate numbering.
	 */
	public const KIND_PRIORITY = 'priority';

	/**
	 * The counter a ticket of a type takes in a location.
	 *
	 * @param array<string, mixed> $location The location row.
	 * @param string               $type     `general` or `priority`.
	 * @param string               $sector   The ticket's sector code, '' when its code opens with the service's letter.
	 */
	public static function kind( array $location, string $type, string $sector = '' ): string {
		$apart = Locations::NUMBERING_SEPARATE === ( $location['numbering'] ?? '' ) && 'priority' === $type;
		if ( '' !== $sector ) {
			return 's' . $sector . ( $apart ? 'p' : '' );
		}
		return $apart ? self::KIND_PRIORITY : '';
	}

	/**
	 * The next number of a location's day, taken in one statement.
	 *
	 * The row is created at 1 or incremented, and `LAST_INSERT_ID(expr)` hands
	 * the new value back on this connection only, so two issues at the same
	 * moment never read the same number.
	 *
	 * @param int    $location Location id.
	 * @param string $day      The day, `Y-m-d` in the site's timezone.
	 * @param string $kind     The counter, from {@see kind()}.
	 */
	public static function next( int $location, string $day, string $kind = '' ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table; a counter must never be read from a cache.
		$wpdb->query(
			$wpdb->prepare(
				'INSERT INTO %i (location_id, day, kind, last) VALUES (%d, %s, %s, LAST_INSERT_ID(1)) ON DUPLICATE KEY UPDATE last = LAST_INSERT_ID(last + 1)',
				Schema::table( Schema::SEQUENCES ),
				$location,
				$day,
				$kind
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
	 * @param string $kind     The counter, from {@see kind()}.
	 */
	public static function atLeast( int $location, string $day, int $number, string $kind = '' ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table; a counter must never be read from a cache.
		$wpdb->query(
			$wpdb->prepare(
				'INSERT INTO %i (location_id, day, kind, last) VALUES (%d, %s, %s, %d) ON DUPLICATE KEY UPDATE last = GREATEST(last, VALUES(last))',
				Schema::table( Schema::SEQUENCES ),
				$location,
				$day,
				$kind,
				$number
			)
		);
	}
}
