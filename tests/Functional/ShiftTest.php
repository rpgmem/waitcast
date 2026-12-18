<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Console\OperatorLocations;
use WaitCast\Console\Pauses;
use WaitCast\Console\Shift;
use WaitCast\Console\State;
use WaitCast\Model\Desks;
use WaitCast\Model\Locations;
use WaitCast\Model\OpeningHours;
use WaitCast\Model\Queues;
use WaitCast\Model\Services;
use WaitCast\Queue\TicketService;
use WP_Error;
use WP_UnitTestCase;

/**
 * The desk an operator chooses at the start of the shift, which is theirs
 * until the end of the day, and the console's state built around it.
 *
 * @covers \WaitCast\Console\OperatorLocations
 * @covers \WaitCast\Console\Shift
 * @covers \WaitCast\Console\State
 * @covers \WaitCast\Model\Desks
 * @covers \WaitCast\Model\OpeningHours
 * @covers \WaitCast\Queue\Tickets
 */
final class ShiftTest extends WP_UnitTestCase {

	/**
	 * Monday 2026-12-07, 10:00 UTC, the site's timezone in the tests.
	 */
	private const NOW = 1796637600;

	private const DAY = 86400;

	private int $location;
	private int $queue;
	private int $service;
	private int $desk;
	private int $ana;
	private int $bia;

	public function set_up(): void {
		parent::set_up();
		$this->location = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$this->queue    = (int) Queues::insert( array( 'location_id' => $this->location, 'name' => 'Main' ) );
		$this->service  = (int) Services::insert( array( 'location_id' => $this->location, 'queue_id' => $this->queue, 'name' => 'Enrolment' ) );
		$this->desk     = (int) Desks::insert( array( 'location_id' => $this->location, 'label' => 'Desk 1' ) );
		$this->ana      = self::factory()->user->create();
		$this->bia      = self::factory()->user->create();
	}

	/**
	 * A ticket the desk is serving.
	 *
	 * @return array<string, mixed>
	 */
	private function serving(): array {
		$issued = TicketService::issue( $this->service, TicketService::TYPE_GENERAL, 'Maria Silva Oliveira', TicketService::SOURCE_ISSUER, array(), self::NOW );
		self::assertIsArray( $issued );
		$called = TicketService::callNext( $this->desk, $this->ana, self::NOW + 60 );
		self::assertIsArray( $called );
		return $called;
	}

	private function errorCode( mixed $result ): string {
		self::assertInstanceOf( WP_Error::class, $result );
		return (string) $result->get_error_code();
	}

	public function test_choosing_a_desk_opens_it_for_the_rest_of_the_day(): void {
		self::assertNull( Shift::desk( $this->ana, self::NOW ) );
		$desk = Shift::choose( $this->ana, $this->desk, self::NOW );
		self::assertIsArray( $desk );
		self::assertTrue( $desk['is_open'] );
		self::assertSame( $this->ana, $desk['opened_by'] );
		self::assertSame( self::NOW, $desk['opened_at'] );
		self::assertSame( $this->desk, Shift::desk( $this->ana, self::NOW + 8 * 3600 )['id'] ?? null );
		self::assertNull( Shift::desk( $this->ana, self::NOW + self::DAY ), 'Tomorrow the operator chooses again.' );
	}

	public function test_another_operator_cannot_take_a_desk_open_today(): void {
		self::assertIsArray( Shift::choose( $this->ana, $this->desk, self::NOW ) );
		self::assertSame( 'waitcast_desk_taken', $this->errorCode( Shift::choose( $this->bia, $this->desk, self::NOW + 60 ) ) );
		self::assertNull( Shift::desk( $this->bia, self::NOW + 60 ) );

		// A desk left open yesterday is free today.
		self::assertIsArray( Shift::choose( $this->bia, $this->desk, self::NOW + self::DAY ) );
		self::assertNull( Shift::desk( $this->ana, self::NOW + self::DAY ) );
	}

