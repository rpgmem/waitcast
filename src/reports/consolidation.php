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
use WaitCast\Model\LocationDay;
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
 * - `waitcast_pause_stats`: per day, location, operator, desk and reason;
 * - `waitcast_forward_stats`: per day, location, service left, service
 *   reached and forward reason (#741).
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
	 * pauses of the working days before today. Pauses must have ended first
	 * ({@see \WaitCast\Console\Pauses::endStale()}).
	 *
	 * A location that turns over later than midnight and whose earlier day
	 * is still open at the run (#348) is left out of that day, which a later
	 * run counts whole once it closed ({@see LocationDay::held()}).
	 *
	 * @param string             $today    Today on the site's clock, `Y-m-d`.
	 * @param int                $midnight Today's midnight, Unix UTC seconds.
	 * @param array<int, string> $held     Location id => its working day still open, before `$today`.
	 * @return int How many daily rows were written.
	 */
	public static function run( string $today, int $midnight, array $held = array() ): int {
		$daily = self::daily( $today, $held );
		foreach ( self::ticketDays( $today ) as $day ) {
			$skip = self::open( $held, $day );
			self::hourly( $day, $skip );
			self::operators( $day, $skip );
			self::forwards( $day, $skip );
		}
		foreach ( self::pauseDays( $today, $midnight ) as $day ) {
			self::pauses( $day, self::open( $held, $day ) );
		}
		return $daily;
	}

	/**
	 * The daily figures of every day before today, per location and service.
	 * A ticket marked absent counts as absent even when it was returned to
	 * the queue and served later, and `returned` counts the tickets returned
	 * at least once (#346). A ticket carried from an earlier day (#349)
	 * counts on the day it is served, in `carried` too, and its wait runs
	 * from that day's opening (`carried_at`), not from its issue. A ticket
	 * reclassified at a desk (#514) counts in `reclassified` and by its
	 * real outcome. Each wait is also counted in its band
	 * ({@see WaitHistogram}, #740), for the median and the p90.
	 *
	 * @param string             $today `Y-m-d`.
	 * @param array<int, string> $held  Location id => its working day still open.
	 * @return int Rows written.
	 */
	public static function daily( string $today, array $held = array() ): int {
		global $wpdb;
		list( $closed, $args ) = LocationDay::closedSql( $today, $held, 't.' );
		// GREATEST keeps an unsigned subtraction from going below zero, which
		// MySQL refuses rather than wraps.
		$wait  = 'GREATEST(t.called_at, COALESCE(t.carried_at, t.issued_at)) - COALESCE(t.carried_at, t.issued_at)';
		$bands = WaitHistogram::counts( 't.called_at IS NOT NULL', $wait );
		$sql   = 'REPLACE INTO %i (day, location_id, service_id, issued, served, absent, returned, carried, reclassified, unattended, wait_seconds, wait_count, service_seconds, service_count, within_target, '
			. WaitHistogram::VERSION_COLUMN . ', ' . implode( ', ', WaitHistogram::columns() ) . ")
			SELECT t.day, t.location_id, t.service_id,
				COUNT(*),
				SUM(t.status = 'finished'),
				SUM(t.status = 'absent' OR t.absences > 0),
				SUM(t.returns > 0),
				SUM(t.carried_from IS NOT NULL),
				SUM(t.reclassified),
				SUM(t.status = 'unattended'),
				COALESCE(SUM(IF(t.called_at IS NULL, 0, " . $wait . ')), 0),
				SUM(t.called_at IS NOT NULL),
				COALESCE(SUM(IF(t.status = \'finished\' AND t.called_at IS NOT NULL AND t.finished_at IS NOT NULL, GREATEST(t.finished_at, t.called_at) - t.called_at, 0)), 0),
				SUM(t.status = \'finished\' AND t.called_at IS NOT NULL AND t.finished_at IS NOT NULL),
				SUM(t.called_at IS NOT NULL AND ' . $wait . ' <= 60 * IF(COALESCE(s.wait_target, 0) > 0, s.wait_target, %d)),
				' . WaitHistogram::VERSION . ', ' . implode( ', ', $bands ) . '
			FROM %i t LEFT JOIN %i s ON s.id = t.service_id
			WHERE ' . $closed . ' GROUP BY t.day, t.location_id, t.service_id';
		$args  = array_merge( array( Schema::table( Schema::DAILY_STATS ), Settings::waitTarget(), Schema::table( Schema::TICKETS ), Schema::table( Schema::SERVICES ) ), $args );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the plugin's own tables, written in bulk; $sql holds placeholders only, every value goes through prepare().
		return (int) $wpdb->query( $wpdb->prepare( $sql, $args ) );
	}

	/**
	 * One day's figures per hour of issue, counted again whole. The hour is
	 * the whole hours since the day's midnight, so on a day the clock moves
	 * the hours after the change are counted from midnight. A ticket issued
	 * after the next midnight, by a location whose day turns over later
	 * (#348), counts in its hour after that midnight: such a day holds each
	 * hour of the clock once. A carried ticket (#349) counts in the hour its
	 * wait began again, the serving day's opening.
	 *
	 * @param string $day  `Y-m-d`.
	 * @param int[]  $skip Locations whose day is still open, left as they are.
	 * @phpstan-param list<int> $skip
	 */
	public static function hourly( string $day, array $skip = array() ): void {
		global $wpdb;
		$table              = Schema::table( Schema::HOURLY_STATS );
		$midnight           = self::midnight( $day );
		$next               = self::midnight( LocationDay::shift( $day, 1 ) );
		list( $own, $owns ) = self::except( $skip, 't.' );
		self::deleteDay( $table, $day, $skip );
		$sql  = "INSERT INTO %i (day, location_id, service_id, hour, issued, served, absent, returned, carried, wait_seconds, wait_count, within_target)
			SELECT t.day, t.location_id, t.service_id,
				IF(COALESCE(t.carried_at, t.issued_at) >= %d, LEAST(23, FLOOR((COALESCE(t.carried_at, t.issued_at) - %d) / 3600)), LEAST(23, FLOOR((GREATEST(COALESCE(t.carried_at, t.issued_at), %d) - %d) / 3600))) AS hour,
				COUNT(*),
				SUM(t.status = 'finished'),
				SUM(t.status = 'absent' OR t.absences > 0),
				SUM(t.returns > 0),
				SUM(t.carried_from IS NOT NULL),
				COALESCE(SUM(IF(t.called_at IS NULL, 0, GREATEST(t.called_at, COALESCE(t.carried_at, t.issued_at)) - COALESCE(t.carried_at, t.issued_at))), 0),
				SUM(t.called_at IS NOT NULL),
				SUM(t.called_at IS NOT NULL AND GREATEST(t.called_at, COALESCE(t.carried_at, t.issued_at)) - COALESCE(t.carried_at, t.issued_at) <= 60 * IF(COALESCE(s.wait_target, 0) > 0, s.wait_target, %d))
			FROM %i t LEFT JOIN %i s ON s.id = t.service_id
			WHERE t.day = %s" . $own . ' GROUP BY t.day, t.location_id, t.service_id, hour';
		$args = array_merge( array( $table, $next, $next, $midnight, $midnight, Settings::waitTarget(), Schema::table( Schema::TICKETS ), Schema::table( Schema::SERVICES ), $day ), $owns );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the plugin's own tables, written in bulk; $sql holds placeholders only, every value goes through prepare().
		$wpdb->query( $wpdb->prepare( $sql, $args ) );
	}

	/**
	 * One day's figures per operator, desk and service, counted again whole:
	 * every ticket an operator called, whatever became of it.
	 *
	 * @param string $day  `Y-m-d`.
	 * @param int[]  $skip Locations whose day is still open, left as they are.
	 * @phpstan-param list<int> $skip
	 */
	public static function operators( string $day, array $skip = array() ): void {
		global $wpdb;
		$table                  = Schema::table( Schema::OPERATOR_STATS );
		list( $other, $others ) = self::except( $skip, '' );
		self::deleteDay( $table, $day, $skip );
		$sql  = "INSERT INTO %i (day, location_id, user_id, desk_id, service_id, called, served, absent, service_seconds, service_count)
			SELECT day, location_id, called_by, COALESCE(desk_id, 0) AS desk, service_id,
				COUNT(*),
				SUM(status = 'finished'),
				SUM(status = 'absent'),
				COALESCE(SUM(IF(status = 'finished' AND finished_at IS NOT NULL, GREATEST(finished_at, called_at) - called_at, 0)), 0),
				SUM(status = 'finished' AND finished_at IS NOT NULL)
			FROM %i
			WHERE day = %s AND called_by IS NOT NULL AND called_at IS NOT NULL" . $other . '
			GROUP BY day, location_id, called_by, desk, service_id';
		$args = array_merge( array( $table, Schema::table( Schema::TICKETS ), $day ), $others );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the plugin's own tables, written in bulk; $sql holds placeholders only, every value goes through prepare().
		$wpdb->query( $wpdb->prepare( $sql, $args ) );
	}

	/**
	 * One day's forwards per service left, service reached and reason,
	 * counted again whole (#741). A ticket counts once, by its last forward:
	 * the ticket keeps the service it last left and the reason it was last
	 * given, and nothing of the forwards before.
	 *
	 * @param string $day  `Y-m-d`.
	 * @param int[]  $skip Locations whose day is still open, left as they are.
	 * @phpstan-param list<int> $skip
	 */
	public static function forwards( string $day, array $skip = array() ): void {
		global $wpdb;
		$table                  = Schema::table( Schema::FORWARD_STATS );
		list( $other, $others ) = self::except( $skip, '' );
		self::deleteDay( $table, $day, $skip );
		$sql  = 'INSERT INTO %i (day, location_id, from_service_id, service_id, reason, reason_label, forwards)
			SELECT day, location_id, forwarded_from, service_id, forward_reason, MAX(forward_reason_label), COUNT(*)
			FROM %i
			WHERE day = %s AND forwarded_from IS NOT NULL' . $other . '
			GROUP BY day, location_id, forwarded_from, service_id, forward_reason';
		$args = array_merge( array( $table, Schema::table( Schema::TICKETS ), $day ), $others );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the plugin's own tables, written in bulk; $sql holds placeholders only, every value goes through prepare().
		$wpdb->query( $wpdb->prepare( $sql, $args ) );
	}

	/**
	 * One day's pauses per operator, desk and reason, counted again whole: a
	 * pause belongs to the working day it started in, its location's
	 * ({@see LocationDay}, #348), under the reason's latest name.
	 *
	 * @param string $day  `Y-m-d`.
	 * @param int[]  $skip Locations whose day is still open, left as they are.
	 * @phpstan-param list<int> $skip
	 */
	public static function pauses( string $day, array $skip = array() ): void {
		global $wpdb;
		$table                = Schema::table( Schema::PAUSE_STATS );
		$late                 = array_diff_key( LocationDay::late(), array_flip( $skip ) );
		list( $rest, $rests ) = self::except( array_values( array_unique( array_merge( $skip, array_keys( $late ) ) ) ), '' );
		self::deleteDay( $table, $day, $skip );
		// The locations that turn over at midnight together, then each later one in its own bounds.
		self::insertPauses( $day, self::midnight( $day ), self::midnight( LocationDay::shift( $day, 1 ) ), $rest, $rests );
		foreach ( array_keys( $late ) as $location ) {
			self::insertPauses( $day, LocationDay::start( $location, $day ), LocationDay::start( $location, LocationDay::shift( $day, 1 ) ), ' AND location_id = %d', array( $location ) );
		}
	}

	/**
	 * Count the pauses started within bounds into a day.
	 *
	 * @param string           $day   `Y-m-d`.
	 * @param int              $start The first second, Unix UTC seconds.
	 * @param int              $end   The first second after, Unix UTC seconds.
	 * @param string           $where More conditions, each with placeholders only.
	 * @param list<int|string> $args  Their values.
	 */
	private static function insertPauses( string $day, int $start, int $end, string $where, array $args ): void {
		global $wpdb;
		$sql  = "INSERT INTO %i (day, location_id, user_id, desk_id, reason, reason_label, pauses, seconds)
			SELECT %s, location_id, user_id, desk_id, reason,
				SUBSTRING(MAX(CONCAT(LPAD(started_at, 20, '0'), reason_label)), 21),
				COUNT(*),
				SUM(GREATEST(ended_at, started_at) - started_at)
			FROM %i
			WHERE started_at >= %d AND started_at < %d AND ended_at IS NOT NULL" . $where . '
			GROUP BY location_id, user_id, desk_id, reason';
		$args = array_merge( array( Schema::table( Schema::PAUSE_STATS ), $day, Schema::table( Schema::PAUSES ), $start, $end ), $args );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the plugin's own tables, written in bulk; $sql holds placeholders only, every value goes through prepare().
		$wpdb->query( $wpdb->prepare( $sql, $args ) );
	}

	/**
	 * Delete a day's rows of a figures table, but those of the locations
	 * left out.
	 *
	 * @param string $table The table, with its prefix.
	 * @param string $day   `Y-m-d`.
	 * @param int[]  $skip  Location ids whose rows stay.
	 * @phpstan-param list<int> $skip
	 */
	private static function deleteDay( string $table, string $day, array $skip ): void {
		global $wpdb;
		list( $other, $others ) = self::except( $skip, '' );
		$sql                    = 'DELETE FROM %i WHERE day = %s' . $other;
		$args                   = array_merge( array( $table, $day ), $others );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the plugin's own tables, written in bulk; $sql holds placeholders only, every value goes through prepare().
		$wpdb->query( $wpdb->prepare( $sql, $args ) );
	}

	/**
	 * The locations whose working day is still open on a day.
	 *
	 * @param array<int, string> $held Location id => its working day still open.
	 * @param string             $day  `Y-m-d`.
	 * @return list<int>
	 */
	private static function open( array $held, string $day ): array {
		return array_keys( array_filter( $held, static fn( string $open ): bool => $open <= $day ) );
	}

	/**
	 * A condition that leaves some locations out, with its values.
	 *
	 * @param int[]  $locations Location ids.
	 * @param string $prefix    The table's alias with its dot, or empty.
	 * @phpstan-param list<int> $locations
	 * @return array{0: string, 1: list<int>}
	 */
	private static function except( array $locations, string $prefix ): array {
		if ( array() === $locations ) {
			return array( '', array() );
		}
		return array( ' AND ' . $prefix . 'location_id NOT IN (' . implode( ', ', array_fill( 0, count( $locations ), '%d' ) ) . ')', $locations );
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
	 * Every day from the oldest pause still kept to yesterday: the oldest
	 * pause's working day, which for a location that turns over later than
	 * midnight may be the date before the one it started on (#348).
	 *
	 * @param string $today    Today on the site's clock, `Y-m-d`.
	 * @param int    $midnight Today's midnight, Unix UTC seconds.
	 * @return list<string>
	 */
	private static function pauseDays( string $today, int $midnight ): array {
		global $wpdb;
		$late = LocationDay::late();
		// A later turnover's day may hold pauses after today's midnight; none
		// starts later than the latest turnover allows.
		$until = $midnight + ( array() === $late ? 0 : 12 * HOUR_IN_SECONDS );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, read once a day.
		$rows   = $wpdb->get_results( $wpdb->prepare( 'SELECT location_id, MIN(started_at) AS oldest FROM %i WHERE started_at < %d GROUP BY location_id', Schema::table( Schema::PAUSES ), $until ), ARRAY_A );
		$oldest = null;
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$location = (int) $row['location_id'];
			$day      = isset( $late[ $location ] ) ? LocationDay::day( $location, (int) $row['oldest'] ) : (string) wp_date( 'Y-m-d', (int) $row['oldest'] );
			$oldest   = null === $oldest || $day < $oldest ? $day : $oldest;
		}
		$days = array();
		for ( $day = $oldest; null !== $day && $day < $today; $day = LocationDay::shift( $day, 1 ) ) {
			$days[] = $day;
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
