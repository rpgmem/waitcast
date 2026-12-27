<?php
/**
 * The console's access route at its edges.
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Identity;
use WaitCast\Access\Roles;
use WaitCast\Console\OperatorLocations;
use WaitCast\Devices\Pairing;
use WaitCast\Issuer\Purpose;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WaitCast\Rest\DevicesController;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * What the console's access route (#868) relies on: the schema of an
 * entry, which stations it lists and in what shape, and the answers it
 * gives.
 *
 * @covers \WaitCast\Rest\AccessController
 */
final class AccessControllerRulesTest extends WP_UnitTestCase {

	private const CPF = '529.982.247-25';

	public function set_up(): void {
		parent::set_up();
		remove_all_filters( Identity::FILTER );
		add_filter( Identity::FILTER, static fn(): int => Identity::API );
		do_action( 'rest_api_init', rest_get_server() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::OPERATOR ) ) );
	}

	public function tear_down(): void {
		remove_all_filters( Identity::FILTER );
		parent::tear_down();
	}

	/**
	 * A paired device, given a purpose when it is an issuer.
	 */
	private static function device( string $kind, int $location, string $label, string $purpose = '' ): int {
		$pairing = Pairing::create( $kind, $location, $label, 1, time() );
		self::assertIsArray( $pairing );
		$claim = Pairing::claim( $pairing['code'], '', time() );
		self::assertIsArray( $claim );
		$id = (int) $claim['device']['id'];
		if ( '' !== $purpose ) {
			self::assertTrue( Purpose::save( $id, $purpose ) );
		}
		return $id;
	}

	/**
	 * Dispatch to the route as the current user.
	 *
	 * @param array<string, mixed> $params Parameters.
	 */
	private static function console( string $method, array $params = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/' . DevicesController::NAMESPACE . '/console/access' );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}
		return rest_get_server()->dispatch( $request );
	}

	public function test_an_entry_s_arguments(): void {
		foreach ( rest_get_server()->get_routes()[ '/' . DevicesController::NAMESPACE . '/console/access' ] as $handler ) {
			if ( isset( $handler['methods']['POST'] ) ) {
				$args = array_map(
					static fn( array $arg ): array => array( $arg['type'] ?? null, $arg['maxLength'] ?? $arg['minimum'] ?? null, $arg['required'] ?? false ),
					$handler['args']
				);
			}
		}
		self::assertSame(
			array(
				'issuer'   => array( 'integer', 1, true ),
				'name'     => array( 'string', 200, true ),
				'email'    => array( 'string', 200, false ),
				'document' => array( 'string', 40, false ),
				'photo'    => array( 'string', 1500000, false ),
			),
			$args ?? array()
		);
	}

	public function test_the_stations_are_every_active_access_issuer_the_operator_may_use(): void {
		$front = (int) Locations::insert( array( 'name' => 'Front desk' ) );
		$back  = (int) Locations::insert( array( 'name' => 'Back door' ) );
		self::device( Devices::KIND_ISSUER, $back, 'A back', Purpose::ACCESS );
		$first   = self::device( Devices::KIND_ISSUER, $front, 'B front', Purpose::ACCESS );
		$second  = self::device( Devices::KIND_ISSUER, $front, 'C front', Purpose::ACCESS );
		$revoked = self::device( Devices::KIND_ISSUER, $front, 'D front', Purpose::ACCESS );
		self::assertTrue( Devices::update( $revoked, array( 'revoked_at' => time() ) ) );
		self::device( Devices::KIND_ISSUER, $front, 'E front', Purpose::QUEUE );
		self::device( Devices::KIND_PANEL, $front, 'F front' );
		update_user_meta( get_current_user_id(), OperatorLocations::META, array( $front ) );

		$answer = self::console( 'GET' );
		self::assertSame( 200, $answer->get_status() );
		self::assertSame( 'no-store', $answer->get_headers()['Cache-Control'] ?? '' );
		$stations = $answer->get_data()['stations'];
		self::assertSame( array( $first, $second ), array_column( $stations, 'id' ), 'the back door is skipped, not the end of the list' );
		self::assertSame(
			array(
				'id'       => $first,
				'label'    => 'B front',
				'location' => 'Front desk',
			),
			array_intersect_key( $stations[0], array_flip( array( 'id', 'label', 'location' ) ) )
		);
	}

	public function test_an_entry_answers_created_or_refuses_an_unknown_station(): void {
		$location = (int) Locations::insert( array( 'name' => 'Front desk' ) );
		$station  = self::device( Devices::KIND_ISSUER, $location, 'Door', Purpose::ACCESS );

		self::assertSame(
			'waitcast_access_station',
			self::console( 'POST', array( 'issuer' => $station + 100, 'name' => 'Maria Silva', 'document' => self::CPF ) )->get_data()['code'] ?? ''
		);
		$answer = self::console( 'POST', array( 'issuer' => $station, 'name' => 'Maria Silva', 'document' => self::CPF ) );
		self::assertSame( 201, $answer->get_status() );
		self::assertSame( array( 'recorded' => true ), $answer->get_data() );
		self::assertSame( 'no-store', $answer->get_headers()['Cache-Control'] ?? '' );
	}
}
