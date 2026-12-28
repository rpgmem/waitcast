<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Devices\DeviceAuth;
use WaitCast\Devices\DevicePage;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WaitCast\Rest\DevicesController;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * The device routes: who may call each, and what each answer carries.
 *
 * @covers \WaitCast\Rest\DevicesController
 */
final class DevicesRestTest extends WP_UnitTestCase {

	private int $location;
	private int $admin;

	public function set_up(): void {
		parent::set_up();
		do_action( 'rest_api_init', rest_get_server() );
		$this->location = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$this->admin    = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
	}

	public function tear_down(): void {
		unset( $_SERVER['REMOTE_ADDR'] );
		parent::tear_down();
	}

	/**
	 * Dispatch a request.
	 *
	 * @param string               $method  Method.
	 * @param string               $route   Route under the namespace.
	 * @param array<string, mixed> $params  Body parameters.
	 * @param array<string, mixed> $headers Headers.
	 */
	private function call( string $method, string $route, array $params = array(), array $headers = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/' . DevicesController::NAMESPACE . $route );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}
		$request->set_headers( $headers );
		return rest_get_server()->dispatch( $request );
	}

	/**
	 * A pairing created by the administrator; its code.
	 */
	private function code(): string {
		wp_set_current_user( $this->admin );
		$response = $this->call(
			'POST',
			'/pairings',
			array(
				'kind'        => Devices::KIND_ISSUER,
				'location_id' => $this->location,
				'label'       => 'Entrance',
			)
		);
		wp_set_current_user( 0 );
		self::assertSame( 201, $response->get_status() );
		return (string) $response->get_data()['code'];
	}

	public function test_only_a_manager_creates_lists_and_revokes(): void {
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		foreach ( array( 0, $editor ) as $user ) {
			wp_set_current_user( $user );
			self::assertContains( $this->call( 'POST', '/pairings', array( 'kind' => 'panel', 'location_id' => $this->location, 'label' => 'X' ) )->get_status(), array( 401, 403 ) );
			self::assertContains( $this->call( 'GET', '/devices' )->get_status(), array( 401, 403 ) );
			self::assertContains( $this->call( 'POST', '/devices/1/revoke' )->get_status(), array( 401, 403 ) );
		}

		// The capability alone is enough.
		wp_set_current_user( 0 );
		get_userdata( $editor )->add_cap( DevicesController::CAP );
		wp_set_current_user( $editor );
		self::assertSame( 200, $this->call( 'GET', '/devices' )->get_status() );
	}

	public function test_a_pairing_answers_its_code_once_and_never_its_hash(): void {
		wp_set_current_user( $this->admin );
		$response = $this->call( 'POST', '/pairings', array( 'kind' => 'panel', 'location_id' => $this->location, 'label' => 'Hall' ) );
		self::assertSame( 201, $response->get_status() );
		self::assertSame( array( 'id', 'code', 'expires_at' ), array_keys( $response->get_data() ) );
		self::assertSame( 'no-store', $response->get_headers()['Cache-Control'] );
	}

	public function test_a_bad_pairing_is_a_400(): void {
		wp_set_current_user( $this->admin );
		self::assertSame( 400, $this->call( 'POST', '/pairings', array( 'kind' => 'printer', 'location_id' => $this->location, 'label' => 'X' ) )->get_status() );
		$missing = $this->call( 'POST', '/pairings', array( 'kind' => 'panel', 'location_id' => 999999, 'label' => 'X' ) );
		self::assertSame( 400, $missing->get_status() );
		self::assertSame( 'waitcast_invalid', $missing->get_data()['code'] );
	}

	public function test_a_device_pairs_asks_who_it_is_and_is_revoked(): void {
		$code = $this->code();

		$pair = $this->call( 'POST', '/devices/pair', array( 'code' => $code ) );
		self::assertSame( 201, $pair->get_status() );
		$token = (string) $pair->get_data()['token'];
		self::assertArrayNotHasKey( 'token_hash', $pair->get_data()['device'] );
		self::assertSame( 'Entrance', $pair->get_data()['device']['label'] );

		$me = $this->call( 'GET', '/devices/me', array(), array( DeviceAuth::HEADER => $token ) );
		self::assertSame( 200, $me->get_status() );
		self::assertSame( $pair->get_data()['device']['id'], $me->get_data()['id'] );
		self::assertArrayNotHasKey( DeviceAuth::NEXT_HEADER, $me->get_headers() );

		wp_set_current_user( $this->admin );
		$list = $this->call( 'GET', '/devices', array( 'location_id' => $this->location ) );
		self::assertCount( 1, $list->get_data() );
		self::assertArrayNotHasKey( 'token_hash', $list->get_data()[0] );
		$revoke = $this->call( 'POST', '/devices/' . $me->get_data()['id'] . '/revoke' );
		self::assertSame( 200, $revoke->get_status() );
		self::assertNotNull( $revoke->get_data()['revoked_at'] );
		wp_set_current_user( 0 );

		$refused = $this->call( 'GET', '/devices/me', array(), array( DeviceAuth::HEADER => $token ) );
		self::assertSame( 401, $refused->get_status() );
		self::assertSame( 'waitcast_device_revoked', $refused->get_data()['code'] );
	}

