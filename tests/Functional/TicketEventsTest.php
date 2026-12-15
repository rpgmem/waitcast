<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Model\Desks;
use WaitCast\Model\Locations;
use WaitCast\Model\Queues;
use WaitCast\Model\Services;
use WaitCast\Queue\CallOrder;
use WaitCast\Queue\TicketEvents;
use WaitCast\Queue\Tickets;
use WaitCast\Queue\TicketService;
use WP_Error;
use WP_UnitTestCase;

/**
 * `waitcast_ticket_changed` fires once per move that happened, never for
 * a refused one, and never with the name or the token (#487).
 *
 * @covers \WaitCast\Queue\TicketEvents
 * @covers \WaitCast\Queue\TicketService
 * @covers \WaitCast\Queue\DayClose
 */
final class TicketEventsTest extends WP_UnitTestCase {

	use ChangesCallOrder;
	use HearsTicketEvents;

	/**
	 * Monday 2026-12-07, 10:00 UTC, the site's timezone in the tests.
	 */
	private const NOW = 1796637600;

	private const OPERATOR = 1;

	private int $location;
	private int $service;
	private int $other;
	private int $desk;

	public function set_up(): void {
		parent::set_up();
		delete_option( CallOrder::OPTION );
		$this->location = (int) Locations::insert(
			array(
				'name'           => 'Reception',
				'absent_marking' => true,
			)
		);
		$queue          = (int) Queues::insert( array( 'location_id' => $this->location, 'name' => 'Main' ) );
		$this->service  = (int) Services::insert( array( 'location_id' => $this->location, 'queue_id' => $queue, 'name' => 'Enrolment' ) );
		$this->other    = (int) Services::insert( array( 'location_id' => $this->location, 'queue_id' => $queue, 'name' => 'Records', 'prefix_general' => 'B' ) );
		$desk           = Desks::insert(
			array(
				'location_id' => $this->location,
				'label'       => 'Desk 1',
				'is_open'     => true,
				'opened_by'   => self::OPERATOR,
			)
		);
		self::assertIsInt( $desk );
		$this->desk = $desk;
		$this->listen();
	}

	/**
	 * A ticket issued at a moment, by id.
	 *
	 * @param string $name   The name.
	 * @param int    $offset Seconds after NOW.
	 */
	private function issue( string $name, int $offset = 0 ): int {
		$result = TicketService::issue( $this->service, TicketService::TYPE_GENERAL, $name, TicketService::SOURCE_ISSUER, array(), self::NOW + $offset );
		self::assertIsArray( $result, $result instanceof WP_Error ? $result->get_error_message() : '' );
		return $result['ticket']['id'];
	}

	/**
	 * Call the next ticket at the desk.
	 *
	 * @param int $offset Seconds after NOW.
	 */
	private function call( int $offset ): int {
		$ticket = TicketService::callNext( $this->desk, self::OPERATOR, self::NOW + $offset );
		self::assertIsArray( $ticket );
		return $ticket['id'];
	}

	public function test_every_move_of_a_ticket_fires_once_with_what_happened_and_the_status_it_left(): void {
		$this->block( 'returned', array( 'enabled' => true ) );
		$first  = $this->issue( 'Ana Silva' );
		$second = $this->issue( 'Bruno Costa', 1 );

		self::assertSame( $first, $this->call( 10 ) );
		self::assertIsArray( TicketService::recall( $first, $this->desk, self::NOW + 30 ) );
		self::assertIsArray( TicketService::absent( $first, $this->desk, self::NOW + 40 ) );
		self::assertIsArray( TicketService::returnToQueue( $first, $this->desk, self::OPERATOR, self::NOW + 50 ) );
		self::assertSame( $second, $this->call( 60 ) );
		self::assertIsArray( TicketService::forward( $second, $this->desk, $this->other ) );
		self::assertSame( $second, $this->call( 70 ), 'A forwarded ticket is the next one called.' );
		self::assertIsArray( TicketService::finish( $second, $this->desk, self::NOW + 80 ) );

		self::assertSame(
			array(
				'A001 issue',
				'A002 issue',
				'A001 call issued',
				'A001 recall called',
				'A001 absent called',
				'A001 return absent',
				'A002 call issued',
				'A002 forward called',
				'A002 call issued',
				'A002 finish called',
			),
			$this->heardLines()
		);
		$last = end( $this->heard );
		self::assertSame( TicketService::STATUS_FINISHED, $last['ticket']['status'], 'The row is the ticket as it is after the move.' );
		self::assertSame( self::NOW + 80, $last['ticket']['finished_at'] );
		self::assertSame( $this->desk, $last['ticket']['desk_id'] );
	}

