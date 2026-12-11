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
 * The estimate is the tickets ahead, in the order the desks call them
 * ({@see self::ahead()}, #365), × the mean service time ÷ the open desks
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
		$ahead = self::ahead( $service, $day, $type, $ticket );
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
	 * How many tickets the call order would call before a ticket in its queue
	 * (#365): its place in the order played forward for any desk, with
	 * nobody else arriving. A ticket not issued yet goes in last of its type,
	 * as if issued now.
	 *
	 * It is an approximation, and says so: it ignores the desks' narrowing
	 * and the caller rule of returned tickets, and counts in one queue,
	 * although a desk serving several queues also calls from the others. The
	 * divisor, the open desks that may call the ticket, keeps that apart.
	 *
	 * @param array{id: int, location_id: int, queue_id: int} $service The service.
	 * @param string                                          $day     The day, `Y-m-d`.
	 * @param string                                          $type    `general` or `priority`.
	 * @param int|null                                        $ticket  A ticket already issued, or null for one about to be.
	 */
	public static function ahead( array $service, string $day, string $type, ?int $ticket = null ): int {
		$extra = null === $ticket ? array(
			'id'          => CallSequence::VIRTUAL,
			'queue_id'    => $service['queue_id'],
			'service_id'  => $service['id'],
			'type'        => $type,
			'issued_at'   => PHP_INT_MAX,
			'forwarded'   => false,
			'returned_at' => null,
			'absent_desk' => null,
			'behind'      => array(),
		) : null;
		$order = CallSequence::neutral( $service['location_id'], $service['queue_id'], $day, $extra )->order();
		$place = array_search( $ticket ?? CallSequence::VIRTUAL, $order, true );
		return false === $place ? count( $order ) : (int) $place;
	}

	/**
	 * Every waiting ticket of a queue's day with how many the call order
	 * would call before it ({@see self::ahead()}), in one pass.
	 *
	 * @param int    $location Location id.
	 * @param int    $queue    Queue id.
	 * @param string $day      The day, `Y-m-d`.
	 * @return array<int, int> Ticket id => tickets ahead.
	 */
	public static function places( int $location, int $queue, string $day ): array {
		return array_flip( CallSequence::neutral( $location, $queue, $day )->order() );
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
