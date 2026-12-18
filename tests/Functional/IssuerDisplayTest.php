<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Admin\DevicesPage;
use WaitCast\Admin\IssuerSettings;
use WaitCast\Bookings\Sources;
use WaitCast\Console\Shift;
use WaitCast\Devices\DeviceAuth;
use WaitCast\Devices\Pairing;
use WaitCast\Follow\View;
use WaitCast\Issuer\Display;
use WaitCast\Issuer\Issuer;
use WaitCast\Issuer\Mode;
use WaitCast\Model\Desks;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WaitCast\Model\Queues;
use WaitCast\Model\Services;
use WaitCast\Queue\TicketService;
use WaitCast\Queue\Tickets;
use WaitCast\Rest\DevicesController;
use WaitCast\Rest\FollowController;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * What each issuer shows of the wait, on itself and on the follow page of
 * its tickets, the booking card, the camera, and the screen that sets them
 * (#332).
 *
 * @covers \WaitCast\Issuer\Display
 * @covers \WaitCast\Issuer\Issuer
 * @covers \WaitCast\Follow\View
 * @covers \WaitCast\Admin\IssuerSettings
 * @covers \WaitCast\Admin\DevicesPage
 * @covers \WaitCast\Queue\TicketService
 */
final class IssuerDisplayTest extends WP_UnitTestCase {

	private int $location;
	private int $service;

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		Sources::reset();
		remove_all_actions( Sources::ACTION );
		do_action( 'rest_api_init', rest_get_server() );
		$this->location = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$queue          = (int) Queues::insert(
			array(
				'location_id' => $this->location,
				'name'        => 'Main',
			)
		);
		$this->service  = (int) Services::insert(
			array(
				'location_id'      => $this->location,
				'queue_id'         => $queue,
				'name'             => 'Enrolment',
				'booking_calendar' => 'fake:7',
			)
		);
		$desk           = (int) Desks::insert(
			array(
				'location_id' => $this->location,
				'label'       => 'Desk 2',
			)
		);
		self::assertIsArray( Shift::choose( self::factory()->user->create( array( 'role' => Roles::OPERATOR ) ), $desk, time() ) );
		$_REQUEST = array();
	}

	public function tear_down(): void {
		remove_all_actions( Sources::ACTION );
		Sources::reset();
		$_REQUEST = array();
		parent::tear_down();
	}

	/**
	 * A paired issuer's token.
	 */
	private function token(): string {
		$pairing = Pairing::create( Devices::KIND_ISSUER, $this->location, 'Hall', 1, time() );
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
	 * Dispatch a request as a device.
	 *
	 * @param string               $method Method.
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

	/**
	 * Ask the follow route.
	 *
	 * @param string $token The ticket's token.
	 */
	private function follow( string $token ): WP_REST_Response {
		$request = new WP_REST_Request( 'GET', '/' . DevicesController::NAMESPACE . '/follow' );
		$request->set_header( FollowController::HEADER, $token );
		return rest_get_server()->dispatch( $request );
	}

	/**
	 * Issue a ticket through the issuer's route.
	 *
	 * @param string $token The issuer's token.
	 * @return array<string, mixed>
	 */
	private function issue( string $token ): array {
		static $count = 0;
		++$count;
		$response = $this->call(
			'POST',
			'/issuer/tickets',
			$token,
			array(
				'service' => $this->service,
				'type'    => TicketService::TYPE_GENERAL,
				'name'    => 'Maria Silva ' . str_repeat( 'a', $count ),
			)
		);
		self::assertSame( 201, $response->get_status() );
		$data = $response->get_data();
		self::assertIsArray( $data );
		return $data;
	}

	public function test_every_switch_is_on_until_saved_and_a_save_keeps_the_other_settings(): void {
		$id     = $this->deviceId( $this->token() );
		$device = (array) Devices::find( $id );
		self::assertSame( Display::defaults(), Display::of( $device ) );
		self::assertSame( 'environment', Display::camera( $device ) );
		self::assertSame( Display::defaults(), Display::of( array( 'settings' => '{"issuer_ahead":"no"}' ) ), 'only a boolean counts' );
		self::assertSame( Display::defaults(), Display::forTicket( null ) );
		self::assertSame( Display::defaults(), Display::forTicket( 999999 ), 'a deleted issuer reads as every switch on' );

		self::assertTrue( Mode::save( $id, Mode::TICKETS ) );
		self::assertTrue( Display::save( $id, array( Display::FOLLOW_ESTIMATE => false ), 'user' ) );
		$stored = json_decode( (string) Devices::find( $id )['settings'], true );
		self::assertSame( Mode::TICKETS, $stored['mode'] );
		self::assertFalse( $stored[ Display::FOLLOW_ESTIMATE ] );
		self::assertSame( 'user', $stored[ Display::CAMERA ] );
		self::assertArrayNotHasKey( Display::ISSUER_AHEAD, $stored, 'a switch left out keeps its value' );

		self::assertInstanceOf( WP_Error::class, Display::save( $id, array(), 'sideways' ) );
		self::assertInstanceOf( WP_Error::class, Display::save( 0, array() ) );
		$panel = Pairing::create( Devices::KIND_PANEL, $this->location, 'Wall', 1, time() );
		self::assertIsArray( $panel );
		$claim = Pairing::claim( $panel['code'], '203.0.113.9', time() );
		self::assertIsArray( $claim );
		self::assertInstanceOf( WP_Error::class, Display::save( $this->deviceId( $claim['token'] ), array() ), 'a panel has no issuer switches' );

		$input = Display::input( array( Display::ISSUER_AHEAD => '1' ) );
		self::assertTrue( $input[ Display::ISSUER_AHEAD ] );
		self::assertFalse( $input[ Display::BOOKING_CARD ], 'a checkbox not posted is off' );
	}

	public function test_the_issuer_leaves_out_what_is_off(): void {
		$token = $this->token();
		$id    = $this->deviceId( $token );
		$state = $this->call( 'GET', '/issuer', $token )->get_data();
		self::assertSame( array( 'ahead' => true, 'estimate' => true ), $state['display'] );
		self::assertSame( 'environment', $state['camera'] );
		self::assertFalse( $state['camera_switch'], 'the camera switch is off until saved on' );
		self::assertSame( '', $state['closed_title'], 'the closed screen keeps its default title' );
		self::assertIsArray( $state['services'][0]['waits'] );
		$issued = $this->issue( $token );
		self::assertSame( 0, $issued['ahead'] );

		self::assertTrue( Display::save( $id, array( Display::ISSUER_AHEAD => false ), 'user' ) );
		$state = $this->call( 'GET', '/issuer', $token )->get_data();
		self::assertSame( array( 'ahead' => false, 'estimate' => true ), $state['display'] );
		self::assertSame( 'user', $state['camera'] );
		self::assertNull( $state['services'][0]['waits'][ TicketService::TYPE_GENERAL ]['ahead'] );
		self::assertNull( $this->issue( $token )['ahead'] );

		self::assertTrue( Display::save( $id, array( Display::ISSUER_ESTIMATE => false ) ) );
		$state = $this->call( 'GET', '/issuer', $token )->get_data();
		self::assertNull( $state['services'][0]['waits'], 'with the estimate off, no wait is sent' );
		self::assertNull( $this->issue( $token )['minutes'] );
	}

	public function test_a_ticket_records_its_issuer_and_its_follow_page_obeys_it(): void {
		$token  = $this->token();
		$id     = $this->deviceId( $token );
		$issued = $this->issue( $token );
		$follow = (string) wp_parse_url( (string) $issued['follow'], PHP_URL_FRAGMENT );
		$ticket = Tickets::findByToken( hash( 'sha256', $follow ), (string) wp_date( 'Y-m-d' ) );
		self::assertIsArray( $ticket );
		self::assertSame( $id, $ticket['device_id'] );

		$first  = $this->follow( $follow );
		self::assertSame( array( 'ahead' => true, 'estimate' => true ), $first->get_data()['display'] );
		self::assertSame( 0, $first->get_data()['ahead'] );

		self::assertTrue(
			Display::save(
				$id,
				array(
					Display::FOLLOW_AHEAD    => false,
					Display::FOLLOW_ESTIMATE => false,
				)
			)
		);
		$second = $this->follow( $follow );
		self::assertSame( array( 'ahead' => false, 'estimate' => false ), $second->get_data()['display'] );
		self::assertNull( $second->get_data()['ahead'] );
		self::assertNull( $second->get_data()['minutes'] );
		self::assertNotSame( $first->get_headers()['ETag'], $second->get_headers()['ETag'], 'a change of switches reaches an open page' );
		self::assertSame( View::STATE_WAITING, $second->get_data()['status'] );

		$console = TicketService::issue( $this->service, TicketService::TYPE_GENERAL, 'Ana Souza', TicketService::SOURCE_CONSOLE );
		self::assertIsArray( $console );
		self::assertNull( $console['ticket']['device_id'] );
		self::assertSame( array( 'ahead' => true, 'estimate' => true ), $this->follow( $console['token'] )->get_data()['display'] );
	}

	public function test_the_booking_card_off_hides_the_card_and_refuses_a_code(): void {
		add_action( Sources::ACTION, array( BookingSourcesTest::class, 'register' ), 10, 2 );
		$token = $this->token();
		self::assertTrue( $this->call( 'GET', '/issuer', $token )->get_data()['bookings'] );
		self::assertNotSame( 403, $this->call( 'POST', '/issuer/booking', $token, array( 'code' => 'fake:42' ) )->get_status() );

		self::assertTrue( Display::save( $this->deviceId( $token ), array( Display::BOOKING_CARD => false ) ) );
		self::assertFalse( $this->call( 'GET', '/issuer', $token )->get_data()['bookings'] );
		$refused = $this->call( 'POST', '/issuer/booking', $token, array( 'code' => 'fake:42' ) );
		self::assertSame( 403, $refused->get_status(), '403, never 401, so the device keeps its token' );
		self::assertSame( 'waitcast_mode', $refused->get_data()['code'] );
	}

	public function test_the_devices_screen_saves_an_issuer(): void {
		add_action( Sources::ACTION, array( IssuerBookingTest::class, 'register' ), 10, 2 );
		$id = $this->deviceId( $this->token() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_REQUEST['_wpnonce'] = wp_create_nonce( DevicesPage::NONCE );

		$redirect = DevicesPage::process(
			array(
				'waitcast_action'        => 'save_issuer',
				'device'                 => (string) $id,
				'mode'                   => Mode::BOOKINGS,
				'camera'                 => 'user',
				Display::CAMERA_SWITCH   => '1',
				Display::ISSUER_ESTIMATE => '1',
				Display::FOLLOW_AHEAD    => '1',
			)
		);
		self::assertIsString( $redirect );
		self::assertStringContainsString( 'done=issuer', $redirect );
		self::assertStringContainsString( 'issuer=' . $id, $redirect );
		$device = (array) Devices::find( $id );
		self::assertSame( Mode::BOOKINGS, Mode::of( $device ) );
		self::assertSame( 'user', Display::camera( $device ) );
		self::assertTrue( Display::cameraSwitch( $device ) );
		self::assertTrue( Display::save( $id, array(), null, false ) );
		self::assertFalse( Display::cameraSwitch( (array) Devices::find( $id ) ) );
		self::assertTrue( Display::save( $id, array(), null, true ) );
		$device = (array) Devices::find( $id );
		self::assertSame(
			array(
				Display::ISSUER_AHEAD    => false,
				Display::ISSUER_ESTIMATE => true,
				Display::BOOKING_CARD    => false,
				Display::FOLLOW_AHEAD    => true,
				Display::FOLLOW_ESTIMATE => false,
			),
			Display::of( $device )
		);

		foreach ( array(
			array( 'mode' => 'nonsense' ),
			array( 'camera' => 'sideways' ),
		) as $bad ) {
			self::assertNull( DevicesPage::process( array_merge( array( 'waitcast_action' => 'save_issuer', 'device' => (string) $id ), $bad ) ) );
		}
		self::assertSame( 'user', Display::camera( (array) Devices::find( $id ) ), 'a refusal writes nothing' );
		self::assertNull( DevicesPage::process( array( 'waitcast_action' => 'save_issuer', 'device' => '0' ) ) );

		$values = IssuerSettings::values( (array) Devices::find( $id ), array( 'camera' => 'environment' ) );
		self::assertSame( 'environment', $values['camera'], 'a refused post shows what was posted' );
		$rows = IssuerSettings::labels();
		self::assertCount( 3, $rows );
		self::assertSame( array( Display::ISSUER_AHEAD, Display::ISSUER_ESTIMATE, Display::BOOKING_CARD ), array_column( $rows, 'issuer' ) );
		self::assertSame( array( Display::FOLLOW_AHEAD, Display::FOLLOW_ESTIMATE, null ), array_column( $rows, 'follow' ) );
	}

	public function test_an_issuer_s_closed_title_saves_as_plain_text_and_empty_means_the_default(): void {
		$id = $this->deviceId( $this->token() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_REQUEST['_wpnonce'] = wp_create_nonce( DevicesPage::NONCE );
		$post                 = static fn( string $title ): array => array(
			'waitcast_action'     => 'save_issuer',
			'device'              => (string) $id,
			Display::CLOSED_TITLE => $title,
		);

		self::assertSame( '', Display::closedTitle( (array) Devices::find( $id ) ), 'no title until one is saved' );
		self::assertIsString( DevicesPage::process( $post( '  <b>Closed</b> for today  ' ) ) );
		$device = (array) Devices::find( $id );
		self::assertSame( 'Closed for today', Display::closedTitle( $device ), 'tags and the spaces around are dropped' );
		self::assertSame( 'Closed for today', Issuer::state( $device, time() )['closed_title'] );

		self::assertNull( DevicesPage::process( $post( str_repeat( 'a', Display::CLOSED_TITLE_MAX + 1 ) ) ) );
		self::assertSame( 'Closed for today', Display::closedTitle( (array) Devices::find( $id ) ), 'a refusal writes nothing' );
		self::assertInstanceOf( WP_Error::class, Display::save( $id, array(), null, null, str_repeat( 'a', Display::CLOSED_TITLE_MAX + 1 ) ) );
		self::assertSame( str_repeat( 'a', Display::CLOSED_TITLE_MAX ), IssuerSettings::values( (array) Devices::find( $id ), array( Display::CLOSED_TITLE => str_repeat( 'a', Display::CLOSED_TITLE_MAX ) ) )['closed_title'], 'a refused post shows what was posted' );

		self::assertTrue( Display::save( $id, array(), 'user' ), 'saving other settings keeps the title' );
		self::assertSame( 'Closed for today', Display::closedTitle( (array) Devices::find( $id ) ) );

		self::assertIsString( DevicesPage::process( $post( '' ) ) );
		$device = (array) Devices::find( $id );
		self::assertSame( '', Display::closedTitle( $device ), 'empty brings the default back' );
		self::assertStringNotContainsString( Display::CLOSED_TITLE, (string) $device['settings'] );
		unset( $_REQUEST['_wpnonce'] );
	}

	public function test_the_screen_renders_an_issuer_and_refuses_what_is_not_one(): void {
		$id = $this->deviceId( $this->token() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_GET['issuer'] = (string) $id;
		ob_start();
		DevicesPage::render();
		$html = (string) ob_get_clean();
		self::assertStringContainsString( 'value="save_issuer"', $html );
		self::assertStringContainsString( 'name="' . Display::BOOKING_CARD . '"', $html );
		self::assertStringContainsString( 'name="camera" value="user"', $html );
		self::assertStringContainsString( 'name="' . Display::CAMERA_SWITCH . '"', $html );
		self::assertStringContainsString( 'name="' . Display::CLOSED_TITLE . '"', $html );
		self::assertStringNotContainsString( 'name="mode"', $html, 'with no source that books, there is no mode to choose' );

		$grid = (string) strstr( (string) strstr( $html, '<table class="wc-issuer-display">' ), '</table>', true );
		self::assertStringContainsString( 'What the person sees', $html );
		self::assertSame( 5, substr_count( $grid, 'type="checkbox"' ), 'two rows on both, the booking card on the issuer only' );
		self::assertSame( 1, substr_count( $grid, 'Not shown there' ) );
		foreach ( array( Display::ISSUER_AHEAD, Display::FOLLOW_AHEAD, Display::ISSUER_ESTIMATE, Display::FOLLOW_ESTIMATE, Display::BOOKING_CARD ) as $key ) {
			self::assertStringContainsString( 'name="' . $key . '"', $grid );
		}
		self::assertLessThan( strpos( $grid, 'name="' . Display::FOLLOW_AHEAD . '"' ), strpos( $grid, 'name="' . Display::ISSUER_AHEAD . '"' ), 'the issuer column comes first' );

		$_GET['issuer'] = '999999';
		ob_start();
		DevicesPage::render();
		$html = (string) ob_get_clean();
		self::assertStringContainsString( 'This device is not an active issuer.', $html );
		$_GET = array();
	}
}
