<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Model\Holidays;
use WaitCast\Model\Locations;
use WaitCast\Model\Queues;
use WaitCast\Model\Services;
use WaitCast\Queue\CallOrder;
use WaitCast\Queue\DailyJob;
use WaitCast\Queue\Tickets;
use WaitCast\Queue\TicketService;
use WaitCast\Queue\Turnover;
use WP_UnitTestCase;

/**
 * A location that turns over later than midnight has its day closed by a
 * run just after the turnover, not by the next night's (#522).
 *
 * @covers \WaitCast\Queue\Turnover
 * @covers \WaitCast\Queue\DailyJob
 * @covers \WaitCast\Queue\DayClose
 */
final class TurnoverTest extends WP_UnitTestCase {

	use ChangesCallOrder;

	/**
	 * Monday 2026-12-07, 10:00 UTC, the site's timezone in the tests.
	 */
	private const NOW = 1796637600;

	private int $location;
	private int $service;

	public function set_up(): void {
		parent::set_up();
		delete_option( Holidays::OPTION );
		wp_clear_scheduled_hook( Turnover::HOOK );
		$this->location = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$queue          = (int) Queues::insert( array( 'location_id' => $this->location, 'name' => 'Main' ) );
		$this->service  = (int) Services::insert( array( 'location_id' => $this->location, 'queue_id' => $queue, 'name' => 'Enrolment' ) );
	}

	public function tear_down(): void {
		wp_clear_scheduled_hook( Turnover::HOOK );
		parent::tear_down();
	}

	/**
	 * A moment on the site's clock (UTC in the tests).
	 *
	 * @param string $when `Y-m-d H:i`.
	 */
	private static function moment( string $when ): int {
		return (int) strtotime( $when . ':00 UTC' );
	}

	/**
	 * Turn a location over at a time.
	 *
	 * @param int    $location Location id.
	 * @param string $time     `H:i:s`.
	 */
	private static function turnAt( int $location, string $time ): void {
		self::assertTrue( Locations::update( $location, array( 'day_turnover' => $time ) ) );
	}

	public function test_a_late_turnover_carries_the_day_that_ended_onto_the_day_that_began(): void {
		self::turnAt( $this->location, '04:00:00' );
		$this->block( CallOrder::NORMAL, array( 'leftover' => Locations::LEFTOVER_CARRY ) );
		$issued = TicketService::issue( $this->service, TicketService::TYPE_GENERAL, 'Ana Silva', TicketService::SOURCE_ISSUER, array(), self::NOW );
		self::assertIsArray( $issued );
		$id = (int) $issued['ticket']['id'];

		// The nightly run comes before the turnover: the Monday is still open.
		self::assertSame( 0, DailyJob::run( self::moment( '2026-12-08 00:15' ) )['carried'] );
		self::assertSame( '2026-12-07', Tickets::find( $id )['day'] );

		// The run after the turnover carries it onto the Tuesday that began.
		Turnover::plan( self::moment( '2026-12-08 00:15' ) );
		$due = wp_next_scheduled( Turnover::HOOK );
		self::assertSame( self::moment( '2026-12-08 04:05' ), $due );
		self::assertSame( 1, Turnover::runAt( (int) $due )['carried'] );
		$ticket = Tickets::find( $id );
		self::assertSame( '2026-12-08', $ticket['day'] );
		self::assertSame( TicketService::STATUS_ISSUED, $ticket['status'] );

		// The run planned the next turnover, and the Tuesday's own run keeps it.
		self::assertSame( self::moment( '2026-12-09 04:05' ), wp_next_scheduled( Turnover::HOOK ) );
		self::assertSame( 0, DailyJob::run( self::moment( '2026-12-09 00:15' ) )['carried'] );
		self::assertSame( TicketService::STATUS_ISSUED, Tickets::find( $id )['status'] );
	}

	public function test_with_every_location_at_midnight_nothing_is_planned(): void {
		self::assertNull( Turnover::next( self::NOW ) );
		Turnover::plan( self::NOW );
		self::assertFalse( wp_next_scheduled( Turnover::HOOK ) );
	}

