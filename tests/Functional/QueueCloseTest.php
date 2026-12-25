<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Admin\LocationsPage;
use WaitCast\Admin\LocationDayEnd;
use WaitCast\Console\Shift;
use WaitCast\Console\State;
use WaitCast\Model\Desks;
use WaitCast\Model\Holidays;
use WaitCast\Model\LocationDay;
use WaitCast\Model\Locations;
use WaitCast\Model\OpeningHours;
use WaitCast\Model\Queues;
use WaitCast\Model\Services;
use WaitCast\Queue\DailyJob;
use WaitCast\Queue\DayClose;
use WaitCast\Queue\Tickets;
use WaitCast\Queue\TicketService;
use WP_Error;
use WP_UnitTestCase;

/**
 * Closing one queue's day while the location goes on (#579): what stops,
 * what moves at settle, the desks it releases, and the admin's Now card.
 *
 * @covers \WaitCast\Queue\DayClose
 * @covers \WaitCast\Model\DayClosing
 * @covers \WaitCast\Model\Queues
 * @covers \WaitCast\Model\Desks
 * @covers \WaitCast\Model\LocationDay
 * @covers \WaitCast\Model\OpeningHours
 * @covers \WaitCast\Queue\CallSequence
 * @covers \WaitCast\Queue\TicketService
 * @covers \WaitCast\Queue\Tickets
 * @covers \WaitCast\Console\Shift
 * @covers \WaitCast\Console\State
 * @covers \WaitCast\Admin\LocationsPage
 * @covers \WaitCast\Admin\LocationDayEnd
 */
final class QueueCloseTest extends WP_UnitTestCase {

	use SiteClockAtNoon;

	/**
	 * Monday 2026-12-07, 10:00 UTC.
	 */
	private const NOW = 1796637600;

	private const MONDAY  = '2026-12-07';
	private const TUESDAY = '2026-12-08';