	public function test_a_missing_desk_or_a_closed_location_is_refused(): void {
		self::assertSame( 'waitcast_desk_unavailable', $this->errorCode( Shift::choose( $this->ana, 999999, self::NOW ) ) );
		Locations::update( $this->location, array( 'active' => false ) );
		self::assertSame( 'waitcast_desk_unavailable', $this->errorCode( Shift::choose( $this->ana, $this->desk, self::NOW ) ) );
	}

	public function test_a_pause_frees_the_desk_and_resuming_takes_it_back_while_free(): void {
		Shift::choose( $this->ana, $this->desk, self::NOW );
		self::assertSame( 'waitcast_pause_reason', $this->errorCode( Shift::pause( $this->ana, self::NOW + 30, 'nap' ) ) );
		$paused = Shift::pause( $this->ana, self::NOW + 60, 'lunch' );
		self::assertIsArray( $paused );
		self::assertFalse( Desks::find( $this->desk )['is_open'] ?? true, 'A pause closes the desk.' );
		$pause = Pauses::open( $this->ana, Shift::dayStart( self::NOW ) );
		self::assertIsArray( $pause );
		self::assertSame( array( 'lunch', 'Lunch', $this->desk, self::NOW + 60, null ), array( $pause['reason'], $pause['reason_label'], $pause['desk_id'], $pause['started_at'], $pause['ended_at'] ) );
		self::assertSame( 'waitcast_paused', $this->errorCode( Shift::pause( $this->ana, self::NOW + 70, 'break' ) ) );

		$view = State::forUser( $this->ana, self::NOW + 90 )['pause'];
		self::assertSame( array( 'lunch', 'Lunch', self::NOW + 60, 'Desk 1', true ), array( $view['reason'] ?? '', $view['label'] ?? '', $view['since'] ?? 0, $view['desk'] ?? '', $view['back'] ?? false ) );

		$resumed = Shift::resume( $this->ana, self::NOW + 120 );
		self::assertIsArray( $resumed );
		self::assertTrue( $resumed['is_open'] );
		self::assertNull( Pauses::open( $this->ana, Shift::dayStart( self::NOW ) ) );
		self::assertNull( State::forUser( $this->ana, self::NOW + 130 )['pause'] );
	}

	public function test_a_desk_taken_during_a_pause_sends_the_operator_to_choose_another(): void {
		Shift::choose( $this->ana, $this->desk, self::NOW );
		Shift::pause( $this->ana, self::NOW + 60, 'break' );
		self::assertIsArray( Shift::choose( $this->bia, $this->desk, self::NOW + 90 ) );
		self::assertFalse( State::forUser( $this->ana, self::NOW + 100 )['pause']['back'] ?? true );

		self::assertTrue( Shift::resume( $this->ana, self::NOW + 120 ), 'The pause ends; no desk is taken from Bia.' );
		self::assertNull( Pauses::open( $this->ana, Shift::dayStart( self::NOW ) ) );
		self::assertSame( $this->bia, (int) ( Desks::find( $this->desk )['opened_by'] ?? 0 ) );
		$state = State::forUser( $this->ana, self::NOW + 130 );
		self::assertNull( $state['desk'] );
		self::assertNull( $state['pause'] );
		self::assertSame( 'waitcast_no_desk', $this->errorCode( Shift::resume( $this->ana, self::NOW + 140 ) ) );
		self::assertSame( 'waitcast_no_desk', $this->errorCode( Shift::pause( $this->ana, self::NOW + 140, 'break' ) ) );
	}

	public function test_choosing_a_desk_or_ending_the_shift_ends_the_pause(): void {
		$other = (int) Desks::insert( array( 'location_id' => $this->location, 'label' => 'Desk 2' ) );
		Shift::choose( $this->ana, $this->desk, self::NOW );
		Shift::pause( $this->ana, self::NOW + 60, 'break' );
		self::assertIsArray( Shift::choose( $this->ana, $other, self::NOW + 120 ) );
		self::assertNull( Pauses::open( $this->ana, Shift::dayStart( self::NOW ) ) );

		Shift::pause( $this->ana, self::NOW + 180, 'meeting' );
		self::assertTrue( Shift::release( $this->ana, self::NOW + 240 ) );
		self::assertNull( Pauses::open( $this->ana, Shift::dayStart( self::NOW ) ) );
		self::assertNull( State::forUser( $this->ana, self::NOW + 250 )['pause'] );
	}

