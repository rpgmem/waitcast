<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Console\Shift;
use WaitCast\Console\State;
use WaitCast\Database\Schema;
use WaitCast\Model\Devices;
use WaitCast\Devices\Pairing;
use WaitCast\Issuer\Issuer;
use WaitCast\Model\Desks;
use WaitCast\Model\Holidays;
use WaitCast\Model\Locations;
use WaitCast\Model\OpeningHours;
use WaitCast\Model\Queues;
use WaitCast\Model\Services;
use WaitCast\Panel\Board;
use WaitCast\Queue\CallOrder;
use WaitCast\Queue\DayClose;
use WaitCast\Queue\Tickets;
use WaitCast\Queue\TicketService;
use WP_Error;
use WP_UnitTestCase;

/**
 * A queue with hours of its own (#577): what it opens, what the location
 * answers as the union of its queues, its leftovers and a forward after
 * it closed.
 *
 * @covers \WaitCast\Model\OpeningHours
 * @covers \WaitCast\Model\Queues
 * @covers \WaitCast\Queue\TicketService
 * @covers \WaitCast\Queue\DayClose
 * @covers \WaitCast\Console\Shift
 * @covers \WaitCast\Console\State
 * @covers \WaitCast\Panel\Board
 * @covers \WaitCast\Issuer\Issuer
 * @covers \WaitCast\Admin\LocationHours
 */
final class QueueHoursTest extends WP_UnitTestCase {

	/**
	 * Monday 2026-12-07, 10:00 UTC, the site's timezone in the tests.
	 */
	private const NOW = 1796637600;

	private const MONDAY  = '2026-12-07';
	private const TUESDAY = '2026-12-08';

