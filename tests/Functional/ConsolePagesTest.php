<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Console\State;
use WaitCast\Model\Desks;
use WaitCast\Model\Locations;
use WaitCast\Model\Queues;
use WaitCast\Model\Services;
use WaitCast\Queue\CallOrder;
use WaitCast\Queue\TicketService;
use WaitCast\Rest\DevicesController;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * The console's Next and Absent lists in pages (#534): the page asked for,
 * the last one past the end, the total on each, and every action keeping
 * the page the operator was on.
 *
 * @covers \WaitCast\Console\State
 * @covers \WaitCast\Rest\ConsoleController
 * @covers \WaitCast\Queue\Tickets
 * @covers \WaitCast\Queue\CallSequence
 * @covers \WaitCast\Queue\AbsentTickets
 * @covers \WaitCast\Queue\TicketFigures
 */
final class ConsolePagesTest extends WP_UnitTestCase {

	private int $location;
	private int $service;
	private int $desk;

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		do_action( 'rest_api_init', rest_get_server() );
		delete_option( CallOrder::OPTION );
		$this->location = (int) Locations::insert(
			array(
				'name'           => 'Reception',
				'absent_marking' => true,
			)
		);
		$queue          = (int) Queues::insert( array( 'location_id' => $this->location, 'name' => 'Main' ) );
		$this->service  = (int) Services::insert( array( 'location_id' => $this->location, 'queue_id' => $queue, 'name' => 'Enrolment' ) );
		$this->desk     = (int) Desks::insert( array( 'location_id' => $this->location, 'label' => 'Desk 1' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::OPERATOR ) ) );
	}

	/**
	 * The console's state, from a GET or an action.
	 *
	 * @param string               $method Method.
	 * @param string               $route  Route under `/console`.
	 * @param array<string, mixed> $params Parameters.
	 * @return array<string, mixed>
	 */
	private function state( string $method, string $route, array $params = array() ): array {
		$request = new WP_REST_Request( $method, '/' . DevicesController::NAMESPACE . '/console' . $route );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}
		$response = rest_get_server()->dispatch( $request );
		self::assertLessThan( 300, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		return $response->get_data();
	}

	/**
	 * Issue tickets in the service.
	 *
	 * @param int $count How many.
	 */
	private function issue( int $count ): void {
		for ( $i = 1; $i <= $count; $i++ ) {
			self::assertIsArray( TicketService::issue( $this->service, TicketService::TYPE_GENERAL, 'P' . $i . ' Silva', TicketService::SOURCE_ISSUER ) );
		}
	}

	public function test_the_next_list_shows_the_page_asked_for_and_the_last_past_the_end(): void {
		$this->issue( 25 );
		$first = $this->state( 'POST', '/desk', array( 'desk' => $this->desk ) );
		self::assertSame( array( 'A001', 'A002', 'A003', 'A004', 'A005', 'A006', 'A007', 'A008', 'A009', 'A010' ), array_column( $first['queue'], 'code' ), 'The first page, in call order.' );
		self::assertSame(
			array(
				'page'  => 1,
				'total' => 25,
				'size'  => State::PAGE_SIZE,
			),
			$first['queue_page']
		);

		$second = $this->state( 'GET', '', array( 'next_page' => 2 ) );
		self::assertSame( array( 'A011', 'A012', 'A013', 'A014', 'A015', 'A016', 'A017', 'A018', 'A019', 'A020' ), array_column( $second['queue'], 'code' ) );
		self::assertStringStartsWith( 'P11 ', $second['queue'][0]['name'], 'A page carries its own names.' );
		self::assertSame( 2, $second['queue_page']['page'] );

		$past = $this->state( 'GET', '', array( 'next_page' => 9 ) );
		self::assertSame( 3, $past['queue_page']['page'], 'A page past the end is the last.' );
		self::assertSame( array( 'A021', 'A022', 'A023', 'A024', 'A025' ), array_column( $past['queue'], 'code' ) );
		self::assertSame( 'A001', $past['next']['code'], 'Call still takes the first ticket, whatever the page.' );
	}

	public function test_an_action_keeps_the_page_the_operator_is_on(): void {
		$this->issue( 25 );
		$this->state( 'POST', '/desk', array( 'desk' => $this->desk ) );
		$after = $this->state( 'POST', '/call', array( 'next_page' => 2 ) );
		self::assertSame( 'A001', $after['serving']['code'] );
		self::assertSame( 2, $after['queue_page']['page'] );
		self::assertSame( 24, $after['queue_page']['total'] );
		self::assertSame( 'A012', $after['queue'][0]['code'], 'The second page moved up by the ticket called.' );
	}

	public function test_the_absent_list_shows_a_page_and_counts_the_absent_ones(): void {
		$this->issue( 13 );
		$this->state( 'POST', '/desk', array( 'desk' => $this->desk ) );
		for ( $i = 0; $i < 13; $i++ ) {
			$ticket = (int) $this->state( 'POST', '/call' )['serving']['id'];
			$this->state( 'POST', '/absent', array( 'ticket' => $ticket ) );
		}
		$first = $this->state( 'GET', '' );
		self::assertCount( State::PAGE_SIZE, $first['absent']['list'] );
		self::assertSame( 'A013', $first['absent']['list'][0]['code'], 'The latest first.' );
		self::assertSame(
			array(
				'page'  => 1,
				'total' => 13,
				'size'  => State::PAGE_SIZE,
			),
			$first['absent']['page']
		);
		self::assertSame( 13, $first['absent']['absent'], 'The tab counts every absent ticket, not only the page.' );

		$second = $this->state( 'GET', '', array( 'absent_page' => 2 ) );
		self::assertSame( array( 'A003', 'A002', 'A001' ), array_column( $second['absent']['list'], 'code' ) );
		self::assertSame( 2, $second['absent']['page']['page'] );

		$past = $this->state( 'GET', '', array( 'absent_page' => 5 ) );
		self::assertSame( 2, $past['absent']['page']['page'], 'A page past the end is the last.' );
		self::assertSame( array( 'A003', 'A002', 'A001' ), array_column( $past['absent']['list'], 'code' ) );

		$back = $this->state( 'POST', '/return', array( 'ticket' => (int) $first['absent']['list'][0]['id'] ) );
		self::assertSame( 13, $back['absent']['page']['total'], 'A returned ticket stays on the list.' );
		self::assertSame( 12, $back['absent']['absent'], 'It no longer counts as absent.' );
	}

	public function test_a_returned_ticket_kept_for_another_desk_is_not_counted_in_the_next_list(): void {
		$order = CallOrder::general();
		foreach ( $order['blocks'] as $i => $block ) {
			if ( CallOrder::RETURNED === $block['id'] ) {
				$order['blocks'][ $i ] = array( 'caller' => CallOrder::CALLER_DESK ) + $block;
			}
		}
		CallOrder::saveGeneral( $order );
		$other = (int) Desks::insert(
			array(
				'location_id' => $this->location,
				'label'       => 'Desk 2',
				'is_open'     => true,
				'opened_by'   => 2,
			)
		);
		$this->issue( 11 );
		$called = TicketService::callNext( $other, 2 );
		self::assertIsArray( $called );
		self::assertIsArray( TicketService::absent( (int) $called['id'], $other ) );
		self::assertIsArray( TicketService::returnToQueue( (int) $called['id'], $other, 2 ) );

		$state = $this->state( 'POST', '/desk', array( 'desk' => $this->desk, 'next_page' => 2 ) );
		self::assertSame( 11, $state['waiting']['total'], 'The returned ticket counts as waiting.' );
		self::assertSame( 10, $state['queue_page']['total'], 'Desk 2 keeps it, so this desk\'s list does not count it (#536).' );
		self::assertSame( 1, $state['queue_page']['page'], 'One page, not an empty second one.' );
		self::assertCount( State::PAGE_SIZE, $state['queue'] );
		self::assertNotContains( 'A001', array_column( $state['queue'], 'code' ) );

		Desks::update( $other, array( 'is_open' => 0 ) );
		$closed = $this->state( 'POST', '/desk', array( 'desk' => $this->desk, 'next_page' => 2 ) );
		self::assertSame( 11, $closed['queue_page']['total'], 'With Desk 2 closed the ticket is this desk\'s to call.' );
		self::assertSame( 2, $closed['queue_page']['page'] );
		self::assertCount( 1, $closed['queue'] );
	}

	public function test_a_narrowed_desk_counts_only_what_it_may_call(): void {
		self::assertTrue( Desks::setModes( $this->desk, array( $this->service => Desks::MODE_PRIORITY ) ) );
		$this->issue( 12 );
		for ( $i = 1; $i <= 3; $i++ ) {
			self::assertIsArray( TicketService::issue( $this->service, TicketService::TYPE_PRIORITY, 'Q' . $i . ' Souza', TicketService::SOURCE_ISSUER ) );
		}

		$state = $this->state( 'POST', '/desk', array( 'desk' => $this->desk ) );
		self::assertSame( 3, $state['queue_page']['total'], 'A priority desk does not count the general tickets.' );
		self::assertCount( 3, $state['queue'] );
	}

	public function test_a_page_below_one_is_refused(): void {
		$request = new WP_REST_Request( 'GET', '/' . DevicesController::NAMESPACE . '/console' );
		$request->set_param( 'next_page', 0 );
		self::assertSame( 400, rest_get_server()->dispatch( $request )->get_status() );
	}

	public function test_without_absent_marking_the_list_is_off_and_empty(): void {
		self::assertTrue( Locations::update( $this->location, array( 'absent_marking' => false ) ) );
		$this->issue( 1 );
		$state = $this->state( 'POST', '/desk', array( 'desk' => $this->desk ) );
		self::assertSame( State::ABSENT_OFF, $state['absent']['mode'] );
		self::assertSame( 0, $state['absent']['page']['total'] );
		self::assertSame( 0, $state['absent']['absent'] );
	}
}
