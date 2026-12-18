<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Database\Schema;
use WaitCast\Model\Desks;
use WaitCast\Model\Locations;
use WaitCast\Model\Queues;
use WaitCast\Model\Services;
use WaitCast\Queue\CallOrder;
use WaitCast\Queue\Estimate;
use WaitCast\Queue\Tickets;
use WaitCast\Queue\TicketService;
use WP_Error;
use WP_UnitTestCase;

/**
 * The call order as blocks, and a return by position (#365).
 *
 * @covers \WaitCast\Queue\CallOrder
 * @covers \WaitCast\Queue\CallSequence
 * @covers \WaitCast\Queue\TicketService
 * @covers \WaitCast\Queue\Tickets
 * @covers \WaitCast\Queue\Estimate
 */
final class CallOrderTest extends WP_UnitTestCase {

	use ChangesCallOrder;

	/**
	 * Monday 2026-12-07, 10:00 UTC, the site's timezone in the tests.
	 */
	private const NOW = 1796637600;

	private const OPERATOR = 1;

	private int $location;
	private int $queue;
	private int $service;
	private int $desk;
	private int $clock = self::NOW;

	public function set_up(): void {
		parent::set_up();
		delete_option( CallOrder::OPTION );
		$this->clock    = self::NOW;
		$this->location = (int) Locations::insert(
			array(
				'name'           => 'Reception',
				'absent_marking' => true,
			)
		);
		$this->queue    = (int) Queues::insert( array( 'location_id' => $this->location, 'name' => 'Main' ) );
		$this->service  = (int) Services::insert( array( 'location_id' => $this->location, 'queue_id' => $this->queue, 'name' => 'Enrolment' ) );
		$this->desk     = $this->openDesk();
	}

	/**
	 * An open desk held by the operator.
	 *
	 * @param array<string, mixed> $columns Extra columns.
	 */
	private function openDesk( array $columns = array() ): int {
		$desk = Desks::insert(
			$columns + array(
				'location_id' => $this->location,
				'label'       => 'Desk',
				'is_open'     => true,
				'opened_by'   => self::OPERATOR,
			)
		);
		self::assertIsInt( $desk );
		return $desk;
	}

	/**
	 * The next moment.
	 */
	private function tick(): int {
		$this->clock += 10;
		return $this->clock;
	}

	/**
	 * Issue a ticket now.
	 *
	 * @param string   $name    The name.
	 * @param string   $type    The type.
	 * @param int|null $service Service id.
	 * @return array<string, mixed>
	 */
	private function issue( string $name, string $type = TicketService::TYPE_GENERAL, ?int $service = null ): array {
		$result = TicketService::issue( $service ?? $this->service, $type, $name, TicketService::SOURCE_ISSUER, array(), $this->tick() );
		self::assertIsArray( $result, $result instanceof WP_Error ? $result->get_error_message() : '' );
		return $result['ticket'];
	}

	/**
	 * Call the next ticket at a desk, finishing it.
	 *
	 * @param int $desk The desk; the default one when 0.
	 */
	private function callOne( int $desk = 0 ): ?string {
		$desk   = $desk ? $desk : $this->desk;
		$ticket = TicketService::callNext( $desk, self::OPERATOR, $this->tick() );
		if ( null === $ticket ) {
			return null;
		}
		self::assertIsArray( $ticket );
		self::assertIsArray( TicketService::finish( (int) $ticket['id'], $desk, $this->tick() ) );
		return (string) $ticket['code'];
	}

	/**
	 * The codes a desk calls, finishing each, until nothing waits for it.
	 *
	 * @param int $desk The desk; the default one when 0.
	 * @return list<string>
	 */
	private function callAll( int $desk = 0 ): array {
		$codes = array();
		for ( $i = 0; $i < 20; $i++ ) {
			$code = $this->callOne( $desk );
			if ( null === $code ) {
				return $codes;
			}
			$codes[] = $code;
		}
		self::fail( 'The queue never emptied.' );
	}

	/**
	 * Call the next ticket at a desk and mark it absent.
	 *
	 * @param int $desk The desk; the default one when 0.
	 * @return array<string, mixed>
	 */
	private function callAbsent( int $desk = 0 ): array {
		$desk   = $desk ? $desk : $this->desk;
		$ticket = TicketService::callNext( $desk, self::OPERATOR, $this->tick() );
		self::assertIsArray( $ticket );
		$absent = TicketService::absent( (int) $ticket['id'], $desk, $this->tick() );
		self::assertIsArray( $absent );
		return $absent;
	}