	public function test_a_desk_closed_before_pauses_had_reasons_reads_as_a_pause(): void {
		Shift::choose( $this->ana, $this->desk, self::NOW );
		Desks::update( $this->desk, array( 'is_open' => false ) );
		$view = State::forUser( $this->ana, self::NOW + 60 )['pause'];
		self::assertIsArray( $view );
		self::assertSame( array( '', null, true ), array( $view['label'], $view['since'], $view['back'] ) );
		self::assertIsArray( Shift::resume( $this->ana, self::NOW + 120 ) );
		self::assertTrue( Desks::find( $this->desk )['is_open'] ?? false );
	}

	public function test_the_state_lists_the_pause_reasons(): void {
		self::assertSame( array( 'break', 'lunch', 'meeting', 'training', 'other' ), array_column( State::forUser( $this->ana, self::NOW )['reasons'], 'id' ) );
		self::assertSame( 'Lunch', Shift::reason( 'lunch' ) );
		self::assertNull( Shift::reason( 'nap' ) );
	}

	public function test_a_desk_serving_a_ticket_cannot_be_paused_left_or_switched(): void {
		$other = (int) Desks::insert( array( 'location_id' => $this->location, 'label' => 'Desk 2' ) );
		Shift::choose( $this->ana, $this->desk, self::NOW );
		$ticket = $this->serving();
		self::assertSame( 'waitcast_desk_busy', $this->errorCode( Shift::pause( $this->ana, self::NOW + 90, 'break' ) ) );
		self::assertSame( 'waitcast_desk_busy', $this->errorCode( Shift::release( $this->ana, self::NOW + 90 ) ) );
		self::assertSame( 'waitcast_desk_busy', $this->errorCode( Shift::choose( $this->ana, $other, self::NOW + 90 ) ) );

		TicketService::finish( (int) $ticket['id'], $this->desk, self::NOW + 120 );
		self::assertIsArray( Shift::choose( $this->ana, $other, self::NOW + 150 ) );
		self::assertFalse( Desks::find( $this->desk )['is_open'] ?? true, 'Switching closes the desk left.' );
	}

	public function test_releasing_closes_the_desk_and_forgets_the_choice(): void {
		self::assertTrue( Shift::release( $this->ana, self::NOW ), 'Nothing to release is not an error.' );
		Shift::choose( $this->ana, $this->desk, self::NOW );
		self::assertTrue( Shift::release( $this->ana, self::NOW + 60 ) );
		self::assertNull( Shift::desk( $this->ana, self::NOW + 60 ) );
		self::assertSame( '', get_user_meta( $this->ana, Shift::META, true ) );
		self::assertFalse( Desks::find( $this->desk )['is_open'] ?? true );
	}

