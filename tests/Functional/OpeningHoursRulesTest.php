<?php
/**
 * Opening hours at their edges, read directly.
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Tests\Functional;

use WaitCast\Model\Closures;
use WaitCast\Model\Locations;
use WaitCast\Model\OpeningHours;
use WaitCast\Model\Queues;
use WP_UnitTestCase;

/**
 * What opening hours (#856) rely on at their edges: a queue closed early
 * leaves the others to answer, the end of issuing is that of the queues
 * issuing now, a day over once its queue was closed, a location's
 * "endless" asked of the location, and the earliest opening to the minute.
 *
 * @covers \WaitCast\Model\OpeningHours
 */
final class OpeningHoursRulesTest extends WP_UnitTestCase {

	private const MONDAY = '2026-12-07';

	private int $location;

	private int $morning;

	private int $afternoon;

	public function set_up(): void {
		parent::set_up();
		update_option( 'timezone_string', '' );
		update_option( 'gmt_offset', 0 );
		$this->location  = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$this->morning   = $this->queue( 'Morning', '08:00', '11:30', '12:00' );
		$this->afternoon = $this->queue( 'Afternoon', '14:00', '17:00', '17:30' );
	}

	/**
	 * A queue with its own hours every day.
	 */
	private function queue( string $name, string $opens, string $last, string $closes, int $location = 0 ): int {
		$location = $location > 0 ? $location : $this->location;
		$queue    = (int) Queues::insert(
			array(
				'location_id' => $location,
				'name'        => $name,
				'own_hours'   => true,
			)
		);
		for ( $day = 0; $day <= 6; $day++ ) {
			OpeningHours::insert(
				array(
					'location_id' => $location,
					'queue_id'    => $queue,
					'weekday'     => $day,
					'opens'       => $opens,
					'last_issue'  => $last,
					'closes'      => $closes,
				)
			);
		}
		return $queue;
	}

	/**
	 * A moment of the Monday.
	 */
	private static function moment( string $time ): int {
		return (int) strtotime( self::MONDAY . ' ' . $time . ' UTC' );
	}

	/**
	 * Close a queue's working day by hand.
	 */
	private function shut( int $queue ): void {
		self::assertTrue( Queues::beginClose( $queue, self::MONDAY, Locations::LEFTOVER_DISCARD, 1, self::moment( '07:00' ) ) );
	}

	public function test_a_queue_closed_early_leaves_the_next_one_to_answer(): void {
		$this->shut( $this->morning );
		self::assertTrue( OpeningHours::issuing( $this->location, self::moment( '15:00' ) ) );
		self::assertSame( OpeningHours::PHASE_AFTER, OpeningHours::phase( $this->location, self::moment( '17:10' ) ) );
		self::assertTrue( OpeningHours::attended( $this->location, self::moment( '15:00' ), null, 0 ) );
	}

	public function test_issuing_ends_with_the_queues_issuing_now(): void {
		self::assertSame( self::moment( '11:30' ), OpeningHours::issuingUntil( $this->location, self::moment( '09:00' ) ) );
		self::assertSame( self::moment( '11:30' ), OpeningHours::issuingUntil( $this->location, self::moment( '08:00' ) ), 'From the opening itself.' );
	}

	public function test_a_queue_closed_by_hand_is_over_inside_its_hours(): void {
		$this->shut( $this->morning );
		self::assertTrue( OpeningHours::dayOver( $this->location, self::moment( '09:00' ), $this->morning ) );
	}

	public function test_a_location_whose_queues_all_keep_hours_is_not_endless(): void {
		self::assertFalse( OpeningHours::endless( $this->location ) );
		self::assertFalse( OpeningHours::endless( $this->location, 0 ) );
	}

	public function test_hours_that_never_stop_are_attended_through_a_queue_of_their_own(): void {
		$location = (int) Locations::insert( array( 'name' => 'Annex' ) );
		Queues::insert(
			array(
				'location_id' => $location,
				'name'        => 'Desk',
			)
		);
		$this->queue( 'Night', '00:30', '05:00', '06:00', $location );
		Closures::insert(
			array(
				'location_id' => $location,
				'day'         => self::MONDAY,
			)
		);
		self::assertTrue( OpeningHours::attended( $location, self::moment( '22:00' ), null, 3 * HOUR_IN_SECONDS ), 'Tuesday night opens within the margin.' );
	}

	public function test_the_earliest_opening_is_to_the_minute(): void {
		$location = (int) Locations::insert( array( 'name' => 'Annex' ) );
		$this->queue( 'Early', '08:30', '11:00', '12:00', $location );
		$this->queue( 'Late', '10:00', '11:00', '12:00', $location );
		self::assertSame( self::moment( '08:30' ), OpeningHours::opensAt( $location, self::MONDAY ) );
	}
}
