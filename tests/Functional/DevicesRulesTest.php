<?php
/**
 * Devices at their edges, read directly.
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Tests\Functional;

use WaitCast\Devices\Pairing;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WP_UnitTestCase;

/**
 * What a device (#864) relies on at its edges: settings measured in
 * characters up to their limit, and the public view of a row, typed and
 * defaulted.
 *
 * @covers \WaitCast\Model\Devices
 */
final class DevicesRulesTest extends WP_UnitTestCase {

	public function test_settings_are_measured_in_characters_up_to_their_limit(): void {
		$location = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$pairing  = Pairing::create( Devices::KIND_PANEL, $location, 'Screen', 1, time() );
		self::assertIsArray( $pairing );
		$claim = Pairing::claim( $pairing['code'], '', time() );
		self::assertIsArray( $claim );
		$id     = (int) $claim['device']['id'];
		$before = Devices::find( $id )['settings'];

		$accents = str_repeat( 'ç', 1001 );
		self::assertTrue( Devices::swapSettings( $id, $before, $accents ), 'Two bytes each, a thousand and one characters.' );
		$full = str_repeat( 'a', 2000 );
		self::assertTrue( Devices::swapSettings( $id, $accents, $full ), 'Exactly the limit.' );
		self::assertFalse( Devices::swapSettings( $id, $full, $full . 'a' ), 'One past it.' );
	}

	public function test_a_public_row_is_typed_and_defaulted(): void {
		self::assertSame(
			array(
				'id'          => 7,
				'location_id' => 3,
				'kind'        => 'panel',
				'label'       => 'Screen',
				'paired_at'   => 10,
				'rotated_at'  => 20,
				'revoked_at'  => 30,
			),
			Devices::public(
				array(
					'id'          => '7',
					'location_id' => '3',
					'kind'        => 'panel',
					'label'       => 'Screen',
					'paired_at'   => '10',
					'rotated_at'  => '20',
					'revoked_at'  => '30',
					'token_hash'  => 'fake-hash',
				)
			)
		);
		self::assertSame(
			array(
				'id'          => 0,
				'location_id' => 0,
				'kind'        => '',
				'label'       => '',
				'paired_at'   => 0,
				'rotated_at'  => 0,
				'revoked_at'  => null,
			),
			Devices::public( array() )
		);
	}
}
