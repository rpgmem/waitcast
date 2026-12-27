<?php
/**
 * The call sequence at its edges.
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Tests\Functional;

use WaitCast\Model\Desks;
use WaitCast\Model\Locations;
use WaitCast\Model\Queues;
use WaitCast\Model\Services;
use WaitCast\Queue\CallOrder;
use WaitCast\Queue\CallSequence;
use WaitCast\Queue\Tickets;
use WaitCast\Queue\TicketService;
use WP_UnitTestCase;

/**
 * What the call sequence (#947) answers at its edges: the ratio counter
 * as each call moves it, from no count and from today's calls; the first
 * tickets only; the highest level of each queue; a returned ticket that any
 * desk or any desk of the moment may call; when a returned ticket's place
 * has come; the Forwarded and Desk's service blocks; a block it does not
 * know; and the closed desks of the desk's own location only.
 *
 * @covers \WaitCast\Queue\CallSequence
 */
final class CallSequenceRulesTest extends WP_UnitTestCase {

	private const DAY = '2026-12-07';

	/**
	 * A waiting ticket.
	 *
	 * @param int                  $id     Its id.
	 * @param string               $type   `general` or `priority`.
	 * @param array<string, mixed> $extra  Other fields.
	 * @return array<string, mixed>
	 */
	private static function wait( int $id, string $type = TicketService::TYPE_GENERAL, array $extra = array() ): array {
		return $extra + array(
			'id'          => $id,
			'queue_id'    => 1,
			'service_id'  => 1,
			'type'        => $type,
			'tier'        => '',
			'issued_at'   => 1000 + $id,
			'forwarded'   => false,
			'returned_at' => null,
			'absent_desk' => null,
			'behind'      => array(),
		);
	}

	/**
	 * Blocks by id.
	 *
	 * @param array<string, string> $blocks Block id => its caller.
	 * @return array<string, array<string, mixed>>
	 */
	private static function blocks( array $blocks ): array {
		$out = array();
		foreach ( $blocks as $id => $caller ) {
			$out[ $id ] = array(
				'id'      => $id,
				'enabled' => true,
				'caller'  => $caller,
			);
		}
		return $out;
	}

	/**
	 * A sequence.
	 *
	 * @param list<array<string, mixed>> $waiting The tickets.
	 * @param array<string, string>      $blocks  Block id => its caller.
	 * @param array<string, mixed>       $rule    The rule.
	 * @param int|null                   $desk    The desk calling.
	 * @param int|null                   $prefer  The service it takes first.
	 * @param list<string>               $tiers   The levels.
	 */
	private static function sequence( array $waiting, array $blocks = array( CallOrder::NORMAL => CallOrder::CALLER_ANY ), array $rule = array(), ?int $desk = null, ?int $prefer = null, array $tiers = array() ): CallSequence {
		return new CallSequence(
			self::blocks( $blocks ),
			$rule + array(
				'priority' => CallOrder::PRIORITY_ALWAYS,
				'ratio'    => 2,
			),
			$waiting,
			array(),
			array(),
			$desk,
			array(),
			$prefer,
			$tiers
		);
	}

	public function test_the_ratio_counts_each_general_call_and_restarts_after_a_priority_one(): void {
		$waiting = array();
		foreach ( range( 1, 5 ) as $id ) {
			$waiting[] = self::wait( $id );
		}
		$waiting[] = self::wait( 6, TicketService::TYPE_PRIORITY );
		$waiting[] = self::wait( 7, TicketService::TYPE_PRIORITY );
		$order     = self::sequence( $waiting, array( CallOrder::NORMAL => CallOrder::CALLER_ANY ), array( 'priority' => CallOrder::PRIORITY_RATIO ) )->order();
		self::assertSame( array( 1, 2, 6, 3, 4, 7, 5 ), $order );
	}

	public function test_first_takes_only_as_many_as_asked(): void {
		$waiting = array( self::wait( 1 ), self::wait( 2 ), self::wait( 3 ) );
		self::assertSame( array( 1, 2 ), self::sequence( $waiting )->first( 2 ) );
	}

