<?php
/**
 * The call order applied to the tickets waiting now.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Queue;

use WaitCast\Model\Desks;

/**
 * Which ticket a desk calls next, by the call order (#365).
 *
 * First the order's one priority rule decides, per queue the desk serves,
 * the type of the call: always priority, or one priority after N general
 * calls of that queue today, whatever block they came from
 * ({@see Tickets::generalCallsSincePriority()}). Where no ticket of that type
 * waits for the desk in the queue, in any block, the queue takes the other
 * type. Then the desk walks the blocks of its location's order
 * ({@see CallOrder}) and calls from the first block that offers a ticket of
 * its queue's type; within a block, across the queues, the oldest such
 * ticket wins (a returned ticket ranked by its return). So "priority first"
 * is absolute: a general ticket in an earlier block never passes a priority
 * ticket waiting in a later one. A priority call takes the highest priority
 * level waiting for the desk in the queue, in any block ({@see PriorityTiers},
 * #502): a lower level only once every level above it is empty, and the
 * blocks then choose among the tickets of that level. The desk's narrowing
 * (priority only, one service) holds in every block, before the order.
 *
 * The blocks: Forwarded (tickets forwarded to the queue), Returned (tickets
 * back from absent whose place has come), Desk's service (the tickets of
 * the service the desk takes first, `prefer` with its `service_id`, #367;
 * nothing for a desk that prefers none, so other desks call that service in
 * the order's later blocks) and
 * Normal queue (every ticket).
 *
 * A returned ticket waits behind the tickets its return found ahead of it
 * (`return_behind`) and is due once none of them still waits in its queue: a
 * ticket called, finished, marked absent, cancelled or forwarded to another
 * queue is gone, and so is one that went absent and came back after it. A
 * ticket ahead that this desk may not call does not hold it at this desk.
 * While it waits, the blocks after Returned leave out every ticket of its
 * queue it does not wait behind, so a ticket issued later never passes it.
 * Where only the desk that marked it absent may call it, it holds other
 * desks back only once that desk is closed, which is when they may call it.
 * When no block offers anything, the earliest returned ticket the desk may
 * call is called anyway, so no combination of returns can stall a queue.
 * Where the order has no Returned block, a returned ticket is an ordinary
 * ticket again, ranked by its issue.
 *
 * The class reads nothing itself once built: {@see self::forDesk()} and
 * {@see self::neutral()} load what it needs, and {@see self::order()} plays
 * the calls forward without writing, which is how a return finds its place
 * and how the estimate counts the tickets ahead.
 *
 * @phpstan-import-type Block from CallOrder
 * @phpstan-import-type Rule from CallOrder
 * @phpstan-import-type Waiting from Tickets
 * @phpstan-type Pick array{ticket: Waiting, block: string}
 */
final class CallSequence {

	/**
	 * The id a ticket not issued yet takes in a sequence: after every real one.
	 */
	public const VIRTUAL = PHP_INT_MAX;

	/**
	 * The tickets still waiting, by id.
	 *
	 * @var array<int, Waiting>
	 */
	private array $waiting = array();

	/**
	 * Build a sequence.
	 *
	 * @param array<string, Block>      $blocks   The blocks to walk, in order, by id.
	 * @param array                     $rule     The order's priority rule.
	 * @param array                     $waiting  The tickets waiting in the desk's queues.
	 * @param array<int, int>           $counters Queue id => general calls since its last priority call.
	 * @param array<string, int|string> $filter   The desk's narrowing: `type` or `service_id`.
	 * @param int|null                  $desk     The desk calling, or null for any desk.
	 * @param array                     $closed   The desks of the location that are not open.
	 * @param int|null                  $prefer   The service the desk takes first, or null.
	 * @param string[]                  $tiers    The priority level ids, in calling order.
	 * @phpstan-param Rule $rule
	 * @phpstan-param list<Waiting> $waiting
	 * @phpstan-param list<int> $closed
	 * @phpstan-param list<string> $tiers
	 */
	public function __construct(
		private array $blocks,
		private array $rule,
		array $waiting,
		private array $counters = array(),
		private array $filter = array(),
		private ?int $desk = null,
		private array $closed = array(),
		private ?int $prefer = null,
		private array $tiers = array()
	) {
		foreach ( $waiting as $ticket ) {
			$this->waiting[ $ticket['id'] ] = $ticket;
		}
	}