	public function test_the_state_lists_the_desks_and_shows_the_ticket_abbreviated(): void {
		$state = State::forUser( $this->ana, self::NOW );
		self::assertNull( $state['desk'] );
		self::assertSame( array(), $state['services'] );
		self::assertSame( array( $this->desk ), array_column( $state['desks'], 'id' ) );
		self::assertFalse( $state['desks'][0]['taken'] );

		Shift::choose( $this->bia, $this->desk, self::NOW );
		self::assertTrue( State::forUser( $this->ana, self::NOW )['desks'][0]['taken'] );
		Shift::release( $this->bia, self::NOW );

		Shift::choose( $this->ana, $this->desk, self::NOW );
		TicketService::issue( $this->service, TicketService::TYPE_PRIORITY, 'João da Silva', TicketService::SOURCE_ISSUER, array(), self::NOW );
		$ticket = $this->serving();
		$state  = State::forUser( $this->ana, self::NOW + 90 );
		self::assertSame( 'Reception', $state['desk']['location'] ?? null );
		self::assertSame( array( 'total' => 1, 'priority' => 0, 'tiers' => array( 't1' => 0, 't2' => 0 ) ), $state['waiting'], 'The priority ticket was called first.' );
		self::assertSame( $ticket['id'], $state['serving']['id'] ?? null );
		self::assertTrue( $state['serving']['priority'] ?? false );
		self::assertSame( 'João da Silva', $state['serving']['name'] ?? null, 'The ticket being served shows its full name (#204).' );
		self::assertSame( 'Enrolment', $state['serving']['service'] ?? null );
		self::assertSame( array( array( 'id' => $this->service, 'name' => 'Enrolment', 'queue' => $this->queue ) ), $state['services'] );
		$others = $state;
		unset( $others['serving'] );
		self::assertStringNotContainsString( 'Silva', (string) wp_json_encode( $others ), 'Every other ticket carries its name abbreviated.' );
		self::assertSame( 'Maria S. O.', $state['next']['name'] ?? null );
	}

	public function test_the_waiting_count_follows_the_desks_narrowing(): void {
		TicketService::issue( $this->service, TicketService::TYPE_GENERAL, 'Ana Souza', TicketService::SOURCE_ISSUER, array(), self::NOW );
		TicketService::issue( $this->service, TicketService::TYPE_PRIORITY, 'Bia Lima', TicketService::SOURCE_ISSUER, array(), self::NOW );
		self::assertTrue( Desks::setModes( $this->desk, array( $this->service => Desks::MODE_PRIORITY ) ) );
		Shift::choose( $this->ana, $this->desk, self::NOW );
		self::assertSame( array( 'total' => 1, 'priority' => 1, 'tiers' => array( 't1' => 0, 't2' => 1 ) ), State::forUser( $this->ana, self::NOW )['waiting'] );
		self::assertSame( array( 'total' => 0, 'priority' => 0, 'tiers' => array( 't1' => 0, 't2' => 0 ) ), \WaitCast\Queue\Tickets::waitingFor( array(), '2026-12-07', array() ) );
	}

	public function test_an_operator_limited_to_other_locations_neither_sees_nor_takes_this_desk(): void {
		$branch = (int) Locations::insert( array( 'name' => 'Branch' ) );
		$there  = (int) Desks::insert( array( 'location_id' => $branch, 'label' => 'Desk B' ) );
		update_user_meta( $this->ana, OperatorLocations::META, array( $branch ) );

		self::assertSame( array( $there ), array_column( State::forUser( $this->ana, self::NOW )['desks'], 'id' ) );
		self::assertSame( 'waitcast_desk_elsewhere', $this->errorCode( Shift::choose( $this->ana, $this->desk, self::NOW ) ) );
		self::assertFalse( Desks::find( $this->desk )['is_open'] ?? true );
		self::assertIsArray( Shift::choose( $this->ana, $there, self::NOW ) );
		self::assertCount( 2, State::forUser( $this->bia, self::NOW )['desks'], 'An operator limited to no location chooses anywhere.' );
	}

	/**
	 * Monday to Friday, 08:00 to 17:00, the last issue at 16:30.
	 */
	private function hours(): void {
		for ( $day = 1; $day <= 5; $day++ ) {
			OpeningHours::insert(
				array(
					'location_id' => $this->location,
					'weekday'     => $day,
					'opens'       => '08:00',
					'last_issue'  => '16:30',
					'closes'      => '17:00',
				)
			);
		}
	}

