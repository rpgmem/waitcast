<?php
/**
 * The operator's shift at its edges.
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Console\OperatorLocations;
use WaitCast\Console\Pauses;
use WaitCast\Console\Shift;
use WaitCast\Database\Schema;
use WaitCast\Model\Desks;
use WaitCast\Model\LocationDay;
use WaitCast\Model\Locations;
use WaitCast\Model\Queues;
use WaitCast\Model\Services;
use WaitCast\Queue\Tickets;
use WaitCast\Queue\TicketService;
use WaitCast\Settings;
use WP_Error;
use WP_UnitTestCase;

/**
 * What a shift (#949) answers at its edges: the status of each refusal; a
 * desk whose location is gone; a queue whose day was closed early closing
 * its desk; a pause answering the desk as it now is; and a desk released by
 * an early close, only while its operator holds it, ending their pause.
 *
 * @covers \WaitCast\Console\Shift
 */
final class ShiftRulesTest extends WP_UnitTestCase {

	private int $location;
	private int $queue;
	private int $service;
	private int $desk;
	private int $operator;

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		$this->location = (int) Locations::insert( array( 'name' => 'Reception' ) );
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
	 * A refusal's code and status.
	 *
	 * @param mixed $result What was answered.
	 * @return array{string, mixed}
	 */
	private static function refusal( mixed $result ): array {
		self::assertInstanceOf( WP_Error::class, $result );
		return array( $result->get_error_code(), $result->get_error_data()['status'] ?? null );
	}

	/**
	 * A pause reason the settings list.
	 */
	private static function reason(): string {
		return (string) Settings::pauseReasons()[0]['id'];
	}

	public function test_each_refusal_carries_its_status(): void {
		$now = time();
		self::assertSame( array( 'waitcast_desk_unavailable', 404 ), self::refusal( Shift::choose( $this->operator, 999999, $now ) ) );

		$elsewhere = self::factory()->user->create( array( 'role' => Roles::OPERATOR ) );
		$annex     = (int) Locations::insert( array( 'name' => 'Annex' ) );
		update_user_meta( $elsewhere, OperatorLocations::META, array( $annex ) );
		self::assertSame( array( 'waitcast_desk_elsewhere', 403 ), self::refusal( Shift::choose( $elsewhere, $this->desk, $now ) ) );

		self::assertIsArray( Shift::choose( $this->operator, $this->desk, $now ) );
		$other = self::factory()->user->create( array( 'role' => Roles::OPERATOR ) );
		self::assertSame( array( 'waitcast_desk_taken', 409 ), self::refusal( Shift::choose( $other, $this->desk, $now ) ) );

		self::assertSame( array( 'waitcast_pause_reason', 400 ), self::refusal( Shift::pause( $this->operator, $now, 'fake-reason' ) ) );

		$issued = TicketService::issue( $this->service, TicketService::TYPE_GENERAL, 'Ana Souza', TicketService::SOURCE_ISSUER, array(), $now );
		self::assertIsArray( $issued );
		self::assertIsArray( TicketService::callNext( $this->desk, $this->operator, $now ) );
		self::assertSame( array( 'waitcast_desk_busy', 409 ), self::refusal( Shift::pause( $this->operator, $now, self::reason() ) ) );
	}

	public function test_a_second_pause_is_refused_with_its_status(): void {
		$now = time();
		self::assertIsArray( Shift::choose( $this->operator, $this->desk, $now ) );
		self::assertIsArray( Shift::pause( $this->operator, $now, self::reason() ) );
		self::assertSame( array( 'waitcast_paused', 409 ), self::refusal( Shift::pause( $this->operator, $now, self::reason() ) ) );
	}

	public function test_a_desk_whose_location_is_gone_is_unavailable(): void {
		global $wpdb;
		$wpdb->delete( Schema::table( Schema::LOCATIONS ), array( 'id' => $this->location ) );
		wp_cache_flush();
		self::assertSame( array( 'waitcast_desk_unavailable', 404 ), self::refusal( Shift::choose( $this->operator, $this->desk, time() ) ) );
	}

	public function test_a_queue_whose_day_was_closed_early_closes_its_desk(): void {
		global $wpdb;
		$now = time();
		$day = LocationDay::day( $this->location, $now );
		Tickets::insert(
			array(
				'location_id'    => $this->location,
				'queue_id'       => $this->queue,
				'service_id'     => $this->service,
				'day'            => $day,
				'number'         => 1,
				'code'           => 'A001',
				'type'           => TicketService::TYPE_GENERAL,
				'status'         => TicketService::STATUS_ISSUED,
				'name_encrypted' => '',
				'source'         => TicketService::SOURCE_ISSUER,
				'token_hash'     => hash( 'sha256', 'fake-token' ),
				'issued_at'      => $now,
			)
		);
		self::assertNull( Shift::closedUntil( $this->location, $now, array( $this->queue ) ), 'A ticket still waits.' );
		$wpdb->update( Schema::table( Schema::QUEUES ), array( 'closed_day' => $day ), array( 'id' => $this->queue ) );
		wp_cache_flush();
		self::assertNotNull( Shift::closedUntil( $this->location, $now, array( $this->queue ) ) );
	}

	public function test_a_pause_answers_the_desk_as_it_now_is(): void {
		$now = time();
		self::assertIsArray( Shift::choose( $this->operator, $this->desk, $now ) );
		$paused = Shift::pause( $this->operator, $now, self::reason() );
		self::assertIsArray( $paused );
		self::assertEmpty( $paused['is_open'] );
	}

	public function test_a_desk_released_by_a_close_is_released_only_from_its_operator_and_ends_the_pause(): void {
		$now  = time();
		$desk = Desks::find( $this->desk );
		self::assertIsArray( $desk );
		self::assertFalse( Shift::releaseClosed( array( 'opened_by' => $this->operator ) + $desk, $now ) );

		self::assertIsArray( Shift::choose( $this->operator, $this->desk, $now ) );
		self::assertIsArray( Shift::pause( $this->operator, $now, self::reason() ) );
		self::assertNotNull( Pauses::open( $this->operator, Shift::dayStart( $now, $this->location ) ) );
		$held = Desks::find( $this->desk );
		self::assertIsArray( $held );
		self::assertTrue( Shift::releaseClosed( $held, $now ) );
		self::assertNull( Pauses::open( $this->operator, Shift::dayStart( $now, $this->location ) ) );
		self::assertTrue( Shift::releasedByClose( $this->operator, $now ) );
	}

	public function test_a_desk_with_no_operator_is_not_released_from_the_first_account(): void {
		$now   = time();
		$admin = 1;
		update_user_meta(
			$admin,
			Shift::META,
			array(
				'desk' => $this->desk,
				'day'  => LocationDay::day( $this->location, $now ),
			)
		);
		global $wpdb;
		$wpdb->update( Schema::table( Schema::DESKS ), array( 'opened_by' => $admin ), array( 'id' => $this->desk ) );
		wp_cache_flush();
		$desk = Desks::find( $this->desk );
		self::assertIsArray( $desk );
		unset( $desk['opened_by'] );
		self::assertFalse( Shift::releaseClosed( $desk, $now ) );
	}
}
