<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Identity;
use WaitCast\Admin\DevicesPage;
use WaitCast\Admin\IssuerSettings;
use WaitCast\Devices\DeviceAuth;
use WaitCast\Devices\Pairing;
use WaitCast\Issuer\Purpose;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WaitCast\Model\Queues;
use WaitCast\Model\Services;
use WaitCast\Queue\TicketService;
use WaitCast\Queue\Tickets;
use WaitCast\Rest\DevicesController;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * What an issuer is for (#376): the queue, access control or both, access
 * offered only while Free Form Certificate's identity contract answers.
 *
 * @covers \WaitCast\Access\Identity
 * @covers \WaitCast\Issuer\Purpose
 * @covers \WaitCast\Issuer\Issuer
 * @covers \WaitCast\Issuer\Booking
 * @covers \WaitCast\Admin\IssuerSettings
 */
final class IssuerPurposeTest extends WP_UnitTestCase {

	private int $location;
	private int $service;

	public function set_up(): void {
		parent::set_up();
		remove_all_filters( Identity::FILTER );
		do_action( 'rest_api_init', rest_get_server() );
		$this->location = (int) Locations::insert( array( 'name' => 'Front desk' ) );
		$queue          = (int) Queues::insert(
			array(
				'location_id' => $this->location,
				'name'        => 'Main',
			)
		);
		$this->service  = (int) Services::insert(
			array(
				'location_id'    => $this->location,
				'queue_id'       => $queue,
				'name'           => 'Visits',
				'prefix_general' => 'A',
			)
		);
	}

	public function tear_down(): void {
		remove_all_filters( Identity::FILTER );
		unset( $_REQUEST['_wpnonce'] );
		$_GET = array();
		parent::tear_down();
	}

	/**
	 * Free Form Certificate answering the contract in a version.
	 *
	 * @param mixed $version What the filter answers.
	 */
	private static function contract( mixed $version ): void {
		remove_all_filters( Identity::FILTER );
		add_filter( Identity::FILTER, static fn(): mixed => $version );
	}

	public function test_the_contract_is_read_by_its_version_alone(): void {
		self::assertSame( 0, Identity::version() );
		self::assertFalse( Identity::available() );
		foreach ( array( 'x', 0.5, null, array( 1 ), '-1' ) as $odd ) {
			self::contract( $odd );
			self::assertFalse( Identity::available(), 'an answer that is not a version is no contract' );
		}
		self::contract( '1' );
		self::assertTrue( Identity::available() );
		self::contract( Identity::API + 1 );
		self::assertTrue( Identity::available(), 'a newer version still speaks this one' );
	}

	public function test_access_is_offered_only_with_the_contract_and_says_why_not(): void {
		self::assertSame( array( Purpose::QUEUE ), array_keys( Purpose::offered() ) );
		self::assertStringContainsString( 'Free Form Certificate', Purpose::unavailable() );
		self::contract( Identity::API );
		self::assertSame( Purpose::ALL, array_keys( Purpose::offered() ) );
		self::assertSame( '', Purpose::unavailable() );
	}

	public function test_a_stored_access_purpose_falls_back_to_the_queue_without_the_contract(): void {
		$id = $this->deviceId( $token = $this->token() );
		self::assertSame( Purpose::QUEUE, Purpose::of( (array) Devices::find( $id ) ), 'a device never saved is a queue issuer' );
		self::assertInstanceOf( WP_Error::class, Purpose::save( $id, Purpose::ACCESS ), 'access is refused without the contract' );

		self::contract( Identity::API );
		Devices::update( $id, array( 'settings' => '{"mode":"tickets"}' ) );
		self::assertTrue( Purpose::save( $id, Purpose::ACCESS ) );
		self::assertSame( array( 'mode' => 'tickets', 'purpose' => Purpose::ACCESS ), json_decode( (string) Devices::find( $id )['settings'], true ), 'the other settings stay' );
		self::assertSame( Purpose::ACCESS, $this->call( 'GET', '/issuer', $token )->get_data()['purpose'] );

		remove_all_filters( Identity::FILTER );
		$device = (array) Devices::find( $id );
		self::assertSame( Purpose::ACCESS, Purpose::stored( $device ), 'the screen still shows what was chosen' );
		self::assertSame( Purpose::QUEUE, Purpose::of( $device ), 'the issuer keeps giving tickets' );
		self::assertSame( 201, $this->issue( $token )->get_status() );
	}

	public function test_an_access_only_issuer_gives_no_ticket_and_books_nothing(): void {
		self::contract( Identity::API );
		$token = $this->token();
		self::assertTrue( Purpose::save( $this->deviceId( $token ), Purpose::ACCESS ) );

		$ticket = $this->issue( $token );
		self::assertSame( 403, $ticket->get_status(), '403, never 401, so the device keeps its token' );
		self::assertSame( 'waitcast_purpose', $ticket->get_data()['code'] );
		self::assertSame( 0, Tickets::waitingAtLocation( $this->location, gmdate( 'Y-m-d' ) ) + Tickets::waitingAtLocation( $this->location, wp_date( 'Y-m-d' ) ), 'no ticket reached the queue' );
		foreach ( array( array( 'GET', '/issuer/book' ), array( 'POST', '/issuer/booking' ) ) as $route ) {
			self::assertSame( 403, $this->call( $route[0], $route[1], $token, array( 'code' => 'x' ) )->get_status(), $route[1] );
		}

		self::assertTrue( Purpose::save( $this->deviceId( $token ), Purpose::BOTH ) );
		self::assertSame( 400, $this->issue( $token )->get_status(), 'queue and access asks the CPF or RF by default (#377)' );
		self::assertSame( 201, $this->issue( $token, array( 'document' => '1234567' ) )->get_status(), 'queue and access still gives a ticket' );
	}

	public function test_saving_refuses_what_is_not_an_issuer(): void {
		self::contract( Identity::API );
		self::assertInstanceOf( WP_Error::class, Purpose::save( 0, Purpose::QUEUE ) );
		self::assertInstanceOf( WP_Error::class, Purpose::save( $this->deviceId( $this->token() ), 'everything' ) );
		$panel = Pairing::create( Devices::KIND_PANEL, $this->location, 'Wall', 1, time() );
		self::assertIsArray( $panel );
		$claim = Pairing::claim( $panel['code'], '203.0.113.10', time() );
		self::assertIsArray( $claim );
		self::assertInstanceOf( WP_Error::class, Purpose::save( $this->deviceId( $claim['token'] ), Purpose::QUEUE ) );
		self::assertFalse( Purpose::records( Purpose::QUEUE ) );
		self::assertTrue( Purpose::records( Purpose::BOTH ) );
	}

	public function test_the_devices_screen_saves_and_shows_the_purpose(): void {
		$id = $this->deviceId( $this->token() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_REQUEST['_wpnonce'] = wp_create_nonce( DevicesPage::NONCE );
		$post                 = static fn( string $purpose ): array => array(
			'waitcast_action' => 'save_issuer',
			'device'          => (string) $id,
			'purpose'         => $purpose,
		);

		self::assertNull( DevicesPage::process( $post( Purpose::ACCESS ) ), 'access is refused on the screen without the contract' );
		self::assertSame( Purpose::QUEUE, Purpose::stored( (array) Devices::find( $id ) ) );

		$_GET['issuer'] = (string) $id;
		ob_start();
		DevicesPage::render();
		$html = (string) ob_get_clean();
		self::assertStringNotContainsString( 'name="purpose"', $html );
		self::assertStringContainsString( 'Access control needs Free Form Certificate', $html );

		self::contract( Identity::API );
		self::assertIsString( DevicesPage::process( $post( Purpose::BOTH ) ) );
		self::assertSame( Purpose::BOTH, Purpose::stored( (array) Devices::find( $id ) ) );
		self::assertNull( DevicesPage::process( $post( 'nonsense' ) ) );
		self::assertSame( Purpose::BOTH, Purpose::stored( (array) Devices::find( $id ) ), 'a refusal writes nothing' );
		self::assertSame( 'nonsense', IssuerSettings::values( (array) Devices::find( $id ), array( 'purpose' => 'nonsense' ) )['purpose'], 'a refused post shows what was posted' );

		ob_start();
		DevicesPage::render();
		$html = (string) ob_get_clean();
		self::assertStringContainsString( 'name="purpose"', $html );
		self::assertStringContainsString( 'Choose what this issuer is for.', $html, 'the refused purpose is named on the field' );
	}

	/**
	 * A paired issuer's token.
	 */
	private function token(): string {
		$pairing = Pairing::create( Devices::KIND_ISSUER, $this->location, 'Door', 1, time() );
		self::assertIsArray( $pairing );
		$claim = Pairing::claim( $pairing['code'], '203.0.113.9', time() );
		self::assertIsArray( $claim );
		return $claim['token'];
	}

	/**
	 * The id of the device a token belongs to.
	 *
	 * @param string $token The token.
	 */
	private function deviceId( string $token ): int {
		$device = DeviceAuth::authenticate( $token, time() );
		self::assertIsArray( $device );
		return (int) $device['device']['id'];
	}

	/**
	 * Issue a ticket as a device.
	 *
	 * @param string               $token  The device's token.
	 * @param array<string, mixed> $access What else is sent.
	 */
	private function issue( string $token, array $access = array() ): WP_REST_Response {
		return $this->call(
			'POST',
			'/issuer/tickets',
			$token,
			array(
				'service' => $this->service,
				'type'    => TicketService::TYPE_GENERAL,
				'name'    => 'Maria Silva',
			) + $access
		);
	}

	/**
	 * Dispatch a request as a device.
	 *
	 * @param string               $method The method.
	 * @param string               $route  Route under the namespace.
	 * @param string               $token  The device's token.
	 * @param array<string, mixed> $params Parameters.
	 */
	private function call( string $method, string $route, string $token, array $params = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/' . DevicesController::NAMESPACE . $route );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}
		$request->set_header( DeviceAuth::HEADER, $token );
		return rest_get_server()->dispatch( $request );
	}
}
