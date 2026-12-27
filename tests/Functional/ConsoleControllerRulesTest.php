<?php
/**
 * The console's ticket answer at its edges.
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Model\Desks;
use WaitCast\Model\Locations;
use WaitCast\Model\Queues;
use WaitCast\Model\Services;
use WaitCast\Rest\DevicesController;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * What a ticket issued at the console (#872) answers: its code as the
 * operator's own sector reads it, without the sector, and an answer no
 * cache keeps.
 *
 * @covers \WaitCast\Rest\ConsoleController
 */
final class ConsoleControllerRulesTest extends WP_UnitTestCase {

	/**
	 * Dispatch to the console.
	 *
	 * @param array<string, mixed> $params Parameters.
	 */
	private static function call( string $route, array $params = array() ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/' . DevicesController::NAMESPACE . '/console' . $route );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}
		return rest_get_server()->dispatch( $request );
	}

	public function test_a_ticket_answers_its_short_code_and_no_store(): void {
		Roles::sync();
		do_action( 'rest_api_init', rest_get_server() );
		$location = (int) Locations::insert(
			array(
				'name'      => 'Head office',
				'code_mode' => Locations::CODE_SECTOR,
			)
		);
		$queue    = (int) Queues::insert(
			array(
				'location_id' => $location,
				'name'        => 'Human resources',
			)
		);
		$service  = (int) Services::insert(
			array(
				'location_id' => $location,
				'queue_id'    => $queue,
				'name'        => 'Holidays',
			)
		);
		$desk     = (int) Desks::insert(
			array(
				'location_id' => $location,
				'label'       => 'Desk 1',
			)
		);
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::OPERATOR ) ) );
		self::assertSame( 200, self::call( '/desk', array( 'desk' => $desk ) )->get_status() );

		$issued = self::call(
			'/tickets',
			array(
				'service' => $service,
				'type'    => 'general',
				'name'    => 'Rui Lima',
			)
		);
		self::assertSame( 201, $issued->get_status() );
		self::assertSame( 'no-store', $issued->get_headers()['Cache-Control'] ?? '' );
		self::assertSame( '001', $issued->get_data()['issued']['code'] );
	}
}
