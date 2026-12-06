<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Console\Shift;
use WaitCast\Console\State;
use WaitCast\Model\Desks;
use WaitCast\Model\Locations;
use WaitCast\Model\Queues;
use WaitCast\Model\Services;
use WaitCast\Queue\TicketService;
use WP_Error;
use WP_UnitTestCase;

/**
 * The desk an operator chooses at the start of the shift, which is theirs
 * until the end of the day, and the console's state built around it.
 *
 * @covers \WaitCast\Console\Shift
 * @covers \WaitCast\Console\State
 * @covers \WaitCast\Model\Desks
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

	public function test_a_pause_keeps_the_desk_and_only_its_operator_resumes_it(): void {
		Shift::choose( $this->ana, $this->desk, self::NOW );
		$paused = Shift::pause( $this->ana, self::NOW + 60 );
		self::assertIsArray( $paused );
		self::assertFalse( $paused['is_open'] );
		self::assertSame( $this->desk, Shift::desk( $this->ana, self::NOW + 60 )['id'] ?? null, 'A paused desk is still the operator\'s.' );
		$resumed = Shift::resume( $this->ana, self::NOW + 120 );
		self::assertIsArray( $resumed );
		self::assertTrue( $resumed['is_open'] );

		// Another operator takes it during the next break: it is theirs now.
		Shift::pause( $this->ana, self::NOW + 180 );
		self::assertIsArray( Shift::choose( $this->bia, $this->desk, self::NOW + 200 ) );
		self::assertSame( 'waitcast_no_desk', $this->errorCode( Shift::resume( $this->ana, self::NOW + 240 ) ) );
		self::assertSame( 'waitcast_no_desk', $this->errorCode( Shift::pause( $this->ana, self::NOW + 240 ) ) );
	}

	public function test_a_desk_serving_a_ticket_cannot_be_paused_left_or_switched(): void {
		$other = (int) Desks::insert( array( 'location_id' => $this->location, 'label' => 'Desk 2' ) );
		Shift::choose( $this->ana, $this->desk, self::NOW );
		$ticket = $this->serving();
		self::assertSame( 'waitcast_desk_busy', $this->errorCode( Shift::pause( $this->ana, self::NOW + 90 ) ) );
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
		self::assertSame( array( 'total' => 1, 'priority' => 0 ), $state['waiting'], 'The priority ticket was called first.' );
		self::assertSame( $ticket['id'], $state['serving']['id'] ?? null );
		self::assertTrue( $state['serving']['priority'] ?? false );
		self::assertSame( 'João S.', $state['serving']['name'] ?? null );
		self::assertSame( 'Enrolment', $state['serving']['service'] ?? null );
		self::assertSame( array( array( 'id' => $this->service, 'name' => 'Enrolment' ) ), $state['services'] );
		self::assertStringNotContainsString( 'Silva', (string) wp_json_encode( $state ), 'The full name never reaches the console.' );
	}

	public function test_the_waiting_count_follows_the_desks_narrowing(): void {
		TicketService::issue( $this->service, TicketService::TYPE_GENERAL, 'Ana Souza', TicketService::SOURCE_ISSUER, array(), self::NOW );
		TicketService::issue( $this->service, TicketService::TYPE_PRIORITY, 'Bia Lima', TicketService::SOURCE_ISSUER, array(), self::NOW );
		Desks::update( $this->desk, array( 'serves' => Desks::SERVES_PRIORITY ) );
		Shift::choose( $this->ana, $this->desk, self::NOW );
		self::assertSame( array( 'total' => 1, 'priority' => 1 ), State::forUser( $this->ana, self::NOW )['waiting'] );
		self::assertSame( array( 'total' => 0, 'priority' => 0 ), \WaitCast\Queue\Tickets::waitingFor( array(), '2026-12-07', array() ) );
	}
}
