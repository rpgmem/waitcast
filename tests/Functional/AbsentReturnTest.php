<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Database\Schema;
use WaitCast\Follow\View;
use WaitCast\Model\Closures;
use WaitCast\Model\Desks;
use WaitCast\Model\Locations;
use WaitCast\Model\Queues;
use WaitCast\Model\Services;
use WaitCast\Push\Reinforcement;
use WaitCast\Queue\CallOrder;
use WaitCast\Queue\DailyJob;
use WaitCast\Queue\TicketFigures;
use WaitCast\Queue\Tickets;
use WaitCast\Queue\TicketService;
use WP_Error;
use WP_UnitTestCase;

/**
 * Absent tickets returned to the queue (#346): where a returned ticket
 * enters, who may call it, the limits on a return, and what the follow page,
 * the push notice and the reports make of it. Since #365 the settings are the
 * Returned block of the call order, and the place is a position.
 *
 * @covers \WaitCast\Queue\TicketService
 * @covers \WaitCast\Queue\CallSequence
 * @covers \WaitCast\Queue\CallOrder
 * @covers \WaitCast\Queue\Tickets
 * @covers \WaitCast\Push\Reinforcement
 * @covers \WaitCast\Follow\View
 * @covers \WaitCast\Reports\Consolidation
 * @covers \WaitCast\Queue\AbsentTickets
 * @covers \WaitCast\Queue\TicketFigures
 */
final class AbsentReturnTest extends WP_UnitTestCase {

	/**
	 * Monday 2026-12-07, 10:00 UTC, the site's timezone in the tests.
	 */
	private const NOW = 1796637600;

	private const OPERATOR = 1;

	private int $location;
	private int $queue;
	private int $service;
	private int $desk;

	/**
	 * What `site_pwa_push` was asked to send.
	 *
	 * @var list<array{users: mixed, message: array<string, mixed>, kind: string}>
	 */
	private array $sent = array();

	/**
	 * The moment the next step of a test happens, so calls and returns keep
	 * their order.
	 */
	private int $clock = self::NOW;

	public function set_up(): void {
		parent::set_up();
		$this->clock    = self::NOW;
		$this->location = (int) Locations::insert(
			array(
				'name'           => 'Reception',
				'absent_marking' => true,
			)
		);
		$this->queue    = (int) Queues::insert( array( 'location_id' => $this->location, 'name' => 'Main' ) );
		$this->service  = (int) Services::insert( array( 'location_id' => $this->location, 'queue_id' => $this->queue, 'name' => 'Enrolment' ) );
		$this->desk     = $this->openDesk( 'Desk 1', self::OPERATOR );
		delete_option( CallOrder::OPTION );
		$this->sent     = array();
		add_action(
			'site_pwa_push',
			function ( $users, $message, $kind ): void {
				$this->sent[] = array(
					'users'   => $users,
					'message' => $message,
					'kind'    => $kind,
				);
			},
			10,
			3
		);
	}

	public function tear_down(): void {
		remove_all_actions( 'site_pwa_push' );
		remove_all_filters( 'site_pwa_push_types' );
		parent::tear_down();
	}