	/**
	 * The sequence a desk walks now.
	 *
	 * @param array<string, mixed> $desk The desk.
	 * @param string               $day  The day, `Y-m-d`.
	 */
	public static function forDesk( array $desk, string $day ): self {
		// A queue whose day was closed early is called no more (#579).
		$queues = Desks::openQueues( $desk, $day );
		$closed = array();
		foreach ( Desks::where( array( 'location_id' => (int) $desk['location_id'] ) ) as $other ) {
			if ( empty( $other['is_open'] ) ) {
				$closed[] = (int) $other['id'];
			}
		}
		return new self(
			CallOrder::forLocation( (int) $desk['location_id'] ),
			CallOrder::rule( (int) $desk['location_id'] ),
			Tickets::waitingIn( $queues, $day ),
			Tickets::generalCallsSincePriority( $queues, $day ),
			Desks::filter( $desk ),
			(int) $desk['id'],
			$closed,
			Desks::preferred( $desk ),
			PriorityTiers::ids()
		);
	}

	/**
	 * The sequence of one queue for any desk, with every narrowing and the
	 * caller rule left out: where a return goes back, and the estimate.
	 *
	 * @param int          $location Location id.
	 * @param int          $queue    Queue id.
	 * @param string       $day      The day, `Y-m-d`.
	 * @param Waiting|null $extra    A ticket not issued yet, placed after the others.
	 */
	public static function neutral( int $location, int $queue, string $day, ?array $extra = null ): self {
		$waiting = Tickets::waitingIn( array( $queue ), $day );
		if ( null !== $extra ) {
			$waiting[] = $extra;
		}
		return new self( CallOrder::forLocation( $location ), CallOrder::rule( $location ), $waiting, Tickets::generalCallsSincePriority( array( $queue ), $day ), array(), null, array(), null, PriorityTiers::ids() );
	}

	/**
	 * The sequence of a panel's queues for any desk (#508): the order of the
	 * location over every queue the panel shows, with no desk's narrowing,
	 * preferred service or closed desk. Where desks narrow or prefer, it is
	 * the best guess of the next calls, not a promise, because which desk
	 * calls next is not known.
	 *
	 * @param int    $location Location id.
	 * @param int[]  $queues   Queue ids of that location.
	 * @param string $day      The day, `Y-m-d`.
	 * @phpstan-param list<int> $queues
	 */
	public static function board( int $location, array $queues, string $day ): self {
		return new self( CallOrder::forLocation( $location ), CallOrder::rule( $location ), Tickets::waitingIn( $queues, $day ), Tickets::generalCallsSincePriority( $queues, $day ), array(), null, array(), null, PriorityTiers::ids() );
	}

	/**
	 * The ticket the desk calls now, and the block it comes from, or null
	 * when nothing waits for it.
	 *
	 * @return Pick|null
	 */
	public function pick(): ?array {
		$returns  = isset( $this->blocks[ CallOrder::RETURNED ] );
		$eligible = array_filter( $this->waiting, array( $this, 'eligible' ) );
		$callable = $returns ? array_filter( $eligible, array( $this, 'callable' ) ) : array();
		$pools    = array();
		$passed   = false;
		foreach ( array_keys( $this->blocks ) as $id ) {
			if ( CallOrder::RETURNED === $id ) {
				$pools[ $id ] = array_filter( $callable, fn( array $ticket ): bool => $this->due( $ticket ) );
				$passed       = true;
				continue;
			}
			$pool = array_filter( $eligible, fn( array $ticket ): bool => $this->offers( $id, $ticket, $returns ) );
			if ( $passed ) {
				$pool = array_filter( $pool, fn( array $ticket ): bool => ! $this->held( $ticket, $callable ) );
			}
			$pools[ $id ] = $pool;
		}

		$types  = $this->types( $pools );
		$levels = $this->levels( $pools );
		foreach ( $pools as $id => $pool ) {
			$best     = null;
			$returned = CallOrder::RETURNED === $id;
			foreach ( $pool as $ticket ) {
				if ( $this->wanted( $ticket, $types, $levels ) && ( null === $best || $this->rank( $ticket, $returned ) < $this->rank( $best, $returned ) ) ) {
					$best = $ticket;
				}
			}
			if ( null !== $best ) {
				return array(
					'ticket' => $best,
					'block'  => $id,
				);
			}
		}
		if ( array() === $callable ) {
			return null;
		}
		usort( $callable, fn( array $a, array $b ): int => $this->rank( $a, true ) <=> $this->rank( $b, true ) );
		return array(
			'ticket' => $callable[0],
			'block'  => CallOrder::RETURNED,
		);
	}