	public function test_me_offers_the_next_token_when_it_is_due(): void {
		$pair  = $this->call( 'POST', '/devices/pair', array( 'code' => $this->code() ) );
		$token = (string) $pair->get_data()['token'];
		Devices::update( (int) $pair->get_data()['device']['id'], array( 'rotated_at' => time() - DeviceAuth::ROTATE_AFTER ) );

		$me = $this->call( 'GET', '/devices/me', array(), array( DeviceAuth::HEADER => $token ) );
		self::assertSame( DeviceAuth::next( $token ), $me->get_headers()[ DeviceAuth::NEXT_HEADER ] );
	}

	public function test_every_device_answer_carries_the_site_time_in_milliseconds(): void {
		$pair   = $this->call( 'POST', '/devices/pair', array( 'code' => $this->code() ) );
		$before = (int) floor( microtime( true ) * 1000 );
		$me     = $this->call( 'GET', '/devices/me', array(), array( DeviceAuth::HEADER => (string) $pair->get_data()['token'] ) );
		$after  = (int) ceil( microtime( true ) * 1000 );
		$time   = $me->get_headers()[ DevicesController::TIME_HEADER ] ?? '';
		self::assertMatchesRegularExpression( '/^\d{13}$/', $time );
		self::assertGreaterThanOrEqual( $before, (int) $time );
		self::assertLessThanOrEqual( $after, (int) $time );
	}

	public function test_every_device_answer_carries_the_page_revision(): void {
		$pair = $this->call( 'POST', '/devices/pair', array( 'code' => $this->code() ) );
		$me = $this->call( 'GET', '/devices/me', array(), array( DeviceAuth::HEADER => (string) $pair->get_data()['token'] ) );
		self::assertSame( DevicePage::revision(), $me->get_headers()[ DevicesController::REVISION_HEADER ] ?? '' );
	}

	public function test_a_device_reports_its_health_and_the_list_shows_it(): void {
		$pair  = $this->call( 'POST', '/devices/pair', array( 'code' => $this->code() ) );
		$token = (string) $pair->get_data()['token'];

		$request = new WP_REST_Request( 'POST', '/' . DevicesController::NAMESPACE . '/devices/health' );
		$request->set_header( DeviceAuth::HEADER, $token );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( array( 'version' => '0.0.1', 'fullscreen' => false ) ) );
		$report = rest_get_server()->dispatch( $request );
		self::assertSame( 200, $report->get_status() );
		self::assertSame( '0.0.1', $report->get_data()['version'] );

		wp_set_current_user( $this->admin );
		$device = $this->call( 'GET', '/devices' )->get_data()[0];
		self::assertTrue( $device['online'] );
		self::assertNotNull( $device['last_seen_at'] );
		self::assertContains( 'outdated', $device['warnings'] );
		self::assertContains( 'not_fullscreen', $device['warnings'] );
		self::assertArrayNotHasKey( 'token_hash', $device );

		wp_set_current_user( 0 );
		$refused = new WP_REST_Request( 'POST', '/' . DevicesController::NAMESPACE . '/devices/health' );
		self::assertSame( 401, rest_get_server()->dispatch( $refused )->get_status() );
	}

	public function test_any_device_request_records_it_as_seen(): void {
		$pair = $this->call( 'POST', '/devices/pair', array( 'code' => $this->code() ) );
		self::assertNull( Devices::find( (int) $pair->get_data()['device']['id'] )['last_seen_at'] );
		$this->call( 'GET', '/devices/me', array(), array( DeviceAuth::HEADER => (string) $pair->get_data()['token'] ) );
		self::assertNotNull( Devices::find( (int) $pair->get_data()['device']['id'] )['last_seen_at'] );
	}

	public function test_a_wrong_code_and_a_missing_token_are_refused(): void {
		self::assertSame( 400, $this->call( 'POST', '/devices/pair', array( 'code' => 'ABCDEFGH' ) )->get_status() );
		self::assertSame( 401, $this->call( 'GET', '/devices/me' )->get_status() );
	}

	public function test_revoking_an_unknown_device_is_a_404(): void {
		wp_set_current_user( $this->admin );
		self::assertSame( 404, $this->call( 'POST', '/devices/999999/revoke' )->get_status() );
	}
}
