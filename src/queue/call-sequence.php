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
 * The desk walks the blocks of its location's order ({@see CallOrder}) and
 * calls from the first block that offers a ticket, across every queue it
 * serves; within a block the oldest ticket wins (a returned ticket ranked by
 * its return), after the block's priority rule has picked, per queue,
 * between the oldest priority and the oldest general ticket: always the
 * priority one, or one priority after N general ones called from that block
 * in that queue today ({@see Tickets::blockCounters()}). With no priority
 * ticket waiting the rule calls the general one, and with no general one the
 * priority one. The desk's narrowing (priority only, one service) holds in
 * every block, before the order.
 *
 * The blocks: Forwarded (tickets forwarded to the queue), Returned (tickets
 * back from absent whose place has come), Desk's service (the desk's
 * preferred service, which desks do not have yet, so it offers nothing),
 * Priority from any service (the oldest priority ticket of every queue the
 * desk serves) and Normal queue (every ticket).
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
	 * @param array<string, Block>           $blocks   The blocks to walk, in order, by id.
	 * @param array                          $waiting  The tickets waiting in the desk's queues.
	 * @param array<int, array<string, int>> $counters Queue id => block => general calls since its last priority call.
	 * @param array<string, int|string>      $filter   The desk's narrowing: `type` or `service_id`.
	 * @param int|null                       $desk     The desk calling, or null for any desk.
	 * @param array                          $closed   The desks of the location that are not open.
	 * @param int|null                       $prefer   The desk's preferred service, which desks do not have yet.
	 * @phpstan-param list<Waiting> $waiting
	 * @phpstan-param list<int> $closed
	 */
	public function __construct(
		private array $blocks,
		array $waiting,
		private array $counters = array(),
		private array $filter = array(),
		private ?int $desk = null,
		private array $closed = array(),
		private ?int $prefer = null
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
		$queues = Desks::servedQueues( $desk );
		$closed = array();
		foreach ( Desks::where( array( 'location_id' => (int) $desk['location_id'] ) ) as $other ) {
			if ( empty( $other['is_open'] ) ) {
				$closed[] = (int) $other['id'];
			}
		}
		return new self(
			CallOrder::forLocation( (int) $desk['location_id'] ),
			Tickets::waitingIn( $queues, $day ),
			Tickets::blockCounters( $queues, $day ),
			Desks::filter( $desk ),
			(int) $desk['id'],
			$closed,
			// The desk's preferred service arrives in phase 3 of #364.
			null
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
		return new self( CallOrder::forLocation( $location ), $waiting, Tickets::blockCounters( array( $queue ), $day ) );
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
		$passed   = false;
		foreach ( $this->blocks as $id => $block ) {
			if ( CallOrder::RETURNED === $id ) {
				$pool   = array_filter( $callable, fn( array $ticket ): bool => $this->due( $ticket ) );
				$passed = true;
			} else {
				$pool = array_filter( $eligible, fn( array $ticket ): bool => $this->offers( $id, $ticket, $returns ) );
				if ( $passed ) {
					$pool = array_filter( $pool, fn( array $ticket ): bool => ! $this->held( $ticket, $callable ) );
				}
			}
			$ticket = $this->choose( $id, $block, $pool );
			if ( null !== $ticket ) {
				return array(
					'ticket' => $ticket,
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
	 * Record a call: the ticket leaves, and its block's counter in its queue
	 * moves.
	 *
	 * @param array $pick What {@see self::pick()} chose.
	 * @phpstan-param Pick $pick
	 */
	public function take( array $pick ): void {
		$ticket = $pick['ticket'];
		unset( $this->waiting[ $ticket['id'] ] );
		$count = $this->counters[ $ticket['queue_id'] ][ $pick['block'] ] ?? 0;

		$this->counters[ $ticket['queue_id'] ][ $pick['block'] ] = TicketService::TYPE_PRIORITY === $ticket['type'] ? 0 : $count + 1;
	}

	/**
	 * Every ticket in the order the desk would call them, if nobody else
	 * called and nothing new arrived. Written to nothing.
	 *
	 * @return list<int> Ticket ids.
	 */
	public function order(): array {
		$ids = array();
		for ( $pick = $this->pick(); null !== $pick; $pick = $this->pick() ) {
			$ids[] = $pick['ticket']['id'];
			$this->take( $pick );
		}
		return $ids;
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
			CallOrder::PRIORITY_ANY => TicketService::TYPE_PRIORITY === $ticket['type'],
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
	 * The ticket a block offers: per queue, the block's priority rule picks
	 * between the oldest priority and the oldest general ticket; then the
	 * oldest of those.
	 *
	 * @param string              $id    The block.
	 * @param array               $block Its settings.
	 * @param array<int, Waiting> $pool  The tickets it may offer.
	 * @phpstan-param Block $block
	 * @return Waiting|null
	 */
	private function choose( string $id, array $block, array $pool ): ?array {
		$returned = CallOrder::RETURNED === $id;
		$heads    = array();
		foreach ( $pool as $ticket ) {
			$kind = TicketService::TYPE_PRIORITY === $ticket['type'] ? 'priority' : 'general';
			$held = $heads[ $ticket['queue_id'] ][ $kind ] ?? null;
			if ( null === $held || $this->rank( $ticket, $returned ) < $this->rank( $held, $returned ) ) {
				$heads[ $ticket['queue_id'] ][ $kind ] = $ticket;
			}
		}
		$best = null;
		foreach ( $heads as $queue => $head ) {
			$priority = $head['priority'] ?? null;
			$general  = $head['general'] ?? null;
			$ratio    = CallOrder::PRIORITY_RATIO === $block['priority'] && ( $this->counters[ $queue ][ $id ] ?? 0 ) < $block['ratio'];
			$ticket   = null !== $general && ( null === $priority || $ratio ) ? $general : $priority;
			if ( null !== $ticket && ( null === $best || $this->rank( $ticket, $returned ) < $this->rank( $best, $returned ) ) ) {
				$best = $ticket;
			}
		}
		return $best;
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