	public function test_the_next_run_is_the_earliest_late_turnover_after_its_delay(): void {
		$annex = (int) Locations::insert( array( 'name' => 'Annex' ) );
		self::turnAt( $this->location, '04:00:00' );
		self::turnAt( $annex, '06:30:00' );

		self::assertSame( self::moment( '2026-12-08 04:05' ), Turnover::next( self::moment( '2026-12-08 00:15' ) ) );
		// A day that began less than the delay ago is still to be run.
		self::assertSame( self::moment( '2026-12-08 04:05' ), Turnover::next( self::moment( '2026-12-08 04:02' ) ) );
		self::assertSame( self::moment( '2026-12-08 06:35' ), Turnover::next( self::moment( '2026-12-08 04:05' ) ) );
		self::assertSame( self::moment( '2026-12-09 04:05' ), Turnover::next( self::moment( '2026-12-08 06:35' ) ) );
		self::assertSame( Turnover::DELAY, 5 * MINUTE_IN_SECONDS );
	}

	public function test_planning_again_keeps_the_event_and_a_changed_turnover_moves_it(): void {
		self::turnAt( $this->location, '04:00:00' );
		Turnover::plan( self::moment( '2026-12-08 00:15' ) );
		$event = wp_get_scheduled_event( Turnover::HOOK );
		self::assertNotFalse( $event );
		$writes = 0;
		$count  = static function ( $pre ) use ( &$writes ) {
			++$writes;
			return $pre;
		};
		add_filter( 'pre_schedule_event', $count );
		add_filter( 'pre_clear_scheduled_hook', $count );
		Turnover::plan( self::moment( '2026-12-08 01:00' ) );
		remove_filter( 'pre_schedule_event', $count );
		remove_filter( 'pre_clear_scheduled_hook', $count );
		self::assertSame( 0, $writes, 'Planning the same moment again writes nothing.' );
		self::assertEquals( $event, wp_get_scheduled_event( Turnover::HOOK ) );

		self::turnAt( $this->location, '05:00:00' );
		Turnover::plan( self::moment( '2026-12-08 01:00' ) );
		self::assertSame( self::moment( '2026-12-08 05:05' ), wp_next_scheduled( Turnover::HOOK ) );

		self::turnAt( $this->location, '00:00:00' );
		Turnover::plan( self::moment( '2026-12-08 01:00' ) );
		self::assertFalse( wp_next_scheduled( Turnover::HOOK ) );
	}

	public function test_a_location_written_in_a_request_is_planned_again_at_its_end(): void {
		Turnover::flush();
		self::turnAt( $this->location, '04:00:00' );
		self::assertFalse( wp_next_scheduled( Turnover::HOOK ) );
		Turnover::flush();
		self::assertSame( Turnover::next( time() ), wp_next_scheduled( Turnover::HOOK ) );

		// The change is planned once: a later end with no change plans nothing.
		wp_clear_scheduled_hook( Turnover::HOOK );
		Turnover::flush();
		self::assertFalse( wp_next_scheduled( Turnover::HOOK ) );

		// Another table's change plans nothing.
		wp_clear_scheduled_hook( Turnover::HOOK );
		Queues::insert( array( 'location_id' => $this->location, 'name' => 'Second' ) );
		Turnover::flush();
		self::assertFalse( wp_next_scheduled( Turnover::HOOK ) );

		// A deleted location takes its turnover with it.
		Locations::update( $this->location, array( 'name' => 'Reception' ) );
		Turnover::flush();
		self::assertNotFalse( wp_next_scheduled( Turnover::HOOK ) );
		Locations::delete( $this->location );
		Turnover::flush();
		self::assertFalse( wp_next_scheduled( Turnover::HOOK ) );
	}

	public function test_the_nightly_run_restores_a_lost_chain_and_the_event_runs_the_job(): void {
		self::turnAt( $this->location, '04:00:00' );
		wp_clear_scheduled_hook( Turnover::HOOK );
		self::assertSame( 20, has_action( DailyJob::HOOK, array( Turnover::class, 'replan' ) ) );
		Turnover::replan();
		self::assertSame( Turnover::next( time() ), wp_next_scheduled( Turnover::HOOK ) );

		self::assertSame( 10, has_action( Turnover::HOOK, array( Turnover::class, 'handle' ) ) );
		wp_clear_scheduled_hook( Turnover::HOOK );
		Turnover::handle();
		self::assertSame( Turnover::next( time() ), wp_next_scheduled( Turnover::HOOK ) );

		Turnover::unschedule();
		self::assertFalse( wp_next_scheduled( Turnover::HOOK ) );
	}
}
