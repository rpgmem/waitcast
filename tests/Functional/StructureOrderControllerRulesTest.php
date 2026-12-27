<?php
/**
 * The order route's arguments and a queue's partial order.
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Model\Locations;
use WaitCast\Model\Queues;
use WaitCast\Model\Services;
use WaitCast\Rest\DevicesController;
use WaitCast\Rest\StructureOrderController;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * What the order route (#870) relies on: the schema of its arguments, and
 * a queue's order that names some of its services, or one twice, while
 * another location has services of its own.
 *
 * @covers \WaitCast\Rest\StructureOrderController
 */
final class StructureOrderControllerRulesTest extends WP_UnitTestCase {

	private int $location;

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		do_action( 'rest_api_init', rest_get_server() );
		$this->location = (int) Locations::insert( array( 'name' => 'Reception' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::MANAGER ) ) );
	}

	/**
	 * A service of a queue at a position.
	 */
	private static function service( int $location, int $queue, string $name, int $position ): int {
		return (int) Services::insert(
			array(
				'location_id' => $location,
				'queue_id'    => $queue,
				'name'        => $name,
				'position'    => $position,
			)
		);
	}

	/**
	 * Post an order for this test's location.
	 *
	 * @param array<string, mixed> $body The body.
	 */
	private function order( array $body ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/' . DevicesController::NAMESPACE . '/locations/' . $this->location . '/order' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( $body ) );
		return rest_do_request( $request );
	}

	public function test_the_route_s_arguments(): void {
		$args = rest_get_server()->get_routes()[ '/' . DevicesController::NAMESPACE . StructureOrderController::ROUTE ][0]['args'];
		self::assertSame(
			array(
				'kind'  => array( 'string', true, null, null ),
				'queue' => array( 'integer', false, 0, 0 ),
				'ids'   => array( 'array', true, null, null ),
			),
			array_map(
				static fn( array $arg ): array => array( $arg['type'] ?? null, $arg['required'] ?? false, $arg['minimum'] ?? null, $arg['default'] ?? null ),
				$args
			)
		);
	}

	public function test_a_queue_s_order_fills_in_what_it_leaves_out_and_counts_a_repeat_once(): void {
		$front = (int) Queues::insert(
			array(
				'location_id' => $this->location,
				'name'        => 'Front',
			)
		);
		$back  = (int) Queues::insert(
			array(
				'location_id' => $this->location,
				'name'        => 'Back',
			)
		);
		$annex = (int) Locations::insert( array( 'name' => 'Annex' ) );
		$there = (int) Queues::insert(
			array(
				'location_id' => $annex,
				'name'        => 'Annex queue',
			)
		);
		self::service( $annex, $there, 'Elsewhere', 0 );
		$a = self::service( $this->location, $front, 'A', 1 );
		$x = self::service( $this->location, $back, 'X', 2 );
		$b = self::service( $this->location, $front, 'B', 3 );
		$c = self::service( $this->location, $front, 'C', 4 );

		$answer = $this->order(
			array(
				'kind'  => 'services',
				'queue' => $front,
				'ids'   => array( $c, $c ),
			)
		);
		self::assertSame( 200, $answer->get_status() );
		self::assertSame( array( $c, $x, $a, $b ), $answer->get_data(), 'C goes first once; A and B follow in their order; X keeps its place; the annex is not touched.' );
	}

	public function test_a_service_of_another_queue_is_a_bad_request(): void {
		$front = (int) Queues::insert(
			array(
				'location_id' => $this->location,
				'name'        => 'Front',
			)
		);
		$back  = (int) Queues::insert(
			array(
				'location_id' => $this->location,
				'name'        => 'Back',
			)
		);
		self::service( $this->location, $front, 'A', 0 );
		$x = self::service( $this->location, $back, 'X', 1 );

		$answer = $this->order(
			array(
				'kind'  => 'services',
				'queue' => $front,
				'ids'   => array( $x ),
			)
		);
		self::assertSame( 400, $answer->get_status() );
		self::assertSame( 'waitcast_invalid', $answer->get_data()['code'] ?? '' );
	}
}
