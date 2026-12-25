<?php
/**
 * How long the report figures are kept (#656).
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Reports;

use DateInterval;
use DateTimeImmutable;
use WaitCast\Database\Schema;

/**
 * The report figures and the survey scores are kept for {@see DAYS} days,
 * the longest period the report screen reads ({@see Report::MAX_DAYS}), so
 * no row outlives the screen that shows it. The daily job deletes, in
 * batches, every row of a day older than that: a day {@see DAYS} days old
 * stays, the day before it goes. A run that was missed deletes all that is
 * due on the next one.
 */
final class FigureRetention {

	/**
	 * How many days of figures are kept, counted back from today.
	 */
	public const DAYS = 366;

	/**
	 * The tables a day's figures live in.
	 */
	public const TABLES = array(
		Schema::DAILY_STATS,
		Schema::HOURLY_STATS,
		Schema::OPERATOR_STATS,
		Schema::PAUSE_STATS,
		Schema::FORWARD_STATS,
		Schema::RATINGS,
		Schema::PLAYS,
	);

	/**
	 * How many rows one DELETE removes, so a long backlog never holds a lock
	 * for long.
	 */
	private const BATCH = 1000;

	/**
	 * The oldest day kept.
	 *
	 * @param string $today Today, `Y-m-d` in the site's timezone.
	 * @return string The day, `Y-m-d`.
	 */
	public static function oldest( string $today ): string {
		return ( new DateTimeImmutable( $today, wp_timezone() ) )->sub( new DateInterval( 'P' . self::DAYS . 'D' ) )->format( 'Y-m-d' );
	}

	/**
	 * Delete the figures of every day older than {@see oldest()}.
	 *
	 * @param string $today Today, `Y-m-d` in the site's timezone.
	 * @return int How many rows went.
	 */
	public static function purge( string $today ): int {
		global $wpdb;
		$oldest  = self::oldest( $today );
		$deleted = 0;
		foreach ( self::TABLES as $table ) {
			do {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables, written in bulk; nothing here is read from or kept in a cache.
				$batch    = (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE day < %s LIMIT %d', Schema::table( $table ), $oldest, self::BATCH ) );
				$deleted += $batch;
			} while ( self::BATCH === $batch );
		}
		return $deleted;
	}
}