	/**
	 * Return an absent ticket to its queue.
	 *
	 * @param array<string, mixed> $ticket The ticket.
	 * @param int                  $desk   The desk; the default one when 0.
	 * @return array<string, mixed>
	 */
	private function giveBack( array $ticket, int $desk = 0 ): array {
		$back = TicketService::returnToQueue( (int) $ticket['id'], $desk ? $desk : $this->desk, self::OPERATOR, $this->tick() );
		self::assertIsArray( $back, $back instanceof WP_Error ? $back->get_error_code() : '' );
		return $back;
	}

	/**
	 * Mark a waiting ticket as forwarded, as {@see TicketService::forward()} leaves it.
	 *
	 * @param array<string, mixed> $ticket The ticket.
	 */
	private function forwarded( array $ticket ): void {
		global $wpdb;
		$wpdb->update( Schema::table( Schema::TICKETS ), array( 'forwarded' => 1 ), array( 'id' => (int) $ticket['id'] ) );
	}

	/**
	 * A second queue of the location with its service.
	 *
	 * @param string $prefix The service's letter.
	 * @return array{int, int} Queue and service ids.
	 */
	private function secondQueue( string $prefix = 'B' ): array {
		$queue   = (int) Queues::insert( array( 'location_id' => $this->location, 'name' => 'Annex' ) );
		$service = (int) Services::insert(
			array(
				'location_id'     => $this->location,
				'queue_id'        => $queue,
				'name'            => 'Records',
				'prefix_general'  => $prefix,
			)
		);
		return array( $queue, $service );
	}

	public function test_the_default_order_and_what_a_location_walks(): void {
		$defaults = CallOrder::defaults();
		self::assertSame( array( CallOrder::PRIORITY_ALWAYS, CallOrder::RATIO_DEFAULT ), array( $defaults['priority'], $defaults['ratio'] ), 'Priority first, as before.' );
		$ids = array_map( static fn( array $block ): string => $block['id'], $defaults['blocks'] );
		self::assertSame( array( CallOrder::FORWARDED, CallOrder::RETURNED, CallOrder::DESK_SERVICE, CallOrder::NORMAL ), $ids );
		self::assertSame( $ids, array_keys( CallOrder::forLocation( $this->location ) ) );

		Locations::update( $this->location, array( 'absent_marking' => false ) );
		self::assertSame( array( CallOrder::FORWARDED, CallOrder::DESK_SERVICE, CallOrder::NORMAL ), array_keys( CallOrder::forLocation( $this->location ) ), 'No Returned block where operators may not mark absent.' );
		self::assertNull( CallOrder::returned( $this->location ) );

		$own             = CallOrder::general();
		$own['priority'] = CallOrder::PRIORITY_RATIO;
		foreach ( $own['blocks'] as $i => $block ) {
			$own['blocks'][ $i ]['enabled'] = CallOrder::NORMAL === $block['id'];
		}
		CallOrder::saveOwn( $this->location, $own );
		self::assertSame( array( CallOrder::NORMAL ), array_keys( CallOrder::forLocation( $this->location ) ), 'A location\'s own order wins.' );
		self::assertSame(
			array(
				'priority' => CallOrder::PRIORITY_RATIO,
				'ratio'    => CallOrder::RATIO_DEFAULT,
			),
			CallOrder::rule( $this->location ),
			'Its rule too.'
		);
		CallOrder::saveOwn( $this->location, null );
		self::assertNull( CallOrder::own( $this->location ), 'Null inherits the general order again.' );
		self::assertSame( CallOrder::PRIORITY_ALWAYS, CallOrder::rule( $this->location )['priority'] );
	}

