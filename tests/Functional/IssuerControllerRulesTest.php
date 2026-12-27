<?php
/**
 * The issuer routes' arguments, read off the server.
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Tests\Functional;

use WaitCast\Devices\DeviceAuth;
use WaitCast\Devices\Pairing;
use WaitCast\Issuer\Printing;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WaitCast\Rest\DevicesController;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * What the issuer's routes (#862) take: the types, lengths and minimums
 * of their arguments, which the REST server checks before any callback
 * runs, and a setup code typed with spaces around it.
 *
 * @covers \WaitCast\Rest\IssuerController
 */
final class IssuerControllerRulesTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		do_action( 'rest_api_init', rest_get_server() );
	}

	/**
	 * A route's arguments, by method.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function args( string $route, string $method = 'POST' ): array {
		foreach ( rest_get_server()->get_routes()[ '/' . DevicesController::NAMESPACE . $route ] ?? array() as $handler ) {
			if ( isset( $handler['methods'][ $method ] ) ) {
				return $handler['args'] ?? array();
			}
		}
		self::fail( $method . ' ' . $route . ' is not registered.' );
	}

	/**
	 * One schema key of each argument.
	 *
	 * @param array<string, array<string, mixed>> $args The arguments.
	 * @return array<string, mixed>
	 */
	private static function each( array $args, string $key ): array {
		return array_map( static fn( array $arg ): mixed => $arg[ $key ] ?? null, $args );
	}

	public function test_a_ticket_s_arguments(): void {
		$args = self::args( '/issuer/tickets' );
		self::assertSame( 1, $args['service']['minimum'] );
		self::assertSame( 200, $args['name']['maxLength'] );
		self::assertSame( 10, $args['tier']['maxLength'] );
		self::assertSame(
			array(
				'email'    => 200,
				'document' => 40,
				'photo'    => 1500000,
				'mismatch' => null,
			),
			array_intersect_key( self::each( $args, 'maxLength' ), array_flip( array( 'email', 'document', 'photo', 'mismatch' ) ) )
		);
		self::assertSame( 'string', $args['email']['type'] );
		self::assertSame( 200, self::args( '/issuer/access' )['name']['maxLength'] );
		self::assertSame( 40, self::args( '/issuer/access/lookup' )['document']['maxLength'] );
	}

	public function test_a_booking_s_arguments(): void {
		$code = self::args( '/issuer/booking' )['code'];
		self::assertSame( array( 'string', 1, 500, true ), array( $code['type'] ?? null, $code['minLength'], $code['maxLength'], $code['required'] ) );
		$ticket = self::args( '/issuer/booking/ticket' );
		self::assertSame( array( 'string', 500 ), array( $ticket['code']['type'] ?? null, $ticket['code']['maxLength'] ) );
		self::assertSame( array( 'integer', 1 ), array( $ticket['service']['type'] ?? null, $ticket['service']['minimum'] ) );
		self::assertSame( 'string', self::args( '/issuer/printer/setup' )['code']['type'] ?? null );
		self::assertSame( 'string', self::args( '/issuer/printer/test' )['request']['type'] ?? null );
		self::assertTrue( self::args( '/issuer/printer/test' )['result']['required'] );
	}

	public function test_a_calendar_s_arguments(): void {
		$book = self::args( '/issuer/book' );
		self::assertSame( array( 3, 62, true ), array( $book['calendar']['minLength'], $book['calendar']['maxLength'], $book['calendar']['required'] ) );
		self::assertSame( array( 'string', 40 ), array( $book['slot']['type'] ?? null, $book['slot']['maxLength'] ) );
		self::assertSame( array( 'string', 20 ), array( $book['document']['type'] ?? null, $book['document']['maxLength'] ) );
		self::assertSame( 'string', $book['email']['type'] ?? null );
		self::assertSame( 3, self::args( '/issuer/book/days', 'GET' )['calendar']['minLength'] ?? null );
	}

	public function test_a_setup_code_is_read_without_the_spaces_around_it(): void {
		$location = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$pairing  = Pairing::create( Devices::KIND_ISSUER, $location, 'Entrance', 1, time() );
		self::assertIsArray( $pairing );
		$claim = Pairing::claim( $pairing['code'], '203.0.113.7', time() );
		self::assertIsArray( $claim );
		$made = Printing::setup( (int) $claim['device']['id'], time() );
		self::assertIsArray( $made );

		$request = new WP_REST_Request( 'POST', '/' . DevicesController::NAMESPACE . '/issuer/printer/setup' );
		$request->set_param( 'code', ' ' . $made['code'] . ' ' );
		$request->set_header( DeviceAuth::HEADER, $claim['token'] );
		self::assertSame( array( 'ok' => true ), rest_get_server()->dispatch( $request )->get_data() );
	}
}
