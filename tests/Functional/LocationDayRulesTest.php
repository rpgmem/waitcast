<?php
/**
 * A location's day at its edges, read directly.
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Tests\Functional;

use WaitCast\Model\LocationDay;
use WaitCast\Model\Locations;
use WP_UnitTestCase;

/**
 * What a location's day (#852) relies on at its edges: a turnover written
 * whole, every location held or late, and the closing filter's SQL with a
 * table prefix.
 *
 * @covers \WaitCast\Model\LocationDay
 */
final class LocationDayRulesTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		update_option( 'timezone_string', '' );
		update_option( 'gmt_offset', 0 );
	}

	public function test_a_turnover_is_the_whole_value(): void {
		self::assertTrue( LocationDay::valid( '04:15:00' ) );
		self::assertFalse( LocationDay::valid( '104:15:00' ), 'Nothing before it.' );
		self::assertFalse( LocationDay::valid( '04:15:001' ), 'Nothing after it.' );
	}

	public function test_every_location_before_its_turnover_is_held_and_late(): void {
		$first  = (int) Locations::insert(
			array(
				'name'         => 'Night shelter',
				'day_turnover' => '04:00',
			)
		);
		$second = (int) Locations::insert(
			array(
				'name'         => 'Kitchen',
				'day_turnover' => '06:00',
			)
		);
		Locations::insert( array( 'name' => 'Office' ) );
		$now = (int) strtotime( '2026-12-08 02:00:00 UTC' );

		self::assertSame(
			array(
				$first  => '2026-12-07',
				$second => '2026-12-07',
			),
			LocationDay::held( $now )
		);
		self::assertSame(
			array(
				$first  => '04:00:00',
				$second => '06:00:00',
			),
			LocationDay::late()
		);
	}

	public function test_the_closing_filter_names_every_column_with_its_prefix(): void {
		self::assertSame(
			array(
				'( t.day < %s AND NOT ( t.location_id IN (%d, %d) AND t.day >= %s ) )',
				array( '2026-12-08', 3, 5, '2026-12-07' ),
			),
			LocationDay::closedSql(
				'2026-12-08',
				array(
					3 => '2026-12-07',
					5 => '2026-12-07',
				),
				't.'
			)
		);
	}
}
