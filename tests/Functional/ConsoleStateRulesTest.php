<?php
/**
 * The console's state at its edges.
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Console\Shift;
use WaitCast\Console\State;
use WaitCast\Database\Schema;
use WaitCast\Model\Desks;
use WaitCast\Model\Locations;
use WaitCast\Model\OpeningHours;
use WaitCast\Model\Queues;
use WaitCast\Model\Services;
use WaitCast\Privacy\Names;
use WaitCast\Queue\CallOrder;
use WaitCast\Queue\Codes;
use WaitCast\Queue\DayClose;
use WaitCast\Queue\Estimate;
use WaitCast\Queue\Tickets;
use WaitCast\Queue\TicketService;
use WP_UnitTestCase;

/**
 * What the console's state (#939) answers at its edges: which desks,
 * services, sectors and open desks belong to the operator's location; a
 * due close settled before anything is read; the serving ticket's last
 * absence; the Absent list's returns left, its places and its reasons in
 * each mode; the pause of a desk closed without one; and a ticket's view by
 * default.
 *
 * @covers \WaitCast\Console\State
 */
final class ConsoleStateRulesTest extends WP_UnitTestCase {

	private int $location;
	private int $queue;
	private int $service;
	private int $desk;
	private int $operator;

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		delete_option( CallOrder::OPTION );
		$this->location = (int) Locations::insert(
			array(
				'name'           => 'Reception',
				'absent_marking' => true,
			)
		);
		$this->queue    = (int) Queues::insert(
			array(
				'location_id' => $this->location,
				'name'        => 'Main',
			)
		);
		$this->service  = (int) Services::insert(
			array(
				'location_id' => $this->location,
				'queue_id'    => $this->queue,
				'name'        => 'Enrolment',
			)
		);
		$this->desk     = (int) Desks::insert(
			array(
				'location_id' => $this->location,
				'label'       => 'Desk 1',
			)
		);
		$this->operator = self::factory()->user->create( array( 'role' => Roles::OPERATOR ) );
	}

	/**
	 * Turn the Returned block of the general order on or off.
	 *
	 * @param bool $enabled     Whether tickets return.
	 * @param int  $max_returns How many times one may.
	 */
	private function returns( bool $enabled, int $max_returns = 1 ): void {
		$order = CallOrder::general();
		foreach ( $order['blocks'] as $i => $block ) {
			if ( CallOrder::RETURNED === $block['id'] ) {
				$order['blocks'][ $i ] = array(
					'enabled'     => $enabled,
					'max_returns' => $max_returns,
					'position'    => CallOrder::RETURN_END,
				) + $block;
			}
		}
		CallOrder::saveGeneral( $order );
	}

	/**
	 * Issue a ticket in a service.
	 *
	 * @param int    $service The service.
	 * @param string $name    The name.
	 * @return array<string, mixed>
	 */
	private function issue( int $service, string $name = 'Maria Silva Oliveira' ): array {
		$issued = TicketService::issue( $service, TicketService::TYPE_GENERAL, $name, TicketService::SOURCE_CONSOLE, array(), time() );
		self::assertIsArray( $issued );
		return $issued['ticket'];
	}

	/**
	 * Take the desk, call the next ticket and mark it absent.
	 *
	 * @return int The absent ticket.
	 */
	private function absentOne(): int {
		self::assertIsArray( Shift::choose( $this->operator, $this->desk, time() ) );
		$called = TicketService::callNext( $this->desk, $this->operator, time() );
		self::assertIsArray( $called );
		self::assertIsArray( TicketService::absent( (int) $called['id'], $this->desk, time() ) );
		return (int) $called['id'];
	}

	/**
	 * A location closed all day today: it opens only at noon three days
	 * on (#993). Hours of a minute after midnight today read as open
	 * around midnight, inside the desks' margin, so the test failed there.
	 *
	 * @param string $name The name.
	 */
	private function closedLocation( string $name ): int {
		$location = (int) Locations::insert( array( 'name' => $name ) );
		OpeningHours::insert(
			array(
				'location_id' => $location,
				'weekday'     => ( (int) wp_date( 'w', time() ) + 3 ) % 7,
				'opens'       => '12:00',
				'closes'      => '12:01',
				'last_issue'  => '12:01',
			)
		);
		return $location;
	}

	public function test_before_a_desk_only_active_locations_desks_are_listed_and_none_is_open(): void {
		$inactive = (int) Locations::insert(
			array(
				'name'   => 'Closed down',
				'active' => false,
			)
		);
		Queues::insert(
			array(
				'location_id' => $inactive,
				'name'        => 'Old',
			)
		);
		Desks::insert(
			array(
				'location_id' => $inactive,
				'label'       => 'Old desk',
			)
		);
		$state = State::forUser( $this->operator, time() );
		self::assertSame( array( $this->desk ), array_column( $state['desks'], 'id' ) );
		self::assertSame( 0, $state['open_desks'] );
	}

	public function test_a_desk_open_to_someone_else_in_a_closed_location_is_taken_and_closed(): void {
		$closed = $this->closedLocation( 'Night office' );
		Queues::insert(
			array(
				'location_id' => $closed,
				'name'        => 'Night',
			)
		);
		$taken = (int) Desks::insert(
			array(
				'location_id' => $closed,
				'label'       => 'Night desk',
				'is_open'     => true,
				'opened_by'   => self::factory()->user->create( array( 'role' => Roles::OPERATOR ) ),
				'opened_at'   => time(),
			)
		);
		$desks = array_column( State::forUser( $this->operator, time() )['desks'], null, 'id' );
		self::assertTrue( $desks[ $taken ]['taken'] );
		self::assertTrue( $desks[ $taken ]['closed'] );
		self::assertFalse( $desks[ $this->desk ]['closed'] );
	}

	public function test_two_locations_without_queues_are_each_asked_whether_they_are_closed(): void {
		$closed = $this->closedLocation( 'A closed office' );
		$open   = (int) Locations::insert( array( 'name' => 'An open office' ) );
		$first  = (int) Desks::insert(
			array(
				'location_id' => $closed,
				'label'       => 'Closed desk',
				'position'    => 1,
			)
		);
		$second = (int) Desks::insert(
			array(
				'location_id' => $open,
				'label'       => 'Open desk',
				'position'    => 2,
			)
		);
		$desks  = array_column( State::forUser( $this->operator, time() )['desks'], null, 'id' );
		self::assertArrayHasKey( $first, $desks );
		self::assertArrayHasKey( $second, $desks );
		self::assertTrue( $desks[ $first ]['closed'] );
		self::assertFalse( $desks[ $second ]['closed'] );
	}

	public function test_a_location_and_its_queues_are_one_key_however_their_ids_run_together(): void {
		global $wpdb;
		$closed = $this->closedLocation( 'A closed office' );
		$open   = (int) Locations::insert( array( 'name' => 'An open office' ) );
		$places = Schema::table( Schema::LOCATIONS );
		$hours  = Schema::table( Schema::HOURS );
		$wpdb->update( $places, array( 'id' => 7001 ), array( 'id' => $closed ) );
		$wpdb->update( $hours, array( 'location_id' => 7001 ), array( 'location_id' => $closed ) );
		$wpdb->update( $places, array( 'id' => 70012 ), array( 'id' => $open ) );
		$queues = Schema::table( Schema::QUEUES );
		$wpdb->delete( $queues, array( 'id' => 2345 ) );
		$wpdb->delete( $queues, array( 'id' => 345 ) );
		$wpdb->update( $queues, array( 'id' => 2345 ), array( 'id' => (int) Queues::insert( array( 'location_id' => 7001, 'name' => 'Closed queue' ) ) ) );
		$wpdb->update( $queues, array( 'id' => 345 ), array( 'id' => (int) Queues::insert( array( 'location_id' => 70012, 'name' => 'Open queue' ) ) ) );
		$first  = (int) Desks::insert( array( 'location_id' => 7001, 'label' => 'Closed desk', 'position' => 1 ) );
		$second = (int) Desks::insert( array( 'location_id' => 70012, 'label' => 'Open desk', 'position' => 2 ) );
		wp_cache_flush();
		$desks = array_column( State::forUser( $this->operator, time() )['desks'], null, 'id' );
		self::assertTrue( $desks[ $first ]['closed'] );
		self::assertFalse( $desks[ $second ]['closed'], 'Location 7001 with queue 2345 and location 70012 with queue 345 read the same digits.' );
	}

	public function test_a_close_past_its_undo_window_is_settled_before_the_state_is_read(): void {
		OpeningHours::insert(
			array(
				'location_id' => $this->location,
				'weekday'     => (int) wp_date( 'w', time() ),
				'opens'       => '00:00',
				'closes'      => '23:59',
				'last_issue'  => '23:59',
			)
		);
		self::assertIsArray( Shift::choose( $this->operator, $this->desk, time() ) );
		$then = time() - DayClose::UNDO_SECONDS - 5;
		$manager = self::factory()->user->create( array( 'role' => Roles::MANAGER ) );
		self::assertTrue( DayClose::closeAt( $manager, $this->location, 0, Locations::LEFTOVER_DISCARD, $then ) );
		self::assertNull( State::forUser( $this->operator, time() )['desk'] );
	}

	public function test_another_locations_services_sectors_and_open_desks_stay_out(): void {
		$second = (int) Queues::insert(
			array(
				'location_id' => $this->location,
				'name'        => 'Second',
			)
		);
		Services::insert(
			array(
				'location_id' => $this->location,
				'queue_id'    => $second,
				'name'        => 'Records',
			)
		);
		$other = (int) Locations::insert( array( 'name' => 'Elsewhere' ) );
		foreach ( array( 'X', 'Y' ) as $name ) {
			$queue = (int) Queues::insert(
				array(
					'location_id' => $other,
					'name'        => 'Other ' . $name,
				)
			);
			Services::insert(
				array(
					'location_id' => $other,
					'queue_id'    => $queue,
					'name'        => 'Elsewhere ' . $name,
				)
			);
		}
		Desks::insert(
			array(
				'location_id' => $other,
				'label'       => 'Their desk',
				'is_open'     => true,
				'opened_by'   => self::factory()->user->create( array( 'role' => Roles::OPERATOR ) ),
				'opened_at'   => time(),
			)
		);
		self::assertIsArray( Shift::choose( $this->operator, $this->desk, time() ) );
		$state = State::forUser( $this->operator, time() );
		self::assertSame( array( 'Enrolment', 'Records' ), array_column( $state['services'], 'name' ) );
		self::assertSame( array( $this->queue, $second ), array_column( $state['sectors'], 'id' ) );
		self::assertSame( 1, $state['open_desks'] );
		self::assertFalse( $state['desk']['taken'] );
	}

	public function test_the_serving_ticket_is_a_last_absence_only_where_tickets_return(): void {
		$this->returns( false );
		$this->issue( $this->service );
		self::assertIsArray( Shift::choose( $this->operator, $this->desk, time() ) );
		self::assertIsArray( TicketService::callNext( $this->desk, $this->operator, time() ) );
		self::assertFalse( State::forUser( $this->operator, time() )['serving']['final_absence'] );
	}

	public function test_a_returned_ticket_served_after_returns_were_turned_off_is_no_last_absence(): void {
		global $wpdb;
		$this->returns( false );
		$this->issue( $this->service );
		self::assertIsArray( Shift::choose( $this->operator, $this->desk, time() ) );
		$called = TicketService::callNext( $this->desk, $this->operator, time() );
		self::assertIsArray( $called );
		$wpdb->update( Schema::table( Schema::TICKETS ), array( 'returns' => 1 ), array( 'id' => (int) $called['id'] ) );
		wp_cache_flush();
		$serving = State::forUser( $this->operator, time() )['serving'];
		self::assertSame( 0, $serving['returns_left'] );
		self::assertFalse( $serving['final_absence'] );
	}

	public function test_where_tickets_do_not_return_the_absent_list_offers_nothing_and_gives_no_reason(): void {
		$this->returns( false );
		$this->issue( $this->service );
		$this->absentOne();
		$absent = State::forUser( $this->operator, time() )['absent'];
		self::assertSame( State::ABSENT_SEE, $absent['mode'] );
		self::assertSame( 0, $absent['list'][0]['returns_left'] );
		self::assertSame( 0, $absent['list'][0]['ahead'] );
		self::assertSame( '', $absent['list'][0]['reason'] );
		self::assertFalse( $absent['list'][0]['can_return'] );
	}

	public function test_a_returned_ticket_waiting_shows_its_place_and_never_less_than_no_return_left(): void {
		global $wpdb;
		$this->returns( true, 2 );
		$this->issue( $this->service, 'Ana Souza' );
		$this->issue( $this->service, 'Bia Lima' );
		$back = $this->absentOne();
		self::assertIsArray( TicketService::returnToQueue( $back, $this->desk, $this->operator, time() ) );

		$row = array_column( State::forUser( $this->operator, time() )['absent']['list'], null, 'id' )[ $back ];
		self::assertSame( 'returned', $row['state'] );
		self::assertSame( 1, $row['returns_left'] );
		self::assertSame( '', $row['reason'] );
		$places = Estimate::places( $this->location, $this->queue, (string) Tickets::find( $back )['day'] );
		self::assertGreaterThan( 0, $places[ $back ] );
		self::assertSame( $places[ $back ], $row['ahead'] );

		$wpdb->update( Schema::table( Schema::TICKETS ), array( 'returns' => 2 ), array( 'id' => $back ) );
		$this->returns( true, 1 );
		wp_cache_flush();
		$row = array_column( State::forUser( $this->operator, time() )['absent']['list'], null, 'id' )[ $back ];
		self::assertSame( 0, $row['returns_left'] );
	}

	public function test_the_absent_list_shows_the_sector_only_to_a_desk_of_several_queues(): void {
		$this->returns( false );
		self::assertTrue( Locations::update( $this->location, array( 'code_mode' => Locations::CODE_SECTOR ) ) );
		$second = (int) Queues::insert(
			array(
				'location_id' => $this->location,
				'name'        => 'Second',
			)
		);
		Services::insert(
			array(
				'location_id' => $this->location,
				'queue_id'    => $second,
				'name'        => 'Records',
			)
		);
		$this->issue( $this->service );
		self::assertTrue( Desks::setQueues( $this->desk, array( $this->queue ) ) );
		$ticket = Tickets::find( $this->absentOne() );
		self::assertIsArray( $ticket );
		self::assertNotSame( Codes::shown( $ticket, true ), Codes::shown( $ticket, false ) );
		self::assertSame( Codes::shown( $ticket, false ), State::forUser( $this->operator, time() )['absent']['list'][0]['code'] );

		self::assertTrue( Desks::setQueues( $this->desk, array( $this->queue, $second ) ) );
		self::assertSame( Codes::shown( $ticket, true ), State::forUser( $this->operator, time() )['absent']['list'][0]['code'] );
	}

	public function test_a_desk_closed_without_a_pause_offers_to_come_back(): void {
		self::assertIsArray( Shift::choose( $this->operator, $this->desk, time() ) );
		self::assertTrue( Desks::update( $this->desk, array( 'is_open' => false ) ) );
		self::assertSame(
			array(
				'reason' => '',
				'label'  => '',
				'since'  => null,
				'desk'   => 'Desk 1',
				'back'   => true,
			),
			State::forUser( $this->operator, time() )['pause']
		);
	}

	public function test_a_ticket_by_default_is_abbreviated_without_its_sector_and_a_carried_one_waits_from_its_carry(): void {
		global $wpdb;
		self::assertTrue( Locations::update( $this->location, array( 'code_mode' => Locations::CODE_SECTOR ) ) );
		$second = (int) Queues::insert(
			array(
				'location_id' => $this->location,
				'name'        => 'Second',
			)
		);
		Services::insert(
			array(
				'location_id' => $this->location,
				'queue_id'    => $second,
				'name'        => 'Records',
			)
		);
		$id   = (int) $this->issue( $this->service )['id'];
		$wpdb->update( Schema::table( Schema::TICKETS ), array( 'carried_at' => 1000 ), array( 'id' => $id ) );
		wp_cache_flush();
		$ticket = Tickets::find( $id );
		self::assertIsArray( $ticket );
		$view = State::ticket( $ticket );
		self::assertSame( Names::abbreviate( 'Maria Silva Oliveira' ), $view['name'] );
		self::assertNotSame( 'Maria Silva Oliveira', $view['name'] );
		self::assertSame( Codes::shown( $ticket, false ), $view['code'] );
		self::assertNotSame( Codes::shown( $ticket, true ), $view['code'] );
		self::assertFalse( $view['forwarded'] );
		self::assertSame( 1000, $view['issued_at'] );
	}
}
