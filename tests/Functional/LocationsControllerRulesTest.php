<?php
/**
 * The locations route at its edges.
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Model\Locations;
use WaitCast\Rest\DevicesController;
use WaitCast\Rest\LocationsController;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * What the locations route (#886) relies on: either capability opens it,
 * and each location is answered as its id, name and state only.
 *
 * @covers \WaitCast\Rest\LocationsController
 */
final class LocationsControllerRulesTest extends WP_UnitTestCase {

	public function test_either_capability_reads_the_locations_as_id_name_and_state(): void {
		do_action( 'rest_api_init', rest_get_server() );
		$id = (int) Locations::insert( array( 'name' => 'Reception' ) );
		foreach ( array( Roles::MANAGE_CONTENT, Roles::MANAGE_DEVICES ) as $capability ) {
			$user = self::factory()->user->create( array( 'role' => 'subscriber' ) );
			get_user_by( 'id', $user )->add_cap( $capability );
			wp_set_current_user( $user );
			$answer = rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/' . DevicesController::NAMESPACE . LocationsController::ROUTE ) );
			self::assertSame( 200, $answer->get_status(), $capability );
			self::assertSame(
				array(
					array(
						'id'     => $id,
						'name'   => 'Reception',
						'active' => true,
					),
				),
				$answer->get_data()
			);
		}
	}
}
