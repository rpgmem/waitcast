<?php
/**
 * The figures the daily job keeps of a closed day.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Reports;

use DateTimeImmutable;
use WaitCast\Database\Schema;
use WaitCast\Settings;

/**
 * Turns the closed days still in the ticket and pause tables into the
 * figures the reports read (#42, #206), and never a name:
 *
 * - `waitcast_daily_stats`: per day, location and service;
 * - `waitcast_hourly_stats`: the same per hour of issue on the site's clock,
 *   for the peak hours;
 * - `waitcast_operator_stats`: per day, location, operator, desk and
 *   service, for every ticket an operator called;
 * - `waitcast_pause_stats`: per day, location, operator, desk and reason.
 *
 * Every day still in the source tables is counted again whole, so a run that
 * repeats or a day that was missed changes nothing but what it should; a day
 * whose rows were deleted keeps its figures. A ticket is within target when
 * its call came no later than its service's wait target after its issue, or
 * the global one ({@see Settings::waitTarget()}) where the service names none;
 * a day is counted with the targets in force when it is counted.
 *
 * An operator is kept by account id. A deleted account leaves its id, which
 * the reports name as a removed operator: the rows are counts and seconds.
 */
final class Consolidation {

	/**
	 * Count every closed day: the tickets of days before today and the
	 * pauses started before today's midnight. Pauses must have ended first
	 * ({@see \WaitCast\Console\Pauses::endStale()}).
	 *
	 * @param string $today    Today on the site's clock, `Y-m-d`.
	 * @param int    $midnight Today's midnight, Unix UTC seconds.
	 * @return int How many daily rows were written.
	 */
	public static function run( string $today, int $midnight ): int {
		$daily = self::daily( $today );
		foreach ( self::ticketDays( $today ) as $day ) {
			self::hourly( $day );
			self::operators( $day );
		}
		foreach ( self::pauseDays( $midnight ) as $day ) {
			self::pauses( $day );
		}
		return $daily;
	}

	/**
	 * The daily figures of every day before today, per location and service.
	 * A ticket marked absent counts as absent even when it was returned to
	 * the queue and served later, and `returned` counts the tickets returned
	 * at least once (#346).
	 *
	 * @param string $today `Y-m-d`.
	 * @return int Rows written.
	 */
	public static function daily( string $today ): int {
		global $wpdb;
		// GREATEST keeps an unsigned subtraction from going below zero, which
		// MySQL refuses rather than wraps.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables, written in bulk.
		return (int) $wpdb->query(
			$wpdb->prepare(
				"REPLACE INTO %i (day, location_id, service_id, issued, served, absent, returned, unattended, wait_seconds, wait_count, service_seconds, service_count, within_target)
				SELECT t.day, t.location_id, t.service_id,
					COUNT(*),
					SUM(t.status = 'finished'),
					SUM(t.status = 'absent' OR t.absences > 0),
					SUM(t.returns > 0),
					SUM(t.status = 'unattended'),
					COALESCE(SUM(IF(t.called_at IS NULL, 0, GREATEST(t.called_at, t.issued_at) - t.issued_at)), 0),
					SUM(t.called_at IS NOT NULL),
					COALESCE(SUM(IF(t.status = 'finished' AND t.called_at IS NOT NULL AND t.finished_at IS NOT NULL, GREATEST(t.finished_at, t.called_at) - t.called_at, 0)), 0),
					SUM(t.status = 'finished' AND t.called_at IS NOT NULL AND t.finished_at IS NOT NULL),
					SUM(t.called_at IS NOT NULL AND GREATEST(t.called_at, t.issued_at) - t.issued_at <= 60 * IF(COALESCE(s.wait_target, 0) > 0, s.wait_target, %d))
				FROM %i t LEFT JOIN %i s ON s.id = t.service_id
				WHERE t.day < %s GROUP BY t.day, t.location_id, t.service_id",
				Schema::table( Schema::DAILY_STATS ),
				Settings::waitTarget(),
				Schema::table( Schema::TICKETS ),
				Schema::table( Schema::SERVICES ),
				$today
			)
		);
	}