	public function test_sanitizing_keeps_one_rule_and_every_block_with_normal_enabled_and_last(): void {
		$order = CallOrder::sanitize(
			array(
				'priority' => CallOrder::PRIORITY_RATIO,
				'ratio'    => 99,
				'blocks'   => array(
					array(
						'id'       => CallOrder::NORMAL,
						'enabled'  => false,
						'priority' => 'ratio',
					),
					array(
						'id'       => CallOrder::RETURNED,
						'enabled'  => true,
						'position' => 'sideways',
						'nth'      => 1,
					),
					array( 'id' => 'priority_any' ),
					'not a block',
				),
			)
		);
		self::assertSame( CallOrder::PRIORITY_RATIO, $order['priority'] );
		self::assertSame( CallOrder::RATIO_DEFAULT, $order['ratio'], 'A value out of its range takes the default.' );
		$blocks = $order['blocks'];
		self::assertSame( array( CallOrder::RETURNED, CallOrder::FORWARDED, CallOrder::DESK_SERVICE, CallOrder::NORMAL ), array_map( static fn( array $block ): string => $block['id'], $blocks ) );
		self::assertFalse( $blocks[1]['enabled'], 'A block left out is kept, disabled, with its settings.' );
		self::assertSame(
			array(
				'id'       => CallOrder::NORMAL,
				'enabled'  => true,
				'leftover' => 'discard',
			),
			$blocks[3],
			'Normal queue is always there, and a block holds no priority rule of its own.'
		);
		self::assertSame( CallOrder::RETURN_SECOND, $blocks[0]['position'] );
		self::assertSame( CallOrder::NTH_DEFAULT, $blocks[0]['nth'] );
	}

	public function test_priority_first_is_absolute_across_blocks(): void {
		$forwarded = $this->issue( 'Ana Souza' );
		$priority  = $this->issue( 'Bia Lima', TicketService::TYPE_PRIORITY );
		$general   = $this->issue( 'Caio Reis' );
		$this->forwarded( $forwarded );

		self::assertSame( array( $priority['code'], $forwarded['code'], $general['code'] ), $this->callAll(), 'A forwarded general ticket does not pass a waiting priority one; then Forwarded comes before Normal queue.' );
	}

	public function test_blocks_order_the_tickets_of_one_type(): void {
		$first = $this->issue( 'Ana Souza', TicketService::TYPE_PRIORITY );
		$later = $this->issue( 'Bia Lima', TicketService::TYPE_PRIORITY );
		$this->forwarded( $later );

		self::assertSame( array( $later['code'], $first['code'] ), $this->callAll(), 'Among priority tickets, the forwarded one first.' );
	}

	public function test_a_ratio_counts_every_call_of_the_queue_whatever_block(): void {
		$this->rule( CallOrder::PRIORITY_RATIO, 2 );
		$f1 = $this->issue( 'Ana Souza' );
		$f2 = $this->issue( 'Bia Lima' );
		$p3 = $this->issue( 'Caio Reis', TicketService::TYPE_PRIORITY );
		$g4 = $this->issue( 'Davi Melo' );
		$this->forwarded( $f1 );
		$this->forwarded( $f2 );

		self::assertSame( array( $f1['code'], $f2['code'], $p3['code'], $g4['code'] ), $this->callAll(), 'Two general calls from Forwarded, then the priority one.' );
		self::assertSame( array( $this->queue => 1 ), Tickets::generalCallsSincePriority( array( $this->queue ), '2026-12-07' ) );
	}

	public function test_a_returned_priority_ticket_goes_before_a_returned_general_one(): void {
		$this->block( CallOrder::RETURNED, array( 'position' => CallOrder::RETURN_FIRST ) );
		$rg = $this->issue( 'Ana Souza' );
		$rp = $this->issue( 'Bia Lima', TicketService::TYPE_PRIORITY );
		$n1 = $this->issue( 'Caio Reis' );
		self::assertSame( $rp['id'], $this->callAbsent()['id'], 'Priority first.' );
		self::assertSame( $rg['id'], $this->callAbsent()['id'] );
		$this->giveBack( $rg );
		$this->giveBack( $rp );

		self::assertSame( array( $rp['code'], $rg['code'], $n1['code'] ), $this->callAll(), 'The priority one, returned last, still goes first.' );
	}

	public function test_a_second_place_return_is_called_after_exactly_one_ticket_whatever_arrives(): void {
		$this->block( CallOrder::RETURNED, array( 'position' => CallOrder::RETURN_SECOND ) );
		list( $a, $b, $c ) = array( $this->issue( 'Ana Souza' ), $this->issue( 'Bia Lima' ), $this->issue( 'Caio Reis' ) );
		$this->callAbsent();
		$back = $this->giveBack( $a );
		self::assertSame( (string) $b['id'], $back['return_behind'], 'It waits behind the one ticket ahead of it then.' );

		$d = $this->issue( 'Davi Melo' );
		$e = $this->issue( 'Eva Rocha', TicketService::TYPE_PRIORITY );
		self::assertSame( $b['code'], $this->callOne() );
		$f = $this->issue( 'Fabio Nunes', TicketService::TYPE_PRIORITY );
		self::assertSame( array( $a['code'], $e['code'], $f['code'], $c['code'], $d['code'] ), $this->callAll(), 'New tickets, priority ones included, never pass it.' );
	}

