<?php
/**
 * The alert routes' arguments, read off the server.
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Tests\Functional;

use ReflectionMethod;
use WaitCast\Rest\AlertsController;
use WaitCast\Rest\DevicesController;
use WP_UnitTestCase;

/**
 * What the message and emergency routes (#866) take: the types and
 * requirements of their arguments, which the REST server checks before
 * any callback runs, and the ids a request names.
 *
 * @covers \WaitCast\Rest\AlertsController
 */
final class AlertsControllerRulesTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		do_action( 'rest_api_init', rest_get_server() );
	}

	/**
	 * A route's POST arguments, each reduced to its type and requirement.
	 *
	 * @return array<string, array{0: mixed, 1: mixed}>
	 */
	private static function args( string $route ): array {
		foreach ( rest_get_server()->get_routes()[ '/' . DevicesController::NAMESPACE . $route ] ?? array() as $handler ) {
			if ( isset( $handler['methods']['POST'] ) ) {
				return array_map(
					static fn( array $arg ): array => array( $arg['type'] ?? null, $arg['required'] ?? false ),
					$handler['args'] ?? array()
				);
			}
		}
		self::fail( 'POST ' . $route . ' is not registered.' );
	}

	public function test_a_message_s_arguments(): void {
		self::assertSame(
			array(
				'panels'  => array( 'array', true ),
				'title'   => array( 'string', true ),
				'body'    => array( 'string', false ),
				'minutes' => array( 'integer', true ),
				'source'  => array( 'string', false ),
			),
			self::args( '/messages' )
		);
	}

	public function test_an_emergency_s_arguments(): void {
		self::assertSame(
			array(
				'everywhere' => array( 'boolean', false ),
				'locations'  => array( 'array', false ),
				'panels'     => array( 'array', false ),
				'level'      => array( 'string', true ),
				'title'      => array( 'string', true ),
				'body'       => array( 'string', false ),
				'minutes'    => array( 'integer', true ),
			),
			self::args( '/emergencies' )
		);
	}

	public function test_a_request_names_only_positive_ids_as_a_list(): void {
		self::assertSame(
			array( 3, 5 ),
			( new ReflectionMethod( AlertsController::class, 'ids' ) )->invoke( null, array( '3', '0', '-1', '5' ) )
		);
	}
}