	public function test_each_queue_calls_its_own_highest_level(): void {
		$waiting = array(
			self::wait( 2, TicketService::TYPE_PRIORITY, array( 'tier' => 't1' ) ),
			self::wait(
				1,
				TicketService::TYPE_PRIORITY,
				array(
					'queue_id' => 2,
					'tier'     => 't2',
				)
			),
		);
		$order   = self::sequence( $waiting, array( CallOrder::NORMAL => CallOrder::CALLER_ANY ), array(), null, null, array( 't1', 't2' ) )->order();
		self::assertSame( array( 1, 2 ), $order );
	}

	public function test_a_returned_ticket_any_desk_may_call_counts_at_another_desk(): void {
		$back = self::wait(
			1,
			TicketService::TYPE_GENERAL,
			array(
				'returned_at' => 2000,
				'absent_desk' => 6,
			)
		);
		self::assertSame( 1, self::sequence( array( $back ), array( CallOrder::RETURNED => CallOrder::CALLER_ANY ), array(), 5 )->count() );
		self::assertSame( 1, self::sequence( array( $back ), array( CallOrder::RETURNED => CallOrder::CALLER_DESK ) )->count() );
	}

	/**
	 * The first pick where a returned ticket (2) waits behind ticket 1, and
	 * ticket 3 waits in another queue, which it never holds back.
	 *
	 * @param array<string, mixed> $ahead Ticket 1's fields.
	 */
	private static function pickWith( array $ahead ): int {
		$waiting = array(
			self::wait( 1, TicketService::TYPE_GENERAL, $ahead ),
			self::wait(
				2,
				TicketService::TYPE_GENERAL,
				array(
					'returned_at' => 2000,
					'absent_desk' => 5,
					'behind'      => array( 1 ),
				)
			),
			self::wait( 3, TicketService::TYPE_GENERAL, array( 'queue_id' => 2 ) ),
		);
		$blocks  = array(
			CallOrder::RETURNED => CallOrder::CALLER_DESK,
			CallOrder::NORMAL   => CallOrder::CALLER_ANY,
		);
		$pick    = self::sequence( $waiting, $blocks, array(), 5 )->pick();
		return (int) ( $pick['ticket']['id'] ?? 0 );
	}

	public function test_a_returned_ticket_s_place_comes_once_nothing_it_waits_behind_is_ahead(): void {
		$elsewhere = array(
			'returned_at' => 1000,
			'absent_desk' => 6,
		);
		self::assertSame( 3, self::pickWith( $elsewhere ), 'A ticket returned before it still holds it.' );
		self::assertSame( 2, self::pickWith( array( 'returned_at' => 3000 ) + $elsewhere ), 'One returned after it does not.' );
		self::assertSame( 2, self::pickWith( array( 'returned_at' => 2000 ) + $elsewhere ), 'Nor one returned at the same moment.' );
		self::assertSame( 2, self::pickWith( array( 'queue_id' => 2 ) ), 'Nor one of another queue.' );
	}

	public function test_the_forwarded_and_the_desk_s_service_blocks_go_first(): void {
		$waiting = array(
			self::wait( 1 ),
			self::wait( 2, TicketService::TYPE_GENERAL, array( 'forwarded' => true ) ),
			self::wait( 3, TicketService::TYPE_GENERAL, array( 'service_id' => 9 ) ),
		);
		$blocks  = array(
			CallOrder::FORWARDED    => CallOrder::CALLER_ANY,
			CallOrder::DESK_SERVICE => CallOrder::CALLER_ANY,
			CallOrder::NORMAL       => CallOrder::CALLER_ANY,
		);
		$pick    = self::sequence( $waiting, $blocks, array(), 5, 9 )->pick();
		self::assertSame( array( 2, CallOrder::FORWARDED ), array( $pick['ticket']['id'] ?? 0, $pick['block'] ?? '' ) );

		unset( $waiting[1] );
		$pick = self::sequence( array_values( $waiting ), $blocks, array(), 5, 9 )->pick();
		self::assertSame( array( 3, CallOrder::DESK_SERVICE ), array( $pick['ticket']['id'] ?? 0, $pick['block'] ?? '' ) );
	}

