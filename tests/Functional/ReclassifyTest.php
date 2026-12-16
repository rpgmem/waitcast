<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Console\Shift;
use WaitCast\Console\State;
use WaitCast\Follow\View;
use WaitCast\Model\Desks;
use WaitCast\Model\Locations;
use WaitCast\Model\Queues;
use WaitCast\Model\Services;
use WaitCast\Queue\CallOrder;
use WaitCast\Queue\TicketEvents;
use WaitCast\Queue\Tickets;
use WaitCast\Queue\TicketService;
use WaitCast\Rest\DevicesController;
use WaitCast\Rest\FollowController;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * Reclassifying the ticket being served (#514): it goes back to the queue
 * with another kind, keeping its code and the time it was issued.
 *
 * @covers \WaitCast\Queue\TicketService
 * @covers \WaitCast\Console\State
 * @covers \WaitCast\Rest\ConsoleController
 * @covers \WaitCast\Follow\View
 */
final class ReclassifyTest extends WP_UnitTestCase {

	use ChangesCallOrder;
	use HearsTicketEvents;

	/**
	 * Monday 2026-12-07, 10:00 UTC, the site's timezone in the tests.
	 */
	private const NOW = 1796637600;

	private int $location;
	private int $service;
	private int $desk;

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		do_action( 'rest_api_init', rest_get_server() );
		$this->location = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$queue          = (int) Queues::insert( array( 'location_id' => $this->location, 'name' => 'Main' ) );
		$this->service  = (int) Services::insert( array( 'location_id' => $this->location, 'queue_id' => $queue, 'name' => 'Enrolment' ) );
		$this->desk     = (int) Desks::insert( array( 'location_id' => $this->location, 'label' => 'Desk 1', 'is_open' => true ) );
		remove_all_actions( TicketEvents::ACTION );
	}

	/**
	 * A ticket issued at a moment after NOW.
	 *
	 * @param string               $type   The type.
	 * @param int                  $offset Seconds after NOW.
	 * @param array<string, mixed> $extra  The extra columns `issue()` takes.
	 * @param string               $source The source.
	 * @return array<string, mixed>
	 */
	private function issued( string $type = TicketService::TYPE_GENERAL, int $offset = 0, array $extra = array(), string $source = TicketService::SOURCE_ISSUER ): array {
		$result = TicketService::issue( $this->service, $type, 'Person ' . $offset, $source, $extra, self::NOW + $offset );
		self::assertIsArray( $result, $result instanceof WP_Error ? $result->get_error_message() : '' );
		return $result['ticket'];
	}

	/**
	 * Call the next ticket at the desk.
	 *
	 * @param int $offset Seconds after NOW.
	 * @return array<string, mixed>
	 */
	private function call( int $offset ): array {
		$ticket = TicketService::callNext( $this->desk, 1, self::NOW + $offset );
		self::assertIsArray( $ticket );
		return $ticket;
	}

	/**
	 * The error code of a result.
	 *
	 * @param mixed $result A result.
	 */
	private function code( mixed $result ): string {
		self::assertInstanceOf( WP_Error::class, $result );
		return (string) $result->get_error_code();
	}

	/**
	 * The codes the desk calls, in order, until nothing waits.
	 *
	 * @param int $from Seconds after NOW of the first call.
	 * @return list<string>
	 */
	private function callAll( int $from ): array {
		$codes = array();
		for ( $i = 0; $i < 20; $i++ ) {
			$ticket = TicketService::callNext( $this->desk, 1, self::NOW + $from + $i );
			if ( null === $ticket ) {
				return $codes;
			}
			self::assertIsArray( $ticket );
			$codes[] = $ticket['code'];
			self::assertIsArray( TicketService::finish( $ticket['id'], $this->desk, self::NOW + $from + $i ) );
		}
		self::fail( 'The queue never emptied.' );
	}

	public function test_a_priority_ticket_goes_back_as_general_with_its_code_and_issue_time(): void {
		$early    = $this->issued( TicketService::TYPE_GENERAL, 0 );
		$priority = $this->issued( TicketService::TYPE_PRIORITY, 10, array( 'tier' => 't1' ) );
		$later    = $this->issued( TicketService::TYPE_GENERAL, 20 );
		$this->listen();

		self::assertSame( $priority['id'], $this->call( 30 )['id'] );
		$this->heard = array();
		$moved       = TicketService::reclassify( $priority['id'], $this->desk, TicketService::TYPE_GENERAL, '' );

		self::assertIsArray( $moved );
		self::assertSame( TicketService::STATUS_ISSUED, $moved['status'] );
		self::assertSame( TicketService::TYPE_GENERAL, $moved['type'] );
		self::assertSame( '', $moved['tier'] );
		self::assertTrue( $moved['reclassified'] );
		self::assertSame( $priority['code'], $moved['code'], 'The person keeps the number they hold.' );
		self::assertSame( self::NOW + 10, $moved['issued_at'] );
		self::assertNull( $moved['desk_id'] );
		self::assertNull( $moved['called_at'] );
		self::assertSame( array( $priority['code'] . ' reclassified called' ), $this->heardLines() );
		self::assertSame( TicketEvents::RECLASSIFY, $this->heard[0]['action'] );

		self::assertSame( array( $early['code'], $priority['code'], $later['code'] ), $this->callAll( 40 ), 'Between the two general tickets, by the time it was issued.' );
	}

	public function test_a_general_ticket_goes_back_at_a_level_and_is_called_by_that_level(): void {
		$first  = $this->issued( TicketService::TYPE_GENERAL, 0 );
		$second = $this->issued( TicketService::TYPE_GENERAL, 10 );
		$level2 = $this->issued( TicketService::TYPE_PRIORITY, 20, array( 'tier' => 't2' ) );

		$this->call( 30 );
		TicketService::finish( $level2['id'], $this->desk, self::NOW + 31 );
		self::assertSame( $first['id'], $this->call( 40 )['id'] );

		self::assertSame( 'waitcast_tier_unknown', $this->code( TicketService::reclassify( $first['id'], $this->desk, TicketService::TYPE_PRIORITY, 'nope' ) ) );
		self::assertSame( 'waitcast_invalid', $this->code( TicketService::reclassify( $first['id'], $this->desk, 'vip', '' ) ) );
		$moved = TicketService::reclassify( $first['id'], $this->desk, TicketService::TYPE_PRIORITY, 't1' );
		self::assertIsArray( $moved );
		self::assertSame( TicketService::TYPE_PRIORITY, $moved['type'] );
		self::assertSame( 't1', $moved['tier'] );

		self::assertSame( array( $first['code'], $second['code'] ), $this->callAll( 50 ), 'Now ahead of every general ticket.' );
	}

	public function test_the_call_it_leaves_does_not_count_in_the_ratio(): void {
		$this->rule( CallOrder::PRIORITY_RATIO, 2 );
		$g1 = $this->issued( TicketService::TYPE_GENERAL, 0 );
		$g2 = $this->issued( TicketService::TYPE_GENERAL, 1 );
		$g3 = $this->issued( TicketService::TYPE_GENERAL, 2 );
		$p1 = $this->issued( TicketService::TYPE_PRIORITY, 3 );

		self::assertSame( $g1['id'], $this->call( 10 )['id'] );
		TicketService::finish( $g1['id'], $this->desk, self::NOW + 11 );
		self::assertSame( $g2['id'], $this->call( 12 )['id'] );
		self::assertIsArray( TicketService::reclassify( $g2['id'], $this->desk, TicketService::TYPE_PRIORITY, 't2' ) );

		// One general call stands, so a second is due before a priority one;
		// counting the call it left would have put G2 first.
		self::assertSame( array( $g3['code'], $g2['code'], $p1['code'] ), $this->callAll( 20 ) );
	}

	public function test_a_ticket_is_reclassified_once_only_while_served_and_never_a_bookings(): void {
		$ticket = $this->issued( TicketService::TYPE_PRIORITY, 0, array( 'tier' => 't1' ) );
		$other  = (int) Desks::insert( array( 'location_id' => $this->location, 'label' => 'Desk 2', 'is_open' => true ) );

		self::assertSame( 'waitcast_not_served', $this->code( TicketService::reclassify( $ticket['id'], $this->desk, TicketService::TYPE_GENERAL, '' ) ), 'Not while it waits.' );
		$this->call( 10 );
		self::assertSame( 'waitcast_not_served', $this->code( TicketService::reclassify( $ticket['id'], $other, TicketService::TYPE_GENERAL, '' ) ), 'Not from another desk.' );
		self::assertSame( 'waitcast_reclassify_same', $this->code( TicketService::reclassify( $ticket['id'], $this->desk, TicketService::TYPE_PRIORITY, 't1' ) ) );
		self::assertIsArray( TicketService::reclassify( $ticket['id'], $this->desk, TicketService::TYPE_PRIORITY, 't2' ), 'Another level is another kind.' );

		$this->call( 20 );
		self::assertSame( 'waitcast_reclassify_again', $this->code( TicketService::reclassify( $ticket['id'], $this->desk, TicketService::TYPE_GENERAL, '' ) ) );
		self::assertNotNull( TicketService::reclassifyRefusal( Tickets::find( $ticket['id'] ) ?? array() ) );
		TicketService::finish( $ticket['id'], $this->desk, self::NOW + 21 );

		$booking = $this->issued( TicketService::TYPE_GENERAL, 30, array(), TicketService::SOURCE_BOOKING );
		$this->call( 40 );
		self::assertSame( 'waitcast_reclassify_booking', $this->code( TicketService::reclassify( $booking['id'], $this->desk, TicketService::TYPE_PRIORITY, 't1' ) ) );
		self::assertSame( TicketService::TYPE_GENERAL, Tickets::find( $booking['id'] )['type'] ?? null );
	}

	public function test_a_general_ticket_cannot_be_reclassified_as_general(): void {
		$ticket = $this->issued();
		$this->call( 10 );
		self::assertSame( 'waitcast_reclassify_same', $this->code( TicketService::reclassify( $ticket['id'], $this->desk, TicketService::TYPE_GENERAL, 't1' ) ), 'A level means nothing to a general ticket.' );
	}

	public function test_a_lost_write_changes_nothing_and_tells_nobody(): void {
		$ticket = $this->issued( TicketService::TYPE_PRIORITY );
		$this->call( 10 );
		$this->listen();
		$lose = static function ( string $sql ): string {
			return str_starts_with( $sql, 'UPDATE' ) ? str_replace( "`status` = 'called'", "`status` = 'nobody'", $sql ) : $sql;
		};
		add_filter( 'query', $lose );
		$result = TicketService::reclassify( $ticket['id'], $this->desk, TicketService::TYPE_GENERAL, '' );
		remove_filter( 'query', $lose );

		self::assertSame( 'waitcast_not_served', $this->code( $result ) );
		self::assertSame( array(), $this->heard );
		self::assertSame( TicketService::TYPE_PRIORITY, Tickets::find( $ticket['id'] )['type'] ?? null );
	}

	/**
	 * A console request as the signed-in user.
	 *
	 * @param string               $route  The route under /console.
	 * @param array<string, mixed> $params The parameters.
	 */
	private function console( string $route, array $params = array() ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/' . DevicesController::NAMESPACE . '/console' . $route );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}
		return rest_get_server()->dispatch( $request );
	}

	public function test_the_console_reclassifies_and_the_queue_and_the_follow_page_say_so(): void {
		$operator = self::factory()->user->create( array( 'role' => Roles::OPERATOR ) );
		wp_set_current_user( $operator );
		self::assertIsArray( Shift::choose( $operator, $this->desk, time() ) );
		$issued = TicketService::issue( $this->service, TicketService::TYPE_PRIORITY, 'Maria Silva', TicketService::SOURCE_ISSUER, array( 'tier' => 't1' ) );
		self::assertIsArray( $issued );
		$booking = TicketService::issue( $this->service, TicketService::TYPE_GENERAL, 'Ana Lima', TicketService::SOURCE_BOOKING );
		self::assertIsArray( $booking );

		$serving = $this->console( '/call' )->get_data()['serving'];
		self::assertSame( $issued['ticket']['id'], $serving['id'] );
		self::assertTrue( $serving['reclassify'] );
		self::assertSame( 't1', $serving['tier'] );
		self::assertFalse( $serving['reclassified'] );

		self::assertSame( 400, $this->console( '/reclassify', array( 'ticket' => $serving['id'], 'type' => 'vip' ) )->get_status() );
		$answer = $this->console( '/reclassify', array( 'ticket' => $serving['id'], 'type' => 'general' ) );
		self::assertSame( 200, $answer->get_status() );
		$state = $answer->get_data();
		self::assertNull( $state['serving'] );
		$queued = array_values( array_filter( $state['queue'], static fn ( array $ticket ): bool => $ticket['id'] === $serving['id'] ) );
		self::assertCount( 1, $queued );
		self::assertTrue( $queued[0]['reclassified'], 'The operator\'s queue marks it.' );
		self::assertFalse( $queued[0]['priority'] );

		$follow = new WP_REST_Request( 'GET', '/' . DevicesController::NAMESPACE . '/follow' );
		$follow->set_header( FollowController::HEADER, $issued['token'] );
		$data = rest_get_server()->dispatch( $follow )->get_data();
		self::assertSame( View::STATE_WAITING, $data['status'] );
		self::assertSame( 'general', $data['reclassified'] );

		$again = State::forUser( $operator, time() );
		self::assertNotNull( $again['next'] );
		$called = $this->console( '/call' )->get_data()['serving'];
		self::assertFalse( $called['reclassify'], 'Once only.' );
		$data = rest_get_server()->dispatch( $follow )->get_data();
		self::assertSame( '', $data['reclassified'], 'The note goes once the ticket is called.' );

		$this->console( '/finish', array( 'ticket' => $called['id'] ) );
		$next = $this->console( '/call' )->get_data()['serving'];
		self::assertSame( $booking['ticket']['id'], $next['id'] );
		self::assertFalse( $next['reclassify'], 'A booking\'s ticket keeps its kind.' );
		self::assertSame( 'waitcast_reclassify_booking', $this->console( '/reclassify', array( 'ticket' => $next['id'], 'type' => 'priority', 'tier' => 't1' ) )->get_data()['code'] ?? '' );
	}

	public function test_the_follow_page_names_the_level_a_ticket_moved_to(): void {
		$operator = self::factory()->user->create( array( 'role' => Roles::OPERATOR ) );
		wp_set_current_user( $operator );
		self::assertIsArray( Shift::choose( $operator, $this->desk, time() ) );
		$issued = TicketService::issue( $this->service, TicketService::TYPE_GENERAL, 'Maria Silva', TicketService::SOURCE_ISSUER );
		self::assertIsArray( $issued );
		$serving = $this->console( '/call' )->get_data()['serving'];

		self::assertSame( 200, $this->console( '/reclassify', array( 'ticket' => $serving['id'], 'type' => 'priority', 'tier' => 't1' ) )->get_status() );

		$follow = new WP_REST_Request( 'GET', '/' . DevicesController::NAMESPACE . '/follow' );
		$follow->set_header( FollowController::HEADER, $issued['token'] );
		self::assertSame( 'Priority 80+', rest_get_server()->dispatch( $follow )->get_data()['reclassified'] );
	}
}
