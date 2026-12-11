<?php
/**
 * The waiting-time estimate.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Queue;

use WaitCast\Database\Schema;
use WaitCast\Model\Desks;
use WaitCast\Model\LocationDay;

/**
 * How long a person waits, worked out from how fast the location serves.
 *
 * The estimate is the tickets ahead × the mean service time ÷ the open desks
 * that may call the ticket. The mean is the larger of the service's and the
 * whole location's, so a service that ran fast on few tickets does not
 * promise a wait the location cannot keep. A day's mean counts only from
 * {@see MIN_SAMPLE} finished tickets on; below that, the last earlier day
 * that reached it in the daily figures stands in. With no such day there is
 * no estimate, and the issuer says nothing rather than guess.
 *
 * Every figure is read live: an issuer asks every half minute, and each read
 * is one indexed query over a day's tickets.
 *
 * @phpstan-type Wait array{ahead: int, minutes: int|null}
 */
final class Estimate {

	/**
	 * The fewest finished tickets a day's mean is trusted from.
	 */
	public const MIN_SAMPLE = 3;

	/**
	 * The wait for a ticket of a service, of one type.
	 *
	 * @param array{id: int, location_id: int, queue_id: int} $service The service.
	 * @param string                                          $type    `general` or `priority`.
	 * @param int                                             $now     The moment, Unix UTC seconds.
	 * @param int|null                                        $ticket  A ticket already issued, to count only who is ahead of it.
	 * @return Wait
	 */
	public static function wait( array $service, string $type, int $now, ?int $ticket = null ): array {
		$day   = LocationDay::day( $service['location_id'], $now );
		$ahead = Tickets::waitingAhead( $service['queue_id'], $day, $type, $ticket );
		if ( 0 === $ahead ) {
			return array(
				'ahead'   => 0,
				'minutes' => 0,
			);
		}
		$mean = self::meanSeconds( $service['location_id'], $service['id'], $day );
		return array(
			'ahead'   => $ahead,
			'minutes' => null === $mean ? null : (int) ceil( $ahead * $mean / self::desks( $service, $type, $now ) / MINUTE_IN_SECONDS ),
		);
	}

	/**
	 * The mean service time a wait is worked out from: the larger of the
	 * service's and the location's, each from the day or its stand-in.
	 *
	 * @param int    $location Location id.
	 * @param int    $service  Service id.
	 * @param string $day      The day, `Y-m-d`.
	 * @return float|null Seconds, or null when neither has a day to go by.
	 */
	public static function meanSeconds( int $location, int $service, string $day ): ?float {
		$own = self::mean( $location, $service, $day );
		$all = self::mean( $location, null, $day );
		if ( null === $own || null === $all ) {
			return $own ?? $all;
		}
		return max( $own, $all );
	}

	/**
	 * The open desks that may call a ticket of a service and type; at least
	 * one, so a wait before the first desk opens still reads as a wait. A desk
	 * opened on an earlier day is a shift nobody ended, so it does not count
	 * (#209).
	 *
	 * @param array{id: int, location_id: int, queue_id: int} $service The service.
	 * @param string                                          $type    `general` or `priority`.
	 * @param int                                             $now     The moment, Unix UTC seconds.
	 */
	public static function desks( array $service, string $type, int $now ): int {
		$since = LocationDay::start( $service['location_id'], LocationDay::day( $service['location_id'], $now ) );
		$count = 0;
		foreach ( Desks::where(
			array(
				'location_id' => $service['location_id'],
				'is_open'     => true,
			)
		) as $desk ) {
			if ( (int) $desk['opened_at'] < $since ) {
				continue;
			}
			$queues = Desks::queues( (int) $desk['id'] );
			if ( $queues && ! in_array( $service['queue_id'], $queues, true ) ) {
				continue;
			}
			if ( Desks::SERVES_PRIORITY === $desk['serves'] && TicketService::TYPE_PRIORITY !== $type ) {
				continue;
			}
			if ( Desks::SERVES_SERVICE === $desk['serves'] && $desk['service_id'] !== $service['id'] ) {
				continue;
			}
			++$count;
		}
		return max( 1, $count );
	}

	/**
	 * One mean: the day's when it has enough finished tickets, otherwise the
	 * last earlier day's that had.
	 *
	 * @param int      $location Location id.
	 * @param int|null $service  Service id, or null for the location.
	 * @param string   $day      The day, `Y-m-d`.
	 * @return float|null Seconds.
	 */
	private static function mean( int $location, ?int $service, string $day ): ?float {
		$today = Tickets::serviceTime( $location, $day, $service );
		if ( $today['count'] >= self::MIN_SAMPLE ) {
			return $today['seconds'] / $today['count'];
		}
		return self::lastDay( $location, $service, $day );
	}

	/**
	 * The mean of the last day before `$day` with enough finished tickets, from
	 * the daily figures.
	 *
	 * @param int      $location Location id.
	 * @param int|null $service  Service id, or null for the location.
	 * @param string   $day      The day, `Y-m-d`.
	 * @return float|null Seconds.
	 */
	private static function lastDay( int $location, ?int $service, string $day ): ?float {
		global $wpdb;
		$sql  = 'SELECT SUM(service_seconds) AS seconds, SUM(service_count) AS count FROM %i WHERE location_id = %d AND day < %s';
		$args = array( Schema::table( Schema::DAILY_STATS ), $location, $day );
		if ( null !== $service ) {
			$sql   .= ' AND service_id = %d';
			$args[] = $service;
		}
		$sql   .= ' GROUP BY day HAVING SUM(service_count) >= %d ORDER BY day DESC LIMIT 1';
		$args[] = self::MIN_SAMPLE;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- the plugin's own table, read live; $sql holds placeholders only, every value goes through prepare().
		$row = $wpdb->get_row( $wpdb->prepare( $sql, $args ), ARRAY_A );
		if ( ! is_array( $row ) || (int) $row['count'] < 1 ) {
			return null;
		}
		return (int) $row['seconds'] / (int) $row['count'];
	}
}
