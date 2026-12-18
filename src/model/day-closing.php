<?php
/**
 * Closing a working day early, for a location or a queue.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Model;

use WaitCast\Database\Schema;

/**
 * The conditional writes that record, take back and settle an early close
 * of a working day ({@see \WaitCast\Queue\DayClose}). A location's close
 * (#349) and a queue's (#579) keep the same four columns: `closed_day`,
 * `closing_at`, `closing_mode` and `closing_by`; each write is one
 * conditional update, so of two actors at once only one wins.
 *
 * The using repository supplies `TABLE` and `changed()`.
 */
trait DayClosing {

	/**
	 * Start closing a working day (#349, #579): record the day, when,
	 * how its waiting tickets go and who asked, in one conditional update, so
	 * of two closes at once only one is recorded. Refused while that day is
	 * already closed or another close is pending.
	 *
	 * @param int    $id   The row's id.
	 * @param string $day  The working day, `Y-m-d`.
	 * @param string $mode One of {@see self::LEFTOVER_MODES}.
	 * @param int    $user Who closes it.
	 * @param int    $now  The moment, Unix UTC seconds.
	 * @return bool Whether this call recorded it.
	 */
	public static function beginClose( int $id, string $day, string $mode, int $user, int $now ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, a write that retires its cache below.
		$done = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET closed_day = %s, closing_at = %d, closing_mode = %s, closing_by = %d WHERE id = %d AND closing_at IS NULL AND ( closed_day IS NULL OR closed_day <> %s )',
				Schema::table( self::TABLE ),
				$day,
				$now,
				$mode,
				$user,
				$id,
				$day
			)
		);
		return self::wrote( $done );
	}

	/**
	 * Take back a close still pending (#349, #579): only the one that began at
	 * `$closing_at`, so an undo a moment late never takes back another.
	 *
	 * @param int $id         The row's id.
	 * @param int $closing_at When the close began, Unix UTC seconds.
	 * @return bool Whether this call took it back.
	 */
	public static function undoClose( int $id, int $closing_at ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, a write that retires its cache below.
		$done = $wpdb->query( $wpdb->prepare( "UPDATE %i SET closed_day = NULL, closing_at = NULL, closing_mode = '', closing_by = NULL WHERE id = %d AND closing_at = %d", Schema::table( self::TABLE ), $id, $closing_at ) );
		return self::wrote( $done );
	}

	/**
	 * Mark a pending close applied (#349, #579): the day stays closed, and only the
	 * call that clears `closing_at` gets true.
	 *
	 * @param int $id         The row's id.
	 * @param int $closing_at When the close began, Unix UTC seconds.
	 * @return bool Whether this call marked it.
	 */
	public static function settleClose( int $id, int $closing_at ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, a write that retires its cache below.
		$done = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET closing_at = NULL WHERE id = %d AND closing_at = %d', Schema::table( self::TABLE ), $id, $closing_at ) );
		return self::wrote( $done );
	}

	/**
	 * Whether a conditional update changed one row, retiring the cached reads
	 * when it did.
	 *
	 * @param int|bool $done What `$wpdb->query()` returned.
	 */
	private static function wrote( int|bool $done ): bool {
		if ( 1 !== $done ) {
			return false;
		}
		self::changed();
		return true;
	}
}
