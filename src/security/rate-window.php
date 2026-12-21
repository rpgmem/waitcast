<?php
/**
 * Attempts counted in a fixed window, in one statement.
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Security;

use WaitCast\Database\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Counts the attempts of a subject (a device, a hashed address) in a window
 * that opens at its first attempt and does not move with the next ones
 * (#703).
 *
 * The count is decided by the database in the one statement that adds to it
 * (`INSERT … ON DUPLICATE KEY UPDATE`), never read first and written back:
 * two requests at the same moment that both read the same count would both
 * write count + 1 and pass a limit together. The answer is read after the
 * write, so a request that raced another sees at least its own attempt,
 * which can only make a limit stricter.
 *
 * Every attempt counts, a refused one too, so a caller probes no faster than
 * the limit allows. A window that has ended is reset by the next attempt and
 * deleted by the daily job (`purge()`).
 */
final class RateWindow {

	/**
	 * The scopes, one per limit. Stored, so never renamed.
	 */
	public const ISSUE   = 'issue';
	public const BOOK    = 'book';
	public const LOOKUP  = 'lookup';
	public const PAIRING = 'pairing';

	/**
	 * One run of the device check at a time (#710): a window, not a count of
	 * attempts, whose first hit is the run that works.
	 */
	public const DEVICE_ALERT = 'device-alert';

	/**
	 * Count one attempt and answer how many the window holds with it.
	 *
	 * @param string $scope   One of the scope constants.
	 * @param string $subject What is limited: a device id, a hashed address.
	 * @param int    $window  The window's length in seconds.
	 * @param int    $now     Unix UTC seconds.
	 * @return int The attempts in the window, this one included.
	 */
	public static function hit( string $scope, string $subject, int $window, int $now ): int {
		global $wpdb;
		$table = $wpdb->prefix . Schema::RATE_WINDOWS;
		$ended = $now - $window;
		// MySQL assigns left to right, so `started_at` changes last and the
		// two conditions before it still read the window's old start.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a counter must be written where every request sees it; a cache would split it.
		$wpdb->query(
			$wpdb->prepare(
				'INSERT INTO %i (scope, subject, started_at, hits, expires_at) VALUES (%s, %s, %d, 1, %d)
				ON DUPLICATE KEY UPDATE
					hits = IF(started_at <= %d, 1, hits + 1),
					expires_at = IF(started_at <= %d, %d, expires_at),
					started_at = IF(started_at <= %d, %d, started_at)',
				$table,
				$scope,
				$subject,
				$now,
				$now + $window,
				$ended,
				$ended,
				$now + $window,
				$ended,
				$now
			)
		);
		return self::count( $scope, $subject, $window, $now );
	}

	/**
	 * The attempts of an open window, without adding one.
	 *
	 * @param string $scope   One of the scope constants.
	 * @param string $subject What is limited.
	 * @param int    $window  The window's length in seconds.
	 * @param int    $now     Unix UTC seconds.
	 * @return int 0 when no window is open.
	 */
	public static function count( string $scope, string $subject, int $window, int $now ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the counter is read where it was written; a cached read would let a limit leak.
		$hits = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT hits FROM %i WHERE scope = %s AND subject = %s AND started_at > %d',
				$wpdb->prefix . Schema::RATE_WINDOWS,
				$scope,
				$subject,
				$now - $window
			)
		);
		return null === $hits ? 0 : (int) $hits;
	}

	/**
	 * Delete the windows that have ended.
	 *
	 * @param int $now Unix UTC seconds.
	 * @return int The rows deleted.
	 */
	public static function purge( int $now ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- housekeeping of the plugin's own table.
		$deleted = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE expires_at <= %d', $wpdb->prefix . Schema::RATE_WINDOWS, $now ) );
		return is_int( $deleted ) ? $deleted : 0;
	}
}