	public function test_a_desk_of_a_closed_location_with_nobody_waiting_is_refused(): void {
		$this->hours();
		$night  = self::NOW + 10 * 3600;
		$result = Shift::choose( $this->ana, $this->desk, $night );
		self::assertSame( 'waitcast_desk_closed', $this->errorCode( $result ) );
		self::assertSame( 409, $result->get_error_data()['status'] ?? null );
		self::assertStringContainsString( OpeningHours::inWords( self::NOW + 22 * 3600, $night ), $result->get_error_message(), 'The message says when it reopens.' );
		self::assertNull( Shift::desk( $this->ana, $night ) );
		self::assertFalse( Desks::find( $this->desk )['is_open'] ?? true );
	}

	public function test_the_hour_around_opening_hours_and_a_waiting_queue_keep_the_desk_available(): void {
		$this->hours();
		self::assertIsArray( Shift::choose( $this->ana, $this->desk, self::NOW - 2 * 3600 - 1800 ), 'Half an hour before opening.' );
		Shift::release( $this->ana, self::NOW - 2 * 3600 );
		self::assertIsArray( Shift::choose( $this->bia, $this->desk, self::NOW + 7 * 3600 ), 'Half an hour after the last issue.' );
		Shift::release( $this->bia, self::NOW + 7 * 3600 );

		$issued = TicketService::issue( $this->service, TicketService::TYPE_GENERAL, 'Maria Silva Oliveira', TicketService::SOURCE_ISSUER, array(), self::NOW );
		self::assertIsArray( $issued );
		self::assertNull( Shift::closedUntil( $this->location, self::NOW + 10 * 3600 ), 'A ticket still waiting keeps the location open.' );
		self::assertIsArray( Shift::choose( $this->ana, $this->desk, self::NOW + 10 * 3600 ) );
	}

	public function test_a_location_with_no_hours_is_never_closed(): void {
		self::assertNull( Shift::closedUntil( $this->location, self::NOW + 14 * 3600 ) );
	}

	public function test_the_console_marks_desks_of_a_closed_location_but_not_the_operators_own(): void {
		$this->hours();
		$other = (int) Desks::insert( array( 'location_id' => $this->location, 'label' => 'Desk 2' ) );
		self::assertIsArray( Shift::choose( $this->ana, $this->desk, self::NOW ) );
		$night = self::NOW + 10 * 3600;

		$held = State::forUser( $this->ana, $night );
		self::assertFalse( $held['desk']['closed'] ?? true, 'The desk the operator holds stays theirs.' );
		self::assertSame( array( false ), array_values( array_unique( array_column( $held['desks'], 'closed' ) ) ), 'With a desk held, the list is not drawn, so nothing is asked (#248).' );

		$desks = array_column( State::forUser( $this->bia, $night )['desks'], null, 'id' );
		self::assertTrue( $desks[ $other ]['closed'] );
		self::assertSame( OpeningHours::inWords( self::NOW + 22 * 3600, $night ), $desks[ $other ]['reopens'] );
		self::assertIsArray( Shift::choose( $this->ana, $this->desk, $night ), 'Choosing the held desk again is not refused.' );

		$open = array_column( State::forUser( $this->bia, self::NOW )['desks'], null, 'id' );
		self::assertFalse( $open[ $other ]['closed'] );
		self::assertSame( '', $open[ $other ]['reopens'] );
	}

	public function test_the_reopening_reads_tomorrow_or_today_on_the_sites_clock_around_midnight(): void {
		update_option( 'timezone_string', 'America/Sao_Paulo' );
		update_option( 'time_format', 'H:i' );
		$this->hours();
		$local = static fn( string $at ): int => ( new \DateTimeImmutable( $at, wp_timezone() ) )->getTimestamp();

		// Monday 23:30 in São Paulo is already Tuesday in UTC.
		self::assertSame( 'tomorrow at 08:00', Shift::closedUntil( $this->location, $local( '2026-12-07 23:30:00' ) ) );
		self::assertSame( 'at 08:00', Shift::closedUntil( $this->location, $local( '2026-12-08 00:30:00' ) ) );
		self::assertSame( 'Monday at 08:00', Shift::closedUntil( $this->location, $local( '2026-12-12 12:00:00' ) ), 'A Saturday names the weekday.' );
	}
}