	public function test_an_end_return_waits_behind_every_ticket_waiting_then_and_none_after(): void {
		$this->block( CallOrder::RETURNED, array( 'position' => CallOrder::RETURN_END ) );
		list( $a, $b, $c ) = array( $this->issue( 'Ana Souza' ), $this->issue( 'Bia Lima' ), $this->issue( 'Caio Reis' ) );
		$this->callAbsent();
		$back = $this->giveBack( $a );
		self::assertSame( $b['id'] . ',' . $c['id'], $back['return_behind'] );
		$d = $this->issue( 'Davi Melo' );

		self::assertSame( array( $b['code'], $c['code'], $a['code'], $d['code'] ), $this->callAll() );
	}

	public function test_an_nth_return_counts_places(): void {
		$this->block(
			CallOrder::RETURNED,
			array(
				'position' => CallOrder::RETURN_NTH,
				'nth'      => 3,
			)
		);
		list( $a, $b, $c, $d ) = array( $this->issue( 'Ana Souza' ), $this->issue( 'Bia Lima' ), $this->issue( 'Caio Reis' ), $this->issue( 'Davi Melo' ) );
		$this->callAbsent();
		$this->giveBack( $a );
		self::assertSame( array( $b['code'], $c['code'], $a['code'], $d['code'] ), $this->callAll(), 'Third: two tickets before it.' );
	}

	public function test_a_ticket_ahead_marked_absent_or_forwarded_away_no_longer_holds_the_return(): void {
		list( $queue, $records ) = $this->secondQueue();
		Desks::setQueues( $this->desk, array( $this->queue ) );
		$this->block(
			CallOrder::RETURNED,
			array(
				'position' => CallOrder::RETURN_NTH,
				'nth'      => 3,
			)
		);
		list( $a, $b, $c, $d ) = array( $this->issue( 'Ana Souza' ), $this->issue( 'Bia Lima' ), $this->issue( 'Caio Reis' ), $this->issue( 'Davi Melo' ) );
		$this->callAbsent();
		$this->giveBack( $a );

		self::assertSame( $b['id'], $this->callAbsent()['id'], 'B, absent, leaves the queue.' );
		$called = TicketService::callNext( $this->desk, self::OPERATOR, $this->tick() );
		self::assertIsArray( $called );
		self::assertSame( $c['id'], $called['id'] );
		$moved = TicketService::forward( (int) $c['id'], $this->desk, $records );
		self::assertIsArray( $moved );
		self::assertSame( $queue, $moved['queue_id'], 'C waits in another queue now.' );

		self::assertSame( array( $a['code'], $d['code'] ), $this->callAll(), 'Nothing it waited behind is ahead of it any more.' );
	}

	public function test_a_ratio_counts_per_queue_and_the_oldest_candidate_wins(): void {
		list( $annex, $records ) = $this->secondQueue();
		$this->rule( CallOrder::PRIORITY_RATIO, 1 );
		$g1 = $this->issue( 'Ana Souza' );
		$p2 = $this->issue( 'Bia Lima', TicketService::TYPE_PRIORITY );
		$p3 = $this->issue( 'Caio Reis', TicketService::TYPE_PRIORITY, $records );
		$g4 = $this->issue( 'Davi Melo', TicketService::TYPE_GENERAL, $records );

		// Main offers G1 (no general call yet), Annex G4: G1 is older. Then
		// Main has had its general call and offers P2; Annex still G4.
		self::assertSame( array( $g1['code'], $p2['code'], $g4['code'], $p3['code'] ), $this->callAll() );
		self::assertSame(
			array(
				$this->queue => 0,
				$annex       => 0,
			),
			Tickets::generalCallsSincePriority( array( $this->queue, $annex ), '2026-12-07' )
		);
	}