	/**
	 * An open desk held by an operator.
	 *
	 * @param string $label The label.
	 * @param int    $user  Who holds it.
	 */
	private function openDesk( string $label, int $user ): int {
		$desk = Desks::insert(
			array(
				'location_id' => $this->location,
				'label'       => $label,
				'is_open'     => true,
				'opened_by'   => $user,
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
	 * Issue tickets in order.
	 *
	 * @param string ...$names The names.
	 * @return list<array<string, mixed>>
	 */
	private function issue( string ...$names ): array {
		$tickets = array();
		foreach ( $names as $name ) {
			$result = TicketService::issue( $this->service, TicketService::TYPE_GENERAL, $name, TicketService::SOURCE_ISSUER, array(), $this->tick() );
			self::assertIsArray( $result );
			$tickets[] = $result['ticket'];
		}
		return $tickets;
	}

	/**
	 * Call the next ticket at a desk and mark it absent.
	 *
	 * @param int $desk The desk.
	 * @param int $user Who calls.
	 * @return array<string, mixed>
	 */
	private function callAbsent( int $desk = 0, int $user = self::OPERATOR ): array {
		$desk   = $desk ? $desk : $this->desk;
		$ticket = TicketService::callNext( $desk, $user, $this->tick() );
		self::assertIsArray( $ticket );
		$absent = TicketService::absent( (int) $ticket['id'], $desk, $this->tick() );
		self::assertIsArray( $absent );
		self::assertSame( TicketService::STATUS_ABSENT, $absent['status'] );
		return $absent;
	}

	/**
	 * Return a ticket to the queue, expecting it to work.
	 *
	 * @param int $ticket The ticket.
	 * @param int $desk   The desk.
	 * @return array<string, mixed>
	 */
	private function giveBack( int $ticket, int $desk = 0 ): array {
		$back = TicketService::returnToQueue( $ticket, $desk ? $desk : $this->desk, self::OPERATOR, $this->tick() );
		self::assertIsArray( $back, $back instanceof WP_Error ? $back->get_error_code() : '' );
		return $back;
	}

	/**
	 * The error code of a refused return.
	 *
	 * @param int $ticket The ticket.
	 * @param int $desk   The desk.
	 * @param int $at     The moment.
	 */
	private function refusal( int $ticket, int $desk = 0, int $at = 0 ): string {
		$result = TicketService::returnToQueue( $ticket, $desk ? $desk : $this->desk, self::OPERATOR, $at ? $at : $this->tick() );
		self::assertInstanceOf( WP_Error::class, $result );
		return $result->get_error_code();
	}

	/**
	 * The codes a desk calls, finishing each, until nothing waits.
	 *
	 * @param int $desk The desk.
	 * @param int $user Who calls.
	 * @return list<string>
	 */
	private function callAll( int $desk = 0, int $user = self::OPERATOR ): array {
		$desk  = $desk ? $desk : $this->desk;
		$codes = array();
		for ( $i = 0; $i < 20; $i++ ) {
			$ticket = TicketService::callNext( $desk, $user, $this->tick() );
			if ( null === $ticket ) {
				return $codes;
			}
			self::assertIsArray( $ticket );
			$codes[] = $ticket['code'];
			self::assertIsArray( TicketService::finish( (int) $ticket['id'], $desk, $this->tick() ) );
		}
		self::fail( 'The queue never emptied.' );
	}

	/**
	 * Change the Returned block of the general order.
	 *
	 * @param array<string, mixed> $settings The block's settings to change.
	 */
	private function returned( array $settings ): void {
		$order = CallOrder::general();
		foreach ( $order['blocks'] as $i => $block ) {
			if ( CallOrder::RETURNED === $block['id'] ) {
				$order['blocks'][ $i ] = $settings + $block;
			}
		}
		CallOrder::saveGeneral( $order );
	}

	/**
	 * Set where a returned ticket enters the queue.
	 *
	 * @param string $position The position.
	 * @param int    $nth      The place for `nth`.
	 */
	private function enters( string $position, int $nth = 3 ): void {
		$this->returned(
			array(
				'position' => $position,
				'nth'      => $nth,
			)
		);
	}

	public function test_a_returned_ticket_enters_where_its_queue_says(): void {
		$cases = array(
			array( CallOrder::RETURN_FIRST, 3, array( 'A001', 'A002', 'A003', 'A004' ) ),
			array( CallOrder::RETURN_SECOND, 3, array( 'A002', 'A001', 'A003', 'A004' ) ),
			array( CallOrder::RETURN_NTH, 3, array( 'A002', 'A003', 'A001', 'A004' ) ),
			array( CallOrder::RETURN_END, 3, array( 'A002', 'A003', 'A004', 'A001' ) ),
		);
		foreach ( $cases as $case ) {
			global $wpdb;
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', Schema::table( Schema::TICKETS ) ) );
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', Schema::table( Schema::SEQUENCES ) ) );
			$this->enters( $case[0], $case[1] );
			$this->issue( 'Ana Souza', 'Bia Lima', 'Caio Reis', 'Davi Melo' );
			$absent = $this->callAbsent();
			$back   = $this->giveBack( (int) $absent['id'] );

			self::assertSame( TicketService::STATUS_ISSUED, $back['status'] );
			self::assertSame( 1, $back['returns'] );
			self::assertSame( 1, $back['absences'] );
			self::assertSame( $this->queue, $back['queue_id'], 'It goes back to the queue it was in.' );
			self::assertSame( $case[2], $this->callAll(), $case[0] );
		}
	}

	public function test_returned_tickets_due_at_the_same_point_go_in_the_order_they_returned(): void {
		$this->enters( CallOrder::RETURN_FIRST );
		$this->returned( array( 'max_returns' => 2 ) );
		$this->issue( 'Ana Souza', 'Bia Lima', 'Caio Reis' );
		$first  = $this->callAbsent();
		$second = $this->callAbsent();

		$this->giveBack( (int) $second['id'] );
		$this->giveBack( (int) $first['id'] );

		self::assertSame( array( 'A002', 'A001', 'A003' ), $this->callAll(), 'The first returned is the first served.' );
	}

	public function test_only_the_desk_that_marked_it_absent_calls_it_unless_that_desk_is_closed(): void {
		$this->enters( CallOrder::RETURN_FIRST );
		$this->returned( array( 'caller' => CallOrder::CALLER_DESK ) );
		$other = $this->openDesk( 'Desk 2', 2 );
		$this->issue( 'Ana Souza', 'Bia Lima', 'Caio Reis' );
		$absent = $this->callAbsent();
		$this->giveBack( (int) $absent['id'] );

		$called = TicketService::callNext( $other, 2, $this->tick() );
		self::assertIsArray( $called );
		self::assertSame( 'A002', $called['code'], 'Another desk skips a ticket kept for its desk.' );
		TicketService::finish( (int) $called['id'], $other, $this->tick() );

		self::assertTrue( Desks::update( $this->desk, array( 'is_open' => false ) ) );
		$called = TicketService::callNext( $other, 2, $this->tick() );
		self::assertIsArray( $called );
		self::assertSame( 'A001', $called['code'], 'With that desk closed, any desk may call it.' );
	}

	public function test_the_desk_that_marked_it_absent_calls_it_first(): void {
		$this->enters( CallOrder::RETURN_FIRST );
		$this->returned( array( 'caller' => CallOrder::CALLER_DESK ) );
		$this->openDesk( 'Desk 2', 2 );
		$this->issue( 'Ana Souza', 'Bia Lima' );
		$absent = $this->callAbsent();
		$this->giveBack( (int) $absent['id'] );

		self::assertSame( array( 'A001', 'A002' ), $this->callAll() );
	}

	public function test_a_returned_ticket_is_not_stranded_when_nothing_else_waits(): void {
		$this->enters( CallOrder::RETURN_NTH, 6 );
		$this->issue( 'Ana Souza' );
		$absent = $this->callAbsent();
		$this->giveBack( (int) $absent['id'] );

		self::assertSame( array( 'A001' ), $this->callAll(), 'With nothing else for the desk, the returned ticket is offered before it is due.' );
	}

	public function test_a_ticket_returns_as_many_times_as_the_location_allows(): void {
		$this->issue( 'Ana Souza' );
		$absent = $this->callAbsent();
		$this->giveBack( (int) $absent['id'] );
		$again = $this->callAbsent();

		self::assertSame( 2, $again['absences'] );
		self::assertSame( 1, $again['returns'] );
		self::assertSame( 'waitcast_return_limit', $this->refusal( (int) $again['id'] ) );

		$this->returned( array( 'max_returns' => 2 ) );
		self::assertSame( 2, $this->giveBack( (int) $again['id'] )['returns'] );
	}

	public function test_marking_absent_is_refused_where_the_location_keeps_it_off(): void {
		$this->issue( 'Ana Souza' );
		$ticket = TicketService::callNext( $this->desk, self::OPERATOR, $this->tick() );
		self::assertIsArray( $ticket );
		self::assertTrue( Locations::update( $this->location, array( 'absent_marking' => false ) ) );

		$refused = TicketService::absent( (int) $ticket['id'], $this->desk, $this->tick() );
		self::assertInstanceOf( WP_Error::class, $refused, 'A console drawn before the setting changed cannot mark absent.' );
		self::assertSame( 'waitcast_absent_off', $refused->get_error_code() );
		self::assertSame( TicketService::STATUS_CALLED, Tickets::find( (int) $ticket['id'] )['status'] ?? null, 'The ticket is still being served.' );

		self::assertTrue( Locations::update( $this->location, array( 'absent_marking' => true ) ) );
		$absent = TicketService::absent( (int) $ticket['id'], $this->desk, $this->tick() );
		self::assertIsArray( $absent, 'Where the location allows it, the same ticket is marked absent.' );
		self::assertSame( TicketService::STATUS_ABSENT, $absent['status'] );
	}

	public function test_a_return_after_the_window_is_refused(): void {
		$this->returned( array( 'window' => 10 ) );
		$this->issue( 'Ana Souza' );
		$absent = $this->callAbsent();

		self::assertSame( 'waitcast_return_late', $this->refusal( (int) $absent['id'], 0, (int) $absent['absent_at'] + 11 * MINUTE_IN_SECONDS ) );
		$back = TicketService::returnToQueue( (int) $absent['id'], $this->desk, self::OPERATOR, (int) $absent['absent_at'] + 10 * MINUTE_IN_SECONDS );
		self::assertIsArray( $back, 'Within the window it returns.' );
	}

	public function test_a_closed_location_another_day_and_see_mode_refuse_the_return(): void {
		$this->issue( 'Ana Souza' );
		$absent = $this->callAbsent();

		self::assertSame( 'waitcast_not_absent', $this->refusal( (int) $absent['id'], 0, self::NOW + DAY_IN_SECONDS ), 'Only a ticket of today returns.' );

		$closure = Closures::insert( array( 'location_id' => $this->location, 'day' => '2026-12-07' ) );
		self::assertIsInt( $closure );
		self::assertSame( 'waitcast_return_closed', $this->refusal( (int) $absent['id'] ) );
		Closures::delete( $closure );

		$this->returned( array( 'enabled' => false ) );
		self::assertSame( 'waitcast_return_off', $this->refusal( (int) $absent['id'] ), 'Without the Returned block the ticket is listed but never returns.' );
		$this->returned( array( 'enabled' => true ) );
		self::assertTrue( Locations::update( $this->location, array( 'absent_marking' => false ) ) );
		self::assertSame( 'waitcast_return_off', $this->refusal( (int) $absent['id'] ), 'Nor where operators may not mark absent.' );

		self::assertTrue( Locations::update( $this->location, array( 'absent_marking' => true ) ) );
		self::assertSame( 'waitcast_not_found', $this->refusal( 999999 ) );
		$this->giveBack( (int) $absent['id'] );
		self::assertSame( 'waitcast_not_absent', $this->refusal( (int) $absent['id'] ), 'A ticket back in the queue is not absent.' );
	}

	public function test_a_desk_that_does_not_serve_the_ticket_or_is_not_held_cannot_return_it(): void {
		$this->issue( 'Ana Souza' );
		$absent = $this->callAbsent();
		$other  = (int) Services::insert( array( 'location_id' => $this->location, 'queue_id' => $this->queue, 'name' => 'Records', 'prefix_general' => 'R' ) );
		$narrow = (int) Desks::insert(
			array(
				'location_id' => $this->location,
				'label'       => 'Records desk',
				'is_open'     => true,
				'opened_by'   => self::OPERATOR,
			)
		);
		$modes = array();
		foreach ( Services::where( array( 'location_id' => $this->location ) ) as $row ) {
			$modes[ (int) $row['id'] ] = $other === (int) $row['id'] ? Desks::MODE_ALL : Desks::MODE_NONE;
		}
		self::assertTrue( Desks::setModes( $narrow, $modes ) );
		self::assertSame( 'waitcast_return_desk', $this->refusal( (int) $absent['id'], $narrow ) );

		$someone = $this->openDesk( 'Desk 3', 9 );
		self::assertSame( 'waitcast_desk_closed', $this->refusal( (int) $absent['id'], $someone ), 'A desk another operator holds is not this operator\'s.' );
	}

	public function test_the_follow_page_shows_the_wait_again_and_says_the_ticket_went_back(): void {
		$this->enters( CallOrder::RETURN_NTH, 3 );
		$this->issue( 'Ana Souza', 'Bia Lima', 'Caio Reis', 'Davi Melo' );
		$absent = $this->callAbsent();
		$view   = View::of( (array) Tickets::find( (int) $absent['id'] ), $this->clock );
		self::assertFalse( $view['returned'] );

		$back = $this->giveBack( (int) $absent['id'] );
		$view = View::of( $back, $this->clock );
		self::assertSame( View::STATE_WAITING, $view['status'] );
		self::assertTrue( $view['returned'] );
		self::assertSame( 2, $view['ahead'], 'Two tickets before it.' );

		$called = TicketService::callNext( $this->desk, self::OPERATOR, $this->tick() );
		self::assertIsArray( $called );
		self::assertSame( 1, View::of( (array) Tickets::find( (int) $absent['id'] ), $this->clock )['ahead'] );
	}

	public function test_a_ticket_tied_to_an_account_is_told_it_is_back_without_a_name(): void {
		$user   = self::factory()->user->create();
		$result = TicketService::issue( $this->service, TicketService::TYPE_GENERAL, 'Maria Silva', TicketService::SOURCE_BOOKING, array( 'user_id' => $user ), $this->tick() );
		self::assertIsArray( $result );
		$absent     = $this->callAbsent();
		$this->sent = array();

		$this->giveBack( (int) $absent['id'] );

		$sent = array_values( array_filter( $this->sent, static fn( array $one ): bool => Reinforcement::KIND_RETURNED === $one['kind'] ) );
		self::assertCount( 1, $sent );
		self::assertSame( $user, $sent[0]['users'] );
		self::assertSame( 'Ticket A001 is back in the queue', $sent[0]['message']['title'] );
		self::assertSame( 30 * MINUTE_IN_SECONDS, $sent[0]['message']['ttl'] );
		self::assertStringNotContainsString( 'Maria', wp_json_encode( $sent[0]['message'] ) );

		Reinforcement::register();
		$types = apply_filters( 'site_pwa_push_types', array() );
		self::assertSame( 'Your ticket is back in the queue', $types[ Reinforcement::KIND_RETURNED ]['label'] );
	}

	public function test_a_walk_in_ticket_returned_gets_no_notice(): void {
		$this->issue( 'Ana Souza' );
		$absent     = $this->callAbsent();
		$this->sent = array();
		$this->giveBack( (int) $absent['id'] );
		self::assertSame( array(), $this->sent );
	}

	public function test_the_reports_keep_the_absence_and_count_the_return(): void {
		$this->enters( CallOrder::RETURN_FIRST );
		$this->issue( 'Ana Souza', 'Bia Lima' );
		$absent = $this->callAbsent();
		$this->giveBack( (int) $absent['id'] );
		self::assertSame( array( 'A001', 'A002' ), $this->callAll() );
		self::assertSame( 1, TicketFigures::dayFigures( $this->location, '2026-12-07' )['absent'], 'Today\'s figures keep the absence.' );

		DailyJob::run( self::NOW + DAY_IN_SECONDS );

		global $wpdb;
		$daily = $wpdb->get_row( $wpdb->prepare( 'SELECT served, absent, returned FROM %i WHERE day = %s', Schema::table( Schema::DAILY_STATS ), '2026-12-07' ), ARRAY_A );
		self::assertSame(
			array(
				'served'   => '2',
				'absent'   => '1',
				'returned' => '1',
			),
			$daily,
			'Served later, the ticket still counts as absent once.'
		);
		$hourly = $wpdb->get_row( $wpdb->prepare( 'SELECT SUM(absent) AS absent, SUM(returned) AS returned FROM %i WHERE day = %s', Schema::table( Schema::HOURLY_STATS ), '2026-12-07' ), ARRAY_A );
		self::assertSame(
			array(
				'absent'   => '1',
				'returned' => '1',
			),
			$hourly
		);
	}

	public function test_the_schema_moved(): void {
		global $wpdb;
		self::assertGreaterThanOrEqual( 30, Schema::REVISION );
		$columns = $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', Schema::table( Schema::TICKETS ) ) );
		foreach ( array( 'absences', 'returns', 'absent_at', 'absent_desk', 'returned_at', 'return_behind' ) as $column ) {
			self::assertContains( $column, $columns );
		}
		self::assertNotContains( 'return_calls', $columns, 'A return counts positions, not calls (#365).' );
		self::assertNotContains( 'call_block', $columns, 'One rule, one counter per queue.' );
		$block = CallOrder::returned( $this->location );
		self::assertNotNull( $block );
		self::assertSame( 1, $block['max_returns'] ?? null );
		self::assertSame( 0, $block['window'] ?? null );
		self::assertSame( CallOrder::CALLER_ANY, $block['caller'] ?? null );
		self::assertSame( CallOrder::RETURN_SECOND, $block['position'] ?? null );
		self::assertTrue( Locations::find( (int) Locations::insert( array( 'name' => 'Annex' ) ) )['absent_marking'] ?? null, 'On by default, as Absent always was.' );
	}
}
