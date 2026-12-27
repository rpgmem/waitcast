<?php
/**
 * The operator pauses at their edges.
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Tests\Functional;

use WaitCast\Console\Pauses;
use WaitCast\Model\Locations;
use WP_UnitTestCase;

/**
 * What the pauses (#959) answer at their edges: a pause read back with
 * its types, its reason's words kept; and the daily job ending every
 * pause of a past day while a pause of the location's current day stays
 * open.
 *
 * @covers \WaitCast\Console\Pauses
 */
final class PausesRulesTest extends WP_UnitTestCase {

	private const NOW = 1796637600;

	private int $location;

	public function set_up(): void {
		parent::set_up();
		$this->location = (int) Locations::insert( array( 'name' => 'Reception' ) );
	}

	public function test_a_pause_reads_back_with_its_types_and_its_reason_s_words(): void {
		Pauses::start( 7, $this->location, 3, 'lunch', 'Lunch break', self::NOW );
		$open = Pauses::openAt( $this->location, self::NOW - 60 );
		self::assertCount( 1, $open );
		self::assertSame(
			array(
				'user_id'      => 7,
				'location_id'  => $this->location,
				'desk_id'      => 3,
				'reason'       => 'lunch',
				'reason_label' => 'Lunch break',
				'started_at'   => self::NOW,
				'ended_at'     => null,
			),
			array_diff_key( $open[0], array( 'id' => true ) )
		);
		self::assertIsInt( $open[0]['id'] );
		self::assertSame( $open[0], Pauses::open( 7, self::NOW - 60 ) );
	}

	public function test_the_daily_job_ends_every_pause_of_a_past_day_only(): void {
		Pauses::start( 7, $this->location, 3, 'lunch', 'Lunch', self::NOW - DAY_IN_SECONDS );
		Pauses::start( 8, $this->location, 4, 'lunch', 'Lunch', self::NOW - DAY_IN_SECONDS );
		Pauses::start( 9, $this->location, 5, 'lunch', 'Lunch', self::NOW - 60 );
		self::assertSame( 2, Pauses::endStale( self::NOW ) );
		self::assertNotNull( Pauses::open( 9, 0 ), 'A pause of the location\'s day stays open.' );
		self::assertNull( Pauses::open( 7, 0 ) );
	}
}