	public function test_a_desks_narrowing_holds_in_every_block(): void {
		list( , $records ) = $this->secondQueue();
		$narrow = $this->openDesk( array( 'label' => 'Records' ) );
		$modes = array();
		foreach ( Services::where( array( 'location_id' => $this->location ) ) as $row ) {
			$modes[ (int) $row['id'] ] = $records === (int) $row['id'] ? Desks::MODE_ALL : Desks::MODE_NONE;
		}
		self::assertTrue( Desks::setModes( $narrow, $modes ) );
		$other_forwarded = $this->issue( 'Ana Souza' );
		$other_returned  = $this->issue( 'Bia Lima' );
		$normal          = $this->issue( 'Caio Reis', TicketService::TYPE_GENERAL, $records );
		$returned        = $this->issue( 'Davi Melo', TicketService::TYPE_GENERAL, $records );
		$forwarded       = $this->issue( 'Eva Rocha', TicketService::TYPE_GENERAL, $records );
		$this->forwarded( $other_forwarded );
		$this->forwarded( $forwarded );
		global $wpdb;
		foreach ( array( $other_returned, $returned ) as $ticket ) {
			$wpdb->update(
				Schema::table( Schema::TICKETS ),
				array(
					'returned_at' => $this->tick(),
					'returns'     => 1,
				),
				array( 'id' => (int) $ticket['id'] )
			);
		}

		self::assertSame( array( $forwarded['code'], $returned['code'], $normal['code'] ), $this->callAll( $narrow ), 'Forwarded, Returned and Normal queue, each only for its service.' );
		self::assertSame( array( $other_forwarded['code'], $other_returned['code'] ), $this->callAll() );
	}

	public function test_a_return_not_due_is_still_called_when_nothing_else_waits_for_the_desk(): void {
		$this->block( CallOrder::RETURNED, array( 'position' => CallOrder::RETURN_END ) );
		$priority_desk = $this->openDesk( array( 'label' => 'Priority' ) );
		self::assertTrue( Desks::setModes( $priority_desk, array( $this->service => Desks::MODE_PRIORITY ) ) );
		$p = $this->issue( 'Ana Souza', TicketService::TYPE_PRIORITY );
		$g = $this->issue( 'Bia Lima' );
		$this->callAbsent( $priority_desk );
		$back = $this->giveBack( $p, $priority_desk );
		self::assertSame( (string) $g['id'], $back['return_behind'] );

		self::assertSame( array( $p['code'] ), $this->callAll( $priority_desk ), 'The ticket ahead is one this desk never calls.' );
		self::assertSame( array( $g['code'] ), $this->callAll() );
	}

	public function test_a_forwarded_ticket_without_a_forwarded_block_waits_in_normal_by_issue_and_type(): void {
		$this->block( CallOrder::FORWARDED, array( 'enabled' => false ) );
		$second  = $this->openDesk( array( 'label' => 'Desk 2' ) );
		$records = (int) Services::insert( array( 'location_id' => $this->location, 'queue_id' => $this->queue, 'name' => 'Records' ) );
		$a = $this->issue( 'Ana Souza' );
		$b = $this->issue( 'Bia Lima' );
		$c = $this->issue( 'Caio Reis' );
		$first_call = TicketService::callNext( $this->desk, self::OPERATOR, $this->tick() );
		self::assertIsArray( $first_call );
		$second_call = TicketService::callNext( $second, self::OPERATOR, $this->tick() );
		self::assertIsArray( $second_call );
		self::assertSame( $b['id'], $second_call['id'] );
		self::assertIsArray( TicketService::forward( (int) $b['id'], $second, $records ) );
		self::assertIsArray( TicketService::finish( (int) $a['id'], $this->desk, $this->tick() ) );
		$p = $this->issue( 'Davi Melo', TicketService::TYPE_PRIORITY );

		self::assertSame( array( $p['code'], $b['code'], $c['code'] ), $this->callAll(), 'Nothing is stranded: B goes by its issue and its type.' );
	}

	public function test_a_returned_ticket_without_a_returned_block_waits_in_normal_by_issue_and_type(): void {
		$this->block( CallOrder::RETURNED, array( 'position' => CallOrder::RETURN_END ) );
		$a = $this->issue( 'Ana Souza' );
		$b = $this->issue( 'Bia Lima' );
		$c = $this->issue( 'Caio Reis' );
		$this->callAbsent();
		$this->giveBack( $a );
		$this->block( CallOrder::RETURNED, array( 'enabled' => false ) );
		$p = $this->issue( 'Davi Melo', TicketService::TYPE_PRIORITY );

		self::assertSame( array( $p['code'], $a['code'], $b['code'], $c['code'] ), $this->callAll(), 'Nothing is stranded: A goes by its issue and its type.' );
	}

