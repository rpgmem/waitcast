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
 * The estimate is the tickets ahead by the call order's priority rule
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
 * @phpstan-import-type Rule from CallOrder
 * @phpstan-import-type Waiting from Tickets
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
	 * @param string                                          $tier    The priority level of a ticket not issued yet, '' for the last.
	 * @return Wait
	 */
	public static function wait( array $service, string $type, int $now, ?int $ticket = null, string $tier = '' ): array {
		$day   = LocationDay::day( $service['location_id'], $now );
		$ahead = self::ahead( $service, $day, $type, $ticket, $tier );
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
	 * How many waiting tickets of its queue the call order's priority rule
	 * would call before a ticket (#365). A ticket not issued yet counts as
	 * issued now, after every waiting one.
	 *
	 * @param array{id: int, location_id: int, queue_id: int} $service The service.
	 * @param string                                          $day     The day, `Y-m-d`.
	 * @param string                                          $type    `general` or `priority`.
	 * @param int|null                                        $ticket  A ticket already issued, or null for one about to be.
	 * @param string                                          $tier    The priority level of a ticket about to be, '' for the last.
	 */
	public static function ahead( array $service, string $day, string $type, ?int $ticket = null, string $tier = '' ): int {
		$waiting = Tickets::waitingIn( array( $service['queue_id'] ), $day );
		$counter = Tickets::generalCallsSincePriority( array( $service['queue_id'] ), $day )[ $service['queue_id'] ] ?? 0;
		$rule    = CallOrder::rule( $service['location_id'] );
		$returns = null !== CallOrder::returned( $service['location_id'] );
		if ( null === $ticket ) {
			return self::count( $waiting, $rule, $counter, $returns, $type, null, $tier );
		}
		foreach ( $waiting as $mine ) {
			if ( $mine['id'] === $ticket ) {
				return self::count( $waiting, $rule, $counter, $returns, $mine['type'], $mine );
			}
		}
		return count( $waiting );
	}

	/**
	 * Every waiting ticket of a queue's day with how many are ahead of it
	 * ({@see self::ahead()}), reading the day once.
	 *
	 * @param int    $location Location id.
	 * @param int    $queue    Queue id.
	 * @param string $day      The day, `Y-m-d`.
	 * @return array<int, int> Ticket id => tickets ahead, nearest first.
	 */
	public static function places( int $location, int $queue, string $day ): array {
		$waiting = Tickets::waitingIn( array( $queue ), $day );
		$counter = Tickets::generalCallsSincePriority( array( $queue ), $day )[ $queue ] ?? 0;
		$rule    = CallOrder::rule( $location );
		$returns = null !== CallOrder::returned( $location );
		$places  = array();
		foreach ( $waiting as $ticket ) {
			$places[ $ticket['id'] ] = self::count( $waiting, $rule, $counter, $returns, $ticket['type'], $ticket );
		}
		asort( $places );
		return $places;
	}

	/**
	 * The tickets ahead of one: those of its type the blocks put before it,
	 * then those of the other type the rule calls in between.
	 *
	 * - **Its type.** The blocks only reorder tickets of one type, so every
	 *   waiting ticket of its type issued before it is ahead, and so is every
	 *   forwarded one, which an earlier block offers first. A returned ticket
	 *   waits for the tickets its return found ahead of it that still wait,
	 *   and is ahead of every other ticket of its type. A priority ticket
	 *   counts only the priority tickets of its own level that way, every one
	 *   of a higher level, and none of a lower one (#502).
	 * - **The other type.** `always`: a general ticket has every waiting
	 *   priority ticket ahead, a priority ticket no general one. `ratio` N:
	 *   the calls are played forward from the queue's counter, N general
	 *   calls then one priority, until this ticket's turn.
	 *
	 * It is an approximation, and says so: forwarded and returned tickets
	 * may shift it a little, a returned ticket's own wait counts its place
	 * only, and the desks' narrowing is left to the divisor of the estimate,
	 * the open desks that may call the ticket.
	 *
	 * @param array        $waiting The queue's waiting tickets.
	 * @param array        $rule    The order's priority rule.
	 * @param int          $counter The queue's general calls since its last priority call.
	 * @param bool         $returns Whether the order has a Returned block.
	 * @param string       $type    The ticket's type.
	 * @param Waiting|null $mine    The ticket, or null for one not issued yet.
	 * @param string       $tier    The priority level of a ticket not issued yet.
	 * @phpstan-param list<Waiting> $waiting
	 * @phpstan-param Rule $rule
	 */
	private static function count( array $waiting, array $rule, int $counter, bool $returns, string $type, ?array $mine, string $tier = '' ): int {
		$ids = array_column( $waiting, 'id' );
		if ( null !== $mine && $returns && null !== $mine['returned_at'] ) {
			return count( array_intersect( $mine['behind'], $ids ) );
		}
		$same  = 0;
		$other = 0;
		$tiers = PriorityTiers::ids();
		$level = PriorityTiers::rank( $tiers, null === $mine ? $tier : ( $mine['tier'] ?? '' ) );
		foreach ( $waiting as $ticket ) {
			if ( null !== $mine && $ticket['id'] === $mine['id'] ) {
				continue;
			}
			if ( $ticket['type'] !== $type ) {
				++$other;
				continue;
			}
			if ( TicketService::TYPE_PRIORITY === $type ) {
				// A higher priority level is always ahead, a lower one never (#502).
				$rank = PriorityTiers::rank( $tiers, $ticket['tier'] ?? '' );
				if ( $rank !== $level ) {
					$same += $rank < $level ? 1 : 0;
					continue;
				}
			}
			if ( null === $mine ) {
				++$same;
			} elseif ( $returns && null !== $ticket['returned_at'] ) {
				// A returned ticket goes after the tickets it waits behind.
				$same += in_array( $mine['id'], $ticket['behind'], true ) ? 0 : 1;
			} elseif ( ( $ticket['forwarded'] && ! $mine['forwarded'] )
				|| ( $ticket['forwarded'] === $mine['forwarded'] && array( $ticket['issued_at'], $ticket['id'] ) < array( $mine['issued_at'], $mine['id'] ) ) ) {
				++$same;
			}
		}
		return $same + self::between( $rule, $counter, $type, $same, $other );
	}

	/**
	 * How many tickets of the other type the rule calls before the next
	 * `$same` + 1 of a type, the queue's counter at `$counter`.
	 *
	 * @param array  $rule    The order's priority rule.
	 * @param int    $counter General calls since the last priority call.
	 * @param string $type    The type waited for.
	 * @param int    $same    Tickets of that type ahead.
	 * @param int    $other   Tickets of the other type waiting.
	 * @phpstan-param Rule $rule
	 */
	private static function between( array $rule, int $counter, string $type, int $same, int $other ): int {
		$general = TicketService::TYPE_GENERAL === $type;
		$called  = 0;
		$count   = 0;
		while ( $called <= $same ) {
			$take_general = $other > 0 ? CallOrder::prefersGeneral( $rule, $counter ) : $general;
			if ( $take_general !== $general ) {
				--$other;
				++$count;
			} else {
				++$called;
			}
			$counter = $take_general ? $counter + 1 : 0;
		}
		return $count;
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