	private int $location;
	private int $front;
	private int $finance;
	private int $front_service;
	private int $finance_service;
	private int $front_desk;
	private int $finance_desk;
	private int $both_desk;
	private int $front_operator;
	private int $finance_operator;
	private int $both_operator;
	private int $manager;
	private int $clock = self::NOW;

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		delete_option( Holidays::OPTION );
		$this->clock           = self::NOW;
		$this->location        = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$this->front           = (int) Queues::insert( array( 'location_id' => $this->location, 'name' => 'Front desk' ) );
		$this->finance         = (int) Queues::insert( array( 'location_id' => $this->location, 'name' => 'Finance' ) );
		$this->front_service   = (int) Services::insert( array( 'location_id' => $this->location, 'queue_id' => $this->front, 'name' => 'Enrolment' ) );
		$this->finance_service = (int) Services::insert( array( 'location_id' => $this->location, 'queue_id' => $this->finance, 'name' => 'Payments' ) );
		$this->front_desk      = (int) Desks::insert( array( 'location_id' => $this->location, 'label' => 'Desk 1' ) );
		$this->finance_desk    = (int) Desks::insert( array( 'location_id' => $this->location, 'label' => 'Desk 2' ) );
		$this->both_desk       = (int) Desks::insert( array( 'location_id' => $this->location, 'label' => 'Desk 3' ) );
		self::assertTrue( Desks::setQueues( $this->front_desk, array( $this->front ) ) );
		self::assertTrue( Desks::setQueues( $this->finance_desk, array( $this->finance ) ) );
		$this->front_operator   = self::factory()->user->create( array( 'role' => Roles::OPERATOR ) );
		$this->finance_operator = self::factory()->user->create( array( 'role' => Roles::OPERATOR ) );
		$this->both_operator    = self::factory()->user->create( array( 'role' => Roles::OPERATOR ) );
		$this->manager          = self::factory()->user->create( array( 'role' => Roles::MANAGER ) );
		for ( $day = 1; $day <= 5; $day++ ) {
			OpeningHours::insert( array( 'location_id' => $this->location, 'weekday' => $day, 'opens' => '08:00', 'closes' => '17:00', 'last_issue' => '16:30' ) );
		}
		$this->sit( $this->front_operator, $this->front_desk );
		$this->sit( $this->finance_operator, $this->finance_desk );
		$this->sit( $this->both_operator, $this->both_desk );
	}

	public function tear_down(): void {
		wp_unschedule_hook( DayClose::HOOK );
		$_REQUEST = array();
		foreach ( array( 'errors', 'old' ) as $name ) {
			$property = new \ReflectionProperty( LocationsPage::class, $name );
			$property->setValue( null, array() );
		}
		parent::tear_down();
	}

	private function tick(): int {
		$this->clock += 10;
		return $this->clock;
	}

	private function sit( int $user, int $desk ): void {
		$chosen = Shift::choose( $user, $desk, $this->tick() );
		self::assertIsArray( $chosen, $chosen instanceof WP_Error ? $chosen->get_error_code() : '' );
	}

	/**
	 * Issue one ticket.
	 *
	 * @param int $service The service.
	 * @return array<string, mixed> The ticket.
	 */
	private function issue( int $service ): array {
		$issued = TicketService::issue( $service, TicketService::TYPE_GENERAL, 'Ana Silva', TicketService::SOURCE_ISSUER, array(), $this->tick() );
		self::assertIsArray( $issued, $issued instanceof WP_Error ? $issued->get_error_code() : '' );
		return $issued['ticket'];
	}

	/**
	 * A ticket as stored now.
	 *
	 * @param array<string, mixed> $ticket The ticket.
	 * @return array<string, mixed>
	 */
	private function stored( array $ticket ): array {
		$row = Tickets::find( (int) $ticket['id'] );
		self::assertIsArray( $row );
		return $row;
	}

	private function code( mixed $result ): string {
		self::assertInstanceOf( WP_Error::class, $result );
		return $result->get_error_code();
	}

	/**
	 * The manager closes the front queue's day and the window passes.
	 *
	 * @param string $mode The mode.
	 */
	private function closeFront( string $mode ): int {
		$at = $this->tick();
		self::assertTrue( DayClose::closeAt( $this->manager, $this->location, $this->front, $mode, $at ) );
		return $at;
	}

	public function test_a_closed_queue_stops_issuing_and_calling_while_the_other_goes_on(): void {
		$this->issue( $this->front_service );
		$finance = $this->issue( $this->finance_service );
		$this->closeFront( Locations::LEFTOVER_DISCARD );
		$now = $this->tick();

		self::assertFalse( OpeningHours::issuing( $this->location, $now, $this->front ) );
		self::assertTrue( OpeningHours::issuing( $this->location, $now, $this->finance ) );
		self::assertTrue( OpeningHours::issuing( $this->location, $now ), 'The location issues while any queue does.' );
		self::assertFalse( LocationDay::closed( $this->location, $now ) );
		self::assertTrue( LocationDay::queueClosed( $this->location, $this->front, $now ) );
		self::assertFalse( LocationDay::queueClosed( $this->location, $this->finance, $now ) );

		self::assertSame( 'waitcast_closed', $this->code( TicketService::issue( $this->front_service, TicketService::TYPE_GENERAL, 'Bia Lima', TicketService::SOURCE_ISSUER, array(), $now ) ) );
		self::assertIsArray( TicketService::issue( $this->finance_service, TicketService::TYPE_GENERAL, 'Bia Lima', TicketService::SOURCE_ISSUER, array(), $now ) );

		self::assertSame( 'waitcast_queues_closed', $this->code( TicketService::callNext( $this->front_desk, $this->front_operator, $this->tick() ) ) );
		$called = TicketService::callNext( $this->both_desk, $this->both_operator, $this->tick() );
		self::assertIsArray( $called );
		self::assertSame( $finance['id'], $called['id'], 'A desk of both queues calls only the open one.' );
		self::assertSame( array( $this->finance ), Desks::openQueues( (array) Desks::find( $this->both_desk ), self::MONDAY ) );
	}

	public function test_settling_moves_only_the_queue_s_tickets_and_releases_the_desks_left_with_nothing(): void {
		$front   = $this->issue( $this->front_service );
		$finance = $this->issue( $this->finance_service );
		$at      = $this->closeFront( Locations::LEFTOVER_DISCARD );

		DayClose::settleDue( $at + DayClose::UNDO_SECONDS - 1 );
		self::assertSame( TicketService::STATUS_ISSUED, $this->stored( $front )['status'], 'Nothing moves in the Undo window.' );
		self::assertNotNull( Shift::desk( $this->front_operator, $at + 1 ), 'Nor is the desk released.' );

		DayClose::settleDue( $at + DayClose::UNDO_SECONDS );
		self::assertSame( TicketService::STATUS_UNATTENDED, $this->stored( $front )['status'] );
		self::assertSame( TicketService::STATUS_ISSUED, $this->stored( $finance )['status'] );
		self::assertNull( DayClose::pending( $this->location, $this->front ) );
		self::assertSame( self::MONDAY, LocationDay::queueClosedDay( $this->front ) );

		$later = $at + DayClose::UNDO_SECONDS + 1;
		self::assertNull( Shift::desk( $this->front_operator, $later ), 'A desk of the closed queue alone is released.' );
		self::assertFalse( (bool) Desks::find( $this->front_desk )['is_open'] );
		self::assertTrue( Shift::releasedByClose( $this->front_operator, $later ) );
		self::assertNotNull( Shift::desk( $this->both_operator, $later ), 'A desk that still has a queue keeps it.' );
		self::assertNotNull( Shift::desk( $this->finance_operator, $later ) );
		self::assertFalse( Shift::releasedByClose( $this->both_operator, $later ) );

		$state = State::forUser( $this->front_operator, $later );
		self::assertNull( $state['desk'] );
		self::assertTrue( $state['released'], 'The console says why the desk went.' );
		self::assertFalse( State::forUser( $this->both_operator, $later )['released'] );
		self::assertSame( 'waitcast_desk_closed', $this->code( Shift::choose( $this->front_operator, $this->front_desk, $later ) ) );
		self::assertFalse( Shift::releasedByClose( $this->front_operator, $later + DAY_IN_SECONDS ), 'The notice is the day\'s only.' );
	}

	public function test_a_desk_its_operator_left_for_another_releases_nothing_of_theirs(): void {
		$spare = (int) Desks::insert( array( 'location_id' => $this->location, 'label' => 'Desk 4' ) );
		self::assertTrue( Desks::setQueues( $spare, array( $this->finance ) ) );
		self::assertTrue( Shift::release( $this->front_operator, $this->tick() ) );
		$this->sit( $this->front_operator, $spare );
		self::assertSame( $this->front_operator, Desks::find( $this->front_desk )['opened_by'], 'The old desk still names its last operator.' );

		$at = $this->closeFront( Locations::LEFTOVER_DISCARD );
		DayClose::settleDue( $at + DayClose::UNDO_SECONDS );
		self::assertSame( $spare, Shift::desk( $this->front_operator, $at + DayClose::UNDO_SECONDS )['id'] ?? null );
		self::assertFalse( Shift::releasedByClose( $this->front_operator, $at + DayClose::UNDO_SECONDS ), 'Nobody tells them a desk they left was released.' );
	}

	public function test_queues_closed_on_different_days_leave_the_location_open(): void {
		$at = $this->tick();
		self::assertTrue( Queues::beginClose( $this->finance, '2026-12-04', Locations::LEFTOVER_DISCARD, $this->manager, $at ) );
		self::assertTrue( Queues::beginClose( $this->front, self::MONDAY, Locations::LEFTOVER_DISCARD, $this->manager, $at ) );
		self::assertTrue( Queues::settleClose( $this->front, $at ) );
		self::assertTrue( Queues::settleClose( $this->finance, $at ) );
		self::assertTrue( OpeningHours::issuing( $this->location, $at + 1 ), 'Finance closed last Friday, so the location still issues.' );
		self::assertFalse( OpeningHours::issuing( $this->location, $at + 1, $this->front ) );
	}

	public function test_a_desk_serving_a_ticket_keeps_it_when_its_queue_closes(): void {
		$this->issue( $this->front_service );
		$called = TicketService::callNext( $this->front_desk, $this->front_operator, $this->tick() );
		self::assertIsArray( $called );
		self::assertSame( 'waitcast_close_serving', $this->code( DayClose::closeAt( $this->manager, $this->location, $this->front, '', $this->tick() ) ) );
		self::assertIsArray( TicketService::finish( (int) $called['id'], $this->front_desk, $this->tick() ) );
		$at = $this->closeFront( Locations::LEFTOVER_DISCARD );
		DayClose::settleDue( $at + DayClose::UNDO_SECONDS );
		self::assertNull( Shift::desk( $this->front_operator, $at + DayClose::UNDO_SECONDS ) );
	}

	public function test_a_queue_close_carries_its_tickets_to_the_queue_s_next_day(): void {
		$front = $this->issue( $this->front_service );
		$at    = $this->closeFront( Locations::LEFTOVER_CARRY );
		DayClose::settleDue( $at + DayClose::UNDO_SECONDS );
		$moved = $this->stored( $front );
		self::assertSame( self::TUESDAY, $moved['day'] );
		self::assertSame( self::MONDAY, $moved['carried_from'] );
		self::assertSame( TicketService::STATUS_ISSUED, $moved['status'] );

		$tuesday = self::NOW + DAY_IN_SECONDS;
		self::assertFalse( LocationDay::queueClosed( $this->location, $this->front, $tuesday ), 'The queue opens again on its next day.' );
		self::assertTrue( OpeningHours::issuing( $this->location, $tuesday, $this->front ) );
	}

	public function test_the_daily_job_keeps_a_closed_queue_s_mode_over_the_location_s_default(): void {
		$front   = $this->issue( $this->front_service );
		$finance = $this->issue( $this->finance_service );
		$at      = $this->tick();
		// Closed for the day with Carry, its tickets still waiting when the day turns.
		self::assertTrue( Queues::beginClose( $this->front, self::MONDAY, Locations::LEFTOVER_CARRY, $this->manager, $at ) );
		self::assertTrue( Queues::settleClose( $this->front, $at ) );

		DailyJob::run( strtotime( '2026-12-08 00:15:00 UTC' ) );
		self::assertSame( self::TUESDAY, $this->stored( $front )['day'] );
		self::assertSame( TicketService::STATUS_ISSUED, $this->stored( $front )['status'] );
		self::assertSame( TicketService::STATUS_UNATTENDED, $this->stored( $finance )['status'], 'The other queue follows the default.' );
	}

	public function test_the_daily_job_keeps_the_location_s_mode_over_a_queue_s(): void {
		$front = $this->issue( $this->front_service );
		$at    = $this->tick();
		self::assertTrue( Queues::beginClose( $this->front, self::MONDAY, Locations::LEFTOVER_DISCARD, $this->manager, $at ) );
		self::assertTrue( Queues::settleClose( $this->front, $at ) );
		self::assertTrue( Locations::beginClose( $this->location, self::MONDAY, Locations::LEFTOVER_CARRY, $this->manager, $at ) );
		self::assertTrue( Locations::settleClose( $this->location, $at ) );

		DailyJob::run( strtotime( '2026-12-08 00:15:00 UTC' ) );
		self::assertSame( self::TUESDAY, $this->stored( $front )['day'], 'The location\'s close chose Carry, over the queue\'s Discard.' );
	}

	public function test_a_close_settled_the_next_day_releases_no_desk_of_that_day(): void {
		$this->closeFront( Locations::LEFTOVER_DISCARD );
		$this->clock = strtotime( '2026-12-08 09:00:00 UTC' );
		$this->sit( $this->front_operator, $this->front_desk );
		DayClose::settleDue( $this->tick() );
		self::assertNull( DayClose::pending( $this->location, $this->front ) );
		self::assertSame( $this->front_desk, Shift::desk( $this->front_operator, $this->tick() )['id'] ?? null, 'Monday\'s close leaves Tuesday\'s desk alone.' );
	}

	public function test_a_desk_that_called_just_before_the_close_keeps_its_ticket(): void {
		$this->issue( $this->front_service );
		$called = TicketService::callNext( $this->front_desk, $this->front_operator, $this->tick() );
		self::assertIsArray( $called );
		// The call landed between the refusal check and the close.
		$at = $this->tick();
		self::assertTrue( Queues::beginClose( $this->front, self::MONDAY, Locations::LEFTOVER_DISCARD, $this->manager, $at ) );
		DayClose::settleDue( $at + DayClose::UNDO_SECONDS );
		self::assertNull( DayClose::pending( $this->location, $this->front ) );
		self::assertSame( $this->front_desk, Shift::desk( $this->front_operator, $at + DayClose::UNDO_SECONDS )['id'] ?? null );
	}

	public function test_an_operator_of_several_queues_is_offered_each_and_told_what_still_calls(): void {
		Locations::update( $this->location, array( 'close_by_operators' => true, 'close_desk_rule' => Locations::CLOSE_ANY ) );
		$evening = self::NOW + 7 * HOUR_IN_SECONDS + 10 * MINUTE_IN_SECONDS;
		$desk    = (array) Desks::find( $this->both_desk );
		$view    = DayClose::view( $this->both_operator, $desk, $evening );
		self::assertSame( array( $this->front, $this->finance ), array_column( $view['queues'], 'queue' ) );
		self::assertSame( array( true, true ), array_column( $view['queues'], 'allowed' ) );
		self::assertSame( array( 'Front desk', 'Finance' ), $view['open_queues'] );

		self::assertTrue( DayClose::close( $this->both_operator, '', $evening, $this->front ) );
		$after = DayClose::view( $this->both_operator, $desk, $evening + 1 );
		self::assertSame( array( $this->finance ), array_column( $after['queues'], 'queue' ), 'A closed queue is offered no more.' );
		self::assertSame( array( 'Front desk' ), $after['closed_queues'] );
		self::assertSame( array( 'Finance' ), $after['open_queues'] );
		self::assertSame( array( $this->front ), array_column( $after['pending'], 'queue' ) );
		self::assertSame( 'Front desk', $after['pending'][0]['name'] );

		// A desk of the other queue is not told about it.
		$other = DayClose::view( $this->finance_operator, (array) Desks::find( $this->finance_desk ), $evening + 1 );
		self::assertSame( array(), $other['pending'] );
		self::assertSame( array(), $other['closed_queues'] );
	}

	public function test_a_queue_on_hours_that_never_stop_has_no_close_while_the_others_do(): void {
		$open = (int) Locations::insert( array( 'name' => 'Annex' ) );
		$main = (int) Queues::insert( array( 'location_id' => $open, 'name' => 'Main' ) );
		self::assertTrue( OpeningHours::endless( $open ) );
		self::assertTrue( OpeningHours::endless( $open, $main ) );
		self::assertNull( OpeningHours::closesAt( $open, self::NOW, $main ) );

		self::assertFalse( OpeningHours::endless( $this->location ) );
		self::assertFalse( OpeningHours::endless( $this->location, $this->front ) );
		self::assertSame( strtotime( '2026-12-07 17:00:00 UTC' ), OpeningHours::closesAt( $this->location, self::NOW, $this->front ) );
		self::assertNull( OpeningHours::closesAt( $this->location, strtotime( '2026-12-12 10:00:00 UTC' ), $this->front ), 'Saturday gives no time.' );
	}

	public function test_the_now_card_closes_and_undoes_a_queue_or_the_location(): void {
		$this->siteClockAtNoon();
		wp_set_current_user( $this->manager );
		$_REQUEST['_wpnonce'] = wp_create_nonce( LocationsPage::NONCE );
		$now                  = time();

		$rows = LocationDayEnd::closing( $this->location, $this->manager, $now );
		self::assertSame( array( 0, $this->front, $this->finance ), array_column( $rows, 'queue' ) );
		self::assertSame( array( true, true, true ), array_column( $rows, 'allowed' ) );
		self::assertSame( array( false, false, false ), array_column( $rows, 'closed' ) );

		$post = array(
			'waitcast_action' => 'close_day',
			'location'        => (string) $this->location,
			'queue'           => (string) $this->front,
			'mode'            => Locations::LEFTOVER_CARRY,
			'tab'             => LocationsPage::TAB_QUEUES,
		);
		$back = LocationsPage::process( $post );
		self::assertIsString( $back );
		self::assertStringContainsString( 'done=day-closing', $back );
		self::assertStringContainsString( 'tab=' . LocationsPage::TAB_QUEUES, $back );
		$pending = DayClose::pending( $this->location, $this->front );
		self::assertSame( Locations::LEFTOVER_CARRY, $pending['mode'] ?? null );

		$rows = LocationDayEnd::closing( $this->location, $this->manager, $now );
		self::assertNotNull( $rows[1]['pending'] );
		self::assertFalse( $rows[1]['closed'], 'A close still in its window is not yet closed.' );
		self::assertGreaterThan( 0, $rows[1]['pending']['seconds_left'] );
		self::assertNull( $rows[2]['pending'] );

		self::assertNull( LocationsPage::process( $post ), 'Closed twice is refused.' );
		self::assertSame( 'The day is already closed.', ( new \ReflectionProperty( LocationsPage::class, 'errors' ) )->getValue()['close'] ?? null );

		$undo = LocationsPage::process(
			array(
				'waitcast_action' => 'undo_close',
				'location'        => (string) $this->location,
				'queue'           => (string) $this->front,
				'tab'             => 'nowhere',
			)
		);
		self::assertIsString( $undo );
		self::assertStringContainsString( 'done=day-undone', $undo );
		self::assertStringContainsString( 'tab=' . LocationsPage::TAB_GENERAL, $undo, 'An unknown tab falls back to General.' );
		self::assertNull( DayClose::pending( $this->location, $this->front ) );
		self::assertNull(
			LocationsPage::process(
				array(
					'waitcast_action' => 'undo_close',
					'location'        => (string) $this->location,
					'queue'           => (string) $this->front,
				)
			)
		);

		// The location's close leaves only its own row.
		self::assertIsString(
			LocationsPage::process(
				array(
					'waitcast_action' => 'close_day',
					'location'        => (string) $this->location,
					'queue'           => '0',
					'mode'            => '',
				)
			)
		);
		// The close stamps its own clock, which may have turned a second past $now.
		$due = time() + DayClose::UNDO_SECONDS;
		DayClose::settleDue( $due );
		$rows = LocationDayEnd::closing( $this->location, $this->manager, $due );
		self::assertSame( array( 0 ), array_column( $rows, 'queue' ) );
		self::assertTrue( $rows[0]['closed'] );
	}

	public function test_the_now_card_says_why_a_queue_cannot_close_and_offers_one_row_for_one_queue(): void {
		$this->issue( $this->front_service );
		self::assertIsArray( TicketService::callNext( $this->front_desk, $this->front_operator, $this->tick() ) );
		$rows = LocationDayEnd::closing( $this->location, $this->manager, $this->tick() );
		self::assertSame( array( false, false, true ), array_column( $rows, 'allowed' ), 'A ticket served in Front stops its close and the location\'s.' );
		self::assertNotSame( '', $rows[1]['why'] );
		self::assertSame( '', $rows[2]['why'] );

		$single = (int) Locations::insert( array( 'name' => 'Library' ) );
		Queues::insert( array( 'location_id' => $single, 'name' => 'Loans' ) );
		OpeningHours::insert( array( 'location_id' => $single, 'weekday' => 1, 'opens' => '08:00', 'closes' => '17:00', 'last_issue' => '16:30' ) );
		self::assertSame( array( 0 ), array_column( LocationDayEnd::closing( $single, $this->manager, self::NOW ), 'queue' ), 'One queue closes with its location.' );
	}

	public function test_the_now_card_offers_nothing_for_an_inactive_location_or_endless_hours(): void {
		$open = (int) Locations::insert( array( 'name' => 'Annex' ) );
		Queues::insert( array( 'location_id' => $open, 'name' => 'Main' ) );
		self::assertSame( array(), LocationDayEnd::closing( $open, $this->manager, self::NOW ) );
		self::assertSame( array(), LocationDayEnd::closing( 999999, $this->manager, self::NOW ) );
		self::assertTrue( Locations::update( $this->location, array( 'active' => false ) ) );
		self::assertSame( array(), LocationDayEnd::closing( $this->location, $this->manager, self::NOW ) );
	}
}