	public function test_the_estimate_follows_the_order(): void {
		$service = Services::find( $this->service );
		self::assertNotNull( $service );
		$a = $this->issue( 'Ana Souza' );
		$b = $this->issue( 'Bia Lima' );
		$c = $this->issue( 'Caio Reis' );
		$this->callAbsent();
		$this->giveBack( $a );

		self::assertSame(
			array(
				$b['id'] => 0,
				$a['id'] => 1,
				$c['id'] => 2,
			),
			Estimate::places( $this->location, $this->queue, '2026-12-07' ),
			'Second place: after B, before C.'
		);
		self::assertSame( 1, Estimate::ahead( $service, '2026-12-07', TicketService::TYPE_GENERAL, (int) $a['id'] ) );
		self::assertSame( 2, Estimate::ahead( $service, '2026-12-07', TicketService::TYPE_GENERAL, (int) $c['id'] ) );
		self::assertSame( 3, Estimate::ahead( $service, '2026-12-07', TicketService::TYPE_GENERAL ), 'A ticket not issued yet goes after all of them.' );
		self::assertSame( 0, Estimate::ahead( $service, '2026-12-07', TicketService::TYPE_PRIORITY ), 'A priority one has no general ticket ahead under "always", a return included: an approximation.' );
	}

	public function test_the_estimate_under_always_counts_the_type_then_every_priority_for_a_general(): void {
		$service = Services::find( $this->service );
		self::assertNotNull( $service );
		$g1 = $this->issue( 'Ana Souza' );
		$g2 = $this->issue( 'Bia Lima' );
		$p3 = $this->issue( 'Caio Reis', TicketService::TYPE_PRIORITY );
		$this->issue( 'Davi Melo', TicketService::TYPE_PRIORITY );
		$this->forwarded( $g2 );

		self::assertSame( 4, Estimate::ahead( $service, '2026-12-07', TicketService::TYPE_GENERAL ), 'Both general and both priority tickets.' );
		self::assertSame( 2, Estimate::ahead( $service, '2026-12-07', TicketService::TYPE_PRIORITY ), 'Only the priority ones.' );
		self::assertSame( 0, Estimate::ahead( $service, '2026-12-07', TicketService::TYPE_PRIORITY, (int) $p3['id'] ) );
		self::assertSame( 3, Estimate::ahead( $service, '2026-12-07', TicketService::TYPE_GENERAL, (int) $g1['id'] ), 'The forwarded one, issued later, is ahead of it, and both priority ones.' );
		self::assertSame( 2, Estimate::ahead( $service, '2026-12-07', TicketService::TYPE_GENERAL, (int) $g2['id'] ) );
	}

	public function test_the_estimate_under_a_ratio_interleaves_from_the_queues_counter(): void {
		$this->rule( CallOrder::PRIORITY_RATIO, 2 );
		$service = Services::find( $this->service );
		self::assertNotNull( $service );
		$this->issue( 'Ana Souza' );
		$this->issue( 'Bia Lima' );
		$this->issue( 'Caio Reis' );
		$p = $this->issue( 'Davi Melo', TicketService::TYPE_PRIORITY );

		// G1, G2, P, G3: then a new priority ticket.
		self::assertSame( 2, Estimate::ahead( $service, '2026-12-07', TicketService::TYPE_PRIORITY, (int) $p['id'] ) );
		self::assertSame( 4, Estimate::ahead( $service, '2026-12-07', TicketService::TYPE_PRIORITY ) );
		self::assertSame( 4, Estimate::ahead( $service, '2026-12-07', TicketService::TYPE_GENERAL ), 'G1, G2, P, G3.' );

		$this->callOne();
		$this->callOne();
		// The counter is at 2: the priority one goes now.
		self::assertSame( 0, Estimate::ahead( $service, '2026-12-07', TicketService::TYPE_PRIORITY, (int) $p['id'] ) );
		self::assertSame( 2, Estimate::ahead( $service, '2026-12-07', TicketService::TYPE_GENERAL ), 'P, G3.' );
	}
}
