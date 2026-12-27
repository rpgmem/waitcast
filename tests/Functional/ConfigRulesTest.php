<?php
/**
 * The panel configuration at its edges.
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Tests\Functional;

use WaitCast\Devices\Pairing;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WaitCast\Panel\Config;
use WP_UnitTestCase;

/**
 * What a panel's configuration (#912) reads and refuses at its edges: a
 * stored queue id of 0, or below 1, is left out, and a value that does not
 * fit is a 400 naming its setting.
 *
 * @covers \WaitCast\Panel\Config
 */
final class ConfigRulesTest extends WP_UnitTestCase {

	public function test_a_stored_queue_below_one_is_left_out(): void {
		$values = Config::of( array( 'settings' => (string) wp_json_encode( array( 'queues' => array( '0', '0.5', 3 ) ) ) ) );
		self::assertSame( array( 3 ), $values['queues'] );
	}

	public function test_a_value_that_does_not_fit_is_a_400_naming_its_setting(): void {
		$location = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$pairing  = Pairing::create( Devices::KIND_PANEL, $location, 'Hall', 1, time() );
		self::assertIsArray( $pairing );
		$claim = Pairing::claim( $pairing['code'], '', time() );
		self::assertIsArray( $claim );

		$refusal = Config::save( (int) $claim['device']['id'], array( 'layout' => 'fake-layout' ) );
		self::assertSame(
			array(
				'status' => 400,
				'key'    => 'layout',
			),
			$refusal->get_error_data()
		);
	}
}