	/**
	 * One day's figures per hour of issue, counted again whole. The hour is
	 * the whole hours since the day's midnight, so on a day the clock moves
	 * the hours after the change are counted from midnight.
	 *
	 * @param string $day `Y-m-d`.
	 */
	public static function hourly( string $day ): void {
		global $wpdb;
		$table    = Schema::table( Schema::HOURLY_STATS );
		$midnight = self::midnight( $day );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables, written in bulk.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE day = %s', $table, $day ) );
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO %i (day, location_id, service_id, hour, issued, served, absent, returned, wait_seconds, wait_count, within_target)
				SELECT t.day, t.location_id, t.service_id,
					LEAST(23, FLOOR((GREATEST(t.issued_at, %d) - %d) / 3600)) AS hour,
					COUNT(*),
					SUM(t.status = 'finished'),
					SUM(t.status = 'absent' OR t.absences > 0),
					SUM(t.returns > 0),
					COALESCE(SUM(IF(t.called_at IS NULL, 0, GREATEST(t.called_at, t.issued_at) - t.issued_at)), 0),
					SUM(t.called_at IS NOT NULL),
					SUM(t.called_at IS NOT NULL AND GREATEST(t.called_at, t.issued_at) - t.issued_at <= 60 * IF(COALESCE(s.wait_target, 0) > 0, s.wait_target, %d))
				FROM %i t LEFT JOIN %i s ON s.id = t.service_id
				WHERE t.day = %s GROUP BY t.day, t.location_id, t.service_id, hour",
				$table,
				$midnight,
				$midnight,
				Settings::waitTarget(),
				Schema::table( Schema::TICKETS ),
				Schema::table( Schema::SERVICES ),
				$day
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * One day's figures per operator, desk and service, counted again whole:
	 * every ticket an operator called, whatever became of it.
	 *
	 * @param string $day `Y-m-d`.
	 */
	public static function operators( string $day ): void {
		global $wpdb;
		$table = Schema::table( Schema::OPERATOR_STATS );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables, written in bulk.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE day = %s', $table, $day ) );
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO %i (day, location_id, user_id, desk_id, service_id, called, served, absent, service_seconds, service_count)
				SELECT day, location_id, called_by, COALESCE(desk_id, 0) AS desk, service_id,
					COUNT(*),
					SUM(status = 'finished'),
					SUM(status = 'absent'),
					COALESCE(SUM(IF(status = 'finished' AND finished_at IS NOT NULL, GREATEST(finished_at, called_at) - called_at, 0)), 0),
					SUM(status = 'finished' AND finished_at IS NOT NULL)
				FROM %i
				WHERE day = %s AND called_by IS NOT NULL AND called_at IS NOT NULL
				GROUP BY day, location_id, called_by, desk, service_id",
				$table,
				Schema::table( Schema::TICKETS ),
				$day
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * One day's pauses per operator, desk and reason, counted again whole: a
	 * pause belongs to the day it started, under the reason's latest name.
	 *
	 * @param string $day `Y-m-d`.
	 */
	public static function pauses( string $day ): void {
		global $wpdb;
		$table = Schema::table( Schema::PAUSE_STATS );
		$start = self::midnight( $day );
		$end   = ( new DateTimeImmutable( $day . ' 00:00:00', wp_timezone() ) )->modify( '+1 day' )->getTimestamp();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables, written in bulk.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE day = %s', $table, $day ) );
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO %i (day, location_id, user_id, desk_id, reason, reason_label, pauses, seconds)
				SELECT %s, location_id, user_id, desk_id, reason,
					SUBSTRING(MAX(CONCAT(LPAD(started_at, 20, '0'), reason_label)), 21),
					COUNT(*),
					SUM(GREATEST(ended_at, started_at) - started_at)
				FROM %i
				WHERE started_at >= %d AND started_at < %d AND ended_at IS NOT NULL
				GROUP BY location_id, user_id, desk_id, reason",
				$table,
				$day,
				Schema::table( Schema::PAUSES ),
				$start,
				$end
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * The days before today still in the ticket table, oldest first.
	 *
	 * @param string $today `Y-m-d`.
	 * @return list<string>
	 */
	private static function ticketDays( string $today ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, read once a day.
		$days = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT day FROM %i WHERE day < %s ORDER BY day', Schema::table( Schema::TICKETS ), $today ) );
		return array_values( array_map( 'strval', is_array( $days ) ? $days : array() ) );
	}

	/**
	 * Every day from the oldest pause still kept to yesterday, on the site's
	 * clock.
	 *
	 * @param int $midnight Today's midnight, Unix UTC seconds.
	 * @return list<string>
	 */
	private static function pauseDays( int $midnight ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, read once a day.
		$oldest = $wpdb->get_var( $wpdb->prepare( 'SELECT MIN(started_at) FROM %i WHERE started_at < %d', Schema::table( Schema::PAUSES ), $midnight ) );
		if ( null === $oldest ) {
			return array();
		}
		$today = (string) wp_date( 'Y-m-d', $midnight );
		$day   = new DateTimeImmutable( (string) wp_date( 'Y-m-d', (int) $oldest ) . ' 00:00:00', wp_timezone() );
		$days  = array();
		while ( $day->format( 'Y-m-d' ) < $today ) {
			$days[] = $day->format( 'Y-m-d' );
			$day    = $day->modify( '+1 day' );
		}
		return $days;
	}

	/**
	 * A day's midnight on the site's clock.
	 *
	 * @param string $day `Y-m-d`.
	 * @return int Unix UTC seconds.
	 */
	private static function midnight( string $day ): int {
		return ( new DateTimeImmutable( $day . ' 00:00:00', wp_timezone() ) )->getTimestamp();
	}
}