	/**
	 * The type each queue calls now: the one its rule and counter choose,
	 * or the other where none of that type is offered in any block.
	 *
	 * @param array<string, array<int, Waiting>> $pools Block => the tickets it offers.
	 * @return array<int, string> Queue id => `priority` or `general`.
	 */
	private function types( array $pools ): array {
		$offered = array();
		foreach ( $pools as $pool ) {
			foreach ( $pool as $ticket ) {
				$offered[ $ticket['queue_id'] ][ $ticket['type'] ] = true;
			}
		}
		$types = array();
		foreach ( $offered as $queue => $kinds ) {
			$wanted          = CallOrder::prefersGeneral( $this->rule, $this->counters[ $queue ] ?? 0 ) ? TicketService::TYPE_GENERAL : TicketService::TYPE_PRIORITY;
			$other           = TicketService::TYPE_GENERAL === $wanted ? TicketService::TYPE_PRIORITY : TicketService::TYPE_GENERAL;
			$types[ $queue ] = isset( $kinds[ $wanted ] ) ? $wanted : $other;
		}
		return $types;
	}

	/**
	 * The priority level each queue calls when it makes a priority call: the
	 * highest offered in any block.
	 *
	 * @param array<string, array<int, Waiting>> $pools Block => the tickets it offers.
	 * @return array<int, int> Queue id => the level's rank.
	 */
	private function levels( array $pools ): array {
		$levels = array();
		foreach ( $pools as $pool ) {
			foreach ( $pool as $ticket ) {
				if ( TicketService::TYPE_PRIORITY === $ticket['type'] ) {
					$rank                          = $this->level( $ticket );
					$levels[ $ticket['queue_id'] ] = min( $rank, $levels[ $ticket['queue_id'] ] ?? $rank );
				}
			}
		}
		return $levels;
	}

	/**
	 * A ticket's priority level, as a rank: 0 is called first.
	 *
	 * @param array $ticket The ticket.
	 * @phpstan-param Waiting $ticket
	 */
	private function level( array $ticket ): int {
		return PriorityTiers::rank( $this->tiers, $ticket['tier'] ?? '' );
	}

	/**
	 * Whether a ticket is of the type its queue calls now and, for a
	 * priority call, of the level it calls.
	 *
	 * @param array              $ticket The ticket.
	 * @param array<int, string> $types  Queue id => the type it calls.
	 * @param array<int, int>    $levels Queue id => the level it calls.
	 * @phpstan-param Waiting $ticket
	 */
	private function wanted( array $ticket, array $types, array $levels ): bool {
		if ( $ticket['type'] !== $types[ $ticket['queue_id'] ] ) {
			return false;
		}
		return TicketService::TYPE_PRIORITY !== $ticket['type'] || $this->level( $ticket ) === ( $levels[ $ticket['queue_id'] ] ?? 0 );
	}

	/**
	 * Record a call: the ticket leaves, and its queue's counter moves.
	 *
	 * @param array $pick What {@see self::pick()} chose.
	 * @phpstan-param Pick $pick
	 */
	public function take( array $pick ): void {
		$ticket = $pick['ticket'];
		unset( $this->waiting[ $ticket['id'] ] );
		$count = $this->counters[ $ticket['queue_id'] ] ?? 0;

		$this->counters[ $ticket['queue_id'] ] = TicketService::TYPE_PRIORITY === $ticket['type'] ? 0 : $count + 1;
	}

	/**
	 * Every ticket in the order the desk would call them, if nobody else
	 * called and nothing new arrived. Written to nothing.
	 *
	 * @return list<int> Ticket ids.
	 */
	public function order(): array {
		return $this->first( PHP_INT_MAX );
	}

	/**
	 * The first tickets of {@see self::order()}: what a list on screen shows
	 * (#508), without playing the rest of the queue forward. Written to
	 * nothing.
	 *
	 * @param int $count How many, at most.
	 * @return list<int> Ticket ids.
	 */
	public function first( int $count ): array {
		$ids = array();
		for ( $taken = 0; $taken < $count; $taken++ ) {
			$pick = $this->pick();
			if ( null === $pick ) {
				break;
			}
			$ids[] = $pick['ticket']['id'];
			$this->take( $pick );
		}
		return $ids;
	}