	public function test_a_block_it_does_not_know_offers_nothing(): void {
		$blocks = array(
			'fake-block'      => CallOrder::CALLER_ANY,
			CallOrder::NORMAL => CallOrder::CALLER_ANY,
		);
		self::assertSame( CallOrder::NORMAL, self::sequence( array( self::wait( 1 ) ), $blocks )->pick()['block'] ?? '' );
	}

	/**
	 * A ticket row.
	 *
	 * @param int                  $location The location.
	 * @param int                  $queue    The queue.
	 * @param int                  $service  The service.
	 * @param int                  $number   Its number.
	 * @param array<string, mixed> $columns  Columns to set.
	 */
	private static function ticket( int $location, int $queue, int $service, int $number, array $columns = array() ): int {
		$id = Tickets::insert(
			$columns + array(
				'location_id'    => $location,
				'queue_id'       => $queue,
				'service_id'     => $service,
				'day'            => self::DAY,
				'number'         => $number,
				'code'           => sprintf( 'A%03d', $number ),
				'type'           => TicketService::TYPE_GENERAL,
				'status'         => TicketService::STATUS_ISSUED,
				'name_encrypted' => '',
				'source'         => TicketService::SOURCE_ISSUER,
				'token_hash'     => hash( 'sha256', 'fake-token-' . $location . '-' . $number ),
				'issued_at'      => 1000 + $number,
			)
		);
		self::assertGreaterThan( 0, $id );
		return $id;
	}

	public function test_the_neutral_sequence_counts_today_s_general_calls(): void {
		$location = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$queue    = (int) Queues::insert(
			array(
				'location_id' => $location,
				'name'        => 'Main',
			)
		);
		$service  = (int) Services::insert(
			array(
				'location_id' => $location,
				'queue_id'    => $queue,
				'name'        => 'Enrolment',
			)
		);
		CallOrder::saveOwn( $location, array( 'priority' => CallOrder::PRIORITY_RATIO ) + CallOrder::general() );
		foreach ( array( 1, 2 ) as $number ) {
			self::ticket(
				$location,
				$queue,
				$service,
				$number,
				array(
					'status'    => TicketService::STATUS_FINISHED,
					'called_at' => 1100 + $number,
				)
			);
		}
		$general  = self::ticket( $location, $queue, $service, 3 );
		$priority = self::ticket( $location, $queue, $service, 4, array( 'type' => TicketService::TYPE_PRIORITY ) );
		self::assertSame( array( $priority, $general ), CallSequence::neutral( $location, $queue, self::DAY )->order() );
	}

	public function test_a_desk_counts_only_its_own_location_s_closed_desks(): void {
		$location = (int) Locations::insert( array( 'name' => 'Reception' ) );
		self::assertTrue( Locations::update( $location, array( 'absent_marking' => true ) ) );
		$order = CallOrder::general();
		foreach ( $order['blocks'] as $i => $block ) {
			if ( CallOrder::RETURNED === $block['id'] ) {
				$order['blocks'][ $i ]['caller'] = CallOrder::CALLER_DESK;
			}
		}
		CallOrder::saveOwn( $location, $order );
		$queue   = (int) Queues::insert(
			array(
				'location_id' => $location,
				'name'        => 'Main',
			)
		);
		$service = (int) Services::insert(
			array(
				'location_id' => $location,
				'queue_id'    => $queue,
				'name'        => 'Enrolment',
			)
		);
		$desk    = (int) Desks::insert(
			array(
				'location_id' => $location,
				'label'       => 'Desk 1',
				'is_open'     => true,
			)
		);
		$annex   = (int) Locations::insert( array( 'name' => 'Annex' ) );
		$there   = (int) Desks::insert(
			array(
				'location_id' => $annex,
				'label'       => 'Desk 9',
			)
		);
		self::ticket(
			$location,
			$queue,
			$service,
			1,
			array(
				'returned_at' => 2000,
				'absent_desk' => $there,
			)
		);
		$row = Desks::find( $desk );
		self::assertIsArray( $row );
		self::assertSame( 0, CallSequence::forDesk( $row, self::DAY )->count() );
	}
}
