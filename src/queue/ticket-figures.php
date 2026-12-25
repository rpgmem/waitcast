<?php
/**
 * The figures of a day's tickets.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Queue;

use WaitCast\Database\Schema;

/**
 * What a day's tickets add up to (#202, #745): the console's and the
 * overview's counts, the service times and the waits per queue. Read from
 * the table {@see Tickets} owns, never from a cache.
 */
final class TicketFigures {

	/**
	 * A location's figures of a day so far: tickets finished and marked
	 * absent (once returned too, #346), and
	 * the total and count of waits (issue to call; for a carried ticket, from
	 * the opening of its day, #349) and of services (call to finish).
	 *
	 * @param int    $location Location id.
	 * @param string $day      The day, `Y-m-d`.
	 * @return array{finished: int, absent: int, wait_seconds: int, wait_count: int, service_seconds: int, service_count: int}
	 */
	public static function dayFigures( int $location, string $day ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table; a ticket's state is never read from a cache.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT COALESCE(SUM(status = 'finished'), 0) AS finished, COALESCE(SUM(status = 'absent' OR absences > 0), 0) AS absent,
				COALESCE(SUM(CASE WHEN called_at IS NOT NULL THEN GREATEST(called_at, COALESCE(carried_at, issued_at)) - COALESCE(carried_at, issued_at) END), 0) AS wait_seconds,
				COALESCE(SUM(called_at IS NOT NULL), 0) AS wait_count,
				COALESCE(SUM(CASE WHEN status = 'finished' AND finished_at IS NOT NULL THEN GREATEST(finished_at, called_at) - called_at END), 0) AS service_seconds,
				COALESCE(SUM(status = 'finished' AND finished_at IS NOT NULL), 0) AS service_count
				FROM %i WHERE location_id = %d AND day = %s",
				self::table(),
				$location,
				$day
			),
			ARRAY_A
		);
		$out = array();
		foreach ( array( 'finished', 'absent', 'wait_seconds', 'wait_count', 'service_seconds', 'service_count' ) as $key ) {
			$out[ $key ] = is_array( $row ) ? (int) $row[ $key ] : 0;
		}
		/**
		 * The figures, each read as an integer above.
		 *
		 * @var array{finished: int, absent: int, wait_seconds: int, wait_count: int, service_seconds: int, service_count: int} $out
		 */
		return $out;
	}

	/**
	 * The service time of a location's finished tickets on a day, of one
	 * service when given: total seconds from call to finish, and how many.
	 *
	 * @param int      $location Location id.
	 * @param string   $day      The day, `Y-m-d`.
	 * @param int|null $service  Service id, or null for the whole location.
	 * @return array{seconds: int, count: int}
	 */
	public static function serviceTime( int $location, string $day, ?int $service = null ): array {
		global $wpdb;
		$sql  = "SELECT COALESCE(SUM(GREATEST(finished_at, called_at) - called_at), 0) AS seconds, COUNT(*) AS count FROM %i
			WHERE location_id = %d AND day = %s AND status = 'finished' AND called_at IS NOT NULL AND finished_at IS NOT NULL";
		$args = array( self::table(), $location, $day );
		if ( null !== $service ) {
			$sql   .= ' AND service_id = %d';
			$args[] = $service;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the plugin's own table, never cached; $sql holds placeholders only, every value goes through prepare().
		$row = $wpdb->get_row( $wpdb->prepare( $sql, $args ), ARRAY_A );
		return array(
			'seconds' => is_array( $row ) ? (int) $row['seconds'] : 0,
			'count'   => is_array( $row ) ? (int) $row['count'] : 0,
		);
	}

	/**
	 * Per queue, the tickets waiting, the priority ones among them and when
	 * the oldest was issued (a carried one from the opening of its day, #349): the Overview's "now" detail (#213). A queue with
	 * nobody waiting is absent.
	 *
	 * @param int[]  $queues Queue ids.
	 * @param string $day    The day, `Y-m-d`.
	 * @phpstan-param list<int> $queues
	 * @return array<int, array{waiting: int, priority: int, oldest: int}> By queue id.
	 */
	public static function queueWaits( array $queues, string $day ): array {
		global $wpdb;
		if ( ! $queues ) {
			return array();
		}
		$sql = "SELECT queue_id, COUNT(*) AS waiting, COALESCE(SUM(type = 'priority'), 0) AS priority, MIN(COALESCE(carried_at, issued_at)) AS oldest FROM %i WHERE day = %s AND status = 'issued' AND queue_id IN (" . implode( ', ', array_fill( 0, count( $queues ), '%d' ) ) . ') GROUP BY queue_id';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the plugin's own table, never cached; $sql holds placeholders only, every value goes through prepare().
		$rows  = $wpdb->get_results( $wpdb->prepare( $sql, array_merge( array( self::table(), $day ), $queues ) ), ARRAY_A );
		$waits = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$waits[ (int) $row['queue_id'] ] = array(
				'waiting'  => (int) $row['waiting'],
				'priority' => (int) $row['priority'],
				'oldest'   => (int) $row['oldest'],
			);
		}
		return $waits;
	}

	/**
	 * Per queue, how many waiting tickets passed their wait target and how
	 * many are near it (from 80%), the Overview's mark (#745). Each ticket
	 * is held to its own service's target, or to the general one where the
	 * service names none, as the reports read it; a carried ticket waits
	 * from the opening of its day (#349). A queue with neither is absent.
	 *
	 * @param int[]  $queues  Queue ids.
	 * @param string $day     The day, `Y-m-d`.
	 * @param int    $now     Unix UTC timestamp.
	 * @param int    $general The general wait target, in minutes.
	 * @phpstan-param list<int> $queues
	 * @return array<int, array{over: int, near: int}> By queue id.
	 */
	public static function targetWaits( array $queues, string $day, int $now, int $general ): array {
		global $wpdb;
		if ( ! $queues ) {
			return array();
		}
		$target = 'IF(COALESCE(s.wait_target, 0) > 0, s.wait_target, %d)';
		$waited = '(%d - COALESCE(t.carried_at, t.issued_at))';
		$sql    = 'SELECT t.queue_id, COALESCE(SUM(' . $waited . ' > 60 * ' . $target . '), 0) AS over_target, COALESCE(SUM(' . $waited . ' >= 48 * ' . $target . ' AND ' . $waited . ' <= 60 * ' . $target . "), 0) AS near_target FROM %i t LEFT JOIN %i s ON s.id = t.service_id WHERE t.day = %s AND t.status = 'issued' AND t.queue_id IN (" . implode( ', ', array_fill( 0, count( $queues ), '%d' ) ) . ') GROUP BY t.queue_id';
		$args   = array( $now, $general, $now, $general, $now, $general, self::table(), Schema::table( Schema::SERVICES ), $day );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the plugin's own tables, never cached; $sql holds placeholders only, every value goes through prepare().
		$rows  = $wpdb->get_results( $wpdb->prepare( $sql, array_merge( $args, $queues ) ), ARRAY_A );
		$marks = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$marks[ (int) $row['queue_id'] ] = array(
				'over' => (int) $row['over_target'],
				'near' => (int) $row['near_target'],
			);
		}
		return $marks;
	}

	/**
	 * The ticket table's prefixed name.
	 */
	private static function table(): string {
		return Schema::table( Schema::TICKETS );
	}
}