	/**
	 * How many tickets {@see self::order()} holds, without playing it
	 * forward (#536): every ticket the desk's narrowing lets it call, except
	 * a returned ticket the Returned block keeps for another desk. The
	 * console's Next list counts this, never the queue's whole wait.
	 */
	public function count(): int {
		$returns = isset( $this->blocks[ CallOrder::RETURNED ] );
		$count   = 0;
		foreach ( $this->waiting as $ticket ) {
			if ( $this->eligible( $ticket ) && ( ! $returns || null === $ticket['returned_at'] || $this->callable( $ticket ) ) ) {
				++$count;
			}
		}
		return $count;
	}

	/**
	 * Whether the desk's narrowing lets it call a ticket.
	 *
	 * @param array $ticket The ticket.
	 * @phpstan-param Waiting $ticket
	 */
	private function eligible( array $ticket ): bool {
		return ( ! isset( $this->filter['type'] ) || $this->filter['type'] === $ticket['type'] )
			&& ( ! isset( $this->filter['service_id'] ) || (int) $this->filter['service_id'] === $ticket['service_id'] );
	}

	/**
	 * Whether a ticket is returned and this desk may call it: any desk, or
	 * where the Returned block keeps it to the desk that marked it absent,
	 * that desk, or any while that desk is not open.
	 *
	 * @param array $ticket The ticket.
	 * @phpstan-param Waiting $ticket
	 */
	private function callable( array $ticket ): bool {
		if ( null === $ticket['returned_at'] ) {
			return false;
		}
		$caller = $this->blocks[ CallOrder::RETURNED ]['caller'] ?? CallOrder::CALLER_ANY;
		if ( CallOrder::CALLER_DESK !== $caller || null === $this->desk || null === $ticket['absent_desk'] || $this->desk === $ticket['absent_desk'] ) {
			return true;
		}
		return in_array( $ticket['absent_desk'], $this->closed, true );
	}

	/**
	 * Whether a returned ticket's place has come: none of the tickets it
	 * waits behind still waits ahead of it for this desk.
	 *
	 * @param array $ticket The returned ticket.
	 * @phpstan-param Waiting $ticket
	 */
	private function due( array $ticket ): bool {
		foreach ( $ticket['behind'] as $id ) {
			$ahead = $this->waiting[ $id ] ?? null;
			if ( null !== $ahead && $this->ahead( $ahead, $ticket ) && $this->eligible( $ahead ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Whether a waiting ticket is still ahead of a returned one: in the same
	 * queue, and not returned after it.
	 *
	 * @param array $ahead    The ticket it waited behind.
	 * @param array $returned The returned ticket.
	 * @phpstan-param Waiting $ahead
	 * @phpstan-param Waiting $returned
	 */
	private function ahead( array $ahead, array $returned ): bool {
		return $ahead['queue_id'] === $returned['queue_id']
			&& ( null === $ahead['returned_at'] || $ahead['returned_at'] < (int) $returned['returned_at'] );
	}

	/**
	 * Whether a block other than Returned offers a ticket. A returned ticket
	 * is offered only where the order has no Returned block.
	 *
	 * @param string $block   The block.
	 * @param array  $ticket  The ticket.
	 * @param bool   $returns Whether the order has a Returned block.
	 * @phpstan-param Waiting $ticket
	 */
	private function offers( string $block, array $ticket, bool $returns ): bool {
		if ( $returns && null !== $ticket['returned_at'] ) {
			return false;
		}
		return match ( $block ) {
			CallOrder::FORWARDED    => $ticket['forwarded'],
			CallOrder::DESK_SERVICE => null !== $this->prefer && $this->prefer === $ticket['service_id'],
			CallOrder::NORMAL       => true,
			default                 => false,
		};
	}

	/**
	 * Whether a returned ticket waiting in the queue holds a ticket back: the
	 * ticket is not one it waits behind.
	 *
	 * @param array               $ticket   The ticket.
	 * @param array<int, Waiting> $returned The returned tickets this desk may call.
	 * @phpstan-param Waiting $ticket
	 */
	private function held( array $ticket, array $returned ): bool {
		foreach ( $returned as $back ) {
			if ( $back['queue_id'] === $ticket['queue_id'] && ! in_array( $ticket['id'], $back['behind'], true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * What a ticket ranks by within a block: its issue, or for a returned
	 * ticket in the Returned block its return; then its id.
	 *
	 * @param array $ticket   The ticket.
	 * @param bool  $returned Whether the block is Returned.
	 * @phpstan-param Waiting $ticket
	 * @return array{int, int}
	 */
	private function rank( array $ticket, bool $returned ): array {
		return array( $returned ? (int) $ticket['returned_at'] : $ticket['issued_at'], $ticket['id'] );
	}
}
