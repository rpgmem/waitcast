<?php
/**
 * The end of a location's day at its edges.
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Admin\LocationDayEnd;
use WaitCast\Model\Holidays;
use WaitCast\Model\Locations;
use WaitCast\Model\OpeningHours;
use WaitCast\Model\Queues;
use WaitCast\Queue\DayClose;
use WP_UnitTestCase;

/**
 * What the Now card's day end (#931) answers at its edges: each action
 * reaches its own step and an unknown one none; a location lists its own
 * queues only; an issuing location says until when, a closed one when it
 * opens; an endless queue is skipped and the next one kept; a pending
 * close counts down exactly; a close and an undo posted without a queue
 * reach the location; and a save with nothing posted writes nothing.
 *
 * @covers \WaitCast\Admin\LocationDayEnd
 */
final class LocationDayEndRulesTest extends WP_UnitTestCase {

	use SiteClockAtNoon;

	private int $location;
	private int $manager;

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		delete_option( Holidays::OPTION );
		$this->siteClockAtNoon();
		$this->location = (int) Locations::insert( array( 'name' => 'Reception' ) );
		Queues::insert(
			array(
				'location_id' => $this->location,
				'name'        => 'Main',
			)
		);
		$this->manager = self::factory()->user->create( array( 'role' => Roles::MANAGER ) );
		wp_set_current_user( $this->manager );
	}

	public function tear_down(): void {
		wp_unschedule_hook( DayClose::HOOK );
		parent::tear_down();
	}

	/**
	 * Hours on every day of the week.
	 *
	 * @param int    $location Location id.
	 * @param string $opens    Opening.
	 * @param string $last     Last issue.
	 * @param string $closes   Closing.
	 * @param int    $queue    The queue whose own hours these are, or 0.
	 */
	private function hours( int $location, string $opens, string $last, string $closes, int $queue = 0 ): void {
		for ( $day = 0; $day < 7; $day++ ) {
			$row = array(
				'location_id' => $location,
				'weekday'     => $day,
				'opens'       => $opens,
				'closes'      => $closes,
				'last_issue'  => $last,
			);
			if ( $queue > 0 ) {
				$row['queue_id'] = $queue;
			}
			OpeningHours::insert( $row );
		}
	}

	public function test_each_action_reaches_its_own_step(): void {
		$this->hours( $this->location, '08:00', '16:30', '17:00' );
		$errors = array();
		self::assertNull( LocationDayEnd::process( 'fake-action', $this->location, array(), $errors ) );
		self::assertNull( DayClose::pending( $this->location ) );

		$closed = LocationDayEnd::process( 'close_day', $this->location, array( 'mode' => '' ), $errors );
		self::assertIsString( $closed );
		self::assertStringContainsString( 'done=day-closing', $closed );
		self::assertNotNull( DayClose::pending( $this->location ), 'No queue posted is the location.' );

		$undone = LocationDayEnd::process( 'undo_close', $this->location, array(), $errors );
		self::assertIsString( $undone );
		self::assertStringContainsString( 'done=day-undone', $undone );
		self::assertNull( DayClose::pending( $this->location ) );
		self::assertSame( array(), $errors );
	}

	public function test_a_location_lists_its_own_queues_only(): void {
		$annex = (int) Locations::insert( array( 'name' => 'Annex' ) );
		Queues::insert(
			array(
				'location_id' => $annex,
				'name'        => 'Side',
			)
		);
		Queues::insert(
			array(
				'location_id' => $annex,
				'name'        => 'Back',
			)
		);
		self::assertSame( array(), LocationDayEnd::now( $this->location, time() )['queues'] );
	}

	public function test_an_issuing_location_says_until_when_and_a_closed_one_when_it_opens(): void {
		$this->hours( $this->location, '08:00', '16:30', '17:00' );
		$open = LocationDayEnd::now( $this->location, time() );
		self::assertTrue( $open['issuing'] );
		self::assertNull( $open['next'] );
		self::assertIsInt( $open['until'] );

		$late = (int) Locations::insert( array( 'name' => 'Late' ) );
		$this->hours( $late, '20:00', '21:30', '22:00' );
		$shut = LocationDayEnd::now( $late, time() );
		self::assertFalse( $shut['issuing'] );
		self::assertIsInt( $shut['next'] );
		self::assertNull( $shut['until'] );
	}

	public function test_an_endless_queue_is_skipped_and_the_next_one_kept(): void {
		$own = (int) Queues::insert(
			array(
				'location_id' => $this->location,
				'name'        => 'Finance',
			)
		);
		self::assertTrue( Queues::update( $own, array( 'own_hours' => true ) ) );
		$this->hours( $this->location, '08:00', '16:30', '17:00', $own );
		self::assertSame( array( $own ), array_column( LocationDayEnd::closing( $this->location, $this->manager, time() ), 'queue' ) );
	}

	public function test_a_pending_close_counts_down_exactly(): void {
		$this->hours( $this->location, '08:00', '16:30', '17:00' );
		$errors = array();
		self::assertIsString( LocationDayEnd::process( 'close_day', $this->location, array( 'mode' => Locations::LEFTOVER_CARRY ), $errors ) );
		$at = DayClose::pending( $this->location )['at'] ?? 0;
		self::assertGreaterThan( 0, $at );
		self::assertSame(
			array(
				'mode'         => Locations::LEFTOVER_CARRY,
				'seconds_left' => DayClose::UNDO_SECONDS - 3,
			),
			LocationDayEnd::closing( $this->location, $this->manager, $at + 3 )[0]['pending']
		);
		self::assertSame( 0, LocationDayEnd::closing( $this->location, $this->manager, $at + DayClose::UNDO_SECONDS + 5 )[0]['pending']['seconds_left'] );
	}

	public function test_a_save_with_nothing_posted_writes_nothing(): void {
		$errors = array();
		LocationDayEnd::save( $this->location, array(), $errors );
		self::assertSame( array(), $errors );
	}
}