	private int $location;
	private int $front;
	private int $finance;
	private int $front_service;
	private int $finance_service;
	private int $desk;
	private int $operator;

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		delete_option( Holidays::OPTION );
		$this->location        = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$this->front           = (int) Queues::insert( array( 'location_id' => $this->location, 'name' => 'Front desk' ) );
		$this->finance         = (int) Queues::insert( array( 'location_id' => $this->location, 'name' => 'Finance' ) );
		$this->front_service   = (int) Services::insert( array( 'location_id' => $this->location, 'queue_id' => $this->front, 'name' => 'Enrolment' ) );
		$this->finance_service = (int) Services::insert( array( 'location_id' => $this->location, 'queue_id' => $this->finance, 'name' => 'Payments' ) );
		$this->desk            = (int) Desks::insert( array( 'location_id' => $this->location, 'label' => 'Desk 1' ) );
		$this->operator        = self::factory()->user->create( array( 'role' => Roles::OPERATOR ) );
		// The location: Monday to Friday, 08:00 to 17:00, last ticket 16:30.
		for ( $day = 1; $day <= 5; $day++ ) {
			$this->hours( 0, $day, '08:00', '16:30', '17:00' );
		}
		// Finance keeps its own: Monday and Tuesday, 08:00 to 09:30.
		$this->hours( $this->finance, 1, '08:00', '09:00', '09:30' );
		$this->hours( $this->finance, 2, '08:00', '09:00', '09:30' );
	}

	/**
	 * Store a weekday's hours.
	 *
	 * @param int    $queue   A queue, 0 for the location's own.
	 * @param int    $weekday The weekday.
	 * @param string $opens   Opens.
	 * @param string $last    Last issue.
	 * @param string $closes  Closes.
	 */
	private function hours( int $queue, int $weekday, string $opens, string $last, string $closes ): void {
		self::assertIsInt(
			OpeningHours::insert(
				array(
					'location_id' => $this->location,
					'queue_id'    => $queue,
					'weekday'     => $weekday,
					'opens'       => $opens,
					'last_issue'  => $last,
					'closes'      => $closes,
				)
			)
		);
	}

	/**
	 * Turn a queue's own hours on, with its other settings.
	 *
	 * @param array<string, mixed> $more More columns.
	 */
	private function ownHours( array $more = array() ): void {
		self::assertTrue( Queues::update( $this->finance, $more + array( 'own_hours' => true ) ) );
	}

	/**
	 * Issue a ticket of a service.
	 *
	 * @param int $service The service.
	 * @param int $at      The moment.
	 * @return array<string, mixed>|WP_Error
	 */
	private function issue( int $service, int $at ): array|WP_Error {
		return TicketService::issue( $service, TicketService::TYPE_GENERAL, 'Ana Souza', TicketService::SOURCE_ISSUER, array(), $at );
	}

	public function test_a_queue_follows_the_location_until_its_own_hours_are_on(): void {
		self::assertTrue( OpeningHours::issuing( $this->location, self::NOW, $this->finance ), 'Off, the stored rows do not count.' );
		$this->ownHours();
		self::assertFalse( OpeningHours::issuing( $this->location, self::NOW, $this->finance ) );
		self::assertTrue( OpeningHours::issuing( $this->location, self::NOW, $this->front ) );
		self::assertTrue( OpeningHours::issuing( $this->location, self::NOW ), 'The location is open while any queue is.' );
		self::assertSame( strtotime( self::TUESDAY . ' 08:00:00' ), OpeningHours::nextOpening( $this->location, self::NOW, $this->finance ) );
		self::assertSame( strtotime( self::MONDAY . ' 16:30:00' ), OpeningHours::issuingUntil( $this->location, self::NOW ) );
	}

	public function test_the_location_is_closed_only_when_every_queue_is(): void {
		$this->ownHours();
		$evening = strtotime( self::MONDAY . ' 20:00:00' );
		self::assertFalse( OpeningHours::issuing( $this->location, $evening ) );
		self::assertSame( OpeningHours::PHASE_CLOSED, OpeningHours::phase( $this->location, $evening ) );
		$early = strtotime( self::MONDAY . ' 08:30:00' );
		self::assertSame( strtotime( self::MONDAY . ' 16:30:00' ), OpeningHours::issuingUntil( $this->location, $early ), 'The latest of the open queues.' );
		self::assertSame( strtotime( self::MONDAY . ' 09:00:00' ), OpeningHours::issuingUntil( $this->location, $early, $this->finance ) );
		self::assertSame( strtotime( self::TUESDAY . ' 08:00:00' ), OpeningHours::opensAt( $this->location, self::TUESDAY ), 'The earliest opening of them.' );
	}

	public function test_a_queue_day_is_over_after_it_closes(): void {
		$this->ownHours();
		self::assertTrue( OpeningHours::dayOver( $this->location, self::NOW, $this->finance ) );
		self::assertFalse( OpeningHours::dayOver( $this->location, self::NOW, $this->front ) );
		self::assertFalse( OpeningHours::dayOver( $this->location, strtotime( self::MONDAY . ' 09:29:59' ), $this->finance ), 'Before the close the day goes on.' );
		self::assertTrue( OpeningHours::dayOver( $this->location, strtotime( self::MONDAY . ' 09:30:00' ), $this->finance ), 'At the close it is over.' );
		self::assertTrue( OpeningHours::dayOver( $this->location, strtotime( '2026-12-09 08:30:00' ), $this->finance ), 'A weekday it does not open.' );
		$open = (int) Locations::insert( array( 'name' => 'No hours' ) );
		$q    = (int) Queues::insert( array( 'location_id' => $open, 'name' => 'Main' ) );
		self::assertFalse( OpeningHours::dayOver( $open, self::NOW, $q ), 'A location with no hours never ends its day by them.' );
	}

	public function test_a_closed_queue_refuses_to_issue_while_the_location_issues(): void {
		$this->ownHours();
		$refused = $this->issue( $this->finance_service, self::NOW );
		self::assertInstanceOf( WP_Error::class, $refused );
		self::assertSame( 'waitcast_closed', $refused->get_error_code() );
		self::assertStringContainsString( 'tomorrow', $refused->get_error_message(), 'It says when the queue opens again.' );
		$this->onThursdayOnly();
		$refused = $this->issue( $this->finance_service, self::NOW );
		self::assertInstanceOf( WP_Error::class, $refused );
		self::assertStringContainsString( 'Thursday', $refused->get_error_message(), 'The queue\'s next opening, not the location\'s.' );
		self::assertIsArray( $this->issue( $this->front_service, self::NOW ) );
	}

	public function test_the_issuer_hides_the_services_of_a_closed_queue(): void {
		$this->ownHours();
		$pairing = Pairing::create( Devices::KIND_ISSUER, $this->location, 'Entrance', 1, self::NOW );
		self::assertIsArray( $pairing );
		$claim = Pairing::claim( $pairing['code'], '203.0.113.7', self::NOW );
		self::assertIsArray( $claim );
		$device = $claim['device'];
		$state  = Issuer::state( $device, self::NOW );
		self::assertTrue( $state['issuing'] );
		self::assertSame( array( $this->front_service ), array_column( $state['services'], 'id' ) );
		self::assertSame( strtotime( self::MONDAY . ' 16:30:00' ), $state['changes_at'] );
		$early = Issuer::state( $device, strtotime( self::MONDAY . ' 08:30:00' ) );
		self::assertCount( 2, $early['services'] );
		self::assertSame( strtotime( self::MONDAY . ' 09:00:00' ), $early['changes_at'], 'The screen asks again when Finance stops issuing.' );
	}

	public function test_a_panel_of_a_closed_queue_says_so_while_another_is_open(): void {
		$this->ownHours();
		self::assertFalse( Board::hours( $this->location, self::NOW, array( $this->finance ) )['issuing'] );
		self::assertNotSame( '', Board::hours( $this->location, self::NOW, array( $this->finance ) )['opens'] );
		self::assertTrue( Board::hours( $this->location, self::NOW, array( $this->front, $this->finance ) )['issuing'] );
		self::assertTrue( Board::hours( $this->location, self::NOW )['issuing'] );
	}

	public function test_a_desk_of_closed_queues_opens_only_while_one_waits(): void {
		$this->ownHours();
		self::assertTrue( Desks::setQueues( $this->desk, array( $this->finance ) ) );
		$refused = Shift::choose( $this->operator, $this->desk, self::NOW + 3 * HOUR_IN_SECONDS );
		self::assertInstanceOf( WP_Error::class, $refused );
		self::assertSame( 'waitcast_desk_closed', $refused->get_error_code() );
		self::assertIsArray( $this->issue( $this->finance_service, strtotime( self::MONDAY . ' 08:30:00' ) ) );
		self::assertIsArray( Shift::choose( $this->operator, $this->desk, self::NOW + 3 * HOUR_IN_SECONDS ), 'Someone still waits in Finance.' );
		$other = (int) Desks::insert( array( 'location_id' => $this->location, 'label' => 'Desk 2' ) );
		self::assertTrue( Desks::setQueues( $other, array( $this->front ) ) );
		self::assertNull( Shift::closedUntil( $this->location, self::NOW, array( $this->front ) ) );
	}

	public function test_a_desk_lapses_at_the_turnover_with_nothing_to_close(): void {
		self::assertTrue( Locations::update( $this->location, array( 'day_turnover' => '03:00' ) ) );
		self::assertIsArray( Shift::choose( $this->operator, $this->desk, self::NOW ) );
		self::assertSame( $this->desk, Shift::desk( $this->operator, strtotime( self::TUESDAY . ' 02:30:00' ) )['id'] ?? null, 'Before the turnover the shift goes on.' );
		self::assertNull( Shift::desk( $this->operator, strtotime( self::TUESDAY . ' 03:30:00' ) ), 'After it, the operator chooses again.' );
	}

	public function test_a_forward_to_a_closed_queue_is_refused_unless_it_takes_them_for_its_next_day(): void {
		$this->ownHours();
		self::assertIsArray( Shift::choose( $this->operator, $this->desk, self::NOW ) );
		$ticket = $this->issue( $this->front_service, self::NOW );
		self::assertIsArray( $ticket );
		$called = TicketService::callNext( $this->desk, $this->operator, self::NOW + 10 );
		self::assertIsArray( $called );
		$id = (int) $ticket['ticket']['id'];

		$refused = TicketService::forward( $id, $this->desk, $this->finance_service, self::NOW + 20 );
		self::assertInstanceOf( WP_Error::class, $refused );
		self::assertSame( 'waitcast_forward_closed', $refused->get_error_code() );
		self::assertSame( TicketService::STATUS_CALLED, Tickets::find( $id )['status'] ?? null, 'A refused forward leaves the ticket served.' );

		$this->ownHours( array( 'accept_forwarded_late' => true ) );
		$moved = TicketService::forward( $id, $this->desk, $this->finance_service, self::NOW + 20 );
		self::assertIsArray( $moved );
		self::assertSame( self::TUESDAY, $moved['day'], 'It waits for Finance\'s next day.' );
		self::assertSame( $this->finance, $moved['queue_id'] );
		self::assertSame( TicketService::STATUS_ISSUED, $moved['status'] );
		self::assertSame( self::MONDAY, $moved['carried_from'] );
		self::assertSame( (string) $ticket['ticket']['code'], $moved['code'], 'It keeps its code.' );
	}

	public function test_a_ticket_carried_before_is_not_forwarded_late(): void {
		$this->ownHours( array( 'accept_forwarded_late' => true ) );
		self::assertIsArray( Shift::choose( $this->operator, $this->desk, self::NOW ) );
		$ticket = $this->issue( $this->front_service, self::NOW );
		self::assertIsArray( $ticket );
		self::assertIsArray( TicketService::callNext( $this->desk, $this->operator, self::NOW + 10 ) );
		global $wpdb;
		$wpdb->update( Schema::table( Schema::TICKETS ), array( 'carried_from' => '2026-12-04' ), array( 'id' => $ticket['ticket']['id'] ) );
		$refused = TicketService::forward( (int) $ticket['ticket']['id'], $this->desk, $this->finance_service, self::NOW + 20 );
		self::assertInstanceOf( WP_Error::class, $refused );
		self::assertSame( 'waitcast_forward_closed', $refused->get_error_code() );
	}

	/**
	 * Give Finance one day a week: Thursday, 10:00 to 12:00.
	 */
	private function onThursdayOnly(): void {
		$this->noFinanceHours();
		$this->hours( $this->finance, 4, '10:00', '11:00', '12:00' );
	}

	/**
	 * Take every hour of Finance away.
	 */
	private function noFinanceHours(): void {
		foreach ( OpeningHours::rows( $this->location, $this->finance ) as $row ) {
			OpeningHours::delete( (int) $row['id'] );
		}
	}

	/**
	 * Serve a front desk ticket at the desk, at 10:00 on Monday.
	 *
	 * @return int The ticket.
	 */
	private function serveFront(): int {
		self::assertIsArray( Shift::choose( $this->operator, $this->desk, self::NOW ) );
		$ticket = $this->issue( $this->front_service, self::NOW );
		self::assertIsArray( $ticket );
		self::assertIsArray( TicketService::callNext( $this->desk, $this->operator, self::NOW + 10 ) );
		return (int) $ticket['ticket']['id'];
	}

	public function test_a_late_forward_waits_for_the_new_queue_s_day_and_opening(): void {
		$this->onThursdayOnly();
		$this->ownHours( array( 'accept_forwarded_late' => true ) );
		$moved = TicketService::forward( $this->serveFront(), $this->desk, $this->finance_service, self::NOW + 20 );
		self::assertIsArray( $moved );
		self::assertSame( '2026-12-10', $moved['day'] );
		self::assertSame( strtotime( '2026-12-10 10:00:00' ), $moved['carried_at'], 'Its wait starts when Finance opens.' );
	}

	public function test_a_late_forward_to_a_queue_with_no_day_ahead_is_refused(): void {
		$this->noFinanceHours();
		$this->ownHours( array( 'accept_forwarded_late' => true ) );
		$refused = TicketService::forward( $this->serveFront(), $this->desk, $this->finance_service, self::NOW + 20 );
		self::assertInstanceOf( WP_Error::class, $refused );
		self::assertSame( 'waitcast_forward_closed', $refused->get_error_code() );
	}

	public function test_a_forward_to_an_open_queue_stays_today(): void {
		self::assertIsArray( Shift::choose( $this->operator, $this->desk, self::NOW ) );
		$ticket = $this->issue( $this->front_service, self::NOW );
		self::assertIsArray( $ticket );
		self::assertIsArray( TicketService::callNext( $this->desk, $this->operator, self::NOW + 10 ) );
		$moved = TicketService::forward( (int) $ticket['ticket']['id'], $this->desk, $this->finance_service, self::NOW + 20 );
		self::assertIsArray( $moved );
		self::assertSame( self::MONDAY, $moved['day'] );
		self::assertNull( $moved['carried_from'] );
	}

	public function test_leftovers_follow_the_queue_rule_else_the_location(): void {
		self::assertSame( CallOrder::leftover( $this->location ), DayClose::leftover( $this->location, $this->front ) );
		$this->ownHours( array( 'leftover' => Locations::LEFTOVER_CARRY ) );
		self::assertSame( Locations::LEFTOVER_CARRY, DayClose::leftover( $this->location, $this->finance ) );
		$front   = $this->issue( $this->front_service, strtotime( self::MONDAY . ' 08:30:00' ) );
		$finance = $this->issue( $this->finance_service, strtotime( self::MONDAY . ' 08:40:00' ) );
		self::assertIsArray( $front );
		self::assertIsArray( $finance );
		self::assertSame( 1, DayClose::carryLeftovers( strtotime( self::TUESDAY . ' 01:00:00' ) ) );
		self::assertSame( self::TUESDAY, Tickets::find( (int) $finance['ticket']['id'] )['day'] ?? null );
		self::assertSame( self::MONDAY, Tickets::find( (int) $front['ticket']['id'] )['day'] ?? null, 'The location marks its leftovers unattended.' );
		self::assertSame( strtotime( self::TUESDAY . ' 08:00:00' ), Tickets::find( (int) $finance['ticket']['id'] )['carried_at'] ?? null, 'Its wait starts when Finance opens.' );
	}

	public function test_a_carried_ticket_waits_for_its_queue_s_next_open_day(): void {
		$this->onThursdayOnly();
		$this->ownHours( array( 'leftover' => Locations::LEFTOVER_CARRY ) );
		self::assertSame( '2026-12-10', DayClose::nextDay( $this->location, self::MONDAY, self::NOW, $this->finance ) );
		self::assertSame( self::TUESDAY, DayClose::nextDay( $this->location, self::MONDAY, self::NOW ), 'The location opens on Tuesday.' );
	}

	public function test_deleting_a_queue_deletes_its_hours(): void {
		Services::delete( $this->finance_service );
		self::assertTrue( Queues::delete( $this->finance ) );
		self::assertSame( array(), OpeningHours::rows( $this->location, $this->finance ) );
		self::assertCount( 5, OpeningHours::rows( $this->location ), 'The location keeps its own.' );
	}

	public function test_an_absent_ticket_returns_only_while_its_queue_is_open(): void {
		$this->ownHours();
		$late = strtotime( self::MONDAY . ' 11:00:00' );
		$refusals = array();
		foreach ( array( $this->finance_service, $this->front_service ) as $service ) {
			$issued = $this->issue( $service, strtotime( self::MONDAY . ' 08:30:00' ) );
			self::assertIsArray( $issued );
			global $wpdb;
			$wpdb->update(
				Schema::table( Schema::TICKETS ),
				array(
					'status'    => TicketService::STATUS_ABSENT,
					'absent_at' => $late - 60,
				),
				array( 'id' => $issued['ticket']['id'] )
			);
			$refused    = TicketService::returnRefusal( Tickets::find( (int) $issued['ticket']['id'] ) ?? array(), null, $this->operator, $late );
			$refusals[] = $refused instanceof WP_Error ? $refused->get_error_code() : '';
		}
		self::assertSame( array( 'waitcast_return_closed', 'waitcast_desk_closed' ), $refusals, 'Finance has closed; the front desk only lacks a desk.' );
	}

	public function test_the_console_marks_closed_only_the_desks_of_closed_queues(): void {
		$this->ownHours();
		self::assertTrue( Desks::setQueues( $this->desk, array( $this->finance ) ) );
		$other = (int) Desks::insert( array( 'location_id' => $this->location, 'label' => 'Desk 2' ) );
		self::assertTrue( Desks::setQueues( $other, array( $this->front ) ) );
		$later = self::NOW + 3 * HOUR_IN_SECONDS;
		$desks = array_column( State::forUser( $this->operator, $later )['desks'], 'closed', 'id' );
		self::assertSame(
			array(
				$this->desk => true,
				$other      => false,
			),
			$desks
		);
	}
}