	public function test_no_listener_sees_the_name_its_hash_or_the_token(): void {
		$this->issue( 'Ana Silva' );
		$this->call( 10 );

		self::assertCount( 2, $this->heard );
		foreach ( $this->heard as $event ) {
			foreach ( TicketEvents::PRIVATE_COLUMNS as $column ) {
				self::assertArrayNotHasKey( $column, $event['ticket'] );
			}
			self::assertStringNotContainsString( 'Ana', (string) wp_json_encode( $event['ticket'] ) );
			self::assertArrayHasKey( 'code', $event['ticket'] );
			self::assertArrayHasKey( 'service_id', $event['ticket'] );
		}
	}

	public function test_a_refused_or_lost_move_fires_nothing(): void {
		$ticket = $this->issue( 'Ana Silva' );
		$this->call( 10 );
		$this->heard = array();

		self::assertInstanceOf( WP_Error::class, TicketService::recall( $ticket, $this->desk, self::NOW + 11 ), 'Too soon after the call.' );
		self::assertIsArray( TicketService::finish( $ticket, $this->desk, self::NOW + 20 ) );
		self::assertInstanceOf( WP_Error::class, TicketService::finish( $ticket, $this->desk, self::NOW + 21 ), 'Already finished.' );
		self::assertInstanceOf( WP_Error::class, TicketService::absent( $ticket, $this->desk, self::NOW + 22 ) );
		self::assertInstanceOf( WP_Error::class, TicketService::forward( $ticket, $this->desk, $this->other ) );
		self::assertInstanceOf( WP_Error::class, TicketService::issue( $this->service, TicketService::TYPE_GENERAL, '', TicketService::SOURCE_ISSUER, array(), self::NOW + 30 ) );

		self::assertSame( array( 'A001 finish called' ), $this->heardLines() );
	}

	public function test_a_day_close_that_loses_its_ticket_to_a_desk_fires_nothing(): void {
		$ticket = $this->issue( 'Ana Silva' );
		$this->call( 10 );
		$this->heard = array();

		// The close read the ticket as waiting, and a desk called it first.
		$leave = new \ReflectionMethod( \WaitCast\Queue\DayClose::class, 'leaveUnattended' );
		$leave->invoke( null, $ticket );

		self::assertSame( array(), $this->heard );
		self::assertSame( TicketService::STATUS_CALLED, Tickets::find( $ticket )['status'] ?? null );
	}

	public function test_without_a_listener_nothing_is_read_for_it(): void {
		remove_all_actions( TicketEvents::ACTION );
		self::assertFalse( TicketEvents::heard() );
		$ticket = $this->issue( 'Ana Silva' );

		global $wpdb;
		$before = $wpdb->num_queries;
		TicketEvents::fire( $ticket, TicketEvents::CALL, TicketService::STATUS_ISSUED );
		self::assertSame( $before, $wpdb->num_queries, 'A ticket id is not read back when nobody listens.' );

		$this->listen();
		TicketEvents::fire( $ticket, TicketEvents::CALL, TicketService::STATUS_ISSUED );
		TicketEvents::fire( 999999, TicketEvents::CALL, TicketService::STATUS_ISSUED );
		self::assertSame( array( 'A001 call issued' ), $this->heardLines(), 'An id is read back, and a missing ticket fires nothing.' );
		self::assertSame( TicketService::STATUS_ISSUED, Tickets::find( $ticket )['status'] ?? null );
	}
}
