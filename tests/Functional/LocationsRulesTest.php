<?php
/**
 * A location's coordinates at their edges.
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Tests\Functional;

use WaitCast\Model\Locations;
use WP_UnitTestCase;

/**
 * What a location's coordinates (#882) take: the poles and the date line
 * themselves, and no half pair.
 *
 * @covers \WaitCast\Model\Locations
 */
final class LocationsRulesTest extends WP_UnitTestCase {

	public function test_the_poles_and_the_date_line_are_coordinates(): void {
		self::assertIsInt(
			Locations::insert(
				array(
					'name'      => 'North pole',
					'latitude'  => '90',
					'longitude' => '-180',
				)
			)
		);
	}

	public function test_half_a_pair_is_no_coordinates(): void {
		self::assertNull( Locations::coordinates( array( 'latitude' => '-23.5' ) ) );
		self::assertNull( Locations::coordinates( array( 'longitude' => '-46.6' ) ) );
		self::assertSame(
			array(
				'latitude'  => -23.5,
				'longitude' => -46.6,
			),
			Locations::coordinates(
				array(
					'latitude'  => '-23.5',
					'longitude' => '-46.6',
				)
			)
		);
	}
}
